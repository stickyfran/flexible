use axum::{
    extract::{Path, Query, State},
    response::Html,
    Json,
};
use serde::Deserialize;
use sqlx::Row;

use crate::{cache::CacheTag, ApiError, AppState};

#[derive(Deserialize, Default)]
pub struct ChannelFilterQuery {
    pub q: Option<String>,
    pub estado: Option<String>,
}

const ML_PUBS_CACHE_KEY: &str = "data:channels:ml_pubs_all:v1";
const WOO_PUBS_CACHE_KEY: &str = "data:channels:woo_pubs_all:v1";
const ML_PUBS_TAGS: &[CacheTag] = &[
    CacheTag::MercadoLibre,
    CacheTag::Modelos,
    CacheTag::Stock,
    CacheTag::Precios,
];
const WOO_PUBS_TAGS: &[CacheTag] = &[
    CacheTag::WooCommerce,
    CacheTag::Modelos,
    CacheTag::Stock,
    CacheTag::Precios,
    CacheTag::Configuracion,
];

#[derive(serde::Serialize, serde::Deserialize, Clone)]
struct CachedMlDataset {
    items: Vec<serde_json::Value>,
    pending_vinculo: i64,
}

#[derive(serde::Serialize, serde::Deserialize, Clone)]
struct CachedWooDataset {
    items: Vec<serde_json::Value>,
    woo_url: String,
}

