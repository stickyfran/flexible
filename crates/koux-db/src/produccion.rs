use anyhow::Result;
use chrono::NaiveDateTime;
use rust_decimal::Decimal;
use serde::Serialize;
use sqlx::{MySqlPool, Row};
use std::collections::HashMap;

#[derive(Debug, Serialize)]
pub struct TallerEstadoRow {
    pub taller_id: i64,
    pub taller: String,
    pub tipo: String,
    pub prendas_en_corte: i64,
    pub prendas_en_confeccion: i64,
    pub deuda_corte_ars: Decimal,
    pub deuda_confeccion_ars: Decimal,
    pub deuda_total_ars: Decimal,
    pub cant_remitos: i64,
}

#[derive(Debug, Serialize)]
pub struct EstadoTalleresReport {
    pub total_talleres: usize,
    pub talleres: Vec<TallerEstadoRow>,
}

pub async fn prod_estado_talleres(pool: &MySqlPool) -> Result<EstadoTalleresReport> {
    let talleres = sqlx::query(
        "SELECT id, nombre, tipo FROM produccion_taller WHERE is_deleted = 0 ORDER BY id ASC",
    )
    .fetch_all(pool)
    .await?;

    let mut out = Vec::with_capacity(talleres.len());
    for t in talleres {
        let tid: i64 = t.get("id");
        let nombre: String = t.get("nombre");
        let tipo: String = t.get("tipo");

        let en_corte: i64 = sqlx::query_scalar(
            "SELECT COUNT(*) FROM produccion_unidadfisica \
             WHERE taller_corte_id = ? AND estado_produccion = 'CORTE' AND is_deleted = 0",
        )
        .bind(tid)
        .fetch_one(pool)
        .await?;

        let en_confeccion: i64 = sqlx::query_scalar(
            "SELECT COUNT(*) FROM produccion_unidadfisica \
             WHERE taller_confeccion_id = ? AND estado_produccion = 'CONFECCION' AND is_deleted = 0",
        )
        .bind(tid)
        .fetch_one(pool)
        .await?;

        let deuda_corte: Decimal = sqlx::query_scalar(
            "SELECT COALESCE(SUM(costo_corte_real), 0) FROM produccion_unidadfisica \
             WHERE taller_corte_id = ? AND pagado_corte = 0 AND costo_corte_real > 0 AND is_deleted = 0",
        )
        .bind(tid)
        .fetch_one(pool)
        .await?;

        let deuda_conf: Decimal = sqlx::query_scalar(
            "SELECT COALESCE(SUM(costo_confeccion_real), 0) FROM produccion_unidadfisica \
             WHERE taller_confeccion_id = ? AND pagado_confeccion = 0 AND costo_confeccion_real > 0 AND is_deleted = 0",
        )
        .bind(tid)
        .fetch_one(pool)
        .await?;

        let cant_remitos: i64 = sqlx::query_scalar(
            "SELECT COUNT(*) FROM produccion_remitotaller WHERE taller_id = ?",
        )
        .bind(tid)
        .fetch_one(pool)
        .await?;

        out.push(TallerEstadoRow {
            taller_id: tid,
            taller: nombre,
            tipo,
            prendas_en_corte: en_corte,
            prendas_en_confeccion: en_confeccion,
            deuda_corte_ars: deuda_corte.round_dp(2),
            deuda_confeccion_ars: deuda_conf.round_dp(2),
            deuda_total_ars: (deuda_corte + deuda_conf).round_dp(2),
            cant_remitos,
        });
    }

    Ok(EstadoTalleresReport {
        total_talleres: out.len(),
        talleres: out,
    })
}

#[derive(Debug, Serialize)]
pub struct InsumoCriticoRow {
    pub insumo: String,
    pub stock_actual: Decimal,
    pub stock_minimo: Decimal,
    pub costo_unitario: Decimal,
    pub proveedor: String,
}

#[derive(Debug, Serialize)]
pub struct InsumosCriticosReport {
    pub total_insumos_criticos: usize,
    pub insumos_para_reponer: Vec<InsumoCriticoRow>,
}

