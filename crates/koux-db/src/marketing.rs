use anyhow::Result;
use chrono::{Duration, Local, NaiveDateTime};
use rust_decimal::Decimal;
use serde::Serialize;
use sqlx::{MySqlPool, Row};

#[derive(Debug, Serialize)]
pub struct ClienteLtvRow {
    pub id: i64,
    pub nombre: String,
    pub es_mayorista: bool,
    pub total_compras_ars: Decimal,
    pub pedidos_realizados: i64,
    pub ticket_promedio_ars: Decimal,
    pub ultima_compra: Option<String>,
}

#[derive(Debug, Serialize)]
pub struct AnalisisClientesReport {
    pub total_clientes_analizados: usize,
    pub top_clientes: Vec<ClienteLtvRow>,
}

pub async fn mkt_analisis_clientes(
    pool: &MySqlPool,
    limite: usize,
) -> Result<AnalisisClientesReport> {
    let rows = sqlx::query(
        "SELECT c.id, c.nombre, c.es_mayorista, \
                COALESCE(SUM(p.monto_total), 0) AS total_gastado, \
                COUNT(p.id) AS cant_pedidos, \
                MAX(p.fecha_creacion) AS ultima_compra \
         FROM ventas_cliente c \
         INNER JOIN ventas_pedido p ON p.cliente_id = c.id AND p.is_deleted = 0 \
         WHERE c.is_deleted = 0 \
         GROUP BY c.id, c.nombre, c.es_mayorista \
         HAVING COUNT(p.id) > 0 \
         ORDER BY total_gastado DESC, c.id ASC",
    )
    .fetch_all(pool)
    .await?;

    let mut list: Vec<ClienteLtvRow> = rows
        .into_iter()
        .map(|r| {
            let total: Decimal = r.get("total_gastado");
            let cant: i64 = r.get("cant_pedidos");
            let ultima: Option<NaiveDateTime> = r.get("ultima_compra");
            ClienteLtvRow {
                id: r.get("id"),
                nombre: r.get("nombre"),
                es_mayorista: r.get("es_mayorista"),
                total_compras_ars: total.round_dp(2),
                pedidos_realizados: cant,
                ticket_promedio_ars: (total / Decimal::from(cant)).round_dp(2),
                ultima_compra: ultima.map(|dt| dt.format("%Y-%m-%d").to_string()),
            }
        })
        .collect();

    let total_clientes_analizados = list.len();
    list.truncate(limite);

    Ok(AnalisisClientesReport {
        total_clientes_analizados,
        top_clientes: list,
    })
}

#[derive(Debug, Serialize)]
pub struct ClienteInactivoRow {
    pub id: i64,
    pub nombre: String,
    pub es_mayorista: bool,
    pub total_historico_ars: Decimal,
    pub pedidos_totales: i64,
    pub ultima_compra: String,
    pub dias_inactivo: i64,
}

#[derive(Debug, Serialize)]
pub struct ClientesInactivosReport {
    pub dias_umbral: i64,
    pub total_inactivos: usize,
    pub clientes: Vec<ClienteInactivoRow>,
}

pub async fn mkt_clientes_inactivos(
    pool: &MySqlPool,
    dias_sin_comprar: i64,
    limite: usize,
) -> Result<ClientesInactivosReport> {
    let hoy = Local::now().date_naive();
    let limite_fecha = hoy - Duration::days(dias_sin_comprar);

    let rows = sqlx::query(
        "SELECT c.id, c.nombre, c.es_mayorista, \
                COALESCE(SUM(p.monto_total), 0) AS total_hist, \
                COUNT(p.id) AS cant_pedidos, \
                MAX(p.fecha_creacion) AS ultima_compra \
         FROM ventas_cliente c \
         INNER JOIN ventas_pedido p ON p.cliente_id = c.id AND p.is_deleted = 0 \
         WHERE c.is_deleted = 0 \
         GROUP BY c.id, c.nombre, c.es_mayorista \
         HAVING COUNT(p.id) > 0",
    )
    .fetch_all(pool)
    .await?;

    let mut list = Vec::new();
    for r in rows {
        let ultima_dt: Option<NaiveDateTime> = r.get("ultima_compra");
        let Some(dt) = ultima_dt else { continue };
        let uf = dt.date();
        if uf < limite_fecha {
            list.push(ClienteInactivoRow {
                id: r.get("id"),
                nombre: r.get("nombre"),
                es_mayorista: r.get("es_mayorista"),
                total_historico_ars: r.get::<Decimal, _>("total_hist").round_dp(2),
                pedidos_totales: r.get("cant_pedidos"),
                ultima_compra: uf.format("%Y-%m-%d").to_string(),
                dias_inactivo: (hoy - uf).num_days(),
            });
        }
    }

    list.sort_by(|a, b| {
        b.dias_inactivo
            .cmp(&a.dias_inactivo)
            .then_with(|| a.id.cmp(&b.id))
    });
    let total_inactivos = list.len();
    list.truncate(limite);

    Ok(ClientesInactivosReport {
        dias_umbral: dias_sin_comprar,
        total_inactivos,
        clientes: list,
    })
}

