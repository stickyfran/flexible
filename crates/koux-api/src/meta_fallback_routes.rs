use crate::{chat2_routes, ApiError, AppState};
use axum::{
    extract::State,
    http::{HeaderMap, StatusCode},
    response::Html,
    Form, Json,
};
use chrono::{DateTime, NaiveDateTime, Utc};
use serde::Deserialize;
use serde_json::{json, Value};
use sha2::{Digest, Sha256};
use sqlx::Row;
use std::path::{Path, PathBuf};

const DEFAULT_COOKIES_FILE: &str = "/home/ubuntu/kouxinator/data/meta_session_cookies.json";

fn ct_eq(a: &[u8], b: &[u8]) -> bool {
    if a.len() != b.len() {
        return false;
    }
    let mut diff = 0u8;
    for (x, y) in a.iter().zip(b.iter()) {
        diff |= x ^ y;
    }
    diff == 0
}

fn sha256_hex(input: &str) -> String {
    let mut hasher = Sha256::new();
    hasher.update(input.as_bytes());
    let digest = hasher.finalize();
    let mut out = String::with_capacity(digest.len() * 2);
    for b in digest {
        out.push_str(&format!("{b:02x}"));
    }
    out
}

fn truncate_chars(s: &str, max_chars: usize) -> String {
    s.chars().take(max_chars).collect()
}

fn parse_item_fecha(item: &Value) -> NaiveDateTime {
    if let Some(s) = item.get("fecha").and_then(|v| v.as_str()).map(str::trim).filter(|s| !s.is_empty()) {
        if let Ok(dt) = DateTime::parse_from_rfc3339(s) {
            return dt.with_timezone(&Utc).naive_utc();
        }
        for fmt in [
            "%Y-%m-%d %H:%M:%S%.f",
            "%Y-%m-%d %H:%M:%S",
            "%Y-%m-%dT%H:%M:%S%.f",
            "%Y-%m-%dT%H:%M:%S",
        ] {
            if let Ok(ndt) = NaiveDateTime::parse_from_str(s, fmt) {
                return ndt;
            }
        }
    }
    if let Some(ts_ms) = item
        .pointer("/raw_payload/ts_ms")
        .and_then(|v| v.as_i64())
        .filter(|&v| v > 1_000_000_000_000)
    {
        if let Some(dt) = DateTime::from_timestamp_millis(ts_ms) {
            return dt.naive_utc();
        }
    }
    Utc::now().naive_utc()
}

async fn validate_fallback_secret(st: &AppState, headers: &HeaderMap) -> Result<bool, ApiError> {
    let provided = headers
        .get("x-fallback-secret")
        .and_then(|v| v.to_str().ok())
        .map(str::trim)
        .unwrap_or("");
    if provided.is_empty() {
        return Ok(false);
    }
    let expected: Option<String> = sqlx::query_scalar(
        "SELECT fallback_secret FROM chat_center_configuracionmeta ORDER BY id ASC LIMIT 1",
    )
    .fetch_optional(&st.pool)
    .await?;
    let expected = expected.unwrap_or_default();
    let expected = expected.trim();
    if expected.is_empty() {
        return Ok(false);
    }
    Ok(ct_eq(provided.as_bytes(), expected.as_bytes()))
}

fn unauthorized_json() -> (StatusCode, Json<Value>) {
    (
        StatusCode::FORBIDDEN,
        Json(json!({ "ok": false, "error": "Unauthorized" })),
    )
}

