use anyhow::Result;
use chrono::{Duration, Local, NaiveDate};
use koux_core::fiscal::{
    calcular_prorrateo_iibb, generar_sifere, JurisdiccionInput, ProrrateoResumen, SifereRetencionRow,
};
use koux_core::libro_iva::{
    generar_libro_iva_compras, generar_libro_iva_ventas, ComprobanteCompraRow,
    ComprobanteVentaRow, LibroIvaComprasTxt, LibroIvaPreview, LibroIvaPreviewStats,
    LibroIvaVentasTxt,
};
use koux_core::vencimientos::{calcular_vencimientos, VencimientoConfig, VencimientoItem};
use rust_decimal::Decimal;
use serde::{Deserialize, Serialize};
use sqlx::{MySqlPool, Row};

fn parse_periodo(periodo: &str) -> Result<(i32, u32)> {
    let parts: Vec<&str> = periodo.split('-').collect();
    anyhow::ensure!(parts.len() == 2, "Periodo inválido, esperado YYYY-MM");
    Ok((parts[0].parse()?, parts[1].parse()?))
}

pub async fn get_prorrateo_iibb(pool: &MySqlPool, periodo: &str) -> Result<ProrrateoResumen> {
    let (anio, mes) = parse_periodo(periodo)?;

    let nro_inscripcion_cm: String = sqlx::query_scalar(
        "SELECT nro_inscripcion_cm FROM fiscal_configuracionfiscal LIMIT 1",
    )
    .fetch_optional(pool)
    .await?
    .unwrap_or_default();

    let juris_rows = sqlx::query(
        "SELECT id, codigo, nombre, alicuota_iibb \
         FROM fiscal_jurisdiccion \
         WHERE activa = 1 \
         ORDER BY id",
    )
    .fetch_all(pool)
    .await?;

    let mut inputs = Vec::with_capacity(juris_rows.len());
    for jr in juris_rows {
        let j_id: i64 = jr.get("id");
        let codigo: u16 = jr.get("codigo");
        let nombre: String = jr.get("nombre");
        let alicuota_iibb: Decimal = jr.get("alicuota_iibb");

        let ingresos: Decimal = sqlx::query_scalar(
            "SELECT COALESCE(SUM(total), 0) FROM fiscal_comprobanteventa \
             WHERE YEAR(fecha_emision) = ? AND MONTH(fecha_emision) = ? \
               AND resultado = 'A' AND anulado = 0 AND jurisdiccion_id = ?",
        )
        .bind(anio)
        .bind(mes)
        .bind(j_id)
        .fetch_one(pool)
        .await?;

        let pagos_cuenta: Decimal = sqlx::query_scalar(
            "SELECT COALESCE(SUM(monto), 0) FROM fiscal_retencionsufrida \
             WHERE tipo_impuesto = 'IIBB' AND YEAR(fecha) = ? AND MONTH(fecha) = ? \
               AND jurisdiccion_id = ?",
        )
        .bind(anio)
        .bind(mes)
        .bind(j_id)
        .fetch_one(pool)
        .await?;

        inputs.push(JurisdiccionInput {
            id: j_id,
            codigo,
            nombre,
            alicuota_iibb,
            ingresos,
            pagos_cuenta,
        });
    }

    let sin_jurisdiccion: Decimal = sqlx::query_scalar(
        "SELECT COALESCE(SUM(total), 0) FROM fiscal_comprobanteventa \
         WHERE YEAR(fecha_emision) = ? AND MONTH(fecha_emision) = ? \
           AND resultado = 'A' AND anulado = 0 AND jurisdiccion_id IS NULL",
    )
    .bind(anio)
    .bind(mes)
    .fetch_one(pool)
    .await?;

    Ok(calcular_prorrateo_iibb(
        periodo,
        &inputs,
        sin_jurisdiccion,
        nro_inscripcion_cm,
    ))
}

pub async fn get_sifere_export(pool: &MySqlPool, periodo: &str) -> Result<String> {
    let (anio, mes) = parse_periodo(periodo)?;

    let rows = sqlx::query(
        "SELECT r.cuit_agente, r.fecha, r.comprobante_nro, r.monto, r.tipo_operacion, j.codigo AS juris_codigo \
         FROM fiscal_retencionsufrida r \
         LEFT JOIN fiscal_jurisdiccion j ON r.jurisdiccion_id = j.id \
         WHERE r.tipo_impuesto = 'IIBB' AND YEAR(r.fecha) = ? AND MONTH(r.fecha) = ? \
         ORDER BY r.fecha ASC",
    )
    .bind(anio)
    .bind(mes)
    .fetch_all(pool)
    .await?;

    let mapped: Vec<SifereRetencionRow> = rows
        .into_iter()
        .map(|r| {
            let fecha: NaiveDate = r.get("fecha");
            SifereRetencionRow {
                cuit_agente: r.get("cuit_agente"),
                fecha_ddmmyyyy: fecha.format("%d/%m/%Y").to_string(),
                comprobante_nro: r.get("comprobante_nro"),
                monto: r.get("monto"),
                codigo_jurisdiccion: r.get("juris_codigo"),
                tipo_operacion: r.get("tipo_operacion"),
            }
        })
        .collect();

    Ok(generar_sifere(&mapped))
}

pub async fn get_libro_iva_ventas(pool: &MySqlPool, periodo: &str) -> Result<LibroIvaVentasTxt> {
    let (anio, mes) = parse_periodo(periodo)?;

    let rows = sqlx::query(
        "SELECT fecha_emision, fecha_vto_pago, tipo, punto_venta, numero, \
                tipo_doc_receptor, nro_doc_receptor, razon_social_receptor, \
                neto_gravado, neto_no_gravado, exento, \
                iva_27, iva_21, iva_105, iva_5, iva_25, \
                percepciones_iva, percepciones_iibb, percepciones_municipales, imp_internos, total \
         FROM fiscal_comprobanteventa \
         WHERE YEAR(fecha_emision) = ? AND MONTH(fecha_emision) = ? AND resultado = 'A' \
         ORDER BY fecha_emision ASC, tipo ASC, numero ASC",
    )
    .bind(anio)
    .bind(mes)
    .fetch_all(pool)
    .await?;

    let mapped: Vec<ComprobanteVentaRow> = rows
        .into_iter()
        .map(|r| ComprobanteVentaRow {
            fecha_emision: r.get("fecha_emision"),
            fecha_vto_pago: r.get("fecha_vto_pago"),
            tipo: r.get("tipo"),
            punto_venta: r.get("punto_venta"),
            numero: r.get("numero"),
            tipo_doc_receptor: r.get("tipo_doc_receptor"),
            nro_doc_receptor: r.get("nro_doc_receptor"),
            razon_social_receptor: r.get("razon_social_receptor"),
            neto_gravado: r.get("neto_gravado"),
            neto_no_gravado: r.get("neto_no_gravado"),
            exento: r.get("exento"),
            iva_27: r.get("iva_27"),
            iva_21: r.get("iva_21"),
            iva_105: r.get("iva_105"),
            iva_5: r.get("iva_5"),
            iva_25: r.get("iva_25"),
            percepciones_iva: r.get("percepciones_iva"),
            percepciones_iibb: r.get("percepciones_iibb"),
            percepciones_municipales: r.get("percepciones_municipales"),
            imp_internos: r.get("imp_internos"),
            total: r.get("total"),
        })
        .collect();

    Ok(generar_libro_iva_ventas(&mapped))
}

pub async fn get_libro_iva_compras(pool: &MySqlPool, periodo: &str) -> Result<LibroIvaComprasTxt> {
    let (anio, mes) = parse_periodo(periodo)?;

    let rows = sqlx::query(
        "SELECT fecha_emision, tipo, punto_venta, numero, \
                cuit_emisor, razon_social_emisor, \
                neto_gravado, neto_no_gravado, exento, \
                iva_27, iva_21, iva_105, iva_5, iva_25, \
                percepciones_iva, percepciones_iibb, total, credito_fiscal_computable \
         FROM fiscal_comprobantecompra \
         WHERE YEAR(fecha_contable) = ? AND MONTH(fecha_contable) = ? \
         ORDER BY fecha_emision ASC, tipo ASC, numero ASC",
    )
    .bind(anio)
    .bind(mes)
    .fetch_all(pool)
    .await?;

    let mapped: Vec<ComprobanteCompraRow> = rows
        .into_iter()
        .map(|r| ComprobanteCompraRow {
            fecha_emision: r.get("fecha_emision"),
            tipo: r.get("tipo"),
            punto_venta: r.get("punto_venta"),
            numero: r.get("numero"),
            cuit_emisor: r.get("cuit_emisor"),
            razon_social_emisor: r.get("razon_social_emisor"),
            neto_gravado: r.get("neto_gravado"),
            neto_no_gravado: r.get("neto_no_gravado"),
            exento: r.get("exento"),
            iva_27: r.get("iva_27"),
            iva_21: r.get("iva_21"),
            iva_105: r.get("iva_105"),
            iva_5: r.get("iva_5"),
            iva_25: r.get("iva_25"),
            percepciones_iva: r.get("percepciones_iva"),
            percepciones_iibb: r.get("percepciones_iibb"),
            total: r.get("total"),
            credito_fiscal_computable: r.get("credito_fiscal_computable"),
        })
        .collect();

    Ok(generar_libro_iva_compras(&mapped))
}

