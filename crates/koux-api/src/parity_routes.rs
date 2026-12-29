use axum::{
    extract::{Path, Query, Request, State},
    http::{header, StatusCode},
    response::{Html, IntoResponse, Redirect, Response},
    Form, Json,
};
use rust_decimal::Decimal;
use serde::Deserialize;
use sqlx::Row;
use std::collections::HashMap;

use crate::{chat2_routes::emit_chat_event, ApiError, AppState};

fn percent_decode(s: &str) -> String {
    let bytes = s.as_bytes();
    let mut out = Vec::with_capacity(bytes.len());
    let mut i = 0;
    while i < bytes.len() {
        match bytes[i] {
            b'+' => {
                out.push(b' ');
                i += 1;
            }
            b'%' if i + 2 < bytes.len() => {
                if let Ok(hex) = std::str::from_utf8(&bytes[i + 1..i + 3]) {
                    if let Ok(val) = u8::from_str_radix(hex, 16) {
                        out.push(val);
                        i += 3;
                        continue;
                    }
                }
                out.push(b'%');
                i += 1;
            }
            b => {
                out.push(b);
                i += 1;
            }
        }
    }
    String::from_utf8_lossy(&out).to_string()
}

/// Lee campos clave-valor tanto desde JSON como desde `multipart/form-data` o `x-www-form-urlencoded`.
pub(crate) async fn extract_fields_any(req: Request) -> HashMap<String, String> {
    let ct = req
        .headers()
        .get(header::CONTENT_TYPE)
        .and_then(|v| v.to_str().ok())
        .unwrap_or("")
        .to_ascii_lowercase();
    let mut map = HashMap::new();
    if ct.starts_with("multipart/form-data") {
        if let Ok(mut mp) = <axum::extract::Multipart as axum::extract::FromRequest<()>>::from_request(req, &()).await {
            while let Ok(Some(field)) = mp.next_field().await {
                if let Some(name) = field.name().map(|s| s.to_string()) {
                    if let Ok(val) = field.text().await {
                        map.insert(name, val);
                    }
                }
            }
        }
        return map;
    }
    if let Ok(bytes) = axum::body::to_bytes(req.into_body(), 1024 * 1024).await {
        if ct.contains("application/json") || bytes.starts_with(b"{") {
            if let Ok(serde_json::Value::Object(obj)) = serde_json::from_slice(&bytes) {
                for (k, v) in obj {
                    let s = match v {
                        serde_json::Value::String(s) => s,
                        serde_json::Value::Null => String::new(),
                        other => other.to_string(),
                    };
                    map.insert(k, s);
                }
            }
        } else {
            let text = String::from_utf8_lossy(&bytes);
            for pair in text.split('&') {
                if let Some((k, v)) = pair.split_once('=') {
                    map.insert(percent_decode(k), percent_decode(v));
                }
            }
        }
    }
    map
}

// ═════════════════════════════════════════════════════════════════════════════
// 1. CHAT CENTER — Endpoints faltantes de bandeja.html + Envío Saliente Real
// ═════════════════════════════════════════════════════════════════════════════

