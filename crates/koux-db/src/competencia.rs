use anyhow::Result;
use chrono::{NaiveDateTime, Utc};
use koux_core::competencia::{
    classify_model, classify_segment, extract_external_id, known_seller_meta,
    normalize_seller_name, parse_decimal_price_str, parse_rating_and_opinions, parse_ventas_min,
};
use rust_decimal::Decimal;
use serde::{Deserialize, Serialize};
use std::collections::BTreeMap;
use sqlx::{MySqlPool, Row};

#[derive(Debug, Serialize)]
pub struct CompetenciaResumen {
    pub total_publicaciones: i64,
    pub por_segmento_db: BTreeMap<String, i64>,
    pub por_segmento_recalc: BTreeMap<String, i64>,
    pub por_tipo_recalc: BTreeMap<String, i64>,
}

pub async fn competencia_resumen(pool: &MySqlPool) -> Result<CompetenciaResumen> {
    let rows = sqlx::query(
        "SELECT titulo, precio_actual, segmento \
         FROM competencia_publicacioncompetidor",
    )
    .fetch_all(pool)
    .await?;

    let mut por_segmento_db: BTreeMap<String, i64> = BTreeMap::new();
    let mut por_segmento_recalc: BTreeMap<String, i64> = BTreeMap::new();
    let mut por_tipo_recalc: BTreeMap<String, i64> = BTreeMap::new();

    for r in &rows {
        let titulo: String = r.get("titulo");
        let precio: Decimal = r.get("precio_actual");
        let seg_db: String = r.get("segmento");

        *por_segmento_db.entry(seg_db).or_insert(0) += 1;
        *por_segmento_recalc
            .entry(classify_segment(precio).to_string())
            .or_insert(0) += 1;
        *por_tipo_recalc
            .entry(classify_model(&titulo).to_string())
            .or_insert(0) += 1;
    }

    Ok(CompetenciaResumen {
        total_publicaciones: rows.len() as i64,
        por_segmento_db,
        por_segmento_recalc,
        por_tipo_recalc,
    })
}

#[derive(Debug, Serialize)]
pub struct TopCompetidorRow {
    pub competidor_id: i64,
    pub nombre: String,
    pub plataforma_principal: String,
    pub medalla_reputacion: String,
    pub es_tienda_oficial: bool,
    pub total_publicaciones: usize,
    pub publicaciones_exitosas: usize,
    pub precio_min_ars: Decimal,
    pub precio_max_ars: Decimal,
}

pub async fn competencia_top_competidores(
    pool: &MySqlPool,
    limite: usize,
) -> Result<Vec<TopCompetidorRow>> {
    let rows = sqlx::query(
        "SELECT c.id AS cid, c.nombre, c.plataforma_principal, c.medalla_reputacion, c.es_tienda_oficial, \
                p.precio_actual, p.ventas_min_est \
         FROM competencia_publicacioncompetidor p \
         INNER JOIN competencia_competidor c ON p.competidor_id = c.id \
         WHERE p.activo = 1",
    )
    .fetch_all(pool)
    .await?;

    struct Acc {
        nombre: String,
        plat: String,
        medalla: String,
        oficial: bool,
        precios: Vec<Decimal>,
        exitosas: usize,
        total: usize,
    }

    let mut map: std::collections::HashMap<i64, Acc> = std::collections::HashMap::new();
    for r in rows {
        let cid: i64 = r.get("cid");
        let precio: Decimal = r.get("precio_actual");
        let ventas: u32 = r.get("ventas_min_est");
        let entry = map.entry(cid).or_insert_with(|| Acc {
            nombre: r.get("nombre"),
            plat: r.get("plataforma_principal"),
            medalla: r.get::<Option<String>, _>("medalla_reputacion").unwrap_or_else(|| "-".into()),
            oficial: r.get("es_tienda_oficial"),
            precios: Vec::new(),
            exitosas: 0,
            total: 0,
        });
        entry.total += 1;
        if ventas >= 100 {
            entry.exitosas += 1;
        }
        if precio > Decimal::ZERO {
            entry.precios.push(precio);
        }
    }

    let mut out: Vec<TopCompetidorRow> = map
        .into_iter()
        .map(|(cid, a)| {
            let min_p = a.precios.iter().copied().min().unwrap_or(Decimal::ZERO);
            let max_p = a.precios.iter().copied().max().unwrap_or(Decimal::ZERO);
            TopCompetidorRow {
                competidor_id: cid,
                nombre: a.nombre,
                plataforma_principal: a.plat,
                medalla_reputacion: if a.medalla.is_empty() { "-".into() } else { a.medalla },
                es_tienda_oficial: a.oficial,
                total_publicaciones: a.total,
                publicaciones_exitosas: a.exitosas,
                precio_min_ars: min_p.round_dp(2),
                precio_max_ars: max_p.round_dp(2),
            }
        })
        .collect();

    out.sort_by(|a, b| {
        b.publicaciones_exitosas
            .cmp(&a.publicaciones_exitosas)
            .then_with(|| b.total_publicaciones.cmp(&a.total_publicaciones))
            .then_with(|| a.competidor_id.cmp(&b.competidor_id))
    });
    out.truncate(limite);
    Ok(out)
}