pub async fn prod_insumos_criticos(pool: &MySqlPool) -> Result<InsumosCriticosReport> {
    let rows = sqlx::query(
        "SELECT i.nombre, i.stock_minimo, i.costo_unitario, \
                COALESCE(p.nombre, 'Sin proveedor') AS proveedor, \
                COALESCE(SUM(CASE WHEN m.tipo = 'ENTRADA' THEN m.cantidad WHEN m.tipo = 'SALIDA' THEN -m.cantidad ELSE 0 END), 0) AS stock_actual \
         FROM produccion_insumo i \
         LEFT JOIN produccion_proveedor p ON i.proveedor_id = p.id \
         LEFT JOIN produccion_movimientoinsumo m ON m.insumo_id = i.id \
         WHERE i.is_deleted = 0 AND i.stock_minimo > 0 \
         GROUP BY i.id, i.nombre, i.stock_minimo, i.costo_unitario, p.nombre \
         HAVING stock_actual <= i.stock_minimo \
         ORDER BY stock_actual ASC, i.id ASC",
    )
    .fetch_all(pool)
    .await?;

    let list: Vec<InsumoCriticoRow> = rows
        .into_iter()
        .map(|r| InsumoCriticoRow {
            insumo: r.get("nombre"),
            stock_actual: r.get("stock_actual"),
            stock_minimo: r.get("stock_minimo"),
            costo_unitario: r.get("costo_unitario"),
            proveedor: r.get("proveedor"),
        })
        .collect();

    Ok(InsumosCriticosReport {
        total_insumos_criticos: list.len(),
        insumos_para_reponer: list,
    })
}

#[derive(Debug, Serialize)]
pub struct PipelineEstadoCount {
    pub estado_produccion: String,
    pub total: i64,
}

#[derive(Debug, Serialize)]
pub struct PipelineResumenReport {
    pub total_en_pipeline: i64,
    pub por_estado: Vec<PipelineEstadoCount>,
}

pub async fn prod_pipeline_resumen(pool: &MySqlPool) -> Result<PipelineResumenReport> {
    let rows = sqlx::query(
        "SELECT estado_produccion, COUNT(*) AS total \
         FROM produccion_unidadfisica \
         WHERE is_deleted = 0 \
           AND estado_produccion IN ('PENDIENTE', 'CORTE', 'CORTE_LISTO', 'CONFECCION', 'PERSONALIZADA') \
         GROUP BY estado_produccion \
         ORDER BY estado_produccion ASC",
    )
    .fetch_all(pool)
    .await?;

    let mut total_en_pipeline = 0i64;
    let por_estado: Vec<PipelineEstadoCount> = rows
        .into_iter()
        .map(|r| {
            let t: i64 = r.get("total");
            total_en_pipeline += t;
            PipelineEstadoCount {
                estado_produccion: r.get("estado_produccion"),
                total: t,
            }
        })
        .collect();

    Ok(PipelineResumenReport {
        total_en_pipeline,
        por_estado,
    })
}

#[derive(Debug, Serialize)]
pub struct ProveedorCuentaCorrienteRow {
    pub proveedor_id: i64,
    pub nombre: String,
    pub moneda_cuenta: String,
    pub cantidad_compras: usize,
    pub total_comprado: Decimal,
    pub cantidad_pagos: usize,
    pub total_pagado: Decimal,
    pub saldo_pendiente: Decimal,
    pub ultima_compra: Option<String>,
    pub insumos_asociados: Vec<String>,
}

#[derive(Debug, Serialize)]
pub struct ProveedoresCuentaCorrienteReport {
    pub total_proveedores: usize,
    pub proveedores: Vec<ProveedorCuentaCorrienteRow>,
}

fn convert_amount(amount: Decimal, from: &str, to: &str, tc: Decimal) -> Decimal {
    if from == to {
        amount
    } else if from == "USD" && to == "ARS" {
        amount * tc
    } else if from == "ARS" && to == "USD" {
        if tc > Decimal::ZERO {
            amount / tc
        } else {
            amount
        }
    } else {
        amount
    }
}

