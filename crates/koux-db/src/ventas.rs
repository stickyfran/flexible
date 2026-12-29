use anyhow::{Context, Result};
use chrono::{Duration, NaiveDate, NaiveTime};
use rust_decimal::Decimal;
use serde::{Deserialize, Serialize};
use sqlx::{MySqlPool, Row};

#[derive(Debug, Serialize)]
pub struct CanalVentasRow {
    pub canal: String,
    pub pedidos: i64,
    pub total_monto: Decimal,
}

pub async fn ventas_por_canal(pool: &MySqlPool) -> Result<Vec<CanalVentasRow>> {
    let rows = sqlx::query(
        "SELECT c.nombre AS canal, COUNT(*) AS pedidos, COALESCE(SUM(p.monto_total), 0) AS total_monto \
         FROM ventas_pedido p \
         INNER JOIN ventas_canalventa c ON p.canal_id = c.id \
         WHERE p.is_deleted = 0 \
         GROUP BY c.nombre \
         ORDER BY c.nombre ASC",
    )
    .fetch_all(pool)
    .await?;

    Ok(rows
        .into_iter()
        .map(|r| CanalVentasRow {
            canal: r.get("canal"),
            pedidos: r.get("pedidos"),
            total_monto: r.get("total_monto"),
        })
        .collect())
}

#[derive(Debug, Serialize)]
pub struct VentasMetricasPeriodo {
    pub periodo: String,
    pub total_pedidos: i64,
    pub total_monto_ars: Decimal,
    pub subtotal_detalles_ars: Decimal,
    pub subtotal_detalles_usd: Decimal,
    pub total_pagado: Decimal,
    pub saldo_pendiente: Decimal,
    pub ticket_promedio_ars: Decimal,
}

pub async fn ventas_metricas_periodo(
    pool: &MySqlPool,
    periodo: &str,
) -> Result<VentasMetricasPeriodo> {
    let parts: Vec<&str> = periodo.split('-').collect();
    anyhow::ensure!(parts.len() == 2, "Periodo inválido, esperado YYYY-MM");
    let anio: i32 = parts[0].parse()?;
    let mes: u32 = parts[1].parse()?;

    let p_row = sqlx::query(
        "SELECT COUNT(*) AS cnt, COALESCE(SUM(monto_total), 0) AS total_monto, \
                COALESCE(SUM(monto_sena), 0) AS total_sena \
         FROM ventas_pedido \
         WHERE is_deleted = 0 AND YEAR(fecha_creacion) = ? AND MONTH(fecha_creacion) = ?",
    )
    .bind(anio)
    .bind(mes)
    .fetch_one(pool)
    .await?;

    let total_pedidos: i64 = p_row.get("cnt");
    let total_monto: Decimal = p_row.get("total_monto");
    let total_sena: Decimal = p_row.get("total_sena");

    if total_pedidos == 0 {
        return Ok(VentasMetricasPeriodo {
            periodo: periodo.to_string(),
            total_pedidos: 0,
            total_monto_ars: Decimal::ZERO,
            subtotal_detalles_ars: Decimal::ZERO,
            subtotal_detalles_usd: Decimal::ZERO,
            total_pagado: Decimal::ZERO,
            saldo_pendiente: Decimal::ZERO,
            ticket_promedio_ars: Decimal::ZERO,
        });
    }

    let subtotal_detalles_ars: Decimal = sqlx::query_scalar(
        "SELECT COALESCE(SUM(dp.precio_final_cobrado), 0) \
         FROM ventas_detallepedido dp \
         INNER JOIN ventas_pedido p ON dp.pedido_id = p.id \
         WHERE p.is_deleted = 0 AND dp.is_deleted = 0 \
           AND YEAR(p.fecha_creacion) = ? AND MONTH(p.fecha_creacion) = ? \
           AND (dp.moneda_pago = 'ARS' OR dp.moneda_pago IS NULL OR dp.moneda_pago = '')",
    )
    .bind(anio)
    .bind(mes)
    .fetch_one(pool)
    .await?;

    let subtotal_detalles_usd: Decimal = sqlx::query_scalar(
        "SELECT COALESCE(SUM(dp.precio_final_cobrado), 0) \
         FROM ventas_detallepedido dp \
         INNER JOIN ventas_pedido p ON dp.pedido_id = p.id \
         WHERE p.is_deleted = 0 AND dp.is_deleted = 0 \
           AND YEAR(p.fecha_creacion) = ? AND MONTH(p.fecha_creacion) = ? \
           AND dp.moneda_pago = 'USD'",
    )
    .bind(anio)
    .bind(mes)
    .fetch_one(pool)
    .await?;

    let pagos_parciales: Decimal = sqlx::query_scalar(
        "SELECT COALESCE(SUM(pg.monto), 0) \
         FROM ventas_pagopedido pg \
         INNER JOIN ventas_pedido p ON pg.pedido_id = p.id \
         WHERE p.is_deleted = 0 AND YEAR(p.fecha_creacion) = ? AND MONTH(p.fecha_creacion) = ?",
    )
    .bind(anio)
    .bind(mes)
    .fetch_one(pool)
    .await?;

    let total_pagado = pagos_parciales + total_sena;
    let saldo_pendiente = total_monto - total_pagado;
    let ticket_promedio_ars = (total_monto / Decimal::from(total_pedidos)).round_dp(2);

    Ok(VentasMetricasPeriodo {
        periodo: periodo.to_string(),
        total_pedidos,
        total_monto_ars: total_monto.round_dp(2),
        subtotal_detalles_ars: subtotal_detalles_ars.round_dp(2),
        subtotal_detalles_usd: subtotal_detalles_usd.round_dp(2),
        total_pagado: total_pagado.round_dp(2),
        saldo_pendiente: saldo_pendiente.round_dp(2),
        ticket_promedio_ars,
    })
}

#[derive(Debug, Serialize)]
pub struct TopProductoRow {
    pub modelo: String,
    pub codigo: String,
    pub unidades_vendidas: i64,
    pub total_recaudado_ars: Decimal,
}

pub async fn ventas_top_productos(
    pool: &MySqlPool,
    periodo: &str,
    limite: usize,
) -> Result<Vec<TopProductoRow>> {
    let parts: Vec<&str> = periodo.split('-').collect();
    anyhow::ensure!(parts.len() == 2, "Periodo inválido, esperado YYYY-MM");
    let anio: i32 = parts[0].parse()?;
    let mes: u32 = parts[1].parse()?;

    let rows = sqlx::query(
        "SELECT COALESCE(m.nombre, NULLIF(dp.descripcion, ''), 'Personalizado / Sin Modelo') AS modelo, \
                COALESCE(NULLIF(m.woocommerce_sku, ''), NULLIF(m.categoria_precio, ''), '-') AS codigo, \
                dp.precio_final_cobrado AS recaudado \
         FROM ventas_detallepedido dp \
         INNER JOIN ventas_pedido p ON dp.pedido_id = p.id \
         LEFT JOIN produccion_unidadfisica u ON dp.unidad_fisica_id = u.id \
         LEFT JOIN produccion_modelo m ON u.modelo_id = m.id \
         WHERE p.is_deleted = 0 AND dp.is_deleted = 0 AND dp.tipo_item = 'VENTA' \
           AND YEAR(p.fecha_creacion) = ? AND MONTH(p.fecha_creacion) = ? \
         ORDER BY dp.id ASC",
    )
    .bind(anio)
    .bind(mes)
    .fetch_all(pool)
    .await?;

    let mut map: std::collections::HashMap<String, (String, i64, Decimal)> =
        std::collections::HashMap::new();
    for r in rows {
        let modelo: String = r.get("modelo");
        let codigo: String = r.get("codigo");
        let rec: Decimal = r.get("recaudado");
        let entry = map.entry(modelo).or_insert((codigo, 0, Decimal::ZERO));
        entry.1 += 1;
        entry.2 += rec;
    }

    let mut out: Vec<TopProductoRow> = map
        .into_iter()
        .map(|(modelo, (codigo, unidades_vendidas, rec))| TopProductoRow {
            modelo,
            codigo,
            unidades_vendidas,
            total_recaudado_ars: rec.round_dp(2),
        })
        .collect();
    out.sort_by(|a, b| {
        b.unidades_vendidas
            .cmp(&a.unidades_vendidas)
            .then_with(|| b.total_recaudado_ars.cmp(&a.total_recaudado_ars))
            .then_with(|| a.modelo.cmp(&b.modelo))
    });
    out.truncate(limite);
    Ok(out)
}

