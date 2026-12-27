use anyhow::Result;
use chrono::NaiveDateTime;
use rust_decimal::Decimal;
use serde::Serialize;
use sqlx::{MySqlPool, Row};

#[derive(Debug, Serialize)]
pub struct ChatBandejaResumen {
    pub total_conversaciones: i64,
    pub total_mensajes: i64,
    pub configuraciones_meta: i64,
    pub conversaciones_no_leidas: i64,
    pub conversaciones_en_curso: i64,
    pub reclamos_no_leidos: i64,
    pub ml_wp_no_leidas: i64,
}

pub async fn chat_resumen_bandeja(pool: &MySqlPool) -> Result<ChatBandejaResumen> {
    let total_conversaciones: i64 =
        sqlx::query_scalar("SELECT COUNT(*) FROM chat_center_conversacionchat")
            .fetch_one(pool)
            .await?;
    let total_mensajes: i64 =
        sqlx::query_scalar("SELECT COUNT(*) FROM chat_center_mensajechat")
            .fetch_one(pool)
            .await?;
    let configuraciones_meta: i64 =
        sqlx::query_scalar("SELECT COUNT(*) FROM chat_center_configuracionmeta")
            .fetch_one(pool)
            .await?;
    let conversaciones_no_leidas: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM chat_center_conversacionchat WHERE no_leido = 1",
    )
    .fetch_one(pool)
    .await?;
    let conversaciones_en_curso: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM chat_center_conversacionchat WHERE marcado_en_curso = 1",
    )
    .fetch_one(pool)
    .await?;
    let reclamos_no_leidos: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM chat_center_conversacionchat WHERE canal = 'ml_reclamo' AND no_leido = 1",
    )
    .fetch_one(pool)
    .await?;
    let ml_wp_no_leidas: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM chat_center_conversacionchat \
         WHERE no_leido = 1 AND canal IN ('ml_pregunta', 'ml_orden', 'ml_reclamo', 'wordpress', 'woocommerce', 'wp')",
    )
    .fetch_one(pool)
    .await?;

    Ok(ChatBandejaResumen {
        total_conversaciones,
        total_mensajes,
        configuraciones_meta,
        conversaciones_no_leidas,
        conversaciones_en_curso,
        reclamos_no_leidos,
        ml_wp_no_leidas,
    })
}

#[derive(Debug, Serialize)]
pub struct ChatMensajeRow {
    pub id: i64,
    pub direccion: String,
    pub tipo: String,
    pub texto: String,
    pub remitente: String,
    pub estado_envio: String,
    pub fecha: String,
}

#[derive(Debug, Serialize)]
pub struct ChatConversacionInfo {
    pub id: i64,
    pub canal: String,
    pub identificador_externo: String,
    pub nombre_contacto: String,
    pub contacto_identificador: String,
    pub estado: String,
    pub no_leido: bool,
    pub marcado_en_curso: bool,
    pub notas_internas: String,
    pub cliente: Option<String>,
    pub pedido_id: Option<i64>,
    pub pedido_monto_total_ars: Option<Decimal>,
}

#[derive(Debug, Serialize)]
pub struct ChatConversacionDetalleReport {
    pub conversacion: ChatConversacionInfo,
    pub total_mensajes_mostrados: usize,
    pub mensajes: Vec<ChatMensajeRow>,
}

pub async fn chat_leer_conversacion(
    pool: &MySqlPool,
    conversacion_id: i64,
    limite_mensajes: usize,
) -> Result<Option<ChatConversacionDetalleReport>> {
    let conv_opt = sqlx::query(
        "SELECT c.id, c.canal, c.identificador_externo, c.nombre_contacto, \
                c.contacto_identificador, c.estado, c.no_leido, c.marcado_en_curso, \
                c.notas_internas, cl.nombre AS cliente_nombre, \
                p.id AS pedido_id, p.monto_total AS pedido_monto \
         FROM chat_center_conversacionchat c \
         LEFT JOIN ventas_cliente cl ON c.cliente_id = cl.id \
         LEFT JOIN ventas_pedido p ON c.pedido_id = p.id \
         WHERE c.id = ? LIMIT 1",
    )
    .bind(conversacion_id)
    .fetch_optional(pool)
    .await?;

    let Some(cr) = conv_opt else {
        return Ok(None);
    };

    let lim = limite_mensajes.clamp(1, 200) as i64;
    let mut msg_rows = sqlx::query(
        "SELECT m.id, m.direccion, m.tipo, m.texto, m.remitente_nombre, \
                u.username AS operador_username, m.estado_envio, m.fecha \
         FROM chat_center_mensajechat m \
         LEFT JOIN auth_user u ON m.operador_id = u.id \
         WHERE m.conversacion_id = ? \
         ORDER BY m.fecha DESC LIMIT ?",
    )
    .bind(conversacion_id)
    .bind(lim)
    .fetch_all(pool)
    .await?;
    msg_rows.reverse();

    let mensajes: Vec<ChatMensajeRow> = msg_rows
        .into_iter()
        .map(|mr| {
            let rem_nom: String = mr.get("remitente_nombre");
            let op_user: Option<String> = mr.get("operador_username");
            let remitente = if !rem_nom.is_empty() {
                rem_nom
            } else {
                op_user.unwrap_or_else(|| "-".to_string())
            };
            let dt: NaiveDateTime = mr.get("fecha");
            ChatMensajeRow {
                id: mr.get("id"),
                direccion: mr.get("direccion"),
                tipo: mr.get("tipo"),
                texto: mr.get("texto"),
                remitente,
                estado_envio: mr.get("estado_envio"),
                fecha: dt.format("%Y-%m-%d %H:%M").to_string(),
            }
        })
        .collect();

    Ok(Some(ChatConversacionDetalleReport {
        conversacion: ChatConversacionInfo {
            id: cr.get("id"),
            canal: cr.get("canal"),
            identificador_externo: cr.get("identificador_externo"),
            nombre_contacto: cr.get("nombre_contacto"),
            contacto_identificador: cr.get("contacto_identificador"),
            estado: cr.get("estado"),
            no_leido: cr.get("no_leido"),
            marcado_en_curso: cr.get("marcado_en_curso"),
            notas_internas: cr.get("notas_internas"),
            cliente: cr.get("cliente_nombre"),
            pedido_id: cr.get("pedido_id"),
            pedido_monto_total_ars: cr.get("pedido_monto"),
        },
        total_mensajes_mostrados: mensajes.len(),
        mensajes,
    }))
}

#[derive(Debug, Clone)]
pub struct ChatWebhookMessageInput {
    pub canal: String,
    pub identificador_externo: String,
    pub nombre_contacto: String,
    pub id_mensaje_externo: String,
    pub tipo: String,
    pub texto: String,
    pub raw_payload: String,
}

#[derive(Debug, Serialize)]
pub struct ChatWebhookIngestReport {
    pub dry_run: bool,
    pub procesados: usize,
    pub guardados: usize,
    pub duplicados: usize,
}

fn extract_payload_timestamp_utc(raw_payload: &str) -> Option<NaiveDateTime> {
    let val = serde_json::from_str::<serde_json::Value>(raw_payload).ok()?;
    if let Some(ts_val) = val.get("timestamp") {
        let parsed = ts_val
            .as_i64()
            .or_else(|| ts_val.as_str().and_then(|s| s.trim().parse::<i64>().ok()));
        if let Some(mut secs) = parsed {
            if secs > 1_000_000_000_000 {
                secs /= 1000;
            }
            if secs > 0 {
                if let Some(dt) = chrono::DateTime::from_timestamp(secs, 0) {
                    return Some(dt.naive_utc());
                }
            }
        }
        if let Some(s) = ts_val.as_str() {
            if let Ok(dt) = chrono::DateTime::parse_from_rfc3339(s.trim()) {
                return Some(dt.with_timezone(&chrono::Utc).naive_utc());
            }
        }
    }
    for key in ["date_created", "created_time"] {
        if let Some(s) = val.get(key).and_then(|v| v.as_str()) {
            if let Ok(dt) = chrono::DateTime::parse_from_rfc3339(s.trim()) {
                return Some(dt.with_timezone(&chrono::Utc).naive_utc());
            }
        }
    }
    None
}

