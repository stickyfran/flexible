use anyhow::Result;
use rust_decimal::Decimal;
use serde::Serialize;
use sqlx::{MySqlPool, Row};
use std::collections::{BTreeMap, BTreeSet, HashMap};

#[derive(Debug, Serialize)]
pub struct MlOperacionResumen {
    pub publicaciones_vinculadas: i64,
    pub preguntas_sin_responder: i64,
    pub reclamos_abiertos: i64,
    pub mensajes_sin_leer: i64,
    pub items_pendientes_vinculo: i64,
}

pub async fn ml_resumen_operacion(pool: &MySqlPool) -> Result<MlOperacionResumen> {
    let publicaciones_vinculadas: i64 =
        sqlx::query_scalar("SELECT COUNT(*) FROM ventas_modelomercadolibre")
            .fetch_one(pool)
            .await?;
    let preguntas_sin_responder: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM ventas_mlquestion WHERE LOWER(status) = 'unanswered'",
    )
    .fetch_one(pool)
    .await?;
    let reclamos_abiertos: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM ventas_mlorderclaim WHERE LOWER(status) IN ('open', 'opened', 'under_review')",
    )
    .fetch_one(pool)
    .await?;
    let mensajes_sin_leer: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM ventas_mlordermessage \
         WHERE is_unread = 1 AND LOWER(COALESCE(sender_role, '')) NOT IN ('seller', 'vendedor')",
    )
    .fetch_one(pool)
    .await?;
    let items_pendientes_vinculo: i64 =
        sqlx::query_scalar("SELECT COUNT(*) FROM ventas_mlpendingitem WHERE resolved = 0")
            .fetch_one(pool)
            .await?;

    Ok(MlOperacionResumen {
        publicaciones_vinculadas,
        preguntas_sin_responder,
        reclamos_abiertos,
        mensajes_sin_leer,
        items_pendientes_vinculo,
    })
}

#[derive(Debug, Serialize)]
pub struct MlPendingItemRow {
    pub id: i64,
    pub ml_order_id: String,
    pub ml_item_id: String,
    pub ml_item_title: String,
    pub quantity: u32,
    pub unit_price: Decimal,
}

#[derive(Debug, Serialize)]
pub struct MlPendientesReport {
    pub total_pendientes: i64,
    pub items: Vec<MlPendingItemRow>,
}

pub async fn ml_items_pendientes_vinculo(
    pool: &MySqlPool,
    limite: usize,
) -> Result<MlPendientesReport> {
    let total_pendientes: i64 =
        sqlx::query_scalar("SELECT COUNT(*) FROM ventas_mlpendingitem WHERE resolved = 0")
            .fetch_one(pool)
            .await?;

    let rows = sqlx::query(
        "SELECT id, ml_order_id, ml_item_id, ml_item_title, quantity, unit_price \
         FROM ventas_mlpendingitem WHERE resolved = 0 \
         ORDER BY created_at DESC, id DESC LIMIT ?",
    )
    .bind(limite as i64)
    .fetch_all(pool)
    .await?;

    let items = rows
        .into_iter()
        .map(|r| MlPendingItemRow {
            id: r.get("id"),
            ml_order_id: r.get("ml_order_id"),
            ml_item_id: r.get("ml_item_id"),
            ml_item_title: r.get("ml_item_title"),
            quantity: r.get("quantity"),
            unit_price: r.get("unit_price"),
        })
        .collect();

    Ok(MlPendientesReport {
        total_pendientes,
        items,
    })
}

#[derive(Debug, Serialize)]
pub struct MlClaimRow {
    pub id: i64,
    pub ml_claim_id: String,
    pub ml_order_id: String,
    pub pedido_id: Option<i64>,
    pub cliente_nombre: String,
    pub modelo_linkeado: String,
    pub talle_ml: String,
    pub conv_id: Option<i64>,
    pub ultimo_mensaje: String,
    pub msg_count: i64,
    pub claim_type: String,
    pub status: String,
}

#[derive(Debug, Serialize)]
pub struct MlQuestionRow {
    pub id: i64,
    pub ml_question_id: String,
    pub ml_item_id: String,
    pub ml_item_title: String,
    pub status: String,
}

#[derive(Debug, Serialize)]
pub struct MlReclamosPreguntasReport {
    pub total_reclamos: i64,
    pub total_preguntas: i64,
    pub reclamos: Vec<MlClaimRow>,
    pub preguntas: Vec<MlQuestionRow>,
}

pub async fn ml_reclamos_y_preguntas(
    pool: &MySqlPool,
    limite: usize,
    solo_abiertos: bool,
) -> Result<MlReclamosPreguntasReport> {
    let claims_where = if solo_abiertos {
        "WHERE LOWER(c.status) IN ('open', 'opened', 'under_review')"
    } else {
        ""
    };
    let questions_where = if solo_abiertos {
        "WHERE LOWER(status) = 'unanswered'"
    } else {
        ""
    };

    let total_claims_sql = format!("SELECT COUNT(*) FROM ventas_mlorderclaim c {claims_where}");
    let total_reclamos: i64 = sqlx::query_scalar(&total_claims_sql)
        .fetch_one(pool)
        .await?;
    let total_q_sql = format!("SELECT COUNT(*) FROM ventas_mlquestion {questions_where}");
    let total_preguntas: i64 = sqlx::query_scalar(&total_q_sql)
        .fetch_one(pool)
        .await?;

    let c_sql = format!(
        "SELECT c.id, c.ml_claim_id, c.ml_order_id, c.pedido_id, c.claim_type, c.status, \
                COALESCE(cl.nombre, '') AS cliente_nombre, \
                COALESCE( \
                  (SELECT CONCAT(m.nombre, IF(COALESCE(m.color, '') != '', CONCAT(' ', m.color), ''), IF(COALESCE(m.talle, '') != '', CONCAT(' T:', m.talle), '')) \
                   FROM ventas_detallepedido dp \
                   JOIN produccion_unidadfisica uf ON uf.id = dp.unidad_fisica_id \
                   JOIN produccion_modelo m ON m.id = uf.modelo_id \
                   WHERE dp.pedido_id = c.pedido_id AND dp.is_deleted = 0 LIMIT 1), \
                  (SELECT COALESCE(NULLIF(m2.nombre, ''), NULLIF(vml.notas, ''), '') \
                   FROM ventas_modelomercadolibre vml \
                   LEFT JOIN produccion_modelo m2 ON m2.id = vml.modelo_id \
                   WHERE vml.ml_item_id = (SELECT pi.ml_item_id FROM ventas_mlpendingitem pi WHERE pi.ml_order_id = c.ml_order_id LIMIT 1) LIMIT 1), \
                  (SELECT pi2.ml_item_title FROM ventas_mlpendingitem pi2 WHERE pi2.ml_order_id = c.ml_order_id LIMIT 1), \
                  '' \
                ) AS modelo_linkeado, \
                COALESCE( \
                  (SELECT m.talle \
                   FROM ventas_detallepedido dp \
                   JOIN produccion_unidadfisica uf ON uf.id = dp.unidad_fisica_id \
                   JOIN produccion_modelo m ON m.id = uf.modelo_id \
                   WHERE dp.pedido_id = c.pedido_id AND dp.is_deleted = 0 LIMIT 1), \
                  '' \
                ) AS talle_ml, \
                conv.id AS conv_id, \
                COALESCE(conv.ultimo_mensaje_texto, '') AS ultimo_mensaje, \
                (SELECT COUNT(*) FROM chat_center_mensajechat cm WHERE cm.conversacion_id = conv.id) AS msg_count \
         FROM ventas_mlorderclaim c \
         LEFT JOIN ventas_pedido p ON p.id = c.pedido_id \
         LEFT JOIN ventas_cliente cl ON cl.id = p.cliente_id \
         LEFT JOIN chat_center_conversacionchat conv ON conv.canal = 'ml_reclamo' AND conv.identificador_externo = c.ml_claim_id \
         {claims_where} \
         ORDER BY c.date_created DESC, c.id DESC LIMIT ?"
    );
    let c_rows = sqlx::query(&c_sql)
        .bind(limite as i64)
        .fetch_all(pool)
        .await?;

    let q_sql = format!(
        "SELECT id, ml_question_id, ml_item_id, ml_item_title, status \
         FROM ventas_mlquestion {questions_where} ORDER BY date_created DESC, id DESC LIMIT ?"
    );
    let q_rows = sqlx::query(&q_sql)
        .bind(limite as i64)
        .fetch_all(pool)
        .await?;

    Ok(MlReclamosPreguntasReport {
        total_reclamos,
        total_preguntas,
        reclamos: c_rows
            .into_iter()
            .map(|r| MlClaimRow {
                id: r.get("id"),
                ml_claim_id: r.get("ml_claim_id"),
                ml_order_id: r.get("ml_order_id"),
                pedido_id: r.try_get("pedido_id").ok().flatten(),
                cliente_nombre: r.try_get("cliente_nombre").unwrap_or_default(),
                modelo_linkeado: r.try_get("modelo_linkeado").unwrap_or_default(),
                talle_ml: r.try_get("talle_ml").unwrap_or_default(),
                conv_id: r.try_get("conv_id").ok().flatten(),
                ultimo_mensaje: r.try_get("ultimo_mensaje").unwrap_or_default(),
                msg_count: r.try_get("msg_count").unwrap_or(0),
                claim_type: r.get("claim_type"),
                status: r.get("status"),
            })
            .collect(),
        preguntas: q_rows
            .into_iter()
            .map(|r| MlQuestionRow {
                id: r.get("id"),
                ml_question_id: r.get("ml_question_id"),
                ml_item_id: r.get("ml_item_id"),
                ml_item_title: r.get("ml_item_title"),
                status: r.get("status"),
            })
            .collect(),
    })
}

