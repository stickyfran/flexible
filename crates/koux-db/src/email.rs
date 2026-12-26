use anyhow::Result;
use chrono::NaiveDateTime;
use serde::{Deserialize, Serialize};
use sqlx::{MySqlPool, Row};

/// Crea las tablas propias del cliente de email (idempotente).
/// Completamente separadas de `chat_center_conversacionchat` y `notificaciones_notificacion`.
pub async fn ensure_email_schema(pool: &MySqlPool) -> Result<()> {
    sqlx::query(
        "CREATE TABLE IF NOT EXISTS email_cuenta ( \
            id INT AUTO_INCREMENT PRIMARY KEY, \
            nombre VARCHAR(120) NOT NULL DEFAULT '', \
            email VARCHAR(255) NOT NULL DEFAULT '', \
            imap_host VARCHAR(255) NOT NULL DEFAULT '', \
            imap_port INT NOT NULL DEFAULT 993, \
            imap_tls VARCHAR(20) NOT NULL DEFAULT 'tls', \
            imap_user VARCHAR(255) NOT NULL DEFAULT '', \
            imap_password VARCHAR(512) NOT NULL DEFAULT '', \
            smtp_host VARCHAR(255) NOT NULL DEFAULT '', \
            smtp_port INT NOT NULL DEFAULT 587, \
            smtp_tls VARCHAR(20) NOT NULL DEFAULT 'starttls', \
            smtp_user VARCHAR(255) NOT NULL DEFAULT '', \
            smtp_password VARCHAR(512) NOT NULL DEFAULT '', \
            activa TINYINT(1) NOT NULL DEFAULT 1, \
            ultimo_uid_inbox INT UNSIGNED NOT NULL DEFAULT 0, \
            ultimo_sync DATETIME(6) NULL, \
            ultimo_error TEXT NOT NULL, \
            creado_en DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6), \
            actualizado_en DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6) \
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    )
    .execute(pool)
    .await?;

    sqlx::query(
        "CREATE TABLE IF NOT EXISTS email_mensaje ( \
            id BIGINT AUTO_INCREMENT PRIMARY KEY, \
            cuenta_id INT NOT NULL, \
            carpeta VARCHAR(20) NOT NULL DEFAULT 'INBOX', \
            uid_imap INT UNSIGNED NOT NULL DEFAULT 0, \
            message_id VARCHAR(255) NOT NULL DEFAULT '', \
            in_reply_to VARCHAR(255) NOT NULL DEFAULT '', \
            thread_key VARCHAR(255) NOT NULL DEFAULT '', \
            direccion VARCHAR(20) NOT NULL DEFAULT 'entrante', \
            de_nombre VARCHAR(255) NOT NULL DEFAULT '', \
            de_email VARCHAR(255) NOT NULL DEFAULT '', \
            para_emails TEXT NOT NULL, \
            cc_emails TEXT NOT NULL, \
            asunto VARCHAR(500) NOT NULL DEFAULT '', \
            snippet VARCHAR(300) NOT NULL DEFAULT '', \
            cuerpo_texto LONGTEXT NOT NULL, \
            cuerpo_html LONGTEXT NOT NULL, \
            adjuntos_json TEXT NOT NULL, \
            leido TINYINT(1) NOT NULL DEFAULT 0, \
            destacado TINYINT(1) NOT NULL DEFAULT 0, \
            estado_envio VARCHAR(30) NOT NULL DEFAULT 'recibido', \
            error_detalle TEXT NOT NULL, \
            fecha DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6), \
            cliente_id BIGINT NULL, \
            creado_en DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6), \
            KEY idx_email_cuenta_carpeta_fecha (cuenta_id, carpeta, fecha), \
            KEY idx_email_cuenta_carpeta_uid (cuenta_id, carpeta, uid_imap), \
            KEY idx_email_cuenta_msgid (cuenta_id, message_id(120)), \
            KEY idx_email_cliente (cliente_id) \
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    )
    .execute(pool)
    .await?;

    Ok(())
}

#[derive(Debug, Clone, Serialize)]
pub struct EmailAccountPublic {
    pub id: i32,
    pub nombre: String,
    pub email: String,
    pub imap_host: String,
    pub imap_port: i32,
    pub imap_tls: String,
    pub imap_user: String,
    pub has_imap_password: bool,
    pub smtp_host: String,
    pub smtp_port: i32,
    pub smtp_tls: String,
    pub smtp_user: String,
    pub has_smtp_password: bool,
    pub activa: bool,
    pub ultimo_uid_inbox: u32,
    pub ultimo_sync: Option<String>,
    pub ultimo_error: String,
}

#[derive(Debug, Clone)]
pub struct EmailAccountFull {
    pub id: i32,
    pub nombre: String,
    pub email: String,
    pub imap_host: String,
    pub imap_port: i32,
    pub imap_tls: String,
    pub imap_user: String,
    pub imap_password: String,
    pub smtp_host: String,
    pub smtp_port: i32,
    pub smtp_tls: String,
    pub smtp_user: String,
    pub smtp_password: String,
    pub activa: bool,
    pub ultimo_uid_inbox: u32,
}

#[derive(Debug, Clone, Deserialize)]
pub struct EmailAccountUpsertInput {
    pub id: Option<i32>,
    pub nombre: String,
    pub email: String,
    pub imap_host: String,
    pub imap_port: Option<i32>,
    pub imap_tls: Option<String>,
    pub imap_user: Option<String>,
    pub imap_password: Option<String>,
    pub smtp_host: Option<String>,
    pub smtp_port: Option<i32>,
    pub smtp_tls: Option<String>,
    pub smtp_user: Option<String>,
    pub smtp_password: Option<String>,
    pub activa: Option<bool>,
}

#[derive(Debug, Clone)]
pub struct EmailFetchedInput {
    pub uid: u32,
    pub message_id: String,
    pub in_reply_to: String,
    pub from_name: String,
    pub from_email: String,
    pub to_emails: String,
    pub cc_emails: String,
    pub subject: String,
    pub snippet: String,
    pub body_text: String,
    pub body_html: String,
    pub adjuntos_json: String,
    pub seen: bool,
    pub date_utc: NaiveDateTime,
}

#[derive(Debug, Clone, Serialize)]
pub struct EmailFolderCounts {
    pub inbox_total: i64,
    pub inbox_unread: i64,
    pub sent_total: i64,
    pub starred_total: i64,
    pub archive_total: i64,
    pub trash_total: i64,
}

#[derive(Debug, Clone, Serialize)]
pub struct EmailMessageSummary {
    pub id: i64,
    pub cuenta_id: i32,
    pub cuenta_nombre: String,
    pub cuenta_email: String,
    pub carpeta: String,
    pub uid_imap: u32,
    pub direccion: String,
    pub de_nombre: String,
    pub de_email: String,
    pub para_emails: String,
    pub asunto: String,
    pub snippet: String,
    pub tiene_adjuntos: bool,
    pub adjuntos_count: usize,
    pub leido: bool,
    pub destacado: bool,
    pub estado_envio: String,
    pub fecha: String,
    pub cliente_id: Option<i64>,
    pub cliente_nombre: Option<String>,
}

#[derive(Debug, Clone, Serialize)]
pub struct EmailMessageDetail {
    pub id: i64,
    pub cuenta_id: i32,
    pub cuenta_nombre: String,
    pub cuenta_email: String,
    pub carpeta: String,
    pub uid_imap: u32,
    pub message_id: String,
    pub in_reply_to: String,
    pub thread_key: String,
    pub direccion: String,
    pub de_nombre: String,
    pub de_email: String,
    pub para_emails: String,
    pub cc_emails: String,
    pub asunto: String,
    pub snippet: String,
    pub cuerpo_texto: String,
    pub cuerpo_html: String,
    pub adjuntos: serde_json::Value,
    pub leido: bool,
    pub destacado: bool,
    pub estado_envio: String,
    pub error_detalle: String,
    pub fecha: String,
    pub cliente_id: Option<i64>,
    pub cliente_nombre: Option<String>,
}

#[derive(Debug, Clone, Default)]
pub struct EmailListFilter {
    pub cuenta_id: Option<i32>,
    pub carpeta: String,
    pub q: String,
    pub limit: i64,
    pub offset: i64,
}

#[derive(Debug, Clone, Serialize)]
pub struct EmailListResponse {
    pub messages: Vec<EmailMessageSummary>,
    pub counts: EmailFolderCounts,
}

#[derive(Debug, Clone, Serialize)]
pub struct EmailClienteSuggest {
    pub id: i64,
    pub nombre: String,
    pub email: String,
}

pub async fn email_list_accounts(pool: &MySqlPool) -> Result<Vec<EmailAccountPublic>> {
    let rows = sqlx::query(
        "SELECT id, nombre, email, imap_host, imap_port, imap_tls, imap_user, \
                (imap_password <> '') AS has_imap_pw, \
                smtp_host, smtp_port, smtp_tls, smtp_user, \
                (smtp_password <> '') AS has_smtp_pw, \
                activa, ultimo_uid_inbox, ultimo_sync, ultimo_error \
         FROM email_cuenta \
         ORDER BY id ASC",
    )
    .fetch_all(pool)
    .await?;

    let out = rows
        .into_iter()
        .map(|r| {
            let sync_dt: Option<NaiveDateTime> = r.try_get("ultimo_sync").ok().flatten();
            EmailAccountPublic {
                id: r.get("id"),
                nombre: r.try_get("nombre").unwrap_or_default(),
                email: r.try_get("email").unwrap_or_default(),
                imap_host: r.try_get("imap_host").unwrap_or_default(),
                imap_port: r.try_get("imap_port").unwrap_or(993),
                imap_tls: r.try_get("imap_tls").unwrap_or_else(|_| "tls".into()),
                imap_user: r.try_get("imap_user").unwrap_or_default(),
                has_imap_password: r.try_get::<i64, _>("has_imap_pw").unwrap_or(0) != 0,
                smtp_host: r.try_get("smtp_host").unwrap_or_default(),
                smtp_port: r.try_get("smtp_port").unwrap_or(587),
                smtp_tls: r.try_get("smtp_tls").unwrap_or_else(|_| "starttls".into()),
                smtp_user: r.try_get("smtp_user").unwrap_or_default(),
                has_smtp_password: r.try_get::<i64, _>("has_smtp_pw").unwrap_or(0) != 0,
                activa: r.try_get::<i8, _>("activa").unwrap_or(1) != 0,
                ultimo_uid_inbox: r.try_get("ultimo_uid_inbox").unwrap_or(0),
                ultimo_sync: sync_dt.map(|d| d.format("%Y-%m-%d %H:%M").to_string()),
                ultimo_error: r.try_get("ultimo_error").unwrap_or_default(),
            }
        })
        .collect();
    Ok(out)
}

pub async fn email_get_account_full(pool: &MySqlPool, id: i32) -> Result<Option<EmailAccountFull>> {
    let row = sqlx::query(
        "SELECT id, nombre, email, imap_host, imap_port, imap_tls, imap_user, imap_password, \
                smtp_host, smtp_port, smtp_tls, smtp_user, smtp_password, activa, ultimo_uid_inbox \
         FROM email_cuenta WHERE id = ? LIMIT 1",
    )
    .bind(id)
    .fetch_optional(pool)
    .await?;
    Ok(row.map(|r| EmailAccountFull {
        id: r.get("id"),
        nombre: r.try_get("nombre").unwrap_or_default(),
        email: r.try_get("email").unwrap_or_default(),
        imap_host: r.try_get("imap_host").unwrap_or_default(),
        imap_port: r.try_get("imap_port").unwrap_or(993),
        imap_tls: r.try_get("imap_tls").unwrap_or_else(|_| "tls".into()),
        imap_user: r.try_get("imap_user").unwrap_or_default(),
        imap_password: r.try_get("imap_password").unwrap_or_default(),
        smtp_host: r.try_get("smtp_host").unwrap_or_default(),
        smtp_port: r.try_get("smtp_port").unwrap_or(587),
        smtp_tls: r.try_get("smtp_tls").unwrap_or_else(|_| "starttls".into()),
        smtp_user: r.try_get("smtp_user").unwrap_or_default(),
        smtp_password: r.try_get("smtp_password").unwrap_or_default(),
        activa: r.try_get::<i8, _>("activa").unwrap_or(1) != 0,
        ultimo_uid_inbox: r.try_get("ultimo_uid_inbox").unwrap_or(0),
    }))
}

pub async fn email_list_active_accounts_full(pool: &MySqlPool) -> Result<Vec<EmailAccountFull>> {
    let rows = sqlx::query(
        "SELECT id, nombre, email, imap_host, imap_port, imap_tls, imap_user, imap_password, \
                smtp_host, smtp_port, smtp_tls, smtp_user, smtp_password, activa, ultimo_uid_inbox \
         FROM email_cuenta WHERE activa = 1 ORDER BY id ASC",
    )
    .fetch_all(pool)
    .await?;
    Ok(rows
        .into_iter()
        .map(|r| EmailAccountFull {
            id: r.get("id"),
            nombre: r.try_get("nombre").unwrap_or_default(),
            email: r.try_get("email").unwrap_or_default(),
            imap_host: r.try_get("imap_host").unwrap_or_default(),
            imap_port: r.try_get("imap_port").unwrap_or(993),
            imap_tls: r.try_get("imap_tls").unwrap_or_else(|_| "tls".into()),
            imap_user: r.try_get("imap_user").unwrap_or_default(),
            imap_password: r.try_get("imap_password").unwrap_or_default(),
            smtp_host: r.try_get("smtp_host").unwrap_or_default(),
            smtp_port: r.try_get("smtp_port").unwrap_or(587),
            smtp_tls: r.try_get("smtp_tls").unwrap_or_else(|_| "starttls".into()),
            smtp_user: r.try_get("smtp_user").unwrap_or_default(),
            smtp_password: r.try_get("smtp_password").unwrap_or_default(),
            activa: r.try_get::<i8, _>("activa").unwrap_or(1) != 0,
            ultimo_uid_inbox: r.try_get("ultimo_uid_inbox").unwrap_or(0),
        })
        .collect())
}

pub async fn email_upsert_account(pool: &MySqlPool, inp: &EmailAccountUpsertInput) -> Result<i32> {
    let nombre = inp.nombre.trim();
    let email = inp.email.trim();
    let imap_host = inp.imap_host.trim();
    let imap_port = inp.imap_port.unwrap_or(993);
    let imap_tls = inp
        .imap_tls
        .as_deref()
        .map(str::trim)
        .filter(|s| !s.is_empty())
        .unwrap_or("tls");
    let imap_user = inp
        .imap_user
        .as_deref()
        .map(str::trim)
        .filter(|s| !s.is_empty())
        .unwrap_or(email);
    let imap_pw = inp.imap_password.as_deref().unwrap_or("");
    let smtp_host = inp.smtp_host.as_deref().map(str::trim).unwrap_or("");
    let smtp_port = inp.smtp_port.unwrap_or(587);
    let smtp_tls = inp
        .smtp_tls
        .as_deref()
        .map(str::trim)
        .filter(|s| !s.is_empty())
        .unwrap_or("starttls");
    let smtp_user = inp
        .smtp_user
        .as_deref()
        .map(str::trim)
        .filter(|s| !s.is_empty())
        .unwrap_or(imap_user);
    let smtp_pw = inp.smtp_password.as_deref().unwrap_or("");
    let activa: i8 = if inp.activa.unwrap_or(true) { 1 } else { 0 };

    if let Some(id) = inp.id.filter(|&v| v > 0) {
        sqlx::query(
            "UPDATE email_cuenta \
             SET nombre = ?, email = ?, imap_host = ?, imap_port = ?, imap_tls = ?, imap_user = ?, \
                 imap_password = CASE WHEN ? <> '' THEN ? ELSE imap_password END, \
                 smtp_host = ?, smtp_port = ?, smtp_tls = ?, smtp_user = ?, \
                 smtp_password = CASE WHEN ? <> '' THEN ? ELSE smtp_password END, \
                 activa = ?, actualizado_en = NOW(6) \
             WHERE id = ?",
        )
        .bind(nombre)
        .bind(email)
        .bind(imap_host)
        .bind(imap_port)
        .bind(imap_tls)
        .bind(imap_user)
        .bind(imap_pw)
        .bind(imap_pw)
        .bind(smtp_host)
        .bind(smtp_port)
        .bind(smtp_tls)
        .bind(smtp_user)
        .bind(smtp_pw)
        .bind(smtp_pw)
        .bind(activa)
        .bind(id)
        .execute(pool)
        .await?;
        Ok(id)
    } else {
        let effective_smtp_pw = if smtp_pw.is_empty() { imap_pw } else { smtp_pw };
        let res = sqlx::query(
            "INSERT INTO email_cuenta \
             (nombre, email, imap_host, imap_port, imap_tls, imap_user, imap_password, \
              smtp_host, smtp_port, smtp_tls, smtp_user, smtp_password, activa, \
              ultimo_uid_inbox, ultimo_sync, ultimo_error, creado_en, actualizado_en) \
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, NULL, '', NOW(6), NOW(6))",
        )
        .bind(nombre)
        .bind(email)
        .bind(imap_host)
        .bind(imap_port)
        .bind(imap_tls)
        .bind(imap_user)
        .bind(imap_pw)
        .bind(smtp_host)
        .bind(smtp_port)
        .bind(smtp_tls)
        .bind(smtp_user)
        .bind(effective_smtp_pw)
        .bind(activa)
        .execute(pool)
        .await?;
        Ok(res.last_insert_id() as i32)
    }
}

pub async fn email_delete_account(pool: &MySqlPool, id: i32) -> Result<()> {
    sqlx::query("DELETE FROM email_mensaje WHERE cuenta_id = ?")
        .bind(id)
        .execute(pool)
        .await?;
    sqlx::query("DELETE FROM email_cuenta WHERE id = ?")
        .bind(id)
        .execute(pool)
        .await?;
    Ok(())
}

pub async fn email_update_sync_status(
    pool: &MySqlPool,
    cuenta_id: i32,
    ultimo_uid: Option<u32>,
    error_opt: Option<&str>,
) -> Result<()> {
    let err_s = error_opt.unwrap_or("");
    if let Some(uid) = ultimo_uid {
        sqlx::query(
            "UPDATE email_cuenta \
             SET ultimo_uid_inbox = GREATEST(ultimo_uid_inbox, ?), \
                 ultimo_sync = NOW(6), ultimo_error = ?, actualizado_en = NOW(6) \
             WHERE id = ?",
        )
        .bind(uid)
        .bind(err_s)
        .bind(cuenta_id)
        .execute(pool)
        .await?;
    } else {
        sqlx::query(
            "UPDATE email_cuenta \
             SET ultimo_sync = NOW(6), ultimo_error = ?, actualizado_en = NOW(6) \
             WHERE id = ?",
        )
        .bind(err_s)
        .bind(cuenta_id)
        .execute(pool)
        .await?;
    }
    Ok(())
}

async fn find_cliente_id_by_email(pool: &MySqlPool, email: &str) -> Option<i64> {
    let e = email.trim();
    if e.is_empty() {
        return None;
    }
    sqlx::query_scalar::<_, i64>(
        "SELECT id FROM ventas_cliente WHERE LOWER(email) = LOWER(?) AND is_deleted = 0 LIMIT 1",
    )
    .bind(e)
    .fetch_optional(pool)
    .await
    .ok()
    .flatten()
}

/// Inserta correos descargados de IMAP deduplicando por `(cuenta_id, carpeta, uid_imap)` o `(cuenta_id, message_id)`.
/// Nunca modifica `chat_center_*` ni `notificaciones_*`.
pub async fn email_upsert_fetched(
    pool: &MySqlPool,
    cuenta_id: i32,
    carpeta: &str,
    items: &[EmailFetchedInput],
) -> Result<usize> {
    let mut inserted = 0usize;
    for m in items {
        if m.uid > 0 {
            let exists_uid: i64 = sqlx::query_scalar(
                "SELECT COUNT(*) FROM email_mensaje WHERE cuenta_id = ? AND carpeta = ? AND uid_imap = ?",
            )
            .bind(cuenta_id)
            .bind(carpeta)
            .bind(m.uid)
            .fetch_one(pool)
            .await?;
            if exists_uid > 0 {
                continue;
            }
        }
        if !m.message_id.trim().is_empty() {
            let exists_mid: i64 = sqlx::query_scalar(
                "SELECT COUNT(*) FROM email_mensaje WHERE cuenta_id = ? AND message_id = ?",
            )
            .bind(cuenta_id)
            .bind(m.message_id.trim())
            .fetch_one(pool)
            .await?;
            if exists_mid > 0 {
                continue;
            }
        }

        let thread_key: String = if !m.in_reply_to.trim().is_empty() {
            m.in_reply_to.trim().chars().take(250).collect()
        } else if !m.message_id.trim().is_empty() {
            m.message_id.trim().chars().take(250).collect()
        } else {
            m.subject.chars().take(200).collect()
        };
        let asunto: String = m.subject.chars().take(490).collect();
        let snippet: String = m.snippet.chars().take(290).collect();
        let de_nombre: String = m.from_name.chars().take(250).collect();
        let de_email: String = m.from_email.chars().take(250).collect();
        let msg_id: String = m.message_id.chars().take(250).collect();
        let irt: String = m.in_reply_to.chars().take(250).collect();
        let cliente_id = find_cliente_id_by_email(pool, &m.from_email).await;
        let leido: i8 = if m.seen { 1 } else { 0 };

        sqlx::query(
            "INSERT INTO email_mensaje \
             (cuenta_id, carpeta, uid_imap, message_id, in_reply_to, thread_key, direccion, \
              de_nombre, de_email, para_emails, cc_emails, asunto, snippet, \
              cuerpo_texto, cuerpo_html, adjuntos_json, leido, destacado, estado_envio, \
              error_detalle, fecha, cliente_id, creado_en) \
             VALUES (?, ?, ?, ?, ?, ?, 'entrante', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 'recibido', '', ?, ?, NOW(6))",
        )
        .bind(cuenta_id)
        .bind(carpeta)
        .bind(m.uid)
        .bind(msg_id)
        .bind(irt)
        .bind(thread_key)
        .bind(de_nombre)
        .bind(de_email)
        .bind(&m.to_emails)
        .bind(&m.cc_emails)
        .bind(asunto)
        .bind(snippet)
        .bind(&m.body_text)
        .bind(&m.body_html)
        .bind(&m.adjuntos_json)
        .bind(leido)
        .bind(m.date_utc)
        .bind(cliente_id)
        .execute(pool)
        .await?;

        inserted += 1;
    }
    Ok(inserted)
}

#[derive(Debug, Clone)]
pub struct EmailInsertSentInput<'a> {
    pub cuenta_id: i32,
    pub message_id: &'a str,
    pub in_reply_to: &'a str,
    pub de_nombre: &'a str,
    pub de_email: &'a str,
    pub para_emails: &'a str,
    pub cc_emails: &'a str,
    pub asunto: &'a str,
    pub cuerpo_texto: &'a str,
    pub cuerpo_html: &'a str,
    pub estado_envio: &'a str,
    pub error_detalle: &'a str,
}

pub async fn email_insert_sent(pool: &MySqlPool, inp: EmailInsertSentInput<'_>) -> Result<i64> {
    let snippet: String = inp
        .cuerpo_texto
        .split_whitespace()
        .collect::<Vec<_>>()
        .join(" ")
        .chars()
        .take(240)
        .collect();
    let thread_key: String = if !inp.in_reply_to.trim().is_empty() {
        inp.in_reply_to.trim().chars().take(250).collect()
    } else if !inp.message_id.trim().is_empty() {
        inp.message_id.trim().chars().take(250).collect()
    } else {
        inp.asunto.chars().take(200).collect()
    };
    let first_to = inp
        .para_emails
        .split(',')
        .next()
        .unwrap_or("")
        .trim()
        .trim_matches(|c| c == '<' || c == '>');
    let cliente_id = find_cliente_id_by_email(pool, first_to).await;
    let res = sqlx::query(
        "INSERT INTO email_mensaje \
         (cuenta_id, carpeta, uid_imap, message_id, in_reply_to, thread_key, direccion, \
          de_nombre, de_email, para_emails, cc_emails, asunto, snippet, \
          cuerpo_texto, cuerpo_html, adjuntos_json, leido, destacado, estado_envio, \
          error_detalle, fecha, cliente_id, creado_en) \
         VALUES (?, 'SENT', 0, ?, ?, ?, 'saliente', ?, ?, ?, ?, ?, ?, ?, ?, '[]', 1, 0, ?, ?, NOW(6), ?, NOW(6))",
    )
    .bind(inp.cuenta_id)
    .bind(inp.message_id.chars().take(250).collect::<String>())
    .bind(inp.in_reply_to.chars().take(250).collect::<String>())
    .bind(thread_key)
    .bind(inp.de_nombre.chars().take(250).collect::<String>())
    .bind(inp.de_email.chars().take(250).collect::<String>())
    .bind(inp.para_emails)
    .bind(inp.cc_emails)
    .bind(inp.asunto.chars().take(490).collect::<String>())
    .bind(snippet)
    .bind(inp.cuerpo_texto)
    .bind(inp.cuerpo_html)
    .bind(inp.estado_envio)
    .bind(inp.error_detalle)
    .bind(cliente_id)
    .execute(pool)
    .await?;
    Ok(res.last_insert_id() as i64)
}

pub async fn email_list_messages(pool: &MySqlPool, filter: &EmailListFilter) -> Result<EmailListResponse> {
    use chrono::{DateTime, FixedOffset, Utc};
    let tz = FixedOffset::west_opt(3 * 3600).unwrap();
    let today_local = Utc::now().with_timezone(&tz).date_naive();

    let carpeta = match filter.carpeta.trim().to_ascii_uppercase().as_str() {
        "SENT" => "SENT",
        "STARRED" => "STARRED",
        "ARCHIVE" => "ARCHIVE",
        "TRASH" => "TRASH",
        _ => "INBOX",
    };
    let limit = filter.limit.clamp(1, 100);
    let offset = filter.offset.max(0);
    let q = filter.q.trim();
    let q_like = format!("%{q}%");
    let cid = filter.cuenta_id.unwrap_or(0);

    let where_folder = if carpeta == "STARRED" {
        "m.destacado = 1 AND m.carpeta <> 'TRASH'"
    } else {
        "m.carpeta = ?"
    };

    let sql = format!(
        "SELECT m.id, m.cuenta_id, COALESCE(c.nombre, '') AS cuenta_nombre, COALESCE(c.email, '') AS cuenta_email, \
                m.carpeta, m.uid_imap, m.direccion, m.de_nombre, m.de_email, m.para_emails, \
                m.asunto, m.snippet, m.adjuntos_json, m.leido, m.destacado, m.estado_envio, \
                m.fecha, m.cliente_id, cl.nombre AS cliente_nombre \
         FROM email_mensaje m \
         LEFT JOIN email_cuenta c ON c.id = m.cuenta_id \
         LEFT JOIN ventas_cliente cl ON cl.id = m.cliente_id \
         WHERE {where_folder} \
           AND (? = 0 OR m.cuenta_id = ?) \
           AND (? = '' OR m.asunto LIKE ? OR m.de_nombre LIKE ? OR m.de_email LIKE ? \
                OR m.para_emails LIKE ? OR m.snippet LIKE ? OR COALESCE(cl.nombre, '') LIKE ?) \
         ORDER BY m.fecha DESC, m.id DESC \
         LIMIT ? OFFSET ?"
    );

    let mut qb = sqlx::query(&sql);
    if carpeta != "STARRED" {
        qb = qb.bind(carpeta);
    }
    let rows = qb
        .bind(cid)
        .bind(cid)
        .bind(q)
        .bind(&q_like)
        .bind(&q_like)
        .bind(&q_like)
        .bind(&q_like)
        .bind(&q_like)
        .bind(&q_like)
        .bind(limit)
        .bind(offset)
        .fetch_all(pool)
        .await?;

    let messages = rows
        .into_iter()
        .map(|r| {
            let adj_raw: String = r.try_get("adjuntos_json").unwrap_or_else(|_| "[]".into());
            let adj_count = serde_json::from_str::<Vec<serde_json::Value>>(&adj_raw)
                .map(|v| v.len())
                .unwrap_or(0);
            let f: Option<NaiveDateTime> = r.try_get("fecha").ok().flatten();
            let fecha = f
                .map(|d| {
                    let loc = DateTime::<Utc>::from_naive_utc_and_offset(d, Utc).with_timezone(&tz);
                    if loc.date_naive() == today_local {
                        loc.format("%H:%M").to_string()
                    } else {
                        loc.format("%d/%m %H:%M").to_string()
                    }
                })
                .unwrap_or_default();
            EmailMessageSummary {
                id: r.get("id"),
                cuenta_id: r.get("cuenta_id"),
                cuenta_nombre: r.try_get("cuenta_nombre").unwrap_or_default(),
                cuenta_email: r.try_get("cuenta_email").unwrap_or_default(),
                carpeta: r.try_get("carpeta").unwrap_or_default(),
                uid_imap: r.try_get("uid_imap").unwrap_or(0),
                direccion: r.try_get("direccion").unwrap_or_default(),
                de_nombre: r.try_get("de_nombre").unwrap_or_default(),
                de_email: r.try_get("de_email").unwrap_or_default(),
                para_emails: r.try_get("para_emails").unwrap_or_default(),
                asunto: r.try_get("asunto").unwrap_or_default(),
                snippet: r.try_get("snippet").unwrap_or_default(),
                tiene_adjuntos: adj_count > 0,
                adjuntos_count: adj_count,
                leido: r.try_get::<i8, _>("leido").unwrap_or(0) != 0,
                destacado: r.try_get::<i8, _>("destacado").unwrap_or(0) != 0,
                estado_envio: r.try_get("estado_envio").unwrap_or_default(),
                fecha,
                cliente_id: r.try_get("cliente_id").ok().flatten(),
                cliente_nombre: r.try_get("cliente_nombre").ok().flatten(),
            }
        })
        .collect();

    let cr = sqlx::query(
        "SELECT \
            CAST(COALESCE(SUM(CASE WHEN carpeta = 'INBOX' THEN 1 ELSE 0 END), 0) AS SIGNED) AS inbox_total, \
            CAST(COALESCE(SUM(CASE WHEN carpeta = 'INBOX' AND leido = 0 THEN 1 ELSE 0 END), 0) AS SIGNED) AS inbox_unread, \
            CAST(COALESCE(SUM(CASE WHEN carpeta = 'SENT' THEN 1 ELSE 0 END), 0) AS SIGNED) AS sent_total, \
            CAST(COALESCE(SUM(CASE WHEN destacado = 1 AND carpeta <> 'TRASH' THEN 1 ELSE 0 END), 0) AS SIGNED) AS starred_total, \
            CAST(COALESCE(SUM(CASE WHEN carpeta = 'ARCHIVE' THEN 1 ELSE 0 END), 0) AS SIGNED) AS archive_total, \
            CAST(COALESCE(SUM(CASE WHEN carpeta = 'TRASH' THEN 1 ELSE 0 END), 0) AS SIGNED) AS trash_total \
         FROM email_mensaje \
         WHERE (? = 0 OR cuenta_id = ?)",
    )
    .bind(cid)
    .bind(cid)
    .fetch_one(pool)
    .await?;

    let counts = EmailFolderCounts {
        inbox_total: cr.try_get("inbox_total").unwrap_or(0),
        inbox_unread: cr.try_get("inbox_unread").unwrap_or(0),
        sent_total: cr.try_get("sent_total").unwrap_or(0),
        starred_total: cr.try_get("starred_total").unwrap_or(0),
        archive_total: cr.try_get("archive_total").unwrap_or(0),
        trash_total: cr.try_get("trash_total").unwrap_or(0),
    };

    Ok(EmailListResponse { messages, counts })
}

pub async fn email_get_message(pool: &MySqlPool, id: i64) -> Result<Option<EmailMessageDetail>> {
    use chrono::{DateTime, FixedOffset, Utc};
    let tz = FixedOffset::west_opt(3 * 3600).unwrap();

    let row = sqlx::query(
        "SELECT m.id, m.cuenta_id, COALESCE(c.nombre, '') AS cuenta_nombre, COALESCE(c.email, '') AS cuenta_email, \
                m.carpeta, m.uid_imap, m.message_id, m.in_reply_to, m.thread_key, m.direccion, \
                m.de_nombre, m.de_email, m.para_emails, m.cc_emails, m.asunto, m.snippet, \
                m.cuerpo_texto, m.cuerpo_html, m.adjuntos_json, m.leido, m.destacado, \
                m.estado_envio, m.error_detalle, m.fecha, m.cliente_id, cl.nombre AS cliente_nombre \
         FROM email_mensaje m \
         LEFT JOIN email_cuenta c ON c.id = m.cuenta_id \
         LEFT JOIN ventas_cliente cl ON cl.id = m.cliente_id \
         WHERE m.id = ? LIMIT 1",
    )
    .bind(id)
    .fetch_optional(pool)
    .await?;

    Ok(row.map(|r| {
        let adj_raw: String = r.try_get("adjuntos_json").unwrap_or_else(|_| "[]".into());
        let adjuntos = serde_json::from_str::<serde_json::Value>(&adj_raw)
            .unwrap_or_else(|_| serde_json::json!([]));
        let f: Option<NaiveDateTime> = r.try_get("fecha").ok().flatten();
        let fecha = f
            .map(|d| {
                DateTime::<Utc>::from_naive_utc_and_offset(d, Utc)
                    .with_timezone(&tz)
                    .format("%d/%m/%Y %H:%M")
                    .to_string()
            })
            .unwrap_or_default();
        EmailMessageDetail {
            id: r.get("id"),
            cuenta_id: r.get("cuenta_id"),
            cuenta_nombre: r.try_get("cuenta_nombre").unwrap_or_default(),
            cuenta_email: r.try_get("cuenta_email").unwrap_or_default(),
            carpeta: r.try_get("carpeta").unwrap_or_default(),
            uid_imap: r.try_get("uid_imap").unwrap_or(0),
            message_id: r.try_get("message_id").unwrap_or_default(),
            in_reply_to: r.try_get("in_reply_to").unwrap_or_default(),
            thread_key: r.try_get("thread_key").unwrap_or_default(),
            direccion: r.try_get("direccion").unwrap_or_default(),
            de_nombre: r.try_get("de_nombre").unwrap_or_default(),
            de_email: r.try_get("de_email").unwrap_or_default(),
            para_emails: r.try_get("para_emails").unwrap_or_default(),
            cc_emails: r.try_get("cc_emails").unwrap_or_default(),
            asunto: r.try_get("asunto").unwrap_or_default(),
            snippet: r.try_get("snippet").unwrap_or_default(),
            cuerpo_texto: r.try_get("cuerpo_texto").unwrap_or_default(),
            cuerpo_html: r.try_get("cuerpo_html").unwrap_or_default(),
            adjuntos,
            leido: r.try_get::<i8, _>("leido").unwrap_or(0) != 0,
            destacado: r.try_get::<i8, _>("destacado").unwrap_or(0) != 0,
            estado_envio: r.try_get("estado_envio").unwrap_or_default(),
            error_detalle: r.try_get("error_detalle").unwrap_or_default(),
            fecha,
            cliente_id: r.try_get("cliente_id").ok().flatten(),
            cliente_nombre: r.try_get("cliente_nombre").ok().flatten(),
        }
    }))
}

pub async fn email_set_read(pool: &MySqlPool, id: i64, leido: bool) -> Result<Option<(i32, String, u32)>> {
    let meta = sqlx::query_as::<_, (i32, String, u32)>(
        "SELECT cuenta_id, carpeta, uid_imap FROM email_mensaje WHERE id = ? LIMIT 1",
    )
    .bind(id)
    .fetch_optional(pool)
    .await?;
    if meta.is_some() {
        sqlx::query("UPDATE email_mensaje SET leido = ? WHERE id = ?")
            .bind(if leido { 1i8 } else { 0i8 })
            .bind(id)
            .execute(pool)
            .await?;
    }
    Ok(meta)
}

pub async fn email_toggle_star(pool: &MySqlPool, id: i64) -> Result<Option<bool>> {
    let cur: Option<i8> = sqlx::query_scalar("SELECT destacado FROM email_mensaje WHERE id = ? LIMIT 1")
        .bind(id)
        .fetch_optional(pool)
        .await?;
    let Some(v) = cur else {
        return Ok(None);
    };
    let next = v == 0;
    sqlx::query("UPDATE email_mensaje SET destacado = ? WHERE id = ?")
        .bind(if next { 1i8 } else { 0i8 })
        .bind(id)
        .execute(pool)
        .await?;
    Ok(Some(next))
}

pub async fn email_move_folder(pool: &MySqlPool, id: i64, carpeta: &str) -> Result<Option<String>> {
    let dest = match carpeta.trim().to_ascii_uppercase().as_str() {
        "INBOX" => "INBOX",
        "SENT" => "SENT",
        "ARCHIVE" => "ARCHIVE",
        "TRASH" => "TRASH",
        _ => return Ok(None),
    };
    let res = sqlx::query("UPDATE email_mensaje SET carpeta = ? WHERE id = ?")
        .bind(dest)
        .bind(id)
        .execute(pool)
        .await?;
    if res.rows_affected() == 0 {
        Ok(None)
    } else {
        Ok(Some(dest.to_string()))
    }
}

pub async fn email_clientes_suggest(pool: &MySqlPool, q: &str) -> Result<Vec<EmailClienteSuggest>> {
    let q_t = q.trim();
    let like = format!("%{q_t}%");
    let rows = sqlx::query(
        "SELECT id, COALESCE(nombre, '') AS nombre, COALESCE(email, '') AS email \
         FROM ventas_cliente \
         WHERE is_deleted = 0 AND email IS NOT NULL AND email <> '' \
           AND (? = '' OR nombre LIKE ? OR email LIKE ?) \
         ORDER BY nombre ASC LIMIT 12",
    )
    .bind(q_t)
    .bind(&like)
    .bind(&like)
    .fetch_all(pool)
    .await?;
    Ok(rows
        .into_iter()
        .map(|r| EmailClienteSuggest {
            id: r.get("id"),
            nombre: r.try_get("nombre").unwrap_or_default(),
            email: r.try_get("email").unwrap_or_default(),
        })
        .collect())
}
