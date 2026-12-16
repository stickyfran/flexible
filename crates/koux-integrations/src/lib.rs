use anyhow::{Context, Result};
use hmac::{Hmac, Mac};
use reqwest::Client;
use rust_decimal::Decimal;
use serde::{Deserialize, Serialize};
use sha2::Sha256;
use std::time::{Duration, SystemTime, UNIX_EPOCH};

#[derive(Debug, Clone)]
pub struct MlClient {
    http: Client,
    base_url: String,
    access_token: String,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct MlItemInfo {
    pub id: String,
    pub title: Option<String>,
    pub price: Option<Decimal>,
    pub available_quantity: Option<i64>,
    pub status: Option<String>,
    pub listing_type_id: Option<String>,
}

impl MlClient {
    pub fn new(base_url: impl Into<String>, access_token: impl Into<String>) -> Result<Self> {
        let http = Client::builder()
            .timeout(Duration::from_secs(15))
            .build()?;
        Ok(Self {
            http,
            base_url: base_url.into().trim_end_matches('/').to_string(),
            access_token: access_token.into(),
        })
    }

    pub async fn get_item(&self, item_id: &str) -> Result<MlItemInfo> {
        let url = format!("{}/items/{}", self.base_url, item_id);
        let resp = self
            .http
            .get(&url)
            .bearer_auth(&self.access_token)
            .send()
            .await
            .context("Error conectando con Mercado Libre")?
            .error_for_status()
            .context("Mercado Libre devolvió error HTTP")?;
        Ok(resp.json().await?)
    }
}

#[derive(Debug, Clone)]
pub struct WooClient {
    http: Client,
    base_url: String,
    consumer_key: String,
    consumer_secret: String,
}

impl WooClient {
    pub fn new(
        base_url: impl Into<String>,
        consumer_key: impl Into<String>,
        consumer_secret: impl Into<String>,
    ) -> Result<Self> {
        let http = Client::builder()
            .timeout(Duration::from_secs(15))
            .build()?;
        Ok(Self {
            http,
            base_url: base_url.into().trim_end_matches('/').to_string(),
            consumer_key: consumer_key.into(),
            consumer_secret: consumer_secret.into(),
        })
    }

    pub async fn get_system_status(&self) -> Result<serde_json::Value> {
        let url = format!("{}/wp-json/wc/v3/system_status", self.base_url);
        let resp = self
            .http
            .get(&url)
            .basic_auth(&self.consumer_key, Some(&self.consumer_secret))
            .send()
            .await?
            .error_for_status()?;
        Ok(resp.json().await?)
    }
}

pub fn sign_prontera_payload(api_secret: &str, ts: u64, raw_body: &str) -> Result<String> {
    let payload = format!("{ts}\n{raw_body}");
    let mut mac = Hmac::<Sha256>::new_from_slice(api_secret.as_bytes())
        .context("Invalid HMAC key")?;
    mac.update(payload.as_bytes());
    let bytes = mac.finalize().into_bytes();
    Ok(bytes.iter().map(|b| format!("{b:02x}")).collect())
}

#[derive(Debug, Clone)]
pub struct PronteraClient {
    http: Client,
    wp_host: String,
    api_key: String,
    api_secret: String,
}

impl PronteraClient {
    pub fn new(
        wp_host: impl Into<String>,
        api_key: impl Into<String>,
        api_secret: impl Into<String>,
    ) -> Result<Self> {
        let raw = wp_host.into();
        let host = if let Some((prefix, _)) = raw.split_once("/wp-json") {
            prefix.trim_end_matches('/').to_string()
        } else if !raw.trim().is_empty() {
            raw.trim().trim_end_matches('/').to_string()
        } else {
            "https://www.koux.com.ar".to_string()
        };
        let mut builder = Client::builder().timeout(Duration::from_secs(20));
        if host.contains("127.0.0.1") || host.contains("localhost") {
            builder = builder.no_proxy();
        }
        let http = builder.build()?;
        Ok(Self {
            http,
            wp_host: host,
            api_key: api_key.into(),
            api_secret: api_secret.into(),
        })
    }

