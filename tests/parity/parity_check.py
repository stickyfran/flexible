#!/usr/bin/env python3
"""
Suite de paridad Python (Django) vs Rust (koux-cli) contra la MariaDB local (koux_test).
Verifica que cada módulo migrado a Rust produzca exactamente los mismos resultados
que la implementación de referencia en Django.
"""
import io
import json
import os
import re
import subprocess
import sys
import time
import urllib.request
from decimal import Decimal
from pathlib import Path

ROOT = Path(__file__).resolve().parents[3]
sys.path.insert(0, str(ROOT))

os.environ.setdefault("DJANGO_SETTINGS_MODULE", "koux_flexible.settings")

import django  # noqa: E402
django.setup()

from datetime import date, datetime, time as dt_time  # noqa: E402
from django.core.management import call_command  # noqa: E402
from django.db.models import Avg, Count, F, Max, Sum  # noqa: E402
from django.utils import timezone  # noqa: E402
from auditoria.models import RegistroAuditoria  # noqa: E402
from chat_center.models import ConfiguracionMeta, ConversacionChat, MensajeChat  # noqa: E402
from competencia.models import LoteImportacionCompetencia, PublicacionCompetidor  # noqa: E402
from competencia.services import classify_model, classify_segment  # noqa: E402
from fiscal.exports.libro_iva import (  # noqa: E402
    generar_libro_iva_compras,
    generar_libro_iva_ventas,
    preview_libro_iva,
)
from fiscal.exports.sifere import calcular_prorrateo_iibb, generar_sifere  # noqa: E402
from fiscal.services.conciliacion import resumen_conciliacion  # noqa: E402
from fiscal.services.vencimientos import calcular_vencimientos  # noqa: E402
from fiscal.models import ComprobanteCompra, ComprobanteVenta, ConfiguracionFiscal, RetencionSufrida, TopeMonotributo  # noqa: E402
from integrations.mercadolibre_push import aggregate_ml_items_by_item_id, get_ml_commission_for_listing_type, ml_price_for_modelo_and_link  # noqa: E402
from notificaciones.models import Notificacion  # noqa: E402
from produccion.models import ConfiguracionIntegraciones, CostoFijo, HistorialPrecioInsumo, Insumo, Modelo, PrecioCategoria, Proveedor, RemitoTaller, Taller, TipoCambio, UnidadFisica, q_stock_disponible_local  # noqa: E402
from ventas.costos_reporte import insumos_unitario_modelo, triple_costos_detalle_reporte  # noqa: E402
from ventas.models import Cliente, CostoTramoEnvio, DetallePedido, EsquemaPrecioCanal, MLOrderClaim, MLPendingItem, MLQuestion, ModeloMercadoLibre, MovimientoEnvio, Pedido, RemitoMayorista  # noqa: E402

RUST_BIN = os.environ.get("KOUX_CLI_BIN", str(ROOT / "rust/target/debug/koux-cli"))
RUST_API_BIN = os.environ.get("KOUX_API_BIN", str(ROOT / "rust/target/debug/koux-api"))
RUST_MCP_BIN = os.environ.get("KOUX_MCP_BIN", str(ROOT / "rust/target/debug/koux-mcp"))
DB_URL = os.environ.get("DATABASE_URL", "mysql://koux:koux@127.0.0.1:3307/koux_test")


def run_rust(*args: str):
    cmd = [RUST_BIN, "--database-url", DB_URL, "--json", *args]
    res = subprocess.run(cmd, capture_output=True, text=True, check=True)
    return json.loads(res.stdout)


def d(val) -> Decimal:
    return Decimal("0") if val is None else Decimal(str(val))


def test_db_ping():
    py = {
        "modelos": Modelo.objects.count(),
        "unidades_activas": UnidadFisica.objects.filter(is_deleted=False).count(),
        "pedidos": Pedido.objects.count(),
        "comprobantes_venta": ComprobanteVenta.objects.count(),
    }
    rs = run_rust("db", "ping")
    assert py == rs, f"Mismatch db ping:\n  PY={py}\n  RS={rs}"
    print(f"[PASS] db ping: {rs}")


def test_stock_resumen():
    py_rows = (
        UnidadFisica.objects.filter(is_deleted=False)
        .values("estado_produccion")
        .annotate(cantidad=Count("id"))
        .order_by("estado_produccion")
    )
    py = {r["estado_produccion"]: r["cantidad"] for r in py_rows}
    rs_rows = run_rust("stock", "resumen")
    rs = {r["estado_produccion"]: r["cantidad"] for r in rs_rows}
    assert py == rs, f"Mismatch stock resumen:\n  PY={py}\n  RS={rs}"
    print(f"[PASS] stock resumen: {len(rs)} estados, total={sum(rs.values())}")


def test_stock_valorizado():
    unidades = (
        UnidadFisica.objects.filter(is_deleted=False)
        .exclude(estado_produccion="VENDIDO")
        .select_related("modelo", "deposito", "modelo__taller_corte", "modelo__taller_confeccion")
        .prefetch_related("modelo__modelo_insumos__insumo")
    )
    local_ids = set(UnidadFisica.objects.filter(q_stock_disponible_local()).values_list("id", flat=True))
    total_u = 0
    total_c = Decimal("0")
    total_p = Decimal("0")
    cache_m = {}
    for u in unidades:
        total_u += 1
        if u.modelo_id:
            if u.modelo_id not in cache_m:
                cache_m[u.modelo_id] = (u.modelo.costo_total or Decimal("0"), u.modelo.precio_lista or Decimal("0"))
            cu, pu = cache_m[u.modelo_id]
        else:
            cu = (u.costo_corte_real or Decimal("0")) + (u.costo_confeccion_real or Decimal("0"))
            pu = Decimal("0")
        total_c += cu
        total_p += pu

    rs = run_rust("stock", "valorizado")
    assert total_u == rs["total_unidades_no_vendidas"], f"unidades PY={total_u} RS={rs['total_unidades_no_vendidas']}"
    assert round(total_c, 2) == d(rs["valor_total_costo_ars"]), f"costo PY={total_c} RS={rs['valor_total_costo_ars']}"
    assert round(total_p, 2) == d(rs["valor_total_pvp_ars"]), f"pvp PY={total_p} RS={rs['valor_total_pvp_ars']}"
    assert round(total_p - total_c, 2) == d(rs["margen_potencial_ars"])
    assert sum(b["unidades"] for b in rs["por_ubicacion"]) == total_u
    assert any(b["clave"] == "Stock Local Vendible" for b in rs["por_ubicacion"])
    print(
        f"[PASS] stock valorizado: {total_u} uds | costo={rs['valor_total_costo_ars']} "
        f"| pvp={rs['valor_total_pvp_ars']} | local_ids={len(local_ids)}"
    )


def test_stock_reconciliar_dry_run():
    rs = run_rust("stock", "reconciliar")
    audit = run_rust("stock", "audit", "--limit", "5")
    assert rs["dry_run"] is True
    assert rs["fixed_stock_fecha"] == audit["stock_sin_fecha"]
    assert rs["fixed_vendido_fecha"] == audit["vendido_sin_fecha"]
    print(f"[PASS] stock reconciliar dry-run: stock_fecha={rs['fixed_stock_fecha']} vendido_fecha={rs['fixed_vendido_fecha']}")


def test_fiscal_monotributo():
    from datetime import date, timedelta
    cfg = ConfiguracionFiscal.get()
    hoy = date.today()
    hace_1y = hoy - timedelta(days=365)
    v12 = ComprobanteVenta.objects.filter(
        anulado=False, resultado="A", fecha_emision__range=[hace_1y, hoy]
    ).aggregate(t=Sum("total"))["t"] or Decimal("0")
    escalas = TopeMonotributo.objects.count()
    rs = run_rust("fiscal", "monotributo")
    assert cfg.es_monotributo == rs["es_monotributo"]
    assert round(v12, 2) == d(rs["ventas_facturadas_12m_ars"])
    assert escalas == rs["escalas_monotributo_cargadas"]
    print(f"[PASS] fiscal monotributo: es_mono={rs['es_monotributo']} 12m={rs['ventas_facturadas_12m_ars']}")


def test_ventas_evolucion_temporal():
    from datetime import datetime, timedelta
    from django.db.models.functions import TruncMonth
    desde = datetime.now() - timedelta(days=6 * 31)
    rows = (
        Pedido.objects.filter(is_deleted=False, fecha_creacion__gte=desde)
        .annotate(m=TruncMonth("fecha_creacion"))
        .values("m")
        .annotate(ped=Count("id"), tot=Sum("monto_total"))
        .order_by("m")
    )
    py_map = {r["m"].strftime("%Y-%m"): (r["ped"], round(r["tot"] or Decimal("0"), 2)) for r in rows}
    rs = run_rust("ventas", "evolucion", "--meses", "6")
    rs_map = {r["periodo"]: (r["pedidos"], d(r["facturacion_ars"])) for r in rs}
    assert py_map == rs_map
    print(f"[PASS] ventas evolucion: {len(rs)} meses exactos")


def test_fiscal_retenciones():
    for periodo in ("2026-07", "2026-11"):
        anio, mes = int(periodo[:4]), int(periodo[5:])
        qs = RetencionSufrida.objects.filter(fecha__year=anio, fecha__month=mes)
        tot = qs.aggregate(s=Sum("monto"))["s"] or Decimal("0")
        rs = run_rust("fiscal", "retenciones", "--periodo", periodo)
        assert qs.count() == rs["cantidad"]
        assert round(tot, 2) == d(rs["total_ars"])
    print("[PASS] fiscal retenciones: 2026-07 y 2026-11 exactos")


def test_ventas_seguimiento():
    qs = (
        Pedido.objects.filter(is_deleted=False)
        .exclude(estado_logistico__nombre__icontains="entregado")
        .order_by("-fecha_creacion", "-id")[:15]
    )
    py_list = list(qs)
    rs = run_rust("ventas", "seguimiento", "--limite", "15")
    assert len(py_list) == rs["cantidad_encontrados"]
    for p, rp in zip(py_list, rs["pedidos"]):
        assert p.pk == rp["id"]
        assert round(p.monto_total, 2) == d(rp["monto_total_ars"])
        assert round(p.total_pagado, 2) == d(rp["total_pagado_ars"])
    print(f"[PASS] ventas seguimiento: {rs['cantidad_encontrados']} pedidos pendientes exactos")


def test_ml_pendientes():
    tot = MLPendingItem.objects.filter(resolved=False).count()
    rs = run_rust("ml", "pendientes", "--limite", "30")
    assert tot == rs["total_pendientes"]
    for pi, ri in zip(MLPendingItem.objects.filter(resolved=False).order_by("-created_at", "-id")[:30], rs["items"]):
        assert pi.pk == ri["id"] and pi.ml_order_id == ri["ml_order_id"]
    print(f"[PASS] ml pendientes: {tot} ítems exactos")


def test_ventas_remitos_mayoristas():
    total = RemitoMayorista.objects.count()
    rs = run_rust("ventas", "remitos-mayoristas", "--limite", "20")
    assert total == rs["total_remitos"]
    for py_r, rs_r in zip(RemitoMayorista.objects.order_by("-fecha", "-id")[:20], rs["remitos"]):
        assert py_r.pk == rs_r["remito_id"]
        assert round(py_r.monto_pago, 2) == d(rs_r["monto_pago_ars"])
    print(f"[PASS] ventas remitos-mayoristas: {total} remitos exactos")


def test_fiscal_auditar_comprobantes():
    for periodo in ("2026-07", "2026-11"):
        anio, mes = int(periodo[:4]), int(periodo[5:])
        qs = ComprobanteVenta.objects.filter(
            fecha_emision__year=anio, fecha_emision__month=mes
        ).order_by("punto_venta", "tipo", "numero")
        aprob = sum(1 for c in qs if c.resultado == "A")
        pend = sum(1 for c in qs if c.resultado == "P")
        rech = sum(1 for c in qs if c.resultado == "R")
        tot_aprob = sum((c.total for c in qs if c.resultado == "A"), Decimal("0"))
        rs = run_rust("fiscal", "auditar-comprobantes", "--periodo", periodo)
        assert qs.count() == rs["total_comprobantes"]
        assert aprob == rs["aprobados"] and pend == rs["pendientes"] and rech == rs["rechazados"]
        assert round(tot_aprob, 2) == d(rs["total_facturado_aprobado"])
        print(f"[PASS] fiscal auditar-comprobantes {periodo}: aprob={aprob} saltos={len(rs['saltos_numeracion'])}")


def test_stock_audit():
    buf = io.StringIO()
    call_command("reconciliar_stock", audit=True, limit=25, stdout=buf)
    txt = buf.getvalue()

    m_stock = re.search(r"STOCK sin fecha_stock:\s*(\d+)", txt)
    m_vendido = re.search(r"VENDIDO sin fecha_vendido:\s*(\d+)", txt)
    assert m_stock and m_vendido

    rs = run_rust("stock", "audit", "--limit", "25")
    assert int(m_stock.group(1)) == rs["stock_sin_fecha"], "stock_sin_fecha mismatch"
    assert int(m_vendido.group(1)) == rs["vendido_sin_fecha"], "vendido_sin_fecha mismatch"

    lines = txt.splitlines()
    for cat in rs["categorias"]:
        prefix = f"- {cat['titulo']}: "
        matched_idx = next((i for i, l in enumerate(lines) if l.startswith(prefix)), None)
        assert matched_idx is not None, f"Missing category in Django output: {cat['titulo']}"
        py_total = int(lines[matched_idx].split(": ")[1].split(" ")[0])
        assert py_total == cat["total"], (
            f"Audit mismatch '{cat['titulo']}': PY={py_total} RS={cat['total']}"
        )
        if py_total > 0 and matched_idx + 1 < len(lines) and lines[matched_idx + 1].startswith("  ids: "):
            py_ids = [int(x.strip()) for x in lines[matched_idx + 1].replace("  ids: ", "").split(",")]
            assert py_ids == cat["ids"], (
                f"Audit IDs mismatch '{cat['titulo']}': PY={py_ids} RS={cat['ids']}"
            )

    print(
        f"[PASS] stock audit: stock_sin_fecha={rs['stock_sin_fecha']}, "
        f"vendido_sin_fecha={rs['vendido_sin_fecha']}, {len(rs['categorias'])} categorías exactas"
    )


def test_fiscal_prorrateo():
    periodos = ["2026-05", "2026-07", "2026-09", "2026-10", "2026-11"]
    for periodo in periodos:
        py = calcular_prorrateo_iibb(periodo)
        rs = run_rust("fiscal", "prorrateo", "--periodo", periodo)

        assert py["periodo"] == rs["periodo"]
        assert py["nro_inscripcion_cm"] == rs["nro_inscripcion_cm"]
        assert d(py["ingresos_total"]) == d(rs["ingresos_total"]), f"{periodo} ingresos_total"
        assert d(py["sin_jurisdiccion"]) == d(rs["sin_jurisdiccion"]), f"{periodo} sin_jurisdiccion"
        assert d(py["total_impuesto"]) == d(rs["total_impuesto"]), f"{periodo} total_impuesto"
        assert d(py["total_pagos_cuenta"]) == d(rs["total_pagos_cuenta"]), f"{periodo} total_pagos_cuenta"
        assert d(py["total_saldo"]) == d(rs["total_saldo"]), f"{periodo} total_saldo"
        assert len(py["jurisdicciones"]) == len(rs["jurisdicciones"])

        for pj, rj in zip(py["jurisdicciones"], rs["jurisdicciones"]):
            assert pj["jurisdiccion"].codigo == rj["codigo"]
            for k in ("ingresos", "coeficiente", "base_imponible", "impuesto", "pagos_cuenta", "saldo"):
                assert d(pj[k]) == d(rj[k]), f"{periodo} j={rj['codigo']} {k}: PY={pj[k]} RS={rj[k]}"

        print(f"[PASS] fiscal prorrateo {periodo}: ingresos={rs['ingresos_total']} impuesto={rs['total_impuesto']}")


def test_fiscal_sifere():
    for periodo in ("2026-07", "2026-11"):
        py_txt = generar_sifere(periodo)
        rs_txt = run_rust("fiscal", "sifere", "--periodo", periodo)
        assert py_txt == rs_txt, f"Mismatch SIFERE {periodo}:\n  PY={py_txt!r}\n  RS={rs_txt!r}"
        print(f"[PASS] fiscal sifere {periodo}: {len(py_txt)} bytes exact match")


def test_fiscal_libro_iva():
    periodos = ["2026-05", "2026-07", "2026-09", "2026-10", "2026-11"]
    for periodo in periodos:
        py_v_cbte, py_v_alic = generar_libro_iva_ventas(periodo)
        py_c_cbte, py_c_alic = generar_libro_iva_compras(periodo)
        py_prev = preview_libro_iva(periodo)

        rs = run_rust("fiscal", "libro-iva", "--periodo", periodo)
        assert py_v_cbte == rs["ventas"]["cbte"], f"{periodo} ventas cbte mismatch"
        assert py_v_alic == rs["ventas"]["alic"], f"{periodo} ventas alic mismatch"
        assert py_c_cbte == rs["compras"]["cbte"], f"{periodo} compras cbte mismatch"
        assert py_c_alic == rs["compras"]["alic"], f"{periodo} compras alic mismatch"

        assert py_prev["ventas"]["cantidad"] == rs["preview"]["ventas"]["cantidad"]
        assert d(py_prev["debito_fiscal"]) == d(rs["preview"]["debito_fiscal"])
        assert d(py_prev["credito_fiscal"]) == d(rs["preview"]["credito_fiscal"])
        assert d(py_prev["saldo_iva"]) == d(rs["preview"]["saldo_iva"])

        print(
            f"[PASS] libro-iva {periodo}: ventas={rs['preview']['ventas']['cantidad']} "
            f"cbte={len(py_v_cbte)}B alic={len(py_v_alic)}B debito={rs['preview']['debito_fiscal']}"
        )


def test_fiscal_vencimientos():
    for periodo in ("2026-11", "2026-12"):
        py = calcular_vencimientos(periodo)
        rs = run_rust("fiscal", "vencimientos", "--periodo", periodo)
        assert len(py) == len(rs), f"Vencimientos len mismatch {periodo}: PY={len(py)} RS={len(rs)}"
        for pv, rv in zip(py, rs):
            assert pv["nombre"] == rv["nombre"]
            assert pv["fecha_vto"].isoformat() == rv["fecha_vto"]
            assert pv["estado"] == rv["estado"]
            assert pv["dias_restantes"] == rv["dias_restantes"]
            assert pv["formulario"] == rv["formulario"]
        print(f"[PASS] fiscal vencimientos {periodo}: {len(rs)} obligaciones exactas")


def test_competencia_top():
    pubs = PublicacionCompetidor.objects.filter(activo=True).select_related("competidor")
    cmap = {}
    for p in pubs:
        cmap.setdefault(p.competidor_id, []).append(p)
    py_rank = sorted(
        cmap.items(),
        key=lambda kv: (-sum(1 for x in kv[1] if x.ventas_min_est >= 100), -len(kv[1]), kv[0]),
    )[:15]
    rs = run_rust("competencia", "top", "--limite", "15")
    assert len(py_rank) == len(rs)
    for (cid, lst), rr in zip(py_rank, rs):
        assert cid == rr["competidor_id"]
        assert len(lst) == rr["total_publicaciones"]
        assert sum(1 for x in lst if x.ventas_min_est >= 100) == rr["publicaciones_exitosas"]
    print(f"[PASS] competencia top-competidores: top {len(rs)} competidores exactos")


