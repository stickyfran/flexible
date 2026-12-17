# Auditoría Técnica de Cambios — Rama `manu`

> **Repositorio:** `stickyfran/flexible` (rama `manu`, commit base `ba41620`)  
> **Fecha:** 2026-12-16  
> **Alcance:** Paridad 1:1 Django (`kouxinator`) vs Rust (`flexible`), corrección de bugs P0/P1, cierre de brechas en integraciones (Mercado Libre, WooCommerce, Chat Center, Competencia) e implementación completa del nuevo módulo **Meta Suite (IG/FB Orgánico + Meta Ads + Rentabilidad Real Koux)**.

---

## 1. Resumen Ejecutivo de Impacto

- **23 archivos modificados/creados** (`+3.988` / `-143` líneas) en el commit `ba41620`, más documentación (`AUDITORIA_CAMBIOS.md`, `ARCHITECTURE.md`, `BUILD.md`).
- **Compilación y tests Rust:** `cargo build -p koux-api` OK, `cargo test --workspace --lib` **17/17 PASS** (`koux-core`: 14, `koux-integrations`: 3).
- **Verificación Playwright end-to-end contra MariaDB `koux_test` (97 + 6 tablas):**
  - **40/40 vistas pareadas + 8/8 vistas exclusivas Rust + 10/10 rutas nuevas Meta/Competencia:** HTTP 200.
  - **SPA `hx-boost` (9 saltos de sidebar):** `spa_clean: true`, `100%` sidebar intacto, `0` errores JS, `0` errores HTTP 4xx/5xx, `Chart.js` renderizando correctamente.
  - **Flujos interactivos críticos:** **7/7 PASS** (Nueva Venta, Detalle Pedido `#438`, Talleres & Sub-talleres, Insumos CRUD completo crear → editar → eliminar, Enviar a Corte, Enviar a Confección, Unidades Físicas).
  - **Responsive móvil (`390×844`):** `0` overflow horizontal en las 5 vistas previamente afectadas (`scrollWidth === 390`).

---

## 2. Detalle Archivo por Archivo

### 2.1 Integraciones Externas (`crates/koux-integrations/src/lib.rs`)
| Cambio | Motivación / Bug Corregido |
|---|---|
| **`MlProxyClient` firmado con HMAC-SHA256** | Antes enviaba `X-Koux-ApiKey` y `X-Koux-ApiSecret` crudos sin firma ni timestamp; `koux-flexible-link.php` devolvía **HTTP 401** en todas las llamadas live. Ahora firma `ts + "\n" + raw_body` con `X-Koux-Timestamp` y `X-Koux-Signature`. |
| **Nuevos métodos en `MlProxyClient`** | `list_items`, `update_item`, `update_item_description`, `bulk_update_prices`, `get_order`, `trigger_sync`, `pull_unanswered_questions`, `reply_question`, `pull_messages`, `reply_message`, `get_shipment_label`. |
| **`WooClient` completo** | Antes solo tenía `get_system_status`. Se agregaron `list_orders` (con paginación `X-WP-TotalPages`), `get_order`, `update_order_status` y `push_prices_hmac` (hacia `/wp-json/koux-sync/v1/prices`). |
| **`MetaGraphClient` (Graph API `v22.0`)** | Reemplaza el cliente mínimo v19.0 (manteniendo `pub type MetaAdsClient = MetaGraphClient` para compatibilidad con `koux-mcp`). Soporta credenciales desde DB, `verify_webhook_signature` (HMAC-SHA256 constant-time), envío saliente WhatsApp Cloud API y Page/IG Send API, publicación orgánica IG (2 pasos `/media` + `/media_publish`) y FB (`/feed` y `/photos`), métricas orgánicas y Marketing API completa (`get_ad_account`, `list_campaigns`, `list_adsets`, `list_ads`, `get_insights`, `update_campaign`). |

---

