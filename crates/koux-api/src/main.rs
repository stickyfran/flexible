mod cache;
mod channels_routes;
mod chat2_routes;
mod correo_routes;
mod email_routes;
mod meta_fallback_routes;
mod meta_routes;
mod parity_routes;
mod pin_routes;

use anyhow::{Context, Result};
use axum::{
    extract::{Query, Request, State},
    http::{HeaderMap, StatusCode},
    middleware::{self, Next},
    response::{Html, IntoResponse, Response},
    routing::{get, post},
    Json, Router,
};
use chrono::Datelike;
use koux_core::auth::{sign_session_token, verify_session_token};
use rust_decimal::Decimal;
use serde::Deserialize;
use sqlx::MySqlPool;
use std::net::SocketAddr;

#[derive(Clone)]
pub(crate) struct AppState {
    pub(crate) pool: MySqlPool,
    pub(crate) auth_secret: Vec<u8>,
    pub(crate) tpl: std::sync::Arc<minijinja::Environment<'static>>,
    pub(crate) cache: std::sync::Arc<cache::ReactiveCache>,
    pub(crate) chat_tx: tokio::sync::broadcast::Sender<chat2_routes::ChatSseEvent>,
}

#[derive(Clone, Debug)]
pub(crate) struct AuthSession {
    pub(crate) user_id: i32,
    pub(crate) username: String,
    #[allow(dead_code)]
    pub(crate) is_staff: bool,
    pub(crate) operador_id: Option<i32>,
    pub(crate) operador_nombre: String,
    pub(crate) operador_color: String,
    pub(crate) operador_is_admin: bool,
}

impl AuthSession {
    pub(crate) fn auditor_name(&self) -> &str {
        if !self.operador_nombre.trim().is_empty() {
            self.operador_nombre.as_str()
        } else {
            self.username.as_str()
        }
    }
}

pub(crate) struct ApiError(pub(crate) anyhow::Error);

impl IntoResponse for ApiError {
    fn into_response(self) -> Response {
        (
            StatusCode::INTERNAL_SERVER_ERROR,
            Json(serde_json::json!({ "error": self.0.to_string() })),
        )
            .into_response()
    }
}

impl<E: Into<anyhow::Error>> From<E> for ApiError {
    fn from(err: E) -> Self {
        Self(err.into())
    }
}

#[derive(Deserialize)]
struct PeriodoQuery {
    periodo: String,
}

async fn health(State(st): State<AppState>) -> Result<impl IntoResponse, ApiError> {
    let stats = koux_db::db_ping(&st.pool).await?;
    Ok(Json(serde_json::json!({ "status": "ok", "db": stats })))
}

async fn stock_resumen(State(st): State<AppState>) -> Result<impl IntoResponse, ApiError> {
    let val = st
        .cache
        .get_or_load_json("api:stock:resumen", &[cache::CacheTag::Stock], || async {
            koux_db::stock_resumen(&st.pool).await
        })
        .await?;
    Ok(Json(val))
}

async fn stock_audit(State(st): State<AppState>) -> Result<impl IntoResponse, ApiError> {
    Ok(Json(koux_db::stock_audit(&st.pool, 25).await?))
}

async fn stock_valorizado(State(st): State<AppState>) -> Result<impl IntoResponse, ApiError> {
    let val = st
        .cache
        .get_or_load_json(
            "api:stock:valorizado",
            &[cache::CacheTag::Stock, cache::CacheTag::Modelos, cache::CacheTag::Precios],
            || async { koux_db::stock_valorizado(&st.pool).await },
        )
        .await?;
    Ok(Json(val))
}

async fn ventas_por_canal(State(st): State<AppState>) -> Result<impl IntoResponse, ApiError> {
    let val = st
        .cache
        .get_or_load_json(
            "api:ventas:por_canal",
            &[cache::CacheTag::Ventas, cache::CacheTag::Pedidos],
            || async { koux_db::ventas_por_canal(&st.pool).await },
        )
        .await?;
    Ok(Json(val))
}

async fn competencia_resumen(State(st): State<AppState>) -> Result<impl IntoResponse, ApiError> {
    Ok(Json(koux_db::competencia_resumen(&st.pool).await?))
}

async fn fiscal_prorrateo(
    State(st): State<AppState>,
    Query(q): Query<PeriodoQuery>,
) -> Result<impl IntoResponse, ApiError> {
    Ok(Json(koux_db::get_prorrateo_iibb(&st.pool, &q.periodo).await?))
}

async fn fiscal_vencimientos(
    State(st): State<AppState>,
    Query(q): Query<PeriodoQuery>,
) -> Result<impl IntoResponse, ApiError> {
    Ok(Json(koux_db::get_vencimientos(&st.pool, &q.periodo).await?))
}

async fn fiscal_posicion_iva(
    State(st): State<AppState>,
    Query(q): Query<PeriodoQuery>,
) -> Result<impl IntoResponse, ApiError> {
    Ok(Json(koux_db::get_posicion_iva(&st.pool, &q.periodo).await?))
}

async fn fiscal_auditar_comprobantes(
    State(st): State<AppState>,
    Query(q): Query<PeriodoQuery>,
) -> Result<impl IntoResponse, ApiError> {
    Ok(Json(koux_db::fiscal_auditar_comprobantes(&st.pool, &q.periodo).await?))
}

async fn fiscal_monotributo(State(st): State<AppState>) -> Result<impl IntoResponse, ApiError> {
    Ok(Json(koux_db::fiscal_estado_monotributo(&st.pool).await?))
}

async fn ventas_remitos_mayoristas(State(st): State<AppState>) -> Result<impl IntoResponse, ApiError> {
    Ok(Json(koux_db::ventas_remitos_mayoristas(&st.pool, 20).await?))
}

fn auth_redirect_response(req: &Request, dest: &str) -> Response {
    if req.headers().contains_key("hx-request") {
        let mut resp = StatusCode::OK.into_response();
        if let Ok(v) = axum::http::HeaderValue::from_str(dest) {
            resp.headers_mut().insert(
                axum::http::HeaderName::from_static("hx-redirect"),
                v,
            );
        }
        return resp;
    }
    axum::response::Redirect::to(dest).into_response()
}

fn should_enforce_operador_redirect(req: &Request) -> bool {
    if req.method() != axum::http::Method::GET {
        return false;
    }
    if req
        .headers()
        .get("x-requested-with")
        .and_then(|v| v.to_str().ok())
        .map(|s| s.eq_ignore_ascii_case("XMLHttpRequest"))
        .unwrap_or(false)
    {
        return false;
    }
    let p = req.uri().path();
    !(p == "/seleccionar-perfil"
        || p == "/login"
        || p == "/logout"
        || p == "/health"
        || p == "/manifest.json"
        || p == "/sw.js"
        || p.starts_with("/api/")
        || p.starts_with("/chat/api/")
        || p.starts_with("/webhooks/")
        || p.starts_with("/static/")
        || p.starts_with("/media/"))
}

fn urlencode_query_val(s: &str) -> String {
    let mut out = String::with_capacity(s.len());
    for b in s.bytes() {
        match b {
            b'A'..=b'Z' | b'a'..=b'z' | b'0'..=b'9' | b'-' | b'_' | b'.' | b'~' => {
                out.push(b as char);
            }
            _ => out.push_str(&format!("%{b:02X}")),
        }
    }
    out
}

async fn require_auth(State(st): State<AppState>, mut req: Request, next: Next) -> Response {
    let bearer_tok = req
        .headers()
        .get("authorization")
        .and_then(|v| v.to_str().ok())
        .and_then(|s| s.strip_prefix("Bearer "));
    let cookie_tok = req
        .headers()
        .get("cookie")
        .and_then(|v| v.to_str().ok())
        .and_then(|cookies| {
            cookies
                .split(';')
                .map(str::trim)
                .find_map(|kv| kv.strip_prefix("koux_session="))
        });

    if let Some(tok) = bearer_tok.or(cookie_tok) {
        if let Some(payload) = verify_session_token(tok, &st.auth_secret) {
            let mut parts = payload.splitn(3, ':');
            if let (Some(id_s), Some(uname), Some(staff_s)) =
                (parts.next(), parts.next(), parts.next())
            {
                if let Ok(user_id) = id_s.parse::<i32>() {
                    let op = pin_routes::parse_operador_cookie(req.headers(), &st.auth_secret, user_id);
                    let sess = AuthSession {
                        user_id,
                        username: uname.to_string(),
                        is_staff: staff_s == "true",
                        operador_id: op.as_ref().map(|p| p.perfil_id),
                        operador_nombre: op.as_ref().map(|p| p.nombre.clone()).unwrap_or_default(),
                        operador_color: op.as_ref().map(|p| p.color.clone()).unwrap_or_else(|| "#6366f1".into()),
                        operador_is_admin: op.as_ref().map(|p| p.is_admin).unwrap_or(false),
                    };
                    if sess.operador_id.is_none()
                        && should_enforce_operador_redirect(&req)
                        && pin_routes::ensure_user_has_profiles(&st.pool, sess.user_id, &sess.username, sess.is_staff).await
                    {
                        let p = req.uri().path();
                        let dest = if p.starts_with("/partials/") {
                            "/seleccionar-perfil".to_string()
                        } else {
                            let orig = req.uri().path_and_query().map(|pq| pq.as_str()).unwrap_or("/");
                            format!("/seleccionar-perfil?next={}", urlencode_query_val(orig))
                        };
                        return auth_redirect_response(&req, &dest);
                    }
                    req.extensions_mut().insert(sess);
                    return next.run(req).await;
                }
            }
        }
    }
    let dev_auto = std::env::var("KOUX_DEV_AUTO_LOGIN")
        .map(|v| matches!(v.trim().to_ascii_lowercase().as_str(), "1" | "true" | "yes"))
        .unwrap_or(false);
    if dev_auto {
        let dev_user: Option<(i32, String, i8)> = sqlx::query_as(
            "SELECT id, username, is_staff FROM auth_user WHERE is_active = 1 ORDER BY is_superuser DESC, is_staff DESC, id ASC LIMIT 1",
        )
        .fetch_optional(&st.pool)
        .await
        .ok()
        .flatten();
        if let Some((user_id, username, is_staff)) = dev_user {
            let op = pin_routes::parse_operador_cookie(req.headers(), &st.auth_secret, user_id);
            let sess = AuthSession {
                user_id,
                username,
                is_staff: is_staff != 0,
                operador_id: op.as_ref().map(|p| p.perfil_id),
                operador_nombre: op.as_ref().map(|p| p.nombre.clone()).unwrap_or_default(),
                operador_color: op.as_ref().map(|p| p.color.clone()).unwrap_or_else(|| "#6366f1".into()),
                operador_is_admin: op.as_ref().map(|p| p.is_admin).unwrap_or(false),
            };
            if sess.operador_id.is_none()
                && should_enforce_operador_redirect(&req)
                && pin_routes::ensure_user_has_profiles(&st.pool, sess.user_id, &sess.username, sess.is_staff).await
            {
                let p = req.uri().path();
                let dest = if p.starts_with("/partials/") {
                    "/seleccionar-perfil".to_string()
                } else {
                    let orig = req.uri().path_and_query().map(|pq| pq.as_str()).unwrap_or("/");
                    format!("/seleccionar-perfil?next={}", urlencode_query_val(orig))
                };
                return auth_redirect_response(&req, &dest);
            }
            req.extensions_mut().insert(sess);
            return next.run(req).await;
        }
    }
    let p = req.uri().path();
    if !p.starts_with("/api/") && !p.starts_with("/chat/api/") && !p.starts_with("/webhooks/") {
        return auth_redirect_response(&req, "/login");
    }
    (
        StatusCode::UNAUTHORIZED,
        Json(serde_json::json!({ "error": "No autorizado" })),
    )
        .into_response()
}

async fn static_cache_headers_mw(req: Request, next: Next) -> Response {
    let mut resp = next.run(req).await;
    if resp.status().is_success() {
        resp.headers_mut().insert(
            axum::http::header::CACHE_CONTROL,
            axum::http::HeaderValue::from_static("public, max-age=31536000, immutable"),
        );
    }
    resp
}

async fn reactive_cache_invalidation_mw(
    State(st): State<AppState>,
    req: Request,
    next: Next,
) -> Response {
    let method = req.method().clone();
    let path = req.uri().path().to_string();

    // 1) Lecturas GET cacheables por usuario + URI completa (sin cruzar datos entre usuarios)
    if method == axum::http::Method::GET {
        if let Some(tags) = cache::tags_for_read_path(&path) {
            let uid = req
                .extensions()
                .get::<AuthSession>()
                .map(|s| s.user_id)
                .unwrap_or(0);
            let if_none_match = req
                .headers()
                .get(axum::http::header::IF_NONE_MATCH)
                .and_then(|v| v.to_str().ok())
                .map(str::to_string);
            let cache_key = format!("http:{uid}:{}", req.uri());

            if let Some(cached) = st.cache.try_get_fresh(&cache_key) {
                if cached.len() >= 2 {
                    let ct_len = u16::from_be_bytes([cached[0], cached[1]]) as usize;
                    if cached.len() >= 2 + ct_len {
                        let ct = std::str::from_utf8(&cached[2..2 + ct_len])
                            .unwrap_or("text/html; charset=utf-8");
                        let body_slice = &cached[2 + ct_len..];
                        let etag = cache::compute_etag(uid, body_slice);
                        let ep_hdr = cache::format_epochs_header(&st.cache.snapshot(&tags));
                        st.cache.record_hit();

                        if if_none_match.as_deref() == Some(etag.as_str()) {
                            let mut resp = Response::builder()
                                .status(StatusCode::NOT_MODIFIED)
                                .body(axum::body::Body::empty())
                                .unwrap();
                            if let Ok(v) = axum::http::HeaderValue::from_str(&etag) {
                                resp.headers_mut().insert(axum::http::header::ETAG, v);
                            }
                            if let Ok(v) = axum::http::HeaderValue::from_str(&ep_hdr) {
                                resp.headers_mut().insert(
                                    axum::http::HeaderName::from_static("x-koux-epochs"),
                                    v,
                                );
                            }
                            resp.headers_mut().insert(
                                axum::http::header::CACHE_CONTROL,
                                axum::http::HeaderValue::from_static("private, no-cache"),
                            );
                            resp.headers_mut().insert(
                                axum::http::HeaderName::from_static("x-koux-cache"),
                                axum::http::HeaderValue::from_static("HIT-304"),
                            );
                            return resp;
                        }

                        let body = body_slice.to_vec();
                        let mut resp = Response::new(axum::body::Body::from(body));
                        if let Ok(v) = axum::http::HeaderValue::from_str(ct) {
                            resp.headers_mut().insert(axum::http::header::CONTENT_TYPE, v);
                        }
                        if let Ok(v) = axum::http::HeaderValue::from_str(&etag) {
                            resp.headers_mut().insert(axum::http::header::ETAG, v);
                        }
                        if let Ok(v) = axum::http::HeaderValue::from_str(&ep_hdr) {
                            resp.headers_mut().insert(
                                axum::http::HeaderName::from_static("x-koux-epochs"),
                                v,
                            );
                        }
                        resp.headers_mut().insert(
                            axum::http::header::CACHE_CONTROL,
                            axum::http::HeaderValue::from_static("private, no-cache"),
                        );
                        resp.headers_mut().insert(
                            axum::http::HeaderName::from_static("x-koux-cache"),
                            axum::http::HeaderValue::from_static("HIT"),
                        );
                        return resp;
                    }
                }
            }

            let snapshot = st.cache.snapshot(&tags);
            let resp = next.run(req).await;
            if resp.status() == StatusCode::OK {
                let ct_str = resp
                    .headers()
                    .get(axum::http::header::CONTENT_TYPE)
                    .and_then(|v| v.to_str().ok())
                    .unwrap_or("")
                    .to_string();
                let cacheable_ct = ct_str.starts_with("text/html") || ct_str.starts_with("application/json");
                if cacheable_ct {
                    let (mut parts, body) = resp.into_parts();
                    if let Ok(collected) = axum::body::to_bytes(body, 4 * 1024 * 1024).await {
                        let etag = cache::compute_etag(uid, &collected);
                        let ep_hdr = cache::format_epochs_header(&snapshot);
                        let ct_bytes = ct_str.as_bytes();
                        if ct_bytes.len() <= u16::MAX as usize {
                            let mut packed = Vec::with_capacity(2 + ct_bytes.len() + collected.len());
                            packed.extend_from_slice(&(ct_bytes.len() as u16).to_be_bytes());
                            packed.extend_from_slice(ct_bytes);
                            packed.extend_from_slice(&collected);
                            st.cache.record_miss();
                            st.cache.insert_if_fresh(&cache_key, packed, snapshot);
                        }
                        if let Ok(v) = axum::http::HeaderValue::from_str(&etag) {
                            parts.headers.insert(axum::http::header::ETAG, v);
                        }
                        if let Ok(v) = axum::http::HeaderValue::from_str(&ep_hdr) {
                            parts.headers.insert(
                                axum::http::HeaderName::from_static("x-koux-epochs"),
                                v,
                            );
                        }
                        parts.headers.insert(
                            axum::http::header::CACHE_CONTROL,
                            axum::http::HeaderValue::from_static("private, no-cache"),
                        );
                        if if_none_match.as_deref() == Some(etag.as_str()) {
                            parts.headers.insert(
                                axum::http::HeaderName::from_static("x-koux-cache"),
                                axum::http::HeaderValue::from_static("MISS-304"),
                            );
                            let mut r304 = Response::from_parts(parts, axum::body::Body::empty());
                            *r304.status_mut() = StatusCode::NOT_MODIFIED;
                            r304.headers_mut().remove(axum::http::header::CONTENT_LENGTH);
                            return r304;
                        }
                        parts.headers.insert(
                            axum::http::HeaderName::from_static("x-koux-cache"),
                            axum::http::HeaderValue::from_static("MISS"),
                        );
                        return Response::from_parts(parts, axum::body::Body::from(collected));
                    }
                    return Response::new(axum::body::Body::empty());
                }
            }
            return resp;
        }
    }

    // 2) Mutaciones POST/PUT/PATCH/DELETE: invalidar exactamente los tags afectados
    let resp = next.run(req).await;
    if matches!(
        method,
        axum::http::Method::POST
            | axum::http::Method::PUT
            | axum::http::Method::PATCH
            | axum::http::Method::DELETE
    ) && resp.status().as_u16() < 400
    {
        let tags = cache::tags_for_mutation_path(&path);
        if !tags.is_empty() {
            let has_chat = tags.contains(&cache::CacheTag::ChatUnread);
            st.cache.invalidate(&tags);
            if has_chat {
                chat2_routes::emit_chat_event(&st, "data_mutated", None, None);
            }
        }
    }
    resp
}

async fn csrf_protect(req: Request, next: Next) -> Response {
    let m = req.method();
    if m == axum::http::Method::GET
        || m == axum::http::Method::HEAD
        || m == axum::http::Method::OPTIONS
    {
        return next.run(req).await;
    }
    let has_bearer = req
        .headers()
        .get("authorization")
        .and_then(|v| v.to_str().ok())
        .is_some_and(|s| s.starts_with("Bearer "));
    if has_bearer {
        return next.run(req).await;
    }
    if let Some(origin) = req.headers().get("origin").and_then(|v| v.to_str().ok()) {
        let allowed = origin == "https://flexible.koux.com.ar"
            || origin == "http://127.0.0.1"
            || origin.starts_with("http://127.0.0.1:")
            || origin == "http://localhost"
            || origin.starts_with("http://localhost:");
        if !allowed {
            return (
                StatusCode::FORBIDDEN,
                Json(serde_json::json!({ "error": "Origin no permitido (CSRF)" })),
            )
                .into_response();
        }
    }
    let csrf_cookie = req
        .headers()
        .get("cookie")
        .and_then(|v| v.to_str().ok())
        .and_then(|cookies| {
            cookies
                .split(';')
                .map(str::trim)
                .find_map(|kv| kv.strip_prefix("koux_csrf="))
        });
    if let Some(expected) = csrf_cookie {
        let sent = req
            .headers()
            .get("x-csrftoken")
            .and_then(|v| v.to_str().ok());
        let same_origin_browser_form = req
            .headers()
            .get("sec-fetch-site")
            .and_then(|v| v.to_str().ok())
            == Some("same-origin")
            && req.headers().get("origin").is_some()
            && req
                .headers()
                .get("content-type")
                .and_then(|v| v.to_str().ok())
                .is_some_and(|ct| {
                    ct.starts_with("multipart/form-data")
                        || ct.starts_with("application/x-www-form-urlencoded")
                });
        if sent != Some(expected) && !same_origin_browser_form {
            return (
                StatusCode::FORBIDDEN,
                Json(serde_json::json!({ "error": "CSRF token inválido o faltante" })),
            )
                .into_response();
        }
    }
    next.run(req).await
}

async fn require_perm_mw(
    State((st, perm)): State<(AppState, &'static str)>,
    req: Request,
    next: Next,
) -> Response {
    let Some(sess) = req.extensions().get::<AuthSession>().cloned() else {
        return (
            StatusCode::UNAUTHORIZED,
            Json(serde_json::json!({ "error": "No autorizado" })),
        )
            .into_response();
    };
    match koux_db::get_user_permissions(&st.pool, sess.user_id).await {
        Ok(perms) if perms.iter().any(|p| p == perm) => next.run(req).await,
        Ok(_) => (
            StatusCode::FORBIDDEN,
            Json(serde_json::json!({ "error": format!("Permiso requerido: {perm}") })),
        )
            .into_response(),
        Err(e) => (
            StatusCode::INTERNAL_SERVER_ERROR,
            Json(serde_json::json!({ "error": e.to_string() })),
        )
            .into_response(),
    }
}

async fn ventas_seguimiento(State(st): State<AppState>) -> Result<impl IntoResponse, ApiError> {
    Ok(Json(koux_db::ventas_seguimiento_pedidos(&st.pool, true, 15).await?))
}

async fn ml_pendientes(State(st): State<AppState>) -> Result<impl IntoResponse, ApiError> {
    Ok(Json(koux_db::ml_items_pendientes_vinculo(&st.pool, 30).await?))
}

async fn ventas_evolucion(State(st): State<AppState>) -> Result<impl IntoResponse, ApiError> {
    Ok(Json(koux_db::ventas_evolucion_temporal(&st.pool, 6).await?))
}

#[derive(Deserialize)]
struct CompararQuery {
    desde_a: String,
    hasta_a: String,
    desde_b: String,
    hasta_b: String,
    canal: Option<String>,
}

async fn ventas_comparar(
    State(st): State<AppState>,
    Query(q): Query<CompararQuery>,
) -> Result<impl IntoResponse, ApiError> {
    Ok(Json(
        koux_db::ventas_comparar_periodos(
            &st.pool,
            &q.desde_a,
            &q.hasta_a,
            &q.desde_b,
            &q.hasta_b,
            q.canal.as_deref(),
        )
        .await?,
    ))
}

async fn fiscal_retenciones(
    State(st): State<AppState>,
    Query(q): Query<PeriodoQuery>,
) -> Result<impl IntoResponse, ApiError> {
    Ok(Json(koux_db::fiscal_retenciones_resumen(&st.pool, &q.periodo).await?))
}

async fn fiscal_conciliacion_retenciones(
    State(st): State<AppState>,
) -> Result<impl IntoResponse, ApiError> {
    Ok(Json(koux_db::fiscal_estado_conciliacion_retenciones(&st.pool).await?))
}

#[derive(Deserialize)]
struct EmitirPreviewQuery {
    pedido_id: i64,
    condicion_iva: Option<String>,
    nro_doc: Option<String>,
    razon_social: Option<String>,
    format: Option<String>,
}

async fn fiscal_emitir_preview(
    State(st): State<AppState>,
    Query(q): Query<EmitirPreviewQuery>,
) -> Result<impl IntoResponse, ApiError> {
    Ok(Json(
        koux_db::fiscal_emitir_factura_asistida_preview(
            &st.pool,
            q.pedido_id,
            q.condicion_iva.as_deref(),
            q.nro_doc.as_deref(),
            q.razon_social.as_deref(),
        )
        .await?,
    ))
}

async fn fiscal_factura_typst(
    State(st): State<AppState>,
    Query(q): Query<EmitirPreviewQuery>,
) -> Result<impl IntoResponse, ApiError> {
    let prev = koux_db::fiscal_emitir_factura_asistida_preview(
        &st.pool,
        q.pedido_id,
        q.condicion_iva.as_deref(),
        q.nro_doc.as_deref(),
        q.razon_social.as_deref(),
    )
    .await?;
    let typ = koux_core::pdf::render_factura_typst(&koux_core::pdf::FacturaPdfData {
        emisor_razon_social: prev.emisor.razon_social,
        emisor_cuit: prev.emisor.cuit,
        tipo_comprobante: prev.comprobante_a_emitir.tipo,
        punto_venta: prev.emisor.punto_venta,
        numero: prev.pedido_id as u64,
        fecha_emision: chrono::Local::now().format("%Y-%m-%d").to_string(),
        receptor_nombre: prev.receptor.nombre,
        receptor_doc: prev.receptor.nro_documento,
        total_ars: prev.comprobante_a_emitir.total_a_facturar_ars,
        cae: None,
    });
    if q.format.as_deref() == Some("pdf") {
        let tmp_dir = std::env::temp_dir();
        let pid = std::process::id();
        let ts = chrono::Utc::now().timestamp_nanos_opt().unwrap_or(0);
        let typ_path = tmp_dir.join(format!("koux_fac_{pid}_{ts}.typ"));
        let pdf_path = tmp_dir.join(format!("koux_fac_{pid}_{ts}.pdf"));
        tokio::fs::write(&typ_path, &typ).await?;
        let out = tokio::process::Command::new("typst")
            .arg("compile")
            .arg(&typ_path)
            .arg(&pdf_path)
            .output()
            .await
            .context("Error ejecutando binario typst")?;
        let _ = tokio::fs::remove_file(&typ_path).await;
        if !out.status.success() {
            let _ = tokio::fs::remove_file(&pdf_path).await;
            return Err(ApiError(anyhow::anyhow!(
                "typst compile falló: {}",
                String::from_utf8_lossy(&out.stderr)
            )));
        }
        let pdf_bytes = tokio::fs::read(&pdf_path).await?;
        let _ = tokio::fs::remove_file(&pdf_path).await;
        return Ok((
            [(axum::http::header::CONTENT_TYPE, "application/pdf")],
            pdf_bytes,
        )
            .into_response());
    }
    Ok(typ.into_response())
}

#[derive(Deserialize)]
struct RemitoPdfQuery {
    id: Option<i64>,
    format: Option<String>,
}

async fn ventas_remito_mayorista_typst(
    State(st): State<AppState>,
    Query(q): Query<RemitoPdfQuery>,
) -> Result<impl IntoResponse, ApiError> {
    let rep = koux_db::ventas_remitos_mayoristas(&st.pool, 50).await?;
    let target = match q.id {
        Some(id) => rep.remitos.into_iter().find(|r| r.remito_id == id),
        None => rep.remitos.into_iter().next(),
    }
    .ok_or_else(|| anyhow::anyhow!("Remito mayorista no encontrado"))?;
    let typ = koux_core::pdf::render_remito_mayorista_typst(&koux_core::pdf::RemitoMayoristaPdfData {
        remito_id: target.remito_id,
        fecha: chrono::Local::now().format("%Y-%m-%d").to_string(),
        cliente: target.cliente,
        cantidad_prendas: target.cantidad_prendas,
        monto_mercaderia_ars: target.monto_mercaderia_ars,
    });
    if q.format.as_deref() == Some("pdf") {
        let tmp_dir = std::env::temp_dir();
        let pid = std::process::id();
        let ts = chrono::Utc::now().timestamp_nanos_opt().unwrap_or(0);
        let typ_path = tmp_dir.join(format!("koux_rem_{pid}_{ts}.typ"));
        let pdf_path = tmp_dir.join(format!("koux_rem_{pid}_{ts}.pdf"));
        tokio::fs::write(&typ_path, &typ).await?;
        let pdf_clone = pdf_path.clone();
        let typ_clone = typ.clone();
        let res = tokio::task::spawn_blocking(move || {
            koux_core::pdf::compile_typst_to_pdf(&typ_clone, &pdf_clone)
        })
        .await
        .map_err(anyhow::Error::from)?;
        let _ = tokio::fs::remove_file(&typ_path).await;
        match res {
            Ok(()) => {
                let bytes = tokio::fs::read(&pdf_path).await?;
                let _ = tokio::fs::remove_file(&pdf_path).await;
                return Ok((
                    [(axum::http::header::CONTENT_TYPE, "application/pdf")],
                    bytes,
                )
                    .into_response());
            }
            Err(e) => return Err(anyhow::anyhow!(e).into()),
        }
    }
    Ok((
        [(axum::http::header::CONTENT_TYPE, "text/plain; charset=utf-8")],
        typ,
    )
        .into_response())
}

async fn produccion_remito_taller_typst(
    State(st): State<AppState>,
    Query(q): Query<RemitoPdfQuery>,
) -> Result<impl IntoResponse, ApiError> {
    use sqlx::Row;
    let row = if let Some(id) = q.id {
        sqlx::query(
            "SELECT r.id, DATE_FORMAT(r.fecha, '%Y-%m-%d') AS fecha, t.nombre AS taller, r.tipo, r.notas, \
             (SELECT COUNT(*) FROM produccion_remitotaller_unidades u WHERE u.remitotaller_id = r.id) AS cant \
             FROM produccion_remitotaller r JOIN produccion_taller t ON t.id = r.taller_id \
             WHERE r.id = ? LIMIT 1",
        )
        .bind(id)
        .fetch_optional(&st.pool)
        .await?
    } else {
        sqlx::query(
            "SELECT r.id, DATE_FORMAT(r.fecha, '%Y-%m-%d') AS fecha, t.nombre AS taller, r.tipo, r.notas, \
             (SELECT COUNT(*) FROM produccion_remitotaller_unidades u WHERE u.remitotaller_id = r.id) AS cant \
             FROM produccion_remitotaller r JOIN produccion_taller t ON t.id = r.taller_id \
             ORDER BY r.id DESC LIMIT 1",
        )
        .fetch_optional(&st.pool)
        .await?
    };
    let r = row.ok_or_else(|| anyhow::anyhow!("Remito de taller no encontrado"))?;
    let typ = koux_core::pdf::render_remito_taller_typst(&koux_core::pdf::RemitoTallerPdfData {
        remito_id: r.get("id"),
        fecha: r.get("fecha"),
        taller: r.get("taller"),
        tipo_taller: r.get("tipo"),
        cantidad_prendas: r.get("cant"),
        observaciones: r.get("notas"),
    });
    if q.format.as_deref() == Some("pdf") {
        let tmp_dir = std::env::temp_dir();
        let pid = std::process::id();
        let ts = chrono::Utc::now().timestamp_nanos_opt().unwrap_or(0);
        let typ_path = tmp_dir.join(format!("koux_remt_{pid}_{ts}.typ"));
        let pdf_path = tmp_dir.join(format!("koux_remt_{pid}_{ts}.pdf"));
        tokio::fs::write(&typ_path, &typ).await?;
        let pdf_clone = pdf_path.clone();
        let typ_clone = typ.clone();
        let res = tokio::task::spawn_blocking(move || {
            koux_core::pdf::compile_typst_to_pdf(&typ_clone, &pdf_clone)
        })
        .await
        .map_err(anyhow::Error::from)?;
        let _ = tokio::fs::remove_file(&typ_path).await;
        match res {
            Ok(()) => {
                let bytes = tokio::fs::read(&pdf_path).await?;
                let _ = tokio::fs::remove_file(&pdf_path).await;
                return Ok((
                    [(axum::http::header::CONTENT_TYPE, "application/pdf")],
                    bytes,
                )
                    .into_response());
            }
            Err(e) => return Err(anyhow::anyhow!(e).into()),
        }
    }
    Ok((
        [(axum::http::header::CONTENT_TYPE, "text/plain; charset=utf-8")],
        typ,
    )
        .into_response())
}

#[derive(Deserialize)]
struct CrearCompraForm {
    tipo: Option<i32>,
    punto_venta: u32,
    numero: u64,
    fecha_emision: String,
    cuit_emisor: String,
    razon_social_emisor: String,
    neto_gravado: Decimal,
    iva_21: Decimal,
}

async fn ui_fiscal_compra_post(
    State(st): State<AppState>,
    axum::Extension(sess): axum::Extension<AuthSession>,
    axum::Form(f): axum::Form<CrearCompraForm>,
) -> Result<Html<String>, ApiError> {
    let tipo = f.tipo.unwrap_or(1);
    let total = f.neto_gravado + f.iva_21;
    let res = sqlx::query(
        "INSERT INTO fiscal_comprobantecompra \
         (tipo, punto_venta, numero, fecha_emision, fecha_contable, cuit_emisor, razon_social_emisor, \
          condicion_iva_emisor, neto_gravado, neto_no_gravado, exento, iva_27, iva_21, iva_105, \
          percepciones_iva, percepciones_iibb, retenciones_iva, retenciones_iibb, retenciones_ganancias, \
          total, credito_fiscal_computable, notas, created_at, created_by_id, iva_25, iva_5) \
         VALUES (?, ?, ?, ?, ?, ?, ?, 'RI', ?, 0.00, 0.00, 0.00, ?, 0.00, 0.00, 0.00, 0.00, 0.00, 0.00, ?, 1, '', NOW(6), ?, 0.00, 0.00)",
    )
    .bind(tipo)
    .bind(f.punto_venta)
    .bind(f.numero)
    .bind(&f.fecha_emision)
    .bind(&f.fecha_emision)
    .bind(f.cuit_emisor.trim())
    .bind(f.razon_social_emisor.trim())
    .bind(f.neto_gravado)
    .bind(f.iva_21)
    .bind(total)
    .bind(sess.user_id)
    .execute(&st.pool)
    .await?;
    let cid = res.last_insert_id();
    Ok(Html(format!(
        "<span class=\"text-emerald-600 font-semibold\">Comprobante Compra #{cid} ({:04}-{:08}) registrado: Total ${total}</span>",
        f.punto_venta, f.numero
    )))
}

#[derive(Deserialize)]
struct DryRunQuery {
    dry_run: Option<bool>,
}

async fn ui_fiscal_importar_retenciones_post(
    State(st): State<AppState>,
    Query(q): Query<DryRunQuery>,
    mut multipart: axum::extract::Multipart,
) -> Result<Html<String>, ApiError> {
    let mut tipo = String::from("sircreb");
    let mut contenido = String::new();
    let mut dry_run = q.dry_run.unwrap_or(false);
    while let Some(field) = multipart.next_field().await.map_err(anyhow::Error::from)? {
        let name = field.name().unwrap_or("").to_string();
        if name == "tipo" {
            tipo = field.text().await.map_err(anyhow::Error::from)?;
        } else if name == "dry_run" {
            let v = field.text().await.map_err(anyhow::Error::from)?;
            dry_run = v == "1" || v.eq_ignore_ascii_case("true") || v == "on";
        } else if name == "file" {
            let bytes = field.bytes().await.map_err(anyhow::Error::from)?;
            contenido = String::from_utf8_lossy(&bytes).to_string();
        }
    }
    if contenido.trim().is_empty() {
        return Ok(Html("<span class=\"text-red-500\">Archivo CSV vacío.</span>".to_string()));
    }
    let rep = if tipo == "mis_retenciones" {
        koux_db::fiscal_importar_mis_retenciones(&st.pool, &contenido, dry_run).await?
    } else {
        koux_db::fiscal_importar_sircreb(&st.pool, &contenido, dry_run).await?
    };
    Ok(Html(format!(
        "<span class=\"text-emerald-600 font-semibold\">{} ({}): nuevas={}, duplicadas={}, total=${}</span>",
        tipo.to_uppercase(),
        if dry_run { "dry-run" } else { "aplicado" },
        rep.nuevas,
        rep.duplicadas,
        rep.total_monto
    )))
}

async fn save_uploaded_file_webp(
    media_dir: &str,
    sub_dir: &str,
    raw_name: &str,
    bytes: Vec<u8>,
) -> anyhow::Result<(String, usize, bool)> {
    let dir = std::path::Path::new(media_dir).join(sub_dir);
    tokio::fs::create_dir_all(&dir).await?;
    let safe_name: String = raw_name
        .chars()
        .filter(|c| c.is_ascii_alphanumeric() || *c == '.' || *c == '_' || *c == '-')
        .collect();
    let ts = chrono::Utc::now().timestamp_millis();
    let lower = safe_name.to_lowercase();
    let (final_name, out_bytes, converted_webp) =
        if lower.ends_with(".png") || lower.ends_with(".jpg") || lower.ends_with(".jpeg") {
            let raw_clone = bytes.clone();
            let webp_res = tokio::task::spawn_blocking(move || -> anyhow::Result<Vec<u8>> {
                let img = image::load_from_memory(&raw_clone)?;
                let mut buf = std::io::Cursor::new(Vec::new());
                img.write_to(&mut buf, image::ImageFormat::WebP)?;
                Ok(buf.into_inner())
            })
            .await?;
            match webp_res {
                Ok(webp_bytes) => {
                    let stem = safe_name
                        .rsplit_once('.')
                        .map(|(s, _)| s)
                        .unwrap_or(&safe_name);
                    (format!("{ts}_{stem}.webp"), webp_bytes, true)
                }
                Err(_) => (format!("{ts}_{safe_name}"), bytes, false),
            }
        } else {
            (format!("{ts}_{safe_name}"), bytes, false)
        };
    let dest = dir.join(&final_name);
    tokio::fs::write(&dest, &out_bytes).await?;
    let rel_path = if sub_dir.is_empty() {
        final_name
    } else {
        format!("{sub_dir}/{final_name}")
    };
    Ok((rel_path, out_bytes.len(), converted_webp))
}

fn resolve_media_root() -> String {
    std::env::var("KOUX_MEDIA_DIR").unwrap_or_else(|_| {
        if std::path::Path::new("media").exists() {
            "media".to_string()
        } else {
            "../media".to_string()
        }
    })
}

async fn ui_admin_modelos_crear_post(
    State(st): State<AppState>,
    axum::Extension(sess): axum::Extension<AuthSession>,
    mut multipart: axum::extract::Multipart,
) -> Result<Html<String>, ApiError> {
    let mut nombre = String::new();
    let mut talle = String::from("M");
    let mut color = String::from("Negro");
    let mut genero = String::from("U");
    let mut categoria_precio = String::from("B");
    let mut precio_lista = Decimal::ZERO;
    let mut imagen_rel: Option<String> = None;

    while let Some(field) = multipart.next_field().await.map_err(anyhow::Error::from)? {
        let name = field.name().unwrap_or("").to_string();
        if name == "imagen" {
            let fname = field.file_name().unwrap_or("").to_string();
            let bytes = field.bytes().await.map_err(anyhow::Error::from)?.to_vec();
            if !fname.is_empty() && !bytes.is_empty() {
                let root = resolve_media_root();
                let (rel, _, _) = save_uploaded_file_webp(&root, "modelos", &fname, bytes).await?;
                imagen_rel = Some(rel);
            }
        } else {
            let val = field.text().await.map_err(anyhow::Error::from)?;
            match name.as_str() {
                "nombre" => nombre = val.trim().to_string(),
                "talle" => if !val.trim().is_empty() { talle = val.trim().to_string(); },
                "color" => if !val.trim().is_empty() { color = val.trim().to_string(); },
                "genero" => if !val.trim().is_empty() { genero = val.trim().to_string(); },
                "categoria_precio" => if !val.trim().is_empty() { categoria_precio = val.trim().to_string(); },
                "precio_lista" => if let Ok(p) = val.trim().parse::<Decimal>() { precio_lista = p; },
                _ => {}
            }
        }
    }
    if nombre.is_empty() {
        return Ok(Html("<span class=\"text-red-500\">Nombre requerido.</span>".to_string()));
    }
    let res = sqlx::query(
        "INSERT INTO produccion_modelo \
         (nombre, talle, color, precio_lista, deleted_at, deleted_by_id, imagen, is_deleted, genero, \
          taller_corte_id, costo_corte, taller_confeccion_id, costo_confeccion, imagen_produccion, \
          categoria_precio, woocommerce_sku, woocommerce_product_id, costo_al_ajustar, ultimo_ajuste_precio_en) \
         VALUES (?, ?, ?, ?, NULL, NULL, ?, 0, ?, NULL, NULL, NULL, NULL, NULL, ?, '', NULL, NULL, NULL)",
    )
    .bind(&nombre)
    .bind(&talle)
    .bind(&color)
    .bind(precio_lista)
    .bind(&imagen_rel)
    .bind(&genero)
    .bind(&categoria_precio)
    .execute(&st.pool)
    .await?;
    let mid = res.last_insert_id();
    let _ = sqlx::query(
        "INSERT INTO auditoria_registroauditoria \
         (fecha, accion, modelo, objeto_id, objeto_repr, cambios, ip, usuario_id, operador_nombre) \
         VALUES (NOW(6), 'CREAR', 'Modelo', ?, ?, ?, NULL, ?, ?)",
    )
    .bind(mid as i64)
    .bind(format!("{nombre} {talle} {color}"))
    .bind(serde_json::json!({ "precio_lista": precio_lista.to_string(), "imagen": imagen_rel }).to_string())
    .bind(sess.user_id)
    .bind(sess.auditor_name())
    .execute(&st.pool)
    .await;
    Ok(Html(format!(
        "<span class=\"text-emerald-600 font-semibold\">Modelo #{mid} ({nombre} {talle} {color}) creado (${precio_lista}).</span>"
    )))
}

async fn api_media_upload(
    mut multipart: axum::extract::Multipart,
) -> Result<impl IntoResponse, ApiError> {
    let media_dir = resolve_media_root();
    let mut saved = Vec::new();
    while let Some(field) = multipart.next_field().await.map_err(anyhow::Error::from)? {
        let raw_name = field.file_name().unwrap_or("upload.bin").to_string();
        let bytes = field.bytes().await.map_err(anyhow::Error::from)?.to_vec();
        let (rel, sz, converted_webp) =
            save_uploaded_file_webp(&media_dir, "uploads", &raw_name, bytes).await?;
        let fname = rel.strip_prefix("uploads/").unwrap_or(&rel).to_string();
        saved.push(serde_json::json!({
            "filename": fname,
            "size": sz,
            "webp": converted_webp,
        }));
    }
    Ok(Json(serde_json::json!({ "ok": true, "files": saved })))
}

#[derive(Deserialize)]
struct StockTransicionForm {
    unidad_id: i64,
    nuevo_estado: String,
}

async fn ui_stock_transicion_post(
    State(st): State<AppState>,
    axum::Extension(sess): axum::Extension<AuthSession>,
    axum::Form(f): axum::Form<StockTransicionForm>,
) -> Result<Html<String>, ApiError> {
    let valid = matches!(
        f.nuevo_estado.as_str(),
        "PENDIENTE" | "CORTE" | "CORTE_LISTO" | "CONFECCION" | "STOCK"
    );
    if !valid {
        return Ok(Html("<span class=\"text-red-500\">Estado inválido.</span>".to_string()));
    }
    let res = if f.nuevo_estado == "STOCK" {
        sqlx::query(
            "UPDATE produccion_unidadfisica \
             SET estado_produccion = ?, fecha_stock = COALESCE(fecha_stock, NOW(6)) \
             WHERE id = ? AND is_deleted = 0",
        )
        .bind(&f.nuevo_estado)
        .bind(f.unidad_id)
        .execute(&st.pool)
        .await?
    } else {
        sqlx::query(
            "UPDATE produccion_unidadfisica SET estado_produccion = ? WHERE id = ? AND is_deleted = 0",
        )
        .bind(&f.nuevo_estado)
        .bind(f.unidad_id)
        .execute(&st.pool)
        .await?
    };
    if res.rows_affected() == 0 {
        return Ok(Html(format!(
            "<span class=\"text-amber-600\">Unidad #{} no encontrada.</span>",
            f.unidad_id
        )));
    }
    sqlx::query(
        "INSERT INTO auditoria_registroauditoria \
         (fecha, accion, modelo, objeto_id, objeto_repr, cambios, ip, usuario_id, operador_nombre) \
         VALUES (NOW(6), 'EDITAR', 'UnidadFisica', ?, ?, ?, NULL, ?, ?)",
    )
    .bind(f.unidad_id)
    .bind(format!("Unidad #{} → {}", f.unidad_id, f.nuevo_estado))
    .bind(serde_json::json!({ "nuevo_estado": f.nuevo_estado }).to_string())
    .bind(sess.user_id)
    .bind(sess.auditor_name())
    .execute(&st.pool)
    .await?;
    Ok(Html(format!(
        "<span class=\"text-emerald-600 font-semibold\">Unidad #{} → {}</span>",
        f.unidad_id, f.nuevo_estado
    )))
}

#[derive(Deserialize)]
struct PedidoEstadoForm {
    pedido_id: i64,
    estado_envio: String,
}

async fn ui_pedidos_estado_post(
    State(st): State<AppState>,
    axum::Extension(sess): axum::Extension<AuthSession>,
    axum::Form(f): axum::Form<PedidoEstadoForm>,
) -> Result<Html<String>, ApiError> {
    let valid = matches!(
        f.estado_envio.as_str(),
        "ENVIAR" | "ENTREGADO" | "RECIBIDO_KOUX" | "CAMBIO_ENTREGADO"
    );
    if !valid {
        return Ok(Html("<span class=\"text-red-500\">Estado de envío inválido.</span>".to_string()));
    }
    let res = sqlx::query(
        "UPDATE ventas_pedido SET estado_envio = ? WHERE id = ? AND is_deleted = 0",
    )
    .bind(&f.estado_envio)
    .bind(f.pedido_id)
    .execute(&st.pool)
    .await?;
    if res.rows_affected() == 0 {
        return Ok(Html(format!(
            "<span class=\"text-amber-600\">Pedido #{} no encontrado.</span>",
            f.pedido_id
        )));
    }
    sqlx::query(
        "INSERT INTO auditoria_registroauditoria \
         (fecha, accion, modelo, objeto_id, objeto_repr, cambios, ip, usuario_id, operador_nombre) \
         VALUES (NOW(6), 'EDITAR', 'Pedido', ?, ?, ?, NULL, ?, ?)",
    )
    .bind(f.pedido_id)
    .bind(format!("Pedido #{} → {}", f.pedido_id, f.estado_envio))
    .bind(serde_json::json!({ "estado_envio": f.estado_envio }).to_string())
    .bind(sess.user_id)
    .bind(sess.auditor_name())
    .execute(&st.pool)
    .await?;
    Ok(Html(format!(
        "<span class=\"text-emerald-600 font-semibold\">Pedido #{} → {}</span>",
        f.pedido_id, f.estado_envio
    )))
}

#[derive(Deserialize)]
struct ChatResponderForm {
    conversacion_id: i64,
    texto: Option<String>,
    nota_interna: Option<String>,
    estado: Option<String>,
}

async fn ui_chat_responder_post(
    State(st): State<AppState>,
    axum::Extension(sess): axum::Extension<AuthSession>,
    axum::Form(f): axum::Form<ChatResponderForm>,
) -> Result<Html<String>, ApiError> {
    let mut tx = st.pool.begin().await?;
    let exists: Option<i64> = sqlx::query_scalar(
        "SELECT id FROM chat_center_conversacionchat WHERE id = ? LIMIT 1",
    )
    .bind(f.conversacion_id)
    .fetch_optional(&mut *tx)
    .await?;
    if exists.is_none() {
        return Ok(Html(format!(
            "<span class=\"text-amber-600\">Conversación #{} no encontrada.</span>",
            f.conversacion_id
        )));
    }
    let texto = f.texto.unwrap_or_default();
    let texto_trim = texto.trim();
    if !texto_trim.is_empty() {
        sqlx::query(
            "INSERT INTO chat_center_mensajechat \
             (direccion, tipo, texto, media_url, media_caption, id_mensaje_externo, estado_envio, error_detalle, \
              remitente_nombre, fecha, raw_payload, conversacion_id, operador_id) \
             VALUES ('SALIENTE', 'TEXTO', ?, '', '', '', 'ENVIADO', '', ?, NOW(6), '{}', ?, ?)",
        )
        .bind(texto_trim)
        .bind(&sess.username)
        .bind(f.conversacion_id)
        .bind(sess.user_id)
        .execute(&mut *tx)
        .await?;
        sqlx::query(
            "UPDATE chat_center_conversacionchat \
             SET ultimo_mensaje_texto = ?, fecha_ultimo_mensaje = NOW(6), actualizado_en = NOW(6), \
                 no_leido = 0, cantidad_no_leidos = 0 \
             WHERE id = ?",
        )
        .bind(texto_trim)
        .bind(f.conversacion_id)
        .execute(&mut *tx)
        .await?;
    }
    if let Some(nota) = f.nota_interna.as_deref().map(str::trim).filter(|s| !s.is_empty()) {
        sqlx::query(
            "UPDATE chat_center_conversacionchat SET notas_internas = ?, actualizado_en = NOW(6) WHERE id = ?",
        )
        .bind(nota)
        .bind(f.conversacion_id)
        .execute(&mut *tx)
        .await?;
    }
    if let Some(est) = f.estado.as_deref().map(str::trim).filter(|s| !s.is_empty()) {
        sqlx::query(
            "UPDATE chat_center_conversacionchat SET estado = ?, actualizado_en = NOW(6) WHERE id = ?",
        )
        .bind(est)
        .bind(f.conversacion_id)
        .execute(&mut *tx)
        .await?;
    }
    tx.commit().await?;
    Ok(Html(format!(
        "<span class=\"text-emerald-600 font-semibold\">Conversación #{} actualizada.</span>",
        f.conversacion_id
    )))
}

#[derive(Deserialize)]
struct PagoTallerForm {
    taller_id: i64,
    tipo: String,
    monto_total: Decimal,
    notas: Option<String>,
}

async fn ui_talleres_pago_post(
    State(st): State<AppState>,
    axum::Extension(sess): axum::Extension<AuthSession>,
    axum::Form(f): axum::Form<PagoTallerForm>,
) -> Result<Html<String>, ApiError> {
    if f.monto_total <= Decimal::ZERO {
        return Ok(Html("<span class=\"text-red-500\">Monto debe ser mayor a 0.</span>".to_string()));
    }
    let tipo = if f.tipo == "CORTE" { "CORTE" } else { "CONFECCION" };
    let res = sqlx::query(
        "INSERT INTO produccion_pagotaller (fecha, tipo, monto_total, notas, registrado_por_id, taller_id, remito_taller_id) \
         VALUES (NOW(6), ?, ?, ?, ?, ?, NULL)",
    )
    .bind(tipo)
    .bind(f.monto_total)
    .bind(f.notas.unwrap_or_default())
    .bind(sess.user_id)
    .bind(f.taller_id)
    .execute(&st.pool)
    .await?;
    let pid = res.last_insert_id();
    let _ = sqlx::query(
        "INSERT INTO auditoria_registroauditoria \
         (fecha, accion, modelo, objeto_id, objeto_repr, cambios, ip, usuario_id, operador_nombre) \
         VALUES (NOW(6), 'CREAR', 'PagoTaller', ?, ?, ?, NULL, ?, ?)",
    )
    .bind(pid as i64)
    .bind(format!("Pago Taller #{pid} ({tipo} ${})", f.monto_total))
    .bind(serde_json::json!({ "taller_id": f.taller_id, "tipo": tipo, "monto_total": f.monto_total.to_string() }).to_string())
    .bind(sess.user_id)
    .bind(sess.auditor_name())
    .execute(&st.pool)
    .await;
    Ok(Html(format!(
        "<span class=\"text-emerald-600 font-semibold\">Pago #{pid} a Taller #{} ({tipo} ${}) registrado.</span>",
        f.taller_id, f.monto_total
    )))
}

#[derive(Deserialize)]
struct CrearTallerForm {
    nombre: String,
    tipo: Option<String>,
    contacto: Option<String>,
    direccion: Option<String>,
    precio_corte: Option<String>,
    precio_confeccion: Option<String>,
}

async fn ui_talleres_crear_post(
    State(st): State<AppState>,
    axum::Form(f): axum::Form<CrearTallerForm>,
) -> Result<Html<String>, ApiError> {
    let tid = koux_db::prod_crear_taller(
        &st.pool,
        &f.nombre,
        f.tipo.as_deref().unwrap_or("CONFECCION"),
        f.contacto.as_deref().unwrap_or(""),
        f.direccion.as_deref().unwrap_or(""),
        parse_dec_opt(f.precio_corte.as_deref()),
        parse_dec_opt(f.precio_confeccion.as_deref()),
    )
    .await?;
    Ok(Html(format!(
        "<span class=\"text-emerald-600 font-semibold\">Taller #{tid} ({}) creado.</span>",
        f.nombre
    )))
}

#[derive(Deserialize)]
struct AsignarUnidadTallerForm {
    unidad_id: i64,
    taller_id: i64,
    tipo: Option<String>,
}

async fn ui_talleres_asignar_post(
    State(st): State<AppState>,
    axum::Form(f): axum::Form<AsignarUnidadTallerForm>,
) -> Result<Html<String>, ApiError> {
    let tipo = f.tipo.as_deref().unwrap_or("CONFECCION");
    koux_db::prod_asignar_unidad_taller(&st.pool, f.unidad_id, f.taller_id, tipo).await?;
    Ok(Html(format!(
        "<span class=\"text-emerald-600 font-semibold\">Unidad #{} asignada a Taller #{} ({tipo}).</span>",
        f.unidad_id, f.taller_id
    )))
}

async fn ui_talleres_asignar_lote_post(
    State(st): State<AppState>,
    body: axum::body::Bytes,
) -> Result<Html<String>, ApiError> {
    let raw = String::from_utf8_lossy(&body);
    let pairs: Vec<(&str, &str)> = raw
        .split('&')
        .filter_map(|p| p.split_once('='))
        .collect();
    let taller_id: i64 = pairs
        .iter()
        .find(|(k, _)| *k == "taller_id")
        .and_then(|(_, v)| v.parse().ok())
        .ok_or_else(|| ApiError(anyhow::anyhow!("taller_id requerido")))?;
    let tipo = pairs
        .iter()
        .find(|(k, _)| *k == "tipo")
        .map(|(_, v)| *v)
        .unwrap_or("CORTE");
    let ids: Vec<i64> = pairs
        .iter()
        .filter(|(k, _)| *k == "unidad_ids")
        .filter_map(|(_, v)| v.parse::<i64>().ok())
        .collect();
    if ids.is_empty() {
        return Ok(Html(
            "<span class=\"text-amber-600 font-semibold\">Seleccioná al menos una unidad.</span>".to_string(),
        ));
    }
    let count = ids.len();
    for uid in ids {
        koux_db::prod_asignar_unidad_taller(&st.pool, uid, taller_id, tipo).await?;
    }
    Ok(Html(format!(
        "<span class=\"text-emerald-600 font-semibold\">{count} unidades enviadas a Taller #{taller_id} ({tipo}).</span>"
    )))
}

async fn ui_talleres_remitos(State(st): State<AppState>) -> Result<Html<String>, ApiError> {
    let remitos = koux_db::prod_listar_remitos_taller(&st.pool, 50).await?;
    let t_rep = koux_db::prod_estado_talleres(&st.pool).await?;
    let talleres: Vec<serde_json::Value> = t_rep
        .talleres
        .iter()
        .map(|t| serde_json::json!({
            "taller_id": t.taller_id,
            "taller": t.taller,
            "tipo": t.tipo,
        }))
        .collect();
    let tmpl = st.tpl.get_template("produccion/remitos_taller.html").map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            remitos => remitos,
            talleres => talleres,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

#[derive(Deserialize)]
struct GenerarRemitoTallerForm {
    taller_id: i64,
    tipo: Option<String>,
    notas: Option<String>,
}

async fn ui_talleres_remitos_generar_post(
    State(st): State<AppState>,
    axum::Extension(sess): axum::Extension<AuthSession>,
    axum::Form(f): axum::Form<GenerarRemitoTallerForm>,
) -> Result<Html<String>, ApiError> {
    let tipo = f.tipo.as_deref().unwrap_or("CONFECCION");
    let rid = koux_db::prod_generar_remito_taller(
        &st.pool,
        f.taller_id,
        tipo,
        f.notas.as_deref().unwrap_or(""),
        Some(sess.user_id),
    )
    .await?;
    Ok(Html(format!(
        "<span class=\"text-emerald-600 font-semibold\">Remito #{rid} generado para Taller #{} ({tipo}).</span>",
        f.taller_id
    )))
}

async fn ui_depositos(
    State(st): State<AppState>,
    axum::Extension(sess): axum::Extension<AuthSession>,
) -> Result<Html<String>, ApiError> {
    use sqlx::Row;
    let (dep_rows, unit_rows) = tokio::try_join!(
        sqlx::query(
            "SELECT d.id, d.nombre, COALESCE(d.descripcion, '') AS descripcion, \
                    (SELECT COUNT(*) FROM produccion_unidadfisica u WHERE u.deposito_id = d.id AND u.is_deleted = 0 AND u.estado_produccion != 'VENDIDO') AS cantidad_unidades_count \
             FROM produccion_deposito d WHERE d.is_deleted = 0 ORDER BY d.id ASC",
        )
        .fetch_all(&st.pool),
        sqlx::query(
            "SELECT u.id, u.deposito_id, u.estado_produccion, m.nombre AS m_nombre, m.talle AS m_talle, m.color AS m_color \
             FROM produccion_unidadfisica u \
             LEFT JOIN produccion_modelo m ON m.id = u.modelo_id \
             WHERE u.deposito_id IS NOT NULL AND u.is_deleted = 0 AND u.estado_produccion != 'VENDIDO' ORDER BY u.id DESC LIMIT 400",
        )
        .fetch_all(&st.pool),
    )?;

    let mut total_unidades: i64 = 0;
    let mut by_dep: std::collections::HashMap<i64, Vec<serde_json::Value>> = std::collections::HashMap::new();
    for r in &unit_rows {
        let did: i64 = r.get("deposito_id");
        let m_nom: Option<String> = r.get("m_nombre");
        by_dep.entry(did).or_default().push(serde_json::json!({
            "pk": r.get::<i64, _>("id"),
            "estado_produccion": r.get::<String, _>("estado_produccion"),
            "modelo": m_nom.map(|n| serde_json::json!({
                "nombre": n,
                "talle": r.get::<Option<String>, _>("m_talle").unwrap_or_default(),
                "color": r.get::<Option<String>, _>("m_color").unwrap_or_default(),
            })),
        }));
    }

    let depositos: Vec<serde_json::Value> = dep_rows
        .iter()
        .map(|r| {
            let did: i64 = r.get("id");
            let cnt: i64 = r.get("cantidad_unidades_count");
            total_unidades += cnt;
            serde_json::json!({
                "pk": did,
                "nombre": r.get::<String, _>("nombre"),
                "descripcion": r.get::<String, _>("descripcion"),
                "cantidad_unidades_count": cnt,
                "unidades_preview": by_dep.get(&did).cloned().unwrap_or_default(),
            })
        })
        .collect();

    let tmpl = st.tpl.get_template("produccion/deposito_list.html").map_err(anyhow::Error::from)?;
    let html = tmpl.render(minijinja::context!(
        app_name => "Koux Flexible",
        username => sess.username,
        depositos => depositos,
        total_unidades => total_unidades,
    )).map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

async fn ui_deposito_detail(
    State(st): State<AppState>,
    axum::Extension(sess): axum::Extension<AuthSession>,
    axum::extract::Path(id): axum::extract::Path<i64>,
) -> Result<Html<String>, ApiError> {
    use sqlx::Row;
    let dep_row = sqlx::query(
        "SELECT id, nombre, COALESCE(descripcion, '') AS descripcion FROM produccion_deposito WHERE id = ? AND is_deleted = 0 LIMIT 1",
    )
    .bind(id)
    .fetch_optional(&st.pool)
    .await?
    .ok_or_else(|| ApiError(anyhow::anyhow!("Depósito #{id} no encontrado")))?;

    let deposito = serde_json::json!({
        "pk": dep_row.get::<i64, _>("id"),
        "nombre": dep_row.get::<String, _>("nombre"),
        "descripcion": dep_row.get::<String, _>("descripcion"),
    });

    let (u_rows, del_count, cl_row, mov_rows) = tokio::try_join!(
        sqlx::query(
            "SELECT u.id, u.estado_produccion, COALESCE(CAST(u.notas_medidas AS CHAR), '') AS notas_medidas, \
                    COALESCE(u.costo_corte_real, 0) + COALESCE(u.costo_confeccion_real, 0) AS costo_total, \
                    m.nombre AS m_nombre, m.talle AS m_talle, m.color AS m_color \
             FROM produccion_unidadfisica u \
             LEFT JOIN produccion_modelo m ON m.id = u.modelo_id \
             WHERE u.deposito_id = ? AND u.is_deleted = 0 AND u.estado_produccion != 'VENDIDO' \
             ORDER BY u.id DESC LIMIT 200",
        )
        .bind(id)
        .fetch_all(&st.pool),
        sqlx::query_scalar::<_, i64>(
            "SELECT COUNT(*) FROM produccion_unidadfisica WHERE deposito_id = ? AND is_deleted = 1",
        )
        .bind(id)
        .fetch_one(&st.pool),
        sqlx::query(
            "SELECT id, nombre FROM ventas_cliente WHERE deposito_id = ? AND es_mayorista = 1 AND is_deleted = 0 LIMIT 1",
        )
        .bind(id)
        .fetch_optional(&st.pool),
        sqlx::query(
            "SELECT mv.id, DATE_FORMAT(DATE_SUB(mv.fecha, INTERVAL 3 HOUR), '%d/%m/%Y %H:%i:%s') AS fecha, \
                    mv.tipo_movimiento, mv.unidad_fisica_id, COALESCE(CAST(mv.notas AS CHAR), '') AS notas, \
                    m.nombre AS m_nombre, m.talle AS m_talle, m.color AS m_color, \
                    COALESCE(NULLIF(TRIM(CONCAT(COALESCE(au.first_name,''), ' ', COALESCE(au.last_name,''))), ''), au.username, 'Sistema') AS usuario_nombre \
             FROM produccion_depositomovimiento mv \
             LEFT JOIN produccion_unidadfisica u ON u.id = mv.unidad_fisica_id \
             LEFT JOIN produccion_modelo m ON m.id = u.modelo_id \
             LEFT JOIN auth_user au ON au.id = mv.usuario_id \
             WHERE mv.deposito_id = ? ORDER BY mv.fecha DESC, mv.id DESC LIMIT 50",
        )
        .bind(id)
        .fetch_all(&st.pool),
    )?;

    let unidades: Vec<serde_json::Value> = u_rows
        .iter()
        .map(|r| {
            let m_nom: Option<String> = r.get("m_nombre");
            let ct: Decimal = r.get("costo_total");
            serde_json::json!({
                "pk": r.get::<i64, _>("id"),
                "estado_produccion": r.get::<String, _>("estado_produccion"),
                "notas_medidas": r.get::<String, _>("notas_medidas"),
                "costo_total": ct.round().to_string(),
                "modelo": m_nom.map(|n| serde_json::json!({
                    "nombre": n,
                    "talle": r.get::<Option<String>, _>("m_talle").unwrap_or_default(),
                    "color": r.get::<Option<String>, _>("m_color").unwrap_or_default(),
                })),
            })
        })
        .collect();

    let cliente_asignado = cl_row.map(|r| serde_json::json!({
        "pk": r.get::<i64, _>("id"),
        "nombre": r.get::<String, _>("nombre"),
    }));

    let movimientos: Vec<serde_json::Value> = mov_rows
        .iter()
        .map(|r| {
            let tipo: String = r.get("tipo_movimiento");
            let m_nom: Option<String> = r.get("m_nombre");
            serde_json::json!({
                "fecha": r.get::<Option<String>, _>("fecha").unwrap_or_default(),
                "tipo_movimiento": tipo,
                "get_tipo_movimiento_display": if tipo == "ENTRADA" { "Entrada" } else { "Salida" },
                "usuario_nombre": r.get::<String, _>("usuario_nombre"),
                "notas": r.get::<String, _>("notas"),
                "unidad_fisica": {
                    "pk": r.get::<i64, _>("unidad_fisica_id"),
                    "modelo": m_nom.map(|n| serde_json::json!({
                        "nombre": n,
                        "talle": r.get::<Option<String>, _>("m_talle").unwrap_or_default(),
                        "color": r.get::<Option<String>, _>("m_color").unwrap_or_default(),
                    })),
                },
            })
        })
        .collect();

    let tmpl = st.tpl.get_template("produccion/deposito_detail.html").map_err(anyhow::Error::from)?;
    let html = tmpl.render(minijinja::context!(
        app_name => "Koux Flexible",
        username => sess.username,
        deposito => deposito,
        unidades => unidades,
        unidades_eliminadas_en_deposito => del_count,
        cliente_asignado => cliente_asignado,
        movimientos => movimientos,
    )).map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

#[derive(Deserialize)]
struct CrearDepositoForm {
    nombre: String,
    descripcion: Option<String>,
}

async fn ui_deposito_crear_post(
    State(st): State<AppState>,
    axum::Form(f): axum::Form<CrearDepositoForm>,
) -> Result<axum::response::Response, ApiError> {
    let nombre = f.nombre.trim();
    if nombre.is_empty() {
        return Ok(Html("<span class=\"text-rose-600\">Nombre requerido</span>".to_string()).into_response());
    }
    sqlx::query(
        "INSERT INTO produccion_deposito (is_deleted, nombre, descripcion, fecha_creacion, fecha_actualizacion) VALUES (0, ?, ?, NOW(6), NOW(6))",
    )
    .bind(nombre)
    .bind(f.descripcion.unwrap_or_default())
    .execute(&st.pool)
    .await?;
    Ok((
        [(axum::http::header::HeaderName::from_static("hx-refresh"), "true")],
        Html(format!("<span class=\"text-emerald-600\">Depósito {nombre} creado</span>")),
    ).into_response())
}

#[derive(Deserialize)]
struct TransferirDepositoForm {
    deposito_id: i64,
    unidad_id: i64,
    accion: String,
    notas: Option<String>,
}

async fn ui_deposito_transferir_post(
    State(st): State<AppState>,
    axum::Extension(sess): axum::Extension<AuthSession>,
    axum::Form(f): axum::Form<TransferirDepositoForm>,
) -> Result<axum::response::Response, ApiError> {
    let (new_dep, tipo_mov) = if f.accion == "entrada" {
        let est_opt: Option<String> = sqlx::query_scalar(
            "SELECT estado_produccion FROM produccion_unidadfisica WHERE id = ? AND is_deleted = 0 LIMIT 1",
        )
        .bind(f.unidad_id)
        .fetch_optional(&st.pool)
        .await?;
        match est_opt.as_deref() {
            None => {
                return Ok(Html(format!(
                    "<span class=\"text-rose-600 font-semibold\">Unidad #{} no encontrada o eliminada.</span>",
                    f.unidad_id
                ))
                .into_response());
            }
            Some("VENDIDO") => {
                return Ok(Html(format!(
                    "<span class=\"text-rose-600 font-semibold\">No se puede ingresar al depósito la unidad #{} porque está VENDIDO.</span>",
                    f.unidad_id
                ))
                .into_response());
            }
            Some(_) => {}
        }
        (Some(f.deposito_id), "ENTRADA")
    } else {
        (None, "SALIDA")
    };
    sqlx::query("UPDATE produccion_unidadfisica SET deposito_id = ?, fecha_actualizacion = NOW(6) WHERE id = ? AND is_deleted = 0")
        .bind(new_dep)
        .bind(f.unidad_id)
        .execute(&st.pool)
        .await?;
    sqlx::query(
        "INSERT INTO produccion_depositomovimiento (deposito_id, unidad_fisica_id, tipo_movimiento, fecha, usuario_id, notas) VALUES (?, ?, ?, NOW(6), ?, ?)",
    )
    .bind(f.deposito_id)
    .bind(f.unidad_id)
    .bind(tipo_mov)
    .bind(sess.user_id)
    .bind(f.notas.unwrap_or_default())
    .execute(&st.pool)
    .await?;
    st.cache.invalidate(&[cache::CacheTag::Stock, cache::CacheTag::Depositos]);
    Ok((
        [(axum::http::header::HeaderName::from_static("hx-refresh"), "true")],
        Html(format!("<span class=\"text-emerald-600 font-semibold\">Movimiento {tipo_mov} registrado para unidad #{}</span>", f.unidad_id)),
    ).into_response())
}

async fn ui_unidad_imprimir_corte(
    State(st): State<AppState>,
    axum::extract::Path(id): axum::extract::Path<i64>,
) -> Result<Html<String>, ApiError> {
    use sqlx::Row;
    let r = sqlx::query(
        "SELECT u.id, u.estado_produccion, COALESCE(CAST(u.notas_medidas AS CHAR), '') AS notas_medidas, \
                COALESCE(CAST(u.notas_produccion AS CHAR), '') AS notas_produccion, \
                DATE_FORMAT(DATE_SUB(u.fecha_corte, INTERVAL 3 HOUR), '%d/%m/%Y %H:%i') AS fecha_corte, \
                u.taller_corte_id, tc.nombre AS tc_nombre, \
                u.taller_confeccion_id, tf.nombre AS tf_nombre, \
                m.nombre AS m_nombre, m.talle AS m_talle, m.color AS m_color, m.genero AS m_genero, \
                COALESCE(m.imagen, '') AS m_imagen, \
                p.id AS ped_id, p.nombre_comprador AS ped_comprador, cl.nombre AS ped_cliente \
         FROM produccion_unidadfisica u \
         LEFT JOIN produccion_modelo m ON m.id = u.modelo_id \
         LEFT JOIN produccion_taller tc ON tc.id = u.taller_corte_id \
         LEFT JOIN produccion_taller tf ON tf.id = u.taller_confeccion_id \
         LEFT JOIN ventas_pedido p ON p.id = u.pedido_id \
         LEFT JOIN ventas_cliente cl ON cl.id = p.cliente_id \
         WHERE u.id = ? LIMIT 1",
    )
    .bind(id)
    .fetch_optional(&st.pool)
    .await?
    .ok_or_else(|| ApiError(anyhow::anyhow!("Unidad #{id} no encontrada")))?;

    let tc_id: Option<i64> = r.get("taller_corte_id");
    let tf_id: Option<i64> = r.get("taller_confeccion_id");
    let taller_id = tc_id.or(tf_id).unwrap_or(1);
    let taller_nombre = r.get::<Option<String>, _>("tc_nombre").or_else(|| r.get::<Option<String>, _>("tf_nombre")).unwrap_or_else(|| "Taller".to_string());
    let taller = serde_json::json!({ "pk": taller_id, "nombre": taller_nombre });

    let m_nom: Option<String> = r.get("m_nombre");
    let modelo = m_nom.map(|n| serde_json::json!({
        "nombre": n,
        "talle": r.get::<Option<String>, _>("m_talle").unwrap_or_default(),
        "color": r.get::<Option<String>, _>("m_color").unwrap_or_default(),
        "genero": r.get::<Option<String>, _>("m_genero").unwrap_or_default(),
    }));
    let ped_id: Option<i64> = r.get("ped_id");
    let pedido = ped_id.map(|ppk| serde_json::json!({
        "pk": ppk,
        "nombre_comprador": r.get::<Option<String>, _>("ped_comprador").unwrap_or_default(),
        "cliente": r.get::<Option<String>, _>("ped_cliente").map(|n| serde_json::json!({ "nombre": n })),
    }));
    let unidad = serde_json::json!({
        "pk": r.get::<i64, _>("id"),
        "estado_produccion": r.get::<String, _>("estado_produccion"),
        "notas_medidas": r.get::<String, _>("notas_medidas"),
        "notas_produccion": r.get::<String, _>("notas_produccion"),
        "fecha_corte": r.get::<Option<String>, _>("fecha_corte").unwrap_or_default(),
        "modelo": modelo,
        "pedido": pedido,
    });
    let ped_img: Option<String> = if let Some(ppk) = ped_id {
        sqlx::query_scalar::<_, String>(
            "SELECT imagen FROM ventas_imagenpedido WHERE pedido_id = ? ORDER BY id ASC LIMIT 1",
        )
        .bind(ppk)
        .fetch_optional(&st.pool)
        .await
        .ok()
        .flatten()
    } else {
        None
    };
    let m_img: String = r.try_get("m_imagen").unwrap_or_default();
    let chosen_img = ped_img.filter(|s| !s.trim().is_empty()).or_else(|| {
        if m_img.trim().is_empty() { None } else { Some(m_img) }
    });
    let imagen_url = chosen_img.map(|p| {
        if p.starts_with("http://") || p.starts_with("https://") || p.starts_with("/media/") {
            p
        } else {
            format!("/media/{}", p.trim_start_matches('/'))
        }
    });

    let tmpl = st.tpl.get_template("produccion/imprimir_corte.html").map_err(anyhow::Error::from)?;
    let html = tmpl.render(minijinja::context!(
        app_name => "Koux Flexible",
        unidad => unidad,
        taller => taller,
        imagen_url => imagen_url,
    )).map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

async fn ui_taller_pago_comprobante(
    State(st): State<AppState>,
    axum::extract::Path(id): axum::extract::Path<i64>,
) -> Result<Html<String>, ApiError> {
    use sqlx::Row;
    let r = sqlx::query(
        "SELECT p.id, p.taller_id, t.nombre AS taller_nombre, t.tipo AS taller_tipo, \
                p.tipo, p.monto_total, \
                DATE_FORMAT(DATE_SUB(p.fecha, INTERVAL 3 HOUR), '%d/%m/%Y %H:%i') AS fecha, \
                COALESCE(CAST(p.notas AS CHAR), '') AS notas, \
                COALESCE(u.username, '—') AS user_name \
         FROM produccion_pagotaller p \
         JOIN produccion_taller t ON t.id = p.taller_id \
         LEFT JOIN auth_user u ON u.id = p.registrado_por_id \
         WHERE p.id = ? LIMIT 1",
    )
    .bind(id)
    .fetch_optional(&st.pool)
    .await?
    .ok_or_else(|| ApiError(anyhow::anyhow!("Pago #{id} no encontrado")))?;

    let u_rows = sqlx::query(
        "SELECT uf.id, uf.costo_corte_real, uf.costo_confeccion_real, \
                COALESCE(CAST(uf.notas_medidas AS CHAR), '') AS notas_medidas, \
                m.nombre AS m_nombre, m.talle AS m_talle, m.color AS m_color \
         FROM produccion_pagotaller_unidades pu \
         JOIN produccion_unidadfisica uf ON uf.id = pu.unidadfisica_id \
         LEFT JOIN produccion_modelo m ON m.id = uf.modelo_id \
         WHERE pu.pagotaller_id = ? ORDER BY uf.id ASC",
    )
    .bind(id)
    .fetch_all(&st.pool)
    .await
    .unwrap_or_default();

    let unidades: Vec<serde_json::Value> = u_rows.iter().map(|ur| {
        let m_nom: Option<String> = ur.get("m_nombre");
        serde_json::json!({
            "pk": ur.get::<i64, _>("id"),
            "notas_medidas": ur.get::<String, _>("notas_medidas"),
            "costo_corte_real": ur.get::<Decimal, _>("costo_corte_real").to_string(),
            "costo_confeccion_real": ur.get::<Decimal, _>("costo_confeccion_real").to_string(),
            "modelo": m_nom.map(|n| serde_json::json!({
                "nombre": n,
                "talle": ur.get::<Option<String>, _>("m_talle").unwrap_or_default(),
                "color": ur.get::<Option<String>, _>("m_color").unwrap_or_default(),
            })),
        })
    }).collect();

    let tipo_p: String = r.get("tipo");
    let pago = serde_json::json!({
        "pk": r.get::<i64, _>("id"),
        "tipo": tipo_p,
        "get_tipo_display": if tipo_p == "CORTE" { "Corte" } else { "Confección" },
        "monto_total": r.get::<Decimal, _>("monto_total").to_string(),
        "fecha": r.get::<Option<String>, _>("fecha").unwrap_or_default(),
        "notas": r.get::<String, _>("notas"),
        "registrado_por": { "username": r.get::<String, _>("user_name") },
        "taller": {
            "pk": r.get::<i64, _>("taller_id"),
            "nombre": r.get::<String, _>("taller_nombre"),
            "tipo": r.get::<String, _>("taller_tipo"),
        },
    });
    let tmpl = st.tpl.get_template("produccion/pago_comprobante.html").map_err(anyhow::Error::from)?;
    let html = tmpl.render(minijinja::context!(
        app_name => "Koux Flexible",
        pago => pago,
        unidades => unidades,
    )).map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

async fn ui_taller_remito_ver(
    State(st): State<AppState>,
    axum::extract::Path(id): axum::extract::Path<i64>,
) -> Result<Html<String>, ApiError> {
    use sqlx::Row;
    let r_row = sqlx::query(
        "SELECT r.id, r.taller_id, t.nombre AS taller_nombre, t.tipo AS taller_tipo, \
                COALESCE(t.contacto, '') AS taller_contacto, COALESCE(t.direccion, '') AS taller_direccion, \
                r.tipo, DATE_FORMAT(DATE_SUB(r.fecha, INTERVAL 3 HOUR), '%d/%m/%Y %H:%i') AS fecha, \
                COALESCE(CAST(r.notas AS CHAR), '') AS notas, \
                COALESCE(u.username, '—') AS user_name \
         FROM produccion_remitotaller r \
         JOIN produccion_taller t ON t.id = r.taller_id \
         LEFT JOIN auth_user u ON u.id = r.registrado_por_id \
         WHERE r.id = ? LIMIT 1",
    )
    .bind(id)
    .fetch_optional(&st.pool)
    .await?
    .ok_or_else(|| ApiError(anyhow::anyhow!("Remito #{id} no encontrado")))?;

    let taller_id: i64 = r_row.get("taller_id");
    let u_rows = sqlx::query(
        "SELECT uf.id, uf.estado_produccion, COALESCE(CAST(uf.notas_medidas AS CHAR), '') AS notas_medidas, \
                COALESCE(uf.costo_corte_real, 0) AS costo_corte_real, \
                COALESCE(uf.costo_confeccion_real, 0) AS costo_confeccion_real, \
                m.nombre AS m_nombre, m.talle AS m_talle, m.color AS m_color \
         FROM produccion_remitotaller_unidades ru \
         JOIN produccion_unidadfisica uf ON uf.id = ru.unidadfisica_id \
         LEFT JOIN produccion_modelo m ON m.id = uf.modelo_id \
         WHERE ru.remitotaller_id = ? ORDER BY uf.id ASC",
    )
    .bind(id)
    .fetch_all(&st.pool)
    .await
    .unwrap_or_default();

    let unidades: Vec<serde_json::Value> = u_rows.iter().map(|u| {
        let m_nom: Option<String> = u.get("m_nombre");
        serde_json::json!({
            "pk": u.get::<i64, _>("id"),
            "estado_produccion": u.get::<String, _>("estado_produccion"),
            "notas_medidas": u.get::<String, _>("notas_medidas"),
            "costo_corte_real": u.get::<Decimal, _>("costo_corte_real").to_string(),
            "costo_confeccion_real": u.get::<Decimal, _>("costo_confeccion_real").to_string(),
            "modelo": m_nom.map(|n| serde_json::json!({
                "nombre": n,
                "talle": u.get::<Option<String>, _>("m_talle").unwrap_or_default(),
                "color": u.get::<Option<String>, _>("m_color").unwrap_or_default(),
            })),
        })
    }).collect();

    let taller = serde_json::json!({
        "pk": taller_id,
        "nombre": r_row.get::<String, _>("taller_nombre"),
        "tipo": r_row.get::<String, _>("taller_tipo"),
        "contacto": r_row.get::<String, _>("taller_contacto"),
        "direccion": r_row.get::<String, _>("taller_direccion"),
    });
    let tipo_r: String = r_row.get("tipo");
    let remito = serde_json::json!({
        "pk": r_row.get::<i64, _>("id"),
        "tipo": tipo_r,
        "get_tipo_display": if tipo_r == "CORTE" { "Envío a Corte" } else { "Envío a Confección" },
        "fecha": r_row.get::<Option<String>, _>("fecha").unwrap_or_default(),
        "notas": r_row.get::<String, _>("notas"),
        "registrado_por": { "username": r_row.get::<String, _>("user_name") },
    });
    let tmpl = st.tpl.get_template("produccion/remito_taller_ver.html").map_err(anyhow::Error::from)?;
    let html = tmpl.render(minijinja::context!(
        app_name => "Koux Flexible",
        app_logo_url => Option::<String>::None,
        remito => remito,
        taller => taller,
        unidades => unidades,
    )).map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

async fn ui_taller_remito_eliminar_post(
    State(st): State<AppState>,
    axum::extract::Path(id): axum::extract::Path<i64>,
) -> Result<axum::response::Response, ApiError> {
    sqlx::query("DELETE FROM produccion_remitotaller WHERE id = ?")
        .bind(id)
        .execute(&st.pool)
        .await?;
    Ok((
        [(axum::http::header::HeaderName::from_static("hx-refresh"), "true")],
        Html(format!("<span class=\"text-amber-600\">Remito #{id} eliminado</span>")),
    ).into_response())
}

#[derive(Deserialize)]
struct MovimientoInsumoForm {
    insumo_id: i64,
    tipo: String,
    cantidad: Decimal,
    notas: Option<String>,
}

async fn ui_proveedores_insumo_post(
    State(st): State<AppState>,
    axum::Extension(sess): axum::Extension<AuthSession>,
    axum::Form(f): axum::Form<MovimientoInsumoForm>,
) -> Result<Html<String>, ApiError> {
    if f.cantidad <= Decimal::ZERO {
        return Ok(Html("<span class=\"text-red-500\">Cantidad debe ser mayor a 0.</span>".to_string()));
    }
    let tipo = if f.tipo == "SALIDA" { "SALIDA" } else { "ENTRADA" };
    let mut tx = st.pool.begin().await?;
    let exists: Option<i64> = sqlx::query_scalar(
        "SELECT id FROM produccion_insumo WHERE id = ? AND is_deleted = 0 LIMIT 1",
    )
    .bind(f.insumo_id)
    .fetch_optional(&mut *tx)
    .await?;
    if exists.is_none() {
        return Ok(Html(format!("<span class=\"text-amber-600\">Insumo #{} no encontrado.</span>", f.insumo_id)));
    }
    let mov = sqlx::query(
        "INSERT INTO produccion_movimientoinsumo (tipo, cantidad, notas, fecha, insumo_id, registrado_por_id) \
         VALUES (?, ?, ?, NOW(6), ?, ?)",
    )
    .bind(tipo)
    .bind(f.cantidad)
    .bind(f.notas.unwrap_or_default())
    .bind(f.insumo_id)
    .bind(sess.user_id)
    .execute(&mut *tx)
    .await?;
    let mid = mov.last_insert_id();
    sqlx::query(
        "INSERT INTO auditoria_registroauditoria \
         (fecha, accion, modelo, objeto_id, objeto_repr, cambios, ip, usuario_id, operador_nombre) \
         VALUES (NOW(6), 'CREAR', 'MovimientoInsumo', ?, ?, ?, NULL, ?, ?)",
    )
    .bind(mid as i64)
    .bind(format!("Movimiento #{mid} Insumo #{} ({tipo} {})", f.insumo_id, f.cantidad))
    .bind(serde_json::json!({ "insumo_id": f.insumo_id, "tipo": tipo, "cantidad": f.cantidad.to_string() }).to_string())
    .bind(sess.user_id)
    .bind(sess.auditor_name())
    .execute(&mut *tx)
    .await?;
    tx.commit().await?;
    Ok(Html(format!(
        "<span class=\"text-emerald-600 font-semibold\">Movimiento #{mid} ({tipo} {}) en Insumo #{}.</span>",
        f.cantidad, f.insumo_id
    )))
}

#[derive(Deserialize)]
struct RegistrarPagoForm {
    pedido_id: i64,
    monto: Decimal,
    moneda: Option<String>,
    metodo_pago_id: Option<String>,
    metodo_pago: Option<String>,
    notas: Option<String>,
}

async fn ui_pedidos_pago_post(
    State(st): State<AppState>,
    axum::Extension(sess): axum::Extension<AuthSession>,
    axum::Form(f): axum::Form<RegistrarPagoForm>,
) -> Result<axum::response::Response, ApiError> {
    if f.monto <= Decimal::ZERO {
        return Ok(Html("<span class=\"text-red-500\">Monto debe ser mayor a 0.</span>".to_string()).into_response());
    }
    let moneda = f.moneda.unwrap_or_else(|| "ARS".to_string());
    let notas = f.notas.unwrap_or_default();
    let mut mp_id: Option<i64> = f
        .metodo_pago_id
        .as_deref()
        .map(str::trim)
        .filter(|s| !s.is_empty())
        .and_then(|s| s.parse::<i64>().ok());
    if mp_id.is_none() {
        if let Some(mp_name) = f.metodo_pago.as_deref().map(str::trim).filter(|s| !s.is_empty()) {
            mp_id = sqlx::query_scalar("SELECT id FROM ventas_metodopago WHERE LOWER(nombre) LIKE LOWER(?) LIMIT 1")
                .bind(format!("%{mp_name}%"))
                .fetch_optional(&st.pool)
                .await?;
        }
    }
    let res = sqlx::query(
        "INSERT INTO ventas_pagopedido (monto, notas, fecha, metodo_pago_id, pedido_id, registrado_por_id, moneda) \
         VALUES (?, ?, NOW(6), ?, ?, ?, ?)",
    )
    .bind(f.monto)
    .bind(&notas)
    .bind(mp_id)
    .bind(f.pedido_id)
    .bind(sess.user_id)
    .bind(&moneda)
    .execute(&st.pool)
    .await?;
    let pago_id = res.last_insert_id();
    let _ = sqlx::query(
        "INSERT INTO auditoria_registroauditoria \
         (fecha, accion, modelo, objeto_id, objeto_repr, cambios, ip, usuario_id, operador_nombre) \
         VALUES (NOW(6), 'CREAR', 'PagoPedido', ?, ?, ?, NULL, ?, ?)",
    )
    .bind(pago_id as i64)
    .bind(format!("Pago #{pago_id} Pedido #{} ({moneda} {})", f.pedido_id, f.monto))
    .bind(serde_json::json!({ "pedido_id": f.pedido_id, "monto": f.monto.to_string(), "moneda": moneda, "metodo_pago_id": mp_id }).to_string())
    .bind(sess.user_id)
    .bind(sess.auditor_name())
    .execute(&st.pool)
    .await;
    Ok((
        [(axum::http::header::HeaderName::from_static("hx-refresh"), "true")],
        Html(format!(
            "<span class=\"text-emerald-600 font-semibold\">Pago #{pago_id} registrado en Pedido #{} ({moneda} {})</span>",
            f.pedido_id, f.monto
        )),
    ).into_response())
}

#[derive(Deserialize)]
struct AgregarItemPedidoForm {
    pedido_id: i64,
    modo: Option<String>,
    unidad_id: Option<String>,
    modelo_id: Option<String>,
    descripcion: Option<String>,
    precio: String,
    moneda: Option<String>,
}

async fn recalcular_total_pedido(pool: &sqlx::MySqlPool, pedido_id: i64) -> Result<Decimal, ApiError> {
    let total: Decimal = sqlx::query_scalar(
        "SELECT COALESCE(SUM(precio_final_cobrado), 0) FROM ventas_detallepedido WHERE pedido_id = ? AND is_deleted = 0",
    )
    .bind(pedido_id)
    .fetch_one(pool)
    .await?;
    sqlx::query("UPDATE ventas_pedido SET monto_total = ? WHERE id = ?")
        .bind(total)
        .bind(pedido_id)
        .execute(pool)
        .await?;
    Ok(total)
}

async fn ui_pedidos_agregar_item_post(
    State(st): State<AppState>,
    axum::Extension(sess): axum::Extension<AuthSession>,
    axum::Form(f): axum::Form<AgregarItemPedidoForm>,
) -> Result<axum::response::Response, ApiError> {
    let modo = f.modo.as_deref().unwrap_or("libre");
    let uid = f.unidad_id.as_deref().map(str::trim).filter(|s| !s.is_empty()).and_then(|s| s.parse::<i64>().ok());
    let mid = f.modelo_id.as_deref().map(str::trim).filter(|s| !s.is_empty()).and_then(|s| s.parse::<i64>().ok());
    let mut desc = f.descripcion.unwrap_or_default().trim().to_string();
    let mut precio = parse_dec_opt(Some(&f.precio));
    let moneda = f.moneda.unwrap_or_else(|| "ARS".to_string());
    let tipo_item = match modo {
        "stock" => "STOCK",
        "producir" => "PRODUCIR",
        "arreglo" => "ARREGLO",
        _ => "LIBRE",
    };

    let mut tx = st.pool.begin().await?;
    if let Some(u_id) = uid {
        if let Some(row) = sqlx::query(
            "SELECT CONCAT('#', uf.id, ' ', m.nombre, ' T:', m.talle, ' ', m.color) AS label, m.precio_lista \
             FROM produccion_unidadfisica uf JOIN produccion_modelo m ON m.id = uf.modelo_id \
             WHERE uf.id = ? AND uf.is_deleted = 0 LIMIT 1",
        )
        .bind(u_id)
        .fetch_optional(&mut *tx)
        .await?
        {
            let upd = sqlx::query(
                "UPDATE produccion_unidadfisica \
                 SET estado_produccion = 'VENDIDO', pedido_id = ?, fecha_vendido = NOW(6), deposito_id = NULL, fecha_actualizacion = NOW(6) \
                 WHERE id = ? AND is_deleted = 0 AND estado_produccion = 'STOCK' AND pedido_id IS NULL",
            )
            .bind(f.pedido_id)
            .bind(u_id)
            .execute(&mut *tx)
            .await?;
            if upd.rows_affected() == 0 {
                let _ = tx.rollback().await;
                return Ok(Html(format!(
                    "<span class=\"text-rose-600 font-semibold\">La unidad #{u_id} no está disponible en STOCK libre.</span>"
                ))
                .into_response());
            }
            if desc.is_empty() {
                desc = sqlx::Row::get::<String, _>(&row, "label");
            }
            if precio <= Decimal::ZERO {
                precio = sqlx::Row::get::<Decimal, _>(&row, "precio_lista");
            }
        } else {
            let _ = tx.rollback().await;
            return Ok(Html(format!(
                "<span class=\"text-rose-600 font-semibold\">Unidad #{u_id} no encontrada.</span>"
            ))
            .into_response());
        }
    } else if let Some(m_id) = mid {
        if let Some(row) = sqlx::query(
            "SELECT CONCAT(nombre, ' T:', talle, ' ', color) AS label, precio_lista FROM produccion_modelo WHERE id = ? LIMIT 1",
        )
        .bind(m_id)
        .fetch_optional(&mut *tx)
        .await?
        {
            if desc.is_empty() {
                desc = format!("[PRODUCIR] {}", sqlx::Row::get::<String, _>(&row, "label"));
            }
            if precio <= Decimal::ZERO {
                precio = sqlx::Row::get::<Decimal, _>(&row, "precio_lista");
            }
        }
    }

    if desc.is_empty() {
        desc = format!("Ítem {tipo_item}");
    }

    let estado_previo = if uid.is_some() { "STOCK" } else { "PENDIENTE" };
    sqlx::query(
        "INSERT INTO ventas_detallepedido \
         (is_deleted, descripcion, tipo_item, precio_final_cobrado, moneda_pago, pedido_id, unidad_fisica_id, estado_previo, costo_corte_manual, costo_confeccion_manual, costo_insumos_manual) \
         VALUES (0, ?, ?, ?, ?, ?, ?, ?, 0, 0, 0)",
    )
    .bind(&desc)
    .bind(tipo_item)
    .bind(precio)
    .bind(&moneda)
    .bind(f.pedido_id)
    .bind(uid)
    .bind(estado_previo)
    .execute(&mut *tx)
    .await?;
    tx.commit().await?;
    st.cache.invalidate(&[cache::CacheTag::Ventas, cache::CacheTag::Pedidos, cache::CacheTag::Stock, cache::CacheTag::Modelos, cache::CacheTag::Depositos]);

    let _ = recalcular_total_pedido(&st.pool, f.pedido_id).await?;
    let _ = sqlx::query(
        "INSERT INTO auditoria_registroauditoria (fecha, accion, modelo, objeto_id, objeto_repr, cambios, ip, usuario_id, operador_nombre) \
         VALUES (NOW(6), 'EDITAR', 'Pedido', ?, ?, ?, NULL, ?, ?)",
    )
    .bind(f.pedido_id)
    .bind(format!("Item agregado a Pedido #{}: {desc}", f.pedido_id))
    .bind(serde_json::json!({ "descripcion": desc, "precio": precio.to_string(), "tipo_item": tipo_item }).to_string())
    .bind(sess.user_id)
    .bind(sess.auditor_name())
    .execute(&st.pool)
    .await;

    Ok((
        [(axum::http::header::HeaderName::from_static("hx-refresh"), "true")],
        Html(format!("<span class=\"text-emerald-600 font-semibold\">Ítem agregado: {desc}</span>")),
    ).into_response())
}

#[derive(Deserialize)]
struct ItemPrecioForm {
    detalle_id: i64,
    pedido_id: i64,
    precio: String,
}

async fn ui_pedidos_item_precio_post(
    State(st): State<AppState>,
    axum::Form(f): axum::Form<ItemPrecioForm>,
) -> Result<axum::response::Response, ApiError> {
    let precio = parse_dec_opt(Some(&f.precio));
    sqlx::query("UPDATE ventas_detallepedido SET precio_final_cobrado = ? WHERE id = ? AND pedido_id = ?")
        .bind(precio)
        .bind(f.detalle_id)
        .bind(f.pedido_id)
        .execute(&st.pool)
        .await?;
    let _ = recalcular_total_pedido(&st.pool, f.pedido_id).await?;
    Ok((
        [(axum::http::header::HeaderName::from_static("hx-refresh"), "true")],
        Html("<span class=\"text-emerald-600\">Precio actualizado</span>".to_string()),
    ).into_response())
}

#[derive(Deserialize)]
struct ItemEliminarForm {
    detalle_id: i64,
    pedido_id: i64,
}

async fn ui_pedidos_item_eliminar_post(
    State(st): State<AppState>,
    axum::Extension(sess): axum::Extension<AuthSession>,
    axum::Form(f): axum::Form<ItemEliminarForm>,
) -> Result<axum::response::Response, ApiError> {
    let mut tx = st.pool.begin().await?;
    let uid: Option<i64> = sqlx::query_scalar(
        "SELECT unidad_fisica_id FROM ventas_detallepedido WHERE id = ? AND pedido_id = ? LIMIT 1",
    )
    .bind(f.detalle_id)
    .bind(f.pedido_id)
    .fetch_optional(&mut *tx)
    .await?
    .flatten();
    sqlx::query("UPDATE ventas_detallepedido SET is_deleted = 1, deleted_at = NOW(6), deleted_by_id = ?, unidad_fisica_id = NULL WHERE id = ? AND pedido_id = ?")
        .bind(sess.user_id)
        .bind(f.detalle_id)
        .bind(f.pedido_id)
        .execute(&mut *tx)
        .await?;
    if let Some(u) = uid {
        if let Some(urow) = sqlx::query(
            "SELECT modelo_id, COALESCE(es_arreglo, 0) AS es_arr, COALESCE(es_personalizada, 0) AS es_pers \
             FROM produccion_unidadfisica WHERE id = ? AND is_deleted = 0 LIMIT 1",
        )
        .bind(u)
        .fetch_optional(&mut *tx)
        .await?
        {
            let mid: Option<i64> = sqlx::Row::get(&urow, "modelo_id");
            let es_arr: bool = sqlx::Row::get::<i8, _>(&urow, "es_arr") != 0;
            let es_pers: bool = sqlx::Row::get::<i8, _>(&urow, "es_pers") != 0;
            if mid.is_some() && !es_arr && !es_pers {
                sqlx::query(
                    "UPDATE produccion_unidadfisica SET estado_produccion = 'STOCK', pedido_id = NULL, fecha_vendido = NULL, fecha_actualizacion = NOW(6) WHERE id = ?",
                )
                .bind(u)
                .execute(&mut *tx)
                .await?;
            } else {
                sqlx::query(
                    "UPDATE produccion_unidadfisica SET is_deleted = 1, deleted_at = NOW(6), deleted_by_id = ?, pedido_id = NULL, deposito_id = NULL, fecha_actualizacion = NOW(6) WHERE id = ?",
                )
                .bind(sess.user_id)
                .bind(u)
                .execute(&mut *tx)
                .await?;
            }
        }
    }
    tx.commit().await?;
    let _ = recalcular_total_pedido(&st.pool, f.pedido_id).await?;
    st.cache.invalidate(&[cache::CacheTag::Ventas, cache::CacheTag::Pedidos, cache::CacheTag::Stock, cache::CacheTag::Modelos, cache::CacheTag::Depositos]);
    Ok((
        [(axum::http::header::HeaderName::from_static("hx-refresh"), "true")],
        Html("<span class=\"text-amber-600\">Ítem eliminado</span>".to_string()),
    ).into_response())
}

#[derive(Deserialize)]
struct PagoEliminarForm {
    pago_id: i64,
}

async fn ui_pedidos_pago_eliminar_post(
    State(st): State<AppState>,
    axum::Form(f): axum::Form<PagoEliminarForm>,
) -> Result<axum::response::Response, ApiError> {
    sqlx::query("DELETE FROM ventas_pagopedido WHERE id = ?")
        .bind(f.pago_id)
        .execute(&st.pool)
        .await?;
    Ok((
        [(axum::http::header::HeaderName::from_static("hx-refresh"), "true")],
        Html("<span class=\"text-amber-600\">Pago eliminado</span>".to_string()),
    ).into_response())
}

async fn ui_pedidos_remito(
    State(st): State<AppState>,
    axum::extract::Path(id): axum::extract::Path<i64>,
) -> Result<Html<String>, ApiError> {
    let det = koux_db::ventas_get_pedido_detalle(&st.pool, id)
        .await?
        .ok_or_else(|| ApiError(anyhow::anyhow!("Pedido #{} no encontrado", id)))?;
    let tmpl = st
        .tpl
        .get_template("ventas/remito_pedido.html")
        .map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            hdr => det.header,
            items => det.items,
            pagos => det.pagos,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

#[derive(Deserialize)]
struct PagoProveedorForm {
    proveedor_id: i64,
    monto: String,
    moneda: Option<String>,
    notas: Option<String>,
}

async fn ui_proveedores_pago_post(
    State(st): State<AppState>,
    axum::Extension(sess): axum::Extension<AuthSession>,
    axum::Form(f): axum::Form<PagoProveedorForm>,
) -> Result<Html<String>, ApiError> {
    let monto = parse_dec_opt(Some(&f.monto));
    let mon = f.moneda.as_deref().unwrap_or("ARS");
    let pid = koux_db::prod_registrar_pago_proveedor(
        &st.pool,
        f.proveedor_id,
        monto,
        mon,
        f.notas.as_deref().unwrap_or(""),
        Some(sess.user_id),
    )
    .await?;
    Ok(Html(format!(
        "<span class=\"text-emerald-600 font-semibold\">Pago #{pid} a Proveedor #{} ({mon} {monto}) registrado.</span>",
        f.proveedor_id
    )))
}

async fn ui_costos_fijos(State(st): State<AppState>) -> Result<Html<String>, ApiError> {
    let costos = koux_db::prod_listar_costos_fijos(&st.pool).await?;
    let tmpl = st.tpl.get_template("produccion/costos_fijos.html").map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            costos => costos,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

#[derive(Deserialize)]
struct CostoFijoForm {
    empresa: String,
    servicio: String,
    monto: String,
    moneda: Option<String>,
    periodicidad: Option<String>,
    notas: Option<String>,
}

async fn ui_costos_fijos_post(
    State(st): State<AppState>,
    axum::Form(f): axum::Form<CostoFijoForm>,
) -> Result<axum::response::Redirect, ApiError> {
    koux_db::prod_crear_costo_fijo(
        &st.pool,
        &f.empresa,
        &f.servicio,
        parse_dec_opt(Some(&f.monto)),
        f.moneda.as_deref().unwrap_or("ARS"),
        f.periodicidad.as_deref().unwrap_or("MENSUAL"),
        f.notas.as_deref().unwrap_or(""),
    )
    .await?;
    Ok(axum::response::Redirect::to("/costos/fijos"))
}

async fn ui_costos_fijos_toggle_post(
    State(st): State<AppState>,
    axum::extract::Path(id): axum::extract::Path<i64>,
) -> Result<Html<String>, ApiError> {
    let activo = koux_db::prod_toggle_costo_fijo(&st.pool, id).await?;
    Ok(Html(format!(
        "<div class=\"alert alert-success text-xs\"><span>Costo fijo #{id} -> {}.</span></div>",
        if activo { "Activo" } else { "Inactivo" }
    )))
}

async fn ui_admin_ajustes(
    State(st): State<AppState>,
    axum::Extension(sess): axum::Extension<AuthSession>,
    headers: HeaderMap,
) -> Result<Html<String>, ApiError> {
    use sqlx::Row;

    let cfg_row = sqlx::query(
        "SELECT COALESCE(formato_precio, 'AR') AS formato_precio, COALESCE(nombre_app, 'Koux Flexible') AS nombre_app, \
                COALESCE(logo, '') AS logo, COALESCE(favicon, '') AS favicon, \
                COALESCE(remito_titulo, '') AS remito_titulo, COALESCE(remito_telefono, '') AS remito_telefono, \
                COALESCE(remito_email, '') AS remito_email, COALESCE(remito_direccion, '') AS remito_direccion, \
                COALESCE(sidebar_color_ventas, '#4f46e5') AS sc_ventas, \
                COALESCE(sidebar_color_modelos, '#7c3aed') AS sc_modelos, \
                COALESCE(sidebar_color_talleres, '#f59e0b') AS sc_talleres, \
                COALESCE(sidebar_color_depositos, '#10b981') AS sc_depositos, \
                COALESCE(sidebar_color_pedidos, '#0ea5e9') AS sc_pedidos, \
                COALESCE(sidebar_color_fiscal, '#059669') AS sc_fiscal, \
                COALESCE(sidebar_color_insumos, '#ec4899') AS sc_insumos, \
                COALESCE(sidebar_color_reportes, '#6366f1') AS sc_reportes, \
                COALESCE(sidebar_color_auditoria, '#64748b') AS sc_auditoria, \
                COALESCE(sidebar_color_ajustes, '#dc2626') AS sc_ajustes \
         FROM produccion_configuracionsistema LIMIT 1",
    )
    .fetch_optional(&st.pool)
    .await?;

    let config = if let Some(r) = cfg_row {
        let logo_s: String = r.try_get("logo").unwrap_or_default();
        let fav_s: String = r.try_get("favicon").unwrap_or_default();
        serde_json::json!({
            "formato_precio": r.try_get::<String, _>("formato_precio").unwrap_or_else(|_| "AR".to_string()),
            "nombre_app": r.try_get::<String, _>("nombre_app").unwrap_or_else(|_| "Koux Flexible".to_string()),
            "logo": if logo_s.is_empty() { serde_json::Value::Null } else { serde_json::json!({ "url": format!("/media/{}", logo_s) }) },
            "favicon": if fav_s.is_empty() { serde_json::Value::Null } else { serde_json::json!({ "url": format!("/media/{}", fav_s) }) },
            "remito_titulo": r.try_get::<String, _>("remito_titulo").unwrap_or_default(),
            "remito_telefono": r.try_get::<String, _>("remito_telefono").unwrap_or_default(),
            "remito_email": r.try_get::<String, _>("remito_email").unwrap_or_default(),
            "remito_direccion": r.try_get::<String, _>("remito_direccion").unwrap_or_default(),
            "sidebar_color_ventas": r.try_get::<String, _>("sc_ventas").unwrap_or_else(|_| "#4f46e5".to_string()),
            "sidebar_color_modelos": r.try_get::<String, _>("sc_modelos").unwrap_or_else(|_| "#7c3aed".to_string()),
            "sidebar_color_talleres": r.try_get::<String, _>("sc_talleres").unwrap_or_else(|_| "#f59e0b".to_string()),
            "sidebar_color_depositos": r.try_get::<String, _>("sc_depositos").unwrap_or_else(|_| "#10b981".to_string()),
            "sidebar_color_pedidos": r.try_get::<String, _>("sc_pedidos").unwrap_or_else(|_| "#0ea5e9".to_string()),
            "sidebar_color_fiscal": r.try_get::<String, _>("sc_fiscal").unwrap_or_else(|_| "#059669".to_string()),
            "sidebar_color_insumos": r.try_get::<String, _>("sc_insumos").unwrap_or_else(|_| "#ec4899".to_string()),
            "sidebar_color_reportes": r.try_get::<String, _>("sc_reportes").unwrap_or_else(|_| "#6366f1".to_string()),
            "sidebar_color_auditoria": r.try_get::<String, _>("sc_auditoria").unwrap_or_else(|_| "#64748b".to_string()),
            "sidebar_color_ajustes": r.try_get::<String, _>("sc_ajustes").unwrap_or_else(|_| "#dc2626".to_string()),
        })
    } else {
        serde_json::json!({ "formato_precio": "AR", "nombre_app": "Koux Flexible" })
    };

    let int_row = sqlx::query(
        "SELECT COALESCE(ml_pull_url, '') AS ml_pull_url, COALESCE(ml_pull_api_key, '') AS ml_pull_api_key, \
                COALESCE(ml_pull_api_secret, '') AS ml_pull_api_secret, CAST(COALESCE(ml_pull_timeout_s, 25) AS SIGNED) AS ml_pull_timeout_s, \
                CAST(COALESCE(ml_comision_clasica_porcentaje, 16.5) AS DOUBLE) AS ml_clasica, \
                CAST(COALESCE(ml_comision_premium_porcentaje, 33.0) AS DOUBLE) AS ml_premium, \
                CAST(COALESCE(ml_costo_fijo_por_venta, 0) AS DOUBLE) AS ml_fijo, \
                COALESCE(woo_base_url, '') AS woo_base_url, COALESCE(woo_consumer_key, '') AS woo_consumer_key, \
                COALESCE(woo_consumer_secret, '') AS woo_consumer_secret, COALESCE(woo_username, '') AS woo_username, \
                COALESCE(woo_app_password, '') AS woo_app_password, CAST(COALESCE(woo_timeout_s, 20) AS SIGNED) AS woo_timeout_s, \
                COALESCE(woo_push_url, '') AS woo_push_url, COALESCE(woo_push_api_key, '') AS woo_push_api_key, \
                COALESCE(woo_push_api_secret, '') AS woo_push_api_secret, CAST(COALESCE(woo_push_timeout_s, 25) AS SIGNED) AS woo_push_timeout_s, \
                COALESCE(woo_sync_canal, 'Web') AS woo_sync_canal, COALESCE(woo_sync_metodo_pago, 'Tarjeta') AS woo_sync_metodo_pago, \
                COALESCE(correo_tracking_url, '') AS correo_tracking_url, COALESCE(correo_tracking_preload_url, '') AS correo_tracking_preload_url, \
                CAST(COALESCE(correo_tracking_timeout_s, 12) AS SIGNED) AS correo_tracking_timeout_s, COALESCE(correo_tracking_user_agent, '') AS correo_tracking_user_agent, \
                COALESCE(correo_remitente_nombre, '') AS correo_remitente_nombre, COALESCE(correo_remitente_domicilio, '') AS correo_remitente_domicilio, \
                COALESCE(correo_remitente_cp, '') AS correo_remitente_cp, COALESCE(correo_remitente_localidad, '') AS correo_remitente_localidad, \
                COALESCE(correo_remitente_provincia, '') AS correo_remitente_provincia, COALESCE(correo_remitente_telefono, '') AS correo_remitente_telefono, \
                COALESCE(correo_remitente_cuit, '') AS correo_remitente_cuit, COALESCE(correo_remitente_email, '') AS correo_remitente_email, \
                COALESCE(correo_oer_url, '') AS correo_oer_url, COALESCE(correo_servicio_tipo, '') AS correo_servicio_tipo, \
                COALESCE(correo_sync_enabled, 0) AS correo_sync_enabled, CAST(COALESCE(correo_sync_interval_minutes, 60) AS SIGNED) AS correo_sync_interval_minutes \
         FROM produccion_configuracionintegraciones LIMIT 1",
    )
    .fetch_optional(&st.pool)
    .await?;

    let intcfg = if let Some(r) = int_row {
        serde_json::json!({
            "ml_pull_url": r.try_get::<String, _>("ml_pull_url").unwrap_or_default(),
            "ml_pull_api_key": r.try_get::<String, _>("ml_pull_api_key").unwrap_or_default(),
            "ml_pull_api_secret": r.try_get::<String, _>("ml_pull_api_secret").unwrap_or_default(),
            "ml_pull_timeout_s": r.try_get::<i64, _>("ml_pull_timeout_s").unwrap_or(25),
            "ml_comision_clasica_porcentaje": r.try_get::<f64, _>("ml_clasica").unwrap_or(16.5),
            "ml_comision_premium_porcentaje": r.try_get::<f64, _>("ml_premium").unwrap_or(33.0),
            "ml_costo_fijo_por_venta": r.try_get::<f64, _>("ml_fijo").unwrap_or(0.0),
            "woo_base_url": r.try_get::<String, _>("woo_base_url").unwrap_or_default(),
            "woo_consumer_key": r.try_get::<String, _>("woo_consumer_key").unwrap_or_default(),
            "woo_consumer_secret": r.try_get::<String, _>("woo_consumer_secret").unwrap_or_default(),
            "woo_username": r.try_get::<String, _>("woo_username").unwrap_or_default(),
            "woo_app_password": r.try_get::<String, _>("woo_app_password").unwrap_or_default(),
            "woo_timeout_s": r.try_get::<i64, _>("woo_timeout_s").unwrap_or(20),
            "woo_push_url": r.try_get::<String, _>("woo_push_url").unwrap_or_default(),
            "woo_push_api_key": r.try_get::<String, _>("woo_push_api_key").unwrap_or_default(),
            "woo_push_api_secret": r.try_get::<String, _>("woo_push_api_secret").unwrap_or_default(),
            "woo_push_timeout_s": r.try_get::<i64, _>("woo_push_timeout_s").unwrap_or(25),
            "woo_sync_canal": r.try_get::<String, _>("woo_sync_canal").unwrap_or_else(|_| "Web".to_string()),
            "woo_sync_metodo_pago": r.try_get::<String, _>("woo_sync_metodo_pago").unwrap_or_else(|_| "Tarjeta".to_string()),
            "correo_tracking_url": r.try_get::<String, _>("correo_tracking_url").unwrap_or_default(),
            "correo_tracking_preload_url": r.try_get::<String, _>("correo_tracking_preload_url").unwrap_or_default(),
            "correo_tracking_timeout_s": r.try_get::<i64, _>("correo_tracking_timeout_s").unwrap_or(12),
            "correo_tracking_user_agent": r.try_get::<String, _>("correo_tracking_user_agent").unwrap_or_default(),
            "correo_remitente_nombre": r.try_get::<String, _>("correo_remitente_nombre").unwrap_or_default(),
            "correo_remitente_domicilio": r.try_get::<String, _>("correo_remitente_domicilio").unwrap_or_default(),
            "correo_remitente_cp": r.try_get::<String, _>("correo_remitente_cp").unwrap_or_default(),
            "correo_remitente_localidad": r.try_get::<String, _>("correo_remitente_localidad").unwrap_or_default(),
            "correo_remitente_provincia": r.try_get::<String, _>("correo_remitente_provincia").unwrap_or_default(),
            "correo_remitente_telefono": r.try_get::<String, _>("correo_remitente_telefono").unwrap_or_default(),
            "correo_remitente_cuit": r.try_get::<String, _>("correo_remitente_cuit").unwrap_or_default(),
            "correo_remitente_email": r.try_get::<String, _>("correo_remitente_email").unwrap_or_default(),
            "correo_oer_url": r.try_get::<String, _>("correo_oer_url").unwrap_or_default(),
            "correo_servicio_tipo": r.try_get::<String, _>("correo_servicio_tipo").unwrap_or_default(),
            "correo_sync_enabled": r.try_get::<bool, _>("correo_sync_enabled").unwrap_or(false),
            "correo_sync_interval_minutes": r.try_get::<i64, _>("correo_sync_interval_minutes").unwrap_or(60),
        })
    } else {
        serde_json::json!({})
    };

    let formato_precio_choices = vec![
        serde_json::json!({ "value": "DOT_MIL", "title": "Punto miles, sin decimales", "example": "1.000" }),
        serde_json::json!({ "value": "COMMA_MIL", "title": "Coma miles, sin decimales", "example": "1,000" }),
        serde_json::json!({ "value": "DOT_MIL_DEC", "title": "Punto miles, coma decimal", "example": "1.000,50" }),
        serde_json::json!({ "value": "SIN_SEP", "title": "Sin separador", "example": "1000" }),
    ];

    let ui_floating = koux_db::get_ui_floating_prefs(&st.pool).await.unwrap_or_default();
    let chat_bubbles_enabled = ui_floating.chat_bubbles_desktop || ui_floating.chat_bubbles_mobile;
    let chat_prioritize_ml = koux_db::get_chat_prioritize_ml(&st.pool).await.unwrap_or(true);
    let home_default_url = chat2_routes::resolve_home_default_url(&st).await;
    let home_default_choices = vec![
        serde_json::json!({ "value": "/ventas", "label": "Ventas (Dashboard)" }),
        serde_json::json!({ "value": "/pedidos", "label": "Pedidos" }),
        serde_json::json!({ "value": "/talleres", "label": "Talleres" }),
        serde_json::json!({ "value": "/chat", "label": "Chat Center" }),
        serde_json::json!({ "value": "/insumos", "label": "Insumos" }),
        serde_json::json!({ "value": "/modelos", "label": "Modelos y Stock" }),
        serde_json::json!({ "value": "/produccion/pipeline", "label": "Pipeline de Producción" }),
        serde_json::json!({ "value": "/meta", "label": "Meta Suite (IG/FB + Ads)" }),
        serde_json::json!({ "value": "/fiscal", "label": "Fiscal" }),
        serde_json::json!({ "value": "/ventas/reportes", "label": "Reportes" }),
        serde_json::json!({ "value": "/competencia", "label": "Competencia" }),
    ];
    let cache_stats = st.cache.stats();
    let pin_persist_enabled = pin_routes::is_persist_enabled(&headers);

    let tmpl = st.tpl.get_template("produccion/ajustes.html").map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => sess.username,
            config => config,
            intcfg => intcfg,
            formato_precio_choices => formato_precio_choices,
            chat_bubbles_enabled => chat_bubbles_enabled,
            chat_bubbles_desktop => ui_floating.chat_bubbles_desktop,
            chat_bubbles_mobile => ui_floating.chat_bubbles_mobile,
            fab_nueva_venta_mobile => ui_floating.fab_nueva_venta_mobile,
            chat_prioritize_ml => chat_prioritize_ml,
            home_default_url => home_default_url,
            home_default_choices => home_default_choices,
            cache_stats => cache_stats,
            pin_persist_enabled => pin_persist_enabled,
            operador_is_admin => sess.operador_is_admin,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

async fn ui_admin_integraciones(State(st): State<AppState>) -> Result<Html<String>, ApiError> {
    let cfg = koux_db::prod_get_integraciones(&st.pool).await?;
    let tmpl = st.tpl.get_template("produccion/integraciones.html").map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            cfg => cfg,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

#[derive(Deserialize)]
struct IntegracionesFlagsForm {
    ml_sync_enabled: Option<String>,
    ml_sync_interval_minutes: Option<u16>,
    correo_sync_enabled: Option<String>,
    correo_sync_interval_minutes: Option<u16>,
}

async fn ui_admin_integraciones_post(
    State(st): State<AppState>,
    axum::Form(f): axum::Form<IntegracionesFlagsForm>,
) -> Result<Html<String>, ApiError> {
    koux_db::prod_actualizar_integraciones_flags(
        &st.pool,
        f.ml_sync_enabled.is_some(),
        f.ml_sync_interval_minutes.unwrap_or(15),
        f.correo_sync_enabled.is_some(),
        f.correo_sync_interval_minutes.unwrap_or(60),
    )
    .await?;
    Ok(Html(
        "<div class=\"alert alert-success text-xs\"><span>Configuración de integraciones actualizada.</span></div>".to_string(),
    ))
}

#[derive(Deserialize)]
struct AsignarUnidadForm {
    pedido_id: i64,
    unidad_id: i64,
    precio_cobrado: Option<Decimal>,
}

async fn ui_pedidos_asignar_unidad_post(
    State(st): State<AppState>,
    axum::Extension(sess): axum::Extension<AuthSession>,
    axum::Form(f): axum::Form<AsignarUnidadForm>,
) -> Result<Html<String>, ApiError> {
    use sqlx::Row;
    let mut tx = st.pool.begin().await?;
    let urow = sqlx::query(
        "SELECT u.id, u.estado_produccion, u.pedido_id, \
                COALESCE(m.nombre, 'Unidad') AS m_nom, COALESCE(m.talle, '') AS m_talle, \
                COALESCE(m.color, '') AS m_color, COALESCE(m.precio_lista, 0.00) AS m_pvp \
         FROM produccion_unidadfisica u \
         LEFT JOIN produccion_modelo m ON m.id = u.modelo_id \
         WHERE u.id = ? AND u.is_deleted = 0 FOR UPDATE",
    )
    .bind(f.unidad_id)
    .fetch_optional(&mut *tx)
    .await?;
    let Some(ur) = urow else {
        return Ok(Html(format!("<span class=\"text-amber-600\">Unidad #{} no encontrada.</span>", f.unidad_id)));
    };
    let est: String = ur.get("estado_produccion");
    let pid_cur: Option<i64> = ur.get("pedido_id");
    if est != "STOCK" || pid_cur.is_some() {
        return Ok(Html(format!(
            "<span class=\"text-amber-600\">Unidad #{} no disponible en STOCK (estado={est}).</span>",
            f.unidad_id
        )));
    }
    let m_nom: String = ur.get("m_nom");
    let m_talle: String = ur.get("m_talle");
    let m_color: String = ur.get("m_color");
    let m_pvp: Decimal = ur.get("m_pvp");
    let precio = f.precio_cobrado.unwrap_or(m_pvp);
    let desc = format!("{m_nom} {m_talle} {m_color}").trim().to_string();

    sqlx::query(
        "UPDATE produccion_unidadfisica \
         SET estado_produccion = 'VENDIDO', fecha_vendido = NOW(6), fecha_actualizacion = NOW(6), pedido_id = ? \
         WHERE id = ?",
    )
    .bind(f.pedido_id)
    .bind(f.unidad_id)
    .execute(&mut *tx)
    .await?;

    let det = sqlx::query(
        "INSERT INTO ventas_detallepedido \
         (precio_final_cobrado, unidad_fisica_id, pedido_id, estado_previo, deleted_at, deleted_by_id, is_deleted, \
          descripcion, costo_confeccion_manual, costo_corte_manual, costo_insumos_manual, metodo_pago_id, moneda_pago, tipo_item) \
         VALUES (?, ?, ?, 'STOCK', NULL, NULL, 0, ?, 0.00, 0.00, 0.00, NULL, 'ARS', 'VENTA')",
    )
    .bind(precio)
    .bind(f.unidad_id)
    .bind(f.pedido_id)
    .bind(&desc)
    .execute(&mut *tx)
    .await?;
    let det_id = det.last_insert_id();

    sqlx::query(
        "INSERT INTO auditoria_registroauditoria \
         (fecha, accion, modelo, objeto_id, objeto_repr, cambios, ip, usuario_id, operador_nombre) \
         VALUES (NOW(6), 'EDITAR', 'UnidadFisica', ?, ?, ?, NULL, ?, ?)",
    )
    .bind(f.unidad_id)
    .bind(format!("Unidad #{} → VENDIDO (Pedido #{})", f.unidad_id, f.pedido_id))
    .bind(serde_json::json!({ "pedido_id": f.pedido_id, "detalle_id": det_id, "precio": precio.to_string() }).to_string())
    .bind(sess.user_id)
    .bind(sess.auditor_name())
    .execute(&mut *tx)
    .await?;

    tx.commit().await?;
    Ok(Html(format!(
        "<span class=\"text-emerald-600 font-semibold\">Unidad #{} asignada a Pedido #{} (Detalle #{det_id}, ${precio})</span>",
        f.unidad_id, f.pedido_id
    )))
}

async fn ui_stock_reconciliar_preview(State(st): State<AppState>) -> Result<Html<String>, ApiError> {
    let rep = koux_db::stock_reconciliar_apply(&st.pool, false).await?;
    Ok(Html(format!(
        "<div class=\"reconciliar-preview\">Stock sin fecha: <strong>{}</strong> | Vendido sin fecha: <strong>{}</strong></div>",
        rep.fixed_stock_fecha, rep.fixed_vendido_fecha
    )))
}

async fn ui_stock_reconciliar_apply_post(State(st): State<AppState>) -> Result<Html<String>, ApiError> {
    let rep = koux_db::stock_reconciliar_apply(&st.pool, true).await?;
    Ok(Html(format!(
        "<span class=\"text-emerald-600 font-semibold\">Reconciliado: {} stock, {} vendido.</span>",
        rep.fixed_stock_fecha, rep.fixed_vendido_fecha
    )))
}

#[derive(Deserialize)]
struct StockUnidadesQuery {
    estado: Option<String>,
    deposito_id: Option<String>,
    q: Option<String>,
    personalizada: Option<String>,
    tipo: Option<String>,
}

async fn ui_stock_unidades(
    State(st): State<AppState>,
    Query(q): Query<StockUnidadesQuery>,
) -> Result<Html<String>, ApiError> {
    let est = q.estado.unwrap_or_default();
    let dep_str = q.deposito_id.unwrap_or_default();
    let dep_id = dep_str.trim().parse::<i64>().ok();
    let term = q.q.unwrap_or_default();
    let tipo_eff = if q.personalizada.as_deref() == Some("1") {
        "personalizada".to_string()
    } else {
        q.tipo.unwrap_or_default()
    };

    let unidades = koux_db::stock_listar_unidades(&st.pool, Some(&est), dep_id, Some(&term), Some(&tipo_eff)).await?;
    let dep_rows = sqlx::query("SELECT id, nombre FROM produccion_deposito WHERE is_deleted = 0 ORDER BY nombre ASC")
        .fetch_all(&st.pool)
        .await?;
    let mod_rows = sqlx::query("SELECT id, CONCAT(nombre, ' T:', talle, ' ', color) AS nombre FROM produccion_modelo WHERE is_deleted = 0 ORDER BY nombre ASC, talle ASC LIMIT 500")
        .fetch_all(&st.pool)
        .await?;

    let depositos: Vec<serde_json::Value> = dep_rows
        .iter()
        .map(|r| serde_json::json!({
            "id": sqlx::Row::get::<i64, _>(r, "id").to_string(),
            "nombre": sqlx::Row::get::<String, _>(r, "nombre"),
        }))
        .collect();
    let modelos: Vec<serde_json::Value> = mod_rows
        .iter()
        .map(|r| serde_json::json!({
            "id": sqlx::Row::get::<i64, _>(r, "id"),
            "nombre": sqlx::Row::get::<String, _>(r, "nombre"),
        }))
        .collect();

    let tmpl = st.tpl.get_template("produccion/stock_unidades.html").map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            unidades => unidades,
            depositos => depositos,
            modelos => modelos,
            filtro_estado => est,
            filtro_deposito => dep_str,
            filtro_q => term,
            filtro_tipo => tipo_eff,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

#[derive(Deserialize)]
struct StockLoteForm {
    modelo_id: i64,
    cantidad: u32,
    estado_inicial: Option<String>,
    deposito_id: Option<String>,
    notas: Option<String>,
}

async fn ui_stock_lote_post(
    State(st): State<AppState>,
    axum::Form(f): axum::Form<StockLoteForm>,
) -> Result<Html<String>, ApiError> {
    let dep_id = f.deposito_id.as_deref().and_then(|s| s.trim().parse::<i64>().ok());
    let est = f.estado_inicial.unwrap_or_else(|| "PENDIENTE".to_string());
    let ids = koux_db::stock_crear_lote_unidades(
        &st.pool,
        f.modelo_id,
        f.cantidad,
        &est,
        dep_id,
        f.notas.as_deref().unwrap_or(""),
    )
    .await?;
    Ok(Html(format!(
        "<span class=\"text-emerald-600 font-semibold\">Lote creado: {} unidades ({est}) — IDs: {:?}</span>",
        ids.len(),
        ids
    )))
}

#[derive(Deserialize)]
struct MetaHubQuery {
    #[serde(rename = "hub.mode")]
    mode: Option<String>,
    #[serde(rename = "hub.verify_token")]
    verify_token: Option<String>,
    #[serde(rename = "hub.challenge")]
    challenge: Option<String>,
}

async fn webhook_meta_verify(
    State(st): State<AppState>,
    Query(q): Query<MetaHubQuery>,
) -> Response {
    let db_tok = koux_db::get_meta_config(&st.pool)
        .await
        .ok()
        .map(|c| c.webhook_verify_token)
        .unwrap_or_default();
    let expected = if !db_tok.trim().is_empty() {
        db_tok
    } else {
        std::env::var("META_VERIFY_TOKEN").unwrap_or_else(|_| "koux_meta_verify".into())
    };
    if q.mode.as_deref() == Some("subscribe") && q.verify_token.as_deref() == Some(expected.as_str()) {
        return (StatusCode::OK, q.challenge.unwrap_or_default()).into_response();
    }
    StatusCode::FORBIDDEN.into_response()
}

#[derive(Deserialize)]
struct WebhookDryRunQuery {
    dry_run: Option<bool>,
}

async fn webhook_meta_event(
    State(st): State<AppState>,
    Query(q): Query<WebhookDryRunQuery>,
    Json(payload): Json<serde_json::Value>,
) -> Result<impl IntoResponse, ApiError> {
    let mut msgs = Vec::new();
    let obj = payload.get("object").and_then(|v| v.as_str()).unwrap_or("");
    if let Some(entries) = payload.get("entry").and_then(|v| v.as_array()) {
        for entry in entries {
            // WhatsApp Cloud API format
            if let Some(changes) = entry.get("changes").and_then(|v| v.as_array()) {
                for ch in changes {
                    let val = &ch["value"];
                    let contact_name = val["contacts"]
                        .as_array()
                        .and_then(|a| a.first())
                        .and_then(|c| c["profile"]["name"].as_str())
                        .unwrap_or("")
                        .to_string();
                    if let Some(wa_msgs) = val["messages"].as_array() {
                        for m in wa_msgs {
                            let from = m["from"].as_str().unwrap_or("").to_string();
                            let id = m["id"].as_str().unwrap_or("").to_string();
                            let tipo = m["type"].as_str().unwrap_or("texto").to_ascii_lowercase();
                            let texto = m["text"]["body"]
                                .as_str()
                                .or_else(|| m["image"]["caption"].as_str())
                                .or_else(|| m["video"]["caption"].as_str())
                                .or_else(|| m["document"]["caption"].as_str())
                                .unwrap_or(match tipo.as_str() {
                                    "image" => "[Imagen]",
                                    "audio" | "voice" => "[Audio / Nota de voz]",
                                    "video" => "[Video]",
                                    "sticker" => "[Sticker]",
                                    "document" => "[Documento]",
                                    _ => "[media]",
                                })
                                .to_string();
                            msgs.push(koux_db::ChatWebhookMessageInput {
                                canal: "whatsapp".to_string(),
                                identificador_externo: from,
                                nombre_contacto: contact_name.clone(),
                                id_mensaje_externo: id,
                                tipo,
                                texto,
                                raw_payload: m.to_string(),
                            });
                        }
                    }
                }
            }
            // Instagram / Messenger format
            if let Some(m_arr) = entry.get("messaging").and_then(|v| v.as_array()) {
                let canal = if obj == "instagram" { "instagram" } else { "messenger" };
                for ev in m_arr {
                    if let Some(msg) = ev.get("message") {
                        let sender = ev["sender"]["id"].as_str().unwrap_or("").to_string();
                        let mid = msg["mid"].as_str().unwrap_or("").to_string();
                        let texto = msg["text"].as_str().unwrap_or("[media]").to_string();
                        msgs.push(koux_db::ChatWebhookMessageInput {
                            canal: canal.to_string(),
                            identificador_externo: sender,
                            nombre_contacto: String::new(),
                            id_mensaje_externo: mid,
                            tipo: "texto".to_string(),
                            texto,
                            raw_payload: ev.to_string(),
                        });
                    }
                }
            }
        }
    }
    let rep = koux_db::chat_ingestar_mensajes_entrantes(
        &st.pool,
        &msgs,
        q.dry_run.unwrap_or(false),
    )
    .await?;
    if !q.dry_run.unwrap_or(false) && rep.guardados > 0 {
        chat2_routes::emit_chat_event(&st, "new_message", None, None);
    }
    Ok((
        StatusCode::OK,
        Json(serde_json::json!({
            "status": "received",
            "ingest": rep,
        })),
    ))
}

async fn ml_reclamos_preguntas(State(st): State<AppState>) -> Result<impl IntoResponse, ApiError> {
    Ok(Json(koux_db::ml_reclamos_y_preguntas(&st.pool, 20, true).await?))
}

async fn ml_publicaciones_precios(
    State(st): State<AppState>,
) -> Result<impl IntoResponse, ApiError> {
    Ok(Json(koux_db::ml_publicaciones_y_precios(&st.pool, 30).await?))
}

#[derive(Deserialize)]
struct MlSimularPushQuery {
    modelo: Option<String>,
    categoria: Option<String>,
}

async fn ml_simular_push(
    State(st): State<AppState>,
    Query(q): Query<MlSimularPushQuery>,
) -> Result<impl IntoResponse, ApiError> {
    Ok(Json(
        koux_db::ml_simular_push_precios(&st.pool, q.modelo.as_deref(), q.categoria.as_deref())
            .await?,
    ))
}

async fn auditoria_precios(State(st): State<AppState>) -> Result<impl IntoResponse, ApiError> {
    Ok(Json(koux_db::auditoria_historial_cambios_precios(&st.pool, 20).await?))
}

async fn ui_dashboard(
    State(st): State<AppState>,
    axum::Extension(sess): axum::Extension<AuthSession>,
) -> Result<Html<String>, ApiError> {
    let periodo = chrono::Local::now().format("%Y-%m").to_string();
    let (res, stock_val, notif) = tokio::try_join!(
        koux_db::copilot_resumen_general(&st.pool, &periodo),
        koux_db::stock_valorizado(&st.pool),
        koux_db::notificaciones_listar_alertas(&st.pool, 1),
    )?;
    let tmpl = st.tpl.get_template("dashboard.html").map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => sess.username,
            periodo => res.periodo,
            facturado_ars => res.ventas.total_monto_ars.to_string(),
            total_pedidos => res.ventas.total_pedidos,
            utilidad_ars => res.estado_resultados.utilidad_operativa_ars.to_string(),
            stock_costo_ars => stock_val.valor_total_costo_ars.to_string(),
            stock_unidades => stock_val.total_unidades_no_vendidas,
            alertas_no_leidas => notif.no_leidas,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}


async fn api_docs() -> impl IntoResponse {
    Json(serde_json::json!({
        "service": "koux-api",
        "version": "0.1.0",
        "ui_routes": [
            "/dashboard", "/stock", "/stock/reconciliar-preview",
            "/talleres", "/auditoria", "/ventas", "/competencia",
            "/competencia/explorar", "/notificaciones",
            "/notificaciones/configuracion", "/pedidos", "/proveedores",
            "/ml", "/fiscal", "/costos", "/login"
        ],
        "mcp_tools_count": 79
    }))
}

#[derive(Deserialize)]
struct ExplorarCompetenciaQuery {
    segmento: Option<String>,
    competidor: Option<String>,
    q: Option<String>,
    alto_volumen: Option<String>,
    cuotas: Option<String>,
}

async fn ui_competencia_explorar(
    State(st): State<AppState>,
    axum::Extension(sess): axum::Extension<AuthSession>,
    Query(eq): Query<ExplorarCompetenciaQuery>,
) -> Result<Html<String>, ApiError> {
    use sqlx::Row;
    let segmento = eq.segmento.as_deref().map(str::trim).unwrap_or("");
    let competidor = eq.competidor.as_deref().map(str::trim).unwrap_or("");
    let q_txt = eq.q.as_deref().map(str::trim).unwrap_or("");
    let alto_vol = eq.alto_volumen.is_some();
    let cuotas = eq.cuotas.is_some();

    let comp_like = format!("%{competidor}%");
    let q_like = format!("%{q_txt}%");
    let min_ventas: i64 = if alto_vol { 100 } else { 0 };
    let req_cuotas: i8 = if cuotas { 1 } else { 0 };

    let rows = sqlx::query(
        "SELECT c.nombre AS competidor, p.segmento, p.precio_actual, p.ventas_min_est, p.titulo \
         FROM competencia_publicacioncompetidor p \
         INNER JOIN competencia_competidor c ON c.id = p.competidor_id \
         WHERE p.activo = 1 \
           AND (? = '' OR UPPER(p.segmento) = UPPER(?)) \
           AND (? = '' OR LOWER(c.nombre) LIKE LOWER(?)) \
           AND (? = '' OR LOWER(p.titulo) LIKE LOWER(?)) \
           AND p.ventas_min_est >= ? \
           AND (? = 0 OR p.tiene_cuotas_sin_interes = 1) \
         ORDER BY p.ventas_min_est DESC, p.precio_actual ASC LIMIT 60",
    )
    .bind(segmento)
    .bind(segmento)
    .bind(competidor)
    .bind(&comp_like)
    .bind(q_txt)
    .bind(&q_like)
    .bind(min_ventas)
    .bind(req_cuotas)
    .fetch_all(&st.pool)
    .await?;

    let pubs_ctx: Vec<serde_json::Value> = rows
        .iter()
        .map(|r| {
            serde_json::json!({
                "competidor": r.get::<String, _>("competidor"),
                "segmento": r.get::<String, _>("segmento"),
                "precio_actual": r.get::<Decimal, _>("precio_actual").to_string(),
                "ventas_min_est": r.get::<u32, _>("ventas_min_est"),
                "titulo": r.get::<String, _>("titulo"),
            })
        })
        .collect();
    let total = pubs_ctx.len();
    let tmpl = st
        .tpl
        .get_template("competencia/explorar.html")
        .map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => sess.username,
            segmento => segmento,
            competidor => competidor,
            q => q_txt,
            alto_volumen => alto_vol,
            cuotas => cuotas,
            total => total,
            pubs => pubs_ctx,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}


async fn ui_competencia_cambios(
    State(st): State<AppState>,
    axum::Extension(sess): axum::Extension<AuthSession>,
) -> Result<Html<String>, ApiError> {
    let rep = koux_db::competencia_cambios_precios_historial(&st.pool, None, 30).await?;
    let cambios: Vec<serde_json::Value> = rep
        .cambios
        .iter()
        .map(|c| {
            serde_json::json!({
                "fecha": c.ultima_actualizacion,
                "competidor": c.competidor,
                "titulo": c.titulo,
                "precio_anterior": c.precio_anterior_ars.to_string(),
                "precio_nuevo": c.precio_actual_ars.to_string(),
            })
        })
        .collect();
    let lotes: Vec<serde_json::Value> = rep
        .ultimos_lotes
        .iter()
        .map(|l| {
            serde_json::json!({
                "id": l.id,
                "fuente": l.fuente,
                "creados": l.creados,
                "actualizados": l.actualizados,
                "cambios": l.cambios_precio,
            })
        })
        .collect();
    let tmpl = st
        .tpl
        .get_template("competencia/cambios.html")
        .map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => sess.username,
            total_cambios => rep.total_cambios,
            cambios => cambios,
            lotes => lotes,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}


async fn api_competencia_exportar_csv(
    State(st): State<AppState>,
) -> Result<impl IntoResponse, ApiError> {
    let pubs = koux_db::competencia_explorar_publicaciones(&st.pool, None, 150).await?;
    let mut csv = String::from("id,competidor,segmento,precio_actual,ventas_min_est,titulo\n");
    for p in &pubs {
        let tit = p.titulo.replace('"', "\"\"");
        let comp = p.competidor.replace('"', "\"\"");
        csv.push_str(&format!(
            "{},\"{}\",{},{},{},\"{}\"\n",
            p.id, comp, p.segmento, p.precio_actual, p.ventas_min_est, tit
        ));
    }
    Ok((
        [(axum::http::header::CONTENT_TYPE, "text/csv; charset=utf-8")],
        csv,
    ))
}

#[derive(Deserialize)]
struct ConfigAlertaForm {
    stock_minimo_por_modelo: u32,
    dias_retraso_produccion: u32,
}

async fn ui_notificaciones_configuracion_post(
    State(st): State<AppState>,
    axum::Form(f): axum::Form<ConfigAlertaForm>,
) -> Result<Html<String>, ApiError> {
    let exists: Option<i64> =
        sqlx::query_scalar("SELECT id FROM notificaciones_configuracionalerta ORDER BY id ASC LIMIT 1")
            .fetch_optional(&st.pool)
            .await?;
    if let Some(id) = exists {
        sqlx::query(
            "UPDATE notificaciones_configuracionalerta \
             SET stock_minimo_por_modelo = ?, dias_retraso_produccion = ? WHERE id = ?",
        )
        .bind(f.stock_minimo_por_modelo)
        .bind(f.dias_retraso_produccion)
        .bind(id)
        .execute(&st.pool)
        .await?;
    } else {
        sqlx::query(
            "INSERT INTO notificaciones_configuracionalerta (stock_minimo_por_modelo, dias_retraso_produccion) VALUES (?, ?)",
        )
        .bind(f.stock_minimo_por_modelo)
        .bind(f.dias_retraso_produccion)
        .execute(&st.pool)
        .await?;
    }
    Ok(Html(format!(
        "<span class=\"text-emerald-600 font-semibold\">Umbrales guardados: stock mínimo={}, días retraso={}.</span>",
        f.stock_minimo_por_modelo, f.dias_retraso_produccion
    )))
}

async fn ui_notificaciones_configuracion(
    State(st): State<AppState>,
) -> Result<Html<String>, ApiError> {
    use sqlx::Row;
    let row = sqlx::query(
        "SELECT stock_minimo_por_modelo, dias_retraso_produccion \
         FROM notificaciones_configuracionalerta LIMIT 1",
    )
    .fetch_optional(&st.pool)
    .await?;
    let (stock_min, dias_ret) = match row {
        Some(r) => (
            r.get::<u32, _>("stock_minimo_por_modelo"),
            r.get::<u32, _>("dias_retraso_produccion"),
        ),
        None => (2, 10),
    };
    let tmpl = st
        .tpl
        .get_template("notificaciones/configuracion.html")
        .map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            stock_min => stock_min,
            dias_ret => dias_ret,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}


async fn ui_auditoria_precios(State(st): State<AppState>) -> Result<Html<String>, ApiError> {
    let rep = koux_db::auditoria_historial_cambios_precios(&st.pool, 25).await?;
    let ultimos_insumos: Vec<serde_json::Value> = rep
        .ultimos_insumos
        .iter()
        .map(|h| {
            serde_json::json!({
                "id": h.id,
                "insumo": h.insumo,
                "costo_unitario": h.costo_unitario.to_string(),
                "moneda": h.moneda,
            })
        })
        .collect();
    let tmpl = st
        .tpl
        .get_template("auditoria/precios.html")
        .map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            total_historial_insumos => rep.total_historial_insumos,
            total_historical_modelos => rep.total_historical_modelos,
            ultimos_insumos => ultimos_insumos,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}


async fn ui_produccion_pipeline(
    State(st): State<AppState>,
    axum::Extension(sess): axum::Extension<AuthSession>,
    Query(params): Query<std::collections::HashMap<String, String>>,
) -> Result<Html<String>, ApiError> {
    use chrono::Utc;
    use sqlx::Row;

    let modelo_actual = params.get("modelo").map(|s| s.trim().to_string()).unwrap_or_default();
    let q = params.get("q").map(|s| s.trim().to_string()).unwrap_or_default();
    let modelo_id_num: Option<i64> = modelo_actual.parse::<i64>().ok();

    let (tc_rows, tcf_rows, mod_rows, u_rows) = tokio::try_join!(
        sqlx::query("SELECT id, nombre FROM produccion_taller WHERE is_deleted = 0 AND tipo IN ('CORTE', 'AMBOS') ORDER BY nombre ASC").fetch_all(&st.pool),
        sqlx::query("SELECT id, nombre FROM produccion_taller WHERE is_deleted = 0 AND tipo IN ('CONFECCION', 'AMBOS') ORDER BY nombre ASC").fetch_all(&st.pool),
        sqlx::query("SELECT id, nombre, talle, color FROM produccion_modelo WHERE is_deleted = 0 ORDER BY nombre ASC").fetch_all(&st.pool),
        sqlx::query(
            "SELECT u.id, u.estado_produccion, COALESCE(u.es_personalizada, 0) AS es_pers, \
                    COALESCE(u.es_arreglo, 0) AS es_arr, u.pedido_id, \
                    COALESCE(u.notas_medidas, '') AS notas_medidas, \
                    COALESCE(u.fecha_stock, u.fecha_confeccion, u.fecha_corte, u.fecha_creacion) AS fecha_estado, \
                    u.modelo_id, m.nombre AS m_nombre, m.talle AS m_talle, m.color AS m_color, \
                    tc.nombre AS tc_nombre, tcf.nombre AS tcf_nombre \
             FROM produccion_unidadfisica u \
             LEFT JOIN produccion_modelo m ON m.id = u.modelo_id \
             LEFT JOIN produccion_taller tc ON tc.id = u.taller_corte_id \
             LEFT JOIN produccion_taller tcf ON tcf.id = u.taller_confeccion_id \
             WHERE u.is_deleted = 0 AND u.estado_produccion != 'VENDIDO' \
             ORDER BY u.id DESC",
        ).fetch_all(&st.pool),
    )?;

    let talleres_corte: Vec<serde_json::Value> = tc_rows
        .into_iter()
        .map(|r| serde_json::json!({"pk": r.get::<i64, _>("id"), "nombre": r.try_get::<String, _>("nombre").unwrap_or_default()}))
        .collect();
    let talleres_confeccion: Vec<serde_json::Value> = tcf_rows
        .into_iter()
        .map(|r| serde_json::json!({"pk": r.get::<i64, _>("id"), "nombre": r.try_get::<String, _>("nombre").unwrap_or_default()}))
        .collect();
    let modelos: Vec<serde_json::Value> = mod_rows
        .into_iter()
        .map(|r| serde_json::json!({
            "pk": r.get::<i64, _>("id"),
            "nombre": r.try_get::<String, _>("nombre").unwrap_or_default(),
            "talle": r.try_get::<String, _>("talle").unwrap_or_default(),
            "color": r.try_get::<String, _>("color").unwrap_or_default(),
        }))
        .collect();

    let next_estado = |est: &str| -> Option<&'static str> {
        match est {
            "PENDIENTE" => Some("CORTE"),
            "CORTE" => Some("CORTE_LISTO"),
            "CORTE_LISTO" => Some("CONFECCION"),
            "CONFECCION" => Some("STOCK"),
            "STOCK" => Some("VENDIDO"),
            "PERSONALIZADA" => Some("CORTE"),
            _ => None,
        }
    };

    let q_low = q.to_lowercase();
    let now_utc = Utc::now().naive_utc();
    let mut cols_items: std::collections::HashMap<String, Vec<serde_json::Value>> = std::collections::HashMap::new();
    let mut personalizadas: Vec<serde_json::Value> = Vec::new();

    for r in u_rows {
        let mid: Option<i64> = r.try_get("modelo_id").ok().flatten();
        if let Some(m_filter) = modelo_id_num {
            if mid != Some(m_filter) { continue; }
        }
        let m_nom: String = r.try_get("m_nombre").unwrap_or_default();
        let m_col: String = r.try_get("m_color").unwrap_or_default();
        let m_tal: String = r.try_get("m_talle").unwrap_or_default();
        if !q_low.is_empty() && !m_nom.to_lowercase().contains(&q_low) && !m_col.to_lowercase().contains(&q_low) {
            continue;
        }
        let est: String = r.try_get("estado_produccion").unwrap_or_default();
        let es_pers = r.try_get::<i8, _>("es_pers").unwrap_or(0) != 0;
        let es_arr = r.try_get::<i8, _>("es_arr").unwrap_or(0) != 0;
        let ped_id: Option<i64> = r.try_get("pedido_id").ok().flatten();
        let fa: Option<chrono::NaiveDateTime> = r.try_get("fecha_estado").ok().flatten();
        let dias = fa.map(|d| (now_utc - d).num_days().max(0)).unwrap_or(0);
        let tc_nom: Option<String> = r.try_get("tc_nombre").ok().flatten();
        let tcf_nom: Option<String> = r.try_get("tcf_nombre").ok().flatten();
        let u_val = serde_json::json!({
            "pk": r.get::<i64, _>("id"),
            "estado_produccion": est,
            "es_personalizada": es_pers,
            "es_arreglo": es_arr,
            "pedido_id": ped_id,
            "siguiente_estado": next_estado(&est),
            "dias_en_estado": dias,
            "notas_medidas": r.try_get::<String, _>("notas_medidas").unwrap_or_default(),
            "modelo": mid.map(|_| serde_json::json!({ "nombre": m_nom, "talle": m_tal, "color": m_col })),
            "taller_corte": tc_nom.map(|n| serde_json::json!({"nombre": n})),
            "taller_confeccion": tcf_nom.map(|n| serde_json::json!({"nombre": n})),
        });
        if (es_pers || mid.is_none() || est == "PERSONALIZADA") && !es_arr {
            personalizadas.push(u_val);
        } else {
            cols_items.entry(est).or_default().push(u_val);
        }
    }

    let col_defs = [
        ("PENDIENTE", "Pendiente", "fa-hourglass-start", "slate"),
        ("CORTE", "En Corte", "fa-scissors", "amber"),
        ("CORTE_LISTO", "Corte Listo", "fa-check", "yellow"),
        ("CONFECCION", "Confección", "fa-shirt", "blue"),
        ("STOCK", "Stock", "fa-box", "green"),
        ("VENDIDO", "Vendido", "fa-check-circle", "purple"),
    ];
    let columnas: Vec<serde_json::Value> = col_defs
        .into_iter()
        .map(|(est, lbl, icon, color)| {
            let items = cols_items.remove(est).unwrap_or_default();
            serde_json::json!({
                "estado": est,
                "label": lbl,
                "icon": icon,
                "color": color,
                "items": items,
            })
        })
        .collect();

    let estados_list = vec![
        ("PENDIENTE", "Pendiente"),
        ("CORTE", "En Taller de Corte"),
        ("CORTE_LISTO", "Corte Listo en Stock"),
        ("CONFECCION", "En Taller de Confección"),
        ("STOCK", "En Stock Local"),
        ("VENDIDO", "Vendido"),
        ("PERSONALIZADA", "Personalizada"),
    ];

    let tmpl = st.tpl.get_template("produccion/pipeline.html").map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => sess.username,
            columnas => columnas,
            personalizadas => personalizadas,
            talleres_corte => talleres_corte,
            talleres_confeccion => talleres_confeccion,
            modelos => modelos,
            modelo_actual => modelo_actual,
            q => q,
            estados_list => estados_list,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}


async fn ui_produccion_insumos_criticos(
    State(st): State<AppState>,
) -> Result<Html<String>, ApiError> {
    let rep = koux_db::prod_insumos_criticos(&st.pool).await?;
    let insumos: Vec<serde_json::Value> = rep
        .insumos_para_reponer
        .iter()
        .map(|i| {
            serde_json::json!({
                "insumo": i.insumo,
                "stock_actual": i.stock_actual.to_string(),
                "stock_minimo": i.stock_minimo.to_string(),
                "proveedor": i.proveedor,
            })
        })
        .collect();
    let tmpl = st
        .tpl
        .get_template("produccion/insumos_criticos.html")
        .map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            total_insumos_criticos => rep.total_insumos_criticos,
            insumos => insumos,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}


async fn ui_logistica(State(st): State<AppState>) -> Result<Html<String>, ApiError> {
    let rep = koux_db::logistica_panel_envios(&st.pool).await?;
    let movimientos = koux_db::ventas_listar_movimientos_envio(&st.pool, 50).await?;
    let tmpl = st
        .tpl
        .get_template("ventas/logistica.html")
        .map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            total_movimientos => rep.total_movimientos,
            gasto_total => rep.gasto_total_envios_ars.to_string(),
            con_tracking => rep.con_tracking,
            movimientos => movimientos,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

#[derive(Deserialize)]
struct MovimientoEnvioForm {
    pedido_id: i64,
    estado: String,
    tramo: String,
    costo: Option<String>,
    numero_seguimiento: Option<String>,
    notas: Option<String>,
}

async fn ui_logistica_movimiento_post(
    State(st): State<AppState>,
    axum::Extension(sess): axum::Extension<AuthSession>,
    axum::Form(f): axum::Form<MovimientoEnvioForm>,
) -> Result<Html<String>, ApiError> {
    let costo = parse_dec_opt(f.costo.as_deref());
    let mid = koux_db::ventas_crear_movimiento_envio(
        &st.pool,
        f.pedido_id,
        &f.estado,
        &f.tramo,
        costo,
        f.numero_seguimiento.as_deref().unwrap_or(""),
        f.notas.as_deref().unwrap_or(""),
        Some(sess.user_id),
    )
    .await?;
    Ok(Html(format!(
        "<span class=\"text-emerald-600 font-semibold\">Movimiento #{mid} registrado para Pedido #{}.</span>",
        f.pedido_id
    )))
}


#[derive(Deserialize)]
struct ChatFilterQuery {
    canal: Option<String>,
    estado: Option<String>,
    q: Option<String>,
}

async fn ui_chat(
    State(st): State<AppState>,
    axum::Extension(sess): axum::Extension<AuthSession>,
) -> Result<Html<String>, ApiError> {
    let tmpl = st
        .tpl
        .get_template("chat_center/bandeja.html")
        .map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => sess.username,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

async fn api_chat_conversaciones(
    State(st): State<AppState>,
    Query(params): Query<std::collections::HashMap<String, String>>,
) -> Result<Json<serde_json::Value>, ApiError> {
    use chrono::{DateTime, FixedOffset, Utc};
    use sqlx::Row;

    let tz = FixedOffset::west_opt(3 * 3600).unwrap();
    let today_local = Utc::now().with_timezone(&tz).date_naive();
    let filtro = params.get("filtro").map(|s| s.trim()).unwrap_or("default");
    let canal_raw = params.get("canal").map(|s| s.trim()).unwrap_or("");
    let canal = canal_raw.to_ascii_lowercase();
    let q = params.get("q").map(|s| s.trim()).unwrap_or("");
    let q_like = format!("%{q}%");
    let limit: i64 = params
        .get("limit")
        .and_then(|s| s.parse::<i64>().ok())
        .unwrap_or(50)
        .clamp(1, 100);
    let before_id: i64 = params
        .get("before_id")
        .and_then(|s| s.parse::<i64>().ok())
        .unwrap_or(0);
    let offset: i64 = params
        .get("offset")
        .and_then(|s| s.parse::<i64>().ok())
        .unwrap_or(0)
        .clamp(0, 50_000);
    let updated_after = params.get("updated_after").map(|s| s.trim()).unwrap_or("");
    let prioritize_ml = koux_db::get_chat_prioritize_ml(&st.pool).await.unwrap_or(true);
    let cache_key = format!("chat:convs:{prioritize_ml}:{filtro}:{canal}:{q}:{limit}:{before_id}:{offset}:{updated_after}");
    let cached = st
        .cache
        .get_or_load_json(&cache_key, &[cache::CacheTag::ChatUnread, cache::CacheTag::Configuracion], || async {
    let order_clause = if prioritize_ml {
        "ORDER BY (CASE WHEN LOWER(c.canal) IN ('ml_pregunta','ml_orden','ml_reclamo') THEN 0 ELSE 1 END) ASC, c.no_leido DESC, c.fecha_ultimo_mensaje DESC, c.id DESC LIMIT ? OFFSET ?"
    } else {
        "ORDER BY c.no_leido DESC, c.fecha_ultimo_mensaje DESC, c.id DESC LIMIT ? OFFSET ?"
    };
    let sql_convs = format!(
        "SELECT c.id, c.canal, c.identificador_externo, COALESCE(c.nombre_contacto, '') AS nombre_contacto, \
                COALESCE(c.contacto_identificador, '') AS contacto_identificador, \
                COALESCE(c.estado, 'abierto') AS estado, c.marcado_en_curso, c.no_leido, c.cantidad_no_leidos, \
                COALESCE(c.ultimo_mensaje_texto, '') AS ultimo_mensaje_texto, c.fecha_ultimo_mensaje, \
                c.cliente_id, COALESCE(cl.nombre, '') AS cliente_nombre, c.pedido_id, c.ml_question_id, \
                c.auto_reply_enabled, COALESCE(c.ml_item_id, '') AS ml_item_id, \
                COALESCE(c.ml_order_id, '') AS ml_order_id, COALESCE(c.ml_claim_id, '') AS ml_claim_id, \
                COALESCE(CAST(c.metadata AS CHAR), '{{}}') AS metadata_json \
         FROM chat_center_conversacionchat c \
         LEFT JOIN ventas_cliente cl ON cl.id = c.cliente_id \
         WHERE (? = 'todos' \
                OR (? = 'default' AND (c.no_leido = 1 OR c.marcado_en_curso = 1)) \
                OR (? = 'no_leidos' AND c.no_leido = 1) \
                OR (? = 'en_curso' AND c.marcado_en_curso = 1) \
                OR (? = 'cerrados' AND (c.estado = 'cerrado' OR c.estado = 'cerrada'))) \
           AND (? = '' OR LOWER(c.canal) = LOWER(?) OR (LOWER(?) IN ('facebook', 'messenger') AND LOWER(c.canal) IN ('facebook', 'messenger'))) \
           AND (? = 0 OR c.id < ?) \
           AND (? = '' OR c.actualizado_en > ?) \
           AND (? = '' OR c.nombre_contacto LIKE ? OR c.contacto_identificador LIKE ? \
                OR c.identificador_externo LIKE ? OR c.ultimo_mensaje_texto LIKE ? OR COALESCE(cl.nombre, '') LIKE ?) \
         {order_clause}"
    );
    let mut rows = sqlx::query(&sql_convs)
    .bind(filtro).bind(filtro).bind(filtro).bind(filtro).bind(filtro)
    .bind(&canal).bind(&canal).bind(&canal)
    .bind(before_id).bind(before_id)
    .bind(updated_after).bind(updated_after)
    .bind(q).bind(&q_like).bind(&q_like).bind(&q_like).bind(&q_like).bind(&q_like)
    .bind(limit + 1)
    .bind(offset)
    .fetch_all(&st.pool)
    .await?;
    let has_more = rows.len() > (limit as usize);
    if has_more {
        rows.truncate(limit as usize);
    }

    // Bulk enrichment (replaces ~12 correlated subqueries per conversation row on cache miss)
    use std::collections::{HashMap, HashSet};
    let mut item_ids: Vec<String> = Vec::new();
    let mut order_ids: Vec<String> = Vec::new();
    let mut question_ids: Vec<i64> = Vec::new();
    let mut direct_ped_ids: HashSet<i64> = HashSet::new();
    let mut seen_items: HashSet<String> = HashSet::new();
    let mut seen_orders: HashSet<String> = HashSet::new();
    let mut seen_qs: HashSet<i64> = HashSet::new();

    for r in &rows {
        let iid: String = r.try_get("ml_item_id").unwrap_or_default();
        if !iid.is_empty() && seen_items.insert(iid.clone()) {
            item_ids.push(iid);
        }
        let oid: String = r.try_get("ml_order_id").unwrap_or_default();
        if !oid.is_empty() && seen_orders.insert(oid.clone()) {
            order_ids.push(oid);
        }
        if let Ok(Some(qid)) = r.try_get::<Option<i64>, _>("ml_question_id") {
            if seen_qs.insert(qid) {
                question_ids.push(qid);
            }
        }
        if let Ok(Some(pid)) = r.try_get::<Option<i64>, _>("pedido_id") {
            direct_ped_ids.insert(pid);
        }
    }

    let mut order_to_ped: HashMap<String, i64> = HashMap::new();
    let mut order_to_buyer: HashMap<String, String> = HashMap::new();
    let mut order_to_cliente: HashMap<String, String> = HashMap::new();
    let mut item_to_pending_title: HashMap<String, String> = HashMap::new();
    let mut order_to_pending_title: HashMap<String, String> = HashMap::new();
    let mut q_to_title: HashMap<i64, String> = HashMap::new();
    let mut item_to_modelo_title: HashMap<String, String> = HashMap::new();
    let mut item_to_modelo_img: HashMap<String, String> = HashMap::new();
    let mut ped_to_item_title: HashMap<i64, String> = HashMap::new();
    let mut ped_to_modelo_img: HashMap<i64, String> = HashMap::new();

    if !order_ids.is_empty() || !item_ids.is_empty() || !question_ids.is_empty() {
        let pool_ref = &st.pool;
        let fut_orders = async {
            if order_ids.is_empty() {
                return Ok::<_, sqlx::Error>(Vec::new());
            }
            let mut qb = sqlx::QueryBuilder::new(
                "SELECT vx.external_id, vx.pedido_id, COALESCE(p2.nombre_comprador, '') AS nombre_comprador, COALESCE(cl2.nombre, '') AS cl_nombre \
                 FROM ventas_pedidoexternovinculo vx \
                 LEFT JOIN ventas_pedido p2 ON p2.id = vx.pedido_id \
                 LEFT JOIN ventas_cliente cl2 ON cl2.id = p2.cliente_id \
                 WHERE vx.external_id IN (",
            );
            let mut sep = qb.separated(", ");
            for oid in &order_ids {
                sep.push_bind(oid);
            }
            sep.push_unseparated(")");
            qb.build().fetch_all(pool_ref).await
        };
        let fut_pend_item = async {
            if item_ids.is_empty() {
                return Ok::<_, sqlx::Error>(Vec::new());
            }
            let mut qb = sqlx::QueryBuilder::new(
                "SELECT ml_item_id, ml_item_title FROM ventas_mlpendingitem WHERE ml_item_title != '' AND ml_item_id IN (",
            );
            let mut sep = qb.separated(", ");
            for iid in &item_ids {
                sep.push_bind(iid);
            }
            sep.push_unseparated(") ORDER BY id DESC");
            qb.build().fetch_all(pool_ref).await
        };
        let fut_pend_order = async {
            if order_ids.is_empty() {
                return Ok::<_, sqlx::Error>(Vec::new());
            }
            let mut qb = sqlx::QueryBuilder::new(
                "SELECT ml_order_id, ml_item_title FROM ventas_mlpendingitem WHERE ml_item_title != '' AND ml_order_id IN (",
            );
            let mut sep = qb.separated(", ");
            for oid in &order_ids {
                sep.push_bind(oid);
            }
            sep.push_unseparated(") ORDER BY id DESC");
            qb.build().fetch_all(pool_ref).await
        };
        let fut_qs = async {
            if question_ids.is_empty() {
                return Ok::<_, sqlx::Error>(Vec::new());
            }
            let mut qb = sqlx::QueryBuilder::new(
                "SELECT id, COALESCE(ml_item_title, '') AS ml_item_title FROM ventas_mlquestion WHERE id IN (",
            );
            let mut sep = qb.separated(", ");
            for qid in &question_ids {
                sep.push_bind(*qid);
            }
            sep.push_unseparated(")");
            qb.build().fetch_all(pool_ref).await
        };
        let fut_vml = async {
            if item_ids.is_empty() {
                return Ok::<_, sqlx::Error>(Vec::new());
            }
            let mut qb = sqlx::QueryBuilder::new(
                "SELECT vml.ml_item_id, COALESCE(m.nombre, '') AS nombre, COALESCE(m.imagen, '') AS imagen \
                 FROM ventas_modelomercadolibre vml \
                 JOIN produccion_modelo m ON m.id = vml.modelo_id \
                 WHERE m.is_deleted = 0 AND vml.ml_item_id IN (",
            );
            let mut sep = qb.separated(", ");
            for iid in &item_ids {
                sep.push_bind(iid);
            }
            sep.push_unseparated(")");
            qb.build().fetch_all(pool_ref).await
        };

        let (r_orders, r_pi, r_po, r_qs, r_vml) =
            tokio::try_join!(fut_orders, fut_pend_item, fut_pend_order, fut_qs, fut_vml)?;

        for r in r_orders {
            let ext: String = r.try_get("external_id").unwrap_or_default();
            if let Ok(Some(pid)) = r.try_get::<Option<i64>, _>("pedido_id") {
                order_to_ped.entry(ext.clone()).or_insert(pid);
                direct_ped_ids.insert(pid);
            }
            let nc: String = r.try_get("nombre_comprador").unwrap_or_default();
            if !nc.is_empty() {
                order_to_buyer.entry(ext.clone()).or_insert(nc);
            }
            let cln: String = r.try_get("cl_nombre").unwrap_or_default();
            if !cln.is_empty() {
                order_to_cliente.entry(ext).or_insert(cln);
            }
        }
        for r in r_pi {
            let iid: String = r.try_get("ml_item_id").unwrap_or_default();
            let t: String = r.try_get("ml_item_title").unwrap_or_default();
            if !iid.is_empty() && !t.is_empty() {
                item_to_pending_title.entry(iid).or_insert(t);
            }
        }
        for r in r_po {
            let oid: String = r.try_get("ml_order_id").unwrap_or_default();
            let t: String = r.try_get("ml_item_title").unwrap_or_default();
            if !oid.is_empty() && !t.is_empty() {
                order_to_pending_title.entry(oid).or_insert(t);
            }
        }
        for r in r_qs {
            let qid: i64 = r.get("id");
            let t: String = r.try_get("ml_item_title").unwrap_or_default();
            if !t.is_empty() {
                q_to_title.entry(qid).or_insert(t);
            }
        }
        for r in r_vml {
            let iid: String = r.try_get("ml_item_id").unwrap_or_default();
            let nom: String = r.try_get("nombre").unwrap_or_default();
            let img: String = r.try_get("imagen").unwrap_or_default();
            if !iid.is_empty() {
                if !nom.is_empty() {
                    item_to_modelo_title.entry(iid.clone()).or_insert(nom);
                }
                if !img.is_empty() {
                    item_to_modelo_img.entry(iid).or_insert(img);
                }
            }
        }
    }

    if !direct_ped_ids.is_empty() {
        let mut qb = sqlx::QueryBuilder::new(
            "SELECT dp.pedido_id, COALESCE(NULLIF(m.nombre, ''), dp.descripcion, '') AS title, COALESCE(m.imagen, '') AS imagen \
             FROM ventas_detallepedido dp \
             LEFT JOIN produccion_unidadfisica uf ON uf.id = dp.unidad_fisica_id \
             LEFT JOIN produccion_modelo m ON m.id = uf.modelo_id \
             WHERE dp.is_deleted = 0 AND dp.pedido_id IN (",
        );
        let mut sep = qb.separated(", ");
        for pid in &direct_ped_ids {
            sep.push_bind(*pid);
        }
        sep.push_unseparated(")");
        for r in qb.build().fetch_all(&st.pool).await? {
            let pid: i64 = r.get("pedido_id");
            let title: String = r.try_get("title").unwrap_or_default();
            let img: String = r.try_get("imagen").unwrap_or_default();
            if !title.is_empty() {
                ped_to_item_title.entry(pid).or_insert(title);
            }
            if !img.is_empty() {
                ped_to_modelo_img.entry(pid).or_insert(img);
            }
        }
    }

    let next_before_id = rows.last().map(|r| r.get::<i64, _>("id"));
    let conversaciones: Vec<serde_json::Value> = rows
        .into_iter()
        .map(|r| {
            let can_raw: String = r.try_get("canal").unwrap_or_default();
            let can = can_raw.to_ascii_lowercase();
            let can_disp = match can.as_str() {
                "whatsapp" => "WhatsApp",
                "instagram" => "Instagram",
                "messenger" | "facebook" => "Messenger",
                "ml_pregunta" => "ML Pregunta",
                "ml_orden" => "ML Venta",
                "ml_reclamo" => "ML Reclamo",
                _ => can_raw.as_str(),
            };
            let nc: String = r.try_get("nombre_contacto").unwrap_or_default();
            let ie: String = r.try_get("identificador_externo").unwrap_or_default();
            let fum: Option<chrono::NaiveDateTime> = r.try_get("fecha_ultimo_mensaje").ok().flatten();
            let fum_str = fum.map(|d| {
                let loc = DateTime::<Utc>::from_naive_utc_and_offset(d, Utc).with_timezone(&tz);
                if loc.date_naive() == today_local { loc.format("%H:%M").to_string() } else { loc.format("%d/%m %H:%M").to_string() }
            }).unwrap_or_default();
            let meta_raw: String = r.try_get("metadata_json").unwrap_or_default();
            let avatar_url = serde_json::from_str::<serde_json::Value>(&meta_raw)
                .ok()
                .and_then(|v| v.get("avatar_url").and_then(|a| a.as_str()).map(|s| s.to_string()))
                .unwrap_or_default();

            let cl_nom: String = r.try_get("cliente_nombre").unwrap_or_default();
            let ml_item_id: String = r.try_get("ml_item_id").unwrap_or_default();
            let ml_order_id: String = r.try_get("ml_order_id").unwrap_or_default();
            let ml_qid: Option<i64> = r.try_get("ml_question_id").ok().flatten();
            let direct_pid: Option<i64> = r.try_get("pedido_id").ok().flatten();
            let linked_pid: Option<i64> = if !ml_order_id.is_empty() {
                order_to_ped.get(&ml_order_id).copied()
            } else {
                None
            };
            let resolved_pedido_id: Option<i64> = direct_pid.or(linked_pid);

            let ml_buyer_name: String = if !cl_nom.is_empty() {
                cl_nom
            } else if !ml_order_id.is_empty() {
                order_to_buyer
                    .get(&ml_order_id)
                    .or_else(|| order_to_cliente.get(&ml_order_id))
                    .cloned()
                    .unwrap_or_default()
            } else {
                String::new()
            };
            let ml_item_title: String = (!ml_item_id.is_empty())
                .then(|| item_to_pending_title.get(&ml_item_id))
                .flatten()
                .or_else(|| (!ml_order_id.is_empty()).then(|| order_to_pending_title.get(&ml_order_id)).flatten())
                .or_else(|| ml_qid.and_then(|qid| q_to_title.get(&qid)))
                .or_else(|| (!ml_item_id.is_empty()).then(|| item_to_modelo_title.get(&ml_item_id)).flatten())
                .or_else(|| linked_pid.and_then(|pid| ped_to_item_title.get(&pid)))
                .cloned()
                .unwrap_or_default();
            let ml_item_image_raw: String = (!ml_item_id.is_empty())
                .then(|| item_to_modelo_img.get(&ml_item_id))
                .flatten()
                .or_else(|| linked_pid.and_then(|pid| ped_to_modelo_img.get(&pid)))
                .or_else(|| direct_pid.and_then(|pid| ped_to_modelo_img.get(&pid)))
                .cloned()
                .unwrap_or_default();
            let ml_item_image = if ml_item_image_raw.is_empty() || ml_item_image_raw.starts_with('/') || ml_item_image_raw.starts_with("http") {
                ml_item_image_raw
            } else {
                format!("/media/{ml_item_image_raw}")
            };
            let contacto_ident: String = r.try_get::<String, _>("contacto_identificador").unwrap_or_default();
            let ml_buyer_nickname = if can.starts_with("ml_") && !contacto_ident.is_empty() && !contacto_ident.chars().all(|ch| ch.is_ascii_digit()) {
                contacto_ident.clone()
            } else {
                String::new()
            };
            serde_json::json!({
                "id": r.get::<i64, _>("id"),
                "canal": can,
                "canal_display": can_disp,
                "nombre_contacto": if nc.is_empty() { ie.clone() } else { nc },
                "contacto_identificador": contacto_ident,
                "identificador_externo": ie,
                "estado": r.try_get::<String, _>("estado").unwrap_or_else(|_| "abierto".to_string()),
                "marcado_en_curso": r.try_get::<bool, _>("marcado_en_curso").unwrap_or(false),
                "no_leido": r.try_get::<bool, _>("no_leido").unwrap_or(false),
                "cantidad_no_leidos": r.try_get::<u32, _>("cantidad_no_leidos").map(|v| v as i64).or_else(|_| r.try_get::<i32, _>("cantidad_no_leidos").map(|v| v as i64)).unwrap_or(0),
                "ultimo_mensaje_texto": r.try_get::<String, _>("ultimo_mensaje_texto").unwrap_or_default(),
                "fecha_ultimo_mensaje": fum_str,
                "cliente_id": r.try_get::<Option<i64>, _>("cliente_id").ok().flatten(),
                "cliente_nombre": r.try_get::<Option<String>, _>("cliente_nombre").ok().flatten(),
                "pedido_id": resolved_pedido_id,
                "auto_reply_enabled": r.try_get::<i8, _>("auto_reply_enabled").unwrap_or(0) != 0,
                "ml_item_id": r.try_get::<String, _>("ml_item_id").unwrap_or_default(),
                "ml_order_id": r.try_get::<String, _>("ml_order_id").unwrap_or_default(),
                "ml_claim_id": r.try_get::<String, _>("ml_claim_id").unwrap_or_default(),
                "ml_buyer_name": ml_buyer_name,
                "ml_buyer_nickname": ml_buyer_nickname,
                "ml_item_title": ml_item_title,
                "ml_item_image": ml_item_image,
                "avatar_url": if !ml_item_image.is_empty() { ml_item_image.clone() } else { avatar_url },
            })
        })
        .collect();

    let total_no_leidos: i64 = sqlx::query_scalar("SELECT COUNT(*) FROM chat_center_conversacionchat WHERE no_leido = 1").fetch_one(&st.pool).await.unwrap_or(0);
    let total_en_curso: i64 = sqlx::query_scalar("SELECT COUNT(*) FROM chat_center_conversacionchat WHERE marcado_en_curso = 1").fetch_one(&st.pool).await.unwrap_or(0);
    let total_default: i64 = sqlx::query_scalar("SELECT COUNT(*) FROM chat_center_conversacionchat WHERE no_leido = 1 OR marcado_en_curso = 1").fetch_one(&st.pool).await.unwrap_or(0);
    let total_todos: i64 = sqlx::query_scalar("SELECT COUNT(*) FROM chat_center_conversacionchat").fetch_one(&st.pool).await.unwrap_or(0);

    let next_offset = offset + (conversaciones.len() as i64);
    Ok::<_, anyhow::Error>(serde_json::json!({
        "ok": true,
        "chat_prioritize_ml": prioritize_ml,
        "conversaciones": conversaciones,
        "next_before_id": next_before_id,
        "has_more": has_more,
        "next_offset": next_offset,
        "counts": {
            "default": total_default,
            "no_leidos": total_no_leidos,
            "en_curso": total_en_curso,
            "todos": total_todos,
        }
    }))
    }).await?;
    Ok(Json(cached))
}

#[derive(Deserialize)]
struct ChatMensajesQuery {
    marcar_leido: Option<String>,
    since_id: Option<i64>,
    pedido_id: Option<i64>,
}

async fn api_chat_mensajes(
    State(st): State<AppState>,
    axum::extract::Path(conv_id): axum::extract::Path<i64>,
    Query(q): Query<ChatMensajesQuery>,
) -> Result<Json<serde_json::Value>, ApiError> {
    use chrono::{DateTime, FixedOffset, Utc};
    use sqlx::Row;

    if q.marcar_leido.as_deref() == Some("1") {
        let updated = sqlx::query(
            "UPDATE chat_center_conversacionchat SET no_leido = 0, cantidad_no_leidos = 0 WHERE id = ? AND no_leido = 1",
        )
        .bind(conv_id)
        .execute(&st.pool)
        .await;
        if let Ok(r) = updated {
            if r.rows_affected() > 0 {
                chat2_routes::emit_chat_event(&st, "unread_changed", Some(conv_id), None);
            }
        }
    }

    let since_id_val = q.since_id.unwrap_or(0);
    // Si es un reclamo de ML y es apertura inicial (since_id == 0), traer mensajes reales desde proxy ML
    if since_id_val == 0 {
        if let Ok(Some((canal_chk, claim_chk))) = sqlx::query_as::<_, (String, String)>(
            "SELECT canal, COALESCE(ml_claim_id, identificador_externo) FROM chat_center_conversacionchat WHERE id = ? LIMIT 1",
        )
        .bind(conv_id)
        .fetch_optional(&st.pool)
        .await
        {
            if canal_chk.eq_ignore_ascii_case("ml_reclamo") && !claim_chk.is_empty() {
                let _ = chat2_routes::sync_ml_claim_messages_live(&st, conv_id, &claim_chk).await;
            }
        }
    }
    let selected_pedido_id = q.pedido_id.unwrap_or(0);
    let cache_key = format!("chat:msgs:{conv_id}:{since_id_val}:{selected_pedido_id}");
    let cached = st
        .cache
        .get_or_load_json(&cache_key, &[cache::CacheTag::ChatUnread], || async {
    let tz = FixedOffset::west_opt(3 * 3600).unwrap();
    let today_local = Utc::now().with_timezone(&tz).date_naive();

    let conv = sqlx::query(
        "SELECT id, canal, identificador_externo, COALESCE(nombre_contacto, '') AS nombre_contacto, \
                COALESCE(contacto_identificador, '') AS contacto_identificador, COALESCE(estado, 'abierto') AS estado, \
                marcado_en_curso, no_leido, cantidad_no_leidos, COALESCE(notas_internas, '') AS notas_internas, cliente_id, pedido_id, \
                auto_reply_enabled, COALESCE(ml_order_id, '') AS ml_order_id \
         FROM chat_center_conversacionchat WHERE id = ?",
    )
    .bind(conv_id)
    .fetch_optional(&st.pool)
    .await?
    .ok_or_else(|| anyhow::anyhow!("Conversación no encontrada"))?;

    let since_id = q.since_id.unwrap_or(0);
    let msg_rows = if since_id == 0 {
        sqlx::query(
            "SELECT * FROM ( \
                SELECT id, direccion, tipo, COALESCE(texto, '') AS texto, COALESCE(media_url, '') AS media_url, \
                       COALESCE(media_caption, '') AS media_caption, COALESCE(raw_payload, '') AS raw_payload, \
                       COALESCE(remitente_nombre, '') AS remitente_nombre, \
                       COALESCE(estado_envio, 'enviado') AS estado_envio, COALESCE(error_detalle, '') AS error_detalle, \
                       COALESCE(origen_respuesta, 'human') AS origen_respuesta, fecha \
                FROM chat_center_mensajechat \
                WHERE conversacion_id = ? \
                ORDER BY fecha DESC, id DESC LIMIT 200 \
             ) t ORDER BY t.fecha ASC, t.id ASC",
        )
        .bind(conv_id)
        .fetch_all(&st.pool)
        .await?
    } else {
        sqlx::query(
            "SELECT id, direccion, tipo, COALESCE(texto, '') AS texto, COALESCE(media_url, '') AS media_url, \
                    COALESCE(media_caption, '') AS media_caption, COALESCE(raw_payload, '') AS raw_payload, \
                    COALESCE(remitente_nombre, '') AS remitente_nombre, \
                    COALESCE(estado_envio, 'enviado') AS estado_envio, COALESCE(error_detalle, '') AS error_detalle, \
                    COALESCE(origen_respuesta, 'human') AS origen_respuesta, fecha \
             FROM chat_center_mensajechat WHERE conversacion_id = ? AND id > ? ORDER BY fecha ASC, id ASC LIMIT 200",
        )
        .bind(conv_id)
        .bind(since_id)
        .fetch_all(&st.pool)
        .await?
    };

    let mensajes: Vec<serde_json::Value> = msg_rows
        .into_iter()
        .map(|r| {
            let msg_id: i64 = r.get("id");
            let tipo: String = r.try_get("tipo").unwrap_or_else(|_| "text".to_string());
            let media_url: String = r.try_get("media_url").unwrap_or_default();
            let raw_payload: String = r.try_get("raw_payload").unwrap_or_default();
            let (media_kind, media_id, direct_url, _) =
                chat2_routes::detect_chat_media(&tipo, &media_url, &raw_payload);
            let is_local_media = media_url.starts_with("/media/");
            let has_media = is_local_media || media_id.is_some() || direct_url.is_some();
            let proxy_media_url = if is_local_media {
                media_url.clone()
            } else if has_media {
                format!("/chat/api/media/{msg_id}/")
            } else {
                String::new()
            };
            let resolved_media_tipo = if is_local_media {
                let tl = tipo.to_ascii_lowercase();
                if tl == "texto" || tl == "text" || tl.is_empty() {
                    "image".to_string()
                } else {
                    tl
                }
            } else {
                media_kind.unwrap_or_default()
            };
            let f: Option<chrono::NaiveDateTime> = r.try_get("fecha").ok().flatten();
            let f_str = f.map(|d| {
                let loc = DateTime::<Utc>::from_naive_utc_and_offset(d, Utc).with_timezone(&tz);
                if loc.date_naive() == today_local { loc.format("%H:%M").to_string() } else { loc.format("%d/%m/%Y %H:%M").to_string() }
            }).unwrap_or_default();
            serde_json::json!({
                "id": msg_id,
                "direccion": r.try_get::<String, _>("direccion").unwrap_or_default().to_ascii_lowercase(),
                "tipo": tipo,
                "texto": r.try_get::<String, _>("texto").unwrap_or_default(),
                "media_url": media_url,
                "media_caption": r.try_get::<String, _>("media_caption").unwrap_or_default(),
                "media_tipo": resolved_media_tipo,
                "has_media": has_media,
                "proxy_media_url": proxy_media_url,
                "remitente_nombre": r.try_get::<String, _>("remitente_nombre").unwrap_or_default(),
                "estado_envio": r.try_get::<String, _>("estado_envio").unwrap_or_else(|_| "enviado".to_string()),
                "error_detalle": r.try_get::<String, _>("error_detalle").unwrap_or_default(),
                "origen_respuesta": r.try_get::<String, _>("origen_respuesta").unwrap_or_else(|_| "human".to_string()),
                "fecha": f_str,
            })
        })
        .collect();

    let canal_raw = conv.try_get::<String, _>("canal").unwrap_or_default();
    let canal_low = canal_raw.to_ascii_lowercase();
    let canal_display = match canal_low.as_str() {
        "whatsapp" => "WhatsApp",
        "instagram" => "Instagram",
        "messenger" | "facebook" => "Messenger",
        "ml_pregunta" => "ML Pregunta",
        "ml_orden" => "ML Venta",
        "ml_reclamo" => "ML Reclamo",
        "mercadolibre" => "Mercado Libre",
        _ => canal_raw.as_str(),
    };
    let cliente_id: Option<i64> = conv.try_get("cliente_id").ok().flatten();
    let cliente_info = if let Some(cid) = cliente_id {
        sqlx::query("SELECT id, nombre, COALESCE(telefono, '') AS telefono FROM ventas_cliente WHERE id = ?")
            .bind(cid)
            .fetch_optional(&st.pool)
            .await
            .ok()
            .flatten()
            .map(|r| serde_json::json!({
                "id": r.get::<i64, _>("id"),
                "nombre": r.get::<String, _>("nombre"),
                "telefono": r.get::<String, _>("telefono"),
            }))
    } else {
        None
    };
    let conv_pedido_id: Option<i64> = conv.try_get("pedido_id").ok().flatten();
    let ml_order_id_s: String = conv.try_get("ml_order_id").unwrap_or_default();
    let ml_info = koux_db::chat_get_ml_context(&st.pool, conv_id).await.ok().flatten();
    let order_timeline = koux_db::chat_get_order_timeline(
        &st.pool,
        conv_id,
        conv_pedido_id,
        cliente_id,
        &ml_order_id_s,
        q.pedido_id,
    )
    .await
    .ok()
    .flatten();

    Ok::<_, anyhow::Error>(serde_json::json!({
        "ok": true,
        "differential": since_id > 0,
        "conversacion": {
            "id": conv.get::<i64, _>("id"),
            "canal": canal_low,
            "canal_display": canal_display,
            "identificador_externo": conv.try_get::<String, _>("identificador_externo").unwrap_or_default(),
            "nombre_contacto": conv.try_get::<String, _>("nombre_contacto").unwrap_or_default(),
            "contacto_identificador": conv.try_get::<String, _>("contacto_identificador").unwrap_or_default(),
            "estado": conv.try_get::<String, _>("estado").unwrap_or_else(|_| "abierto".to_string()),
            "marcado_en_curso": conv.try_get::<bool, _>("marcado_en_curso").unwrap_or(false),
            "no_leido": conv.try_get::<bool, _>("no_leido").unwrap_or(false),
            "cantidad_no_leidos": conv.try_get::<i32, _>("cantidad_no_leidos").unwrap_or(0),
            "notas_internas": conv.try_get::<String, _>("notas_internas").unwrap_or_default(),
            "auto_reply_enabled": conv.try_get::<i8, _>("auto_reply_enabled").unwrap_or(0) != 0,
            "cliente_id": cliente_id,
            "pedido_id": ml_info.as_ref().and_then(|m| m.pedido_id).or(conv_pedido_id),
            "avatar_url": ml_info.as_ref().map(|m| m.imagen_url.as_str()).filter(|s| !s.is_empty()).unwrap_or(""),
        },
        "mensajes": mensajes,
        "cliente_info": cliente_info,
        "cliente": cliente_info,
        "ml_info": ml_info,
        "order_timeline": order_timeline,
    }))
    }).await?;
    Ok(Json(cached))
}


async fn ui_chat_hilo(
    State(st): State<AppState>,
    Query(iq): Query<IdQuery>,
) -> Result<Html<String>, ApiError> {
    use sqlx::Row;
    let cr = sqlx::query(
        "SELECT id, canal, nombre_contacto, contacto_identificador, estado, notas_internas \
         FROM chat_center_conversacionchat WHERE id = ? LIMIT 1",
    )
    .bind(iq.id)
    .fetch_optional(&st.pool)
    .await?
    .ok_or_else(|| anyhow::anyhow!("Conversación no encontrada"))?;

    let mrows = sqlx::query(
        "SELECT direccion, texto, remitente_nombre, DATE_FORMAT(fecha, '%H:%i') AS fecha_s \
         FROM chat_center_mensajechat WHERE conversacion_id = ? ORDER BY fecha ASC LIMIT 100",
    )
    .bind(iq.id)
    .fetch_all(&st.pool)
    .await?;

    let mensajes: Vec<serde_json::Value> = mrows
        .iter()
        .map(|r| {
            serde_json::json!({
                "direccion": r.get::<String, _>("direccion"),
                "texto": r.get::<String, _>("texto"),
                "remitente_nombre": r.get::<String, _>("remitente_nombre"),
                "fecha": r.get::<String, _>("fecha_s"),
            })
        })
        .collect();
    let conv = serde_json::json!({
        "id": cr.get::<i64, _>("id"),
        "canal": cr.get::<String, _>("canal"),
        "nombre_contacto": cr.get::<String, _>("nombre_contacto"),
        "contacto_identificador": cr.get::<String, _>("contacto_identificador"),
        "estado": cr.get::<String, _>("estado"),
        "notas_internas": cr.get::<String, _>("notas_internas"),
    });
    let tmpl = st
        .tpl
        .get_template("chat_center/hilo.html")
        .map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(conv => conv, mensajes => mensajes))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}


async fn ui_marketing(State(st): State<AppState>) -> Result<Html<String>, ApiError> {
    let ltv = koux_db::mkt_analisis_clientes(&st.pool, 15).await?;
    let inact = koux_db::mkt_clientes_inactivos(&st.pool, 90, 20).await?;
    let camp = koux_db::mkt_campana_reactivacion_masiva(&st.pool, 90, 15, 10, "VOLVE10").await?;
    let top_clientes: Vec<serde_json::Value> = ltv
        .top_clientes
        .iter()
        .map(|c| {
            serde_json::json!({
                "cliente": c.nombre,
                "cantidad_pedidos": c.pedidos_realizados,
                "ltv_total_ars": c.total_compras_ars.to_string(),
            })
        })
        .collect();
    let tmpl = st
        .tpl
        .get_template("ventas/marketing.html")
        .map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            clientes_analizados => ltv.total_clientes_analizados,
            total_inactivos => inact.total_inactivos,
            top_clientes => top_clientes,
            campana => camp.campana_whatsapp,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

async fn ui_ventas_reportes(
    State(st): State<AppState>,
    Query(params): Query<std::collections::HashMap<String, String>>,
) -> Result<Html<String>, ApiError> {
    use chrono::{DateTime, FixedOffset, NaiveDate, TimeZone, Utc};
    use sqlx::Row;
    use std::collections::{BTreeSet, HashMap, HashSet};

    let tz = FixedOffset::west_opt(3 * 3600).unwrap();
    let now_local = Utc::now().with_timezone(&tz);
    let selected_year: i32 = params
        .get("year")
        .and_then(|s| s.parse::<i32>().ok())
        .unwrap_or_else(|| now_local.year())
        .clamp(2000, 2100);
    let initial_currency = if params
        .get("cur")
        .map(|s| s.eq_ignore_ascii_case("usd"))
        .unwrap_or(false)
    {
        "usd"
    } else {
        "ars"
    };

    // Dólar actual
    let dolar_f: f64 = sqlx::query_scalar::<_, Option<f64>>(
        "SELECT CAST(dolar_oficial AS DOUBLE) FROM produccion_tipocambio ORDER BY fecha DESC, id DESC LIMIT 1",
    )
    .fetch_optional(&st.pool)
    .await
    .map_err(anyhow::Error::from)?
    .flatten()
    .filter(|&v| v > 0.0)
    .unwrap_or(1200.0);

    // Años disponibles
    let mut years_set: BTreeSet<i32> = BTreeSet::new();
    years_set.insert(now_local.year());
    years_set.insert(selected_year);
    for sql in [
        "SELECT DISTINCT YEAR(DATE_SUB(fecha_creacion, INTERVAL 3 HOUR)) AS y FROM ventas_pedido WHERE fecha_creacion IS NOT NULL",
        "SELECT DISTINCT YEAR(DATE_SUB(fecha_corte, INTERVAL 3 HOUR)) AS y FROM produccion_unidadfisica WHERE fecha_corte IS NOT NULL",
        "SELECT DISTINCT YEAR(DATE_SUB(fecha_confeccion, INTERVAL 3 HOUR)) AS y FROM produccion_unidadfisica WHERE fecha_confeccion IS NOT NULL",
    ] {
        let rows = sqlx::query_scalar::<_, Option<i32>>(sql)
            .fetch_all(&st.pool)
            .await
            .map_err(anyhow::Error::from)?;
        for y in rows.into_iter().flatten() {
            years_set.insert(y);
        }
    }
    let available_years: Vec<i32> = years_set.into_iter().rev().collect();

    // Preload modelo -> costo insumos ARS
    let mi_rows = sqlx::query(
        "SELECT mi.modelo_id, CAST(mi.cantidad AS DOUBLE) AS cant, CAST(i.costo_unitario AS DOUBLE) AS cu, i.moneda \
         FROM produccion_modeloinsumo mi \
         JOIN produccion_insumo i ON i.id = mi.insumo_id",
    )
    .fetch_all(&st.pool)
    .await
    .map_err(anyhow::Error::from)?;
    let mut modelo_insumos_cost: HashMap<i64, f64> = HashMap::new();
    for r in mi_rows {
        let mid: i64 = r.get("modelo_id");
        let cant: f64 = r.try_get("cant").unwrap_or(0.0);
        let cu: f64 = r.try_get("cu").unwrap_or(0.0);
        let mon: String = r.try_get("moneda").unwrap_or_else(|_| "ARS".to_string());
        let c = if mon == "USD" { cu * dolar_f } else { cu };
        *modelo_insumos_cost.entry(mid).or_insert(0.0) += cant * c;
    }

    // Costos fijos mensuales activos
    let cf_rows = sqlx::query(
        "SELECT CAST(monto AS DOUBLE) AS monto, moneda, periodicidad FROM produccion_costofijo WHERE activo = 1 AND is_deleted = 0",
    )
    .fetch_all(&st.pool)
    .await
    .map_err(anyhow::Error::from)?;
    let mut costos_fijos_mensual_ars = 0.0_f64;
    for r in cf_rows {
        let monto: f64 = r.try_get("monto").unwrap_or(0.0);
        let mon: String = r.try_get("moneda").unwrap_or_else(|_| "ARS".to_string());
        let per: String = r.try_get("periodicidad").unwrap_or_else(|_| "MENSUAL".to_string());
        let mensual = match per.as_str() {
            "BIMESTRAL" => monto / 2.0,
            "TRIMESTRAL" => monto / 3.0,
            "SEMESTRAL" => monto / 6.0,
            "ANUAL" => monto / 12.0,
            _ => monto,
        };
        costos_fijos_mensual_ars += if mon == "USD" { mensual * dolar_f } else { mensual };
    }

    // Bounds for selected_year in local -03:00 converted to UTC NaiveDateTime
    let d_year_start = NaiveDate::from_ymd_opt(selected_year, 1, 1).unwrap();
    let d_year_end = NaiveDate::from_ymd_opt(selected_year + 1, 1, 1).unwrap();
    let start_local = tz.from_local_datetime(&d_year_start.and_hms_opt(0, 0, 0).unwrap()).unwrap();
    let end_local = tz.from_local_datetime(&d_year_end.and_hms_opt(0, 0, 0).unwrap()).unwrap();
    let start_utc = start_local.with_timezone(&Utc).naive_utc();
    let end_utc = end_local.with_timezone(&Utc).naive_utc();

    let ndays = (d_year_end - d_year_start).num_days() as usize;
    let nweeks = (ndays + 6) / 7;
    let month_short = ["", "Ene", "Feb", "Mar", "Abr", "May", "Jun", "Jul", "Ago", "Sep", "Oct", "Nov", "Dic"];
    let month_full = ["Enero", "Febrero", "Marzo", "Abril", "Mayo", "Junio", "Julio", "Agosto", "Septiembre", "Octubre", "Noviembre", "Diciembre"];

    let mut labels_short: Vec<String> = Vec::with_capacity(nweeks);
    let mut labels_iso: Vec<String> = Vec::with_capacity(nweeks);
    let dec31 = NaiveDate::from_ymd_opt(selected_year, 12, 31).unwrap();
    for w in 0..nweeks {
        let d_start = d_year_start + chrono::Duration::days((w * 7) as i64);
        let d_end = (d_start + chrono::Duration::days(6)).min(dec31);
        labels_iso.push(d_start.format("%Y-%m-%d").to_string());
        if d_start.month() == d_end.month() {
            labels_short.push(format!("{}–{} {}", d_start.day(), d_end.day(), month_short[d_end.month() as usize]));
        } else {
            labels_short.push(format!(
                "{} {}–{} {}",
                d_start.day(),
                month_short[d_start.month() as usize],
                d_end.day(),
                month_short[d_end.month() as usize]
            ));
        }
    }

    let day_and_month = |dt_naive: chrono::NaiveDateTime| -> Option<(usize, usize)> {
        let dt_utc = DateTime::<Utc>::from_naive_utc_and_offset(dt_naive, Utc);
        let dt_loc = dt_utc.with_timezone(&tz);
        if dt_loc.year() != selected_year {
            return None;
        }
        let d_idx = (dt_loc.date_naive() - d_year_start).num_days();
        if d_idx < 0 || (d_idx as usize) >= ndays {
            return None;
        }
        Some((d_idx as usize, (dt_loc.month() - 1) as usize))
    };

    let mut m_ventas_total_monto = vec![0.0_f64; 12];
    let mut m_ventas_minor_monto = vec![0.0_f64; 12];
    let mut m_ventas_mayor_monto = vec![0.0_f64; 12];
    let mut m_ventas_total_units = vec![0_i64; 12];
    let mut m_ventas_minor_units = vec![0_i64; 12];
    let mut m_ventas_mayor_units = vec![0_i64; 12];
    let mut m_costos_total = vec![0.0_f64; 12];
    let mut m_cortes_count = vec![0_i64; 12];
    let mut m_confecciones_count = vec![0_i64; 12];
    let mut m_devoluciones_count = vec![0_i64; 12];
    let mut m_cambios_count = vec![0_i64; 12];

    let mut w_ventas_total_monto = vec![0.0_f64; nweeks];
    let mut w_ventas_minor_monto = vec![0.0_f64; nweeks];
    let mut w_ventas_mayor_monto = vec![0.0_f64; nweeks];
    let mut w_ventas_total_units = vec![0_i64; nweeks];
    let mut w_ventas_minor_units = vec![0_i64; nweeks];
    let mut w_ventas_mayor_units = vec![0_i64; nweeks];
    let mut w_costos_total = vec![0.0_f64; nweeks];
    let mut w_cortes_count = vec![0_i64; nweeks];
    let mut w_confecciones_count = vec![0_i64; nweeks];
    let mut w_devoluciones_count = vec![0_i64; nweeks];
    let mut w_cambios_count = vec![0_i64; nweeks];

    // 1. Pedidos en año seleccionado
    let ped_rows = sqlx::query(
        "SELECT p.fecha_creacion, CAST(p.monto_total AS DOUBLE) AS monto, COALESCE(c.es_mayorista, 0) AS es_may \
         FROM ventas_pedido p \
         LEFT JOIN ventas_cliente c ON c.id = p.cliente_id \
         WHERE p.is_deleted = 0 AND p.fecha_creacion >= ? AND p.fecha_creacion < ?",
    )
    .bind(start_utc)
    .bind(end_utc)
    .fetch_all(&st.pool)
    .await
    .map_err(anyhow::Error::from)?;
    for r in ped_rows {
        let fc: chrono::NaiveDateTime = r.get("fecha_creacion");
        if let Some((d_idx, m_idx)) = day_and_month(fc) {
            let w_idx = d_idx / 7;
            let monto: f64 = r.try_get("monto").unwrap_or(0.0);
            let es_may: i8 = r.try_get("es_may").unwrap_or(0);
            m_ventas_total_monto[m_idx] += monto;
            w_ventas_total_monto[w_idx] += monto;
            if es_may != 0 {
                m_ventas_mayor_monto[m_idx] += monto;
                w_ventas_mayor_monto[w_idx] += monto;
            } else {
                m_ventas_minor_monto[m_idx] += monto;
                w_ventas_minor_monto[w_idx] += monto;
            }
        }
    }

    // 2 & 3. Detalles de pedido en año seleccionado (unidades y costos)
    let det_rows = sqlx::query(
        "SELECT p.fecha_creacion, COALESCE(c.es_mayorista, 0) AS es_may, d.tipo_item, \
                CAST(COALESCE(d.costo_insumos_manual, 0) AS DOUBLE) AS ins_m, \
                CAST(COALESCE(d.costo_corte_manual, 0) AS DOUBLE) AS cr_m, \
                CAST(COALESCE(d.costo_confeccion_manual, 0) AS DOUBLE) AS cf_m, \
                d.unidad_fisica_id, u.modelo_id, \
                CAST(COALESCE(u.costo_corte_real, 0) AS DOUBLE) AS cr_u, \
                CAST(COALESCE(u.costo_confeccion_real, 0) AS DOUBLE) AS cf_u \
         FROM ventas_detallepedido d \
         JOIN ventas_pedido p ON p.id = d.pedido_id \
         LEFT JOIN ventas_cliente c ON c.id = p.cliente_id \
         LEFT JOIN produccion_unidadfisica u ON u.id = d.unidad_fisica_id \
         WHERE d.is_deleted = 0 AND p.is_deleted = 0 AND p.fecha_creacion >= ? AND p.fecha_creacion < ?",
    )
    .bind(start_utc)
    .bind(end_utc)
    .fetch_all(&st.pool)
    .await
    .map_err(anyhow::Error::from)?;
    for r in det_rows {
        let fc: chrono::NaiveDateTime = r.get("fecha_creacion");
        if let Some((d_idx, m_idx)) = day_and_month(fc) {
            let w_idx = d_idx / 7;
            let tipo: String = r.try_get("tipo_item").unwrap_or_default();
            let es_may: i8 = r.try_get("es_may").unwrap_or(0);
            if tipo == "VENTA" {
                m_ventas_total_units[m_idx] += 1;
                w_ventas_total_units[w_idx] += 1;
                if es_may != 0 {
                    m_ventas_mayor_units[m_idx] += 1;
                    w_ventas_mayor_units[w_idx] += 1;
                } else {
                    m_ventas_minor_units[m_idx] += 1;
                    w_ventas_minor_units[w_idx] += 1;
                }
            }
            let ins_m: f64 = r.try_get("ins_m").unwrap_or(0.0);
            let cr_m: f64 = r.try_get("cr_m").unwrap_or(0.0);
            let cf_m: f64 = r.try_get("cf_m").unwrap_or(0.0);
            let costo_linea = if (ins_m + cr_m + cf_m) > 0.0 {
                ins_m + cr_m + cf_m
            } else if r.try_get::<Option<i64>, _>("unidad_fisica_id").ok().flatten().is_some() {
                let cr_u: f64 = r.try_get("cr_u").unwrap_or(0.0);
                let cf_u: f64 = r.try_get("cf_u").unwrap_or(0.0);
                let ins_u = r
                    .try_get::<Option<i64>, _>("modelo_id")
                    .ok()
                    .flatten()
                    .and_then(|mid| modelo_insumos_cost.get(&mid).copied())
                    .unwrap_or(0.0);
                ins_u + cr_u + cf_u
            } else {
                0.0
            };
            m_costos_total[m_idx] += costo_linea;
            w_costos_total[w_idx] += costo_linea;
        }
    }

    let costos_fijos_total = vec![costos_fijos_mensual_ars; 12];
    let m_ganancias_total: Vec<f64> = (0..12)
        .map(|i| m_ventas_total_monto[i] - m_costos_total[i] - costos_fijos_total[i])
        .collect();
    let m_costes_total_con_fijos: Vec<f64> = (0..12)
        .map(|i| m_costos_total[i] + costos_fijos_total[i])
        .collect();
    let w_ganancias_total: Vec<f64> = (0..nweeks)
        .map(|i| w_ventas_total_monto[i] - w_costos_total[i])
        .collect();

    // 4. Cortes y Confecciones
    let cortes_rows = sqlx::query_scalar::<_, chrono::NaiveDateTime>(
        "SELECT fecha_corte FROM produccion_unidadfisica WHERE is_deleted = 0 AND fecha_corte >= ? AND fecha_corte < ?",
    )
    .bind(start_utc)
    .bind(end_utc)
    .fetch_all(&st.pool)
    .await
    .map_err(anyhow::Error::from)?;
    for fc in cortes_rows {
        if let Some((d_idx, m_idx)) = day_and_month(fc) {
            m_cortes_count[m_idx] += 1;
            w_cortes_count[d_idx / 7] += 1;
        }
    }

    let conf_rows = sqlx::query_scalar::<_, chrono::NaiveDateTime>(
        "SELECT fecha_confeccion FROM produccion_unidadfisica WHERE is_deleted = 0 AND fecha_confeccion >= ? AND fecha_confeccion < ?",
    )
    .bind(start_utc)
    .bind(end_utc)
    .fetch_all(&st.pool)
    .await
    .map_err(anyhow::Error::from)?;
    for fc in conf_rows {
        if let Some((d_idx, m_idx)) = day_and_month(fc) {
            m_confecciones_count[m_idx] += 1;
            w_confecciones_count[d_idx / 7] += 1;
        }
    }

    // 5. Movimientos (Cambios y Devoluciones)
    let mov_rows = sqlx::query(
        "SELECT p.fecha_creacion, m.pedido_id, m.estado \
         FROM ventas_movimientoenvio m \
         JOIN ventas_pedido p ON p.id = m.pedido_id \
         WHERE p.fecha_creacion >= ? AND p.fecha_creacion < ? \
           AND m.estado IN ('DEVOLUCION', 'CAMBIO', 'CAMBIO_ENVIAR', 'CAMBIO_EN_CAMINO', 'CAMBIO_ENTREGADO')",
    )
    .bind(start_utc)
    .bind(end_utc)
    .fetch_all(&st.pool)
    .await
    .map_err(anyhow::Error::from)?;
    let mut mov_month: HashMap<(usize, &str), HashSet<i64>> = HashMap::new();
    let mut mov_week: HashMap<(usize, &str), HashSet<i64>> = HashMap::new();
    for r in mov_rows {
        let fc: chrono::NaiveDateTime = r.get("fecha_creacion");
        if let Some((d_idx, m_idx)) = day_and_month(fc) {
            let pid: i64 = r.get("pedido_id");
            let est: String = r.try_get("estado").unwrap_or_default();
            let key_est = if est == "DEVOLUCION" { "DEVOLUCION" } else { "CAMBIO" };
            mov_month.entry((m_idx, key_est)).or_default().insert(pid);
            mov_week.entry((d_idx / 7, key_est)).or_default().insert(pid);
        }
    }
    for ((m_idx, est), pids) in mov_month {
        if est == "DEVOLUCION" {
            m_devoluciones_count[m_idx] = pids.len() as i64;
        } else {
            m_cambios_count[m_idx] = pids.len() as i64;
        }
    }
    for ((w_idx, est), pids) in mov_week {
        if est == "DEVOLUCION" {
            w_devoluciones_count[w_idx] = pids.len() as i64;
        } else {
            w_cambios_count[w_idx] = pids.len() as i64;
        }
    }

    // 6. Sweep-line stock local
    let stock_ev_rows = sqlx::query(
        "SELECT u.fecha_stock, u.fecha_vendido \
         FROM produccion_unidadfisica u \
         WHERE u.is_deleted = 0 AND u.fecha_stock IS NOT NULL AND u.fecha_stock < ? \
           AND u.deposito_id IS NULL AND u.pedido_id IS NULL \
           AND (u.fecha_vendido IS NULL OR u.fecha_vendido >= ?) \
           AND NOT EXISTS (SELECT 1 FROM ventas_detallepedido d WHERE d.unidad_fisica_id = u.id AND d.is_deleted = 0)",
    )
    .bind(end_utc)
    .bind(start_utc)
    .fetch_all(&st.pool)
    .await
    .map_err(anyhow::Error::from)?;
    let mut events: Vec<(DateTime<FixedOffset>, i64)> = Vec::with_capacity(stock_ev_rows.len() * 2);
    for r in stock_ev_rows {
        let fs: chrono::NaiveDateTime = r.get("fecha_stock");
        let fs_loc = DateTime::<Utc>::from_naive_utc_and_offset(fs, Utc).with_timezone(&tz);
        events.push((fs_loc, 1));
        if let Ok(Some(fv)) = r.try_get::<Option<chrono::NaiveDateTime>, _>("fecha_vendido") {
            let fv_loc = DateTime::<Utc>::from_naive_utc_and_offset(fv, Utc).with_timezone(&tz);
            events.push((fv_loc, -1));
        }
    }
    events.sort_by_key(|e| e.0);

    let mut m_unidades_stock_local = vec![0_i64; 12];
    let mut active = 0_i64;
    let mut ei = 0_usize;
    for month in 1..=12_u32 {
        let next_m = if month == 12 {
            NaiveDate::from_ymd_opt(selected_year + 1, 1, 1).unwrap()
        } else {
            NaiveDate::from_ymd_opt(selected_year, month + 1, 1).unwrap()
        };
        let last_d = next_m - chrono::Duration::days(1);
        let end_ts = tz
            .from_local_datetime(&last_d.and_hms_micro_opt(23, 59, 59, 999_999).unwrap())
            .unwrap();
        while ei < events.len() && events[ei].0 <= end_ts {
            active += events[ei].1;
            ei += 1;
        }
        m_unidades_stock_local[(month - 1) as usize] = active;
    }

    let mut w_unidades_stock_local = vec![0_i64; nweeks];
    active = 0;
    ei = 0;
    for w in 0..nweeks {
        let last_day_idx = ((w + 1) * 7 - 1).min(ndays - 1);
        let d0 = d_year_start + chrono::Duration::days(last_day_idx as i64);
        let end_ts = tz
            .from_local_datetime(&d0.and_hms_micro_opt(23, 59, 59, 999_999).unwrap())
            .unwrap();
        while ei < events.len() && events[ei].0 <= end_ts {
            active += events[ei].1;
            ei += 1;
        }
        w_unidades_stock_local[w] = active;
    }

    let annual_totals = serde_json::json!({
        "ventas_total_monto": m_ventas_total_monto.iter().sum::<f64>(),
        "ventas_minor_monto": m_ventas_minor_monto.iter().sum::<f64>(),
        "ventas_mayor_monto": m_ventas_mayor_monto.iter().sum::<f64>(),
        "ventas_total_units": m_ventas_total_units.iter().sum::<i64>(),
        "ventas_minor_units": m_ventas_minor_units.iter().sum::<i64>(),
        "ventas_mayor_units": m_ventas_mayor_units.iter().sum::<i64>(),
        "ganancias": m_ganancias_total.iter().sum::<f64>(),
        "costes": m_costes_total_con_fijos.iter().sum::<f64>(),
        "costes_variables": m_costos_total.iter().sum::<f64>(),
        "costos_fijos": costos_fijos_total.iter().sum::<f64>(),
        "cortes": m_cortes_count.iter().sum::<i64>(),
        "confecciones": m_confecciones_count.iter().sum::<i64>(),
        "devoluciones": m_devoluciones_count.iter().sum::<i64>(),
        "cambios": m_cambios_count.iter().sum::<i64>(),
        "unidades_stock_local": m_unidades_stock_local[11],
    });

    let chart_series_json = serde_json::to_string(&serde_json::json!({
        "ventas_total_monto": w_ventas_total_monto,
        "ventas_minor_monto": w_ventas_minor_monto,
        "ventas_mayor_monto": w_ventas_mayor_monto,
        "ventas_total_units": w_ventas_total_units,
        "ventas_minor_units": w_ventas_minor_units,
        "ventas_mayor_units": w_ventas_mayor_units,
        "ganancias": w_ganancias_total,
        "costes": w_costos_total,
        "cortes": w_cortes_count,
        "confecciones": w_confecciones_count,
        "devoluciones": w_devoluciones_count,
        "cambios": w_cambios_count,
        "unidades_stock_local": w_unidades_stock_local,
    }))
    .unwrap_or_else(|_| "{}".to_string());

    let chart_monthly_series_json = serde_json::to_string(&serde_json::json!({
        "ventas_total_monto": m_ventas_total_monto,
        "ventas_minor_monto": m_ventas_minor_monto,
        "ventas_mayor_monto": m_ventas_mayor_monto,
        "ventas_total_units": m_ventas_total_units,
        "ventas_minor_units": m_ventas_minor_units,
        "ventas_mayor_units": m_ventas_mayor_units,
        "ganancias": m_ganancias_total,
        "costes": m_costes_total_con_fijos,
        "costes_variables": m_costos_total,
        "costos_fijos": costos_fijos_total,
        "cortes": m_cortes_count,
        "confecciones": m_confecciones_count,
        "devoluciones": m_devoluciones_count,
        "cambios": m_cambios_count,
        "unidades_stock_local": m_unidades_stock_local,
    }))
    .unwrap_or_else(|_| "{}".to_string());

    // Stock local disponible + valorización + modelo_stats
    let stock_rows = sqlx::query(
        "SELECT u.modelo_id, COUNT(*) AS qty, CAST(m.precio_lista AS DOUBLE) AS precio_lista, \
                CAST(COALESCE(m.costo_corte, tc.precio_estandar_corte, 0) + COALESCE(m.costo_confeccion, tcf.precio_estandar_confeccion, 0) AS DOUBLE) AS costo_talleres \
         FROM produccion_unidadfisica u \
         JOIN produccion_modelo m ON m.id = u.modelo_id \
         LEFT JOIN produccion_taller tc ON tc.id = m.taller_corte_id \
         LEFT JOIN produccion_taller tcf ON tcf.id = m.taller_confeccion_id \
         WHERE u.is_deleted = 0 AND u.estado_produccion = 'STOCK' \
           AND u.deposito_id IS NULL AND u.pedido_id IS NULL \
         GROUP BY u.modelo_id, m.precio_lista, m.costo_corte, m.costo_confeccion, tc.precio_estandar_corte, tcf.precio_estandar_confeccion",
    )
    .fetch_all(&st.pool)
    .await
    .map_err(anyhow::Error::from)?;
    let mut total_stock = 0_i64;
    let mut valor_venta_stock = 0.0_f64;
    let mut valor_costo_stock = 0.0_f64;
    for r in stock_rows {
        let mid: i64 = r.get("modelo_id");
        let qty: i64 = r.get("qty");
        let precio: f64 = r.try_get("precio_lista").unwrap_or(0.0);
        let ct: f64 = r.try_get("costo_talleres").unwrap_or(0.0);
        let ins = modelo_insumos_cost.get(&mid).copied().unwrap_or(0.0);
        total_stock += qty;
        valor_venta_stock += precio * (qty as f64);
        valor_costo_stock += (ins + ct) * (qty as f64);
    }

    let total_vendidas: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM produccion_unidadfisica WHERE is_deleted = 0 AND estado_produccion = 'VENDIDO' AND es_arreglo = 0",
    )
    .fetch_one(&st.pool)
    .await
    .map_err(anyhow::Error::from)?;

    // Rentabilidad por modelo (con unidades vendidas > 0)
    let mod_rows = sqlx::query(
        "SELECT m.id, m.nombre, m.talle, m.color, \
                COUNT(DISTINCT CASE WHEN u.estado_produccion = 'VENDIDO' AND u.is_deleted = 0 AND u.es_arreglo = 0 THEN u.id END) AS uv, \
                CAST(COALESCE(SUM(CASE WHEN u.estado_produccion = 'VENDIDO' AND u.is_deleted = 0 AND u.es_arreglo = 0 THEN u.costo_corte_real ELSE 0 END), 0) AS DOUBLE) AS ccorte, \
                CAST(COALESCE(SUM(CASE WHEN u.estado_produccion = 'VENDIDO' AND u.is_deleted = 0 AND u.es_arreglo = 0 THEN u.costo_confeccion_real ELSE 0 END), 0) AS DOUBLE) AS cconf, \
                CAST(COALESCE(( \
                    SELECT SUM(dp.precio_final_cobrado) \
                    FROM ventas_detallepedido dp \
                    JOIN produccion_unidadfisica u2 ON u2.id = dp.unidad_fisica_id \
                    WHERE u2.modelo_id = m.id AND u2.is_deleted = 0 AND dp.is_deleted = 0 AND dp.tipo_item = 'VENTA' \
                ), 0) AS DOUBLE) AS ingreso \
         FROM produccion_modelo m \
         JOIN produccion_unidadfisica u ON u.modelo_id = m.id \
         GROUP BY m.id, m.nombre, m.talle, m.color \
         HAVING uv > 0",
    )
    .fetch_all(&st.pool)
    .await
    .map_err(anyhow::Error::from)?;
    let mut modelo_stats: Vec<serde_json::Value> = Vec::with_capacity(mod_rows.len());
    for r in mod_rows {
        let mid: i64 = r.get("id");
        let uv: i64 = r.get("uv");
        let ccorte: f64 = r.try_get("ccorte").unwrap_or(0.0);
        let cconf: f64 = r.try_get("cconf").unwrap_or(0.0);
        let ingreso: f64 = r.try_get("ingreso").unwrap_or(0.0);
        let cins = modelo_insumos_cost.get(&mid).copied().unwrap_or(0.0) * (uv as f64);
        let ctot = cins + ccorte + cconf;
        let gan = ingreso - ctot;
        let margen = if ingreso != 0.0 { ((gan / ingreso) * 1000.0).round() / 10.0 } else { 0.0 };
        modelo_stats.push(serde_json::json!({
            "modelo": {
                "nombre": r.try_get::<String, _>("nombre").unwrap_or_default(),
                "talle": r.try_get::<String, _>("talle").unwrap_or_default(),
                "color": r.try_get::<String, _>("color").unwrap_or_default(),
            },
            "ingreso": ingreso,
            "costo": ctot,
            "costo_insumos": cins,
            "costo_corte": ccorte,
            "costo_confeccion": cconf,
            "ganancia": gan,
            "margen": margen,
            "_gan": gan,
        }));
    }
    modelo_stats.sort_by(|a, b| {
        let ga = a["_gan"].as_f64().unwrap_or(0.0);
        let gb = b["_gan"].as_f64().unwrap_or(0.0);
        gb.partial_cmp(&ga).unwrap_or(std::cmp::Ordering::Equal)
    });

    // KPI agregados globales
    let kpi_rows = sqlx::query(
        "SELECT CAST(COALESCE(d.costo_insumos_manual, 0) AS DOUBLE) AS ins_m, \
                CAST(COALESCE(d.costo_corte_manual, 0) AS DOUBLE) AS cr_m, \
                CAST(COALESCE(d.costo_confeccion_manual, 0) AS DOUBLE) AS cf_m, \
                d.unidad_fisica_id, u.modelo_id, \
                CAST(COALESCE(u.costo_corte_real, 0) AS DOUBLE) AS cr_u, \
                CAST(COALESCE(u.costo_confeccion_real, 0) AS DOUBLE) AS cf_u \
         FROM ventas_detallepedido d \
         LEFT JOIN produccion_unidadfisica u ON u.id = d.unidad_fisica_id \
         WHERE d.is_deleted = 0 AND d.tipo_item = 'VENTA' \
           AND ((u.estado_produccion = 'VENDIDO' AND u.is_deleted = 0) \
                OR d.costo_insumos_manual > 0 OR d.costo_corte_manual > 0 OR d.costo_confeccion_manual > 0)",
    )
    .fetch_all(&st.pool)
    .await
    .map_err(anyhow::Error::from)?;
    let mut total_costos_insumos = 0.0_f64;
    let mut total_costos_corte = 0.0_f64;
    let mut total_costos_confeccion = 0.0_f64;
    for r in kpi_rows {
        let ins_m: f64 = r.try_get("ins_m").unwrap_or(0.0);
        let cr_m: f64 = r.try_get("cr_m").unwrap_or(0.0);
        let cf_m: f64 = r.try_get("cf_m").unwrap_or(0.0);
        if (ins_m + cr_m + cf_m) > 0.0 {
            total_costos_insumos += ins_m;
            total_costos_corte += cr_m;
            total_costos_confeccion += cf_m;
        } else if r.try_get::<Option<i64>, _>("unidad_fisica_id").ok().flatten().is_some() {
            if let Some(mid) = r.try_get::<Option<i64>, _>("modelo_id").ok().flatten() {
                total_costos_insumos += modelo_insumos_cost.get(&mid).copied().unwrap_or(0.0);
            }
            total_costos_corte += r.try_get("cr_u").unwrap_or(0.0);
            total_costos_confeccion += r.try_get("cf_u").unwrap_or(0.0);
        }
    }
    let total_costos = total_costos_insumos + total_costos_corte + total_costos_confeccion;

    let total_ingresos: f64 = sqlx::query_scalar::<_, Option<f64>>(
        "SELECT CAST(COALESCE(SUM(monto_total), 0) AS DOUBLE) FROM ventas_pedido WHERE is_deleted = 0",
    )
    .fetch_one(&st.pool)
    .await
    .map_err(anyhow::Error::from)?
    .unwrap_or(0.0);
    let ganancia_total = total_ingresos - total_costos;

    // Taller performance
    let taller_rows = sqlx::query(
        "SELECT t.nombre, \
                COALESCE((SELECT COUNT(*) FROM produccion_unidadfisica u WHERE u.is_deleted = 0 AND u.taller_corte_id = t.id), 0) AS tc, \
                CAST(COALESCE((SELECT SUM(u.costo_corte_real) FROM produccion_unidadfisica u WHERE u.is_deleted = 0 AND u.taller_corte_id = t.id), 0) AS DOUBLE) AS cc, \
                COALESCE((SELECT COUNT(*) FROM produccion_unidadfisica u WHERE u.is_deleted = 0 AND u.taller_confeccion_id = t.id), 0) AS tcf, \
                CAST(COALESCE((SELECT SUM(u.costo_confeccion_real) FROM produccion_unidadfisica u WHERE u.is_deleted = 0 AND u.taller_confeccion_id = t.id), 0) AS DOUBLE) AS ccf \
         FROM produccion_taller t WHERE t.is_deleted = 0 ORDER BY t.nombre ASC",
    )
    .fetch_all(&st.pool)
    .await
    .map_err(anyhow::Error::from)?;
    let taller_stats: Vec<serde_json::Value> = taller_rows
        .into_iter()
        .map(|r| {
            serde_json::json!({
                "nombre": r.try_get::<String, _>("nombre").unwrap_or_default(),
                "total_cortes": r.try_get::<i64, _>("tc").unwrap_or(0),
                "costo_cortes_total": r.try_get::<f64, _>("cc").unwrap_or(0.0),
                "total_confecciones": r.try_get::<i64, _>("tcf").unwrap_or(0),
                "costo_confecciones_total": r.try_get::<f64, _>("ccf").unwrap_or(0.0),
            })
        })
        .collect();

    // Sales by canal
    let canal_rows = sqlx::query(
        "SELECT c.nombre, \
                COUNT(p.id) AS num_pedidos, \
                CAST(COALESCE(SUM(p.monto_total), 0) AS DOUBLE) AS total_ventas \
         FROM ventas_canalventa c \
         LEFT JOIN ventas_pedido p ON p.canal_id = c.id AND p.is_deleted = 0 \
         WHERE c.is_deleted = 0 \
         GROUP BY c.id, c.nombre ORDER BY c.nombre ASC",
    )
    .fetch_all(&st.pool)
    .await
    .map_err(anyhow::Error::from)?;
    let canal_stats: Vec<serde_json::Value> = canal_rows
        .into_iter()
        .map(|r| {
            serde_json::json!({
                "nombre": r.try_get::<String, _>("nombre").unwrap_or_default(),
                "num_pedidos": r.try_get::<i64, _>("num_pedidos").unwrap_or(0),
                "total_ventas": r.try_get::<f64, _>("total_ventas").unwrap_or(0.0),
            })
        })
        .collect();

    // Ranking modelos
    let rank_rows = sqlx::query(
        "SELECT m.nombre, \
                COUNT(CASE WHEN u.estado_produccion = 'VENDIDO' AND u.is_deleted = 0 AND u.es_arreglo = 0 THEN u.id END) AS total_vendidas, \
                COUNT(CASE WHEN u.estado_produccion = 'STOCK' AND u.is_deleted = 0 AND u.deposito_id IS NULL AND u.pedido_id IS NULL THEN u.id END) AS en_stock \
         FROM produccion_modelo m \
         JOIN produccion_unidadfisica u ON u.modelo_id = m.id \
         GROUP BY m.nombre \
         HAVING total_vendidas > 0 \
         ORDER BY total_vendidas DESC",
    )
    .fetch_all(&st.pool)
    .await
    .map_err(anyhow::Error::from)?;
    let ranking_modelos: Vec<serde_json::Value> = rank_rows
        .into_iter()
        .map(|r| {
            serde_json::json!({
                "nombre": r.try_get::<String, _>("nombre").unwrap_or_default(),
                "total_vendidas": r.try_get::<i64, _>("total_vendidas").unwrap_or(0),
                "en_stock": r.try_get::<i64, _>("en_stock").unwrap_or(0),
            })
        })
        .collect();
    let max_vendidas_ranking: i64 = ranking_modelos
        .first()
        .and_then(|v| v["total_vendidas"].as_i64())
        .unwrap_or(0);

    let reportes_money_init = serde_json::json!({
        "tc": dolar_f,
        "cur": initial_currency,
    });

    let tmpl = st
        .tpl
        .get_template("ventas/reportes.html")
        .map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            modelo_stats => modelo_stats,
            taller_stats => taller_stats,
            canal_stats => canal_stats,
            total_stock => total_stock,
            total_vendidas => total_vendidas,
            total_ingresos => total_ingresos,
            total_costos => total_costos,
            total_costos_insumos => total_costos_insumos,
            total_costos_corte => total_costos_corte,
            total_costos_confeccion => total_costos_confeccion,
            ganancia_total => ganancia_total,
            valor_venta_stock => valor_venta_stock,
            valor_costo_stock => valor_costo_stock,
            selected_year => selected_year,
            available_years => available_years,
            annual_totals => annual_totals,
            chart_labels_short_json => serde_json::to_string(&labels_short).unwrap_or_else(|_| "[]".to_string()),
            chart_labels_iso_json => serde_json::to_string(&labels_iso).unwrap_or_else(|_| "[]".to_string()),
            chart_series_json => chart_series_json,
            chart_monthly_labels_json => serde_json::to_string(&month_full).unwrap_or_else(|_| "[]".to_string()),
            chart_monthly_series_json => chart_monthly_series_json,
            tipo_cambio_ars_por_usd => dolar_f,
            reportes_initial_currency => initial_currency,
            reportes_money_init => reportes_money_init,
            ranking_modelos => ranking_modelos,
            max_vendidas_ranking => max_vendidas_ranking,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

async fn ui_ventas_prontera(State(st): State<AppState>) -> Result<Html<String>, ApiError> {
    let (host, key, secret) = koux_db::get_prontera_credentials(&st.pool).await?;
    let client = koux_integrations::PronteraClient::new(&host, &key, &secret)?;
    let ajustes = client
        .signed_request("GET", "settings", None, &[])
        .await
        .unwrap_or_else(|e| serde_json::json!({"error": e.to_string()}));
    let backups = client
        .signed_request("GET", "backups", None, &[])
        .await
        .unwrap_or_else(|e| serde_json::json!({"error": e.to_string()}));
    let tmpl = st
        .tpl
        .get_template("ventas/prontera_admin.html")
        .map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            wp_host => host,
            ajustes_json => serde_json::to_string_pretty(&ajustes).unwrap_or_default(),
            backups_json => serde_json::to_string_pretty(&backups).unwrap_or_default(),
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

async fn ui_ventas_prontera_backup_post(State(st): State<AppState>) -> Result<Html<String>, ApiError> {
    let (host, key, secret) = koux_db::get_prontera_credentials(&st.pool).await?;
    let client = koux_integrations::PronteraClient::new(&host, &key, &secret)?;
    let res = client
        .signed_request(
            "POST",
            "backups",
            Some(&serde_json::json!({"nota": "Snapshot manual desde Koux Rust"})),
            &[],
        )
        .await?;
    Ok(Html(format!(
        "<div class=\"alert alert-success text-xs\"><span>Snapshot creado: {}</span></div>",
        res
    )))
}

#[derive(Deserialize)]
struct PronteraAjusteForm {
    clave: String,
    valor: String,
}

async fn ui_ventas_prontera_ajuste_post(
    State(st): State<AppState>,
    axum::Form(f): axum::Form<PronteraAjusteForm>,
) -> Result<Html<String>, ApiError> {
    let (host, key, secret) = koux_db::get_prontera_credentials(&st.pool).await?;
    let client = koux_integrations::PronteraClient::new(&host, &key, &secret)?;
    let bkp_nota = format!("[AUTO-MCP] Backup preventivo antes de modificar {}", f.clave);
    let bkp_res = client
        .signed_request(
            "POST",
            "backups",
            Some(&serde_json::json!({"nota": bkp_nota})),
            &[],
        )
        .await?;
    let set_res = client
        .signed_request(
            "POST",
            "settings",
            Some(&serde_json::json!({"clave": f.clave, "valor": f.valor})),
            &[],
        )
        .await?;
    Ok(Html(format!(
        "<div class=\"alert alert-success text-xs\"><span>Auto-backup: {} | Ajuste guardado: {}</span></div>",
        bkp_res, set_res
    )))
}


#[derive(Deserialize)]
struct OptionalPeriodoQuery {
    periodo: Option<String>,
}

async fn ui_ventas_devoluciones(
    State(st): State<AppState>,
    Query(q): Query<OptionalPeriodoQuery>,
) -> Result<Html<String>, ApiError> {
    let per = q
        .periodo
        .filter(|s| !s.trim().is_empty())
        .unwrap_or_else(|| chrono::Local::now().format("%Y-%m").to_string());
    let rep = koux_db::ventas_devoluciones_cambios(&st.pool, &per).await?;
    let items_list = koux_db::ventas_listar_devoluciones_items(&st.pool, &per).await?;
    let tmpl = st
        .tpl
        .get_template("ventas/devoluciones.html")
        .map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            periodo => rep.periodo,
            total_items_venta => rep.total_items_venta,
            items_devolucion_o_cambio => rep.items_devolucion_o_cambio,
            tasa_pct => rep.tasa_pct.to_string(),
            items_list => items_list,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

#[derive(Deserialize)]
struct DevolucionCambioForm {
    detalle_pedido_id: i64,
    tipo_accion: String,
    nueva_unidad_id: Option<String>,
}

async fn ui_ventas_devoluciones_registrar_post(
    State(st): State<AppState>,
    axum::Form(f): axum::Form<DevolucionCambioForm>,
) -> Result<Html<String>, ApiError> {
    let new_uid = f
        .nueva_unidad_id
        .as_deref()
        .and_then(|s| s.trim().parse::<i64>().ok());
    let pid = koux_db::ventas_ejecutar_devolucion_o_cambio(
        &st.pool,
        f.detalle_pedido_id,
        &f.tipo_accion,
        new_uid,
    )
    .await?;
    Ok(Html(format!(
        "<span class=\"text-emerald-600 font-semibold\">{} registrado en Detalle #{} (Pedido #{pid} → ENVIO_A_LOGISTICO).</span>",
        f.tipo_accion, f.detalle_pedido_id
    )))
}

async fn ui_ventas_clientes(
    State(st): State<AppState>,
    axum::Extension(sess): axum::Extension<AuthSession>,
    Query(params): Query<std::collections::HashMap<String, String>>,
) -> Result<Html<String>, ApiError> {
    use sqlx::Row;
    let q = params.get("q").map(|s| s.trim()).unwrap_or("").to_string();
    let like = format!("%{q}%");
    let rows = sqlx::query(
        "SELECT c.id, c.nombre, COALESCE(c.telefono, '') AS telefono, COALESCE(c.email, '') AS email, \
                COALESCE(c.es_mayorista, 0) AS es_mayorista, \
                DATE_FORMAT(DATE_SUB(c.fecha_creacion, INTERVAL 3 HOUR), '%d/%m/%Y') AS fecha_creacion, \
                (SELECT COUNT(*) FROM ventas_pedido p WHERE p.cliente_id = c.id AND p.is_deleted = 0) AS num_pedidos \
         FROM ventas_cliente c \
         WHERE c.is_deleted = 0 AND (? = '' OR c.nombre LIKE ? OR COALESCE(c.telefono, '') LIKE ? OR COALESCE(c.email, '') LIKE ?) \
         ORDER BY c.nombre ASC LIMIT 300",
    )
    .bind(&q)
    .bind(&like)
    .bind(&like)
    .bind(&like)
    .fetch_all(&st.pool)
    .await?;

    let clientes: Vec<serde_json::Value> = rows
        .iter()
        .map(|r| {
            serde_json::json!({
                "pk": r.get::<i64, _>("id"),
                "nombre": r.get::<String, _>("nombre"),
                "telefono": r.get::<String, _>("telefono"),
                "email": r.get::<String, _>("email"),
                "es_mayorista": r.get::<i8, _>("es_mayorista") != 0,
                "fecha_creacion": r.get::<Option<String>, _>("fecha_creacion").unwrap_or_default(),
                "num_pedidos": r.get::<i64, _>("num_pedidos"),
            })
        })
        .collect();
    let tmpl = st.tpl.get_template("ventas/clientes.html").map_err(anyhow::Error::from)?;
    let html = tmpl.render(minijinja::context!(
        app_name => "Koux Flexible",
        username => sess.username,
        q => q,
        clientes => clientes,
    )).map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

#[derive(Deserialize)]
struct ClienteForm {
    nombre: String,
    telefono: Option<String>,
    email: Option<String>,
    direccion: Option<String>,
    es_mayorista: Option<String>,
}

async fn ui_ventas_clientes_post(
    State(st): State<AppState>,
    axum::Form(f): axum::Form<ClienteForm>,
) -> Result<axum::response::Redirect, ApiError> {
    koux_db::ventas_crear_cliente(
        &st.pool,
        &f.nombre,
        f.telefono.as_deref().unwrap_or(""),
        f.email.as_deref().unwrap_or(""),
        f.direccion.as_deref().unwrap_or(""),
        f.es_mayorista.is_some(),
    )
    .await?;
    Ok(axum::response::Redirect::to("/ventas/clientes"))
}


async fn ui_ventas_mayoristas(State(st): State<AppState>) -> Result<Html<String>, ApiError> {
    let rep = koux_db::ventas_remitos_mayoristas(&st.pool, 20).await?;
    let remitos: Vec<serde_json::Value> = rep
        .remitos
        .iter()
        .map(|r| {
            serde_json::json!({
                "remito_id": r.remito_id,
                "cliente": r.cliente,
                "cantidad_prendas": r.cantidad_prendas,
                "monto_mercaderia_ars": r.monto_mercaderia_ars.to_string(),
            })
        })
        .collect();
    let tmpl = st
        .tpl
        .get_template("ventas/mayoristas.html")
        .map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            total_remitos => rep.total_remitos,
            remitos => remitos,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}


async fn ui_ml_reclamos(State(st): State<AppState>) -> Result<Html<String>, ApiError> {
    let rep = koux_db::ml_reclamos_y_preguntas(&st.pool, 20, true).await?;
    let reclamos: Vec<serde_json::Value> = rep
        .reclamos
        .iter()
        .map(|c| {
            serde_json::json!({
                "ml_claim_id": c.ml_claim_id,
                "ml_order_id": c.ml_order_id,
                "pedido_id": c.pedido_id,
                "cliente_nombre": c.cliente_nombre,
                "modelo_linkeado": c.modelo_linkeado,
                "talle_ml": c.talle_ml,
                "conv_id": c.conv_id,
                "ultimo_mensaje": c.ultimo_mensaje,
                "msg_count": c.msg_count,
                "claim_type": c.claim_type,
                "status": c.status,
            })
        })
        .collect();
    let preguntas: Vec<serde_json::Value> = rep
        .preguntas
        .iter()
        .map(|q| {
            serde_json::json!({
                "id": q.id,
                "ml_question_id": q.ml_question_id,
                "ml_item_id": q.ml_item_id,
                "ml_item_title": q.ml_item_title,
                "status": q.status,
            })
        })
        .collect();
    let tmpl = st
        .tpl
        .get_template("ventas/ml_reclamos.html")
        .map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            total_reclamos => rep.total_reclamos,
            total_preguntas => rep.total_preguntas,
            reclamos => reclamos,
            preguntas => preguntas,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

async fn ui_ml_pendientes(State(st): State<AppState>) -> Result<Html<String>, ApiError> {
    let rep = koux_db::ml_items_pendientes_vinculo(&st.pool, 100).await?;
    let mod_rows = sqlx::query(
        "SELECT id, CONCAT(nombre, ' T:', talle, ' ', color) AS nombre FROM produccion_modelo WHERE is_deleted = 0 ORDER BY nombre ASC, talle ASC LIMIT 500",
    )
    .fetch_all(&st.pool)
    .await?;
    let modelos: Vec<serde_json::Value> = mod_rows
        .iter()
        .map(|r| serde_json::json!({
            "id": sqlx::Row::get::<i64, _>(r, "id"),
            "nombre": sqlx::Row::get::<String, _>(r, "nombre"),
        }))
        .collect();
    let tmpl = st.tpl.get_template("ventas/ml_pendientes.html").map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            total_pendientes => rep.total_pendientes,
            items => rep.items,
            modelos => modelos,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

#[derive(Deserialize)]
struct VincularPendingForm {
    pending_id: i64,
    modelo_id: i64,
    listing_type_id: Option<String>,
}

async fn ui_ml_pendientes_vincular_post(
    State(st): State<AppState>,
    axum::Form(f): axum::Form<VincularPendingForm>,
) -> Result<Html<String>, ApiError> {
    let ml_item_id = koux_db::ml_vincular_pending_item(
        &st.pool,
        f.pending_id,
        f.modelo_id,
        f.listing_type_id.as_deref().unwrap_or("gold_special"),
    )
    .await?;
    Ok(Html(format!(
        "<span class=\"text-emerald-600 font-semibold\">Item {ml_item_id} vinculado al Modelo #{}.</span>",
        f.modelo_id
    )))
}

async fn ui_ml_pendientes_descartar_post(
    State(st): State<AppState>,
    Query(q): Query<IdQuery>,
) -> Result<Html<String>, ApiError> {
    koux_db::ml_descartar_pending_item(&st.pool, q.id).await?;
    Ok(Html(String::new()))
}

#[derive(Deserialize)]
struct ResponderPreguntaForm {
    question_id: i64,
    answer_text: String,
}

async fn ui_ml_preguntas_responder_post(
    State(st): State<AppState>,
    axum::Form(f): axum::Form<ResponderPreguntaForm>,
) -> Result<Html<String>, ApiError> {
    let mut live_note = String::new();
    if let Ok((ml_url, ml_key, ml_sec)) = koux_db::get_ml_pull_credentials(&st.pool).await {
        if !ml_url.trim().is_empty() && !ml_key.trim().is_empty() && !ml_sec.trim().is_empty() {
            if let Ok(client) = koux_integrations::MlProxyClient::new(ml_url, ml_key, ml_sec) {
                if let Ok(ml_qid) = sqlx::query_scalar::<_, String>(
                    "SELECT ml_question_id FROM ventas_mlquestion WHERE id = ?",
                )
                .bind(f.question_id)
                .fetch_optional(&st.pool)
                .await
                {
                    if let Some(qid_str) = ml_qid {
                        match client.reply_question(&qid_str, &f.answer_text).await {
                            Ok(_) => live_note = " (enviada a ML)".to_string(),
                            Err(e) => live_note = format!(" (error ML: {e})"),
                        }
                    }
                }
            }
        }
    }
    koux_db::ml_responder_pregunta_local(&st.pool, f.question_id, &f.answer_text).await?;
    Ok(Html(format!(
        "<span class=\"text-emerald-600 font-semibold\">Pregunta #{} respondida{live_note}.</span>",
        f.question_id
    )))
}


async fn ui_ml_precios(
    State(st): State<AppState>,
    Query(params): Query<std::collections::HashMap<String, String>>,
) -> Result<Html<String>, ApiError> {
    let q = params.get("q").map(|s| s.trim()).unwrap_or("").to_string();
    let q_low = q.to_lowercase();
    let page: usize = params
        .get("page")
        .and_then(|s| s.trim().parse::<usize>().ok())
        .unwrap_or(1)
        .max(1);
    let per_page = 25usize;

    let rep = koux_db::ml_publicaciones_y_precios(&st.pool, 500).await?;
    let filtered: Vec<serde_json::Value> = rep
        .vinculos
        .iter()
        .filter(|v| {
            q_low.is_empty()
                || v.ml_item_id.to_lowercase().contains(&q_low)
                || v.modelo.to_lowercase().contains(&q_low)
        })
        .map(|v| {
            serde_json::json!({
                "ml_item_id": v.ml_item_id,
                "modelo": v.modelo,
                "precio_ml_calculado_ars": v.precio_ml_calculado_ars.to_string(),
                "ganancia_neta_estimada_ars": v.ganancia_neta_estimada_ars.to_string(),
                "margen_neto_ml_pct": v.margen_neto_ml_pct.to_string(),
            })
        })
        .collect();
    let total_filtered = filtered.len();
    let total_pages = total_filtered.div_ceil(per_page).max(1);
    let page = page.min(total_pages);
    let start = (page - 1) * per_page;
    let end = (start + per_page).min(total_filtered);
    let vinculos = filtered[start..end].to_vec();

    let tmpl = st
        .tpl
        .get_template("ventas/ml_precios.html")
        .map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            total_vinculos => rep.total_vinculos,
            total_filtered => total_filtered,
            page => page,
            total_pages => total_pages,
            has_prev => page > 1,
            has_next => page < total_pages,
            q => q,
            vinculos => vinculos,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}


async fn ui_costos_equilibrio(
    State(st): State<AppState>,
    Query(q): Query<OptionalPeriodoQuery>,
) -> Result<Html<String>, ApiError> {
    let per = q
        .periodo
        .unwrap_or_else(|| chrono::Local::now().format("%Y-%m").to_string());
    let rep = koux_db::costos_punto_equilibrio(&st.pool, &per).await?;
    let tmpl = st
        .tpl
        .get_template("produccion/costos_equilibrio.html")
        .map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            periodo => rep.periodo,
            costos_fijos_mensuales_ars => rep.costos_fijos_mensuales_ars.to_string(),
            ticket_promedio_referencia_ars => rep.ticket_promedio_referencia_ars.to_string(),
            pedidos_minimos_al_mes => rep.pedidos_minimos_al_mes,
            facturacion_minima_equilibrio_ars => rep.facturacion_minima_equilibrio_ars.to_string(),
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}


async fn ui_fiscal_posicion_iva(
    State(st): State<AppState>,
    Query(q): Query<OptionalPeriodoQuery>,
) -> Result<Html<String>, ApiError> {
    let per = q
        .periodo
        .unwrap_or_else(|| chrono::Local::now().format("%Y-%m").to_string());
    let rep = koux_db::get_posicion_iva(&st.pool, &per).await?;
    let tmpl = st
        .tpl
        .get_template("fiscal/posicion_iva.html")
        .map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            periodo => rep.periodo,
            debito_fiscal => rep.debito_fiscal.to_string(),
            credito_fiscal => rep.credito_fiscal.to_string(),
            retenciones_iva => rep.retenciones_iva.to_string(),
            saldo_iva => rep.saldo_iva.to_string(),
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}


async fn ui_fiscal_sifere(
    State(st): State<AppState>,
    Query(q): Query<OptionalPeriodoQuery>,
) -> Result<Html<String>, ApiError> {
    use chrono::Datelike;
    let now = chrono::Local::now().date_naive();
    let default_per = if now.month() == 1 {
        format!("{}-12", now.year() - 1)
    } else {
        format!("{}-{:02}", now.year(), now.month() - 1)
    };
    let per = q.periodo.filter(|s| !s.trim().is_empty()).unwrap_or(default_per);
    let rep = koux_db::get_prorrateo_iibb(&st.pool, &per).await?;
    let total_pagos_cuenta: Decimal = rep.jurisdicciones.iter().map(|j| j.pagos_cuenta).sum();
    let total_saldo: Decimal = rep.jurisdicciones.iter().map(|j| j.saldo).sum();
    let sum_ingresos_jur: Decimal = rep.jurisdicciones.iter().map(|j| j.ingresos).sum();
    let sin_jurisdiccion = (rep.ingresos_total - sum_ingresos_jur).max(Decimal::ZERO);
    let jur_list: Vec<serde_json::Value> = rep
        .jurisdicciones
        .iter()
        .map(|j| {
            serde_json::json!({
                "jurisdiccion": { "codigo": j.codigo, "nombre": j.nombre },
                "coeficiente": j.coeficiente.to_string().parse::<f64>().unwrap_or(0.0),
                "ingresos": j.ingresos.to_string().parse::<f64>().unwrap_or(0.0),
                "base_imponible": j.base_imponible.to_string().parse::<f64>().unwrap_or(0.0),
                "alicuota": j.alicuota.to_string().parse::<f64>().unwrap_or(0.0),
                "impuesto": j.impuesto.to_string().parse::<f64>().unwrap_or(0.0),
                "pagos_cuenta": j.pagos_cuenta.to_string().parse::<f64>().unwrap_or(0.0),
                "saldo": j.saldo.to_string().parse::<f64>().unwrap_or(0.0),
            })
        })
        .collect();
    let tmpl = st.tpl.get_template("fiscal/sifere.html").map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            periodo => per,
            prorrateo => serde_json::json!({
                "nro_inscripcion_cm": "",
                "ingresos_total": rep.ingresos_total.to_string().parse::<f64>().unwrap_or(0.0),
                "sin_jurisdiccion": sin_jurisdiccion.to_string().parse::<f64>().unwrap_or(0.0),
                "total_impuesto": rep.total_impuesto.to_string().parse::<f64>().unwrap_or(0.0),
                "total_pagos_cuenta": total_pagos_cuenta.to_string().parse::<f64>().unwrap_or(0.0),
                "total_saldo": total_saldo.to_string().parse::<f64>().unwrap_or(0.0),
                "jurisdicciones": jur_list,
            }),
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}


async fn ui_fiscal_vencimientos(
    State(st): State<AppState>,
    Query(q): Query<std::collections::HashMap<String, String>>,
) -> Result<Html<String>, ApiError> {
    use sqlx::Row;
    let meses: i32 = q.get("meses").and_then(|s| s.parse().ok()).unwrap_or(4).clamp(1, 12);
    let meses_prev = (meses - 1).max(1);
    let meses_next = (meses + 1).min(12);
    let now = chrono::Local::now().date_naive();
    let per = q
        .get("periodo")
        .cloned()
        .unwrap_or_else(|| now.format("%Y-%m").to_string());

    let mut all_v = Vec::new();
    for offset in -1..meses {
        let total_m = (now.year() * 12 + (now.month() as i32 - 1)) + offset;
        let y = total_m.div_euclid(12);
        let m = total_m.rem_euclid(12) + 1;
        let p = format!("{:04}-{:02}", y, m);
        if let Ok(rep) = koux_db::get_vencimientos(&st.pool, &p).await {
            for v in rep {
                if v.fecha_vto >= now - chrono::Duration::days(30) {
                    all_v.push((p.clone(), v));
                }
            }
        }
    }

    let mut count_vencidos = 0_i64;
    let mut count_proximos = 0_i64;
    let mut count_pendientes = 0_i64;
    let mut groups: std::collections::BTreeMap<String, (String, Vec<serde_json::Value>)> = std::collections::BTreeMap::new();
    let month_names = ["", "Enero", "Febrero", "Marzo", "Abril", "Mayo", "Junio", "Julio", "Agosto", "Septiembre", "Octubre", "Noviembre", "Diciembre"];

    for (pf, v) in all_v {
        let estado = if v.dias_restantes < 0 {
            count_vencidos += 1;
            "vencido"
        } else if v.dias_restantes <= 5 {
            count_proximos += 1;
            "proximo"
        } else {
            count_pendientes += 1;
            "pendiente"
        };
        let lower = v.nombre.to_lowercase();
        let icono = if lower.contains("iva") {
            "fas fa-file-invoice-dollar"
        } else if lower.contains("iibb") || lower.contains("sifere") || lower.contains("agip") || lower.contains("arba") {
            "fas fa-map"
        } else {
            "fas fa-calendar-check"
        };
        let formulario = if lower.contains("caba") || lower.contains("agip") {
            "VyP Web AGIP"
        } else if lower.contains("arba") || lower.contains("bs.as") || lower.contains("pba") {
            "DDJJ Web ARBA"
        } else if lower.contains("monotributo") {
            "VEP / débito automático"
        } else {
            "ARCA / SIFERE"
        };
        let url_accion = if lower.contains("iibb") || lower.contains("sifere") || lower.contains("agip") || lower.contains("arba") {
            Some(format!("/fiscal/sifere?periodo={}", pf))
        } else if lower.contains("iva") {
            Some(format!("/fiscal/libro-iva?periodo={}", pf))
        } else {
            None
        };
        let ym = v.fecha_vto.format("%Y-%m").to_string();
        let m_idx = v.fecha_vto.month() as usize;
        let grouper_lbl = format!("{} {}", month_names.get(m_idx).copied().unwrap_or(""), v.fecha_vto.year());
        groups
            .entry(ym)
            .or_insert_with(|| (grouper_lbl, Vec::new()))
            .1
            .push(serde_json::json!({
                "nombre": v.nombre,
                "periodo_fiscal": pf,
                "formulario": formulario,
                "fecha_vto": v.fecha_vto.format("%d/%m/%Y").to_string(),
                "dias_restantes": v.dias_restantes,
                "dias_abs": v.dias_restantes.abs(),
                "estado": estado,
                "icono": icono,
                "url_accion": url_accion,
            }));
    }

    let meses_agrupados: Vec<serde_json::Value> = groups
        .into_iter()
        .map(|(_, (lbl, items))| serde_json::json!({ "grouper": lbl, "items": items }))
        .collect();

    let cfg_row = sqlx::query(
        "SELECT COALESCE(cuit, '') AS cuit, es_monotributo, COALESCE(nro_inscripcion_cm, '') AS cm FROM fiscal_configuracionfiscal LIMIT 1",
    )
    .fetch_optional(&st.pool)
    .await
    .ok()
    .flatten();
    let (cuit, es_mono, cm) = cfg_row
        .map(|r| {
            (
                r.try_get::<String, _>("cuit").unwrap_or_default(),
                r.try_get::<i8, _>("es_monotributo").unwrap_or(1) != 0,
                r.try_get::<String, _>("cm").unwrap_or_default(),
            )
        })
        .unwrap_or_else(|| (String::new(), true, String::new()));
    let ultimo_digito = cuit.chars().last().map(|c| c.to_string()).unwrap_or_else(|| "0".into());

    let tmpl = st
        .tpl
        .get_template("fiscal/vencimientos.html")
        .map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            periodo => per,
            meses => meses,
            meses_prev => meses_prev,
            meses_next => meses_next,
            count_vencidos => count_vencidos,
            count_proximos => count_proximos,
            count_pendientes => count_pendientes,
            meses_agrupados => meses_agrupados,
            config => serde_json::json!({
                "cuit": cuit,
                "es_monotributo": es_mono,
                "nro_inscripcion_cm": cm,
            }),
            ultimo_digito => ultimo_digito,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

#[derive(Deserialize)]
struct IdQuery {
    id: i64,
}

#[derive(Deserialize)]
struct ComprobantePdfQuery {
    id: i64,
    format: Option<String>,
}

async fn compile_typst_to_pdf_bytes(typ: &str) -> Result<Vec<u8>, ApiError> {
    let tmp_dir = std::env::temp_dir();
    let pid = std::process::id();
    let ts = chrono::Utc::now().timestamp_nanos_opt().unwrap_or(0);
    let typ_path = tmp_dir.join(format!("koux_doc_{pid}_{ts}.typ"));
    let pdf_path = tmp_dir.join(format!("koux_doc_{pid}_{ts}.pdf"));
    tokio::fs::write(&typ_path, typ).await?;
    let out = tokio::process::Command::new("typst")
        .arg("compile")
        .arg(&typ_path)
        .arg(&pdf_path)
        .output()
        .await
        .context("Error ejecutando binario typst")?;
    let _ = tokio::fs::remove_file(&typ_path).await;
    if !out.status.success() {
        let _ = tokio::fs::remove_file(&pdf_path).await;
        return Err(ApiError(anyhow::anyhow!(
            "typst compile falló: {}",
            String::from_utf8_lossy(&out.stderr)
        )));
    }
    let pdf_bytes = tokio::fs::read(&pdf_path).await?;
    let _ = tokio::fs::remove_file(&pdf_path).await;
    Ok(pdf_bytes)
}

async fn api_fiscal_comprobante_pdf(
    State(st): State<AppState>,
    Query(q): Query<ComprobantePdfQuery>,
) -> Result<impl IntoResponse, ApiError> {
    let comp = koux_db::fiscal_get_comprobante_venta(&st.pool, q.id)
        .await?
        .ok_or_else(|| ApiError(anyhow::anyhow!("Comprobante #{} no encontrado", q.id)))?;
    let cfg = sqlx::query("SELECT razon_social, cuit FROM fiscal_configuracionfiscal LIMIT 1")
        .fetch_optional(&st.pool)
        .await?;
    let (emisor_razon, emisor_cuit) = match cfg {
        Some(r) => (
            sqlx::Row::get::<String, _>(&r, "razon_social"),
            sqlx::Row::get::<String, _>(&r, "cuit"),
        ),
        None => ("Koux Flexible".to_string(), "00000000000".to_string()),
    };
    let typ = koux_core::pdf::render_factura_typst(&koux_core::pdf::FacturaPdfData {
        emisor_razon_social: emisor_razon,
        emisor_cuit,
        tipo_comprobante: comp.tipo_label,
        punto_venta: comp.punto_venta,
        numero: comp.numero,
        fecha_emision: comp.fecha_emision,
        receptor_nombre: comp.razon_social_receptor,
        receptor_doc: comp.nro_doc_receptor,
        total_ars: comp.total,
        cae: if comp.cae.is_empty() { None } else { Some(comp.cae) },
    });
    if q.format.as_deref() == Some("typst") {
        return Ok((
            [(axum::http::header::CONTENT_TYPE, "text/plain; charset=utf-8")],
            typ.into_bytes(),
        ));
    }
    let pdf_bytes = compile_typst_to_pdf_bytes(&typ).await?;
    Ok((
        [(axum::http::header::CONTENT_TYPE, "application/pdf")],
        pdf_bytes,
    ))
}

#[derive(Deserialize)]
struct VentasFiscalQuery {
    periodo: Option<String>,
    tipo: Option<String>,
    q: Option<String>,
    pendientes: Option<String>,
}

async fn ui_fiscal_comprobantes_venta(
    State(st): State<AppState>,
    Query(q): Query<VentasFiscalQuery>,
) -> Result<Html<String>, ApiError> {
    let periodo = q.periodo.unwrap_or_default();
    let tipo_str = q.tipo.unwrap_or_default();
    let tipo_num = tipo_str.trim().parse::<i32>().ok();
    let term = q.q.unwrap_or_default();
    let resultado = q.pendientes.clone().unwrap_or_default();
    let rows = koux_db::fiscal_listar_comprobantes_venta(
        &st.pool,
        if periodo.trim().is_empty() { None } else { Some(&periodo) },
        tipo_num,
        Some(&term),
        false,
    )
    .await?;
    let total_facturado: f64 = rows
        .iter()
        .filter(|r| !r.anulado && !r.cae.is_empty())
        .map(|r| r.total.to_string().parse::<f64>().unwrap_or(0.0))
        .sum();
    let total_iva: f64 = rows
        .iter()
        .filter(|r| !r.anulado && !r.cae.is_empty())
        .map(|r| r.iva_total.to_string().parse::<f64>().unwrap_or(0.0))
        .sum();
    let comprobantes: Vec<serde_json::Value> = rows
        .iter()
        .map(|c| {
            let res_str = if !c.cae.is_empty() { "A" } else { "P" };
            let ped_val = c.pedido_id.map(|pid| serde_json::json!({"pk": pid}));
            let fecha_fmt = chrono::NaiveDate::parse_from_str(&c.fecha_emision, "%Y-%m-%d")
                .map(|d| d.format("%d/%m/%Y").to_string())
                .unwrap_or_else(|_| c.fecha_emision.clone());
            serde_json::json!({
                "pk": c.id,
                "label": format!("{} {:05}-{:08}", c.tipo_label, c.punto_venta, c.numero),
                "tipo": c.tipo,
                "fecha_emision": fecha_fmt,
                "pedido": ped_val,
                "razon_social_receptor": c.razon_social_receptor,
                "nro_doc_receptor": c.nro_doc_receptor,
                "neto_gravado": c.neto_gravado.to_string().parse::<f64>().unwrap_or(0.0),
                "total_iva": c.iva_total.to_string().parse::<f64>().unwrap_or(0.0),
                "total": c.total.to_string().parse::<f64>().unwrap_or(0.0),
                "cae": c.cae,
                "resultado": res_str,
                "anulado": c.anulado,
            })
        })
        .collect();
    let tmpl = st.tpl.get_template("fiscal/comprobantes_venta.html").map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            comprobantes => comprobantes,
            totales => serde_json::json!({ "total": total_facturado, "total_iva": total_iva }),
            filtro_resultado => resultado,
            filtro_tipo => tipo_str,
            filtro_q => term,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

#[derive(Deserialize)]
struct OptionalPedidoQuery {
    pedido_id: Option<i64>,
}

async fn ui_fiscal_facturar_manual(
    State(st): State<AppState>,
    Query(q): Query<OptionalPedidoQuery>,
) -> Result<Html<String>, ApiError> {
    use sqlx::Row;
    let cfg_row = sqlx::query(
        "SELECT COALESCE(cuit, '') AS cuit, COALESCE(razon_social, '') AS razon_social, \
         COALESCE(condicion_iva, 'MONO') AS condicion_iva, \
         CAST(COALESCE(punto_venta_default, 1) AS SIGNED) AS pv, homologacion \
         FROM fiscal_configuracionfiscal LIMIT 1",
    )
    .fetch_optional(&st.pool)
    .await
    .ok()
    .flatten();
    let config = cfg_row
        .map(|r| {
            let ci = r.try_get::<String, _>("condicion_iva").unwrap_or_else(|_| "MONO".into());
            let ci_disp = if ci == "RI" { "Responsable Inscripto" } else { "Monotributo" };
            serde_json::json!({
                "cuit": r.try_get::<String, _>("cuit").unwrap_or_default(),
                "razon_social": r.try_get::<String, _>("razon_social").unwrap_or_default(),
                "condicion_iva_display": ci_disp,
                "punto_venta_default": r.try_get::<i64, _>("pv").unwrap_or(1),
                "homologacion": r.try_get::<i8, _>("homologacion").unwrap_or(1) != 0,
            })
        })
        .unwrap_or_else(|| serde_json::json!({
            "cuit": "", "razon_social": "Koux", "condicion_iva_display": "Monotributo",
            "punto_venta_default": 1, "homologacion": true,
        }));

    let alic_rows = sqlx::query(
        "SELECT CAST(porcentaje AS DOUBLE) AS pct, COALESCE(descripcion, '') AS descripcion \
         FROM fiscal_alicuotaiva ORDER BY porcentaje DESC",
    )
    .fetch_all(&st.pool)
    .await
    .unwrap_or_default();
    let alicuotas: Vec<serde_json::Value> = alic_rows
        .into_iter()
        .map(|r| {
            serde_json::json!({
                "porcentaje": r.try_get::<f64, _>("pct").unwrap_or(21.0),
                "descripcion": r.try_get::<String, _>("descripcion").unwrap_or_default(),
            })
        })
        .collect();

    let j_rows = sqlx::query(
        "SELECT id, codigo, nombre FROM fiscal_jurisdiccion WHERE activa = 1 ORDER BY codigo ASC",
    )
    .fetch_all(&st.pool)
    .await
    .unwrap_or_default();
    let jurisdicciones: Vec<serde_json::Value> = j_rows
        .into_iter()
        .map(|r| {
            serde_json::json!({
                "pk": r.get::<i64, _>("id"),
                "codigo": r.try_get::<u16, _>("codigo").unwrap_or(0),
                "nombre": r.try_get::<String, _>("nombre").unwrap_or_default(),
            })
        })
        .collect();

    let tmpl = st.tpl.get_template("fiscal/facturar_manual.html").map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            pedido_id => q.pedido_id.map(|id| id.to_string()).unwrap_or_default(),
            config => config,
            alicuotas => alicuotas,
            jurisdicciones => jurisdicciones,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

#[derive(Deserialize)]
struct FacturarManualForm {
    pedido_id: Option<String>,
    condicion_iva: Option<String>,
    nro_doc: Option<String>,
    razon_social: Option<String>,
    total: Option<String>,
    confirmar_emision_real: Option<String>,
    wsaa_url: Option<String>,
    wsfe_url: Option<String>,
}

async fn arca_get_wsaa_creds(
    pool: &sqlx::MySqlPool,
    arca: &koux_integrations::ArcaClient,
    cfg: &koux_db::ArcaConfigCert,
) -> Result<(String, String, bool), ApiError> {
    let servicio = if cfg.homologacion { "wsfe_homo" } else { "wsfe" };
    if let Some(cached) = koux_db::fiscal_get_cached_wsaa_token(pool, servicio).await? {
        return Ok((cached.token, cached.sign, true));
    }
    if cfg.cert_pem.trim().is_empty() || cfg.key_pem.trim().is_empty() {
        return Err(ApiError(anyhow::anyhow!("Faltan cert_pem / key_pem en ConfiguracionFiscal")));
    }
    let tmp = std::env::temp_dir();
    let pid = std::process::id();
    let ts = chrono::Utc::now().timestamp_nanos_opt().unwrap_or(0);
    let cert_path = tmp.join(format!("koux_cert_{pid}_{ts}.pem"));
    let key_path = tmp.join(format!("koux_key_{pid}_{ts}.pem"));
    tokio::fs::write(&cert_path, &cfg.cert_pem).await?;
    tokio::fs::write(&key_path, &cfg.key_pem).await?;
    let now = chrono::Utc::now();
    let ltr = koux_core::arca::build_login_ticket_request("wsfe", now.timestamp() as u64, now);
    let cms_res = koux_core::arca::sign_ltr_cms_openssl(
        &ltr,
        cert_path.to_str().unwrap_or(""),
        key_path.to_str().unwrap_or(""),
    );
    let _ = tokio::fs::remove_file(&cert_path).await;
    let _ = tokio::fs::remove_file(&key_path).await;
    let cms_b64 = cms_res.map_err(anyhow::Error::msg)?;
    let wsaa_xml = arca
        .post_wsaa_soap(&koux_core::arca::build_wsaa_login_cms_soap(&cms_b64))
        .await?;
    let creds = koux_core::arca::parse_wsaa_credentials(&wsaa_xml).map_err(anyhow::Error::msg)?;
    let expira = creds
        .expiration_time
        .as_deref()
        .and_then(|s| chrono::DateTime::parse_from_rfc3339(s).ok())
        .map(|d| d.naive_utc())
        .unwrap_or_else(|| (now + chrono::Duration::hours(11)).naive_utc());
    let _ = koux_db::fiscal_save_wsaa_token(pool, servicio, &creds.token, &creds.sign, expira).await;
    Ok((creds.token, creds.sign, false))
}

#[derive(Deserialize)]
struct ArcaTestQuery {
    cbte_tipo: Option<i32>,
    wsaa_url: Option<String>,
    wsfe_url: Option<String>,
}

fn build_arca_client_for_request(
    homologacion: bool,
    wsaa_override: Option<&str>,
    wsfe_override: Option<&str>,
) -> Result<koux_integrations::ArcaClient, ApiError> {
    if let (Some(wa), Some(wf)) = (wsaa_override, wsfe_override) {
        if (wa.starts_with("http://127.0.0.1") || wa.starts_with("http://localhost"))
            && (wf.starts_with("http://127.0.0.1") || wf.starts_with("http://localhost"))
        {
            return Ok(koux_integrations::ArcaClient::with_endpoints(wa, wf)?);
        }
    }
    Ok(koux_integrations::ArcaClient::new(homologacion)?)
}

async fn ui_fiscal_test_conexion(
    State(st): State<AppState>,
    Query(q): Query<ArcaTestQuery>,
) -> Result<impl IntoResponse, ApiError> {
    let cfg = koux_db::fiscal_get_arca_config(&st.pool).await?;
    let arca = build_arca_client_for_request(
        cfg.homologacion,
        q.wsaa_url.as_deref(),
        q.wsfe_url.as_deref(),
    )?;
    let (token, sign, from_cache) = arca_get_wsaa_creds(&st.pool, &arca, &cfg).await?;
    let cbte_tipo = q.cbte_tipo.unwrap_or(11);
    let soap = koux_core::arca::build_fe_comp_ultimo_autorizado_soap(
        &token,
        &sign,
        &cfg.cuit,
        cfg.punto_venta,
        cbte_tipo,
    );
    let xml = arca.post_wsfe_soap("FECompUltimoAutorizado", &soap).await?;
    let cbte_nro = koux_core::arca::extract_xml_tag(&xml, "CbteNro").unwrap_or("0");
    Ok(Json(serde_json::json!({
        "ok": true,
        "homologacion": cfg.homologacion,
        "from_cache": from_cache,
        "cuit": cfg.cuit,
        "punto_venta": cfg.punto_venta,
        "cbte_tipo": cbte_tipo,
        "ultimo_autorizado": cbte_nro,
    })))
}

async fn ui_fiscal_facturar_manual_emitir(
    State(st): State<AppState>,
    axum::Extension(sess): axum::Extension<AuthSession>,
    axum::Form(f): axum::Form<FacturarManualForm>,
) -> Result<Html<String>, ApiError> {
    let pid_opt = f.pedido_id.as_deref().and_then(|s| s.trim().parse::<i64>().ok());
    if f.confirmar_emision_real.as_deref() != Some("1") {
        if let Some(pid) = pid_opt {
            let prev = koux_db::fiscal_emitir_factura_asistida_preview(
                &st.pool,
                pid,
                f.condicion_iva.as_deref(),
                f.nro_doc.as_deref(),
                f.razon_social.as_deref(),
            )
            .await?;
            return Ok(Html(format!(
                "<div class=\"alert alert-success text-xs\"><span>PREVIEW #{}: {} | Receptor: {} ({}) | Total: ${} | Modo simulación seguro (sin envío ARCA).</span></div>",
                pid,
                prev.comprobante_a_emitir.tipo,
                prev.receptor.nombre,
                prev.receptor.nro_documento,
                prev.comprobante_a_emitir.total_a_facturar_ars
            )));
        }
        let total = parse_dec_opt(f.total.as_deref());
        let cond = f.condicion_iva.unwrap_or_else(|| "CF".to_string());
        let raz = f.razon_social.unwrap_or_else(|| "Consumidor Final".to_string());
        let doc = f.nro_doc.unwrap_or_else(|| "0".to_string());
        return Ok(Html(format!(
            "<div class=\"alert alert-success text-xs\"><span>PREVIEW Manual: Receptor {} ({}, {}) | Total: ${} | Modo simulación seguro (sin envío ARCA).</span></div>",
            raz, doc, cond, total
        )));
    }

    // Emisión real en ARCA (solo con confirmar_emision_real == "1")
    let cfg = koux_db::fiscal_get_arca_config(&st.pool).await?;
    let arca = build_arca_client_for_request(
        cfg.homologacion,
        f.wsaa_url.as_deref(),
        f.wsfe_url.as_deref(),
    )?;
    let (token, sign, _) = arca_get_wsaa_creds(&st.pool, &arca, &cfg).await?;

    let (cbte_tipo, doc_tipo, doc_nro, raz, cond_iva, total_dec) = if let Some(pid) = pid_opt {
        let prev = koux_db::fiscal_emitir_factura_asistida_preview(
            &st.pool,
            pid,
            f.condicion_iva.as_deref(),
            f.nro_doc.as_deref(),
            f.razon_social.as_deref(),
        )
        .await?;
        let ct = if prev.comprobante_a_emitir.tipo.contains("C") {
            11
        } else if prev.comprobante_a_emitir.tipo.contains("A") {
            1
        } else {
            6
        };
        let dt = if prev.receptor.nro_documento.len() == 11 { 80 } else if prev.receptor.nro_documento == "0" { 99 } else { 96 };
        (
            ct,
            dt,
            prev.receptor.nro_documento,
            prev.receptor.nombre,
            prev.receptor.condicion_iva,
            prev.comprobante_a_emitir.total_a_facturar_ars,
        )
    } else {
        let total = parse_dec_opt(f.total.as_deref());
        let cond = f.condicion_iva.unwrap_or_else(|| "CF".to_string());
        let raz = f.razon_social.unwrap_or_else(|| "Consumidor Final".to_string());
        let doc = f.nro_doc.unwrap_or_else(|| "0".to_string());
        let ct = if cfg.condicion_iva == "MONO" { 11 } else if cond == "RI" { 1 } else { 6 };
        let dt = if doc.len() == 11 { 80 } else if doc == "0" { 99 } else { 96 };
        (ct, dt, doc, raz, cond, total)
    };

    let ult_xml = arca
        .post_wsfe_soap(
            "FECompUltimoAutorizado",
            &koux_core::arca::build_fe_comp_ultimo_autorizado_soap(
                &token,
                &sign,
                &cfg.cuit,
                cfg.punto_venta,
                cbte_tipo,
            ),
        )
        .await?;
    let ult_nro: u64 = koux_core::arca::extract_xml_tag(&ult_xml, "CbteNro")
        .and_then(|s| s.parse().ok())
        .unwrap_or(0);
    let next_nro = ult_nro + 1;
    let fch_ymd = chrono::Local::now().format("%Y%m%d").to_string();
    let fch_iso = chrono::Local::now().format("%Y-%m-%d").to_string();
    let total_str = total_dec.round_dp(2).to_string();
    let cond_id = match cond_iva.as_str() {
        "RI" => 1,
        "EX" => 4,
        "MT" => 6,
        _ => 5,
    };
    let cae_req = koux_core::arca::FeCaeRequest {
        token: &token,
        sign: &sign,
        cuit: &cfg.cuit,
        punto_venta: cfg.punto_venta,
        cbte_tipo,
        cbte_nro: next_nro,
        concepto: 1,
        doc_tipo,
        doc_nro: &doc_nro,
        cbte_fch_yyyymmdd: &fch_ymd,
        imp_total: &total_str,
        imp_neto: &total_str,
        imp_iva: "0.00",
        condicion_iva_receptor: cond_id,
    };
    let cae_xml = arca
        .post_wsfe_soap("FECAESolicitar", &koux_core::arca::build_fe_cae_solicitar_soap(&cae_req))
        .await?;
    let parsed = koux_core::arca::parse_fe_cae_response(&cae_xml);
    let cae = parsed.cae.ok_or_else(|| {
        ApiError(anyhow::anyhow!(
            "ARCA rechazó emisión (resultado={}): {:?}",
            parsed.resultado,
            parsed.error_msg
        ))
    })?;
    let cae_vto_iso = parsed.cae_fch_vto.as_deref().and_then(|s| {
        if s.len() == 8 {
            Some(format!("{}-{}-{}", &s[0..4], &s[4..6], &s[6..8]))
        } else {
            None
        }
    });
    let cid = koux_db::fiscal_registrar_comprobante_venta_cae(
        &st.pool,
        cbte_tipo,
        cfg.punto_venta,
        next_nro,
        &fch_iso,
        doc_tipo,
        &doc_nro,
        &raz,
        &cond_iva,
        total_dec,
        Decimal::ZERO,
        total_dec,
        &cae,
        cae_vto_iso.as_deref(),
        "A",
        pid_opt,
        Some(sess.user_id),
    )
    .await?;
    Ok(Html(format!(
        "<div class=\"alert alert-success text-xs\"><span>Comprobante #{cid} autorizado en ARCA — CAE: <strong>{cae}</strong> (<a href=\"/api/fiscal/comprobante-pdf?id={cid}\" target=\"_blank\" class=\"underline\">Ver PDF</a>)</span></div>"
    )))
}

async fn ui_fiscal_nota_credito(
    State(st): State<AppState>,
    axum::extract::Path(id): axum::extract::Path<i64>,
) -> Result<Html<String>, ApiError> {
    let comp = koux_db::fiscal_get_comprobante_venta(&st.pool, id)
        .await?
        .ok_or_else(|| ApiError(anyhow::anyhow!("Comprobante #{} no encontrado", id)))?;
    let tmpl = st.tpl.get_template("fiscal/nota_credito.html").map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            comp => serde_json::json!({
                "id": comp.id,
                "tipo_label": comp.tipo_label,
                "numero_fmt": format!("{:05}-{:08}", comp.punto_venta, comp.numero),
                "fecha_emision": comp.fecha_emision,
                "razon_social_receptor": comp.razon_social_receptor,
                "nro_doc_receptor": comp.nro_doc_receptor,
                "total": comp.total.to_string(),
                "cae": comp.cae,
            }),
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

fn parse_dec_opt(s: Option<&str>) -> Decimal {
    s.map(str::trim)
        .filter(|x| !x.is_empty())
        .and_then(|x| x.parse::<Decimal>().ok())
        .unwrap_or(Decimal::ZERO)
}

#[derive(Deserialize)]
struct ComprasFiscalQuery {
    periodo: Option<String>,
    q: Option<String>,
}

async fn ui_fiscal_comprobantes_compra(
    State(st): State<AppState>,
    Query(q): Query<ComprasFiscalQuery>,
) -> Result<Html<String>, ApiError> {
    let periodo = q.periodo.unwrap_or_default();
    let term = q.q.unwrap_or_default();
    let rows = koux_db::fiscal_listar_comprobantes_compra(&st.pool, Some(&periodo), Some(&term)).await?;
    let total_iva: Decimal = rows.iter().map(|r| r.iva_total).sum();
    let total_compras: Decimal = rows.iter().map(|r| r.total).sum();
    let comprobantes: Vec<serde_json::Value> = rows
        .iter()
        .map(|c| {
            serde_json::json!({
                "id": c.id,
                "tipo_label": c.tipo_label,
                "numero_fmt": format!("{:04}-{:08}", c.punto_venta, c.numero),
                "fecha_contable": c.fecha_contable,
                "razon_social_emisor": c.razon_social_emisor,
                "cuit_emisor": c.cuit_emisor,
                "neto_gravado": c.neto_gravado.to_string(),
                "iva_total": c.iva_total.to_string(),
                "total": c.total.to_string(),
                "credito_fiscal_computable": c.credito_fiscal_computable,
            })
        })
        .collect();
    let tmpl = st.tpl.get_template("fiscal/comprobantes_compra.html").map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            periodo => periodo,
            q => term,
            total_count => rows.len(),
            total_iva => total_iva.to_string(),
            total_compras => total_compras.to_string(),
            comprobantes => comprobantes,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

#[derive(Deserialize)]
struct CompraFullForm {
    tipo: Option<i32>,
    punto_venta: Option<u32>,
    numero: Option<u64>,
    fecha_emision: String,
    fecha_contable: String,
    cuit_emisor: String,
    razon_social_emisor: String,
    condicion_iva_emisor: Option<String>,
    neto_gravado: Option<String>,
    neto_no_gravado: Option<String>,
    exento: Option<String>,
    iva_27: Option<String>,
    iva_21: Option<String>,
    iva_105: Option<String>,
    iva_5: Option<String>,
    iva_25: Option<String>,
    percepciones_iva: Option<String>,
    percepciones_iibb: Option<String>,
    retenciones_iva: Option<String>,
    retenciones_iibb: Option<String>,
    retenciones_ganancias: Option<String>,
    credito_fiscal_computable: Option<String>,
    notas: Option<String>,
}

impl From<CompraFullForm> for koux_db::ComprobanteCompraInput {
    fn from(f: CompraFullForm) -> Self {
        Self {
            tipo: f.tipo.unwrap_or(1),
            punto_venta: f.punto_venta.unwrap_or(1),
            numero: f.numero.unwrap_or(1),
            fecha_emision: f.fecha_emision,
            fecha_contable: f.fecha_contable,
            cuit_emisor: f.cuit_emisor,
            razon_social_emisor: f.razon_social_emisor,
            condicion_iva_emisor: f.condicion_iva_emisor.unwrap_or_else(|| "RI".to_string()),
            neto_gravado: parse_dec_opt(f.neto_gravado.as_deref()),
            neto_no_gravado: parse_dec_opt(f.neto_no_gravado.as_deref()),
            exento: parse_dec_opt(f.exento.as_deref()),
            iva_27: parse_dec_opt(f.iva_27.as_deref()),
            iva_21: parse_dec_opt(f.iva_21.as_deref()),
            iva_105: parse_dec_opt(f.iva_105.as_deref()),
            iva_5: parse_dec_opt(f.iva_5.as_deref()),
            iva_25: parse_dec_opt(f.iva_25.as_deref()),
            percepciones_iva: parse_dec_opt(f.percepciones_iva.as_deref()),
            percepciones_iibb: parse_dec_opt(f.percepciones_iibb.as_deref()),
            retenciones_iva: parse_dec_opt(f.retenciones_iva.as_deref()),
            retenciones_iibb: parse_dec_opt(f.retenciones_iibb.as_deref()),
            retenciones_ganancias: parse_dec_opt(f.retenciones_ganancias.as_deref()),
            credito_fiscal_computable: f.credito_fiscal_computable.is_some(),
            notas: f.notas.unwrap_or_default(),
        }
    }
}

async fn ui_fiscal_comprobante_compra_crear_get(
    State(st): State<AppState>,
) -> Result<Html<String>, ApiError> {
    let today = chrono::Local::now().format("%Y-%m-%d").to_string();
    let tmpl = st.tpl.get_template("fiscal/comprobante_compra_form.html").map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            form_title => "Nuevo Comprobante de Compra",
            action_url => "/fiscal/comprobantes-compra/crear",
            comp => serde_json::json!({
                "tipo": 1, "punto_venta": 1, "numero": 1,
                "fecha_emision": today, "fecha_contable": today,
                "cuit_emisor": "", "razon_social_emisor": "", "condicion_iva_emisor": "RI",
                "neto_gravado": "0.00", "neto_no_gravado": "0.00", "exento": "0.00",
                "iva_21": "0.00", "iva_105": "0.00", "iva_27": "0.00", "iva_5": "0.00", "iva_25": "0.00",
                "percepciones_iva": "0.00", "percepciones_iibb": "0.00",
                "retenciones_iva": "0.00", "retenciones_iibb": "0.00", "retenciones_ganancias": "0.00",
                "credito_fiscal_computable": true, "notas": "",
            }),
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

async fn ui_fiscal_comprobante_compra_crear_post(
    State(st): State<AppState>,
    axum::Extension(sess): axum::Extension<AuthSession>,
    axum::Form(f): axum::Form<CompraFullForm>,
) -> Result<axum::response::Redirect, ApiError> {
    let input: koux_db::ComprobanteCompraInput = f.into();
    koux_db::fiscal_crear_comprobante_compra(&st.pool, &input, Some(sess.user_id)).await?;
    Ok(axum::response::Redirect::to("/fiscal/comprobantes-compra"))
}

async fn ui_fiscal_comprobante_compra_editar_get(
    State(st): State<AppState>,
    axum::extract::Path(id): axum::extract::Path<i64>,
) -> Result<Html<String>, ApiError> {
    let c = koux_db::fiscal_get_comprobante_compra(&st.pool, id)
        .await?
        .ok_or_else(|| ApiError(anyhow::anyhow!("Comprobante compra #{} no encontrado", id)))?;
    let tmpl = st.tpl.get_template("fiscal/comprobante_compra_form.html").map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            form_title => format!("Editar Comprobante Compra #{}", id),
            action_url => format!("/fiscal/comprobantes-compra/{id}/editar"),
            comp => c,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

async fn ui_fiscal_comprobante_compra_editar_post(
    State(st): State<AppState>,
    axum::extract::Path(id): axum::extract::Path<i64>,
    axum::Form(f): axum::Form<CompraFullForm>,
) -> Result<axum::response::Redirect, ApiError> {
    let input: koux_db::ComprobanteCompraInput = f.into();
    koux_db::fiscal_actualizar_comprobante_compra(&st.pool, id, &input).await?;
    Ok(axum::response::Redirect::to("/fiscal/comprobantes-compra"))
}

async fn ui_fiscal_comprobante_compra_eliminar_post(
    State(st): State<AppState>,
    axum::extract::Path(id): axum::extract::Path<i64>,
) -> Result<Html<String>, ApiError> {
    koux_db::fiscal_eliminar_comprobante_compra(&st.pool, id).await?;
    Ok(Html(String::new()))
}

#[derive(Deserialize)]
struct RetencionesFilterQuery {
    periodo: Option<String>,
    tipo: Option<String>,
    tipo_impuesto: Option<String>,
    estado: Option<String>,
}

async fn ui_fiscal_retenciones(
    State(st): State<AppState>,
    Query(q): Query<RetencionesFilterQuery>,
) -> Result<Html<String>, ApiError> {
    let periodo = q.periodo.unwrap_or_default();
    let tipo_impuesto = q.tipo.or(q.tipo_impuesto).unwrap_or_default();
    let estado = q.estado.unwrap_or_default();
    let rows = koux_db::fiscal_listar_retenciones(
        &st.pool,
        Some(&periodo),
        Some(&tipo_impuesto),
        Some(&estado),
    )
    .await?;
    let total_monto: f64 = rows.iter().map(|r| r.monto.to_string().parse::<f64>().unwrap_or(0.0)).sum();
    let retenciones: Vec<serde_json::Value> = rows
        .iter()
        .map(|r| {
            let ti_disp = match r.tipo_impuesto.as_str() {
                "IVA" => "IVA",
                "GAN" => "Ganancias",
                "IIBB" => "Ingresos Brutos",
                _ => r.tipo_impuesto.as_str(),
            };
            let to_disp = if r.tipo_operacion == "PER" { "Percepción" } else { "Retención" };
            serde_json::json!({
                "fecha": r.fecha,
                "tipo_impuesto": r.tipo_impuesto,
                "get_tipo_impuesto_display": ti_disp,
                "tipo_operacion": r.tipo_operacion,
                "get_tipo_operacion_display": to_disp,
                "origen": r.origen,
                "get_origen_display": r.origen,
                "cuit_agente": r.cuit_agente,
                "razon_social_agente": r.razon_social_agente,
                "jurisdiccion": r.jurisdiccion_id.map(|j| serde_json::json!({"nombre": j})),
                "monto": r.monto.to_string().parse::<f64>().unwrap_or(0.0),
                "comprobante_compra": false,
                "aplicada_ddjj": r.aplicada_ddjj,
            })
        })
        .collect();
    let tmpl = st.tpl.get_template("fiscal/retenciones.html").map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            retenciones => retenciones,
            totales => serde_json::json!({ "total": total_monto }),
            filtro_tipo => tipo_impuesto,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

#[derive(Deserialize)]
struct RetencionForm {
    fecha: String,
    tipo_impuesto: Option<String>,
    tipo_operacion: Option<String>,
    regimen: Option<String>,
    cuit_agente: String,
    razon_social_agente: String,
    comprobante_nro: String,
    monto: Option<String>,
    origen: Option<String>,
    aplicada_ddjj: Option<String>,
    periodo_aplicacion: Option<String>,
    jurisdiccion_id: Option<String>,
}

impl From<RetencionForm> for koux_db::RetencionSufridaInput {
    fn from(f: RetencionForm) -> Self {
        Self {
            fecha: f.fecha,
            tipo_impuesto: f.tipo_impuesto.unwrap_or_else(|| "IIBB".to_string()),
            tipo_operacion: f.tipo_operacion.unwrap_or_else(|| "RET".to_string()),
            regimen: f.regimen.unwrap_or_default(),
            cuit_agente: f.cuit_agente,
            razon_social_agente: f.razon_social_agente,
            comprobante_nro: f.comprobante_nro,
            monto: parse_dec_opt(f.monto.as_deref()),
            origen: f.origen.unwrap_or_else(|| "MANUAL".to_string()),
            aplicada_ddjj: f.aplicada_ddjj.is_some(),
            periodo_aplicacion: f.periodo_aplicacion.unwrap_or_default(),
            jurisdiccion_id: f.jurisdiccion_id.as_deref().and_then(|s| s.trim().parse::<i64>().ok()),
        }
    }
}

async fn ui_fiscal_retencion_crear_get(
    State(st): State<AppState>,
) -> Result<Html<String>, ApiError> {
    let today = chrono::Local::now().format("%Y-%m-%d").to_string();
    let per = chrono::Local::now().format("%Y-%m").to_string();
    let jurisdicciones = koux_db::fiscal_listar_jurisdicciones(&st.pool).await?;
    let tmpl = st.tpl.get_template("fiscal/retencion_form.html").map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            form_title => "Nueva Retención Sufrida",
            action_url => "/fiscal/retenciones/crear",
            jurisdicciones => jurisdicciones,
            ret => serde_json::json!({
                "fecha": today, "tipo_impuesto": "IIBB", "tipo_operacion": "RET",
                "regimen": "", "cuit_agente": "", "razon_social_agente": "",
                "comprobante_nro": "", "monto": "0.00", "origen": "MANUAL",
                "aplicada_ddjj": false, "periodo_aplicacion": per, "jurisdiccion_id": null,
            }),
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

async fn ui_fiscal_retencion_crear_post(
    State(st): State<AppState>,
    axum::Form(f): axum::Form<RetencionForm>,
) -> Result<axum::response::Redirect, ApiError> {
    let input: koux_db::RetencionSufridaInput = f.into();
    koux_db::fiscal_crear_retencion(&st.pool, &input).await?;
    Ok(axum::response::Redirect::to("/fiscal/retenciones"))
}

async fn ui_fiscal_retencion_editar_get(
    State(st): State<AppState>,
    axum::extract::Path(id): axum::extract::Path<i64>,
) -> Result<Html<String>, ApiError> {
    let ret = koux_db::fiscal_get_retencion(&st.pool, id)
        .await?
        .ok_or_else(|| ApiError(anyhow::anyhow!("Retención #{} no encontrada", id)))?;
    let jurisdicciones = koux_db::fiscal_listar_jurisdicciones(&st.pool).await?;
    let tmpl = st.tpl.get_template("fiscal/retencion_form.html").map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            form_title => format!("Editar Retención #{}", id),
            action_url => format!("/fiscal/retenciones/{id}/editar"),
            jurisdicciones => jurisdicciones,
            ret => ret,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

async fn ui_fiscal_retencion_editar_post(
    State(st): State<AppState>,
    axum::extract::Path(id): axum::extract::Path<i64>,
    axum::Form(f): axum::Form<RetencionForm>,
) -> Result<axum::response::Redirect, ApiError> {
    let input: koux_db::RetencionSufridaInput = f.into();
    koux_db::fiscal_actualizar_retencion(&st.pool, id, &input).await?;
    Ok(axum::response::Redirect::to("/fiscal/retenciones"))
}

async fn ui_fiscal_retencion_eliminar_post(
    State(st): State<AppState>,
    axum::extract::Path(id): axum::extract::Path<i64>,
) -> Result<Html<String>, ApiError> {
    koux_db::fiscal_eliminar_retencion(&st.pool, id).await?;
    Ok(Html(String::new()))
}

async fn ui_fiscal_conciliar_post(State(st): State<AppState>) -> Result<Html<String>, ApiError> {
    let n = koux_db::fiscal_conciliar_retenciones_auto(&st.pool).await?;
    Ok(Html(format!(
        "<div class=\"alert alert-success text-xs\"><span>Conciliación ejecutada: {n} retenciones vinculadas a comprobantes de compra.</span></div>"
    )))
}

async fn ui_fiscal_marcar_aplicadas_post(
    State(st): State<AppState>,
    Query(q): Query<OptionalPeriodoQuery>,
) -> Result<Html<String>, ApiError> {
    let per = q
        .periodo
        .filter(|s| !s.trim().is_empty())
        .unwrap_or_else(|| chrono::Local::now().format("%Y-%m").to_string());
    let n = koux_db::fiscal_marcar_retenciones_aplicadas(&st.pool, &per).await?;
    Ok(Html(format!(
        "<div class=\"alert alert-success text-xs\"><span>{n} retenciones marcadas como aplicadas en DDJJ ({per}).</span></div>"
    )))
}

async fn ui_fiscal_libro_iva(
    State(st): State<AppState>,
    Query(q): Query<OptionalPeriodoQuery>,
) -> Result<Html<String>, ApiError> {
    let now = chrono::Local::now().date_naive();
    let default_per = if now.month() == 1 {
        format!("{}-12", now.year() - 1)
    } else {
        format!("{}-{:02}", now.year(), now.month() - 1)
    };
    let per = q
        .periodo
        .filter(|s| !s.trim().is_empty())
        .unwrap_or(default_per);
    let cond_iva: String = sqlx::query_scalar::<_, String>("SELECT condicion_iva FROM fiscal_configuracionfiscal LIMIT 1")
        .fetch_optional(&st.pool)
        .await
        .map_err(anyhow::Error::from)?
        .unwrap_or_else(|| "MONOTRIBUTO".to_string());
    let es_monotributo = cond_iva.contains("MONO");
    let prev = koux_db::get_libro_iva_preview(&st.pool, &per).await?;
    let opt_f64 = |d: Option<Decimal>| -> f64 {
        d.unwrap_or_default().to_string().parse::<f64>().unwrap_or(0.0)
    };
    let preview_val = if es_monotributo {
        serde_json::Value::Null
    } else {
        serde_json::json!({
            "ventas": {
                "cantidad": prev.ventas.cantidad,
                "total_neto": opt_f64(prev.ventas.total_neto),
                "total_iva_21": opt_f64(prev.ventas.total_iva_21),
                "total_iva_105": opt_f64(prev.ventas.total_iva_105),
                "total_iva_27": opt_f64(prev.ventas.total_iva_27),
                "total": opt_f64(prev.ventas.total),
            },
            "compras": {
                "cantidad": prev.compras.cantidad,
                "total_neto": opt_f64(prev.compras.total_neto),
                "total_iva_21": opt_f64(prev.compras.total_iva_21),
                "total_iva_105": opt_f64(prev.compras.total_iva_105),
                "total_iva_27": opt_f64(prev.compras.total_iva_27),
                "total": opt_f64(prev.compras.total),
            },
            "debito_fiscal": prev.debito_fiscal.to_string().parse::<f64>().unwrap_or(0.0),
            "credito_fiscal": prev.credito_fiscal.to_string().parse::<f64>().unwrap_or(0.0),
            "saldo_iva": prev.saldo_iva.to_string().parse::<f64>().unwrap_or(0.0),
        })
    };
    let tmpl = st.tpl.get_template("fiscal/libro_iva.html").map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            periodo => per,
            es_monotributo => es_monotributo,
            preview => preview_val,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

async fn ui_fiscal_topes_monotributo(State(st): State<AppState>) -> Result<Html<String>, ApiError> {
    let (mono, topes) = tokio::try_join!(
        koux_db::fiscal_estado_monotributo(&st.pool),
        koux_db::fiscal_listar_topes_monotributo(&st.pool),
    )?;
    let hoy_iso = format!("{}-01-01", chrono::Local::now().year());
    let ventas_12m = mono.ventas_facturadas_12m_ars.to_string().parse::<f64>().unwrap_or(0.0);
    let cat_actual: String = sqlx::query_scalar::<_, Option<String>>(
        "SELECT categoria_monotributo FROM fiscal_configuracionfiscal LIMIT 1",
    )
    .fetch_optional(&st.pool)
    .await
    .map_err(anyhow::Error::from)?
    .flatten()
    .filter(|s| !s.trim().is_empty())
    .unwrap_or_else(|| "A".to_string());
    let cat_proy = topes
        .iter()
        .find(|t| t.tope_anual_bienes.to_string().parse::<f64>().unwrap_or(0.0) >= ventas_12m)
        .or_else(|| topes.last())
        .map(|t| t.categoria.clone())
        .unwrap_or_else(|| "A".to_string());
    let tope_actual = topes
        .iter()
        .find(|t| t.categoria == cat_actual)
        .or_else(|| topes.last())
        .map(|t| t.tope_anual_bienes.to_string().parse::<f64>().unwrap_or(1.0))
        .unwrap_or(1.0);
    let pct_lim = if tope_actual > 0.0 { ((ventas_12m / tope_actual) * 10000.0).round() / 100.0 } else { 0.0 };
    let tmpl = st.tpl.get_template("fiscal/topes_monotributo.html").map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            hoy_iso => hoy_iso,
            topes => topes,
            monotributo_data => serde_json::json!({
                "categoria_actual": cat_actual,
                "categoria_proyectada": cat_proy,
                "porcentaje_limite": pct_lim,
                "ventas_acumuladas": ventas_12m,
            }),
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

async fn ui_fiscal_jurisdicciones(State(st): State<AppState>) -> Result<Html<String>, ApiError> {
    let jurisdicciones = koux_db::fiscal_listar_jurisdicciones(&st.pool).await?;
    let tmpl = st.tpl.get_template("fiscal/jurisdicciones.html").map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            jurisdicciones => jurisdicciones,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

#[derive(Deserialize)]
struct JurisdiccionForm {
    alicuota_iibb: Option<String>,
    nro_inscripcion: Option<String>,
    activa: Option<String>,
}

async fn ui_fiscal_jurisdiccion_update_post(
    State(st): State<AppState>,
    axum::extract::Path(id): axum::extract::Path<i64>,
    axum::Form(f): axum::Form<JurisdiccionForm>,
) -> Result<Html<String>, ApiError> {
    let ali = parse_dec_opt(f.alicuota_iibb.as_deref());
    let activa = f.activa.is_some();
    let nro = f.nro_inscripcion.unwrap_or_default();
    koux_db::fiscal_actualizar_jurisdiccion(&st.pool, id, ali, activa, &nro).await?;
    Ok(Html(format!(
        "<div class=\"alert alert-success text-xs\"><span>Jurisdicción #{id} actualizada.</span></div>"
    )))
}

async fn ui_fiscal_alicuotas(State(st): State<AppState>) -> Result<Html<String>, ApiError> {
    let alicuotas = koux_db::fiscal_listar_alicuotas_iva(&st.pool).await?;
    let tmpl = st.tpl.get_template("fiscal/alicuotas.html").map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            alicuotas => alicuotas,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

async fn ui_fiscal_alicuota_toggle_post(
    State(st): State<AppState>,
    axum::extract::Path(id): axum::extract::Path<i64>,
) -> Result<Html<String>, ApiError> {
    let cur: bool = sqlx::query_scalar("SELECT vigente FROM fiscal_alicuotaiva WHERE id = ?")
        .bind(id)
        .fetch_one(&st.pool)
        .await?;
    koux_db::fiscal_toggle_alicuota_iva(&st.pool, id, !cur).await?;
    Ok(Html(format!(
        "<div class=\"alert alert-success text-xs\"><span>Alícuota #{id} -> {}.</span></div>",
        if !cur { "Vigente" } else { "Inactiva" }
    )))
}


async fn ui_costos_pnl(
    State(st): State<AppState>,
    Query(q): Query<OptionalPeriodoQuery>,
) -> Result<Html<String>, ApiError> {
    let per = q
        .periodo
        .unwrap_or_else(|| chrono::Local::now().format("%Y-%m").to_string());
    let rep = koux_db::costos_estado_resultados(&st.pool, &per).await?;
    let tmpl = st
        .tpl
        .get_template("produccion/costos_pnl.html")
        .map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            periodo => rep.periodo,
            ventas_totales_ars => rep.ventas_totales_ars.to_string(),
            cmv_total_ars => rep.cmv_total_ars.to_string(),
            costos_fijos_ars => rep.costos_fijos_ars.to_string(),
            utilidad_operativa_ars => rep.utilidad_operativa_ars.to_string(),
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}


async fn ui_costos_devaluacion(
    State(st): State<AppState>,
    Query(q): Query<std::collections::HashMap<String, String>>,
) -> Result<Html<String>, ApiError> {
    let nuevo_dolar = q
        .get("nuevo_dolar")
        .and_then(|s| s.parse::<rust_decimal::Decimal>().ok())
        .unwrap_or_else(|| rust_decimal::Decimal::from(1500));
    let rep = koux_db::costos_impacto_devaluacion(&st.pool, nuevo_dolar).await?;
    let insumos: Vec<serde_json::Value> = rep
        .insumos_usd
        .iter()
        .take(15)
        .map(|i| {
            serde_json::json!({
                "insumo": i.insumo,
                "costo_usd": i.costo_usd.to_string(),
                "costo_ars_actual": i.costo_ars_actual.to_string(),
                "costo_ars_proyectado": i.costo_ars_proyectado.to_string(),
                "diferencia_ars": i.diferencia_ars.to_string(),
            })
        })
        .collect();
    let tmpl = st
        .tpl
        .get_template("produccion/costos_devaluacion.html")
        .map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            dolar_actual => rep.dolar_actual.to_string(),
            dolar_proyectado => rep.dolar_proyectado.to_string(),
            variacion_dolar_pct => rep.variacion_dolar_pct.to_string(),
            total_insumos_usd => rep.total_insumos_usd,
            insumos => insumos,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}


async fn ui_mkt_precio_objetivo(
    State(st): State<AppState>,
    Query(q): Query<std::collections::HashMap<String, String>>,
) -> Result<Html<String>, ApiError> {
    let costo = q
        .get("costo")
        .and_then(|s| s.parse::<rust_decimal::Decimal>().ok())
        .unwrap_or_else(|| rust_decimal::Decimal::from(50000));
    let margen = q
        .get("margen")
        .and_then(|s| s.parse::<rust_decimal::Decimal>().ok())
        .unwrap_or_else(|| rust_decimal::Decimal::from(40));
    let comision = q
        .get("comision")
        .and_then(|s| s.parse::<rust_decimal::Decimal>().ok())
        .unwrap_or(rust_decimal::Decimal::ZERO);
    let res = koux_core::pricing::mkt_calculadora_precio_objetivo(costo, margen, comision)
        .map_err(anyhow::Error::msg)?;
    let tmpl = st
        .tpl
        .get_template("ventas/mkt_precio_objetivo.html")
        .map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            costo => costo.to_string(),
            margen => margen.to_string(),
            comision => comision.to_string(),
            precio_venta_sugerido_ars => res.precio_venta_sugerido_ars.to_string(),
            precio_redondeado_comercial_ars => res.precio_redondeado_comercial_ars.to_string(),
            ganancia_estimada_por_unidad_ars => res.ganancia_estimada_por_unidad_ars.to_string(),
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}


async fn ui_competencia_simular(
    State(st): State<AppState>,
    Query(q): Query<std::collections::HashMap<String, String>>,
) -> Result<Html<String>, ApiError> {
    let precio = q
        .get("precio")
        .and_then(|s| s.parse::<rust_decimal::Decimal>().ok())
        .unwrap_or_else(|| rust_decimal::Decimal::from(150000));
    let rep =
        koux_db::competencia_simular_posicionamiento_precio(&st.pool, precio, None, None).await?;
    let tmpl = st
        .tpl
        .get_template("competencia/simular.html")
        .map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            precio_propuesto_ars => rep.precio_propuesto_ars.to_string(),
            segmento_propuesto => rep.segmento_propuesto,
            total_publicaciones => rep.universo_mercado.total_publicaciones,
            mediana_ars => rep.universo_mercado.mediana_ars.to_string(),
            percentil_propuesto => rep.universo_mercado.percentil_propuesto.to_string(),
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}


async fn ui_costos_margen_canal(
    State(st): State<AppState>,
    Query(q): Query<std::collections::HashMap<String, String>>,
) -> Result<Html<String>, ApiError> {
    let modelo = q.get("modelo").map(|s| s.as_str()).unwrap_or("1");
    let rep = koux_db::costos_margen_por_canal(&st.pool, modelo).await?;
    let esquemas: Vec<serde_json::Value> = rep
        .esquemas_por_canal
        .iter()
        .map(|e| {
            serde_json::json!({
                "canal": e.canal,
                "metodo_pago": e.metodo_pago,
                "pvp_ars": e.pvp_ars.to_string(),
                "ganancia_neta_ars": e.ganancia_neta_ars.to_string(),
                "margen_neto_pct": e.margen_neto_pct.to_string(),
            })
        })
        .collect();
    let tmpl = st
        .tpl
        .get_template("produccion/costos_margen_canal.html")
        .map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            modelo_query => modelo,
            modelo_nombre => rep.modelo,
            talle => rep.talle,
            color => rep.color,
            precio_lista_ars => rep.precio_lista_ars.to_string(),
            costo_fabricacion_ars => rep.costo_fabricacion_ars.to_string(),
            esquemas => esquemas,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}


async fn ui_costos_be_roas(
    State(st): State<AppState>,
    Query(q): Query<std::collections::HashMap<String, String>>,
) -> Result<Html<String>, ApiError> {
    let modelo = q.get("modelo").map(|s| s.as_str()).unwrap_or("1");
    let cuotas = q
        .get("cuotas")
        .and_then(|s| s.parse::<i32>().ok())
        .unwrap_or(0);
    let rep = koux_db::copilot_ads_calcular_be_roas(
        &st.pool,
        modelo,
        None,
        cuotas,
        rust_decimal::Decimal::ZERO,
    )
    .await?;
    let tmpl = st
        .tpl
        .get_template("produccion/costos_be_roas.html")
        .map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            modelo_query => modelo,
            modelo_nombre => rep.modelo,
            cuotas => cuotas,
            pvp_ars => rep.pvp_ars.to_string(),
            costo_fabricacion_ars => rep.costo_fabricacion_ars.to_string(),
            margen_contribucion_ars => rep.margen_contribucion_ars.to_string(),
            margen_contribucion_pct => rep.margen_contribucion_pct.to_string(),
            be_roas => rep.be_roas.to_string(),
            max_cpa_ars => rep.max_cpa_ars.to_string(),
            target_roas => rep.target_roas.to_string(),
            evaluacion => rep.evaluacion,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}


async fn ui_ml_simular_push(
    State(st): State<AppState>,
    Query(q): Query<std::collections::HashMap<String, String>>,
) -> Result<Html<String>, ApiError> {
    let modelo = q.get("modelo").map(|s| s.as_str()).filter(|s| !s.is_empty());
    let categoria = q
        .get("categoria")
        .map(|s| s.as_str())
        .filter(|s| !s.is_empty());
    let rep = koux_db::ml_simular_push_precios(&st.pool, modelo, categoria).await?;
    let items_preview: Vec<serde_json::Value> = rep
        .items_preview
        .iter()
        .take(20)
        .map(|i| {
            serde_json::json!({
                "ml_item_id": i.ml_item_id,
                "ml_variation_id": i.ml_variation_id.as_deref().unwrap_or("-"),
                "price": i.price.to_string(),
            })
        })
        .collect();
    let tmpl = st
        .tpl
        .get_template("ventas/ml_simular_push.html")
        .map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            modelos_evaluados => rep.modelos_evaluados,
            items_a_actualizar_count => rep.items_a_actualizar_count,
            conflictos_count => rep.conflictos_detectados.len(),
            items_preview => items_preview,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}


async fn protected_ping() -> impl IntoResponse {
    Json(serde_json::json!({ "ok": true }))
}

async fn ventas_metricas(
    State(st): State<AppState>,
    Query(q): Query<PeriodoQuery>,
) -> Result<impl IntoResponse, ApiError> {
    Ok(Json(koux_db::ventas_metricas_periodo(&st.pool, &q.periodo).await?))
}

async fn ventas_top_productos(
    State(st): State<AppState>,
    Query(q): Query<PeriodoQuery>,
) -> Result<impl IntoResponse, ApiError> {
    Ok(Json(koux_db::ventas_top_productos(&st.pool, &q.periodo, 10).await?))
}

async fn prod_talleres(State(st): State<AppState>) -> Result<impl IntoResponse, ApiError> {
    Ok(Json(koux_db::prod_estado_talleres(&st.pool).await?))
}

async fn prod_insumos_criticos(State(st): State<AppState>) -> Result<impl IntoResponse, ApiError> {
    Ok(Json(koux_db::prod_insumos_criticos(&st.pool).await?))
}

async fn stock_alertas_quiebre(State(st): State<AppState>) -> Result<impl IntoResponse, ApiError> {
    Ok(Json(koux_db::stock_alertas_quiebre(&st.pool, 2).await?))
}

async fn ml_resumen(State(st): State<AppState>) -> Result<impl IntoResponse, ApiError> {
    Ok(Json(koux_db::ml_resumen_operacion(&st.pool).await?))
}

async fn prod_pipeline(State(st): State<AppState>) -> Result<impl IntoResponse, ApiError> {
    Ok(Json(koux_db::prod_pipeline_resumen(&st.pool).await?))
}

#[derive(Deserialize)]
struct ProveedorQuery {
    nombre: Option<String>,
}

async fn prod_proveedores(
    State(st): State<AppState>,
    Query(q): Query<ProveedorQuery>,
) -> Result<impl IntoResponse, ApiError> {
    Ok(Json(
        koux_db::prod_proveedores_cuenta_corriente(&st.pool, q.nombre.as_deref()).await?,
    ))
}

async fn mkt_clientes(State(st): State<AppState>) -> Result<impl IntoResponse, ApiError> {
    Ok(Json(koux_db::mkt_analisis_clientes(&st.pool, 15).await?))
}

async fn auditoria_ultimos(State(st): State<AppState>) -> Result<impl IntoResponse, ApiError> {
    Ok(Json(koux_db::auditoria_ultimos_cambios(&st.pool, 15).await?))
}

async fn notificaciones_alertas(State(st): State<AppState>) -> Result<impl IntoResponse, ApiError> {
    Ok(Json(koux_db::notificaciones_listar_alertas(&st.pool, 15).await?))
}

async fn costos_punto_equilibrio(
    State(st): State<AppState>,
    Query(q): Query<PeriodoQuery>,
) -> Result<impl IntoResponse, ApiError> {
    Ok(Json(koux_db::costos_punto_equilibrio(&st.pool, &q.periodo).await?))
}

async fn costos_estado_resultados(
    State(st): State<AppState>,
    Query(q): Query<PeriodoQuery>,
) -> Result<impl IntoResponse, ApiError> {
    Ok(Json(koux_db::costos_estado_resultados(&st.pool, &q.periodo).await?))
}

#[derive(Deserialize)]
struct DevalQuery {
    nuevo_dolar: Decimal,
}

async fn costos_impacto_devaluacion(
    State(st): State<AppState>,
    Query(q): Query<DevalQuery>,
) -> Result<impl IntoResponse, ApiError> {
    Ok(Json(koux_db::costos_impacto_devaluacion(&st.pool, q.nuevo_dolar).await?))
}

#[derive(Deserialize)]
struct ModeloQuery {
    modelo: String,
}

async fn costos_analisis_modelo(
    State(st): State<AppState>,
    Query(q): Query<ModeloQuery>,
) -> Result<impl IntoResponse, ApiError> {
    Ok(Json(koux_db::costos_analisis_modelo(&st.pool, &q.modelo).await?))
}

async fn costos_margen_por_canal(
    State(st): State<AppState>,
    Query(q): Query<ModeloQuery>,
) -> Result<impl IntoResponse, ApiError> {
    Ok(Json(koux_db::costos_margen_por_canal(&st.pool, &q.modelo).await?))
}

#[derive(Deserialize)]
struct BeRoasQuery {
    modelo: String,
    pvp: Option<Decimal>,
    cuotas: Option<i32>,
    envio: Option<Decimal>,
}

async fn copilot_be_roas(
    State(st): State<AppState>,
    Query(q): Query<BeRoasQuery>,
) -> Result<impl IntoResponse, ApiError> {
    Ok(Json(
        koux_db::copilot_ads_calcular_be_roas(
            &st.pool,
            &q.modelo,
            q.pvp,
            q.cuotas.unwrap_or(3),
            q.envio.unwrap_or(Decimal::from(5500)),
        )
        .await?,
    ))
}

#[derive(Deserialize)]
struct SimularPrecioQuery {
    precio: Decimal,
    precio_actual: Option<Decimal>,
    segmento: Option<String>,
}

async fn competencia_simular_precio(
    State(st): State<AppState>,
    Query(q): Query<SimularPrecioQuery>,
) -> Result<impl IntoResponse, ApiError> {
    Ok(Json(
        koux_db::competencia_simular_posicionamiento_precio(
            &st.pool,
            q.precio,
            q.precio_actual,
            q.segmento.as_deref(),
        )
        .await?,
    ))
}

async fn copilot_resumen(
    State(st): State<AppState>,
    Query(q): Query<PeriodoQuery>,
) -> Result<impl IntoResponse, ApiError> {
    Ok(Json(koux_db::copilot_resumen_general(&st.pool, &q.periodo).await?))
}

async fn logistica_panel(State(st): State<AppState>) -> Result<impl IntoResponse, ApiError> {
    Ok(Json(koux_db::logistica_panel_envios(&st.pool).await?))
}

async fn chat_resumen(State(st): State<AppState>) -> Result<impl IntoResponse, ApiError> {
    Ok(Json(koux_db::chat_resumen_bandeja(&st.pool).await?))
}

#[derive(Deserialize)]
struct ChatLeerQuery {
    id: i64,
    limite: Option<usize>,
}

async fn chat_leer(
    State(st): State<AppState>,
    Query(q): Query<ChatLeerQuery>,
) -> Result<impl IntoResponse, ApiError> {
    Ok(Json(
        koux_db::chat_leer_conversacion(&st.pool, q.id, q.limite.unwrap_or(30)).await?,
    ))
}

#[derive(Deserialize)]
struct SimularDescuentoQuery {
    modelo: String,
    descuento: Decimal,
    comision: Option<Decimal>,
}

async fn mkt_simular_descuento(
    State(st): State<AppState>,
    Query(q): Query<SimularDescuentoQuery>,
) -> Result<impl IntoResponse, ApiError> {
    Ok(Json(
        koux_db::mkt_simulador_descuentos(
            &st.pool,
            &q.modelo,
            q.descuento,
            q.comision.unwrap_or(Decimal::ZERO),
        )
        .await?,
    ))
}

#[derive(Deserialize)]
struct ReactivarQuery {
    cliente: String,
    descuento: Option<i64>,
    cupon: Option<String>,
    link: Option<String>,
}

async fn mkt_reactivar_mensaje(
    State(st): State<AppState>,
    Query(q): Query<ReactivarQuery>,
) -> Result<impl IntoResponse, ApiError> {
    Ok(Json(
        koux_db::mkt_redactar_mensaje_reactivacion(
            &st.pool,
            &q.cliente,
            q.descuento.unwrap_or(15),
            q.cupon.as_deref().unwrap_or("VOLVE15"),
            q.link.as_deref().unwrap_or("https://koux.com.ar"),
        )
        .await?,
    ))
}

async fn mkt_campana_reactivacion(
    State(st): State<AppState>,
) -> Result<impl IntoResponse, ApiError> {
    Ok(Json(
        koux_db::mkt_campana_reactivacion_masiva(&st.pool, 90, 5, 15, "VOLVE15").await?,
    ))
}

#[derive(Deserialize)]
struct CopysIgQuery {
    producto: String,
    con_cuotas: Option<bool>,
}

async fn creative_copys_instagram(
    State(st): State<AppState>,
    Query(q): Query<CopysIgQuery>,
) -> Result<impl IntoResponse, ApiError> {
    Ok(Json(
        koux_db::creative_redactar_copys_instagram(
            &st.pool,
            &q.producto,
            q.con_cuotas.unwrap_or(true),
        )
        .await?,
    ))
}

#[derive(Deserialize)]
struct BriefCampanaQuery {
    producto: String,
    angulo: Option<String>,
}

async fn creative_brief_campana(
    State(st): State<AppState>,
    Query(q): Query<BriefCampanaQuery>,
) -> Result<impl IntoResponse, ApiError> {
    Ok(Json(
        koux_db::creative_generar_brief_campana(
            &st.pool,
            &q.producto,
            q.angulo.as_deref().unwrap_or("craftsmanship"),
        )
        .await?,
    ))
}

async fn mkt_inactivos(State(st): State<AppState>) -> Result<impl IntoResponse, ApiError> {
    Ok(Json(koux_db::mkt_clientes_inactivos(&st.pool, 90, 20).await?))
}

#[derive(Deserialize)]
struct PrecioObjetivoQuery {
    costo: Decimal,
    margen: Option<Decimal>,
    comision: Option<Decimal>,
}

async fn mkt_precio_objetivo(
    Query(q): Query<PrecioObjetivoQuery>,
) -> Result<impl IntoResponse, ApiError> {
    Ok(Json(
        koux_core::pricing::mkt_calculadora_precio_objetivo(
            q.costo,
            q.margen.unwrap_or(Decimal::from(45)),
            q.comision.unwrap_or(Decimal::ZERO),
        )
        .map_err(anyhow::Error::msg)?,
    ))
}

async fn ventas_devoluciones(
    State(st): State<AppState>,
    Query(q): Query<PeriodoQuery>,
) -> Result<impl IntoResponse, ApiError> {
    Ok(Json(koux_db::ventas_devoluciones_cambios(&st.pool, &q.periodo).await?))
}

async fn competencia_top(State(st): State<AppState>) -> Result<impl IntoResponse, ApiError> {
    Ok(Json(koux_db::competencia_top_competidores(&st.pool, 15).await?))
}

async fn competencia_explorar(State(st): State<AppState>) -> Result<impl IntoResponse, ApiError> {
    Ok(Json(koux_db::competencia_explorar_publicaciones(&st.pool, None, 20).await?))
}

async fn competencia_cambios_precios(
    State(st): State<AppState>,
) -> Result<impl IntoResponse, ApiError> {
    Ok(Json(
        koux_db::competencia_cambios_precios_historial(&st.pool, None, 20).await?,
    ))
}

async fn ui_offline(State(st): State<AppState>) -> Result<Html<String>, ApiError> {
    let tmpl = st.tpl.get_template("offline.html").map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(app_name => "Koux Flexible"))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}


async fn ui_login_render(st: &AppState, err: Option<&str>) -> Result<Html<String>, ApiError> {
    let tmpl = st
        .tpl
        .get_template("registration/login.html")
        .map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            error => err,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}


async fn ui_login(State(st): State<AppState>) -> Result<Html<String>, ApiError> {
    ui_login_render(&st, None).await
}

async fn ui_login_post(
    State(st): State<AppState>,
    axum::Form(body): axum::Form<LoginReq>,
) -> Result<Response, ApiError> {
    let Some(user) = koux_db::authenticate_user(&st.pool, &body.username, &body.password).await? else {
        let html = ui_login_render(&st, Some("Usuario o contraseña incorrectos.")).await?;
        return Ok((StatusCode::UNAUTHORIZED, html).into_response());
    };
    let payload = format!("{}:{}:{}", user.id, user.username, user.is_staff);
    let token = sign_session_token(&payload, &st.auth_secret);
    let csrf_tok = sign_session_token(&format!("csrf:{}", user.id), &st.auth_secret);
    let cookie = format!("koux_session={token}; Path=/; HttpOnly; SameSite=Lax; Max-Age=86400");
    let csrf_cookie = format!("koux_csrf={csrf_tok}; Path=/; SameSite=Lax; Max-Age=86400");
    let mut hdrs = HeaderMap::new();
    if let Ok(v) = cookie.parse() {
        hdrs.append(axum::http::header::SET_COOKIE, v);
    }
    if let Ok(v) = csrf_cookie.parse() {
        hdrs.append(axum::http::header::SET_COOKIE, v);
    }
    let home_target = chat2_routes::resolve_home_default_url(&st).await;
    if let Ok(v) = home_target.parse() {
        hdrs.insert(axum::http::header::LOCATION, v);
    }
    Ok((StatusCode::SEE_OTHER, hdrs, "").into_response())
}

async fn ui_logout() -> Response {
    (
        StatusCode::SEE_OTHER,
        [
            (
                axum::http::header::SET_COOKIE,
                "koux_session=; Path=/; HttpOnly; SameSite=Lax; Max-Age=0".to_string(),
            ),
            (axum::http::header::LOCATION, "/login".to_string()),
        ],
        "",
    )
        .into_response()
}

#[derive(Deserialize)]
struct LoginReq {
    username: String,
    password: String,
}

async fn auth_login(
    State(st): State<AppState>,
    Json(body): Json<LoginReq>,
) -> Result<Response, ApiError> {
    let Some(user) = koux_db::authenticate_user(&st.pool, &body.username, &body.password).await? else {
        return Ok((
            StatusCode::UNAUTHORIZED,
            Json(serde_json::json!({ "error": "Credenciales inválidas" })),
        )
            .into_response());
    };
    let payload = format!("{}:{}:{}", user.id, user.username, user.is_staff);
    let token = sign_session_token(&payload, &st.auth_secret);
    let csrf_tok = sign_session_token(&format!("csrf:{}", user.id), &st.auth_secret);
    let cookie = format!("koux_session={token}; Path=/; HttpOnly; SameSite=Lax; Max-Age=86400");
    let csrf_cookie = format!("koux_csrf={csrf_tok}; Path=/; SameSite=Lax; Max-Age=86400");
    let mut hdrs = HeaderMap::new();
    if let Ok(v) = cookie.parse() {
        hdrs.append(axum::http::header::SET_COOKIE, v);
    }
    if let Ok(v) = csrf_cookie.parse() {
        hdrs.append(axum::http::header::SET_COOKIE, v);
    }
    Ok((hdrs, Json(serde_json::json!({ "token": token, "user": user }))).into_response())
}

async fn auth_me(State(st): State<AppState>, headers: HeaderMap) -> Response {
    let Some(auth) = headers.get("authorization").and_then(|v| v.to_str().ok()) else {
        return (StatusCode::UNAUTHORIZED, Json(serde_json::json!({ "error": "Falta token" }))).into_response();
    };
    let token = auth.strip_prefix("Bearer ").unwrap_or(auth);
    let Some(payload) = verify_session_token(token, &st.auth_secret) else {
        return (StatusCode::UNAUTHORIZED, Json(serde_json::json!({ "error": "Token inválido" }))).into_response();
    };
    let parts: Vec<&str> = payload.split(':').collect();
    Json(serde_json::json!({
        "id": parts.first().and_then(|s| s.parse::<i32>().ok()),
        "username": parts.get(1).copied().unwrap_or(""),
        "is_staff": parts.get(2).copied() == Some("true"),
    }))
    .into_response()
}

#[derive(Deserialize)]
struct AuditoriaQuery {
    modelo: Option<String>,
    accion: Option<String>,
    q: Option<String>,
    page: Option<u32>,
}

async fn ui_auditoria(
    State(st): State<AppState>,
    axum::Extension(sess): axum::Extension<AuthSession>,
    Query(params): Query<std::collections::HashMap<String, String>>,
) -> Result<Html<String>, ApiError> {
    use chrono::{DateTime, FixedOffset, Utc};
    use sqlx::Row;

    let tz = FixedOffset::west_opt(3 * 3600).unwrap();
    let modelo = params.get("modelo").map(|s| s.trim()).unwrap_or("");
    let accion = params.get("accion").map(|s| s.trim()).unwrap_or("");
    let usuario = params.get("usuario").map(|s| s.trim()).unwrap_or("");
    let q_txt = params.get("q").map(|s| s.trim()).unwrap_or("");
    let page: u32 = params.get("page").and_then(|s| s.parse::<u32>().ok()).unwrap_or(1).max(1);
    let per_page = 30u32;
    let offset = (page - 1) * per_page;

    let q_like = format!("%{q_txt}%");
    let total: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM auditoria_registroauditoria a \
         LEFT JOIN auth_user u ON u.id = a.usuario_id \
         WHERE (? = '' OR a.modelo = ?) AND (? = '' OR a.accion = ?) \
           AND (? = '' OR COALESCE(u.username, '') = ? OR COALESCE(a.operador_nombre, '') = ?) \
           AND (? = '' OR a.objeto_repr LIKE ? OR a.modelo LIKE ? OR COALESCE(u.username, '') LIKE ? OR COALESCE(a.operador_nombre, '') LIKE ?)",
    )
    .bind(modelo).bind(modelo)
    .bind(accion).bind(accion)
    .bind(usuario).bind(usuario).bind(usuario)
    .bind(q_txt).bind(&q_like).bind(&q_like).bind(&q_like).bind(&q_like)
    .fetch_one(&st.pool)
    .await?;

    let rows = sqlx::query(
        "SELECT a.id, a.fecha, a.accion, a.modelo, a.objeto_repr, COALESCE(a.ip, '') AS ip, \
                COALESCE(CAST(a.cambios AS CHAR), '{}') AS cambios, COALESCE(u.username, '') AS username, \
                COALESCE(a.operador_nombre, '') AS operador_nombre \
         FROM auditoria_registroauditoria a \
         LEFT JOIN auth_user u ON u.id = a.usuario_id \
         WHERE (? = '' OR a.modelo = ?) AND (? = '' OR a.accion = ?) \
           AND (? = '' OR COALESCE(u.username, '') = ? OR COALESCE(a.operador_nombre, '') = ?) \
           AND (? = '' OR a.objeto_repr LIKE ? OR a.modelo LIKE ? OR COALESCE(u.username, '') LIKE ? OR COALESCE(a.operador_nombre, '') LIKE ?) \
         ORDER BY a.id DESC LIMIT ? OFFSET ?",
    )
    .bind(modelo).bind(modelo)
    .bind(accion).bind(accion)
    .bind(usuario).bind(usuario).bind(usuario)
    .bind(q_txt).bind(&q_like).bind(&q_like).bind(&q_like).bind(&q_like)
    .bind(per_page)
    .bind(offset)
    .fetch_all(&st.pool)
    .await?;

    let registros_list: Vec<serde_json::Value> = rows
        .into_iter()
        .map(|r| {
            let acc: String = r.try_get("accion").unwrap_or_default();
            let (acc_disp, badge, icono) = match acc.as_str() {
                "CREAR" => ("Crear", "bg-emerald-100 text-emerald-700 dark:bg-emerald-900/40 dark:text-emerald-300", "fa-plus"),
                "EDITAR" => ("Editar", "bg-amber-100 text-amber-700 dark:bg-amber-900/40 dark:text-amber-300", "fa-pen"),
                "ELIMINAR" => ("Eliminar", "bg-rose-100 text-rose-700 dark:bg-rose-900/40 dark:text-rose-300", "fa-trash"),
                "ANULAR" => ("Anular", "bg-red-100 text-red-700 dark:bg-red-900/40 dark:text-red-300", "fa-ban"),
                _ => (acc.as_str(), "bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-300", "fa-circle"),
            };
            let fc: Option<chrono::NaiveDateTime> = r.try_get("fecha").ok().flatten();
            let fc_str = fc.map(|d| DateTime::<Utc>::from_naive_utc_and_offset(d, Utc).with_timezone(&tz).format("%d/%m/%Y %H:%M:%S").to_string()).unwrap_or_default();
            let uname: String = r.try_get("username").unwrap_or_default();
            let op_nom: String = r.try_get("operador_nombre").unwrap_or_default();
            let cambios_s: String = r.try_get("cambios").unwrap_or_else(|_| "{}".to_string());
            let cambios_val = serde_json::from_str::<serde_json::Value>(&cambios_s)
                .ok()
                .filter(|v| v.as_object().map(|m| !m.is_empty()).unwrap_or(false))
                .unwrap_or(serde_json::Value::Null);
            serde_json::json!({
                "pk": r.get::<i64, _>("id"),
                "fecha": fc_str,
                "accion": acc,
                "get_accion_display": acc_disp,
                "badge_accion": badge,
                "icono_accion": icono,
                "modelo": r.try_get::<String, _>("modelo").unwrap_or_default(),
                "objeto_repr": r.try_get::<String, _>("objeto_repr").unwrap_or_default(),
                "ip": r.try_get::<String, _>("ip").unwrap_or_default(),
                "cambios": cambios_val,
                "operador_nombre": op_nom,
                "usuario": if uname.is_empty() { serde_json::Value::Null } else { serde_json::json!({"username": uname}) },
            })
        })
        .collect();

    let modelos_unicos: Vec<String> = sqlx::query_scalar(
        "SELECT DISTINCT modelo FROM auditoria_registroauditoria WHERE modelo IS NOT NULL ORDER BY modelo ASC",
    )
    .fetch_all(&st.pool)
    .await
    .unwrap_or_default();
    let usuarios_unicos: Vec<String> = sqlx::query_scalar(
        "SELECT DISTINCT u.username FROM auditoria_registroauditoria a JOIN auth_user u ON u.id = a.usuario_id ORDER BY u.username ASC",
    )
    .fetch_all(&st.pool)
    .await
    .unwrap_or_default();

    let num_pages = ((total as f64) / (per_page as f64)).ceil().max(1.0) as u32;
    let start_idx = if total == 0 { 0 } else { (page - 1) * per_page + 1 };
    let end_idx = ((page * per_page) as i64).min(total);
    let page_range: Vec<u32> = (1..=num_pages).collect();
    let pagination = serde_json::json!({
        "has_other_pages": num_pages > 1,
        "has_previous": page > 1,
        "has_next": page < num_pages,
        "previous_page_number": page.saturating_sub(1).max(1),
        "next_page_number": (page + 1).min(num_pages),
        "number": page,
        "start_index": start_idx,
        "end_index": end_idx,
        "paginator": { "count": total, "num_pages": num_pages, "page_range": page_range },
    });

    let tmpl = st.tpl.get_template("auditoria/lista.html").map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => sess.username,
            registros_list => registros_list,
            pagination => pagination,
            q => q_txt,
            accion_actual => accion,
            modelo_actual => modelo,
            usuario_actual => usuario,
            modelos_unicos => modelos_unicos,
            usuarios_unicos => usuarios_unicos,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

async fn ui_auditoria_detalle(
    State(st): State<AppState>,
    axum::Extension(sess): axum::Extension<AuthSession>,
    Query(q): Query<IdQuery>,
) -> Result<Html<String>, ApiError> {
    use chrono::{DateTime, FixedOffset, Utc};
    use sqlx::Row;

    let tz = FixedOffset::west_opt(3 * 3600).unwrap();
    let row = sqlx::query(
        "SELECT a.id, a.fecha, a.accion, a.modelo, a.objeto_id, \
         a.objeto_repr, COALESCE(a.ip, '-') AS ip, COALESCE(CAST(a.cambios AS CHAR), '{}') AS cambios, \
         COALESCE(u.username, '') AS username \
         FROM auditoria_registroauditoria a \
         LEFT JOIN auth_user u ON u.id = a.usuario_id \
         WHERE a.id = ? LIMIT 1",
    )
    .bind(q.id)
    .fetch_optional(&st.pool)
    .await?
    .ok_or_else(|| ApiError(anyhow::anyhow!("Registro #{} no encontrado", q.id)))?;

    let acc: String = row.try_get("accion").unwrap_or_default();
    let (acc_disp, badge, icono) = match acc.as_str() {
        "CREAR" => ("Crear", "bg-emerald-100 text-emerald-700 dark:bg-emerald-900/40 dark:text-emerald-300", "fa-plus"),
        "EDITAR" => ("Editar", "bg-amber-100 text-amber-700 dark:bg-amber-900/40 dark:text-amber-300", "fa-pen"),
        "ELIMINAR" => ("Eliminar", "bg-rose-100 text-rose-700 dark:bg-rose-900/40 dark:text-rose-300", "fa-trash"),
        "ANULAR" => ("Anular", "bg-red-100 text-red-700 dark:bg-red-900/40 dark:text-red-300", "fa-ban"),
        _ => (acc.as_str(), "bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-300", "fa-circle"),
    };
    let fc: Option<chrono::NaiveDateTime> = row.try_get("fecha").ok().flatten();
    let fc_str = fc.map(|d| DateTime::<Utc>::from_naive_utc_and_offset(d, Utc).with_timezone(&tz).format("%d/%m/%Y %H:%M:%S").to_string()).unwrap_or_default();
    let uname: String = row.try_get("username").unwrap_or_default();
    let cambios_s: String = row.try_get("cambios").unwrap_or_else(|_| "{}".to_string());
    let cambios_val = serde_json::from_str::<serde_json::Value>(&cambios_s).unwrap_or_else(|_| serde_json::json!({}));
    let mut cambios_lista: Vec<serde_json::Value> = Vec::new();
    if let Some(obj) = cambios_val.as_object() {
        for (k, v) in obj {
            let (antes, despues) = if let Some(m) = v.as_object() {
                let fmt_val = |opt: Option<&serde_json::Value>| -> String {
                    match opt {
                        None | Some(serde_json::Value::Null) => "—".to_string(),
                        Some(serde_json::Value::String(s)) => if s.is_empty() { "".to_string() } else { s.clone() },
                        Some(other) => other.to_string(),
                    }
                };
                (
                    fmt_val(m.get("old").or_else(|| m.get("anterior")).or_else(|| m.get("antes"))),
                    fmt_val(m.get("new").or_else(|| m.get("nuevo")).or_else(|| m.get("despues"))),
                )
            } else {
                ("—".to_string(), v.as_str().map(|s| s.to_string()).unwrap_or_else(|| v.to_string()))
            };
            cambios_lista.push(serde_json::json!({
                "campo_legible": k,
                "anterior": antes,
                "nuevo": despues,
            }));
        }
    }
    let campos_por_grupo = if cambios_lista.is_empty() {
        Vec::<serde_json::Value>::new()
    } else {
        vec![serde_json::json!({ "grouper": "general", "list": cambios_lista })]
    };

    let registro = serde_json::json!({
        "pk": row.get::<i64, _>("id"),
        "fecha": fc_str,
        "accion": acc,
        "get_accion_display": acc_disp,
        "badge_accion": badge,
        "icono_accion": icono,
        "modelo": row.try_get::<String, _>("modelo").unwrap_or_default(),
        "objeto_id": row.try_get::<Option<i64>, _>("objeto_id").ok().flatten(),
        "objeto_repr": row.try_get::<String, _>("objeto_repr").unwrap_or_default(),
        "ip": row.try_get::<String, _>("ip").unwrap_or_default(),
        "usuario": if uname.is_empty() { serde_json::Value::Null } else { serde_json::json!({"username": uname}) },
        "cambios_lista": cambios_lista,
    });

    let tmpl = st.tpl.get_template("auditoria/detalle.html").map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => sess.username,
            registro => registro,
            campos_por_grupo => campos_por_grupo,
            contexto => serde_json::Value::Null,
            relacionados => Vec::<serde_json::Value>::new(),
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}



async fn ui_usuarios(
    State(st): State<AppState>,
    axum::Extension(sess): axum::Extension<AuthSession>,
    Query(params): Query<std::collections::HashMap<String, String>>,
) -> Result<Html<String>, ApiError> {
    use chrono::{DateTime, FixedOffset, Utc};
    use sqlx::Row;

    let tz = FixedOffset::west_opt(3 * 3600).unwrap();
    let q = params.get("q").map(|s| s.trim().to_string()).unwrap_or_default();
    let rol_filter = params.get("rol").map(|s| s.trim().to_string()).unwrap_or_default();

    let rows = sqlx::query(
        "SELECT u.id, u.username, COALESCE(u.first_name, '') AS fn, COALESCE(u.last_name, '') AS ln, \
                COALESCE(u.email, '') AS email, u.is_superuser, u.is_active, u.last_login, \
                COALESCE(p.avatar, '') AS avatar, \
                r.nombre AS rol_nombre, COALESCE(r.color, '#6366f1') AS rol_color, COALESCE(r.icono, 'fa-user-tag') AS rol_icono \
         FROM auth_user u \
         LEFT JOIN usuarios_perfilusuario p ON p.user_id = u.id \
         LEFT JOIN usuarios_rol r ON r.id = p.rol_id \
         ORDER BY u.id ASC",
    )
    .fetch_all(&st.pool)
    .await?;

    let q_low = q.to_lowercase();
    let usuarios: Vec<serde_json::Value> = rows
        .into_iter()
        .filter(|r| {
            let uname: String = r.try_get("username").unwrap_or_default();
            let fn_s: String = r.try_get("fn").unwrap_or_default();
            let ln_s: String = r.try_get("ln").unwrap_or_default();
            let email: String = r.try_get("email").unwrap_or_default();
            let r_nom: Option<String> = r.try_get("rol_nombre").ok().flatten();
            if !q_low.is_empty()
                && !uname.to_lowercase().contains(&q_low)
                && !fn_s.to_lowercase().contains(&q_low)
                && !ln_s.to_lowercase().contains(&q_low)
                && !email.to_lowercase().contains(&q_low)
            {
                return false;
            }
            if rol_filter == "sin_rol" {
                if r_nom.is_some() { return false; }
            } else if !rol_filter.is_empty() {
                if r_nom.as_deref() != Some(rol_filter.as_str()) { return false; }
            }
            true
        })
        .map(|r| {
            let fn_s: String = r.try_get("fn").unwrap_or_default();
            let ln_s: String = r.try_get("ln").unwrap_or_default();
            let full_name = format!("{} {}", fn_s, ln_s).trim().to_string();
            let ll: Option<chrono::NaiveDateTime> = r.try_get("last_login").ok().flatten();
            let ll_str = ll.map(|d| DateTime::<Utc>::from_naive_utc_and_offset(d, Utc).with_timezone(&tz).format("%d/%m/%Y %H:%M").to_string());
            let av: String = r.try_get("avatar").unwrap_or_default();
            let av_url = if av.is_empty() { None } else { Some(format!("/media/{}", av)) };
            let r_nom: Option<String> = r.try_get("rol_nombre").ok().flatten();
            let perfil_rol = r_nom.map(|rn| serde_json::json!({
                "nombre": rn,
                "color": r.try_get::<String, _>("rol_color").unwrap_or_else(|_| "#6366f1".to_string()),
                "icono": r.try_get::<String, _>("rol_icono").unwrap_or_else(|_| "fa-user-tag".to_string()),
            }));
            serde_json::json!({
                "pk": r.get::<i32, _>("id"),
                "username": r.try_get::<String, _>("username").unwrap_or_default(),
                "get_full_name": full_name,
                "email": r.try_get::<String, _>("email").unwrap_or_default(),
                "is_superuser": r.try_get::<bool, _>("is_superuser").unwrap_or(false),
                "is_active": r.try_get::<bool, _>("is_active").unwrap_or(true),
                "last_login": ll_str,
                "perfil": { "get_avatar_url": av_url },
                "perfil_rol": perfil_rol,
            })
        })
        .collect();

    let rol_rows = sqlx::query(
        "SELECT id, nombre, COALESCE(CAST(permisos AS CHAR), '[]') AS permisos, \
                COALESCE(color, '#6366f1') AS color, COALESCE(icono, 'fa-user-tag') AS icono, COALESCE(descripcion, '') AS descripcion \
         FROM usuarios_rol ORDER BY nombre ASC",
    )
    .fetch_all(&st.pool)
    .await
    .unwrap_or_default();
    let roles: Vec<serde_json::Value> = rol_rows
        .into_iter()
        .map(|r| {
            let p_str: String = r.try_get("permisos").unwrap_or_else(|_| "[]".to_string());
            let perms: Vec<String> = serde_json::from_str(&p_str).unwrap_or_default();
            serde_json::json!({
                "pk": r.get::<i64, _>("id"),
                "nombre": r.try_get::<String, _>("nombre").unwrap_or_default(),
                "permisos": perms,
                "color": r.try_get::<String, _>("color").unwrap_or_else(|_| "#6366f1".to_string()),
                "icono": r.try_get::<String, _>("icono").unwrap_or_else(|_| "fa-user-tag".to_string()),
                "descripcion": r.try_get::<String, _>("descripcion").unwrap_or_default(),
            })
        })
        .collect();

    let pagination = serde_json::json!({ "has_other_pages": false });
    let tmpl = st.tpl.get_template("usuarios/lista.html").map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => sess.username,
            usuarios => usuarios,
            roles => roles,
            q => q,
            rol_filter => rol_filter,
            pagination => pagination,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}


#[derive(Deserialize)]
struct CrearUsuarioForm {
    username: String,
    email: Option<String>,
    password: String,
    is_staff: Option<String>,
}

async fn ui_usuarios_crear_post(
    State(st): State<AppState>,
    axum::Form(f): axum::Form<CrearUsuarioForm>,
) -> Result<Html<String>, ApiError> {
    let uname = f.username.trim().to_string();
    if uname.is_empty() || f.password.is_empty() {
        return Ok(Html("<span class=\"text-red-500\">Usuario y contraseña requeridos.</span>".to_string()));
    }
    let salt: String = format!(
        "{:012x}",
        chrono::Utc::now().timestamp_nanos_opt().unwrap_or(123456789012)
    )
    .chars()
    .take(12)
    .collect();
    let pw = f.password;
    let hash = tokio::task::spawn_blocking(move || {
        koux_core::auth::hash_django_password(&pw, &salt, 870_000)
    })
    .await
    .map_err(anyhow::Error::from)?;
    let now = chrono::Utc::now().naive_utc();
    let is_staff = f.is_staff.is_some();
    let res = sqlx::query(
        "INSERT INTO auth_user \
         (password, last_login, is_superuser, username, first_name, last_name, email, is_staff, is_active, date_joined) \
         VALUES (?, NULL, 0, ?, '', '', ?, ?, 1, ?)",
    )
    .bind(&hash)
    .bind(&uname)
    .bind(f.email.unwrap_or_default())
    .bind(is_staff)
    .bind(now)
    .execute(&st.pool)
    .await?;
    let uid = res.last_insert_id();
    Ok(Html(format!(
        "<span class=\"text-emerald-600 font-semibold\">Usuario #{uid} ({uname}) creado con PBKDF2-SHA256.</span>"
    )))
}

async fn ui_perfil(
    State(st): State<AppState>,
    axum::Extension(sess): axum::Extension<AuthSession>,
) -> Result<Html<String>, ApiError> {
    use sqlx::Row;
    let row = sqlx::query(
        "SELECT username, first_name, last_name, email, is_superuser FROM auth_user WHERE id = ? LIMIT 1",
    )
    .bind(sess.user_id)
    .fetch_one(&st.pool)
    .await?;
    let uname: String = row.get("username");
    let fnm: String = row.get("first_name");
    let lnm: String = row.get("last_name");
    let email: String = row.get("email");
    let is_sup: bool = row.get("is_superuser");
    let nombre_completo = format!("{} {}", fnm.trim(), lnm.trim()).trim().to_string();
    let nombre_completo = if nombre_completo.is_empty() { uname.clone() } else { nombre_completo };
    let grupos: Vec<String> = sqlx::query_scalar(
        "SELECT g.name FROM auth_group g JOIN auth_user_groups ug ON ug.group_id = g.id WHERE ug.user_id = ? ORDER BY g.name ASC",
    )
    .bind(sess.user_id)
    .fetch_all(&st.pool)
    .await?;
    let user_initial = uname.chars().next().map(|c| c.to_uppercase().to_string()).unwrap_or_else(|| "K".into());
    let user_role = if is_sup { "Admin".to_string() } else { grupos.first().cloned().unwrap_or_else(|| "Usuario".into()) };
    let hist_rows = sqlx::query(
        "SELECT accion, modelo, COALESCE(objeto_repr, '') AS objeto_repr, COALESCE(ip, '') AS ip, fecha \
         FROM auditoria_registroauditoria WHERE usuario_id = ? ORDER BY fecha DESC LIMIT 25",
    )
    .bind(sess.user_id)
    .fetch_all(&st.pool)
    .await
    .unwrap_or_default();
    let historial: Vec<serde_json::Value> = hist_rows
        .into_iter()
        .map(|r| {
            let acc: String = r.try_get("accion").unwrap_or_default();
            let acc_disp = match acc.as_str() {
                "CREAR" => "Creó",
                "EDITAR" => "Editó",
                "ELIMINAR" => "Eliminó",
                other => other,
            };
            let dt: Option<chrono::NaiveDateTime> = r.try_get("fecha").ok().flatten();
            serde_json::json!({
                "accion": acc,
                "accion_display": acc_disp,
                "modelo": r.try_get::<String, _>("modelo").unwrap_or_default(),
                "objeto_repr": r.try_get::<String, _>("objeto_repr").unwrap_or_default(),
                "ip": r.try_get::<String, _>("ip").unwrap_or_default(),
                "fecha": dt.map(|d| d.format("%d/%m/%Y %H:%M").to_string()).unwrap_or_default(),
            })
        })
        .collect();

    let tmpl = st.tpl.get_template("usuarios/perfil.html").map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            user_id => sess.user_id,
            username => uname,
            full_name => nombre_completo,
            user_initial => user_initial,
            user_role => user_role,
            email => email,
            is_superuser => is_sup,
            grupos => grupos,
            historial => historial,
            operador_nombre => sess.operador_nombre,
            operador_color => sess.operador_color,
            operador_is_admin => sess.operador_is_admin,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

#[derive(Deserialize)]
struct PerfilPasswordForm {
    current_password: String,
    new_password: String,
    confirm_password: String,
}

async fn ui_perfil_password_post(
    State(st): State<AppState>,
    axum::Extension(sess): axum::Extension<AuthSession>,
    axum::Form(f): axum::Form<PerfilPasswordForm>,
) -> Result<Html<String>, ApiError> {
    if f.new_password.len() < 6 || f.new_password != f.confirm_password {
        return Ok(Html("<span class=\"text-rose-600 font-semibold\">Las contraseñas nuevas no coinciden (mín. 6 caracteres).</span>".to_string()));
    }
    let stored: String = sqlx::query_scalar("SELECT password FROM auth_user WHERE id = ? LIMIT 1")
        .bind(sess.user_id)
        .fetch_one(&st.pool)
        .await?;
    let cur = f.current_password.clone();
    let ok = tokio::task::spawn_blocking(move || koux_core::auth::verify_django_password(&cur, &stored))
        .await
        .map_err(anyhow::Error::from)?;
    if !ok {
        return Ok(Html("<span class=\"text-rose-600 font-semibold\">Contraseña actual incorrecta.</span>".to_string()));
    }
    let salt: String = format!(
        "{:012x}",
        chrono::Utc::now().timestamp_nanos_opt().unwrap_or(123456789012)
    )
    .chars()
    .take(12)
    .collect();
    let pw = f.new_password;
    let hash = tokio::task::spawn_blocking(move || koux_core::auth::hash_django_password(&pw, &salt, 870_000))
        .await
        .map_err(anyhow::Error::from)?;
    sqlx::query("UPDATE auth_user SET password = ? WHERE id = ?")
        .bind(&hash)
        .bind(sess.user_id)
        .execute(&st.pool)
        .await?;
    Ok(Html("<span class=\"text-emerald-600 font-semibold\">Contraseña actualizada (compatible Django PBKDF2-SHA256).</span>".to_string()))
}

#[derive(Deserialize)]
struct ToggleUsuarioForm {
    user_id: i32,
}

async fn ui_usuarios_toggle_post(
    State(st): State<AppState>,
    axum::Form(f): axum::Form<ToggleUsuarioForm>,
) -> Result<impl IntoResponse, ApiError> {
    sqlx::query("UPDATE auth_user SET is_active = NOT is_active WHERE id = ?")
        .bind(f.user_id)
        .execute(&st.pool)
        .await?;
    Ok(StatusCode::NO_CONTENT)
}

async fn ui_usuarios_toggle_by_id_post(
    State(st): State<AppState>,
    axum::Extension(sess): axum::Extension<AuthSession>,
    axum::extract::Path(id): axum::extract::Path<i64>,
) -> Result<Response, ApiError> {
    if id != sess.user_id as i64 {
        sqlx::query("UPDATE auth_user SET is_active = NOT is_active WHERE id = ? AND is_superuser = 0")
            .bind(id)
            .execute(&st.pool)
            .await?;
    }
    Ok(axum::response::Redirect::to("/usuarios").into_response())
}

async fn ui_usuarios_roles_eliminar_post(
    State(st): State<AppState>,
    axum::extract::Path(id): axum::extract::Path<i64>,
) -> Result<Response, ApiError> {
    sqlx::query("UPDATE usuarios_perfilusuario SET rol_id = NULL WHERE rol_id = ?")
        .bind(id)
        .execute(&st.pool)
        .await?;
    sqlx::query("DELETE FROM usuarios_rol WHERE id = ?")
        .bind(id)
        .execute(&st.pool)
        .await?;
    Ok(axum::response::Redirect::to("/usuarios/roles").into_response())
}

async fn avanzar_unidad_en_db(
    pool: &MySqlPool,
    unidad_id: i64,
    nuevo_estado: &str,
    taller_corte: Option<i64>,
    costo_corte: Option<Decimal>,
    taller_conf: Option<i64>,
    costo_conf: Option<Decimal>,
) -> Result<(), sqlx::Error> {
    match nuevo_estado {
        "CORTE" => {
            sqlx::query(
                "UPDATE produccion_unidadfisica \
                 SET estado_produccion = 'CORTE', \
                     taller_corte_id = COALESCE(?, taller_corte_id), \
                     costo_corte_real = COALESCE(?, costo_corte_real), \
                     fecha_corte = COALESCE(fecha_corte, NOW(6)), \
                     fecha_actualizacion = NOW(6) \
                 WHERE id = ? AND is_deleted = 0",
            )
            .bind(taller_corte)
            .bind(costo_corte)
            .bind(unidad_id)
            .execute(pool)
            .await?;
        }
        "CONFECCION" => {
            sqlx::query(
                "UPDATE produccion_unidadfisica \
                 SET estado_produccion = 'CONFECCION', \
                     taller_confeccion_id = COALESCE(?, taller_confeccion_id), \
                     costo_confeccion_real = COALESCE(?, costo_confeccion_real), \
                     fecha_confeccion = COALESCE(fecha_confeccion, NOW(6)), \
                     fecha_actualizacion = NOW(6) \
                 WHERE id = ? AND is_deleted = 0",
            )
            .bind(taller_conf)
            .bind(costo_conf)
            .bind(unidad_id)
            .execute(pool)
            .await?;
        }
        "STOCK" => {
            sqlx::query(
                "UPDATE produccion_unidadfisica \
                 SET estado_produccion = 'STOCK', \
                     fecha_stock = COALESCE(fecha_stock, NOW(6)), \
                     fecha_actualizacion = NOW(6) \
                 WHERE id = ? AND is_deleted = 0",
            )
            .bind(unidad_id)
            .execute(pool)
            .await?;
        }
        "VENDIDO" => {
            sqlx::query(
                "UPDATE produccion_unidadfisica \
                 SET estado_produccion = 'VENDIDO', \
                     fecha_vendido = COALESCE(fecha_vendido, NOW(6)), \
                     deposito_id = NULL, \
                     fecha_actualizacion = NOW(6) \
                 WHERE id = ? AND is_deleted = 0",
            )
            .bind(unidad_id)
            .execute(pool)
            .await?;
        }
        "PENDIENTE" | "CORTE_LISTO" => {
            sqlx::query(
                "UPDATE produccion_unidadfisica \
                 SET estado_produccion = ?, fecha_actualizacion = NOW(6) \
                 WHERE id = ? AND is_deleted = 0",
            )
            .bind(nuevo_estado)
            .bind(unidad_id)
            .execute(pool)
            .await?;
        }
        _ => {}
    }
    Ok(())
}

async fn ui_unidad_avanzar_post(
    State(st): State<AppState>,
    axum::extract::Path(id): axum::extract::Path<i64>,
    axum::Form(pairs): axum::Form<Vec<(String, String)>>,
) -> Result<Response, ApiError> {
    let mut fields: std::collections::HashMap<String, String> = std::collections::HashMap::new();
    for (k, v) in pairs {
        fields.insert(k, v);
    }
    let nuevo_estado = fields
        .get("nuevo_estado")
        .map(|s| s.trim().to_ascii_uppercase())
        .unwrap_or_default();
    let taller_corte = fields.get("taller_corte").and_then(|s| s.trim().parse::<i64>().ok());
    let costo_corte = fields.get("costo_corte").and_then(|s| koux_core::parse_ars_decimal(s));
    let taller_conf = fields.get("taller_confeccion").and_then(|s| s.trim().parse::<i64>().ok());
    let costo_conf = fields.get("costo_confeccion").and_then(|s| koux_core::parse_ars_decimal(s));
    if matches!(
        nuevo_estado.as_str(),
        "PENDIENTE" | "CORTE" | "CORTE_LISTO" | "CONFECCION" | "STOCK" | "VENDIDO"
    ) {
        avanzar_unidad_en_db(
            &st.pool,
            id,
            &nuevo_estado,
            taller_corte,
            costo_corte,
            taller_conf,
            costo_conf,
        )
        .await?;
        st.cache.invalidate(&[cache::CacheTag::Stock, cache::CacheTag::Modelos]);
    }
    let next = safe_next_url(fields.get("next").map(String::as_str), "/produccion/pipeline");
    Ok(axum::response::Redirect::to(&next).into_response())
}

async fn ui_pipeline_avanzar_bulk_post(
    State(st): State<AppState>,
    axum::Form(pairs): axum::Form<Vec<(String, String)>>,
) -> Result<Response, ApiError> {
    let mut unidad_ids: Vec<i64> = Vec::new();
    let mut fields: std::collections::HashMap<String, String> = std::collections::HashMap::new();
    for (k, v) in pairs {
        if k == "unidad_ids" {
            if let Ok(uid) = v.trim().parse::<i64>() {
                unidad_ids.push(uid);
            }
        } else {
            fields.insert(k, v);
        }
    }
    let nuevo_estado = fields
        .get("nuevo_estado")
        .map(|s| s.trim().to_ascii_uppercase())
        .unwrap_or_default();
    let taller_corte = fields.get("taller_corte").and_then(|s| s.trim().parse::<i64>().ok());
    let costo_corte = fields.get("costo_corte").and_then(|s| koux_core::parse_ars_decimal(s));
    let taller_conf = fields.get("taller_confeccion").and_then(|s| s.trim().parse::<i64>().ok());
    let costo_conf = fields.get("costo_confeccion").and_then(|s| koux_core::parse_ars_decimal(s));
    if !unidad_ids.is_empty()
        && matches!(
            nuevo_estado.as_str(),
            "PENDIENTE" | "CORTE" | "CORTE_LISTO" | "CONFECCION" | "STOCK" | "VENDIDO"
        )
    {
        for uid in unidad_ids {
            avanzar_unidad_en_db(
                &st.pool,
                uid,
                &nuevo_estado,
                taller_corte,
                costo_corte,
                taller_conf,
                costo_conf,
            )
            .await?;
        }
        st.cache.invalidate(&[cache::CacheTag::Stock, cache::CacheTag::Modelos]);
    }
    let next = safe_next_url(fields.get("next").map(String::as_str), "/produccion/pipeline");
    Ok(axum::response::Redirect::to(&next).into_response())
}

fn map_taller_unidad_json(r: &sqlx::mysql::MySqlRow) -> serde_json::Value {
    use sqlx::Row;
    let uid: i64 = r.get("id");
    let m_id: Option<i64> = r.get("modelo_id");
    let modelo = m_id.map(|mpk| {
        let genero_code: String = r.get::<Option<String>, _>("modelo_genero").unwrap_or_default();
        let gen_disp = match genero_code.as_str() {
            "M" => "Hombre",
            "F" => "Mujer",
            "U" => "Unisex",
            "A" => "Accesorios",
            _ => "",
        };
        serde_json::json!({
            "pk": mpk,
            "nombre": r.get::<Option<String>, _>("modelo_nombre").unwrap_or_default(),
            "talle": r.get::<Option<String>, _>("modelo_talle").unwrap_or_default(),
            "color": r.get::<Option<String>, _>("modelo_color").unwrap_or_default(),
            "genero": genero_code,
            "genero_display": gen_disp,
        })
    });
    let ped_id: Option<i64> = r.get("pedido_id");
    let pedido = ped_id.map(|ppk| {
        let cl_nom: Option<String> = r.get("pedido_cliente_nombre");
        serde_json::json!({
            "pk": ppk,
            "nombre_comprador": r.get::<Option<String>, _>("pedido_nombre_comprador").unwrap_or_default(),
            "notas": r.get::<Option<String>, _>("pedido_notas").unwrap_or_default(),
            "cliente": cl_nom.map(|n| serde_json::json!({ "nombre": n })),
        })
    });
    let tc_id: Option<i64> = r.get("taller_corte_id");
    let taller_corte = tc_id.map(|tpk| {
        serde_json::json!({
            "pk": tpk,
            "nombre": r.get::<Option<String>, _>("taller_corte_nombre").unwrap_or_default(),
        })
    });
    let tf_id: Option<i64> = r.get("taller_confeccion_id");
    let taller_confeccion = tf_id.map(|tpk| {
        serde_json::json!({
            "pk": tpk,
            "nombre": r.get::<Option<String>, _>("taller_confeccion_nombre").unwrap_or_default(),
        })
    });
    let rem_id: Option<i64> = r.try_get("remito_id").ok().flatten();
    let remito = rem_id.map(|rpk| serde_json::json!({ "pk": rpk }));
    let cc: Decimal = r.get("costo_corte_real");
    let cf: Decimal = r.get("costo_confeccion_real");
    let est_str: String = r.get("estado_produccion");
    let est_disp = match est_str.as_str() {
        "PENDIENTE" => "Pendiente de Inicio",
        "CORTE" => "En Taller de Corte",
        "CORTE_LISTO" => "Corte Listo en Stock",
        "CONFECCION" => "En Confección",
        "STOCK" => "En Stock Local",
        "VENDIDO" => "Vendido",
        "PERSONALIZADA" => "Personalizada/Pendiente",
        _ => &est_str,
    };
    serde_json::json!({
        "pk": uid,
        "estado_produccion": est_str,
        "get_estado_produccion_display": est_disp,
        "es_arreglo": r.get::<i8, _>("es_arreglo") != 0,
        "es_personalizada": r.get::<i8, _>("es_personalizada") != 0,
        "notas_medidas": r.get::<String, _>("notas_medidas"),
        "notas_produccion": r.get::<String, _>("notas_produccion"),
        "costo_corte_real": cc.to_string().parse::<f64>().unwrap_or(0.0),
        "costo_confeccion_real": cf.to_string().parse::<f64>().unwrap_or(0.0),
        "pagado_corte": r.get::<i8, _>("pagado_corte") != 0,
        "pagado_confeccion": r.get::<i8, _>("pagado_confeccion") != 0,
        "fecha_creacion": r.get::<Option<String>, _>("fecha_creacion").unwrap_or_default(),
        "fecha_corte": r.get::<Option<String>, _>("fecha_corte").unwrap_or_default(),
        "fecha_confeccion": r.get::<Option<String>, _>("fecha_confeccion").unwrap_or_default(),
        "fecha_pago_corte": r.get::<Option<String>, _>("fecha_pago_corte").unwrap_or_default(),
        "fecha_actualizacion": r.get::<Option<String>, _>("fecha_actualizacion").unwrap_or_default(),
        "modelo": modelo,
        "pedido": pedido,
        "taller_corte": taller_corte,
        "taller_confeccion": taller_confeccion,
        "remito": remito,
    })
}

async fn ui_talleres(
    State(st): State<AppState>,
    axum::Extension(sess): axum::Extension<AuthSession>,
    Query(params): Query<std::collections::HashMap<String, String>>,
) -> Result<Html<String>, ApiError> {
    use sqlx::Row;
    let q = params.get("q").map(|s| s.trim()).unwrap_or("").to_string();
    let taller_filter = params.get("taller").map(|s| s.trim()).unwrap_or("").to_string();
    let vista_filter = params.get("vista").map(|s| s.trim()).unwrap_or("").to_string();

    let (all_units, all_talleres, sug_rows) = tokio::try_join!(
        sqlx::query(
            "SELECT u.id, u.estado_produccion, COALESCE(u.es_arreglo, 0) AS es_arreglo, \
             COALESCE(u.es_personalizada, 0) AS es_personalizada, \
             COALESCE(CAST(u.notas_medidas AS CHAR), '') AS notas_medidas, \
             COALESCE(CAST(u.notas_produccion AS CHAR), '') AS notas_produccion, \
             COALESCE(u.costo_corte_real, 0) AS costo_corte_real, \
             COALESCE(u.costo_confeccion_real, 0) AS costo_confeccion_real, \
             COALESCE(u.pagado_corte, 0) AS pagado_corte, \
             COALESCE(u.pagado_confeccion, 0) AS pagado_confeccion, \
             DATE_FORMAT(DATE_SUB(u.fecha_creacion, INTERVAL 3 HOUR), '%d/%m/%Y') AS fecha_creacion, \
             DATE_FORMAT(DATE_SUB(u.fecha_corte, INTERVAL 3 HOUR), '%d/%m/%Y') AS fecha_corte, \
             DATE_FORMAT(DATE_SUB(u.fecha_confeccion, INTERVAL 3 HOUR), '%d/%m/%Y') AS fecha_confeccion, \
             DATE_FORMAT(DATE_SUB(u.fecha_pago_corte, INTERVAL 3 HOUR), '%d/%m/%Y') AS fecha_pago_corte, \
             DATE_FORMAT(DATE_SUB(u.fecha_actualizacion, INTERVAL 3 HOUR), '%d/%m/%Y') AS fecha_actualizacion, \
             u.modelo_id, m.nombre AS modelo_nombre, m.talle AS modelo_talle, m.color AS modelo_color, m.genero AS modelo_genero, \
             u.pedido_id, p.nombre_comprador AS pedido_nombre_comprador, COALESCE(CAST(p.notas AS CHAR), '') AS pedido_notas, \
             cl.nombre AS pedido_cliente_nombre, \
             u.taller_corte_id, tc.nombre AS taller_corte_nombre, \
             u.taller_confeccion_id, tf.nombre AS taller_confeccion_nombre \
             FROM produccion_unidadfisica u \
             LEFT JOIN produccion_modelo m ON m.id = u.modelo_id \
             LEFT JOIN ventas_pedido p ON p.id = u.pedido_id \
             LEFT JOIN ventas_cliente cl ON cl.id = p.cliente_id \
             LEFT JOIN produccion_taller tc ON tc.id = u.taller_corte_id \
             LEFT JOIN produccion_taller tf ON tf.id = u.taller_confeccion_id \
             WHERE u.is_deleted = 0 AND u.estado_produccion IN ('PENDIENTE','CORTE','CORTE_LISTO','CONFECCION') \
             ORDER BY u.id ASC"
        )
        .fetch_all(&st.pool),
        sqlx::query(
            "SELECT id, nombre, tipo, COALESCE(precio_estandar_corte, 0) AS precio_estandar_corte, \
             COALESCE(precio_estandar_confeccion, 0) AS precio_estandar_confeccion \
             FROM produccion_taller WHERE is_deleted = 0 ORDER BY nombre ASC"
        )
        .fetch_all(&st.pool),
        sqlx::query(
            "SELECT m.id, m.nombre, m.talle, m.color, \
                    CAST(SUM(CASE WHEN u.estado_produccion = 'VENDIDO' AND u.es_arreglo = 0 AND sci.id IS NULL THEN 1 ELSE 0 END) AS SIGNED) AS vendidos, \
                    CAST(SUM(CASE WHEN u.estado_produccion IN ('PENDIENTE','CORTE','CORTE_LISTO','CONFECCION') THEN 1 ELSE 0 END) AS SIGNED) AS en_prod, \
                    CAST(SUM(CASE WHEN u.estado_produccion IN ('PENDIENTE','CORTE','CORTE_LISTO') THEN 1 ELSE 0 END) AS SIGNED) AS corte_cnt, \
                    CAST(SUM(CASE WHEN u.estado_produccion = 'CONFECCION' THEN 1 ELSE 0 END) AS SIGNED) AS conf_cnt, \
                    CAST(SUM(CASE WHEN u.estado_produccion = 'STOCK' THEN 1 ELSE 0 END) AS SIGNED) AS stock_cnt \
             FROM produccion_unidadfisica u \
             JOIN produccion_modelo m ON m.id = u.modelo_id \
             LEFT JOIN produccion_sugerenciacorteignorada sci ON sci.unidad_vendida_id = u.id \
             WHERE u.is_deleted = 0 AND m.is_deleted = 0 \
             GROUP BY m.id, m.nombre, m.talle, m.color"
        )
        .fetch_all(&st.pool),
    )?;

    let q_low = q.to_lowercase();
    let tf_id: Option<i64> = taller_filter.parse().ok();

    let mut unidades_pendientes_corte: Vec<serde_json::Value> = Vec::new();
    let mut unidades_en_corte: Vec<serde_json::Value> = Vec::new();
    let mut unidades_corte_listo: Vec<serde_json::Value> = Vec::new();
    let mut unidades_en_confeccion: Vec<serde_json::Value> = Vec::new();

    let mut taller_counts: std::collections::HashMap<i64, usize> = std::collections::HashMap::new();
    for r in &all_units {
        let est: String = r.get("estado_produccion");
        if matches!(est.as_str(), "CORTE" | "CORTE_LISTO") {
            if let Some(tc_id) = r.get::<Option<i64>, _>("taller_corte_id") {
                *taller_counts.entry(tc_id).or_default() += 1;
            }
        } else if est == "CONFECCION" {
            if let Some(tf_id) = r.get::<Option<i64>, _>("taller_confeccion_id") {
                *taller_counts.entry(tf_id).or_default() += 1;
            }
        }
        if let Some(tid) = tf_id {
            let tc: Option<i64> = r.get("taller_corte_id");
            let tf: Option<i64> = r.get("taller_confeccion_id");
            if tc != Some(tid) && tf != Some(tid) {
                continue;
            }
        }
        if !q_low.is_empty() {
            let m_nom: String = r.get::<Option<String>, _>("modelo_nombre").unwrap_or_default().to_lowercase();
            let m_col: String = r.get::<Option<String>, _>("modelo_color").unwrap_or_default().to_lowercase();
            let m_tal: String = r.get::<Option<String>, _>("modelo_talle").unwrap_or_default().to_lowercase();
            let p_comp: String = r.get::<Option<String>, _>("pedido_nombre_comprador").unwrap_or_default().to_lowercase();
            let uid_s = r.get::<i64, _>("id").to_string();
            if !m_nom.contains(&q_low) && !m_col.contains(&q_low) && !m_tal.contains(&q_low) && !p_comp.contains(&q_low) && !uid_s.contains(&q_low) {
                continue;
            }
        }
        let est: String = r.get("estado_produccion");
        let val = map_taller_unidad_json(r);
        match est.as_str() {
            "PENDIENTE" => unidades_pendientes_corte.push(val),
            "CORTE" => unidades_en_corte.push(val),
            "CORTE_LISTO" => unidades_corte_listo.push(val),
            "CONFECCION" => unidades_en_confeccion.push(val),
            _ => {}
        }
    }

    let total_sin_corte = unidades_pendientes_corte.len();
    let total_sin_confeccion = unidades_corte_listo.len();
    let total_en_proceso = total_sin_corte + unidades_en_corte.len() + total_sin_confeccion + unidades_en_confeccion.len();

    let mut talleres_corte: Vec<serde_json::Value> = Vec::new();
    let mut talleres_confeccion: Vec<serde_json::Value> = Vec::new();
    let mut talleres_badge: Vec<serde_json::Value> = Vec::new();
    for r in &all_talleres {
        let id: i64 = r.get("id");
        let nombre: String = r.get("nombre");
        let tipo: String = r.get("tipo");
        let pc: Decimal = r.get("precio_estandar_corte");
        let pf: Decimal = r.get("precio_estandar_confeccion");
        let cnt = taller_counts.get(&id).copied().unwrap_or(0);
        let obj = serde_json::json!({
            "pk": id,
            "nombre": nombre,
            "tipo": tipo,
            "count": cnt,
            "precio_estandar_corte": pc.to_string(),
            "precio_estandar_confeccion": pf.to_string(),
        });
        if cnt > 0 {
            talleres_badge.push(obj.clone());
        }
        if tipo == "CORTE" || tipo == "AMBOS" {
            talleres_corte.push(obj.clone());
        }
        if tipo == "CONFECCION" || tipo == "AMBOS" {
            talleres_confeccion.push(obj);
        }
    }

    let mut sugerencias: Vec<serde_json::Value> = sug_rows
        .iter()
        .filter_map(|r| {
            let v: i64 = r.get("vendidos");
            let p: i64 = r.get("en_prod");
            if v <= p {
                return None;
            }
            let st_cnt: i64 = r.get("stock_cnt");
            let c_cnt: i64 = r.get("corte_cnt");
            let cf_cnt: i64 = r.get("conf_cnt");
            Some(serde_json::json!({
                "modelo": {
                    "pk": r.get::<i64, _>("id"),
                    "nombre": r.get::<String, _>("nombre"),
                    "talle": r.get::<String, _>("talle"),
                    "color": r.get::<String, _>("color"),
                },
                "cantidad": v - p,
                "stock_count": st_cnt,
                "corte_count": c_cnt,
                "confeccion_count": cf_cnt,
                "tiene_existencias": (st_cnt + c_cnt + cf_cnt) > 0,
            }))
        })
        .collect();
    sugerencias.sort_by(|a, b| b["cantidad"].as_i64().unwrap_or(0).cmp(&a["cantidad"].as_i64().unwrap_or(0)));

    let tmpl = st.tpl.get_template("produccion/talleres.html").map_err(anyhow::Error::from)?;
    let html = tmpl.render(minijinja::context!(
        app_name => "Koux Flexible",
        username => sess.username,
        q => q,
        taller_filter => taller_filter,
        vista_filter => vista_filter,
        total_en_proceso => total_en_proceso,
        total_sin_corte => total_sin_corte,
        total_sin_confeccion => total_sin_confeccion,
        talleres_badge => talleres_badge,
        unidades_pendientes_corte => unidades_pendientes_corte,
        unidades_en_corte => unidades_en_corte,
        unidades_corte_listo => unidades_corte_listo,
        unidades_en_confeccion => unidades_en_confeccion,
        talleres_corte => talleres_corte,
        talleres_confeccion => talleres_confeccion,
        sugerencias => sugerencias,
    )).map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

async fn ui_talleres_post(
    State(st): State<AppState>,
    axum::Form(pairs): axum::Form<Vec<(String, String)>>,
) -> Result<Response, ApiError> {
    let has = |k: &str| pairs.iter().any(|(pk, _)| pk == k);
    let get_one = |k: &str| pairs.iter().find(|(pk, _)| pk == k).map(|(_, v)| v.trim().to_string()).unwrap_or_default();
    let unit_ids: Vec<i64> = pairs.iter().filter(|(k, _)| k == "unidad_ids").filter_map(|(_, v)| v.trim().parse().ok()).collect();

    if has("confirmar_sugerencia") {
        if let Ok(mid) = get_one("modelo_id").parse::<i64>() {
            sqlx::query(
                "INSERT INTO produccion_unidadfisica (modelo_id, estado_produccion, es_personalizada, es_arreglo, notas_medidas, notas_produccion, costo_corte_real, costo_confeccion_real, pagado_corte, pagado_confeccion, fecha_creacion, fecha_actualizacion, is_deleted) \
                 VALUES (?, 'PENDIENTE', 0, 0, '', '', 0, 0, 0, 0, NOW(6), NOW(6), 0)",
            )
            .bind(mid)
            .execute(&st.pool)
            .await?;
        }
    } else if has("asignar_corte") && !unit_ids.is_empty() {
        if let Ok(tid) = get_one("taller_corte_id").parse::<i64>() {
            let std_c: Decimal = sqlx::query_scalar("SELECT COALESCE(precio_estandar_corte, 0) FROM produccion_taller WHERE id = ?")
                .bind(tid).fetch_optional(&st.pool).await?.unwrap_or(Decimal::ZERO);
            for uid in unit_ids {
                sqlx::query("UPDATE produccion_unidadfisica SET estado_produccion = 'CORTE', taller_corte_id = ?, costo_corte_real = ?, fecha_corte = NOW() WHERE id = ? AND estado_produccion = 'PENDIENTE'")
                    .bind(tid).bind(std_c).bind(uid).execute(&st.pool).await?;
            }
        }
    } else if has("asignar_confeccion") {
        if let (Ok(uid), Ok(tid)) = (get_one("unidad_id").parse::<i64>(), get_one("taller_confeccion_id").parse::<i64>()) {
            let std_f: Decimal = sqlx::query_scalar("SELECT COALESCE(precio_estandar_confeccion, 0) FROM produccion_taller WHERE id = ?")
                .bind(tid).fetch_optional(&st.pool).await?.unwrap_or(Decimal::ZERO);
            sqlx::query("UPDATE produccion_unidadfisica SET estado_produccion = 'CONFECCION', taller_confeccion_id = ?, costo_confeccion_real = ?, fecha_confeccion = NOW() WHERE id = ?")
                .bind(tid).bind(std_f).bind(uid).execute(&st.pool).await?;
        }
    } else if has("confirmar_stock") && !unit_ids.is_empty() {
        let mut pedidos_tocados: std::collections::HashSet<i64> = std::collections::HashSet::new();
        for uid in unit_ids {
            sqlx::query("UPDATE produccion_unidadfisica SET estado_produccion = 'STOCK', fecha_stock = COALESCE(fecha_stock, NOW(6)), fecha_actualizacion = NOW(6) WHERE id = ? AND estado_produccion = 'CONFECCION'")
                .bind(uid).execute(&st.pool).await?;
            if let Some(pid) = sqlx::query_scalar::<_, Option<i64>>(
                "SELECT pedido_id FROM produccion_unidadfisica WHERE id = ? AND is_deleted = 0 LIMIT 1",
            )
            .bind(uid)
            .fetch_optional(&st.pool)
            .await?
            .flatten()
            {
                pedidos_tocados.insert(pid);
            }
        }
        if !pedidos_tocados.is_empty() {
            let listo_id: Option<i64> = sqlx::query_scalar(
                "SELECT id FROM ventas_estadopedido WHERE LOWER(nombre) = 'listo para entregar' AND is_deleted = 0 LIMIT 1",
            )
            .fetch_optional(&st.pool)
            .await?;
            if let Some(l_id) = listo_id {
                for pid in pedidos_tocados {
                    let pendientes: i64 = sqlx::query_scalar(
                        "SELECT COUNT(*) FROM produccion_unidadfisica \
                         WHERE is_deleted = 0 AND pedido_id = ? AND estado_produccion NOT IN ('STOCK', 'VENDIDO')",
                    )
                    .bind(pid)
                    .fetch_one(&st.pool)
                    .await?;
                    if pendientes == 0 {
                        sqlx::query(
                            "UPDATE ventas_pedido p \
                             LEFT JOIN ventas_estadopedido ep ON ep.id = p.estado_logistico_id \
                             SET p.estado_logistico_id = ? \
                             WHERE p.id = ? AND p.is_deleted = 0 AND LOWER(COALESCE(ep.nombre, '')) != 'finalizado'",
                        )
                        .bind(l_id)
                        .bind(pid)
                        .execute(&st.pool)
                        .await?;
                    }
                }
            }
        }
        st.cache.invalidate(&[cache::CacheTag::Stock, cache::CacheTag::Modelos, cache::CacheTag::Talleres, cache::CacheTag::Ventas, cache::CacheTag::Pedidos]);
    } else if has("revertir_corte") && !unit_ids.is_empty() {
        for uid in unit_ids {
            sqlx::query("UPDATE produccion_unidadfisica SET estado_produccion = 'PENDIENTE', taller_corte_id = NULL, costo_corte_real = 0, fecha_corte = NULL WHERE id = ? AND estado_produccion = 'CORTE'")
                .bind(uid).execute(&st.pool).await?;
        }
    } else if has("revertir_confeccion") && !unit_ids.is_empty() {
        for uid in unit_ids {
            sqlx::query("UPDATE produccion_unidadfisica SET estado_produccion = 'CORTE_LISTO', taller_confeccion_id = NULL, costo_confeccion_real = 0, fecha_confeccion = NULL WHERE id = ? AND estado_produccion = 'CONFECCION'")
                .bind(uid).execute(&st.pool).await?;
        }
    }
    Ok(axum::response::Redirect::to("/talleres").into_response())
}

async fn ui_partials_talleres_menu(State(st): State<AppState>) -> Result<Html<String>, ApiError> {
    use sqlx::Row;
    let rows = sqlx::query(
        "SELECT id, nombre, tipo FROM produccion_taller WHERE is_deleted = 0 ORDER BY nombre ASC",
    )
    .fetch_all(&st.pool)
    .await?;
    let mut out = String::new();
    for r in &rows {
        let id: i64 = r.get("id");
        let nombre: String = r.get("nombre");
        let tipo: String = r.get("tipo");
        let dot = match tipo.as_str() {
            "CORTE" => "bg-amber-400",
            "CONFECCION" => "bg-blue-400",
            _ => "bg-indigo-400",
        };
        out.push_str(&format!(
            "<a href=\"/talleres/{id}\" class=\"group flex items-center gap-2 px-3 py-2 text-[13px] rounded-r-lg transition-all duration-150 -ml-[2px] border-l-2 border-transparent text-slate-500 hover:border-indigo-400/50 hover:bg-slate-800 hover:text-white\"><span class=\"w-1.5 h-1.5 rounded-full shrink-0 {dot}\"></span><span class=\"truncate\">{nombre}</span></a>"
        ));
    }
    Ok(Html(out))
}

async fn ui_taller_detail(
    State(st): State<AppState>,
    axum::Extension(sess): axum::Extension<AuthSession>,
    axum::extract::Path(id): axum::extract::Path<i64>,
    Query(q): Query<std::collections::HashMap<String, String>>,
) -> Result<Html<String>, ApiError> {
    use sqlx::Row;
    let seccion_filter = q.get("seccion").map(|s| s.trim()).unwrap_or("").to_string();
    let trow = sqlx::query(
        "SELECT id, nombre, tipo, COALESCE(contacto, '') AS contacto, COALESCE(direccion, '') AS direccion, \
                COALESCE(precio_estandar_corte, 0) AS precio_estandar_corte, \
                COALESCE(precio_estandar_confeccion, 0) AS precio_estandar_confeccion \
         FROM produccion_taller WHERE id = ? AND is_deleted = 0 LIMIT 1",
    )
    .bind(id)
    .fetch_optional(&st.pool)
    .await?
    .ok_or_else(|| ApiError(anyhow::anyhow!("Taller no encontrado")))?;

    let taller_tipo: String = trow.get("tipo");
    let taller_tipo_disp = match taller_tipo.as_str() {
        "CORTE" => "Corte",
        "CONFECCION" => "Confección",
        _ => "Ambos",
    };
    let taller = serde_json::json!({
        "pk": trow.get::<i64, _>("id"),
        "nombre": trow.get::<String, _>("nombre"),
        "tipo": taller_tipo,
        "get_tipo_display": taller_tipo_disp,
        "contacto": trow.get::<String, _>("contacto"),
        "direccion": trow.get::<String, _>("direccion"),
        "precio_estandar_corte": trow.get::<Decimal, _>("precio_estandar_corte").to_string(),
        "precio_estandar_confeccion": trow.get::<Decimal, _>("precio_estandar_confeccion").to_string(),
    });

    let base_select = "SELECT u.id, u.estado_produccion, COALESCE(u.es_arreglo, 0) AS es_arreglo, \
             COALESCE(u.es_personalizada, 0) AS es_personalizada, \
             COALESCE(CAST(u.notas_medidas AS CHAR), '') AS notas_medidas, \
             COALESCE(CAST(u.notas_produccion AS CHAR), '') AS notas_produccion, \
             COALESCE(u.costo_corte_real, 0) AS costo_corte_real, \
             COALESCE(u.costo_confeccion_real, 0) AS costo_confeccion_real, \
             COALESCE(u.pagado_corte, 0) AS pagado_corte, \
             COALESCE(u.pagado_confeccion, 0) AS pagado_confeccion, \
             DATE_FORMAT(DATE_SUB(u.fecha_creacion, INTERVAL 3 HOUR), '%d/%m/%Y') AS fecha_creacion, \
             DATE_FORMAT(DATE_SUB(u.fecha_corte, INTERVAL 3 HOUR), '%d/%m/%Y') AS fecha_corte, \
             DATE_FORMAT(DATE_SUB(u.fecha_confeccion, INTERVAL 3 HOUR), '%d/%m/%Y') AS fecha_confeccion, \
             DATE_FORMAT(DATE_SUB(u.fecha_pago_corte, INTERVAL 3 HOUR), '%d/%m/%Y') AS fecha_pago_corte, \
             DATE_FORMAT(DATE_SUB(u.fecha_actualizacion, INTERVAL 3 HOUR), '%d/%m/%Y') AS fecha_actualizacion, \
             u.modelo_id, m.nombre AS modelo_nombre, m.talle AS modelo_talle, m.color AS modelo_color, m.genero AS modelo_genero, \
             u.pedido_id, p.nombre_comprador AS pedido_nombre_comprador, COALESCE(CAST(p.notas AS CHAR), '') AS pedido_notas, \
             cl.nombre AS pedido_cliente_nombre, \
             u.taller_corte_id, tc.nombre AS taller_corte_nombre, \
             u.taller_confeccion_id, tf.nombre AS taller_confeccion_nombre, \
             ru_last.remitotaller_id AS remito_id \
             FROM produccion_unidadfisica u \
             LEFT JOIN produccion_modelo m ON m.id = u.modelo_id \
             LEFT JOIN ventas_pedido p ON p.id = u.pedido_id \
             LEFT JOIN ventas_cliente cl ON cl.id = p.cliente_id \
             LEFT JOIN produccion_taller tc ON tc.id = u.taller_corte_id \
             LEFT JOIN produccion_taller tf ON tf.id = u.taller_confeccion_id \
             LEFT JOIN (SELECT unidadfisica_id, MAX(remitotaller_id) AS remitotaller_id FROM produccion_remitotaller_unidades GROUP BY unidadfisica_id) ru_last ON ru_last.unidadfisica_id = u.id ";

    let sql_active = format!(
        "{base_select} WHERE u.is_deleted = 0 AND ((u.taller_corte_id = ? AND (u.estado_produccion IN ('CORTE','CORTE_LISTO') OR u.pagado_corte = 0)) \
          OR (u.taller_confeccion_id = ? AND (u.estado_produccion = 'CONFECCION' OR (u.pagado_confeccion = 0 AND u.estado_produccion IN ('STOCK','VENDIDO','PERSONALIZADA'))))) \
         ORDER BY u.fecha_creacion ASC LIMIT 300"
    );
    let sql_comp = format!(
        "{base_select} WHERE u.is_deleted = 0 AND ((u.taller_corte_id = ? AND u.estado_produccion NOT IN ('CORTE','CORTE_LISTO')) \
          OR (u.taller_confeccion_id = ? AND u.estado_produccion != 'CONFECCION')) \
         ORDER BY CASE WHEN u.estado_produccion IN ('PENDIENTE','CORTE','CORTE_LISTO','CONFECCION') THEN 0 ELSE 1 END ASC, u.fecha_actualizacion DESC LIMIT 20"
    );

    let (active_rows, comp_rows, talleres_conf_rows, pago_rows, remito_rows) = tokio::try_join!(
        sqlx::query(&sql_active).bind(id).bind(id).fetch_all(&st.pool),
        sqlx::query(&sql_comp).bind(id).bind(id).fetch_all(&st.pool),
        sqlx::query(
            "SELECT id, nombre, COALESCE(precio_estandar_confeccion, 0) AS precio_estandar_confeccion \
             FROM produccion_taller WHERE is_deleted = 0 AND tipo IN ('CONFECCION', 'AMBOS') ORDER BY nombre ASC"
        ).fetch_all(&st.pool),
        sqlx::query(
            "SELECT p.id, DATE_FORMAT(DATE_SUB(p.fecha, INTERVAL 3 HOUR), '%d/%m/%Y %H:%i') AS fecha, \
                    p.tipo, p.monto_total, COALESCE(CAST(p.notas AS CHAR), '') AS notas, \
                    p.remito_taller_id, COALESCE(u.username, '—') AS user_name \
             FROM produccion_pagotaller p \
             LEFT JOIN auth_user u ON u.id = p.registrado_por_id \
             WHERE p.taller_id = ? AND p.fecha >= DATE_SUB(NOW(), INTERVAL 30 DAY) \
             ORDER BY p.fecha DESC LIMIT 20"
        ).bind(id).fetch_all(&st.pool),
        sqlx::query(
            "SELECT r.id, r.tipo, r.fecha AS raw_fecha, \
                    DATE_FORMAT(DATE_SUB(r.fecha, INTERVAL 3 HOUR), '%d/%m/%Y %H:%i') AS fecha, \
                    DATE_FORMAT(DATE_SUB(r.fecha, INTERVAL 3 HOUR), '%Y-%m') AS ym, \
                    COALESCE(CAST(r.notas AS CHAR), '') AS notas, \
                    COALESCE(u.username, '—') AS user_name, \
                    CAST(COALESCE(ruc.unidades_count, 0) AS SIGNED) AS unidades_count, \
                    COALESCE(pgs.monto_pagos, 0) AS monto_pagos \
             FROM produccion_remitotaller r \
             LEFT JOIN auth_user u ON u.id = r.registrado_por_id \
             LEFT JOIN (SELECT remitotaller_id, COUNT(*) AS unidades_count FROM produccion_remitotaller_unidades GROUP BY remitotaller_id) ruc ON ruc.remitotaller_id = r.id \
             LEFT JOIN (SELECT remito_taller_id, SUM(monto_total) AS monto_pagos FROM produccion_pagotaller WHERE remito_taller_id IS NOT NULL GROUP BY remito_taller_id) pgs ON pgs.remito_taller_id = r.id \
             WHERE r.taller_id = ? ORDER BY r.fecha DESC, r.id DESC LIMIT 80"
        ).bind(id).fetch_all(&st.pool),
    )?;

    let mut en_corte: Vec<serde_json::Value> = Vec::new();
    let mut cortes_listos: Vec<serde_json::Value> = Vec::new();
    let mut en_confeccion: Vec<serde_json::Value> = Vec::new();
    let mut cortes_pendientes_pago: Vec<serde_json::Value> = Vec::new();
    let mut confecciones_pendientes_pago: Vec<serde_json::Value> = Vec::new();
    let mut deuda_corte_pendiente = Decimal::ZERO;
    let mut deuda_confeccion_pendiente = Decimal::ZERO;

    for r in &active_rows {
        let tc_id: Option<i64> = r.get("taller_corte_id");
        let tf_id: Option<i64> = r.get("taller_confeccion_id");
        let est: String = r.get("estado_produccion");
        let pag_corte: bool = r.get::<i8, _>("pagado_corte") != 0;
        let pag_conf: bool = r.get::<i8, _>("pagado_confeccion") != 0;
        let cc: Decimal = r.get("costo_corte_real");
        let cf: Decimal = r.get("costo_confeccion_real");
        let val = map_taller_unidad_json(r);

        if matches!(taller_tipo.as_str(), "CORTE" | "AMBOS") && tc_id == Some(id) {
            if est == "CORTE" {
                en_corte.push(val.clone());
            } else if est == "CORTE_LISTO" {
                cortes_listos.push(val.clone());
            }
            if !pag_corte && est != "CORTE" {
                deuda_corte_pendiente += cc;
                cortes_pendientes_pago.push(val.clone());
            }
        }
        if matches!(taller_tipo.as_str(), "CONFECCION" | "AMBOS") && tf_id == Some(id) {
            if est == "CONFECCION" {
                en_confeccion.push(val.clone());
                if !pag_conf {
                    deuda_confeccion_pendiente += cf;
                    confecciones_pendientes_pago.push(val.clone());
                }
            } else if matches!(est.as_str(), "STOCK" | "VENDIDO" | "PERSONALIZADA") && !pag_conf {
                deuda_confeccion_pendiente += cf;
                confecciones_pendientes_pago.push(val);
            }
        }
    }

    let completadas: Vec<serde_json::Value> = comp_rows.iter().map(map_taller_unidad_json).collect();
    let completadas_total: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM produccion_unidadfisica u \
         WHERE u.is_deleted = 0 AND ((u.taller_corte_id = ? AND u.estado_produccion NOT IN ('CORTE','CORTE_LISTO')) \
           OR (u.taller_confeccion_id = ? AND u.estado_produccion != 'CONFECCION'))",
    )
    .bind(id)
    .bind(id)
    .fetch_one(&st.pool)
    .await
    .unwrap_or(completadas.len() as i64);

    let h_page: usize = q.get("historial_page").and_then(|s| s.parse().ok()).unwrap_or(1).max(1);
    let h_per_page: usize = 5;
    let h_num_pages = ((completadas_total.max(0) as f64) / (h_per_page as f64)).ceil().max(1.0) as usize;
    let h_page = h_page.min(h_num_pages);
    let h_start = (h_page - 1) * h_per_page;
    let h_end = (h_start + h_per_page).min(completadas.len());
    let completadas_slice: Vec<serde_json::Value> = if h_start < completadas.len() {
        completadas[h_start..h_end].to_vec()
    } else {
        Vec::new()
    };
    let completadas_page = serde_json::json!({
        "number": h_page,
        "has_other_pages": h_num_pages > 1,
        "has_previous": h_page > 1,
        "has_next": h_page < h_num_pages,
        "previous_page_number": h_page.saturating_sub(1).max(1),
        "next_page_number": (h_page + 1).min(h_num_pages),
        "paginator": { "num_pages": h_num_pages },
    });

    let talleres_confeccion: Vec<serde_json::Value> = talleres_conf_rows
        .iter()
        .map(|r| {
            serde_json::json!({
                "pk": r.get::<i64, _>("id"),
                "nombre": r.get::<String, _>("nombre"),
                "precio_estandar_confeccion": r.get::<Decimal, _>("precio_estandar_confeccion").to_string(),
            })
        })
        .collect();

    let mut historial_pagos: Vec<serde_json::Value> = Vec::new();
    for r in &pago_rows {
        let pid: i64 = r.get("id");
        let p_units = sqlx::query(
            "SELECT uf.id, m.nombre AS m_nombre, m.talle AS m_talle, m.color AS m_color \
             FROM produccion_pagotaller_unidades pu \
             JOIN produccion_unidadfisica uf ON uf.id = pu.unidadfisica_id \
             LEFT JOIN produccion_modelo m ON m.id = uf.modelo_id \
             WHERE pu.pagotaller_id = ? LIMIT 15",
        )
        .bind(pid)
        .fetch_all(&st.pool)
        .await
        .unwrap_or_default();
        let units_json: Vec<serde_json::Value> = p_units.iter().map(|ur| {
            let m_nom: Option<String> = ur.get("m_nombre");
            serde_json::json!({
                "pk": ur.get::<i64, _>("id"),
                "modelo": m_nom.map(|n| serde_json::json!({
                    "nombre": n,
                    "talle": ur.get::<Option<String>, _>("m_talle").unwrap_or_default(),
                    "color": ur.get::<Option<String>, _>("m_color").unwrap_or_default(),
                })),
            })
        }).collect();
        let rem_id: Option<i64> = r.get("remito_taller_id");
        let tipo_p: String = r.get("tipo");
        historial_pagos.push(serde_json::json!({
            "pk": pid,
            "fecha": r.get::<Option<String>, _>("fecha").unwrap_or_default(),
            "tipo": tipo_p,
            "get_tipo_display": if tipo_p == "CORTE" { "Corte" } else { "Confección" },
            "monto_total": r.get::<Decimal, _>("monto_total").to_string(),
            "notas": r.get::<String, _>("notas"),
            "registrado_por_username": r.get::<String, _>("user_name"),
            "remito_taller": rem_id.map(|rid| serde_json::json!({ "pk": rid })),
            "unidades": units_json,
        }));
    }
    let historial_pagos_total = historial_pagos.len();

    let meses_es = ["", "Enero", "Febrero", "Marzo", "Abril", "Mayo", "Junio", "Julio", "Agosto", "Septiembre", "Octubre", "Noviembre", "Diciembre"];
    let mut rem_map: std::collections::BTreeMap<String, (String, Vec<serde_json::Value>)> = std::collections::BTreeMap::new();
    for r in &remito_rows {
        let ym: String = r.get::<Option<String>, _>("ym").unwrap_or_else(|| "2026-01".to_string());
        let mut parts = ym.split('-');
        let yr = parts.next().unwrap_or("2026");
        let mo: usize = parts.next().and_then(|m| m.parse().ok()).unwrap_or(1).clamp(1, 12);
        let mes_anio = format!("{} {}", meses_es[mo], yr.get(2..).unwrap_or(yr));
        let tipo_r: String = r.get("tipo");
        let r_obj = serde_json::json!({
            "pk": r.get::<i64, _>("id"),
            "tipo": tipo_r,
            "get_tipo_display": if tipo_r == "CORTE" { "Corte" } else { "Confección" },
            "fecha": r.get::<Option<String>, _>("fecha").unwrap_or_default(),
            "notas": r.get::<String, _>("notas"),
            "registrado_por_username": r.get::<String, _>("user_name"),
            "unidades_count": r.get::<i64, _>("unidades_count"),
            "monto_pagos_taller": r.get::<Decimal, _>("monto_pagos").to_string().parse::<f64>().unwrap_or(0.0),
        });
        rem_map.entry(ym).or_insert_with(|| (mes_anio, Vec::new())).1.push(r_obj);
    }
    let mut remitos_por_mes: Vec<serde_json::Value> = Vec::new();
    for (_ym, (mes_anio, rems)) in rem_map.into_iter().rev() {
        let cnt = rems.len();
        remitos_por_mes.push(serde_json::json!({
            "mes_anio": mes_anio,
            "remitos": rems,
            "count": cnt,
        }));
    }
    let remitos_taller_total = remito_rows.len();

    let tmpl = st.tpl.get_template("produccion/taller_detail.html").map_err(anyhow::Error::from)?;
    let html = tmpl.render(minijinja::context!(
        app_name => "Koux Flexible",
        username => sess.username,
        taller => taller,
        en_corte => en_corte,
        cortes_listos => cortes_listos,
        en_confeccion => en_confeccion,
        cortes_pendientes_pago => cortes_pendientes_pago,
        deuda_corte_pendiente => deuda_corte_pendiente.to_string(),
        total_cortes_pendientes => deuda_corte_pendiente.to_string(),
        confecciones_pendientes_pago => confecciones_pendientes_pago,
        deuda_confeccion_pendiente => deuda_confeccion_pendiente.to_string(),
        total_confecciones_pendientes => deuda_confeccion_pendiente.to_string(),
        completadas => completadas_slice,
        completadas_page => completadas_page,
        talleres_confeccion => talleres_confeccion,
        historial_pagos => historial_pagos,
        historial_pagos_total => historial_pagos_total,
        remitos_por_mes => remitos_por_mes,
        remitos_taller_total => remitos_taller_total,
        completadas_total => completadas_total,
        seccion_filter => seccion_filter,
    )).map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

async fn ui_taller_detail_post(
    State(st): State<AppState>,
    axum::Extension(sess): axum::Extension<AuthSession>,
    axum::extract::Path(id): axum::extract::Path<i64>,
    axum::Form(pairs): axum::Form<Vec<(String, String)>>,
) -> Result<Response, ApiError> {
    let has = |k: &str| pairs.iter().any(|(pk, _)| pk == k);
    let get_one = |k: &str| pairs.iter().find(|(pk, _)| pk == k).map(|(_, v)| v.trim().to_string()).unwrap_or_default();
    let unit_ids: Vec<i64> = pairs.iter().filter(|(k, _)| k == "unidad_ids").filter_map(|(_, v)| v.trim().parse().ok()).collect();

    if has("unidad_pagada") {
        if let Ok(uid) = get_one("unidad_id").parse::<i64>() {
            match get_one("tipo_pago").as_str() {
                "corte" => {
                    sqlx::query("UPDATE produccion_unidadfisica SET pagado_corte = 1, fecha_pago_corte = NOW() WHERE id = ?")
                        .bind(uid).execute(&st.pool).await?;
                }
                "confeccion" => {
                    sqlx::query("UPDATE produccion_unidadfisica SET pagado_confeccion = 1, fecha_pago_confeccion = NOW() WHERE id = ?")
                        .bind(uid).execute(&st.pool).await?;
                }
                _ => {}
            }
        }
    } else if has("bulk_pagar_corte") && !unit_ids.is_empty() {
        let mut total = Decimal::ZERO;
        for uid in &unit_ids {
            let c: Decimal = sqlx::query_scalar("SELECT COALESCE(costo_corte_real, 0) FROM produccion_unidadfisica WHERE id = ? AND taller_corte_id = ? AND pagado_corte = 0")
                .bind(uid).bind(id).fetch_optional(&st.pool).await?.unwrap_or(Decimal::ZERO);
            total += c;
            sqlx::query("UPDATE produccion_unidadfisica SET pagado_corte = 1, fecha_pago_corte = NOW() WHERE id = ? AND taller_corte_id = ?")
                .bind(uid).bind(id).execute(&st.pool).await?;
        }
        let p_res = sqlx::query("INSERT INTO produccion_pagotaller (taller_id, tipo, monto_total, notas, fecha, registrado_por_id) VALUES (?, 'CORTE', ?, '', NOW(), ?)")
            .bind(id).bind(total).bind(sess.user_id).execute(&st.pool).await?;
        let pid = p_res.last_insert_id() as i64;
        for uid in &unit_ids {
            let _ = sqlx::query("INSERT INTO produccion_pagotaller_unidades (pagotaller_id, unidadfisica_id) VALUES (?, ?)")
                .bind(pid).bind(uid).execute(&st.pool).await;
        }
    } else if has("bulk_pagar_confeccion") && !unit_ids.is_empty() {
        let mut total = Decimal::ZERO;
        for uid in &unit_ids {
            let c: Decimal = sqlx::query_scalar("SELECT COALESCE(costo_confeccion_real, 0) FROM produccion_unidadfisica WHERE id = ? AND taller_confeccion_id = ? AND pagado_confeccion = 0")
                .bind(uid).bind(id).fetch_optional(&st.pool).await?.unwrap_or(Decimal::ZERO);
            total += c;
            sqlx::query("UPDATE produccion_unidadfisica SET pagado_confeccion = 1, fecha_pago_confeccion = NOW() WHERE id = ? AND taller_confeccion_id = ?")
                .bind(uid).bind(id).execute(&st.pool).await?;
        }
        let p_res = sqlx::query("INSERT INTO produccion_pagotaller (taller_id, tipo, monto_total, notas, fecha, registrado_por_id) VALUES (?, 'CONFECCION', ?, '', NOW(), ?)")
            .bind(id).bind(total).bind(sess.user_id).execute(&st.pool).await?;
        let pid = p_res.last_insert_id() as i64;
        for uid in &unit_ids {
            let _ = sqlx::query("INSERT INTO produccion_pagotaller_unidades (pagotaller_id, unidadfisica_id) VALUES (?, ?)")
                .bind(pid).bind(uid).execute(&st.pool).await;
        }
    } else if has("confirmar_stock") && !unit_ids.is_empty() {
        for uid in &unit_ids {
            sqlx::query("UPDATE produccion_unidadfisica SET estado_produccion = 'STOCK', fecha_stock = NOW() WHERE id = ? AND estado_produccion = 'CONFECCION'")
                .bind(uid).execute(&st.pool).await?;
        }
    } else if has("marcar_corte_listo") && !unit_ids.is_empty() {
        for uid in &unit_ids {
            sqlx::query("UPDATE produccion_unidadfisica SET estado_produccion = 'CORTE_LISTO' WHERE id = ? AND estado_produccion = 'CORTE'")
                .bind(uid).execute(&st.pool).await?;
        }
    } else if has("asignar_confeccion") {
        if let (Ok(uid), Ok(tid)) = (get_one("unidad_id").parse::<i64>(), get_one("taller_confeccion_id").parse::<i64>()) {
            let std_f: Decimal = sqlx::query_scalar("SELECT COALESCE(precio_estandar_confeccion, 0) FROM produccion_taller WHERE id = ?")
                .bind(tid).fetch_optional(&st.pool).await?.unwrap_or(Decimal::ZERO);
            sqlx::query("UPDATE produccion_unidadfisica SET estado_produccion = 'CONFECCION', taller_confeccion_id = ?, costo_confeccion_real = ?, fecha_confeccion = NOW() WHERE id = ?")
                .bind(tid).bind(std_f).bind(uid).execute(&st.pool).await?;
        }
    }
    Ok(axum::response::Redirect::to(&format!("/talleres/{id}")).into_response())
}

async fn ui_taller_detail_accion_post(
    State(st): State<AppState>,
    axum::extract::Path(taller_id): axum::extract::Path<i64>,
    axum::Extension(sess): axum::Extension<AuthSession>,
    body: axum::body::Bytes,
) -> Result<Html<String>, ApiError> {
    let raw = String::from_utf8_lossy(&body);
    let pairs: Vec<(&str, &str)> = raw.split('&').filter_map(|p| p.split_once('=')).collect();
    let accion = pairs.iter().find(|(k, _)| *k == "accion").map(|(_, v)| *v).unwrap_or("");
    let conf_id: Option<i64> = pairs
        .iter()
        .find(|(k, _)| *k == "taller_confeccion_id")
        .and_then(|(_, v)| v.parse::<i64>().ok());
    let ids: Vec<i64> = pairs
        .iter()
        .filter(|(k, _)| *k == "unidad_ids")
        .filter_map(|(_, v)| v.parse::<i64>().ok())
        .collect();
    if ids.is_empty() {
        return Ok(Html("<span class=\"text-amber-600 font-semibold\">Seleccioná al menos una unidad.</span>".to_string()));
    }
    let count = ids.len();
    for uid in ids {
        match accion {
            "bulk_marcar_cortado" => {
                if let Some(tid) = conf_id {
                    koux_db::prod_asignar_unidad_taller(&st.pool, uid, tid, "CONFECCION").await?;
                } else {
                    sqlx::query("UPDATE produccion_unidadfisica SET estado_produccion = 'CORTE_LISTO' WHERE id = ?")
                        .bind(uid)
                        .execute(&st.pool)
                        .await?;
                }
            }
            "cancel_corte" => {
                sqlx::query("UPDATE produccion_unidadfisica SET estado_produccion = 'PENDIENTE', taller_corte_id = NULL WHERE id = ?")
                    .bind(uid)
                    .execute(&st.pool)
                    .await?;
            }
            "bulk_terminar_confeccion" => {
                sqlx::query("UPDATE produccion_unidadfisica SET estado_produccion = 'STOCK', fecha_stock = NOW() WHERE id = ?")
                    .bind(uid)
                    .execute(&st.pool)
                    .await?;
            }
            "cancel_confeccion" => {
                sqlx::query("UPDATE produccion_unidadfisica SET estado_produccion = 'CORTE_LISTO', taller_confeccion_id = NULL WHERE id = ?")
                    .bind(uid)
                    .execute(&st.pool)
                    .await?;
            }
            "bulk_pagar_cortes" => {
                sqlx::query("UPDATE produccion_unidadfisica SET pagado_corte = 1, fecha_pago_corte = NOW() WHERE id = ? AND taller_corte_id = ?")
                    .bind(uid)
                    .bind(taller_id)
                    .execute(&st.pool)
                    .await?;
            }
            _ => {}
        }
    }
    if accion == "bulk_pagar_cortes" {
        let total: Decimal = sqlx::query_scalar(
            "SELECT COALESCE(SUM(costo_corte_real), 0) FROM produccion_unidadfisica WHERE taller_corte_id = ? AND pagado_corte = 1 AND fecha_pago_corte >= NOW() - INTERVAL 10 SECOND",
        )
        .bind(taller_id)
        .fetch_one(&st.pool)
        .await
        .unwrap_or(Decimal::ZERO);
        if total > Decimal::ZERO {
            let _ = sqlx::query(
                "INSERT INTO produccion_pagotaller (fecha, tipo, monto_total, notas, registrado_por_id, taller_id, remito_taller_id) \
                 VALUES (CURDATE(), 'CORTE', ?, 'Liquidación cortes lote', ?, ?, NULL)",
            )
            .bind(total)
            .bind(sess.user_id)
            .bind(taller_id)
            .execute(&st.pool)
            .await;
        }
    }
    Ok(Html(format!(
        "<span class=\"text-emerald-600 font-semibold\">Acción '{accion}' aplicada a {count} unidades. Recargando...</span>"
    )))
}


#[derive(Deserialize)]
struct CostosQuery {
    #[serde(default = "default_umbral")]
    umbral: Decimal,
    #[serde(default = "default_limite")]
    limite: usize,
}
fn default_umbral() -> Decimal {
    Decimal::from(5)
}
fn default_limite() -> usize {
    25
}

async fn costos_precios_desactualizados(
    State(st): State<AppState>,
    Query(q): Query<CostosQuery>,
) -> Result<impl IntoResponse, ApiError> {
    Ok(Json(
        koux_db::costos_precios_desactualizados(&st.pool, q.umbral, q.limite).await?,
    ))
}

async fn ui_stock(
    State(st): State<AppState>,
    axum::Extension(sess): axum::Extension<AuthSession>,
    Query(params): Query<std::collections::HashMap<String, String>>,
) -> Result<Response, ApiError> {
    if params.get("personalizada").map(|s| s.trim()) == Some("1") {
        return Ok(axum::response::Redirect::to("/stock/unidades?personalizada=1").into_response());
    }
    use sqlx::Row;
    let val = koux_db::stock_valorizado(&st.pool).await?;
    let por_estado: Vec<serde_json::Value> = val
        .por_estado
        .into_iter()
        .map(|b| {
            serde_json::json!({
                "clave": b.clave,
                "unidades": b.unidades,
                "costo_ars": b.valor_costo_ars.to_string(),
                "pvp_ars": b.valor_pvp_ars.to_string(),
            })
        })
        .collect();

    let dep_rows = sqlx::query(
        "SELECT d.id, d.nombre, COALESCE(d.descripcion, '') AS descripcion, \
                (SELECT COUNT(*) FROM produccion_unidadfisica u WHERE u.deposito_id = d.id AND u.is_deleted = 0 AND u.estado_produccion = 'STOCK') AS unidades_cnt \
         FROM produccion_deposito d WHERE d.is_deleted = 0 ORDER BY d.id ASC",
    )
    .fetch_all(&st.pool)
    .await?;

    let mut depositos = Vec::with_capacity(dep_rows.len());
    for d in &dep_rows {
        let did: i64 = d.get("id");
        let u_rows = sqlx::query(
            "SELECT u.id, m.nombre, m.talle, u.estado_produccion \
             FROM produccion_unidadfisica u \
             JOIN produccion_modelo m ON m.id = u.modelo_id \
             WHERE u.deposito_id = ? AND u.is_deleted = 0 AND u.estado_produccion = 'STOCK' \
             ORDER BY u.id DESC LIMIT 4",
        )
        .bind(did)
        .fetch_all(&st.pool)
        .await?;
        let ultimas: Vec<serde_json::Value> = u_rows
            .iter()
            .map(|r| {
                serde_json::json!({
                    "id": r.get::<i64, _>("id"),
                    "nombre": r.get::<String, _>("nombre"),
                    "talle": r.get::<String, _>("talle"),
                    "estado": r.get::<String, _>("estado_produccion"),
                })
            })
            .collect();
        depositos.push(serde_json::json!({
            "id": did,
            "nombre": d.get::<String, _>("nombre"),
            "descripcion": d.get::<String, _>("descripcion"),
            "unidades_cnt": d.get::<i64, _>("unidades_cnt"),
            "ultimas": ultimas,
        }));
    }

    let tmpl = st
        .tpl
        .get_template("produccion/stock.html")
        .map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => sess.username,
            total_unidades => val.total_unidades_no_vendidas,
            valor_costo => val.valor_total_costo_ars.to_string(),
            valor_pvp => val.valor_total_pvp_ars.to_string(),
            margen_potencial => val.margen_potencial_ars.to_string(),
            por_estado => por_estado,
            depositos => depositos,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html).into_response())
}


async fn ui_ventas(
    State(st): State<AppState>,
    axum::Extension(sess): axum::Extension<AuthSession>,
    Query(params): Query<std::collections::HashMap<String, String>>,
) -> Result<Html<String>, ApiError> {
    use chrono::{DateTime, FixedOffset, Utc};
    use sqlx::Row;
    use std::collections::{BTreeSet, HashMap};

    let tz = FixedOffset::west_opt(3 * 3600).unwrap();
    let now_local = Utc::now().with_timezone(&tz);
    let current_year = now_local.year();
    let current_month = now_local.month() as i32;

    let estado_envio_filter = params
        .get("estado_envio")
        .map(|s| s.trim().to_string())
        .unwrap_or_default();
    let canal_raw = params.get("canal").map(|s| s.trim().to_string()).unwrap_or_default();
    let canales_filter: Vec<String> = canal_raw
        .split(',')
        .map(|s| s.trim().to_string())
        .filter(|s| !s.is_empty())
        .collect();
    let canal_filter = canales_filter.join(",");
    let q = params.get("q").map(|s| s.trim().to_string()).unwrap_or_default();
    let year_filter = params
        .get("year")
        .or_else(|| params.get("anio"))
        .map(|s| s.trim().to_string())
        .unwrap_or_default();
    let month_filter = params
        .get("month")
        .map(|s| s.trim().to_string())
        .unwrap_or_default();

    let selected_year: i32 = year_filter
        .parse::<i32>()
        .ok()
        .unwrap_or(current_year);
    let month_num_opt: Option<i32> = month_filter.parse::<i32>().ok().filter(|&m| (1..=12).contains(&m));

    let procesando_states = [
        "ENVIAR", "EN_CAMINO", "CAMBIO", "DEVOLUCION",
        "ENVIO_KOUX", "RECIBIDO_KOUX", "CAMBIO_ENVIAR", "CAMBIO_EN_CAMINO",
    ];

    // Años disponibles
    let y_rows = sqlx::query_scalar::<_, Option<i32>>(
        "SELECT DISTINCT YEAR(DATE_SUB(fecha_creacion, INTERVAL 3 HOUR)) AS y \
         FROM ventas_pedido WHERE is_deleted = 0 AND fecha_creacion IS NOT NULL",
    )
    .fetch_all(&st.pool)
    .await
    .map_err(anyhow::Error::from)?;
    let mut yset: BTreeSet<i32> = y_rows.into_iter().flatten().collect();
    yset.insert(current_year);
    let anos_disponibles: Vec<i32> = yset.into_iter().rev().collect();

    // Canales badge stats (filtered by estado_envio if active, excluding mayoristas)
    let canal_rows = sqlx::query(
        "SELECT cv.id, cv.nombre, COALESCE(cv.color, '#6366f1') AS color, \
                COUNT(p.id) AS num_pedidos, \
                CAST(COALESCE(SUM(p.monto_total), 0) AS DOUBLE) AS total_ventas \
         FROM ventas_canalventa cv \
         LEFT JOIN ventas_pedido p ON p.canal_id = cv.id AND p.is_deleted = 0 \
           AND NOT EXISTS (SELECT 1 FROM ventas_cliente cl WHERE cl.id = p.cliente_id AND cl.es_mayorista = 1) \
         WHERE cv.is_deleted = 0 \
         GROUP BY cv.id, cv.nombre, cv.color \
         ORDER BY cv.id ASC",
    )
    .fetch_all(&st.pool)
    .await
    .map_err(anyhow::Error::from)?;
    let por_canal: Vec<serde_json::Value> = canal_rows
        .into_iter()
        .map(|r| {
            serde_json::json!({
                "id": r.get::<i64, _>("id"),
                "nombre": r.try_get::<String, _>("nombre").unwrap_or_default(),
                "color": r.try_get::<String, _>("color").unwrap_or_else(|_| "#6366f1".to_string()),
                "num_pedidos": r.try_get::<i64, _>("num_pedidos").unwrap_or(0),
                "total_ventas": r.try_get::<f64, _>("total_ventas").unwrap_or(0.0),
            })
        })
        .collect();

    // Fetch all non-mayorista pedidos (we filter in Rust to keep exact parity with Django's complex Q/distinct/badges)
    let ped_rows = sqlx::query(
        "SELECT p.id, p.fecha_creacion, CAST(COALESCE(p.monto_total, 0) AS DOUBLE) AS monto_total, \
                CAST(COALESCE(p.monto_sena, 0) AS DOUBLE) AS monto_sena, \
                COALESCE(p.nombre_comprador, '') AS nombre_comprador, \
                COALESCE(p.telefono_envio, '') AS telefono_envio, \
                COALESCE(p.estado_envio, '') AS estado_envio, \
                COALESCE(p.notas, '') AS notas, \
                COALESCE(p.requiere_envio, 0) AS requiere_envio, \
                p.canal_id, COALESCE(cv.nombre, '') AS canal_nombre, COALESCE(cv.color, '#64748b') AS canal_color, \
                p.cliente_id, COALESCE(cl.nombre, '') AS cliente_nombre, COALESCE(cl.telefono, '') AS cliente_telefono, \
                p.estado_logistico_id, COALESCE(el.nombre, '') AS estado_nombre, COALESCE(el.color, '#64748b') AS estado_color, \
                p.metodo_pago_id, COALESCE(mp.nombre, '') AS mp_nombre, \
                CAST(COALESCE(pp_agg.pagos_sum, 0) AS DOUBLE) AS pagos_sum \
         FROM ventas_pedido p \
         LEFT JOIN (SELECT pedido_id, SUM(monto) AS pagos_sum FROM ventas_pagopedido GROUP BY pedido_id) pp_agg ON pp_agg.pedido_id = p.id \
         LEFT JOIN ventas_cliente cl ON cl.id = p.cliente_id \
         LEFT JOIN ventas_canalventa cv ON cv.id = p.canal_id \
         LEFT JOIN ventas_estadopedido el ON el.id = p.estado_logistico_id \
         LEFT JOIN ventas_metodopago mp ON mp.id = p.metodo_pago_id \
         WHERE p.is_deleted = 0 AND COALESCE(cl.es_mayorista, 0) = 0 \
         ORDER BY CASE WHEN el.nombre IN ('Finalizado', 'Cancelado') THEN 2 ELSE 1 END ASC, p.fecha_creacion DESC",
    )
    .fetch_all(&st.pool)
    .await
    .map_err(anyhow::Error::from)?;

    let ped_ids: Vec<i64> = ped_rows.iter().map(|r| r.get::<i64, _>("id")).collect();

    // Load items, movimientos, comprobantes, chats vinculados in bulk
    let mut items_by_ped: HashMap<i64, Vec<serde_json::Value>> = HashMap::new();
    let mut movs_by_ped: HashMap<i64, Vec<serde_json::Value>> = HashMap::new();
    let mut cbtes_by_ped: HashMap<i64, serde_json::Value> = HashMap::new();
    let mut chats_by_ped: HashMap<i64, serde_json::Value> = HashMap::new();

    if !ped_ids.is_empty() {
        if let Ok(chat_rows) = sqlx::query(
            "SELECT id, pedido_id, canal, COALESCE(nombre_contacto, '') AS nombre_contacto \
             FROM chat_center_conversacionchat \
             WHERE pedido_id IS NOT NULL \
             ORDER BY fecha_ultimo_mensaje DESC, id DESC",
        )
        .fetch_all(&st.pool)
        .await
        {
            for cr in chat_rows {
                let Some(pid) = cr.try_get::<Option<i64>, _>("pedido_id").ok().flatten() else {
                    continue;
                };
                if chats_by_ped.contains_key(&pid) {
                    continue;
                }
                let chat_id: i64 = cr.try_get("id").unwrap_or(0);
                let canal: String = cr.try_get("canal").unwrap_or_default();
                let nombre: String = cr.try_get("nombre_contacto").unwrap_or_default();
                let (sigla, icon, badge_cls) = match canal.as_str() {
                    "whatsapp" => (
                        "WP",
                        "fab fa-whatsapp",
                        "bg-emerald-100 text-emerald-700 border-emerald-200 dark:bg-emerald-950/60 dark:text-emerald-300 dark:border-emerald-800",
                    ),
                    "instagram" => (
                        "IG",
                        "fab fa-instagram",
                        "bg-pink-100 text-pink-700 border-pink-200 dark:bg-pink-950/60 dark:text-pink-300 dark:border-pink-800",
                    ),
                    "facebook" | "messenger" => (
                        "FB",
                        "fab fa-facebook-messenger",
                        "bg-blue-100 text-blue-700 border-blue-200 dark:bg-blue-950/60 dark:text-blue-300 dark:border-blue-800",
                    ),
                    c if c.starts_with("ml_") => (
                        "ML",
                        "fas fa-store",
                        "bg-amber-100 text-amber-800 border-amber-200 dark:bg-amber-950/60 dark:text-amber-300 dark:border-amber-800",
                    ),
                    _ => (
                        "CHAT",
                        "fas fa-comment",
                        "bg-slate-100 text-slate-700 border-slate-200 dark:bg-slate-800 dark:text-slate-300 dark:border-slate-700",
                    ),
                };
                chats_by_ped.insert(
                    pid,
                    serde_json::json!({
                        "id": chat_id,
                        "canal": canal,
                        "nombre": nombre,
                        "sigla": sigla,
                        "icon": icon,
                        "cls": badge_cls,
                    }),
                );
            }
        }
        let item_rows = if q.is_empty() {
            sqlx::query(
                "SELECT d.id, d.pedido_id, COALESCE(d.tipo_item, 'VENTA') AS tipo_item, COALESCE(d.descripcion, '') AS descripcion, \
                        u.id AS uid, COALESCE(u.estado_produccion, '') AS u_estado, COALESCE(u.es_personalizada, 0) AS u_pers, \
                        COALESCE(u.notas_medidas, '') AS u_notas, \
                        m.nombre AS m_nombre, m.color AS m_color, m.talle AS m_talle \
                 FROM ventas_detallepedido d \
                 INNER JOIN ventas_pedido vp ON vp.id = d.pedido_id AND vp.is_deleted = 0 \
                 LEFT JOIN produccion_unidadfisica u ON u.id = d.unidad_fisica_id \
                 LEFT JOIN produccion_modelo m ON m.id = u.modelo_id \
                 WHERE d.is_deleted = 0 AND YEAR(DATE_SUB(vp.fecha_creacion, INTERVAL 3 HOUR)) = ?",
            )
            .bind(selected_year)
            .fetch_all(&st.pool)
            .await
            .map_err(anyhow::Error::from)?
        } else {
            sqlx::query(
                "SELECT d.id, d.pedido_id, COALESCE(d.tipo_item, 'VENTA') AS tipo_item, COALESCE(d.descripcion, '') AS descripcion, \
                        u.id AS uid, COALESCE(u.estado_produccion, '') AS u_estado, COALESCE(u.es_personalizada, 0) AS u_pers, \
                        COALESCE(u.notas_medidas, '') AS u_notas, \
                        m.nombre AS m_nombre, m.color AS m_color, m.talle AS m_talle \
                 FROM ventas_detallepedido d \
                 LEFT JOIN produccion_unidadfisica u ON u.id = d.unidad_fisica_id \
                 LEFT JOIN produccion_modelo m ON m.id = u.modelo_id \
                 WHERE d.is_deleted = 0",
            )
            .fetch_all(&st.pool)
            .await
            .map_err(anyhow::Error::from)?
        };
        for r in item_rows {
            let pid: i64 = r.get("pedido_id");
            let uid: Option<i64> = r.try_get("uid").ok().flatten();
            let m_nombre: Option<String> = r.try_get("m_nombre").ok().flatten();
            let u_val = if let Some(u_id) = uid {
                let m_val = m_nombre.map(|mn| {
                    serde_json::json!({
                        "nombre": mn,
                        "color": r.try_get::<String, _>("m_color").unwrap_or_default(),
                        "talle": r.try_get::<String, _>("m_talle").unwrap_or_default(),
                    })
                });
                serde_json::json!({
                    "pk": u_id,
                    "estado_produccion": r.try_get::<String, _>("u_estado").unwrap_or_default(),
                    "es_personalizada": r.try_get::<i8, _>("u_pers").unwrap_or(0) != 0,
                    "notas_medidas": r.try_get::<String, _>("u_notas").unwrap_or_default(),
                    "modelo": m_val,
                })
            } else {
                serde_json::Value::Null
            };
            items_by_ped.entry(pid).or_default().push(serde_json::json!({
                "pk": r.get::<i64, _>("id"),
                "tipo_item": r.try_get::<String, _>("tipo_item").unwrap_or_else(|_| "VENTA".to_string()),
                "descripcion": r.try_get::<String, _>("descripcion").unwrap_or_default(),
                "unidad_fisica": u_val,
            }));
        }

        let mov_rows = if q.is_empty() {
            sqlx::query(
                "SELECT me.pedido_id, me.estado, CAST(COALESCE(me.costo, 0) AS DOUBLE) AS costo, \
                        COALESCE(me.notas, '') AS notas, COALESCE(me.numero_seguimiento, '') AS seg, me.fecha \
                 FROM ventas_movimientoenvio me \
                 INNER JOIN ventas_pedido vp ON vp.id = me.pedido_id AND vp.is_deleted = 0 \
                 WHERE YEAR(DATE_SUB(vp.fecha_creacion, INTERVAL 3 HOUR)) = ? \
                 ORDER BY me.fecha DESC, me.id DESC",
            )
            .bind(selected_year)
            .fetch_all(&st.pool)
            .await
            .map_err(anyhow::Error::from)?
        } else {
            sqlx::query(
                "SELECT pedido_id, estado, CAST(COALESCE(costo, 0) AS DOUBLE) AS costo, \
                        COALESCE(notas, '') AS notas, COALESCE(numero_seguimiento, '') AS seg, fecha \
                 FROM ventas_movimientoenvio ORDER BY fecha DESC, id DESC",
            )
            .fetch_all(&st.pool)
            .await
            .map_err(anyhow::Error::from)?
        };
        for r in mov_rows {
            let pid: i64 = r.get("pedido_id");
            let est: String = r.try_get("estado").unwrap_or_default();
            let est_disp = match est.as_str() {
                "ENVIAR" => "A Enviar",
                "EN_CAMINO" => "En Camino",
                "ENTREGADO" => "Entregado",
                "CAMBIO" => "Cambio Solicitado",
                "DEVOLUCION" => "Devolución",
                "ENVIO_KOUX" => "Envío a Koux",
                "RECIBIDO_KOUX" => "Recibido en Koux",
                "CAMBIO_ENVIAR" => "Cambio a Enviar",
                "CAMBIO_EN_CAMINO" => "Cambio en Camino",
                "CAMBIO_ENTREGADO" => "Cambio Entregado",
                _ => est.as_str(),
            };
            let fc: Option<chrono::NaiveDateTime> = r.try_get("fecha").ok().flatten();
            let fc_corta = fc
                .map(|d| DateTime::<Utc>::from_naive_utc_and_offset(d, Utc).with_timezone(&tz).format("%d/%m %H:%M").to_string())
                .unwrap_or_default();
            movs_by_ped.entry(pid).or_default().push(serde_json::json!({
                "estado": est,
                "get_estado_display": est_disp,
                "costo": r.try_get::<f64, _>("costo").unwrap_or(0.0),
                "notas": r.try_get::<String, _>("notas").ok().filter(|s| !s.trim().is_empty()),
                "numero_seguimiento": r.try_get::<String, _>("seg").unwrap_or_default(),
                "fecha_corta": fc_corta,
            }));
        }

        let cbte_rows = if q.is_empty() {
            sqlx::query(
                "SELECT fc.pedido_id, fc.tipo, CAST(COALESCE(fc.punto_venta, 0) AS SIGNED) AS pv, CAST(COALESCE(fc.numero, 0) AS SIGNED) AS num, COALESCE(fc.cae, '') AS cae, fc.cae_vto, COALESCE(fc.obs_arca, '') AS obs_arca, COALESCE(fc.resultado, '') AS resultado \
                 FROM fiscal_comprobanteventa fc \
                 INNER JOIN ventas_pedido vp ON vp.id = fc.pedido_id AND vp.is_deleted = 0 \
                 WHERE fc.pedido_id IS NOT NULL AND YEAR(DATE_SUB(vp.fecha_creacion, INTERVAL 3 HOUR)) = ? \
                 ORDER BY fc.id DESC",
            )
            .bind(selected_year)
            .fetch_all(&st.pool)
            .await
            .map_err(anyhow::Error::from)?
        } else {
            sqlx::query(
                "SELECT pedido_id, tipo, CAST(COALESCE(punto_venta, 0) AS SIGNED) AS pv, CAST(COALESCE(numero, 0) AS SIGNED) AS num, COALESCE(cae, '') AS cae, cae_vto, COALESCE(obs_arca, '') AS obs_arca, COALESCE(resultado, '') AS resultado \
                 FROM fiscal_comprobanteventa WHERE pedido_id IS NOT NULL ORDER BY id DESC",
            )
            .fetch_all(&st.pool)
            .await
            .map_err(anyhow::Error::from)?
        };
        for r in cbte_rows {
            if let Ok(Some(pid)) = r.try_get::<Option<i64>, _>("pedido_id") {
                if !cbtes_by_ped.contains_key(&pid) {
                    let tipo: i32 = r.try_get("tipo").unwrap_or(0);
                    let pv: i64 = r.try_get("pv").unwrap_or(0);
                    let num: i64 = r.try_get("num").unwrap_or(0);
                    let tipo_disp = match tipo {
                        1 => "Factura A",
                        6 => "Factura B",
                        11 => "Factura C",
                        3 => "Nota de Crédito A",
                        8 => "Nota de Crédito B",
                        13 => "Nota de Crédito C",
                        _ => "Comprobante",
                    };
                    let vto: Option<chrono::NaiveDate> = r.try_get("cae_vto").ok().flatten();
                    cbtes_by_ped.insert(pid, serde_json::json!({
                        "tipo": tipo,
                        "get_tipo_display": tipo_disp,
                        "punto_venta": pv,
                        "numero": num,
                        "numero_fmt": format!("{:05}-{:08}", pv, num),
                        "cae": r.try_get::<String, _>("cae").unwrap_or_default(),
                        "cae_vto": vto.map(|d| d.format("%d/%m/%Y").to_string()).unwrap_or_default(),
                        "obs_arca": r.try_get::<String, _>("obs_arca").unwrap_or_default(),
                        "resultado": r.try_get::<String, _>("resultado").unwrap_or_default(),
                    }));
                }
            }
        }
    }

    let q_low = q.to_lowercase();
    let canal_ids_num: Vec<i64> = canales_filter.iter().filter_map(|s| s.parse::<i64>().ok()).collect();

    let mut total_pedidos = 0_i64;
    let mut monto_total = 0.0_f64;
    let mut pedidos_procesando: Vec<serde_json::Value> = Vec::new();
    let mut pedidos_por_mes: HashMap<i32, Vec<serde_json::Value>> = HashMap::new();
    let mut monthly_counts: HashMap<i32, (i64, f64)> = HashMap::new();
    let mut resumen_fab = 0_i64;
    let mut resumen_arr = 0_i64;
    let mut resumen_lis = 0_i64;
    let mut resumen_cor = 0_i64;
    let mut resumen_cam = 0_i64;

    for r in ped_rows {
        let pid: i64 = r.get("id");
        let fc: chrono::NaiveDateTime = r.get("fecha_creacion");
        let fc_loc = DateTime::<Utc>::from_naive_utc_and_offset(fc, Utc).with_timezone(&tz);
        let p_year = fc_loc.year();
        let p_month = fc_loc.month() as i32;
        let estado_envio: String = r.try_get("estado_envio").unwrap_or_default();
        let estado_nombre: String = r.try_get("estado_nombre").unwrap_or_default();
        let canal_id: Option<i64> = r.try_get("canal_id").ok().flatten();

        let is_proc = (procesando_states.contains(&estado_envio.as_str())
            || estado_nombre == "En Producción"
            || estado_nombre == "Listo para Entregar")
            && estado_nombre != "Finalizado"
            && estado_nombre != "Cancelado";

        if !estado_envio_filter.is_empty() {
            if estado_envio_filter == "procesando" {
                if !is_proc { continue; }
            } else if estado_envio != estado_envio_filter {
                continue;
            }
        }
        if !canal_ids_num.is_empty() {
            if !canal_id.map(|cid| canal_ids_num.contains(&cid)).unwrap_or(false) {
                continue;
            }
        }

        let items = items_by_ped.get(&pid).cloned().unwrap_or_default();
        let movs = movs_by_ped.get(&pid).cloned().unwrap_or_default();

        if !q_low.is_empty() {
            let notas: String = r.try_get("notas").unwrap_or_default();
            let cl_nom: String = r.try_get("cliente_nombre").unwrap_or_default();
            let nc: String = r.try_get("nombre_comprador").unwrap_or_default();
            let hit_base = pid.to_string().contains(&q_low)
                || notas.to_lowercase().contains(&q_low)
                || cl_nom.to_lowercase().contains(&q_low)
                || nc.to_lowercase().contains(&q_low);
            let hit_items = items.iter().any(|it| {
                let d = it["descripcion"].as_str().unwrap_or("").to_lowercase();
                let mn = it["unidad_fisica"]["modelo"]["nombre"].as_str().unwrap_or("").to_lowercase();
                let mc = it["unidad_fisica"]["modelo"]["color"].as_str().unwrap_or("").to_lowercase();
                d.contains(&q_low) || mn.contains(&q_low) || mc.contains(&q_low)
            });
            if !hit_base && !hit_items {
                continue;
            }
        }

        let monto: f64 = r.try_get("monto_total").unwrap_or(0.0);
        total_pedidos += 1;
        monto_total += monto;

        if p_year != selected_year {
            continue;
        }
        if let Some(mf) = month_num_opt {
            if p_month != mf {
                continue;
            }
        }

        let e_mc = monthly_counts.entry(p_month).or_insert((0, 0.0));
        e_mc.0 += 1;
        e_mc.1 += monto;

        let pagos_sum: f64 = r.try_get("pagos_sum").unwrap_or(0.0);
        let monto_sena: f64 = r.try_get("monto_sena").unwrap_or(0.0);
        let total_pagado = if pagos_sum > 0.0 { pagos_sum } else { monto_sena };
        let saldo_pendiente = (monto - total_pagado).max(0.0);

        if is_proc {
            if estado_envio == "EN_CAMINO" || estado_envio == "ENVIAR" {
                resumen_cor += 1;
            } else if ["CAMBIO", "DEVOLUCION", "ENVIO_KOUX", "RECIBIDO_KOUX", "CAMBIO_ENVIAR", "CAMBIO_EN_CAMINO"].contains(&estado_envio.as_str()) {
                resumen_cam += 1;
            } else if estado_nombre == "Listo para Entregar" {
                resumen_lis += 1;
            } else if items.iter().any(|it| it["tipo_item"].as_str() == Some("ARREGLO")) {
                resumen_arr += 1;
            } else {
                resumen_fab += 1;
            }
        }

        let tracking = movs.first().and_then(|m| m["numero_seguimiento"].as_str()).unwrap_or("").to_string();
        let req_envio = r.try_get::<i8, _>("requiere_envio").unwrap_or(0) != 0;
        let (fase, mut fase_color, mut fase_icono, mut fase_label, detalle) = if estado_nombre == "Cancelado" {
            ("CANCELADO", "#94a3b8", "fa-times-circle", "Cancelado", "Pedido cancelado".to_string())
        } else if estado_nombre == "Finalizado" {
            ("FINALIZADO", "#10b981", "fa-check-circle", "Finalizado", if req_envio { "Pedido completado".to_string() } else { "Entrega en local".to_string() })
        } else if ["CAMBIO", "CAMBIO_ENVIAR", "CAMBIO_EN_CAMINO", "CAMBIO_ENTREGADO"].contains(&estado_envio.as_str()) || estado_nombre == "Cambio" {
            let det = match estado_envio.as_str() {
                "CAMBIO_ENVIAR" => "Preparando envío de cambio",
                "CAMBIO_EN_CAMINO" => "Cambio en camino",
                "CAMBIO_ENTREGADO" => "Cambio entregado",
                _ => "Cambio solicitado",
            };
            ("CAMBIO", "#a855f7", "fa-exchange-alt", "Cambio", det.to_string())
        } else if ["DEVOLUCION", "ENVIO_KOUX", "RECIBIDO_KOUX"].contains(&estado_envio.as_str()) || estado_nombre == "Devolución" {
            let det = match estado_envio.as_str() {
                "ENVIO_KOUX" => "En camino a Koux",
                "RECIBIDO_KOUX" => "Recibido en Koux",
                _ => "Devolución solicitada",
            };
            ("DEVOLUCION", "#f43f5e", "fa-undo", "Devolución", det.to_string())
        } else if ["ENVIAR", "EN_CAMINO", "ENTREGADO"].contains(&estado_envio.as_str()) || ["Proceso de Envío", "Enviado", "Entregado"].contains(&estado_nombre.as_str()) {
            let det = if estado_envio == "ENVIAR" || estado_nombre == "Proceso de Envío" {
                "Empaquetar"
            } else if estado_envio == "EN_CAMINO" || estado_nombre == "Enviado" {
                "En camino"
            } else {
                "Entregado"
            };
            ("ENVIO", "#0ea5e9", "fa-truck", "Envío", det.to_string())
        } else {
            let det = match estado_nombre.as_str() {
                "Pendiente de Pago" => "Esperando confirmación de pago".to_string(),
                "Listo para Entregar" => "Todos los ítems listos".to_string(),
                "Listo para Enviar" => "Listo para despachar".to_string(),
                "En Producción" => {
                    let mut counts: std::collections::BTreeMap<&str, usize> = std::collections::BTreeMap::new();
                    for it in &items {
                        if let Some(est) = it["unidad_fisica"]["estado_produccion"].as_str() {
                            let lbl = match est {
                                "PENDIENTE" | "PERSONALIZADA" => "Corte pendiente a asignar",
                                "CORTE" => "en corte",
                                "CORTE_LISTO" => "corte listo",
                                "CONFECCION" => "en confección",
                                "STOCK" | "VENDIDO" => "listo",
                                _ => est,
                            };
                            *counts.entry(lbl).or_insert(0) += 1;
                        }
                    }
                    if counts.is_empty() {
                        "En Producción".to_string()
                    } else {
                        counts.into_iter().map(|(k, v)| format!("{} {}", v, k)).collect::<Vec<_>>().join(" · ")
                    }
                }
                _ => "Pendiente de inicio".to_string(),
            };
            ("PRODUCCION", "#f59e0b", "fa-hammer", "Producción", det)
        };
        if fase == "PRODUCCION" {
            let estados_activos: Vec<&str> = items
                .iter()
                .filter_map(|it| it["unidad_fisica"]["estado_produccion"].as_str())
                .collect();
            if !estados_activos.is_empty() {
                if estados_activos.iter().all(|&e| e == "CORTE" || e == "CORTE_LISTO") {
                    fase_icono = "fa-scissors";
                    fase_color = "#eab308";
                    fase_label = "Corte";
                } else if estados_activos.iter().all(|&e| e == "CONFECCION") {
                    fase_icono = "fa-tshirt";
                    fase_color = "#3b82f6";
                    fase_label = "Confección";
                }
            }
        }
        if estado_nombre == "Listo para Entregar" {
            fase_color = "#10b981";
            fase_label = "Listo para Entregar";
        }

        let mut items_prod_info: Vec<serde_json::Value> = Vec::new();
        let mut tiene_prod = false;
        let mut todos_listos = !items.is_empty();
        if estado_envio.is_empty() && estado_nombre != "Finalizado" && estado_nombre != "Cancelado" {
            for it in &items {
                if let Some(u_id) = it["unidad_fisica"]["pk"].as_i64() {
                    let u_est = it["unidad_fisica"]["estado_produccion"].as_str().unwrap_or("");
                    if u_est != "STOCK" && u_est != "VENDIDO" {
                        todos_listos = false;
                    }
                    if u_est != "VENDIDO" {
                        tiene_prod = true;
                    }
                    let (icon, color) = match u_est {
                        "CORTE" => ("fa-cut", "yellow"),
                        "CORTE_LISTO" => ("fa-check", "amber"),
                        "CONFECCION" => ("fa-tshirt", "blue"),
                        "STOCK" => ("fa-warehouse", "emerald"),
                        "VENDIDO" => ("fa-check-circle", "green"),
                        "PERSONALIZADA" => ("fa-pencil-ruler", "purple"),
                        _ => ("fa-clock", "slate"),
                    };
                    let desc = if let Some(mn) = it["unidad_fisica"]["modelo"]["nombre"].as_str() {
                        format!("{} · {} · {}", mn, it["unidad_fisica"]["modelo"]["color"].as_str().unwrap_or(""), it["unidad_fisica"]["modelo"]["talle"].as_str().unwrap_or(""))
                    } else {
                        it["descripcion"].as_str().filter(|s| !s.is_empty()).unwrap_or("Unidad").to_string()
                    };
                    items_prod_info.push(serde_json::json!({
                        "desc": desc,
                        "estado": u_est,
                        "estado_label": u_est,
                        "icon": icon,
                        "color": color,
                        "unidad_pk": u_id,
                    }));
                }
            }
        }
        let accion_entregar = estado_envio.is_empty() && todos_listos && !items.is_empty() && estado_nombre != "Finalizado" && estado_nombre != "Cancelado";

        let cl_nom_s = r.try_get::<String, _>("cliente_nombre").unwrap_or_default();
        let cl_tel_s = r.try_get::<String, _>("cliente_telefono").unwrap_or_default();
        let nc_s = r.try_get::<String, _>("nombre_comprador").unwrap_or_default();
        let mp_nom_s = r.try_get::<String, _>("mp_nombre").unwrap_or_default();
        let p_val = serde_json::json!({
            "pk": pid,
            "fecha_corta": fc_loc.format("%d/%m %H:%M").to_string(),
            "fecha_dmy": fc_loc.format("%d/%m/%y").to_string(),
            "hora_hm": fc_loc.format("%H:%M").to_string(),
            "monto_total": monto,
            "total_pagado": total_pagado,
            "saldo_pendiente": saldo_pendiente,
            "nombre_comprador": if nc_s.is_empty() { serde_json::Value::Null } else { serde_json::json!(nc_s) },
            "telefono_envio": r.try_get::<String, _>("telefono_envio").unwrap_or_default(),
            "estado_envio": estado_envio,
            "requiere_envio": req_envio,
            "canal": {
                "id": canal_id,
                "nombre": r.try_get::<String, _>("canal_nombre").unwrap_or_default(),
                "color": r.try_get::<String, _>("canal_color").unwrap_or_else(|_| "#64748b".to_string()),
            },
            "cliente": if cl_nom_s.is_empty() && cl_tel_s.is_empty() {
                serde_json::Value::Null
            } else {
                serde_json::json!({
                    "id": r.try_get::<Option<i64>, _>("cliente_id").ok().flatten(),
                    "nombre": if cl_nom_s.is_empty() { serde_json::Value::Null } else { serde_json::json!(cl_nom_s) },
                    "telefono": if cl_tel_s.is_empty() { serde_json::Value::Null } else { serde_json::json!(cl_tel_s) },
                })
            },
            "estado_logistico": {
                "nombre": estado_nombre,
                "color": r.try_get::<String, _>("estado_color").unwrap_or_else(|_| "#64748b".to_string()),
            },
            "metodo_pago": if mp_nom_s.is_empty() {
                serde_json::Value::Null
            } else {
                serde_json::json!({ "nombre": mp_nom_s })
            },
            "items": items,
            "movimientos_envio": movs,
            "comprobante": cbtes_by_ped.get(&pid).cloned().unwrap_or(serde_json::Value::Null),
            "chat_vinculado": chats_by_ped.get(&pid).cloned().unwrap_or(serde_json::Value::Null),
            "is_procesando": is_proc,
            "progreso_info": {
                "fase": fase,
                "fase_color": fase_color,
                "fase_icono": fase_icono,
                "fase_label": fase_label,
                "detalle": detalle,
                "tracking": tracking,
            },
            "transiciones_inline": Vec::<serde_json::Value>::new(),
            "accion_entregar": accion_entregar,
            "tiene_produccion": tiene_prod || todos_listos,
            "items_produccion_info": items_prod_info,
        });

        if is_proc {
            pedidos_procesando.push(p_val.clone());
        }
        pedidos_por_mes.entry(p_month).or_default().push(p_val);
    }

    let meses_nombres = [
        "", "Enero", "Febrero", "Marzo", "Abril", "Mayo", "Junio",
        "Julio", "Agosto", "Septiembre", "Octubre", "Noviembre", "Diciembre",
    ];
    let meses_a_mostrar: Vec<i32> = if let Some(mf) = month_num_opt {
        vec![mf]
    } else if selected_year == current_year {
        (1..=current_month).rev().collect()
    } else {
        (1..=12).rev().collect()
    };
    let mes_activo_nombre = if let Some(mf) = month_num_opt {
        meses_nombres[mf as usize]
    } else {
        meses_nombres[current_month as usize]
    };

    let mut meses_dashboard: Vec<serde_json::Value> = Vec::new();
    for m in meses_a_mostrar {
        let plist = pedidos_por_mes.remove(&m).unwrap_or_default();
        let is_actual = selected_year == current_year && m == current_month;
        let is_default_open = is_actual || month_num_opt.is_some() || (!q.is_empty() && !plist.is_empty());
        let (mc, mt) = monthly_counts.get(&m).copied().unwrap_or((plist.len() as i64, 0.0));
        if !q.is_empty() && mc == 0 {
            continue;
        }
        meses_dashboard.push(serde_json::json!({
            "numero": m,
            "nombre": meses_nombres[m as usize],
            "is_actual": is_actual,
            "is_default_open": is_default_open,
            "pedidos_count": mc,
            "monto_total": mt,
            "pedidos": plist,
        }));
    }

    let mp_rows = sqlx::query("SELECT id, nombre FROM ventas_metodopago WHERE activo = 1 ORDER BY nombre ASC")
        .fetch_all(&st.pool)
        .await
        .map_err(anyhow::Error::from)?;
    let metodos_pago: Vec<serde_json::Value> = mp_rows
        .into_iter()
        .map(|r| serde_json::json!({"pk": r.get::<i64, _>("id"), "nombre": r.try_get::<String, _>("nombre").unwrap_or_default()}))
        .collect();

    let tmpl = st
        .tpl
        .get_template("ventas/panel.html")
        .map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => sess.username,
            selected_year => selected_year,
            meses_dashboard => meses_dashboard,
            pedidos_procesando => pedidos_procesando,
            mes_activo_nombre => mes_activo_nombre,
            total_pedidos => total_pedidos,
            monto_total => monto_total,
            por_canal => por_canal,
            resumen_procesando => serde_json::json!({
                "fabricacion": resumen_fab,
                "arreglos": resumen_arr,
                "listos": resumen_lis,
                "en_correo": resumen_cor,
                "cambios_devoluciones": resumen_cam,
            }),
            estado_envio_filter => estado_envio_filter,
            canal_filter => canal_filter,
            canales_filter => canales_filter,
            metodos_pago => metodos_pago,
            metodos_pago_json => serde_json::to_string(&metodos_pago).unwrap_or_else(|_| "[]".to_string()),
            q => q,
            year_filter => year_filter,
            month_filter => month_filter,
            anos_disponibles => anos_disponibles,
            todos_modelos_json => "[]",
            unidades_cambio_options_html => "<option value=\"\">— No cambiar —</option>",
            page_obj => serde_json::json!({"number": 1, "paginator": {"num_pages": 1}}),
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}


async fn ui_competencia(
    State(st): State<AppState>,
    axum::Extension(sess): axum::Extension<AuthSession>,
    Query(params): Query<std::collections::HashMap<String, String>>,
) -> Result<Html<String>, ApiError> {
    use chrono::{DateTime, FixedOffset, Utc};
    use sqlx::Row;
    use std::collections::{HashMap, HashSet};

    let tz = FixedOffset::west_opt(3 * 3600).unwrap();
    let median_f = |vals: &[f64]| -> f64 {
        if vals.is_empty() {
            return 0.0;
        }
        let mut s = vals.to_vec();
        s.sort_by(|a, b| a.partial_cmp(b).unwrap_or(std::cmp::Ordering::Equal));
        let mid = s.len() / 2;
        if s.len() % 2 == 1 {
            s[mid].round()
        } else {
            ((s[mid - 1] + s[mid]) / 2.0).round()
        }
    };

    let rows = sqlx::query(
        "SELECT p.id, p.external_id, p.titulo, COALESCE(p.url, '') AS url, \
                COALESCE(p.genero, '') AS genero, COALESCE(p.tipo_modelo, '') AS tipo_modelo, \
                COALESCE(p.segmento, '') AS segmento, \
                CAST(COALESCE(p.precio_actual, 0) AS DOUBLE) AS precio_actual, \
                CAST(p.precio_anterior AS DOUBLE) AS precio_anterior, \
                COALESCE(p.calificacion_texto, '') AS calificacion_texto, \
                CAST(COALESCE(p.opiniones_count, 0) AS SIGNED) AS opiniones_count, \
                COALESCE(p.ventas_texto, '') AS ventas_texto, \
                CAST(COALESCE(p.ventas_min_est, 0) AS SIGNED) AS ventas_min_est, \
                COALESCE(p.cuotas_envio, '') AS cuotas_envio, \
                COALESCE(p.tiene_cuotas_sin_interes, 0) AS tiene_csi, \
                p.ultima_actualizacion, \
                c.id AS comp_id, c.nombre AS comp_nombre, \
                COALESCE(c.medalla_reputacion, '') AS comp_medalla, \
                COALESCE(c.es_tienda_oficial, 0) AS comp_oficial, \
                COALESCE(c.sitio_web, '') AS comp_web, \
                COALESCE(c.instagram, '') AS comp_ig, \
                COALESCE(c.ubicacion, '') AS comp_ubi \
         FROM competencia_publicacioncompetidor p \
         JOIN competencia_competidor c ON c.id = p.competidor_id \
         WHERE p.activo = 1",
    )
    .fetch_all(&st.pool)
    .await
    .map_err(anyhow::Error::from)?;

    #[derive(Clone)]
    struct PubRow {
        id: i64,
        external_id: String,
        titulo: String,
        url: String,
        genero: String,
        tipo_modelo: String,
        segmento: String,
        precio_actual: f64,
        precio_anterior: Option<f64>,
        calificacion_texto: String,
        opiniones_count: i64,
        ventas_texto: String,
        ventas_min_est: i64,
        cuotas_envio: String,
        tiene_csi: bool,
        ultima_actualizacion: Option<chrono::NaiveDateTime>,
        comp_id: i64,
        comp_nombre: String,
        comp_medalla: String,
        comp_oficial: bool,
        comp_web: String,
        comp_ig: String,
        comp_ubi: String,
    }

    let mut all_list: Vec<PubRow> = Vec::with_capacity(rows.len());
    let mut comp_ids: HashSet<i64> = HashSet::new();
    let mut prices_all = Vec::new();
    let mut prices_h = Vec::new();
    let mut prices_m = Vec::new();
    let mut prices_zd = Vec::new();
    let mut best_sellers_count = 0_i64;
    let mut cambios_recientes = 0_i64;

    for r in rows {
        let p = PubRow {
            id: r.get("id"),
            external_id: r.try_get("external_id").unwrap_or_default(),
            titulo: r.try_get("titulo").unwrap_or_default(),
            url: r.try_get("url").unwrap_or_default(),
            genero: r.try_get("genero").unwrap_or_default(),
            tipo_modelo: r.try_get("tipo_modelo").unwrap_or_default(),
            segmento: r.try_get("segmento").unwrap_or_default(),
            precio_actual: r.try_get("precio_actual").unwrap_or(0.0),
            precio_anterior: r.try_get("precio_anterior").ok().flatten(),
            calificacion_texto: r.try_get("calificacion_texto").unwrap_or_default(),
            opiniones_count: r.try_get("opiniones_count").unwrap_or(0),
            ventas_texto: r.try_get("ventas_texto").unwrap_or_default(),
            ventas_min_est: r.try_get("ventas_min_est").unwrap_or(0),
            cuotas_envio: r.try_get("cuotas_envio").unwrap_or_default(),
            tiene_csi: r.try_get::<i8, _>("tiene_csi").unwrap_or(0) != 0,
            ultima_actualizacion: r.try_get("ultima_actualizacion").ok().flatten(),
            comp_id: r.get("comp_id"),
            comp_nombre: r.try_get("comp_nombre").unwrap_or_default(),
            comp_medalla: r.try_get("comp_medalla").unwrap_or_default(),
            comp_oficial: r.try_get::<i8, _>("comp_oficial").unwrap_or(0) != 0,
            comp_web: r.try_get("comp_web").unwrap_or_default(),
            comp_ig: r.try_get("comp_ig").unwrap_or_default(),
            comp_ubi: r.try_get("comp_ubi").unwrap_or_default(),
        };
        comp_ids.insert(p.comp_id);
        if p.precio_actual > 0.0 {
            prices_all.push(p.precio_actual);
            if p.genero == "Hombre" { prices_h.push(p.precio_actual); }
            if p.genero == "Mujer" { prices_m.push(p.precio_actual); }
            if p.segmento == "MEDIO_BAJO" { prices_zd.push(p.precio_actual); }
        }
        if p.ventas_min_est >= 100 { best_sellers_count += 1; }
        if let Some(pa) = p.precio_anterior {
            if (pa - p.precio_actual).abs() > 0.01 { cambios_recientes += 1; }
        }
        all_list.push(p);
    }

    let segment_meta = [
        ("PISO", "1. Piso / Entrada (< $210k)", "#f43f5e"),
        ("MEDIO_BAJO", "2. Zona Dulce ($210k–$260k)", "#10b981"),
        ("MEDIO", "3. Medio ($260k–$350k)", "#6366f1"),
        ("MEDIO_ALTO", "4. Medio-Alto ($350k–$500k)", "#f59e0b"),
        ("LUJO", "5. Lujo / Diseño (>= $500k)", "#8b5cf6"),
    ];
    let seg_label_of = |k: &str| -> String {
        segment_meta.iter().find(|(sk, _, _)| *sk == k).map(|(_, l, _)| (*l).to_string()).unwrap_or_else(|| k.to_string())
    };

    let mut segmentos_resumen = Vec::new();
    let mut chart_seg_labels = Vec::new();
    let mut chart_seg_total = Vec::new();
    let mut chart_seg_top = Vec::new();
    for (sk, sl, sc) in segment_meta {
        let sub: Vec<&PubRow> = all_list.iter().filter(|p| p.segmento == sk).collect();
        let sub_p: Vec<f64> = sub.iter().filter(|p| p.precio_actual > 0.0).map(|p| p.precio_actual).collect();
        let hv = sub.iter().filter(|p| p.ventas_min_est >= 100).count();
        let csi = sub.iter().filter(|p| p.tiene_csi).count();
        let h_cnt = sub.iter().filter(|p| p.genero == "Hombre").count();
        let m_cnt = sub.iter().filter(|p| p.genero == "Mujer").count();
        let min_p = sub_p.iter().copied().fold(f64::INFINITY, f64::min);
        let max_p = sub_p.iter().copied().fold(0.0_f64, f64::max);
        let tasa = if !sub.is_empty() { ((hv as f64 / sub.len() as f64) * 1000.0).round() / 10.0 } else { 0.0 };
        segmentos_resumen.push(serde_json::json!({
            "key": sk, "label": sl, "color": sc,
            "count": sub.len(), "hombre": h_cnt, "mujer": m_cnt,
            "mediana": median_f(&sub_p),
            "min": if sub_p.is_empty() { 0.0 } else { min_p.round() },
            "max": if sub_p.is_empty() { 0.0 } else { max_p.round() },
            "alto_volumen": hv, "tasa_exito_pct": tasa, "csi_count": csi,
        }));
        chart_seg_labels.push(sl);
        chart_seg_total.push(sub.len());
        chart_seg_top.push(hv);
    }

    let mut mod_map: HashMap<String, Vec<&PubRow>> = HashMap::new();
    for p in &all_list {
        mod_map.entry(p.tipo_modelo.clone()).or_default().push(p);
    }
    let mut mod_entries: Vec<(String, Vec<&PubRow>)> = mod_map.into_iter().collect();
    mod_entries.sort_by(|a, b| b.1.len().cmp(&a.1.len()));
    let modelos_resumen: Vec<serde_json::Value> = mod_entries
        .iter()
        .map(|(tipo, lst)| {
            let mp: Vec<f64> = lst.iter().filter(|p| p.precio_actual > 0.0).map(|p| p.precio_actual).collect();
            let hv = lst.iter().filter(|p| p.ventas_min_est >= 100).count();
            let min_p = mp.iter().copied().fold(f64::INFINITY, f64::min);
            let max_p = mp.iter().copied().fold(0.0_f64, f64::max);
            serde_json::json!({
                "tipo": tipo, "count": lst.len(), "mediana": median_f(&mp),
                "min": if mp.is_empty() { 0.0 } else { min_p.round() },
                "max": if mp.is_empty() { 0.0 } else { max_p.round() },
                "alto_volumen": hv,
            })
        })
        .collect();
    let tipos_modelo_choices: Vec<String> = mod_entries.iter().map(|(t, _)| t.clone()).collect();

    let mut comp_map: HashMap<i64, Vec<&PubRow>> = HashMap::new();
    for p in &all_list {
        comp_map.entry(p.comp_id).or_default().push(p);
    }
    let mut comp_entries: Vec<(usize, usize, serde_json::Value)> = comp_map
        .into_iter()
        .map(|(cid, lst)| {
            let first = lst[0];
            let cp: Vec<f64> = lst.iter().filter(|p| p.precio_actual > 0.0).map(|p| p.precio_actual).collect();
            let hv = lst.iter().filter(|p| p.ventas_min_est >= 100).count();
            let min_p = cp.iter().copied().fold(f64::INFINITY, f64::min);
            let max_p = cp.iter().copied().fold(0.0_f64, f64::max);
            (
                hv,
                lst.len(),
                serde_json::json!({
                    "id": cid,
                    "nombre": first.comp_nombre,
                    "medalla": if first.comp_medalla.is_empty() { "-" } else { first.comp_medalla.as_str() },
                    "es_tienda_oficial": first.comp_oficial,
                    "sitio_web": first.comp_web,
                    "instagram": first.comp_ig,
                    "ubicacion": first.comp_ubi,
                    "pubs_count": lst.len(),
                    "alto_volumen": hv,
                    "mediana": median_f(&cp),
                    "min": if cp.is_empty() { 0.0 } else { min_p.round() },
                    "max": if cp.is_empty() { 0.0 } else { max_p.round() },
                }),
            )
        })
        .collect();
    comp_entries.sort_by(|a, b| b.0.cmp(&a.0).then(b.1.cmp(&a.1)));
    let top_competidores_12: Vec<serde_json::Value> = comp_entries.iter().take(12).map(|x| x.2.clone()).collect();
    let chart_comp_labels: Vec<String> = comp_entries
        .iter()
        .take(10)
        .map(|x| x.2["nombre"].as_str().unwrap_or("").chars().take(22).collect())
        .collect();
    let chart_comp_pubs: Vec<i64> = comp_entries.iter().take(10).map(|x| x.2["pubs_count"].as_i64().unwrap_or(0)).collect();
    let chart_comp_med: Vec<f64> = comp_entries.iter().take(10).map(|x| x.2["mediana"].as_f64().unwrap_or(0.0)).collect();

    // Filters
    let f_q = params.get("q").map(|s| s.trim().to_string()).unwrap_or_default();
    let f_genero = params.get("genero").map(|s| s.trim().to_string()).unwrap_or_default();
    let f_segmento = params.get("segmento").map(|s| s.trim().to_string()).unwrap_or_default();
    let f_tipo = params.get("tipo_modelo").map(|s| s.trim().to_string()).unwrap_or_default();
    let f_competidor = params.get("competidor").map(|s| s.trim().to_string()).unwrap_or_default();
    let f_solo_top = params.get("solo_top").map(|s| s == "1").unwrap_or(false);
    let f_solo_csi = params.get("solo_csi").map(|s| s == "1").unwrap_or(false);
    let f_orden = params.get("orden").map(|s| s.trim().to_string()).unwrap_or_else(|| "ventas".to_string());

    let f_q_low = f_q.to_lowercase();
    let mut filtered: Vec<&PubRow> = all_list
        .iter()
        .filter(|p| {
            if !f_q_low.is_empty()
                && !p.titulo.to_lowercase().contains(&f_q_low)
                && !p.comp_nombre.to_lowercase().contains(&f_q_low)
                && !p.external_id.to_lowercase().contains(&f_q_low)
            {
                return false;
            }
            if !f_genero.is_empty() && p.genero != f_genero { return false; }
            if !f_segmento.is_empty() && p.segmento != f_segmento { return false; }
            if !f_tipo.is_empty() && p.tipo_modelo != f_tipo { return false; }
            if !f_competidor.is_empty() && p.comp_id.to_string() != f_competidor { return false; }
            if f_solo_top && p.ventas_min_est < 100 { return false; }
            if f_solo_csi && !p.tiene_csi { return false; }
            true
        })
        .collect();

    match f_orden.as_str() {
        "precio_asc" => filtered.sort_by(|a, b| a.precio_actual.partial_cmp(&b.precio_actual).unwrap_or(std::cmp::Ordering::Equal).then(b.ventas_min_est.cmp(&a.ventas_min_est))),
        "precio_desc" => filtered.sort_by(|a, b| b.precio_actual.partial_cmp(&a.precio_actual).unwrap_or(std::cmp::Ordering::Equal).then(b.ventas_min_est.cmp(&a.ventas_min_est))),
        "opiniones" => filtered.sort_by(|a, b| b.opiniones_count.cmp(&a.opiniones_count).then(b.ventas_min_est.cmp(&a.ventas_min_est))),
        "actualizado" => filtered.sort_by(|a, b| b.ultima_actualizacion.cmp(&a.ultima_actualizacion)),
        _ => filtered.sort_by(|a, b| b.ventas_min_est.cmp(&a.ventas_min_est).then(b.opiniones_count.cmp(&a.opiniones_count)).then(a.precio_actual.partial_cmp(&b.precio_actual).unwrap_or(std::cmp::Ordering::Equal))),
    }

    let publicaciones: Vec<serde_json::Value> = filtered
        .iter()
        .map(|p| {
            let var_pct: Option<f64> = p.precio_anterior.and_then(|pa| {
                if pa > 0.0 && (pa - p.precio_actual).abs() > 0.01 {
                    Some((((p.precio_actual - pa) / pa) * 1000.0).round() / 10.0)
                } else {
                    None
                }
            });
            serde_json::json!({
                "pk": p.id,
                "external_id": p.external_id,
                "titulo": p.titulo,
                "url": p.url,
                "genero": p.genero,
                "tipo_modelo": p.tipo_modelo,
                "segmento": p.segmento,
                "get_segmento_display": seg_label_of(&p.segmento),
                "precio_actual": p.precio_actual,
                "precio_anterior": p.precio_anterior,
                "variacion_precio_pct": var_pct,
                "calificacion_texto": p.calificacion_texto,
                "ventas_texto": p.ventas_texto,
                "ventas_min_est": p.ventas_min_est,
                "cuotas_envio": p.cuotas_envio,
                "tiene_cuotas_sin_interes": p.tiene_csi,
                "competidor": {
                    "nombre": p.comp_nombre,
                    "medalla_reputacion": p.comp_medalla,
                },
            })
        })
        .collect();

    let ultimo_lote_row = sqlx::query(
        "SELECT fecha, fuente FROM competencia_loteimportacioncompetencia ORDER BY fecha DESC, id DESC LIMIT 1",
    )
    .fetch_optional(&st.pool)
    .await
    .map_err(anyhow::Error::from)?;
    let ultimo_lote = ultimo_lote_row.map(|r| {
        let f: Option<chrono::NaiveDateTime> = r.try_get("fecha").ok().flatten();
        serde_json::json!({
            "fecha": f.map(|d| DateTime::<Utc>::from_naive_utc_and_offset(d, Utc).with_timezone(&tz).format("%d/%m/%Y %H:%M").to_string()).unwrap_or_default(),
            "fuente": r.try_get::<String, _>("fuente").unwrap_or_default(),
        })
    });

    let comp_all_rows = sqlx::query("SELECT id, nombre FROM competencia_competidor WHERE activo = 1 ORDER BY nombre ASC")
        .fetch_all(&st.pool)
        .await
        .map_err(anyhow::Error::from)?;
    let competidores_all: Vec<serde_json::Value> = comp_all_rows
        .into_iter()
        .map(|r| serde_json::json!({"id": r.get::<i64, _>("id"), "nombre": r.try_get::<String, _>("nombre").unwrap_or_default()}))
        .collect();

    let koux_bench = serde_json::json!({
        "costo_basic": 110191.0,
        "pvp_hombre_ml": 199900,
        "pvp_mujer_ml": 194900,
    });
    let segmento_choices: Vec<(&str, &str)> = vec![
        ("PISO", "1. Piso / Entrada (< $210k)"),
        ("MEDIO_BAJO", "2. Competitivo Medio-Bajo ($210k–$260k)"),
        ("MEDIO", "3. Medio ($260k–$350k)"),
        ("MEDIO_ALTO", "4. Medio-Alto ($350k–$500k)"),
        ("LUJO", "5. Lujo / Diseño (>= $500k)"),
    ];
    let genero_choices = vec![("Hombre", "Hombre"), ("Mujer", "Mujer"), ("Unisex", "Unisex"), ("Otro", "Otro")];

    let tmpl = st
        .tpl
        .get_template("competencia/panel.html")
        .map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => sess.username,
            total_pubs => all_list.len(),
            total_competidores => comp_ids.len(),
            mediana_general => median_f(&prices_all),
            mediana_h => median_f(&prices_h),
            mediana_m => median_f(&prices_m),
            mediana_zd => median_f(&prices_zd),
            best_sellers_count => best_sellers_count,
            cambios_recientes => cambios_recientes,
            ultimo_lote => ultimo_lote,
            koux_bench => koux_bench,
            segmentos_resumen => segmentos_resumen,
            modelos_resumen => modelos_resumen,
            top_competidores => top_competidores_12,
            competidores_all => competidores_all,
            tipos_modelo_choices => tipos_modelo_choices,
            segmento_choices => segmento_choices,
            genero_choices => genero_choices,
            filtered_count => publicaciones.len(),
            publicaciones => publicaciones,
            f_q => f_q,
            f_genero => f_genero,
            f_segmento => f_segmento,
            f_tipo => f_tipo,
            f_competidor => f_competidor,
            f_solo_top => f_solo_top,
            f_solo_csi => f_solo_csi,
            f_orden => f_orden,
            chart_seg_json => serde_json::to_string(&serde_json::json!({
                "labels": chart_seg_labels,
                "totales": chart_seg_total,
                "alto_volumen": chart_seg_top,
            })).unwrap_or_else(|_| "{}".to_string()),
            chart_comp_json => serde_json::to_string(&serde_json::json!({
                "labels": chart_comp_labels,
                "pubs": chart_comp_pubs,
                "medianas": chart_comp_med,
            })).unwrap_or_else(|_| "{}".to_string()),
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}


async fn ui_competencia_pub_historial(
    State(st): State<AppState>,
    axum::extract::Path(pk): axum::extract::Path<i64>,
) -> Result<Json<serde_json::Value>, ApiError> {
    use chrono::{DateTime, FixedOffset, Utc};
    use sqlx::Row;

    let tz = FixedOffset::west_opt(3 * 3600).unwrap();
    let pub_row = sqlx::query(
        "SELECT p.id, p.external_id, p.titulo, COALESCE(p.plataforma, 'ML') AS plataforma, \
                COALESCE(p.genero, '') AS genero, COALESCE(p.tipo_modelo, '') AS tipo_modelo, \
                COALESCE(p.segmento, '') AS segmento, \
                CAST(COALESCE(p.precio_actual, 0) AS DOUBLE) AS precio_actual, \
                CAST(p.precio_anterior AS DOUBLE) AS precio_anterior, \
                COALESCE(p.calificacion_texto, '') AS calificacion_texto, \
                COALESCE(p.ventas_texto, '') AS ventas_texto, \
                COALESCE(p.cuotas_envio, '') AS cuotas_envio, \
                COALESCE(p.url, '') AS url, \
                c.nombre AS comp_nombre, COALESCE(c.medalla_reputacion, '') AS comp_medalla \
         FROM competencia_publicacioncompetidor p \
         JOIN competencia_competidor c ON c.id = p.competidor_id \
         WHERE p.id = ?",
    )
    .bind(pk)
    .fetch_optional(&st.pool)
    .await
    .map_err(anyhow::Error::from)?
    .ok_or_else(|| ApiError(anyhow::anyhow!("Publicación no encontrada")))?;

    let seg: String = pub_row.try_get("segmento").unwrap_or_default();
    let seg_disp = match seg.as_str() {
        "PISO" => "1. Piso / Entrada (< $210k)",
        "MEDIO_BAJO" => "2. Competitivo Medio-Bajo ($210k–$260k)",
        "MEDIO" => "3. Medio ($260k–$350k)",
        "MEDIO_ALTO" => "4. Medio-Alto ($350k–$500k)",
        "LUJO" => "5. Lujo / Diseño (>= $500k)",
        _ => seg.as_str(),
    };
    let plat: String = pub_row.try_get("plataforma").unwrap_or_default();
    let plat_disp = if plat == "ML" { "Mercado Libre" } else { plat.as_str() };

    let snap_rows = sqlx::query(
        "SELECT h.fecha, CAST(COALESCE(h.precio, 0) AS DOUBLE) AS precio, \
                COALESCE(h.ventas_texto, '') AS ventas_texto, \
                COALESCE(h.calificacion_texto, '') AS calificacion_texto, \
                COALESCE(h.cuotas_envio, '') AS cuotas_envio, \
                l.fuente AS lote_fuente \
         FROM competencia_historialpublicacioncompetidor h \
         LEFT JOIN competencia_loteimportacioncompetencia l ON l.id = h.lote_id \
         WHERE h.publicacion_id = ? \
         ORDER BY h.fecha ASC, h.id ASC",
    )
    .bind(pk)
    .fetch_all(&st.pool)
    .await
    .map_err(anyhow::Error::from)?;

    let historial: Vec<serde_json::Value> = snap_rows
        .into_iter()
        .map(|r| {
            let f: Option<chrono::NaiveDateTime> = r.try_get("fecha").ok().flatten();
            let fuente: Option<String> = r.try_get("lote_fuente").ok().flatten();
            serde_json::json!({
                "fecha": f.map(|d| DateTime::<Utc>::from_naive_utc_and_offset(d, Utc).with_timezone(&tz).format("%d/%m/%Y %H:%M").to_string()).unwrap_or_default(),
                "precio": r.try_get::<f64, _>("precio").unwrap_or(0.0),
                "ventas_texto": r.try_get::<String, _>("ventas_texto").unwrap_or_default(),
                "calificacion_texto": r.try_get::<String, _>("calificacion_texto").unwrap_or_default(),
                "cuotas_envio": r.try_get::<String, _>("cuotas_envio").unwrap_or_default(),
                "fuente": fuente.unwrap_or_else(|| "Edición manual".to_string()),
            })
        })
        .collect();

    Ok(Json(serde_json::json!({
        "ok": true,
        "publicacion": {
            "id": pub_row.get::<i64, _>("id"),
            "external_id": pub_row.try_get::<String, _>("external_id").unwrap_or_default(),
            "titulo": pub_row.try_get::<String, _>("titulo").unwrap_or_default(),
            "competidor": pub_row.try_get::<String, _>("comp_nombre").unwrap_or_default(),
            "medalla": pub_row.try_get::<String, _>("comp_medalla").unwrap_or_default(),
            "plataforma": plat_disp,
            "genero": pub_row.try_get::<String, _>("genero").unwrap_or_default(),
            "tipo_modelo": pub_row.try_get::<String, _>("tipo_modelo").unwrap_or_default(),
            "segmento": seg_disp,
            "precio_actual": pub_row.try_get::<f64, _>("precio_actual").unwrap_or(0.0),
            "precio_anterior": pub_row.try_get::<Option<f64>, _>("precio_anterior").ok().flatten(),
            "calificacion_texto": pub_row.try_get::<String, _>("calificacion_texto").unwrap_or_default(),
            "ventas_texto": pub_row.try_get::<String, _>("ventas_texto").unwrap_or_default(),
            "cuotas_envio": pub_row.try_get::<String, _>("cuotas_envio").unwrap_or_default(),
            "url": pub_row.try_get::<String, _>("url").unwrap_or_default(),
        },
        "historial": historial,
    })))
}

async fn ui_competencia_importar_post(
    State(st): State<AppState>,
    mut multipart: axum::extract::Multipart,
) -> Result<Response, ApiError> {
    let mut fuente = "Mercado Libre JSON".to_string();
    let mut records_json = String::new();
    while let Some(field) = multipart.next_field().await.map_err(anyhow::Error::from)? {
        let name = field.name().unwrap_or("").to_string();
        if name == "fuente" {
            fuente = field.text().await.map_err(anyhow::Error::from)?;
        } else if name == "archivo" {
            records_json = field.text().await.map_err(anyhow::Error::from)?;
        }
    }
    let records: Vec<koux_db::CompetitorImportRecord> = serde_json::from_str(&records_json)?;
    koux_db::competencia_import_records(&st.pool, &records, &fuente, "Importado vía web Rust", false)
        .await?;
    Ok(axum::response::Redirect::to("/competencia").into_response())
}

#[derive(Deserialize)]
struct NotifQuery {
    leida: Option<String>,
    tipo: Option<String>,
    page: Option<u32>,
}

async fn ui_notificaciones(
    State(st): State<AppState>,
    axum::Extension(sess): axum::Extension<AuthSession>,
    Query(nq): Query<NotifQuery>,
) -> Result<Html<String>, ApiError> {
    use chrono::{DateTime, FixedOffset, Utc};
    use sqlx::Row;

    let tz = FixedOffset::west_opt(3 * 3600).unwrap();
    let leida = nq.leida.as_deref().unwrap_or("");
    let tipo = nq.tipo.as_deref().map(str::trim).unwrap_or("");
    let page = nq.page.unwrap_or(1).max(1);
    let per_page = 25u32;
    let offset = (page - 1) * per_page;
    let leida_filter: i8 = match leida {
        "0" | "no_leidas" => 0,
        "1" | "leidas" => 1,
        _ => -1,
    };

    let filtered_total: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM notificaciones_notificacion \
         WHERE (usuario_id = ? OR usuario_id IS NULL) \
           AND (? = -1 OR leida = ?) AND (? = '' OR tipo = ?)",
    )
    .bind(sess.user_id)
    .bind(leida_filter)
    .bind(leida_filter)
    .bind(tipo)
    .bind(tipo)
    .fetch_one(&st.pool)
    .await?;

    let rows = sqlx::query(
        "SELECT id, tipo, titulo, COALESCE(mensaje, '') AS mensaje, leida, fecha \
         FROM notificaciones_notificacion \
         WHERE (usuario_id = ? OR usuario_id IS NULL) \
           AND (? = -1 OR leida = ?) AND (? = '' OR tipo = ?) \
         ORDER BY id DESC LIMIT ? OFFSET ?",
    )
    .bind(sess.user_id)
    .bind(leida_filter)
    .bind(leida_filter)
    .bind(tipo)
    .bind(tipo)
    .bind(per_page)
    .bind(offset)
    .fetch_all(&st.pool)
    .await?;

    let notificaciones_list: Vec<serde_json::Value> = rows
        .into_iter()
        .map(|r| {
            let t: String = r.try_get("tipo").unwrap_or_default();
            let (icono, badge_color) = match t.as_str() {
                "STOCK_BAJO" => ("fa-box-open", "bg-amber-100 text-amber-700 dark:bg-amber-900/40 dark:text-amber-300"),
                "RETRASO_PRODUCCION" => ("fa-clock", "bg-rose-100 text-rose-700 dark:bg-rose-900/40 dark:text-rose-300"),
                "INFO" => ("fa-info-circle", "bg-sky-100 text-sky-700 dark:bg-sky-900/40 dark:text-sky-300"),
                "ALERTA" => ("fa-exclamation-triangle", "bg-amber-100 text-amber-700 dark:bg-amber-900/40 dark:text-amber-300"),
                "NUEVO_PEDIDO_ML" => ("fa-shopping-bag", "bg-yellow-100 text-yellow-700 dark:bg-yellow-900/40 dark:text-yellow-300"),
                "NUEVO_PEDIDO_WOO" => ("fa-store", "bg-purple-100 text-purple-700 dark:bg-purple-900/40 dark:text-purple-300"),
                "VENCIMIENTO_FISCAL" => ("fa-file-invoice-dollar", "bg-red-100 text-red-700 dark:bg-red-900/40 dark:text-red-300"),
                "NUEVO_RECLAMO_ML" => ("fa-exclamation-circle", "bg-purple-100 text-purple-700 dark:bg-purple-900/40 dark:text-purple-300"),
                "NUEVO_MENSAJE_ML" => ("fa-comments", "bg-indigo-100 text-indigo-700 dark:bg-indigo-900/40 dark:text-indigo-300"),
                _ => ("fa-bell", "bg-indigo-100 text-indigo-700 dark:bg-indigo-900/40 dark:text-indigo-300"),
            };
            let fc: Option<chrono::NaiveDateTime> = r.try_get("fecha").ok().flatten();
            let fc_str = fc.map(|d| DateTime::<Utc>::from_naive_utc_and_offset(d, Utc).with_timezone(&tz).format("%d/%m/%Y %H:%M").to_string()).unwrap_or_default();
            serde_json::json!({
                "pk": r.get::<i64, _>("id"),
                "tipo": t,
                "titulo": r.try_get::<String, _>("titulo").unwrap_or_default(),
                "mensaje": r.try_get::<String, _>("mensaje").unwrap_or_default(),
                "leida": r.get::<bool, _>("leida"),
                "fecha": fc_str,
                "icono": icono,
                "badge_color": badge_color,
            })
        })
        .collect();

    let num_pages = ((filtered_total as f64) / (per_page as f64)).ceil().max(1.0) as u32;
    let start_idx = if filtered_total == 0 { 0 } else { (page - 1) * per_page + 1 };
    let end_idx = ((page * per_page) as i64).min(filtered_total);
    let page_range: Vec<u32> = (1..=num_pages).collect();
    let pagination = serde_json::json!({
        "has_other_pages": num_pages > 1,
        "has_previous": page > 1,
        "has_next": page < num_pages,
        "previous_page_number": page.saturating_sub(1).max(1),
        "next_page_number": (page + 1).min(num_pages),
        "number": page,
        "start_index": start_idx,
        "end_index": end_idx,
        "paginator": { "count": filtered_total, "num_pages": num_pages, "page_range": page_range },
    });

    let tipos = vec![
        ("STOCK_BAJO", "Stock bajo"),
        ("RETRASO_PRODUCCION", "Retraso en producción"),
        ("INFO", "Información"),
        ("ALERTA", "Alerta"),
        ("NUEVO_PEDIDO_ML", "Nuevo pedido Mercado Libre"),
        ("NUEVO_PEDIDO_WOO", "Nuevo pedido WooCommerce"),
        ("VENCIMIENTO_FISCAL", "Vencimiento fiscal"),
        ("NUEVO_RECLAMO_ML", "Nuevo reclamo Mercado Libre"),
        ("NUEVO_MENSAJE_ML", "Nuevo mensaje Mercado Libre"),
    ];

    let tmpl = st
        .tpl
        .get_template("notificaciones/lista.html")
        .map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => sess.username,
            notificaciones_list => notificaciones_list,
            pagination => pagination,
            tipo_actual => tipo,
            leida_actual => leida,
            tipos => tipos,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

async fn ui_chat_unread_badge(State(st): State<AppState>) -> Result<Html<String>, ApiError> {
    let html = st
        .cache
        .get_or_load_string("ui:chat:unread_badge:v2", &[cache::CacheTag::ChatUnread], || async {
            let cnt_msgs: i64 = sqlx::query_scalar::<_, i64>(
                "SELECT COUNT(*) FROM chat_center_conversacionchat WHERE no_leido = 1 AND canal != 'ml_reclamo'",
            )
            .fetch_one(&st.pool)
            .await
            .unwrap_or(0);
            let cnt_claims: i64 = sqlx::query_scalar::<_, i64>(
                "SELECT COUNT(*) FROM chat_center_conversacionchat WHERE canal = 'ml_reclamo' AND no_leido = 1",
            )
            .fetch_one(&st.pool)
            .await
            .unwrap_or(0);
            let mut parts = Vec::new();
            if cnt_msgs > 0 {
                parts.push(format!(
                    "<span title=\"{cnt_msgs} mensajes sin leer\" class=\"px-1.5 py-0.5 rounded-full text-[10px] font-bold bg-blue-500 text-white animate-pulse\">{cnt_msgs}</span>"
                ));
            }
            if cnt_claims > 0 {
                parts.push(format!(
                    "<span title=\"{cnt_claims} reclamos sin leer\" class=\"px-1.5 py-0.5 rounded-full text-[10px] font-bold bg-orange-500 text-white animate-pulse\">{cnt_claims}</span>"
                ));
            }
            if parts.is_empty() {
                Ok::<_, anyhow::Error>(String::new())
            } else {
                Ok(format!("<span class=\"inline-flex items-center gap-1\">{}</span>", parts.join("")))
            }
        })
        .await?;
    Ok(Html(html))
}

async fn ui_notificaciones_badge(State(st): State<AppState>) -> Result<Html<String>, ApiError> {
    let html = st
        .cache
        .get_or_load_string("ui:notif:badge", &[cache::CacheTag::Notificaciones], || async {
            let no_leidas: i64 =
                sqlx::query_scalar("SELECT COUNT(*) FROM notificaciones_notificacion WHERE leida = 0")
                    .fetch_one(&st.pool)
                    .await?;
            if no_leidas > 0 {
                Ok::<_, anyhow::Error>(format!(
                    "<span class=\"ml-1 px-1.5 py-0.5 rounded-full bg-amber-500 text-white text-[10px] font-bold\">{no_leidas}</span>"
                ))
            } else {
                Ok(String::new())
            }
        })
        .await?;
    Ok(Html(html))
}

async fn ui_notificaciones_generar_post(State(st): State<AppState>) -> Result<Html<String>, ApiError> {
    let rep = koux_db::notificaciones_generar_alertas(&st.pool, false).await?;
    Ok(Html(format!(
        "<div class=\"py-2 text-emerald-600 font-semibold\">Alertas generadas: {} nuevas (stock modelo: {}, insumos: {}, retrasos: {}).</div>",
        rep.nuevas_generadas, rep.candidatas_stock_modelo, rep.candidatas_stock_insumo, rep.candidatas_retraso
    )))
}

#[derive(Deserialize)]
struct NotifLeerForm {
    id: i64,
}

async fn ui_notificaciones_leer_post(
    State(st): State<AppState>,
    axum::Form(f): axum::Form<NotifLeerForm>,
) -> Result<Response, ApiError> {
    sqlx::query("UPDATE notificaciones_notificacion SET leida = 1 WHERE id = ?")
        .bind(f.id)
        .execute(&st.pool)
        .await?;
    Ok(axum::response::Redirect::to("/notificaciones").into_response())
}

async fn ui_notificaciones_leer_todas_post(State(st): State<AppState>) -> Result<Response, ApiError> {
    sqlx::query("UPDATE notificaciones_notificacion SET leida = 1 WHERE leida = 0")
        .execute(&st.pool)
        .await?;
    Ok(axum::response::Redirect::to("/notificaciones").into_response())
}

async fn ui_notificacion_marcar_leida_get(
    State(st): State<AppState>,
    axum::extract::Path(id): axum::extract::Path<i64>,
    headers: HeaderMap,
) -> Result<Response, ApiError> {
    sqlx::query("UPDATE notificaciones_notificacion SET leida = 1 WHERE id = ?")
        .bind(id)
        .execute(&st.pool)
        .await?;
    let enlace_opt: Option<String> = sqlx::query_scalar(
        "SELECT COALESCE(enlace, '') FROM notificaciones_notificacion WHERE id = ? LIMIT 1",
    )
    .bind(id)
    .fetch_optional(&st.pool)
    .await?;
    st.cache.invalidate(&[cache::CacheTag::Notificaciones]);
    let target = safe_next_url(enlace_opt.as_deref(), "/notificaciones");
    let is_ajax = headers
        .get("x-requested-with")
        .and_then(|v| v.to_str().ok())
        .map(|s| s.eq_ignore_ascii_case("XMLHttpRequest"))
        .unwrap_or(false);
    if is_ajax {
        return Ok(Json(serde_json::json!({ "ok": true, "enlace": target })).into_response());
    }
    Ok(axum::response::Redirect::to(&target).into_response())
}

async fn ui_unidad_redirect_editar(axum::extract::Path(id): axum::extract::Path<i64>) -> Response {
    axum::response::Redirect::to(&format!("/unidades/{id}/editar")).into_response()
}

#[derive(Deserialize)]
struct PedidosFilterQuery {
    canal_id: Option<String>,
    estado_id: Option<String>,
    q: Option<String>,
    page: Option<u32>,
}

async fn ui_pedidos(
    State(st): State<AppState>,
    axum::Extension(sess): axum::Extension<AuthSession>,
    Query(params): Query<std::collections::HashMap<String, String>>,
) -> Result<Html<String>, ApiError> {
    use sqlx::Row;
    let canal_actual = params.get("canal").or_else(|| params.get("canal_id")).map(|s| s.trim()).unwrap_or("").to_string();
    let fase_actual = params.get("fase").or_else(|| params.get("estado")).or_else(|| params.get("estado_id")).map(|s| s.trim()).unwrap_or("").to_string();
    let fecha_desde = params.get("fecha_desde").map(|s| s.trim()).unwrap_or("").to_string();
    let fecha_hasta = params.get("fecha_hasta").map(|s| s.trim()).unwrap_or("").to_string();
    let q = params.get("q").map(|s| s.trim()).unwrap_or("").to_string();
    let q_low = q.to_lowercase();

    let (ped_rows, canales_rows, tipo_cambio_opt) = tokio::try_join!(
        sqlx::query(
            "SELECT p.id, p.canal_id, COALESCE(c.nombre, 'Sin canal') AS canal_nombre, \
                    COALESCE(NULLIF(c.color, ''), '#6366f1') AS canal_color, \
                    p.estado_logistico_id, COALESCE(e.nombre, '') AS estado_nombre, \
                    COALESCE(NULLIF(e.color, ''), '#f59e0b') AS estado_color, \
                    COALESCE(NULLIF(e.icono, ''), 'fa-tag') AS estado_icono, \
                    p.cliente_id, cl.nombre AS cliente_nombre, COALESCE(cl.es_mayorista, 0) AS es_mayorista, \
                    COALESCE(p.nombre_comprador, '') AS nombre_comprador, \
                    COALESCE(p.requiere_envio, 0) AS requiere_envio, \
                    COALESCE(p.estado_envio, '') AS estado_envio, \
                    COALESCE(CAST(p.notas AS CHAR), '') AS notas, \
                    DATE_FORMAT(DATE_SUB(p.fecha_creacion, INTERVAL 3 HOUR), '%d/%m/%y') AS fecha_creacion, \
                    DATE_FORMAT(DATE_SUB(p.fecha_creacion, INTERVAL 3 HOUR), '%H:%i') AS hora_creacion, \
                    DATE_FORMAT(p.fecha_creacion, '%Y-%m-%d') AS fecha_iso \
             FROM ventas_pedido p \
             LEFT JOIN ventas_canalventa c ON c.id = p.canal_id \
             LEFT JOIN ventas_estadopedido e ON e.id = p.estado_logistico_id \
             LEFT JOIN ventas_cliente cl ON cl.id = p.cliente_id \
             WHERE p.is_deleted = 0 \
             ORDER BY p.fecha_creacion DESC, p.id DESC LIMIT 250",
        )
        .fetch_all(&st.pool),
        sqlx::query(
            "SELECT c.id, c.nombre, COALESCE(NULLIF(c.color, ''), '#6366f1') AS color, \
                    CAST(COALESCE(pc.cnt, 0) AS SIGNED) AS cnt \
             FROM ventas_canalventa c \
             LEFT JOIN (SELECT canal_id, COUNT(*) AS cnt FROM ventas_pedido WHERE is_deleted = 0 GROUP BY canal_id) pc ON pc.canal_id = c.id \
             WHERE c.is_deleted = 0 ORDER BY c.nombre ASC",
        )
        .fetch_all(&st.pool),
        sqlx::query_scalar::<_, Decimal>(
            "SELECT dolar_oficial FROM produccion_tipocambio ORDER BY fecha DESC, id DESC LIMIT 1",
        )
        .fetch_optional(&st.pool),
    )?;

    let tipo_cambio: Decimal = tipo_cambio_opt.unwrap_or(Decimal::from(1000));

    let classify_fase = |est_nom: &str, est_env: &str| -> &'static str {
        if est_nom == "Cancelado" { "cancelados" }
        else if est_nom == "Finalizado" { "finalizados" }
        else if matches!(est_env, "DEVOLUCION" | "ENVIO_KOUX" | "RECIBIDO_KOUX") || est_nom == "Devolución" { "devolucion" }
        else if matches!(est_env, "CAMBIO" | "CAMBIO_ENVIAR" | "CAMBIO_EN_CAMINO" | "CAMBIO_ENTREGADO") || est_nom == "Cambio" { "cambio" }
        else if matches!(est_env, "ENVIAR" | "EN_CAMINO" | "ENTREGADO") || matches!(est_nom, "Proceso de Envío" | "Enviado" | "Entregado") { "envio" }
        else { "produccion" }
    };

    let mut fc_prod = 0i64;
    let mut fc_env = 0i64;
    let mut fc_cam = 0i64;
    let mut fc_dev = 0i64;
    let mut fc_fin = 0i64;
    let mut fc_can = 0i64;

    let mut filtered_rows: Vec<&sqlx::mysql::MySqlRow> = Vec::new();
    for r in &ped_rows {
        let est_nom: String = r.get("estado_nombre");
        let est_env: String = r.get("estado_envio");
        let es_may: bool = r.get::<i8, _>("es_mayorista") != 0;
        let fase = classify_fase(&est_nom, &est_env);
        if !es_may {
            match fase {
                "produccion" => fc_prod += 1,
                "envio" => fc_env += 1,
                "cambio" => fc_cam += 1,
                "devolucion" => fc_dev += 1,
                "finalizados" => fc_fin += 1,
                "cancelados" => fc_can += 1,
                _ => {}
            }
        }
        if !canal_actual.is_empty() && r.get::<Option<i64>, _>("canal_id").map(|v| v.to_string()).as_deref() != Some(canal_actual.as_str()) {
            continue;
        }
        if !fase_actual.is_empty() && fase != fase_actual && r.get::<Option<i64>, _>("estado_logistico_id").map(|v| v.to_string()).as_deref() != Some(fase_actual.as_str()) {
            continue;
        }
        let f_iso: String = r.get::<Option<String>, _>("fecha_iso").unwrap_or_default();
        if !fecha_desde.is_empty() && f_iso < fecha_desde { continue; }
        if !fecha_hasta.is_empty() && f_iso > fecha_hasta { continue; }
        if !q_low.is_empty() {
            let pid_s = r.get::<i64, _>("id").to_string();
            let comp: String = r.get("nombre_comprador");
            let cl_n: String = r.get::<Option<String>, _>("cliente_nombre").unwrap_or_default();
            let notas: String = r.get("notas");
            if !pid_s.contains(&q_low) && !comp.to_lowercase().contains(&q_low) && !cl_n.to_lowercase().contains(&q_low) && !notas.to_lowercase().contains(&q_low) {
                continue;
            }
        }
        filtered_rows.push(r);
    }
    filtered_rows.truncate(20);

    let mut det_by_ped: std::collections::HashMap<i64, Vec<sqlx::mysql::MySqlRow>> = std::collections::HashMap::new();
    let mut mov_by_ped: std::collections::HashMap<i64, Vec<sqlx::mysql::MySqlRow>> = std::collections::HashMap::new();
    let mut cbte_by_ped: std::collections::HashMap<i64, sqlx::mysql::MySqlRow> = std::collections::HashMap::new();

    if !filtered_rows.is_empty() {
        let ids_csv = filtered_rows
            .iter()
            .map(|r| r.get::<i64, _>("id").to_string())
            .collect::<Vec<_>>()
            .join(",");
        let sql_det = format!(
            "SELECT dp.pedido_id, dp.id, COALESCE(dp.descripcion, '') AS descripcion, dp.precio_final_cobrado, \
                    COALESCE(dp.moneda_pago, 'ARS') AS moneda_pago, \
                    COALESCE(CAST(uf.notas_medidas AS CHAR), '') AS notas_medidas, \
                    uf.id AS uf_id, m.nombre AS m_nombre, m.talle AS m_talle, m.color AS m_color \
             FROM ventas_detallepedido dp \
             LEFT JOIN produccion_unidadfisica uf ON uf.id = dp.unidad_fisica_id \
             LEFT JOIN produccion_modelo m ON m.id = uf.modelo_id \
             WHERE dp.pedido_id IN ({ids_csv}) AND dp.is_deleted = 0 ORDER BY dp.id ASC"
        );
        let sql_mov = format!(
            "SELECT pedido_id, estado, COALESCE(numero_seguimiento, '') AS tracking, \
                    DATE_FORMAT(DATE_SUB(fecha, INTERVAL 3 HOUR), '%d/%m %H:%i') AS fecha \
             FROM ventas_movimientoenvio WHERE pedido_id IN ({ids_csv}) ORDER BY fecha DESC"
        );
        let sql_cbte = format!(
            "SELECT pedido_id, tipo, CAST(punto_venta AS SIGNED) AS pv, CAST(numero AS SIGNED) AS num, \
                    COALESCE(cae, '') AS cae, DATE_FORMAT(cae_vto, '%d/%m/%Y') AS cae_vto, \
                    COALESCE(resultado, '') AS resultado, COALESCE(CAST(obs_arca AS CHAR), '') AS obs_arca \
             FROM fiscal_comprobanteventa WHERE pedido_id IN ({ids_csv}) ORDER BY id DESC"
        );
        let (all_det, all_mov, all_cbte) = tokio::try_join!(
            sqlx::query(&sql_det).fetch_all(&st.pool),
            sqlx::query(&sql_mov).fetch_all(&st.pool),
            sqlx::query(&sql_cbte).fetch_all(&st.pool),
        )?;
        for dr in all_det {
            det_by_ped.entry(dr.get::<i64, _>("pedido_id")).or_default().push(dr);
        }
        for mr in all_mov {
            mov_by_ped.entry(mr.get::<i64, _>("pedido_id")).or_default().push(mr);
        }
        for cr in all_cbte {
            let pid_c: i64 = cr.get("pedido_id");
            cbte_by_ped.entry(pid_c).or_insert(cr);
        }
    }

    let mut pedidos: Vec<serde_json::Value> = Vec::with_capacity(filtered_rows.len());
    for r in filtered_rows {
        let pid: i64 = r.get("id");
        let det_rows = det_by_ped.remove(&pid).unwrap_or_default();
        let mov_rows = mov_by_ped.remove(&pid).unwrap_or_default();
        let cbte_row = cbte_by_ped.remove(&pid);

        let mut total_ars = Decimal::ZERO;
        let mut total_usd = Decimal::ZERO;
        let mut has_ars = false;
        let mut has_usd = false;
        let items: Vec<serde_json::Value> = det_rows
            .iter()
            .map(|dr| {
                let pr: Decimal = dr.get("precio_final_cobrado");
                let mon: String = dr.get("moneda_pago");
                if mon == "USD" {
                    has_usd = true;
                    total_usd += pr;
                } else {
                    has_ars = true;
                    total_ars += pr;
                }
                let uf_id: Option<i64> = dr.get("uf_id");
                let m_nom: Option<String> = dr.get("m_nombre");
                serde_json::json!({
                    "descripcion": dr.get::<String, _>("descripcion"),
                    "unidad_fisica": uf_id.map(|_| serde_json::json!({
                        "notas_medidas": dr.get::<String, _>("notas_medidas"),
                        "modelo": m_nom.map(|n| serde_json::json!({
                            "nombre": n,
                            "talle": dr.get::<Option<String>, _>("m_talle").unwrap_or_default(),
                            "color": dr.get::<Option<String>, _>("m_color").unwrap_or_default(),
                        })),
                    })),
                })
            })
            .collect();

        let monto_total = total_ars + (total_usd * tipo_cambio);
        let usd_ars = total_usd * tipo_cambio;
        let movimientos_envio: Vec<serde_json::Value> = mov_rows
            .iter()
            .map(|mr| {
                let est: String = mr.get("estado");
                serde_json::json!({
                    "estado": est,
                    "get_estado_display": estado_envio_label(&est),
                    "fecha": mr.get::<Option<String>, _>("fecha").unwrap_or_default(),
                    "numero_seguimiento": mr.get::<String, _>("tracking"),
                })
            })
            .collect();

        let tracking = movimientos_envio
            .first()
            .and_then(|m| m.get("numero_seguimiento").and_then(|v| v.as_str()))
            .unwrap_or("")
            .to_string();

        let est_nom: String = r.get("estado_nombre");
        let est_env: String = r.get("estado_envio");
        let fase = classify_fase(&est_nom, &est_env);
        let (f_label, f_color, f_icon) = match fase {
            "finalizados" => ("Finalizado", "#10b981", "fa-check-circle"),
            "cancelados" => ("Cancelado", "#ef4444", "fa-ban"),
            "envio" => (estado_envio_label(&est_env), "#3b82f6", "fa-truck"),
            "cambio" => ("En Cambio", "#f59e0b", "fa-exchange-alt"),
            "devolucion" => ("En Devolución", "#f97316", "fa-undo"),
            _ => (if est_nom.is_empty() { "En Producción" } else { est_nom.as_str() }, "#8b5cf6", "fa-industry"),
        };

        let comprobante = cbte_row.map(|cr| {
            let tipo: i32 = cr.get("tipo");
            let tipo_lbl = match tipo {
                1 => "Factura A",
                6 => "Factura B",
                11 => "Factura C",
                _ => "Comprobante",
            };
            serde_json::json!({
                "get_tipo_display": tipo_lbl,
                "punto_venta": format!("{:05}", cr.get::<i64, _>("pv")),
                "numero": format!("{:08}", cr.get::<i64, _>("num")),
                "cae": cr.get::<String, _>("cae"),
                "cae_vto": cr.get::<Option<String>, _>("cae_vto").unwrap_or_default(),
                "resultado": cr.get::<String, _>("resultado"),
                "obs_arca": cr.get::<String, _>("obs_arca"),
            })
        });

        let cl_nom: Option<String> = r.get("cliente_nombre");
        let cid: Option<i64> = r.get("canal_id");
        pedidos.push(serde_json::json!({
            "pk": pid,
            "fecha_creacion": r.get::<Option<String>, _>("fecha_creacion").unwrap_or_default(),
            "hora_creacion": r.get::<Option<String>, _>("hora_creacion").unwrap_or_default(),
            "nombre_comprador": r.get::<String, _>("nombre_comprador"),
            "requiere_envio": r.get::<i8, _>("requiere_envio") != 0,
            "cliente": cl_nom.map(|n| serde_json::json!({ "nombre": n })),
            "canal": cid.map(|_| serde_json::json!({
                "nombre": r.get::<String, _>("canal_nombre"),
                "color": r.get::<String, _>("canal_color"),
            })),
            "monto_total": monto_total.round().to_string(),
            "moneda_breakdown": {
                "USD": total_usd.round_dp(2).to_string(),
                "USD_ARS": usd_ars.round().to_string(),
                "mixto": has_ars && has_usd,
                "solo_usd": !has_ars && has_usd,
            },
            "items": items,
            "movimientos_envio": movimientos_envio,
            "comprobante": comprobante,
            "progreso_info": {
                "fase_label": f_label,
                "fase_color": f_color,
                "fase_icono": f_icon,
                "detalle": "",
                "tracking": tracking,
            },
        }));
    }

    let canales: Vec<serde_json::Value> = canales_rows
        .iter()
        .map(|r| {
            let cid = r.get::<i64, _>("id");
            serde_json::json!({
                "pk": cid,
                "pk_str": cid.to_string(),
                "nombre": r.get::<String, _>("nombre"),
                "color": r.get::<String, _>("color"),
                "count": r.get::<i64, _>("cnt"),
            })
        })
        .collect();

    let progreso_fases = serde_json::json!({
        "PRODUCCION": { "label": "Producción", "color": "#8b5cf6", "icono": "fa-industry" },
        "ENVIO": { "label": "Envío", "color": "#3b82f6", "icono": "fa-truck" },
        "CAMBIO": { "label": "Cambio", "color": "#f59e0b", "icono": "fa-exchange-alt" },
        "DEVOLUCION": { "label": "Devolución", "color": "#f97316", "icono": "fa-undo" },
        "FINALIZADO": { "label": "Finalizado", "color": "#10b981", "icono": "fa-check-circle" },
        "CANCELADO": { "label": "Cancelado", "color": "#ef4444", "icono": "fa-ban" },
    });

    let page_num: usize = params.get("page").and_then(|s| s.parse().ok()).unwrap_or(1).max(1);
    let per_page: usize = 20;
    let total_count = pedidos.len();
    let num_pages = ((total_count as f64) / (per_page as f64)).ceil().max(1.0) as usize;
    let page_num = page_num.min(num_pages);
    let start_idx = (page_num - 1) * per_page;
    let end_idx = (start_idx + per_page).min(total_count);
    let pedidos_page: Vec<serde_json::Value> = if start_idx < total_count {
        pedidos[start_idx..end_idx].to_vec()
    } else {
        Vec::new()
    };
    let page_obj = serde_json::json!({
        "number": page_num,
        "has_other_pages": num_pages > 1,
        "has_previous": page_num > 1,
        "has_next": page_num < num_pages,
        "previous_page_number": page_num.saturating_sub(1).max(1),
        "next_page_number": (page_num + 1).min(num_pages),
        "start_index": if total_count == 0 { 0 } else { start_idx + 1 },
        "end_index": end_idx,
        "paginator": { "count": total_count, "num_pages": num_pages },
    });

    let tmpl = st.tpl.get_template("ventas/pedidos.html").map_err(anyhow::Error::from)?;
    let html = tmpl.render(minijinja::context!(
        app_name => "Koux Flexible",
        username => sess.username,
        pedidos => pedidos_page,
        page_obj => page_obj,
        canales => canales,
        canal_actual => canal_actual,
        fase_actual => fase_actual,
        fase_counts => serde_json::json!({
            "produccion": fc_prod,
            "envio": fc_env,
            "cambio": fc_cam,
            "devolucion": fc_dev,
            "finalizados": fc_fin,
            "cancelados": fc_can,
        }),
        fecha_desde => fecha_desde,
        fecha_hasta => fecha_hasta,
        q => q,
        PROGRESO_FASES => progreso_fases,
        tipo_cambio => tipo_cambio.to_string(),
    )).map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

fn estado_envio_label(code: &str) -> &'static str {
    match code {
        "ENVIAR" => "A Enviar",
        "EN_CAMINO" => "En Camino",
        "ENTREGADO" => "Entregado",
        "DEVOLUCION" => "En Devolución",
        "CAMBIO" => "En Cambio",
        "ENVIO_KOUX" => "Envío a Koux",
        "RECIBIDO_KOUX" => "Recibido en Koux",
        "CAMBIO_ENVIAR" => "Cambio a Enviar",
        "CAMBIO_EN_CAMINO" => "Cambio en Camino",
        "CAMBIO_ENTREGADO" => "Cambio Entregado",
        _ => "Sin envío",
    }
}

fn transiciones_envio_for(estado: &str, requiere_envio: bool) -> Vec<serde_json::Value> {
    let items: Vec<(&str, &str)> = match estado {
        "" if requiere_envio => vec![("ENVIAR", "Marcar A Enviar")],
        "" => vec![("CAMBIO", "Iniciar Cambio"), ("DEVOLUCION", "Iniciar Devolución")],
        "ENVIAR" => vec![("EN_CAMINO", "Despachar (En Camino)"), ("ENTREGADO", "Marcar Entregado")],
        "EN_CAMINO" => vec![("ENTREGADO", "Confirmar Entregado"), ("DEVOLUCION", "Devolución"), ("CAMBIO", "Cambio")],
        "ENTREGADO" => vec![("CAMBIO", "Iniciar Cambio"), ("DEVOLUCION", "Iniciar Devolución")],
        "CAMBIO" => vec![("ENVIO_KOUX", "Cliente envía a Koux"), ("RECIBIDO_KOUX", "Recibido en Koux")],
        "DEVOLUCION" => vec![("ENVIO_KOUX", "Cliente envía a Koux"), ("RECIBIDO_KOUX", "Recibido en Koux")],
        "ENVIO_KOUX" => vec![("RECIBIDO_KOUX", "Recibido en Koux")],
        "RECIBIDO_KOUX" => vec![("CAMBIO_ENVIAR", "Cambio a Enviar"), ("CAMBIO_ENTREGADO", "Cambio Entregado")],
        "CAMBIO_ENVIAR" => vec![("CAMBIO_EN_CAMINO", "Despachar Cambio"), ("CAMBIO_ENTREGADO", "Cambio Entregado")],
        "CAMBIO_EN_CAMINO" => vec![("CAMBIO_ENTREGADO", "Cambio Entregado")],
        _ => vec![],
    };
    items
        .into_iter()
        .map(|(k, l)| serde_json::json!({ "key": k, "label": l, "costo_std": "0" }))
        .collect()
}

async fn ui_pedidos_detalle(
    State(st): State<AppState>,
    axum::extract::Path(id): axum::extract::Path<i64>,
) -> Result<Html<String>, ApiError> {
    let pedido_row = sqlx::query(
        "SELECT p.id, p.canal_id, COALESCE(c.nombre, 'Sin canal') AS canal_nombre, \
         COALESCE(NULLIF(c.color, ''), '#6366f1') AS canal_color, \
         p.estado_logistico_id, COALESCE(e.nombre, 'Pendiente') AS estado_nombre, \
         COALESCE(NULLIF(e.color, ''), '#f59e0b') AS estado_color, \
         COALESCE(NULLIF(e.icono, ''), 'fa-tag') AS estado_icono, \
         p.cliente_id, cl.nombre AS cliente_nombre, \
         COALESCE(p.nombre_comprador, '') AS nombre_comprador, \
         COALESCE(p.dni_cuit_cuil, '') AS dni_cuit_cuil, \
         COALESCE(p.telefono_envio, '') AS telefono_envio, \
         COALESCE(p.email_envio, '') AS email_envio, \
         COALESCE(CAST(p.direccion_envio AS CHAR), '') AS direccion_envio, \
         COALESCE(p.localidad_envio, '') AS localidad_envio, \
         COALESCE(CAST(p.notas AS CHAR), '') AS notas, \
         COALESCE(p.requiere_envio, 0) AS requiere_envio, \
         COALESCE(p.estado_envio, '') AS estado_envio, \
         COALESCE(p.monto_sena, 0) AS monto_sena, \
         COALESCE(p.moneda_sena, 'ARS') AS moneda_sena, \
         DATE_FORMAT(DATE_SUB(p.fecha_creacion, INTERVAL 3 HOUR), '%d/%m/%Y %H:%i') AS fecha_creacion \
         FROM ventas_pedido p \
         LEFT JOIN ventas_canalventa c ON c.id = p.canal_id \
         LEFT JOIN ventas_estadopedido e ON e.id = p.estado_logistico_id \
         LEFT JOIN ventas_cliente cl ON cl.id = p.cliente_id \
         WHERE p.id = ?",
    )
    .bind(id)
    .fetch_optional(&st.pool)
    .await?
    .ok_or_else(|| ApiError(anyhow::anyhow!("Pedido #{} no encontrado", id)))?;

    let (
        det_rows,
        cambiados_rows,
        pagos_rows,
        img_rows,
        mov_rows,
        canales_rows,
        mp_rows,
        clientes_rows,
        stock_rows,
        modelos_rows,
        talleres_conf_rows,
        talleres_corte_rows,
        vinc_rows,
        claims_rows,
    ) = tokio::try_join!(
        sqlx::query(
            "SELECT dp.id, COALESCE(dp.descripcion, '') AS descripcion, \
             COALESCE(dp.precio_final_cobrado, 0) AS precio_final_cobrado, \
             COALESCE(dp.moneda_pago, 'ARS') AS moneda_pago, \
             dp.metodo_pago_id, mp.nombre AS metodo_pago_nombre, \
             COALESCE(dp.costo_insumos_manual, 0) AS costo_insumos_manual, \
             COALESCE(dp.costo_corte_manual, 0) AS costo_corte_manual, \
             COALESCE(dp.costo_confeccion_manual, 0) AS costo_confeccion_manual, \
             dp.unidad_fisica_id, \
             uf.estado_produccion, COALESCE(uf.es_personalizada, 0) AS es_personalizada, \
             COALESCE(uf.es_arreglo, 0) AS es_arreglo, \
             COALESCE(CAST(uf.notas_medidas AS CHAR), '') AS notas_medidas, \
             COALESCE(CAST(uf.notas_produccion AS CHAR), '') AS notas_produccion, \
             DATE_FORMAT(DATE_SUB(uf.fecha_corte, INTERVAL 3 HOUR), '%d/%m') AS fecha_corte, \
             DATE_FORMAT(DATE_SUB(uf.fecha_confeccion, INTERVAL 3 HOUR), '%d/%m') AS fecha_confeccion, \
             DATE_FORMAT(DATE_SUB(uf.fecha_stock, INTERVAL 3 HOUR), '%d/%m') AS fecha_stock, \
             DATE_FORMAT(DATE_SUB(uf.fecha_vendido, INTERVAL 3 HOUR), '%d/%m') AS fecha_vendido, \
             m.id AS modelo_id, m.nombre AS modelo_nombre, m.talle AS modelo_talle, \
             m.color AS modelo_color, m.genero AS modelo_genero \
             FROM ventas_detallepedido dp \
             LEFT JOIN ventas_metodopago mp ON mp.id = dp.metodo_pago_id \
             LEFT JOIN produccion_unidadfisica uf ON uf.id = dp.unidad_fisica_id \
             LEFT JOIN produccion_modelo m ON m.id = uf.modelo_id \
             WHERE dp.pedido_id = ? AND dp.is_deleted = 0 \
             ORDER BY dp.id ASC"
        )
        .bind(id)
        .fetch_all(&st.pool),
        sqlx::query(
            "SELECT dp.id, COALESCE(dp.descripcion, '') AS descripcion, \
             COALESCE(dp.precio_final_cobrado, 0) AS precio_final_cobrado, \
             dp.unidad_fisica_id, m.nombre AS modelo_nombre, m.talle AS modelo_talle, m.color AS modelo_color \
             FROM ventas_detallepedido dp \
             LEFT JOIN produccion_unidadfisica uf ON uf.id = dp.unidad_fisica_id \
             LEFT JOIN produccion_modelo m ON m.id = uf.modelo_id \
             WHERE dp.pedido_id = ? AND dp.is_deleted = 1 ORDER BY dp.id DESC"
        )
        .bind(id)
        .fetch_all(&st.pool),
        sqlx::query(
            "SELECT pg.id, pg.monto, COALESCE(pg.moneda, 'ARS') AS moneda, \
             COALESCE(pg.notas, '') AS notas, DATE_FORMAT(DATE_SUB(pg.fecha, INTERVAL 3 HOUR), '%d/%m/%y %H:%i') AS fecha, \
             pg.metodo_pago_id, mp.nombre AS metodo_pago_nombre \
             FROM ventas_pagopedido pg \
             LEFT JOIN ventas_metodopago mp ON mp.id = pg.metodo_pago_id \
             WHERE pg.pedido_id = ? ORDER BY pg.fecha ASC"
        )
        .bind(id)
        .fetch_all(&st.pool),
        sqlx::query(
            "SELECT id, imagen, COALESCE(descripcion, '') AS descripcion \
             FROM ventas_imagenpedido WHERE pedido_id = ? ORDER BY id DESC"
        )
        .bind(id)
        .fetch_all(&st.pool),
        sqlx::query(
            "SELECT id, estado, COALESCE(costo, 0) AS costo, \
             COALESCE(numero_seguimiento, '') AS numero_seguimiento, \
             COALESCE(CAST(notas AS CHAR), '') AS notas, \
             DATE_FORMAT(fecha, '%d/%m %H:%i') AS fecha, \
             COALESCE(correo_estado, '') AS correo_estado, \
             COALESCE(correo_error, '') AS correo_error, \
             DATE_FORMAT(correo_consultado_en, '%d/%m/%Y %H:%i') AS correo_consultado_en \
             FROM ventas_movimientoenvio WHERE pedido_id = ? ORDER BY fecha DESC"
        )
        .bind(id)
        .fetch_all(&st.pool),
        sqlx::query(
            "SELECT id, nombre, COALESCE(NULLIF(color, ''), '#6366f1') AS color \
             FROM ventas_canalventa WHERE is_deleted = 0 ORDER BY nombre ASC"
        )
        .fetch_all(&st.pool),
        sqlx::query("SELECT id, nombre FROM ventas_metodopago WHERE activo = 1 ORDER BY nombre ASC")
            .fetch_all(&st.pool),
        sqlx::query(
            "SELECT id, nombre, COALESCE(telefono, '') AS telefono, COALESCE(email, '') AS email, \
             COALESCE(CAST(direccion AS CHAR), '') AS direccion \
             FROM ventas_cliente WHERE es_mayorista = 1 AND is_deleted = 0 ORDER BY nombre ASC"
        )
        .fetch_all(&st.pool),
        sqlx::query(
            "SELECT m.id AS modelo_id, m.nombre, m.genero, m.talle, m.color, m.precio_lista, \
             COUNT(uf.id) AS stock_disponible \
             FROM produccion_unidadfisica uf \
             JOIN produccion_modelo m ON m.id = uf.modelo_id \
             WHERE uf.estado_produccion = 'STOCK' AND uf.is_deleted = 0 \
               AND uf.deposito_id IS NULL AND uf.pedido_id IS NULL AND uf.es_arreglo = 0 \
               AND NOT EXISTS (SELECT 1 FROM ventas_detallepedido dp WHERE dp.unidad_fisica_id = uf.id AND dp.is_deleted = 0) \
             GROUP BY m.id, m.nombre, m.genero, m.talle, m.color, m.precio_lista \
             ORDER BY m.nombre ASC, m.talle ASC, m.color ASC"
        )
        .fetch_all(&st.pool),
        sqlx::query(
            "SELECT id, nombre, talle, color, genero, precio_lista \
             FROM produccion_modelo WHERE is_deleted = 0 ORDER BY nombre ASC, talle ASC, color ASC"
        )
        .fetch_all(&st.pool),
        sqlx::query(
            "SELECT id, nombre, COALESCE(precio_estandar_confeccion, 0) AS precio_estandar_confeccion \
             FROM produccion_taller WHERE is_deleted = 0 AND tipo IN ('CONFECCION', 'AMBOS') ORDER BY nombre ASC"
        )
        .fetch_all(&st.pool),
        sqlx::query(
            "SELECT id, nombre, COALESCE(precio_estandar_corte, 0) AS precio_estandar_corte \
             FROM produccion_taller WHERE is_deleted = 0 AND tipo IN ('CORTE', 'AMBOS') ORDER BY nombre ASC"
        )
        .fetch_all(&st.pool),
        sqlx::query(
            "SELECT id, source, external_id, COALESCE(ml_last_status, '') AS ml_last_status, \
             DATE_FORMAT(created_at, '%d/%m/%Y %H:%i') AS created_at \
             FROM ventas_pedidoexternovinculo WHERE pedido_id = ? ORDER BY created_at DESC"
        )
        .bind(id)
        .fetch_all(&st.pool),
        sqlx::query(
            "SELECT ml_claim_id, COALESCE(claim_type, '') AS claim_type, COALESCE(status, 'open') AS status \
             FROM ventas_mlorderclaim WHERE pedido_id = ? ORDER BY id DESC LIMIT 10"
        )
        .bind(id)
        .fetch_all(&st.pool),
    )?;

    let tipo_cambio: Decimal = sqlx::query_scalar(
        "SELECT dolar_oficial FROM produccion_tipocambio ORDER BY fecha DESC, id DESC LIMIT 1",
    )
    .fetch_optional(&st.pool)
    .await?
    .unwrap_or(Decimal::from(1000));

    // Historial de producción por unidad física (desde produccion_historicalunidadfisica)
    let mut historiales_prod: std::collections::HashMap<i64, Vec<serde_json::Value>> =
        std::collections::HashMap::new();
    let hist_u_rows = sqlx::query(
        "SELECT h.id, h.estado_produccion, h.history_type, \
         DATE_FORMAT(DATE_SUB(h.history_date, INTERVAL 3 HOUR), '%d/%m/%Y %H:%i') AS h_date, \
         COALESCE(NULLIF(TRIM(CONCAT(COALESCE(u.first_name,''), ' ', COALESCE(u.last_name,''))), ''), u.username, 'Sistema') AS user_name, \
         tconf.nombre AS taller_conf, tcorte.nombre AS taller_corte \
         FROM produccion_historicalunidadfisica h \
         LEFT JOIN auth_user u ON u.id = h.history_user_id \
         LEFT JOIN produccion_taller tconf ON tconf.id = h.taller_confeccion_id \
         LEFT JOIN produccion_taller tcorte ON tcorte.id = h.taller_corte_id \
         WHERE h.id IN (SELECT unidad_fisica_id FROM ventas_detallepedido WHERE pedido_id = ? AND unidad_fisica_id IS NOT NULL) \
         ORDER BY h.id ASC, h.history_date ASC",
    )
    .bind(id)
    .fetch_all(&st.pool)
    .await
    .unwrap_or_default();

    for r in &hist_u_rows {
        let uid: i64 = sqlx::Row::get(r, "id");
        let est_code: String = sqlx::Row::get(r, "estado_produccion");
        let est_label = match est_code.as_str() {
            "PENDIENTE" => "Pendiente de Inicio",
            "CORTE" => "En Taller de Corte",
            "CORTE_LISTO" => "Corte Listo en Stock",
            "CONFECCION" => "En Confección",
            "STOCK" => "En Stock Local",
            "VENDIDO" => "Vendido",
            "PERSONALIZADA" => "Personalizada/Pendiente",
            _ => &est_code,
        };
        let t_conf: Option<String> = sqlx::Row::get(r, "taller_conf");
        let t_corte: Option<String> = sqlx::Row::get(r, "taller_corte");
        let taller = t_conf.or(t_corte);
        let list = historiales_prod.entry(uid).or_default();
        if let Some(last) = list.last() {
            let same_est = last.get("estado_code").and_then(|v| v.as_str()) == Some(est_code.as_str());
            let same_t = last.get("taller").and_then(|v| v.as_str()) == taller.as_deref();
            if same_est && same_t {
                continue;
            }
        }
        list.push(serde_json::json!({
            "date": sqlx::Row::get::<Option<String>, _>(r, "h_date").unwrap_or_default(),
            "estado_code": est_code,
            "estado_label": est_label,
            "taller": taller,
            "user": sqlx::Row::get::<String, _>(r, "user_name"),
            "history_type": sqlx::Row::get::<String, _>(r, "history_type"),
        }));
    }

    // Historial unificado del pedido (ventas_historicalpedido + ventas_historicaldetallepedido + ventas_historicalpagopedido)
    let mut pedido_historial_diff: Vec<(String, serde_json::Value)> = Vec::new();
    let hp_rows = sqlx::query(
        "SELECT h.history_date AS raw_dt, \
         DATE_FORMAT(DATE_SUB(h.history_date, INTERVAL 3 HOUR), '%d/%m/%Y %H:%i') AS h_date, \
         h.history_type, \
         COALESCE(NULLIF(TRIM(CONCAT(COALESCE(u.first_name,''), ' ', COALESCE(u.last_name,''))), ''), u.username, 'Sistema') AS user_name, \
         COALESCE(c.nombre, '') AS canal_nombre, COALESCE(e.nombre, '') AS estado_nombre, \
         COALESCE(h.nombre_comprador, '') AS nombre_comprador, \
         COALESCE(h.estado_envio, '') AS estado_envio, \
         COALESCE(h.requiere_envio, 0) AS requiere_envio, \
         COALESCE(CAST(h.notas AS CHAR), '') AS notas \
         FROM ventas_historicalpedido h \
         LEFT JOIN auth_user u ON u.id = h.history_user_id \
         LEFT JOIN ventas_canalventa c ON c.id = h.canal_id \
         LEFT JOIN ventas_estadopedido e ON e.id = h.estado_logistico_id \
         WHERE h.id = ? ORDER BY h.history_date ASC LIMIT 60",
    )
    .bind(id)
    .fetch_all(&st.pool)
    .await
    .unwrap_or_default();

    let mut prev_hp: Option<(String, String, String, String, bool, String)> = None;
    for r in &hp_rows {
        let raw_dt: chrono::NaiveDateTime = sqlx::Row::get(r, "raw_dt");
        let h_date: String = sqlx::Row::get::<Option<String>, _>(r, "h_date").unwrap_or_default();
        let h_type: String = sqlx::Row::get(r, "history_type");
        let u_name: String = sqlx::Row::get(r, "user_name");
        let cur = (
            sqlx::Row::get::<String, _>(r, "canal_nombre"),
            sqlx::Row::get::<String, _>(r, "estado_nombre"),
            sqlx::Row::get::<String, _>(r, "nombre_comprador"),
            sqlx::Row::get::<String, _>(r, "estado_envio"),
            sqlx::Row::get::<i8, _>(r, "requiere_envio") != 0,
            sqlx::Row::get::<String, _>(r, "notas"),
        );
        let mut changes: Vec<serde_json::Value> = Vec::new();
        if let Some(ref prev) = prev_hp {
            let mut push_diff = |label: &str, old: &str, new: &str| {
                if old != new {
                    changes.push(serde_json::json!({
                        "label": label,
                        "old_display": if old.is_empty() { "—" } else { old },
                        "new_display": if new.is_empty() { "—" } else { new },
                    }));
                }
            };
            push_diff("Canal", &prev.0, &cur.0);
            push_diff("Estado", &prev.1, &cur.1);
            push_diff("Comprador", &prev.2, &cur.2);
            push_diff("Estado de envío", &prev.3, &cur.3);
            if prev.4 != cur.4 {
                push_diff("Requiere envío", if prev.4 { "Sí" } else { "No" }, if cur.4 { "Sí" } else { "No" });
            }
            push_diff("Notas", &prev.5, &cur.5);
        }
        if h_type == "+" || !changes.is_empty() {
            pedido_historial_diff.push((
                raw_dt.to_string(),
                serde_json::json!({
                    "history_date": h_date,
                    "history_type": h_type,
                    "history_user": { "display_name": u_name },
                    "badge": Option::<String>::None,
                    "badge_class": "",
                    "icon": "",
                    "description": if h_type == "+" { Some("Pedido creado") } else { None },
                    "changes": changes,
                }),
            ));
        }
        prev_hp = Some(cur);
    }

    let hpg_rows = sqlx::query(
        "SELECT h.history_date AS raw_dt, \
         DATE_FORMAT(DATE_SUB(h.history_date, INTERVAL 3 HOUR), '%d/%m/%Y %H:%i') AS h_date, \
         h.history_type, h.monto, COALESCE(h.moneda, 'ARS') AS moneda, COALESCE(h.notas, '') AS notas, \
         COALESCE(NULLIF(TRIM(CONCAT(COALESCE(u.first_name,''), ' ', COALESCE(u.last_name,''))), ''), u.username, 'Sistema') AS user_name \
         FROM ventas_historicalpagopedido h \
         LEFT JOIN auth_user u ON u.id = h.history_user_id \
         WHERE h.pedido_id = ? ORDER BY h.history_date DESC LIMIT 30",
    )
    .bind(id)
    .fetch_all(&st.pool)
    .await
    .unwrap_or_default();

    for r in &hpg_rows {
        let raw_dt: chrono::NaiveDateTime = sqlx::Row::get(r, "raw_dt");
        let h_date: String = sqlx::Row::get::<Option<String>, _>(r, "h_date").unwrap_or_default();
        let h_type: String = sqlx::Row::get(r, "history_type");
        let monto: Decimal = sqlx::Row::get(r, "monto");
        let moneda: String = sqlx::Row::get(r, "moneda");
        let notas: String = sqlx::Row::get(r, "notas");
        let u_name: String = sqlx::Row::get(r, "user_name");
        let (badge, badge_cls, icon, desc) = if h_type == "+" {
            (
                "Pago registrado",
                "inline-flex items-center gap-1 text-[11px] font-bold text-emerald-700 bg-emerald-100 px-2 py-0.5 rounded-full",
                "fa-money-bill-wave",
                format!("Pago {moneda} ${monto}{}", if notas.is_empty() { String::new() } else { format!(" · {notas}") }),
            )
        } else if h_type == "-" {
            (
                "Pago eliminado",
                "inline-flex items-center gap-1 text-[11px] font-bold text-red-700 bg-red-100 px-2 py-0.5 rounded-full",
                "fa-trash",
                format!("Pago eliminado {moneda} ${monto}"),
            )
        } else {
            continue;
        };
        pedido_historial_diff.push((
            raw_dt.to_string(),
            serde_json::json!({
                "history_date": h_date,
                "history_type": h_type,
                "history_user": { "display_name": u_name },
                "badge": badge,
                "badge_class": badge_cls,
                "icon": icon,
                "description": desc,
                "changes": Vec::<serde_json::Value>::new(),
            }),
        ));
    }
    pedido_historial_diff.sort_by(|a, b| b.0.cmp(&a.0));
    let pedido_historial_vals: Vec<serde_json::Value> =
        pedido_historial_diff.into_iter().map(|x| x.1).collect();

    // Órdenes pendientes locales sin vincular (Mercado Libre)
    let unlinked_woo_orders: Vec<serde_json::Value> = Vec::new();

    let unlinked_ml_rows = sqlx::query(
        "SELECT DISTINCT m.ml_order_id, COALESCE(NULLIF(m.ml_item_title, ''), 'Comprador') AS buyer \
         FROM ventas_mlpendingitem m \
         WHERE m.resolved = 0 \
           AND NOT EXISTS (SELECT 1 FROM ventas_pedidoexternovinculo v WHERE v.source = 'mercadolibre' AND v.external_id = m.ml_order_id) \
         ORDER BY m.id DESC LIMIT 25",
    )
    .fetch_all(&st.pool)
    .await
    .unwrap_or_default();
    let unlinked_ml_orders: Vec<serde_json::Value> = unlinked_ml_rows
        .iter()
        .map(|r| {
            let mid: String = sqlx::Row::get(r, "ml_order_id");
            let buyer: String = sqlx::Row::get(r, "buyer");
            serde_json::json!({ "id": mid, "label": format!("#{mid} — {buyer}") })
        })
        .collect();

    let comp_row = sqlx::query(
        "SELECT id, CAST(punto_venta AS SIGNED) AS punto_venta, CAST(numero AS SIGNED) AS numero, \
         COALESCE(cae, '') AS cae, \
         DATE_FORMAT(cae_vto, '%d/%m/%Y') AS vencimiento_cae, \
         COALESCE(total, 0) AS total, COALESCE(resultado, '') AS resultado \
         FROM fiscal_comprobanteventa WHERE pedido_id = ? ORDER BY id DESC LIMIT 1",
    )
    .bind(id)
    .fetch_optional(&st.pool)
    .await?;

    let comprobante_fiscal: Option<serde_json::Value> = comp_row.map(|r| {
        let res_str: String = sqlx::Row::get(&r, "resultado");
        let cae: String = sqlx::Row::get(&r, "cae");
        let pv: i64 = sqlx::Row::get(&r, "punto_venta");
        let num: i64 = sqlx::Row::get(&r, "numero");
        serde_json::json!({
            "pk": sqlx::Row::get::<i64, _>(&r, "id"),
            "cae": cae,
            "vencimiento_cae": sqlx::Row::get::<Option<String>, _>(&r, "vencimiento_cae").unwrap_or_default(),
            "total": sqlx::Row::get::<Decimal, _>(&r, "total").to_string(),
            "resultado": res_str,
            "esta_aprobado": res_str == "A" && !cae.is_empty(),
            "label": format!("{:04}-{:08}", pv, num),
        })
    });

    let mut monto_total = Decimal::ZERO;
    let detalles: Vec<serde_json::Value> = det_rows
        .iter()
        .map(|r| {
            let precio: Decimal = sqlx::Row::get(r, "precio_final_cobrado");
            let mon: String = sqlx::Row::get(r, "moneda_pago");
            let precio_ars = if mon == "USD" { precio * tipo_cambio } else { precio };
            monto_total += precio_ars;
            let uf_id: Option<i64> = sqlx::Row::get(r, "unidad_fisica_id");
            let es_arr: bool = sqlx::Row::get::<i8, _>(r, "es_arreglo") != 0;
            let es_pers: bool = sqlx::Row::get::<i8, _>(r, "es_personalizada") != 0;
            let tipo_item = if es_arr {
                "ARREGLO"
            } else if es_pers {
                "PERSONALIZADA"
            } else if uf_id.is_some() {
                "STOCK"
            } else {
                "LIBRE"
            };
            let unidad_fisica = uf_id.map(|u_pk| {
                let m_id: Option<i64> = sqlx::Row::get(r, "modelo_id");
                let modelo = m_id.map(|mpk| {
                    let m_nom = sqlx::Row::get::<Option<String>, _>(r, "modelo_nombre").unwrap_or_default();
                    let m_tal = sqlx::Row::get::<Option<String>, _>(r, "modelo_talle").unwrap_or_default();
                    let m_col = sqlx::Row::get::<Option<String>, _>(r, "modelo_color").unwrap_or_default();
                    serde_json::json!({
                        "pk": mpk,
                        "nombre": m_nom,
                        "talle": m_tal,
                        "color": m_col,
                        "label": format!("{m_nom} - {m_tal} - {m_col}"),
                        "genero": sqlx::Row::get::<Option<String>, _>(r, "modelo_genero").unwrap_or_default(),
                    })
                });
                serde_json::json!({
                    "pk": u_pk,
                    "estado_produccion": sqlx::Row::get::<Option<String>, _>(r, "estado_produccion").unwrap_or_default(),
                    "es_personalizada": es_pers,
                    "es_arreglo": es_arr,
                    "notas_medidas": sqlx::Row::get::<String, _>(r, "notas_medidas"),
                    "notas_produccion": sqlx::Row::get::<String, _>(r, "notas_produccion"),
                    "fecha_corte": sqlx::Row::get::<Option<String>, _>(r, "fecha_corte"),
                    "fecha_confeccion": sqlx::Row::get::<Option<String>, _>(r, "fecha_confeccion"),
                    "fecha_stock": sqlx::Row::get::<Option<String>, _>(r, "fecha_stock"),
                    "fecha_vendido": sqlx::Row::get::<Option<String>, _>(r, "fecha_vendido"),
                    "modelo": modelo,
                    "historial_list": historiales_prod.get(&u_pk).cloned().unwrap_or_default(),
                })
            });
            let mp_id: Option<i64> = sqlx::Row::get(r, "metodo_pago_id");
            let metodo_pago = mp_id.map(|mpk| {
                serde_json::json!({
                    "pk": mpk,
                    "nombre": sqlx::Row::get::<Option<String>, _>(r, "metodo_pago_nombre").unwrap_or_default(),
                })
            });
            serde_json::json!({
                "pk": sqlx::Row::get::<i64, _>(r, "id"),
                "descripcion": sqlx::Row::get::<String, _>(r, "descripcion"),
                "precio_final_cobrado": precio.to_string(),
                "precio_ars": precio_ars.to_string(),
                "moneda_pago": mon,
                "metodo_pago": metodo_pago,
                "tipo_item": tipo_item,
                "costo_insumos_manual": sqlx::Row::get::<Decimal, _>(r, "costo_insumos_manual").to_string(),
                "costo_corte_manual": sqlx::Row::get::<Decimal, _>(r, "costo_corte_manual").to_string(),
                "costo_confeccion_manual": sqlx::Row::get::<Decimal, _>(r, "costo_confeccion_manual").to_string(),
                "unidad_fisica": unidad_fisica,
            })
        })
        .collect();

    let items_cambiados: Vec<serde_json::Value> = cambiados_rows
        .iter()
        .map(|r| {
            let uf_id: Option<i64> = sqlx::Row::get(r, "unidad_fisica_id");
            let m_nom: Option<String> = sqlx::Row::get(r, "modelo_nombre");
            let unidad_fisica = uf_id.map(|upk| {
                let modelo = m_nom.as_ref().map(|n| {
                    serde_json::json!({
                        "nombre": n,
                        "talle": sqlx::Row::get::<Option<String>, _>(r, "modelo_talle").unwrap_or_default(),
                        "color": sqlx::Row::get::<Option<String>, _>(r, "modelo_color").unwrap_or_default(),
                    })
                });
                serde_json::json!({ "pk": upk, "modelo": modelo })
            });
            serde_json::json!({
                "pk": sqlx::Row::get::<i64, _>(r, "id"),
                "descripcion": sqlx::Row::get::<String, _>(r, "descripcion"),
                "precio_final_cobrado": sqlx::Row::get::<Decimal, _>(r, "precio_final_cobrado").to_string(),
                "unidad_fisica": unidad_fisica,
            })
        })
        .collect();

    let mut total_pagado = Decimal::ZERO;
    let pagos_pedido: Vec<serde_json::Value> = pagos_rows
        .iter()
        .map(|r| {
            let monto: Decimal = sqlx::Row::get(r, "monto");
            let mon: String = sqlx::Row::get(r, "moneda");
            total_pagado += if mon == "USD" { monto * tipo_cambio } else { monto };
            let mp_id: Option<i64> = sqlx::Row::get(r, "metodo_pago_id");
            let metodo_pago = mp_id.map(|mpk| {
                serde_json::json!({
                    "pk": mpk,
                    "nombre": sqlx::Row::get::<Option<String>, _>(r, "metodo_pago_nombre").unwrap_or_default(),
                })
            });
            serde_json::json!({
                "pk": sqlx::Row::get::<i64, _>(r, "id"),
                "monto": monto.to_string(),
                "moneda": mon,
                "notas": sqlx::Row::get::<String, _>(r, "notas"),
                "fecha": sqlx::Row::get::<Option<String>, _>(r, "fecha").unwrap_or_default(),
                "metodo_pago": metodo_pago,
            })
        })
        .collect();

    let monto_sena: Decimal = sqlx::Row::get(&pedido_row, "monto_sena");
    if total_pagado == Decimal::ZERO && monto_sena > Decimal::ZERO {
        total_pagado = monto_sena;
    }
    let saldo_pendiente = (monto_total - total_pagado).max(Decimal::ZERO);

    let canal_id: Option<i64> = sqlx::Row::get(&pedido_row, "canal_id");
    let canal_nombre: String = sqlx::Row::get(&pedido_row, "canal_nombre");
    let canal_color: String = sqlx::Row::get(&pedido_row, "canal_color");
    let estado_id: Option<i64> = sqlx::Row::get(&pedido_row, "estado_logistico_id");
    let estado_nombre: String = sqlx::Row::get(&pedido_row, "estado_nombre");
    let estado_color: String = sqlx::Row::get(&pedido_row, "estado_color");
    let estado_icono: String = sqlx::Row::get(&pedido_row, "estado_icono");
    let cliente_id: Option<i64> = sqlx::Row::get(&pedido_row, "cliente_id");
    let cliente_nombre: Option<String> = sqlx::Row::get(&pedido_row, "cliente_nombre");
    let requiere_envio: bool = sqlx::Row::get::<i8, _>(&pedido_row, "requiere_envio") != 0;
    let estado_envio: String = sqlx::Row::get(&pedido_row, "estado_envio");

    let pedido_json = serde_json::json!({
        "pk": id,
        "canal": canal_id.map(|cid| serde_json::json!({ "pk": cid, "nombre": canal_nombre, "color": canal_color })),
        "estado_logistico": estado_id.map(|eid| serde_json::json!({ "pk": eid, "nombre": estado_nombre, "color": estado_color, "icono": estado_icono })),
        "cliente": cliente_id.map(|clid| serde_json::json!({ "pk": clid, "nombre": cliente_nombre.unwrap_or_default() })),
        "nombre_comprador": sqlx::Row::get::<String, _>(&pedido_row, "nombre_comprador"),
        "dni_cuit_cuil": sqlx::Row::get::<String, _>(&pedido_row, "dni_cuit_cuil"),
        "telefono_envio": sqlx::Row::get::<String, _>(&pedido_row, "telefono_envio"),
        "email_envio": sqlx::Row::get::<String, _>(&pedido_row, "email_envio"),
        "direccion_envio": sqlx::Row::get::<String, _>(&pedido_row, "direccion_envio"),
        "localidad_envio": sqlx::Row::get::<String, _>(&pedido_row, "localidad_envio"),
        "notas": sqlx::Row::get::<String, _>(&pedido_row, "notas"),
        "requiere_envio": requiere_envio,
        "estado_envio": estado_envio,
        "get_estado_envio_display": estado_envio_label(&estado_envio),
        "monto_sena": if monto_sena > Decimal::ZERO { serde_json::json!(monto_sena.to_string().parse::<f64>().unwrap_or(0.0)) } else { serde_json::json!(0) },
        "moneda_sena": sqlx::Row::get::<String, _>(&pedido_row, "moneda_sena"),
        "monto_total": monto_total.to_string().parse::<f64>().unwrap_or(0.0),
        "total_pagado": total_pagado.to_string().parse::<f64>().unwrap_or(0.0),
        "saldo_pendiente": saldo_pendiente.to_string().parse::<f64>().unwrap_or(0.0),
        "esta_abonado": monto_total > Decimal::ZERO && saldo_pendiente <= Decimal::ZERO,
        "fecha_creacion": sqlx::Row::get::<Option<String>, _>(&pedido_row, "fecha_creacion").unwrap_or_default(),
    });

    let imagenes: Vec<serde_json::Value> = img_rows
        .iter()
        .map(|r| {
            let path: String = sqlx::Row::get(r, "imagen");
            serde_json::json!({
                "pk": sqlx::Row::get::<i64, _>(r, "id"),
                "imagen": { "url": format!("/media/{}", path.trim_start_matches('/')) },
                "descripcion": sqlx::Row::get::<String, _>(r, "descripcion"),
            })
        })
        .collect();

    let movimientos: Vec<serde_json::Value> = mov_rows
        .iter()
        .map(|r| {
            let est: String = sqlx::Row::get(r, "estado");
            serde_json::json!({
                "pk": sqlx::Row::get::<i64, _>(r, "id"),
                "estado": est,
                "get_estado_display": estado_envio_label(&est),
                "costo": sqlx::Row::get::<Decimal, _>(r, "costo").to_string(),
                "numero_seguimiento": sqlx::Row::get::<String, _>(r, "numero_seguimiento"),
                "notas": sqlx::Row::get::<String, _>(r, "notas"),
                "fecha": sqlx::Row::get::<Option<String>, _>(r, "fecha").unwrap_or_default(),
                "correo_estado": sqlx::Row::get::<String, _>(r, "correo_estado"),
                "correo_error": sqlx::Row::get::<String, _>(r, "correo_error"),
                "correo_consultado_en": sqlx::Row::get::<Option<String>, _>(r, "correo_consultado_en").unwrap_or_default(),
                "correo_eventos_json": Vec::<serde_json::Value>::new(),
            })
        })
        .collect();

    let movimientos_con_seguimiento: Vec<serde_json::Value> = movimientos
        .iter()
        .filter(|m| {
            m.get("numero_seguimiento")
                .and_then(|v| v.as_str())
                .is_some_and(|s| !s.is_empty())
        })
        .cloned()
        .collect();

    let canales: Vec<serde_json::Value> = canales_rows
        .iter()
        .map(|r| {
            serde_json::json!({
                "pk": sqlx::Row::get::<i64, _>(r, "id"),
                "nombre": sqlx::Row::get::<String, _>(r, "nombre"),
                "color": sqlx::Row::get::<String, _>(r, "color"),
            })
        })
        .collect();

    let metodos_pago: Vec<serde_json::Value> = mp_rows
        .iter()
        .map(|r| {
            serde_json::json!({
                "pk": sqlx::Row::get::<i64, _>(r, "id"),
                "nombre": sqlx::Row::get::<String, _>(r, "nombre"),
            })
        })
        .collect();

    let mut clientes_contacto = serde_json::Map::new();
    let clientes_mayoristas: Vec<serde_json::Value> = clientes_rows
        .iter()
        .map(|r| {
            let cpk: i64 = sqlx::Row::get(r, "id");
            let tel: String = sqlx::Row::get(r, "telefono");
            let email: String = sqlx::Row::get(r, "email");
            let dir: String = sqlx::Row::get(r, "direccion");
            clientes_contacto.insert(
                cpk.to_string(),
                serde_json::json!({ "telefono": tel, "email": email, "direccion": dir }),
            );
            serde_json::json!({
                "pk": cpk,
                "nombre": sqlx::Row::get::<String, _>(r, "nombre"),
            })
        })
        .collect();

    let mut modelos_con_stock: Vec<(String, usize, String, serde_json::Value)> = stock_rows
        .iter()
        .map(|r| {
            let nombre: String = sqlx::Row::get(r, "nombre");
            let talle: String = sqlx::Row::get(r, "talle");
            let color: String = sqlx::Row::get(r, "color");
            let val = serde_json::json!({
                "pk": sqlx::Row::get::<i64, _>(r, "modelo_id"),
                "nombre": nombre,
                "genero": sqlx::Row::get::<String, _>(r, "genero"),
                "talle": talle,
                "color": color,
                "precio_lista": sqlx::Row::get::<Decimal, _>(r, "precio_lista").to_string(),
                "stock_disponible": sqlx::Row::get::<i64, _>(r, "stock_disponible"),
            });
            (nombre, talle_sort_key(&talle), color, val)
        })
        .collect();
    modelos_con_stock.sort_by(|a, b| a.0.cmp(&b.0).then(a.1.cmp(&b.1)).then(a.2.cmp(&b.2)));
    let modelos_con_stock_vals: Vec<serde_json::Value> =
        modelos_con_stock.into_iter().map(|x| x.3).collect();

    let todos_modelos: Vec<serde_json::Value> = modelos_rows
        .iter()
        .map(|r| {
            serde_json::json!({
                "pk": sqlx::Row::get::<i64, _>(r, "id"),
                "nombre": sqlx::Row::get::<String, _>(r, "nombre"),
                "talle": sqlx::Row::get::<String, _>(r, "talle"),
                "color": sqlx::Row::get::<String, _>(r, "color"),
                "genero": sqlx::Row::get::<String, _>(r, "genero"),
                "precio_lista": sqlx::Row::get::<Decimal, _>(r, "precio_lista").to_string(),
            })
        })
        .collect();

    let talleres_confeccion: Vec<serde_json::Value> = talleres_conf_rows
        .iter()
        .map(|r| {
            serde_json::json!({
                "pk": sqlx::Row::get::<i64, _>(r, "id"),
                "nombre": sqlx::Row::get::<String, _>(r, "nombre"),
                "precio_estandar_confeccion": sqlx::Row::get::<Decimal, _>(r, "precio_estandar_confeccion").to_string(),
            })
        })
        .collect();

    let talleres_corte: Vec<serde_json::Value> = talleres_corte_rows
        .iter()
        .map(|r| {
            serde_json::json!({
                "pk": sqlx::Row::get::<i64, _>(r, "id"),
                "nombre": sqlx::Row::get::<String, _>(r, "nombre"),
                "precio_estandar_corte": sqlx::Row::get::<Decimal, _>(r, "precio_estandar_corte").to_string(),
            })
        })
        .collect();

    let vinculos_externos: Vec<serde_json::Value> = vinc_rows
        .iter()
        .map(|r| {
            let source: String = sqlx::Row::get(r, "source");
            let ext_id: String = sqlx::Row::get(r, "external_id");
            let admin_url = if source == "woocommerce" {
                Some(format!("https://koux.com.ar/wp-admin/post.php?post={ext_id}&action=edit"))
            } else {
                None
            };
            serde_json::json!({
                "pk": sqlx::Row::get::<i64, _>(r, "id"),
                "source": source,
                "get_source_display": if source == "woocommerce" { "WooCommerce" } else { "Mercado Libre" },
                "external_id": ext_id,
                "ml_last_status": sqlx::Row::get::<String, _>(r, "ml_last_status"),
                "created_at": sqlx::Row::get::<Option<String>, _>(r, "created_at").unwrap_or_default(),
                "admin_url": admin_url,
            })
        })
        .collect();

    let ml_claims: Vec<serde_json::Value> = claims_rows
        .iter()
        .map(|r| {
            let st_val: String = sqlx::Row::get(r, "status");
            let st_disp = match st_val.as_str() {
                "open" => "Abierto",
                "under_review" => "En revisión",
                "resolved" => "Resuelto",
                "closed" => "Cerrado",
                _ => &st_val,
            };
            serde_json::json!({
                "ml_claim_id": sqlx::Row::get::<String, _>(r, "ml_claim_id"),
                "claim_type": sqlx::Row::get::<String, _>(r, "claim_type"),
                "status": st_val,
                "status_display": st_disp,
            })
        })
        .collect();

    let cliente_uruguay_pk: Option<i64> = clientes_mayoristas
        .iter()
        .find(|c| {
            c.get("nombre")
                .and_then(|v| v.as_str())
                .is_some_and(|n| n.to_lowercase().contains("uruguay"))
        })
        .and_then(|c| c.get("pk").and_then(|v| v.as_i64()));

    let transiciones_posibles = transiciones_envio_for(&estado_envio, requiere_envio);
    let canal_modo = canal_modo_cliente_str(&canal_nombre);

    let tmpl = st
        .tpl
        .get_template("ventas/detalle_pedido.html")
        .map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            pedido => pedido_json,
            detalles => detalles,
            items_activos => detalles,
            items_cambiados => items_cambiados,
            imagenes => imagenes,
            pagos_pedido => pagos_pedido,
            metodos_pago => metodos_pago,
            metodos_pago_json => serde_json::to_string(&metodos_pago).unwrap_or_else(|_| "[]".to_string()),
            canales => canales,
            clientes_mayoristas => clientes_mayoristas,
            clientes_contacto_json => serde_json::Value::Object(clientes_contacto).to_string(),
            movimientos => movimientos,
            movimientos_con_seguimiento => movimientos_con_seguimiento,
            transiciones_posibles => transiciones_posibles,
            unidades_disponibles_cambio => Vec::<serde_json::Value>::new(),
            comprobante_fiscal => comprobante_fiscal,
            todos_modelos_json => serde_json::to_string(&todos_modelos).unwrap_or_else(|_| "[]".to_string()),
            modelos_con_stock_json => serde_json::to_string(&modelos_con_stock_vals).unwrap_or_else(|_| "[]".to_string()),
            pedido_historial_diff => pedido_historial_vals,
            pedido_canal_modo_cliente => canal_modo,
            cliente_uruguay_pk => cliente_uruguay_pk.map(|v| v.to_string()).unwrap_or_default(),
            talleres_confeccion => talleres_confeccion,
            talleres_corte => talleres_corte,
            ml_claims => ml_claims,
            tipo_cambio => tipo_cambio.to_string().parse::<f64>().unwrap_or(1000.0),
            vinculos_externos => vinculos_externos,
            unlinked_woo_orders => unlinked_woo_orders,
            unlinked_ml_orders => unlinked_ml_orders,
            user_permisos => vec!["ventas.editar", "ventas.eliminar", "ventas.ver", "fiscal.emitir"],
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

async fn ui_pedidos_detalle_post(
    State(st): State<AppState>,
    axum::extract::Path(id): axum::extract::Path<i64>,
    axum::Form(pairs): axum::Form<Vec<(String, String)>>,
) -> Result<Response, ApiError> {
    let mut fields: std::collections::HashMap<String, String> = std::collections::HashMap::new();
    for (k, v) in pairs {
        fields.insert(k, v);
    }
    let get_f = |k: &str| fields.get(k).map(|s| s.trim()).unwrap_or("");
    let parse_money = |s: &str| -> Decimal {
        koux_core::parse_ars_decimal(s).unwrap_or(Decimal::ZERO)
    };

    let mut tx = st.pool.begin().await?;
    if let Ok(canal_id) = get_f("canal").parse::<i64>() {
        let cliente_id: Option<i64> = get_f("cliente").parse::<i64>().ok();
        let requiere_envio = fields.contains_key("requiere_envio");
        sqlx::query(
            "UPDATE ventas_pedido SET canal_id = ?, cliente_id = ?, nombre_comprador = ?, \
             telefono_envio = ?, email_envio = ?, localidad_envio = ?, direccion_envio = ?, \
             requiere_envio = ?, notas = ? WHERE id = ?",
        )
        .bind(canal_id)
        .bind(cliente_id)
        .bind(get_f("nombre_comprador"))
        .bind(get_f("telefono_envio"))
        .bind(get_f("email_envio"))
        .bind(get_f("localidad_envio"))
        .bind(get_f("direccion_envio"))
        .bind(requiere_envio)
        .bind(get_f("notas"))
        .bind(id)
        .execute(&mut *tx)
        .await?;
    }

    // Actualizar detalles existentes (precio_<pk>, metodo_<pk>, moneda_<pk>, costo_*_<pk>)
    for (k, v) in &fields {
        if let Some(dpk_s) = k.strip_prefix("precio_") {
            if let Ok(dpk) = dpk_s.parse::<i64>() {
                let precio = parse_money(v);
                let mp_id: Option<i64> = get_f(&format!("metodo_{dpk}")).parse().ok();
                let mon = match get_f(&format!("moneda_{dpk}")).to_uppercase().as_str() {
                    "USD" => "USD",
                    _ => "ARS",
                };
                let c_ins = parse_money(get_f(&format!("costo_insumos_{dpk}")));
                let c_cor = parse_money(get_f(&format!("costo_corte_{dpk}")));
                let c_con = parse_money(get_f(&format!("costo_confeccion_{dpk}")));
                sqlx::query(
                    "UPDATE ventas_detallepedido SET precio_final_cobrado = ?, metodo_pago_id = ?, \
                     moneda_pago = ?, costo_insumos_manual = ?, costo_corte_manual = ?, costo_confeccion_manual = ? \
                     WHERE id = ? AND pedido_id = ?",
                )
                .bind(precio)
                .bind(mp_id)
                .bind(mon)
                .bind(c_ins)
                .bind(c_cor)
                .bind(c_con)
                .bind(dpk)
                .bind(id)
                .execute(&mut *tx)
                .await?;
            }
        }
    }

    // Agregar nuevos ítems inline si vinieron en el POST (items[i], custom[j], producir[k], arreglo[a])
    let collect_indices = |prefix: &str, suffix: &str| -> Vec<usize> {
        let mut set = std::collections::BTreeSet::new();
        for k in fields.keys() {
            if let Some(rest) = k.strip_prefix(prefix) {
                if let Some(idx_s) = rest.strip_suffix(suffix) {
                    if let Ok(idx) = idx_s.parse::<usize>() {
                        set.insert(idx);
                    }
                }
            }
        }
        set.into_iter().collect()
    };

    for i in collect_indices("items[", "][modelo_pk]") {
        let Ok(m_pk) = get_f(&format!("items[{i}][modelo_pk]")).parse::<i64>() else { continue };
        let precio = parse_money(get_f(&format!("items[{i}][precio]")));
        let qty: usize = get_f(&format!("items[{i}][cantidad]")).parse().unwrap_or(1).max(1);
        let mp_id: Option<i64> = get_f(&format!("items[{i}][metodo_pago]")).parse().ok();
        let mon = match get_f(&format!("items[{i}][moneda]")).to_uppercase().as_str() {
            "USD" => "USD",
            _ => "ARS",
        };
        for _ in 0..qty {
            if let Some(u_id) = sqlx::query_scalar::<_, i64>(
                "SELECT uf.id FROM produccion_unidadfisica uf \
                 WHERE uf.modelo_id = ? AND uf.estado_produccion = 'STOCK' AND uf.is_deleted = 0 \
                   AND uf.deposito_id IS NULL AND uf.pedido_id IS NULL AND uf.es_arreglo = 0 \
                   AND NOT EXISTS (SELECT 1 FROM ventas_detallepedido dp WHERE dp.unidad_fisica_id = uf.id AND dp.is_deleted = 0) \
                 ORDER BY uf.id ASC LIMIT 1",
            )
            .bind(m_pk)
            .fetch_optional(&mut *tx)
            .await?
            {
                let _ = sqlx::query("DELETE FROM ventas_detallepedido WHERE unidad_fisica_id = ?")
                    .bind(u_id)
                    .execute(&mut *tx)
                    .await;
                sqlx::query(
                    "INSERT INTO ventas_detallepedido (pedido_id, unidad_fisica_id, descripcion, precio_final_cobrado, estado_previo, metodo_pago_id, moneda_pago, costo_corte_manual, costo_confeccion_manual, costo_insumos_manual, tipo_item, is_deleted) \
                     VALUES (?, ?, '', ?, 'STOCK', ?, ?, 0, 0, 0, 'PRENDA', 0)",
                )
                .bind(id)
                .bind(u_id)
                .bind(precio)
                .bind(mp_id)
                .bind(mon)
                .execute(&mut *tx)
                .await?;
                sqlx::query("UPDATE produccion_unidadfisica SET estado_produccion = 'VENDIDO', pedido_id = ?, fecha_vendido = NOW(6), deposito_id = NULL, fecha_actualizacion = NOW(6) WHERE id = ?")
                    .bind(id)
                    .bind(u_id)
                    .execute(&mut *tx)
                    .await?;
            }
        }
    }

    for j in collect_indices("custom[", "][descripcion]") {
        let desc = get_f(&format!("custom[{j}][descripcion]")).to_string();
        if desc.is_empty() { continue; }
        let precio = parse_money(get_f(&format!("custom[{j}][precio]")));
        let qty: usize = get_f(&format!("custom[{j}][cantidad]")).parse().unwrap_or(1).max(1);
        let mp_id: Option<i64> = get_f(&format!("custom[{j}][metodo_pago]")).parse().ok();
        let mon = match get_f(&format!("custom[{j}][moneda]")).to_uppercase().as_str() {
            "USD" => "USD",
            _ => "ARS",
        };
        for _ in 0..qty {
            let u_res = sqlx::query(
                "INSERT INTO produccion_unidadfisica (modelo_id, pedido_id, estado_produccion, es_personalizada, es_arreglo, notas_medidas, notas_produccion, costo_corte_real, costo_confeccion_real, pagado_corte, pagado_confeccion, fecha_creacion, fecha_actualizacion, is_deleted) \
                 VALUES (NULL, ?, 'PENDIENTE', 1, 0, ?, '', 0, 0, 0, 0, NOW(6), NOW(6), 0)",
            )
            .bind(id)
            .bind(&desc)
            .execute(&mut *tx)
            .await?;
            let u_id = u_res.last_insert_id() as i64;
            sqlx::query(
                "INSERT INTO ventas_detallepedido (pedido_id, unidad_fisica_id, descripcion, precio_final_cobrado, estado_previo, metodo_pago_id, moneda_pago, costo_corte_manual, costo_confeccion_manual, costo_insumos_manual, tipo_item, is_deleted) \
                 VALUES (?, ?, ?, ?, 'PENDIENTE', ?, ?, 0, 0, 0, 'LIBRE', 0)",
            )
            .bind(id)
            .bind(u_id)
            .bind(&desc)
            .bind(precio)
            .bind(mp_id)
            .bind(mon)
            .execute(&mut *tx)
            .await?;
        }
    }

    tx.commit().await?;
    let _ = recalcular_total_pedido(&st.pool, id).await?;
    st.cache.invalidate(&[cache::CacheTag::Ventas, cache::CacheTag::Pedidos, cache::CacheTag::Stock, cache::CacheTag::Modelos, cache::CacheTag::Depositos]);
    Ok(axum::response::Redirect::to(&format!("/pedidos/{id}")).into_response())
}

async fn ui_pedidos_entregar_post(
    State(st): State<AppState>,
    axum::extract::Path(id): axum::extract::Path<i64>,
) -> Result<Response, ApiError> {
    let mut tx = st.pool.begin().await?;
    if let Some(est_id) = sqlx::query_scalar::<_, i64>(
        "SELECT id FROM ventas_estadopedido WHERE LOWER(nombre) = 'finalizado' AND is_deleted = 0 LIMIT 1",
    )
    .fetch_optional(&mut *tx)
    .await?
    {
        sqlx::query("UPDATE ventas_pedido SET estado_logistico_id = ?, estado_envio = IF(requiere_envio = 1, 'ENTREGADO', estado_envio) WHERE id = ?")
            .bind(est_id)
            .bind(id)
            .execute(&mut *tx)
            .await?;
        sqlx::query(
            "UPDATE produccion_unidadfisica \
             SET estado_produccion = 'VENDIDO', \
                 fecha_vendido = COALESCE(fecha_vendido, NOW(6)), \
                 deposito_id = NULL, \
                 fecha_actualizacion = NOW(6) \
             WHERE is_deleted = 0 AND (pedido_id = ? OR id IN (SELECT unidad_fisica_id FROM ventas_detallepedido WHERE pedido_id = ? AND is_deleted = 0 AND unidad_fisica_id IS NOT NULL))",
        )
        .bind(id)
        .bind(id)
        .execute(&mut *tx)
        .await?;
    }
    tx.commit().await?;
    st.cache.invalidate(&[cache::CacheTag::Ventas, cache::CacheTag::Pedidos, cache::CacheTag::Stock, cache::CacheTag::Modelos, cache::CacheTag::Depositos]);
    Ok(axum::response::Redirect::to(&format!("/pedidos/{id}")).into_response())
}

fn safe_next_url(raw: Option<&str>, fallback: &str) -> String {
    match raw.map(str::trim) {
        Some(s) if s.starts_with('/') && !s.starts_with("//") => s.to_string(),
        _ => fallback.to_string(),
    }
}

async fn ui_pedidos_pago_add_post(
    State(st): State<AppState>,
    axum::Extension(sess): axum::Extension<AuthSession>,
    axum::extract::Path(id): axum::extract::Path<i64>,
    req: Request,
) -> Result<Response, ApiError> {
    let is_ajax = req
        .headers()
        .get("x-requested-with")
        .and_then(|v| v.to_str().ok())
        .map(|s| s.eq_ignore_ascii_case("XMLHttpRequest"))
        .unwrap_or(false);
    let fields = parity_routes::extract_fields_any(req).await;
    let monto_s = fields.get("monto").map(|s| s.trim()).unwrap_or("0");
    let monto: Decimal = koux_core::parse_ars_decimal(monto_s).unwrap_or(Decimal::ZERO);
    let mp_id: Option<i64> = fields.get("metodo_pago").and_then(|s| s.trim().parse().ok());
    let moneda = match fields.get("moneda").map(|s| s.trim().to_uppercase()).as_deref() {
        Some("USD") => "USD",
        _ => "ARS",
    };
    let notas = fields.get("notas").map(|s| s.trim()).unwrap_or("");
    if monto > Decimal::ZERO {
        sqlx::query(
            "INSERT INTO ventas_pagopedido (pedido_id, monto, metodo_pago_id, moneda, notas, fecha, registrado_por_id) \
             VALUES (?, ?, ?, ?, ?, NOW(), ?)",
        )
        .bind(id)
        .bind(monto)
        .bind(mp_id)
        .bind(moneda)
        .bind(notas)
        .bind(sess.user_id)
        .execute(&st.pool)
        .await?;
    }
    if is_ajax {
        return Ok(Json(serde_json::json!({ "ok": true, "msg": "Pago registrado" })).into_response());
    }
    let fallback = format!("/pedidos/{id}");
    let next = safe_next_url(fields.get("next").map(String::as_str), &fallback);
    Ok(axum::response::Redirect::to(&next).into_response())
}

async fn ui_pago_eliminar_by_id_post(
    State(st): State<AppState>,
    axum::extract::Path(pago_id): axum::extract::Path<i64>,
    req: Request,
) -> Result<Response, ApiError> {
    let fields = parity_routes::extract_fields_any(req).await;
    sqlx::query("DELETE FROM ventas_pagopedido WHERE id = ?")
        .bind(pago_id)
        .execute(&st.pool)
        .await?;
    let next = safe_next_url(fields.get("next").map(String::as_str), "/clientes");
    Ok(axum::response::Redirect::to(&next).into_response())
}

async fn ui_pedidos_pago_del_post(
    State(st): State<AppState>,
    axum::extract::Path((id, pago_id)): axum::extract::Path<(i64, i64)>,
) -> Result<Response, ApiError> {
    sqlx::query("DELETE FROM ventas_pagopedido WHERE id = ? AND pedido_id = ?")
        .bind(pago_id)
        .bind(id)
        .execute(&st.pool)
        .await?;
    Ok(axum::response::Redirect::to(&format!("/pedidos/{id}")).into_response())
}

async fn ui_pedidos_img_del_post(
    State(st): State<AppState>,
    axum::extract::Path((id, img_id)): axum::extract::Path<(i64, i64)>,
) -> Result<Response, ApiError> {
    sqlx::query("DELETE FROM ventas_imagenpedido WHERE id = ? AND pedido_id = ?")
        .bind(img_id)
        .bind(id)
        .execute(&st.pool)
        .await?;
    Ok(axum::response::Redirect::to(&format!("/pedidos/{id}")).into_response())
}

async fn ui_pedidos_envio_avanzar_post(
    State(st): State<AppState>,
    axum::Extension(sess): axum::Extension<AuthSession>,
    axum::extract::Path(id): axum::extract::Path<i64>,
    req: Request,
) -> Result<Response, ApiError> {
    let is_ajax = req
        .headers()
        .get("x-requested-with")
        .and_then(|v| v.to_str().ok())
        .map(|s| s.eq_ignore_ascii_case("XMLHttpRequest"))
        .unwrap_or(false);
    let fields = parity_routes::extract_fields_any(req).await;
    let nuevo_estado = fields
        .get("estado")
        .or_else(|| fields.get("nuevo_estado"))
        .map(|s| s.trim())
        .unwrap_or("");
    let costo: Decimal = fields
        .get("costo")
        .and_then(|s| koux_core::parse_ars_decimal(s))
        .unwrap_or(Decimal::ZERO);
    let tracking = fields.get("numero_seguimiento").map(|s| s.trim()).unwrap_or("");
    let notas = fields.get("notas").map(|s| s.trim()).unwrap_or("");
    if !nuevo_estado.is_empty() {
        sqlx::query("UPDATE ventas_pedido SET estado_envio = ?, requiere_envio = 1 WHERE id = ?")
            .bind(nuevo_estado)
            .bind(id)
            .execute(&st.pool)
            .await?;
        sqlx::query(
            "INSERT INTO ventas_movimientoenvio (pedido_id, estado, tramo, costo, numero_seguimiento, notas, fecha, registrado_por_id, correo_error, correo_estado) \
             VALUES (?, ?, '', ?, ?, ?, NOW(6), ?, '', '')",
        )
        .bind(id)
        .bind(nuevo_estado)
        .bind(costo)
        .bind(tracking)
        .bind(notas)
        .bind(sess.user_id)
        .execute(&st.pool)
        .await?;
    }
    if is_ajax {
        return Ok(Json(serde_json::json!({
            "ok": true,
            "msg": format!("Envío actualizado a {nuevo_estado}"),
            "pedido_pk": 0,
        }))
        .into_response());
    }
    let fallback = format!("/pedidos/{id}");
    let next = safe_next_url(fields.get("next").map(String::as_str), &fallback);
    Ok(axum::response::Redirect::to(&next).into_response())
}

async fn ui_detalle_eliminar_json_post(
    State(st): State<AppState>,
    axum::Extension(sess): axum::Extension<AuthSession>,
    axum::extract::Path(detalle_id): axum::extract::Path<i64>,
) -> Result<Json<serde_json::Value>, ApiError> {
    let mut tx = st.pool.begin().await?;
    let drow = sqlx::query(
        "SELECT pedido_id, unidad_fisica_id FROM ventas_detallepedido WHERE id = ? AND is_deleted = 0 LIMIT 1",
    )
    .bind(detalle_id)
    .fetch_optional(&mut *tx)
    .await?;
    let (pedido_id, uid) = if let Some(r) = drow {
        (
            Some(sqlx::Row::get::<i64, _>(&r, "pedido_id")),
            sqlx::Row::get::<Option<i64>, _>(&r, "unidad_fisica_id"),
        )
    } else {
        (None, None)
    };
    sqlx::query(
        "UPDATE ventas_detallepedido SET is_deleted = 1, deleted_at = NOW(6), deleted_by_id = ?, unidad_fisica_id = NULL WHERE id = ?",
    )
    .bind(sess.user_id)
    .bind(detalle_id)
    .execute(&mut *tx)
    .await?;
    if let Some(u) = uid {
        if let Some(urow) = sqlx::query(
            "SELECT modelo_id, COALESCE(es_arreglo, 0) AS es_arr, COALESCE(es_personalizada, 0) AS es_pers \
             FROM produccion_unidadfisica WHERE id = ? AND is_deleted = 0 LIMIT 1",
        )
        .bind(u)
        .fetch_optional(&mut *tx)
        .await?
        {
            let mid: Option<i64> = sqlx::Row::get(&urow, "modelo_id");
            let es_arr: bool = sqlx::Row::get::<i8, _>(&urow, "es_arr") != 0;
            let es_pers: bool = sqlx::Row::get::<i8, _>(&urow, "es_pers") != 0;
            if mid.is_some() && !es_arr && !es_pers {
                sqlx::query(
                    "UPDATE produccion_unidadfisica SET estado_produccion = 'STOCK', pedido_id = NULL, fecha_vendido = NULL, fecha_actualizacion = NOW(6) WHERE id = ?",
                )
                .bind(u)
                .execute(&mut *tx)
                .await?;
            } else {
                sqlx::query(
                    "UPDATE produccion_unidadfisica SET is_deleted = 1, deleted_at = NOW(6), deleted_by_id = ?, pedido_id = NULL, deposito_id = NULL, fecha_actualizacion = NOW(6) WHERE id = ?",
                )
                .bind(sess.user_id)
                .bind(u)
                .execute(&mut *tx)
                .await?;
            }
        }
    }
    tx.commit().await?;
    if let Some(pid) = pedido_id {
        let _ = recalcular_total_pedido(&st.pool, pid).await?;
    }
    st.cache.invalidate(&[cache::CacheTag::Ventas, cache::CacheTag::Pedidos, cache::CacheTag::Stock, cache::CacheTag::Modelos, cache::CacheTag::Depositos]);
    Ok(Json(serde_json::json!({ "ok": true })))
}

async fn ui_detalle_accion_redirect_post(
    State(st): State<AppState>,
    axum::extract::Path(detalle_id): axum::extract::Path<i64>,
) -> Result<Response, ApiError> {
    let pedido_id: i64 = sqlx::query_scalar("SELECT pedido_id FROM ventas_detallepedido WHERE id = ?")
        .bind(detalle_id)
        .fetch_optional(&st.pool)
        .await?
        .unwrap_or(0);
    if pedido_id > 0 {
        Ok(axum::response::Redirect::to(&format!("/pedidos/{pedido_id}")).into_response())
    } else {
        Ok(axum::response::Redirect::to("/pedidos").into_response())
    }
}

async fn ui_pedido_redirect_self_post(
    axum::extract::Path(id): axum::extract::Path<i64>,
) -> Response {
    axum::response::Redirect::to(&format!("/pedidos/{id}")).into_response()
}

async fn ui_pedido_desvincular_ext_post(
    State(st): State<AppState>,
    axum::extract::Path((id, vid)): axum::extract::Path<(i64, i64)>,
) -> Result<Response, ApiError> {
    sqlx::query("DELETE FROM ventas_pedidoexternovinculo WHERE id = ? AND pedido_id = ?")
        .bind(vid)
        .bind(id)
        .execute(&st.pool)
        .await?;
    Ok(axum::response::Redirect::to(&format!("/pedidos/{id}")).into_response())
}

#[derive(Deserialize)]
struct ItemArregloForm {
    detalle_id: i64,
    pedido_id: i64,
}

async fn ui_pedidos_item_arreglo_post(
    State(st): State<AppState>,
    axum::Form(f): axum::Form<ItemArregloForm>,
) -> Result<axum::response::Response, ApiError> {
    let mut tx = st.pool.begin().await?;
    let uid: Option<i64> = sqlx::query_scalar(
        "SELECT unidad_fisica_id FROM ventas_detallepedido WHERE id = ? AND pedido_id = ? LIMIT 1",
    )
    .bind(f.detalle_id)
    .bind(f.pedido_id)
    .fetch_optional(&mut *tx)
    .await?
    .flatten();
    sqlx::query("UPDATE ventas_detallepedido SET tipo_item = 'ARREGLO' WHERE id = ? AND pedido_id = ?")
        .bind(f.detalle_id)
        .bind(f.pedido_id)
        .execute(&mut *tx)
        .await?;
    if let Some(u) = uid {
        sqlx::query(
            "UPDATE produccion_unidadfisica SET es_arreglo = 1, es_personalizada = 0, fecha_actualizacion = NOW(6) WHERE id = ? AND is_deleted = 0",
        )
        .bind(u)
        .execute(&mut *tx)
        .await?;
    }
    tx.commit().await?;
    st.cache.invalidate(&[cache::CacheTag::Ventas, cache::CacheTag::Pedidos, cache::CacheTag::Stock, cache::CacheTag::Modelos]);
    Ok((
        [(axum::http::header::HeaderName::from_static("hx-refresh"), "true")],
        Html("<span class=\"text-amber-600 font-semibold\">Ítem marcado como Arreglo.</span>".to_string()),
    ).into_response())
}

async fn ui_pedidos_imagenes_post(
    State(st): State<AppState>,
    axum::extract::Path(id): axum::extract::Path<i64>,
    mut multipart: axum::extract::Multipart,
) -> Result<axum::response::Response, ApiError> {
    let media_dir = resolve_media_root();
    let mut imagen_rel = String::new();
    let mut descripcion = String::new();
    while let Some(field) = multipart.next_field().await.map_err(anyhow::Error::from)? {
        let name = field.name().unwrap_or("").to_string();
        if name == "descripcion" {
            descripcion = field.text().await.map_err(anyhow::Error::from)?;
        } else if name == "imagen" {
            let fname = field.file_name().unwrap_or("pedido.jpg").to_string();
            let bytes = field.bytes().await.map_err(anyhow::Error::from)?.to_vec();
            if !bytes.is_empty() {
                let (rel, _, _) = save_uploaded_file_webp(&media_dir, "pedidos", &fname, bytes).await?;
                imagen_rel = rel;
            }
        }
    }
    if imagen_rel.is_empty() {
        return Ok(Html("<span class=\"text-rose-600\">Seleccioná una imagen.</span>".to_string()).into_response());
    }
    sqlx::query("INSERT INTO ventas_imagenpedido (pedido_id, imagen, descripcion, fecha_subida) VALUES (?, ?, ?, NOW(6))")
        .bind(id)
        .bind(&imagen_rel)
        .bind(descripcion.trim())
        .execute(&st.pool)
        .await?;
    Ok((
        [(axum::http::header::HeaderName::from_static("hx-refresh"), "true")],
        Html("<span class=\"text-emerald-600 font-semibold\">Foto subida correctamente.</span>".to_string()),
    ).into_response())
}


fn unidad_medida_label(u: &str) -> &'static str {
    match u {
        "MT" | "METRO" | "METROS" => "Metro",
        "KG" | "KILO" | "KILOS" => "Kg",
        "UN" | "UNIDAD" | "UNIDADES" => "Unidad",
        "PAR" => "Par",
        "DOC" => "Docena",
        "ROLLO" => "Rollo",
        _ => "Unidad",
    }
}

fn moneda_sym(m: &str) -> &'static str {
    if m == "USD" { "US$" } else { "$" }
}

async fn ui_proveedores(
    State(st): State<AppState>,
    axum::Extension(sess): axum::Extension<AuthSession>,
    Query(params): Query<std::collections::HashMap<String, String>>,
) -> Result<Html<String>, ApiError> {
    use sqlx::Row;
    let q = params.get("q").map(|s| s.trim()).unwrap_or("").to_string();
    let like = format!("%{q}%");
    let dolar: Decimal = sqlx::query_scalar(
        "SELECT dolar_oficial FROM produccion_tipocambio ORDER BY fecha DESC, id DESC LIMIT 1",
    )
    .fetch_optional(&st.pool)
    .await?
    .unwrap_or(Decimal::from(1000));

    let rep = koux_db::prod_proveedores_cuenta_corriente(&st.pool, None).await?;
    let (prov_extra_rows, ins_rows, cf_rows) = tokio::try_join!(
        sqlx::query(
            "SELECT p.id, COALESCE(p.telefono, '') AS telefono, COALESCE(p.email, '') AS email, \
                    COALESCE(CAST(p.direccion AS CHAR), '') AS direccion, COALESCE(p.moneda_cuenta, 'ARS') AS moneda_cuenta, \
                    (SELECT COUNT(*) FROM produccion_insumo i WHERE i.proveedor_id = p.id AND i.is_deleted = 0) AS num_insumos \
             FROM produccion_proveedor p WHERE p.is_deleted = 0",
        )
        .fetch_all(&st.pool),
        sqlx::query(
            "SELECT i.id, i.nombre, COALESCE(CAST(i.descripcion AS CHAR), '') AS descripcion, \
                    i.unidad_medida, i.costo_unitario, i.moneda, \
                    COALESCE(i.imagen, '') AS imagen, p.nombre AS proveedor_nombre \
             FROM produccion_insumo i \
             LEFT JOIN produccion_proveedor p ON p.id = i.proveedor_id \
             WHERE i.is_deleted = 0 AND (? = '' OR i.nombre LIKE ? OR COALESCE(i.descripcion, '') LIKE ? OR COALESCE(p.nombre, '') LIKE ?) \
             ORDER BY i.nombre ASC LIMIT 100",
        )
        .bind(&q)
        .bind(&like)
        .bind(&like)
        .bind(&like)
        .fetch_all(&st.pool),
        sqlx::query(
            "SELECT id, empresa, servicio, periodicidad, moneda, monto, activo, \
                    DATE_FORMAT(fecha_factura, '%d/%m/%Y') AS fecha_factura, \
                    COALESCE(factura, '') AS factura, COALESCE(ai_procesado, 0) AS ai_procesado \
             FROM produccion_costofijo WHERE is_deleted = 0 ORDER BY empresa ASC, servicio ASC",
        )
        .fetch_all(&st.pool),
    )?;

    let mut extra_map: std::collections::HashMap<i64, (String, String, String, String, i64)> =
        std::collections::HashMap::new();
    for r in &prov_extra_rows {
        extra_map.insert(
            r.get("id"),
            (
                r.get("telefono"),
                r.get("email"),
                r.get("direccion"),
                r.get("moneda_cuenta"),
                r.get("num_insumos"),
            ),
        );
    }

    let mut proveedores: Vec<serde_json::Value> = rep
        .proveedores
        .into_iter()
        .map(|p| {
            let (tel, email, dir, mon, num_ins) = extra_map
                .get(&p.proveedor_id)
                .cloned()
                .unwrap_or_else(|| (String::new(), String::new(), String::new(), p.moneda_cuenta.clone(), 0));
            serde_json::json!({
                "pk": p.proveedor_id,
                "nombre": p.nombre,
                "telefono": tel,
                "email": email,
                "direccion": dir,
                "moneda_cuenta": mon,
                "moneda_simbolo": moneda_sym(&mon),
                "num_insumos": num_ins,
                "saldo_deudor": p.saldo_pendiente.round().to_string().parse::<f64>().unwrap_or(0.0),
            })
        })
        .collect();
    proveedores.sort_by(|a, b| {
        a["nombre"].as_str().unwrap_or("").to_lowercase().cmp(&b["nombre"].as_str().unwrap_or("").to_lowercase())
    });

    let insumos: Vec<serde_json::Value> = ins_rows
        .iter()
        .map(|r| {
            let mon: String = r.get("moneda");
            let cu: Decimal = r.get("costo_unitario");
            let c_ars = if mon == "USD" { cu * dolar } else { cu };
            let um: String = r.get("unidad_medida");
            let img: String = r.get("imagen");
            let p_nom: Option<String> = r.get("proveedor_nombre");
            serde_json::json!({
                "pk": r.get::<i64, _>("id"),
                "nombre": r.get::<String, _>("nombre"),
                "descripcion": r.get::<String, _>("descripcion"),
                "unidad_medida": um,
                "get_unidad_medida_display": unidad_medida_label(&um),
                "costo_unitario": cu.round().to_string(),
                "costo_ars": c_ars.round().to_string(),
                "moneda": mon,
                "imagen": if img.is_empty() { None } else { Some(serde_json::json!({ "url": format!("/media/{}", img.trim_start_matches('/')) })) },
                "proveedor": p_nom.map(|n| serde_json::json!({ "nombre": n })),
            })
        })
        .collect();

    let mut total_mensual_ars = Decimal::ZERO;
    let costos_fijos: Vec<serde_json::Value> = cf_rows
        .iter()
        .map(|r| {
            let mon: String = r.get("moneda");
            let monto: Decimal = r.get("monto");
            let per: String = r.get("periodicidad");
            let activo: bool = r.get::<i8, _>("activo") != 0;
            let base_ars = if mon == "USD" { monto * dolar } else { monto };
            let m_ars = match per.as_str() {
                "BIMESTRAL" => base_ars / Decimal::from(2),
                "TRIMESTRAL" => base_ars / Decimal::from(3),
                "SEMESTRAL" => base_ars / Decimal::from(6),
                "ANUAL" => base_ars / Decimal::from(12),
                _ => base_ars,
            };
            if activo {
                total_mensual_ars += m_ars;
            }
            let per_disp = match per.as_str() {
                "BIMESTRAL" => "Bimestral",
                "TRIMESTRAL" => "Trimestral",
                "SEMESTRAL" => "Semestral",
                "ANUAL" => "Anual",
                _ => "Mensual",
            };
            let fac: String = r.get("factura");
            serde_json::json!({
                "pk": r.get::<i64, _>("id"),
                "empresa": r.get::<String, _>("empresa"),
                "servicio": r.get::<String, _>("servicio"),
                "periodicidad": per,
                "get_periodicidad_display": per_disp,
                "moneda": mon,
                "moneda_simbolo": moneda_sym(&mon),
                "monto": monto.round().to_string(),
                "monto_ars": m_ars.round().to_string(),
                "activo": activo,
                "fecha_factura": r.get::<Option<String>, _>("fecha_factura").unwrap_or_default(),
                "factura": if fac.is_empty() { None } else { Some(serde_json::json!({ "url": format!("/media/{}", fac.trim_start_matches('/')) })) },
                "ai_procesado": r.get::<i8, _>("ai_procesado") != 0,
            })
        })
        .collect();

    let tmpl = st.tpl.get_template("produccion/proveedores.html").map_err(anyhow::Error::from)?;
    let html = tmpl.render(minijinja::context!(
        app_name => "Koux Flexible",
        username => sess.username,
        q => q,
        proveedores => proveedores,
        insumos => insumos,
        costos_fijos => costos_fijos,
        total_mensual_ars => total_mensual_ars.round().to_string(),
        dolar => dolar.to_string(),
    )).map_err(anyhow::Error::from)?;
    Ok(Html(html))
}


async fn ui_ml(State(st): State<AppState>) -> Result<Html<String>, ApiError> {
    let res = koux_db::ml_resumen_operacion(&st.pool).await?;
    let tmpl = st
        .tpl
        .get_template("ventas/ml.html")
        .map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            publicaciones_vinculadas => res.publicaciones_vinculadas,
            preguntas_sin_responder => res.preguntas_sin_responder,
            reclamos_abiertos => res.reclamos_abiertos,
            items_pendientes => res.items_pendientes_vinculo,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}


async fn api_fiscal_sifere_txt(
    State(st): State<AppState>,
    Query(q): Query<PeriodoQuery>,
) -> Result<impl IntoResponse, ApiError> {
    let txt = koux_db::get_sifere_export(&st.pool, &q.periodo).await?;
    Ok((
        [
            (axum::http::header::CONTENT_TYPE, "text/plain; charset=utf-8".to_string()),
            (
                axum::http::header::CONTENT_DISPOSITION,
                format!("attachment; filename=\"sifere_{}.txt\"", q.periodo),
            ),
        ],
        txt,
    ))
}

async fn api_fiscal_libro_iva_zip(
    State(st): State<AppState>,
    Query(q): Query<PeriodoQuery>,
) -> Result<impl IntoResponse, ApiError> {
    let (ventas, compras) = tokio::try_join!(
        koux_db::get_libro_iva_ventas(&st.pool, &q.periodo),
        koux_db::get_libro_iva_compras(&st.pool, &q.periodo),
    )?;
    let mut buf = std::io::Cursor::new(Vec::new());
    {
        use std::io::Write;
        let mut zw = zip::ZipWriter::new(&mut buf);
        let opts = zip::write::SimpleFileOptions::default()
            .compression_method(zip::CompressionMethod::Deflated);
        for (fname, content) in [
            ("LIBRO_IVA_DIGITAL_VENTAS_CBTE.txt", ventas.cbte),
            ("LIBRO_IVA_DIGITAL_VENTAS_ALICUOTAS.txt", ventas.alic),
            ("LIBRO_IVA_DIGITAL_COMPRAS_CBTE.txt", compras.cbte),
            ("LIBRO_IVA_DIGITAL_COMPRAS_ALICUOTAS.txt", compras.alic),
        ] {
            zw.start_file(fname, opts).map_err(anyhow::Error::from)?;
            zw.write_all(content.as_bytes()).map_err(anyhow::Error::from)?;
        }
        zw.finish().map_err(anyhow::Error::from)?;
    }
    let bytes = buf.into_inner();
    Ok((
        [
            (axum::http::header::CONTENT_TYPE, "application/zip".to_string()),
            (
                axum::http::header::CONTENT_DISPOSITION,
                format!("attachment; filename=\"libro_iva_{}.zip\"", q.periodo),
            ),
        ],
        bytes,
    ))
}

async fn ui_fiscal(
    State(st): State<AppState>,
    axum::Extension(sess): axum::Extension<AuthSession>,
) -> Result<Html<String>, ApiError> {
    use sqlx::Row;
    let now = chrono::Local::now().date_naive();
    let periodo_actual = now.format("%Y-%m").to_string();
    let prev_date = if now.month() == 1 {
        chrono::NaiveDate::from_ymd_opt(now.year() - 1, 12, 1).unwrap_or(now)
    } else {
        chrono::NaiveDate::from_ymd_opt(now.year(), now.month() - 1, 1).unwrap_or(now)
    };
    let periodo_anterior = prev_date.format("%Y-%m").to_string();

    let (iva, mono, conc, arca_cfg, topes, vencs, sifere) = tokio::try_join!(
        koux_db::get_posicion_iva(&st.pool, &periodo_anterior),
        koux_db::fiscal_estado_monotributo(&st.pool),
        koux_db::fiscal_estado_conciliacion_retenciones(&st.pool),
        koux_db::fiscal_get_arca_config(&st.pool),
        koux_db::fiscal_listar_topes_monotributo(&st.pool),
        koux_db::get_vencimientos(&st.pool, &periodo_actual),
        koux_db::get_prorrateo_iibb(&st.pool, &periodo_anterior),
    )?;
    let (fact_row, ret_pend_row, ret_iva_tot) = tokio::try_join!(
        sqlx::query(
            "SELECT COUNT(*) AS cnt, COALESCE(SUM(total), 0) AS tot \
             FROM fiscal_comprobanteventa \
             WHERE YEAR(fecha_emision) = ? AND MONTH(fecha_emision) = ? AND resultado = 'A' AND anulado = 0",
        )
        .bind(now.year())
        .bind(now.month())
        .fetch_one(&st.pool),
        sqlx::query(
            "SELECT COUNT(*) AS cnt, COALESCE(SUM(monto), 0) AS tot \
             FROM fiscal_retencionsufrida WHERE aplicada_ddjj = 0",
        )
        .fetch_one(&st.pool),
        sqlx::query_scalar::<_, Decimal>(
            "SELECT COALESCE(SUM(monto), 0) FROM fiscal_retencionsufrida \
             WHERE tipo_impuesto = 'IVA' AND YEAR(fecha) = ? AND MONTH(fecha) = ?",
        )
        .bind(prev_date.year())
        .bind(prev_date.month())
        .fetch_one(&st.pool),
    )?;

    let cfg_extra = sqlx::query(
        "SELECT COALESCE(razon_social, '') AS razon_social, COALESCE(categoria_monotributo, '') AS categoria_monotributo \
         FROM fiscal_configuracionfiscal LIMIT 1",
    )
    .fetch_optional(&st.pool)
    .await?;
    let razon_social: String = cfg_extra.as_ref().map(|r| r.get("razon_social")).unwrap_or_default();
    let cat_actual: String = cfg_extra.as_ref().map(|r| r.get("categoria_monotributo")).unwrap_or_default();

    let mut cat_proy = String::from("-");
    let mut tope_actual = Decimal::ZERO;
    for t in &topes {
        if t.categoria == cat_actual {
            tope_actual = t.tope_anual_bienes;
        }
        if cat_proy == "-" && t.tope_anual_bienes >= mono.ventas_facturadas_12m_ars {
            cat_proy = t.categoria.clone();
        }
    }
    if tope_actual == Decimal::ZERO {
        if let Some(last) = topes.last() {
            tope_actual = last.tope_anual_bienes;
        }
    }
    if cat_proy == "-" {
        if let Some(last) = topes.last() {
            cat_proy = last.categoria.clone();
        }
    }
    let pct_tope_f: f64 = if tope_actual > Decimal::ZERO {
        ((mono.ventas_facturadas_12m_ars / tope_actual) * Decimal::from(100))
            .min(Decimal::from(100))
            .round_dp(1)
            .to_string()
            .parse()
            .unwrap_or(0.0)
    } else {
        0.0
    };

    let compras_12m: Decimal = sqlx::query_scalar(
        "SELECT COALESCE(SUM(total), 0) FROM fiscal_comprobantecompra \
         WHERE fecha_emision >= DATE_SUB(CURDATE(), INTERVAL 12 MONTH)",
    )
    .fetch_one(&st.pool)
    .await
    .unwrap_or(Decimal::ZERO);

    let ratio_gv = if mono.ventas_facturadas_12m_ars > Decimal::ZERO {
        ((compras_12m / mono.ventas_facturadas_12m_ars) * Decimal::from(100))
            .round_dp(1)
            .to_string()
    } else {
        "0".to_string()
    };

    let juris_vals: Vec<serde_json::Value> = sifere
        .jurisdicciones
        .iter()
        .map(|j| {
            serde_json::json!({
                "jurisdiccion": {
                    "codigo": j.codigo,
                    "nombre": j.nombre,
                },
                "ingresos": j.ingresos.round().to_string(),
                "saldo": j.saldo.round_dp(2).to_string().parse::<f64>().unwrap_or(0.0),
            })
        })
        .collect();

    let mut venc_vals: Vec<serde_json::Value> = Vec::new();
    let mut alertas_list: Vec<serde_json::Value> = Vec::new();
    let sin_juris: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM fiscal_comprobanteventa WHERE anulado = 0 AND jurisdiccion_id IS NULL",
    )
    .fetch_one(&st.pool)
    .await
    .unwrap_or(0);
    if sin_juris > 0 {
        alertas_list.push(serde_json::json!({
            "tipo": "warning",
            "icono": "fas fa-map-marker-alt",
            "mensaje": format!("{sin_juris} comprobante(s) del período sin jurisdicción asignada."),
        }));
    }
    for v in &vencs {
        let days = (v.fecha_vto - now).num_days();
        if days < -1 {
            continue;
        }
        let f_disp = v.fecha_vto.format("%d/%m/%Y").to_string();
        let estado = if days < 0 {
            "vencido"
        } else if days <= 7 {
            "proximo"
        } else {
            "futuro"
        };
        let icono = if v.nombre.to_lowercase().contains("monotributo") {
            "fas fa-receipt"
        } else {
            "fas fa-landmark"
        };
        if days <= 5 {
            alertas_list.push(serde_json::json!({
                "tipo": "warning",
                "icono": icono,
                "mensaje": format!("{} – período {} vence el {} (en {} día(s)).", v.nombre, v.periodo_fiscal, f_disp, days),
            }));
        }
        venc_vals.push(serde_json::json!({
            "nombre": v.nombre,
            "formulario": v.formulario,
            "periodo_fiscal": v.periodo_fiscal,
            "icono": icono,
            "estado": estado,
            "fecha_vto": f_disp,
            "dias_restantes": days,
        }));
    }

    let saldo_iva_neto = (iva.saldo_iva - ret_iva_tot).round_dp(2).to_string();
    let config_json = serde_json::json!({
        "cuit": arca_cfg.cuit,
        "razon_social": razon_social,
        "es_monotributo": mono.es_monotributo,
        "categoria_monotributo": cat_actual,
        "homologacion": arca_cfg.homologacion,
    });

    let tmpl = st
        .tpl
        .get_template("fiscal/panel.html")
        .map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => sess.username,
            periodo_actual => periodo_actual,
            periodo_anterior => periodo_anterior,
            config => config_json,
            iva_preview => serde_json::json!({
                "debito_fiscal": iva.debito_fiscal.round_dp(2).to_string(),
                "credito_fiscal": iva.credito_fiscal.round_dp(2).to_string(),
            }),
            retenciones_iva => ret_iva_tot.round_dp(2).to_string(),
            saldo_iva => saldo_iva_neto,
            iibb_data => serde_json::json!({
                "jurisdicciones": juris_vals,
                "total_saldo": sifere.total_saldo.round_dp(2).to_string(),
            }),
            retenciones_pendientes => serde_json::json!({
                "cantidad": ret_pend_row.get::<i64, _>("cnt"),
                "total": ret_pend_row.get::<Decimal, _>("tot").round_dp(2).to_string(),
            }),
            facturacion_mes => serde_json::json!({
                "cantidad": fact_row.get::<i64, _>("cnt"),
                "total": fact_row.get::<Decimal, _>("tot").round_dp(2).to_string(),
            }),
            vencimientos => venc_vals,
            conciliacion => serde_json::json!({
                "conciliadas": conc.conciliadas,
                "pendientes": conc.pendientes_conciliacion,
            }),
            monotributo => serde_json::json!({
                "categoria_actual": cat_actual,
                "categoria_proyectada": cat_proy,
                "ventas_acumuladas": mono.ventas_facturadas_12m_ars.round_dp(2).to_string(),
                "compras_acumuladas": compras_12m.round_dp(2).to_string(),
                "tope_anual_categoria": tope_actual.round_dp(2).to_string(),
                "porcentaje_limite": pct_tope_f,
                "ratio_gastos_ventas": ratio_gv,
            }),
            alertas => alertas_list,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}


async fn ui_costos(State(st): State<AppState>) -> Result<Html<String>, ApiError> {
    let rep = koux_db::costos_precios_desactualizados(&st.pool, Decimal::from(5), 25).await?;
    let tmpl = st
        .tpl
        .get_template("produccion/costos.html")
        .map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            total_alertas => rep.total_alertas,
            alertas => rep.alertas,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}


async fn ui_admin_modelos(
    State(st): State<AppState>,
    axum::Extension(sess): axum::Extension<AuthSession>,
    Query(params): Query<std::collections::HashMap<String, String>>,
) -> Result<Html<String>, ApiError> {
    use sqlx::Row;
    let q = params.get("q").map(|s| s.trim()).unwrap_or("").to_string();
    let estado_filter = params.get("estado").map(|s| s.trim()).unwrap_or("").to_string();
    let genero_filter = params.get("genero").map(|s| s.trim()).unwrap_or("").to_string();
    let q_low = q.to_lowercase();

    let (rows, ins_rows, pers_agg_row, pers_list_rows, dolar_opt) = tokio::try_join!(
        sqlx::query(
            "SELECT m.id, m.nombre, m.talle, m.color, m.genero, m.precio_lista, \
                    COALESCE(m.imagen, '') AS imagen, m.costo_al_ajustar, \
                    COALESCE(tc.precio_estandar_corte, 0) AS costo_corte_std, \
                    COALESCE(tf.precio_estandar_confeccion, 0) AS costo_conf_std, \
                    CAST(COALESCE(ua.num_unidades, 0) AS SIGNED) AS num_unidades, \
                    CAST(COALESCE(ua.en_stock, 0) AS SIGNED) AS en_stock, \
                    CAST(COALESCE(ua.en_corte, 0) AS SIGNED) AS en_corte, \
                    CAST(COALESCE(ua.en_confeccion, 0) AS SIGNED) AS en_confeccion \
             FROM produccion_modelo m \
             LEFT JOIN produccion_taller tc ON tc.id = m.taller_corte_id \
             LEFT JOIN produccion_taller tf ON tf.id = m.taller_confeccion_id \
             LEFT JOIN ( \
               SELECT u.modelo_id, \
                      COUNT(*) AS num_unidades, \
                      SUM(CASE WHEN u.estado_produccion = 'STOCK' AND u.deposito_id IS NULL AND dp_sold.unidad_fisica_id IS NULL THEN 1 ELSE 0 END) AS en_stock, \
                      SUM(CASE WHEN u.estado_produccion IN ('PENDIENTE','CORTE','CORTE_LISTO') THEN 1 ELSE 0 END) AS en_corte, \
                      SUM(CASE WHEN u.estado_produccion = 'CONFECCION' THEN 1 ELSE 0 END) AS en_confeccion \
               FROM produccion_unidadfisica u \
               LEFT JOIN ( \
                 SELECT DISTINCT unidad_fisica_id FROM ventas_detallepedido WHERE is_deleted = 0 AND unidad_fisica_id IS NOT NULL \
               ) dp_sold ON dp_sold.unidad_fisica_id = u.id \
               WHERE u.is_deleted = 0 AND u.pedido_id IS NULL \
               GROUP BY u.modelo_id \
             ) ua ON ua.modelo_id = m.id \
             WHERE m.is_deleted = 0 \
             ORDER BY m.nombre ASC, m.id ASC",
        )
        .fetch_all(&st.pool),
        sqlx::query(
            "SELECT mi.modelo_id, mi.cantidad, i.costo_unitario, i.moneda \
             FROM produccion_modeloinsumo mi \
             JOIN produccion_insumo i ON i.id = mi.insumo_id",
        )
        .fetch_all(&st.pool),
        sqlx::query(
            "SELECT COUNT(*) AS total, \
                    SUM(CASE WHEN estado_produccion = 'STOCK' THEN 1 ELSE 0 END) AS en_stock, \
                    SUM(CASE WHEN estado_produccion IN ('PENDIENTE','CORTE','CORTE_LISTO') THEN 1 ELSE 0 END) AS en_corte, \
                    SUM(CASE WHEN estado_produccion = 'CONFECCION' THEN 1 ELSE 0 END) AS en_confeccion, \
                    SUM(CASE WHEN estado_produccion = 'PERSONALIZADA' THEN 1 ELSE 0 END) AS en_personalizada, \
                    SUM(CASE WHEN estado_produccion = 'VENDIDO' THEN 1 ELSE 0 END) AS vendidas, \
                    SUM(CASE WHEN pedido_id IS NOT NULL THEN 1 ELSE 0 END) AS con_pedido, \
                    SUM(CASE WHEN deposito_id IS NOT NULL THEN 1 ELSE 0 END) AS en_deposito \
             FROM produccion_unidadfisica \
             WHERE is_deleted = 0 AND es_arreglo = 0 AND estado_produccion != 'VENDIDO' AND (es_personalizada = 1 OR modelo_id IS NULL)",
        )
        .fetch_one(&st.pool),
        sqlx::query(
            "SELECT u.id, u.estado_produccion, u.pedido_id, COALESCE(CAST(u.notas_medidas AS CHAR), '') AS notas_medidas, \
                    m.nombre AS m_nombre, m.talle AS m_talle, m.color AS m_color \
             FROM produccion_unidadfisica u \
             LEFT JOIN produccion_modelo m ON m.id = u.modelo_id \
             WHERE u.is_deleted = 0 AND u.es_arreglo = 0 AND u.estado_produccion != 'VENDIDO' AND (u.es_personalizada = 1 OR u.modelo_id IS NULL) \
             ORDER BY u.id DESC LIMIT 10",
        )
        .fetch_all(&st.pool),
        sqlx::query_scalar::<_, Decimal>(
            "SELECT dolar_oficial FROM produccion_tipocambio ORDER BY fecha DESC, id DESC LIMIT 1",
        )
        .fetch_optional(&st.pool),
    )?;

    let dolar: Decimal = dolar_opt.unwrap_or(Decimal::from(1000));

    let mut insumos_por_modelo: std::collections::HashMap<i64, Decimal> = std::collections::HashMap::new();
    for ir in &ins_rows {
        let mid: i64 = ir.get("modelo_id");
        let cant: Decimal = ir.get("cantidad");
        let cu: Decimal = ir.get("costo_unitario");
        let mon: String = ir.get("moneda");
        let add = if mon == "USD" { cant * cu * dolar } else { cant * cu };
        *insumos_por_modelo.entry(mid).or_insert(Decimal::ZERO) += add;
    }

    let mut badge_total_stock: i64 = 0;
    let mut badge_total_corte: i64 = 0;
    let mut badge_total_confeccion: i64 = 0;
    let mut badge_total_masculino: i64 = 0;
    let mut badge_total_femenino: i64 = 0;
    let mut badge_total_singenero: i64 = 0;
    let mut badge_total_accesorios: i64 = 0;

    struct ModelRow {
        pk: i64,
        nombre: String,
        talle: String,
        color: String,
        genero: String,
        precio_lista: Decimal,
        imagen: String,
        costo_al_ajustar: Option<Decimal>,
        costo_talleres: Decimal,
        num_unidades: i64,
        en_stock: i64,
        en_corte: i64,
        en_confeccion: i64,
    }

    let mut matched: Vec<ModelRow> = Vec::new();
    for r in &rows {
        let nombre: String = r.get("nombre");
        let talle: String = r.get("talle");
        let color: String = r.get("color");
        if !q_low.is_empty()
            && !nombre.to_lowercase().contains(&q_low)
            && !color.to_lowercase().contains(&q_low)
            && !talle.to_lowercase().contains(&q_low)
        {
            continue;
        }
        let genero: String = r.get("genero");
        let en_stock: i64 = r.get("en_stock");
        let en_corte: i64 = r.get("en_corte");
        let en_confeccion: i64 = r.get("en_confeccion");
        badge_total_stock += en_stock;
        badge_total_corte += en_corte;
        badge_total_confeccion += en_confeccion;
        let units = en_stock + en_corte + en_confeccion;
        match genero.as_str() {
            "M" => badge_total_masculino += units,
            "F" => badge_total_femenino += units,
            "U" => badge_total_singenero += units,
            "A" => badge_total_accesorios += units,
            _ => {}
        }
        if estado_filter == "stock" && en_stock <= 0 { continue; }
        if estado_filter == "corte" && en_corte <= 0 { continue; }
        if estado_filter == "confeccion" && en_confeccion <= 0 { continue; }
        if matches!(genero_filter.as_str(), "M" | "F" | "U" | "A") && genero != genero_filter {
            continue;
        }
        let cc: Decimal = r.get("costo_corte_std");
        let cf: Decimal = r.get("costo_conf_std");
        matched.push(ModelRow {
            pk: r.get("id"),
            nombre,
            talle,
            color,
            genero,
            precio_lista: r.get("precio_lista"),
            imagen: r.get("imagen"),
            costo_al_ajustar: r.get("costo_al_ajustar"),
            costo_talleres: cc + cf,
            num_unidades: r.get("num_unidades"),
            en_stock,
            en_corte,
            en_confeccion,
        });
    }
    let badge_total_unidades = badge_total_stock + badge_total_corte + badge_total_confeccion;

    let talles_order = ["XXS", "XS", "S", "M", "L", "XL", "XXL", "3XL", "4XL", "5XL"];
    struct GrupoAcc<'a> {
        rep: &'a ModelRow,
        first_pk: i64,
        imagen: String,
        total_unidades: i64,
        total_stock: i64,
        total_corte: i64,
        total_confeccion: i64,
        colores: std::collections::BTreeMap<String, (i64, std::collections::HashMap<String, &'a ModelRow>)>,
    }
    let mut grupos_order: Vec<String> = Vec::new();
    let mut grupos_map: std::collections::HashMap<String, GrupoAcc<'_>> = std::collections::HashMap::new();
    for m in &matched {
        let g = grupos_map.entry(m.nombre.clone()).or_insert_with(|| {
            grupos_order.push(m.nombre.clone());
            GrupoAcc {
                rep: m,
                first_pk: m.pk,
                imagen: m.imagen.clone(),
                total_unidades: 0,
                total_stock: 0,
                total_corte: 0,
                total_confeccion: 0,
                colores: std::collections::BTreeMap::new(),
            }
        });
        g.total_unidades += m.num_unidades;
        g.total_stock += m.en_stock;
        g.total_corte += m.en_corte;
        g.total_confeccion += m.en_confeccion;
        if g.imagen.is_empty() && !m.imagen.is_empty() {
            g.imagen = m.imagen.clone();
        }
        if m.pk < g.first_pk {
            g.first_pk = m.pk;
        }
        let col_entry = g.colores.entry(m.color.clone()).or_insert_with(|| (m.pk, std::collections::HashMap::new()));
        if m.pk < col_entry.0 {
            col_entry.0 = m.pk;
        }
        col_entry.1.insert(m.talle.clone(), m);
    }

    let mut grupos: Vec<serde_json::Value> = Vec::with_capacity(grupos_order.len());
    for gname in grupos_order {
        let Some(g) = grupos_map.remove(&gname) else { continue };
        let rep = g.rep;
        let es_accesorio = rep.genero == "A";
        let gen_disp = match rep.genero.as_str() {
            "M" => "Masculino",
            "F" => "Femenino",
            "U" => "Sin género",
            "A" => "Accesorios",
            _ => &rep.genero,
        };
        let costo_ins = insumos_por_modelo.get(&rep.pk).copied().unwrap_or(Decimal::ZERO);
        let costo_tot = costo_ins + rep.costo_talleres;
        let margen_pesos = rep.precio_lista - costo_tot;
        let margen_pct: f64 = if rep.precio_lista > Decimal::ZERO {
            ((margen_pesos / rep.precio_lista) * Decimal::from(100))
                .round_dp(1)
                .to_string()
                .parse()
                .unwrap_or(0.0)
        } else {
            0.0
        };
        let precio_desact = if costo_tot > Decimal::ZERO {
            match rep.costo_al_ajustar {
                None => true,
                Some(ca) => costo_tot > ca * Decimal::new(105, 2),
            }
        } else {
            false
        };
        let aumento_pct: Option<f64> = rep.costo_al_ajustar.and_then(|ca| {
            if ca > Decimal::ZERO {
                ((costo_tot - ca) / ca * Decimal::from(100))
                    .round_dp(1)
                    .to_string()
                    .parse()
                    .ok()
            } else {
                None
            }
        });
        let mut colores_rows: Vec<serde_json::Value> = Vec::new();
        for (color, (c_first_pk, talles_map)) in g.colores {
            let mut talles_data: Vec<serde_json::Value> = Vec::new();
            let mut c_stock = 0i64;
            if es_accesorio {
                let cell = talles_map.get("UNI");
                let es = cell.map(|x| x.en_stock).unwrap_or(0);
                c_stock += es;
                talles_data.push(serde_json::json!({
                    "talle": "UNI",
                    "talle_label": "Único",
                    "pk": cell.map(|x| x.pk),
                    "num_unidades": cell.map(|x| x.num_unidades).unwrap_or(0),
                    "en_stock": es,
                    "en_corte": cell.map(|x| x.en_corte).unwrap_or(0),
                    "en_confeccion": cell.map(|x| x.en_confeccion).unwrap_or(0),
                    "existe": cell.is_some(),
                }));
            } else {
                for t in talles_order {
                    let cell = talles_map.get(t);
                    let es = cell.map(|x| x.en_stock).unwrap_or(0);
                    c_stock += es;
                    talles_data.push(serde_json::json!({
                        "talle": t,
                        "talle_label": t,
                        "pk": cell.map(|x| x.pk),
                        "num_unidades": cell.map(|x| x.num_unidades).unwrap_or(0),
                        "en_stock": es,
                        "en_corte": cell.map(|x| x.en_corte).unwrap_or(0),
                        "en_confeccion": cell.map(|x| x.en_confeccion).unwrap_or(0),
                        "existe": cell.is_some(),
                    }));
                }
            }
            colores_rows.push(serde_json::json!({
                "color": color,
                "first_pk": c_first_pk,
                "talles_data": talles_data,
                "total_stock": c_stock,
            }));
        }
        let img_json = if g.imagen.is_empty() {
            None
        } else {
            Some(serde_json::json!({ "url": format!("/media/{}", g.imagen.trim_start_matches('/')) }))
        };
        grupos.push(serde_json::json!({
            "nombre": rep.nombre,
            "genero": gen_disp,
            "genero_code": rep.genero,
            "precio_lista": rep.precio_lista.round().to_string(),
            "imagen": img_json,
            "first_pk": g.first_pk,
            "costo_insumos": costo_ins.round().to_string(),
            "costo_talleres": rep.costo_talleres.round().to_string(),
            "costo_total": costo_tot.round().to_string(),
            "margen_pesos": margen_pesos.round().to_string(),
            "margen_pct": margen_pct,
            "precio_desactualizado": precio_desact,
            "aumento_costo_pct": aumento_pct,
            "total_unidades": g.total_unidades,
            "total_stock": g.total_stock,
            "total_corte": g.total_corte,
            "total_confeccion": g.total_confeccion,
            "es_accesorio": es_accesorio,
            "colores_count": colores_rows.len(),
            "colores_rows": colores_rows,
        }));
    }

    let total_p: i64 = pers_agg_row.get("total");
    let personalizadas = serde_json::json!({
        "total": total_p,
        "en_stock": pers_agg_row.try_get::<Option<i64>, _>("en_stock").ok().flatten().unwrap_or(0),
        "en_corte": pers_agg_row.try_get::<Option<i64>, _>("en_corte").ok().flatten().unwrap_or(0),
        "en_confeccion": pers_agg_row.try_get::<Option<i64>, _>("en_confeccion").ok().flatten().unwrap_or(0),
        "en_personalizada": pers_agg_row.try_get::<Option<i64>, _>("en_personalizada").ok().flatten().unwrap_or(0),
        "vendidas": pers_agg_row.try_get::<Option<i64>, _>("vendidas").ok().flatten().unwrap_or(0),
        "con_pedido": pers_agg_row.try_get::<Option<i64>, _>("con_pedido").ok().flatten().unwrap_or(0),
        "en_deposito": pers_agg_row.try_get::<Option<i64>, _>("en_deposito").ok().flatten().unwrap_or(0),
    });
    let personalizadas_items: Vec<serde_json::Value> = pers_list_rows
        .iter()
        .map(|r| {
            let m_nom: Option<String> = r.get("m_nombre");
            let mut label = if let Some(mn) = m_nom {
                format!(
                    "{} {} {}",
                    mn,
                    r.get::<Option<String>, _>("m_talle").unwrap_or_default(),
                    r.get::<Option<String>, _>("m_color").unwrap_or_default()
                )
                .trim()
                .to_string()
            } else {
                let nm: String = r.get("notas_medidas");
                if nm.trim().is_empty() { "Sin modelo".to_string() } else { nm.trim().to_string() }
            };
            if label.chars().count() > 52 {
                label = format!("{}…", label.chars().take(49).collect::<String>());
            }
            let est_raw: String = r.get("estado_produccion");
            let est = match est_raw.as_str() {
                "PENDIENTE" => "Pendiente de Inicio",
                "CORTE" => "En Taller de Corte",
                "CORTE_LISTO" => "Corte Listo en Stock",
                "CONFECCION" => "En Confección",
                "STOCK" => "En Stock Local",
                "VENDIDO" => "Vendido",
                "PERSONALIZADA" => "Personalizada/Pendiente",
                _ => &est_raw,
            };
            serde_json::json!({
                "pk": r.get::<i64, _>("id"),
                "estado": est,
                "label": label,
                "pedido_id": r.get::<Option<i64>, _>("pedido_id"),
            })
        })
        .collect();
    let personalizadas_list_more = (total_p - personalizadas_items.len() as i64).max(0);

    let tmpl = st.tpl.get_template("produccion/admin_modelos.html").map_err(anyhow::Error::from)?;
    let html = tmpl.render(minijinja::context!(
        app_name => "Koux Flexible",
        username => sess.username,
        grupos => grupos,
        personalizadas => personalizadas,
        personalizadas_items => personalizadas_items,
        personalizadas_list_more => personalizadas_list_more,
        talles => talles_order,
        q => q,
        estado_filter => estado_filter,
        genero_filter => genero_filter,
        total_stock => badge_total_stock,
        total_corte => badge_total_corte,
        total_confeccion => badge_total_confeccion,
        total_unidades => badge_total_unidades,
        total_masculino => badge_total_masculino,
        total_femenino => badge_total_femenino,
        total_singenero => badge_total_singenero,
        total_accesorios => badge_total_accesorios,
    )).map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

async fn ui_admin_modelo_quick_add_post(
    State(st): State<AppState>,
    axum::extract::Path(id): axum::extract::Path<i64>,
    axum::Form(pairs): axum::Form<Vec<(String, String)>>,
) -> Result<Json<serde_json::Value>, ApiError> {
    let cantidad: usize = pairs
        .iter()
        .find(|(k, _)| k == "cantidad")
        .and_then(|(_, v)| v.trim().parse().ok())
        .unwrap_or(1)
        .clamp(1, 50);
    for _ in 0..cantidad {
        sqlx::query(
            "INSERT INTO produccion_unidadfisica (modelo_id, estado_produccion, es_personalizada, es_arreglo, notas_medidas, notas_produccion, costo_corte_real, costo_confeccion_real, pagado_corte, pagado_confeccion, fecha_creacion, fecha_actualizacion, is_deleted) \
             VALUES (?, 'PENDIENTE', 0, 0, '', '', 0, 0, 0, 0, NOW(6), NOW(6), 0)",
        )
        .bind(id)
        .execute(&st.pool)
        .await?;
    }
    Ok(Json(serde_json::json!({ "ok": true, "created": cantidad })))
}


async fn ui_admin_configuracion_fiscal(State(st): State<AppState>) -> Result<Html<String>, ApiError> {
    use sqlx::Row;
    let row = sqlx::query(
        "SELECT id, COALESCE(cuit, '') AS cuit, COALESCE(razon_social, '') AS razon_social, \
         COALESCE(domicilio_fiscal, '') AS domicilio_fiscal, inicio_actividades, \
         COALESCE(condicion_iva, 'MONO') AS condicion_iva, \
         CAST(COALESCE(punto_venta_default, 1) AS SIGNED) AS punto_venta_default, \
         COALESCE(nro_inscripcion_cm, '') AS nro_inscripcion_cm, \
         CAST(COALESCE(coeficiente_unificado, 1) AS CHAR) AS coeficiente_unificado, \
         homologacion, COALESCE(cert_pem, '') AS cert_pem, COALESCE(key_pem, '') AS key_pem, \
         es_monotributo, COALESCE(categoria_monotributo, '') AS categoria_monotributo \
         FROM fiscal_configuracionfiscal LIMIT 1",
    )
    .fetch_optional(&st.pool)
    .await?;

    let (config, arca_status) = if let Some(r) = row {
        let cuit: String = r.try_get("cuit").unwrap_or_default();
        let cert: String = r.try_get("cert_pem").unwrap_or_default();
        let key: String = r.try_get("key_pem").unwrap_or_default();
        let homologacion: bool = r.try_get::<i8, _>("homologacion").unwrap_or(1) != 0;
        let wsaa_exp: Option<chrono::NaiveDateTime> = sqlx::query_scalar::<_, Option<chrono::NaiveDateTime>>(
            "SELECT expira FROM fiscal_tokenwsaa ORDER BY id DESC LIMIT 1",
        )
        .fetch_optional(&st.pool)
        .await
        .ok()
        .flatten()
        .flatten();
        let now = chrono::Utc::now().naive_utc();
        let token_vigente = wsaa_exp.map(|e| e > now).unwrap_or(false);
        let init_act: Option<chrono::NaiveDate> = r.try_get("inicio_actividades").ok().flatten();

        let cfg = serde_json::json!({
            "cuit": cuit,
            "razon_social": r.try_get::<String, _>("razon_social").unwrap_or_default(),
            "domicilio_fiscal": r.try_get::<String, _>("domicilio_fiscal").unwrap_or_default(),
            "inicio_actividades": init_act.map(|d| d.format("%Y-%m-%d").to_string()).unwrap_or_default(),
            "condicion_iva": r.try_get::<String, _>("condicion_iva").unwrap_or_else(|_| "MONO".into()),
            "punto_venta_default": r.try_get::<i64, _>("punto_venta_default").unwrap_or(1),
            "nro_inscripcion_cm": r.try_get::<String, _>("nro_inscripcion_cm").unwrap_or_default(),
            "coeficiente_unificado": r.try_get::<String, _>("coeficiente_unificado").unwrap_or_else(|_| "1.000000".into()),
            "homologacion": homologacion,
            "cert_pem": !cert.trim().is_empty(),
            "key_pem": !key.trim().is_empty(),
            "es_monotributo": r.try_get::<i8, _>("es_monotributo").unwrap_or(1) != 0,
            "categoria_monotributo": r.try_get::<String, _>("categoria_monotributo").unwrap_or_default(),
        });
        let status = serde_json::json!({
            "modo": if homologacion { "HOMOLOGACIÓN" } else { "PRODUCCIÓN" },
            "tiene_cuit": !cuit.trim().is_empty(),
            "tiene_cert": !cert.trim().is_empty(),
            "tiene_key": !key.trim().is_empty(),
            "token_vigente": token_vigente,
            "token_expira": wsaa_exp.is_some(),
        });
        (cfg, status)
    } else {
        (
            serde_json::json!({
                "cuit": "", "razon_social": "", "domicilio_fiscal": "", "inicio_actividades": "",
                "condicion_iva": "MONO", "punto_venta_default": 1, "nro_inscripcion_cm": "",
                "coeficiente_unificado": "1.000000", "homologacion": true,
                "cert_pem": false, "key_pem": false, "es_monotributo": true, "categoria_monotributo": "",
            }),
            serde_json::json!({
                "modo": "HOMOLOGACIÓN", "tiene_cuit": false, "tiene_cert": false,
                "tiene_key": false, "token_vigente": false, "token_expira": false,
            }),
        )
    };

    let tmpl = st
        .tpl
        .get_template("fiscal/admin_configuracion.html")
        .map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            config => config,
            arca_status => arca_status,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

async fn ui_admin_configuracion_fiscal_post(
    State(st): State<AppState>,
    axum::Form(form): axum::Form<std::collections::HashMap<String, String>>,
) -> Result<axum::response::Redirect, ApiError> {
    let cuit = form.get("cuit").map(|s| s.trim()).unwrap_or("");
    let razon = form.get("razon_social").map(|s| s.trim()).unwrap_or("");
    let dom = form.get("domicilio_fiscal").map(|s| s.trim()).unwrap_or("");
    let init_act = form.get("inicio_actividades").map(|s| s.trim()).filter(|s| !s.is_empty());
    let cond = form.get("condicion_iva").map(|s| s.trim()).unwrap_or("MONO");
    let pv: i64 = form.get("punto_venta_default").and_then(|s| s.trim().parse().ok()).unwrap_or(1);
    let cm = form.get("nro_inscripcion_cm").map(|s| s.trim()).unwrap_or("");
    let coef = parse_dec_opt_nullable(form.get("coeficiente_unificado").map(|s| s.as_str())).unwrap_or(Decimal::ONE);
    let homol: i8 = if form.contains_key("homologacion") { 1 } else { 0 };
    let mono: i8 = if form.contains_key("es_monotributo") { 1 } else { 0 };
    let cat = form.get("categoria_monotributo").map(|s| s.trim()).unwrap_or("");

    sqlx::query(
        "UPDATE fiscal_configuracionfiscal SET \
         cuit = ?, razon_social = ?, domicilio_fiscal = ?, inicio_actividades = ?, \
         condicion_iva = ?, punto_venta_default = ?, nro_inscripcion_cm = ?, \
         coeficiente_unificado = ?, homologacion = ?, es_monotributo = ?, categoria_monotributo = ?",
    )
    .bind(cuit)
    .bind(razon)
    .bind(dom)
    .bind(init_act)
    .bind(cond)
    .bind(pv)
    .bind(cm)
    .bind(coef)
    .bind(homol)
    .bind(mono)
    .bind(cat)
    .execute(&st.pool)
    .await?;

    if let Some(cert) = form.get("cert_pem").map(|s| s.trim()).filter(|s| !s.is_empty()) {
        sqlx::query("UPDATE fiscal_configuracionfiscal SET cert_pem = ?")
            .bind(cert)
            .execute(&st.pool)
            .await?;
    }
    if let Some(key) = form.get("key_pem").map(|s| s.trim()).filter(|s| !s.is_empty()) {
        sqlx::query("UPDATE fiscal_configuracionfiscal SET key_pem = ?")
            .bind(key)
            .execute(&st.pool)
            .await?;
    }

    Ok(axum::response::Redirect::to("/admin/configuracion-fiscal"))
}


async fn ui_admin_talleres(State(st): State<AppState>) -> Result<Html<String>, ApiError> {
    let rep = koux_db::prod_estado_talleres(&st.pool).await?;
    let talleres: Vec<serde_json::Value> = rep
        .talleres
        .iter()
        .map(|t| {
            serde_json::json!({
                "taller": t.taller,
                "tipo": t.tipo,
                "en_curso": t.prendas_en_corte + t.prendas_en_confeccion,
                "deuda_total_ars": t.deuda_total_ars.to_string(),
            })
        })
        .collect();
    let tmpl = st
        .tpl
        .get_template("produccion/admin_talleres.html")
        .map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            talleres => talleres,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}


#[derive(Deserialize)]
struct NuevoPedidoForm {
    canal_id: i64,
    estado_logistico_id: i64,
    nombre_comprador: String,
    monto_total: Option<String>,
    notas: Option<String>,
    items_json: Option<String>,
    dni_cuit_cuil: Option<String>,
    telefono_envio: Option<String>,
    email_envio: Option<String>,
    direccion_envio: Option<String>,
    localidad_envio: Option<String>,
    metodo_pago_id: Option<String>,
    monto_sena: Option<String>,
    requiere_envio: Option<String>,
}

fn canal_modo_cliente_str(nombre: &str) -> &'static str {
    let n = nombre.to_lowercase();
    if n.contains("uruguay") {
        "uruguay"
    } else if n.contains("mayorista") {
        "mayorista"
    } else {
        "otro"
    }
}

fn talle_sort_key(talle: &str) -> usize {
    const TALLES: &[&str] = &[
        "XXS", "XS", "S", "M", "L", "XL", "XXL", "XXXL", "2XL", "3XL", "4XL", "5XL",
        "34", "35", "36", "37", "38", "39", "40", "41", "42", "43", "44", "45", "46", "48", "50",
        "UNI", "ÚNICO",
    ];
    TALLES.iter().position(|t| *t == talle).unwrap_or(999)
}

async fn ui_ventas_nuevo_pedido_get(State(st): State<AppState>) -> Result<Html<String>, ApiError> {
    let (
        canales_rows,
        mp_rows,
        stock_rows,
        esquemas_rows,
        modelos_rows,
        clientes_rows,
        talleres_rows,
    ) = tokio::try_join!(
        sqlx::query(
            "SELECT c.id, c.nombre, COALESCE(NULLIF(c.color, ''), '#6366f1') AS color, \
             c.metodo_pago_default_id \
             FROM ventas_canalventa c WHERE c.is_deleted = 0 ORDER BY c.nombre ASC"
        )
        .fetch_all(&st.pool),
        sqlx::query("SELECT id, nombre FROM ventas_metodopago WHERE activo = 1 ORDER BY nombre ASC")
            .fetch_all(&st.pool),
        sqlx::query(
            "SELECT m.id AS modelo_id, m.nombre, m.genero, m.talle, m.color, m.precio_lista, \
             COUNT(uf.id) AS stock_disponible \
             FROM produccion_unidadfisica uf \
             JOIN produccion_modelo m ON m.id = uf.modelo_id \
             WHERE uf.estado_produccion = 'STOCK' AND uf.is_deleted = 0 \
               AND uf.deposito_id IS NULL AND uf.pedido_id IS NULL AND uf.es_arreglo = 0 \
               AND NOT EXISTS (SELECT 1 FROM ventas_detallepedido dp WHERE dp.unidad_fisica_id = uf.id AND dp.is_deleted = 0) \
             GROUP BY m.id, m.nombre, m.genero, m.talle, m.color, m.precio_lista \
             ORDER BY m.nombre ASC, m.talle ASC, m.color ASC"
        )
        .fetch_all(&st.pool),
        sqlx::query(
            "SELECT canal_id, metodo_pago_id, porcentaje FROM ventas_esquemapreciocanal WHERE is_deleted = 0"
        )
        .fetch_all(&st.pool),
        sqlx::query(
            "SELECT id, nombre, talle, color, genero, precio_lista \
             FROM produccion_modelo WHERE is_deleted = 0 ORDER BY nombre ASC, talle ASC, color ASC"
        )
        .fetch_all(&st.pool),
        sqlx::query(
            "SELECT id, nombre, COALESCE(telefono, '') AS telefono, COALESCE(email, '') AS email, \
             COALESCE(CAST(direccion AS CHAR), '') AS direccion \
             FROM ventas_cliente WHERE es_mayorista = 1 AND is_deleted = 0 ORDER BY nombre ASC"
        )
        .fetch_all(&st.pool),
        sqlx::query(
            "SELECT id, nombre FROM produccion_taller \
             WHERE is_deleted = 0 AND tipo IN ('CONFECCION', 'AMBOS') ORDER BY nombre ASC"
        )
        .fetch_all(&st.pool),
    )?;

    let mut esquemas_map: std::collections::HashMap<String, std::collections::HashMap<String, f64>> =
        std::collections::HashMap::new();
    for r in &esquemas_rows {
        let cid: i64 = sqlx::Row::get(r, "canal_id");
        let mid: i64 = sqlx::Row::get(r, "metodo_pago_id");
        let pct: Decimal = sqlx::Row::get(r, "porcentaje");
        let pct_f64 = pct.to_string().parse::<f64>().unwrap_or(0.0);
        esquemas_map
            .entry(cid.to_string())
            .or_default()
            .insert(mid.to_string(), pct_f64);
    }

    let mut defaults_map = serde_json::Map::new();
    let mut canales_pills: Vec<serde_json::Value> = Vec::new();
    let mut canal_local_pk: Option<i64> = None;
    for r in &canales_rows {
        let id: i64 = sqlx::Row::get(r, "id");
        let nombre: String = sqlx::Row::get(r, "nombre");
        let color: String = sqlx::Row::get(r, "color");
        let mp_def: Option<i64> = sqlx::Row::get(r, "metodo_pago_default_id");
        if canal_local_pk.is_none() && nombre.to_lowercase().contains("local") {
            canal_local_pk = Some(id);
        }
        if let Some(mp_id) = mp_def {
            defaults_map.insert(id.to_string(), serde_json::json!(mp_id));
        }
        let canal_esqs = esquemas_map.get(&id.to_string());
        let pct_default: i64 = if let Some(mp_id) = mp_def {
            canal_esqs
                .and_then(|m| m.get(&mp_id.to_string()))
                .copied()
                .unwrap_or(0.0) as i64
        } else {
            canal_esqs
                .and_then(|m| m.values().next().copied())
                .unwrap_or(0.0) as i64
        };
        canales_pills.push(serde_json::json!({
            "pk": id,
            "nombre": nombre,
            "color": color,
            "modo": canal_modo_cliente_str(&nombre),
            "porcentaje_default": pct_default,
        }));
    }

    let canal_seleccionado_pk: i64 = canal_local_pk
        .or_else(|| canales_pills.first().and_then(|c| c.get("pk")?.as_i64()))
        .unwrap_or(0);
    let canal_modo_inicial: String = canales_pills
        .iter()
        .find(|c| c.get("pk").and_then(|v| v.as_i64()) == Some(canal_seleccionado_pk))
        .and_then(|c| c.get("modo").and_then(|v| v.as_str()))
        .unwrap_or("otro")
        .to_string();

    let mut modelos_con_stock: Vec<(String, usize, String, serde_json::Value)> = stock_rows
        .iter()
        .map(|r| {
            let pk: i64 = sqlx::Row::get(r, "modelo_id");
            let nombre: String = sqlx::Row::get(r, "nombre");
            let genero: String = sqlx::Row::get(r, "genero");
            let talle: String = sqlx::Row::get(r, "talle");
            let color: String = sqlx::Row::get(r, "color");
            let precio_lista: Decimal = sqlx::Row::get(r, "precio_lista");
            let stock_disp: i64 = sqlx::Row::get(r, "stock_disponible");
            let val = serde_json::json!({
                "pk": pk,
                "nombre": nombre,
                "genero": genero,
                "talle": talle,
                "color": color,
                "precio_lista": precio_lista.to_string(),
                "stock_disponible": stock_disp,
            });
            (nombre.clone(), talle_sort_key(&talle), color.clone(), val)
        })
        .collect();
    modelos_con_stock.sort_by(|a, b| a.0.cmp(&b.0).then(a.1.cmp(&b.1)).then(a.2.cmp(&b.2)));
    let modelos_con_stock_vals: Vec<serde_json::Value> =
        modelos_con_stock.into_iter().map(|x| x.3).collect();

    let todos_modelos: Vec<serde_json::Value> = modelos_rows
        .iter()
        .map(|r| {
            serde_json::json!({
                "pk": sqlx::Row::get::<i64, _>(r, "id"),
                "nombre": sqlx::Row::get::<String, _>(r, "nombre"),
                "talle": sqlx::Row::get::<String, _>(r, "talle"),
                "color": sqlx::Row::get::<String, _>(r, "color"),
                "genero": sqlx::Row::get::<String, _>(r, "genero"),
                "precio_lista": sqlx::Row::get::<Decimal, _>(r, "precio_lista").to_string(),
            })
        })
        .collect();

    let metodos_pago: Vec<serde_json::Value> = mp_rows
        .iter()
        .map(|r| {
            serde_json::json!({
                "pk": sqlx::Row::get::<i64, _>(r, "id"),
                "nombre": sqlx::Row::get::<String, _>(r, "nombre"),
            })
        })
        .collect();

    let clientes: Vec<serde_json::Value> = clientes_rows
        .iter()
        .map(|r| {
            serde_json::json!({
                "pk": sqlx::Row::get::<i64, _>(r, "id"),
                "nombre": sqlx::Row::get::<String, _>(r, "nombre"),
                "telefono": sqlx::Row::get::<String, _>(r, "telefono"),
                "email": sqlx::Row::get::<String, _>(r, "email"),
                "direccion": sqlx::Row::get::<String, _>(r, "direccion"),
            })
        })
        .collect();

    let cliente_uruguay_pk: Option<i64> = clientes
        .iter()
        .find(|c| {
            c.get("nombre")
                .and_then(|v| v.as_str())
                .is_some_and(|n| n.eq_ignore_ascii_case("uruguay"))
        })
        .or_else(|| {
            clientes.iter().find(|c| {
                c.get("nombre")
                    .and_then(|v| v.as_str())
                    .is_some_and(|n| n.to_lowercase().contains("uruguay"))
            })
        })
        .and_then(|c| c.get("pk").and_then(|v| v.as_i64()));

    let talleres_confeccion: Vec<serde_json::Value> = talleres_rows
        .iter()
        .map(|r| {
            serde_json::json!({
                "pk": sqlx::Row::get::<i64, _>(r, "id"),
                "nombre": sqlx::Row::get::<String, _>(r, "nombre"),
            })
        })
        .collect();

    let tmpl = st
        .tpl
        .get_template("ventas/nuevo_pedido.html")
        .map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            modelo => Option::<serde_json::Value>::None,
            has_venta_prefill => false,
            prefill_source => "",
            prefill_source_label => "",
            prefill_external_id => "",
            prefill_fields => serde_json::json!({}),
            prefill_reference_items => Vec::<serde_json::Value>::new(),
            prefill_reference_items_json => "[]",
            modelos_con_stock_json => serde_json::to_string(&modelos_con_stock_vals).unwrap_or_else(|_| "[]".to_string()),
            todos_modelos_json => serde_json::to_string(&todos_modelos).unwrap_or_else(|_| "[]".to_string()),
            esquemas_precios_json => serde_json::to_string(&esquemas_map).unwrap_or_else(|_| "{}".to_string()),
            metodos_pago => metodos_pago,
            metodos_pago_json => serde_json::to_string(&metodos_pago).unwrap_or_else(|_| "[]".to_string()),
            defaults_map_json => serde_json::Value::Object(defaults_map).to_string(),
            talleres_confeccion_json => serde_json::to_string(&talleres_confeccion).unwrap_or_else(|_| "[]".to_string()),
            canales_pills_json => serde_json::to_string(&canales_pills).unwrap_or_else(|_| "[]".to_string()),
            canal_seleccionado_pk => canal_seleccionado_pk,
            canal_modo_inicial => canal_modo_inicial,
            cliente_uruguay_pk => cliente_uruguay_pk.map(|id| id.to_string()).unwrap_or_default(),
            clientes => clientes,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

async fn ui_ventas_nuevo_pedido_post(
    State(st): State<AppState>,
    axum::Extension(sess): axum::Extension<AuthSession>,
    req: axum::extract::Request,
) -> Result<Response, ApiError> {
    use axum::extract::FromRequest;
    let ct = req
        .headers()
        .get("content-type")
        .and_then(|v| v.to_str().ok())
        .unwrap_or("")
        .to_string();

    // Compatibilidad con POST x-www-form-urlencoded (tests existentes / HTMX legacy)
    if !ct.starts_with("multipart/form-data") {
        let axum::Form(f) = axum::Form::<NuevoPedidoForm>::from_request(req, &st)
            .await
            .map_err(|e| ApiError(anyhow::anyhow!("Formulario inválido: {e}")))?;
        let mut items: Vec<koux_db::NuevoPedidoItemInput> = f
            .items_json
            .as_deref()
            .map(str::trim)
            .filter(|s| !s.is_empty() && *s != "[]")
            .and_then(|s| serde_json::from_str(s).ok())
            .unwrap_or_default();
        if items.is_empty() {
            let fallback_total = parse_dec_opt(f.monto_total.as_deref());
            items.push(koux_db::NuevoPedidoItemInput {
                descripcion: "Ítem de pedido".to_string(),
                precio_final_cobrado: fallback_total,
                unidad_fisica_id: None,
            });
        }
        let total: Decimal = items.iter().map(|i| i.precio_final_cobrado).sum();
        let input = koux_db::CrearPedidoMultiItemInput {
            nombre_comprador: f.nombre_comprador.clone(),
            dni_cuit_cuil: f.dni_cuit_cuil.unwrap_or_default(),
            telefono_envio: f.telefono_envio.unwrap_or_default(),
            email_envio: f.email_envio.unwrap_or_default(),
            direccion_envio: f.direccion_envio.unwrap_or_default(),
            localidad_envio: f.localidad_envio.unwrap_or_default(),
            requiere_envio: f.requiere_envio.is_some(),
            canal_id: f.canal_id,
            estado_logistico_id: f.estado_logistico_id,
            metodo_pago_id: f
                .metodo_pago_id
                .as_deref()
                .and_then(|s| s.trim().parse::<i64>().ok()),
            monto_sena: parse_dec_opt(f.monto_sena.as_deref()),
            notas: f.notas.unwrap_or_default(),
            items,
        };
        let pid =
            koux_db::ventas_crear_pedido_multi_item(&st.pool, &input, Some(sess.user_id)).await?;
        return Ok(Html(format!(
            "<div class=\"alert alert-success text-xs\"><span>Pedido <strong>#{pid}</strong> creado para {} (${total}) — <a href=\"/pedidos/{pid}\" class=\"underline font-bold\">Ver Ficha</a></span></div>",
            f.nombre_comprador
        ))
        .into_response());
    }

    // Parse multipart/form-data de venta_rapida (1:1 Django)
    let mut mp = axum::extract::Multipart::from_request(req, &st)
        .await
        .map_err(|e| ApiError(anyhow::anyhow!("Multipart inválido: {e}")))?;
    let mut fields: std::collections::HashMap<String, String> = std::collections::HashMap::new();
    let mut uploaded_images: Vec<(String, Vec<u8>)> = Vec::new();
    while let Some(field) = mp
        .next_field()
        .await
        .map_err(|e| ApiError(anyhow::anyhow!("Error leyendo multipart: {e}")))?
    {
        let name = field.name().unwrap_or("").to_string();
        if name == "imagenes" {
            let fname = field.file_name().unwrap_or("foto.jpg").to_string();
            let data = field
                .bytes()
                .await
                .map_err(|e| ApiError(anyhow::anyhow!("Error leyendo imagen: {e}")))?;
            if !data.is_empty() {
                uploaded_images.push((fname, data.to_vec()));
            }
        } else if !name.is_empty() {
            let val = field.text().await.unwrap_or_default();
            fields.insert(name, val);
        }
    }

    let get_f = |k: &str| fields.get(k).map(|s| s.trim()).unwrap_or("");
    let parse_money = |s: &str| -> Decimal {
        koux_core::parse_ars_decimal(s).unwrap_or(Decimal::ZERO)
    };

    let canal_id: i64 = get_f("canal").parse().unwrap_or(1);
    let cliente_id: Option<i64> = get_f("cliente_id").parse::<i64>().ok();
    let nombre_comprador = get_f("nombre_comprador").to_string();
    let dni_cuit_cuil = get_f("dni_cuit_cuil").to_string();
    let telefono = get_f("telefono_cliente").to_string();
    let email_envio = get_f("email_cliente").to_string();
    let localidad = get_f("localidad_cliente").to_string();
    let direccion = get_f("direccion_cliente").to_string();
    let notas = get_f("notas").to_string();
    let requiere_envio = fields.contains_key("requiere_envio");
    let costo_envio = parse_money(get_f("costo_envio"));
    let monto_sena = parse_money(get_f("monto_sena"));
    let moneda_sena = match get_f("moneda_sena").to_uppercase().as_str() {
        "USD" => "USD",
        _ => "ARS",
    };

    // Recolectar índices de items[i], custom[j], producir[k], arreglo[a]
    let collect_indices = |prefix: &str, suffix: &str| -> Vec<usize> {
        let mut set = std::collections::BTreeSet::new();
        for k in fields.keys() {
            if let Some(rest) = k.strip_prefix(prefix) {
                if let Some(idx_s) = rest.strip_suffix(suffix) {
                    if let Ok(idx) = idx_s.parse::<usize>() {
                        set.insert(idx);
                    }
                }
            }
        }
        set.into_iter().collect()
    };

    let stock_idxs = collect_indices("items[", "][modelo_pk]");
    let custom_idxs = collect_indices("custom[", "][descripcion]");
    let mut prod_idxs_set = std::collections::BTreeSet::new();
    for i in collect_indices("producir[", "][modelo_pk]") {
        prod_idxs_set.insert(i);
    }
    for i in collect_indices("producir[", "][ref_modelo_pk]") {
        prod_idxs_set.insert(i);
    }
    let prod_idxs: Vec<usize> = prod_idxs_set.into_iter().collect();
    let arreglo_idxs = collect_indices("arreglo[", "][descripcion]");

    let tiene_produccion = !custom_idxs.is_empty() || !prod_idxs.is_empty() || !arreglo_idxs.is_empty();

    // Estado logístico inicial: En Producción si tiene items a producir/custom/arreglo, o Finalizado / primero
    let estado_id: i64 = if tiene_produccion {
        sqlx::query_scalar::<_, i64>(
            "SELECT id FROM ventas_estadopedido WHERE LOWER(nombre) LIKE '%producci%' AND is_deleted = 0 LIMIT 1",
        )
        .fetch_optional(&st.pool)
        .await?
        .unwrap_or(1)
    } else if !requiere_envio {
        sqlx::query_scalar::<_, i64>(
            "SELECT id FROM ventas_estadopedido WHERE LOWER(nombre) = 'finalizado' AND is_deleted = 0 LIMIT 1",
        )
        .fetch_optional(&st.pool)
        .await?
        .unwrap_or(1)
    } else {
        sqlx::query_scalar::<_, i64>(
            "SELECT id FROM ventas_estadopedido WHERE is_deleted = 0 ORDER BY id ASC LIMIT 1",
        )
        .fetch_optional(&st.pool)
        .await?
        .unwrap_or(1)
    };

    let first_mp_str = stock_idxs
        .first()
        .map(|i| get_f(&format!("items[{i}][metodo_pago]")))
        .or_else(|| custom_idxs.first().map(|i| get_f(&format!("custom[{i}][metodo_pago]"))))
        .or_else(|| prod_idxs.first().map(|i| get_f(&format!("producir[{i}][metodo_pago]"))))
        .or_else(|| arreglo_idxs.first().map(|i| get_f(&format!("arreglo[{i}][metodo_pago]"))))
        .unwrap_or("");
    let first_mp_id: Option<i64> = first_mp_str.parse::<i64>().ok();
    let estado_envio = if requiere_envio && !tiene_produccion {
        "ENVIAR"
    } else {
        ""
    };

    let mut tx = st.pool.begin().await?;
    let res = sqlx::query(
        "INSERT INTO ventas_pedido \
         (canal_id, estado_logistico_id, cliente_id, nombre_comprador, dni_cuit_cuil, \
          metodo_pago_id, moneda_pago, monto_total, monto_sena, moneda_sena, telefono_envio, email_envio, \
          direccion_envio, localidad_envio, notas, requiere_envio, estado_envio, \
          fecha_creacion, is_deleted) \
         VALUES (?, ?, ?, ?, ?, ?, 'ARS', 0, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(6), 0)",
    )
    .bind(canal_id)
    .bind(estado_id)
    .bind(cliente_id)
    .bind(&nombre_comprador)
    .bind(&dni_cuit_cuil)
    .bind(first_mp_id)
    .bind(monto_sena)
    .bind(moneda_sena)
    .bind(&telefono)
    .bind(&email_envio)
    .bind(&direccion)
    .bind(&localidad)
    .bind(&notas)
    .bind(requiere_envio)
    .bind(estado_envio)
    .execute(&mut *tx)
    .await?;
    let pedido_id = res.last_insert_id() as i64;

    if requiere_envio {
        sqlx::query(
            "INSERT INTO ventas_movimientoenvio (pedido_id, estado, tramo, costo, numero_seguimiento, notas, fecha, registrado_por_id, correo_error, correo_estado) \
             VALUES (?, 'ENVIAR', '', ?, '', '', NOW(6), ?, '', '')",
        )
        .bind(pedido_id)
        .bind(costo_envio)
        .bind(sess.user_id)
        .execute(&mut *tx)
        .await?;
    }

    // 1. Items de Stock
    for i in stock_idxs {
        let modelo_pk: i64 = match get_f(&format!("items[{i}][modelo_pk]")).parse() {
            Ok(v) => v,
            Err(_) => continue,
        };
        let precio = parse_money(get_f(&format!("items[{i}][precio]")));
        let qty: usize = get_f(&format!("items[{i}][cantidad]")).parse().unwrap_or(1).max(1);
        let mp_id: Option<i64> = get_f(&format!("items[{i}][metodo_pago]")).parse().ok();
        let mon = match get_f(&format!("items[{i}][moneda]")).to_uppercase().as_str() {
            "USD" => "USD",
            _ => "ARS",
        };
        for _ in 0..qty {
            let uid: Option<i64> = sqlx::query_scalar(
                "SELECT uf.id FROM produccion_unidadfisica uf \
                 WHERE uf.modelo_id = ? AND uf.estado_produccion = 'STOCK' AND uf.is_deleted = 0 \
                   AND uf.deposito_id IS NULL AND uf.pedido_id IS NULL AND uf.es_arreglo = 0 \
                   AND NOT EXISTS (SELECT 1 FROM ventas_detallepedido dp WHERE dp.unidad_fisica_id = uf.id AND dp.is_deleted = 0) \
                 ORDER BY uf.id ASC LIMIT 1",
            )
            .bind(modelo_pk)
            .fetch_optional(&mut *tx)
            .await?;
            if let Some(u_id) = uid {
                let _ = sqlx::query("DELETE FROM ventas_detallepedido WHERE unidad_fisica_id = ?")
                    .bind(u_id)
                    .execute(&mut *tx)
                    .await;
                sqlx::query(
                    "INSERT INTO ventas_detallepedido \
                     (pedido_id, unidad_fisica_id, descripcion, precio_final_cobrado, estado_previo, metodo_pago_id, moneda_pago, costo_corte_manual, costo_confeccion_manual, costo_insumos_manual, tipo_item, is_deleted) \
                     VALUES (?, ?, '', ?, 'STOCK', ?, ?, 0, 0, 0, 'PRENDA', 0)",
                )
                .bind(pedido_id)
                .bind(u_id)
                .bind(precio)
                .bind(mp_id)
                .bind(mon)
                .execute(&mut *tx)
                .await?;
                sqlx::query(
                    "UPDATE produccion_unidadfisica SET estado_produccion = 'VENDIDO', pedido_id = ?, fecha_vendido = NOW(6), deposito_id = NULL, fecha_actualizacion = NOW(6) WHERE id = ?",
                )
                .bind(pedido_id)
                .bind(u_id)
                .execute(&mut *tx)
                .await?;
            }
        }
    }

    // 2. Items Libres (custom)
    for j in custom_idxs {
        let desc = get_f(&format!("custom[{j}][descripcion]")).to_string();
        if desc.is_empty() {
            continue;
        }
        let precio = parse_money(get_f(&format!("custom[{j}][precio]")));
        let qty: usize = get_f(&format!("custom[{j}][cantidad]")).parse().unwrap_or(1).max(1);
        let mp_id: Option<i64> = get_f(&format!("custom[{j}][metodo_pago]")).parse().ok();
        let mon = match get_f(&format!("custom[{j}][moneda]")).to_uppercase().as_str() {
            "USD" => "USD",
            _ => "ARS",
        };
        let c_notas = get_f(&format!("custom[{j}][notas]")).to_string();
        for _ in 0..qty {
            let u_res = sqlx::query(
                "INSERT INTO produccion_unidadfisica \
                 (modelo_id, pedido_id, estado_produccion, es_personalizada, es_arreglo, \
                  notas_medidas, notas_produccion, costo_corte_real, costo_confeccion_real, \
                  pagado_corte, pagado_confeccion, fecha_creacion, fecha_actualizacion, is_deleted) \
                 VALUES (NULL, ?, 'PENDIENTE', 1, 0, ?, ?, 0, 0, 0, 0, NOW(6), NOW(6), 0)",
            )
            .bind(pedido_id)
            .bind(&desc)
            .bind(&c_notas)
            .execute(&mut *tx)
            .await?;
            let u_id = u_res.last_insert_id() as i64;
            sqlx::query(
                "INSERT INTO ventas_detallepedido \
                 (pedido_id, unidad_fisica_id, descripcion, precio_final_cobrado, estado_previo, metodo_pago_id, moneda_pago, costo_corte_manual, costo_confeccion_manual, costo_insumos_manual, tipo_item, is_deleted) \
                 VALUES (?, ?, ?, ?, 'PENDIENTE', ?, ?, 0, 0, 0, 'LIBRE', 0)",
            )
            .bind(pedido_id)
            .bind(u_id)
            .bind(&desc)
            .bind(precio)
            .bind(mp_id)
            .bind(mon)
            .execute(&mut *tx)
            .await?;
        }
    }

    // 3. Items a Producir
    for k in prod_idxs {
        let modelo_pk: Option<i64> = get_f(&format!("producir[{k}][modelo_pk]")).parse().ok();
        let ref_pk: Option<i64> = get_f(&format!("producir[{k}][ref_modelo_pk]")).parse().ok();
        let target_modelo = modelo_pk.or(ref_pk);
        let Some(m_id) = target_modelo else { continue };
        let precio = parse_money(get_f(&format!("producir[{k}][precio]")));
        let qty: usize = get_f(&format!("producir[{k}][cantidad]")).parse().unwrap_or(1).max(1);
        let mp_id: Option<i64> = get_f(&format!("producir[{k}][metodo_pago]")).parse().ok();
        let mon = match get_f(&format!("producir[{k}][moneda]")).to_uppercase().as_str() {
            "USD" => "USD",
            _ => "ARS",
        };
        let p_notas = get_f(&format!("producir[{k}][notas]")).to_string();
        for _ in 0..qty {
            let u_res = sqlx::query(
                "INSERT INTO produccion_unidadfisica \
                 (modelo_id, pedido_id, estado_produccion, es_personalizada, es_arreglo, \
                  notas_medidas, notas_produccion, costo_corte_real, costo_confeccion_real, \
                  pagado_corte, pagado_confeccion, fecha_creacion, fecha_actualizacion, is_deleted) \
                 VALUES (?, ?, 'PENDIENTE', 0, 0, '', ?, 0, 0, 0, 0, NOW(6), NOW(6), 0)",
            )
            .bind(m_id)
            .bind(pedido_id)
            .bind(&p_notas)
            .execute(&mut *tx)
            .await?;
            let u_id = u_res.last_insert_id() as i64;
            sqlx::query(
                "INSERT INTO ventas_detallepedido \
                 (pedido_id, unidad_fisica_id, descripcion, precio_final_cobrado, estado_previo, metodo_pago_id, moneda_pago, costo_corte_manual, costo_confeccion_manual, costo_insumos_manual, tipo_item, is_deleted) \
                 VALUES (?, ?, '', ?, 'PENDIENTE', ?, ?, 0, 0, 0, 'PRENDA', 0)",
            )
            .bind(pedido_id)
            .bind(u_id)
            .bind(precio)
            .bind(mp_id)
            .bind(mon)
            .execute(&mut *tx)
            .await?;
        }
    }

    // 4. Items de Arreglo
    for a in arreglo_idxs {
        let desc = get_f(&format!("arreglo[{a}][descripcion]")).to_string();
        if desc.is_empty() {
            continue;
        }
        let precio = parse_money(get_f(&format!("arreglo[{a}][precio]")));
        let qty: usize = get_f(&format!("arreglo[{a}][cantidad]")).parse().unwrap_or(1).max(1);
        let mp_id: Option<i64> = get_f(&format!("arreglo[{a}][metodo_pago]")).parse().ok();
        let mon = match get_f(&format!("arreglo[{a}][moneda]")).to_uppercase().as_str() {
            "USD" => "USD",
            _ => "ARS",
        };
        let taller_id: Option<i64> = get_f(&format!("arreglo[{a}][taller_confeccion_id]")).parse().ok();
        let a_notas = get_f(&format!("arreglo[{a}][notas]")).to_string();
        for _ in 0..qty {
            let u_res = sqlx::query(
                "INSERT INTO produccion_unidadfisica \
                 (modelo_id, pedido_id, estado_produccion, taller_confeccion_id, es_personalizada, es_arreglo, \
                  notas_medidas, notas_produccion, costo_corte_real, costo_confeccion_real, \
                  pagado_corte, pagado_confeccion, fecha_creacion, fecha_actualizacion, is_deleted) \
                 VALUES (NULL, ?, 'CONFECCION', ?, 0, 1, ?, ?, 0, 0, 0, 0, NOW(6), NOW(6), 0)",
            )
            .bind(pedido_id)
            .bind(taller_id)
            .bind(&desc)
            .bind(&a_notas)
            .execute(&mut *tx)
            .await?;
            let u_id = u_res.last_insert_id() as i64;
            sqlx::query(
                "INSERT INTO ventas_detallepedido \
                 (pedido_id, unidad_fisica_id, descripcion, precio_final_cobrado, estado_previo, metodo_pago_id, moneda_pago, costo_corte_manual, costo_confeccion_manual, costo_insumos_manual, tipo_item, is_deleted) \
                 VALUES (?, ?, ?, ?, 'CONFECCION', ?, ?, 0, 0, 0, 'ARREGLO', 0)",
            )
            .bind(pedido_id)
            .bind(u_id)
            .bind(&desc)
            .bind(precio)
            .bind(mp_id)
            .bind(mon)
            .execute(&mut *tx)
            .await?;
        }
    }

    // 5. Fotos adjuntas
    if !uploaded_images.is_empty() {
        let dir = std::path::Path::new("media/pedidos");
        let _ = tokio::fs::create_dir_all(dir).await;
        for (idx, (fname, bytes)) in uploaded_images.into_iter().enumerate() {
            let ext = std::path::Path::new(&fname)
                .extension()
                .and_then(|e| e.to_str())
                .unwrap_or("jpg");
            let rel = format!(
                "pedidos/ped_{}_{}_{}.{}",
                pedido_id,
                chrono::Utc::now().timestamp(),
                idx,
                ext
            );
            let full = std::path::Path::new("media").join(&rel);
            if tokio::fs::write(&full, &bytes).await.is_ok() {
                let _ = sqlx::query(
                    "INSERT INTO ventas_imagenpedido (pedido_id, imagen, descripcion, fecha_subida) VALUES (?, ?, '', NOW())",
                )
                .bind(pedido_id)
                .bind(&rel)
                .execute(&mut *tx)
                .await;
            }
        }
    }

    tx.commit().await?;
    let _ = recalcular_total_pedido(&st.pool, pedido_id).await?;
    st.cache.invalidate(&[cache::CacheTag::Ventas, cache::CacheTag::Pedidos, cache::CacheTag::Stock, cache::CacheTag::Modelos, cache::CacheTag::Depositos]);
    Ok(axum::response::Redirect::to(&format!("/pedidos/{pedido_id}")).into_response())
}

#[derive(Deserialize)]
struct ActualizarPrecioModeloForm {
    modelo_id: i64,
    precio_lista: Decimal,
}

async fn ui_admin_modelos_precio_get(State(st): State<AppState>) -> Result<Html<String>, ApiError> {
    let tmpl = st
        .tpl
        .get_template("produccion/admin_modelos_precio.html")
        .map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}


async fn ui_admin_modelos_precio_post(
    State(st): State<AppState>,
    axum::Form(f): axum::Form<ActualizarPrecioModeloForm>,
) -> Result<Html<String>, ApiError> {
    sqlx::query("UPDATE produccion_modelo SET precio_lista = ? WHERE id = ? AND is_deleted = 0")
        .bind(f.precio_lista)
        .bind(f.modelo_id)
        .execute(&st.pool)
        .await?;
    Ok(Html(format!(
        "<p>Modelo #{} actualizado a <strong>${}</strong></p>",
        f.modelo_id, f.precio_lista
    )))
}

fn parse_dec_opt_nullable(s: Option<&str>) -> Option<Decimal> {
    s.map(str::trim)
        .filter(|x| !x.is_empty())
        .and_then(|x| x.parse::<Decimal>().ok())
}

async fn ui_admin_modelo_ficha(
    State(st): State<AppState>,
    axum::extract::Path(id): axum::extract::Path<i64>,
) -> Result<Html<String>, ApiError> {
    use sqlx::Row;
    let m_row = sqlx::query(
        "SELECT id, nombre, talle, color, genero, COALESCE(categoria_precio, '') AS categoria_precio, \
         CAST(precio_lista AS DOUBLE) AS precio_lista, \
         COALESCE(woocommerce_sku, '') AS woocommerce_sku, \
         woocommerce_product_id, \
         COALESCE(imagen, '') AS imagen, \
         COALESCE(imagen_produccion, '') AS imagen_produccion, \
         taller_corte_id, taller_confeccion_id, \
         CAST(costo_corte AS CHAR) AS costo_corte, \
         CAST(costo_confeccion AS CHAR) AS costo_confeccion \
         FROM produccion_modelo WHERE id = ? AND is_deleted = 0",
    )
    .bind(id)
    .fetch_optional(&st.pool)
    .await?
    .ok_or_else(|| ApiError(anyhow::anyhow!("Modelo #{} no encontrado", id)))?;

    let nombre: String = m_row.try_get("nombre").unwrap_or_default();
    let color: String = m_row.try_get("color").unwrap_or_default();
    let talle: String = m_row.try_get("talle").unwrap_or_default();
    let genero: String = m_row.try_get("genero").unwrap_or_else(|_| "U".into());
    let precio_lista: f64 = m_row.try_get::<f64, _>("precio_lista").unwrap_or(0.0);
    let taller_corte_id: Option<i64> = m_row.try_get("taller_corte_id").ok().flatten();
    let taller_confeccion_id: Option<i64> = m_row.try_get("taller_confeccion_id").ok().flatten();
    let costo_corte_str: String = m_row.try_get::<Option<String>, _>("costo_corte").ok().flatten().unwrap_or_default();
    let costo_confeccion_str: String = m_row.try_get::<Option<String>, _>("costo_confeccion").ok().flatten().unwrap_or_default();
    let img: String = m_row.try_get("imagen").unwrap_or_default();
    let img_prod: String = m_row.try_get("imagen_produccion").unwrap_or_default();
    let woo_pid: Option<i64> = m_row.try_get("woocommerce_product_id").ok().flatten();
    let woo_sku: String = m_row.try_get("woocommerce_sku").unwrap_or_default();

    let modelo = serde_json::json!({
        "id": id,
        "pk": id,
        "nombre": nombre,
        "talle": talle,
        "color": color,
        "genero": genero,
        "precio_lista": precio_lista,
        "imagen": if img.is_empty() { serde_json::Value::Null } else { serde_json::Value::String(img) },
        "imagen_produccion": if img_prod.is_empty() { serde_json::Value::Null } else { serde_json::Value::String(img_prod) },
        "woocommerce_product_id": woo_pid,
        "woocommerce_sku": woo_sku,
    });

    let talle_rows = sqlx::query_scalar::<_, String>(
        "SELECT talle FROM produccion_modelo WHERE nombre = ? AND color = ? AND is_deleted = 0 ORDER BY id ASC",
    )
    .bind(&nombre)
    .bind(&color)
    .fetch_all(&st.pool)
    .await?;

    let dolar_f: f64 = sqlx::query_scalar::<_, Option<f64>>(
        "SELECT CAST(dolar_oficial AS DOUBLE) FROM produccion_tipocambio ORDER BY fecha DESC, id DESC LIMIT 1",
    )
    .fetch_optional(&st.pool)
    .await?
    .flatten()
    .filter(|&v| v > 0.0)
    .unwrap_or(1500.0);

    let imp_rows = sqlx::query(
        "SELECT MIN(id) AS pk, nombre, color, COALESCE(MAX(imagen), '') AS imagen \
         FROM produccion_modelo WHERE is_deleted = 0 AND NOT (nombre = ? AND color = ?) \
         GROUP BY nombre, color ORDER BY nombre ASC, color ASC",
    )
    .bind(&nombre)
    .bind(&color)
    .fetch_all(&st.pool)
    .await?;
    let modelos_para_importar: Vec<serde_json::Value> = imp_rows
        .into_iter()
        .map(|r| {
            let im = r.try_get::<String, _>("imagen").unwrap_or_default();
            serde_json::json!({
                "pk": r.get::<i64, _>("pk"),
                "nombre": r.try_get::<String, _>("nombre").unwrap_or_default(),
                "color": r.try_get::<String, _>("color").unwrap_or_default(),
                "imagen": if im.is_empty() { serde_json::Value::Null } else { serde_json::Value::String(im) },
            })
        })
        .collect();

    let t_all = sqlx::query(
        "SELECT id, nombre, tipo, CAST(COALESCE(precio_estandar_corte, 0) AS DOUBLE) AS p_corte, \
         CAST(COALESCE(precio_estandar_confeccion, 0) AS DOUBLE) AS p_conf \
         FROM produccion_taller WHERE is_deleted = 0 ORDER BY nombre ASC",
    )
    .fetch_all(&st.pool)
    .await?;
    let mut talleres_corte = Vec::new();
    let mut talleres_confeccion = Vec::new();
    let mut taller_precios_map = serde_json::Map::new();
    let mut std_corte = 0.0_f64;
    let mut std_conf = 0.0_f64;
    for r in t_all {
        let tid: i64 = r.get("id");
        let tnom: String = r.try_get("nombre").unwrap_or_default();
        let tipo: String = r.try_get("tipo").unwrap_or_default();
        let pc: f64 = r.try_get("p_corte").unwrap_or(0.0);
        let pf: f64 = r.try_get("p_conf").unwrap_or(0.0);
        let tipo_lbl = match tipo.as_str() {
            "CORTE" => "Corte",
            "CONFECCION" => "Confección",
            "AMBOS" => "Ambos",
            _ => tipo.as_str(),
        };
        let obj = serde_json::json!({ "id": tid, "nombre": format!("{} ({})", tnom, tipo_lbl) });
        if tipo == "CORTE" || tipo == "AMBOS" {
            talleres_corte.push(obj.clone());
        }
        if tipo == "CONFECCION" || tipo == "AMBOS" {
            talleres_confeccion.push(obj);
        }
        if Some(tid) == taller_corte_id {
            std_corte = pc;
        }
        if Some(tid) == taller_confeccion_id {
            std_conf = pf;
        }
        taller_precios_map.insert(tid.to_string(), serde_json::json!({ "corte": pc, "confeccion": pf }));
    }
    let taller_precios_json = serde_json::to_string(&taller_precios_map).unwrap_or_else(|_| "{}".into());

    let costo_corte_calc: f64 = if taller_corte_id.is_some() {
        costo_corte_str.trim().parse::<f64>().unwrap_or(std_corte)
    } else {
        0.0
    };
    let costo_confeccion_calc: f64 = if taller_confeccion_id.is_some() {
        costo_confeccion_str.trim().parse::<f64>().unwrap_or(std_conf)
    } else {
        0.0
    };
    let costo_talleres = costo_corte_calc + costo_confeccion_calc;

    let ins_all = sqlx::query(
        "SELECT id, nombre, COALESCE(unidad_medida, '') AS unidad_medida, \
         COALESCE(moneda, 'ARS') AS moneda, CAST(COALESCE(costo_unitario, 0) AS DOUBLE) AS costo_unitario \
         FROM produccion_insumo ORDER BY nombre ASC",
    )
    .fetch_all(&st.pool)
    .await?;
    let mut insumos_catalogo = Vec::new();
    let mut insumo_precios_map = serde_json::Map::new();
    let mut ins_meta: std::collections::HashMap<i64, (String, f64, f64)> = std::collections::HashMap::new();
    for r in ins_all {
        let iid: i64 = r.get("id");
        let inom: String = r.try_get("nombre").unwrap_or_default();
        let umed: String = r.try_get("unidad_medida").unwrap_or_default();
        let mon: String = r.try_get("moneda").unwrap_or_else(|_| "ARS".into());
        let cu: f64 = r.try_get("costo_unitario").unwrap_or(0.0);
        let cars = if mon == "USD" { cu * dolar_f } else { cu };
        ins_meta.insert(iid, (mon.clone(), cu, cars));
        insumo_precios_map.insert(iid.to_string(), serde_json::json!({ "moneda": mon, "costo_unitario": cu, "costo_ars": cars }));
        insumos_catalogo.push(serde_json::json!({ "id": iid, "nombre": inom, "unidad_medida": umed }));
    }
    let insumo_precios_json = serde_json::to_string(&insumo_precios_map).unwrap_or_else(|_| "{}".into());

    let mi_rows = sqlx::query(
        "SELECT id, insumo_id, CAST(cantidad AS DOUBLE) AS cant_f, CAST(cantidad AS CHAR) AS cant_s \
         FROM produccion_modeloinsumo WHERE modelo_id = ? ORDER BY id ASC",
    )
    .bind(id)
    .fetch_all(&st.pool)
    .await?;
    let mut insumo_rows = Vec::new();
    let mut costo_insumos = 0.0_f64;
    for r in mi_rows {
        let mi_id: i64 = r.get("id");
        let iid: i64 = r.get("insumo_id");
        let cant_f: f64 = r.try_get("cant_f").unwrap_or(1.0);
        let cant_s: String = r.try_get("cant_s").unwrap_or_else(|_| "1".into());
        let (mon, cu, cars) = ins_meta.get(&iid).cloned().unwrap_or(("ARS".into(), 0.0, 0.0));
        let sub_ars = cant_f * cars;
        let sub_usd = cant_f * cu;
        costo_insumos += sub_ars;
        insumo_rows.push(serde_json::json!({
            "id": mi_id,
            "insumo_id": iid,
            "cantidad": cant_s,
            "moneda": mon,
            "subtotal_ars": format!("{:.2}", sub_ars).replace('.', ","),
            "subtotal_usd": format!("{:.2}", sub_usd).replace('.', ","),
        }));
    }
    let insumo_initial_count = insumo_rows.len();
    // Always include one extra empty row like Django formset extra=1
    insumo_rows.push(serde_json::json!({
        "id": serde_json::Value::Null,
        "insumo_id": 0,
        "cantidad": "",
        "moneda": "ARS",
        "subtotal_ars": "—",
        "subtotal_usd": "",
    }));
    let costo_total = costo_insumos + costo_talleres;

    let canales_rows = sqlx::query(
        "SELECT id, nombre, COALESCE(color, '#6366f1') AS color FROM ventas_canalventa WHERE is_deleted = 0 ORDER BY nombre ASC",
    )
    .fetch_all(&st.pool)
    .await?;
    let esq_rows = sqlx::query(
        "SELECT e.canal_id, mp.nombre AS metodo_nombre, CAST(e.porcentaje AS DOUBLE) AS pct \
         FROM ventas_esquemapreciocanal e \
         JOIN ventas_metodopago mp ON mp.id = e.metodo_pago_id \
         ORDER BY mp.nombre ASC",
    )
    .fetch_all(&st.pool)
    .await?;
    let mut precios_matriz = Vec::new();
    for cr in canales_rows {
        let cid: i64 = cr.get("id");
        let cnom: String = cr.try_get("nombre").unwrap_or_default();
        let ccol: String = cr.try_get("color").unwrap_or_else(|_| "#6366f1".into());
        let mut esquemas = Vec::new();
        for er in &esq_rows {
            if er.get::<i64, _>("canal_id") == cid {
                let pct: f64 = er.try_get("pct").unwrap_or(0.0);
                let pcalc = (precio_lista * (1.0 + pct / 100.0)).round() as i64;
                esquemas.push(serde_json::json!({
                    "metodo_nombre": er.try_get::<String, _>("metodo_nombre").unwrap_or_default(),
                    "porcentaje": pct,
                    "precio_calc": pcalc,
                }));
            }
        }
        precios_matriz.push(serde_json::json!({
            "nombre": cnom,
            "color": ccol,
            "esquemas": esquemas,
        }));
    }

    let titulo = format!("Editar {}", nombre);
    let form_action = format!("/modelos/{}/editar", id);
    let tmpl = st.tpl.get_template("produccion/modelo_ficha.html").map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            titulo => titulo,
            is_edit => true,
            form_action => form_action,
            modelo => modelo,
            grupo_talles => talle_rows,
            modelos_para_importar => modelos_para_importar,
            talleres_corte => talleres_corte,
            talleres_confeccion => talleres_confeccion,
            taller_corte_id => taller_corte_id,
            taller_confeccion_id => taller_confeccion_id,
            costo_corte_str => costo_corte_str,
            costo_confeccion_str => costo_confeccion_str,
            insumo_rows => insumo_rows,
            insumo_initial_count => insumo_initial_count,
            insumos_catalogo => insumos_catalogo,
            insumo_precios_json => insumo_precios_json,
            taller_precios_json => taller_precios_json,
            costo_insumos => costo_insumos.round() as i64,
            costo_corte_calc => costo_corte_calc.round() as i64,
            costo_confeccion_calc => costo_confeccion_calc.round() as i64,
            costo_talleres => costo_talleres.round() as i64,
            costo_total => costo_total.round() as i64,
            precios_matriz => precios_matriz,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

async fn ui_admin_modelo_nuevo_get(
    State(st): State<AppState>,
) -> Result<Html<String>, ApiError> {
    let tmpl = st.tpl.get_template("produccion/modelo_ficha.html").map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            titulo => "Nuevo Modelo",
            is_edit => false,
            form_action => "/modelos/crear",
            modelo => Option::<serde_json::Value>::None,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

async fn ui_admin_modelo_editar_post(
    State(st): State<AppState>,
    axum::Extension(sess): axum::Extension<AuthSession>,
    axum::extract::Path(id): axum::extract::Path<i64>,
    axum::Form(form): axum::Form<std::collections::HashMap<String, String>>,
) -> Result<axum::response::Redirect, ApiError> {
    let (old_nombre, old_color) = sqlx::query_as::<_, (String, String)>(
        "SELECT nombre, color FROM produccion_modelo WHERE id = ? AND is_deleted = 0",
    )
    .bind(id)
    .fetch_optional(&st.pool)
    .await?
    .ok_or_else(|| ApiError(anyhow::anyhow!("Modelo #{} no encontrado", id)))?;

    let nombre = form.get("nombre").map(|s| s.trim().to_string()).filter(|s| !s.is_empty()).unwrap_or_else(|| old_nombre.clone());
    let color = form.get("color").map(|s| s.trim().to_string()).filter(|s| !s.is_empty()).unwrap_or_else(|| old_color.clone());
    let genero = form.get("genero").map(|s| s.trim().to_string()).filter(|s| !s.is_empty()).unwrap_or_else(|| "U".to_string());
    let precio_lista = parse_dec_opt(form.get("precio_lista").map(|s| s.as_str()));
    let woo_pid: Option<i64> = form.get("woocommerce_product_id").and_then(|s| s.trim().parse().ok());
    let woo_sku = form.get("woocommerce_sku").map(|s| s.trim().to_string()).unwrap_or_default();
    let tc_id: Option<i64> = form.get("taller_corte").and_then(|s| s.trim().parse().ok());
    let tf_id: Option<i64> = form.get("taller_confeccion").and_then(|s| s.trim().parse().ok());
    let costo_corte = parse_dec_opt_nullable(
        form.get("costo_corte").map(|s| s.as_str()).filter(|s| !s.trim().eq_ignore_ascii_case("auto")),
    );
    let costo_confeccion = parse_dec_opt_nullable(
        form.get("costo_confeccion").map(|s| s.as_str()).filter(|s| !s.trim().eq_ignore_ascii_case("auto")),
    );

    sqlx::query(
        "UPDATE produccion_modelo SET nombre = ?, color = ?, genero = ?, precio_lista = ?, \
         woocommerce_product_id = ?, woocommerce_sku = ?, taller_corte_id = ?, taller_confeccion_id = ?, \
         costo_corte = ?, costo_confeccion = ?, ultimo_ajuste_precio_en = NOW(6) \
         WHERE nombre = ? AND color = ? AND is_deleted = 0",
    )
    .bind(&nombre)
    .bind(&color)
    .bind(&genero)
    .bind(precio_lista)
    .bind(woo_pid)
    .bind(&woo_sku)
    .bind(tc_id)
    .bind(tf_id)
    .bind(costo_corte)
    .bind(costo_confeccion)
    .bind(&old_nombre)
    .bind(&old_color)
    .execute(&st.pool)
    .await?;

    let total_forms: usize = form.get("insumos-TOTAL_FORMS").and_then(|s| s.parse().ok()).unwrap_or(0);
    if total_forms > 0 {
        let mut pairs: Vec<(i64, Decimal)> = Vec::new();
        for i in 0..total_forms {
            let del = form.get(&format!("insumos-{}-DELETE", i)).map(|v| !v.is_empty()).unwrap_or(false);
            if del {
                continue;
            }
            if let Some(iid) = form.get(&format!("insumos-{}-insumo", i)).and_then(|s| s.trim().parse::<i64>().ok()) {
                let cant = parse_dec_opt_nullable(form.get(&format!("insumos-{}-cantidad", i)).map(|s| s.as_str())).unwrap_or(Decimal::ONE);
                pairs.push((iid, cant));
            }
        }
        let target_ids: Vec<i64> = sqlx::query_scalar(
            "SELECT id FROM produccion_modelo WHERE nombre = ? AND color = ? AND is_deleted = 0",
        )
        .bind(&nombre)
        .bind(&color)
        .fetch_all(&st.pool)
        .await?;
        for tpk in target_ids {
            sqlx::query("DELETE FROM produccion_modeloinsumo WHERE modelo_id = ?")
                .bind(tpk)
                .execute(&st.pool)
                .await?;
            for (iid, cant) in &pairs {
                sqlx::query("INSERT INTO produccion_modeloinsumo (modelo_id, insumo_id, cantidad) VALUES (?, ?, ?)")
                    .bind(tpk)
                    .bind(iid)
                    .bind(cant)
                    .execute(&st.pool)
                    .await?;
            }
        }
    }

    let _ = sqlx::query(
        "INSERT INTO auditoria_registroauditoria (fecha, accion, modelo, objeto_id, objeto_repr, cambios, ip, usuario_id, operador_nombre) \
         VALUES (NOW(6), 'EDITAR', 'Modelo', ?, ?, ?, NULL, ?, ?)",
    )
    .bind(id)
    .bind(format!("{} {}", nombre, color))
    .bind(serde_json::json!({ "precio_lista": precio_lista.to_string() }).to_string())
    .bind(sess.user_id)
    .bind(sess.auditor_name())
    .execute(&st.pool)
    .await;

    Ok(axum::response::Redirect::to(&format!("/modelos/{}", id)))
}

async fn ui_admin_modelo_agregar_color_post(
    State(st): State<AppState>,
    axum::extract::Path(id): axum::extract::Path<i64>,
    axum::Form(form): axum::Form<std::collections::HashMap<String, String>>,
) -> Result<axum::response::Redirect, ApiError> {
    let nuevo_color = form.get("nuevo_color").map(|s| s.trim().to_string()).unwrap_or_default();
    if nuevo_color.is_empty() {
        return Ok(axum::response::Redirect::to(&format!("/modelos/{}", id)));
    }
    let res = sqlx::query(
        "INSERT INTO produccion_modelo \
         (nombre, talle, color, precio_lista, deleted_at, deleted_by_id, imagen, is_deleted, genero, \
          taller_corte_id, costo_corte, taller_confeccion_id, costo_confeccion, imagen_produccion, \
          categoria_precio, woocommerce_sku, woocommerce_product_id, costo_al_ajustar, ultimo_ajuste_precio_en) \
         SELECT nombre, talle, ?, precio_lista, NULL, NULL, imagen, 0, genero, \
                taller_corte_id, costo_corte, taller_confeccion_id, costo_confeccion, imagen_produccion, \
                categoria_precio, '', NULL, costo_al_ajustar, NOW(6) \
         FROM produccion_modelo WHERE id = ? LIMIT 1",
    )
    .bind(&nuevo_color)
    .bind(id)
    .execute(&st.pool)
    .await?;
    let new_id = res.last_insert_id();
    Ok(axum::response::Redirect::to(&format!("/modelos/{}", new_id)))
}

async fn ui_admin_modelo_eliminar_confirm_get(
    State(st): State<AppState>,
    axum::extract::Path(id): axum::extract::Path<i64>,
) -> Result<Html<String>, ApiError> {
    let (nombre, color) = sqlx::query_as::<_, (String, String)>(
        "SELECT nombre, color FROM produccion_modelo WHERE id = ? AND is_deleted = 0",
    )
    .bind(id)
    .fetch_optional(&st.pool)
    .await?
    .ok_or_else(|| ApiError(anyhow::anyhow!("Modelo #{} no encontrado", id)))?;
    let tmpl = st.tpl.get_template("produccion/confirm_delete.html").map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            tipo => "Modelo",
            objeto => format!("{} — {}", nombre, color),
            cancel_url => format!("/modelos/{}", id),
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

async fn ui_admin_modelo_insumos_json(
    State(st): State<AppState>,
    axum::extract::Path(id): axum::extract::Path<i64>,
) -> Result<axum::Json<Vec<serde_json::Value>>, ApiError> {
    use sqlx::Row;
    let rows = sqlx::query(
        "SELECT insumo_id, CAST(cantidad AS CHAR) AS cantidad FROM produccion_modeloinsumo WHERE modelo_id = ? ORDER BY id ASC",
    )
    .bind(id)
    .fetch_all(&st.pool)
    .await?;
    let out = rows
        .into_iter()
        .map(|r| {
            serde_json::json!({
                "insumo_id": r.get::<i64, _>("insumo_id"),
                "cantidad": r.try_get::<String, _>("cantidad").unwrap_or_else(|_| "1".into()),
            })
        })
        .collect();
    Ok(axum::Json(out))
}

async fn ui_admin_modelo_unidades(
    State(st): State<AppState>,
    axum::extract::Path(nombre): axum::extract::Path<String>,
) -> Result<Html<String>, ApiError> {
    use sqlx::Row;
    let rows = sqlx::query(
        "SELECT u.id, u.estado_produccion, u.is_deleted, u.deleted_at, u.pedido_id, \
         m.talle AS modelo_talle, m.color AS modelo_color, \
         d.nombre AS deposito_nombre, \
         tc.nombre AS taller_corte_nombre, tf.nombre AS taller_confeccion_nombre, \
         CAST(u.costo_corte_real AS DOUBLE) AS costo_corte_real, \
         CAST(u.costo_confeccion_real AS DOUBLE) AS costo_confeccion_real, \
         CASE \
           WHEN u.estado_produccion = 'STOCK' AND u.is_deleted = 0 AND u.deposito_id IS NULL AND u.pedido_id IS NULL THEN 0 \
           WHEN u.estado_produccion = 'STOCK' AND u.is_deleted = 0 AND u.deposito_id IS NOT NULL THEN 1 \
           WHEN u.is_deleted = 1 THEN 2 \
           WHEN u.estado_produccion IN ('PENDIENTE', 'CORTE', 'CORTE_LISTO', 'CONFECCION') AND u.is_deleted = 0 THEN 3 \
           WHEN u.estado_produccion = 'VENDIDO' AND u.is_deleted = 0 THEN 4 \
           ELSE 5 \
         END AS sort_order \
         FROM produccion_unidadfisica u \
         JOIN produccion_modelo m ON m.id = u.modelo_id \
         LEFT JOIN produccion_deposito d ON d.id = u.deposito_id \
         LEFT JOIN produccion_taller tc ON tc.id = u.taller_corte_id \
         LEFT JOIN produccion_taller tf ON tf.id = u.taller_confeccion_id \
         WHERE LOWER(m.nombre) = LOWER(?) \
         ORDER BY sort_order ASC, m.talle ASC, m.color ASC, u.fecha_creacion DESC",
    )
    .bind(&nombre)
    .fetch_all(&st.pool)
    .await?;

    let mut unidades = Vec::with_capacity(rows.len());
    let mut disponibles = 0_i64;
    let mut en_deposito = 0_i64;
    let mut soft_deleted = 0_i64;
    let mut en_produccion = 0_i64;
    let mut vendidas = 0_i64;
    let mut otras = 0_i64;

    for r in rows {
        let sort_order: i64 = r.try_get("sort_order").unwrap_or(5);
        match sort_order {
            0 => disponibles += 1,
            1 => en_deposito += 1,
            2 => soft_deleted += 1,
            3 => en_produccion += 1,
            4 => vendidas += 1,
            _ => otras += 1,
        }
        let est: String = r.try_get("estado_produccion").unwrap_or_default();
        let est_display = match est.as_str() {
            "PENDIENTE" => "Pendiente de Inicio",
            "CORTE" => "En Corte",
            "CORTE_LISTO" => "Corte Listo",
            "CONFECCION" => "En Confección",
            "STOCK" => "En Stock",
            "VENDIDO" => "Vendido",
            "PERSONALIZADA" => "Personalizada",
            other => other,
        };
        let del_dt: Option<chrono::NaiveDateTime> = r.try_get("deleted_at").ok().flatten();
        unidades.push(serde_json::json!({
            "pk": r.get::<i64, _>("id"),
            "modelo_talle": r.try_get::<Option<String>, _>("modelo_talle").ok().flatten(),
            "modelo_color": r.try_get::<Option<String>, _>("modelo_color").ok().flatten(),
            "estado_produccion": est,
            "estado_display": est_display,
            "sort_order": sort_order,
            "is_deleted": r.try_get::<i8, _>("is_deleted").unwrap_or(0) != 0,
            "deleted_at": del_dt.map(|d| d.format("%d/%m/%Y").to_string()).unwrap_or_default(),
            "deposito_nombre": r.try_get::<Option<String>, _>("deposito_nombre").ok().flatten(),
            "taller_corte_nombre": r.try_get::<Option<String>, _>("taller_corte_nombre").ok().flatten(),
            "taller_confeccion_nombre": r.try_get::<Option<String>, _>("taller_confeccion_nombre").ok().flatten(),
            "costo_corte_real": r.try_get::<Option<f64>, _>("costo_corte_real").ok().flatten().map(|v| v.round() as i64),
            "costo_confeccion_real": r.try_get::<Option<f64>, _>("costo_confeccion_real").ok().flatten().map(|v| v.round() as i64),
            "pedido_id": r.try_get::<Option<i64>, _>("pedido_id").ok().flatten(),
        }));
    }

    let totales = serde_json::json!({
        "total": unidades.len(),
        "disponibles": disponibles,
        "en_deposito": en_deposito,
        "soft_deleted": soft_deleted,
        "en_produccion": en_produccion,
        "vendidas": vendidas,
        "otras": otras,
    });

    let tmpl = st.tpl.get_template("produccion/modelo_unidades.html").map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            nombre => nombre,
            unidades => unidades,
            totales => totales,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

#[derive(Deserialize)]
struct DuplicarModeloForm {
    talle: String,
    color: String,
}

async fn ui_admin_modelo_duplicar_post(
    State(st): State<AppState>,
    axum::extract::Path(id): axum::extract::Path<i64>,
    axum::Form(f): axum::Form<DuplicarModeloForm>,
) -> Result<axum::response::Response, ApiError> {
    let res = sqlx::query(
        "INSERT INTO produccion_modelo \
         (nombre, talle, color, precio_lista, deleted_at, deleted_by_id, imagen, is_deleted, genero, \
          taller_corte_id, costo_corte, taller_confeccion_id, costo_confeccion, imagen_produccion, \
          categoria_precio, woocommerce_sku, woocommerce_product_id, costo_al_ajustar, ultimo_ajuste_precio_en) \
         SELECT nombre, ?, ?, precio_lista, NULL, NULL, imagen, 0, genero, \
                taller_corte_id, costo_corte, taller_confeccion_id, costo_confeccion, imagen_produccion, \
                categoria_precio, '', NULL, costo_al_ajustar, NOW(6) \
         FROM produccion_modelo WHERE id = ? LIMIT 1",
    )
    .bind(f.talle.trim())
    .bind(f.color.trim())
    .bind(id)
    .execute(&st.pool)
    .await?;
    let new_id = res.last_insert_id();
    Ok(Html(format!(
        "<span class=\"text-emerald-600 font-semibold\">Variante creada: <a href=\"/modelos/{new_id}\" class=\"underline\">Modelo #{new_id}</a> ({} {}).</span>",
        f.talle.trim(), f.color.trim()
    )).into_response())
}

async fn ui_admin_modelo_eliminar_post(
    State(st): State<AppState>,
    axum::Extension(sess): axum::Extension<AuthSession>,
    axum::extract::Path(id): axum::extract::Path<i64>,
) -> Result<axum::response::Response, ApiError> {
    sqlx::query("UPDATE produccion_modelo SET is_deleted = 1, deleted_at = NOW(6), deleted_by_id = ? WHERE id = ?")
        .bind(sess.user_id)
        .bind(id)
        .execute(&st.pool)
        .await?;
    Ok((
        [(axum::http::header::HeaderName::from_static("hx-redirect"), "/modelos")],
        Html("<span class=\"text-amber-600\">Modelo eliminado</span>".to_string()),
    ).into_response())
}

async fn ui_admin_edicion_masiva_precios(
    State(st): State<AppState>,
    Query(_params): Query<std::collections::HashMap<String, String>>,
) -> Result<Html<String>, ApiError> {
    use sqlx::Row;
    use std::collections::{BTreeMap, HashMap};

    let dolar_f: f64 = sqlx::query_scalar::<_, Option<f64>>(
        "SELECT CAST(dolar_oficial AS DOUBLE) FROM produccion_tipocambio ORDER BY fecha DESC, id DESC LIMIT 1",
    )
    .fetch_optional(&st.pool)
    .await?
    .flatten()
    .filter(|&v| v > 0.0)
    .unwrap_or(1500.0);

    let margen_obj: f64 = sqlx::query_scalar::<_, Option<f64>>(
        "SELECT CAST(margen_objetivo AS DOUBLE) FROM produccion_configuracionsistema LIMIT 1",
    )
    .fetch_optional(&st.pool)
    .await?
    .flatten()
    .unwrap_or(45.0);
    let denom = 1.0 - margen_obj / 100.0;

    let mi_rows = sqlx::query(
        "SELECT mi.modelo_id, CAST(mi.cantidad AS DOUBLE) AS cant, CAST(i.costo_unitario AS DOUBLE) AS cu, i.moneda \
         FROM produccion_modeloinsumo mi JOIN produccion_insumo i ON i.id = mi.insumo_id",
    )
    .fetch_all(&st.pool)
    .await?;
    let mut mod_ins_cost: HashMap<i64, f64> = HashMap::new();
    for r in mi_rows {
        let mid: i64 = r.get("modelo_id");
        let cant: f64 = r.try_get("cant").unwrap_or(0.0);
        let cu: f64 = r.try_get("cu").unwrap_or(0.0);
        let mon: String = r.try_get("moneda").unwrap_or_else(|_| "ARS".to_string());
        *mod_ins_cost.entry(mid).or_insert(0.0) += cant * if mon == "USD" { cu * dolar_f } else { cu };
    }

    let ml_rows = sqlx::query(
        "SELECT modelo_id, ml_item_id, COALESCE(listing_type_id, '') AS listing_type_id FROM ventas_modelomercadolibre",
    )
    .fetch_all(&st.pool)
    .await
    .unwrap_or_default();
    let mut ml_by_mid: HashMap<i64, Vec<(String, String)>> = HashMap::new();
    for r in ml_rows {
        let mid: i64 = r.get("modelo_id");
        let item_id: String = r.try_get("ml_item_id").unwrap_or_default();
        let lt: String = r.try_get("listing_type_id").unwrap_or_default();
        if !item_id.is_empty() {
            ml_by_mid.entry(mid).or_default().push((item_id, lt));
        }
    }

    let m_rows = sqlx::query(
        "SELECT m.id, m.nombre, m.color, m.talle, m.genero, CAST(COALESCE(m.precio_lista, 0) AS DOUBLE) AS precio_lista, \
                COALESCE(m.categoria_precio, '') AS categoria_precio, m.woocommerce_product_id, \
                CAST(m.costo_al_ajustar AS DOUBLE) AS costo_al_ajustar, \
                CAST(COALESCE(m.costo_corte, tc.precio_estandar_corte, 0) + COALESCE(m.costo_confeccion, tcf.precio_estandar_confeccion, 0) AS DOUBLE) AS costo_talleres \
         FROM produccion_modelo m \
         LEFT JOIN produccion_taller tc ON tc.id = m.taller_corte_id \
         LEFT JOIN produccion_taller tcf ON tcf.id = m.taller_confeccion_id \
         WHERE m.is_deleted = 0 \
         ORDER BY m.nombre ASC, m.color ASC, m.talle ASC",
    )
    .fetch_all(&st.pool)
    .await?;

    struct ModRow {
        id: i64,
        nombre: String,
        color: String,
        talle: String,
        genero: String,
        precio_lista: f64,
        categoria: String,
        woo_id: Option<u32>,
        costo_al_ajustar: Option<f64>,
        costo_talleres: f64,
    }
    let mut groups: BTreeMap<(String, String), Vec<ModRow>> = BTreeMap::new();
    for r in m_rows {
        let mr = ModRow {
            id: r.get("id"),
            nombre: r.try_get("nombre").unwrap_or_default(),
            color: r.try_get("color").unwrap_or_default(),
            talle: r.try_get("talle").unwrap_or_default(),
            genero: r.try_get("genero").unwrap_or_default(),
            precio_lista: r.try_get("precio_lista").unwrap_or(0.0),
            categoria: r.try_get("categoria_precio").unwrap_or_default(),
            woo_id: r.try_get("woocommerce_product_id").ok().flatten(),
            costo_al_ajustar: r.try_get("costo_al_ajustar").ok().flatten(),
            costo_talleres: r.try_get("costo_talleres").unwrap_or(0.0),
        };
        groups.entry((mr.nombre.clone(), mr.color.clone())).or_default().push(mr);
    }

    let mut all_rows: Vec<(f64, serde_json::Value)> = Vec::with_capacity(groups.len());
    for ((nom, col), list) in groups {
        let rep = &list[0];
        let talles: Vec<String> = list.iter().map(|m| m.talle.clone()).collect();
        let mut seen_ml = std::collections::HashSet::new();
        let mut ml_links = Vec::new();
        for m in &list {
            if let Some(lks) = ml_by_mid.get(&m.id) {
                for (mid, lt) in lks {
                    if seen_ml.insert(mid.clone()) {
                        ml_links.push(serde_json::json!({
                            "ml_item_id": mid,
                            "listing_type_id": lt,
                            "es_premium": lt == "gold_pro",
                        }));
                    }
                }
            }
        }
        let costo_ins = mod_ins_cost.get(&rep.id).copied().unwrap_or(0.0);
        let costo_total = costo_ins + rep.costo_talleres;
        let precio_sug = if costo_total > 0.0 && denom > 0.0 {
            (costo_total / denom).round()
        } else {
            rep.precio_lista
        };
        let margen = rep.precio_lista - costo_total;
        let margen_pct = if rep.precio_lista > 0.0 {
            ((margen / rep.precio_lista) * 1000.0).round() / 10.0
        } else {
            0.0
        };
        let desact = if costo_total > 0.0 {
            match rep.costo_al_ajustar {
                None => true,
                Some(ca) => costo_total > ca * 1.05,
            }
        } else {
            false
        };
        let aum_pct = rep.costo_al_ajustar.and_then(|ca| {
            if ca > 0.0 { Some((((costo_total - ca) / ca) * 1000.0).round() / 10.0) } else { None }
        });
        let gen_disp = match rep.genero.as_str() {
            "M" | "Masculino" => "Masculino",
            "F" | "Femenino" => "Femenino",
            "U" | "SinGenero" | "Unisex" => "SinGenero",
            "A" | "Accesorios" => "Accesorios",
            _ => rep.genero.as_str(),
        };
        all_rows.push((
            rep.precio_lista,
            serde_json::json!({
                "pk": rep.id,
                "label": format!("{} — {}", nom, col),
                "talles": talles,
                "genero": rep.genero,
                "genero_display": gen_disp,
                "precio": rep.precio_lista,
                "categoria": rep.categoria,
                "costo": costo_total,
                "precio_sugerido": precio_sug,
                "diferencia": precio_sug - rep.precio_lista,
                "margen": margen,
                "margen_pct": margen_pct,
                "precio_desactualizado": desact,
                "aumento_costo_pct": aum_pct,
                "woocommerce_product_id": rep.woo_id.map(|w| w.to_string()).unwrap_or_default(),
                "ml_links": ml_links,
            }),
        ));
    }
    all_rows.sort_by(|a, b| b.0.partial_cmp(&a.0).unwrap_or(std::cmp::Ordering::Equal));
    let rows_list: Vec<serde_json::Value> = all_rows.into_iter().map(|(_, v)| v).collect();

    let cfg_int_row = sqlx::query(
        "SELECT CAST(COALESCE(ml_comision_clasica_porcentaje, 16.5) AS DOUBLE) AS clasica, \
                CAST(COALESCE(ml_comision_premium_porcentaje, 33.0) AS DOUBLE) AS premium, \
                COALESCE(woo_sync_canal, 'Web') AS woo_c, COALESCE(woo_sync_metodo_pago, 'Tarjeta') AS woo_m, \
                COALESCE(ml_sync_canal, 'MercadoLibre') AS ml_c, COALESCE(ml_sync_metodo_pago, 'MercadoPago') AS ml_m, \
                COALESCE(vincular_tarjeta_web_local, 1) AS vincular \
         FROM produccion_configuracionintegraciones LIMIT 1",
    )
    .fetch_optional(&st.pool)
    .await?;

    let (com_clasica, com_premium, woo_c_nom, woo_m_nom, vincular) = if let Some(ref r) = cfg_int_row {
        (
            r.try_get::<f64, _>("clasica").unwrap_or(16.5),
            r.try_get::<f64, _>("premium").unwrap_or(33.0),
            r.try_get::<String, _>("woo_c").unwrap_or_else(|_| "Web".to_string()),
            r.try_get::<String, _>("woo_m").unwrap_or_else(|_| "Efectivo/Transferencia".to_string()),
            r.try_get::<bool, _>("vincular").unwrap_or(true),
        )
    } else {
        (16.5, 33.0, "Web".to_string(), "Efectivo/Transferencia".to_string(), true)
    };

    let esq_rows = sqlx::query(
        "SELECT c.id AS cid, c.nombre AS c_nom, m.id AS mid, m.nombre AS m_nom, \
                CAST(COALESCE(e.porcentaje, 0) AS DOUBLE) AS pct, CAST(COALESCE(e.ajuste, 0) AS DOUBLE) AS adj \
         FROM ventas_esquemapreciocanal e \
         JOIN ventas_canalventa c ON c.id = e.canal_id \
         JOIN ventas_metodopago m ON m.id = e.metodo_pago_id \
         WHERE e.is_deleted = 0",
    )
    .fetch_all(&st.pool)
    .await?;

    let find_esq = |c_pat: &str, m_pat: &str| -> (Option<i64>, Option<i64>, f64) {
        for r in &esq_rows {
            let cn: String = r.try_get("c_nom").unwrap_or_default();
            let mn: String = r.try_get("m_nom").unwrap_or_default();
            if cn.to_lowercase().contains(&c_pat.to_lowercase()) && mn.to_lowercase().contains(&m_pat.to_lowercase()) {
                let pct: f64 = r.try_get("pct").unwrap_or(0.0);
                let adj: f64 = r.try_get("adj").unwrap_or(0.0);
                let ef = if pct != 0.0 { pct } else { ((adj + margen_obj) * 100.0).round() / 100.0 };
                return (Some(r.get("cid")), Some(r.get("mid")), ef);
            }
        }
        (None, None, 0.0)
    };
    let (_, _, woo_sync_markup_val) = find_esq(&woo_c_nom, &woo_m_nom);
    let (loc_ef_c, loc_ef_m, loc_ef_pct) = find_esq("local", "efectivo");
    let (ml_c, ml_m, ml_markup_val) = find_esq("mercadolibre", "mercadopago");
    let (web_c, web_m, web_markup_val) = find_esq("web", "tarjeta");
    let (loc_t_c, loc_t_m, loc_t_pct) = find_esq("local", "tarjeta");

    let cat_db_rows = sqlx::query(
        "SELECT id, letra, COALESCE(nombre, '') AS nombre, CAST(COALESCE(precio, 0) AS DOUBLE) AS precio, \
                CAST(precio_web AS DOUBLE) AS precio_web, CAST(precio_ml_clasica AS DOUBLE) AS precio_ml_clasica, \
                CAST(precio_ml_premium AS DOUBLE) AS precio_ml_premium \
         FROM produccion_preciocategoria ORDER BY letra ASC",
    )
    .fetch_all(&st.pool)
    .await?;

    let mut categorias = Vec::new();
    let mut cat_rows = Vec::new();
    let mut cat_groups = Vec::new();
    for r in cat_db_rows {
        let letra: String = r.try_get("letra").unwrap_or_default();
        let nombre: String = r.try_get("nombre").unwrap_or_default();
        let base_p: f64 = r.try_get("precio").unwrap_or(0.0);
        let pw_ov: Option<f64> = r.try_get("precio_web").ok().flatten().filter(|&v| v > 0.0);
        let pmc_ov: Option<f64> = r.try_get("precio_ml_clasica").ok().flatten().filter(|&v| v > 0.0);
        let pmp_ov: Option<f64> = r.try_get("precio_ml_premium").ok().flatten().filter(|&v| v > 0.0);
        let pw_calc = if base_p > 0.0 { (base_p * (1.0 + web_markup_val / 100.0)).round() } else { 0.0 };
        let base_ml = base_p * (1.0 + ml_markup_val / 100.0);
        let pmc_calc = if base_p > 0.0 { (base_ml / (1.0 - com_clasica / 100.0)).round() } else { 0.0 };
        let pmp_calc = if base_p > 0.0 { (base_ml / (1.0 - com_premium / 100.0)).round() } else { 0.0 };
        let display_str = if nombre.is_empty() { letra.clone() } else { format!("{}: {}", letra, nombre) };
        let cat_val = serde_json::json!({
            "letra": letra,
            "nombre": nombre,
            "display": display_str,
            "display_name": display_str,
            "precio": base_p,
        });
        let cat_info = serde_json::json!({
            "letra": letra,
            "nombre": nombre,
            "display": display_str,
            "precio": base_p,
            "precio_local": base_p,
            "precio_web_val": pw_ov.unwrap_or(pw_calc),
            "precio_ml_clasica_val": pmc_ov.unwrap_or(pmc_calc),
            "precio_ml_premium_val": pmp_ov.unwrap_or(pmp_calc),
            "has_overrides": pw_ov.is_some() || pmc_ov.is_some() || pmp_ov.is_some(),
        });
        let lista: Vec<serde_json::Value> = rows_list
            .iter()
            .filter(|row| row["categoria"].as_str() == Some(letra.as_str()))
            .cloned()
            .collect();
        categorias.push(cat_val.clone());
        cat_rows.push(cat_info.clone());
        cat_groups.push(serde_json::json!({
            "letra": letra,
            "cat": cat_val,
            "cat_info": cat_info,
            "lista": lista,
        }));
    }

    let rows_uncat: Vec<serde_json::Value> = rows_list
        .iter()
        .filter(|row| row["categoria"].as_str().unwrap_or("").is_empty())
        .cloned()
        .collect();

    let quick_esquemas = serde_json::json!({
        "local_efectivo": { "canal_id": loc_ef_c, "metodo_id": loc_ef_m, "pct": loc_ef_pct },
        "ml_mp": { "canal_id": ml_c, "metodo_id": ml_m, "pct": ml_markup_val },
        "web_tarjeta": { "canal_id": web_c, "metodo_id": web_m, "pct": web_markup_val },
        "local_tarjeta": { "canal_id": loc_t_c, "metodo_id": loc_t_m, "pct": loc_t_pct },
    });

    let tmpl = st.tpl.get_template("produccion/edicion_masiva_precios.html").map_err(anyhow::Error::from)?;
    let html = tmpl.render(minijinja::context!(
        app_name => "Koux Flexible",
        username => "Koux",
        rows_uncat => rows_uncat,
        cat_groups => cat_groups,
        categorias => categorias,
        cat_rows => cat_rows,
        margen_objetivo => margen_obj,
        woo_sync_metodo_nombre => woo_m_nom,
        woo_sync_markup_val => woo_sync_markup_val,
        web_markup_val => web_markup_val,
        ml_markup_val => ml_markup_val,
        comision_clasica_val => com_clasica,
        comision_premium_val => com_premium,
        quick_esquemas => quick_esquemas,
        vincular_tarjeta_web_local => vincular,
    )).map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

#[derive(Deserialize)]
struct GuardarMasivoRowForm {
    modelo_id: i64,
    categoria_precio: Option<String>,
    precio_lista: Decimal,
    woocommerce_product_id: Option<String>,
}

async fn ui_admin_edicion_masiva_guardar_post(
    State(st): State<AppState>,
    axum::Form(f): axum::Form<GuardarMasivoRowForm>,
) -> Result<Html<String>, ApiError> {
    let cat = f.categoria_precio.as_deref().map(str::trim).filter(|s| !s.is_empty()).map(str::to_string);
    let woo_id = f.woocommerce_product_id.as_deref().map(str::trim).filter(|s| !s.is_empty()).and_then(|s| s.parse::<i64>().ok());
    sqlx::query(
        "UPDATE produccion_modelo SET categoria_precio = ?, precio_lista = ?, woocommerce_product_id = ?, ultimo_ajuste_precio_en = NOW(6) WHERE id = ?",
    )
    .bind(&cat)
    .bind(f.precio_lista)
    .bind(woo_id)
    .bind(f.modelo_id)
    .execute(&st.pool)
    .await?;
    Ok(Html(format!("<span class=\"text-emerald-600 font-semibold\">Modelo #{} guardado (${}).</span>", f.modelo_id, f.precio_lista)))
}

async fn ui_admin_canales_metodos(State(st): State<AppState>) -> Result<Html<String>, ApiError> {
    use sqlx::Row;
    let (c_rows, mp_rows, e_rows) = tokio::try_join!(
        sqlx::query(
            "SELECT c.id, c.nombre, COALESCE(NULLIF(c.color,''),'#6366f1') AS color, c.metodo_pago_default_id, mp.nombre AS mp_def_nom \
             FROM ventas_canalventa c \
             LEFT JOIN ventas_metodopago mp ON mp.id = c.metodo_pago_default_id \
             WHERE c.is_deleted = 0 ORDER BY c.nombre ASC",
        ).fetch_all(&st.pool),
        sqlx::query("SELECT id, nombre FROM ventas_metodopago WHERE activo = 1 ORDER BY nombre ASC").fetch_all(&st.pool),
        sqlx::query(
            "SELECT e.id, e.canal_id, e.metodo_pago_id, CAST(COALESCE(e.porcentaje, 0) AS DOUBLE) AS pct, \
                    CAST(COALESCE(e.ajuste, 0) AS DOUBLE) AS ajuste \
             FROM ventas_esquemapreciocanal e WHERE e.is_deleted = 0",
        ).fetch_all(&st.pool),
    )?;

    let canales: Vec<serde_json::Value> = c_rows
        .iter()
        .map(|r| {
            let mp_nom: Option<String> = r.try_get("mp_def_nom").ok().flatten();
            serde_json::json!({
                "pk": r.get::<i64, _>("id"),
                "nombre": r.get::<String, _>("nombre"),
                "color": r.get::<String, _>("color"),
                "metodo_pago_default_id": r.get::<Option<i64>, _>("metodo_pago_default_id"),
                "metodo_pago_default": mp_nom.map(|n| serde_json::json!({"nombre": n})),
            })
        })
        .collect();
    let metodos: Vec<serde_json::Value> = mp_rows
        .iter()
        .map(|r| serde_json::json!({
            "pk": r.get::<i64, _>("id"),
            "nombre": r.get::<String, _>("nombre"),
            "activo": true,
        }))
        .collect();

    let mut esq_map: std::collections::HashMap<(i64, i64), (i64, f64, f64)> = std::collections::HashMap::new();
    for r in &e_rows {
        let cid: i64 = r.get("canal_id");
        let mid: i64 = r.get("metodo_pago_id");
        let eid: i64 = r.get("id");
        let pct: f64 = r.try_get("pct").unwrap_or(0.0);
        let adj: f64 = r.try_get("ajuste").unwrap_or(0.0);
        esq_map.insert((cid, mid), (eid, pct, adj));
    }

    let margen_objetivo: f64 = sqlx::query_scalar::<_, Option<f64>>(
        "SELECT CAST(margen_objetivo AS DOUBLE) FROM produccion_configuracionsistema LIMIT 1",
    )
    .fetch_optional(&st.pool)
    .await?
    .flatten()
    .unwrap_or(35.0);

    let matrix_rows: Vec<serde_json::Value> = canales
        .iter()
        .map(|c| {
            let cid = c["pk"].as_i64().unwrap_or(0);
            let cells: Vec<serde_json::Value> = metodos
                .iter()
                .map(|m| {
                    let mid = m["pk"].as_i64().unwrap_or(0);
                    let m_nom = m["nombre"].as_str().unwrap_or("");
                    if let Some(&(eid, pct, adj)) = esq_map.get(&(cid, mid)) {
                        let pct_ef = if pct != 0.0 { pct } else { ((adj + margen_objetivo) * 100.0).round() / 100.0 };
                        serde_json::json!({
                            "pk": eid,
                            "porcentaje": pct,
                            "porcentaje_efectivo": pct_ef,
                            "ajuste": adj,
                            "exists": true,
                            "metodo_pk": mid,
                            "metodo_nombre": m_nom,
                        })
                    } else {
                        serde_json::json!({
                            "pk": serde_json::Value::Null,
                            "porcentaje": 0.0,
                            "porcentaje_efectivo": 0.0,
                            "ajuste": 0.0,
                            "exists": false,
                            "metodo_pk": mid,
                            "metodo_nombre": m_nom,
                        })
                    }
                })
                .collect();
            serde_json::json!({ "canal": c, "cells": cells })
        })
        .collect();

    let cfg_int_row = sqlx::query(
        "SELECT CAST(COALESCE(ml_comision_clasica_porcentaje, 14) AS DOUBLE) AS clasica, \
                CAST(COALESCE(ml_comision_premium_porcentaje, 28) AS DOUBLE) AS premium, \
                CAST(COALESCE(ml_costo_fijo_por_venta, 0) AS DOUBLE) AS fijo \
         FROM produccion_configuracionintegraciones LIMIT 1",
    )
    .fetch_optional(&st.pool)
    .await?;
    let cfg_int = if let Some(r) = cfg_int_row {
        serde_json::json!({
            "ml_comision_clasica_porcentaje": r.try_get::<f64, _>("clasica").unwrap_or(14.0),
            "ml_comision_premium_porcentaje": r.try_get::<f64, _>("premium").unwrap_or(28.0),
            "ml_costo_fijo_por_venta": r.try_get::<f64, _>("fijo").unwrap_or(0.0),
        })
    } else {
        serde_json::json!({
            "ml_comision_clasica_porcentaje": 14.0,
            "ml_comision_premium_porcentaje": 28.0,
            "ml_costo_fijo_por_venta": 0.0,
        })
    };

    let tmpl = st.tpl.get_template("produccion/canales_metodos.html").map_err(anyhow::Error::from)?;
    let html = tmpl.render(minijinja::context!(
        app_name => "Koux Flexible",
        username => "Koux",
        canales => canales,
        metodos => metodos,
        matrix_rows => matrix_rows,
        margen_objetivo => margen_objetivo,
        cfg_int => cfg_int,
    )).map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

#[derive(Deserialize)]
struct CanalUpdateForm {
    canal_id: i64,
    color: String,
    metodo_pago_default_id: Option<String>,
}

async fn ui_admin_canales_metodos_canal_post(
    State(st): State<AppState>,
    axum::Form(f): axum::Form<CanalUpdateForm>,
) -> Result<axum::response::Response, ApiError> {
    let mp_id = f.metodo_pago_default_id.as_deref().map(str::trim).filter(|s| !s.is_empty()).and_then(|s| s.parse::<i64>().ok());
    sqlx::query("UPDATE ventas_canalventa SET color = ?, metodo_pago_default_id = ? WHERE id = ?")
        .bind(f.color.trim())
        .bind(mp_id)
        .bind(f.canal_id)
        .execute(&st.pool)
        .await?;
    Ok((
        [(axum::http::header::HeaderName::from_static("hx-refresh"), "true")],
        Html("<span class=\"text-emerald-600 font-semibold\">Canal actualizado.</span>".to_string()),
    ).into_response())
}

#[derive(Deserialize)]
struct EsquemaUpdateForm {
    esquema_id: i64,
    porcentaje: Decimal,
    ajuste: Decimal,
}

async fn ui_admin_canales_metodos_esquema_post(
    State(st): State<AppState>,
    axum::Form(f): axum::Form<EsquemaUpdateForm>,
) -> Result<Html<String>, ApiError> {
    sqlx::query("UPDATE ventas_esquemapreciocanal SET porcentaje = ?, ajuste = ? WHERE id = ?")
        .bind(f.porcentaje)
        .bind(f.ajuste)
        .bind(f.esquema_id)
        .execute(&st.pool)
        .await?;
    Ok(Html(format!("<span class=\"text-emerald-600 font-semibold\">Esquema #{} actualizado ({}%).</span>", f.esquema_id, f.porcentaje)))
}

#[derive(Deserialize)]
struct EsquemaAnularForm {
    esquema_id: i64,
}

async fn ui_admin_canales_metodos_anular_post(
    State(st): State<AppState>,
    axum::Form(f): axum::Form<EsquemaAnularForm>,
) -> Result<axum::response::Response, ApiError> {
    sqlx::query("UPDATE ventas_esquemapreciocanal SET is_deleted = NOT is_deleted WHERE id = ?")
        .bind(f.esquema_id)
        .execute(&st.pool)
        .await?;
    Ok((
        [(axum::http::header::HeaderName::from_static("hx-refresh"), "true")],
        Html(format!("<span class=\"text-amber-600\">Estado de esquema #{} actualizado.</span>", f.esquema_id)),
    ).into_response())
}

async fn api_ajustes_canales_canal_post(
    State(st): State<AppState>,
    req: Request,
) -> Result<Json<serde_json::Value>, ApiError> {
    let fields = parity_routes::extract_fields_any(req).await;
    let Some(canal_id) = fields.get("canal_id").and_then(|s| s.trim().parse::<i64>().ok()) else {
        return Ok(Json(serde_json::json!({ "ok": false, "msg": "canal_id inválido" })));
    };
    if let Some(color) = fields.get("color").map(|s| s.trim()).filter(|s| !s.is_empty()) {
        sqlx::query("UPDATE ventas_canalventa SET color = ? WHERE id = ?")
            .bind(color)
            .bind(canal_id)
            .execute(&st.pool)
            .await?;
        st.cache.invalidate(&[cache::CacheTag::Configuracion]);
        return Ok(Json(serde_json::json!({ "ok": true, "msg": "Color actualizado" })));
    }
    if let Some(metodo_id) = fields.get("metodo_id").and_then(|s| s.trim().parse::<i64>().ok()) {
        sqlx::query("UPDATE ventas_canalventa SET metodo_pago_default_id = ? WHERE id = ?")
            .bind(metodo_id)
            .bind(canal_id)
            .execute(&st.pool)
            .await?;
        st.cache.invalidate(&[cache::CacheTag::Configuracion]);
        return Ok(Json(serde_json::json!({ "ok": true, "msg": "Método por defecto actualizado" })));
    }
    Ok(Json(serde_json::json!({ "ok": false, "msg": "Sin cambios para aplicar" })))
}

async fn api_ajustes_canales_esquema_post(
    State(st): State<AppState>,
    req: Request,
) -> Result<Json<serde_json::Value>, ApiError> {
    let fields = parity_routes::extract_fields_any(req).await;
    let ajuste = fields
        .get("ajuste")
        .and_then(|s| koux_core::parse_ars_decimal(s))
        .unwrap_or(Decimal::ZERO);

    if let Some(pk) = fields.get("pk").and_then(|s| s.trim().parse::<i64>().ok()).filter(|&v| v > 0) {
        sqlx::query("UPDATE ventas_esquemapreciocanal SET ajuste = ?, is_deleted = 0 WHERE id = ?")
            .bind(ajuste)
            .bind(pk)
            .execute(&st.pool)
            .await?;
        st.cache.invalidate(&[cache::CacheTag::Configuracion, cache::CacheTag::Precios]);
        return Ok(Json(serde_json::json!({ "ok": true, "pk": pk, "ajuste": ajuste.to_string(), "msg": "Esquema actualizado" })));
    }

    let canal_id = fields.get("canal_id").and_then(|s| s.trim().parse::<i64>().ok());
    let metodo_id = fields.get("metodo_id").and_then(|s| s.trim().parse::<i64>().ok());
    if let (Some(cid), Some(mid)) = (canal_id, metodo_id) {
        let existing: Option<i64> = sqlx::query_scalar(
            "SELECT id FROM ventas_esquemapreciocanal WHERE canal_id = ? AND metodo_pago_id = ? LIMIT 1",
        )
        .bind(cid)
        .bind(mid)
        .fetch_optional(&st.pool)
        .await?;
        let pk = if let Some(eid) = existing {
            sqlx::query("UPDATE ventas_esquemapreciocanal SET ajuste = ?, is_deleted = 0 WHERE id = ?")
                .bind(ajuste)
                .bind(eid)
                .execute(&st.pool)
                .await?;
            eid
        } else {
            let res = sqlx::query(
                "INSERT INTO ventas_esquemapreciocanal (canal_id, metodo_pago_id, porcentaje, ajuste, is_deleted) \
                 VALUES (?, ?, 0, ?, 0)",
            )
            .bind(cid)
            .bind(mid)
            .bind(ajuste)
            .execute(&st.pool)
            .await?;
            res.last_insert_id() as i64
        };
        st.cache.invalidate(&[cache::CacheTag::Configuracion, cache::CacheTag::Precios]);
        return Ok(Json(serde_json::json!({ "ok": true, "pk": pk, "ajuste": ajuste.to_string(), "msg": "Esquema guardado" })));
    }

    Ok(Json(serde_json::json!({ "ok": false, "msg": "Parámetros insuficientes" })))
}

async fn api_ajustes_canales_esquema_anular_post(
    State(st): State<AppState>,
    req: Request,
) -> Result<Json<serde_json::Value>, ApiError> {
    let fields = parity_routes::extract_fields_any(req).await;
    let Some(pk) = fields
        .get("pk")
        .or_else(|| fields.get("esquema_id"))
        .and_then(|s| s.trim().parse::<i64>().ok())
    else {
        return Ok(Json(serde_json::json!({ "ok": false, "msg": "pk inválido" })));
    };
    sqlx::query("UPDATE ventas_esquemapreciocanal SET is_deleted = 1 WHERE id = ?")
        .bind(pk)
        .execute(&st.pool)
        .await?;
    st.cache.invalidate(&[cache::CacheTag::Configuracion, cache::CacheTag::Precios]);
    Ok(Json(serde_json::json!({ "ok": true, "msg": "Esquema anulado" })))
}

async fn ui_proveedor_detail(
    State(st): State<AppState>,
    axum::Extension(sess): axum::Extension<AuthSession>,
    axum::extract::Path(id): axum::extract::Path<i64>,
) -> Result<Html<String>, ApiError> {
    use sqlx::Row;
    let rep = koux_db::prod_proveedores_cuenta_corriente(&st.pool, None).await?;
    let p_summary = rep.proveedores.into_iter().find(|p| p.proveedor_id == id);
    let prov_row = sqlx::query(
        "SELECT id, nombre, COALESCE(telefono, '') AS telefono, COALESCE(email, '') AS email, \
                COALESCE(CAST(direccion AS CHAR), '') AS direccion, COALESCE(CAST(notas AS CHAR), '') AS notas, \
                COALESCE(moneda_cuenta, 'ARS') AS moneda_cuenta \
         FROM produccion_proveedor WHERE id = ? AND is_deleted = 0 LIMIT 1",
    )
    .bind(id)
    .fetch_optional(&st.pool)
    .await?
    .ok_or_else(|| ApiError(anyhow::anyhow!("Proveedor #{id} no encontrado")))?;

    let mon_cuenta: String = prov_row.get("moneda_cuenta");
    let proveedor = serde_json::json!({
        "pk": prov_row.get::<i64, _>("id"),
        "nombre": prov_row.get::<String, _>("nombre"),
        "telefono": prov_row.get::<String, _>("telefono"),
        "email": prov_row.get::<String, _>("email"),
        "direccion": prov_row.get::<String, _>("direccion"),
        "notas": prov_row.get::<String, _>("notas"),
        "moneda_cuenta": mon_cuenta,
        "moneda_simbolo": moneda_sym(&mon_cuenta),
    });

    let total_comprado = p_summary.as_ref().map(|p| p.total_comprado).unwrap_or(Decimal::ZERO);
    let total_pagado = p_summary.as_ref().map(|p| p.total_pagado).unwrap_or(Decimal::ZERO);
    let saldo_deudor = p_summary.as_ref().map(|p| p.saldo_pendiente).unwrap_or(Decimal::ZERO);
    let saldo_a_favor = (-saldo_deudor).max(Decimal::ZERO);

    let (ins_rows, comp_rows, pag_rows, mp_rows) = tokio::try_join!(
        sqlx::query(
            "SELECT i.id, i.nombre, i.unidad_medida, i.moneda, i.costo_unitario, i.stock_minimo, \
                    COALESCE((SELECT SUM(CASE WHEN m.tipo = 'ENTRADA' THEN m.cantidad ELSE -m.cantidad END) \
                              FROM produccion_movimientoinsumo m WHERE m.insumo_id = i.id), 0) AS stock_actual \
             FROM produccion_insumo i WHERE i.proveedor_id = ? AND i.is_deleted = 0 ORDER BY i.nombre ASC",
        )
        .bind(id)
        .fetch_all(&st.pool),
        sqlx::query(
            "SELECT c.id, DATE_FORMAT(DATE_SUB(c.fecha, INTERVAL 3 HOUR), '%d/%m/%Y %H:%i') AS fecha, \
                    COALESCE(CAST(c.notas AS CHAR), '') AS notas, \
                    COALESCE((SELECT SUM(d.cantidad * d.precio_unitario) FROM produccion_detallecompra d WHERE d.compra_id = c.id), 0) AS total \
             FROM produccion_compraproveedor c WHERE c.proveedor_id = ? ORDER BY c.id DESC LIMIT 50",
        )
        .bind(id)
        .fetch_all(&st.pool),
        sqlx::query(
            "SELECT pg.id, DATE_FORMAT(DATE_SUB(pg.fecha, INTERVAL 3 HOUR), '%d/%m/%y %H:%i') AS fecha, \
                    pg.monto, COALESCE(pg.moneda, 'ARS') AS moneda, pg.tipo_cambio, \
                    COALESCE(CAST(pg.notas AS CHAR), '') AS notas, mp.nombre AS mp_nombre \
             FROM produccion_pagoproveedor pg \
             LEFT JOIN ventas_metodopago mp ON mp.id = pg.metodo_pago_id \
             WHERE pg.proveedor_id = ? ORDER BY pg.id DESC LIMIT 50",
        )
        .bind(id)
        .fetch_all(&st.pool),
        sqlx::query("SELECT id, nombre FROM ventas_metodopago WHERE activo = 1 ORDER BY nombre ASC")
            .fetch_all(&st.pool),
    )?;

    let insumos: Vec<serde_json::Value> = ins_rows
        .iter()
        .map(|r| {
            let um: String = r.get("unidad_medida");
            let mon: String = r.get("moneda");
            let sa: Decimal = r.get("stock_actual");
            let sm: Decimal = r.get("stock_minimo");
            serde_json::json!({
                "pk": r.get::<i64, _>("id"),
                "nombre": r.get::<String, _>("nombre"),
                "get_unidad_medida_display": unidad_medida_label(&um),
                "moneda_simbolo": moneda_sym(&mon),
                "costo_unitario": r.get::<Decimal, _>("costo_unitario").round().to_string(),
                "stock_actual": sa.round().to_string(),
                "stock_minimo": sm.round().to_string(),
                "stock_bajo": sa <= sm && sm > Decimal::ZERO,
            })
        })
        .collect();

    let mut compras: Vec<serde_json::Value> = Vec::with_capacity(comp_rows.len());
    for r in &comp_rows {
        let cid: i64 = r.get("id");
        let item_rows = sqlx::query(
            "SELECT d.cantidad, d.precio_unitario, d.moneda, i.nombre, i.unidad_medida \
             FROM produccion_detallecompra d JOIN produccion_insumo i ON i.id = d.insumo_id \
             WHERE d.compra_id = ?",
        )
        .bind(cid)
        .fetch_all(&st.pool)
        .await
        .unwrap_or_default();
        let items_json: Vec<serde_json::Value> = item_rows
            .iter()
            .map(|ir| {
                let cant: Decimal = ir.get("cantidad");
                let pu: Decimal = ir.get("precio_unitario");
                let mon: String = ir.get("moneda");
                let um: String = ir.get("unidad_medida");
                serde_json::json!({
                    "cantidad": cant.round_dp(2).to_string(),
                    "precio_unitario": pu.round().to_string(),
                    "subtotal": (cant * pu).round().to_string(),
                    "moneda": mon,
                    "moneda_simbolo": moneda_sym(&mon),
                    "insumo": {
                        "nombre": ir.get::<String, _>("nombre"),
                        "get_unidad_medida_display": unidad_medida_label(&um),
                    },
                })
            })
            .collect();
        let tot_c: Decimal = r.get("total");
        compras.push(serde_json::json!({
            "pk": cid,
            "fecha": r.get::<Option<String>, _>("fecha").unwrap_or_default(),
            "notas": r.get::<String, _>("notas"),
            "total": tot_c.round().to_string(),
            "saldo_al_momento": saldo_deudor.round().to_string().parse::<f64>().unwrap_or(0.0),
            "items": items_json,
            "pagos_asociados": Vec::<serde_json::Value>::new(),
            "imagenes_comprobante": Vec::<serde_json::Value>::new(),
        }));
    }

    let pagos: Vec<serde_json::Value> = pag_rows
        .iter()
        .map(|r| {
            let mon: String = r.get("moneda");
            let mp_nom: Option<String> = r.get("mp_nombre");
            let tc: Option<Decimal> = r.get("tipo_cambio");
            serde_json::json!({
                "pk": r.get::<i64, _>("id"),
                "fecha": r.get::<Option<String>, _>("fecha").unwrap_or_default(),
                "monto": r.get::<Decimal, _>("monto").round().to_string(),
                "moneda": mon,
                "moneda_simbolo": moneda_sym(&mon),
                "tipo_cambio": tc.map(|v| v.round().to_string()),
                "notas": r.get::<String, _>("notas"),
                "metodo_pago": mp_nom.map(|n| serde_json::json!({ "nombre": n })),
            })
        })
        .collect();

    let metodos_pago: Vec<serde_json::Value> = mp_rows
        .iter()
        .map(|r| serde_json::json!({ "pk": r.get::<i64, _>("id"), "nombre": r.get::<String, _>("nombre") }))
        .collect();

    let tmpl = st.tpl.get_template("produccion/proveedor_detail.html").map_err(anyhow::Error::from)?;
    let html = tmpl.render(minijinja::context!(
        app_name => "Koux Flexible",
        username => sess.username,
        proveedor => proveedor,
        total_comprado => total_comprado.round().to_string(),
        total_compras => compras.len(),
        total_pagado => total_pagado.round().to_string(),
        saldo_deudor => saldo_deudor.round().to_string().parse::<f64>().unwrap_or(0.0),
        saldo_a_favor => saldo_a_favor.round().to_string(),
        metodos_pago => metodos_pago,
        insumos => insumos,
        compras => compras,
        pagos => pagos,
    )).map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

#[derive(Deserialize)]
struct CompraProveedorForm {
    insumo_id: i64,
    cantidad: Decimal,
    precio_unitario: Decimal,
    moneda: String,
    notas: Option<String>,
}

async fn ui_proveedor_compra_post(
    State(st): State<AppState>,
    axum::Extension(sess): axum::Extension<AuthSession>,
    axum::extract::Path(id): axum::extract::Path<i64>,
    axum::Form(f): axum::Form<CompraProveedorForm>,
) -> Result<axum::response::Response, ApiError> {
    let tc: Option<Decimal> = sqlx::query_scalar("SELECT dolar_oficial FROM produccion_tipocambio ORDER BY fecha DESC, id DESC LIMIT 1")
        .fetch_optional(&st.pool)
        .await?;
    let res = sqlx::query(
        "INSERT INTO produccion_compraproveedor (proveedor_id, fecha, notas, tipo_cambio, registrado_por_id) VALUES (?, NOW(6), ?, ?, ?)",
    )
    .bind(id)
    .bind(f.notas.unwrap_or_default())
    .bind(tc)
    .bind(sess.user_id)
    .execute(&st.pool)
    .await?;
    let compra_id = res.last_insert_id() as i64;
    sqlx::query(
        "INSERT INTO produccion_detallecompra (compra_id, insumo_id, cantidad, precio_unitario, moneda) VALUES (?, ?, ?, ?, ?)",
    )
    .bind(compra_id)
    .bind(f.insumo_id)
    .bind(f.cantidad)
    .bind(f.precio_unitario)
    .bind(f.moneda.trim())
    .execute(&st.pool)
    .await?;
    sqlx::query(
        "INSERT INTO produccion_movimientoinsumo (insumo_id, tipo, cantidad, fecha, notas, registrado_por_id) VALUES (?, 'ENTRADA', ?, NOW(6), ?, ?)",
    )
    .bind(f.insumo_id)
    .bind(f.cantidad)
    .bind(format!("Compra #{compra_id}"))
    .bind(sess.user_id)
    .execute(&st.pool)
    .await?;
    Ok((
        [(axum::http::header::HeaderName::from_static("hx-refresh"), "true")],
        Html(format!("<span class=\"text-emerald-600 font-semibold\">Compra #{compra_id} registrada (+stock).</span>")),
    ).into_response())
}

async fn ui_proveedor_compra_anular_post(
    State(st): State<AppState>,
    axum::extract::Path(cid): axum::extract::Path<i64>,
) -> Result<axum::response::Response, ApiError> {
    sqlx::query("DELETE FROM produccion_detallecompra WHERE compra_id = ?").bind(cid).execute(&st.pool).await?;
    sqlx::query("DELETE FROM produccion_compraproveedor WHERE id = ?").bind(cid).execute(&st.pool).await?;
    Ok((
        [(axum::http::header::HeaderName::from_static("hx-refresh"), "true")],
        Html(format!("<span class=\"text-amber-600\">Compra #{cid} anulada.</span>")),
    ).into_response())
}

async fn ui_proveedor_pago_eliminar_post(
    State(st): State<AppState>,
    axum::extract::Path(pid): axum::extract::Path<i64>,
) -> Result<axum::response::Response, ApiError> {
    sqlx::query("DELETE FROM produccion_pagoproveedor WHERE id = ?").bind(pid).execute(&st.pool).await?;
    Ok((
        [(axum::http::header::HeaderName::from_static("hx-refresh"), "true")],
        Html(format!("<span class=\"text-amber-600\">Pago #{pid} eliminado.</span>")),
    ).into_response())
}

async fn ui_insumos(
    State(st): State<AppState>,
    axum::Extension(sess): axum::Extension<AuthSession>,
    Query(params): Query<std::collections::HashMap<String, String>>,
) -> Result<Html<String>, ApiError> {
    use sqlx::Row;
    let q = params.get("q").map(|s| s.trim()).unwrap_or("").to_string();
    let like = format!("%{q}%");
    let dolar: Decimal = sqlx::query_scalar(
        "SELECT dolar_oficial FROM produccion_tipocambio ORDER BY fecha DESC, id DESC LIMIT 1",
    )
    .fetch_optional(&st.pool)
    .await?
    .unwrap_or(Decimal::from(1000));
    let rows = sqlx::query(
        "SELECT i.id, i.nombre, COALESCE(CAST(i.descripcion AS CHAR), '') AS descripcion, \
                i.unidad_medida, i.moneda, i.costo_unitario, p.nombre AS proveedor \
         FROM produccion_insumo i \
         LEFT JOIN produccion_proveedor p ON p.id = i.proveedor_id \
         WHERE i.is_deleted = 0 AND (? = '' OR i.nombre LIKE ? OR COALESCE(i.descripcion, '') LIKE ? OR COALESCE(p.nombre, '') LIKE ?) \
         ORDER BY i.nombre ASC LIMIT 250",
    )
    .bind(&q)
    .bind(&like)
    .bind(&like)
    .bind(&like)
    .fetch_all(&st.pool)
    .await?;
    let insumos: Vec<serde_json::Value> = rows.iter().map(|r| {
        let um: String = r.get("unidad_medida");
        let mon: String = r.get("moneda");
        let cu: Decimal = r.get("costo_unitario");
        let c_ars = if mon == "USD" { cu * dolar } else { cu };
        let p_nom: Option<String> = r.get("proveedor");
        serde_json::json!({
            "pk": r.get::<i64, _>("id"),
            "nombre": r.get::<String, _>("nombre"),
            "descripcion": r.get::<String, _>("descripcion"),
            "unidad_medida": um,
            "get_unidad_medida_display": unidad_medida_label(&um),
            "moneda": mon,
            "costo_unitario": cu.round().to_string(),
            "costo_ars": c_ars.round().to_string(),
            "proveedor": p_nom.map(|n| serde_json::json!({ "nombre": n })),
        })
    }).collect();
    let tmpl = st.tpl.get_template("produccion/insumos.html").map_err(anyhow::Error::from)?;
    let html = tmpl.render(minijinja::context!(
        app_name => "Koux Flexible",
        username => sess.username,
        q => q,
        insumos => insumos,
    )).map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

#[derive(Deserialize)]
struct CrearInsumoForm {
    nombre: String,
    unidad_medida: String,
    moneda: String,
    costo_unitario: Decimal,
    stock_minimo: Option<Decimal>,
}

async fn ui_insumos_crear_post(
    State(st): State<AppState>,
    axum::Form(f): axum::Form<CrearInsumoForm>,
) -> Result<axum::response::Response, ApiError> {
    let nom = f.nombre.trim();
    if nom.is_empty() {
        return Ok(Html("<span class=\"text-rose-600\">Nombre requerido</span>".to_string()).into_response());
    }
    sqlx::query(
        "INSERT INTO produccion_insumo (is_deleted, nombre, descripcion, unidad_medida, moneda, costo_unitario, stock_minimo, proveedor_id) \
         VALUES (0, ?, '', ?, ?, ?, ?, NULL)",
    )
    .bind(nom)
    .bind(f.unidad_medida.trim())
    .bind(f.moneda.trim())
    .bind(f.costo_unitario)
    .bind(f.stock_minimo.unwrap_or(Decimal::ZERO))
    .execute(&st.pool)
    .await?;
    Ok((
        [(axum::http::header::HeaderName::from_static("hx-refresh"), "true")],
        Html(format!("<span class=\"text-emerald-600 font-semibold\">Insumo '{nom}' creado.</span>")),
    ).into_response())
}

#[derive(Deserialize)]
struct InsumoPrecioForm {
    costo_unitario: Decimal,
}

async fn ui_importaciones_ml_bulk_post(
    State(st): State<AppState>,
    axum::Form(form): axum::Form<Vec<(String, String)>>,
) -> Result<axum::response::Redirect, ApiError> {
    for (k, v) in form {
        if k == "order_ids" {
            let oid = v.trim();
            if !oid.is_empty() {
                let exists = sqlx::query_scalar::<_, i64>(
                    "SELECT COUNT(*) FROM ventas_pedidoexternoignorado WHERE source = 'mercadolibre' AND external_id = ?",
                )
                .bind(oid)
                .fetch_one(&st.pool)
                .await?;
                if exists == 0 {
                    sqlx::query(
                        "INSERT INTO ventas_pedidoexternoignorado (source, external_id, created_at) VALUES ('mercadolibre', ?, NOW(6))",
                    )
                    .bind(oid)
                    .execute(&st.pool)
                    .await?;
                }
            }
        }
    }
    Ok(axum::response::Redirect::to("/importaciones/mercadolibre"))
}

async fn ui_importaciones_woo_bulk_post(
    State(st): State<AppState>,
    axum::Form(form): axum::Form<Vec<(String, String)>>,
) -> Result<axum::response::Redirect, ApiError> {
    for (k, v) in form {
        if k == "order_ids" {
            let oid = v.trim();
            if !oid.is_empty() {
                let exists = sqlx::query_scalar::<_, i64>(
                    "SELECT COUNT(*) FROM ventas_pedidoexternoignorado WHERE source = 'woocommerce' AND external_id = ?",
                )
                .bind(oid)
                .fetch_one(&st.pool)
                .await?;
                if exists == 0 {
                    sqlx::query(
                        "INSERT INTO ventas_pedidoexternoignorado (source, external_id, created_at) VALUES ('woocommerce', ?, NOW(6))",
                    )
                    .bind(oid)
                    .execute(&st.pool)
                    .await?;
                }
            }
        }
    }
    Ok(axum::response::Redirect::to("/importaciones/woocommerce"))
}

async fn ui_unidad_nueva_get(State(st): State<AppState>) -> Result<Html<String>, ApiError> {
    use sqlx::Row;
    let rows = sqlx::query(
        "SELECT id, nombre, talle, color FROM produccion_modelo WHERE is_deleted = 0 ORDER BY nombre ASC, talle ASC, color ASC",
    )
    .fetch_all(&st.pool)
    .await?;
    let modelos: Vec<serde_json::Value> = rows
        .iter()
        .map(|r| {
            serde_json::json!({
                "id": r.get::<i64, _>("id"),
                "nombre": r.get::<String, _>("nombre"),
                "talle": r.get::<String, _>("talle"),
                "color": r.get::<String, _>("color"),
            })
        })
        .collect();
    let tmpl = st.tpl.get_template("produccion/unidad_form.html").map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            titulo => "Nueva Unidad",
            is_edit => false,
            modelos => modelos,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

#[derive(Deserialize)]
struct UnidadNuevaForm {
    modelo: i64,
    estado_produccion: String,
}

async fn ui_unidad_nueva_post(
    State(st): State<AppState>,
    axum::Form(f): axum::Form<UnidadNuevaForm>,
) -> Result<axum::response::Redirect, ApiError> {
    let est = f.estado_produccion.trim();
    sqlx::query(
        "INSERT INTO produccion_unidadfisica (is_deleted, modelo_id, estado_produccion, costo_corte_real, costo_confeccion_real, notas_produccion, fecha_creacion, fecha_actualizacion, es_arreglo, es_personalizada, pagado_corte, pagado_confeccion) \
         VALUES (0, ?, ?, 0, 0, '', NOW(6), NOW(6), 0, 0, 0, 0)",
    )
    .bind(f.modelo)
    .bind(est)
    .execute(&st.pool)
    .await?;
    Ok(axum::response::Redirect::to("/stock/unidades"))
}

async fn ui_unidad_editar_get(
    State(st): State<AppState>,
    axum::extract::Path(id): axum::extract::Path<i64>,
) -> Result<Html<String>, ApiError> {
    use sqlx::Row;
    let row = sqlx::query(
        "SELECT u.id, u.estado_produccion, u.taller_corte_id, u.taller_confeccion_id, \
                COALESCE(u.costo_corte_real, 0) AS costo_corte_real, \
                COALESCE(u.costo_confeccion_real, 0) AS costo_confeccion_real, \
                COALESCE(CAST(u.notas_produccion AS CHAR), '') AS notas_produccion, \
                m.nombre, m.talle, m.color \
         FROM produccion_unidadfisica u \
         LEFT JOIN produccion_modelo m ON m.id = u.modelo_id \
         WHERE u.id = ? AND u.is_deleted = 0",
    )
    .bind(id)
    .fetch_optional(&st.pool)
    .await?
    .ok_or_else(|| ApiError(anyhow::anyhow!("Unidad #{} no encontrada", id)))?;

    let talleres_rows = sqlx::query(
        "SELECT id, nombre, tipo FROM produccion_taller WHERE is_deleted = 0 ORDER BY nombre ASC",
    )
    .fetch_all(&st.pool)
    .await?;
    let mut talleres_corte = Vec::new();
    let mut talleres_confeccion = Vec::new();
    for tr in talleres_rows {
        let tid: i64 = tr.get("id");
        let tnom: String = tr.get("nombre");
        let ttipo: String = tr.get("tipo");
        let obj = serde_json::json!({ "id": tid, "nombre": tnom });
        if ttipo == "CORTE" || ttipo == "AMBOS" {
            talleres_corte.push(obj.clone());
        }
        if ttipo == "CONFECCION" || ttipo == "AMBOS" {
            talleres_confeccion.push(obj);
        }
    }

    let m_nom: Option<String> = row.get("nombre");
    let m_tal: Option<String> = row.get("talle");
    let m_col: Option<String> = row.get("color");
    let modelo_label = match (m_nom, m_tal, m_col) {
        (Some(n), Some(t), Some(c)) => format!("{} · {} · {}", n, t, c),
        _ => "Personalizada".to_string(),
    };

    let tmpl = st.tpl.get_template("produccion/unidad_form.html").map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            titulo => format!("Editar Unidad #{}", id),
            is_edit => true,
            talleres_corte => talleres_corte,
            talleres_confeccion => talleres_confeccion,
            unidad => minijinja::context!(
                id => id,
                modelo_label => modelo_label,
                estado => row.get::<String, _>("estado_produccion"),
                taller_corte_id => row.get::<Option<i64>, _>("taller_corte_id"),
                taller_confeccion_id => row.get::<Option<i64>, _>("taller_confeccion_id"),
                costo_corte_real => format!("{:.2}", row.get::<Decimal, _>("costo_corte_real")),
                costo_confeccion_real => format!("{:.2}", row.get::<Decimal, _>("costo_confeccion_real")),
                notas_produccion => row.get::<String, _>("notas_produccion"),
            ),
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

#[derive(Deserialize)]
struct UnidadEditarForm {
    estado_produccion: String,
    taller_corte: Option<String>,
    taller_confeccion: Option<String>,
    costo_corte_real: Option<Decimal>,
    costo_confeccion_real: Option<Decimal>,
    notas_produccion: Option<String>,
}

async fn ui_unidad_editar_post(
    State(st): State<AppState>,
    axum::extract::Path(id): axum::extract::Path<i64>,
    axum::Form(f): axum::Form<UnidadEditarForm>,
) -> Result<axum::response::Redirect, ApiError> {
    let tc_id = f.taller_corte.as_deref().and_then(|s| s.trim().parse::<i64>().ok());
    let tf_id = f.taller_confeccion.as_deref().and_then(|s| s.trim().parse::<i64>().ok());
    let cc = f.costo_corte_real.unwrap_or(Decimal::ZERO);
    let cf = f.costo_confeccion_real.unwrap_or(Decimal::ZERO);
    let notas = f.notas_produccion.as_deref().unwrap_or("").trim();
    sqlx::query(
        "UPDATE produccion_unidadfisica SET estado_produccion = ?, taller_corte_id = ?, taller_confeccion_id = ?, costo_corte_real = ?, costo_confeccion_real = ?, notas_produccion = ?, fecha_actualizacion = NOW(6) WHERE id = ? AND is_deleted = 0",
    )
    .bind(f.estado_produccion.trim())
    .bind(tc_id)
    .bind(tf_id)
    .bind(cc)
    .bind(cf)
    .bind(notas)
    .bind(id)
    .execute(&st.pool)
    .await?;
    Ok(axum::response::Redirect::to("/stock/unidades"))
}

async fn ui_enviar_a_corte_get(State(st): State<AppState>) -> Result<Html<String>, ApiError> {
    use sqlx::Row;
    let talleres_rows = sqlx::query(
        "SELECT id, nombre FROM produccion_taller WHERE is_deleted = 0 AND tipo IN ('CORTE', 'AMBOS') ORDER BY nombre ASC",
    )
    .fetch_all(&st.pool)
    .await?;
    let talleres_corte: Vec<serde_json::Value> = talleres_rows
        .iter()
        .map(|r| serde_json::json!({ "pk": r.get::<i64, _>("id"), "nombre": r.get::<String, _>("nombre") }))
        .collect();

    let model_rows = sqlx::query(
        "SELECT nombre, color, CAST(MIN(precio_lista) AS CHAR) AS precio_lista, \
                MAX(NULLIF(imagen_produccion, '')) AS img_prod, MAX(NULLIF(imagen, '')) AS img \
         FROM produccion_modelo WHERE is_deleted = 0 \
         GROUP BY nombre, color ORDER BY nombre ASC, color ASC",
    )
    .fetch_all(&st.pool)
    .await?;
    let grupos: Vec<serde_json::Value> = model_rows
        .iter()
        .map(|r| {
            let nombre: String = r.get("nombre");
            let color: String = r.get("color");
            let img_prod: Option<String> = r.get("img_prod");
            let img: Option<String> = r.get("img");
            let img_path = img_prod.or(img).map(|p| format!("/media/{}", p.trim_start_matches('/')));
            serde_json::json!({
                "key": format!("{}__{}", nombre, color),
                "nombre": nombre,
                "color": color,
                "precio_lista": r.get::<String, _>("precio_lista"),
                "imagen_url": img_path,
            })
        })
        .collect();

    let talles_standard = vec!["XXS", "XS", "S", "M", "L", "XL", "XXL", "XXXL"];
    let tmpl = st.tpl.get_template("produccion/enviar_a_corte.html").map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            talleres_corte => talleres_corte,
            grupos => grupos,
            talles_standard => talles_standard,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

async fn ui_enviar_a_corte_post(
    State(st): State<AppState>,
    axum::Form(form): axum::Form<Vec<(String, String)>>,
) -> Result<axum::response::Redirect, ApiError> {
    let mut taller_id: Option<i64> = None;
    let mut costo = Decimal::ZERO;
    let mut selecciones: std::collections::HashMap<String, Vec<String>> = std::collections::HashMap::new();
    let mut cantidades: std::collections::HashMap<String, i64> = std::collections::HashMap::new();

    for (k, v) in form {
        if k == "taller_corte" {
            taller_id = v.trim().parse::<i64>().ok();
        } else if k == "costo_corte" {
            costo = v.trim().replace(',', ".").parse::<Decimal>().unwrap_or(Decimal::ZERO);
        } else if let Some(rest) = k.strip_prefix("talles_") {
            selecciones.entry(rest.to_string()).or_default().push(v);
        } else if let Some(rest) = k.strip_prefix("cant_") {
            if let Ok(c) = v.trim().parse::<i64>() {
                cantidades.insert(rest.to_string(), c.max(1));
            }
        }
    }

    for (combo_key, talles) in selecciones {
        let Some((nombre, color)) = combo_key.split_once("__") else { continue };
        let ref_row = sqlx::query_as::<_, (Decimal, String)>(
            "SELECT precio_lista, COALESCE(genero, 'UNISEX') FROM produccion_modelo WHERE nombre = ? AND color = ? AND is_deleted = 0 LIMIT 1",
        )
        .bind(nombre)
        .bind(color)
        .fetch_optional(&st.pool)
        .await?;
        let Some((precio_lista, genero)) = ref_row else { continue };

        for talle in talles {
            let cant_key = format!("{}__{}", combo_key, talle);
            let cant = cantidades.get(&cant_key).copied().unwrap_or(1);
            let modelo_id: i64 = match sqlx::query_scalar::<_, i64>(
                "SELECT id FROM produccion_modelo WHERE nombre = ? AND talle = ? AND color = ? AND is_deleted = 0 LIMIT 1",
            )
            .bind(nombre)
            .bind(&talle)
            .bind(color)
            .fetch_optional(&st.pool)
            .await?
            {
                Some(id) => id,
                None => {
                    let res = sqlx::query(
                        "INSERT INTO produccion_modelo (is_deleted, nombre, talle, color, genero, precio_lista, woocommerce_sku) \
                         VALUES (0, ?, ?, ?, ?, ?, '')",
                    )
                    .bind(nombre)
                    .bind(&talle)
                    .bind(color)
                    .bind(&genero)
                    .bind(precio_lista)
                    .execute(&st.pool)
                    .await?;
                    res.last_insert_id() as i64
                }
            };

            for _ in 0..cant {
                sqlx::query(
                    "INSERT INTO produccion_unidadfisica (is_deleted, modelo_id, estado_produccion, taller_corte_id, costo_corte_real, costo_confeccion_real, notas_produccion, fecha_corte, fecha_creacion, fecha_actualizacion, es_arreglo, es_personalizada, pagado_corte, pagado_confeccion) \
                     VALUES (0, ?, 'CORTE', ?, ?, 0, '', NOW(6), NOW(6), NOW(6), 0, 0, 0, 0)",
                )
                .bind(modelo_id)
                .bind(taller_id)
                .bind(costo)
                .execute(&st.pool)
                .await?;
            }
        }
    }
    Ok(axum::response::Redirect::to("/talleres"))
}

async fn ui_enviar_a_confeccion_get(State(st): State<AppState>) -> Result<Html<String>, ApiError> {
    use sqlx::Row;
    let talleres_rows = sqlx::query(
        "SELECT id, nombre FROM produccion_taller WHERE is_deleted = 0 AND tipo IN ('CONFECCION', 'AMBOS') ORDER BY nombre ASC",
    )
    .fetch_all(&st.pool)
    .await?;
    let talleres_confeccion: Vec<serde_json::Value> = talleres_rows
        .iter()
        .map(|r| serde_json::json!({ "pk": r.get::<i64, _>("id"), "nombre": r.get::<String, _>("nombre") }))
        .collect();

    let unit_rows = sqlx::query(
        "SELECT u.id, u.estado_produccion, m.nombre, m.talle, m.color, tc.nombre AS taller_corte \
         FROM produccion_unidadfisica u \
         JOIN produccion_modelo m ON m.id = u.modelo_id \
         LEFT JOIN produccion_taller tc ON tc.id = u.taller_corte_id \
         WHERE u.is_deleted = 0 AND u.estado_produccion IN ('CORTE', 'CORTE_LISTO') \
         ORDER BY m.nombre ASC, m.talle ASC, u.id ASC",
    )
    .fetch_all(&st.pool)
    .await?;

    let total_en_corte = unit_rows.len();
    let mut by_nombre: std::collections::BTreeMap<String, Vec<serde_json::Value>> = std::collections::BTreeMap::new();
    for r in unit_rows {
        let nombre: String = r.get("nombre");
        by_nombre.entry(nombre).or_default().push(serde_json::json!({
            "id": r.get::<i64, _>("id"),
            "estado": r.get::<String, _>("estado_produccion"),
            "talle": r.get::<String, _>("talle"),
            "color": r.get::<String, _>("color"),
            "taller_corte": r.get::<Option<String>, _>("taller_corte"),
        }));
    }

    let grupos: Vec<serde_json::Value> = by_nombre
        .into_iter()
        .map(|(nombre, variantes)| {
            let slug = nombre.to_lowercase().replace(' ', "-");
            serde_json::json!({
                "nombre": nombre,
                "slug": slug,
                "variantes": variantes,
            })
        })
        .collect();

    let tmpl = st.tpl.get_template("produccion/enviar_a_confeccion.html").map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            talleres_confeccion => talleres_confeccion,
            grupos => grupos,
            total_en_corte => total_en_corte,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

async fn ui_enviar_a_confeccion_post(
    State(st): State<AppState>,
    axum::Form(form): axum::Form<Vec<(String, String)>>,
) -> Result<axum::response::Redirect, ApiError> {
    let mut taller_id: Option<i64> = None;
    let mut costo = Decimal::ZERO;
    let mut unit_ids: Vec<i64> = Vec::new();
    for (k, v) in form {
        if k == "taller_confeccion" {
            taller_id = v.trim().parse::<i64>().ok();
        } else if k == "costo_confeccion" {
            costo = v.trim().replace(',', ".").parse::<Decimal>().unwrap_or(Decimal::ZERO);
        } else if k == "unidades" {
            if let Ok(id) = v.trim().parse::<i64>() {
                unit_ids.push(id);
            }
        }
    }
    for uid in unit_ids {
        sqlx::query(
            "UPDATE produccion_unidadfisica SET estado_produccion = 'CONFECCION', taller_confeccion_id = ?, costo_confeccion_real = ?, fecha_confeccion = NOW(6), fecha_actualizacion = NOW(6) WHERE id = ? AND is_deleted = 0",
        )
        .bind(taller_id)
        .bind(costo)
        .bind(uid)
        .execute(&st.pool)
        .await?;
    }
    Ok(axum::response::Redirect::to("/talleres"))
}

#[derive(Deserialize)]
struct InsumoCrudForm {
    nombre: String,
    unidad_medida: String,
    moneda: String,
    costo_unitario: Decimal,
    stock_minimo: Option<Decimal>,
    proveedor: Option<String>,
    descripcion: Option<String>,
}

async fn ui_insumos_nuevo_get(State(st): State<AppState>) -> Result<Html<String>, ApiError> {
    let tmpl = st.tpl.get_template("produccion/insumo_form.html").map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            is_edit => false,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

async fn ui_insumos_nuevo_post(
    State(st): State<AppState>,
    axum::Form(f): axum::Form<InsumoCrudForm>,
) -> Result<axum::response::Response, ApiError> {
    let nom = f.nombre.trim();
    if nom.is_empty() {
        let tmpl = st.tpl.get_template("produccion/insumo_form.html").map_err(anyhow::Error::from)?;
        let html = tmpl
            .render(minijinja::context!(
                app_name => "Koux Flexible",
                username => "Koux",
                is_edit => false,
                error_msg => "El nombre es obligatorio.",
            ))
            .map_err(anyhow::Error::from)?;
        return Ok(Html(html).into_response());
    }
    let desc = f.descripcion.as_deref().unwrap_or("").trim();
    let um = f.unidad_medida.trim();
    let moneda = if f.moneda.trim() == "USD" { "USD" } else { "ARS" };
    let stock_min = f.stock_minimo.unwrap_or(Decimal::ZERO);
    let prov_id: Option<i64> = if let Some(p) = f.proveedor.as_deref().map(str::trim).filter(|s| !s.is_empty()) {
        sqlx::query_scalar::<_, i64>("SELECT id FROM produccion_proveedor WHERE nombre = ? AND is_deleted = 0 LIMIT 1")
            .bind(p)
            .fetch_optional(&st.pool)
            .await?
    } else {
        None
    };
    sqlx::query(
        "INSERT INTO produccion_insumo (is_deleted, nombre, descripcion, unidad_medida, moneda, costo_unitario, stock_minimo, proveedor_id) \
         VALUES (0, ?, ?, ?, ?, ?, ?, ?)",
    )
    .bind(nom)
    .bind(desc)
    .bind(um)
    .bind(moneda)
    .bind(f.costo_unitario)
    .bind(stock_min)
    .bind(prov_id)
    .execute(&st.pool)
    .await?;
    Ok(axum::response::Redirect::to("/insumos").into_response())
}

async fn ui_insumos_editar_get(
    State(st): State<AppState>,
    axum::extract::Path(id): axum::extract::Path<i64>,
) -> Result<Html<String>, ApiError> {
    let row = sqlx::query_as::<_, (i64, String, String, String, String, Decimal, Decimal, Option<String>)>(
        "SELECT i.id, i.nombre, COALESCE(i.descripcion, ''), i.unidad_medida, i.moneda, i.costo_unitario, COALESCE(i.stock_minimo, 0), p.nombre \
         FROM produccion_insumo i \
         LEFT JOIN produccion_proveedor p ON p.id = i.proveedor_id \
         WHERE i.id = ? AND i.is_deleted = 0",
    )
    .bind(id)
    .fetch_optional(&st.pool)
    .await?
    .ok_or_else(|| ApiError(anyhow::anyhow!("Insumo #{} no encontrado", id)))?;

    let tmpl = st.tpl.get_template("produccion/insumo_form.html").map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            is_edit => true,
            insumo => minijinja::context!(
                id => row.0,
                nombre => row.1,
                descripcion => row.2,
                unidad_medida => row.3,
                moneda => row.4,
                costo_unitario => format!("{:.2}", row.5),
                stock_minimo => format!("{:.2}", row.6),
                proveedor => row.7.unwrap_or_default(),
            ),
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

async fn ui_insumos_editar_post(
    State(st): State<AppState>,
    axum::extract::Path(id): axum::extract::Path<i64>,
    axum::Form(f): axum::Form<InsumoCrudForm>,
) -> Result<axum::response::Response, ApiError> {
    let nom = f.nombre.trim();
    if nom.is_empty() {
        return Ok(axum::response::Redirect::to(&format!("/insumos/{}/editar", id)).into_response());
    }
    let desc = f.descripcion.as_deref().unwrap_or("").trim();
    let um = f.unidad_medida.trim();
    let moneda = if f.moneda.trim() == "USD" { "USD" } else { "ARS" };
    let stock_min = f.stock_minimo.unwrap_or(Decimal::ZERO);
    let prov_id: Option<i64> = if let Some(p) = f.proveedor.as_deref().map(str::trim).filter(|s| !s.is_empty()) {
        sqlx::query_scalar::<_, i64>("SELECT id FROM produccion_proveedor WHERE nombre = ? AND is_deleted = 0 LIMIT 1")
            .bind(p)
            .fetch_optional(&st.pool)
            .await?
    } else {
        None
    };
    sqlx::query(
        "UPDATE produccion_insumo SET nombre = ?, descripcion = ?, unidad_medida = ?, moneda = ?, costo_unitario = ?, stock_minimo = ?, proveedor_id = ? WHERE id = ? AND is_deleted = 0",
    )
    .bind(nom)
    .bind(desc)
    .bind(um)
    .bind(moneda)
    .bind(f.costo_unitario)
    .bind(stock_min)
    .bind(prov_id)
    .bind(id)
    .execute(&st.pool)
    .await?;
    Ok(axum::response::Redirect::to("/insumos").into_response())
}

async fn ui_insumos_eliminar_get(
    State(st): State<AppState>,
    axum::extract::Path(id): axum::extract::Path<i64>,
) -> Result<Html<String>, ApiError> {
    let nombre = sqlx::query_scalar::<_, String>(
        "SELECT nombre FROM produccion_insumo WHERE id = ? AND is_deleted = 0",
    )
    .bind(id)
    .fetch_optional(&st.pool)
    .await?
    .ok_or_else(|| ApiError(anyhow::anyhow!("Insumo #{} no encontrado", id)))?;
    let tmpl = st.tpl.get_template("produccion/confirm_delete.html").map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            tipo => "Insumo",
            objeto => nombre,
            cancel_url => "/insumos",
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

async fn ui_insumos_eliminar_post(
    State(st): State<AppState>,
    axum::extract::Path(id): axum::extract::Path<i64>,
) -> Result<axum::response::Redirect, ApiError> {
    sqlx::query("UPDATE produccion_insumo SET is_deleted = 1, deleted_at = NOW(6) WHERE id = ?")
        .bind(id)
        .execute(&st.pool)
        .await?;
    Ok(axum::response::Redirect::to("/insumos"))
}

async fn ui_insumos_precio_post(
    State(st): State<AppState>,
    axum::extract::Path(id): axum::extract::Path<i64>,
    axum::Form(f): axum::Form<InsumoPrecioForm>,
) -> Result<Html<String>, ApiError> {
    sqlx::query("UPDATE produccion_insumo SET costo_unitario = ? WHERE id = ?")
        .bind(f.costo_unitario)
        .bind(id)
        .execute(&st.pool)
        .await?;
    Ok(Html(format!("<span class=\"text-emerald-600 font-semibold\">Insumo #{id} actualizado (${}).</span>", f.costo_unitario)))
}

async fn ui_importaciones_hub(State(st): State<AppState>) -> Result<Html<String>, ApiError> {
    let (ml_pendientes, ml_publicaciones, ml_reclamos, web_pedidos): (i64, i64, i64, i64) = tokio::try_join!(
        sqlx::query_scalar("SELECT COUNT(*) FROM ventas_mlpendingitem WHERE resolved = 0").fetch_one(&st.pool),
        sqlx::query_scalar("SELECT COUNT(*) FROM ventas_modelomercadolibre").fetch_one(&st.pool),
        sqlx::query_scalar("SELECT COUNT(*) FROM ventas_mlorderclaim WHERE status IN ('open', 'opened', 'under_review')").fetch_one(&st.pool),
        sqlx::query_scalar("SELECT COUNT(*) FROM ventas_pedido p JOIN ventas_canalventa c ON c.id = p.canal_id WHERE p.is_deleted = 0 AND LOWER(c.nombre) LIKE '%web%'").fetch_one(&st.pool),
    )?;
    let tmpl = st.tpl.get_template("ventas/importaciones_hub.html").map_err(anyhow::Error::from)?;
    let html = tmpl.render(minijinja::context!(
        app_name => "Koux Flexible",
        username => "Koux",
        ml_pendientes => ml_pendientes,
        ml_publicaciones => ml_publicaciones,
        ml_reclamos => ml_reclamos,
        web_pedidos => web_pedidos,
    )).map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

async fn ui_ventas_canales(State(st): State<AppState>) -> Result<Html<String>, ApiError> {
    use sqlx::Row;
    let c_rows = sqlx::query(
        "SELECT c.id, c.nombre, COALESCE(c.color, '#6366f1') AS color, \
         CAST(COUNT(p.id) AS SIGNED) AS num_pedidos \
         FROM ventas_canalventa c \
         LEFT JOIN ventas_pedido p ON p.canal_id = c.id AND p.is_deleted = 0 \
         WHERE c.is_deleted = 0 \
         GROUP BY c.id, c.nombre, c.color \
         ORDER BY c.nombre ASC",
    )
    .fetch_all(&st.pool)
    .await?;

    let e_rows = sqlx::query(
        "SELECT e.canal_id, mp.nombre AS metodo_nombre, CAST(e.porcentaje AS DOUBLE) AS pct \
         FROM ventas_esquemapreciocanal e \
         JOIN ventas_metodopago mp ON mp.id = e.metodo_pago_id \
         WHERE e.is_deleted = 0 ORDER BY e.id ASC",
    )
    .fetch_all(&st.pool)
    .await?;

    let canales: Vec<serde_json::Value> = c_rows
        .into_iter()
        .map(|r| {
            let cid: i64 = r.get("id");
            let esquemas: Vec<serde_json::Value> = e_rows
                .iter()
                .filter(|er| er.get::<i64, _>("canal_id") == cid)
                .map(|er| {
                    serde_json::json!({
                        "metodo_nombre": er.try_get::<String, _>("metodo_nombre").unwrap_or_default(),
                        "porcentaje": er.try_get::<f64, _>("pct").unwrap_or(0.0),
                    })
                })
                .collect();
            serde_json::json!({
                "pk": cid,
                "nombre": r.try_get::<String, _>("nombre").unwrap_or_default(),
                "color": r.try_get::<String, _>("color").unwrap_or_else(|_| "#6366f1".into()),
                "num_pedidos": r.try_get::<i64, _>("num_pedidos").unwrap_or(0),
                "esquemas_precio": esquemas,
            })
        })
        .collect();

    let tmpl = st.tpl.get_template("ventas/canal_list.html").map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            canales => canales,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

async fn ui_ventas_estados(State(st): State<AppState>) -> Result<Html<String>, ApiError> {
    use sqlx::Row;
    let rows = sqlx::query(
        "SELECT e.id, e.nombre, COALESCE(e.color, '#6366f1') AS color, COALESCE(e.icono, 'fa-tag') AS icono, \
         CAST(COUNT(p.id) AS SIGNED) AS num_pedidos \
         FROM ventas_estadopedido e \
         LEFT JOIN ventas_pedido p ON p.estado_logistico_id = e.id AND p.is_deleted = 0 \
         WHERE e.is_deleted = 0 \
         GROUP BY e.id, e.nombre, e.color, e.icono \
         ORDER BY e.id ASC",
    )
    .fetch_all(&st.pool)
    .await?;

    let estados: Vec<serde_json::Value> = rows
        .into_iter()
        .map(|r| {
            serde_json::json!({
                "pk": r.get::<i64, _>("id"),
                "nombre": r.try_get::<String, _>("nombre").unwrap_or_default(),
                "color": r.try_get::<String, _>("color").unwrap_or_else(|_| "#6366f1".into()),
                "icono": r.try_get::<String, _>("icono").unwrap_or_else(|_| "fa-tag".into()),
                "num_pedidos": r.try_get::<i64, _>("num_pedidos").unwrap_or(0),
            })
        })
        .collect();

    let tmpl = st.tpl.get_template("ventas/estado_list.html").map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            estados => estados,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

async fn ui_ventas_costos_envio_get(State(st): State<AppState>) -> Result<Html<String>, ApiError> {
    use sqlx::Row;
    let rows = sqlx::query(
        "SELECT tramo, CAST(COALESCE(costo_estandar, 0) AS DOUBLE) AS costo FROM ventas_costotramoenvio",
    )
    .fetch_all(&st.pool)
    .await
    .unwrap_or_default();
    let mut map: std::collections::HashMap<String, i64> = std::collections::HashMap::new();
    for r in rows {
        let k: String = r.try_get("tramo").unwrap_or_default();
        let c: f64 = r.try_get("costo").unwrap_or(0.0);
        map.insert(k, c.round() as i64);
    }
    let tramos = vec![
        serde_json::json!({ "key": "ENVIO_INICIAL", "label": "Envío Inicial", "costo": map.get("ENVIO_INICIAL").copied().unwrap_or(0) }),
        serde_json::json!({ "key": "DEVOLUCION", "label": "Devolución al Local", "costo": map.get("DEVOLUCION").copied().unwrap_or(0) }),
        serde_json::json!({ "key": "CAMBIO", "label": "Envío de Cambio", "costo": map.get("CAMBIO").copied().unwrap_or(0) }),
    ];
    let tmpl = st.tpl.get_template("ventas/costos_envio.html").map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            tramos => tramos,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

async fn ui_ventas_costos_envio_post(
    State(st): State<AppState>,
    axum::Form(form): axum::Form<std::collections::HashMap<String, String>>,
) -> Result<axum::response::Redirect, ApiError> {
    for key in ["ENVIO_INICIAL", "DEVOLUCION", "CAMBIO"] {
        if let Some(raw) = form.get(&format!("costo_{}", key)) {
            let val = parse_dec_opt(Some(raw));
            let _ = sqlx::query(
                "INSERT INTO ventas_costotramoenvio (tramo, costo_estandar) VALUES (?, ?) \
                 ON DUPLICATE KEY UPDATE costo_estandar = VALUES(costo_estandar)",
            )
            .bind(key)
            .bind(val)
            .execute(&st.pool)
            .await;
        }
    }
    Ok(axum::response::Redirect::to("/ventas/costos-envio"))
}

async fn ui_importaciones_ml(State(st): State<AppState>) -> Result<Html<String>, ApiError> {
    use sqlx::Row;
    let rows = sqlx::query(
        "SELECT p.id, DATE_FORMAT(p.fecha_creacion, '%d/%m %H:%i') AS fecha, p.nombre_comprador AS comprador, \
         e.nombre AS estado, CAST(COALESCE(p.monto_total, 0) AS DOUBLE) AS monto \
         FROM ventas_pedido p \
         JOIN ventas_canalventa c ON c.id = p.canal_id \
         JOIN ventas_estadopedido e ON e.id = p.estado_logistico_id \
         WHERE p.is_deleted = 0 AND LOWER(c.nombre) LIKE '%mercadolibre%' \
         ORDER BY p.id DESC LIMIT 40",
    )
    .fetch_all(&st.pool)
    .await?;

    let mut orders = Vec::with_capacity(rows.len());
    let mut imported_cnt = 0_i64;
    for r in rows {
        let pid: i64 = r.get("id");
        let monto: f64 = r.try_get("monto").unwrap_or(0.0);
        imported_cnt += 1;
        orders.push(serde_json::json!({
            "id": pid,
            "pedido_id": pid,
            "already_imported": true,
            "is_archived": false,
            "is_done_muted": false,
            "status": "paid",
            "status_label": r.try_get::<String, _>("estado").unwrap_or_else(|_| "Pagado".into()),
            "date_created": r.try_get::<String, _>("fecha").unwrap_or_default(),
            "buyer_name": r.try_get::<String, _>("comprador").unwrap_or_default(),
            "items_count": 1,
            "modelo_linkeado": serde_json::Value::Null,
            "talle_ml": serde_json::Value::Null,
            "total": monto.round() as i64,
        }));
    }

    let claims_rows = sqlx::query(
        "SELECT c.ml_claim_id, c.ml_order_id, c.pedido_id, COALESCE(c.claim_type, 'Reclamo') AS claim_type, \
         COALESCE(c.status, 'open') AS status, DATE_FORMAT(c.date_created, '%d/%m/%Y %H:%i') AS fecha, \
         COALESCE(cl.nombre, '') AS cliente_nombre, \
         COALESCE( \
           (SELECT CONCAT(m.nombre, IF(COALESCE(m.color, '') != '', CONCAT(' ', m.color), ''), IF(COALESCE(m.talle, '') != '', CONCAT(' T:', m.talle), '')) \
            FROM ventas_detallepedido dp \
            JOIN produccion_unidadfisica uf ON uf.id = dp.unidad_fisica_id \
            JOIN produccion_modelo m ON m.id = uf.modelo_id \
            WHERE dp.pedido_id = c.pedido_id AND dp.is_deleted = 0 LIMIT 1), \
           (SELECT COALESCE(NULLIF(m2.nombre, ''), NULLIF(vml.notas, ''), '') \
            FROM ventas_modelomercadolibre vml \
            LEFT JOIN produccion_modelo m2 ON m2.id = vml.modelo_id \
            WHERE vml.ml_item_id = (SELECT pi.ml_item_id FROM ventas_mlpendingitem pi WHERE pi.ml_order_id = c.ml_order_id LIMIT 1) LIMIT 1), \
           (SELECT pi2.ml_item_title FROM ventas_mlpendingitem pi2 WHERE pi2.ml_order_id = c.ml_order_id LIMIT 1), \
           '' \
         ) AS modelo_linkeado, \
         COALESCE( \
           (SELECT m.talle \
            FROM ventas_detallepedido dp \
            JOIN produccion_unidadfisica uf ON uf.id = dp.unidad_fisica_id \
            JOIN produccion_modelo m ON m.id = uf.modelo_id \
            WHERE dp.pedido_id = c.pedido_id AND dp.is_deleted = 0 LIMIT 1), \
           '' \
         ) AS talle_ml, \
         conv.id AS conv_id, \
         COALESCE(conv.ultimo_mensaje_texto, '') AS ultimo_mensaje, \
         COALESCE(conv.cantidad_no_leidos, 0) AS unread_count, \
         (SELECT COUNT(*) FROM chat_center_mensajechat cm WHERE cm.conversacion_id = conv.id) AS msg_count \
         FROM ventas_mlorderclaim c \
         LEFT JOIN ventas_pedido p ON p.id = c.pedido_id \
         LEFT JOIN ventas_cliente cl ON cl.id = p.cliente_id \
         LEFT JOIN chat_center_conversacionchat conv ON conv.canal = 'ml_reclamo' AND conv.identificador_externo = c.ml_claim_id \
         WHERE LOWER(c.status) IN ('open', 'opened', 'under_review') \
         ORDER BY c.id DESC LIMIT 80",
    )
    .fetch_all(&st.pool)
    .await
    .unwrap_or_default();
    let claims: Vec<serde_json::Value> = claims_rows
        .into_iter()
        .map(|r| {
            serde_json::json!({
                "ml_claim_id": r.try_get::<String, _>("ml_claim_id").unwrap_or_default(),
                "ml_order_id": r.try_get::<String, _>("ml_order_id").unwrap_or_default(),
                "pedido_id": r.try_get::<Option<i64>, _>("pedido_id").ok().flatten(),
                "cliente_nombre": r.try_get::<String, _>("cliente_nombre").unwrap_or_default(),
                "modelo_linkeado": r.try_get::<String, _>("modelo_linkeado").unwrap_or_default(),
                "talle_ml": r.try_get::<String, _>("talle_ml").unwrap_or_default(),
                "conv_id": r.try_get::<Option<i64>, _>("conv_id").ok().flatten(),
                "ultimo_mensaje": r.try_get::<String, _>("ultimo_mensaje").unwrap_or_default(),
                "unread_count": r.try_get::<i64, _>("unread_count").unwrap_or(0),
                "msg_count": r.try_get::<i64, _>("msg_count").unwrap_or(0),
                "claim_type": r.try_get::<String, _>("claim_type").unwrap_or_default(),
                "status": r.try_get::<String, _>("status").unwrap_or_default(),
                "date_created": r.try_get::<Option<String>, _>("fecha").ok().flatten(),
            })
        })
        .collect();

    let msg_rows = sqlx::query(
        "SELECT pedido_id, COALESCE(ml_order_id, '') AS ml_order_id, \
         COALESCE(sender_name, 'Comprador') AS sender_name, COALESCE(sender_role, '') AS sender_role, \
         is_unread, COALESCE(message_text, '') AS message_text, \
         DATE_FORMAT(date_created, '%d/%m/%Y %H:%i') AS fecha \
         FROM ventas_mlordermessage \
         WHERE is_unread = 1 AND LOWER(COALESCE(sender_role, '')) NOT IN ('seller', 'vendedor') \
         ORDER BY id DESC LIMIT 80",
    )
    .fetch_all(&st.pool)
    .await
    .unwrap_or_default();
    let messages: Vec<serde_json::Value> = msg_rows
        .into_iter()
        .map(|r| {
            serde_json::json!({
                "pedido_id": r.try_get::<Option<i64>, _>("pedido_id").ok().flatten(),
                "ml_order_id": r.try_get::<String, _>("ml_order_id").unwrap_or_default(),
                "sender_name": r.try_get::<String, _>("sender_name").unwrap_or_default(),
                "sender_role": r.try_get::<String, _>("sender_role").unwrap_or_default(),
                "is_unread": r.try_get::<i8, _>("is_unread").unwrap_or(0) != 0,
                "message_text": r.try_get::<String, _>("message_text").unwrap_or_default(),
                "date_created": r.try_get::<Option<String>, _>("fecha").ok().flatten(),
            })
        })
        .collect();

    let q_rows = sqlx::query(
        "SELECT id, COALESCE(ml_question_id, '') AS ml_question_id, COALESCE(ml_item_id, '') AS ml_item_id, \
         COALESCE(ml_item_title, '') AS ml_item_title, COALESCE(question_text, '') AS question_text, \
         COALESCE(answer_text, '') AS answer_text, COALESCE(status, 'UNANSWERED') AS status, \
         DATE_FORMAT(DATE_SUB(date_created, INTERVAL 3 HOUR), '%d/%m/%Y %H:%i') AS fecha \
         FROM ventas_mlquestion \
         WHERE LOWER(status) = 'unanswered' \
         ORDER BY id DESC LIMIT 80",
    )
    .fetch_all(&st.pool)
    .await
    .unwrap_or_default();
    let questions: Vec<serde_json::Value> = q_rows
        .into_iter()
        .map(|r| {
            serde_json::json!({
                "id": r.try_get::<i64, _>("id").unwrap_or(0),
                "ml_question_id": r.try_get::<String, _>("ml_question_id").unwrap_or_default(),
                "ml_item_id": r.try_get::<String, _>("ml_item_id").unwrap_or_default(),
                "ml_item_title": r.try_get::<String, _>("ml_item_title").unwrap_or_default(),
                "question_text": r.try_get::<String, _>("question_text").unwrap_or_default(),
                "answer_text": r.try_get::<String, _>("answer_text").unwrap_or_default(),
                "status": r.try_get::<String, _>("status").unwrap_or_default(),
                "date_created": r.try_get::<Option<String>, _>("fecha").ok().flatten(),
            })
        })
        .collect();

    let badge_counts = serde_json::json!({
        "pending": 0,
        "completed": 0,
        "cancelled": 0,
        "imported": imported_cnt,
        "archived": 0,
    });
    let total = orders.len();
    let db_ml_url: String = sqlx::query_scalar::<_, String>(
        "SELECT COALESCE(ml_pull_url, '') FROM produccion_configuracionintegraciones LIMIT 1",
    )
    .fetch_optional(&st.pool)
    .await
    .ok()
    .flatten()
    .unwrap_or_default();
    let ml_url = if !db_ml_url.trim().is_empty() {
        db_ml_url
    } else {
        std::env::var("ML_PROXY_URL").unwrap_or_default()
    };
    let error_msg: Option<&str> = if ml_url.trim().is_empty() {
        Some("ML_PROXY_URL no configurado — configurá ml_pull_url en Ajustes/Integraciones.")
    } else {
        None
    };

    let tmpl = st.tpl.get_template("ventas/importaciones_ml.html").map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            orders => orders,
            total => total,
            badge_counts => badge_counts,
            claims => claims,
            messages => messages,
            questions => questions,
            error_msg => error_msg,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

async fn ui_importaciones_ml_pull_post(State(st): State<AppState>) -> Result<Html<String>, ApiError> {
    use sqlx::Row;
    let cfg = sqlx::query(
        "SELECT COALESCE(ml_pull_url, '') AS url, COALESCE(ml_pull_api_key, '') AS k, COALESCE(ml_pull_api_secret, '') AS s \
         FROM produccion_configuracionintegraciones LIMIT 1",
    )
    .fetch_optional(&st.pool)
    .await
    .ok()
    .flatten();
    let (db_url, db_key, db_sec) = match cfg {
        Some(r) => (
            r.try_get::<String, _>("url").unwrap_or_default(),
            r.try_get::<String, _>("k").unwrap_or_default(),
            r.try_get::<String, _>("s").unwrap_or_default(),
        ),
        None => (String::new(), String::new(), String::new()),
    };
    let base = if !db_url.trim().is_empty() { db_url } else { std::env::var("ML_PROXY_URL").unwrap_or_default() };
    let tok = if !db_key.trim().is_empty() { db_key } else { std::env::var("ML_PROXY_TOKEN").unwrap_or_default() };
    if base.trim().is_empty() {
        return Ok(Html("<span class=\"text-amber-600\">ML_PROXY_URL no configurado en Ajustes/Integraciones.</span>".to_string()));
    }
    let secret = if !db_sec.trim().is_empty() { db_sec } else { std::env::var("ML_PROXY_SECRET").unwrap_or_default() };
    let client = koux_integrations::MlProxyClient::new(&base, &tok, &secret)?;
    match client.pull_orders(1, 20).await {
        Ok(v) => Ok(Html(format!("<span class=\"text-emerald-600 font-semibold\">Consulta ML OK: {}</span>", v.get("total").and_then(|x| x.as_i64()).unwrap_or(0)))),
        Err(e) => Ok(Html(format!("<span class=\"text-rose-600\">Error consultando ML Proxy: {e}</span>"))),
    }
}

async fn ui_importaciones_woo(State(st): State<AppState>) -> Result<Html<String>, ApiError> {
    use sqlx::Row;
    let rows = sqlx::query(
        "SELECT p.id, DATE_FORMAT(p.fecha_creacion, '%d/%m %H:%i') AS fecha, p.nombre_comprador AS comprador, \
         COALESCE(p.direccion_envio, '') AS direccion, '' AS provincia, \
         e.nombre AS estado, CAST(COALESCE(p.monto_total, 0) AS DOUBLE) AS monto \
         FROM ventas_pedido p \
         JOIN ventas_canalventa c ON c.id = p.canal_id \
         JOIN ventas_estadopedido e ON e.id = p.estado_logistico_id \
         WHERE p.is_deleted = 0 AND LOWER(c.nombre) LIKE '%web%' \
         ORDER BY p.id DESC LIMIT 40",
    )
    .fetch_all(&st.pool)
    .await?;

    let mut orders = Vec::with_capacity(rows.len());
    let mut imported_cnt = 0_i64;
    for r in rows {
        let pid: i64 = r.get("id");
        let monto: f64 = r.try_get("monto").unwrap_or(0.0);
        imported_cnt += 1;
        orders.push(serde_json::json!({
            "id": pid,
            "pedido_id": pid,
            "already_imported": true,
            "is_archived": false,
            "is_done_muted": false,
            "status": "completed",
            "status_visual": "completed",
            "status_label": r.try_get::<String, _>("estado").unwrap_or_else(|_| "Completado".into()),
            "date": r.try_get::<String, _>("fecha").unwrap_or_default(),
            "customer": r.try_get::<String, _>("comprador").unwrap_or_default(),
            "province_label": r.try_get::<String, _>("provincia").ok().filter(|s| !s.trim().is_empty()),
            "direction": r.try_get::<String, _>("direccion").unwrap_or_default(),
            "currency": "ARS",
            "total": monto.round() as i64,
        }));
    }

    let badge_counts = serde_json::json!({
        "pending": 0,
        "processing": 0,
        "completed": 0,
        "cancelled": 0,
        "imported": imported_cnt,
        "archived": 0,
    });
    let total = orders.len();
    let db_woo_url: String = sqlx::query_scalar::<_, String>(
        "SELECT COALESCE(NULLIF(woo_base_url, ''), COALESCE(woo_push_url, '')) FROM produccion_configuracionintegraciones LIMIT 1",
    )
    .fetch_optional(&st.pool)
    .await
    .ok()
    .flatten()
    .unwrap_or_default();
    let woo_url = if !db_woo_url.trim().is_empty() {
        db_woo_url
    } else {
        std::env::var("PRONTERA_WP_URL").unwrap_or_default()
    };
    let error_msg: Option<&str> = if woo_url.trim().is_empty() {
        Some("PRONTERA_WP_URL no configurado — configurá woo_base_url en Ajustes/Integraciones.")
    } else {
        None
    };

    let tmpl = st.tpl.get_template("ventas/importaciones_woo.html").map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            orders => orders,
            total => total,
            page => 1,
            total_pages => 1,
            prev_page => Option::<i64>::None,
            next_page => Option::<i64>::None,
            badge_counts => badge_counts,
            error_msg => error_msg,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

async fn ui_importaciones_woo_pull_post(State(st): State<AppState>) -> Result<Html<String>, ApiError> {
    use sqlx::Row;
    let cfg = sqlx::query(
        "SELECT COALESCE(NULLIF(woo_base_url, ''), COALESCE(woo_push_url, '')) AS url, \
                COALESCE(woo_push_api_key, '') AS k, COALESCE(woo_push_api_secret, '') AS s \
         FROM produccion_configuracionintegraciones LIMIT 1",
    )
    .fetch_optional(&st.pool)
    .await
    .ok()
    .flatten();
    let (db_url, db_key, db_sec) = match cfg {
        Some(r) => (
            r.try_get::<String, _>("url").unwrap_or_default(),
            r.try_get::<String, _>("k").unwrap_or_default(),
            r.try_get::<String, _>("s").unwrap_or_default(),
        ),
        None => (String::new(), String::new(), String::new()),
    };
    let base = if !db_url.trim().is_empty() { db_url } else { std::env::var("PRONTERA_WP_URL").unwrap_or_default() };
    let key = if !db_key.trim().is_empty() { db_key } else { std::env::var("PRONTERA_API_KEY").unwrap_or_default() };
    let secret = if !db_sec.trim().is_empty() { db_sec } else { std::env::var("PRONTERA_HMAC_SECRET").unwrap_or_default() };
    if base.trim().is_empty() || secret.trim().is_empty() {
        return Ok(Html("<span class=\"text-amber-600\">PRONTERA_WP_URL / PRONTERA_HMAC_SECRET no configurados en Ajustes/Integraciones.</span>".to_string()));
    }
    let client = koux_integrations::PronteraClient::new(&base, &key, &secret)?;
    match client.signed_request("GET", "settings", None, &[]).await {
        Ok(_) => Ok(Html("<span class=\"text-emerald-600 font-semibold\">Conexión Prontera / WooCommerce OK.</span>".to_string())),
        Err(e) => Ok(Html(format!("<span class=\"text-rose-600\">Error Prontera: {e}</span>"))),
    }
}

async fn ui_fiscal_facturar_pedido(
    State(st): State<AppState>,
    axum::extract::Path(pedido_id): axum::extract::Path<i64>,
) -> Result<Html<String>, ApiError> {
    use sqlx::Row;
    let det = koux_db::ventas_get_pedido_detalle(&st.pool, pedido_id)
        .await?
        .ok_or_else(|| ApiError(anyhow::anyhow!("Pedido #{pedido_id} no encontrado")))?;

    let cbte_row = sqlx::query(
        "SELECT tipo, punto_venta, numero, COALESCE(cae, '') AS cae \
         FROM fiscal_comprobanteventa WHERE pedido_id = ? AND resultado = 'A' LIMIT 1",
    )
    .bind(pedido_id)
    .fetch_optional(&st.pool)
    .await
    .ok()
    .flatten();
    let comprobante_existente = cbte_row.map(|r| {
        let pv: i64 = r.try_get::<u16, _>("punto_venta").unwrap_or(1) as i64;
        let num: i64 = r.try_get::<i64, _>("numero").unwrap_or(0);
        serde_json::json!({
            "tipo_label": "Factura",
            "numero_fmt": format!("{:05}-{:08}", pv, num),
            "cae": r.try_get::<String, _>("cae").unwrap_or_default(),
        })
    });

    let cfg_row = sqlx::query(
        "SELECT COALESCE(cuit, '') AS cuit, COALESCE(razon_social, '') AS razon_social, \
         COALESCE(condicion_iva, 'MONO') AS condicion_iva, \
         CAST(COALESCE(punto_venta_default, 1) AS SIGNED) AS pv, homologacion \
         FROM fiscal_configuracionfiscal LIMIT 1",
    )
    .fetch_optional(&st.pool)
    .await
    .ok()
    .flatten();
    let config = cfg_row
        .map(|r| {
            let ci = r.try_get::<String, _>("condicion_iva").unwrap_or_else(|_| "MONO".into());
            let pv = r.try_get::<i64, _>("pv").unwrap_or(1);
            serde_json::json!({
                "cuit": r.try_get::<String, _>("cuit").unwrap_or_default(),
                "razon_social": r.try_get::<String, _>("razon_social").unwrap_or_default(),
                "condicion_iva_display": if ci == "RI" { "Responsable Inscripto" } else { "Monotributo" },
                "punto_venta_fmt": format!("{:05}", pv),
                "homologacion": r.try_get::<i8, _>("homologacion").unwrap_or(1) != 0,
            })
        })
        .unwrap_or_else(|| serde_json::json!({
            "cuit": "", "razon_social": "Koux", "condicion_iva_display": "Monotributo",
            "punto_venta_fmt": "00001", "homologacion": true,
        }));

    let alic_rows = sqlx::query(
        "SELECT CAST(porcentaje AS DOUBLE) AS pct, COALESCE(descripcion, '') AS descripcion \
         FROM fiscal_alicuotaiva ORDER BY porcentaje DESC",
    )
    .fetch_all(&st.pool)
    .await
    .unwrap_or_default();
    let alicuotas: Vec<serde_json::Value> = alic_rows
        .into_iter()
        .map(|r| {
            serde_json::json!({
                "porcentaje": r.try_get::<f64, _>("pct").unwrap_or(21.0),
                "descripcion": r.try_get::<String, _>("descripcion").unwrap_or_default(),
            })
        })
        .collect();

    let j_rows = sqlx::query(
        "SELECT id, nombre, CAST(COALESCE(alicuota_iibb, 0) AS DOUBLE) AS alic \
         FROM fiscal_jurisdiccion WHERE activa = 1 ORDER BY codigo ASC",
    )
    .fetch_all(&st.pool)
    .await
    .unwrap_or_default();
    let jurisdicciones: Vec<serde_json::Value> = j_rows
        .into_iter()
        .map(|r| {
            serde_json::json!({
                "pk": r.get::<i64, _>("id"),
                "nombre": r.try_get::<String, _>("nombre").unwrap_or_default(),
                "alicuota_iibb": r.try_get::<f64, _>("alic").unwrap_or(0.0),
            })
        })
        .collect();

    let total_f: f64 = det.header.monto_total.to_string().parse().unwrap_or(0.0);
    let hdr_val = serde_json::json!({
        "id": det.header.id,
        "monto_total": det.header.monto_total.to_string(),
        "monto_total_num": total_f,
        "cliente_nombre": det.header.nombre_comprador,
        "cliente_telefono": det.header.telefono_envio,
    });
    let razon_def = if det.header.nombre_comprador.trim().is_empty() {
        "Consumidor Final".to_string()
    } else {
        det.header.nombre_comprador.clone()
    };
    let nro_doc_def = if det.header.dni_cuit_cuil.trim().is_empty() {
        "0".to_string()
    } else {
        det.header.dni_cuit_cuil.clone()
    };
    let tmpl = st.tpl.get_template("fiscal/facturar_pedido.html").map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            hdr => hdr_val,
            items => det.items,
            comprobante_existente => comprobante_existente,
            config => config,
            alicuotas => alicuotas,
            jurisdicciones => jurisdicciones,
            condicion_iva_default => "CF",
            nro_doc_default => nro_doc_def,
            razon_social_default => razon_def,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

async fn ui_fiscal_imprimir_factura(
    State(st): State<AppState>,
    axum::extract::Path(id): axum::extract::Path<i64>,
) -> Result<Html<String>, ApiError> {
    use sqlx::Row;
    let cbte = koux_db::fiscal_get_comprobante_venta(&st.pool, id)
        .await?
        .ok_or_else(|| ApiError(anyhow::anyhow!("Comprobante #{id} no encontrado")))?;
    let letra = match cbte.tipo {
        1 | 3 => "A",
        6 | 8 => "B",
        11 | 13 => "C",
        _ => "X",
    };
    let cfg_row = sqlx::query(
        "SELECT COALESCE(cuit, '') AS cuit, COALESCE(razon_social, '') AS razon_social, \
         COALESCE(domicilio_fiscal, '') AS domicilio_fiscal, inicio_actividades, \
         COALESCE(condicion_iva, 'MONO') AS condicion_iva \
         FROM fiscal_configuracionfiscal LIMIT 1",
    )
    .fetch_optional(&st.pool)
    .await
    .ok()
    .flatten();
    let (cuit_emisor, config) = if let Some(r) = cfg_row {
        let cuit: String = r.try_get("cuit").unwrap_or_default();
        let ci: String = r.try_get("condicion_iva").unwrap_or_else(|_| "MONO".into());
        let init_act: Option<chrono::NaiveDate> = r.try_get("inicio_actividades").ok().flatten();
        let cfg = serde_json::json!({
            "razon_social": r.try_get::<String, _>("razon_social").unwrap_or_default(),
            "domicilio_fiscal": r.try_get::<String, _>("domicilio_fiscal").unwrap_or_default(),
            "condicion_iva_display": if ci == "RI" { "Responsable Inscripto" } else { "Monotributo" },
            "inicio_actividades": init_act.map(|d| d.format("%d/%m/%Y").to_string()).unwrap_or_default(),
        });
        (cuit, cfg)
    } else {
        (String::new(), serde_json::json!({ "razon_social": "Koux", "domicilio_fiscal": "", "condicion_iva_display": "Monotributo", "inicio_actividades": "" }))
    };
    let cuit_formateado = if cuit_emisor.len() == 11 {
        format!("{}-{}-{}", &cuit_emisor[0..2], &cuit_emisor[2..10], &cuit_emisor[10..11])
    } else {
        cuit_emisor.clone()
    };
    let items: Vec<serde_json::Value> = if let Some(pid) = cbte.pedido_id {
        if let Ok(Some(det)) = koux_db::ventas_get_pedido_detalle(&st.pool, pid).await {
            det.items
                .into_iter()
                .map(|it| {
                    serde_json::json!({
                        "descripcion": it.descripcion,
                        "precio_final_cobrado": it.precio_final_cobrado.to_string(),
                    })
                })
                .collect()
        } else {
            Vec::new()
        }
    } else {
        Vec::new()
    };
    let extra_row = sqlx::query(
        "SELECT CAST(COALESCE(iva_21, 0) AS DOUBLE) AS iva_21, \
         CAST(COALESCE(iva_105, 0) AS DOUBLE) AS iva_105, \
         CAST(COALESCE(iva_27, 0) AS DOUBLE) AS iva_27, \
         CAST(COALESCE(tipo_doc_receptor, 99) AS SIGNED) AS tipo_doc_receptor \
         FROM fiscal_comprobanteventa WHERE id = ?",
    )
    .bind(id)
    .fetch_optional(&st.pool)
    .await
    .ok()
    .flatten();
    let (iva_21, iva_105, iva_27, tipo_doc) = extra_row
        .map(|r| {
            (
                r.try_get::<f64, _>("iva_21").unwrap_or(0.0),
                r.try_get::<f64, _>("iva_105").unwrap_or(0.0),
                r.try_get::<f64, _>("iva_27").unwrap_or(0.0),
                r.try_get::<i64, _>("tipo_doc_receptor").unwrap_or(99),
            )
        })
        .unwrap_or((0.0, 0.0, 0.0, 99));
    let tipo_doc_display = match tipo_doc {
        80 => "CUIT",
        96 => "DNI",
        99 => "Consumidor Final (sin identificar)",
        _ => "Documento",
    };
    let cond_iva_display = match cbte.condicion_iva_receptor.as_str() {
        "CF" => "Consumidor Final",
        "RI" => "Responsable Inscripto",
        "MONO" => "Monotributista",
        "EXENTO" => "Exento",
        "NR" => "No Responsable",
        other => other,
    };
    let fecha_emision_disp = chrono::NaiveDate::parse_from_str(&cbte.fecha_emision, "%Y-%m-%d")
        .map(|d| d.format("%d/%m/%Y").to_string())
        .unwrap_or_else(|_| cbte.fecha_emision.clone());
    let cae_vto_disp = cbte
        .cae_vto
        .as_deref()
        .filter(|s| !s.trim().is_empty())
        .map(|s| {
            chrono::NaiveDate::parse_from_str(s, "%Y-%m-%d")
                .map(|d| d.format("%d/%m/%Y").to_string())
                .unwrap_or_else(|_| s.to_string())
        });

    let c = serde_json::json!({
        "id": cbte.id,
        "tipo_display": cbte.tipo_label,
        "cod_cbte": format!("{:03}", cbte.tipo),
        "pv_fmt": format!("{:05}", cbte.punto_venta),
        "nro_fmt": format!("{:08}", cbte.numero),
        "numero_fmt": format!("{:05}-{:08}", cbte.punto_venta, cbte.numero),
        "fecha_emision": fecha_emision_disp,
        "razon_social_receptor": cbte.razon_social_receptor,
        "tipo_doc_display": tipo_doc_display,
        "nro_doc_receptor": cbte.nro_doc_receptor,
        "condicion_iva_display": cond_iva_display,
        "neto_gravado": cbte.neto_gravado.to_string(),
        "iva_21": if iva_21 > 0.0 { Some(format!("{:.2}", iva_21)) } else { None },
        "iva_105": if iva_105 > 0.0 { Some(format!("{:.2}", iva_105)) } else { None },
        "iva_27": if iva_27 > 0.0 { Some(format!("{:.2}", iva_27)) } else { None },
        "total": cbte.total.to_string(),
        "cae": cbte.cae,
        "cae_vto": cae_vto_disp,
    });
    let tmpl = st.tpl.get_template("fiscal/imprimir_factura.html").map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            config => config,
            cuit_formateado => cuit_formateado,
            letra => letra,
            items => items,
            c => c,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

async fn ui_fiscal_manual(State(st): State<AppState>) -> Result<Html<String>, ApiError> {
    let tmpl = st.tpl.get_template("fiscal/manual.html").map_err(anyhow::Error::from)?;
    let html = tmpl.render(minijinja::context!(app_name => "Koux Flexible", username => "Koux")).map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

async fn ui_chat_meta_get(State(st): State<AppState>) -> Result<Html<String>, ApiError> {
    use sqlx::Row;
    let r = sqlx::query(
        "SELECT app_id, webhook_verify_token, whatsapp_phone_number_id, whatsapp_waba_id, \
                COALESCE(fallback_estado, '') AS fallback_estado, \
                fallback_ultimo_heartbeat \
         FROM chat_center_configuracionmeta LIMIT 1",
    )
    .fetch_optional(&st.pool)
    .await?;
    let cfg = match r {
        Some(row) => {
            let fb_estado: String = row.get("fallback_estado");
            let fb_hb: Option<chrono::NaiveDateTime> = row.try_get("fallback_ultimo_heartbeat").ok().flatten();
            let (fb_level, fb_age) = meta_fallback_routes::compute_fallback_status(&fb_estado, fb_hb);
            let fb_hb_str = fb_hb
                .map(|dt| dt.format("%Y-%m-%d %H:%M:%S UTC").to_string())
                .unwrap_or_else(|| "—".to_string());
            serde_json::json!({
                "app_id": row.get::<String, _>("app_id"),
                "webhook_verify_token": row.get::<String, _>("webhook_verify_token"),
                "whatsapp_phone_number_id": row.get::<String, _>("whatsapp_phone_number_id"),
                "whatsapp_waba_id": row.get::<String, _>("whatsapp_waba_id"),
                "fallback_estado": fb_estado,
                "fallback_ultimo_heartbeat": fb_hb_str,
                "fallback_age_label": fb_age,
                "fallback_status_level": fb_level,
            })
        }
        None => serde_json::json!({
            "app_id": "",
            "webhook_verify_token": "",
            "whatsapp_phone_number_id": "",
            "whatsapp_waba_id": "",
            "fallback_estado": "sin configurar",
            "fallback_ultimo_heartbeat": "—",
            "fallback_age_label": "sin latidos registrados",
            "fallback_status_level": "error",
        }),
    };
    let tmpl = st.tpl.get_template("chat_center/meta_config.html").map_err(anyhow::Error::from)?;
    let html = tmpl.render(minijinja::context!(app_name => "Koux Flexible", username => "Koux", cfg => cfg)).map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

#[derive(Deserialize)]
struct ChatMetaForm {
    app_id: String,
    webhook_verify_token: String,
    whatsapp_phone_number_id: String,
    whatsapp_waba_id: String,
}

async fn ui_chat_meta_post(
    State(st): State<AppState>,
    axum::Form(f): axum::Form<ChatMetaForm>,
) -> Result<Html<String>, ApiError> {
    let updated = sqlx::query(
        "UPDATE chat_center_configuracionmeta SET app_id = ?, webhook_verify_token = ?, whatsapp_phone_number_id = ?, whatsapp_waba_id = ?",
    )
    .bind(f.app_id.trim())
    .bind(f.webhook_verify_token.trim())
    .bind(f.whatsapp_phone_number_id.trim())
    .bind(f.whatsapp_waba_id.trim())
    .execute(&st.pool)
    .await?;
    if updated.rows_affected() == 0 {
        return Ok(Html("<span class=\"text-amber-600\">No existe fila de configuración Meta.</span>".to_string()));
    }
    Ok(Html("<span class=\"text-emerald-600 font-semibold\">Configuración Meta actualizada.</span>".to_string()))
}

async fn ui_auditoria_exportar(State(st): State<AppState>) -> Result<axum::response::Response, ApiError> {
    use sqlx::Row;
    let rows = sqlx::query(
        "SELECT id, DATE_FORMAT(fecha, '%Y-%m-%d %H:%i:%s') AS fecha, accion, modelo, \
                CAST(COALESCE(objeto_id, '') AS CHAR) AS objeto_id, \
                REPLACE(COALESCE(objeto_repr, ''), '\"', '\"\"') AS objeto_repr \
         FROM auditoria_registroauditoria ORDER BY id DESC LIMIT 1000",
    )
    .fetch_all(&st.pool)
    .await?;
    let mut csv = String::from("id,fecha,accion,modelo,objeto_id,objeto_repr\n");
    for r in rows {
        let id: i64 = r.get("id");
        let fecha: String = r.get("fecha");
        let accion: String = r.get("accion");
        let modelo: String = r.get("modelo");
        let obj_id: String = r.get("objeto_id");
        let repr: String = r.get("objeto_repr");
        csv.push_str(&format!("{id},{fecha},{accion},{modelo},{obj_id},\"{repr}\"\n"));
    }
    Ok((
        [
            (axum::http::header::CONTENT_TYPE, "text/csv; charset=utf-8"),
            (axum::http::header::CONTENT_DISPOSITION, "attachment; filename=\"auditoria.csv\""),
        ],
        csv,
    ).into_response())
}

async fn ui_ventas_reportes_exportar(State(st): State<AppState>) -> Result<axum::response::Response, ApiError> {
    let evo = koux_db::ventas_evolucion_temporal(&st.pool, 24).await?;
    let mut csv = String::from("periodo,pedidos,facturacion_ars,ticket_promedio_ars\n");
    for p in evo {
        csv.push_str(&format!("{},{},{},{}\n", p.periodo, p.pedidos, p.facturacion_ars, p.ticket_promedio_ars));
    }
    Ok((
        [
            (axum::http::header::CONTENT_TYPE, "text/csv; charset=utf-8"),
            (axum::http::header::CONTENT_DISPOSITION, "attachment; filename=\"reporte_ventas.csv\""),
        ],
        csv,
    ).into_response())
}

async fn ui_usuarios_roles(State(st): State<AppState>) -> Result<Html<String>, ApiError> {
    use sqlx::Row;
    let rows = sqlx::query(
        "SELECT r.id, r.nombre, COALESCE(CAST(r.permisos AS CHAR), '[]') AS permisos, \
                COALESCE(r.color, '#6366f1') AS color, COALESCE(r.icono, 'fa-user-tag') AS icono, \
                COALESCE(r.descripcion, '') AS descripcion, \
                (SELECT COUNT(*) FROM usuarios_perfilusuario p WHERE p.rol_id = r.id) AS num_usuarios \
         FROM usuarios_rol r ORDER BY r.nombre ASC",
    )
    .fetch_all(&st.pool)
    .await?;
    let roles: Vec<serde_json::Value> = rows
        .into_iter()
        .map(|r| {
            let p_str: String = r.try_get("permisos").unwrap_or_else(|_| "[]".to_string());
            let perms: Vec<String> = serde_json::from_str(&p_str).unwrap_or_default();
            serde_json::json!({
                "pk": r.get::<i64, _>("id"),
                "nombre": r.try_get::<String, _>("nombre").unwrap_or_default(),
                "permisos": perms,
                "color": r.try_get::<String, _>("color").unwrap_or_else(|_| "#6366f1".to_string()),
                "icono": r.try_get::<String, _>("icono").unwrap_or_else(|_| "fa-user-tag".to_string()),
                "descripcion": r.try_get::<String, _>("descripcion").unwrap_or_default(),
                "num_usuarios": r.try_get::<i64, _>("num_usuarios").unwrap_or(0),
            })
        })
        .collect();
    let tmpl = st.tpl.get_template("usuarios/roles.html").map_err(anyhow::Error::from)?;
    let html = tmpl.render(minijinja::context!(
        app_name => "Koux Flexible",
        username => "Koux",
        roles => roles,
    )).map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

#[derive(Deserialize)]
struct CrearRolForm {
    name: String,
}

async fn ui_usuarios_roles_crear_post(
    State(st): State<AppState>,
    axum::Form(f): axum::Form<CrearRolForm>,
) -> Result<axum::response::Response, ApiError> {
    let nom = f.name.trim();
    if nom.is_empty() {
        return Ok(Html("<span class=\"text-rose-600\">Nombre requerido</span>".to_string()).into_response());
    }
    sqlx::query("INSERT INTO auth_group (name) VALUES (?)")
        .bind(nom)
        .execute(&st.pool)
        .await?;
    Ok((
        [(axum::http::header::HeaderName::from_static("hx-refresh"), "true")],
        Html(format!("<span class=\"text-emerald-600 font-semibold\">Rol '{nom}' creado.</span>")),
    ).into_response())
}

async fn pwa_manifest() -> impl IntoResponse {
    axum::Json(serde_json::json!({
        "name": "Koux Flexible",
        "short_name": "Koux",
        "description": "Sistema de gestión de producción, ventas y fiscal",
        "start_url": "/ventas",
        "scope": "/",
        "display": "standalone",
        "display_override": ["standalone", "minimal-ui"],
        "background_color": "#000000",
        "theme_color": "#000000",
        "orientation": "any",
        "icons": [
            {
                "src": "/static/icons/icon-192.png?v=9",
                "sizes": "192x192",
                "type": "image/png",
                "purpose": "any maskable"
            },
            {
                "src": "/static/icons/icon-512.png?v=9",
                "sizes": "512x512",
                "type": "image/png",
                "purpose": "any maskable"
            }
        ],
        "shortcuts": [
            {
                "name": "Nueva Venta",
                "short_name": "Nueva Venta",
                "url": "/ventas/nuevo-pedido",
                "icons": [{ "src": "/static/icons/icon-192.png?v=9", "sizes": "192x192" }]
            },
            {
                "name": "Chat",
                "short_name": "Chat",
                "url": "/chat",
                "icons": [{ "src": "/static/icons/icon-192.png?v=9", "sizes": "192x192" }]
            },
            {
                "name": "Pedidos",
                "short_name": "Pedidos",
                "url": "/pedidos",
                "icons": [{ "src": "/static/icons/icon-192.png?v=9", "sizes": "192x192" }]
            }
        ]
    }))
}

async fn pwa_sw() -> impl IntoResponse {
    let candidates = [
        "static/sw.js",
        "../static/sw.js",
        "/home/ubuntu/kouxinator/rust/static/sw.js",
    ];
    let mut body = String::new();
    for p in candidates {
        if let Ok(s) = tokio::fs::read_to_string(p).await {
            body = s;
            break;
        }
    }
    if body.is_empty() {
        return (
            StatusCode::NOT_FOUND,
            [(axum::http::header::CONTENT_TYPE, "text/plain; charset=utf-8")],
            "// sw.js not found".to_string(),
        )
            .into_response();
    }
    (
        StatusCode::OK,
        [
            (axum::http::header::CONTENT_TYPE, "application/javascript; charset=utf-8"),
            (axum::http::header::CACHE_CONTROL, "no-cache, must-revalidate"),
            (axum::http::HeaderName::from_static("service-worker-allowed"), "/"),
        ],
        body,
    )
        .into_response()
}

async fn webhook_invoice_stats() -> impl IntoResponse {
    axum::Json(serde_json::json!({ "status": "ok" }))
}

async fn ui_ventas_cliente_detail(
    State(st): State<AppState>,
    axum::extract::Path(id): axum::extract::Path<i64>,
    Query(params): Query<std::collections::HashMap<String, String>>,
) -> Result<Html<String>, ApiError> {
    use chrono::{DateTime, FixedOffset, Utc};
    use sqlx::Row;

    let tz = FixedOffset::west_opt(3 * 3600).unwrap();
    let is_print_mode = params.get("print").map(|s| s == "1").unwrap_or(false);
    let from_produccion = params.get("from").map(|s| s == "produccion").unwrap_or(false);

    let r = sqlx::query(
        "SELECT c.id, c.nombre, COALESCE(c.telefono, '') AS telefono, COALESCE(c.email, '') AS email, \
                COALESCE(CAST(c.direccion AS CHAR), '') AS direccion, COALESCE(c.notas, '') AS notas, \
                c.es_mayorista, c.deposito_id, d.nombre AS dep_nombre, \
                (SELECT COUNT(*) FROM produccion_unidadfisica u WHERE u.deposito_id = d.id AND u.is_deleted = 0) AS dep_cnt \
         FROM ventas_cliente c \
         LEFT JOIN produccion_deposito d ON d.id = c.deposito_id \
         WHERE c.id = ? AND c.is_deleted = 0 LIMIT 1",
    )
    .bind(id)
    .fetch_optional(&st.pool)
    .await?
    .ok_or_else(|| ApiError(anyhow::anyhow!("Cliente #{id} no encontrado")))?;

    let es_may = r.get::<bool, _>("es_mayorista");
    let dep_id: Option<i64> = r.try_get("deposito_id").ok().flatten();
    let dep_nom: Option<String> = r.try_get("dep_nombre").ok().flatten();
    let dep_cnt: i64 = r.try_get("dep_cnt").unwrap_or(0);
    let cliente = serde_json::json!({
        "pk": r.get::<i64, _>("id"),
        "nombre": r.get::<String, _>("nombre"),
        "telefono": r.get::<String, _>("telefono"),
        "email": r.get::<String, _>("email"),
        "direccion": r.get::<String, _>("direccion"),
        "notas": r.get::<String, _>("notas"),
        "es_mayorista": es_may,
        "deposito": dep_id.map(|dpk| serde_json::json!({"pk": dpk, "nombre": dep_nom.unwrap_or_default(), "cantidad_unidades": dep_cnt})),
    });

    let ped_rows = sqlx::query(
        "SELECT p.id, p.fecha_creacion, CAST(COALESCE(p.monto_total, 0) AS DOUBLE) AS monto_total, \
                CAST(COALESCE(p.monto_sena, 0) AS DOUBLE) AS monto_sena, \
                COALESCE(cv.nombre, '') AS canal_nombre, COALESCE(cv.color, '#64748b') AS canal_color, \
                COALESCE(el.nombre, '') AS estado_nombre, COALESCE(el.color, '#64748b') AS estado_color, \
                COALESCE(mp.nombre, '') AS mp_nombre \
         FROM ventas_pedido p \
         LEFT JOIN ventas_canalventa cv ON cv.id = p.canal_id \
         LEFT JOIN ventas_estadopedido el ON el.id = p.estado_logistico_id \
         LEFT JOIN ventas_metodopago mp ON mp.id = p.metodo_pago_id \
         WHERE p.cliente_id = ? AND p.is_deleted = 0 \
         ORDER BY p.fecha_creacion DESC",
    )
    .bind(id)
    .fetch_all(&st.pool)
    .await?;

    let mut total_vendido = 0.0_f64;
    let mut total_senas_legacy = 0.0_f64;
    let mut total_pagos_all = 0.0_f64;
    let mut ped_items_map: std::collections::HashMap<i64, Vec<serde_json::Value>> = std::collections::HashMap::new();
    let mut ped_pagos_map: std::collections::HashMap<i64, Vec<serde_json::Value>> = std::collections::HashMap::new();

    let mut historial_pagos: Vec<serde_json::Value> = Vec::new();
    if !ped_rows.is_empty() {
        let it_rows = sqlx::query(
            "SELECT d.pedido_id, COALESCE(d.tipo_item, 'VENTA') AS tipo_item, COALESCE(d.descripcion, '') AS descripcion, \
                    CAST(COALESCE(d.precio_final_cobrado, 0) AS DOUBLE) AS precio, \
                    u.id AS uid, COALESCE(u.notas_medidas, '') AS notas_medidas, \
                    m.nombre AS m_nombre, m.color AS m_color, m.talle AS m_talle \
             FROM ventas_detallepedido d \
             JOIN ventas_pedido p ON p.id = d.pedido_id \
             LEFT JOIN produccion_unidadfisica u ON u.id = d.unidad_fisica_id \
             LEFT JOIN produccion_modelo m ON m.id = u.modelo_id \
             WHERE p.cliente_id = ? AND p.is_deleted = 0 AND d.is_deleted = 0",
        )
        .bind(id)
        .fetch_all(&st.pool)
        .await?;
        for ir in it_rows {
            let pid: i64 = ir.get("pedido_id");
            let uid: Option<i64> = ir.try_get("uid").ok().flatten();
            let mn: Option<String> = ir.try_get("m_nombre").ok().flatten();
            ped_items_map.entry(pid).or_default().push(serde_json::json!({
                "tipo_item": ir.try_get::<String, _>("tipo_item").unwrap_or_else(|_| "VENTA".to_string()),
                "descripcion": ir.try_get::<String, _>("descripcion").unwrap_or_default(),
                "precio_final_cobrado": ir.try_get::<f64, _>("precio").unwrap_or(0.0),
                "unidad_fisica": uid.map(|u_id| serde_json::json!({
                    "pk": u_id,
                    "notas_medidas": ir.try_get::<String, _>("notas_medidas").unwrap_or_default(),
                    "modelo": mn.map(|m_nom| serde_json::json!({
                        "nombre": m_nom,
                        "color": ir.try_get::<String, _>("m_color").unwrap_or_default(),
                        "talle": ir.try_get::<String, _>("m_talle").unwrap_or_default(),
                    })),
                })),
            }));
        }

        let pg_rows = sqlx::query(
            "SELECT pg.id, pg.pedido_id, CAST(COALESCE(pg.monto, 0) AS DOUBLE) AS monto, pg.fecha, \
                    COALESCE(pg.notas, '') AS notas, COALESCE(mp.nombre, '') AS mp_nombre, \
                    COALESCE(u.username, '') AS reg_user \
             FROM ventas_pagopedido pg \
             JOIN ventas_pedido p ON p.id = pg.pedido_id \
             LEFT JOIN ventas_metodopago mp ON mp.id = pg.metodo_pago_id \
             LEFT JOIN auth_user u ON u.id = pg.registrado_por_id \
             WHERE p.cliente_id = ? AND p.is_deleted = 0 \
             ORDER BY pg.fecha DESC",
        )
        .bind(id)
        .fetch_all(&st.pool)
        .await?;
        for pr in pg_rows {
            let pid: i64 = pr.get("pedido_id");
            let monto: f64 = pr.try_get("monto").unwrap_or(0.0);
            total_pagos_all += monto;
            let f: Option<chrono::NaiveDateTime> = pr.try_get("fecha").ok().flatten();
            let f_str = f.map(|d| DateTime::<Utc>::from_naive_utc_and_offset(d, Utc).with_timezone(&tz).format("%d/%m/%Y %H:%M").to_string()).unwrap_or_default();
            let mp_n: String = pr.try_get("mp_nombre").unwrap_or_default();
            let reg_u: String = pr.try_get("reg_user").unwrap_or_default();
            let pg_val = serde_json::json!({
                "pk": pr.get::<i64, _>("id"),
                "pedido_id": pid,
                "monto": monto,
                "fecha": f_str,
                "notas": pr.try_get::<String, _>("notas").unwrap_or_default(),
                "metodo_pago": if mp_n.is_empty() { serde_json::Value::Null } else { serde_json::json!({"nombre": mp_n}) },
                "registrado_por": if reg_u.is_empty() { serde_json::Value::Null } else { serde_json::json!({"username": reg_u}) },
            });
            historial_pagos.push(pg_val.clone());
            ped_pagos_map.entry(pid).or_default().push(pg_val);
        }
    }

    let pedidos: Vec<serde_json::Value> = ped_rows
        .into_iter()
        .map(|p| {
            let pid: i64 = p.get("id");
            let fc: chrono::NaiveDateTime = p.get("fecha_creacion");
            let fc_loc = DateTime::<Utc>::from_naive_utc_and_offset(fc, Utc).with_timezone(&tz);
            let monto: f64 = p.try_get("monto_total").unwrap_or(0.0);
            let sena: f64 = p.try_get("monto_sena").unwrap_or(0.0);
            total_vendido += monto;
            total_senas_legacy += sena;
            let items = ped_items_map.remove(&pid).unwrap_or_default();
            let pagos = ped_pagos_map.remove(&pid).unwrap_or_default();
            let pagos_sum: f64 = pagos.iter().filter_map(|x| x["monto"].as_f64()).sum();
            let tp = pagos_sum + sena;
            let sp = (monto - tp).max(0.0);
            let mp_n: String = p.try_get("mp_nombre").unwrap_or_default();
            serde_json::json!({
                "pk": pid,
                "fecha_creacion": fc_loc.format("%d/%m/%Y %H:%M").to_string(),
                "fecha_dmy": fc_loc.format("%d/%m/%y").to_string(),
                "hora_hm": fc_loc.format("%H:%M").to_string(),
                "monto_total": monto,
                "monto_sena": sena,
                "total_pagado": tp,
                "saldo_pendiente": sp,
                "esta_abonado": sp <= 0.01,
                "canal": {
                    "nombre": p.try_get::<String, _>("canal_nombre").unwrap_or_default(),
                    "color": p.try_get::<String, _>("canal_color").unwrap_or_else(|_| "#64748b".to_string()),
                },
                "estado_logistico": {
                    "nombre": p.try_get::<String, _>("estado_nombre").unwrap_or_default(),
                    "color": p.try_get::<String, _>("estado_color").unwrap_or_else(|_| "#64748b".to_string()),
                },
                "metodo_pago": if mp_n.is_empty() { serde_json::Value::Null } else { serde_json::json!({"nombre": mp_n}) },
                "items": items,
                "pagos": pagos,
            })
        })
        .collect();

    let total_pagado = total_pagos_all + total_senas_legacy;
    let saldo_pendiente = total_vendido - total_pagado;
    let saldo_a_favor = (-saldo_pendiente).max(0.0);
    let total_pedidos = pedidos.len();

    let mut remitos: Vec<serde_json::Value> = Vec::new();
    if es_may {
        let rem_rows = sqlx::query(
            "SELECT r.id, r.fecha, CAST(COALESCE(r.monto_pago, 0) AS DOUBLE) AS total, \
                    COALESCE(mp.nombre, '') AS mp_nombre, \
                    (SELECT COUNT(*) FROM ventas_detalleremito ri WHERE ri.remito_id = r.id) AS items_cnt \
             FROM ventas_remitomayorista r \
             LEFT JOIN ventas_metodopago mp ON mp.id = r.metodo_pago_id \
             WHERE r.cliente_id = ? ORDER BY r.fecha DESC",
        )
        .bind(id)
        .fetch_all(&st.pool)
        .await
        .unwrap_or_default();
        for rr in rem_rows {
            let rpk: i64 = rr.get("id");
            let rf: Option<chrono::NaiveDateTime> = rr.try_get("fecha").ok().flatten();
            let rf_str = rf.map(|d| DateTime::<Utc>::from_naive_utc_and_offset(d, Utc).with_timezone(&tz).format("%d/%m/%Y").to_string()).unwrap_or_default();
            let cnt: i64 = rr.try_get("items_cnt").unwrap_or(0);
            let mp_n: String = rr.try_get("mp_nombre").unwrap_or_default();
            remitos.push(serde_json::json!({
                "pk": rpk,
                "pk_fmt": format!("{:05}", rpk),
                "fecha": rf_str,
                "total": rr.try_get::<f64, _>("total").unwrap_or(0.0),
                "anulado": false,
                "metodo_pago": if mp_n.is_empty() { serde_json::Value::Null } else { serde_json::json!({"nombre": mp_n}) },
                "items": vec![serde_json::Value::Null; cnt as usize],
            }));
        }
    }

    let mp_rows = sqlx::query("SELECT id, nombre FROM ventas_metodopago WHERE activo = 1 ORDER BY nombre ASC")
        .fetch_all(&st.pool)
        .await?;
    let metodos_pago: Vec<serde_json::Value> = mp_rows
        .into_iter()
        .map(|m| serde_json::json!({"pk": m.get::<i64, _>("id"), "nombre": m.try_get::<String, _>("nombre").unwrap_or_default()}))
        .collect();

    let pagination = serde_json::json!({ "has_other_pages": false });
    let tmpl = st.tpl.get_template("ventas/cliente_detail.html").map_err(anyhow::Error::from)?;
    let html = tmpl.render(minijinja::context!(
        app_name => "Koux Flexible",
        username => "Koux",
        cliente => cliente,
        pedidos => pedidos,
        is_print_mode => is_print_mode,
        total_vendido => total_vendido,
        total_pedidos => total_pedidos,
        total_pagado => total_pagado,
        saldo_pendiente => saldo_pendiente,
        saldo_a_favor => saldo_a_favor,
        metodos_pago => metodos_pago,
        historial_pagos => historial_pagos,
        remitos => remitos,
        from_produccion => from_produccion,
        pagination => pagination,
    )).map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

#[derive(Deserialize)]
struct EditarClienteForm {
    nombre: String,
    telefono: Option<String>,
    email: Option<String>,
    direccion: Option<String>,
    es_mayorista: Option<String>,
}

async fn ui_ventas_cliente_editar_post(
    State(st): State<AppState>,
    axum::extract::Path(id): axum::extract::Path<i64>,
    axum::Form(f): axum::Form<EditarClienteForm>,
) -> Result<axum::response::Response, ApiError> {
    sqlx::query(
        "UPDATE ventas_cliente SET nombre = ?, telefono = ?, email = ?, direccion = ?, es_mayorista = ? WHERE id = ?",
    )
    .bind(f.nombre.trim())
    .bind(f.telefono.unwrap_or_default().trim())
    .bind(f.email.unwrap_or_default().trim())
    .bind(f.direccion.unwrap_or_default().trim())
    .bind(f.es_mayorista.is_some())
    .bind(id)
    .execute(&st.pool)
    .await?;
    st.cache.invalidate(&[cache::CacheTag::Clientes, cache::CacheTag::Ventas]);
    Ok((
        [(axum::http::header::HeaderName::from_static("hx-refresh"), "true")],
        Html(format!("<span class=\"text-emerald-600 font-semibold\">Cliente #{id} actualizado.</span>")),
    ).into_response())
}

async fn ui_ventas_clientes_exportar(State(st): State<AppState>) -> Result<axum::response::Response, ApiError> {
    let rows = koux_db::ventas_listar_clientes(&st.pool).await?;
    let mut csv = String::from("id,nombre,es_mayorista,telefono,email,direccion,deposito\n");
    for c in rows {
        csv.push_str(&format!(
            "{},\"{}\",{},{},{},\"{}\",{}\n",
            c.id,
            c.nombre.replace('"', "\"\""),
            c.es_mayorista,
            c.telefono,
            c.email,
            c.direccion.replace('"', "\"\""),
            c.deposito_nombre.unwrap_or_default()
        ));
    }
    Ok((
        [
            (axum::http::header::CONTENT_TYPE, "text/csv; charset=utf-8"),
            (axum::http::header::CONTENT_DISPOSITION, "attachment; filename=\"clientes.csv\""),
        ],
        csv,
    ).into_response())
}

async fn ui_ventas_remito_ver(
    State(st): State<AppState>,
    axum::extract::Path(id): axum::extract::Path<i64>,
) -> Result<Html<String>, ApiError> {
    use sqlx::Row;
    let hdr = sqlx::query(
        "SELECT r.id, c.nombre AS cliente, DATE_FORMAT(r.fecha, '%Y-%m-%d %H:%i') AS fecha, \
                COALESCE(CAST(r.notas AS CHAR), '') AS notas \
         FROM ventas_remitomayorista r JOIN ventas_cliente c ON c.id = r.cliente_id WHERE r.id = ? LIMIT 1",
    )
    .bind(id)
    .fetch_optional(&st.pool)
    .await?
    .ok_or_else(|| ApiError(anyhow::anyhow!("Remito Mayorista #{id} no encontrado")))?;
    let r = serde_json::json!({
        "id": hdr.get::<i64, _>("id"),
        "cliente": hdr.get::<String, _>("cliente"),
        "fecha": hdr.get::<String, _>("fecha"),
        "notas": hdr.get::<String, _>("notas"),
        "anulado": false,
    });
    let it_rows = sqlx::query(
        "SELECT COALESCE(dp.unidad_fisica_id, 0) AS unidad_fisica_id, \
                COALESCE(m.nombre, dp.descripcion) AS modelo, \
                COALESCE(m.talle, '-') AS talle, COALESCE(m.color, '-') AS color, dr.precio \
         FROM ventas_detalleremito dr \
         JOIN ventas_detallepedido dp ON dp.id = dr.detalle_pedido_id \
         LEFT JOIN produccion_unidadfisica u ON u.id = dp.unidad_fisica_id \
         LEFT JOIN produccion_modelo m ON m.id = u.modelo_id \
         WHERE dr.remito_id = ? ORDER BY dr.id ASC",
    )
    .bind(id)
    .fetch_all(&st.pool)
    .await?;
    let items: Vec<serde_json::Value> = it_rows.iter().map(|i| serde_json::json!({
        "unidad_id": i.get::<i64, _>("unidad_fisica_id"),
        "modelo": i.get::<String, _>("modelo"),
        "talle": i.get::<String, _>("talle"),
        "color": i.get::<String, _>("color"),
        "precio": i.get::<Decimal, _>("precio").to_string(),
    })).collect();
    let tmpl = st.tpl.get_template("ventas/remito_mayorista_ver.html").map_err(anyhow::Error::from)?;
    let html = tmpl.render(minijinja::context!(
        app_name => "Koux Flexible",
        r => r,
        items => items,
    )).map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

async fn ui_pedidos_exportar_csv(State(st): State<AppState>) -> Result<impl IntoResponse, ApiError> {
    use sqlx::Row;
    let rows = sqlx::query(
        "SELECT p.id, DATE_FORMAT(DATE_SUB(p.fecha_creacion, INTERVAL 3 HOUR), '%Y-%m-%d %H:%i') AS fecha, \
         COALESCE(p.nombre_comprador, '') AS comprador, COALESCE(c.nombre, '') AS canal, \
         COALESCE(e.nombre, '') AS estado, CAST(COALESCE(p.monto_total, 0) AS CHAR) AS monto \
         FROM ventas_pedido p \
         LEFT JOIN ventas_canalventa c ON c.id = p.canal_id \
         LEFT JOIN ventas_estadopedido e ON e.id = p.estado_logistico_id \
         WHERE p.is_deleted = 0 ORDER BY p.id DESC",
    )
    .fetch_all(&st.pool)
    .await?;
    let mut csv = String::from("ID,Fecha,Comprador,Canal,Estado,Monto\n");
    for r in rows {
        csv.push_str(&format!(
            "{},\"{}\",\"{}\",\"{}\",\"{}\",{}\n",
            r.get::<i64, _>("id"),
            r.try_get::<String, _>("fecha").unwrap_or_default().replace('"', "\"\""),
            r.try_get::<String, _>("comprador").unwrap_or_default().replace('"', "\"\""),
            r.try_get::<String, _>("canal").unwrap_or_default().replace('"', "\"\""),
            r.try_get::<String, _>("estado").unwrap_or_default().replace('"', "\"\""),
            r.try_get::<String, _>("monto").unwrap_or_else(|_| "0".into()),
        ));
    }
    Ok((
        [
            (axum::http::header::CONTENT_TYPE, "text/csv; charset=utf-8"),
            (axum::http::header::CONTENT_DISPOSITION, "attachment; filename=\"pedidos.csv\""),
        ],
        csv,
    ))
}

async fn ui_insumos_exportar_csv(State(st): State<AppState>) -> Result<impl IntoResponse, ApiError> {
    use sqlx::Row;
    let rows = sqlx::query(
        "SELECT id, nombre, COALESCE(unidad_medida, '') AS unidad, COALESCE(moneda, 'ARS') AS moneda, \
         CAST(COALESCE(costo_unitario, 0) AS CHAR) AS costo, '0' AS stock \
         FROM produccion_insumo ORDER BY nombre ASC",
    )
    .fetch_all(&st.pool)
    .await?;
    let mut csv = String::from("ID,Nombre,Unidad,Moneda,Costo Unitario,Stock\n");
    for r in rows {
        csv.push_str(&format!(
            "{},\"{}\",\"{}\",{},{},{}\n",
            r.get::<i64, _>("id"),
            r.try_get::<String, _>("nombre").unwrap_or_default().replace('"', "\"\""),
            r.try_get::<String, _>("unidad").unwrap_or_default().replace('"', "\"\""),
            r.try_get::<String, _>("moneda").unwrap_or_else(|_| "ARS".into()),
            r.try_get::<String, _>("costo").unwrap_or_else(|_| "0".into()),
            r.try_get::<String, _>("stock").unwrap_or_else(|_| "0".into()),
        ));
    }
    Ok((
        [
            (axum::http::header::CONTENT_TYPE, "text/csv; charset=utf-8"),
            (axum::http::header::CONTENT_DISPOSITION, "attachment; filename=\"insumos.csv\""),
        ],
        csv,
    ))
}

async fn ui_papelera(State(st): State<AppState>) -> Result<Html<String>, ApiError> {
    use sqlx::Row;
    let (p_rows, m_rows, t_rows, u_rows) = tokio::try_join!(
        sqlx::query("SELECT p.id, COALESCE(c.nombre, '—') AS canal, p.monto_total, DATE_FORMAT(DATE_SUB(p.deleted_at, INTERVAL 3 HOUR), '%d/%m/%Y %H:%i') AS del_at, u.username AS del_by FROM ventas_pedido p LEFT JOIN ventas_canalventa c ON c.id = p.canal_id LEFT JOIN auth_user u ON u.id = p.deleted_by_id WHERE p.is_deleted = 1 ORDER BY p.deleted_at DESC, p.id DESC").fetch_all(&st.pool),
        sqlx::query("SELECT m.id, m.nombre, m.talle, m.color, DATE_FORMAT(DATE_SUB(m.deleted_at, INTERVAL 3 HOUR), '%d/%m/%Y %H:%i') AS del_at, u.username AS del_by FROM produccion_modelo m LEFT JOIN auth_user u ON u.id = m.deleted_by_id WHERE m.is_deleted = 1 ORDER BY m.nombre ASC, m.talle ASC, m.color ASC").fetch_all(&st.pool),
        sqlx::query("SELECT t.id, t.nombre, t.tipo, DATE_FORMAT(DATE_SUB(t.deleted_at, INTERVAL 3 HOUR), '%d/%m/%Y %H:%i') AS del_at, u.username AS del_by FROM produccion_taller t LEFT JOIN auth_user u ON u.id = t.deleted_by_id WHERE t.is_deleted = 1 ORDER BY t.nombre ASC").fetch_all(&st.pool),
        sqlx::query("SELECT uf.id, CASE WHEN m.id IS NOT NULL THEN CONCAT(m.nombre, ' - ', m.talle, ' - ', m.color) ELSE '—' END AS modelo, uf.estado_produccion, DATE_FORMAT(DATE_SUB(uf.deleted_at, INTERVAL 3 HOUR), '%d/%m/%Y %H:%i') AS del_at, u.username AS del_by FROM produccion_unidadfisica uf LEFT JOIN produccion_modelo m ON m.id = uf.modelo_id LEFT JOIN auth_user u ON u.id = uf.deleted_by_id WHERE uf.is_deleted = 1 ORDER BY uf.deleted_at DESC, uf.id DESC").fetch_all(&st.pool),
    )?;
    let pedidos: Vec<serde_json::Value> = p_rows.iter().map(|r| serde_json::json!({
        "id": r.get::<i64, _>("id"),
        "canal": r.try_get::<String, _>("canal").unwrap_or_else(|_| "—".into()),
        "monto": r.get::<Decimal, _>("monto_total").to_string(),
        "deleted_at": r.try_get::<Option<String>, _>("del_at").ok().flatten().unwrap_or_else(|| "—".into()),
        "deleted_by": r.try_get::<Option<String>, _>("del_by").ok().flatten().unwrap_or_else(|| "—".into()),
    })).collect();
    let modelos: Vec<serde_json::Value> = m_rows.iter().map(|r| serde_json::json!({
        "id": r.get::<i64, _>("id"),
        "nombre": r.get::<String, _>("nombre"),
        "talle": r.get::<String, _>("talle"),
        "color": r.get::<String, _>("color"),
        "deleted_at": r.try_get::<Option<String>, _>("del_at").ok().flatten().unwrap_or_else(|| "—".into()),
        "deleted_by": r.try_get::<Option<String>, _>("del_by").ok().flatten().unwrap_or_else(|| "—".into()),
    })).collect();
    let talleres: Vec<serde_json::Value> = t_rows.iter().map(|r| {
        let tipo: String = r.try_get("tipo").unwrap_or_default();
        let tipo_disp = match tipo.as_str() { "CORTE" => "Corte", "CONFECCION" => "Confección", "AMBOS" => "Ambos", _ => tipo.as_str() };
        serde_json::json!({
            "pk": r.get::<i64, _>("id"),
            "nombre": r.get::<String, _>("nombre"),
            "tipo_display": tipo_disp,
            "deleted_at": r.try_get::<Option<String>, _>("del_at").ok().flatten().unwrap_or_else(|| "—".into()),
            "deleted_by": r.try_get::<Option<String>, _>("del_by").ok().flatten().unwrap_or_else(|| "—".into()),
        })
    }).collect();
    let unidades: Vec<serde_json::Value> = u_rows.iter().map(|r| {
        let est: String = r.try_get("estado_produccion").unwrap_or_default();
        let est_disp = match est.as_str() { "PENDIENTE" => "Pendiente de Inicio", "CORTE" => "En Corte", "CORTE_LISTO" => "Corte Listo", "CONFECCION" => "En Confección", "STOCK" => "En Stock Local", "VENDIDO" => "Vendido", "PERSONALIZADA" => "Personalizada", _ => est.as_str() };
        serde_json::json!({
            "pk": r.get::<i64, _>("id"),
            "modelo": r.try_get::<String, _>("modelo").unwrap_or_else(|_| "—".into()),
            "estado_display": est_disp,
            "deleted_at": r.try_get::<Option<String>, _>("del_at").ok().flatten().unwrap_or_else(|| "—".into()),
            "deleted_by": r.try_get::<Option<String>, _>("del_by").ok().flatten().unwrap_or_else(|| "—".into()),
        })
    }).collect();
    let tmpl = st.tpl.get_template("papelera.html").map_err(anyhow::Error::from)?;
    let html = tmpl.render(minijinja::context!(
        app_name => "Koux Flexible",
        username => "Koux",
        talleres => talleres,
        modelos => modelos,
        unidades => unidades,
        pedidos => pedidos,
    )).map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

#[derive(Deserialize)]
struct RestaurarPapeleraForm {
    tipo: String,
    id: i64,
}

async fn ui_papelera_restaurar_post(
    State(st): State<AppState>,
    axum::Form(f): axum::Form<RestaurarPapeleraForm>,
) -> Result<axum::response::Response, ApiError> {
    match f.tipo.as_str() {
        "taller" => {
            sqlx::query("UPDATE produccion_taller SET is_deleted = 0, deleted_at = NULL, deleted_by_id = NULL WHERE id = ?")
                .bind(f.id).execute(&st.pool).await?;
        }
        "unidad" => {
            sqlx::query("UPDATE produccion_unidadfisica SET is_deleted = 0, deleted_at = NULL, deleted_by_id = NULL WHERE id = ?")
                .bind(f.id).execute(&st.pool).await?;
        }
        "pedido" => {
            sqlx::query("UPDATE ventas_pedido SET is_deleted = 0, deleted_at = NULL, deleted_by_id = NULL WHERE id = ?")
                .bind(f.id).execute(&st.pool).await?;
        }
        "modelo" => {
            sqlx::query("UPDATE produccion_modelo SET is_deleted = 0, deleted_at = NULL, deleted_by_id = NULL WHERE id = ?")
                .bind(f.id).execute(&st.pool).await?;
        }
        _ => {}
    }
    Ok((
        [(axum::http::header::HeaderName::from_static("hx-refresh"), "true")],
        Html(format!("<span class=\"text-emerald-600 font-semibold\">{} #{} restaurado.</span>", f.tipo, f.id)),
    ).into_response())
}

async fn ui_produccion_etiqueta_custom(State(st): State<AppState>) -> Result<Html<String>, ApiError> {
    let tmpl = st.tpl.get_template("produccion/etiqueta_custom.html").map_err(anyhow::Error::from)?;
    let html = tmpl.render(minijinja::context!(app_name => "Koux Flexible", username => "Koux")).map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

async fn ui_pedidos_eliminar_post(
    State(st): State<AppState>,
    axum::Extension(sess): axum::Extension<AuthSession>,
    axum::extract::Path(id): axum::extract::Path<i64>,
) -> Result<axum::response::Response, ApiError> {
    let mut tx = st.pool.begin().await?;
    let unit_rows = sqlx::query(
        "SELECT id, modelo_id, COALESCE(es_arreglo, 0) AS es_arr, COALESCE(es_personalizada, 0) AS es_pers \
         FROM produccion_unidadfisica \
         WHERE is_deleted = 0 AND (pedido_id = ? OR id IN (SELECT unidad_fisica_id FROM ventas_detallepedido WHERE pedido_id = ? AND is_deleted = 0 AND unidad_fisica_id IS NOT NULL))",
    )
    .bind(id)
    .bind(id)
    .fetch_all(&mut *tx)
    .await?;

    sqlx::query(
        "UPDATE ventas_detallepedido SET is_deleted = 1, deleted_at = NOW(6), deleted_by_id = ?, unidad_fisica_id = NULL WHERE pedido_id = ? AND is_deleted = 0",
    )
    .bind(sess.user_id)
    .bind(id)
    .execute(&mut *tx)
    .await?;

    for ur in unit_rows {
        let uid: i64 = sqlx::Row::get(&ur, "id");
        let mid: Option<i64> = sqlx::Row::get(&ur, "modelo_id");
        let es_arr: bool = sqlx::Row::get::<i8, _>(&ur, "es_arr") != 0;
        let es_pers: bool = sqlx::Row::get::<i8, _>(&ur, "es_pers") != 0;
        if mid.is_some() && !es_arr && !es_pers {
            sqlx::query(
                "UPDATE produccion_unidadfisica SET estado_produccion = 'STOCK', pedido_id = NULL, fecha_vendido = NULL, fecha_actualizacion = NOW(6) WHERE id = ?",
            )
            .bind(uid)
            .execute(&mut *tx)
            .await?;
        } else {
            sqlx::query(
                "UPDATE produccion_unidadfisica SET is_deleted = 1, deleted_at = NOW(6), deleted_by_id = ?, pedido_id = NULL, deposito_id = NULL, fecha_actualizacion = NOW(6) WHERE id = ?",
            )
            .bind(sess.user_id)
            .bind(uid)
            .execute(&mut *tx)
            .await?;
        }
    }

    sqlx::query("UPDATE ventas_pedido SET is_deleted = 1, deleted_at = NOW(6), deleted_by_id = ? WHERE id = ?")
        .bind(sess.user_id)
        .bind(id)
        .execute(&mut *tx)
        .await?;
    tx.commit().await?;
    st.cache.invalidate(&[cache::CacheTag::Ventas, cache::CacheTag::Pedidos, cache::CacheTag::Stock, cache::CacheTag::Modelos, cache::CacheTag::Depositos]);
    Ok((
        [(axum::http::header::HeaderName::from_static("hx-redirect"), "/pedidos")],
        Html(format!("<span class=\"text-amber-600\">Pedido #{id} enviado a papelera.</span>")),
    ).into_response())
}

async fn ui_ventas_remito_mayorista_crear_get(
    State(st): State<AppState>,
    axum::extract::Path(id): axum::extract::Path<i64>,
) -> Result<Html<String>, ApiError> {
    use sqlx::Row;
    let cl_row = sqlx::query("SELECT id, nombre FROM ventas_cliente WHERE id = ? AND is_deleted = 0 LIMIT 1")
        .bind(id)
        .fetch_optional(&st.pool)
        .await?
        .ok_or_else(|| ApiError(anyhow::anyhow!("Cliente #{id} no encontrado")))?;
    let cl = serde_json::json!({
        "id": cl_row.get::<i64, _>("id"),
        "nombre": cl_row.get::<String, _>("nombre"),
    });
    let it_rows = sqlx::query(
        "SELECT dp.id, dp.pedido_id, COALESCE(NULLIF(dp.descripcion, ''), 'Ítem') AS descripcion, dp.precio_final_cobrado \
         FROM ventas_detallepedido dp \
         JOIN ventas_pedido p ON p.id = dp.pedido_id \
         WHERE p.cliente_id = ? AND p.is_deleted = 0 AND dp.is_deleted = 0 \
           AND NOT EXISTS (SELECT 1 FROM ventas_detalleremito dr WHERE dr.detalle_pedido_id = dp.id) \
         ORDER BY dp.id DESC LIMIT 100",
    )
    .bind(id)
    .fetch_all(&st.pool)
    .await?;
    let items: Vec<serde_json::Value> = it_rows.iter().map(|r| serde_json::json!({
        "id": r.get::<i64, _>("id"),
        "pedido_id": r.get::<i64, _>("pedido_id"),
        "descripcion": r.get::<String, _>("descripcion"),
        "precio": r.get::<Decimal, _>("precio_final_cobrado").to_string(),
    })).collect();
    let tmpl = st.tpl.get_template("ventas/remito_mayorista_crear.html").map_err(anyhow::Error::from)?;
    let html = tmpl.render(minijinja::context!(
        app_name => "Koux Flexible",
        username => "Koux",
        cl => cl,
        items => items,
    )).map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

async fn ui_ventas_remito_mayorista_crear_post(
    State(st): State<AppState>,
    axum::extract::Path(id): axum::extract::Path<i64>,
    axum::Form(form): axum::Form<Vec<(String, String)>>,
) -> Result<axum::response::Response, ApiError> {
    let mut notas = String::new();
    let mut detalle_ids: Vec<i64> = Vec::new();
    for (k, v) in form {
        if k == "notas" {
            notas = v;
        } else if k == "detalle_ids" {
            if let Ok(did) = v.trim().parse::<i64>() {
                detalle_ids.push(did);
            }
        }
    }
    if detalle_ids.is_empty() {
        return Ok(Html("<span class=\"text-amber-600\">Selecciona al menos un ítem para el remito.</span>".to_string()).into_response());
    }
    let res = sqlx::query(
        "INSERT INTO ventas_remitomayorista (cliente_id, fecha, notas, monto_pago) VALUES (?, NOW(6), ?, 0)",
    )
    .bind(id)
    .bind(&notas)
    .execute(&st.pool)
    .await?;
    let remito_id = res.last_insert_id() as i64;
    for did in &detalle_ids {
        let precio: Decimal = sqlx::query_scalar("SELECT precio_final_cobrado FROM ventas_detallepedido WHERE id = ? LIMIT 1")
            .bind(did)
            .fetch_optional(&st.pool)
            .await?
            .unwrap_or(Decimal::ZERO);
        sqlx::query("INSERT INTO ventas_detalleremito (remito_id, detalle_pedido_id, precio) VALUES (?, ?, ?)")
            .bind(remito_id)
            .bind(did)
            .bind(precio)
            .execute(&st.pool)
            .await?;
    }
    Ok((
        [(axum::http::header::HeaderName::from_static("hx-redirect"), format!("/ventas/remitos/{remito_id}"))],
        Html(format!("<span class=\"text-emerald-600 font-semibold\">Remito #{remito_id} creado.</span>")),
    ).into_response())
}

async fn ui_competencia_exportar(State(st): State<AppState>) -> Result<axum::response::Response, ApiError> {
    let pubs = koux_db::competencia_explorar_publicaciones(&st.pool, None, 500).await?;
    let mut csv = String::from("id,titulo,competidor,precio_actual,segmento,ventas_min_est\n");
    for p in pubs {
        csv.push_str(&format!(
            "{},\"{}\",\"{}\",{},{},{}\n",
            p.id,
            p.titulo.replace('"', "\"\""),
            p.competidor.replace('"', "\"\""),
            p.precio_actual,
            p.segmento,
            p.ventas_min_est
        ));
    }
    Ok((
        [
            (axum::http::header::CONTENT_TYPE, "text/csv; charset=utf-8"),
            (axum::http::header::CONTENT_DISPOSITION, "attachment; filename=\"competencia.csv\""),
        ],
        csv,
    ).into_response())
}

async fn ui_ventas_reportes_comparacion(
    State(st): State<AppState>,
    Query(params): Query<std::collections::HashMap<String, String>>,
) -> Result<Html<String>, ApiError> {
    use chrono::{FixedOffset, Utc};
    use sqlx::Row;
    use std::collections::{BTreeSet, HashMap};

    let tz = FixedOffset::west_opt(3 * 3600).unwrap();
    let current_year = Utc::now().with_timezone(&tz).year();
    let year_a: i32 = params
        .get("year_a")
        .and_then(|s| s.parse::<i32>().ok())
        .unwrap_or(current_year);
    let year_b: i32 = params
        .get("year_b")
        .and_then(|s| s.parse::<i32>().ok())
        .unwrap_or(year_a - 1);

    let y_rows = sqlx::query_scalar::<_, Option<i32>>(
        "SELECT DISTINCT YEAR(DATE_SUB(fecha_creacion, INTERVAL 3 HOUR)) AS y FROM ventas_pedido WHERE is_deleted = 0 AND fecha_creacion IS NOT NULL",
    )
    .fetch_all(&st.pool)
    .await
    .map_err(anyhow::Error::from)?;
    let mut yset: BTreeSet<i32> = y_rows.into_iter().flatten().collect();
    yset.insert(current_year);
    yset.insert(current_year - 1);
    let available_years: Vec<i32> = yset.into_iter().rev().collect();

    let pool = &st.pool;
    let agg_year = |yr: i32| async move {
        let rows = sqlx::query(
            "SELECT MONTH(DATE_SUB(fecha_creacion, INTERVAL 3 HOUR)) AS m, \
                    COUNT(*) AS pedidos, \
                    CAST(COALESCE(SUM(monto_total), 0) AS DOUBLE) AS monto \
             FROM ventas_pedido \
             WHERE is_deleted = 0 AND YEAR(DATE_SUB(fecha_creacion, INTERVAL 3 HOUR)) = ? \
             GROUP BY MONTH(DATE_SUB(fecha_creacion, INTERVAL 3 HOUR))",
        )
        .bind(yr)
        .fetch_all(pool)
        .await
        .map_err(anyhow::Error::from)?;
        let mut map: HashMap<i32, (i64, f64)> = HashMap::new();
        for r in rows {
            let m: i32 = r.get("m");
            let p: i64 = r.get("pedidos");
            let mo: f64 = r.try_get("monto").unwrap_or(0.0);
            map.insert(m, (p, mo));
        }
        Ok::<HashMap<i32, (i64, f64)>, anyhow::Error>(map)
    };

    let (map_a, map_b) = tokio::try_join!(agg_year(year_a), agg_year(year_b))?;

    let meses_nombres = [
        "Enero", "Febrero", "Marzo", "Abril", "Mayo", "Junio",
        "Julio", "Agosto", "Septiembre", "Octubre", "Noviembre", "Diciembre",
    ];
    let mut meses_comparacion = Vec::with_capacity(12);
    let mut chart_year_a = Vec::with_capacity(12);
    let mut chart_year_b = Vec::with_capacity(12);
    let mut total_a = 0.0_f64;
    let mut total_b = 0.0_f64;
    let mut pedidos_a = 0_i64;
    let mut pedidos_b = 0_i64;

    for m_num in 1..=12_i32 {
        let (pa, ma) = map_a.get(&m_num).copied().unwrap_or((0, 0.0));
        let (pb, mb) = map_b.get(&m_num).copied().unwrap_or((0, 0.0));
        let diff_monto = ma - mb;
        let diff_pct: Option<f64> = if mb > 0.0 {
            Some(((diff_monto / mb) * 1000.0).round() / 10.0)
        } else {
            None
        };
        total_a += ma;
        total_b += mb;
        pedidos_a += pa;
        pedidos_b += pb;
        chart_year_a.push(ma);
        chart_year_b.push(mb);
        meses_comparacion.push(serde_json::json!({
            "mes": &meses_nombres[(m_num - 1) as usize][..3],
            "mes_num": m_num,
            "year_a_monto": ma,
            "year_a_pedidos": pa,
            "year_b_monto": mb,
            "year_b_pedidos": pb,
            "diff_monto": diff_monto,
            "diff_pct": diff_pct,
        }));
    }

    let total_diff = total_a - total_b;
    let total_diff_pct: Option<f64> = if total_b > 0.0 {
        Some(((total_diff / total_b) * 1000.0).round() / 10.0)
    } else {
        None
    };

    let canales_rows = sqlx::query(
        "SELECT c.id, c.nombre, COALESCE(c.color, '#6366f1') AS color, \
                COUNT(CASE WHEN YEAR(DATE_SUB(p.fecha_creacion, INTERVAL 3 HOUR)) = ? THEN p.id END) AS pa, \
                CAST(COALESCE(SUM(CASE WHEN YEAR(DATE_SUB(p.fecha_creacion, INTERVAL 3 HOUR)) = ? THEN p.monto_total ELSE 0 END), 0) AS DOUBLE) AS ma, \
                COUNT(CASE WHEN YEAR(DATE_SUB(p.fecha_creacion, INTERVAL 3 HOUR)) = ? THEN p.id END) AS pb, \
                CAST(COALESCE(SUM(CASE WHEN YEAR(DATE_SUB(p.fecha_creacion, INTERVAL 3 HOUR)) = ? THEN p.monto_total ELSE 0 END), 0) AS DOUBLE) AS mb \
         FROM ventas_canalventa c \
         LEFT JOIN ventas_pedido p ON p.canal_id = c.id AND p.is_deleted = 0 \
         WHERE c.is_deleted = 0 \
         GROUP BY c.id, c.nombre, c.color \
         ORDER BY c.nombre ASC",
    )
    .bind(year_a)
    .bind(year_a)
    .bind(year_b)
    .bind(year_b)
    .fetch_all(&st.pool)
    .await
    .map_err(anyhow::Error::from)?;
    let canales_comparacion: Vec<serde_json::Value> = canales_rows
        .into_iter()
        .map(|r| {
            let ma: f64 = r.try_get("ma").unwrap_or(0.0);
            let mb: f64 = r.try_get("mb").unwrap_or(0.0);
            serde_json::json!({
                "nombre": r.try_get::<String, _>("nombre").unwrap_or_default(),
                "color": r.try_get::<String, _>("color").unwrap_or_else(|_| "#6366f1".to_string()),
                "year_a_monto": ma,
                "year_a_pedidos": r.try_get::<i64, _>("pa").unwrap_or(0),
                "year_b_monto": mb,
                "year_b_pedidos": r.try_get::<i64, _>("pb").unwrap_or(0),
                "diff": ma - mb,
            })
        })
        .collect();

    let mut prev_ma = 0.0_f64;
    let mom_data: Vec<serde_json::Value> = (1..=12_i32)
        .map(|m_num| {
            let (pa, ma) = map_a.get(&m_num).copied().unwrap_or((0, 0.0));
            let pct: Option<f64> = if m_num > 1 && prev_ma > 0.0 {
                Some((((ma - prev_ma) / prev_ma) * 1000.0).round() / 10.0)
            } else {
                None
            };
            prev_ma = ma;
            serde_json::json!({
                "mes": &meses_nombres[(m_num - 1) as usize][..3],
                "monto": ma,
                "pedidos": pa,
                "pct": pct,
            })
        })
        .collect();

    let tmpl = st.tpl.get_template("ventas/report_comparacion.html").map_err(anyhow::Error::from)?;
    let html = tmpl.render(minijinja::context!(
        app_name => "Koux Flexible",
        username => "Koux",
        year_a => year_a,
        year_b => year_b,
        available_years => available_years,
        meses_comparacion => meses_comparacion,
        total_a => total_a,
        total_b => total_b,
        total_diff => total_diff,
        total_diff_pct => total_diff_pct,
        pedidos_a => pedidos_a,
        pedidos_b => pedidos_b,
        chart_labels_json => serde_json::to_string(&meses_nombres).unwrap_or_else(|_| "[]".to_string()),
        chart_year_a_json => serde_json::to_string(&chart_year_a).unwrap_or_else(|_| "[]".to_string()),
        chart_year_b_json => serde_json::to_string(&chart_year_b).unwrap_or_else(|_| "[]".to_string()),
        canales_comparacion => canales_comparacion,
        mom_data => mom_data,
    )).map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

async fn ui_ventas_reportes_mes_detalle(
    State(st): State<AppState>,
    Query(params): Query<std::collections::HashMap<String, String>>,
) -> Result<Json<serde_json::Value>, ApiError> {
    use chrono::{DateTime, FixedOffset, NaiveDate, TimeZone, Utc};
    use sqlx::Row;

    let tz = FixedOffset::west_opt(3 * 3600).unwrap();
    let now_local = Utc::now().with_timezone(&tz);
    let year: i32 = params
        .get("year")
        .and_then(|s| s.parse::<i32>().ok())
        .unwrap_or_else(|| now_local.year())
        .clamp(2000, 2100);
    let month: u32 = params
        .get("month")
        .and_then(|s| s.parse::<u32>().ok())
        .unwrap_or_else(|| now_local.month())
        .clamp(1, 12);

    let start_d = NaiveDate::from_ymd_opt(year, month, 1).unwrap();
    let end_d = if month == 12 {
        NaiveDate::from_ymd_opt(year + 1, 1, 1).unwrap()
    } else {
        NaiveDate::from_ymd_opt(year, month + 1, 1).unwrap()
    };
    let start_utc = tz
        .from_local_datetime(&start_d.and_hms_opt(0, 0, 0).unwrap())
        .unwrap()
        .with_timezone(&Utc)
        .naive_utc();
    let end_utc = tz
        .from_local_datetime(&end_d.and_hms_opt(0, 0, 0).unwrap())
        .unwrap()
        .with_timezone(&Utc)
        .naive_utc();

    let dolar_f: f64 = sqlx::query_scalar::<_, Option<f64>>(
        "SELECT CAST(dolar_oficial AS DOUBLE) FROM produccion_tipocambio ORDER BY fecha DESC, id DESC LIMIT 1",
    )
    .fetch_optional(&st.pool)
    .await
    .map_err(anyhow::Error::from)?
    .flatten()
    .filter(|&v| v > 0.0)
    .unwrap_or(1200.0);

    let rows = sqlx::query(
        "SELECT p.id, p.fecha_creacion, CAST(p.monto_total AS DOUBLE) AS monto_total, \
                COALESCE(c.nombre, p.nombre_comprador, '') AS cliente_nombre, \
                COALESCE(c.es_mayorista, 0) AS es_may, \
                COALESCE(cv.nombre, '') AS canal_nombre, \
                COALESCE(mp.nombre, '') AS mp_nombre \
         FROM ventas_pedido p \
         LEFT JOIN ventas_cliente c ON c.id = p.cliente_id \
         LEFT JOIN ventas_canalventa cv ON cv.id = p.canal_id \
         LEFT JOIN ventas_metodopago mp ON mp.id = p.metodo_pago_id \
         WHERE p.is_deleted = 0 AND p.fecha_creacion >= ? AND p.fecha_creacion < ? \
         ORDER BY p.fecha_creacion ASC, p.id ASC",
    )
    .bind(start_utc)
    .bind(end_utc)
    .fetch_all(&st.pool)
    .await
    .map_err(anyhow::Error::from)?;

    // Preload modelo -> costo insumos ARS
    let mi_rows = sqlx::query(
        "SELECT mi.modelo_id, CAST(mi.cantidad AS DOUBLE) AS cant, CAST(i.costo_unitario AS DOUBLE) AS cu, i.moneda \
         FROM produccion_modeloinsumo mi \
         JOIN produccion_insumo i ON i.id = mi.insumo_id",
    )
    .fetch_all(&st.pool)
    .await
    .map_err(anyhow::Error::from)?;
    let mut modelo_insumos_cost: std::collections::HashMap<i64, f64> = std::collections::HashMap::new();
    for r in mi_rows {
        let mid: i64 = r.get("modelo_id");
        let cant: f64 = r.try_get("cant").unwrap_or(0.0);
        let cu: f64 = r.try_get("cu").unwrap_or(0.0);
        let mon: String = r.try_get("moneda").unwrap_or_else(|_| "ARS".to_string());
        let c = if mon == "USD" { cu * dolar_f } else { cu };
        *modelo_insumos_cost.entry(mid).or_insert(0.0) += cant * c;
    }

    // Per-pedido detail costs
    let det_rows = sqlx::query(
        "SELECT d.pedido_id, d.unidad_fisica_id, u.modelo_id, \
                CAST(COALESCE(d.costo_insumos_manual, 0) AS DOUBLE) AS ins_m, \
                CAST(COALESCE(d.costo_corte_manual, 0) AS DOUBLE) AS cr_m, \
                CAST(COALESCE(d.costo_confeccion_manual, 0) AS DOUBLE) AS cf_m, \
                CAST(COALESCE(u.costo_corte_real, 0) AS DOUBLE) AS cr_u, \
                CAST(COALESCE(u.costo_confeccion_real, 0) AS DOUBLE) AS cf_u \
         FROM ventas_detallepedido d \
         JOIN ventas_pedido p ON p.id = d.pedido_id \
         LEFT JOIN produccion_unidadfisica u ON u.id = d.unidad_fisica_id \
         WHERE d.is_deleted = 0 AND p.is_deleted = 0 AND p.fecha_creacion >= ? AND p.fecha_creacion < ?",
    )
    .bind(start_utc)
    .bind(end_utc)
    .fetch_all(&st.pool)
    .await
    .map_err(anyhow::Error::from)?;
    let mut ped_costs: std::collections::HashMap<i64, (f64, f64, f64, i64)> = std::collections::HashMap::new();
    for r in det_rows {
        let pid: i64 = r.get("pedido_id");
        let entry = ped_costs.entry(pid).or_insert((0.0, 0.0, 0.0, 0));
        let has_u = r.try_get::<Option<i64>, _>("unidad_fisica_id").ok().flatten().is_some();
        if has_u {
            entry.3 += 1;
        }
        let ins_m: f64 = r.try_get("ins_m").unwrap_or(0.0);
        let cr_m: f64 = r.try_get("cr_m").unwrap_or(0.0);
        let cf_m: f64 = r.try_get("cf_m").unwrap_or(0.0);
        if (ins_m + cr_m + cf_m) > 0.0 {
            entry.0 += ins_m;
            entry.1 += cr_m;
            entry.2 += cf_m;
        } else if has_u {
            if let Some(mid) = r.try_get::<Option<i64>, _>("modelo_id").ok().flatten() {
                entry.0 += modelo_insumos_cost.get(&mid).copied().unwrap_or(0.0);
            }
            entry.1 += r.try_get("cr_u").unwrap_or(0.0);
            entry.2 += r.try_get("cf_u").unwrap_or(0.0);
        }
    }

    let mut tot_ingresos = 0.0_f64;
    let mut tot_insumos = 0.0_f64;
    let mut tot_corte = 0.0_f64;
    let mut tot_conf = 0.0_f64;
    let mut tot_unidades = 0_i64;
    let mut out_rows: Vec<serde_json::Value> = Vec::with_capacity(rows.len());
    for r in rows {
        let pid: i64 = r.get("id");
        let fc: chrono::NaiveDateTime = r.get("fecha_creacion");
        let fc_loc = DateTime::<Utc>::from_naive_utc_and_offset(fc, Utc).with_timezone(&tz);
        let ingreso: f64 = r.try_get("monto_total").unwrap_or(0.0);
        let (ins, cr, cf, units) = ped_costs.get(&pid).copied().unwrap_or((0.0, 0.0, 0.0, 0));
        let costo_total = ins + cr + cf;
        let ganancia = ingreso - costo_total;
        tot_ingresos += ingreso;
        tot_insumos += ins;
        tot_corte += cr;
        tot_conf += cf;
        tot_unidades += units;
        let es_may: i8 = r.try_get("es_may").unwrap_or(0);
        out_rows.push(serde_json::json!({
            "pedido_id": pid,
            "fecha": fc_loc.format("%d/%m/%Y %H:%M").to_string(),
            "cliente": r.try_get::<String, _>("cliente_nombre").unwrap_or_default(),
            "mayorista": es_may != 0,
            "canal": r.try_get::<String, _>("canal_nombre").unwrap_or_default(),
            "metodo_pago": r.try_get::<String, _>("mp_nombre").unwrap_or_default(),
            "ingreso": ingreso,
            "costo_insumos": ins,
            "costo_corte": cr,
            "costo_confeccion": cf,
            "costo_total": costo_total,
            "ganancia": ganancia,
            "unidades": units,
            "url": format!("/pedidos/{}", pid),
        }));
    }

    let month_full = ["Enero", "Febrero", "Marzo", "Abril", "Mayo", "Junio", "Julio", "Agosto", "Septiembre", "Octubre", "Noviembre", "Diciembre"];
    let tot_costos = tot_insumos + tot_corte + tot_conf;
    let label = format!("{} {}", month_full[(month - 1) as usize], year);

    Ok(Json(serde_json::json!({
        "year": year,
        "month": month,
        "label": label,
        "totals": {
            "ingresos": tot_ingresos,
            "insumos": tot_insumos,
            "corte": tot_corte,
            "confeccion": tot_conf,
            "costos": tot_costos,
            "ganancia": tot_ingresos - tot_costos,
            "pedidos": out_rows.len(),
            "unidades": tot_unidades,
        },
        "rows": out_rows,
    })))
}

async fn ui_ventas_reportes_modelo_talles(
    State(st): State<AppState>,
    Query(params): Query<std::collections::HashMap<String, String>>,
) -> Result<Json<serde_json::Value>, ApiError> {
    use sqlx::Row;

    let nombre = params.get("nombre").map(|s| s.trim().to_string()).unwrap_or_default();
    if nombre.is_empty() {
        return Ok(Json(serde_json::json!({"error": "Falta parámetro \"nombre\""})));
    }
    let rows = sqlx::query(
        "SELECT m.talle, \
                COUNT(CASE WHEN u.estado_produccion = 'VENDIDO' AND u.is_deleted = 0 AND u.es_arreglo = 0 THEN u.id END) AS vendidas, \
                COUNT(CASE WHEN u.estado_produccion = 'STOCK' AND u.is_deleted = 0 AND u.deposito_id IS NULL AND u.pedido_id IS NULL THEN u.id END) AS en_stock \
         FROM produccion_modelo m \
         LEFT JOIN produccion_unidadfisica u ON u.modelo_id = m.id \
         WHERE m.nombre = ? \
         GROUP BY m.talle",
    )
    .bind(&nombre)
    .fetch_all(&st.pool)
    .await
    .map_err(anyhow::Error::from)?;

    let talle_order = ["XXS", "XS", "S", "M", "L", "XL", "XXL", "XXXL", "4XL", "5XL"];
    let mut talles: Vec<(usize, serde_json::Value)> = rows
        .into_iter()
        .map(|r| {
            let talle: String = r.try_get("talle").unwrap_or_default();
            let ord = talle_order.iter().position(|&t| t == talle).unwrap_or(999);
            (
                ord,
                serde_json::json!({
                    "talle": talle,
                    "vendidas": r.try_get::<i64, _>("vendidas").unwrap_or(0),
                    "en_stock": r.try_get::<i64, _>("en_stock").unwrap_or(0),
                }),
            )
        })
        .collect();
    talles.sort_by_key(|(ord, _)| *ord);
    let talles_out: Vec<serde_json::Value> = talles.into_iter().map(|(_, v)| v).collect();

    Ok(Json(serde_json::json!({
        "nombre": nombre,
        "talles": talles_out,
    })))
}

async fn ui_talleres_pago_eliminar_post(
    State(st): State<AppState>,
    axum::extract::Path(id): axum::extract::Path<i64>,
) -> Result<axum::response::Response, ApiError> {
    sqlx::query("DELETE FROM produccion_pagotaller WHERE id = ?").bind(id).execute(&st.pool).await?;
    Ok((
        [(axum::http::header::HeaderName::from_static("hx-refresh"), "true")],
        Html(format!("<span class=\"text-amber-600\">Pago #{id} eliminado.</span>")),
    ).into_response())
}

async fn ui_talleres_configuracion_get(
    State(st): State<AppState>,
    axum::Extension(sess): axum::Extension<AuthSession>,
) -> Result<Html<String>, ApiError> {
    use sqlx::Row;
    let rows = sqlx::query(
        "SELECT t.id, t.nombre, t.tipo, COALESCE(t.contacto, '') AS contacto, \
                COALESCE(t.precio_estandar_corte, 0) AS precio_estandar_corte, \
                COALESCE(t.precio_estandar_confeccion, 0) AS precio_estandar_confeccion, \
                (SELECT COUNT(*) FROM produccion_unidadfisica u WHERE u.taller_corte_id = t.id AND u.is_deleted = 0) AS num_cortes, \
                (SELECT COUNT(*) FROM produccion_unidadfisica u WHERE u.taller_confeccion_id = t.id AND u.is_deleted = 0) AS num_confecciones, \
                COALESCE((SELECT SUM(u.costo_corte_real) FROM produccion_unidadfisica u \
                          WHERE u.taller_corte_id = t.id AND u.is_deleted = 0 AND u.pagado_corte = 0 \
                            AND u.estado_produccion IN ('CORTE_LISTO','CONFECCION','STOCK','VENDIDO','PERSONALIZADA')), 0) AS deuda_corte, \
                COALESCE((SELECT SUM(u.costo_confeccion_real) FROM produccion_unidadfisica u \
                          WHERE u.taller_confeccion_id = t.id AND u.is_deleted = 0 AND u.pagado_confeccion = 0 \
                            AND u.estado_produccion IN ('STOCK','VENDIDO','PERSONALIZADA')), 0) AS deuda_confeccion \
         FROM produccion_taller t WHERE t.is_deleted = 0 ORDER BY t.nombre ASC",
    ).fetch_all(&st.pool).await?;
    let talleres: Vec<serde_json::Value> = rows.iter().map(|r| {
        let tipo: String = r.get("tipo");
        let tipo_disp = match tipo.as_str() {
            "CORTE" => "Corte",
            "CONFECCION" => "Confección",
            _ => "Ambos",
        };
        let dc: Decimal = r.get("deuda_corte");
        let df: Decimal = r.get("deuda_confeccion");
        let deuda_total = dc + df;
        serde_json::json!({
            "pk": r.get::<i64, _>("id"),
            "nombre": r.get::<String, _>("nombre"),
            "tipo": tipo,
            "get_tipo_display": tipo_disp,
            "contacto": r.get::<String, _>("contacto"),
            "precio_estandar_corte": r.get::<Decimal, _>("precio_estandar_corte").to_string(),
            "precio_estandar_confeccion": r.get::<Decimal, _>("precio_estandar_confeccion").to_string(),
            "num_cortes": r.get::<i64, _>("num_cortes"),
            "num_confecciones": r.get::<i64, _>("num_confecciones"),
            "deuda_total": deuda_total.to_string(),
        })
    }).collect();
    let tmpl = st.tpl.get_template("produccion/taller_config.html").map_err(anyhow::Error::from)?;
    let html = tmpl.render(minijinja::context!(
        app_name => "Koux Flexible",
        username => sess.username,
        talleres => talleres,
    )).map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

#[derive(Deserialize)]
struct TallerConfigForm {
    tipo: String,
    contacto: Option<String>,
    precio_corte: Decimal,
    precio_confeccion: Decimal,
}

async fn ui_talleres_configuracion_post(
    State(st): State<AppState>,
    axum::extract::Path(id): axum::extract::Path<i64>,
    axum::Form(f): axum::Form<TallerConfigForm>,
) -> Result<Html<String>, ApiError> {
    sqlx::query(
        "UPDATE produccion_taller SET tipo = ?, contacto = ?, precio_estandar_corte = ?, precio_estandar_confeccion = ? WHERE id = ?",
    )
    .bind(f.tipo.trim())
    .bind(f.contacto.unwrap_or_default().trim())
    .bind(f.precio_corte)
    .bind(f.precio_confeccion)
    .bind(id)
    .execute(&st.pool)
    .await?;
    Ok(Html(format!("<span class=\"text-emerald-600 font-semibold\">Taller #{id} actualizado.</span>")))
}

async fn ui_admin_precios_categorias(State(st): State<AppState>) -> Result<Html<String>, ApiError> {
    use sqlx::Row;
    let db_rows = sqlx::query(
        "SELECT id, letra, COALESCE(nombre, '') AS nombre, CAST(COALESCE(precio, 0) AS DOUBLE) AS precio, \
                CAST(precio_web AS DOUBLE) AS precio_web, CAST(precio_ml_clasica AS DOUBLE) AS precio_ml_clasica, \
                CAST(precio_ml_premium AS DOUBLE) AS precio_ml_premium \
         FROM produccion_preciocategoria ORDER BY letra ASC",
    )
    .fetch_all(&st.pool)
    .await?;
    let rows: Vec<serde_json::Value> = db_rows
        .into_iter()
        .map(|r| serde_json::json!({
            "id": r.get::<i64, _>("id"),
            "letra": r.try_get::<String, _>("letra").unwrap_or_default(),
            "nombre": r.try_get::<String, _>("nombre").unwrap_or_default(),
            "precio": r.try_get::<f64, _>("precio").unwrap_or(0.0),
            "precio_web": r.try_get::<Option<f64>, _>("precio_web").ok().flatten(),
            "precio_ml_clasica": r.try_get::<Option<f64>, _>("precio_ml_clasica").ok().flatten(),
            "precio_ml_premium": r.try_get::<Option<f64>, _>("precio_ml_premium").ok().flatten(),
        }))
        .collect();
    let tmpl = st.tpl.get_template("produccion/precios_categorias.html").map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            rows => rows,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

#[derive(Deserialize)]
struct PrecioCategoriaForm {
    precio: String,
    precio_ml_clasica: Option<String>,
    precio_ml_premium: Option<String>,
    precio_web: Option<String>,
}

async fn ui_admin_precios_categoria_update_post(
    State(st): State<AppState>,
    axum::extract::Path(id): axum::extract::Path<i64>,
    axum::Form(f): axum::Form<PrecioCategoriaForm>,
) -> Result<Html<String>, ApiError> {
    let precio = parse_dec_opt(Some(&f.precio));
    koux_db::prod_actualizar_categoria_precio(
        &st.pool,
        id,
        precio,
        parse_dec_opt_nullable(f.precio_ml_clasica.as_deref()),
        parse_dec_opt_nullable(f.precio_ml_premium.as_deref()),
        parse_dec_opt_nullable(f.precio_web.as_deref()),
    )
    .await?;
    Ok(Html(format!(
        "<div class=\"alert alert-success text-xs\"><span>Categoría #{id} actualizada (${precio}).</span></div>"
    )))
}

#[derive(Deserialize)]
struct PreciosMasivoForm {
    categoria_precio: Option<String>,
    porcentaje: String,
}

async fn ui_admin_precios_masivos_post(
    State(st): State<AppState>,
    axum::Form(f): axum::Form<PreciosMasivoForm>,
) -> Result<Html<String>, ApiError> {
    let pct = parse_dec_opt(Some(&f.porcentaje));
    let n = koux_db::prod_actualizar_precios_masivo(&st.pool, f.categoria_precio.as_deref(), pct).await?;
    Ok(Html(format!(
        "<div class=\"alert alert-success text-xs\"><span>Ajuste masivo {pct}% aplicado a {n} modelos.</span></div>"
    )))
}

async fn ui_admin_tipo_cambio(
    State(st): State<AppState>,
    Query(params): Query<std::collections::HashMap<String, String>>,
) -> Result<Html<String>, ApiError> {
    use sqlx::Row;
    let q = params.get("q").map(|s| s.trim().to_string()).unwrap_or_default();
    let page: u32 = params.get("page").and_then(|s| s.parse::<u32>().ok()).unwrap_or(1).max(1);
    let per_page = 25u32;
    let offset = (page - 1) * per_page;
    let q_like = format!("%{q}%");

    let total: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM produccion_tipocambio WHERE (? = '' OR COALESCE(notas, '') LIKE ?)",
    )
    .bind(&q).bind(&q_like)
    .fetch_one(&st.pool)
    .await?;

    let rows = sqlx::query(
        "SELECT id, fecha, CAST(COALESCE(dolar_oficial, 0) AS DOUBLE) AS dolar_oficial, \
                CAST(dolar_blue AS DOUBLE) AS dolar_blue, \
                CAST(ipc_mensual AS DOUBLE) AS ipc_mensual, \
                CAST(ipc_acumulado AS DOUBLE) AS ipc_acumulado, \
                COALESCE(notas, '') AS notas \
         FROM produccion_tipocambio \
         WHERE (? = '' OR COALESCE(notas, '') LIKE ?) \
         ORDER BY fecha DESC, id DESC LIMIT ? OFFSET ?",
    )
    .bind(&q).bind(&q_like).bind(per_page).bind(offset)
    .fetch_all(&st.pool)
    .await?;

    let registros_list: Vec<serde_json::Value> = rows
        .into_iter()
        .map(|r| {
            let f: Option<chrono::NaiveDate> = r.try_get("fecha").ok().flatten();
            serde_json::json!({
                "pk": r.get::<i64, _>("id"),
                "fecha": f.map(|d| d.format("%d/%m/%Y").to_string()).unwrap_or_default(),
                "dolar_oficial": r.try_get::<f64, _>("dolar_oficial").unwrap_or(0.0),
                "dolar_blue": r.try_get::<Option<f64>, _>("dolar_blue").ok().flatten(),
                "ipc_mensual": r.try_get::<Option<f64>, _>("ipc_mensual").ok().flatten(),
                "ipc_acumulado": r.try_get::<Option<f64>, _>("ipc_acumulado").ok().flatten(),
                "notas": r.try_get::<String, _>("notas").ok().filter(|s| !s.trim().is_empty()),
            })
        })
        .collect();

    let ultimo = registros_list.first().cloned();
    let num_pages = ((total as f64) / (per_page as f64)).ceil().max(1.0) as u32;
    let registros = serde_json::json!({
        "has_other_pages": num_pages > 1,
        "has_previous": page > 1,
        "has_next": page < num_pages,
        "previous_page_number": page.saturating_sub(1).max(1),
        "next_page_number": (page + 1).min(num_pages),
        "number": page,
        "paginator": { "num_pages": num_pages },
    });

    let tmpl = st.tpl.get_template("produccion/tipo_cambio.html").map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            registros_list => registros_list,
            registros => registros,
            q => q,
            ultimo => ultimo,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

#[derive(Deserialize)]
struct TipoCambioForm {
    fecha: String,
    dolar_oficial: String,
    dolar_blue: Option<String>,
    ipc_mensual: Option<String>,
    ipc_acumulado: Option<String>,
    notas: Option<String>,
}

async fn ui_admin_tipo_cambio_post(
    State(st): State<AppState>,
    axum::Form(f): axum::Form<TipoCambioForm>,
) -> Result<axum::response::Redirect, ApiError> {
    let ipc_acum = parse_dec_opt_nullable(f.ipc_acumulado.as_deref());
    let id = koux_db::prod_crear_tipo_cambio(
        &st.pool,
        &f.fecha,
        parse_dec_opt(Some(&f.dolar_oficial)),
        parse_dec_opt_nullable(f.dolar_blue.as_deref()),
        parse_dec_opt_nullable(f.ipc_mensual.as_deref()),
        f.notas.as_deref().unwrap_or(""),
    )
    .await?;
    if ipc_acum.is_some() {
        sqlx::query("UPDATE produccion_tipocambio SET ipc_acumulado = ? WHERE id = ?")
            .bind(ipc_acum)
            .bind(id)
            .execute(&st.pool)
            .await?;
    }
    Ok(axum::response::Redirect::to("/admin/tipo-cambio"))
}

async fn ui_admin_tipo_cambio_crear_get(
    State(st): State<AppState>,
) -> Result<Html<String>, ApiError> {
    let today = chrono::Local::now().format("%Y-%m-%d").to_string();
    let tmpl = st
        .tpl
        .get_template("produccion/tipo_cambio_form.html")
        .map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            titulo => "Nuevo Tipo de Cambio",
            today => today,
            tc => Option::<serde_json::Value>::None,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

async fn ui_admin_tipo_cambio_editar_get(
    State(st): State<AppState>,
    axum::extract::Path(id): axum::extract::Path<i64>,
) -> Result<Html<String>, ApiError> {
    use sqlx::Row;
    let row = sqlx::query(
        "SELECT id, fecha, CAST(dolar_oficial AS DOUBLE) AS dolar_oficial, \
         CAST(dolar_blue AS DOUBLE) AS dolar_blue, \
         CAST(ipc_mensual AS DOUBLE) AS ipc_mensual, \
         CAST(ipc_acumulado AS DOUBLE) AS ipc_acumulado, \
         COALESCE(notas, '') AS notas \
         FROM produccion_tipocambio WHERE id = ?",
    )
    .bind(id)
    .fetch_optional(&st.pool)
    .await?
    .ok_or_else(|| ApiError(anyhow::anyhow!("Tipo de cambio no encontrado")))?;

    let fecha: Option<chrono::NaiveDate> = row.try_get("fecha").ok().flatten();
    let fecha_iso = fecha.map(|d| d.format("%Y-%m-%d").to_string()).unwrap_or_default();
    let fecha_disp = fecha.map(|d| d.format("%d/%m/%Y").to_string()).unwrap_or_default();
    let tc = serde_json::json!({
        "pk": row.get::<i64, _>("id"),
        "fecha": fecha_iso,
        "dolar_oficial": row.try_get::<f64, _>("dolar_oficial").unwrap_or(0.0),
        "dolar_blue": row.try_get::<Option<f64>, _>("dolar_blue").ok().flatten(),
        "ipc_mensual": row.try_get::<Option<f64>, _>("ipc_mensual").ok().flatten(),
        "ipc_acumulado": row.try_get::<Option<f64>, _>("ipc_acumulado").ok().flatten(),
        "notas": row.try_get::<String, _>("notas").unwrap_or_default(),
    });
    let today = chrono::Local::now().format("%Y-%m-%d").to_string();
    let titulo = format!("Editar {}", fecha_disp);
    let tmpl = st
        .tpl
        .get_template("produccion/tipo_cambio_form.html")
        .map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            titulo => titulo,
            today => today,
            tc => tc,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

async fn ui_admin_tipo_cambio_editar_post(
    State(st): State<AppState>,
    axum::extract::Path(id): axum::extract::Path<i64>,
    axum::Form(f): axum::Form<TipoCambioForm>,
) -> Result<axum::response::Redirect, ApiError> {
    sqlx::query(
        "UPDATE produccion_tipocambio \
         SET fecha = ?, dolar_oficial = ?, dolar_blue = ?, ipc_mensual = ?, ipc_acumulado = ?, notas = ? \
         WHERE id = ?",
    )
    .bind(f.fecha.trim())
    .bind(parse_dec_opt(Some(&f.dolar_oficial)))
    .bind(parse_dec_opt_nullable(f.dolar_blue.as_deref()))
    .bind(parse_dec_opt_nullable(f.ipc_mensual.as_deref()))
    .bind(parse_dec_opt_nullable(f.ipc_acumulado.as_deref()))
    .bind(f.notas.as_deref().unwrap_or("").trim())
    .bind(id)
    .execute(&st.pool)
    .await?;
    Ok(axum::response::Redirect::to("/admin/tipo-cambio"))
}

async fn ui_admin_tipo_cambio_eliminar_get(
    State(st): State<AppState>,
    axum::extract::Path(id): axum::extract::Path<i64>,
) -> Result<Html<String>, ApiError> {
    use sqlx::Row;
    let row = sqlx::query(
        "SELECT id, fecha, CAST(dolar_oficial AS DOUBLE) AS dolar_oficial \
         FROM produccion_tipocambio WHERE id = ?",
    )
    .bind(id)
    .fetch_optional(&st.pool)
    .await?
    .ok_or_else(|| ApiError(anyhow::anyhow!("Tipo de cambio no encontrado")))?;
    let fecha: Option<chrono::NaiveDate> = row.try_get("fecha").ok().flatten();
    let fecha_disp = fecha.map(|d| d.format("%d/%m/%Y").to_string()).unwrap_or_default();
    let usd = row.try_get::<f64, _>("dolar_oficial").unwrap_or(0.0);
    let objeto = format!("{} (USD {})", fecha_disp, usd);
    let tmpl = st
        .tpl
        .get_template("produccion/confirm_delete.html")
        .map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            tipo => "Tipo de Cambio",
            objeto => objeto,
            cancel_url => "/admin/tipo-cambio",
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

async fn ui_admin_tipo_cambio_eliminar(
    State(st): State<AppState>,
    axum::extract::Path(id): axum::extract::Path<i64>,
) -> Result<axum::response::Redirect, ApiError> {
    sqlx::query("DELETE FROM produccion_tipocambio WHERE id = ?")
        .bind(id)
        .execute(&st.pool)
        .await?;
    Ok(axum::response::Redirect::to("/admin/tipo-cambio"))
}

async fn ui_admin_costos_masivos_get(
    State(st): State<AppState>,
) -> Result<Html<String>, ApiError> {
    use sqlx::Row;
    let rep_rows = sqlx::query(
        "SELECT MIN(id) AS rep_id, nombre, color \
         FROM produccion_modelo WHERE is_deleted = 0 \
         GROUP BY nombre, color ORDER BY nombre ASC, color ASC",
    )
    .fetch_all(&st.pool)
    .await?;

    let rep_ids: Vec<i64> = rep_rows.iter().map(|r| r.get::<i64, _>("rep_id")).collect();
    let mut rows_out: Vec<serde_json::Value> = Vec::with_capacity(rep_ids.len());
    let mut import_options: Vec<serde_json::Value> = Vec::with_capacity(rep_ids.len());

    if !rep_ids.is_empty() {
        let m_rows = sqlx::query(
            "SELECT id, nombre, color, taller_corte_id, taller_confeccion_id, \
             CAST(costo_corte AS CHAR) AS costo_corte, \
             CAST(costo_confeccion AS CHAR) AS costo_confeccion \
             FROM produccion_modelo WHERE is_deleted = 0 ORDER BY nombre ASC, color ASC, talle ASC",
        )
        .fetch_all(&st.pool)
        .await?;

        let mut rep_map: std::collections::HashMap<i64, serde_json::Value> = std::collections::HashMap::new();
        for mr in &m_rows {
            let mid: i64 = mr.get("id");
            if !rep_ids.contains(&mid) {
                continue;
            }
            let nombre: String = mr.try_get("nombre").unwrap_or_default();
            let color: String = mr.try_get("color").unwrap_or_default();
            let tc_id: Option<i64> = mr.try_get("taller_corte_id").ok().flatten();
            let tf_id: Option<i64> = mr.try_get("taller_confeccion_id").ok().flatten();
            let cc: Option<String> = mr.try_get("costo_corte").ok().flatten();
            let cf: Option<String> = mr.try_get("costo_confeccion").ok().flatten();
            rep_map.insert(
                mid,
                serde_json::json!({
                    "modelo_pk": mid,
                    "modelo_label": format!("{} — {}", nombre, color),
                    "taller_corte_id": tc_id,
                    "taller_confeccion_id": tf_id,
                    "costo_corte": cc.unwrap_or_default(),
                    "costo_confeccion": cf.unwrap_or_default(),
                }),
            );
        }

        let mi_rows = sqlx::query(
            "SELECT modelo_id, insumo_id, CAST(cantidad AS CHAR) AS cantidad \
             FROM produccion_modeloinsumo ORDER BY id ASC",
        )
        .fetch_all(&st.pool)
        .await?;
        let mut mi_map: std::collections::HashMap<i64, Vec<serde_json::Value>> = std::collections::HashMap::new();
        for r in mi_rows {
            let mid: i64 = r.get("modelo_id");
            let iid: i64 = r.get("insumo_id");
            let cant: String = r.try_get("cantidad").unwrap_or_else(|_| "1".into());
            mi_map
                .entry(mid)
                .or_default()
                .push(serde_json::json!({ "insumo_id": iid, "cantidad": cant }));
        }

        for rr in rep_rows {
            let rid: i64 = rr.get("rep_id");
            if let Some(mut obj) = rep_map.remove(&rid) {
                let ins_json = serde_json::to_string(
                    mi_map.get(&rid).map(|v| v.as_slice()).unwrap_or(&[]),
                )
                .unwrap_or_else(|_| "[]".into());
                if let Some(m) = obj.as_object_mut() {
                    m.insert("insumos_json".into(), serde_json::Value::String(ins_json));
                }
                let label = obj["modelo_label"].as_str().unwrap_or_default().to_string();
                import_options.push(serde_json::json!({ "id": rid, "label": label }));
                rows_out.push(obj);
            }
        }
    }

    let t_corte_rows = sqlx::query(
        "SELECT id, nombre, tipo FROM produccion_taller WHERE is_deleted = 0 AND tipo IN ('CORTE', 'AMBOS') ORDER BY nombre ASC",
    )
    .fetch_all(&st.pool)
    .await?;
    let talleres_corte: Vec<serde_json::Value> = t_corte_rows
        .into_iter()
        .map(|r| {
            let nom = r.try_get::<String, _>("nombre").unwrap_or_default();
            let tipo = r.try_get::<String, _>("tipo").unwrap_or_default();
            let tipo_lbl = match tipo.as_str() {
                "CORTE" => "Corte",
                "CONFECCION" => "Confección",
                "AMBOS" => "Ambos",
                _ => tipo.as_str(),
            };
            serde_json::json!({ "id": r.get::<i64, _>("id"), "nombre": format!("{} ({})", nom, tipo_lbl) })
        })
        .collect();

    let t_conf_rows = sqlx::query(
        "SELECT id, nombre, tipo FROM produccion_taller WHERE is_deleted = 0 AND tipo IN ('CONFECCION', 'AMBOS') ORDER BY nombre ASC",
    )
    .fetch_all(&st.pool)
    .await?;
    let talleres_confeccion: Vec<serde_json::Value> = t_conf_rows
        .into_iter()
        .map(|r| {
            let nom = r.try_get::<String, _>("nombre").unwrap_or_default();
            let tipo = r.try_get::<String, _>("tipo").unwrap_or_default();
            let tipo_lbl = match tipo.as_str() {
                "CORTE" => "Corte",
                "CONFECCION" => "Confección",
                "AMBOS" => "Ambos",
                _ => tipo.as_str(),
            };
            serde_json::json!({ "id": r.get::<i64, _>("id"), "nombre": format!("{} ({})", nom, tipo_lbl) })
        })
        .collect();

    let ins_rows = sqlx::query(
        "SELECT id, nombre, COALESCE(unidad_medida, '') AS unidad_medida \
         FROM produccion_insumo ORDER BY nombre ASC",
    )
    .fetch_all(&st.pool)
    .await?;
    let ins_catalogo: Vec<serde_json::Value> = ins_rows
        .into_iter()
        .map(|r| {
            serde_json::json!({
                "id": r.get::<i64, _>("id"),
                "nombre": r.try_get::<String, _>("nombre").unwrap_or_default(),
                "unidad_medida": r.try_get::<String, _>("unidad_medida").unwrap_or_default(),
            })
        })
        .collect();
    let insumos_catalogo_json = serde_json::to_string(&ins_catalogo).unwrap_or_else(|_| "[]".into());

    let tmpl = st
        .tpl
        .get_template("produccion/costos_masivos.html")
        .map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            titulo => "Administración masiva de costos",
            rows => rows_out,
            talleres_corte => talleres_corte,
            talleres_confeccion => talleres_confeccion,
            import_options => import_options,
            insumos_catalogo_json => insumos_catalogo_json,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

async fn ui_admin_costos_masivos_post(
    State(st): State<AppState>,
    axum::Form(form): axum::Form<std::collections::HashMap<String, String>>,
) -> Result<axum::response::Redirect, ApiError> {
    let row_count: usize = form
        .get("row_count")
        .and_then(|s| s.parse().ok())
        .unwrap_or(0);

    for i in 0..row_count {
        let Some(rep_pk) = form
            .get(&format!("row_{}_modelo_pk", i))
            .and_then(|s| s.trim().parse::<i64>().ok())
        else {
            continue;
        };
        let Some((nombre, color)) = sqlx::query_as::<_, (String, String)>(
            "SELECT nombre, color FROM produccion_modelo WHERE id = ? AND is_deleted = 0",
        )
        .bind(rep_pk)
        .fetch_optional(&st.pool)
        .await?
        else {
            continue;
        };

        let tc_id: Option<i64> = form
            .get(&format!("row_{}_taller_corte", i))
            .and_then(|s| s.trim().parse().ok());
        let tf_id: Option<i64> = form
            .get(&format!("row_{}_taller_confeccion", i))
            .and_then(|s| s.trim().parse().ok());
        let costo_corte = parse_dec_opt_nullable(
            form.get(&format!("row_{}_costo_corte", i))
                .map(|s| s.as_str())
                .filter(|s| !s.trim().eq_ignore_ascii_case("auto")),
        );
        let costo_confeccion = parse_dec_opt_nullable(
            form.get(&format!("row_{}_costo_confeccion", i))
                .map(|s| s.as_str())
                .filter(|s| !s.trim().eq_ignore_ascii_case("auto")),
        );

        sqlx::query(
            "UPDATE produccion_modelo \
             SET taller_corte_id = ?, taller_confeccion_id = ?, costo_corte = ?, costo_confeccion = ? \
             WHERE nombre = ? AND color = ? AND is_deleted = 0",
        )
        .bind(tc_id)
        .bind(tf_id)
        .bind(costo_corte)
        .bind(costo_confeccion)
        .bind(&nombre)
        .bind(&color)
        .execute(&st.pool)
        .await?;

        let target_ids: Vec<i64> = sqlx::query_scalar(
            "SELECT id FROM produccion_modelo WHERE nombre = ? AND color = ? AND is_deleted = 0",
        )
        .bind(&nombre)
        .bind(&color)
        .fetch_all(&st.pool)
        .await?;

        let importar_de: Option<i64> = form
            .get(&format!("row_{}_importar_de", i))
            .and_then(|s| s.trim().parse().ok());

        let ins_pairs: Option<Vec<(i64, Decimal)>> = if let Some(src_pk) = importar_de.filter(|&p| p != rep_pk) {
            let src_rows = sqlx::query_as::<_, (i64, Decimal)>(
                "SELECT insumo_id, cantidad FROM produccion_modeloinsumo WHERE modelo_id = ?",
            )
            .bind(src_pk)
            .fetch_all(&st.pool)
            .await?;
            Some(src_rows)
        } else if let Some(raw) = form.get(&format!("row_{}_insumos_json", i)).map(|s| s.trim()).filter(|s| !s.is_empty()) {
            let parsed: Vec<serde_json::Value> = serde_json::from_str(raw).unwrap_or_default();
            let mut pairs = Vec::new();
            for item in parsed {
                if let Some(iid) = item.get("insumo_id").and_then(|v| v.as_i64()) {
                    let cant_str = item
                        .get("cantidad")
                        .and_then(|v| v.as_str().map(|s| s.to_string()).or_else(|| v.as_f64().map(|n| n.to_string())))
                        .unwrap_or_else(|| "1".to_string());
                    let cant = parse_dec_opt_nullable(Some(&cant_str)).unwrap_or(Decimal::ONE);
                    pairs.push((iid, cant));
                }
            }
            Some(pairs)
        } else {
            None
        };

        if let Some(pairs) = ins_pairs {
            for tpk in target_ids {
                sqlx::query("DELETE FROM produccion_modeloinsumo WHERE modelo_id = ?")
                    .bind(tpk)
                    .execute(&st.pool)
                    .await?;
                for (iid, cant) in &pairs {
                    sqlx::query(
                        "INSERT INTO produccion_modeloinsumo (modelo_id, insumo_id, cantidad) VALUES (?, ?, ?)",
                    )
                    .bind(tpk)
                    .bind(iid)
                    .bind(cant)
                    .execute(&st.pool)
                    .await?;
                }
            }
        }
    }

    Ok(axum::response::Redirect::to("/admin/costos-masivos"))
}

#[tokio::main]
async fn main() -> Result<()> {
    let db_url = std::env::var("DATABASE_URL").context("Falta DATABASE_URL")?;
    let bind = std::env::var("KOUX_API_BIND").unwrap_or_else(|_| "127.0.0.1:8088".to_string());
    let auth_secret = std::env::var("KOUX_AUTH_SECRET")
        .unwrap_or_else(|_| "koux-dev-secret-change-me".to_string())
        .into_bytes();
    let pool = koux_db::connect(&db_url).await?;
    koux_db::ensure_meta_schema(&pool).await?;
    koux_db::ensure_chat2_schema(&pool).await?;
    koux_db::ensure_email_schema(&pool).await?;
    koux_db::ensure_system_prefs_schema(&pool).await?;
    correo_routes::ensure_correo_auth_schema(&pool).await?;
    pin_routes::ensure_pin_schema(&pool).await?;
    let _ = koux_db::chat_sync_ml_local(&pool).await;

    let tpl_dir = std::env::var("KOUX_TEMPLATES_DIR").unwrap_or_else(|_| {
        if std::path::Path::new("rust/templates").exists() {
            "rust/templates".to_string()
        } else {
            "templates".to_string()
        }
    });
    let mut mj = minijinja::Environment::new();
    mj.set_loader(minijinja::path_loader(&tpl_dir));
    mj.add_filter("urlencode", |val: minijinja::Value| -> String {
        let s = val.to_string();
        let mut out = String::with_capacity(s.len());
        for b in s.bytes() {
            match b {
                b'A'..=b'Z' | b'a'..=b'z' | b'0'..=b'9' | b'-' | b'_' | b'.' | b'~' => {
                    out.push(b as char);
                }
                b' ' => out.push('+'),
                _ => out.push_str(&format!("%{b:02X}")),
            }
        }
        out
    });
    mj.add_filter("pesos", |val: minijinja::Value| -> String {
        let raw = val.to_string();
        let trimmed = raw.trim();
        let neg = trimmed.starts_with('-');
        let unsigned = trimmed.strip_prefix('-').unwrap_or(trimmed);
        let mut parts = unsigned.splitn(2, '.');
        let int_part = parts.next().unwrap_or("0");
        let dec_part = parts.next().unwrap_or("");
        let digits: String = int_part.chars().filter(|c| c.is_ascii_digit()).collect();
        let int_str = if digits.is_empty() { "0" } else { &digits };
        let mut grouped = String::with_capacity(int_str.len() + 6);
        for (idx, ch) in int_str.chars().rev().enumerate() {
            if idx > 0 && idx % 3 == 0 {
                grouped.push('.');
            }
            grouped.push(ch);
        }
        let grouped: String = grouped.chars().rev().collect();
        let dec_clean = dec_part.trim_end_matches('0');
        let mut out = if neg { format!("-{grouped}") } else { grouped };
        if !dec_clean.is_empty() {
            let two = if dec_part.len() >= 2 { &dec_part[..2] } else { dec_part };
            if two != "00" && two != "0" {
                out.push(',');
                out.push_str(two);
            }
        }
        out
    });
    let tpl = std::sync::Arc::new(mj);

    let static_dir = std::env::var("KOUX_STATIC_DIR").unwrap_or_else(|_| {
        for cand in ["staticfiles", "static", "../staticfiles", "../static"] {
            if std::path::Path::new(cand).exists() {
                return cand.to_string();
            }
        }
        "static".to_string()
    });

    let (chat_tx, _) = tokio::sync::broadcast::channel::<chat2_routes::ChatSseEvent>(256);
    let state = AppState {
        pool,
        auth_secret,
        tpl,
        cache: std::sync::Arc::new(cache::ReactiveCache::new()),
        chat_tx,
    };
    let protected_routes = Router::new()
        .route("/api/protected/ping", get(protected_ping))
        .route("/api/auth/me", get(auth_me))
        .route("/api/stock/resumen", get(stock_resumen))
        .route("/api/stock/audit", get(stock_audit))
        .route("/api/stock/valorizado", get(stock_valorizado))
        .route("/api/stock/alertas-quiebre", get(stock_alertas_quiebre))
        .route("/api/ventas/por-canal", get(ventas_por_canal))
        .route("/api/ventas/metricas", get(ventas_metricas))
        .route("/api/ventas/top-productos", get(ventas_top_productos))
        .route("/api/ventas/remitos-mayoristas", get(ventas_remitos_mayoristas))
        .route("/api/ventas/seguimiento", get(ventas_seguimiento))
        .route("/api/ventas/evolucion", get(ventas_evolucion))
        .route("/api/ml/pendientes", get(ml_pendientes))
        .route("/api/ml/reclamos-preguntas", get(ml_reclamos_preguntas))
        .route("/api/ml/publicaciones-precios", get(ml_publicaciones_precios))
        .route("/api/ml/simular-push", get(ml_simular_push))
        .route("/api/auditoria/precios", get(auditoria_precios))
        .route("/api/fiscal/retenciones", get(fiscal_retenciones))
        .route("/api/fiscal/conciliacion-retenciones", get(fiscal_conciliacion_retenciones))
        .route("/api/fiscal/emitir-preview", get(fiscal_emitir_preview))
        .route("/dashboard", get(ui_dashboard))
        .route("/api/prod/talleres", get(prod_talleres))
        .route("/api/prod/insumos-criticos", get(prod_insumos_criticos))
        .route("/api/prod/pipeline", get(prod_pipeline))
        .route("/api/prod/proveedores", get(prod_proveedores))
        .route("/api/mkt/clientes", get(mkt_clientes))
        .route("/api/mkt/campana-reactivacion", get(mkt_campana_reactivacion))
        .route("/api/creative/copys-instagram", get(creative_copys_instagram))
        .route("/api/creative/brief-campana", get(creative_brief_campana))
        .route("/api/auditoria/ultimos", get(auditoria_ultimos))
        .route("/api/notificaciones/alertas", get(notificaciones_alertas))
        .route("/api/competencia/resumen", get(competencia_resumen))
        .route("/api/competencia/top-competidores", get(competencia_top))
        .route("/api/competencia/explorar", get(competencia_explorar))
        .route("/api/competencia/cambios-precios", get(competencia_cambios_precios))
        .route("/api/competencia/simular-precio", get(competencia_simular_precio))
        .route("/api/copilot-ads/be-roas", get(copilot_be_roas))
        .route("/api/ml/resumen", get(ml_resumen))
        .route("/api/fiscal/prorrateo", get(fiscal_prorrateo))
        .route("/api/fiscal/vencimientos", get(fiscal_vencimientos))
        .route("/api/fiscal/posicion-iva", get(fiscal_posicion_iva))
        .route("/api/fiscal/auditar-comprobantes", get(fiscal_auditar_comprobantes))
        .route("/api/fiscal/monotributo", get(fiscal_monotributo))
        .route("/api/costos/precios-desactualizados", get(costos_precios_desactualizados))
        .route("/api/costos/punto-equilibrio", get(costos_punto_equilibrio))
        .route("/api/costos/estado-resultados", get(costos_estado_resultados))
        .route("/api/costos/impacto-devaluacion", get(costos_impacto_devaluacion))
        .route("/api/costos/analisis-modelo", get(costos_analisis_modelo))
        .route("/api/costos/margen-por-canal", get(costos_margen_por_canal))
        .route("/api/mkt/precio-objetivo", get(mkt_precio_objetivo))
        .route("/api/mkt/simular-descuento", get(mkt_simular_descuento))
        .route("/api/mkt/reactivar-mensaje", get(mkt_reactivar_mensaje))
        .route("/api/ventas/comparar-periodos", get(ventas_comparar))
        .route("/api/copilot/resumen-general", get(copilot_resumen))
        .route("/api/logistica/panel", get(logistica_panel))
        .route("/api/chat/resumen", get(chat_resumen))
        .route("/api/chat/leer", get(chat_leer))
        .route("/api/mkt/inactivos", get(mkt_inactivos))
        .route("/api/ventas/devoluciones", get(ventas_devoluciones))
        .route("/stock", get(ui_stock))
        .route("/depositos", get(ui_depositos))
        .route("/depositos/{id}", get(ui_deposito_detail))
        .route("/produccion/depositos/{id}", get(ui_deposito_detail))
        .route("/produccion/depositos/{id}/", get(ui_deposito_detail))
        .route("/depositos/crear", post(ui_deposito_crear_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.add_deposito"), require_perm_mw)))
        .route("/depositos/transferir", post(ui_deposito_transferir_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.change_unidadfisica"), require_perm_mw)))
        .route("/unidades/{id}/imprimir-corte", get(ui_unidad_imprimir_corte))
        .route("/produccion/unidades/{id}/imprimir-corte/", get(ui_unidad_imprimir_corte))
        .route("/talleres/pagos/{id}/comprobante", get(ui_taller_pago_comprobante))
        .route("/produccion/pagos/{id}/comprobante/", get(ui_taller_pago_comprobante))
        .route("/talleres", get(ui_talleres).post(ui_talleres_post))
        .route("/partials/talleres-menu", get(ui_partials_talleres_menu))
        .route("/talleres/{id}", get(ui_taller_detail).post(ui_taller_detail_post))
        .route("/talleres/{id}/accion", post(ui_taller_detail_accion_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.change_unidadfisica"), require_perm_mw)))
        .route("/produccion/talleres/{id}", get(ui_taller_detail))
        .route("/produccion/talleres/{id}/", get(ui_taller_detail))
        .route("/talleres/crear", post(ui_talleres_crear_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.add_taller"), require_perm_mw)))
        .route("/talleres/asignar", post(ui_talleres_asignar_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.change_unidadfisica"), require_perm_mw)))
        .route("/talleres/asignar-lote", post(ui_talleres_asignar_lote_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.change_unidadfisica"), require_perm_mw)))
        .route("/talleres/remitos", get(ui_talleres_remitos).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.view_remitotaller"), require_perm_mw)))
        .route("/talleres/remitos/{id}", get(ui_taller_remito_ver).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.view_remitotaller"), require_perm_mw)))
        .route("/produccion/talleres/remitos/{id}/ver/", get(ui_taller_remito_ver).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.view_remitotaller"), require_perm_mw)))
        .route("/talleres/remitos/{id}/eliminar", post(ui_taller_remito_eliminar_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.delete_remitotaller"), require_perm_mw)))
        .route("/talleres/remitos/generar", post(ui_talleres_remitos_generar_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.add_remitotaller"), require_perm_mw)))
        .route("/talleres/pago", post(ui_talleres_pago_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.add_pagotaller"), require_perm_mw)))
        .route("/talleres/pago/{id}/eliminar", post(ui_talleres_pago_eliminar_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.delete_pagotaller"), require_perm_mw)))
        .route("/talleres/configuracion", get(ui_talleres_configuracion_get))
        .route("/produccion/talleres/configuracion/", get(ui_talleres_configuracion_get))
        .route("/talleres/configuracion/{id}", post(ui_talleres_configuracion_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.change_taller"), require_perm_mw)))
        .route("/auditoria", get(ui_auditoria))
        .route("/auditoria/exportar", get(ui_auditoria_exportar))
        .route("/auditoria/exportar/", get(ui_auditoria_exportar))
        .route("/auditoria/detalle", get(ui_auditoria_detalle))
        .route("/ventas", get(ui_ventas))
        .route("/competencia", get(ui_competencia))
        .route("/competencia/exportar", get(ui_competencia_exportar))
        .route("/reportes/competencia/exportar-excel/", get(ui_competencia_exportar))
        .route("/produccion/etiqueta-custom", get(ui_produccion_etiqueta_custom))
        .route("/produccion/etiqueta-custom/", get(ui_produccion_etiqueta_custom))
        .route("/notificaciones", get(ui_notificaciones))
        .route("/notificaciones/{id}/marcar-leida", get(ui_notificacion_marcar_leida_get))
        .route("/pedidos", get(ui_pedidos))
        .route("/pedidos/{id}", get(ui_pedidos_detalle).post(ui_pedidos_detalle_post).route_layer(middleware::from_fn_with_state((state.clone(), "ventas.view_pedido"), require_perm_mw)))
        .route("/pedidos/{id}/entregar", post(ui_pedidos_entregar_post).route_layer(middleware::from_fn_with_state((state.clone(), "ventas.change_pedido"), require_perm_mw)))
        .route("/pedidos/{id}/pagos", post(ui_pedidos_pago_add_post).route_layer(middleware::from_fn_with_state((state.clone(), "ventas.change_pedido"), require_perm_mw)))
        .route("/pedidos/{id}/pagos/agregar", post(ui_pedidos_pago_add_post).route_layer(middleware::from_fn_with_state((state.clone(), "ventas.change_pedido"), require_perm_mw)))
        .route("/ventas/pedidos/{id}/pagos/agregar/", post(ui_pedidos_pago_add_post).route_layer(middleware::from_fn_with_state((state.clone(), "ventas.change_pedido"), require_perm_mw)))
        .route("/pedidos/{id}/pagos/{pago_id}/eliminar", post(ui_pedidos_pago_del_post).route_layer(middleware::from_fn_with_state((state.clone(), "ventas.change_pedido"), require_perm_mw)))
        .route("/pagos/{pago_id}/eliminar", post(ui_pago_eliminar_by_id_post).route_layer(middleware::from_fn_with_state((state.clone(), "ventas.change_pedido"), require_perm_mw)))
        .route("/pedidos/{id}/imagenes", post(ui_pedidos_imagenes_post).route_layer(middleware::from_fn_with_state((state.clone(), "ventas.change_pedido"), require_perm_mw)))
        .route("/pedidos/{id}/imagenes/{img_id}/eliminar", post(ui_pedidos_img_del_post).route_layer(middleware::from_fn_with_state((state.clone(), "ventas.change_pedido"), require_perm_mw)))
        .route("/pedidos/{id}/envio-avanzar", post(ui_pedidos_envio_avanzar_post).route_layer(middleware::from_fn_with_state((state.clone(), "ventas.change_pedido"), require_perm_mw)))
        .route("/ventas/pedidos/{id}/envio/avanzar/", post(ui_pedidos_envio_avanzar_post).route_layer(middleware::from_fn_with_state((state.clone(), "ventas.change_pedido"), require_perm_mw)))
        .route("/pedidos/{id}/vincular-externo", post(ui_pedido_redirect_self_post).route_layer(middleware::from_fn_with_state((state.clone(), "ventas.change_pedido"), require_perm_mw)))
        .route("/pedidos/{id}/desvincular-externo/{vid}", post(ui_pedido_desvincular_ext_post).route_layer(middleware::from_fn_with_state((state.clone(), "ventas.change_pedido"), require_perm_mw)))
        .route("/pedidos/{id}/convertir-a-arreglo", post(ui_pedido_redirect_self_post).route_layer(middleware::from_fn_with_state((state.clone(), "ventas.change_pedido"), require_perm_mw)))
        .route("/detalles/{detalle_id}/eliminar", post(ui_detalle_eliminar_json_post).route_layer(middleware::from_fn_with_state((state.clone(), "ventas.change_pedido"), require_perm_mw)))
        .route("/detalles/{detalle_id}/arreglo", post(ui_detalle_accion_redirect_post).route_layer(middleware::from_fn_with_state((state.clone(), "ventas.change_pedido"), require_perm_mw)))
        .route("/detalles/{detalle_id}/enviar-a-corte", post(ui_detalle_accion_redirect_post).route_layer(middleware::from_fn_with_state((state.clone(), "ventas.change_pedido"), require_perm_mw)))
        .route("/detalles/{detalle_id}/reasignar-taller-arreglo", post(ui_detalle_accion_redirect_post).route_layer(middleware::from_fn_with_state((state.clone(), "ventas.change_pedido"), require_perm_mw)))
        .route("/pedidos/item-arreglo", post(ui_pedidos_item_arreglo_post).route_layer(middleware::from_fn_with_state((state.clone(), "ventas.change_pedido"), require_perm_mw)))
        .route("/pedidos/{id}/eliminar", post(ui_pedidos_eliminar_post).route_layer(middleware::from_fn_with_state((state.clone(), "ventas.delete_pedido"), require_perm_mw)))
        .route("/ventas/clientes/{id}/remito/nuevo", get(ui_ventas_remito_mayorista_crear_get).post(ui_ventas_remito_mayorista_crear_post).route_layer(middleware::from_fn_with_state((state.clone(), "ventas.add_remitomayorista"), require_perm_mw)))
        .route("/ventas/clientes/{id}/remito/nuevo/", get(ui_ventas_remito_mayorista_crear_get).post(ui_ventas_remito_mayorista_crear_post).route_layer(middleware::from_fn_with_state((state.clone(), "ventas.add_remitomayorista"), require_perm_mw)))
        .route("/proveedores", get(ui_proveedores))
        .route("/proveedores/{id}", get(ui_proveedor_detail))
        .route("/produccion/proveedores/{id}/", get(ui_proveedor_detail))
        .route("/proveedores/{id}/compra", post(ui_proveedor_compra_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.add_compraproveedor"), require_perm_mw)))
        .route("/proveedores/compra/{id}/anular", post(ui_proveedor_compra_anular_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.delete_compraproveedor"), require_perm_mw)))
        .route("/proveedores/pago/{id}/eliminar", post(ui_proveedor_pago_eliminar_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.delete_pagoproveedor"), require_perm_mw)))
        .route("/insumos", get(ui_insumos))
        .route("/produccion/insumos/", get(ui_insumos))
        .route("/insumos/exportar", get(ui_insumos_exportar_csv))
        .route("/produccion/insumos/exportar/", get(ui_insumos_exportar_csv))
        .route("/insumos/nuevo", get(ui_insumos_nuevo_get).post(ui_insumos_nuevo_post))
        .route("/produccion/insumos/nuevo/", get(ui_insumos_nuevo_get).post(ui_insumos_nuevo_post))
        .route("/insumos/{id}/editar", get(ui_insumos_editar_get).post(ui_insumos_editar_post))
        .route("/produccion/insumos/{id}/editar/", get(ui_insumos_editar_get).post(ui_insumos_editar_post))
        .route("/insumos/{id}/eliminar", get(ui_insumos_eliminar_get).post(ui_insumos_eliminar_post))
        .route("/produccion/insumos/{id}/eliminar/", get(ui_insumos_eliminar_get).post(ui_insumos_eliminar_post))
        .route("/enviar-a-corte", get(ui_enviar_a_corte_get).post(ui_enviar_a_corte_post))
        .route("/produccion/enviar-a-corte/", get(ui_enviar_a_corte_get).post(ui_enviar_a_corte_post))
        .route("/enviar-a-confeccion", get(ui_enviar_a_confeccion_get).post(ui_enviar_a_confeccion_post))
        .route("/produccion/enviar-a-confeccion/", get(ui_enviar_a_confeccion_get).post(ui_enviar_a_confeccion_post))
        .route("/unidades/nueva", get(ui_unidad_nueva_get).post(ui_unidad_nueva_post))
        .route("/produccion/unidades/nueva/", get(ui_unidad_nueva_get).post(ui_unidad_nueva_post))
        .route("/unidades/{id}", get(ui_unidad_redirect_editar))
        .route("/unidades/{id}/editar", get(ui_unidad_editar_get).post(ui_unidad_editar_post))
        .route("/produccion/unidades/crear", get(ui_unidad_nueva_get).post(ui_unidad_nueva_post))
        .route("/produccion/unidades/{id}/editar", get(ui_unidad_editar_get).post(ui_unidad_editar_post))
        .route("/produccion/unidades/{id}/editar/", get(ui_unidad_editar_get).post(ui_unidad_editar_post))
        .route("/pedidos/exportar", get(ui_pedidos_exportar_csv))
        .route("/ventas/pedidos/exportar/", get(ui_pedidos_exportar_csv))
        .route("/insumos/crear", post(ui_insumos_crear_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.add_insumo"), require_perm_mw)))
        .route("/insumos/{id}/precio", post(ui_insumos_precio_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.change_insumo"), require_perm_mw)))
        .route("/importaciones", get(ui_importaciones_hub))
        .route("/ventas/importaciones", get(ui_importaciones_hub))
        .route("/ventas/importaciones/", get(ui_importaciones_hub))
        .route("/importaciones/mercadolibre", get(ui_importaciones_ml))
        .route("/ventas/importaciones/mercadolibre", get(ui_importaciones_ml))
        .route("/ventas/importaciones/mercadolibre/", get(ui_importaciones_ml))
        .route("/importaciones/mercadolibre/pull", post(ui_importaciones_ml_pull_post))
        .route("/importaciones/mercadolibre/bulk", post(ui_importaciones_ml_bulk_post))
        .route("/ventas/importaciones/mercadolibre/bulk/", post(ui_importaciones_ml_bulk_post))
        .route("/importaciones/mercadolibre/pending-items", get(|| async { axum::response::Redirect::to("/ml/pendientes") }))
        .route("/ventas/importaciones/mercadolibre/pending-items/", get(|| async { axum::response::Redirect::to("/ml/pendientes") }))
        .route("/importaciones/woocommerce", get(ui_importaciones_woo))
        .route("/ventas/importaciones/woocommerce", get(ui_importaciones_woo))
        .route("/ventas/importaciones/woocommerce/", get(ui_importaciones_woo))
        .route("/importaciones/woocommerce/pull", post(ui_importaciones_woo_pull_post))
        .route("/importaciones/woocommerce/bulk", post(ui_importaciones_woo_bulk_post))
        .route("/ventas/importaciones/woocommerce/bulk/", post(ui_importaciones_woo_bulk_post))
        .route("/ventas/canales", get(ui_admin_canales_metodos).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.change_modelo"), require_perm_mw)))
        .route("/ventas/canales/", get(ui_admin_canales_metodos).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.change_modelo"), require_perm_mw)))
        .route("/ventas/estados", get(ui_ventas_estados))
        .route("/ventas/estados/", get(ui_ventas_estados))
        .route("/ventas/costos-envio", get(ui_ventas_costos_envio_get).post(ui_ventas_costos_envio_post))
        .route("/ventas/costos-envio/", get(ui_ventas_costos_envio_get).post(ui_ventas_costos_envio_post))
        .route("/ventas/envios/costos/", get(ui_ventas_costos_envio_get).post(ui_ventas_costos_envio_post))
        .route("/proveedores/insumo", post(ui_proveedores_insumo_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.add_movimientoinsumo"), require_perm_mw)))
        .route("/proveedores/pago", post(ui_proveedores_pago_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.add_pagoproveedor"), require_perm_mw)))
        .route("/ml", get(ui_ml))
        .route("/fiscal", get(ui_fiscal))
        .route("/costos", get(ui_costos))
        .route("/costos/fijos", get(ui_costos_fijos).post(ui_costos_fijos_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.view_costofijo"), require_perm_mw)))
        .route("/costos/fijos/{id}/toggle", post(ui_costos_fijos_toggle_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.change_costofijo"), require_perm_mw)))
        .route("/admin/ajustes", get(ui_admin_ajustes))
        .route("/produccion/ajustes/", get(ui_admin_ajustes))
        .route("/admin/integraciones", get(ui_admin_ajustes).post(ui_admin_integraciones_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.change_modelo"), require_perm_mw)))
        .route("/stock/reconciliar-preview", get(ui_stock_reconciliar_preview))
        .route("/stock/reconciliar-apply", post(ui_stock_reconciliar_apply_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.change_unidadfisica"), require_perm_mw)))
        .route("/stock/unidades", get(ui_stock_unidades).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.view_unidadfisica"), require_perm_mw)))
        .route("/stock/lote", post(ui_stock_lote_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.add_unidadfisica"), require_perm_mw)))
        .route("/stock/transicion", post(ui_stock_transicion_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.change_unidadfisica"), require_perm_mw)))
        .route("/pedidos/estado", post(ui_pedidos_estado_post).route_layer(middleware::from_fn_with_state((state.clone(), "ventas.change_pedido"), require_perm_mw)))
        .route("/pedidos/asignar-unidad", post(ui_pedidos_asignar_unidad_post).route_layer(middleware::from_fn_with_state((state.clone(), "ventas.change_pedido"), require_perm_mw)))
        .route("/pedidos/pago", post(ui_pedidos_pago_post).route_layer(middleware::from_fn_with_state((state.clone(), "ventas.change_pedido"), require_perm_mw)))
        .route("/pedidos/pago-eliminar", post(ui_pedidos_pago_eliminar_post).route_layer(middleware::from_fn_with_state((state.clone(), "ventas.change_pedido"), require_perm_mw)))
        .route("/pedidos/agregar-item", post(ui_pedidos_agregar_item_post).route_layer(middleware::from_fn_with_state((state.clone(), "ventas.change_pedido"), require_perm_mw)))
        .route("/pedidos/item-precio", post(ui_pedidos_item_precio_post).route_layer(middleware::from_fn_with_state((state.clone(), "ventas.change_pedido"), require_perm_mw)))
        .route("/pedidos/item-eliminar", post(ui_pedidos_item_eliminar_post).route_layer(middleware::from_fn_with_state((state.clone(), "ventas.change_pedido"), require_perm_mw)))
        .route("/pedidos/{id}/remito", get(ui_pedidos_remito).route_layer(middleware::from_fn_with_state((state.clone(), "ventas.view_pedido"), require_perm_mw)))
        .route("/ventas/pedidos/{id}/remito/", get(ui_pedidos_remito).route_layer(middleware::from_fn_with_state((state.clone(), "ventas.view_pedido"), require_perm_mw)))
        .route("/api/fiscal/factura-typst", get(fiscal_factura_typst))
        .route("/api/ventas/remito-mayorista-typst", get(ventas_remito_mayorista_typst))
        .route("/api/produccion/remito-taller-typst", get(produccion_remito_taller_typst))
        .route("/api/fiscal/libro-iva-zip", get(api_fiscal_libro_iva_zip))
        .route("/api/fiscal/sifere-txt", get(api_fiscal_sifere_txt))
        .route("/api/fiscal/comprobante-pdf", get(api_fiscal_comprobante_pdf))
        .route("/competencia/explorar", get(ui_competencia_explorar))
        .route("/competencia/cambios", get(ui_competencia_cambios))
        .route("/api/competencia/exportar-csv", get(api_competencia_exportar_csv))
        .route("/notificaciones/configuracion", get(ui_notificaciones_configuracion).post(ui_notificaciones_configuracion_post))
        .route("/notificaciones/badge", get(ui_notificaciones_badge))
        .route("/chat/unread-badge", get(ui_chat_unread_badge))
        .route("/notificaciones/generar", post(ui_notificaciones_generar_post))
        .route("/auditoria/precios", get(ui_auditoria_precios))
        .route("/produccion/pipeline", get(ui_produccion_pipeline))
        .route("/produccion/insumos-criticos", get(ui_produccion_insumos_criticos))
        .route("/logistica", get(ui_logistica))
        .route("/logistica/movimiento", post(ui_logistica_movimiento_post).route_layer(middleware::from_fn_with_state((state.clone(), "ventas.change_pedido"), require_perm_mw)))
        .route("/chat", get(ui_chat))
        .route("/chat/api/conversaciones/", get(api_chat_conversaciones))
        .route("/chat/api/conversaciones/{id}/mensajes/", get(api_chat_mensajes))
        .route("/chat/api/conversaciones/{id}/enviar/", post(parity_routes::api_chat_enviar_post))
        .route("/chat/api/conversaciones/{id}/toggle-en-curso/", post(parity_routes::api_chat_toggle_en_curso_post))
        .route("/chat/api/conversaciones/{id}/cambiar-estado/", post(parity_routes::api_chat_cambiar_estado_post))
        .route("/chat/api/conversaciones/{id}/guardar-notas/", post(parity_routes::api_chat_guardar_notas_post))
        .route("/chat/api/conversaciones/{id}/vincular/", post(parity_routes::api_chat_vincular_post))
        .route("/chat/api/pedidos-recientes/", get(parity_routes::api_chat_pedidos_recientes_get))
        .route("/chat/api/pedidos-recientes", get(parity_routes::api_chat_pedidos_recientes_get))
        .route("/chat/api/conversaciones/{id}/toggle-auto-reply/", post(chat2_routes::api_chat_toggle_auto_reply_post))
        .route("/chat/api/conversaciones/{id}/marcar-visto/", post(chat2_routes::api_chat_marcar_visto_post))
        .route("/chat/api/media/{id}/", get(chat2_routes::api_chat_media_get))
        .route("/chat/api/media/{id}", get(chat2_routes::api_chat_media_get))
        .route("/chat/api/prioritize-ml/", post(chat2_routes::api_chat_prioritize_ml_post))
        .route("/chat/api/backfill-ml/", post(chat2_routes::api_chat_backfill_ml_post))
        .route("/admin/ajustes/chat-prioritize-ml", post(chat2_routes::ui_admin_ajustes_chat_prioritize_ml_post))
        .route("/seleccionar-perfil", get(pin_routes::ui_seleccionar_perfil_get))
        .route("/api/auth/pin-status", get(pin_routes::api_pin_status))
        .route("/api/auth/pin-switch", post(pin_routes::api_pin_switch_post))
        .route("/api/auth/pin-clear", post(pin_routes::api_pin_clear_post))
        .route("/api/auth/pin-device-policy", post(pin_routes::api_pin_device_policy_post))
        .route("/perfiles", get(pin_routes::ui_perfiles_admin_get))
        .route("/perfiles/crear", post(pin_routes::ui_perfiles_crear_post))
        .route("/perfiles/{id}/editar", post(pin_routes::ui_perfiles_editar_post))
        .route("/perfiles/{id}/toggle", post(pin_routes::ui_perfiles_toggle_post))
        .route("/perfiles/device-policy", post(pin_routes::ui_perfiles_device_policy_post))
        .route("/usuarios/perfil", get(ui_perfil))
        .route("/api/channels/ml-publicaciones", get(channels_routes::api_channels_ml_publicaciones))
        .route("/api/channels/ml-publicaciones/{item_id}/detail", get(channels_routes::api_channels_ml_pub_detail))
        .route("/api/channels/ml-publicaciones/{item_id}/update", post(channels_routes::api_channels_ml_pub_update))
        .route("/api/channels/ml-publicaciones/{item_id}/toggle-status", post(channels_routes::api_channels_ml_pub_toggle_status))
        .route("/partials/channels/ml-publicaciones", get(channels_routes::partial_channels_ml_publicaciones))
        .route("/api/channels/woo-publicaciones", get(channels_routes::api_channels_woo_publicaciones))
        .route("/partials/channels/woo-publicaciones", get(channels_routes::partial_channels_woo_publicaciones))
        .route("/partials/channels/meta-publicaciones", get(channels_routes::partial_channels_meta_publicaciones))
        .route("/partials/channels/meta-ads", get(channels_routes::partial_channels_meta_ads))
        .route("/partials/channels/email", get(email_routes::partial_channels_email))
        .route("/partials/channels/email/sync", post(email_routes::partial_email_sync_post))
        .route("/partials/channels/email/send", post(email_routes::partial_email_send_post))
        .route("/partials/channels/email/accounts/save", post(email_routes::partial_email_account_save_post))
        .route("/partials/channels/email/accounts/{id}/test", post(email_routes::partial_email_account_test_post))
        .route("/partials/channels/email/accounts/{id}/delete", post(email_routes::partial_email_account_delete_post))
        .route("/partials/channels/email/messages/{id}/read", post(email_routes::partial_email_message_read_post))
        .route("/partials/channels/email/messages/{id}/star", post(email_routes::partial_email_message_star_post))
        .route("/partials/channels/email/messages/{id}/move", post(email_routes::partial_email_message_move_post))
        .route("/api/email/accounts", get(email_routes::api_email_accounts_list).post(email_routes::api_email_accounts_upsert))
        .route("/api/email/accounts/{id}/test", post(email_routes::api_email_account_test))
        .route("/api/email/accounts/{id}/delete", post(email_routes::api_email_account_delete))
        .route("/api/email/sync", post(email_routes::api_email_sync))
        .route("/api/email/messages", get(email_routes::api_email_messages_list))
        .route("/api/email/messages/{id}", get(email_routes::api_email_message_detail))
        .route("/api/email/messages/{id}/read", post(email_routes::api_email_message_read))
        .route("/api/email/messages/{id}/star", post(email_routes::api_email_message_star))
        .route("/api/email/messages/{id}/move", post(email_routes::api_email_message_move))
        .route("/api/email/send", post(email_routes::api_email_send))
        .route("/api/email/clientes-suggest", get(email_routes::api_email_clientes_suggest))
        .route("/chat/api/conversaciones/{id}/sugerir-respuesta/", post(chat2_routes::api_chat_sugerir_respuesta_post))
        .route("/chat/api/auto-reply-rules", get(chat2_routes::api_chat_autoreply_rules_get).post(chat2_routes::api_chat_autoreply_rules_post))
        .route("/chat/api/stream", get(chat2_routes::api_chat_stream))
        .route("/chat/api/widget-state", get(chat2_routes::api_chat_widget_state))
        .route("/admin/ajustes/chat-bubbles", post(chat2_routes::ui_admin_ajustes_chat_bubbles_post))
        .route("/admin/ajustes/home-default", post(chat2_routes::ui_admin_ajustes_home_default_post))
        .route("/admin/ajustes/correo-auth", post(correo_routes::ui_admin_ajustes_correo_auth_post))
        .route("/pedidos/{id}/correo/refresh", post(correo_routes::api_pedido_correo_refresh_post))
        .route("/logistica/refresh-envios", post(correo_routes::api_logistica_refresh_all_post))
        .route("/pedidos/{id}/etiqueta-correo", get(correo_routes::ui_pedido_etiqueta_correo_get))
        .route("/pedidos/{id}/etiqueta-ml", get(parity_routes::ui_pedido_etiqueta_ml_get))
        .route("/api/header/integrations-pending", get(chat2_routes::api_header_integrations_pending))
        .route("/api/cache/stats", get(chat2_routes::api_cache_stats_get))
        .route("/api/cache/invalidate-all", post(chat2_routes::api_cache_invalidate_all_post))
        .route("/chat/api/sincronizar-ml/", post(parity_routes::api_chat_sincronizar_ml_post))
        .route("/meta", get(meta_routes::ui_meta_hub))
        .route("/meta/publicaciones", get(meta_routes::ui_meta_publicaciones))
        .route("/meta/publicaciones/nueva", get(meta_routes::ui_meta_publicacion_nueva_get).post(meta_routes::ui_meta_publicacion_nueva_post))
        .route("/meta/publicaciones/{id}/publicar", post(meta_routes::ui_meta_publicacion_publicar_post))
        .route("/meta/publicaciones/{id}/eliminar", post(meta_routes::ui_meta_publicacion_eliminar_post))
        .route("/meta/ads", get(meta_routes::ui_meta_ads))
        .route("/meta/ads/sync", post(meta_routes::ui_meta_ads_sync_post))
        .route("/meta/ads/vincular-modelo", post(meta_routes::ui_meta_ads_vincular_modelo_post))
        .route("/meta/ads/campanas/{id}/estado", post(meta_routes::ui_meta_ads_campana_estado_post))
        .route("/meta/configuracion", get(meta_routes::ui_meta_configuracion_get).post(meta_routes::ui_meta_configuracion_post))
        .route("/api/meta/insights", get(meta_routes::api_meta_insights))
        .route("/api/meta/publicaciones", get(meta_routes::api_meta_publicaciones))
        .route("/importaciones/mercadolibre/{order_id}/prefill", get(parity_routes::ui_ml_order_prefill))
        .route("/importaciones/woocommerce/{order_id}/prefill", get(parity_routes::ui_woo_order_prefill))
        .route("/importaciones/woocommerce/pull-live", post(parity_routes::ui_woo_pull_live_post))
        .route("/ml/ordenes/{shipment_id}/etiqueta", get(parity_routes::ui_ml_etiqueta_get))
        .route("/ml/publicaciones/push-precios", post(parity_routes::ui_ml_push_precios_post))
        .route("/woo/push-precios", post(parity_routes::ui_woo_push_precios_post))
        .route("/chat/meta", get(ui_chat_meta_get).post(ui_chat_meta_post).route_layer(middleware::from_fn_with_state((state.clone(), "chat_center.change_conversacionchat"), require_perm_mw)))
        .route("/chat/meta/cookies", post(meta_fallback_routes::ui_chat_meta_cookies_post).route_layer(middleware::from_fn_with_state((state.clone(), "chat_center.change_conversacionchat"), require_perm_mw)))
        .route("/chat/ajustes/meta/", get(ui_chat_meta_get).post(ui_chat_meta_post).route_layer(middleware::from_fn_with_state((state.clone(), "chat_center.change_conversacionchat"), require_perm_mw)))
        .route("/chat/hilo", get(ui_chat_hilo))
        .route("/chat/responder", post(ui_chat_responder_post).route_layer(middleware::from_fn_with_state((state.clone(), "chat_center.change_conversacionchat"), require_perm_mw)))
        .route("/marketing", get(ui_marketing))
        .route("/ventas/reportes", get(ui_ventas_reportes))
        .route("/ventas/reportes/comparacion", get(ui_ventas_reportes_comparacion))
        .route("/reportes/comparacion/", get(ui_ventas_reportes_comparacion))
        .route("/ventas/reportes/mes-detalle", get(ui_ventas_reportes_mes_detalle))
        .route("/reportes/mes-detalle/", get(ui_ventas_reportes_mes_detalle))
        .route("/ventas/reportes/modelo-talles", get(ui_ventas_reportes_modelo_talles))
        .route("/reportes/modelo-talles/", get(ui_ventas_reportes_modelo_talles))
        .route("/ventas/reportes/exportar", get(ui_ventas_reportes_exportar))
        .route("/reportes/exportar/", get(ui_ventas_reportes_exportar))
        .route("/ventas/prontera", get(ui_ventas_prontera).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.change_modelo"), require_perm_mw)))
        .route("/ventas/prontera/backup", post(ui_ventas_prontera_backup_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.change_modelo"), require_perm_mw)))
        .route("/ventas/prontera/ajuste", post(ui_ventas_prontera_ajuste_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.change_modelo"), require_perm_mw)))
        .route("/ventas/devoluciones", get(ui_ventas_devoluciones))
        .route("/ventas/devoluciones/registrar", post(ui_ventas_devoluciones_registrar_post).route_layer(middleware::from_fn_with_state((state.clone(), "ventas.change_pedido"), require_perm_mw)))
        .route("/ventas/mayoristas", get(ui_ventas_mayoristas))
        .route("/ventas/remitos/{id}", get(ui_ventas_remito_ver))
        .route("/ventas/remitos/{id}/", get(ui_ventas_remito_ver))
        .route("/ventas/clientes", get(ui_ventas_clientes).post(ui_ventas_clientes_post).route_layer(middleware::from_fn_with_state((state.clone(), "ventas.view_cliente"), require_perm_mw)))
        .route("/ventas/clientes/exportar", get(ui_ventas_clientes_exportar))
        .route("/ventas/clientes/exportar/", get(ui_ventas_clientes_exportar))
        .route("/ventas/clientes/{id}", get(ui_ventas_cliente_detail).route_layer(middleware::from_fn_with_state((state.clone(), "ventas.view_cliente"), require_perm_mw)))
        .route("/ventas/clientes/{id}/", get(ui_ventas_cliente_detail).route_layer(middleware::from_fn_with_state((state.clone(), "ventas.view_cliente"), require_perm_mw)))
        .route("/ventas/clientes/{id}/editar", post(ui_ventas_cliente_editar_post).route_layer(middleware::from_fn_with_state((state.clone(), "ventas.change_cliente"), require_perm_mw)))
        .route("/papelera", get(ui_papelera))
        .route("/ventas/papelera/", get(ui_papelera))
        .route("/produccion/papelera/", get(ui_papelera))
        .route("/papelera/restaurar", post(ui_papelera_restaurar_post))
        .route("/ml/reclamos", get(ui_ml_reclamos))
        .route("/ml/pendientes", get(ui_ml_pendientes).route_layer(middleware::from_fn_with_state((state.clone(), "ventas.view_modelomercadolibre"), require_perm_mw)))
        .route("/ml/pendientes/vincular", post(ui_ml_pendientes_vincular_post).route_layer(middleware::from_fn_with_state((state.clone(), "ventas.change_modelomercadolibre"), require_perm_mw)))
        .route("/ml/pendientes/descartar", post(ui_ml_pendientes_descartar_post).route_layer(middleware::from_fn_with_state((state.clone(), "ventas.change_modelomercadolibre"), require_perm_mw)))
        .route("/ml/preguntas/responder", post(ui_ml_preguntas_responder_post).route_layer(middleware::from_fn_with_state((state.clone(), "ventas.change_pedido"), require_perm_mw)))
        .route("/ml/precios", get(ui_ml_precios))
        .route("/costos/equilibrio", get(ui_costos_equilibrio))
        .route("/fiscal/posicion-iva", get(ui_fiscal_posicion_iva))
        .route("/fiscal/importar-retenciones", post(ui_fiscal_importar_retenciones_post).route_layer(middleware::from_fn_with_state((state.clone(), "fiscal.view_comprobanteventa"), require_perm_mw)))
        .route("/fiscal/compra", post(ui_fiscal_compra_post).route_layer(middleware::from_fn_with_state((state.clone(), "fiscal.add_comprobantecompra"), require_perm_mw)))
        .route("/fiscal/sifere", get(ui_fiscal_sifere))
        .route("/fiscal/vencimientos", get(ui_fiscal_vencimientos))
        .route("/fiscal/comprobantes-venta", get(ui_fiscal_comprobantes_venta).route_layer(middleware::from_fn_with_state((state.clone(), "fiscal.view_comprobanteventa"), require_perm_mw)))
        .route("/fiscal/comprobantes-venta/{id}/imprimir", get(ui_fiscal_imprimir_factura).route_layer(middleware::from_fn_with_state((state.clone(), "fiscal.view_comprobanteventa"), require_perm_mw)))
        .route("/fiscal/comprobantes-venta/{id}/imprimir/", get(ui_fiscal_imprimir_factura).route_layer(middleware::from_fn_with_state((state.clone(), "fiscal.view_comprobanteventa"), require_perm_mw)))
        .route("/fiscal/comprobantes/{id}/imprimir", get(ui_fiscal_imprimir_factura).route_layer(middleware::from_fn_with_state((state.clone(), "fiscal.view_comprobanteventa"), require_perm_mw)))
        .route("/fiscal/facturar/{id}", get(ui_fiscal_facturar_pedido).route_layer(middleware::from_fn_with_state((state.clone(), "fiscal.add_comprobanteventa"), require_perm_mw)))
        .route("/fiscal/facturar/{id}/", get(ui_fiscal_facturar_pedido).route_layer(middleware::from_fn_with_state((state.clone(), "fiscal.add_comprobanteventa"), require_perm_mw)))
        .route("/fiscal/manual", get(ui_fiscal_manual))
        .route("/fiscal/manual/", get(ui_fiscal_manual))
        .route("/fiscal/comprobantes-venta/{id}/nota-credito", get(ui_fiscal_nota_credito).route_layer(middleware::from_fn_with_state((state.clone(), "fiscal.view_comprobanteventa"), require_perm_mw)))
        .route("/fiscal/nota-credito/{id}", get(ui_fiscal_nota_credito).route_layer(middleware::from_fn_with_state((state.clone(), "fiscal.view_comprobanteventa"), require_perm_mw)))
        .route("/fiscal/facturar-manual", get(ui_fiscal_facturar_manual).route_layer(middleware::from_fn_with_state((state.clone(), "fiscal.add_comprobanteventa"), require_perm_mw)))
        .route("/fiscal/facturar-manual/emitir", post(ui_fiscal_facturar_manual_emitir).route_layer(middleware::from_fn_with_state((state.clone(), "fiscal.add_comprobanteventa"), require_perm_mw)))
        .route("/fiscal/test-conexion", get(ui_fiscal_test_conexion).route_layer(middleware::from_fn_with_state((state.clone(), "fiscal.view_comprobanteventa"), require_perm_mw)))
        .route("/fiscal/comprobantes-compra", get(ui_fiscal_comprobantes_compra).route_layer(middleware::from_fn_with_state((state.clone(), "fiscal.view_comprobantecompra"), require_perm_mw)))
        .route("/fiscal/comprobantes-compra/crear", get(ui_fiscal_comprobante_compra_crear_get).post(ui_fiscal_comprobante_compra_crear_post).route_layer(middleware::from_fn_with_state((state.clone(), "fiscal.add_comprobantecompra"), require_perm_mw)))
        .route("/fiscal/comprobantes-compra/{id}/editar", get(ui_fiscal_comprobante_compra_editar_get).post(ui_fiscal_comprobante_compra_editar_post).route_layer(middleware::from_fn_with_state((state.clone(), "fiscal.change_comprobantecompra"), require_perm_mw)))
        .route("/fiscal/comprobantes-compra/{id}/eliminar", post(ui_fiscal_comprobante_compra_eliminar_post).route_layer(middleware::from_fn_with_state((state.clone(), "fiscal.delete_comprobantecompra"), require_perm_mw)))
        .route("/fiscal/retenciones", get(ui_fiscal_retenciones).route_layer(middleware::from_fn_with_state((state.clone(), "fiscal.view_retencionsufrida"), require_perm_mw)))
        .route("/fiscal/retenciones/crear", get(ui_fiscal_retencion_crear_get).post(ui_fiscal_retencion_crear_post).route_layer(middleware::from_fn_with_state((state.clone(), "fiscal.add_retencionsufrida"), require_perm_mw)))
        .route("/fiscal/retenciones/{id}/editar", get(ui_fiscal_retencion_editar_get).post(ui_fiscal_retencion_editar_post).route_layer(middleware::from_fn_with_state((state.clone(), "fiscal.change_retencionsufrida"), require_perm_mw)))
        .route("/fiscal/retenciones/{id}/eliminar", post(ui_fiscal_retencion_eliminar_post).route_layer(middleware::from_fn_with_state((state.clone(), "fiscal.delete_retencionsufrida"), require_perm_mw)))
        .route("/fiscal/conciliar", post(ui_fiscal_conciliar_post).route_layer(middleware::from_fn_with_state((state.clone(), "fiscal.change_retencionsufrida"), require_perm_mw)))
        .route("/fiscal/marcar-aplicadas", post(ui_fiscal_marcar_aplicadas_post).route_layer(middleware::from_fn_with_state((state.clone(), "fiscal.change_retencionsufrida"), require_perm_mw)))
        .route("/fiscal/libro-iva", get(ui_fiscal_libro_iva).route_layer(middleware::from_fn_with_state((state.clone(), "fiscal.view_comprobanteventa"), require_perm_mw)))
        .route("/fiscal/topes-monotributo", get(ui_fiscal_topes_monotributo).route_layer(middleware::from_fn_with_state((state.clone(), "fiscal.view_comprobanteventa"), require_perm_mw)))
        .route("/fiscal/jurisdicciones", get(ui_fiscal_jurisdicciones).route_layer(middleware::from_fn_with_state((state.clone(), "fiscal.view_jurisdiccion"), require_perm_mw)))
        .route("/fiscal/jurisdicciones/{id}", post(ui_fiscal_jurisdiccion_update_post).route_layer(middleware::from_fn_with_state((state.clone(), "fiscal.change_jurisdiccion"), require_perm_mw)))
        .route("/fiscal/alicuotas", get(ui_fiscal_alicuotas).route_layer(middleware::from_fn_with_state((state.clone(), "fiscal.view_alicuotaiva"), require_perm_mw)))
        .route("/fiscal/alicuotas/{id}/toggle", post(ui_fiscal_alicuota_toggle_post).route_layer(middleware::from_fn_with_state((state.clone(), "fiscal.change_alicuotaiva"), require_perm_mw)))
        .route("/costos/estado-resultados", get(ui_costos_pnl))
        .route("/costos/devaluacion", get(ui_costos_devaluacion))
        .route("/mkt/precio-objetivo", get(ui_mkt_precio_objetivo))
        .route("/competencia/simular", get(ui_competencia_simular))
        .route("/costos/margen-canal", get(ui_costos_margen_canal))
        .route("/costos/be-roas", get(ui_costos_be_roas))
        .route("/ml/simular-push", get(ui_ml_simular_push))
        .route("/modelos", get(ui_admin_modelos).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.change_modelo"), require_perm_mw)))
        .route("/modelos/", get(ui_admin_modelos).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.change_modelo"), require_perm_mw)))
        .route("/admin/modelos", get(|| async { axum::response::Redirect::permanent("/modelos") }))
        .route("/admin/modelos/", get(|| async { axum::response::Redirect::permanent("/modelos/") }))
        .route("/admin/modelos/{*rest}", get(|axum::extract::Path(rest): axum::extract::Path<String>| async move { axum::response::Redirect::permanent(&format!("/modelos/{rest}")) }))
        .route("/modelos/{id}/quick-add", post(ui_admin_modelo_quick_add_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.add_unidadfisica"), require_perm_mw)))
        .route("/modelos/{id}", get(ui_admin_modelo_ficha).post(ui_admin_modelo_editar_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.view_modelo"), require_perm_mw)))
        .route("/modelos/{id}/editar", post(ui_admin_modelo_editar_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.change_modelo"), require_perm_mw)))
        .route("/modelos/{id}/agregar-color", post(ui_admin_modelo_agregar_color_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.add_modelo"), require_perm_mw)))
        .route("/modelos/{id}/duplicar", post(ui_admin_modelo_duplicar_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.add_modelo"), require_perm_mw)))
        .route("/modelos/{id}/eliminar-confirm", get(ui_admin_modelo_eliminar_confirm_get).post(ui_admin_modelo_eliminar_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.delete_modelo"), require_perm_mw)))
        .route("/modelos/{id}/eliminar", post(ui_admin_modelo_eliminar_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.delete_modelo"), require_perm_mw)))
        .route("/modelos/{id}/insumos-json", get(ui_admin_modelo_insumos_json).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.view_modelo"), require_perm_mw)))
        .route("/modelos/{nombre}/unidades", get(ui_admin_modelo_unidades).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.view_modelo"), require_perm_mw)))
        .route("/modelos/nuevo", get(ui_admin_modelo_nuevo_get).post(ui_admin_modelos_crear_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.add_modelo"), require_perm_mw)))
        .route("/modelos/crear", get(ui_admin_modelo_nuevo_get).post(ui_admin_modelos_crear_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.add_modelo"), require_perm_mw)))
        .route("/modelos/precio", get(ui_admin_modelos_precio_get).post(ui_admin_modelos_precio_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.change_modelo"), require_perm_mw)))
        .route("/admin/edicion-masiva-precios", get(ui_admin_edicion_masiva_precios).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.change_modelo"), require_perm_mw)))
        .route("/produccion/ajustes/edicion-masiva-precios/", get(ui_admin_edicion_masiva_precios).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.change_modelo"), require_perm_mw)))
        .route("/admin/edicion-masiva-precios/guardar", post(ui_admin_edicion_masiva_guardar_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.change_modelo"), require_perm_mw)))
        .route("/admin/canales-metodos", get(ui_admin_canales_metodos).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.change_modelo"), require_perm_mw)))
        .route("/produccion/ajustes/canales-metodos/", get(ui_admin_canales_metodos).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.change_modelo"), require_perm_mw)))
        .route("/admin/canales-metodos/canal", post(ui_admin_canales_metodos_canal_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.change_modelo"), require_perm_mw)))
        .route("/admin/canales-metodos/esquema", post(ui_admin_canales_metodos_esquema_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.change_modelo"), require_perm_mw)))
        .route("/admin/canales-metodos/anular", post(ui_admin_canales_metodos_anular_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.change_modelo"), require_perm_mw)))
        .route("/produccion/ajustes/canales-metodos/canal/", post(api_ajustes_canales_canal_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.change_modelo"), require_perm_mw)))
        .route("/produccion/ajustes/canales-metodos/esquema/", post(api_ajustes_canales_esquema_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.change_modelo"), require_perm_mw)))
        .route("/produccion/ajustes/canales-metodos/esquema/anular/", post(api_ajustes_canales_esquema_anular_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.change_modelo"), require_perm_mw)))
        .route("/admin/precios-categorias", get(ui_admin_precios_categorias).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.view_preciocategoria"), require_perm_mw)))
        .route("/admin/precios-categorias/{id}", post(ui_admin_precios_categoria_update_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.change_preciocategoria"), require_perm_mw)))
        .route("/admin/precios-masivos", post(ui_admin_precios_masivos_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.change_modelo"), require_perm_mw)))
        .route("/admin/tipo-cambio", get(ui_admin_tipo_cambio).post(ui_admin_tipo_cambio_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.view_tipocambio"), require_perm_mw)))
        .route("/admin/tipo-cambio/crear", get(ui_admin_tipo_cambio_crear_get).post(ui_admin_tipo_cambio_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.view_tipocambio"), require_perm_mw)))
        .route("/admin/tipo-cambio/{id}/editar", get(ui_admin_tipo_cambio_editar_get).post(ui_admin_tipo_cambio_editar_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.view_tipocambio"), require_perm_mw)))
        .route("/admin/tipo-cambio/{id}/eliminar", get(ui_admin_tipo_cambio_eliminar_get).post(ui_admin_tipo_cambio_eliminar).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.view_tipocambio"), require_perm_mw)))
        .route("/admin/costos-masivos", get(ui_admin_costos_masivos_get).post(ui_admin_costos_masivos_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.change_modelo"), require_perm_mw)))
        .route("/produccion/ajustes/costos-masivos/", get(ui_admin_costos_masivos_get).post(ui_admin_costos_masivos_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.change_modelo"), require_perm_mw)))
        .route("/ventas/nuevo-pedido", get(ui_ventas_nuevo_pedido_get).post(ui_ventas_nuevo_pedido_post).route_layer(middleware::from_fn_with_state((state.clone(), "ventas.add_pedido"), require_perm_mw)))
        .route("/admin/configuracion-fiscal", get(ui_admin_configuracion_fiscal).post(ui_admin_configuracion_fiscal_post).route_layer(middleware::from_fn_with_state((state.clone(), "fiscal.view_comprobanteventa"), require_perm_mw)))
        .route("/fiscal/configuracion", get(ui_admin_configuracion_fiscal).post(ui_admin_configuracion_fiscal_post).route_layer(middleware::from_fn_with_state((state.clone(), "fiscal.view_comprobanteventa"), require_perm_mw)))
        .route("/fiscal/configuracion/", get(ui_admin_configuracion_fiscal).post(ui_admin_configuracion_fiscal_post).route_layer(middleware::from_fn_with_state((state.clone(), "fiscal.view_comprobanteventa"), require_perm_mw)))
        .route("/admin/talleres", get(ui_admin_talleres).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.change_modelo"), require_perm_mw)))
        .route("/usuarios", get(ui_usuarios).route_layer(middleware::from_fn_with_state((state.clone(), "auth.view_user"), require_perm_mw)))
        .route("/usuarios/roles", get(ui_usuarios_roles).route_layer(middleware::from_fn_with_state((state.clone(), "auth.view_user"), require_perm_mw)))
        .route("/usuarios/roles/", get(ui_usuarios_roles).route_layer(middleware::from_fn_with_state((state.clone(), "auth.view_user"), require_perm_mw)))
        .route("/usuarios/roles/crear", post(ui_usuarios_roles_crear_post).route_layer(middleware::from_fn_with_state((state.clone(), "auth.add_user"), require_perm_mw)))
        .route("/usuarios/roles/{id}/eliminar", post(ui_usuarios_roles_eliminar_post).route_layer(middleware::from_fn_with_state((state.clone(), "auth.delete_user"), require_perm_mw)))
        .route("/usuarios/crear", post(ui_usuarios_crear_post).route_layer(middleware::from_fn_with_state((state.clone(), "auth.add_user"), require_perm_mw)))
        .route("/usuarios/toggle", post(ui_usuarios_toggle_post).route_layer(middleware::from_fn_with_state((state.clone(), "auth.change_user"), require_perm_mw)))
        .route("/usuarios/{id}/toggle", post(ui_usuarios_toggle_by_id_post).route_layer(middleware::from_fn_with_state((state.clone(), "auth.change_user"), require_perm_mw)))
        .route("/perfil", get(ui_perfil))
        .route("/usuarios/mi-perfil/", get(ui_perfil))
        .route("/perfil/password", post(ui_perfil_password_post))
        .route("/notificaciones/leer", post(ui_notificaciones_leer_post))
        .route("/notificaciones/leer-todas", post(ui_notificaciones_leer_todas_post))
        .route("/competencia/importar", get(parity_routes::ui_competencia_importar_get).post(ui_competencia_importar_post).route_layer(middleware::from_fn_with_state((state.clone(), "competencia.add_loteimportacioncompetencia"), require_perm_mw)))
        .route("/reportes/competencia/publicacion/{id}/actualizar/", post(parity_routes::ui_competencia_pub_actualizar_post))
        .route("/api/media/upload", post(api_media_upload))
        // --- Fase F: Rutas originales Django (cutover-ready, manteniendo /* intacto) ---
        // Auditoria
        .route("/auditoria/", get(ui_auditoria))
        // Notificaciones
        .route("/notificaciones/", get(ui_notificaciones))
        // Competencia (/reportes/competencia/)
        .route("/reportes/competencia", get(ui_competencia))
        .route("/reportes/competencia/", get(ui_competencia))
        .route("/reportes/competencia/explorar", get(ui_competencia_explorar))
        .route("/reportes/competencia/cambios", get(ui_competencia_cambios))
        .route("/reportes/competencia/simular", get(ui_competencia_simular))
        .route("/reportes/competencia/importar", get(parity_routes::ui_competencia_importar_get).post(ui_competencia_importar_post).route_layer(middleware::from_fn_with_state((state.clone(), "competencia.add_loteimportacioncompetencia"), require_perm_mw)))
        .route("/reportes/competencia/publicacion/{id}/historial/", get(ui_competencia_pub_historial))
        // Chat Center (/chat/)
        .route("/chat/", get(ui_chat))
        // Fiscal (/fiscal/)
        .route("/fiscal/", get(ui_fiscal))
        // Ventas (/ventas/) & Reportes (/reportes/)
        .route("/ventas/", get(ui_ventas))
        .route("/ventas/pedidos", get(ui_pedidos))
        .route("/ventas/pedidos/", get(ui_pedidos))
        .route("/ventas/pedidos/nuevo", get(ui_ventas_nuevo_pedido_get).post(ui_ventas_nuevo_pedido_post).route_layer(middleware::from_fn_with_state((state.clone(), "ventas.add_pedido"), require_perm_mw)))
        .route("/ventas/pedidos/nuevo/", get(ui_ventas_nuevo_pedido_get).post(ui_ventas_nuevo_pedido_post).route_layer(middleware::from_fn_with_state((state.clone(), "ventas.add_pedido"), require_perm_mw)))
        .route("/ventas/pedidos/{id}", get(ui_pedidos_detalle).route_layer(middleware::from_fn_with_state((state.clone(), "ventas.view_pedido"), require_perm_mw)))
        .route("/ventas/pedidos/{id}/", get(ui_pedidos_detalle).route_layer(middleware::from_fn_with_state((state.clone(), "ventas.view_pedido"), require_perm_mw)))
        .route("/clientes", get(ui_ventas_clientes).post(ui_ventas_clientes_post).route_layer(middleware::from_fn_with_state((state.clone(), "ventas.view_cliente"), require_perm_mw)))
        .route("/ventas/clientes/", get(ui_ventas_clientes).post(ui_ventas_clientes_post).route_layer(middleware::from_fn_with_state((state.clone(), "ventas.view_cliente"), require_perm_mw)))
        .route("/ventas/venta-rapida", get(ui_ventas_nuevo_pedido_get).post(ui_ventas_nuevo_pedido_post).route_layer(middleware::from_fn_with_state((state.clone(), "ventas.add_pedido"), require_perm_mw)))
        .route("/ventas/venta-rapida/", get(ui_ventas_nuevo_pedido_get).post(ui_ventas_nuevo_pedido_post).route_layer(middleware::from_fn_with_state((state.clone(), "ventas.add_pedido"), require_perm_mw)))
        .route("/reportes", get(ui_ventas_reportes))
        .route("/reportes/", get(ui_ventas_reportes))
        // Produccion (/produccion/)
        .route("/produccion", get(ui_produccion_pipeline))
        .route("/produccion/", get(ui_produccion_pipeline))
        .route("/produccion/pipeline/", get(ui_produccion_pipeline))
        .route("/produccion/pipeline/avanzar-bulk", post(ui_pipeline_avanzar_bulk_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.change_unidadfisica"), require_perm_mw)))
        .route("/produccion/unidades/{id}/avanzar", post(ui_unidad_avanzar_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.change_unidadfisica"), require_perm_mw)))
        .route("/produccion/unidades/{id}/avanzar/", post(ui_unidad_avanzar_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.change_unidadfisica"), require_perm_mw)))
        .route("/produccion/talleres", get(ui_talleres))
        .route("/produccion/talleres/", get(ui_talleres))
        .route("/produccion/modelos", get(ui_admin_modelos).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.change_modelo"), require_perm_mw)))
        .route("/produccion/modelos/", get(ui_admin_modelos).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.change_modelo"), require_perm_mw)))
        .route("/produccion/modelos/nuevo/", get(ui_admin_modelo_nuevo_get).post(ui_admin_modelos_crear_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.add_modelo"), require_perm_mw)))
        .route("/produccion/modelos/{id}/editar/", get(ui_admin_modelo_ficha).post(ui_admin_modelo_editar_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.view_modelo"), require_perm_mw)))
        .route("/produccion/modelos/{nombre}/unidades/", get(ui_admin_modelo_unidades).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.view_modelo"), require_perm_mw)))
        .route("/produccion/tipo-cambio", get(ui_admin_tipo_cambio).post(ui_admin_tipo_cambio_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.view_tipocambio"), require_perm_mw)))
        .route("/produccion/tipo-cambio/", get(ui_admin_tipo_cambio).post(ui_admin_tipo_cambio_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.view_tipocambio"), require_perm_mw)))
        .route("/produccion/tipo-cambio/crear/", get(ui_admin_tipo_cambio_crear_get).post(ui_admin_tipo_cambio_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.view_tipocambio"), require_perm_mw)))
        .route("/produccion/tipo-cambio/{id}/editar/", get(ui_admin_tipo_cambio_editar_get).post(ui_admin_tipo_cambio_editar_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.view_tipocambio"), require_perm_mw)))
        .route("/produccion/tipo-cambio/{id}/eliminar/", get(ui_admin_tipo_cambio_eliminar_get).post(ui_admin_tipo_cambio_eliminar).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.view_tipocambio"), require_perm_mw)))
        .route("/produccion/unidades", get(ui_stock_unidades).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.view_unidadfisica"), require_perm_mw)))
        .route("/produccion/unidades/", get(ui_stock_unidades).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.view_unidadfisica"), require_perm_mw)))
        .route("/produccion/unidades/lote", post(ui_stock_lote_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.add_unidadfisica"), require_perm_mw)))
        .route("/produccion/unidades/lote/", post(ui_stock_lote_post).route_layer(middleware::from_fn_with_state((state.clone(), "produccion.add_unidadfisica"), require_perm_mw)))
        .route("/produccion/proveedores", get(ui_proveedores))
        .route("/produccion/proveedores/", get(ui_proveedores))
        .route_layer(middleware::from_fn_with_state(state.clone(), reactive_cache_invalidation_mw))
        .route_layer(middleware::from_fn_with_state(state.clone(), require_auth))
        .layer(middleware::from_fn(csrf_protect));

    let media_dir = std::env::var("KOUX_MEDIA_DIR").unwrap_or_else(|_| {
        for cand in ["media", "../media", "../kouxinator/media"] {
            if std::path::Path::new(cand).exists() {
                return cand.to_string();
            }
        }
        "media".to_string()
    });

    channels_routes::spawn_channels_cache_warmer(state.clone());

    use tower_http::compression::{
        predicate::{DefaultPredicate, NotForContentType, Predicate},
        CompressionLayer,
    };
    let compression_predicate = DefaultPredicate::new().and(NotForContentType::new("text/event-stream"));
    let compression_layer = CompressionLayer::new().compress_when(compression_predicate);

    let app = Router::new()
        .nest_service(
            "/static",
            axum::Router::new()
                .fallback_service(tower_http::services::ServeDir::new(&static_dir))
                .layer(middleware::from_fn(static_cache_headers_mw)),
        )
        .nest_service("/media", tower_http::services::ServeDir::new(&media_dir))
        .route("/", get(chat2_routes::ui_home_redirect))
        .route("/ui", get(|| async { axum::response::Redirect::permanent("/") }))
        .route("/ui/", get(|| async { axum::response::Redirect::permanent("/") }))
        .route("/ui/{*rest}", get(|axum::extract::Path(rest): axum::extract::Path<String>| async move { axum::response::Redirect::permanent(&format!("/{rest}")) }))
        .route("/health", get(health))
        .route("/api/auth/login", post(auth_login))
        .route("/api/docs", get(api_docs))
        .route("/login", get(ui_login).post(ui_login_post))
        .route("/logout", get(ui_logout))
        .route("/accounts/login/", get(ui_login).post(ui_login_post))
        .route("/accounts/logout/", get(ui_logout))
        .route("/offline/", get(ui_offline))
        .route("/manifest.json", get(pwa_manifest))
        .route("/sw.js", get(pwa_sw))
        .route("/api/webhooks/invoice-stats/", post(webhook_invoice_stats).get(webhook_invoice_stats))
        .route("/webhooks/meta", get(webhook_meta_verify).post(webhook_meta_event))
        .route("/chat/api/fallback/heartbeat", post(meta_fallback_routes::api_fallback_heartbeat))
        .route("/chat/api/fallback/heartbeat/", post(meta_fallback_routes::api_fallback_heartbeat))
        .route("/chat/api/fallback/ingest", post(meta_fallback_routes::api_fallback_ingest))
        .route("/chat/api/fallback/ingest/", post(meta_fallback_routes::api_fallback_ingest))
        .route("/chat/api/fallback/outbox", get(meta_fallback_routes::api_fallback_outbox))
        .route("/chat/api/fallback/outbox/", get(meta_fallback_routes::api_fallback_outbox))
        .route("/chat/api/fallback/ack", post(meta_fallback_routes::api_fallback_ack))
        .route("/chat/api/fallback/ack/", post(meta_fallback_routes::api_fallback_ack))
        .merge(protected_routes)
        .layer(compression_layer)
        .with_state(state);

    let addr: SocketAddr = bind.parse()?;
    let listener = tokio::net::TcpListener::bind(addr).await?;
    eprintln!("koux-api listening on http://{addr}");
    axum::serve(listener, app).await?;
    Ok(())
}