pub async fn api_fallback_heartbeat(
    State(st): State<AppState>,
    headers: HeaderMap,
    body: String,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    if !validate_fallback_secret(&st, &headers).await? {
        return Ok(unauthorized_json());
    }
    let payload: Value = match serde_json::from_str(if body.trim().is_empty() { "{}" } else { &body }) {
        Ok(v) => v,
        Err(_) => {
            return Ok((
                StatusCode::BAD_REQUEST,
                Json(json!({ "ok": false, "error": "JSON inválido" })),
            ));
        }
    };

    let estado = payload
        .get("estado")
        .and_then(|v| v.as_str())
        .unwrap_or("ok")
        .trim();
    let estado = if estado.is_empty() { "ok" } else { estado };
    let detalle = payload
        .get("detalle")
        .and_then(|v| v.as_str())
        .unwrap_or("")
        .trim();
    let resumen = if detalle.is_empty() {
        estado.to_string()
    } else {
        format!("{estado}: {detalle}")
    };
    let resumen = truncate_chars(&resumen, 120);

    sqlx::query(
        "UPDATE chat_center_configuracionmeta \
         SET fallback_ultimo_heartbeat = NOW(6), fallback_estado = ?, actualizado_en = NOW(6) \
         ORDER BY id ASC LIMIT 1",
    )
    .bind(&resumen)
    .execute(&st.pool)
    .await?;

    // Gestión automática de alertas deduplicadas en notificaciones_notificacion
    if estado == "ok" {
        let _ = sqlx::query(
            "UPDATE notificaciones_notificacion SET leida = 1 \
             WHERE enlace = '/chat/meta' AND leida = 0",
        )
        .execute(&st.pool)
        .await;
    } else if matches!(estado, "checkpoint" | "relogin_failed" | "sin_proxy") {
        let recent_unread: i64 = sqlx::query_scalar(
            "SELECT COUNT(*) FROM notificaciones_notificacion \
             WHERE enlace = '/chat/meta' AND leida = 0 \
             AND fecha >= DATE_SUB(NOW(6), INTERVAL 2 HOUR)",
        )
        .fetch_one(&st.pool)
        .await
        .unwrap_or(0);

        if recent_unread == 0 {
            let (titulo, msg_base) = match estado {
                "checkpoint" => (
                    "Meta Business Suite requiere verificación manual",
                    "El worker detectó un checkpoint, CAPTCHA o 2FA manual en Meta. No se intenta evadir por seguridad. Revisalo y actualizá las cookies de respaldo en Ajustes Meta.",
                ),
                "relogin_failed" => (
                    "Falló el auto-relogin de Meta Business Suite",
                    "No se pudo renovar la sesión automática de Instagram / Facebook / WhatsApp. Verificá las credenciales o pegá cookies de respaldo en Ajustes Meta.",
                ),
                _ => (
                    "Worker Meta pausado: sin proxy residencial",
                    "El worker de Meta no pudo validar la salida por el proxy Tailscale (fail-closed activo para proteger la cuenta). Revisalo en Oracle o en Ajustes Meta.",
                ),
            };
            let mensaje = if detalle.is_empty() {
                msg_base.to_string()
            } else {
                format!("{msg_base} Detalle: {}", truncate_chars(detalle, 300))
            };
            let _ = sqlx::query(
                "INSERT INTO notificaciones_notificacion \
                 (tipo, titulo, mensaje, enlace, leida, fecha, usuario_id) \
                 VALUES ('sistema', ?, ?, '/chat/meta', 0, NOW(6), NULL)",
            )
            .bind(titulo)
            .bind(mensaje)
            .execute(&st.pool)
            .await;
        }
    }

    Ok((
        StatusCode::OK,
        Json(json!({ "ok": true, "estado": resumen })),
    ))
}

