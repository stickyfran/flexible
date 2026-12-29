use anyhow::Result;
use rust_decimal::Decimal;
use serde::Serialize;
use sqlx::{MySqlPool, Row};
use std::collections::{BTreeMap, HashMap, HashSet};

#[derive(Debug, Serialize)]
pub struct StockEstadoRow {
    pub estado_produccion: String,
    pub cantidad: i64,
}

#[derive(Debug, Serialize)]
pub struct AuditCategory {
    pub titulo: String,
    pub total: i64,
    pub ids: Vec<i64>,
}

#[derive(Debug, Serialize)]
pub struct StockAuditReport {
    pub stock_sin_fecha: i64,
    pub vendido_sin_fecha: i64,
    pub categorias: Vec<AuditCategory>,
}

pub async fn stock_resumen(pool: &MySqlPool) -> Result<Vec<StockEstadoRow>> {
    let rows = sqlx::query(
        "SELECT estado_produccion, COUNT(*) AS cnt \
         FROM produccion_unidadfisica \
         WHERE is_deleted = 0 \
         GROUP BY estado_produccion \
         ORDER BY estado_produccion",
    )
    .fetch_all(pool)
    .await?;

    Ok(rows
        .into_iter()
        .map(|r| StockEstadoRow {
            estado_produccion: r.get("estado_produccion"),
            cantidad: r.get("cnt"),
        })
        .collect())
}

async fn count_and_ids(pool: &MySqlPool, from_where: &str, limit: i64) -> Result<(i64, Vec<i64>)> {
    let count_sql = format!("SELECT COUNT(DISTINCT u.id) {from_where}");
    let total: i64 = sqlx::query_scalar(&count_sql).fetch_one(pool).await?;

    let ids_sql = format!(
        "SELECT DISTINCT u.id {from_where} ORDER BY u.id ASC LIMIT ?"
    );
    let ids: Vec<i64> = sqlx::query_scalar(&ids_sql)
        .bind(limit)
        .fetch_all(pool)
        .await?;

    Ok((total, ids))
}

/// Replica exacta de `python manage.py reconciliar_stock --audit`
pub async fn stock_audit(pool: &MySqlPool, limit: i64) -> Result<StockAuditReport> {
    let stock_sin_fecha: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM produccion_unidadfisica \
         WHERE is_deleted = 0 AND estado_produccion = 'STOCK' AND fecha_stock IS NULL",
    )
    .fetch_one(pool)
    .await?;

    let vendido_sin_fecha: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM produccion_unidadfisica \
         WHERE is_deleted = 0 AND estado_produccion = 'VENDIDO' AND fecha_vendido IS NULL",
    )
    .fetch_one(pool)
    .await?;

    let specs: &[(&str, &str)] = &[
        (
            "STOCK con pedido soft-deleted (bug pedido_delete)",
            "FROM produccion_unidadfisica u \
             INNER JOIN ventas_pedido p ON u.pedido_id = p.id \
             WHERE u.is_deleted = 0 AND u.estado_produccion = 'STOCK' AND p.is_deleted = 1",
        ),
        (
            "STOCK con DetallePedido activo",
            "FROM produccion_unidadfisica u \
             INNER JOIN ventas_detallepedido dp ON dp.unidad_fisica_id = u.id AND dp.is_deleted = 0 \
             WHERE u.is_deleted = 0 AND u.estado_produccion = 'STOCK'",
        ),
        (
            "VENDIDO sin DetallePedido activo",
            "FROM produccion_unidadfisica u \
             LEFT JOIN ventas_detallepedido dp ON dp.unidad_fisica_id = u.id \
             WHERE u.is_deleted = 0 AND u.estado_produccion = 'VENDIDO' \
               AND (dp.id IS NULL OR dp.is_deleted = 1)",
        ),
        (
            "STOCK en depósito sin pedido asociado",
            "FROM produccion_unidadfisica u \
             WHERE u.is_deleted = 0 AND u.estado_produccion = 'STOCK' \
               AND u.deposito_id IS NOT NULL AND u.pedido_id IS NULL",
        ),
        (
            "Con pedido asociado pero estado STOCK",
            "FROM produccion_unidadfisica u \
             WHERE u.is_deleted = 0 AND u.estado_produccion = 'STOCK' AND u.pedido_id IS NOT NULL",
        ),
        (
            "STOCK con pedido pero depósito sospechoso",
            "FROM produccion_unidadfisica u \
             INNER JOIN produccion_deposito d ON u.deposito_id = d.id \
             LEFT JOIN ventas_pedido p ON u.pedido_id = p.id \
             LEFT JOIN ventas_cliente c ON p.cliente_id = c.id \
             WHERE u.is_deleted = 0 AND u.estado_produccion = 'STOCK' \
               AND u.pedido_id IS NOT NULL \
               AND LOWER(d.nombre) != 'pedidos' \
               AND (c.deposito_id IS NULL OR u.deposito_id != c.deposito_id)",
        ),
        (
            "DetallePedido activo pero estado != STOCK/VENDIDO",
            "FROM produccion_unidadfisica u \
             INNER JOIN ventas_detallepedido dp ON dp.unidad_fisica_id = u.id AND dp.is_deleted = 0 \
             WHERE u.is_deleted = 0 AND u.estado_produccion NOT IN ('STOCK', 'VENDIDO')",
        ),
        (
            "DetallePedido activo con Unidad sin modelo",
            "FROM produccion_unidadfisica u \
             INNER JOIN ventas_detallepedido dp ON dp.unidad_fisica_id = u.id AND dp.is_deleted = 0 \
             WHERE u.is_deleted = 0 AND u.modelo_id IS NULL",
        ),
    ];

    let mut categorias = Vec::with_capacity(specs.len());
    for (titulo, from_where) in specs {
        let (total, ids) = count_and_ids(pool, from_where, limit).await?;
        categorias.push(AuditCategory {
            titulo: (*titulo).to_string(),
            total,
            ids,
        });
    }

    Ok(StockAuditReport {
        stock_sin_fecha,
        vendido_sin_fecha,
        categorias,
    })
}