pub async fn prod_proveedores_cuenta_corriente(
    pool: &MySqlPool,
    proveedor_nombre: Option<&str>,
) -> Result<ProveedoresCuentaCorrienteReport> {
    let filtro = proveedor_nombre
        .map(|s| s.trim().to_lowercase())
        .filter(|s| !s.is_empty());

    let prov_rows = sqlx::query(
        "SELECT id, nombre, moneda_cuenta FROM produccion_proveedor \
         WHERE is_deleted = 0 ORDER BY id ASC",
    )
    .fetch_all(pool)
    .await?;

    let compra_rows = sqlx::query(
        "SELECT id, proveedor_id, fecha, tipo_cambio FROM produccion_compraproveedor \
         ORDER BY fecha DESC, id DESC",
    )
    .fetch_all(pool)
    .await?;

    let detalle_rows = sqlx::query(
        "SELECT compra_id, cantidad, precio_unitario, moneda FROM produccion_detallecompra",
    )
    .fetch_all(pool)
    .await?;

    let pago_rows = sqlx::query(
        "SELECT proveedor_id, monto, moneda, tipo_cambio FROM produccion_pagoproveedor",
    )
    .fetch_all(pool)
    .await?;

    let insumo_rows = sqlx::query(
        "SELECT proveedor_id, nombre FROM produccion_insumo \
         WHERE is_deleted = 0 AND proveedor_id IS NOT NULL ORDER BY nombre ASC",
    )
    .fetch_all(pool)
    .await?;

    let mut detalles_by_compra: HashMap<i64, Vec<(Decimal, Decimal, String)>> = HashMap::new();
    for r in detalle_rows {
        let compra_id: i64 = r.get("compra_id");
        let cantidad: Decimal = r.get("cantidad");
        let precio: Decimal = r.get("precio_unitario");
        let moneda: String = r.get("moneda");
        detalles_by_compra
            .entry(compra_id)
            .or_default()
            .push((cantidad, precio, moneda));
    }

    let mut compras_by_prov: HashMap<i64, Vec<(NaiveDateTime, Option<Decimal>, i64)>> =
        HashMap::new();
    for r in compra_rows {
        let id: i64 = r.get("id");
        let pid: i64 = r.get("proveedor_id");
        let fecha: NaiveDateTime = r.get("fecha");
        let tc: Option<Decimal> = r.get("tipo_cambio");
        compras_by_prov.entry(pid).or_default().push((fecha, tc, id));
    }

    let mut pagos_by_prov: HashMap<i64, Vec<(Decimal, String, Option<Decimal>)>> = HashMap::new();
    for r in pago_rows {
        let pid: i64 = r.get("proveedor_id");
        let monto: Decimal = r.get("monto");
        let moneda: String = r.get("moneda");
        let tc: Option<Decimal> = r.get("tipo_cambio");
        pagos_by_prov
            .entry(pid)
            .or_default()
            .push((monto, moneda, tc));
    }

    let mut insumos_by_prov: HashMap<i64, Vec<String>> = HashMap::new();
    for r in insumo_rows {
        let pid: i64 = r.get("proveedor_id");
        let nombre: String = r.get("nombre");
        let entry = insumos_by_prov.entry(pid).or_default();
        if entry.len() < 15 {
            entry.push(nombre);
        }
    }

    let mut proveedores = Vec::new();
    for r in prov_rows {
        let pid: i64 = r.get("id");
        let nombre: String = r.get("nombre");
        if let Some(ref f) = filtro {
            if !nombre.to_lowercase().contains(f) {
                continue;
            }
        }
        let moneda_cuenta: String = r.get("moneda_cuenta");

        let compras = compras_by_prov.get(&pid).map(|v| v.as_slice()).unwrap_or(&[]);
        let mut total_comprado = Decimal::ZERO;
        for (_, tc_opt, cid) in compras {
            let tc = tc_opt.unwrap_or(Decimal::ONE);
            let mut c_total = Decimal::ZERO;
            if let Some(items) = detalles_by_compra.get(cid) {
                for (cant, precio, mon) in items {
                    let sub = *cant * *precio;
                    c_total += convert_amount(sub, mon, &moneda_cuenta, tc);
                }
            }
            total_comprado += c_total.round_dp(2);
        }

        let pagos = pagos_by_prov.get(&pid).map(|v| v.as_slice()).unwrap_or(&[]);
        let mut total_pagado = Decimal::ZERO;
        for (monto, mon, tc_opt) in pagos {
            let tc = tc_opt.unwrap_or(Decimal::ONE);
            let m = convert_amount(*monto, mon, &moneda_cuenta, tc).round_dp(2);
            total_pagado += m;
        }

        let saldo_pendiente = (total_comprado - total_pagado).round_dp(2);
        let ultima_compra = compras
            .first()
            .map(|(fecha, _, _)| fecha.format("%Y-%m-%d").to_string());
        let insumos_asociados = insumos_by_prov.remove(&pid).unwrap_or_default();

        proveedores.push(ProveedorCuentaCorrienteRow {
            proveedor_id: pid,
            nombre,
            moneda_cuenta,
            cantidad_compras: compras.len(),
            total_comprado: total_comprado.round_dp(2),
            cantidad_pagos: pagos.len(),
            total_pagado: total_pagado.round_dp(2),
            saldo_pendiente,
            ultima_compra,
            insumos_asociados,
        });
    }

    proveedores.sort_by(|a, b| b.saldo_pendiente.cmp(&a.saldo_pendiente));

    Ok(ProveedoresCuentaCorrienteReport {
        total_proveedores: proveedores.len(),
        proveedores,
    })
}