async fn fetch_ml_dataset_uncached(st: &AppState) -> CachedMlDataset {
    let rows = match sqlx::query(
        "SELECT vml.id, vml.ml_item_id, \
                COALESCE( \
                    NULLIF((SELECT p.ml_item_title FROM ventas_mlpendingitem p WHERE p.ml_item_id = vml.ml_item_id AND p.ml_item_title != '' ORDER BY p.id DESC LIMIT 1), ''), \
                    NULLIF((SELECT q.ml_item_title FROM ventas_mlquestion q WHERE q.ml_item_id = vml.ml_item_id AND q.ml_item_title != '' ORDER BY q.id DESC LIMIT 1), ''), \
                    m.nombre \
                ) AS titulo, \
                'active' AS ml_status, \
                '' AS permalink, \
                COALESCE( \
                    (SELECT p.unit_price FROM ventas_mlpendingitem p WHERE p.ml_item_id = vml.ml_item_id AND p.unit_price > 0 ORDER BY p.id DESC LIMIT 1), \
                    m.precio_lista, 0 \
                ) AS ml_price, \
                0 AS ml_stock, \
                m.id AS modelo_id, m.nombre AS modelo_nombre, \
                COALESCE(m.woocommerce_sku, '') AS sku, COALESCE(m.color, '') AS color, COALESCE(m.talle, '') AS talle, \
                COALESCE(m.imagen, '') AS imagen, \
                COALESCE(m.precio_lista, 0) AS precio_koux, \
                COALESCE(m.precio_lista, 0) AS precio_ml_sug, \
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
    {
        Ok(r) => r,
        Err(e) => {
            eprintln!("[channels_routes] ERROR load_ml_publicaciones_data: {e}");
            Vec::new()
        }
    };

    let mut items = Vec::with_capacity(rows.len());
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
        let modelo_nombre: String = r.try_get("modelo_nombre").unwrap_or_default();
        let sku: String = r.try_get("sku").unwrap_or_default();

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

    CachedMlDataset { items, pending_vinculo }
}

async fn load_ml_publicaciones_data(
    st: &AppState,
    q: &str,
    estado: &str,
) -> Result<(Vec<serde_json::Value>, serde_json::Value), ApiError> {
    let q_low = q.trim().to_ascii_lowercase();
    let est_low = estado.trim().to_ascii_lowercase();

    let raw_bytes = st
        .cache
        .get_or_load_bytes(ML_PUBS_CACHE_KEY, ML_PUBS_TAGS, || async {
            let ds = fetch_ml_dataset_uncached(st).await;
            serde_json::to_vec(&ds).map_err(anyhow::Error::from)
        })
        .await?;
    let dataset: CachedMlDataset = serde_json::from_slice(&raw_bytes)
        .map_err(anyhow::Error::from)?;

    let mut items = Vec::new();
    let mut activos = 0usize;
    let mut pausados = 0usize;
    let mut desfasados = 0usize;

    for item in dataset.items {
        let is_active = item.get("is_active").and_then(|v| v.as_bool()).unwrap_or(true);
        let price_diff = item.get("price_diff").and_then(|v| v.as_bool()).unwrap_or(false);
        if is_active { activos += 1; } else { pausados += 1; }
        if price_diff { desfasados += 1; }

        if !q_low.is_empty() {
            let matches = ["ml_item_id", "titulo", "modelo_nombre", "sku"].iter().any(|k| {
                item.get(*k)
                    .and_then(|v| v.as_str())
                    .map(|s| s.to_ascii_lowercase().contains(&q_low))
                    .unwrap_or(false)
            });
            if !matches { continue; }
        }
        if est_low == "active" && !is_active { continue; }
        if est_low == "paused" && is_active { continue; }
        if est_low == "diff" && !price_diff { continue; }

        items.push(item);
    }

    let stats = serde_json::json!({
        "total": activos + pausados,
        "activos": activos,
        "pausados": pausados,
        "desfasados": desfasados,
        "pending_vinculo": dataset.pending_vinculo,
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

async fn fetch_woo_dataset_uncached(st: &AppState) -> CachedWooDataset {
    let woo_base_url: String = sqlx::query_scalar::<_, String>(
        "SELECT COALESCE(woo_base_url, '') FROM produccion_configuracionintegraciones LIMIT 1",
    )
    .fetch_optional(&st.pool)
    .await
    .ok()
    .flatten()
    .unwrap_or_default();
    let woo_clean = woo_base_url.trim_end_matches('/').to_string();

    let rows = match sqlx::query(
        "SELECT m.id, m.nombre, COALESCE(m.woocommerce_sku, '') AS sku, \
                COALESCE(m.color, '') AS color, COALESCE(m.talle, '') AS talle, \
                COALESCE(m.imagen, '') AS imagen, \
                COALESCE(m.precio_lista, 0) AS precio_koux, \
                COALESCE(m.precio_lista, 0) AS precio_woo, \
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
    {
        Ok(r) => r,
        Err(e) => {
            eprintln!("[channels_routes] ERROR load_woo_publicaciones_data: {e}");
            Vec::new()
        }
    };

    let mut items = Vec::with_capacity(rows.len());
    for r in rows {
        let woo_id: Option<i64> = r.try_get("woocommerce_product_id").ok().flatten();
        let is_linked = woo_id.map(|id| id > 0).unwrap_or(false);
        let nombre: String = r.try_get("nombre").unwrap_or_default();
        let sku: String = r.try_get("sku").unwrap_or_default();
        let woo_sku: String = r.try_get("woo_sku").unwrap_or_default();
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

    CachedWooDataset { items, woo_url: woo_clean }
}

async fn load_woo_publicaciones_data(
    st: &AppState,
    q: &str,
    estado: &str,
) -> Result<(Vec<serde_json::Value>, serde_json::Value, String), ApiError> {
    let q_low = q.trim().to_ascii_lowercase();
    let est_low = estado.trim().to_ascii_lowercase();

    let raw_bytes = st
        .cache
        .get_or_load_bytes(WOO_PUBS_CACHE_KEY, WOO_PUBS_TAGS, || async {
            let ds = fetch_woo_dataset_uncached(st).await;
            serde_json::to_vec(&ds).map_err(anyhow::Error::from)
        })
        .await?;
    let dataset: CachedWooDataset = serde_json::from_slice(&raw_bytes)
        .map_err(anyhow::Error::from)?;

    let mut items = Vec::new();
    let mut vinculados = 0usize;
    let mut sin_vincular = 0usize;

    for item in dataset.items {
        let is_linked = item.get("is_linked").and_then(|v| v.as_bool()).unwrap_or(false);
        if is_linked { vinculados += 1; } else { sin_vincular += 1; }

        if !q_low.is_empty() {
            let matches = ["nombre", "sku", "woo_sku"].iter().any(|k| {
                item.get(*k)
                    .and_then(|v| v.as_str())
                    .map(|s| s.to_ascii_lowercase().contains(&q_low))
                    .unwrap_or(false)
            });
            if !matches { continue; }
        }
        if est_low == "linked" && !is_linked { continue; }
        if est_low == "unlinked" && is_linked { continue; }

        items.push(item);
    }

    let stats = serde_json::json!({
        "total": vinculados + sin_vincular,
        "vinculados": vinculados,
        "sin_vincular": sin_vincular,
    });
    Ok((items, stats, dataset.woo_url))
}

/// Precarga en segundo plano las publicaciones de Mercado Libre y WooCommerce en `ReactiveCache`.
/// Re-calienta automáticamente solo cuando cambia alguna época de dependencia.
pub fn spawn_channels_cache_warmer(st: AppState) {
    tokio::spawn(async move {
        tokio::time::sleep(std::time::Duration::from_secs(2)).await;
        let mut last_ml_snap = Vec::new();
        let mut last_woo_snap = Vec::new();
        loop {
            let ml_snap = st.cache.snapshot(ML_PUBS_TAGS);
            if ml_snap != last_ml_snap || st.cache.try_get_fresh(ML_PUBS_CACHE_KEY).is_none() {
                let ds = fetch_ml_dataset_uncached(&st).await;
                if let Ok(bytes) = serde_json::to_vec(&ds) {
                    let count = ds.items.len();
                    st.cache.insert_if_fresh(ML_PUBS_CACHE_KEY, bytes, ml_snap.clone());
                    last_ml_snap = ml_snap;
                    eprintln!("[channels_cache] ML precargado en fondo: {count} publicaciones");
                }
            }
            let woo_snap = st.cache.snapshot(WOO_PUBS_TAGS);
            if woo_snap != last_woo_snap || st.cache.try_get_fresh(WOO_PUBS_CACHE_KEY).is_none() {
                let ds = fetch_woo_dataset_uncached(&st).await;
                if let Ok(bytes) = serde_json::to_vec(&ds) {
                    let count = ds.items.len();
                    st.cache.insert_if_fresh(WOO_PUBS_CACHE_KEY, bytes, woo_snap.clone());
                    last_woo_snap = woo_snap;
                    eprintln!("[channels_cache] Woo precargado en fondo: {count} publicaciones");
                }
            }
            tokio::time::sleep(std::time::Duration::from_secs(45)).await;
        }
    });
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

#[derive(Deserialize, Default)]
pub struct MlPubUpdatePayload {
    pub title: Option<String>,
    pub price: Option<f64>,
    pub available_quantity: Option<i64>,
    pub status: Option<String>,
    pub description: Option<String>,
}

pub async fn api_channels_ml_pub_detail(
    State(st): State<AppState>,
    Path(item_id): Path<String>,
) -> Result<Json<serde_json::Value>, ApiError> {
    let item_id = item_id.trim().to_string();
    let local = sqlx::query(
        "SELECT vml.ml_item_id, \
                COALESCE( \
                    NULLIF((SELECT p.ml_item_title FROM ventas_mlpendingitem p WHERE p.ml_item_id = vml.ml_item_id AND p.ml_item_title != '' ORDER BY p.id DESC LIMIT 1), ''), \
                    NULLIF((SELECT q.ml_item_title FROM ventas_mlquestion q WHERE q.ml_item_id = vml.ml_item_id AND q.ml_item_title != '' ORDER BY q.id DESC LIMIT 1), ''), \
                    m.nombre, '' \
                ) AS titulo, \
                'active' AS ml_status, \
                COALESCE( \
                    (SELECT p.unit_price FROM ventas_mlpendingitem p WHERE p.ml_item_id = vml.ml_item_id AND p.unit_price > 0 ORDER BY p.id DESC LIMIT 1), \
                    m.precio_lista, 0 \
                ) AS ml_price, \
                0 AS ml_stock, \
                '' AS permalink \
         FROM ventas_modelomercadolibre vml \
         LEFT JOIN produccion_modelo m ON m.id = vml.modelo_id \
         WHERE vml.ml_item_id = ? LIMIT 1",
    )
    .bind(&item_id)
    .fetch_optional(&st.pool)
    .await
    .unwrap_or(None);

    let mut out = match local {
        Some(r) => {
            let p: f64 = r.try_get::<rust_decimal::Decimal, _>("ml_price")
                .ok()
                .and_then(|d| d.to_string().parse::<f64>().ok())
                .unwrap_or(0.0);
            serde_json::json!({
                "ok": true,
                "ml_item_id": item_id,
                "title": r.try_get::<String, _>("titulo").unwrap_or_default(),
                "status": r.try_get::<String, _>("ml_status").unwrap_or_else(|_| "active".into()),
                "price": p.round() as i64,
                "available_quantity": r.try_get::<i64, _>("ml_stock").unwrap_or(0),
                "permalink": r.try_get::<String, _>("permalink").unwrap_or_default(),
                "description": "",
                "source": "local",
            })
        }
        None => serde_json::json!({
            "ok": true,
            "ml_item_id": item_id,
            "title": "",
            "status": "active",
            "price": 0,
            "available_quantity": 0,
            "permalink": "",
            "description": "",
            "source": "empty",
        }),
    };

    if let Ok((url, key, secret)) = koux_db::get_ml_pull_credentials(&st.pool).await {
        if !url.trim().is_empty() && !key.trim().is_empty() && !secret.trim().is_empty() {
            if let Ok(client) = koux_integrations::MlProxyClient::new(&url, &key, &secret) {
                if let Ok(live) = client.get_item_detail(&item_id).await {
                    let obj = live.get("item").unwrap_or(&live);
                    if let Some(t) = obj.get("title").and_then(|v| v.as_str()) {
                        out["title"] = serde_json::json!(t);
                    }
                    if let Some(st_val) = obj.get("status").and_then(|v| v.as_str()) {
                        out["status"] = serde_json::json!(st_val);
                    }
                    if let Some(pr) = obj.get("price").and_then(|v| v.as_f64()) {
                        out["price"] = serde_json::json!(pr.round() as i64);
                    }
                    if let Some(q) = obj.get("available_quantity").and_then(|v| v.as_i64()) {
                        out["available_quantity"] = serde_json::json!(q);
                    }
                    if let Some(desc) = live
                        .get("description")
                        .and_then(|v| v.as_str().or_else(|| v.get("plain_text").and_then(|p| p.as_str())))
                    {
                        out["description"] = serde_json::json!(desc);
                    }
                    out["source"] = serde_json::json!("live");
                }
            }
        }
    }

    Ok(Json(out))
}

pub async fn api_channels_ml_pub_update(
    State(st): State<AppState>,
    Path(item_id): Path<String>,
    Json(body): Json<MlPubUpdatePayload>,
) -> Result<Json<serde_json::Value>, ApiError> {
    let item_id = item_id.trim().to_string();
    let mut item_payload = serde_json::Map::new();
    if let Some(t) = body.title.as_deref().map(str::trim).filter(|s| !s.is_empty()) {
        item_payload.insert("title".into(), serde_json::json!(t));
    }
    if let Some(p) = body.price.filter(|v| *v > 0.0) {
        item_payload.insert("price".into(), serde_json::json!(p));
    }
    if let Some(q) = body.available_quantity.filter(|v| *v >= 0) {
        item_payload.insert("available_quantity".into(), serde_json::json!(q));
    }
    if let Some(s) = body.status.as_deref().map(str::trim).filter(|s| matches!(*s, "active" | "paused")) {
        item_payload.insert("status".into(), serde_json::json!(s));
    }

    let mut ml_synced = false;
    let mut ml_error = String::new();
    if let Ok((url, key, secret)) = koux_db::get_ml_pull_credentials(&st.pool).await {
        if !url.trim().is_empty() && !key.trim().is_empty() && !secret.trim().is_empty() {
            match koux_integrations::MlProxyClient::new(&url, &key, &secret) {
                Ok(client) => {
                    if !item_payload.is_empty() {
                        if let Err(e) = client
                            .update_item(&item_id, &serde_json::Value::Object(item_payload.clone()))
                            .await
                        {
                            ml_error = e.to_string();
                        } else {
                            ml_synced = true;
                        }
                    }
                    if let Some(desc) = body.description.as_deref().map(str::trim).filter(|s| !s.is_empty()) {
                        if let Err(e) = client.update_item_description(&item_id, desc).await {
                            if ml_error.is_empty() {
                                ml_error = e.to_string();
                            }
                        } else {
                            ml_synced = true;
                        }
                    }
                }
                Err(e) => ml_error = e.to_string(),
            }
        }
    }

    if let Some(t) = body.title.as_deref().map(str::trim).filter(|s| !s.is_empty()) {
        let _ = sqlx::query("UPDATE ventas_modelomercadolibre SET notas = ? WHERE ml_item_id = ? AND (notas IS NULL OR notas = '')")
            .bind(t)
            .bind(&item_id)
            .execute(&st.pool)
            .await;
    }
    if let Some(p) = body.price.filter(|v| *v > 0.0) {
        let _ = sqlx::query("UPDATE ventas_modelomercadolibre SET ml_price = ? WHERE ml_item_id = ?")
            .bind(p)
            .bind(&item_id)
            .execute(&st.pool)
            .await;
    }
    if let Some(q) = body.available_quantity.filter(|v| *v >= 0) {
        let _ = sqlx::query("UPDATE ventas_modelomercadolibre SET ml_available_quantity = ? WHERE ml_item_id = ?")
            .bind(q)
            .bind(&item_id)
            .execute(&st.pool)
            .await;
    }
    if let Some(s) = body.status.as_deref().map(str::trim).filter(|s| matches!(*s, "active" | "paused")) {
        let _ = sqlx::query("UPDATE ventas_modelomercadolibre SET ml_status = ? WHERE ml_item_id = ?")
            .bind(s)
            .bind(&item_id)
            .execute(&st.pool)
            .await;
    }

    st.cache.invalidate(&[CacheTag::MercadoLibre]);
    Ok(Json(serde_json::json!({
        "ok": true,
        "ml_item_id": item_id,
        "ml_synced": ml_synced,
        "warning": if ml_error.is_empty() { serde_json::Value::Null } else { serde_json::json!(ml_error) },
    })))
}

#[derive(Deserialize)]
pub struct MlPubTogglePayload {
    pub status: String,
}

pub async fn api_channels_ml_pub_toggle_status(
    State(st): State<AppState>,
    Path(item_id): Path<String>,
    Json(body): Json<MlPubTogglePayload>,
) -> Result<Json<serde_json::Value>, ApiError> {
    api_channels_ml_pub_update(
        State(st),
        Path(item_id),
        Json(MlPubUpdatePayload {
            status: Some(body.status),
            ..Default::default()
        }),
    )
    .await
}