pub async fn api_fallback_ingest(
    State(st): State<AppState>,
    headers: HeaderMap,
    body: String,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    if !validate_fallback_secret(&st, &headers).await? {
        return Ok(unauthorized_json());
    }
    let payload: Value = match serde_json::from_str(if body.trim().is_empty() { "{}" } else { &body }) {
        Ok(v) => v,
        Err(_) => {
            return Ok((
                StatusCode::BAD_REQUEST,
                Json(json!({ "ok": false, "error": "JSON inválido" })),
            ));
        }
    };

    let Some(items) = payload.get("items").and_then(|v| v.as_array()) else {
        return Ok((
            StatusCode::BAD_REQUEST,
            Json(json!({ "ok": false, "error": "Se esperaba una lista \"items\"." })),
        ));
    };

    let mut creados: i64 = 0;
    let mut omitidos: i64 = 0;

    for item in items {
        let canal = item
            .get("canal")
            .and_then(|v| v.as_str())
            .unwrap_or("")
            .trim();
        if !matches!(canal, "whatsapp" | "instagram" | "facebook") {
            omitidos += 1;
            continue;
        }

        let ext_id = item
            .get("identificador_externo")
            .and_then(|v| v.as_str())
            .unwrap_or("")
            .trim();
        let ext_id = truncate_chars(ext_id, 120);
        let texto = item
            .get("texto")
            .and_then(|v| v.as_str())
            .unwrap_or("")
            .trim();
        if ext_id.is_empty() || texto.is_empty() {
            omitidos += 1;
            continue;
        }

        let es_backfill = item
            .get("es_backfill")
            .and_then(|v| v.as_bool())
            .unwrap_or(false);
        let texto_low = texto.to_ascii_lowercase();
        let es_placeholder_saliente = texto_low.starts_with("enviaste ")
            || texto_low.starts_with("you sent ");
        let direccion = if item.get("direccion").and_then(|v| v.as_str()) == Some("saliente")
            || es_placeholder_saliente
        {
            "saliente"
        } else {
            "entrante"
        };
        let nombre_raw = item
            .get("nombre_contacto")
            .and_then(|v| v.as_str())
            .unwrap_or("")
            .trim();
        let nombre_contacto = if nombre_raw.is_empty() {
            truncate_chars(&ext_id, 150)
        } else {
            truncate_chars(nombre_raw, 150)
        };
        let contacto_id = truncate_chars(
            item.get("contacto_identificador")
                .and_then(|v| v.as_str())
                .unwrap_or("")
                .trim(),
            150,
        );
        let avatar_url = truncate_chars(
            item.get("avatar_url")
                .and_then(|v| v.as_str())
                .unwrap_or("")
                .trim(),
            500,
        );
        let tipo_raw = item
            .get("tipo")
            .and_then(|v| v.as_str())
            .unwrap_or("texto")
            .trim()
            .to_ascii_lowercase();
        let tipo = match tipo_raw.as_str() {
            "image" | "imagen" => "image",
            "audio" | "voice" => "audio",
            "video" => "video",
            "document" | "archivo" => "document",
            "sticker" => "sticker",
            _ => "texto",
        };
        let media_url = truncate_chars(
            item.get("media_url")
                .and_then(|v| v.as_str())
                .unwrap_or("")
                .trim(),
            500,
        );
        let fecha = parse_item_fecha(item);

        let msg_ext_raw = item
            .get("id_mensaje_externo")
            .and_then(|v| v.as_str())
            .unwrap_or("")
            .trim();
        let msg_ext_id = if msg_ext_raw.is_empty() {
            let raw_key = format!("{canal}|{ext_id}|{direccion}|{texto}");
            format!("fbk_{}", &sha256_hex(&raw_key)[..32])
        } else {
            truncate_chars(msg_ext_raw, 150)
        };

        let exists_ext: i64 = sqlx::query_scalar(
            "SELECT COUNT(*) FROM chat_center_mensajechat WHERE id_mensaje_externo = ?",
        )
        .bind(&msg_ext_id)
        .fetch_one(&st.pool)
        .await?;
        if exists_ext > 0 {
            omitidos += 1;
            continue;
        }

        // Buscar conversación existente por (canal, identificador_externo)
        let mut conv_row = sqlx::query(
            "SELECT id, nombre_contacto, contacto_identificador, \
                    CAST(COALESCE(metadata, '{}') AS CHAR) AS metadata, \
                    fecha_ultimo_mensaje \
             FROM chat_center_conversacionchat \
             WHERE canal = ? AND identificador_externo = ? \
             ORDER BY id ASC LIMIT 1",
        )
        .bind(canal)
        .bind(&ext_id)
        .fetch_optional(&st.pool)
        .await?;

        // Fallback por nombre exacto (case-insensitive) si no empieza con "Usuario "
        if conv_row.is_none() && !nombre_contacto.is_empty() && !nombre_contacto.starts_with("Usuario ") {
            conv_row = sqlx::query(
                "SELECT id, nombre_contacto, contacto_identificador, \
                        CAST(COALESCE(metadata, '{}') AS CHAR) AS metadata, \
                        fecha_ultimo_mensaje \
                 FROM chat_center_conversacionchat \
                 WHERE canal = ? AND LOWER(nombre_contacto) = LOWER(?) \
                 ORDER BY fecha_ultimo_mensaje DESC LIMIT 1",
            )
            .bind(canal)
            .bind(&nombre_contacto)
            .fetch_optional(&st.pool)
            .await?;
        }

        let (conv_id, created, existing_nombre, existing_contacto_id, existing_meta_raw, existing_last_dt) =
            if let Some(r) = conv_row {
                (
                    r.get::<i64, _>("id"),
                    false,
                    r.try_get::<String, _>("nombre_contacto").unwrap_or_default(),
                    r.try_get::<String, _>("contacto_identificador").unwrap_or_default(),
                    r.try_get::<String, _>("metadata").unwrap_or_else(|_| "{}".to_string()),
                    r.try_get::<NaiveDateTime, _>("fecha_ultimo_mensaje").ok(),
                )
            } else {
                let meta_init = if avatar_url.is_empty() {
                    "{}".to_string()
                } else {
                    json!({ "avatar_url": avatar_url }).to_string()
                };
                let no_leido = i8::from(direccion == "entrante" && !es_backfill);
                let cant_nl: u32 = if no_leido == 1 { 1 } else { 0 };
                let res = sqlx::query(
                    "INSERT INTO chat_center_conversacionchat \
                     (canal, identificador_externo, nombre_contacto, contacto_identificador, estado, \
                      marcado_en_curso, no_leido, cantidad_no_leidos, ultimo_mensaje_texto, \
                      fecha_ultimo_mensaje, notas_internas, metadata, creado_en, actualizado_en, \
                      auto_reply_enabled, ml_item_id, ml_order_id, ml_claim_id) \
                     VALUES (?, ?, ?, ?, 'abierto', 0, ?, ?, ?, ?, '', ?, NOW(6), NOW(6), 0, '', '', '')",
                )
                .bind(canal)
                .bind(&ext_id)
                .bind(&nombre_contacto)
                .bind(&contacto_id)
                .bind(no_leido)
                .bind(cant_nl)
                .bind(texto)
                .bind(fecha)
                .bind(&meta_init)
                .execute(&st.pool)
                .await?;
                (
                    res.last_insert_id() as i64,
                    true,
                    nombre_contacto.clone(),
                    contacto_id.clone(),
                    meta_init,
                    Some(fecha),
                )
            };

        // Actualizar avatar en metadata si vino uno nuevo
        if !created && !avatar_url.is_empty() {
            let mut meta_val: Value =
                serde_json::from_str(&existing_meta_raw).unwrap_or_else(|_| json!({}));
            let cur_av = meta_val
                .get("avatar_url")
                .and_then(|v| v.as_str())
                .unwrap_or("");
            if cur_av != avatar_url {
                if let Some(obj) = meta_val.as_object_mut() {
                    obj.insert("avatar_url".to_string(), Value::String(avatar_url.clone()));
                } else {
                    meta_val = json!({ "avatar_url": avatar_url });
                }
                let _ = sqlx::query(
                    "UPDATE chat_center_conversacionchat SET metadata = ?, actualizado_en = NOW(6) WHERE id = ?",
                )
                .bind(meta_val.to_string())
                .bind(conv_id)
                .execute(&st.pool)
                .await;
            }
        }

        // Deduplicación adicional por texto idéntico (TRIM) y misma dirección solo si es cercano en tiempo (±5 min),
        // para no silenciar mensajes cortos repetidos ("hola", "gracias", "ok", "prueba") días después.
        let exists_dup: i64 = sqlx::query_scalar(
            "SELECT COUNT(*) FROM chat_center_mensajechat \
             WHERE conversacion_id = ? AND direccion = ? AND TRIM(texto) = ? \
               AND ABS(TIMESTAMPDIFF(SECOND, fecha, ?)) <= 300",
        )
        .bind(conv_id)
        .bind(direccion)
        .bind(texto)
        .bind(fecha)
        .fetch_one(&st.pool)
        .await?;
        if exists_dup > 0 {
            omitidos += 1;
            continue;
        }

        if !created {
            let should_update_name = !nombre_contacto.is_empty()
                && (existing_nombre.starts_with("Usuario ")
                    || existing_nombre.starts_with("Comentario IG")
                    || existing_nombre.is_empty());
            let incoming_is_ig_handle = canal == "instagram"
                && contacto_id.starts_with('@')
                && !contacto_id.contains(' ')
                && contacto_id.len() > 1;
            let existing_is_digits_only = !existing_contacto_id.is_empty()
                && existing_contacto_id.chars().all(|c| c.is_ascii_digit());
            let should_update_cid = !contacto_id.is_empty()
                && (existing_contacto_id.is_empty()
                    || (incoming_is_ig_handle && existing_is_digits_only));
            if should_update_name || should_update_cid {
                let new_name = if should_update_name {
                    &nombre_contacto
                } else {
                    &existing_nombre
                };
                let new_cid = if should_update_cid {
                    &contacto_id
                } else {
                    &existing_contacto_id
                };
                let _ = sqlx::query(
                    "UPDATE chat_center_conversacionchat \
                     SET nombre_contacto = ?, contacto_identificador = ?, actualizado_en = NOW(6) \
                     WHERE id = ?",
                )
                .bind(new_name)
                .bind(new_cid)
                .bind(conv_id)
                .execute(&st.pool)
                .await;
            }

            let is_newer = existing_last_dt.map(|d| fecha >= d).unwrap_or(true);
            if !es_backfill && is_newer {
                if direccion == "entrante" {
                    let _ = sqlx::query(
                        "UPDATE chat_center_conversacionchat \
                         SET ultimo_mensaje_texto = ?, fecha_ultimo_mensaje = ?, \
                             no_leido = 1, cantidad_no_leidos = cantidad_no_leidos + 1, \
                             estado = IF(estado IN ('resuelta', 'cerrada', 'cerrado'), 'abierto', estado), \
                             actualizado_en = NOW(6) \
                         WHERE id = ?",
                    )
                    .bind(texto)
                    .bind(fecha)
                    .bind(conv_id)
                    .execute(&st.pool)
                    .await;
                } else {
                    // Si un operador respondió desde Business Suite/celular, marcar la conversación como leída
                    let _ = sqlx::query(
                        "UPDATE chat_center_conversacionchat \
                         SET ultimo_mensaje_texto = ?, fecha_ultimo_mensaje = ?, \
                             no_leido = 0, cantidad_no_leidos = 0, \
                             actualizado_en = NOW(6) \
                         WHERE id = ?",
                    )
                    .bind(texto)
                    .bind(fecha)
                    .bind(conv_id)
                    .execute(&st.pool)
                    .await;
                }
            }
        }

        let estado_envio = if direccion == "entrante" {
            "entregado"
        } else {
            "enviado"
        };
        let remitente_nombre = if direccion == "entrante" {
            nombre_contacto.as_str()
        } else {
            "Operador (Business Suite)"
        };
        let raw_payload = match item.get("raw_payload") {
            Some(v) if v.is_object() => v.to_string(),
            _ => json!({ "source": "fallback" }).to_string(),
        };

        sqlx::query(
            "INSERT INTO chat_center_mensajechat \
             (direccion, tipo, texto, media_url, media_caption, id_mensaje_externo, \
              estado_envio, error_detalle, remitente_nombre, fecha, raw_payload, \
              conversacion_id, operador_id, origen_respuesta) \
             VALUES (?, ?, ?, ?, '', ?, ?, '', ?, ?, ?, ?, NULL, 'human')",
        )
        .bind(direccion)
        .bind(tipo)
        .bind(texto)
        .bind(&media_url)
        .bind(&msg_ext_id)
        .bind(estado_envio)
        .bind(remitente_nombre)
        .bind(fecha)
        .bind(&raw_payload)
        .bind(conv_id)
        .execute(&st.pool)
        .await?;

        creados += 1;
    }

    if creados > 0 {
        chat2_routes::emit_chat_event(&st, "new_message", None, None);
    }

    Ok((
        StatusCode::OK,
        Json(json!({ "ok": true, "creados": creados, "omitidos": omitidos })),
    ))
}