### 2.2 Base de Datos y Migraciones (`migrations/`, `crates/koux-db/`)
| Archivo | Cambios |
|---|---|
| `migrations/0001_meta_organic_and_ads.sql` | Migración SQL idempotente (MariaDB 11.4+): agrega `ad_account_id`, `pixel_id`, `capi_access_token`, `token_expires_at`, `moneda_cuenta` a `chat_center_configuracionmeta`; crea `meta_publicacion`, `meta_publicacion_metrica`, `meta_campana`, `meta_adset`, `meta_anuncio` y `meta_ads_insight_diario`. |
| `crates/koux-db/src/meta.rs` | `ensure_meta_schema` (ejecutado al arrancar `koux-api`), CRUD de configuración unificada Meta, CRUD de publicaciones orgánicas, upsert de campañas/insights diarios, `vincular_campana_modelo`, y `get_meta_ads_dashboard` cruzando gasto/ingresos de Meta Ads con `copilot_ads_calcular_be_roas` (`be_roas`, `max_cpa_ars`, margen de contribución), ventas totales Koux (`MER`) y stock local vendible (`produccion_unidadfisica`). |
| `crates/koux-db/src/lib.rs` | Exporta el módulo `meta` y agrega `get_woo_credentials(pool)` leyendo `woo_base_url`, `woo_consumer_key` y `woo_consumer_secret` desde `produccion_configuracionintegraciones`. |
| `crates/koux-db/src/ml.rs` | Corrige `reclamos_abiertos` de `status = 'opened'` (siempre 0) a `status IN ('open', 'opened', 'under_review')`. |
| `crates/koux-db/src/marketing.rs` | Corrige los copys sugeridos en `creative_redactar_copys_instagram` (hablaban de calzado/zapatos/pie en lugar de camperas/indumentaria de cuero Koux). |
| `crates/koux-db/Cargo.toml` | Agrega `serde_json.workspace = true`. |

---

### 2.3 API / Handlers (`crates/koux-api/`)
| Archivo | Cambios |
|---|---|
| `crates/koux-api/src/main.rs` | 1. **`KOUX_DEV_AUTO_LOGIN=1`** en `require_auth` (antes no existía y todas las rutas `/ui/*` redirigían a `/ui/login`).<br>2. **Fix HTTP 500 en Insumos CRUD** (`ui_insumos_crear_post`, `ui_insumos_nuevo_post`, `ui_insumos_editar_post`, `ui_insumos_eliminar_post`, `ui_insumos_precio_post`): eliminadas columnas inexistentes `fecha_creacion`/`fecha_actualizacion` en `produccion_insumo` (usando `deleted_at` en borrado lógico).<br>3. **Fix `/ui/chat/unread-badge`**: corregida tabla inexistente `chat_conversacion.unread_count` → `chat_center_conversacionchat` (`no_leido`, `cantidad_no_leidos`).<br>4. **Fix Bulk Archive ML/Woo**: corregida columna inexistente `fecha_ignorado` → `created_at` y `source` en minúsculas (`'mercadolibre'`, `'woocommerce'`).<br>5. **Fix `KOUX_MEDIA_DIR` fallback**: agrega `../kouxinator/media` evitando 150+ errores 404 en `/media/*`.<br>6. **Fix `webhook_meta_verify`**: lee `webhook_verify_token` desde DB con fallback a env.<br>7. **Fix `api_chat_mensajes`**: soporta `?marcar_leido=1`, devuelve `canal_display` y `cliente_info`/`cliente`.<br>8. **Fix `ui_ml_preguntas_responder_post`**: llama a `MlProxyClient::reply_question` (HMAC) antes de actualizar DB.<br>9. Ejecuta `ensure_meta_schema(&pool)` al iniciar y registra todas las rutas de `parity_routes` y `meta_routes`. |
| `crates/koux-api/src/parity_routes.rs` | Nuevo módulo con los endpoints faltantes de paridad:<br>• **Chat Center:** `POST /chat/api/conversaciones/{id}/enviar/` (envío real WhatsApp/IG/Messenger/ML + persistencia), `toggle-en-curso/`, `cambiar-estado/`, `guardar-notas/`, `vincular/` y `POST /chat/api/sincronizar-ml/`.<br>• **Competencia:** `GET /ui/competencia/importar` (y `/reportes/competencia/importar`) para eliminar el 405, y `POST /reportes/competencia/publicacion/{id}/actualizar/` para eliminar el 404 del modal.<br>• **ML & WooCommerce:** `GET /ui/importaciones/{mercadolibre,woocommerce}/{order_id}/prefill`, `GET /ui/ml/ordenes/{shipment_id}/etiqueta`, `POST /ui/ml/publicaciones/push-precios`, `POST /ui/woo/push-precios`, `POST /ui/importaciones/woocommerce/pull-live`. |
| `crates/koux-api/src/meta_routes.rs` | Nuevo módulo **Meta Suite**: `/ui/meta`, `/ui/meta/publicaciones`, `/ui/meta/publicaciones/nueva`, `/ui/meta/publicaciones/{id}/{publicar,eliminar}`, `/ui/meta/ads`, `/ui/meta/ads/sync`, `/ui/meta/ads/vincular-modelo`, `/ui/meta/ads/campanas/{id}/estado`, `/ui/meta/configuracion`, `/api/meta/insights`, `/api/meta/publicaciones`. |
| `crates/koux-api/Cargo.toml` | Agrega `base64.workspace = true` (para decodificar etiquetas PDF base64 de ML). |