#[derive(Debug, Serialize)]
pub struct TramoTarifaRow {
    pub tramo: String,
    pub costo_estandar: Decimal,
}

#[derive(Debug, Serialize)]
pub struct LogisticaEstadoCount {
    pub estado: String,
    pub cantidad: i64,
}

#[derive(Debug, Serialize)]
pub struct LogisticaPanelReport {
    pub total_movimientos: i64,
    pub gasto_total_envios_ars: Decimal,
    pub con_tracking: i64,
    pub por_estado: Vec<LogisticaEstadoCount>,
    pub tarifas_tramo: Vec<TramoTarifaRow>,
}

pub async fn logistica_panel_envios(pool: &MySqlPool) -> Result<LogisticaPanelReport> {
    let agg = sqlx::query(
        "SELECT COUNT(*) AS total, COALESCE(SUM(costo), 0) AS gasto, \
                COUNT(CASE WHEN numero_seguimiento != '' THEN 1 END) AS con_trk \
         FROM ventas_movimientoenvio",
    )
    .fetch_one(pool)
    .await?;

    let estados = sqlx::query(
        "SELECT estado, COUNT(*) AS cnt FROM ventas_movimientoenvio GROUP BY estado ORDER BY estado ASC",
    )
    .fetch_all(pool)
    .await?;

    let tarifas = sqlx::query(
        "SELECT tramo, costo_estandar FROM ventas_costotramoenvio ORDER BY tramo ASC",
    )
    .fetch_all(pool)
    .await?;

    Ok(LogisticaPanelReport {
        total_movimientos: agg.get("total"),
        gasto_total_envios_ars: agg.get::<Decimal, _>("gasto").round_dp(2),
        con_tracking: agg.get("con_trk"),
        por_estado: estados
            .into_iter()
            .map(|r| LogisticaEstadoCount {
                estado: r.get("estado"),
                cantidad: r.get("cnt"),
            })
            .collect(),
        tarifas_tramo: tarifas
            .into_iter()
            .map(|r| TramoTarifaRow {
                tramo: r.get("tramo"),
                costo_estandar: r.get("costo_estandar"),
            })
            .collect(),
    })
}

#[derive(Debug, Serialize)]
pub struct DevolucionesCambiosReport {
    pub periodo: String,
    pub total_items_venta: i64,
    pub items_devolucion_o_cambio: i64,
    pub tasa_pct: Decimal,
    pub costo_logistico_ars: Decimal,
}

pub async fn ventas_devoluciones_cambios(
    pool: &MySqlPool,
    periodo: &str,
) -> Result<DevolucionesCambiosReport> {
    let parts: Vec<&str> = periodo.split('-').collect();
    anyhow::ensure!(parts.len() == 2, "Periodo inválido, esperado YYYY-MM");
    let anio: i32 = parts[0].parse()?;
    let mes: u32 = parts[1].parse()?;

    let total_items_venta: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM ventas_detallepedido dp \
         INNER JOIN ventas_pedido p ON dp.pedido_id = p.id \
         WHERE p.is_deleted = 0 AND dp.is_deleted = 0 AND dp.tipo_item = 'VENTA' \
           AND YEAR(p.fecha_creacion) = ? AND MONTH(p.fecha_creacion) = ?",
    )
    .bind(anio)
    .bind(mes)
    .fetch_one(pool)
    .await?;

    let items_devolucion_o_cambio: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM ventas_detallepedido dp \
         INNER JOIN ventas_pedido p ON dp.pedido_id = p.id \
         WHERE p.is_deleted = 0 AND dp.is_deleted = 0 \
           AND dp.tipo_item IN ('DEVOLUCION', 'CAMBIO', 'ARREGLO') \
           AND YEAR(p.fecha_creacion) = ? AND MONTH(p.fecha_creacion) = ?",
    )
    .bind(anio)
    .bind(mes)
    .fetch_one(pool)
    .await?;

    let costo_logistico: Decimal = sqlx::query_scalar(
        "SELECT COALESCE(SUM(costo), 0) FROM ventas_movimientoenvio \
         WHERE YEAR(fecha) = ? AND MONTH(fecha) = ? AND tramo IN ('DEVOLUCION', 'CAMBIO')",
    )
    .bind(anio)
    .bind(mes)
    .fetch_one(pool)
    .await?;

    let tasa_pct = if total_items_venta > 0 {
        ((Decimal::from(items_devolucion_o_cambio) / Decimal::from(total_items_venta))
            * Decimal::from(100))
        .round_dp(2)
    } else {
        Decimal::ZERO
    };

    Ok(DevolucionesCambiosReport {
        periodo: periodo.to_string(),
        total_items_venta,
        items_devolucion_o_cambio,
        tasa_pct,
        costo_logistico_ars: costo_logistico.round_dp(2),
    })
}

#[derive(Debug, Serialize)]
pub struct RemitoMayoristaRow {
    pub remito_id: i64,
    pub cliente: String,
    pub cantidad_prendas: i64,
    pub monto_mercaderia_ars: Decimal,
    pub monto_pago_ars: Decimal,
}

#[derive(Debug, Serialize)]
pub struct RemitosMayoristasReport {
    pub total_remitos: i64,
    pub remitos: Vec<RemitoMayoristaRow>,
}

pub async fn ventas_remitos_mayoristas(
    pool: &MySqlPool,
    limite: usize,
) -> Result<RemitosMayoristasReport> {
    let total_remitos: i64 = sqlx::query_scalar("SELECT COUNT(*) FROM ventas_remitomayorista")
        .fetch_one(pool)
        .await?;

    let rows = sqlx::query(
        "SELECT r.id AS remito_id, c.nombre AS cliente, r.monto_pago, \
                COUNT(ri.id) AS cant_prendas, COALESCE(SUM(ri.precio), 0) AS total_merc \
         FROM ventas_remitomayorista r \
         INNER JOIN ventas_cliente c ON r.cliente_id = c.id \
         LEFT JOIN ventas_detalleremito ri ON ri.remito_id = r.id \
         GROUP BY r.id, c.nombre, r.monto_pago, r.fecha \
         ORDER BY r.fecha DESC, r.id DESC \
         LIMIT ?",
    )
    .bind(limite as i64)
    .fetch_all(pool)
    .await?;

    let remitos = rows
        .into_iter()
        .map(|r| RemitoMayoristaRow {
            remito_id: r.get("remito_id"),
            cliente: r.get("cliente"),
            cantidad_prendas: r.get("cant_prendas"),
            monto_mercaderia_ars: r.get::<Decimal, _>("total_merc").round_dp(2),
            monto_pago_ars: r.get::<Decimal, _>("monto_pago").round_dp(2),
        })
        .collect();

    Ok(RemitosMayoristasReport {
        total_remitos,
        remitos,
    })
}

#[derive(Debug, Serialize)]
pub struct PedidoSeguimientoRow {
    pub id: i64,
    pub canal: String,
    pub cliente: String,
    pub monto_total_ars: Decimal,
    pub total_pagado_ars: Decimal,
    pub saldo_pendiente_ars: Decimal,
    pub estado_logistico: String,
    pub requiere_envio: bool,
}

#[derive(Debug, Serialize)]
pub struct SeguimientoPedidosReport {
    pub filtro_solo_pendientes: bool,
    pub cantidad_encontrados: usize,
    pub pedidos: Vec<PedidoSeguimientoRow>,
}

