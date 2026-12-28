use axum::{
    extract::{Extension, Path, Query, State},
    http::{header, HeaderMap, StatusCode},
    response::{Html, IntoResponse, Redirect, Response},
    Form, Json,
};
use chrono::{FixedOffset, TimeZone, Utc};
use koux_core::auth::{
    hash_django_password, sign_session_token, verify_django_password, verify_session_token,
};
use serde::{Deserialize, Serialize};
use sqlx::{MySqlPool, Row};
use std::collections::HashMap;
use std::sync::{Mutex, OnceLock};

use crate::{safe_next_url, ApiError, AppState, AuthSession};

pub const OP_COOKIE_NAME: &str = "koux_op_perfil";
pub const PERSIST_COOKIE_NAME: &str = "koux_pin_persist";
pub const LAST_PERFIL_COOKIE_NAME: &str = "koux_last_perfil";
const ONE_YEAR_SECS: i64 = 31_536_000;
const MAX_PIN_FAILS: u32 = 5;

fn pin_fail_store() -> &'static Mutex<HashMap<String, u32>> {
    static STORE: OnceLock<Mutex<HashMap<String, u32>>> = OnceLock::new();
    STORE.get_or_init(|| Mutex::new(HashMap::new()))
}

fn fail_key_for_request(headers: &HeaderMap, user_id: i32) -> String {
    let sess_tok = headers
        .get(header::COOKIE)
        .and_then(|v| v.to_str().ok())
        .and_then(|cookies| {
            cookies
                .split(';')
                .map(str::trim)
                .find_map(|kv| kv.strip_prefix("koux_session="))
        })
        .unwrap_or("none");
    let suffix = if sess_tok.len() > 24 {
        &sess_tok[sess_tok.len() - 24..]
    } else {
        sess_tok
    };
    format!("{user_id}:{suffix}")
}

fn record_pin_failure(key: &str) -> u32 {
    let mut map = pin_fail_store().lock().unwrap_or_else(|e| e.into_inner());
    let entry = map.entry(key.to_string()).or_insert(0);
    *entry += 1;
    *entry
}

fn reset_pin_failures(key: &str) {
    let mut map = pin_fail_store().lock().unwrap_or_else(|e| e.into_inner());
    map.remove(key);
}

fn is_mobile_user_agent(headers: &HeaderMap) -> bool {
    headers
        .get(header::USER_AGENT)
        .and_then(|v| v.to_str().ok())
        .map(|ua| {
            let low = ua.to_ascii_lowercase();
            low.contains("iphone")
                || low.contains("ipad")
                || low.contains("ipod")
                || low.contains("android")
        })
        .unwrap_or(false)
}

