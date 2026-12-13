//! The Spool Monitor process (`<agent exe> --spool-monitor`). Native spooler code runs here so a
//! crash cannot take the agent down. One JSON request per stdin line, one JSON answer per stdout line.

use super::{OsPrinter, Outcome, WatchDone};
use serde_json::{json, Value};
use std::collections::HashMap;
use std::io::{BufRead, Write};
use std::panic::{catch_unwind, AssertUnwindSafe};
use std::sync::atomic::{AtomicBool, AtomicUsize, Ordering};
use std::sync::{Arc, Mutex};
use std::thread;
use std::time::{Duration, Instant};

/// One job as the spooler reports it, already reduced to what the watch needs.
#[derive(Debug, Clone, Default)]
pub struct QueueJob {
    pub id: u32,
    pub document: String,
    /// PRINTED or COMPLETE (Windows), completed (CUPS).
    pub done: bool,
    /// DELETING or DELETED (Windows), canceled (CUPS).
    pub removed: bool,
    /// The job's own fault, already mapped to plain language (SRS 8.4).
    pub fault: Option<String>,
    pub total_pages: u32,
    pub pages_printed: u32,
}

pub trait QueueSource: Send + Sync {
    fn list(&self) -> Result<Vec<OsPrinter>, String>;
    fn open(&self, printer: &str) -> Result<Box<dyn PrinterQueue>, String>;
}

pub trait PrinterQueue {
    fn jobs(&mut self) -> Result<Vec<QueueJob>, String>;
    /// The printer's own fault, if any (paper jam, door open, ...).
    fn printer_fault(&mut self) -> Option<String>;
}

pub struct WatchParams {
    pub poll: Duration,
    pub deadline: Duration,
    pub seen_by: Duration,
    pub fault_polls: u32,
    pub stall: Duration,
}

impl Default for WatchParams {
    fn default() -> Self {
        Self {
            poll: Duration::from_millis(500),
            deadline: Duration::from_secs(600),
            seen_by: Duration::from_secs(20),
            fault_polls: 10,
            stall: Duration::from_secs(5),
        }
    }
}

/// SRS 8.3. Locks onto the newest job whose document name contains `matcher` and never falls back
/// to another job. Always returns exactly one result.
pub fn watch(
    queue: &mut dyn PrinterQueue,
    matcher: &str,
    hint: u32,
    p: &WatchParams,
    cancel: &AtomicBool,
    progress: &mut dyn FnMut(u32, u32),
) -> WatchDone {
    let start = Instant::now();
    let matcher = matcher.to_lowercase();
    let mut total = hint;
    let mut last_pages: i64 = -1;
    let mut last_change = start;
    let mut fault_streak = 0;
    let mut read_errors = 0;
    let mut locked: Option<u32> = None;

    let done = |outcome, pages: i64, total, error: Option<String>| WatchDone {
        outcome,
        pages_printed: pages.max(0) as u32,
        total_pages: total,
        error,
    };

    loop {
        if cancel.load(Ordering::Relaxed) {
            return done(Outcome::Aborted, last_pages, total, None);
        }
        if start.elapsed() >= p.deadline {
            return done(Outcome::Timeout, last_pages, total, None);
        }

        let jobs = match queue.jobs() {
            Ok(jobs) => {
                read_errors = 0;
                jobs
            }
            Err(_) => {
                read_errors += 1;
                if read_errors >= 3 {
                    return done(Outcome::Error, last_pages, total, Some("could not read the print queue".into()));
                }
                thread::sleep(p.poll);
                continue;
            }
        };

        let found = match locked {
            Some(id) => jobs.into_iter().find(|j| j.id == id),
            None => jobs.into_iter().filter(|j| j.document.to_lowercase().contains(&matcher)).max_by_key(|j| j.id),
        };

        let Some(job) = found else {
            if locked.is_some() {
                return done(Outcome::LeftQueue, last_pages, total, None);
            }
            if start.elapsed() > p.seen_by {
                return done(Outcome::Unseen, last_pages, total, None);
            }
            thread::sleep(p.poll);
            continue;
        };

        locked = Some(job.id);
        if job.total_pages > 0 {
            total = job.total_pages;
        }
        if i64::from(job.pages_printed) != last_pages {
            last_pages = i64::from(job.pages_printed);
            last_change = Instant::now();
            progress(job.pages_printed, total);
        }

        if job.done {
            return done(Outcome::Completed, i64::from(job.pages_printed.max(total)), total, None);
        }
        if job.removed {
            let outcome = if job.pages_printed < total { Outcome::Cancelled } else { Outcome::Completed };
            return done(outcome, last_pages, total, None);
        }

        // SPM-09: printer-level faults only count while the job is stalled.
        let fault = job.fault.or_else(|| (last_change.elapsed() >= p.stall).then(|| queue.printer_fault()).flatten());
        match fault {
            Some(reason) => {
                fault_streak += 1;
                if fault_streak >= p.fault_polls {
                    return done(Outcome::Error, last_pages, total, Some(reason));
                }
            }
            None => fault_streak = 0,
        }

        thread::sleep(p.poll);
    }
}

