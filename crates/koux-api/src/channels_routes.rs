use axum::{
    extract::{Query, State},
    response::Html,
    Json,
};
use serde::Deserialize;
use sqlx::Row;

use crate::{ApiError, AppState};

#[derive(Deserialize, Default)]
pub struct ChannelFilterQuery {
    pub q: Option<String>,
    pub estado: Option<String>,
}

async fn load_ml_publicaciones_data(
    st: &AppState,
    q: &str,
    estado: &str,
) -> Result<(Vec<serde_json::Value>, serde_json::Value), ApiError> {
    let q_low = q.trim().to_ascii_lowercase();
    let est_low = estado.trim().to_ascii_lowercase();

    let rows = sqlx::query(
        "SELECT vml.id, vml.ml_item_id, COALESCE(vml.ml_title, m.nombre) AS titulo, \
                COALESCE(vml.ml_status, 'active') AS ml_status, \
                COALESCE(vml.ml_permalink, '') AS permalink, \
                COALESCE(vml.ml_price, 0) AS ml_price, \
                COALESCE(vml.ml_available_quantity, 0) AS ml_stock, \
                m.id AS modelo_id, m.nombre AS modelo_nombre, \
                COALESCE(m.sku, '') AS sku, COALESCE(m.color, '') AS color, COALESCE(m.talle, '') AS talle, \
                COALESCE(m.imagen, '') AS imagen, \
                COALESCE(m.precio_lista, 0) AS precio_koux, \
                COALESCE(m.precio_mercadolibre, m.precio_lista, 0) AS precio_ml_sug, \
                (SELECT COUNT(*) FROM produccion_unidadfisica u \
                 WHERE u.modelo_id = m.id AND u.is_deleted = 0 AND u.estado_produccion = 'STOCK' \
                   AND u.deposito_id IS NULL AND u.pedido_id IS NULL) AS stock_local \
         FROM ventas_modelomercadolibre vml \
         JOIN produccion_modelo m ON m.id = vml.modelo_id \
         WHERE m.is_deleted = 0 \
         ORDER BY vml.id DESC LIMIT 250",
    )
    .fetch_all(&st.pool)
    .await
    .unwrap_or_default();

    let mut items = Vec::new();
    let mut activos = 0usize;
    let mut pausados = 0usize;
    let mut desfasados = 0usize;

    for r in rows {
        let ml_item_id: String = r.try_get("ml_item_id").unwrap_or_default();
        let titulo: String = r.try_get("titulo").unwrap_or_default();
        let ml_status: String = r.try_get("ml_status").unwrap_or_else(|_| "active".into());
        let permalink_raw: String = r.try_get("permalink").unwrap_or_default();
        let permalink = if permalink_raw.is_empty() && !ml_item_id.is_empty() {
            format!("https://articulo.mercadolibre.com.ar/{ml_item_id}")
        } else {
            permalink_raw
        };
        let ml_price: f64 = r.try_get::<rust_decimal::Decimal, _>("ml_price")
            .ok()
            .and_then(|d| d.to_string().parse::<f64>().ok())
            .unwrap_or(0.0);
        let precio_koux: f64 = r.try_get::<rust_decimal::Decimal, _>("precio_koux")
            .ok()
            .and_then(|d| d.to_string().parse::<f64>().ok())
            .unwrap_or(0.0);
        let precio_ml_sug: f64 = r.try_get::<rust_decimal::Decimal, _>("precio_ml_sug")
            .ok()
            .and_then(|d| d.to_string().parse::<f64>().ok())
            .unwrap_or(precio_koux);

        let effective_ml = if ml_price > 0.0 { ml_price } else { precio_ml_sug };
        let comision_ml = (effective_ml * 0.14).round();
        let neto_ml = (effective_ml - comision_ml).round();
        let margen_pct = if effective_ml > 0.0 {
            ((neto_ml / effective_ml) * 100.0).round()
        } else {
            0.0
        };
        let price_diff = (effective_ml - precio_ml_sug).abs() > 100.0;

        let is_active = ml_status.eq_ignore_ascii_case("active");
        if is_active { activos += 1; } else { pausados += 1; }
        if price_diff { desfasados += 1; }

        let modelo_nombre: String = r.try_get("modelo_nombre").unwrap_or_default();
        let sku: String = r.try_get("sku").unwrap_or_default();
        if !q_low.is_empty()
            && !ml_item_id.to_ascii_lowercase().contains(&q_low)
            && !titulo.to_ascii_lowercase().contains(&q_low)
            && !modelo_nombre.to_ascii_lowercase().contains(&q_low)
            && !sku.to_ascii_lowercase().contains(&q_low)
        {
            continue;
        }
        if est_low == "active" && !is_active { continue; }
        if est_low == "paused" && is_active { continue; }
        if est_low == "diff" && !price_diff { continue; }

        let img_raw: String = r.try_get("imagen").unwrap_or_default();
        let imagen_url = if img_raw.is_empty() || img_raw.starts_with('/') || img_raw.starts_with("http") {
            img_raw
        } else {
            format!("/media/{img_raw}")
        };

        items.push(serde_json::json!({
            "id": r.try_get::<i64, _>("id").unwrap_or(0),
            "ml_item_id": ml_item_id,
            "titulo": titulo,
            "ml_status": ml_status,
            "is_active": is_active,
            "permalink": permalink,
            "ml_price": effective_ml.round() as i64,
            "precio_koux": precio_koux.round() as i64,
            "precio_ml_sug": precio_ml_sug.round() as i64,
            "comision_ml": comision_ml as i64,
            "neto_ml": neto_ml as i64,
            "margen_pct": margen_pct as i64,
            "price_diff": price_diff,
            "ml_stock": r.try_get::<i64, _>("ml_stock").unwrap_or(0),
            "stock_local": r.try_get::<i64, _>("stock_local").unwrap_or(0),
            "modelo_id": r.try_get::<i64, _>("modelo_id").unwrap_or(0),
            "modelo_nombre": modelo_nombre,
            "sku": sku,
            "color": r.try_get::<String, _>("color").unwrap_or_default(),
            "talle": r.try_get::<String, _>("talle").unwrap_or_default(),
            "imagen_url": imagen_url,
        }));
    }

    let pending_vinculo: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM ventas_mlpendingitem WHERE resolved = 0",
    )
    .fetch_one(&st.pool)
    .await
    .unwrap_or(0);

    let stats = serde_json::json!({
        "total": activos + pausados,
        "activos": activos,
        "pausados": pausados,
        "desfasados": desfasados,
        "pending_vinculo": pending_vinculo,
    });
    Ok((items, stats))
}

