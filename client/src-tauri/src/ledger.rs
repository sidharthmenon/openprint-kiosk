//! Print Ledger (SRS 7.7): what this PC already did, so a restart never loses or repeats a report.

use crate::state::save_json_atomic;
use serde::{Deserialize, Serialize};
use std::collections::BTreeMap;
use std::path::PathBuf;
use std::time::{SystemTime, UNIX_EPOCH};

pub const RETRY_AFTER_SECS: u64 = 60;
pub const MAX_ATTEMPTS: u32 = 5;
const KEEP_REPORTED_SECS: u64 = 7 * 24 * 3600;

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum State {
    Printing,
    Printed,
    Reported,
    Failed,
}

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
#[serde(rename_all = "camelCase")]
pub struct Entry {
    pub state: State,
    pub order_id: String,
    #[serde(default)]
    pub pages: u32,
    #[serde(default)]
    pub printer_name: Option<String>,
    #[serde(default)]
    pub attempts: u32,
    #[serde(default)]
    pub last_error: Option<String>,
    /// POL-04: a fault after paper came out waits for the operator's Retry.
    #[serde(default)]
    pub needs_operator: bool,
    pub at: u64,
}

impl Entry {
    pub fn new(state: State, order_id: &str) -> Self {
        Self { state, order_id: order_id.into(), pages: 0, printer_name: None, attempts: 0, last_error: None, needs_operator: false, at: now() }
    }
}

pub fn now() -> u64 {
    SystemTime::now().duration_since(UNIX_EPOCH).map(|d| d.as_secs()).unwrap_or(0)
}

pub struct Ledger {
    path: PathBuf,
    entries: BTreeMap<String, Entry>,
}

impl Ledger {
    pub fn load(path: PathBuf) -> Self {
        let entries = match std::fs::read(&path) {
            Ok(bytes) => serde_json::from_slice(&bytes).unwrap_or_else(|e| {
                log::error!("ledger unreadable ({e}); keeping it as .bad and starting empty");
                let _ = std::fs::rename(&path, path.with_extension("bad"));
                BTreeMap::new()
            }),
            Err(_) => BTreeMap::new(),
        };
        Self { path, entries }
    }

    pub fn get(&self, doc_id: &str) -> Option<&Entry> {
        self.entries.get(doc_id)
    }

    pub fn list(&self) -> impl Iterator<Item = (&String, &Entry)> {
        self.entries.iter()
    }

    /// LED-01: returns only once the change is on disk.
    pub fn set(&mut self, doc_id: &str, mut entry: Entry) -> std::io::Result<()> {
        entry.at = now();
        self.entries.insert(doc_id.into(), entry);
        self.save()
    }

    pub fn delete(&mut self, doc_id: &str) -> std::io::Result<()> {
        if self.entries.remove(doc_id).is_some() {
            return self.save();
        }
        Ok(())
    }

    /// Startup: unfinished prints print again (LED-02 prefers a duplicate over a lost print).
    pub fn recover(&mut self) -> std::io::Result<()> {
        let cutoff = now().saturating_sub(KEEP_REPORTED_SECS);
        self.entries.retain(|_, e| e.state != State::Printing && !(e.state == State::Reported && e.at < cutoff));
        self.save()
    }

    /// DM-04: the ledger is the only thing that stops a listed job from printing again.
    pub fn skips(&self, doc_id: &str, now: u64) -> bool {
        match self.entries.get(doc_id) {
            None => false,
            Some(e) if e.state == State::Failed => {
                e.needs_operator || e.attempts >= MAX_ATTEMPTS || now < e.at + RETRY_AFTER_SECS
            }
            Some(_) => true,
        }
    }

    fn save(&self) -> std::io::Result<()> {
        save_json_atomic(&self.path, &self.entries)
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn ledger() -> Ledger {
        static NEXT: std::sync::atomic::AtomicU32 = std::sync::atomic::AtomicU32::new(0);
        let n = NEXT.fetch_add(1, std::sync::atomic::Ordering::Relaxed);
        let dir = std::env::temp_dir().join(format!("ledger-test-{}-{n}", std::process::id()));
        let _ = std::fs::remove_dir_all(&dir);
        Ledger::load(dir.join("print-ledger.json"))
    }

    #[test]
    fn recover_reprints_unfinished_and_keeps_unreported() {
        let mut l = ledger();
        l.set("a", Entry::new(State::Printing, "o")).unwrap();
        l.set("b", Entry::new(State::Printed, "o")).unwrap();
        l.set("c", Entry::new(State::Reported, "o")).unwrap();
        l.entries.get_mut("c").unwrap().at = 0;
        l.recover().unwrap();
        assert!(l.get("a").is_none());
        assert!(l.get("b").is_some());
        assert!(l.get("c").is_none());
        let reloaded = Ledger::load(l.path.clone());
        assert_eq!(reloaded.entries.len(), 1);
    }

    #[test]
    fn skip_rules_follow_dm04() {
        let mut l = ledger();
        let t = now();
        assert!(!l.skips("new", t));
        l.set("p", Entry::new(State::Printed, "o")).unwrap();
        assert!(l.skips("p", t));
        let mut failed = Entry::new(State::Failed, "o");
        failed.attempts = 1;
        l.set("f", failed.clone()).unwrap();
        assert!(l.skips("f", t), "younger than 60 s");
        assert!(!l.skips("f", t + RETRY_AFTER_SECS), "retried after 60 s");
        failed.attempts = MAX_ATTEMPTS;
        l.set("f", failed.clone()).unwrap();
        assert!(l.skips("f", t + 3600), "waits for operator after 5 attempts");
        failed.attempts = 1;
        failed.needs_operator = true;
        l.set("f", failed).unwrap();
        assert!(l.skips("f", t + 3600), "jam after paper came out waits for Retry");
    }

    #[test]
    fn unreadable_file_is_set_aside() {
        let l = ledger();
        std::fs::create_dir_all(l.path.parent().unwrap()).unwrap();
        std::fs::write(&l.path, b"{not json").unwrap();
        let reloaded = Ledger::load(l.path.clone());
        assert_eq!(reloaded.entries.len(), 0);
        assert!(l.path.with_extension("bad").exists());
    }
}
