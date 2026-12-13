//! Printer selection and inventory (SRS 7.11).

use crate::monitor::OsPrinter;
use serde::{Deserialize, Serialize};
use serde_json::{json, Value};

/// The cloud's view of one printer: the operator's switches live here.
#[derive(Debug, Clone, Default, Serialize, Deserialize, PartialEq)]
#[serde(rename_all = "camelCase", default)]
pub struct CloudPrinter {
    pub name: String,
    pub duplex: bool,
    pub enabled: bool,
}

pub fn is_virtual(printer: &OsPrinter) -> bool {
    let name = printer.name.to_lowercase();
    let port = printer.port.as_deref().unwrap_or("").to_uppercase();
    ["microsoft print to pdf", "microsoft xps document writer", "adobe pdf"].contains(&name.as_str())
        || name.contains("onenote")
        || name == "fax"
        || port == "FILE:"
        || port == "PORTPROMPT:"
}

/// Picks the printer for one job. A named printer is never substituted, because the cloud
/// chose it for its capabilities (AT-10). Virtual printers are never used (AT-11).
pub fn select(os: &[OsPrinter], cloud: &[CloudPrinter], wanted: Option<&str>) -> Result<String, String> {
    let disabled = |name: &str| cloud.iter().any(|c| c.name == name && !c.enabled);
    let usable: Vec<&OsPrinter> = os.iter().filter(|p| !is_virtual(p) && !disabled(&p.name)).collect();

    if let Some(wanted) = wanted {
        return usable
            .iter()
            .find(|p| p.name == wanted)
            .map(|p| p.name.clone())
            .ok_or_else(|| format!("printer '{wanted}' is not available on this PC"));
    }
    usable
        .iter()
        .find(|p| p.is_default)
        .or(usable.first())
        .map(|p| p.name.clone())
        .ok_or_else(|| "no printer available".to_string())
}

/// Body for `POST /agent/printers`: OS order numbering; the server keeps operator switches
/// for printers it already knows and marks missing ones as not seen (INV-01).
pub fn sync_body(os: &[OsPrinter]) -> Value {
    let printers: Vec<Value> = os
        .iter()
        .enumerate()
        .map(|(i, p)| {
            let mut entry = json!({ "name": p.name, "number": i + 1, "enabled": !is_virtual(p) });
            if let Some(color) = p.color {
                entry["color"] = color.into();
            }
            if let Some(duplex) = p.duplex {
                entry["duplex"] = duplex.into();
            }
            entry
        })
        .collect();
    json!({ "printers": printers })
}

#[cfg(test)]
mod tests {
    use super::*;

    fn os(name: &str, is_default: bool) -> OsPrinter {
        OsPrinter { name: name.into(), is_default, ..Default::default() }
    }

    #[test]
    fn at10_named_printer_missing_is_not_substituted() {
        let printers = [os("Office Laser", true)];
        assert_eq!(select(&printers, &[], Some("Colour A3")).unwrap_err(), "printer 'Colour A3' is not available on this PC");
        assert_eq!(select(&printers, &[], Some("Office Laser")).unwrap(), "Office Laser");
    }

    #[test]
    fn at11_virtual_printers_are_ignored_even_as_default() {
        let mut file_port = os("Save as file", false);
        file_port.port = Some("FILE:".into());
        let printers = [os("Microsoft Print to PDF", true), file_port, os("Send To OneNote 2016", false), os("HP LaserJet", false)];
        assert_eq!(select(&printers, &[], None).unwrap(), "HP LaserJet");
    }

    #[test]
    fn operator_disabled_printers_are_skipped() {
        let printers = [os("A", true), os("B", false)];
        let cloud = [CloudPrinter { name: "A".into(), enabled: false, ..Default::default() }];
        assert_eq!(select(&printers, &cloud, None).unwrap(), "B");
        assert_eq!(select(&[os("A", true)], &cloud, None).unwrap_err(), "no printer available");
    }

    #[test]
    fn sync_numbers_in_os_order_and_disables_virtual() {
        let body = sync_body(&[os("Microsoft Print to PDF", false), os("HP", true)]);
        assert_eq!(body["printers"][0]["enabled"], false);
        assert_eq!(body["printers"][1]["number"], 2);
        assert!(body["printers"][1].get("color").is_none(), "unknown capability left to the server default");
    }
}