pub async fn get_libro_iva_preview(pool: &MySqlPool, periodo: &str) -> Result<LibroIvaPreview> {
    let (anio, mes) = parse_periodo(periodo)?;

    let v = sqlx::query(
        "SELECT COUNT(*) AS cantidad, SUM(total) AS total, \
                SUM(iva_21) AS total_iva_21, SUM(iva_105) AS total_iva_105, \
                SUM(iva_27) AS total_iva_27, SUM(neto_gravado) AS total_neto \
         FROM fiscal_comprobanteventa \
         WHERE YEAR(fecha_emision) = ? AND MONTH(fecha_emision) = ? AND resultado = 'A'",
    )
    .bind(anio)
    .bind(mes)
    .fetch_one(pool)
    .await?;

    let c = sqlx::query(
        "SELECT COUNT(*) AS cantidad, SUM(total) AS total, \
                SUM(iva_21) AS total_iva_21, SUM(iva_105) AS total_iva_105, \
                SUM(iva_27) AS total_iva_27, SUM(neto_gravado) AS total_neto \
         FROM fiscal_comprobantecompra \
         WHERE YEAR(fecha_contable) = ? AND MONTH(fecha_contable) = ?",
    )
    .bind(anio)
    .bind(mes)
    .fetch_one(pool)
    .await?;

    let ventas = LibroIvaPreviewStats {
        cantidad: v.get("cantidad"),
        total: v.get("total"),
        total_iva_21: v.get("total_iva_21"),
        total_iva_105: v.get("total_iva_105"),
        total_iva_27: v.get("total_iva_27"),
        total_neto: v.get("total_neto"),
    };
    let compras = LibroIvaPreviewStats {
        cantidad: c.get("cantidad"),
        total: c.get("total"),
        total_iva_21: c.get("total_iva_21"),
        total_iva_105: c.get("total_iva_105"),
        total_iva_27: c.get("total_iva_27"),
        total_neto: c.get("total_neto"),
    };

    let debito = ventas.total_iva_21.unwrap_or(Decimal::ZERO)
        + ventas.total_iva_105.unwrap_or(Decimal::ZERO)
        + ventas.total_iva_27.unwrap_or(Decimal::ZERO);
    let credito = compras.total_iva_21.unwrap_or(Decimal::ZERO)
        + compras.total_iva_105.unwrap_or(Decimal::ZERO)
        + compras.total_iva_27.unwrap_or(Decimal::ZERO);

    Ok(LibroIvaPreview {
        periodo: periodo.to_string(),
        ventas,
        compras,
        debito_fiscal: debito,
        credito_fiscal: credito,
        saldo_iva: debito - credito,
    })
}

pub async fn get_vencimientos(pool: &MySqlPool, periodo: &str) -> Result<Vec<VencimientoItem>> {
    let row = sqlx::query(
        "SELECT cuit, es_monotributo, nro_inscripcion_cm FROM fiscal_configuracionfiscal LIMIT 1",
    )
    .fetch_optional(pool)
    .await?;

    let (cuit, es_monotributo, nro_inscripcion_cm) = match row {
        Some(r) => (
            r.get::<String, _>("cuit"),
            r.get::<bool, _>("es_monotributo"),
            r.get::<String, _>("nro_inscripcion_cm"),
        ),
        None => (String::new(), false, String::new()),
    };

    let tiene_caba: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM fiscal_jurisdiccion WHERE codigo = 901 AND activa = 1",
    )
    .fetch_one(pool)
    .await?;
    let tiene_gba: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM fiscal_jurisdiccion WHERE codigo = 902 AND activa = 1",
    )
    .fetch_one(pool)
    .await?;

    let cfg = VencimientoConfig {
        cuit,
        es_monotributo,
        nro_inscripcion_cm,
        tiene_caba: tiene_caba > 0,
        tiene_gba: tiene_gba > 0,
    };

    Ok(calcular_vencimientos(periodo, &cfg, None))
}

#[derive(Debug, Serialize)]
pub struct PosicionIvaResumen {
    pub periodo: String,
    pub cant_ventas: i64,
    pub total_facturado: Decimal,
    pub debito_fiscal: Decimal,
    pub cant_compras: i64,
    pub total_compras: Decimal,
    pub credito_fiscal: Decimal,
    pub retenciones_iva: Decimal,
    pub saldo_iva: Decimal,
}

pub async fn get_posicion_iva(pool: &MySqlPool, periodo: &str) -> Result<PosicionIvaResumen> {
    let (anio, mes) = parse_periodo(periodo)?;

    let v = sqlx::query(
        "SELECT COUNT(*) AS cant, COALESCE(SUM(total), 0) AS total_facturado, \
                COALESCE(SUM(iva_21 + iva_105 + iva_27 + iva_5 + iva_25), 0) AS debito \
         FROM fiscal_comprobanteventa \
         WHERE YEAR(fecha_emision) = ? AND MONTH(fecha_emision) = ? \
           AND resultado = 'A' AND anulado = 0",
    )
    .bind(anio)
    .bind(mes)
    .fetch_one(pool)
    .await?;

    let c = sqlx::query(
        "SELECT COUNT(*) AS cant, COALESCE(SUM(total), 0) AS total_compras, \
                COALESCE(SUM(iva_21 + iva_105 + iva_27 + iva_5 + iva_25), 0) AS credito \
         FROM fiscal_comprobantecompra \
         WHERE YEAR(fecha_contable) = ? AND MONTH(fecha_contable) = ? \
           AND credito_fiscal_computable = 1",
    )
    .bind(anio)
    .bind(mes)
    .fetch_one(pool)
    .await?;

    let ret_iva: Decimal = sqlx::query_scalar(
        "SELECT COALESCE(SUM(monto), 0) FROM fiscal_retencionsufrida \
         WHERE tipo_impuesto = 'IVA' AND YEAR(fecha) = ? AND MONTH(fecha) = ?",
    )
    .bind(anio)
    .bind(mes)
    .fetch_one(pool)
    .await?;

    let debito: Decimal = v.get("debito");
    let credito: Decimal = c.get("credito");
    let saldo = debito - credito - ret_iva;

    Ok(PosicionIvaResumen {
        periodo: periodo.to_string(),
        cant_ventas: v.get("cant"),
        total_facturado: v.get("total_facturado"),
        debito_fiscal: debito,
        cant_compras: c.get("cant"),
        total_compras: c.get("total_compras"),
        credito_fiscal: credito,
        retenciones_iva: ret_iva,
        saldo_iva: saldo,
    })
}

#[derive(Debug, Serialize)]
pub struct SaltoNumeracion {
    pub punto_venta: u32,
    pub tipo: i32,
    pub esperado: u64,
    pub encontrado: u64,
}

#[derive(Debug, Serialize)]
pub struct AuditoriaComprobantesReport {
    pub periodo: String,
    pub total_comprobantes: usize,
    pub aprobados: usize,
    pub pendientes: usize,
    pub rechazados: usize,
    pub total_facturado_aprobado: Decimal,
    pub saltos_numeracion: Vec<SaltoNumeracion>,
}

pub async fn fiscal_auditar_comprobantes(
    pool: &MySqlPool,
    periodo: &str,
) -> Result<AuditoriaComprobantesReport> {
    let (anio, mes) = parse_periodo(periodo)?;

    let rows = sqlx::query(
        "SELECT tipo, punto_venta, numero, resultado, total \
         FROM fiscal_comprobanteventa \
         WHERE YEAR(fecha_emision) = ? AND MONTH(fecha_emision) = ? \
         ORDER BY punto_venta ASC, tipo ASC, numero ASC",
    )
    .bind(anio)
    .bind(mes)
    .fetch_all(pool)
    .await?;

    let mut aprobados = 0usize;
    let mut pendientes = 0usize;
    let mut rechazados = 0usize;
    let mut total_facturado = Decimal::ZERO;
    let mut last_num: std::collections::HashMap<(u32, i32), u64> = std::collections::HashMap::new();
    let mut saltos = Vec::new();

    for r in &rows {
        let tipo: i32 = r.get("tipo");
        let pv: u32 = r.get("punto_venta");
        let num: u64 = r.get("numero");
        let res: String = r.get("resultado");
        let total: Decimal = r.get("total");

        match res.as_str() {
            "P" => pendientes += 1,
            "R" => rechazados += 1,
            "A" => {
                aprobados += 1;
                total_facturado += total;
            }
            _ => {}
        }

        if let Some(&prev) = last_num.get(&(pv, tipo)) {
            if num > prev + 1 {
                saltos.push(SaltoNumeracion {
                    punto_venta: pv,
                    tipo,
                    esperado: prev + 1,
                    encontrado: num,
                });
            }
        }
        last_num.insert((pv, tipo), num);
    }

    Ok(AuditoriaComprobantesReport {
        periodo: periodo.to_string(),
        total_comprobantes: rows.len(),
        aprobados,
        pendientes,
        rechazados,
        total_facturado_aprobado: total_facturado.round_dp(2),
        saltos_numeracion: saltos,
    })
}

