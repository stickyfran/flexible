use anyhow::Result;
use rust_decimal::Decimal;
use serde::Serialize;
use sqlx::{MySqlPool, Row};
use std::collections::{HashMap, HashSet};

#[derive(Debug, Serialize)]
pub struct PrecioDesactualizadoItem {
    pub modelo: String,
    pub color: String,
    pub categoria_precio: String,
    pub costo_actual_ars: Decimal,
    pub costo_al_ajustar_ars: Option<Decimal>,
    pub aumento_costo_pct: Option<Decimal>,
    pub precio_lista_ars: Decimal,
    pub sin_referencia: bool,
}

#[derive(Debug, Serialize)]
pub struct PreciosDesactualizadosReport {
    pub total_alertas: usize,
    pub umbral_aumento_pct: Decimal,
    pub dolar_oficial: Decimal,
    pub alertas: Vec<PrecioDesactualizadoItem>,
}

pub async fn costos_precios_desactualizados(
    pool: &MySqlPool,
    umbral_aumento_pct: Decimal,
    limite: usize,
) -> Result<PreciosDesactualizadosReport> {
    let dolar: Decimal = sqlx::query_scalar(
        "SELECT dolar_oficial FROM produccion_tipocambio ORDER BY fecha DESC, id DESC LIMIT 1",
    )
    .fetch_optional(pool)
    .await?
    .unwrap_or(Decimal::ONE);

    let insumo_rows = sqlx::query(
        "SELECT mi.modelo_id, \
                SUM(mi.cantidad * CASE WHEN i.moneda = 'USD' THEN i.costo_unitario * ? ELSE i.costo_unitario END) AS costo_ins \
         FROM produccion_modeloinsumo mi \
         INNER JOIN produccion_insumo i ON mi.insumo_id = i.id \
         GROUP BY mi.modelo_id",
    )
    .bind(dolar)
    .fetch_all(pool)
    .await?;

    let mut costo_insumos_map: HashMap<i64, Decimal> = HashMap::new();
    for r in insumo_rows {
        costo_insumos_map.insert(r.get("modelo_id"), r.get("costo_ins"));
    }

    let modelos = sqlx::query(
        "SELECT m.id, m.nombre, m.color, m.categoria_precio, m.precio_lista, m.costo_al_ajustar, \
                CASE WHEN m.taller_corte_id IS NOT NULL THEN COALESCE(m.costo_corte, tc.precio_estandar_corte, 0) ELSE 0 END AS c_corte, \
                CASE WHEN m.taller_confeccion_id IS NOT NULL THEN COALESCE(m.costo_confeccion, tconf.precio_estandar_confeccion, 0) ELSE 0 END AS c_conf \
         FROM produccion_modelo m \
         LEFT JOIN produccion_taller tc ON m.taller_corte_id = tc.id \
         LEFT JOIN produccion_taller tconf ON m.taller_confeccion_id = tconf.id \
         WHERE m.is_deleted = 0 \
         ORDER BY m.nombre ASC, m.color ASC, m.talle ASC",
    )
    .fetch_all(pool)
    .await?;

    let mut vistos: HashSet<(String, String, String)> = HashSet::new();
    let mut alertas = Vec::new();

    for m in modelos {
        let nombre: String = m.get("nombre");
        let color: String = m.get("color");
        let cat: String = m.get::<Option<String>, _>("categoria_precio").unwrap_or_default();
        let key = (nombre.clone(), color.clone(), cat.clone());
        if !vistos.insert(key) {
            continue;
        }

        let mid: i64 = m.get("id");
        let c_ins = costo_insumos_map.get(&mid).copied().unwrap_or(Decimal::ZERO);
        let c_corte: Decimal = m.get("c_corte");
        let c_conf: Decimal = m.get("c_conf");
        let costo_act = (c_ins + c_corte + c_conf).round_dp(2);
        if costo_act <= Decimal::ZERO {
            continue;
        }

        let costo_ref: Option<Decimal> = m.get("costo_al_ajustar");
        let sin_ref = costo_ref.is_none_or(|v| v <= Decimal::ZERO);
        let aum_pct = match costo_ref {
            Some(ref_v) if ref_v > Decimal::ZERO => {
                Some((((costo_act - ref_v) / ref_v) * Decimal::from(100)).round_dp(2))
            }
            _ => None,
        };

        let desactualizado = sin_ref || aum_pct.is_some_and(|a| a >= umbral_aumento_pct);
        if !desactualizado {
            continue;
        }

        let precio_lista: Decimal = m.get("precio_lista");
        alertas.push(PrecioDesactualizadoItem {
            modelo: nombre,
            color,
            categoria_precio: cat,
            costo_actual_ars: costo_act,
            costo_al_ajustar_ars: costo_ref,
            aumento_costo_pct: aum_pct,
            precio_lista_ars: precio_lista,
            sin_referencia: sin_ref,
        });
    }

    let total_alertas = alertas.len();
    alertas.truncate(limite);

    Ok(PreciosDesactualizadosReport {
        total_alertas,
        umbral_aumento_pct,
        dolar_oficial: dolar,
        alertas,
    })
}

#[derive(Debug, Serialize)]
pub struct PuntoEquilibrioReport {
    pub periodo: String,
    pub costos_fijos_mensuales_ars: Decimal,
    pub margen_contribucion_estimado_pct: Decimal,
    pub ticket_promedio_referencia_ars: Decimal,
    pub facturacion_minima_equilibrio_ars: Decimal,
    pub pedidos_minimos_al_mes: i64,
}