#[derive(Debug, Clone, Serialize)]
pub struct PrecioCategoriaRow {
    pub id: i64,
    pub letra: String,
    pub nombre: String,
    pub precio: Decimal,
    pub precio_ml_clasica: Option<Decimal>,
    pub precio_ml_premium: Option<Decimal>,
    pub precio_web: Option<Decimal>,
    pub actualizado_en: String,
}

pub async fn prod_listar_categorias_precio(pool: &MySqlPool) -> Result<Vec<PrecioCategoriaRow>> {
    let rows = sqlx::query(
        "SELECT id, letra, nombre, precio, precio_ml_clasica, precio_ml_premium, precio_web, \
         DATE_FORMAT(actualizado_en, '%Y-%m-%d %H:%i') AS actualizado_en \
         FROM produccion_preciocategoria ORDER BY letra ASC",
    )
    .fetch_all(pool)
    .await?;
    Ok(rows
        .iter()
        .map(|r| PrecioCategoriaRow {
            id: r.get("id"),
            letra: r.get("letra"),
            nombre: r.get("nombre"),
            precio: r.get("precio"),
            precio_ml_clasica: r.get("precio_ml_clasica"),
            precio_ml_premium: r.get("precio_ml_premium"),
            precio_web: r.get("precio_web"),
            actualizado_en: r.get("actualizado_en"),
        })
        .collect())
}

pub async fn prod_actualizar_categoria_precio(
    pool: &MySqlPool,
    id: i64,
    precio: Decimal,
    precio_ml_clasica: Option<Decimal>,
    precio_ml_premium: Option<Decimal>,
    precio_web: Option<Decimal>,
) -> Result<()> {
    sqlx::query(
        "UPDATE produccion_preciocategoria \
         SET precio = ?, precio_ml_clasica = ?, precio_ml_premium = ?, precio_web = ?, actualizado_en = NOW(6) \
         WHERE id = ?",
    )
    .bind(precio)
    .bind(precio_ml_clasica)
    .bind(precio_ml_premium)
    .bind(precio_web)
    .bind(id)
    .execute(pool)
    .await?;
    Ok(())
}

pub async fn prod_actualizar_precios_masivo(
    pool: &MySqlPool,
    categoria_precio: Option<&str>,
    porcentaje_aumento: Decimal,
) -> Result<u64> {
    let factor = Decimal::ONE + (porcentaje_aumento / Decimal::from(100));
    let mut tx = pool.begin().await?;
    let res = if let Some(cat) = categoria_precio.map(str::trim).filter(|s| !s.is_empty()) {
        sqlx::query(
            "UPDATE produccion_modelo \
             SET precio_lista = ROUND(precio_lista * ?, 2), ultimo_ajuste_precio_en = NOW(6) \
             WHERE is_deleted = 0 AND categoria_precio = ?",
        )
        .bind(factor)
        .bind(cat)
        .execute(&mut *tx)
        .await?
    } else {
        sqlx::query(
            "UPDATE produccion_modelo \
             SET precio_lista = ROUND(precio_lista * ?, 2), ultimo_ajuste_precio_en = NOW(6) \
             WHERE is_deleted = 0",
        )
        .bind(factor)
        .execute(&mut *tx)
        .await?
    };
    tx.commit().await?;
    Ok(res.rows_affected())
}