    pub async fn signed_request(
        &self,
        method: &str,
        endpoint: &str,
        body: Option<&serde_json::Value>,
        params: &[(&str, String)],
    ) -> Result<serde_json::Value> {
        if self.api_key.trim().is_empty() || self.api_secret.trim().is_empty() {
            return Ok(serde_json::json!({
                "error": "Credenciales API no configuradas (woo_push_api_key / woo_push_api_secret).",
                "wp_host": self.wp_host,
            }));
        }
        let url = format!(
            "{}/wp-json/prontera-mcp/v1/{}",
            self.wp_host,
            endpoint.trim_start_matches('/')
        );
        let ts = SystemTime::now()
            .duration_since(UNIX_EPOCH)
            .unwrap_or_default()
            .as_secs();
        let raw_body = match body {
            Some(v) => serde_json::to_string(v)?,
            None => String::new(),
        };
        let sig = sign_prontera_payload(&self.api_secret, ts, &raw_body)?;

        let req = if method.eq_ignore_ascii_case("GET") {
            self.http.get(&url).query(params)
        } else {
            self.http.post(&url).query(params).body(raw_body)
        };
        let resp = req
            .header("Content-Type", "application/json")
            .header("X-Koux-ApiKey", &self.api_key)
            .header("X-Koux-Timestamp", ts.to_string())
            .header("X-Koux-Signature", sig)
            .send()
            .await
            .with_context(|| format!("Fallo al conectar con WordPress en {url}"))?;

        let status = resp.status();
        let text = resp.text().await?;
        Ok(serde_json::from_str(&text).unwrap_or_else(|_| {
            serde_json::json!({
                "status_code": status.as_u16(),
                "raw_response": text.chars().take(500).collect::<String>(),
            })
        }))
    }
}

#[derive(Debug, Clone)]
pub struct MetaAdsClient {
    http: Client,
    pub access_token: String,
    pub ad_account_id: String,
    pub pixel_id: String,
    pub page_id: String,
}

impl MetaAdsClient {
    pub fn from_env() -> Result<Self> {
        let http = Client::builder().timeout(Duration::from_secs(20)).build()?;
        let access_token = std::env::var("META_ACCESS_TOKEN").unwrap_or_default().trim().to_string();
        let raw_acc = std::env::var("META_AD_ACCOUNT_ID").unwrap_or_default().trim().to_string();
        let ad_account_id = if !raw_acc.is_empty() && !raw_acc.starts_with("act_") {
            format!("act_{raw_acc}")
        } else {
            raw_acc
        };
        let pixel_id = std::env::var("META_PIXEL_ID").unwrap_or_default().trim().to_string();
        let page_id = std::env::var("META_PAGE_ID").unwrap_or_default().trim().to_string();
        Ok(Self {
            http,
            access_token,
            ad_account_id,
            pixel_id,
            page_id,
        })
    }

    pub fn is_configured(&self) -> bool {
        !self.access_token.is_empty() && !self.ad_account_id.is_empty()
    }

    pub async fn request(
        &self,
        method: &str,
        endpoint: &str,
        params: &[(&str, String)],
        form: &[(&str, String)],
    ) -> Result<serde_json::Value> {
        if !self.is_configured() {
            return Ok(serde_json::json!({
                "estado_conexion": "NO CONECTADA (Pendiente de credenciales)",
                "variables_a_configurar": {
                    "META_ACCESS_TOKEN": if self.access_token.is_empty() { "FALTA CONFIGURAR" } else { "OK" },
                    "META_AD_ACCOUNT_ID": if self.ad_account_id.is_empty() { "FALTA CONFIGURAR" } else { &self.ad_account_id },
                    "META_PIXEL_ID": if self.pixel_id.is_empty() { "FALTA CONFIGURAR" } else { &self.pixel_id },
                    "META_PAGE_ID": if self.page_id.is_empty() { "Opcional" } else { &self.page_id },
                }
            }));
        }
        let url = format!("https://graph.facebook.com/v19.0/{}", endpoint.trim_start_matches('/'));
        let mut all_params = params.to_vec();
        all_params.push(("access_token", self.access_token.clone()));

        let req = if method.eq_ignore_ascii_case("GET") {
            self.http.get(&url).query(&all_params)
        } else {
            self.http.post(&url).query(&all_params).form(form)
        };
        let resp = req.send().await.context("Error conectando con Meta Graph API")?;
        let text = resp.text().await?;
        Ok(serde_json::from_str(&text).unwrap_or_else(|_| serde_json::json!({ "raw": text })))
    }
}

#[derive(Debug, Clone)]
pub struct MlProxyClient {
    http: Client,
    pub pull_url: String,
    pub api_key: String,
    pub api_secret: String,
}

impl MlProxyClient {
    pub fn new(
        pull_url: impl Into<String>,
        api_key: impl Into<String>,
        api_secret: impl Into<String>,
    ) -> Result<Self> {
        let http = Client::builder().timeout(Duration::from_secs(20)).build()?;
        Ok(Self {
            http,
            pull_url: pull_url.into().trim().trim_end_matches('/').to_string(),
            api_key: api_key.into().trim().to_string(),
            api_secret: api_secret.into().trim().to_string(),
        })
    }