#[derive(Debug, Serialize)]
pub struct MlPublicacionPrecioRow {
    pub id: i64,
    pub ml_item_id: String,
    pub ml_variation_id: String,
    pub listing_type_id: String,
    pub modelo_id: i64,
    pub modelo: String,
    pub categoria_precio: String,
    pub precio_lista_local_ars: Decimal,
    pub precio_ml_calculado_ars: Decimal,
    pub comision_ml_pct: Decimal,
    pub costo_fabricacion_ars: Decimal,
    pub ganancia_neta_estimada_ars: Decimal,
    pub margen_neto_ml_pct: Decimal,
    pub stock_local_disponible: i64,
}

#[derive(Debug, Serialize)]
pub struct MlPublicacionesPreciosReport {
    pub total_vinculos: usize,
    pub vinculos: Vec<MlPublicacionPrecioRow>,
}

pub async fn ml_publicaciones_y_precios(
    pool: &MySqlPool,
    limite: usize,
) -> Result<MlPublicacionesPreciosReport> {
    let lim = limite.clamp(1, 100) as i64;

    let dolar: Decimal = sqlx::query_scalar(
        "SELECT dolar_oficial FROM produccion_tipocambio ORDER BY fecha DESC, id DESC LIMIT 1",
    )
    .fetch_optional(pool)
    .await?
    .unwrap_or(Decimal::ONE);

    let cfg = sqlx::query(
        "SELECT ml_comision_porcentaje, ml_comision_clasica_porcentaje, \
                ml_comision_premium_porcentaje, ml_costo_fijo_por_venta, \
                ml_sync_canal, ml_sync_metodo_pago \
         FROM produccion_configuracionintegraciones LIMIT 1",
    )
    .fetch_optional(pool)
    .await?;

    let (com_default, com_clasica, com_premium, costo_fijo_ml, sync_canal, sync_metodo) = match cfg
    {
        Some(r) => {
            let c_def: Decimal = r.get("ml_comision_porcentaje");
            let c_cls: Decimal = r.get("ml_comision_clasica_porcentaje");
            let c_prm: Decimal = r.get("ml_comision_premium_porcentaje");
            let fijo: Decimal = r.get("ml_costo_fijo_por_venta");
            let canal: String = r.get("ml_sync_canal");
            let metodo: String = r.get("ml_sync_metodo_pago");
            (
                if c_def > Decimal::ZERO { c_def } else { Decimal::new(1650, 2) },
                if c_cls > Decimal::ZERO { c_cls } else { Decimal::new(1650, 2) },
                if c_prm > Decimal::ZERO { c_prm } else { Decimal::new(3300, 2) },
                fijo,
                if canal.trim().is_empty() {
                    "MercadoLibre".to_string()
                } else {
                    canal.trim().to_string()
                },
                if metodo.trim().is_empty() {
                    "Transferencia".to_string()
                } else {
                    metodo.trim().to_string()
                },
            )
        }
        None => (
            Decimal::new(1650, 2),
            Decimal::new(1650, 2),
            Decimal::new(3300, 2),
            Decimal::ZERO,
            "MercadoLibre".to_string(),
            "Transferencia".to_string(),
        ),
    };

    let markup_pct: Decimal = sqlx::query_scalar(
        "SELECT e.porcentaje \
         FROM ventas_esquemapreciocanal e \
         INNER JOIN ventas_canalventa c ON e.canal_id = c.id \
         INNER JOIN ventas_metodopago m ON e.metodo_pago_id = m.id \
         WHERE LOWER(c.nombre) = LOWER(?) AND c.is_deleted = 0 \
           AND LOWER(m.nombre) = LOWER(?) AND m.activo = 1 \
           AND e.is_deleted = 0 \
         LIMIT 1",
    )
    .bind(&sync_canal)
    .bind(&sync_metodo)
    .fetch_optional(pool)
    .await?
    .unwrap_or(Decimal::ZERO);

    let cat_rows = sqlx::query(
        "SELECT letra, precio_ml_clasica, precio_ml_premium FROM produccion_preciocategoria",
    )
    .fetch_all(pool)
    .await?;
    let mut cat_map: HashMap<String, (Option<Decimal>, Option<Decimal>)> = HashMap::new();
    for r in cat_rows {
        let letra: String = r.get("letra");
        let p_cls: Option<Decimal> = r.get("precio_ml_clasica");
        let p_prm: Option<Decimal> = r.get("precio_ml_premium");
        cat_map.insert(letra, (p_cls, p_prm));
    }

    let insumo_rows = sqlx::query(
        "SELECT mi.modelo_id, \
                SUM(mi.cantidad * CASE WHEN i.moneda = 'USD' THEN i.costo_unitario * ? ELSE i.costo_unitario END) AS costo_ins \
         FROM produccion_modeloinsumo mi \
         INNER JOIN produccion_insumo i ON mi.insumo_id = i.id \
         WHERE mi.modelo_id IS NOT NULL \
         GROUP BY mi.modelo_id",
    )
    .bind(dolar)
    .fetch_all(pool)
    .await?;
    let mut costo_ins_map: HashMap<i64, Decimal> = HashMap::new();
    for r in insumo_rows {
        costo_ins_map.insert(r.get("modelo_id"), r.get("costo_ins"));
    }

    let stock_rows = sqlx::query(
        "SELECT u.modelo_id, COUNT(*) AS cant \
         FROM produccion_unidadfisica u \
         WHERE u.is_deleted = 0 AND u.estado_produccion = 'STOCK' \
           AND u.deposito_id IS NULL AND u.pedido_id IS NULL AND u.modelo_id IS NOT NULL \
           AND NOT EXISTS (SELECT 1 FROM ventas_detallepedido dp WHERE dp.unidad_fisica_id = u.id AND dp.is_deleted = 0) \
         GROUP BY u.modelo_id",
    )
    .fetch_all(pool)
    .await?;
    let mut stock_map: HashMap<i64, i64> = HashMap::new();
    for r in stock_rows {
        stock_map.insert(r.get("modelo_id"), r.get("cant"));
    }

    let link_rows = sqlx::query(
        "SELECT l.id, l.ml_item_id, l.ml_variation_id, l.listing_type_id, l.modelo_id, \
                m.nombre AS m_nombre, m.color AS m_color, m.categoria_precio, m.precio_lista, \
                CASE WHEN m.taller_corte_id IS NOT NULL THEN COALESCE(m.costo_corte, tc.precio_estandar_corte, 0) ELSE 0 END AS c_corte, \
                CASE WHEN m.taller_confeccion_id IS NOT NULL THEN COALESCE(m.costo_confeccion, tconf.precio_estandar_confeccion, 0) ELSE 0 END AS c_conf \
         FROM ventas_modelomercadolibre l \
         INNER JOIN produccion_modelo m ON l.modelo_id = m.id \
         LEFT JOIN produccion_taller tc ON m.taller_corte_id = tc.id \
         LEFT JOIN produccion_taller tconf ON m.taller_confeccion_id = tconf.id \
         ORDER BY l.ml_item_id ASC, l.ml_variation_id ASC \
         LIMIT ?",
    )
    .bind(lim)
    .fetch_all(pool)
    .await?;

    let hundred = Decimal::from(100);
    let mut vinculos = Vec::with_capacity(link_rows.len());
    for r in link_rows {
        let id: i64 = r.get("id");
        let ml_item_id: String = r.get("ml_item_id");
        let ml_variation_id: String = r.get::<Option<String>, _>("ml_variation_id").unwrap_or_default();
        let listing_type_raw: String = r.get::<Option<String>, _>("listing_type_id").unwrap_or_default();
        let modelo_id: i64 = r.get("modelo_id");
        let m_nombre: String = r.get("m_nombre");
        let m_color: String = r.get("m_color");
        let cat_letra: String = r.get::<Option<String>, _>("categoria_precio").unwrap_or_default();
        let precio_lista: Decimal = r.get("precio_lista");
        let c_corte: Decimal = r.get("c_corte");
        let c_conf: Decimal = r.get("c_conf");

        let com_pct = match listing_type_raw.as_str() {
            "gold_pro" => com_premium,
            "gold_special" => com_clasica,
            _ => {
                if com_clasica > Decimal::ZERO {
                    com_clasica
                } else {
                    com_default
                }
            }
        };

        let override_price = cat_map.get(&cat_letra).and_then(|(p_cls, p_prm)| {
            if listing_type_raw == "gold_pro" {
                p_prm.filter(|&v| v > Decimal::ZERO)
            } else {
                p_cls.filter(|&v| v > Decimal::ZERO)
            }
        });

        let pvp_ml = match override_price {
            Some(p) => p.round_dp(2),
            None => {
                let p_markup = precio_lista * (Decimal::ONE + (markup_pct / hundred));
                let com_eff = if com_pct >= hundred {
                    Decimal::new(9999, 2)
                } else {
                    com_pct
                };
                let mut factor = Decimal::ONE - (com_eff / hundred);
                if factor <= Decimal::ZERO {
                    factor = Decimal::new(1, 4);
                }
                (p_markup / factor).round_dp(2)
            }
        };

        let com_ars = (pvp_ml * com_pct / hundred).round_dp(2);
        let c_ins = costo_ins_map.get(&modelo_id).copied().unwrap_or(Decimal::ZERO);
        let costo_fab = (c_ins + c_corte + c_conf).round_dp(2);
        let ganancia_neta = (pvp_ml - com_ars - costo_fijo_ml - costo_fab).round_dp(2);
        let margen_pct = if pvp_ml > Decimal::ZERO {
            ((ganancia_neta / pvp_ml) * hundred).round_dp(2)
        } else {
            Decimal::ZERO
        };
        let stock_disp = stock_map.get(&modelo_id).copied().unwrap_or(0);

        vinculos.push(MlPublicacionPrecioRow {
            id,
            ml_item_id,
            ml_variation_id,
            listing_type_id: if listing_type_raw.is_empty() {
                "default".to_string()
            } else {
                listing_type_raw
            },
            modelo_id,
            modelo: format!("{} ({})", m_nombre, m_color),
            categoria_precio: if cat_letra.is_empty() {
                "-".to_string()
            } else {
                cat_letra
            },
            precio_lista_local_ars: precio_lista.round_dp(2),
            precio_ml_calculado_ars: pvp_ml,
            comision_ml_pct: com_pct.round_dp(2),
            costo_fabricacion_ars: costo_fab,
            ganancia_neta_estimada_ars: ganancia_neta,
            margen_neto_ml_pct: margen_pct,
            stock_local_disponible: stock_disp,
        });
    }

    Ok(MlPublicacionesPreciosReport {
        total_vinculos: vinculos.len(),
        vinculos,
    })
}

