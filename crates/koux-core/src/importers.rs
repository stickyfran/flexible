use chrono::NaiveDate;
use rust_decimal::Decimal;
use serde::{Deserialize, Serialize};
use std::collections::HashMap;

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct SircrebParsedRow {
    pub cuit_agente: String,
    pub fecha: NaiveDate,
    pub tipo_operacion: String,
    pub monto: Decimal,
    pub jurisdiccion_codigo: Option<u16>,
    pub razon_social_agente: String,
    pub regimen: String,
}

#[derive(Debug, Clone, Default, Serialize, Deserialize)]
pub struct SircrebParseResult {
    pub rows: Vec<SircrebParsedRow>,
    pub errores: Vec<String>,
}

pub fn limpiar_cuit(cuit: &str) -> String {
    cuit.chars().filter(|c| c.is_ascii_digit()).collect()
}

pub fn parsear_monto(monto_str: &str) -> Decimal {
    let mut s = monto_str.trim().replace('.', "").replace(',', ".");
    if let Some(pos) = s.rfind('.') {
        let head = s[..pos].replace('.', "");
        let tail = &s[pos..];
        s = format!("{head}{tail}");
    }
    s.parse::<Decimal>().map(|d| d.abs()).unwrap_or(Decimal::ZERO)
}

pub fn parsear_fecha(fecha_str: &str) -> Option<NaiveDate> {
    let s = fecha_str.trim();
    for fmt in ["%d/%m/%Y", "%d-%m-%Y", "%Y-%m-%d", "%d/%m/%y", "%Y%m%d"] {
        if let Ok(d) = NaiveDate::parse_from_str(s, fmt) {
            return Some(d);
        }
    }
    None
}

fn normalizar_header(h: &str) -> String {
    h.trim()
        .to_lowercase()
        .replace('á', "a")
        .replace('é', "e")
        .replace('í', "i")
        .replace('ó', "o")
        .replace('ú', "u")
        .replace('ñ', "n")
        .replace([' ', '/'], "_")
        .replace('.', "")
}

fn map_header(norm: &str) -> Option<&'static str> {
    match norm {
        "cuit" | "cuit_agente" => Some("cuit"),
        "fecha" | "fecha_retencion" | "fecha_percepcion" => Some("fecha"),
        "tipo" | "tipo_operacion" => Some("tipo"),
        "importe" | "monto" | "monto_retenido" => Some("importe"),
        "jurisdiccion" | "codigo_jurisdiccion" | "juris" | "provincia" => Some("jurisdiccion"),
        "descripcion" | "denominacion" | "razon_social" => Some("descripcion"),
        "concepto" => Some("concepto"),
        "regimen" => Some("regimen"),
        _ => None,
    }
}