#[derive(Debug, Serialize)]
pub struct EstadoMonotributoReport {
    pub es_monotributo: bool,
    pub condicion_iva: String,
    pub ventas_facturadas_12m_ars: Decimal,
    pub escalas_monotributo_cargadas: i64,
}

pub async fn fiscal_estado_monotributo(pool: &MySqlPool) -> Result<EstadoMonotributoReport> {
    let cfg = sqlx::query(
        "SELECT es_monotributo, condicion_iva FROM fiscal_configuracionfiscal LIMIT 1",
    )
    .fetch_optional(pool)
    .await?;

    let (es_mono, cond_iva) = match cfg {
        Some(r) => (
            r.get::<bool, _>("es_monotributo"),
            r.get::<String, _>("condicion_iva"),
        ),
        None => (false, String::new()),
    };

    let hoy = Local::now().date_naive();
    let hace_un_ano = hoy - Duration::days(365);

    let ventas_12m: Decimal = sqlx::query_scalar(
        "SELECT COALESCE(SUM(total), 0) FROM fiscal_comprobanteventa \
         WHERE anulado = 0 AND resultado = 'A' AND fecha_emision BETWEEN ? AND ?",
    )
    .bind(hace_un_ano)
    .bind(hoy)
    .fetch_one(pool)
    .await?;

    let escalas: i64 = sqlx::query_scalar("SELECT COUNT(*) FROM fiscal_topemonotributo")
        .fetch_one(pool)
        .await?;

    Ok(EstadoMonotributoReport {
        es_monotributo: es_mono,
        condicion_iva: cond_iva,
        ventas_facturadas_12m_ars: ventas_12m.round_dp(2),
        escalas_monotributo_cargadas: escalas,
    })
}

#[derive(Debug, Serialize)]
pub struct RetencionesResumenReport {
    pub periodo: String,
    pub cantidad: usize,
    pub total_ars: Decimal,
}

pub async fn fiscal_retenciones_resumen(
    pool: &MySqlPool,
    periodo: &str,
) -> Result<RetencionesResumenReport> {
    let (anio, mes) = parse_periodo(periodo)?;
    let row = sqlx::query(
        "SELECT COUNT(*) AS cnt, COALESCE(SUM(monto), 0) AS total \
         FROM fiscal_retencionsufrida WHERE YEAR(fecha) = ? AND MONTH(fecha) = ?",
    )
    .bind(anio)
    .bind(mes)
    .fetch_one(pool)
    .await?;

    let cnt: i64 = row.get("cnt");
    let total: Decimal = row.get("total");

    Ok(RetencionesResumenReport {
        periodo: periodo.to_string(),
        cantidad: cnt as usize,
        total_ars: total.round_dp(2),
    })
}

#[derive(Debug, Serialize)]
pub struct RetencionPendienteTipo {
    pub tipo_impuesto: String,
    pub cantidad: usize,
    pub total_ars: Decimal,
}

#[derive(Debug, Serialize)]
pub struct ConciliacionRetencionesReport {
    pub total_retenciones: i64,
    pub conciliadas: i64,
    pub pendientes_conciliacion: i64,
    pub aplicadas_ddjj: i64,
    pub sin_aplicar_ddjj: i64,
    pub pendientes_por_tipo: Vec<RetencionPendienteTipo>,
}

pub async fn fiscal_estado_conciliacion_retenciones(
    pool: &MySqlPool,
) -> Result<ConciliacionRetencionesReport> {
    let total: i64 = sqlx::query_scalar("SELECT COUNT(*) FROM fiscal_retencionsufrida")
        .fetch_one(pool)
        .await?;
    let conciliadas: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM fiscal_retencionsufrida WHERE comprobante_compra_id IS NOT NULL",
    )
    .fetch_one(pool)
    .await?;
    let aplicadas_ddjj: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM fiscal_retencionsufrida WHERE aplicada_ddjj = 1",
    )
    .fetch_one(pool)
    .await?;

    let rows = sqlx::query(
        "SELECT tipo_impuesto, COUNT(*) AS cantidad, COALESCE(SUM(monto), 0) AS total_ars \
         FROM fiscal_retencionsufrida \
         WHERE comprobante_compra_id IS NULL \
         GROUP BY tipo_impuesto ORDER BY tipo_impuesto ASC",
    )
    .fetch_all(pool)
    .await?;

    let pendientes_por_tipo = rows
        .into_iter()
        .map(|r| {
            let cant: i64 = r.get("cantidad");
            let total_ars: Decimal = r.get("total_ars");
            RetencionPendienteTipo {
                tipo_impuesto: r.get("tipo_impuesto"),
                cantidad: cant as usize,
                total_ars: total_ars.round_dp(2),
            }
        })
        .collect();

    Ok(ConciliacionRetencionesReport {
        total_retenciones: total,
        conciliadas,
        pendientes_conciliacion: total - conciliadas,
        aplicadas_ddjj,
        sin_aplicar_ddjj: total - aplicadas_ddjj,
        pendientes_por_tipo,
    })
}

#[derive(Debug, Serialize)]
pub struct EmisorPreview {
    pub razon_social: String,
    pub cuit: String,
    pub condicion_iva: String,
    pub punto_venta: u32,
    pub entorno: String,
}

#[derive(Debug, Serialize)]
pub struct ReceptorPreview {
    pub nombre: String,
    pub nro_documento: String,
    pub condicion_iva: String,
}

#[derive(Debug, Serialize)]
pub struct ComprobantePreview {
    pub tipo: String,
    pub codigo_tipo: i32,
    pub total_a_facturar_ars: Decimal,
}

#[derive(Debug, Serialize)]
pub struct FacturaAsistidaPreviewReport {
    pub modo: String,
    pub pedido_id: i64,
    pub emisor: EmisorPreview,
    pub receptor: ReceptorPreview,
    pub comprobante_a_emitir: ComprobantePreview,
}

pub async fn fiscal_emitir_factura_asistida_preview(
    pool: &MySqlPool,
    pedido_id: i64,
    condicion_iva_receptor: Option<&str>,
    nro_doc_receptor: Option<&str>,
    razon_social_receptor: Option<&str>,
) -> Result<FacturaAsistidaPreviewReport> {
    let ped_row = sqlx::query(
        "SELECT p.id, p.monto_total, p.dni_cuit_cuil, p.nombre_comprador, cl.nombre AS cli_nombre \
         FROM ventas_pedido p \
         LEFT JOIN ventas_cliente cl ON p.cliente_id = cl.id \
         WHERE p.id = ? AND p.is_deleted = 0 LIMIT 1",
    )
    .bind(pedido_id)
    .fetch_optional(pool)
    .await?
    .ok_or_else(|| anyhow::anyhow!("El pedido #{pedido_id} no existe o fue eliminado."))?;

    let existing_cae: Option<(String, u32, u64)> = sqlx::query_as(
        "SELECT cae, punto_venta, numero FROM fiscal_comprobanteventa \
         WHERE pedido_id = ? AND resultado = 'A' LIMIT 1",
    )
    .bind(pedido_id)
    .fetch_optional(pool)
    .await?;

    if let Some((cae, pv, num)) = existing_cae {
        anyhow::bail!(
            "El pedido #{pedido_id} ya tiene factura autorizada {:05}-{:08} (CAE: {cae}).",
            pv,
            num
        );
    }

    let monto_total: Decimal = ped_row.get("monto_total");
    if monto_total <= Decimal::ZERO {
        anyhow::bail!("El pedido #{pedido_id} tiene un monto total de $0.");
    }

    let cfg = sqlx::query(
        "SELECT razon_social, cuit, condicion_iva, punto_venta_default, homologacion, es_monotributo \
         FROM fiscal_configuracionfiscal LIMIT 1",
    )
    .fetch_one(pool)
    .await?;

    let es_mono: bool = cfg.get("es_monotributo");
    let cond_rec = condicion_iva_receptor
        .map(|s| s.trim())
        .filter(|s| !s.is_empty())
        .unwrap_or("CF");

    let (codigo_tipo, tipo_nombre) = if es_mono {
        (11, "Factura C")
    } else if matches!(cond_rec, "RI" | "MONO") {
        (1, "Factura A")
    } else {
        (6, "Factura B")
    };

    let ped_dni: String = ped_row.get::<Option<String>, _>("dni_cuit_cuil").unwrap_or_default();
    let ped_nom: String = ped_row.get::<Option<String>, _>("nombre_comprador").unwrap_or_default();
    let cli_nom: Option<String> = ped_row.get("cli_nombre");

    let doc = nro_doc_receptor
        .map(|s| s.trim().to_string())
        .filter(|s| !s.is_empty())
        .unwrap_or_else(|| {
            if ped_dni.is_empty() {
                "0".to_string()
            } else {
                ped_dni
            }
        });
    let nombre = razon_social_receptor
        .map(|s| s.trim().to_string())
        .filter(|s| !s.is_empty())
        .unwrap_or_else(|| {
            cli_nom
                .filter(|s| !s.is_empty())
                .unwrap_or_else(|| {
                    if ped_nom.is_empty() {
                        "Consumidor Final".to_string()
                    } else {
                        ped_nom
                    }
                })
        });

    let homologacion: bool = cfg.get("homologacion");
    Ok(FacturaAsistidaPreviewReport {
        modo: "SIMULACION / PREVIEW (SIN EMISION)".to_string(),
        pedido_id,
        emisor: EmisorPreview {
            razon_social: cfg.get("razon_social"),
            cuit: cfg.get("cuit"),
            condicion_iva: cfg.get("condicion_iva"),
            punto_venta: cfg.get("punto_venta_default"),
            entorno: if homologacion {
                "HOMOLOGACION (TESTING)".to_string()
            } else {
                "PRODUCCION ARCA (REAL)".to_string()
            },
        },
        receptor: ReceptorPreview {
            nombre,
            nro_documento: doc,
            condicion_iva: cond_rec.to_string(),
        },
        comprobante_a_emitir: ComprobantePreview {
            tipo: tipo_nombre.to_string(),
            codigo_tipo,
            total_a_facturar_ars: monto_total.round_dp(2),
        },
    })
}

