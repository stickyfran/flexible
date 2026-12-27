use axum::{
    extract::{Path, State},
    response::{
        sse::{Event, KeepAlive, Sse},
        Redirect,
    },
    Form, Json,
};
use serde::{Deserialize, Serialize};
use sqlx::Row;
use std::convert::Infallible;
use std::time::Duration;
use tokio_stream::Stream;

use crate::{cache::CacheTag, ApiError, AppState};

#[derive(Debug, Clone, Serialize)]
pub struct ChatSseEvent {
    pub kind: String,
    pub conversacion_id: Option<i64>,
    pub mensaje_id: Option<i64>,
}

pub fn emit_chat_event(st: &AppState, kind: &str, conv_id: Option<i64>, msg_id: Option<i64>) {
    st.cache.invalidate(&[CacheTag::ChatUnread]);
    let _ = st.chat_tx.send(ChatSseEvent {
        kind: kind.to_string(),
        conversacion_id: conv_id,
        mensaje_id: msg_id,
    });
}

async fn load_badges_payload(st: &AppState) -> (String, String) {
    let chat_html = st
        .cache
        .get_or_load_string("ui:chat:unread_badge:v2", &[CacheTag::ChatUnread], || async {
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
            Ok::<_, anyhow::Error>(parts.join(" "))
        })
        .await
        .unwrap_or_default();

    let notif_html = st
        .cache
        .get_or_load_string("ui:notif:badge", &[CacheTag::Notificaciones], || async {
            let no_leidas: i64 =
                sqlx::query_scalar("SELECT COUNT(*) FROM notificaciones_notificacion WHERE leida = 0")
                    .fetch_one(&st.pool)
                    .await
                    .unwrap_or(0);
            if no_leidas > 0 {
                Ok::<_, anyhow::Error>(format!(
                    "<span class=\"ml-1 px-1.5 py-0.5 rounded-full bg-amber-500 text-white text-[10px] font-bold\">{no_leidas}</span>"
                ))
            } else {
                Ok(String::new())
            }
        })
        .await
        .unwrap_or_default();

    (chat_html, notif_html)
}

/// Stream SSE en tiempo real para la bandeja de chat, burbujas flotantes y badges globales.
pub fn detect_chat_media(
    tipo: &str,
    media_url: &str,
    raw_payload: &str,
) -> (Option<String>, Option<String>, Option<String>, Option<String>) {
    let mut kind: Option<String> = None;
    let mut media_id: Option<String> = None;
    let mut direct_url: Option<String> = None;
    let mut mime: Option<String> = None;

    let t_low = tipo.trim().to_ascii_lowercase();
    let mu = media_url.trim();
    if !mu.is_empty() {
        if mu.starts_with("http://") || mu.starts_with("https://") {
            direct_url = Some(mu.to_string());
        } else if mu.chars().all(|c| c.is_ascii_digit()) {
            media_id = Some(mu.to_string());
        }
    }

    if !raw_payload.trim().is_empty() {
        if let Ok(val) = serde_json::from_str::<serde_json::Value>(raw_payload) {
            if let Some(rt) = val.get("type").and_then(|v| v.as_str()) {
                let rt_low = rt.trim().to_ascii_lowercase();
                if matches!(rt_low.as_str(), "image" | "audio" | "voice" | "video" | "sticker" | "document") {
                    kind = Some(if rt_low == "voice" { "audio".to_string() } else { rt_low });
                }
            }
            for key in ["image", "audio", "voice", "video", "sticker", "document"] {
                if let Some(obj) = val.get(key).and_then(|v| v.as_object()) {
                    if kind.is_none() {
                        kind = Some(if key == "voice" { "audio".to_string() } else { key.to_string() });
                    }
                    if media_id.is_none() {
                        if let Some(id_s) = obj.get("id").and_then(|v| v.as_str()).map(str::trim).filter(|s| !s.is_empty()) {
                            media_id = Some(id_s.to_string());
                        }
                    }
                    if direct_url.is_none() {
                        if let Some(u_s) = obj.get("url").and_then(|v| v.as_str()).map(str::trim).filter(|s| !s.is_empty()) {
                            direct_url = Some(u_s.to_string());
                        }
                    }
                    if mime.is_none() {
                        if let Some(m_s) = obj.get("mime_type").and_then(|v| v.as_str()).map(str::trim).filter(|s| !s.is_empty()) {
                            mime = Some(m_s.split(';').next().unwrap_or(m_s).trim().to_string());
                        }
                    }
                    break;
                }
            }
        }
    }

    if kind.is_none() {
        kind = match t_low.as_str() {
            "image" | "imagen" => Some("image".to_string()),
            "audio" | "voice" | "ptt" => Some("audio".to_string()),
            "video" => Some("video".to_string()),
            "sticker" => Some("sticker".to_string()),
            "document" | "documento" => Some("document".to_string()),
            _ if media_id.is_some() || direct_url.is_some() => Some("image".to_string()),
            _ => None,
        };
    }

    (kind, media_id, direct_url, mime)
}

