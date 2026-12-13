//! The agent core: identity, session lifecycle and the one door to the Cloud API.
//! Everything here runs in the Rust process, so it keeps working while the window is hidden.

use crate::api::{Api, ApiError, Download};
use crate::config::Config;
use crate::ledger::{Ledger, State};
use crate::monitor::client::MonitorClient;
use crate::monitor::OsPrinter;
use crate::printers::{self, CloudPrinter};
use crate::state::{self, Identity, Shop};
use reqwest::Method;
use serde::Serialize;
use serde_json::{json, Value};
use std::path::PathBuf;
use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::{Arc, Mutex, RwLock};
use std::time::Duration;
use tauri::{AppHandle, Emitter};
use tauri_plugin_notification::NotificationExt;
use tokio::sync::{watch, Notify};

const INVENTORY_EVERY: Duration = Duration::from_secs(600);

pub struct Core {
    pub cfg: Config,
    pub app: AppHandle,
    pub api: Api,
    pub monitor: MonitorClient,
    pub ledger: Mutex<Ledger>,
    /// Wakes the poller now instead of at its next tick (pushes, reconnects, Retry).
    pub wake: Notify,
    pub os_printers: Mutex<Vec<OsPrinter>>,
    pub cloud_printers: Mutex<Vec<CloudPrinter>>,
    identity: RwLock<Option<Identity>>,
    online: AtomicBool,
    /// Bumped on every pair and sign-out; tasks of an older session stop.
    session: watch::Sender<u64>,
}

#[derive(Serialize, Clone)]
struct SignedOut {
    reason: Option<String>,
}

impl Core {
    pub fn new(app: AppHandle, cfg: Config) -> Arc<Self> {
        let mut ledger = Ledger::load(cfg.data_dir.join("print-ledger.json"));
        if let Err(e) = ledger.recover() {
            log::error!("could not save the print ledger: {e}");
        }
        let identity = state::load(&cfg.data_dir.join("state.json"), &cfg.server);
        Arc::new(Self {
            api: Api::new(&format!("{}/api", cfg.server)),
            monitor: MonitorClient::new(cfg.monitor.clone()),
            ledger: Mutex::new(ledger),
            wake: Notify::new(),
            os_printers: Mutex::default(),
            cloud_printers: Mutex::default(),
            identity: RwLock::new(identity),
            online: AtomicBool::new(true),
            session: watch::Sender::new(0),
            cfg,
            app,
        })
    }

    fn state_path(&self) -> PathBuf {
        self.cfg.data_dir.join("state.json")
    }

    pub fn shop(&self) -> Option<Shop> {
        self.identity.read().unwrap().as_ref().map(|i| i.shop.clone())
    }

    pub fn machine_id(&self) -> Option<String> {
        self.identity.read().unwrap().as_ref().map(|i| i.machine_id.clone())
    }

    fn token(&self) -> Option<String> {
        self.identity.read().unwrap().as_ref().map(|i| i.token.clone())
    }

    pub fn online(&self) -> bool {
        self.online.load(Ordering::Relaxed)
    }

    pub fn emit<S: Serialize + Clone>(&self, event: &str, payload: S) {
        if let Err(e) = self.app.emit(event, payload) {
            log::warn!("could not notify the window: {e}");
        }
    }

    /// UI-01: failures also raise an OS notification.
    pub fn notify(&self, title: &str, body: &str) {
        if let Err(e) = self.app.notification().builder().title(title).body(body).show() {
            log::warn!("notification failed: {e}");
        }
    }

    pub fn session_id(&self) -> u64 {
        *self.session.borrow()
    }

    pub fn session_alive(&self, id: u64) -> bool {
        self.session_id() == id && self.token().is_some()
    }

    pub fn session_watch(&self) -> watch::Receiver<u64> {
        self.session.subscribe()
    }

    fn after<T>(&self, result: &Result<T, ApiError>, token: &str) {
        let online = !matches!(result, Err(ApiError::Network(_)));
        if self.online.swap(online, Ordering::Relaxed) != online {
            self.emit("status", json!({ "online": online }));
        }
        if matches!(result, Err(ApiError::SignedOut)) {
            self.signed_out_by_server(token);
        }
    }

    pub async fn call(&self, method: Method, path: &str, body: Option<&Value>) -> Result<Value, ApiError> {
        let token = self.token().ok_or(ApiError::SignedOut)?;
        let result = self.api.call(Some(&token), method, path, body).await;
        self.after(&result, &token);
        result
    }

    pub async fn download(&self, path: &str) -> Result<Download, ApiError> {
        let token = self.token().ok_or(ApiError::SignedOut)?;
        let result = self.api.download(&token, path).await;
        self.after(&result, &token);
        result
    }

