use chrono::NaiveDate;
use rust_decimal::{Decimal, RoundingStrategy};
use serde::{Deserialize, Serialize};

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct ComprobanteVentaRow {
    pub fecha_emision: NaiveDate,
    pub fecha_vto_pago: Option<NaiveDate>,
    pub tipo: i32,
    pub punto_venta: u32,
    pub numero: u64,
    pub tipo_doc_receptor: i32,
    pub nro_doc_receptor: String,
    pub razon_social_receptor: String,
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
    pub percepciones_municipales: Decimal,
    pub imp_internos: Decimal,
    pub total: Decimal,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct ComprobanteCompraRow {
    pub fecha_emision: NaiveDate,
    pub tipo: i32,
    pub punto_venta: u32,
    pub numero: u64,
    pub cuit_emisor: String,
    pub razon_social_emisor: String,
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
    pub total: Decimal,
    pub credito_fiscal_computable: bool,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct LibroIvaVentasTxt {
    pub cbte: String,
    pub alic: String,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct LibroIvaComprasTxt {
    pub cbte: String,
    pub alic: String,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct LibroIvaPreviewStats {
    pub cantidad: i64,
    pub total: Option<Decimal>,
    pub total_iva_21: Option<Decimal>,
    pub total_iva_105: Option<Decimal>,
    pub total_iva_27: Option<Decimal>,
    pub total_neto: Option<Decimal>,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct LibroIvaPreview {
    pub periodo: String,
    pub ventas: LibroIvaPreviewStats,
    pub compras: LibroIvaPreviewStats,
    pub debito_fiscal: Decimal,
    pub credito_fiscal: Decimal,
    pub saldo_iva: Decimal,
}

const IVA_CAMPOS: &[(usize, i32, &str)] = &[
    (0, 5, "21.00"),
    (1, 4, "10.50"),
    (2, 6, "27.00"),
    (3, 8, "5.00"),
    (4, 9, "2.50"),
];

fn iva_val_venta(c: &ComprobanteVentaRow, idx: usize) -> Decimal {
    match idx {
        0 => c.iva_21,
        1 => c.iva_105,
        2 => c.iva_27,
        3 => c.iva_5,
        4 => c.iva_25,
        _ => Decimal::ZERO,
    }
}

fn iva_val_compra(c: &ComprobanteCompraRow, idx: usize) -> Decimal {
    match idx {
        0 => c.iva_21,
        1 => c.iva_105,
        2 => c.iva_27,
        3 => c.iva_5,
        4 => c.iva_25,
        _ => Decimal::ZERO,
    }
}

fn fmt_importe(valor: Decimal, longitud: usize) -> String {
    let s = format!("{:.2}", valor.abs());
    format!("{s:0>longitud$}")
}

fn fmt_num_i32(valor: i32, longitud: usize) -> String {
    let s = valor.to_string();
    format!("{s:0>longitud$}")
}

fn fmt_num_u64(valor: u64, longitud: usize) -> String {
    let s = valor.to_string();
    format!("{s:0>longitud$}")
}

fn fmt_alfa(valor: &str, longitud: usize) -> String {
    let mut out: String = valor.chars().take(longitud).collect();
    let len = out.chars().count();
    if len < longitud {
        out.extend(std::iter::repeat_n(' ', longitud - len));
    }
    out
}

fn fmt_fecha(fecha: Option<NaiveDate>) -> String {
    match fecha {
        Some(d) => d.format("%Y%m%d").to_string(),
        None => "00000000".to_string(),
    }
}

fn codigo_operacion(neto_gravado: Decimal, exento: Decimal, neto_no_gravado: Decimal) -> char {
    if neto_gravado > Decimal::ZERO {
        ' '
    } else if exento > Decimal::ZERO {
        'E'
    } else if neto_no_gravado > Decimal::ZERO {
        'N'
    } else {
        ' '
    }
}

pub fn generar_libro_iva_ventas(comprobantes: &[ComprobanteVentaRow]) -> LibroIvaVentasTxt {
    let mut lineas_cbte = Vec::with_capacity(comprobantes.len());
    let mut lineas_alic = Vec::new();

    for c in comprobantes {
        let mut cant_alic = 0usize;
        for &(idx, _, _) in IVA_CAMPOS {
            if iva_val_venta(c, idx) > Decimal::ZERO {
                cant_alic += 1;
            }
        }
        if cant_alic == 0 && c.neto_gravado > Decimal::ZERO {
            cant_alic = 1;
        }

        let cod_op = codigo_operacion(c.neto_gravado, c.exento, c.neto_no_gravado);
        let otros_tributos =
            c.percepciones_iva + c.percepciones_iibb + c.percepciones_municipales + c.imp_internos;

        lineas_cbte.push(format!(
            "{}{}{}{}{}{}{}{}{}{}{}{}{}{}{}{}{}{}{}{}{}",
            fmt_fecha(Some(c.fecha_emision)),
            fmt_num_i32(c.tipo, 3),
            fmt_num_u64(u64::from(c.punto_venta), 5),
            fmt_num_u64(c.numero, 20),
            fmt_num_u64(c.numero, 20),
            fmt_num_i32(c.tipo_doc_receptor, 2),
            fmt_alfa(&c.nro_doc_receptor, 20),
            fmt_alfa(&c.razon_social_receptor, 30),
            fmt_importe(c.total, 15),
            fmt_importe(c.neto_no_gravado, 15),
            fmt_importe(Decimal::ZERO, 15),
            fmt_importe(c.exento, 15),
            fmt_importe(c.percepciones_iibb, 15),
            fmt_importe(c.percepciones_municipales, 15),
            fmt_importe(c.imp_internos, 15),
            "PES",
            "0001000000",
            cant_alic,
            cod_op,
            fmt_importe(otros_tributos, 15),
            fmt_fecha(c.fecha_vto_pago),
        ));

        let mut alic_for_c = Vec::new();
        for &(idx, codigo, pct_str) in IVA_CAMPOS {
            let iva_monto = iva_val_venta(c, idx);
            if iva_monto > Decimal::ZERO {
                let pct: Decimal = pct_str.parse().unwrap();
                let neto = (iva_monto * Decimal::from(100) / pct)
                    .round_dp_with_strategy(2, RoundingStrategy::MidpointNearestEven);
                alic_for_c.push(format!(
                    "{}{}{}{}{}{}",
                    fmt_num_i32(c.tipo, 3),
                    fmt_num_u64(u64::from(c.punto_venta), 5),
                    fmt_num_u64(c.numero, 20),
                    fmt_importe(neto, 15),
                    fmt_num_i32(codigo, 4),
                    fmt_importe(iva_monto, 15),
                ));
            }
        }
        if alic_for_c.is_empty() && c.neto_gravado > Decimal::ZERO {
            alic_for_c.push(format!(
                "{}{}{}{}{}{}",
                fmt_num_i32(c.tipo, 3),
                fmt_num_u64(u64::from(c.punto_venta), 5),
                fmt_num_u64(c.numero, 20),
                fmt_importe(c.neto_gravado, 15),
                fmt_num_i32(3, 4),
                fmt_importe(Decimal::ZERO, 15),
            ));
        }
        lineas_alic.extend(alic_for_c);
    }

    LibroIvaVentasTxt {
        cbte: lineas_cbte.join("\r\n"),
        alic: lineas_alic.join("\r\n"),
    }
}

pub fn generar_libro_iva_compras(comprobantes: &[ComprobanteCompraRow]) -> LibroIvaComprasTxt {
    let mut lineas_cbte = Vec::with_capacity(comprobantes.len());
    let mut lineas_alic = Vec::new();

    for c in comprobantes {
        let mut cant_alic = 0usize;
        for &(idx, _, _) in IVA_CAMPOS {
            if iva_val_compra(c, idx) > Decimal::ZERO {
                cant_alic += 1;
            }
        }
        if cant_alic == 0 && c.neto_gravado > Decimal::ZERO {
            cant_alic = 1;
        }

        let cod_op = codigo_operacion(c.neto_gravado, c.exento, c.neto_no_gravado);
        let otros_tributos = c.percepciones_iva + c.percepciones_iibb;
        let credito = if c.credito_fiscal_computable { '0' } else { '1' };

        lineas_cbte.push(format!(
            "{}{}{}{}{}{}{}{}{}{}{}{}{}{}{}{}{}{}{}{}{}{}{}{}",
            fmt_fecha(Some(c.fecha_emision)),
            fmt_num_i32(c.tipo, 3),
            fmt_num_u64(u64::from(c.punto_venta), 5),
            fmt_num_u64(c.numero, 20),
            "                ",
            fmt_num_i32(80, 2),
            fmt_alfa(&c.cuit_emisor, 20),
            fmt_alfa(&c.razon_social_emisor, 30),
            fmt_importe(c.total, 15),
            fmt_importe(c.neto_no_gravado, 15),
            fmt_importe(c.exento, 15),
            fmt_importe(c.percepciones_iva, 15),
            fmt_importe(c.percepciones_iibb, 15),
            fmt_importe(Decimal::ZERO, 15),
            fmt_importe(Decimal::ZERO, 15),
            "PES",
            "0001000000",
            cant_alic,
            cod_op,
            credito,
            fmt_importe(otros_tributos, 15),
            fmt_num_i32(0, 11),
            fmt_alfa("", 30),
            fmt_importe(Decimal::ZERO, 15),
        ));

        let mut alic_for_c = Vec::new();
        for &(idx, codigo, pct_str) in IVA_CAMPOS {
            let iva_monto = iva_val_compra(c, idx);
            if iva_monto > Decimal::ZERO {
                let pct: Decimal = pct_str.parse().unwrap();
                let neto = (iva_monto * Decimal::from(100) / pct)
                    .round_dp_with_strategy(2, RoundingStrategy::MidpointNearestEven);
                alic_for_c.push(format!(
                    "{}{}{}{}{}{}{}{}",
                    fmt_num_i32(c.tipo, 3),
                    fmt_num_u64(u64::from(c.punto_venta), 5),
                    fmt_num_u64(c.numero, 20),
                    fmt_num_i32(80, 2),
                    fmt_alfa(&c.cuit_emisor, 20),
                    fmt_importe(neto, 15),
                    fmt_num_i32(codigo, 4),
                    fmt_importe(iva_monto, 15),
                ));
            }
        }
        if alic_for_c.is_empty() && c.neto_gravado > Decimal::ZERO {
            alic_for_c.push(format!(
                "{}{}{}{}{}{}{}{}",
                fmt_num_i32(c.tipo, 3),
                fmt_num_u64(u64::from(c.punto_venta), 5),
                fmt_num_u64(c.numero, 20),
                fmt_num_i32(80, 2),
                fmt_alfa(&c.cuit_emisor, 20),
                fmt_importe(c.neto_gravado, 15),
                fmt_num_i32(3, 4),
                fmt_importe(Decimal::ZERO, 15),
            ));
        }
        lineas_alic.extend(alic_for_c);
    }

    LibroIvaComprasTxt {
        cbte: lineas_cbte.join("\r\n"),
        alic: lineas_alic.join("\r\n"),
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use rust_decimal_macros::dec;

    #[test]
    fn test_ventas_line_lengths() {
        let txt = generar_libro_iva_ventas(&[ComprobanteVentaRow {
            fecha_emision: NaiveDate::from_ymd_opt(2026, 11, 10).unwrap(),
            fecha_vto_pago: None,
            tipo: 6,
            punto_venta: 1,
            numero: 42,
            tipo_doc_receptor: 96,
            nro_doc_receptor: "30123456".into(),
            razon_social_receptor: "CONSUMIDOR FINAL".into(),
            neto_gravado: dec!(100000.00),
            neto_no_gravado: Decimal::ZERO,
            exento: Decimal::ZERO,
            iva_27: Decimal::ZERO,
            iva_21: dec!(21000.00),
            iva_105: Decimal::ZERO,
            iva_5: Decimal::ZERO,
            iva_25: Decimal::ZERO,
            percepciones_iva: Decimal::ZERO,
            percepciones_iibb: Decimal::ZERO,
            percepciones_municipales: Decimal::ZERO,
            imp_internos: Decimal::ZERO,
            total: dec!(121000.00),
        }]);
        assert_eq!(txt.cbte.chars().count(), 251);
        assert_eq!(txt.alic.chars().count(), 62);
    }
}