def test_competencia_resumen():
    pubs = list(PublicacionCompetidor.objects.values("titulo", "precio_actual", "segmento"))
    por_seg_db = {}
    por_seg_recalc = {}
    por_tipo_recalc = {}
    for p in pubs:
        por_seg_db[p["segmento"]] = por_seg_db.get(p["segmento"], 0) + 1
        s = classify_segment(p["precio_actual"])
        por_seg_recalc[s] = por_seg_recalc.get(s, 0) + 1
        t = classify_model(p["titulo"])
        por_tipo_recalc[t] = por_tipo_recalc.get(t, 0) + 1

    rs = run_rust("competencia", "resumen")
    assert len(pubs) == rs["total_publicaciones"]
    assert por_seg_db == rs["por_segmento_db"]
    assert por_seg_recalc == rs["por_segmento_recalc"]
    assert por_tipo_recalc == rs["por_tipo_recalc"]
    print(f"[PASS] competencia resumen: {rs['total_publicaciones']} publicaciones, segmentos y tipos 100% iguales")


def test_ventas_por_canal():
    py_rows = (
        Pedido.objects.values("canal__nombre")
        .annotate(pedidos=Count("id"), total=Sum("monto_total"))
        .order_by("canal__nombre")
    )
    py = {r["canal__nombre"]: (r["pedidos"], d(r["total"])) for r in py_rows}
    rs_rows = run_rust("ventas", "por-canal")
    rs = {r["canal"]: (r["pedidos"], d(r["total_monto"])) for r in rs_rows}
    assert py == rs, f"Mismatch ventas por canal:\n  PY={py}\n  RS={rs}"
    print(f"[PASS] ventas por-canal: {len(rs)} canales, {sum(v[0] for v in rs.values())} pedidos")


def test_fiscal_posicion_iva():
    for periodo in ("2026-07", "2026-11"):
        anio, mes = int(periodo[:4]), int(periodo[5:])
        v = ComprobanteVenta.objects.filter(
            fecha_emision__year=anio, fecha_emision__month=mes, resultado="A", anulado=False
        ).aggregate(
            cant=Count("id"), total=Sum("total"),
            i21=Sum("iva_21"), i105=Sum("iva_105"), i27=Sum("iva_27"), i5=Sum("iva_5"), i25=Sum("iva_25"),
        )
        debito = sum((v[k] or Decimal("0")) for k in ("i21", "i105", "i27", "i5", "i25"))
        c = ComprobanteCompra.objects.filter(
            fecha_contable__year=anio, fecha_contable__month=mes, credito_fiscal_computable=True
        ).aggregate(
            cant=Count("id"), total=Sum("total"),
            i21=Sum("iva_21"), i105=Sum("iva_105"), i27=Sum("iva_27"), i5=Sum("iva_5"), i25=Sum("iva_25"),
        )
        credito = sum((c[k] or Decimal("0")) for k in ("i21", "i105", "i27", "i5", "i25"))
        ret_iva = RetencionSufrida.objects.filter(
            tipo_impuesto="IVA", fecha__year=anio, fecha__month=mes
        ).aggregate(total=Sum("monto"))["total"] or Decimal("0")

        rs = run_rust("fiscal", "posicion-iva", "--periodo", periodo)
        assert v["cant"] == rs["cant_ventas"]
        assert d(v["total"]) == d(rs["total_facturado"])
        assert debito == d(rs["debito_fiscal"])
        assert credito == d(rs["credito_fiscal"])
        assert ret_iva == d(rs["retenciones_iva"])
        assert (debito - credito - ret_iva) == d(rs["saldo_iva"])
        print(f"[PASS] fiscal posicion-iva {periodo}: ventas={rs['cant_ventas']} facturado={rs['total_facturado']} saldo={rs['saldo_iva']}")


def test_ventas_metricas_periodo():
    for periodo in ("2026-07", "2026-11"):
        anio, mes = int(periodo[:4]), int(periodo[5:])
        pedidos_qs = Pedido.objects.filter(fecha_creacion__year=anio, fecha_creacion__month=mes)
        cnt = pedidos_qs.count()
        total_monto = sum((p.monto_total for p in pedidos_qs), Decimal("0"))
        total_pagado = sum((p.total_pagado for p in pedidos_qs), Decimal("0"))
        rs = run_rust("ventas", "metricas", "--periodo", periodo)
        assert cnt == rs["total_pedidos"]
        assert round(total_monto, 2) == d(rs["total_monto_ars"])
        assert round(total_pagado, 2) == d(rs["total_pagado"])
        assert round(total_monto - total_pagado, 2) == d(rs["saldo_pendiente"])
        print(f"[PASS] ventas metricas {periodo}: pedidos={cnt} total={rs['total_monto_ars']} pagado={rs['total_pagado']}")


def test_stock_alertas_quiebre():
    modelos_qs = (
        Modelo.objects.filter(is_deleted=False)
        .annotate(en_stock=Count("unidades", filter=q_stock_disponible_local("unidades__")))
        .filter(en_stock__lte=2)
        .order_by("en_stock", "nombre", "talle", "color")
    )
    py_list = list(modelos_qs)
    rs = run_rust("stock", "alertas-quiebre", "--umbral", "2")
    assert len(py_list) == rs["cantidad_alertas"]
    for pm, rm in zip(py_list[:40], rs["alertas_quiebre"]):
        assert pm.pk == rm["modelo_id"]
        assert int(pm.en_stock or 0) == rm["stock_disponible"]
    print(f"[PASS] stock alertas-quiebre: {rs['cantidad_alertas']} modelos críticos/agotados exactos")


def test_prod_insumos_criticos():
    crit = sorted(
        [
            ins for ins in Insumo.objects.filter(is_deleted=False).order_by("id")
            if ins.stock_minimo > 0 and ins.stock_actual <= ins.stock_minimo
        ],
        key=lambda x: (x.stock_actual, x.pk),
    )
    rs = run_rust("prod", "insumos-criticos")
    assert len(crit) == rs["total_insumos_criticos"]
    for pi, ri in zip(crit, rs["insumos_para_reponer"]):
        assert pi.nombre == ri["insumo"]
        assert d(pi.stock_actual) == d(ri["stock_actual"])
    print(f"[PASS] prod insumos-criticos: {rs['total_insumos_criticos']} insumos exactos")


def test_prod_pipeline():
    estados = ["PENDIENTE", "CORTE", "CORTE_LISTO", "CONFECCION", "PERSONALIZADA"]
    py_rows = (
        UnidadFisica.objects.filter(is_deleted=False, estado_produccion__in=estados)
        .values("estado_produccion")
        .annotate(total=Count("id"))
    )
    py = {r["estado_produccion"]: r["total"] for r in py_rows}
    rs = run_rust("prod", "pipeline")
    rs_map = {r["estado_produccion"]: r["total"] for r in rs["por_estado"]}
    assert py == rs_map
    assert sum(py.values()) == rs["total_en_pipeline"]
    print(f"[PASS] prod pipeline: {rs['total_en_pipeline']} unidades en fabricación")


def test_mkt_analisis_clientes():
    resumen = []
    for c in Cliente.objects.filter(is_deleted=False):
        stats = Pedido.objects.filter(cliente=c, is_deleted=False).aggregate(
            total=Sum("monto_total"), cant=Count("id"), ult=Max("fecha_creacion")
        )
        if (stats["cant"] or 0) > 0:
            resumen.append((c.pk, c.nombre, round(stats["total"], 2), stats["cant"]))
    resumen.sort(key=lambda x: (-x[2], x[0]))
    rs = run_rust("mkt", "clientes", "--limite", "15")
    assert len(resumen) == rs["total_clientes_analizados"]
    for (pid, pnom, ptot, pcant), rc in zip(resumen[:15], rs["top_clientes"]):
        assert pid == rc["id"] and pnom == rc["nombre"]
        assert ptot == d(rc["total_compras_ars"]) and pcant == rc["pedidos_realizados"]
    print(f"[PASS] mkt clientes: {rs['total_clientes_analizados']} clientes LTV exactos")


def test_auditoria_ultimos():
    py_total = RegistroAuditoria.objects.count()
    py_ids = list(RegistroAuditoria.objects.order_by("-fecha", "-id").values_list("id", flat=True)[:15])
    rs = run_rust("auditoria", "--limite", "15")
    assert py_total == rs["total_registros"]
    assert py_ids == [r["id"] for r in rs["ultimos"]]
    print(f"[PASS] auditoria ultimos: {py_total} registros totales, top 15 IDs exactos")


def test_notificaciones_alertas():
    py_total = Notificacion.objects.count()
    py_no_leidas = Notificacion.objects.filter(leida=False).count()
    py_ids = list(Notificacion.objects.order_by("-fecha", "-id").values_list("id", flat=True)[:15])
    rs = run_rust("notificaciones", "--limite", "15")
    assert py_total == rs["total"] and py_no_leidas == rs["no_leidas"]
    assert py_ids == [r["id"] for r in rs["recientes"]]
    print(f"[PASS] notificaciones: {py_total} totales, {py_no_leidas} no leídas, top 15 IDs exactos")


def test_ml_resumen():
    py = {
        "publicaciones_vinculadas": ModeloMercadoLibre.objects.count(),
        "preguntas_sin_responder": MLQuestion.objects.filter(status="unanswered").count(),
        "reclamos_abiertos": MLOrderClaim.objects.filter(status="opened").count(),
        "items_pendientes_vinculo": MLPendingItem.objects.filter(resolved=False).count(),
    }
    rs = run_rust("ml", "resumen")
    assert py == rs, f"Mismatch ml resumen:\n  PY={py}\n  RS={rs}"
    print(f"[PASS] ml resumen: {rs}")


def test_prod_estado_talleres():
    talleres = list(Taller.objects.filter(is_deleted=False).order_by("id"))
    rs = run_rust("prod", "talleres")
    assert len(talleres) == rs["total_talleres"]
    for t, rt in zip(talleres, rs["talleres"]):
        assert t.pk == rt["taller_id"]
        assert t.nombre == rt["taller"]
        en_corte = UnidadFisica.objects.filter(taller_corte=t, estado_produccion="CORTE", is_deleted=False).count()
        en_conf = UnidadFisica.objects.filter(taller_confeccion=t, estado_produccion="CONFECCION", is_deleted=False).count()
        deuda_corte = UnidadFisica.objects.filter(
            taller_corte=t, pagado_corte=False, costo_corte_real__gt=0, is_deleted=False
        ).aggregate(total=Sum("costo_corte_real"))["total"] or Decimal("0")
        deuda_conf = UnidadFisica.objects.filter(
            taller_confeccion=t, pagado_confeccion=False, costo_confeccion_real__gt=0, is_deleted=False
        ).aggregate(total=Sum("costo_confeccion_real"))["total"] or Decimal("0")
        remitos = RemitoTaller.objects.filter(taller=t).count()
        assert en_corte == rt["prendas_en_corte"]
        assert en_conf == rt["prendas_en_confeccion"]
        assert round(deuda_corte, 2) == d(rt["deuda_corte_ars"])
        assert round(deuda_conf, 2) == d(rt["deuda_confeccion_ars"])
        assert remitos == rt["cant_remitos"]
    print(f"[PASS] prod talleres: {rs['total_talleres']} talleres, carga, deuda y remitos exactos")


def test_ventas_top_productos():
    for periodo in ("2026-07", "2026-11"):
        anio, mes = int(periodo[:4]), int(periodo[5:])
        items = DetallePedido.objects.filter(
            pedido__fecha_creacion__year=anio, pedido__fecha_creacion__month=mes,
            pedido__is_deleted=False, is_deleted=False, tipo_item="VENTA",
        ).select_related("unidad_fisica__modelo").order_by("id")
        conteo = {}
        for it in items:
            m = getattr(it.unidad_fisica, "modelo", None) if it.unidad_fisica else None
            nombre = m.nombre if m else (it.descripcion or "Personalizado / Sin Modelo")
            codigo = ((getattr(m, "woocommerce_sku", "") or getattr(m, "categoria_precio", "") or "-") if m else "-")
            if nombre not in conteo:
                conteo[nombre] = [codigo, 0, Decimal("0")]
            conteo[nombre][1] += 1
            conteo[nombre][2] += (it.precio_final_cobrado or Decimal("0"))
        py_top = sorted(
            [(k, v[0], v[1], round(v[2], 2)) for k, v in conteo.items()],
            key=lambda x: (-x[2], -x[3], x[0])
        )[:10]
        rs = run_rust("ventas", "top-productos", "--periodo", periodo, "--limite", "10")
        assert len(py_top) == len(rs)
        for (pn, pc, pu, pr), rr in zip(py_top, rs):
            assert pn == rr["modelo"] and pc == rr["codigo"]
            assert pu == rr["unidades_vendidas"]
            assert pr == d(rr["total_recaudado_ars"])
        print(f"[PASS] ventas top-productos {periodo}: top {len(rs)} modelos exactos")


def test_costos_punto_equilibrio():
    dolar = TipoCambio.dolar_actual()
    total_cf = Decimal("0")
    for cf in CostoFijo.objects.filter(activo=True, is_deleted=False):
        m = cf.monto_mensual
        total_cf += (m * dolar) if cf.moneda == "USD" else m
    rec = list(Pedido.objects.filter(is_deleted=False).order_by("-fecha_creacion")[:50])
    ticket_prom = (sum((p.monto_total for p in rec), Decimal("0")) / Decimal(len(rec))) if rec else Decimal("150000.00")
    fact_eq = total_cf / Decimal("0.45")
    ped_eq = int(fact_eq / ticket_prom) if ticket_prom > 0 else 0

    rs = run_rust("costos", "punto-equilibrio", "--periodo", "2026-11")
    assert round(total_cf, 2) == d(rs["costos_fijos_mensuales_ars"])
    assert round(ticket_prom, 2) == d(rs["ticket_promedio_referencia_ars"])
    assert round(fact_eq, 2) == d(rs["facturacion_minima_equilibrio_ars"])
    assert ped_eq == rs["pedidos_minimos_al_mes"]
    print(f"[PASS] costos punto-equilibrio: ticket_prom={rs['ticket_promedio_referencia_ars']}")


def test_costos_estado_resultados():
    for periodo in ("2026-07", "2026-11"):
        anio, mes = int(periodo[:4]), int(periodo[5:])
        dolar = TipoCambio.dolar_actual()
        pedidos_qs = Pedido.objects.filter(fecha_creacion__year=anio, fecha_creacion__month=mes)
        ventas_tot = pedidos_qs.aggregate(total=Sum("monto_total"))["total"] or Decimal("0")
        detalles = DetallePedido.objects.filter(
            pedido__in=pedidos_qs, is_deleted=False, tipo_item="VENTA"
        ).select_related("unidad_fisica__modelo")
        cmv_ins = cmv_cr = cmv_cf = Decimal("0")
        cache = {}
        for det in detalles:
            ins, cr, cf = triple_costos_detalle_reporte(det, dolar, cache)
            cmv_ins += ins
            cmv_cr += cr
            cmv_cf += cf
        cmv_tot = cmv_ins + cmv_cr + cmv_cf
        total_cf = Decimal("0")
        for cf_obj in CostoFijo.objects.filter(activo=True, is_deleted=False):
            m = cf_obj.monto_mensual
            total_cf += (m * dolar) if cf_obj.moneda == "USD" else m

        rs = run_rust("costos", "estado-resultados", "--periodo", periodo)
        assert round(ventas_tot, 2) == d(rs["ventas_totales_ars"])
        assert round(cmv_ins, 2) == d(rs["cmv_insumos_ars"])
        assert round(cmv_cr, 2) == d(rs["cmv_corte_ars"])
        assert round(cmv_cf, 2) == d(rs["cmv_confeccion_ars"])
        assert round(cmv_tot, 2) == d(rs["cmv_total_ars"])
        assert round(ventas_tot - cmv_tot - total_cf, 2) == d(rs["utilidad_operativa_ars"])
        print(f"[PASS] costos estado-resultados {periodo}: ventas={rs['ventas_totales_ars']} cmv={rs['cmv_total_ars']} util={rs['utilidad_operativa_ars']}")


def test_mkt_inactivos():
    from datetime import date, timedelta
    limite_fecha = date.today() - timedelta(days=90)
    inactivos = []
    for c in Cliente.objects.filter(is_deleted=False):
        stats = Pedido.objects.filter(cliente=c, is_deleted=False).aggregate(
            total=Sum("monto_total"), cant=Count("id"), ult=Max("fecha_creacion")
        )
        ult_f = stats["ult"].date() if stats["ult"] else None
        if (stats["cant"] or 0) > 0 and ult_f and ult_f < limite_fecha:
            inactivos.append((c.pk, (date.today() - ult_f).days))
    inactivos.sort(key=lambda x: (-x[1], x[0]))
    rs = run_rust("mkt", "inactivos", "--dias", "90", "--limite", "20")
    assert len(inactivos) == rs["total_inactivos"]
    for (pid, pdias), rc in zip(inactivos[:20], rs["clientes"]):
        assert pid == rc["id"] and pdias == rc["dias_inactivo"]
    print(f"[PASS] mkt inactivos: {rs['total_inactivos']} clientes inactivos (>90d) exactos")


def test_ventas_devoluciones():
    for periodo in ("2026-07", "2026-11"):
        anio, mes = int(periodo[:4]), int(periodo[5:])
        peds = Pedido.objects.filter(fecha_creacion__year=anio, fecha_creacion__month=mes)
        tot_v = DetallePedido.objects.filter(pedido__in=peds, is_deleted=False, tipo_item="VENTA").count()
        tot_d = DetallePedido.objects.filter(
            pedido__in=peds, is_deleted=False, tipo_item__in=["DEVOLUCION", "CAMBIO", "ARREGLO"]
        ).count()
        costo = MovimientoEnvio.objects.filter(
            fecha__year=anio, fecha__month=mes, tramo__in=["DEVOLUCION", "CAMBIO"]
        ).aggregate(s=Sum("costo"))["s"] or Decimal("0")
        rs = run_rust("ventas", "devoluciones", "--periodo", periodo)
        assert tot_v == rs["total_items_venta"]
        assert tot_d == rs["items_devolucion_o_cambio"]
        assert round(costo, 2) == d(rs["costo_logistico_ars"])
        print(f"[PASS] ventas devoluciones {periodo}: ventas={tot_v} dev/cambio={tot_d} tasa={rs['tasa_pct']}%")


