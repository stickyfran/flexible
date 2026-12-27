pub mod auditoria;
pub mod auth;
pub mod chat;
pub mod competencia;
pub mod costos;
pub mod email;
pub mod fiscal;
pub mod marketing;
pub mod meta;
pub mod ml;
pub mod notificaciones;
pub mod produccion;
pub mod stock;
pub mod ventas;

use anyhow::Result;
use serde::Serialize;
use sqlx::{mysql::MySqlPoolOptions, MySqlPool};

pub use auditoria::{
    auditoria_historial_cambios_precios, auditoria_ultimos_cambios, AuditoriaEntry,
    AuditoriaResumen, HistorialInsumoPrecioRow, HistorialPreciosReport,
};
pub use auth::{authenticate_user, get_user_permissions, AuthUserInfo};
pub use chat::{
    chat_get_bubbles_enabled, chat_get_ml_context, chat_get_order_timeline, chat_ingest_claim_messages,
    chat_ingestar_mensajes_entrantes, chat_leer_conversacion, chat_list_autoreply_rules,
    chat_resumen_bandeja, chat_set_bubbles_enabled, chat_sugerir_respuesta, chat_sync_ml_local,
    ensure_chat2_schema, AutoReplyRuleRow, ChatAutoReplySuggestion, ChatBandejaResumen,
    ChatConversacionDetalleReport, ChatConversacionInfo, ChatMensajeRow, ChatMlContext,
    ChatMlUnifiedSyncReport, ChatWebhookIngestReport, ChatWebhookMessageInput, MlClaimMessageInput,
};
pub use competencia::{
    competencia_cambios_precios_historial, competencia_explorar_publicaciones,
    competencia_import_records, competencia_resumen, competencia_simular_posicionamiento_precio,
    competencia_top_competidores, CambioPrecioCompetenciaRow, CompetenciaHistorialCambiosReport,
    CompetenciaResumen, CompetitorImportRecord, ImportLoteReport, LoteCompetenciaRow,
    PublicacionCompetenciaRow, SimularPosicionamientoReport, TopCompetidorRow,
    UniversoPosicionamiento,
};
pub use costos::{
    copilot_ads_calcular_be_roas, costos_analisis_modelo, costos_estado_resultados,
    costos_impacto_devaluacion, costos_margen_por_canal, costos_precios_desactualizados,
    costos_punto_equilibrio, AnalisisModeloInsumoRow, AnalisisModeloReport, BeRoasReport,
    EstadoResultadosReport, ImpactoDevaluacionReport, InsumoUsdImpacto, MargenEsquemaCanalRow,
    MargenMlSimRow, MargenPorCanalReport, PrecioDesactualizadoItem, PreciosDesactualizadosReport,
    PuntoEquilibrioReport,
};
pub use email::{
    email_clientes_suggest, email_delete_account, email_get_account_full, email_get_message,
    email_insert_sent, email_list_accounts, email_list_active_accounts_full, email_list_messages,
    email_move_folder, email_set_read, email_toggle_star, email_update_sync_status,
    email_upsert_account, email_upsert_fetched, ensure_email_schema, EmailAccountFull,
    EmailAccountPublic, EmailAccountUpsertInput, EmailClienteSuggest, EmailFetchedInput,
    EmailFolderCounts, EmailInsertSentInput, EmailListFilter, EmailListResponse,
    EmailMessageDetail, EmailMessageSummary,
};
pub use fiscal::{
    fiscal_actualizar_comprobante_compra, fiscal_actualizar_jurisdiccion,
    fiscal_actualizar_retencion, fiscal_auditar_comprobantes,
    fiscal_conciliar_retenciones_auto, fiscal_crear_comprobante_compra,
    fiscal_crear_retencion, fiscal_eliminar_comprobante_compra, fiscal_eliminar_retencion,
    fiscal_emitir_factura_asistida_preview, fiscal_estado_conciliacion_retenciones,
    fiscal_estado_monotributo, fiscal_get_arca_config, fiscal_get_cached_wsaa_token,
    fiscal_get_comprobante_compra, fiscal_get_comprobante_venta, fiscal_get_retencion,
    fiscal_importar_mis_retenciones, fiscal_importar_sircreb, fiscal_listar_alicuotas_iva,
    fiscal_listar_comprobantes_compra, fiscal_listar_comprobantes_venta,
    fiscal_listar_jurisdicciones, fiscal_listar_retenciones, fiscal_listar_topes_monotributo,
    fiscal_marcar_retenciones_aplicadas, fiscal_registrar_comprobante_venta_cae,
    fiscal_retenciones_resumen, fiscal_save_wsaa_token, fiscal_toggle_alicuota_iva,
    get_libro_iva_compras, get_libro_iva_preview, get_libro_iva_ventas, get_posicion_iva,
    get_prorrateo_iibb, get_sifere_export, get_vencimientos, tipo_comprobante_label,
    AlicuotaIvaRow, ArcaConfigCert, AuditoriaComprobantesReport, ComprobanteCompraInput, FiscalCompraListItem,
    ComprobantePreview, FiscalVentaListItem, ConciliacionRetencionesReport, EmisorPreview,
    EstadoMonotributoReport, FacturaAsistidaPreviewReport, ImportRetencionesReport,
    JurisdiccionRow, PosicionIvaResumen, ReceptorPreview, RetencionPendienteTipo,
    RetencionSufridaInput, RetencionSufridaRow, RetencionesResumenReport, SaltoNumeracion,
    TopeMonotributoRow, WsaaCachedToken,
};
pub use marketing::{
    creative_generar_brief_campana, creative_redactar_copys_instagram, mkt_analisis_clientes,
    mkt_campana_reactivacion_masiva, mkt_clientes_inactivos, mkt_redactar_mensaje_reactivacion,
    mkt_simulador_descuentos, AnalisisClientesReport, BriefCampanaReport, BriefCreativoDetalle,
    BriefEscenaCierre, BriefEscenaCuerpo, BriefEscenaHook, CampanaReactivacionMasivaReport,
    ClienteInactivoRow, ClienteLtvRow, ClienteReactivacionInfo, ClientesInactivosReport,
    CopyVariante, CopysInstagramReport, MensajeReactivacionReport, PropuestaReactivacionRow,
    SimuladorDescuentosReport,
};
pub use meta::{
    create_meta_publicacion, ensure_meta_schema, get_meta_ads_dashboard, get_meta_config,
    list_meta_publicaciones, mark_meta_publicacion_result, upsert_meta_campaign, upsert_meta_config,
    upsert_meta_insight_diario, vincular_campana_modelo, MetaAdsDashboardReport,
    MetaAdsInsightSerieRow, MetaCampanaDashboardRow, MetaConfigRow, MetaPublicacionRow,
};
pub use ml::{
    ml_aplicar_status_updates, ml_auto_archivar, ml_descartar_pending_item,
    ml_items_pendientes_vinculo, ml_last_sync_at_max, ml_publicaciones_y_precios,
    ml_close_claim_and_chat, ml_list_open_claims, ml_reclamos_y_preguntas, ml_responder_pregunta_local, ml_resumen_operacion,
    ml_simular_push_precios, ml_sync_claims, ml_sync_messages, ml_sync_questions, ml_vincular_pending_item, MlAutoArchivarReport,
    MlClaimInput, MlClaimRow, MlOperacionResumen, MlOrderArchiveInput, MlPendingItemRow,
    MlPendientesReport, MlPublicacionPrecioRow, MlPublicacionesPreciosReport, MlPushItemPreview,
    MlQuestionRow, MlReclamosPreguntasReport, MlSimularPushReport, MlStatusUpdateInput,
    MlSyncClaimsReport, MlSyncDetail, MlSyncStatusesReport,
};
pub use notificaciones::{
    notificaciones_generar_alertas, notificaciones_generar_alertas_fiscales,
    notificaciones_listar_alertas, GenerarAlertasFiscalesReport, GenerarAlertasReport,
    NotificacionItem, NotificacionesResumen,
};
pub use produccion::{
    prod_actualizar_categoria_precio, prod_actualizar_integraciones_flags,
    prod_actualizar_precios_masivo, prod_asignar_unidad_taller, prod_crear_costo_fijo,
    prod_crear_taller, prod_crear_tipo_cambio, prod_estado_talleres, prod_generar_remito_taller,
    prod_generar_remitos_diarios, RemitoDiarioCandidato, RemitosDiariosReport,
    prod_get_integraciones, prod_get_modelo_ficha, prod_insumos_criticos,
    prod_listar_categorias_precio, prod_listar_costos_fijos, prod_listar_remitos_taller,
    prod_listar_tipos_cambio, prod_pipeline_resumen, prod_proveedores_cuenta_corriente,
    prod_registrar_pago_proveedor, prod_toggle_costo_fijo, CostoFijoRow, EstadoTalleresReport,
    InsumoCriticoRow, InsumosCriticosReport, IntegracionesConfigView, ModeloFichaDetail,
    PipelineEstadoCount, PipelineResumenReport, PrecioCategoriaRow, ProveedorCuentaCorrienteRow,
    ProveedoresCuentaCorrienteReport, RemitoTallerRow, TallerEstadoRow, TipoCambioRow,
};
pub use stock::{
    stock_alertas_quiebre, stock_audit, stock_crear_lote_unidades, stock_listar_unidades,
    stock_reconciliar_apply, stock_resumen, stock_valorizado, AlertaQuiebreRow,
    AlertasQuiebreReport, AuditCategory, ReconciliarApplyReport, StockAuditReport,
    StockEstadoRow, StockValorizadoReport, UnidadInventarioRow, ValorBucket,
};
pub use ventas::{
    logistica_panel_envios, logistica_pendientes_correo_tracking, ventas_comparar_periodos,
    ventas_crear_cliente, ventas_crear_movimiento_envio, ventas_crear_pedido_multi_item,
    ventas_dashboard_data, ventas_devoluciones_cambios, ventas_ejecutar_devolucion_o_cambio,
    ventas_evolucion_temporal,
    ventas_get_pedido_detalle, ventas_listar_clientes, ventas_listar_devoluciones_items,
    ventas_listar_movimientos_envio, ventas_listar_pedidos_paginado, ventas_metricas_periodo,
    ventas_por_canal, ventas_remitos_mayoristas, ventas_seguimiento_pedidos, ventas_top_productos,
    CanalVentasRow, ClienteMayoristaRow, CompararPeriodosReport, CorreoPendingMov,
    CrearPedidoMultiItemInput, DevolucionCambioItemRow, DevolucionesCambiosReport,
    EvolucionMensualRow, IdNombreRow, LogisticaEstadoCount, LogisticaPanelReport,
    MovimientoEnvioRow, NuevoPedidoItemInput, PedidoDetalleFull, PedidoDetalleHeader,
    VentasDashboardCanal, VentasDashboardData, VentasDashboardMes, VentasDashboardPedido,
    VentasDashboardResumenProc,
    PedidoDetalleItemRow, PedidoListRow, PedidoPagoRow, PedidoSeguimientoRow, PedidosListPage,
    RangoStats, RemitoMayoristaRow, RemitosMayoristasReport, SeguimientoPedidosReport,
    SyncCorreoDryRunReport, TopProductoRow, TramoTarifaRow, UnidadStockOption,
    VentasMetricasPeriodo,
};