#[derive(Debug, Serialize)]
pub struct ValorBucket {
    pub clave: String,
    pub unidades: i64,
    pub valor_costo_ars: Decimal,
    pub valor_pvp_ars: Decimal,
}

#[derive(Debug, Serialize)]
pub struct StockValorizadoReport {
    pub total_unidades_no_vendidas: i64,
    pub valor_total_costo_ars: Decimal,
    pub valor_total_pvp_ars: Decimal,
    pub margen_potencial_ars: Decimal,
    pub por_estado: Vec<ValorBucket>,
    pub por_ubicacion: Vec<ValorBucket>,
}

fn estado_display(code: &str) -> &str {
    match code {
        "PENDIENTE" => "Pendiente",
        "CORTE" | "EN_CORTE" => "En Corte",
        "CORTE_LISTO" => "Corte Listo",
        "CONFECCION" | "EN_CONFECCION" => "En Confección",
        "STOCK" => "En Stock",
        "VENDIDO" => "Vendido",
        "PERSONALIZADA" => "Personalizada",
        "RESERVADO" => "Reservado",
        "FALLADO" => "Fallado / Descarte",
        other => other,
    }
}

pub async fn stock_valorizado(pool: &MySqlPool) -> Result<StockValorizadoReport> {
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
        let mid: i64 = r.get("modelo_id");
        let c: Decimal = r.get("costo_ins");
        costo_insumos_map.insert(mid, c);
    }

    let modelo_rows = sqlx::query(
        "SELECT m.id, m.precio_lista, \
                CASE WHEN m.taller_corte_id IS NOT NULL THEN COALESCE(m.costo_corte, tc.precio_estandar_corte, 0) ELSE 0 END AS c_corte, \
                CASE WHEN m.taller_confeccion_id IS NOT NULL THEN COALESCE(m.costo_confeccion, tconf.precio_estandar_confeccion, 0) ELSE 0 END AS c_conf \
         FROM produccion_modelo m \
         LEFT JOIN produccion_taller tc ON m.taller_corte_id = tc.id \
         LEFT JOIN produccion_taller tconf ON m.taller_confeccion_id = tconf.id",
    )
    .fetch_all(pool)
    .await?;

    let mut modelo_cost_pvp: HashMap<i64, (Decimal, Decimal)> = HashMap::new();
    for r in modelo_rows {
        let mid: i64 = r.get("id");
        let pvp: Decimal = r.get("precio_lista");
        let c_corte: Decimal = r.get("c_corte");
        let c_conf: Decimal = r.get("c_conf");
        let c_ins = costo_insumos_map.get(&mid).copied().unwrap_or(Decimal::ZERO);
        modelo_cost_pvp.insert(mid, (c_ins + c_corte + c_conf, pvp));
    }

    let local_id_rows: Vec<i64> = sqlx::query_scalar(
        "SELECT u.id FROM produccion_unidadfisica u \
         WHERE u.is_deleted = 0 AND u.estado_produccion = 'STOCK' \
           AND u.deposito_id IS NULL AND u.pedido_id IS NULL \
           AND NOT EXISTS (SELECT 1 FROM ventas_detallepedido dp WHERE dp.unidad_fisica_id = u.id AND dp.is_deleted = 0)",
    )
    .fetch_all(pool)
    .await?;
    let local_ids: HashSet<i64> = local_id_rows.into_iter().collect();

    let unidades = sqlx::query(
        "SELECT u.id, u.modelo_id, u.estado_produccion, u.costo_corte_real, u.costo_confeccion_real, \
                u.deposito_id, d.nombre AS deposito_nombre \
         FROM produccion_unidadfisica u \
         LEFT JOIN produccion_deposito d ON u.deposito_id = d.id \
         WHERE u.is_deleted = 0 AND u.estado_produccion != 'VENDIDO' AND u.es_arreglo = 0",
    )
    .fetch_all(pool)
    .await?;

    let mut total_unidades = 0i64;
    let mut total_costo = Decimal::ZERO;
    let mut total_pvp = Decimal::ZERO;
    let mut por_estado: BTreeMap<String, (i64, Decimal, Decimal)> = BTreeMap::new();
    let mut por_ubicacion: BTreeMap<String, (i64, Decimal, Decimal)> = BTreeMap::new();

    for u in unidades {
        total_unidades += 1;
        let uid: i64 = u.get("id");
        let modelo_id: Option<i64> = u.get("modelo_id");
        let estado_code: String = u.get("estado_produccion");
        let est = estado_display(&estado_code).to_string();

        let (costo_u, pvp_u) = match modelo_id.and_then(|id| modelo_cost_pvp.get(&id).copied()) {
            Some(pair) => pair,
            None => {
                let cr: Decimal = u.get("costo_corte_real");
                let cconf: Decimal = u.get("costo_confeccion_real");
                (cr + cconf, Decimal::ZERO)
            }
        };

        total_costo += costo_u;
        total_pvp += pvp_u;

        let e_entry = por_estado.entry(est.clone()).or_insert((0, Decimal::ZERO, Decimal::ZERO));
        e_entry.0 += 1;
        e_entry.1 += costo_u;
        e_entry.2 += pvp_u;

        let ubic = if local_ids.contains(&uid) {
            "Stock Local Vendible".to_string()
        } else if let Some(d_nombre) = u.get::<Option<String>, _>("deposito_nombre") {
            format!("Depósito: {d_nombre}")
        } else {
            format!("Producción / En curso ({est})")
        };

        let u_entry = por_ubicacion.entry(ubic).or_insert((0, Decimal::ZERO, Decimal::ZERO));
        u_entry.0 += 1;
        u_entry.1 += costo_u;
        u_entry.2 += pvp_u;
    }

    let to_vec = |m: BTreeMap<String, (i64, Decimal, Decimal)>| -> Vec<ValorBucket> {
        let mut v: Vec<ValorBucket> = m
            .into_iter()
            .map(|(clave, (unidades, c, p))| ValorBucket {
                clave,
                unidades,
                valor_costo_ars: c.round_dp(2),
                valor_pvp_ars: p.round_dp(2),
            })
            .collect();
        v.sort_by(|a, b| b.valor_pvp_ars.cmp(&a.valor_pvp_ars));
        v
    };

    let vc = total_costo.round_dp(2);
    let vp = total_pvp.round_dp(2);

    Ok(StockValorizadoReport {
        total_unidades_no_vendidas: total_unidades,
        valor_total_costo_ars: vc,
        valor_total_pvp_ars: vp,
        margen_potencial_ars: (vp - vc).round_dp(2),
        por_estado: to_vec(por_estado),
        por_ubicacion: to_vec(por_ubicacion),
    })
}

