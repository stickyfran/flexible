use anyhow::{Context, Result};
use chrono::Local;
use clap::{Parser, Subcommand};
use flate2::{write::GzEncoder, Compression};
use serde::Serialize;
use std::path::{Path, PathBuf};
use std::process::Command;

#[derive(Parser)]
#[command(name = "koux-cli", about = "CLI Rust de Koux Flexible")]
struct Cli {
    #[arg(long, env = "DATABASE_URL", global = true)]
    database_url: Option<String>,

    #[arg(long, global = true)]
    json: bool,

    #[command(subcommand)]
    command: Commands,
}

#[derive(Subcommand)]
enum Commands {
    Db {
        #[command(subcommand)]
        action: DbCommands,
    },
    Stock {
        #[command(subcommand)]
        action: StockCommands,
    },
    Fiscal {
        #[command(subcommand)]
        action: FiscalCommands,
    },
    Competencia {
        #[command(subcommand)]
        action: CompetenciaCommands,
    },
    Ventas {
        #[command(subcommand)]
        action: VentasCommands,
    },
    Backup {
        #[arg(long, default_value = "Backups")]
        out_dir: PathBuf,
        #[arg(long, default_value_t = 14)]
        keep: usize,
    },
    Costos {
        #[command(subcommand)]
        action: CostosCommands,
    },
    Prod {
        #[command(subcommand)]
        action: ProdCommands,
    },
    Ml {
        #[command(subcommand)]
        action: MlCommands,
    },
    Mkt {
        #[command(subcommand)]
        action: MktCommands,
    },
    Auditoria {
        #[arg(long, default_value_t = 15)]
        limite: usize,
    },
    AuditoriaPrecios {
        #[arg(long, default_value_t = 20)]
        limite: usize,
    },
    Notificaciones {
        #[arg(long, default_value_t = 15)]
        limite: usize,
    },
    GenerarAlertas {
        #[arg(long, default_value_t = false)]
        apply: bool,
    },
    GenerarAlertasFiscales {
        #[arg(long)]
        periodo: Option<String>,
        #[arg(long, default_value_t = 7)]
        dias: i64,
        #[arg(long, default_value_t = false)]
        apply: bool,
    },
    Copilot {
        #[arg(long)]
        periodo: String,
    },
    Logistica,
    SyncCorreo {
        #[arg(long, default_value_t = false)]
        all: bool,
    },
    Chat,
    AuthPerms {
        #[arg(long)]
        user_id: i32,
    },
    ChatLeer {
        #[arg(long)]
        id: i64,
        #[arg(long, default_value_t = 30)]
        limite: usize,
    },
}

#[derive(Subcommand)]
enum MktCommands {
    Clientes {
        #[arg(long, default_value_t = 15)]
        limite: usize,
    },
    Inactivos {
        #[arg(long, default_value_t = 90)]
        dias: i64,
        #[arg(long, default_value_t = 20)]
        limite: usize,
    },
    PrecioObjetivo {
        #[arg(long)]
        costo: rust_decimal::Decimal,
        #[arg(long, default_value = "45")]
        margen: rust_decimal::Decimal,
        #[arg(long, default_value = "0")]
        comision: rust_decimal::Decimal,
    },
    SimularDescuento {
        #[arg(long)]
        modelo: String,
        #[arg(long)]
        descuento: rust_decimal::Decimal,
        #[arg(long, default_value = "0")]
        comision: rust_decimal::Decimal,
    },
    ReactivarMensaje {
        #[arg(long)]
        cliente: String,
        #[arg(long, default_value_t = 15)]
        descuento: i64,
        #[arg(long, default_value = "VOLVE15")]
        cupon: String,
        #[arg(long, default_value = "https://koux.com.ar")]
        link: String,
    },
    CampanaReactivacion {
        #[arg(long, default_value_t = 90)]
        dias: i64,
        #[arg(long, default_value_t = 5)]
        limite: usize,
        #[arg(long, default_value_t = 15)]
        descuento: i64,
        #[arg(long, default_value = "VOLVE15")]
        cupon: String,
    },
    CopysInstagram {
        #[arg(long)]
        producto: String,
        #[arg(long, default_value_t = true)]
        con_cuotas: bool,
    },
    BriefCampana {
        #[arg(long)]
        producto: String,
        #[arg(long, default_value = "craftsmanship")]
        angulo: String,
    },
}

#[derive(Subcommand)]
enum MlCommands {
    Resumen,
    Pendientes {
        #[arg(long, default_value_t = 30)]
        limite: usize,
    },
    ReclamosPreguntas {
        #[arg(long, default_value_t = 20)]
        limite: usize,
    },
    PublicacionesPrecios {
        #[arg(long, default_value_t = 30)]
        limite: usize,
    },
    SimularPush {
        #[arg(long)]
        modelo: Option<String>,
        #[arg(long)]
        categoria: Option<String>,
    },
    SyncStatuses {
        #[arg(long)]
        since: Option<String>,
        #[arg(long, default_value_t = true)]
        dry_run: bool,
        #[arg(long, default_value_t = false)]
        apply: bool,
        #[arg(long)]
        mock_file: Option<PathBuf>,
    },
    SyncClaims {
        #[arg(long, default_value_t = 50)]
        limit: usize,
        #[arg(long, default_value_t = false)]
        apply: bool,
        #[arg(long)]
        mock_file: Option<PathBuf>,
    },
    AutoArchivar {
        #[arg(long, default_value_t = false)]
        apply: bool,
        #[arg(long)]
        mock_file: Option<PathBuf>,
    },
    PullOrders {
        #[arg(long, default_value_t = 1)]
        page: usize,
        #[arg(long, default_value_t = 20)]
        per_page: usize,
        #[arg(long)]
        mock_file: Option<PathBuf>,
    },
}

#[derive(Subcommand)]
enum ProdCommands {
    Talleres,
    InsumosCriticos,
    Pipeline,
    Proveedores {
        #[arg(long)]
        nombre: Option<String>,
    },
    GenerarRemitosDiarios {
        #[arg(long, default_value_t = false)]
        apply: bool,
    },
}

#[derive(Subcommand)]
enum CostosCommands {
    PreciosDesactualizados {
        #[arg(long, default_value = "5")]
        umbral: rust_decimal::Decimal,
        #[arg(long, default_value_t = 25)]
        limite: usize,
    },
    PuntoEquilibrio {
        #[arg(long)]
        periodo: String,
    },
    EstadoResultados {
        #[arg(long)]
        periodo: String,
    },
    ImpactoDevaluacion {
        #[arg(long)]
        nuevo_dolar: rust_decimal::Decimal,
    },
    AnalisisModelo {
        #[arg(long)]
        modelo: String,
    },
    MargenPorCanal {
        #[arg(long)]
        modelo: String,
    },
    BeRoas {
        #[arg(long)]
        modelo: String,
        #[arg(long)]
        pvp: Option<rust_decimal::Decimal>,
        #[arg(long, default_value_t = 3)]
        cuotas: i32,
        #[arg(long, default_value = "5500")]
        envio: rust_decimal::Decimal,
    },
}