pub async fn api_chat_media_get(
    State(st): State<AppState>,
    Path(msg_id): Path<i64>,
) -> axum::response::Response {
    use axum::http::{header, StatusCode};
    use axum::response::IntoResponse;

    let cache_dir = std::path::PathBuf::from("media/chat_cache");
    let data_path = cache_dir.join(format!("{msg_id}.bin"));
    let mime_path = cache_dir.join(format!("{msg_id}.mime"));

    if let (Ok(bytes), Ok(ct)) = (std::fs::read(&data_path), std::fs::read_to_string(&mime_path)) {
        let ct = ct.trim();
        let ct = if ct.is_empty() { "application/octet-stream" } else { ct };
        return (
            StatusCode::OK,
            [
                (header::CONTENT_TYPE, ct.to_string()),
                (header::CACHE_CONTROL, "private, max-age=86400".to_string()),
            ],
            bytes,
        )
            .into_response();
    }

    let row = match sqlx::query(
        "SELECT COALESCE(tipo, '') AS tipo, COALESCE(media_url, '') AS media_url, \
                COALESCE(raw_payload, '') AS raw_payload \
         FROM chat_center_mensajechat WHERE id = ? LIMIT 1",
    )
    .bind(msg_id)
    .fetch_optional(&st.pool)
    .await
    {
        Ok(Some(r)) => r,
        _ => return (StatusCode::NOT_FOUND, "Mensaje no encontrado").into_response(),
    };

    let tipo: String = row.try_get("tipo").unwrap_or_default();
    let media_url: String = row.try_get("media_url").unwrap_or_default();
    let raw_payload: String = row.try_get("raw_payload").unwrap_or_default();
    let (kind, media_id, direct_url, mime_hint) = detect_chat_media(&tipo, &media_url, &raw_payload);
    if media_id.is_none() && direct_url.is_none() {
        return (StatusCode::NOT_FOUND, "Sin adjunto multimedia").into_response();
    }

    let token: String = sqlx::query_scalar(
        "SELECT COALESCE(access_token, '') FROM chat_center_configuracionmeta ORDER BY id ASC LIMIT 1",
    )
    .fetch_optional(&st.pool)
    .await
    .ok()
    .flatten()
    .unwrap_or_default();

    let fetched = koux_integrations::download_meta_media(
        &token,
        media_id.as_deref(),
        direct_url.as_deref(),
        mime_hint.as_deref(),
        kind.as_deref(),
    )
    .await;

    let Some((bytes, ct)) = fetched else {
        return (StatusCode::NOT_FOUND, "Media no disponible o expirada en Meta").into_response();
    };

    if bytes.is_empty() {
        return (StatusCode::NOT_FOUND, "Media vacía").into_response();
    }

    let _ = std::fs::create_dir_all(&cache_dir);
    let _ = std::fs::write(&data_path, &bytes);
    let _ = std::fs::write(&mime_path, &ct);

    (
        StatusCode::OK,
        [
            (header::CONTENT_TYPE, ct),
            (header::CACHE_CONTROL, "private, max-age=86400".to_string()),
        ],
        bytes,
    )
        .into_response()
}

