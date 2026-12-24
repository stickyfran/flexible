#!/usr/bin/env python3
"""
Prontera SPA MCP Server (JSON-RPC 2.0 over stdio, zero external dependencies).

Conecta clientes MCP (Antigravity, Claude Desktop, Cursor, etc.) con el puente REST
`prontera-mcp/v1` de WordPress (`class-prontera-mcp-bridge.php`) autenticado por HMAC-SHA256.

Variables de entorno requeridas:
  PRONTERA_WP_URL     URL base del sitio WordPress (ej: https://koux.com.ar)
  PRONTERA_API_KEY    API Key configurada en koux_wc_sync_options / prontera_spa_options
  PRONTERA_API_SECRET API Secret para firma HMAC-SHA256
  PRONTERA_TIMEOUT    Timeout HTTP en segundos (opcional, default 20)
"""

import hashlib
import hmac
import json
import os
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
from typing import Any, Dict, List, Optional

SERVER_NAME = "prontera-spa-mcp"
SERVER_VERSION = "1.0.0"
PROTOCOL_VERSION = "2024-11-05"


def load_dotenv_fallback() -> None:
    """Carga variables faltantes desde .env en el directorio actual o del servidor."""
    candidates = [
        os.path.join(os.getcwd(), ".env"),
        os.path.join(os.path.dirname(os.path.abspath(__file__)), ".env"),
    ]
    for path in candidates:
        if not os.path.isfile(path):
            continue
        try:
            with open(path, "r", encoding="utf-8") as fh:
                for raw_line in fh:
                    line = raw_line.strip()
                    if not line or line.startswith("#") or "=" not in line:
                        continue
                    k, v = line.split("=", 1)
                    k = k.strip()
                    v = v.strip().strip('"').strip("'")
                    if k and k not in os.environ:
                        os.environ[k] = v
        except OSError:
            pass


class PronteraClient:
    """Cliente HTTP HMAC-SHA256 para /wp-json/prontera-mcp/v1."""

    def __init__(
        self,
        wp_url: Optional[str] = None,
        api_key: Optional[str] = None,
        api_secret: Optional[str] = None,
        timeout: Optional[int] = None,
    ) -> None:
        self.wp_url = (wp_url or os.environ.get("PRONTERA_WP_URL", "")).rstrip("/")
        self.api_key = (api_key or os.environ.get("PRONTERA_API_KEY", "")).strip()
        self.api_secret = (api_secret or os.environ.get("PRONTERA_API_SECRET", "")).strip()
        self.timeout = int(timeout or os.environ.get("PRONTERA_TIMEOUT", "20"))

    def _ensure_configured(self) -> None:
        missing = []
        if not self.wp_url:
            missing.append("PRONTERA_WP_URL")
        if not self.api_key:
            missing.append("PRONTERA_API_KEY")
        if not self.api_secret:
            missing.append("PRONTERA_API_SECRET")
        if missing:
            raise RuntimeError(
                "Faltan variables de entorno requeridas: " + ", ".join(missing)
            )

    def request(
        self,
        method: str,
        endpoint: str,
        params: Optional[Dict[str, Any]] = None,
        body: Optional[Dict[str, Any]] = None,
    ) -> Dict[str, Any]:
        self._ensure_configured()
        url = f"{self.wp_url}/wp-json/prontera-mcp/v1/{endpoint.lstrip('/')}"
        if params:
            clean_params = {k: v for k, v in params.items() if v is not None and v != ""}
            if clean_params:
                url += "?" + urllib.parse.urlencode(clean_params)

        raw_body = ""
        data_bytes = None
        if body is not None:
            raw_body = json.dumps(body, ensure_ascii=False, separators=(",", ":"))
            data_bytes = raw_body.encode("utf-8")

        ts = str(int(time.time()))
        sig = hmac.new(
            self.api_secret.encode("utf-8"),
            f"{ts}\n{raw_body}".encode("utf-8"),
            hashlib.sha256,
        ).hexdigest()

        headers = {
            "X-Prontera-ApiKey": self.api_key,
            "X-Prontera-Timestamp": ts,
            "X-Prontera-Signature": sig,
            "Accept": "application/json",
            "User-Agent": f"{SERVER_NAME}/{SERVER_VERSION}",
        }
        if data_bytes is not None:
            headers["Content-Type"] = "application/json; charset=utf-8"

        req = urllib.request.Request(url, data=data_bytes, headers=headers, method=method.upper())
        try:
            with urllib.request.urlopen(req, timeout=self.timeout) as resp:
                text = resp.read().decode("utf-8", errors="replace")
                return json.loads(text) if text.strip() else {"success": True}
        except urllib.error.HTTPError as exc:
            err_body = exc.read().decode("utf-8", errors="replace")
            try:
                parsed = json.loads(err_body)
            except Exception:
                parsed = {"raw": err_body}
            return {
                "success": False,
                "http_status": exc.code,
                "error": parsed.get("message", str(exc)) if isinstance(parsed, dict) else str(exc),
                "details": parsed,
            }
        except Exception as exc:
            return {"success": False, "error": str(exc)}