#[derive(Debug, Clone, Serialize)]
pub struct TipoCambioRow {
    pub id: i64,
    pub fecha: String,
    pub dolar_oficial: Decimal,
    pub dolar_blue: Option<Decimal>,
    pub ipc_mensual: Option<Decimal>,
    pub notas: String,
}

pub async fn prod_listar_tipos_cambio(pool: &MySqlPool, limit: i64) -> Result<Vec<TipoCambioRow>> {
    let rows = sqlx::query(
        "SELECT id, DATE_FORMAT(fecha, '%Y-%m-%d') AS fecha, dolar_oficial, dolar_blue, \
         ipc_mensual, CAST(notas AS CHAR) AS notas \
         FROM produccion_tipocambio ORDER BY fecha DESC, id DESC LIMIT ?",
    )
    .bind(limit)
    .fetch_all(pool)
    .await?;
    Ok(rows
        .iter()
        .map(|r| TipoCambioRow {
            id: r.get("id"),
            fecha: r.get("fecha"),
            dolar_oficial: r.get("dolar_oficial"),
            dolar_blue: r.get("dolar_blue"),
            ipc_mensual: r.get("ipc_mensual"),
            notas: r.get("notas"),
        })
        .collect())
}

pub async fn prod_crear_tipo_cambio(
    pool: &MySqlPool,
    fecha: &str,
    dolar_oficial: Decimal,
    dolar_blue: Option<Decimal>,
    ipc_mensual: Option<Decimal>,
    notas: &str,
) -> Result<i64> {
    let res = sqlx::query(
        "INSERT INTO produccion_tipocambio \
         (fecha, dolar_oficial, dolar_blue, ipc_mensual, ipc_acumulado, notas, created_at) \
         VALUES (?, ?, ?, ?, NULL, ?, NOW(6))",
    )
    .bind(fecha.trim())
    .bind(dolar_oficial)
    .bind(dolar_blue)
    .bind(ipc_mensual)
    .bind(notas.trim())
    .execute(pool)
    .await?;
    Ok(res.last_insert_id() as i64)
}


#[derive(Debug, Clone, Serialize)]
pub struct ModeloFichaDetail {
    pub id: i64,
    pub nombre: String,
    pub talle: String,
    pub color: String,
    pub genero: String,
    pub categoria_precio: String,
    pub precio_lista: Decimal,
    pub woocommerce_sku: String,
    pub imagen: String,
    pub stock_disponible: i64,
}

pub async fn prod_get_modelo_ficha(
    pool: &MySqlPool,
    modelo_id: i64,
) -> Result<Option<ModeloFichaDetail>> {
    let row = sqlx::query(
        "SELECT m.id, m.nombre, m.talle, m.color, m.genero, \
         COALESCE(m.categoria_precio, '') AS categoria_precio, m.precio_lista, \
         m.woocommerce_sku, COALESCE(m.imagen, '') AS imagen, \
         (SELECT COUNT(*) FROM produccion_unidadfisica u WHERE u.modelo_id = m.id AND u.estado_produccion = 'STOCK' AND u.is_deleted = 0) AS stock_disponible \
         FROM produccion_modelo m WHERE m.id = ? AND m.is_deleted = 0 LIMIT 1",
    )
    .bind(modelo_id)
    .fetch_optional(pool)
    .await?;
    Ok(row.map(|r| ModeloFichaDetail {
        id: r.get("id"),
        nombre: r.get("nombre"),
        talle: r.get("talle"),
        color: r.get("color"),
        genero: r.get("genero"),
        categoria_precio: r.get("categoria_precio"),
        precio_lista: r.get("precio_lista"),
        woocommerce_sku: r.get("woocommerce_sku"),
        imagen: r.get("imagen"),
        stock_disponible: r.get("stock_disponible"),
    }))
}

pub async fn prod_crear_taller(
    pool: &MySqlPool,
    nombre: &str,
    tipo: &str,
    contacto: &str,
    direccion: &str,
    precio_corte: Decimal,
    precio_confeccion: Decimal,
) -> Result<i64> {
    let t = match tipo.trim() {
        "CORTE" | "CONFECCION" | "AMBOS" => tipo.trim(),
        _ => "CONFECCION",
    };
    let res = sqlx::query(
        "INSERT INTO produccion_taller \
         (nombre, tipo, contacto, direccion, deleted_at, deleted_by_id, is_deleted, \
          precio_estandar_confeccion, precio_estandar_corte) \
         VALUES (?, ?, ?, ?, NULL, NULL, 0, ?, ?)",
    )
    .bind(nombre.trim())
    .bind(t)
    .bind(contacto.trim())
    .bind(direccion.trim())
    .bind(precio_confeccion)
    .bind(precio_corte)
    .execute(pool)
    .await?;
    Ok(res.last_insert_id() as i64)
}


