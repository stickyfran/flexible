use rust_decimal::Decimal;

pub fn classify_model(title: &str) -> &'static str {
    let tl = title.to_lowercase();
    if ["blazer", "saco", "tapado", "camperon", "larga"]
        .iter()
        .any(|k| tl.contains(k))
    {
        return "Blazer / Saco / Tapado";
    }
    if ["talles grandes", "3xl", "4xl", "5xl", "6xl"]
        .iter()
        .any(|k| tl.contains(k))
    {
        return "Talles Grandes";
    }
    if ["aviadora", "bomber", "universitaria", "canguro"]
        .iter()
        .any(|k| tl.contains(k))
    {
        return "Aviadora / Bomber / Canguro";
    }
    if ["rocker", "ramon", "perfecto", "cruzada", "biker"]
        .iter()
        .any(|k| tl.contains(k))
    {
        return "Rockera / Ramones / Cruzada";
    }
    if ["moto", "race", "racer"].iter().any(|k| tl.contains(k)) {
        return "Moto / Racer";
    }
    "Clásica / Urbana / Lisa"
}

pub fn classify_segment(price: Decimal) -> &'static str {
    if price < Decimal::from(210_000) {
        return "PISO";
    }
    if price < Decimal::from(260_000) {
        return "MEDIO_BAJO";
    }
    if price < Decimal::from(350_000) {
        return "MEDIO";
    }
    if price < Decimal::from(500_000) {
        return "MEDIO_ALTO";
    }
    "LUJO"
}

pub fn known_seller_meta(upper_name: &str) -> Option<(&'static str, &'static str, bool)> {
    match upper_name {
        "CSB CREACIONES SOL B. S" | "CREACIONES SOL BELEN (CSB)" => {
            Some(("https://www.creacionessolbelen.com", "Lanús Oeste, PBA", true))
        }
        "ALMACUEROS" | "ALMA CUEROS" => Some(("https://almacueros.com.ar/", "Quilmes, PBA", false)),
        "DVCUEROS" | "DV (DVCUEROS)" => Some(("https://www.dvcueros.com", "Argentina", false)),
        "GUNSLEATHER" => Some(("https://cuerosgunsleather.mitiendanube.com", "Florida 658, CABA", false)),
        "LEATHER DEMONS" => Some(("https://www.demonsmachines.com", "Argentina", false)),
        "CARELICUEROS" => Some(("https://carelicueros.mitiendanube.com", "Argentina", false)),
        "CUEROSMICAMPO" => Some(("https://www.cuerosmicampo.com.ar", "Florida 886, CABA", false)),
        "BEWARE - LEATHER FACTORY" => Some(("", "Argentina", false)),
        "RGCUEROS" | "RG CUEROS" => Some(("https://www.rgcueros.com", "Microcentro, CABA", false)),
        "CUEROS ARMANDO" | "MARTINFEDERICOGUERRERO" => {
            Some(("https://www.cuerosarmando.com.ar", "Mendoza, Argentina", false))
        }
        "BENSIMON" => Some(("https://www.bensimon.com.ar", "Argentina", true)),
        "BRIGANTI" | "BRIGANTISHOP" | "BRIGANTI STORE" => {
            Some(("https://www.briganti.com.ar", "Argentina", true))
        }
        _ => None,
    }
}

pub fn normalize_seller_name(raw: Option<&str>) -> String {
    let name = raw.unwrap_or("").trim();
    let lower = name.to_lowercase();
    if name.is_empty() || lower == "no visible" || lower == "s/d" || lower == "-" {
        return "Sin identificar".to_string();
    }
    name.chars().take(160).collect()
}

fn find_mla_token(s: &str, allow_mlau: bool) -> Option<String> {
    let upper = s.to_uppercase();
    let bytes = upper.as_bytes();
    let mut i = 0;
    while i + 3 < bytes.len() {
        if &bytes[i..i + 3] == b"MLA" {
            let mut pos = i + 3;
            let is_u = allow_mlau && pos < bytes.len() && bytes[pos] == b'U';
            if is_u {
                pos += 1;
            } else if pos < bytes.len() && bytes[pos] == b'-' {
                pos += 1;
            }
            let digit_start = pos;
            while pos < bytes.len() && bytes[pos].is_ascii_digit() {
                pos += 1;
            }
            if pos > digit_start {
                return Some(upper[i..pos].to_string());
            }
        }
        i += 1;
    }
    None
}