#[derive(Debug, Serialize)]
pub struct AlertaQuiebreRow {
    pub modelo_id: i64,
    pub modelo: String,
    pub talle: String,
    pub color: String,
    pub categoria_precio: String,
    pub stock_disponible: i64,
    pub estado: String,
}

#[derive(Debug, Serialize)]
pub struct AlertasQuiebreReport {
    pub umbral_evaluado: i64,
    pub cantidad_alertas: usize,
    pub alertas_quiebre: Vec<AlertaQuiebreRow>,
}

pub async fn stock_alertas_quiebre(
    pool: &MySqlPool,
    umbral_minimo: i64,
) -> Result<AlertasQuiebreReport> {
    let rows = sqlx::query(
        "SELECT m.id AS modelo_id, m.nombre, m.talle, m.color, \
                COALESCE(NULLIF(m.categoria_precio, ''), '-') AS categoria_precio, \
                COUNT(u.id) AS en_stock \
         FROM produccion_modelo m \
         LEFT JOIN produccion_unidadfisica u ON u.modelo_id = m.id \
           AND u.is_deleted = 0 AND u.estado_produccion = 'STOCK' \
           AND u.deposito_id IS NULL AND u.pedido_id IS NULL \
           AND NOT EXISTS (SELECT 1 FROM ventas_detallepedido dp WHERE dp.unidad_fisica_id = u.id AND dp.is_deleted = 0) \
         WHERE m.is_deleted = 0 \
         GROUP BY m.id, m.nombre, m.talle, m.color, m.categoria_precio \
         HAVING COUNT(u.id) <= ? \
         ORDER BY en_stock ASC, m.nombre ASC, m.talle ASC, m.color ASC",
    )
    .bind(umbral_minimo)
    .fetch_all(pool)
    .await?;

    let mut alertas: Vec<AlertaQuiebreRow> = rows
        .into_iter()
        .map(|r| {
            let cant: i64 = r.get("en_stock");
            let estado = match cant {
                0 => "AGOTADO",
                1 => "CRÍTICO",
                _ => "BAJO",
            }
            .to_string();
            AlertaQuiebreRow {
                modelo_id: r.get("modelo_id"),
                modelo: r.get("nombre"),
                talle: r.get("talle"),
                color: r.get("color"),
                categoria_precio: r.get("categoria_precio"),
                stock_disponible: cant,
                estado,
            }
        })
        .collect();

    let cantidad_alertas = alertas.len();
    alertas.truncate(40);

    Ok(AlertasQuiebreReport {
        umbral_evaluado: umbral_minimo,
        cantidad_alertas,
        alertas_quiebre: alertas,
    })
}

