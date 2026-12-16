# Koux Flexible — Arquitectura del Sistema (Rust + Ferron + WordPress)

> **Nota de migración y deprecación:**  
> El código Python/Django de `stickyfran/kouxinator` se considera **legacy / referencia de migración**. El núcleo productivo de Koux Flexible vive en **Rust** en este repositorio (`stickyfran/flexible`), junto a los plugins PHP de WordPress (`wp_plugins/`).

---

## 1. Arquitectura en Producción (Oracle Cloud)

El servidor corre bajo patrón *Strangler Fig* con **Ferron 2.8.1** (reverse proxy en Rust) al frente y **koux-api** (Axum + MiniJinja + SQLx) atendiendo la UI, API y webhooks, manteniendo Django únicamente como fallback temporal en rutas aún no migradas:

```mermaid
flowchart TB
    NET["Internet (HTTPS :443)"] --> FERRON["Ferron 2.8.1 (Reverse Proxy Rust + TLS Let's Encrypt)"]
    FERRON -->|"/static/* , /media/*"| FILES["Archivos estáticos y media locales"]
    FERRON -->|"/ui/* , /api/* , /chat/* , /webhooks/meta"| API["koux-api (Rust / Axum + MiniJinja :8088)"]
    FERRON -->|"/* (fallback legacy)"| DJANGO["Django / Gunicorn (:8000)"]

    API --> DB[("MariaDB 11.4+ (esquema compartido + tablas meta_*)")]
    DJANGO --> DB

    API --> WP["WordPress / WooCommerce (koux.com.ar)"]
    API --> META["Meta Graph & Marketing API (v22.0)"]
    API --> ARCA["ARCA / AFIP (WSAA + WSFEv1 SOAP)"]

    WP --- PRONTERA["wp_plugins/prontera-plugin (Tienda SPA + MCP Bridge)"]
    WP --- LINK["wp_plugins/koux-flexible-link (ML OAuth/Proxy + Price Sync)"]
```

### Servicios Systemd y Despliegue (`deploy/`)
- **`deploy/ferron.kdl` & `ferron.service`:** Reverse proxy TLS + ruteo a `127.0.0.1:8088` y estáticos.
- **`deploy/koux-api.service`:** Servidor principal `koux-api` (lee `.env.prod`, excluido de git).
- **Timers / Workers (`deploy/*.service`, `*.timer`):** `koux-alertas`, `koux-backup`, `koux-sync-correo`, `koux-sync-ml`.
- **`deploy/deploy_oracle.sh`:** Provisioning y deploy sin secretos hardcodeados.

---

## 2. Estructura del Workspace Rust (`Cargo.toml`)

El workspace (`edition = "2024"`, `resolver = "2"`) se divide en 6 crates desacoplados:

| Crate | Responsabilidad |
|---|---|
| **`crates/koux-core`** | Lógica de dominio pura sin I/O: autenticación PBKDF2-SHA256 compatible con Django y tokens HMAC (`auth`), clasificación de competencia (`competencia`), cálculos fiscales ARCA/SIFERE/Libro IVA/vencimientos (`fiscal`, `arca`, `libro_iva`, `vencimientos`), importadores CSV (`importers`), márgenes y precio objetivo (`pricing`), y renderizado Typst de PDFs (`pdf`). |
| **`crates/koux-db`** | Capa de acceso a MariaDB vía `sqlx` (`tls-rustls`, `mysql`, `rust_decimal`, `chrono`). Módulos: `auditoria`, `auth`, `chat`, `competencia`, `costos` (incluye `copilot_ads_calcular_be_roas`), `fiscal`, `marketing`, `meta` (esquema orgánico IG/FB + Meta Ads + cruce BE-ROAS/stock), `ml`, `notificaciones`, `produccion`, `stock`, `ventas`. |
| **`crates/koux-integrations`** | Clientes HTTP externos (`reqwest` + `rustls`, sin dependencia de OpenSSL del sistema):<br>• `MlProxyClient` (HMAC-SHA256 hacia `koux-flexible-link` en WordPress)<br>• `WooClient` (REST `/wp-json/wc/v3/*` + Price Push HMAC `/wp-json/koux-sync/v1/prices`)<br>• `PronteraClient` (HMAC-SHA256 hacia `/wp-json/prontera-mcp/v1/*`)<br>• `MetaGraphClient` / `MetaAdsClient` (Graph API `v22.0`: WhatsApp, IG/Messenger Send, Orgánico IG/FB, Marketing API Ads & Insights, verificación `X-Hub-Signature-256`)<br>• `ArcaClient` (WSAA / WSFEv1 SOAP). |
| **`crates/koux-api`** | Servidor web Axum (`0.8`) + MiniJinja (`2`) + `tower-http` (`ServeDir`). Organizado en `main.rs` (core UI/API + middlewares de auth/CSRF/permisos), `parity_routes.rs` (Chat Center API, Competencia import/snapshot, ML/Woo prefill/etiqueta/push) y `meta_routes.rs` (Meta Suite UI & API). |
| **`crates/koux-cli`** | CLI operativa para tareas batch, cron/systemd timers (`sync-statuses`, `sync-claims`, `auto-archivar`, `pull-orders`, `competencia import-json`, `stock reconciliar`, etc.). |
| **`crates/koux-mcp`** | Servidor MCP (Model Context Protocol) que expone herramientas de Koux, Prontera (14 tools) y Meta Ads a agentes de IA. |