#[derive(Debug, Serialize)]
pub struct ImportRetencionesReport {
    pub dry_run: bool,
    pub origen: String,
    pub nuevas: usize,
    pub duplicadas: usize,
    pub errores: usize,
    pub total_monto: Decimal,
    pub detalle_errores: Vec<String>,
}

pub async fn fiscal_importar_sircreb(
    pool: &MySqlPool,
    contenido: &str,
    dry_run: bool,
) -> Result<ImportRetencionesReport> {
    let parsed = koux_core::importers::parse_sircreb_csv(contenido);
    let mut nuevas = 0usize;
    let mut duplicadas = 0usize;
    let mut total_monto = Decimal::ZERO;
    let now = chrono::Utc::now().naive_utc();

    let juris_rows = sqlx::query("SELECT id, codigo FROM fiscal_jurisdiccion")
        .fetch_all(pool)
        .await?;
    let mut juris_map = std::collections::HashMap::new();
    for r in juris_rows {
        let id: i64 = r.get("id");
        let codigo: u16 = r.get("codigo");
        juris_map.insert(codigo, id);
    }

    let mut tx = if !dry_run {
        Some(pool.begin().await?)
    } else {
        None
    };

    for row in &parsed.rows {
        let juris_id = row.jurisdiccion_codigo.and_then(|c| juris_map.get(&c).copied());
        let exists_count: i64 = if !row.cuit_agente.is_empty() {
            if let Some(jid) = juris_id {
                sqlx::query_scalar(
                    "SELECT COUNT(*) FROM fiscal_retencionsufrida \
                     WHERE fecha = ? AND monto = ? AND tipo_impuesto = 'IIBB' AND origen = 'SIRCREB' \
                       AND cuit_agente = ? AND jurisdiccion_id = ?",
                )
                .bind(row.fecha)
                .bind(row.monto)
                .bind(&row.cuit_agente)
                .bind(jid)
                .fetch_one(pool)
                .await?
            } else {
                sqlx::query_scalar(
                    "SELECT COUNT(*) FROM fiscal_retencionsufrida \
                     WHERE fecha = ? AND monto = ? AND tipo_impuesto = 'IIBB' AND origen = 'SIRCREB' \
                       AND cuit_agente = ?",
                )
                .bind(row.fecha)
                .bind(row.monto)
                .bind(&row.cuit_agente)
                .fetch_one(pool)
                .await?
            }
        } else if let Some(jid) = juris_id {
            sqlx::query_scalar(
                "SELECT COUNT(*) FROM fiscal_retencionsufrida \
                 WHERE fecha = ? AND monto = ? AND tipo_impuesto = 'IIBB' AND origen = 'SIRCREB' \
                   AND jurisdiccion_id = ?",
            )
            .bind(row.fecha)
            .bind(row.monto)
            .bind(jid)
            .fetch_one(pool)
            .await?
        } else {
            sqlx::query_scalar(
                "SELECT COUNT(*) FROM fiscal_retencionsufrida \
                 WHERE fecha = ? AND monto = ? AND tipo_impuesto = 'IIBB' AND origen = 'SIRCREB'",
            )
            .bind(row.fecha)
            .bind(row.monto)
            .fetch_one(pool)
            .await?
        };

        if exists_count > 0 {
            duplicadas += 1;
            continue;
        }

        if let Some(ref mut t) = tx {
            let cuit: &str = if row.cuit_agente.is_empty() {
                "00000000000"
            } else {
                &row.cuit_agente
            };
            let razon: &str = if row.razon_social_agente.is_empty() {
                "Entidad bancaria"
            } else {
                &row.razon_social_agente
            };
            let razon_trunc: String = razon.chars().take(200).collect();
            let reg_trunc: String = row.regimen.chars().take(10).collect();
            sqlx::query(
                "INSERT INTO fiscal_retencionsufrida \
                 (fecha, tipo_impuesto, tipo_operacion, regimen, cuit_agente, razon_social_agente, \
                  comprobante_tipo, comprobante_nro, monto, origen, aplicada_ddjj, periodo_aplicacion, \
                  created_at, comprobante_compra_id, jurisdiccion_id) \
                 VALUES (?, 'IIBB', ?, ?, ?, ?, NULL, '', ?, 'SIRCREB', 0, '', ?, NULL, ?)",
            )
            .bind(row.fecha)
            .bind(&row.tipo_operacion)
            .bind(reg_trunc)
            .bind(cuit)
            .bind(razon_trunc)
            .bind(row.monto)
            .bind(now)
            .bind(juris_id)
            .execute(&mut **t)
            .await?;
        }
        nuevas += 1;
        total_monto += row.monto;
    }

    if let Some(t) = tx {
        t.commit().await?;
    }

    Ok(ImportRetencionesReport {
        dry_run,
        origen: "SIRCREB".to_string(),
        nuevas,
        duplicadas,
        errores: parsed.errores.len(),
        total_monto: total_monto.round_dp(2),
        detalle_errores: parsed.errores,
    })
}

pub async fn fiscal_importar_mis_retenciones(
    pool: &MySqlPool,
    contenido: &str,
    dry_run: bool,
) -> Result<ImportRetencionesReport> {
    let parsed = koux_core::importers::parse_mis_retenciones_csv(contenido);
    let mut nuevas = 0usize;
    let mut duplicadas = 0usize;
    let mut total_monto = Decimal::ZERO;
    let now = chrono::Utc::now().naive_utc();

    let mut tx = if !dry_run {
        Some(pool.begin().await?)
    } else {
        None
    };

    for row in &parsed.rows {
        let exists_count: i64 = sqlx::query_scalar(
            "SELECT COUNT(*) FROM fiscal_retencionsufrida \
             WHERE cuit_agente = ? AND fecha = ? AND monto = ? AND tipo_impuesto = ?",
        )
        .bind(&row.cuit_agente)
        .bind(row.fecha)
        .bind(row.monto)
        .bind(&row.tipo_impuesto)
        .fetch_one(pool)
        .await?;

        if exists_count > 0 {
            duplicadas += 1;
            continue;
        }

        if let Some(ref mut t) = tx {
            let razon_trunc: String = row.razon_social_agente.chars().take(200).collect();
            let reg_trunc: String = row.regimen.chars().take(10).collect();
            let cbte_trunc: String = row.comprobante_nro.chars().take(30).collect();
            sqlx::query(
                "INSERT INTO fiscal_retencionsufrida \
                 (fecha, tipo_impuesto, tipo_operacion, regimen, cuit_agente, razon_social_agente, \
                  comprobante_tipo, comprobante_nro, monto, origen, aplicada_ddjj, periodo_aplicacion, \
                  created_at, comprobante_compra_id, jurisdiccion_id) \
                 VALUES (?, ?, ?, ?, ?, ?, NULL, ?, ?, 'MIS_RET', 0, '', ?, NULL, NULL)",
            )
            .bind(row.fecha)
            .bind(&row.tipo_impuesto)
            .bind(&row.tipo_operacion)
            .bind(reg_trunc)
            .bind(&row.cuit_agente)
            .bind(razon_trunc)
            .bind(cbte_trunc)
            .bind(row.monto)
            .bind(now)
            .execute(&mut **t)
            .await?;
        }
        nuevas += 1;
        total_monto += row.monto;
    }

    if let Some(t) = tx {
        t.commit().await?;
    }

    Ok(ImportRetencionesReport {
        dry_run,
        origen: "MIS_RET".to_string(),
        nuevas,
        duplicadas,
        errores: parsed.errores.len(),
        total_monto: total_monto.round_dp(2),
        detalle_errores: parsed.errores,
    })
}