#[derive(Debug, Serialize)]
pub struct ReconciliarApplyReport {
    pub dry_run: bool,
    pub fixed_stock_fecha: u64,
    pub fixed_vendido_fecha: u64,
}

/// Replica de `reconciliar_stock --apply` (actualización transaccional segura).
pub async fn stock_reconciliar_apply(
    pool: &MySqlPool,
    apply: bool,
) -> Result<ReconciliarApplyReport> {
    if !apply {
        let s: i64 = sqlx::query_scalar(
            "SELECT COUNT(*) FROM produccion_unidadfisica \
             WHERE is_deleted = 0 AND estado_produccion = 'STOCK' AND fecha_stock IS NULL",
        )
        .fetch_one(pool)
        .await?;
        let v: i64 = sqlx::query_scalar(
            "SELECT COUNT(*) FROM produccion_unidadfisica \
             WHERE is_deleted = 0 AND estado_produccion = 'VENDIDO' AND fecha_vendido IS NULL",
        )
        .fetch_one(pool)
        .await?;
        return Ok(ReconciliarApplyReport {
            dry_run: true,
            fixed_stock_fecha: s as u64,
            fixed_vendido_fecha: v as u64,
        });
    }

    let mut tx = pool.begin().await?;
    let r1 = sqlx::query(
        "UPDATE produccion_unidadfisica \
         SET fecha_stock = COALESCE(fecha_creacion, NOW()) \
         WHERE is_deleted = 0 AND estado_produccion = 'STOCK' AND fecha_stock IS NULL",
    )
    .execute(&mut *tx)
    .await?;

    let r2 = sqlx::query(
        "UPDATE produccion_unidadfisica \
         SET fecha_vendido = COALESCE(fecha_actualizacion, NOW()) \
         WHERE is_deleted = 0 AND estado_produccion = 'VENDIDO' AND fecha_vendido IS NULL",
    )
    .execute(&mut *tx)
    .await?;

    tx.commit().await?;

    Ok(ReconciliarApplyReport {
        dry_run: false,
        fixed_stock_fecha: r1.rows_affected(),
        fixed_vendido_fecha: r2.rows_affected(),
    })
}