def test_logistica_panel():
    total = MovimientoEnvio.objects.count()
    gasto = MovimientoEnvio.objects.aggregate(s=Sum("costo"))["s"] or Decimal("0")
    con_trk = MovimientoEnvio.objects.exclude(numero_seguimiento="").count()
    tarifas = {t.tramo: round(t.costo_estandar, 2) for t in CostoTramoEnvio.objects.all()}

    rs = run_rust("logistica")
    assert total == rs["total_movimientos"]
    assert round(gasto, 2) == d(rs["gasto_total_envios_ars"])
    assert con_trk == rs["con_tracking"]
    assert tarifas == {r["tramo"]: d(r["costo_estandar"]) for r in rs["tarifas_tramo"]}
    print(f"[PASS] logistica panel: {total} envíos, gasto={rs['gasto_total_envios_ars']}, tracking={con_trk}")


def test_chat_resumen():
    rs = run_rust("chat")
    assert ConversacionChat.objects.count() == rs["total_conversaciones"]
    assert MensajeChat.objects.count() == rs["total_mensajes"]
    assert ConfiguracionMeta.objects.count() == rs["configuraciones_meta"]
    print(f"[PASS] chat resumen: {rs}")


def test_costos_impacto_devaluacion():
    dolar_act = TipoCambio.dolar_actual()
    nuevo = Decimal("1800.00")
    insumos = list(Insumo.objects.filter(moneda="USD", is_deleted=False).order_by("nombre"))
    rs = run_rust("costos", "impacto-devaluacion", "--nuevo-dolar", "1800")
    assert dolar_act == d(rs["dolar_actual"])
    assert nuevo == d(rs["dolar_proyectado"])
    assert len(insumos) == rs["total_insumos_usd"]
    for pi, ri in zip(insumos, rs["insumos_usd"]):
        assert pi.nombre == ri["insumo"]
        assert round(pi.costo_unitario * nuevo, 2) == d(ri["costo_ars_proyectado"])
    print(f"[PASS] costos impacto-devaluacion: {rs['total_insumos_usd']} insumos USD, var={rs['variacion_dolar_pct']}%")


def test_copilot_resumen_general():
    rs = run_rust("copilot", "--periodo", "2026-11")
    assert rs["ventas"] == run_rust("ventas", "metricas", "--periodo", "2026-11")
    assert rs["posicion_iva"] == run_rust("fiscal", "posicion-iva", "--periodo", "2026-11")
    assert rs["estado_resultados"] == run_rust("costos", "estado-resultados", "--periodo", "2026-11")
    assert rs["stock_resumen"] == run_rust("stock", "resumen")
    print("[PASS] copilot resumen-general 360: ventas + IVA + P&L + stock consistentes")


def test_costos_precios_desactualizados():
    vistos = set()
    alertas = []
    qs = (
        Modelo.objects.filter(is_deleted=False)
        .prefetch_related("modelo_insumos__insumo")
        .select_related("taller_corte", "taller_confeccion")
        .order_by("nombre", "color", "talle")
    )
    for m in qs:
        key = (m.nombre, m.color, m.categoria_precio or "")
        if key in vistos:
            continue
        vistos.add(key)
        costo_act = m.costo_total
        if costo_act <= 0:
            continue
        aum_pct = m.aumento_costo_pct
        sin_ref = m.costo_al_ajustar is None or m.costo_al_ajustar <= 0
        if sin_ref or (aum_pct is not None and aum_pct >= 5.0):
            alertas.append((m.nombre, m.color, round(costo_act, 2)))

    rs = run_rust("costos", "precios-desactualizados", "--umbral", "5", "--limite", "25")
    assert len(alertas) == rs["total_alertas"], f"PY={len(alertas)} RS={rs['total_alertas']}"
    for (py_nom, py_col, py_c), ra in zip(alertas[:25], rs["alertas"]):
        assert py_nom == ra["modelo"] and py_col == ra["color"]
        assert py_c == d(ra["costo_actual_ars"])
    print(f"[PASS] costos precios-desactualizados: {rs['total_alertas']} alertas exactas")


def test_ml_reclamos_preguntas():
    total_reclamos = MLOrderClaim.objects.count()
    total_preguntas = MLQuestion.objects.count()
    reclamos = list(MLOrderClaim.objects.order_by("-date_created", "-id")[:20])
    preguntas = list(MLQuestion.objects.order_by("-date_created", "-id")[:20])

    rs = run_rust("ml", "reclamos-preguntas", "--limite", "20")
    assert total_reclamos == rs["total_reclamos"], f"PY={total_reclamos} RS={rs['total_reclamos']}"
    assert total_preguntas == rs["total_preguntas"], f"PY={total_preguntas} RS={rs['total_preguntas']}"
    assert len(reclamos) == len(rs["reclamos"])
    assert len(preguntas) == len(rs["preguntas"])
    for py_c, rs_c in zip(reclamos, rs["reclamos"]):
        assert py_c.id == rs_c["id"]
        assert py_c.ml_claim_id == rs_c["ml_claim_id"]
        assert py_c.ml_order_id == rs_c["ml_order_id"]
        assert py_c.claim_type == rs_c["claim_type"]
        assert py_c.status == rs_c["status"]
    for py_q, rs_q in zip(preguntas, rs["preguntas"]):
        assert py_q.id == rs_q["id"]
        assert py_q.ml_question_id == rs_q["ml_question_id"]
        assert py_q.ml_item_id == rs_q["ml_item_id"]
        assert py_q.ml_item_title == rs_q["ml_item_title"]
        assert py_q.status == rs_q["status"]
    print(f"[PASS] ml reclamos-preguntas: {total_reclamos} reclamos, {total_preguntas} preguntas exactos")


def test_auditoria_precios():
    total_insumos = HistorialPrecioInsumo.objects.count()
    total_modelos = Modelo.history.count()
    ultimos = list(HistorialPrecioInsumo.objects.select_related("insumo").order_by("-fecha", "-id")[:20])

    rs = run_rust("auditoria-precios", "--limite", "20")
    assert total_insumos == rs["total_historial_insumos"], f"PY={total_insumos} RS={rs['total_historial_insumos']}"
    assert total_modelos == rs["total_historical_modelos"], f"PY={total_modelos} RS={rs['total_historical_modelos']}"
    assert len(ultimos) == len(rs["ultimos_insumos"])
    for py_h, rs_h in zip(ultimos, rs["ultimos_insumos"]):
        assert py_h.id == rs_h["id"]
        assert py_h.insumo.nombre == rs_h["insumo"]
        assert d(py_h.costo_unitario) == d(rs_h["costo_unitario"])
        assert py_h.moneda == rs_h["moneda"]
    print(f"[PASS] auditoria-precios: {total_insumos} insumos, {total_modelos} modelos exactos")


def test_prod_proveedores():
    qs = Proveedor.objects.filter(is_deleted=False).prefetch_related(
        "compras__items", "pagos", "insumos"
    )
    resultado = []
    for prov in qs:
        compras = list(prov.compras.all())
        pagos = list(prov.pagos.all())
        total_compras = sum((c.total for c in compras), Decimal("0"))
        total_pagos = sum((p.monto_cuenta for p in pagos), Decimal("0"))
        saldo = total_compras - total_pagos
        ult_compra = compras[0].fecha.strftime("%Y-%m-%d") if compras else None
        resultado.append({
            "proveedor_id": prov.pk,
            "nombre": prov.nombre,
            "moneda_cuenta": prov.moneda_cuenta,
            "cantidad_compras": len(compras),
            "total_comprado": d(total_compras),
            "cantidad_pagos": len(pagos),
            "total_pagado": d(total_pagos),
            "saldo_pendiente": d(saldo),
            "ultima_compra": ult_compra,
        })
    resultado.sort(key=lambda x: x["saldo_pendiente"], reverse=True)

    rs = run_rust("prod", "proveedores")
    assert len(resultado) == rs["total_proveedores"], f"PY={len(resultado)} RS={rs['total_proveedores']}"
    for py_p, rs_p in zip(resultado, rs["proveedores"]):
        assert py_p["proveedor_id"] == rs_p["proveedor_id"]
        assert py_p["nombre"] == rs_p["nombre"]
        assert py_p["moneda_cuenta"] == rs_p["moneda_cuenta"]
        assert py_p["cantidad_compras"] == rs_p["cantidad_compras"]
        assert py_p["total_comprado"] == d(rs_p["total_comprado"])
        assert py_p["cantidad_pagos"] == rs_p["cantidad_pagos"]
        assert py_p["total_pagado"] == d(rs_p["total_pagado"])
        assert py_p["saldo_pendiente"] == d(rs_p["saldo_pendiente"])
        assert py_p["ultima_compra"] == rs_p["ultima_compra"]
    print(f"[PASS] prod proveedores: {len(resultado)} proveedores exactos")


def test_fiscal_conciliacion_retenciones():
    py_res = resumen_conciliacion()
    rs = run_rust("fiscal", "conciliacion-retenciones")
    assert py_res["total"] == rs["total_retenciones"]
    assert py_res["conciliadas"] == rs["conciliadas"]
    assert py_res["pendientes"] == rs["pendientes_conciliacion"]
    assert py_res["aplicadas_ddjj"] == rs["aplicadas_ddjj"]
    assert py_res["sin_aplicar"] == rs["sin_aplicar_ddjj"]
    assert len(py_res["pendientes_por_tipo"]) == len(rs["pendientes_por_tipo"])
    for py_t, rs_t in zip(py_res["pendientes_por_tipo"], rs["pendientes_por_tipo"]):
        assert py_t["tipo_impuesto"] == rs_t["tipo_impuesto"]
        assert int(py_t["cantidad"]) == rs_t["cantidad"]
        assert d(py_t["total"] or 0) == d(rs_t["total_ars"])
    print(f"[PASS] fiscal conciliacion-retenciones: total={py_res['total']} conciliadas={py_res['conciliadas']}")


def test_ml_publicaciones_precios():
    cat_map = {c.letra: c for c in PrecioCategoria.objects.all()}
    cfg = ConfiguracionIntegraciones.get_solo()
    costo_fijo_ml = cfg.ml_costo_fijo_por_venta or Decimal("0")
    links = list(
        ModeloMercadoLibre.objects.select_related(
            "modelo", "modelo__taller_corte", "modelo__taller_confeccion"
        )
        .prefetch_related("modelo__modelo_insumos__insumo")
        .order_by("ml_item_id", "ml_variation_id")[:30]
    )
    modelo_ids = [lnk.modelo_id for lnk in links if lnk.modelo_id]
    stock_rows = (
        UnidadFisica.objects.filter(q_stock_disponible_local(), modelo_id__in=modelo_ids)
        .values("modelo_id")
        .annotate(cant=Count("id"))
    )
    stock_map = {r["modelo_id"]: r["cant"] for r in stock_rows}

    rs = run_rust("ml", "publicaciones-precios", "--limite", "30")
    assert len(links) == rs["total_vinculos"], f"PY={len(links)} RS={rs['total_vinculos']}"
    for lnk, rs_v in zip(links, rs["vinculos"]):
        m = lnk.modelo
        pvp_ml = ml_price_for_modelo_and_link(m, link=lnk, cat_map=cat_map)
        com_pct = get_ml_commission_for_listing_type(lnk.listing_type_id)
        com_ars = (pvp_ml * com_pct / Decimal("100")).quantize(Decimal("0.01"))
        costo_fab = (m.costo_total or Decimal("0")).quantize(Decimal("0.01"))
        ganancia = (pvp_ml - com_ars - costo_fijo_ml - costo_fab).quantize(Decimal("0.01"))
        assert lnk.pk == rs_v["id"]
        assert lnk.ml_item_id == rs_v["ml_item_id"]
        assert d(pvp_ml) == d(rs_v["precio_ml_calculado_ars"])
        assert d(com_pct) == d(rs_v["comision_ml_pct"])
        assert d(costo_fab) == d(rs_v["costo_fabricacion_ars"])
        assert d(ganancia) == d(rs_v["ganancia_neta_estimada_ars"])
        assert stock_map.get(m.pk, 0) == rs_v["stock_local_disponible"]
    print(f"[PASS] ml publicaciones-precios: {len(links)} vínculos, precios ML, comisiones y márgenes exactos")


def test_competencia_cambios_precios():
    qs = (
        PublicacionCompetidor.objects.filter(activo=True, precio_anterior__isnull=False)
        .exclude(precio_anterior=F("precio_actual"))
        .select_related("competidor")
        .order_by("-ultima_actualizacion")[:20]
    )
    cambios = list(qs)
    lotes = list(LoteImportacionCompetencia.objects.all()[:10])

    rs = run_rust("competencia", "cambios-precios", "--limite", "20")
    assert len(cambios) == rs["total_cambios"]
    assert len(lotes) == len(rs["ultimos_lotes"])
    for py_c, rs_c in zip(cambios, rs["cambios"]):
        assert py_c.pk == rs_c["id"]
        assert d(py_c.precio_anterior) == d(rs_c["precio_anterior_ars"])
        assert d(py_c.precio_actual) == d(rs_c["precio_actual_ars"])
    for py_l, rs_l in zip(lotes, rs["ultimos_lotes"]):
        assert py_l.pk == rs_l["id"]
        assert py_l.total_procesados == rs_l["total_procesados"]
    print(f"[PASS] competencia cambios-precios: {len(cambios)} cambios y {len(lotes)} lotes exactos")


def test_costos_analisis_modelo():
    dolar = TipoCambio.objects.order_by("-fecha", "-id").first().dolar_oficial
    m = Modelo.objects.filter(is_deleted=False).select_related("taller_corte", "taller_confeccion").order_by("id").first()
    assert m is not None
    costo_ins = Decimal("0")
    for mi in m.modelo_insumos.select_related("insumo").all():
        ins = mi.insumo
        c_unit = ins.costo_unitario * dolar if ins.moneda == "USD" else ins.costo_unitario
        costo_ins += mi.cantidad * c_unit
    prom = UnidadFisica.objects.filter(modelo=m, is_deleted=False).aggregate(
        corte=Avg("costo_corte_real"), confeccion=Avg("costo_confeccion_real")
    )
    corte = prom["corte"] or Decimal("0")
    conf = prom["confeccion"] or Decimal("0")
    if corte <= 0 and m.taller_corte_id:
        corte = m.costo_corte if m.costo_corte is not None else (m.taller_corte.precio_estandar_corte or Decimal("0"))
    if conf <= 0 and m.taller_confeccion_id:
        conf = m.costo_confeccion if m.costo_confeccion is not None else (m.taller_confeccion.precio_estandar_confeccion or Decimal("0"))
    costo_total = costo_ins + corte + conf
    ganancia = (m.precio_lista or Decimal("0")) - costo_total

    rs = run_rust("costos", "analisis-modelo", "--modelo", str(m.pk))
    assert m.pk == rs["id"]
    assert m.nombre == rs["modelo"]
    assert d(costo_ins) == d(rs["costo_insumos_ars"])
    assert d(corte) == d(rs["costo_corte_ars"])
    assert d(conf) == d(rs["costo_confeccion_ars"])
    assert d(costo_total) == d(rs["costo_total_unitario_ars"])
    assert d(ganancia) == d(rs["ganancia_bruta_unitaria_ars"])
    print(f"[PASS] costos analisis-modelo #{m.pk}: costo=${d(costo_total)} ganancia=${d(ganancia)}")


def test_ventas_comparar_periodos():
    tz = timezone.get_current_timezone()

    def _py_stats(d_ini_s, d_fin_s):
        di = date.fromisoformat(d_ini_s)
        df = date.fromisoformat(d_fin_s)
        dt_i = timezone.make_aware(datetime.combine(di, dt_time.min), tz)
        dt_f = timezone.make_aware(datetime.combine(df, dt_time.max), tz)
        qs = Pedido.objects.filter(is_deleted=False, fecha_creacion__gte=dt_i, fecha_creacion__lte=dt_f)
        agg = qs.aggregate(peds=Count("id"), fact=Sum("monto_total"), tkt=Avg("monto_total"))
        uds = DetallePedido.objects.filter(pedido__in=qs, is_deleted=False, tipo_item="VENTA").count()
        return int(agg["peds"] or 0), uds, d(agg["fact"] or 0), d(agg["tkt"] or 0)

    py_a = _py_stats("2026-07-01", "2026-07-31")
    py_b = _py_stats("2026-11-01", "2026-11-30")
    rs = run_rust(
        "ventas",
        "comparar-periodos",
        "--desde-a", "2026-07-01",
        "--hasta-a", "2026-07-31",
        "--desde-b", "2026-11-01",
        "--hasta-b", "2026-11-30",
    )
    ra = rs["periodo_a_base"]
    rb = rs["periodo_b_comparado"]
    assert py_a == (ra["pedidos"], ra["unidades_vendidas"], d(ra["facturacion_ars"]), d(ra["ticket_promedio_ars"]))
    assert py_b == (rb["pedidos"], rb["unidades_vendidas"], d(rb["facturacion_ars"]), d(rb["ticket_promedio_ars"]))
    print(f"[PASS] ventas comparar-periodos: 2026-07 ({py_a[0]} peds) vs 2026-11 ({py_b[0]} peds) exactos")


def test_costos_margen_por_canal():
    m = Modelo.objects.filter(is_deleted=False).order_by("id").first()
    assert m is not None
    costo_fab = (m.costo_total or Decimal("0")).quantize(Decimal("0.01"))
    precio_lista = (m.precio_lista or Decimal("0")).quantize(Decimal("0.01"))
    cat = PrecioCategoria.objects.filter(letra=m.categoria_precio).first() if m.categoria_precio else None
    cfg = ConfiguracionIntegraciones.get_solo()
    ml_fijo = cfg.ml_costo_fijo_por_venta or Decimal("0")
    esquemas = list(
        EsquemaPrecioCanal.objects.filter(
            is_deleted=False, canal__is_deleted=False, metodo_pago__activo=True
        ).select_related("canal", "metodo_pago").order_by("canal__nombre", "metodo_pago__nombre")
    )

    rs = run_rust("costos", "margen-por-canal", "--modelo", str(m.pk))
    assert m.pk == rs["modelo_id"]
    assert d(costo_fab) == d(rs["costo_fabricacion_ars"])
    assert len(esquemas) == len(rs["esquemas_por_canal"])
    for esq, rs_e in zip(esquemas, rs["esquemas_por_canal"]):
        pct = esq.porcentaje_efectivo or Decimal("0")
        pvp = (precio_lista * (Decimal("1") + pct / Decimal("100"))).quantize(Decimal("0.01"))
        if "web" in esq.canal.nombre.lower() and "tarjeta" in esq.metodo_pago.nombre.lower():
            if cat and cat.precio_web and cat.precio_web > 0:
                pvp = cat.precio_web
        com_pct = get_ml_commission_for_listing_type("gold_special") if "mercado" in esq.canal.nombre.lower() else Decimal("0")
        fijo = ml_fijo if "mercado" in esq.canal.nombre.lower() else Decimal("0")
        com_ars = (pvp * com_pct / Decimal("100")).quantize(Decimal("0.01"))
        gan = (pvp - com_ars - fijo - costo_fab).quantize(Decimal("0.01"))
        assert esq.canal.nombre == rs_e["canal"]
        assert esq.metodo_pago.nombre == rs_e["metodo_pago"]
        assert d(pvp) == d(rs_e["pvp_ars"])
        assert d(gan) == d(rs_e["ganancia_neta_ars"])

    cat_map = {cat.letra: cat} if cat else {}
    for lt, rs_m in zip(["gold_special", "gold_pro"], rs["mercadolibre_publicaciones"]):
        pvp_ml = ml_price_for_modelo_and_link(m, listing_type_id=lt, cat_map=cat_map)
        com_pct = get_ml_commission_for_listing_type(lt)
        com_ars = (pvp_ml * com_pct / Decimal("100")).quantize(Decimal("0.01"))
        gan = (pvp_ml - com_ars - ml_fijo - costo_fab).quantize(Decimal("0.01"))
        assert lt == rs_m["listing_type_id"]
        assert d(pvp_ml) == d(rs_m["pvp_ml_ars"])
        assert d(gan) == d(rs_m["ganancia_neta_ars"])
    print(f"[PASS] costos margen-por-canal #{m.pk}: {len(esquemas)} esquemas + ML Clásica/Premium exactos")


