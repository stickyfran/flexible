<?php
/**
 * Template: Koux Uruguay Module — Mobile-first PWA
 *
 * Completely local, independent inventory management for camperas.
 * PIN-protected (2003), cookie-cached for 30 days.
 * Designed as a PWA for standalone mobile usage.
 *
 * @package KouxFlexible_WC_Integration
 */
if (!defined('ABSPATH')) { exit; }

$ajax_url = admin_url('admin-ajax.php');
$nonce = wp_create_nonce('koux_uruguay');
?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo('charset'); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover, maximum-scale=1.0, user-scalable=no">
<meta name="theme-color" content="#0f0f0f">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
<meta name="apple-mobile-web-app-title" content="Koux Uruguay">
<meta name="mobile-web-app-capable" content="yes">
<link rel="manifest" href="<?php echo esc_url(rest_url('koux-sync/v1/uruguay-manifest')); ?>">
<link rel="apple-touch-icon" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 180 180'%3E%3Crect width='180' height='180' rx='30' fill='%230f0f0f'/%3E%3Ctext x='90' y='122' font-size='100' font-family='Arial' text-anchor='middle' fill='%2310b981'%3EU%3C/text%3E%3C/svg%3E">
<link rel="icon" href="<?php echo esc_url(get_site_icon_url() ?: home_url('/favicon.ico')); ?>">
<meta name="robots" content="noindex,nofollow">
<title>Koux Uruguay</title>
<?php wp_head(); ?>
<style>
/* ─── RESET & VARIABLES ─── */
*, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
:root {
    --bg: #0f0f0f;
    --card: #1a1a1a;
    --card-hover: #1e1e2e;
    --border: #2d2d2d;
    --text: #e0e0e0;
    --muted: #888;
    --green: #10b981;
    --red: #ef4444;
    --orange: #f59e0b;
    --blue: #3b82f6;
    --radius: 12px;
    --touch: 48px;
    --safe-bottom: env(safe-area-inset-bottom, 0px);
    --safe-top: env(safe-area-inset-top, 0px);
}
html, body {
    height: 100%;
    overflow: hidden;
}
body {
    background: var(--bg);
    color: var(--text);
    font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif;
    font-size: 16px;
    line-height: 1.5;
    -webkit-font-smoothing: antialiased;
    -webkit-tap-highlight-color: transparent;
    max-width: 480px;
    margin: 0 auto;
    padding-top: var(--safe-top);
    padding-bottom: var(--safe-bottom);
    position: relative;
}

/* ─── APP SHELL ─── */
#app {
    height: 100%;
    display: flex;
    flex-direction: column;
    overflow: hidden;
}
.app-header {
    padding: 12px 16px;
    border-bottom: 1px solid var(--border);
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-shrink: 0;
    background: var(--bg);
    z-index: 10;
}
.app-header h1 {
    font-size: 18px;
    font-weight: 700;
    letter-spacing: -0.3px;
}
.app-header .badge {
    font-size: 12px;
    color: var(--muted);
    background: var(--card);
    padding: 4px 10px;
    border-radius: 20px;
}
.scroll-area {
    flex: 1;
    overflow-y: auto;
    -webkit-overflow-scrolling: touch;
    padding: 12px 12px 80px;
}

/* ─── PIN GATE ─── */
#pin-gate {
    position: fixed;
    inset: 0;
    z-index: 1000;
    background: var(--bg);
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    padding: 24px;
    transition: opacity 0.3s ease, transform 0.3s ease;
}
#pin-gate.hidden {
    opacity: 0;
    pointer-events: none;
    transform: scale(1.05);
}
#pin-gate .logo {
    font-size: 42px;
    margin-bottom: 4px;
}
#pin-gate h2 {
    font-size: 22px;
    font-weight: 700;
    margin-bottom: 4px;
}
#pin-gate .sub {
    color: var(--muted);
    font-size: 14px;
    margin-bottom: 32px;
}
.pin-display {
    font-size: 32px;
    font-weight: 700;
    letter-spacing: 16px;
    text-align: center;
    min-height: 48px;
    margin-bottom: 24px;
    color: var(--text);
    font-variant-numeric: tabular-nums;
}
.pin-display .dot {
    display: inline-block;
    width: 16px;
    height: 16px;
    border-radius: 50%;
    margin: 0 6px;
    vertical-align: middle;
    transition: background 0.15s ease, transform 0.15s ease;
}
.pin-display .dot.filled { background: var(--green); transform: scale(1.2); }
.pin-display .dot.empty { background: var(--border); }
.pin-error {
    font-size: 13px;
    color: var(--red);
    min-height: 20px;
    margin-bottom: 16px;
    text-align: center;
}
.pin-keypad {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 12px;
    max-width: 280px;
    width: 100%;
}
.pin-keypad button {
    height: 64px;
    border: none;
    border-radius: var(--radius);
    font-size: 24px;
    font-weight: 600;
    background: var(--card);
    color: var(--text);
    cursor: pointer;
    touch-action: manipulation;
    transition: background 0.15s ease, transform 0.1s ease;
    -webkit-tap-highlight-color: transparent;
    min-height: var(--touch);
}
.pin-keypad button:active { background: var(--card-hover); transform: scale(0.95); }
.pin-keypad .key-clear { font-size: 18px; color: var(--muted); }
.pin-keypad .key-empty { background: transparent; pointer-events: none; }

/* ─── MODELO CARD ─── */
.modelo-card {
    background: var(--card);
    border-radius: var(--radius);
    padding: 16px;
    margin-bottom: 10px;
    border: 1px solid var(--border);
    display: flex;
    align-items: center;
    gap: 12px;
    animation: slideIn 0.25s ease both;
}
.modelo-card.out-of-stock { opacity: 0.5; }
.modelo-card .info { flex: 1; min-width: 0; }
.modelo-card .info .name {
    font-size: 16px;
    font-weight: 600;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.modelo-card .info .talle {
    font-size: 13px;
    color: var(--muted);
    margin-top: 1px;
}
.modelo-card .stock {
    font-size: 28px;
    font-weight: 600;
    color: var(--green);
    min-width: 48px;
    text-align: center;
    font-variant-numeric: tabular-nums;
    transition: transform 0.2s ease;
}
.modelo-card .stock.zero { color: var(--muted); }
.modelo-card .stock.pulse { animation: pulse 0.3s ease; }
.modelo-card .actions {
    display: flex;
    flex-direction: column;
    gap: 6px;
}
.modelo-card .actions button {
    min-height: var(--touch);
    min-width: var(--touch);
    border: none;
    border-radius: 8px;
    font-size: 13px;
    font-weight: 600;
    padding: 6px 14px;
    cursor: pointer;
    touch-action: manipulation;
    transition: transform 0.1s ease, opacity 0.15s ease;
}
.modelo-card .actions button:active { transform: scale(0.92); }
.modelo-card .actions .btn-vender {
    background: var(--red);
    color: #fff;
}
.modelo-card .actions .btn-vender:disabled { opacity: 0.3; }
.modelo-card .actions .btn-edit {
    background: var(--card-hover);
    color: var(--muted);
    padding: 6px 10px;
    font-size: 12px;
}
.modelo-card .actions .btn-edit:disabled { opacity: 0.3; }

/* ─── MODEL GROUP ─── */
.modelo-group {
    background: var(--card);
    border-radius: var(--radius);
    margin-bottom: 10px;
    border: 1px solid var(--border);
    overflow: hidden;
    animation: slideIn 0.25s ease both;
}
.modelo-group .group-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 10px 14px 6px;
}
.modelo-group .group-name {
    font-size: 16px;
    font-weight: 700;
}
.modelo-group .group-total {
    font-size: 22px;
    font-weight: 600;
    color: var(--green);
    font-variant-numeric: tabular-nums;
}
.modelo-group .group-rows { border-top: 1px solid var(--border); }
.modelo-group .group-row {
    display: flex;
    align-items: center;
    padding: 5px 14px;
    gap: 8px;
    font-size: 14px;
    border-bottom: 1px solid var(--border);
}
.modelo-group .group-row:last-child { border-bottom: none; }
.modelo-group .group-row.zero { opacity: 0.4; }
.modelo-group .row-talle {
    font-weight: 600;
    min-width: 32px;
    color: var(--muted);
}
.modelo-group .row-stock {
    flex: 1;
    font-weight: 700;
    font-size: 16px;
    color: var(--green);
    font-variant-numeric: tabular-nums;
}
.modelo-group .row-stock.zero { color: var(--muted); }
.modelo-group .btn-vender-sm {
    min-height: 30px;
    border: none;
    border-radius: 6px;
    font-size: 11px;
    font-weight: 700;
    padding: 3px 10px;
    cursor: pointer;
    touch-action: manipulation;
    background: var(--red);
    color: #fff;
    transition: transform 0.1s ease;
}
.modelo-group .btn-vender-sm:active { transform: scale(0.92); }
.modelo-group .btn-vender-sm:disabled { opacity: 0.3; }
.modelo-group .btn-edit-sm {
    min-height: 30px;
    border: 1px solid var(--border);
    border-radius: 6px;
    font-size: 11px;
    padding: 3px 7px;
    cursor: pointer;
    touch-action: manipulation;
    background: transparent;
    color: var(--muted);
    transition: transform 0.1s ease;
}
.modelo-group .btn-edit-sm:active { transform: scale(0.92); }

