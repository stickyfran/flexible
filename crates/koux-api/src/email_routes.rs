use axum::{
    extract::{Path, Query, State},
    response::Html,
    Form, Json,
};
use koux_db::{
    email_clientes_suggest, email_delete_account, email_get_account_full, email_get_message,
    email_insert_sent, email_list_accounts, email_list_active_accounts_full, email_list_messages,
    email_move_folder, email_set_read, email_toggle_star, email_update_sync_status,
    email_upsert_account, email_upsert_fetched, EmailAccountFull, EmailAccountUpsertInput,
    EmailFetchedInput, EmailInsertSentInput, EmailListFilter,
};
use koux_integrations::email::{
    imap_fetch_recent, imap_mark_seen, imap_test_connection, smtp_send_email, ImapAccountConfig,
    OutgoingEmail, SmtpAccountConfig,
};
use serde::{Deserialize, Serialize};

use crate::{ApiError, AppState};

fn to_imap_cfg(acc: &EmailAccountFull) -> ImapAccountConfig {
    ImapAccountConfig {
        host: acc.imap_host.clone(),
        port: acc.imap_port.max(1) as u16,
        tls: acc.imap_tls.clone(),
        user: if acc.imap_user.trim().is_empty() {
            acc.email.clone()
        } else {
            acc.imap_user.clone()
        },
        password: acc.imap_password.clone(),
    }
}

fn to_smtp_cfg(acc: &EmailAccountFull) -> SmtpAccountConfig {
    SmtpAccountConfig {
        host: if acc.smtp_host.trim().is_empty() {
            acc.imap_host.clone()
        } else {
            acc.smtp_host.clone()
        },
        port: acc.smtp_port.max(1) as u16,
        tls: acc.smtp_tls.clone(),
        user: if acc.smtp_user.trim().is_empty() {
            if acc.imap_user.trim().is_empty() {
                acc.email.clone()
            } else {
                acc.imap_user.clone()
            }
        } else {
            acc.smtp_user.clone()
        },
        password: if acc.smtp_password.is_empty() {
            acc.imap_password.clone()
        } else {
            acc.smtp_password.clone()
        },
        from_name: acc.nombre.clone(),
        from_email: acc.email.clone(),
    }
}

fn split_emails(raw: &str) -> Vec<String> {
    raw.split([',', ';'])
        .map(|s| s.trim().to_string())
        .filter(|s| !s.is_empty())
        .collect()
}

fn normalize_carpeta(raw: Option<&str>) -> String {
    match raw
        .unwrap_or("INBOX")
        .trim()
        .to_ascii_uppercase()
        .as_str()
    {
        "SENT" => "SENT".to_string(),
        "STARRED" => "STARRED".to_string(),
        "ARCHIVE" => "ARCHIVE".to_string(),
        "TRASH" => "TRASH".to_string(),
        _ => "INBOX".to_string(),
    }
}

#[derive(Debug, Clone, Default, Deserialize)]
pub struct EmailPanelParams {
    pub cuenta_id: Option<String>,
    pub carpeta: Option<String>,
    pub q: Option<String>,
    pub msg_id: Option<String>,
    pub mark_read: Option<String>,
    pub view_mode: Option<String>,
    pub modal: Option<String>,
    pub reply_id: Option<String>,
    pub compose_to: Option<String>,
    pub edit_acc_id: Option<String>,
    pub preset: Option<String>,
}

#[derive(Debug, Clone, Serialize)]
struct EmailFlash {
    ok: bool,
    text: String,
}

#[derive(Debug, Clone, Serialize)]
struct ComposeFormState {
    title: String,
    cuenta_id: i32,
    to: String,
    cc: String,
    subject: String,
    body_text: String,
    in_reply_to: String,
}

#[derive(Debug, Clone, Serialize)]
struct AccountFormState {
    id: i32,
    nombre: String,
    email: String,
    imap_host: String,
    imap_port: i32,
    imap_tls: String,
    imap_user: String,
    has_imap_password: bool,
    smtp_host: String,
    smtp_port: i32,
    smtp_tls: String,
    smtp_user: String,
    has_smtp_password: bool,
    activa: bool,
    title: String,
    preset: String,
}

impl Default for AccountFormState {
    fn default() -> Self {
        Self {
            id: 0,
            nombre: String::new(),
            email: String::new(),
            imap_host: String::new(),
            imap_port: 993,
            imap_tls: "tls".to_string(),
            imap_user: String::new(),
            has_imap_password: false,
            smtp_host: String::new(),
            smtp_port: 587,
            smtp_tls: "starttls".to_string(),
            smtp_user: String::new(),
            has_smtp_password: false,
            activa: true,
            title: "Agregar cuenta".to_string(),
            preset: String::new(),
        }
    }
}