pub async fn api_chat_enviar_post(
    State(st): State<AppState>,
    Path(conv_id): Path<i64>,
    req: Request,
) -> Result<Json<serde_json::Value>, ApiError> {
    let operador_nombre = req
        .extensions()
        .get::<crate::AuthSession>()
        .map(|s| s.auditor_name().to_string())
        .unwrap_or_else(|| "Operador".to_string());
    let fields = extract_fields_any(req).await;
    let texto_owned = fields.get("texto").cloned().unwrap_or_default();
    let texto = texto_owned.trim();
    let origen = match fields.get("origen_respuesta").map(|s| s.trim()).unwrap_or("human") {
        "suggested" => "suggested",
        "auto_replied" => "auto_replied",
        _ => "human",
    };
    if texto.is_empty() {
        return Ok(Json(serde_json::json!({ "ok": false, "error": "El mensaje no puede estar vacío." })));
    }
    let conv = sqlx::query(
        "SELECT canal, identificador_externo, COALESCE(contacto_identificador, '') AS contacto_identificador, \
                COALESCE(ml_order_id, '') AS ml_order_id, ml_question_id \
         FROM chat_center_conversacionchat WHERE id = ?",
    )
    .bind(conv_id)
    .fetch_optional(&st.pool)
    .await?
    .ok_or_else(|| ApiError(anyhow::anyhow!("Conversación #{conv_id} no encontrada")))?;

    let canal: String = conv.get("canal");
    let ext_id: String = conv.get("identificador_externo");
    let contacto: String = conv.get("contacto_identificador");
    let ml_order_id: String = conv.get("ml_order_id");
    let ml_q_pk: Option<i64> = conv.get("ml_question_id");
    let target = if !contacto.is_empty() { &contacto } else { &ext_id };

    let meta_cfg = koux_db::get_meta_config(&st.pool).await.unwrap_or_default();
    let token = if !meta_cfg.access_token.is_empty() {
        meta_cfg.access_token.clone()
    } else {
        std::env::var("META_ACCESS_TOKEN").unwrap_or_default()
    };

    let fallback_ready: bool = sqlx::query_scalar::<_, i64>(
        "SELECT COUNT(*) FROM chat_center_configuracionmeta \
         WHERE fallback_activo = 1 \
            OR (fallback_ultimo_heartbeat IS NOT NULL \
                AND fallback_ultimo_heartbeat >= DATE_SUB(NOW(6), INTERVAL 15 MINUTE))",
    )
    .fetch_one(&st.pool)
    .await
    .unwrap_or(0)
        > 0;

    let mut estado_envio = "enviado".to_string();
    let mut error_detalle = String::new();
    let mut id_msg_ext = String::new();

    match canal.to_ascii_lowercase().as_str() {
        "whatsapp" => {
            // WhatsApp Cloud API solo acepta números E.164 reales (no thread_keys internos de Business Suite).
            let target_digits: String = target.chars().filter(|c| c.is_ascii_digit()).collect();
            let ext_is_phone = ext_id.len() >= 10
                && ext_id.len() <= 14
                && ext_id.chars().all(|c| c.is_ascii_digit());
            let is_bs_thread = ext_id.starts_with("bs_wh_") || ext_id.starts_with("ls_wh_");
            let use_cloud_api = !token.is_empty()
                && !meta_cfg.whatsapp_phone_number_id.is_empty()
                && (ext_is_phone || (!is_bs_thread && target_digits.len() >= 10 && target_digits.len() <= 14));
            let cloud_target = if ext_is_phone { ext_id.as_str() } else { target };

            if use_cloud_api {
                if let Ok(client) = koux_integrations::MetaGraphClient::from_creds(
                    &token,
                    &meta_cfg.ad_account_id,
                    &meta_cfg.pixel_id,
                    &meta_cfg.facebook_page_id,
                    &meta_cfg.instagram_account_id,
                    &meta_cfg.app_secret,
                ) {
                    match client.send_whatsapp_text(&meta_cfg.whatsapp_phone_number_id, cloud_target, texto).await {
                        Ok(res) => {
                            if let Some(mid) = res.pointer("/messages/0/id").and_then(|v| v.as_str()) {
                                id_msg_ext = mid.to_string();
                            } else if let Some(err) = res.get("error") {
                                estado_envio = "error".to_string();
                                error_detalle = err.to_string();
                            }
                        }
                        Err(e) => {
                            estado_envio = "error".to_string();
                            error_detalle = e.to_string();
                        }
                    }
                }
            } else if fallback_ready {
                estado_envio = "pendiente".to_string();
                error_detalle.clear();
            } else {
                estado_envio = "local_sin_token".to_string();
                error_detalle = "Guardado local: falta configurar access_token / whatsapp_phone_number_id en /meta/configuracion".to_string();
            }
        }
        "instagram" | "messenger" | "facebook" => {
            let is_bs_thread = ext_id.starts_with("bs_") || ext_id.starts_with("ls_");
            let target_is_numeric = !target.is_empty() && target.chars().all(|c| c.is_ascii_digit());
            if !token.is_empty() && !is_bs_thread && target_is_numeric {
                let page_or_ig = if canal.eq_ignore_ascii_case("instagram") && !meta_cfg.instagram_account_id.is_empty() {
                    &meta_cfg.instagram_account_id
                } else {
                    &meta_cfg.facebook_page_id
                };
                if let Ok(client) = koux_integrations::MetaGraphClient::from_creds(
                    &token,
                    &meta_cfg.ad_account_id,
                    &meta_cfg.pixel_id,
                    &meta_cfg.facebook_page_id,
                    &meta_cfg.instagram_account_id,
                    &meta_cfg.app_secret,
                ) {
                    match client.send_page_message(page_or_ig, target, texto).await {
                        Ok(res) => {
                            if let Some(mid) = res.get("message_id").and_then(|v| v.as_str()) {
                                id_msg_ext = mid.to_string();
                            } else if let Some(err) = res.get("error") {
                                if fallback_ready {
                                    estado_envio = "pendiente".to_string();
                                    error_detalle.clear();
                                } else {
                                    estado_envio = "error".to_string();
                                    error_detalle = err.to_string();
                                }
                            }
                        }
                        Err(e) => {
                            if fallback_ready {
                                estado_envio = "pendiente".to_string();
                                error_detalle.clear();
                            } else {
                                estado_envio = "error".to_string();
                                error_detalle = e.to_string();
                            }
                        }
                    }
                }
            } else if fallback_ready {
                estado_envio = "pendiente".to_string();
                error_detalle.clear();
            } else {
                estado_envio = "local_sin_token".to_string();
                error_detalle = "Guardado local: falta access_token en /meta/configuracion".to_string();
            }
        }
        "ml_pregunta" => {
            let (ml_url, ml_key, ml_sec) = koux_db::get_ml_pull_credentials(&st.pool).await.unwrap_or_default();
            if !ml_url.is_empty() && !ml_key.is_empty() && !ml_sec.is_empty() {
                if let Ok(client) = koux_integrations::MlProxyClient::new(ml_url, ml_key, ml_sec) {
                    if let Err(e) = client.reply_question(&ext_id, texto).await {
                        estado_envio = "error".to_string();
                        error_detalle = e.to_string();
                    }
                }
            } else {
                estado_envio = "local_sin_token".to_string();
                error_detalle = "Guardado local: falta configurar ML Pull en Ajustes".to_string();
            }
            if let Some(qpk) = ml_q_pk {
                let _ = koux_db::ml_responder_pregunta_local(&st.pool, qpk, texto).await;
            }
        }
        "ml_orden" | "ml_reclamo" | "mercadolibre" => {
            let oid = if !ml_order_id.is_empty() { ml_order_id.as_str() } else { target };
            let (ml_url, ml_key, ml_sec) = koux_db::get_ml_pull_credentials(&st.pool).await.unwrap_or_default();
            if !ml_url.is_empty() && !ml_key.is_empty() && !ml_sec.is_empty() {
                if let Ok(client) = koux_integrations::MlProxyClient::new(ml_url, ml_key, ml_sec) {
                    if let Err(e) = client.reply_message(oid, texto).await {
                        estado_envio = "error".to_string();
                        error_detalle = e.to_string();
                    }
                }
            } else {
                estado_envio = "local_sin_token".to_string();
                error_detalle = "Guardado local: falta configurar ML Pull en Ajustes".to_string();
            }
        }
        _ => {}
    }

    let media_url = fields.get("media_url").map(|s| s.trim()).unwrap_or("");
    let res = sqlx::query(
        "INSERT INTO chat_center_mensajechat \
         (conversacion_id, direccion, tipo, texto, media_url, media_caption, id_mensaje_externo, \
          estado_envio, error_detalle, remitente_nombre, fecha, raw_payload, origen_respuesta) \
         VALUES (?, 'saliente', ?, ?, ?, '', ?, ?, ?, ?, NOW(6), '{}', ?)",
    )
    .bind(conv_id)
    .bind(if media_url.is_empty() { "text" } else { "image" })
    .bind(texto)
    .bind(media_url)
    .bind(&id_msg_ext)
    .bind(&estado_envio)
    .bind(&error_detalle)
    .bind(if origen == "auto_replied" { "Auto-Reply MCP" } else { operador_nombre.as_str() })
    .bind(origen)
    .execute(&st.pool)
    .await?;

    let msg_id = res.last_insert_id() as i64;
    sqlx::query(
        "UPDATE chat_center_conversacionchat \
         SET ultimo_mensaje_texto = ?, fecha_ultimo_mensaje = NOW(6), no_leido = 0, cantidad_no_leidos = 0, actualizado_en = NOW(6) \
         WHERE id = ?",
    )
    .bind(texto)
    .bind(conv_id)
    .execute(&st.pool)
    .await?;

    emit_chat_event(&st, "new_message", Some(conv_id), Some(msg_id));

    Ok(Json(serde_json::json!({
        "ok": estado_envio != "error",
        "mensaje_id": msg_id,
        "origen_respuesta": origen,
        "estado_envio": estado_envio,
        "error": error_detalle,
    })))
}

