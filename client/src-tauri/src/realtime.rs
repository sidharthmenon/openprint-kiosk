//! Minimal Pusher protocol client. A `ShopChanged` push, or any (re)subscribe, wakes the poller,
//! so work starts within a second instead of at the 30 s fallback tick.

use crate::api::VERSION;
use crate::core::Core;
use futures_util::{SinkExt, StreamExt};
use reqwest::Method;
use serde_json::{json, Value};
use std::sync::Arc;
use std::time::Duration;
use tokio_tungstenite::tungstenite::Message;

const MAX_BACKOFF_SECS: u64 = 30;

pub async fn run(core: Arc<Core>, session: u64) {
    let mut backoff = 1;
    while core.session_alive(session) {
        let (subscribed, ended) = connect_once(&core, session).await;
        if !core.session_alive(session) {
            break;
        }
        log::info!("realtime connection ended: {ended}");
        if subscribed {
            backoff = 1;
        }
        let jitter = Duration::from_millis(rand::random::<u64>() % 1000);
        let mut session_changes = core.session_watch();
        tokio::select! {
            _ = tokio::time::sleep(Duration::from_secs(backoff) + jitter) => {}
            _ = session_changes.changed() => {}
        }
        backoff = (backoff * 2).min(MAX_BACKOFF_SECS);
    }
}

fn parse(message: &Message) -> Option<Value> {
    match message {
        Message::Text(text) => serde_json::from_str(text.as_str()).ok(),
        _ => None,
    }
}

/// Pusher sends `data` as a JSON string inside the JSON frame.
fn data(frame: &Value) -> Value {
    frame["data"].as_str().and_then(|s| serde_json::from_str(s).ok()).unwrap_or_else(|| frame["data"].clone())
}

/// Returns whether the subscription was made, and why the connection ended.
async fn connect_once(core: &Arc<Core>, session: u64) -> (bool, String) {
    let (Some(shop), Some(machine_id)) = (core.shop(), core.machine_id()) else { return (false, "signed out".into()) };
    let Some(key) = shop.pusher.key.filter(|k| !k.is_empty()) else { return (false, "no socket key configured".into()) };
    let scheme = if shop.pusher.tls { "wss" } else { "ws" };
    let url = format!("{scheme}://{}:{}/app/{key}?protocol=7&client=print-agent&version={VERSION}&flash=false", shop.pusher.host, shop.pusher.port);

    let socket = match tokio::time::timeout(Duration::from_secs(15), tokio_tungstenite::connect_async(url.as_str())).await {
        Ok(Ok((socket, _))) => socket,
        Ok(Err(e)) => return (false, e.to_string()),
        Err(_) => return (false, "connect timed out".into()),
    };
    let (mut write, mut read) = socket.split();
    let channel = format!("private-shop.{machine_id}");
    let mut activity = Duration::from_secs(120);
    let mut subscribed = false;
    let mut pinged = false;
    let mut session_changes = core.session_watch();

    loop {
        let next = tokio::select! {
            next = tokio::time::timeout(activity, read.next()) => next,
            _ = session_changes.changed() => return (subscribed, "session ended".into()),
        };
        let message = match next {
            Err(_) if !pinged => {
                pinged = true;
                let _ = write.send(Message::text(json!({ "event": "pusher:ping", "data": {} }).to_string())).await;
                continue;
            }
            Err(_) => return (subscribed, "socket went quiet".into()),
            Ok(None) => return (subscribed, "closed by server".into()),
            Ok(Some(Err(e))) => return (subscribed, e.to_string()),
            Ok(Some(Ok(message))) => message,
        };
        pinged = false;
        let Some(frame) = parse(&message) else { continue };

        match frame["event"].as_str().unwrap_or_default() {
            "pusher:connection_established" => {
                let details = data(&frame);
                let socket_id = details["socket_id"].as_str().unwrap_or_default().to_string();
                activity = Duration::from_secs(details["activity_timeout"].as_u64().unwrap_or(120).clamp(30, 300));
                let auth = match core.call(Method::POST, "broadcasting/auth", Some(&json!({ "socket_id": socket_id, "channel_name": channel }))).await {
                    Ok(answer) => answer["auth"].as_str().unwrap_or_default().to_string(),
                    Err(e) => return (false, format!("channel auth refused: {e:?}")),
                };
                let subscribe = json!({ "event": "pusher:subscribe", "data": { "auth": auth, "channel": channel } });
                if write.send(Message::text(subscribe.to_string())).await.is_err() {
                    return (false, "send failed".into());
                }
            }
            "pusher_internal:subscription_succeeded" => {
                subscribed = true;
                log::info!("realtime subscribed to {channel}");
                // Covers anything missed while disconnected, e.g. unsent `printed` reports (NFR-R2).
                core.wake.notify_one();
                core.emit("refresh", ());
            }
            "ShopChanged" => {
                core.wake.notify_one();
                core.emit("refresh", ());
            }
            "pusher:ping" => {
                let _ = write.send(Message::text(json!({ "event": "pusher:pong", "data": {} }).to_string())).await;
            }
            "pusher:error" | "pusher:subscription_error" => return (subscribed, format!("pusher error: {}", frame["data"])),
            _ => {}
        }
        if !core.session_alive(session) {
            return (subscribed, "session ended".into());
        }
    }
}