/* ─── MODEL PICKER ─── */
.model-picker {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin-bottom: 12px;
}
.model-picker .pick-btn {
    min-height: 38px;
    padding: 6px 16px;
    border: 1px solid var(--border);
    border-radius: 8px;
    background: var(--bg);
    color: var(--text);
    font-size: 14px;
    font-weight: 600;
    cursor: pointer;
    touch-action: manipulation;
    transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease, transform 0.15s ease;
}
.model-picker .pick-btn:active { transform: scale(0.95); background: var(--card-hover); }
.model-picker .pick-btn.selected {
    border-color: var(--green);
    background: rgba(16,185,129,0.15);
    color: var(--green);
}
.model-picker .pick-btn.add-new {
    border-style: dashed;
    border-color: var(--muted);
    color: var(--muted);
}

/* ─── TIMELINE NOTES ─── */
.tl-notes {
    margin-top: 6px;
    padding: 6px 10px;
    background: rgba(255,255,255,0.04);
    border-radius: 6px;
    font-size: 13px;
    color: var(--muted);
    line-height: 1.4;
    cursor: pointer;
    border: 1px dashed transparent;
    transition: border-color 0.15s ease;
}
.tl-notes:hover { border-color: var(--border); }
.tl-notes-edit { margin-top: 6px; }
.notes-textarea {
    width: 100%;
    padding: 8px 10px;
    border: 1px solid var(--border);
    border-radius: 6px;
    background: var(--bg);
    color: var(--text);
    font-size: 13px;
    font-family: inherit;
    resize: vertical;
    outline: none;
}
.notes-textarea:focus { border-color: var(--green); }
.notes-actions {
    display: flex;
    gap: 6px;
    margin-top: 4px;
}
.notes-actions button {
    min-height: 32px;
    border: none;
    border-radius: 6px;
    font-size: 12px;
    font-weight: 600;
    padding: 4px 14px;
    cursor: pointer;
    touch-action: manipulation;
    transition: transform 0.1s ease;
}
.notes-actions button:active { transform: scale(0.95); }
.notes-actions .notes-save {
    background: var(--green);
    color: #000;
}
.notes-actions .notes-cancel {
    background: var(--card-hover);
    color: var(--muted);
}

.intencion-picker-list .modelo-group .chip {
    min-height: 38px;
    padding: 6px 14px;
    border: 1px solid var(--border);
    border-radius: 8px;
    background: var(--bg);
    color: var(--text);
    font-size: 14px;
    font-weight: 600;
    cursor: pointer;
    touch-action: manipulation;
    transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease, transform 0.15s ease;
}
.intencion-picker-list .modelo-group .chip:active { transform: scale(0.95); }
.intencion-picker-list .modelo-group .chip.selected {
    border-color: var(--blue);
    background: rgba(59,130,246,0.15);
    color: var(--blue);
}

#cambio-lista .modelo-group .chip {
    min-height: 38px;
    padding: 6px 14px;
    border: 1px solid var(--border);
    border-radius: 8px;
    background: var(--bg);
    color: var(--text);
    font-size: 14px;
    font-weight: 600;
    cursor: pointer;
    touch-action: manipulation;
    transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease, transform 0.15s ease;
    font-variant-numeric: tabular-nums;
}
#cambio-lista .modelo-group .chip:active { transform: scale(0.95); background: var(--card-hover); }
#cambio-lista .modelo-group .chip:hover { border-color: var(--orange); }
    border-color: var(--blue);
    background: rgba(59,130,246,0.15);
    color: var(--blue);
}

/* ─── EMPTY STATE ─── */
.empty-state {
    text-align: center;
    padding: 48px 24px;
    color: var(--muted);
}
.empty-state .icon { font-size: 48px; margin-bottom: 12px; }

