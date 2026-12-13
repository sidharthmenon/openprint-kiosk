//! Monitor client (SRS 7.13): runs the Spool Monitor child and matches its answers by id.

use super::{OsPrinter, Outcome, WatchDone};
use serde_json::{json, Value};
use std::collections::{HashMap, VecDeque};
use std::path::PathBuf;
use std::sync::atomic::{AtomicBool, AtomicU64, Ordering};
use std::sync::{Arc, Mutex};
use std::time::{Duration, Instant};
use tokio::io::{AsyncBufReadExt, AsyncWriteExt, BufReader};
use tokio::process::{Child, ChildStdin, Command};
use tokio::sync::{mpsc, oneshot};

const STOPPED: &str = "monitor stopped";
const MAX_STARTS: usize = 5;
const START_WINDOW: Duration = Duration::from_secs(600);

#[derive(Debug)]
pub enum WatchEvent {
    Progress { pages_printed: u32, total_pages: u32 },
    Done(WatchDone),
}

enum Waiter {
    Answer(oneshot::Sender<Result<Value, String>>),
    Watch(mpsc::UnboundedSender<WatchEvent>),
}

type Waiters = Arc<Mutex<HashMap<String, Waiter>>>;

struct Running {
    stdin: ChildStdin,
    child: Child,
    waiters: Waiters,
    dead: Arc<AtomicBool>,
}

pub struct MonitorClient {
    exe: Option<PathBuf>,
    running: tokio::sync::Mutex<Option<Running>>,
    starts: Mutex<VecDeque<Instant>>,
    given_up: AtomicBool,
    next_id: AtomicU64,
}

/// MON-04: every open request and watch ends when the process goes away.
fn fail_all(waiters: &Waiters) {
    for (_, waiter) in waiters.lock().unwrap().drain() {
        match waiter {
            Waiter::Answer(tx) => {
                let _ = tx.send(Err(STOPPED.into()));
            }
            Waiter::Watch(tx) => {
                let done = WatchDone { outcome: Outcome::Error, pages_printed: 0, total_pages: 0, error: Some(STOPPED.into()) };
                let _ = tx.send(WatchEvent::Done(done));
            }
        }
    }
}

fn route(line: &str, waiters: &Waiters) {
    let Ok(message) = serde_json::from_str::<Value>(line) else {
        log::warn!("monitor sent a line that is not JSON");
        return;
    };
    let Some(id) = message["id"].as_str() else {
        log::warn!("monitor answer without id: {message}");
        return;
    };
    let number = |key: &str| message[key].as_u64().unwrap_or(0) as u32;
    let mut waiters = waiters.lock().unwrap();
    match message["event"].as_str() {
        Some("progress") => {
            if let Some(Waiter::Watch(tx)) = waiters.get(id) {
                let _ = tx.send(WatchEvent::Progress { pages_printed: number("pagesPrinted"), total_pages: number("totalPages") });
            }
        }
        Some("done") => {
            if let Some(Waiter::Watch(tx)) = waiters.remove(id) {
                let outcome = serde_json::from_value(message["outcome"].clone()).unwrap_or(Outcome::Error);
                let error = message["error"].as_str().map(String::from);
                let _ = tx.send(WatchEvent::Done(WatchDone { outcome, pages_printed: number("pagesPrinted"), total_pages: number("totalPages"), error }));
            }
        }
        _ => {
            if let Some(Waiter::Answer(tx)) = waiters.remove(id) {
                let answer = if message["ok"] == true { Ok(message) } else { Err(message["error"].as_str().unwrap_or("monitor error").to_string()) };
                let _ = tx.send(answer);
            }
        }
    }
}

impl MonitorClient {
    pub fn new(exe: Option<PathBuf>) -> Self {
        Self { exe, running: Default::default(), starts: Default::default(), given_up: AtomicBool::new(false), next_id: AtomicU64::new(1) }
    }

    /// False once the restart cap is hit or the monitor is switched off ("Live progress unavailable").
    pub fn available(&self) -> bool {
        self.exe.is_some() && !self.given_up.load(Ordering::Relaxed)
    }

