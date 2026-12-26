pub mod arca;
pub mod auth;
pub mod competencia;
pub mod fiscal;
pub mod importers;
pub mod libro_iva;
pub mod pdf;
pub mod pricing;
pub mod vencimientos;

/// Parsea montos en formato argentino o estándar sin corromper decimales por un factor de 100×.
/// Ejemplos:
/// - `"1500.50"` -> `1500.50`
/// - `"1.500,50"` -> `1500.50`
/// - `"15.000"` -> `15000`
/// - `"1.500.000"` -> `1500000`
/// - `"1500,5"` -> `1500.5`
/// - `"$ 1.250,75"` -> `1250.75`
pub fn parse_ars_decimal(raw: &str) -> Option<rust_decimal::Decimal> {
    let mut s = raw
        .trim()
        .replace('$', "")
        .replace(' ', "")
        .replace('\u{00a0}', "");
    if s.is_empty() {
        return None;
    }

    let neg = if let Some(rest) = s.strip_prefix('-') {
        s = rest.to_string();
        true
    } else if let Some(rest) = s.strip_prefix('+') {
        s = rest.to_string();
        false
    } else {
        false
    };

    if s.is_empty() {
        return None;
    }

    let has_dot = s.contains('.');
    let has_comma = s.contains(',');

    let normalized = if has_dot && has_comma {
        let last_dot = s.rfind('.').unwrap_or(0);
        let last_comma = s.rfind(',').unwrap_or(0);
        if last_comma > last_dot {
            // Formato AR: 1.500,50
            s.replace('.', "").replace(',', ".")
        } else {
            // Formato US: 1,500.50
            s.replace(',', "")
        }
    } else if has_comma {
        if s.matches(',').count() == 1 {
            s.replace(',', ".")
        } else {
            s.replace(',', "")
        }
    } else if has_dot {
        if s.matches('.').count() > 1 {
            s.replace('.', "")
        } else if let Some((izq, der)) = s.split_once('.') {
            if der.len() == 3 && !izq.is_empty() && izq.len() <= 3 && izq != "0" {
                format!("{izq}{der}")
            } else {
                s
            }
        } else {
            s
        }
    } else {
        s
    };

    let signed = if neg {
        format!("-{normalized}")
    } else {
        normalized
    };
    signed.parse::<rust_decimal::Decimal>().ok()
}

#[cfg(test)]
mod tests {
    use super::parse_ars_decimal;
    use rust_decimal_macros::dec;

    #[test]
    fn test_parse_ars_decimal() {
        assert_eq!(parse_ars_decimal("1500.50"), Some(dec!(1500.50)));
        assert_eq!(parse_ars_decimal("1.500,50"), Some(dec!(1500.50)));
        assert_eq!(parse_ars_decimal("15.000"), Some(dec!(15000)));
        assert_eq!(parse_ars_decimal("1.500.000"), Some(dec!(1500000)));
        assert_eq!(parse_ars_decimal("1500,5"), Some(dec!(1500.5)));
        assert_eq!(parse_ars_decimal("25000"), Some(dec!(25000)));
        assert_eq!(parse_ars_decimal("1500.00"), Some(dec!(1500.00)));
        assert_eq!(parse_ars_decimal("$ 1.250,75"), Some(dec!(1250.75)));
        assert_eq!(parse_ars_decimal("0.50"), Some(dec!(0.50)));
        assert_eq!(parse_ars_decimal("-1.200,50"), Some(dec!(-1200.50)));
        assert_eq!(parse_ars_decimal("1,500.25"), Some(dec!(1500.25)));
        assert_eq!(parse_ars_decimal(""), None);
    }
}