pub async fn api_chat_toggle_en_curso_post(
    State(st): State<AppState>,
    Path(conv_id): Path<i64>,
) -> Result<Json<serde_json::Value>, ApiError> {
    let cur: i8 = sqlx::query_scalar("SELECT marcado_en_curso FROM chat_center_conversacionchat WHERE id = ?")
        .bind(conv_id)
        .fetch_optional(&st.pool)
        .await?
        .ok_or_else(|| ApiError(anyhow::anyhow!("Conversación no encontrada")))?;
    let next = if cur != 0 { 0i8 } else { 1i8 };
    sqlx::query("UPDATE chat_center_conversacionchat SET marcado_en_curso = ?, actualizado_en = NOW(6) WHERE id = ?")
        .bind(next)
        .bind(conv_id)
        .execute(&st.pool)
        .await?;
    emit_chat_event(&st, "conv_updated", Some(conv_id), None);
    Ok(Json(serde_json::json!({ "ok": true, "marcado_en_curso": next != 0 })))
}

pub async fn api_chat_cambiar_estado_post(
    State(st): State<AppState>,
    Path(conv_id): Path<i64>,
    req: Request,
) -> Result<Json<serde_json::Value>, ApiError> {
    let fields = extract_fields_any(req).await;
    if fields.get("toggle_no_leido").map(|s| s.as_str()) == Some("1") {
        let cur: i64 = sqlx::query_scalar("SELECT CAST(no_leido AS SIGNED) FROM chat_center_conversacionchat WHERE id = ?")
            .bind(conv_id)
            .fetch_optional(&st.pool)
            .await?
            .unwrap_or(0);
        let next = if cur != 0 { 0i8 } else { 1i8 };
        sqlx::query("UPDATE chat_center_conversacionchat SET no_leido = ?, cantidad_no_leidos = ?, actualizado_en = NOW(6) WHERE id = ?")
            .bind(next)
            .bind(if next != 0 { 1u32 } else { 0u32 })
            .bind(conv_id)
            .execute(&st.pool)
            .await?;
        emit_chat_event(&st, "conv_updated", Some(conv_id), None);
        return Ok(Json(serde_json::json!({ "ok": true, "no_leido": next != 0 })));
    }
    let raw_est = fields.get("estado").map(|s| s.trim()).unwrap_or("abierto");
    let est = match raw_est.to_ascii_lowercase().as_str() {
        "cerrada" | "cerrado" | "resuelta" => "cerrado",
        "en_curso" => "en_curso",
        _ => "abierto",
    };
    sqlx::query("UPDATE chat_center_conversacionchat SET estado = ?, actualizado_en = NOW(6) WHERE id = ?")
        .bind(est)
        .bind(conv_id)
        .execute(&st.pool)
        .await?;
    emit_chat_event(&st, "conv_updated", Some(conv_id), None);
    Ok(Json(serde_json::json!({ "ok": true, "estado": est })))
}