pub async fn api_chat_stream(
    State(st): State<AppState>,
) -> Sse<impl Stream<Item = Result<Event, Infallible>>> {
    let mut rx = st.chat_tx.subscribe();
    let mut ep_rx = st.cache.subscribe_epochs();
    let (tx, out_rx) = tokio::sync::mpsc::channel::<Result<Event, Infallible>>(32);
    let st_bg = st.clone();

    tokio::spawn(async move {
        let init_epochs = serde_json::json!({
            "full": true,
            "epochs": st_bg.cache.all_epochs_map(),
        })
        .to_string();
        if tx
            .send(Ok(Event::default().event("cache_epochs").data(init_epochs)))
            .await
            .is_err()
        {
            return;
        }

        let (mut last_chat, mut last_notif) = load_badges_payload(&st_bg).await;
        let init_data = serde_json::json!({
            "chat_html": last_chat,
            "notif_html": last_notif,
        })
        .to_string();
        if tx
            .send(Ok(Event::default().event("badges").data(init_data)))
            .await
            .is_err()
        {
            return;
        }

        let mut tick = tokio::time::interval(Duration::from_secs(45));
        tick.tick().await;

        loop {
            tokio::select! {
                ep_res = ep_rx.recv() => {
                    match ep_res {
                        Ok(changed) => {
                            let mut map = serde_json::Map::with_capacity(changed.len());
                            for (tag, ep) in changed {
                                map.insert(tag.as_str().to_string(), serde_json::Value::from(ep));
                            }
                            let ep_data = serde_json::json!({
                                "full": false,
                                "epochs": map,
                            })
                            .to_string();
                            if tx.send(Ok(Event::default().event("cache_epochs").data(ep_data))).await.is_err() {
                                break;
                            }
                        }
                        Err(tokio::sync::broadcast::error::RecvError::Lagged(_)) => {
                            let full_data = serde_json::json!({
                                "full": true,
                                "epochs": st_bg.cache.all_epochs_map(),
                            })
                            .to_string();
                            if tx.send(Ok(Event::default().event("cache_epochs").data(full_data))).await.is_err() {
                                break;
                            }
                        }
                        Err(tokio::sync::broadcast::error::RecvError::Closed) => break,
                    }
                }
                res = rx.recv() => {
                    match res {
                        Ok(ev) => {
                            let payload = serde_json::to_string(&ev).unwrap_or_else(|_| "{}".to_string());
                            if tx.send(Ok(Event::default().event("chat").data(payload))).await.is_err() {
                                break;
                            }
                            let (c_html, n_html) = load_badges_payload(&st_bg).await;
                            if c_html != last_chat || n_html != last_notif {
                                last_chat = c_html;
                                last_notif = n_html;
                                let b_data = serde_json::json!({
                                    "chat_html": last_chat,
                                    "notif_html": last_notif,
                                }).to_string();
                                if tx.send(Ok(Event::default().event("badges").data(b_data))).await.is_err() {
                                    break;
                                }
                            }
                        }
                        Err(tokio::sync::broadcast::error::RecvError::Lagged(_)) => continue,
                        Err(tokio::sync::broadcast::error::RecvError::Closed) => break,
                    }
                }
                _ = tick.tick() => {
                    let (c_html, n_html) = load_badges_payload(&st_bg).await;
                    if c_html != last_chat || n_html != last_notif {
                        last_chat = c_html;
                        last_notif = n_html;
                        let b_data = serde_json::json!({
                            "chat_html": last_chat,
                            "notif_html": last_notif,
                        }).to_string();
                        if tx.send(Ok(Event::default().event("badges").data(b_data))).await.is_err() {
                            break;
                        }
                    }
                }
            }
        }
    });

    let stream = tokio_stream::wrappers::ReceiverStream::new(out_rx);
    Sse::new(stream).keep_alive(
        KeepAlive::new()
            .interval(Duration::from_secs(15))
            .text("ping"),
    )
}

/// Estado liviano y cacheado (por epochs `Configuracion` + `ChatUnread`) para el widget flotante global.
pub async fn api_chat_widget_state(
    State(st): State<AppState>,
) -> Result<Json<serde_json::Value>, ApiError> {
    let val = st
        .cache
        .get_or_load_json(
            "chat:widget_state",
            &[CacheTag::Configuracion, CacheTag::ChatUnread],
            || async {
                let prefs = koux_db::get_ui_floating_prefs(&st.pool)
                    .await
                    .unwrap_or_default();
                let enabled = prefs.chat_bubbles_desktop || prefs.chat_bubbles_mobile;
                let unread_total: i64 = sqlx::query_scalar(
                    "SELECT COUNT(*) FROM chat_center_conversacionchat WHERE no_leido = 1",
                )
                .fetch_one(&st.pool)
                .await
                .unwrap_or(0);

                let prioritize_ml = koux_db::get_chat_prioritize_ml(&st.pool)
                    .await
                    .unwrap_or(true);
                let order_sql = if prioritize_ml {
                    "ORDER BY (CASE WHEN LOWER(canal) IN ('ml_pregunta','ml_orden','ml_reclamo') THEN 0 ELSE 1 END) ASC, no_leido DESC, fecha_ultimo_mensaje DESC LIMIT 6"
                } else {
                    "ORDER BY no_leido DESC, fecha_ultimo_mensaje DESC LIMIT 6"
                };
                let query_sql = format!(
                    "SELECT id, canal, COALESCE(nombre_contacto, identificador_externo) AS nombre, \
                            no_leido, cantidad_no_leidos, COALESCE(ultimo_mensaje_texto, '') AS ultimo, \
                            auto_reply_enabled \
                     FROM chat_center_conversacionchat \
                     WHERE estado <> 'cerrado' AND estado <> 'cerrada' {order_sql}"
                );
                let rows = sqlx::query(&query_sql)
                    .fetch_all(&st.pool)
                    .await
                    .unwrap_or_default();

                let recent: Vec<serde_json::Value> = rows
                    .into_iter()
                    .map(|r| {
                        let nom: String = r.get("nombre");
                        let initials: String = nom
                            .split_whitespace()
                            .filter_map(|w| w.chars().next())
                            .take(2)
                            .collect::<String>()
                            .to_uppercase();
                        serde_json::json!({
                            "id": r.get::<i64, _>("id"),
                            "canal": r.get::<String, _>("canal"),
                            "nombre": nom,
                            "initials": if initials.is_empty() { "CH".to_string() } else { initials },
                            "no_leido": r.get::<i8, _>("no_leido") != 0,
                            "cantidad_no_leidos": r.get::<u32, _>("cantidad_no_leidos"),
                            "ultimo": r.get::<String, _>("ultimo"),
                            "auto_reply_enabled": r.get::<i8, _>("auto_reply_enabled") != 0,
                        })
                    })
                    .collect();

                Ok::<_, anyhow::Error>(serde_json::json!({
                    "ok": true,
                    "enabled": enabled,
                    "enabled_desktop": prefs.chat_bubbles_desktop,
                    "enabled_mobile": prefs.chat_bubbles_mobile,
                    "fab_nueva_venta_mobile": prefs.fab_nueva_venta_mobile,
                    "unread_total": unread_total,
                    "recent": recent,
                }))
            },
        )
        .await?;
    Ok(Json(val))
}