pub fn parse_sircreb_csv(contenido: &str) -> SircrebParseResult {
    let mut out = SircrebParseResult::default();
    let trimmed = contenido.trim();
    if trimmed.is_empty() {
        return out;
    }

    let first_line = trimmed.lines().next().unwrap_or("");
    let sep = if first_line.contains(';') {
        b';'
    } else if first_line.contains(',') {
        b','
    } else if first_line.contains('\t') {
        b'\t'
    } else {
        b';'
    };

    let mut rdr = csv::ReaderBuilder::new()
        .delimiter(sep)
        .flexible(true)
        .from_reader(trimmed.as_bytes());

    let headers = match rdr.headers() {
        Ok(h) => h.clone(),
        Err(e) => {
            out.errores.push(format!("Error leyendo headers: {e}"));
            return out;
        }
    };

    let mut col_map: Vec<(usize, &'static str)> = Vec::new();
    for (idx, h) in headers.iter().enumerate() {
        if let Some(mapped) = map_header(&normalizar_header(h)) {
            col_map.push((idx, mapped));
        }
    }

    for (i, rec) in rdr.records().enumerate() {
        let row_num = i + 2;
        let rec = match rec {
            Ok(r) => r,
            Err(e) => {
                out.errores.push(format!("Fila {row_num}: {e}"));
                continue;
            }
        };

        let mut fields: HashMap<&'static str, &str> = HashMap::new();
        for &(idx, key) in &col_map {
            if let Some(val) = rec.get(idx) {
                fields.insert(key, val.trim());
            }
        }

        let cuit = limpiar_cuit(fields.get("cuit").copied().unwrap_or(""));
        let fecha = parsear_fecha(fields.get("fecha").copied().unwrap_or(""));
        let importe = parsear_monto(fields.get("importe").copied().unwrap_or("0"));

        let Some(fecha) = fecha else {
            out.errores
                .push(format!("Fila {row_num}: fecha inválida o faltante"));
            continue;
        };
        if importe == Decimal::ZERO {
            out.errores
                .push(format!("Fila {row_num}: importe cero o inválido"));
            continue;
        }

        let juris_codigo = fields
            .get("jurisdiccion")
            .and_then(|s| s.trim().parse::<u16>().ok());

        let tipo_raw = fields.get("tipo").copied().unwrap_or("").to_uppercase();
        let tipo_operacion = if tipo_raw.contains("PER") || tipo_raw == "P" || tipo_raw == "2" {
            "PER".to_string()
        } else {
            "RET".to_string()
        };

        let razon = fields
            .get("descripcion")
            .copied()
            .filter(|s| !s.is_empty())
            .unwrap_or("Entidad bancaria")
            .to_string();

        out.rows.push(SircrebParsedRow {
            cuit_agente: if cuit.is_empty() {
                "00000000000".into()
            } else {
                cuit
            },
            fecha,
            tipo_operacion,
            monto: importe,
            jurisdiccion_codigo: juris_codigo,
            razon_social_agente: razon,
            regimen: fields.get("regimen").copied().unwrap_or("").to_string(),
        });
    }

    out
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct MisRetencionesParsedRow {
    pub tipo_impuesto: String,
    pub regimen: String,
    pub tipo_operacion: String,
    pub cuit_agente: String,
    pub razon_social_agente: String,
    pub fecha: NaiveDate,
    pub comprobante_nro: String,
    pub monto: Decimal,
}

#[derive(Debug, Clone, Default, Serialize, Deserialize)]
pub struct MisRetencionesParseResult {
    pub rows: Vec<MisRetencionesParsedRow>,
    pub errores: Vec<String>,
}

fn map_impuesto_arca(raw: &str) -> Option<&'static str> {
    match raw.trim().to_uppercase().as_str() {
        "767" | "IVA" => Some("IVA"),
        "217" | "GANANCIAS" => Some("GAN"),
        "218" | "219" | "SUSS" => Some("SUSS"),
        _ => None,
    }
}

fn map_tipo_op_arca(raw: &str) -> &'static str {
    match raw.trim().to_uppercase().as_str() {
        "2" | "P" | "PERCEPCION" => "PER",
        _ => "RET",
    }
}