#[derive(Debug, Serialize)]
pub struct PublicacionCompetenciaRow {
    pub id: i64,
    pub titulo: String,
    pub competidor: String,
    pub segmento: String,
    pub precio_actual: Decimal,
    pub ventas_min_est: u32,
}

pub async fn competencia_explorar_publicaciones(
    pool: &MySqlPool,
    segmento: Option<&str>,
    limite: usize,
) -> Result<Vec<PublicacionCompetenciaRow>> {
    let rows = match segmento {
        Some(seg) if !seg.trim().is_empty() => {
            sqlx::query(
                "SELECT p.id, p.titulo, c.nombre AS competidor, p.segmento, p.precio_actual, p.ventas_min_est \
                 FROM competencia_publicacioncompetidor p \
                 INNER JOIN competencia_competidor c ON p.competidor_id = c.id \
                 WHERE p.activo = 1 AND UPPER(p.segmento) = UPPER(?) \
                 ORDER BY p.ventas_min_est DESC, p.precio_actual ASC LIMIT ?",
            )
            .bind(seg.trim())
            .bind(limite as i64)
            .fetch_all(pool)
            .await?
        }
        _ => {
            sqlx::query(
                "SELECT p.id, p.titulo, c.nombre AS competidor, p.segmento, p.precio_actual, p.ventas_min_est \
                 FROM competencia_publicacioncompetidor p \
                 INNER JOIN competencia_competidor c ON p.competidor_id = c.id \
                 WHERE p.activo = 1 \
                 ORDER BY p.ventas_min_est DESC, p.precio_actual ASC LIMIT ?",
            )
            .bind(limite as i64)
            .fetch_all(pool)
            .await?
        }
    };

    Ok(rows
        .into_iter()
        .map(|r| PublicacionCompetenciaRow {
            id: r.get("id"),
            titulo: r.get("titulo"),
            competidor: r.get("competidor"),
            segmento: r.get("segmento"),
            precio_actual: r.get("precio_actual"),
            ventas_min_est: r.get("ventas_min_est"),
        })
        .collect())
}

#[derive(Debug, Serialize)]
pub struct CambioPrecioCompetenciaRow {
    pub id: i64,
    pub competidor: String,
    pub titulo: String,
    pub segmento: String,
    pub precio_anterior_ars: Decimal,
    pub precio_actual_ars: Decimal,
    pub variacion_ars: Decimal,
    pub ultima_actualizacion: String,
}

#[derive(Debug, Serialize)]
pub struct LoteCompetenciaRow {
    pub id: i64,
    pub fecha: String,
    pub fuente: String,
    pub total_procesados: u32,
    pub creados: u32,
    pub actualizados: u32,
    pub cambios_precio: u32,
}

#[derive(Debug, Serialize)]
pub struct CompetenciaHistorialCambiosReport {
    pub total_cambios: usize,
    pub cambios: Vec<CambioPrecioCompetenciaRow>,
    pub ultimos_lotes: Vec<LoteCompetenciaRow>,
}