#[derive(Deserialize)]
pub struct ChatBubblesForm {
    pub chat_bubbles_enabled: Option<String>,
    pub chat_bubbles_desktop: Option<String>,
    pub chat_bubbles_mobile: Option<String>,
    pub fab_nueva_venta_mobile: Option<String>,
    pub split_mode: Option<String>,
}

pub async fn ui_admin_ajustes_chat_bubbles_post(
    State(st): State<AppState>,
    Form(f): Form<ChatBubblesForm>,
) -> Result<Redirect, ApiError> {
    let (desk, mob, fab_mob) = if f.split_mode.is_some() {
        (
            f.chat_bubbles_desktop.is_some(),
            f.chat_bubbles_mobile.is_some(),
            f.fab_nueva_venta_mobile.is_some(),
        )
    } else {
        let on = f.chat_bubbles_enabled.is_some();
        (on, on, true)
    };
    koux_db::set_ui_floating_prefs(&st.pool, desk, mob, fab_mob).await?;
    st.cache.invalidate(&[CacheTag::Configuracion]);
    emit_chat_event(&st, "widget_config_changed", None, None);
    Ok(Redirect::to("/admin/ajustes"))
}

pub async fn api_chat_toggle_auto_reply_post(
    State(st): State<AppState>,
    Path(conv_id): Path<i64>,
) -> Result<Json<serde_json::Value>, ApiError> {
    let cur: i8 = sqlx::query_scalar(
        "SELECT auto_reply_enabled FROM chat_center_conversacionchat WHERE id = ?",
    )
    .bind(conv_id)
    .fetch_optional(&st.pool)
    .await?
    .ok_or_else(|| ApiError(anyhow::anyhow!("Conversación #{conv_id} no encontrada")))?;
    let next = if cur != 0 { 0i8 } else { 1i8 };
    sqlx::query(
        "UPDATE chat_center_conversacionchat SET auto_reply_enabled = ?, actualizado_en = NOW(6) WHERE id = ?",
    )
    .bind(next)
    .bind(conv_id)
    .execute(&st.pool)
    .await?;
    emit_chat_event(&st, "conv_updated", Some(conv_id), None);
    Ok(Json(serde_json::json!({
        "ok": true,
        "auto_reply_enabled": next != 0
    })))
}

#[derive(Deserialize)]
pub struct MarcarVistoQuery {
    pub toggle: Option<String>,
}

/// Marca manualmente una conversación como vista/leída (o alterna si `?toggle=1`),
/// invalida `CacheTag::ChatUnread` y emite evento SSE.
pub async fn api_chat_marcar_visto_post(
    State(st): State<AppState>,
    Path(conv_id): Path<i64>,
    axum::extract::Query(q): axum::extract::Query<MarcarVistoQuery>,
) -> Result<Json<serde_json::Value>, ApiError> {
    let cur: i64 = sqlx::query_scalar(
        "SELECT CAST(no_leido AS SIGNED) FROM chat_center_conversacionchat WHERE id = ?",
    )
    .bind(conv_id)
    .fetch_optional(&st.pool)
    .await?
    .ok_or_else(|| ApiError(anyhow::anyhow!("Conversación #{conv_id} no encontrada")))?;

    let want_toggle = q.toggle.as_deref() == Some("1");
    let next_unread: i8 = if want_toggle && cur == 0 { 1 } else { 0 };
    let next_count: u32 = if next_unread == 1 { 1 } else { 0 };

    sqlx::query(
        "UPDATE chat_center_conversacionchat \
         SET no_leido = ?, cantidad_no_leidos = ?, actualizado_en = NOW(6) \
         WHERE id = ?",
    )
    .bind(next_unread)
    .bind(next_count)
    .bind(conv_id)
    .execute(&st.pool)
    .await?;

    emit_chat_event(&st, "unread_changed", Some(conv_id), None);
    Ok(Json(serde_json::json!({
        "ok": true,
        "id": conv_id,
        "no_leido": next_unread != 0
    })))
}