pub async fn prod_asignar_unidad_taller(
    pool: &MySqlPool,
    unidad_id: i64,
    taller_id: i64,
    tipo: &str,
) -> Result<()> {
    let now = chrono::Utc::now().naive_utc();
    if tipo == "CORTE" {
        sqlx::query(
            "UPDATE produccion_unidadfisica \
             SET taller_corte_id = ?, estado_produccion = 'CORTE', fecha_corte = COALESCE(fecha_corte, ?), fecha_actualizacion = ? \
             WHERE id = ? AND is_deleted = 0",
        )
        .bind(taller_id)
        .bind(now)
        .bind(now)
        .bind(unidad_id)
        .execute(pool)
        .await?;
    } else {
        sqlx::query(
            "UPDATE produccion_unidadfisica \
             SET taller_confeccion_id = ?, estado_produccion = 'CONFECCION', fecha_confeccion = COALESCE(fecha_confeccion, ?), fecha_actualizacion = ? \
             WHERE id = ? AND is_deleted = 0",
        )
        .bind(taller_id)
        .bind(now)
        .bind(now)
        .bind(unidad_id)
        .execute(pool)
        .await?;
    }
    Ok(())
}

#[derive(Debug, Clone, Serialize)]
pub struct RemitoTallerRow {
    pub id: i64,
    pub fecha: String,
    pub tipo: String,
    pub taller_id: i64,
    pub taller_nombre: String,
    pub notas: String,
    pub es_automatico: bool,
}

pub async fn prod_listar_remitos_taller(
    pool: &MySqlPool,
    limit: i64,
) -> Result<Vec<RemitoTallerRow>> {
    let rows = sqlx::query(
        "SELECT r.id, DATE_FORMAT(r.fecha, '%Y-%m-%d %H:%i') AS fecha, r.tipo, \
         r.taller_id, t.nombre AS taller_nombre, CAST(r.notas AS CHAR) AS notas, r.es_automatico \
         FROM produccion_remitotaller r \
         JOIN produccion_taller t ON t.id = r.taller_id \
         ORDER BY r.id DESC LIMIT ?",
    )
    .bind(limit)
    .fetch_all(pool)
    .await?;
    Ok(rows
        .iter()
        .map(|r| RemitoTallerRow {
            id: r.get("id"),
            fecha: r.get("fecha"),
            tipo: r.get("tipo"),
            taller_id: r.get("taller_id"),
            taller_nombre: r.get("taller_nombre"),
            notas: r.get("notas"),
            es_automatico: r.get("es_automatico"),
        })
        .collect())
}

pub async fn prod_generar_remito_taller(
    pool: &MySqlPool,
    taller_id: i64,
    tipo: &str,
    notas: &str,
    user_id: Option<i32>,
) -> Result<i64> {
    let now = chrono::Utc::now().naive_utc();
    let today = chrono::Local::now().date_naive();
    let t = if tipo == "CORTE" { "CORTE" } else { "CONFECCION" };
    let res = sqlx::query(
        "INSERT INTO produccion_remitotaller \
         (fecha, tipo, notas, registrado_por_id, taller_id, es_automatico, fecha_cierre) \
         VALUES (?, ?, ?, ?, ?, 0, ?)",
    )
    .bind(now)
    .bind(t)
    .bind(notas.trim())
    .bind(user_id)
    .bind(taller_id)
    .bind(today)
    .execute(pool)
    .await?;
    Ok(res.last_insert_id() as i64)
}