TOOLS: List[Dict[str, Any]] = [
    {
        "name": "prontera_get_settings",
        "description": "Lee la configuración de Prontera SPA completa o filtrada por sección (header, body, footer, identidad, seo, inyectar, sistema, all).",
        "inputSchema": {
            "type": "object",
            "properties": {
                "section": {
                    "type": "string",
                    "description": "Sección a consultar: all, header, body, footer, identidad, seo, inyectar, sistema",
                    "default": "all",
                }
            },
        },
    },
    {
        "name": "prontera_list_menus",
        "description": "Lista los ítems de navegación de Menús y páginas visibles (orden, estado activo, label, visibilidad desktop/mobile/both e initial_tab).",
        "inputSchema": {"type": "object", "properties": {}},
    },
    {
        "name": "prontera_list_experiences",
        "description": "Lista todas las instancias/proyectos de Videacao (videos) y Pixelizado/Fotazao (fotos), su cantidad de elementos y si están activos en el menú.",
        "inputSchema": {"type": "object", "properties": {}},
    },
    {
        "name": "prontera_list_presets",
        "description": "Lista los presets de estilo disponibles en el bridge MCP y en el Theme Wizard.",
        "inputSchema": {"type": "object", "properties": {}},
    },
    {
        "name": "prontera_get_cache_status",
        "description": "Consulta el estado de capas de caché activas (LiteSpeed, Hostinger, Object Cache, transients) y fecha del último backup diario.",
        "inputSchema": {"type": "object", "properties": {}},
    },
    {
        "name": "prontera_list_backups",
        "description": "Lista los puntos de restauración (snapshots) almacenados en prontera_spa_backups_history.",
        "inputSchema": {"type": "object", "properties": {}},
    },
    {
        "name": "prontera_get_analytics",
        "description": "Obtiene métricas y telemetría SPA (KPIs, top productos, carritos abandonados, fuentes UTM y dispositivos).",
        "inputSchema": {
            "type": "object",
            "properties": {
                "days": {"type": "integer", "description": "Días hacia atrás (1-180)", "default": 30},
                "limit": {"type": "integer", "description": "Máximo de productos en rankings (1-50)", "default": 10},
            },
        },
    },
    {
        "name": "prontera_health_check",
        "description": "Ejecuta un diagnóstico de salud de WordPress, PHP, WooCommerce, base de datos y plugin Prontera.",
        "inputSchema": {"type": "object", "properties": {}},
    },
    {
        "name": "prontera_read_logs",
        "description": "Lee las últimas N líneas del archivo wp-content/debug.log de WordPress.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "lines": {"type": "integer", "description": "Cantidad de líneas (1-300)", "default": 50}
            },
        },
    },
    {
        "name": "prontera_update_settings",
        "description": "Modifica uno o varios ajustes de prontera_spa_options con sanitización, auto-backup preventivo y purga de caché. Soporta dry_run.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "settings": {"type": "object", "description": "Mapa clave -> valor a actualizar"},
                "dry_run": {"type": "boolean", "description": "Si es true, simula los cambios sin guardar", "default": False},
                "confirm": {"type": "boolean", "description": "Requerido en true si se modifican claves inject_*", "default": False},
                "skip_auto_backup": {"type": "boolean", "description": "Omitir snapshot preventivo", "default": False},
            },
            "required": ["settings"],
        },
    },
    {
        "name": "prontera_update_menus",
        "description": "Activa/desactiva, reordena, renombra y define visibilidad (both/desktop/mobile) de ítems de menú, páginas, Videacao y Fotazao, y define initial_tab.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "items": {
                    "type": "array",
                    "description": "Lista de ítems con {slug, enabled, label, order, visibility}",
                    "items": {
                        "type": "object",
                        "properties": {
                            "slug": {"type": "string"},
                            "enabled": {"type": "boolean"},
                            "label": {"type": "string"},
                            "order": {"type": "integer"},
                            "visibility": {"type": "string", "enum": ["both", "desktop", "mobile"]},
                        },
                        "required": ["slug"],
                    },
                },
                "initial_tab": {"type": "string", "description": "Slug que abre por defecto en raíz (o vacío para Auto)"},
                "dry_run": {"type": "boolean", "default": False},
            },
        },
    },
    {
        "name": "prontera_apply_preset",
        "description": "Aplica un preset de estilo predefinido (minimalismo_suizo, editorial_zara, glow_saas) creando backup previo y purgando caché.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "preset": {"type": "string", "enum": ["minimalismo_suizo", "editorial_zara", "glow_saas"]},
            },
            "required": ["preset"],
        },
    },
    {
        "name": "prontera_update_seo",
        "description": "Actualiza campos de Identidad de la página y SEO (seo_site_title, seo_meta_description, seo_og_image_url, seo_robots_index, seo_schema_type, etc.).",
        "inputSchema": {
            "type": "object",
            "properties": {
                "seo": {"type": "object", "description": "Campos seo_* a actualizar"},
                "dry_run": {"type": "boolean", "default": False},
            },
            "required": ["seo"],
        },
    },
    {
        "name": "prontera_update_inject",
        "description": "Actualiza píxeles de tracking o bloques Head/Body/Footer/CSS de Inyectar. Acción sensible: usar dry_run=true primero y confirm=true para aplicar.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "blocks": {"type": "object", "description": "Claves inject_* a actualizar"},
                "dry_run": {"type": "boolean", "default": False},
                "confirm": {"type": "boolean", "default": False},
            },
            "required": ["blocks"],
        },
    },
    {
        "name": "prontera_create_backup",
        "description": "Crea un punto de restauración (snapshot) manual de toda la configuración SPA.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "note": {"type": "string", "description": "Nota descriptiva del backup", "default": "Backup manual vía MCP"}
            },
        },
    },
    {
        "name": "prontera_restore_backup",
        "description": "Restaura un snapshot por ID preservando credenciales API. Acción destructiva: probar con dry_run=true y pasar confirm=true para ejecutar.",
        "inputSchema": {
            "type": "object",
            "properties": {
                "snapshot_id": {"type": "string", "description": "ID del snapshot obtenido con prontera_list_backups"},
                "dry_run": {"type": "boolean", "default": False},
                "confirm": {"type": "boolean", "default": False},
            },
            "required": ["snapshot_id"],
        },
    },
    {
        "name": "prontera_purge_cache",
        "description": "Purga caché global de Prontera SPA (LiteSpeed, Hostinger CDN, Object Cache y transients).",
        "inputSchema": {"type": "object", "properties": {}},
    },
]