#[derive(Deserialize)]
pub struct ChatPrioritizeMlJson {
    pub enabled: bool,
}

/// Toggle rápido desde /chat para priorizar Mercado Libre arriba siempre.
pub async fn api_chat_prioritize_ml_post(
    State(st): State<AppState>,
    Json(body): Json<ChatPrioritizeMlJson>,
) -> Result<Json<serde_json::Value>, ApiError> {
    let val = koux_db::set_chat_prioritize_ml(&st.pool, body.enabled).await?;
    st.cache.invalidate(&[CacheTag::Configuracion, CacheTag::ChatUnread]);
    emit_chat_event(&st, "config_changed", None, None);
    Ok(Json(serde_json::json!({
        "ok": true,
        "chat_prioritize_ml": val
    })))
}

#[derive(Deserialize)]
pub struct ChatPrioritizeMlForm {
    pub chat_prioritize_ml: Option<String>,
}

/// Guardado desde /admin/ajustes para priorizar Mercado Libre arriba en el Chat Center.
pub async fn ui_admin_ajustes_chat_prioritize_ml_post(
    State(st): State<AppState>,
    Form(f): Form<ChatPrioritizeMlForm>,
) -> Result<Redirect, ApiError> {
    let enabled = f.chat_prioritize_ml.is_some();
    koux_db::set_chat_prioritize_ml(&st.pool, enabled).await?;
    st.cache.invalidate(&[CacheTag::Configuracion, CacheTag::ChatUnread]);
    emit_chat_event(&st, "config_changed", None, None);
    Ok(Redirect::to("/admin/ajustes"))
}

/// Consulta mensajes reales de un reclamo contra el proxy de Mercado Libre (`ml_pull_url`)
/// y los guarda en `chat_center_mensajechat` sin duplicar.
pub async fn sync_ml_claim_messages_live(st: &AppState, conv_id: i64, ml_claim_id: &str) -> usize {
    if ml_claim_id.trim().is_empty() {
        return 0;
    }
    let Ok((url, key, secret)) = koux_db::get_ml_pull_credentials(&st.pool).await else {
        return 0;
    };
    if url.trim().is_empty() || key.trim().is_empty() || secret.trim().is_empty() {
        return 0;
    }
    let Ok(client) = koux_integrations::MlProxyClient::new(&url, &key, &secret) else {
        return 0;
    };
    let Ok(json) = client.pull_claim_messages(ml_claim_id).await else {
        return 0;
    };
    let arr = json
        .get("messages")
        .or_else(|| json.get("data"))
        .and_then(|v| v.as_array())
        .or_else(|| json.as_array());
    let Some(items) = arr else {
        return 0;
    };

    let mut inputs = Vec::with_capacity(items.len());
    for (idx, it) in items.iter().enumerate() {
        let text = it
            .get("message")
            .or_else(|| it.get("text"))
            .or_else(|| it.get("message_text"))
            .and_then(|v| v.as_str())
            .unwrap_or("")
            .trim()
            .to_string();
        if text.is_empty() {
            continue;
        }
        let ext_id = it
            .get("id")
            .or_else(|| it.get("hash"))
            .and_then(|v| v.as_str().map(String::from).or_else(|| v.as_i64().map(|n| n.to_string())))
            .unwrap_or_else(|| format!("{idx}"));
        let role = it
            .get("sender_role")
            .or_else(|| it.get("from_role"))
            .and_then(|v| v.as_str())
            .unwrap_or("complainant")
            .to_string();
        let sender_name = it
            .get("sender_name")
            .and_then(|v| v.as_str())
            .unwrap_or("")
            .to_string();
        let date_utc = it
            .get("date_created")
            .or_else(|| it.get("date"))
            .and_then(|v| v.as_str())
            .and_then(|s| chrono::DateTime::parse_from_rfc3339(s).ok())
            .map(|d| d.naive_utc());

        inputs.push(koux_db::MlClaimMessageInput {
            external_id: ext_id,
            sender_role: role,
            sender_name,
            text,
            date_utc,
            raw_json: it.to_string(),
        });
    }

    let inserted = koux_db::chat_ingest_claim_messages(&st.pool, conv_id, ml_claim_id, &inputs)
        .await
        .unwrap_or(0);
    if inserted > 0 {
        st.cache.invalidate(&[CacheTag::ChatUnread]);
    }
    inserted
}