pub async fn prod_registrar_pago_proveedor(
    pool: &MySqlPool,
    proveedor_id: i64,
    monto: Decimal,
    moneda: &str,
    notas: &str,
    user_id: Option<i32>,
) -> Result<i64> {
    let now = chrono::Utc::now().naive_utc();
    let mon = if moneda.trim().eq_ignore_ascii_case("USD") { "USD" } else { "ARS" };
    let res = sqlx::query(
        "INSERT INTO produccion_pagoproveedor \
         (monto, fecha, notas, metodo_pago_id, proveedor_id, registrado_por_id, compra_id, moneda, tipo_cambio) \
         VALUES (?, ?, ?, NULL, ?, ?, NULL, ?, NULL)",
    )
    .bind(monto)
    .bind(now)
    .bind(notas.trim())
    .bind(proveedor_id)
    .bind(user_id)
    .bind(mon)
    .execute(pool)
    .await?;
    Ok(res.last_insert_id() as i64)
}

#[derive(Debug, Clone, Serialize)]
pub struct CostoFijoRow {
    pub id: i64,
    pub empresa: String,
    pub servicio: String,
    pub monto: Decimal,
    pub moneda: String,
    pub periodicidad: String,
    pub activo: bool,
    pub notas: String,
}

pub async fn prod_listar_costos_fijos(pool: &MySqlPool) -> Result<Vec<CostoFijoRow>> {
    let rows = sqlx::query(
        "SELECT id, empresa, servicio, monto, moneda, periodicidad, activo, CAST(notas AS CHAR) AS notas \
         FROM produccion_costofijo WHERE is_deleted = 0 ORDER BY activo DESC, id DESC LIMIT 200",
    )
    .fetch_all(pool)
    .await?;
    Ok(rows
        .iter()
        .map(|r| CostoFijoRow {
            id: r.get("id"),
            empresa: r.get("empresa"),
            servicio: r.get("servicio"),
            monto: r.get("monto"),
            moneda: r.get("moneda"),
            periodicidad: r.get("periodicidad"),
            activo: r.get("activo"),
            notas: r.get("notas"),
        })
        .collect())
}

pub async fn prod_crear_costo_fijo(
    pool: &MySqlPool,
    empresa: &str,
    servicio: &str,
    monto: Decimal,
    moneda: &str,
    periodicidad: &str,
    notas: &str,
) -> Result<i64> {
    let now = chrono::Utc::now().naive_utc();
    let mon = if moneda.trim().eq_ignore_ascii_case("USD") { "USD" } else { "ARS" };
    let per = match periodicidad.trim() {
        "MENSUAL" | "BIMESTRAL" | "ANUAL" | "UNICO" => periodicidad.trim(),
        _ => "MENSUAL",
    };
    let res = sqlx::query(
        "INSERT INTO produccion_costofijo \
         (is_deleted, deleted_at, empresa, servicio, monto, moneda, periodicidad, fecha_inicio, fecha_fin, \
          activo, factura, fecha_factura, ai_procesado, ai_resultado_json, ultima_actualizacion_ia, notas, \
          fecha_creacion, fecha_actualizacion, deleted_by_id) \
         VALUES (0, NULL, ?, ?, ?, ?, ?, NULL, NULL, 1, NULL, NULL, 0, '{}', NULL, ?, ?, ?, NULL)",
    )
    .bind(empresa.trim())
    .bind(servicio.trim())
    .bind(monto)
    .bind(mon)
    .bind(per)
    .bind(notas.trim())
    .bind(now)
    .bind(now)
    .execute(pool)
    .await?;
    Ok(res.last_insert_id() as i64)
}

pub async fn prod_toggle_costo_fijo(pool: &MySqlPool, id: i64) -> Result<bool> {
    let cur: bool = sqlx::query_scalar(
        "SELECT activo FROM produccion_costofijo WHERE id = ? AND is_deleted = 0",
    )
    .bind(id)
    .fetch_one(pool)
    .await?;
    let next = !cur;
    sqlx::query("UPDATE produccion_costofijo SET activo = ?, fecha_actualizacion = NOW(6) WHERE id = ?")
        .bind(next)
        .bind(id)
        .execute(pool)
        .await?;
    Ok(next)
}

#[derive(Debug, Clone, Serialize)]
pub struct IntegracionesConfigView {
    pub ml_sync_canal: String,
    pub ml_sync_metodo_pago: String,
    pub correo_sync_enabled: bool,
    pub correo_sync_interval_minutes: u16,
    pub woo_push_url: String,
    pub correo_remitente_cp: String,
}