pub async fn competencia_cambios_precios_historial(
    pool: &MySqlPool,
    competidor: Option<&str>,
    limite: usize,
) -> Result<CompetenciaHistorialCambiosReport> {
    let lim = limite.clamp(1, 100) as i64;
    let filtro = competidor
        .map(|s| s.trim().to_string())
        .filter(|s| !s.is_empty());

    let rows = match filtro {
        Some(ref comp) => {
            let pattern = format!("%{}%", comp);
            sqlx::query(
                "SELECT p.id, c.nombre AS competidor, p.titulo, p.segmento, \
                        p.precio_anterior, p.precio_actual, p.ultima_actualizacion \
                 FROM competencia_publicacioncompetidor p \
                 INNER JOIN competencia_competidor c ON p.competidor_id = c.id \
                 WHERE p.activo = 1 AND p.precio_anterior IS NOT NULL \
                   AND p.precio_anterior <> p.precio_actual \
                   AND LOWER(c.nombre) LIKE LOWER(?) \
                 ORDER BY p.ultima_actualizacion DESC LIMIT ?",
            )
            .bind(pattern)
            .bind(lim)
            .fetch_all(pool)
            .await?
        }
        None => {
            sqlx::query(
                "SELECT p.id, c.nombre AS competidor, p.titulo, p.segmento, \
                        p.precio_anterior, p.precio_actual, p.ultima_actualizacion \
                 FROM competencia_publicacioncompetidor p \
                 INNER JOIN competencia_competidor c ON p.competidor_id = c.id \
                 WHERE p.activo = 1 AND p.precio_anterior IS NOT NULL \
                   AND p.precio_anterior <> p.precio_actual \
                 ORDER BY p.ultima_actualizacion DESC LIMIT ?",
            )
            .bind(lim)
            .fetch_all(pool)
            .await?
        }
    };

    let cambios: Vec<CambioPrecioCompetenciaRow> = rows
        .into_iter()
        .map(|r| {
            let prev: Decimal = r.get("precio_anterior");
            let curr: Decimal = r.get("precio_actual");
            let dt: NaiveDateTime = r.get("ultima_actualizacion");
            CambioPrecioCompetenciaRow {
                id: r.get("id"),
                competidor: r.get("competidor"),
                titulo: r.get("titulo"),
                segmento: r.get("segmento"),
                precio_anterior_ars: prev.round_dp(2),
                precio_actual_ars: curr.round_dp(2),
                variacion_ars: (curr - prev).round_dp(2),
                ultima_actualizacion: dt.format("%Y-%m-%d %H:%M").to_string(),
            }
        })
        .collect();

    let lote_rows = sqlx::query(
        "SELECT id, fecha, fuente, total_procesados, creados, actualizados, cambios_precio \
         FROM competencia_loteimportacioncompetencia ORDER BY fecha DESC LIMIT 10",
    )
    .fetch_all(pool)
    .await?;

    let ultimos_lotes: Vec<LoteCompetenciaRow> = lote_rows
        .into_iter()
        .map(|r| {
            let dt: NaiveDateTime = r.get("fecha");
            LoteCompetenciaRow {
                id: r.get("id"),
                fecha: dt.format("%Y-%m-%d %H:%M").to_string(),
                fuente: r.get("fuente"),
                total_procesados: r.get("total_procesados"),
                creados: r.get("creados"),
                actualizados: r.get("actualizados"),
                cambios_precio: r.get("cambios_precio"),
            }
        })
        .collect();

    Ok(CompetenciaHistorialCambiosReport {
        total_cambios: cambios.len(),
        cambios,
        ultimos_lotes,
    })
}

#[derive(Debug, Serialize)]
pub struct UniversoPosicionamiento {
    pub universo: String,
    pub total_publicaciones: usize,
    pub minimo_ars: Decimal,
    pub promedio_ars: Decimal,
    pub mediana_ars: Decimal,
    pub maximo_ars: Decimal,
    pub mas_baratos_o_igual_que_propuesto: usize,
    pub mas_caros_que_propuesto: usize,
    pub percentil_propuesto: Decimal,
    pub brecha_vs_mediana_ars: Decimal,
    pub best_sellers_count: usize,
    pub best_sellers_mediana_ars: Option<Decimal>,
}

#[derive(Debug, Serialize)]
pub struct SimularPosicionamientoReport {
    pub precio_propuesto_ars: Decimal,
    pub segmento_propuesto: String,
    pub segmento_actual: Option<String>,
    pub universo_mercado: UniversoPosicionamiento,
    pub universo_segmento: UniversoPosicionamiento,
}

fn median_dec(sorted: &[Decimal]) -> Decimal {
    let n = sorted.len();
    if n == 0 {
        return Decimal::ZERO;
    }
    if n % 2 == 1 {
        sorted[n / 2].round_dp(2)
    } else {
        ((sorted[n / 2 - 1] + sorted[n / 2]) / Decimal::from(2)).round_dp(2)
    }
}