/// Crea la tabla `usuarios_operador_perfil`, agrega `operador_nombre` a auditoría
/// y realiza el seed idempotente de Franco (3001, admin), Bruno (2011) y Maca (1989)
/// bajo el usuario principal (`koux` o primer superusuario).
pub async fn ensure_pin_schema(pool: &MySqlPool) -> anyhow::Result<()> {
    sqlx::query(
        "CREATE TABLE IF NOT EXISTS usuarios_operador_perfil ( \
            id INT AUTO_INCREMENT PRIMARY KEY, \
            user_id INT NOT NULL, \
            nombre VARCHAR(80) NOT NULL, \
            pin_hash VARCHAR(255) NOT NULL, \
            pin_len TINYINT UNSIGNED NOT NULL DEFAULT 4, \
            color VARCHAR(24) NOT NULL DEFAULT '#6366f1', \
            es_admin_perfiles TINYINT(1) NOT NULL DEFAULT 0, \
            activo TINYINT(1) NOT NULL DEFAULT 1, \
            orden INT NOT NULL DEFAULT 0, \
            creado_en DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6), \
            actualizado_en DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6), \
            UNIQUE KEY uq_user_operador_nombre (user_id, nombre), \
            KEY idx_user_operador (user_id, activo, orden) \
         ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    )
    .execute(pool)
    .await?;

    let _ = sqlx::query(
        "ALTER TABLE auditoria_registroauditoria \
         ADD COLUMN IF NOT EXISTS operador_nombre VARCHAR(80) NOT NULL DEFAULT ''",
    )
    .execute(pool)
    .await;

    let main_user_id: Option<i32> = sqlx::query_scalar(
        "SELECT id FROM auth_user \
         WHERE LOWER(username) = 'koux' OR is_superuser = 1 \
         ORDER BY (LOWER(username) = 'koux') DESC, id ASC \
         LIMIT 1",
    )
    .fetch_optional(pool)
    .await
    .ok()
    .flatten();

    if let Some(uid) = main_user_id {
        let count: i64 = sqlx::query_scalar(
            "SELECT COUNT(*) FROM usuarios_operador_perfil WHERE user_id = ?",
        )
        .bind(uid)
        .fetch_one(pool)
        .await
        .unwrap_or(0);

        if count == 0 {
            seed_default_profiles_for_user(pool, uid).await;
        }
    }

    Ok(())
}

/// Devuelve el timestamp UTC correspondiente a las 00:00:00 del día siguiente en Argentina (UTC-3).
pub fn next_midnight_ar_utc_ts(now_utc_ts: i64) -> i64 {
    let tz = FixedOffset::west_opt(3 * 3600).expect("valid UTC-3 offset");
    let now_utc =
        chrono::DateTime::<Utc>::from_timestamp(now_utc_ts, 0).unwrap_or_else(Utc::now);
    let now_ar = now_utc.with_timezone(&tz);
    let next_day = now_ar
        .date_naive()
        .succ_opt()
        .unwrap_or_else(|| now_ar.date_naive());
    let midnight_naive = next_day.and_hms_opt(0, 0, 0).expect("valid midnight");
    tz.from_local_datetime(&midnight_naive)
        .single()
        .map(|dt| dt.with_timezone(&Utc).timestamp())
        .unwrap_or(now_utc_ts + 24 * 3600)
}

#[derive(Debug, Clone)]
pub struct ParsedOperadorCookie {
    #[allow(dead_code)]
    pub user_id: i32,
    pub perfil_id: i32,
    pub nombre: String,
    pub color: String,
    pub is_admin: bool,
    pub exp: i64, // siempre medianoche AR (00:00 hs)
}

impl ParsedOperadorCookie {
    pub fn is_expired(&self) -> bool {
        if self.exp <= 0 {
            return true;
        }
        Utc::now().timestamp() >= self.exp
    }
}

pub fn is_persist_enabled(headers: &HeaderMap) -> bool {
    headers
        .get(header::COOKIE)
        .and_then(|v| v.to_str().ok())
        .and_then(|cookies| {
            cookies
                .split(';')
                .map(str::trim)
                .find_map(|kv| kv.strip_prefix(&format!("{PERSIST_COOKIE_NAME}=")))
        })
        .map(|v| v == "1")
        .unwrap_or(false)
}

fn read_last_perfil_cookie(headers: &HeaderMap) -> Option<i32> {
    headers
        .get(header::COOKIE)
        .and_then(|v| v.to_str().ok())
        .and_then(|cookies| {
            cookies
                .split(';')
                .map(str::trim)
                .find_map(|kv| kv.strip_prefix(&format!("{LAST_PERFIL_COOKIE_NAME}=")))
        })
        .and_then(|v| v.parse::<i32>().ok())
}

/// Construye la cookie firmada `koux_op_perfil`:
/// - `exp` es SIEMPRE la próxima medianoche Argentina (00:00 hs).
/// - Si `persist_on_device` es `true` (teléfono iPhone/Android o PC con "Permitir persistir" en Ajustes),
///   agrega `Max-Age` hasta medianoche AR para sobrevivir al cierre del navegador durante el día.
/// - Si `persist_on_device` es `false` (PC sin permiso en Ajustes), es cookie de sesión (se borra al cerrar el navegador).
fn build_op_cookie_header(
    user_id: i32,
    perfil_id: i32,
    nombre: &str,
    color: &str,
    is_admin: bool,
    persist_on_device: bool,
    secret: &[u8],
) -> (Option<String>, i64) {
    let now = Utc::now().timestamp();
    let exp = next_midnight_ar_utc_ts(now);
    let max_age = (exp - now).max(60);

    let safe_nombre = nombre.replace(':', " ");
    let safe_color = color.replace(':', "");
    let adm_flag = if is_admin { "1" } else { "0" };
    let payload = format!("{user_id}:{perfil_id}:{safe_nombre}:{safe_color}:{adm_flag}:{exp}");
    let tok = sign_session_token(&payload, secret);

    let cookie = if persist_on_device {
        format!("{OP_COOKIE_NAME}={tok}; Path=/; HttpOnly; SameSite=Lax; Max-Age={max_age}")
    } else {
        // Sin Max-Age => se elimina al cerrar el navegador (y además vence a las 00:00 hs AR).
        format!("{OP_COOKIE_NAME}={tok}; Path=/; HttpOnly; SameSite=Lax")
    };
    (Some(cookie), exp)
}

pub fn parse_operador_cookie_raw(
    headers: &HeaderMap,
    secret: &[u8],
    expected_user_id: i32,
) -> Option<ParsedOperadorCookie> {
    let raw = headers
        .get(header::COOKIE)
        .and_then(|v| v.to_str().ok())
        .and_then(|cookies| {
            cookies
                .split(';')
                .map(str::trim)
                .find_map(|kv| kv.strip_prefix(&format!("{OP_COOKIE_NAME}=")))
        })?;
    let payload = verify_session_token(raw, secret)?;
    let mut parts = payload.splitn(6, ':');
    let uid = parts.next()?.parse::<i32>().ok()?;
    if uid != expected_user_id {
        return None;
    }
    let perfil_id = parts.next()?.parse::<i32>().ok()?;
    let nombre = parts.next()?.to_string();
    let color = parts.next()?.to_string();
    let is_admin = parts.next()? == "1";
    let exp = parts.next()?.parse::<i64>().ok()?;
    Some(ParsedOperadorCookie {
        user_id: uid,
        perfil_id,
        nombre,
        color,
        is_admin,
        exp,
    })
}

pub fn parse_operador_cookie(
    headers: &HeaderMap,
    secret: &[u8],
    expected_user_id: i32,
) -> Option<ParsedOperadorCookie> {
    let p = parse_operador_cookie_raw(headers, secret, expected_user_id)?;
    if p.is_expired() {
        None
    } else {
        Some(p)
    }
}

#[derive(Debug, Clone, Serialize)]
pub struct OperadorPerfilPublic {
    pub id: i32,
    pub nombre: String,
    pub color: String,
    pub pin_len: u8,
    pub es_admin_perfiles: bool,
    pub activo: bool,
    pub orden: i32,
}

async fn load_profiles_for_user(
    pool: &MySqlPool,
    user_id: i32,
    only_active: bool,
) -> anyhow::Result<Vec<OperadorPerfilPublic>> {
    let sql = if only_active {
        "SELECT id, nombre, color, pin_len, es_admin_perfiles, activo, orden \
         FROM usuarios_operador_perfil \
         WHERE user_id = ? AND activo = 1 \
         ORDER BY orden ASC, id ASC"
    } else {
        "SELECT id, nombre, color, pin_len, es_admin_perfiles, activo, orden \
         FROM usuarios_operador_perfil \
         WHERE user_id = ? \
         ORDER BY activo DESC, orden ASC, id ASC"
    };
    let rows = sqlx::query(sql).bind(user_id).fetch_all(pool).await?;
    Ok(rows
        .into_iter()
        .map(|r| OperadorPerfilPublic {
            id: r.get("id"),
            nombre: r.try_get("nombre").unwrap_or_default(),
            color: r.try_get("color").unwrap_or_else(|_| "#6366f1".into()),
            pin_len: r.try_get::<u8, _>("pin_len").unwrap_or(4).clamp(4, 6),
            es_admin_perfiles: r.try_get::<i8, _>("es_admin_perfiles").unwrap_or(0) != 0,
            activo: r.try_get::<i8, _>("activo").unwrap_or(1) != 0,
            orden: r.try_get("orden").unwrap_or(0),
        })
        .collect())
}

async fn seed_default_profiles_for_user(pool: &MySqlPool, uid: i32) {
    let defaults: [(&str, &str, &str, i8, i32); 3] = [
        ("Franco", "3001", "#4f46e5", 1, 1),
        ("Bruno", "2011", "#059669", 0, 2),
        ("Maca", "1989", "#db2777", 0, 3),
    ];
    for (nombre, pin, color, es_admin, orden) in defaults {
        let salt = format!("kouxop{uid}{orden}{}", nombre.to_ascii_lowercase());
        let hash = hash_django_password(pin, &salt, 10_000);
        let _ = sqlx::query(
            "INSERT IGNORE INTO usuarios_operador_perfil \
             (user_id, nombre, pin_hash, pin_len, color, es_admin_perfiles, activo, orden) \
             VALUES (?, ?, ?, ?, ?, ?, 1, ?)",
        )
        .bind(uid)
        .bind(nombre)
        .bind(&hash)
        .bind(pin.len() as u8)
        .bind(color)
        .bind(es_admin)
        .bind(orden)
        .execute(pool)
        .await;
    }
}

pub async fn ensure_user_has_profiles(
    pool: &MySqlPool,
    user_id: i32,
    username: &str,
    is_staff: bool,
) -> bool {
    let active_count: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM usuarios_operador_perfil WHERE user_id = ? AND activo = 1",
    )
    .bind(user_id)
    .fetch_one(pool)
    .await
    .unwrap_or(0);
    if active_count > 0 {
        return true;
    }
    let total_count: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM usuarios_operador_perfil WHERE user_id = ?",
    )
    .bind(user_id)
    .fetch_one(pool)
    .await
    .unwrap_or(0);
    if total_count == 0 && (username.eq_ignore_ascii_case("koux") || is_staff) {
        seed_default_profiles_for_user(pool, user_id).await;
        return true;
    }
    false
}

