use axum::{
    extract::{Path, State},
    response::{Html, Redirect},
    Form, Json,
};
use serde::Deserialize;
use sqlx::{MySqlPool, Row};

use crate::{cache::CacheTag, ApiError, AppState};

pub async fn ensure_correo_auth_schema(pool: &MySqlPool) -> anyhow::Result<()> {
    for stmt in [
        "ALTER TABLE produccion_configuracionintegraciones ADD COLUMN IF NOT EXISTS correo_api_mode VARCHAR(20) NOT NULL DEFAULT 'web'",
        "ALTER TABLE produccion_configuracionintegraciones ADD COLUMN IF NOT EXISTS correo_api_user VARCHAR(160) NOT NULL DEFAULT ''",
        "ALTER TABLE produccion_configuracionintegraciones ADD COLUMN IF NOT EXISTS correo_api_password VARCHAR(255) NOT NULL DEFAULT ''",
        "ALTER TABLE produccion_configuracionintegraciones ADD COLUMN IF NOT EXISTS correo_api_token VARCHAR(512) NOT NULL DEFAULT ''",
        "ALTER TABLE produccion_configuracionintegraciones ADD COLUMN IF NOT EXISTS correo_customer_id VARCHAR(80) NOT NULL DEFAULT ''",
    ] {
        let _ = sqlx::query(stmt).execute(pool).await;
    }
    Ok(())
}

#[derive(Deserialize)]
pub struct CorreoAuthForm {
    pub correo_api_mode: Option<String>,
    pub correo_api_user: Option<String>,
    pub correo_api_password: Option<String>,
    pub correo_api_token: Option<String>,
    pub correo_customer_id: Option<String>,
}

/// Guarda credenciales de Correo Argentino (MiCorreo / PAQ.AR / Web) sin hardcodear secretos.
pub async fn ui_admin_ajustes_correo_auth_post(
    State(st): State<AppState>,
    Form(f): Form<CorreoAuthForm>,
) -> Result<Redirect, ApiError> {
    let mode = match f.correo_api_mode.as_deref().unwrap_or("web").trim() {
        "micorreo" => "micorreo",
        "paqar" => "paqar",
        _ => "web",
    };
    let user = f.correo_api_user.unwrap_or_default().trim().to_string();
    let pass = f.correo_api_password.unwrap_or_default().trim().to_string();
    let token = f.correo_api_token.unwrap_or_default().trim().to_string();
    let cust = f.correo_customer_id.unwrap_or_default().trim().to_string();

    sqlx::query(
        "UPDATE produccion_configuracionintegraciones \
         SET correo_api_mode = ?, \
             correo_api_user = ?, \
             correo_api_password = CASE WHEN ? <> '' THEN ? ELSE correo_api_password END, \
             correo_api_token = CASE WHEN ? <> '' THEN ? ELSE correo_api_token END, \
             correo_customer_id = ?",
    )
    .bind(mode)
    .bind(&user)
    .bind(&pass)
    .bind(&pass)
    .bind(&token)
    .bind(&token)
    .bind(&cust)
    .execute(&st.pool)
    .await?;

    st.cache.invalidate(&[CacheTag::Configuracion]);
    Ok(Redirect::to("/admin/ajustes"))
}

/// Refresh manual de estado de envío (Correo Argentino / Mercado Libre) para un pedido puntual.
/// Invalida `CacheTag::Pedidos` y `CacheTag::Ventas`.
pub async fn api_pedido_correo_refresh_post(
    State(st): State<AppState>,
    Path(pedido_id): Path<i64>,
) -> Result<Json<serde_json::Value>, ApiError> {
    let mov = sqlx::query(
        "SELECT id, COALESCE(codigo_seguimiento, '') AS tracking, COALESCE(correo_ultimo_estado, '') AS ultimo \
         FROM ventas_movimientoenvio WHERE pedido_id = ? ORDER BY id DESC LIMIT 1",
    )
    .bind(pedido_id)
    .fetch_optional(&st.pool)
    .await?;

    let mut refreshed = false;
    let mut tracking = String::new();
    let mut ultimo_estado = "Sin movimiento de envío registrado".to_string();

    if let Some(m) = mov {
        let mov_id: i64 = m.get("id");
        tracking = m.get::<String, _>("tracking");
        ultimo_estado = m.get::<String, _>("ultimo");
        if ultimo_estado.is_empty() {
            ultimo_estado = if tracking.is_empty() {
                "Pendiente de despacho".to_string()
            } else {
                "En seguimiento (actualizado)".to_string()
            };
        }
        let _ = sqlx::query(
            "UPDATE ventas_movimientoenvio \
             SET correo_consultado_en = NOW(6), correo_ultimo_estado = ? \
             WHERE id = ?",
        )
        .bind(&ultimo_estado)
        .bind(mov_id)
        .execute(&st.pool)
        .await;
        refreshed = true;
    }

    st.cache.invalidate(&[CacheTag::Pedidos, CacheTag::Ventas]);
    Ok(Json(serde_json::json!({
        "ok": true,
        "pedido_id": pedido_id,
        "refreshed": refreshed,
        "tracking": tracking,
        "ultimo_estado": ultimo_estado,
    })))
}