pub(crate) fn resolve_outbox_thread_key(
    raw_tk: &str,
    contacto_id: &str,
    ext_id: &str,
    metadata_json: &str,
) -> String {
    let tk_digits: String = raw_tk.chars().filter(|c| c.is_ascii_digit()).collect();
    if tk_digits.len() >= 5 {
        return tk_digits;
    }
    let cid_digits: String = contacto_id.chars().filter(|c| c.is_ascii_digit()).collect();
    if cid_digits.len() >= 5 {
        return cid_digits;
    }
    if let Some((_, tail)) = ext_id.rsplit_once('_') {
        if tail.len() >= 5 && tail.chars().all(|c| c.is_ascii_digit()) {
            return tail.to_string();
        }
    }
    if let Ok(meta) = serde_json::from_str::<Value>(metadata_json) {
        if let Some(av) = meta.get("avatar_url").and_then(|v| v.as_str()) {
            if let Some((_, rest)) = av.rsplit_once("/ls_") {
                let digits: String = rest.chars().take_while(|c| c.is_ascii_digit()).collect();
                if digits.len() >= 5 {
                    return digits;
                }
            }
        }
    }
    String::new()
}

pub async fn api_fallback_outbox(
    State(st): State<AppState>,
    headers: HeaderMap,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    if !validate_fallback_secret(&st, &headers).await? {
        return Ok(unauthorized_json());
    }
    let rows = sqlx::query(
        "SELECT m.id, m.conversacion_id, m.texto, \
                c.canal, c.identificador_externo, c.nombre_contacto, c.contacto_identificador, \
                CAST(COALESCE(c.metadata, '{}') AS CHAR) AS metadata_json, \
                CAST(COALESCE((SELECT JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(m2.raw_payload), m2.raw_payload, '{}'), '$.thread_key')) \
                          FROM chat_center_mensajechat m2 \
                          WHERE m2.conversacion_id = c.id \
                            AND JSON_VALID(m2.raw_payload) \
                            AND JSON_EXTRACT(m2.raw_payload, '$.thread_key') IS NOT NULL \
                          ORDER BY m2.id DESC LIMIT 1), '') AS CHAR) AS thread_key \
         FROM chat_center_mensajechat m \
         INNER JOIN chat_center_conversacionchat c ON c.id = m.conversacion_id \
         WHERE m.direccion = 'saliente' AND m.estado_envio = 'pendiente' \
           AND c.canal IN ('instagram', 'facebook', 'whatsapp') \
         ORDER BY m.fecha ASC LIMIT 20",
    )
    .fetch_all(&st.pool)
    .await?;

    let items: Vec<Value> = rows
        .into_iter()
        .map(|r| {
            let ext_id: String = r.get("identificador_externo");
            let cid: String = r.get("contacto_identificador");
            let raw_tk = r.try_get::<String, _>("thread_key").unwrap_or_default();
            let meta_json = r.try_get::<String, _>("metadata_json").unwrap_or_default();
            let resolved_tk = resolve_outbox_thread_key(&raw_tk, &cid, &ext_id, &meta_json);
            json!({
                "mensaje_id": r.get::<i64, _>("id"),
                "conversacion_id": r.get::<i64, _>("conversacion_id"),
                "canal": r.get::<String, _>("canal"),
                "identificador_externo": ext_id,
                "nombre_contacto": r.get::<String, _>("nombre_contacto"),
                "contacto_identificador": cid,
                "thread_key": resolved_tk,
                "texto": r.get::<String, _>("texto"),
                "es_comentario": ext_id.starts_with("comment:"),
            })
        })
        .collect();

    Ok((StatusCode::OK, Json(json!({ "ok": true, "items": items }))))
}

