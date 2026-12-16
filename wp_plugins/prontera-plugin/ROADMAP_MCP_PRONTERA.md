# Roadmap Técnico: Integración MCP para Prontera SPA (WordPress Plugin)

> **Plugin Target**: `/wp_plugins/prontera-plugin/` (`prontera-plugin.php`)  
> **Objetivo**: Extender el servidor MCP para que Antigravity pueda consultar y modificar en vivo los ajustes visuales de **Prontera SPA**, gestionar y restaurar puntos de backup (snapshots de opciones), y auditar errores y rendimiento sin necesidad de ingresar al panel de `wp-admin`.

---

## 1. Arquitectura de Integración (Antigravity ↔ WordPress)

```mermaid
flowchart TD
    subgraph Antigravity["Antigravity (IDE / Agent)"]
        A1["Copiloto de Frontend & UX"]
        A2["MCP Client"]
        A1 --> A2
    end

    subgraph MCP["Servidor MCP (koux-copilot)"]
        M0["tools_prontera.py"]
        M1["prontera_ui_* (Ajustes & Presets)"]
        M2["prontera_backup_* (Snapshots & Rollbacks)"]
        M3["prontera_debug_* (Logs & Health Check)"]
        M0 --> M1
        M0 --> M2
        M0 --> M3
    end

    subgraph Bridge["WordPress REST Bridge (HMAC SHA-256)"]
        R1["/wp-json/prontera/v1/mcp/settings"]
        R2["/wp-json/prontera/v1/mcp/backups"]
        R3["/wp-json/prontera/v1/mcp/debug"]
        R4["/wp-json/prontera/v1/mcp/cache"]
    end

    subgraph WP["Prontera Plugin Core (WordPress / WooCommerce)"]
        W1["wp_options (prontera_spa_options)"]
        W2["Snapshots History (prontera_spa_backups_history)"]
        W3["Purge Cache & Transients Engine"]
        W4["WP Debug Log & AJAX Endpoints"]
    end

    A2 <-->|Stdio JSON-RPC| M0
    M1 -->|HTTP POST Signed| R1
    M2 -->|HTTP GET/POST Signed| R2
    M3 -->|HTTP GET Signed| R3
    M1 -->|HTTP POST Signed| R4
    R1 --> W1
    R2 --> W2
    R3 --> W4
    R4 --> W3
```

---

## 2. Los 3 Pilares del Módulo MCP Prontera

### Pilar I: Ajustes de Interfaz y Presets de Estilo (`prontera_ui_*`)
*Control fino de la UI, tipografías, encabezados, efectos visuales y slides sin entrar al navegador.*

| Herramienta MCP | Descripción |
| :--- | :--- |
| `prontera_obtener_ajustes(seccion)` | Lee la configuración actual (`prontera_spa_options`) filtrada por sección (`header`, `home`, `catalogo`, `pricing`, `design`, `footer`). |
| `prontera_modificar_ajuste(clave, valor)` | Actualiza una clave específica (ej: `catalogo_beta_hover_effect: "none"`), sanitiza y purga caché automáticamente. |
| `prontera_aplicar_preset_estilo(preset)` | Aplica en bloque presets visuales documentados en `AjustesProneteraSPA.md` (ej: `minimalismo_suizo`, `editorial_zara`, `glow_saas`). |
| `prontera_gestionar_slides(accion, datos)` | Permite listar, agregar, actualizar o reordenar los slides y banners del hero de portada. |
| `prontera_purgar_cache()` | Limpia transitorios, cachés de fragmentos y cachés de servidor para ver los cambios de UI inmediatamente. |

---

### Pilar II: Control y Gestión de Backups (`prontera_backup_*`)
*Garantía de cero roturas (Zero-Break Policy): revertir cualquier cambio visual en segundos.*

| Herramienta MCP | Descripción |
| :--- | :--- |
| `prontera_listar_backups()` | Lista todos los snapshots guardados en `prontera_spa_backups_history` con ID, fecha, tamaño y descripción. |
| `prontera_crear_backup(descripcion)` | Genera un punto de restauración atómico de todas las tablas de opciones (`spa_options`, `sync_options`, `price_options`, `size_map`). |
| `prontera_restaurar_backup(snapshot_id)` | Restaura un snapshot previo preservando intactas las claves de API y credenciales de producción. |
| `prontera_exportar_json(ruta_local)` | Descarga el archivo JSON completo de configuración para respaldarlo en git o migrar de staging a producción. |
| `prontera_importar_json(ruta_local)` | Carga un archivo JSON de configuración desde disco hacia WordPress con validación de sintaxis previa. |

---

### Pilar III: Depuración y Diagnóstico de Salud (`prontera_debug_*`)
*Detección de problemas de rendimiento, fallos de API o errores de renderizado de la SPA.*

| Herramienta MCP | Descripción |
| :--- | :--- |
| `prontera_health_check()` | Verifica estado de WooCommerce, versión de PHP, memoria límite, REST API habilitada y plugins en conflicto. |
| `prontera_leer_logs(lineas, nivel)` | Lee las últimas N líneas del archivo `wp-content/debug.log` filtrando advertencias o fatales de Prontera SPA. |
| `prontera_test_endpoints_ajax()` | Ejecuta un ping sintético contra los endpoints AJAX clave (`koux_catalogo_load_more`, `koux_checkout_get_totals`, `koux_get_product_detail`). |
| `prontera_analisis_performance()` | Mide el tiempo de respuesta del catálogo SPA y el tamaño de las cargas iniciales de scripts/estilos. |

