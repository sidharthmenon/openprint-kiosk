//! CUPS queue source (macOS/Linux, development). Talks IPP to the local scheduler.

use super::server::{PrinterQueue, QueueJob, QueueSource};
use super::OsPrinter;
use ipp::prelude::*;
use std::time::Duration;

const SCHEDULER: &str = "ipp://localhost:631";

fn keyword(word: &str) -> IppValue {
    IppValue::Keyword(word.try_into().expect("valid IPP keyword"))
}

fn send(path: &str, operation: Operation, target: bool, attrs: Vec<(&str, IppValue)>) -> Result<IppRequestResponse, String> {
    let uri: Uri = format!("{SCHEDULER}{path}").parse().map_err(|e| format!("{e}"))?;
    let build = || -> Result<IppRequestResponse, String> {
        let mut request = IppRequestResponse::new(IppVersion::v1_1(), operation, target.then(|| uri.clone())).map_err(|e| e.to_string())?;
        for (name, value) in &attrs {
            let attribute = IppAttribute::with_name(name, value.clone()).map_err(|e| e.to_string())?;
            request.attributes_mut().add(DelimiterTag::OperationAttributes, attribute);
        }
        Ok(request)
    };
    let client = IppClient::builder(uri.clone()).request_timeout(Duration::from_secs(5)).build();
    let refused = |result: &Result<IppRequestResponse, String>| matches!(result, Err(e) if e.contains("Connection refused"));
    let mut result = client.send(build()?).map_err(|e| e.to_string());
    if refused(&result) {
        // macOS cupsd quits when idle and only its local socket wakes it, not port 631:
        // poke it through lpstat, then give it up to 3 s to listen on 631 again.
        let _ = std::process::Command::new("lpstat").arg("-r").output();
        for _ in 0..20 {
            std::thread::sleep(Duration::from_millis(150));
            result = client.send(build()?).map_err(|e| e.to_string());
            if !refused(&result) {
                break;
            }
        }
    }
    let response = result?;
    let status = response.header().status_code();
    if !status.is_success() {
        return Err(format!("{status:?}"));
    }
    Ok(response)
}

fn int(group: &IppAttributeGroup, name: &str) -> Option<i32> {
    match group.get(name)?.value() {
        IppValue::Integer(i) | IppValue::Enum(i) => Some(*i),
        _ => None,
    }
}

fn words(group: &IppAttributeGroup, name: &str) -> Vec<String> {
    match group.get(name).map(|a| a.value()) {
        Some(IppValue::Array(items)) => items.iter().map(ToString::to_string).collect(),
        Some(value) => vec![value.to_string()],
        None => vec![],
    }
}

/// SRS 8.4: plain-language fault from `printer-state-reasons`; warnings and reports are not faults.
pub fn fault_from_reasons(reasons: &[String]) -> Option<String> {
    reasons.iter().find_map(|reason| {
        let base = reason.trim_end_matches("-error").trim_end_matches("-report");
        let ignored = reason.ends_with("-warning") || reason.ends_with("-report") || reason == "none";
        if ignored && reason != "offline-report" {
            return None;
        }
        Some(
            match base {
                "media-jam" => "Paper jam",
                "media-empty" | "media-needed" | "input-tray-missing" => "Printer is out of paper",
                "door-open" | "cover-open" | "interlock-open" => "Printer door is open",
                "toner-empty" | "marker-supply-empty" => "Out of ink or toner",
                "offline" | "shutdown" | "connecting-to-device" | "timed-out" => "Printer is offline",
                "paused" | "moving-to-paused" => "Printer is paused",
                _ if reason.ends_with("-error") => "Printer error",
                _ => return None,
            }
            .to_string(),
        )
    })
}

pub struct CupsSource;

