<?php
/**
 * Template: Koux Uruguay Admin — Snapshot Timeline & Rollback
 *
 * Desktop-oriented admin interface for viewing snapshot history,
 * comparing changes, and performing rollbacks.
 * Uses the same PIN (2003) and cookie as /uruguay/.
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
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex,nofollow">
<title>Koux Uruguay Admin</title>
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
    --purple: #8b5cf6;
    --radius: 10px;
}
html, body { height: 100%; }
body {
    background: var(--bg);
    color: var(--text);
    font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif;
    font-size: 14px;
    line-height: 1.5;
    -webkit-font-smoothing: antialiased;
    max-width: 960px;
    margin: 0 auto;
    padding: 0 16px;
}

/* ─── PIN GATE ─── */
#pin-gate {
    position: fixed; inset: 0; z-index: 1000;
    background: var(--bg);
    display: flex; flex-direction: column;
    align-items: center; justify-content: center;
    padding: 24px;
    transition: opacity 0.3s ease, transform 0.3s ease;
}
#pin-gate.hidden { opacity: 0; pointer-events: none; transform: scale(1.05); }
#pin-gate .logo { font-size: 48px; margin-bottom: 4px; }
#pin-gate h2 { font-size: 24px; font-weight: 700; margin-bottom: 4px; }
#pin-gate .sub { color: var(--muted); font-size: 14px; margin-bottom: 32px; }
.pin-display {
    font-size: 32px; font-weight: 700; letter-spacing: 16px;
    text-align: center; min-height: 48px; margin-bottom: 24px;
    color: var(--text); font-variant-numeric: tabular-nums;
}
.pin-display .dot {
    display: inline-block; width: 16px; height: 16px;
    border-radius: 50%; margin: 0 6px; vertical-align: middle;
    transition: background 0.15s ease, transform 0.15s ease;
}
.pin-display .dot.filled { background: var(--green); transform: scale(1.2); }
.pin-display .dot.empty { background: var(--border); }
.pin-error { font-size: 13px; color: var(--red); min-height: 20px; margin-bottom: 16px; text-align: center; }
.pin-keypad {
    display: grid; grid-template-columns: repeat(3, 1fr);
    gap: 12px; max-width: 280px; width: 100%;
}
.pin-keypad button {
    height: 64px; border: none; border-radius: var(--radius);
    font-size: 24px; font-weight: 600;
    background: var(--card); color: var(--text);
    cursor: pointer; touch-action: manipulation;
    transition: background 0.15s ease, transform 0.1s ease;
}
.pin-keypad button:active { background: var(--card-hover); transform: scale(0.95); }
.pin-keypad .key-clear { font-size: 18px; color: var(--muted); }
.pin-keypad .key-empty { background: transparent; pointer-events: none; }

/* ─── HEADER ─── */
.app-header {
    padding: 20px 0 16px;
    border-bottom: 1px solid var(--border);
    display: flex; align-items: center; justify-content: space-between;
    flex-wrap: wrap; gap: 12px;
}
.app-header h1 { font-size: 22px; font-weight: 700; }
.app-header .stats {
    display: flex; gap: 16px; font-size: 13px; color: var(--muted);
}
.app-header .stats strong { color: var(--text); }

