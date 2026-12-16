use chrono::{DateTime, Duration, Utc};
use std::io::Write;
use std::process::{Command, Stdio};

/// Genera el XML `loginTicketRequest` para WSAA (Fase 6 — homologación/producción ARCA).
pub fn build_login_ticket_request(
    service: &str,
    unique_id: u64,
    now_utc: DateTime<Utc>,
) -> String {
    let gen_time = (now_utc - Duration::minutes(10))
        .format("%Y-%m-%dT%H:%M:%S-00:00")
        .to_string();
    let exp_time = (now_utc + Duration::hours(12))
        .format("%Y-%m-%dT%H:%M:%S-00:00")
        .to_string();

    format!(
        "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\
         <loginTicketRequest version=\"1.0\">\
         <header>\
         <uniqueId>{unique_id}</uniqueId>\
         <generationTime>{gen_time}</generationTime>\
         <expirationTime>{exp_time}</expirationTime>\
         </header>\
         <service>{service}</service>\
         </loginTicketRequest>"
    )
}

/// Genera el sobre SOAP `FECompUltimoAutorizado` para WSFEv1.
pub fn build_fe_comp_ultimo_autorizado_soap(
    token: &str,
    sign: &str,
    cuit: &str,
    punto_venta: u32,
    cbte_tipo: i32,
) -> String {
    format!(
        "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\
         <soapenv:Envelope xmlns:soapenv=\"http://schemas.xmlsoap.org/soap/envelope/\" \
         xmlns:ar=\"http://ar.gov.afip.dif.FEV1/\">\
         <soapenv:Header/>\
         <soapenv:Body>\
         <ar:FECompUltimoAutorizado>\
         <ar:Auth><ar:Token>{token}</ar:Token><ar:Sign>{sign}</ar:Sign><ar:Cuit>{cuit}</ar:Cuit></ar:Auth>\
         <ar:PtoVta>{punto_venta}</ar:PtoVta>\
         <ar:CbteTipo>{cbte_tipo}</ar:CbteTipo>\
         </ar:FECompUltimoAutorizado>\
         </soapenv:Body>\
         </soapenv:Envelope>"
    )
}

pub struct FeCaeRequest<'a> {
    pub token: &'a str,
    pub sign: &'a str,
    pub cuit: &'a str,
    pub punto_venta: u32,
    pub cbte_tipo: i32,
    pub cbte_nro: u64,
    pub concepto: i32,
    pub doc_tipo: i32,
    pub doc_nro: &'a str,
    pub cbte_fch_yyyymmdd: &'a str,
    pub imp_total: &'a str,
    pub imp_neto: &'a str,
    pub imp_iva: &'a str,
    pub condicion_iva_receptor: i32,
}

/// Genera el sobre SOAP `FECAESolicitar` para WSFEv1 (RG 5616 `CondicionIVAReceptorId`).
pub fn build_fe_cae_solicitar_soap(req: &FeCaeRequest<'_>) -> String {
    format!(
        "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\
         <soapenv:Envelope xmlns:soapenv=\"http://schemas.xmlsoap.org/soap/envelope/\" \
         xmlns:ar=\"http://ar.gov.afip.dif.FEV1/\">\
         <soapenv:Header/>\
         <soapenv:Body>\
         <ar:FECAESolicitar>\
         <ar:Auth><ar:Token>{}</ar:Token><ar:Sign>{}</ar:Sign><ar:Cuit>{}</ar:Cuit></ar:Auth>\
         <ar:FeCAEReq>\
         <ar:FeCabReq><ar:CantReg>1</ar:CantReg><ar:PtoVta>{}</ar:PtoVta><ar:CbteTipo>{}</ar:CbteTipo></ar:FeCabReq>\
         <ar:FeDetReq><ar:FECAEDetRequest>\
         <ar:Concepto>{}</ar:Concepto><ar:DocTipo>{}</ar:DocTipo><ar:DocNro>{}</ar:DocNro>\
         <ar:CbteDesde>{}</ar:CbteDesde><ar:CbteHasta>{}</ar:CbteHasta>\
         <ar:CbteFch>{}</ar:CbteFch>\
         <ar:ImpTotal>{}</ar:ImpTotal><ar:ImpTotConc>0.00</ar:ImpTotConc>\
         <ar:ImpNeto>{}</ar:ImpNeto><ar:ImpOpEx>0.00</ar:ImpOpEx>\
         <ar:ImpTrib>0.00</ar:ImpTrib><ar:ImpIVA>{}</ar:ImpIVA>\
         <ar:MonId>PES</ar:MonId><ar:MonCotiz>1</ar:MonCotiz>\
         <ar:CondicionIVAReceptorId>{}</ar:CondicionIVAReceptorId>\
         </ar:FECAEDetRequest></ar:FeDetReq>\
         </ar:FeCAEReq>\
         </ar:FECAESolicitar>\
         </soapenv:Body>\
         </soapenv:Envelope>",
        req.token,
        req.sign,
        req.cuit,
        req.punto_venta,
        req.cbte_tipo,
        req.concepto,
        req.doc_tipo,
        req.doc_nro,
        req.cbte_nro,
        req.cbte_nro,
        req.cbte_fch_yyyymmdd,
        req.imp_total,
        req.imp_neto,
        req.imp_iva,
        req.condicion_iva_receptor
    )
}