pub async fn costos_punto_equilibrio(
    pool: &MySqlPool,
    periodo: &str,
) -> Result<PuntoEquilibrioReport> {
    let dolar: Decimal = sqlx::query_scalar(
        "SELECT dolar_oficial FROM produccion_tipocambio ORDER BY fecha DESC, id DESC LIMIT 1",
    )
    .fetch_optional(pool)
    .await?
    .unwrap_or(Decimal::ONE);

    let cf_rows = sqlx::query(
        "SELECT monto, moneda, periodicidad FROM produccion_costofijo WHERE activo = 1 AND is_deleted = 0",
    )
    .fetch_all(pool)
    .await?;

    let mut total_cf = Decimal::ZERO;
    for r in cf_rows {
        let monto: Decimal = r.get("monto");
        let moneda: String = r.get("moneda");
        let per: String = r.get("periodicidad");
        let divisor = match per.as_str() {
            "BIMESTRAL" => Decimal::from(2),
            "TRIMESTRAL" => Decimal::from(3),
            "SEMESTRAL" => Decimal::from(6),
            "ANUAL" => Decimal::from(12),
            _ => Decimal::ONE,
        };
        let mensual = monto / divisor;
        total_cf += if moneda == "USD" {
            mensual * dolar
        } else {
            mensual
        };
    }

    let recent_pedidos: Vec<Decimal> = sqlx::query_scalar(
        "SELECT monto_total FROM ventas_pedido WHERE is_deleted = 0 ORDER BY fecha_creacion DESC LIMIT 50",
    )
    .fetch_all(pool)
    .await?;

    let ticket_prom = if recent_pedidos.is_empty() {
        Decimal::from(150_000)
    } else {
        let sum: Decimal = recent_pedidos.iter().copied().sum();
        sum / Decimal::from(recent_pedidos.len())
    };

    let margen_contrib = Decimal::new(45, 2); // 0.45
    let facturacion_eq = total_cf / margen_contrib;
    let pedidos_eq = if ticket_prom > Decimal::ZERO {
        (facturacion_eq / ticket_prom)
            .trunc()
            .to_string()
            .parse::<i64>()
            .unwrap_or(0)
    } else {
        0
    };

    Ok(PuntoEquilibrioReport {
        periodo: periodo.to_string(),
        costos_fijos_mensuales_ars: total_cf.round_dp(2),
        margen_contribucion_estimado_pct: Decimal::from(45),
        ticket_promedio_referencia_ars: ticket_prom.round_dp(2),
        facturacion_minima_equilibrio_ars: facturacion_eq.round_dp(2),
        pedidos_minimos_al_mes: pedidos_eq,
    })
}

#[derive(Debug, Serialize)]
pub struct EstadoResultadosReport {
    pub periodo: String,
    pub ventas_totales_ars: Decimal,
    pub cmv_insumos_ars: Decimal,
    pub cmv_corte_ars: Decimal,
    pub cmv_confeccion_ars: Decimal,
    pub cmv_total_ars: Decimal,
    pub margen_bruto_ars: Decimal,
    pub costos_fijos_ars: Decimal,
    pub utilidad_operativa_ars: Decimal,
}