/// Backfill bajo demanda de conversaciones ML (reclamos):
/// 1) Vincula `pedido_id`, `cliente_id`, `ml_item_id` y `nombre_contacto` real cuando existe vínculo local.
/// 2) Trae mensajes reales de cada reclamo vía `sync_ml_claim_messages_live`.
pub async fn api_chat_backfill_ml_post(
    State(st): State<AppState>,
) -> Result<Json<serde_json::Value>, ApiError> {
    use sqlx::Row;

    // 1. Auto-vincular pedido_id/cliente_id/ml_item_id en reclamos desde ventas_pedidoexternovinculo y ventas_mlpendingitem
    let linked_orders = sqlx::query(
        "UPDATE chat_center_conversacionchat c \
         JOIN ventas_pedidoexternovinculo vx ON vx.external_id = c.ml_order_id \
         JOIN ventas_pedido p ON p.id = vx.pedido_id \
         SET c.pedido_id = COALESCE(c.pedido_id, p.id), \
             c.cliente_id = COALESCE(c.cliente_id, p.cliente_id) \
         WHERE c.ml_order_id != '' AND (c.pedido_id IS NULL OR c.cliente_id IS NULL)",
    )
    .execute(&st.pool)
    .await
    .map(|r| r.rows_affected())
    .unwrap_or(0);

    let linked_items = sqlx::query(
        "UPDATE chat_center_conversacionchat c \
         JOIN (SELECT ml_order_id, MAX(ml_item_id) AS ml_item_id FROM ventas_mlpendingitem WHERE ml_order_id != '' AND ml_item_id != '' GROUP BY ml_order_id) pi \
           ON pi.ml_order_id = c.ml_order_id \
         SET c.ml_item_id = pi.ml_item_id \
         WHERE c.ml_order_id != '' AND (c.ml_item_id IS NULL OR c.ml_item_id = '')",
    )
    .execute(&st.pool)
    .await
    .map(|r| r.rows_affected())
    .unwrap_or(0);

    // 2. Traer datos reales de comprador/publicación y mensajes de reclamos ML
    let ml_client = match koux_db::get_ml_pull_credentials(&st.pool).await {
        Ok((url, key, secret)) if !url.trim().is_empty() && !key.trim().is_empty() && !secret.trim().is_empty() => {
            koux_integrations::MlProxyClient::new(&url, &key, &secret).ok()
        }
        _ => None,
    };

    let claim_rows = sqlx::query(
        "SELECT id, COALESCE(NULLIF(ml_claim_id, ''), identificador_externo) AS cid, \
                COALESCE(ml_order_id, '') AS oid, COALESCE(nombre_contacto, '') AS nc \
         FROM chat_center_conversacionchat \
         WHERE LOWER(canal) = 'ml_reclamo' \
         ORDER BY fecha_ultimo_mensaje DESC LIMIT 50",
    )
    .fetch_all(&st.pool)
    .await
    .unwrap_or_default();

    let mut total_msgs = 0usize;
    let mut claims_scanned = 0usize;
    let mut buyers_enriched = 0usize;
    for r in claim_rows {
        let conv_id: i64 = r.get("id");
        let cid: String = r.try_get("cid").unwrap_or_default();
        let oid: String = r.try_get("oid").unwrap_or_default();
        let nc: String = r.try_get("nc").unwrap_or_default();

        // Enriquecer nombre/apellido, @nickname e item_id desde la orden ML
        if !oid.is_empty() {
            if let Some(client) = ml_client.as_ref() {
                if let Ok(ord_json) = client.get_order(&oid).await {
                    let ord = ord_json.get("order").unwrap_or(&ord_json);
                    let buyer = ord.get("buyer").unwrap_or(&serde_json::Value::Null);
                    let first = buyer.get("first_name").and_then(|v| v.as_str()).unwrap_or("").trim();
                    let last = buyer.get("last_name").and_then(|v| v.as_str()).unwrap_or("").trim();
                    let nick = buyer.get("nickname").and_then(|v| v.as_str()).unwrap_or("").trim();
                    let full_name = format!("{first} {last}").trim().to_string();
                    let new_name = if !full_name.is_empty() {
                        full_name
                    } else if !nick.is_empty() {
                        nick.to_string()
                    } else {
                        String::new()
                    };
                    let item_id = ord
                        .get("order_items")
                        .and_then(|v| v.as_array())
                        .and_then(|a| a.first())
                        .and_then(|oi| oi.get("item"))
                        .and_then(|it| it.get("id"))
                        .and_then(|v| v.as_str())
                        .unwrap_or("")
                        .trim()
                        .to_string();

                    if !new_name.is_empty() || !nick.is_empty() || !item_id.is_empty() {
                        let name_upd = if nc.starts_with("Reclamo ML") || nc.is_empty() { &new_name } else { &nc };
                        let _ = sqlx::query(
                            "UPDATE chat_center_conversacionchat \
                             SET nombre_contacto = COALESCE(NULLIF(?, ''), nombre_contacto), \
                                 contacto_identificador = COALESCE(NULLIF(?, ''), contacto_identificador), \
                                 ml_item_id = COALESCE(NULLIF(?, ''), ml_item_id) \
                             WHERE id = ?",
                        )
                        .bind(name_upd)
                        .bind(nick)
                        .bind(&item_id)
                        .bind(conv_id)
                        .execute(&st.pool)
                        .await;
                        buyers_enriched += 1;
                    }
                }
            }
        }

        if cid.is_empty() {
            continue;
        }
        claims_scanned += 1;
        total_msgs += sync_ml_claim_messages_live(&st, conv_id, &cid).await;
    }

    st.cache.invalidate(&[CacheTag::ChatUnread, CacheTag::MercadoLibre]);
    Ok(Json(serde_json::json!({
        "ok": true,
        "linked_orders": linked_orders,
        "linked_items": linked_items,
        "buyers_enriched": buyers_enriched,
        "claims_scanned": claims_scanned,
        "messages_inserted": total_msgs,
    })))
}