#[derive(Debug, Serialize)]
pub struct MlPushItemPreview {
    pub ml_item_id: String,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub ml_variation_id: Option<String>,
    pub price: String,
}

#[derive(Debug, Serialize)]
pub struct MlSimularPushReport {
    pub modo: String,
    pub modelos_evaluados: usize,
    pub modelos_omitidos_sin_vinculo: usize,
    pub items_a_actualizar_count: usize,
    pub conflictos_detectados: BTreeMap<String, Vec<String>>,
    pub items_preview: Vec<MlPushItemPreview>,
}

pub async fn ml_simular_push_precios(
    pool: &MySqlPool,
    modelo_filtro: Option<&str>,
    categoria_precio: Option<&str>,
) -> Result<MlSimularPushReport> {
    let cfg = sqlx::query(
        "SELECT ml_comision_porcentaje, ml_comision_clasica_porcentaje, \
                ml_comision_premium_porcentaje, ml_sync_canal, ml_sync_metodo_pago \
         FROM produccion_configuracionintegraciones LIMIT 1",
    )
    .fetch_optional(pool)
    .await?;

    let (com_default, com_clasica, com_premium, sync_canal, sync_metodo) = match cfg {
        Some(r) => {
            let c_def: Decimal = r.get("ml_comision_porcentaje");
            let c_cls: Decimal = r.get("ml_comision_clasica_porcentaje");
            let c_prm: Decimal = r.get("ml_comision_premium_porcentaje");
            let canal: String = r.get("ml_sync_canal");
            let metodo: String = r.get("ml_sync_metodo_pago");
            (
                if c_def > Decimal::ZERO { c_def } else { Decimal::new(1650, 2) },
                if c_cls > Decimal::ZERO { c_cls } else { Decimal::new(1650, 2) },
                if c_prm > Decimal::ZERO { c_prm } else { Decimal::new(3300, 2) },
                if canal.trim().is_empty() { "MercadoLibre".to_string() } else { canal.trim().to_string() },
                if metodo.trim().is_empty() { "Transferencia".to_string() } else { metodo.trim().to_string() },
            )
        }
        None => (
            Decimal::new(1650, 2),
            Decimal::new(1650, 2),
            Decimal::new(3300, 2),
            "MercadoLibre".to_string(),
            "Transferencia".to_string(),
        ),
    };

    let markup_pct: Decimal = sqlx::query_scalar(
        "SELECT e.porcentaje \
         FROM ventas_esquemapreciocanal e \
         INNER JOIN ventas_canalventa c ON e.canal_id = c.id \
         INNER JOIN ventas_metodopago m ON e.metodo_pago_id = m.id \
         WHERE LOWER(c.nombre) = LOWER(?) AND c.is_deleted = 0 \
           AND LOWER(m.nombre) = LOWER(?) AND m.activo = 1 \
           AND e.is_deleted = 0 \
         LIMIT 1",
    )
    .bind(&sync_canal)
    .bind(&sync_metodo)
    .fetch_optional(pool)
    .await?
    .unwrap_or(Decimal::ZERO);

    let cat_rows = sqlx::query(
        "SELECT letra, precio_ml_clasica, precio_ml_premium FROM produccion_preciocategoria",
    )
    .fetch_all(pool)
    .await?;
    let mut cat_map: HashMap<String, (Option<Decimal>, Option<Decimal>)> = HashMap::new();
    for r in cat_rows {
        cat_map.insert(
            r.get("letra"),
            (r.get("precio_ml_clasica"), r.get("precio_ml_premium")),
        );
    }

    let filtro_mod = modelo_filtro
        .map(|s| s.trim().to_lowercase())
        .filter(|s| !s.is_empty());
    let filtro_cat = categoria_precio
        .map(|s| s.trim().to_lowercase())
        .filter(|s| !s.is_empty());

    let modelo_rows = sqlx::query(
        "SELECT id, nombre, categoria_precio, precio_lista \
         FROM produccion_modelo WHERE is_deleted = 0 ORDER BY nombre ASC, talle ASC",
    )
    .fetch_all(pool)
    .await?;

    let link_rows = sqlx::query(
        "SELECT modelo_id, ml_item_id, ml_variation_id, listing_type_id \
         FROM ventas_modelomercadolibre ORDER BY id ASC",
    )
    .fetch_all(pool)
    .await?;

    let mut links_by_modelo: HashMap<i64, Vec<(String, Option<String>, String)>> = HashMap::new();
    for r in link_rows {
        let mid: i64 = r.get("modelo_id");
        let item_id: String = r.get("ml_item_id");
        let var_id: Option<String> = r
            .get::<Option<String>, _>("ml_variation_id")
            .map(|s| s.trim().to_string())
            .filter(|s| !s.is_empty());
        let lt: String = r
            .get::<Option<String>, _>("listing_type_id")
            .unwrap_or_default();
        links_by_modelo
            .entry(mid)
            .or_default()
            .push((item_id.trim().to_string(), var_id, lt));
    }

    let hundred = Decimal::from(100);
    let mut modelos_evaluados = 0usize;
    let mut skipped = 0usize;
    let mut by_target: BTreeMap<(String, Option<String>), Decimal> = BTreeMap::new();
    let mut conflicts: BTreeMap<String, BTreeSet<String>> = BTreeMap::new();

    for r in modelo_rows {
        let mid: i64 = r.get("id");
        let nombre: String = r.get("nombre");
        let cat_letra: String = r.get::<Option<String>, _>("categoria_precio").unwrap_or_default();
        if let Some(ref fm) = filtro_mod {
            if !nombre.to_lowercase().contains(fm) {
                continue;
            }
        }
        if let Some(ref fc) = filtro_cat {
            if cat_letra.to_lowercase() != *fc {
                continue;
            }
        }
        modelos_evaluados += 1;
        let precio_lista: Decimal = r.get("precio_lista");

        let Some(links) = links_by_modelo.get(&mid) else {
            skipped += 1;
            continue;
        };
        if links.is_empty() {
            skipped += 1;
            continue;
        }

        for (ml_id, var_id, lt) in links {
            if ml_id.is_empty() {
                continue;
            }
            let com_pct = match lt.as_str() {
                "gold_pro" => com_premium,
                "gold_special" => com_clasica,
                _ => {
                    if com_clasica > Decimal::ZERO {
                        com_clasica
                    } else {
                        com_default
                    }
                }
            };
            let override_price = cat_map.get(&cat_letra).and_then(|(p_cls, p_prm)| {
                if lt == "gold_pro" {
                    p_prm.filter(|&v| v > Decimal::ZERO)
                } else {
                    p_cls.filter(|&v| v > Decimal::ZERO)
                }
            });
            let price = match override_price {
                Some(p) => p.round_dp(2),
                None => {
                    let p_mk = precio_lista * (Decimal::ONE + markup_pct / hundred);
                    let com_eff = if com_pct >= hundred {
                        Decimal::new(9999, 2)
                    } else {
                        com_pct
                    };
                    let factor = (Decimal::ONE - com_eff / hundred).max(Decimal::new(1, 4));
                    (p_mk / factor).round_dp(2)
                }
            };

            let key = (ml_id.clone(), var_id.clone());
            if let Some(&prev) = by_target.get(&key) {
                if prev != price {
                    let set = conflicts.entry(ml_id.clone()).or_default();
                    set.insert(format!("{:.2}", prev));
                    set.insert(format!("{:.2}", price));
                }
            } else {
                by_target.insert(key, price);
            }
        }
    }

    let items_total = by_target.len();
    let items_preview: Vec<MlPushItemPreview> = by_target
        .into_iter()
        .take(50)
        .map(|((ml_item_id, ml_variation_id), price)| MlPushItemPreview {
            ml_item_id,
            ml_variation_id,
            price: format!("{:.2}", price),
        })
        .collect();
    let conflictos_detectados: BTreeMap<String, Vec<String>> = conflicts
        .into_iter()
        .map(|(k, v)| (k, v.into_iter().collect()))
        .collect();

    Ok(MlSimularPushReport {
        modo: "DRY_RUN_LOCAL (sin llamadas HTTP externas)".to_string(),
        modelos_evaluados,
        modelos_omitidos_sin_vinculo: skipped,
        items_a_actualizar_count: items_total,
        conflictos_detectados,
        items_preview,
    })
}