/* ─── HISTORIAL ─── */
.historial-section {
    margin-top: 24px;
}
.historial-section h3 {
    font-size: 15px;
    font-weight: 600;
    color: var(--muted);
    margin-bottom: 12px;
    padding: 0 4px;
    text-transform: uppercase;
    letter-spacing: 0.5px;
}
.historial-filters {
    display: flex;
    gap: 6px;
    margin-bottom: 14px;
    overflow-x: auto;
    -webkit-overflow-scrolling: touch;
    padding-bottom: 4px;
    scrollbar-width: none;
}
.historial-filters::-webkit-scrollbar { display: none; }
.historial-filter-btn {
    flex-shrink: 0;
    min-height: 32px;
    padding: 4px 12px;
    border: 1px solid var(--border);
    border-radius: 20px;
    background: var(--card);
    color: var(--muted);
    font-size: 12px;
    font-weight: 600;
    cursor: pointer;
    touch-action: manipulation;
    transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease, transform 0.15s ease;
    white-space: nowrap;
}
.historial-filter-btn:active { transform: scale(0.95); }
.historial-filter-btn.active {
    background: var(--green);
    color: #000;
    border-color: var(--green);
}
.timeline {
    position: relative;
    padding-left: 28px;
}
.timeline::before {
    content: '';
    position: absolute;
    left: 10px;
    top: 8px;
    bottom: 8px;
    width: 2px;
    background: var(--border);
    border-radius: 2px;
}
.timeline-item {
    position: relative;
    padding: 10px 12px;
    margin-bottom: 6px;
    background: var(--card);
    border-radius: 10px;
    border: 1px solid var(--border);
    animation: fadeIn 0.25s ease both;
}
.timeline-item::before {
    content: '';
    position: absolute;
    left: -20px;
    top: 14px;
    width: 10px;
    height: 10px;
    border-radius: 50%;
    border: 2px solid var(--border);
    background: var(--bg);
}
.timeline-item.tipo-INCORPORACION::before { border-color: var(--green); background: var(--green); }
.timeline-item.tipo-VENTA::before { border-color: var(--red); background: var(--red); }
.timeline-item.tipo-CAMBIO::before { border-color: var(--orange); background: var(--orange); }
.timeline-item.tipo-FRANQUEADO::before { border-color: #a855f7; background: #a855f7; }
.timeline-item.tipo-FRANQUEO_CANCELADO::before { border-color: #94a3b8; background: #94a3b8; }
.timeline-item.tipo-PAGO_CLIENTE::before { border-color: #06b6d4; background: #06b6d4; }
.timeline-item.tipo-ROLLBACK::before { border-color: #8b5cf6; background: #8b5cf6; }
.timeline-item .tl-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 4px;
}
.timeline-item .tl-tipo {
    font-size: 11px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.5px;
    padding: 2px 8px;
    border-radius: 4px;
}
.tl-tipo.tipo-INCORPORACION { background: rgba(16,185,129,0.15); color: var(--green); }
.tl-tipo.tipo-VENTA { background: rgba(239,68,68,0.15); color: var(--red); }
.tl-tipo.tipo-CAMBIO { background: rgba(245,158,11,0.15); color: var(--orange); }
.tl-tipo.tipo-FRANQUEADO { background: rgba(168,85,247,0.15); color: #c084fc; }
.tl-tipo.tipo-FRANQUEO_CANCELADO { background: rgba(148,163,184,0.15); color: #94a3b8; }
.tl-tipo.tipo-PAGO_CLIENTE { background: rgba(6,182,212,0.15); color: #22d3ee; }
.tl-tipo.tipo-ROLLBACK { background: rgba(139,92,246,0.15); color: #a78bfa; }
.timeline-item .tl-fecha {
    font-size: 12px;
    color: var(--muted);
}
.timeline-item .tl-body {
    font-size: 14px;
}
.timeline-item .tl-body .modelo-name {
    font-weight: 600;
}
.timeline-item .tl-body .arrow { color: var(--muted); margin: 0 4px; }
.timeline-item .tl-actions {
    margin-top: 8px;
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 6px;
}
.timeline-item .tl-actions button {
    min-height: 34px;
    border: none;
    border-radius: 6px;
    font-size: 12px;
    font-weight: 600;
    padding: 6px 12px;
    cursor: pointer;
    touch-action: manipulation;
    background: var(--orange);
    color: #000;
    transition: transform 0.1s ease, opacity 0.15s ease;
}
.timeline-item .tl-actions button:active { transform: scale(0.95); }
.timeline-item .tl-actions .btn-intencion {
    background: var(--blue);
    color: #fff;
}
.timeline-item .tl-actions .btn-franqueado {
    background: #a855f7;
    color: #fff;
}
.timeline-item .tl-actions .btn-cancelar-franqueo {
    background: #2a2238;
    color: #d8b4fe;
    border: 1px solid rgba(168,85,247,0.4);
}
.timeline-item .tl-actions .badge-franqueado {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    font-size: 11px;
    font-weight: 700;
    background: rgba(168,85,247,0.18);
    color: #d8b4fe;
    padding: 4px 8px;
    border-radius: 4px;
    border: 1px solid rgba(168,85,247,0.3);
}
.load-more {
    display: block;
    width: 100%;
    padding: 12px;
    margin-top: 8px;
    border: 1px dashed var(--border);
    border-radius: var(--radius);
    background: transparent;
    color: var(--muted);
    font-size: 14px;
    cursor: pointer;
    touch-action: manipulation;
    text-align: center;
    transition: background 0.15s ease;
}
.load-more:active { background: var(--card); }

/* ─── FAB ─── */
.fab {
    position: fixed;
    bottom: calc(24px + var(--safe-bottom));
    right: calc(24px + env(safe-area-inset-right, 0px));
    width: 56px;
    height: 56px;
    border-radius: 50%;
    border: none;
    background: var(--green);
    color: #000;
    font-size: 28px;
    font-weight: 300;
    cursor: pointer;
    box-shadow: 0 4px 16px rgba(16,185,129,0.4);
    touch-action: manipulation;
    z-index: 50;
    display: flex;
    align-items: center;
    justify-content: center;
    transition: transform 0.2s ease, box-shadow 0.2s ease;
}
.fab:active { transform: scale(0.9); box-shadow: 0 2px 8px rgba(16,185,129,0.3); }
.fab.left {
    right: auto;
    left: calc(24px + env(safe-area-inset-left, 0px));
}

/* ─── BOTTOM SHEET ─── */
.sheet-overlay {
    position: fixed;
    inset: 0;
    background: rgba(0,0,0,0.6);
    z-index: 200;
    opacity: 0;
    transition: opacity 0.25s ease;
    pointer-events: none;
}
.sheet-overlay.open { opacity: 1; pointer-events: auto; }
.sheet {
    position: fixed;
    bottom: 0;
    left: 0;
    right: 0;
    max-width: 480px;
    margin: 0 auto;
    z-index: 201;
    background: var(--card);
    border-radius: 16px 16px 0 0;
    padding: 16px 20px calc(20px + var(--safe-bottom));
    transform: translateY(100%);
    transition: transform 0.3s cubic-bezier(0.32, 0.72, 0, 1);
    max-height: 85vh;
    overflow-y: auto;
}
.sheet.open { transform: translateY(0); }
.sheet .sheet-handle {
    width: 36px;
    height: 4px;
    border-radius: 2px;
    background: var(--border);
    margin: 0 auto 16px;
}
.sheet .sheet-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 16px;
}
.sheet .sheet-header h3 {
    font-size: 18px;
    font-weight: 700;
}
.sheet .sheet-close {
    width: 36px;
    height: 36px;
    border: none;
    border-radius: 50%;
    background: var(--card-hover);
    color: var(--muted);
    font-size: 18px;
    cursor: pointer;
    touch-action: manipulation;
    display: flex;
    align-items: center;
    justify-content: center;
}
.sheet .sheet-close:active { background: var(--border); }

/* ─── FORM FIELDS ─── */
.form-group { margin-bottom: 16px; }
.form-group label {
    display: block;
    font-size: 13px;
    font-weight: 600;
    color: var(--muted);
    margin-bottom: 6px;
    text-transform: uppercase;
    letter-spacing: 0.3px;
}
.form-group input[type="text"],
.form-group input[type="number"] {
    width: 100%;
    padding: 12px 14px;
    border: 1px solid var(--border);
    border-radius: 8px;
    background: var(--bg);
    color: var(--text);
    font-size: 16px;
    outline: none;
    transition: border-color 0.15s ease;
    -webkit-appearance: none;
}
.form-group input:focus { border-color: var(--green); }

/* ─── TALLE CHIPS ─── */
.talle-chips {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
}
.talle-chips .chip {
    min-height: 44px;
    min-width: 44px;
    padding: 8px 16px;
    border: 1px solid var(--border);
    border-radius: 8px;
    background: var(--bg);
    color: var(--text);
    font-size: 14px;
    font-weight: 600;
    cursor: pointer;
    touch-action: manipulation;
    transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease, transform 0.15s ease;
    text-align: center;
}
.talle-chips .chip:active { transform: scale(0.95); }
.talle-chips .chip.selected {
    border-color: var(--green);
    background: rgba(16,185,129,0.15);
    color: var(--green);
}

/* ─── STEPPER ─── */
.stepper {
    display: flex;
    align-items: center;
    gap: 12px;
}
.stepper button {
    width: 48px;
    height: 48px;
    border: 1px solid var(--border);
    border-radius: 8px;
    background: var(--bg);
    color: var(--text);
    font-size: 22px;
    font-weight: 600;
    cursor: pointer;
    touch-action: manipulation;
    transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease, transform 0.15s ease;
    display: flex;
    align-items: center;
    justify-content: center;
}
.stepper button:active { background: var(--card-hover); transform: scale(0.95); }
.stepper .stepper-val {
    font-size: 24px;
    font-weight: 700;
    min-width: 40px;
    text-align: center;
    font-variant-numeric: tabular-nums;
}

/* ─── BUTTONS ─── */
.btn-primary {
    width: 100%;
    min-height: var(--touch);
    border: none;
    border-radius: 8px;
    background: var(--green);
    color: #000;
    font-size: 16px;
    font-weight: 700;
    cursor: pointer;
    touch-action: manipulation;
    transition: transform 0.1s ease, opacity 0.15s ease;
}
.btn-primary:active { transform: scale(0.98); }
.btn-primary:disabled { opacity: 0.4; }

/* ─── AUTOCOMPLETE SUGGESTIONS ─── */
.suggest-wrap { position: relative; }
.suggest-list {
    position: absolute;
    top: 100%;
    left: 0;
    right: 0;
    z-index: 50;
    background: var(--card);
    border: 1px solid var(--border);
    border-radius: 0 0 8px 8px;
    max-height: 200px;
    overflow-y: auto;
    display: none;
    box-shadow: 0 8px 24px rgba(0,0,0,0.4);
}
.suggest-list.open { display: block; }
.suggest-item {
    padding: 10px 14px;
    cursor: pointer;
    touch-action: manipulation;
    font-size: 15px;
    border-bottom: 1px solid var(--border);
    transition: background 0.1s ease;
    display: flex;
    justify-content: space-between;
    align-items: center;
}
.suggest-item:last-child { border-bottom: none; }
.suggest-item:active,
.suggest-item.highlight { background: var(--card-hover); }
.suggest-item .model-exists {
    font-size: 12px;
    color: var(--muted);
}

/* ─── TOAST ─── */
#toast-container {
    position: fixed;
    top: calc(16px + var(--safe-top));
    left: 16px;
    right: 16px;
    max-width: 448px;
    margin: 0 auto;
    z-index: 999;
    display: flex;
    flex-direction: column;
    gap: 8px;
    pointer-events: none;
}
.toast {
    padding: 12px 16px;
    border-radius: 10px;
    font-size: 14px;
    font-weight: 500;
    animation: toastIn 0.3s ease both;
    pointer-events: auto;
    box-shadow: 0 4px 12px rgba(0,0,0,0.3);
}
.toast.success { background: var(--green); color: #000; }
.toast.error { background: var(--red); color: #fff; }
.toast.info { background: var(--blue); color: #fff; }
.toast.removing { animation: toastOut 0.25s ease both; }

/* ─── SCROLLBAR ─── */
.scroll-area::-webkit-scrollbar { width: 4px; }
.scroll-area::-webkit-scrollbar-track { background: transparent; }
.scroll-area::-webkit-scrollbar-thumb { background: var(--border); border-radius: 2px; }

/* ─── TALLE LEGEND ─── */
.talle-legend {
    display: flex;
    justify-content: center;
    gap: 10px;
    padding: 12px 12px 4px;
    font-size: 10px;
    color: var(--muted);
    letter-spacing: 0.3px;
    font-variant-numeric: tabular-nums;
    opacity: 0.5;
    user-select: none;
}

/* ─── ANIMATIONS ─── */
@keyframes slideIn {
    from { opacity: 0; transform: translateY(12px); }
    to { opacity: 1; transform: translateY(0); }
}
@keyframes fadeIn {
    from { opacity: 0; }
    to { opacity: 1; }
}
@keyframes pulse {
    0% { transform: scale(1); }
    50% { transform: scale(1.2); }
    100% { transform: scale(1); }
}
@keyframes toastIn {
    from { opacity: 0; transform: translateY(-20px); }
    to { opacity: 1; transform: translateY(0); }
}
@keyframes toastOut {
    from { opacity: 1; transform: translateY(0); }
    to { opacity: 0; transform: translateY(-20px); }
}
@keyframes shake {
    0%, 100% { transform: translateX(0); }
    20% { transform: translateX(-12px); }
    40% { transform: translateX(12px); }
    60% { transform: translateX(-8px); }
    80% { transform: translateX(8px); }
}
.shake { animation: shake 0.4s ease; }
</style>
</head>
<body>

<div id="app">

    <!-- ═══ PIN GATE ═══ -->
    <div id="pin-gate">
        <div class="logo">🧥</div>
        <h2>Koux Uruguay</h2>
        <p class="sub">Ingresá el PIN para acceder</p>
        <div class="pin-display" id="pin-display">
            <span class="dot empty" data-i="0"></span>
            <span class="dot empty" data-i="1"></span>
            <span class="dot empty" data-i="2"></span>
            <span class="dot empty" data-i="3"></span>
        </div>
        <div class="pin-error" id="pin-error"></div>
        <div class="pin-keypad" id="pin-keypad">
            <button data-key="1">1</button>
            <button data-key="2">2</button>
            <button data-key="3">3</button>
            <button data-key="4">4</button>
            <button data-key="5">5</button>
            <button data-key="6">6</button>
            <button data-key="7">7</button>
            <button data-key="8">8</button>
            <button data-key="9">9</button>
            <button class="key-empty"></button>
            <button data-key="0">0</button>
            <button class="key-clear" data-key="clear">⌫</button>
        </div>
    </div>

    <!-- ═══ HEADER ═══ -->
    <div class="app-header">
        <h1>🧥 Uruguay</h1>
        <span class="badge" id="modelos-count">0</span>
    </div>

    <!-- ═══ SCROLL AREA ═══ -->
    <div class="scroll-area" id="scroll-area">

        <!-- Modelos List -->
        <div id="modelos-list"></div>

        <!-- Historial -->
        <div class="historial-section" id="historial-section">
            <h3>📋 Historial</h3>
            <div class="historial-filters" id="historial-filters">
                <button type="button" class="historial-filter-btn active" data-filter="">Todos</button>
                <button type="button" class="historial-filter-btn" data-filter="carga">Carga</button>
                <button type="button" class="historial-filter-btn" data-filter="venta">Venta</button>
                <button type="button" class="historial-filter-btn" data-filter="pagos">Pagos</button>
                <button type="button" class="historial-filter-btn" data-filter="franqueo">Franqueo</button>
            </div>
            <div class="timeline" id="timeline"></div>
            <button class="load-more" id="load-more" style="display:none;">Cargar más</button>
        </div>

        <!-- ═══ TALLE LEGEND ═══ -->
        <div class="talle-legend">
            <span>1-S</span>
            <span>2-M</span>
            <span>3-L</span>
            <span>4-XL</span>
            <span>5-XXL</span>
            <span>6-XXXL</span>
        </div>

    </div>

    <!-- ═══ FAB ═══ -->
    <button class="fab" id="fab-add" aria-label="Agregar modelo">+</button>

</div>

<!-- ═══ OVERLAY ═══ -->
<div class="sheet-overlay" id="sheet-overlay"></div>

<!-- ═══ MODELO SHEET ═══ -->
<div class="sheet" id="sheet-modelo">
    <div class="sheet-handle"></div>
    <div class="sheet-header">
        <h3 id="sheet-modelo-title">Nuevo Modelo</h3>
        <button class="sheet-close" id="sheet-modelo-close">✕</button>
    </div>
    <form id="form-modelo" autocomplete="off">
        <input type="hidden" name="id" id="modelo-id" value="0">

        <div class="form-group">
            <label>Modelo</label>
            <div class="model-picker" id="model-picker"></div>
            <div class="suggest-wrap" id="nombre-input-wrap" style="display:none;">
                <input type="text" id="modelo-nombre" name="nombre" placeholder="Nombre nuevo" required autocomplete="off">
                <div class="suggest-list" id="suggest-list"></div>
            </div>
        </div>

        <div class="form-group">
            <label>Talles <span style="font-weight:400;color:var(--muted);font-size:11px;">(podés seleccionar varios)</span></label>
            <div class="talle-chips" id="talle-chips">
                <?php $talles = ['XS','S','M','L','XL','XXL','XXXL','UNI']; foreach ($talles as $t): ?>
                <div class="chip" data-talle="<?php echo esc_attr($t); ?>"><?php echo esc_html($t); ?></div>
                <?php endforeach; ?>
            </div>
        </div>

        <div class="form-group" style="margin-bottom:12px;">
            <label style="font-size:11px;color:var(--muted);">Cantidad</label>
            <div class="stepper" style="gap:8px;">
                <button type="button" data-stepper="dec" style="width:36px;height:36px;font-size:16px;">−</button>
                <span class="stepper-val" id="stepper-val" style="font-size:18px;min-width:30px;">1</span>
                <button type="button" data-stepper="inc" style="width:36px;height:36px;font-size:16px;">+</button>
            </div>
            <input type="hidden" name="cantidad" id="modelo-cantidad" value="1">
        </div>

        <button type="submit" class="btn-primary" id="btn-guardar-modelo">Guardar</button>
    </form>
</div>

<!-- ═══ CAMBIO SHEET ═══ -->
<div class="sheet" id="sheet-cambio">
    <div class="sheet-handle"></div>
    <div class="sheet-header">
        <h3>Seleccionar reemplazo</h3>
        <button class="sheet-close" id="sheet-cambio-close">✕</button>
    </div>
    <p style="font-size:14px;color:var(--muted);margin-bottom:16px;" id="sheet-cambio-original"></p>
    <div id="cambio-lista"></div>
    <div id="cambio-empty" class="empty-state" style="display:none;">
        <div class="icon">📦</div>
        <p>No hay modelos con stock disponible</p>
    </div>
</div>

<!-- ═══ INTENCIÓN SHEET ═══ -->
<div class="sheet" id="sheet-intencion">
    <div class="sheet-handle"></div>
    <div class="sheet-header">
        <h3>Registrar intención</h3>
        <button class="sheet-close" id="sheet-intencion-close">✕</button>
    </div>
    <p style="font-size:14px;color:var(--muted);margin-bottom:12px;">Seleccioná el modelo y talle que el cliente realmente quería</p>
    <div class="intencion-picker-list" id="intencion-lista"></div>
    <button class="btn-primary" id="btn-intencion-guardar" disabled style="margin-top:12px;">Guardar intención</button>
</div>

<!-- ═══ TOAST CONTAINER ═══ -->
<div id="toast-container"></div>

<?php wp_footer(); ?>
<script>
(function() {
    'use strict';

    // ─── Constants ───
    const AJAX_URL = '<?php echo esc_js($ajax_url); ?>';
    const NONCE = '<?php echo esc_js($nonce); ?>';
    const PIN = '<?php echo esc_js(Koux_Uruguay::PIN); ?>';
    const COOKIE_NAME = '<?php echo esc_js(Koux_Uruguay::COOKIE_NAME); ?>';

    // ─── State ───
    let pinInput = '';
    let modelos = [];
    let historialPage = 1;
    let hasMoreHistorial = true;
    let isLoadingHistorial = false;
    let editandoId = 0;
    let currentFiltro = '';

    // ─── DOM refs ───
    const $ = (sel) => document.querySelector(sel);
    const $$ = (sel) => document.querySelectorAll(sel);

    const pinGate = $('#pin-gate');
    const pinDisplay = $('#pin-display');
    const pinError = $('#pin-error');
    const modelosList = $('#modelos-list');
    const modelosCount = $('#modelos-count');
    const timeline = $('#timeline');
    const loadMore = $('#load-more');
    const fab = $('#fab-add');
    const sheetOverlay = $('#sheet-overlay');
    const sheetModelo = $('#sheet-modelo');
    const sheetCambio = $('#sheet-cambio');
    const scrollArea = $('#scroll-area');

    // ─── Cookie helpers ───
    function getCookie(name) {
        const match = document.cookie.match(new RegExp('(^| )' + name + '=([^;]+)'));
        return match ? decodeURIComponent(match[2]) : null;
    }

    // ─── PIN Gate ───
    function checkPin() {
        // Try to load data first — if authorized, cookie is valid
        api('get_modelos').then(r => {
            modelos = r.data;
            hidePinGate();
            renderModelos();
            loadHistorial(true);
            loadNombres();
        }).catch(() => {
            // Not authorized — show PIN gate
            showPinGate();
        });
    }

    function showPinGate() {
        pinGate.classList.remove('hidden');
    }

    function hidePinGate() {
        pinGate.classList.add('hidden');
    }

    function updatePinDisplay() {
        const dots = pinDisplay.querySelectorAll('.dot');
        for (let i = 0; i < 4; i++) {
            const dot = dots[i];
            if (i < pinInput.length) {
                dot.className = 'dot filled';
            } else {
                dot.className = 'dot empty';
            }
        }
    }

    function handlePinKey(key) {
        if (key === 'clear') {
            pinInput = pinInput.slice(0, -1);
            pinError.textContent = '';
            updatePinDisplay();
            return;
        }
        if (pinInput.length >= 4) return;
        pinInput += key;
        updatePinDisplay();
        if (pinInput.length === 4) {
            // Auto-submit
            if (pinInput === PIN) {
                api('check_pin', {pin: PIN}).then(r => {
                    if (r.success) {
                        hidePinGate();
                        loadAll();
                    } else {
                        pinError.textContent = 'PIN incorrecto';
                        pinInput = '';
                        updatePinDisplay();
                        pinGate.classList.add('shake');
                        setTimeout(() => pinGate.classList.remove('shake'), 400);
                    }
                }).catch(() => {
                    pinError.textContent = 'Error de conexión';
                });
            } else {
                pinError.textContent = 'PIN incorrecto';
                pinInput = '';
                updatePinDisplay();
                pinGate.classList.add('shake');
                setTimeout(() => pinGate.classList.remove('shake'), 400);
            }
        }
    }

    // ─── PIN keypad events ───
    $('#pin-keypad').addEventListener('click', (e) => {
        const btn = e.target.closest('button');
        if (!btn) return;
        const key = btn.dataset.key;
        if (key) handlePinKey(key);
    });

    // ─── API ───
    function api(action, data = {}) {
        const formData = new FormData();
        formData.append('action', 'koux_uruguay_' + action);
        formData.append('_ajax_nonce', NONCE);
        Object.keys(data).forEach(k => formData.append(k, data[k]));
        return fetch(AJAX_URL, {method: 'POST', body: formData})
            .then(r => r.json())
            .then(r => {
                if (!r.success) throw new Error(r.data?.error || 'Error');
                return r;
            });
    }

    // ─── Toast ───
    function toast(msg, type = 'info') {
        const container = $('#toast-container');
        const el = document.createElement('div');
        el.className = 'toast ' + type;
        el.textContent = msg;
        container.appendChild(el);
        setTimeout(() => {
            el.classList.add('removing');
            setTimeout(() => el.remove(), 250);
        }, 2500);
    }

    // ─── Load All ───
    function loadAll() {
        loadModelos();
        loadHistorial(true);
        loadNombres();
    }

    function loadModelos() {
        api('get_modelos').then(r => {
            modelos = r.data;
            renderModelos();
        }).catch(e => toast(e.message, 'error'));
    }

    function renderModelos() {
        modelosList.innerHTML = '';
        const totalModelos = new Set(modelos.map(m => m.nombre)).size;
        const totalStock = modelos.reduce((s, m) => s + parseInt(m.cantidad), 0);
        modelosCount.textContent = totalStock + ' uds.';

        if (modelos.length === 0) {
            modelosList.innerHTML = '<div class="empty-state"><div class="icon">🧥</div><p>No hay modelos todavía</p><p style="font-size:13px;margin-top:4px;">Tocá + para agregar</p></div>';
            return;
        }

        // Group by nombre
        const groups = {};
        modelos.forEach(m => {
            if (!groups[m.nombre]) groups[m.nombre] = [];
            groups[m.nombre].push(m);
        });

        let idx = 0;
        Object.keys(groups).forEach(nombre => {
            const items = groups[nombre];
            const totalStock = items.reduce((s, i) => s + parseInt(i.cantidad), 0);

            const group = document.createElement('div');
            group.className = 'modelo-group';
            group.style.animationDelay = (idx * 0.04) + 's';

            // Build talle rows
            let rowsHtml = '';
            items.forEach(m => {
                const isZero = parseInt(m.cantidad) === 0;
                rowsHtml +=
                    '<div class="group-row' + (isZero ? ' zero' : '') + '">' +
                        '<span class="row-talle">' + escHtml(m.talle) + '</span>' +
                        '<span class="row-stock' + (isZero ? ' zero' : '') + '" data-id="' + m.id + '">' + parseInt(m.cantidad) + '</span>' +
                        '<button class="btn-vender-sm" data-id="' + m.id + '"' + (isZero ? ' disabled' : '') + '>VENDER</button>' +
                        '<button class="btn-edit-sm" data-id="' + m.id + '">✎</button>' +
                    '</div>';
            });

            group.innerHTML =
                '<div class="group-header">' +
                    '<span class="group-name">' + escHtml(nombre) + '</span>' +
                    '<span class="group-total">' + totalStock + '</span>' +
                '</div>' +
                '<div class="group-rows">' + rowsHtml + '</div>';

            modelosList.appendChild(group);
            idx++;
        });
    }

    function escHtml(s) {
        const d = document.createElement('div');
        d.textContent = s;
        return d.innerHTML;
    }

    // ─── Vender (group rows) ───
    modelosList.addEventListener('click', (e) => {
        const btn = e.target.closest('.btn-vender-sm');
        if (!btn) return;
        const id = btn.dataset.id;
        const m = modelos.find(x => String(x.id) === id);
        if (!m) return;
        if (parseInt(m.cantidad) < 1) { toast('Sin stock', 'error'); return; }

        if (!confirm('¿Vender 1 ' + m.nombre + ' (Talle ' + m.talle + ')?')) return;

        api('vender', {modelo_id: id}).then(r => {
            m.cantidad = r.data.nueva_cantidad;
            // Update stock display
            const stockEl = document.querySelector('.row-stock[data-id="' + id + '"]');
            if (stockEl) {
                stockEl.textContent = parseInt(m.cantidad);
                stockEl.classList.toggle('zero', parseInt(m.cantidad) === 0);
                stockEl.classList.add('pulse');
                setTimeout(() => stockEl.classList.remove('pulse'), 300);
            }
            // Disable Vender btn
            if (btn) btn.disabled = parseInt(m.cantidad) === 0;
            // Update row opacity
            const row = btn.closest('.group-row');
            if (row) row.classList.toggle('zero', parseInt(m.cantidad) === 0);
            // Update group total
            const group = btn.closest('.modelo-group');
            if (group) {
                const items = modelos.filter(x => x.nombre === m.nombre);
                const total = items.reduce((s, i) => s + parseInt(i.cantidad), 0);
                const totalEl = group.querySelector('.group-total');
                if (totalEl) totalEl.textContent = total;
            }
            toast('✓ Vendido: ' + m.nombre + ' ' + m.talle, 'success');
            loadHistorial(true);
        }).catch(e => toast(e.message, 'error'));
    });

    // ─── Edit (group rows) ───
    modelosList.addEventListener('click', (e) => {
        const btn = e.target.closest('.btn-edit-sm');
        if (!btn) return;
        const id = btn.dataset.id;
        const m = modelos.find(x => String(x.id) === id);
        if (!m) return;
        openModeloSheet(m);
    });

    // ─── FAB ───
    fab.addEventListener('click', () => openModeloSheet(null));

    // ─── Modelo Sheet ───
    function openModeloSheet(m) {
        editandoId = m ? parseInt(m.id) : 0;
        $('#modelo-id').value = editandoId;
        $('#sheet-modelo-title').textContent = m ? 'Editar Modelo' : 'Nuevo Modelo';

        // Populate model picker
        const picker = $('#model-picker');
        picker.innerHTML = '';
        const nombreInputWrap = $('#nombre-input-wrap');
        const nombreInput = $('#modelo-nombre');

        // Collect unique model names
        const names = [...new Set(modelos.map(x => x.nombre))].sort();
        let selectedName = m ? m.nombre : '';

        names.forEach(name => {
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'pick-btn' + (name === selectedName ? ' selected' : '');
            btn.textContent = name;
            btn.addEventListener('click', () => {
                // Deselect all, select this
                picker.querySelectorAll('.pick-btn').forEach(b => b.classList.remove('selected'));
                btn.classList.add('selected');
                selectedName = name;
                nombreInput.value = name;
                nombreInputWrap.style.display = 'none';
                // Reset talle selection
                $$('#talle-chips .chip').forEach(c => c.classList.remove('selected'));
                // Reset to new mode
                editandoId = 0;
                $('#modelo-id').value = 0;
            });
            picker.appendChild(btn);
        });

        // Add "Nuevo" button
        const addBtn = document.createElement('button');
        addBtn.type = 'button';
        addBtn.className = 'pick-btn add-new' + (m && !names.includes(m.nombre) ? ' selected' : '');
        addBtn.textContent = '+ Nuevo';
        addBtn.addEventListener('click', () => {
            picker.querySelectorAll('.pick-btn').forEach(b => b.classList.remove('selected'));
            addBtn.classList.add('selected');
            nombreInputWrap.style.display = 'block';
            nombreInput.value = m && !names.includes(m.nombre) ? m.nombre : '';
            nombreInput.focus();
            selectedName = '';
        });
        picker.appendChild(addBtn);

        // If editing existing, select that name
        if (m && names.includes(m.nombre)) {
            nombreInputWrap.style.display = 'none';
            nombreInput.value = m.nombre;
        } else if (m && !names.includes(m.nombre)) {
            // Custom name, show input
            addBtn.click();
        } else {
            // New: select first existing or show "Nuevo"
            if (names.length > 0) {
                // Select first name by default
                picker.querySelector('.pick-btn:not(.add-new)').click();
            } else {
                addBtn.click();
            }
        }

        // Select talle chip (multi-select: when editing, select only the edited talle)
        $$('#talle-chips .chip').forEach(c => c.classList.remove('selected'));
        if (m) {
            const chip = document.querySelector('.chip[data-talle="' + m.talle + '"]');
            if (chip) chip.classList.add('selected');
        }

        // Quantity stepper (always 1 for new, existing for edit)
        const qty = m ? parseInt(m.cantidad) : 1;
        updateStepper(qty);

        openSheet(sheetModelo);
    }

    // ─── Talle chips (multi-select) ───
    $('#talle-chips').addEventListener('click', (e) => {
        const chip = e.target.closest('.chip');
        if (!chip) return;
        // Toggle selection
        chip.classList.toggle('selected');
    });

    function getSelectedTalles() {
        const chips = $$('#talle-chips .chip.selected');
        return Array.from(chips).map(c => c.dataset.talle);
    }

    // ─── Stepper ───
    function updateStepper(val) {
        $('#stepper-val').textContent = val;
        $('#modelo-cantidad').value = val;
    }

    document.querySelectorAll('[data-stepper]').forEach(btn => {
        btn.addEventListener('click', () => {
            const current = parseInt($('#stepper-val').textContent);
            const delta = btn.dataset.stepper === 'inc' ? 1 : -1;
            const next = Math.max(0, current + delta);
            updateStepper(next);
        });
    });

    // ─── Form submit (batch: one call per selected talle) ───
    $('#form-modelo').addEventListener('submit', (e) => {
        e.preventDefault();
        const nombre = $('#modelo-nombre').value.trim();
        const talles = getSelectedTalles();
        const cantidad = parseInt($('#modelo-cantidad').value);

        if (!nombre) { toast('Ingresá el nombre del modelo', 'error'); return; }
        if (talles.length === 0) { toast('Seleccioná al menos un talle', 'error'); return; }
        if (editandoId === 0 && cantidad < 1) { toast('La cantidad debe ser al menos 1', 'error'); return; }

        // Submit sequentially for each selected talle
        let completed = 0;
        const total = talles.length;
        const btnGuardar = $('#btn-guardar-modelo');
        btnGuardar.disabled = true;
        btnGuardar.textContent = 'Guardando...';

        function submitNext(idx) {
            if (idx >= total) {
                btnGuardar.disabled = false;
                btnGuardar.textContent = 'Guardar';
                closeModeloSheet();
                toast('✓ ' + total + ' talle(s) guardado(s)', 'success');
                loadAll();
                return;
            }
            const body = {nombre, talle: talles[idx], cantidad};
            if (editandoId > 0) body.id = editandoId;
            api('save_modelo', body).then(() => {
                submitNext(idx + 1);
            }).catch(e => {
                btnGuardar.disabled = false;
                btnGuardar.textContent = 'Guardar';
                toast('Error en talle ' + talles[idx] + ': ' + e.message, 'error');
            });
        }
        submitNext(0);
    });

    function closeModeloSheet() {
        closeSheet(sheetModelo);
        editandoId = 0;
    }

    // ─── Sheet helpers ───
    function openSheet(sheet) {
        sheetOverlay.classList.add('open');
        sheet.classList.add('open');
    }

    function closeSheet(sheet) {
        sheetOverlay.classList.remove('open');
        sheet.classList.remove('open');
    }

    sheetOverlay.addEventListener('click', () => {
        closeSheet(sheetModelo);
        closeSheet(sheetCambio);
        closeSheet($('#sheet-intencion'));
    });

    $('#sheet-modelo-close').addEventListener('click', closeModeloSheet);
    $('#sheet-cambio-close').addEventListener('click', () => closeSheet(sheetCambio));

    // ─── Historial ───
    function loadHistorial(reset = false) {
        if (isLoadingHistorial) return;
        if (reset) { historialPage = 1; hasMoreHistorial = true; timeline.innerHTML = ''; }

        if (!hasMoreHistorial) {
            loadMore.style.display = 'none';
            return;
        }

        isLoadingHistorial = true;
        loadMore.textContent = 'Cargando...';

        let url = AJAX_URL + '?action=koux_uruguay_get_historial&_ajax_nonce=' + NONCE +
                    '&page=' + historialPage + '&per_page=30';
        if (currentFiltro) {
            url += '&filtro=' + encodeURIComponent(currentFiltro);
        }

        fetch(url).then(r => r.json()).then(r => {
            if (!r.success) throw new Error(r.data?.error || 'Error');
            const items = r.data.items;
            hasMoreHistorial = r.data.has_more;
            loadMore.style.display = hasMoreHistorial ? 'block' : 'none';
            loadMore.textContent = hasMoreHistorial ? 'Cargar más...' : '';

            if (items.length === 0 && historialPage === 1) {
                timeline.innerHTML = '<div class="empty-state" style="padding:24px 12px;"><div class="icon">📋</div><p>No hay registros para este filtro</p></div>';
            }

            items.forEach((item, i) => {
                const el = document.createElement('div');
                el.className = 'timeline-item tipo-' + item.tipo;
                el.style.animationDelay = (i * 0.03) + 's';
                el.dataset.movId = item.id;

                const tipoLabelMap = {
                    INCORPORACION: 'INCORPORACIÓN',
                    VENTA: 'VENTA',
                    CAMBIO: 'CAMBIO',
                    FRANQUEADO: 'FRANQUEADO (MATRIZ)',
                    FRANQUEO_CANCELADO: 'FRANQUEO CANCELADO',
                    PAGO_CLIENTE: 'PAGO CLIENTE',
                    ROLLBACK: 'ROLLBACK'
                };
                const tipoLabel = tipoLabelMap[item.tipo] || item.tipo;
                const fecha = item.fecha ? new Date(item.fecha.replace(' ', 'T') + 'Z').toLocaleDateString('es-AR', {day:'2-digit',month:'2-digit',year:'2-digit',hour:'2-digit',minute:'2-digit'}) : '—';

                let body = '';
                let actions = '';
                let notesHtml = '';

                if (item.tipo === 'CAMBIO') {
                    body = '<span class="modelo-name">' + escHtml(item.rel_nombre || '?') + ' ' + escHtml(item.rel_talle || '') + '</span> <span class="arrow">→</span> <span class="modelo-name">' + escHtml(item.modelo_nombre || '?') + ' ' + escHtml(item.modelo_talle || '') + '</span>';
                } else if (item.tipo === 'FRANQUEADO') {
                    const modName = (item.modelo_nombre || item.rel_nombre) ? (escHtml(item.modelo_nombre || item.rel_nombre || '') + ' ' + escHtml(item.modelo_talle || item.rel_talle || '')) : ('Venta #' + (item.modelo_relacionado_id || ''));
                    body = '<span>Pago a casa matriz Franco por <span class="modelo-name">' + modName + '</span> (×' + parseInt(item.cantidad) + ')</span>';
                } else if (item.tipo === 'FRANQUEO_CANCELADO') {
                    const modName = (item.modelo_nombre || item.rel_nombre) ? (escHtml(item.modelo_nombre || item.rel_nombre || '') + ' ' + escHtml(item.modelo_talle || item.rel_talle || '')) : ('Venta #' + (item.modelo_relacionado_id || ''));
                    body = '<span>Cancelación de pago a casa matriz de <span class="modelo-name">' + modName + '</span></span>';
                } else {
                    body = '<span class="modelo-name">' + escHtml(item.modelo_nombre || '?') + ' ' + escHtml(item.modelo_talle || '') + '</span> <span style="color:var(--muted)">×' + parseInt(item.cantidad) + '</span>';
                    if (item.tipo === 'VENTA') {
                        const isFranqueado = parseInt(item.franqueado) === 1;
                        let franqueoBtn = '';
                        if (isFranqueado) {
                            franqueoBtn = '<span class="badge-franqueado">✓ Franqueado</span>' +
                                          '<button class="btn-cancelar-franqueo" data-mov-id="' + item.id + '">Cancelar franqueo</button>';
                        } else {
                            franqueoBtn = '<button class="btn-franqueado" data-mov-id="' + item.id + '">Franqueado</button>';
                        }

                        actions = '<div class="tl-actions">' +
                            '<button class="btn-cambiar" data-mov-id="' + item.id + '" data-modelo-id="' + item.modelo_id + '">CAMBIAR</button>' +
                            '<button class="btn-intencion" data-mov-id="' + item.id + '">INTENCIÓN</button>' +
                            franqueoBtn +
                            '</div>';
                    }
                }

                // Notes display (for all types)
                const notas = (item.notas || '').trim();
                if (notas) {
                    notesHtml = '<div class="tl-notes" data-mov-id="' + item.id + '">' + escHtml(notas) + '</div>';
                }

                // Notes inline editor (hidden by default)
                notesHtml += '<div class="tl-notes-edit" id="notes-edit-' + item.id + '" style="display:none;">' +
                    '<textarea class="notes-textarea" rows="2" placeholder="Agregar nota...">' + escHtml(notas) + '</textarea>' +
                    '<div class="notes-actions"><button class="notes-save" data-mov-id="' + item.id + '">Guardar</button><button class="notes-cancel" data-mov-id="' + item.id + '">Cancelar</button></div>' +
                    '</div>';

                el.innerHTML =
                    '<div class="tl-header"><span class="tl-tipo tipo-' + item.tipo + '">● ' + tipoLabel + '</span><span class="tl-fecha">' + fecha + '</span></div>' +
                    '<div class="tl-body">' + body + '</div>' +
                    notesHtml +
                    actions;

                // Click on VENTA item header to toggle notes editor
                if (item.tipo === 'VENTA') {
                    el.querySelector('.tl-header').addEventListener('click', function(e) {
                        if (e.target.closest('.tl-fecha')) return;
                        const editDiv = el.querySelector('.tl-notes-edit');
                        const notesDiv = el.querySelector('.tl-notes');
                        if (editDiv.style.display !== 'none') {
                            editDiv.style.display = 'none';
                        } else {
                            editDiv.style.display = 'block';
                            const ta = editDiv.querySelector('.notes-textarea');
                            ta.value = notas;
                            ta.focus();
                            // Also show existing notes
                            if (notesDiv) notesDiv.style.display = 'none';
                        }
                    });
                }

                timeline.appendChild(el);
            });

            // Notes save/cancel events (delegated)
            if (!window._notesBound) {
                window._notesBound = true;
                timeline.addEventListener('click', function(e) {
                    const saveBtn = e.target.closest('.notes-save');
                    if (saveBtn) {
                        const movId = saveBtn.dataset.movId;
                        const editDiv = document.getElementById('notes-edit-' + movId);
                        const ta = editDiv.querySelector('.notes-textarea');
                        const notas = ta.value.trim();
                        api('update_notas', {id: movId, notas: notas}).then(r => {
                            // Reload historial to reflect
                            loadHistorial(true);
                            toast('✓ Nota guardada', 'success');
                        }).catch(e => toast(e.message, 'error'));
                        return;
                    }
                    const cancelBtn = e.target.closest('.notes-cancel');
                    if (cancelBtn) {
                        const movId = cancelBtn.dataset.movId;
                        const editDiv = document.getElementById('notes-edit-' + movId);
                        editDiv.style.display = 'none';
                        const notesDiv = document.querySelector('.tl-notes[data-mov-id="' + movId + '"]');
                        if (notesDiv) notesDiv.style.display = 'block';
                        return;
                    }
                });
            }

            isLoadingHistorial = false;
        }).catch(e => {
            toast(e.message, 'error');
            isLoadingHistorial = false;
            loadMore.textContent = 'Error, intentá de nuevo';
        });
    }

    loadMore.addEventListener('click', () => {
        if (!isLoadingHistorial && hasMoreHistorial) {
            historialPage++;
            loadHistorial(false);
        }
    });

    // ─── Scroll to load more ───
    scrollArea.addEventListener('scroll', () => {
        if (isLoadingHistorial || !hasMoreHistorial) return;
        if (scrollArea.scrollTop + scrollArea.clientHeight >= scrollArea.scrollHeight - 200) {
            historialPage++;
            loadHistorial(false);
        }
    });

    // ─── Cambiar ───
    timeline.addEventListener('click', (e) => {
        const btn = e.target.closest('.btn-cambiar');
        if (!btn) return;
        const ventaMovId = btn.dataset.movId;
        const modeloOriginalId = btn.dataset.modeloId;
        openCambioSheet(ventaMovId, modeloOriginalId);
    });

    function openCambioSheet(ventaMovId, modeloOriginalId) {
        const mOrig = modelos.find(x => String(x.id) === modeloOriginalId);
        $('#sheet-cambio-original').textContent = 'Reemplazar: ' + (mOrig ? mOrig.nombre + ' ' + mOrig.talle : 'Modelo #' + modeloOriginalId);

        const cambioLista = $('#cambio-lista');
        const cambioEmpty = $('#cambio-empty');
        cambioLista.innerHTML = '';
        cambioEmpty.style.display = 'none';

        // Group by nombre, only talles with stock > 0
        const groups = {};
        modelos.forEach(m => {
            const qty = parseInt(m.cantidad);
            if (qty > 0 && String(m.id) !== modeloOriginalId) {
                if (!groups[m.nombre]) groups[m.nombre] = [];
                groups[m.nombre].push(m);
            }
        });

        const groupNames = Object.keys(groups);
        if (groupNames.length === 0) {
            cambioEmpty.style.display = 'block';
        } else {
            groupNames.forEach(nombre => {
                const items = groups[nombre];
                const group = document.createElement('div');
                group.className = 'modelo-group';

                const header = document.createElement('div');
                header.className = 'group-header';
                header.innerHTML = '<span class="group-name">' + escHtml(nombre) + '</span>';
                group.appendChild(header);

                // Talle chips with stock
                const chipsRow = document.createElement('div');
                chipsRow.style.cssText = 'display:flex;flex-wrap:wrap;gap:6px;padding:6px 14px 10px;';

                // Sort talles by standard order
                const talleOrder = ['XS','S','M','L','XL','XXL','XXXL','UNI'];
                items.sort((a, b) => {
                    return talleOrder.indexOf(a.talle) - talleOrder.indexOf(b.talle);
                });

                items.forEach(m => {
                    const chip = document.createElement('div');
                    chip.className = 'chip';
                    chip.textContent = m.talle + ' ' + parseInt(m.cantidad);
                    chip.dataset.modeloId = m.id;
                    chip.addEventListener('click', (e) => {
                        e.stopPropagation();
                        if (!confirm('¿Cambiar por ' + m.nombre + ' (talle ' + m.talle + ')?')) return;
                        api('cambiar', {venta_movimiento_id: ventaMovId, modelo_reemplazo_id: m.id}).then(r => {
                            closeSheet(sheetCambio);
                            toast('↺ Cambio realizado', 'success');
                            loadAll();
                        }).catch(e => toast(e.message, 'error'));
                    });
                    chipsRow.appendChild(chip);
                });
                group.appendChild(chipsRow);
                cambioLista.appendChild(group);
            });
        }

        openSheet(sheetCambio);
    }

    // ─── Intención ───
    let intencionMovId = 0;
    let intencionSelectedNombre = '';
    let intencionSelectedTalle = '';

    timeline.addEventListener('click', (e) => {
        const btn = e.target.closest('.btn-intencion');
        if (!btn) return;
        intencionMovId = btn.dataset.movId;
        openIntencionSheet();
    });

    $('#sheet-intencion-close').addEventListener('click', () => closeSheet($('#sheet-intencion')));

    function openIntencionSheet() {
        intencionSelectedNombre = '';
        intencionSelectedTalle = '';
        $('#btn-intencion-guardar').disabled = true;

        const lista = $('#intencion-lista');
        lista.innerHTML = '';
        const names = [...new Set(modelos.map(x => x.nombre))].sort();
        const allTalles = ['XS','S','M','L','XL','XXL','XXXL','UNI'];

        if (names.length === 0) {
            lista.innerHTML = '<div class="empty-state" style="padding:24px;"><div class="icon">🧥</div><p>No hay modelos cargados</p></div>';
        } else {
            names.forEach(name => {
                const group = document.createElement('div');
                group.className = 'modelo-group';
                group.style.cursor = 'pointer';

                // Group header with model name
                const header = document.createElement('div');
                header.className = 'group-header';
                header.innerHTML = '<span class="group-name">' + escHtml(name) + '</span>';
                group.appendChild(header);

                // Talle chips row
                const chipsRow = document.createElement('div');
                chipsRow.style.cssText = 'display:flex;flex-wrap:wrap;gap:6px;padding:6px 14px 10px;';
                allTalles.forEach(t => {
                    const chip = document.createElement('div');
                    chip.className = 'chip';
                    chip.textContent = t;
                    chip.dataset.nombre = name;
                    chip.dataset.talle = t;
                    chip.addEventListener('click', (e) => {
                        e.stopPropagation();
                        // Deselect all chips in all groups
                        lista.querySelectorAll('.chip').forEach(c => c.classList.remove('selected'));
                        chip.classList.add('selected');
                        intencionSelectedNombre = name;
                        intencionSelectedTalle = t;
                        $('#btn-intencion-guardar').disabled = false;
                    });
                    chipsRow.appendChild(chip);
                });
                group.appendChild(chipsRow);

                lista.appendChild(group);
            });
        }

        openSheet($('#sheet-intencion'));
    }

    $('#btn-intencion-guardar').addEventListener('click', () => {
        if (!intencionSelectedNombre || !intencionSelectedTalle) return;
        const nota = 'Intención: ' + intencionSelectedNombre + ' ' + intencionSelectedTalle;
        api('update_notas', {id: intencionMovId, notas: nota}).then(r => {
            closeSheet($('#sheet-intencion'));
            toast('✓ Intención registrada: ' + nota, 'success');
            loadHistorial(true);
        }).catch(e => toast(e.message, 'error'));
    });

    // ─── Franqueado (Marcar / Cancelar) ───
    timeline.addEventListener('click', (e) => {
        const btnFranqueado = e.target.closest('.btn-franqueado');
        if (btnFranqueado) {
            const movId = btnFranqueado.dataset.movId;
            if (!confirm('¿Marcar como Franqueado (pagado a casa matriz)?')) return;
            btnFranqueado.disabled = true;
            api('marcar_franqueado', {movimiento_id: movId}).then(r => {
                toast('✓ Venta #' + movId + ' marcada como Franqueado', 'success');
                loadHistorial(true);
            }).catch(err => {
                btnFranqueado.disabled = false;
                toast(err.message, 'error');
            });
            return;
        }

        const btnCancelarFranqueo = e.target.closest('.btn-cancelar-franqueo');
        if (btnCancelarFranqueo) {
            const movId = btnCancelarFranqueo.dataset.movId;
            if (!confirm('¿Cancelar franqueo de la venta #' + movId + '?')) return;
            btnCancelarFranqueo.disabled = true;
            api('cancelar_franqueado', {movimiento_id: movId}).then(r => {
                toast('↺ Franqueo cancelado para venta #' + movId, 'info');
                loadHistorial(true);
            }).catch(err => {
                btnCancelarFranqueo.disabled = false;
                toast(err.message, 'error');
            });
            return;
        }
    });

    // ─── Historial Filters ───
    const filtersContainer = $('#historial-filters');
    if (filtersContainer) {
        filtersContainer.addEventListener('click', (e) => {
            const btn = e.target.closest('.historial-filter-btn');
            if (!btn || btn.classList.contains('active')) return;

            filtersContainer.querySelectorAll('.historial-filter-btn').forEach(b => b.classList.remove('active'));
            btn.classList.add('active');

            currentFiltro = btn.dataset.filter || '';
            loadHistorial(true);
        });
    }

    // ─── Autocomplete suggestions for model name ───
    let nombresList = [];

    function loadNombres() {
        api('get_nombres').then(r => {
            nombresList = r.data || [];
        }).catch(() => {});
    }

    const nombreInput = $('#modelo-nombre');
    const suggestList = $('#suggest-list');

    function showSuggestions(filter) {
        const lower = filter.toLowerCase();
        const matches = nombresList.filter(n => n.toLowerCase().includes(lower));
        if (matches.length === 0 || filter === '') {
            suggestList.classList.remove('open');
            return;
        }
        suggestList.innerHTML = '';
        matches.forEach(name => {
            const item = document.createElement('div');
            item.className = 'suggest-item';
            // Show existing talles for this model
            const existing = modelos.filter(m => m.nombre === name);
            const tallesStr = existing.length > 0
                ? existing.map(m => m.talle).join(', ')
                : '';
            item.innerHTML = '<span>' + escHtml(name) + '</span>' +
                (tallesStr ? '<span class="model-exists">' + escHtml(tallesStr) + '</span>' : '');
            item.addEventListener('click', (e) => {
                e.stopPropagation();
                nombreInput.value = name;
                suggestList.classList.remove('open');
                // Focus talle chips
                nombreInput.dispatchEvent(new Event('input'));
            });
            suggestList.appendChild(item);
        });
        suggestList.classList.add('open');
    }

    nombreInput.addEventListener('focus', () => {
        if (nombresList.length > 0) showSuggestions(nombreInput.value);
    });
    nombreInput.addEventListener('input', () => {
        showSuggestions(nombreInput.value);
    });
    // Close on blur (with delay to allow click on suggestion)
    nombreInput.addEventListener('blur', () => {
        setTimeout(() => suggestList.classList.remove('open'), 200);
    });
    // Close on sheet close / overlay click
    document.addEventListener('click', (e) => {
        if (!e.target.closest('.suggest-wrap')) {
            suggestList.classList.remove('open');
        }
    });

    // ─── Init ───
    checkPin();

    // ─── PWA: register service worker ───
    if ('serviceWorker' in navigator) {
        // Register inline as blob
        const swCode = `
            self.addEventListener('install', function(e) {
                self.skipWaiting();
            });
            self.addEventListener('activate', function(e) {
                e.waitUntil(self.clients.claim());
            });
            self.addEventListener('fetch', function(e) {
                e.respondWith(
                    fetch(e.request).catch(function() {
                        return new Response('Sin conexión', {status: 503, statusText: 'Offline'});
                    })
                );
            });
        `;
        const blob = new Blob([swCode], {type: 'application/javascript'});
        const swUrl = URL.createObjectURL(blob);
        navigator.serviceWorker.register(swUrl, {scope: '/uruguay/'}).catch(function() {});
    }

})();
</script>
</body>
</html>