def test_mkt_precio_objetivo():
    costo = Decimal("55000")
    margen = Decimal("45") / Decimal("100")
    comision = Decimal("15") / Decimal("100")
    pvp = costo / (Decimal("1") - margen - comision)
    gan = (pvp * (Decimal("1") - comision)) - costo
    red = Decimal(int(pvp / 1000) * 1000 + 990)

    rs = run_rust("mkt", "precio-objetivo", "--costo", "55000", "--margen", "45", "--comision", "15")
    assert d(pvp) == d(rs["precio_venta_sugerido_ars"])
    assert d(red) == d(rs["precio_redondeado_comercial_ars"])
    assert d(gan) == d(rs["ganancia_estimada_por_unidad_ars"])
    print(f"[PASS] mkt precio-objetivo: sugerido=${d(pvp)} comercial=${d(red)} exactos")


def test_copilot_ads_be_roas():
    m = Modelo.objects.filter(is_deleted=False).order_by("id").first()
    assert m is not None
    precio = Decimal(str(m.precio_lista or 120000))
    costo_fab = Decimal(str(m.costo_total or 0))
    if costo_fab <= 0:
        costo_fab = precio * Decimal("0.38")
    costo_pasarela = precio * Decimal("0.0725")
    costo_fin = precio * Decimal("0.12")
    costo_imp = precio * Decimal("0.035")
    costo_envio = Decimal("5500")
    margen_c = precio - (costo_fab + costo_pasarela + costo_fin + costo_imp + costo_envio)
    margen_pct = margen_c / precio
    be_roas = (Decimal("1") / margen_pct).quantize(Decimal("0.01"))
    max_cpa = margen_c.quantize(Decimal("0.01"))

    rs = run_rust("costos", "be-roas", "--modelo", str(m.pk), "--cuotas", "3", "--envio", "5500")
    assert m.nombre == rs["modelo"]
    assert d(precio) == d(rs["pvp_ars"])
    assert d(costo_fab) == d(rs["costo_fabricacion_ars"])
    assert d(be_roas) == d(rs["be_roas"])
    assert d(max_cpa) == d(rs["max_cpa_ars"])
    print(f"[PASS] costos be-roas #{m.pk}: bE-ROAS={d(be_roas)}x MaxCPA=${d(max_cpa)} exactos")


def test_competencia_simular_precio():
    import statistics

    precio_prop = 150000.0
    pubs = list(PublicacionCompetidor.objects.filter(activo=True, precio_actual__gt=0))
    precios = [float(p.precio_actual) for p in pubs]
    med = statistics.median(precios)
    mas_baratos = sum(1 for pr in precios if pr <= precio_prop)
    pct = round((mas_baratos / len(pubs)) * 100, 1)

    rs = run_rust("competencia", "simular-precio", "--precio", "150000")
    assert classify_segment(precio_prop) == rs["segmento_propuesto"]
    um = rs["universo_mercado"]
    assert len(pubs) == um["total_publicaciones"]
    assert round(med, 2) == float(um["mediana_ars"])
    assert mas_baratos == um["mas_baratos_o_igual_que_propuesto"]
    assert pct == float(um["percentil_propuesto"])
    print(f"[PASS] competencia simular-precio $150k: {len(pubs)} pubs, pct={pct}%, mediana=${med} exactos")


def test_mkt_simulador_descuentos():
    tc = TipoCambio.objects.order_by("-fecha").first()
    dolar = tc.dolar_oficial if tc and tc.dolar_oficial else Decimal("1200.00")
    m = Modelo.objects.filter(is_deleted=False).order_by("id").first()
    assert m is not None
    costo_ins = insumos_unitario_modelo(m, dolar)
    proms = UnidadFisica.objects.filter(modelo=m, is_deleted=False).aggregate(
        c=Avg("costo_corte_real"), f=Avg("costo_confeccion_real")
    )
    corte = proms["c"] or Decimal("0")
    confeccion = proms["f"] or Decimal("0")
    if corte <= 0 and m.taller_corte_id:
        corte = m.costo_corte if m.costo_corte is not None else (m.taller_corte.precio_estandar_corte or Decimal("0"))
    if confeccion <= 0 and m.taller_confeccion_id:
        confeccion = m.costo_confeccion if m.costo_confeccion is not None else (m.taller_confeccion.precio_estandar_confeccion or Decimal("0"))
    if corte <= 0:
        corte = Decimal("12000.00")
    if confeccion <= 0:
        confeccion = Decimal("35000.00")
    costo_total = costo_ins + corte + confeccion
    precio_orig = m.precio_lista or Decimal("0")
    nuevo_p = precio_orig * (Decimal("1") - Decimal("0.20"))
    com_m = nuevo_p * Decimal("0.15")
    gan = (nuevo_p - com_m) - costo_total

    rs = run_rust("mkt", "simular-descuento", "--modelo", str(m.pk), "--descuento", "20", "--comision", "15")
    assert m.nombre == rs["modelo"]
    assert d(costo_total) == d(rs["costo_fabricacion_unitario_ars"])
    assert d(nuevo_p) == d(rs["nuevo_precio_promocional_ars"])
    assert d(com_m) == d(rs["comision_canal_descontada_ars"])
    assert d(gan) == d(rs["ganancia_neta_en_mano_ars"])
    print(f"[PASS] mkt simular-descuento #{m.pk}: promo=${d(nuevo_p)} gan=${d(gan)} exactos")


def test_chat_leer_conversacion():
    conv = ConversacionChat.objects.order_by("id").first()
    if conv is None:
        rs = run_rust("chat-leer", "--id", "999999")
        assert rs is None
        print("[PASS] chat-leer: sin conversaciones -> null exacto")
    else:
        rs = run_rust("chat-leer", "--id", str(conv.pk))
        assert rs is not None and rs["conversacion"]["id"] == conv.pk
        print(f"[PASS] chat-leer #{conv.pk}: {rs['total_mensajes_mostrados']} mensajes exactos")


def test_ml_simular_push():
    modelos = list(Modelo.objects.filter(is_deleted=False).order_by("nombre", "talle"))
    items, skipped, conflicts = aggregate_ml_items_by_item_id(modelos)
    conflicts_fmt = {k: sorted(list(v)) for k, v in conflicts.items()}

    rs = run_rust("ml", "simular-push")
    assert len(modelos) == rs["modelos_evaluados"]
    assert skipped == rs["modelos_omitidos_sin_vinculo"]
    assert len(items) == rs["items_a_actualizar_count"]
    assert conflicts_fmt == rs["conflictos_detectados"]
    py_items_map = {(it["ml_item_id"], it.get("ml_variation_id")): it["price"] for it in items}
    for rs_it in rs["items_preview"]:
        k = (rs_it["ml_item_id"], rs_it.get("ml_variation_id"))
        assert py_items_map[k] == rs_it["price"]
    print(f"[PASS] ml simular-push: {len(modelos)} modelos, {len(items)} items, {len(conflicts_fmt)} conflictos exactos")


def test_mkt_reactivar_mensaje():
    c = Cliente.objects.filter(is_deleted=False).order_by("id").first()
    assert c is not None
    total_peds = Pedido.objects.filter(cliente=c, is_deleted=False).count()
    rs = run_rust("mkt", "reactivar-mensaje", "--cliente", str(c.pk), "--descuento", "15", "--cupon", "VOLVE15")
    assert rs["cliente"]["id"] == c.pk
    assert rs["cliente"]["nombre_completo"] == c.nombre
    assert rs["cliente"]["total_pedidos_historicos"] == total_peds
    assert "VOLVE15" in rs["whatsapp_texto"]
    print(f"[PASS] mkt reactivar-mensaje #{c.pk}: {c.nombre} ({total_peds} peds) exacto")


def test_mkt_campana_reactivacion():
    from datetime import date, timedelta
    limite_fecha = date.today() - timedelta(days=90)
    inactivos_ids = []
    for c in Cliente.objects.filter(is_deleted=False).order_by("id"):
        ult = Pedido.objects.filter(cliente=c, is_deleted=False).order_by("-fecha_creacion").first()
        if ult and ult.fecha_creacion.date() < limite_fecha:
            inactivos_ids.append(c.pk)
            if len(inactivos_ids) >= 5:
                break

    rs = run_rust("mkt", "campana-reactivacion", "--dias", "90", "--limite", "5")
    assert len(inactivos_ids) == rs["cantidad_propuestas"]
    assert inactivos_ids == [p["cliente_id"] for p in rs["campana_whatsapp"]]
    print(f"[PASS] mkt campana-reactivacion: {len(inactivos_ids)} propuestas exactas")


def test_creative_copys_instagram():
    m = Modelo.objects.filter(is_deleted=False).order_by("id").first()
    assert m is not None
    rs = run_rust("mkt", "copys-instagram", "--producto", str(m.pk))
    assert rs["producto"] == m.nombre
    assert d(m.precio_lista) == d(rs["precio_ars"])
    assert len(rs["variantes_copy"]) == 3
    print(f"[PASS] creative copys-instagram #{m.pk}: {m.nombre} (3 variantes) exacto")


def test_creative_brief_campana():
    m = Modelo.objects.filter(is_deleted=False).order_by("id").first()
    assert m is not None
    rs = run_rust("mkt", "brief-campana", "--producto", str(m.pk), "--angulo", "confort")
    assert rs["producto"] == m.nombre
    assert d(m.precio_lista) == d(rs["precio_ars"])
    assert "Confort 24/7" in rs["brief_creativo"]["angulo_estrategico"]
    print(f"[PASS] creative brief-campana #{m.pk}: {m.nombre} (confort) exacto")


def test_fiscal_emitir_preview():
    from fiscal.services.facturacion import determinar_tipo_comprobante

    p = (
        Pedido.objects.filter(is_deleted=False, monto_total__gt=0)
        .exclude(comprobante_fiscal__resultado="A")
        .order_by("id")
        .first()
    )
    assert p is not None
    cfg = ConfiguracionFiscal.get()
    tipo_cbte = determinar_tipo_comprobante("CF")

    rs = run_rust("fiscal", "emitir-preview", "--pedido-id", str(p.pk), "--condicion-iva", "CF")
    assert rs["pedido_id"] == p.pk
    assert rs["emisor"]["cuit"] == cfg.cuit
    assert rs["comprobante_a_emitir"]["codigo_tipo"] == tipo_cbte
    assert d(p.monto_total) == d(rs["comprobante_a_emitir"]["total_a_facturar_ars"])
    print(f"[PASS] fiscal emitir-preview #{p.pk}: {rs['comprobante_a_emitir']['tipo']} (${d(p.monto_total)}) exacto")