def dispatch_tool(client: PronteraClient, name: str, args: Dict[str, Any]) -> Dict[str, Any]:
    if name == "prontera_get_settings":
        return client.request("GET", "settings", params={"section": args.get("section", "all")})
    if name == "prontera_list_menus":
        return client.request("GET", "menus")
    if name == "prontera_list_experiences":
        return client.request("GET", "experiences")
    if name == "prontera_list_presets":
        return client.request("GET", "preset")
    if name == "prontera_get_cache_status":
        return client.request("GET", "cache/status")
    if name == "prontera_list_backups":
        return client.request("GET", "backups")
    if name == "prontera_get_analytics":
        return client.request("GET", "analytics/summary", params={"days": args.get("days", 30), "limit": args.get("limit", 10)})
    if name == "prontera_health_check":
        return client.request("GET", "debug/health")
    if name == "prontera_read_logs":
        return client.request("GET", "debug/logs", params={"lines": args.get("lines", 50)})
    if name == "prontera_update_settings":
        return client.request(
            "POST",
            "settings",
            body={
                "settings": args.get("settings", {}),
                "dry_run": bool(args.get("dry_run", False)),
                "confirm": bool(args.get("confirm", False)),
                "skip_auto_backup": bool(args.get("skip_auto_backup", False)),
            },
        )
    if name == "prontera_update_menus":
        payload: Dict[str, Any] = {"dry_run": bool(args.get("dry_run", False))}
        if "items" in args:
            payload["items"] = args["items"]
        if "initial_tab" in args:
            payload["initial_tab"] = args["initial_tab"]
        return client.request("POST", "menus", body=payload)
    if name == "prontera_apply_preset":
        return client.request("POST", "preset", body={"preset": args.get("preset", "")})
    if name == "prontera_update_seo":
        seo_raw = args.get("seo", {}) or {}
        seo_settings = {
            (k if str(k).startswith("seo_") else f"seo_{k}"): v for k, v in seo_raw.items()
        }
        return client.request(
            "POST",
            "settings",
            body={"settings": seo_settings, "dry_run": bool(args.get("dry_run", False))},
        )
    if name == "prontera_update_inject":
        blk_raw = args.get("blocks", {}) or {}
        inj_settings = {
            (k if str(k).startswith("inject_") else f"inject_{k}"): v for k, v in blk_raw.items()
        }
        return client.request(
            "POST",
            "settings",
            body={
                "settings": inj_settings,
                "dry_run": bool(args.get("dry_run", False)),
                "confirm": bool(args.get("confirm", False)),
            },
        )
    if name == "prontera_create_backup":
        return client.request("POST", "backups", body={"note": args.get("note", "Backup manual vía MCP")})
    if name == "prontera_restore_backup":
        return client.request(
            "POST",
            "backups/restore",
            body={
                "snapshot_id": args.get("snapshot_id", ""),
                "dry_run": bool(args.get("dry_run", False)),
                "confirm": bool(args.get("confirm", False)),
            },
        )
    if name == "prontera_purge_cache":
        return client.request("POST", "cache/purge", body={})

    return {"success": False, "error": f"Herramienta desconocida: {name}"}


