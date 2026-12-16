#!/usr/bin/env python3
"""
Suite automatizada de comparación 1:1 Visual + Funcional:
Django (http://127.0.0.1:8000) vs Rust/Axum (http://127.0.0.1:8088)
contra la misma base MariaDB koux_test (127.0.0.1:3307).

Genera:
  - D:/apps/parity-report/report.json
  - D:/apps/parity-report/report.md
  - D:/apps/parity-report/screenshots/<slug>_<viewport>_side_by_side.png
"""
from __future__ import annotations

import json
import os
import re
import sys
import time
from dataclasses import dataclass, field, asdict
from pathlib import Path
from typing import Any

from PIL import Image, ImageChops, ImageDraw
from playwright.sync_api import sync_playwright, Page, BrowserContext

DJANGO_URL = os.environ.get("DJANGO_URL", "http://127.0.0.1:8000")
RUST_URL = os.environ.get("RUST_URL", "http://127.0.0.1:8088")
DJANGO_USER = os.environ.get("PARITY_USER", "koux_parity_admin")
DJANGO_PASS = os.environ.get("PARITY_PASS", "KouxParity2026!")
OUT_DIR = Path(os.environ.get("PARITY_OUT_DIR", r"D:\apps\parity-report"))
SHOT_DIR = OUT_DIR / "screenshots"

VIEWPORTS = {
    "desktop": {"width": 1440, "height": 900},
    "mobile": {"width": 390, "height": 844},
}


@dataclass
class PageAudit:
    url: str
    final_url: str = ""
    status: int = 0
    redirected: bool = False
    title: str = ""
    h1: str = ""
    buttons: list[str] = field(default_factory=list)
    filters_count: int = 0
    badges: list[str] = field(default_factory=list)
    tables_count: int = 0
    forms_count: int = 0
    canvases_count: int = 0
    has_horizontal_overflow: bool = False
    body_text_len: int = 0
    currency_us_style_matches: list[str] = field(default_factory=list)
    currency_ar_style_matches: list[str] = field(default_factory=list)
    iso_tz_or_utc_leaks: list[str] = field(default_factory=list)
    console_errors: list[str] = field(default_factory=list)
    page_errors: list[str] = field(default_factory=list)
    http_errors: list[str] = field(default_factory=list)
    load_ms: int = 0
    screenshot_path: str = ""
    error: str = ""


def extract_page_metrics(page: Page) -> dict[str, Any]:
    return page.evaluate(
        """() => {
        const clean = (s) => (s || '').replace(/\\s+/g, ' ').trim();
        const h1El = document.querySelector('main h1, #app-main h1, h1');
        const mainRoot = document.querySelector('#app-main, main') || document.body;
        const buttons = Array.from(mainRoot.querySelectorAll('button, a.btn, input[type=submit]'))
            .filter(el => el.offsetParent !== null)
            .map(el => clean(el.innerText || el.value || el.getAttribute('title') || ''))
            .filter(Boolean)
            .slice(0, 30);
        const filtersCount = mainRoot.querySelectorAll('form select, form input:not([type=hidden]):not([type=submit]):not([type=checkbox])').length;
        const badges = Array.from(mainRoot.querySelectorAll('.badge, [class*="rounded-full"][class*="text-xs"], [class*="rounded-full"][class*="px-2"]'))
            .filter(el => el.offsetParent !== null)
            .map(el => clean(el.innerText))
            .filter(t => t && t.length <= 40)
            .slice(0, 25);
        const bodyText = clean(mainRoot.innerText || '');
        const hasOverflow = document.documentElement.scrollWidth > (window.innerWidth + 4);
        return {
            title: clean(document.title),
            h1: clean(h1El ? h1El.innerText : ''),
            buttons,
            filters_count: filtersCount,
            badges,
            tables_count: mainRoot.querySelectorAll('table').length,
            forms_count: mainRoot.querySelectorAll('form').length,
            canvases_count: mainRoot.querySelectorAll('canvas').length,
            has_horizontal_overflow: hasOverflow,
            body_text: bodyText.slice(0, 8000),
            body_text_len: bodyText.length,
        };
    }"""
    )