fn apply_preset(form: &mut AccountFormState, preset: &str) {
    let p = preset.trim().to_ascii_lowercase();
    match p.as_str() {
        "gmail" => {
            form.imap_host = "imap.gmail.com".into();
            form.imap_port = 993;
            form.imap_tls = "tls".into();
            form.smtp_host = "smtp.gmail.com".into();
            form.smtp_port = 587;
            form.smtp_tls = "starttls".into();
            form.preset = "gmail".into();
        }
        "zoho" => {
            form.imap_host = "imap.zoho.com".into();
            form.imap_port = 993;
            form.imap_tls = "tls".into();
            form.smtp_host = "smtp.zoho.com".into();
            form.smtp_port = 465;
            form.smtp_tls = "tls".into();
            form.preset = "zoho".into();
        }
        "hostinger" => {
            form.imap_host = "imap.hostinger.com".into();
            form.imap_port = 993;
            form.imap_tls = "tls".into();
            form.smtp_host = "smtp.hostinger.com".into();
            form.smtp_port = 465;
            form.smtp_tls = "tls".into();
            form.preset = "hostinger".into();
        }
        "donweb" => {
            form.imap_host = "c2.ferozo.com".into();
            form.imap_port = 993;
            form.imap_tls = "tls".into();
            form.smtp_host = "c2.ferozo.com".into();
            form.smtp_port = 465;
            form.smtp_tls = "tls".into();
            form.preset = "donweb".into();
        }
        "manual" => {
            form.imap_host.clear();
            form.imap_port = 993;
            form.imap_tls = "tls".into();
            form.smtp_host.clear();
            form.smtp_port = 587;
            form.smtp_tls = "starttls".into();
            form.preset = "manual".into();
        }
        _ => {}
    }
}

fn parse_opt_i32(raw: Option<&str>) -> i32 {
    raw.and_then(|s| s.trim().parse::<i32>().ok()).unwrap_or(0)
}

fn parse_opt_i64(raw: Option<&str>) -> i64 {
    raw.and_then(|s| s.trim().parse::<i64>().ok()).unwrap_or(0)
}

