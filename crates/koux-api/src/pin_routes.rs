use axum::{
    extract::{Extension, Path, State},
    http::{header, HeaderMap, StatusCode},
    response::{Html, IntoResponse, Redirect},
    Form, Json,
};
use koux_core::auth::{hash_django_password, sign_session_token, verify_django_password, verify_session_token};
use serde::Deserialize;
use sqlx::{MySqlPool, Row};

use crate::{ApiError, AppState, AuthSession};

pub const PIN_COOKIE_NAME: &str = "koux_pin_op";
pub const PIN_TTL_SECS: i64 = 8 * 3600; // 8 horas

pub async fn ensure_pin_schema(pool: &MySqlPool) -> anyhow::Result<()> {
    sqlx::query(
        "CREATE TABLE IF NOT EXISTS usuarios_pin_perfil ( \
            user_id INT NOT NULL PRIMARY KEY, \
            pin_hash VARCHAR(255) NOT NULL DEFAULT '', \
            pin_no_expire_mobile TINYINT(1) NOT NULL DEFAULT 0, \
            updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6) \
         ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    )
    .execute(pool)
    .await?;
    Ok(())
}

pub struct ParsedPinCookie {
    pub user_id: i32,
    pub username: String,
    pub is_staff: bool,
    pub exp: i64, // 0 = no vence (móvil autorizado)
}

impl ParsedPinCookie {
    pub fn is_expired(&self) -> bool {
        if self.exp == 0 {
            return false;
        }
        chrono::Utc::now().timestamp() >= self.exp
    }
}

pub fn parse_pin_cookie(headers: &HeaderMap, secret: &[u8]) -> Option<ParsedPinCookie> {
    let raw = headers
        .get(header::COOKIE)
        .and_then(|v| v.to_str().ok())
        .and_then(|cookies| {
            cookies
                .split(';')
                .map(str::trim)
                .find_map(|kv| kv.strip_prefix(&format!("{PIN_COOKIE_NAME}=")))
        })?;
    let payload = verify_session_token(raw, secret)?;
    let mut parts = payload.splitn(4, ':');
    let id_s = parts.next()?;
    let uname = parts.next()?;
    let staff_s = parts.next()?;
    let exp_s = parts.next()?;
    Some(ParsedPinCookie {
        user_id: id_s.parse::<i32>().ok()?,
        username: uname.to_string(),
        is_staff: staff_s == "true",
        exp: exp_s.parse::<i64>().ok()?,
    })
}

pub async fn get_user_pin_flags(pool: &MySqlPool, user_id: i32) -> (bool, bool) {
    let row = sqlx::query(
        "SELECT pin_hash, pin_no_expire_mobile FROM usuarios_pin_perfil WHERE user_id = ? LIMIT 1",
    )
    .bind(user_id)
    .fetch_optional(pool)
    .await
    .ok()
    .flatten();
    match row {
        Some(r) => {
            let h: String = r.try_get("pin_hash").unwrap_or_default();
            let ne: i8 = r.try_get("pin_no_expire_mobile").unwrap_or(0);
            (!h.is_empty(), ne != 0)
        }
        None => (false, false),
    }
}

/// Estado actual del operador por PIN y lista de usuarios activos (sin exponer pin_hash).
pub async fn api_pin_status(
    State(st): State<AppState>,
    Extension(sess): Extension<AuthSession>,
    headers: HeaderMap,
) -> Result<Json<serde_json::Value>, ApiError> {
    let parsed = parse_pin_cookie(&headers, &st.auth_secret);
    let (using_pin, expired, expired_username, pin_expires_at, pin_no_expire) = match parsed {
        Some(p) if p.is_expired() => (false, true, Some(p.username), Some(p.exp), false),
        Some(p) => (
            true,
            false,
            None,
            if p.exp == 0 { None } else { Some(p.exp) },
            p.exp == 0,
        ),
        None => (false, false, None, None, false),
    };

    let rows = sqlx::query(
        "SELECT u.id, u.username, \
                TRIM(CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, ''))) AS full_name, \
                COALESCE(p.pin_hash, '') AS pin_hash, \
                COALESCE(p.pin_no_expire_mobile, 0) AS pin_no_expire_mobile \
         FROM auth_user u \
         LEFT JOIN usuarios_pin_perfil p ON p.user_id = u.id \
         WHERE u.is_active = 1 \
         ORDER BY u.username ASC",
    )
    .fetch_all(&st.pool)
    .await?;

    let users: Vec<serde_json::Value> = rows
        .into_iter()
        .map(|r| {
            let uname: String = r.get("username");
            let full: String = r.get("full_name");
            let ph: String = r.get("pin_hash");
            let ne: i8 = r.get("pin_no_expire_mobile");
            serde_json::json!({
                "id": r.get::<i32, _>("id"),
                "username": uname,
                "full_name": if full.is_empty() { uname.clone() } else { full },
                "has_pin": !ph.is_empty(),
                "pin_no_expire_mobile": ne != 0,
            })
        })
        .collect();

    Ok(Json(serde_json::json!({
        "ok": true,
        "active_user_id": sess.user_id,
        "active_username": sess.username,
        "using_pin": using_pin,
        "expired": expired,
        "expired_username": expired_username,
        "pin_expires_at": pin_expires_at,
        "pin_no_expire": pin_no_expire,
        "users": users,
    })))
}

#[derive(Deserialize)]
pub struct PinSwitchPayload {
    pub user_id: i32,
    pub pin: String,
    #[serde(default)]
    pub is_mobile: bool,
}

/// Cambia el operador activo mediante PIN sin cerrar la sesión base del dispositivo.
pub async fn api_pin_switch_post(
    State(st): State<AppState>,
    Json(body): Json<PinSwitchPayload>,
) -> Result<impl IntoResponse, ApiError> {
    let pin_clean = body.pin.trim();
    if pin_clean.len() < 4 || pin_clean.len() > 6 || !pin_clean.chars().all(|c| c.is_ascii_digit()) {
        return Ok((
            StatusCode::BAD_REQUEST,
            HeaderMap::new(),
            Json(serde_json::json!({ "ok": false, "error": "El PIN debe tener entre 4 y 6 dígitos numéricos." })),
        ));
    }

    let row = sqlx::query(
        "SELECT u.id, u.username, u.is_staff, u.is_active, \
                COALESCE(p.pin_hash, '') AS pin_hash, \
                COALESCE(p.pin_no_expire_mobile, 0) AS pin_no_expire_mobile \
         FROM auth_user u \
         LEFT JOIN usuarios_pin_perfil p ON p.user_id = u.id \
         WHERE u.id = ? LIMIT 1",
    )
    .bind(body.user_id)
    .fetch_optional(&st.pool)
    .await?;

    let Some(r) = row else {
        return Ok((
            StatusCode::NOT_FOUND,
            HeaderMap::new(),
            Json(serde_json::json!({ "ok": false, "error": "Usuario no encontrado." })),
        ));
    };

    if r.get::<i8, _>("is_active") == 0 {
        return Ok((
            StatusCode::FORBIDDEN,
            HeaderMap::new(),
            Json(serde_json::json!({ "ok": false, "error": "Usuario inactivo." })),
        ));
    }

    let pin_hash: String = r.get("pin_hash");
    if pin_hash.is_empty() {
        return Ok((
            StatusCode::BAD_REQUEST,
            HeaderMap::new(),
            Json(serde_json::json!({ "ok": false, "error": "Este usuario no tiene un PIN configurado en Mi Perfil." })),
        ));
    }

    if !verify_django_password(pin_clean, &pin_hash) {
        return Ok((
            StatusCode::UNAUTHORIZED,
            HeaderMap::new(),
            Json(serde_json::json!({ "ok": false, "error": "PIN incorrecto." })),
        ));
    }

    let uid: i32 = r.get("id");
    let uname: String = r.get("username");
    let is_staff: bool = r.get::<i8, _>("is_staff") != 0;
    let allow_no_expire_mobile: bool = r.get::<i8, _>("pin_no_expire_mobile") != 0;

    let no_expire = body.is_mobile && allow_no_expire_mobile;
    let exp = if no_expire {
        0i64
    } else {
        chrono::Utc::now().timestamp() + PIN_TTL_SECS
    };
    let max_age = if no_expire { 31_536_000i64 } else { PIN_TTL_SECS };

    let payload = format!("{uid}:{uname}:{is_staff}:{exp}");
    let tok = sign_session_token(&payload, &st.auth_secret);
    let cookie = format!("{PIN_COOKIE_NAME}={tok}; Path=/; HttpOnly; SameSite=Lax; Max-Age={max_age}");

    let mut hdrs = HeaderMap::new();
    if let Ok(val) = cookie.parse() {
        hdrs.insert(header::SET_COOKIE, val);
    }

    Ok((
        StatusCode::OK,
        hdrs,
        Json(serde_json::json!({
            "ok": true,
            "user_id": uid,
            "username": uname,
            "no_expire": no_expire,
            "expires_at": if exp == 0 { serde_json::Value::Null } else { serde_json::json!(exp) },
        })),
    ))
}

/// Limpia la cookie de operador PIN y vuelve a la sesión base del dispositivo.
pub async fn api_pin_clear_post() -> impl IntoResponse {
    let mut hdrs = HeaderMap::new();
    let cookie = format!("{PIN_COOKIE_NAME}=; Path=/; HttpOnly; SameSite=Lax; Max-Age=0");
    if let Ok(val) = cookie.parse() {
        hdrs.insert(header::SET_COOKIE, val);
    }
    (
        StatusCode::OK,
        hdrs,
        Json(serde_json::json!({ "ok": true })),
    )
}

#[derive(Deserialize)]
pub struct PerfilPinForm {
    pub pin_code: Option<String>,
    pub pin_no_expire_mobile: Option<String>,
}

/// Guarda el PIN rápido (4-6 dígitos, hasheado con PBKDF2-SHA256) y la preferencia de no vencer en móvil.
pub async fn ui_perfil_pin_post(
    State(st): State<AppState>,
    Extension(sess): Extension<AuthSession>,
    Form(f): Form<PerfilPinForm>,
) -> Result<Html<String>, ApiError> {
    let no_expire_mob: i8 = if f.pin_no_expire_mobile.is_some() { 1 } else { 0 };
    let pin_raw = f.pin_code.unwrap_or_default().trim().to_string();

    if !pin_raw.is_empty() {
        if pin_raw.len() < 4 || pin_raw.len() > 6 || !pin_raw.chars().all(|c| c.is_ascii_digit()) {
            return Ok(Html(
                "<span class=\"text-rose-600 font-semibold\">El PIN debe tener entre 4 y 6 dígitos numéricos.</span>".to_string(),
            ));
        }
        let salt = format!("kouxpin{:x}{:x}", sess.user_id, chrono::Utc::now().timestamp_nanos_opt().unwrap_or(0));
        let hashed = hash_django_password(&pin_raw, &salt, 10_000);
        sqlx::query(
            "INSERT INTO usuarios_pin_perfil (user_id, pin_hash, pin_no_expire_mobile) \
             VALUES (?, ?, ?) \
             ON DUPLICATE KEY UPDATE pin_hash = VALUES(pin_hash), pin_no_expire_mobile = VALUES(pin_no_expire_mobile)",
        )
        .bind(sess.user_id)
        .bind(&hashed)
        .bind(no_expire_mob)
        .execute(&st.pool)
        .await?;
        return Ok(Html(
            "<span class=\"text-emerald-600 font-semibold\"><i class=\"fas fa-check-circle mr-1\"></i>PIN actualizado y preferencias guardadas.</span>".to_string(),
        ));
    }

    sqlx::query(
        "INSERT INTO usuarios_pin_perfil (user_id, pin_hash, pin_no_expire_mobile) \
         VALUES (?, '', ?) \
         ON DUPLICATE KEY UPDATE pin_no_expire_mobile = VALUES(pin_no_expire_mobile)",
    )
    .bind(sess.user_id)
    .bind(no_expire_mob)
    .execute(&st.pool)
    .await?;

    Ok(Html(
        "<span class=\"text-emerald-600 font-semibold\"><i class=\"fas fa-check-circle mr-1\"></i>Preferencia de móvil guardada.</span>".to_string(),
    ))
}

#[derive(Deserialize)]
pub struct AdminUserPinForm {
    pub pin_code: String,
    pub pin_no_expire_mobile: Option<String>,
}

/// Permite a un admin configurar el PIN rápido de otro usuario desde /usuarios.
pub async fn ui_admin_usuario_pin_post(
    State(st): State<AppState>,
    Path(target_user_id): Path<i32>,
    Form(f): Form<AdminUserPinForm>,
) -> Result<Redirect, ApiError> {
    let pin_raw = f.pin_code.trim();
    if pin_raw.len() >= 4 && pin_raw.len() <= 6 && pin_raw.chars().all(|c| c.is_ascii_digit()) {
        let salt = format!("kouxpin{:x}{:x}", target_user_id, chrono::Utc::now().timestamp_nanos_opt().unwrap_or(0));
        let hashed = hash_django_password(pin_raw, &salt, 10_000);
        let no_expire_mob: i8 = if f.pin_no_expire_mobile.is_some() { 1 } else { 0 };
        sqlx::query(
            "INSERT INTO usuarios_pin_perfil (user_id, pin_hash, pin_no_expire_mobile) \
             VALUES (?, ?, ?) \
             ON DUPLICATE KEY UPDATE pin_hash = VALUES(pin_hash), pin_no_expire_mobile = VALUES(pin_no_expire_mobile)",
        )
        .bind(target_user_id)
        .bind(&hashed)
        .bind(no_expire_mob)
        .execute(&st.pool)
        .await?;
    }
    Ok(Redirect::to("/usuarios"))
}