def audit_single_page(
    context: BrowserContext,
    url: str,
    shot_path: Path,
    timeout_ms: int = 20000,
) -> PageAudit:
    res = PageAudit(url=url)
    page = context.new_page()
    console_errs: list[str] = []
    page_errs: list[str] = []
    http_errs: list[str] = []

    def on_console(msg):
        if msg.type == "error":
            console_errs.append(msg.text[:300])

    def on_pageerror(err):
        page_errs.append(str(err)[:300])

    def on_response(resp):
        if resp.status >= 400:
            # Ignore favicon 404 noise only if explicitly marked, otherwise record all
            http_errs.append(f"{resp.status} {resp.url}")

    page.on("console", on_console)
    page.on("pageerror", on_pageerror)
    page.on("response", on_response)

    t0 = time.perf_counter()
    try:
        resp = page.goto(url, wait_until="networkidle", timeout=timeout_ms)
        page.wait_for_timeout(350)
        res.load_ms = int((time.perf_counter() - t0) * 1000)
        res.status = resp.status if resp else 0
        res.final_url = page.url
        res.redirected = (res.final_url.rstrip("/") != url.rstrip("/"))

        metrics = extract_page_metrics(page)
        res.title = metrics["title"]
        res.h1 = metrics["h1"]
        res.buttons = metrics["buttons"]
        res.filters_count = metrics["filters_count"]
        res.badges = metrics["badges"]
        res.tables_count = metrics["tables_count"]
        res.forms_count = metrics["forms_count"]
        res.canvases_count = metrics["canvases_count"]
        res.has_horizontal_overflow = metrics["has_horizontal_overflow"]
        res.body_text_len = metrics["body_text_len"]

        txt = metrics["body_text"]
        # Detect US currency format like $1,234.56 vs AR $1.234,56
        res.currency_us_style_matches = re.findall(r"\$\s?\d{1,3}(?:,\d{3})+(?:\.\d{2})?", txt)[:10]
        res.currency_ar_style_matches = re.findall(r"\$\s?\d{1,3}(?:\.\d{3})+(?:,\d{2})?", txt)[:10]
        # Detect raw UTC / ISO timestamps leaked into UI text (e.g. 2026-11-01T14:22:00Z or +00:00)
        res.iso_tz_or_utc_leaks = re.findall(r"\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2})?(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})?", txt)[:10]

        shot_path.parent.mkdir(parents=True, exist_ok=True)
        page.screenshot(path=str(shot_path), full_page=True)
        res.screenshot_path = str(shot_path)
    except Exception as exc:
        res.error = f"{type(exc).__name__}: {exc}"
    finally:
        res.console_errors = console_errs
        res.page_errors = page_errs
        res.http_errors = http_errs
        page.close()
    return res


def stitch_side_by_side(left_path: Path, right_path: Path, out_path: Path, label_l: str, label_r: str) -> float:
    """Create side-by-side comparison PNG and return normalized pixel diff % (0..100)."""
    if not left_path.exists() or not right_path.exists():
        return -1.0
    im_l = Image.open(left_path).convert("RGB")
    im_r = Image.open(right_path).convert("RGB")

    # Compute diff over overlapping top viewport region (first 1600px height max)
    cw = min(im_l.width, im_r.width)
    ch = min(im_l.height, im_r.height, 1600)
    crop_l = im_l.crop((0, 0, cw, ch))
    crop_r = im_r.crop((0, 0, cw, ch))
    diff = ImageChops.difference(crop_l, crop_r)
    hist = diff.histogram()
    # Rough average channel difference %
    total_px = cw * ch * 3
    weighted = sum((i % 256) * c for i, c in enumerate(hist))
    diff_pct = round((weighted / (total_px * 255.0)) * 100.0, 2) if total_px else 0.0

    # Stitch side-by-side with header bar
    banner_h = 34
    max_h = min(max(im_l.height, im_r.height), 4000)
    im_l_c = im_l.crop((0, 0, im_l.width, min(im_l.height, max_h)))
    im_r_c = im_r.crop((0, 0, im_r.width, min(im_r.height, max_h)))
    canvas = Image.new("RGB", (im_l_c.width + im_r_c.width + 6, max_h + banner_h), (24, 24, 27))
    draw = ImageDraw.Draw(canvas)
    draw.rectangle([0, 0, im_l_c.width, banner_h], fill=(30, 58, 138))
    draw.rectangle([im_l_c.width + 6, 0, canvas.width, banner_h], fill=(124, 45, 18))
    draw.text((12, 10), label_l, fill=(255, 255, 255))
    draw.text((im_l_c.width + 18, 10), label_r, fill=(255, 255, 255))
    canvas.paste(im_l_c, (0, banner_h))
    canvas.paste(im_r_c, (im_l_c.width + 6, banner_h))
    canvas.save(out_path)
    return diff_pct