---

## 3. Plan de Implementación por Fases

### Fase 1: Puente de Comunicación REST Seguro (WordPress ↔ Django/MCP)
*Crear el canal de enlace seguro entre WordPress y el MCP usando el estándar ya probado en `koux-flexible-link`.*

1. **Crear `class-prontera-mcp-bridge.php`** en `prontera-plugin/includes/`:
   - Registrar namespace REST: `prontera-mcp/v1`.
   - Implementar verificación de firma **HMAC-SHA256**:
     - Headers: `X-Prontera-ApiKey`, `X-Prontera-Timestamp`, `X-Prontera-Signature`.
     - Tolerancia máxima de desfase horario: 300 segundos (5 min).
   - Endpoints:
     - `GET / POST` `/settings` (Lectura y escritura de `prontera_spa_options`).
     - `GET / POST` `/backups` (Listado y creación de snapshots).
     - `POST` `/backups/restore` (Restauración de snapshot por ID).
     - `GET` `/debug/health` (Diagnóstico de servidor y base de datos).
     - `GET` `/debug/logs` (Lectura segura de `debug.log`).
     - `POST` `/cache/purge` (Purga inmediata de caché).
2. **Cargar el módulo en `prontera-plugin.php`**:
   - `require_once __DIR__ . '/includes/class-prontera-mcp-bridge.php';`
   - Inicializar rutas en el hook `rest_api_init`.

---

### Fase 2: Módulo Cliente MCP en Python (`mcp_copilot/tools_prontera.py`)
*Construir las herramientas en el servidor MCP existente que dialogan con el plugin de WordPress.*

1. **Crear `mcp_copilot/tools_prontera.py`**:
   - Clase cliente `PronteraClient`: Maneja la autenticación HMAC, firma de payloads, timeout y reintentos.
   - Variables de entorno o configuración: `PRONTERA_WP_URL`, `PRONTERA_API_KEY`, `PRONTERA_API_SECRET` (fallback al archivo `.env` o a las credenciales locales de testing).
2. **Implementar las herramientas de UI**:
   - `prontera_obtener_ajustes`
   - `prontera_modificar_ajuste`
   - `prontera_aplicar_preset_estilo` (mapeo directo con la tabla de reemplazo de `AjustesProneteraSPA.md`).
   - `prontera_purgar_cache`
3. **Implementar las herramientas de Backup**:
   - `prontera_listar_backups`
   - `prontera_crear_backup`
   - `prontera_restaurar_backup`
   - `prontera_descargar_snapshot_local`
4. **Implementar las herramientas de Debug**:
   - `prontera_health_check`
   - `prontera_leer_logs`
   - `prontera_test_endpoints_ajax`

---

### Fase 3: Integración de Presets y Reglas de Negocio en Antigravity
*Capacitar a Antigravity para entender la estética y las reglas visuales de Prontera SPA.*

1. **Integrar presets documentados**:
   - **Preset Minimalista Editorial (Zara / Apple / Swiss):**
     * `catalogo_beta_hover_effect` → `none`
     * `catalogo_beta_header_button_style_dt` → `minimal`
     * `catalogo_beta_header_pills_shape` → `sharp`
     * `catalogo_beta_logo_glow_enabled` → `0`
     * `catalogo_beta_hero_bg_mode` → `image`
   - **Preset Glowmorphism / Cyber (Modo original):**
     * `catalogo_beta_hover_effect` → `border_beam`
     * `catalogo_beta_header_button_style_dt` → `glass_morphism`
     * `catalogo_beta_hero_bg_mode` → `animated`
2. **Actualizar `AGENTS.md`**:
   - Agregar el dominio `prontera_*` al listado de herramientas disponibles.
   - Definir política de seguridad: **Crear siempre un backup automático previo a modificar cualquier opción de diseño**.

---

### Fase 4: Despliegue y Validación
*Validar la comunicación local y remota.*

1. **Deploy del plugin**:
   - Empaquetar y sincronizar `prontera-plugin` actualizado (usando `deploy_prontera.py` hacia el hosting de WordPress).
2. **Pruebas E2E desde Antigravity**:
   - *"Copiloto, hacé un health check de Prontera SPA."*
   - *"Listame los últimos 3 backups guardados en WordPress."*
   - *"Creá un backup con la nota 'Antes de cambiar tipografías' y cambiá el estilo de las tarjetas a minimalista."*
   - *"Revisá si hubo errores de PHP en las últimas 2 horas."*

---

## 4. Matriz de Seguridad y Políticas (Zero-Break Protocol)

> [!IMPORTANT]
> **Políticas de Protección de Datos y UI:**
> 1. **Auto-Backup Preventivo:** Antes de que `prontera_modificar_ajuste` o `prontera_aplicar_preset_estilo` toquen la base de datos de WordPress, el endpoint creará un snapshot silencioso con prefijo `[AUTO-MCP]`.
> 2. **Protección de Credenciales:** La restauración de cualquier backup preservará de manera estricta las claves de API de Mercado Libre, WooCommerce y pasarelas de pago (`api_key`, `api_secret`).
> 3. **Purga Automática:** Toda modificación de UI disparará `self::purge_all_cache()` para evitar que los usuarios finales vean CSS o HTML inconsistentes.