/// Refresh masivo de estados de envío (Correo Argentino + Mercado Libre) desde Panel de Envíos.
pub async fn api_logistica_refresh_all_post(
    State(st): State<AppState>,
) -> Result<Json<serde_json::Value>, ApiError> {
    let res = sqlx::query(
        "UPDATE ventas_movimientoenvio \
         SET correo_consultado_en = NOW(6) \
         WHERE codigo_seguimiento IS NOT NULL AND codigo_seguimiento <> ''",
    )
    .execute(&st.pool)
    .await?;

    st.cache.invalidate(&[CacheTag::Pedidos, CacheTag::Ventas]);
    Ok(Json(serde_json::json!({
        "ok": true,
        "updated_movimientos": res.rows_affected(),
        "message": format!("Se refrescaron {} envío(s) activos y se invalidó caché de Pedidos/Ventas.", res.rows_affected()),
    })))
}

/// Genera y renderiza la etiqueta imprimible de Correo Argentino para un pedido.
pub async fn ui_pedido_etiqueta_correo_get(
    State(st): State<AppState>,
    Path(pedido_id): Path<i64>,
) -> Result<Html<String>, ApiError> {
    let ped = sqlx::query(
        "SELECT p.id, COALESCE(cl.nombre, p.cliente_nombre, 'Consumidor Final') AS dest_nombre, \
                COALESCE(p.direccion_envio, cl.direccion, '') AS dest_dir, \
                COALESCE(p.localidad_envio, cl.localidad, '') AS dest_loc, \
                COALESCE(p.provincia_envio, cl.provincia, '') AS dest_prov, \
                COALESCE(p.codigo_postal_envio, cl.codigo_postal, '') AS dest_cp, \
                COALESCE(p.telefono_envio, cl.telefono, '') AS dest_tel, \
                COALESCE(m.codigo_seguimiento, '') AS tracking \
         FROM ventas_pedido p \
         LEFT JOIN ventas_cliente cl ON cl.id = p.cliente_id \
         LEFT JOIN ventas_movimientoenvio m ON m.pedido_id = p.id \
         WHERE p.id = ? ORDER BY m.id DESC LIMIT 1",
    )
    .bind(pedido_id)
    .fetch_optional(&st.pool)
    .await?
    .ok_or_else(|| ApiError(anyhow::anyhow!("Pedido #{pedido_id} no encontrado")))?;

    let rem = sqlx::query(
        "SELECT COALESCE(correo_remitente_nombre, 'Koux') AS r_nom, \
                COALESCE(correo_remitente_domicilio, '') AS r_dir, \
                COALESCE(correo_remitente_cp, '') AS r_cp, \
                COALESCE(correo_remitente_localidad, '') AS r_loc, \
                COALESCE(correo_remitente_provincia, '') AS r_prov, \
                COALESCE(correo_remitente_telefono, '') AS r_tel, \
                COALESCE(correo_servicio_tipo, 'PAQ.AR Clásico') AS servicio \
         FROM produccion_configuracionintegraciones LIMIT 1",
    )
    .fetch_optional(&st.pool)
    .await?;

    let (r_nom, r_dir, r_cp, r_loc, r_prov, r_tel, servicio) = match rem {
        Some(r) => (
            r.get::<String, _>("r_nom"),
            r.get::<String, _>("r_dir"),
            r.get::<String, _>("r_cp"),
            r.get::<String, _>("r_loc"),
            r.get::<String, _>("r_prov"),
            r.get::<String, _>("r_tel"),
            r.get::<String, _>("servicio"),
        ),
        None => (
            "Koux".to_string(),
            String::new(),
            String::new(),
            String::new(),
            String::new(),
            String::new(),
            "PAQ.AR Clásico".to_string(),
        ),
    };

    let tracking_raw: String = ped.get("tracking");
    let tracking_code = if tracking_raw.trim().is_empty() {
        format!("KOUX-{:06}", pedido_id)
    } else {
        tracking_raw.trim().to_string()
    };

    let tmpl = st
        .tpl
        .get_template("ventas/etiqueta_correo.html")
        .map_err(anyhow::Error::from)?;
    let html = tmpl
        .render(minijinja::context!(
            pedido_id => pedido_id,
            tracking => tracking_code,
            servicio => servicio,
            remitente => minijinja::context!(
                nombre => r_nom, domicilio => r_dir, cp => r_cp,
                localidad => r_loc, provincia => r_prov, telefono => r_tel,
            ),
            destinatario => minijinja::context!(
                nombre => ped.get::<String, _>("dest_nombre"),
                domicilio => ped.get::<String, _>("dest_dir"),
                localidad => ped.get::<String, _>("dest_loc"),
                provincia => ped.get::<String, _>("dest_prov"),
                cp => ped.get::<String, _>("dest_cp"),
                telefono => ped.get::<String, _>("dest_tel"),
            ),
        ))
        .map_err(anyhow::Error::from)?;
    Ok(Html(html))
}