pub fn extract_external_id(url: &str, raw_mla: &str) -> String {
    if !raw_mla.is_empty() {
        if let Some(m) = find_mla_token(raw_mla, false) {
            return m;
        }
    }
    if !url.is_empty() {
        if let Some(m) = find_mla_token(url, true) {
            return m;
        }
    }
    String::new()
}

pub fn parse_rating_and_opinions(calif_str: Option<&str>) -> (Option<Decimal>, i32) {
    let s = calif_str.unwrap_or("").trim();
    if s.is_empty() {
        return (None, 0);
    }
    let lower = s.to_lowercase();
    if lower.contains("sin") || lower == "s/d" {
        return (None, 0);
    }
    let mut rating = None;
    let bytes = s.as_bytes();
    let mut i = 0;
    while i < bytes.len() {
        if bytes[i].is_ascii_digit() {
            let start = i;
            while i < bytes.len() && bytes[i].is_ascii_digit() {
                i += 1;
            }
            if i + 1 < bytes.len() && (bytes[i] == b'.' || bytes[i] == b',') && bytes[i + 1].is_ascii_digit() {
                i += 1;
                while i < bytes.len() && bytes[i].is_ascii_digit() {
                    i += 1;
                }
            }
            let num_str = s[start..i].replace(',', ".");
            if let Ok(val) = num_str.parse::<Decimal>() {
                if val >= Decimal::ZERO && val <= Decimal::from(5) {
                    rating = Some(val.round_dp(2));
                }
            }
            break;
        }
        i += 1;
    }
    let mut opinions = 0;
    if let Some(open_idx) = s.find('(') {
        let rest = &s[open_idx + 1..];
        let digits: String = rest.chars().take_while(|c| c.is_ascii_digit()).collect();
        if let Ok(op) = digits.parse::<i32>() {
            opinions = op;
        }
    }
    (rating, opinions)
}

pub fn parse_ventas_min(ventas_str: Option<&str>) -> i32 {
    let s = ventas_str.unwrap_or("").trim();
    if s.is_empty() {
        return 0;
    }
    let mut i = 0;
    let bytes = s.as_bytes();
    while i < bytes.len() && !bytes[i].is_ascii_digit() {
        i += 1;
    }
    let start = i;
    while i < bytes.len() && bytes[i].is_ascii_digit() {
        i += 1;
    }
    if i > start {
        s[start..i].parse::<i32>().unwrap_or(0)
    } else {
        0
    }
}

pub fn parse_decimal_price_str(raw: &str) -> Decimal {
    let trimmed = raw.trim();
    if trimmed.is_empty() {
        return Decimal::ZERO;
    }
    if let Ok(d) = trimmed.parse::<Decimal>() {
        return d.round_dp(2);
    }
    let cleaned: String = trimmed
        .chars()
        .filter(|c| c.is_ascii_digit() || *c == '.' || *c == ',')
        .collect::<String>()
        .replace('.', "")
        .replace(',', ".");
    if cleaned.is_empty() {
        Decimal::ZERO
    } else {
        cleaned.parse::<Decimal>().unwrap_or(Decimal::ZERO).round_dp(2)
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use rust_decimal_macros::dec;

    #[test]
    fn test_classify_model_and_segment() {
        assert_eq!(
            classify_model("Campera Cuero Mujer Biker Cruzada"),
            "Rockera / Ramones / Cruzada"
        );
        assert_eq!(classify_model("Campera Lisa"), "Clásica / Urbana / Lisa");
        assert_eq!(classify_segment(dec!(199999)), "PISO");
        assert_eq!(classify_segment(dec!(260000)), "MEDIO");
        assert_eq!(classify_segment(dec!(550000)), "LUJO");
        assert_eq!(
            extract_external_id("https://articulo.mercadolibre.com.ar/MLA-123456789-campera", ""),
            "MLA-123456789"
        );
        assert_eq!(
            parse_rating_and_opinions(Some("4,8 (125)")),
            (Some(dec!(4.80)), 125)
        );
        assert_eq!(parse_ventas_min(Some("+500 vendidos")), 500);
        assert_eq!(parse_decimal_price_str("$ 249.990,50"), dec!(249990.50));
    }
}