#[derive(Debug, Serialize)]
pub struct SimuladorDescuentosReport {
    pub modelo: String,
    pub codigo: String,
    pub costo_fabricacion_unitario_ars: Decimal,
    pub precio_original_ars: Decimal,
    pub descuento_aplicado_pct: Decimal,
    pub nuevo_precio_promocional_ars: Decimal,
    pub comision_canal_descontada_ars: Decimal,
    pub ganancia_neta_en_mano_ars: Decimal,
    pub margen_neto_resultante_pct: Decimal,
    pub evaluacion: String,
}

pub async fn mkt_simulador_descuentos(
    pool: &MySqlPool,
    modelo_nombre_o_codigo: &str,
    porcentaje_descuento: Decimal,
    comision_canal_pct: Decimal,
) -> Result<SimuladorDescuentosReport> {
    let dolar: Decimal = sqlx::query_scalar(
        "SELECT dolar_oficial FROM produccion_tipocambio ORDER BY fecha DESC LIMIT 1",
    )
    .fetch_optional(pool)
    .await?
    .unwrap_or(Decimal::from(1200));

    let ident = modelo_nombre_o_codigo.trim();
    let mut modelo_row = None;
    if let Ok(pk) = ident.parse::<i64>() {
        modelo_row = sqlx::query(
            "SELECT m.id, m.nombre, m.woocommerce_sku, m.categoria_precio, m.precio_lista, \
                    m.taller_corte_id, m.taller_confeccion_id, m.costo_corte, m.costo_confeccion, \
                    tc.precio_estandar_corte, tconf.precio_estandar_confeccion \
             FROM produccion_modelo m \
             LEFT JOIN produccion_taller tc ON m.taller_corte_id = tc.id \
             LEFT JOIN produccion_taller tconf ON m.taller_confeccion_id = tconf.id \
             WHERE m.id = ? AND m.is_deleted = 0 LIMIT 1",
        )
        .bind(pk)
        .fetch_optional(pool)
        .await?;
    }
    if modelo_row.is_none() {
        let pat = format!("%{}%", ident);
        modelo_row = sqlx::query(
            "SELECT m.id, m.nombre, m.woocommerce_sku, m.categoria_precio, m.precio_lista, \
                    m.taller_corte_id, m.taller_confeccion_id, m.costo_corte, m.costo_confeccion, \
                    tc.precio_estandar_corte, tconf.precio_estandar_confeccion \
             FROM produccion_modelo m \
             LEFT JOIN produccion_taller tc ON m.taller_corte_id = tc.id \
             LEFT JOIN produccion_taller tconf ON m.taller_confeccion_id = tconf.id \
             WHERE m.is_deleted = 0 \
               AND (LOWER(m.nombre) LIKE LOWER(?) \
                    OR LOWER(COALESCE(m.woocommerce_sku, '')) = LOWER(?) \
                    OR LOWER(COALESCE(m.categoria_precio, '')) = LOWER(?)) \
             ORDER BY m.id ASC LIMIT 1",
        )
        .bind(&pat)
        .bind(ident)
        .bind(ident)
        .fetch_optional(pool)
        .await?;
    }

    let r = modelo_row.ok_or_else(|| {
        anyhow::anyhow!("No se encontró el modelo '{}'.", modelo_nombre_o_codigo)
    })?;

    let mid: i64 = r.get("id");
    let nombre: String = r.get("nombre");
    let sku: String = r.get::<Option<String>, _>("woocommerce_sku").unwrap_or_default();
    let cat: String = r.get::<Option<String>, _>("categoria_precio").unwrap_or_default();
    let precio_original: Decimal = r.get("precio_lista");
    let tc_id: Option<i64> = r.get("taller_corte_id");
    let tconf_id: Option<i64> = r.get("taller_confeccion_id");
    let m_corte: Option<Decimal> = r.get("costo_corte");
    let m_conf: Option<Decimal> = r.get("costo_confeccion");
    let t_corte: Option<Decimal> = r.get("precio_estandar_corte");
    let t_conf: Option<Decimal> = r.get("precio_estandar_confeccion");

    let costo_insumos: Decimal = sqlx::query_scalar(
        "SELECT COALESCE(SUM(mi.cantidad * CASE WHEN i.moneda = 'USD' THEN i.costo_unitario * ? ELSE i.costo_unitario END), 0) \
         FROM produccion_modeloinsumo mi \
         INNER JOIN produccion_insumo i ON mi.insumo_id = i.id \
         WHERE mi.modelo_id = ?",
    )
    .bind(dolar)
    .bind(mid)
    .fetch_one(pool)
    .await?;

    let avg_row = sqlx::query(
        "SELECT AVG(costo_corte_real) AS avg_corte, AVG(costo_confeccion_real) AS avg_conf \
         FROM produccion_unidadfisica WHERE modelo_id = ? AND is_deleted = 0",
    )
    .bind(mid)
    .fetch_one(pool)
    .await?;

    let mut corte: Decimal = avg_row
        .get::<Option<Decimal>, _>("avg_corte")
        .unwrap_or(Decimal::ZERO);
    let mut confeccion: Decimal = avg_row
        .get::<Option<Decimal>, _>("avg_conf")
        .unwrap_or(Decimal::ZERO);

    if corte <= Decimal::ZERO && tc_id.is_some() {
        corte = m_corte.or(t_corte).unwrap_or(Decimal::ZERO);
    }
    if confeccion <= Decimal::ZERO && tconf_id.is_some() {
        confeccion = m_conf.or(t_conf).unwrap_or(Decimal::ZERO);
    }
    if corte <= Decimal::ZERO {
        corte = Decimal::from(12000);
    }
    if confeccion <= Decimal::ZERO {
        confeccion = Decimal::from(35000);
    }

    let costo_total = costo_insumos + corte + confeccion;
    let hundred = Decimal::from(100);
    let nuevo_precio = precio_original * (Decimal::ONE - porcentaje_descuento / hundred);
    let monto_comision = nuevo_precio * (comision_canal_pct / hundred);
    let ingreso_neto = nuevo_precio - monto_comision;
    let ganancia_neta = ingreso_neto - costo_total;
    let margen_neto_pct = if nuevo_precio > Decimal::ZERO {
        ((ganancia_neta / nuevo_precio) * hundred).round_dp(2)
    } else {
        Decimal::ZERO
    };
    let es_saludable = margen_neto_pct >= Decimal::from(30);
    let codigo = if !sku.is_empty() {
        sku
    } else if !cat.is_empty() {
        cat
    } else {
        mid.to_string()
    };

    Ok(SimuladorDescuentosReport {
        modelo: nombre,
        codigo,
        costo_fabricacion_unitario_ars: costo_total.round_dp(2),
        precio_original_ars: precio_original.round_dp(2),
        descuento_aplicado_pct: porcentaje_descuento.round_dp(2),
        nuevo_precio_promocional_ars: nuevo_precio.round_dp(2),
        comision_canal_descontada_ars: monto_comision.round_dp(2),
        ganancia_neta_en_mano_ars: ganancia_neta.round_dp(2),
        margen_neto_resultante_pct: margen_neto_pct,
        evaluacion: if es_saludable {
            "Margen saludable (>=30%)".to_string()
        } else {
            "Cuidado: Margen ajustado (<30%). Evaluar volumen o menor descuento.".to_string()
        },
    })
}

