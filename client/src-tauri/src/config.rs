//! Agent settings. The server address lives in `<app-data>/settings.json`, so staff can point
//! a PC at staging or production without a new build; `PSVC_*` variables are for development.

use crate::state::save_json_atomic;
use serde::{Deserialize, Serialize};
use std::path::{Path, PathBuf};

pub const DEFAULT_SERVER: &str = "https://print.sidharth.xyz";

#[derive(Debug, Clone)]
pub struct Config {
    /// Server address, e.g. `https://print.sidharth.xyz`. No trailing slash; the API is under `/api`.
    pub server: String,
    /// Spool Monitor executable; `None` turns progress tracking off (MON-01).
    pub monitor: Option<PathBuf>,
    pub data_dir: PathBuf,
}

#[derive(Serialize, Deserialize)]
#[serde(rename_all = "camelCase")]
struct Settings {
    server_url: String,
}

impl Config {
    pub fn load(data_dir: PathBuf) -> Self {
        let var = |name: &str| std::env::var(name).ok().filter(|v| !v.trim().is_empty());
        // Read the file even when overridden, so it is always there to edit.
        let from_file = read_server(&Self::settings_path_in(&data_dir));
        let server = var("PSVC_SERVER_URL").unwrap_or(from_file);
        let monitor = match var("PSVC_MONITOR").as_deref() {
            Some("off") => None,
            _ => std::env::current_exe().ok(),
        };

        Self {
            server: valid_server(&server).unwrap_or_else(|| {
                log::error!("server address {server:?} is not a web address; using {DEFAULT_SERVER}");
                DEFAULT_SERVER.into()
            }),
            monitor,
            data_dir,
        }
    }

    pub fn settings_path(&self) -> PathBuf {
        Self::settings_path_in(&self.data_dir)
    }

    fn settings_path_in(data_dir: &Path) -> PathBuf {
        data_dir.join("settings.json")
    }

    pub fn spool_dir() -> PathBuf {
        std::env::temp_dir().join("printagent-prints")
    }
}

/// The address in the settings file. A missing file is created with the default, so there is one to edit.
fn read_server(path: &Path) -> String {
    match std::fs::read(path) {
        Ok(bytes) => match serde_json::from_slice::<Settings>(&bytes) {
            Ok(settings) => settings.server_url,
            Err(e) => {
                log::error!("settings.json unreadable ({e}); using {DEFAULT_SERVER}");
                DEFAULT_SERVER.into()
            }
        },
        Err(_) => {
            if let Err(e) = save_json_atomic(path, &Settings { server_url: DEFAULT_SERVER.into() }) {
                log::warn!("could not write settings.json: {e}");
            }
            DEFAULT_SERVER.into()
        }
    }
}

fn valid_server(address: &str) -> Option<String> {
    let url = reqwest::Url::parse(address.trim()).ok()?;
    let ok = matches!(url.scheme(), "http" | "https") && url.host_str().is_some();
    ok.then(|| url.as_str().trim_end_matches('/').to_string())
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn server_comes_from_the_settings_file() {
        let dir = std::env::temp_dir().join(format!("config-test-{}", std::process::id()));
        let _ = std::fs::remove_dir_all(&dir);
        let path = dir.join("settings.json");

        assert_eq!(read_server(&path), DEFAULT_SERVER);
        assert!(std::fs::read_to_string(&path).unwrap().contains(DEFAULT_SERVER), "missing file is written with the default");

        std::fs::write(&path, r#"{ "serverUrl": "https://staging.example.com/" }"#).unwrap();
        assert_eq!(valid_server(&read_server(&path)).as_deref(), Some("https://staging.example.com"));

        std::fs::write(&path, "not json").unwrap();
        assert_eq!(read_server(&path), DEFAULT_SERVER);

        assert_eq!(valid_server("print.example.com"), None);
        assert_eq!(valid_server("ftp://print.example.com"), None);
        assert_eq!(valid_server("http://localhost:8080"), Some("http://localhost:8080".into()));
        let _ = std::fs::remove_dir_all(&dir);
    }
}