def handle_rpc_message(client: PronteraClient, msg: Dict[str, Any]) -> Optional[Dict[str, Any]]:
    msg_id = msg.get("id")
    method = msg.get("method", "")
    params = msg.get("params") or {}

    if method == "notifications/initialized":
        return None

    if method == "initialize":
        return {
            "jsonrpc": "2.0",
            "id": msg_id,
            "result": {
                "protocolVersion": PROTOCOL_VERSION,
                "capabilities": {"tools": {}},
                "serverInfo": {"name": SERVER_NAME, "version": SERVER_VERSION},
            },
        }

    if method == "ping":
        return {"jsonrpc": "2.0", "id": msg_id, "result": {}}

    if method == "tools/list":
        return {"jsonrpc": "2.0", "id": msg_id, "result": {"tools": TOOLS}}

    if method == "tools/call":
        tool_name = params.get("name", "")
        tool_args = params.get("arguments") or {}
        try:
            result = dispatch_tool(client, tool_name, tool_args)
            is_error = not bool(result.get("success", True))
        except Exception as exc:
            result = {"success": False, "error": str(exc)}
            is_error = True
        return {
            "jsonrpc": "2.0",
            "id": msg_id,
            "result": {
                "content": [
                    {"type": "text", "text": json.dumps(result, ensure_ascii=False, indent=2)}
                ],
                "isError": is_error,
            },
        }

    if msg_id is None:
        return None

    return {
        "jsonrpc": "2.0",
        "id": msg_id,
        "error": {"code": -32601, "message": f"Método no soportado: {method}"},
    }


def main() -> None:
    load_dotenv_fallback()
    client = PronteraClient()
    for raw in sys.stdin:
        line = raw.strip()
        if not line:
            continue
        try:
            msg = json.loads(line)
        except json.JSONDecodeError as exc:
            err = {
                "jsonrpc": "2.0",
                "id": None,
                "error": {"code": -32700, "message": f"JSON inválido: {exc}"},
            }
            sys.stdout.write(json.dumps(err) + "\n")
            sys.stdout.flush()
            continue

        resp = handle_rpc_message(client, msg)
        if resp is not None:
            sys.stdout.write(json.dumps(resp, ensure_ascii=False) + "\n")
            sys.stdout.flush()


if __name__ == "__main__":
    main()
