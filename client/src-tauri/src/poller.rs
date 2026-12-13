//! Job Poller and print workers (SRS 7.6). One worker per printer prints one job at a time,
//! so a slow printer never holds up the others.

use crate::api::ApiError;
use crate::core::Core;
use crate::ledger::{now, Entry, State};
use crate::monitor::Outcome;
use crate::prepare::{self, Prepared};
use crate::{dispatch, printers};
use reqwest::Method;
use serde::{Deserialize, Serialize};
use serde_json::json;
use sha2::{Digest, Sha256};
use std::collections::{HashMap, HashSet};
use std::sync::{Arc, Mutex};
use std::time::{Duration, Instant};
use tokio::sync::mpsc;

/// Fallback tick: heartbeat, re-send `printed`, fetch jobs. Pushes wake the poller sooner.
const POLL: Duration = Duration::from_secs(30);

#[derive(Debug, Clone, Deserialize)]
#[serde(rename_all = "camelCase")]
pub struct Settings {
    pub color: String,
    pub copies: u32,
    pub sides: String,
    pub page_range: Option<String>,
    /// The shop's separator sheets; servers that predate the setting send none.
    #[serde(default = "prepare::one")]
    pub separators_before: u32,
    #[serde(default = "prepare::one")]
    pub separators_after: u32,
}

#[derive(Debug, Clone, Deserialize)]
#[serde(rename_all = "camelCase")]
pub struct Job {
    pub order_id: String,
    pub doc_id: String,
    pub name: String,
    pub sha256: Option<String>,
    pub settings: Settings,
    pub printer_name: Option<String>,
    /// The page count the customer's browser reported, which the price was worked out from.
    #[serde(default)]
    pub pages_declared: Option<u32>,
}

/// `agentEvent` for the window (SRS 7.16).
#[derive(Debug, Clone, Default, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct AgentEvent {
    #[serde(rename = "type")]
    pub kind: &'static str,
    pub order_id: String,
    pub doc_id: String,
    pub name: String,
    pub pages: Option<u32>,
    pub pages_printed: Option<u32>,
    pub total_pages: Option<u32>,
    pub reason: Option<String>,
}

impl AgentEvent {
    fn new(kind: &'static str, job: &Job) -> Self {
        Self { kind, order_id: job.order_id.clone(), doc_id: job.doc_id.clone(), name: job.name.clone(), ..Default::default() }
    }
}

type Queued = Arc<Mutex<HashSet<String>>>;

pub async fn run(core: Arc<Core>, session: u64) {
    let mut workers: HashMap<String, mpsc::UnboundedSender<Job>> = HashMap::new();
    let queued: Queued = Arc::default();
    let mut ticks = tokio::time::interval(POLL);
    ticks.set_missed_tick_behavior(tokio::time::MissedTickBehavior::Skip);
    let mut session_changes = core.session_watch();

    loop {
        tokio::select! {
            _ = ticks.tick() => {}
            _ = core.wake.notified() => {}
            _ = session_changes.changed() => {}
        }
        if !core.session_alive(session) {
            break;
        }
        // A tick runs to the end before the next starts, so ticks never overlap.
        tick(&core, &mut workers, &queued).await;
    }
    log::info!("poller stopped");
}

