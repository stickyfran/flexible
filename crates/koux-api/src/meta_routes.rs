use axum::{
    extract::{Path, Query, State},
    response::{Html, Redirect},
    Form, Json,
};
use rust_decimal::Decimal;
use serde::Deserialize;
use sqlx::Row;

use crate::{ApiError, AppState};

async fn build_meta_client(st: &AppState) -> anyhow::Result<koux_integrations::MetaGraphClient> {
    let cfg = koux_db::get_meta_config(&st.pool).await.unwrap_or_default();
    let token = if !cfg.access_token.is_empty() {
        cfg.access_token
    } else {
        std::env::var("META_ACCESS_TOKEN").unwrap_or_default()
    };
    let ad_acc = if !cfg.ad_account_id.is_empty() {
        cfg.ad_account_id
    } else {
        std::env::var("META_AD_ACCOUNT_ID").unwrap_or_default()
    };
    let pixel = if !cfg.pixel_id.is_empty() {
        cfg.pixel_id
    } else {
        std::env::var("META_PIXEL_ID").unwrap_or_default()
    };
    let page = if !cfg.facebook_page_id.is_empty() {
        cfg.facebook_page_id
    } else {
        std::env::var("META_PAGE_ID").unwrap_or_default()
    };
    let ig = if !cfg.instagram_account_id.is_empty() {
        cfg.instagram_account_id
    } else {
        std::env::var("META_IG_ACCOUNT_ID").unwrap_or_default()
    };
    let sec = if !cfg.app_secret.is_empty() {
        cfg.app_secret
    } else {
        std::env::var("META_APP_SECRET").unwrap_or_default()
    };
    koux_integrations::MetaGraphClient::from_creds(token, ad_acc, pixel, page, ig, sec)
}

#[derive(Deserialize)]
pub struct MetaDashboardQuery {
    pub dias: Option<i64>,
}

