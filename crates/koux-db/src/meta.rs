use anyhow::Result;
use rust_decimal::Decimal;
use serde::Serialize;
use sqlx::{MySqlPool, Row};

use crate::costos::copilot_ads_calcular_be_roas;

pub async fn ensure_meta_schema(pool: &MySqlPool) -> Result<()> {
    let stmts = [
        "ALTER TABLE chat_center_configuracionmeta ADD COLUMN IF NOT EXISTS ad_account_id VARCHAR(64) NOT NULL DEFAULT ''",
        "ALTER TABLE chat_center_configuracionmeta ADD COLUMN IF NOT EXISTS pixel_id VARCHAR(64) NOT NULL DEFAULT ''",
        "ALTER TABLE chat_center_configuracionmeta ADD COLUMN IF NOT EXISTS capi_access_token LONGTEXT NULL",
        "ALTER TABLE chat_center_configuracionmeta ADD COLUMN IF NOT EXISTS token_expires_at DATETIME(6) NULL",
        "ALTER TABLE chat_center_configuracionmeta ADD COLUMN IF NOT EXISTS moneda_cuenta VARCHAR(3) NOT NULL DEFAULT 'ARS'",
        "CREATE TABLE IF NOT EXISTS meta_publicacion (
            id BIGINT AUTO_INCREMENT PRIMARY KEY,
            plataforma VARCHAR(20) NOT NULL DEFAULT 'instagram',
            tipo_formato VARCHAR(20) NOT NULL DEFAULT 'image',
            estado VARCHAR(20) NOT NULL DEFAULT 'borrador',
            copy_texto LONGTEXT NOT NULL,
            hashtags TEXT NOT NULL,
            media_urls_json LONGTEXT NOT NULL,
            modelo_id BIGINT NULL,
            programada_para DATETIME(6) NULL,
            publicada_en DATETIME(6) NULL,
            ig_creation_id VARCHAR(120) NOT NULL DEFAULT '',
            ig_media_id VARCHAR(120) NOT NULL DEFAULT '',
            fb_post_id VARCHAR(120) NOT NULL DEFAULT '',
            permalink VARCHAR(500) NOT NULL DEFAULT '',
            error_detalle LONGTEXT NOT NULL,
            creado_por_id INT NULL,
            creado_en DATETIME(6) NOT NULL,
            actualizado_en DATETIME(6) NOT NULL,
            INDEX idx_meta_pub_estado (estado, programada_para),
            INDEX idx_meta_pub_modelo (modelo_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS meta_publicacion_metrica (
            id BIGINT AUTO_INCREMENT PRIMARY KEY,
            publicacion_id BIGINT NOT NULL,
            fecha_snapshot DATETIME(6) NOT NULL,
            impresiones INT NOT NULL DEFAULT 0,
            alcance INT NOT NULL DEFAULT 0,
            likes INT NOT NULL DEFAULT 0,
            comentarios INT NOT NULL DEFAULT 0,
            compartidos INT NOT NULL DEFAULT 0,
            guardados INT NOT NULL DEFAULT 0,
            clics_perfil INT NOT NULL DEFAULT 0,
            engagement_rate DECIMAL(6,2) NOT NULL DEFAULT 0.00,
            INDEX idx_meta_pub_met_pub (publicacion_id, fecha_snapshot)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS meta_campana (
            id BIGINT AUTO_INCREMENT PRIMARY KEY,
            meta_campaign_id VARCHAR(64) NOT NULL UNIQUE,
            nombre VARCHAR(255) NOT NULL,
            objetivo VARCHAR(80) NOT NULL DEFAULT '',
            estado VARCHAR(30) NOT NULL DEFAULT 'PAUSED',
            presupuesto_diario DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            presupuesto_total DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            moneda VARCHAR(3) NOT NULL DEFAULT 'ARS',
            modelo_id BIGINT NULL,
            utm_campaign VARCHAR(150) NOT NULL DEFAULT '',
            sincronizado_en DATETIME(6) NOT NULL,
            INDEX idx_meta_camp_modelo (modelo_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS meta_adset (
            id BIGINT AUTO_INCREMENT PRIMARY KEY,
            meta_adset_id VARCHAR(64) NOT NULL UNIQUE,
            campana_id BIGINT NOT NULL,
            nombre VARCHAR(255) NOT NULL,
            estado VARCHAR(30) NOT NULL DEFAULT 'PAUSED',
            presupuesto_diario DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            optimization_goal VARCHAR(80) NOT NULL DEFAULT '',
            billing_event VARCHAR(80) NOT NULL DEFAULT '',
            targeting_json LONGTEXT NOT NULL,
            modelo_id BIGINT NULL,
            sincronizado_en DATETIME(6) NOT NULL,
            INDEX idx_meta_adset_camp (campana_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS meta_anuncio (
            id BIGINT AUTO_INCREMENT PRIMARY KEY,
            meta_ad_id VARCHAR(64) NOT NULL UNIQUE,
            adset_id BIGINT NOT NULL,
            nombre VARCHAR(255) NOT NULL,
            estado VARCHAR(30) NOT NULL DEFAULT 'PAUSED',
            creative_id VARCHAR(64) NOT NULL DEFAULT '',
            thumbnail_url VARCHAR(500) NOT NULL DEFAULT '',
            primary_text LONGTEXT NOT NULL,
            headline VARCHAR(255) NOT NULL DEFAULT '',
            cta VARCHAR(60) NOT NULL DEFAULT '',
            destination_url VARCHAR(500) NOT NULL DEFAULT '',
            publicacion_id BIGINT NULL,
            sincronizado_en DATETIME(6) NOT NULL,
            INDEX idx_meta_ad_adset (adset_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS meta_ads_insight_diario (
            id BIGINT AUTO_INCREMENT PRIMARY KEY,
            fecha DATE NOT NULL,
            nivel VARCHAR(20) NOT NULL DEFAULT 'campaign',
            meta_object_id VARCHAR(64) NOT NULL,
            moneda VARCHAR(3) NOT NULL DEFAULT 'ARS',
            gasto DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            gasto_ars DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            impresiones INT NOT NULL DEFAULT 0,
            alcance INT NOT NULL DEFAULT 0,
            clics INT NOT NULL DEFAULT 0,
            ctr DECIMAL(6,3) NOT NULL DEFAULT 0.000,
            cpc_ars DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            cpm_ars DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            add_to_cart INT NOT NULL DEFAULT 0,
            initiate_checkout INT NOT NULL DEFAULT 0,
            compras_meta INT NOT NULL DEFAULT 0,
            valor_compras_meta_ars DECIMAL(14,2) NOT NULL DEFAULT 0.00,
            roas_meta DECIMAL(8,3) NOT NULL DEFAULT 0.000,
            cpa_meta_ars DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            UNIQUE KEY uniq_meta_insight (fecha, nivel, meta_object_id),
            INDEX idx_meta_insight_obj (nivel, meta_object_id, fecha)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ];
    for sql in stmts {
        sqlx::query(sql).execute(pool).await?;
    }
    Ok(())
}

#[derive(Debug, Clone, Serialize)]
pub struct MetaConfigRow {
    pub id: i64,
    pub app_id: String,
    pub app_secret: String,
    pub webhook_verify_token: String,
    pub access_token: String,
    pub whatsapp_phone_number_id: String,
    pub whatsapp_waba_id: String,
    pub instagram_account_id: String,
    pub facebook_page_id: String,
    pub ad_account_id: String,
    pub pixel_id: String,
    pub moneda_cuenta: String,
    pub activo: bool,
}

impl Default for MetaConfigRow {
    fn default() -> Self {
        Self {
            id: 0,
            app_id: String::new(),
            app_secret: String::new(),
            webhook_verify_token: String::new(),
            access_token: String::new(),
            whatsapp_phone_number_id: String::new(),
            whatsapp_waba_id: String::new(),
            instagram_account_id: String::new(),
            facebook_page_id: String::new(),
            ad_account_id: String::new(),
            pixel_id: String::new(),
            moneda_cuenta: "ARS".to_string(),
            activo: false,
        }
    }
}

pub async fn get_meta_config(pool: &MySqlPool) -> Result<MetaConfigRow> {
    let row = sqlx::query(
        "SELECT id, COALESCE(app_id, '') AS app_id, COALESCE(app_secret, '') AS app_secret, \
         COALESCE(webhook_verify_token, '') AS webhook_verify_token, \
         COALESCE(access_token, '') AS access_token, \
         COALESCE(whatsapp_phone_number_id, '') AS whatsapp_phone_number_id, \
         COALESCE(whatsapp_waba_id, '') AS whatsapp_waba_id, \
         COALESCE(instagram_account_id, '') AS instagram_account_id, \
         COALESCE(facebook_page_id, '') AS facebook_page_id, \
         COALESCE(ad_account_id, '') AS ad_account_id, \
         COALESCE(pixel_id, '') AS pixel_id, \
         COALESCE(moneda_cuenta, 'ARS') AS moneda_cuenta, \
         activo \
         FROM chat_center_configuracionmeta ORDER BY id ASC LIMIT 1",
    )
    .fetch_optional(pool)
    .await?;

    Ok(match row {
        Some(r) => MetaConfigRow {
            id: r.get("id"),
            app_id: r.get("app_id"),
            app_secret: r.get("app_secret"),
            webhook_verify_token: r.get("webhook_verify_token"),
            access_token: r.get("access_token"),
            whatsapp_phone_number_id: r.get("whatsapp_phone_number_id"),
            whatsapp_waba_id: r.get("whatsapp_waba_id"),
            instagram_account_id: r.get("instagram_account_id"),
            facebook_page_id: r.get("facebook_page_id"),
            ad_account_id: r.get("ad_account_id"),
            pixel_id: r.get("pixel_id"),
            moneda_cuenta: r.get("moneda_cuenta"),
            activo: r.get::<i8, _>("activo") != 0,
        },
        None => MetaConfigRow::default(),
    })
}

pub async fn upsert_meta_config(pool: &MySqlPool, cfg: &MetaConfigRow) -> Result<()> {
    let existing_id: Option<i64> =
        sqlx::query_scalar("SELECT id FROM chat_center_configuracionmeta ORDER BY id ASC LIMIT 1")
            .fetch_optional(pool)
            .await?;

    let act_norm = if !cfg.ad_account_id.trim().is_empty() && !cfg.ad_account_id.trim().starts_with("act_") {
        format!("act_{}", cfg.ad_account_id.trim())
    } else {
        cfg.ad_account_id.trim().to_string()
    };

    if let Some(id) = existing_id {
        sqlx::query(
            "UPDATE chat_center_configuracionmeta SET \
             app_id = ?, app_secret = ?, webhook_verify_token = ?, access_token = ?, \
             whatsapp_phone_number_id = ?, whatsapp_waba_id = ?, \
             instagram_account_id = ?, facebook_page_id = ?, \
             ad_account_id = ?, pixel_id = ?, moneda_cuenta = ?, activo = ?, actualizado_en = NOW(6) \
             WHERE id = ?",
        )
        .bind(cfg.app_id.trim())
        .bind(cfg.app_secret.trim())
        .bind(cfg.webhook_verify_token.trim())
        .bind(cfg.access_token.trim())
        .bind(cfg.whatsapp_phone_number_id.trim())
        .bind(cfg.whatsapp_waba_id.trim())
        .bind(cfg.instagram_account_id.trim())
        .bind(cfg.facebook_page_id.trim())
        .bind(&act_norm)
        .bind(cfg.pixel_id.trim())
        .bind(if cfg.moneda_cuenta == "USD" { "USD" } else { "ARS" })
        .bind(if cfg.activo { 1i8 } else { 0i8 })
        .bind(id)
        .execute(pool)
        .await?;
    } else {
        sqlx::query(
            "INSERT INTO chat_center_configuracionmeta \
             (app_id, app_secret, webhook_verify_token, access_token, whatsapp_phone_number_id, whatsapp_waba_id, \
              instagram_account_id, facebook_page_id, ad_account_id, pixel_id, moneda_cuenta, activo, \
              fallback_activo, fallback_estado, fallback_secret, actualizado_en) \
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, '', '', NOW(6))",
        )
        .bind(cfg.app_id.trim())
        .bind(cfg.app_secret.trim())
        .bind(cfg.webhook_verify_token.trim())
        .bind(cfg.access_token.trim())
        .bind(cfg.whatsapp_phone_number_id.trim())
        .bind(cfg.whatsapp_waba_id.trim())
        .bind(cfg.instagram_account_id.trim())
        .bind(cfg.facebook_page_id.trim())
        .bind(&act_norm)
        .bind(cfg.pixel_id.trim())
        .bind(if cfg.moneda_cuenta == "USD" { "USD" } else { "ARS" })
        .bind(if cfg.activo { 1i8 } else { 0i8 })
        .execute(pool)
        .await?;
    }
    Ok(())
}

// ─── Publicaciones Orgánicas IG / FB ──────────────────────────────────────────

#[derive(Debug, Clone, Serialize)]
pub struct MetaPublicacionRow {
    pub id: i64,
    pub plataforma: String,
    pub tipo_formato: String,
    pub estado: String,
    pub copy_texto: String,
    pub hashtags: String,
    pub media_urls_json: String,
    pub first_media_url: String,
    pub modelo_id: Option<i64>,
    pub modelo_label: String,
    pub programada_para: String,
    pub publicada_en: String,
    pub ig_media_id: String,
    pub fb_post_id: String,
    pub permalink: String,
    pub error_detalle: String,
    pub impresiones: i64,
    pub alcance: i64,
    pub likes: i64,
    pub comentarios: i64,
    pub guardados: i64,
}

pub async fn list_meta_publicaciones(
    pool: &MySqlPool,
    plataforma: Option<&str>,
    estado: Option<&str>,
    limit: usize,
) -> Result<Vec<MetaPublicacionRow>> {
    let mut sql = String::from(
        "SELECT p.id, p.plataforma, p.tipo_formato, p.estado, p.copy_texto, p.hashtags, \
         p.media_urls_json, p.modelo_id, \
         COALESCE(CONCAT(m.nombre, ' (', m.color, ')'), '') AS modelo_label, \
         COALESCE(DATE_FORMAT(p.programada_para, '%d/%m/%Y %H:%i'), '') AS prog_str, \
         COALESCE(DATE_FORMAT(p.publicada_en, '%d/%m/%Y %H:%i'), '') AS pub_str, \
         p.ig_media_id, p.fb_post_id, p.permalink, p.error_detalle, \
         COALESCE(met.impresiones, 0) AS impresiones, \
         COALESCE(met.alcance, 0) AS alcance, \
         COALESCE(met.likes, 0) AS likes, \
         COALESCE(met.comentarios, 0) AS comentarios, \
         COALESCE(met.guardados, 0) AS guardados \
         FROM meta_publicacion p \
         LEFT JOIN produccion_modelo m ON m.id = p.modelo_id \
         LEFT JOIN ( \
             SELECT pm1.* FROM meta_publicacion_metrica pm1 \
             INNER JOIN (SELECT publicacion_id, MAX(id) AS max_id FROM meta_publicacion_metrica GROUP BY publicacion_id) pm2 \
             ON pm1.id = pm2.max_id \
         ) met ON met.publicacion_id = p.id \
         WHERE 1=1 ",
    );
    if let Some(pl) = plataforma.map(str::trim).filter(|s| !s.is_empty() && *s != "todas") {
        sql.push_str(&format!(" AND p.plataforma = '{}' ", pl.replace('\'', "")));
    }
    if let Some(es) = estado.map(str::trim).filter(|s| !s.is_empty() && *s != "todos") {
        sql.push_str(&format!(" AND p.estado = '{}' ", es.replace('\'', "")));
    }
    sql.push_str(" ORDER BY COALESCE(p.programada_para, p.creado_en) DESC, p.id DESC LIMIT ?");

    let rows = sqlx::query(&sql)
        .bind(limit.clamp(1, 200) as i64)
        .fetch_all(pool)
        .await?;

    Ok(rows
        .into_iter()
        .map(|r| {
            let media_json: String = r.get("media_urls_json");
            let first_media = serde_json::from_str::<Vec<String>>(&media_json)
                .ok()
                .and_then(|v| v.into_iter().next())
                .unwrap_or_default();
            MetaPublicacionRow {
                id: r.get("id"),
                plataforma: r.get("plataforma"),
                tipo_formato: r.get("tipo_formato"),
                estado: r.get("estado"),
                copy_texto: r.get("copy_texto"),
                hashtags: r.get("hashtags"),
                media_urls_json: media_json,
                first_media_url: first_media,
                modelo_id: r.get("modelo_id"),
                modelo_label: r.get("modelo_label"),
                programada_para: r.get("prog_str"),
                publicada_en: r.get("pub_str"),
                ig_media_id: r.get("ig_media_id"),
                fb_post_id: r.get("fb_post_id"),
                permalink: r.get("permalink"),
                error_detalle: r.get("error_detalle"),
                impresiones: r.get("impresiones"),
                alcance: r.get("alcance"),
                likes: r.get("likes"),
                comentarios: r.get("comentarios"),
                guardados: r.get("guardados"),
            }
        })
        .collect())
}

pub async fn create_meta_publicacion(
    pool: &MySqlPool,
    plataforma: &str,
    tipo_formato: &str,
    estado: &str,
    copy_texto: &str,
    hashtags: &str,
    media_urls: &[String],
    modelo_id: Option<i64>,
    programada_para: Option<&str>,
    creado_por_id: Option<i32>,
) -> Result<i64> {
    let media_json = serde_json::to_string(media_urls)?;
    let prog = programada_para
        .map(str::trim)
        .filter(|s| !s.is_empty())
        .map(|s| s.replace('T', " "));
    let res = sqlx::query(
        "INSERT INTO meta_publicacion \
         (plataforma, tipo_formato, estado, copy_texto, hashtags, media_urls_json, modelo_id, \
          programada_para, error_detalle, creado_por_id, creado_en, actualizado_en) \
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, '', ?, NOW(6), NOW(6))",
    )
    .bind(plataforma)
    .bind(tipo_formato)
    .bind(estado)
    .bind(copy_texto)
    .bind(hashtags)
    .bind(media_json)
    .bind(modelo_id)
    .bind(prog)
    .bind(creado_por_id)
    .execute(pool)
    .await?;
    Ok(res.last_insert_id() as i64)
}

pub async fn mark_meta_publicacion_result(
    pool: &MySqlPool,
    id: i64,
    estado: &str,
    ig_creation_id: &str,
    ig_media_id: &str,
    fb_post_id: &str,
    error_detalle: &str,
) -> Result<()> {
    sqlx::query(
        "UPDATE meta_publicacion SET estado = ?, ig_creation_id = ?, ig_media_id = ?, fb_post_id = ?, \
         error_detalle = ?, publicada_en = IF(? = 'publicada', NOW(6), publicada_en), actualizado_en = NOW(6) \
         WHERE id = ?",
    )
    .bind(estado)
    .bind(ig_creation_id)
    .bind(ig_media_id)
    .bind(fb_post_id)
    .bind(error_detalle)
    .bind(estado)
    .bind(id)
    .execute(pool)
    .await?;
    Ok(())
}

// ─── Meta Ads + Rentabilidad Real Koux ────────────────────────────────────────

#[derive(Debug, Clone, Serialize)]
pub struct MetaCampanaDashboardRow {
    pub id: i64,
    pub meta_campaign_id: String,
    pub nombre: String,
    pub objetivo: String,
    pub estado: String,
    pub presupuesto_diario: Decimal,
    pub moneda: String,
    pub modelo_id: Option<i64>,
    pub modelo_nombre: String,
    pub stock_disponible: i64,
    pub gasto_ars: Decimal,
    pub impresiones: i64,
    pub clics: i64,
    pub compras_meta: i64,
    pub valor_compras_meta_ars: Decimal,
    pub roas_meta: Decimal,
    pub cpa_meta_ars: Decimal,
    pub be_roas: Decimal,
    pub max_cpa_ars: Decimal,
    pub ganancia_neta_estimada_ars: Decimal,
    pub estado_rentabilidad: String,
}

#[derive(Debug, Clone, Serialize)]
pub struct MetaAdsInsightSerieRow {
    pub fecha: String,
    pub gasto_ars: Decimal,
    pub valor_compras_ars: Decimal,
    pub roas: Decimal,
    pub compras: i64,
}

#[derive(Debug, Clone, Serialize)]
pub struct MetaAdsDashboardReport {
    pub dias: i64,
    pub gasto_total_ars: Decimal,
    pub ingresos_meta_ars: Decimal,
    pub ventas_koux_totales_ars: Decimal,
    pub mer_global: Decimal,
    pub roas_promedio: Decimal,
    pub compras_totales: i64,
    pub cpa_promedio_ars: Decimal,
    pub campanas_bajo_be: usize,
    pub campanas_sin_stock: usize,
    pub campanas: Vec<MetaCampanaDashboardRow>,
    pub serie_diaria: Vec<MetaAdsInsightSerieRow>,
}

pub async fn get_meta_ads_dashboard(pool: &MySqlPool, dias: i64) -> Result<MetaAdsDashboardReport> {
    let dias = dias.clamp(1, 365);
    let camp_rows = sqlx::query(
        "SELECT c.id, c.meta_campaign_id, c.nombre, c.objetivo, c.estado, \
         c.presupuesto_diario, c.moneda, c.modelo_id, \
         COALESCE(CONCAT(m.nombre, ' (', m.color, ')'), '') AS modelo_nombre, \
         COALESCE(SUM(ins.gasto_ars), 0) AS gasto_ars, \
         COALESCE(SUM(ins.impresiones), 0) AS impresiones, \
         COALESCE(SUM(ins.clics), 0) AS clics, \
         COALESCE(SUM(ins.compras_meta), 0) AS compras_meta, \
         COALESCE(SUM(ins.valor_compras_meta_ars), 0) AS valor_compras_ars \
         FROM meta_campana c \
         LEFT JOIN produccion_modelo m ON m.id = c.modelo_id \
         LEFT JOIN meta_ads_insight_diario ins \
           ON ins.nivel = 'campaign' AND ins.meta_object_id = c.meta_campaign_id \
           AND ins.fecha >= DATE_SUB(CURDATE(), INTERVAL ? DAY) \
         GROUP BY c.id, c.meta_campaign_id, c.nombre, c.objetivo, c.estado, \
                  c.presupuesto_diario, c.moneda, c.modelo_id, m.nombre, m.color \
         ORDER BY gasto_ars DESC, c.id DESC",
    )
    .bind(dias)
    .fetch_all(pool)
    .await?;

    let mut campanas = Vec::with_capacity(camp_rows.len());
    let mut gasto_total_ars = Decimal::ZERO;
    let mut ingresos_meta_ars = Decimal::ZERO;
    let mut compras_totales: i64 = 0;
    let mut campanas_bajo_be = 0usize;
    let mut campanas_sin_stock = 0usize;

    for r in camp_rows {
        let modelo_id: Option<i64> = r.get("modelo_id");
        let gasto_ars: Decimal = r.get("gasto_ars");
        let compras_meta: i64 = r.get("compras_meta");
        let valor_compras_meta_ars: Decimal = r.get("valor_compras_ars");

        gasto_total_ars += gasto_ars;
        ingresos_meta_ars += valor_compras_meta_ars;
        compras_totales += compras_meta;

        let roas_meta = if gasto_ars > Decimal::ZERO {
            (valor_compras_meta_ars / gasto_ars).round_dp(2)
        } else {
            Decimal::ZERO
        };
        let cpa_meta_ars = if compras_meta > 0 {
            (gasto_ars / Decimal::from(compras_meta)).round_dp(2)
        } else {
            Decimal::ZERO
        };

        let mut be_roas = Decimal::ZERO;
        let mut max_cpa_ars = Decimal::ZERO;
        let mut margen_pct = Decimal::ZERO;
        let mut stock_disponible: i64 = -1;

        if let Some(mid) = modelo_id {
            if let Ok(be) = copilot_ads_calcular_be_roas(pool, &mid.to_string(), None, 0, Decimal::ZERO).await {
                be_roas = be.be_roas;
                max_cpa_ars = be.max_cpa_ars;
                margen_pct = be.margen_contribucion_pct;
            }
            stock_disponible = sqlx::query_scalar::<_, i64>(
                "SELECT COUNT(*) FROM produccion_unidadfisica \
                 WHERE modelo_id = ? AND is_deleted = 0 AND estado_produccion = 'STOCK' \
                 AND deposito_id IS NULL AND pedido_id IS NULL",
            )
            .bind(mid)
            .fetch_one(pool)
            .await
            .unwrap_or(0);
            if stock_disponible == 0 {
                campanas_sin_stock += 1;
            }
        }

        let ganancia_neta_estimada_ars = if margen_pct > Decimal::ZERO {
            ((valor_compras_meta_ars * (margen_pct / Decimal::from(100))) - gasto_ars).round_dp(2)
        } else {
            (valor_compras_meta_ars - gasto_ars).round_dp(2)
        };

        let estado_rentabilidad = if modelo_id.is_none() {
            "SIN_VINCULAR".to_string()
        } else if stock_disponible == 0 {
            "SIN_STOCK".to_string()
        } else if gasto_ars == Decimal::ZERO {
            "SIN_GASTO".to_string()
        } else if be_roas > Decimal::ZERO && roas_meta < be_roas {
            campanas_bajo_be += 1;
            "BAJO_BE".to_string()
        } else {
            "RENTABLE".to_string()
        };

        campanas.push(MetaCampanaDashboardRow {
            id: r.get("id"),
            meta_campaign_id: r.get("meta_campaign_id"),
            nombre: r.get("nombre"),
            objetivo: r.get("objetivo"),
            estado: r.get("estado"),
            presupuesto_diario: r.get("presupuesto_diario"),
            moneda: r.get("moneda"),
            modelo_id,
            modelo_nombre: r.get("modelo_nombre"),
            stock_disponible,
            gasto_ars,
            impresiones: r.get("impresiones"),
            clics: r.get("clics"),
            compras_meta,
            valor_compras_meta_ars,
            roas_meta,
            cpa_meta_ars,
            be_roas,
            max_cpa_ars,
            ganancia_neta_estimada_ars,
            estado_rentabilidad,
        });
    }

    let serie_rows = sqlx::query(
        "SELECT DATE_FORMAT(fecha, '%Y-%m-%d') AS f, \
         COALESCE(SUM(gasto_ars), 0) AS gasto, \
         COALESCE(SUM(valor_compras_meta_ars), 0) AS valor, \
         COALESCE(SUM(compras_meta), 0) AS compras \
         FROM meta_ads_insight_diario \
         WHERE nivel = 'campaign' AND fecha >= DATE_SUB(CURDATE(), INTERVAL ? DAY) \
         GROUP BY fecha ORDER BY fecha ASC",
    )
    .bind(dias)
    .fetch_all(pool)
    .await?;

    let serie_diaria = serie_rows
        .into_iter()
        .map(|r| {
            let g: Decimal = r.get("gasto");
            let v: Decimal = r.get("valor");
            let roas = if g > Decimal::ZERO { (v / g).round_dp(2) } else { Decimal::ZERO };
            MetaAdsInsightSerieRow {
                fecha: r.get("f"),
                gasto_ars: g,
                valor_compras_ars: v,
                roas,
                compras: r.get("compras"),
            }
        })
        .collect();

    let ventas_koux_totales_ars: Decimal = sqlx::query_scalar(
        "SELECT COALESCE(SUM(monto_total), 0) FROM ventas_pedido \
         WHERE is_deleted = 0 AND fecha_creacion >= DATE_SUB(CURDATE(), INTERVAL ? DAY)",
    )
    .bind(dias)
    .fetch_one(pool)
    .await
    .unwrap_or(Decimal::ZERO);

    let mer_global = if gasto_total_ars > Decimal::ZERO {
        (ventas_koux_totales_ars / gasto_total_ars).round_dp(2)
    } else {
        Decimal::ZERO
    };
    let roas_promedio = if gasto_total_ars > Decimal::ZERO {
        (ingresos_meta_ars / gasto_total_ars).round_dp(2)
    } else {
        Decimal::ZERO
    };
    let cpa_promedio_ars = if compras_totales > 0 {
        (gasto_total_ars / Decimal::from(compras_totales)).round_dp(2)
    } else {
        Decimal::ZERO
    };

    Ok(MetaAdsDashboardReport {
        dias,
        gasto_total_ars,
        ingresos_meta_ars,
        ventas_koux_totales_ars,
        mer_global,
        roas_promedio,
        compras_totales,
        cpa_promedio_ars,
        campanas_bajo_be,
        campanas_sin_stock,
        campanas,
        serie_diaria,
    })
}

pub async fn vincular_campana_modelo(
    pool: &MySqlPool,
    campana_id: i64,
    modelo_id: Option<i64>,
) -> Result<()> {
    sqlx::query("UPDATE meta_campana SET modelo_id = ? WHERE id = ?")
        .bind(modelo_id)
        .bind(campana_id)
        .execute(pool)
        .await?;
    Ok(())
}

pub async fn upsert_meta_campaign(
    pool: &MySqlPool,
    meta_campaign_id: &str,
    nombre: &str,
    objetivo: &str,
    estado: &str,
    presupuesto_diario: Decimal,
    moneda: &str,
) -> Result<()> {
    sqlx::query(
        "INSERT INTO meta_campana \
         (meta_campaign_id, nombre, objetivo, estado, presupuesto_diario, presupuesto_total, moneda, utm_campaign, sincronizado_en) \
         VALUES (?, ?, ?, ?, ?, 0, ?, '', NOW(6)) \
         ON DUPLICATE KEY UPDATE \
         nombre = VALUES(nombre), objetivo = VALUES(objetivo), estado = VALUES(estado), \
         presupuesto_diario = VALUES(presupuesto_diario), moneda = VALUES(moneda), sincronizado_en = NOW(6)",
    )
    .bind(meta_campaign_id)
    .bind(nombre)
    .bind(objetivo)
    .bind(estado)
    .bind(presupuesto_diario)
    .bind(moneda)
    .execute(pool)
    .await?;
    Ok(())
}

pub async fn upsert_meta_insight_diario(
    pool: &MySqlPool,
    fecha: &str,
    nivel: &str,
    meta_object_id: &str,
    moneda: &str,
    gasto: Decimal,
    gasto_ars: Decimal,
    impresiones: i64,
    alcance: i64,
    clics: i64,
    ctr: Decimal,
    cpc_ars: Decimal,
    cpm_ars: Decimal,
    compras_meta: i64,
    valor_compras_meta_ars: Decimal,
    roas_meta: Decimal,
    cpa_meta_ars: Decimal,
) -> Result<()> {
    sqlx::query(
        "INSERT INTO meta_ads_insight_diario \
         (fecha, nivel, meta_object_id, moneda, gasto, gasto_ars, impresiones, alcance, clics, \
          ctr, cpc_ars, cpm_ars, compras_meta, valor_compras_meta_ars, roas_meta, cpa_meta_ars) \
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?) \
         ON DUPLICATE KEY UPDATE \
         gasto = VALUES(gasto), gasto_ars = VALUES(gasto_ars), impresiones = VALUES(impresiones), \
         alcance = VALUES(alcance), clics = VALUES(clics), ctr = VALUES(ctr), \
         cpc_ars = VALUES(cpc_ars), cpm_ars = VALUES(cpm_ars), \
         compras_meta = VALUES(compras_meta), valor_compras_meta_ars = VALUES(valor_compras_meta_ars), \
         roas_meta = VALUES(roas_meta), cpa_meta_ars = VALUES(cpa_meta_ars)",
    )
    .bind(fecha)
    .bind(nivel)
    .bind(meta_object_id)
    .bind(moneda)
    .bind(gasto)
    .bind(gasto_ars)
    .bind(impresiones)
    .bind(alcance)
    .bind(clics)
    .bind(ctr)
    .bind(cpc_ars)
    .bind(cpm_ars)
    .bind(compras_meta)
    .bind(valor_compras_meta_ars)
    .bind(roas_meta)
    .bind(cpa_meta_ars)
    .execute(pool)
    .await?;
    Ok(())
}