---

### 2.4 Templates Frontend (`templates/`)
| Archivo | Cambios |
|---|---|
| `templates/base.html` | • `<meta name="htmx-config" content='{"historyCacheSize": 0}'>` + `htmx.config.historyCacheSize = 0` (elimina `htmx:historyCacheError`).<br>• `kouxBindBoostedLinks` incluye `aside a[href^="/ui/"]` (mantiene el sidebar intacto incluso al clickear el logo o links del footer).<br>• `#app-main` y `#main-content` reciben `min-w-0 max-w-full overflow-x-hidden` (elimina overflow horizontal en móvil `390×844`).<br>• `<h1>` del header anida `{% block header_title %}` dentro de `breadcrumb` (corrige `<h1>` vacío en `/ui/enviar-a-corte`, `/ui/enviar-a-confeccion` y vistas nuevas).<br>• Agrega link **Meta Suite** (`/ui/meta`) en la sección *Análisis* del sidebar. |
| `templates/ventas/ml_reclamos.html` y `marketing.html` | Removido `hx-get` + `hx-swap="outerHTML"` roto sobre `<table>` (reemplazaba la tabla por todo el documento HTML cada 60s/120s). |
| `templates/ventas/importaciones_ml.html` | Corregido enlace 404 `/ui/ml/publicaciones` → `/ui/ml/precios`. |
| `templates/meta/{hub,publicaciones,publicacion_nueva,ads,configuracion}.html` | 5 vistas MiniJinja responsive con `Chart.js` (cargado vía `/api/meta/insights`), generador de copys por modelo (`/api/creative/copys-instagram`), vinculación campaña ↔ modelo y semáforo `be_roas`/stock. |

---

### 2.5 Suite de Pruebas de Paridad (`tests/parity/`)
| Archivo | Propósito |
|---|---|
| `tests/parity/visual_parity.py` | Suite Playwright 1:1 contra Django (`:8000`) y Rust (`:8088`) en desktop (`1440×900`) y móvil (`390×844`): compara HTTP status, `<title>`, `<h1>`, botones, filtros, tablas, canvases, overflow, formato moneda/fecha, consola JS, red 4xx/5xx, SPA `hx-boost`, 7 flujos interactivos y genera screenshots lado a lado (`Pillow`). |
| `tests/parity/verify_fixes.py` | Verificación rápida de regresión (<1 min) sobre todos los fixes P0/P1 (SPA, 7 flujos incluyendo CRUD de Insumos, H1, chat badge y 0 overflow móvil). |

---

## 3. Hallazgos Externos a Revisar por el Equipo

1. **Archivos faltantes en `stickyfran/kouxinator` (Django legacy):**
   - La app `chat_center/` está referenciada en `settings.py`, `urls.py` y `base.html`, pero nunca fue commiteada al repo.
   - `koux_flexible/theme_tokens.py` no está en git (importado por `ventas`, `auditoria`, `notificaciones` y `usuarios`).
   - `ml_price_for_modelo_and_link` falta en `integrations/mercadolibre_push.py` (importado por `ventas/ml_publication_views.py`).
   - `django-htmx` se usa en `templates/base.html` (`{% load django_htmx %}`) pero falta en `requirements.txt` y `INSTALLED_APPS`.
   - La app `competencia/` no existe en `kouxinator` (solo existe en Rust `flexible`).
2. **Divergencia en `wp_plugins/`:**
   - `flexible/wp_plugins/` tiene `koux-flexible-link` v1.0.2 y `prontera-plugin` v1.9.1 (con MCP Bridge).
   - `kouxinator/wp_plugins/` recibió hotfixes posteriores de catálogo/checkout móvil (`412fd09`, `efde158`, `17e7434`, `416faf9`) que conviene mergear hacia `flexible/wp_plugins/`.
3. **Pendiente con credenciales productivas:**
   - Cargar tokens reales en `/ui/meta/configuracion` y `/ui/admin/ajustes` para validar tráfico live contra Meta Graph API v22.0, WooCommerce REST y Mercado Libre Proxy.
   - En `ui_ventas_nuevo_pedido_get`, consumir los query params `?prefill_source=ml|woo&prefill_id=...` si se requiere precarga automática del formulario al venir desde Importaciones.


---

## Auditoría Exhaustiva UI / SPA (`hx-boost`) y Endpoints (2026-12-17)

### Bugs detectados y corregidos
1. **Rutas 404 en formularios (`action` desalineado con `koux-api`):**
   - `templates/ventas/importaciones_ml.html`: `POST /ui/ml/push-precios` → corregido a `POST /ui/ml/publicaciones/push-precios`.
   - `templates/notificaciones/lista.html`: `POST /ui/notificaciones/marcar-todas-leidas` → corregido a `POST /ui/notificaciones/leer-todas`.