impl QueueSource for CupsSource {
    fn list(&self) -> Result<Vec<OsPrinter>, String> {
        let requested = ["printer-name", "printer-state", "printer-state-reasons", "color-supported", "sides-supported", "device-uri"];
        let response = send("/", Operation::CupsGetPrinters, false, vec![("requested-attributes", IppValue::Array(requested.iter().map(|w| keyword(w)).collect()))])?;
        let default = default_printer();

        Ok(response
            .attributes()
            .groups_of(DelimiterTag::PrinterAttributes)
            .map(|group| {
                let name = group.get("printer-name").map(|a| a.value().to_string()).unwrap_or_default();
                let fault = fault_from_reasons(&words(group, "printer-state-reasons"));
                let stopped = int(group, "printer-state") == Some(5);
                OsPrinter {
                    is_default: default.as_deref() == Some(name.as_str()),
                    status: if stopped { 0x80 } else { 0 },
                    status_text: fault.unwrap_or_else(|| if stopped { "stopped".into() } else { "ready".into() }),
                    color: group.get("color-supported").map(|a| matches!(a.value(), IppValue::Boolean(true))),
                    duplex: Some(words(group, "sides-supported").iter().any(|s| s.starts_with("two-sided"))),
                    port: group.get("device-uri").map(|a| a.value().to_string()),
                    name,
                }
            })
            .collect())
    }

    fn open(&self, printer: &str) -> Result<Box<dyn PrinterQueue>, String> {
        if printer.is_empty() || printer.contains(['/', '#', '?', ' ']) {
            return Err("bad printer name".into());
        }
        let path = format!("/printers/{printer}");
        send(&path, Operation::GetPrinterAttributes, true, vec![("requested-attributes", IppValue::Array(vec![keyword("printer-state")]))])?;
        Ok(Box::new(CupsQueue { path }))
    }
}

fn default_printer() -> Option<String> {
    let out = std::process::Command::new("lpstat").arg("-d").output().ok()?;
    let text = String::from_utf8_lossy(&out.stdout);
    text.split_once(':').map(|(_, name)| name.trim().to_string()).filter(|n| !n.is_empty())
}

struct CupsQueue {
    path: String,
}

impl PrinterQueue for CupsQueue {
    fn jobs(&mut self) -> Result<Vec<QueueJob>, String> {
        let requested = ["job-id", "job-name", "job-state", "job-impressions", "job-impressions-completed"];
        let response = send(
            &self.path,
            Operation::GetJobs,
            true,
            vec![
                ("which-jobs", keyword("all")),
                ("requested-attributes", IppValue::Array(requested.iter().map(|w| keyword(w)).collect())),
            ],
        )?;

        Ok(response
            .attributes()
            .groups_of(DelimiterTag::JobAttributes)
            .map(|group| {
                let state = int(group, "job-state").unwrap_or(3);
                QueueJob {
                    id: int(group, "job-id").unwrap_or(0) as u32,
                    document: group.get("job-name").map(|a| a.value().to_string()).unwrap_or_default(),
                    done: state == 9,
                    removed: state == 7,
                    fault: (state == 8).then(|| "Printer error".to_string()),
                    total_pages: int(group, "job-impressions").unwrap_or(0).max(0) as u32,
                    pages_printed: int(group, "job-impressions-completed").unwrap_or(0).max(0) as u32,
                }
            })
            .collect())
    }

    fn printer_fault(&mut self) -> Option<String> {
        let requested = IppValue::Array(vec![keyword("printer-state"), keyword("printer-state-reasons")]);
        let response = send(&self.path, Operation::GetPrinterAttributes, true, vec![("requested-attributes", requested)]).ok()?;
        let group = response.attributes().groups_of(DelimiterTag::PrinterAttributes).next()?;
        fault_from_reasons(&words(group, "printer-state-reasons"))
            .or_else(|| (int(group, "printer-state") == Some(5)).then(|| "Printer is stopped".to_string()))
    }
}

#[cfg(test)]
mod tests {
    use super::fault_from_reasons;

    #[test]
    fn maps_reasons_and_ignores_warnings() {
        let r = |v: &[&str]| fault_from_reasons(&v.iter().map(|s| s.to_string()).collect::<Vec<_>>());
        assert_eq!(r(&["none"]), None);
        assert_eq!(r(&["toner-low-warning"]), None);
        assert_eq!(r(&["media-jam-error"]).as_deref(), Some("Paper jam"));
        assert_eq!(r(&["toner-low-report", "media-empty-error"]).as_deref(), Some("Printer is out of paper"));
        assert_eq!(r(&["offline-report"]).as_deref(), Some("Printer is offline"));
        assert_eq!(r(&["something-odd-error"]).as_deref(), Some("Printer error"));
    }
}