pub async fn prod_get_integraciones(pool: &MySqlPool) -> Result<IntegracionesConfigView> {
    let row = sqlx::query(
        "SELECT COALESCE(ml_sync_canal, '') AS ml_sync_canal, \
         COALESCE(ml_sync_metodo_pago, '') AS ml_sync_metodo_pago, \
         correo_sync_enabled, correo_sync_interval_minutes, \
         COALESCE(woo_push_url, '') AS woo_push_url, \
         COALESCE(correo_remitente_cp, '') AS correo_remitente_cp \
         FROM produccion_configuracionintegraciones LIMIT 1",
    )
    .fetch_optional(pool)
    .await?;
    Ok(match row {
        Some(r) => IntegracionesConfigView {
            ml_sync_canal: r.get("ml_sync_canal"),
            ml_sync_metodo_pago: r.get("ml_sync_metodo_pago"),
            correo_sync_enabled: r.get("correo_sync_enabled"),
            correo_sync_interval_minutes: r.get("correo_sync_interval_minutes"),
            woo_push_url: r.get("woo_push_url"),
            correo_remitente_cp: r.get("correo_remitente_cp"),
        },
        None => IntegracionesConfigView {
            ml_sync_canal: String::new(),
            ml_sync_metodo_pago: String::new(),
            correo_sync_enabled: false,
            correo_sync_interval_minutes: 60,
            woo_push_url: String::new(),
            correo_remitente_cp: String::new(),
        },
    })
}

pub async fn prod_actualizar_integraciones_flags(
    pool: &MySqlPool,
    _ml_sync_enabled: bool,
    _ml_sync_interval_minutes: u16,
    correo_sync_enabled: bool,
    correo_sync_interval_minutes: u16,
) -> Result<()> {
    sqlx::query(
        "UPDATE produccion_configuracionintegraciones \
         SET correo_sync_enabled = ?, correo_sync_interval_minutes = ? \
         LIMIT 1",
    )
    .bind(correo_sync_enabled)
    .bind(correo_sync_interval_minutes.max(1))
    .execute(pool)
    .await?;
    Ok(())
}

#[derive(Debug, Serialize)]
pub struct RemitoDiarioCandidato {
    pub taller_id: i64,
    pub taller: String,
    pub tipo: String,
    pub carga: i64,
}

#[derive(Debug, Serialize)]
pub struct RemitosDiariosReport {
    pub dry_run: bool,
    pub candidatos: usize,
    pub creados: usize,
    pub detalle: Vec<RemitoDiarioCandidato>,
}

pub async fn prod_generar_remitos_diarios(pool: &MySqlPool, apply: bool) -> Result<RemitosDiariosReport> {
    let rows = sqlx::query(
        "SELECT t.id AS taller_id, t.nombre, t.tipo, \
                (SELECT COUNT(*) FROM produccion_unidadfisica u \
                 WHERE (u.taller_corte_id = t.id OR u.taller_confeccion_id = t.id) \
                   AND u.estado_produccion IN ('CORTE', 'CONFECCION') AND u.is_deleted = 0) AS carga \
         FROM produccion_taller t WHERE t.is_deleted = 0 ORDER BY t.id ASC",
    )
    .fetch_all(pool)
    .await?;
    let mut detalle = Vec::new();
    let mut creados = 0usize;
    for r in &rows {
        let tid: i64 = r.get("taller_id");
        let carga: i64 = r.get("carga");
        if carga <= 0 {
            continue;
        }
        let tipo_str: String = r.get("tipo");
        let tipo_rem = if tipo_str == "CORTE" { "CORTE" } else { "CONFECCION" };
        let ya_hoy: i64 = sqlx::query_scalar(
            "SELECT COUNT(*) FROM produccion_remitotaller WHERE taller_id = ? AND DATE(fecha) = CURDATE()",
        )
        .bind(tid)
        .fetch_one(pool)
        .await?;
        if ya_hoy == 0 {
            if apply {
                let _ = prod_generar_remito_taller(pool, tid, tipo_rem, "Remito diario automático", None).await?;
                creados += 1;
            }
            detalle.push(RemitoDiarioCandidato {
                taller_id: tid,
                taller: r.get("nombre"),
                tipo: tipo_rem.to_string(),
                carga,
            });
        }
    }
    Ok(RemitosDiariosReport {
        dry_run: !apply,
        candidatos: detalle.len(),
        creados,
        detalle,
    })
}