pub async fn costos_estado_resultados(
    pool: &MySqlPool,
    periodo: &str,
) -> Result<EstadoResultadosReport> {
    let parts: Vec<&str> = periodo.split('-').collect();
    anyhow::ensure!(parts.len() == 2, "Periodo inválido, esperado YYYY-MM");
    let anio: i32 = parts[0].parse()?;
    let mes: u32 = parts[1].parse()?;

    let dolar: Decimal = sqlx::query_scalar(
        "SELECT dolar_oficial FROM produccion_tipocambio ORDER BY fecha DESC, id DESC LIMIT 1",
    )
    .fetch_optional(pool)
    .await?
    .unwrap_or(Decimal::ONE);

    let ventas_totales: Decimal = sqlx::query_scalar(
        "SELECT COALESCE(SUM(monto_total), 0) FROM ventas_pedido \
         WHERE is_deleted = 0 AND YEAR(fecha_creacion) = ? AND MONTH(fecha_creacion) = ?",
    )
    .bind(anio)
    .bind(mes)
    .fetch_one(pool)
    .await?;

    let insumo_rows = sqlx::query(
        "SELECT mi.modelo_id, \
                SUM(mi.cantidad * CASE WHEN i.moneda = 'USD' THEN i.costo_unitario * ? ELSE i.costo_unitario END) AS costo_ins \
         FROM produccion_modeloinsumo mi \
         INNER JOIN produccion_insumo i ON mi.insumo_id = i.id \
         GROUP BY mi.modelo_id",
    )
    .bind(dolar)
    .fetch_all(pool)
    .await?;

    let mut costo_insumos_map: HashMap<i64, Decimal> = HashMap::new();
    for r in insumo_rows {
        costo_insumos_map.insert(r.get("modelo_id"), r.get("costo_ins"));
    }

    let detalles = sqlx::query(
        "SELECT dp.costo_insumos_manual, dp.costo_corte_manual, dp.costo_confeccion_manual, \
                dp.unidad_fisica_id, u.costo_corte_real, u.costo_confeccion_real, u.modelo_id \
         FROM ventas_detallepedido dp \
         INNER JOIN ventas_pedido p ON dp.pedido_id = p.id \
         LEFT JOIN produccion_unidadfisica u ON dp.unidad_fisica_id = u.id \
         WHERE p.is_deleted = 0 AND dp.is_deleted = 0 AND dp.tipo_item = 'VENTA' \
           AND YEAR(p.fecha_creacion) = ? AND MONTH(p.fecha_creacion) = ?",
    )
    .bind(anio)
    .bind(mes)
    .fetch_all(pool)
    .await?;

    let mut cmv_insumos = Decimal::ZERO;
    let mut cmv_corte = Decimal::ZERO;
    let mut cmv_confeccion = Decimal::ZERO;

    for d in detalles {
        let ins_m: Decimal = d.get("costo_insumos_manual");
        let cr_m: Decimal = d.get("costo_corte_manual");
        let cf_m: Decimal = d.get("costo_confeccion_manual");

        if (ins_m + cr_m + cf_m) > Decimal::ZERO {
            cmv_insumos += ins_m;
            cmv_corte += cr_m;
            cmv_confeccion += cf_m;
        } else if d.get::<Option<i64>, _>("unidad_fisica_id").is_some() {
            let cr: Option<Decimal> = d.get("costo_corte_real");
            let cf: Option<Decimal> = d.get("costo_confeccion_real");
            let mid: Option<i64> = d.get("modelo_id");
            cmv_corte += cr.unwrap_or(Decimal::ZERO);
            cmv_confeccion += cf.unwrap_or(Decimal::ZERO);
            if let Some(m) = mid {
                cmv_insumos += costo_insumos_map.get(&m).copied().unwrap_or(Decimal::ZERO);
            }
        }
    }

    let cf_rows = sqlx::query(
        "SELECT monto, moneda, periodicidad FROM produccion_costofijo WHERE activo = 1 AND is_deleted = 0",
    )
    .fetch_all(pool)
    .await?;

    let mut total_cf = Decimal::ZERO;
    for r in cf_rows {
        let monto: Decimal = r.get("monto");
        let moneda: String = r.get("moneda");
        let per: String = r.get("periodicidad");
        let divisor = match per.as_str() {
            "BIMESTRAL" => Decimal::from(2),
            "TRIMESTRAL" => Decimal::from(3),
            "SEMESTRAL" => Decimal::from(6),
            "ANUAL" => Decimal::from(12),
            _ => Decimal::ONE,
        };
        let mensual = monto / divisor;
        total_cf += if moneda == "USD" {
            mensual * dolar
        } else {
            mensual
        };
    }

    let cmv_total = cmv_insumos + cmv_corte + cmv_confeccion;
    let margen_bruto = ventas_totales - cmv_total;
    let utilidad = margen_bruto - total_cf;

    Ok(EstadoResultadosReport {
        periodo: periodo.to_string(),
        ventas_totales_ars: ventas_totales.round_dp(2),
        cmv_insumos_ars: cmv_insumos.round_dp(2),
        cmv_corte_ars: cmv_corte.round_dp(2),
        cmv_confeccion_ars: cmv_confeccion.round_dp(2),
        cmv_total_ars: cmv_total.round_dp(2),
        margen_bruto_ars: margen_bruto.round_dp(2),
        costos_fijos_ars: total_cf.round_dp(2),
        utilidad_operativa_ars: utilidad.round_dp(2),
    })
}

#[derive(Debug, Serialize)]
pub struct InsumoUsdImpacto {
    pub insumo: String,
    pub costo_usd: Decimal,
    pub costo_ars_actual: Decimal,
    pub costo_ars_proyectado: Decimal,
    pub diferencia_ars: Decimal,
}

#[derive(Debug, Serialize)]
pub struct ImpactoDevaluacionReport {
    pub dolar_actual: Decimal,
    pub dolar_proyectado: Decimal,
    pub variacion_dolar_pct: Decimal,
    pub total_insumos_usd: usize,
    pub insumos_usd: Vec<InsumoUsdImpacto>,
}

pub async fn costos_impacto_devaluacion(
    pool: &MySqlPool,
    nuevo_dolar_ars: Decimal,
) -> Result<ImpactoDevaluacionReport> {
    anyhow::ensure!(
        nuevo_dolar_ars > Decimal::ZERO,
        "nuevo_dolar_ars debe ser mayor a 0"
    );

    let dolar_actual: Decimal = sqlx::query_scalar(
        "SELECT dolar_oficial FROM produccion_tipocambio ORDER BY fecha DESC, id DESC LIMIT 1",
    )
    .fetch_optional(pool)
    .await?
    .unwrap_or(Decimal::ONE);

    let variacion_dolar_pct = if dolar_actual > Decimal::ZERO {
        (((nuevo_dolar_ars - dolar_actual) / dolar_actual) * Decimal::from(100)).round_dp(2)
    } else {
        Decimal::ZERO
    };

    let rows = sqlx::query(
        "SELECT nombre, costo_unitario FROM produccion_insumo \
         WHERE moneda = 'USD' AND is_deleted = 0 ORDER BY nombre ASC",
    )
    .fetch_all(pool)
    .await?;

    let insumos_usd: Vec<InsumoUsdImpacto> = rows
        .into_iter()
        .map(|r| {
            let costo_usd: Decimal = r.get("costo_unitario");
            let c_act = (costo_usd * dolar_actual).round_dp(2);
            let c_new = (costo_usd * nuevo_dolar_ars).round_dp(2);
            InsumoUsdImpacto {
                insumo: r.get("nombre"),
                costo_usd,
                costo_ars_actual: c_act,
                costo_ars_proyectado: c_new,
                diferencia_ars: (c_new - c_act).round_dp(2),
            }
        })
        .collect();

    Ok(ImpactoDevaluacionReport {
        dolar_actual,
        dolar_proyectado: nuevo_dolar_ars,
        variacion_dolar_pct,
        total_insumos_usd: insumos_usd.len(),
        insumos_usd,
    })
}

#[derive(Debug, Serialize)]
pub struct AnalisisModeloInsumoRow {
    pub insumo: String,
    pub moneda_original: String,
    pub cantidad: Decimal,
    pub costo_unitario_ars: Decimal,
    pub subtotal_ars: Decimal,
}