/// SPM-07: one page every 50 ms, then completed. For testing without printers.
struct SimSource;

impl QueueSource for SimSource {
    fn list(&self) -> Result<Vec<OsPrinter>, String> {
        Ok(vec![OsPrinter {
            name: "Simulated Printer".into(),
            is_default: true,
            status_text: "ready".into(),
            color: Some(true),
            duplex: Some(true),
            port: Some("SIM:".into()),
            ..Default::default()
        }])
    }

    fn open(&self, _printer: &str) -> Result<Box<dyn PrinterQueue>, String> {
        Err("simulated".into())
    }
}

fn simulate(id: &str, hint: u32, cancel: &AtomicBool, out: &Output) -> WatchDone {
    let total = if hint > 0 { hint } else { 3 };
    for page in 1..=total {
        if cancel.load(Ordering::Relaxed) {
            return WatchDone { outcome: Outcome::Aborted, pages_printed: page - 1, total_pages: total, error: None };
        }
        thread::sleep(Duration::from_millis(50));
        out.send(json!({"id": id, "event": "progress", "pagesPrinted": page, "totalPages": total}));
    }
    WatchDone { outcome: Outcome::Completed, pages_printed: total, total_pages: total, error: None }
}

/// SPM-03: stdout writes are serialized so lines never interleave.
#[derive(Clone)]
struct Output(Arc<Mutex<std::io::Stdout>>);

impl Output {
    fn send(&self, value: Value) {
        let mut out = self.0.lock().unwrap_or_else(|e| e.into_inner());
        let _ = writeln!(out, "{value}");
        let _ = out.flush();
    }
}

fn platform_source() -> Arc<dyn QueueSource> {
    #[cfg(windows)]
    return Arc::new(super::windows::WindowsSource);
    #[cfg(unix)]
    return Arc::new(super::cups::CupsSource);
}

/// Entry point of the `--spool-monitor` process. Exits when stdin closes (SPM-06).
pub fn run() -> ! {
    let simulate_mode = std::env::var("PSVC_MONITOR_SIM").is_ok_and(|v| v == "1" || v == "on");
    let source: Arc<dyn QueueSource> = if simulate_mode { Arc::new(SimSource) } else { platform_source() };
    let out = Output(Arc::new(Mutex::new(std::io::stdout())));
    let watches: Arc<Mutex<HashMap<String, Arc<AtomicBool>>>> = Arc::default();
    let running = Arc::new(AtomicUsize::new(0));

    for line in std::io::stdin().lock().lines() {
        let Ok(line) = line else { break };
        if line.trim().is_empty() {
            continue;
        }
        let Ok(request) = serde_json::from_str::<Value>(&line) else {
            out.send(json!({"ok": false, "error": "bad json"}));
            continue;
        };
        let id = request["id"].as_str().unwrap_or_default().to_string();

        match request["action"].as_str().unwrap_or_default() {
            "ping" => out.send(json!({"id": id, "ok": true, "version": env!("CARGO_PKG_VERSION")})),
            "list" => out.send(match source.list() {
                Ok(printers) => json!({"id": id, "ok": true, "printers": printers}),
                Err(error) => json!({"id": id, "ok": false, "error": error}),
            }),
            "cancel" => {
                let target = request["watchId"].as_str().unwrap_or_default();
                if let Some(flag) = watches.lock().unwrap().get(target) {
                    flag.store(true, Ordering::Relaxed);
                }
                out.send(json!({"id": id, "ok": true}));
            }
            "watch" => {
                let cancel = Arc::new(AtomicBool::new(false));
                watches.lock().unwrap().insert(id.clone(), cancel.clone());
                let (source, out, watches, running) = (source.clone(), out.clone(), watches.clone(), running.clone());
                running.fetch_add(1, Ordering::SeqCst);
                thread::spawn(move || {
                    let result = catch_unwind(AssertUnwindSafe(|| run_watch(&*source, &request, &id, &cancel, &out, simulate_mode)))
                        .unwrap_or_else(|_| WatchDone { outcome: Outcome::Error, pages_printed: 0, total_pages: 0, error: Some("monitor fault".into()) });
                    out.send(json!({
                        "id": id, "event": "done", "outcome": result.outcome, "ok": result.outcome.ok(),
                        "pagesPrinted": result.pages_printed, "totalPages": result.total_pages, "error": result.error,
                    }));
                    watches.lock().unwrap().remove(&id);
                    running.fetch_sub(1, Ordering::SeqCst);
                });
            }
            "print" => out.send(json!({"id": id, "ok": false, "error": "not supported"})),
            _ => out.send(json!({"id": id, "ok": false, "error": "unknown action"})),
        }
    }

    // SPM-06: stdin closed; abort every watch and exit within 2 s.
    for flag in watches.lock().unwrap().values() {
        flag.store(true, Ordering::Relaxed);
    }
    let deadline = Instant::now() + Duration::from_millis(1800);
    while running.load(Ordering::SeqCst) > 0 && Instant::now() < deadline {
        thread::sleep(Duration::from_millis(20));
    }
    std::process::exit(0);
}