fn quote_uri(s: &str) -> String {
    let mut out = String::with_capacity(s.len());
    for b in s.as_bytes() {
        if b.is_ascii_alphanumeric() || matches!(b, b'-' | b'_' | b'.' | b'~' | b'/') {
            out.push(*b as char);
        } else {
            out.push_str(&format!("%{:02X}", b));
        }
    }
    out
}

#[derive(Debug, Serialize)]
pub struct ClienteReactivacionInfo {
    pub id: i64,
    pub nombre_completo: String,
    pub telefono: String,
    pub email: String,
    pub producto_referencia: String,
    pub total_pedidos_historicos: i64,
}

#[derive(Debug, Serialize)]
pub struct MensajeReactivacionReport {
    pub cliente: ClienteReactivacionInfo,
    pub whatsapp_texto: String,
    pub whatsapp_click_to_chat: String,
    pub email_asunto: String,
    pub email_cuerpo: String,
}

pub async fn mkt_redactar_mensaje_reactivacion(
    pool: &MySqlPool,
    cliente_id_o_nombre: &str,
    porcentaje_descuento: i64,
    cupon_codigo: &str,
    link_tienda: &str,
) -> Result<MensajeReactivacionReport> {
    let ident = cliente_id_o_nombre.trim();
    let mut cli_row = None;
    if let Ok(pk) = ident.parse::<i64>() {
        cli_row = sqlx::query(
            "SELECT id, nombre, telefono, email FROM ventas_cliente WHERE id = ? AND is_deleted = 0 LIMIT 1",
        )
        .bind(pk)
        .fetch_optional(pool)
        .await?;
    }
    if cli_row.is_none() {
        let pat = format!("%{}%", ident);
        cli_row = sqlx::query(
            "SELECT id, nombre, telefono, email FROM ventas_cliente \
             WHERE LOWER(nombre) LIKE LOWER(?) AND is_deleted = 0 ORDER BY id ASC LIMIT 1",
        )
        .bind(&pat)
        .fetch_optional(pool)
        .await?;
    }
    let cr = cli_row.ok_or_else(|| {
        anyhow::anyhow!("No se encontró al cliente '{}'.", cliente_id_o_nombre)
    })?;

    let cid: i64 = cr.get("id");
    let nombre: String = cr.get("nombre");
    let tel: String = cr.get::<Option<String>, _>("telefono").unwrap_or_default();
    let email: String = cr.get::<Option<String>, _>("email").unwrap_or_default();

    let total_pedidos: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM ventas_pedido WHERE cliente_id = ? AND is_deleted = 0",
    )
    .bind(cid)
    .fetch_one(pool)
    .await?;

    let prod_row = sqlx::query(
        "SELECT m.nombre AS mod_nombre, dp.descripcion \
         FROM ventas_detallepedido dp \
         INNER JOIN ventas_pedido p ON dp.pedido_id = p.id \
         LEFT JOIN produccion_unidadfisica u ON dp.unidad_fisica_id = u.id \
         LEFT JOIN produccion_modelo m ON u.modelo_id = m.id \
         WHERE p.cliente_id = ? AND p.is_deleted = 0 AND dp.is_deleted = 0 \
         ORDER BY p.fecha_creacion DESC, dp.id ASC LIMIT 1",
    )
    .bind(cid)
    .fetch_optional(pool)
    .await?;

    let producto_favorito = match prod_row {
        Some(pr) => {
            let mn: Option<String> = pr.get("mod_nombre");
            let desc: Option<String> = pr.get("descripcion");
            mn.or(desc)
                .filter(|s| !s.trim().is_empty())
                .unwrap_or_else(|| "nuestras prendas de cuero".to_string())
        }
        None => "nuestras prendas de cuero".to_string(),
    };

    let primer_nombre = nombre
        .split_whitespace()
        .next()
        .map(|w| {
            let mut chars = w.chars();
            match chars.next() {
                None => "Hola".to_string(),
                Some(f) => f.to_uppercase().collect::<String>() + &chars.as_str().to_lowercase(),
            }
        })
        .unwrap_or_else(|| "Hola".to_string());

    let tel_raw: String = tel.chars().filter(|c| c.is_ascii_digit()).collect();
    let tel_wa = if !tel_raw.is_empty() && !tel_raw.starts_with("54") && tel_raw.len() >= 10 {
        format!("549{}", tel_raw)
    } else {
        tel_raw
    };

    let whatsapp_texto = format!(
        "¡Hola {primer_nombre}! 👋 ¿Cómo estás?\n\n\
         Te escribimos desde *Koux Flexible*. Hace un tiempo te llevaste tu *{producto_favorito}* \
         y queríamos saber cómo te viene resultando. ✨\n\n\
         Como cliente de la casa, preparamos un beneficio especial para vos: \
         un *{porcentaje_descuento}% de descuento* en toda nuestra nueva colección \
         usando el cupón *{cupon_codigo}*.\n\n\
         Podés ver lo nuevo acá: {link_tienda}\n\n\
         ¡Cualquier consulta con los talles o modelos avisanos por acá!"
    );

    let whatsapp_click_to_chat = if tel_wa.is_empty() {
        "Sin teléfono registrado".to_string()
    } else {
        format!("https://wa.me/{}?text={}", tel_wa, quote_uri(&whatsapp_texto))
    };

    let email_asunto = format!("¡{primer_nombre}, tenemos un regalo exclusivo para vos en Koux!");
    let email_cuerpo = format!(
        "Hola {primer_nombre},\n\n\
         Esperamos que estés disfrutando tu {producto_favorito}.\n\n\
         Queríamos contarte que sumamos nuevas opciones y cueros a nuestra colección. \
         Como valoramos que formes parte de nuestra comunidad, te dejamos un {porcentaje_descuento}% OFF \
         en tu próxima compra ingresando el cupón {cupon_codigo} en {link_tienda}.\n\n\
         ¡Te esperamos!\n\
         El equipo de Koux Flexible"
    );

    Ok(MensajeReactivacionReport {
        cliente: ClienteReactivacionInfo {
            id: cid,
            nombre_completo: nombre,
            telefono: if tel.is_empty() { "No registrado".to_string() } else { tel },
            email: if email.is_empty() { "No registrado".to_string() } else { email },
            producto_referencia: producto_favorito,
            total_pedidos_historicos: total_pedidos,
        },
        whatsapp_texto,
        whatsapp_click_to_chat,
        email_asunto,
        email_cuerpo,
    })
}