#[derive(Debug, Clone, Serialize)]
pub struct WsaaCachedToken {
    pub servicio: String,
    pub token: String,
    pub sign: String,
    pub expira: chrono::NaiveDateTime,
}

pub async fn fiscal_get_cached_wsaa_token(
    pool: &MySqlPool,
    servicio: &str,
) -> Result<Option<WsaaCachedToken>> {
    let min_valid = chrono::Utc::now().naive_utc() + chrono::Duration::minutes(5);
    let row = sqlx::query(
        "SELECT servicio, token, sign, expira \
         FROM fiscal_tokenwsaa \
         WHERE servicio = ? AND expira > ? LIMIT 1",
    )
    .bind(servicio)
    .bind(min_valid)
    .fetch_optional(pool)
    .await?;

    Ok(row.map(|r| WsaaCachedToken {
        servicio: r.get("servicio"),
        token: r.get("token"),
        sign: r.get("sign"),
        expira: r.get("expira"),
    }))
}

pub async fn fiscal_save_wsaa_token(
    pool: &MySqlPool,
    servicio: &str,
    token: &str,
    sign: &str,
    expira: chrono::NaiveDateTime,
) -> Result<()> {
    sqlx::query(
        "INSERT INTO fiscal_tokenwsaa (servicio, token, sign, expira) \
         VALUES (?, ?, ?, ?) \
         ON DUPLICATE KEY UPDATE token = VALUES(token), sign = VALUES(sign), expira = VALUES(expira)",
    )
    .bind(servicio)
    .bind(token)
    .bind(sign)
    .bind(expira)
    .execute(pool)
    .await?;
    Ok(())
}

pub fn tipo_comprobante_label(tipo: i32) -> &'static str {
    match tipo {
        1 => "Factura A",
        2 => "ND A",
        3 => "NC A",
        6 => "Factura B",
        7 => "ND B",
        8 => "NC B",
        11 => "Factura C",
        12 => "ND C",
        13 => "NC C",
        _ => "Comprobante",
    }
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct FiscalVentaListItem {
    pub id: i64,
    pub tipo: i32,
    pub tipo_label: String,
    pub punto_venta: u32,
    pub numero: u64,
    pub fecha_emision: String,
    pub razon_social_receptor: String,
    pub nro_doc_receptor: String,
    pub condicion_iva_receptor: String,
    pub neto_gravado: Decimal,
    pub iva_total: Decimal,
    pub total: Decimal,
    pub cae: String,
    pub cae_vto: Option<String>,
    pub resultado: String,
    pub anulado: bool,
    pub pedido_id: Option<i64>,
}

fn map_comprobante_venta_row(r: &sqlx::mysql::MySqlRow) -> FiscalVentaListItem {
    let tipo: i32 = r.get("tipo");
    let iva_27: Decimal = r.get("iva_27");
    let iva_21: Decimal = r.get("iva_21");
    let iva_105: Decimal = r.get("iva_105");
    let iva_5: Decimal = r.get("iva_5");
    let iva_25: Decimal = r.get("iva_25");
    FiscalVentaListItem {
        id: r.get("id"),
        tipo,
        tipo_label: tipo_comprobante_label(tipo).to_string(),
        punto_venta: r.get("punto_venta"),
        numero: r.get("numero"),
        fecha_emision: r.get("fecha_emision"),
        razon_social_receptor: r.get("razon_social_receptor"),
        nro_doc_receptor: r.get("nro_doc_receptor"),
        condicion_iva_receptor: r.get("condicion_iva_receptor"),
        neto_gravado: r.get("neto_gravado"),
        iva_total: iva_27 + iva_21 + iva_105 + iva_5 + iva_25,
        total: r.get("total"),
        cae: r.get("cae"),
        cae_vto: r.get("cae_vto"),
        resultado: r.get("resultado"),
        anulado: r.get("anulado"),
        pedido_id: r.get("pedido_id"),
    }
}

pub async fn fiscal_listar_comprobantes_venta(
    pool: &MySqlPool,
    periodo: Option<&str>,
    tipo: Option<i32>,
    q: Option<&str>,
    solo_pendientes: bool,
) -> Result<Vec<FiscalVentaListItem>> {
    let mut sql = String::from(
        "SELECT id, tipo, punto_venta, numero, DATE_FORMAT(fecha_emision, '%Y-%m-%d') AS fecha_emision, \
         razon_social_receptor, nro_doc_receptor, condicion_iva_receptor, \
         neto_gravado, iva_27, iva_21, iva_105, iva_5, iva_25, total, \
         cae, DATE_FORMAT(cae_vto, '%Y-%m-%d') AS cae_vto, resultado, anulado, pedido_id \
         FROM fiscal_comprobanteventa WHERE 1=1",
    );
    let mut binds: Vec<String> = Vec::new();
    if let Some(p) = periodo.map(str::trim).filter(|s| !s.is_empty()) {
        sql.push_str(" AND DATE_FORMAT(fecha_emision, '%Y-%m') = ?");
        binds.push(p.to_string());
    }
    if let Some(t) = tipo {
        sql.push_str(" AND tipo = ?");
        binds.push(t.to_string());
    }
    if let Some(term) = q.map(str::trim).filter(|s| !s.is_empty()) {
        sql.push_str(" AND (razon_social_receptor LIKE ? OR nro_doc_receptor LIKE ? OR cae LIKE ?)");
        let pat = format!("%{term}%");
        binds.push(pat.clone());
        binds.push(pat.clone());
        binds.push(pat);
    }
    if solo_pendientes {
        sql.push_str(" AND (cae = '' OR cae IS NULL) AND anulado = 0");
    }
    sql.push_str(" ORDER BY fecha_emision DESC, id DESC LIMIT 200");

    let mut query = sqlx::query(&sql);
    for b in &binds {
        query = query.bind(b);
    }
    let rows = query.fetch_all(pool).await?;
    Ok(rows.iter().map(map_comprobante_venta_row).collect())
}