fn eval_universo(
    pubs: &[(Decimal, u32)],
    precio_propuesto: Decimal,
    label: &str,
) -> UniversoPosicionamiento {
    if pubs.is_empty() {
        return UniversoPosicionamiento {
            universo: label.to_string(),
            total_publicaciones: 0,
            minimo_ars: Decimal::ZERO,
            promedio_ars: Decimal::ZERO,
            mediana_ars: Decimal::ZERO,
            maximo_ars: Decimal::ZERO,
            mas_baratos_o_igual_que_propuesto: 0,
            mas_caros_que_propuesto: 0,
            percentil_propuesto: Decimal::ZERO,
            brecha_vs_mediana_ars: Decimal::ZERO,
            best_sellers_count: 0,
            best_sellers_mediana_ars: None,
        };
    }

    let mut precios: Vec<Decimal> = pubs.iter().map(|(p, _)| *p).collect();
    precios.sort();
    let total_n = precios.len();
    let min_p = precios[0].round_dp(2);
    let max_p = precios[total_n - 1].round_dp(2);
    let sum_p: Decimal = precios.iter().copied().sum();
    let avg_p = (sum_p / Decimal::from(total_n)).round_dp(2);
    let med_p = median_dec(&precios);

    let mas_baratos = precios.iter().filter(|&&p| p <= precio_propuesto).count();
    let mas_caros = total_n - mas_baratos;
    let pct = ((Decimal::from(mas_baratos) / Decimal::from(total_n)) * Decimal::from(100)).round_dp(1);

    let mut best_precios: Vec<Decimal> = pubs
        .iter()
        .filter(|(_, v)| *v >= 100)
        .map(|(p, _)| *p)
        .collect();
    best_precios.sort();
    let best_med = if best_precios.is_empty() {
        None
    } else {
        Some(median_dec(&best_precios))
    };

    UniversoPosicionamiento {
        universo: label.to_string(),
        total_publicaciones: total_n,
        minimo_ars: min_p,
        promedio_ars: avg_p,
        mediana_ars: med_p,
        maximo_ars: max_p,
        mas_baratos_o_igual_que_propuesto: mas_baratos,
        mas_caros_que_propuesto: mas_caros,
        percentil_propuesto: pct,
        brecha_vs_mediana_ars: (precio_propuesto - med_p).round_dp(2),
        best_sellers_count: best_precios.len(),
        best_sellers_mediana_ars: best_med,
    }
}

pub async fn competencia_simular_posicionamiento_precio(
    pool: &MySqlPool,
    precio_propuesto: Decimal,
    precio_actual: Option<Decimal>,
    segmento: Option<&str>,
) -> Result<SimularPosicionamientoReport> {
    if precio_propuesto <= Decimal::ZERO {
        anyhow::bail!("precio_propuesto debe ser mayor a 0.");
    }
    let seg_propuesto = classify_segment(precio_propuesto).to_string();
    let seg_actual = precio_actual.map(|p| classify_segment(p).to_string());

    let rows = sqlx::query(
        "SELECT segmento, precio_actual, ventas_min_est \
         FROM competencia_publicacioncompetidor \
         WHERE activo = 1 AND precio_actual > 0",
    )
    .fetch_all(pool)
    .await?;

    let mut all_pubs = Vec::with_capacity(rows.len());
    let mut seg_pubs = Vec::new();
    let seg_target = segmento
        .map(|s| s.trim().to_uppercase())
        .filter(|s| !s.is_empty())
        .unwrap_or_else(|| seg_actual.clone().unwrap_or_else(|| seg_propuesto.clone()));

    for r in rows {
        let seg: String = r.get("segmento");
        let precio: Decimal = r.get("precio_actual");
        let ventas: u32 = r.get("ventas_min_est");
        all_pubs.push((precio, ventas));
        if seg == seg_target {
            seg_pubs.push((precio, ventas));
        }
    }

    let universo_mercado = eval_universo(&all_pubs, precio_propuesto, "Mercado total");
    let universo_segmento = eval_universo(&seg_pubs, precio_propuesto, &format!("Segmento {}", seg_target));

    Ok(SimularPosicionamientoReport {
        precio_propuesto_ars: precio_propuesto.round_dp(2),
        segmento_propuesto: seg_propuesto,
        segmento_actual: seg_actual,
        universo_mercado,
        universo_segmento,
    })
}

#[derive(Debug, Clone, Deserialize)]
#[serde(untagged)]
pub enum FlexibleVal {
    Str(String),
    Int(i64),
    Float(f64),
    Null,
}

impl FlexibleVal {
    fn as_string(&self) -> String {
        match self {
            FlexibleVal::Str(s) => s.clone(),
            FlexibleVal::Int(i) => i.to_string(),
            FlexibleVal::Float(f) => f.to_string(),
            FlexibleVal::Null => String::new(),
        }
    }
    fn as_i32(&self) -> Option<i32> {
        match self {
            FlexibleVal::Int(i) => Some(*i as i32),
            FlexibleVal::Float(f) => Some(*f as i32),
            FlexibleVal::Str(s) => s.trim().parse::<i32>().ok(),
            FlexibleVal::Null => None,
        }
    }
}