pub async fn chat_ingestar_mensajes_entrantes(
    pool: &MySqlPool,
    msgs: &[ChatWebhookMessageInput],
    dry_run: bool,
) -> Result<ChatWebhookIngestReport> {
    let mut guardados = 0usize;
    let mut duplicados = 0usize;
    let now = chrono::Utc::now().naive_utc();

    for m in msgs {
        if m.id_mensaje_externo.trim().is_empty() || m.identificador_externo.trim().is_empty() {
            continue;
        }
        let dup: i64 = sqlx::query_scalar(
            "SELECT COUNT(*) FROM chat_center_mensajechat WHERE id_mensaje_externo = ?",
        )
        .bind(&m.id_mensaje_externo)
        .fetch_one(pool)
        .await?;
        if dup > 0 {
            duplicados += 1;
            continue;
        }
        guardados += 1;
        if dry_run {
            continue;
        }

        let msg_dt = extract_payload_timestamp_utc(&m.raw_payload).unwrap_or(now);

        let mut tx = pool.begin().await?;
        let existing_conv: Option<(i64, Option<NaiveDateTime>)> = sqlx::query(
            "SELECT id, fecha_ultimo_mensaje FROM chat_center_conversacionchat WHERE canal = ? AND identificador_externo = ? LIMIT 1",
        )
        .bind(&m.canal)
        .bind(&m.identificador_externo)
        .fetch_optional(&mut *tx)
        .await?
        .map(|r| (r.get("id"), r.try_get("fecha_ultimo_mensaje").ok().flatten()));

        let conv_id = if let Some((cid, prev_dt)) = existing_conv {
            // Only bump unread & last message if this message is newer than or equal to the latest known message
            let is_newer = prev_dt.map(|p| msg_dt >= p).unwrap_or(true);
            if is_newer {
                sqlx::query(
                    "UPDATE chat_center_conversacionchat \
                     SET no_leido = 1, cantidad_no_leidos = cantidad_no_leidos + 1, \
                         ultimo_mensaje_texto = ?, fecha_ultimo_mensaje = ?, actualizado_en = ? \
                     WHERE id = ?",
                )
                .bind(&m.texto)
                .bind(msg_dt)
                .bind(now)
                .bind(cid)
                .execute(&mut *tx)
                .await?;
            }
            cid
        } else {
            let nombre: String = if m.nombre_contacto.is_empty() {
                m.identificador_externo.chars().take(150).collect()
            } else {
                m.nombre_contacto.chars().take(150).collect()
            };
            let ins = sqlx::query(
                "INSERT INTO chat_center_conversacionchat \
                 (canal, identificador_externo, nombre_contacto, contacto_identificador, estado, \
                  marcado_en_curso, no_leido, cantidad_no_leidos, ultimo_mensaje_texto, \
                  fecha_ultimo_mensaje, notas_internas, metadata, creado_en, actualizado_en, \
                  asignado_a_id, cliente_id, ml_question_id, pedido_id) \
                 VALUES (?, ?, ?, ?, 'abierto', 0, 1, 1, ?, ?, '', '{}', ?, ?, NULL, NULL, NULL, NULL)",
            )
            .bind(&m.canal)
            .bind(&m.identificador_externo)
            .bind(&nombre)
            .bind(&m.identificador_externo)
            .bind(&m.texto)
            .bind(msg_dt)
            .bind(now)
            .bind(now)
            .execute(&mut *tx)
            .await?;
            ins.last_insert_id() as i64
        };

        sqlx::query(
            "INSERT INTO chat_center_mensajechat \
             (direccion, tipo, texto, media_url, media_caption, id_mensaje_externo, \
              estado_envio, error_detalle, remitente_nombre, fecha, raw_payload, conversacion_id, operador_id) \
             VALUES ('entrante', ?, ?, '', '', ?, 'recibido', '', ?, ?, ?, ?, NULL)",
        )
        .bind(&m.tipo)
        .bind(&m.texto)
        .bind(&m.id_mensaje_externo)
        .bind(&m.nombre_contacto)
        .bind(msg_dt)
        .bind(&m.raw_payload)
        .bind(conv_id)
        .execute(&mut *tx)
        .await?;

        tx.commit().await?;
    }

    Ok(ChatWebhookIngestReport {
        dry_run,
        procesados: msgs.len(),
        guardados,
        duplicados,
    })
}

// ═════════════════════════════════════════════════════════════════════════════
// Chat Center 2.0: Schema, ML Unificado, Auto-Respuestas / MCP y Burbujas
// ═════════════════════════════════════════════════════════════════════════════

pub async fn ensure_chat2_schema(pool: &MySqlPool) -> Result<()> {
    let stmts = [
        "ALTER TABLE chat_center_conversacionchat ADD COLUMN IF NOT EXISTS auto_reply_enabled TINYINT(1) NOT NULL DEFAULT 0",
        "ALTER TABLE chat_center_conversacionchat ADD COLUMN IF NOT EXISTS ml_item_id VARCHAR(64) NOT NULL DEFAULT ''",
        "ALTER TABLE chat_center_conversacionchat ADD COLUMN IF NOT EXISTS ml_order_id VARCHAR(64) NOT NULL DEFAULT ''",
        "ALTER TABLE chat_center_conversacionchat ADD COLUMN IF NOT EXISTS ml_claim_id VARCHAR(64) NOT NULL DEFAULT ''",
        "ALTER TABLE chat_center_mensajechat ADD COLUMN IF NOT EXISTS origen_respuesta VARCHAR(20) NOT NULL DEFAULT 'human'",
        "ALTER TABLE produccion_configuracionsistema ADD COLUMN IF NOT EXISTS chat_bubbles_enabled TINYINT(1) NOT NULL DEFAULT 1",
        "CREATE TABLE IF NOT EXISTS chat_center_autoreplyrule (
            id BIGINT AUTO_INCREMENT PRIMARY KEY,
            nombre VARCHAR(120) NOT NULL,
            canal VARCHAR(30) NOT NULL DEFAULT 'todos',
            keywords_csv VARCHAR(500) NOT NULL DEFAULT '',
            solo_fuera_horario TINYINT(1) NOT NULL DEFAULT 0,
            hora_inicio VARCHAR(5) NOT NULL DEFAULT '09:00',
            hora_fin VARCHAR(5) NOT NULL DEFAULT '19:00',
            modo VARCHAR(20) NOT NULL DEFAULT 'suggest',
            respuesta_template LONGTEXT NOT NULL,
            activo TINYINT(1) NOT NULL DEFAULT 1,
            creado_en DATETIME(6) NOT NULL,
            INDEX idx_chat_autoreply_activo (activo, canal)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ];
    for sql in stmts {
        sqlx::query(sql).execute(pool).await?;
    }
    // Sembrar 2 reglas base si la tabla está vacía (solo en modo suggest)
    let cnt: i64 = sqlx::query_scalar("SELECT COUNT(*) FROM chat_center_autoreplyrule")
        .fetch_one(pool)
        .await
        .unwrap_or(0);
    if cnt == 0 {
        let _ = sqlx::query(
            "INSERT INTO chat_center_autoreplyrule \
             (nombre, canal, keywords_csv, solo_fuera_horario, hora_inicio, hora_fin, modo, respuesta_template, activo, creado_en) \
             VALUES \
             ('Stock y Talles', 'todos', 'talle,stock,disponible,medida,medidas', 0, '09:00', '19:00', 'suggest', \
              '¡Hola! Gracias por escribirnos. {contexto_modelo} Si nos pasás tu altura y peso te confirmamos el talle ideal al instante.', 1, NOW(6)), \
             ('Envíos y Plazos', 'todos', 'envio,envío,demora,correo,llega,despacho', 0, '09:00', '19:00', 'suggest', \
              '¡Hola! Hacemos envíos a todo el país con seguimiento y primer cambio sin cargo. {contexto_envio}', 1, NOW(6))",
        )
        .execute(pool)
        .await;
    }
    Ok(())
}

pub async fn chat_get_bubbles_enabled(pool: &MySqlPool) -> Result<bool> {
    let val: Option<i8> = sqlx::query_scalar(
        "SELECT chat_bubbles_enabled FROM produccion_configuracionsistema LIMIT 1",
    )
    .fetch_optional(pool)
    .await?;
    Ok(val.map(|v| v != 0).unwrap_or(true))
}

pub async fn chat_set_bubbles_enabled(pool: &MySqlPool, enabled: bool) -> Result<()> {
    sqlx::query("UPDATE produccion_configuracionsistema SET chat_bubbles_enabled = ?")
        .bind(if enabled { 1i8 } else { 0i8 })
        .execute(pool)
        .await?;
    Ok(())
}

#[derive(Debug, Serialize)]
pub struct ChatMlUnifiedSyncReport {
    pub preguntas_importadas: usize,
    pub mensajes_orden_importados: usize,
    pub reclamos_importados: usize,
}