pub async fn connect(database_url: &str) -> Result<MySqlPool> {
    let pool = MySqlPoolOptions::new()
        .max_connections(5)
        .connect(database_url)
        .await?;
    Ok(pool)
}

#[derive(Debug, Serialize)]
pub struct DbPingStats {
    pub modelos: i64,
    pub unidades_activas: i64,
    pub pedidos: i64,
    pub comprobantes_venta: i64,
}

pub async fn db_ping(pool: &MySqlPool) -> Result<DbPingStats> {
    let modelos: i64 =
        sqlx::query_scalar("SELECT COUNT(*) FROM produccion_modelo WHERE is_deleted = 0")
            .fetch_one(pool)
            .await?;
    let unidades_activas: i64 =
        sqlx::query_scalar("SELECT COUNT(*) FROM produccion_unidadfisica WHERE is_deleted = 0")
            .fetch_one(pool)
            .await?;
    let pedidos: i64 =
        sqlx::query_scalar("SELECT COUNT(*) FROM ventas_pedido WHERE is_deleted = 0")
            .fetch_one(pool)
            .await?;
    let comprobantes_venta: i64 =
        sqlx::query_scalar("SELECT COUNT(*) FROM fiscal_comprobanteventa")
            .fetch_one(pool)
            .await?;

    Ok(DbPingStats {
        modelos,
        unidades_activas,
        pedidos,
        comprobantes_venta,
    })
}