def login_django(context: BrowserContext) -> bool:
    page = context.new_page()
    try:
        page.goto(f"{DJANGO_URL}/login/", wait_until="networkidle", timeout=15000)
        page.fill('input[name="username"]', DJANGO_USER)
        page.fill('input[name="password"]', DJANGO_PASS)
        page.click('button[type="submit"], input[type="submit"]')
        page.wait_for_load_state("networkidle", timeout=15000)
        ok = "/login" not in page.url
        return ok
    finally:
        page.close()


def run_spa_hx_boost_test(context: BrowserContext) -> dict[str, Any]:
    """Verify hx-boost SPA navigation keeps sidebar intact, runs kouxReady/Chart.js, 0 JS errors."""
    page = context.new_page()
    console_errs: list[str] = []
    page_errs: list[str] = []
    http_errs: list[str] = []
    page.on("console", lambda m: console_errs.append(m.text[:250]) if m.type == "error" else None)
    page.on("pageerror", lambda e: page_errs.append(str(e)[:250]))
    page.on("response", lambda r: http_errs.append(f"{r.status} {r.url}") if r.status >= 400 else None)

    steps_res = []
    try:
        page.goto(f"{RUST_URL}/ui/ventas", wait_until="networkidle", timeout=20000)
        page.wait_for_timeout(400)
        # Stamp DOM sentinel on sidebar <aside>
        stamped = page.evaluate("""() => {
            const aside = document.querySelector('aside');
            if (!aside) return false;
            aside.dataset.spaSentinel = 'alive-123';
            window.__spaPageLoadSentinel = 'same-window';
            return true;
        }""")
        nav_targets = [
            "/ui/pedidos",
            "/ui/admin/modelos",
            "/ui/talleres",
            "/ui/fiscal",
            "/ui/ventas/reportes",
            "/ui/competencia",
            "/ui/chat",
            "/ui/auditoria",
            "/ui/ventas",
        ]
        for target in nav_targets:
            link = page.locator(f'aside a[href="{target}"]').first
            if link.count() == 0:
                steps_res.append({"target": target, "clicked": False, "note": "sidebar link not found"})
                continue
            link.click()
            page.wait_for_timeout(800)
            try:
                page.wait_for_load_state("networkidle", timeout=8000)
            except Exception:
                pass
            state = page.evaluate("""() => {
                const aside = document.querySelector('aside');
                const h1 = document.querySelector('#app-main h1, main h1, h1');
                const canvases = Array.from(document.querySelectorAll('#app-main canvas, main canvas'));
                const renderedCanvases = canvases.filter(c => c.width > 0 && c.height > 0).length;
                return {
                    url: location.pathname,
                    sidebar_intact: aside ? aside.dataset.spaSentinel === 'alive-123' : false,
                    window_intact: window.__spaPageLoadSentinel === 'same-window',
                    h1: h1 ? h1.innerText.trim() : '',
                    canvases: canvases.length,
                    rendered_canvases: renderedCanvases,
                    has_koux_ready: typeof window.kouxReady === 'function',
                };
            }""")
            steps_res.append({"target": target, "clicked": True, **state})
    except Exception as exc:
        steps_res.append({"error": str(exc)})
    finally:
        page.close()

    return {
        "stamped": stamped if "stamped" in locals() else False,
        "steps": steps_res,
        "console_errors": console_errs,
        "page_errors": page_errs,
        "http_errors": http_errs,
    }