pub async fn api_chat_guardar_notas_post(
    State(st): State<AppState>,
    Path(conv_id): Path<i64>,
    req: Request,
) -> Result<Json<serde_json::Value>, ApiError> {
    let fields = extract_fields_any(req).await;
    let notas = fields
        .get("notas")
        .or_else(|| fields.get("notas_internas"))
        .cloned()
        .unwrap_or_default();
    sqlx::query("UPDATE chat_center_conversacionchat SET notas_internas = ?, actualizado_en = NOW(6) WHERE id = ?")
        .bind(notas.trim())
        .bind(conv_id)
        .execute(&st.pool)
        .await?;
    Ok(Json(serde_json::json!({ "ok": true })))
}

#[derive(Deserialize)]
pub struct ChatVincularPayload {
    pub cliente_id: Option<i64>,
    pub pedido_id: Option<i64>,
}

#[derive(Deserialize)]
pub struct ChatPedidosRecientesQuery {
    pub q: Option<String>,
    pub dias: Option<i64>,
}

pub async fn api_chat_pedidos_recientes_get(
    State(st): State<AppState>,
    Query(query): Query<ChatPedidosRecientesQuery>,
) -> Result<Json<serde_json::Value>, ApiError> {
    let dias = query.dias.unwrap_or(30).clamp(1, 180);
    let q = query.q.unwrap_or_default().trim().to_string();
    let rows = if q.is_empty() {
        sqlx::query(
            "SELECT p.id, p.cliente_id, \
                    COALESCE(NULLIF(TRIM(p.nombre_comprador), ''), \
                             NULLIF(TRIM(cl.nombre), ''), \
                             CONCAT('Pedido #', p.id)) AS nombre, \
                    COALESCE(c.nombre, '') AS canal, \
                    COALESCE(e.nombre, '') AS estado, \
                    CAST(COALESCE(p.monto_total, 0) AS DOUBLE) AS monto_total, \
                    DATE_FORMAT(DATE_SUB(p.fecha_creacion, INTERVAL 3 HOUR), '%d/%m %H:%i') AS fecha \
             FROM ventas_pedido p \
             LEFT JOIN ventas_cliente cl ON cl.id = p.cliente_id \
             LEFT JOIN ventas_canalventa c ON c.id = p.canal_id \
             LEFT JOIN ventas_estadopedido e ON e.id = p.estado_logistico_id \
             WHERE p.is_deleted = 0 \
               AND p.fecha_creacion >= DATE_SUB(NOW(), INTERVAL ? DAY) \
             ORDER BY p.fecha_creacion DESC, p.id DESC \
             LIMIT 30",
        )
        .bind(dias)
        .fetch_all(&st.pool)
        .await?
    } else {
        let like = format!("%{q}%");
        sqlx::query(
            "SELECT p.id, p.cliente_id, \
                    COALESCE(NULLIF(TRIM(p.nombre_comprador), ''), \
                             NULLIF(TRIM(cl.nombre), ''), \
                             CONCAT('Pedido #', p.id)) AS nombre, \
                    COALESCE(c.nombre, '') AS canal, \
                    COALESCE(e.nombre, '') AS estado, \
                    CAST(COALESCE(p.monto_total, 0) AS DOUBLE) AS monto_total, \
                    DATE_FORMAT(DATE_SUB(p.fecha_creacion, INTERVAL 3 HOUR), '%d/%m %H:%i') AS fecha \
             FROM ventas_pedido p \
             LEFT JOIN ventas_cliente cl ON cl.id = p.cliente_id \
             LEFT JOIN ventas_canalventa c ON c.id = p.canal_id \
             LEFT JOIN ventas_estadopedido e ON e.id = p.estado_logistico_id \
             WHERE p.is_deleted = 0 \
               AND (CAST(p.id AS CHAR) LIKE ? \
                    OR LOWER(COALESCE(p.nombre_comprador, '')) LIKE LOWER(?) \
                    OR LOWER(COALESCE(cl.nombre, '')) LIKE LOWER(?)) \
             ORDER BY p.fecha_creacion DESC, p.id DESC \
             LIMIT 30",
        )
        .bind(&like)
        .bind(&like)
        .bind(&like)
        .fetch_all(&st.pool)
        .await?
    };

    let items: Vec<serde_json::Value> = rows
        .into_iter()
        .map(|r| {
            serde_json::json!({
                "id": r.try_get::<i64, _>("id").unwrap_or(0),
                "cliente_id": r.try_get::<Option<i64>, _>("cliente_id").ok().flatten(),
                "nombre": r.try_get::<String, _>("nombre").unwrap_or_default(),
                "canal": r.try_get::<String, _>("canal").unwrap_or_default(),
                "estado": r.try_get::<String, _>("estado").unwrap_or_default(),
                "monto_total": r.try_get::<f64, _>("monto_total").unwrap_or(0.0),
                "fecha": r.try_get::<String, _>("fecha").unwrap_or_default(),
            })
        })
        .collect();

    Ok(Json(serde_json::json!({ "ok": true, "dias": dias, "items": items })))
}