pub async fn ui_meta_hub(
    State(st): State<AppState>,
    Query(q): Query<MetaDashboardQuery>,
) -> Result<Html<String>, ApiError> {
    let dias = q.dias.unwrap_or(30).clamp(1, 365);
    let cfg = koux_db::get_meta_config(&st.pool).await.unwrap_or_default();
    let ads = koux_db::get_meta_ads_dashboard(&st.pool, dias).await?;
    let pubs = koux_db::list_meta_publicaciones(&st.pool, None, None, 6).await?;
    let tmpl = st.tpl.get_template("meta/hub.html").map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            dias => dias,
            meta_conectado => !cfg.access_token.is_empty(),
            ads_conectado => !cfg.access_token.is_empty() && !cfg.ad_account_id.is_empty(),
            ig_conectado => !cfg.instagram_account_id.is_empty(),
            fb_conectado => !cfg.facebook_page_id.is_empty(),
            ads => ads,
            pubs => pubs,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

#[derive(Deserialize)]
pub struct MetaPubsQuery {
    pub plataforma: Option<String>,
    pub estado: Option<String>,
}

pub async fn ui_meta_publicaciones(
    State(st): State<AppState>,
    Query(q): Query<MetaPubsQuery>,
) -> Result<Html<String>, ApiError> {
    let pubs = koux_db::list_meta_publicaciones(
        &st.pool,
        q.plataforma.as_deref(),
        q.estado.as_deref(),
        100,
    )
    .await?;
    let tmpl = st.tpl.get_template("meta/publicaciones.html").map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            pubs => pubs,
            filtro_plataforma => q.plataforma.unwrap_or_else(|| "todas".to_string()),
            filtro_estado => q.estado.unwrap_or_else(|| "todos".to_string()),
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

pub async fn ui_meta_publicacion_nueva_get(State(st): State<AppState>) -> Result<Html<String>, ApiError> {
    let modelos_rows = sqlx::query(
        "SELECT id, nombre, color, talle, precio_lista, COALESCE(imagen, '') AS imagen \
         FROM produccion_modelo WHERE is_deleted = 0 ORDER BY nombre ASC, color ASC LIMIT 200",
    )
    .fetch_all(&st.pool)
    .await?;
    let modelos: Vec<serde_json::Value> = modelos_rows
        .into_iter()
        .map(|r| {
            serde_json::json!({
                "id": r.get::<i64, _>("id"),
                "nombre": r.get::<String, _>("nombre"),
                "color": r.get::<String, _>("color"),
                "talle": r.get::<String, _>("talle"),
                "precio_lista": r.get::<Decimal, _>("precio_lista").round_dp(0).to_string(),
                "imagen": r.get::<String, _>("imagen"),
            })
        })
        .collect();

    let tmpl = st.tpl.get_template("meta/publicacion_nueva.html").map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            modelos => modelos,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

#[derive(Deserialize)]
pub struct MetaPublicacionCreateForm {
    pub plataforma: String,
    pub tipo_formato: Option<String>,
    pub accion: Option<String>,
    pub copy_texto: String,
    pub hashtags: Option<String>,
    pub media_url: Option<String>,
    pub modelo_id: Option<String>,
    pub programada_para: Option<String>,
}

pub async fn ui_meta_publicacion_nueva_post(
    State(st): State<AppState>,
    Form(f): Form<MetaPublicacionCreateForm>,
) -> Result<Redirect, ApiError> {
    let plataforma = match f.plataforma.trim() {
        "facebook" => "facebook",
        "ambas" => "ambas",
        _ => "instagram",
    };
    let tipo = f.tipo_formato.as_deref().unwrap_or("image").trim();
    let accion = f.accion.as_deref().unwrap_or("borrador").trim();
    let modelo_id = f.modelo_id.as_deref().and_then(|s| s.trim().parse::<i64>().ok());
    let media_url = f.media_url.as_deref().unwrap_or("").trim();
    let media_urls = if media_url.is_empty() {
        Vec::new()
    } else {
        vec![media_url.to_string()]
    };
    let prog = f.programada_para.as_deref().map(str::trim).filter(|s| !s.is_empty());
    let estado = match accion {
        "publicar_ahora" => "publicando",
        "programar" if prog.is_some() => "programada",
        _ => "borrador",
    };

    let id = koux_db::create_meta_publicacion(
        &st.pool,
        plataforma,
        tipo,
        estado,
        f.copy_texto.trim(),
        f.hashtags.as_deref().unwrap_or("").trim(),
        &media_urls,
        modelo_id,
        prog,
        None,
    )
    .await?;

    if accion == "publicar_ahora" {
        let _ = publish_meta_post_by_id(&st, id).await;
    }

    Ok(Redirect::to("/ui/meta/publicaciones"))
}

async fn publish_meta_post_by_id(st: &AppState, id: i64) -> anyhow::Result<()> {
    let row = sqlx::query(
        "SELECT plataforma, copy_texto, hashtags, media_urls_json FROM meta_publicacion WHERE id = ?",
    )
    .bind(id)
    .fetch_optional(&st.pool)
    .await?;

    let Some(r) = row else {
        anyhow::bail!("Publicación #{id} no encontrada");
    };
    let plataforma: String = r.get("plataforma");
    let copy: String = r.get("copy_texto");
    let hashtags: String = r.get("hashtags");
    let media_json: String = r.get("media_urls_json");
    let first_media = serde_json::from_str::<Vec<String>>(&media_json)
        .ok()
        .and_then(|v| v.into_iter().next())
        .unwrap_or_default();

    let full_text = if hashtags.trim().is_empty() {
        copy
    } else {
        format!("{copy}\n\n{}", hashtags.trim())
    };

    let client = build_meta_client(st).await?;
    if !client.has_token() {
        koux_db::mark_meta_publicacion_result(
            &st.pool,
            id,
            "error",
            "",
            "",
            "",
            "Falta access_token de Meta en /ui/meta/configuracion",
        )
        .await?;
        return Ok(());
    }

    let mut ig_creation_id = String::new();
    let mut ig_media_id = String::new();
    let mut fb_post_id = String::new();
    let mut errs = Vec::new();

    if plataforma == "instagram" || plataforma == "ambas" {
        if first_media.is_empty() {
            errs.push("Instagram requiere una URL pública de imagen".to_string());
        } else {
            match client.publish_instagram_image(&first_media, &full_text).await {
                Ok(res) => {
                    ig_creation_id = res.get("creation_id").and_then(|v| v.as_str()).unwrap_or("").to_string();
                    ig_media_id = res.get("media_id").and_then(|v| v.as_str()).unwrap_or("").to_string();
                    if ig_media_id.is_empty() {
                        errs.push(format!("IG: {}", res));
                    }
                }
                Err(e) => errs.push(format!("IG: {e}")),
            }
        }
    }

    if plataforma == "facebook" || plataforma == "ambas" {
        let photo_opt = if first_media.is_empty() { None } else { Some(first_media.as_str()) };
        match client.publish_facebook_post(&full_text, photo_opt).await {
            Ok(res) => {
                fb_post_id = res
                    .get("post_id")
                    .or_else(|| res.get("id"))
                    .and_then(|v| v.as_str())
                    .unwrap_or("")
                    .to_string();
                if fb_post_id.is_empty() {
                    errs.push(format!("FB: {}", res));
                }
            }
            Err(e) => errs.push(format!("FB: {e}")),
        }
    }

    let estado = if errs.is_empty() { "publicada" } else { "error" };
    koux_db::mark_meta_publicacion_result(
        &st.pool,
        id,
        estado,
        &ig_creation_id,
        &ig_media_id,
        &fb_post_id,
        &errs.join(" | "),
    )
    .await?;
    Ok(())
}

pub async fn ui_meta_publicacion_publicar_post(
    State(st): State<AppState>,
    Path(id): Path<i64>,
) -> Result<Redirect, ApiError> {
    publish_meta_post_by_id(&st, id).await?;
    Ok(Redirect::to("/ui/meta/publicaciones"))
}

pub async fn ui_meta_publicacion_eliminar_post(
    State(st): State<AppState>,
    Path(id): Path<i64>,
) -> Result<Redirect, ApiError> {
    sqlx::query("DELETE FROM meta_publicacion WHERE id = ?")
        .bind(id)
        .execute(&st.pool)
        .await?;
    Ok(Redirect::to("/ui/meta/publicaciones"))
}

// ─── Meta Ads + Rentabilidad Real Koux ────────────────────────────────────────

pub async fn ui_meta_ads(
    State(st): State<AppState>,
    Query(q): Query<MetaDashboardQuery>,
) -> Result<Html<String>, ApiError> {
    let dias = q.dias.unwrap_or(30).clamp(1, 365);
    let cfg = koux_db::get_meta_config(&st.pool).await.unwrap_or_default();
    let ads = koux_db::get_meta_ads_dashboard(&st.pool, dias).await?;
    let modelos_rows = sqlx::query(
        "SELECT id, nombre, color FROM produccion_modelo WHERE is_deleted = 0 GROUP BY id, nombre, color ORDER BY nombre ASC, color ASC LIMIT 300",
    )
    .fetch_all(&st.pool)
    .await?;
    let modelos: Vec<serde_json::Value> = modelos_rows
        .into_iter()
        .map(|r| {
            serde_json::json!({
                "id": r.get::<i64, _>("id"),
                "label": format!("{} ({})", r.get::<String, _>("nombre"), r.get::<String, _>("color")),
            })
        })
        .collect();

    let tmpl = st.tpl.get_template("meta/ads.html").map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            dias => dias,
            ads_conectado => !cfg.access_token.is_empty() && !cfg.ad_account_id.is_empty(),
            ads => ads,
            modelos => modelos,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

pub async fn ui_meta_ads_sync_post(State(st): State<AppState>) -> Result<Redirect, ApiError> {
    let cfg = koux_db::get_meta_config(&st.pool).await.unwrap_or_default();
    let client = build_meta_client(&st).await?;
    if !client.is_configured() {
        return Ok(Redirect::to("/ui/meta/configuracion"));
    }

    // Obtener tipo de cambio oficial si la cuenta está en USD
    let usd_rate: Decimal = if cfg.moneda_cuenta == "USD" {
        sqlx::query_scalar::<_, Decimal>(
            "SELECT dolar_oficial FROM produccion_tipocambio ORDER BY fecha DESC, id DESC LIMIT 1",
        )
        .fetch_optional(&st.pool)
        .await?
        .unwrap_or_else(|| Decimal::from(1000))
    } else {
        Decimal::ONE
    };

    if let Ok(camps) = client.list_campaigns(100).await {
        if let Some(arr) = camps.get("data").and_then(|v| v.as_array()) {
            for c in arr {
                let cid = c.get("id").and_then(|v| v.as_str()).unwrap_or("");
                if cid.is_empty() {
                    continue;
                }
                let nombre = c.get("name").and_then(|v| v.as_str()).unwrap_or("Campaña");
                let obj = c.get("objective").and_then(|v| v.as_str()).unwrap_or("");
                let est = c.get("effective_status").or_else(|| c.get("status")).and_then(|v| v.as_str()).unwrap_or("PAUSED");
                let daily_cents = c
                    .get("daily_budget")
                    .and_then(|v| v.as_str().and_then(|s| s.parse::<i64>().ok()).or_else(|| v.as_i64()))
                    .unwrap_or(0);
                let daily_dec = Decimal::new(daily_cents, 2);
                let _ = koux_db::upsert_meta_campaign(
                    &st.pool,
                    cid,
                    nombre,
                    obj,
                    est,
                    daily_dec,
                    &cfg.moneda_cuenta,
                )
                .await;
            }
        }
    }

    if let Ok(ins) = client.get_insights("campaign", "last_30d", 500).await {
        if let Some(arr) = ins.get("data").and_then(|v| v.as_array()) {
            for row in arr {
                let cid = row.get("campaign_id").and_then(|v| v.as_str()).unwrap_or("");
                let fecha = row.get("date_start").and_then(|v| v.as_str()).unwrap_or("");
                if cid.is_empty() || fecha.is_empty() {
                    continue;
                }
                let parse_dec = |key: &str| -> Decimal {
                    row.get(key)
                        .and_then(|v| v.as_str())
                        .and_then(|s| s.parse::<Decimal>().ok())
                        .unwrap_or(Decimal::ZERO)
                };
                let parse_int = |key: &str| -> i64 {
                    row.get(key)
                        .and_then(|v| v.as_str().and_then(|s| s.parse::<i64>().ok()).or_else(|| v.as_i64()))
                        .unwrap_or(0)
                };

                let gasto = parse_dec("spend");
                let gasto_ars = (gasto * usd_rate).round_dp(2);
                let impresiones = parse_int("impressions");
                let alcance = parse_int("reach");
                let clics = parse_int("clicks");
                let ctr = parse_dec("ctr").round_dp(3);
                let cpc_ars = (parse_dec("cpc") * usd_rate).round_dp(2);
                let cpm_ars = (parse_dec("cpm") * usd_rate).round_dp(2);

                let mut compras: i64 = 0;
                if let Some(actions) = row.get("actions").and_then(|v| v.as_array()) {
                    for a in actions {
                        let at = a.get("action_type").and_then(|v| v.as_str()).unwrap_or("");
                        if at == "purchase" || at == "omni_purchase" {
                            compras = a
                                .get("value")
                                .and_then(|v| v.as_str())
                                .and_then(|s| s.parse::<f64>().ok())
                                .map(|n| n.round() as i64)
                                .unwrap_or(0);
                            break;
                        }
                    }
                }

                let mut valor_compras = Decimal::ZERO;
                if let Some(vals) = row.get("action_values").and_then(|v| v.as_array()) {
                    for a in vals {
                        let at = a.get("action_type").and_then(|v| v.as_str()).unwrap_or("");
                        if at == "purchase" || at == "omni_purchase" {
                            valor_compras = a
                                .get("value")
                                .and_then(|v| v.as_str())
                                .and_then(|s| s.parse::<Decimal>().ok())
                                .unwrap_or(Decimal::ZERO);
                            break;
                        }
                    }
                }
                let valor_compras_ars = (valor_compras * usd_rate).round_dp(2);
                let roas = if gasto_ars > Decimal::ZERO {
                    (valor_compras_ars / gasto_ars).round_dp(3)
                } else {
                    Decimal::ZERO
                };
                let cpa_ars = if compras > 0 {
                    (gasto_ars / Decimal::from(compras)).round_dp(2)
                } else {
                    Decimal::ZERO
                };

                let _ = koux_db::upsert_meta_insight_diario(
                    &st.pool,
                    fecha,
                    "campaign",
                    cid,
                    &cfg.moneda_cuenta,
                    gasto,
                    gasto_ars,
                    impresiones,
                    alcance,
                    clics,
                    ctr,
                    cpc_ars,
                    cpm_ars,
                    compras,
                    valor_compras_ars,
                    roas,
                    cpa_ars,
                )
                .await;
            }
        }
    }

    Ok(Redirect::to("/ui/meta/ads"))
}

#[derive(Deserialize)]
pub struct VincularModeloForm {
    pub campana_id: i64,
    pub modelo_id: Option<String>,
}

pub async fn ui_meta_ads_vincular_modelo_post(
    State(st): State<AppState>,
    Form(f): Form<VincularModeloForm>,
) -> Result<Redirect, ApiError> {
    let mid = f.modelo_id.as_deref().and_then(|s| s.trim().parse::<i64>().ok());
    koux_db::vincular_campana_modelo(&st.pool, f.campana_id, mid).await?;
    Ok(Redirect::to("/ui/meta/ads"))
}

#[derive(Deserialize)]
pub struct CampanaEstadoForm {
    pub estado: String,
    pub presupuesto_diario: Option<String>,
}

pub async fn ui_meta_ads_campana_estado_post(
    State(st): State<AppState>,
    Path(id): Path<i64>,
    Form(f): Form<CampanaEstadoForm>,
) -> Result<Redirect, ApiError> {
    let meta_cid: Option<String> = sqlx::query_scalar("SELECT meta_campaign_id FROM meta_campana WHERE id = ?")
        .bind(id)
        .fetch_optional(&st.pool)
        .await?;

    let new_status = if f.estado.trim().eq_ignore_ascii_case("ACTIVE") {
        "ACTIVE"
    } else {
        "PAUSED"
    };
    let budget_dec: Option<Decimal> = f
        .presupuesto_diario
        .as_deref()
        .map(str::trim)
        .filter(|s| !s.is_empty())
        .and_then(|s| s.replace(',', ".").parse::<Decimal>().ok());

    if let Some(cid) = meta_cid {
        if let Ok(client) = build_meta_client(&st).await {
            if client.is_configured() {
                let cents = budget_dec.map(|d| (d * Decimal::from(100)).to_string().split('.').next().unwrap_or("0").parse::<i64>().unwrap_or(0));
                let _ = client.update_campaign(&cid, Some(new_status), cents).await;
            }
        }
    }

    if let Some(b) = budget_dec {
        sqlx::query("UPDATE meta_campana SET estado = ?, presupuesto_diario = ? WHERE id = ?")
            .bind(new_status)
            .bind(b)
            .bind(id)
            .execute(&st.pool)
            .await?;
    } else {
        sqlx::query("UPDATE meta_campana SET estado = ? WHERE id = ?")
            .bind(new_status)
            .bind(id)
            .execute(&st.pool)
            .await?;
    }
    Ok(Redirect::to("/ui/meta/ads"))
}

// ─── Configuración Unificada Meta ─────────────────────────────────────────────

pub async fn ui_meta_configuracion_get(State(st): State<AppState>) -> Result<Html<String>, ApiError> {
    let cfg = koux_db::get_meta_config(&st.pool).await.unwrap_or_default();
    let tmpl = st.tpl.get_template("meta/configuracion.html").map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            app_name => "Koux Flexible",
            username => "Koux",
            cfg => cfg,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

#[derive(Deserialize)]
pub struct MetaConfigForm {
    pub app_id: Option<String>,
    pub app_secret: Option<String>,
    pub webhook_verify_token: Option<String>,
    pub access_token: Option<String>,
    pub whatsapp_phone_number_id: Option<String>,
    pub whatsapp_waba_id: Option<String>,
    pub instagram_account_id: Option<String>,
    pub facebook_page_id: Option<String>,
    pub ad_account_id: Option<String>,
    pub pixel_id: Option<String>,
    pub moneda_cuenta: Option<String>,
    pub activo: Option<String>,
}

pub async fn ui_meta_configuracion_post(
    State(st): State<AppState>,
    Form(f): Form<MetaConfigForm>,
) -> Result<Redirect, ApiError> {
    let prev = koux_db::get_meta_config(&st.pool).await.unwrap_or_default();
    let cfg = koux_db::MetaConfigRow {
        id: prev.id,
        app_id: f.app_id.unwrap_or(prev.app_id),
        app_secret: f.app_secret.filter(|s| !s.trim().is_empty()).unwrap_or(prev.app_secret),
        webhook_verify_token: f.webhook_verify_token.unwrap_or(prev.webhook_verify_token),
        access_token: f.access_token.filter(|s| !s.trim().is_empty()).unwrap_or(prev.access_token),
        whatsapp_phone_number_id: f.whatsapp_phone_number_id.unwrap_or(prev.whatsapp_phone_number_id),
        whatsapp_waba_id: f.whatsapp_waba_id.unwrap_or(prev.whatsapp_waba_id),
        instagram_account_id: f.instagram_account_id.unwrap_or(prev.instagram_account_id),
        facebook_page_id: f.facebook_page_id.unwrap_or(prev.facebook_page_id),
        ad_account_id: f.ad_account_id.unwrap_or(prev.ad_account_id),
        pixel_id: f.pixel_id.unwrap_or(prev.pixel_id),
        moneda_cuenta: f.moneda_cuenta.unwrap_or_else(|| "ARS".to_string()),
        activo: f.activo.is_some(),
    };
    koux_db::upsert_meta_config(&st.pool, &cfg).await?;
    Ok(Redirect::to("/ui/meta/configuracion"))
}

// ─── JSON APIs para Gráficos / MCP ────────────────────────────────────────────

pub async fn api_meta_insights(
    State(st): State<AppState>,
    Query(q): Query<MetaDashboardQuery>,
) -> Result<Json<koux_db::MetaAdsDashboardReport>, ApiError> {
    Ok(Json(koux_db::get_meta_ads_dashboard(&st.pool, q.dias.unwrap_or(30)).await?))
}

pub async fn api_meta_publicaciones(
    State(st): State<AppState>,
    Query(q): Query<MetaPubsQuery>,
) -> Result<Json<Vec<koux_db::MetaPublicacionRow>>, ApiError> {
    Ok(Json(
        koux_db::list_meta_publicaciones(&st.pool, q.plataforma.as_deref(), q.estado.as_deref(), 100).await?,
    ))
}