async fn tick(core: &Arc<Core>, workers: &mut HashMap<String, mpsc::UnboundedSender<Job>>, queued: &Queued) {
    if let Err(ApiError::SignedOut) = core.call(Method::POST, "agent/heartbeat", None).await {
        return;
    }
    resend_printed(core).await;

    let Ok(answer) = core.call(Method::GET, "agent/jobs", None).await else { return };
    let jobs: Vec<Job> = serde_json::from_value(answer).unwrap_or_default();
    if jobs.is_empty() {
        return;
    }
    if let Ok(cloud) = core.call(Method::GET, "agent/printers", None).await
        && let Ok(cloud) = serde_json::from_value(cloud)
    {
        *core.cloud_printers.lock().unwrap() = cloud;
    }
    if core.os_printers.lock().unwrap().is_empty()
        && let Ok(os) = core.monitor.list().await
    {
        *core.os_printers.lock().unwrap() = os;
    }

    for job in jobs {
        if core.ledger.lock().unwrap().skips(&job.doc_id, now()) || queued.lock().unwrap().contains(&job.doc_id) {
            continue;
        }
        let os = core.os_printers.lock().unwrap().clone();
        let cloud = core.cloud_printers.lock().unwrap().clone();
        match printers::select(&os, &cloud, job.printer_name.as_deref()) {
            Err(reason) => fail(core, &job, &reason, false).await,
            Ok(printer) => {
                queued.lock().unwrap().insert(job.doc_id.clone());
                let worker = workers.entry(printer.clone()).or_insert_with(|| spawn_worker(core.clone(), printer.clone(), queued.clone()));
                if let Err(mpsc::error::SendError(job)) = worker.send(job) {
                    let fresh = spawn_worker(core.clone(), printer.clone(), queued.clone());
                    let _ = fresh.send(job);
                    workers.insert(printer, fresh);
                }
            }
        }
    }
}

fn spawn_worker(core: Arc<Core>, printer: String, queued: Queued) -> mpsc::UnboundedSender<Job> {
    let (tx, mut rx) = mpsc::unbounded_channel::<Job>();
    tokio::spawn(async move {
        while let Some(job) = rx.recv().await {
            // POL-06: a panic in one job is a failure of that job, not of the worker.
            if let Err(e) = tokio::spawn(print_job(core.clone(), printer.clone(), job.clone())).await {
                log::error!("print worker crashed on {}: {e}", job.doc_id);
                fail(&core, &job, "internal error", false).await;
            }
            queued.lock().unwrap().remove(&job.doc_id);
        }
    });
    tx
}

fn doc_path(order_id: &str, doc_id: &str, action: &str) -> String {
    format!("agent/orders/{order_id}/documents/{doc_id}/{action}")
}