pub async fn api_chat_vincular_post(
    State(st): State<AppState>,
    Path(conv_id): Path<i64>,
    Json(body): Json<ChatVincularPayload>,
) -> Result<Json<serde_json::Value>, ApiError> {
    sqlx::query("UPDATE chat_center_conversacionchat SET cliente_id = ?, pedido_id = ?, actualizado_en = NOW(6) WHERE id = ?")
        .bind(body.cliente_id)
        .bind(body.pedido_id)
        .bind(conv_id)
        .execute(&st.pool)
        .await?;
    st.cache.invalidate(&[
        crate::cache::CacheTag::Ventas,
        crate::cache::CacheTag::Pedidos,
        crate::cache::CacheTag::ChatUnread,
    ]);
    emit_chat_event(&st, "conv_updated", Some(conv_id), None);
    Ok(Json(serde_json::json!({ "ok": true, "cliente_id": body.cliente_id, "pedido_id": body.pedido_id })))
}

pub async fn api_chat_sincronizar_ml_post(
    State(st): State<AppState>,
) -> Result<Json<serde_json::Value>, ApiError> {
    let mut remote_info = serde_json::Value::Null;
    let mut claims_sync = serde_json::Value::Null;
    let mut questions_sync = serde_json::Value::Null;
    let mut messages_sync: usize = 0;

    let (ml_url, ml_key, ml_sec) = koux_db::get_ml_pull_credentials(&st.pool).await.unwrap_or_default();
    if !ml_url.trim().is_empty() && !ml_key.trim().is_empty() && !ml_sec.trim().is_empty() {
        if let Ok(client) = koux_integrations::MlProxyClient::new(ml_url, ml_key, ml_sec) {
            let claims_res = client.pull_claims(50).await.ok();
            let q_res = client.pull_unanswered_questions(50).await.ok();
            let msgs_res = client.pull_messages(50).await.ok();

            if let Some(ref c_val) = claims_res {
                if let Some(arr) = c_val.get("claims").cloned() {
                    if let Ok(inputs) = serde_json::from_value::<Vec<koux_db::MlClaimInput>>(arr) {
                        if let Ok(rep) = koux_db::ml_sync_claims(&st.pool, &inputs, false).await {
                            claims_sync = serde_json::to_value(rep).unwrap_or(serde_json::Value::Null);
                        }
                    }
                }
            }

            if let Some(ref q_val) = q_res {
                let is_ok = q_val.get("ok").and_then(|v| v.as_bool()).unwrap_or(false);
                if is_ok {
                    if let Some(arr) = q_val.get("questions").and_then(|v| v.as_array()) {
                        let reconcile = arr.len() < 50;
                        if let Ok((up, closed)) = koux_db::ml_sync_questions(&st.pool, arr, reconcile).await {
                            questions_sync = serde_json::json!({ "upserted": up, "auto_closed": closed });
                        }
                    }
                }
            }

            if let Some(ref m_val) = msgs_res {
                let is_ok = m_val.get("ok").and_then(|v| v.as_bool()).unwrap_or(false);
                if is_ok {
                    if let Some(arr) = m_val.get("messages").and_then(|v| v.as_array()) {
                        if let Ok(up) = koux_db::ml_sync_messages(&st.pool, arr).await {
                            messages_sync = up;
                        }
                    }
                }
            }

            remote_info = serde_json::json!({
                "claims": claims_sync,
                "questions": questions_sync,
                "messages_upserted": messages_sync,
            });
        }
    }

    let local_sync = koux_db::chat_sync_ml_local(&st.pool).await?;
    st.cache.invalidate(&[
        crate::cache::CacheTag::ChatUnread,
        crate::cache::CacheTag::MercadoLibre,
    ]);
    emit_chat_event(&st, "ml_synced", None, None);
    Ok(Json(serde_json::json!({
        "ok": true,
        "local_unified": local_sync,
        "remote": remote_info
    })))
}

