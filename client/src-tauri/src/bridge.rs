//! The only way the window reaches the core (SRS 7.16). The token never crosses this bridge.

use crate::api::VERSION;
use crate::core::Core;
use crate::monitor::OsPrinter;
use crate::state::Shop;
use reqwest::Method;
use serde_json::{json, Value};
use std::sync::Arc;
use tauri::{AppHandle, Manager, State};
use tauri_plugin_opener::OpenerExt;

type CoreState<'a> = State<'a, Arc<Core>>;

#[tauri::command]
pub fn get_app_info(core: CoreState<'_>) -> Value {
    json!({
        "version": VERSION,
        "paired": core.shop().is_some(),
        "machineId": core.machine_id(),
        "shop": core.shop(),
        "online": core.online(),
        "liveProgress": core.monitor.available(),
        "server": core.cfg.server,
    })
}

#[tauri::command]
pub async fn pair(core: CoreState<'_>, code: String) -> Result<Shop, String> {
    core.inner().pair(code.trim()).await
}

#[tauri::command]
pub async fn sign_out(core: CoreState<'_>) -> Result<(), String> {
    core.inner().sign_out().await;
    Ok(())
}

/// Paths are limited to the agent API, the only part of the server the token may reach.
pub fn allowed_path(path: &str) -> Option<&str> {
    let path = path.trim_start_matches('/');
    let safe_chars = path.chars().all(|c| c.is_ascii_alphanumeric() || "/-_?=&".contains(c));
    (path.starts_with("agent/") && safe_chars && !path.contains("//") && path != "agent/sign-out").then_some(path)
}

#[tauri::command]
pub async fn api(core: CoreState<'_>, method: String, path: String, body: Option<Value>) -> Result<Value, String> {
    let path = allowed_path(&path).ok_or("That request is not allowed")?;
    let method = match method.as_str() {
        "GET" => Method::GET,
        "POST" => Method::POST,
        "PATCH" => Method::PATCH,
        _ => return Err("That request is not allowed".into()),
    };
    core.call(method, path, body.as_ref()).await.map_err(|e| e.to_string())
}

#[tauri::command]
pub async fn rescan_printers(core: CoreState<'_>) -> Result<Vec<OsPrinter>, String> {
    core.sync_printers().await
}

#[tauri::command]
pub fn retry_document(core: CoreState<'_>, doc_id: String) -> Result<(), String> {
    core.retry(&doc_id)
}

/// What this PC remembers per document, so the window can offer Retry.
#[tauri::command]
pub fn get_ledger(core: CoreState<'_>) -> Value {
    let ledger = core.ledger.lock().unwrap();
    ledger.list().map(|(id, e)| (id.clone(), json!({ "state": e.state, "attempts": e.attempts, "lastError": e.last_error, "needsOperator": e.needs_operator }))).collect()
}

/// Opens links on this shop's own server only (shop page, poster).
#[tauri::command]
pub fn open_external(app: AppHandle, core: CoreState<'_>, url: String) -> Result<(), String> {
    let target = reqwest::Url::parse(&url).map_err(|_| "Bad link")?;
    let server = reqwest::Url::parse(core.api.base()).map_err(|_| "Bad server address")?;
    if !matches!(target.scheme(), "http" | "https") || target.host_str() != server.host_str() {
        return Err("Only links to this shop's server can be opened".into());
    }
    app.opener().open_url(target.as_str(), None::<&str>).map_err(|e| e.to_string())
}

#[tauri::command]
pub fn open_logs_folder(app: AppHandle) -> Result<(), String> {
    let dir = app.path().app_log_dir().map_err(|e| e.to_string())?;
    app.opener().open_path(dir.to_string_lossy(), None::<&str>).map_err(|e| e.to_string())
}

/// Shows settings.json in Explorer/Finder, where staff change the server address.
#[tauri::command]
pub fn open_settings_folder(app: AppHandle, core: CoreState<'_>) -> Result<(), String> {
    app.opener().reveal_item_in_dir(core.cfg.settings_path()).map_err(|e| e.to_string())
}

#[cfg(test)]
mod tests {
    use super::allowed_path;

    #[test]
    fn only_agent_paths_pass() {
        assert_eq!(allowed_path("/agent/orders"), Some("agent/orders"));
        assert_eq!(allowed_path("agent/orders/abc-1/paid"), Some("agent/orders/abc-1/paid"));
        assert_eq!(allowed_path("pair"), None);
        assert_eq!(allowed_path("agent/../pair"), None);
        assert_eq!(allowed_path("broadcasting/auth"), None);
        assert_eq!(allowed_path("agent/sign-out"), None);
        assert_eq!(allowed_path("https://evil/agent/x"), None);
    }
}