pub async fn api_fallback_ack(
    State(st): State<AppState>,
    headers: HeaderMap,
    body: String,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    if !validate_fallback_secret(&st, &headers).await? {
        return Ok(unauthorized_json());
    }
    let payload: Value = match serde_json::from_str(if body.trim().is_empty() { "{}" } else { &body }) {
        Ok(v) => v,
        Err(_) => {
            return Ok((
                StatusCode::BAD_REQUEST,
                Json(json!({ "ok": false, "error": "JSON inválido" })),
            ));
        }
    };
    let Some(mensaje_id) = payload.get("mensaje_id").and_then(|v| v.as_i64()) else {
        return Ok((
            StatusCode::BAD_REQUEST,
            Json(json!({ "ok": false, "error": "Falta mensaje_id." })),
        ));
    };
    let conv_id: Option<i64> = sqlx::query_scalar(
        "SELECT conversacion_id FROM chat_center_mensajechat WHERE id = ? LIMIT 1",
    )
    .bind(mensaje_id)
    .fetch_optional(&st.pool)
    .await?;

    let ok = payload.get("ok").and_then(|v| v.as_bool()).unwrap_or(false);
    if ok {
        let ext_id = payload
            .get("id_mensaje_externo")
            .and_then(|v| v.as_str())
            .map(|s| truncate_chars(s.trim(), 150))
            .filter(|s| !s.is_empty());
        let res = if let Some(eid) = ext_id {
            sqlx::query(
                "UPDATE chat_center_mensajechat \
                 SET estado_envio = 'enviado', id_mensaje_externo = ?, error_detalle = '' \
                 WHERE id = ?",
            )
            .bind(eid)
            .bind(mensaje_id)
            .execute(&st.pool)
            .await?
        } else {
            sqlx::query(
                "UPDATE chat_center_mensajechat \
                 SET estado_envio = 'enviado', error_detalle = '' \
                 WHERE id = ?",
            )
            .bind(mensaje_id)
            .execute(&st.pool)
            .await?
        };
        if res.rows_affected() == 0 {
            return Ok((
                StatusCode::NOT_FOUND,
                Json(json!({ "ok": false, "error": "Mensaje no encontrado" })),
            ));
        }
        chat2_routes::emit_chat_event(&st, "msg_status", conv_id, Some(mensaje_id));
        Ok((
            StatusCode::OK,
            Json(json!({ "ok": true, "estado_envio": "enviado" })),
        ))
    } else {
        let err = payload
            .get("error")
            .and_then(|v| v.as_str())
            .unwrap_or("Error en worker fallback");
        let res = sqlx::query(
            "UPDATE chat_center_mensajechat \
             SET estado_envio = 'fallido', error_detalle = ? \
             WHERE id = ?",
        )
        .bind(err)
        .bind(mensaje_id)
        .execute(&st.pool)
        .await?;
        if res.rows_affected() == 0 {
            return Ok((
                StatusCode::NOT_FOUND,
                Json(json!({ "ok": false, "error": "Mensaje no encontrado" })),
            ));
        }
        chat2_routes::emit_chat_event(&st, "msg_status", conv_id, Some(mensaje_id));
        Ok((
            StatusCode::OK,
            Json(json!({ "ok": true, "estado_envio": "fallido" })),
        ))
    }
}