---

## 3. Frontend SPA y Convenciones de UI (`templates/`)

- **Motor de plantillas:** MiniJinja con `path_loader` y filtro personalizado `|pesos` (formato argentino `1.234,56`).
- **Navegación fluida SPA (`templates/base.html`):**
  - Usa `<body hx-boost="true">` + `htmx.min.js` con `historyCacheSize = 0` (evita `htmx:historyCacheError` en `sessionStorage`).
  - `kouxBindBoostedLinks()` aplica `hx-target="#app-main" hx-select="#app-main" hx-swap="outerHTML"` sobre todos los enlaces internos `/ui/` del sidebar (`aside`), bottom-nav y contenido, manteniendo el sidebar montado sin parpadeos.
  - `window.kouxReady(fn)` inicializa scripts por vista (`Chart.js`, `PrecioFormatter`, formularios y modales) tanto en carga inicial como tras swaps HTMX.
- **Responsive:** Layout flex con `min-w-0 max-w-full overflow-x-hidden` en `#app-main` y `#main-content`, sidebar colapsable en desktop (`1440×900`) y barra inferior de 5 accesos en móvil (`390×844`).

---

## 4. Seguridad, Autenticación y Contratos de Firma

1. **Sesiones de usuario (`require_auth`):**
   - Verifica `Authorization: Bearer <token>` o cookie `koux_session` firmada con HMAC-SHA256 (`KOUX_AUTH_SECRET`).
   - En desarrollo local, `KOUX_DEV_AUTO_LOGIN=1` inyecta automáticamente la sesión del primer superusuario activo de `auth_user` (desactivado por defecto en producción).
   - Permisos granulares vía `require_perm_mw` consultando tablas estándar de Django (`auth_user`, `auth_permission`, `usuarios_*`).
2. **Protección CSRF (`csrf_protect`):**
   - Valida `Origin` permitido y header `X-CSRFToken` contra cookie `koux_csrf` (inyectado automáticamente por HTMX en `htmx:configRequest`), permitiendo `Bearer` y formularios `same-origin`.
3. **Firma HMAC WordPress ↔ Rust (`sign_prontera_payload`):**
   - Usada por `PronteraClient`, `MlProxyClient` y `WooClient::push_prices_hmac`.
   - Firma: `hex(HMAC_SHA256(api_secret, "{unix_timestamp}\n{raw_body}"))` enviada en headers `X-Koux-ApiKey`, `X-Koux-Timestamp`, `X-Koux-Signature`.
4. **Webhooks Meta (`/webhooks/meta`):**
   - `GET`: verifica `hub.verify_token` contra `chat_center_configuracionmeta.webhook_verify_token` (fallback env `META_VERIFY_TOKEN`).
   - `MetaGraphClient::verify_webhook_signature` valida `X-Hub-Signature-256` con `app_secret`.

---

## 5. Base de Datos y Módulo Meta Suite (`migrations/`)

La base MariaDB (`utf8mb4_unicode_ci`) mantiene compatibilidad 100% con el esquema histórico de Django (97 tablas) y suma el esquema propio de Meta Suite (`migrations/0001_meta_organic_and_ads.sql`, aplicado automáticamente de forma idempotente por `koux_db::ensure_meta_schema` al iniciar `koux-api`):

- **Credenciales unificadas:** `chat_center_configuracionmeta` (sirve a Chat Center, Meta Orgánico y Meta Ads).
- **Orgánico IG/FB:** `meta_publicacion` y `meta_publicacion_metrica`.
- **Meta Ads:** `meta_campana`, `meta_adset`, `meta_anuncio` y `meta_ads_insight_diario` (con conversión automática USD → ARS usando `produccion_tipocambio`).
- **Cruce Financiero Real:** `get_meta_ads_dashboard` cruza el gasto y compras atribuidas de cada campaña con `copilot_ads_calcular_be_roas` (`be_roas`, `max_cpa_ars`, margen de contribución real por modelo), ventas totales de `ventas_pedido` (**MER**) y stock local vendible de `produccion_unidadfisica` para disparar alertas de rentabilidad o quiebre de stock.

---

## 6. Plugins WordPress (`wp_plugins/`)

- **`wp_plugins/prontera-plugin/` (v1.9.1):** Tienda SPA, catálogo, checkout Koux, analítica con UTMs/Pixel (`class-prontera-analytics.php`) y **Prontera MCP Bridge** (`/wp-json/prontera-mcp/v1/*`).
- **`wp_plugins/koux-flexible-link/` (v1.0.2):** OAuth de Mercado Libre, proxy HMAC (`/wp-json/koux-sync/v1/ml/*`), sync de precios WooCommerce (`/wp-json/koux-sync/v1/prices`), tracking público y eventos.