#[derive(Debug, Serialize)]
pub struct AnalisisModeloReport {
    pub id: i64,
    pub modelo: String,
    pub talle: String,
    pub color: String,
    pub codigo: String,
    pub categoria_precio: String,
    pub dolar_utilizado_ars: Decimal,
    pub costo_insumos_ars: Decimal,
    pub costo_corte_ars: Decimal,
    pub costo_confeccion_ars: Decimal,
    pub costo_total_unitario_ars: Decimal,
    pub precio_lista_ars: Decimal,
    pub ganancia_bruta_unitaria_ars: Decimal,
    pub margen_bruto_pct: Decimal,
    pub detalle_insumos: Vec<AnalisisModeloInsumoRow>,
}

pub async fn costos_analisis_modelo(
    pool: &MySqlPool,
    modelo_nombre_o_codigo: &str,
) -> Result<AnalisisModeloReport> {
    let dolar: Decimal = sqlx::query_scalar(
        "SELECT dolar_oficial FROM produccion_tipocambio ORDER BY fecha DESC, id DESC LIMIT 1",
    )
    .fetch_optional(pool)
    .await?
    .unwrap_or(Decimal::ONE);

    let ident = modelo_nombre_o_codigo.trim();
    let mut modelo_row = None;
    if let Ok(pk) = ident.parse::<i64>() {
        modelo_row = sqlx::query(
            "SELECT m.id, m.nombre, m.talle, m.color, m.woocommerce_sku, m.categoria_precio, \
                    m.precio_lista, m.taller_corte_id, m.taller_confeccion_id, \
                    m.costo_corte, m.costo_confeccion, \
                    tc.precio_estandar_corte, tconf.precio_estandar_confeccion \
             FROM produccion_modelo m \
             LEFT JOIN produccion_taller tc ON m.taller_corte_id = tc.id \
             LEFT JOIN produccion_taller tconf ON m.taller_confeccion_id = tconf.id \
             WHERE m.id = ? AND m.is_deleted = 0 LIMIT 1",
        )
        .bind(pk)
        .fetch_optional(pool)
        .await?;
    }

    if modelo_row.is_none() {
        let pattern = format!("%{}%", ident);
        modelo_row = sqlx::query(
            "SELECT m.id, m.nombre, m.talle, m.color, m.woocommerce_sku, m.categoria_precio, \
                    m.precio_lista, m.taller_corte_id, m.taller_confeccion_id, \
                    m.costo_corte, m.costo_confeccion, \
                    tc.precio_estandar_corte, tconf.precio_estandar_confeccion \
             FROM produccion_modelo m \
             LEFT JOIN produccion_taller tc ON m.taller_corte_id = tc.id \
             LEFT JOIN produccion_taller tconf ON m.taller_confeccion_id = tconf.id \
             WHERE m.is_deleted = 0 \
               AND (LOWER(m.nombre) LIKE LOWER(?) \
                    OR LOWER(COALESCE(m.woocommerce_sku, '')) = LOWER(?) \
                    OR LOWER(COALESCE(m.categoria_precio, '')) = LOWER(?)) \
             ORDER BY m.id ASC LIMIT 1",
        )
        .bind(&pattern)
        .bind(ident)
        .bind(ident)
        .fetch_optional(pool)
        .await?;
    }

    let r = modelo_row.ok_or_else(|| {
        anyhow::anyhow!("No se encontró ningún modelo con '{}'.", modelo_nombre_o_codigo)
    })?;

    let mid: i64 = r.get("id");
    let nombre: String = r.get("nombre");
    let talle: String = r.get::<Option<String>, _>("talle").unwrap_or_default();
    let color: String = r.get::<Option<String>, _>("color").unwrap_or_default();
    let sku: String = r.get::<Option<String>, _>("woocommerce_sku").unwrap_or_default();
    let cat: String = r.get::<Option<String>, _>("categoria_precio").unwrap_or_default();
    let precio_lista: Decimal = r.get("precio_lista");
    let tc_id: Option<i64> = r.get("taller_corte_id");
    let tconf_id: Option<i64> = r.get("taller_confeccion_id");
    let m_corte: Option<Decimal> = r.get("costo_corte");
    let m_conf: Option<Decimal> = r.get("costo_confeccion");
    let t_corte: Option<Decimal> = r.get("precio_estandar_corte");
    let t_conf: Option<Decimal> = r.get("precio_estandar_confeccion");

    let ins_rows = sqlx::query(
        "SELECT i.nombre, i.moneda, i.costo_unitario, mi.cantidad \
         FROM produccion_modeloinsumo mi \
         INNER JOIN produccion_insumo i ON mi.insumo_id = i.id \
         WHERE mi.modelo_id = ? \
         ORDER BY mi.id ASC",
    )
    .bind(mid)
    .fetch_all(pool)
    .await?;

    let mut costo_insumos_total = Decimal::ZERO;
    let mut detalle_insumos = Vec::with_capacity(ins_rows.len());
    for ir in ins_rows {
        let iname: String = ir.get("nombre");
        let moneda: String = ir.get("moneda");
        let c_orig: Decimal = ir.get("costo_unitario");
        let cant: Decimal = ir.get("cantidad");
        let c_unit = if moneda == "USD" {
            c_orig * dolar
        } else {
            c_orig
        };
        let sub = cant * c_unit;
        costo_insumos_total += sub;
        detalle_insumos.push(AnalisisModeloInsumoRow {
            insumo: iname,
            moneda_original: moneda,
            cantidad: cant,
            costo_unitario_ars: c_unit.round_dp(2),
            subtotal_ars: sub.round_dp(2),
        });
    }

    let avg_row = sqlx::query(
        "SELECT AVG(costo_corte_real) AS avg_corte, AVG(costo_confeccion_real) AS avg_conf \
         FROM produccion_unidadfisica \
         WHERE modelo_id = ? AND is_deleted = 0",
    )
    .bind(mid)
    .fetch_one(pool)
    .await?;

    let mut costo_corte: Decimal = avg_row
        .get::<Option<Decimal>, _>("avg_corte")
        .unwrap_or(Decimal::ZERO);
    let mut costo_confeccion: Decimal = avg_row
        .get::<Option<Decimal>, _>("avg_conf")
        .unwrap_or(Decimal::ZERO);

    if costo_corte <= Decimal::ZERO && tc_id.is_some() {
        costo_corte = m_corte.or(t_corte).unwrap_or(Decimal::ZERO);
    }
    if costo_confeccion <= Decimal::ZERO && tconf_id.is_some() {
        costo_confeccion = m_conf.or(t_conf).unwrap_or(Decimal::ZERO);
    }

    let costo_total = costo_insumos_total + costo_corte + costo_confeccion;
    let ganancia_bruta = precio_lista - costo_total;
    let margen_bruto_pct = if precio_lista > Decimal::ZERO {
        ((ganancia_bruta / precio_lista) * Decimal::from(100)).round_dp(2)
    } else {
        Decimal::ZERO
    };

    let codigo = if !sku.is_empty() {
        sku
    } else if !cat.is_empty() {
        cat.clone()
    } else {
        mid.to_string()
    };

    Ok(AnalisisModeloReport {
        id: mid,
        modelo: nombre,
        talle,
        color,
        codigo,
        categoria_precio: if cat.is_empty() { "-".to_string() } else { cat },
        dolar_utilizado_ars: dolar.round_dp(2),
        costo_insumos_ars: costo_insumos_total.round_dp(2),
        costo_corte_ars: costo_corte.round_dp(2),
        costo_confeccion_ars: costo_confeccion.round_dp(2),
        costo_total_unitario_ars: costo_total.round_dp(2),
        precio_lista_ars: precio_lista.round_dp(2),
        ganancia_bruta_unitaria_ars: ganancia_bruta.round_dp(2),
        margen_bruto_pct,
        detalle_insumos,
    })
}