#[derive(Debug, Clone, serde::Deserialize)]
pub struct MlStatusUpdateInput {
    pub ml_order_id: String,
    pub status: String,
}

#[derive(Debug, Serialize)]
pub struct MlSyncDetail {
    pub ml_order_id: String,
    pub pedido_id: i64,
    pub old_status: String,
    pub new_status: String,
    pub nuevo_envio: Option<String>,
    pub fallback_logistico: Option<String>,
}

#[derive(Debug, Serialize)]
pub struct MlSyncStatusesReport {
    pub dry_run: bool,
    pub total_updates: usize,
    pub actualizados: usize,
    pub omitidos: usize,
    pub detalles: Vec<MlSyncDetail>,
}

pub async fn ml_last_sync_at_max(pool: &MySqlPool) -> Result<Option<String>> {
    let dt: Option<chrono::NaiveDateTime> = sqlx::query_scalar(
        "SELECT MAX(ml_last_sync_at) FROM ventas_pedidoexternovinculo WHERE source = 'MERCADOLIBRE'",
    )
    .fetch_one(pool)
    .await?;
    Ok(dt.map(|d| d.format("%Y-%m-%d %H:%M:%S").to_string()))
}

fn map_ml_status(ml_status: &str) -> (Option<&'static str>, Option<&'static str>) {
    let envio = match ml_status {
        "ready_to_ship" => Some("ENVIAR"),
        "shipped" => Some("EN_CAMINO"),
        "delivered" => Some("ENTREGADO"),
        "cancelled" | "refunded" => Some("DEVOLUCION"),
        _ => None,
    };
    let logistico = match ml_status {
        "confirmed" | "paid" | "partially_refunded" => Some("En Producción"),
        "payment_required" | "payment_in_process" => Some("Pendiente de Pago"),
        _ => None,
    };
    (envio, logistico)
}