/// Unifica preguntas ML (`ventas_mlquestion`), mensajes postventa (`ventas_mlordermessage`)
/// y reclamos (`ventas_mlorderclaim`) dentro de la bandeja omnicanal `chat_center_*`.
pub async fn chat_sync_ml_local(pool: &MySqlPool) -> Result<ChatMlUnifiedSyncReport> {
    let mut preguntas_importadas = 0usize;
    let mut mensajes_orden_importados = 0usize;
    let mut reclamos_importados = 0usize;
    let now = chrono::Utc::now().naive_utc();

    // 1) Preguntas ML (previas a la venta)
    let q_rows = sqlx::query(
        "SELECT id, ml_question_id, ml_item_id, COALESCE(ml_item_title, '') AS title, \
                question_text, status, COALESCE(answer_text, '') AS answer_text, \
                COALESCE(date_created, created_at) AS dt \
         FROM ventas_mlquestion ORDER BY COALESCE(date_created, created_at) DESC LIMIT 120",
    )
    .fetch_all(pool)
    .await?;

    for r in q_rows {
        let q_pk: i64 = r.get("id");
        let ml_qid: String = r.get("ml_question_id");
        let ml_item_id: String = r.get("ml_item_id");
        let title: String = r.get("title");
        let q_text: String = r.get("question_text");
        let status: String = r.get("status");
        let answer_text: String = r.get("answer_text");
        let dt: NaiveDateTime = r.get("dt");
        let is_unanswered = status.eq_ignore_ascii_case("unanswered");

        let conv_id = match sqlx::query_scalar::<_, i64>(
            "SELECT id FROM chat_center_conversacionchat WHERE canal = 'ml_pregunta' AND identificador_externo = ? LIMIT 1",
        )
        .bind(&ml_qid)
        .fetch_optional(pool)
        .await?
        {
            Some(id) => {
                if is_unanswered {
                    let _ = sqlx::query(
                        "UPDATE chat_center_conversacionchat SET ml_item_id = ?, ml_question_id = ? WHERE id = ?",
                    )
                    .bind(&ml_item_id)
                    .bind(q_pk)
                    .bind(id)
                    .execute(pool)
                    .await;
                } else {
                    let _ = sqlx::query(
                        "UPDATE chat_center_conversacionchat \
                         SET ml_item_id = ?, ml_question_id = ?, no_leido = 0, cantidad_no_leidos = 0, estado = 'cerrado' \
                         WHERE id = ?",
                    )
                    .bind(&ml_item_id)
                    .bind(q_pk)
                    .bind(id)
                    .execute(pool)
                    .await;
                }
                id
            }
            None => {
                let nombre = if title.is_empty() {
                    format!("Pregunta ML #{ml_qid}")
                } else {
                    format!("ML: {}", title.chars().take(120).collect::<String>())
                };
                let ins = sqlx::query(
                    "INSERT INTO chat_center_conversacionchat \
                     (canal, identificador_externo, nombre_contacto, contacto_identificador, estado, \
                      marcado_en_curso, no_leido, cantidad_no_leidos, ultimo_mensaje_texto, \
                      fecha_ultimo_mensaje, notas_internas, metadata, creado_en, actualizado_en, \
                      ml_question_id, ml_item_id) \
                     VALUES ('ml_pregunta', ?, ?, ?, ?, 0, ?, ?, ?, ?, '', '{}', ?, ?, ?, ?)",
                )
                .bind(&ml_qid)
                .bind(&nombre)
                .bind(&ml_item_id)
                .bind(if is_unanswered { "abierto" } else { "cerrado" })
                .bind(if is_unanswered { 1i8 } else { 0i8 })
                .bind(if is_unanswered { 1u32 } else { 0u32 })
                .bind(&q_text)
                .bind(dt)
                .bind(now)
                .bind(now)
                .bind(q_pk)
                .bind(&ml_item_id)
                .execute(pool)
                .await?;
                preguntas_importadas += 1;
                ins.last_insert_id() as i64
            }
        };

        let msg_ext = format!("mlq:{ml_qid}");
        let dup: i64 = sqlx::query_scalar(
            "SELECT COUNT(*) FROM chat_center_mensajechat WHERE id_mensaje_externo = ?",
        )
        .bind(&msg_ext)
        .fetch_one(pool)
        .await?;
        if dup == 0 {
            let _ = sqlx::query(
                "INSERT INTO chat_center_mensajechat \
                 (direccion, tipo, texto, media_url, media_caption, id_mensaje_externo, \
                  estado_envio, error_detalle, remitente_nombre, fecha, raw_payload, conversacion_id, origen_respuesta) \
                 VALUES ('entrante', 'text', ?, '', '', ?, 'recibido', '', 'Comprador ML', ?, '{}', ?, 'human')",
            )
            .bind(&q_text)
            .bind(&msg_ext)
            .bind(dt)
            .bind(conv_id)
            .execute(pool)
            .await;
        }
        if !answer_text.trim().is_empty() {
            let ans_ext = format!("mlq_ans:{ml_qid}");
            let dup_a: i64 = sqlx::query_scalar(
                "SELECT COUNT(*) FROM chat_center_mensajechat WHERE id_mensaje_externo = ?",
            )
            .bind(&ans_ext)
            .fetch_one(pool)
            .await?;
            if dup_a == 0 {
                let _ = sqlx::query(
                    "INSERT INTO chat_center_mensajechat \
                     (direccion, tipo, texto, media_url, media_caption, id_mensaje_externo, \
                      estado_envio, error_detalle, remitente_nombre, fecha, raw_payload, conversacion_id, origen_respuesta) \
                     VALUES ('saliente', 'text', ?, '', '', ?, 'enviado', '', 'Koux ML', ?, '{}', ?, 'human')",
                )
                .bind(&answer_text)
                .bind(&ans_ext)
                .bind(dt)
                .bind(conv_id)
                .execute(pool)
                .await;
            }
        }
    }

    // 2) Mensajes postventa de órdenes ML
    let m_rows = sqlx::query(
        "SELECT ml_message_id, ml_order_id, sender_role, COALESCE(sender_name, '') AS sender_name, \
                message_text, is_unread, COALESCE(date_created, created_at) AS dt, pedido_id \
         FROM ventas_mlordermessage ORDER BY COALESCE(date_created, created_at) DESC LIMIT 200",
    )
    .fetch_all(pool)
    .await?;

    for r in m_rows {
        let ml_mid: String = r.get("ml_message_id");
        let ml_oid: String = r.get("ml_order_id");
        let role: String = r.get("sender_role");
        let sname: String = r.get("sender_name");
        let text: String = r.get("message_text");
        let unread: i8 = r.get("is_unread");
        let dt: NaiveDateTime = r.get("dt");
        let pedido_id: Option<i64> = r.get("pedido_id");
        let is_out = role.eq_ignore_ascii_case("seller") || role.eq_ignore_ascii_case("vendedor");
        let eff_unread: i8 = if is_out { 0 } else { unread };

        let conv_id = match sqlx::query_scalar::<_, i64>(
            "SELECT id FROM chat_center_conversacionchat WHERE canal = 'ml_orden' AND identificador_externo = ? LIMIT 1",
        )
        .bind(&ml_oid)
        .fetch_optional(pool)
        .await?
        {
            Some(id) => {
                let _ = sqlx::query(
                    "UPDATE chat_center_conversacionchat SET ml_order_id = ?, pedido_id = COALESCE(pedido_id, ?) WHERE id = ?",
                )
                .bind(&ml_oid)
                .bind(pedido_id)
                .bind(id)
                .execute(pool)
                .await;
                id
            }
            None => {
                let nombre = if !sname.is_empty() && !is_out {
                    format!("{sname} (Orden #{ml_oid})")
                } else {
                    format!("Venta ML #{ml_oid}")
                };
                let ins = sqlx::query(
                    "INSERT INTO chat_center_conversacionchat \
                     (canal, identificador_externo, nombre_contacto, contacto_identificador, estado, \
                      marcado_en_curso, no_leido, cantidad_no_leidos, ultimo_mensaje_texto, \
                      fecha_ultimo_mensaje, notas_internas, metadata, creado_en, actualizado_en, \
                      pedido_id, ml_order_id) \
                     VALUES ('ml_orden', ?, ?, ?, 'abierto', 0, ?, ?, ?, ?, '', '{}', ?, ?, ?, ?)",
                )
                .bind(&ml_oid)
                .bind(&nombre)
                .bind(&ml_oid)
                .bind(eff_unread)
                .bind(if eff_unread != 0 { 1u32 } else { 0u32 })
                .bind(&text)
                .bind(dt)
                .bind(now)
                .bind(now)
                .bind(pedido_id)
                .bind(&ml_oid)
                .execute(pool)
                .await?;
                ins.last_insert_id() as i64
            }
        };

        let ext_key = format!("mlm:{ml_oid}:{ml_mid}");
        let dup: i64 = sqlx::query_scalar(
            "SELECT COUNT(*) FROM chat_center_mensajechat WHERE id_mensaje_externo = ?",
        )
        .bind(&ext_key)
        .fetch_one(pool)
        .await?;
        if dup == 0 {
            let _ = sqlx::query(
                "INSERT INTO chat_center_mensajechat \
                 (direccion, tipo, texto, media_url, media_caption, id_mensaje_externo, \
                  estado_envio, error_detalle, remitente_nombre, fecha, raw_payload, conversacion_id, origen_respuesta) \
                 VALUES (?, 'text', ?, '', '', ?, ?, '', ?, ?, '{}', ?, 'human')",
            )
            .bind(if is_out { "saliente" } else { "entrante" })
            .bind(&text)
            .bind(&ext_key)
            .bind(if is_out { "enviado" } else { "recibido" })
            .bind(if sname.is_empty() { "ML" } else { sname.as_str() })
            .bind(dt)
            .bind(conv_id)
            .execute(pool)
            .await;
            mensajes_orden_importados += 1;
        }
    }

    // 3) Reclamos activos ML
    let c_rows = sqlx::query(
        "SELECT c.ml_claim_id, c.ml_order_id, c.claim_type, c.status, \
                COALESCE(c.date_created, c.created_at) AS dt, c.pedido_id, \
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
                ) AS modelo_linkeado \
         FROM ventas_mlorderclaim c \
         LEFT JOIN ventas_pedido p ON p.id = c.pedido_id \
         LEFT JOIN ventas_cliente cl ON cl.id = p.cliente_id \
         ORDER BY COALESCE(c.date_created, c.created_at) DESC LIMIT 80",
    )
    .fetch_all(pool)
    .await?;

    for r in c_rows {
        let claim_id: String = r.get("ml_claim_id");
        let order_id: String = r.get("ml_order_id");
        let ctype: String = r.get("claim_type");
        let status: String = r.get("status");
        let dt: NaiveDateTime = r.get("dt");
        let pedido_id: Option<i64> = r.get("pedido_id");
        let cliente_nombre: String = r.try_get("cliente_nombre").unwrap_or_default();
        let modelo_linkeado: String = r.try_get("modelo_linkeado").unwrap_or_default();
        let is_open = matches!(status.to_ascii_lowercase().as_str(), "open" | "opened" | "under_review");
        let display_name = if !cliente_nombre.trim().is_empty() {
            format!("{} · Reclamo #{claim_id}", cliente_nombre.trim())
        } else {
            format!("Reclamo ML #{claim_id}")
        };
        let meta_json = serde_json::json!({
            "modelo_linkeado": modelo_linkeado,
            "cliente_nombre": cliente_nombre,
            "claim_type": ctype,
            "status": status,
        }).to_string();

        let conv_id = match sqlx::query_scalar::<_, i64>(
            "SELECT id FROM chat_center_conversacionchat WHERE canal = 'ml_reclamo' AND identificador_externo = ? LIMIT 1",
        )
        .bind(&claim_id)
        .fetch_optional(pool)
        .await?
        {
            Some(id) => {
                // Actualizar nombre de contacto y metadata; si el reclamo se cerró, limpiar no_leido/en_curso
                if is_open {
                    let _ = sqlx::query(
                        "UPDATE chat_center_conversacionchat \
                         SET nombre_contacto = CASE WHEN nombre_contacto LIKE 'Reclamo ML #%' THEN ? ELSE nombre_contacto END, \
                             pedido_id = COALESCE(pedido_id, ?), \
                             metadata = ? \
                         WHERE id = ?",
                    )
                    .bind(&display_name)
                    .bind(pedido_id)
                    .bind(&meta_json)
                    .bind(id)
                    .execute(pool)
                    .await;
                } else {
                    let _ = sqlx::query(
                        "UPDATE chat_center_conversacionchat \
                         SET nombre_contacto = CASE WHEN nombre_contacto LIKE 'Reclamo ML #%' THEN ? ELSE nombre_contacto END, \
                             pedido_id = COALESCE(pedido_id, ?), \
                             metadata = ?, \
                             estado = 'cerrado', \
                             marcado_en_curso = 0, \
                             no_leido = 0, \
                             cantidad_no_leidos = 0 \
                         WHERE id = ?",
                    )
                    .bind(&display_name)
                    .bind(pedido_id)
                    .bind(&meta_json)
                    .bind(id)
                    .execute(pool)
                    .await;
                }
                id
            }
            None => {
                let txt = if !modelo_linkeado.trim().is_empty() {
                    format!("Reclamo #{claim_id} ({ctype}) — {} — Estado: {status} — Orden #{order_id}", modelo_linkeado.trim())
                } else {
                    format!("Reclamo #{claim_id} ({ctype}) — Estado: {status} — Orden #{order_id}")
                };
                let ins = sqlx::query(
                    "INSERT INTO chat_center_conversacionchat \
                     (canal, identificador_externo, nombre_contacto, contacto_identificador, estado, \
                      marcado_en_curso, no_leido, cantidad_no_leidos, ultimo_mensaje_texto, \
                      fecha_ultimo_mensaje, notas_internas, metadata, creado_en, actualizado_en, \
                      pedido_id, ml_order_id, ml_claim_id) \
                     VALUES ('ml_reclamo', ?, ?, ?, ?, ?, ?, ?, ?, ?, '', ?, ?, ?, ?, ?, ?)",
                )
                .bind(&claim_id)
                .bind(&display_name)
                .bind(&order_id)
                .bind(if is_open { "abierto" } else { "cerrado" })
                .bind(if is_open { 1i8 } else { 0i8 })
                .bind(if is_open { 1i8 } else { 0i8 })
                .bind(if is_open { 1u32 } else { 0u32 })
                .bind(&txt)
                .bind(dt)
                .bind(&meta_json)
                .bind(now)
                .bind(now)
                .bind(pedido_id)
                .bind(&order_id)
                .bind(&claim_id)
                .execute(pool)
                .await?;
                reclamos_importados += 1;
                let cid = ins.last_insert_id() as i64;
                let _ = sqlx::query(
                    "INSERT INTO chat_center_mensajechat \
                     (direccion, tipo, texto, media_url, media_caption, id_mensaje_externo, \
                      estado_envio, error_detalle, remitente_nombre, fecha, raw_payload, conversacion_id, origen_respuesta) \
                     VALUES ('entrante', 'text', ?, '', '', ?, 'recibido', '', 'Mercado Libre Reclamos', ?, '{}', ?, 'human')",
                )
                .bind(&txt)
                .bind(format!("mlc:{claim_id}"))
                .bind(dt)
                .bind(cid)
                .execute(pool)
                .await;
                cid
            }
        };
        let _ = conv_id;
        // Vincular también mensajes post-venta locales de la misma orden al hilo del reclamo (sin duplicar)
        if !order_id.is_empty() {
            if let Ok(om_rows) = sqlx::query(
                "SELECT ml_message_id, sender_role, COALESCE(sender_name, '') AS sender_name, \
                        message_text, COALESCE(date_created, created_at) AS dt \
                 FROM ventas_mlordermessage WHERE ml_order_id = ? \
                 ORDER BY COALESCE(date_created, created_at) ASC LIMIT 100",
            )
            .bind(&order_id)
            .fetch_all(pool)
            .await
            {
                for om in om_rows {
                    let mid: String = om.get("ml_message_id");
                    let role: String = om.get("sender_role");
                    let sname: String = om.get("sender_name");
                    let mtxt: String = om.get("message_text");
                    let mdt: NaiveDateTime = om.get("dt");
                    let is_out = role.eq_ignore_ascii_case("seller") || role.eq_ignore_ascii_case("vendedor") || role.eq_ignore_ascii_case("respondent");
                    let ext_key = format!("mlcm_ord:{claim_id}:{mid}");
                    let dup: i64 = sqlx::query_scalar(
                        "SELECT COUNT(*) FROM chat_center_mensajechat WHERE id_mensaje_externo = ?",
                    )
                    .bind(&ext_key)
                    .fetch_one(pool)
                    .await
                    .unwrap_or(1);
                    if dup == 0 && !mtxt.trim().is_empty() {
                        let _ = sqlx::query(
                            "INSERT INTO chat_center_mensajechat \
                             (direccion, tipo, texto, media_url, media_caption, id_mensaje_externo, \
                              estado_envio, error_detalle, remitente_nombre, fecha, raw_payload, conversacion_id, origen_respuesta) \
                             VALUES (?, 'text', ?, '', '', ?, ?, '', ?, ?, '{}', ?, 'human')",
                        )
                        .bind(if is_out { "saliente" } else { "entrante" })
                        .bind(&mtxt)
                        .bind(&ext_key)
                        .bind(if is_out { "enviado" } else { "recibido" })
                        .bind(if sname.is_empty() { "Comprador ML" } else { sname.as_str() })
                        .bind(mdt)
                        .bind(conv_id)
                        .execute(pool)
                        .await;
                    }
                }
            }
        }
    }

    Ok(ChatMlUnifiedSyncReport {
        preguntas_importadas,
        mensajes_orden_importados,
        reclamos_importados,
    })
}

