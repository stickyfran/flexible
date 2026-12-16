<?php
/**
 * Template: Koux Flexible Order Tracking (público)
 *
 * Muestra al cliente el estado completo de su pedido desde la base
 * de datos de Django vía MySQL directo. No usa WooCommerce en absoluto.
 *
 * URL: /pedidos/AA{pedido_id}/   ej: /pedidos/26109/
 * Donde AA = año (2 dígitos) y {pedido_id} = ID en Django
 *
 * Ahora usa get_header()/get_footer() para heredar el header y footer
 * naturales del theme activo de WordPress.
 *
 * @package KouxFlexible_WC_Integration
 */

if (!defined('ABSPATH')) { exit; }

$pedido_id = (int) ($GLOBALS['koux_tracking_order_id'] ?? 0);

if ($pedido_id <= 0) {
    status_header(404);
    nocache_headers();
    get_header();
    echo '<div style="max-width:800px;margin:40px auto;padding:0 16px;text-align:center;font-family:sans-serif;">';
    echo '<h2>🔍 Pedido no encontrado</h2>';
    echo '<p>No se pudo identificar el número de pedido.</p>';
    echo '</div>';
    get_footer();
    return;
}

// ── Resolver desde Django (única fuente de datos) ──
$django = ['found' => false, 'data' => null, 'error' => ''];
$garantia = null;
$terminos_garantia = '';

if (class_exists('KouxFlexible_WC_Integration')) {
    $django = KouxFlexible_WC_Integration::resolve_order_by_pedido_direct($pedido_id);

    if ($django['found'] && !empty($django['data']['fecha_creacion'])) {
        $garantia = KouxFlexible_WC_Integration::calcular_garantia($django['data']['fecha_creacion']);
    }

    $opts = get_option('koux_wc_sync_options', []);
    $terminos_garantia = $opts['garantia_terminos'] ?? '';
}

// ── Helpers ──
function koux_fmt_price($val) { return '$' . number_format((float) $val, 2, ',', '.'); }
function koux_fmt_date_ar($date_str) {
    if (!$date_str) return '—';
    try { return (new DateTime($date_str))->format('d/m/Y'); } catch (\Exception $e) { return $date_str; }
}
function koux_fmt_datetime_ar($date_str) {
    if (!$date_str) return '—';
    try { return (new DateTime($date_str))->format('d/m/Y H:i'); } catch (\Exception $e) { return $date_str; }
}

// ── Set page title ──
add_filter('pre_get_document_title', function($title) use ($pedido_id) {
    return 'Seguimiento de Pedido #' . $pedido_id . ' — ' . get_bloginfo('name');
});

$d = $django['data'] ?? [];
?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo('charset'); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex,nofollow">
<?php wp_head(); ?>
<style>
:root {
    --koux-bg: #0f0f0f;
    --koux-card: #1a1a1a;
    --koux-border: #2d2d2d;
    --koux-text: #e0e0e0;
    --koux-muted: #9ca3af;
    --koux-primary: #818cf8;
    --koux-accent: #f59e0b;
    --koux-success: #4ade80;
    --koux-danger: #f87171;
    --koux-radius: 12px;
    --koux-shadow: 0 1px 3px rgba(0,0,0,0.3),0 1px 2px rgba(0,0,0,0.2);
}
* { box-sizing: border-box; }
body { margin: 0; background: var(--koux-bg); color: var(--koux-text); font-family: -apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif; line-height: 1.6; }
.koux-track-wrap { max-width: 800px; margin: 0 auto; padding: 20px 16px 40px; }

.koux-track-header { text-align: center; margin-bottom: 28px; }
.koux-track-header h1 { font-size: clamp(1.3rem,4vw,1.8rem); font-weight: 600; margin: 0 0 4px; letter-spacing: -0.02em; }
.koux-track-header .subtitle { color: var(--koux-muted); font-size: 0.95rem; }

.koux-card { background: var(--koux-card); border: 1px solid var(--koux-border); border-radius: var(--koux-radius); box-shadow: var(--koux-shadow); padding: 20px; margin-bottom: 16px; }
.koux-card-title { font-size: 1rem; font-weight: 700; margin: 0 0 12px; display: flex; align-items: center; gap: 8px; letter-spacing: -0.01em; }
.koux-card-title .icon { font-size: 1.2rem; }