fn envio_a_logistico(envio: &str) -> Option<&'static str> {
    match envio {
        "ENVIAR" | "EN_CAMINO" => Some("Proceso de Envío"),
        "ENTREGADO" | "CAMBIO_ENTREGADO" => Some("Finalizado"),
        "DEVOLUCION" => Some("Devolución"),
        "CAMBIO" | "CAMBIO_ENVIAR" | "CAMBIO_EN_CAMINO" => Some("Cambio"),
        _ => None,
    }
}

pub async fn ml_aplicar_status_updates(
    pool: &MySqlPool,
    updates: &[MlStatusUpdateInput],
    dry_run: bool,
) -> Result<MlSyncStatusesReport> {
    let mut actualizados = 0usize;
    let mut omitidos = 0usize;
    let mut detalles = Vec::new();
    let now = chrono::Utc::now().naive_utc();

    for upd in updates {
        let ml_order_id = upd.ml_order_id.trim();
        let new_status = upd.status.trim();
        if ml_order_id.is_empty() || new_status.is_empty() {
            omitidos += 1;
            continue;
        }

        let row = sqlx::query(
            "SELECT v.id AS vinculo_id, v.pedido_id, v.ml_last_status, p.estado_envio \
             FROM ventas_pedidoexternovinculo v \
             JOIN ventas_pedido p ON p.id = v.pedido_id AND p.is_deleted = 0 \
             WHERE v.source = 'MERCADOLIBRE' AND v.external_id = ? LIMIT 1",
        )
        .bind(ml_order_id)
        .fetch_optional(pool)
        .await?;

        let Some(r) = row else {
            omitidos += 1;
            continue;
        };

        let vinculo_id: i64 = r.get("vinculo_id");
        let pedido_id: i64 = r.get("pedido_id");
        let old_status: String = r.get("ml_last_status");
        let cur_envio: String = r.get("estado_envio");

        if old_status == new_status {
            omitidos += 1;
            continue;
        }

        let (nuevo_envio, fallback_logistico) = map_ml_status(new_status);
        if nuevo_envio.is_none() && fallback_logistico.is_none() {
            omitidos += 1;
            continue;
        }

        if !dry_run {
            let mut tx = pool.begin().await?;
            if let Some(env_code) = nuevo_envio {
                if cur_envio != env_code {
                    sqlx::query("UPDATE ventas_pedido SET estado_envio = ? WHERE id = ?")
                        .bind(env_code)
                        .bind(pedido_id)
                        .execute(&mut *tx)
                        .await?;
                    sqlx::query(
                        "INSERT INTO ventas_movimientoenvio \
                         (estado, tramo, costo, notas, fecha, pedido_id, registrado_por_id, \
                          numero_seguimiento, correo_consultado_en, correo_error, correo_estado, \
                          correo_eventos_json, correo_etiqueta_pdf) \
                         VALUES (?, 'IDA', NULL, ?, ?, ?, NULL, '', NULL, '', '', NULL, NULL)",
                    )
                    .bind(env_code)
                    .bind(format!(
                        "Actualizado automáticamente desde Mercado Libre (status: {new_status})"
                    ))
                    .bind(now)
                    .bind(pedido_id)
                    .execute(&mut *tx)
                    .await?;

                    if let Some(log_name) = envio_a_logistico(env_code) {
                        let est_id: Option<i64> = sqlx::query_scalar(
                            "SELECT id FROM ventas_estadopedido WHERE nombre = ? AND is_deleted = 0 LIMIT 1",
                        )
                        .bind(log_name)
                        .fetch_optional(&mut *tx)
                        .await?;
                        if let Some(eid) = est_id {
                            sqlx::query("UPDATE ventas_pedido SET estado_logistico_id = ? WHERE id = ?")
                                .bind(eid)
                                .bind(pedido_id)
                                .execute(&mut *tx)
                                .await?;
                        }
                    }
                }
            } else if let Some(log_name) = fallback_logistico {
                let est_id: Option<i64> = sqlx::query_scalar(
                    "SELECT id FROM ventas_estadopedido WHERE nombre = ? AND is_deleted = 0 LIMIT 1",
                )
                .bind(log_name)
                .fetch_optional(&mut *tx)
                .await?;
                let final_est_id = if let Some(eid) = est_id {
                    eid
                } else {
                    let ins = sqlx::query(
                        "INSERT INTO ventas_estadopedido (nombre, deleted_at, deleted_by_id, is_deleted, color, icono) \
                         VALUES (?, NULL, NULL, 0, '#6b7280', 'fa-tag')",
                    )
                    .bind(log_name)
                    .execute(&mut *tx)
                    .await?;
                    ins.last_insert_id() as i64
                };
                sqlx::query("UPDATE ventas_pedido SET estado_logistico_id = ? WHERE id = ?")
                    .bind(final_est_id)
                    .bind(pedido_id)
                    .execute(&mut *tx)
                    .await?;
            }

            sqlx::query(
                "INSERT INTO notificaciones_notificacion \
                 (tipo, titulo, mensaje, enlace, leida, fecha, usuario_id) \
                 VALUES ('INFO', ?, ?, ?, 0, ?, NULL)",
            )
            .bind(format!("Status ML actualizado: Pedido #{pedido_id}"))
            .bind(format!(
                "Pedido #{pedido_id} (ML #{ml_order_id}): {} → {new_status}.",
                if old_status.is_empty() { "(ninguno)" } else { &old_status }
            ))
            .bind(format!("/ventas/pedidos/{pedido_id}/"))
            .bind(now)
            .execute(&mut *tx)
            .await?;

            sqlx::query(
                "UPDATE ventas_pedidoexternovinculo SET ml_last_status = ?, ml_last_sync_at = ? WHERE id = ?",
            )
            .bind(new_status)
            .bind(now)
            .bind(vinculo_id)
            .execute(&mut *tx)
            .await?;

            tx.commit().await?;
        }

        actualizados += 1;
        detalles.push(MlSyncDetail {
            ml_order_id: ml_order_id.to_string(),
            pedido_id,
            old_status: if old_status.is_empty() {
                "(ninguno)".to_string()
            } else {
                old_status
            },
            new_status: new_status.to_string(),
            nuevo_envio: nuevo_envio.map(|s| s.to_string()),
            fallback_logistico: fallback_logistico.map(|s| s.to_string()),
        });
    }

    Ok(MlSyncStatusesReport {
        dry_run,
        total_updates: updates.len(),
        actualizados,
        omitidos,
        detalles,
    })
}

#[derive(Debug, Clone, serde::Deserialize)]
pub struct MlClaimInput {
    pub ml_claim_id: String,
    pub ml_order_id: String,
    #[serde(rename = "type", default)]
    pub claim_type: String,
    #[serde(default)]
    pub status: String,
    #[serde(default)]
    pub date_created: Option<String>,
    #[serde(default)]
    pub raw_json: Option<String>,
}

#[derive(Debug, Serialize)]
pub struct MlSyncClaimsReport {
    pub dry_run: bool,
    pub total_claims: usize,
    pub sincronizados: usize,
    pub creados: usize,
    pub actualizados: usize,
    pub omitidos: usize,
}