#[derive(Debug, Clone)]
pub struct MlClaimMessageInput {
    pub external_id: String,
    pub sender_role: String,
    pub sender_name: String,
    pub text: String,
    pub date_utc: Option<NaiveDateTime>,
    pub raw_json: String,
}

/// Ingesta mensajes reales de un reclamo de ML (comprador, vendedor, mediación) sin duplicar.
pub async fn chat_ingest_claim_messages(
    pool: &MySqlPool,
    conv_id: i64,
    claim_id: &str,
    msgs: &[MlClaimMessageInput],
) -> Result<usize> {
    let mut inserted = 0usize;
    let now = chrono::Utc::now().naive_utc();
    for m in msgs {
        let text = m.text.trim();
        if text.is_empty() {
            continue;
        }
        let ext_key = format!("mlcm:{}:{}", claim_id.trim(), m.external_id.trim());
        let dup: i64 = sqlx::query_scalar(
            "SELECT COUNT(*) FROM chat_center_mensajechat WHERE id_mensaje_externo = ?",
        )
        .bind(&ext_key)
        .fetch_one(pool)
        .await?;
        if dup > 0 {
            continue;
        }
        let role_l = m.sender_role.to_ascii_lowercase();
        let is_out = matches!(role_l.as_str(), "respondent" | "seller" | "vendedor");
        let sender_disp = if !m.sender_name.trim().is_empty() {
            m.sender_name.trim().to_string()
        } else if role_l == "mediator" || role_l == "mediacion" {
            "Mediación Mercado Libre".to_string()
        } else if is_out {
            "Koux (Vendedor)".to_string()
        } else {
            "Comprador ML".to_string()
        };
        let dt = m.date_utc.unwrap_or(now);
        sqlx::query(
            "INSERT INTO chat_center_mensajechat \
             (direccion, tipo, texto, media_url, media_caption, id_mensaje_externo, \
              estado_envio, error_detalle, remitente_nombre, fecha, raw_payload, conversacion_id, origen_respuesta) \
             VALUES (?, 'text', ?, '', '', ?, ?, '', ?, ?, ?, ?, 'human')",
        )
        .bind(if is_out { "saliente" } else { "entrante" })
        .bind(text)
        .bind(&ext_key)
        .bind(if is_out { "enviado" } else { "recibido" })
        .bind(&sender_disp)
        .bind(dt)
        .bind(&m.raw_json)
        .bind(conv_id)
        .execute(pool)
        .await?;
        inserted += 1;
    }
    if inserted > 0 {
        if let Some(last) = msgs.last() {
            let dt = last.date_utc.unwrap_or(now);
            let _ = sqlx::query(
                "UPDATE chat_center_conversacionchat \
                 SET ultimo_mensaje_texto = ?, fecha_ultimo_mensaje = GREATEST(COALESCE(fecha_ultimo_mensaje, ?), ?), actualizado_en = NOW(6) \
                 WHERE id = ?",
            )
            .bind(last.text.trim())
            .bind(dt)
            .bind(dt)
            .bind(conv_id)
            .execute(pool)
            .await;
        }
    }
    Ok(inserted)
}