async fn print_job(core: Arc<Core>, printer: String, job: Job) {
    let download = match core.download(&doc_path(&job.order_id, &job.doc_id, "file")).await {
        Ok(download) => download,
        Err(ApiError::Status(404, _)) => return missing(&core, &job, "file is no longer on the server").await,
        Err(e) => return log::warn!("download of {} failed, retrying next tick: {e:?}", job.doc_id),
    };
    let expected = job.sha256.clone().or(download.sha256.clone()).map(|h| h.to_lowercase());
    let actual: String = Sha256::digest(&download.bytes).iter().map(|b| format!("{b:02x}")).collect();
    if expected.is_some_and(|e| e != actual) {
        return fail(&core, &job, "file damaged in transfer", false).await;
    }

    // LED-01: on disk before `started` goes out.
    let attempts = core.ledger.lock().unwrap().get(&job.doc_id).map_or(0, |e| e.attempts);
    let mut entry = Entry::new(State::Printing, &job.order_id);
    entry.attempts = attempts;
    if let Err(e) = core.ledger.lock().unwrap().set(&job.doc_id, entry) {
        return log::error!("ledger write failed, not printing {}: {e}", job.doc_id);
    }
    let _ = core.call(Method::POST, &doc_path(&job.order_id, &job.doc_id, "started"), None).await;
    core.emit("agent-event", AgentEvent::new("started", &job));

    let duplex_capable = core.cloud_printers.lock().unwrap().iter().find(|p| p.name == printer).is_none_or(|p| p.duplex);
    let request = prepare::Request {
        color: job.settings.color.clone(),
        copies: job.settings.copies,
        sides: job.settings.sides.clone(),
        page_range: job.settings.page_range.clone(),
        duplex_capable,
        separators_before: job.settings.separators_before,
        separators_after: job.settings.separators_after,
    };
    let exe = std::env::current_exe().unwrap_or_default();
    let prepared = match prepare::prepare_isolated(&exe, &download.bytes, &request).await {
        Ok(prepared) => prepared,
        Err(reason) => return fail(&core, &job, &reason, false).await,
    };
    drop(download);
    if let Some(reason) = priced_too_low(prepared.source_pages, job.pages_declared) {
        // A retry would fail the same way: leave it to staff (cancel, or settle the difference).
        return fail(&core, &job, &reason, true).await;
    }

    let mut last_sent = Instant::now() - Duration::from_secs(2);
    let progress_core = core.clone();
    let progress_job = job.clone();
    let on_progress = move |pages_printed: u32, total_pages: u32| {
        let mut event = AgentEvent::new("progress", &progress_job);
        (event.pages_printed, event.total_pages) = (Some(pages_printed), Some(total_pages));
        progress_core.emit("agent-event", event);
        // At most one call per second per document; a skipped value is overtaken by the next.
        if last_sent.elapsed() >= Duration::from_secs(1) {
            last_sent = Instant::now();
            tokio::spawn(send_progress(progress_core.clone(), progress_job.clone(), pages_printed, total_pages));
        }
    };

    let outcome = dispatch::dispatch(&core.monitor, &printer, &prepared, &job.doc_id, on_progress).await;
    match outcome {
        Err(reason) => fail(&core, &job, &reason, false).await,
        Ok(None) => succeed(&core, &job, &printer, &prepared).await,
        Ok(Some(done)) => match done.outcome {
            Outcome::Completed => {
                send_progress(core.clone(), job.clone(), done.pages_printed, done.total_pages).await;
                succeed(&core, &job, &printer, &prepared).await;
            }
            Outcome::LeftQueue => succeed(&core, &job, &printer, &prepared).await,
            Outcome::Unseen | Outcome::Timeout => {
                log::warn!("{}: spool outcome {:?}, counting as printed", job.doc_id, done.outcome);
                succeed(&core, &job, &printer, &prepared).await;
            }
            Outcome::Cancelled => fail(&core, &job, "print was cancelled at the printer", false).await,
            Outcome::Aborted => fail(&core, &job, "printing was interrupted", false).await,
            Outcome::Error => {
                let reason = match done.error.as_deref() {
                    Some("monitor stopped") | None => "lost track of the print job".to_string(),
                    Some(reason) => reason.to_string(),
                };
                let reason = if done.pages_printed > 0 { format!("{reason} after {} pages", done.pages_printed) } else { reason };
                // POL-04: paper already came out, so a person decides whether to reprint.
                fail(&core, &job, &reason, done.pages_printed > 0).await;
            }
        },
    }
}

async fn send_progress(core: Arc<Core>, job: Job, pages_printed: u32, total_pages: u32) {
    let body = json!({ "pagesPrinted": pages_printed, "totalPages": total_pages });
    let _ = core.call(Method::POST, &doc_path(&job.order_id, &job.doc_id, "progress"), Some(&body)).await;
}

async fn succeed(core: &Arc<Core>, job: &Job, printer: &str, prepared: &Prepared) {
    let mut entry = Entry::new(State::Printed, &job.order_id);
    entry.pages = prepared.pages_per_copy;
    entry.printer_name = Some(printer.to_string());
    if let Err(e) = core.ledger.lock().unwrap().set(&job.doc_id, entry.clone()) {
        log::error!("ledger write failed for {}: {e}", job.doc_id);
    }
    send_printed(core, &job.doc_id, entry).await;
    let mut event = AgentEvent::new("printed", job);
    event.pages = Some(prepared.pages_per_copy);
    core.emit("agent-event", event);
}

/// `printed` is the one guaranteed report: re-sent every tick until the server accepts it.
async fn send_printed(core: &Core, doc_id: &str, entry: Entry) {
    let body = json!({ "pages": entry.pages, "printerName": entry.printer_name });
    match core.call(Method::POST, &doc_path(&entry.order_id, doc_id, "printed"), Some(&body)).await {
        Ok(_) | Err(ApiError::Status(404 | 409, _)) => {
            let reported = Entry { state: State::Reported, ..entry };
            if let Err(e) = core.ledger.lock().unwrap().set(doc_id, reported) {
                log::error!("ledger write failed for {doc_id}: {e}");
            }
        }
        Err(e) => log::warn!("printed for {doc_id} not delivered yet: {e:?}"),
    }
}