#[derive(Debug, Serialize)]
pub struct MargenEsquemaCanalRow {
    pub canal: String,
    pub metodo_pago: String,
    pub origen_precio: String,
    pub pvp_ars: Decimal,
    pub comision_pct: Decimal,
    pub comision_ars: Decimal,
    pub costo_fijo_canal_ars: Decimal,
    pub ingreso_neto_ars: Decimal,
    pub ganancia_neta_ars: Decimal,
    pub margen_neto_pct: Decimal,
}

#[derive(Debug, Serialize)]
pub struct MargenMlSimRow {
    pub tipo_publicacion: String,
    pub listing_type_id: String,
    pub pvp_ml_ars: Decimal,
    pub comision_ml_pct: Decimal,
    pub comision_ml_ars: Decimal,
    pub costo_fijo_ml_ars: Decimal,
    pub ingreso_neto_ars: Decimal,
    pub ganancia_neta_ars: Decimal,
    pub margen_neto_pct: Decimal,
}

#[derive(Debug, Serialize)]
pub struct MargenPorCanalReport {
    pub modelo_id: i64,
    pub modelo: String,
    pub talle: String,
    pub color: String,
    pub categoria_precio: String,
    pub precio_lista_ars: Decimal,
    pub costo_fabricacion_ars: Decimal,
    pub esquemas_por_canal: Vec<MargenEsquemaCanalRow>,
    pub mercadolibre_publicaciones: Vec<MargenMlSimRow>,
}

