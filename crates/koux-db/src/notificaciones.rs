use anyhow::Result;
use serde::Serialize;
use sqlx::{MySqlPool, Row};

#[derive(Debug, Serialize)]
pub struct NotificacionItem {
    pub id: i64,
    pub tipo: String,
    pub titulo: String,
    pub leida: bool,
}

#[derive(Debug, Serialize)]
pub struct NotificacionesResumen {
    pub total: i64,
    pub no_leidas: i64,
    pub recientes: Vec<NotificacionItem>,
}

pub async fn notificaciones_listar_alertas(
    pool: &MySqlPool,
    limite: usize,
) -> Result<NotificacionesResumen> {
    let total: i64 = sqlx::query_scalar("SELECT COUNT(*) FROM notificaciones_notificacion")
        .fetch_one(pool)
        .await?;
    let no_leidas: i64 =
        sqlx::query_scalar("SELECT COUNT(*) FROM notificaciones_notificacion WHERE leida = 0")
            .fetch_one(pool)
            .await?;

    let rows = sqlx::query(
        "SELECT id, tipo, titulo, leida \
         FROM notificaciones_notificacion \
         ORDER BY fecha DESC, id DESC \
         LIMIT ?",
    )
    .bind(limite as i64)
    .fetch_all(pool)
    .await?;

    let recientes = rows
        .into_iter()
        .map(|r| NotificacionItem {
            id: r.get("id"),
            tipo: r.get("tipo"),
            titulo: r.get("titulo"),
            leida: r.get("leida"),
        })
        .collect();

    Ok(NotificacionesResumen {
        total,
        no_leidas,
        recientes,
    })
}

#[derive(Debug, Serialize)]
pub struct GenerarAlertasReport {
    pub dry_run: bool,
    pub stock_minimo_por_modelo: u32,
    pub dias_retraso_produccion: u32,
    pub candidatas_stock_modelo: usize,
    pub candidatas_stock_insumo: usize,
    pub candidatas_retraso: usize,
    pub nuevas_generadas: usize,
}

