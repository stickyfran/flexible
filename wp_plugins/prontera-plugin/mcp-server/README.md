# Prontera SPA MCP Server

Servidor **MCP (Model Context Protocol, JSON-RPC 2.0 sobre stdio)** sin dependencias externas (solo Python 3 estándar) para que un agente de IA pueda observar, modificar y operar una instalación de **Prontera SPA** mediante el puente REST `wp-json/prontera-mcp/v1` (`includes/class-prontera-mcp-bridge.php`) autenticado con **HMAC-SHA256**.

---

## 1. Requisitos y variables de entorno

Solo requiere **Python 3.9+** (no necesita `pip install`).

| Variable | Obligatoria | Descripción |
|---|---|---|
| `PRONTERA_WP_URL` | Sí | URL base del WordPress (ej. `https://koux.com.ar` o `https://dcalcagno.com`). |
| `PRONTERA_API_KEY` | Sí | API Key configurada en `koux_wc_sync_options` o `prontera_spa_options`. |
| `PRONTERA_API_SECRET` | Sí | API Secret para firmar cada request con HMAC-SHA256. |
| `PRONTERA_TIMEOUT` | No | Timeout HTTP en segundos (default: `20`). |

También podés definir estas variables en un archivo `.env` local (nunca commitearlo).

---

## 2. Configuración en cliente MCP (Antigravity / Claude / Cursor)

```json
{
  "mcpServers": {
    "prontera-spa": {
      "command": "python3",
      "args": ["/ruta/al/repo/wp_plugins/prontera-plugin/mcp-server/prontera_mcp_server.py"],
      "env": {
        "PRONTERA_WP_URL": "https://koux.com.ar",
        "PRONTERA_API_KEY": "<tu_api_key>",
        "PRONTERA_API_SECRET": "<tu_api_secret>"
      }
    }
  }
}
```

Prueba rápida por línea de comandos:

```bash
echo '{"jsonrpc":"2.0","id":1,"method":"tools/list"}' | python3 wp_plugins/prontera-plugin/mcp-server/prontera_mcp_server.py
```

---

## 3. Listado de herramientas (Tools)

### Observación y lectura
| Tool | Parámetros | Descripción |
|---|---|---|
| `prontera_get_settings` | `section` (`all`, `header`, `body`, `footer`, `identidad`, `seo`, `inyectar`, `sistema`) | Lee opciones sanitizadas (nunca expone `api_key`/`api_secret`). |
| `prontera_list_menus` | — | Lista los ítems de **Menús y páginas visibles** con `enabled`, `order`, `label`, `visibility` (`both`/`desktop`/`mobile`) e `initial_tab`. |
| `prontera_list_experiences` | — | Lista instancias de **Videacao** y **Pixelizado/Fotazao** y su estado en el menú. |
| `prontera_list_presets` | — | Lista presets del bridge y temas del Theme Wizard. |
| `prontera_get_cache_status` | — | Capas de caché activas y último backup diario. |
| `prontera_list_backups` | — | Lista snapshots de `prontera_spa_backups_history`. |
| `prontera_get_analytics` | `days` (`30`), `limit` (`10`) | KPIs, top productos, carritos abandonados, UTMs y dispositivos. |
| `prontera_health_check` | — | Diagnóstico de PHP, WordPress, WooCommerce, DB y Prontera. |
| `prontera_read_logs` | `lines` (`50`) | Últimas líneas de `wp-content/debug.log`. |

### Gestión y cambios
| Tool | Parámetros | Descripción |
|---|---|---|
| `prontera_update_settings` | `settings` (obj), `dry_run` (bool), `confirm` (bool), `skip_auto_backup` (bool) | Modifica ajustes con sanitización, auto-backup `[AUTO-MCP]` y purga de caché. |
| `prontera_update_menus` | `items` (`[{slug, enabled, label, order, visibility}]`), `initial_tab`, `dry_run` | Activa/desactiva, reordena y ajusta visibilidad desktop/móvil del menú. |
| `prontera_apply_preset` | `preset` (`minimalismo_suizo`, `editorial_zara`, `glow_saas`) | Aplica un preset visual con snapshot preventivo y purga de caché. |
| `prontera_update_seo` | `seo` (obj), `dry_run` (bool) | Actualiza título, meta descripción, Open Graph, `robots` y JSON-LD Schema. |
| `prontera_update_inject` | `blocks` (obj), `dry_run` (bool), `confirm` (bool) | Actualiza píxeles y bloques Head/Body/Footer/CSS (**requiere `confirm=true`**). |

### Operación y seguridad
| Tool | Parámetros | Descripción |
|---|---|---|
| `prontera_create_backup` | `note` (string) | Crea un snapshot manual de todas las opciones SPA. |
| `prontera_restore_backup` | `snapshot_id`, `dry_run` (bool), `confirm` (bool) | Restaura un snapshot preservando credenciales API (**requiere `confirm=true`**). |
| `prontera_purge_cache` | — | Purga LiteSpeed, Hostinger CDN, Object Cache y transients SPA. |

---

## 4. Seguridad y `dry_run`
- Todas las llamadas van firmadas con **HMAC-SHA256** (`X-Prontera-ApiKey`, `X-Prontera-Timestamp`, `X-Prontera-Signature`, tolerancia máxima 300s).
- Antes de aplicar cambios de configuración o menús, el servidor crea un snapshot automático `[AUTO-MCP]` y purga la caché.
- Las acciones sensibles (`prontera_restore_backup` y `prontera_update_inject`) devuelven HTTP `409` si se llaman sin `confirm: true`; se recomienda simular primero con `dry_run: true`.
