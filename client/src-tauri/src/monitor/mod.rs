//! Spool Monitor (SRS 8): a child process that lists printers and watches one exact spool job,
//! talking JSON lines over stdin/stdout. `server` is the child, `client` lives in the agent.

pub mod client;
pub mod server;
#[cfg(unix)]
mod cups;
#[cfg(windows)]
mod windows;

use serde::{Deserialize, Serialize};

#[derive(Debug, Clone, Default, Serialize, Deserialize, PartialEq)]
#[serde(rename_all = "camelCase")]
pub struct OsPrinter {
    pub name: String,
    pub is_default: bool,
    pub status: u32,
    pub status_text: String,
    pub color: Option<bool>,
    pub duplex: Option<bool>,
    pub port: Option<String>,
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum Outcome {
    Completed,
    LeftQueue,
    Unseen,
    Timeout,
    Cancelled,
    Error,
    Aborted,
}

impl Outcome {
    /// SRS 8.2: these outcomes count as a successful print.
    pub fn ok(self) -> bool {
        matches!(self, Outcome::Completed | Outcome::LeftQueue | Outcome::Unseen | Outcome::Timeout)
    }
}

#[derive(Debug, Clone, PartialEq)]
pub struct WatchDone {
    pub outcome: Outcome,
    pub pages_printed: u32,
    pub total_pages: u32,
    pub error: Option<String>,
}