/// Extrae el texto de un tag XML simple (ej: `<CAE>12345</CAE>`).
pub fn extract_xml_tag<'a>(xml: &'a str, tag: &str) -> Option<&'a str> {
    let open = format!("<{tag}>");
    let close = format!("</{tag}>");
    let start = xml.find(&open)? + open.len();
    let end = xml[start..].find(&close)?;
    Some(xml[start..start + end].trim())
}

pub fn build_wsaa_login_cms_soap(cms_base64: &str) -> String {
    format!(
        "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\
         <soapenv:Envelope xmlns:soapenv=\"http://schemas.xmlsoap.org/soap/envelope/\" \
         xmlns:wsaa=\"http://wsaa.view.sua.dv.gov.ar/\">\
         <soapenv:Header/><soapenv:Body><wsaa:loginCms><wsaa:in0>{}</wsaa:in0></wsaa:loginCms></soapenv:Body>\
         </soapenv:Envelope>",
        cms_base64
    )
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct WsaaCredentials {
    pub token: String,
    pub sign: String,
    pub expiration_time: Option<String>,
}

pub fn parse_wsaa_credentials(xml: &str) -> Result<WsaaCredentials, String> {
    // WSAA wraps loginTicketResponse inside <loginCmsReturn> (possibly HTML-escaped)
    let normalized = xml
        .replace("&lt;", "<")
        .replace("&gt;", ">")
        .replace("&quot;", "\"");
    let fault = extract_xml_tag(&normalized, "faultstring")
        .map(|f| format!(": {f}"))
        .unwrap_or_default();
    let token = extract_xml_tag(&normalized, "token")
        .ok_or_else(|| format!("WSAA response missing <token>{fault}"))?
        .to_string();
    let sign = extract_xml_tag(&normalized, "sign")
        .ok_or_else(|| format!("WSAA response missing <sign>{fault}"))?
        .to_string();
    let expiration_time = extract_xml_tag(&normalized, "expirationTime").map(|s| s.to_string());
    Ok(WsaaCredentials {
        token,
        sign,
        expiration_time,
    })
}

pub fn build_fe_comp_consultar_soap(
    token: &str,
    sign: &str,
    cuit: &str,
    punto_venta: i32,
    cbte_tipo: i32,
    cbte_nro: i64,
) -> String {
    format!(
        "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\
         <soapenv:Envelope xmlns:soapenv=\"http://schemas.xmlsoap.org/soap/envelope/\" \
         xmlns:ar=\"http://ar.gov.afip.dif.FEV1/\">\
         <soapenv:Header/><soapenv:Body>\
         <ar:FECompConsultar>\
         <ar:Auth><ar:Token>{token}</ar:Token><ar:Sign>{sign}</ar:Sign><ar:Cuit>{cuit}</ar:Cuit></ar:Auth>\
         <ar:FeCompConsReq><ar:CbteTipo>{cbte_tipo}</ar:CbteTipo><ar:CbteNro>{cbte_nro}</ar:CbteNro><ar:PtoVta>{punto_venta}</ar:PtoVta></ar:FeCompConsReq>\
         </ar:FECompConsultar>\
         </soapenv:Body></soapenv:Envelope>"
    )
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct FeCaeResponse {
    pub resultado: String,
    pub cae: Option<String>,
    pub cae_fch_vto: Option<String>,
    pub error_msg: Option<String>,
}

pub fn parse_fe_cae_response(xml: &str) -> FeCaeResponse {
    let resultado = extract_xml_tag(xml, "Resultado")
        .unwrap_or("R")
        .to_string();
    let cae = extract_xml_tag(xml, "CAE")
        .filter(|s| !s.is_empty())
        .map(|s| s.to_string());
    let cae_fch_vto = extract_xml_tag(xml, "CAEFchVto")
        .filter(|s| !s.is_empty())
        .map(|s| s.to_string());
    let error_msg = extract_xml_tag(xml, "Msg").map(|s| s.to_string());
    FeCaeResponse {
        resultado,
        cae,
        cae_fch_vto,
        error_msg,
    }
}

/// Firma un `loginTicketRequest` XML en PKCS#7/CMS (DER) vía `openssl cms -sign`
/// y devuelve el payload Base64 listo para `loginCms`.
pub fn sign_ltr_cms_openssl(ltr_xml: &str, cert_path: &str, key_path: &str) -> Result<String, String> {
    let mut child = Command::new("openssl")
        .args([
            "cms",
            "-sign",
            "-in",
            "-",
            "-signer",
            cert_path,
            "-inkey",
            key_path,
            "-nodetach",
            "-outform",
            "DER",
        ])
        .stdin(Stdio::piped())
        .stdout(Stdio::piped())
        .stderr(Stdio::piped())
        .spawn()
        .map_err(|e| format!("openssl spawn: {e}"))?;

    if let Some(mut stdin) = child.stdin.take() {
        stdin
            .write_all(ltr_xml.as_bytes())
            .map_err(|e| format!("openssl stdin: {e}"))?;
    }
    let out = child
        .wait_with_output()
        .map_err(|e| format!("openssl wait: {e}"))?;
    if !out.status.success() {
        return Err(String::from_utf8_lossy(&out.stderr).to_string());
    }
    Ok(base64_encode(&out.stdout))
}

fn base64_encode(input: &[u8]) -> String {
    const T: &[u8; 64] = b"ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/";
    let mut out = String::with_capacity(input.len().div_ceil(3) * 4);
    for chunk in input.chunks(3) {
        let b0 = chunk[0] as usize;
        let b1 = *chunk.get(1).unwrap_or(&0) as usize;
        let b2 = *chunk.get(2).unwrap_or(&0) as usize;
        out.push(T[b0 >> 2] as char);
        out.push(T[((b0 & 3) << 4) | (b1 >> 4)] as char);
        out.push(if chunk.len() > 1 { T[((b1 & 0xf) << 2) | (b2 >> 6)] as char } else { '=' });
        out.push(if chunk.len() > 2 { T[b2 & 0x3f] as char } else { '=' });
    }
    out
}

#[cfg(test)]
mod tests {
    use super::*;
    use chrono::TimeZone;

    #[test]
    fn test_wsaa_ltr_and_wsfe_soap() {
        let now = Utc.with_ymd_and_hms(2026, 12, 6, 12, 0, 0).unwrap();
        let ltr = build_login_ticket_request("wsfe", 1733486400, now);
        assert!(ltr.contains("<service>wsfe</service>"));
        assert!(ltr.contains("<uniqueId>1733486400</uniqueId>"));

        let soap = build_fe_comp_ultimo_autorizado_soap("TOK", "SIG", "20123456789", 1, 6);
        assert!(soap.contains("<ar:PtoVta>1</ar:PtoVta>"));
        assert!(soap.contains("<ar:CbteTipo>6</ar:CbteTipo>"));

        let cae_xml = build_fe_cae_solicitar_soap(&FeCaeRequest {
            token: "T",
            sign: "S",
            cuit: "20123456789",
            punto_venta: 1,
            cbte_tipo: 6,
            cbte_nro: 100,
            concepto: 1,
            doc_tipo: 99,
            doc_nro: "0",
            cbte_fch_yyyymmdd: "20261207",
            imp_total: "121000.00",
            imp_neto: "100000.00",
            imp_iva: "21000.00",
            condicion_iva_receptor: 5,
        });
        assert!(cae_xml.contains("<ar:CondicionIVAReceptorId>5</ar:CondicionIVAReceptorId>"));
        assert_eq!(
            extract_xml_tag("<CAE>76500012345678</CAE><Resultado>A</Resultado>", "CAE"),
            Some("76500012345678")
        );

        let wsaa_soap = build_wsaa_login_cms_soap("BASE64CMS");
        assert!(wsaa_soap.contains("<wsaa:in0>BASE64CMS</wsaa:in0>"));
        let creds = parse_wsaa_credentials(
            "<loginCmsReturn>&lt;token&gt;ABC&lt;/token&gt;&lt;sign&gt;XYZ&lt;/sign&gt;&lt;expirationTime&gt;2026-12-07T12:00:00Z&lt;/expirationTime&gt;</loginCmsReturn>",
        )
        .unwrap();
        assert_eq!(creds.token, "ABC");
        assert_eq!(creds.sign, "XYZ");

        let cons = build_fe_comp_consultar_soap("T", "S", "20123456789", 1, 6, 42);
        assert!(cons.contains("<ar:CbteNro>42</ar:CbteNro>"));

        let parsed_cae = parse_fe_cae_response(
            "<Resultado>A</Resultado><CAE>76500012345678</CAE><CAEFchVto>20261217</CAEFchVto>",
        );
        assert_eq!(parsed_cae.resultado, "A");
        assert_eq!(parsed_cae.cae.as_deref(), Some("76500012345678"));
    }
}