    pub async fn pair(self: &Arc<Self>, code: &str) -> Result<Shop, String> {
        if code.len() != 6 || !code.bytes().all(|b| b.is_ascii_digit()) {
            return Err("The code must be exactly 6 digits.".into());
        }
        let answer = self.api.call(None, Method::POST, "pair", Some(&json!({ "code": code }))).await.map_err(|e| match e {
            ApiError::Status(429, _) => "Too many tries. Wait a minute and try again.".to_string(),
            other => other.to_string(),
        })?;
        let identity = Identity {
            server: self.cfg.server.clone(),
            token: answer["token"].as_str().ok_or("The server sent no token")?.to_string(),
            machine_id: answer["machineId"].as_str().ok_or("The server sent no machine id")?.to_string(),
            shop: serde_json::from_value(answer["shop"].clone()).unwrap_or_default(),
        };
        state::save_json_atomic(&self.state_path(), &identity).map_err(|e| format!("Could not save the sign-in: {e}"))?;
        let shop = identity.shop.clone();
        *self.identity.write().unwrap() = Some(identity);
        log::info!("paired as {}", shop.business_name);
        self.start_session();
        Ok(shop)
    }

    fn forget(&self) {
        *self.identity.write().unwrap() = None;
        state::forget(&self.state_path());
        self.session.send_modify(|id| *id += 1);
    }

    /// IDN-04 / AT-20: a 401 ends the session once, with no request loop.
    fn signed_out_by_server(&self, token: &str) {
        let current = self.token();
        if current.as_deref() != Some(token) {
            return;
        }
        log::warn!("signed out by the server");
        self.forget();
        self.emit("signed-out", SignedOut { reason: Some("Signed out by the server".into()) });
    }

    /// PC sign-out: send any unreported `printed` first (up to 10 s), tell the server, forget.
    pub async fn sign_out(self: &Arc<Self>) {
        let _ = tokio::time::timeout(Duration::from_secs(10), crate::poller::resend_printed(self)).await;
        let _ = tokio::time::timeout(Duration::from_secs(5), self.call(Method::POST, "agent/sign-out", None)).await;
        self.forget();
        self.emit("signed-out", SignedOut { reason: None });
    }

    pub fn start_session(self: &Arc<Self>) {
        let id = self.session_id();
        tauri::async_runtime::spawn(crate::poller::run(self.clone(), id));
        tauri::async_runtime::spawn(crate::realtime::run(self.clone(), id));
        let core = self.clone();
        tauri::async_runtime::spawn(async move {
            let _ = core.refresh_shop().await;
            while core.session_alive(id) {
                if let Err(e) = core.sync_printers().await {
                    log::warn!("printer sync: {e}");
                }
                tokio::time::sleep(INVENTORY_EVERY).await;
            }
        });
    }

    /// Socket keys and shop details can change after pairing; refresh them on every start.
    pub async fn refresh_shop(&self) -> Result<Shop, String> {
        let answer = self.call(Method::GET, "agent/shop", None).await.map_err(|e| e.to_string())?;
        let shop: Shop = serde_json::from_value(answer).map_err(|e| e.to_string())?;
        let mut guard = self.identity.write().unwrap();
        if let Some(identity) = guard.as_mut()
            && identity.shop != shop
        {
            identity.shop = shop.clone();
            let _ = state::save_json_atomic(&self.state_path(), &*identity);
        }
        Ok(shop)
    }

    /// Inventory sync (SRS 7.11): OS printers to the cloud, cloud switches back.
    pub async fn sync_printers(&self) -> Result<Vec<OsPrinter>, String> {
        let os = self.monitor.list().await?;
        *self.os_printers.lock().unwrap() = os.clone();
        let answer = self.call(Method::POST, "agent/printers", Some(&printers::sync_body(&os))).await.map_err(|e| e.to_string())?;
        if let Ok(cloud) = serde_json::from_value::<Vec<CloudPrinter>>(answer) {
            *self.cloud_printers.lock().unwrap() = cloud;
        }
        Ok(os)
    }

    /// POL-05: forget the attempt so the next tick picks the document up again.
    pub fn retry(&self, doc_id: &str) -> Result<(), String> {
        let mut ledger = self.ledger.lock().unwrap();
        if ledger.get(doc_id).is_some_and(|e| e.state != State::Failed) {
            return Err("This document is not waiting for a retry.".into());
        }
        ledger.delete(doc_id).map_err(|e| e.to_string())?;
        drop(ledger);
        self.wake.notify_one();
        Ok(())
    }
}