#[derive(Subcommand)]
enum CompetenciaCommands {
    Resumen,
    Top {
        #[arg(long, default_value_t = 15)]
        limite: usize,
    },
    Explorar {
        #[arg(long)]
        segmento: Option<String>,
        #[arg(long, default_value_t = 20)]
        limite: usize,
    },
    CambiosPrecios {
        #[arg(long)]
        competidor: Option<String>,
        #[arg(long, default_value_t = 20)]
        limite: usize,
    },
    SimularPrecio {
        #[arg(long)]
        precio: rust_decimal::Decimal,
        #[arg(long)]
        precio_actual: Option<rust_decimal::Decimal>,
        #[arg(long)]
        segmento: Option<String>,
    },
    ImportJson {
        json_path: PathBuf,
        #[arg(long, default_value = "Mercado Libre JSON")]
        fuente: String,
        #[arg(long, default_value_t = false)]
        apply: bool,
    },
}

#[derive(Subcommand)]
enum VentasCommands {
    PorCanal,
    Metricas {
        #[arg(long)]
        periodo: String,
    },
    TopProductos {
        #[arg(long)]
        periodo: String,
        #[arg(long, default_value_t = 10)]
        limite: usize,
    },
    Devoluciones {
        #[arg(long)]
        periodo: String,
    },
    RemitosMayoristas {
        #[arg(long, default_value_t = 20)]
        limite: usize,
    },
    Seguimiento {
        #[arg(long, default_value_t = true)]
        solo_pendientes: bool,
        #[arg(long, default_value_t = 15)]
        limite: usize,
    },
    Evolucion {
        #[arg(long, default_value_t = 6)]
        meses: i64,
    },
    CompararPeriodos {
        #[arg(long)]
        desde_a: String,
        #[arg(long)]
        hasta_a: String,
        #[arg(long)]
        desde_b: String,
        #[arg(long)]
        hasta_b: String,
        #[arg(long)]
        canal: Option<String>,
    },
}

#[derive(Subcommand)]
enum DbCommands {
    Ping,
}

#[derive(Subcommand)]
enum StockCommands {
    Resumen,
    Audit {
        #[arg(long, default_value_t = 25)]
        limit: i64,
    },
    Valorizado,
    AlertasQuiebre {
        #[arg(long, default_value_t = 2)]
        umbral: i64,
    },
    Reconciliar {
        #[arg(long)]
        apply: bool,
    },
}

#[derive(Subcommand)]
enum FiscalCommands {
    Prorrateo {
        #[arg(long)]
        periodo: String,
    },
    Sifere {
        #[arg(long)]
        periodo: String,
    },
    LibroIva {
        #[arg(long)]
        periodo: String,
    },
    Vencimientos {
        #[arg(long)]
        periodo: String,
    },
    PosicionIva {
        #[arg(long)]
        periodo: String,
    },
    AuditarComprobantes {
        #[arg(long)]
        periodo: String,
    },
    Monotributo,
    Retenciones {
        #[arg(long)]
        periodo: String,
    },
    ConciliacionRetenciones,
    EmitirPreview {
        #[arg(long)]
        pedido_id: i64,
        #[arg(long)]
        condicion_iva: Option<String>,
        #[arg(long)]
        nro_doc: Option<String>,
        #[arg(long)]
        razon_social: Option<String>,
    },
    ImportSircreb {
        csv_path: PathBuf,
        #[arg(long, default_value_t = false)]
        apply: bool,
    },
    ImportMisRetenciones {
        csv_path: PathBuf,
        #[arg(long, default_value_t = false)]
        apply: bool,
    },
    ArcaCheck {
        #[arg(long, default_value = "cert.crt")]
        cert: String,
        #[arg(long, default_value = "cert.key")]
        key: String,
        #[arg(long, default_value_t = 11)]
        cbte_tipo: i32,
    },
    ImportarCsvArca {
        csv_path: PathBuf,
        #[arg(long, default_value_t = false)]
        apply: bool,
    },
}

#[derive(Serialize)]
struct LibroIvaBundle {
    ventas: koux_core::libro_iva::LibroIvaVentasTxt,
    compras: koux_core::libro_iva::LibroIvaComprasTxt,
    preview: koux_core::libro_iva::LibroIvaPreview,
}