pub async fn ventas_seguimiento_pedidos(
    pool: &MySqlPool,
    solo_pendientes: bool,
    limite: usize,
) -> Result<SeguimientoPedidosReport> {
    let sql = if solo_pendientes {
        "SELECT p.id, COALESCE(c.nombre, '-') AS canal, \
                COALESCE(cl.nombre, NULLIF(p.nombre_comprador, ''), 'Consumidor') AS cliente, \
                p.monto_total, p.monto_sena, COALESCE(SUM(pg.monto), 0) AS pagos, \
                COALESCE(el.nombre, '-') AS estado_logistico, p.requiere_envio \
         FROM ventas_pedido p \
         LEFT JOIN ventas_canalventa c ON p.canal_id = c.id \
         LEFT JOIN ventas_cliente cl ON p.cliente_id = cl.id \
         LEFT JOIN ventas_estadopedido el ON p.estado_logistico_id = el.id \
         LEFT JOIN ventas_pagopedido pg ON pg.pedido_id = p.id \
         WHERE p.is_deleted = 0 AND (el.nombre IS NULL OR LOWER(el.nombre) NOT LIKE '%entregado%') \
         GROUP BY p.id, c.nombre, cl.nombre, p.nombre_comprador, p.monto_total, p.monto_sena, el.nombre, p.requiere_envio, p.fecha_creacion \
         ORDER BY p.fecha_creacion DESC, p.id DESC \
         LIMIT ?"
    } else {
        "SELECT p.id, COALESCE(c.nombre, '-') AS canal, \
                COALESCE(cl.nombre, NULLIF(p.nombre_comprador, ''), 'Consumidor') AS cliente, \
                p.monto_total, p.monto_sena, COALESCE(SUM(pg.monto), 0) AS pagos, \
                COALESCE(el.nombre, '-') AS estado_logistico, p.requiere_envio \
         FROM ventas_pedido p \
         LEFT JOIN ventas_canalventa c ON p.canal_id = c.id \
         LEFT JOIN ventas_cliente cl ON p.cliente_id = cl.id \
         LEFT JOIN ventas_estadopedido el ON p.estado_logistico_id = el.id \
         LEFT JOIN ventas_pagopedido pg ON pg.pedido_id = p.id \
         WHERE p.is_deleted = 0 \
         GROUP BY p.id, c.nombre, cl.nombre, p.nombre_comprador, p.monto_total, p.monto_sena, el.nombre, p.requiere_envio, p.fecha_creacion \
         ORDER BY p.fecha_creacion DESC, p.id DESC \
         LIMIT ?"
    };

    let rows = sqlx::query(sql).bind(limite as i64).fetch_all(pool).await?;

    let pedidos: Vec<PedidoSeguimientoRow> = rows
        .into_iter()
        .map(|r| {
            let monto_total: Decimal = r.get("monto_total");
            let monto_sena: Decimal = r.get("monto_sena");
            let pagos: Decimal = r.get("pagos");
            let total_pagado = pagos + monto_sena;
            let saldo = (monto_total - total_pagado).max(Decimal::ZERO);
            PedidoSeguimientoRow {
                id: r.get("id"),
                canal: r.get("canal"),
                cliente: r.get("cliente"),
                monto_total_ars: monto_total.round_dp(2),
                total_pagado_ars: total_pagado.round_dp(2),
                saldo_pendiente_ars: saldo.round_dp(2),
                estado_logistico: r.get("estado_logistico"),
                requiere_envio: r.get("requiere_envio"),
            }
        })
        .collect();

    Ok(SeguimientoPedidosReport {
        filtro_solo_pendientes: solo_pendientes,
        cantidad_encontrados: pedidos.len(),
        pedidos,
    })
}

#[derive(Debug, Serialize)]
pub struct EvolucionMensualRow {
    pub periodo: String,
    pub pedidos: i64,
    pub facturacion_ars: Decimal,
    pub ticket_promedio_ars: Decimal,
}

pub async fn ventas_evolucion_temporal(
    pool: &MySqlPool,
    meses: i64,
) -> Result<Vec<EvolucionMensualRow>> {
    let meses_acotados = meses.clamp(1, 24);
    let rows = sqlx::query(
        "SELECT DATE_FORMAT(fecha_creacion, '%Y-%m') AS periodo, \
                COUNT(*) AS pedidos, COALESCE(SUM(monto_total), 0) AS facturacion \
         FROM ventas_pedido \
         WHERE is_deleted = 0 AND fecha_creacion >= DATE_SUB(NOW(), INTERVAL ? DAY) \
         GROUP BY periodo \
         ORDER BY periodo ASC",
    )
    .bind(meses_acotados * 31)
    .fetch_all(pool)
    .await?;

    Ok(rows
        .into_iter()
        .map(|r| {
            let pedidos: i64 = r.get("pedidos");
            let fact: Decimal = r.get("facturacion");
            let aov = if pedidos > 0 {
                (fact / Decimal::from(pedidos)).round_dp(2)
            } else {
                Decimal::ZERO
            };
            EvolucionMensualRow {
                periodo: r.get("periodo"),
                pedidos,
                facturacion_ars: fact.round_dp(2),
                ticket_promedio_ars: aov,
            }
        })
        .collect())
}

#[derive(Debug, Serialize)]
pub struct RangoStats {
    pub desde: String,
    pub hasta: String,
    pub dias: i64,
    pub pedidos: i64,
    pub unidades_vendidas: i64,
    pub facturacion_ars: Decimal,
    pub ticket_promedio_ars: Decimal,
}

#[derive(Debug, Serialize)]
pub struct CompararPeriodosReport {
    pub canal_filtro: String,
    pub periodo_a_base: RangoStats,
    pub periodo_b_comparado: RangoStats,
}

async fn stats_rango(
    pool: &MySqlPool,
    desde_str: &str,
    hasta_str: &str,
    canal: Option<&str>,
) -> Result<RangoStats> {
    let d_ini = NaiveDate::parse_from_str(desde_str.trim(), "%Y-%m-%d")
        .context("fecha_desde inválida (usar YYYY-MM-DD)")?;
    let d_fin = NaiveDate::parse_from_str(hasta_str.trim(), "%Y-%m-%d")
        .context("fecha_hasta inválida (usar YYYY-MM-DD)")?;
    if d_ini > d_fin {
        anyhow::bail!("fecha_desde ({}) > fecha_hasta ({})", desde_str, hasta_str);
    }

    // Django TIME_ZONE = 'America/Argentina/Buenos_Aires' (UTC-3), USE_TZ = True
    let offset = Duration::hours(3);
    let dt_ini = d_ini.and_time(NaiveTime::from_hms_opt(0, 0, 0).unwrap()) + offset;
    let dt_fin = d_fin.and_time(NaiveTime::from_hms_micro_opt(23, 59, 59, 999_999).unwrap()) + offset;

    let canal_clean = canal.map(|s| s.trim()).filter(|s| !s.is_empty());

    let (pedidos, facturacion, ticket, unidades): (i64, Decimal, Decimal, i64) = match canal_clean {
        Some(c) => {
            let pat = format!("%{}%", c);
            let agg = sqlx::query(
                "SELECT COUNT(*) AS peds, COALESCE(SUM(p.monto_total), 0) AS fact, \
                        COALESCE(AVG(p.monto_total), 0) AS tkt \
                 FROM ventas_pedido p \
                 INNER JOIN ventas_canalventa c ON p.canal_id = c.id \
                 WHERE p.is_deleted = 0 AND p.fecha_creacion >= ? AND p.fecha_creacion <= ? \
                   AND LOWER(c.nombre) LIKE LOWER(?)",
            )
            .bind(dt_ini)
            .bind(dt_fin)
            .bind(&pat)
            .fetch_one(pool)
            .await?;
            let uds: i64 = sqlx::query_scalar(
                "SELECT COUNT(*) FROM ventas_detallepedido dp \
                 INNER JOIN ventas_pedido p ON dp.pedido_id = p.id \
                 INNER JOIN ventas_canalventa c ON p.canal_id = c.id \
                 WHERE dp.is_deleted = 0 AND dp.tipo_item = 'VENTA' \
                   AND p.is_deleted = 0 AND p.fecha_creacion >= ? AND p.fecha_creacion <= ? \
                   AND LOWER(c.nombre) LIKE LOWER(?)",
            )
            .bind(dt_ini)
            .bind(dt_fin)
            .bind(&pat)
            .fetch_one(pool)
            .await?;
            (
                agg.get("peds"),
                agg.get("fact"),
                agg.get("tkt"),
                uds,
            )
        }
        None => {
            let agg = sqlx::query(
                "SELECT COUNT(*) AS peds, COALESCE(SUM(monto_total), 0) AS fact, \
                        COALESCE(AVG(monto_total), 0) AS tkt \
                 FROM ventas_pedido \
                 WHERE is_deleted = 0 AND fecha_creacion >= ? AND fecha_creacion <= ?",
            )
            .bind(dt_ini)
            .bind(dt_fin)
            .fetch_one(pool)
            .await?;
            let uds: i64 = sqlx::query_scalar(
                "SELECT COUNT(*) FROM ventas_detallepedido dp \
                 INNER JOIN ventas_pedido p ON dp.pedido_id = p.id \
                 WHERE dp.is_deleted = 0 AND dp.tipo_item = 'VENTA' \
                   AND p.is_deleted = 0 AND p.fecha_creacion >= ? AND p.fecha_creacion <= ?",
            )
            .bind(dt_ini)
            .bind(dt_fin)
            .fetch_one(pool)
            .await?;
            (
                agg.get("peds"),
                agg.get("fact"),
                agg.get("tkt"),
                uds,
            )
        }
    };

    let dias = (d_fin - d_ini).num_days() + 1;
    Ok(RangoStats {
        desde: d_ini.format("%Y-%m-%d").to_string(),
        hasta: d_fin.format("%Y-%m-%d").to_string(),
        dias,
        pedidos,
        unidades_vendidas: unidades,
        facturacion_ars: facturacion.round_dp(2),
        ticket_promedio_ars: ticket.round_dp(2),
    })
}