#[derive(Debug, Serialize)]
pub struct CopilotResumenGeneral {
    pub periodo: String,
    pub ventas: VentasMetricasPeriodo,
    pub posicion_iva: PosicionIvaResumen,
    pub estado_resultados: EstadoResultadosReport,
    pub stock_resumen: Vec<StockEstadoRow>,
}

pub async fn copilot_resumen_general(
    pool: &MySqlPool,
    periodo: &str,
) -> Result<CopilotResumenGeneral> {
    let (ventas, posicion_iva, estado_resultados, stock_resumen) = tokio::try_join!(
        ventas_metricas_periodo(pool, periodo),
        get_posicion_iva(pool, periodo),
        costos_estado_resultados(pool, periodo),
        stock_resumen(pool),
    )?;

    Ok(CopilotResumenGeneral {
        periodo: periodo.to_string(),
        ventas,
        posicion_iva,
        estado_resultados,
        stock_resumen,
    })
}

pub async fn get_prontera_credentials(pool: &MySqlPool) -> Result<(String, String, String)> {
    use sqlx::Row;
    let row = sqlx::query(
        "SELECT woo_push_url, woo_push_api_key, woo_push_api_secret \
         FROM produccion_configuracionintegraciones LIMIT 1",
    )
    .fetch_optional(pool)
    .await?;

    Ok(match row {
        Some(r) => (
            r.get::<Option<String>, _>("woo_push_url").unwrap_or_default(),
            r.get::<Option<String>, _>("woo_push_api_key").unwrap_or_default(),
            r.get::<Option<String>, _>("woo_push_api_secret").unwrap_or_default(),
        ),
        None => (String::new(), String::new(), String::new()),
    })
}