pub async fn api_chat_sugerir_respuesta_post(
    State(st): State<AppState>,
    Path(conv_id): Path<i64>,
) -> Result<Json<serde_json::Value>, ApiError> {
    let sug = koux_db::chat_sugerir_respuesta(&st.pool, conv_id).await?;
    Ok(Json(serde_json::json!({
        "ok": true,
        "suggestion": sug
    })))
}

pub async fn api_chat_autoreply_rules_get(
    State(st): State<AppState>,
) -> Result<Json<serde_json::Value>, ApiError> {
    let rules = koux_db::chat_list_autoreply_rules(&st.pool).await?;
    Ok(Json(serde_json::json!({ "ok": true, "rules": rules })))
}

#[derive(Deserialize)]
pub struct AutoReplyRulePayload {
    pub nombre: String,
    pub canal: Option<String>,
    pub keywords_csv: Option<String>,
    pub solo_fuera_horario: Option<bool>,
    pub hora_inicio: Option<String>,
    pub hora_fin: Option<String>,
    pub modo: Option<String>,
    pub respuesta_template: String,
}

pub async fn api_chat_autoreply_rules_post(
    State(st): State<AppState>,
    Json(p): Json<AutoReplyRulePayload>,
) -> Result<Json<serde_json::Value>, ApiError> {
    let res = sqlx::query(
        "INSERT INTO chat_center_autoreplyrule \
         (nombre, canal, keywords_csv, solo_fuera_horario, hora_inicio, hora_fin, modo, respuesta_template, activo, creado_en) \
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, NOW(6))",
    )
    .bind(p.nombre.trim())
    .bind(p.canal.as_deref().unwrap_or("todos").trim())
    .bind(p.keywords_csv.as_deref().unwrap_or("").trim())
    .bind(if p.solo_fuera_horario.unwrap_or(false) { 1i8 } else { 0i8 })
    .bind(p.hora_inicio.as_deref().unwrap_or("09:00").trim())
    .bind(p.hora_fin.as_deref().unwrap_or("19:00").trim())
    .bind(if p.modo.as_deref() == Some("auto") { "auto" } else { "suggest" })
    .bind(p.respuesta_template.trim())
    .execute(&st.pool)
    .await?;
    Ok(Json(serde_json::json!({ "ok": true, "id": res.last_insert_id() })))
}

pub async fn api_cache_stats_get(State(st): State<AppState>) -> Json<crate::cache::CacheStats> {
    Json(st.cache.stats())
}

pub async fn api_cache_invalidate_all_post(
    State(st): State<AppState>,
) -> Json<serde_json::Value> {
    st.cache.invalidate_all();
    Json(serde_json::json!({ "ok": true, "stats": st.cache.stats() }))
}

// ─── Home Configurable (Ajustes + Redirects) ──────────────────────────────────

pub async fn resolve_home_default_url(st: &AppState) -> String {
    st.cache
        .get_or_load_string("config:home_default_url", &[CacheTag::Configuracion], || async {
            let url = koux_db::get_home_default_url(&st.pool)
                .await
                .unwrap_or_else(|_| "/ventas".to_string());
            Ok::<_, anyhow::Error>(url)
        })
        .await
        .unwrap_or_else(|_| "/ventas".to_string())
}

pub async fn ui_home_redirect(State(st): State<AppState>) -> Redirect {
    let target = resolve_home_default_url(&st).await;
    Redirect::to(&target)
}

#[derive(Deserialize)]
pub struct HomeDefaultForm {
    pub home_default_url: String,
}

pub async fn ui_admin_ajustes_home_default_post(
    State(st): State<AppState>,
    Form(f): Form<HomeDefaultForm>,
) -> Result<Redirect, ApiError> {
    koux_db::set_home_default_url(&st.pool, &f.home_default_url).await?;
    st.cache.invalidate(&[CacheTag::Configuracion]);
    Ok(Redirect::to("/admin/ajustes"))
}

// ─── Header Badges: Acciones Pendientes ML & WooCommerce (Cacheado Reactivo) ─