pub async fn ventas_comparar_periodos(
    pool: &MySqlPool,
    fecha_desde_a: &str,
    fecha_hasta_a: &str,
    fecha_desde_b: &str,
    fecha_hasta_b: &str,
    canal: Option<&str>,
) -> Result<CompararPeriodosReport> {
    let res_a = stats_rango(pool, fecha_desde_a, fecha_hasta_a, canal).await?;
    let res_b = stats_rango(pool, fecha_desde_b, fecha_hasta_b, canal).await?;
    Ok(CompararPeriodosReport {
        canal_filtro: canal
            .map(|s| s.trim().to_string())
            .filter(|s| !s.is_empty())
            .unwrap_or_else(|| "Todos".to_string()),
        periodo_a_base: res_a,
        periodo_b_comparado: res_b,
    })
}

#[derive(Debug, Serialize)]
pub struct CorreoPendingMov {
    pub mov_id: i64,
    pub pedido_id: i64,
    pub estado: String,
    pub numero_seguimiento: String,
}

#[derive(Debug, Serialize)]
pub struct SyncCorreoDryRunReport {
    pub correo_sync_enabled: bool,
    pub interval_minutes: i64,
    pub total_pendientes: usize,
    pub movimientos: Vec<CorreoPendingMov>,
}

pub async fn logistica_pendientes_correo_tracking(
    pool: &MySqlPool,
    sync_all: bool,
) -> Result<SyncCorreoDryRunReport> {
    let cfg_row = sqlx::query(
        "SELECT correo_sync_enabled, correo_sync_interval_minutes \
         FROM produccion_configuracionintegraciones ORDER BY id ASC LIMIT 1",
    )
    .fetch_optional(pool)
    .await?;

    let (enabled, interval_min) = if let Some(r) = cfg_row {
        let en: bool = r.get("correo_sync_enabled");
        let iv: u16 = r.get("correo_sync_interval_minutes");
        (en, if iv > 0 { iv as i64 } else { 60 })
    } else {
        (false, 60)
    };

    let rows = if sync_all {
        sqlx::query(
            "SELECT id, pedido_id, estado, numero_seguimiento \
             FROM ventas_movimientoenvio \
             WHERE numero_seguimiento > '' \
             ORDER BY id ASC",
        )
        .fetch_all(pool)
        .await?
    } else {
        let cutoff = chrono::Utc::now().naive_utc() - chrono::Duration::minutes(interval_min);
        sqlx::query(
            "SELECT id, pedido_id, estado, numero_seguimiento \
             FROM ventas_movimientoenvio \
             WHERE numero_seguimiento > '' \
               AND (correo_consultado_en IS NULL OR correo_consultado_en < ?) \
             ORDER BY id ASC",
        )
        .bind(cutoff)
        .fetch_all(pool)
        .await?
    };

    let movimientos: Vec<CorreoPendingMov> = rows
        .into_iter()
        .map(|r| CorreoPendingMov {
            mov_id: r.get("id"),
            pedido_id: r.get("pedido_id"),
            estado: r.get("estado"),
            numero_seguimiento: r.get("numero_seguimiento"),
        })
        .collect();

    Ok(SyncCorreoDryRunReport {
        correo_sync_enabled: enabled,
        interval_minutes: interval_min,
        total_pendientes: movimientos.len(),
        movimientos,
    })
}

#[derive(Debug, Clone, Serialize)]
pub struct PedidoListRow {
    pub id: i64,
    pub fecha_creacion: String,
    pub nombre_comprador: String,
    pub canal_nombre: String,
    pub estado_nombre: String,
    pub estado_envio: String,
    pub monto_total: Decimal,
    pub monto_pagado: Decimal,
    pub saldo_pendiente: Decimal,
    pub items_count: i64,
}

#[derive(Debug, Clone, Serialize)]
pub struct PedidosListPage {
    pub total: i64,
    pub page: u32,
    pub has_next: bool,
    pub pedidos: Vec<PedidoListRow>,
}

pub async fn ventas_listar_pedidos_paginado(
    pool: &MySqlPool,
    canal_id: Option<i64>,
    estado_id: Option<i64>,
    q: Option<&str>,
    page: u32,
    per_page: u32,
) -> Result<PedidosListPage> {
    let page = page.max(1);
    let per_page = per_page.clamp(5, 100);
    let offset = (page - 1) * per_page;

    let mut where_sql = String::from(" WHERE p.is_deleted = 0");
    let mut binds: Vec<String> = Vec::new();
    if let Some(cid) = canal_id {
        where_sql.push_str(" AND p.canal_id = ?");
        binds.push(cid.to_string());
    }
    if let Some(eid) = estado_id {
        where_sql.push_str(" AND p.estado_logistico_id = ?");
        binds.push(eid.to_string());
    }
    if let Some(term) = q.map(str::trim).filter(|s| !s.is_empty()) {
        where_sql.push_str(" AND (p.nombre_comprador LIKE ? OR p.dni_cuit_cuil LIKE ? OR CAST(p.id AS CHAR) = ?)");
        let pat = format!("%{term}%");
        binds.push(pat.clone());
        binds.push(pat);
        binds.push(term.to_string());
    }

    let count_sql = format!("SELECT COUNT(*) FROM ventas_pedido p {where_sql}");
    let mut count_q = sqlx::query_scalar::<_, i64>(&count_sql);
    for b in &binds {
        count_q = count_q.bind(b);
    }
    let total = count_q.fetch_one(pool).await?;

    let list_sql = format!(
        "SELECT p.id, DATE_FORMAT(p.fecha_creacion, '%Y-%m-%d %H:%i') AS fecha_creacion, \
         p.nombre_comprador, c.nombre AS canal_nombre, e.nombre AS estado_nombre, \
         p.estado_envio, p.monto_total, \
         COALESCE((SELECT SUM(pg.monto) FROM ventas_pagopedido pg WHERE pg.pedido_id = p.id), 0) AS monto_pagado, \
         (SELECT COUNT(*) FROM ventas_detallepedido dp WHERE dp.pedido_id = p.id AND dp.is_deleted = 0) AS items_count \
         FROM ventas_pedido p \
         JOIN ventas_canalventa c ON c.id = p.canal_id \
         JOIN ventas_estadopedido e ON e.id = p.estado_logistico_id \
         {where_sql} \
         ORDER BY p.id DESC LIMIT ? OFFSET ?"
    );
    let mut list_q = sqlx::query(&list_sql);
    for b in &binds {
        list_q = list_q.bind(b);
    }
    let rows = list_q.bind(per_page).bind(offset).fetch_all(pool).await?;

    let pedidos = rows
        .iter()
        .map(|r| {
            let monto_total: Decimal = r.get("monto_total");
            let monto_pagado: Decimal = r.get("monto_pagado");
            PedidoListRow {
                id: r.get("id"),
                fecha_creacion: r.get("fecha_creacion"),
                nombre_comprador: r.get("nombre_comprador"),
                canal_nombre: r.get("canal_nombre"),
                estado_nombre: r.get("estado_nombre"),
                estado_envio: r.get("estado_envio"),
                monto_total,
                monto_pagado,
                saldo_pendiente: (monto_total - monto_pagado).max(Decimal::ZERO),
                items_count: r.get("items_count"),
            }
        })
        .collect();

    Ok(PedidosListPage {
        total,
        page,
        has_next: i64::from(page * per_page) < total,
        pedidos,
    })
}