/* ─── SNAPSHOT LIST ─── */
#snapshot-list { padding: 16px 0; }
.snap-card {
    background: var(--card);
    border: 1px solid var(--border);
    border-radius: var(--radius);
    padding: 16px 20px;
    margin-bottom: 10px;
    transition: border-color 0.15s ease;
    animation: fadeIn 0.2s ease both;
}
.snap-card:hover { border-color: #444; }
.snap-card .snap-header {
    display: flex; align-items: flex-start;
    justify-content: space-between; gap: 12px;
    flex-wrap: wrap;
}
.snap-card .snap-left { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; }
.snap-card .snap-badge {
    font-size: 10px; font-weight: 700; text-transform: uppercase;
    padding: 3px 10px; border-radius: 4px; letter-spacing: 0.4px;
    white-space: nowrap;
}
.snap-badge.action-save_modelo { background: rgba(16,185,129,0.15); color: var(--green); }
.snap-badge.action-vender { background: rgba(239,68,68,0.15); color: var(--red); }
.snap-badge.action-cambiar { background: rgba(245,158,11,0.15); color: var(--orange); }
.snap-badge.action-delete_modelo { background: rgba(136,136,136,0.15); color: var(--muted); }
.snap-badge.action-update_notas { background: rgba(59,130,246,0.15); color: var(--blue); }
.snap-badge.action-marcar_franqueado { background: rgba(168,85,247,0.15); color: #c084fc; }
.snap-badge.action-cancelar_franqueado { background: rgba(148,163,184,0.15); color: #94a3b8; }
.snap-badge.action-pre_rollback { background: rgba(139,92,246,0.15); color: var(--purple); }
.snap-badge.action-rollback_to_snapshot,
.snap-badge.action-rollback { background: rgba(139,92,246,0.15); color: var(--purple); }

.snap-card .snap-time {
    font-size: 13px; color: var(--muted);
    font-variant-numeric: tabular-nums;
}
.snap-card .snap-modelo {
    font-size: 13px; color: var(--muted);
    margin-top: 4px;
}
.snap-card .snap-modelo strong { color: var(--text); }
.snap-card .snap-info {
    display: flex; align-items: center; gap: 16px;
    font-size: 12px; color: var(--muted);
    margin-top: 8px;
}
.snap-card .snap-actions {
    display: flex; gap: 8px; align-items: center;
}
.snap-card .snap-actions button {
    min-height: 36px;
    border: none; border-radius: 6px;
    font-size: 13px; font-weight: 600;
    padding: 6px 16px;
    cursor: pointer; touch-action: manipulation;
    transition: transform 0.1s ease, opacity 0.15s ease;
}
.snap-card .snap-actions button:active { transform: scale(0.95); }
.snap-card .btn-detail {
    background: var(--card-hover); color: var(--text);
}
.snap-card .btn-rollback {
    background: var(--purple); color: #fff;
}
.snap-card .btn-rollback:disabled { opacity: 0.3; cursor: not-allowed; }

/* ─── DETAIL PANEL ─── */
.detail-panel {
    margin-top: 12px;
    padding: 14px;
    background: rgba(255,255,255,0.03);
    border-radius: 8px;
    border: 1px solid var(--border);
    display: none;
    max-height: 400px;
    overflow-y: auto;
}
.detail-panel.open { display: block; }
.detail-panel h4 {
    font-size: 13px; font-weight: 600; color: var(--muted);
    margin-bottom: 8px; text-transform: uppercase; letter-spacing: 0.3px;
}
.detail-table {
    width: 100%; border-collapse: collapse;
    font-size: 12px; font-variant-numeric: tabular-nums;
}
.detail-table th {
    text-align: left; padding: 4px 8px;
    color: var(--muted); font-weight: 600;
    border-bottom: 1px solid var(--border);
    position: sticky; top: 0;
    background: var(--card);
}
.detail-table td {
    padding: 3px 8px;
    border-bottom: 1px solid rgba(45,45,45,0.5);
}
.detail-table .diff-added { color: var(--green); }
.detail-table .diff-removed { color: var(--red); }
.detail-table .diff-changed { color: var(--orange); }

/* ─── LOAD MORE ─── */
.load-more {
    display: block; width: 100%;
    padding: 14px; margin-top: 8px;
    border: 1px dashed var(--border); border-radius: var(--radius);
    background: transparent; color: var(--muted);
    font-size: 14px; cursor: pointer; text-align: center;
    transition: background 0.15s ease;
}
.load-more:active { background: var(--card); }
.load-more:disabled { opacity: 0.3; cursor: not-allowed; }

/* ─── EMPTY STATE ─── */
.empty-state {
    text-align: center; padding: 64px 24px; color: var(--muted);
}
.empty-state .icon { font-size: 48px; margin-bottom: 12px; }

/* ─── MODAL ─── */
.modal-overlay {
    position: fixed; inset: 0; z-index: 500;
    background: rgba(0,0,0,0.7);
    display: flex; align-items: center; justify-content: center;
    padding: 24px;
    opacity: 0; pointer-events: none;
    transition: opacity 0.2s ease;
}
.modal-overlay.open { opacity: 1; pointer-events: auto; }
.modal-box {
    background: var(--card);
    border: 1px solid var(--border);
    border-radius: 14px;
    padding: 28px;
    max-width: 520px; width: 100%;
    transform: scale(0.95);
    transition: transform 0.2s ease;
}
.modal-overlay.open .modal-box { transform: scale(1); }
.modal-box h3 { font-size: 18px; font-weight: 700; margin-bottom: 12px; }
.modal-box p { font-size: 14px; color: var(--muted); margin-bottom: 8px; line-height: 1.6; }
.modal-box .modal-warning {
    background: rgba(239,68,68,0.1);
    border: 1px solid rgba(239,68,68,0.2);
    border-radius: 8px;
    padding: 12px 16px;
    margin: 16px 0;
    font-size: 13px;
    color: var(--red);
}
.modal-box .modal-actions {
    display: flex; gap: 10px; justify-content: flex-end; margin-top: 20px;
}
.modal-box .modal-actions button {
    min-height: 42px;
    border: none; border-radius: 8px;
    font-size: 14px; font-weight: 600;
    padding: 8px 24px;
    cursor: pointer;
    transition: transform 0.1s ease, opacity 0.15s ease;
}
.modal-box .modal-actions button:active { transform: scale(0.97); }
.modal-box .btn-cancel { background: var(--card-hover); color: var(--muted); }
.modal-box .btn-confirm { background: var(--purple); color: #fff; }
.modal-box .btn-confirm:hover { opacity: 0.9; }

/* ─── TOAST ─── */
#toast-container {
    position: fixed; top: 16px; left: 16px; right: 16px;
    max-width: 448px; margin: 0 auto;
    z-index: 999; display: flex; flex-direction: column; gap: 8px;
    pointer-events: none;
}
.toast {
    padding: 12px 16px; border-radius: 10px;
    font-size: 14px; font-weight: 500;
    animation: toastIn 0.3s ease both;
    pointer-events: auto; box-shadow: 0 4px 12px rgba(0,0,0,0.3);
}
.toast.success { background: var(--green); color: #000; }
.toast.error { background: var(--red); color: #fff; }
.toast.info { background: var(--blue); color: #fff; }
.toast.removing { animation: toastOut 0.25s ease both; }

/* ─── SCROLLBAR ─── */
::-webkit-scrollbar { width: 6px; }
::-webkit-scrollbar-track { background: transparent; }
::-webkit-scrollbar-thumb { background: var(--border); border-radius: 3px; }

/* ─── ANIMATIONS ─── */
@keyframes fadeIn { from { opacity: 0; transform: translateY(8px); } to { opacity: 1; transform: translateY(0); } }
@keyframes toastIn { from { opacity: 0; transform: translateY(-20px); } to { opacity: 1; transform: translateY(0); } }
@keyframes toastOut { from { opacity: 1; transform: translateY(0); } to { opacity: 0; transform: translateY(-20px); } }
@keyframes shake {
    0%, 100% { transform: translateX(0); }
    20% { transform: translateX(-12px); }
    40% { transform: translateX(12px); }
    60% { transform: translateX(-8px); }
    80% { transform: translateX(8px); }
}
.shake { animation: shake 0.4s ease; }

/* ─── RESPONSIVE ─── */
@media (max-width: 600px) {
    body { padding: 0 10px; }
    .app-header h1 { font-size: 18px; }
    .snap-card { padding: 12px 14px; }
    .snap-card .snap-header { flex-direction: column; }
    .snap-card .snap-actions { width: 100%; }
    .snap-card .snap-actions button { flex: 1; }
}
</style>
</head>
<body>

<!-- ═══ PIN GATE ═══ -->
<div id="pin-gate">
    <div class="logo">🧥</div>
    <h2>Uruguay Admin</h2>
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
    <h1>🧥 Uruguay — Timeline de Cambios</h1>
    <div class="stats">
        <span>📸 <strong id="stats-snapshots">0</strong> snapshots</span>
        <span><a href="<?php echo esc_url(home_url('/uruguay/')); ?>" style="color:var(--green);text-decoration:none;" target="_blank">↗ Volver a Uruguay</a></span>
    </div>
</div>

<!-- ═══ SNAPSHOT LIST ═══ -->
<div id="snapshot-list"></div>
<button class="load-more" id="load-more" style="display:none;">Cargar más...</button>

<!-- ═══ EMPTY STATE (hidden by default) ═══ -->
<div class="empty-state" id="empty-state" style="display:none;">
    <div class="icon">📸</div>
    <p>No hay snapshots todavía</p>
    <p style="font-size:13px;margin-top:4px;color:var(--muted);">
        Los snapshots se crean automáticamente cuando hacés cambios en <a href="<?php echo esc_url(home_url('/uruguay/')); ?>" style="color:var(--green);">/uruguay/</a>.
    </p>
</div>

<!-- ═══ ROLLBACK MODAL ═══ -->
<div class="modal-overlay" id="modal-rollback">
    <div class="modal-box">
        <h3>⏪ Confirmar Rollback</h3>
        <p>Esto restaurará modelos y movimientos al estado del snapshot seleccionado.</p>
        <div id="modal-rollback-info">
            <p><strong id="modal-snap-time"></strong></p>
            <p><span id="modal-snap-action"></span></p>
        </div>
        <div class="modal-warning">
            ⚠️ Se creará un snapshot del estado actual antes de restaurar.
            Se registrará un movimiento de tipo <strong>ROLLBACK</strong> en el historial.
        </div>
        <div class="modal-actions">
            <button class="btn-cancel" id="modal-cancel">Cancelar</button>
            <button class="btn-confirm" id="modal-confirm">⏪ Confirmar Rollback</button>
        </div>
    </div>
</div>

<!-- ═══ TOAST ═══ -->
<div id="toast-container"></div>

<?php wp_footer(); ?>
<script>
(function() {
    'use strict';

    const AJAX_URL = '<?php echo esc_js($ajax_url); ?>';
    const NONCE = '<?php echo esc_js($nonce); ?>';
    const PIN = '<?php echo esc_js(Koux_Uruguay::PIN); ?>';

    let pinInput = '';
    let snapshotsPage = 1;
    let hasMore = true;
    let isLoading = false;

    const $ = (s) => document.querySelector(s);
    const $$ = (s) => document.querySelectorAll(s);

    // ─── PIN Gate ───
    function checkPin() {
        api('get_snapshots', {}, 'GET').then(r => {
            hidePinGate();
            loadSnapshots(true);
        }).catch(() => {
            showPinGate();
        });
    }

    function showPinGate() { $('#pin-gate').classList.remove('hidden'); }
    function hidePinGate() { $('#pin-gate').classList.add('hidden'); }

    function updatePinDisplay() {
        const dots = $$('#pin-display .dot');
        for (let i = 0; i < 4; i++) {
            dots[i].className = i < pinInput.length ? 'dot filled' : 'dot empty';
        }
    }

    function handlePinKey(key) {
        if (key === 'clear') {
            pinInput = pinInput.slice(0, -1);
            $('#pin-error').textContent = '';
            updatePinDisplay();
            return;
        }
        if (pinInput.length >= 4) return;
        pinInput += key;
        updatePinDisplay();
        if (pinInput.length === 4) {
            if (pinInput === PIN) {
                api('check_pin', {pin: PIN}).then(r => {
                    if (r.success) {
                        hidePinGate();
                        loadSnapshots(true);
                    } else {
                        pinError();
                    }
                }).catch(() => pinError());
            } else {
                pinError();
            }
        }
    }

    function pinError() {
        $('#pin-error').textContent = 'PIN incorrecto';
        pinInput = '';
        updatePinDisplay();
        $('#pin-gate').classList.add('shake');
        setTimeout(() => $('#pin-gate').classList.remove('shake'), 400);
    }

    $('#pin-keypad').addEventListener('click', (e) => {
        const btn = e.target.closest('button');
        if (!btn) return;
        const key = btn.dataset.key;
        if (key) handlePinKey(key);
    });

    // ─── API ───
    function api(action, data = {}, method = 'POST') {
        const formData = new FormData();
        formData.append('action', 'koux_uruguay_' + action);
        formData.append('_ajax_nonce', NONCE);
        Object.keys(data).forEach(k => formData.append(k, data[k]));

        const opts = {method: 'POST', body: formData};
        if (method === 'GET') {
            const params = new URLSearchParams();
            params.append('action', 'koux_uruguay_' + action);
            params.append('_ajax_nonce', NONCE);
            Object.keys(data).forEach(k => params.append(k, data[k]));
            return fetch(AJAX_URL + '?' + params.toString())
                .then(r => r.json())
                .then(r => { if (!r.success) throw new Error(r.data?.error || 'Error'); return r; });
        }
        return fetch(AJAX_URL, opts)
            .then(r => r.json())
            .then(r => { if (!r.success) throw new Error(r.data?.error || 'Error'); return r; });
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
        }, 3000);
    }

    // ─── Load Snapshots ───
    function loadSnapshots(reset = false) {
        if (isLoading) return;
        if (reset) { snapshotsPage = 1; hasMore = true; $('#snapshot-list').innerHTML = ''; }
        if (!hasMore) { $('#load-more').style.display = 'none'; return; }

        isLoading = true;
        $('#load-more').textContent = 'Cargando...';
        $('#load-more').disabled = true;

        const url = AJAX_URL + '?action=koux_uruguay_get_snapshots&_ajax_nonce=' + NONCE +
                    '&page=' + snapshotsPage + '&per_page=30';

        fetch(url).then(r => r.json()).then(r => {
            if (!r.success) throw new Error(r.data?.error || 'Error');
            const items = r.data.items;
            hasMore = r.data.has_more;
            $('#load-more').style.display = hasMore ? 'block' : 'none';
            $('#load-more').textContent = hasMore ? 'Cargar más...' : '';
            $('#load-more').disabled = false;
            $('#stats-snapshots').textContent = r.data.total;

            if (items.length === 0 && snapshotsPage === 1) {
                $('#empty-state').style.display = 'block';
            } else {
                $('#empty-state').style.display = 'none';
            }

            const actionLabels = {
                save_modelo: '📦 INCORPORACIÓN',
                vender: '💰 VENTA',
                cambiar: '↔️ CAMBIO',
                delete_modelo: '🗑️ ELIMINACIÓN',
                update_notas: '📝 NOTAS',
                marcar_franqueado: '💜 FRANQUEADO',
                cancelar_franqueado: '↺ FRANQUEO CANCELADO',
                pre_rollback: '📸 PRE-ROLLBACK',
                rollback: '⏪ ROLLBACK',
                rollback_to_snapshot: '⏪ ROLLBACK',
            };

            items.forEach((item, i) => {
                const card = document.createElement('div');
                card.className = 'snap-card';
                card.style.animationDelay = (i * 0.03) + 's';
                card.dataset.snapId = item.id;

                const fecha = item.created_at
                    ? new Date(item.created_at.replace(' ', 'T') + 'Z').toLocaleString('es-AR', {
                        day: '2-digit', month: '2-digit', year: '2-digit',
                        hour: '2-digit', minute: '2-digit'
                      })
                    : '—';

                const actionLabel = actionLabels[item.trigger_action] || item.trigger_action;
                const actionClass = item.trigger_action;

                let modeloInfo = '';
                if (item.trigger_modelo_id) {
                    modeloInfo = '<div class="snap-modelo">Modelo ID: <strong>#' + item.trigger_modelo_id + '</strong></div>';
                }
                if (item.trigger_movimiento_id) {
                    modeloInfo += '<div class="snap-modelo">Movimiento ID: <strong>#' + item.trigger_movimiento_id + '</strong></div>';
                }

                card.innerHTML =
                    '<div class="snap-header">' +
                        '<div class="snap-left">' +
                            '<span class="snap-badge action-' + actionClass + '">' + actionLabel + '</span>' +
                            '<span class="snap-time">' + fecha + '</span>' +
                        '</div>' +
                        '<div class="snap-actions">' +
                            '<button class="btn-detail" data-snap-id="' + item.id + '">🔍 Ver detalle</button>' +
                            '<button class="btn-rollback" data-snap-id="' + item.id + '" data-snap-time="' + fecha + '" data-snap-action="' + actionLabel + '">⏪ Rollback</button>' +
                        '</div>' +
                    '</div>' +
                    modeloInfo +
                    '<div class="snap-info">' +
                        '<span>📦 <strong>' + item.modelos_count + '</strong> modelos</span>' +
                        '<span>📋 <strong>' + item.movimientos_count + '</strong> movimientos</span>' +
                    '</div>' +
                    '<div class="detail-panel" id="detail-' + item.id + '"></div>';

                $('#snapshot-list').appendChild(card);
            });

            isLoading = false;
        }).catch(e => {
            toast(e.message, 'error');
            isLoading = false;
            $('#load-more').textContent = 'Error, intentá de nuevo';
            $('#load-more').disabled = false;
        });
    }

    // ─── Load More ───
    $('#load-more').addEventListener('click', () => {
        if (!isLoading && hasMore) {
            snapshotsPage++;
            loadSnapshots(false);
        }
    });

    // ─── Infinity scroll ───
    window.addEventListener('scroll', () => {
        if (isLoading || !hasMore) return;
        if (window.innerHeight + window.scrollY >= document.body.offsetHeight - 300) {
            snapshotsPage++;
            loadSnapshots(false);
        }
    });

    // ─── Detail toggle ───
    $('#snapshot-list').addEventListener('click', (e) => {
        const btn = e.target.closest('.btn-detail');
        if (!btn) return;
        const snapId = btn.dataset.snapId;
        const panel = $('#detail-' + snapId);
        if (!panel) return;

        // Toggle
        if (panel.classList.contains('open')) {
            panel.classList.remove('open');
            return;
        }

        // Load detail
        panel.innerHTML = 'Cargando...';
        panel.classList.add('open');

        const url = AJAX_URL + '?action=koux_uruguay_get_snapshot_detail&_ajax_nonce=' + NONCE +
                    '&snapshot_id=' + snapId;

        fetch(url).then(r => r.json()).then(r => {
            if (!r.success) throw new Error(r.data?.error || 'Error');
            const snap = r.data;

            // Build modelos table
            let modelosHtml = '';
            snap.modelos.forEach(m => {
                modelosHtml += '<tr><td>' + escHtml(m.nombre) + '</td><td>' + escHtml(m.talle) + '</td><td>' + parseInt(m.cantidad) + '</td><td>' + (m.created_at || '') + '</td></tr>';
            });

            let movimientosHtml = '';
            snap.movimientos.forEach(mv => {
                movimientosHtml += '<tr><td>' + escHtml(mv.tipo) + '</td><td>#' + mv.modelo_id + '</td><td>' + parseInt(mv.cantidad) + '</td><td>' + (mv.fecha || '') + '</td></tr>';
            });

            panel.innerHTML =
                '<div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;">' +
                    '<div>' +
                        '<h4>📦 Modelos (' + snap.modelos.length + ')</h4>' +
                        '<table class="detail-table">' +
                            '<thead><tr><th>Nombre</th><th>Talle</th><th>Stock</th><th>Creado</th></tr></thead>' +
                            '<tbody>' + modelosHtml + '</tbody>' +
                        '</table>' +
                    '</div>' +
                    '<div>' +
                        '<h4>📋 Movimientos (' + snap.movimientos.length + ')</h4>' +
                        '<table class="detail-table">' +
                            '<thead><tr><th>Tipo</th><th>Modelo</th><th>Cant</th><th>Fecha</th></tr></thead>' +
                            '<tbody>' + movimientosHtml + '</tbody>' +
                        '</table>' +
                    '</div>' +
                '</div>';
        }).catch(e => {
            panel.innerHTML = '<p style="color:var(--red);">Error: ' + e.message + '</p>';
        });
    });

    function escHtml(s) {
        if (s === null || s === undefined) return '';
        const d = document.createElement('div');
        d.textContent = String(s);
        return d.innerHTML;
    }

    // ─── Rollback ───
    let rollbackTargetId = null;

    $('#snapshot-list').addEventListener('click', (e) => {
        const btn = e.target.closest('.btn-rollback');
        if (!btn) return;
        rollbackTargetId = btn.dataset.snapId;
        $('#modal-snap-time').textContent = 'Snapshot: ' + (btn.dataset.snapTime || '');
        $('#modal-snap-action').textContent = 'Acción: ' + (btn.dataset.snapAction || '');
        $('#modal-rollback').classList.add('open');
    });

    $('#modal-cancel').addEventListener('click', () => {
        $('#modal-rollback').classList.remove('open');
        rollbackTargetId = null;
    });

    $('#modal-rollback').addEventListener('click', (e) => {
        if (e.target === $('#modal-rollback')) {
            $('#modal-rollback').classList.remove('open');
            rollbackTargetId = null;
        }
    });

    $('#modal-confirm').addEventListener('click', () => {
        if (!rollbackTargetId) return;
        const confirmBtn = $('#modal-confirm');
        confirmBtn.disabled = true;
        confirmBtn.textContent = 'Restaurando...';

        api('rollback_to_snapshot', {snapshot_id: rollbackTargetId}).then(r => {
            toast('✅ Rollback completado. Pre-rollback snapshot: #' + r.data.pre_snapshot_id, 'success');
            $('#modal-rollback').classList.remove('open');
            rollbackTargetId = null;
            loadSnapshots(true); // Reload snapshot list
        }).catch(e => {
            toast('Error: ' + e.message, 'error');
        }).finally(() => {
            confirmBtn.disabled = false;
            confirmBtn.textContent = '⏪ Confirmar Rollback';
        });
    });

    // ─── Init ───
    checkPin();
})();
</script>
</body>
</html>