pub async fn resend_printed(core: &Core) {
    let pending: Vec<(String, Entry)> = {
        let ledger = core.ledger.lock().unwrap();
        ledger.list().filter(|(_, e)| e.state == State::Printed).map(|(id, e)| (id.clone(), e.clone())).collect()
    };
    for (doc_id, entry) in pending {
        send_printed(core, &doc_id, entry).await;
    }
}

/// Failure path: ledger first, then `failed` (3 tries, 1 s apart), then the window and an OS notice.
async fn fail(core: &Arc<Core>, job: &Job, reason: &str, needs_operator: bool) {
    let reason: String = reason.chars().take(200).collect();
    log::warn!("{} failed: {reason}", job.doc_id);
    let attempts = core.ledger.lock().unwrap().get(&job.doc_id).map_or(0, |e| e.attempts) + 1;
    let mut entry = Entry::new(State::Failed, &job.order_id);
    entry.attempts = attempts;
    entry.last_error = Some(reason.clone());
    entry.needs_operator = needs_operator;
    if let Err(e) = core.ledger.lock().unwrap().set(&job.doc_id, entry) {
        log::error!("ledger write failed for {}: {e}", job.doc_id);
    }

    let path = doc_path(&job.order_id, &job.doc_id, "failed");
    for attempt in 0..3 {
        match core.call(Method::POST, &path, Some(&json!({ "reason": reason }))).await {
            Err(ApiError::Network(_)) | Err(ApiError::Status(500..=599, _)) if attempt < 2 => tokio::time::sleep(Duration::from_secs(1)).await,
            _ => break,
        }
    }
    let mut event = AgentEvent::new("print-failed", job);
    event.reason = Some(reason.clone());
    core.emit("agent-event", event);
    core.notify(&format!("Could not print {}", job.name), &reason);
}

async fn missing(core: &Arc<Core>, job: &Job, reason: &str) {
    let _ = core.call(Method::POST, &doc_path(&job.order_id, &job.doc_id, "missing"), Some(&json!({ "reason": reason }))).await;
    let mut event = AgentEvent::new("file-missing", job);
    event.reason = Some(reason.into());
    core.emit("agent-event", event);
    core.notify(&format!("File missing: {}", job.name), reason);
}

/// Never print more pages than the customer paid for: a tampered browser could under-report the count.
fn priced_too_low(source_pages: u32, pages_declared: Option<u32>) -> Option<String> {
    let declared = pages_declared?;
    (source_pages > declared).then(|| format!("document has {source_pages} pages but was priced for {declared}"))
}

#[cfg(test)]
mod tests {
    use super::{priced_too_low, Settings};

    #[test]
    fn separators_default_to_one_when_the_server_sends_none() {
        let old: Settings = serde_json::from_value(serde_json::json!({ "color": "bw", "copies": 1, "sides": "single", "pageRange": null })).unwrap();
        assert_eq!((old.separators_before, old.separators_after), (1, 1));
        let set: Settings = serde_json::from_value(serde_json::json!({ "color": "bw", "copies": 1, "sides": "single", "pageRange": null, "separatorsBefore": 0, "separatorsAfter": 2 })).unwrap();
        assert_eq!((set.separators_before, set.separators_after), (0, 2));
    }

    #[test]
    fn refuses_more_pages_than_were_priced() {
        assert_eq!(priced_too_low(50, Some(1)).as_deref(), Some("document has 50 pages but was priced for 1"));
        assert_eq!(priced_too_low(3, Some(3)), None);
        assert_eq!(priced_too_low(2, Some(3)), None);
        assert_eq!(priced_too_low(9, None), None);
    }
}