pub async fn costos_margen_por_canal(
    pool: &MySqlPool,
    modelo_nombre_o_id: &str,
) -> Result<MargenPorCanalReport> {
    let dolar: Decimal = sqlx::query_scalar(
        "SELECT dolar_oficial FROM produccion_tipocambio ORDER BY fecha DESC, id DESC LIMIT 1",
    )
    .fetch_optional(pool)
    .await?
    .unwrap_or(Decimal::ONE);

    let ident = modelo_nombre_o_id.trim();
    let mut modelo_row = None;
    if let Ok(pk) = ident.parse::<i64>() {
        modelo_row = sqlx::query(
            "SELECT m.id, m.nombre, m.talle, m.color, m.categoria_precio, m.precio_lista, \
                    CASE WHEN m.taller_corte_id IS NOT NULL THEN COALESCE(m.costo_corte, tc.precio_estandar_corte, 0) ELSE 0 END AS c_corte, \
                    CASE WHEN m.taller_confeccion_id IS NOT NULL THEN COALESCE(m.costo_confeccion, tconf.precio_estandar_confeccion, 0) ELSE 0 END AS c_conf \
             FROM produccion_modelo m \
             LEFT JOIN produccion_taller tc ON m.taller_corte_id = tc.id \
             LEFT JOIN produccion_taller tconf ON m.taller_confeccion_id = tconf.id \
             WHERE m.id = ? AND m.is_deleted = 0 LIMIT 1",
        )
        .bind(pk)
        .fetch_optional(pool)
        .await?;
    }

    if modelo_row.is_none() {
        let pattern = format!("%{}%", ident);
        modelo_row = sqlx::query(
            "SELECT m.id, m.nombre, m.talle, m.color, m.categoria_precio, m.precio_lista, \
                    CASE WHEN m.taller_corte_id IS NOT NULL THEN COALESCE(m.costo_corte, tc.precio_estandar_corte, 0) ELSE 0 END AS c_corte, \
                    CASE WHEN m.taller_confeccion_id IS NOT NULL THEN COALESCE(m.costo_confeccion, tconf.precio_estandar_confeccion, 0) ELSE 0 END AS c_conf \
             FROM produccion_modelo m \
             LEFT JOIN produccion_taller tc ON m.taller_corte_id = tc.id \
             LEFT JOIN produccion_taller tconf ON m.taller_confeccion_id = tconf.id \
             WHERE m.is_deleted = 0 \
               AND (LOWER(m.nombre) LIKE LOWER(?) \
                    OR LOWER(COALESCE(m.woocommerce_sku, '')) = LOWER(?) \
                    OR LOWER(COALESCE(m.categoria_precio, '')) = LOWER(?)) \
             ORDER BY m.id ASC LIMIT 1",
        )
        .bind(&pattern)
        .bind(ident)
        .bind(ident)
        .fetch_optional(pool)
        .await?;
    }

    let r = modelo_row.ok_or_else(|| {
        anyhow::anyhow!("No se encontró el modelo '{}'.", modelo_nombre_o_id)
    })?;

    let mid: i64 = r.get("id");
    let nombre: String = r.get("nombre");
    let talle: String = r.get::<Option<String>, _>("talle").unwrap_or_default();
    let color: String = r.get::<Option<String>, _>("color").unwrap_or_default();
    let cat_letra: String = r.get::<Option<String>, _>("categoria_precio").unwrap_or_default();
    let precio_lista: Decimal = r.get("precio_lista");
    let c_corte: Decimal = r.get("c_corte");
    let c_conf: Decimal = r.get("c_conf");

    let c_ins: Decimal = sqlx::query_scalar(
        "SELECT COALESCE(SUM(mi.cantidad * CASE WHEN i.moneda = 'USD' THEN i.costo_unitario * ? ELSE i.costo_unitario END), 0) \
         FROM produccion_modeloinsumo mi \
         INNER JOIN produccion_insumo i ON mi.insumo_id = i.id \
         WHERE mi.modelo_id = ?",
    )
    .bind(dolar)
    .bind(mid)
    .fetch_one(pool)
    .await?;

    let costo_fab = (c_ins + c_corte + c_conf).round_dp(2);

    let cat_row = if !cat_letra.is_empty() {
        sqlx::query(
            "SELECT precio_web, precio_ml_clasica, precio_ml_premium \
             FROM produccion_preciocategoria WHERE letra = ? LIMIT 1",
        )
        .bind(&cat_letra)
        .fetch_optional(pool)
        .await?
    } else {
        None
    };

    let (cat_web, cat_ml_cls, cat_ml_prm): (Option<Decimal>, Option<Decimal>, Option<Decimal>) =
        match cat_row {
            Some(cr) => (
                cr.get("precio_web"),
                cr.get("precio_ml_clasica"),
                cr.get("precio_ml_premium"),
            ),
            None => (None, None, None),
        };

    let cfg = sqlx::query(
        "SELECT ml_comision_porcentaje, ml_comision_clasica_porcentaje, \
                ml_comision_premium_porcentaje, ml_costo_fijo_por_venta, \
                ml_sync_canal, ml_sync_metodo_pago \
         FROM produccion_configuracionintegraciones LIMIT 1",
    )
    .fetch_optional(pool)
    .await?;

    let (com_cls, com_prm, ml_costo_fijo, sync_canal, sync_metodo) = match cfg {
        Some(cr) => {
            let c_cls: Decimal = cr.get("ml_comision_clasica_porcentaje");
            let c_prm: Decimal = cr.get("ml_comision_premium_porcentaje");
            let fijo: Decimal = cr.get("ml_costo_fijo_por_venta");
            let canal: String = cr.get("ml_sync_canal");
            let metodo: String = cr.get("ml_sync_metodo_pago");
            (
                if c_cls > Decimal::ZERO { c_cls } else { Decimal::new(1650, 2) },
                if c_prm > Decimal::ZERO { c_prm } else { Decimal::new(3300, 2) },
                fijo,
                if canal.trim().is_empty() { "MercadoLibre".to_string() } else { canal.trim().to_string() },
                if metodo.trim().is_empty() { "Transferencia".to_string() } else { metodo.trim().to_string() },
            )
        }
        None => (
            Decimal::new(1650, 2),
            Decimal::new(3300, 2),
            Decimal::ZERO,
            "MercadoLibre".to_string(),
            "Transferencia".to_string(),
        ),
    };

    let hundred = Decimal::from(100);
    let esq_rows = sqlx::query(
        "SELECT c.nombre AS canal_nom, mp.nombre AS metodo_nom, e.porcentaje \
         FROM ventas_esquemapreciocanal e \
         INNER JOIN ventas_canalventa c ON e.canal_id = c.id \
         INNER JOIN ventas_metodopago mp ON e.metodo_pago_id = mp.id \
         WHERE e.is_deleted = 0 AND c.is_deleted = 0 AND mp.activo = 1 \
         ORDER BY c.nombre ASC, mp.nombre ASC",
    )
    .fetch_all(pool)
    .await?;

    let mut esquemas_por_canal = Vec::with_capacity(esq_rows.len());
    for er in esq_rows {
        let canal_nom: String = er.get("canal_nom");
        let metodo_nom: String = er.get("metodo_nom");
        let pct: Decimal = er.get("porcentaje");
        let mut pvp = (precio_lista * (Decimal::ONE + pct / hundred)).round_dp(2);
        let mut origen = format!("Lista +{}%", pct);

        if canal_nom.to_lowercase().contains("web") && metodo_nom.to_lowercase().contains("tarjeta") {
            if let Some(pw) = cat_web.filter(|&v| v > Decimal::ZERO) {
                pvp = pw.round_dp(2);
                origen = format!("Override PrecioCategoria {} (Web)", cat_letra);
            }
        }

        let (com_pct, fijo) = if canal_nom.to_lowercase().contains("mercado") {
            (com_cls, ml_costo_fijo)
        } else {
            (Decimal::ZERO, Decimal::ZERO)
        };
        let com_ars = (pvp * com_pct / hundred).round_dp(2);
        let ingreso_neto = (pvp - com_ars - fijo).round_dp(2);
        let ganancia_neta = (ingreso_neto - costo_fab).round_dp(2);
        let margen_pct = if pvp > Decimal::ZERO {
            ((ganancia_neta / pvp) * hundred).round_dp(2)
        } else {
            Decimal::ZERO
        };

        esquemas_por_canal.push(MargenEsquemaCanalRow {
            canal: canal_nom,
            metodo_pago: metodo_nom,
            origen_precio: origen,
            pvp_ars: pvp,
            comision_pct: com_pct.round_dp(2),
            comision_ars: com_ars,
            costo_fijo_canal_ars: fijo.round_dp(2),
            ingreso_neto_ars: ingreso_neto,
            ganancia_neta_ars: ganancia_neta,
            margen_neto_pct: margen_pct,
        });
    }

    let ml_markup_pct: Decimal = sqlx::query_scalar(
        "SELECT e.porcentaje \
         FROM ventas_esquemapreciocanal e \
         INNER JOIN ventas_canalventa c ON e.canal_id = c.id \
         INNER JOIN ventas_metodopago m ON e.metodo_pago_id = m.id \
         WHERE LOWER(c.nombre) = LOWER(?) AND c.is_deleted = 0 \
           AND LOWER(m.nombre) = LOWER(?) AND m.activo = 1 \
           AND e.is_deleted = 0 \
         LIMIT 1",
    )
    .bind(&sync_canal)
    .bind(&sync_metodo)
    .fetch_optional(pool)
    .await?
    .unwrap_or(Decimal::ZERO);

    let mut mercadolibre_publicaciones = Vec::with_capacity(2);
    for (lt, label, com_pct, cat_ovr) in [
        ("gold_special", "ML Clásica", com_cls, cat_ml_cls),
        ("gold_pro", "ML Premium", com_prm, cat_ml_prm),
    ] {
        let pvp_ml = match cat_ovr.filter(|&v| v > Decimal::ZERO) {
            Some(p) => p.round_dp(2),
            None => {
                let p_mk = precio_lista * (Decimal::ONE + ml_markup_pct / hundred);
                let factor = (Decimal::ONE - com_pct / hundred).max(Decimal::new(1, 4));
                (p_mk / factor).round_dp(2)
            }
        };
        let com_ars = (pvp_ml * com_pct / hundred).round_dp(2);
        let ing_neto = (pvp_ml - com_ars - ml_costo_fijo).round_dp(2);
        let gan_neta = (ing_neto - costo_fab).round_dp(2);
        let mrg_pct = if pvp_ml > Decimal::ZERO {
            ((gan_neta / pvp_ml) * hundred).round_dp(2)
        } else {
            Decimal::ZERO
        };

        mercadolibre_publicaciones.push(MargenMlSimRow {
            tipo_publicacion: label.to_string(),
            listing_type_id: lt.to_string(),
            pvp_ml_ars: pvp_ml,
            comision_ml_pct: com_pct.round_dp(2),
            comision_ml_ars: com_ars,
            costo_fijo_ml_ars: ml_costo_fijo.round_dp(2),
            ingreso_neto_ars: ing_neto,
            ganancia_neta_ars: gan_neta,
            margen_neto_pct: mrg_pct,
        });
    }

    Ok(MargenPorCanalReport {
        modelo_id: mid,
        modelo: nombre,
        talle,
        color,
        categoria_precio: if cat_letra.is_empty() { "-".to_string() } else { cat_letra },
        precio_lista_ars: precio_lista.round_dp(2),
        costo_fabricacion_ars: costo_fab,
        esquemas_por_canal,
        mercadolibre_publicaciones,
    })
}