pub async fn notificaciones_generar_alertas(
    pool: &MySqlPool,
    dry_run: bool,
) -> Result<GenerarAlertasReport> {
    let cfg_row = sqlx::query(
        "SELECT stock_minimo_por_modelo, dias_retraso_produccion \
         FROM notificaciones_configuracionalerta ORDER BY id ASC LIMIT 1",
    )
    .fetch_optional(pool)
    .await?;

    let (stock_min_modelo, dias_retraso) = if let Some(r) = cfg_row {
        (
            r.get::<u32, _>("stock_minimo_por_modelo"),
            r.get::<u32, _>("dias_retraso_produccion"),
        )
    } else {
        (2, 7)
    };

    let unread_rows = sqlx::query(
        "SELECT tipo, titulo FROM notificaciones_notificacion WHERE leida = 0",
    )
    .fetch_all(pool)
    .await?;
    let mut existing_stock = std::collections::HashSet::new();
    let mut existing_retraso = std::collections::HashSet::new();
    for r in unread_rows {
        let tipo: String = r.get("tipo");
        let titulo: String = r.get("titulo");
        if tipo == "STOCK_BAJO" {
            existing_stock.insert(titulo);
        } else if tipo == "RETRASO_PRODUCCION" {
            existing_retraso.insert(titulo);
        }
    }

    let now = chrono::Utc::now().naive_utc();
    let mut to_insert: Vec<(&'static str, String, String, String)> = Vec::new();

    // 1. Stock bajo por modelo
    let model_rows = sqlx::query(
        "SELECT m.nombre, m.talle, m.color, COUNT(u.id) AS en_stock \
         FROM produccion_modelo m \
         LEFT JOIN produccion_unidadfisica u ON u.modelo_id = m.id \
           AND u.is_deleted = 0 AND u.estado_produccion = 'STOCK' \
           AND u.deposito_id IS NULL AND u.pedido_id IS NULL \
           AND NOT EXISTS (SELECT 1 FROM ventas_detallepedido dp WHERE dp.unidad_fisica_id = u.id AND dp.is_deleted = 0) \
         WHERE m.is_deleted = 0 \
         GROUP BY m.id, m.nombre, m.talle, m.color \
         HAVING COUNT(u.id) < ?",
    )
    .bind(stock_min_modelo as i64)
    .fetch_all(pool)
    .await?;

    let mut cand_modelo = 0usize;
    for r in model_rows {
        let nombre: String = r.get("nombre");
        let talle: String = r.get("talle");
        let color: String = r.get("color");
        let en_stock: i64 = r.get("en_stock");
        let t_disp = if talle == "UNICO" || talle == "UNI" {
            "Único"
        } else {
            talle.as_str()
        };
        let modelo_str = format!("{nombre} - {t_disp} - {color}");
        let titulo = format!("Stock bajo: {modelo_str}");
        cand_modelo += 1;
        if !existing_stock.contains(&titulo) {
            existing_stock.insert(titulo.clone());
            to_insert.push((
                "STOCK_BAJO",
                titulo,
                format!(
                    "El modelo {modelo_str} tiene solo {en_stock} unidad(es) en stock (mínimo configurado: {stock_min_modelo})."
                ),
                "/produccion/modelos/".to_string(),
            ));
        }
    }

    // 2. Stock bajo de insumos
    let insumo_rows = sqlx::query(
        "SELECT i.nombre, i.unidad_medida, i.stock_minimo, \
                COALESCE(SUM(CASE WHEN mv.tipo = 'ENTRADA' THEN mv.cantidad ELSE 0 END), 0) - \
                COALESCE(SUM(CASE WHEN mv.tipo = 'SALIDA' THEN mv.cantidad ELSE 0 END), 0) AS stock_actual \
         FROM produccion_insumo i \
         LEFT JOIN produccion_movimientoinsumo mv ON mv.insumo_id = i.id \
         WHERE i.is_deleted = 0 AND i.stock_minimo > 0 \
         GROUP BY i.id, i.nombre, i.unidad_medida, i.stock_minimo \
         HAVING stock_actual < i.stock_minimo",
    )
    .fetch_all(pool)
    .await?;

    let mut cand_insumo = 0usize;
    for r in insumo_rows {
        let nombre: String = r.get("nombre");
        let um: String = r.get("unidad_medida");
        let min_st: rust_decimal::Decimal = r.get("stock_minimo");
        let stock_actual: rust_decimal::Decimal = r.get("stock_actual");
        let titulo = format!("Stock bajo insumo: {nombre}");
        cand_insumo += 1;
        if !existing_stock.contains(&titulo) {
            existing_stock.insert(titulo.clone());
            to_insert.push((
                "STOCK_BAJO",
                titulo,
                format!("El insumo {nombre} tiene {stock_actual} {um} en stock (mínimo: {min_st})."),
                "/produccion/insumos/stock/".to_string(),
            ));
        }
    }

    // 3. Retrasos en producción
    let fecha_limite = now - chrono::Duration::days(dias_retraso as i64);
    let unit_rows = sqlx::query(
        "SELECT u.id, u.estado_produccion, u.fecha_actualizacion, \
                COALESCE(m.nombre, '') AS m_nombre, \
                COALESCE(m.talle, '') AS m_talle, \
                COALESCE(m.color, '') AS m_color, \
                COALESCE(tc.nombre, '') AS corte_nombre, \
                COALESCE(tcf.nombre, '') AS conf_nombre \
         FROM produccion_unidadfisica u \
         LEFT JOIN produccion_modelo m ON m.id = u.modelo_id \
         LEFT JOIN produccion_taller tc ON tc.id = u.taller_corte_id \
         LEFT JOIN produccion_taller tcf ON tcf.id = u.taller_confeccion_id \
         WHERE u.is_deleted = 0 AND u.estado_produccion IN ('CORTE', 'CONFECCION') \
           AND u.fecha_actualizacion < ?",
    )
    .bind(fecha_limite)
    .fetch_all(pool)
    .await?;

    let mut cand_retraso = 0usize;
    for r in unit_rows {
        let uid: i64 = r.get("id");
        let est: String = r.get("estado_produccion");
        let f_act: chrono::NaiveDateTime = r.get("fecha_actualizacion");
        let m_nombre: String = r.get("m_nombre");
        let m_talle: String = r.get("m_talle");
        let m_color: String = r.get("m_color");
        let corte_nombre: String = r.get("corte_nombre");
        let conf_nombre: String = r.get("conf_nombre");
        let titulo = format!("Retraso unidad #{uid}");
        cand_retraso += 1;
        if !existing_retraso.contains(&titulo) {
            existing_retraso.insert(titulo.clone());
            let dias = (now - f_act).num_days();
            let t_disp = if m_talle == "UNICO" { "Único" } else { m_talle.as_str() };
            let taller = if est == "CORTE" { corte_nombre } else { conf_nombre };
            let taller_part = if taller.is_empty() {
                String::new()
            } else {
                format!(" en {taller}")
            };
            to_insert.push((
                "RETRASO_PRODUCCION",
                titulo,
                format!(
                    "La unidad #{uid} ({m_nombre} - {t_disp} - {m_color}) lleva {dias} días en {est}{taller_part}. Máximo configurado: {dias_retraso} días."
                ),
                format!("/produccion/unidades/{uid}/editar/"),
            ));
        }
    }

    let nuevas_generadas = to_insert.len();
    if !dry_run && !to_insert.is_empty() {
        let mut tx = pool.begin().await?;
        for (tipo, titulo, mensaje, enlace) in to_insert {
            sqlx::query(
                "INSERT INTO notificaciones_notificacion \
                 (tipo, titulo, mensaje, enlace, leida, fecha, usuario_id) \
                 VALUES (?, ?, ?, ?, 0, ?, NULL)",
            )
            .bind(tipo)
            .bind(titulo)
            .bind(mensaje)
            .bind(enlace)
            .bind(now)
            .execute(&mut *tx)
            .await?;
        }
        tx.commit().await?;
    }

    Ok(GenerarAlertasReport {
        dry_run,
        stock_minimo_por_modelo: stock_min_modelo,
        dias_retraso_produccion: dias_retraso,
        candidatas_stock_modelo: cand_modelo,
        candidatas_stock_insumo: cand_insumo,
        candidatas_retraso: cand_retraso,
        nuevas_generadas,
    })
}

#[derive(Debug, Serialize)]
pub struct GenerarAlertasFiscalesReport {
    pub dry_run: bool,
    pub periodo: String,
    pub dias_ventana: i64,
    pub vencimientos_proximos: usize,
    pub nuevas_generadas: usize,
}

pub async fn notificaciones_generar_alertas_fiscales(
    pool: &MySqlPool,
    periodo: Option<&str>,
    dias_ventana: i64,
    dry_run: bool,
) -> Result<GenerarAlertasFiscalesReport> {
    let per = periodo
        .map(|s| s.to_string())
        .unwrap_or_else(|| chrono::Local::now().format("%Y-%m").to_string());
    let vencimientos = crate::fiscal::get_vencimientos(pool, &per).await?;

    let existing_rows: Vec<String> = sqlx::query_scalar(
        "SELECT titulo FROM notificaciones_notificacion WHERE tipo = 'VENCIMIENTO_FISCAL' AND leida = 0",
    )
    .fetch_all(pool)
    .await?;
    let mut existing: std::collections::HashSet<String> = existing_rows.into_iter().collect();

    let today = chrono::Local::now().date_naive();
    let now = chrono::Utc::now().naive_utc();
    let mut proximos = 0usize;
    let mut to_insert = Vec::new();

    for v in vencimientos {
        let dias = (v.fecha_vto - today).num_days();
        if dias >= 0 && dias <= dias_ventana {
            proximos += 1;
            let titulo = format!("Vence {}", v.nombre);
            if !existing.contains(&titulo) {
                existing.insert(titulo.clone());
                let plural = if dias == 1 { "" } else { "s" };
                let mensaje = format!(
                    "{} vence el {} (en {} día{}).",
                    v.nombre,
                    v.fecha_vto.format("%d/%m/%Y"),
                    dias,
                    plural
                );
                to_insert.push((titulo, mensaje));
            }
        }
    }

    let nuevas_generadas = to_insert.len();
    if !dry_run && !to_insert.is_empty() {
        let mut tx = pool.begin().await?;
        for (titulo, mensaje) in to_insert {
            sqlx::query(
                "INSERT INTO notificaciones_notificacion \
                 (tipo, titulo, mensaje, enlace, leida, fecha, usuario_id) \
                 VALUES ('VENCIMIENTO_FISCAL', ?, ?, '/fiscal/', 0, ?, NULL)",
            )
            .bind(titulo)
            .bind(mensaje)
            .bind(now)
            .execute(&mut *tx)
            .await?;
        }
        tx.commit().await?;
    }

    Ok(GenerarAlertasFiscalesReport {
        dry_run,
        periodo: per,
        dias_ventana,
        vencimientos_proximos: proximos,
        nuevas_generadas,
    })
}