#[derive(Debug, Serialize)]
pub struct PropuestaReactivacionRow {
    pub cliente_id: i64,
    pub nombre: String,
    pub dias_inactivo: i64,
    pub whatsapp_link: String,
    pub mensaje_whatsapp: String,
}

#[derive(Debug, Serialize)]
pub struct CampanaReactivacionMasivaReport {
    pub criterio_dias_sin_compra: i64,
    pub descuento_ofrecido: String,
    pub cupon: String,
    pub cantidad_propuestas: usize,
    pub campana_whatsapp: Vec<PropuestaReactivacionRow>,
}

pub async fn mkt_campana_reactivacion_masiva(
    pool: &MySqlPool,
    dias_sin_comprar: i64,
    limite: usize,
    porcentaje_descuento: i64,
    cupon_codigo: &str,
) -> Result<CampanaReactivacionMasivaReport> {
    let hoy = chrono::Local::now().date_naive();
    let limite_fecha = hoy - chrono::Duration::days(dias_sin_comprar);

    let rows = sqlx::query(
        "SELECT c.id, MAX(p.fecha_creacion) AS ultima_compra \
         FROM ventas_cliente c \
         INNER JOIN ventas_pedido p ON p.cliente_id = c.id AND p.is_deleted = 0 \
         WHERE c.is_deleted = 0 \
         GROUP BY c.id \
         HAVING COUNT(p.id) > 0 \
         ORDER BY c.id ASC",
    )
    .fetch_all(pool)
    .await?;

    let mut propuestas = Vec::new();
    for r in rows {
        if propuestas.len() >= limite {
            break;
        }
        let cid: i64 = r.get("id");
        let ultima_dt: Option<NaiveDateTime> = r.get("ultima_compra");
        let Some(dt) = ultima_dt else { continue };
        let uf = dt.date();
        if uf < limite_fecha {
            let msg = mkt_redactar_mensaje_reactivacion(
                pool,
                &cid.to_string(),
                porcentaje_descuento,
                cupon_codigo,
                "https://koux.com.ar",
            )
            .await?;
            propuestas.push(PropuestaReactivacionRow {
                cliente_id: cid,
                nombre: msg.cliente.nombre_completo,
                dias_inactivo: (hoy - uf).num_days(),
                whatsapp_link: msg.whatsapp_click_to_chat,
                mensaje_whatsapp: msg.whatsapp_texto,
            });
        }
    }

    Ok(CampanaReactivacionMasivaReport {
        criterio_dias_sin_compra: dias_sin_comprar,
        descuento_ofrecido: format!("{porcentaje_descuento}%"),
        cupon: cupon_codigo.to_string(),
        cantidad_propuestas: propuestas.len(),
        campana_whatsapp: propuestas,
    })
}