pub async fn api_header_integrations_pending(
    State(st): State<AppState>,
) -> Result<Json<serde_json::Value>, ApiError> {
    let val = st
        .cache
        .get_or_load_json(
            "header:integrations_pending",
            &[CacheTag::Pedidos, CacheTag::Ventas, CacheTag::ChatUnread],
            || async {
                let ml_to_ship: i64 = sqlx::query_scalar(
                    "SELECT COUNT(*) FROM ventas_pedido p \
                     JOIN ventas_canalventa c ON c.id = p.canal_id \
                     WHERE p.is_deleted = 0 AND LOWER(c.nombre) LIKE '%mercadolibre%' \
                       AND p.estado_envio = 'ENVIAR'",
                )
                .fetch_one(&st.pool)
                .await
                .unwrap_or(0);

                let ml_questions: i64 = sqlx::query_scalar(
                    "SELECT COUNT(*) FROM ventas_mlquestion WHERE LOWER(status) = 'unanswered'",
                )
                .fetch_one(&st.pool)
                .await
                .unwrap_or(0);

                let ml_claims: i64 = sqlx::query_scalar(
                    "SELECT COUNT(*) FROM ventas_mlorderclaim WHERE LOWER(status) IN ('open', 'opened', 'under_review')",
                )
                .fetch_one(&st.pool)
                .await
                .unwrap_or(0);

                let ml_messages: i64 = sqlx::query_scalar(
                    "SELECT COUNT(*) FROM ventas_mlordermessage \
                     WHERE is_unread = 1 AND LOWER(COALESCE(sender_role, '')) NOT IN ('seller', 'vendedor')",
                )
                .fetch_one(&st.pool)
                .await
                .unwrap_or(0);

                let ml_pending_items: i64 = sqlx::query_scalar(
                    "SELECT COUNT(*) FROM ventas_mlpendingitem WHERE resolved = 0",
                )
                .fetch_one(&st.pool)
                .await
                .unwrap_or(0);

                let woo_to_ship: i64 = sqlx::query_scalar(
                    "SELECT COUNT(*) FROM ventas_pedido p \
                     JOIN ventas_canalventa c ON c.id = p.canal_id \
                     WHERE p.is_deleted = 0 \
                       AND (LOWER(c.nombre) LIKE '%web%' OR LOWER(c.nombre) LIKE '%woo%') \
                       AND p.estado_envio = 'ENVIAR' \
                       AND NOT EXISTS ( \
                         SELECT 1 FROM ventas_pedidoexternovinculo v \
                         WHERE v.pedido_id = p.id AND v.source = 'woocommerce' \
                       )",
                )
                .fetch_one(&st.pool)
                .await
                .unwrap_or(0);

                let mut ml_parts = Vec::new();
                if ml_to_ship > 0 {
                    ml_parts.push(if ml_to_ship == 1 {
                        "1 Pedido por enviar".to_string()
                    } else {
                        format!("{ml_to_ship} Pedidos por enviar")
                    });
                }
                if ml_questions > 0 {
                    ml_parts.push(if ml_questions == 1 {
                        "1 Pregunta".to_string()
                    } else {
                        format!("{ml_questions} Preguntas")
                    });
                }
                if ml_messages > 0 {
                    ml_parts.push(if ml_messages == 1 {
                        "1 Mensaje".to_string()
                    } else {
                        format!("{ml_messages} Mensajes")
                    });
                }
                if ml_claims > 0 {
                    ml_parts.push(if ml_claims == 1 {
                        "1 Reclamo".to_string()
                    } else {
                        format!("{ml_claims} Reclamos")
                    });
                }
                let ml_total = ml_to_ship + ml_questions + ml_messages + ml_claims + ml_pending_items;
                let ml_label = if !ml_parts.is_empty() {
                    ml_parts.join(" · ")
                } else if ml_pending_items > 0 {
                    format!("{ml_pending_items} ítems sin vincular")
                } else {
                    "No hay acciones para realizar en Mercado Libre".to_string()
                };

                let woo_total = woo_to_ship;
                let woo_label = if woo_to_ship == 1 {
                    "1 Pedido por enviar".to_string()
                } else if woo_to_ship > 1 {
                    format!("{woo_to_ship} Pedidos por enviar")
                } else {
                    "No hay acciones para realizar en WooCommerce".to_string()
                };

                Ok::<_, anyhow::Error>(serde_json::json!({
                    "ok": true,
                    "ml": {
                        "total": ml_total,
                        "to_ship": ml_to_ship,
                        "questions": ml_questions,
                        "messages": ml_messages,
                        "claims": ml_claims,
                        "pending_items": ml_pending_items,
                        "label": ml_label,
                        "href": "/ventas/importaciones/mercadolibre",
                    },
                    "woo": {
                        "total": woo_total,
                        "to_ship": woo_to_ship,
                        "label": woo_label,
                        "href": "/ventas/importaciones/woocommerce",
                    }
                }))
            },
        )
        .await?;
    Ok(Json(val))
}