#[derive(Debug, Clone, Serialize)]
pub struct ChatMlContext {
    pub tipo: String,
    pub ml_item_id: String,
    pub ml_order_id: String,
    pub ml_claim_id: String,
    pub item_title: String,
    pub modelo_id: Option<i64>,
    pub modelo_nombre: String,
    pub color: String,
    pub talle: String,
    pub imagen_url: String,
    pub precio_lista_ars: Option<Decimal>,
    pub stock_local: i64,
    pub pedido_id: Option<i64>,
    pub estado_envio: String,
    pub monto_total_ars: Option<Decimal>,
    pub cliente_nombre: String,
    pub buyer_nickname: String,
    pub fecha_venta: String,
    pub fecha_envio: String,
    pub tracking: String,
    pub claim_status: String,
    pub claim_type: String,
}

/// Obtiene el contexto directo del producto/orden de Mercado Libre vinculado a una conversación.
pub async fn chat_get_ml_context(pool: &MySqlPool, conv_id: i64) -> Result<Option<ChatMlContext>> {
    let conv = sqlx::query(
        "SELECT canal, identificador_externo, COALESCE(nombre_contacto, '') AS nombre_contacto, \
                COALESCE(contacto_identificador, '') AS contacto_identificador, \
                COALESCE(ml_item_id, '') AS ml_item_id, \
                COALESCE(ml_order_id, '') AS ml_order_id, COALESCE(ml_claim_id, '') AS ml_claim_id, \
                ml_question_id, pedido_id \
         FROM chat_center_conversacionchat WHERE id = ?",
    )
    .bind(conv_id)
    .fetch_optional(pool)
    .await?;

    let Some(r) = conv else {
        return Ok(None);
    };
    let canal: String = r.get("canal");
    let canal_l = canal.to_ascii_lowercase();
    if !canal_l.starts_with("ml_") && canal_l != "mercadolibre" {
        return Ok(None);
    }

    let conv_nombre: String = r.try_get("nombre_contacto").unwrap_or_default();
    let conv_contacto_id: String = r.try_get("contacto_identificador").unwrap_or_default();
    let buyer_nickname = if !conv_contacto_id.is_empty() && !conv_contacto_id.chars().all(|ch| ch.is_ascii_digit()) {
        conv_contacto_id
    } else {
        String::new()
    };
    let mut ml_item_id: String = r.get("ml_item_id");
    let ml_order_id: String = r.get("ml_order_id");
    let ml_claim_id: String = r.get("ml_claim_id");
    let ml_q_id: Option<i64> = r.get("ml_question_id");
    let pedido_id: Option<i64> = r.get("pedido_id");
    let mut item_title = String::new();

    if let Some(qpk) = ml_q_id {
        if let Ok(Some(qr)) = sqlx::query(
            "SELECT ml_item_id, COALESCE(ml_item_title, '') AS t FROM ventas_mlquestion WHERE id = ?",
        )
        .bind(qpk)
        .fetch_optional(pool)
        .await
        {
            if ml_item_id.is_empty() {
                ml_item_id = qr.get("ml_item_id");
            }
            item_title = qr.get("t");
        }
    }

    // Buscar modelo vinculado vía ventas_modelomercadolibre
    let mut modelo_id = None;
    let mut modelo_nombre = String::new();
    let mut color = String::new();
    let mut talle = String::new();
    let mut imagen_url = String::new();
    let mut precio_lista_ars = None;
    let mut stock_local = 0i64;

    if !ml_item_id.is_empty() {
        if let Ok(Some(mr)) = sqlx::query(
            "SELECT m.id, m.nombre, m.color, m.talle, m.precio_lista, COALESCE(m.imagen, '') AS imagen \
             FROM ventas_modelomercadolibre vml \
             JOIN produccion_modelo m ON m.id = vml.modelo_id \
             WHERE vml.ml_item_id = ? AND m.is_deleted = 0 LIMIT 1",
        )
        .bind(&ml_item_id)
        .fetch_optional(pool)
        .await
        {
            let mid: i64 = mr.get("id");
            modelo_id = Some(mid);
            modelo_nombre = mr.get("nombre");
            color = mr.get("color");
            talle = mr.get("talle");
            let img: String = mr.get("imagen");
            imagen_url = if img.is_empty() || img.starts_with('/') || img.starts_with("http") {
                img
            } else {
                format!("/media/{img}")
            };
            precio_lista_ars = Some(mr.get("precio_lista"));
            stock_local = sqlx::query_scalar::<_, i64>(
                "SELECT COUNT(*) FROM produccion_unidadfisica \
                 WHERE modelo_id = ? AND is_deleted = 0 AND estado_produccion = 'STOCK' \
                 AND deposito_id IS NULL AND pedido_id IS NULL",
            )
            .bind(mid)
            .fetch_one(pool)
            .await
            .unwrap_or(0);
        }
    }

    let mut estado_envio = String::new();
    let mut monto_total_ars = None;
    let mut cliente_nombre = String::new();
    let mut fecha_venta = String::new();
    let mut fecha_envio = String::new();
    let mut tracking = String::new();
    let mut claim_status = String::new();
    let mut claim_type = String::new();
    let mut pedido_id = pedido_id;

    // Si es un reclamo, enriquecer estado/tipo/pedido desde ventas_mlorderclaim
    if !ml_claim_id.is_empty() {
        if let Ok(Some(cr)) = sqlx::query(
            "SELECT claim_type, status, pedido_id, DATE_FORMAT(COALESCE(date_created, created_at), '%d/%m/%Y %H:%i') AS f \
             FROM ventas_mlorderclaim WHERE ml_claim_id = ? LIMIT 1",
        )
        .bind(&ml_claim_id)
        .fetch_optional(pool)
        .await
        {
            claim_type = cr.try_get("claim_type").unwrap_or_default();
            claim_status = cr.try_get("status").unwrap_or_default();
            if pedido_id.is_none() {
                pedido_id = cr.try_get::<Option<i64>, _>("pedido_id").ok().flatten();
            }
            if fecha_venta.is_empty() {
                fecha_venta = cr.try_get("f").unwrap_or_default();
            }
        }
    }

    if let Some(pid) = pedido_id {
        if let Ok(Some(pr)) = sqlx::query(
            "SELECT COALESCE(p.estado_envio, '') AS estado_envio, p.monto_total, \
                    COALESCE(NULLIF(cl.nombre, ''), NULLIF(p.nombre_comprador, ''), '') AS cliente_nombre, \
                    DATE_FORMAT(p.fecha_creacion, '%d/%m/%Y %H:%i') AS fecha_venta \
             FROM ventas_pedido p \
             LEFT JOIN ventas_cliente cl ON cl.id = p.cliente_id \
             WHERE p.id = ? LIMIT 1",
        )
        .bind(pid)
        .fetch_optional(pool)
        .await
        {
            estado_envio = pr.get("estado_envio");
            monto_total_ars = Some(pr.get("monto_total"));
            cliente_nombre = pr.try_get("cliente_nombre").unwrap_or_default();
            let fv: String = pr.try_get("fecha_venta").unwrap_or_default();
            if !fv.is_empty() {
                fecha_venta = fv;
            }
        }

        // Fecha de envío y tracking desde ventas_movimientoenvio
        if let Ok(Some(mr)) = sqlx::query(
            "SELECT DATE_FORMAT(COALESCE(fecha_envio, creado_en), '%d/%m/%Y %H:%i') AS f_env, \
                    COALESCE(codigo_seguimiento, '') AS trk \
             FROM ventas_movimientoenvio WHERE pedido_id = ? ORDER BY id DESC LIMIT 1",
        )
        .bind(pid)
        .fetch_optional(pool)
        .await
        {
            fecha_envio = mr.try_get("f_env").unwrap_or_default();
            tracking = mr.try_get("trk").unwrap_or_default();
        }

        // Si todavía no tenemos campera/modelo, buscarla primero desde ventas_detallepedido (incluye enviadas/cambiadas)
        // y luego fallback a produccion_unidadfisica.pedido_id
        if modelo_nombre.is_empty() {
            if let Ok(Some(ur)) = sqlx::query(
                "SELECT m.id, m.nombre, COALESCE(m.color, '') AS color, COALESCE(m.talle, '') AS talle, \
                        COALESCE(m.imagen, '') AS imagen, m.precio_lista \
                 FROM ventas_detallepedido dp \
                 JOIN produccion_unidadfisica u ON u.id = dp.unidad_fisica_id \
                 JOIN produccion_modelo m ON m.id = u.modelo_id \
                 WHERE dp.pedido_id = ? AND dp.is_deleted = 0 \
                 ORDER BY dp.id ASC LIMIT 1",
            )
            .bind(pid)
            .fetch_optional(pool)
            .await
            {
                modelo_id = Some(ur.get("id"));
                modelo_nombre = ur.get("nombre");
                color = ur.get("color");
                talle = ur.get("talle");
                let img: String = ur.get("imagen");
                imagen_url = if img.is_empty() || img.starts_with('/') || img.starts_with("http") {
                    img
                } else {
                    format!("/media/{img}")
                };
                precio_lista_ars = Some(ur.get("precio_lista"));
            } else if let Ok(Some(ur)) = sqlx::query(
                "SELECT m.id, m.nombre, COALESCE(m.color, '') AS color, COALESCE(m.talle, '') AS talle, \
                        COALESCE(m.imagen, '') AS imagen, m.precio_lista \
                 FROM produccion_unidadfisica u \
                 JOIN produccion_modelo m ON m.id = u.modelo_id \
                 WHERE u.pedido_id = ? LIMIT 1",
            )
            .bind(pid)
            .fetch_optional(pool)
            .await
            {
                modelo_id = Some(ur.get("id"));
                modelo_nombre = ur.get("nombre");
                color = ur.get("color");
                talle = ur.get("talle");
                let img: String = ur.get("imagen");
                imagen_url = if img.is_empty() || img.starts_with('/') || img.starts_with("http") {
                    img
                } else {
                    format!("/media/{img}")
                };
                precio_lista_ars = Some(ur.get("precio_lista"));
            }
        }
    }

    // Fallback final si todavía no hay item_title ni modelo_nombre pero sí ml_order_id
    if item_title.is_empty() && modelo_nombre.is_empty() && !ml_order_id.is_empty() {
        if let Ok(Some(pr)) = sqlx::query(
            "SELECT COALESCE(ml_item_id, '') AS mid, COALESCE(ml_item_title, '') AS t \
             FROM ventas_mlpendingitem WHERE ml_order_id = ? LIMIT 1",
        )
        .bind(&ml_order_id)
        .fetch_optional(pool)
        .await
        {
            if ml_item_id.is_empty() {
                ml_item_id = pr.try_get("mid").unwrap_or_default();
            }
            item_title = pr.try_get("t").unwrap_or_default();
        }
    }

    // Si ml_item_id recién se resolvió por fallback y falta imagen/modelo, buscar en ventas_modelomercadolibre
    if (modelo_nombre.is_empty() || imagen_url.is_empty()) && !ml_item_id.is_empty() {
        if let Ok(Some(mr)) = sqlx::query(
            "SELECT m.id, m.nombre, COALESCE(m.color, '') AS color, COALESCE(m.talle, '') AS talle, \
                    m.precio_lista, COALESCE(m.imagen, '') AS imagen \
             FROM ventas_modelomercadolibre vml \
             JOIN produccion_modelo m ON m.id = vml.modelo_id \
             WHERE vml.ml_item_id = ? AND m.is_deleted = 0 LIMIT 1",
        )
        .bind(&ml_item_id)
        .fetch_optional(pool)
        .await
        {
            if modelo_id.is_none() {
                modelo_id = Some(mr.get("id"));
            }
            if modelo_nombre.is_empty() {
                modelo_nombre = mr.get("nombre");
                color = mr.get("color");
                talle = mr.get("talle");
                precio_lista_ars = Some(mr.get("precio_lista"));
            }
            if imagen_url.is_empty() {
                let img: String = mr.get("imagen");
                imagen_url = if img.is_empty() || img.starts_with('/') || img.starts_with("http") {
                    img
                } else {
                    format!("/media/{img}")
                };
            }
        }
    }

    // Si cliente_nombre sigue vacío, usar nombre_contacto cuando no sea placeholder "Reclamo ML #..."
    if cliente_nombre.trim().is_empty() {
        let cn = conv_nombre.trim();
        if !cn.is_empty() && !cn.starts_with("Reclamo ML") {
            let cleaned = cn.split(" · Reclamo #").next().unwrap_or(cn).trim();
            if !cleaned.is_empty() {
                cliente_nombre = cleaned.to_string();
            }
        }
    }

    // Backfill silencioso de pedido_id si todavía no estaba guardado en la conversación
    if pedido_id.is_some() {
        let _ = sqlx::query(
            "UPDATE chat_center_conversacionchat SET pedido_id = COALESCE(pedido_id, ?) WHERE id = ? AND pedido_id IS NULL",
        )
        .bind(pedido_id)
        .bind(conv_id)
        .execute(pool)
        .await;
    }

    Ok(Some(ChatMlContext {
        tipo: canal_l,
        ml_item_id,
        ml_order_id,
        ml_claim_id,
        item_title,
        modelo_id,
        modelo_nombre,
        color,
        talle,
        imagen_url,
        precio_lista_ars,
        stock_local,
        pedido_id,
        estado_envio,
        monto_total_ars,
        cliente_nombre,
        buyer_nickname,
        fecha_venta,
        fecha_envio,
        tracking,
        claim_status,
        claim_type,
    }))
}