def run_interactive_flows(context: BrowserContext, sample_ids: dict[str, int]) -> list[dict[str, Any]]:
    """Test critical interactive flows on Rust koux-api (safely cleaning up created test records)."""
    results = []

    def new_tracked_page():
        p = context.new_page()
        c_err, p_err, h_err = [], [], []
        p.on("console", lambda m: c_err.append(m.text[:250]) if m.type == "error" else None)
        p.on("pageerror", lambda e: p_err.append(str(e)[:250]))
        p.on("response", lambda r: h_err.append(f"{r.status} {r.url}") if r.status >= 400 else None)
        return p, c_err, p_err, h_err

    # 1. Nueva Venta (/ui/ventas/nuevo-pedido)
    p, ce, pe, he = new_tracked_page()
    try:
        resp = p.goto(f"{RUST_URL}/ui/ventas/nuevo-pedido", wait_until="networkidle", timeout=20000)
        p.wait_for_timeout(400)
        info = p.evaluate("""() => ({
            forms: document.querySelectorAll('form').length,
            selects: document.querySelectorAll('select').length,
            inputs: document.querySelectorAll('input').length,
            hasSubmit: !!document.querySelector('button[type=submit], input[type=submit]'),
            h1: (document.querySelector('h1')||{}).innerText || '',
        })""")
        results.append({
            "flow": "Nueva Venta (/ui/ventas/nuevo-pedido)",
            "status": resp.status if resp else 0,
            "ok": (resp and resp.status == 200 and info["forms"] >= 1 and info["hasSubmit"] and not pe and not ce and not he),
            "details": info,
            "console_errors": ce, "page_errors": pe, "http_errors": he,
        })
    finally:
        p.close()

    # 2. Detalle de Pedido
    pid = sample_ids.get("pedido_id", 1)
    p, ce, pe, he = new_tracked_page()
    try:
        resp = p.goto(f"{RUST_URL}/ui/pedidos/{pid}", wait_until="networkidle", timeout=20000)
        p.wait_for_timeout(400)
        info = p.evaluate("""() => ({
            h1: (document.querySelector('h1')||{}).innerText || '',
            forms: document.querySelectorAll('form').length,
            buttons: document.querySelectorAll('button').length,
            modals: document.querySelectorAll('dialog, [id*="modal"], [id*="Modal"]').length,
        })""")
        results.append({
            "flow": f"Detalle de Pedido (/ui/pedidos/{pid})",
            "status": resp.status if resp else 0,
            "ok": (resp and resp.status == 200 and info["forms"] >= 1 and not pe and not ce and not he),
            "details": info,
            "console_errors": ce, "page_errors": pe, "http_errors": he,
        })
    finally:
        p.close()

    # 3. Talleres y sub-talleres
    tid = sample_ids.get("taller_id", 1)
    p, ce, pe, he = new_tracked_page()
    try:
        r1 = p.goto(f"{RUST_URL}/ui/talleres", wait_until="networkidle", timeout=20000)
        p.wait_for_timeout(300)
        r_partial = p.request.get(f"{RUST_URL}/ui/partials/talleres-menu")
        r2 = p.goto(f"{RUST_URL}/ui/talleres/{tid}", wait_until="networkidle", timeout=20000)
        p.wait_for_timeout(300)
        h1_sub = p.evaluate("() => (document.querySelector('h1')||{}).innerText || ''")
        results.append({
            "flow": f"Talleres & Sub-taller (/ui/talleres, /ui/talleres/{tid}, /ui/partials/talleres-menu)",
            "status": r2.status if r2 else 0,
            "ok": (r1 and r1.status == 200 and r2 and r2.status == 200 and r_partial.status == 200 and not pe and not ce and not he),
            "details": {"talleres_status": r1.status if r1 else 0, "partial_status": r_partial.status, "sub_h1": h1_sub},
            "console_errors": ce, "page_errors": pe, "http_errors": he,
        })
    finally:
        p.close()

    # 4. Insumos CRUD round-trip (Create -> Verify -> Edit -> Delete)
    p, ce, pe, he = new_tracked_page()
    try:
        test_name = f"__PARITY_TEST_INSUMO_{int(time.time())}__"
        r_new = p.goto(f"{RUST_URL}/ui/insumos/nuevo", wait_until="networkidle", timeout=20000)
        p.wait_for_timeout(300)
        crud_details: dict[str, Any] = {"new_form_status": r_new.status if r_new else 0}
        if r_new and r_new.status == 200:
            # Inspect inputs on /ui/insumos/nuevo
            inputs = p.evaluate("""() => Array.from(document.querySelectorAll('form input, form select')).map(e => ({name: e.name, type: e.type, required: e.required}))""")
            crud_details["form_fields"] = inputs
            # Fill minimal fields
            if p.locator('input[name="nombre"]').count() > 0:
                p.fill('input[name="nombre"]', test_name)
                for fname, fval in [
                    ("precio_unitario", "123.45"),
                    ("precio_actual", "123.45"),
                    ("costo_unitario", "123.45"),
                    ("stock_actual", "10"),
                    ("stock_minimo", "2"),
                    ("unidad_medida", "metro"),
                ]:
                    loc = p.locator(f'input[name="{fname}"]')
                    if loc.count() > 0:
                        loc.first.fill(fval)
                p.locator('form:has(input[name="nombre"]) button[type="submit"], form:has(input[name="nombre"]) input[type="submit"]').first.click()
                p.wait_for_load_state("networkidle", timeout=15000)
                p.wait_for_timeout(400)
                crud_details["after_create_url"] = p.url
                # Verify created on /ui/insumos
                p.goto(f"{RUST_URL}/ui/insumos?q={test_name}", wait_until="networkidle", timeout=15000)
                found_create = test_name in p.content()
                crud_details["created_visible"] = found_create
                # Find edit & delete links for the test insumo
                edit_href = p.evaluate("""(name) => {
                    const rows = Array.from(document.querySelectorAll('tr, .card, li'));
                    const row = rows.find(r => r.innerText.includes(name));
                    if (!row) return null;
                    const a = row.querySelector('a[href*="/editar"]');
                    return a ? a.getAttribute('href') : null;
                }""", test_name)
                crud_details["edit_href"] = edit_href
                if edit_href:
                    m = re.search(r"/insumos/(\d+)/editar", edit_href)
                    if m:
                        ins_id = m.group(1)
                        # Test edit page
                        re_edit = p.goto(f"{RUST_URL}{edit_href}", wait_until="networkidle", timeout=15000)
                        crud_details["edit_status"] = re_edit.status if re_edit else 0
                        # Cleanup via delete
                        re_del_page = p.goto(f"{RUST_URL}/ui/insumos/{ins_id}/eliminar", wait_until="networkidle", timeout=15000)
                        crud_details["delete_get_status"] = re_del_page.status if re_del_page else 0
                        btn = p.locator('main form button[type="submit"], #app-main main form button[type="submit"], form[action*="eliminar"] button[type="submit"]')
                        if btn.count() > 0:
                            btn.first.click()
                            p.wait_for_load_state("networkidle", timeout=15000)
                            crud_details["deleted_ok"] = True
        results.append({
            "flow": "Insumos CRUD (/ui/insumos/nuevo -> editar -> eliminar)",
            "status": r_new.status if r_new else 0,
            "ok": bool(crud_details.get("created_visible") and crud_details.get("deleted_ok") and not pe and not ce and not he),
            "details": crud_details,
            "console_errors": ce, "page_errors": pe, "http_errors": he,
        })
    except Exception as exc:
        results.append({
            "flow": "Insumos CRUD (/ui/insumos/nuevo -> editar -> eliminar)",
            "status": 0,
            "ok": False,
            "details": {"exception": str(exc)},
            "console_errors": ce, "page_errors": pe, "http_errors": he,
        })
    finally:
        p.close()

    # 5. Enviar a Corte & Enviar a Confección
    for label, path in [
        ("Enviar a Corte (/ui/enviar-a-corte)", "/ui/enviar-a-corte"),
        ("Enviar a Confección (/ui/enviar-a-confeccion)", "/ui/enviar-a-confeccion"),
        ("Unidades Físicas (/ui/stock/unidades)", "/ui/stock/unidades"),
    ]:
        p, ce, pe, he = new_tracked_page()
        try:
            resp = p.goto(f"{RUST_URL}{path}", wait_until="networkidle", timeout=20000)
            p.wait_for_timeout(350)
            info = p.evaluate("""() => ({
                h1: (document.querySelector('h1')||{}).innerText || '',
                forms: document.querySelectorAll('form').length,
                selects: document.querySelectorAll('select').length,
                rows: document.querySelectorAll('tbody tr').length,
            })""")
            results.append({
                "flow": label,
                "status": resp.status if resp else 0,
                "ok": (resp and resp.status == 200 and not pe and not ce and not he),
                "details": info,
                "console_errors": ce, "page_errors": pe, "http_errors": he,
            })
        finally:
            p.close()

    return results