    fn start(&self) -> Result<Running, String> {
        let exe = self.exe.as_ref().ok_or("monitor is off")?;
        {
            let mut starts = self.starts.lock().unwrap();
            starts.retain(|t| t.elapsed() < START_WINDOW);
            if starts.len() >= MAX_STARTS {
                self.given_up.store(true, Ordering::Relaxed);
                return Err("Live progress unavailable".into());
            }
            starts.push_back(Instant::now());
        }

        let mut command = Command::new(exe);
        command.arg("--spool-monitor").stdin(std::process::Stdio::piped()).stdout(std::process::Stdio::piped()).stderr(std::process::Stdio::piped()).kill_on_drop(true);
        #[cfg(windows)]
        command.creation_flags(0x0800_0000); // CREATE_NO_WINDOW
        let mut child = command.spawn().map_err(|e| format!("could not start the spool monitor: {e}"))?;

        let waiters: Waiters = Arc::default();
        let dead = Arc::new(AtomicBool::new(false));
        let stdout = child.stdout.take().expect("piped stdout");
        let stderr = child.stderr.take().expect("piped stderr");
        let (reader_waiters, reader_dead) = (waiters.clone(), dead.clone());
        tokio::spawn(async move {
            let mut lines = BufReader::new(stdout).lines();
            while let Ok(Some(line)) = lines.next_line().await {
                route(&line, &reader_waiters);
            }
            reader_dead.store(true, Ordering::Relaxed);
            fail_all(&reader_waiters);
        });
        tokio::spawn(async move {
            let mut lines = BufReader::new(stderr).lines();
            while let Ok(Some(line)) = lines.next_line().await {
                log::info!("monitor: {line}");
            }
        });
        let stdin = child.stdin.take().expect("piped stdin");
        Ok(Running { stdin, child, waiters, dead })
    }

    async fn send(&self, mut message: Value, waiter: Waiter) -> Result<String, String> {
        if self.given_up.load(Ordering::Relaxed) {
            return Err("Live progress unavailable".into());
        }
        let id = self.next_id.fetch_add(1, Ordering::Relaxed).to_string();
        message["id"] = id.clone().into();

        let mut guard = self.running.lock().await;
        if guard.as_ref().is_some_and(|r| r.dead.load(Ordering::Relaxed)) {
            *guard = None;
        }
        if guard.is_none() {
            *guard = Some(self.start()?);
        }
        let running = guard.as_mut().expect("started");
        running.waiters.lock().unwrap().insert(id.clone(), waiter);
        let line = format!("{message}\n");
        if running.stdin.write_all(line.as_bytes()).await.is_err() || running.stdin.flush().await.is_err() {
            running.dead.store(true, Ordering::Relaxed);
            fail_all(&running.waiters);
            return Err(STOPPED.into());
        }
        Ok(id)
    }

    async fn request(&self, message: Value, within: Duration) -> Result<Value, String> {
        let (tx, rx) = oneshot::channel();
        self.send(message, Waiter::Answer(tx)).await?;
        match tokio::time::timeout(within, rx).await {
            Ok(Ok(answer)) => answer,
            Ok(Err(_)) => Err(STOPPED.into()),
            Err(_) => Err("monitor did not answer".into()),
        }
    }

    pub async fn list(&self) -> Result<Vec<OsPrinter>, String> {
        let answer = self.request(json!({ "action": "list" }), Duration::from_secs(15)).await?;
        serde_json::from_value(answer["printers"].clone()).map_err(|e| e.to_string())
    }

    /// Starts a watch; call before the print engine runs so a fast job is not missed.
    pub async fn watch(&self, printer: &str, matcher: &str, total_pages_hint: u32) -> Result<(String, mpsc::UnboundedReceiver<WatchEvent>), String> {
        let (tx, rx) = mpsc::unbounded_channel();
        let message = json!({ "action": "watch", "printerName": printer, "match": matcher, "totalPagesHint": total_pages_hint });
        let id = self.send(message, Waiter::Watch(tx)).await?;
        Ok((id, rx))
    }

    pub async fn cancel(&self, watch_id: &str) {
        let _ = self.request(json!({ "action": "cancel", "watchId": watch_id }), Duration::from_secs(2)).await;
    }

    /// MON-05: a running monitor that does not answer a ping within 5 s is killed.
    pub async fn ping(&self) {
        let running = self.running.lock().await.as_ref().is_some_and(|r| !r.dead.load(Ordering::Relaxed));
        if !running || self.request(json!({ "action": "ping" }), Duration::from_secs(5)).await.is_ok() {
            return;
        }
        log::warn!("spool monitor did not answer a ping; restarting it on next use");
        if let Some(mut stale) = self.running.lock().await.take() {
            let _ = stale.child.kill().await;
            fail_all(&stale.waiters);
        }
    }
}