pub async fn fiscal_get_comprobante_venta(
    pool: &MySqlPool,
    id: i64,
) -> Result<Option<FiscalVentaListItem>> {
    let row = sqlx::query(
        "SELECT id, tipo, punto_venta, numero, DATE_FORMAT(fecha_emision, '%Y-%m-%d') AS fecha_emision, \
         razon_social_receptor, nro_doc_receptor, condicion_iva_receptor, \
         neto_gravado, iva_27, iva_21, iva_105, iva_5, iva_25, total, \
         cae, DATE_FORMAT(cae_vto, '%Y-%m-%d') AS cae_vto, resultado, anulado, pedido_id \
         FROM fiscal_comprobanteventa WHERE id = ? LIMIT 1",
    )
    .bind(id)
    .fetch_optional(pool)
    .await?;
    Ok(row.as_ref().map(map_comprobante_venta_row))
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct FiscalCompraListItem {
    pub id: i64,
    pub tipo: i32,
    pub tipo_label: String,
    pub punto_venta: u32,
    pub numero: u64,
    pub fecha_emision: String,
    pub fecha_contable: String,
    pub cuit_emisor: String,
    pub razon_social_emisor: String,
    pub condicion_iva_emisor: String,
    pub neto_gravado: Decimal,
    pub neto_no_gravado: Decimal,
    pub exento: Decimal,
    pub iva_27: Decimal,
    pub iva_21: Decimal,
    pub iva_105: Decimal,
    pub iva_5: Decimal,
    pub iva_25: Decimal,
    pub iva_total: Decimal,
    pub percepciones_iva: Decimal,
    pub percepciones_iibb: Decimal,
    pub retenciones_iva: Decimal,
    pub retenciones_iibb: Decimal,
    pub retenciones_ganancias: Decimal,
    pub total: Decimal,
    pub credito_fiscal_computable: bool,
    pub notas: String,
}

#[derive(Debug, Clone, Deserialize)]
pub struct ComprobanteCompraInput {
    pub tipo: i32,
    pub punto_venta: u32,
    pub numero: u64,
    pub fecha_emision: String,
    pub fecha_contable: String,
    pub cuit_emisor: String,
    pub razon_social_emisor: String,
    pub condicion_iva_emisor: String,
    pub neto_gravado: Decimal,
    pub neto_no_gravado: Decimal,
    pub exento: Decimal,
    pub iva_27: Decimal,
    pub iva_21: Decimal,
    pub iva_105: Decimal,
    pub iva_5: Decimal,
    pub iva_25: Decimal,
    pub percepciones_iva: Decimal,
    pub percepciones_iibb: Decimal,
    pub retenciones_iva: Decimal,
    pub retenciones_iibb: Decimal,
    pub retenciones_ganancias: Decimal,
    pub credito_fiscal_computable: bool,
    pub notas: String,
}

impl ComprobanteCompraInput {
    pub fn total(&self) -> Decimal {
        self.neto_gravado
            + self.neto_no_gravado
            + self.exento
            + self.iva_27
            + self.iva_21
            + self.iva_105
            + self.iva_5
            + self.iva_25
            + self.percepciones_iva
            + self.percepciones_iibb
    }
}

fn map_comprobante_compra_row(r: &sqlx::mysql::MySqlRow) -> FiscalCompraListItem {
    let tipo: i32 = r.get("tipo");
    let iva_27: Decimal = r.get("iva_27");
    let iva_21: Decimal = r.get("iva_21");
    let iva_105: Decimal = r.get("iva_105");
    let iva_5: Decimal = r.get("iva_5");
    let iva_25: Decimal = r.get("iva_25");
    FiscalCompraListItem {
        id: r.get("id"),
        tipo,
        tipo_label: tipo_comprobante_label(tipo).to_string(),
        punto_venta: r.get("punto_venta"),
        numero: r.get("numero"),
        fecha_emision: r.get("fecha_emision"),
        fecha_contable: r.get("fecha_contable"),
        cuit_emisor: r.get("cuit_emisor"),
        razon_social_emisor: r.get("razon_social_emisor"),
        condicion_iva_emisor: r.get("condicion_iva_emisor"),
        neto_gravado: r.get("neto_gravado"),
        neto_no_gravado: r.get("neto_no_gravado"),
        exento: r.get("exento"),
        iva_27,
        iva_21,
        iva_105,
        iva_5,
        iva_25,
        iva_total: iva_27 + iva_21 + iva_105 + iva_5 + iva_25,
        percepciones_iva: r.get("percepciones_iva"),
        percepciones_iibb: r.get("percepciones_iibb"),
        retenciones_iva: r.get("retenciones_iva"),
        retenciones_iibb: r.get("retenciones_iibb"),
        retenciones_ganancias: r.get("retenciones_ganancias"),
        total: r.get("total"),
        credito_fiscal_computable: r.get("credito_fiscal_computable"),
        notas: r.get("notas"),
    }
}

pub async fn fiscal_listar_comprobantes_compra(
    pool: &MySqlPool,
    periodo: Option<&str>,
    q: Option<&str>,
) -> Result<Vec<FiscalCompraListItem>> {
    let mut sql = String::from(
        "SELECT id, tipo, punto_venta, numero, \
         DATE_FORMAT(fecha_emision, '%Y-%m-%d') AS fecha_emision, \
         DATE_FORMAT(fecha_contable, '%Y-%m-%d') AS fecha_contable, \
         cuit_emisor, razon_social_emisor, condicion_iva_emisor, \
         neto_gravado, neto_no_gravado, exento, iva_27, iva_21, iva_105, iva_5, iva_25, \
         percepciones_iva, percepciones_iibb, retenciones_iva, retenciones_iibb, retenciones_ganancias, \
         total, credito_fiscal_computable, CAST(notas AS CHAR) AS notas \
         FROM fiscal_comprobantecompra WHERE 1=1",
    );
    let mut binds: Vec<String> = Vec::new();
    if let Some(p) = periodo.map(str::trim).filter(|s| !s.is_empty()) {
        sql.push_str(" AND DATE_FORMAT(fecha_contable, '%Y-%m') = ?");
        binds.push(p.to_string());
    }
    if let Some(term) = q.map(str::trim).filter(|s| !s.is_empty()) {
        sql.push_str(" AND (razon_social_emisor LIKE ? OR cuit_emisor LIKE ?)");
        let pat = format!("%{term}%");
        binds.push(pat.clone());
        binds.push(pat);
    }
    sql.push_str(" ORDER BY fecha_contable DESC, id DESC LIMIT 200");

    let mut query = sqlx::query(&sql);
    for b in &binds {
        query = query.bind(b);
    }
    let rows = query.fetch_all(pool).await?;
    Ok(rows.iter().map(map_comprobante_compra_row).collect())
}

pub async fn fiscal_get_comprobante_compra(
    pool: &MySqlPool,
    id: i64,
) -> Result<Option<FiscalCompraListItem>> {
    let row = sqlx::query(
        "SELECT id, tipo, punto_venta, numero, \
         DATE_FORMAT(fecha_emision, '%Y-%m-%d') AS fecha_emision, \
         DATE_FORMAT(fecha_contable, '%Y-%m-%d') AS fecha_contable, \
         cuit_emisor, razon_social_emisor, condicion_iva_emisor, \
         neto_gravado, neto_no_gravado, exento, iva_27, iva_21, iva_105, iva_5, iva_25, \
         percepciones_iva, percepciones_iibb, retenciones_iva, retenciones_iibb, retenciones_ganancias, \
         total, credito_fiscal_computable, CAST(notas AS CHAR) AS notas \
         FROM fiscal_comprobantecompra WHERE id = ? LIMIT 1",
    )
    .bind(id)
    .fetch_optional(pool)
    .await?;
    Ok(row.as_ref().map(map_comprobante_compra_row))
}

pub async fn fiscal_crear_comprobante_compra(
    pool: &MySqlPool,
    input: &ComprobanteCompraInput,
    user_id: Option<i32>,
) -> Result<i64> {
    let total = input.total();
    let res = sqlx::query(
        "INSERT INTO fiscal_comprobantecompra \
         (tipo, punto_venta, numero, fecha_emision, fecha_contable, cuit_emisor, razon_social_emisor, \
          condicion_iva_emisor, neto_gravado, neto_no_gravado, exento, iva_27, iva_21, iva_105, \
          percepciones_iva, percepciones_iibb, retenciones_iva, retenciones_iibb, retenciones_ganancias, \
          total, credito_fiscal_computable, notas, created_at, created_by_id, iva_25, iva_5) \
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(6), ?, ?, ?)",
    )
    .bind(input.tipo)
    .bind(input.punto_venta)
    .bind(input.numero)
    .bind(input.fecha_emision.trim())
    .bind(input.fecha_contable.trim())
    .bind(input.cuit_emisor.trim())
    .bind(input.razon_social_emisor.trim())
    .bind(input.condicion_iva_emisor.trim())
    .bind(input.neto_gravado)
    .bind(input.neto_no_gravado)
    .bind(input.exento)
    .bind(input.iva_27)
    .bind(input.iva_21)
    .bind(input.iva_105)
    .bind(input.percepciones_iva)
    .bind(input.percepciones_iibb)
    .bind(input.retenciones_iva)
    .bind(input.retenciones_iibb)
    .bind(input.retenciones_ganancias)
    .bind(total)
    .bind(input.credito_fiscal_computable)
    .bind(input.notas.trim())
    .bind(user_id)
    .bind(input.iva_25)
    .bind(input.iva_5)
    .execute(pool)
    .await?;
    Ok(res.last_insert_id() as i64)
}

pub async fn fiscal_actualizar_comprobante_compra(
    pool: &MySqlPool,
    id: i64,
    input: &ComprobanteCompraInput,
) -> Result<()> {
    let total = input.total();
    sqlx::query(
        "UPDATE fiscal_comprobantecompra SET \
         tipo = ?, punto_venta = ?, numero = ?, fecha_emision = ?, fecha_contable = ?, \
         cuit_emisor = ?, razon_social_emisor = ?, condicion_iva_emisor = ?, \
         neto_gravado = ?, neto_no_gravado = ?, exento = ?, \
         iva_27 = ?, iva_21 = ?, iva_105 = ?, iva_5 = ?, iva_25 = ?, \
         percepciones_iva = ?, percepciones_iibb = ?, \
         retenciones_iva = ?, retenciones_iibb = ?, retenciones_ganancias = ?, \
         total = ?, credito_fiscal_computable = ?, notas = ? \
         WHERE id = ?",
    )
    .bind(input.tipo)
    .bind(input.punto_venta)
    .bind(input.numero)
    .bind(input.fecha_emision.trim())
    .bind(input.fecha_contable.trim())
    .bind(input.cuit_emisor.trim())
    .bind(input.razon_social_emisor.trim())
    .bind(input.condicion_iva_emisor.trim())
    .bind(input.neto_gravado)
    .bind(input.neto_no_gravado)
    .bind(input.exento)
    .bind(input.iva_27)
    .bind(input.iva_21)
    .bind(input.iva_105)
    .bind(input.iva_5)
    .bind(input.iva_25)
    .bind(input.percepciones_iva)
    .bind(input.percepciones_iibb)
    .bind(input.retenciones_iva)
    .bind(input.retenciones_iibb)
    .bind(input.retenciones_ganancias)
    .bind(total)
    .bind(input.credito_fiscal_computable)
    .bind(input.notas.trim())
    .bind(id)
    .execute(pool)
    .await?;
    Ok(())
}

pub async fn fiscal_eliminar_comprobante_compra(pool: &MySqlPool, id: i64) -> Result<bool> {
    let res = sqlx::query("DELETE FROM fiscal_comprobantecompra WHERE id = ?")
        .bind(id)
        .execute(pool)
        .await?;
    Ok(res.rows_affected() > 0)
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct RetencionSufridaRow {
    pub id: i64,
    pub fecha: String,
    pub tipo_impuesto: String,
    pub tipo_operacion: String,
    pub regimen: String,
    pub cuit_agente: String,
    pub razon_social_agente: String,
    pub comprobante_nro: String,
    pub monto: Decimal,
    pub origen: String,
    pub aplicada_ddjj: bool,
    pub periodo_aplicacion: String,
    pub jurisdiccion_id: Option<i64>,
    pub jurisdiccion_nombre: Option<String>,
    pub comprobante_compra_id: Option<i64>,
}

#[derive(Debug, Clone, Deserialize)]
pub struct RetencionSufridaInput {
    pub fecha: String,
    pub tipo_impuesto: String,
    pub tipo_operacion: String,
    pub regimen: String,
    pub cuit_agente: String,
    pub razon_social_agente: String,
    pub comprobante_nro: String,
    pub monto: Decimal,
    pub origen: String,
    pub aplicada_ddjj: bool,
    pub periodo_aplicacion: String,
    pub jurisdiccion_id: Option<i64>,
}

fn map_retencion_row(r: &sqlx::mysql::MySqlRow) -> RetencionSufridaRow {
    RetencionSufridaRow {
        id: r.get("id"),
        fecha: r.get("fecha"),
        tipo_impuesto: r.get("tipo_impuesto"),
        tipo_operacion: r.get("tipo_operacion"),
        regimen: r.get("regimen"),
        cuit_agente: r.get("cuit_agente"),
        razon_social_agente: r.get("razon_social_agente"),
        comprobante_nro: r.get("comprobante_nro"),
        monto: r.get("monto"),
        origen: r.get("origen"),
        aplicada_ddjj: r.get("aplicada_ddjj"),
        periodo_aplicacion: r.get("periodo_aplicacion"),
        jurisdiccion_id: r.get("jurisdiccion_id"),
        jurisdiccion_nombre: r.get("jurisdiccion_nombre"),
        comprobante_compra_id: r.get("comprobante_compra_id"),
    }
}

pub async fn fiscal_listar_retenciones(
    pool: &MySqlPool,
    periodo: Option<&str>,
    tipo_impuesto: Option<&str>,
    estado: Option<&str>,
) -> Result<Vec<RetencionSufridaRow>> {
    let mut sql = String::from(
        "SELECT r.id, DATE_FORMAT(r.fecha, '%Y-%m-%d') AS fecha, r.tipo_impuesto, r.tipo_operacion, \
         r.regimen, r.cuit_agente, r.razon_social_agente, r.comprobante_nro, r.monto, r.origen, \
         r.aplicada_ddjj, r.periodo_aplicacion, r.jurisdiccion_id, j.nombre AS jurisdiccion_nombre, \
         r.comprobante_compra_id \
         FROM fiscal_retencionsufrida r \
         LEFT JOIN fiscal_jurisdiccion j ON j.id = r.jurisdiccion_id \
         WHERE 1=1",
    );
    let mut binds: Vec<String> = Vec::new();
    if let Some(p) = periodo.map(str::trim).filter(|s| !s.is_empty()) {
        sql.push_str(" AND (r.periodo_aplicacion = ? OR DATE_FORMAT(r.fecha, '%Y-%m') = ?)");
        binds.push(p.to_string());
        binds.push(p.to_string());
    }
    if let Some(t) = tipo_impuesto.map(str::trim).filter(|s| !s.is_empty()) {
        sql.push_str(" AND r.tipo_impuesto = ?");
        binds.push(t.to_string());
    }
    match estado.map(str::trim) {
        Some("aplicadas") => sql.push_str(" AND r.aplicada_ddjj = 1"),
        Some("pendientes") => sql.push_str(" AND r.aplicada_ddjj = 0"),
        Some("conciliadas") => sql.push_str(" AND r.comprobante_compra_id IS NOT NULL"),
        _ => {}
    }
    sql.push_str(" ORDER BY r.fecha DESC, r.id DESC LIMIT 200");

    let mut query = sqlx::query(&sql);
    for b in &binds {
        query = query.bind(b);
    }
    let rows = query.fetch_all(pool).await?;
    Ok(rows.iter().map(map_retencion_row).collect())
}

pub async fn fiscal_get_retencion(
    pool: &MySqlPool,
    id: i64,
) -> Result<Option<RetencionSufridaRow>> {
    let row = sqlx::query(
        "SELECT r.id, DATE_FORMAT(r.fecha, '%Y-%m-%d') AS fecha, r.tipo_impuesto, r.tipo_operacion, \
         r.regimen, r.cuit_agente, r.razon_social_agente, r.comprobante_nro, r.monto, r.origen, \
         r.aplicada_ddjj, r.periodo_aplicacion, r.jurisdiccion_id, j.nombre AS jurisdiccion_nombre, \
         r.comprobante_compra_id \
         FROM fiscal_retencionsufrida r \
         LEFT JOIN fiscal_jurisdiccion j ON j.id = r.jurisdiccion_id \
         WHERE r.id = ? LIMIT 1",
    )
    .bind(id)
    .fetch_optional(pool)
    .await?;
    Ok(row.as_ref().map(map_retencion_row))
}

pub async fn fiscal_crear_retencion(
    pool: &MySqlPool,
    input: &RetencionSufridaInput,
) -> Result<i64> {
    let periodo_ap = if input.periodo_aplicacion.trim().is_empty() && input.fecha.len() >= 7 {
        input.fecha[..7].to_string()
    } else {
        input.periodo_aplicacion.trim().to_string()
    };
    let res = sqlx::query(
        "INSERT INTO fiscal_retencionsufrida \
         (fecha, tipo_impuesto, tipo_operacion, regimen, cuit_agente, razon_social_agente, \
          comprobante_tipo, comprobante_nro, monto, origen, aplicada_ddjj, periodo_aplicacion, \
          created_at, comprobante_compra_id, jurisdiccion_id) \
         VALUES (?, ?, ?, ?, ?, ?, NULL, ?, ?, ?, ?, ?, NOW(6), NULL, ?)",
    )
    .bind(input.fecha.trim())
    .bind(input.tipo_impuesto.trim())
    .bind(input.tipo_operacion.trim())
    .bind(input.regimen.trim())
    .bind(input.cuit_agente.trim())
    .bind(input.razon_social_agente.trim())
    .bind(input.comprobante_nro.trim())
    .bind(input.monto)
    .bind(input.origen.trim())
    .bind(input.aplicada_ddjj)
    .bind(periodo_ap)
    .bind(input.jurisdiccion_id)
    .execute(pool)
    .await?;
    Ok(res.last_insert_id() as i64)
}

pub async fn fiscal_actualizar_retencion(
    pool: &MySqlPool,
    id: i64,
    input: &RetencionSufridaInput,
) -> Result<()> {
    sqlx::query(
        "UPDATE fiscal_retencionsufrida SET \
         fecha = ?, tipo_impuesto = ?, tipo_operacion = ?, regimen = ?, \
         cuit_agente = ?, razon_social_agente = ?, comprobante_nro = ?, \
         monto = ?, origen = ?, aplicada_ddjj = ?, periodo_aplicacion = ?, jurisdiccion_id = ? \
         WHERE id = ?",
    )
    .bind(input.fecha.trim())
    .bind(input.tipo_impuesto.trim())
    .bind(input.tipo_operacion.trim())
    .bind(input.regimen.trim())
    .bind(input.cuit_agente.trim())
    .bind(input.razon_social_agente.trim())
    .bind(input.comprobante_nro.trim())
    .bind(input.monto)
    .bind(input.origen.trim())
    .bind(input.aplicada_ddjj)
    .bind(input.periodo_aplicacion.trim())
    .bind(input.jurisdiccion_id)
    .bind(id)
    .execute(pool)
    .await?;
    Ok(())
}

pub async fn fiscal_eliminar_retencion(pool: &MySqlPool, id: i64) -> Result<bool> {
    let res = sqlx::query("DELETE FROM fiscal_retencionsufrida WHERE id = ?")
        .bind(id)
        .execute(pool)
        .await?;
    Ok(res.rows_affected() > 0)
}

pub async fn fiscal_conciliar_retenciones_auto(pool: &MySqlPool) -> Result<u64> {
    let res = sqlx::query(
        "UPDATE fiscal_retencionsufrida r \
         JOIN fiscal_comprobantecompra c \
           ON c.cuit_emisor = r.cuit_agente \
          AND DATE_FORMAT(c.fecha_emision, '%Y-%m') = DATE_FORMAT(r.fecha, '%Y-%m') \
         SET r.comprobante_compra_id = c.id \
         WHERE r.comprobante_compra_id IS NULL",
    )
    .execute(pool)
    .await?;
    Ok(res.rows_affected())
}

pub async fn fiscal_marcar_retenciones_aplicadas(pool: &MySqlPool, periodo: &str) -> Result<u64> {
    let res = sqlx::query(
        "UPDATE fiscal_retencionsufrida \
         SET aplicada_ddjj = 1, periodo_aplicacion = ? \
         WHERE aplicada_ddjj = 0 AND (periodo_aplicacion = ? OR DATE_FORMAT(fecha, '%Y-%m') = ?)",
    )
    .bind(periodo)
    .bind(periodo)
    .bind(periodo)
    .execute(pool)
    .await?;
    Ok(res.rows_affected())
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct TopeMonotributoRow {
    pub id: i64,
    pub categoria: String,
    pub tope_anual_bienes: Decimal,
    pub tope_anual_servicios: Decimal,
    pub vigente_desde: String,
    pub vigente_hasta: Option<String>,
    pub aportes_obra_social: Decimal,
    pub aportes_sipa: Decimal,
    pub impuesto_integrado: Decimal,
    pub total_cuota_bienes: Decimal,
    pub total_cuota_servicios: Decimal,
}

pub async fn fiscal_listar_topes_monotributo(pool: &MySqlPool) -> Result<Vec<TopeMonotributoRow>> {
    let rows = sqlx::query(
        "SELECT id, categoria, tope_anual_bienes, tope_anual_servicios, \
         DATE_FORMAT(vigente_desde, '%Y-%m-%d') AS vigente_desde, \
         DATE_FORMAT(vigente_hasta, '%Y-%m-%d') AS vigente_hasta, \
         aportes_obra_social, aportes_sipa, impuesto_integrado, \
         total_cuota_bienes, total_cuota_servicios \
         FROM fiscal_topemonotributo \
         WHERE vigente_hasta IS NULL OR vigente_hasta >= CURDATE() \
         ORDER BY tope_anual_bienes ASC",
    )
    .fetch_all(pool)
    .await?;
    Ok(rows
        .iter()
        .map(|r| TopeMonotributoRow {
            id: r.get("id"),
            categoria: r.get("categoria"),
            tope_anual_bienes: r.get("tope_anual_bienes"),
            tope_anual_servicios: r.get("tope_anual_servicios"),
            vigente_desde: r.get("vigente_desde"),
            vigente_hasta: r.get("vigente_hasta"),
            aportes_obra_social: r.get("aportes_obra_social"),
            aportes_sipa: r.get("aportes_sipa"),
            impuesto_integrado: r.get("impuesto_integrado"),
            total_cuota_bienes: r.get("total_cuota_bienes"),
            total_cuota_servicios: r.get("total_cuota_servicios"),
        })
        .collect())
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct AlicuotaIvaRow {
    pub id: i64,
    pub codigo_arca: i32,
    pub descripcion: String,
    pub porcentaje: Decimal,
    pub vigente: bool,
}

pub async fn fiscal_listar_alicuotas_iva(pool: &MySqlPool) -> Result<Vec<AlicuotaIvaRow>> {
    let rows = sqlx::query(
        "SELECT id, codigo_arca, descripcion, porcentaje, vigente \
         FROM fiscal_alicuotaiva ORDER BY codigo_arca ASC",
    )
    .fetch_all(pool)
    .await?;
    Ok(rows
        .iter()
        .map(|r| AlicuotaIvaRow {
            id: r.get("id"),
            codigo_arca: r.get("codigo_arca"),
            descripcion: r.get("descripcion"),
            porcentaje: r.get("porcentaje"),
            vigente: r.get("vigente"),
        })
        .collect())
}

pub async fn fiscal_toggle_alicuota_iva(pool: &MySqlPool, id: i64, vigente: bool) -> Result<()> {
    sqlx::query("UPDATE fiscal_alicuotaiva SET vigente = ? WHERE id = ?")
        .bind(vigente)
        .bind(id)
        .execute(pool)
        .await?;
    Ok(())
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct JurisdiccionRow {
    pub id: i64,
    pub codigo: u16,
    pub nombre: String,
    pub alicuota_iibb: Decimal,
    pub activa: bool,
    pub nro_inscripcion: String,
}

pub async fn fiscal_listar_jurisdicciones(pool: &MySqlPool) -> Result<Vec<JurisdiccionRow>> {
    let rows = sqlx::query(
        "SELECT id, codigo, nombre, alicuota_iibb, activa, nro_inscripcion \
         FROM fiscal_jurisdiccion ORDER BY codigo ASC",
    )
    .fetch_all(pool)
    .await?;
    Ok(rows
        .iter()
        .map(|r| JurisdiccionRow {
            id: r.get("id"),
            codigo: r.get("codigo"),
            nombre: r.get("nombre"),
            alicuota_iibb: r.get("alicuota_iibb"),
            activa: r.get("activa"),
            nro_inscripcion: r.get("nro_inscripcion"),
        })
        .collect())
}

pub async fn fiscal_actualizar_jurisdiccion(
    pool: &MySqlPool,
    id: i64,
    alicuota_iibb: Decimal,
    activa: bool,
    nro_inscripcion: &str,
) -> Result<()> {
    sqlx::query(
        "UPDATE fiscal_jurisdiccion SET alicuota_iibb = ?, activa = ?, nro_inscripcion = ? WHERE id = ?",
    )
    .bind(alicuota_iibb)
    .bind(activa)
    .bind(nro_inscripcion.trim())
    .bind(id)
    .execute(pool)
    .await?;
    Ok(())
}

#[derive(Debug, Clone)]
pub struct ArcaConfigCert {
    pub cuit: String,
    pub punto_venta: u32,
    pub homologacion: bool,
    pub condicion_iva: String,
    pub cert_pem: String,
    pub key_pem: String,
}

pub async fn fiscal_get_arca_config(pool: &MySqlPool) -> Result<ArcaConfigCert> {
    let r = sqlx::query(
        "SELECT cuit, punto_venta_default, homologacion, condicion_iva, \
         COALESCE(CAST(cert_pem AS CHAR), '') AS cert_pem, \
         COALESCE(CAST(key_pem AS CHAR), '') AS key_pem \
         FROM fiscal_configuracionfiscal LIMIT 1",
    )
    .fetch_optional(pool)
    .await?
    .ok_or_else(|| anyhow::anyhow!("No hay ConfiguracionFiscal cargada"))?;

    Ok(ArcaConfigCert {
        cuit: r.get("cuit"),
        punto_venta: r.get("punto_venta_default"),
        homologacion: r.get("homologacion"),
        condicion_iva: r.get("condicion_iva"),
        cert_pem: r.get("cert_pem"),
        key_pem: r.get("key_pem"),
    })
}

pub async fn fiscal_registrar_comprobante_venta_cae(
    pool: &MySqlPool,
    tipo: i32,
    punto_venta: u32,
    numero: u64,
    fecha_emision: &str,
    tipo_doc_receptor: i32,
    nro_doc_receptor: &str,
    razon_social_receptor: &str,
    condicion_iva_receptor: &str,
    neto_gravado: Decimal,
    iva_21: Decimal,
    total: Decimal,
    cae: &str,
    cae_vto: Option<&str>,
    resultado: &str,
    pedido_id: Option<i64>,
    user_id: Option<i32>,
) -> Result<i64> {
    let res = sqlx::query(
        "INSERT INTO fiscal_comprobanteventa \
         (tipo, punto_venta, numero, fecha_emision, fecha_vto_pago, tipo_doc_receptor, \
          nro_doc_receptor, razon_social_receptor, condicion_iva_receptor, neto_gravado, \
          neto_no_gravado, exento, iva_27, iva_21, iva_105, iva_5, iva_25, \
          percepciones_iva, percepciones_iibb, percepciones_municipales, imp_internos, total, \
          cae, cae_vto, resultado, obs_arca, response_raw, anulado, created_at, created_by_id, \
          pedido_id, jurisdiccion_id) \
         VALUES (?, ?, ?, ?, NULL, ?, ?, ?, ?, ?, 0.00, 0.00, 0.00, ?, 0.00, 0.00, 0.00, \
                 0.00, 0.00, 0.00, 0.00, ?, ?, ?, ?, '', NULL, 0, NOW(6), ?, ?, NULL)",
    )
    .bind(tipo)
    .bind(punto_venta)
    .bind(numero)
    .bind(fecha_emision)
    .bind(tipo_doc_receptor)
    .bind(nro_doc_receptor.trim())
    .bind(razon_social_receptor.trim())
    .bind(condicion_iva_receptor.trim())
    .bind(neto_gravado)
    .bind(iva_21)
    .bind(total)
    .bind(cae.trim())
    .bind(cae_vto)
    .bind(resultado)
    .bind(user_id)
    .bind(pedido_id)
    .execute(pool)
    .await?;
    Ok(res.last_insert_id() as i64)
}