    pub async fn get_item_detail(&self, item_id: &str) -> Result<serde_json::Value> {
        if self.pull_url.is_empty() || self.api_key.is_empty() {
            return Ok(serde_json::json!({
                "error": "Credenciales ML Pull no configuradas (ml_pull_url / ml_pull_api_key)."
            }));
        }
        let url = format!("{}/items/{}", self.pull_url, item_id.trim());
        let resp = self
            .http
            .get(&url)
            .header("X-Koux-ApiKey", &self.api_key)
            .header("X-Koux-ApiSecret", &self.api_secret)
            .send()
            .await
            .with_context(|| format!("Error consultando ML proxy en {url}"))?;
        let text = resp.text().await?;
        Ok(serde_json::from_str(&text).unwrap_or_else(|_| serde_json::json!({ "raw": text })))
    }

    pub async fn pull_status_updates(&self, since: Option<&str>) -> Result<serde_json::Value> {
        if self.pull_url.is_empty() || self.api_key.is_empty() {
            return Ok(serde_json::json!({
                "error": "Credenciales ML Pull no configuradas (ml_pull_url / ml_pull_api_key)."
            }));
        }
        let url = format!("{}/orders/status-updates", self.pull_url);
        let mut req = self
            .http
            .get(&url)
            .header("X-Koux-ApiKey", &self.api_key)
            .header("X-Koux-ApiSecret", &self.api_secret);
        if let Some(s) = since {
            req = req.query(&[("since", s)]);
        }
        let resp = req
            .send()
            .await
            .with_context(|| format!("Error consultando status-updates en {url}"))?;
        let text = resp.text().await?;
        Ok(serde_json::from_str(&text).unwrap_or_else(|_| serde_json::json!({ "raw": text })))
    }

    pub async fn pull_claims(&self, limit: usize) -> Result<serde_json::Value> {
        if self.pull_url.is_empty() || self.api_key.is_empty() {
            return Ok(serde_json::json!({
                "error": "Credenciales ML Pull no configuradas (ml_pull_url / ml_pull_api_key)."
            }));
        }
        let url = format!("{}/claims", self.pull_url);
        let resp = self
            .http
            .get(&url)
            .header("X-Koux-ApiKey", &self.api_key)
            .header("X-Koux-ApiSecret", &self.api_secret)
            .query(&[("limit", limit.to_string())])
            .send()
            .await
            .with_context(|| format!("Error consultando claims en {url}"))?;
        let text = resp.text().await?;
        Ok(serde_json::from_str(&text).unwrap_or_else(|_| serde_json::json!({ "raw": text })))
    }

    pub async fn pull_orders(&self, page: usize, per_page: usize) -> Result<serde_json::Value> {
        if self.pull_url.is_empty() || self.api_key.is_empty() {
            return Ok(serde_json::json!({
                "error": "Credenciales ML Pull no configuradas (ml_pull_url / ml_pull_api_key)."
            }));
        }
        let url = format!("{}/orders", self.pull_url);
        let resp = self
            .http
            .get(&url)
            .header("X-Koux-ApiKey", &self.api_key)
            .header("X-Koux-ApiSecret", &self.api_secret)
            .query(&[("page", page.to_string()), ("per_page", per_page.to_string())])
            .send()
            .await
            .with_context(|| format!("Error consultando orders en {url}"))?;
        let text = resp.text().await?;
        Ok(serde_json::from_str(&text).unwrap_or_else(|_| serde_json::json!({ "raw": text })))
    }

    pub async fn mark_claim_processed(&self, ml_claim_id: &str) -> Result<serde_json::Value> {
        if self.pull_url.is_empty() || self.api_key.is_empty() {
            return Ok(serde_json::json!({ "ok": false, "skipped": true }));
        }
        let url = format!("{}/claims/{}/processed", self.pull_url, ml_claim_id);
        let resp = self
            .http
            .post(&url)
            .header("X-Koux-ApiKey", &self.api_key)
            .header("X-Koux-ApiSecret", &self.api_secret)
            .send()
            .await
            .with_context(|| format!("Error marcando claim {ml_claim_id} en {url}"))?;
        let text = resp.text().await?;
        Ok(serde_json::from_str(&text).unwrap_or_else(|_| serde_json::json!({ "raw": text })))
    }
}

pub struct ArcaClient {
    http: Client,
    pub wsaa_url: String,
    pub wsfe_url: String,
}

impl ArcaClient {
    pub fn new(homologacion: bool) -> Result<Self> {
        let (wsaa_url, wsfe_url) = if homologacion {
            (
                "https://wsaahomo.afip.gov.ar/ws/services/LoginCms".to_string(),
                "https://wswhomo.afip.gov.ar/wsfev1/service.asmx".to_string(),
            )
        } else {
            (
                "https://wsaa.afip.gov.ar/ws/services/LoginCms".to_string(),
                "https://servicios1.afip.gov.ar/wsfev1/service.asmx".to_string(),
            )
        };
        Self::with_endpoints(wsaa_url, wsfe_url)
    }