// ═════════════════════════════════════════════════════════════════════════════
// 2. COMPETENCIA — GET formulario de importación + POST snapshot manual
// ═════════════════════════════════════════════════════════════════════════════

pub async fn ui_competencia_importar_get(State(_st): State<AppState>) -> Result<Html<String>, ApiError> {
    let html = r#"<!DOCTYPE html><html lang="es"><head><meta charset="utf-8"><title>Importar Competencia — Koux</title>
<link rel="stylesheet" href="/static/css/output.css?v=6"></head>
<body class="bg-slate-50 dark:bg-slate-950 text-slate-800 dark:text-slate-100 p-6">
<div class="max-w-2xl mx-auto bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl p-6 shadow-sm">
  <div class="flex items-center justify-between mb-4">
    <h1 class="text-lg font-bold">Importar Lote de Competencia (JSON)</h1>
    <a href="/competencia" class="text-sm text-indigo-600 hover:underline">← Volver al panel</a>
  </div>
  <p class="text-xs text-slate-500 mb-4">Pegá un arreglo JSON de publicaciones o enviá por POST a <code>/competencia/importar</code>.</p>
  <form method="post" action="/competencia/importar" class="space-y-4">
    <div>
      <label class="block text-xs font-semibold mb-1">Nombre del lote</label>
      <input type="text" name="nombre" value="Lote manual" class="w-full px-3 py-2 rounded-xl border border-slate-300 dark:border-slate-700 bg-transparent text-sm">
    </div>
    <div>
      <label class="block text-xs font-semibold mb-1">Payload JSON (array de publicaciones)</label>
      <textarea name="records_json" rows="10" required placeholder='[{"titulo":"Campera cuero...","precio":199900,"url":"https://...","vendedor":"Competidor"}]' class="w-full px-3 py-2 rounded-xl border border-slate-300 dark:border-slate-700 bg-transparent font-mono text-xs"></textarea>
    </div>
    <button type="submit" class="px-5 py-2.5 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white font-bold text-sm">Importar Lote</button>
  </form>
</div></body></html>"#;
    Ok(Html(html.to_string()))
}

#[derive(Deserialize)]
pub struct CompetenciaActualizarForm {
    pub precio: Option<String>,
    pub ventas_texto: Option<String>,
    pub rating: Option<String>,
    pub opiniones: Option<i32>,
}

pub async fn ui_competencia_pub_actualizar_post(
    State(st): State<AppState>,
    Path(pub_id): Path<i64>,
    Form(f): Form<CompetenciaActualizarForm>,
) -> Result<Redirect, ApiError> {
    let price_num: Option<Decimal> = f
        .precio
        .as_deref()
        .and_then(koux_core::parse_ars_decimal);

    if let Some(p) = price_num {
        let old_price: Option<Decimal> = sqlx::query_scalar(
            "SELECT precio_actual FROM competencia_publicacioncompetidor WHERE id = ?",
        )
        .bind(pub_id)
        .fetch_optional(&st.pool)
        .await?;

        sqlx::query(
            "UPDATE competencia_publicacioncompetidor \
             SET precio_actual = ?, precio_anterior = COALESCE(?, precio_anterior), ultima_actualizacion = NOW(6) WHERE id = ?",
        )
        .bind(p)
        .bind(old_price)
        .bind(pub_id)
        .execute(&st.pool)
        .await?;

        sqlx::query(
            "INSERT INTO competencia_historialpublicacioncompetidor \
             (publicacion_id, precio, ventas_texto, ventas_min_est, calificacion_texto, opiniones_count, cuotas_envio, fecha) \
             VALUES (?, ?, ?, 0, ?, ?, '', NOW(6))",
        )
        .bind(pub_id)
        .bind(p)
        .bind(f.ventas_texto.as_deref().unwrap_or(""))
        .bind(f.rating.as_deref().unwrap_or(""))
        .bind(f.opiniones.unwrap_or(0))
        .execute(&st.pool)
        .await
        .ok();
    }
    Ok(Redirect::to("/competencia"))
}