pub async fn api_channels_ml_publicaciones(
    State(st): State<AppState>,
    Query(q): Query<ChannelFilterQuery>,
) -> Result<Json<serde_json::Value>, ApiError> {
    let (items, stats) = load_ml_publicaciones_data(
        &st,
        q.q.as_deref().unwrap_or(""),
        q.estado.as_deref().unwrap_or("all"),
    )
    .await?;
    Ok(Json(serde_json::json!({ "ok": true, "stats": stats, "items": items })))
}

pub async fn partial_channels_ml_publicaciones(
    State(st): State<AppState>,
    Query(q): Query<ChannelFilterQuery>,
) -> Result<Html<String>, ApiError> {
    let q_str = q.q.unwrap_or_default();
    let est_str = q.estado.unwrap_or_else(|| "all".into());
    let (items, stats) = load_ml_publicaciones_data(&st, &q_str, &est_str).await?;
    let tmpl = st
        .tpl
        .get_template("partials/ml_publicaciones_panel.html")
        .map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            items => items,
            stats => stats,
            q => q_str,
            estado => est_str,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

async fn load_woo_publicaciones_data(
    st: &AppState,
    q: &str,
    estado: &str,
) -> Result<(Vec<serde_json::Value>, serde_json::Value, String), ApiError> {
    let q_low = q.trim().to_ascii_lowercase();
    let est_low = estado.trim().to_ascii_lowercase();

    let woo_base_url: String = sqlx::query_scalar::<_, String>(
        "SELECT COALESCE(woo_base_url, '') FROM produccion_configuracionintegraciones LIMIT 1",
    )
    .fetch_optional(&st.pool)
    .await
    .ok()
    .flatten()
    .unwrap_or_default();
    let woo_clean = woo_base_url.trim_end_matches('/').to_string();

    let rows = sqlx::query(
        "SELECT m.id, m.nombre, COALESCE(m.sku, '') AS sku, \
                COALESCE(m.color, '') AS color, COALESCE(m.talle, '') AS talle, \
                COALESCE(m.imagen, '') AS imagen, \
                COALESCE(m.precio_lista, 0) AS precio_koux, \
                COALESCE(m.precio_web, m.precio_lista, 0) AS precio_woo, \
                m.woocommerce_product_id, COALESCE(m.woocommerce_sku, '') AS woo_sku, \
                (SELECT COUNT(*) FROM produccion_unidadfisica u \
                 WHERE u.modelo_id = m.id AND u.is_deleted = 0 AND u.estado_produccion = 'STOCK' \
                   AND u.deposito_id IS NULL AND u.pedido_id IS NULL) AS stock_local \
         FROM produccion_modelo m \
         WHERE m.is_deleted = 0 \
         ORDER BY (CASE WHEN m.woocommerce_product_id IS NOT NULL THEN 0 ELSE 1 END) ASC, m.nombre ASC LIMIT 250",
    )
    .fetch_all(&st.pool)
    .await
    .unwrap_or_default();

    let mut items = Vec::new();
    let mut vinculados = 0usize;
    let mut sin_vincular = 0usize;

    for r in rows {
        let woo_id: Option<i64> = r.try_get("woocommerce_product_id").ok().flatten();
        let is_linked = woo_id.map(|id| id > 0).unwrap_or(false);
        if is_linked { vinculados += 1; } else { sin_vincular += 1; }

        let nombre: String = r.try_get("nombre").unwrap_or_default();
        let sku: String = r.try_get("sku").unwrap_or_default();
        let woo_sku: String = r.try_get("woo_sku").unwrap_or_default();
        if !q_low.is_empty()
            && !nombre.to_ascii_lowercase().contains(&q_low)
            && !sku.to_ascii_lowercase().contains(&q_low)
            && !woo_sku.to_ascii_lowercase().contains(&q_low)
        {
            continue;
        }
        if est_low == "linked" && !is_linked { continue; }
        if est_low == "unlinked" && is_linked { continue; }

        let precio_koux: f64 = r.try_get::<rust_decimal::Decimal, _>("precio_koux")
            .ok()
            .and_then(|d| d.to_string().parse::<f64>().ok())
            .unwrap_or(0.0);
        let precio_woo: f64 = r.try_get::<rust_decimal::Decimal, _>("precio_woo")
            .ok()
            .and_then(|d| d.to_string().parse::<f64>().ok())
            .unwrap_or(precio_koux);
        let img_raw: String = r.try_get("imagen").unwrap_or_default();
        let imagen_url = if img_raw.is_empty() || img_raw.starts_with('/') || img_raw.starts_with("http") {
            img_raw
        } else {
            format!("/media/{img_raw}")
        };
        let admin_url = match (is_linked, woo_id, woo_clean.is_empty()) {
            (true, Some(wid), false) => format!("{woo_clean}/wp-admin/post.php?post={wid}&action=edit"),
            _ => String::new(),
        };

        items.push(serde_json::json!({
            "id": r.try_get::<i64, _>("id").unwrap_or(0),
            "nombre": nombre,
            "sku": sku,
            "woo_sku": woo_sku,
            "woo_id": woo_id,
            "is_linked": is_linked,
            "color": r.try_get::<String, _>("color").unwrap_or_default(),
            "talle": r.try_get::<String, _>("talle").unwrap_or_default(),
            "imagen_url": imagen_url,
            "precio_koux": precio_koux.round() as i64,
            "precio_woo": precio_woo.round() as i64,
            "stock_local": r.try_get::<i64, _>("stock_local").unwrap_or(0),
            "admin_url": admin_url,
        }));
    }

    let stats = serde_json::json!({
        "total": vinculados + sin_vincular,
        "vinculados": vinculados,
        "sin_vincular": sin_vincular,
    });
    Ok((items, stats, woo_clean))
}

pub async fn api_channels_woo_publicaciones(
    State(st): State<AppState>,
    Query(q): Query<ChannelFilterQuery>,
) -> Result<Json<serde_json::Value>, ApiError> {
    let (items, stats, woo_url) = load_woo_publicaciones_data(
        &st,
        q.q.as_deref().unwrap_or(""),
        q.estado.as_deref().unwrap_or("all"),
    )
    .await?;
    Ok(Json(serde_json::json!({ "ok": true, "woo_url": woo_url, "stats": stats, "items": items })))
}

pub async fn partial_channels_woo_publicaciones(
    State(st): State<AppState>,
    Query(q): Query<ChannelFilterQuery>,
) -> Result<Html<String>, ApiError> {
    let q_str = q.q.unwrap_or_default();
    let est_str = q.estado.unwrap_or_else(|| "all".into());
    let (items, stats, woo_url) = load_woo_publicaciones_data(&st, &q_str, &est_str).await?;
    let tmpl = st
        .tpl
        .get_template("partials/woo_publicaciones_panel.html")
        .map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            items => items,
            stats => stats,
            woo_url => woo_url,
            q => q_str,
            estado => est_str,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

pub async fn partial_channels_meta_publicaciones(
    State(st): State<AppState>,
) -> Result<Html<String>, ApiError> {
    let _ = koux_db::ensure_meta_schema(&st.pool).await;
    let pubs = koux_db::list_meta_publicaciones(&st.pool, None, None, 60)
        .await
        .unwrap_or_default();
    let cfg = koux_db::get_meta_config(&st.pool).await.ok();
    let tmpl = st
        .tpl
        .get_template("partials/meta_publicaciones_panel.html")
        .map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            publicaciones => pubs,
            meta_configured => cfg.as_ref().map(|c| !c.access_token.is_empty()).unwrap_or(false),
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}

pub async fn partial_channels_meta_ads(
    State(st): State<AppState>,
) -> Result<Html<String>, ApiError> {
    let _ = koux_db::ensure_meta_schema(&st.pool).await;
    let dash = koux_db::get_meta_ads_dashboard(&st.pool, 30)
        .await
        .ok();
    let modelos = sqlx::query(
        "SELECT id, nombre FROM produccion_modelo WHERE is_deleted = 0 ORDER BY nombre ASC LIMIT 120",
    )
    .fetch_all(&st.pool)
    .await
    .unwrap_or_default()
    .into_iter()
    .map(|r| serde_json::json!({ "id": r.get::<i64, _>("id"), "nombre": r.get::<String, _>("nombre") }))
    .collect::<Vec<_>>();

    let tmpl = st
        .tpl
        .get_template("partials/meta_ads_panel.html")
        .map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            dash => dash,
            modelos => modelos,
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}
