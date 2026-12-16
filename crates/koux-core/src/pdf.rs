use rust_decimal::Decimal;
use serde::{Deserialize, Serialize};
use std::path::Path;
use std::process::Command;

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct FacturaPdfData {
    pub emisor_razon_social: String,
    pub emisor_cuit: String,
    pub tipo_comprobante: String,
    pub punto_venta: u32,
    pub numero: u64,
    pub fecha_emision: String,
    pub receptor_nombre: String,
    pub receptor_doc: String,
    pub total_ars: Decimal,
    pub cae: Option<String>,
}

/// Genera la URL oficial del QR AFIP RG 4892 (`https://www.afip.gob.ar/fe/qr/?p=...`).
pub fn render_afip_qr_url(
    fecha: &str,
    cuit: u64,
    pto_vta: u32,
    tipo_cmp: i32,
    nro_cmp: u64,
    importe: Decimal,
    cae: &str,
) -> String {
    use base64::Engine;
    let payload = format!(
        "{{\"ver\":1,\"fecha\":\"{fecha}\",\"cuit\":{cuit},\"ptoVta\":{pto_vta},\"tipoCmp\":{tipo_cmp},\"nroCmp\":{nro_cmp},\"importe\":{importe},\"moneda\":\"PES\",\"ctz\":1,\"tipoCodAut\":\"E\",\"codAut\":\"{cae}\"}}"
    );
    let b64 = base64::engine::general_purpose::STANDARD.encode(payload.as_bytes());
    format!("https://www.afip.gob.ar/fe/qr/?p={b64}")
}

/// Genera el código fuente Typst (.typ) para un comprobante fiscal de Koux Flexible.
pub fn render_factura_typst(f: &FacturaPdfData) -> String {
    let nro = format!("{:05}-{:08}", f.punto_venta, f.numero);
    let cae = f.cae.as_deref().unwrap_or("PENDIENTE / SIMULACION");
    let qr_line = if let Some(c) = f.cae.as_deref().filter(|s| !s.is_empty()) {
        let cuit_n = f.emisor_cuit.parse::<u64>().unwrap_or(0);
        let tipo_n = if f.tipo_comprobante.contains("A") {
            1
        } else if f.tipo_comprobante.contains("B") {
            6
        } else {
            11
        };
        let url = render_afip_qr_url(&f.fecha_emision, cuit_n, f.punto_venta, tipo_n, f.numero, f.total_ars, c);
        format!("\n*QR AFIP RG 4892:* {url}\n")
    } else {
        String::new()
    };
    format!(
        "#set page(paper: \"a4\", margin: 2cm)\n\
         #set text(font: \"Liberation Sans\", size: 10pt)\n\
         = {} — {}\n\
         *Comprobante:* {} N° {}\n\
         *Fecha:* {}\n\
         *CUIT Emisor:* {}\n\n\
         #line(length: 100%)\n\
         *Receptor:* {} (Doc: {})\n\n\
         *Total Facturado:* \\${}\n\
         *CAE ARCA:* {}\n{}",
        f.emisor_razon_social,
        f.tipo_comprobante,
        f.tipo_comprobante,
        nro,
        f.fecha_emision,
        f.emisor_cuit,
        f.receptor_nombre,
        f.receptor_doc,
        f.total_ars,
        cae,
        qr_line
    )
}

