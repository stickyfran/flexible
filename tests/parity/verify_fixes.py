#!/usr/bin/env python3
"""Verificación dirigida de todos los fixes de paridad aplicados en Rust (koux-api)."""
import json
import sys
from pathlib import Path
from playwright.sync_api import sync_playwright

sys.path.insert(0, str(Path(__file__).resolve().parent))
import visual_parity as vp


def main() -> int:
    sample_ids = vp.get_sample_ids()
    with sync_playwright() as p:
        browser = p.chromium.launch(headless=True)

        # 1. Desktop: SPA hx-boost + Interactive flows + H1 + chat unread badge
        ctx_d = browser.new_context(viewport={"width": 1440, "height": 900}, locale="es-AR")
        spa = vp.run_spa_hx_boost_test(ctx_d)
        flows = vp.run_interactive_flows(ctx_d, sample_ids)

        page = ctx_d.new_page()
        h1_checks = {}
        for path in ("/ui/enviar-a-corte", "/ui/enviar-a-confeccion"):
            page.goto(f"{vp.RUST_URL}{path}", wait_until="networkidle")
            h1_checks[path] = page.evaluate("() => (document.querySelector('h1')||{}).innerText.trim()")
        badge_resp = page.request.get(f"{vp.RUST_URL}/ui/chat/unread-badge")
        badge_info = {"status": badge_resp.status, "body": badge_resp.text()[:120]}
        page.close()
        ctx_d.close()

        # 2. Mobile (390x844): Verify 0 horizontal overflow on the 5 previously overflowing routes
        ctx_m = browser.new_context(viewport={"width": 390, "height": 844}, locale="es-AR")
        mobile_overflow = {}
        for path in (
            f"/ui/pedidos/{sample_ids['pedido_id']}",
            "/ui/produccion/pipeline",
            "/ui/proveedores",
            "/ui/fiscal/comprobantes-venta",
            "/ui/notificaciones",
        ):
            mp = ctx_m.new_page()
            mp.goto(f"{vp.RUST_URL}{path}", wait_until="networkidle")
            mp.wait_for_timeout(250)
            ov = mp.evaluate("() => ({scrollWidth: document.documentElement.scrollWidth, innerWidth: window.innerWidth, overflow: document.documentElement.scrollWidth > window.innerWidth + 4})")
            mobile_overflow[path] = ov
            mp.close()
        ctx_m.close()
        browser.close()

    all_sidebar_intact = all(s.get("sidebar_intact") is True for s in spa["steps"] if s.get("clicked"))
    spa_clean = (len(spa["console_errors"]) == 0 and len(spa["page_errors"]) == 0 and len(spa["http_errors"]) == 0 and all_sidebar_intact)
    all_flows_ok = all(f["ok"] for f in flows)
    all_h1_ok = all(bool(v) for v in h1_checks.values())
    all_mobile_ok = all(not v["overflow"] for v in mobile_overflow.values())

    summary = {
        "spa_clean": spa_clean,
        "spa_all_sidebar_intact": all_sidebar_intact,
        "spa_console_errors": spa["console_errors"],
        "spa_page_errors": spa["page_errors"],
        "spa_http_errors": spa["http_errors"],
        "flows": [{"flow": f["flow"], "ok": f["ok"], "status": f["status"], "ce": f["console_errors"], "he": f["http_errors"], "details": f["details"]} for f in flows],
        "h1_checks": h1_checks,
        "chat_unread_badge": badge_info,
        "mobile_overflow": mobile_overflow,
    }
    print(json.dumps(summary, indent=2, ensure_ascii=False))
    return 0 if (spa_clean and all_flows_ok and all_h1_ok and all_mobile_ok and badge_info["status"] == 200) else 1


if __name__ == "__main__":
    raise SystemExit(main())
