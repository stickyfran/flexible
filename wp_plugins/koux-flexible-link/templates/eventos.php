<?php
/**
 * Template: Koux Eventos — Single Page Application (Mobile & Tablet First)
 *
 * Módulo autónomo de gestión de eventos con la estética de flexible.koux.com.ar.
 * Protegido por PIN 4642 (30 días).
 *
 * @package KouxFlexible_WC_Integration
 */

if (!defined('ABSPATH')) { exit; }

global $wp_query;
if ($wp_query) {
    $wp_query->is_404 = false;
}
status_header(200);

$ajax_url = admin_url('admin-ajax.php');
$nonce    = wp_create_nonce('koux_eventos');
?>
<!DOCTYPE html>
<html lang="es" class="h-full">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no, viewport-fit=cover">
<meta name="theme-color" content="#0f172a">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
<meta name="apple-mobile-web-app-title" content="Koux Eventos">
<meta name="mobile-web-app-capable" content="yes">
<meta name="robots" content="noindex,nofollow">
<title>Koux Eventos — flexible.koux.com.ar</title>

<!-- FontAwesome 6 -->
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" crossorigin="anonymous" referrerpolicy="no-referrer" />

<style>
/* ═══════════════════════════════════════════════════════════════════
   VARIABLES Y SISTEMA DE DISEÑO DE KOUX FLEXIBLE MÓVIL
   ═══════════════════════════════════════════════════════════════════ */
*, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }

:root {
    --bg-page: #f8fafc;
    --bg-card: #ffffff;
    --border-color: #e2e8f0;
    --text-primary: #0f172a;
    --text-muted: #64748b;
    --text-dim: #94a3b8;

    /* Acentos semánticos */
    --accent-indigo: #4f46e5;
    --accent-emerald: #059669;
    --accent-amber: #d97706;
    --accent-red: #dc2626;
    --accent-purple: #7c3aed;
    --accent-blue: #2563eb;

    /* Touch & Radios */
    --touch-min: 44px;
    --touch-md: 48px;
    --touch-lg: 54px;
    --radius-card: 16px;
    --radius-btn: 10px;
    --radius-input: 10px;

    /* Altura barra de navegación inferior */
    --nav-height: 56px;

    /* Safe areas */
    --safe-top: env(safe-area-inset-top, 0px);
    --safe-bottom: env(safe-area-inset-bottom, 0px);
}

html.dark {
    --bg-page: #0a0f1f;
    --bg-card: #121a30;
    --border-color: rgba(255, 255, 255, 0.12);
    --text-primary: #f8fafc;
    --text-muted: #94a3b8;
    --text-dim: #64748b;
}

body {
    background-color: var(--bg-page);
    color: var(--text-primary);
    font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
    font-size: 15px;
    line-height: 1.5;
    -webkit-font-smoothing: antialiased;
    -webkit-tap-highlight-color: transparent;
    min-height: 100vh;
    padding-bottom: calc(72px + var(--safe-bottom));
}

a, button, input, select, textarea {
    touch-action: manipulation;
    -webkit-tap-highlight-color: transparent;
}

/* ═══════════════════════════════════════════════════════════════════
   PIN GATE (PIN 4642)
   ═══════════════════════════════════════════════════════════════════ */