#[derive(Debug, Clone, Serialize)]
pub struct IdNombreRow {
    pub id: i64,
    pub nombre: String,
}

#[derive(Debug, Clone, Serialize)]
pub struct PedidoDetalleHeader {
    pub id: i64,
    pub fecha_creacion: String,
    pub nombre_comprador: String,
    pub dni_cuit_cuil: String,
    pub telefono_envio: String,
    pub email_envio: String,
    pub direccion_envio: String,
    pub localidad_envio: String,
    pub requiere_envio: bool,
    pub estado_envio: String,
    pub canal_id: i64,
    pub canal_nombre: String,
    pub estado_logistico_id: i64,
    pub estado_nombre: String,
    pub monto_total: Decimal,
    pub monto_pagado: Decimal,
    pub saldo_pendiente: Decimal,
    pub notas: String,
}

#[derive(Debug, Clone, Serialize)]
pub struct PedidoDetalleItemRow {
    pub id: i64,
    pub descripcion: String,
    pub tipo_item: String,
    pub precio_final_cobrado: Decimal,
    pub moneda_pago: String,
    pub unidad_fisica_id: Option<i64>,
    pub unidad_label: Option<String>,
}

#[derive(Debug, Clone, Serialize)]
pub struct PedidoPagoRow {
    pub id: i64,
    pub fecha: String,
    pub monto: Decimal,
    pub moneda: String,
    pub metodo_pago_nombre: Option<String>,
    pub notas: String,
}

#[derive(Debug, Clone, Serialize)]
pub struct UnidadStockOption {
    pub id: i64,
    pub label: String,
}

#[derive(Debug, Clone, Serialize)]
pub struct PedidoDetalleFull {
    pub header: PedidoDetalleHeader,
    pub items: Vec<PedidoDetalleItemRow>,
    pub pagos: Vec<PedidoPagoRow>,
    pub unidades_disponibles: Vec<UnidadStockOption>,
    pub estados: Vec<IdNombreRow>,
}

pub async fn ventas_get_pedido_detalle(
    pool: &MySqlPool,
    pedido_id: i64,
) -> Result<Option<PedidoDetalleFull>> {
    let hdr = sqlx::query(
        "SELECT p.id, DATE_FORMAT(p.fecha_creacion, '%Y-%m-%d %H:%i') AS fecha_creacion, \
         p.nombre_comprador, p.dni_cuit_cuil, p.telefono_envio, p.email_envio, \
         CAST(p.direccion_envio AS CHAR) AS direccion_envio, p.localidad_envio, \
         p.requiere_envio, p.estado_envio, p.canal_id, c.nombre AS canal_nombre, \
         p.estado_logistico_id, e.nombre AS estado_nombre, p.monto_total, \
         CAST(p.notas AS CHAR) AS notas \
         FROM ventas_pedido p \
         JOIN ventas_canalventa c ON c.id = p.canal_id \
         JOIN ventas_estadopedido e ON e.id = p.estado_logistico_id \
         WHERE p.id = ? AND p.is_deleted = 0 LIMIT 1",
    )
    .bind(pedido_id)
    .fetch_optional(pool)
    .await?;

    let Some(h) = hdr else {
        return Ok(None);
    };

    let items_rows = sqlx::query(
        "SELECT dp.id, dp.descripcion, dp.tipo_item, dp.precio_final_cobrado, dp.moneda_pago, \
         dp.unidad_fisica_id, \
         CASE WHEN uf.id IS NOT NULL THEN CONCAT('#', uf.id, ' ', m.nombre, ' T:', m.talle, ' ', m.color) ELSE NULL END AS unidad_label \
         FROM ventas_detallepedido dp \
         LEFT JOIN produccion_unidadfisica uf ON uf.id = dp.unidad_fisica_id \
         LEFT JOIN produccion_modelo m ON m.id = uf.modelo_id \
         WHERE dp.pedido_id = ? AND dp.is_deleted = 0 \
         ORDER BY dp.id ASC",
    )
    .bind(pedido_id)
    .fetch_all(pool)
    .await?;

    let pagos_rows = sqlx::query(
        "SELECT pg.id, DATE_FORMAT(pg.fecha, '%Y-%m-%d %H:%i') AS fecha, pg.monto, pg.moneda, \
         mp.nombre AS metodo_pago_nombre, pg.notas \
         FROM ventas_pagopedido pg \
         LEFT JOIN ventas_metodopago mp ON mp.id = pg.metodo_pago_id \
         WHERE pg.pedido_id = ? \
         ORDER BY pg.id DESC",
    )
    .bind(pedido_id)
    .fetch_all(pool)
    .await?;

    let stock_rows = sqlx::query(
        "SELECT uf.id, CONCAT('#', uf.id, ' - ', m.nombre, ' | T:', m.talle, ' | ', m.color) AS label \
         FROM produccion_unidadfisica uf \
         JOIN produccion_modelo m ON m.id = uf.modelo_id \
         WHERE uf.estado_produccion = 'STOCK' AND uf.is_deleted = 0 \
           AND NOT EXISTS (SELECT 1 FROM ventas_detallepedido dp WHERE dp.unidad_fisica_id = uf.id) \
         ORDER BY m.nombre ASC, m.talle ASC LIMIT 120",
    )
    .fetch_all(pool)
    .await?;

    let estados_rows = sqlx::query(
        "SELECT id, nombre FROM ventas_estadopedido WHERE is_deleted = 0 ORDER BY id ASC",
    )
    .fetch_all(pool)
    .await?;

    let pagos: Vec<PedidoPagoRow> = pagos_rows
        .iter()
        .map(|r| PedidoPagoRow {
            id: r.get("id"),
            fecha: r.get("fecha"),
            monto: r.get("monto"),
            moneda: r.get("moneda"),
            metodo_pago_nombre: r.get("metodo_pago_nombre"),
            notas: r.get("notas"),
        })
        .collect();

    let monto_total: Decimal = h.get("monto_total");
    let monto_pagado: Decimal = pagos.iter().map(|p| p.monto).sum();

    Ok(Some(PedidoDetalleFull {
        header: PedidoDetalleHeader {
            id: h.get("id"),
            fecha_creacion: h.get("fecha_creacion"),
            nombre_comprador: h.get("nombre_comprador"),
            dni_cuit_cuil: h.get("dni_cuit_cuil"),
            telefono_envio: h.get("telefono_envio"),
            email_envio: h.get("email_envio"),
            direccion_envio: h.get("direccion_envio"),
            localidad_envio: h.get("localidad_envio"),
            requiere_envio: h.get("requiere_envio"),
            estado_envio: h.get("estado_envio"),
            canal_id: h.get("canal_id"),
            canal_nombre: h.get("canal_nombre"),
            estado_logistico_id: h.get("estado_logistico_id"),
            estado_nombre: h.get("estado_nombre"),
            monto_total,
            monto_pagado,
            saldo_pendiente: (monto_total - monto_pagado).max(Decimal::ZERO),
            notas: h.get("notas"),
        },
        items: items_rows
            .iter()
            .map(|r| PedidoDetalleItemRow {
                id: r.get("id"),
                descripcion: r.get("descripcion"),
                tipo_item: r.get("tipo_item"),
                precio_final_cobrado: r.get("precio_final_cobrado"),
                moneda_pago: r.get("moneda_pago"),
                unidad_fisica_id: r.get("unidad_fisica_id"),
                unidad_label: r.get("unidad_label"),
            })
            .collect(),
        pagos,
        unidades_disponibles: stock_rows
            .iter()
            .map(|r| UnidadStockOption {
                id: r.get("id"),
                label: r.get("label"),
            })
            .collect(),
        estados: estados_rows
            .iter()
            .map(|r| IdNombreRow {
                id: r.get("id"),
                nombre: r.get("nombre"),
            })
            .collect(),
    }))
}