#[derive(Debug, Serialize)]
pub struct CopyVariante {
    pub variante: String,
    pub texto: String,
    pub angulos_tocados: Vec<String>,
}

#[derive(Debug, Serialize)]
pub struct CopysInstagramReport {
    pub producto: String,
    pub precio_ars: Decimal,
    pub variantes_copy: Vec<CopyVariante>,
    pub hashtags_recomendados: String,
}

pub async fn creative_redactar_copys_instagram(
    pool: &MySqlPool,
    producto_id_o_nombre: &str,
    incluir_precio_y_cuotas: bool,
) -> Result<CopysInstagramReport> {
    let ident = producto_id_o_nombre.trim();
    let mut mod_row = None;
    if let Ok(pk) = ident.parse::<i64>() {
        mod_row = sqlx::query(
            "SELECT nombre, precio_lista FROM produccion_modelo WHERE id = ? AND is_deleted = 0 LIMIT 1",
        )
        .bind(pk)
        .fetch_optional(pool)
        .await?;
    }
    if mod_row.is_none() {
        let pat = format!("%{}%", ident);
        mod_row = sqlx::query(
            "SELECT nombre, precio_lista FROM produccion_modelo \
             WHERE LOWER(nombre) LIKE LOWER(?) AND is_deleted = 0 ORDER BY id ASC LIMIT 1",
        )
        .bind(&pat)
        .fetch_optional(pool)
        .await?;
    }

    let (nombre, precio) = match mod_row {
        Some(r) => {
            let nom: String = r.get("nombre");
            let pl: Decimal = r.get("precio_lista");
            (nom, if pl > Decimal::ZERO { pl } else { Decimal::from(120000) })
        }
        None => (ident.to_string(), Decimal::from(120000)),
    };

    let cuota_3 = (precio / Decimal::from(3)).round_dp(2);
    let texto_fin = if incluir_precio_y_cuotas {
        format!(
            "\n💳 3 cuotas sin interés de ${cuota_3}\n\
             💸 15% OFF abonando por transferencia bancaria\n\
             🚚 Envío a todo el país y 1er cambio sin cargo"
        )
    } else {
        String::new()
    };

    let copy_artesanal = format!(
        "El cuero de verdad no se desgasta con los meses: envejece con vos y se pone mejor cada año. ✨\n\n\
         Diseñamos cada par de {nombre} en nuestro taller de Buenos Aires, seleccionando cuero vacuno legítimo \
         y cuidando cada costura para lograr ese balance justo entre carácter, nobleza y comodidad urbana.\n\
         {texto_fin}\n\n\
         Descubrí tu talle en el link de nuestra bio o en koux.com.ar 🖤"
    );

    let copy_directo = format!(
        "¿Calzado de cuero que podés usar todo el día sin acordarte de que lo tenés puesto? 👞\n\n\
         Los {nombre} combinan la presencia del cuero auténtico con una horma anatómica blanda que se adapta a tu pie desde la primera puesta.\n\n\
         ¿Dudas con tu talle? Medís tu pie en 10 segundos con nuestra guía. Y si no te calza perfecto, el primer cambio te lo hacemos gratis a domicilio. 😉\n\
         {texto_fin}\n\n\
         Tocá 'Comprar ahora' y asegurá tu par antes de que se agote la tanda."
    );

    let copy_reels = format!(
        "Nobleza, diseño argentino y cuero vacuno genuino. 🖤\n\n\
         Los nuevos {nombre} están listos para acompañarte en todos tus looks de la semana.\n\
         {texto_fin}\n\n\
         Elegí tu talle hoy en koux.com.ar"
    );

    Ok(CopysInstagramReport {
        producto: nombre,
        precio_ars: precio.round_dp(2),
        variantes_copy: vec![
            CopyVariante {
                variante: "Opción A: Storytelling & Calidad Noble (Para Feed / Prospecting)".to_string(),
                texto: copy_artesanal,
                angulos_tocados: vec![
                    "Calidad de materiales".to_string(),
                    "Industria nacional".to_string(),
                    "Durabilidad".to_string(),
                ],
            },
            CopyVariante {
                variante: "Opción B: Direct-Response & Desactivación de Objeción (Para Retargeting)".to_string(),
                texto: copy_directo,
                angulos_tocados: vec![
                    "Confort 24/7".to_string(),
                    "Garantía de cambio gratis".to_string(),
                    "Financiación".to_string(),
                ],
            },
            CopyVariante {
                variante: "Opción C: Sintético & Elegante (Para Instagram Stories / Reels)".to_string(),
                texto: copy_reels,
                angulos_tocados: vec![
                    "Estilo".to_string(),
                    "Urgencia moderada".to_string(),
                ],
            },
        ],
        hashtags_recomendados: "#Koux #CalzadoDeCuero #CueroArgentino #ZapatosDeCuero #ModaArgentina #IndustriaNacional".to_string(),
    })
}