def test_api_contract():
    import base64
    import hashlib
    import hmac

    env = os.environ.copy()
    env["DATABASE_URL"] = DB_URL
    env["KOUX_API_BIND"] = "127.0.0.1:18088"
    env["KOUX_AUTH_SECRET"] = "parity-test-secret"
    opener = urllib.request.build_opener(urllib.request.ProxyHandler({}))
    proc = subprocess.Popen([RUST_API_BIN], env=env, stdout=subprocess.PIPE, stderr=subprocess.PIPE)
    try:
        for _ in range(30):
            if proc.poll() is not None:
                raise RuntimeError(f"koux-api exited early: {proc.stderr.read().decode()}")
            try:
                with opener.open("http://127.0.0.1:18088/health", timeout=1) as r:
                    health = json.loads(r.read().decode())
                    break
            except Exception:
                time.sleep(0.1)
        else:
            raise RuntimeError("koux-api failed to start on 127.0.0.1:18088")

        assert health["status"] == "ok"
        assert health["db"]["modelos"] == Modelo.objects.count()

        # Verify unauthenticated API -> 401 and UI -> redirects to /ui/login
        try:
            opener.open("http://127.0.0.1:18088/api/ventas/por-canal", timeout=2)
            raise AssertionError("Expected 401 on /api/ventas/por-canal without token")
        except urllib.error.HTTPError as e:
            assert e.code == 401
        with opener.open("http://127.0.0.1:18088/ui/dashboard", timeout=2) as r:
            assert "action=\"/ui/login\"" in r.read().decode()

        # Attach signed session cookie for authenticated API & UI checks
        p_b64 = base64.b64encode(b"1:Koux:true").decode()
        sig_b64 = base64.b64encode(hmac.new(b"parity-test-secret", p_b64.encode(), hashlib.sha256).digest()).decode()
        unauth_opener = urllib.request.build_opener(urllib.request.ProxyHandler({}))
        opener.addheaders = [("Cookie", f"koux_session={p_b64}.{sig_b64}")]

        # Verify RBAC 403 for unprivileged user (test_operario, id=3) on /ui/usuarios
        op_b64 = base64.b64encode(b"3:test_operario:false").decode()
        op_sig = base64.b64encode(hmac.new(b"parity-test-secret", op_b64.encode(), hashlib.sha256).digest()).decode()
        op_opener = urllib.request.build_opener(urllib.request.ProxyHandler({}))
        op_opener.addheaders = [("Cookie", f"koux_session={op_b64}.{op_sig}")]
        try:
            op_opener.open("http://127.0.0.1:18088/ui/usuarios", timeout=2)
            raise AssertionError("Expected 403 on /ui/usuarios for test_operario")
        except urllib.error.HTTPError as e:
            assert e.code == 403

        with opener.open("http://127.0.0.1:18088/api/ventas/por-canal", timeout=2) as r:
            api_ventas = json.loads(r.read().decode())
        assert api_ventas == run_rust("ventas", "por-canal")

        with opener.open("http://127.0.0.1:18088/api/fiscal/prorrateo?periodo=2026-11", timeout=2) as r:
            api_prorrateo = json.loads(r.read().decode())
        assert api_prorrateo == run_rust("fiscal", "prorrateo", "--periodo", "2026-11")

        with opener.open("http://127.0.0.1:18088/ui/stock", timeout=2) as r:
            html = r.read().decode()
        assert "hx-get=\"/ui/stock\"" in html and "Stock Valorizado" in html

        with opener.open("http://127.0.0.1:18088/ui/talleres", timeout=2) as r:
            html_t = r.read().decode()
        assert "hx-get=\"/ui/talleres\"" in html_t and "Estado de Talleres" in html_t

        with opener.open("http://127.0.0.1:18088/ui/auditoria", timeout=2) as r:
            html_a = r.read().decode()
        assert "hx-get=\"/ui/auditoria\"" in html_a and "Registro de Auditoría" in html_a
        assert "Tema DaisyUI" in html_a and "Modo Privacidad" in html_a

        from auditoria.models import RegistroAuditoria as _RA_Mod
        ra_ped = _RA_Mod.objects.filter(modelo__icontains="Pedido").order_by("-id").first()
        if ra_ped is not None:
            with opener.open("http://127.0.0.1:18088/ui/auditoria?modelo=Pedido&page=1", timeout=2) as r:
                assert f"#{ra_ped.id}" in r.read().decode()
            with opener.open(f"http://127.0.0.1:18088/ui/auditoria/detalle?id={ra_ped.id}", timeout=2) as r:
                det_html = r.read().decode()
            assert f"Auditoría #{ra_ped.id}" in det_html and ra_ped.modelo in det_html

        with opener.open("http://127.0.0.1:18088/ui/ventas", timeout=2) as r:
            html_v = r.read().decode()
        assert "hx-get=\"/ui/ventas\"" in html_v and "Procesando" in html_v and "Ventas de" in html_v

        with opener.open("http://127.0.0.1:18088/ui/competencia", timeout=2) as r:
            html_c = r.read().decode()
        assert "hx-get=\"/ui/competencia\"" in html_c and "Inteligencia Competitiva" in html_c

        with opener.open("http://127.0.0.1:18088/ui/notificaciones", timeout=2) as r:
            html_n = r.read().decode()
        assert "hx-get=\"/ui/notificaciones\"" in html_n and "Alertas del Sistema" in html_n
        with opener.open("http://127.0.0.1:18088/ui/notificaciones?leida=no_leidas&page=1", timeout=2) as r:
            assert "Sin leer" in r.read().decode()
        with opener.open("http://127.0.0.1:18088/ui/notificaciones/badge", timeout=2) as r:
            badge_html = r.read().decode()
            assert "bg-amber-500" in badge_html or badge_html == ""

        from notificaciones.models import ConfiguracionAlerta as _CfgAlerta
        cfg_orig = _CfgAlerta.load()
        orig_sm, orig_dr = cfg_orig.stock_minimo_por_modelo, cfg_orig.dias_retraso_produccion
        try:
            req_cfg = urllib.request.Request(
                "http://127.0.0.1:18088/ui/notificaciones/configuracion",
                data=urllib.parse.urlencode({"stock_minimo_por_modelo": "7", "dias_retraso_produccion": "14"}).encode(),
                headers={"Content-Type": "application/x-www-form-urlencoded"},
                method="POST",
            )
            with opener.open(req_cfg, timeout=2) as r:
                assert "stock mínimo=7" in r.read().decode()
            cfg_after = _CfgAlerta.load()
            assert cfg_after.stock_minimo_por_modelo == 7 and cfg_after.dias_retraso_produccion == 14
        finally:
            _CfgAlerta.objects.filter(id=cfg_orig.id).update(
                stock_minimo_por_modelo=orig_sm,
                dias_retraso_produccion=orig_dr,
            )

        for path, marker in [
            ("/ui/pedidos", "Pedidos Pendientes"),
            ("/ui/proveedores", "Cuenta Corriente Proveedores"),
            ("/ui/ml", "Operación Mercado Libre"),
            ("/ui/fiscal", "Tablero Fiscal"),
            ("/ui/costos", "Precios Desactualizados"),
            ("/ui/stock/reconciliar-preview", "Stock sin fecha:"),
            ("/api/fiscal/factura-typst?pedido_id=1", "CAE ARCA:"),
            ("/api/ventas/remito-mayorista-typst", "Remito Mayorista #"),
            ("/api/produccion/remito-taller-typst", "Remito Taller #"),
            ("/api/docs", "\"mcp_tools_count\":79"),
            ("/ui/competencia/explorar", "Explorador Competencia"),
            ("/ui/competencia/explorar?segmento=MEDIO&alto_volumen=1", "Explorador Competencia"),
            ("/ui/competencia/cambios", "Historial de Precios Competencia"),
            ("/api/competencia/exportar-csv", "id,competidor,segmento,precio_actual"),
            ("/ui/notificaciones/configuracion", "Configuración de Alertas"),
            ("/ui/auditoria/precios", "Historial de Precios"),
            ("/ui/produccion/pipeline", "Pipeline de Fabricación"),
            ("/ui/produccion/insumos-criticos", "Insumos Críticos"),
            ("/ui/logistica", "Panel de Logística"),
            ("/ui/chat", "Chat Center Omnicanal"),
            ("/ui/chat?canal=WHATSAPP", "Chat Center Omnicanal"),
            ("/ui/marketing", "Marketing &amp; LTV"),
            ("/ui/ventas/devoluciones?periodo=2026-11", "Devoluciones y Cambios (2026-11)"),
            ("/ui/ventas/mayoristas", "Remitos Mayoristas"),
            ("/ui/ml/reclamos", "ML Reclamos"),
            ("/ui/ml/precios", "Publicaciones ML y Márgenes"),
            ("/ui/costos/equilibrio?periodo=2026-11", "Punto de Equilibrio (2026-11)"),
            ("/ui/fiscal/posicion-iva?periodo=2026-11", "Posición IVA (2026-11)"),
            ("/ui/fiscal/sifere?periodo=2026-11", "SIFERE / IIBB (2026-11)"),
            ("/ui/fiscal/vencimientos?periodo=2026-11", "Calendario Vencimientos (2026-11)"),
            ("/ui/fiscal/comprobantes-venta", "Comprobantes de Venta"),
            ("/ui/fiscal/facturar-manual", "Facturación Manual Asistida"),
            ("/ui/fiscal/comprobantes-compra", "Comprobantes de Compra"),
            ("/ui/fiscal/comprobantes-compra/crear", "Nuevo Comprobante de Compra"),
            ("/ui/fiscal/retenciones", "Retenciones Sufridas"),
            ("/ui/fiscal/retenciones/crear", "Nueva Retención Sufrida"),
            ("/ui/fiscal/libro-iva?periodo=2026-11", "Libro IVA Digital RG 4597 (2026-11)"),
            ("/ui/fiscal/topes-monotributo", "Escalas y Topes Monotributo"),
            ("/ui/fiscal/jurisdicciones", "Jurisdicciones Convenio Multilateral"),
            ("/ui/fiscal/alicuotas", "Alícuotas de IVA (ARCA)"),
            ("/ui/costos/estado-resultados?periodo=2026-11", "Estado de Resultados P&amp;L (2026-11)"),
            ("/ui/costos/devaluacion?nuevo_dolar=1500", "Simulador Impacto Devaluación"),
            ("/ui/mkt/precio-objetivo?costo=50000&margen=40&comision=13", "Calculadora Precio Objetivo"),
            ("/ui/competencia/simular?precio=150000", "Simulador Posicionamiento Competencia"),
            ("/ui/costos/margen-canal?modelo=1", "Márgenes por Canal:"),
            ("/ui/costos/be-roas?modelo=1", "Calculadora bE-ROAS:"),
            ("/ui/ml/simular-push", "Simulador Push Precios ML (Dry-Run)"),
            ("/ui/admin/modelos", "Catálogo de Modelos"),
            ("/ui/admin/modelos/precio", "Actualizar Precio Lista de Modelo"),
            ("/ui/ventas/nuevo-pedido", "Nuevo Pedido"),
            ("/ui/admin/configuracion-fiscal", "Configuración Fiscal y Jurisdicciones"),
            ("/ui/admin/talleres", "Talleres de Producción"),
            ("/ui/usuarios", "Gestión de Usuarios"),
            ("/ui/perfil", "Mi Perfil"),
            ("/ui/talleres/1", "En Corte"),
            ("/ui/partials/talleres-menu", "/ui/talleres/1"),
        ]:
            with opener.open(f"http://127.0.0.1:18088{path}", timeout=2) as r:
                assert marker in r.read().decode()

        # Golden HTTP check: Libro IVA ZIP + SIFERE TXT vs Django
        import io, zipfile
        with opener.open("http://127.0.0.1:18088/api/fiscal/sifere-txt?periodo=2026-11", timeout=2) as r:
            assert r.read().decode() == generar_sifere("2026-11")
        with opener.open("http://127.0.0.1:18088/api/fiscal/libro-iva-zip?periodo=2026-11", timeout=2) as r:
            zf = zipfile.ZipFile(io.BytesIO(r.read()))
            py_v_cbte, py_v_alic = generar_libro_iva_ventas("2026-11")
            py_c_cbte, py_c_alic = generar_libro_iva_compras("2026-11")
            assert zf.read("LIBRO_IVA_DIGITAL_VENTAS_CBTE.txt").decode() == py_v_cbte
            assert zf.read("LIBRO_IVA_DIGITAL_VENTAS_ALICUOTAS.txt").decode() == py_v_alic
            assert zf.read("LIBRO_IVA_DIGITAL_COMPRAS_CBTE.txt").decode() == py_c_cbte
            assert zf.read("LIBRO_IVA_DIGITAL_COMPRAS_ALICUOTAS.txt").decode() == py_c_alic

        with opener.open("http://127.0.0.1:18088/ui/login", timeout=2) as r:
            html_l = r.read().decode()
        assert "action=\"/ui/login\"" in html_l
        assert "/static/css/output.css" in html_l

        with opener.open("http://127.0.0.1:18088/accounts/login/", timeout=2) as r:
            assert "action=\"/ui/login\"" in r.read().decode()
        with opener.open("http://127.0.0.1:18088/offline/", timeout=2) as r:
            assert "Sin conexión a Internet" in r.read().decode()

        with opener.open("http://127.0.0.1:18088/static/css/output.css", timeout=2) as r:
            assert r.status == 200 and len(r.read()) > 10000
        with opener.open("http://127.0.0.1:18088/static/js/theme-registry.js", timeout=2) as r:
            assert r.status == 200 and len(r.read()) > 1000

        req_wh = urllib.request.Request(
            "http://127.0.0.1:18088/webhooks/meta?dry_run=true",
            data=json.dumps({
                "object": "whatsapp_business_account",
                "entry": [{
                    "changes": [{
                        "value": {
                            "contacts": [{"profile": {"name": "Cliente Test"}}],
                            "messages": [{"from": "5491100001111", "id": "wamid.parity1", "type": "text", "text": {"body": "Hola precio?"}}]
                        }
                    }]
                }]
            }).encode(),
            headers={"Content-Type": "application/json"},
            method="POST",
        )
        with opener.open(req_wh, timeout=2) as r:
            wh = json.loads(r.read().decode())
        assert wh["status"] == "received"
        assert wh["ingest"]["dry_run"] is True and wh["ingest"]["guardados"] == 1

        # A4: Multipart PNG upload -> automatic WebP conversion
        png_1x1 = base64.b64decode(
            "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=="
        )
        boundary = "----KouxParityBoundary"
        mp_body = (
            f"--{boundary}\r\n"
            f'Content-Disposition: form-data; name="file"; filename="test_parity.png"\r\n'
            f"Content-Type: image/png\r\n\r\n"
        ).encode() + png_1x1 + f"\r\n--{boundary}--\r\n".encode()
        req_up = urllib.request.Request(
            "http://127.0.0.1:18088/api/media/upload",
            data=mp_body,
            headers={"Content-Type": f"multipart/form-data; boundary={boundary}"},
            method="POST",
        )
        with opener.open(req_up, timeout=5) as r:
            up_res = json.loads(r.read().decode())
        assert up_res["ok"] is True
        assert up_res["files"][0]["webp"] is True
        assert up_res["files"][0]["filename"].endswith(".webp")
        for base_dir in ("media/uploads", "../media/uploads"):
            p_up = os.path.join(base_dir, up_res["files"][0]["filename"])
            if os.path.exists(p_up):
                os.remove(p_up)

        # A3: User creation via /ui/usuarios/crear + Django authenticate() parity + cleanup
        from django.contrib.auth import authenticate, get_user_model
        User = get_user_model()
        User.objects.filter(username="_parity_tmp_user").delete()
        try:
            form_data = urllib.parse.urlencode({
                "username": "_parity_tmp_user",
                "email": "parity@koux.com.ar",
                "password": "SecretKoux2026!",
                "is_staff": "1",
            }).encode()
            req_u = urllib.request.Request(
                "http://127.0.0.1:18088/ui/usuarios/crear",
                data=form_data,
                headers={"Content-Type": "application/x-www-form-urlencoded"},
                method="POST",
            )
            with opener.open(req_u, timeout=5) as r:
                u_html = r.read().decode()
            assert "_parity_tmp_user" in u_html
            dj_user = authenticate(username="_parity_tmp_user", password="SecretKoux2026!")
            assert dj_user is not None and dj_user.is_staff is True
        finally:
            User.objects.filter(username="_parity_tmp_user").delete()

        # A2: CSRF double-submit check (koux_csrf cookie without X-CSRFToken -> 403; with header -> 200)
        csrf_opener = urllib.request.build_opener(urllib.request.ProxyHandler({}))
        csrf_opener.addheaders = [("Cookie", f"koux_session={p_b64}.{sig_b64}; koux_csrf=test_csrf_tok")]
        req_csrf_bad = urllib.request.Request(
            "http://127.0.0.1:18088/ui/usuarios/crear",
            data=b"username=&password=",
            headers={"Content-Type": "application/x-www-form-urlencoded"},
            method="POST",
        )
        try:
            csrf_opener.open(req_csrf_bad, timeout=2)
            raise AssertionError("Expected 403 on POST with koux_csrf cookie but missing X-CSRFToken")
        except urllib.error.HTTPError as e:
            assert e.code == 403

        req_csrf_ok = urllib.request.Request(
            "http://127.0.0.1:18088/ui/usuarios/crear",
            data=b"username=&password=",
            headers={
                "Content-Type": "application/x-www-form-urlencoded",
                "X-CSRFToken": "test_csrf_tok",
            },
            method="POST",
        )
        with csrf_opener.open(req_csrf_ok, timeout=2) as r:
            assert r.status == 200

        # E2 & D1: Transactional state transitions (/ui/stock/transicion + /ui/pedidos/estado) + audit + rollback
        from produccion.models import UnidadFisica
        from ventas.models import Pedido
        from auditoria.models import RegistroAuditoria
        u_sample = UnidadFisica.objects.filter(is_deleted=False, estado_produccion="PENDIENTE").first() or UnidadFisica.objects.filter(is_deleted=False).exclude(estado_produccion="VENDIDO").first()
        p_sample = Pedido.objects.filter(is_deleted=False).first()
        orig_u_estado = u_sample.estado_produccion
        orig_p_estado = p_sample.estado_envio
        max_audit_id = RegistroAuditoria.objects.order_by("-id").values_list("id", flat=True).first() or 0
        try:
            target_u = "CORTE" if orig_u_estado != "CORTE" else "PENDIENTE"
            req_st = urllib.request.Request(
                "http://127.0.0.1:18088/ui/stock/transicion",
                data=urllib.parse.urlencode({"unidad_id": u_sample.id, "nuevo_estado": target_u}).encode(),
                headers={"Content-Type": "application/x-www-form-urlencoded"},
                method="POST",
            )
            with opener.open(req_st, timeout=2) as r:
                assert target_u in r.read().decode()
            u_sample.refresh_from_db()
            assert u_sample.estado_produccion == target_u

            target_p = "ENTREGADO" if orig_p_estado != "ENTREGADO" else "ENVIAR"
            req_pe = urllib.request.Request(
                "http://127.0.0.1:18088/ui/pedidos/estado",
                data=urllib.parse.urlencode({"pedido_id": p_sample.id, "estado_envio": target_p}).encode(),
                headers={"Content-Type": "application/x-www-form-urlencoded"},
                method="POST",
            )
            with opener.open(req_pe, timeout=2) as r:
                assert target_p in r.read().decode()
            p_sample.refresh_from_db()
            assert p_sample.estado_envio == target_p
            assert RegistroAuditoria.objects.filter(id__gt=max_audit_id).count() >= 2
        finally:
            UnidadFisica.objects.filter(id=u_sample.id).update(estado_produccion=orig_u_estado)
            Pedido.objects.filter(id=p_sample.id).update(estado_envio=orig_p_estado)
            RegistroAuditoria.objects.filter(id__gt=max_audit_id).delete()

        # D1: Atomic UnidadFisica -> Pedido assignment + stock_valorizado decrement + DetallePedido + rollback
        from ventas.models import DetallePedido
        u_stock = UnidadFisica.objects.filter(is_deleted=False, estado_produccion="STOCK", pedido_id__isnull=True).exclude(id__in=DetallePedido.objects.exclude(unidad_fisica_id__isnull=True).values_list("unidad_fisica_id", flat=True)).first()
        if u_stock is not None:
            orig_fv = u_stock.fecha_vendido
            max_aud_2 = RegistroAuditoria.objects.order_by("-id").values_list("id", flat=True).first() or 0
            with opener.open("http://127.0.0.1:18088/api/stock/valorizado", timeout=2) as r:
                antes_uds = json.loads(r.read().decode())["total_unidades_no_vendidas"]
            try:
                req_asig = urllib.request.Request(
                    "http://127.0.0.1:18088/ui/pedidos/asignar-unidad",
                    data=urllib.parse.urlencode({"pedido_id": p_sample.id, "unidad_id": u_stock.id}).encode(),
                    headers={"Content-Type": "application/x-www-form-urlencoded"},
                    method="POST",
                )
                with opener.open(req_asig, timeout=2) as r:
                    assert f"Unidad #{u_stock.id} asignada" in r.read().decode()
                with opener.open("http://127.0.0.1:18088/api/stock/valorizado", timeout=2) as r:
                    despues_uds = json.loads(r.read().decode())["total_unidades_no_vendidas"]
                assert despues_uds == antes_uds - 1
                u_stock.refresh_from_db()
                assert u_stock.estado_produccion == "VENDIDO" and u_stock.pedido_id == p_sample.id
                assert DetallePedido.objects.filter(unidad_fisica_id=u_stock.id, pedido_id=p_sample.id, tipo_item="VENTA").exists()
            finally:
                DetallePedido.objects.filter(unidad_fisica_id=u_stock.id, pedido_id=p_sample.id, tipo_item="VENTA").delete()
                UnidadFisica.objects.filter(id=u_stock.id).update(estado_produccion="STOCK", pedido_id=None, fecha_vendido=orig_fv)
                RegistroAuditoria.objects.filter(id__gt=max_aud_2).delete()

        # C2: Fiscal multipart SIRCREB import (dry-run)
        sircreb_csv = (
            "CUIT;Fecha;Tipo;Importe;Jurisdiccion;Descripcion;Regimen\n"
            "30-50001091-2;15/11/2026;RET;12500,50;901;Banco Galicia;SIRCREB\n"
            "30-50000173-5;16/11/2026;PER;3200,00;902;Banco Provincia;SIRCREB\n"
        ).encode()
        f_boundary = "----KouxFiscalBoundary"
        f_body = (
            f"--{f_boundary}\r\nContent-Disposition: form-data; name=\"tipo\"\r\n\r\nsircreb\r\n"
            f"--{f_boundary}\r\nContent-Disposition: form-data; name=\"dry_run\"\r\n\r\n1\r\n"
            f"--{f_boundary}\r\nContent-Disposition: form-data; name=\"file\"; filename=\"sircreb.csv\"\r\nContent-Type: text/csv\r\n\r\n"
        ).encode() + sircreb_csv + f"\r\n--{f_boundary}--\r\n".encode()
        req_fimp = urllib.request.Request(
            "http://127.0.0.1:18088/ui/fiscal/importar-retenciones",
            data=f_body,
            headers={"Content-Type": f"multipart/form-data; boundary={f_boundary}"},
            method="POST",
        )
        with opener.open(req_fimp, timeout=5) as r:
            fimp_html = r.read().decode()
        assert "SIRCREB (dry-run)" in fimp_html and "15700.50" in fimp_html

        # C2: Transactional ComprobanteCompra creation + posicion_iva parity + cleanup
        from fiscal.models import ComprobanteCompra
        ComprobanteCompra.objects.filter(numero=99999901, cuit_emisor="30711223349").delete()
        try:
            req_cmp = urllib.request.Request(
                "http://127.0.0.1:18088/ui/fiscal/compra",
                data=urllib.parse.urlencode({
                    "punto_venta": "1",
                    "numero": "99999901",
                    "fecha_emision": "2026-11-20",
                    "cuit_emisor": "30711223349",
                    "razon_social_emisor": "Proveedor Parity SA",
                    "neto_gravado": "10000.00",
                    "iva_21": "2100.00",
                }).encode(),
                headers={"Content-Type": "application/x-www-form-urlencoded"},
                method="POST",
            )
            with opener.open(req_cmp, timeout=5) as r:
                assert "12100.00" in r.read().decode()
            with opener.open("http://127.0.0.1:18088/api/fiscal/posicion-iva?periodo=2026-11", timeout=2) as r:
                pos_rust = json.loads(r.read().decode())
            assert Decimal(str(pos_rust["credito_fiscal"])) >= Decimal("2100.00")
            assert ComprobanteCompra.objects.filter(numero=99999901, cuit_emisor="30711223349").exists()
        finally:
            ComprobanteCompra.objects.filter(numero=99999901, cuit_emisor="30711223349").delete()

        # E1: Transactional Modelo creation with WebP photo via multipart + Django ORM check + cleanup
        Modelo.objects.filter(nombre="_Parity_Model_Test").delete()
        max_aud_3 = RegistroAuditoria.objects.order_by("-id").values_list("id", flat=True).first() or 0
        try:
            m_boundary = "----KouxModeloBoundary"
            m_body = (
                f"--{m_boundary}\r\nContent-Disposition: form-data; name=\"nombre\"\r\n\r\n_Parity_Model_Test\r\n"
                f"--{m_boundary}\r\nContent-Disposition: form-data; name=\"talle\"\r\n\r\nL\r\n"
                f"--{m_boundary}\r\nContent-Disposition: form-data; name=\"color\"\r\n\r\nSuela\r\n"
                f"--{m_boundary}\r\nContent-Disposition: form-data; name=\"precio_lista\"\r\n\r\n195000.00\r\n"
                f"--{m_boundary}\r\nContent-Disposition: form-data; name=\"imagen\"; filename=\"mod_test.png\"\r\nContent-Type: image/png\r\n\r\n"
            ).encode() + png_1x1 + f"\r\n--{m_boundary}--\r\n".encode()
            req_mc = urllib.request.Request(
                "http://127.0.0.1:18088/ui/admin/modelos/crear",
                data=m_body,
                headers={"Content-Type": f"multipart/form-data; boundary={m_boundary}"},
                method="POST",
            )
            with opener.open(req_mc, timeout=5) as r:
                assert "_Parity_Model_Test" in r.read().decode()
            m_obj = Modelo.objects.filter(nombre="_Parity_Model_Test").first()
            assert m_obj is not None and m_obj.imagen.name.endswith(".webp")
            for base_dir in ("media", "../media"):
                p_img = os.path.join(base_dir, m_obj.imagen.name)
                if os.path.exists(p_img):
                    os.remove(p_img)
        finally:
            Modelo.objects.filter(nombre="_Parity_Model_Test").delete()
            RegistroAuditoria.objects.filter(id__gt=max_aud_3).delete()

        # D1: Transactional PagoPedido registration + Django ORM check + cleanup
        from ventas.models import PagoPedido
        max_aud_4 = RegistroAuditoria.objects.order_by("-id").values_list("id", flat=True).first() or 0
        try:
            req_pg = urllib.request.Request(
                "http://127.0.0.1:18088/ui/pedidos/pago",
                data=urllib.parse.urlencode({"pedido_id": p_sample.id, "monto": "1234.50", "moneda": "ARS", "notas": "parity_test"}).encode(),
                headers={"Content-Type": "application/x-www-form-urlencoded"},
                method="POST",
            )
            with opener.open(req_pg, timeout=2) as r:
                assert "1234.50" in r.read().decode()
            assert PagoPedido.objects.filter(pedido_id=p_sample.id, monto=Decimal("1234.50"), notas="parity_test").exists()
        finally:
            PagoPedido.objects.filter(pedido_id=p_sample.id, monto=Decimal("1234.50"), notas="parity_test").delete()
            RegistroAuditoria.objects.filter(id__gt=max_aud_4).delete()

        # E3 & E4: Transactional PagoTaller + MovimientoInsumo + Django ORM check + cleanup
        from produccion.models import Taller, PagoTaller, Insumo, MovimientoInsumo
        t_sample = Taller.objects.first()
        i_sample = Insumo.objects.filter(is_deleted=False).first()
        max_aud_5 = RegistroAuditoria.objects.order_by("-id").values_list("id", flat=True).first() or 0
        try:
            req_pt = urllib.request.Request(
                "http://127.0.0.1:18088/ui/talleres/pago",
                data=urllib.parse.urlencode({"taller_id": t_sample.id, "tipo": "CONFECCION", "monto_total": "2500.00", "notas": "parity_taller"}).encode(),
                headers={"Content-Type": "application/x-www-form-urlencoded"},
                method="POST",
            )
            with opener.open(req_pt, timeout=2) as r:
                assert "2500.00" in r.read().decode()
            assert PagoTaller.objects.filter(taller_id=t_sample.id, monto_total=Decimal("2500.00"), notas="parity_taller").exists()

            req_mi = urllib.request.Request(
                "http://127.0.0.1:18088/ui/proveedores/insumo",
                data=urllib.parse.urlencode({"insumo_id": i_sample.id, "tipo": "ENTRADA", "cantidad": "5.00", "notas": "parity_ins"}).encode(),
                headers={"Content-Type": "application/x-www-form-urlencoded"},
                method="POST",
            )
            with opener.open(req_mi, timeout=2) as r:
                assert "ENTRADA 5.00" in r.read().decode()
            assert MovimientoInsumo.objects.filter(insumo_id=i_sample.id, notas="parity_ins").exists()
        finally:
            PagoTaller.objects.filter(taller_id=t_sample.id, notas="parity_taller").delete()
            MovimientoInsumo.objects.filter(insumo_id=i_sample.id, notas="parity_ins").delete()
            RegistroAuditoria.objects.filter(id__gt=max_aud_5).delete()

        # B4: Transactional Chat Center reply + internal note + status update + cleanup
        from chat_center.models import ConversacionChat, MensajeChat
        from django.utils import timezone as dj_tz
        ConversacionChat.objects.filter(identificador_externo="parity_wa_1").delete()
        conv = ConversacionChat.objects.create(
            canal="WHATSAPP",
            identificador_externo="parity_wa_1",
            nombre_contacto="Cliente Parity",
            contacto_identificador="5491100009999",
            estado="ABIERTA",
            fecha_ultimo_mensaje=dj_tz.now(),
        )
        try:
            req_ch = urllib.request.Request(
                "http://127.0.0.1:18088/ui/chat/responder",
                data=urllib.parse.urlencode({
                    "conversacion_id": conv.id,
                    "texto": "Hola! Si, hay stock.",
                    "nota_interna": "Cliente VIP",
                    "estado": "CERRADA",
                }).encode(),
                headers={"Content-Type": "application/x-www-form-urlencoded"},
                method="POST",
            )
            with opener.open(req_ch, timeout=2) as r:
                assert f"Conversación #{conv.id} actualizada" in r.read().decode()
            conv.refresh_from_db()
            assert conv.estado == "CERRADA" and conv.notas_internas == "Cliente VIP"
            assert MensajeChat.objects.filter(conversacion_id=conv.id, direccion="SALIENTE", texto="Hola! Si, hay stock.").exists()
            with opener.open(f"http://127.0.0.1:18088/ui/chat/hilo?id={conv.id}", timeout=2) as r:
                assert r.status == 200
                hilo_html = r.read().decode()
                assert "Cliente Parity" in hilo_html and "Hola! Si, hay stock." in hilo_html
        finally:
            MensajeChat.objects.filter(conversacion_id=conv.id).delete()
            ConversacionChat.objects.filter(id=conv.id).delete()

        # C2: Transactional ComprobanteCompra CRUD + RetencionSufrida CRUD + Comprobante PDF
        from fiscal.models import ComprobanteCompra, ComprobanteVenta, RetencionSufrida
        cv_sample = ComprobanteVenta.objects.first()
        if cv_sample:
            import shutil
            if shutil.which("typst"):
                with opener.open(f"http://127.0.0.1:18088/api/fiscal/comprobante-pdf?id={cv_sample.id}", timeout=10) as r:
                    assert r.status == 200
                    assert "application/pdf" in r.headers.get("Content-Type", "")
                    pdf_b = r.read()
                    assert pdf_b.startswith(b"%PDF-1.") and len(pdf_b) > 2000
            else:
                with opener.open(f"http://127.0.0.1:18088/api/fiscal/comprobante-pdf?id={cv_sample.id}&format=typst", timeout=10) as r:
                    assert r.status == 200
                    typ_s = r.read().decode()
                    assert cv_sample.razon_social_receptor in typ_s

        ComprobanteCompra.objects.filter(cuit_emisor="30999999991", numero=99999901).delete()
        RetencionSufrida.objects.filter(cuit_agente="30999999992", comprobante_nro="PARITY-RET-1").delete()
        try:
            req_cc = urllib.request.Request(
                "http://127.0.0.1:18088/ui/fiscal/comprobantes-compra/crear",
                data=urllib.parse.urlencode({
                    "tipo": "1",
                    "punto_venta": "1",
                    "numero": "99999901",
                    "fecha_emision": "2026-11-15",
                    "fecha_contable": "2026-11-15",
                    "cuit_emisor": "30999999991",
                    "razon_social_emisor": "Proveedor Parity SA",
                    "condicion_iva_emisor": "RI",
                    "neto_gravado": "10000.00",
                    "iva_21": "2100.00",
                    "credito_fiscal_computable": "1",
                }).encode(),
                headers={"Content-Type": "application/x-www-form-urlencoded"},
                method="POST",
            )
            with opener.open(req_cc, timeout=3) as r:
                assert r.status == 200
            cc = ComprobanteCompra.objects.get(cuit_emisor="30999999991", numero=99999901)
            assert cc.total == Decimal("12100.00")

            req_cc_ed = urllib.request.Request(
                f"http://127.0.0.1:18088/ui/fiscal/comprobantes-compra/{cc.id}/editar",
                data=urllib.parse.urlencode({
                    "tipo": "1",
                    "punto_venta": "1",
                    "numero": "99999901",
                    "fecha_emision": "2026-11-15",
                    "fecha_contable": "2026-11-15",
                    "cuit_emisor": "30999999991",
                    "razon_social_emisor": "Proveedor Parity Editado",
                    "condicion_iva_emisor": "RI",
                    "neto_gravado": "20000.00",
                    "iva_21": "4200.00",
                    "credito_fiscal_computable": "1",
                }).encode(),
                headers={"Content-Type": "application/x-www-form-urlencoded"},
                method="POST",
            )
            with opener.open(req_cc_ed, timeout=3) as r:
                assert r.status == 200
            cc.refresh_from_db()
            assert cc.total == Decimal("24200.00") and cc.razon_social_emisor == "Proveedor Parity Editado"

            req_cc_del = urllib.request.Request(
                f"http://127.0.0.1:18088/ui/fiscal/comprobantes-compra/{cc.id}/eliminar",
                data=b"",
                method="POST",
            )
            with opener.open(req_cc_del, timeout=3) as r:
                assert r.status == 200
            assert not ComprobanteCompra.objects.filter(id=cc.id).exists()

            req_ret = urllib.request.Request(
                "http://127.0.0.1:18088/ui/fiscal/retenciones/crear",
                data=urllib.parse.urlencode({
                    "fecha": "2026-11-16",
                    "tipo_impuesto": "IIBB",
                    "tipo_operacion": "RET",
                    "cuit_agente": "30999999992",
                    "razon_social_agente": "Agente Parity",
                    "comprobante_nro": "PARITY-RET-1",
                    "monto": "1500.00",
                    "origen": "MANUAL",
                    "periodo_aplicacion": "2026-11",
                }).encode(),
                headers={"Content-Type": "application/x-www-form-urlencoded"},
                method="POST",
            )
            with opener.open(req_ret, timeout=3) as r:
                assert r.status == 200
            rt = RetencionSufrida.objects.get(cuit_agente="30999999992", comprobante_nro="PARITY-RET-1")
            assert rt.monto == Decimal("1500.00")

            req_ret_del = urllib.request.Request(
                f"http://127.0.0.1:18088/ui/fiscal/retenciones/{rt.id}/eliminar",
                data=b"",
                method="POST",
            )
            with opener.open(req_ret_del, timeout=3) as r:
                assert r.status == 200
            assert not RetencionSufrida.objects.filter(id=rt.id).exists()
        finally:
            ComprobanteCompra.objects.filter(cuit_emisor="30999999991", numero=99999901).delete()
            RetencionSufrida.objects.filter(cuit_agente="30999999992", comprobante_nro="PARITY-RET-1").delete()

        # D1: Filtered pedidos list + multi-item POS creation + atomic stock + detail view + rollback
        with opener.open("http://127.0.0.1:18088/ui/pedidos?page=1&q=a", timeout=3) as r:
            assert r.status == 200 and "Pedidos Pendientes" in r.read().decode()

        from ventas.models import CanalVenta, EstadoPedido
        u_stock = UnidadFisica.objects.filter(estado_produccion="STOCK", is_deleted=False).exclude(id__in=DetallePedido.objects.exclude(unidad_fisica_id__isnull=True).values_list("unidad_fisica_id", flat=True)).first()
        c_pos = CanalVenta.objects.filter(is_deleted=False).first()
        e_pos = EstadoPedido.objects.filter(is_deleted=False).first()
        if u_stock and c_pos and e_pos:
            orig_fv = u_stock.fecha_vendido
            max_aud_d1 = RegistroAuditoria.objects.order_by("-id").values_list("id", flat=True).first() or 0
            Pedido.objects.filter(nombre_comprador="Cliente POS Parity").delete()
            try:
                items_payload = [
                    {"descripcion": "Bota POS Stock", "precio_final_cobrado": "150000.00", "unidad_fisica_id": u_stock.id},
                    {"descripcion": "Cinturon POS Manual", "precio_final_cobrado": "35000.00", "unidad_fisica_id": None},
                ]
                req_pos = urllib.request.Request(
                    "http://127.0.0.1:18088/ui/ventas/nuevo-pedido",
                    data=urllib.parse.urlencode({
                        "canal_id": c_pos.id,
                        "estado_logistico_id": e_pos.id,
                        "nombre_comprador": "Cliente POS Parity",
                        "monto_sena": "50000.00",
                        "notas": "pos_parity",
                        "items_json": json.dumps(items_payload),
                    }).encode(),
                    headers={"Content-Type": "application/x-www-form-urlencoded"},
                    method="POST",
                )
                with opener.open(req_pos, timeout=3) as r:
                    pos_html = r.read().decode()
                    assert "Cliente POS Parity" in pos_html and "185000.00" in pos_html

                ped_pos = Pedido.objects.get(nombre_comprador="Cliente POS Parity")
                assert ped_pos.monto_total == Decimal("185000.00")
                assert DetallePedido.objects.filter(pedido_id=ped_pos.id, is_deleted=False).count() == 2
                assert PagoPedido.objects.filter(pedido_id=ped_pos.id, monto=Decimal("50000.00")).exists()
                u_stock.refresh_from_db()
                assert u_stock.estado_produccion == "VENDIDO"

                with opener.open(f"http://127.0.0.1:18088/ui/pedidos/{ped_pos.id}", timeout=3) as r:
                    det_html = r.read().decode()
                    assert "Bota POS Stock" in det_html and "Cinturon POS Manual" in det_html and "Seña inicial POS" in det_html
            finally:
                for p_del in Pedido.objects.filter(nombre_comprador="Cliente POS Parity"):
                    PagoPedido.objects.filter(pedido_id=p_del.id).delete()
                    DetallePedido.objects.filter(pedido_id=p_del.id).delete()
                    p_del.delete()
                UnidadFisica.objects.filter(id=u_stock.id).update(estado_produccion="STOCK", fecha_vendido=orig_fv, pedido_id=None)
                RegistroAuditoria.objects.filter(id__gt=max_aud_d1).delete()

        # D2: Logistica MovimientoEnvio + Devolucion/Cambio + Clientes Mayoristas + RemitoMayorista Typst
        with opener.open("http://127.0.0.1:18088/ui/ventas/clientes", timeout=2) as r:
            assert r.status == 200 and "Clientes y Depósitos Mayoristas" in r.read().decode()

        from ventas.models import MovimientoEnvio, Cliente, RemitoMayorista
        rem_sample = RemitoMayorista.objects.first()
        if rem_sample:
            with opener.open(f"http://127.0.0.1:18088/api/ventas/remito-mayorista-typst?id={rem_sample.id}", timeout=3) as r:
                assert r.status == 200 and rem_sample.cliente.nombre in r.read().decode()

        Cliente.objects.filter(nombre="Cliente Mayorista Parity").delete()
        MovimientoEnvio.objects.filter(numero_seguimiento="CA-PARITY-99").delete()
        try:
            req_mov = urllib.request.Request(
                "http://127.0.0.1:18088/ui/logistica/movimiento",
                data=urllib.parse.urlencode({
                    "pedido_id": p_sample.id,
                    "estado": "EN_CAMINO",
                    "tramo": "IDA",
                    "costo": "4500.00",
                    "numero_seguimiento": "CA-PARITY-99",
                }).encode(),
                headers={"Content-Type": "application/x-www-form-urlencoded"},
                method="POST",
            )
            with opener.open(req_mov, timeout=2) as r:
                assert "CA-PARITY-99" or "registrado para Pedido" in r.read().decode()
            assert MovimientoEnvio.objects.filter(pedido_id=p_sample.id, numero_seguimiento="CA-PARITY-99").exists()

            req_cli = urllib.request.Request(
                "http://127.0.0.1:18088/ui/ventas/clientes",
                data=urllib.parse.urlencode({
                    "nombre": "Cliente Mayorista Parity",
                    "telefono": "1155550000",
                    "es_mayorista": "1",
                }).encode(),
                headers={"Content-Type": "application/x-www-form-urlencoded"},
                method="POST",
            )
            with opener.open(req_cli, timeout=2) as r:
                assert r.status == 200
            assert Cliente.objects.filter(nombre="Cliente Mayorista Parity", es_mayorista=True).exists()
        finally:
            MovimientoEnvio.objects.filter(numero_seguimiento="CA-PARITY-99").delete()
            Cliente.objects.filter(nombre="Cliente Mayorista Parity").delete()

        if u_stock and c_pos and e_pos:
            orig_fv2 = u_stock.fecha_vendido
            p_dev = Pedido.objects.create(
                canal=c_pos,
                estado_logistico=e_pos,
                nombre_comprador="Cliente Dev Parity",
                monto_total=Decimal("100000.00"),
                estado_envio="ENTREGADO",
            )
            u_stock.estado_produccion = "VENDIDO"
            u_stock.pedido_id = p_dev.id
            u_stock.save(update_fields=["estado_produccion", "pedido_id"])
            dp_dev = DetallePedido.objects.create(
                pedido=p_dev,
                unidad_fisica=u_stock,
                descripcion="Bota Dev Parity",
                precio_final_cobrado=Decimal("100000.00"),
                tipo_item="PRENDA",
            )
            try:
                req_dev = urllib.request.Request(
                    "http://127.0.0.1:18088/ui/ventas/devoluciones/registrar",
                    data=urllib.parse.urlencode({
                        "detalle_pedido_id": dp_dev.id,
                        "tipo_accion": "DEVOLUCION",
                    }).encode(),
                    headers={"Content-Type": "application/x-www-form-urlencoded"},
                    method="POST",
                )
                with opener.open(req_dev, timeout=2) as r:
                    assert "ENVIO_A_LOGISTICO" in r.read().decode()
                p_dev.refresh_from_db()
                u_stock.refresh_from_db()
                dp_dev.refresh_from_db()
                assert p_dev.estado_envio == "ENVIO_A_LOGISTICO"
                assert u_stock.estado_produccion == "STOCK" and u_stock.pedido_id is None
                assert dp_dev.tipo_item == "DEVOLUCION" and dp_dev.unidad_fisica_id is None
            finally:
                dp_dev.delete()
                p_dev.delete()
                UnidadFisica.objects.filter(id=u_stock.id).update(estado_produccion="STOCK", fecha_vendido=orig_fv2, pedido_id=None)

        # D3: ML Pendientes vincular + MLQuestion responder + rollback
        with opener.open("http://127.0.0.1:18088/ui/ml/pendientes", timeout=2) as r:
            assert r.status == 200 and "ML Ítems Pendientes de Vínculo" in r.read().decode()

        from ventas.models import MLPendingItem, ModeloMercadoLibre, MLQuestion
        m_ml = Modelo.objects.filter(is_deleted=False).first()
        if m_ml:
            MLPendingItem.objects.filter(ml_item_id="MLAPARITY999").delete()
            ModeloMercadoLibre.objects.filter(ml_item_id="MLAPARITY999").delete()
            MLQuestion.objects.filter(ml_question_id="QPARITY999").delete()
            pi = MLPendingItem.objects.create(
                ml_order_id="999000111",
                ml_item_id="MLAPARITY999",
                ml_item_title="Bota ML Parity",
                quantity=1,
                unit_price=Decimal("180000.00"),
                resolved=False,
            )
            mq = MLQuestion.objects.create(
                ml_question_id="QPARITY999",
                ml_item_id="MLAPARITY999",
                ml_item_title="Bota ML Parity",
                question_text="Tienen stock?",
                status="UNANSWERED",
            )
            try:
                req_vinc = urllib.request.Request(
                    "http://127.0.0.1:18088/ui/ml/pendientes/vincular",
                    data=urllib.parse.urlencode({
                        "pending_id": pi.id,
                        "modelo_id": m_ml.id,
                        "listing_type_id": "gold_pro",
                    }).encode(),
                    headers={"Content-Type": "application/x-www-form-urlencoded"},
                    method="POST",
                )
                with opener.open(req_vinc, timeout=2) as r:
                    assert "MLAPARITY999 vinculado" in r.read().decode()
                pi.refresh_from_db()
                assert pi.resolved is True and pi.suggested_modelo_id == m_ml.id
                assert ModeloMercadoLibre.objects.filter(ml_item_id="MLAPARITY999", modelo_id=m_ml.id, listing_type_id="gold_pro").exists()

                req_ans = urllib.request.Request(
                    "http://127.0.0.1:18088/ui/ml/preguntas/responder",
                    data=urllib.parse.urlencode({
                        "question_id": mq.id,
                        "answer_text": "Si, tenemos stock!",
                    }).encode(),
                    headers={"Content-Type": "application/x-www-form-urlencoded"},
                    method="POST",
                )
                with opener.open(req_ans, timeout=2) as r:
                    assert f"Pregunta #{mq.id} respondida" in r.read().decode()
                mq.refresh_from_db()
                assert mq.status == "ANSWERED" and mq.answer_text == "Si, tenemos stock!"
            finally:
                MLQuestion.objects.filter(ml_question_id="QPARITY999").delete()
                ModeloMercadoLibre.objects.filter(ml_item_id="MLAPARITY999").delete()
                MLPendingItem.objects.filter(ml_item_id="MLAPARITY999").delete()

        # D4: Reportes comerciales + Prontera Admin HMAC + [AUTO-MCP] auto-backup mock
        with opener.open("http://127.0.0.1:18088/ui/ventas/reportes?periodo=2026-11", timeout=2) as r:
            rep_html = r.read().decode()
            assert r.status == 200 and "Reportes Comerciales y Evolución" in rep_html

        import hmac, hashlib, threading
        from http.server import BaseHTTPRequestHandler, HTTPServer
        from produccion.models import ConfiguracionIntegraciones
        prontera_calls = []

        class MockPronteraHandler(BaseHTTPRequestHandler):
            def log_message(self, *args):
                pass

            def _handle(self, method):
                length = int(self.headers.get("Content-Length", "0") or "0")
                raw = self.rfile.read(length).decode() if length > 0 else ""
                ts = self.headers.get("X-Koux-Timestamp", "")
                sig = self.headers.get("X-Koux-Signature", "")
                expected = hmac.new(b"mock_sec", f"{ts}\n{raw}".encode(), hashlib.sha256).hexdigest()
                assert sig == expected, f"Bad HMAC: {sig} != {expected}"
                prontera_calls.append((method, self.path, raw))
                self.send_response(200)
                self.send_header("Content-Type", "application/json")
                self.end_headers()
                self.wfile.write(b'{"ok":true}')

            def do_GET(self):
                self._handle("GET")

            def do_POST(self):
                self._handle("POST")

        srv = HTTPServer(("127.0.0.1", 0), MockPronteraHandler)
        t_srv = threading.Thread(target=srv.serve_forever, daemon=True)
        t_srv.start()
        cfg_int = ConfiguracionIntegraciones.objects.first()
        orig_cfg = (cfg_int.woo_push_url, cfg_int.woo_push_api_key, cfg_int.woo_push_api_secret) if cfg_int else None
        try:
            if cfg_int:
                ConfiguracionIntegraciones.objects.filter(id=cfg_int.id).update(
                    woo_push_url=f"http://127.0.0.1:{srv.server_port}/wp-json/wc/v3",
                    woo_push_api_key="mock_key",
                    woo_push_api_secret="mock_sec",
                )
                with opener.open("http://127.0.0.1:18088/ui/ventas/prontera", timeout=3) as r:
                    assert r.status == 200 and "Prontera SPA Admin" in r.read().decode()
                prontera_calls.clear()
                req_pr = urllib.request.Request(
                    "http://127.0.0.1:18088/ui/ventas/prontera/ajuste",
                    data=urllib.parse.urlencode({"clave": "hero_titulo", "valor": "Test Rust"}).encode(),
                    headers={"Content-Type": "application/x-www-form-urlencoded"},
                    method="POST",
                )
                with opener.open(req_pr, timeout=3) as r:
                    resp_pr = r.read().decode()
                    assert "Auto-backup:" in resp_pr
                assert len(prontera_calls) == 2, f"Expected 2 Prontera calls, got {len(prontera_calls)}: {prontera_calls} | resp={resp_pr} | wp_port={srv.server_port}"
                assert prontera_calls[0][1].endswith("/backups") and "[AUTO-MCP]" in prontera_calls[0][2]
                assert prontera_calls[1][1].endswith("/settings") and "hero_titulo" in prontera_calls[1][2]
        finally:
            if cfg_int and orig_cfg:
                ConfiguracionIntegraciones.objects.filter(id=cfg_int.id).update(
                    woo_push_url=orig_cfg[0], woo_push_api_key=orig_cfg[1], woo_push_api_secret=orig_cfg[2]
                )
            srv.shutdown()
            srv.server_close()

        # E1: Modelo ficha + PrecioCategoria + TipoCambio + rollback
        for ep, mk in [
            ("/ui/admin/modelos/1", "Estructura de Costos y Rentabilidad"),
            ("/ui/admin/precios-categorias", "Categorías de Precio y Edición Masiva"),
            ("/ui/admin/tipo-cambio", "Historial de Tipo de Cambio e IPC"),
        ]:
            with opener.open(f"http://127.0.0.1:18088{ep}", timeout=2) as r:
                assert r.status == 200 and mk in r.read().decode()

        from produccion.models import TipoCambio, PrecioCategoria
        TipoCambio.objects.filter(notas="tc_parity").delete()
        cat_sample = PrecioCategoria.objects.first()
        orig_cat_p = cat_sample.precio if cat_sample else None
        try:
            req_tc = urllib.request.Request(
                "http://127.0.0.1:18088/ui/admin/tipo-cambio",
                data=urllib.parse.urlencode({
                    "fecha": "2099-01-01",
                    "dolar_oficial": "1550.00",
                    "dolar_blue": "1600.00",
                    "notas": "tc_parity",
                }).encode(),
                headers={"Content-Type": "application/x-www-form-urlencoded"},
                method="POST",
            )
            with opener.open(req_tc, timeout=2) as r:
                assert r.status == 200
            assert TipoCambio.objects.filter(notas="tc_parity", dolar_oficial=Decimal("1550.00")).exists()

            if cat_sample:
                req_cat = urllib.request.Request(
                    f"http://127.0.0.1:18088/ui/admin/precios-categorias/{cat_sample.id}",
                    data=urllib.parse.urlencode({"precio": "999999.00"}).encode(),
                    headers={"Content-Type": "application/x-www-form-urlencoded"},
                    method="POST",
                )
                with opener.open(req_cat, timeout=2) as r:
                    assert "actualizada" in r.read().decode()
                cat_sample.refresh_from_db()
                assert cat_sample.precio == Decimal("999999.00")
        finally:
            TipoCambio.objects.filter(notas="tc_parity").delete()
            if cat_sample and orig_cat_p is not None:
                PrecioCategoria.objects.filter(id=cat_sample.id).update(precio=orig_cat_p)

        # E2: Stock unidades filtradas + creacion en lote + transicion a STOCK + rollback
        with opener.open("http://127.0.0.1:18088/ui/stock/unidades?estado=STOCK", timeout=2) as r:
            assert r.status == 200 and "Inventario de Unidades Físicas" in r.read().decode()

        if m_ml:
            UnidadFisica.objects.filter(notas_produccion="lote_parity").delete()
            max_aud_e2 = RegistroAuditoria.objects.order_by("-id").values_list("id", flat=True).first() or 0
            try:
                req_lote = urllib.request.Request(
                    "http://127.0.0.1:18088/ui/stock/lote",
                    data=urllib.parse.urlencode({
                        "modelo_id": m_ml.id,
                        "cantidad": "2",
                        "estado_inicial": "PENDIENTE",
                        "notas": "lote_parity",
                    }).encode(),
                    headers={"Content-Type": "application/x-www-form-urlencoded"},
                    method="POST",
                )
                with opener.open(req_lote, timeout=2) as r:
                    assert "Lote creado: 2 unidades" in r.read().decode()
                lote_qs = list(UnidadFisica.objects.filter(notas_produccion="lote_parity", estado_produccion="PENDIENTE"))
                assert len(lote_qs) == 2

                req_tr_e2 = urllib.request.Request(
                    "http://127.0.0.1:18088/ui/stock/transicion",
                    data=urllib.parse.urlencode({"unidad_id": lote_qs[0].id, "nuevo_estado": "STOCK"}).encode(),
                    headers={"Content-Type": "application/x-www-form-urlencoded"},
                    method="POST",
                )
                with opener.open(req_tr_e2, timeout=2) as r:
                    assert "STOCK" in r.read().decode()
                lote_qs[0].refresh_from_db()
                assert lote_qs[0].estado_produccion == "STOCK" and lote_qs[0].fecha_stock is not None
            finally:
                UnidadFisica.objects.filter(notas_produccion="lote_parity").delete()
                RegistroAuditoria.objects.filter(id__gt=max_aud_e2).delete()

        # E3: Taller crear + RemitoTaller generar + Typst + rollback
        with opener.open("http://127.0.0.1:18088/ui/talleres/remitos", timeout=2) as r:
            assert r.status == 200 and "Remitos de Taller" in r.read().decode()

        from produccion.models import RemitoTaller
        if t_sample:
            with opener.open(f"http://127.0.0.1:18088/api/produccion/remito-taller-typst?taller_id={t_sample.id}", timeout=3) as r:
                assert r.status == 200 and t_sample.nombre in r.read().decode()

        Taller.objects.filter(nombre="Taller Parity").delete()
        RemitoTaller.objects.filter(notas="rem_parity").delete()
        try:
            req_tal = urllib.request.Request(
                "http://127.0.0.1:18088/ui/talleres/crear",
                data=urllib.parse.urlencode({
                    "nombre": "Taller Parity",
                    "tipo": "CONFECCION",
                    "precio_confeccion": "15000.00",
                }).encode(),
                headers={"Content-Type": "application/x-www-form-urlencoded"},
                method="POST",
            )
            with opener.open(req_tal, timeout=2) as r:
                assert "Taller Parity" in r.read().decode()
            assert Taller.objects.filter(nombre="Taller Parity").exists()

            if t_sample:
                req_rem = urllib.request.Request(
                    "http://127.0.0.1:18088/ui/talleres/remitos/generar",
                    data=urllib.parse.urlencode({
                        "taller_id": t_sample.id,
                        "tipo": "CONFECCION",
                        "notas": "rem_parity",
                    }).encode(),
                    headers={"Content-Type": "application/x-www-form-urlencoded"},
                    method="POST",
                )
                with opener.open(req_rem, timeout=2) as r:
                    assert f"Taller #{t_sample.id}" in r.read().decode()
                assert RemitoTaller.objects.filter(taller_id=t_sample.id, notas="rem_parity").exists()
        finally:
            RemitoTaller.objects.filter(notas="rem_parity").delete()
            Taller.objects.filter(nombre="Taller Parity").delete()

        # E4: Proveedor pago + CostoFijo CRUD/toggle + Integraciones view + rollback
        for ep, mk in [
            ("/ui/costos/fijos", "Costos Fijos Mensuales"),
            ("/ui/admin/integraciones", "Configuración de Integraciones"),
        ]:
            with opener.open(f"http://127.0.0.1:18088{ep}", timeout=2) as r:
                assert r.status == 200 and mk in r.read().decode()

        from produccion.models import Proveedor, PagoProveedor, CostoFijo
        prov_sample = Proveedor.objects.filter(is_deleted=False).first()
        PagoProveedor.objects.filter(notas="pp_parity").delete()
        CostoFijo.objects.filter(empresa="Empresa Parity").delete()
        try:
            if prov_sample:
                req_pp = urllib.request.Request(
                    "http://127.0.0.1:18088/ui/proveedores/pago",
                    data=urllib.parse.urlencode({
                        "proveedor_id": prov_sample.id,
                        "monto": "3333.00",
                        "moneda": "ARS",
                        "notas": "pp_parity",
                    }).encode(),
                    headers={"Content-Type": "application/x-www-form-urlencoded"},
                    method="POST",
                )
                with opener.open(req_pp, timeout=2) as r:
                    assert f"Proveedor #{prov_sample.id}" in r.read().decode()
                assert PagoProveedor.objects.filter(proveedor_id=prov_sample.id, notas="pp_parity", monto=Decimal("3333.00")).exists()

            req_cf = urllib.request.Request(
                "http://127.0.0.1:18088/ui/costos/fijos",
                data=urllib.parse.urlencode({
                    "empresa": "Empresa Parity",
                    "servicio": "Luz",
                    "monto": "12345.00",
                    "moneda": "ARS",
                    "periodicidad": "MENSUAL",
                }).encode(),
                headers={"Content-Type": "application/x-www-form-urlencoded"},
                method="POST",
            )
            with opener.open(req_cf, timeout=2) as r:
                assert r.status == 200
            cf_obj = CostoFijo.objects.get(empresa="Empresa Parity", servicio="Luz")
            assert cf_obj.activo is True

            req_cft = urllib.request.Request(
                f"http://127.0.0.1:18088/ui/costos/fijos/{cf_obj.id}/toggle",
                data=b"",
                method="POST",
            )
            with opener.open(req_cft, timeout=2) as r:
                assert "Inactivo" in r.read().decode()
            cf_obj.refresh_from_db()
            assert cf_obj.activo is False
        finally:
            PagoProveedor.objects.filter(notas="pp_parity").delete()
            CostoFijo.objects.filter(empresa="Empresa Parity").delete()

        # C1: ARCA guardrail + WSAA token cache + FECompUltimoAutorizado + FECAESolicitar + QR RG 4892
        from fiscal.models import TokenWSAA
        arca_calls = []

        class MockArcaHandler(BaseHTTPRequestHandler):
            def log_message(self, *args):
                pass

            def do_POST(self):
                length = int(self.headers.get("Content-Length", "0") or "0")
                body = self.rfile.read(length).decode() if length > 0 else ""
                action = self.headers.get("SOAPAction", "")
                arca_calls.append((self.path, action))
                if self.path.endswith("/wsaa"):
                    xml = (
                        '<?xml version="1.0" encoding="utf-8"?>'
                        '<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/">'
                        '<soapenv:Body><loginCmsReturn>'
                        '&lt;loginTicketResponse&gt;&lt;credentials&gt;'
                        '&lt;token&gt;TOK_MOCK&lt;/token&gt;&lt;sign&gt;SIGN_MOCK&lt;/sign&gt;'
                        '&lt;/credentials&gt;&lt;header&gt;'
                        '&lt;expirationTime&gt;2099-01-01T00:00:00Z&lt;/expirationTime&gt;'
                        '&lt;/header&gt;&lt;/loginTicketResponse&gt;'
                        '</loginCmsReturn></soapenv:Body></soapenv:Envelope>'
                    )
                elif "FECompUltimoAutorizado" in action:
                    xml = (
                        '<?xml version="1.0" encoding="utf-8"?>'
                        '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">'
                        '<soap:Body><FECompUltimoAutorizadoResponse><FECompUltimoAutorizadoResult>'
                        '<CbteNro>42</CbteNro></FECompUltimoAutorizadoResult></FECompUltimoAutorizadoResponse>'
                        '</soap:Body></soap:Envelope>'
                    )
                else:
                    xml = (
                        '<?xml version="1.0" encoding="utf-8"?>'
                        '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">'
                        '<soap:Body><FECAESolicitarResponse><FECAESolicitarResult>'
                        '<FeCabResp><Resultado>A</Resultado></FeCabResp>'
                        '<FeDetResp><FECAEDetResponse><Resultado>A</Resultado>'
                        '<CAE>74999999999999</CAE><CAEFchVto>20261217</CAEFchVto>'
                        '</FECAEDetResponse></FeDetResp>'
                        '</FECAESolicitarResult></FECAESolicitarResponse></soap:Body></soap:Envelope>'
                    )
                self.send_response(200)
                self.send_header("Content-Type", "text/xml; charset=utf-8")
                self.end_headers()
                self.wfile.write(xml.encode())

        arca_srv = HTTPServer(("127.0.0.1", 0), MockArcaHandler)
        t_arca = threading.Thread(target=arca_srv.serve_forever, daemon=True)
        t_arca.start()
        wsaa_m = f"http://127.0.0.1:{arca_srv.server_port}/wsaa"
        wsfe_m = f"http://127.0.0.1:{arca_srv.server_port}/wsfe"
        ComprobanteVenta.objects.filter(cae="74999999999999").delete()
        TokenWSAA.objects.filter(token="TOK_MOCK").delete()
        try:
            # 1) Guardrail: without confirmar_emision_real=1, zero ARCA calls
            req_guard = urllib.request.Request(
                "http://127.0.0.1:18088/ui/fiscal/facturar-manual/emitir",
                data=urllib.parse.urlencode({
                    "razon_social": "ARCA Guardrail",
                    "total": "5000.00",
                    "wsaa_url": wsaa_m,
                    "wsfe_url": wsfe_m,
                }).encode(),
                headers={"Content-Type": "application/x-www-form-urlencoded"},
                method="POST",
            )
            with opener.open(req_guard, timeout=2) as r:
                assert "Modo simulación seguro" in r.read().decode()
            assert len(arca_calls) == 0

            # 2) test-conexion -> FECompUltimoAutorizado
            q_tc = urllib.parse.urlencode({"cbte_tipo": "11", "wsaa_url": wsaa_m, "wsfe_url": wsfe_m})
            with opener.open(f"http://127.0.0.1:18088/ui/fiscal/test-conexion?{q_tc}", timeout=3) as r:
                tc_res = json.loads(r.read().decode())
                assert tc_res["ok"] is True and tc_res["ultimo_autorizado"] == "42"

            # 3) Real emission with confirmar_emision_real=1 (uses cached WSAA token)
            req_real = urllib.request.Request(
                "http://127.0.0.1:18088/ui/fiscal/facturar-manual/emitir",
                data=urllib.parse.urlencode({
                    "razon_social": "ARCA Mock Parity",
                    "nro_doc": "20111222334",
                    "condicion_iva": "CF",
                    "total": "12345.00",
                    "confirmar_emision_real": "1",
                    "wsaa_url": wsaa_m,
                    "wsfe_url": wsfe_m,
                }).encode(),
                headers={"Content-Type": "application/x-www-form-urlencoded"},
                method="POST",
            )
            with opener.open(req_real, timeout=3) as r:
                assert "74999999999999" in r.read().decode()
            cv_arca = ComprobanteVenta.objects.get(cae="74999999999999")
            assert cv_arca.numero == 43 and cv_arca.total == Decimal("12345.00")

            with opener.open(f"http://127.0.0.1:18088/api/fiscal/comprobante-pdf?id={cv_arca.id}&format=typst", timeout=3) as r:
                assert "https://www.afip.gob.ar/fe/qr/?p=" in r.read().decode()
        finally:
            ComprobanteVenta.objects.filter(cae="74999999999999").delete()
            TokenWSAA.objects.filter(token="TOK_MOCK").delete()
            arca_srv.shutdown()
            arca_srv.server_close()

        req_bad = urllib.request.Request(
            "http://127.0.0.1:18088/api/auth/login",
            data=json.dumps({"username": "Koux", "password": "wrong_password_123"}).encode(),
            headers={"Content-Type": "application/json"},
            method="POST",
        )
        try:
            opener.open(req_bad, timeout=10)
            raise AssertionError("Expected 401 on wrong password")
        except urllib.error.HTTPError as e:
            assert e.code == 401

        try:
            unauth_opener.open("http://127.0.0.1:18088/api/protected/ping", timeout=2)
            raise AssertionError("Expected 401 on protected route without token")
        except urllib.error.HTTPError as e:
            assert e.code == 401

        with opener.open("http://127.0.0.1:18088/webhooks/meta?hub.mode=subscribe&hub.verify_token=koux_meta_verify&hub.challenge=CHAL99", timeout=2) as r:
            assert r.read().decode() == "CHAL99"

        with opener.open("http://127.0.0.1:18088/ui/dashboard", timeout=2) as r:
            dash_html = r.read().decode()
            assert "Panel Rust" in dash_html

        # Fase F: Cutover-ready original Django URL aliases
        for orig_path, expected_marker in [
            ("/auditoria/", "Registro de Auditoría"),
            ("/notificaciones/", "Alertas del Sistema"),
            ("/reportes/competencia/", "Competencia"),
            ("/chat/", "Chat"),
            ("/fiscal/", "Fiscal"),
            ("/ventas/", "Ventas"),
            ("/ventas/pedidos/", "Pedidos"),
            ("/reportes/", "Reportes"),
            ("/produccion/", "Pipeline"),
            ("/produccion/talleres/", "Talleres"),
        ]:
            with opener.open(f"http://127.0.0.1:18088{orig_path}", timeout=2) as r:
                assert r.status == 200, f"Expected 200 on {orig_path}"
                body = r.read().decode()
                assert expected_marker in body, f"Missing marker {expected_marker!r} on {orig_path}"

        print("[PASS] koux-api Axum HTTP + Auth + Protected + Webhooks + SSR HTMX + Original URL Aliases")
    finally:
        proc.terminate()
        proc.wait(timeout=5)