// ─── Reglas de Auto-Respuesta / MCP ───────────────────────────────────────────

#[derive(Debug, Clone, Serialize)]
pub struct AutoReplyRuleRow {
    pub id: i64,
    pub nombre: String,
    pub canal: String,
    pub keywords_csv: String,
    pub solo_fuera_horario: bool,
    pub hora_inicio: String,
    pub hora_fin: String,
    pub modo: String,
    pub respuesta_template: String,
    pub activo: bool,
}

pub async fn chat_list_autoreply_rules(pool: &MySqlPool) -> Result<Vec<AutoReplyRuleRow>> {
    let rows = sqlx::query(
        "SELECT id, nombre, canal, keywords_csv, solo_fuera_horario, hora_inicio, hora_fin, modo, respuesta_template, activo \
         FROM chat_center_autoreplyrule ORDER BY id ASC",
    )
    .fetch_all(pool)
    .await?;
    Ok(rows
        .into_iter()
        .map(|r| AutoReplyRuleRow {
            id: r.get("id"),
            nombre: r.get("nombre"),
            canal: r.get("canal"),
            keywords_csv: r.get("keywords_csv"),
            solo_fuera_horario: r.get::<i8, _>("solo_fuera_horario") != 0,
            hora_inicio: r.get("hora_inicio"),
            hora_fin: r.get("hora_fin"),
            modo: r.get("modo"),
            respuesta_template: r.get("respuesta_template"),
            activo: r.get::<i8, _>("activo") != 0,
        })
        .collect())
}

#[derive(Debug, Clone, Serialize)]
pub struct ChatAutoReplySuggestion {
    pub conversacion_id: i64,
    pub matched_rule: Option<String>,
    pub modo: String,
    pub auto_reply_enabled: bool,
    pub suggested_text: String,
}