#pin-gate {
    position: fixed;
    inset: 0;
    z-index: 99999;
    background: #0f172a;
    color: #fff;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    padding: 24px;
    transition: opacity 0.25s ease, transform 0.25s ease;
}
#pin-gate.hidden {
    opacity: 0;
    pointer-events: none;
    transform: scale(1.04);
}
.pin-logo {
    width: 64px;
    height: 64px;
    border-radius: 18px;
    background: #4f46e5;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 28px;
    margin-bottom: 16px;
    box-shadow: 0 8px 20px rgba(0, 0, 0, 0.2);
}
.pin-title {
    font-size: 22px;
    font-weight: 600;
    letter-spacing: -0.02em;
    margin-bottom: 4px;
}
.pin-title span { color: #818cf8; font-weight: 500; }
.pin-subtitle {
    font-size: 13px;
    color: #94a3b8;
    margin-bottom: 28px;
}
.pin-dots {
    display: flex;
    gap: 14px;
    margin-bottom: 24px;
}
.pin-dot {
    width: 16px;
    height: 16px;
    border-radius: 50%;
    border: 2px solid #334155;
    background: transparent;
    transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease, transform 0.15s ease;
}
.pin-dot.filled {
    background: #10b981;
    border-color: #10b981;
    transform: scale(1.2);
    box-shadow: none;
}
.pin-error {
    font-size: 13px;
    color: #f87171;
    min-height: 20px;
    margin-bottom: 16px;
    font-weight: 600;
}
.pin-keypad {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 12px;
    max-width: 280px;
    width: 100%;
}
.pin-key {
    height: 62px;
    border-radius: 16px;
    border: 1px solid rgba(255, 255, 255, 0.08);
    background: #1e293b;
    color: #fff;
    font-size: 24px;
    font-weight: 700;
    cursor: pointer;
    transition: transform 0.1s ease, background 0.15s ease;
    display: flex;
    align-items: center;
    justify-content: center;
}
.pin-key:active {
    transform: scale(0.93);
    background: #334155;
}
.pin-key.key-clear {
    font-size: 18px;
    color: #94a3b8;
}
.pin-key.key-empty {
    background: transparent;
    border: none;
    pointer-events: none;
}
@keyframes shake {
    0%, 100% { transform: translateX(0); }
    20% { transform: translateX(-10px); }
    40% { transform: translateX(10px); }
    60% { transform: translateX(-6px); }
    80% { transform: translateX(6px); }
}
.shake { animation: shake 0.35s ease; }

/* ═══════════════════════════════════════════════════════════════════
   HEADER PRINCIPAL (Estilo Koux Flexible)
   ═══════════════════════════════════════════════════════════════════ */
.app-header {
    background: var(--bg-card);
    border-bottom: 1px solid var(--border-color);
    position: sticky;
    top: 0;
    z-index: 40;
    padding-top: var(--safe-top);
}
.header-row {
    height: 56px;
    padding: 0 14px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    max-width: 1000px;
    margin: 0 auto;
}
.header-brand {
    display: flex;
    align-items: center;
    gap: 8px;
    min-width: 0;
    cursor: pointer;
}
.header-brand-icon {
    width: 34px;
    height: 34px;
    border-radius: 10px;
    background: #7c3aed;
    color: #fff;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 16px;
    flex-shrink: 0;
}
.header-title-box {
    min-width: 0;
}
.header-title {
    font-size: 14px;
    font-weight: 600;
    color: var(--text-primary);
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
    display: flex;
    align-items: center;
    gap: 5px;
}
.header-subtitle {
    font-size: 11px;
    color: var(--text-muted);
    font-weight: 600;
}
.header-actions {
    display: flex;
    align-items: center;
    gap: 8px;
}
.btn-icon-head {
    width: 36px;
    height: 36px;
    border-radius: 10px;
    border: 1px solid var(--border-color);
    background: transparent;
    color: var(--text-muted);
    font-size: 14px;
    display: flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
    transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease, transform 0.15s ease;
}
.btn-icon-head:active { transform: scale(0.92); background: rgba(0,0,0,0.05); }

/* ═══════════════════════════════════════════════════════════════════
   TABS INFERIORES (#bottom-nav — Frosted Glass de flexible.koux.com.ar)
   ═══════════════════════════════════════════════════════════════════ */
#bottom-nav {
    position: fixed;
    bottom: 0;
    left: 0;
    right: 0;
    z-index: 60;
    background-color: rgba(255, 255, 255, 0.75);
    border-top: 1px solid rgba(226, 232, 240, 0.7);
    backdrop-filter: blur(16px) saturate(180%);
    -webkit-backdrop-filter: blur(16px) saturate(180%);
    box-shadow: 0 -4px 20px rgba(0, 0, 0, 0.05);
    padding-bottom: var(--safe-bottom);
    transition: transform 0.25s ease, opacity 0.2s ease;
}
html.dark #bottom-nav {
    background-color: rgba(15, 23, 42, 0.78);
    border-top-color: rgba(51, 65, 85, 0.5);
    box-shadow: 0 -4px 20px rgba(0, 0, 0, 0.35);
}
.bottom-nav-inner {
    display: flex !important;
    flex-direction: row !important;
    align-items: center !important;
    justify-content: space-around !important;
    max-width: 600px;
    margin: 0 auto !important;
    height: 56px !important;
    padding: 0 4px !important;
}
.bottom-nav-item {
    display: flex !important;
    flex-direction: column !important;
    align-items: center !important;
    justify-content: center !important;
    flex: 1 1 0% !important;
    min-width: 0 !important;
    height: calc(100% - 6px) !important;
    margin: 3px 2px !important;
    padding: 3px 2px !important;
    text-decoration: none !important;
    position: relative !important;
    color: #94a3b8;
    border-radius: 12px !important;
    cursor: pointer;
    border: none;
    background: transparent;
    transition: color 0.15s ease, background-color 0.15s ease, transform 0.1s ease !important;
    -webkit-tap-highlight-color: transparent;
}
.bottom-nav-item:active {
    transform: scale(0.92);
}
html.dark .bottom-nav-item {
    color: #64748b;
}
.bottom-nav-icon {
    font-size: 17px !important;
    line-height: 1 !important;
    margin-bottom: 3px !important;
    color: var(--btn-c, inherit) !important;
    opacity: 0.65;
    transition: transform 0.2s cubic-bezier(0.34, 1.56, 0.64, 1), opacity 0.15s ease !important;
}
.bottom-nav-label {
    font-size: 10px !important;
    line-height: 1.1 !important;
    white-space: nowrap !important;
    letter-spacing: -0.01em !important;
    color: inherit !important;
}
.bottom-nav-item.active {
    color: var(--btn-c, #4f46e5) !important;
    background-color: color-mix(in srgb, var(--btn-c, #4f46e5) 12%, transparent) !important;
    font-weight: 700 !important;
}
html.dark .bottom-nav-item.active {
    background-color: color-mix(in srgb, var(--btn-c, #4f46e5) 18%, transparent) !important;
}
.bottom-nav-item.active .bottom-nav-icon {
    opacity: 1 !important;
    transform: scale(1.08) !important;
}
.bottom-nav-item.active .bottom-nav-label {
    color: var(--btn-c, #4f46e5) !important;
    font-weight: 700 !important;
}
.bottom-nav-dot {
    width: 4px;
    height: 4px;
    border-radius: 9999px;
    background-color: var(--btn-c, #4f46e5) !important;
    margin-top: 2px;
}

/* ═══════════════════════════════════════════════════════════════════
   SISTEMA DE BOTONES Y COMPONENTES DE KOUX FLEXIBLE
   ═══════════════════════════════════════════════════════════════════ */
.btn-action {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 6px;
    min-height: var(--touch-min);
    padding: 8px 16px;
    border-radius: var(--radius-btn);
    font-size: 14px;
    font-weight: 700;
    border: none;
    cursor: pointer;
    transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease, transform 0.15s ease;
    user-select: none;
}
.btn-action:active { transform: scale(0.96); }
.btn-action-emerald {
    background-color: #059669;
    color: #ffffff;
}
.btn-action-emerald:hover { background-color: #047857; }
.btn-action-indigo {
    background-color: #4f46e5;
    color: #ffffff;
}
.btn-action-indigo:hover { background-color: #4338ca; }
.btn-action-amber {
    background-color: #d97706;
    color: #ffffff;
}
.btn-action-amber:hover { background-color: #b45309; }
.btn-action-red {
    background-color: #dc2626;
    color: #ffffff;
}
.btn-action-red:hover { background-color: #b91c1c; }
.btn-action-purple {
    background-color: #7c3aed;
    color: #ffffff;
}
.btn-action-purple:hover { background-color: #6d28d9; }
.btn-action-outline {
    background: transparent;
    border: 1px solid var(--border-color);
    color: var(--text-primary);
}
.btn-action-outline:active { background: rgba(0,0,0,0.05); }

/* Botones Pastel (.vr-add-btn) */
.vr-add-btn {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    min-height: 46px;
    padding: 10px 14px;
    border-radius: 12px;
    font-size: 13px;
    font-weight: 700;
    border: 1.5px solid transparent;
    cursor: pointer;
    transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease, transform 0.15s ease;
    white-space: nowrap;
}
.vr-add-btn:active { transform: scale(0.96); }
.vr-add-btn-stock { background: #eef2ff; color: #4f46e5; border-color: #c7d2fe; }
.vr-add-btn-custom { background: #fffbeb; color: #d97706; border-color: #fde68a; }
.vr-add-btn-producir { background: #faf5ff; color: #9333ea; border-color: #d8b4fe; }
.vr-add-btn-arreglo { background: #fff1f2; color: #e11d48; border-color: #fecdd3; }
.vr-add-btn-rosea { background: #fff1f2; color: #e11d48; border-color: #fecdd3; }
html.dark .vr-add-btn-rosea { background: rgba(225, 29, 72, 0.18); color: #fb7185; border-color: rgba(225, 29, 72, 0.4); }
.vr-add-btn-verde { background: #f0fdf4; color: #15803d; border-color: #bbf7d0; }
html.dark .vr-add-btn-verde { background: rgba(22, 163, 74, 0.18); color: #4ade80; border-color: rgba(22, 163, 74, 0.4); }
.vr-add-btn-ambar { background: #fffbeb; color: #b45309; border-color: #fde68a; }
html.dark .vr-add-btn-ambar { background: rgba(217, 119, 6, 0.18); color: #fbbf24; border-color: rgba(217, 119, 6, 0.4); }
.vr-add-btn-vino { background: #fdf2f8; color: #831843; border-color: #fbcfe8; }
html.dark .vr-add-btn-vino { background: rgba(131, 24, 67, 0.22); color: #f472b6; border-color: rgba(131, 24, 67, 0.45); }

/* Píldoras de Filtro (.pill-tab) y Canales/Pagos (.canal-pill) */
.pill-tab {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    padding: 5px 12px;
    border-radius: 20px;
    border: 1px solid var(--border-color);
    background: var(--bg-card);
    color: var(--text-muted);
    font-size: 12px;
    font-weight: 600;
    cursor: pointer;
    transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease, transform 0.15s ease;
    white-space: nowrap;
}
.pill-tab.active {
    background: #0f172a;
    color: #ffffff;
    border-color: #0f172a;
}
html.dark .pill-tab.active {
    background: #6366f1;
    border-color: #6366f1;
}
.canal-pill {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 7px 14px;
    border-radius: 9999px;
    border: 2px solid transparent;
    font-size: 13px;
    font-weight: 700;
    cursor: pointer;
    transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease, transform 0.15s ease;
    background: var(--bg-card);
    border: 1px solid var(--border-color);
    color: var(--text-muted);
}
.canal-pill .pill-dot {
    width: 8px;
    height: 8px;
    border-radius: 50%;
    background: currentColor;
}
.canal-pill.active {
    border-color: currentColor;
    background: color-mix(in srgb, currentColor 10%, var(--bg-card));
    box-shadow: 0 0 0 3px color-mix(in srgb, currentColor 20%, transparent);
}

/* Stepper de cantidad */
.vr-stepper {
    display: inline-flex;
    align-items: center;
    border: 1px solid var(--border-color);
    border-radius: var(--radius-input);
    overflow: hidden;
    background: var(--bg-card);
}
.vr-stepper button {
    width: 44px;
    height: 44px;
    border: none;
    background: transparent;
    color: var(--text-primary);
    font-size: 18px;
    font-weight: 700;
    cursor: pointer;
    display: flex;
    align-items: center;
    justify-content: center;
}
.vr-stepper button:active { background: rgba(0,0,0,0.06); }
.vr-stepper .stepper-value {
    min-width: 40px;
    text-align: center;
    font-size: 15px;
    font-weight: 600;
    color: var(--text-primary);
    border-left: 1px solid var(--border-color);
    border-right: 1px solid var(--border-color);
    height: 44px;
    display: flex;
    align-items: center;
    justify-content: center;
}

/* Input monetario con PrecioFormatter */
.vr-price-input-wrap {
    position: relative;
    display: flex;
    align-items: center;
    width: 100%;
}
.vr-price-sign {
    position: absolute;
    left: 12px;
    font-size: 16px;
    font-weight: 600;
    color: #38bdf8;
    pointer-events: none;
}
.vr-price-input {
    width: 100%;
    min-height: var(--touch-md);
    border: 1px solid var(--border-color);
    border-radius: var(--radius-input);
    padding: 8px 12px 8px 28px;
    font-size: 17px;
    font-weight: 600;
    color: var(--text-primary);
    background: var(--bg-card);
    text-align: right;
    font-variant-numeric: tabular-nums;
    outline: none;
}
.vr-price-input:focus {
    border-color: #6366f1;
    box-shadow: 0 0 0 3px rgba(99, 102, 241, 0.15);
}

/* Barra flotante de cobro rápido (.vr-bottom-bar) — Glassmorphism con bordes despegados */
.vr-bottom-bar {
    position: fixed;
    bottom: calc(56px + 16px + var(--safe-bottom, 0px));
    left: 16px;
    right: 16px;
    max-width: 480px;
    margin: 0 auto;
    z-index: 90;
    background: rgba(15, 23, 42, 0.92);
    backdrop-filter: blur(14px) saturate(180%);
    -webkit-backdrop-filter: blur(14px) saturate(180%);
    border-radius: 20px;
    padding: 10px 16px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    box-shadow: 0 12px 28px rgba(0, 0, 0, 0.24);
    border: 1px solid rgba(255, 255, 255, 0.35);
    transition: transform 0.25s cubic-bezier(0.16, 1, 0.3, 1), opacity 0.2s ease, box-shadow 0.2s ease;
}
.vr-bottom-bar.hidden {
    opacity: 0;
    pointer-events: none;
    transform: translateY(24px) scale(0.96);
}
.vr-total-info {
    display: flex;
    flex-direction: column;
}
.vr-total-label {
    font-size: 10px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.05em;
    color: rgba(255, 255, 255, 0.85);
}
.vr-total-amount {
    font-size: 21px;
    font-weight: 600;
    color: #ffffff;
    font-variant-numeric: tabular-nums;
    text-shadow: 0 1px 2px rgba(0,0,0,0.2);
}
.vr-confirm-btn {
    min-height: 42px;
    background: rgba(255, 255, 255, 0.22);
    backdrop-filter: blur(6px);
    -webkit-backdrop-filter: blur(6px);
    color: #ffffff;
    border: 1.5px solid rgba(255, 255, 255, 0.45);
    border-radius: 14px;
    padding: 8px 18px;
    font-size: 14px;
    font-weight: 600;
    cursor: pointer;
    transition: transform 0.15s ease, background 0.15s ease, box-shadow 0.15s ease;
    display: flex;
    align-items: center;
    gap: 7px;
    box-shadow: 0 2px 8px rgba(0,0,0,0.15);
}
.vr-confirm-btn:hover { background: rgba(255, 255, 255, 0.3); }
.vr-confirm-btn:active { transform: scale(0.95); background: rgba(255, 255, 255, 0.4); }

/* ═══════════════════════════════════════════════════════════════════
   ESTRUCTURA DE CONTENIDO Y CARDS
   ═══════════════════════════════════════════════════════════════════ */
.app-container {
    max-width: 800px;
    margin: 0 auto;
    padding: 14px 14px calc(var(--nav-height) + 75px + var(--safe-bottom));
}
.tab-content { display: none; }
.tab-content.active { display: block; animation: fadeIn 0.2s ease both; }
@keyframes fadeIn { from { opacity: 0; transform: translateY(6px); } to { opacity: 1; transform: translateY(0); } }

.card {
    background: var(--bg-card);
    border: 1px solid var(--border-color);
    border-radius: var(--radius-card);
    padding: 16px;
    margin-bottom: 14px;
    box-shadow: 0 1px 3px rgba(0, 0, 0, 0.04);
}
.card-title {
    font-size: 15px;
    font-weight: 600;
    color: var(--text-primary);
    margin-bottom: 12px;
    display: flex;
    align-items: center;
    gap: 8px;
}
.input-text {
    width: 100%;
    min-height: var(--touch-min);
    border: 1px solid var(--border-color);
    border-radius: var(--radius-input);
    padding: 8px 12px;
    font-size: 14px;
    color: var(--text-primary);
    background: var(--bg-card);
    outline: none;
}
.input-text:focus {
    border-color: #6366f1;
    box-shadow: 0 0 0 3px rgba(99, 102, 241, 0.15);
}

/* Banner de Resumen / KPIs */
.kpi-grid {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: 10px;
    margin-bottom: 14px;
}
@media (min-width: 640px) {
    .kpi-grid { grid-template-columns: repeat(4, 1fr); }
}
.kpi-card {
    background: var(--bg-card);
    border: 1px solid var(--border-color);
    border-radius: var(--radius-card);
    padding: 12px 14px;
    display: flex;
    align-items: center;
    gap: 12px;
}
.kpi-icon {
    width: 38px;
    height: 38px;
    border-radius: 12px;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 16px;
    flex-shrink: 0;
}
.kpi-data { min-width: 0; }
.kpi-label { font-size: 11px; font-weight: 600; color: var(--text-muted); text-transform: uppercase; }
.kpi-val { font-size: 17px; font-weight: 600; color: var(--text-primary); font-variant-numeric: tabular-nums; }

/* Item Row (Personas, Gastos, Ventas) */
.item-row {
    background: var(--bg-card);
    border: 1px solid var(--border-color);
    border-radius: 12px;
    padding: 12px 14px;
    margin-bottom: 8px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    transition: background 0.15s ease;
}
.item-row:hover { background: color-mix(in srgb, var(--border-color) 20%, var(--bg-card)); }
.item-main { min-width: 0; flex: 1; }
.item-name { font-size: 15px; font-weight: 700; color: var(--text-primary); }
.item-meta { font-size: 12px; color: var(--text-muted); display: flex; align-items: center; gap: 8px; flex-wrap: wrap; margin-top: 2px; }
.item-right { display: flex; align-items: center; gap: 8px; flex-shrink: 0; }
.item-price { font-size: 15px; font-weight: 600; font-variant-numeric: tabular-nums; }

.badge-tag {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    padding: 3px 8px;
    border-radius: 6px;
    font-size: 11px;
    font-weight: 700;
}
.badge-green { background: #d1fae5; color: #047857; }
.badge-amber { background: #fef3c7; color: #b45309; }
.badge-blue { background: #dbeafe; color: #1d4ed8; }
.badge-purple { background: #ede9fe; color: #6d28d9; }
html.dark .badge-green { background: rgba(5, 150, 105, 0.25); color: #34d399; }
html.dark .badge-amber { background: rgba(217, 119, 6, 0.25); color: #fbbf24; }
html.dark .badge-blue { background: rgba(37, 99, 235, 0.25); color: #60a5fa; }
html.dark .badge-purple { background: rgba(124, 58, 237, 0.25); color: #a78bfa; }

/* Persona Card con Desplegable de Notas y Doble Botón (Presente / Cobro) */
.persona-card {
    background: var(--bg-card);
    border: 1px solid var(--border-color);
    border-radius: 12px;
    margin-bottom: 8px;
    overflow: hidden;
    transition: border-color 0.2s, box-shadow 0.2s;
}
.persona-card:hover {
    border-color: rgba(99, 102, 241, 0.35);
}
.persona-row-header {
    padding: 12px 14px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    cursor: pointer;
    user-select: none;
}
.persona-info { min-width: 0; flex: 1; }
.persona-name-wrap { display: flex; align-items: center; gap: 6px; }
.persona-name { font-size: 15px; font-weight: 700; color: var(--text-primary); }
.persona-meta { font-size: 12px; color: var(--text-muted); display: flex; align-items: center; gap: 8px; flex-wrap: wrap; margin-top: 3px; }
.persona-actions { display: flex; align-items: center; gap: 6px; flex-shrink: 0; }

.note-toggle-pill {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    font-size: 11px;
    font-weight: 700;
    color: #d97706;
    background: rgba(245, 158, 11, 0.12);
    padding: 2px 7px;
    border-radius: 6px;
    cursor: pointer;
    border: 1px solid rgba(245, 158, 11, 0.25);
    transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease;
}
.note-toggle-pill:hover { background: rgba(245, 158, 11, 0.22); }

.persona-note-dropdown {
    padding: 0 14px 12px 14px;
    border-top: 1px dashed var(--border-color);
    margin-top: 2px;
    padding-top: 8px;
    animation: fadeIn 0.2s ease both;
}
.persona-note-box {
    background: rgba(245, 158, 11, 0.08);
    border-left: 3px solid #f59e0b;
    border-radius: 6px;
    padding: 8px 12px;
    font-size: 12px;
    color: var(--text-primary);
    line-height: 1.45;
}

.persona-edit-panel {
    padding: 12px 14px 14px 14px;
    border-top: 1px solid var(--border-color);
    background: rgba(0, 0, 0, 0.02);
    animation: fadeIn 0.18s ease both;
}
html.dark .persona-edit-panel {
    background: rgba(255, 255, 255, 0.025);
}

.btn-presente {
    min-height: 32px;
    padding: 5px 11px;
    font-size: 11px;
    font-weight: 600;
    border-radius: 8px;
    border: 1px solid #94a3b8;
    background: #e2e8f0;
    color: #475569;
    display: inline-flex;
    align-items: center;
    gap: 5px;
    cursor: pointer;
    transition: background-color 0.2s ease, border-color 0.2s ease, color 0.2s ease, opacity 0.2s ease;
}
html.dark .btn-presente {
    background: rgba(148, 163, 184, 0.15);
    border-color: #64748b;
    color: #94a3b8;
}
.btn-presente.active {
    background: #10b981 !important;
    border-color: #059669 !important;
    color: #ffffff !important;
    box-shadow: 0 2px 10px rgba(16, 185, 129, 0.35);
}

.persona-card.is-presente {
    border-color: rgba(16, 185, 129, 0.45);
    background: rgba(16, 185, 129, 0.03);
}
html.dark .persona-card.is-presente {
    border-color: rgba(16, 185, 129, 0.4);
    background: rgba(16, 185, 129, 0.06);
}
.badge-asistencia-presente {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    background: rgba(16, 185, 129, 0.15);
    color: #059669;
    font-size: 11px;
    font-weight: 600;
    padding: 2px 7px;
    border-radius: 6px;
}
html.dark .badge-asistencia-presente {
    background: rgba(16, 185, 129, 0.25);
    color: #34d399;
}
.badge-asistencia-ausente {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    background: rgba(100, 116, 139, 0.12);
    color: #64748b;
    font-size: 11px;
    font-weight: 700;
    padding: 2px 7px;
    border-radius: 6px;
}
html.dark .badge-asistencia-ausente {
    background: rgba(148, 163, 184, 0.12);
    color: #94a3b8;
}

.btn-cobrar {
    min-height: 32px;
    padding: 5px 10px;
    font-size: 11px;
    font-weight: 600;
    border-radius: 8px;
    border: none;
    background: #059669;
    color: #ffffff;
    display: inline-flex;
    align-items: center;
    gap: 4px;
    cursor: pointer;
    transition: background-color 0.2s ease, border-color 0.2s ease, color 0.2s ease, opacity 0.2s ease;
}
.btn-cobrar:active { transform: scale(0.96); }

.btn-cobrado {
    min-height: 32px;
    padding: 5px 9px;
    font-size: 11px;
    font-weight: 600;
    border-radius: 8px;
    border: 1px solid rgba(16, 185, 129, 0.4);
    background: rgba(16, 185, 129, 0.15);
    color: #10b981;
    display: inline-flex;
    align-items: center;
    gap: 4px;
    cursor: pointer;
    transition: background-color 0.2s ease, border-color 0.2s ease, color 0.2s ease, opacity 0.2s ease;
}

.btn-persona-edit {
    min-height: 32px;
    padding: 5px 9px;
    font-size: 11px;
    font-weight: 700;
    border-radius: 8px;
    border: 1px solid var(--border-color);
    background: rgba(99, 102, 241, 0.08);
    color: #6366f1;
    display: inline-flex;
    align-items: center;
    gap: 4px;
    cursor: pointer;
    transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease, transform 0.15s ease;
}
.btn-persona-edit:active { transform: scale(0.95); }
html.dark .btn-persona-edit {
    background: rgba(99, 102, 241, 0.18);
    color: #a5b4fc;
}

/* Floating Action Button Squircle — Koux Flexible Style */
.fab-squircle {
    position: fixed;
    right: 16px;
    bottom: calc(var(--nav-height) + 16px + var(--safe-bottom));
    z-index: 85;
    background: #4f46e5;
    color: #ffffff;
    border: 1px solid rgba(255, 255, 255, 0.25);
    border-radius: 20px;
    padding: 12px 18px;
    display: flex;
    align-items: center;
    gap: 8px;
    font-size: 13px;
    font-weight: 600;
    letter-spacing: 0.2px;
    box-shadow: 0 6px 16px rgba(0, 0, 0, 0.16);
    cursor: pointer;
    user-select: none;
    -webkit-corner-smoothing: antialiased;
    transition: transform 0.15s cubic-bezier(0.16, 1, 0.3, 1), box-shadow 0.15s ease;
}
.fab-squircle:hover {
    box-shadow: 0 8px 20px rgba(0, 0, 0, 0.2);
}
.fab-squircle:active {
    transform: scale(0.94);
}
.fab-squircle i {
    font-size: 15px;
}

.fab-squircle-amber {
    background: #b45309;
    box-shadow: 0 6px 16px rgba(0, 0, 0, 0.16);
}
.fab-squircle-amber:hover {
    box-shadow: 0 8px 20px rgba(0, 0, 0, 0.2);
}

/* ─── FAB UNIFICADO EN LA ESQUINA INFERIOR IZQUIERDA (SPEED DIAL) ─── */
.fab-left-container {
    position: fixed !important;
    left: 16px !important;
    bottom: calc(56px + 16px + var(--safe-bottom, 0px)) !important;
    z-index: 9999 !important;
    display: flex !important;
    flex-direction: column-reverse;
    align-items: flex-start;
    gap: 12px;
}
.fab-main-btn {
    width: 54px !important;
    height: 54px !important;
    border-radius: 18px !important;
    background: #4f46e5 !important;
    color: #ffffff !important;
    border: 1.5px solid rgba(255, 255, 255, 0.4) !important;
    box-shadow: 0 8px 20px rgba(0, 0, 0, 0.22) !important;
    display: flex !important;
    align-items: center !important;
    justify-content: center !important;
    font-size: 22px !important;
    cursor: pointer !important;
    user-select: none;
    transition: transform 0.25s cubic-bezier(0.16, 1, 0.3, 1), background 0.2s, box-shadow 0.2s;
}
.fab-main-btn:hover {
    transform: none;
    box-shadow: 0 10px 24px rgba(0, 0, 0, 0.26);
}
.fab-main-btn:active {
    transform: scale(0.92);
}
.fab-main-btn.active {
    transform: rotate(45deg);
    background: #ef4444 !important;
    box-shadow: 0 8px 20px rgba(0, 0, 0, 0.22) !important;
}
.fab-left-menu {
    display: flex;
    flex-direction: column;
    gap: 10px;
    opacity: 0;
    pointer-events: none;
    transform: translateY(12px) scale(0.9);
    transform-origin: bottom left;
    transition: opacity 0.2s ease, transform 0.2s ease;
}
.fab-left-menu.open {
    opacity: 1;
    pointer-events: auto;
    transform: translateY(0) scale(1);
}
.fab-menu-action {
    display: inline-flex;
    align-items: center;
    gap: 10px;
    padding: 12px 18px;
    border-radius: 16px;
    font-size: 14px;
    font-weight: 600;
    color: #ffffff;
    box-shadow: 0 10px 24px rgba(0,0,0,0.35);
    border: 1px solid rgba(255, 255, 255, 0.3);
    cursor: pointer;
    white-space: nowrap;
    text-shadow: 0 1px 2px rgba(0,0,0,0.25);
    user-select: none;
    transition: transform 0.15s ease, box-shadow 0.15s ease;
}
.fab-menu-action:hover {
    transform: translateY(-2px) scale(1.02);
}
.fab-menu-action:active {
    transform: scale(0.95);
}
.fab-action-persona {
    background: #4f46e5;
}
.fab-action-gasto {
    background: #b45309;
}
.fab-left-backdrop {
    position: fixed;
    inset: 0;
    z-index: 9998;
    background: rgba(0, 0, 0, 0.4);
    backdrop-filter: blur(2px);
    opacity: 0;
    pointer-events: none;
    transition: opacity 0.2s ease;
}
.fab-left-backdrop.open {
    opacity: 1;
    pointer-events: auto;
}

/* Squircle Filter Badges Bar — Distribuida 100% de ancho sin scroll horizontal */
.filter-squircles-bar {
    display: flex;
    gap: 6px;
    width: 100%;
    box-sizing: border-box;
    margin-bottom: 12px;
}
.filter-squircles-bar::-webkit-scrollbar {
    display: none;
}
.filter-squircle {
    flex: 1 1 0;
    min-width: 0;
    background: var(--bg-card);
    border: 1.5px solid var(--border-color);
    border-radius: 14px;
    padding: 6px 4px;
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 6px;
    cursor: pointer;
    user-select: none;
    transition: all 0.2s cubic-bezier(0.16, 1, 0.3, 1);
    -webkit-tap-highlight-color: transparent;
    box-sizing: border-box;
}
.filter-squircle:hover {
    border-color: rgba(99, 102, 241, 0.35);
}
.filter-squircle.active {
    border-color: var(--f-accent, #6366f1);
    background: color-mix(in srgb, var(--f-accent, #6366f1) 8%, var(--bg-card));
    box-shadow: 0 0 0 2px var(--f-accent, #6366f1), 0 4px 14px rgba(99, 102, 241, 0.18);
    transform: translateY(-1px);
}
.filter-squircle.static {
    cursor: default;
    border-style: dashed;
}
.filter-sq-icon {
    width: 26px;
    height: 26px;
    border-radius: 8px;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 11px;
    flex-shrink: 0;
}
.filter-sq-text {
    text-align: left;
    min-width: 0;
    overflow: hidden;
}
.filter-sq-label {
    font-size: 10px;
    font-weight: 700;
    color: var(--text-muted);
    text-transform: uppercase;
    letter-spacing: 0.3px;
    line-height: 1.1;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.filter-sq-val {
    font-size: 14px;
    font-weight: 600;
    color: var(--text-primary);
    font-variant-numeric: tabular-nums;
    line-height: 1.2;
    margin-top: 1px;
    white-space: nowrap;
}

/* Bottom Sheet / Modal */
.modal-overlay {
    position: fixed;
    inset: 0;
    z-index: 1000;
    background: rgba(0, 0, 0, 0.5);
    backdrop-filter: blur(4px);
    opacity: 0;
    pointer-events: none;
    transition: opacity 0.25s ease;
}
.modal-overlay.open { opacity: 1; pointer-events: auto; }
.modal-sheet {
    position: fixed;
    bottom: 0;
    left: 0;
    right: 0;
    max-width: 520px;
    margin: 0 auto;
    z-index: 1001;
    background: var(--bg-card);
    border-radius: 20px 20px 0 0;
    padding: 20px 20px calc(24px + var(--safe-bottom));
    transform: translateY(100%);
    transition: transform 0.3s cubic-bezier(0.32, 0.72, 0, 1);
    max-height: 85vh;
    overflow-y: auto;
}
.modal-sheet.open { transform: translateY(0); }
.modal-handle {
    width: 40px;
    height: 4px;
    border-radius: 2px;
    background: var(--border-color);
    margin: 0 auto 16px;
}

/* Agrupador visual de Mesas */
.mesa-group-card {
    background: var(--bg-card);
    border: 2px solid rgba(99, 102, 241, 0.35);
    border-radius: 16px;
    margin-bottom: 16px;
    padding: 12px 10px 8px 10px;
    box-shadow: 0 4px 14px rgba(99, 102, 241, 0.08);
    transition: background-color 0.2s ease, border-color 0.2s ease, color 0.2s ease, opacity 0.2s ease;
}
html.dark .mesa-group-card {
    background: rgba(30, 41, 59, 0.65);
    border-color: rgba(129, 140, 248, 0.3);
    box-shadow: 0 4px 14px rgba(0, 0, 0, 0.35);
}
.mesa-group-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 4px 6px 10px 6px;
    margin-bottom: 6px;
    border-bottom: 1px dashed rgba(99, 102, 241, 0.25);
}
.mesa-group-title {
    font-size: 13px;
    font-weight: 600;
    color: #4f46e5;
    text-transform: uppercase;
    letter-spacing: 0.5px;
    display: flex;
    align-items: center;
    gap: 8px;
}
html.dark .mesa-group-title {
    color: #818cf8;
}
.mesa-group-count {
    font-size: 11px;
    font-weight: 700;
    color: var(--text-muted);
    background: rgba(99, 102, 241, 0.1);
    padding: 2px 8px;
    border-radius: 10px;
}
.mesa-group-card .persona-card {
    margin-bottom: 6px;
    border-color: rgba(99, 102, 241, 0.18);
}
.mesa-group-card .persona-card:last-child {
    margin-bottom: 0;
}

/* Toast */
#toast-box {
    position: fixed;
    top: calc(16px + var(--safe-top));
    left: 16px;
    right: 16px;
    max-width: 400px;
    margin: 0 auto;
    z-index: 10000;
    pointer-events: none;
    display: flex;
    flex-direction: column;
    gap: 8px;
}
.toast {
    padding: 10px 16px;
    border-radius: 12px;
    font-size: 13px;
    font-weight: 700;
    color: #fff;
    background: #0f172a;
    box-shadow: 0 4px 14px rgba(0,0,0,0.25);
    animation: toastIn 0.25s ease both;
}
.toast.success { background: #059669; }
.toast.error { background: #dc2626; }
@keyframes toastIn { from { opacity: 0; transform: translateY(-10px); } to { opacity: 1; transform: translateY(0); } }
</style>
</head>
<body>

<!-- ═══════════════════════════════════════════════════════════════════
     PIN GATE MODAL (PIN 4642)
     ═══════════════════════════════════════════════════════════════════ -->
<div id="pin-gate">
    <div class="pin-logo">🍷</div>
    <h1 class="pin-title">Koux <span>Eventos</span></h1>
    <p class="pin-subtitle">Ingresá el PIN para acceder</p>
    <div class="pin-dots" id="pin-dots">
        <div class="pin-dot"></div>
        <div class="pin-dot"></div>
        <div class="pin-dot"></div>
        <div class="pin-dot"></div>
    </div>
    <div class="pin-error" id="pin-error"></div>
    <div class="pin-keypad" id="pin-keypad">
        <button class="pin-key" data-k="1">1</button>
        <button class="pin-key" data-k="2">2</button>
        <button class="pin-key" data-k="3">3</button>
        <button class="pin-key" data-k="4">4</button>
        <button class="pin-key" data-k="5">5</button>
        <button class="pin-key" data-k="6">6</button>
        <button class="pin-key" data-k="7">7</button>
        <button class="pin-key" data-k="8">8</button>
        <button class="pin-key" data-k="9">9</button>
        <button class="pin-key key-empty"></button>
        <button class="pin-key" data-k="0">0</button>
        <button class="pin-key key-clear" data-k="clear"><i class="fas fa-delete-left"></i></button>
    </div>
</div>

<!-- ═══════════════════════════════════════════════════════════════════
     HEADER PRINCIPAL
     ═══════════════════════════════════════════════════════════════════ -->
<header class="app-header">
    <div class="header-row">
        <div class="header-brand" onclick="openEventosModal()">
            <div class="header-brand-icon">
                <i class="fas fa-wine-glass"></i>
            </div>
            <div class="header-title-box">
                <div class="header-title" id="hdr-evento-nombre">
                    Cargando evento... <i class="fas fa-chevron-down text-xs opacity-60"></i>
                </div>
                <div class="header-subtitle" id="hdr-evento-sub">Entrada: $0</div>
            </div>
        </div>
        <div class="header-actions">
            <!-- Botón de Historial (a la izquierda del botón de modo oscuro) -->
            <button class="btn-icon-head" onclick="openHistorialModal()" title="Historial de cambios" id="btn-historial" style="position:relative;">
                <i class="fas fa-clock-rotate-left"></i>
                <span id="historial-badge" style="display:none; position:absolute; top:-3px; right:-3px; background:#6366f1; color:#fff; font-size:9px; font-weight:800; border-radius:9999px; min-width:16px; height:16px; padding:0 3px; display:inline-flex; align-items:center; justify-content:center; line-height:1;">0</span>
            </button>
            <button class="btn-icon-head" onclick="toggleTheme()" title="Cambiar tema" id="btn-theme">
                <i class="fas fa-moon"></i>
            </button>
            <button class="btn-icon-head" onclick="refreshState()" title="Actualizar datos">
                <i class="fas fa-rotate"></i>
            </button>
        </div>
    </div>
</header>

<!-- ═══════════════════════════════════════════════════════════════════
     CONTENEDOR DE PESTAÑAS
     ═══════════════════════════════════════════════════════════════════ -->
<div class="app-container">

    <!-- ── TAB 1: PERSONAS ────────────────────────────────────────── -->
    <section id="tab-personas" class="tab-content active">
        <!-- Filtros Squircle: 4 filtros divididos simétricamente al 100% (Presentes/Ausentes y Cobrados/Pendientes) -->
        <div class="filter-squircles-bar">
            <!-- 1. Presentes -->
            <button type="button" class="filter-squircle" id="flt-btn-presentes" data-pfilter="presentes" onclick="setPersonaFilter('presentes', this)" style="--f-accent:#10b981;">
                <div class="filter-sq-icon" style="background:#d1fae5; color:#059669;">
                    <i class="fas fa-user-check"></i>
                </div>
                <div class="filter-sq-text">
                    <div class="filter-sq-label">Presentes</div>
                    <div class="filter-sq-val" id="count-flt-presentes">0</div>
                </div>
            </button>

            <!-- 2. Ausentes -->
            <button type="button" class="filter-squircle" id="flt-btn-ausentes" data-pfilter="ausentes" onclick="setPersonaFilter('ausentes', this)" style="--f-accent:#64748b;">
                <div class="filter-sq-icon" style="background:#f1f5f9; color:#475569;">
                    <i class="fas fa-clock"></i>
                </div>
                <div class="filter-sq-text">
                    <div class="filter-sq-label">Ausentes</div>
                    <div class="filter-sq-val" id="count-flt-ausentes">0</div>
                </div>
            </button>

            <!-- 3. Cobrados -->
            <button type="button" class="filter-squircle" id="flt-btn-pagados" data-pfilter="pagados" onclick="setPersonaFilter('pagados', this)" style="--f-accent:#2563eb;">
                <div class="filter-sq-icon" style="background:#dbeafe; color:#2563eb;">
                    <i class="fas fa-circle-check"></i>
                </div>
                <div class="filter-sq-text">
                    <div class="filter-sq-label">Cobrados</div>
                    <div class="filter-sq-val" id="count-flt-pagados">0</div>
                </div>
            </button>

            <!-- 4. Pendientes -->
            <button type="button" class="filter-squircle" id="flt-btn-pendientes" data-pfilter="pendientes" onclick="setPersonaFilter('pendientes', this)" style="--f-accent:#d97706;">
                <div class="filter-sq-icon" style="background:#fef3c7; color:#d97706;">
                    <i class="fas fa-hourglass-half"></i>
                </div>
                <div class="filter-sq-text">
                    <div class="filter-sq-label">Pendientes</div>
                    <div class="filter-sq-val" id="count-flt-pendientes">0</div>
                </div>
            </button>
        </div>

        <!-- Buscador con Botón Mesas (Ordena por mesa como en planilla) -->
        <div style="display:flex; gap:8px; align-items:center; margin-bottom:14px;">
            <div style="position:relative; flex:1;">
                <i class="fas fa-search" style="position:absolute; left:14px; top:50%; transform:translateY(-50%); color:var(--text-muted); font-size:13px; pointer-events:none;"></i>
                <input type="text" id="search-personas" oninput="renderPersonas()" onkeyup="renderPersonas()" placeholder="Buscar por nombre, nota, asiento o mesa..." class="input-text" style="padding-left:38px; padding-right:38px; min-height:42px; font-size:14px; border-radius:14px;">
                <button type="button" id="btn-clear-search" onclick="clearSearchPersonas()" style="display:none; position:absolute; right:10px; top:50%; transform:translateY(-50%); background:transparent; border:none; color:var(--text-muted); font-size:15px; cursor:pointer; padding:6px;">
                    <i class="fas fa-times-circle"></i>
                </button>
            </div>
            <button type="button" id="btn-orden-mesas" onclick="toggleOrdenMesas()" class="btn-action btn-action-outline" style="min-height:42px; padding:0 14px; border-radius:14px; font-size:13px; font-weight:700; white-space:nowrap; gap:6px; color:#6366f1; border-color:rgba(99,102,241,0.35);" title="Ordenar invitados agrupados por mesa y número de asiento">
                <i class="fas fa-users-rectangle"></i> <span id="lbl-btn-mesas">Mesas</span>
            </button>
        </div>

        <!-- Listado de Personas -->
        <div id="list-personas"></div>

        <!-- Card Formulario para Sumar Persona en el Fondo -->
        <div class="card" style="margin-top:16px; border:2px dashed rgba(99,102,241,0.35); background:rgba(99,102,241,0.03); border-radius:18px; padding:16px;">
            <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:12px;">
                <div style="font-size:14px; font-weight:800; color:#4f46e5; text-transform:uppercase; letter-spacing:0.3px; display:flex; align-items:center; gap:8px;">
                    <i class="fas fa-user-plus"></i> Sumar Nuevo Invitado
                </div>
                <span style="font-size:11px; font-weight:700; color:var(--text-muted);">Asignación directa</span>
            </div>
            <form id="form-add-persona-bottom" onsubmit="handleAddPersonaBottom(event)">
                <div style="margin-bottom:10px;">
                    <label style="font-size:10px; font-weight:800; color:var(--text-muted); text-transform:uppercase; display:block; margin-bottom:3px;">Nombre y Apellido *</label>
                    <input type="text" id="bottom-add-persona-nombre" class="input-text" placeholder="Ej: Juan Pérez, Dani Bálzamo..." required style="min-height:42px; font-size:14px; font-weight:600; border-radius:12px;">
                </div>
                <div style="display:grid; grid-template-columns: 1fr 1fr; gap:8px; margin-bottom:10px;">
                    <div>
                        <label style="font-size:10px; font-weight:800; color:var(--text-muted); text-transform:uppercase; display:block; margin-bottom:3px;">Asiento</label>
                        <input type="text" id="bottom-add-persona-asiento" class="input-text" placeholder="Ej: 1, 2, B4..." style="min-height:40px; font-size:14px; font-weight:700; border-radius:12px;">
                    </div>
                    <div>
                        <label style="font-size:10px; font-weight:800; color:var(--text-muted); text-transform:uppercase; display:block; margin-bottom:3px;">Mesa</label>
                        <input type="text" id="bottom-add-persona-mesa" class="input-text" placeholder="Ej: 1, 2, VIP..." style="min-height:40px; font-size:14px; font-weight:700; border-radius:12px;">
                    </div>
                </div>
                <div style="margin-bottom:10px;">
                    <label style="font-size:10px; font-weight:800; color:var(--text-muted); text-transform:uppercase; display:block; margin-bottom:3px;">Teléfono WhatsApp (opcional)</label>
                    <input type="tel" id="bottom-add-persona-tel" class="input-text" placeholder="Ej: 11 2345-6789" style="min-height:40px; font-size:13px; border-radius:12px;">
                </div>
                <div style="margin-bottom:14px;">
                    <label style="font-size:10px; font-weight:800; color:var(--text-muted); text-transform:uppercase; display:block; margin-bottom:3px;">Notas / Observación (opcional)</label>
                    <input type="text" id="bottom-add-persona-notas" class="input-text" placeholder="Ej: Viene tarde, amigo de..." style="min-height:40px; font-size:13px; border-radius:12px;">
                </div>

                <!-- Botonera: Sumar Persona al lado de Imprimir Planilla A4 -->
                <div style="display:flex; gap:10px; align-items:center; flex-wrap:wrap;">
                    <button type="submit" class="btn-action btn-action-purple" style="flex:1; min-height:44px; font-size:13px; font-weight:800; border-radius:14px; gap:6px;">
                        <i class="fas fa-plus"></i> Guardar Persona
                    </button>
                    <button type="button" onclick="imprimirPlanillaA4()" class="btn-action btn-action-outline" style="min-height:44px; padding:0 16px; border-radius:14px; font-size:13px; font-weight:700; gap:6px; color:#4f46e5; border-color:rgba(79,70,229,0.35); background:rgba(99,102,241,0.06);" title="Generar e imprimir planilla A4 por mesas">
                        <i class="fas fa-print"></i> <span>Imprimir A4</span>
                    </button>
                </div>
            </form>
        </div>
    </section>

    <!-- ── TAB 2: GASTOS ─────────────────────────────────────────── -->
    <section id="tab-gastos" class="tab-content">
        <!-- Total Acumulado -->
        <div class="card" style="background:rgba(217, 119, 6, 0.08); border-color:rgba(217, 119, 6, 0.3); display:flex; align-items:center; justify-content:space-between; margin-bottom:12px;">
            <div>
                <div style="font-size:12px; font-weight:700; color:#b45309; text-transform:uppercase;">Total Gastos Acumulado</div>
                <div style="font-size:24px; font-weight:900; color:#d97706;" id="g-tot-monto">$0</div>
            </div>
            <div id="g-count-text" style="font-size:13px; font-weight:700; color:var(--text-muted);">0 registros</div>
        </div>

        <!-- Listado de Gastos -->
        <div id="list-gastos"></div>
    </section>

    <!-- ── TAB 3: VENTAS (Punto de Venta) ────────────────────────── -->
    <section id="tab-ventas" class="tab-content">
        <!-- 1. Catálogo de Productos (Tocá para sumar) -->
        <div class="card" style="margin-bottom:12px;">
            <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:8px; gap:8px;">
                <div>
                    <div class="card-title" style="margin-bottom:2px;">
                        <i class="fas fa-wine-bottle text-blue-600"></i> Catálogo de Productos
                    </div>
                    <div style="font-size:11px; color:var(--text-muted);">Tocá un producto para sumarlo al ticket actual</div>
                </div>
                <div style="display:flex; align-items:center; gap:6px;">
                    <button type="button" onclick="openEditarItemModal()" class="btn-action btn-action-outline" style="min-height:30px; font-size:11px; padding:3px 9px; border-radius:8px; color:#6366f1; border-color:rgba(99,102,241,0.35);">
                        <i class="fas fa-pen"></i> Editar Ítem
                    </button>
                    <button type="button" onclick="openNuevoItemModal()" class="btn-action btn-action-outline" style="min-height:30px; font-size:11px; padding:3px 9px; border-radius:8px;">
                        <i class="fas fa-plus"></i> Nuevo Ítem
                    </button>
                </div>
            </div>
            <div id="catalogo-items-grid" style="display:grid; grid-template-columns:repeat(2, 1fr); gap:8px;"></div>
        </div>

        <!-- 2. Ticket / Carrito de la Venta en Curso -->
        <div class="card" id="card-venta-ticket" style="margin-bottom:14px;">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:10px;">
                <div class="card-title" style="margin-bottom:0;">
                    <i class="fas fa-receipt text-emerald-600"></i> Ticket de Venta (<span id="ticket-total-items">0</span>)
                </div>
                <button type="button" onclick="clearTicket()" id="btn-clear-ticket" style="display:none; background:none; border:none; color:#ef4444; font-size:12px; font-weight:700; cursor:pointer; padding:3px 6px;">
                    <i class="fas fa-trash-can"></i> Vaciar Ticket
                </button>
            </div>

            <!-- Listado dinámico de productos que voy sumando con click -->
            <div id="ticket-items-list" style="margin-bottom:12px; display:flex; flex-direction:column; gap:6px;">
                <div style="text-align:center; padding:16px; color:var(--text-muted); font-size:13px; border:1px dashed var(--border-color); border-radius:10px;">
                    <i class="fas fa-hand-pointer" style="margin-bottom:4px; font-size:16px; opacity:0.6;"></i>
                    <div>Tocá los productos arriba para agregarlos al ticket</div>
                </div>
            </div>

            <!-- ¿Quién compra? -->
            <div style="margin-bottom:10px;">
                <label style="font-size:11px; font-weight:700; color:var(--text-muted); text-transform:uppercase;">¿Quién compra?</label>
                <select id="venta-persona-id" class="input-text" style="font-size:14px; font-weight:600;" onchange="updateVentaTotalBar()">
                    <option value="">— Consumidor Final / Barra —</option>
                </select>
            </div>

            <!-- Monto Total (Calculado automáticamente, pero modificable por el vendedor) -->
            <div style="margin-bottom:12px;">
                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:4px;">
                    <label style="font-size:11px; font-weight:700; color:var(--text-muted); text-transform:uppercase;">Monto Total ($)</label>
                    <span style="font-size:10px; color:var(--text-muted);">(Editable si deseás ajustar el total)</span>
                </div>
                <div class="vr-price-input-wrap">
                    <span class="vr-price-sign">$</span>
                    <input type="text" id="venta-monto" class="vr-price-input" placeholder="0" inputmode="numeric" required style="font-size:18px; font-weight:900;">
                </div>
            </div>

            <!-- Medio de Pago -->
            <div style="margin-bottom:14px;">
                <label style="font-size:11px; font-weight:700; color:var(--text-muted); text-transform:uppercase; display:block; margin-bottom:6px;">Medio de Pago</label>
                <div style="display:flex; gap:8px;">
                    <button type="button" class="canal-pill active" id="btn-vmetodo-efvo" data-vmetodo="efectivo" onclick="selectVentaMetodo('efectivo', this)">
                        <span class="pill-dot"></span> Efectivo
                    </button>
                    <button type="button" class="canal-pill" id="btn-vmetodo-qr" data-vmetodo="qr" onclick="selectVentaMetodo('qr', this)">
                        <i class="fas fa-qrcode"></i> QR MercadoPago
                    </button>
                    <button type="button" class="canal-pill" id="btn-vmetodo-transf" data-vmetodo="transferencia" onclick="selectVentaMetodo('transferencia', this)">
                        <span class="pill-dot"></span> Transferencia (Alias)
                    </button>
                </div>

                <!-- Box QR MercadoPago (Despliegue directo) -->
                <div class="mp-payment-box" id="mp-box-ventas-qr" style="display:none; margin-top:10px; background:rgba(37,99,235,0.06); border:1px solid rgba(37,99,235,0.22); border-radius:12px; padding:12px 14px; text-align:center;">
                    <div style="font-size:11px; font-weight:800; color:#2563eb; text-transform:uppercase; display:flex; align-items:center; justify-content:center; gap:6px; margin-bottom:8px;">
                        <i class="fas fa-qrcode"></i> Escanear QR MercadoPago
                    </div>
                    <div style="background:#ffffff; border-radius:12px; padding:12px; display:inline-block; box-shadow:0 4px 12px rgba(0,0,0,0.08);">
                        <img class="img-qr-mp" alt="QR MercadoPago" style="width:220px; height:220px; max-width:100%; border-radius:8px; display:block; margin:0 auto;">
                        <div style="font-size:13px; font-weight:800; color:#0f172a; margin-top:8px;">Cobro instantáneo con MercadoPago</div>
                    </div>
                </div>

                <!-- Box Transferencia / Alias -->
                <div class="mp-payment-box" id="mp-box-ventas-alias" style="display:none; margin-top:10px; background:rgba(37,99,235,0.06); border:1px solid rgba(37,99,235,0.22); border-radius:12px; padding:12px 14px;">
                    <div style="margin-bottom:8px;">
                        <span style="font-size:11px; font-weight:800; color:#2563eb; text-transform:uppercase; display:flex; align-items:center; gap:5px;">
                            <i class="fas fa-building-columns"></i> Datos de Transferencia
                        </span>
                    </div>
                    <div style="background:var(--bg-card); border:1px solid var(--border-color); border-radius:10px; padding:9px 12px; display:flex; justify-content:space-between; align-items:center;">
                        <div>
                            <div style="font-size:10px; font-weight:700; color:var(--text-muted); text-transform:uppercase;">Alias MercadoPago</div>
                            <div style="font-size:16px; font-weight:900; color:var(--text-primary); letter-spacing:0.3px; user-select:all;">casalebruselas</div>
                            <div style="font-size:11px; color:var(--text-muted); margin-top:1px;">Franco Nicolas Musco • MercadoPago</div>
                        </div>
                        <button type="button" onclick="copiarAlias('casalebruselas', this)" class="btn-action btn-action-outline" style="min-height:34px; font-size:12px; padding:4px 12px; border-radius:8px;">
                            <i class="fas fa-copy"></i> Copiar
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <!-- 3. Historial de Ventas en Vivo (Separado: Productos / Barra vs Entradas) — Plegado por default -->
        <div class="card" style="margin-bottom:14px;">
            <div style="display:flex; justify-content:space-between; align-items:center; cursor:pointer; user-select:none;" onclick="toggleVentasRealizadas()">
                <div class="card-title" style="margin-bottom:0; display:flex; align-items:center; gap:8px;">
                    <i class="fas fa-clock-rotate-left text-blue-600"></i>
                    <span>Ventas Realizadas</span>
                    <span class="badge-tag badge-tag-sub" id="count-ventas-totales-badge" style="font-size:11px;">0 ventas</span>
                </div>
                <div style="display:flex; align-items:center; gap:8px;">
                    <span style="font-size:12px; color:var(--text-muted); font-weight:600;" id="label-toggle-ventas">Mostrar</span>
                    <i class="fas fa-chevron-down text-xs opacity-60" id="icon-toggle-ventas" style="transition:transform 0.2s ease;"></i>
                </div>
            </div>

            <div id="wrap-ventas-realizadas-collapsible" style="display:none; margin-top:14px; border-top:1px solid var(--border-color); padding-top:12px;">
                <div style="display:flex; justify-content:flex-end; gap:6px; margin-bottom:12px;">
                    <button type="button" class="canal-pill active" id="btn-ventas-subfilter-productos" onclick="switchVentasSubfilter('productos')" style="min-height:30px; padding:4px 10px; font-size:11px;">
                        <span class="pill-dot"></span> Productos / Barra (<span id="count-ventas-productos">0</span>)
                    </button>
                    <button type="button" class="canal-pill" id="btn-ventas-subfilter-entradas" onclick="switchVentasSubfilter('entradas')" style="min-height:30px; padding:4px 10px; font-size:11px;">
                        <span class="pill-dot"></span> Entradas (<span id="count-ventas-entradas">0</span>)
                    </button>
                </div>
                <div id="list-ventas"></div>
            </div>
        </div>
    </section>

    <!-- ── TAB 4: BALANCE ────────────────────────────────────────── -->
    <section id="tab-balance" class="tab-content">
        <!-- 4 KPIs Grandes -->
        <div class="kpi-grid">
            <div class="kpi-card" style="border-color:#a7f3d0;">
                <div class="kpi-icon" style="background:#d1fae5; color:#059669;">
                    <i class="fas fa-arrow-trend-up"></i>
                </div>
                <div class="kpi-data">
                    <div class="kpi-label">Ingresos Totales</div>
                    <div class="kpi-val" style="color:#059669;" id="b-tot-ingresos">$0</div>
                </div>
            </div>
            <div class="kpi-card" style="border-color:#fecaca;">
                <div class="kpi-icon" style="background:#fee2e2; color:#dc2626;">
                    <i class="fas fa-arrow-trend-down"></i>
                </div>
                <div class="kpi-data">
                    <div class="kpi-label">Gastos + CMV Ítems</div>
                    <div class="kpi-val" style="color:#dc2626;" id="b-tot-gastos">$0</div>
                    <div style="font-size:10px; color:var(--text-muted); margin-top:2px;" id="b-sub-gastos">Op: $0 • CMV (70%): $0</div>
                </div>
            </div>
            <div class="kpi-card" style="border-color:#c7d2fe;">
                <div class="kpi-icon" style="background:#e0e7ff; color:#4f46e5;">
                    <i class="fas fa-scale-balanced"></i>
                </div>
                <div class="kpi-data">
                    <div class="kpi-label">Beneficio Real</div>
                    <div class="kpi-val" id="b-balance-neto">$0</div>
                    <div style="font-size:10px; color:var(--text-muted); margin-top:2px;" id="b-sub-neto">Neto final deducido 70% CMV</div>
                </div>
            </div>
            <div class="kpi-card">
                <div class="kpi-icon" style="background:#fef3c7; color:#d97706;">
                    <i class="fas fa-ticket"></i>
                </div>
                <div class="kpi-data">
                    <div class="kpi-label">Ticket Prom.</div>
                    <div class="kpi-val" id="b-ticket-prom">$0</div>
                </div>
            </div>
        </div>

        <!-- 1. ORIGEN DE INGRESOS & EGRESOS DE PRODUCTOS (Barra + CMV 70% a primera vista) -->
        <div class="card" style="margin-bottom:14px; border-color:rgba(37,99,235,0.25);">
            <div class="card-title" style="display:flex; justify-content:space-between; align-items:center;">
                <span><i class="fas fa-chart-pie text-purple-600"></i> Origen de Ingresos & Costes de Barra</span>
                <span class="badge-tag badge-purple">Entradas + Barra</span>
            </div>
            
            <!-- Entradas / Asistencias -->
            <div style="display:flex; justify-content:space-between; align-items:center; padding:10px 0; border-bottom:1px solid var(--border-color);">
                <div>
                    <div style="font-weight:700;"><i class="fas fa-ticket text-purple-500 mr-2"></i>Entradas / Asistencias</div>
                    <div style="font-size:11px; color:var(--text-muted);">Ingreso directo por tickets cobrados</div>
                </div>
                <span style="font-weight:800; font-size:16px; color:#059669;" id="b-ing-entradas">$0</span>
            </div>

            <!-- Ventas de Barra / Extras -->
            <div style="padding:10px 0 6px;">
                <div style="display:flex; justify-content:space-between; align-items:center;">
                    <div>
                        <div style="font-weight:700;"><i class="fas fa-wine-glass text-blue-500 mr-2"></i>Ventas de Barra / Productos</div>
                        <div style="font-size:11px; color:var(--text-muted);">Facturación bruta de ítems vendidos</div>
                    </div>
                    <span style="font-weight:800; font-size:16px; color:#2563eb;" id="b-ing-extras">$0</span>
                </div>

                <!-- Egresos / Coste de los productos vendidos (Inmediatamente debajo) -->
                <div style="margin-top:8px; padding:10px 12px; background:rgba(239,68,68,0.06); border:1px dashed rgba(239,68,68,0.3); border-radius:12px;">
                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:4px;">
                        <span style="font-size:12px; font-weight:700; color:#dc2626; display:flex; align-items:center; gap:6px;">
                            <i class="fas fa-arrow-down-long"></i> Costes de esos Productos Vendidos (70% CMV)
                        </span>
                        <span style="font-size:14px; font-weight:800; color:#dc2626;" id="b-items-costo">-$0</span>
                    </div>
                    <div style="display:flex; justify-content:space-between; align-items:center; font-size:11px; color:var(--text-muted);">
                        <span>Beneficio / Margen Neto de Barra (30%):</span>
                        <span style="font-weight:800; color:#059669;" id="b-items-beneficio">+$0</span>
                    </div>
                </div>
            </div>
        </div>

        <!-- 2. DESGLOSE DE GASTOS: COSTES DE INSUMO Y CAPITAL -->
        <div class="card" style="margin-bottom:14px; border-color:rgba(217,119,6,0.3);">
            <div class="card-title" style="display:flex; justify-content:space-between; align-items:center;">
                <span><i class="fas fa-receipt text-amber-600"></i> Gastos del Evento: Insumos vs Capital</span>
                <span class="badge-tag badge-amber" id="b-badge-gastos-op">$0</span>
            </div>

            <!-- Costes de Insumos -->
            <div style="padding:10px 0; border-bottom:1px solid var(--border-color);">
                <div style="display:flex; justify-content:space-between; align-items:center;">
                    <div>
                        <div style="font-weight:700; color:#d97706; display:flex; align-items:center; gap:6px;">
                            <i class="fas fa-utensils"></i> Costes de Insumos
                        </div>
                        <div style="font-size:11px; color:var(--text-muted); margin-top:2px;">
                            Grasa, Carré 2K, Verdura, Osobuco, Gráfica, Moldes, Harina, Butacones
                        </div>
                    </div>
                    <span style="font-weight:900; font-size:16px; color:#d97706;" id="b-gastos-insumos">$0</span>
                </div>
            </div>

            <!-- Costes de Capital -->
            <div style="padding:10px 0 4px;">
                <div style="display:flex; justify-content:space-between; align-items:center;">
                    <div>
                        <div style="font-weight:700; color:#4f46e5; display:flex; align-items:center; gap:6px;">
                            <i class="fas fa-landmark"></i> Costes de Capital
                        </div>
                        <div style="font-size:11px; color:var(--text-muted); margin-top:2px;">
                            Copas, Vajilla, Descartables, Limpieza y equipamiento de permanencia
                        </div>
                    </div>
                    <span style="font-weight:900; font-size:16px; color:#4f46e5;" id="b-gastos-capital">$0</span>
                </div>
            </div>
        </div>

        <!-- Botón de WhatsApp -->
        <button type="button" onclick="copyWhatsappSummary()" class="btn-action btn-action-emerald" style="width:100%; min-height:48px; font-size:15px; margin-bottom:14px;">
            <i class="fab fa-whatsapp" style="font-size:18px;"></i> Copiar Resumen para WhatsApp
        </button>
    </section>

</div>

<!-- ═══════════════════════════════════════════════════════════════════
     BOTÓN FLOTANTE [+] EN ESQUINA INFERIOR IZQUIERDA (Koux Flexible Style)
     ═══════════════════════════════════════════════════════════════════ -->
<div id="fab-left-backdrop" class="fab-left-backdrop" onclick="closeFabLeftMenu()"></div>
<div id="fab-left-container" class="fab-left-container">
    <button type="button"
            id="fab-main-plus-btn"
            class="fab-main-btn"
            onclick="toggleFabLeftMenu()"
            aria-label="Agregar persona o gasto">
        <i class="fas fa-plus"></i>
    </button>
    <div id="fab-left-menu" class="fab-left-menu">
        <button type="button"
                class="fab-menu-action fab-action-gasto"
                onclick="triggerAddGastoAction()">
            <i class="fas fa-receipt"></i>
            <span>Sumar Gasto</span>
        </button>
        <button type="button"
                class="fab-menu-action fab-action-persona"
                onclick="triggerAddPersonaAction()">
            <i class="fas fa-user-plus"></i>
            <span>Sumar Persona</span>
        </button>
    </div>
</div>

<!-- ═══════════════════════════════════════════════════════════════════
     BARRA FLOTANTE DE VENTA RÁPIDA (#vr-bar — Sticky sobre los tabs)
     ═══════════════════════════════════════════════════════════════════ -->
<div id="vr-bar" class="vr-bottom-bar hidden">
    <div class="vr-total-info">
        <span class="vr-total-label" id="vr-bar-sub">Total a cobrar</span>
        <span class="vr-total-amount" id="vr-bar-amount">$0</span>
    </div>
    <button type="button" class="vr-confirm-btn" onclick="handleRealizarVenta()">
        <i class="fas fa-check"></i> <span>Confirmar Venta</span>
    </button>
</div>

<!-- ═══════════════════════════════════════════════════════════════════
     TABS INFERIORES (#bottom-nav — Frosted Glass)
     ═══════════════════════════════════════════════════════════════════ -->
<nav id="bottom-nav">
    <div class="bottom-nav-inner">
        <!-- 1. Personas -->
        <button type="button" class="bottom-nav-item active" style="--btn-c: #7c3aed;" onclick="switchTab('personas', this)">
            <i class="fas fa-users bottom-nav-icon"></i>
            <span class="bottom-nav-label">Personas</span>
            <span class="bottom-nav-dot"></span>
        </button>
        <!-- 2. Gastos -->
        <button type="button" class="bottom-nav-item" style="--btn-c: #d97706;" onclick="switchTab('gastos', this)">
            <i class="fas fa-receipt bottom-nav-icon"></i>
            <span class="bottom-nav-label">Gastos</span>
        </button>
        <!-- 3. Ventas -->
        <button type="button" class="bottom-nav-item" style="--btn-c: #2563eb;" onclick="switchTab('ventas', this)">
            <i class="fas fa-bolt bottom-nav-icon"></i>
            <span class="bottom-nav-label">Ventas</span>
        </button>
        <!-- 4. Balance -->
        <button type="button" class="bottom-nav-item" style="--btn-c: #059669;" onclick="switchTab('balance', this)">
            <i class="fas fa-scale-balanced bottom-nav-icon"></i>
            <span class="bottom-nav-label">Balance</span>
        </button>
    </div>
</nav>

<!-- ═══════════════════════════════════════════════════════════════════
     MODAL: COBRAR ENTRADA DE PERSONA
     ═══════════════════════════════════════════════════════════════════ -->
<div class="modal-overlay" id="modal-cobrar-overlay" onclick="closeCobrarModal()"></div>
<div class="modal-sheet" id="modal-cobrar-sheet">
    <div class="modal-handle"></div>
    <h3 style="font-size:17px; font-weight:800; margin-bottom:4px;" id="modal-cobrar-nombre">Cobrar Entrada</h3>
    <p style="font-size:13px; color:var(--text-muted); margin-bottom:14px;">Registrar el pago de la entrada (asistencia independiente)</p>

    <div style="margin-bottom:12px;">
        <label style="font-size:11px; font-weight:700; color:var(--text-muted); text-transform:uppercase;">Monto de Entrada ($)</label>
        <div class="vr-price-input-wrap">
            <span class="vr-price-sign">$</span>
            <input type="text" id="modal-cobrar-monto" class="vr-price-input" inputmode="numeric">
        </div>
    </div>

    <div style="margin-bottom:16px;">
        <label style="font-size:11px; font-weight:700; color:var(--text-muted); text-transform:uppercase; display:block; margin-bottom:6px;">Medio de Pago</label>
        <div style="display:flex; gap:8px;">
            <button type="button" class="canal-pill active" id="btn-cobrar-efvo" onclick="selectCobrarMetodo('efectivo')">
                <span class="pill-dot"></span> Efectivo
            </button>
            <button type="button" class="canal-pill" id="btn-cobrar-qr" onclick="selectCobrarMetodo('qr')">
                <i class="fas fa-qrcode"></i> QR MercadoPago
            </button>
            <button type="button" class="canal-pill" id="btn-cobrar-transf" onclick="selectCobrarMetodo('transferencia')">
                <span class="pill-dot"></span> Transferencia (Alias)
            </button>
        </div>

        <!-- Box QR MercadoPago en Modal (Despliegue directo) -->
        <div class="mp-payment-box" id="mp-box-cobrar-qr" style="display:none; margin-top:10px; background:rgba(37,99,235,0.06); border:1px solid rgba(37,99,235,0.22); border-radius:12px; padding:12px 14px; text-align:center;">
            <div style="font-size:11px; font-weight:800; color:#2563eb; text-transform:uppercase; display:flex; align-items:center; justify-content:center; gap:6px; margin-bottom:8px;">
                <i class="fas fa-qrcode"></i> Escanear QR MercadoPago
            </div>
            <div style="background:#ffffff; border-radius:12px; padding:12px; display:inline-block; box-shadow:0 4px 12px rgba(0,0,0,0.08);">
                <img class="img-qr-mp" alt="QR MercadoPago" style="width:220px; height:220px; max-width:100%; border-radius:8px; display:block; margin:0 auto;">
                <div style="font-size:13px; font-weight:800; color:#0f172a; margin-top:8px;">Cobro instantáneo con MercadoPago</div>
            </div>
        </div>

        <!-- Box Transferencia / Alias en Modal Cobrar Entrada -->
        <div class="mp-payment-box" id="mp-box-cobrar-alias" style="display:none; margin-top:10px; background:rgba(37,99,235,0.06); border:1px solid rgba(37,99,235,0.22); border-radius:12px; padding:12px 14px;">
            <div style="margin-bottom:8px;">
                <span style="font-size:11px; font-weight:800; color:#2563eb; text-transform:uppercase; display:flex; align-items:center; gap:5px;">
                    <i class="fas fa-building-columns"></i> Datos de Transferencia
                </span>
            </div>
            <!-- Alias (Default) -->
            <div style="background:var(--bg-card); border:1px solid var(--border-color); border-radius:10px; padding:9px 12px; display:flex; justify-content:space-between; align-items:center;">
                <div>
                    <div style="font-size:10px; font-weight:700; color:var(--text-muted); text-transform:uppercase;">Alias MercadoPago</div>
                    <div style="font-size:16px; font-weight:900; color:var(--text-primary); letter-spacing:0.3px; user-select:all;">casalebruselas</div>
                    <div style="font-size:11px; color:var(--text-muted); margin-top:1px;">Franco Nicolas Musco • MercadoPago</div>
                </div>
                <button type="button" onclick="copiarAlias('casalebruselas', this)" class="btn-action btn-action-outline" style="min-height:34px; font-size:12px; padding:4px 12px; border-radius:8px;">
                    <i class="fas fa-copy"></i> Copiar
                </button>
            </div>
        </div>
    </div>

    <button type="button" onclick="confirmarCobroModal()" class="btn-action btn-action-emerald" style="width:100%; min-height:48px; font-size:15px;">
        <i class="fas fa-check"></i> Confirmar Pago de Entrada
    </button>
</div>

<!-- ═══════════════════════════════════════════════════════════════════
     MODAL: SUMAR PERSONA AL EVENTO (Bottom Sheet)
     ═══════════════════════════════════════════════════════════════════ -->
<div class="modal-overlay" id="modal-add-persona-overlay" onclick="closeAddPersonaModal()"></div>
<div class="modal-sheet" id="modal-add-persona-sheet">
    <div class="modal-handle"></div>
    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:14px;">
        <h3 style="font-size:17px; font-weight:800; margin-bottom:0; display:flex; align-items:center; gap:8px;">
            <i class="fas fa-user-plus text-purple-600"></i> Sumar Persona al Evento
        </h3>
        <button type="button" onclick="closeAddPersonaModal()" style="background:transparent; border:none; color:var(--text-muted); font-size:18px; cursor:pointer; padding:4px;"><i class="fas fa-times"></i></button>
    </div>
    <form id="form-add-persona-modal" onsubmit="handleAddPersonaModal(event)">
        <div style="margin-bottom:12px;">
            <label style="font-size:11px; font-weight:700; color:var(--text-muted); text-transform:uppercase;">Nombre y Apellido / Apodo *</label>
            <input type="text" id="modal-add-persona-nombre" class="input-text" placeholder="Ej: Dani Bálzamo, Juan Pérez..." required style="min-height:44px; font-size:15px; font-weight:600;">
        </div>
        <div style="display:grid; grid-template-columns: 1fr 1fr; gap:10px; margin-bottom:12px;">
            <div>
                <label style="font-size:11px; font-weight:700; color:var(--text-muted); text-transform:uppercase;">Asiento</label>
                <input type="text" id="modal-add-persona-asiento" class="input-text" placeholder="Ej: 1, 2, B4..." style="min-height:44px; font-size:14px; font-weight:700;">
            </div>
            <div>
                <label style="font-size:11px; font-weight:700; color:var(--text-muted); text-transform:uppercase;">Mesa</label>
                <input type="text" id="modal-add-persona-mesa" class="input-text" placeholder="Ej: 1, 2, Principal..." style="min-height:44px; font-size:14px; font-weight:700;">
            </div>
        </div>
        <div style="margin-bottom:12px;">
            <label style="font-size:11px; font-weight:700; color:var(--text-muted); text-transform:uppercase;">Teléfono WhatsApp (opcional)</label>
            <input type="tel" id="modal-add-persona-tel" class="input-text" placeholder="Ej: 11 2345-6789" style="min-height:44px; font-size:14px;">
        </div>
        <div style="margin-bottom:16px;">
            <label style="font-size:11px; font-weight:700; color:var(--text-muted); text-transform:uppercase;">Notas / Observación (opcional)</label>
            <input type="text" id="modal-add-persona-notas" class="input-text" placeholder="Ej: Viene tarde, Amigo de Pablo..." style="min-height:44px; font-size:14px;">
        </div>
        <button type="submit" class="btn-action btn-action-purple" style="width:100%; min-height:48px; font-size:15px; border-radius:14px;">
            <i class="fas fa-plus"></i> Guardar Persona
        </button>
    </form>
</div>

<!-- ═══════════════════════════════════════════════════════════════════
     MODAL: REGISTRAR / EDITAR GASTO (Bottom Sheet)
     ═══════════════════════════════════════════════════════════════════ -->
<div class="modal-overlay" id="modal-add-gasto-overlay" onclick="closeAddGastoModal()"></div>
<div class="modal-sheet" id="modal-add-gasto-sheet">
    <div class="modal-handle"></div>
    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:14px;">
        <h3 id="modal-gasto-title" style="font-size:17px; font-weight:800; margin-bottom:0; display:flex; align-items:center; gap:8px;">
            <i class="fas fa-receipt text-amber-600"></i> <span id="modal-gasto-title-text">Registrar Gasto del Evento</span>
        </h3>
        <button type="button" onclick="closeAddGastoModal()" style="background:transparent; border:none; color:var(--text-muted); font-size:18px; cursor:pointer; padding:4px;"><i class="fas fa-times"></i></button>
    </div>
    <form id="form-add-gasto-modal" onsubmit="handleAddGastoModal(event)">
        <input type="hidden" id="modal-gasto-id" value="">
        <div style="margin-bottom:12px;">
            <label style="font-size:11px; font-weight:700; color:var(--text-muted); text-transform:uppercase;">Concepto *</label>
            <input type="text" id="modal-gasto-concepto" class="input-text" placeholder="Ej: Vinos Bodega, Quesos, Hielo, Copas..." required style="min-height:44px; font-size:15px; font-weight:600;">
        </div>
        <div style="display:grid; grid-template-columns: 1fr 1fr; gap:10px; margin-bottom:12px;">
            <div>
                <label style="font-size:11px; font-weight:700; color:var(--text-muted); text-transform:uppercase;">Monto ($) *</label>
                <div class="vr-price-input-wrap">
                    <span class="vr-price-sign">$</span>
                    <input type="text" id="modal-gasto-monto" class="vr-price-input" placeholder="0" inputmode="numeric" required style="min-height:44px; font-size:16px;">
                </div>
            </div>
            <div>
                <label style="font-size:11px; font-weight:700; color:var(--text-muted); text-transform:uppercase;">Medio de Pago</label>
                <div style="display:flex; gap:6px; margin-top:4px;">
                    <button type="button" class="canal-pill active" id="modal-pill-gasto-efvo" onclick="selectModalGastoMetodo('efectivo')" style="flex:1; justify-content:center; min-height:44px;">
                        <span class="pill-dot"></span> Efectivo
                    </button>
                    <button type="button" class="canal-pill" id="modal-pill-gasto-transf" onclick="selectModalGastoMetodo('transferencia')" style="flex:1; justify-content:center; min-height:44px;">
                        <span class="pill-dot"></span> Transf.
                    </button>
                </div>
            </div>
        </div>
        <div style="margin-bottom:16px;">
            <label style="font-size:11px; font-weight:700; color:var(--text-muted); text-transform:uppercase;">Notas / Detalle (opcional)</label>
            <input type="text" id="modal-gasto-notas" class="input-text" placeholder="Detalles, unidades, estado..." style="min-height:44px; font-size:14px;">
        </div>
        <button type="submit" id="modal-gasto-submit-btn" class="btn-action btn-action-amber" style="width:100%; min-height:48px; font-size:15px; border-radius:14px;">
            <i class="fas fa-save"></i> <span id="modal-gasto-btn-text">Guardar Gasto</span>
        </button>
    </form>
</div>

<!-- ═══════════════════════════════════════════════════════════════════
     MODAL: NUEVO O EDITAR ÍTEM DE CATÁLOGO
     ═══════════════════════════════════════════════════════════════════ -->
<div class="modal-overlay" id="modal-item-overlay" onclick="closeNuevoItemModal()"></div>
<div class="modal-sheet" id="modal-item-sheet">
    <div class="modal-handle"></div>
    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:4px;">
        <h3 style="font-size:17px; font-weight:800; margin-bottom:0;" id="modal-item-title">Nuevo Producto / Ítem</h3>
        <button type="button" onclick="closeNuevoItemModal()" style="background:transparent; border:none; color:var(--text-muted); font-size:18px; cursor:pointer; padding:4px;"><i class="fas fa-times"></i></button>
    </div>
    <p style="font-size:13px; color:var(--text-muted); margin-bottom:14px;" id="modal-item-sub">Agregalo para poder venderlo con un clic</p>
    
    <input type="hidden" id="edit-item-id" value="">

    <!-- Selector de producto a editar si está en modo edición -->
    <div id="wrap-select-edit-item" style="display:none; margin-bottom:12px;">
        <label style="font-size:11px; font-weight:700; color:var(--text-muted); text-transform:uppercase;">Elegí el producto a modificar</label>
        <select id="select-item-to-edit" class="input-text" onchange="onSelectEditItemChange()" style="min-height:44px; font-size:14px; font-weight:600;"></select>
    </div>

    <div style="margin-bottom:10px;">
        <label style="font-size:11px; font-weight:700; color:var(--text-muted); text-transform:uppercase;">Nombre del Producto</label>
        <input type="text" id="nuevo-item-nombre" class="input-text" placeholder="Ej: Botella Cabernet, Copa extra..." required>
    </div>
    <div style="margin-bottom:16px;">
        <label style="font-size:11px; font-weight:700; color:var(--text-muted); text-transform:uppercase;">Precio Sugerido ($)</label>
        <div class="vr-price-input-wrap">
            <span class="vr-price-sign">$</span>
            <input type="text" id="nuevo-item-precio" class="vr-price-input" placeholder="0" inputmode="numeric" required>
        </div>
    </div>
    
    <div style="display:flex; gap:8px;">
        <button type="button" id="btn-eliminar-item" onclick="eliminarItemCatalogo()" class="btn-action btn-action-danger" style="display:none; flex:1; min-height:46px;">
            <i class="fas fa-trash-can"></i> Desactivar
        </button>
        <button type="button" onclick="guardarItemCatalogo()" class="btn-action btn-action-indigo" style="flex:2; min-height:46px;">
            <i class="fas fa-save"></i> <span id="label-guardar-item">Guardar Ítem</span>
        </button>
    </div>
</div>

<!-- ═══════════════════════════════════════════════════════════════════
     MODAL: CONFIGURACIÓN Y GESTIÓN DE EVENTOS
     ═══════════════════════════════════════════════════════════════════ -->
<div class="modal-overlay" id="modal-evento-overlay" onclick="closeEventosModal()"></div>
<div class="modal-sheet" id="modal-evento-sheet" style="max-height:88vh; display:flex; flex-direction:column;">
    <div class="modal-handle"></div>
    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:4px; flex-shrink:0;">
        <h3 style="font-size:17px; font-weight:800; margin-bottom:0; display:flex; align-items:center; gap:8px;">
            <i class="fas fa-wine-glass text-purple-600"></i> <span id="modal-evento-title">Eventos y Precio de Entrada</span>
        </h3>
        <button type="button" onclick="closeEventosModal()" style="background:transparent; border:none; color:var(--text-muted); font-size:18px; cursor:pointer; padding:4px;"><i class="fas fa-times"></i></button>
    </div>
    <p style="font-size:13px; color:var(--text-muted); margin-bottom:14px; flex-shrink:0;">Editá el nombre y precio del evento seleccionado o cambiá a otro</p>

    <div style="overflow-y:auto; flex:1; padding-right:2px;">
        <!-- Card: Edición del Evento Seleccionado -->
        <div class="card" style="border:1.5px solid rgba(124,58,237,0.3); background:rgba(124,58,237,0.03); margin-bottom:16px; padding:14px; border-radius:14px;">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:10px;">
                <span style="font-size:11px; font-weight:800; color:#7c3aed; text-transform:uppercase; letter-spacing:0.3px;">
                    <i class="fas fa-pen-to-square"></i> <span id="cfg-form-title">Editar Evento Activo</span>
                </span>
                <span id="cfg-evento-badge" class="badge-tag badge-purple" style="font-size:10px;">EN EDICIÓN</span>
            </div>
            <input type="hidden" id="cfg-evento-id" value="">
            <div style="margin-bottom:10px;">
                <label style="font-size:11px; font-weight:700; color:var(--text-muted); text-transform:uppercase; display:block; margin-bottom:3px;">Nombre del Evento *</label>
                <input type="text" id="cfg-evento-nombre" class="input-text" placeholder="Ej: Cata de Vinos 31/10, Sunset Peru..." style="min-height:42px; font-weight:700;">
            </div>
            <div style="margin-bottom:12px;">
                <label style="font-size:11px; font-weight:700; color:var(--text-muted); text-transform:uppercase; display:block; margin-bottom:3px;">Precio Base de Entrada ($)</label>
                <div class="vr-price-input-wrap">
                    <span class="vr-price-sign">$</span>
                    <input type="text" id="cfg-evento-precio" class="vr-price-input" inputmode="numeric" placeholder="0" style="min-height:42px; font-weight:800; font-size:16px;">
                </div>
            </div>
            <div style="display:flex; gap:8px;">
                <button type="button" onclick="guardarAjustesEvento()" class="btn-action btn-action-purple" style="flex:1; min-height:42px; font-size:13px; font-weight:800; border-radius:12px;">
                    <i class="fas fa-save"></i> <span id="btn-label-guardar-evento">Guardar Cambios</span>
                </button>
                <button type="button" id="btn-cancelar-edicion-otro-evento" onclick="cancelarEdicionOtroEvento()" class="btn-action btn-action-outline" style="display:none; min-height:42px; font-size:12px; border-radius:12px; padding:0 12px;">
                    Cancelar
                </button>
            </div>
        </div>

        <!-- Lista de Eventos: Seleccionar o Editar cualquier otro -->
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:8px;">
            <h4 style="font-size:13px; font-weight:800; text-transform:uppercase; color:var(--text-muted); margin-bottom:0; letter-spacing:0.3px;">
                <i class="fas fa-list"></i> Todos los Eventos
            </h4>
            <span style="font-size:11px; color:var(--text-muted);">Tocá para activar o editá</span>
        </div>
        <div id="cfg-eventos-lista" style="display:flex; flex-direction:column; gap:8px; margin-bottom:14px;"></div>

        <button type="button" onclick="mostrarCrearNuevoEvento()" class="btn-action btn-action-outline" style="width:100%; min-height:44px; font-size:13px; font-weight:700; border-radius:12px; border-style:dashed; color:#6366f1; border-color:rgba(99,102,241,0.4); background:rgba(99,102,241,0.03);">
            <i class="fas fa-plus-circle"></i> Crear Nuevo Evento Futuro
        </button>
    </div>
</div>

<!-- ═══════════════════════════════════════════════════════════════════
     MODAL: HISTORIAL DE CAMBIOS Y AUDITORÍA
     ═══════════════════════════════════════════════════════════════════ -->
<div class="modal-overlay" id="modal-historial-overlay" onclick="closeHistorialModal()"></div>
<div class="modal-sheet" id="modal-historial-sheet" style="max-height:85vh; display:flex; flex-direction:column;">
    <div class="modal-handle"></div>
    <div style="display:flex; justify-content:space-between; align-items:flex-start; margin-bottom:12px; flex-shrink:0;">
        <div>
            <div style="font-size:17px; font-weight:800; display:flex; align-items:center; gap:8px;">
                <i class="fas fa-clock-rotate-left" style="color:#6366f1;"></i> Historial de Cambios
            </div>
            <div style="font-size:12px; color:var(--text-muted); margin-top:2px;">Registro de modificaciones: valores anteriores y nuevos</div>
        </div>
        <button type="button" onclick="closeHistorialModal()" style="background:transparent; border:none; color:var(--text-muted); font-size:20px; cursor:pointer; padding:4px;"><i class="fas fa-times"></i></button>
    </div>
    
    <div id="list-historial" style="overflow-y:auto; flex:1; -webkit-overflow-scrolling:touch; padding-right:2px; display:flex; flex-direction:column; gap:10px;">
        <!-- Se llena con renderHistorial() -->
    </div>
</div>

<!-- Toast Container -->
<div id="toast-box"></div>

<!-- ═══════════════════════════════════════════════════════════════════
     JAVASCRIPT DE LA APLICACIÓN
     ═══════════════════════════════════════════════════════════════════ -->
<script>
(function() {
    'use strict';

    const AJAX_URL = '<?php echo esc_js($ajax_url); ?>';
    const NONCE    = '<?php echo esc_js($nonce); ?>';
    const PIN_REAL = '4642';

    // ── Estado Global ───────────────────────────────────────────────
    let pinBuffer = '';
    let currentTab = 'personas';
    let appState = null;
    let personaFilter = 'todos';
    let gastoMetodo = 'efectivo';
    let ventaMetodo = 'efectivo';
    const QR_MERCADOPAGO_B64 = "data:image/png;base64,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";
    let ventaTicket = []; // Carrito / listado de productos sumados por clic
    let ordenMesasActivo = false; // Alternar orden alfabético vs orden por mesas
    let modalPersonaId = null;
    let modalCobrarMetodo = 'efectivo';

    // ── Inicialización ──────────────────────────────────────────────
    window.addEventListener('DOMContentLoaded', () => {
        setupPinKeypad();
        setupPrecioFormatters();
        setupSearchInput();
        initTheme();
        initQRImages();
        checkAuthOrGate();
    });

    function setupSearchInput() {
        const inp = document.getElementById('search-personas');
        if (!inp) return;
        ['input', 'keyup', 'change', 'search'].forEach(evt => {
            inp.addEventListener(evt, () => renderPersonas());
        });
    }

    // ── PIN GATE ────────────────────────────────────────────────────
    function setupPinKeypad() {
        document.querySelectorAll('.pin-key[data-k]').forEach(btn => {
            btn.addEventListener('click', () => {
                const k = btn.dataset.k;
                if (k === 'clear') {
                    pinBuffer = pinBuffer.slice(0, -1);
                } else if (pinBuffer.length < 4) {
                    pinBuffer += k;
                }
                updatePinDots();
                if (pinBuffer.length === 4) {
                    verifyPinSubmit(pinBuffer);
                }
            });
        });

        window.addEventListener('keydown', (e) => {
            if (document.getElementById('pin-gate').classList.contains('hidden')) return;
            if (e.key >= '0' && e.key <= '9') {
                if (pinBuffer.length < 4) {
                    pinBuffer += e.key;
                    updatePinDots();
                    if (pinBuffer.length === 4) verifyPinSubmit(pinBuffer);
                }
            } else if (e.key === 'Backspace') {
                pinBuffer = pinBuffer.slice(0, -1);
                updatePinDots();
            }
        });
    }

    function updatePinDots() {
        const dots = document.querySelectorAll('.pin-dot');
        dots.forEach((d, idx) => {
            d.classList.toggle('filled', idx < pinBuffer.length);
        });
        document.getElementById('pin-error').textContent = '';
    }

    function verifyPinSubmit(pin) {
        api('check_pin', { pin }).then(res => {
            if (res.success) {
                document.getElementById('pin-gate').classList.add('hidden');
                loadState();
            } else {
                showPinError('PIN incorrecto');
            }
        }).catch(() => {
            showPinError('PIN incorrecto');
        });
    }

    function showPinError(msg) {
        const err = document.getElementById('pin-error');
        err.textContent = msg;
        const gate = document.getElementById('pin-gate');
        gate.classList.add('shake');
        setTimeout(() => gate.classList.remove('shake'), 400);
        pinBuffer = '';
        updatePinDots();
    }

    function checkAuthOrGate() {
        api('get_state').then(res => {
            document.getElementById('pin-gate').classList.add('hidden');
            handleStateLoaded(res.data);
        }).catch(() => {
            document.getElementById('pin-gate').classList.remove('hidden');
        });
    }

    // ── API HELPER ──────────────────────────────────────────────────
    function api(action, data = {}) {
        const fd = new FormData();
        fd.append('action', 'koux_eventos_' + action);
        fd.append('_ajax_nonce', NONCE);
        for (const k in data) {
            fd.append(k, data[k]);
        }
        return fetch(AJAX_URL, { method: 'POST', body: fd })
            .then(r => r.json())
            .then(res => {
                if (!res.success) throw new Error(res.data?.error || 'Error');
                return res;
            });
    }

    // ── PrecioFormatter (Formato Argentino con separador de miles) ──
    function formatPesos(val) {
        const n = Math.round(parseFloat(val) || 0);
        return n.toLocaleString('es-AR');
    }

    function parsePesos(str) {
        if (!str) return 0;
        return parseFloat(String(str).replace(/\./g, '').replace(',', '.')) || 0;
    }

    function setupPrecioFormatters() {
        document.querySelectorAll('.vr-price-input').forEach(inp => {
            inp.addEventListener('input', function() {
                const digits = this.value.replace(/[^0-9]/g, '');
                if (!digits) { this.value = ''; return; }
                const cursor = this.selectionEnd;
                const oldLen = this.value.length;
                this.value = parseInt(digits, 10).toLocaleString('es-AR');
                try {
                    this.setSelectionRange(cursor + this.value.length - oldLen, cursor + this.value.length - oldLen);
                } catch(e) {}
            });
        });
    }

    // ── CARGA Y RENDERIZADO DEL ESTADO ─────────────────────────────
    window.refreshState = function() {
        loadState();
        showToast('Datos actualizados', 'success');
    };

    function loadState() {
        api('get_state').then(res => handleStateLoaded(res.data)).catch(e => showToast(e.message, 'error'));
    }

    function formatFechaHora(dateStr) {
        if (!dateStr) return '';
        try {
            const d = new Date(dateStr.replace(/-/g, '/'));
            if (isNaN(d.getTime())) return dateStr;
            const dia = String(d.getDate()).padStart(2, '0');
            const mes = String(d.getMonth() + 1).padStart(2, '0');
            const horas = String(d.getHours()).padStart(2, '0');
            const mins = String(d.getMinutes()).padStart(2, '0');
            return `${dia}/${mes} ${horas}:${mins} hs`;
        } catch(e) {
            return dateStr;
        }
    }

    function handleStateLoaded(state) {
        appState = state;
        renderHeader();
        renderPersonas();
        renderGastos();
        renderCatalogo();
        renderVentas();
        renderBalance();
        renderHistorial();
        renderEventosConfigModal();
        initQRImages();
    }

    // ── HEADER ──────────────────────────────────────────────────────
    function renderHeader() {
        if (!appState || !appState.evento) return;
        const ev = appState.evento;
        const totPersonas = (appState.personas || []).length;
        document.getElementById('hdr-evento-nombre').innerHTML = `${escapeHtml(ev.nombre)} <i class="fas fa-chevron-down text-xs opacity-60"></i>`;
        document.getElementById('hdr-evento-sub').textContent = `Entrada: $${formatPesos(ev.precio_entrada_default)} • ${totPersonas} Invitados`;
    }

    // ── TAB SWITCHER ────────────────────────────────────────────────
    window.switchTab = function(tabName, el) {
        currentTab = tabName;
        document.querySelectorAll('.tab-content').forEach(s => s.classList.remove('active'));
        document.getElementById('tab-' + tabName).classList.add('active');

        document.querySelectorAll('.bottom-nav-item').forEach(b => {
            b.classList.remove('active');
            const dot = b.querySelector('.bottom-nav-dot');
            if (dot) dot.remove();
        });

        el.classList.add('active');
        const newDot = document.createElement('span');
        newDot.className = 'bottom-nav-dot';
        el.appendChild(newDot);

        // Barra flotante de cobro rápido (#vr-bar)
        const vrBar = document.getElementById('vr-bar');
        if (vrBar) {
            const montoVal = parsePesos(document.getElementById('venta-monto')?.value || 0);
            if (tabName === 'ventas' && montoVal > 0) {
                vrBar.classList.remove('hidden');
            } else {
                vrBar.classList.add('hidden');
            }
        }

        // FAB Speed Dial en esquina izquierda visible en todas las vistas operativas principales
        const fabLeftContainer = document.getElementById('fab-left-container');
        if (fabLeftContainer) {
            fabLeftContainer.style.setProperty('display', (tabName === 'personas' || tabName === 'gastos' || tabName === 'ventas' || tabName === 'balance') ? 'flex' : 'none', 'important');
        }
        closeFabLeftMenu();

        window.scrollTo({ top: 0, behavior: 'smooth' });
    };

    // ── GESTIÓN DE FAB SPEED DIAL (ESQUINA INFERIOR IZQUIERDA) ──────
    window.toggleFabLeftMenu = function() {
        const menu = document.getElementById('fab-left-menu');
        const btn = document.getElementById('fab-main-plus-btn');
        const backdrop = document.getElementById('fab-left-backdrop');
        if (!menu || !btn) return;

        const isOpen = menu.classList.contains('open');
        if (isOpen) {
            window.closeFabLeftMenu();
        } else {
            menu.classList.add('open');
            btn.classList.add('active');
            if (backdrop) backdrop.classList.add('open');
        }
    };

    window.closeFabLeftMenu = function() {
        const menu = document.getElementById('fab-left-menu');
        const btn = document.getElementById('fab-main-plus-btn');
        const backdrop = document.getElementById('fab-left-backdrop');
        if (menu) menu.classList.remove('open');
        if (btn) btn.classList.remove('active');
        if (backdrop) backdrop.classList.remove('open');
    };

    window.triggerAddPersonaAction = function() {
        window.closeFabLeftMenu();
        window.openAddPersonaModal();
    };

    window.triggerAddGastoAction = function() {
        window.closeFabLeftMenu();
        window.openAddGastoModal();
    };

    // ── TAB 1: PERSONAS ─────────────────────────────────────────────
    window.setPersonaFilter = function(f, el) {
        if (personaFilter === f) {
            // Des-tildar filtro activo -> vuelve a mostrar todos
            personaFilter = 'todos';
            document.querySelectorAll('.filter-squircle').forEach(b => b.classList.remove('active'));
        } else {
            personaFilter = f;
            document.querySelectorAll('.filter-squircle').forEach(b => b.classList.remove('active'));
            if (el) el.classList.add('active');
        }
        renderPersonas();
    };

    window.openAddPersonaModal = function() {
        document.getElementById('modal-add-persona-nombre').value = '';
        document.getElementById('modal-add-persona-asiento').value = '';
        document.getElementById('modal-add-persona-mesa').value = '';
        document.getElementById('modal-add-persona-tel').value = '';
        document.getElementById('modal-add-persona-notas').value = '';
        document.getElementById('modal-add-persona-overlay').classList.add('open');
        document.getElementById('modal-add-persona-sheet').classList.add('open');
        setTimeout(() => {
            const inp = document.getElementById('modal-add-persona-nombre');
            if (inp) inp.focus();
        }, 200);
    };

    window.closeAddPersonaModal = function() {
        document.getElementById('modal-add-persona-overlay').classList.remove('open');
        document.getElementById('modal-add-persona-sheet').classList.remove('open');
    };

    window.handleAddPersonaBottom = function(e) {
        e.preventDefault();
        const nombreInp  = document.getElementById('bottom-add-persona-nombre');
        const asientoInp = document.getElementById('bottom-add-persona-asiento');
        const mesaInp    = document.getElementById('bottom-add-persona-mesa');
        const telInp     = document.getElementById('bottom-add-persona-tel');
        const notasInp   = document.getElementById('bottom-add-persona-notas');

        const nombre = nombreInp ? nombreInp.value.trim() : '';
        if (!nombre) return;

        api('add_persona', {
            nombre,
            asiento: asientoInp ? asientoInp.value.trim() : '',
            mesa: mesaInp ? mesaInp.value.trim() : '',
            telefono: telInp ? telInp.value.trim() : '',
            notas: notasInp ? notasInp.value.trim() : '',
            evento_id: appState.evento.id,
        }).then(() => {
            showToast('Persona sumada con éxito ✓', 'success');
            if (nombreInp) nombreInp.value = '';
            if (asientoInp) asientoInp.value = '';
            if (mesaInp) mesaInp.value = '';
            if (telInp) telInp.value = '';
            if (notasInp) notasInp.value = '';
            loadState();
        }).catch(err => showToast(err.message, 'error'));
    };

    window.handleAddPersonaModal = function(e) {
        e.preventDefault();
        const nombreInp = document.getElementById('modal-add-persona-nombre');
        const asientoInp = document.getElementById('modal-add-persona-asiento');
        const mesaInp = document.getElementById('modal-add-persona-mesa');
        const telInp = document.getElementById('modal-add-persona-tel');
        const notasInp = document.getElementById('modal-add-persona-notas');

        const nombre = nombreInp.value.trim();
        if (!nombre) return;

        api('add_persona', {
            nombre,
            asiento: asientoInp ? asientoInp.value.trim() : '',
            mesa: mesaInp ? mesaInp.value.trim() : '',
            telefono: telInp.value.trim(),
            notas: notasInp.value.trim(),
            evento_id: appState.evento.id,
        }).then(() => {
            closeAddPersonaModal();
            showToast('Persona sumada con éxito', 'success');
            loadState();
        }).catch(err => showToast(err.message, 'error'));
    };

    // Normalizador de texto para búsquedas (quita tildes y diacríticos)
    function normalizeSearch(str) {
        if (!str) return '';
        return String(str)
            .normalize('NFD')
            .replace(/[\u0300-\u036f]/g, '')
            .toLowerCase()
            .trim();
    }

    window.clearSearchPersonas = function() {
        const inp = document.getElementById('search-personas');
        if (inp) {
            inp.value = '';
            inp.focus();
        }
        renderPersonas();
    };

    window.toggleOrdenMesas = function() {
        ordenMesasActivo = !ordenMesasActivo;
        const btn = document.getElementById('btn-orden-mesas');
        if (btn) {
            btn.classList.toggle('active', ordenMesasActivo);
            if (ordenMesasActivo) {
                btn.style.background = '#6366f1';
                btn.style.color = '#ffffff';
                btn.style.borderColor = '#6366f1';
                showToast('Ordenado por mesas y asientos', 'info');
            } else {
                btn.style.background = '';
                btn.style.color = '#6366f1';
                btn.style.borderColor = 'rgba(99,102,241,0.35)';
                showToast('Orden restablecido', 'info');
            }
        }
        renderPersonas();
    };

    window.renderPersonas = renderPersonas;

    function renderPersonas() {
        if (!appState) return;
        const personas = appState.personas || [];
        const searchInput = document.getElementById('search-personas');
        const rawQ = (searchInput?.value || '').trim();
        const q = normalizeSearch(rawQ);

        // Control del botón limpiar búsqueda
        const clearBtn = document.getElementById('btn-clear-search');
        if (clearBtn) {
            clearBtn.style.display = rawQ ? 'block' : 'none';
        }

        let presentes = 0, ausentes = 0, pagados = 0, pendientes = 0, recaudado = 0;
        personas.forEach(p => {
            if (parseInt(p.asistio)) {
                presentes++;
            } else {
                ausentes++;
            }
            if (parseInt(p.pagado)) {
                pagados++;
                recaudado += parseFloat(p.monto_entrada || 0);
            } else {
                pendientes++;
            }
        });

        const ev = appState.evento;
        if (ev) {
            const sub = document.getElementById('hdr-evento-sub');
            if (sub) {
                const recStr = recaudado > 0 ? ` • Recaudado: $${formatPesos(recaudado)}` : '';
                sub.textContent = `Entrada: $${formatPesos(ev.precio_entrada_default)} • ${personas.length} Invitados${recStr}`;
            }
        }

        const elPres = document.getElementById('count-flt-presentes');
        if (elPres) elPres.textContent = presentes;
        const elAus = document.getElementById('count-flt-ausentes');
        if (elAus) elAus.textContent = ausentes;
        const elPag = document.getElementById('count-flt-pagados');
        if (elPag) elPag.textContent = pagados;
        const elPend = document.getElementById('count-flt-pendientes');
        if (elPend) elPend.textContent = pendientes;

        // Auto-ocultar botones cuyo contador sea 0
        const btnPres = document.getElementById('flt-btn-presentes');
        if (btnPres) btnPres.style.display = presentes > 0 ? 'flex' : 'none';

        const btnAus = document.getElementById('flt-btn-ausentes');
        if (btnAus) btnAus.style.display = ausentes > 0 ? 'flex' : 'none';

        const btnPag = document.getElementById('flt-btn-pagados');
        if (btnPag) btnPag.style.display = pagados > 0 ? 'flex' : 'none';

        const btnPend = document.getElementById('flt-btn-pendientes');
        if (btnPend) btnPend.style.display = pendientes > 0 ? 'flex' : 'none';

        // Si el filtro actualmente seleccionado tiene count 0, restablecer a 'todos'
        if ((personaFilter === 'presentes' && presentes === 0) ||
            (personaFilter === 'ausentes' && ausentes === 0) ||
            (personaFilter === 'pagados' && pagados === 0) ||
            (personaFilter === 'pendientes' && pendientes === 0)) {
            personaFilter = 'todos';
            document.querySelectorAll('.filter-squircle').forEach(b => b.classList.remove('active'));
        }

        // Filtrado inteligente integral por texto normalizado
        const filtered = personas.filter(p => {
            if (q) {
                const nNombre  = normalizeSearch(p.nombre);
                const nNotas   = normalizeSearch(p.notas);
                const nAsiento = normalizeSearch(p.asiento);
                const nMesa    = normalizeSearch(p.mesa);
                const nTel     = (p.telefono || '').replace(/\D/g, '');
                const qDigits  = q.replace(/\D/g, '');

                const matchNombre  = nNombre.includes(q);
                const matchNotas   = nNotas.includes(q);
                const matchAsiento = nAsiento ? (nAsiento === q || `asiento ${nAsiento}`.includes(q) || nAsiento.includes(q)) : false;
                const matchMesa    = nMesa ? (nMesa === q || `mesa ${nMesa}`.includes(q) || nMesa.includes(q)) : false;
                const matchTel     = (qDigits && nTel) ? nTel.includes(qDigits) : (p.telefono || '').toLowerCase().includes(q);

                if (!matchNombre && !matchNotas && !matchAsiento && !matchMesa && !matchTel) return false;
            }

            if (personaFilter === 'presentes') return parseInt(p.asistio);
            if (personaFilter === 'ausentes') return !parseInt(p.asistio);
            if (personaFilter === 'pagados') return parseInt(p.pagado);
            if (personaFilter === 'pendientes') return !parseInt(p.pagado);
            return true;
        });

        // Ordenar por mesas si el botón Mesas está activo
        if (ordenMesasActivo) {
            filtered.sort((a, b) => {
                const getMesaNum = (m) => {
                    const clean = (m || '').trim();
                    if (!clean || clean === '-') return 999;
                    const num = parseInt(clean.replace(/\D/g, ''), 10);
                    return isNaN(num) ? 998 : num;
                };
                const getAsientoNum = (s) => {
                    const clean = (s || '').trim();
                    if (!clean || clean === '-') return 999;
                    const num = parseInt(clean.replace(/\D/g, ''), 10);
                    return isNaN(num) ? 998 : num;
                };
                const mA = getMesaNum(a.mesa);
                const mB = getMesaNum(b.mesa);
                if (mA !== mB) return mA - mB;

                const sA = getAsientoNum(a.asiento);
                const sB = getAsientoNum(b.asiento);
                if (sA !== sB) return sA - sB;

                return (a.nombre || '').localeCompare(b.nombre || '');
            });
        }

        function renderPersonaCardHtml(p) {
            const isAsistio = parseInt(p.asistio);
            const isPagado  = parseInt(p.pagado);
            const montoEntrada = parseFloat(p.monto_entrada || appState.evento.precio_entrada_default);

            return `
            <div class="persona-card ${isAsistio ? 'is-presente' : 'is-ausente'}" id="persona-card-${p.id}">
                <div class="persona-row-header" onclick="togglePersonaEdit(${p.id})">
                    <div class="persona-info">
                        <div class="persona-name-wrap">
                            <span class="persona-name">${escapeHtml(p.nombre)}</span>
                            ${isAsistio 
                                ? `<span class="badge-asistencia-presente"><i class="fas fa-circle-check"></i> Presente</span>` 
                                : `<span class="badge-asistencia-ausente"><i class="fas fa-clock"></i> Ausente</span>`
                            }
                        </div>
                        <div class="persona-meta">
                            ${p.telefono ? `<a href="https://wa.me/${escapeHtml(p.telefono.replace(/\D/g, ''))}" target="_blank" onclick="event.stopPropagation();" style="color:#10b981; text-decoration:none;"><i class="fab fa-whatsapp"></i> ${escapeHtml(p.telefono)}</a> <span>•</span>` : ''}
                            <span style="color:var(--text-main); font-weight:600;"><i class="fas fa-chair" style="opacity:0.6; font-size:11px;"></i> Asiento: <b>${escapeHtml(p.asiento || '-')}</b></span>
                            <span>•</span>
                            <span style="color:var(--text-main); font-weight:600;"><i class="fas fa-users-rectangle" style="opacity:0.6; font-size:11px;"></i> Mesa: <b>${escapeHtml(p.mesa || '-')}</b></span>
                        </div>
                    </div>
                    <div class="persona-actions" onclick="event.stopPropagation();">
                        <!-- Botón 1: Si está presente (activo) fondo verde llamativo con texto Presente / clic para ausente. Si está ausente botón gris tenue con texto Dar Presente -->
                        <button type="button" onclick="handleTogglePresente(${p.id}, ${isAsistio ? 0 : 1})" class="btn-presente ${isAsistio ? 'active' : ''}" title="${isAsistio ? 'Clic para marcar como Ausente' : 'Clic para marcar Presente'}">
                            <i class="fas ${isAsistio ? 'fa-user-check' : 'fa-user-clock'}"></i>
                            <span>${isAsistio ? 'Presente' : 'Ausente'}</span>
                        </button>

                        <!-- Botón 2: Cobrar solo si NO está abonado. Si ya está abonado no aparece -->
                        ${isPagado ? '' : `<button type="button" onclick="openCobrarModal(${p.id}, '${escapeHtml(p.nombre)}', ${montoEntrada})" class="btn-cobrar" title="Cobrar entrada">
                             <i class="fas fa-dollar-sign"></i> Cobrar
                           </button>`}

                        <!-- Botón 3: Editar (despliega ficha de edición) -->
                        <button type="button" onclick="togglePersonaEdit(${p.id})" class="btn-persona-edit" title="Editar asiento, mesa, contacto y notas">
                            <i class="fas fa-pen-to-square"></i>
                            <span>Editar</span>
                        </button>
                    </div>
                </div>

                <!-- Desplegable: Observaciones, Teléfono, Edición de campos y Tilde de Confirmación -->
                <div id="persona-edit-panel-${p.id}" class="persona-edit-panel" style="display:none;" onclick="event.stopPropagation();">
                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:10px;">
                        <div style="font-weight:800; color:#6366f1; font-size:11px; text-transform:uppercase; display:flex; align-items:center; gap:6px;">
                            <i class="fas fa-user-pen"></i> Contacto & Observaciones
                        </div>
                        ${p.telefono ? `<a href="https://wa.me/${escapeHtml(p.telefono.replace(/\D/g, ''))}" target="_blank" style="font-size:11px; font-weight:700; color:#10b981; text-decoration:none; display:inline-flex; align-items:center; gap:4px; background:rgba(16,185,129,0.12); padding:3px 9px; border-radius:6px;"><i class="fab fa-whatsapp"></i> Chat WhatsApp</a>` : ''}
                    </div>

                    <div style="display:grid; grid-template-columns: 1fr; gap:8px; margin-bottom:12px;">
                        <div>
                            <label style="font-size:10px; font-weight:700; color:var(--text-muted); text-transform:uppercase; display:block; margin-bottom:3px;">Nombre y Apellido</label>
                            <input type="text" id="edit-p-nombre-${p.id}" class="input-text" value="${escapeHtml(p.nombre)}" data-orig="${escapeHtml(p.nombre)}" style="min-height:40px; font-size:14px; font-weight:600;">
                        </div>
                        <div style="display:grid; grid-template-columns: 1fr 1fr; gap:8px;">
                            <div>
                                <label style="font-size:10px; font-weight:700; color:var(--text-muted); text-transform:uppercase; display:block; margin-bottom:3px;">Asiento</label>
                                <input type="text" id="edit-p-asiento-${p.id}" class="input-text" value="${escapeHtml(p.asiento || '')}" data-orig="${escapeHtml(p.asiento || '')}" placeholder="Ej: 1, 2, B4..." style="min-height:40px; font-size:14px; font-weight:700;">
                            </div>
                            <div>
                                <label style="font-size:10px; font-weight:700; color:var(--text-muted); text-transform:uppercase; display:block; margin-bottom:3px;">Mesa</label>
                                <input type="text" id="edit-p-mesa-${p.id}" class="input-text" value="${escapeHtml(p.mesa || '')}" data-orig="${escapeHtml(p.mesa || '')}" placeholder="Ej: 1, 2, Principal..." style="min-height:40px; font-size:14px; font-weight:700;">
                            </div>
                        </div>
                        <div>
                            <label style="font-size:10px; font-weight:700; color:var(--text-muted); text-transform:uppercase; display:block; margin-bottom:3px;">Teléfono WhatsApp</label>
                            <input type="tel" id="edit-p-tel-${p.id}" class="input-text" value="${escapeHtml(p.telefono || '')}" data-orig="${escapeHtml(p.telefono || '')}" placeholder="Ej: 11 1234-5678" style="min-height:40px; font-size:14px;">
                        </div>
                        <div>
                            <label style="font-size:10px; font-weight:700; color:var(--text-muted); text-transform:uppercase; display:block; margin-bottom:3px;">Notas / Observación</label>
                            <textarea id="edit-p-notas-${p.id}" class="input-text" rows="2" data-orig="${escapeHtml(p.notas || '')}" placeholder="Anotaciones, grupo, acompañantes..." style="font-size:13px;">${escapeHtml(p.notas || '')}</textarea>
                        </div>
                    </div>

                    <!-- Botonera: Tilde Confirmar Cambios / Cerrar / Eliminar -->
                    <div style="display:flex; align-items:center; justify-content:space-between; gap:8px; flex-wrap:wrap;">
                        <div style="display:flex; align-items:center; gap:8px;">
                            <!-- TILDE PARA CONFIRMAR CAMBIOS -->
                            <button type="button" onclick="handleConfirmPersonaEdits(${p.id})" class="btn-action btn-action-emerald" style="min-height:38px; padding:6px 14px; font-size:13px; font-weight:800; border-radius:10px;" title="Confirmar cambios con tilde">
                                <i class="fas fa-check" style="font-size:14px;"></i> Guardar Cambios
                            </button>
                            <button type="button" onclick="togglePersonaEdit(${p.id})" class="btn-action btn-action-outline" style="min-height:38px; padding:6px 12px; font-size:12px; border-radius:10px;">
                                Cerrar
                            </button>
                        </div>
                        <button type="button" onclick="handleDeletePersona(${p.id}, '${escapeHtml(p.nombre)}')" class="btn-action btn-action-red" style="min-height:38px; padding:6px 12px; font-size:12px; border-radius:10px;" title="Eliminar persona">
                            <i class="fas fa-trash"></i> Eliminar
                        </button>
                    </div>
                </div>
            </div>`;
        }

        const list = document.getElementById('list-personas');
        if (filtered.length === 0) {
            list.innerHTML = `<div style="text-align:center; padding:32px 16px; color:var(--text-muted);"><i class="fas fa-users" style="font-size:32px; opacity:0.3; margin-bottom:8px;"></i><p>No se encontraron personas</p></div>`;
            return;
        }

        if (ordenMesasActivo) {
            // Agrupar en recuadros por Mesa
            const grupos = {};
            filtered.forEach(p => {
                let m = (p.mesa || '').trim();
                if (!m || m === '-') m = 'Sin Mesa';
                else if (!m.toLowerCase().startsWith('mesa')) m = 'Mesa ' + m;
                if (!grupos[m]) grupos[m] = [];
                grupos[m].push(p);
            });

            const keys = Object.keys(grupos).sort((a, b) => {
                if (a === 'Sin Mesa') return 1;
                if (b === 'Sin Mesa') return -1;
                const nA = parseInt(a.replace(/\D/g, ''), 10) || 0;
                const nB = parseInt(b.replace(/\D/g, ''), 10) || 0;
                if (nA !== nB) return nA - nB;
                return a.localeCompare(b);
            });

            list.innerHTML = keys.map(k => {
                const subList = grupos[k];
                return `
                <div class="mesa-group-card">
                    <div class="mesa-group-header">
                        <div class="mesa-group-title">
                            <i class="fas fa-users-rectangle"></i> ${escapeHtml(k)}
                        </div>
                        <span class="mesa-group-count">${subList.length} ${subList.length === 1 ? 'persona' : 'personas'}</span>
                    </div>
                    ${subList.map(p => renderPersonaCardHtml(p)).join('')}
                </div>`;
            }).join('');
        } else {
            // Renderizado normal sin recuadros de mesas
            list.innerHTML = filtered.map(p => renderPersonaCardHtml(p)).join('');
        }

        // Actualizar selector de comprador en Tab Ventas
        const selVenta = document.getElementById('venta-persona-id');
        if (selVenta) {
            const prevVal = selVenta.value;
            selVenta.innerHTML = `<option value="">— Consumidor Final / Barra —</option>` + personas.map(p =>
                `<option value="${p.id}">${escapeHtml(p.nombre)}</option>`
            ).join('');
            selVenta.value = prevVal;
        }
    }

    window.togglePersonaEdit = function(id) {
        const panel = document.getElementById(`persona-edit-panel-${id}`);
        const chevron = document.getElementById(`persona-chevron-${id}`);
        if (!panel) return;
        const isOpen = panel.style.display === 'block';

        if (isOpen) {
            // Al cerrarse sin hacer clic en el tilde, auto-guardar en historial
            checkAndAutoSavePersona(id);
            panel.style.display = 'none';
            if (chevron) chevron.style.transform = 'rotate(0deg)';
        } else {
            panel.style.display = 'block';
            if (chevron) chevron.style.transform = 'rotate(180deg)';
        }
    };

    // Si se cierra o se abandona sin confirmar con el tilde, almacena ambos valores en historial
    function checkAndAutoSavePersona(id) {
        const inpNom = document.getElementById(`edit-p-nombre-${id}`);
        const inpAsi = document.getElementById(`edit-p-asiento-${id}`);
        const inpMes = document.getElementById(`edit-p-mesa-${id}`);
        const inpTel = document.getElementById(`edit-p-tel-${id}`);
        const inpNot = document.getElementById(`edit-p-notas-${id}`);
        if (!inpNom) return;

        const origNom = (inpNom.getAttribute('data-orig') || '').trim();
        const origAsi = (inpAsi ? inpAsi.getAttribute('data-orig') || '' : '').trim();
        const origMes = (inpMes ? inpMes.getAttribute('data-orig') || '' : '').trim();
        const origTel = (inpTel ? inpTel.getAttribute('data-orig') || '' : '').trim();
        const origNot = (inpNot ? inpNot.getAttribute('data-orig') || '' : '').trim();

        const newNom = inpNom.value.trim();
        const newAsi = (inpAsi ? inpAsi.value : '').trim();
        const newMes = (inpMes ? inpMes.value : '').trim();
        const newTel = (inpTel ? inpTel.value : '').trim();
        const newNot = (inpNot ? inpNot.value : '').trim();

        if (newNom !== origNom || newAsi !== origAsi || newMes !== origMes || newTel !== origTel || newNot !== origNot) {
            if (!newNom) return;
            // Registrar como no confirmado (valores en historial)
            api('edit_persona', {
                id,
                nombre: newNom,
                asiento: newAsi,
                mesa: newMes,
                telefono: newTel,
                notas: newNot,
                confirmado: 0
            }).then(() => {
                showToast('Cambios sin confirmar guardados en historial', 'info');
                loadState();
            }).catch(e => console.error(e));
        }
    }

    // Al hacer clic en el tilde: confirma los cambios
    window.handleConfirmPersonaEdits = function(id) {
        const inpNom = document.getElementById(`edit-p-nombre-${id}`);
        const inpAsi = document.getElementById(`edit-p-asiento-${id}`);
        const inpMes = document.getElementById(`edit-p-mesa-${id}`);
        const inpTel = document.getElementById(`edit-p-tel-${id}`);
        const inpNot = document.getElementById(`edit-p-notas-${id}`);
        if (!inpNom) return;

        const newNom = inpNom.value.trim();
        const newAsi = (inpAsi ? inpAsi.value : '').trim();
        const newMes = (inpMes ? inpMes.value : '').trim();
        const newTel = (inpTel ? inpTel.value : '').trim();
        const newNot = (inpNot ? inpNot.value : '').trim();

        if (!newNom) {
            showToast('El nombre no puede estar vacío', 'error');
            inpNom.focus();
            return;
        }

        api('edit_persona', {
            id,
            nombre: newNom,
            asiento: newAsi,
            mesa: newMes,
            telefono: newTel,
            notas: newNot,
            confirmado: 1
        }).then(() => {
            showToast('Cambios confirmados y registrados en historial ✓', 'success');
            inpNom.setAttribute('data-orig', newNom);
            if (inpAsi) inpAsi.setAttribute('data-orig', newAsi);
            if (inpMes) inpMes.setAttribute('data-orig', newMes);
            if (inpTel) inpTel.setAttribute('data-orig', newTel);
            if (inpNot) inpNot.setAttribute('data-orig', newNot);
            const panel = document.getElementById(`persona-edit-panel-${id}`);
            if (panel) panel.style.display = 'none';
            const chevron = document.getElementById(`persona-chevron-${id}`);
            if (chevron) chevron.style.transform = 'rotate(0deg)';
            loadState();
        }).catch(err => showToast(err.message, 'error'));
    };

    // ── HISTORIAL DE CAMBIOS ─────────────────────────────────────────
    function renderHistorial() {
        if (!appState) return;
        const historial = appState.historial || [];
        
        // Actualizar badge en header
        const badge = document.getElementById('historial-badge');
        if (badge) {
            if (historial.length > 0) {
                badge.textContent = historial.length > 99 ? '99+' : historial.length;
                badge.style.display = 'inline-flex';
            } else {
                badge.style.display = 'none';
            }
        }

        const container = document.getElementById('list-historial');
        if (!container) return;

        if (historial.length === 0) {
            container.innerHTML = `
                <div style="text-align:center; padding:36px 16px; color:var(--text-muted);">
                    <i class="fas fa-clock-rotate-left" style="font-size:36px; opacity:0.3; margin-bottom:10px;"></i>
                    <div style="font-weight:700; font-size:14px; margin-bottom:4px;">No hay cambios registrados</div>
                    <div style="font-size:12px;">Cualquier edición o confirmación de invitados quedará registrada aquí con su valor anterior y nuevo.</div>
                </div>
            `;
            return;
        }

        container.innerHTML = historial.map(h => {
            const isConf = parseInt(h.confirmado);
            const fechaStr = formatFechaHora(h.fecha);

            return `
            <div style="background:var(--bg-card); border:1px solid var(--border-color); border-radius:14px; padding:12px 14px; box-shadow:0 1px 3px rgba(0,0,0,0.04);">
                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:6px;">
                    <div style="font-weight:800; font-size:13px; color:var(--text-primary);">
                        ${escapeHtml(h.persona_nombre || 'Invitado')}
                    </div>
                    ${isConf
                        ? `<span style="background:rgba(16, 185, 129, 0.15); color:#059669; font-size:10px; font-weight:800; padding:2px 8px; border-radius:9999px; display:inline-flex; align-items:center; gap:4px;"><i class="fas fa-check"></i> Confirmado (✓)</span>`
                        : `<span style="background:rgba(245, 158, 11, 0.15); color:#d97706; font-size:10px; font-weight:800; padding:2px 8px; border-radius:9999px; display:inline-flex; align-items:center; gap:4px;"><i class="fas fa-clock"></i> Sin confirmar</span>`
                    }
                </div>

                <div style="display:flex; justify-content:space-between; align-items:center; font-size:11px; color:var(--text-muted); margin-bottom:8px;">
                    <span style="font-weight:600;">${escapeHtml(h.detalle || 'Modificación')}</span>
                    <span>${fechaStr}</span>
                </div>

                <div style="display:grid; grid-template-columns: 1fr 1fr; gap:8px;">
                    <div style="background:rgba(239, 68, 68, 0.06); border:1px solid rgba(239, 68, 68, 0.18); border-radius:8px; padding:6px 8px; font-size:11px;">
                        <div style="font-size:9px; font-weight:800; text-transform:uppercase; color:#ef4444; margin-bottom:2px; display:flex; align-items:center; gap:4px;">
                            <i class="fas fa-arrow-rotate-left"></i> Antes
                        </div>
                        <div style="color:var(--text-primary); word-break:break-word; max-height:80px; overflow-y:auto;">
                            ${escapeHtml(h.valor_anterior || '(vacío)')}
                        </div>
                    </div>

                    <div style="background:rgba(16, 185, 129, 0.06); border:1px solid rgba(16, 185, 129, 0.18); border-radius:8px; padding:6px 8px; font-size:11px;">
                        <div style="font-size:9px; font-weight:800; text-transform:uppercase; color:#059669; margin-bottom:2px; display:flex; align-items:center; gap:4px;">
                            <i class="fas fa-arrow-right"></i> Ahora
                        </div>
                        <div style="color:var(--text-primary); word-break:break-word; font-weight:600; max-height:80px; overflow-y:auto;">
                            ${escapeHtml(h.valor_nuevo || '(vacío)')}
                        </div>
                    </div>
                </div>
            </div>
            `;
        }).join('');
    }

    window.openHistorialModal = function() {
        renderHistorial();
        document.getElementById('modal-historial-overlay').classList.add('open');
        document.getElementById('modal-historial-sheet').classList.add('open');
    };

    window.closeHistorialModal = function() {
        document.getElementById('modal-historial-overlay').classList.remove('open');
        document.getElementById('modal-historial-sheet').classList.remove('open');
    };

    // ── GENERACIÓN E IMPRESIÓN PLANILLA A4 POR MESAS ───────────────
    window.imprimirPlanillaA4 = function() {
        if (!appState || !appState.personas) {
            showToast('No hay datos de invitados para imprimir', 'error');
            return;
        }

        const personas = [...appState.personas];
        if (personas.length === 0) {
            showToast('La lista de invitados está vacía', 'info');
            return;
        }

        // Agrupar por mesa
        // Las mesas vacías o '-' se agrupan en 'Sin Mesa Asignada'
        const grupos = {};
        personas.forEach(p => {
            let m = (p.mesa || '').trim();
            if (!m || m === '-') m = 'Sin Mesa Asignada';
            else if (!m.toLowerCase().startsWith('mesa')) m = 'Mesa ' + m;
            if (!grupos[m]) grupos[m] = [];
            grupos[m].push(p);
        });

        // Ordenar las mesas (Mesa 1, Mesa 2... y al final Sin Mesa)
        const mesasOrdenadas = Object.keys(grupos).sort((a, b) => {
            if (a === 'Sin Mesa Asignada') return 1;
            if (b === 'Sin Mesa Asignada') return -1;
            const numA = parseInt(a.replace(/\D/g, '')) || 0;
            const numB = parseInt(b.replace(/\D/g, '')) || 0;
            if (numA !== numB) return numA - numB;
            return a.localeCompare(b);
        });

        const evNombre = appState.evento?.nombre || 'Evento Koux';
        const fechaHoy = new Date().toLocaleDateString('es-AR', { day: '2-digit', month: '2-digit', year: 'numeric' });

        let tablasHtml = '';
        let contadorGlobal = 1;

        mesasOrdenadas.forEach(mesaKey => {
            const listMesa = grupos[mesaKey];
            // Ordenar personas de la mesa por asiento (si tiene) y luego nombre
            listMesa.sort((a, b) => {
                const asA = parseInt((a.asiento || '').replace(/\D/g, '')) || 999;
                const asB = parseInt((b.asiento || '').replace(/\D/g, '')) || 999;
                if (asA !== asB) return asA - asB;
                return (a.nombre || '').localeCompare(b.nombre || '');
            });

            tablasHtml += `
            <div class="mesa-block">
                <div class="mesa-header">
                    <span>${escapeHtml(mesaKey)}</span>
                    <span class="mesa-count">${listMesa.length} ${listMesa.length === 1 ? 'persona' : 'personas'}</span>
                </div>
                <table class="print-table">
                    <thead>
                        <tr>
                            <th style="width:28px; text-align:center;">Nº</th>
                            <th style="width:55px; text-align:center;">Asiento</th>
                            <th>Nombre y Apellido</th>
                            <th style="width:110px; text-align:center;">Teléfono</th>
                            <th style="width:65px; text-align:center;">Presente</th>
                        </tr>
                    </thead>
                    <tbody>
                        ${listMesa.map(p => {
                            const num = contadorGlobal++;
                            const isPresente = parseInt(p.asistio) === 1;
                            return `
                            <tr>
                                <td style="text-align:center; font-weight:700; color:#555;">${num}</td>
                                <td style="text-align:center; font-weight:700;">${escapeHtml(p.asiento || '-')}</td>
                                <td style="font-weight:600; text-transform:capitalize;">${escapeHtml(p.nombre)}</td>
                                <td style="text-align:center; font-size:9px; color:#444;">${escapeHtml(p.telefono || '-')}</td>
                                <td style="text-align:center;">
                                    <div class="check-box ${isPresente ? 'checked' : ''}">
                                        ${isPresente ? '✓' : ''}
                                    </div>
                                </td>
                            </tr>`;
                        }).join('')}
                    </tbody>
                </table>
            </div>`;
        });

        const printWindow = window.open('', '_blank');
        if (!printWindow) {
            showToast('El navegador bloqueó la ventana de impresión. Habilitá pop-ups.', 'error');
            return;
        }

        printWindow.document.write(`
        <!DOCTYPE html>
        <html lang="es">
        <head>
            <meta charset="UTF-8">
            <title>Planilla de Asistencia - ${escapeHtml(evNombre)}</title>
            <style>
                @page {
                    size: A4 portrait;
                    margin: 8mm 10mm 8mm 10mm;
                }
                * {
                    box-sizing: border-box;
                    -webkit-print-color-adjust: exact;
                    print-color-adjust: exact;
                }
                body {
                    font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
                    color: #111;
                    background: #fff;
                    margin: 0;
                    padding: 0;
                    font-size: 10px;
                    line-height: 1.25;
                }
                .page-header {
                    display: flex;
                    justify-content: space-between;
                    align-items: flex-end;
                    border-bottom: 2px solid #111;
                    padding-bottom: 4px;
                    margin-bottom: 8px;
                }
                .page-title {
                    font-size: 15px;
                    font-weight: 600;
                    letter-spacing: -0.3px;
                    text-transform: uppercase;
                }
                .page-meta {
                    font-size: 10px;
                    font-weight: 600;
                    color: #555;
                }
                .mesa-block {
                    margin-bottom: 8px;
                    page-break-inside: avoid;
                }
                .mesa-header {
                    background: #f0f1f4;
                    padding: 3px 8px;
                    font-weight: 600;
                    font-size: 11px;
                    display: flex;
                    justify-content: space-between;
                    border: 1px solid #d1d5db;
                    border-bottom: none;
                    text-transform: uppercase;
                    letter-spacing: 0.3px;
                }
                .mesa-count {
                    font-weight: 600;
                    font-size: 9.5px;
                    color: #4b5563;
                }
                .print-table {
                    width: 100%;
                    border-collapse: collapse;
                    font-size: 10px;
                }
                .print-table th {
                    background: #f9fafb;
                    border: 1px solid #d1d5db;
                    padding: 3px 5px;
                    font-weight: 700;
                    text-transform: uppercase;
                    font-size: 8.5px;
                    letter-spacing: 0.3px;
                    color: #374151;
                }
                .print-table td {
                    border: 1px solid #d1d5db;
                    padding: 3px 6px;
                    height: 19px;
                    vertical-align: middle;
                }
                .check-box {
                    width: 13px;
                    height: 13px;
                    border: 1.5px solid #333;
                    border-radius: 2px;
                    margin: 0 auto;
                    display: flex;
                    align-items: center;
                    justify-content: center;
                    font-size: 10px;
                    font-weight: 600;
                    color: #000;
                }
                .check-box.checked {
                    background: #e5e7eb;
                }
                @media print {
                    body {
                        padding: 0;
                    }
                    .no-print {
                        display: none !important;
                    }
                }
            </style>
        </head>
        <body>
            <div class="page-header">
                <div>
                    <div class="page-title">${escapeHtml(evNombre)} • Planilla de Ingreso</div>
                    <div style="font-size:9px; color:#666;">Control de puerta y asignación de mesas</div>
                </div>
                <div class="page-meta" style="text-align:right;">
                    <div><b>Fecha:</b> ${fechaHoy}</div>
                    <div><b>Total Invitados:</b> ${personas.length}</div>
                </div>
            </div>
            ${tablasHtml}
            <script>
                window.onload = function() {
                    window.focus();
                    window.print();
                };
            <\/script>
        </body>
        </html>
        `);
        printWindow.document.close();
    };

    window.handleTogglePresente = function(id, newAsistio) {
        api('toggle_presente', { id, asistio: newAsistio }).then(res => {
            showToast(res.asistio ? 'Presente registrado' : 'Marcado como ausente', 'success');
            loadState();
        }).catch(err => showToast(err.message, 'error'));
    };

    window.handleTogglePago = function(id, pagar) {
        if (!confirm('¿Deseás anular el cobro de la entrada de esta persona? Se eliminará la venta asociada.')) return;
        api('toggle_asistencia_pago', { persona_id: id, pagar: 0 }).then(() => {
            showToast('Cobro anulado', 'success');
            loadState();
        }).catch(err => showToast(err.message, 'error'));
    };

    window.openCobrarModal = function(id, nombre, monto) {
        modalPersonaId = id;
        modalCobrarMetodo = 'efectivo';
        document.getElementById('modal-cobrar-nombre').textContent = 'Cobrar Entrada: ' + nombre;
        document.getElementById('modal-cobrar-monto').value = formatPesos(monto || appState.evento.precio_entrada_default);
        selectCobrarMetodo('efectivo');

        document.getElementById('modal-cobrar-overlay').classList.add('open');
        document.getElementById('modal-cobrar-sheet').classList.add('open');
    };

    window.closeCobrarModal = function() {
        document.getElementById('modal-cobrar-overlay').classList.remove('open');
        document.getElementById('modal-cobrar-sheet').classList.remove('open');
    };

    window.selectCobrarMetodo = function(m) {
        modalCobrarMetodo = m;
        document.getElementById('btn-cobrar-efvo').classList.toggle('active', m === 'efectivo');
        document.getElementById('btn-cobrar-qr').classList.toggle('active', m === 'qr');
        document.getElementById('btn-cobrar-transf').classList.toggle('active', m === 'transferencia');
        
        const boxQr = document.getElementById('mp-box-cobrar-qr');
        const boxAlias = document.getElementById('mp-box-cobrar-alias');
        if (boxQr) boxQr.style.display = (m === 'qr') ? 'block' : 'none';
        if (boxAlias) boxAlias.style.display = (m === 'transferencia') ? 'block' : 'none';
    };

    window.confirmarCobroModal = function() {
        if (!modalPersonaId) return;
        const monto = parsePesos(document.getElementById('modal-cobrar-monto').value);
        api('toggle_asistencia_pago', {
            persona_id: modalPersonaId,
            pagar: 1,
            monto,
            metodo_pago: modalCobrarMetodo,
        }).then(() => {
            closeCobrarModal();
            showToast('Cobro registrado con éxito', 'success');
            loadState();
        }).catch(err => showToast(err.message, 'error'));
    };

    window.handleDeletePersona = function(id, nombre) {
        if (!confirm(`¿Eliminar a ${nombre} de la lista del evento?`)) return;
        api('delete_persona', { id }).then(() => {
            showToast('Persona eliminada', 'success');
            loadState();
        }).catch(err => showToast(err.message, 'error'));
    };

    // ── TAB 2: GASTOS (Botón Flotante y Modal) ─────────────────────
    let modalGastoMetodo = 'efectivo';

    window.openAddGastoModal = function() {
        document.getElementById('modal-gasto-id').value = '';
        document.getElementById('modal-gasto-title-text').textContent = 'Registrar Gasto del Evento';
        document.getElementById('modal-gasto-btn-text').textContent = 'Guardar Gasto';
        document.getElementById('modal-gasto-concepto').value = '';
        document.getElementById('modal-gasto-monto').value = '';
        document.getElementById('modal-gasto-notas').value = '';
        selectModalGastoMetodo('efectivo');
        document.getElementById('modal-add-gasto-overlay').classList.add('open');
        document.getElementById('modal-add-gasto-sheet').classList.add('open');
        setTimeout(() => {
            const inp = document.getElementById('modal-gasto-concepto');
            if (inp) inp.focus();
        }, 200);
    };

    window.openEditGastoModal = function(id) {
        if (!appState || !appState.gastos) return;
        const g = appState.gastos.find(item => parseInt(item.id) === parseInt(id));
        if (!g) return;

        document.getElementById('modal-gasto-id').value = g.id;
        document.getElementById('modal-gasto-title-text').textContent = 'Editar Gasto';
        document.getElementById('modal-gasto-btn-text').textContent = 'Actualizar Gasto';
        document.getElementById('modal-gasto-concepto').value = g.concepto || '';
        document.getElementById('modal-gasto-monto').value = formatPesos(g.monto || 0);
        document.getElementById('modal-gasto-notas').value = g.notas || '';
        selectModalGastoMetodo(g.metodo_pago === 'transferencia' ? 'transferencia' : 'efectivo');

        document.getElementById('modal-add-gasto-overlay').classList.add('open');
        document.getElementById('modal-add-gasto-sheet').classList.add('open');
        setTimeout(() => {
            const inp = document.getElementById('modal-gasto-concepto');
            if (inp) inp.focus();
        }, 200);
    };

    window.closeAddGastoModal = function() {
        document.getElementById('modal-add-gasto-overlay').classList.remove('open');
        document.getElementById('modal-add-gasto-sheet').classList.remove('open');
    };

    window.selectModalGastoMetodo = function(m) {
        modalGastoMetodo = m;
        const b1 = document.getElementById('modal-pill-gasto-efvo');
        const b2 = document.getElementById('modal-pill-gasto-transf');
        if (b1) b1.classList.toggle('active', m === 'efectivo');
        if (b2) b2.classList.toggle('active', m === 'transferencia');
    };

    window.handleAddGastoModal = function(e) {
        e.preventDefault();
        const gastoId = document.getElementById('modal-gasto-id').value;
        const concepto = document.getElementById('modal-gasto-concepto').value.trim();
        const monto = parsePesos(document.getElementById('modal-gasto-monto').value);
        const notas = document.getElementById('modal-gasto-notas').value.trim();

        if (!concepto || monto < 0) {
            showToast('Ingresá concepto y monto válido', 'error');
            return;
        }

        if (gastoId) {
            api('edit_gasto', {
                id: gastoId,
                concepto,
                monto,
                metodo_pago: modalGastoMetodo,
                notas,
            }).then(() => {
                closeAddGastoModal();
                showToast('Gasto actualizado con éxito', 'success');
                loadState();
            }).catch(err => showToast(err.message, 'error'));
        } else {
            api('add_gasto', {
                evento_id: appState.evento.id,
                concepto,
                monto,
                metodo_pago: modalGastoMetodo,
                notas,
            }).then(() => {
                closeAddGastoModal();
                showToast('Gasto registrado con éxito', 'success');
                loadState();
            }).catch(err => showToast(err.message, 'error'));
        }
    };

    window.selectGastoMetodo = function(m, el) {
        gastoMetodo = m;
        document.querySelectorAll('#form-add-gasto .canal-pill').forEach(b => b.classList.remove('active'));
        el.classList.add('active');
    };

    window.handleAddGasto = function(e) {
        e.preventDefault();
        const concepto = document.getElementById('gasto-concepto').value.trim();
        const monto = parsePesos(document.getElementById('gasto-monto').value);
        const notasInp = document.getElementById('gasto-notas');
        const notas = notasInp ? notasInp.value.trim() : '';

        if (!concepto || monto < 0) {
            showToast('Ingresá un concepto válido', 'error');
            return;
        }

        api('add_gasto', {
            evento_id: appState.evento.id,
            concepto,
            monto,
            metodo_pago: gastoMetodo,
            notas,
        }).then(() => {
            document.getElementById('gasto-concepto').value = '';
            document.getElementById('gasto-monto').value = '';
            if (notasInp) notasInp.value = '';
            showToast('Gasto registrado', 'success');
            loadState();
        }).catch(err => showToast(err.message, 'error'));
    };

    window.handleDeleteGasto = function(id) {
        if (!confirm('¿Eliminar este gasto?')) return;
        api('delete_gasto', { id }).then(() => {
            showToast('Gasto eliminado', 'success');
            loadState();
        }).catch(err => showToast(err.message, 'error'));
    };

    function renderGastos() {
        if (!appState) return;
        const gastos = appState.gastos || [];
        let total = 0;
        gastos.forEach(g => total += parseFloat(g.monto || 0));

        document.getElementById('g-tot-monto').textContent = '$' + formatPesos(total);
        document.getElementById('g-count-text').textContent = gastos.length + ' registro' + (gastos.length === 1 ? '' : 's');

        const list = document.getElementById('list-gastos');
        if (gastos.length === 0) {
            list.innerHTML = `<div style="text-align:center; padding:32px 16px; color:var(--text-muted);"><i class="fas fa-receipt" style="font-size:32px; opacity:0.3; margin-bottom:8px;"></i><p>No hay gastos registrados todavía</p></div>`;
            return;
        }

        list.innerHTML = gastos.map(g => {
            const esInsumo = (g.tipo_clasificacion === 'insumos');
            return `
            <div class="item-row">
                <div class="item-main">
                    <div class="item-name">${escapeHtml(g.concepto)}</div>
                    <div class="item-meta">
                        <span class="badge-tag ${esInsumo ? 'badge-amber' : 'badge-purple'}">${esInsumo ? 'Insumo' : 'Capital'}</span>
                        <span class="badge-tag badge-tag-sub">${escapeHtml(g.metodo_pago)}</span>
                        ${g.notas ? `<span style="color:#d97706; font-size:11px; display:inline-flex; align-items:center; gap:3px;"><i class="fas fa-note-sticky"></i> ${escapeHtml(g.notas)}</span>` : ''}
                        <span>${g.fecha ? g.fecha.split(' ')[1].slice(0,5) : ''} hs</span>
                    </div>
                </div>
                <div class="item-right" style="display:flex; align-items:center; gap:8px;">
                    <span class="item-price text-red-600" style="color:#dc2626; margin-right:4px;">-$${formatPesos(g.monto)}</span>
                    <button type="button" onclick="openEditGastoModal(${g.id})" title="Editar gasto" style="background:rgba(217,119,6,0.12); border:1px solid rgba(217,119,6,0.25); color:#d97706; border-radius:8px; cursor:pointer; width:30px; height:30px; display:inline-flex; align-items:center; justify-content:center; font-size:12px; transition:transform 0.1s ease;"><i class="fas fa-pen"></i></button>
                    <button type="button" onclick="handleDeleteGasto(${g.id})" title="Eliminar gasto" style="background:rgba(239,68,68,0.1); border:1px solid rgba(239,68,68,0.2); color:#ef4444; border-radius:8px; cursor:pointer; width:30px; height:30px; display:inline-flex; align-items:center; justify-content:center; font-size:12px; transition:transform 0.1s ease;"><i class="fas fa-trash"></i></button>
                </div>
            </div>`;
        }).join('');
    }

    // ── TAB 3: VENTAS (Punto de Venta POS con Carrito / Ticket) ──────
    function initQRImages() {
        document.querySelectorAll('.img-qr-mp').forEach(img => {
            img.src = QR_MERCADOPAGO_B64;
        });
    }

    window.copiarAlias = function(alias, btn) {
        navigator.clipboard.writeText(alias).then(() => {
            showToast('Alias copiado al portapapeles', 'success');
            if (btn) {
                const orig = btn.innerHTML;
                btn.innerHTML = '<i class="fas fa-check text-emerald-500"></i> Copiado';
                setTimeout(() => { btn.innerHTML = orig; }, 1800);
            }
        }).catch(() => {
            showToast('Alias: ' + alias, 'info');
        });
    };

    window.toggleQR = function(ctx) {
        const qrCont = document.getElementById(`qr-container-${ctx}`);
        const label = document.getElementById(`label-toggle-qr-${ctx}`);
        if (!qrCont) return;
        const isHidden = qrCont.style.display === 'none' || !qrCont.style.display;
        qrCont.style.display = isHidden ? 'block' : 'none';
        if (label) {
            label.textContent = isHidden ? 'Ocultar QR' : 'Ver QR';
        }
    };

    function renderCatalogo() {
        if (!appState) return;
        const items = appState.items || [];
        const grid = document.getElementById('catalogo-items-grid');
        if (!grid) return;

        grid.innerHTML = items.map(it => {
            const nom = it.nombre.toLowerCase();
            let btnClass = 'vr-add-btn-stock';
            let icon = 'fa-wine-glass';

            if (nom.includes('vermut')) {
                btnClass = 'vr-add-btn-rosea';
                icon = 'fa-martini-glass-citrus';
            } else if (nom.includes('aceite') || nom.includes('oliva')) {
                btnClass = 'vr-add-btn-verde';
                icon = 'fa-bottle-droplet';
            } else if (nom.includes('alfajor')) {
                btnClass = 'vr-add-btn-ambar';
                icon = 'fa-cookie-bite';
            } else if (nom.includes('vino') || nom.includes('malbec') || nom.includes('cabernet')) {
                btnClass = 'vr-add-btn-vino';
                icon = 'fa-wine-bottle';
            }

            return `
            <button type="button" class="vr-add-btn ${btnClass}" onclick="addProductoToTicket(${it.id})" title="Tocar para sumar al ticket" style="min-height:54px; padding:10px 12px; gap:10px;">
                <i class="fas ${icon}" style="font-size:17px; flex-shrink:0;"></i>
                <div style="text-align:left; min-width:0; overflow:hidden; flex:1;">
                    <div style="text-overflow:ellipsis; overflow:hidden; white-space:nowrap; font-weight:800; font-size:13px; line-height:1.2; margin-bottom:2px;">${escapeHtml(it.nombre)}</div>
                    <div style="font-size:13px; font-weight:900; opacity:0.95;">$${formatPesos(it.precio_sugerido)}</div>
                </div>
            </button>
            `;
        }).join('');
    }

    window.addProductoToTicket = function(id) {
        const it = (appState.items || []).find(x => x.id == id);
        if (!it) return;

        const existing = ventaTicket.find(x => x.id == id);
        if (existing) {
            existing.qty++;
        } else {
            ventaTicket.push({
                id: it.id,
                nombre: it.nombre,
                precio: parseFloat(it.precio_sugerido || 0),
                qty: 1
            });
        }
        renderTicket();
        recalcularMontoVenta();
    };

    window.modifyTicketQty = function(id, delta) {
        const item = ventaTicket.find(x => x.id == id);
        if (!item) return;
        item.qty += delta;
        if (item.qty <= 0) {
            ventaTicket = ventaTicket.filter(x => x.id != id);
        }
        renderTicket();
        recalcularMontoVenta();
    };

    window.removeTicketItem = function(id) {
        ventaTicket = ventaTicket.filter(x => x.id != id);
        renderTicket();
        recalcularMontoVenta();
    };

    window.clearTicket = function() {
        ventaTicket = [];
        renderTicket();
        document.getElementById('venta-monto').value = '';
        updateVentaTotalBar();
    };

    function recalcularMontoVenta() {
        const total = ventaTicket.reduce((acc, x) => acc + (x.precio * x.qty), 0);
        document.getElementById('venta-monto').value = total > 0 ? formatPesos(total) : '';
        updateVentaTotalBar();
    }

    function renderTicket() {
        const list = document.getElementById('ticket-items-list');
        const countSpan = document.getElementById('ticket-total-items');
        const btnClear = document.getElementById('btn-clear-ticket');
        if (!list) return;

        const totalItemsCount = ventaTicket.reduce((acc, x) => acc + x.qty, 0);
        if (countSpan) countSpan.textContent = totalItemsCount;
        if (btnClear) btnClear.style.display = ventaTicket.length > 0 ? 'inline-block' : 'none';

        if (ventaTicket.length === 0) {
            list.innerHTML = `
                <div style="text-align:center; padding:14px; color:var(--text-muted); font-size:13px; border:1px dashed var(--border-color); border-radius:10px;">
                    <i class="fas fa-hand-pointer" style="margin-bottom:4px; font-size:16px; opacity:0.6;"></i>
                    <div>Tocá los productos arriba para agregarlos al ticket</div>
                </div>
            `;
            return;
        }

        list.innerHTML = ventaTicket.map(it => `
            <div style="display:flex; justify-content:space-between; align-items:center; background:rgba(0,0,0,0.02); border:1px solid var(--border-color); border-radius:10px; padding:7px 10px; gap:8px;">
                <div style="flex:1; min-width:0;">
                    <div style="font-weight:700; font-size:13px; text-overflow:ellipsis; overflow:hidden; white-space:nowrap; color:var(--text-primary);">
                        ${escapeHtml(it.nombre)}
                    </div>
                    <div style="font-size:11px; color:var(--text-muted);">
                        $${formatPesos(it.precio)} c/u
                    </div>
                </div>
                <div style="display:flex; align-items:center; gap:6px; flex-shrink:0;">
                    <div style="display:flex; align-items:center; background:var(--bg-card); border:1px solid var(--border-color); border-radius:8px; overflow:hidden;">
                        <button type="button" onclick="modifyTicketQty(${it.id}, -1)" style="border:none; background:transparent; width:28px; height:28px; font-weight:800; font-size:14px; cursor:pointer; color:var(--text-primary); display:flex; align-items:center; justify-content:center;">−</button>
                        <span style="font-weight:900; font-size:13px; min-width:20px; text-align:center;">${it.qty}</span>
                        <button type="button" onclick="modifyTicketQty(${it.id}, 1)" style="border:none; background:transparent; width:28px; height:28px; font-weight:800; font-size:14px; cursor:pointer; color:var(--text-primary); display:flex; align-items:center; justify-content:center;">+</button>
                    </div>
                    <div style="font-weight:800; font-size:13px; color:#059669; min-width:55px; text-align:right;">
                        $${formatPesos(it.precio * it.qty)}
                    </div>
                    <button type="button" onclick="removeTicketItem(${it.id})" style="background:transparent; border:none; color:#f87171; cursor:pointer; padding:4px; font-size:12px;" title="Quitar ítem">
                        <i class="fas fa-trash"></i>
                    </button>
                </div>
            </div>
        `).join('');
    }

    document.getElementById('venta-monto').addEventListener('input', () => {
        updateVentaTotalBar();
    });

    function updateVentaTotalBar() {
        const monto = parsePesos(document.getElementById('venta-monto').value);
        const bar = document.getElementById('vr-bar');
        if (bar) {
            if (currentTab === 'ventas' && monto > 0) {
                document.getElementById('vr-bar-amount').textContent = '$' + formatPesos(monto);
                const personaName = document.getElementById('venta-persona-id').selectedOptions[0]?.text || 'Consumidor Final';
                document.getElementById('vr-bar-sub').textContent = 'Cobrar a ' + personaName;
                bar.classList.remove('hidden');
            } else {
                bar.classList.add('hidden');
            }
        }
    }

    window.selectVentaMetodo = function(m, el) {
        ventaMetodo = m;
        document.querySelectorAll('#tab-ventas .canal-pill').forEach(b => b.classList.remove('active'));
        if (el) el.classList.add('active');

        const boxQr = document.getElementById('mp-box-ventas-qr');
        const boxAlias = document.getElementById('mp-box-ventas-alias');
        if (boxQr) boxQr.style.display = (m === 'qr') ? 'block' : 'none';
        if (boxAlias) boxAlias.style.display = (m === 'transferencia') ? 'block' : 'none';
    };

    window.handleRealizarVenta = function() {
        const monto = parsePesos(document.getElementById('venta-monto').value);
        const personaId = document.getElementById('venta-persona-id').value;

        if (monto <= 0) {
            showToast('Elegí productos o ingresá un monto a cobrar', 'error');
            return;
        }

        // Concepto generado automáticamente del ticket
        let concepto = '';
        if (ventaTicket.length > 0) {
            concepto = ventaTicket.map(x => `${x.qty > 1 ? x.qty + 'x ' : ''}${x.nombre}`).join(' + ');
        } else {
            concepto = 'Venta Barra / Varios';
        }

        const totalCantidad = ventaTicket.reduce((acc, x) => acc + x.qty, 0) || 1;
        const mainItemId = (ventaTicket.length === 1) ? ventaTicket[0].id : null;

        api('add_venta', {
            evento_id: appState.evento.id,
            persona_id: personaId,
            item_id: mainItemId,
            concepto,
            cantidad: totalCantidad,
            monto,
            metodo_pago: ventaMetodo,
        }).then(() => {
            showToast('Venta registrada', 'success');
            clearTicket();
            loadState();
        }).catch(err => showToast(err.message, 'error'));
    };

    window.handleDeleteVenta = function(id) {
        if (!confirm('¿Anular esta venta? Si corresponde a una entrada, se desmarcará al asistente.')) return;
        api('delete_venta', { id }).then(() => {
            showToast('Venta anulada', 'success');
            loadState();
        }).catch(err => showToast(err.message, 'error'));
    };

    let ventasSubfilter = 'productos'; // 'productos' (default) o 'entradas'
    let ventasRealizadasExpanded = false;

    window.toggleVentasRealizadas = function() {
        ventasRealizadasExpanded = !ventasRealizadasExpanded;
        const wrap = document.getElementById('wrap-ventas-realizadas-collapsible');
        const icon = document.getElementById('icon-toggle-ventas');
        const label = document.getElementById('label-toggle-ventas');

        if (wrap) wrap.style.display = ventasRealizadasExpanded ? 'block' : 'none';
        if (icon) icon.style.transform = ventasRealizadasExpanded ? 'rotate(180deg)' : 'rotate(0deg)';
        if (label) label.textContent = ventasRealizadasExpanded ? 'Ocultar' : 'Mostrar';
    };

    window.switchVentasSubfilter = function(sub) {
        ventasSubfilter = sub;
        document.getElementById('btn-ventas-subfilter-productos')?.classList.toggle('active', sub === 'productos');
        document.getElementById('btn-ventas-subfilter-entradas')?.classList.toggle('active', sub === 'entradas');
        renderVentas();
    };

    function renderVentas() {
        if (!appState) return;
        const ventas = appState.ventas || [];
        const list = document.getElementById('list-ventas');

        const vProductos = ventas.filter(v => !parseInt(v.es_asistencia));
        const vEntradas  = ventas.filter(v => parseInt(v.es_asistencia));

        const countTot = document.getElementById('count-ventas-totales-badge');
        if (countTot) countTot.textContent = `${ventas.length} ventas`;

        const countProd = document.getElementById('count-ventas-productos');
        if (countProd) countProd.textContent = vProductos.length;
        const countEnt = document.getElementById('count-ventas-entradas');
        if (countEnt) countEnt.textContent = vEntradas.length;

        const displayed = (ventasSubfilter === 'entradas') ? vEntradas : vProductos;

        if (displayed.length === 0) {
            const emptyMsg = (ventasSubfilter === 'entradas')
                ? 'No hay cobros de entradas registrados todavía'
                : 'No hay ventas de productos o barra registradas todavía';
            list.innerHTML = `<div style="text-align:center; padding:28px 16px; color:var(--text-muted);"><i class="fas fa-receipt" style="font-size:28px; opacity:0.3; margin-bottom:8px;"></i><p>${emptyMsg}</p></div>`;
            return;
        }

        list.innerHTML = displayed.map(v => {
            const isAsist = parseInt(v.es_asistencia);
            const montoVal = parseFloat(v.monto || 0);
            const costoVal = isAsist ? 0 : (montoVal * 0.70);
            const benefVal = isAsist ? montoVal : (montoVal * 0.30);

            return `
            <div class="item-row">
                <div class="item-main">
                    <div class="item-name">${escapeHtml(v.concepto)}</div>
                    <div class="item-meta">
                        ${v.persona_nombre ? `<span><i class="fas fa-user text-purple-500"></i> ${escapeHtml(v.persona_nombre)}</span>` : `<span><i class="fas fa-store text-slate-400"></i> Barra</span>`}
                        <span class="badge-tag ${v.metodo_pago === 'efectivo' ? 'badge-green' : 'badge-blue'}">${v.metodo_pago === 'qr' ? 'QR MercadoPago' : escapeHtml(v.metodo_pago)}</span>
                        ${isAsist ? `<span class="badge-tag badge-purple">Entrada</span>` : `<span class="badge-tag" style="background:rgba(124,58,237,0.12); color:#7c3aed; font-weight:700;">Margen $${formatPesos(benefVal)} (30%)</span>`}
                        <span>${v.fecha ? v.fecha.split(' ')[1].slice(0,5) : ''} hs</span>
                    </div>
                </div>
                <div class="item-right" style="display:flex; flex-direction:column; align-items:flex-end; gap:2px;">
                    <div style="display:flex; align-items:center; gap:6px;">
                        <span class="item-price text-emerald-600" style="color:#059669;">+$${formatPesos(v.monto)}</span>
                        <button type="button" onclick="handleDeleteVenta(${v.id})" title="Anular venta" style="background:transparent; border:none; color:#f87171; cursor:pointer; padding:6px;"><i class="fas fa-trash"></i></button>
                    </div>
                    ${!isAsist ? `<span style="font-size:10px; color:var(--text-muted); font-weight:600;">Costo CMV: -$${formatPesos(costoVal)}</span>` : ''}
                </div>
            </div>`;
        }).join('');
    }

    // Modal Nuevo / Editar Ítem
    window.openNuevoItemModal = function() {
        document.getElementById('edit-item-id').value = '';
        document.getElementById('modal-item-title').textContent = 'Nuevo Producto / Ítem';
        document.getElementById('modal-item-sub').textContent = 'Agregalo para poder venderlo con un clic';
        document.getElementById('wrap-select-edit-item').style.display = 'none';
        document.getElementById('btn-eliminar-item').style.display = 'none';
        document.getElementById('label-guardar-item').textContent = 'Guardar Ítem';
        document.getElementById('nuevo-item-nombre').value = '';
        document.getElementById('nuevo-item-precio').value = '';
        document.getElementById('modal-item-overlay').classList.add('open');
        document.getElementById('modal-item-sheet').classList.add('open');
    };

    window.openEditarItemModal = function() {
        if (!appState || !appState.items || appState.items.length === 0) {
            showToast('No hay productos en el catálogo para editar', 'info');
            return;
        }
        document.getElementById('modal-item-title').textContent = 'Editar Producto del Catálogo';
        document.getElementById('modal-item-sub').textContent = 'Modificá el nombre, precio o desactivá el producto';
        document.getElementById('wrap-select-edit-item').style.display = 'block';
        document.getElementById('btn-eliminar-item').style.display = 'block';
        document.getElementById('label-guardar-item').textContent = 'Actualizar Cambios';

        const sel = document.getElementById('select-item-to-edit');
        sel.innerHTML = appState.items.map(it => `<option value="${it.id}">${escapeHtml(it.nombre)} — $${formatPesos(it.precio_sugerido)}</option>`).join('');

        onSelectEditItemChange();

        document.getElementById('modal-item-overlay').classList.add('open');
        document.getElementById('modal-item-sheet').classList.add('open');
    };

    window.onSelectEditItemChange = function() {
        const sel = document.getElementById('select-item-to-edit');
        const itemId = sel.value;
        const it = (appState.items || []).find(x => String(x.id) === String(itemId));
        if (it) {
            document.getElementById('edit-item-id').value = it.id;
            document.getElementById('nuevo-item-nombre').value = it.nombre;
            document.getElementById('nuevo-item-precio').value = formatPesos(it.precio_sugerido);
        }
    };

    window.closeNuevoItemModal = function() {
        document.getElementById('modal-item-overlay').classList.remove('open');
        document.getElementById('modal-item-sheet').classList.remove('open');
    };

    window.guardarItemCatalogo = function() {
        const id = document.getElementById('edit-item-id').value;
        const nombre = document.getElementById('nuevo-item-nombre').value.trim();
        const precio = parsePesos(document.getElementById('nuevo-item-precio').value);
        if (!nombre || precio <= 0) {
            showToast('Ingresá nombre y precio válido', 'error');
            return;
        }
        api('save_item', {
            id: id || 0,
            evento_id: appState.evento.id,
            nombre,
            precio_sugerido: precio,
        }).then(() => {
            closeNuevoItemModal();
            showToast(id ? 'Producto actualizado' : 'Ítem creado', 'success');
            loadState();
        }).catch(err => showToast(err.message, 'error'));
    };

    window.guardarNuevoItem = window.guardarItemCatalogo;

    window.eliminarItemCatalogo = function() {
        const id = document.getElementById('edit-item-id').value;
        const nombre = document.getElementById('nuevo-item-nombre').value;
        if (!id) return;
        if (!confirm(`¿Desactivar "${nombre}" del catálogo de ventas?`)) return;
        api('delete_item', { id }).then(() => {
            closeNuevoItemModal();
            showToast('Producto desactivado del catálogo', 'success');
            loadState();
        }).catch(err => showToast(err.message, 'error'));
    };

    // ── TAB 4: BALANCE ──────────────────────────────────────────────
    function renderBalance() {
        if (!appState || !appState.balance) return;
        const b = appState.balance;

        document.getElementById('b-tot-ingresos').textContent = '$' + formatPesos(b.total_ingresos);
        
        // Gastos integrales: Operativos + 70% CMV de ítems
        const totalGastosConItems = b.total_gastos_con_items !== undefined ? b.total_gastos_con_items : (b.total_gastos + (b.total_costo_items || 0));
        document.getElementById('b-tot-gastos').textContent = '$' + formatPesos(totalGastosConItems);
        
        const subGastos = document.getElementById('b-sub-gastos');
        if (subGastos) {
            subGastos.textContent = `Operativos: $${formatPesos(b.total_gastos)} • CMV Ítems (70%): $${formatPesos(b.total_costo_items || 0)}`;
        }

        const netoEl = document.getElementById('b-balance-neto');
        netoEl.textContent = (b.balance_neto >= 0 ? '+' : '') + '$' + formatPesos(b.balance_neto);
        netoEl.style.color = b.balance_neto >= 0 ? '#059669' : '#dc2626';

        const subNeto = document.getElementById('b-sub-neto');
        if (subNeto) {
            subNeto.textContent = `Neto real (con 30% margen de productos)`;
        }

        document.getElementById('b-ticket-prom').textContent = '$' + formatPesos(b.ticket_promedio);

        document.getElementById('b-ing-entradas').textContent = '$' + formatPesos(b.total_entradas);
        document.getElementById('b-ing-extras').textContent = '$' + formatPesos(b.total_ventas_extra);

        // Costes de productos vendidos (debajo de ventas de barra)
        const itemsCosto = document.getElementById('b-items-costo');
        if (itemsCosto) itemsCosto.textContent = '-$' + formatPesos(b.total_costo_items || 0);
        const itemsBenef = document.getElementById('b-items-beneficio');
        if (itemsBenef) itemsBenef.textContent = '+$' + formatPesos(b.total_beneficio_items || 0);

        // Desglose de Gastos: Insumos vs Capital
        const badgeGastosOp = document.getElementById('b-badge-gastos-op');
        if (badgeGastosOp) badgeGastosOp.textContent = 'Total: $' + formatPesos(b.total_gastos);
        const gInsumos = document.getElementById('b-gastos-insumos');
        if (gInsumos) gInsumos.textContent = '$' + formatPesos(b.total_gastos_insumos || 0);
        const gCapital = document.getElementById('b-gastos-capital');
        if (gCapital) gCapital.textContent = '$' + formatPesos(b.total_gastos_capital || 0);
    }

    window.copyWhatsappSummary = function() {
        if (!appState || !appState.balance) return;
        const ev = appState.evento;
        const b = appState.balance;

        const totalGastosConItems = b.total_gastos_con_items !== undefined ? b.total_gastos_con_items : (b.total_gastos + (b.total_costo_items || 0));

        const text = `*BALANCE EN VIVO — ${ev.nombre.toUpperCase()}*\n` +
            `Fecha: ${ev.fecha || 'Hoy'}\n\n` +
            `*Asistencia:* ${b.total_asistentes} presentes / ${b.total_pagados} cobrados / ${b.total_anotados} anotados\n\n` +
            `*Ingresos Totales:* $${formatPesos(b.total_ingresos)}\n` +
            `   • Entradas: $${formatPesos(b.total_entradas)}\n` +
            `   • Ventas de Barra / Ítems: $${formatPesos(b.total_ventas_extra)}\n` +
            `     - Costes Productos (70% CMV): -$${formatPesos(b.total_costo_items || 0)}\n` +
            `     - Margen Neto Barra (30%): +$${formatPesos(b.total_beneficio_items || 0)}\n\n` +
            `*Gastos Operativos:* $${formatPesos(b.total_gastos)}\n` +
            `   • Costes de Insumos: $${formatPesos(b.total_gastos_insumos || 0)}\n` +
            `   • Costes de Capital: $${formatPesos(b.total_gastos_capital || 0)}\n\n` +
            `*Gastos Totales (Op + CMV Barra):* $${formatPesos(totalGastosConItems)}\n\n` +
            `*BENEFICIO NETO FINAL:* $${formatPesos(b.balance_neto)}\n\n` +
            `_Generado automáticamente desde koux.com.ar/eventos_`;

        navigator.clipboard.writeText(text).then(() => {
            showToast('Resumen copiado para WhatsApp', 'success');
        }).catch(() => {
            showToast('No se pudo copiar automáticamente', 'error');
        });
    };

    // ── MODAL: EVENTOS & CONFIGURACIÓN ──────────────────────────────
    let eventoEnEdicionId = null;

    window.openEventosModal = function() {
        if (!appState || !appState.evento) return;
        eventoEnEdicionId = appState.evento.id;
        cargarDatosFormEvento(appState.evento, true);
        renderEventosConfigModal();

        document.getElementById('modal-evento-overlay').classList.add('open');
        document.getElementById('modal-evento-sheet').classList.add('open');
    };

    window.closeEventosModal = function() {
        document.getElementById('modal-evento-overlay').classList.remove('open');
        document.getElementById('modal-evento-sheet').classList.remove('open');
    };

    function cargarDatosFormEvento(ev, esActivo) {
        eventoEnEdicionId = ev.id;
        document.getElementById('cfg-evento-id').value = ev.id;
        document.getElementById('cfg-evento-nombre').value = ev.nombre || '';
        document.getElementById('cfg-evento-precio').value = formatPesos(ev.precio_entrada_default || 0);

        const formTitle = document.getElementById('cfg-form-title');
        const badge = document.getElementById('cfg-evento-badge');
        const btnCancel = document.getElementById('btn-cancelar-edicion-otro-evento');
        const btnSave = document.getElementById('btn-label-guardar-evento');

        if (esActivo) {
            if (formTitle) formTitle.textContent = 'Editar Evento Activo';
            if (badge) {
                badge.textContent = 'ACTIVO';
                badge.className = 'badge-tag badge-purple';
            }
            if (btnCancel) btnCancel.style.display = 'none';
            if (btnSave) btnSave.textContent = 'Guardar Cambios';
        } else {
            if (formTitle) formTitle.textContent = `Editar Evento #${ev.id}`;
            if (badge) {
                badge.textContent = 'INACTIVO';
                badge.className = 'badge-tag';
                badge.style.background = 'rgba(100,116,139,0.15)';
                badge.style.color = 'var(--text-muted)';
            }
            if (btnCancel) btnCancel.style.display = 'inline-flex';
            if (btnSave) btnSave.textContent = `Guardar Cambios Evento #${ev.id}`;
        }
    }

    window.seleccionarEventoParaEditar = function(id, e) {
        if (e) e.stopPropagation();
        if (!appState || !appState.eventos_list) return;
        const ev = appState.eventos_list.find(x => parseInt(x.id) === parseInt(id));
        if (!ev) return;
        const esActivo = (ev.id == appState.evento.id);
        cargarDatosFormEvento(ev, esActivo);
        renderEventosConfigModal();
        const inp = document.getElementById('cfg-evento-nombre');
        if (inp) {
            inp.focus();
            inp.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }
    };

    window.cancelarEdicionOtroEvento = function() {
        if (!appState || !appState.evento) return;
        cargarDatosFormEvento(appState.evento, true);
        renderEventosConfigModal();
    };

    function renderEventosConfigModal() {
        if (!appState) return;
        const list = document.getElementById('cfg-eventos-lista');
        const evs = appState.eventos_list || [];
        
        list.innerHTML = evs.map(e => {
            const esActivo = (e.id == appState.evento.id);
            const enEdicion = (e.id == eventoEnEdicionId);
            const precioEntrada = parseFloat(e.precio_entrada_default || 0);

            return `
            <div style="display:flex; align-items:center; gap:6px; background:var(--bg-card); border:1px solid ${enEdicion ? '#7c3aed' : 'var(--border-color)'}; border-radius:12px; padding:8px 10px; transition:border-color 0.15s ease;">
                <div style="flex:1; cursor:pointer;" onclick="setActiveEvento(${e.id})">
                    <div style="display:flex; align-items:center; gap:6px;">
                        <span style="font-weight:700; font-size:13px; color:${esActivo ? '#7c3aed' : 'var(--text-primary)'};">
                            <i class="fas fa-wine-glass" style="opacity:0.75; font-size:12px;"></i> ${escapeHtml(e.nombre)}
                        </span>
                        ${esActivo ? '<span class="badge-tag badge-purple" style="font-size:9px; padding:1px 6px;">ACTIVO</span>' : ''}
                        ${enEdicion && !esActivo ? '<span class="badge-tag" style="font-size:9px; padding:1px 6px; background:#fef3c7; color:#d97706;">EN EDICIÓN</span>' : ''}
                    </div>
                    <div style="font-size:11px; color:var(--text-muted); margin-top:2px; display:flex; align-items:center; gap:8px;">
                        <span>Entrada: <b style="color:#059669;">$${formatPesos(precioEntrada)}</b></span>
                        ${e.fecha ? `<span>• ${escapeHtml(e.fecha)}</span>` : ''}
                    </div>
                </div>
                <div style="display:flex; align-items:center; gap:4px;">
                    <button type="button" 
                            onclick="seleccionarEventoParaEditar(${e.id}, event)" 
                            title="Editar nombre y precio de este evento"
                            style="min-height:32px; padding:0 10px; font-size:11px; font-weight:700; border-radius:8px; border:1px solid ${enEdicion ? '#7c3aed' : 'rgba(124,58,237,0.3)'}; background:${enEdicion ? '#7c3aed' : 'rgba(124,58,237,0.08)'}; color:${enEdicion ? '#fff' : '#7c3aed'}; cursor:pointer; display:inline-flex; align-items:center; gap:4px;">
                        <i class="fas fa-pen"></i> <span>Editar</span>
                    </button>
                    ${!esActivo ? `
                    <button type="button" 
                            onclick="setActiveEvento(${e.id})" 
                            title="Activar evento"
                            style="min-height:32px; padding:0 10px; font-size:11px; font-weight:700; border-radius:8px; border:1px solid var(--border-color); background:transparent; color:var(--text-primary); cursor:pointer;">
                        Activar
                    </button>` : ''}
                </div>
            </div>`;
        }).join('');
    }

    window.guardarAjustesEvento = function() {
        const targetId = document.getElementById('cfg-evento-id').value || (appState && appState.evento ? appState.evento.id : null);
        const nombre = document.getElementById('cfg-evento-nombre').value.trim();
        const precio = parsePesos(document.getElementById('cfg-evento-precio').value);
        if (!targetId || !nombre) {
            showToast('Ingresá un nombre de evento válido', 'error');
            return;
        }

        api('update_evento', {
            id: targetId,
            nombre,
            precio_entrada_default: precio,
        }).then(() => {
            closeEventosModal();
            showToast('Evento y precio actualizados con éxito', 'success');
            loadState();
        }).catch(err => showToast(err.message, 'error'));
    };

    window.setActiveEvento = function(id) {
        api('set_active_evento', { evento_id: id }).then(() => {
            closeEventosModal();
            showToast('Evento seleccionado y cargado', 'success');
            loadState();
        }).catch(err => showToast(err.message, 'error'));
    };

    window.mostrarCrearNuevoEvento = function() {
        const nombre = prompt('Ingresá el nombre del nuevo evento:');
        if (!nombre) return;
        const precio = prompt('Precio base de entrada ($):', '15000');
        api('create_evento', {
            nombre,
            precio_entrada_default: parsePesos(precio),
        }).then(() => {
            closeEventosModal();
            showToast('Nuevo evento creado y activado', 'success');
            loadState();
        }).catch(err => showToast(err.message, 'error'));
    };

    // ── TEMA CLARO / OSCURO ─────────────────────────────────────────
    function initTheme() {
        const saved = localStorage.getItem('koux_eventos_theme') || 'light';
        document.documentElement.classList.toggle('dark', saved === 'dark');
        updateThemeIcon();
    }
    window.toggleTheme = function() {
        const isDark = document.documentElement.classList.toggle('dark');
        localStorage.setItem('koux_eventos_theme', isDark ? 'dark' : 'light');
        updateThemeIcon();
    };
    function updateThemeIcon() {
        const isDark = document.documentElement.classList.contains('dark');
        const icon = document.querySelector('#btn-theme i');
        if (icon) {
            icon.className = isDark ? 'fas fa-sun text-amber-400' : 'fas fa-moon';
        }
    }

    // ── TOAST HELPER ────────────────────────────────────────────────
    function showToast(msg, type = 'info') {
        const box = document.getElementById('toast-box');
        const t = document.createElement('div');
        t.className = 'toast ' + type;
        t.textContent = msg;
        box.appendChild(t);
        setTimeout(() => t.remove(), 2600);
    }

    function escapeHtml(str) {
        if (!str) return '';
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

})();
</script>
</body>
</html>