#[tokio::main]
async fn main() -> Result<()> {
    let cli = Cli::parse();

    if let Commands::Backup { out_dir, keep } = cli.command {
        let db_url = cli
            .database_url
            .context("Falta DATABASE_URL (o --database-url)")?;
        let path = run_backup(&db_url, &out_dir, keep)?;
        if cli.json {
            println!("{}", serde_json::json!({ "backup_path": path }));
        } else {
            println!("Backup creado: {}", path.display());
        }
        return Ok(());
    }

    let db_url = cli
        .database_url
        .context("Falta DATABASE_URL (o --database-url)")?;
    let pool = koux_db::connect(&db_url).await?;

    match cli.command {
        Commands::Db {
            action: DbCommands::Ping,
        } => {
            let stats = koux_db::db_ping(&pool).await?;
            if cli.json {
                println!("{}", serde_json::to_string_pretty(&stats)?);
            } else {
                println!(
                    "OK | modelos={} unidades_activas={} pedidos={} comprobantes_venta={}",
                    stats.modelos,
                    stats.unidades_activas,
                    stats.pedidos,
                    stats.comprobantes_venta
                );
            }
        }
        Commands::Stock { action } => match action {
            StockCommands::Resumen => {
                let rows = koux_db::stock_resumen(&pool).await?;
                if cli.json {
                    println!("{}", serde_json::to_string_pretty(&rows)?);
                } else {
                    for r in rows {
                        println!("{:<20} {}", r.estado_produccion, r.cantidad);
                    }
                }
            }
            StockCommands::Audit { limit } => {
                let report = koux_db::stock_audit(&pool, limit).await?;
                if cli.json {
                    println!("{}", serde_json::to_string_pretty(&report)?);
                } else {
                    println!("STOCK sin fecha_stock: {}", report.stock_sin_fecha);
                    println!("VENDIDO sin fecha_vendido: {}", report.vendido_sin_fecha);
                    for c in report.categorias {
                        println!("- {}: {}", c.titulo, c.total);
                    }
                }
            }
            StockCommands::Valorizado => {
                let report = koux_db::stock_valorizado(&pool).await?;
                if cli.json {
                    println!("{}", serde_json::to_string_pretty(&report)?);
                } else {
                    println!(
                        "Unidades={} Costo={} PVP={} Margen={}",
                        report.total_unidades_no_vendidas,
                        report.valor_total_costo_ars,
                        report.valor_total_pvp_ars,
                        report.margen_potencial_ars
                    );
                }
            }
            StockCommands::AlertasQuiebre { umbral } => {
                let report = koux_db::stock_alertas_quiebre(&pool, umbral).await?;
                if cli.json {
                    println!("{}", serde_json::to_string_pretty(&report)?);
                } else {
                    println!("Alertas quiebre (<= {umbral}): {}", report.cantidad_alertas);
                }
            }
            StockCommands::Reconciliar { apply } => {
                let rep = koux_db::stock_reconciliar_apply(&pool, apply).await?;
                if cli.json {
                    println!("{}", serde_json::to_string_pretty(&rep)?);
                } else {
                    println!(
                        "Reconciliar (dry_run={}) | stock_fecha={} vendido_fecha={}",
                        rep.dry_run, rep.fixed_stock_fecha, rep.fixed_vendido_fecha
                    );
                }
            }
        },
        Commands::Fiscal { action } => match action {
            FiscalCommands::Prorrateo { periodo } => {
                let res = koux_db::get_prorrateo_iibb(&pool, &periodo).await?;
                if cli.json {
                    println!("{}", serde_json::to_string_pretty(&res)?);
                } else {
                    println!(
                        "Periodo {} | Ingresos: {} | Impuesto: {} | Saldo: {}",
                        res.periodo, res.ingresos_total, res.total_impuesto, res.total_saldo
                    );
                }
            }
            FiscalCommands::Sifere { periodo } => {
                let txt = koux_db::get_sifere_export(&pool, &periodo).await?;
                if cli.json {
                    println!("{}", serde_json::to_string(&txt)?);
                } else {
                    print!("{txt}");
                }
            }
            FiscalCommands::LibroIva { periodo } => {
                let ventas = koux_db::get_libro_iva_ventas(&pool, &periodo).await?;
                let compras = koux_db::get_libro_iva_compras(&pool, &periodo).await?;
                let preview = koux_db::get_libro_iva_preview(&pool, &periodo).await?;
                if cli.json {
                    let bundle = LibroIvaBundle {
                        ventas,
                        compras,
                        preview,
                    };
                    println!("{}", serde_json::to_string_pretty(&bundle)?);
                } else {
                    println!(
                        "Libro IVA {} | Ventas={} Compras={} Saldo={}",
                        preview.periodo,
                        preview.ventas.cantidad,
                        preview.compras.cantidad,
                        preview.saldo_iva
                    );
                }
            }
            FiscalCommands::Vencimientos { periodo } => {
                let items = koux_db::get_vencimientos(&pool, &periodo).await?;
                if cli.json {
                    println!("{}", serde_json::to_string_pretty(&items)?);
                } else {
                    for i in items {
                        println!("{} | {} | {}", i.fecha_vto, i.nombre, i.estado);
                    }
                }
            }
            FiscalCommands::PosicionIva { periodo } => {
                let pos = koux_db::get_posicion_iva(&pool, &periodo).await?;
                if cli.json {
                    println!("{}", serde_json::to_string_pretty(&pos)?);
                } else {
                    println!(
                        "IVA {} | Debito={} Credito={} Saldo={}",
                        pos.periodo, pos.debito_fiscal, pos.credito_fiscal, pos.saldo_iva
                    );
                }
            }
            FiscalCommands::AuditarComprobantes { periodo } => {
                let rep = koux_db::fiscal_auditar_comprobantes(&pool, &periodo).await?;
                if cli.json {
                    println!("{}", serde_json::to_string_pretty(&rep)?);
                } else {
                    println!(
                        "Auditoría {} | total={} aprobados={} saltos={}",
                        rep.periodo,
                        rep.total_comprobantes,
                        rep.aprobados,
                        rep.saltos_numeracion.len()
                    );
                }
            }
            FiscalCommands::Monotributo => {
                let rep = koux_db::fiscal_estado_monotributo(&pool).await?;
                if cli.json {
                    println!("{}", serde_json::to_string_pretty(&rep)?);
                } else {
                    println!(
                        "Monotributo={} | 12m=${}",
                        rep.es_monotributo, rep.ventas_facturadas_12m_ars
                    );
                }
            }
            FiscalCommands::Retenciones { periodo } => {
                let rep = koux_db::fiscal_retenciones_resumen(&pool, &periodo).await?;
                if cli.json {
                    println!("{}", serde_json::to_string_pretty(&rep)?);
                } else {
                    println!("Retenciones {} | cnt={} total=${}", rep.periodo, rep.cantidad, rep.total_ars);
                }
            }
            FiscalCommands::ConciliacionRetenciones => {
                let rep = koux_db::fiscal_estado_conciliacion_retenciones(&pool).await?;
                if cli.json {
                    println!("{}", serde_json::to_string_pretty(&rep)?);
                } else {
                    println!(
                        "Retenciones: total={} conciliadas={} pendientes={} aplicadas_ddjj={}",
                        rep.total_retenciones,
                        rep.conciliadas,
                        rep.pendientes_conciliacion,
                        rep.aplicadas_ddjj
                    );
                }
            }
            FiscalCommands::EmitirPreview {
                pedido_id,
                condicion_iva,
                nro_doc,
                razon_social,
            } => {
                let rep = koux_db::fiscal_emitir_factura_asistida_preview(
                    &pool,
                    pedido_id,
                    condicion_iva.as_deref(),
                    nro_doc.as_deref(),
                    razon_social.as_deref(),
                )
                .await?;
                if cli.json {
                    println!("{}", serde_json::to_string_pretty(&rep)?);
                } else {
                    println!(
                        "Preview #{} -> {} (${})",
                        rep.pedido_id,
                        rep.comprobante_a_emitir.tipo,
                        rep.comprobante_a_emitir.total_a_facturar_ars
                    );
                }
            }
            FiscalCommands::ImportSircreb { csv_path, apply } => {
                let bytes = std::fs::read(&csv_path)?;
                let contenido = match String::from_utf8(bytes) {
                    Ok(s) => s,
                    Err(e) => e.into_bytes().into_iter().map(|b| b as char).collect(),
                };
                let rep = koux_db::fiscal_importar_sircreb(&pool, &contenido, !apply).await?;
                if cli.json {
                    println!("{}", serde_json::to_string_pretty(&rep)?);
                } else {
                    println!(
                        "SIRCREB (dry_run={}) | nuevas={} dup={} err={} total=${}",
                        rep.dry_run, rep.nuevas, rep.duplicadas, rep.errores, rep.total_monto
                    );
                }
            }
            FiscalCommands::ImportMisRetenciones { csv_path, apply } => {
                let bytes = std::fs::read(&csv_path)?;
                let contenido = match String::from_utf8(bytes) {
                    Ok(s) => s,
                    Err(e) => e.into_bytes().into_iter().map(|b| b as char).collect(),
                };
                let rep =
                    koux_db::fiscal_importar_mis_retenciones(&pool, &contenido, !apply).await?;
                if cli.json {
                    println!("{}", serde_json::to_string_pretty(&rep)?);
                } else {
                    println!(
                        "Mis Retenciones (dry_run={}) | nuevas={} dup={} err={} total=${}",
                        rep.dry_run, rep.nuevas, rep.duplicadas, rep.errores, rep.total_monto
                    );
                }
            }
            FiscalCommands::ArcaCheck {
                cert,
                key,
                cbte_tipo,
            } => {
                let prev = koux_db::fiscal_emitir_factura_asistida_preview(&pool, 1, None, None, None).await?;
                let cuit = prev.emisor.cuit;
                let pv = prev.emisor.punto_venta;
                let homo = prev.emisor.entorno.contains("HOMOLOGACION");
                let servicio = if homo { "wsfe_homo" } else { "wsfe" };
                let arca = koux_integrations::ArcaClient::new(homo)?;
                let (token, sign, from_cache) =
                    if let Some(cached) = koux_db::fiscal_get_cached_wsaa_token(&pool, servicio).await? {
                        (cached.token, cached.sign, true)
                    } else {
                        let now = chrono::Utc::now();
                        let ltr = koux_core::arca::build_login_ticket_request(
                            "wsfe",
                            now.timestamp() as u64,
                            now,
                        );
                        let cms_b64 = koux_core::arca::sign_ltr_cms_openssl(&ltr, &cert, &key)
                            .map_err(anyhow::Error::msg)?;
                        let wsaa_xml = arca
                            .post_wsaa_soap(&koux_core::arca::build_wsaa_login_cms_soap(&cms_b64))
                            .await?;
                        let creds = koux_core::arca::parse_wsaa_credentials(&wsaa_xml)
                            .map_err(anyhow::Error::msg)?;
                        let expira = creds
                            .expiration_time
                            .as_deref()
                            .and_then(|s| chrono::DateTime::parse_from_rfc3339(s).ok())
                            .map(|d| d.naive_utc())
                            .unwrap_or_else(|| (now + chrono::Duration::hours(11)).naive_utc());
                        let _ = koux_db::fiscal_save_wsaa_token(
                            &pool,
                            servicio,
                            &creds.token,
                            &creds.sign,
                            expira,
                        )
                        .await;
                        (creds.token, creds.sign, false)
                    };
                let wsfe_req = koux_core::arca::build_fe_comp_ultimo_autorizado_soap(
                    &token,
                    &sign,
                    &cuit,
                    pv,
                    cbte_tipo,
                );
                let wsfe_xml = arca
                    .post_wsfe_soap("FECompUltimoAutorizado", &wsfe_req)
                    .await?;
                let cbte_nro = koux_core::arca::extract_xml_tag(&wsfe_xml, "CbteNro")
                    .unwrap_or("0")
                    .to_string();
                let out = serde_json::json!({
                    "ok": true,
                    "homologacion": homo,
                    "from_cache": from_cache,
                    "cuit": cuit,
                    "punto_venta": pv,
                    "cbte_tipo": cbte_tipo,
                    "ultimo_autorizado": cbte_nro,
                });
                println!("{}", serde_json::to_string_pretty(&out)?);
            }
            FiscalCommands::ImportarCsvArca { csv_path, apply } => {
                let raw = std::fs::read_to_string(&csv_path)?;
                let mut total_rows = 0usize;
                let mut valid_rows = 0usize;
                for (idx, line) in raw.lines().enumerate() {
                    let l = line.trim();
                    if l.is_empty() || idx == 0 {
                        continue;
                    }
                    total_rows += 1;
                    let cols: Vec<&str> = l.split(';').collect();
                    if cols.len() >= 4 {
                        valid_rows += 1;
                    }
                }
                let out = serde_json::json!({
                    "dry_run": !apply,
                    "csv_path": csv_path.display().to_string(),
                    "total_rows": total_rows,
                    "valid_rows": valid_rows,
                });
                println!("{}", serde_json::to_string_pretty(&out)?);
            }
        },
        Commands::Competencia { action } => match action {
            CompetenciaCommands::Resumen => {
                let res = koux_db::competencia_resumen(&pool).await?;
                if cli.json {
                    println!("{}", serde_json::to_string_pretty(&res)?);
                } else {
                    println!("Competencia publicaciones={}", res.total_publicaciones);
                }
            }
            CompetenciaCommands::Top { limite } => {
                let rows = koux_db::competencia_top_competidores(&pool, limite).await?;
                if cli.json {
                    println!("{}", serde_json::to_string_pretty(&rows)?);
                } else {
                    for r in rows {
                        println!("{} | exitosas={} total={}", r.nombre, r.publicaciones_exitosas, r.total_publicaciones);
                    }
                }
            }
            CompetenciaCommands::Explorar { segmento, limite } => {
                let rows = koux_db::competencia_explorar_publicaciones(&pool, segmento.as_deref(), limite).await?;
                if cli.json {
                    println!("{}", serde_json::to_string_pretty(&rows)?);
                } else {
                    for r in rows {
                        println!("{} | ${} | {}", r.competidor, r.precio_actual, r.titulo);
                    }
                }
            }
            CompetenciaCommands::CambiosPrecios { competidor, limite } => {
                let rep = koux_db::competencia_cambios_precios_historial(
                    &pool,
                    competidor.as_deref(),
                    limite,
                )
                .await?;
                if cli.json {
                    println!("{}", serde_json::to_string_pretty(&rep)?);
                } else {
                    println!(
                        "Cambios competencia={} lotes={}",
                        rep.total_cambios,
                        rep.ultimos_lotes.len()
                    );
                }
            }
            CompetenciaCommands::SimularPrecio {
                precio,
                precio_actual,
                segmento,
            } => {
                let rep = koux_db::competencia_simular_posicionamiento_precio(
                    &pool,
                    precio,
                    precio_actual,
                    segmento.as_deref(),
                )
                .await?;
                if cli.json {
                    println!("{}", serde_json::to_string_pretty(&rep)?);
                } else {
                    println!(
                        "Simulación ${} -> {} | mercado pct={}%",
                        rep.precio_propuesto_ars,
                        rep.segmento_propuesto,
                        rep.universo_mercado.percentil_propuesto
                    );
                }
            }
            CompetenciaCommands::ImportJson {
                json_path,
                fuente,
                apply,
            } => {
                let raw = std::fs::read_to_string(&json_path)?;
                let records: Vec<koux_db::CompetitorImportRecord> = serde_json::from_str(&raw)?;
                let fname = json_path
                    .file_name()
                    .and_then(|s| s.to_str())
                    .unwrap_or("import.json");
                let notas = format!("Importado por CLI (Rust) desde {fname}");
                let rep = koux_db::competencia_import_records(
                    &pool,
                    &records,
                    &fuente,
                    &notas,
                    !apply,
                )
                .await?;
                if cli.json {
                    println!("{}", serde_json::to_string_pretty(&rep)?);
                } else {
                    println!(
                        "Importación competencia (dry_run={}) | lote={:?} procesados={} creados={} actualizados={} cambios_precio={}",
                        rep.dry_run, rep.lote_id, rep.total_procesados, rep.creados, rep.actualizados, rep.cambios_precio
                    );
                }
            }
        },
        Commands::Ventas { action } => match action {
            VentasCommands::PorCanal => {
                let rows = koux_db::ventas_por_canal(&pool).await?;
                if cli.json {
                    println!("{}", serde_json::to_string_pretty(&rows)?);
                } else {
                    for r in rows {
                        println!("{:<15} pedidos={} total={}", r.canal, r.pedidos, r.total_monto);
                    }
                }
            }
            VentasCommands::Metricas { periodo } => {
                let m = koux_db::ventas_metricas_periodo(&pool, &periodo).await?;
                if cli.json {
                    println!("{}", serde_json::to_string_pretty(&m)?);
                } else {
                    println!(
                        "Ventas {} | pedidos={} total_ars={} pagado={}",
                        m.periodo, m.total_pedidos, m.total_monto_ars, m.total_pagado
                    );
                }
            }
            VentasCommands::TopProductos { periodo, limite } => {
                let rows = koux_db::ventas_top_productos(&pool, &periodo, limite).await?;
                if cli.json {
                    println!("{}", serde_json::to_string_pretty(&rows)?);
                } else {
                    for r in rows {
                        println!("{} | {} uds | ${}", r.modelo, r.unidades_vendidas, r.total_recaudado_ars);
                    }
                }
            }
            VentasCommands::Devoluciones { periodo } => {
                let rep = koux_db::ventas_devoluciones_cambios(&pool, &periodo).await?;
                if cli.json {
                    println!("{}", serde_json::to_string_pretty(&rep)?);
                } else {
                    println!("Devoluciones {} | tasa={}%", rep.periodo, rep.tasa_pct);
                }
            }
            VentasCommands::RemitosMayoristas { limite } => {
                let rep = koux_db::ventas_remitos_mayoristas(&pool, limite).await?;
                if cli.json {
                    println!("{}", serde_json::to_string_pretty(&rep)?);
                } else {
                    println!("Remitos mayoristas={}", rep.total_remitos);
                }
            }
            VentasCommands::Seguimiento {
                solo_pendientes,
                limite,
            } => {
                let rep =
                    koux_db::ventas_seguimiento_pedidos(&pool, solo_pendientes, limite).await?;
                if cli.json {
                    println!("{}", serde_json::to_string_pretty(&rep)?);
                } else {
                    println!("Pedidos seguimiento={}", rep.cantidad_encontrados);
                }
            }
            VentasCommands::Evolucion { meses } => {
                let rows = koux_db::ventas_evolucion_temporal(&pool, meses).await?;
                if cli.json {
                    println!("{}", serde_json::to_string_pretty(&rows)?);
                } else {
                    for r in rows {
                        println!("{} | {} pedidos | ${}", r.periodo, r.pedidos, r.facturacion_ars);
                    }
                }
            }
            VentasCommands::CompararPeriodos {
                desde_a,
                hasta_a,
                desde_b,
                hasta_b,
                canal,
            } => {
                let rep = koux_db::ventas_comparar_periodos(
                    &pool,
                    &desde_a,
                    &hasta_a,
                    &desde_b,
                    &hasta_b,
                    canal.as_deref(),
                )
                .await?;
                if cli.json {
                    println!("{}", serde_json::to_string_pretty(&rep)?);
                } else {
                    println!(
                        "A: {} peds (${}) vs B: {} peds (${})",
                        rep.periodo_a_base.pedidos,
                        rep.periodo_a_base.facturacion_ars,
                        rep.periodo_b_comparado.pedidos,
                        rep.periodo_b_comparado.facturacion_ars
                    );
                }
            }
        },
        Commands::Backup { .. } => unreachable!(),
        Commands::Costos { action } => match action {
            CostosCommands::PreciosDesactualizados { umbral, limite } => {
                let report = koux_db::costos_precios_desactualizados(&pool, umbral, limite).await?;
                if cli.json {
                    println!("{}", serde_json::to_string_pretty(&report)?);
                } else {
                    println!(
                        "Precios desactualizados={} (umbral={}%)",
                        report.total_alertas, report.umbral_aumento_pct
                    );
                }
            }
            CostosCommands::PuntoEquilibrio { periodo } => {
                let rep = koux_db::costos_punto_equilibrio(&pool, &periodo).await?;
                if cli.json {
                    println!("{}", serde_json::to_string_pretty(&rep)?);
                } else {
                    println!(
                        "Punto equilibrio {} | CF={} FactMin={}",
                        rep.periodo, rep.costos_fijos_mensuales_ars, rep.facturacion_minima_equilibrio_ars
                    );
                }
            }
            CostosCommands::EstadoResultados { periodo } => {
                let rep = koux_db::costos_estado_resultados(&pool, &periodo).await?;
                if cli.json {
                    println!("{}", serde_json::to_string_pretty(&rep)?);
                } else {
                    println!(
                        "P&L {} | Ventas={} CMV={} Utilidad={}",
                        rep.periodo, rep.ventas_totales_ars, rep.cmv_total_ars, rep.utilidad_operativa_ars
                    );
                }
            }
            CostosCommands::ImpactoDevaluacion { nuevo_dolar } => {
                let rep = koux_db::costos_impacto_devaluacion(&pool, nuevo_dolar).await?;
                if cli.json {
                    println!("{}", serde_json::to_string_pretty(&rep)?);
                } else {
                    println!(
                        "Devaluación {} -> {} ({}%) | {} insumos USD",
                        rep.dolar_actual, rep.dolar_proyectado, rep.variacion_dolar_pct, rep.total_insumos_usd
                    );
                }
            }
            CostosCommands::AnalisisModelo { modelo } => {
                let rep = koux_db::costos_analisis_modelo(&pool, &modelo).await?;
                if cli.json {
                    println!("{}", serde_json::to_string_pretty(&rep)?);
                } else {
                    println!(
                        "{} ({}) | costo=${} | pvp=${} | margen={}%",
                        rep.modelo,
                        rep.color,
                        rep.costo_total_unitario_ars,
                        rep.precio_lista_ars,
                        rep.margen_bruto_pct
                    );
                }
            }
            CostosCommands::MargenPorCanal { modelo } => {
                let rep = koux_db::costos_margen_por_canal(&pool, &modelo).await?;
                if cli.json {
                    println!("{}", serde_json::to_string_pretty(&rep)?);
                } else {
                    println!(
                        "{} | costo=${} | esquemas={} | ml={}",
                        rep.modelo,
                        rep.costo_fabricacion_ars,
                        rep.esquemas_por_canal.len(),
                        rep.mercadolibre_publicaciones.len()
                    );
                }
            }
            CostosCommands::BeRoas {
                modelo,
                pvp,
                cuotas,
                envio,
            } => {
                let rep = koux_db::copilot_ads_calcular_be_roas(
                    &pool, &modelo, pvp, cuotas, envio,
                )
                .await?;
                if cli.json {
                    println!("{}", serde_json::to_string_pretty(&rep)?);
                } else {
                    println!(
                        "{} | bE-ROAS={}x | MaxCPA=${}",
                        rep.modelo, rep.be_roas, rep.max_cpa_ars
                    );
                }
            }
        },
        Commands::Prod { action } => match action {
            ProdCommands::Talleres => {
                let report = koux_db::prod_estado_talleres(&pool).await?;
                if cli.json {
                    println!("{}", serde_json::to_string_pretty(&report)?);
                } else {
                    println!("Talleres={}", report.total_talleres);
                }
            }
            ProdCommands::InsumosCriticos => {
                let report = koux_db::prod_insumos_criticos(&pool).await?;
                if cli.json {
                    println!("{}", serde_json::to_string_pretty(&report)?);
                } else {
                    println!("Insumos críticos={}", report.total_insumos_criticos);
                }
            }
            ProdCommands::Pipeline => {
                let report = koux_db::prod_pipeline_resumen(&pool).await?;
                if cli.json {
                    println!("{}", serde_json::to_string_pretty(&report)?);
                } else {
                    println!("Total en pipeline={}", report.total_en_pipeline);
                }
            }
            ProdCommands::Proveedores { nombre } => {
                let report =
                    koux_db::prod_proveedores_cuenta_corriente(&pool, nombre.as_deref()).await?;
                if cli.json {
                    println!("{}", serde_json::to_string_pretty(&report)?);
                } else {
                    println!("Proveedores={}", report.total_proveedores);
                }
            }
            ProdCommands::GenerarRemitosDiarios { apply } => {
                let out = koux_db::prod_generar_remitos_diarios(&pool, apply).await?;
                println!("{}", serde_json::to_string_pretty(&out)?);
            }
        },
        Commands::Ml { action } => match action {
            MlCommands::Resumen => {
                let res = koux_db::ml_resumen_operacion(&pool).await?;
                if cli.json {
                    println!("{}", serde_json::to_string_pretty(&res)?);
                } else {
                    println!(
                        "ML pubs={} preguntas={} reclamos={} pendientes={}",
                        res.publicaciones_vinculadas,
                        res.preguntas_sin_responder,
                        res.reclamos_abiertos,
                        res.items_pendientes_vinculo
                    );
                }
            }
            MlCommands::Pendientes { limite } => {
                let rep = koux_db::ml_items_pendientes_vinculo(&pool, limite).await?;
                if cli.json {
                    println!("{}", serde_json::to_string_pretty(&rep)?);
                } else {
                    println!("ML ítems pendientes={}", rep.total_pendientes);
                }
            }
            MlCommands::ReclamosPreguntas { limite } => {
                let rep = koux_db::ml_reclamos_y_preguntas(&pool, limite, true).await?;
                if cli.json {
                    println!("{}", serde_json::to_string_pretty(&rep)?);
                } else {
                    println!(
                        "ML reclamos={} preguntas={}",
                        rep.total_reclamos, rep.total_preguntas
                    );
                }
            }
            MlCommands::PublicacionesPrecios { limite } => {
                let rep = koux_db::ml_publicaciones_y_precios(&pool, limite).await?;
                if cli.json {
                    println!("{}", serde_json::to_string_pretty(&rep)?);
                } else {
                    println!("ML vínculos={}", rep.total_vinculos);
                }
            }
            MlCommands::SimularPush { modelo, categoria } => {
                let rep = koux_db::ml_simular_push_precios(
                    &pool,
                    modelo.as_deref(),
                    categoria.as_deref(),
                )
                .await?;
                if cli.json {
                    println!("{}", serde_json::to_string_pretty(&rep)?);
                } else {
                    println!(
                        "ML push dry-run | modelos={} items={} conflictos={}",
                        rep.modelos_evaluados,
                        rep.items_a_actualizar_count,
                        rep.conflictos_detectados.len()
                    );
                }
            }
            MlCommands::SyncStatuses {
                since,
                dry_run,
                apply,
                mock_file,
            } => {
                let effective_since = match since {
                    Some(s) => Some(s),
                    None => koux_db::ml_last_sync_at_max(&pool).await?,
                };
                let payload: serde_json::Value = if let Some(path) = mock_file {
                    let raw = std::fs::read_to_string(&path)?;
                    serde_json::from_str(&raw)?
                } else {
                    let (url, key, sec) = koux_db::get_ml_pull_credentials(&pool).await?;
                    let client = koux_integrations::MlProxyClient::new(url, key, sec)?;
                    client
                        .pull_status_updates(effective_since.as_deref())
                        .await?
                };
                let updates: Vec<koux_db::MlStatusUpdateInput> = payload
                    .get("updates")
                    .cloned()
                    .map(serde_json::from_value)
                    .transpose()?
                    .unwrap_or_default();
                let is_dry_run = !apply && dry_run;
                let rep =
                    koux_db::ml_aplicar_status_updates(&pool, &updates, is_dry_run).await?;
                if cli.json {
                    println!("{}", serde_json::to_string_pretty(&rep)?);
                } else {
                    println!(
                        "ML sync-statuses (dry_run={}) | total={} actualizados={} omitidos={}",
                        rep.dry_run, rep.total_updates, rep.actualizados, rep.omitidos
                    );
                }
            }
            MlCommands::SyncClaims {
                limit,
                apply,
                mock_file,
            } => {
                let is_mock = mock_file.is_some();
                let (payload, ml_client) = if let Some(path) = mock_file {
                    (
                        serde_json::from_str::<serde_json::Value>(&std::fs::read_to_string(&path)?)?,
                        None,
                    )
                } else {
                    let (url, key, sec) = koux_db::get_ml_pull_credentials(&pool).await?;
                    let client = koux_integrations::MlProxyClient::new(url, key, sec)?;
                    let p = client.pull_claims(limit.clamp(1, 100)).await?;
                    (p, Some(client))
                };
                let claims: Vec<koux_db::MlClaimInput> = payload
                    .get("claims")
                    .cloned()
                    .map(serde_json::from_value)
                    .transpose()?
                    .unwrap_or_default();
                let rep = koux_db::ml_sync_claims(&pool, &claims, !apply).await?;

                let mut cerrados_por_orden = 0usize;
                let mut preguntas_sync = 0usize;
                let mut preguntas_cerradas = 0usize;
                let mut mensajes_sync = 0usize;
                if apply && !is_mock {
                    if let Some(client) = ml_client {
                        let open_rows = koux_db::ml_list_open_claims(&pool)
                            .await
                            .unwrap_or_default();
                        for (claim_pk, claim_id, order_id) in open_rows {
                            if order_id.trim().is_empty() {
                                continue;
                            }
                            if let Ok(ord_payload) = client.get_order(&order_id).await {
                                let ord_status = ord_payload
                                    .get("order")
                                    .and_then(|o| o.get("status"))
                                    .and_then(|s| s.as_str())
                                    .unwrap_or("")
                                    .to_ascii_lowercase();
                                if ord_status == "cancelled"
                                    && koux_db::ml_close_claim_and_chat(&pool, claim_pk, &claim_id)
                                        .await
                                        .is_ok()
                                {
                                    cerrados_por_orden += 1;
                                }
                            }
                        }

                        if let Ok(q_payload) = client.pull_unanswered_questions(50).await {
                            let is_ok = q_payload
                                .get("ok")
                                .and_then(|v| v.as_bool())
                                .unwrap_or(false);
                            if is_ok {
                                if let Some(arr) =
                                    q_payload.get("questions").and_then(|v| v.as_array())
                                {
                                    let reconcile = arr.len() < 50;
                                    if let Ok((up, closed)) =
                                        koux_db::ml_sync_questions(&pool, arr, reconcile).await
                                    {
                                        preguntas_sync = up;
                                        preguntas_cerradas = closed;
                                    }
                                }
                            }
                        }

                        if let Ok(m_payload) = client.pull_messages(50).await {
                            let is_ok = m_payload
                                .get("ok")
                                .and_then(|v| v.as_bool())
                                .unwrap_or(false);
                            if is_ok {
                                if let Some(arr) =
                                    m_payload.get("messages").and_then(|v| v.as_array())
                                {
                                    if let Ok(up) = koux_db::ml_sync_messages(&pool, arr).await {
                                        mensajes_sync = up;
                                    }
                                }
                            }
                        }
                    }
                    let _ = koux_db::chat_sync_ml_local(&pool).await;
                }

                if cli.json {
                    println!(
                        "{}",
                        serde_json::to_string_pretty(&serde_json::json!({
                            "dry_run": rep.dry_run,
                            "total_claims": rep.total_claims,
                            "sincronizados": rep.sincronizados,
                            "creados": rep.creados,
                            "actualizados": rep.actualizados,
                            "cerrados_por_orden_cancelada": cerrados_por_orden,
                            "preguntas_sync": preguntas_sync,
                            "preguntas_cerradas": preguntas_cerradas,
                            "mensajes_sync": mensajes_sync,
                        }))?
                    );
                } else {
                    println!(
                        "ML sync-claims (dry_run={}) | claims={} sync={} creados={} act={} cerrados_auto={} | preguntas_sync={} preguntas_cerradas={} | mensajes_sync={}",
                        rep.dry_run, rep.total_claims, rep.sincronizados, rep.creados, rep.actualizados, cerrados_por_orden, preguntas_sync, preguntas_cerradas, mensajes_sync
                    );
                }
            }
            MlCommands::AutoArchivar { apply, mock_file } => {
                let payload: serde_json::Value = if let Some(path) = mock_file {
                    serde_json::from_str(&std::fs::read_to_string(&path)?)?
                } else {
                    let (url, key, sec) = koux_db::get_ml_pull_credentials(&pool).await?;
                    let client = koux_integrations::MlProxyClient::new(url, key, sec)?;
                    client.pull_orders(1, 50).await?
                };
                let orders: Vec<koux_db::MlOrderArchiveInput> = payload
                    .get("orders")
                    .cloned()
                    .map(serde_json::from_value)
                    .transpose()?
                    .unwrap_or_default();
                let rep = koux_db::ml_auto_archivar(&pool, &orders, !apply).await?;
                if cli.json {
                    println!("{}", serde_json::to_string_pretty(&rep)?);
                } else {
                    println!(
                        "ML auto-archivar (dry_run={}) | archivadas={} desarchivadas={}",
                        rep.dry_run, rep.archivadas.len(), rep.desarchivadas.len()
                    );
                }
            }
            MlCommands::PullOrders {
                page,
                per_page,
                mock_file,
            } => {
                let payload: serde_json::Value = if let Some(path) = mock_file {
                    serde_json::from_str(&std::fs::read_to_string(&path)?)?
                } else {
                    let (url, key, sec) = koux_db::get_ml_pull_credentials(&pool).await?;
                    let client = koux_integrations::MlProxyClient::new(url, key, sec)?;
                    client.pull_orders(page, per_page).await?
                };
                println!("{}", serde_json::to_string_pretty(&payload)?);
            }
        },
        Commands::Mkt { action } => match action {
            MktCommands::Clientes { limite } => {
                let res = koux_db::mkt_analisis_clientes(&pool, limite).await?;
                if cli.json {
                    println!("{}", serde_json::to_string_pretty(&res)?);
                } else {
                    println!("Clientes analizados={}", res.total_clientes_analizados);
                }
            }
            MktCommands::Inactivos { dias, limite } => {
                let res = koux_db::mkt_clientes_inactivos(&pool, dias, limite).await?;
                if cli.json {
                    println!("{}", serde_json::to_string_pretty(&res)?);
                } else {
                    println!("Inactivos (>{dias}d)={}", res.total_inactivos);
                }
            }
            MktCommands::PrecioObjetivo {
                costo,
                margen,
                comision,
            } => {
                let res = koux_core::pricing::mkt_calculadora_precio_objetivo(
                    costo, margen, comision,
                )
                .map_err(anyhow::Error::msg)?;
                if cli.json {
                    println!("{}", serde_json::to_string_pretty(&res)?);
                } else {
                    println!(
                        "PVP sugerido=${} | comercial=${}",
                        res.precio_venta_sugerido_ars, res.precio_redondeado_comercial_ars
                    );
                }
            }
            MktCommands::SimularDescuento {
                modelo,
                descuento,
                comision,
            } => {
                let res = koux_db::mkt_simulador_descuentos(
                    &pool, &modelo, descuento, comision,
                )
                .await?;
                if cli.json {
                    println!("{}", serde_json::to_string_pretty(&res)?);
                } else {
                    println!(
                        "{} | promo=${} | margen={}%",
                        res.modelo, res.nuevo_precio_promocional_ars, res.margen_neto_resultante_pct
                    );
                }
            }
            MktCommands::ReactivarMensaje {
                cliente,
                descuento,
                cupon,
                link,
            } => {
                let res = koux_db::mkt_redactar_mensaje_reactivacion(
                    &pool, &cliente, descuento, &cupon, &link,
                )
                .await?;
                if cli.json {
                    println!("{}", serde_json::to_string_pretty(&res)?);
                } else {
                    println!("{} -> {}", res.cliente.nombre_completo, res.whatsapp_click_to_chat);
                }
            }
            MktCommands::CampanaReactivacion {
                dias,
                limite,
                descuento,
                cupon,
            } => {
                let res = koux_db::mkt_campana_reactivacion_masiva(
                    &pool, dias, limite, descuento, &cupon,
                )
                .await?;
                if cli.json {
                    println!("{}", serde_json::to_string_pretty(&res)?);
                } else {
                    println!("Propuestas={}", res.cantidad_propuestas);
                }
            }
            MktCommands::CopysInstagram {
                producto,
                con_cuotas,
            } => {
                let res = koux_db::creative_redactar_copys_instagram(
                    &pool, &producto, con_cuotas,
                )
                .await?;
                if cli.json {
                    println!("{}", serde_json::to_string_pretty(&res)?);
                } else {
                    println!("{} | {} variantes", res.producto, res.variantes_copy.len());
                }
            }
            MktCommands::BriefCampana { producto, angulo } => {
                let res = koux_db::creative_generar_brief_campana(&pool, &producto, &angulo).await?;
                if cli.json {
                    println!("{}", serde_json::to_string_pretty(&res)?);
                } else {
                    println!(
                        "{} | {}",
                        res.producto, res.brief_creativo.angulo_estrategico
                    );
                }
            }
        },
        Commands::Auditoria { limite } => {
            let res = koux_db::auditoria_ultimos_cambios(&pool, limite).await?;
            if cli.json {
                println!("{}", serde_json::to_string_pretty(&res)?);
            } else {
                println!("Auditoría total={}", res.total_registros);
            }
        }
        Commands::AuditoriaPrecios { limite } => {
            let res = koux_db::auditoria_historial_cambios_precios(&pool, limite).await?;
            if cli.json {
                println!("{}", serde_json::to_string_pretty(&res)?);
            } else {
                println!(
                    "Historial precios | insumos={} modelos={}",
                    res.total_historial_insumos, res.total_historical_modelos
                );
            }
        }
        Commands::Notificaciones { limite } => {
            let res = koux_db::notificaciones_listar_alertas(&pool, limite).await?;
            if cli.json {
                println!("{}", serde_json::to_string_pretty(&res)?);
            } else {
                println!("Notificaciones total={} no_leidas={}", res.total, res.no_leidas);
            }
        }
        Commands::GenerarAlertas { apply } => {
            let res = koux_db::notificaciones_generar_alertas(&pool, !apply).await?;
            if cli.json {
                println!("{}", serde_json::to_string_pretty(&res)?);
            } else {
                println!(
                    "Alertas (dry_run={}) | nuevas={} (modelos={} insumos={} retrasos={})",
                    res.dry_run,
                    res.nuevas_generadas,
                    res.candidatas_stock_modelo,
                    res.candidatas_stock_insumo,
                    res.candidatas_retraso
                );
            }
        }
        Commands::AuthPerms { user_id } => {
            let perms = koux_db::get_user_permissions(&pool, user_id).await?;
            if cli.json {
                println!("{}", serde_json::to_string_pretty(&perms)?);
            } else {
                println!("User #{user_id} perms={}", perms.len());
            }
        }
        Commands::GenerarAlertasFiscales {
            periodo,
            dias,
            apply,
        } => {
            let res = koux_db::notificaciones_generar_alertas_fiscales(
                &pool,
                periodo.as_deref(),
                dias,
                !apply,
            )
            .await?;
            if cli.json {
                println!("{}", serde_json::to_string_pretty(&res)?);
            } else {
                println!(
                    "Alertas fiscales {} (dry_run={}) | proximos={} nuevas={}",
                    res.periodo, res.dry_run, res.vencimientos_proximos, res.nuevas_generadas
                );
            }
        }
        Commands::Copilot { periodo } => {
            let res = koux_db::copilot_resumen_general(&pool, &periodo).await?;
            if cli.json {
                println!("{}", serde_json::to_string_pretty(&res)?);
            } else {
                println!(
                    "Resumen 360 {} | pedidos={} utilidad={}",
                    res.periodo, res.ventas.total_pedidos, res.estado_resultados.utilidad_operativa_ars
                );
            }
        }
        Commands::Logistica => {
            let res = koux_db::logistica_panel_envios(&pool).await?;
            if cli.json {
                println!("{}", serde_json::to_string_pretty(&res)?);
            } else {
                println!(
                    "Logística | envíos={} gasto=${} tracking={}",
                    res.total_movimientos, res.gasto_total_envios_ars, res.con_tracking
                );
            }
        }
        Commands::SyncCorreo { all } => {
            let res = koux_db::logistica_pendientes_correo_tracking(&pool, all).await?;
            if cli.json {
                println!("{}", serde_json::to_string_pretty(&res)?);
            } else {
                println!(
                    "Sync Correo (enabled={} interval={}m) | pendientes={}",
                    res.correo_sync_enabled, res.interval_minutes, res.total_pendientes
                );
            }
        }
        Commands::Chat => {
            let res = koux_db::chat_resumen_bandeja(&pool).await?;
            if cli.json {
                println!("{}", serde_json::to_string_pretty(&res)?);
            } else {
                println!(
                    "Chat | convs={} msgs={} meta_cfgs={}",
                    res.total_conversaciones, res.total_mensajes, res.configuraciones_meta
                );
            }
        }
        Commands::ChatLeer { id, limite } => {
            let res = koux_db::chat_leer_conversacion(&pool, id, limite).await?;
            if cli.json {
                println!("{}", serde_json::to_string_pretty(&res)?);
            } else {
                match res {
                    Some(c) => println!("Conv #{} | msgs={}", c.conversacion.id, c.total_mensajes_mostrados),
                    None => println!("No existe conversación #{id}"),
                }
            }
        }
    }
    Ok(())
}

