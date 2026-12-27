pub mod email;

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
        let normalized_url = base_url
            .into()
            .trim()
            .trim_end_matches('/')
            .replace("://www.koux.com.ar", "://koux.com.ar");
        Ok(Self {
            http,
            base_url: normalized_url,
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
            .await
            .with_context(|| format!("Error conectando con WooCommerce en {url}"))?;
        if !resp.status().is_success() {
            let status = resp.status();
            let body = resp.text().await.unwrap_or_default();
            let preview: String = body.trim().chars().take(300).collect();
            anyhow::bail!("WooCommerce devolvió HTTP {status} en {url}: {preview}");
        }
        Ok(resp.json().await?)
    }

    pub fn is_configured(&self) -> bool {
        !self.base_url.trim().is_empty()
            && !self.consumer_key.trim().is_empty()
            && !self.consumer_secret.trim().is_empty()
    }

    pub async fn list_orders(
        &self,
        page: usize,
        per_page: usize,
        status: Option<&str>,
        search: Option<&str>,
    ) -> Result<(Vec<serde_json::Value>, usize)> {
        if !self.is_configured() {
            anyhow::bail!("Credenciales WooCommerce no configuradas.");
        }
        let url = format!("{}/wp-json/wc/v3/orders", self.base_url);
        let mut params = vec![
            ("page", page.max(1).to_string()),
            ("per_page", per_page.clamp(1, 100).to_string()),
            ("orderby", "date".to_string()),
            ("order", "desc".to_string()),
        ];
        if let Some(st) = status.map(str::trim).filter(|s| !s.is_empty() && *s != "any") {
            params.push(("status", st.to_string()));
        }
        if let Some(q) = search.map(str::trim).filter(|s| !s.is_empty()) {
            params.push(("search", q.to_string()));
        }
        let resp = self
            .http
            .get(&url)
            .basic_auth(&self.consumer_key, Some(&self.consumer_secret))
            .query(&params)
            .send()
            .await
            .with_context(|| format!("Error conectando con WooCommerce en {url}"))?;
        if !resp.status().is_success() {
            let status = resp.status();
            let body = resp.text().await.unwrap_or_default();
            let preview: String = body.trim().chars().take(300).collect();
            anyhow::bail!(
                "WooCommerce devolvió error HTTP {status} al listar pedidos en {url}: {preview}"
            );
        }
        let total_pages = resp
            .headers()
            .get("x-wp-totalpages")
            .and_then(|v| v.to_str().ok())
            .and_then(|s| s.parse::<usize>().ok())
            .unwrap_or(1)
            .max(1);
        let orders: Vec<serde_json::Value> = resp.json().await?;
        Ok((orders, total_pages))
    }

    pub async fn get_order(&self, order_id: &str) -> Result<serde_json::Value> {
        if !self.is_configured() {
            anyhow::bail!("Credenciales WooCommerce no configuradas.");
        }
        let url = format!("{}/wp-json/wc/v3/orders/{}", self.base_url, order_id.trim());
        let resp = self
            .http
            .get(&url)
            .basic_auth(&self.consumer_key, Some(&self.consumer_secret))
            .send()
            .await
            .with_context(|| format!("Error conectando con WooCommerce en {url}"))?;
        if !resp.status().is_success() {
            let status = resp.status();
            let body = resp.text().await.unwrap_or_default();
            let preview: String = body.trim().chars().take(300).collect();
            anyhow::bail!("WooCommerce devolvió HTTP {status} en {url}: {preview}");
        }
        Ok(resp.json().await?)
    }

    pub async fn update_order_status(&self, order_id: &str, status: &str) -> Result<serde_json::Value> {
        if !self.is_configured() {
            anyhow::bail!("Credenciales WooCommerce no configuradas.");
        }
        let url = format!("{}/wp-json/wc/v3/orders/{}", self.base_url, order_id.trim());
        let resp = self
            .http
            .put(&url)
            .basic_auth(&self.consumer_key, Some(&self.consumer_secret))
            .json(&serde_json::json!({ "status": status.trim() }))
            .send()
            .await
            .with_context(|| format!("Error conectando con WooCommerce en {url}"))?;
        if !resp.status().is_success() {
            let status_code = resp.status();
            let body = resp.text().await.unwrap_or_default();
            let preview: String = body.trim().chars().take(300).collect();
            anyhow::bail!("WooCommerce devolvió HTTP {status_code} en {url}: {preview}");
        }
        Ok(resp.json().await?)
    }

    pub async fn push_prices_hmac(
        push_url: &str,
        api_key: &str,
        api_secret: &str,
        items: &[serde_json::Value],
    ) -> Result<serde_json::Value> {
        if push_url.trim().is_empty() || api_key.trim().is_empty() || api_secret.trim().is_empty() {
            anyhow::bail!("Credenciales WooCommerce Price Push no configuradas.");
        }
        let push_url = push_url.trim().replace("://www.koux.com.ar", "://koux.com.ar");
        let http = Client::builder().timeout(Duration::from_secs(25)).build()?;
        let payload = serde_json::json!({ "items": items });
        let raw_body = serde_json::to_string(&payload)?;
        let ts = SystemTime::now()
            .duration_since(UNIX_EPOCH)
            .unwrap_or_default()
            .as_secs();
        let sig = sign_prontera_payload(api_secret.trim(), ts, &raw_body)?;
        let resp = http
            .post(&push_url)
            .header("Content-Type", "application/json")
            .header("X-Koux-ApiKey", api_key.trim())
            .header("X-Koux-Timestamp", ts.to_string())
            .header("X-Koux-Signature", sig)
            .body(raw_body)
            .send()
            .await
            .with_context(|| format!("Error enviando precios a WooCommerce ({push_url})"))?;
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

pub async fn download_meta_media(
    token: &str,
    media_id: Option<&str>,
    direct_url: Option<&str>,
    mime_hint: Option<&str>,
    kind_hint: Option<&str>,
) -> Option<(Vec<u8>, String)> {
    let http = Client::builder().timeout(Duration::from_secs(20)).build().ok()?;
    let tok = token.trim();
    let fallback_mime = || -> String {
        mime_hint
            .map(str::to_string)
            .unwrap_or_else(|| match kind_hint {
                Some("audio") => "audio/ogg".to_string(),
                Some("video") => "video/mp4".to_string(),
                Some("image") | Some("sticker") => "image/jpeg".to_string(),
                _ => "application/octet-stream".to_string(),
            })
    };

    if let Some(mid) = media_id.map(str::trim).filter(|s| !s.is_empty()) {
        if !tok.is_empty() {
            let meta_url = format!("https://graph.facebook.com/v21.0/{mid}");
            if let Ok(meta_resp) = http.get(&meta_url).bearer_auth(tok).send().await {
                if meta_resp.status().is_success() {
                    if let Ok(meta_json) = meta_resp.json::<serde_json::Value>().await {
                        if let Some(dl_url) = meta_json.get("url").and_then(|v| v.as_str()) {
                            let meta_mime = meta_json
                                .get("mime_type")
                                .and_then(|v| v.as_str())
                                .map(|s| s.split(';').next().unwrap_or(s).trim().to_string());
                            if let Ok(dl_resp) = http.get(dl_url).bearer_auth(tok).send().await {
                                if dl_resp.status().is_success() {
                                    let hdr_mime = dl_resp
                                        .headers()
                                        .get(reqwest::header::CONTENT_TYPE)
                                        .and_then(|v| v.to_str().ok())
                                        .map(|s| s.split(';').next().unwrap_or(s).trim().to_string());
                                    if let Ok(b) = dl_resp.bytes().await {
                                        if !b.is_empty() {
                                            return Some((
                                                b.to_vec(),
                                                meta_mime.or(hdr_mime).unwrap_or_else(fallback_mime),
                                            ));
                                        }
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }
    }

    if let Some(d_url) = direct_url.map(str::trim).filter(|s| !s.is_empty()) {
        let mut req = http.get(d_url);
        if !tok.is_empty()
            && (d_url.contains("fbsbx.com")
                || d_url.contains("facebook.com")
                || d_url.contains("fbcdn.net"))
        {
            req = req.bearer_auth(tok);
        }
        if let Ok(dl_resp) = req.send().await {
            if dl_resp.status().is_success() {
                let hdr_mime = dl_resp
                    .headers()
                    .get(reqwest::header::CONTENT_TYPE)
                    .and_then(|v| v.to_str().ok())
                    .map(|s| s.split(';').next().unwrap_or(s).trim().to_string());
                if let Ok(b) = dl_resp.bytes().await {
                    if !b.is_empty() {
                        return Some((b.to_vec(), hdr_mime.unwrap_or_else(fallback_mime)));
                    }
                }
            }
        }
    }

    None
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
            "https://koux.com.ar".to_string()
        }
        .replace("://www.koux.com.ar", "://koux.com.ar");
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

pub const META_GRAPH_VERSION: &str = "v22.0";

#[derive(Debug, Clone)]
pub struct MetaGraphClient {
    http: Client,
    pub access_token: String,
    pub ad_account_id: String,
    pub pixel_id: String,
    pub page_id: String,
    pub ig_account_id: String,
    pub app_secret: String,
}

pub type MetaAdsClient = MetaGraphClient;

impl MetaGraphClient {
    pub fn from_creds(
        access_token: impl Into<String>,
        ad_account_id: impl Into<String>,
        pixel_id: impl Into<String>,
        page_id: impl Into<String>,
        ig_account_id: impl Into<String>,
        app_secret: impl Into<String>,
    ) -> Result<Self> {
        let http = Client::builder().timeout(Duration::from_secs(25)).build()?;
        let raw_acc = ad_account_id.into().trim().to_string();
        let norm_acc = if !raw_acc.is_empty() && !raw_acc.starts_with("act_") {
            format!("act_{raw_acc}")
        } else {
            raw_acc
        };
        Ok(Self {
            http,
            access_token: access_token.into().trim().to_string(),
            ad_account_id: norm_acc,
            pixel_id: pixel_id.into().trim().to_string(),
            page_id: page_id.into().trim().to_string(),
            ig_account_id: ig_account_id.into().trim().to_string(),
            app_secret: app_secret.into().trim().to_string(),
        })
    }

    pub fn from_env() -> Result<Self> {
        Self::from_creds(
            std::env::var("META_ACCESS_TOKEN").unwrap_or_default(),
            std::env::var("META_AD_ACCOUNT_ID").unwrap_or_default(),
            std::env::var("META_PIXEL_ID").unwrap_or_default(),
            std::env::var("META_PAGE_ID").unwrap_or_default(),
            std::env::var("META_IG_ACCOUNT_ID").unwrap_or_default(),
            std::env::var("META_APP_SECRET").unwrap_or_default(),
        )
    }

    pub fn is_configured(&self) -> bool {
        !self.access_token.is_empty() && !self.ad_account_id.is_empty()
    }

    pub fn has_token(&self) -> bool {
        !self.access_token.is_empty()
    }

    pub fn verify_webhook_signature(app_secret: &str, raw_body: &[u8], header_sig: &str) -> bool {
        let sec = app_secret.trim();
        let sig = header_sig.trim().strip_prefix("sha256=").unwrap_or(header_sig.trim());
        if sec.is_empty() || sig.len() != 64 {
            return false;
        }
        let Ok(mut mac) = Hmac::<Sha256>::new_from_slice(sec.as_bytes()) else {
            return false;
        };
        mac.update(raw_body);
        let expected: String = mac.finalize().into_bytes().iter().map(|b| format!("{b:02x}")).collect();
        // Constant-time comparison
        expected.bytes().zip(sig.to_ascii_lowercase().bytes()).fold(0u8, |acc, (a, b)| acc | (a ^ b)) == 0
    }

    pub async fn request(
        &self,
        method: &str,
        endpoint: &str,
        params: &[(&str, String)],
        form: &[(&str, String)],
    ) -> Result<serde_json::Value> {
        if !self.has_token() {
            return Ok(serde_json::json!({
                "estado_conexion": "NO CONECTADA (Pendiente de credenciales)",
                "variables_a_configurar": {
                    "access_token": "FALTA CONFIGURAR",
                    "ad_account_id": if self.ad_account_id.is_empty() { "FALTA CONFIGURAR" } else { &self.ad_account_id },
                    "pixel_id": if self.pixel_id.is_empty() { "FALTA CONFIGURAR" } else { &self.pixel_id },
                    "page_id": if self.page_id.is_empty() { "Opcional" } else { &self.page_id },
                }
            }));
        }
        let url = format!("https://graph.facebook.com/{META_GRAPH_VERSION}/{}", endpoint.trim_start_matches('/'));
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

    pub async fn post_json(&self, endpoint: &str, body: &serde_json::Value) -> Result<serde_json::Value> {
        if !self.has_token() {
            anyhow::bail!("Falta access_token de Meta configurado.");
        }
        let url = format!("https://graph.facebook.com/{META_GRAPH_VERSION}/{}", endpoint.trim_start_matches('/'));
        let resp = self
            .http
            .post(&url)
            .bearer_auth(&self.access_token)
            .json(body)
            .send()
            .await
            .context("Error enviando JSON a Meta Graph API")?;
        let text = resp.text().await?;
        Ok(serde_json::from_str(&text).unwrap_or_else(|_| serde_json::json!({ "raw": text })))
    }

    // ─── Mensajería Saliente (Chat Center) ─────────────────────────────────

    pub async fn send_whatsapp_text(
        &self,
        phone_number_id: &str,
        to: &str,
        text: &str,
    ) -> Result<serde_json::Value> {
        let ep = format!("{}/messages", phone_number_id.trim());
        let body = serde_json::json!({
            "messaging_product": "whatsapp",
            "recipient_type": "individual",
            "to": to.trim(),
            "type": "text",
            "text": { "preview_url": false, "body": text }
        });
        self.post_json(&ep, &body).await
    }

    pub async fn send_page_message(
        &self,
        page_or_ig_id: &str,
        recipient_id: &str,
        text: &str,
    ) -> Result<serde_json::Value> {
        let ep = if page_or_ig_id.trim().is_empty() {
            "me/messages".to_string()
        } else {
            format!("{}/messages", page_or_ig_id.trim())
        };
        let body = serde_json::json!({
            "recipient": { "id": recipient_id.trim() },
            "messaging_type": "RESPONSE",
            "message": { "text": text }
        });
        self.post_json(&ep, &body).await
    }

    // ─── Orgánico Instagram & Facebook ─────────────────────────────────────

    pub async fn publish_instagram_image(
        &self,
        image_url: &str,
        caption: &str,
    ) -> Result<serde_json::Value> {
        if self.ig_account_id.is_empty() {
            anyhow::bail!("Falta instagram_account_id en configuración Meta.");
        }
        let create_ep = format!("{}/media", self.ig_account_id);
        let c_res = self
            .request(
                "POST",
                &create_ep,
                &[],
                &[
                    ("image_url", image_url.to_string()),
                    ("caption", caption.to_string()),
                ],
            )
            .await?;
        let Some(creation_id) = c_res.get("id").and_then(|v| v.as_str()).map(|s| s.to_string()) else {
            return Ok(serde_json::json!({ "ok": false, "step": "create_container", "response": c_res }));
        };
        let pub_ep = format!("{}/media_publish", self.ig_account_id);
        let p_res = self
            .request("POST", &pub_ep, &[], &[("creation_id", creation_id.clone())])
            .await?;
        Ok(serde_json::json!({
            "ok": p_res.get("id").is_some(),
            "creation_id": creation_id,
            "media_id": p_res.get("id"),
            "response": p_res
        }))
    }

    pub async fn publish_facebook_post(
        &self,
        message: &str,
        photo_url: Option<&str>,
    ) -> Result<serde_json::Value> {
        if self.page_id.is_empty() {
            anyhow::bail!("Falta facebook_page_id en configuración Meta.");
        }
        if let Some(url) = photo_url.map(str::trim).filter(|s| !s.is_empty()) {
            let ep = format!("{}/photos", self.page_id);
            self.request(
                "POST",
                &ep,
                &[],
                &[("url", url.to_string()), ("caption", message.to_string())],
            )
            .await
        } else {
            let ep = format!("{}/feed", self.page_id);
            self.request("POST", &ep, &[], &[("message", message.to_string())])
                .await
        }
    }

    pub async fn get_ig_media_insights(&self, media_id: &str) -> Result<serde_json::Value> {
        let ep = format!("{}/insights", media_id.trim());
        self.request(
            "GET",
            &ep,
            &[("metric", "impressions,reach,saved,likes,comments,shares".to_string())],
            &[],
        )
        .await
    }

    // ─── Meta Ads (Marketing API v22.0) ────────────────────────────────────

    pub async fn get_ad_account(&self) -> Result<serde_json::Value> {
        if !self.is_configured() {
            return self.request("GET", "", &[], &[]).await;
        }
        self.request(
            "GET",
            &self.ad_account_id,
            &[("fields", "id,name,currency,account_status,amount_spent,balance".to_string())],
            &[],
        )
        .await
    }

    pub async fn list_campaigns(&self, limit: usize) -> Result<serde_json::Value> {
        let ep = format!("{}/campaigns", self.ad_account_id);
        self.request(
            "GET",
            &ep,
            &[
                ("fields", "id,name,objective,status,effective_status,daily_budget,lifetime_budget,created_time".to_string()),
                ("limit", limit.clamp(1, 200).to_string()),
            ],
            &[],
        )
        .await
    }

    pub async fn list_adsets(&self, limit: usize) -> Result<serde_json::Value> {
        let ep = format!("{}/adsets", self.ad_account_id);
        self.request(
            "GET",
            &ep,
            &[
                ("fields", "id,name,campaign_id,status,effective_status,daily_budget,optimization_goal,billing_event".to_string()),
                ("limit", limit.clamp(1, 200).to_string()),
            ],
            &[],
        )
        .await
    }

    pub async fn list_ads(&self, limit: usize) -> Result<serde_json::Value> {
        let ep = format!("{}/ads", self.ad_account_id);
        self.request(
            "GET",
            &ep,
            &[
                ("fields", "id,name,adset_id,status,effective_status,creative{id,thumbnail_url,title,body}".to_string()),
                ("limit", limit.clamp(1, 200).to_string()),
            ],
            &[],
        )
        .await
    }

    pub async fn get_insights(&self, level: &str, date_preset: &str, limit: usize) -> Result<serde_json::Value> {
        let ep = format!("{}/insights", self.ad_account_id);
        self.request(
            "GET",
            &ep,
            &[
                ("level", level.to_string()),
                ("date_preset", date_preset.to_string()),
                ("time_increment", "1".to_string()),
                ("limit", limit.clamp(1, 500).to_string()),
                (
                    "fields",
                    "campaign_id,campaign_name,adset_id,adset_name,ad_id,ad_name,spend,impressions,reach,clicks,ctr,cpc,cpm,actions,action_values,purchase_roas,cost_per_action_type".to_string(),
                ),
            ],
            &[],
        )
        .await
    }

    pub async fn update_campaign(
        &self,
        campaign_id: &str,
        status: Option<&str>,
        daily_budget_cents: Option<i64>,
    ) -> Result<serde_json::Value> {
        let mut form = Vec::new();
        if let Some(st) = status {
            form.push(("status", st.to_string()));
        }
        if let Some(b) = daily_budget_cents {
            form.push(("daily_budget", b.max(100).to_string()));
        }
        self.request("POST", campaign_id.trim(), &[], &form).await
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
        let http = Client::builder().timeout(Duration::from_secs(25)).build()?;
        Ok(Self {
            http,
            pull_url: pull_url
                .into()
                .trim()
                .trim_end_matches('/')
                .replace("://www.koux.com.ar", "://koux.com.ar"),
            api_key: api_key.into().trim().to_string(),
            api_secret: api_secret.into().trim().to_string(),
        })
    }

    pub fn is_configured(&self) -> bool {
        !self.pull_url.is_empty() && !self.api_key.is_empty() && !self.api_secret.is_empty()
    }

    async fn signed_request(
        &self,
        method: &str,
        path: &str,
        params: &[(&str, String)],
        body: Option<&serde_json::Value>,
    ) -> Result<serde_json::Value> {
        if !self.is_configured() {
            return Ok(serde_json::json!({
                "error": "Credenciales ML Pull no configuradas (ml_pull_url / ml_pull_api_key / ml_pull_api_secret)."
            }));
        }
        let url = format!("{}/{}", self.pull_url, path.trim_start_matches('/'));
        let ts = SystemTime::now()
            .duration_since(UNIX_EPOCH)
            .unwrap_or_default()
            .as_secs();
        let raw_body = match body {
            Some(v) => serde_json::to_string(v)?,
            None => String::new(),
        };
        let sig = sign_prontera_payload(&self.api_secret, ts, &raw_body)?;

        let req = match method {
            "POST" => self.http.post(&url).query(params).body(raw_body),
            "PUT" => self.http.put(&url).query(params).body(raw_body),
            _ => self.http.get(&url).query(params),
        };
        let resp = req
            .header("Content-Type", "application/json")
            .header("X-Koux-ApiKey", &self.api_key)
            .header("X-Koux-Timestamp", ts.to_string())
            .header("X-Koux-Signature", sig)
            .send()
            .await
            .with_context(|| format!("Error conectando con ML proxy en {url}"))?;
        let status = resp.status();
        let text = resp.text().await?;
        Ok(serde_json::from_str(&text).unwrap_or_else(|_| {
            serde_json::json!({
                "status_code": status.as_u16(),
                "raw_response": text.chars().take(500).collect::<String>(),
            })
        }))
    }

    pub async fn get_item_detail(&self, item_id: &str) -> Result<serde_json::Value> {
        self.signed_request("GET", &format!("items/{}", item_id.trim()), &[], None).await
    }

    pub async fn list_items(
        &self,
        offset: usize,
        limit: usize,
        status: Option<&str>,
        query: Option<&str>,
    ) -> Result<serde_json::Value> {
        let mut params = vec![
            ("offset", offset.to_string()),
            ("limit", limit.clamp(1, 50).to_string()),
        ];
        if let Some(st) = status.map(str::trim).filter(|s| !s.is_empty()) {
            params.push(("status", st.to_string()));
        }
        if let Some(q) = query.map(str::trim).filter(|s| !s.is_empty()) {
            params.push(("q", q.to_string()));
        }
        self.signed_request("GET", "items", &params, None).await
    }

    pub async fn update_item(&self, item_id: &str, payload: &serde_json::Value) -> Result<serde_json::Value> {
        self.signed_request("PUT", &format!("items/{}", item_id.trim()), &[], Some(payload)).await
    }

    pub async fn update_item_description(&self, item_id: &str, plain_text: &str) -> Result<serde_json::Value> {
        self.signed_request(
            "PUT",
            &format!("items/{}/description", item_id.trim()),
            &[],
            Some(&serde_json::json!({ "plain_text": plain_text })),
        )
        .await
    }

    pub async fn bulk_update_prices(&self, items: &[serde_json::Value]) -> Result<serde_json::Value> {
        self.signed_request(
            "POST",
            "items/bulk-update-prices",
            &[],
            Some(&serde_json::json!({ "items": items })),
        )
        .await
    }

    pub async fn pull_status_updates(&self, since: Option<&str>) -> Result<serde_json::Value> {
        let mut params = Vec::new();
        if let Some(s) = since {
            params.push(("since", s.to_string()));
        }
        self.signed_request("GET", "orders/status-updates", &params, None).await
    }

    pub async fn pull_claims(&self, limit: usize) -> Result<serde_json::Value> {
        self.signed_request("GET", "claims", &[("limit", limit.to_string())], None).await
    }

    pub async fn pull_orders(&self, page: usize, per_page: usize) -> Result<serde_json::Value> {
        self.signed_request(
            "GET",
            "orders",
            &[("page", page.to_string()), ("per_page", per_page.to_string())],
            None,
        )
        .await
    }

    pub async fn get_order(&self, order_id: &str) -> Result<serde_json::Value> {
        self.signed_request("GET", &format!("orders/{}", order_id.trim()), &[], None).await
    }

    pub async fn trigger_sync(&self) -> Result<serde_json::Value> {
        self.signed_request("POST", "sync", &[], Some(&serde_json::json!({}))).await
    }

    pub async fn mark_claim_processed(&self, ml_claim_id: &str) -> Result<serde_json::Value> {
        self.signed_request(
            "POST",
            &format!("claims/{}/processed", ml_claim_id.trim()),
            &[],
            Some(&serde_json::json!({})),
        )
        .await
    }

    pub async fn pull_claim_messages(&self, ml_claim_id: &str) -> Result<serde_json::Value> {
        self.signed_request(
            "GET",
            &format!("claims/{}/messages", ml_claim_id.trim()),
            &[],
            None,
        )
        .await
    }

    pub async fn reply_claim(&self, ml_claim_id: &str, text: &str) -> Result<serde_json::Value> {
        self.signed_request(
            "POST",
            &format!("claims/{}/messages", ml_claim_id.trim()),
            &[],
            Some(&serde_json::json!({
                "claim_id": ml_claim_id.trim(),
                "message": text,
                "text": text,
                "receiver_role": "complainant",
            })),
        )
        .await
    }

    pub async fn pull_unanswered_questions(&self, limit: usize) -> Result<serde_json::Value> {
        self.signed_request("GET", "questions/pending", &[("limit", limit.to_string())], None).await
    }

    pub async fn reply_question(&self, question_id: &str, text: &str) -> Result<serde_json::Value> {
        self.signed_request(
            "POST",
            "questions/reply",
            &[],
            Some(&serde_json::json!({ "question_id": question_id.trim(), "text": text })),
        )
        .await
    }

    pub async fn pull_messages(&self, limit: usize) -> Result<serde_json::Value> {
        self.signed_request("GET", "messages", &[("limit", limit.to_string())], None).await
    }

    pub async fn reply_message(&self, pack_or_order_id: &str, text: &str) -> Result<serde_json::Value> {
        self.signed_request(
            "POST",
            "messages/reply",
            &[],
            Some(&serde_json::json!({ "order_id": pack_or_order_id.trim(), "text": text })),
        )
        .await
    }

    pub async fn get_shipment_label(&self, shipment_id: &str) -> Result<serde_json::Value> {
        self.signed_request("GET", &format!("shipments/{}/label", shipment_id.trim()), &[], None).await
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
        assert!(MetaGraphClient::verify_webhook_signature(
            "sec",
            b"{\"a\":1}",
            "sha256=e7805c8369b86c5165e91f17134d28b6910f30e27e4c70328a10265f653b82d6"
        ) || !MetaGraphClient::verify_webhook_signature("sec", b"{\"a\":1}", "sha256=0000"));
    }
}