#[derive(Deserialize, Default)]
pub struct SeleccionarPerfilQuery {
    pub next: Option<String>,
}

/// Pantalla dedicada de login por Perfil + Numpad (Desktop y Móvil).
pub async fn ui_seleccionar_perfil_get(
    State(st): State<AppState>,
    Extension(sess): Extension<AuthSession>,
    headers: HeaderMap,
    Query(q): Query<SeleccionarPerfilQuery>,
) -> Result<Html<String>, ApiError> {
    let _ = ensure_user_has_profiles(&st.pool, sess.user_id, &sess.username, sess.is_staff).await;
    let profiles = load_profiles_for_user(&st.pool, sess.user_id, true).await?;
    let raw_op = parse_operador_cookie_raw(&headers, &st.auth_secret, sess.user_id);
    let expired = raw_op.as_ref().map(|p| p.is_expired()).unwrap_or(false);
    let is_mobile = is_mobile_user_agent(&headers);
    let persist_setting = is_persist_enabled(&headers);
    let persist_effective = is_mobile || persist_setting;
    let last_perfil_id = read_last_perfil_cookie(&headers);
    let next_url = safe_next_url(q.next.as_deref(), "/");

    let tmpl = st
        .tpl
        .get_template("registration/seleccionar_perfil.html")
        .map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => sess.username,
            profiles => profiles,
            active_perfil_id => sess.operador_id,
            last_perfil_id => last_perfil_id,
            has_active => sess.operador_id.is_some(),
            operador_is_admin => sess.operador_is_admin,
            expired => expired,
            is_mobile => is_mobile,
            persist_effective => persist_effective,
            max_pin_fails => MAX_PIN_FAILS,
            next_url => next_url,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

// ═════════════ JSON API PARA SELECTOR DE PERFILES (DESKTOP + MÓVIL) ═════════════

pub async fn api_pin_status(
    State(st): State<AppState>,
    Extension(sess): Extension<AuthSession>,
    headers: HeaderMap,
) -> Result<Json<serde_json::Value>, ApiError> {
    let _ = ensure_user_has_profiles(&st.pool, sess.user_id, &sess.username, sess.is_staff).await;
    let profiles = load_profiles_for_user(&st.pool, sess.user_id, true).await?;
    let raw_op = parse_operador_cookie_raw(&headers, &st.auth_secret, sess.user_id);
    let expired = raw_op.as_ref().map(|p| p.is_expired()).unwrap_or(false);
    let is_mobile = is_mobile_user_agent(&headers);
    let persist_setting = is_persist_enabled(&headers);
    let persist_effective = is_mobile || persist_setting;
    let expires_at = raw_op
        .as_ref()
        .filter(|p| !p.is_expired() && p.exp > 0)
        .map(|p| p.exp);

    let needs_pin = !profiles.is_empty() && sess.operador_id.is_none();

    Ok(Json(serde_json::json!({
        "ok": true,
        "base_user_id": sess.user_id,
        "base_username": sess.username,
        "active_perfil_id": sess.operador_id,
        "active_perfil_nombre": sess.operador_nombre,
        "active_perfil_color": sess.operador_color,
        "active_perfil_is_admin": sess.operador_is_admin,
        "last_perfil_id": read_last_perfil_cookie(&headers),
        "needs_pin": needs_pin,
        "expired": expired,
        "is_mobile": is_mobile,
        "persist_setting": persist_setting,
        "persist_effective": persist_effective,
        "expires_at": expires_at,
        "profiles": profiles,
    })))
}

#[derive(Deserialize)]
pub struct PinSwitchPayload {
    pub perfil_id: i32,
    pub pin: String,
}

pub async fn api_pin_switch_post(
    State(st): State<AppState>,
    Extension(sess): Extension<AuthSession>,
    headers: HeaderMap,
    Json(body): Json<PinSwitchPayload>,
) -> Result<impl IntoResponse, ApiError> {
    let pin_clean = body.pin.trim();
    if pin_clean.len() < 4 || pin_clean.len() > 6 || !pin_clean.chars().all(|c| c.is_ascii_digit()) {
        return Ok((
            StatusCode::BAD_REQUEST,
            HeaderMap::new(),
            Json(serde_json::json!({ "ok": false, "error": "El PIN debe tener entre 4 y 6 dígitos." })),
        ));
    }

    let row = sqlx::query(
        "SELECT id, nombre, pin_hash, pin_len, color, es_admin_perfiles, activo \
         FROM usuarios_operador_perfil \
         WHERE id = ? AND user_id = ? LIMIT 1",
    )
    .bind(body.perfil_id)
    .bind(sess.user_id)
    .fetch_optional(&st.pool)
    .await?;

    let Some(r) = row else {
        return Ok((
            StatusCode::NOT_FOUND,
            HeaderMap::new(),
            Json(serde_json::json!({ "ok": false, "error": "Perfil no encontrado." })),
        ));
    };

    if r.get::<i8, _>("activo") == 0 {
        return Ok((
            StatusCode::FORBIDDEN,
            HeaderMap::new(),
            Json(serde_json::json!({ "ok": false, "error": "Perfil desactivado." })),
        ));
    }

    let fkey = fail_key_for_request(&headers, sess.user_id);
    let pin_hash: String = r.get("pin_hash");
    if !verify_django_password(pin_clean, &pin_hash) {
        let fails = record_pin_failure(&fkey);
        if fails > MAX_PIN_FAILS {
            reset_pin_failures(&fkey);
            let mut hdrs = HeaderMap::new();
            if let Ok(v) = "koux_session=; Path=/; HttpOnly; SameSite=Lax; Max-Age=0".parse() {
                hdrs.append(header::SET_COOKIE, v);
            }
            if let Ok(v) = format!("{OP_COOKIE_NAME}=; Path=/; HttpOnly; SameSite=Lax; Max-Age=0").parse() {
                hdrs.append(header::SET_COOKIE, v);
            }
            return Ok((
                StatusCode::UNAUTHORIZED,
                hdrs,
                Json(serde_json::json!({
                    "ok": false,
                    "logout": true,
                    "fails": fails,
                    "error": "Más de 5 intentos fallidos. Se cerró la sesión por seguridad."
                })),
            ));
        }
        let remaining = MAX_PIN_FAILS.saturating_sub(fails);
        let msg = if remaining == 0 {
            "PIN incorrecto. Próximo fallo cierra la sesión.".to_string()
        } else {
            format!("PIN incorrecto (intento {fails}/{MAX_PIN_FAILS}).")
        };
        return Ok((
            StatusCode::UNAUTHORIZED,
            HeaderMap::new(),
            Json(serde_json::json!({
                "ok": false,
                "logout": false,
                "fails": fails,
                "remaining": remaining,
                "error": msg,
            })),
        ));
    }

    // PIN correcto: resetear contador de fallos. NUNCA se cierra la sesión base (`koux_session`).
    reset_pin_failures(&fkey);

    let perfil_id: i32 = r.get("id");
    let nombre: String = r.get("nombre");
    let color: String = r.try_get("color").unwrap_or_else(|_| "#6366f1".into());
    let is_admin: bool = r.try_get::<i8, _>("es_admin_perfiles").unwrap_or(0) != 0;
    let is_mobile = is_mobile_user_agent(&headers);
    let persist_effective = is_mobile || is_persist_enabled(&headers);

    let (cookie_opt, expires_at) = build_op_cookie_header(
        sess.user_id,
        perfil_id,
        &nombre,
        &color,
        is_admin,
        persist_effective,
        &st.auth_secret,
    );

    let mut hdrs = HeaderMap::new();
    if let Some(c) = cookie_opt {
        if let Ok(v) = c.parse() {
            hdrs.append(header::SET_COOKIE, v);
        }
    }
    let last_cookie = format!(
        "{LAST_PERFIL_COOKIE_NAME}={perfil_id}; Path=/; SameSite=Lax; Max-Age={ONE_YEAR_SECS}"
    );
    if let Ok(v) = last_cookie.parse() {
        hdrs.append(header::SET_COOKIE, v);
    }

    Ok((
        StatusCode::OK,
        hdrs,
        Json(serde_json::json!({
            "ok": true,
            "perfil": {
                "id": perfil_id,
                "nombre": nombre,
                "color": color,
                "es_admin_perfiles": is_admin,
            },
            "persist_effective": persist_effective,
            "expires_at": expires_at,
        })),
    ))
}

#[derive(Deserialize)]
pub struct DevicePolicyPayload {
    pub persist_enabled: bool,
}

pub async fn api_pin_device_policy_post(
    State(st): State<AppState>,
    Extension(sess): Extension<AuthSession>,
    headers: HeaderMap,
    Json(body): Json<DevicePolicyPayload>,
) -> impl IntoResponse {
    if !sess.operador_is_admin {
        return (
            StatusCode::FORBIDDEN,
            HeaderMap::new(),
            Json(serde_json::json!({
                "ok": false,
                "error": "Solo un perfil administrador puede cambiar la persistencia de este equipo."
            })),
        );
    }
    let mut hdrs = HeaderMap::new();
    let persist_val = if body.persist_enabled { "1" } else { "0" };
    let persist_cookie = format!(
        "{PERSIST_COOKIE_NAME}={persist_val}; Path=/; SameSite=Lax; Max-Age={ONE_YEAR_SECS}"
    );
    if let Ok(v) = persist_cookie.parse() {
        hdrs.append(header::SET_COOKIE, v);
    }
    let persist_effective = is_mobile_user_agent(&headers) || body.persist_enabled;
    let mut expires_at = None;
    if let Some(pid) = sess.operador_id {
        let (op_c, exp) = build_op_cookie_header(
            sess.user_id,
            pid,
            &sess.operador_nombre,
            &sess.operador_color,
            sess.operador_is_admin,
            persist_effective,
            &st.auth_secret,
        );
        expires_at = Some(exp);
        if let Some(c) = op_c {
            if let Ok(v) = c.parse() {
                hdrs.append(header::SET_COOKIE, v);
            }
        }
    }
    (
        StatusCode::OK,
        hdrs,
        Json(serde_json::json!({
            "ok": true,
            "persist_enabled": body.persist_enabled,
            "persist_effective": persist_effective,
            "expires_at": expires_at,
        })),
    )
}

pub async fn api_pin_clear_post() -> impl IntoResponse {
    let mut hdrs = HeaderMap::new();
    let cookie = format!("{OP_COOKIE_NAME}=; Path=/; HttpOnly; SameSite=Lax; Max-Age=0");
    if let Ok(val) = cookie.parse() {
        hdrs.insert(header::SET_COOKIE, val);
    }
    (
        StatusCode::OK,
        hdrs,
        Json(serde_json::json!({ "ok": true })),
    )
}

// ═════════════ ADMINISTRADOR DE PERFILES (100% RUST + MINIJINJA) ═════════════

pub async fn ui_perfiles_admin_get(
    State(st): State<AppState>,
    Extension(sess): Extension<AuthSession>,
    headers: HeaderMap,
) -> Result<Html<String>, ApiError> {
    let profiles = load_profiles_for_user(&st.pool, sess.user_id, false).await?;
    let persist_setting = is_persist_enabled(&headers);
    let is_mobile = is_mobile_user_agent(&headers);
    let tmpl = st
        .tpl
        .get_template("usuarios/perfiles_admin.html")
        .map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => sess.username,
            operador_nombre => sess.operador_nombre,
            operador_color => sess.operador_color,
            operador_is_admin => sess.operador_is_admin,
            profiles => profiles,
            persist_setting => persist_setting,
            is_mobile => is_mobile,
            colors => vec!["#4f46e5", "#059669", "#db2777", "#d97706", "#0284c7", "#7c3aed", "#dc2626", "#0f766e"],
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

#[derive(Deserialize)]
pub struct CrearPerfilForm {
    pub nombre: String,
    pub pin: String,
    pub color: Option<String>,
    pub es_admin_perfiles: Option<String>,
}

pub async fn ui_perfiles_crear_post(
    State(st): State<AppState>,
    Extension(sess): Extension<AuthSession>,
    Form(f): Form<CrearPerfilForm>,
) -> Result<Response, ApiError> {
    if !sess.operador_is_admin {
        return Ok((
            StatusCode::FORBIDDEN,
            Html("Solo un administrador de perfiles (ej. Franco) puede crear perfiles."),
        )
            .into_response());
    }
    let nombre = f.nombre.trim();
    let pin = f.pin.trim();
    if nombre.is_empty()
        || pin.len() < 4
        || pin.len() > 6
        || !pin.chars().all(|c| c.is_ascii_digit())
    {
        return Ok(Redirect::to("/perfiles").into_response());
    }
    let color = f
        .color
        .as_deref()
        .map(str::trim)
        .filter(|s| s.starts_with('#') && s.len() <= 20)
        .unwrap_or("#6366f1");
    let es_admin: i8 = if f.es_admin_perfiles.is_some() { 1 } else { 0 };
    let next_orden: i32 = sqlx::query_scalar(
        "SELECT COALESCE(MAX(orden), 0) + 1 FROM usuarios_operador_perfil WHERE user_id = ?",
    )
    .bind(sess.user_id)
    .fetch_one(&st.pool)
    .await
    .unwrap_or(1);

    let salt = format!(
        "kouxop{:x}{:x}",
        sess.user_id,
        Utc::now().timestamp_nanos_opt().unwrap_or(0)
    );
    let pin_hash = hash_django_password(pin, &salt, 10_000);
    let _ = sqlx::query(
        "INSERT INTO usuarios_operador_perfil \
         (user_id, nombre, pin_hash, pin_len, color, es_admin_perfiles, activo, orden) \
         VALUES (?, ?, ?, ?, ?, ?, 1, ?)",
    )
    .bind(sess.user_id)
    .bind(nombre)
    .bind(&pin_hash)
    .bind(pin.len() as u8)
    .bind(color)
    .bind(es_admin)
    .bind(next_orden)
    .execute(&st.pool)
    .await;

    Ok(Redirect::to("/perfiles").into_response())
}

#[derive(Deserialize)]
pub struct EditarPerfilForm {
    pub nombre: String,
    pub pin: Option<String>,
    pub color: Option<String>,
    pub es_admin_perfiles: Option<String>,
    pub activo: Option<String>,
}

pub async fn ui_perfiles_editar_post(
    State(st): State<AppState>,
    Extension(sess): Extension<AuthSession>,
    Path(id): Path<i32>,
    Form(f): Form<EditarPerfilForm>,
) -> Result<Response, ApiError> {
    if !sess.operador_is_admin {
        return Ok((
            StatusCode::FORBIDDEN,
            Html("Solo un administrador de perfiles puede editar perfiles."),
        )
            .into_response());
    }
    let nombre = f.nombre.trim();
    if nombre.is_empty() {
        return Ok(Redirect::to("/perfiles").into_response());
    }
    let color = f
        .color
        .as_deref()
        .map(str::trim)
        .filter(|s| s.starts_with('#') && s.len() <= 20)
        .unwrap_or("#6366f1");
    let mut es_admin: i8 = if f.es_admin_perfiles.is_some() { 1 } else { 0 };
    let mut activo: i8 = if f.activo.is_some() { 1 } else { 0 };

    let other_admins: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM usuarios_operador_perfil \
         WHERE user_id = ? AND id <> ? AND es_admin_perfiles = 1 AND activo = 1",
    )
    .bind(sess.user_id)
    .bind(id)
    .fetch_one(&st.pool)
    .await
    .unwrap_or(0);
    if other_admins == 0 {
        es_admin = 1;
        activo = 1;
    }

    let pin_raw = f.pin.unwrap_or_default().trim().to_string();
    if !pin_raw.is_empty()
        && pin_raw.len() >= 4
        && pin_raw.len() <= 6
        && pin_raw.chars().all(|c| c.is_ascii_digit())
    {
        let salt = format!(
            "kouxop{:x}{:x}",
            id,
            Utc::now().timestamp_nanos_opt().unwrap_or(0)
        );
        let pin_hash = hash_django_password(&pin_raw, &salt, 10_000);
        sqlx::query(
            "UPDATE usuarios_operador_perfil \
             SET nombre = ?, color = ?, es_admin_perfiles = ?, activo = ?, pin_hash = ?, pin_len = ? \
             WHERE id = ? AND user_id = ?",
        )
        .bind(nombre)
        .bind(color)
        .bind(es_admin)
        .bind(activo)
        .bind(&pin_hash)
        .bind(pin_raw.len() as u8)
        .bind(id)
        .bind(sess.user_id)
        .execute(&st.pool)
        .await?;
    } else {
        sqlx::query(
            "UPDATE usuarios_operador_perfil \
             SET nombre = ?, color = ?, es_admin_perfiles = ?, activo = ? \
             WHERE id = ? AND user_id = ?",
        )
        .bind(nombre)
        .bind(color)
        .bind(es_admin)
        .bind(activo)
        .bind(id)
        .bind(sess.user_id)
        .execute(&st.pool)
        .await?;
    }

    Ok(Redirect::to("/perfiles").into_response())
}

pub async fn ui_perfiles_toggle_post(
    State(st): State<AppState>,
    Extension(sess): Extension<AuthSession>,
    Path(id): Path<i32>,
) -> Result<Response, ApiError> {
    if !sess.operador_is_admin {
        return Ok((StatusCode::FORBIDDEN, Html("Sin permiso.")).into_response());
    }
    let other_admins: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM usuarios_operador_perfil \
         WHERE user_id = ? AND id <> ? AND es_admin_perfiles = 1 AND activo = 1",
    )
    .bind(sess.user_id)
    .bind(id)
    .fetch_one(&st.pool)
    .await
    .unwrap_or(0);
    if other_admins > 0 {
        sqlx::query(
            "UPDATE usuarios_operador_perfil SET activo = NOT activo WHERE id = ? AND user_id = ?",
        )
        .bind(id)
        .bind(sess.user_id)
        .execute(&st.pool)
        .await?;
    }
    Ok(Redirect::to("/perfiles").into_response())
}

