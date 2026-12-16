use anyhow::Result;
use rust_decimal::Decimal;
use serde::Serialize;
use sqlx::{MySqlPool, Row};

#[derive(Debug, Serialize)]
pub struct AuditoriaEntry {
    pub id: i64,
    pub accion: String,
    pub modelo: String,
    pub objeto_id: Option<u32>,
    pub objeto_repr: String,
}

#[derive(Debug, Serialize)]
pub struct AuditoriaResumen {
    pub total_registros: i64,
    pub ultimos: Vec<AuditoriaEntry>,
}

pub async fn auditoria_ultimos_cambios(
    pool: &MySqlPool,
    limite: usize,
) -> Result<AuditoriaResumen> {
    let total_registros: i64 =
        sqlx::query_scalar("SELECT COUNT(*) FROM auditoria_registroauditoria")
            .fetch_one(pool)
            .await?;

    let rows = sqlx::query(
        "SELECT id, accion, modelo, objeto_id, objeto_repr \
         FROM auditoria_registroauditoria \
         ORDER BY fecha DESC, id DESC \
         LIMIT ?",
    )
    .bind(limite as i64)
    .fetch_all(pool)
    .await?;

    let ultimos = rows
        .into_iter()
        .map(|r| AuditoriaEntry {
            id: r.get("id"),
            accion: r.get("accion"),
            modelo: r.get("modelo"),
            objeto_id: r.get("objeto_id"),
            objeto_repr: r.get("objeto_repr"),
        })
        .collect();

    Ok(AuditoriaResumen {
        total_registros,
        ultimos,
    })
}

#[derive(Debug, Serialize)]
pub struct HistorialInsumoPrecioRow {
    pub id: i64,
    pub insumo: String,
    pub costo_unitario: Decimal,
    pub moneda: String,
}

#[derive(Debug, Serialize)]
pub struct HistorialPreciosReport {
    pub total_historial_insumos: i64,
    pub total_historical_modelos: i64,
    pub ultimos_insumos: Vec<HistorialInsumoPrecioRow>,
}

pub async fn auditoria_historial_cambios_precios(
    pool: &MySqlPool,
    limite: usize,
) -> Result<HistorialPreciosReport> {
    let total_historial_insumos: i64 =
        sqlx::query_scalar("SELECT COUNT(*) FROM produccion_historialprecioinsumo")
            .fetch_one(pool)
            .await?;
    let total_historical_modelos: i64 =
        sqlx::query_scalar("SELECT COUNT(*) FROM produccion_historicalmodelo")
            .fetch_one(pool)
            .await?;

    let rows = sqlx::query(
        "SELECT h.id, i.nombre AS insumo, h.costo_unitario, h.moneda \
         FROM produccion_historialprecioinsumo h \
         INNER JOIN produccion_insumo i ON h.insumo_id = i.id \
         ORDER BY h.fecha DESC, h.id DESC LIMIT ?",
    )
    .bind(limite as i64)
    .fetch_all(pool)
    .await?;

    let ultimos_insumos = rows
        .into_iter()
        .map(|r| HistorialInsumoPrecioRow {
            id: r.get("id"),
            insumo: r.get("insumo"),
            costo_unitario: r.get("costo_unitario"),
            moneda: r.get("moneda"),
        })
        .collect();

    Ok(HistorialPreciosReport {
        total_historial_insumos,
        total_historical_modelos,
        ultimos_insumos,
    })
}