/// Compila código Typst a PDF invocando el binario `typst` si está instalado en PATH.
pub fn compile_typst_to_pdf(typ_source: &str, out_pdf: &Path) -> Result<(), String> {
    let tmp_typ = out_pdf.with_extension("typ");
    std::fs::write(&tmp_typ, typ_source).map_err(|e| e.to_string())?;
    let status = Command::new("typst")
        .arg("compile")
        .arg(&tmp_typ)
        .arg(out_pdf)
        .status()
        .map_err(|e| format!("No se pudo ejecutar typst: {e}"))?;
    if !status.success() {
        return Err(format!("typst compile salió con código {:?}", status.code()));
    }
    Ok(())
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct RemitoMayoristaPdfData {
    pub remito_id: i64,
    pub fecha: String,
    pub cliente: String,
    pub cantidad_prendas: i64,
    pub monto_mercaderia_ars: Decimal,
}

/// Genera el código fuente Typst (.typ) para un Remito Mayorista de Koux Flexible.
pub fn render_remito_mayorista_typst(r: &RemitoMayoristaPdfData) -> String {
    format!(
        "#set page(paper: \"a4\", margin: 2cm)\n\
         #set text(font: \"Liberation Sans\", size: 10pt)\n\
         = Koux Flexible — Remito Mayorista #{}\n\
         *Fecha:* {}\n\
         *Cliente Mayorista:* {}\n\n\
         #line(length: 100%)\n\
         *Cantidad de Prendas:* {}\n\
         *Valor Total Mercadería:* \\${}\n",
        r.remito_id, r.fecha, r.cliente, r.cantidad_prendas, r.monto_mercaderia_ars
    )
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct RemitoTallerPdfData {
    pub remito_id: i64,
    pub fecha: String,
    pub taller: String,
    pub tipo_taller: String,
    pub cantidad_prendas: i64,
    pub observaciones: String,
}

/// Genera el código fuente Typst (.typ) para un Remito de Taller de Koux Flexible.
pub fn render_remito_taller_typst(r: &RemitoTallerPdfData) -> String {
    let obs = if r.observaciones.trim().is_empty() {
        "-"
    } else {
        r.observaciones.as_str()
    };
    format!(
        "#set page(paper: \"a4\", margin: 2cm)\n\
         #set text(font: \"Liberation Sans\", size: 10pt)\n\
         = Koux Flexible — Remito Taller #{}\n\
         *Fecha:* {}\n\
         *Taller:* {} ({})\n\n\
         #line(length: 100%)\n\
         *Cantidad de Prendas:* {}\n\
         *Observaciones:* {}\n",
        r.remito_id, r.fecha, r.taller, r.tipo_taller, r.cantidad_prendas, obs
    )
}

#[cfg(test)]
mod tests {
    use super::*;
    use rust_decimal_macros::dec;

    #[test]
    fn test_render_factura_typst() {
        let typ = render_factura_typst(&FacturaPdfData {
            emisor_razon_social: "Koux Flexible".to_string(),
            emisor_cuit: "20123456789".to_string(),
            tipo_comprobante: "Factura C".to_string(),
            punto_venta: 1,
            numero: 42,
            fecha_emision: "2026-12-07".to_string(),
            receptor_nombre: "Consumidor Final".to_string(),
            receptor_doc: "0".to_string(),
            total_ars: dec!(199990.00),
            cae: Some("74123456789012".to_string()),
        });
        assert!(typ.contains("00001-00000042"));
        assert!(typ.contains("Koux Flexible"));
        assert!(typ.contains("74123456789012"));
    }

    #[test]
    fn test_render_remito_mayorista_typst() {
        let typ = render_remito_mayorista_typst(&RemitoMayoristaPdfData {
            remito_id: 7,
            fecha: "2026-12-07".to_string(),
            cliente: "Boutique Sur".to_string(),
            cantidad_prendas: 24,
            monto_mercaderia_ars: dec!(1450000.00),
        });
        assert!(typ.contains("Remito Mayorista #7"));
        assert!(typ.contains("Boutique Sur"));
        assert!(typ.contains("1450000.00"));
    }

    #[test]
    fn test_render_remito_taller_typst() {
        let typ = render_remito_taller_typst(&RemitoTallerPdfData {
            remito_id: 12,
            fecha: "2026-12-07".to_string(),
            taller: "Taller Norte".to_string(),
            tipo_taller: "CONFECCION".to_string(),
            cantidad_prendas: 18,
            observaciones: "Urgente".to_string(),
        });
        assert!(typ.contains("Remito Taller #12"));
        assert!(typ.contains("Taller Norte"));
        assert!(typ.contains("CONFECCION"));
    }
}