#[derive(Debug, Clone, Serialize)]
pub struct UnidadInventarioRow {
    pub id: i64,
    pub modelo_id: Option<i64>,
    pub modelo_nombre: String,
    pub talle: String,
    pub color: String,
    pub estado_produccion: String,
    pub deposito_nombre: Option<String>,
    pub fecha_stock: Option<String>,
    pub es_personalizada: bool,
    pub es_arreglo: bool,
    pub pedido_id: Option<i64>,
    pub notas_medidas: String,
}

pub async fn stock_listar_unidades(
    pool: &MySqlPool,
    estado: Option<&str>,
    deposito_id: Option<i64>,
    q: Option<&str>,
    tipo: Option<&str>,
) -> Result<Vec<UnidadInventarioRow>> {
    let mut sql = String::from(
        "SELECT u.id, u.modelo_id, \
         COALESCE(m.nombre, NULLIF(CAST(u.notas_medidas AS CHAR), ''), IF(u.es_arreglo = 1, 'Arreglo', 'Personalizada')) AS modelo_nombre, \
         COALESCE(m.talle, '-') AS talle, \
         COALESCE(m.color, '-') AS color, \
         u.estado_produccion, d.nombre AS deposito_nombre, \
         DATE_FORMAT(u.fecha_stock, '%Y-%m-%d') AS fecha_stock, \
         COALESCE(u.es_personalizada, 0) AS es_personalizada, \
         COALESCE(u.es_arreglo, 0) AS es_arreglo, \
         u.pedido_id, \
         COALESCE(CAST(u.notas_medidas AS CHAR), '') AS notas_medidas \
         FROM produccion_unidadfisica u \
         LEFT JOIN produccion_modelo m ON m.id = u.modelo_id \
         LEFT JOIN produccion_deposito d ON d.id = u.deposito_id \
         WHERE u.is_deleted = 0",
    );
    let mut binds: Vec<String> = Vec::new();
    let est_clean = estado.map(str::trim).unwrap_or("");
    if !est_clean.is_empty() {
        sql.push_str(" AND u.estado_produccion = ?");
        binds.push(est_clean.to_string());
    }
    match tipo.map(str::trim).unwrap_or("") {
        "personalizada" => {
            sql.push_str(" AND u.es_arreglo = 0 AND (u.es_personalizada = 1 OR u.modelo_id IS NULL)");
            if est_clean.is_empty() {
                sql.push_str(" AND u.estado_produccion != 'VENDIDO'");
            }
        }
        "personalizada_todas" => {
            sql.push_str(" AND u.es_arreglo = 0 AND (u.es_personalizada = 1 OR u.modelo_id IS NULL)");
        }
        "arreglo" => {
            sql.push_str(" AND u.es_arreglo = 1");
        }
        "catalogo" => {
            sql.push_str(" AND u.modelo_id IS NOT NULL AND u.es_personalizada = 0 AND u.es_arreglo = 0");
        }
        _ => {}
    }
    if let Some(did) = deposito_id {
        sql.push_str(" AND u.deposito_id = ?");
        binds.push(did.to_string());
    }
    if let Some(term) = q.map(str::trim).filter(|s| !s.is_empty()) {
        sql.push_str(" AND (m.nombre LIKE ? OR m.color LIKE ? OR m.talle LIKE ? OR u.notas_medidas LIKE ? OR CAST(u.id AS CHAR) LIKE ?)");
        let pat = format!("%{term}%");
        binds.push(pat.clone());
        binds.push(pat.clone());
        binds.push(pat.clone());
        binds.push(pat.clone());
        binds.push(pat);
    }
    sql.push_str(" ORDER BY u.id DESC LIMIT 150");

    let mut query = sqlx::query(&sql);
    for b in &binds {
        query = query.bind(b);
    }
    let rows = query.fetch_all(pool).await?;
    Ok(rows
        .iter()
        .map(|r| UnidadInventarioRow {
            id: r.get("id"),
            modelo_id: r.get("modelo_id"),
            modelo_nombre: r.get("modelo_nombre"),
            talle: r.get("talle"),
            color: r.get("color"),
            estado_produccion: r.get("estado_produccion"),
            deposito_nombre: r.get("deposito_nombre"),
            fecha_stock: r.get("fecha_stock"),
            es_personalizada: r.get::<i8, _>("es_personalizada") != 0,
            es_arreglo: r.get::<i8, _>("es_arreglo") != 0,
            pedido_id: r.get("pedido_id"),
            notas_medidas: r.get("notas_medidas"),
        })
        .collect())
}

