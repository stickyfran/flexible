use anyhow::{anyhow, Context, Result};
use async_imap::types::Flag;
use chrono::{DateTime, NaiveDateTime, Utc};
use futures_util::TryStreamExt;
use lettre::{
    message::{header, Mailbox, MultiPart, SinglePart},
    transport::smtp::{
        authentication::Credentials,
        client::{Tls, TlsParameters},
        AsyncSmtpTransport,
    },
    AsyncTransport, Message, Tokio1Executor,
};
use mail_parser::{Address, MessageParser, MimeHeaders};
use rustls::pki_types::ServerName;
use serde::{Deserialize, Serialize};
use std::pin::Pin;
use std::sync::Arc;
use std::task::{Context as TaskContext, Poll};
use std::time::Duration;
use tokio::io::{AsyncRead, AsyncWrite, ReadBuf};
use tokio::net::TcpStream;
use tokio_rustls::client::TlsStream;
use tokio_rustls::TlsConnector;

const IO_TIMEOUT: Duration = Duration::from_secs(25);

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct ImapAccountConfig {
    pub host: String,
    pub port: u16,
    /// "tls" (implicit TLS, default 993) or "none" (plain TCP, 143)
    pub tls: String,
    pub user: String,
    pub password: String,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct SmtpAccountConfig {
    pub host: String,
    pub port: u16,
    /// "tls" (465 implicit), "starttls" (587), or "none" (25)
    pub tls: String,
    pub user: String,
    pub password: String,
    pub from_name: String,
    pub from_email: String,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct EmailAttachmentMeta {
    pub name: String,
    pub content_type: String,
    pub size: usize,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct FetchedEmail {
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
    pub attachments: Vec<EmailAttachmentMeta>,
    pub seen: bool,
    pub date_utc: NaiveDateTime,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct OutgoingEmail {
    pub to: Vec<String>,
    pub cc: Vec<String>,
    pub subject: String,
    pub body_text: String,
    pub body_html: Option<String>,
    pub in_reply_to: Option<String>,
    pub references: Option<String>,
}

#[derive(Debug)]
enum ImapStream {
    Tls(Box<TlsStream<TcpStream>>),
    Plain(TcpStream),
}

impl AsyncRead for ImapStream {
    fn poll_read(
        self: Pin<&mut Self>,
        cx: &mut TaskContext<'_>,
        buf: &mut ReadBuf<'_>,
    ) -> Poll<std::io::Result<()>> {
        match self.get_mut() {
            ImapStream::Tls(s) => Pin::new(s.as_mut()).poll_read(cx, buf),
            ImapStream::Plain(s) => Pin::new(s).poll_read(cx, buf),
        }
    }
}

impl AsyncWrite for ImapStream {
    fn poll_write(
        self: Pin<&mut Self>,
        cx: &mut TaskContext<'_>,
        buf: &[u8],
    ) -> Poll<std::io::Result<usize>> {
        match self.get_mut() {
            ImapStream::Tls(s) => Pin::new(s.as_mut()).poll_write(cx, buf),
            ImapStream::Plain(s) => Pin::new(s).poll_write(cx, buf),
        }
    }

    fn poll_flush(self: Pin<&mut Self>, cx: &mut TaskContext<'_>) -> Poll<std::io::Result<()>> {
        match self.get_mut() {
            ImapStream::Tls(s) => Pin::new(s.as_mut()).poll_flush(cx),
            ImapStream::Plain(s) => Pin::new(s).poll_flush(cx),
        }
    }

    fn poll_shutdown(self: Pin<&mut Self>, cx: &mut TaskContext<'_>) -> Poll<std::io::Result<()>> {
        match self.get_mut() {
            ImapStream::Tls(s) => Pin::new(s.as_mut()).poll_shutdown(cx),
            ImapStream::Plain(s) => Pin::new(s).poll_shutdown(cx),
        }
    }
}

fn build_rustls_client_config() -> Result<Arc<rustls::ClientConfig>> {
    let mut root_store = rustls::RootCertStore::empty();
    root_store.extend(webpki_roots::TLS_SERVER_ROOTS.iter().cloned());
    let config = rustls::ClientConfig::builder_with_provider(Arc::new(
        rustls::crypto::ring::default_provider(),
    ))
    .with_safe_default_protocol_versions()
    .context("Error configurando versiones TLS")?
    .with_root_certificates(root_store)
    .with_no_client_auth();
    Ok(Arc::new(config))
}

async fn connect_imap_session(
    cfg: &ImapAccountConfig,
) -> Result<async_imap::Session<ImapStream>> {
    let host = cfg.host.trim();
    if host.is_empty() {
        return Err(anyhow!("Falta el servidor IMAP (imap_host)"));
    }
    let port = if cfg.port == 0 { 993 } else { cfg.port };
    let addr = format!("{host}:{port}");
    let tcp = tokio::time::timeout(IO_TIMEOUT, TcpStream::connect(&addr))
        .await
        .with_context(|| format!("Timeout conectando a IMAP {addr}"))?
        .with_context(|| format!("No se pudo conectar a IMAP {addr}"))?;

    let use_tls = !cfg.tls.trim().eq_ignore_ascii_case("none");
    let stream = if use_tls {
        let tls_cfg = build_rustls_client_config()?;
        let connector = TlsConnector::from(tls_cfg);
        let server_name = ServerName::try_from(host.to_string())
            .map_err(|_| anyhow!("Hostname IMAP inválido para TLS: {host}"))?;
        let tls_stream = tokio::time::timeout(IO_TIMEOUT, connector.connect(server_name, tcp))
            .await
            .with_context(|| format!("Timeout en handshake TLS con {addr}"))?
            .with_context(|| format!("Error TLS conectando a {addr}"))?;
        ImapStream::Tls(Box::new(tls_stream))
    } else {
        ImapStream::Plain(tcp)
    };

    let client = async_imap::Client::new(stream);
    let session = tokio::time::timeout(IO_TIMEOUT, client.login(cfg.user.trim(), &cfg.password))
        .await
        .context("Timeout autenticando en IMAP")?
        .map_err(|(e, _)| anyhow!("Error de login IMAP: {e}"))?;
    Ok(session)
}

/// Prueba la conexión IMAP, hace SELECT INBOX y devuelve la cantidad total de mensajes.
pub async fn imap_test_connection(cfg: &ImapAccountConfig) -> Result<u32> {
    let mut session = connect_imap_session(cfg).await?;
    let mailbox = tokio::time::timeout(IO_TIMEOUT, session.select("INBOX"))
        .await
        .context("Timeout abriendo INBOX")?
        .context("Error abriendo INBOX")?;
    let exists = mailbox.exists;
    let _ = tokio::time::timeout(Duration::from_secs(5), session.logout()).await;
    Ok(exists)
}

fn format_address_list(addr: Option<&Address<'_>>) -> String {
    let Some(a) = addr else {
        return String::new();
    };
    let mut out = Vec::new();
    for item in a.iter() {
        if let Some(em) = item.address() {
            let em_t = em.trim();
            if !em_t.is_empty() {
                if let Some(name) = item.name().map(|s| s.trim()).filter(|s| !s.is_empty()) {
                    out.push(format!("{name} <{em_t}>"));
                } else {
                    out.push(em_t.to_string());
                }
            }
        }
    }
    out.join(", ")
}

fn extract_primary_from(addr: Option<&Address<'_>>) -> (String, String) {
    let Some(a) = addr else {
        return (String::new(), String::new());
    };
    if let Some(first) = a.first() {
        let name = first.name().unwrap_or_default().trim().to_string();
        let email = first.address().unwrap_or_default().trim().to_string();
        return (name, email);
    }
    (String::new(), String::new())
}

fn extract_msg_id_string(val: &mail_parser::HeaderValue<'_>) -> String {
    match val {
        mail_parser::HeaderValue::Text(s) => s.trim().trim_matches(|c| c == '<' || c == '>').to_string(),
        mail_parser::HeaderValue::TextList(list) => list
            .first()
            .map(|s| s.trim().trim_matches(|c| c == '<' || c == '>').to_string())
            .unwrap_or_default(),
        _ => String::new(),
    }
}

fn make_snippet(body_text: &str, body_html: &str) -> String {
    let source = if !body_text.trim().is_empty() {
        body_text.to_string()
    } else if !body_html.trim().is_empty() {
        strip_html_tags(body_html)
    } else {
        String::new()
    };
    let normalized = source.split_whitespace().collect::<Vec<_>>().join(" ");
    normalized.chars().take(240).collect()
}

fn strip_html_tags(html: &str) -> String {
    let mut out = String::with_capacity(html.len().min(4096));
    let mut in_tag = false;
    let mut in_skip_block = false;
    let mut tag_buf = String::new();
    for ch in html.chars() {
        if ch == '<' {
            in_tag = true;
            tag_buf.clear();
            continue;
        }
        if in_tag {
            if ch == '>' {
                in_tag = false;
                let t = tag_buf.trim().to_ascii_lowercase();
                if t.starts_with("script") || t.starts_with("style") {
                    in_skip_block = true;
                } else if t.starts_with("/script") || t.starts_with("/style") {
                    in_skip_block = false;
                } else if t.starts_with("br") || t.starts_with("p") || t.starts_with("/p") || t.starts_with("div") {
                    out.push(' ');
                }
            } else if tag_buf.len() < 32 {
                tag_buf.push(ch);
            }
            continue;
        }
        if !in_skip_block {
            out.push(ch);
        }
    }
    out.replace("&nbsp;", " ")
        .replace("&amp;", "&")
        .replace("&lt;", "<")
        .replace("&gt;", ">")
        .replace("&quot;", "\"")
        .replace("&#39;", "'")
}

fn parse_raw_email(uid: u32, seen: bool, raw: &[u8]) -> FetchedEmail {
    let parser = MessageParser::default();
    let Some(msg) = parser.parse(raw) else {
        return FetchedEmail {
            uid,
            message_id: String::new(),
            in_reply_to: String::new(),
            from_name: String::new(),
            from_email: String::new(),
            to_emails: String::new(),
            cc_emails: String::new(),
            subject: "(Sin asunto)".to_string(),
            snippet: String::new(),
            body_text: String::from_utf8_lossy(raw).chars().take(4000).collect(),
            body_html: String::new(),
            attachments: Vec::new(),
            seen,
            date_utc: Utc::now().naive_utc(),
        };
    };

    let message_id = msg
        .message_id()
        .map(|s| s.trim().trim_matches(|c| c == '<' || c == '>').to_string())
        .unwrap_or_default();
    let in_reply_to = extract_msg_id_string(msg.in_reply_to());
    let (from_name, from_email) = extract_primary_from(msg.from());
    let to_emails = format_address_list(msg.to());
    let cc_emails = format_address_list(msg.cc());
    let subject = msg
        .subject()
        .map(|s| s.trim().to_string())
        .filter(|s| !s.is_empty())
        .unwrap_or_else(|| "(Sin asunto)".to_string());

    let body_text = msg.body_text(0).map(|c| c.to_string()).unwrap_or_default();
    let body_html = msg.body_html(0).map(|c| c.to_string()).unwrap_or_default();
    let snippet = make_snippet(&body_text, &body_html);

    let mut attachments = Vec::new();
    for att in msg.attachments() {
        let name = att
            .attachment_name()
            .map(|s| s.to_string())
            .unwrap_or_else(|| "adjunto".to_string());
        let content_type = att
            .content_type()
            .map(|ct| match ct.subtype() {
                Some(sub) => format!("{}/{}", ct.ctype(), sub),
                None => ct.ctype().to_string(),
            })
            .unwrap_or_else(|| "application/octet-stream".to_string());
        let size = att.contents().len();
        attachments.push(EmailAttachmentMeta {
            name,
            content_type,
            size,
        });
    }

    let date_utc = msg
        .date()
        .and_then(|d| DateTime::<Utc>::from_timestamp(d.to_timestamp(), 0))
        .map(|d| d.naive_utc())
        .unwrap_or_else(|| Utc::now().naive_utc());

    FetchedEmail {
        uid,
        message_id,
        in_reply_to,
        from_name,
        from_email,
        to_emails,
        cc_emails,
        subject,
        snippet,
        body_text,
        body_html,
        attachments,
        seen,
        date_utc,
    }
}

/// Descarga correos recientes de una carpeta IMAP.
/// Si `after_uid > 0`, busca `UID (after_uid+1):*` (acotado a `max_count` últimos).
/// Si `after_uid == 0`, descarga los últimos `max_count` mensajes por secuencia.
pub async fn imap_fetch_recent(
    cfg: &ImapAccountConfig,
    folder: &str,
    after_uid: u32,
    max_count: u32,
) -> Result<Vec<FetchedEmail>> {
    let limit = max_count.clamp(1, 200);
    let mut session = connect_imap_session(cfg).await?;
    let mailbox = tokio::time::timeout(IO_TIMEOUT, session.select(folder))
        .await
        .with_context(|| format!("Timeout abriendo carpeta {folder}"))?
        .with_context(|| format!("Error abriendo carpeta {folder}"))?;

    if mailbox.exists == 0 {
        let _ = tokio::time::timeout(Duration::from_secs(5), session.logout()).await;
        return Ok(Vec::new());
    }

    let fetched = if after_uid > 0 {
        let search_query = format!("UID {}:*", after_uid.saturating_add(1));
        let uids_set = tokio::time::timeout(IO_TIMEOUT, session.uid_search(&search_query))
            .await
            .context("Timeout buscando nuevos UIDs IMAP")?
            .context("Error buscando nuevos UIDs IMAP")?;
        let mut uids: Vec<u32> = uids_set.into_iter().filter(|u| *u > after_uid).collect();
        uids.sort_unstable();
        if uids.is_empty() {
            let _ = tokio::time::timeout(Duration::from_secs(5), session.logout()).await;
            return Ok(Vec::new());
        }
        if uids.len() > limit as usize {
            uids = uids[uids.len() - limit as usize..].to_vec();
        }
        let seq = uids
            .iter()
            .map(|u| u.to_string())
            .collect::<Vec<_>>()
            .join(",");
        let mut stream = tokio::time::timeout(
            IO_TIMEOUT,
            session.uid_fetch(&seq, "(UID FLAGS RFC822)"),
        )
        .await
        .context("Timeout descargando mensajes IMAP por UID")?
        .context("Error descargando mensajes IMAP por UID")?;
        let mut items = Vec::new();
        while let Some(f) = tokio::time::timeout(IO_TIMEOUT, stream.try_next())
            .await
            .context("Timeout leyendo stream IMAP")?
            .context("Error leyendo stream IMAP")?
        {
            items.push((
                f.uid.unwrap_or(0),
                f.flags().any(|fl| matches!(fl, Flag::Seen)),
                f.body().unwrap_or_default().to_vec(),
            ));
        }
        drop(stream);
        items
    } else {
        let start = mailbox.exists.saturating_sub(limit) + 1;
        let range = format!("{start}:{}", mailbox.exists);
        let mut stream = tokio::time::timeout(
            IO_TIMEOUT,
            session.fetch(&range, "(UID FLAGS RFC822)"),
        )
        .await
        .context("Timeout descargando mensajes IMAP iniciales")?
        .context("Error descargando mensajes IMAP iniciales")?;
        let mut items = Vec::new();
        while let Some(f) = tokio::time::timeout(IO_TIMEOUT, stream.try_next())
            .await
            .context("Timeout leyendo stream IMAP")?
            .context("Error leyendo stream IMAP")?
        {
            items.push((
                f.uid.unwrap_or(0),
                f.flags().any(|fl| matches!(fl, Flag::Seen)),
                f.body().unwrap_or_default().to_vec(),
            ));
        }
        drop(stream);
        items
    };

    let _ = tokio::time::timeout(Duration::from_secs(5), session.logout()).await;

    let mut out = Vec::with_capacity(fetched.len());
    for (uid, seen, raw) in fetched {
        if raw.is_empty() {
            continue;
        }
        out.push(parse_raw_email(uid, seen, &raw));
    }
    Ok(out)
}

/// Actualiza el flag `\Seen` en IMAP (best-effort).
pub async fn imap_mark_seen(
    cfg: &ImapAccountConfig,
    folder: &str,
    uid: u32,
    seen: bool,
) -> Result<()> {
    if uid == 0 {
        return Ok(());
    }
    let mut session = connect_imap_session(cfg).await?;
    tokio::time::timeout(IO_TIMEOUT, session.select(folder))
        .await
        .with_context(|| format!("Timeout abriendo carpeta {folder}"))?
        .with_context(|| format!("Error abriendo carpeta {folder}"))?;
    let cmd = if seen {
        "+FLAGS.SILENT (\\Seen)"
    } else {
        "-FLAGS.SILENT (\\Seen)"
    };
    let uid_s = uid.to_string();
    {
        let mut stream = tokio::time::timeout(IO_TIMEOUT, session.uid_store(&uid_s, cmd))
            .await
            .context("Timeout actualizando flag Seen en IMAP")?
            .context("Error actualizando flag Seen en IMAP")?;
        while let Some(_) = stream.try_next().await? {}
    }
    let _ = tokio::time::timeout(Duration::from_secs(5), session.logout()).await;
    Ok(())
}

/// Envía un correo por SMTP y devuelve el Message-ID generado.
pub async fn smtp_send_email(cfg: &SmtpAccountConfig, mail: &OutgoingEmail) -> Result<String> {
    let host = cfg.host.trim();
    if host.is_empty() {
        return Err(anyhow!("Falta el servidor SMTP (smtp_host)"));
    }
    if mail.to.is_empty() {
        return Err(anyhow!("Debes indicar al menos un destinatario (Para)"));
    }

    let from_mb: Mailbox = if cfg.from_name.trim().is_empty() {
        cfg.from_email
            .trim()
            .parse()
            .with_context(|| format!("Email remitente inválido: {}", cfg.from_email))?
    } else {
        Mailbox::new(
            Some(cfg.from_name.trim().to_string()),
            cfg.from_email
                .trim()
                .parse()
                .with_context(|| format!("Email remitente inválido: {}", cfg.from_email))?,
        )
    };

    let mut builder = Message::builder()
        .from(from_mb)
        .subject(mail.subject.trim());

    for addr in &mail.to {
        let a = addr.trim();
        if !a.is_empty() {
            let mb: Mailbox = a
                .parse()
                .with_context(|| format!("Destinatario inválido: {a}"))?;
            builder = builder.to(mb);
        }
    }
    for addr in &mail.cc {
        let a = addr.trim();
        if !a.is_empty() {
            let mb: Mailbox = a
                .parse()
                .with_context(|| format!("CC inválido: {a}"))?;
            builder = builder.cc(mb);
        }
    }
    if let Some(irt) = mail.in_reply_to.as_deref().map(str::trim).filter(|s| !s.is_empty()) {
        let wrapped = if irt.starts_with('<') {
            irt.to_string()
        } else {
            format!("<{irt}>")
        };
        builder = builder.in_reply_to(wrapped);
    }
    if let Some(refs) = mail.references.as_deref().map(str::trim).filter(|s| !s.is_empty()) {
        let wrapped = if refs.starts_with('<') {
            refs.to_string()
        } else {
            format!("<{refs}>")
        };
        builder = builder.references(wrapped);
    }

    let email_msg = if let Some(html) = mail.body_html.as_deref().filter(|s| !s.trim().is_empty()) {
        builder
            .multipart(MultiPart::alternative_plain_html(
                mail.body_text.clone(),
                html.to_string(),
            ))
            .context("Error armando email multipart")?
    } else {
        builder
            .singlepart(SinglePart::plain(mail.body_text.clone()))
            .context("Error armando email texto plano")?
    };

    let message_id = email_msg
        .headers()
        .get_raw("Message-ID")
        .unwrap_or("")
        .trim()
        .trim_matches(|c| c == '<' || c == '>')
        .to_string();

    let port = if cfg.port == 0 {
        if cfg.smtp_tls_mode() == "tls" { 465 } else { 587 }
    } else {
        cfg.port
    };

    let tls_mode = cfg.smtp_tls_mode();
    let tls_mode_enum = match tls_mode {
        "tls" => Tls::Wrapper(
            TlsParameters::builder(host.to_string())
                .build_rustls()
                .context("Error preparando TLS SMTP")?,
        ),
        "none" => Tls::None,
        _ => Tls::Required(
            TlsParameters::builder(host.to_string())
                .build_rustls()
                .context("Error preparando STARTTLS SMTP")?,
        ),
    };

    let mut transport_builder = AsyncSmtpTransport::<Tokio1Executor>::relay(host)
        .context("Error inicializando transporte SMTP")?
        .port(port)
        .tls(tls_mode_enum)
        .timeout(Some(IO_TIMEOUT));

    if !cfg.user.trim().is_empty() {
        transport_builder = transport_builder.credentials(Credentials::new(
            cfg.user.trim().to_string(),
            cfg.password.clone(),
        ));
    }

    let mailer = transport_builder.build();
    let resp = tokio::time::timeout(IO_TIMEOUT, mailer.send(email_msg))
        .await
        .context("Timeout enviando correo por SMTP")?
        .context("Error enviando correo por SMTP")?;

    let _ = resp;
    let _ = header::MessageId::from(format!("<{}>", message_id.trim_matches(|c| c == '<' || c == '>')));
    Ok(message_id)
}

impl SmtpAccountConfig {
    fn smtp_tls_mode(&self) -> &str {
        match self.tls.trim().to_ascii_lowercase().as_str() {
            "tls" | "ssl" | "wrapper" => "tls",
            "none" | "plain" => "none",
            _ => "starttls",
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn test_parse_raw_email_basic() {
        let raw = b"From: Juan Perez <juan@example.com>\r\n\
To: ventas@koux.com.ar\r\n\
Subject: Consulta de pedido #123\r\n\
Message-ID: <abc123@example.com>\r\n\
Date: Fri, 25 Dec 2026 12:00:00 +0000\r\n\
Content-Type: text/plain; charset=utf-8\r\n\
\r\n\
Hola, queria consultar por el envio.";
        let parsed = parse_raw_email(42, false, raw);
        assert_eq!(parsed.uid, 42);
        assert!(!parsed.seen);
        assert_eq!(parsed.message_id, "abc123@example.com");
        assert_eq!(parsed.from_name, "Juan Perez");
        assert_eq!(parsed.from_email, "juan@example.com");
        assert_eq!(parsed.subject, "Consulta de pedido #123");
        assert!(parsed.snippet.contains("queria consultar"));
    }

    #[test]
    fn test_build_rustls_client_config() {
        let cfg = build_rustls_client_config().unwrap();
        assert!(cfg.alpn_protocols.is_empty());
    }
}