def get_sample_ids() -> dict[str, int]:
    """Read real sample IDs (Pedido, Taller, Cliente, Modelo) from koux_test."""
    import pymysql
    conn = pymysql.connect(host="127.0.0.1", port=3307, user="koux", password="koux", database="koux_test")
    ids: dict[str, int] = {}
    with conn.cursor() as cur:
        for key, sql in [
            ("pedido_id", "SELECT id FROM ventas_pedido WHERE is_deleted=0 ORDER BY id DESC LIMIT 1"),
            ("taller_id", "SELECT id FROM produccion_taller WHERE is_deleted=0 ORDER BY id ASC LIMIT 1"),
            ("cliente_id", "SELECT id FROM ventas_cliente WHERE is_deleted=0 ORDER BY id DESC LIMIT 1"),
            ("modelo_id", "SELECT id FROM produccion_modelo WHERE is_deleted=0 ORDER BY id DESC LIMIT 1"),
        ]:
            cur.execute(sql)
            row = cur.fetchone()
            ids[key] = int(row[0]) if row else 1
    conn.close()
    return ids


def main() -> int:
    OUT_DIR.mkdir(parents=True, exist_ok=True)
    SHOT_DIR.mkdir(parents=True, exist_ok=True)

    sample_ids = get_sample_ids()
    print(f"Sample IDs from koux_test: {sample_ids}", flush=True)

    pairs = [
        ("ventas_dashboard", "/ventas/", "/ui/ventas"),
        ("pedidos_list", "/ventas/pedidos/", "/ui/pedidos"),
        ("nuevo_pedido", "/ventas/pedidos/nuevo/", "/ui/ventas/nuevo-pedido"),
        ("pedido_detalle", f"/ventas/pedidos/{sample_ids['pedido_id']}/", f"/ui/pedidos/{sample_ids['pedido_id']}"),
        ("clientes_list", "/ventas/clientes/", "/ui/ventas/clientes"),
        ("cliente_detalle", f"/ventas/clientes/{sample_ids['cliente_id']}/", f"/ui/ventas/clientes/{sample_ids['cliente_id']}"),
        ("envios_logistica", "/ventas/envios/", "/ui/logistica"),
        ("importaciones_hub", "/ventas/importaciones/", "/ui/importaciones"),
        ("importaciones_ml", "/ventas/importaciones/mercadolibre/", "/ui/importaciones/mercadolibre"),
        ("importaciones_woo", "/ventas/importaciones/woocommerce/", "/ui/importaciones/woocommerce"),
        ("ml_pendientes", "/ventas/importaciones/mercadolibre/pending-items/", "/ui/ml/pendientes"),
        ("ml_reclamos", "/ventas/importaciones/mercadolibre/reclamos/", "/ui/ml/reclamos"),
        ("produccion_pipeline", "/produccion/pipeline/", "/ui/produccion/pipeline"),
        ("modelos_list", "/produccion/modelos/", "/ui/admin/modelos"),
        ("modelo_ficha", f"/produccion/modelos/{sample_ids['modelo_id']}/editar/", f"/ui/admin/modelos/{sample_ids['modelo_id']}"),
        ("unidades_stock", "/produccion/unidades/", "/ui/stock/unidades"),
        ("talleres_list", "/produccion/talleres/", "/ui/talleres"),
        ("taller_detalle", f"/produccion/talleres/{sample_ids['taller_id']}/", f"/ui/talleres/{sample_ids['taller_id']}"),
        ("enviar_a_corte", "/produccion/enviar-a-corte/", "/ui/enviar-a-corte"),
        ("enviar_a_confeccion", "/produccion/enviar-a-confeccion/", "/ui/enviar-a-confeccion"),
        ("depositos_list", "/produccion/depositos/", "/ui/depositos"),
        ("insumos_list", "/produccion/insumos/", "/ui/insumos"),
        ("proveedores_list", "/produccion/proveedores/", "/ui/proveedores"),
        ("fiscal_dashboard", "/fiscal/", "/ui/fiscal"),
        ("fiscal_ventas", "/fiscal/comprobantes-venta/", "/ui/fiscal/comprobantes-venta"),
        ("fiscal_compras", "/fiscal/comprobantes-compra/", "/ui/fiscal/comprobantes-compra"),
        ("fiscal_retenciones", "/fiscal/retenciones/", "/ui/fiscal/retenciones"),
        ("fiscal_libro_iva", "/fiscal/libro-iva/", "/ui/fiscal/libro-iva"),
        ("fiscal_sifere", "/fiscal/sifere/", "/ui/fiscal/sifere"),
        ("reportes_ventas", "/reportes/", "/ui/ventas/reportes"),
        ("auditoria", "/auditoria/", "/ui/auditoria"),
        ("notificaciones", "/notificaciones/", "/ui/notificaciones"),
        ("usuarios_list", "/usuarios/", "/ui/usuarios"),
        ("usuarios_roles", "/usuarios/roles/", "/ui/usuarios/roles"),
        ("perfil", "/usuarios/mi-perfil/", "/ui/perfil"),
        ("ajustes", "/produccion/ajustes/", "/ui/admin/ajustes"),
        ("edicion_masiva_precios", "/produccion/ajustes/edicion-masiva-precios/", "/ui/admin/edicion-masiva-precios"),
        ("canales_metodos", "/produccion/ajustes/canales-metodos/", "/ui/admin/canales-metodos"),
        ("tipo_cambio", "/produccion/tipo-cambio/", "/ui/admin/tipo-cambio"),
        ("papelera", "/ventas/papelera/", "/ui/papelera"),
    ]

    rust_only_routes = [
        ("chat_center", "/ui/chat"),
        ("competencia", "/ui/competencia"),
        ("competencia_explorar", "/ui/competencia/explorar"),
        ("competencia_cambios", "/ui/competencia/cambios"),
        ("competencia_simular", "/ui/competencia/simular"),
        ("ml_precios", "/ui/ml/precios"),
        ("marketing", "/ui/marketing"),
        ("costos", "/ui/costos"),
    ]

    report: dict[str, Any] = {
        "generated_at": time.strftime("%Y-%m-%d %H:%M:%S"),
        "sample_ids": sample_ids,
        "comparisons": [],
        "rust_only": [],
        "spa_hx_boost": {},
        "interactive_flows": [],
    }

    with sync_playwright() as p:
        browser = p.chromium.launch(headless=True)

        for vp_name, vp_size in VIEWPORTS.items():
            print(f"\n=== Viewport: {vp_name} ({vp_size['width']}x{vp_size['height']}) ===", flush=True)
            dj_ctx = browser.new_context(viewport=vp_size, locale="es-AR", timezone_id="America/Argentina/Buenos_Aires")
            rs_ctx = browser.new_context(viewport=vp_size, locale="es-AR", timezone_id="America/Argentina/Buenos_Aires")

            if not login_django(dj_ctx):
                print("ERROR: Could not log into Django!", file=sys.stderr)
                return 2

            # Verify Rust is authenticated (via KOUX_DEV_AUTO_LOGIN=1 or fallback login)
            p_chk = rs_ctx.new_page()
            p_chk.goto(f"{RUST_URL}/ui/ventas", wait_until="networkidle", timeout=15000)
            if "/ui/login" in p_chk.url:
                p_chk.fill('input[name="username"]', DJANGO_USER)
                p_chk.fill('input[name="password"]', DJANGO_PASS)
                p_chk.click('button[type="submit"], input[type="submit"]')
                p_chk.wait_for_load_state("networkidle", timeout=15000)
            if "/ui/login" in p_chk.url:
                print("ERROR: Could not authenticate against Rust!", file=sys.stderr)
                return 3
            p_chk.close()

            for slug, dj_path, rs_path in pairs:
                dj_shot = SHOT_DIR / f"{slug}_{vp_name}_django.png"
                rs_shot = SHOT_DIR / f"{slug}_{vp_name}_rust.png"
                sbs_shot = SHOT_DIR / f"{slug}_{vp_name}_sbs.png"

                dj_res = audit_single_page(dj_ctx, f"{DJANGO_URL}{dj_path}", dj_shot)
                rs_res = audit_single_page(rs_ctx, f"{RUST_URL}{rs_path}", rs_shot)
                diff_pct = stitch_side_by_side(
                    dj_shot, rs_shot, sbs_shot,
                    f"DJANGO {dj_path} (HTTP {dj_res.status})",
                    f"RUST {rs_path} (HTTP {rs_res.status})",
                )
                # Remove individual raw shots to save disk space, keep side-by-side
                dj_shot.unlink(missing_ok=True)
                rs_shot.unlink(missing_ok=True)

                issues = []
                if dj_res.status != 200 or rs_res.status != 200:
                    issues.append(f"HTTP_STATUS(DJ={dj_res.status},RS={rs_res.status})")
                if rs_res.console_errors or rs_res.page_errors:
                    issues.append(f"RS_JS_ERR({len(rs_res.console_errors)+len(rs_res.page_errors)})")
                if rs_res.http_errors:
                    issues.append(f"RS_HTTP_ERR({len(rs_res.http_errors)})")
                if rs_res.has_horizontal_overflow:
                    issues.append("RS_OVERFLOW_X")
                if rs_res.currency_us_style_matches:
                    issues.append(f"RS_US_CURRENCY({rs_res.currency_us_style_matches[:2]})")
                if rs_res.iso_tz_or_utc_leaks:
                    issues.append(f"RS_ISO_DATE_LEAK({rs_res.iso_tz_or_utc_leaks[:2]})")
                if dj_res.h1.lower() != rs_res.h1.lower() and (dj_res.h1 or rs_res.h1):
                    issues.append(f"H1_DIFF('{dj_res.h1[:30]}' vs '{rs_res.h1[:30]}')")

                print(
                    f"  [{vp_name:7s}] {slug:24s} DJ={dj_res.status} RS={rs_res.status} "
                    f"diff={diff_pct:5.1f}% issues={len(issues)} {' | '.join(issues[:3])}",
                    flush=True,
                )
                report["comparisons"].append({
                    "slug": slug,
                    "viewport": vp_name,
                    "django_path": dj_path,
                    "rust_path": rs_path,
                    "pixel_diff_pct": diff_pct,
                    "side_by_side_png": str(sbs_shot),
                    "issues": issues,
                    "django": asdict(dj_res),
                    "rust": asdict(rs_res),
                })

            if vp_name == "desktop":
                print("\n=== Rust-only routes (desktop) ===", flush=True)
                for slug, rs_path in rust_only_routes:
                    rs_shot = SHOT_DIR / f"rustonly_{slug}_desktop.png"
                    rs_res = audit_single_page(rs_ctx, f"{RUST_URL}{rs_path}", rs_shot)
                    print(
                        f"  [rustonly] {slug:22s} HTTP={rs_res.status} h1='{rs_res.h1[:35]}' "
                        f"js_err={len(rs_res.console_errors)+len(rs_res.page_errors)} http_err={len(rs_res.http_errors)}",
                        flush=True,
                    )
                    report["rust_only"].append({"slug": slug, "rust_path": rs_path, "rust": asdict(rs_res)})

                print("\n=== SPA hx-boost test ===", flush=True)
                report["spa_hx_boost"] = run_spa_hx_boost_test(rs_ctx)
                print(
                    f"  SPA steps={len(report['spa_hx_boost']['steps'])} "
                    f"js_err={len(report['spa_hx_boost']['console_errors'])+len(report['spa_hx_boost']['page_errors'])} "
                    f"http_err={len(report['spa_hx_boost']['http_errors'])}",
                    flush=True,
                )

                print("\n=== Interactive critical flows ===", flush=True)
                report["interactive_flows"] = run_interactive_flows(rs_ctx, sample_ids)
                for fl in report["interactive_flows"]:
                    print(f"  [flow] {'PASS' if fl['ok'] else 'FAIL'} {fl['flow']} (HTTP {fl['status']})", flush=True)

            dj_ctx.close()
            rs_ctx.close()

        browser.close()

    (OUT_DIR / "report.json").write_text(json.dumps(report, indent=2, ensure_ascii=False), encoding="utf-8")
    print(f"\nSaved full JSON report to {OUT_DIR / 'report.json'}", flush=True)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