pub(crate) fn cookies_file_path() -> PathBuf {
    std::env::var("META_COOKIES_FILE")
        .ok()
        .map(|s| s.trim().to_string())
        .filter(|s| !s.is_empty())
        .map(PathBuf::from)
        .unwrap_or_else(|| PathBuf::from(DEFAULT_COOKIES_FILE))
}

#[derive(Debug, Clone)]
pub(crate) struct ParsedCookies {
    pub user_agent: String,
    pub cookies: Vec<Value>,
}

pub(crate) fn parse_meta_cookies_input(raw: &str) -> Result<ParsedCookies, String> {
    let trimmed = raw.trim();
    if trimmed.is_empty() {
        return Err("Pegá el JSON de cookies o el header Cookie (c_user=...; xs=...).".to_string());
    }

    let mut user_agent = String::new();
    let mut cookies_out: Vec<Value> = Vec::new();

    if trimmed.starts_with('[') || trimmed.starts_with('{') {
        let val: Value = serde_json::from_str(trimmed)
            .map_err(|e| format!("JSON inválido: {e}"))?;
        let arr = if let Some(a) = val.as_array() {
            a
        } else if let Some(a) = val.get("cookies").and_then(|v| v.as_array()) {
            if let Some(ua) = val.get("user_agent").and_then(|v| v.as_str()) {
                user_agent = ua.trim().to_string();
            }
            a
        } else {
            return Err("El JSON debe ser una lista de cookies o un objeto con clave \"cookies\".".to_string());
        };
        for c in arr {
            let name = c.get("name").and_then(|v| v.as_str()).unwrap_or("").trim();
            let value = c.get("value").and_then(|v| v.as_str()).unwrap_or("").trim();
            if name.is_empty() || value.is_empty() {
                continue;
            }
            let domain = c
                .get("domain")
                .and_then(|v| v.as_str())
                .map(str::trim)
                .filter(|s| !s.is_empty())
                .unwrap_or(".facebook.com");
            let path = c
                .get("path")
                .and_then(|v| v.as_str())
                .map(str::trim)
                .filter(|s| !s.is_empty())
                .unwrap_or("/");
            cookies_out.push(json!({
                "name": name,
                "value": value,
                "domain": domain,
                "path": path,
            }));
        }
    } else {
        let cleaned = trimmed
            .strip_prefix("Cookie:")
            .or_else(|| trimmed.strip_prefix("cookie:"))
            .unwrap_or(trimmed);
        for part in cleaned.split(';') {
            let part = part.trim();
            if part.is_empty() {
                continue;
            }
            let Some((k, v)) = part.split_once('=') else {
                continue;
            };
            let name = k.trim();
            let value = v.trim();
            if name.is_empty() || value.is_empty() {
                continue;
            }
            cookies_out.push(json!({
                "name": name,
                "value": value,
                "domain": ".facebook.com",
                "path": "/",
            }));
        }
    }

    let has_c_user = cookies_out
        .iter()
        .any(|c| c.get("name").and_then(|v| v.as_str()) == Some("c_user"));
    let has_xs = cookies_out
        .iter()
        .any(|c| c.get("name").and_then(|v| v.as_str()) == Some("xs"));

    if !has_c_user || !has_xs {
        return Err(
            "Faltan cookies obligatorias de Meta: asegurate de incluir al menos \"c_user\" y \"xs\"."
                .to_string(),
        );
    }

    Ok(ParsedCookies {
        user_agent,
        cookies: cookies_out,
    })
}

