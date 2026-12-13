//! Print Dispatcher (SRS 7.10): hands one prepared PDF to one printer and follows the spool job.

use crate::config::Config;
use crate::monitor::client::{MonitorClient, WatchEvent};
use crate::monitor::WatchDone;
use crate::prepare::Prepared;
use std::path::Path;
use std::time::{Duration, SystemTime};
use tokio::process::Command;

const ENGINE_TIMEOUT: Duration = Duration::from_secs(120);
const SPOOL_MAX_AGE: Duration = Duration::from_secs(3600);

/// `pj-` + first 8 hex digits of the docId + `-` + 6 random hex digits.
pub fn job_token(doc_id: &str) -> String {
    let prefix: String = doc_id.chars().filter(char::is_ascii_hexdigit).take(8).collect::<String>().to_lowercase();
    let [a, b, c]: [u8; 3] = rand::random();
    format!("pj-{prefix}-{a:02x}{b:02x}{c:02x}")
}

/// Returns the spool outcome, or `None` when the monitor is off (engine success is success).
pub async fn dispatch(
    monitor: &MonitorClient,
    printer: &str,
    prepared: &Prepared,
    doc_id: &str,
    mut on_progress: impl FnMut(u32, u32),
) -> Result<Option<WatchDone>, String> {
    let token = job_token(doc_id);
    let dir = Config::spool_dir();
    let path = dir.join(format!("{token}.pdf"));
    tokio::fs::create_dir_all(&dir).await.map_err(|e| format!("could not write the print file: {e}"))?;
    tokio::fs::write(&path, &prepared.pdf).await.map_err(|e| format!("could not write the print file: {e}"))?;

    // Watch first, so a fast job is not missed.
    let watch = match monitor.available() {
        true => monitor.watch(printer, &token, prepared.total_pages).await.inspect_err(|e| log::warn!("no live progress: {e}")).ok(),
        false => None,
    };
    let engine = run_engine(printer, &path, &token, prepared).await;
    if let Err(e) = tokio::fs::remove_file(&path).await {
        log::warn!("could not delete spool file: {e}");
    }

    if let Err(detail) = engine {
        if let Some((id, _)) = &watch {
            monitor.cancel(id).await;
        }
        return Err(format!("printer did not accept the job ({detail})"));
    }
    let Some((_, mut events)) = watch else { return Ok(None) };
    while let Some(event) = events.recv().await {
        match event {
            WatchEvent::Progress { pages_printed, total_pages } => on_progress(pages_printed, total_pages),
            WatchEvent::Done(done) => return Ok(Some(done)),
        }
    }
    Ok(None)
}

#[cfg(windows)]
fn engine_command(printer: &str, path: &Path, _token: &str, p: &Prepared) -> Command {
    let sumatra = std::env::current_exe().ok().and_then(|exe| exe.parent().map(|d| d.join("SumatraPDF.exe"))).unwrap_or_default();
    // Copies are already laid out in the PDF.
    let settings = format!("{},{}", if p.mono { "monochrome" } else { "color" }, if p.duplex { "duplexlong" } else { "simplex" });
    let mut command = Command::new(sumatra);
    // The token is in the file name, which Sumatra uses as the spool document name.
    command.arg("-print-to").arg(printer).arg("-print-settings").arg(settings).arg("-silent").arg(path);
    command.creation_flags(0x0800_0000); // CREATE_NO_WINDOW
    command
}

#[cfg(unix)]
fn engine_command(printer: &str, path: &Path, token: &str, p: &Prepared) -> Command {
    let mut command = Command::new("lp");
    command.arg("-d").arg(printer).arg("-t").arg(token); // copies are already laid out in the PDF
    command.arg("-o").arg(if p.duplex { "sides=two-sided-long-edge" } else { "sides=one-sided" });
    command.arg("-o").arg(if p.mono { "print-color-mode=monochrome" } else { "print-color-mode=color" });
    if p.mono {
        command.arg("-o").arg("ColorModel=Gray");
    }
    command.arg("--").arg(path);
    command
}

/// DSP-01: the engine never shows a dialog. Exit 0 within 120 s means the spooler took the job.
async fn run_engine(printer: &str, path: &Path, token: &str, prepared: &Prepared) -> Result<(), String> {
    let mut command = engine_command(printer, path, token, prepared);
    command.stdin(std::process::Stdio::null()).stdout(std::process::Stdio::null()).stderr(std::process::Stdio::piped()).kill_on_drop(true);
    match tokio::time::timeout(ENGINE_TIMEOUT, command.output()).await {
        Err(_) => Err("no answer within 120 s".into()),
        Ok(Err(e)) => {
            log::error!("print engine did not start: {e}");
            Err("print engine missing".into())
        }
        Ok(Ok(out)) if out.status.success() => Ok(()),
        Ok(Ok(out)) => {
            // Logged locally only; the cloud gets the exit code, never paths (REP-02).
            log::error!("print engine failed: {}", String::from_utf8_lossy(&out.stderr).trim());
            Err(format!("exit code {}", out.status.code().unwrap_or(-1)))
        }
    }
}

/// DSP-04 / Housekeeper: spool files older than 60 min are leftovers from a crash.
pub fn sweep_spool_dir() {
    let Ok(entries) = std::fs::read_dir(Config::spool_dir()) else { return };
    for entry in entries.flatten() {
        let old = entry.metadata().and_then(|m| m.modified()).is_ok_and(|t| SystemTime::now().duration_since(t).unwrap_or_default() > SPOOL_MAX_AGE);
        if old {
            let _ = std::fs::remove_file(entry.path());
        }
    }
}

#[cfg(test)]
mod tests {
    use super::job_token;

    #[test]
    fn token_format() {
        let token = job_token("7C2E4A9D-0000-7000-8000-000000000000");
        assert!(token.starts_with("pj-7c2e4a9d-"), "{token}");
        assert_eq!(token.len(), "pj-7c2e4a9d-a41f0c".len());
        assert_ne!(token, job_token("7C2E4A9D-0000-7000-8000-000000000000"));
    }
}