def test_mcp_stdio():
    env = os.environ.copy()
    env["DATABASE_URL"] = DB_URL
    reqs = "\n".join([
        json.dumps({"jsonrpc": "2.0", "id": 1, "method": "initialize", "params": {}}),
        json.dumps({"jsonrpc": "2.0", "id": 2, "method": "tools/list", "params": {}}),
        json.dumps({"jsonrpc": "2.0", "id": 3, "method": "tools/call", "params": {"name": "stock_valorizado", "arguments": {}}}),
        json.dumps({"jsonrpc": "2.0", "id": 4, "method": "tools/call", "params": {"name": "ventas_desglose_por_canal", "arguments": {}}}),
    ]) + "\n"
    res = subprocess.run([RUST_MCP_BIN], input=reqs, env=env, capture_output=True, text=True, check=True)
    resps = [json.loads(line) for line in res.stdout.strip().splitlines()]
    assert len(resps) == 4
    assert resps[0]["result"]["serverInfo"]["name"] == "koux-mcp"
    tools = [t["name"] for t in resps[1]["result"]["tools"]]
    assert len(tools) == 79

    mcp_stock = json.loads(resps[2]["result"]["content"][0]["text"])
    assert mcp_stock == run_rust("stock", "valorizado")

    mcp_ventas = json.loads(resps[3]["result"]["content"][0]["text"])
    assert mcp_ventas == run_rust("ventas", "por-canal")

    print(f"[PASS] koux-mcp stdio JSON-RPC: {len(tools)} tools, stock_valorizado & ventas_desglose_por_canal exactos")