pub async fn chat_sugerir_respuesta(
    pool: &MySqlPool,
    conv_id: i64,
) -> Result<ChatAutoReplySuggestion> {
    let conv = sqlx::query(
        "SELECT canal, COALESCE(ultimo_mensaje_texto, '') AS txt, auto_reply_enabled \
         FROM chat_center_conversacionchat WHERE id = ?",
    )
    .bind(conv_id)
    .fetch_optional(pool)
    .await?;
    let Some(r) = conv else {
        anyhow::bail!("Conversación #{conv_id} no encontrada");
    };
    let canal: String = r.get("canal");
    let canal_l = canal.to_ascii_lowercase();
    let ultimo: String = r.get("txt");
    let ultimo_l = ultimo.to_ascii_lowercase();
    let auto_enabled = r.get::<i8, _>("auto_reply_enabled") != 0;

    let ml_ctx = chat_get_ml_context(pool, conv_id).await.ok().flatten();
    let ctx_modelo = match &ml_ctx {
        Some(c) if !c.modelo_nombre.is_empty() => format!(
            "Tenemos el modelo {} ({}) a ${} con {} unidad(es) en stock inmediato.",
            c.modelo_nombre,
            c.color,
            c.precio_lista_ars.map(|d| d.round_dp(0).to_string()).unwrap_or_else(|| "-".into()),
            c.stock_local
        ),
        _ => "Trabajamos confección propia en cuero legítimo con stock inmediato y a pedido.".to_string(),
    };
    let ctx_envio = match &ml_ctx {
        Some(c) if !c.estado_envio.is_empty() => format!("Estado actual de tu envío: {}.", c.estado_envio),
        _ => "Despachamos en 24/48 hs hábiles por Correo Argentino o motomensajería en AMBA.".to_string(),
    };

    let rules = chat_list_autoreply_rules(pool).await.unwrap_or_default();
    let tz = chrono::FixedOffset::west_opt(3 * 3600).unwrap();
    let now_hhmm = chrono::Utc::now().with_timezone(&tz).format("%H:%M").to_string();

    for rule in rules.into_iter().filter(|x| x.activo) {
        if rule.canal != "todos" && !rule.canal.eq_ignore_ascii_case(&canal_l) {
            continue;
        }
        if rule.solo_fuera_horario && now_hhmm >= rule.hora_inicio && now_hhmm <= rule.hora_fin {
            continue;
        }
        let kws: Vec<&str> = rule
            .keywords_csv
            .split(',')
            .map(str::trim)
            .filter(|s| !s.is_empty())
            .collect();
        let matched = kws.is_empty() || kws.iter().any(|kw| ultimo_l.contains(&kw.to_ascii_lowercase()));
        if matched {
            let text = rule
                .respuesta_template
                .replace("{contexto_modelo}", &ctx_modelo)
                .replace("{contexto_envio}", &ctx_envio);
            return Ok(ChatAutoReplySuggestion {
                conversacion_id: conv_id,
                matched_rule: Some(rule.nombre),
                modo: rule.modo,
                auto_reply_enabled: auto_enabled,
                suggested_text: text,
            });
        }
    }

    Ok(ChatAutoReplySuggestion {
        conversacion_id: conv_id,
        matched_rule: None,
        modo: "suggest".to_string(),
        auto_reply_enabled: auto_enabled,
        suggested_text: format!(
            "¡Hola! Gracias por tu consulta en Koux. {ctx_modelo} ¿En qué te podemos ayudar?"
        ),
    })
}