pub async fn ml_sync_claims(
    pool: &MySqlPool,
    claims: &[MlClaimInput],
    dry_run: bool,
) -> Result<MlSyncClaimsReport> {
    let mut sincronizados = 0usize;
    let mut creados = 0usize;
    let mut actualizados = 0usize;
    let mut omitidos = 0usize;
    let now = chrono::Utc::now().naive_utc();

    for c in claims {
        let cid = c.ml_claim_id.trim();
        let oid = c.ml_order_id.trim();
        if cid.is_empty() || oid.is_empty() {
            omitidos += 1;
            continue;
        }
        let pedido_id: Option<i64> = sqlx::query_scalar(
            "SELECT pedido_id FROM ventas_pedidoexternovinculo \
             WHERE source = 'MERCADOLIBRE' AND external_id = ? LIMIT 1",
        )
        .bind(oid)
        .fetch_optional(pool)
        .await?;

        let existing_id: Option<i64> = sqlx::query_scalar(
            "SELECT id FROM ventas_mlorderclaim WHERE ml_claim_id = ? AND ml_order_id = ? LIMIT 1",
        )
        .bind(cid)
        .bind(oid)
        .fetch_optional(pool)
        .await?;

        let parsed_dt = c
            .date_created
            .as_deref()
            .and_then(|s| {
                chrono::DateTime::parse_from_rfc3339(s)
                    .map(|d| d.naive_utc())
                    .ok()
                    .or_else(|| chrono::NaiveDateTime::parse_from_str(s, "%Y-%m-%d %H:%M:%S").ok())
            })
            .unwrap_or(now);

        if existing_id.is_some() {
            actualizados += 1;
        } else {
            creados += 1;
        }
        sincronizados += 1;

        if !dry_run {
            let mut tx = pool.begin().await?;
            let raw = c.raw_json.as_deref().unwrap_or("{}");
            if let Some(eid) = existing_id {
                sqlx::query(
                    "UPDATE ventas_mlorderclaim \
                     SET pedido_id = ?, claim_type = ?, status = ?, date_created = ?, raw_json = ?, synced_at = ? \
                     WHERE id = ?",
                )
                .bind(pedido_id)
                .bind(c.claim_type.chars().take(30).collect::<String>())
                .bind(c.status.chars().take(20).collect::<String>())
                .bind(parsed_dt)
                .bind(raw)
                .bind(now)
                .bind(eid)
                .execute(&mut *tx)
                .await?;
            } else {
                sqlx::query(
                    "INSERT INTO ventas_mlorderclaim \
                     (ml_claim_id, ml_order_id, claim_type, status, raw_json, date_created, created_at, synced_at, pedido_id) \
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)",
                )
                .bind(cid)
                .bind(oid)
                .bind(c.claim_type.chars().take(30).collect::<String>())
                .bind(c.status.chars().take(20).collect::<String>())
                .bind(raw)
                .bind(parsed_dt)
                .bind(now)
                .bind(now)
                .bind(pedido_id)
                .execute(&mut *tx)
                .await?;

                let ref_txt = match pedido_id {
                    Some(pid) => format!("Pedido #{pid}"),
                    None => format!("ML #{oid} (sin importar)"),
                };
                sqlx::query(
                    "INSERT INTO notificaciones_notificacion \
                     (tipo, titulo, mensaje, enlace, leida, fecha, usuario_id) \
                     VALUES ('NUEVO_RECLAMO_ML', ?, ?, '/ventas/importaciones/mercadolibre/?vista=reclamos', 0, ?, NULL)",
                )
                .bind(format!("Nuevo reclamo ML: {} — {ref_txt}", c.claim_type))
                .bind(format!("ML Claim #{cid} ({}, {}) en {ref_txt}.", c.claim_type, c.status))
                .bind(now)
                .execute(&mut *tx)
                .await?;
            }
            tx.commit().await?;
        }
    }

    Ok(MlSyncClaimsReport {
        dry_run,
        total_claims: claims.len(),
        sincronizados,
        creados,
        actualizados,
        omitidos,
    })
}

#[derive(Debug, Clone, serde::Deserialize)]
pub struct MlOrderArchiveInput {
    pub ml_order_id: String,
    #[serde(default)]
    pub status: String,
    #[serde(default)]
    pub shipping_status: String,
    #[serde(default)]
    pub has_live_payment: bool,
    #[serde(default)]
    pub last_updated: Option<String>,
}

#[derive(Debug, Serialize)]
pub struct MlAutoArchivarReport {
    pub dry_run: bool,
    pub desarchivadas: Vec<String>,
    pub archivadas: Vec<(String, String)>,
}

pub async fn ml_auto_archivar(
    pool: &MySqlPool,
    orders: &[MlOrderArchiveInput],
    dry_run: bool,
) -> Result<MlAutoArchivarReport> {
    let now = chrono::Utc::now().naive_utc();
    let desde_desarchivo = now - chrono::Duration::days(30);
    let gracia_orden = now - chrono::Duration::days(15);
    let gracia_reclamo = now - chrono::Duration::days(30);

    // 1. Reabiertas (open/under_review claims or unread buyer messages in last 30 days)
    let mut reopen_ids: std::collections::HashSet<String> = sqlx::query_scalar::<_, String>(
        "SELECT DISTINCT ml_order_id FROM ventas_mlorderclaim \
         WHERE status IN ('open', 'under_review') AND date_created >= ?",
    )
    .bind(desde_desarchivo)
    .fetch_all(pool)
    .await?
    .into_iter()
    .collect();

    let unread_msgs: Vec<String> = sqlx::query_scalar(
        "SELECT DISTINCT ml_order_id FROM ventas_mlordermessage \
         WHERE is_unread = 1 AND date_created >= ? AND sender_role != 'seller'",
    )
    .bind(desde_desarchivo)
    .fetch_all(pool)
    .await?;
    reopen_ids.extend(unread_msgs);

    let ignored_rows: Vec<String> = sqlx::query_scalar(
        "SELECT external_id FROM ventas_pedidoexternoignorado WHERE source = 'MERCADOLIBRE'",
    )
    .fetch_all(pool)
    .await?;
    let ignored_set: std::collections::HashSet<String> = ignored_rows.iter().cloned().collect();

    let desarchivadas: Vec<String> = ignored_rows
        .into_iter()
        .filter(|id| reopen_ids.contains(id))
        .collect();

    if !dry_run && !desarchivadas.is_empty() {
        for oid in &desarchivadas {
            sqlx::query(
                "DELETE FROM ventas_pedidoexternoignorado WHERE source = 'MERCADOLIBRE' AND external_id = ?",
            )
            .bind(oid)
            .execute(pool)
            .await?;
        }
    }

    // 2. Candidatas a archivar
    let all_unread: std::collections::HashSet<String> = sqlx::query_scalar::<_, String>(
        "SELECT DISTINCT ml_order_id FROM ventas_mlordermessage WHERE is_unread = 1 AND sender_role != 'seller'",
    )
    .fetch_all(pool)
    .await?
    .into_iter()
    .collect();

    let claim_rows = sqlx::query(
        "SELECT ml_order_id, status, date_created FROM ventas_mlorderclaim",
    )
    .fetch_all(pool)
    .await?;
    let mut claims_by_order: std::collections::HashMap<String, Vec<(String, Option<chrono::NaiveDateTime>)>> =
        std::collections::HashMap::new();
    for r in claim_rows {
        let oid: String = r.get("ml_order_id");
        let st: String = r.get("status");
        let dc: Option<chrono::NaiveDateTime> = r.get("date_created");
        claims_by_order.entry(oid).or_default().push((st, dc));
    }

    let mut archivadas: Vec<(String, String)> = Vec::new();
    for o in orders {
        let oid = o.ml_order_id.trim();
        if oid.is_empty() || ignored_set.contains(oid) || all_unread.contains(oid) {
            continue;
        }
        let blocked_by_claim = claims_by_order.get(oid).is_some_and(|list| {
            list.iter().any(|(st, dc)| {
                st == "open" || st == "under_review" || dc.is_none_or(|d| d >= gracia_reclamo)
            })
        });
        if blocked_by_claim {
            continue;
        }
        let dt = o.last_updated.as_deref().and_then(|s| {
            chrono::DateTime::parse_from_rfc3339(s)
                .map(|d| d.naive_utc())
                .ok()
                .or_else(|| chrono::NaiveDateTime::parse_from_str(s, "%Y-%m-%d %H:%M:%S").ok())
        });
        if dt.is_none_or(|d| d > gracia_orden) {
            continue;
        }
        let motivo = if o.status.eq_ignore_ascii_case("cancelled") && !o.has_live_payment {
            Some("cancelled >= 15d sin pago vivo".to_string())
        } else if o.shipping_status.eq_ignore_ascii_case("delivered") {
            Some("delivered >= 15d".to_string())
        } else {
            None
        };
        if let Some(m) = motivo {
            if !dry_run {
                sqlx::query(
                    "INSERT INTO ventas_pedidoexternoignorado (source, external_id, created_at) \
                     VALUES ('MERCADOLIBRE', ?, ?)",
                )
                .bind(oid)
                .bind(now)
                .execute(pool)
                .await?;
            }
            archivadas.push((oid.to_string(), m));
        }
    }

    Ok(MlAutoArchivarReport {
        dry_run,
        desarchivadas,
        archivadas,
    })
}