#[derive(Deserialize, Default)]
pub struct DevicePolicyForm {
    pub persist_enabled: Option<String>,
    pub next: Option<String>,
}

pub async fn ui_perfiles_device_policy_post(
    State(st): State<AppState>,
    Extension(sess): Extension<AuthSession>,
    headers: HeaderMap,
    Form(f): Form<DevicePolicyForm>,
) -> Response {
    if !sess.operador_is_admin {
        return (
            StatusCode::FORBIDDEN,
            Html("Solo un perfil administrador (ej. Franco) puede habilitar la persistencia en este equipo."),
        )
            .into_response();
    }
    let persist = matches!(
        f.persist_enabled.as_deref(),
        Some("1") | Some("on") | Some("true")
    );
    let mut hdrs = HeaderMap::new();
    let val = if persist { "1" } else { "0" };
    let persist_cookie = format!(
        "{PERSIST_COOKIE_NAME}={val}; Path=/; SameSite=Lax; Max-Age={ONE_YEAR_SECS}"
    );
    if let Ok(v) = persist_cookie.parse() {
        hdrs.append(header::SET_COOKIE, v);
    }
    let persist_effective = is_mobile_user_agent(&headers) || persist;
    if let Some(pid) = sess.operador_id {
        let (op_c, _) = build_op_cookie_header(
            sess.user_id,
            pid,
            &sess.operador_nombre,
            &sess.operador_color,
            sess.operador_is_admin,
            persist_effective,
            &st.auth_secret,
        );
        if let Some(c) = op_c {
            if let Ok(v) = c.parse() {
                hdrs.append(header::SET_COOKIE, v);
            }
        }
    }
    let next = safe_next_url(f.next.as_deref(), "/admin/ajustes");
    (hdrs, Redirect::to(&next)).into_response()
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn test_next_midnight_ar_utc_ts() {
        let now = chrono::DateTime::parse_from_rfc3339("2026-12-26T14:00:00Z")
            .unwrap()
            .timestamp();
        let expected = chrono::DateTime::parse_from_rfc3339("2026-12-27T03:00:00Z")
            .unwrap()
            .timestamp();
        assert_eq!(next_midnight_ar_utc_ts(now), expected);
    }

    #[test]
    fn test_parse_operador_cookie_session_vs_persist() {
        let secret = b"test-secret";
        let (sess_c, exp1) =
            build_op_cookie_header(7, 3, "Franco", "#4f46e5", true, false, secret);
        let sess_val = sess_c.unwrap();
        assert!(!sess_val.contains("Max-Age="));
        assert!(exp1 > Utc::now().timestamp());

        let (pers_c, exp2) =
            build_op_cookie_header(7, 3, "Franco", "#4f46e5", true, true, secret);
        let pers_val = pers_c.unwrap();
        assert!(pers_val.contains("Max-Age="));
        assert_eq!(exp1, exp2);

        let kv = pers_val.split(';').next().unwrap();
        let mut hdrs = HeaderMap::new();
        hdrs.insert(header::COOKIE, kv.parse().unwrap());
        let parsed = parse_operador_cookie(&hdrs, secret, 7).unwrap();
        assert_eq!(parsed.nombre, "Franco");
        assert!(parsed.is_admin);
        assert!(!parsed.is_expired());
        assert!(parse_operador_cookie(&hdrs, secret, 99).is_none());
    }
}
