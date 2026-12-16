use rust_decimal::{Decimal, RoundingStrategy};
use serde::{Deserialize, Serialize};

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct JurisdiccionInput {
    pub id: i64,
    pub codigo: u16,
    pub nombre: String,
    pub alicuota_iibb: Decimal,
    pub ingresos: Decimal,
    pub pagos_cuenta: Decimal,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct ProrrateoJurisdiccion {
    pub codigo: u16,
    pub nombre: String,
    pub ingresos: Decimal,
    pub coeficiente: Decimal,
    pub base_imponible: Decimal,
    pub alicuota: Decimal,
    pub impuesto: Decimal,
    pub pagos_cuenta: Decimal,
    pub saldo: Decimal,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct ProrrateoResumen {
    pub periodo: String,
    pub jurisdicciones: Vec<ProrrateoJurisdiccion>,
    pub ingresos_total: Decimal,
    pub sin_jurisdiccion: Decimal,
    pub total_impuesto: Decimal,
    pub total_pagos_cuenta: Decimal,
    pub total_saldo: Decimal,
    pub nro_inscripcion_cm: String,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct SifereRetencionRow {
    pub cuit_agente: String,
    pub fecha_ddmmyyyy: String,
    pub comprobante_nro: String,
    pub monto: Decimal,
    pub codigo_jurisdiccion: Option<u16>,
    pub tipo_operacion: String,
}

/// Replica exacta de `fiscal/exports/sifere.py::generar_sifere`
pub fn generar_sifere(rows: &[SifereRetencionRow]) -> String {
    let mut lineas = Vec::with_capacity(rows.len());
    for r in rows {
        let cuit_clean = r.cuit_agente.replace('-', "");
        let cuit = pad_trunc(&cuit_clean, 11);
        let constancia = pad_trunc(&r.comprobante_nro, 16);
        let nro_cbte = pad_trunc(&r.comprobante_nro, 20);
        let importe = format!("{:011.2}", r.monto.abs());
        let juris = match r.codigo_jurisdiccion {
            Some(c) => format!("{c:03}"),
            None => "000".to_string(),
        };
        let tipo_rp = if r.tipo_operacion == "RET" { 'R' } else { 'P' };
        lineas.push(format!(
            "{cuit}{}0001{constancia}FA{nro_cbte}{importe}{juris}{tipo_rp}",
            r.fecha_ddmmyyyy
        ));
    }
    lineas.join("\r\n")
}

fn pad_trunc(s: &str, width: usize) -> String {
    let mut out: String = s.chars().take(width).collect();
    let len = out.chars().count();
    if len < width {
        out.extend(std::iter::repeat_n(' ', width - len));
    }
    out
}

/// Replica exacta de `fiscal/exports/sifere.py::calcular_prorrateo_iibb`
pub fn calcular_prorrateo_iibb(
    periodo: &str,
    jurisdicciones_in: &[JurisdiccionInput],
    sin_jurisdiccion: Decimal,
    nro_inscripcion_cm: String,
) -> ProrrateoResumen {
    let ingresos_juris_sum: Decimal = jurisdicciones_in.iter().map(|j| j.ingresos).sum();
    let ingresos_total = ingresos_juris_sum + sin_jurisdiccion;

    let mut jurisdicciones = Vec::with_capacity(jurisdicciones_in.len());
    let mut total_impuesto = Decimal::ZERO;
    let mut total_pagos_cuenta = Decimal::ZERO;
    let mut total_saldo = Decimal::ZERO;

    for j in jurisdicciones_in {
        let coef = if ingresos_total > Decimal::ZERO {
            (j.ingresos / ingresos_total)
                .round_dp_with_strategy(4, RoundingStrategy::MidpointNearestEven)
        } else {
            Decimal::ZERO
        };

        let base_imponible = j.ingresos;
        let impuesto = (base_imponible * j.alicuota_iibb)
            .round_dp_with_strategy(2, RoundingStrategy::MidpointNearestEven);
        let saldo = impuesto - j.pagos_cuenta;

        total_impuesto += impuesto;
        total_pagos_cuenta += j.pagos_cuenta;
        total_saldo += saldo;

        jurisdicciones.push(ProrrateoJurisdiccion {
            codigo: j.codigo,
            nombre: j.nombre.clone(),
            ingresos: j.ingresos.round_dp(2),
            coeficiente: coef,
            base_imponible: base_imponible.round_dp(2),
            alicuota: j.alicuota_iibb,
            impuesto,
            pagos_cuenta: j.pagos_cuenta.round_dp(2),
            saldo,
        });
    }

    ProrrateoResumen {
        periodo: periodo.to_string(),
        jurisdicciones,
        ingresos_total: ingresos_total.round_dp(2),
        sin_jurisdiccion: sin_jurisdiccion.round_dp(2),
        total_impuesto: total_impuesto.round_dp(2),
        total_pagos_cuenta: total_pagos_cuenta.round_dp(2),
        total_saldo: total_saldo.round_dp(2),
        nro_inscripcion_cm,
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use rust_decimal_macros::dec;

    #[test]
    fn test_prorrateo_basic() {
        let res = calcular_prorrateo_iibb(
            "2026-11",
            &[
                JurisdiccionInput {
                    id: 1,
                    codigo: 901,
                    nombre: "CABA".into(),
                    alicuota_iibb: dec!(0.0300),
                    ingresos: dec!(1500000.00),
                    pagos_cuenta: dec!(10000.00),
                },
                JurisdiccionInput {
                    id: 2,
                    codigo: 902,
                    nombre: "PBA".into(),
                    alicuota_iibb: dec!(0.0350),
                    ingresos: dec!(500000.00),
                    pagos_cuenta: dec!(0.00),
                },
            ],
            dec!(244900.00),
            "901-123456-7".into(),
        );
        assert_eq!(res.ingresos_total, dec!(2244900.00));
        assert_eq!(res.jurisdicciones[0].impuesto, dec!(45000.00));
        assert_eq!(res.jurisdicciones[0].saldo, dec!(35000.00));
        assert_eq!(res.total_impuesto, dec!(62500.00));
    }

    #[test]
    fn test_sifere_format_length() {
        let out = generar_sifere(&[SifereRetencionRow {
            cuit_agente: "30-71234567-9".into(),
            fecha_ddmmyyyy: "15/11/2026".into(),
            comprobante_nro: "0001-00000123".into(),
            monto: dec!(1234.56),
            codigo_jurisdiccion: Some(901),
            tipo_operacion: "RET".into(),
        }]);
        // 11 + 10 + 4 + 16 + 1 + 1 + 20 + 11 + 3 + 1 = 78 chars
        assert_eq!(out.len(), 78);
        assert!(out.starts_with("3071234567915/11/20260001"));
        assert!(out.ends_with("00001234.56901R"));
    }
}