// ═════════════════════════════════════════════════════════════════════════════
// 3. MERCADO LIBRE & WOOCOMMERCE — Prefill, Etiquetas, Pull/Push Live
// ═════════════════════════════════════════════════════════════════════════════

pub async fn ui_ml_order_prefill(
    Path(order_id): Path<String>,
) -> Result<Redirect, ApiError> {
    Ok(Redirect::to(&format!(
        "/ventas/nuevo-pedido?prefill_source=ml&prefill_id={}",
        order_id.trim()
    )))
}

pub async fn ui_woo_order_prefill(
    Path(order_id): Path<String>,
) -> Result<Redirect, ApiError> {
    Ok(Redirect::to(&format!(
        "/ventas/nuevo-pedido?prefill_source=woo&prefill_id={}",
        order_id.trim()
    )))
}

pub async fn ui_ml_etiqueta_get(
    State(st): State<AppState>,
    Path(shipment_id): Path<String>,
) -> Result<Response, ApiError> {
    let (ml_url, ml_key, ml_sec) = koux_db::get_ml_pull_credentials(&st.pool).await?;
    if ml_url.trim().is_empty() || ml_key.trim().is_empty() || ml_sec.trim().is_empty() {
        return Ok((
            StatusCode::BAD_REQUEST,
            Html("<h3>Faltan credenciales ML Pull en Ajustes para descargar etiquetas.</h3>".to_string()),
        )
            .into_response());
    }
    let client = koux_integrations::MlProxyClient::new(ml_url, ml_key, ml_sec)?;
    let res = client.get_shipment_label(&shipment_id).await?;
    if let Some(b64) = res.get("pdf_base64").and_then(|v| v.as_str()) {
        use base64::Engine as _;
        if let Ok(bytes) = base64::engine::general_purpose::STANDARD.decode(b64.trim()) {
            return Ok((
                [
                    (header::CONTENT_TYPE, "application/pdf".to_string()),
                    (
                        header::CONTENT_DISPOSITION,
                        format!("inline; filename=\"etiqueta-ml-{}.pdf\"", shipment_id.trim()),
                    ),
                ],
                bytes,
            )
                .into_response());
        }
    }
    Ok((StatusCode::OK, Json(res)).into_response())
}

pub async fn ui_pedido_etiqueta_ml_get(
    State(st): State<AppState>,
    Path(pedido_id): Path<i64>,
) -> Result<Response, ApiError> {
    let ext_id: Option<String> = sqlx::query_scalar(
        "SELECT external_id FROM ventas_pedidoexternovinculo \
         WHERE pedido_id = ? AND source = 'mercadolibre' ORDER BY id DESC LIMIT 1",
    )
    .bind(pedido_id)
    .fetch_optional(&st.pool)
    .await?;

    let Some(ml_order_id) = ext_id.map(|s| s.trim().to_string()).filter(|s| !s.is_empty()) else {
        return Ok((
            StatusCode::NOT_FOUND,
            Html(format!(
                "<h3>El pedido #{pedido_id} no tiene una orden de Mercado Libre vinculada.</h3>"
            )),
        )
            .into_response());
    };

    let (ml_url, ml_key, ml_sec) = koux_db::get_ml_pull_credentials(&st.pool).await?;
    if ml_url.trim().is_empty() || ml_key.trim().is_empty() || ml_sec.trim().is_empty() {
        return Ok((
            StatusCode::BAD_REQUEST,
            Html("<h3>Faltan credenciales ML Pull en Ajustes para descargar etiquetas.</h3>".to_string()),
        )
            .into_response());
    }

    let client = koux_integrations::MlProxyClient::new(ml_url, ml_key, ml_sec)?;
    let mut shipment_id = String::new();
    if let Ok(ord) = client.get_order(&ml_order_id).await {
        if let Some(sid) = ord
            .pointer("/shipping/id")
            .or_else(|| ord.pointer("/order/shipping/id"))
        {
            if let Some(n) = sid.as_i64() {
                shipment_id = n.to_string();
            } else if let Some(s) = sid.as_str() {
                shipment_id = s.trim().to_string();
            }
        }
    }
    if shipment_id.is_empty() {
        shipment_id = ml_order_id;
    }

    let res = client.get_shipment_label(&shipment_id).await?;
    if let Some(b64) = res.get("pdf_base64").and_then(|v| v.as_str()) {
        use base64::Engine as _;
        if let Ok(bytes) = base64::engine::general_purpose::STANDARD.decode(b64.trim()) {
            return Ok((
                [
                    (header::CONTENT_TYPE, "application/pdf".to_string()),
                    (
                        header::CONTENT_DISPOSITION,
                        format!("inline; filename=\"etiqueta-ml-pedido-{pedido_id}.pdf\""),
                    ),
                ],
                bytes,
            )
                .into_response());
        }
    }
    Ok((StatusCode::OK, Json(res)).into_response())
}