#[derive(Debug, Serialize)]
pub struct BeRoasReport {
    pub modelo: String,
    pub pvp_ars: Decimal,
    pub costo_fabricacion_ars: Decimal,
    pub costo_pasarela_ars: Decimal,
    pub costo_financiacion_ars: Decimal,
    pub costo_impositivo_ars: Decimal,
    pub costo_envio_ars: Decimal,
    pub margen_contribucion_ars: Decimal,
    pub margen_contribucion_pct: Decimal,
    pub be_roas: Decimal,
    pub max_cpa_ars: Decimal,
    pub target_roas: Decimal,
    pub evaluacion: String,
}

pub async fn copilot_ads_calcular_be_roas(
    pool: &MySqlPool,
    modelo_id_o_nombre: &str,
    pvp_ars: Option<Decimal>,
    cuotas_absorbidas: i32,
    costo_envio_absorbido_ars: Decimal,
) -> Result<BeRoasReport> {
    let dolar: Decimal = sqlx::query_scalar(
        "SELECT dolar_oficial FROM produccion_tipocambio ORDER BY fecha DESC, id DESC LIMIT 1",
    )
    .fetch_optional(pool)
    .await?
    .unwrap_or(Decimal::ONE);

    let ident = modelo_id_o_nombre.trim();
    let mut modelo_row = None;
    if let Ok(pk) = ident.parse::<i64>() {
        modelo_row = sqlx::query(
            "SELECT m.id, m.nombre, m.precio_lista, \
                    CASE WHEN m.taller_corte_id IS NOT NULL THEN COALESCE(m.costo_corte, tc.precio_estandar_corte, 0) ELSE 0 END AS c_corte, \
                    CASE WHEN m.taller_confeccion_id IS NOT NULL THEN COALESCE(m.costo_confeccion, tconf.precio_estandar_confeccion, 0) ELSE 0 END AS c_conf \
             FROM produccion_modelo m \
             LEFT JOIN produccion_taller tc ON m.taller_corte_id = tc.id \
             LEFT JOIN produccion_taller tconf ON m.taller_confeccion_id = tconf.id \
             WHERE m.id = ? AND m.is_deleted = 0 LIMIT 1",
        )
        .bind(pk)
        .fetch_optional(pool)
        .await?;
    }
    if modelo_row.is_none() {
        let pat = format!("%{}%", ident);
        modelo_row = sqlx::query(
            "SELECT m.id, m.nombre, m.precio_lista, \
                    CASE WHEN m.taller_corte_id IS NOT NULL THEN COALESCE(m.costo_corte, tc.precio_estandar_corte, 0) ELSE 0 END AS c_corte, \
                    CASE WHEN m.taller_confeccion_id IS NOT NULL THEN COALESCE(m.costo_confeccion, tconf.precio_estandar_confeccion, 0) ELSE 0 END AS c_conf \
             FROM produccion_modelo m \
             LEFT JOIN produccion_taller tc ON m.taller_corte_id = tc.id \
             LEFT JOIN produccion_taller tconf ON m.taller_confeccion_id = tconf.id \
             WHERE m.is_deleted = 0 AND LOWER(m.nombre) LIKE LOWER(?) \
             ORDER BY m.id ASC LIMIT 1",
        )
        .bind(&pat)
        .fetch_optional(pool)
        .await?;
    }

    let default_pvp = Decimal::from(120000);
    let (nombre, precio, mut costo_fab) = match modelo_row {
        Some(r) => {
            let mid: i64 = r.get("id");
            let nom: String = r.get("nombre");
            let pl: Decimal = r.get("precio_lista");
            let c_corte: Decimal = r.get("c_corte");
            let c_conf: Decimal = r.get("c_conf");
            let c_ins: Decimal = sqlx::query_scalar(
                "SELECT COALESCE(SUM(mi.cantidad * CASE WHEN i.moneda = 'USD' THEN i.costo_unitario * ? ELSE i.costo_unitario END), 0) \
                 FROM produccion_modeloinsumo mi \
                 INNER JOIN produccion_insumo i ON mi.insumo_id = i.id \
                 WHERE mi.modelo_id = ?",
            )
            .bind(dolar)
            .bind(mid)
            .fetch_one(pool)
            .await?;
            let pvp = pvp_ars.filter(|&v| v > Decimal::ZERO).unwrap_or_else(|| {
                if pl > Decimal::ZERO { pl } else { default_pvp }
            });
            let cf = c_ins + c_corte + c_conf;
            (nom, pvp, cf)
        }
        None => {
            let pvp = pvp_ars.filter(|&v| v > Decimal::ZERO).unwrap_or(default_pvp);
            (ident.to_string(), pvp, pvp * Decimal::new(38, 2))
        }
    };

    if costo_fab <= Decimal::ZERO {
        costo_fab = precio * Decimal::new(38, 2);
    }

    let pct_pasarela = Decimal::new(725, 4); // 0.0725
    let costo_pasarela = precio * pct_pasarela;

    let pct_cuotas = match cuotas_absorbidas {
        6 => Decimal::new(20, 2),
        3 => Decimal::new(12, 2),
        _ => Decimal::ZERO,
    };
    let costo_financiacion = precio * pct_cuotas;

    let pct_iibb = Decimal::new(35, 3); // 0.035
    let costo_impositivo = precio * pct_iibb;

    let total_var = costo_fab + costo_pasarela + costo_financiacion + costo_impositivo + costo_envio_absorbido_ars;
    let margen_contrib = precio - total_var;
    let margen_pct_frac = if precio > Decimal::ZERO {
        margen_contrib / precio
    } else {
        Decimal::ZERO
    };

    let (be_roas, max_cpa, target_roas, evaluacion) = if margen_pct_frac <= Decimal::new(5, 2) {
        (
            Decimal::from(99),
            Decimal::ZERO,
            Decimal::from(99),
            "CRÍTICO: El margen actual es insuficiente para pautar. Reducir cuotas o aumentar PVP.".to_string(),
        )
    } else {
        let be = (Decimal::ONE / margen_pct_frac).round_dp(2);
        let mcpa = margen_contrib.round_dp(2);
        let target_margin = margen_pct_frac - Decimal::new(15, 2);
        let tr = if target_margin > Decimal::new(5, 2) {
            (Decimal::ONE / target_margin).round_dp(2)
        } else {
            (be * Decimal::new(15, 1)).round_dp(2)
        };
        (be, mcpa, tr, "Saludable para pauta publicitaria.".to_string())
    };

    Ok(BeRoasReport {
        modelo: nombre,
        pvp_ars: precio.round_dp(2),
        costo_fabricacion_ars: costo_fab.round_dp(2),
        costo_pasarela_ars: costo_pasarela.round_dp(2),
        costo_financiacion_ars: costo_financiacion.round_dp(2),
        costo_impositivo_ars: costo_impositivo.round_dp(2),
        costo_envio_ars: costo_envio_absorbido_ars.round_dp(2),
        margen_contribucion_ars: margen_contrib.round_dp(2),
        margen_contribucion_pct: (margen_pct_frac * Decimal::from(100)).round_dp(2),
        be_roas,
        max_cpa_ars: max_cpa,
        target_roas,
        evaluacion,
    })
}