fn write_cookies_atomic(path: &Path, parsed: &ParsedCookies) -> std::io::Result<()> {
    if let Some(parent) = path.parent() {
        std::fs::create_dir_all(parent)?;
    }
    let existing_ua = std::fs::read_to_string(path)
        .ok()
        .and_then(|s| serde_json::from_str::<Value>(&s).ok())
        .and_then(|v| v.get("user_agent").and_then(|u| u.as_str().map(str::to_string)))
        .unwrap_or_default();
    let ua = if !parsed.user_agent.is_empty() {
        parsed.user_agent.clone()
    } else if !existing_ua.is_empty() {
        existing_ua
    } else {
        "Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36".to_string()
    };

    let payload = json!({
        "user_agent": ua,
        "updated_at": Utc::now().to_rfc3339(),
        "cookies": parsed.cookies,
    });
    let serialized = serde_json::to_string_pretty(&payload)
        .map_err(|e| std::io::Error::new(std::io::ErrorKind::InvalidData, e))?;

    let tmp_path = path.with_extension("json.tmp");
    std::fs::write(&tmp_path, serialized)?;
    #[cfg(unix)]
    {
        use std::os::unix::fs::PermissionsExt;
        let _ = std::fs::set_permissions(&tmp_path, std::fs::Permissions::from_mode(0o600));
    }
    std::fs::rename(&tmp_path, path)?;
    Ok(())
}

#[derive(Deserialize)]
pub struct MetaCookiesForm {
    cookies_raw: String,
}

