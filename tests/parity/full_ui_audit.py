import json
import sys
from playwright.sync_api import sync_playwright

BASE = "http://127.0.0.1:8088"

ROUTES = [
    "/ui/ventas",
    "/ui/ventas/nuevo-pedido",
    "/ui/pedidos",
    "/ui/talleres",
    "/ui/insumos",
    "/ui/depositos",
    "/ui/admin/modelos",
    "/ui/produccion/pipeline",
    "/ui/chat",
    "/ui/meta",
    "/ui/ventas/importaciones/mercadolibre",
    "/ui/ventas/importaciones/woocommerce",
    "/ui/competencia",
    "/ui/fiscal",
    "/ui/ventas/reportes",
    "/ui/auditoria",
    "/ui/notificaciones",
    "/ui/admin/ajustes",
]

def run_viewport(browser, name, viewport):
    ctx = browser.new_context(viewport=viewport)
    page = ctx.new_page()
    console_errors = []
    page_errors = []
    http_errors = []

    page.on("console", lambda m: console_errors.append((page.url, m.text)) if m.type == "error" else None)
    page.on("pageerror", lambda e: page_errors.append((page.url, str(e))))
    page.on("response", lambda r: http_errors.append((r.status, r.url)) if r.status >= 400 and "/favicon" not in r.url else None)

    report = {"viewport": name, "routes_checked": 0, "checks": {}, "issues": []}

    for route in ROUTES:
        resp = page.goto(BASE + route, wait_until="domcontentloaded", timeout=20000)
        page.wait_for_timeout(350)
        status = resp.status if resp else 0
        report["routes_checked"] += 1
        if status >= 400:
            report["issues"].append(f"HTTP {status} en {route}")

        # Punto 1: Botones ML/Woo en /ui/ventas
        if route == "/ui/ventas":
            page.wait_for_timeout(450)
            if name == "desktop":
                ml_vis = page.locator("#ml-header-btn").is_visible()
                woo_vis = page.locator("#woo-header-btn").is_visible()
                ml_txt = page.locator("#ml-header-text").inner_text() if ml_vis else ""
                woo_txt = page.locator("#woo-header-text").inner_text() if woo_vis else ""
            else:
                ml_vis = page.locator("#ml-header-btn-mobile").is_visible()
                woo_vis = page.locator("#woo-header-btn-mobile").is_visible()
                ml_txt = page.locator("#ml-header-text-mobile").inner_text() if ml_vis else ""
                woo_txt = page.locator("#woo-header-text-mobile").inner_text() if woo_vis else ""
            report["checks"]["ml_woo_header"] = {
                "ml_visible": ml_vis, "ml_text": ml_txt,
                "woo_visible": woo_vis, "woo_text": woo_txt,
            }
            if not (ml_vis and woo_vis):
                report["issues"].append(f"[{name}] ML/Woo header no visible en /ui/ventas")
            if "Mercado Libre" == ml_txt.strip() or "WooCommerce" == woo_txt.strip():
                report["issues"].append(f"[{name}] ML/Woo header no cargó mensajes dinámicos ({ml_txt!r} / {woo_txt!r})")

            # Punto 3: FAB "Nueva Venta" SOLO en móvil, nunca en desktop
            fab_vis = page.locator("#koux-fab-nueva-venta").is_visible()
            fab_txt = page.locator("#koux-fab-nueva-venta").inner_text().strip() if fab_vis else ""
            chat_vis = page.locator("#koux-ch-fab").is_visible()
            report["checks"]["fab_on_ventas"] = {
                "fab_visible": fab_vis,
                "fab_text": fab_txt,
                "chat_visible_default_off": (not chat_vis),
            }
            if name == "desktop" and fab_vis:
                report["issues"].append("[desktop] FAB Nueva Venta debe estar oculto en desktop")
            if name == "mobile" and (not fab_vis or "Nueva Venta" not in fab_txt):
                report["issues"].append(f"[mobile] FAB Nueva Venta debe ser visible con texto 'Nueva Venta' (got {fab_txt!r})")
            if chat_vis:
                report["issues"].append(f"[{name}] Chat Heads debería arrancar apagado por defecto")

        # Punto 3: FAB oculto en /ui/ventas/nuevo-pedido
        if route == "/ui/ventas/nuevo-pedido":
            page.wait_for_timeout(300)
            fab_vis = page.locator("#koux-fab-nueva-venta").is_visible()
            report["checks"]["fab_hidden_on_nueva_venta"] = (not fab_vis)
            if fab_vis:
                report["issues"].append(f"[{name}] FAB Nueva Venta debería estar oculto en /ui/ventas/nuevo-pedido")

        # Punto 2: Ajustes switches Desktop/Móvil + FAB
        if route == "/ui/admin/ajustes":
            has_desk = page.locator("input[name='chat_bubbles_desktop']").count() == 1
            has_mob = page.locator("input[name='chat_bubbles_mobile']").count() == 1
            has_fab = page.locator("input[name='fab_nueva_venta_mobile']").count() == 1
            has_home = page.locator("select[name='home_default_url']").count() == 1
            report["checks"]["ajustes_controls"] = {
                "chat_bubbles_desktop": has_desk,
                "chat_bubbles_mobile": has_mob,
                "fab_nueva_venta_mobile": has_fab,
                "home_default_url": has_home,
            }
            if not (has_desk and has_mob and has_fab and has_home):
                report["issues"].append(f"[{name}] Faltan controles en /ui/admin/ajustes")

        # Punto 2: Badge móvil en #bottom-nav + Auto-visto default OFF + botón manual
        if route == "/ui/chat":
            page.wait_for_timeout(500)
            has_cache_obj = page.evaluate("() => typeof window.__kouxChatCache === 'object'")
            has_mobile_badge = page.locator("#bottom-nav-chat-badge").count() == 1
            auto_visto_el = page.locator("#toggle-auto-visto")
            auto_visto_off = (auto_visto_el.count() == 1) and (not auto_visto_el.is_checked())
            has_composer_visto = page.locator("#btn-marcar-visto-composer").count() == 1
            report["checks"]["chat_cache_and_badge"] = {
                "cache_populated": has_cache_obj,
                "mobile_badge_in_dom": has_mobile_badge,
                "auto_visto_default_off": auto_visto_off,
                "composer_visto_btn": has_composer_visto,
            }
            if not (auto_visto_off and has_composer_visto):
                report["issues"].append(f"[{name}] Faltan controles Auto-visto / botón visto en /ui/chat")

        # Punto 4: Tabs de Mercado Libre
        if route == "/ui/ventas/importaciones/mercadolibre":
            for tab in ["publicaciones", "reclamos", "mensajes", "preguntas", "orders"]:
                btn = page.locator(f"#ml-tab-btn-{tab}")
                if btn.count() == 1 and btn.is_visible():
                    btn.click()
                    page.wait_for_timeout(80)

    # Punto 4b: Prueba de re-entrada SPA con hx-boost (detecta SyntaxError de redeclaración)
    page.goto(BASE + "/ui/ventas", wait_until="domcontentloaded", timeout=20000)
    page.wait_for_timeout(300)
    spa_hops = ["/ui/pedidos", "/ui/chat", "/ui/ventas", "/ui/talleres", "/ui/ventas"]
    nav_scope = "#sidebar" if name == "desktop" else "#bottom-nav"
    spa_ok = 0
    for hop in spa_hops:
        link = page.locator(f"{nav_scope} a[href='{hop}']").first
        if link.count() == 1 and link.is_visible():
            link.click()
            page.wait_for_timeout(350)
            spa_ok += 1
    report["checks"]["hx_boost_reentry_hops"] = spa_ok

    report["console_errors"] = console_errors
    report["page_errors"] = page_errors
    report["http_errors"] = http_errors
    ctx.close()
    return report

def main():
    with sync_playwright() as p:
        browser = p.chromium.launch(headless=True)
        res = [
            run_viewport(browser, "desktop", {"width": 1440, "height": 900}),
            run_viewport(browser, "mobile", {"width": 390, "height": 844}),
        ]
        browser.close()
    print(json.dumps(res, indent=2, ensure_ascii=False))
    failed = any(
        r["issues"] or r["console_errors"] or r["page_errors"] or r["http_errors"]
        for r in res
    )
    sys.exit(1 if failed else 0)

if __name__ == "__main__":
    main()