#[derive(Deserialize)]
pub struct PushPreciosForm {
    pub dry_run: Option<String>,
}

pub async fn ui_ml_push_precios_post(
    State(st): State<AppState>,
    Form(f): Form<PushPreciosForm>,
) -> Result<Json<serde_json::Value>, ApiError> {
    let dry_run = f.dry_run.as_deref() == Some("1") || f.dry_run.as_deref() == Some("true");
    let rep = koux_db::ml_publicaciones_y_precios(&st.pool, 500).await?;
    let items: Vec<serde_json::Value> = rep
        .vinculos
        .iter()
        .map(|v| {
            let mut obj = serde_json::json!({
                "ml_item_id": v.ml_item_id,
                "price": v.precio_ml_calculado_ars.to_string(),
            });
            if !v.ml_variation_id.trim().is_empty() {
                obj["ml_variation_id"] = serde_json::Value::String(v.ml_variation_id.clone());
            }
            obj
        })
        .collect();

    if dry_run || items.is_empty() {
        return Ok(Json(serde_json::json!({
            "ok": true,
            "dry_run": true,
            "total_items": items.len(),
            "items": items.into_iter().take(25).collect::<Vec<_>>(),
        })));
    }

    let (ml_url, ml_key, ml_sec) = koux_db::get_ml_pull_credentials(&st.pool).await?;
    let client = koux_integrations::MlProxyClient::new(ml_url, ml_key, ml_sec)?;
    let res = client.bulk_update_prices(&items).await?;
    Ok(Json(serde_json::json!({
        "ok": true,
        "dry_run": false,
        "enviados": items.len(),
        "respuesta": res,
    })))
}

pub async fn ui_woo_push_precios_post(
    State(st): State<AppState>,
    Form(f): Form<PushPreciosForm>,
) -> Result<Json<serde_json::Value>, ApiError> {
    let dry_run = f.dry_run.as_deref() == Some("1") || f.dry_run.as_deref() == Some("true");
    let rows = sqlx::query(
        "SELECT id, nombre, color, talle, precio_lista, COALESCE(woocommerce_product_id, '') AS woo_id, \
         COALESCE(woocommerce_sku, '') AS woo_sku \
         FROM produccion_modelo \
         WHERE is_deleted = 0 AND (COALESCE(woocommerce_product_id, '') <> '' OR COALESCE(woocommerce_sku, '') <> '')",
    )
    .fetch_all(&st.pool)
    .await?;

    let items: Vec<serde_json::Value> = rows
        .into_iter()
        .map(|r| {
            let pid: String = r.get("woo_id");
            let sku: String = r.get("woo_sku");
            let p: Decimal = r.get("precio_lista");
            serde_json::json!({
                "product_id": pid,
                "sku": sku,
                "regular_price": p.round_dp(2).to_string(),
            })
        })
        .collect();

    if dry_run || items.is_empty() {
        return Ok(Json(serde_json::json!({
            "ok": true,
            "dry_run": true,
            "total_items": items.len(),
            "items": items.into_iter().take(25).collect::<Vec<_>>(),
        })));
    }

    let (push_url, api_key, api_secret) = koux_db::get_prontera_credentials(&st.pool).await?;
    let res = koux_integrations::WooClient::push_prices_hmac(&push_url, &api_key, &api_secret, &items).await?;
    Ok(Json(serde_json::json!({
        "ok": true,
        "dry_run": false,
        "enviados": items.len(),
        "respuesta": res,
    })))
}

#[derive(Deserialize)]
pub struct PullQuery {
    pub page: Option<usize>,
}

pub async fn ui_woo_pull_live_post(
    State(st): State<AppState>,
    Query(q): Query<PullQuery>,
) -> Result<Html<String>, ApiError> {
    let (base_url, ck, cs) = koux_db::get_woo_credentials(&st.pool).await?;
    if base_url.trim().is_empty() || ck.trim().is_empty() || cs.trim().is_empty() {
        return Ok(Html("<div class=\"p-3 rounded-lg bg-amber-50 text-amber-800 text-xs font-semibold\">Faltan credenciales WooCommerce (woo_base_url / ck / cs) en Ajustes.</div>".to_string()));
    }
    let client = koux_integrations::WooClient::new(base_url, ck, cs)?;
    match client.list_orders(q.page.unwrap_or(1), 20, None, None).await {
        Ok((orders, total_pages)) => Ok(Html(format!(
            "<div class=\"p-3 rounded-lg bg-emerald-50 text-emerald-800 text-xs font-semibold\">WooCommerce conectado OK: {} pedidos en página (de {} páginas totales).</div>",
            orders.len(),
            total_pages
        ))),
        Err(e) => Ok(Html(format!(
            "<div class=\"p-3 rounded-lg bg-rose-50 text-rose-800 text-xs font-semibold\">Error WooCommerce: {}</div>",
            e
        ))),
    }
}