#[derive(Debug, Clone, Deserialize)]
pub struct NuevoPedidoItemInput {
    pub descripcion: String,
    pub precio_final_cobrado: Decimal,
    pub unidad_fisica_id: Option<i64>,
}

#[derive(Debug, Clone, Deserialize)]
pub struct CrearPedidoMultiItemInput {
    pub nombre_comprador: String,
    pub dni_cuit_cuil: String,
    pub telefono_envio: String,
    pub email_envio: String,
    pub direccion_envio: String,
    pub localidad_envio: String,
    pub requiere_envio: bool,
    pub canal_id: i64,
    pub estado_logistico_id: i64,
    pub metodo_pago_id: Option<i64>,
    pub monto_sena: Decimal,
    pub notas: String,
    pub items: Vec<NuevoPedidoItemInput>,
}

pub async fn ventas_crear_pedido_multi_item(
    pool: &MySqlPool,
    input: &CrearPedidoMultiItemInput,
    user_id: Option<i32>,
) -> Result<i64> {
    let total: Decimal = input.items.iter().map(|i| i.precio_final_cobrado).sum();
    let now = chrono::Utc::now().naive_utc();
    let mut tx = pool.begin().await?;

    let res = sqlx::query(
        "INSERT INTO ventas_pedido \
         (fecha_creacion, monto_total, notas, canal_id, estado_logistico_id, cliente_id, \
          deleted_at, deleted_by_id, is_deleted, direccion_envio, telefono_envio, metodo_pago_id, \
          moneda_pago, nombre_comprador, estado_envio, requiere_envio, monto_sena, localidad_envio, \
          moneda_sena, dni_cuit_cuil, email_envio) \
         VALUES (?, ?, ?, ?, ?, NULL, NULL, NULL, 0, ?, ?, ?, 'ARS', ?, 'ENVIAR', ?, ?, ?, 'ARS', ?, ?)",
    )
    .bind(now)
    .bind(total)
    .bind(input.notas.trim())
    .bind(input.canal_id)
    .bind(input.estado_logistico_id)
    .bind(input.direccion_envio.trim())
    .bind(input.telefono_envio.trim())
    .bind(input.metodo_pago_id)
    .bind(input.nombre_comprador.trim())
    .bind(input.requiere_envio)
    .bind(input.monto_sena)
    .bind(input.localidad_envio.trim())
    .bind(input.dni_cuit_cuil.trim())
    .bind(input.email_envio.trim())
    .execute(&mut *tx)
    .await?;

    let pedido_id = res.last_insert_id() as i64;

    for item in &input.items {
        let mut assigned_uid = None;
        if let Some(uid) = item.unidad_fisica_id {
            let ures = sqlx::query(
                "UPDATE produccion_unidadfisica SET estado_produccion = 'VENDIDO', fecha_vendido = ?, fecha_actualizacion = ?, pedido_id = ?, deposito_id = NULL \
                 WHERE id = ? AND estado_produccion = 'STOCK' AND pedido_id IS NULL AND is_deleted = 0",
            )
            .bind(now)
            .bind(now)
            .bind(pedido_id)
            .bind(uid)
            .execute(&mut *tx)
            .await?;
            if ures.rows_affected() == 0 {
                anyhow::bail!("La unidad #{uid} no está disponible en STOCK");
            }
            assigned_uid = Some(uid);
        }

        sqlx::query(
            "INSERT INTO ventas_detallepedido \
             (precio_final_cobrado, unidad_fisica_id, pedido_id, estado_previo, deleted_at, \
              deleted_by_id, is_deleted, descripcion, costo_confeccion_manual, costo_corte_manual, \
              costo_insumos_manual, metodo_pago_id, moneda_pago, tipo_item) \
             VALUES (?, ?, ?, 'STOCK', NULL, NULL, 0, ?, 0.00, 0.00, 0.00, ?, 'ARS', 'PRENDA')",
        )
        .bind(item.precio_final_cobrado)
        .bind(assigned_uid)
        .bind(pedido_id)
        .bind(item.descripcion.trim())
        .bind(input.metodo_pago_id)
        .execute(&mut *tx)
        .await?;
    }

    if input.monto_sena > Decimal::ZERO {
        sqlx::query(
            "INSERT INTO ventas_pagopedido \
             (monto, notas, fecha, metodo_pago_id, pedido_id, registrado_por_id, moneda) \
             VALUES (?, 'Seña inicial POS', ?, ?, ?, ?, 'ARS')",
        )
        .bind(input.monto_sena)
        .bind(now)
        .bind(input.metodo_pago_id)
        .bind(pedido_id)
        .bind(user_id)
        .execute(&mut *tx)
        .await?;
    }

    tx.commit().await?;
    Ok(pedido_id)
}

#[derive(Debug, Clone, Serialize)]
pub struct MovimientoEnvioRow {
    pub id: i64,
    pub pedido_id: i64,
    pub fecha: String,
    pub estado: String,
    pub tramo: String,
    pub costo: Decimal,
    pub numero_seguimiento: String,
    pub correo_estado: String,
    pub notas: String,
}

pub async fn ventas_listar_movimientos_envio(
    pool: &MySqlPool,
    limit: i64,
) -> Result<Vec<MovimientoEnvioRow>> {
    let rows = sqlx::query(
        "SELECT id, pedido_id, DATE_FORMAT(fecha, '%Y-%m-%d %H:%i') AS fecha, \
         estado, tramo, COALESCE(costo, 0.00) AS costo, numero_seguimiento, \
         correo_estado, CAST(notas AS CHAR) AS notas \
         FROM ventas_movimientoenvio ORDER BY id DESC LIMIT ?",
    )
    .bind(limit)
    .fetch_all(pool)
    .await?;
    Ok(rows
        .iter()
        .map(|r| MovimientoEnvioRow {
            id: r.get("id"),
            pedido_id: r.get("pedido_id"),
            fecha: r.get("fecha"),
            estado: r.get("estado"),
            tramo: r.get("tramo"),
            costo: r.get("costo"),
            numero_seguimiento: r.get("numero_seguimiento"),
            correo_estado: r.get("correo_estado"),
            notas: r.get("notas"),
        })
        .collect())
}

pub async fn ventas_crear_movimiento_envio(
    pool: &MySqlPool,
    pedido_id: i64,
    estado: &str,
    tramo: &str,
    costo: Decimal,
    numero_seguimiento: &str,
    notas: &str,
    user_id: Option<i32>,
) -> Result<i64> {
    let now = chrono::Utc::now().naive_utc();
    let res = sqlx::query(
        "INSERT INTO ventas_movimientoenvio \
         (estado, tramo, costo, notas, fecha, pedido_id, registrado_por_id, \
          numero_seguimiento, correo_consultado_en, correo_error, correo_estado, \
          correo_eventos_json, correo_etiqueta_pdf) \
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, NULL, '', '', NULL, NULL)",
    )
    .bind(estado.trim())
    .bind(tramo.trim())
    .bind(costo)
    .bind(notas.trim())
    .bind(now)
    .bind(pedido_id)
    .bind(user_id)
    .bind(numero_seguimiento.trim())
    .execute(pool)
    .await?;
    Ok(res.last_insert_id() as i64)
}

#[derive(Debug, Clone, Serialize)]
pub struct DevolucionCambioItemRow {
    pub id: i64,
    pub pedido_id: i64,
    pub nombre_comprador: String,
    pub descripcion: String,
    pub tipo_item: String,
    pub precio_final_cobrado: Decimal,
    pub unidad_fisica_id: Option<i64>,
    pub fecha_creacion: String,
}