pub async fn ml_vincular_pending_item(
    pool: &MySqlPool,
    pending_id: i64,
    modelo_id: i64,
    listing_type_id: &str,
) -> Result<String> {
    let mut tx = pool.begin().await?;
    let row = sqlx::query(
        "SELECT ml_item_id, ml_item_title FROM ventas_mlpendingitem WHERE id = ? LIMIT 1",
    )
    .bind(pending_id)
    .fetch_optional(&mut *tx)
    .await?
    .ok_or_else(|| anyhow::anyhow!("MLPendingItem #{pending_id} no encontrado"))?;

    let ml_item_id: String = row.get("ml_item_id");
    let ml_item_title: String = row.get("ml_item_title");
    let lt = if listing_type_id.trim().is_empty() {
        "gold_special"
    } else {
        listing_type_id.trim()
    };

    let existing: Option<i64> = sqlx::query_scalar(
        "SELECT id FROM ventas_modelomercadolibre WHERE ml_item_id = ? LIMIT 1",
    )
    .bind(&ml_item_id)
    .fetch_optional(&mut *tx)
    .await?;

    if let Some(eid) = existing {
        sqlx::query(
            "UPDATE ventas_modelomercadolibre SET modelo_id = ?, listing_type_id = ? WHERE id = ?",
        )
        .bind(modelo_id)
        .bind(lt)
        .bind(eid)
        .execute(&mut *tx)
        .await?;
    } else {
        sqlx::query(
            "INSERT INTO ventas_modelomercadolibre \
             (ml_item_id, notas, modelo_id, ml_variation_id, listing_type_id) \
             VALUES (?, ?, ?, NULL, ?)",
        )
        .bind(&ml_item_id)
        .bind(ml_item_title.chars().take(250).collect::<String>())
        .bind(modelo_id)
        .bind(lt)
        .execute(&mut *tx)
        .await?;
    }

    sqlx::query(
        "UPDATE ventas_mlpendingitem SET resolved = 1, suggested_modelo_id = ? WHERE id = ?",
    )
    .bind(modelo_id)
    .bind(pending_id)
    .execute(&mut *tx)
    .await?;

    tx.commit().await?;
    Ok(ml_item_id)
}

pub async fn ml_descartar_pending_item(pool: &MySqlPool, pending_id: i64) -> Result<()> {
    sqlx::query("UPDATE ventas_mlpendingitem SET resolved = 1 WHERE id = ?")
        .bind(pending_id)
        .execute(pool)
        .await?;
    Ok(())
}

pub async fn ml_list_open_claims(pool: &MySqlPool) -> Result<Vec<(i64, String, String)>> {
    let rows = sqlx::query(
        "SELECT id, ml_claim_id, ml_order_id FROM ventas_mlorderclaim \
         WHERE LOWER(status) IN ('open', 'opened', 'under_review')",
    )
    .fetch_all(pool)
    .await?;
    Ok(rows
        .into_iter()
        .map(|r| (r.get("id"), r.get("ml_claim_id"), r.get("ml_order_id")))
        .collect())
}

pub async fn ml_close_claim_and_chat(
    pool: &MySqlPool,
    claim_pk: i64,
    ml_claim_id: &str,
) -> Result<()> {
    sqlx::query("UPDATE ventas_mlorderclaim SET status = 'closed' WHERE id = ?")
        .bind(claim_pk)
        .execute(pool)
        .await?;
    sqlx::query(
        "UPDATE chat_center_conversacionchat \
         SET estado = 'cerrado', marcado_en_curso = 0, no_leido = 0, \
             cantidad_no_leidos = 0, actualizado_en = NOW(6) \
         WHERE canal = 'ml_reclamo' AND identificador_externo = ?",
    )
    .bind(ml_claim_id)
    .execute(pool)
    .await?;
    Ok(())
}

fn parse_ml_datetime_utc(raw: Option<&str>) -> chrono::NaiveDateTime {
    if let Some(s) = raw.map(str::trim).filter(|s| !s.is_empty()) {
        if let Ok(dt) = chrono::DateTime::parse_from_rfc3339(s) {
            return dt.with_timezone(&chrono::Utc).naive_utc();
        }
        if let Ok(ndt) = chrono::NaiveDateTime::parse_from_str(s, "%Y-%m-%d %H:%M:%S") {
            return ndt;
        }
        if let Ok(ndt) = chrono::NaiveDateTime::parse_from_str(s, "%Y-%m-%d %H:%M:%S%.f") {
            return ndt;
        }
    }
    chrono::Utc::now().naive_utc()
}