/// Obtiene las ventas relevantes y el timeline cronológico real de un pedido vinculado a un chat
/// (Compra -> Pagos -> Cambios de estado / Empaquetado -> Envíos -> Reclamo ML -> Devolución / Cambio).
pub async fn chat_get_order_timeline(
    pool: &MySqlPool,
    conv_id: i64,
    pedido_id_opt: Option<i64>,
    cliente_id_opt: Option<i64>,
    ml_order_id: &str,
    selected_pedido_id: Option<i64>,
) -> Result<Option<serde_json::Value>> {
    // 1. Resolver pedido_id desde vínculo externo ML si falta
    let mut resolved_pedido_id = pedido_id_opt;
    if resolved_pedido_id.is_none() && !ml_order_id.trim().is_empty() {
        resolved_pedido_id = sqlx::query_scalar::<_, i64>(
            "SELECT pedido_id FROM ventas_pedidoexternovinculo WHERE external_id = ? LIMIT 1",
        )
        .bind(ml_order_id.trim())
        .fetch_optional(pool)
        .await
        .ok()
        .flatten();
    }
    if resolved_pedido_id.is_none() && !ml_order_id.trim().is_empty() {
        resolved_pedido_id = sqlx::query_scalar::<_, i64>(
            "SELECT pedido_id FROM ventas_mlorderclaim WHERE ml_order_id = ? AND pedido_id IS NOT NULL LIMIT 1",
        )
        .bind(ml_order_id.trim())
        .fetch_optional(pool)
        .await
        .ok()
        .flatten();
    }

    // 2. Resolver cliente_id desde el pedido si no está vinculado directamente en el chat
    let mut resolved_cliente_id = cliente_id_opt;
    if resolved_cliente_id.is_none() {
        if let Some(pid) = resolved_pedido_id {
            resolved_cliente_id = sqlx::query_scalar::<_, i64>(
                "SELECT cliente_id FROM ventas_pedido WHERE id = ? AND cliente_id IS NOT NULL LIMIT 1",
            )
            .bind(pid)
            .fetch_optional(pool)
            .await
            .ok()
            .flatten();
        }
    }

    // 3. Cargar ventas relevantes (pedidos del cliente + el pedido vinculado)
    let mut ventas_rows = if let Some(cid) = resolved_cliente_id {
        sqlx::query(
            "SELECT p.id, DATE_FORMAT(p.fecha_creacion, '%d/%m/%y') AS fecha_corta, \
                    p.monto_total, COALESCE(cv.nombre, '') AS canal_nombre, \
                    COALESCE(p.estado_envio, '') AS estado_envio, \
                    COALESCE(ep.nombre, '') AS estado_logistico, \
                    COALESCE((SELECT COALESCE(NULLIF(m.nombre, ''), dp.descripcion, '') FROM ventas_detallepedido dp LEFT JOIN produccion_unidadfisica uf ON uf.id = dp.unidad_fisica_id LEFT JOIN produccion_modelo m ON m.id = uf.modelo_id WHERE dp.pedido_id = p.id AND dp.is_deleted = 0 LIMIT 1), '') AS producto \
             FROM ventas_pedido p \
             LEFT JOIN ventas_canalventa cv ON cv.id = p.canal_id \
             LEFT JOIN ventas_estadopedido ep ON ep.id = p.estado_logistico_id \
             WHERE p.is_deleted = 0 AND (p.cliente_id = ? OR p.id = ?) \
             ORDER BY p.fecha_creacion DESC LIMIT 6",
        )
        .bind(cid)
        .bind(resolved_pedido_id.unwrap_or(0))
        .fetch_all(pool)
        .await
        .unwrap_or_default()
    } else if let Some(pid) = resolved_pedido_id {
        sqlx::query(
            "SELECT p.id, DATE_FORMAT(p.fecha_creacion, '%d/%m/%y') AS fecha_corta, \
                    p.monto_total, COALESCE(cv.nombre, '') AS canal_nombre, \
                    COALESCE(p.estado_envio, '') AS estado_envio, \
                    COALESCE(ep.nombre, '') AS estado_logistico, \
                    COALESCE((SELECT COALESCE(NULLIF(m.nombre, ''), dp.descripcion, '') FROM ventas_detallepedido dp LEFT JOIN produccion_unidadfisica uf ON uf.id = dp.unidad_fisica_id LEFT JOIN produccion_modelo m ON m.id = uf.modelo_id WHERE dp.pedido_id = p.id AND dp.is_deleted = 0 LIMIT 1), '') AS producto \
             FROM ventas_pedido p \
             LEFT JOIN ventas_canalventa cv ON cv.id = p.canal_id \
             LEFT JOIN ventas_estadopedido ep ON ep.id = p.estado_logistico_id \
             WHERE p.is_deleted = 0 AND p.id = ? LIMIT 1",
        )
        .bind(pid)
        .fetch_all(pool)
        .await
        .unwrap_or_default()
    } else {
        Vec::new()
    };

    // Si tampoco hay pedido local pero sí hay ml_claim_id en la conversación, igual armamos timeline del reclamo
    let active_pedido_id = selected_pedido_id
        .filter(|sp| ventas_rows.iter().any(|r| r.get::<i64, _>("id") == *sp))
        .or(resolved_pedido_id)
        .or_else(|| ventas_rows.first().map(|r| r.get::<i64, _>("id")));

    let ventas_relevantes: Vec<serde_json::Value> = ventas_rows
        .drain(..)
        .map(|r| {
            let pid = r.get::<i64, _>("id");
            let monto: f64 = r
                .try_get::<rust_decimal::Decimal, _>("monto_total")
                .ok()
                .and_then(|d| d.to_string().parse::<f64>().ok())
                .unwrap_or(0.0);
            serde_json::json!({
                "id": pid,
                "fecha": r.try_get::<String, _>("fecha_corta").unwrap_or_default(),
                "monto": monto.round() as i64,
                "canal_nombre": r.try_get::<String, _>("canal_nombre").unwrap_or_default(),
                "estado_envio": r.try_get::<String, _>("estado_envio").unwrap_or_default(),
                "estado_logistico": r.try_get::<String, _>("estado_logistico").unwrap_or_default(),
                "producto": r.try_get::<String, _>("producto").unwrap_or_default(),
                "active": Some(pid) == active_pedido_id,
            })
        })
        .collect();

    let mut raw_events: Vec<(String, serde_json::Value)> = Vec::new();

    if let Some(pid) = active_pedido_id {
        // Evento 1: Compra
        if let Ok(Some(pr)) = sqlx::query(
            "SELECT DATE_FORMAT(p.fecha_creacion, '%Y-%m-%d %H:%i:%s') AS sort_ts, \
                    DATE_FORMAT(p.fecha_creacion, '%d/%m %H:%i') AS fecha_lbl, \
                    p.monto_total, COALESCE(cv.nombre, 'Venta') AS canal_nombre, \
                    COALESCE(p.estado_envio, '') AS estado_envio \
             FROM ventas_pedido p \
             LEFT JOIN ventas_canalventa cv ON cv.id = p.canal_id \
             WHERE p.id = ? LIMIT 1",
        )
        .bind(pid)
        .fetch_optional(pool)
        .await
        {
            let sort_ts: String = pr.try_get("sort_ts").unwrap_or_default();
            let fecha_lbl: String = pr.try_get("fecha_lbl").unwrap_or_default();
            let monto: f64 = pr
                .try_get::<rust_decimal::Decimal, _>("monto_total")
                .ok()
                .and_then(|d| d.to_string().parse::<f64>().ok())
                .unwrap_or(0.0);
            let canal_nom: String = pr.try_get("canal_nombre").unwrap_or_default();
            raw_events.push((
                sort_ts,
                serde_json::json!({
                    "tipo": "compra",
                    "label": format!("Compra #{pid}"),
                    "detalle": format!("{canal_nom} · ${}", monto.round() as i64),
                    "fecha": fecha_lbl,
                    "icono": "fas fa-shopping-bag",
                    "color": "emerald",
                }),
            ));
        }

        // Evento 2: Pagos / señas
        let pagos = sqlx::query(
            "SELECT DATE_FORMAT(fecha, '%Y-%m-%d %H:%i:%s') AS sort_ts, \
                    DATE_FORMAT(fecha, '%d/%m') AS fecha_lbl, \
                    monto, COALESCE(moneda, 'ARS') AS moneda \
             FROM ventas_pagopedido WHERE pedido_id = ? ORDER BY fecha ASC LIMIT 6",
        )
        .bind(pid)
        .fetch_all(pool)
        .await
        .unwrap_or_default();
        for pg in pagos {
            let sort_ts: String = pg.try_get("sort_ts").unwrap_or_default();
            let fecha_lbl: String = pg.try_get("fecha_lbl").unwrap_or_default();
            let monto: f64 = pg
                .try_get::<rust_decimal::Decimal, _>("monto")
                .ok()
                .and_then(|d| d.to_string().parse::<f64>().ok())
                .unwrap_or(0.0);
            let mon: String = pg.try_get("moneda").unwrap_or_else(|_| "ARS".into());
            raw_events.push((
                sort_ts,
                serde_json::json!({
                    "tipo": "pago",
                    "label": "Pago",
                    "detalle": format!("{mon} {}", monto.round() as i64),
                    "fecha": fecha_lbl,
                    "icono": "fas fa-dollar-sign",
                    "color": "blue",
                }),
            ));
        }

        // Evento 3: Cambios de estado (ventas_historicalpedido deduplicado consecutivo)
        let hist = sqlx::query(
            "SELECT DATE_FORMAT(h.history_date, '%Y-%m-%d %H:%i:%s') AS sort_ts, \
                    DATE_FORMAT(h.history_date, '%d/%m %H:%i') AS fecha_lbl, \
                    COALESCE(ep.nombre, '') AS estado_nom, \
                    COALESCE(h.estado_envio, '') AS env_st \
             FROM ventas_historicalpedido h \
             LEFT JOIN ventas_estadopedido ep ON ep.id = h.estado_logistico_id \
             WHERE h.id = ? \
             ORDER BY h.history_date ASC LIMIT 30",
        )
        .bind(pid)
        .fetch_all(pool)
        .await
        .unwrap_or_default();
        let mut last_state = String::new();
        for h in hist {
            let est_nom: String = h.try_get("estado_nom").unwrap_or_default();
            let env_st: String = h.try_get("env_st").unwrap_or_default();
            let key = if !est_nom.is_empty() { est_nom.clone() } else { env_st.clone() };
            if key.is_empty() || key == last_state {
                continue;
            }
            last_state = key.clone();
            let sort_ts: String = h.try_get("sort_ts").unwrap_or_default();
            let fecha_lbl: String = h.try_get("fecha_lbl").unwrap_or_default();
            let kl = key.to_ascii_lowercase();
            let (icono, color) = if kl.contains("devol") || kl.contains("cambio") || kl.contains("reclam") {
                ("fas fa-undo-alt", "rose")
            } else if kl.contains("empaq") || kl.contains("embal") {
                ("fas fa-box", "indigo")
            } else if kl.contains("envi") || kl.contains("despach") || kl.contains("entreg") {
                ("fas fa-truck", "sky")
            } else {
                ("fas fa-sync-alt", "amber")
            };
            raw_events.push((
                sort_ts,
                serde_json::json!({
                    "tipo": "estado",
                    "label": key,
                    "detalle": "",
                    "fecha": fecha_lbl,
                    "icono": icono,
                    "color": color,
                }),
            ));
        }

        // Evento 4: Movimientos de envío / tracking
        let movs = sqlx::query(
            "SELECT DATE_FORMAT(fecha, '%Y-%m-%d %H:%i:%s') AS sort_ts, \
                    DATE_FORMAT(fecha, '%d/%m') AS fecha_lbl, \
                    COALESCE(estado, '') AS estado, COALESCE(tramo, '') AS tramo, \
                    COALESCE(numero_seguimiento, '') AS tracking \
             FROM ventas_movimientoenvio WHERE pedido_id = ? ORDER BY fecha ASC LIMIT 10",
        )
        .bind(pid)
        .fetch_all(pool)
        .await
        .unwrap_or_default();
        for mv in movs {
            let sort_ts: String = mv.try_get("sort_ts").unwrap_or_default();
            let fecha_lbl: String = mv.try_get("fecha_lbl").unwrap_or_default();
            let est: String = mv.try_get("estado").unwrap_or_default();
            let tr: String = mv.try_get("tramo").unwrap_or_default();
            let trk: String = mv.try_get("tracking").unwrap_or_default();
            let est_l = format!("{est} {tr}").to_ascii_lowercase();
            let color = if est_l.contains("devol") || est_l.contains("rechaz") { "rose" } else { "sky" };
            let lbl = if !est.is_empty() { format!("Envío: {est}") } else { format!("Envío: {tr}") };
            raw_events.push((
                sort_ts,
                serde_json::json!({
                    "tipo": "envio",
                    "label": lbl,
                    "detalle": if !trk.is_empty() { format!("#{trk}") } else { tr },
                    "fecha": fecha_lbl,
                    "icono": "fas fa-truck",
                    "color": color,
                }),
            ));
        }
    }

    // Evento 5: Reclamos ML (por pedido_id, ml_order_id o ml_claim_id de la conversación)
    let claims = sqlx::query(
        "SELECT DATE_FORMAT(COALESCE(date_created, created_at), '%Y-%m-%d %H:%i:%s') AS sort_ts, \
                DATE_FORMAT(COALESCE(date_created, created_at), '%d/%m %H:%i') AS fecha_lbl, \
                COALESCE(ml_claim_id, '') AS ml_claim_id, \
                COALESCE(claim_type, '') AS claim_type, \
                COALESCE(status, '') AS status \
         FROM ventas_mlorderclaim \
         WHERE (? > 0 AND pedido_id = ?) \
            OR (? != '' AND ml_order_id = ?) \
            OR ml_claim_id = COALESCE((SELECT ml_claim_id FROM chat_center_conversacionchat WHERE id = ? LIMIT 1), '') \
         ORDER BY COALESCE(date_created, created_at) ASC LIMIT 6",
    )
    .bind(active_pedido_id.unwrap_or(0))
    .bind(active_pedido_id.unwrap_or(0))
    .bind(ml_order_id)
    .bind(ml_order_id)
    .bind(conv_id)
    .fetch_all(pool)
    .await
    .unwrap_or_default();
    for cl in claims {
        let sort_ts: String = cl.try_get("sort_ts").unwrap_or_default();
        let fecha_lbl: String = cl.try_get("fecha_lbl").unwrap_or_default();
        let cid: String = cl.try_get("ml_claim_id").unwrap_or_default();
        let ctype: String = cl.try_get("claim_type").unwrap_or_default();
        let cst: String = cl.try_get("status").unwrap_or_default();
        if cid.is_empty() {
            continue;
        }
        let type_lbl = match ctype.as_str() {
            "returns" => "Devolución",
            "cancel_purchase" => "Cancelación",
            "mediations" => "Mediación",
            _ => "Reclamo",
        };
        let is_closed = cst.eq_ignore_ascii_case("closed");
        raw_events.push((
            sort_ts,
            serde_json::json!({
                "tipo": "reclamo",
                "label": if is_closed { format!("{type_lbl} cerrado") } else { format!("{type_lbl} abierto") },
                "detalle": format!("#{cid}"),
                "fecha": fecha_lbl,
                "icono": if is_closed { "fas fa-check-circle" } else { "fas fa-exclamation-triangle" },
                "color": if is_closed { "emerald" } else { "rose" },
            }),
        ));
    }

    if ventas_relevantes.is_empty() && raw_events.is_empty() {
        return Ok(None);
    }

    raw_events.sort_by(|a, b| a.0.cmp(&b.0));
    let eventos: Vec<serde_json::Value> = raw_events.into_iter().map(|(_, v)| v).collect();

    Ok(Some(serde_json::json!({
        "active_pedido_id": active_pedido_id,
        "ventas_relevantes": ventas_relevantes,
        "eventos": eventos,
    })))
}

