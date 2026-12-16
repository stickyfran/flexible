use chrono::{Datelike, Duration, Local, NaiveDate, Weekday};
use serde::{Deserialize, Serialize};

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct VencimientoConfig {
    pub cuit: String,
    pub es_monotributo: bool,
    pub nro_inscripcion_cm: String,
    pub tiene_caba: bool,
    pub tiene_gba: bool,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct VencimientoItem {
    pub nombre: String,
    pub periodo_fiscal: String,
    pub fecha_vto: NaiveDate,
    pub formulario: String,
    pub estado: String,
    pub dias_restantes: i64,
    pub icono: String,
    pub color: String,
    pub url_accion: Option<String>,
}

fn ultimo_digito_cuit(cuit: &str) -> usize {
    cuit.chars()
        .filter(|c| c.is_ascii_digit())
        .last()
        .and_then(|c| c.to_digit(10))
        .unwrap_or(0) as usize
}

fn days_in_month(anio: i32, mes: u32) -> u32 {
    let (next_y, next_m) = if mes == 12 { (anio + 1, 1) } else { (anio, mes + 1) };
    NaiveDate::from_ymd_opt(next_y, next_m, 1)
        .unwrap()
        .pred_opt()
        .unwrap()
        .day()
}

fn fecha_vencimiento(anio: i32, mes: u32, dia: u32) -> NaiveDate {
    let max_dia = days_in_month(anio, mes);
    let d = NaiveDate::from_ymd_opt(anio, mes, dia.min(max_dia)).unwrap();
    match d.weekday() {
        Weekday::Sat => d + Duration::days(2),
        Weekday::Sun => d + Duration::days(1),
        _ => d,
    }
}

pub fn calcular_vencimientos(
    periodo: &str,
    cfg: &VencimientoConfig,
    hoy: Option<NaiveDate>,
) -> Vec<VencimientoItem> {
    const VTO_IVA: [u32; 10] = [18, 18, 19, 19, 20, 20, 21, 21, 22, 22];
    const VTO_IIBB: [u32; 10] = [13, 13, 14, 14, 15, 15, 16, 16, 17, 17];
    const VTO_SIFERE: [u32; 10] = [15, 15, 16, 16, 17, 17, 18, 18, 19, 19];

    let digito = ultimo_digito_cuit(&cfg.cuit);
    let anio: i32 = periodo[..4].parse().unwrap_or(2026);
    let mes: u32 = periodo[5..].parse().unwrap_or(1);

    let (vto_anio, vto_mes) = if mes == 12 { (anio + 1, 1) } else { (anio, mes + 1) };
    let hoy = hoy.unwrap_or_else(|| Local::now().date_naive());

    let mut out = Vec::new();

    if !cfg.es_monotributo {
        out.push(VencimientoItem {
            nombre: "IVA (Libro IVA Digital)".into(),
            periodo_fiscal: periodo.into(),
            fecha_vto: fecha_vencimiento(vto_anio, vto_mes, VTO_IVA[digito]),
            formulario: "F.2002 / Libro IVA Digital".into(),
            estado: String::new(),
            dias_restantes: 0,
            icono: "fas fa-book".into(),
            color: "violet".into(),
            url_accion: Some("fiscal:libro_iva".into()),
        });
    }

    if cfg.tiene_caba {
        out.push(VencimientoItem {
            nombre: "IIBB CABA (AGIP)".into(),
            periodo_fiscal: periodo.into(),
            fecha_vto: fecha_vencimiento(vto_anio, vto_mes, VTO_IIBB[digito]),
            formulario: "VyP Web AGIP".into(),
            estado: String::new(),
            dias_restantes: 0,
            icono: "fas fa-building-columns".into(),
            color: "blue".into(),
            url_accion: Some("fiscal:sifere".into()),
        });
    }

    if cfg.tiene_gba {
        out.push(VencimientoItem {
            nombre: "IIBB Bs.As. (ARBA)".into(),
            periodo_fiscal: periodo.into(),
            fecha_vto: fecha_vencimiento(vto_anio, vto_mes, VTO_IIBB[digito]),
            formulario: "DDJJ Web ARBA".into(),
            estado: String::new(),
            dias_restantes: 0,
            icono: "fas fa-landmark".into(),
            color: "emerald".into(),
            url_accion: Some("fiscal:sifere".into()),
        });
    }

    if !cfg.nro_inscripcion_cm.is_empty() {
        out.push(VencimientoItem {
            nombre: "Convenio Multilateral (SIFERE)".into(),
            periodo_fiscal: periodo.into(),
            fecha_vto: fecha_vencimiento(vto_anio, vto_mes, VTO_SIFERE[digito]),
            formulario: "SI 6 / SIFERE Web".into(),
            estado: String::new(),
            dias_restantes: 0,
            icono: "fas fa-scale-balanced".into(),
            color: "pink".into(),
            url_accion: Some("fiscal:sifere".into()),
        });
    }

    if cfg.es_monotributo {
        out.push(VencimientoItem {
            nombre: "Monotributo (cuota mensual)".into(),
            periodo_fiscal: periodo.into(),
            fecha_vto: fecha_vencimiento(vto_anio, vto_mes, 20),
            formulario: "VEP / débito automático".into(),
            estado: String::new(),
            dias_restantes: 0,
            icono: "fas fa-receipt".into(),
            color: "amber".into(),
            url_accion: None,
        });
    }

    for v in &mut out {
        let delta = (v.fecha_vto - hoy).num_days();
        v.dias_restantes = delta;
        v.estado = if delta < 0 {
            "vencido".into()
        } else if delta <= 5 {
            "proximo".into()
        } else {
            "pendiente".into()
        };
    }

    out.sort_by_key(|v| v.fecha_vto);
    out
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn test_vencimientos_weekend_shift() {
        let cfg = VencimientoConfig {
            cuit: "20-12345678-4".into(),
            es_monotributo: false,
            nro_inscripcion_cm: "901-123".into(),
            tiene_caba: true,
            tiene_gba: true,
        };
        let items = calcular_vencimientos(
            "2026-11",
            &cfg,
            Some(NaiveDate::from_ymd_opt(2026, 12, 6).unwrap()),
        );
        assert_eq!(items.len(), 4);
        assert!(items.iter().all(|i| i.fecha_vto.weekday() != Weekday::Sat && i.fecha_vto.weekday() != Weekday::Sun));
    }
}
