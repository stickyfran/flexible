use rust_decimal::prelude::ToPrimitive;
use rust_decimal::Decimal;
use serde::{Deserialize, Serialize};

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct CanalMarginResult {
    pub pvp: Decimal,
    pub costo_base: Decimal,
    pub comision_monto: Decimal,
    pub margen_neto: Decimal,
    pub margen_pct: Decimal,
    pub be_roas: Option<Decimal>,
}

/// Calcula margen neto y Break-Even ROAS dado PVP, costo base y % de comisión/retención total.
pub fn calcular_margen_canal(
    pvp: Decimal,
    costo_base: Decimal,
    tasa_descuentos_canal: Decimal,
) -> CanalMarginResult {
    let comision_monto = (pvp * tasa_descuentos_canal).round_dp(2);
    let margen_neto = (pvp - costo_base - comision_monto).round_dp(2);
    let margen_pct = if pvp > Decimal::ZERO {
        ((margen_neto / pvp) * Decimal::from(100)).round_dp(2)
    } else {
        Decimal::ZERO
    };
    let be_roas = if margen_neto > Decimal::ZERO {
        Some((pvp / margen_neto).round_dp(2))
    } else {
        None
    };
    CanalMarginResult {
        pvp,
        costo_base,
        comision_monto,
        margen_neto,
        margen_pct,
        be_roas,
    }
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct PrecioObjetivoResult {
    pub costo_base_produccion_ars: Decimal,
    pub margen_pretendido_pct: Decimal,
    pub comision_canal_pct: Decimal,
    pub precio_venta_sugerido_ars: Decimal,
    pub precio_redondeado_comercial_ars: Decimal,
    pub ganancia_estimada_por_unidad_ars: Decimal,
}

pub fn mkt_calculadora_precio_objetivo(
    costo_total_unitario: Decimal,
    margen_deseado_pct: Decimal,
    comision_canal_pct: Decimal,
) -> std::result::Result<PrecioObjetivoResult, String> {
    let hundred = Decimal::from(100);
    let margen = margen_deseado_pct / hundred;
    let comision = comision_canal_pct / hundred;
    let divisor = Decimal::ONE - margen - comision;
    if divisor <= Decimal::ZERO {
        return Err("La suma de margen pretendido y comisión de canal no puede ser >= 100%.".to_string());
    }
    let pvp_sugerido = costo_total_unitario / divisor;
    let ganancia_neta = (pvp_sugerido * (Decimal::ONE - comision)) - costo_total_unitario;
    let miles = (pvp_sugerido / Decimal::from(1000))
        .trunc()
        .to_i64()
        .unwrap_or(0);
    let redondeado = Decimal::from(miles * 1000 + 990);

    Ok(PrecioObjetivoResult {
        costo_base_produccion_ars: costo_total_unitario.round_dp(2),
        margen_pretendido_pct: margen_deseado_pct.round_dp(2),
        comision_canal_pct: comision_canal_pct.round_dp(2),
        precio_venta_sugerido_ars: pvp_sugerido.round_dp(2),
        precio_redondeado_comercial_ars: redondeado.round_dp(2),
        ganancia_estimada_por_unidad_ars: ganancia_neta.round_dp(2),
    })
}

#[cfg(test)]
mod tests {
    use super::*;
    use rust_decimal_macros::dec;

    #[test]
    fn test_margen_and_be_roas() {
        let r = calcular_margen_canal(dec!(100000), dec!(40000), dec!(0.20));
        assert_eq!(r.comision_monto, dec!(20000.00));
        assert_eq!(r.margen_neto, dec!(40000.00));
        assert_eq!(r.margen_pct, dec!(40.00));
        assert_eq!(r.be_roas, Some(dec!(2.50)));
    }

    #[test]
    fn test_precio_objetivo() {
        let r = mkt_calculadora_precio_objetivo(dec!(55000), dec!(45), dec!(0)).unwrap();
        assert_eq!(r.precio_venta_sugerido_ars, dec!(100000.00));
        assert_eq!(r.precio_redondeado_comercial_ars, dec!(100990.00));
        assert_eq!(r.ganancia_estimada_por_unidad_ars, dec!(45000.00));
    }
}