fn run_watch(source: &dyn QueueSource, request: &Value, id: &str, cancel: &AtomicBool, out: &Output, sim: bool) -> WatchDone {
    let printer = request["printerName"].as_str().unwrap_or_default();
    let matcher = request["match"].as_str().unwrap_or_default();
    let hint = request["totalPagesHint"].as_u64().unwrap_or(0) as u32;

    if sim {
        return simulate(id, hint, cancel, out);
    }
    let mut queue = match source.open(printer) {
        Ok(queue) => queue,
        Err(_) => {
            return WatchDone { outcome: Outcome::Error, pages_printed: 0, total_pages: hint, error: Some(format!("printer '{printer}' not found")) };
        }
    };
    let mut report = |pages: u32, total: u32| out.send(json!({"id": id, "event": "progress", "pagesPrinted": pages, "totalPages": total}));
    watch(queue.as_mut(), matcher, hint, &WatchParams::default(), cancel, &mut report)
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::collections::VecDeque;

    /// Replays one queue snapshot per poll; the last snapshot repeats.
    struct Script {
        frames: VecDeque<Vec<QueueJob>>,
        printer_fault: Option<String>,
    }

    impl PrinterQueue for Script {
        fn jobs(&mut self) -> Result<Vec<QueueJob>, String> {
            let frame = if self.frames.len() > 1 { self.frames.pop_front().unwrap() } else { self.frames[0].clone() };
            Ok(frame)
        }
        fn printer_fault(&mut self) -> Option<String> {
            self.printer_fault.clone()
        }
    }

    fn job(id: u32, document: &str, printed: u32) -> QueueJob {
        QueueJob { id, document: document.into(), total_pages: 7, pages_printed: printed, ..Default::default() }
    }

    fn fast() -> WatchParams {
        WatchParams {
            poll: Duration::from_millis(1),
            deadline: Duration::from_secs(5),
            seen_by: Duration::from_millis(20),
            fault_polls: 10,
            stall: Duration::from_millis(5),
        }
    }

    fn run(frames: Vec<Vec<QueueJob>>, printer_fault: Option<&str>) -> (WatchDone, Vec<u32>) {
        let mut queue = Script { frames: frames.into(), printer_fault: printer_fault.map(String::from) };
        let mut seen = vec![];
        let result = watch(&mut queue, "PJ-7C2E", 7, &fast(), &AtomicBool::new(false), &mut |p, _| seen.push(p));
        (result, seen)
    }

    #[test]
    fn completes_and_only_tracks_the_tokens_job() {
        // AT-16: another app's job (id 9) prints on the same printer; its pages never show up.
        let other = |p| job(9, "Word - report.docx", p);
        let ours = |p| job(4, "pj-7c2e4a9d-a41f0c.pdf", p);
        let mut finished = ours(7);
        finished.done = true;
        let (result, seen) = run(vec![vec![other(1), ours(0)], vec![other(5), ours(3)], vec![other(9), finished]], None);
        assert_eq!(result.outcome, Outcome::Completed);
        assert_eq!(result.pages_printed, 7);
        assert_eq!(seen, vec![0, 3, 7]);
    }

    #[test]
    fn paper_jam_fails_after_the_debounce() {
        // AT-14: job stalls at page 3 with the printer jammed.
        let (result, _) = run(vec![vec![job(4, "pj-7c2e", 3)]], Some("Paper jam"));
        assert_eq!(result.outcome, Outcome::Error);
        assert_eq!(result.error.as_deref(), Some("Paper jam"));
        assert_eq!(result.pages_printed, 3);
    }

    #[test]
    fn a_brief_fault_that_clears_does_not_fail_the_job() {
        // AT-15: offline for a few polls, then the job finishes.
        let mut offline = job(4, "pj-7c2e", 2);
        offline.fault = Some("Printer is offline".into());
        let mut finished = job(4, "pj-7c2e", 7);
        finished.done = true;
        let frames = vec![offline.clone(), offline.clone(), offline, job(4, "pj-7c2e", 2), finished];
        let (result, _) = run(frames.into_iter().map(|j| vec![j]).collect(), None);
        assert_eq!(result.outcome, Outcome::Completed);
    }

    #[test]
    fn a_job_that_never_appears_is_unseen_not_completed() {
        // AT-17: direct-to-printer drivers bypass the queue.
        let (result, seen) = run(vec![vec![job(9, "someone else", 1)]], None);
        assert_eq!(result.outcome, Outcome::Unseen);
        assert!(seen.is_empty());
    }

    #[test]
    fn deletion_before_the_last_page_is_a_cancel() {
        let mut deleted = job(4, "pj-7c2e", 2);
        deleted.removed = true;
        let (result, _) = run(vec![vec![job(4, "pj-7c2e", 1)], vec![deleted]], None);
        assert_eq!(result.outcome, Outcome::Cancelled);
    }

    #[test]
    fn a_job_that_leaves_the_queue_without_error_succeeded() {
        let (result, _) = run(vec![vec![job(4, "pj-7c2e", 1)], vec![]], None);
        assert_eq!(result.outcome, Outcome::LeftQueue);
        assert!(result.outcome.ok());
    }
}