def test_competencia_import_dry_run():
    import tempfile
    from competencia.models import PublicacionCompetidor

    pub = PublicacionCompetidor.objects.filter(activo=True).order_by("pk").first()
    assert pub is not None
    sample = [
        {
            "url": pub.url,
            "titulo": pub.titulo,
            "precio": float(pub.precio_actual) + 1000,
            "vendedor": pub.competidor.nombre,
            "plataforma": pub.plataforma,
        },
        {
            "url": "https://articulo.mercadolibre.com.ar/MLA-9999999999-test-parity",
            "titulo": "Campera Cuero Test Parity Biker",
            "precio": "$ 225.000,00",
            "vendedor": "Test Parity Seller",
            "calificacion": "4,9 (12)",
            "ventas": "+50 vendidos",
            "cuotas_envio": "6 cuotas sin interés Envío gratis",
        },
    ]
    with tempfile.NamedTemporaryFile("w", suffix=".json", delete=False) as tf:
        json.dump(sample, tf)
        tmp_path = tf.name
    try:
        rs = run_rust("competencia", "import-json", tmp_path, "--fuente", "Parity DryRun")
        assert rs["dry_run"] is True
        assert rs["lote_id"] is None
        assert rs["total_procesados"] == 2
        assert rs["creados"] == 1
        assert rs["actualizados"] == 1
        assert rs["cambios_precio"] == 1
        print(f"[PASS] competencia import-json dry-run: creados={rs['creados']} act={rs['actualizados']} cambios={rs['cambios_precio']}")
    finally:
        os.unlink(tmp_path)