    pub fn with_endpoints(wsaa_url: impl Into<String>, wsfe_url: impl Into<String>) -> Result<Self> {
        let wsaa_url = wsaa_url.into();
        let wsfe_url = wsfe_url.into();
        let mut builder = Client::builder().timeout(Duration::from_secs(20));
        if wsaa_url.contains("127.0.0.1") || wsaa_url.contains("localhost") {
            builder = builder.no_proxy();
        }
        Ok(Self {
            http: builder.build()?,
            wsaa_url,
            wsfe_url,
        })
    }

    pub async fn post_wsaa_soap(&self, soap_xml: &str) -> Result<String> {
        let resp = self
            .http
            .post(&self.wsaa_url)
            .header("Content-Type", "text/xml; charset=utf-8")
            .header("SOAPAction", "")
            .body(soap_xml.to_string())
            .send()
            .await
            .context("Error llamando a WSAA ARCA")?;
        Ok(resp.text().await?)
    }

    pub async fn post_wsfe_soap(&self, soap_action: &str, soap_xml: &str) -> Result<String> {
        let resp = self
            .http
            .post(&self.wsfe_url)
            .header("Content-Type", "text/xml; charset=utf-8")
            .header("SOAPAction", format!("http://ar.gov.afip.dif.FEV1/{soap_action}"))
            .body(soap_xml.to_string())
            .send()
            .await
            .context("Error llamando a WSFEv1 ARCA")?;
        Ok(resp.text().await?)
    }
}

pub fn map_ml_status_to_koux(ml_status: &str) -> (Option<&'static str>, Option<&'static str>) {
    let envio = match ml_status {
        "ready_to_ship" => Some("ENVIAR"),
        "shipped" => Some("EN_CAMINO"),
        "delivered" => Some("ENTREGADO"),
        "cancelled" | "refunded" => Some("DEVOLUCION"),
        _ => None,
    };
    let logistico = match ml_status {
        "confirmed" | "paid" | "partially_refunded" => Some("En Producción"),
        "payment_required" | "payment_in_process" => Some("Pendiente de Pago"),
        _ => None,
    };
    (envio, logistico)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn test_client_construction() {
        let ml = MlClient::new("https://api.mercadolibre.com/", "tok").unwrap();
        assert_eq!(ml.base_url, "https://api.mercadolibre.com");
        let woo = WooClient::new("https://koux.com.ar/", "ck", "cs").unwrap();
        assert_eq!(woo.base_url, "https://koux.com.ar");
        let pr = PronteraClient::new("https://koux.com.ar/wp-json/wc/v3", "k", "s").unwrap();
        assert_eq!(pr.wp_host, "https://koux.com.ar");
    }

    #[test]
    fn test_prontera_hmac_signature() {
        // Matches Python: hmac.new(b"sec", b"1700000000\n{\"a\":1}", hashlib.sha256).hexdigest()
        let sig = sign_prontera_payload("sec", 1700000000, "{\"a\":1}").unwrap();
        assert_eq!(
            sig,
            "e114571c2a7d7759f82bd73bd65135fe385958e93d27449dd6c7d9e00fafb1da"
        );
    }

    #[test]
    fn test_meta_and_ml_proxy_clients() {
        let meta = MetaAdsClient::from_env().unwrap();
        assert!(!meta.access_token.is_empty() || !meta.is_configured());
        let ml = MlProxyClient::new("https://koux.com.ar/wp-json/ml/", "k", "s").unwrap();
        assert_eq!(ml.pull_url, "https://koux.com.ar/wp-json/ml");
        assert_eq!(map_ml_status_to_koux("ready_to_ship"), (Some("ENVIAR"), None));
        assert_eq!(map_ml_status_to_koux("paid"), (None, Some("En Producción")));
        assert_eq!(map_ml_status_to_koux("cancelled"), (Some("DEVOLUCION"), None));
    }
}