pub async fn ui_chat_meta_cookies_post(
    State(st): State<AppState>,
    Form(f): Form<MetaCookiesForm>,
) -> Result<Html<String>, ApiError> {
    let parsed = match parse_meta_cookies_input(&f.cookies_raw) {
        Ok(p) => p,
        Err(msg) => {
            return Ok(Html(format!(
                "<div class=\"rounded-lg border border-rose-200 bg-rose-50 dark:bg-rose-950/30 dark:border-rose-900 px-3 py-2 text-rose-700 dark:text-rose-300\">{}</div>",
                html_escape(&msg)
            )));
        }
    };

    let path = cookies_file_path();
    if let Err(e) = write_cookies_atomic(&path, &parsed) {
        return Ok(Html(format!(
            "<div class=\"rounded-lg border border-rose-200 bg-rose-50 dark:bg-rose-950/30 dark:border-rose-900 px-3 py-2 text-rose-700 dark:text-rose-300\">No se pudo guardar {}: {}</div>",
            html_escape(&path.display().to_string()),
            html_escape(&e.to_string())
        )));
    }

    let _ = sqlx::query(
        "UPDATE chat_center_configuracionmeta \
         SET fallback_estado = 'cookies_updated: esperando sincronización', actualizado_en = NOW(6) \
         ORDER BY id ASC LIMIT 1",
    )
    .execute(&st.pool)
    .await;

    Ok(Html(format!(
        "<div class=\"rounded-lg border border-emerald-200 bg-emerald-50 dark:bg-emerald-950/30 dark:border-emerald-900 px-3 py-2 text-emerald-700 dark:text-emerald-300\">Cookies guardadas ({} cookies válidas con <code>c_user</code> y <code>xs</code>). El worker las recargará automáticamente en ~15 segundos.</div>",
        parsed.cookies.len()
    )))
}

fn html_escape(s: &str) -> String {
    s.replace('&', "&amp;")
        .replace('<', "&lt;")
        .replace('>', "&gt;")
        .replace('"', "&quot;")
        .replace('\'', "&#39;")
}

pub(crate) fn compute_fallback_status(estado: &str, hb_dt: Option<NaiveDateTime>) -> (String, String) {
    let age_min = hb_dt.map(|dt| (Utc::now().naive_utc() - dt).num_minutes().max(0));
    let age_label = match age_min {
        Some(m) if m < 1 => "hace menos de 1 min".to_string(),
        Some(m) if m < 60 => format!("hace {m} min"),
        Some(m) if m < 1440 => format!("hace {} h {} min", m / 60, m % 60),
        Some(m) => format!("hace {} d {} h", m / 1440, (m % 1440) / 60),
        None => "sin latidos registrados".to_string(),
    };
    let low = estado.to_ascii_lowercase();
    let level = if low.starts_with("checkpoint")
        || low.starts_with("relogin_failed")
        || low.starts_with("sin_proxy")
        || low.starts_with("relogin")
    {
        "error"
    } else if low.starts_with("cookies_updated") {
        "warn"
    } else if let Some(m) = age_min {
        if m <= 5 && low.starts_with("ok") {
            "ok"
        } else if m <= 20 {
            "warn"
        } else {
            "error"
        }
    } else {
        "error"
    };
    (level.to_string(), age_label)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn test_ct_eq() {
        assert!(ct_eq(b"secret123", b"secret123"));
        assert!(!ct_eq(b"secret123", b"secret124"));
        assert!(!ct_eq(b"short", b"longer"));
    }

    #[test]
    fn test_parse_cookies_json_array() {
        let raw = r#"[
            {"name":"c_user","value":"12345","domain":".facebook.com"},
            {"name":"xs","value":"abc%3Adef","domain":".facebook.com"}
        ]"#;
        let parsed = parse_meta_cookies_input(raw).unwrap();
        assert_eq!(parsed.cookies.len(), 2);
    }

    #[test]
    fn test_parse_cookies_header_string() {
        let raw = "Cookie: datr=xyz; c_user=99999; xs=tok123; fr=foo";
        let parsed = parse_meta_cookies_input(raw).unwrap();
        assert_eq!(parsed.cookies.len(), 4);
    }

    #[test]
    fn test_parse_cookies_rejects_missing_xs() {
        let raw = "c_user=99999; datr=xyz";
        assert!(parse_meta_cookies_input(raw).is_err());
    }

    #[test]
    fn test_parse_iso_datetime_rfc3339() {
        let item = json!({ "fecha": "2026-12-27T15:30:00Z" });
        let dt = parse_item_fecha(&item);
        assert_eq!(dt.format("%Y-%m-%d %H:%M:%S").to_string(), "2026-12-27 15:30:00");

        let item_ts = json!({ "raw_payload": { "ts_ms": 1797447079322i64 } });
        let dt2 = parse_item_fecha(&item_ts);
        assert!(dt2.format("%Y").to_string() == "2026");
    }

    #[test]
    fn test_resolve_outbox_thread_key_fallbacks() {
        assert_eq!(
            resolve_outbox_thread_key("110182807049198", "@frxnhernandez", "bs_in_11f7", "{}"),
            "110182807049198"
        );
        assert_eq!(
            resolve_outbox_thread_key("", "", "bs_in_8a04", r#"{"avatar_url":"/media/chat_avatars/ls_100039483131654.jpg"}"#),
            "100039483131654"
        );
        assert_eq!(
            resolve_outbox_thread_key("", "", "ls_wh_1480208945180052", "{}"),
            "1480208945180052"
        );
    }
}