async fn render_email_panel(
    st: &AppState,
    params: EmailPanelParams,
    flash: Option<EmailFlash>,
    compose_override: Option<ComposeFormState>,
    account_form_override: Option<AccountFormState>,
) -> Result<Html<String>, ApiError> {
    let cuenta_id = parse_opt_i32(params.cuenta_id.as_deref()).max(0);
    let carpeta = normalize_carpeta(params.carpeta.as_deref());
    let q = params.q.as_deref().unwrap_or("").trim().to_string();
    let msg_id = parse_opt_i64(params.msg_id.as_deref()).max(0);
    let mark_read = params.mark_read.as_deref() == Some("1");
    let modal = params.modal.as_deref().unwrap_or("").trim().to_string();
    let view_mode = if params.view_mode.as_deref() == Some("text") {
        "text".to_string()
    } else {
        "html".to_string()
    };

    let accounts = email_list_accounts(&st.pool).await?;

    let mut active_msg = if msg_id > 0 {
        email_get_message(&st.pool, msg_id).await?
    } else {
        None
    };

    if mark_read {
        if let Some(ref mut m) = active_msg {
            if !m.leido {
                if let Ok(Some((cid, carp, uid_imap))) =
                    email_set_read(&st.pool, m.id, true).await
                {
                    m.leido = true;
                    if uid_imap > 0 && carp.eq_ignore_ascii_case("INBOX") {
                        let pool = st.pool.clone();
                        tokio::spawn(async move {
                            if let Ok(Some(acc)) = email_get_account_full(&pool, cid).await {
                                let _ =
                                    imap_mark_seen(&to_imap_cfg(&acc), &carp, uid_imap, true).await;
                            }
                        });
                    }
                }
            }
        }
    }

    let list_res = email_list_messages(
        &st.pool,
        &EmailListFilter {
            cuenta_id: if cuenta_id > 0 { Some(cuenta_id) } else { None },
            carpeta: carpeta.clone(),
            q: q.clone(),
            limit: 60,
            offset: 0,
        },
    )
    .await?;

    let clientes = if modal == "compose" {
        email_clientes_suggest(&st.pool, "").await.unwrap_or_default()
    } else {
        Vec::new()
    };

    let compose_form = if let Some(ov) = compose_override {
        ov
    } else if modal == "compose" {
        let reply_id = parse_opt_i64(params.reply_id.as_deref()).max(0);
        if reply_id > 0 {
            if let Some(rm) = email_get_message(&st.pool, reply_id).await? {
                let subj = if rm.asunto.to_ascii_lowercase().starts_with("re:") {
                    rm.asunto.clone()
                } else {
                    format!("Re: {}", rm.asunto)
                };
                ComposeFormState {
                    title: "Responder correo".into(),
                    cuenta_id: rm.cuenta_id,
                    to: if rm.direccion.eq_ignore_ascii_case("saliente") {
                        rm.para_emails
                    } else {
                        rm.de_email
                    },
                    cc: String::new(),
                    subject: subj,
                    body_text: String::new(),
                    in_reply_to: rm.message_id,
                }
            } else {
                ComposeFormState {
                    title: "Nuevo Correo".into(),
                    cuenta_id: accounts.first().map(|a| a.id).unwrap_or(0),
                    to: params.compose_to.unwrap_or_default(),
                    cc: String::new(),
                    subject: String::new(),
                    body_text: String::new(),
                    in_reply_to: String::new(),
                }
            }
        } else {
            ComposeFormState {
                title: "Nuevo Correo".into(),
                cuenta_id: if cuenta_id > 0 {
                    cuenta_id
                } else {
                    accounts.first().map(|a| a.id).unwrap_or(0)
                },
                to: params.compose_to.unwrap_or_default(),
                cc: String::new(),
                subject: String::new(),
                body_text: String::new(),
                in_reply_to: String::new(),
            }
        }
    } else {
        ComposeFormState {
            title: "Nuevo Correo".into(),
            cuenta_id: 0,
            to: String::new(),
            cc: String::new(),
            subject: String::new(),
            body_text: String::new(),
            in_reply_to: String::new(),
        }
    };

    let account_form = if let Some(ov) = account_form_override {
        ov
    } else if modal == "accounts" {
        let edit_id = parse_opt_i32(params.edit_acc_id.as_deref()).max(0);
        let mut f = if edit_id > 0 {
            if let Some(a) = accounts.iter().find(|x| x.id == edit_id) {
                AccountFormState {
                    id: a.id,
                    nombre: a.nombre.clone(),
                    email: a.email.clone(),
                    imap_host: a.imap_host.clone(),
                    imap_port: a.imap_port,
                    imap_tls: a.imap_tls.clone(),
                    imap_user: a.imap_user.clone(),
                    has_imap_password: a.has_imap_password,
                    smtp_host: a.smtp_host.clone(),
                    smtp_port: a.smtp_port,
                    smtp_tls: a.smtp_tls.clone(),
                    smtp_user: a.smtp_user.clone(),
                    has_smtp_password: a.has_smtp_password,
                    activa: a.activa,
                    title: format!("Editar cuenta: {}", if a.nombre.is_empty() { &a.email } else { &a.nombre }),
                    preset: String::new(),
                }
            } else {
                AccountFormState::default()
            }
        } else {
            AccountFormState::default()
        };
        if let Some(preset) = params.preset.as_deref().filter(|s| !s.trim().is_empty()) {
            apply_preset(&mut f, preset);
        }
        f
    } else {
        AccountFormState::default()
    };

    let has_html = active_msg
        .as_ref()
        .map(|m| !m.cuerpo_html.trim().is_empty())
        .unwrap_or(false);
    let has_text = active_msg
        .as_ref()
        .map(|m| !m.cuerpo_texto.trim().is_empty())
        .unwrap_or(false);
    let effective_view_mode = if has_html && (view_mode == "html" || !has_text) {
        "html"
    } else {
        "text"
    };

    let tmpl = st
        .tpl
        .get_template("channels/email.html")
        .map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            accounts => accounts,
            messages => list_res.messages,
            counts => list_res.counts,
            active_msg => active_msg,
            cuenta_id => cuenta_id,
            carpeta => carpeta,
            q => q,
            msg_id => active_msg.as_ref().map(|m| m.id).unwrap_or(0),
            view_mode => effective_view_mode,
            has_html => has_html,
            has_text => has_text,
            modal => modal,
            flash => flash,
            compose => compose_form,
            account_form => account_form,
            clientes => clientes,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

async fn run_sync_internal(
    st: &AppState,
    cuenta_id_opt: Option<i32>,
    max_count: u32,
) -> Result<(usize, usize, Vec<serde_json::Value>), ApiError> {
    let limit = max_count.clamp(1, 150);
    let accounts: Vec<EmailAccountFull> = if let Some(cid) = cuenta_id_opt.filter(|&v| v > 0) {
        match email_get_account_full(&st.pool, cid).await? {
            Some(a) => vec![a],
            None => Vec::new(),
        }
    } else {
        email_list_active_accounts_full(&st.pool).await?
    };

    let mut accounts_synced = 0usize;
    let mut new_messages = 0usize;
    let mut errors: Vec<serde_json::Value> = Vec::new();

    for acc in accounts {
        match imap_fetch_recent(&to_imap_cfg(&acc), "INBOX", acc.ultimo_uid_inbox, limit).await {
            Ok(fetched) => {
                let max_uid = fetched.iter().map(|m| m.uid).max();
                let mapped: Vec<EmailFetchedInput> = fetched
                    .into_iter()
                    .map(|m| {
                        let adjuntos_json = serde_json::to_string(&m.attachments)
                            .unwrap_or_else(|_| "[]".to_string());
                        EmailFetchedInput {
                            uid: m.uid,
                            message_id: m.message_id,
                            in_reply_to: m.in_reply_to,
                            from_name: m.from_name,
                            from_email: m.from_email,
                            to_emails: m.to_emails,
                            cc_emails: m.cc_emails,
                            subject: m.subject,
                            snippet: m.snippet,
                            body_text: m.body_text,
                            body_html: m.body_html,
                            adjuntos_json,
                            seen: m.seen,
                            date_utc: m.date_utc,
                        }
                    })
                    .collect();
                match email_upsert_fetched(&st.pool, acc.id, "INBOX", &mapped).await {
                    Ok(ins) => {
                        new_messages += ins;
                        accounts_synced += 1;
                        let _ = email_update_sync_status(&st.pool, acc.id, max_uid, None).await;
                    }
                    Err(e) => {
                        let msg = format!("{e:#}");
                        let _ = email_update_sync_status(&st.pool, acc.id, None, Some(&msg)).await;
                        errors.push(serde_json::json!({
                            "cuenta_id": acc.id,
                            "email": acc.email,
                            "error": msg,
                        }));
                    }
                }
            }
            Err(e) => {
                let msg = format!("{e:#}");
                let _ = email_update_sync_status(&st.pool, acc.id, None, Some(&msg)).await;
                errors.push(serde_json::json!({
                    "cuenta_id": acc.id,
                    "email": acc.email,
                    "error": msg,
                }));
            }
        }
    }

    Ok((accounts_synced, new_messages, errors))
}

// ═════════════ RUTAS HTMX SERVER-RENDERED (100% RUST, SIN JS) ═════════════

pub async fn partial_channels_email(
    State(st): State<AppState>,
    Query(params): Query<EmailPanelParams>,
) -> Result<Html<String>, ApiError> {
    render_email_panel(&st, params, None, None, None).await
}

#[derive(Deserialize, Default)]
pub struct EmailSyncForm {
    pub cuenta_id: Option<String>,
    pub carpeta: Option<String>,
    pub q: Option<String>,
    pub msg_id: Option<String>,
}

pub async fn partial_email_sync_post(
    State(st): State<AppState>,
    Form(f): Form<EmailSyncForm>,
) -> Result<Html<String>, ApiError> {
    let cid = parse_opt_i32(f.cuenta_id.as_deref());
    let (synced, new_msgs, errors) = run_sync_internal(&st, if cid > 0 { Some(cid) } else { None }, 40).await?;
    let flash = if errors.is_empty() {
        EmailFlash {
            ok: true,
            text: format!("Sincronización lista: {new_msgs} correo(s) nuevo(s) en {synced} cuenta(s)."),
        }
    } else {
        let first_err = errors
            .first()
            .and_then(|v| v.get("error").and_then(|s| s.as_str()))
            .unwrap_or("Error sincronizando IMAP");
        EmailFlash {
            ok: false,
            text: format!("Sync parcial ({new_msgs} nuevos). Error: {first_err}"),
        }
    };
    render_email_panel(
        &st,
        EmailPanelParams {
            cuenta_id: f.cuenta_id,
            carpeta: f.carpeta,
            q: f.q,
            msg_id: f.msg_id,
            ..Default::default()
        },
        Some(flash),
        None,
        None,
    )
    .await
}

#[derive(Deserialize, Default)]
pub struct EmailSendForm {
    pub cuenta_id: Option<String>,
    pub filter_cuenta_id: Option<String>,
    pub carpeta: Option<String>,
    pub q: Option<String>,
    pub to: Option<String>,
    pub cc: Option<String>,
    pub subject: Option<String>,
    pub body_text: Option<String>,
    pub in_reply_to: Option<String>,
}

pub async fn partial_email_send_post(
    State(st): State<AppState>,
    Form(f): Form<EmailSendForm>,
) -> Result<Html<String>, ApiError> {
    let cuenta_id = parse_opt_i32(f.cuenta_id.as_deref());
    let to_raw = f.to.clone().unwrap_or_default();
    let cc_raw = f.cc.clone().unwrap_or_default();
    let subject = f.subject.clone().unwrap_or_default();
    let body_text = f.body_text.clone().unwrap_or_default();
    let in_reply_to = f.in_reply_to.clone().unwrap_or_default();

    let compose_state = ComposeFormState {
        title: if in_reply_to.trim().is_empty() {
            "Nuevo Correo".into()
        } else {
            "Responder correo".into()
        },
        cuenta_id,
        to: to_raw.clone(),
        cc: cc_raw.clone(),
        subject: subject.clone(),
        body_text: body_text.clone(),
        in_reply_to: in_reply_to.clone(),
    };

    let Some(acc) = email_get_account_full(&st.pool, cuenta_id).await? else {
        return render_email_panel(
            &st,
            EmailPanelParams {
                cuenta_id: f.filter_cuenta_id,
                carpeta: f.carpeta,
                q: f.q,
                modal: Some("compose".into()),
                ..Default::default()
            },
            Some(EmailFlash {
                ok: false,
                text: "Configurá una cuenta remitente desde \"Cuentas\" antes de enviar.".into(),
            }),
            Some(compose_state),
            None,
        )
        .await;
    };

    let to_list = split_emails(&to_raw);
    if to_list.is_empty() {
        return render_email_panel(
            &st,
            EmailPanelParams {
                cuenta_id: f.filter_cuenta_id,
                carpeta: f.carpeta,
                q: f.q,
                modal: Some("compose".into()),
                ..Default::default()
            },
            Some(EmailFlash {
                ok: false,
                text: "Debes indicar al menos un destinatario en Para.".into(),
            }),
            Some(compose_state),
            None,
        )
        .await;
    }

    let cc_list = split_emails(&cc_raw);
    let outgoing = OutgoingEmail {
        to: to_list.clone(),
        cc: cc_list.clone(),
        subject: subject.clone(),
        body_text: body_text.clone(),
        body_html: None,
        in_reply_to: (!in_reply_to.trim().is_empty()).then(|| in_reply_to.clone()),
        references: (!in_reply_to.trim().is_empty()).then(|| in_reply_to.clone()),
    };

    match smtp_send_email(&to_smtp_cfg(&acc), &outgoing).await {
        Ok(msg_id) => {
            let _ = email_insert_sent(
                &st.pool,
                EmailInsertSentInput {
                    cuenta_id: acc.id,
                    message_id: &msg_id,
                    in_reply_to: &in_reply_to,
                    de_nombre: &acc.nombre,
                    de_email: &acc.email,
                    para_emails: &to_list.join(", "),
                    cc_emails: &cc_list.join(", "),
                    asunto: &subject,
                    cuerpo_texto: &body_text,
                    cuerpo_html: "",
                    estado_envio: "enviado",
                    error_detalle: "",
                },
            )
            .await?;
            render_email_panel(
                &st,
                EmailPanelParams {
                    cuenta_id: f.filter_cuenta_id,
                    carpeta: f.carpeta,
                    q: f.q,
                    ..Default::default()
                },
                Some(EmailFlash {
                    ok: true,
                    text: "Correo enviado correctamente.".into(),
                }),
                None,
                None,
            )
            .await
        }
        Err(e) => {
            let err_msg = format!("{e:#}");
            let _ = email_insert_sent(
                &st.pool,
                EmailInsertSentInput {
                    cuenta_id: acc.id,
                    message_id: "",
                    in_reply_to: &in_reply_to,
                    de_nombre: &acc.nombre,
                    de_email: &acc.email,
                    para_emails: &to_list.join(", "),
                    cc_emails: &cc_list.join(", "),
                    asunto: &subject,
                    cuerpo_texto: &body_text,
                    cuerpo_html: "",
                    estado_envio: "error",
                    error_detalle: &err_msg,
                },
            )
            .await;
            render_email_panel(
                &st,
                EmailPanelParams {
                    cuenta_id: f.filter_cuenta_id,
                    carpeta: f.carpeta,
                    q: f.q,
                    modal: Some("compose".into()),
                    ..Default::default()
                },
                Some(EmailFlash {
                    ok: false,
                    text: format!("Error SMTP: {err_msg}"),
                }),
                Some(compose_state),
                None,
            )
            .await
        }
    }
}

#[derive(Deserialize, Default)]
pub struct EmailAccountSaveForm {
    pub id: Option<String>,
    pub filter_cuenta_id: Option<String>,
    pub carpeta: Option<String>,
    pub q: Option<String>,
    pub nombre: Option<String>,
    pub email: Option<String>,
    pub imap_host: Option<String>,
    pub imap_port: Option<String>,
    pub imap_tls: Option<String>,
    pub imap_user: Option<String>,
    pub imap_password: Option<String>,
    pub smtp_host: Option<String>,
    pub smtp_port: Option<String>,
    pub smtp_tls: Option<String>,
    pub smtp_user: Option<String>,
    pub smtp_password: Option<String>,
    pub activa: Option<String>,
}

pub async fn partial_email_account_save_post(
    State(st): State<AppState>,
    Form(f): Form<EmailAccountSaveForm>,
) -> Result<Html<String>, ApiError> {
    let email = f.email.unwrap_or_default().trim().to_string();
    let imap_host = f.imap_host.unwrap_or_default().trim().to_string();
    if email.is_empty() || imap_host.is_empty() {
        return render_email_panel(
            &st,
            EmailPanelParams {
                cuenta_id: f.filter_cuenta_id,
                carpeta: f.carpeta,
                q: f.q,
                modal: Some("accounts".into()),
                ..Default::default()
            },
            Some(EmailFlash {
                ok: false,
                text: "Email y servidor IMAP son obligatorios.".into(),
            }),
            None,
            None,
        )
        .await;
    }

    let id_val = parse_opt_i32(f.id.as_deref());
    let inp = EmailAccountUpsertInput {
        id: (id_val > 0).then_some(id_val),
        nombre: f.nombre.unwrap_or_default(),
        email,
        imap_host,
        imap_port: f.imap_port.as_deref().and_then(|s| s.parse().ok()),
        imap_tls: f.imap_tls,
        imap_user: f.imap_user,
        imap_password: f.imap_password,
        smtp_host: f.smtp_host,
        smtp_port: f.smtp_port.as_deref().and_then(|s| s.parse().ok()),
        smtp_tls: f.smtp_tls,
        smtp_user: f.smtp_user,
        smtp_password: f.smtp_password,
        activa: Some(f.activa.as_deref() == Some("1") || f.activa.as_deref() == Some("on")),
    };
    email_upsert_account(&st.pool, &inp).await?;

    render_email_panel(
        &st,
        EmailPanelParams {
            cuenta_id: f.filter_cuenta_id,
            carpeta: f.carpeta,
            q: f.q,
            modal: Some("accounts".into()),
            ..Default::default()
        },
        Some(EmailFlash {
            ok: true,
            text: "Cuenta guardada correctamente.".into(),
        }),
        None,
        None,
    )
    .await
}

pub async fn partial_email_account_test_post(
    State(st): State<AppState>,
    Path(id): Path<i32>,
    Form(f): Form<EmailSyncForm>,
) -> Result<Html<String>, ApiError> {
    let flash = match email_get_account_full(&st.pool, id).await? {
        None => EmailFlash {
            ok: false,
            text: "Cuenta no encontrada.".into(),
        },
        Some(acc) => match imap_test_connection(&to_imap_cfg(&acc)).await {
            Ok(exists) => {
                let _ = email_update_sync_status(&st.pool, id, None, None).await;
                EmailFlash {
                    ok: true,
                    text: format!("Conexión IMAP OK ({exists} mensajes en INBOX)."),
                }
            }
            Err(e) => {
                let msg = format!("{e:#}");
                let _ = email_update_sync_status(&st.pool, id, None, Some(&msg)).await;
                EmailFlash {
                    ok: false,
                    text: format!("Error IMAP: {msg}"),
                }
            }
        },
    };
    render_email_panel(
        &st,
        EmailPanelParams {
            cuenta_id: f.cuenta_id,
            carpeta: f.carpeta,
            q: f.q,
            modal: Some("accounts".into()),
            ..Default::default()
        },
        Some(flash),
        None,
        None,
    )
    .await
}

pub async fn partial_email_account_delete_post(
    State(st): State<AppState>,
    Path(id): Path<i32>,
    Form(f): Form<EmailSyncForm>,
) -> Result<Html<String>, ApiError> {
    email_delete_account(&st.pool, id).await?;
    let filter_cid = if parse_opt_i32(f.cuenta_id.as_deref()) == id {
        Some("0".into())
    } else {
        f.cuenta_id
    };
    render_email_panel(
        &st,
        EmailPanelParams {
            cuenta_id: filter_cid,
            carpeta: f.carpeta,
            q: f.q,
            modal: Some("accounts".into()),
            ..Default::default()
        },
        Some(EmailFlash {
            ok: true,
            text: "Cuenta eliminada.".into(),
        }),
        None,
        None,
    )
    .await
}

#[derive(Deserialize, Default)]
pub struct EmailMsgActionForm {
    pub cuenta_id: Option<String>,
    pub carpeta: Option<String>,
    pub q: Option<String>,
    pub leido: Option<String>,
    pub dest_carpeta: Option<String>,
}

pub async fn partial_email_message_read_post(
    State(st): State<AppState>,
    Path(id): Path<i64>,
    Form(f): Form<EmailMsgActionForm>,
) -> Result<Html<String>, ApiError> {
    let leido = f.leido.as_deref() == Some("1");
    if let Some((cid, carp, uid_imap)) = email_set_read(&st.pool, id, leido).await? {
        if uid_imap > 0 && carp.eq_ignore_ascii_case("INBOX") {
            let pool = st.pool.clone();
            tokio::spawn(async move {
                if let Ok(Some(acc)) = email_get_account_full(&pool, cid).await {
                    let _ = imap_mark_seen(&to_imap_cfg(&acc), &carp, uid_imap, leido).await;
                }
            });
        }
    }
    render_email_panel(
        &st,
        EmailPanelParams {
            cuenta_id: f.cuenta_id,
            carpeta: f.carpeta,
            q: f.q,
            msg_id: Some(id.to_string()),
            ..Default::default()
        },
        None,
        None,
        None,
    )
    .await
}

pub async fn partial_email_message_star_post(
    State(st): State<AppState>,
    Path(id): Path<i64>,
    Form(f): Form<EmailMsgActionForm>,
) -> Result<Html<String>, ApiError> {
    let _ = email_toggle_star(&st.pool, id).await?;
    render_email_panel(
        &st,
        EmailPanelParams {
            cuenta_id: f.cuenta_id,
            carpeta: f.carpeta,
            q: f.q,
            msg_id: Some(id.to_string()),
            ..Default::default()
        },
        None,
        None,
        None,
    )
    .await
}

pub async fn partial_email_message_move_post(
    State(st): State<AppState>,
    Path(id): Path<i64>,
    Form(f): Form<EmailMsgActionForm>,
) -> Result<Html<String>, ApiError> {
    let dest = f.dest_carpeta.as_deref().unwrap_or("ARCHIVE");
    let _ = email_move_folder(&st.pool, id, dest).await?;
    render_email_panel(
        &st,
        EmailPanelParams {
            cuenta_id: f.cuenta_id,
            carpeta: f.carpeta,
            q: f.q,
            ..Default::default()
        },
        Some(EmailFlash {
            ok: true,
            text: if dest.eq_ignore_ascii_case("TRASH") {
                "Correo movido a Papelera.".into()
            } else {
                "Correo archivado.".into()
            },
        }),
        None,
        None,
    )
    .await
}

// ═════════════ RUTAS JSON API (OPCIONALES / INTEGRACIONES) ═════════════

pub async fn api_email_accounts_list(
    State(st): State<AppState>,
) -> Result<Json<serde_json::Value>, ApiError> {
    let accounts = email_list_accounts(&st.pool).await?;
    Ok(Json(serde_json::json!({
        "ok": true,
        "accounts": accounts,
    })))
}

pub async fn api_email_accounts_upsert(
    State(st): State<AppState>,
    Json(body): Json<EmailAccountUpsertInput>,
) -> Result<Json<serde_json::Value>, ApiError> {
    if body.email.trim().is_empty() || body.imap_host.trim().is_empty() {
        return Ok(Json(serde_json::json!({
            "ok": false,
            "error": "Email y servidor IMAP son obligatorios.",
        })));
    }
    let id = email_upsert_account(&st.pool, &body).await?;
    let accounts = email_list_accounts(&st.pool).await?;
    Ok(Json(serde_json::json!({
        "ok": true,
        "id": id,
        "accounts": accounts,
    })))
}

pub async fn api_email_account_test(
    State(st): State<AppState>,
    Path(id): Path<i32>,
) -> Result<Json<serde_json::Value>, ApiError> {
    let Some(acc) = email_get_account_full(&st.pool, id).await? else {
        return Ok(Json(serde_json::json!({
            "ok": false,
            "error": "Cuenta no encontrada.",
        })));
    };
    match imap_test_connection(&to_imap_cfg(&acc)).await {
        Ok(exists) => {
            let _ = email_update_sync_status(&st.pool, id, None, None).await;
            Ok(Json(serde_json::json!({
                "ok": true,
                "inbox_messages": exists,
            })))
        }
        Err(e) => {
            let msg = format!("{e:#}");
            let _ = email_update_sync_status(&st.pool, id, None, Some(&msg)).await;
            Ok(Json(serde_json::json!({
                "ok": false,
                "error": msg,
            })))
        }
    }
}

pub async fn api_email_account_delete(
    State(st): State<AppState>,
    Path(id): Path<i32>,
) -> Result<Json<serde_json::Value>, ApiError> {
    email_delete_account(&st.pool, id).await?;
    Ok(Json(serde_json::json!({ "ok": true })))
}

#[derive(Deserialize, Default)]
pub struct EmailSyncRequest {
    pub cuenta_id: Option<i32>,
    pub max_count: Option<u32>,
}

pub async fn api_email_sync(
    State(st): State<AppState>,
    body: Option<Json<EmailSyncRequest>>,
) -> Result<Json<serde_json::Value>, ApiError> {
    let req = body.map(|b| b.0).unwrap_or_default();
    let (accounts_synced, new_messages, errors) =
        run_sync_internal(&st, req.cuenta_id, req.max_count.unwrap_or(40)).await?;
    Ok(Json(serde_json::json!({
        "ok": errors.is_empty() || accounts_synced > 0,
        "accounts_synced": accounts_synced,
        "new_messages": new_messages,
        "errors": errors,
    })))
}

#[derive(Deserialize, Default)]
pub struct EmailMessagesQuery {
    pub cuenta_id: Option<i32>,
    pub carpeta: Option<String>,
    pub q: Option<String>,
    pub limit: Option<i64>,
    pub offset: Option<i64>,
}

pub async fn api_email_messages_list(
    State(st): State<AppState>,
    Query(q): Query<EmailMessagesQuery>,
) -> Result<Json<serde_json::Value>, ApiError> {
    let filter = EmailListFilter {
        cuenta_id: q.cuenta_id.filter(|&v| v > 0),
        carpeta: q.carpeta.unwrap_or_else(|| "INBOX".to_string()),
        q: q.q.unwrap_or_default(),
        limit: q.limit.unwrap_or(50),
        offset: q.offset.unwrap_or(0),
    };
    let res = email_list_messages(&st.pool, &filter).await?;
    Ok(Json(serde_json::json!({
        "ok": true,
        "messages": res.messages,
        "counts": res.counts,
    })))
}

#[derive(Deserialize, Default)]
pub struct EmailDetailQuery {
    pub mark_read: Option<String>,
}

pub async fn api_email_message_detail(
    State(st): State<AppState>,
    Path(id): Path<i64>,
    Query(q): Query<EmailDetailQuery>,
) -> Result<Json<serde_json::Value>, ApiError> {
    let want_mark_read = q.mark_read.as_deref() == Some("1");
    let Some(mut msg) = email_get_message(&st.pool, id).await? else {
        return Ok(Json(serde_json::json!({
            "ok": false,
            "error": "Mensaje no encontrado.",
        })));
    };

    if want_mark_read && !msg.leido {
        if let Ok(Some((cuenta_id, carpeta, uid_imap))) = email_set_read(&st.pool, id, true).await {
            msg.leido = true;
            if uid_imap > 0 && carpeta.eq_ignore_ascii_case("INBOX") {
                let pool = st.pool.clone();
                tokio::spawn(async move {
                    if let Ok(Some(acc)) = email_get_account_full(&pool, cuenta_id).await {
                        let _ = imap_mark_seen(&to_imap_cfg(&acc), &carpeta, uid_imap, true).await;
                    }
                });
            }
        }
    }

    Ok(Json(serde_json::json!({
        "ok": true,
        "message": msg,
    })))
}

#[derive(Deserialize)]
pub struct EmailReadBody {
    pub leido: bool,
}

pub async fn api_email_message_read(
    State(st): State<AppState>,
    Path(id): Path<i64>,
    Json(body): Json<EmailReadBody>,
) -> Result<Json<serde_json::Value>, ApiError> {
    let meta = email_set_read(&st.pool, id, body.leido).await?;
    if let Some((cuenta_id, carpeta, uid_imap)) = meta {
        if uid_imap > 0 && carpeta.eq_ignore_ascii_case("INBOX") {
            let pool = st.pool.clone();
            let seen = body.leido;
            tokio::spawn(async move {
                if let Ok(Some(acc)) = email_get_account_full(&pool, cuenta_id).await {
                    let _ = imap_mark_seen(&to_imap_cfg(&acc), &carpeta, uid_imap, seen).await;
                }
            });
        }
        Ok(Json(serde_json::json!({ "ok": true, "leido": body.leido })))
    } else {
        Ok(Json(serde_json::json!({ "ok": false, "error": "Mensaje no encontrado." })))
    }
}

pub async fn api_email_message_star(
    State(st): State<AppState>,
    Path(id): Path<i64>,
) -> Result<Json<serde_json::Value>, ApiError> {
    match email_toggle_star(&st.pool, id).await? {
        Some(destacado) => Ok(Json(serde_json::json!({ "ok": true, "destacado": destacado }))),
        None => Ok(Json(serde_json::json!({ "ok": false, "error": "Mensaje no encontrado." }))),
    }
}

#[derive(Deserialize)]
pub struct EmailMoveBody {
    pub carpeta: String,
}

pub async fn api_email_message_move(
    State(st): State<AppState>,
    Path(id): Path<i64>,
    Json(body): Json<EmailMoveBody>,
) -> Result<Json<serde_json::Value>, ApiError> {
    match email_move_folder(&st.pool, id, &body.carpeta).await? {
        Some(carpeta) => Ok(Json(serde_json::json!({ "ok": true, "carpeta": carpeta }))),
        None => Ok(Json(serde_json::json!({ "ok": false, "error": "Carpeta inválida o mensaje inexistente." }))),
    }
}

#[derive(Deserialize)]
pub struct EmailSendBody {
    pub cuenta_id: i32,
    pub to: String,
    pub cc: Option<String>,
    pub subject: String,
    pub body_text: String,
    pub body_html: Option<String>,
    pub in_reply_to: Option<String>,
}

pub async fn api_email_send(
    State(st): State<AppState>,
    Json(body): Json<EmailSendBody>,
) -> Result<Json<serde_json::Value>, ApiError> {
    let Some(acc) = email_get_account_full(&st.pool, body.cuenta_id).await? else {
        return Ok(Json(serde_json::json!({
            "ok": false,
            "error": "Cuenta remitente no encontrada.",
        })));
    };
    let to_list = split_emails(&body.to);
    if to_list.is_empty() {
        return Ok(Json(serde_json::json!({
            "ok": false,
            "error": "Debes indicar al menos un destinatario en Para.",
        })));
    }
    let cc_list = body.cc.as_deref().map(split_emails).unwrap_or_default();
    let in_reply_to = body.in_reply_to.clone().unwrap_or_default();

    let outgoing = OutgoingEmail {
        to: to_list.clone(),
        cc: cc_list.clone(),
        subject: body.subject.clone(),
        body_text: body.body_text.clone(),
        body_html: body.body_html.clone(),
        in_reply_to: (!in_reply_to.trim().is_empty()).then(|| in_reply_to.clone()),
        references: (!in_reply_to.trim().is_empty()).then(|| in_reply_to.clone()),
    };

    match smtp_send_email(&to_smtp_cfg(&acc), &outgoing).await {
        Ok(msg_id) => {
            let id = email_insert_sent(
                &st.pool,
                EmailInsertSentInput {
                    cuenta_id: acc.id,
                    message_id: &msg_id,
                    in_reply_to: &in_reply_to,
                    de_nombre: &acc.nombre,
                    de_email: &acc.email,
                    para_emails: &to_list.join(", "),
                    cc_emails: &cc_list.join(", "),
                    asunto: &body.subject,
                    cuerpo_texto: &body.body_text,
                    cuerpo_html: body.body_html.as_deref().unwrap_or(""),
                    estado_envio: "enviado",
                    error_detalle: "",
                },
            )
            .await?;
            Ok(Json(serde_json::json!({
                "ok": true,
                "id": id,
                "message_id": msg_id,
            })))
        }
        Err(e) => {
            let err_msg = format!("{e:#}");
            let _ = email_insert_sent(
                &st.pool,
                EmailInsertSentInput {
                    cuenta_id: acc.id,
                    message_id: "",
                    in_reply_to: &in_reply_to,
                    de_nombre: &acc.nombre,
                    de_email: &acc.email,
                    para_emails: &to_list.join(", "),
                    cc_emails: &cc_list.join(", "),
                    asunto: &body.subject,
                    cuerpo_texto: &body.body_text,
                    cuerpo_html: body.body_html.as_deref().unwrap_or(""),
                    estado_envio: "error",
                    error_detalle: &err_msg,
                },
            )
            .await;
            Ok(Json(serde_json::json!({
                "ok": false,
                "error": err_msg,
            })))
        }
    }
}

#[derive(Deserialize, Default)]
pub struct ClientesSuggestQuery {
    pub q: Option<String>,
}

pub async fn api_email_clientes_suggest(
    State(st): State<AppState>,
    Query(q): Query<ClientesSuggestQuery>,
) -> Result<Json<serde_json::Value>, ApiError> {
    let items = email_clientes_suggest(&st.pool, q.q.as_deref().unwrap_or("")).await?;
    Ok(Json(serde_json::json!({
        "ok": true,
        "clientes": items,
    })))
}