#[derive(Debug, Clone, Deserialize)]
pub struct CompetitorImportRecord {
    pub url: Option<String>,
    pub titulo: Option<String>,
    pub plataforma: Option<String>,
    pub vendedor: Option<String>,
    pub vendedor_nickname: Option<String>,
    pub medalla: Option<String>,
    pub medalla_reputacion: Option<String>,
    pub sitio_web: Option<String>,
    pub ubicacion: Option<String>,
    pub precio: Option<FlexibleVal>,
    pub calificacion: Option<FlexibleVal>,
    pub cantidad_opiniones: Option<FlexibleVal>,
    pub ventas: Option<FlexibleVal>,
    pub ventas_publicacion: Option<FlexibleVal>,
    pub cuotas_envio: Option<FlexibleVal>,
    pub cuotas: Option<FlexibleVal>,
    pub pagina: Option<FlexibleVal>,
    pub genero: Option<String>,
    pub mla: Option<FlexibleVal>,
}

#[derive(Debug, Serialize)]
pub struct ImportLoteReport {
    pub dry_run: bool,
    pub lote_id: Option<i64>,
    pub fuente: String,
    pub total_procesados: usize,
    pub creados: usize,
    pub actualizados: usize,
    pub cambios_precio: usize,
}

pub async fn competencia_import_records(
    pool: &MySqlPool,
    records: &[CompetitorImportRecord],
    fuente: &str,
    notas: &str,
    dry_run: bool,
) -> Result<ImportLoteReport> {
    let now = Utc::now().naive_utc();
    let fuente_trunc: String = fuente.chars().take(80).collect();

    if dry_run {
        let mut creados = 0usize;
        let mut actualizados = 0usize;
        let mut cambios_precio = 0usize;
        for item in records {
            let url = item.url.as_deref().unwrap_or("").trim();
            let titulo = item.titulo.as_deref().unwrap_or("").trim();
            if url.is_empty() || titulo.is_empty() {
                continue;
            }
            let mut plataforma = item
                .plataforma
                .as_deref()
                .unwrap_or("MERCADOLIBRE")
                .to_uppercase();
            if !["MERCADOLIBRE", "TIENDANUBE", "WEB", "INSTAGRAM", "OTRO"].contains(&plataforma.as_str()) {
                plataforma = "OTRO".to_string();
            }
            let raw_mla = item.mla.as_ref().map(|v| v.as_string()).unwrap_or_default();
            let ext_id = extract_external_id(url, &raw_mla);
            let precio = item
                .precio
                .as_ref()
                .map(|v| parse_decimal_price_str(&v.as_string()))
                .unwrap_or(Decimal::ZERO);

            let mut existing = sqlx::query(
                "SELECT id, precio_actual FROM competencia_publicacioncompetidor WHERE url = ? LIMIT 1",
            )
            .bind(url)
            .fetch_optional(pool)
            .await?;
            if existing.is_none() && !ext_id.is_empty() {
                existing = sqlx::query(
                    "SELECT id, precio_actual FROM competencia_publicacioncompetidor WHERE external_id = ? AND plataforma = ? LIMIT 1",
                )
                .bind(&ext_id)
                .bind(&plataforma)
                .fetch_optional(pool)
                .await?;
            }
            if let Some(row) = existing {
                let old_price: Decimal = row.get("precio_actual");
                if precio > Decimal::ZERO && old_price != precio {
                    cambios_precio += 1;
                }
                actualizados += 1;
            } else {
                creados += 1;
            }
        }
        return Ok(ImportLoteReport {
            dry_run: true,
            lote_id: None,
            fuente: fuente_trunc,
            total_procesados: records.len(),
            creados,
            actualizados,
            cambios_precio,
        });
    }

    let mut tx = pool.begin().await?;
    let lote_res = sqlx::query(
        "INSERT INTO competencia_loteimportacioncompetencia \
         (fecha, fuente, total_procesados, creados, actualizados, cambios_precio, notas, usuario_id) \
         VALUES (?, ?, ?, 0, 0, 0, ?, NULL)",
    )
    .bind(now)
    .bind(&fuente_trunc)
    .bind(records.len() as u32)
    .bind(notas)
    .execute(&mut *tx)
    .await?;
    let lote_id = lote_res.last_insert_id() as i64;

    let mut creados = 0usize;
    let mut actualizados = 0usize;
    let mut cambios_precio = 0usize;

    for item in records {
        let url = item.url.as_deref().unwrap_or("").trim();
        let titulo = item.titulo.as_deref().unwrap_or("").trim();
        if url.is_empty() || titulo.is_empty() {
            continue;
        }
        let mut plataforma = item
            .plataforma
            .as_deref()
            .unwrap_or("MERCADOLIBRE")
            .to_uppercase();
        if !["MERCADOLIBRE", "TIENDANUBE", "WEB", "INSTAGRAM", "OTRO"].contains(&plataforma.as_str()) {
            plataforma = "OTRO".to_string();
        }
        let vendedor_raw = item.vendedor.as_deref().or(item.vendedor_nickname.as_deref());
        let vendedor_nombre = normalize_seller_name(vendedor_raw);
        let medalla: String = item
            .medalla
            .as_deref()
            .or(item.medalla_reputacion.as_deref())
            .unwrap_or("")
            .trim()
            .chars()
            .take(160)
            .collect();
        let meta = known_seller_meta(&vendedor_nombre.to_uppercase());

        let comp_row = sqlx::query(
            "SELECT id, medalla_reputacion, es_tienda_oficial, sitio_web, ubicacion \
             FROM competencia_competidor WHERE nombre = ? LIMIT 1",
        )
        .bind(&vendedor_nombre)
        .fetch_optional(&mut *tx)
        .await?;

        let competidor_id: i64 = if let Some(cr) = comp_row {
            let cid: i64 = cr.get("id");
            let cur_med: String = cr.get("medalla_reputacion");
            let cur_oficial: bool = cr.get("es_tienda_oficial");
            let cur_web: String = cr.get("sitio_web");
            let cur_ubi: String = cr.get("ubicacion");

            let new_med = if !medalla.is_empty() && medalla != "-" && (cur_med.is_empty() || cur_med == "-") {
                medalla.clone()
            } else {
                cur_med
            };
            let new_oficial = cur_oficial || medalla.to_lowercase().contains("tienda oficial");
            let new_web = if cur_web.is_empty() {
                meta.map(|m| m.0.to_string()).unwrap_or_default()
            } else {
                cur_web
            };
            let new_ubi = if cur_ubi.is_empty() {
                meta.map(|m| m.1.to_string()).unwrap_or_default()
            } else {
                cur_ubi
            };
            sqlx::query(
                "UPDATE competencia_competidor \
                 SET medalla_reputacion = ?, es_tienda_oficial = ?, sitio_web = ?, ubicacion = ?, actualizado_en = ? \
                 WHERE id = ?",
            )
            .bind(new_med)
            .bind(new_oficial)
            .bind(new_web)
            .bind(new_ubi)
            .bind(now)
            .bind(cid)
            .execute(&mut *tx)
            .await?;
            cid
        } else {
            let is_oficial = medalla.to_lowercase().contains("tienda oficial")
                || meta.map(|m| m.2).unwrap_or(false);
            let sitio_web: String = item
                .sitio_web
                .as_deref()
                .unwrap_or_else(|| meta.map(|m| m.0).unwrap_or(""))
                .chars()
                .take(300)
                .collect();
            let ubicacion: String = item
                .ubicacion
                .as_deref()
                .unwrap_or_else(|| meta.map(|m| m.1).unwrap_or(""))
                .chars()
                .take(120)
                .collect();
            let ins = sqlx::query(
                "INSERT INTO competencia_competidor \
                 (nombre, plataforma_principal, medalla_reputacion, es_tienda_oficial, sitio_web, ubicacion, notas, activo, creado_en, actualizado_en, instagram) \
                 VALUES (?, ?, ?, ?, ?, ?, '', 1, ?, ?, '')",
            )
            .bind(&vendedor_nombre)
            .bind(&plataforma)
            .bind(&medalla)
            .bind(is_oficial)
            .bind(sitio_web)
            .bind(ubicacion)
            .bind(now)
            .bind(now)
            .execute(&mut *tx)
            .await?;
            ins.last_insert_id() as i64
        };

        let precio = item
            .precio
            .as_ref()
            .map(|v| parse_decimal_price_str(&v.as_string()))
            .unwrap_or(Decimal::ZERO);
        let mut calif_texto: String = item
            .calificacion
            .as_ref()
            .map(|v| v.as_string())
            .unwrap_or_default()
            .trim()
            .chars()
            .take(40)
            .collect();
        let cant_op = item.cantidad_opiniones.as_ref().and_then(|v| v.as_i32());
        if calif_texto.is_empty() {
            if let Some(op) = cant_op {
                calif_texto = format!("({op} op.)").chars().take(40).collect();
            }
        }
        let (rating_num, mut opiniones_count) = parse_rating_and_opinions(Some(&calif_texto));
        if opiniones_count == 0 {
            if let Some(op) = cant_op {
                opiniones_count = op;
            }
        }

        let ventas_texto: String = item
            .ventas
            .as_ref()
            .or(item.ventas_publicacion.as_ref())
            .map(|v| v.as_string())
            .unwrap_or_default()
            .trim()
            .chars()
            .take(40)
            .collect();
        let ventas_min_est = parse_ventas_min(Some(&ventas_texto));
        let cuotas_envio: String = item
            .cuotas_envio
            .as_ref()
            .or(item.cuotas.as_ref())
            .map(|v| v.as_string())
            .unwrap_or_default()
            .trim()
            .chars()
            .take(160)
            .collect();
        let pagina_origen: String = item
            .pagina
            .as_ref()
            .map(|v| v.as_string())
            .unwrap_or_default()
            .trim()
            .chars()
            .take(30)
            .collect();
        let mut genero = item.genero.as_deref().unwrap_or("Hombre").trim().to_string();
        if !["Hombre", "Mujer", "Unisex", "Otro"].contains(&genero.as_str()) {
            genero = "Otro".to_string();
        }
        let raw_mla = item.mla.as_ref().map(|v| v.as_string()).unwrap_or_default();
        let ext_id = extract_external_id(url, &raw_mla);
        let tipo_modelo = classify_model(titulo);
        let segmento = classify_segment(precio);
        let cuotas_lower = cuotas_envio.to_lowercase();
        let tiene_csi = cuotas_lower.contains("sin interés") || cuotas_lower.contains("sin interes");
        let es_full = cuotas_lower.contains("full");
        let titulo_trunc: String = titulo.chars().take(255).collect();
        let url_trunc: String = url.chars().take(500).collect();

        let mut pub_row = sqlx::query(
            "SELECT id, competidor_id, precio_actual, ventas_min_est, opiniones_count, cuotas_envio, external_id \
             FROM competencia_publicacioncompetidor WHERE url = ? LIMIT 1",
        )
        .bind(&url_trunc)
        .fetch_optional(&mut *tx)
        .await?;
        if pub_row.is_none() && !ext_id.is_empty() {
            pub_row = sqlx::query(
                "SELECT id, competidor_id, precio_actual, ventas_min_est, opiniones_count, cuotas_envio, external_id \
                 FROM competencia_publicacioncompetidor WHERE external_id = ? AND plataforma = ? LIMIT 1",
            )
            .bind(&ext_id)
            .bind(&plataforma)
            .fetch_optional(&mut *tx)
            .await?;
        }

        if let Some(pr) = pub_row {
            let pub_id: i64 = pr.get("id");
            let old_comp_id: i64 = pr.get("competidor_id");
            let old_precio: Decimal = pr.get("precio_actual");
            let old_ventas: u32 = pr.get("ventas_min_est");
            let old_ops: u32 = pr.get("opiniones_count");
            let old_cuotas: String = pr.get("cuotas_envio");
            let old_ext_id: String = pr.get("external_id");

            let price_changed = precio > Decimal::ZERO && old_precio != precio;
            let metrics_changed = (ventas_min_est as u32) != old_ventas
                || (opiniones_count as u32) != old_ops
                || cuotas_envio != old_cuotas;
            if price_changed {
                cambios_precio += 1;
            }
            let final_comp_id = if competidor_id != old_comp_id && vendedor_nombre != "Sin identificar" {
                competidor_id
            } else {
                old_comp_id
            };
            let final_ext_id = if !ext_id.is_empty() && old_ext_id.is_empty() {
                ext_id.clone()
            } else {
                old_ext_id
            };
            let final_precio = if price_changed { precio } else { old_precio };

            sqlx::query(
                "UPDATE competencia_publicacioncompetidor SET \
                 competidor_id = ?, titulo = ?, tipo_modelo = ?, genero = ?, \
                 precio_anterior = IF(?, precio_actual, precio_anterior), \
                 precio_actual = ?, segmento = ?, \
                 calificacion_texto = IF(? != '', ?, calificacion_texto), \
                 rating_num = IF(? != '', ?, rating_num), \
                 opiniones_count = IF(? != '', ?, opiniones_count), \
                 ventas_texto = IF(? != '', ?, ventas_texto), \
                 ventas_min_est = IF(? != '', ?, ventas_min_est), \
                 cuotas_envio = IF(? != '', ?, cuotas_envio), \
                 tiene_cuotas_sin_interes = IF(? != '', ?, tiene_cuotas_sin_interes), \
                 es_full = IF(? != '', ?, es_full), \
                 pagina_origen = IF(? != '', ?, pagina_origen), \
                 external_id = ?, ultima_actualizacion = ? \
                 WHERE id = ?",
            )
            .bind(final_comp_id)
            .bind(&titulo_trunc)
            .bind(tipo_modelo)
            .bind(&genero)
            .bind(price_changed)
            .bind(final_precio)
            .bind(if price_changed { segmento } else { "" })
            .bind(&calif_texto).bind(&calif_texto)
            .bind(&calif_texto).bind(rating_num)
            .bind(&calif_texto).bind(opiniones_count as u32)
            .bind(&ventas_texto).bind(&ventas_texto)
            .bind(&ventas_texto).bind(ventas_min_est as u32)
            .bind(&cuotas_envio).bind(&cuotas_envio)
            .bind(&cuotas_envio).bind(tiene_csi)
            .bind(&cuotas_envio).bind(es_full)
            .bind(&pagina_origen).bind(&pagina_origen)
            .bind(&final_ext_id)
            .bind(now)
            .bind(pub_id)
            .execute(&mut *tx)
            .await?;

            // Keep existing segmento if price didn't change
            if !price_changed {
                let seg_old = classify_segment(old_precio);
                sqlx::query("UPDATE competencia_publicacioncompetidor SET segmento = ? WHERE id = ?")
                    .bind(seg_old)
                    .bind(pub_id)
                    .execute(&mut *tx)
                    .await?;
            }

            actualizados += 1;
            let hist_count: i64 = sqlx::query_scalar(
                "SELECT COUNT(*) FROM competencia_historialpublicacioncompetidor WHERE publicacion_id = ?",
            )
            .bind(pub_id)
            .fetch_one(&mut *tx)
            .await?;

            if price_changed || metrics_changed || hist_count == 0 {
                sqlx::query(
                    "INSERT INTO competencia_historialpublicacioncompetidor \
                     (fecha, precio, ventas_texto, ventas_min_est, calificacion_texto, opiniones_count, cuotas_envio, lote_id, publicacion_id) \
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)",
                )
                .bind(now)
                .bind(final_precio)
                .bind(&ventas_texto)
                .bind(ventas_min_est as u32)
                .bind(&calif_texto)
                .bind(opiniones_count as u32)
                .bind(&cuotas_envio)
                .bind(lote_id)
                .bind(pub_id)
                .execute(&mut *tx)
                .await?;
            }
        } else {
            let ins_pub = sqlx::query(
                "INSERT INTO competencia_publicacioncompetidor \
                 (plataforma, external_id, titulo, url, genero, tipo_modelo, segmento, precio_actual, precio_anterior, \
                  calificacion_texto, rating_num, opiniones_count, ventas_texto, ventas_min_est, cuotas_envio, \
                  tiene_cuotas_sin_interes, es_full, pagina_origen, activo, creado_en, ultima_actualizacion, competidor_id) \
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?)",
            )
            .bind(&plataforma)
            .bind(&ext_id)
            .bind(&titulo_trunc)
            .bind(&url_trunc)
            .bind(&genero)
            .bind(tipo_modelo)
            .bind(segmento)
            .bind(precio)
            .bind(&calif_texto)
            .bind(rating_num)
            .bind(opiniones_count as u32)
            .bind(&ventas_texto)
            .bind(ventas_min_est as u32)
            .bind(&cuotas_envio)
            .bind(tiene_csi)
            .bind(es_full)
            .bind(&pagina_origen)
            .bind(now)
            .bind(now)
            .bind(competidor_id)
            .execute(&mut *tx)
            .await?;
            let pub_id = ins_pub.last_insert_id() as i64;
            creados += 1;

            sqlx::query(
                "INSERT INTO competencia_historialpublicacioncompetidor \
                 (fecha, precio, ventas_texto, ventas_min_est, calificacion_texto, opiniones_count, cuotas_envio, lote_id, publicacion_id) \
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)",
            )
            .bind(now)
            .bind(precio)
            .bind(&ventas_texto)
            .bind(ventas_min_est as u32)
            .bind(&calif_texto)
            .bind(opiniones_count as u32)
            .bind(&cuotas_envio)
            .bind(lote_id)
            .bind(pub_id)
            .execute(&mut *tx)
            .await?;
        }
    }

    sqlx::query(
        "UPDATE competencia_loteimportacioncompetencia \
         SET creados = ?, actualizados = ?, cambios_precio = ? WHERE id = ?",
    )
    .bind(creados as u32)
    .bind(actualizados as u32)
    .bind(cambios_precio as u32)
    .bind(lote_id)
    .execute(&mut *tx)
    .await?;

    tx.commit().await?;

    Ok(ImportLoteReport {
        dry_run: false,
        lote_id: Some(lote_id),
        fuente: fuente_trunc,
        total_procesados: records.len(),
        creados,
        actualizados,
        cambios_precio,
    })
}