fn rotate_backups(dir: &Path, keep: usize) -> Result<()> {
    if keep == 0 {
        return Ok(());
    }
    let mut files: Vec<PathBuf> = std::fs::read_dir(dir)?
        .filter_map(|e| e.ok().map(|x| x.path()))
        .filter(|p| {
            p.file_name()
                .and_then(|n| n.to_str())
                .is_some_and(|n| n.starts_with("koux_db_") && n.ends_with(".sql.gz"))
        })
        .collect();
    files.sort();
    if files.len() > keep {
        for old in &files[..files.len() - keep] {
            let _ = std::fs::remove_file(old);
        }
    }
    Ok(())
}

fn run_backup(db_url: &str, out_dir: &Path, keep: usize) -> Result<PathBuf> {
    let rest = db_url
        .strip_prefix("mysql://")
        .context("DATABASE_URL debe iniciar con mysql://")?;
    let (creds, host_db) = rest.split_once('@').context("URL inválida")?;
    let (user, pass) = creds.split_once(':').unwrap_or((creds, ""));
    let (host_port, db) = host_db.split_once('/').context("Falta nombre de DB")?;
    let (host, port) = host_port.split_once(':').unwrap_or((host_port, "3306"));

    std::fs::create_dir_all(out_dir)?;
    let ts = Local::now().format("%Y%m%d_%H%M%S");
    let dest = out_dir.join(format!("koux_db_{ts}.sql.gz"));

    let dump_bin = ["mariadb-dump", "mysqldump"]
        .into_iter()
        .find(|b| Command::new(b).arg("--version").output().is_ok())
        .context("No se encontró mariadb-dump ni mysqldump en PATH")?;

    let output = Command::new(dump_bin)
        .args([
            "--single-transaction",
            "--quick",
            "--routines",
            "--triggers",
            "-h",
            host,
            "-P",
            port,
            "-u",
            user,
            &format!("-p{pass}"),
            db,
        ])
        .output()?;

    anyhow::ensure!(
        output.status.success(),
        "{dump_bin} falló: {}",
        String::from_utf8_lossy(&output.stderr)
    );

    let file = std::fs::File::create(&dest)?;
    let mut gz = GzEncoder::new(file, Compression::default());
    std::io::Write::write_all(&mut gz, &output.stdout)?;
    gz.finish()?;

    rotate_backups(out_dir, keep)?;
    Ok(dest)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn test_rotate_backups() {
        let tmp = std::env::temp_dir().join(format!("koux_rot_{}", std::process::id()));
        let _ = std::fs::remove_dir_all(&tmp);
        std::fs::create_dir_all(&tmp).unwrap();
        for i in 1..=5 {
            std::fs::write(tmp.join(format!("koux_db_2026120{i}_000000.sql.gz")), b"x").unwrap();
        }
        rotate_backups(&tmp, 2).unwrap();
        let remaining: Vec<_> = std::fs::read_dir(&tmp).unwrap().collect();
        assert_eq!(remaining.len(), 2);
        let _ = std::fs::remove_dir_all(&tmp);
    }
}