pub async fn ventas_listar_devoluciones_items(
    pool: &MySqlPool,
    periodo: &str,
) -> Result<Vec<DevolucionCambioItemRow>> {
    let rows = sqlx::query(
        "SELECT dp.id, dp.pedido_id, p.nombre_comprador, dp.descripcion, dp.tipo_item, \
         dp.precio_final_cobrado, dp.unidad_fisica_id, \
         DATE_FORMAT(p.fecha_creacion, '%Y-%m-%d') AS fecha_creacion \
         FROM ventas_detallepedido dp \
         JOIN ventas_pedido p ON p.id = dp.pedido_id \
         WHERE dp.is_deleted = 0 AND p.is_deleted = 0 \
           AND dp.tipo_item IN ('DEVOLUCION', 'CAMBIO') \
           AND (? = '' OR DATE_FORMAT(p.fecha_creacion, '%Y-%m') = ?) \
         ORDER BY dp.id DESC LIMIT 100",
    )
    .bind(periodo)
    .bind(periodo)
    .fetch_all(pool)
    .await?;
    Ok(rows
        .iter()
        .map(|r| DevolucionCambioItemRow {
            id: r.get("id"),
            pedido_id: r.get("pedido_id"),
            nombre_comprador: r.get("nombre_comprador"),
            descripcion: r.get("descripcion"),
            tipo_item: r.get("tipo_item"),
            precio_final_cobrado: r.get("precio_final_cobrado"),
            unidad_fisica_id: r.get("unidad_fisica_id"),
            fecha_creacion: r.get("fecha_creacion"),
        })
        .collect())
}

pub async fn ventas_ejecutar_devolucion_o_cambio(
    pool: &MySqlPool,
    detalle_pedido_id: i64,
    tipo_accion: &str,
    nueva_unidad_id: Option<i64>,
) -> Result<i64> {
    let mut tx = pool.begin().await?;
    let dp = sqlx::query(
        "SELECT id, pedido_id, unidad_fisica_id FROM ventas_detallepedido WHERE id = ? AND is_deleted = 0 LIMIT 1",
    )
    .bind(detalle_pedido_id)
    .fetch_optional(&mut *tx)
    .await?
    .ok_or_else(|| anyhow::anyhow!("DetallePedido #{detalle_pedido_id} no encontrado"))?;

    let pedido_id: i64 = dp.get("pedido_id");
    let old_uid: Option<i64> = dp.get("unidad_fisica_id");
    let now = chrono::Utc::now().naive_utc();

    if let Some(uid) = old_uid {
        sqlx::query(
            "UPDATE produccion_unidadfisica SET estado_produccion = 'STOCK', pedido_id = NULL, fecha_vendido = NULL, fecha_actualizacion = ? WHERE id = ?",
        )
        .bind(now)
        .bind(uid)
        .execute(&mut *tx)
        .await?;
    }

    let final_tipo = if tipo_accion == "CAMBIO" { "CAMBIO" } else { "DEVOLUCION" };
    if final_tipo == "CAMBIO" {
        if let Some(new_uid) = nueva_unidad_id {
            let ures = sqlx::query(
                "UPDATE produccion_unidadfisica SET estado_produccion = 'VENDIDO', fecha_vendido = ?, fecha_actualizacion = ?, pedido_id = ?, deposito_id = NULL \
                 WHERE id = ? AND estado_produccion = 'STOCK' AND pedido_id IS NULL AND is_deleted = 0",
            )
            .bind(now)
            .bind(now)
            .bind(pedido_id)
            .bind(new_uid)
            .execute(&mut *tx)
            .await?;
            if ures.rows_affected() == 0 {
                anyhow::bail!("La unidad #{new_uid} no está disponible en STOCK");
            }
            sqlx::query("UPDATE ventas_detallepedido SET tipo_item = ?, unidad_fisica_id = ? WHERE id = ?")
                .bind(final_tipo)
                .bind(new_uid)
                .bind(detalle_pedido_id)
                .execute(&mut *tx)
                .await?;
        } else {
            sqlx::query("UPDATE ventas_detallepedido SET tipo_item = ?, unidad_fisica_id = NULL WHERE id = ?")
                .bind(final_tipo)
                .bind(detalle_pedido_id)
                .execute(&mut *tx)
                .await?;
        }
    } else {
        sqlx::query("UPDATE ventas_detallepedido SET tipo_item = ?, unidad_fisica_id = NULL WHERE id = ?")
            .bind(final_tipo)
            .bind(detalle_pedido_id)
            .execute(&mut *tx)
            .await?;
    }

    sqlx::query("UPDATE ventas_pedido SET estado_envio = 'ENVIO_A_LOGISTICO' WHERE id = ?")
        .bind(pedido_id)
        .execute(&mut *tx)
        .await?;

    tx.commit().await?;
    Ok(pedido_id)
}

#[derive(Debug, Clone, Serialize)]
pub struct ClienteMayoristaRow {
    pub id: i64,
    pub nombre: String,
    pub telefono: String,
    pub email: String,
    pub direccion: String,
    pub es_mayorista: bool,
    pub deposito_nombre: Option<String>,
}

pub async fn ventas_listar_clientes(pool: &MySqlPool) -> Result<Vec<ClienteMayoristaRow>> {
    let rows = sqlx::query(
        "SELECT c.id, c.nombre, c.telefono, c.email, CAST(c.direccion AS CHAR) AS direccion, \
         c.es_mayorista, d.nombre AS deposito_nombre \
         FROM ventas_cliente c \
         LEFT JOIN produccion_deposito d ON d.id = c.deposito_id \
         WHERE c.is_deleted = 0 ORDER BY c.es_mayorista DESC, c.nombre ASC LIMIT 200",
    )
    .fetch_all(pool)
    .await?;
    Ok(rows
        .iter()
        .map(|r| ClienteMayoristaRow {
            id: r.get("id"),
            nombre: r.get("nombre"),
            telefono: r.get("telefono"),
            email: r.get("email"),
            direccion: r.get("direccion"),
            es_mayorista: r.get("es_mayorista"),
            deposito_nombre: r.get("deposito_nombre"),
        })
        .collect())
}

pub async fn ventas_crear_cliente(
    pool: &MySqlPool,
    nombre: &str,
    telefono: &str,
    email: &str,
    direccion: &str,
    es_mayorista: bool,
) -> Result<i64> {
    let now = chrono::Utc::now().naive_utc();
    let res = sqlx::query(
        "INSERT INTO ventas_cliente \
         (nombre, telefono, email, notas, fecha_creacion, deleted_at, deleted_by_id, is_deleted, \
          direccion, es_mayorista, deposito_id) \
         VALUES (?, ?, ?, '', ?, NULL, NULL, 0, ?, ?, NULL)",
    )
    .bind(nombre.trim())
    .bind(telefono.trim())
    .bind(email.trim())
    .bind(now)
    .bind(direccion.trim())
    .bind(es_mayorista)
    .execute(pool)
    .await?;
    Ok(res.last_insert_id() as i64)
}

#[derive(Debug, Clone, Serialize)]
pub struct VentasDashboardCanal {
    pub id: i64,
    pub nombre: String,
    pub color: String,
    pub num_pedidos: i64,
}

#[derive(Debug, Clone, Serialize)]
pub struct VentasDashboardPedido {
    pub id: i64,
    pub fecha_ddmmyy: String,
    pub hora: String,
    pub mes_key: String,
    pub comprador: String,
    pub articulos: String,
    pub canal_nombre: String,
    pub canal_color: String,
    pub metodo_pago: String,
    pub estado_nombre: String,
    pub estado_color: String,
    pub estado_envio: String,
    pub monto_total: Decimal,
    pub saldo_pendiente: Decimal,
    pub comprobante_label: String,
}

#[derive(Debug, Clone, Serialize)]
pub struct VentasDashboardMes {
    pub mes_key: String,
    pub mes_nombre: String,
    pub is_actual: bool,
    pub pedidos_count: usize,
    pub monto_total: Decimal,
    pub pedidos: Vec<VentasDashboardPedido>,
}

#[derive(Debug, Clone, Serialize, Default)]
pub struct VentasDashboardResumenProc {
    pub fabricacion: usize,
    pub arreglos: usize,
    pub listos: usize,
    pub en_correo: usize,
    pub cambios_devoluciones: usize,
}

#[derive(Debug, Clone, Serialize)]
pub struct VentasDashboardData {
    pub canales: Vec<VentasDashboardCanal>,
    pub total_pedidos: usize,
    pub procesando: Vec<VentasDashboardPedido>,
    pub resumen_procesando: VentasDashboardResumenProc,
    pub meses: Vec<VentasDashboardMes>,
}