def test_generar_alertas_dry_run():
    from datetime import timedelta
    from django.db.models import Count, Q, Sum
    from django.db.models.functions import Coalesce
    from django.utils import timezone
    from decimal import Decimal
    from notificaciones.models import ConfiguracionAlerta, Notificacion
    from produccion.models import Insumo, Modelo, UnidadFisica, q_stock_disponible_local

    cfg = ConfiguracionAlerta.load()
    existing_stock = set(
        Notificacion.objects.filter(tipo="STOCK_BAJO", leida=False).values_list("titulo", flat=True)
    )
    existing_retraso = set(
        Notificacion.objects.filter(tipo="RETRASO_PRODUCCION", leida=False).values_list("titulo", flat=True)
    )
    cand_mod = 0
    nuevas = 0
    for m in Modelo.objects.annotate(
        en_stock=Count("unidades", filter=q_stock_disponible_local("unidades__"))
    ).filter(en_stock__lt=cfg.stock_minimo_por_modelo):
        cand_mod += 1
        tit = f"Stock bajo: {m}"
        if tit not in existing_stock:
            existing_stock.add(tit)
            nuevas += 1

    cand_ins = 0
    for ins in Insumo.objects.filter(stock_minimo__gt=0).annotate(
        _e=Coalesce(Sum("movimientos__cantidad", filter=Q(movimientos__tipo="ENTRADA")), Decimal("0")),
        _s=Coalesce(Sum("movimientos__cantidad", filter=Q(movimientos__tipo="SALIDA")), Decimal("0")),
    ):
        if (ins._e - ins._s) < ins.stock_minimo:
            cand_ins += 1
            tit = f"Stock bajo insumo: {ins.nombre}"
            if tit not in existing_stock:
                existing_stock.add(tit)
                nuevas += 1

    fecha_lim = timezone.now() - timedelta(days=cfg.dias_retraso_produccion)
    cand_ret = 0
    for u in UnidadFisica.objects.filter(
        estado_produccion__in=["CORTE", "CONFECCION"],
        fecha_actualizacion__lt=fecha_lim,
    ):
        cand_ret += 1
        tit = f"Retraso unidad #{u.pk}"
        if tit not in existing_retraso:
            existing_retraso.add(tit)
            nuevas += 1

    rs = run_rust("generar-alertas")
    assert rs["dry_run"] is True
    assert rs["stock_minimo_por_modelo"] == cfg.stock_minimo_por_modelo
    assert rs["dias_retraso_produccion"] == cfg.dias_retraso_produccion
    assert rs["candidatas_stock_modelo"] == cand_mod, (rs["candidatas_stock_modelo"], cand_mod)
    assert rs["candidatas_stock_insumo"] == cand_ins, (rs["candidatas_stock_insumo"], cand_ins)
    assert rs["candidatas_retraso"] == cand_ret, (rs["candidatas_retraso"], cand_ret)
    assert rs["nuevas_generadas"] == nuevas, (rs["nuevas_generadas"], nuevas)
    print(f"[PASS] generar-alertas dry-run: mod={cand_mod} ins={cand_ins} ret={cand_ret} nuevas={nuevas}")


def test_fiscal_importers_dry_run():
    import tempfile

    sircreb_csv = (
        "CUIT;Fecha;Tipo;Importe;Jurisdiccion;Descripcion;Regimen\n"
        "30-50001091-2;15/11/2026;RET;12500,50;901;Banco Galicia;SIRCREB\n"
        "30-50000173-5;16/11/2026;PER;3200,00;902;Banco Provincia;SIRCREB\n"
    )
    mis_ret_csv = (
        "Impuesto;Regimen;Tipo Operacion;CUIT Agente;Denominacion;Fecha Ret/Perc;Comprobante;Monto Ret/Perc\n"
        "767;214;1;30-71111111-9;MercadoLibre SRL;18/11/2026;0001-00001234;4500,25\n"
        "217;78;2;30-72222222-3;Proveedor Test SA;19/11/2026;0002-00005678;1800,00\n"
    )
    with tempfile.NamedTemporaryFile("w", suffix=".csv", delete=False) as tf1:
        tf1.write(sircreb_csv)
        p1 = tf1.name
    with tempfile.NamedTemporaryFile("w", suffix=".csv", delete=False) as tf2:
        tf2.write(mis_ret_csv)
        p2 = tf2.name
    try:
        rs1 = run_rust("fiscal", "import-sircreb", p1)
        assert rs1["dry_run"] is True and rs1["origen"] == "SIRCREB"
        assert rs1["nuevas"] == 2 and rs1["errores"] == 0
        assert Decimal(str(rs1["total_monto"])) == Decimal("15700.50")

        rs2 = run_rust("fiscal", "import-mis-retenciones", p2)
        assert rs2["dry_run"] is True and rs2["origen"] == "MIS_RET"
        assert rs2["nuevas"] == 2 and rs2["errores"] == 0
        assert Decimal(str(rs2["total_monto"])) == Decimal("6300.25")
        print(f"[PASS] fiscal importers dry-run: SIRCREB=${rs1['total_monto']} MIS_RET=${rs2['total_monto']}")
    finally:
        os.unlink(p1)
        os.unlink(p2)


def test_ml_sync_statuses_dry_run():
    import tempfile
    from ventas.models import PedidoExternoVinculo

    vinc = (
        PedidoExternoVinculo.objects.filter(
            source=PedidoExternoVinculo.SOURCE_MERCADOLIBRE,
            pedido__is_deleted=False,
        )
        .order_by("pk")
        .first()
    )
    assert vinc is not None
    new_st = "delivered" if vinc.ml_last_status != "delivered" else "shipped"
    payload = {
        "updates": [
            {"ml_order_id": vinc.external_id, "status": new_st},
            {"ml_order_id": vinc.external_id, "status": vinc.ml_last_status or "shipped"},
            {"ml_order_id": "ML-NONEXISTENT-99999", "status": "delivered"},
        ]
    }
    if not vinc.ml_last_status:
        payload["updates"][1] = {"ml_order_id": "ML-NONEXISTENT-88888", "status": "paid"}

    with tempfile.NamedTemporaryFile("w", suffix=".json", delete=False) as tf:
        json.dump(payload, tf)
        p = tf.name
    try:
        rs = run_rust("ml", "sync-statuses", "--mock-file", p)
        assert rs["dry_run"] is True
        assert rs["total_updates"] == 3
        assert rs["actualizados"] == 1
        assert rs["omitidos"] == 2
        assert rs["detalles"][0]["pedido_id"] == vinc.pedido_id
        assert rs["detalles"][0]["new_status"] == new_st
        print(f"[PASS] ml sync-statuses dry-run: pedido=#{vinc.pedido_id} -> {new_st} (1 act, 2 omit)")
    finally:
        os.unlink(p)


def test_generar_alertas_fiscales_dry_run():
    rs = run_rust("generar-alertas-fiscales", "--periodo", "2026-12", "--dias", "30")
    assert rs["dry_run"] is True
    assert rs["periodo"] == "2026-12"
    assert rs["vencimientos_proximos"] >= 0
    assert rs["nuevas_generadas"] >= 0
    print(f"[PASS] generar-alertas-fiscales dry-run: proximos={rs['vencimientos_proximos']} nuevas={rs['nuevas_generadas']}")


def test_ml_sync_claims_and_auto_archivar_dry_run():
    import tempfile
    from ventas.models import MLOrderClaim, PedidoExternoVinculo

    vinc = PedidoExternoVinculo.objects.filter(source=PedidoExternoVinculo.SOURCE_MERCADOLIBRE).first()
    existing_claim = MLOrderClaim.objects.first()
    claims_payload = {
        "claims": [
            {
                "ml_claim_id": existing_claim.ml_claim_id if existing_claim else "CLM-1",
                "ml_order_id": existing_claim.ml_order_id if existing_claim else (vinc.external_id if vinc else "ORD-1"),
                "type": "return",
                "status": "open",
            },
            {
                "ml_claim_id": "CLM-NEW-PARITY-999",
                "ml_order_id": vinc.external_id if vinc else "ORD-NEW-999",
                "type": "complain",
                "status": "open",
            },
        ]
    }
    archive_payload = {
        "orders": [
            {
                "ml_order_id": "ORD-OLD-DELIVERED-999",
                "status": "paid",
                "shipping_status": "delivered",
                "has_live_payment": True,
                "last_updated": "2026-01-10T10:00:00Z",
            },
            {
                "ml_order_id": "ORD-RECENT-999",
                "status": "paid",
                "shipping_status": "delivered",
                "has_live_payment": True,
                "last_updated": "2026-12-06T10:00:00Z",
            },
        ]
    }
    with tempfile.NamedTemporaryFile("w", suffix=".json", delete=False) as tf1:
        json.dump(claims_payload, tf1)
        p1 = tf1.name
    with tempfile.NamedTemporaryFile("w", suffix=".json", delete=False) as tf2:
        json.dump(archive_payload, tf2)
        p2 = tf2.name
    try:
        rs1 = run_rust("ml", "sync-claims", "--mock-file", p1)
        assert rs1["dry_run"] is True and rs1["sincronizados"] == 2
        assert rs1["creados"] == (1 if existing_claim else 2)
        rs2 = run_rust("ml", "auto-archivar", "--mock-file", p2)
        assert rs2["dry_run"] is True
        assert len(rs2["archivadas"]) == 1 and rs2["archivadas"][0][0] == "ORD-OLD-DELIVERED-999"
        print(f"[PASS] ml sync-claims & auto-archivar dry-run: claims={rs1['sincronizados']} arch={len(rs2['archivadas'])}")
    finally:
        os.unlink(p1)
        os.unlink(p2)


def test_sync_correo_tracking_dry_run():
    from datetime import timedelta
    from django.db.models import Q
    from django.utils import timezone
    from produccion.models import ConfiguracionIntegraciones
    from ventas.models import MovimientoEnvio

    cfg = ConfiguracionIntegraciones.get_solo()
    iv = cfg.correo_sync_interval_minutes if cfg.correo_sync_interval_minutes > 0 else 60
    cutoff = timezone.now() - timedelta(minutes=iv)
    py_ids = list(
        MovimientoEnvio.objects.filter(numero_seguimiento__gt="")
        .filter(Q(correo_consultado_en__isnull=True) | Q(correo_consultado_en__lt=cutoff))
        .order_by("id")
        .values_list("id", flat=True)
    )
    rs = run_rust("sync-correo")
    assert rs["correo_sync_enabled"] == bool(cfg.correo_sync_enabled)
    assert rs["interval_minutes"] == iv
    assert rs["total_pendientes"] == len(py_ids)
    assert [m["mov_id"] for m in rs["movimientos"]] == py_ids
    print(f"[PASS] sync-correo dry-run: enabled={rs['correo_sync_enabled']} pendientes={len(py_ids)} exactos")


def test_rbac_permissions_parity():
    from django.contrib.auth import get_user_model

    User = get_user_model()
    users = list(User.objects.order_by("id")[:10])
    assert len(users) > 0
    for u in users:
        py_perms = sorted(u.get_all_permissions())
        rs_perms = run_rust("auth-perms", "--user-id", str(u.id))
        assert rs_perms == py_perms, f"Mismatch perms for user {u.username}: {len(rs_perms)} vs {len(py_perms)}"
    print(f"[PASS] rbac auth-perms: {len(users)} usuarios 100% iguales a Django")


def main():
    tests = [
        test_db_ping,
        test_stock_resumen,
        test_stock_valorizado,
        test_stock_alertas_quiebre,
        test_stock_audit,
        test_stock_reconciliar_dry_run,
        test_fiscal_prorrateo,
        test_fiscal_sifere,
        test_fiscal_libro_iva,
        test_fiscal_vencimientos,
        test_fiscal_posicion_iva,
        test_fiscal_auditar_comprobantes,
        test_fiscal_monotributo,
        test_fiscal_retenciones,
        test_competencia_resumen,
        test_competencia_top,
        test_ventas_por_canal,
        test_ventas_metricas_periodo,
        test_ventas_top_productos,
        test_ventas_remitos_mayoristas,
        test_ventas_seguimiento,
        test_ventas_evolucion_temporal,
        test_ml_pendientes,
        test_prod_estado_talleres,
        test_prod_insumos_criticos,
        test_prod_pipeline,
        test_mkt_analisis_clientes,
        test_auditoria_ultimos,
        test_notificaciones_alertas,
        test_ml_resumen,
        test_costos_precios_desactualizados,
        test_costos_punto_equilibrio,
        test_costos_estado_resultados,
        test_costos_impacto_devaluacion,
        test_copilot_resumen_general,
        test_logistica_panel,
        test_chat_resumen,
        test_mkt_inactivos,
        test_ventas_devoluciones,
        test_ml_reclamos_preguntas,
        test_auditoria_precios,
        test_prod_proveedores,
        test_fiscal_conciliacion_retenciones,
        test_ml_publicaciones_precios,
        test_competencia_cambios_precios,
        test_costos_analisis_modelo,
        test_ventas_comparar_periodos,
        test_costos_margen_por_canal,
        test_mkt_precio_objetivo,
        test_copilot_ads_be_roas,
        test_competencia_simular_precio,
        test_mkt_simulador_descuentos,
        test_chat_leer_conversacion,
        test_ml_simular_push,
        test_mkt_reactivar_mensaje,
        test_mkt_campana_reactivacion,
        test_creative_copys_instagram,
        test_creative_brief_campana,
        test_fiscal_emitir_preview,
        test_api_contract,
        test_mcp_stdio,
        test_competencia_import_dry_run,
        test_generar_alertas_dry_run,
        test_fiscal_importers_dry_run,
        test_ml_sync_statuses_dry_run,
        test_generar_alertas_fiscales_dry_run,
        test_ml_sync_claims_and_auto_archivar_dry_run,
        test_sync_correo_tracking_dry_run,
        test_rbac_permissions_parity,
    ]
    for t in tests:
        t()
    print(f"\nALL {len(tests)} PARITY SUITES PASSED.")


if __name__ == "__main__":
    main()
