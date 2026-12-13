//! Cloud API client (SRS 7.12). Every call carries the Bearer token and `X-Client-Version`.

use reqwest::{Client, Method, StatusCode};
use serde_json::Value;
use std::time::Duration;

pub const VERSION: &str = env!("CARGO_PKG_VERSION");

#[derive(Debug, Clone, PartialEq)]
pub enum ApiError {
    /// 401: the token was revoked (Make code) or is unknown.
    SignedOut,
    /// 426: this build is older than the server accepts.
    UpdateRequired,
    Status(u16, String),
    Network(String),
}

impl std::fmt::Display for ApiError {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        match self {
            ApiError::SignedOut => f.write_str("Signed out by the server"),
            ApiError::UpdateRequired => f.write_str("Update required"),
            ApiError::Status(_, message) => f.write_str(message),
            ApiError::Network(_) => f.write_str("Offline: will print when connection returns"),
        }
    }
}

#[derive(Clone)]
pub struct Api {
    http: Client,
    base: String,
}

pub struct Download {
    pub bytes: Vec<u8>,
    pub sha256: Option<String>,
}

impl Api {
    pub fn new(base: &str) -> Self {
        let http = Client::builder()
            .connect_timeout(Duration::from_secs(10))
            .user_agent(format!("print-agent/{VERSION}"))
            .build()
            .expect("HTTP client");
        Self { http, base: base.to_string() }
    }

    pub fn base(&self) -> &str {
        &self.base
    }

    fn request(&self, method: Method, path: &str, token: Option<&str>) -> reqwest::RequestBuilder {
        let url = format!("{}/{}", self.base, path.trim_start_matches('/'));
        let builder = self.http.request(method, url).header("Accept", "application/json").header("X-Client-Version", VERSION);
        match token {
            Some(token) => builder.bearer_auth(token),
            None => builder,
        }
    }

    pub async fn call(&self, token: Option<&str>, method: Method, path: &str, body: Option<&Value>) -> Result<Value, ApiError> {
        let mut builder = self.request(method, path, token).timeout(Duration::from_secs(20));
        if let Some(body) = body {
            builder = builder.json(body);
        }
        let response = builder.send().await.map_err(|e| ApiError::Network(e.to_string()))?;
        let status = response.status();
        let body: Value = response.json().await.unwrap_or(Value::Null);
        check(status, &body)?;
        Ok(body)
    }

    /// Hosted file bytes, streamed through Laravel so the token never follows a redirect.
    pub async fn download(&self, token: &str, path: &str) -> Result<Download, ApiError> {
        let response = self
            .request(Method::GET, path, Some(token))
            .timeout(Duration::from_secs(300))
            .send()
            .await
            .map_err(|e| ApiError::Network(e.to_string()))?;
        let status = response.status();
        if !status.is_success() {
            let body: Value = response.json().await.unwrap_or(Value::Null);
            return Err(check(status, &body).err().unwrap_or(ApiError::Status(status.as_u16(), String::new())));
        }
        let sha256 = response.headers().get("X-Content-SHA256").and_then(|v| v.to_str().ok()).map(str::to_lowercase);
        let bytes = response.bytes().await.map_err(|e| ApiError::Network(e.to_string()))?;
        Ok(Download { bytes: bytes.to_vec(), sha256 })
    }
}

fn check(status: StatusCode, body: &Value) -> Result<(), ApiError> {
    match status.as_u16() {
        200..=299 => Ok(()),
        401 => Err(ApiError::SignedOut),
        426 => Err(ApiError::UpdateRequired),
        code => {
            let message = body["message"].as_str().map(String::from).unwrap_or_else(|| format!("Server error {code}"));
            Err(ApiError::Status(code, message))
        }
    }
}