pub async fn get_ml_pull_credentials(pool: &MySqlPool) -> Result<(String, String, String)> {
    use sqlx::Row;
    let row = sqlx::query(
        "SELECT ml_pull_url, ml_pull_api_key, ml_pull_api_secret \
         FROM produccion_configuracionintegraciones LIMIT 1",
    )
    .fetch_optional(pool)
    .await?;

    Ok(match row {
        Some(r) => (
            r.get::<Option<String>, _>("ml_pull_url").unwrap_or_default(),
            r.get::<Option<String>, _>("ml_pull_api_key").unwrap_or_default(),
            r.get::<Option<String>, _>("ml_pull_api_secret").unwrap_or_default(),
        ),
        None => (String::new(), String::new(), String::new()),
    })
}

pub async fn get_woo_credentials(pool: &MySqlPool) -> Result<(String, String, String)> {
    use sqlx::Row;
    let row = sqlx::query(
        "SELECT woo_base_url, woo_consumer_key, woo_consumer_secret \
         FROM produccion_configuracionintegraciones LIMIT 1",
    )
    .fetch_optional(pool)
    .await?;

    Ok(match row {
        Some(r) => (
            r.get::<Option<String>, _>("woo_base_url").unwrap_or_default(),
            r.get::<Option<String>, _>("woo_consumer_key").unwrap_or_default(),
            r.get::<Option<String>, _>("woo_consumer_secret").unwrap_or_default(),
        ),
        None => (String::new(), String::new(), String::new()),
    })
}

pub async fn ensure_system_prefs_schema(pool: &MySqlPool) -> Result<()> {
    sqlx::query(
        "ALTER TABLE produccion_configuracionsistema \
         ADD COLUMN IF NOT EXISTS home_default_url VARCHAR(120) NOT NULL DEFAULT '/ventas'",
    )
    .execute(pool)
    .await?;
    sqlx::query(
        "ALTER TABLE produccion_configuracionsistema \
         ADD COLUMN IF NOT EXISTS chat_bubbles_desktop TINYINT(1) NOT NULL DEFAULT 0",
    )
    .execute(pool)
    .await?;
    sqlx::query(
        "ALTER TABLE produccion_configuracionsistema \
         ADD COLUMN IF NOT EXISTS chat_bubbles_mobile TINYINT(1) NOT NULL DEFAULT 0",
    )
    .execute(pool)
    .await?;
    sqlx::query(
        "ALTER TABLE produccion_configuracionsistema \
         ADD COLUMN IF NOT EXISTS fab_nueva_venta_mobile TINYINT(1) NOT NULL DEFAULT 1",
    )
    .execute(pool)
    .await?;
    sqlx::query(
        "ALTER TABLE produccion_configuracionsistema \
         ADD COLUMN IF NOT EXISTS chat_prioritize_ml TINYINT(1) NOT NULL DEFAULT 1",
    )
    .execute(pool)
    .await?;
    Ok(())
}