pub async fn ml_sync_questions(
    pool: &MySqlPool,
    questions: &[serde_json::Value],
    reconcile_missing: bool,
) -> Result<(usize, usize)> {
    let mut upserted = 0usize;
    let mut seen_ids: BTreeSet<String> = BTreeSet::new();

    for q in questions {
        let ml_question_id = q
            .get("ml_question_id")
            .and_then(|v| {
                v.as_str()
                    .map(|s| s.trim().to_string())
                    .or_else(|| v.as_i64().map(|n| n.to_string()))
            })
            .unwrap_or_default();
        if ml_question_id.is_empty() {
            continue;
        }
        seen_ids.insert(ml_question_id.clone());

        let ml_item_id = q
            .get("ml_item_id")
            .and_then(|v| v.as_str())
            .unwrap_or("")
            .trim()
            .to_string();
        let ml_item_title = q
            .get("ml_item_title")
            .and_then(|v| v.as_str())
            .unwrap_or("")
            .trim()
            .chars()
            .take(255)
            .collect::<String>();
        let question_text = q
            .get("question_text")
            .and_then(|v| v.as_str())
            .unwrap_or("")
            .to_string();
        let status = q
            .get("status")
            .and_then(|v| v.as_str())
            .map(|s| s.trim().to_ascii_lowercase())
            .filter(|s| !s.is_empty())
            .unwrap_or_else(|| "unanswered".to_string());
        let answer_text = q
            .get("answer_text")
            .and_then(|v| v.as_str())
            .unwrap_or("")
            .to_string();
        let date_created = parse_ml_datetime_utc(q.get("date_created").and_then(|v| v.as_str()));

        let existing: Option<(i64, String)> = sqlx::query(
            "SELECT id, COALESCE(status, '') AS status FROM ventas_mlquestion WHERE ml_question_id = ? LIMIT 1",
        )
        .bind(&ml_question_id)
        .fetch_optional(pool)
        .await?
        .map(|r| (r.get("id"), r.get("status")));

        if let Some((qid, cur_status)) = existing {
            let cur_low = cur_status.trim().to_ascii_lowercase();
            // Never resurrect already answered or archived questions back to unanswered
            if matches!(cur_low.as_str(), "answered" | "closed_unanswered") {
                continue;
            }
            sqlx::query(
                "UPDATE ventas_mlquestion \
                 SET ml_item_id = ?, ml_item_title = CASE WHEN ? != '' THEN ? ELSE ml_item_title END, \
                     question_text = ?, status = ?, answer_text = ?, date_created = ? \
                 WHERE id = ?",
            )
            .bind(&ml_item_id)
            .bind(&ml_item_title)
            .bind(&ml_item_title)
            .bind(&question_text)
            .bind(&status)
            .bind(&answer_text)
            .bind(date_created)
            .bind(qid)
            .execute(pool)
            .await?;
            upserted += 1;
        } else {
            sqlx::query(
                "INSERT INTO ventas_mlquestion \
                 (ml_question_id, ml_item_id, ml_item_title, question_text, status, answer_text, date_created, answered_at, created_at) \
                 VALUES (?, ?, ?, ?, ?, ?, ?, NULL, NOW(6))",
            )
            .bind(&ml_question_id)
            .bind(&ml_item_id)
            .bind(&ml_item_title)
            .bind(&question_text)
            .bind(&status)
            .bind(&answer_text)
            .bind(date_created)
            .execute(pool)
            .await?;
            upserted += 1;
        }
    }

    let mut auto_closed = 0usize;
    if reconcile_missing {
        let local_unanswered = sqlx::query(
            "SELECT id, ml_question_id FROM ventas_mlquestion WHERE LOWER(status) = 'unanswered'",
        )
        .fetch_all(pool)
        .await?;
        for r in local_unanswered {
            let pk: i64 = r.get("id");
            let qid: String = r.get("ml_question_id");
            if !seen_ids.contains(&qid) {
                sqlx::query(
                    "UPDATE ventas_mlquestion \
                     SET status = 'answered', answered_at = COALESCE(answered_at, NOW(6)) \
                     WHERE id = ?",
                )
                .bind(pk)
                .execute(pool)
                .await?;
                let _ = sqlx::query(
                    "UPDATE chat_center_conversacionchat \
                     SET no_leido = 0, cantidad_no_leidos = 0, estado = 'cerrado', actualizado_en = NOW(6) \
                     WHERE canal = 'ml_pregunta' AND (ml_question_id = ? OR identificador_externo = ?)",
                )
                .bind(pk)
                .bind(&qid)
                .execute(pool)
                .await;
                auto_closed += 1;
            }
        }
    }

    Ok((upserted, auto_closed))
}

pub async fn ml_sync_messages(
    pool: &MySqlPool,
    messages: &[serde_json::Value],
) -> Result<usize> {
    let mut upserted = 0usize;

    for m in messages {
        let ml_message_id = m
            .get("ml_message_id")
            .and_then(|v| {
                v.as_str()
                    .map(|s| s.trim().to_string())
                    .or_else(|| v.as_i64().map(|n| n.to_string()))
            })
            .unwrap_or_default();
        let ml_order_id = m
            .get("ml_order_id")
            .and_then(|v| {
                v.as_str()
                    .map(|s| s.trim().to_string())
                    .or_else(|| v.as_i64().map(|n| n.to_string()))
            })
            .unwrap_or_default();
        if ml_message_id.is_empty() || ml_order_id.is_empty() {
            continue;
        }

        let sender_role = m
            .get("sender_role")
            .and_then(|v| v.as_str())
            .map(|s| s.trim().to_ascii_lowercase())
            .filter(|s| !s.is_empty())
            .unwrap_or_else(|| "buyer".to_string());
        let is_seller = matches!(sender_role.as_str(), "seller" | "vendedor");
        let is_unread: i8 = if is_seller {
            0
        } else if m.get("is_unread").and_then(|v| v.as_bool()).unwrap_or(true) {
            1
        } else {
            0
        };
        let sender_name = m
            .get("sender_name")
            .and_then(|v| v.as_str())
            .unwrap_or("")
            .trim()
            .chars()
            .take(100)
            .collect::<String>();
        let message_text = m
            .get("message_text")
            .and_then(|v| v.as_str())
            .unwrap_or("")
            .to_string();
        let date_created = parse_ml_datetime_utc(m.get("date_created").and_then(|v| v.as_str()));

        let pedido_id: Option<i64> = sqlx::query_scalar(
            "SELECT pedido_id FROM ventas_pedidoexternovinculo \
             WHERE source = 'mercadolibre' AND external_id = ? LIMIT 1",
        )
        .bind(&ml_order_id)
        .fetch_optional(pool)
        .await?;

        let existing_id: Option<i64> = sqlx::query_scalar(
            "SELECT id FROM ventas_mlordermessage \
             WHERE ml_message_id = ? AND ml_order_id = ? LIMIT 1",
        )
        .bind(&ml_message_id)
        .bind(&ml_order_id)
        .fetch_optional(pool)
        .await?;

        if let Some(mid) = existing_id {
            // Do not re-mark locally read messages as unread
            sqlx::query(
                "UPDATE ventas_mlordermessage SET pedido_id = COALESCE(pedido_id, ?) WHERE id = ?",
            )
            .bind(pedido_id)
            .bind(mid)
            .execute(pool)
            .await?;
        } else {
            sqlx::query(
                "INSERT INTO ventas_mlordermessage \
                 (ml_message_id, ml_order_id, sender_role, sender_name, message_text, is_unread, date_created, created_at, pedido_id) \
                 VALUES (?, ?, ?, ?, ?, ?, ?, NOW(6), ?)",
            )
            .bind(&ml_message_id)
            .bind(&ml_order_id)
            .bind(&sender_role)
            .bind(&sender_name)
            .bind(&message_text)
            .bind(is_unread)
            .bind(date_created)
            .bind(pedido_id)
            .execute(pool)
            .await?;
            upserted += 1;
        }
    }

    Ok(upserted)
}

pub async fn ml_responder_pregunta_local(
    pool: &MySqlPool,
    question_id: i64,
    answer_text: &str,
) -> Result<()> {
    sqlx::query(
        "UPDATE ventas_mlquestion \
         SET answer_text = ?, status = 'answered', answered_at = NOW(6) \
         WHERE id = ?",
    )
    .bind(answer_text.trim())
    .bind(question_id)
    .execute(pool)
    .await?;
    let _ = sqlx::query(
        "UPDATE chat_center_conversacionchat \
         SET no_leido = 0, cantidad_no_leidos = 0, estado = 'cerrado', actualizado_en = NOW(6) \
         WHERE canal = 'ml_pregunta' AND ml_question_id = ?",
    )
    .bind(question_id)
    .execute(pool)
    .await;
    Ok(())
}