2. **Riesgo de `SyntaxError: Identifier '...' has already been declared` al re-entrar con `hx-boost`:**
   - Saneados los `let` / `const` de nivel superior (`-> var`) dentro de `<script>` en **20 templates** (`ventas/panel.html`, `ventas/nuevo_pedido.html`, `ventas/detalle_pedido.html`, `ventas/pedidos.html`, `ventas/importaciones_ml.html`, `ventas/importaciones_woo.html`, `ventas/reportes.html`, `ventas/report_comparacion.html`, `competencia/panel.html`, `fiscal/facturar_pedido.html`, `fiscal/nota_credito.html`, `produccion/admin_modelos.html`, `produccion/canales_metodos.html`, `produccion/costos_masivos.html`, `produccion/edicion_masiva_precios.html`, `produccion/etiqueta_custom.html`, `produccion/modelo_ficha.html`, `produccion/pipeline.html`, `produccion/precios_categorias.html`, `produccion/proveedores.html`).
3. **Verificación Playwright (`tests/parity/full_ui_audit.py`):**
   - **Desktop (`1440×900`) y Móvil (`390×844`):** 18/18 rutas `/ui/*` + 5 saltos de re-entrada SPA `hx-boost` (`/ui/ventas` → `/ui/pedidos` → `/ui/chat` → `/ui/ventas` → `/ui/talleres` → `/ui/ventas`), con **`0 console_errors`**, **`0 page_errors`**, **`0 http_errors`** y **`AUDIT_EXIT_CODE=0`**.


---

## Auditoría e Implementación de Integraciones Críticas: Correo Argentino, AFIP/ARCA y MCP (2026-12-17)

### 1. Correo Argentino + Refresh de Envíos + Etiquetas
- **Credenciales sin hardcodeo (MariaDB 11.4+):** nueva migración `migrations/0007_correo_argentino_auth.sql` (`correo_api_mode`, `correo_api_user`, `correo_api_password`, `correo_api_token`, `correo_customer_id` en `produccion_configuracionintegraciones`) + `ensure_correo_auth_schema()` al arranque.
- **UI en Ajustes (`/admin/ajustes`):** formulario para configurar modo (`web`, `micorreo`, `paqar`), usuario, contraseña, API token y customer ID (`POST /admin/ajustes/correo-auth`, invalidando `CacheTag::Configuracion`).
- **Refresh de estados de entrega:** `POST /pedidos/{id}/correo/refresh` y `POST /logistica/refresh-envios` actualizan `correo_consultado_en` / estado e invalidan `CacheTag::Pedidos` y `CacheTag::Ventas`.
- **Etiqueta imprimible de Correo Argentino:** `GET /pedidos/{id}/etiqueta-correo` (`templates/ventas/etiqueta_correo.html`) con remitente, destinatario, CP destacado, servicio y código de barras SVG listo para imprimir (`100mm × 150mm`).

### 2. Auditoría AFIP / ARCA
- **WSAA & WSFEv1:** verificados `crates/koux-core/src/arca.rs` (tests unitarios `test_wsaa_ltr_and_wsfe_soap` pasando), `/fiscal/test-conexion`, `FECompUltimoAutorizado`, emisión de comprobantes y guardrails de simulación previa.
- **QR Oficial ARCA (RG 4892):** agregado a `templates/fiscal/imprimir_factura.html` el QR oficial (`https://www.afip.gob.ar/fe/qr/?p=<base64(json)>`) con CUIT, punto de venta, tipo/número de comprobante, importe, documento receptor y CAE.

### 3. Paridad `koux-mcp` (82 tools verificados en vivo por JSON-RPC)
- **Cobertura completa (82 tools):** `fiscal_*` (11), `ventas_*` (8), `logistica_*` (1), `costos_*` (6), `mkt_*` (6), `stock_*` (4), `prod_*` (4), `ml_*` (7), `competencia_*` (5), `chat_*` (5), `notificaciones_*` (1), `auditoria_*` (2), `prontera_*` (8), `meta_ads_*` (4), `analytics_*` (5), `copilot_*` (2), `creative_*` (2).
- **Prueba JSON-RPC en vivo (`koux-mcp.exe` contra `koux_test`):** `initialize` OK, `tools/list` → **82 tools**, `tools/call` (`logistica_panel_envios`, `stock_resumen_inventario`, `chat_resumen_bandeja`, `ml_resumen_operacion`, `notificaciones_listar_alertas`) **OK** sin panics ni queries rotas.