pub fn parse_mis_retenciones_csv(contenido: &str) -> MisRetencionesParseResult {
    let mut out = MisRetencionesParseResult::default();
    let trimmed = contenido.trim();
    if trimmed.is_empty() {
        return out;
    }

    let first_line = trimmed.lines().next().unwrap_or("");
    let sep = if first_line.contains(';') {
        b';'
    } else if first_line.contains(',') {
        b','
    } else if first_line.contains('\t') {
        b'\t'
    } else {
        b';'
    };

    let mut rdr = csv::ReaderBuilder::new()
        .delimiter(sep)
        .flexible(true)
        .from_reader(trimmed.as_bytes());

    let headers = match rdr.headers() {
        Ok(h) => h.clone(),
        Err(e) => {
            out.errores.push(format!("Error leyendo headers: {e}"));
            return out;
        }
    };

    let norm_headers: Vec<String> = headers.iter().map(normalizar_header).collect();
    let find_col = |keys: &[&str]| -> Option<usize> {
        norm_headers
            .iter()
            .position(|h| keys.iter().any(|k| h.contains(k)))
    };

    let idx_imp = find_col(&["impuesto"]);
    let idx_reg = find_col(&["regimen"]);
    let idx_top = find_col(&["tipo_operacion", "tipo"]);
    let idx_cuit = find_col(&["cuit"]);
    let idx_denom = find_col(&["denominacion", "razon_social"]);
    let idx_fecha = find_col(&["fecha"]);
    let idx_cbte = find_col(&["comprobante"]);
    let idx_monto = find_col(&["monto", "importe"]);

    for (i, rec) in rdr.records().enumerate() {
        let row_num = i + 2;
        let rec = match rec {
            Ok(r) => r,
            Err(e) => {
                out.errores.push(format!("Fila {row_num}: {e}"));
                continue;
            }
        };

        let get = |idx: Option<usize>| -> &str {
            idx.and_then(|j| rec.get(j)).unwrap_or("").trim()
        };

        let Some(tipo_impuesto) = map_impuesto_arca(get(idx_imp)) else {
            out.errores
                .push(format!("Fila {row_num}: impuesto desconocido '{}'", get(idx_imp)));
            continue;
        };
        let Some(fecha) = parsear_fecha(get(idx_fecha)) else {
            out.errores.push(format!("Fila {row_num}: fecha inválida"));
            continue;
        };
        let monto = parsear_monto(get(idx_monto));
        if monto == Decimal::ZERO {
            out.errores.push(format!("Fila {row_num}: monto cero"));
            continue;
        }

        out.rows.push(MisRetencionesParsedRow {
            tipo_impuesto: tipo_impuesto.to_string(),
            regimen: get(idx_reg).to_string(),
            tipo_operacion: map_tipo_op_arca(get(idx_top)).to_string(),
            cuit_agente: limpiar_cuit(get(idx_cuit)),
            razon_social_agente: get(idx_denom).to_string(),
            fecha,
            comprobante_nro: get(idx_cbte).to_string(),
            monto,
        });
    }

    out
}

#[cfg(test)]
mod tests {
    use super::*;
    use rust_decimal_macros::dec;

    #[test]
    fn test_parse_sircreb_csv() {
        let sample = "CUIT Agente;Fecha;Tipo;Importe;Jurisdicción;Denominación\n\
                      30-50001091-2;15/11/2026;RET;1.234,56;901;BANCO GALICIA\n\
                      30-50000173-5;16/11/2026;PER;500,00;902;BANCO NACION\n";
        let res = parse_sircreb_csv(sample);
        assert!(res.errores.is_empty(), "{:?}", res.errores);
        assert_eq!(res.rows.len(), 2);
        assert_eq!(res.rows[0].cuit_agente, "30500010912");
        assert_eq!(res.rows[0].monto, dec!(1234.56));
        assert_eq!(res.rows[0].jurisdiccion_codigo, Some(901));
        assert_eq!(res.rows[1].tipo_operacion, "PER");
    }

    #[test]
    fn test_parse_mis_retenciones_csv() {
        let sample = "Impuesto;Régimen;Tipo Operacion;CUIT Agente;Denominación;Fecha Ret/Perc;Comprobante;Monto Ret/Perc\n\
                      767;493;1;30-50001091-2;GALICIA SA;10/11/2026;0001-00009999;4.500,25\n\
                      217;78;2;30-60000000-1;PROVEEDOR SRL;12/11/2026;0002-00000001;1200,00\n";
        let res = parse_mis_retenciones_csv(sample);
        assert!(res.errores.is_empty(), "{:?}", res.errores);
        assert_eq!(res.rows.len(), 2);
        assert_eq!(res.rows[0].tipo_impuesto, "IVA");
        assert_eq!(res.rows[0].tipo_operacion, "RET");
        assert_eq!(res.rows[0].monto, dec!(4500.25));
        assert_eq!(res.rows[1].tipo_impuesto, "GAN");
        assert_eq!(res.rows[1].tipo_operacion, "PER");
    }
}
