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

    Ok(ChatBandejaResumen {
        total_conversaciones,
        total_mensajes,
        configuraciones_meta,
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

        let mut tx = pool.begin().await?;
        let existing_conv: Option<i64> = sqlx::query_scalar(
            "SELECT id FROM chat_center_conversacionchat WHERE canal = ? AND identificador_externo = ? LIMIT 1",
        )
        .bind(&m.canal)
        .bind(&m.identificador_externo)
        .fetch_optional(&mut *tx)
        .await?;

        let conv_id = if let Some(cid) = existing_conv {
            sqlx::query(
                "UPDATE chat_center_conversacionchat \
                 SET no_leido = 1, cantidad_no_leidos = cantidad_no_leidos + 1, \
                     ultimo_mensaje_texto = ?, fecha_ultimo_mensaje = ?, actualizado_en = ? \
                 WHERE id = ?",
            )
            .bind(&m.texto)
            .bind(now)
            .bind(now)
            .bind(cid)
            .execute(&mut *tx)
            .await?;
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
                 VALUES (?, ?, ?, ?, 'ABIERTO', 0, 1, 1, ?, ?, '', '{}', ?, ?, NULL, NULL, NULL, NULL)",
            )
            .bind(&m.canal)
            .bind(&m.identificador_externo)
            .bind(&nombre)
            .bind(&m.identificador_externo)
            .bind(&m.texto)
            .bind(now)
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
             VALUES ('ENTRANTE', ?, ?, '', '', ?, 'RECIBIDO', '', ?, ?, ?, ?, NULL)",
        )
        .bind(&m.tipo)
        .bind(&m.texto)
        .bind(&m.id_mensaje_externo)
        .bind(&m.nombre_contacto)
        .bind(now)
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
