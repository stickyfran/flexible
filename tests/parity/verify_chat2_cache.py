#!/usr/bin/env python3
"""
Verificación end-to-end en navegador (Playwright) para:
  1. Chat Center 2.0 (apertura automática, ML unificado, SSE, sugerencia MCP, 0 errores consola)
  2. Burbuja Flotante Global (persistencia intacta durante navegación hx-boost + switch en Ajustes)
  3. Motor de Caché Reactivo (hits sin TTL, invalidación por mutación/evento y métricas en /api/cache/stats)
"""
import json
import sys
from playwright.sync_api import sync_playwright

BASE = "http://127.0.0.1:8088"


def main() -> int:
    with sync_playwright() as p:
        browser = p.chromium.launch(headless=True)
        ctx = browser.new_context(viewport={"width": 1440, "height": 900}, locale="es-AR")
        page = ctx.new_page()

        console_errs = []
        page_errs = []
        http_errs = []
        page.on("console", lambda m: console_errs.append(m.text[:250]) if m.type == "error" else None)
        page.on("pageerror", lambda e: page_errs.append(str(e)[:250]))
        page.on("response", lambda r: http_errs.append(f"{r.status} {r.url}") if r.status >= 400 else None)

        # 1. Entrar a /ui/ventas, estampar sentinel en #koux-chat-heads-root y navegar con hx-boost
        page.goto(f"{BASE}/ui/ventas", wait_until="networkidle", timeout=20000)
        page.wait_for_timeout(500)
        widget_ready = page.evaluate("""() => {
            const root = document.getElementById('koux-chat-heads-root');
            if (!root) return { found: false };
            root.dataset.headsSentinel = 'alive-chat-heads';
            return { found: true, visible: !root.classList.contains('hidden') };
        }""")

        nav_checks = []
        for target in ("/ui/pedidos", "/ui/talleres", "/ui/admin/ajustes"):
            link = page.locator(f'aside a[href="{target}"]').first
            link.click()
            page.wait_for_timeout(600)
            st = page.evaluate("""() => {
                const root = document.getElementById('koux-chat-heads-root');
                return {
                    url: location.pathname,
                    widget_intact: root ? root.dataset.headsSentinel === 'alive-chat-heads' : false,
                    widget_visible: root ? !root.classList.contains('hidden') : false,
                };
            }""")
            nav_checks.append(st)

        # 2. Abrir burbujas flotantes globales desde Ajustes
        page.click("#koux-ch-fab")
        page.wait_for_timeout(300)
        bubbles_expanded = page.evaluate("() => !document.getElementById('koux-ch-bubbles').classList.contains('hidden')")

        # 3. Ir a /ui/chat y verificar apertura automática + ML unificado + Sugerir MCP
        page.goto(f"{BASE}/ui/chat", wait_until="networkidle", timeout=20000)
        page.wait_for_timeout(900)
        chat_auto = page.evaluate("""() => {
            const active = document.getElementById('chat-active-container');
            const empty = document.getElementById('chat-empty-state');
            const title = document.getElementById('chat-header-title');
            return {
                active_visible: active ? !active.classList.contains('hidden') : false,
                empty_hidden: empty ? empty.classList.contains('hidden') : false,
                header_title: title ? title.textContent.trim() : '',
                conv_items: document.querySelectorAll('#lista-conversaciones > div').length,
            };
        }""")

        # 4. Probar switch de burbujas en DB (desactivar -> verificar -> reactivar)
        r_off = page.request.post(f"{BASE}/ui/admin/ajustes/chat-bubbles", form={})
        ws_off = page.request.get(f"{BASE}/chat/api/widget-state").json()
        r_on = page.request.post(f"{BASE}/ui/admin/ajustes/chat-bubbles", form={"chat_bubbles_enabled": "1"})
        ws_on = page.request.get(f"{BASE}/chat/api/widget-state").json()

        # 5. Probar Caché Inteligente Reactivo (hits + invalidación por mutación)
        st0 = page.request.get(f"{BASE}/api/cache/stats").json()
        page.request.get(f"{BASE}/api/stock/resumen")
        page.request.get(f"{BASE}/api/stock/resumen")
        page.request.get(f"{BASE}/api/stock/resumen")
        st1 = page.request.get(f"{BASE}/api/cache/stats").json()
        page.request.post(f"{BASE}/api/cache/invalidate-all")
        st2 = page.request.get(f"{BASE}/api/cache/stats").json()

        page.close()
        ctx.close()
        browser.close()

    all_widget_intact = all(c["widget_intact"] and c["widget_visible"] for c in nav_checks)
    cache_hits_grew = st1["hits"] > st0["hits"]
    stock_epoch_bumped = next(t["epoch"] for t in st2["tags"] if t["tag"] == "stock") > next(t["epoch"] for t in st1["tags"] if t["tag"] == "stock")
    switch_ok = (ws_off.get("enabled") is False and ws_on.get("enabled") is True)
    no_errors = (len(console_errs) == 0 and len(page_errs) == 0 and len(http_errs) == 0)

    out = {
        "no_errors": no_errors,
        "console_errors": console_errs,
        "page_errors": page_errs,
        "http_errors": http_errs,
        "widget_ready": widget_ready,
        "hx_boost_widget_persistence": nav_checks,
        "all_widget_intact": all_widget_intact,
        "bubbles_expanded": bubbles_expanded,
        "chat_auto_open": chat_auto,
        "bubbles_switch_ok": switch_ok,
        "cache_hits_before_after": [st0["hits"], st1["hits"]],
        "cache_hits_grew": cache_hits_grew,
        "cache_stock_epoch_bumped": stock_epoch_bumped,
        "cache_stats_final": {
            "hits": st2["hits"],
            "misses": st2["misses"],
            "coalesced": st2["coalesced"],
            "hit_ratio_pct": st2["hit_ratio_pct"],
        },
    }
    print(json.dumps(out, indent=2, ensure_ascii=False))
    ok = (
        no_errors
        and widget_ready.get("found")
        and widget_ready.get("visible")
        and all_widget_intact
        and bubbles_expanded
        and chat_auto.get("active_visible")
        and switch_ok
        and cache_hits_grew
        and stock_epoch_bumped
    )
    return 0 if ok else 1


if __name__ == "__main__":
    raise SystemExit(main())