#[derive(Debug, Serialize)]
pub struct BriefEscenaHook {
    pub accion_visual: String,
    pub texto_pantalla: String,
}

#[derive(Debug, Serialize)]
pub struct BriefEscenaCuerpo {
    pub contenido: String,
    pub foco_calidad: String,
}

#[derive(Debug, Serialize)]
pub struct BriefEscenaCierre {
    pub desactivacion_freno: String,
    pub llamado_a_la_accion_final: String,
}

#[derive(Debug, Serialize)]
pub struct BriefCreativoDetalle {
    pub formato: String,
    pub duracion_optima: String,
    pub angulo_estrategico: String,
    pub objetivo: String,
    pub escena_1_hook_0_a_3s: BriefEscenaHook,
    pub escena_2_cuerpo_3_a_15s: BriefEscenaCuerpo,
    pub escena_3_cierre_y_cta: BriefEscenaCierre,
}

#[derive(Debug, Serialize)]
pub struct BriefCampanaReport {
    pub producto: String,
    pub precio_ars: Decimal,
    pub angulo: String,
    pub brief_creativo: BriefCreativoDetalle,
    pub checklist_produccion: Vec<String>,
}

pub async fn creative_generar_brief_campana(
    pool: &MySqlPool,
    producto_id_o_nombre: &str,
    angulo: &str,
) -> Result<BriefCampanaReport> {
    let ident = producto_id_o_nombre.trim();
    let mut mod_row = None;
    if let Ok(pk) = ident.parse::<i64>() {
        mod_row = sqlx::query(
            "SELECT nombre, precio_lista FROM produccion_modelo WHERE id = ? AND is_deleted = 0 LIMIT 1",
        )
        .bind(pk)
        .fetch_optional(pool)
        .await?;
    }
    if mod_row.is_none() {
        let pat = format!("%{}%", ident);
        mod_row = sqlx::query(
            "SELECT nombre, precio_lista FROM produccion_modelo \
             WHERE LOWER(nombre) LIKE LOWER(?) AND is_deleted = 0 ORDER BY id ASC LIMIT 1",
        )
        .bind(&pat)
        .fetch_optional(pool)
        .await?;
    }

    let (nombre, precio) = match mod_row {
        Some(r) => {
            let nom: String = r.get("nombre");
            let pl: Decimal = r.get("precio_lista");
            (nom, if pl > Decimal::ZERO { pl } else { Decimal::from(120000) })
        }
        None => (ident.to_string(), Decimal::from(120000)),
    };

    let cuota_3 = (precio / Decimal::from(3)).round_dp(2);
    let ang_norm = angulo.trim().to_lowercase();

    let (ang_nombre, objetivo, hook_vis, hook_txt, cuerpo, objecion, cta) = match ang_norm.as_str() {
        "confort" => (
            "Confort 24/7 (Cero dolor en los pies)",
            "Desactivar el principal miedo al calzado de cuero: que sea duro o lastime el talón el primer día.",
            "Doble plano: una mano doblando la suela para mostrar la flexibilidad extrema + primer plano presionando la plantilla acolchada.",
            "¿Calzado de cuero que podés usar 12 horas seguidas sin que te duelan los pies? Sí, existe.".to_string(),
            "Modelo caminando en vereda porteña, luego sentada relajada en un café. Locución: 'Olvidate de los zapatos rígidos que te lastiman el talón. Nuestros modelos están diseñados con cuero blando que se amolda a tu pie desde el primer día.'".to_string(),
            "Horma confortable y plantilla anatómica pensada para uso urbano real.",
            "Caminá cómodo hoy. Envío gratis y 3 cuotas sin interés.".to_string(),
        ),
        "versatilidad" => (
            "Versatilidad y Estilo (1 prenda, 3 outfits)",
            "Maximizar la percepción de valor demostrando que combina con todo el guardarropas.",
            "Transición rápida de ritmo con chasquido de dedos: la misma modelo cambiando 3 pantalones y abrigos distintos.",
            "1 solo par de botas. 3 looks para toda tu semana.".to_string(),
            "Outfit 1: Blazer y pantalón sastre. Outfit 2: Jean recto y buzo oversize. Outfit 3: Vestido o campera de cuero de noche.".to_string(),
            "Diseño atemporal que no pasa de moda en la próxima temporada.",
            format!("Elegí tu talle de {nombre} antes de que se agote la tanda de producción."),
        ),
        "desactivacion_talle" => (
            "Derribo de Objeción de Talle (El Calce Perfecto)",
            "Convertir a los usuarios que abandonaron el carrito por miedo a equivocarse de número.",
            "Plano cenital de un pie sobre una hoja en blanco con cinta métrica marcando los centímetros.",
            "¿Dudas con tu talle para comprar calzado online?".to_string(),
            "Demostración visual en 10 segundos: apoyar el pie, medir de talón a dedo gordo, contrastar con la tabla Koux. Primer cambio 100% gratis.".to_string(),
            "Política de 'Primer Cambio Sin Cargo' claramente destacada.",
            "Comprá con tranquilidad. Tu talle ideal asegurado.".to_string(),
        ),
        "oferta_financiera" => (
            "Oferta Financiera y Facilidad de Pago",
            "Bajar la barrera de entrada del ticket alto en el contexto económico argentino.",
            "Unboxing premium abriendo la caja Koux, retirando el papel de seda y mostrando el calzado reluciente.",
            format!("Calzado de cuero vacuno legítimo en 3 cuotas fijas de ${cuota_3}."),
            "Detalle de la presentación: bolsa de tela ecológica, tarjetería y terminaciones. 3 o 6 cuotas fijas o 20% OFF por transferencia bancaria.".to_string(),
            "Múltiples opciones de pago (Tarjetas, MODO, Transferencia).",
            format!("Pedí tus {nombre} con envío bonificado hoy mismo."),
        ),
        _ => (
            "Durabilidad y Oficio Artesanal (Craftsmanship)",
            "Justificar el ticket y posicionar a Koux como cuero vacuno legítimo de industria nacional que dura años.",
            "Plano macro 4K del cuchillo cortando cuero vacuno negro o la máquina de coser pesada trabajando. Sonido nítido de taller.",
            "El cuero de verdad no se pela con los meses. Dura años.".to_string(),
            "Tomas de detalle mostrando el grosor del cuero, el forro interno respirable y el armado de la suela en taller.".to_string(),
            "Garantía de confección artesanal y materiales genuinos.",
            format!("Conocé la colección {nombre} en koux.com.ar. 3 Cuotas sin interés de ${cuota_3}."),
        ),
    };

    Ok(BriefCampanaReport {
        producto: nombre,
        precio_ars: precio.round_dp(2),
        angulo: ang_norm,
        brief_creativo: BriefCreativoDetalle {
            formato: "Reels / TikTok / Instagram Stories (9:16 vertical)".to_string(),
            duracion_optima: "15 a 25 segundos".to_string(),
            angulo_estrategico: ang_nombre.to_string(),
            objetivo: objetivo.to_string(),
            escena_1_hook_0_a_3s: BriefEscenaHook {
                accion_visual: hook_vis.to_string(),
                texto_pantalla: hook_txt,
            },
            escena_2_cuerpo_3_a_15s: BriefEscenaCuerpo {
                contenido: cuerpo,
                foco_calidad: "Tomas macro de textura de cuero vacuno y costura".to_string(),
            },
            escena_3_cierre_y_cta: BriefEscenaCierre {
                desactivacion_freno: objecion.to_string(),
                llamado_a_la_accion_final: cta,
            },
        },
        checklist_produccion: vec![
            "Grabar con luz natural o foco lateral para resaltar el relieve del cuero.".to_string(),
            "Priorizar sonido ambiente nítido (cierre de hebillas, suela contra piso, tacto del cuero).".to_string(),
            "No incluir música con derechos que Meta pueda silenciar en anuncios.".to_string(),
            "Asegurar que los primeros 3 segundos no tengan logotipos fijos gigantes para no quemar el hook.".to_string(),
        ],
    })
}