pub async fn stock_crear_lote_unidades(
    pool: &MySqlPool,
    modelo_id: i64,
    cantidad: u32,
    estado_inicial: &str,
    deposito_id: Option<i64>,
    notas: &str,
) -> Result<Vec<i64>> {
    let qty = cantidad.clamp(1, 200);
    let est = match estado_inicial.trim() {
        "PENDIENTE" | "CORTE" | "CORTE_LISTO" | "CONFECCION" | "STOCK" => estado_inicial.trim(),
        _ => "PENDIENTE",
    };
    let now = chrono::Utc::now().naive_utc();
    let fecha_corte = if matches!(est, "CORTE" | "CORTE_LISTO" | "CONFECCION" | "STOCK") {
        Some(now)
    } else {
        None
    };
    let fecha_conf = if matches!(est, "CONFECCION" | "STOCK") {
        Some(now)
    } else {
        None
    };
    let fecha_stock = if est == "STOCK" { Some(now) } else { None };

    let mut tx = pool.begin().await?;
    let mut ids = Vec::with_capacity(qty as usize);
    for _ in 0..qty {
        let res = sqlx::query(
            "INSERT INTO produccion_unidadfisica \
             (estado_produccion, costo_corte_real, costo_confeccion_real, es_personalizada, \
              notas_medidas, fecha_creacion, fecha_actualizacion, modelo_id, taller_confeccion_id, \
              taller_corte_id, deleted_at, deleted_by_id, is_deleted, fecha_confeccion, fecha_corte, \
              fecha_stock, fecha_vendido, fecha_pago_confeccion, fecha_pago_corte, pagado_confeccion, \
              pagado_corte, deposito_id, pedido_id, notas_produccion, es_arreglo) \
             VALUES (?, 0.00, 0.00, 0, '', ?, ?, ?, NULL, NULL, NULL, NULL, 0, ?, ?, ?, NULL, NULL, NULL, 0, 0, ?, NULL, ?, 0)",
        )
        .bind(est)
        .bind(now)
        .bind(now)
        .bind(modelo_id)
        .bind(fecha_conf)
        .bind(fecha_corte)
        .bind(fecha_stock)
        .bind(deposito_id)
        .bind(notas.trim())
        .execute(&mut *tx)
        .await?;
        ids.push(res.last_insert_id() as i64);
    }
    tx.commit().await?;
    Ok(ids)
}