pub async fn ventas_dashboard_data(
    pool: &MySqlPool,
    canal_id: Option<i64>,
    q: Option<&str>,
) -> Result<VentasDashboardData> {
    let canal_rows = sqlx::query(
        "SELECT c.id, c.nombre, COALESCE(NULLIF(c.color, ''), '#6366f1') AS color, \
         (SELECT COUNT(*) FROM ventas_pedido p WHERE p.canal_id = c.id AND p.is_deleted = 0) AS num_pedidos \
         FROM ventas_canalventa c WHERE c.is_deleted = 0 ORDER BY num_pedidos DESC, c.id ASC",
    )
    .fetch_all(pool)
    .await?;

    let canales: Vec<VentasDashboardCanal> = canal_rows
        .iter()
        .map(|r| VentasDashboardCanal {
            id: r.get("id"),
            nombre: r.get("nombre"),
            color: r.get("color"),
            num_pedidos: r.get("num_pedidos"),
        })
        .collect();

    let mut where_sql = String::from(" WHERE p.is_deleted = 0");
    let mut binds: Vec<String> = Vec::new();
    if let Some(cid) = canal_id {
        where_sql.push_str(" AND p.canal_id = ?");
        binds.push(cid.to_string());
    }
    if let Some(term) = q.map(str::trim).filter(|s| !s.is_empty()) {
        where_sql.push_str(" AND (p.nombre_comprador LIKE ? OR p.dni_cuit_cuil LIKE ? OR CAST(p.id AS CHAR) = ?)");
        let pat = format!("%{term}%");
        binds.push(pat.clone());
        binds.push(pat);
        binds.push(term.to_string());
    }

    let sql = format!(
        "SELECT p.id, DATE_FORMAT(p.fecha_creacion, '%d/%m/%y') AS fecha_ddmmyy, \
         DATE_FORMAT(p.fecha_creacion, '%H:%i') AS hora, \
         DATE_FORMAT(p.fecha_creacion, '%Y-%m') AS mes_key, \
         p.nombre_comprador, c.nombre AS canal_nombre, \
         COALESCE(NULLIF(c.color, ''), '#6366f1') AS canal_color, \
         COALESCE(mp.nombre, '-') AS metodo_pago, \
         e.nombre AS estado_nombre, COALESCE(NULLIF(e.color, ''), '#f59e0b') AS estado_color, \
         p.estado_envio, p.monto_total, \
         (SELECT COUNT(*) FROM ventas_detallepedido da WHERE da.pedido_id = p.id AND da.is_deleted = 0 AND da.tipo_item = 'ARREGLO') AS has_arreglo, \
         COALESCE((SELECT SUM(pg.monto) FROM ventas_pagopedido pg WHERE pg.pedido_id = p.id), 0) AS monto_pagado, \
         COALESCE((SELECT GROUP_CONCAT(COALESCE(CONCAT(m.nombre, ' T', m.talle), NULLIF(dp.descripcion, ''), 'Ítem') SEPARATOR ', ') \
                   FROM ventas_detallepedido dp \
                   LEFT JOIN produccion_unidadfisica uf ON uf.id = dp.unidad_fisica_id \
                   LEFT JOIN produccion_modelo m ON m.id = uf.modelo_id \
                   WHERE dp.pedido_id = p.id AND dp.is_deleted = 0), '-') AS articulos, \
         COALESCE((SELECT CONCAT(fv.tipo, ' ', LPAD(fv.punto_venta, 4, '0'), '-', LPAD(fv.numero, 8, '0')) \
                   FROM fiscal_comprobanteventa fv WHERE fv.pedido_id = p.id AND fv.anulado = 0 ORDER BY fv.id DESC LIMIT 1), '') AS comprobante_label \
         FROM ventas_pedido p \
         JOIN ventas_canalventa c ON c.id = p.canal_id \
         JOIN ventas_estadopedido e ON e.id = p.estado_logistico_id \
         LEFT JOIN ventas_metodopago mp ON mp.id = p.metodo_pago_id \
         LEFT JOIN ventas_cliente cl ON cl.id = p.cliente_id \
         {where_sql} AND COALESCE(cl.es_mayorista, 0) = 0 \
         ORDER BY p.fecha_creacion DESC, p.id DESC LIMIT 400"
    );
    let mut query = sqlx::query(&sql);
    for b in &binds {
        query = query.bind(b);
    }
    let rows = query.fetch_all(pool).await?;

    let mut procesando = Vec::new();
    let mut resumen = VentasDashboardResumenProc::default();
    let mut meses_map: std::collections::BTreeMap<String, Vec<VentasDashboardPedido>> = std::collections::BTreeMap::new();
    let total_pedidos = rows.len();

    for r in &rows {
        let monto_total: Decimal = r.get("monto_total");
        let monto_pagado: Decimal = r.get("monto_pagado");
        let estado_envio: String = r.get("estado_envio");
        let estado_nombre: String = r.get("estado_nombre");
        let mes_key: String = r.get("mes_key");
        let item = VentasDashboardPedido {
            id: r.get("id"),
            fecha_ddmmyy: r.get("fecha_ddmmyy"),
            hora: r.get("hora"),
            mes_key: mes_key.clone(),
            comprador: r.get("nombre_comprador"),
            articulos: r.get("articulos"),
            canal_nombre: r.get("canal_nombre"),
            canal_color: r.get("canal_color"),
            metodo_pago: r.get("metodo_pago"),
            estado_nombre: estado_nombre.clone(),
            estado_color: r.get("estado_color"),
            estado_envio: estado_envio.clone(),
            monto_total,
            saldo_pendiente: (monto_total - monto_pagado).max(Decimal::ZERO),
            comprobante_label: r.get("comprobante_label"),
        };

        // Misma regla que ventas/views.py (is_procesando + resumen_procesando)
        let proc_states = [
            "ENVIAR", "EN_CAMINO", "CAMBIO", "DEVOLUCION", "ENVIO_KOUX",
            "RECIBIDO_KOUX", "CAMBIO_ENVIAR", "CAMBIO_EN_CAMINO",
        ];
        let is_proc = (proc_states.contains(&estado_envio.as_str())
            || estado_nombre == "En Producción"
            || estado_nombre == "Listo para Entregar")
            && estado_nombre != "Finalizado"
            && estado_nombre != "Cancelado";
        if is_proc {
            let has_arreglo: i64 = r.get("has_arreglo");
            if matches!(estado_envio.as_str(), "EN_CAMINO" | "ENVIAR") {
                resumen.en_correo += 1;
            } else if matches!(
                estado_envio.as_str(),
                "CAMBIO" | "DEVOLUCION" | "ENVIO_KOUX" | "RECIBIDO_KOUX" | "CAMBIO_ENVIAR" | "CAMBIO_EN_CAMINO"
            ) {
                resumen.cambios_devoluciones += 1;
            } else if estado_nombre == "Listo para Entregar" {
                resumen.listos += 1;
            } else if has_arreglo > 0 {
                resumen.arreglos += 1;
            } else {
                resumen.fabricacion += 1;
            }
            procesando.push(item.clone());
        }
        meses_map.entry(mes_key).or_default().push(item);
    }

    let current_ym = chrono::Utc::now().format("%Y-%m").to_string();
    let month_names = [
        ("01", "Enero"), ("02", "Febrero"), ("03", "Marzo"), ("04", "Abril"),
        ("05", "Mayo"), ("06", "Junio"), ("07", "Julio"), ("08", "Agosto"),
        ("09", "Septiembre"), ("10", "Octubre"), ("11", "Noviembre"), ("12", "Diciembre"),
    ];
    let meses: Vec<VentasDashboardMes> = meses_map
        .into_iter()
        .rev()
        .map(|(mk, peds)| {
            let mut parts = mk.split('-');
            let yr = parts.next().unwrap_or("");
            let mo = parts.next().unwrap_or("");
            let mo_name = month_names.iter().find(|(k, _)| *k == mo).map(|(_, v)| *v).unwrap_or(mo);
            let monto_total = peds.iter().map(|p| p.monto_total).sum();
            VentasDashboardMes {
                is_actual: mk == current_ym,
                mes_key: mk.clone(),
                mes_nombre: format!("{mo_name} {yr}"),
                pedidos_count: peds.len(),
                monto_total,
                pedidos: peds,
            }
        })
        .collect();

    Ok(VentasDashboardData {
        canales,
        total_pedidos,
        procesando,
        resumen_procesando: resumen,
        meses,
    })
}