.koux-badge { display: inline-flex; align-items: center; gap: 4px; padding: 3px 10px; border-radius: 20px; font-size: 0.8rem; font-weight: 600; white-space: nowrap; }
.koux-badge-vigente { background: #14532d; color: #86efac; }
.koux-badge-vencida { background: #450a0a; color: #fca5a5; }

.koux-summary { display: grid; grid-template-columns: repeat(auto-fit, minmax(140px, 1fr)); gap: 12px; }
.koux-summary-item { text-align: center; padding: 12px 8px; background: var(--koux-bg); border-radius: 8px; }
.koux-summary-item .label { font-size: 0.75rem; color: var(--koux-muted); text-transform: uppercase; letter-spacing: 0.04em; margin-bottom: 4px; }
.koux-summary-item .value { font-size: 1.1rem; font-weight: 700; }

/* ── Tabla responsive con scroll horizontal ── */
.koux-table-wrap { overflow-x: auto; -webkit-overflow-scrolling: touch; margin: 0 -4px; }
.koux-table-wrap table { min-width: 480px; }
.koux-prod-table { width: 100%; border-collapse: collapse; font-size: 0.9rem; }
.koux-prod-table th { text-align: left; font-size: 0.75rem; text-transform: uppercase; letter-spacing: 0.04em; color: var(--koux-muted); padding: 8px 10px; border-bottom: 2px solid var(--koux-border); }
.koux-prod-table td { padding: 10px; border-bottom: 1px solid var(--koux-border); vertical-align: middle; }
.koux-prod-table tr:last-child td { border-bottom: none; }
.koux-prod-dot { display: inline-block; width: 10px; height: 10px; border-radius: 50%; margin-right: 6px; flex-shrink: 0; }

.koux-timeline { position: relative; padding-left: 28px; }
.koux-timeline::before { content: ''; position: absolute; left: 11px; top: 4px; bottom: 4px; width: 2px; background: var(--koux-border); }
.koux-tl-item { position: relative; margin-bottom: 16px; padding-left: 8px; }
.koux-tl-item:last-child { margin-bottom: 0; }
.koux-tl-dot { position: absolute; left: -21px; top: 4px; width: 12px; height: 12px; border-radius: 50%; background: var(--koux-primary); border: 2px solid #1a1a1a; box-shadow: 0 0 0 2px var(--koux-primary); }
.koux-tl-dot.pending { background: #1a1a1a; box-shadow: 0 0 0 2px var(--koux-border); }
.koux-tl-state { font-weight: 700; font-size: 0.95rem; }
.koux-tl-date { font-size: 0.8rem; color: var(--koux-muted); margin-top: 2px; }
.koux-tl-extra { font-size: 0.82rem; color: var(--koux-muted); margin-top: 4px; padding: 6px 10px; background: var(--koux-bg); border-radius: 6px; }

.koux-tl-extra details { width: 100%; }
.koux-tl-extra summary { cursor:pointer; font-weight:600; font-size:0.82rem; color:var(--koux-primary); }
.koux-tl-extra .tl-table-wrap { margin-top: 8px; overflow-x: auto; -webkit-overflow-scrolling: touch; }
.koux-tl-extra .tl-table-wrap table { min-width: 300px; }

.koux-garantia-expand { display: none; margin-top: 12px; padding: 14px; background: var(--koux-bg); border-radius: 8px; font-size: 0.88rem; line-height: 1.7; border-left: 3px solid var(--koux-primary); }
.koux-garantia-expand h4,.koux-garantia-expand h5 { margin: 0 0 8px; }
.koux-garantia-expand p { margin: 0 0 8px; }
.koux-garantia-expand *:last-child { margin-bottom: 0; }
.koux-garantia-toggle { background: none; border: none; color: var(--koux-primary); cursor: pointer; font-size: 0.88rem; font-weight: 600; padding: 0; text-decoration: underline; text-underline-offset: 3px; min-height: 44px; }

.koux-data-row { display: flex; gap: 8px; margin-bottom: 6px; font-size: 0.92rem; }
.koux-data-row .key { color: var(--koux-muted); min-width: 90px; flex-shrink: 0; }

.koux-alert { padding: 12px 16px; border-radius: 8px; font-size: 0.9rem; margin-bottom: 16px; display: flex; align-items: flex-start; gap: 8px; }
.koux-alert-info    { background: #1e293b; color: #93c5fd; border: 1px solid #334155; }
.koux-alert-warning { background: #292524; color: #fcd34d; border: 1px solid #44403c; }
.koux-alert-error   { background: #2d1b1b; color: #fca5a5; border: 1px solid #3b2020; }

@media (max-width: 600px) {
    .koux-track-wrap { padding: 12px 10px 30px; }
    .koux-card { padding: 14px; }
    .koux-summary { grid-template-columns: repeat(2,1fr); gap: 8px; }
    .koux-prod-table { font-size: 0.8rem; }
    .koux-prod-table th,.koux-prod-table td { padding: 6px 6px; }
    .koux-data-row { flex-direction: column; gap: 2px; }
    .koux-data-row .key { min-width: auto; }
}

@media (max-width: 400px) {
    .koux-summary { grid-template-columns: 1fr; }
}
</style>
</head>
<body <?php body_class(); ?>>
<?php wp_body_open(); ?>

<?php get_header(); ?>

<div class="koux-track-wrap">

    <div class="koux-track-header">
        <h1>📦 Seguimiento de tu Pedido</h1>
        <p class="subtitle">Pedido <strong>#<?php echo $pedido_id; ?></strong></p>
    </div>

    <?php if (!$django['found']): ?>
        <div class="koux-alert koux-alert-error">
            <span>🔍</span>
            <span><strong>Pedido #<?php echo $pedido_id; ?> no encontrado.</strong><br>
            Verificá el número de orden. Si creés que es un error, contactanos.</span>
        </div>

    <?php elseif ($django['found'] && !empty($django['error'])): ?>
        <div class="koux-alert koux-alert-warning">
            <span>⚠️</span>
            <span>Error al cargar la información: <?php echo esc_html($django['error']); ?></span>
        </div>

    <?php else: ?>
        <?php /* ── 1. RESUMEN ── */ ?>
        <div class="koux-card">
            <div class="koux-card-title"><span class="icon">📦</span> Resumen del Pedido</div>
            <div class="koux-summary">
                <div class="koux-summary-item">
                    <div class="label">Fecha</div>
                    <div class="value"><?php echo esc_html(koux_fmt_date_ar($d['fecha_creacion'])); ?></div>
                </div>
                <div class="koux-summary-item">
                    <div class="label">Estado</div>
                    <div class="value" style="color:<?php echo esc_attr($d['estado_logistico_color'] ?? '#6366f1'); ?>">
                        <?php echo esc_html($d['estado_logistico_nombre'] ?? 'Pendiente'); ?>
                    </div>
                </div>
                <div class="koux-summary-item">
                    <div class="label">Total</div>
                    <div class="value"><?php echo esc_html(koux_fmt_price($d['monto_total'])); ?></div>
                </div>
                <div class="koux-summary-item">
                    <div class="label">Moneda</div>
                    <div class="value" style="font-size:0.95rem;">
                        <?php echo esc_html($d['moneda_pago'] ?? 'ARS'); ?>
                    </div>
                </div>
                <?php if ($d['requiere_envio']): ?>
                <div class="koux-summary-item">
                    <div class="label">Envío</div>
                    <div class="value" style="font-size:0.85rem;"><?php echo esc_html($d['estado_envio_label']); ?></div>
                </div>
                <?php endif; ?>
            </div>
        </div>

        <?php /* ── 2. DATOS DEL CLIENTE ── */ ?>
        <div class="koux-card">
            <div class="koux-card-title"><span class="icon">👤</span> Datos del Cliente</div>
            <?php if (!empty($d['nombre_comprador'])): ?>
            <div class="koux-data-row"><span class="key">Nombre</span> <strong><?php echo esc_html($d['nombre_comprador']); ?></strong></div>
            <?php endif; ?>
            <?php if (!empty($d['telefono_envio'])): ?>
            <div class="koux-data-row"><span class="key">Teléfono</span> <?php echo esc_html($d['telefono_envio']); ?></div>
            <?php endif; ?>
            <?php if (!empty($d['notas'])): ?>
            <div class="koux-data-row"><span class="key">Notas</span> <?php echo esc_html($d['notas']); ?></div>
            <?php endif; ?>
            <?php if (empty($d['nombre_comprador']) && empty($d['telefono_envio']) && empty($d['notas'])): ?>
            <p style="color:var(--koux-muted);text-align:center;">Sin datos de cliente registrados.</p>
            <?php endif; ?>
        </div>

        <?php /* ── 3. PRODUCTOS ── */ ?>
        <div class="koux-card">
            <div class="koux-card-title"><span class="icon">🛒</span> Productos (<?php echo count($d['items']); ?>)</div>
            <?php if (!empty($d['items'])): ?>
            <div class="koux-table-wrap">
            <table class="koux-prod-table">
                <thead><tr><th>Producto</th><th>Detalle</th><th style="text-align:right;">Precio</th><th>Estado</th></tr></thead>
                <tbody>
                    <?php foreach ($d['items'] as $item):
                        $nombre = $item['modelo_nombre'] ?: ($item['descripcion'] ?: 'Producto');
                        $detalle = trim(
                            ($item['modelo_talle'] ? 'Talle ' . esc_html($item['modelo_talle']) : '') .
                            ($item['modelo_color'] ? ' · ' . esc_html($item['modelo_color']) : '') .
                            ($item['modelo_genero'] ? ' · ' . esc_html($item['modelo_genero']) : '')
                        );
                    ?>
                    <tr>
                        <td><strong><?php echo esc_html($nombre); ?></strong></td>
                        <td style="color:var(--koux-muted);font-size:0.85rem;"><?php echo $detalle ?: '—'; ?></td>
                        <td style="text-align:right;font-weight:600;"><?php echo esc_html(koux_fmt_price($item['precio_final_cobrado'])); ?></td>
                        <td>
                            <span style="display:inline-flex;align-items:center;gap:4px;">
                                <span class="koux-prod-dot" style="background:<?php echo esc_attr($item['estado_produccion_color']); ?>;"></span>
                                <span style="font-size:0.82rem;"><?php echo esc_html($item['estado_produccion_icon'] . ' ' . $item['estado_produccion_label']); ?></span>
                            </span>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            </div>
            <?php else: ?>
            <p style="color:var(--koux-muted);text-align:center;">Sin productos registrados.</p>
            <?php endif; ?>
        </div>

        <?php /* ── 4. TRACKING ── */ ?>
        <?php if (!empty($d['tracking'])): ?>
        <div class="koux-card">
            <div class="koux-card-title"><span class="icon">🚚</span> Seguimiento de Envío</div>
            <div class="koux-timeline">
                <?php
                $mostrados = [];
                foreach ($d['tracking'] as $t):
                    $mostrados[] = $t['estado'];
                ?>
                <div class="koux-tl-item">
                    <div class="koux-tl-dot"></div>
                    <div class="koux-tl-state"><?php
                    if (class_exists('KouxFlexible_WC_Integration')) {
                        echo esc_html(KouxFlexible_WC_Integration::estado_envio_label($t['estado']));
                    } else {
                        echo esc_html($t['estado']);
                    }
                    ?></div>
                    <div class="koux-tl-date"><?php echo esc_html(koux_fmt_datetime_ar($t['fecha'])); ?></div>
                    <?php if (!empty($t['numero_seguimiento'])): ?>
                    <div class="koux-tl-extra">
                        📮 Tracking:
                        <a href="https://www.correoargentino.com.ar/formularios/ondnc?numero=<?php echo urlencode($t['numero_seguimiento']); ?>"
                           target="_blank" rel="noopener noreferrer"
                           style="font-weight:700;color:var(--koux-primary);text-decoration:underline;">
                            <?php echo esc_html($t['numero_seguimiento']); ?>
                        </a>
                        <?php if (!empty($t['correo_estado'])): ?>
                        · <span style="font-weight:600;"><?php echo esc_html($t['correo_estado']); ?></span>
                        <?php else: ?>
                        · <span style="font-weight:400;color:var(--koux-muted);">⏳ Consultando estado automáticamente…</span>
                        <?php endif; ?>
                        <?php if (!empty($t['correo_consultado_en'])): ?>
                        <br><span style="font-size:0.75rem;color:var(--koux-muted);">Última actualización: <?php echo esc_html(koux_fmt_datetime_ar($t['correo_consultado_en'])); ?></span>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>

                    <?php if (!empty($t['correo_eventos_json'])): ?>
                    <?php
                        $eventos = json_decode($t['correo_eventos_json'], true);
                        if (is_array($eventos) && count($eventos) > 0):
                    ?>
                    <div class="koux-tl-extra" style="margin-top:8px;">
                        <details>
                            <summary>
                                📋 Historial Correo Argentino (<?php echo count($eventos); ?> eventos)
                            </summary>
                            <div class="tl-table-wrap">
                                <table style="width:100%;font-size:0.78rem;border-collapse:collapse;">
                                    <thead>
                                        <tr style="background:var(--koux-bg);text-align:left;">
                                            <th style="padding:6px 8px;border-bottom:1px solid var(--koux-border);">Fecha</th>
                                            <th style="padding:6px 8px;border-bottom:1px solid var(--koux-border);">Estado</th>
                                            <th style="padding:6px 8px;border-bottom:1px solid var(--koux-border);">Sucursal</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($eventos as $ev): ?>
                                        <tr>
                                            <td style="padding:4px 8px;border-bottom:1px solid var(--koux-border);white-space:nowrap;">
                                                <?php echo esc_html($ev['fecha'] ?? '—'); ?>
                                            </td>
                                            <td style="padding:4px 8px;border-bottom:1px solid var(--koux-border);font-weight:600;">
                                                <?php echo esc_html($ev['estado'] ?? '—'); ?>
                                            </td>
                                            <td style="padding:4px 8px;border-bottom:1px solid var(--koux-border);color:var(--koux-muted);">
                                                <?php echo esc_html($ev['sucursal'] ?? '—'); ?>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </details>
                    </div>
                    <?php endif; ?>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
                <?php
                if (!in_array('ENTREGADO', $mostrados)):
                    $pendientes = ['ENVIAR', 'EN_CAMINO', 'ENTREGADO'];
                    foreach ($pendientes as $ep):
                        if (in_array($ep, $mostrados)) continue;
                ?>
                <div class="koux-tl-item" style="opacity:0.5;">
                    <div class="koux-tl-dot pending"></div>
                    <div class="koux-tl-state"><?php
                    if (class_exists('KouxFlexible_WC_Integration')) {
                        echo esc_html(KouxFlexible_WC_Integration::estado_envio_label($ep));
                    } else { echo esc_html($ep); }
                    ?></div>
                    <div class="koux-tl-date">Pendiente</div>
                </div>
                <?php endforeach; endif; ?>
            </div>
        </div>
        <?php endif; ?>

        <?php /* ── 5. PAGOS ── */ ?>
        <div class="koux-card">
            <div class="koux-card-title"><span class="icon">💳</span> Pagos</div>
            <?php
            $total = (float) $d['monto_total'];
            $sena = (float) $d['monto_sena'];
            $pagos_list = $d['pagos'] ?? [];
            $pagado = $sena;
            foreach ($pagos_list as $pp) { $pagado += (float) ($pp['monto'] ?? 0); }
            $pendiente = max(0, $total - $pagado);
            ?>
            <div class="koux-summary" style="margin-bottom:12px;">
                <div class="koux-summary-item">
                    <div class="label">Total</div>
                    <div class="value"><?php echo esc_html(koux_fmt_price($total)); ?></div>
                </div>
                <div class="koux-summary-item">
                    <div class="label">Pagado</div>
                    <div class="value" style="color:var(--koux-success);"><?php echo esc_html(koux_fmt_price($pagado)); ?></div>
                </div>
                <div class="koux-summary-item">
                    <div class="label">Pendiente</div>
                    <div class="value" style="color:<?php echo $pendiente > 0 ? 'var(--koux-danger)' : 'var(--koux-success)'; ?>;">
                        <?php echo esc_html(koux_fmt_price($pendiente)); ?>
                    </div>
                </div>
            </div>
            <?php if (!empty($pagos_list) || $sena > 0): ?>
            <div class="koux-table-wrap">
            <table class="koux-prod-table" style="font-size:0.82rem;">
                <thead><tr><th>Fecha</th><th>Método</th><th style="text-align:right;">Monto</th></tr></thead>
                <tbody>
                    <?php if ($sena > 0): ?>
                    <tr><td><?php echo esc_html(koux_fmt_date_ar($d['fecha_creacion'])); ?></td><td>Seña inicial</td><td style="text-align:right;font-weight:600;"><?php echo esc_html(koux_fmt_price($sena)); ?></td></tr>
                    <?php endif; ?>
                    <?php foreach ($pagos_list as $pp): ?>
                    <tr>
                        <td><?php echo esc_html(koux_fmt_datetime_ar($pp['fecha'])); ?></td>
                        <td><?php echo esc_html($pp['metodo_pago'] ?? '—'); ?></td>
                        <td style="text-align:right;font-weight:600;"><?php echo esc_html(koux_fmt_price($pp['monto'])); ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            </div>
            <?php endif; ?>
        </div>

        <?php /* ── 6. GARANTÍA ── */ ?>
        <?php if ($garantia): ?>
        <div class="koux-card">
            <div class="koux-card-title"><span class="icon">🛡️</span> Garantía (<?php echo (int) $garantia['duracion_anios']; ?> año<?php echo $garantia['duracion_anios'] != 1 ? 's' : ''; ?>)</div>
            <div class="koux-summary" style="margin-bottom:8px;">
                <div class="koux-summary-item">
                    <div class="label">Estado</div>
                    <div class="value"><span class="koux-badge <?php echo $garantia['vigente'] ? 'koux-badge-vigente' : 'koux-badge-vencida'; ?>"><?php echo $garantia['vigente'] ? '✅ Vigente' : '❌ Vencida'; ?></span></div>
                </div>
                <div class="koux-summary-item">
                    <div class="label">Fecha de Compra</div>
                    <div class="value" style="font-size:0.95rem;"><?php echo esc_html($garantia['fecha_compra']); ?></div>
                </div>
                <div class="koux-summary-item">
                    <div class="label">Vencimiento</div>
                    <div class="value" style="font-size:0.95rem;"><?php echo esc_html($garantia['fecha_vencimiento']); ?></div>
                </div>
                <?php if ($garantia['vigente']): ?>
                <div class="koux-summary-item">
                    <div class="label">Días Restantes</div>
                    <div class="value" style="font-size:0.95rem;"><?php echo (int) $garantia['dias_restantes']; ?> días</div>
                </div>
                <?php endif; ?>
            </div>
            <?php if (!empty($terminos_garantia)): ?>
            <div style="margin-top:8px;">
                <button class="koux-garantia-toggle" onclick="var el=document.getElementById('koux-garantia-content');el.style.display=el.style.display==='block'?'none':'block';this.textContent=el.style.display==='block'?'📋 Ocultar bases y condiciones ▲':'📋 Ver bases y condiciones ▼';">📋 Ver bases y condiciones ▼</button>
                <div id="koux-garantia-content" class="koux-garantia-expand"><?php echo wp_kses_post($terminos_garantia); ?></div>
            </div>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <?php /* ── 7. DATOS DE ENTREGA ── */ ?>
        <?php if ($d['requiere_envio']): ?>
        <div class="koux-card">
            <div class="koux-card-title"><span class="icon">📍</span> Datos de Entrega</div>
            <?php if (!empty($d['direccion_envio'])): ?>
            <div class="koux-data-row"><span class="key">Dirección</span> <strong><?php echo esc_html($d['direccion_envio']); ?></strong></div>
            <?php endif; ?>
            <?php if (!empty($d['localidad_envio'])): ?>
            <div class="koux-data-row"><span class="key">Localidad</span> <?php echo esc_html($d['localidad_envio']); ?></div>
            <?php endif; ?>
            <?php if (!empty($d['telefono_envio'])): ?>
            <div class="koux-data-row"><span class="key">Teléfono</span> <?php echo esc_html($d['telefono_envio']); ?></div>
            <?php endif; ?>
        </div>
        <?php endif; ?>

    <?php endif; ?>

    <p style="text-align:center;margin-top:24px;font-size:0.82rem;color:var(--koux-muted);">
        ¿Tenés dudas? Contactanos.<br>
        <a href="<?php echo esc_url(home_url('/')); ?>" style="color:var(--koux-primary);">← Volver a la tienda</a>
    </p>
</div>

<?php get_footer(); ?>
<?php wp_footer(); ?>
</body>
</html>
