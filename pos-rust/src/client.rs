use std::time::Duration;

use reqwest::blocking::{Client, Response};
use reqwest::header::{ACCEPT, AUTHORIZATION, HeaderMap, HeaderValue};
use reqwest::StatusCode;
use thiserror::Error;
use uuid::Uuid;

use crate::models::{
    ApiErrorBody, BootstrapResponse, CreateOrderRequest, CreateOrderResponse, QuoteRequest,
    QuoteResponse, ReceiptResponse,
};

#[derive(Debug, Error)]
pub enum PosClientError {
    #[error("Belum terautentikasi (401)")]
    Unauthorized,
    #[error("Akses ditolak (403): {0}")]
    Forbidden(String),
    #[error("Bentrok Idempotency-Key (409): {0}")]
    Conflict(String),
    #[error("Validasi gagal (422): {0}")]
    Validation(String),
    #[error("Terlalu banyak permintaan (429), coba lagi sebentar")]
    RateLimited,
    #[error("Kesalahan jaringan: {0}")]
    Network(#[from] reqwest::Error),
    #[error("Respons tidak terduga ({status}): {body}")]
    Unexpected { status: u16, body: String },
}

/// Client HTTP sinkron untuk endpoint `/staff/api/pos/*` milik Laravel OnePay.
/// Siap dipakai baik oleh CLI print-bridge maupun aplikasi desktop Tauri.
pub struct PosClient {
    base_url: String,
    http: Client,
    bearer_token: Option<String>,
}

impl PosClient {
    pub fn new(base_url: impl Into<String>, bearer_token: Option<String>) -> Result<Self, PosClientError> {
        let mut headers = HeaderMap::new();
        headers.insert(ACCEPT, HeaderValue::from_static("application/json"));

        let http = Client::builder()
            .cookie_store(true)
            .default_headers(headers)
            .timeout(Duration::from_secs(15))
            .connect_timeout(Duration::from_secs(8))
            .build()?;

        Ok(Self {
            base_url: base_url.into().trim_end_matches('/').to_string(),
            http,
            bearer_token,
        })
    }

    /// Buat Idempotency-Key unik per transaksi kasir (aman untuk retry saat jaringan kedip).
    pub fn new_idempotency_key() -> String {
        format!("pos-{}", Uuid::new_v4())
    }

    pub fn bootstrap(&self, branch_id: Option<u64>) -> Result<BootstrapResponse, PosClientError> {
        let url = match branch_id {
            Some(id) => format!("{}/staff/api/pos/bootstrap?branch={}", self.base_url, id),
            None => format!("{}/staff/api/pos/bootstrap", self.base_url),
        };
        let req = self.attach_auth(self.http.get(&url));
        parse_response(req.send()?)
    }

    pub fn quote(&self, payload: &QuoteRequest) -> Result<QuoteResponse, PosClientError> {
        let url = format!("{}/staff/api/pos/quote", self.base_url);
        let req = self.attach_auth(self.http.post(&url)).json(payload);
        parse_response(req.send()?)
    }

    pub fn create_order(
        &self,
        payload: &CreateOrderRequest,
        idempotency_key: Option<&str>,
    ) -> Result<CreateOrderResponse, PosClientError> {
        let url = format!("{}/staff/api/pos/orders", self.base_url);
        let key = idempotency_key
            .map(str::to_string)
            .unwrap_or_else(Self::new_idempotency_key);

        let req = self
            .attach_auth(self.http.post(&url))
            .header("Idempotency-Key", key)
            .json(payload);

        parse_response(req.send()?)
    }

    pub fn receipt(&self, order_code: &str) -> Result<ReceiptResponse, PosClientError> {
        let url = format!("{}/staff/api/pos/orders/{}/receipt", self.base_url, order_code);
        let req = self.attach_auth(self.http.get(&url));
        parse_response(req.send()?)
    }

    fn attach_auth(&self, builder: reqwest::blocking::RequestBuilder) -> reqwest::blocking::RequestBuilder {
        match &self.bearer_token {
            Some(token) => builder.header(AUTHORIZATION, format!("Bearer {token}")),
            None => builder,
        }
    }
}

fn parse_response<T: serde::de::DeserializeOwned>(response: Response) -> Result<T, PosClientError> {
    let status = response.status();
    if status.is_success() {
        return Ok(response.json::<T>()?);
    }

    let body = response.text().unwrap_or_default();
    let msg = serde_json::from_str::<ApiErrorBody>(&body)
        .ok()
        .and_then(|err| err.error.or(err.message))
        .unwrap_or_else(|| body.clone());

    match status {
        StatusCode::UNAUTHORIZED => Err(PosClientError::Unauthorized),
        StatusCode::FORBIDDEN => Err(PosClientError::Forbidden(msg)),
        StatusCode::CONFLICT => Err(PosClientError::Conflict(msg)),
        StatusCode::UNPROCESSABLE_ENTITY => Err(PosClientError::Validation(msg)),
        StatusCode::TOO_MANY_REQUESTS => Err(PosClientError::RateLimited),
        _ => Err(PosClientError::Unexpected {
            status: status.as_u16(),
            body: msg,
        }),
    }
}