pub async fn get_chat_prioritize_ml(pool: &MySqlPool) -> Result<bool> {
    let val: Option<i8> = sqlx::query_scalar(
        "SELECT COALESCE(chat_prioritize_ml, 1) FROM produccion_configuracionsistema LIMIT 1",
    )
    .fetch_optional(pool)
    .await
    .unwrap_or(None);
    Ok(val.unwrap_or(1) != 0)
}

pub async fn set_chat_prioritize_ml(pool: &MySqlPool, enabled: bool) -> Result<bool> {
    sqlx::query("UPDATE produccion_configuracionsistema SET chat_prioritize_ml = ?")
        .bind(if enabled { 1i8 } else { 0i8 })
        .execute(pool)
        .await?;
    Ok(enabled)
}

#[derive(Debug, Clone, Copy, Serialize)]
pub struct UiFloatingPrefs {
    pub chat_bubbles_desktop: bool,
    pub chat_bubbles_mobile: bool,
    pub fab_nueva_venta_mobile: bool,
}

impl Default for UiFloatingPrefs {
    fn default() -> Self {
        Self {
            chat_bubbles_desktop: false,
            chat_bubbles_mobile: false,
            fab_nueva_venta_mobile: true,
        }
    }
}

pub async fn get_ui_floating_prefs(pool: &MySqlPool) -> Result<UiFloatingPrefs> {
    use sqlx::Row;
    let row = sqlx::query(
        "SELECT COALESCE(chat_bubbles_desktop, 0) AS cbd, \
                COALESCE(chat_bubbles_mobile, 0) AS cbm, \
                COALESCE(fab_nueva_venta_mobile, 1) AS fnvm \
         FROM produccion_configuracionsistema LIMIT 1",
    )
    .fetch_optional(pool)
    .await
    .unwrap_or(None);

    Ok(match row {
        Some(r) => UiFloatingPrefs {
            chat_bubbles_desktop: r.get::<i8, _>("cbd") != 0,
            chat_bubbles_mobile: r.get::<i8, _>("cbm") != 0,
            fab_nueva_venta_mobile: r.get::<i8, _>("fnvm") != 0,
        },
        None => UiFloatingPrefs::default(),
    })
}

pub async fn set_ui_floating_prefs(
    pool: &MySqlPool,
    chat_bubbles_desktop: bool,
    chat_bubbles_mobile: bool,
    fab_nueva_venta_mobile: bool,
) -> Result<UiFloatingPrefs> {
    let any_chat = chat_bubbles_desktop || chat_bubbles_mobile;
    let _ = chat_set_bubbles_enabled(pool, any_chat).await;
    sqlx::query(
        "UPDATE produccion_configuracionsistema \
         SET chat_bubbles_desktop = ?, chat_bubbles_mobile = ?, fab_nueva_venta_mobile = ?",
    )
    .bind(if chat_bubbles_desktop { 1i8 } else { 0i8 })
    .bind(if chat_bubbles_mobile { 1i8 } else { 0i8 })
    .bind(if fab_nueva_venta_mobile { 1i8 } else { 0i8 })
    .execute(pool)
    .await?;
    Ok(UiFloatingPrefs {
        chat_bubbles_desktop,
        chat_bubbles_mobile,
        fab_nueva_venta_mobile,
    })
}

pub fn sanitize_home_url(raw: &str) -> String {
    let s = raw.trim();
    const ALLOWED: &[&str] = &[
        "/ventas",
        "/pedidos",
        "/talleres",
        "/chat",
        "/insumos",
        "/modelos",
        "/produccion/pipeline",
        "/meta",
        "/fiscal",
        "/ventas/reportes",
        "/competencia",
    ];
    if ALLOWED.contains(&s) {
        s.to_string()
    } else {
        "/ventas".to_string()
    }
}

pub async fn get_home_default_url(pool: &MySqlPool) -> Result<String> {
    let val: Option<String> = sqlx::query_scalar(
        "SELECT COALESCE(home_default_url, '/ventas') FROM produccion_configuracionsistema LIMIT 1",
    )
    .fetch_optional(pool)
    .await
    .unwrap_or(None);
    Ok(sanitize_home_url(val.as_deref().unwrap_or("/ventas")))
}

pub async fn set_home_default_url(pool: &MySqlPool, url: &str) -> Result<String> {
    let clean = sanitize_home_url(url);
    sqlx::query("UPDATE produccion_configuracionsistema SET home_default_url = ?")
        .bind(&clean)
        .execute(pool)
        .await?;
    Ok(clean)
}
