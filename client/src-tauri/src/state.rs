//! The paired identity, kept in `<app-data>/state.json`. The token never leaves the core.

use serde::{Deserialize, Serialize};
use std::io::Write;
use std::path::Path;

#[derive(Debug, Clone, Default, Serialize, Deserialize, PartialEq)]
#[serde(rename_all = "camelCase")]
pub struct Pusher {
    pub key: Option<String>,
    pub host: String,
    pub port: u16,
    pub tls: bool,
}

/// What the server says about this shop. Safe to show in the UI.
#[derive(Debug, Clone, Default, Serialize, Deserialize, PartialEq)]
#[serde(rename_all = "camelCase", default)]
pub struct Shop {
    pub machine_id: String,
    pub business_name: String,
    pub branch_tag: Option<String>,
    pub open: bool,
    pub shop_url: String,
    pub poster_url: String,
    pub pusher: Pusher,
}

#[derive(Debug, Clone, Serialize, Deserialize, PartialEq)]
#[serde(rename_all = "camelCase")]
pub struct Identity {
    /// The server that issued the token; the token is never sent anywhere else.
    #[serde(default)]
    pub server: String,
    pub token: String,
    pub machine_id: String,
    pub shop: Shop,
}

/// Write to `<file>.tmp`, flush to disk, then rename over the target, so a crash leaves
/// either the old file or the new one, never half of one.
pub fn save_json_atomic<T: Serialize>(path: &Path, value: &T) -> std::io::Result<()> {
    if let Some(dir) = path.parent() {
        std::fs::create_dir_all(dir)?;
    }
    let tmp = path.with_extension("tmp");
    let mut file = std::fs::File::create(&tmp)?;
    file.write_all(&serde_json::to_vec_pretty(value)?)?;
    file.sync_all()?;
    drop(file);
    std::fs::rename(&tmp, path)
}

/// The saved sign-in, if it was issued by `server`. One from another server (the address in
/// settings.json changed) is ignored, so its token is not sent to the new server.
pub fn load(path: &Path, server: &str) -> Option<Identity> {
    let bytes = std::fs::read(path).ok()?;
    let identity: Identity = serde_json::from_slice(&bytes).inspect_err(|e| log::warn!("state.json unreadable: {e}")).ok()?;
    if identity.server != server {
        log::warn!("this PC was paired with a different server ({:?}); pair it again for {server}", identity.server);
        return None;
    }
    Some(identity)
}

pub fn forget(path: &Path) {
    if let Err(e) = std::fs::remove_file(path)
        && e.kind() != std::io::ErrorKind::NotFound
    {
        log::error!("could not delete state.json: {e}");
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn sign_in_loads_only_for_its_own_server() {
        let path = std::env::temp_dir().join(format!("state-test-{}", std::process::id())).join("state.json");
        let identity = Identity { server: "https://a.example.com".into(), token: "t".into(), machine_id: "m".into(), shop: Shop::default() };
        save_json_atomic(&path, &identity).unwrap();
        assert_eq!(load(&path, "https://a.example.com"), Some(identity));
        assert_eq!(load(&path, "https://b.example.com"), None);

        std::fs::write(&path, r#"{ "token": "t", "machineId": "m", "shop": {} }"#).unwrap();
        assert_eq!(load(&path, "https://a.example.com"), None, "an old sign-in without a server is not trusted");
        let _ = std::fs::remove_dir_all(path.parent().unwrap());
    }
}
