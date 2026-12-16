<?php
/**
 * KouxCheckout — Template standalone premium.
 * Desktop: Split-screen (formulario | resumen sticky)
 * Mobile:  Stepper 3 pasos (Datos → Envío → Pago)
 */
if (!defined('ABSPATH')) { exit; }

if (!headers_sent()) {
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0, post-check=0, pre-check=0');
    header('Pragma: no-cache');
    header('Expires: Wed, 11 Jan 1984 05:00:00 GMT');
    header('X-LiteSpeed-Cache-Control: no-cache');
    header('CDN-Cache-Control: no-store');
    header('Cloudflare-CDN-Cache-Control: no-store');
}

if (!function_exists('WC') || !WC()->cart) { wp_redirect(home_url('/')); exit; }
if (WC()->cart->is_empty()) { wp_redirect(wc_get_cart_url()); exit; }

// ─── Datos globales ───────────────────────────────────────────
$opts         = Koux_Checkout::get_options();
$items        = Koux_Checkout::get_cart_items_with_pricing();
$totals       = Koux_Checkout::get_cart_totals();
$mp_methods   = array_map('trim', explode(',', $opts['pricing_mp_methods'] ?? ''));
$installments = intval($opts['pricing_installments'] ?? 6);
$accent       = esc_attr($opts['koux_checkout_accent_color'] ?? '#a8f0c6');
$theme        = $opts['koux_checkout_theme'] ?? 'dark';
$logo_url     = function_exists('get_custom_logo') ? wp_get_attachment_image_url(get_theme_mod('custom_logo'), 'medium') : '';
$checkout_url = wc_get_checkout_url();
$ajax_url     = admin_url('admin-ajax.php');
$nonce        = wp_create_nonce('woocommerce-process_checkout');

// Labels configurables
$transfer_label    = esc_html($opts['koux_checkout_transfer_label'] ?? 'Transferencia Bancaria');
$transfer_desc     = esc_html($opts['koux_checkout_transfer_desc'] ?? 'Precio especial por pago directo.');
$transfer_cbu      = esc_html($opts['koux_checkout_transfer_cbu'] ?? '');
$transfer_titular  = esc_html($opts['koux_checkout_transfer_titular'] ?? '');
$mp_label          = esc_html($opts['koux_checkout_mp_label'] ?? 'Tarjeta de Crédito / Débito');
$mp_desc           = esc_html($opts['koux_checkout_mp_desc'] ?? 'Hasta ' . $installments . ' cuotas sin interés.');
$pickup_address    = esc_html($opts['koux_checkout_pickup_address'] ?? 'Malabia 15, Villa Crespo, C.A.B.A.');
$show_trust        = !empty($opts['koux_checkout_trust_badges']) || !isset($opts['koux_checkout_trust_badges']);
$show_notes        = !empty($opts['koux_checkout_notes']);
$req_document      = !empty($opts['koux_checkout_require_document']) || !isset($opts['koux_checkout_require_document']);

// Colores tema
$bg_main    = $theme === 'dark' ? '#0d0d0d' : '#f8f8f5';
$bg_sidebar = $theme === 'dark' ? '#141414' : '#ffffff';
$bg_card    = $theme === 'dark' ? '#1a1a1a' : '#f2f2ef';
$border_c   = $theme === 'dark' ? 'rgba(255,255,255,0.1)' : 'rgba(0,0,0,0.08)';
$text_main  = $theme === 'dark' ? '#ffffff' : '#0d0d0d';
$text_muted = $theme === 'dark' ? 'rgba(255,255,255,0.5)' : 'rgba(0,0,0,0.45)';
$input_bg   = $theme === 'dark' ? '#111111' : '#ffffff';

// WooCommerce: obtener métodos de pago disponibles
$available_gateways = WC()->payment_gateways() ? WC()->payment_gateways()->get_available_payment_gateways() : [];

// Buscar gateway de transferencia (BACS) y MercadoPago
$has_bacs = isset($available_gateways['bacs']);
$has_mp   = false;
$mp_gateway_id = '';
foreach ($mp_methods as $mid) {
    if (isset($available_gateways[$mid])) {
        $has_mp = true;
        $mp_gateway_id = $mid;
        break;
    }
}

// Si no hay BACS ni MP en los disponibles, mostrar lo que haya
$default_gateway = $has_bacs ? 'bacs' : ($mp_gateway_id ?: array_key_first($available_gateways));

// Métodos de envío disponibles
$shipping_packages = (function_exists('WC') && WC()->shipping()) ? WC()->shipping()->get_packages() : [];
$shipping_methods  = $shipping_packages[0]['rates'] ?? [];

// ─── Navegación del Header (Catálogo Beta) ─────────────────
$categories   = class_exists('Koux_Catalogo_Beta') ? Koux_Catalogo_Beta::get_categories() : [];
$custom_pages = class_exists('Koux_Catalogo_Beta') ? Koux_Catalogo_Beta::get_custom_pages() : [];
$all_cfg      = class_exists('Koux_Catalogo_Beta') ? Koux_Catalogo_Beta::get_all_category_config() : ['enabled' => true, 'label' => 'TODOS', 'order' => 0];

$nav_items = [];
if (!empty($all_cfg['enabled'])) {
    $all_item = new stdClass();
    $all_item->is_page      = false;
    $all_item->slug         = 'all';
    $all_item->custom_label = $all_cfg['label'] ?? 'TODOS';
    $all_item->custom_order = intval($all_cfg['order'] ?? 0);
    $all_item->url          = home_url('/');
    $nav_items[] = $all_item;
}

foreach ($categories as $cat) {
    $cat->is_page = false;
    $url = get_term_link($cat->term_id, 'product_cat');
    $cat->url = !is_wp_error($url) ? $url : home_url('/categoria-producto/' . $cat->slug . '/');
    $nav_items[] = $cat;
}

foreach ($custom_pages as $page) {
    if (empty($page->url)) {
        $page->url = !empty($page->page_url) ? $page->page_url : home_url('/' . $page->slug . '/');
    }
    $nav_items[] = $page;
}

usort($nav_items, function($a, $b) {
    return ($a->custom_order ?? 0) <=> ($b->custom_order ?? 0);
});
?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo('charset'); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow">
<title>Finalizar Compra — <?php bloginfo('name'); ?></title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
<?php wp_head(); ?>
<style>
/* ═══════════════════════════════════════════════════
   KOUX CHECKOUT — DESIGN SYSTEM
═══════════════════════════════════════════════════ */
:root {
    --kc-accent: <?php echo $accent; ?>;
    --kc-price-cash: #4ade80;
    --kc-price-card: #e5c07b;
    --kc-bg:     <?php echo $bg_main; ?>;
    --kc-sidebar: <?php echo $bg_sidebar; ?>;
    --kc-card:   <?php echo $bg_card; ?>;
    --kc-border: <?php echo $border_c; ?>;
    --kc-text:   <?php echo $text_main; ?>;
    --kc-muted:  <?php echo $text_muted; ?>;
    --kc-input:  <?php echo $input_bg; ?>;
    --kc-radius: 12px;
    --kc-shadow: 0 4px 24px rgba(0,0,0,0.15);
}

*, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }

html, body {
    font-family: 'Inter', -apple-system, BlinkMacSystemFont, sans-serif;
    background: var(--kc-bg);
    color: var(--kc-text);
    min-height: 100vh;
    font-size: 14px;
    line-height: 1.5;
    -webkit-font-smoothing: antialiased;
}

/* ─── HEADER ─────────────────────────────────────── */
.kc-header {
    position: sticky;
    top: 0;
    z-index: 1000;
    background: var(--kc-bg);
    border-bottom: 1px solid var(--kc-border);
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 0 32px;
    height: 60px;
    backdrop-filter: blur(12px);
}
.kc-header-logo img { height: 36px; width: auto; }
.kc-header-logo-text {
    font-size: 20px;
    font-weight: 700;
    letter-spacing: -0.03em;
    color: var(--kc-text);
    text-decoration: none;
}
.kc-header-secure {
    display: flex;
    align-items: center;
    gap: 6px;
    font-size: 12px;
    color: var(--kc-muted);
}
.kc-header-secure svg { color: var(--kc-accent); }
.kc-header-back {
    display: flex;
    align-items: center;
    gap: 6px;
    font-size: 13px;
    color: var(--kc-muted);
    text-decoration: none;
    transition: color 0.2s;
}
.kc-header-back:hover { color: var(--kc-text); }

/* Catalogo Beta Header Integration */
#cb-header {
    position: sticky;
    top: 0;
    z-index: 1000;
    background: var(--kc-bg);
    border-bottom: 1px solid var(--kc-border);
    display: flex;
    align-items: center;
    gap: 14px;
    padding: 0 24px;
    height: 60px;
    backdrop-filter: blur(12px);
    -webkit-backdrop-filter: blur(12px);
}
#cb-logo a {
    display: flex;
    align-items: center;
    text-decoration: none;
    color: var(--kc-text);
    font-weight: 700;
    font-size: 18px;
    letter-spacing: -0.02em;
}
#cb-logo-sep {
    width: 1px;
    height: 20px;
    background: var(--kc-border);
    flex-shrink: 0;
}
#cb-categories {
    display: flex;
    align-items: center;
    gap: 6px;
    flex: 1;
    overflow-x: auto;
    scrollbar-width: none;
    -webkit-overflow-scrolling: touch;
    padding: 4px 0;
}
#cb-categories::-webkit-scrollbar { display: none; }
.cb-cat-pill {
    white-space: nowrap;
    padding: 6px 16px;
    border-radius: 20px;
    border: 1px solid var(--kc-border);
    color: var(--kc-text);
    font-size: 13px;
    font-weight: 500;
    background: transparent;
    cursor: pointer;
    transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease, opacity 0.15s ease;
    letter-spacing: 0.02em;
    display: inline-flex; flex-shrink: 0;
    align-items: center;
    gap: 6px;
    text-decoration: none;
}
.cb-cat-pill.has-product-crumb {
    background: <?php echo $theme === 'dark' ? 'rgba(255, 255, 255, 0.08)' : 'rgba(0, 0, 0, 0.05)'; ?>;
    border-color: var(--kc-accent);
    color: var(--kc-text);
    padding-right: 14px;
    box-shadow: none;
}
.cb-pill-crumb {
    display: inline-flex; flex-shrink: 0;
    align-items: center;
    gap: 5px;
    font-size: 12px;
    font-weight: 700;
    color: var(--kc-accent);
    white-space: nowrap;
}
.cb-pill-crumb-sep {
    opacity: 0.6;
    font-size: 14px;
}

/* ─── MAIN LAYOUT ─────────────────────────────────── */
.kc-main {
    display: grid;
    grid-template-columns: 1fr 420px;
    min-height: calc(100vh - 60px);
    max-width: 1200px;
    margin: 0 auto;
}
.kc-form-col {
    padding: 40px 48px 80px 40px;
    border-right: 1px solid var(--kc-border);
}
.kc-sidebar {
    position: sticky;
    top: 60px;
    height: calc(100vh - 60px);
    overflow-y: auto;
    padding: 32px 28px;
    background: var(--kc-sidebar);
}

/* ─── SECCIÓN HEADER ──────────────────────────────── */
.kc-section-title {
    font-size: 12px;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.1em;
    color: var(--kc-muted);
    margin-bottom: 16px;
    display: flex;
    align-items: center;
    gap: 8px;
}
.kc-section-title::after {
    content: '';
    flex: 1;
    height: 1px;
    background: var(--kc-border);
}

/* ─── FORM SECTION ────────────────────────────────── */
.kc-section {
    margin-bottom: 36px;
}
.kc-field-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 12px;
}
.kc-field-grid .kc-field-full { grid-column: 1 / -1; }

/* ─── INPUTS ──────────────────────────────────────── */
.kc-field {
    position: relative;
}
.kc-field label {
    display: block;
    font-size: 11px;
    font-weight: 500;
    color: var(--kc-muted);
    margin-bottom: 6px;
    text-transform: uppercase;
    letter-spacing: 0.05em;
}
.kc-field input,
.kc-field select {
    width: 100%;
    background: var(--kc-input);
    border: 1px solid var(--kc-border);
    border-radius: 10px;
    padding: 14px 16px;
    font-size: 15px;
    font-family: 'Inter', sans-serif;
    color: var(--kc-text);
    outline: none;
    transition: background-color 0.2s ease, border-color 0.2s ease, color 0.2s ease, transform 0.2s ease;
    appearance: none;
    -webkit-appearance: none;
    box-shadow: 0 1px 2px rgba(0,0,0,0.02) inset;
}
.kc-field select {
    background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='8' viewBox='0 0 12 8'%3E%3Cpath fill='%23888' d='M1 1l5 5 5-5'/%3E%3C/svg%3E");
    background-repeat: no-repeat;
    background-position: right 16px center;
    padding-right: 40px;
}
.kc-field input:focus,
.kc-field select:focus {
    border-color: rgba(255, 255, 255, 0.45);
    background: var(--kc-bg);
    box-shadow: none;
}
.kc-field input::placeholder { color: var(--kc-muted); font-weight: 400; }
.kc-field .kc-error-msg {
    font-size: 11px;
    color: #ff6b6b;
    margin-top: 4px;
    display: none;
}
.kc-field.has-error input,
.kc-field.has-error select {
    border-color: #ff6b6b;
}
.kc-field.has-error .kc-error-msg { display: block; }
.kc-field.is-valid input,
.kc-field.is-valid select {
    border-color: rgba(255, 255, 255, 0.45);
}

/* ─── RADIO CARDS (ENVÍO / PAGO) ─────────────────── */
.kc-radio-group { display: flex; flex-direction: column; gap: 10px; }

.kc-radio-card {
    border: 1.5px solid var(--kc-border);
    border-radius: var(--kc-radius);
    padding: 18px 20px;
    cursor: pointer;
    background: var(--kc-card);
    transition: background-color 0.2s ease, border-color 0.2s ease, color 0.2s ease, transform 0.2s ease;
    position: relative;
    box-shadow: 0 2px 4px rgba(0,0,0,0.02);
}
.kc-radio-card:hover {
    border-color: <?php echo $theme === 'dark' ? 'rgba(255,255,255,0.2)' : 'rgba(0,0,0,0.15)'; ?>;
    transform: translateY(-1px);
    box-shadow: 0 4px 8px rgba(0,0,0,0.04);
}
.kc-radio-card.is-selected {
    border-color: rgba(255, 255, 255, 0.45);
    background: rgba(255, 255, 255, 0.08);
    box-shadow: none;
}
.kc-radio-card input[type="radio"] {
    position: absolute;
    opacity: 0;
    width: 0;
    height: 0;
}
.kc-radio-inner {
    display: flex;
    align-items: flex-start;
    gap: 12px;
}
.kc-radio-dot {
    width: 18px;
    height: 18px;
    border-radius: 50%;
    border: 2px solid var(--kc-border);
    flex-shrink: 0;
    margin-top: 1px;
    transition: border-color 0.2s, background 0.2s;
    display: flex;
    align-items: center;
    justify-content: center;
}
.kc-radio-card.is-selected .kc-radio-dot {
    border-color: #ffffff;
    background: #ffffff;
}
.kc-radio-dot::after {
    content: '';
    width: 6px;
    height: 6px;
    border-radius: 50%;
    background: #0d0d0d;
    opacity: 0;
    transition: opacity 0.15s;
}
.kc-radio-card.is-selected .kc-radio-dot::after { opacity: 1; }

.kc-radio-body { flex: 1; }
.kc-radio-title {
    font-size: 14px;
    font-weight: 600;
    color: var(--kc-text);
    display: flex;
    justify-content: space-between;
    align-items: center;
}
.kc-radio-price {
    font-size: 14px;
    font-weight: 700;
    color: var(--kc-price-cash, #4ade80);
}
.kc-price-cash { color: var(--kc-price-cash, #4ade80) !important; font-weight: 700; }
.kc-price-card { color: var(--kc-price-card, #e5c07b) !important; font-weight: 700; }
.kc-radio-desc {
    font-size: 12px;
    color: var(--kc-muted);
    margin-top: 3px;
}
.kc-radio-extra {
    margin-top: 12px;
    padding: 12px;
    background: <?php echo $theme === 'dark' ? 'rgba(255,255,255,0.04)' : 'rgba(0,0,0,0.03)'; ?>;
    border-radius: 8px;
    display: none;
}
.kc-radio-card.is-selected .kc-radio-extra { display: block; }

/* ─── SIDEBAR: ITEMS ──────────────────────────────── */
.kc-sidebar-title {
    font-size: 13px;
    font-weight: 700;
    color: var(--kc-text);
    margin-bottom: 20px;
    display: flex;
    align-items: center;
    justify-content: space-between;
}
.kc-item {
    display: flex;
    align-items: flex-start;
    gap: 14px;
    padding: 14px 0;
    border-bottom: 1px solid var(--kc-border);
}
.kc-item:last-child { border-bottom: none; }
.kc-item-thumb {
    position: relative;
    flex-shrink: 0;
}
.kc-item-thumb img {
    width: 64px;
    height: 64px;
    object-fit: cover;
    border-radius: 8px;
    background: var(--kc-card);
}
.kc-item-qty {
    position: absolute;
    top: -6px;
    right: -6px;
    background: var(--kc-muted);
    color: var(--kc-bg);
    font-size: 11px;
    font-weight: 700;
    width: 20px;
    height: 20px;
    border-radius: 50%;
    display: flex;
    align-items: center;
    justify-content: center;
}
.kc-item-info { flex: 1; min-width: 0; }
.kc-item-name {
    font-size: 13px;
    font-weight: 500;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.kc-item-subname {
    font-size: 11px;
    color: var(--kc-muted);
    margin-top: 2px;
}
.kc-item-prices {
    text-align: right;
    flex-shrink: 0;
}
.kc-item-cash {
    font-size: 14px;
    font-weight: 700;
    color: var(--kc-price-cash, #4ade80);
    line-height: 1.2;
}
.kc-item-card {
    font-size: 11px;
    font-weight: 600;
    color: var(--kc-price-card, #e5c07b);
    line-height: 1.3;
    margin-top: 2px;
}

/* ─── SIDEBAR: TOTALS ─────────────────────────────── */
.kc-totals {
    margin-top: 16px;
    padding-top: 16px;
    border-top: 1px solid var(--kc-border);
}
.kc-total-row {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 5px 0;
    font-size: 13px;
    color: var(--kc-muted);
}
.kc-total-row.is-main {
    font-size: 16px;
    font-weight: 700;
    color: var(--kc-text);
    padding-top: 12px;
    margin-top: 8px;
    border-top: 1px solid var(--kc-border);
}
.kc-total-row.is-main .kc-total-val {
    color: var(--kc-price-cash, #4ade80);
}
.kc-total-installment {
    font-size: 11px;
    color: var(--kc-muted);
    text-align: right;
    margin-top: 2px;
}

/* ─── TRUST BADGES ────────────────────────────────── */
.kc-trust {
    margin-top: 24px;
    display: flex;
    flex-direction: column;
    gap: 8px;
}
.kc-trust-item {
    display: flex;
    align-items: center;
    gap: 8px;
    font-size: 12px;
    color: var(--kc-muted);
}
.kc-trust-item svg { color: var(--kc-accent); flex-shrink: 0; }

/* ─── SUBMIT BUTTON ───────────────────────────────── */
.kc-submit-wrap { margin-top: 32px; }
.kc-submit-btn {
    width: 100%;
    background: #ffffff;
    color: #0a0a0c;
    border: none;
    border-radius: var(--kc-radius);
    padding: 16px 24px;
    font-size: 16px;
    font-weight: 700;
    font-family: 'Inter', sans-serif;
    cursor: pointer;
    transition: opacity 0.2s, transform 0.15s;
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    box-shadow: none;
}
.kc-submit-btn:hover { background: #e5e7eb; transform: translateY(-1px); box-shadow: none; }
.kc-submit-btn:active { transform: translateY(0); box-shadow: none; }
.kc-submit-btn:disabled { opacity: 0.5; cursor: not-allowed; transform: none; box-shadow: none; }
.kc-submit-btn .kc-spinner {
    width: 18px;
    height: 18px;
    border: 2px solid rgba(0,0,0,0.2);
    border-top-color: #0d0d0d;
    border-radius: 50%;
    animation: spin 0.8s linear infinite;
    display: none;
}
.kc-submit-btn.is-loading .kc-spinner { display: block; }
.kc-submit-btn.is-loading .kc-btn-text { display: none; }

@keyframes spin { to { transform: rotate(360deg); } }

/* ─── WC ERRORS ───────────────────────────────────── */
.kc-wc-errors {
    background: rgba(255, 100, 100, 0.1);
    border: 1px solid rgba(255, 100, 100, 0.3);
    border-radius: 8px;
    padding: 12px 16px;
    margin-bottom: 20px;
    display: none;
}
.kc-wc-errors.is-visible { display: block; }
.kc-wc-errors li {
    color: #ff8080;
    font-size: 13px;
    margin: 2px 0;
    list-style: none;
    padding-left: 20px;
    position: relative;
}
.kc-wc-errors li::before {
    content: '⚠';
    position: absolute;
    left: 0;
}

/* ─── MOBILE HIDE SUPERIOR SUMMARY & STEPPER ──────── */
.kc-stepper,
.kc-step-nav,
.kc-mobile-summary,
#kcMobileSummaryContainer {
    display: none !important;
}
.kc-mobile-bottom-bar { display: none; }

/* ═══════════════════════════════════════════════════
   MOBILE FULL-SCREEN IMMERSIVE CHECKOUT (<= 900px)
   ═══════════════════════════════════════════════════ */
@media (max-width: 900px) {
    .kc-stepper,
    .kc-step-nav,
    .kc-mobile-summary,
    #kcMobileSummaryContainer,
    .kc-sidebar,
    .kc-submit-wrap {
        display: none !important;
    }

    html, body.kc-standalone-checkout {
        height: 100% !important;
        height: 100dvh !important;
        max-height: 100dvh !important;
        overflow: hidden !important;
        display: flex !important;
        flex-direction: column !important;
        margin: 0 !important;
        padding: 0 !important;
        position: relative !important;
    }
    body.kc-standalone-checkout #cb-header {
        position: relative !important;
        top: auto !important;
        z-index: 1000 !important;
        flex: 0 0 auto !important;
        width: 100% !important;
    }

    body.kc-standalone-checkout .cb-contact-float-btn,
    body.kc-standalone-checkout [class*="whatsapp"],
    body.kc-standalone-checkout .joinchat {
        display: none !important;
        opacity: 0 !important;
        visibility: hidden !important;
        pointer-events: none !important;
    }


    #cb-checkout-content {
        display: flex !important;
        flex-direction: column !important;
        width: 100% !important;
        height: auto !important;
        flex: 1 1 auto !important;
        min-height: 0 !important;
        overflow-y: auto !important;
        -webkit-overflow-scrolling: touch !important;
        padding-bottom: 24px !important;
    }

    .kc-main {
        display: flex !important;
        flex-direction: column !important;
        width: 100% !important;
        max-width: 100% !important;
        margin: 0 !important;
        padding: 0 !important;
        height: auto !important;
        min-height: 0 !important;
        flex: 1 1 auto !important;
        box-sizing: border-box !important;
    }

    /* Columna del formulario con espaciado natural y holgado */
    .kc-form-col {
        display: block !important;
        padding: 24px 18px 48px 18px !important;
        order: 1 !important;
        width: 100% !important;
        max-width: 100% !important;
        margin: 0 !important;
        box-sizing: border-box !important;
        border-right: none !important;
        height: auto !important;
        min-height: 0 !important;
        flex: none !important;
    }

    #kcCheckoutForm {
        display: flex !important;
        flex-direction: column !important;
        gap: 24px !important;
        width: 100% !important;
        max-width: 100% !important;
        margin: 0 !important;
        height: auto !important;
        min-height: 0 !important;
        flex: none !important;
    }

    [data-step] {
        display: block !important;
        margin-bottom: 0 !important;
        width: 100% !important;
    }

    #kcStep1 {
        flex: 0 0 auto !important;
        min-height: 0 !important;
        display: block !important;
        margin-bottom: 0 !important;
        width: 100% !important;
    }

    #kcStep2 {
        display: flex !important;
        flex-direction: column !important;
        gap: 24px !important;
        flex: 0 0 auto !important;
        min-height: 0 !important;
        margin-bottom: 0 !important;
        width: 100% !important;
    }

    #kcStep2 .kc-card-group {
        flex: 0 0 auto !important;
        min-height: 0 !important;
        display: block !important;
        width: 100% !important;
    }

    /* Tarjetas de lujo con respiro, bordes sutiles y ergonomía */
    .kc-card-group {
        padding: 28px 18px 20px 18px !important;
        margin-bottom: 0 !important;
        border-radius: 14px !important;
        border: 1px solid rgba(255, 255, 255, 0.12) !important;
        background: <?php echo $theme === 'dark' ? 'rgba(20, 20, 20, 0.94)' : 'rgba(255,255,255,0.96)'; ?> !important;
        backdrop-filter: blur(14px) !important;
        -webkit-backdrop-filter: blur(14px) !important;
        box-shadow: 0 4px 20px rgba(0, 0, 0, 0.45) !important;
        position: relative !important;
        box-sizing: border-box !important;
        width: 100% !important;
    }

    /* Títulos de sección con insignia refinada y legible */
    .kc-section-title {
        position: absolute !important;
        top: -11px !important;
        left: 16px !important;
        font-size: 11px !important;
        font-weight: 700 !important;
        text-transform: uppercase !important;
        letter-spacing: 0.06em !important;
        padding: 3px 12px !important;
        border-radius: 6px !important;
        margin-bottom: 0 !important;
        line-height: 1.2 !important;
        background: #111111 !important;
        border: 1px solid rgba(255, 255, 255, 0.22) !important;
        color: #ffffff !important;
        z-index: 5 !important;
        display: inline-flex !important;
        align-items: center !important;
        gap: 6px !important;
    }

    /* Grid de campos: espaciado vertical cómodo y 1 col o 2 col según pantalla */
    .kc-field-grid {
        display: grid !important;
        grid-template-columns: 1fr 1fr !important;
        gap: 14px 12px !important;
        flex: 0 0 auto !important;
        width: 100% !important;
    }

    .kc-field-grid .kc-field-full,
    .kc-field-grid .kc-field-full-solo {
        grid-column: 1 / -1 !important;
    }

    @media (max-width: 420px) {
        .kc-field-grid {
            grid-template-columns: 1fr !important;
        }
        .kc-field-grid .kc-field {
            grid-column: 1 / -1 !important;
        }
    }

    .kc-field {
        position: relative !important;
        margin-top: 6px !important;
    }

    .kc-field input,
    .kc-field select {
        width: 100% !important;
        height: 48px !important;
        min-height: 48px !important;
        max-height: 48px !important;
        padding: 0 14px !important;
        font-size: 14px !important;
        font-family: inherit !important;
        border-radius: 10px !important;
        border: 1.5px solid rgba(255, 255, 255, 0.16) !important;
        background: <?php echo $theme === 'dark' ? 'rgba(14, 14, 14, 0.96)' : 'rgba(245,245,245,0.96)'; ?> !important;
        color: var(--kc-text) !important;
        box-sizing: border-box !important;
        line-height: 48px !important;
        transition: border-color 0.2s, box-shadow 0.2s, background 0.2s !important;
        outline: none !important;
    }

    .kc-field input::placeholder {
        color: rgba(255, 255, 255, 0.35) !important;
        font-size: 13px !important;
    }

    .kc-field input:focus,
    .kc-field select:focus {
        border-color: rgba(255, 255, 255, 0.5) !important;
        box-shadow: 0 0 0 3px rgba(255, 255, 255, 0.08) !important;
        background: #080808 !important;
    }

    .kc-field label {
        position: absolute !important;
        top: -8px !important;
        left: 12px !important;
        font-size: 10.5px !important;
        font-weight: 700 !important;
        color: rgba(255, 255, 255, 0.7) !important;
        pointer-events: none !important;
        background: #141414 !important;
        padding: 0 6px !important;
        line-height: 1 !important;
        border-radius: 3px !important;
        z-index: 2 !important;
        transition: color 0.2s ease !important;
    }

    .kc-field input:focus ~ label,
    .kc-field select:focus ~ label {
        color: var(--kc-accent, #00d4aa) !important;
    }

    /* Desplegable OSM */
    .kc-osm-results {
        position: absolute !important;
        top: calc(100% + 4px) !important;
        left: 0 !important;
        right: 0 !important;
        width: 100% !important;
        z-index: 1000 !important;
        max-height: 180px !important;
        overflow-y: auto !important;
        background: #161616 !important;
        border: 1.5px solid rgba(0, 212, 170, 0.3) !important;
        border-radius: 10px !important;
        box-shadow: 0 10px 30px rgba(0,0,0,0.85) !important;
    }

    /* Tarjetas de Envío y Pago en Mobile: 1 Columna Touch Cómoda y Espaciosa */
    #kcShippingMethods,
    #kcPaymentMethods,
    .kc-payment-methods {
        display: flex !important;
        flex-direction: column !important;
        gap: 12px !important;
        margin-bottom: 0 !important;
        flex: 0 0 auto !important;
        width: 100% !important;
    }

    .kc-radio-card {
        padding: 14px 16px !important;
        min-height: 60px !important;
        max-height: none !important;
        height: auto !important;
        border-radius: 12px !important;
        border: 1.5px solid rgba(255, 255, 255, 0.14) !important;
        background: rgba(18, 18, 18, 0.95) !important;
        box-sizing: border-box !important;
        display: flex !important;
        flex-direction: column !important;
        justify-content: center !important;
        cursor: pointer !important;
        transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease, opacity 0.15s ease !important;
    }
    .kc-radio-card.is-selected {
        border-color: rgba(255, 255, 255, 0.6) !important;
        background: rgba(255, 255, 255, 0.08) !important;
        box-shadow: none !important;
    }

    .kc-radio-inner {
        display: flex !important;
        align-items: center !important;
        gap: 12px !important;
        width: 100% !important;
    }
    .kc-radio-dot {
        width: 16px !important;
        height: 16px !important;
        border-radius: 50% !important;
        border: 2px solid rgba(255, 255, 255, 0.45) !important;
        flex-shrink: 0 !important;
        position: relative !important;
    }
    .kc-radio-card.is-selected .kc-radio-dot {
        border-color: #ffffff !important;
        background: #ffffff !important;
    }
    .kc-radio-body {
        flex: 1 !important;
        min-width: 0 !important;
    }
    .kc-radio-title {
        font-size: 13.5px !important;
        font-weight: 700 !important;
        line-height: 1.3 !important;
        display: flex !important;
        align-items: center !important;
        justify-content: space-between !important;
        gap: 8px !important;
        color: #ffffff !important;
    }
    .kc-radio-title svg {
        display: inline-block !important;
        width: 15px !important;
        height: 15px !important;
        vertical-align: middle !important;
        margin-right: 4px !important;
    }
    .kc-radio-price {
        font-size: 13.5px !important;
        font-weight: 600 !important;
        color: var(--kc-accent, #00d4aa) !important;
        flex-shrink: 0 !important;
    }
    .kc-radio-desc {
        font-size: 11px !important;
        line-height: 1.35 !important;
        color: rgba(255, 255, 255, 0.6) !important;
        margin-top: 3px !important;
        white-space: normal !important;
        overflow: visible !important;
        text-overflow: clip !important;
    }
    .kc-radio-extra {
        display: block !important;
        margin-top: 10px !important;
        padding-top: 8px !important;
        border-top: 1px solid rgba(255, 255, 255, 0.08) !important;
    }

    /* Barra inferior fijada al pie de la vista */
    .kc-mobile-bottom-bar,
    #cb-checkout-view .kc-mobile-bottom-bar {
        display: flex !important;
        flex-direction: column !important;
        gap: 6px !important;
        flex: 0 0 auto !important;
        position: relative !important;
        bottom: auto !important;
        left: auto !important;
        right: auto !important;
        width: 100% !important;
        max-width: 100% !important;
        z-index: 100 !important;
        padding: 10px 18px calc(10px + env(safe-area-inset-bottom, 0px)) 18px !important;
        background: rgba(14, 14, 14, 0.98) !important;
        border-top: 1px solid rgba(255, 255, 255, 0.14) !important;
        border-left: none !important;
        border-right: none !important;
        border-bottom: none !important;
        border-radius: 14px 14px 0 0 !important;
        box-shadow: 0 -8px 28px rgba(0, 0, 0, 0.9) !important;
        backdrop-filter: blur(20px) !important;
        -webkit-backdrop-filter: blur(20px) !important;
        box-sizing: border-box !important;
    }

    /* Visibilidad de la barra inferior según estado del checkout */
    body:not(.cb-checkout-open):not(.woocommerce-checkout) .kc-mobile-bottom-bar {
        display: none !important;
        visibility: hidden !important;
        opacity: 0 !important;
        pointer-events: none !important;
    }
    body.cb-checkout-open .kc-mobile-bottom-bar,
    body.woocommerce-checkout .kc-mobile-bottom-bar,
    #cb-checkout-view.open .kc-mobile-bottom-bar {
        display: flex !important;
    }

    .kc-mobile-bar-top {
        display: flex !important;
        align-items: center !important;
        justify-content: space-between !important;
        height: 18px !important;
    }
    .kc-mobile-items-line {
        display: flex !important;
        align-items: center !important;
        gap: 6px !important;
        width: 100% !important;
    }
    .kc-mobile-thumbs-list {
        display: flex !important;
        align-items: center !important;
        gap: 4px !important;
    }
    .kc-mobile-thumb-wrap {
        position: relative !important;
        display: inline-flex !important;
        align-items: center !important;
        justify-content: center !important;
    }
    .kc-mobile-thumb-img {
        width: 20px !important;
        height: 20px !important;
        border-radius: 50% !important;
        object-fit: cover !important;
        border: 1.5px solid rgba(255, 255, 255, 0.3) !important;
        flex-shrink: 0 !important;
    }
    .kc-mobile-thumb-qty {
        position: absolute !important;
        top: -3px !important;
        right: -3px !important;
        background: #ffffff !important;
        color: #000000 !important;
        font-size: 8px !important;
        font-weight: 600 !important;
        border-radius: 50% !important;
        width: 12px !important;
        height: 12px !important;
        display: flex !important;
        align-items: center !important;
        justify-content: center !important;
        line-height: 1 !important;
    }
    .kc-mobile-items-label {
        font-size: 10.5px !important;
        font-weight: 700 !important;
        color: #ffffff !important;
        white-space: nowrap !important;
    }
    .kc-mobile-items-names {
        font-size: 9.5px !important;
        color: rgba(255, 255, 255, 0.5) !important;
        white-space: nowrap !important;
        overflow: hidden !important;
        text-overflow: ellipsis !important;
        flex: 1 !important;
        min-width: 0 !important;
        margin-left: 4px !important;
    }
    .kc-mobile-bar-main {
        display: flex !important;
        align-items: center !important;
        justify-content: space-between !important;
        gap: 10px !important;
        height: auto !important;
        min-height: 42px !important;
    }
    .kc-mobile-price-box {
        display: flex !important;
        flex-direction: column !important;
        justify-content: center !important;
        min-width: 0 !important;
    }
    .kc-mobile-method-tag {
        font-size: 9px !important;
        font-weight: 700 !important;
        text-transform: uppercase !important;
        letter-spacing: 0.04em !important;
        color: #e5c07b !important;
        line-height: 1 !important;
    }
    .kc-mobile-total-val {
        font-size: 16px !important;
        font-weight: 600 !important;
        color: #ffffff !important;
        line-height: 1.2 !important;
        letter-spacing: -0.02em !important;
    }
    .kc-mobile-subtext {
        font-size: 9.5px !important;
        color: rgba(255, 255, 255, 0.55) !important;
        line-height: 1.2 !important;
        white-space: nowrap !important;
    }
    .kc-mobile-submit-btn {
        background: #ffffff !important;
        color: #0a0a0c !important;
        font-size: 13px !important;
        font-weight: 600 !important;
        letter-spacing: -0.01em !important;
        border: none !important;
        border-radius: 9px !important;
        padding: 0 16px !important;
        height: 40px !important;
        min-height: 40px !important;
        cursor: pointer !important;
        display: inline-flex !important;
        align-items: center !important;
        justify-content: center !important;
        gap: 6px !important;
        box-shadow: none !important;
        transition: transform 0.15s ease, opacity 0.15s ease !important;
        -webkit-appearance: none !important;
        appearance: none !important;
        -webkit-tap-highlight-color: transparent !important;
        flex-shrink: 0 !important;
        white-space: nowrap !important;
    }
    .kc-mobile-submit-btn:active {
        transform: scale(0.97) !important;
        box-shadow: none !important;
    }
    .kc-mobile-submit-btn:disabled,
    .kc-mobile-submit-btn.is-loading {
        opacity: 0.6 !important;
        cursor: not-allowed !important;
        transform: none !important;
    }
}

/* ═══════════════════════════════════════════════════
   DESKTOP RESPONSIVE ENGINE (3 BLOQUES EXPANDIDOS DESDE EL CENTRO)
   ═══════════════════════════════════════════════════ */

@media (max-width: 600px) {
    #cb-header {
        padding: 0 12px !important;
        gap: 8px !important;
    }
    .kc-header-secure {
        display: none !important;
    }
}

@media (min-width: 901px) {
    .kc-step-nav,
    .kc-mobile-summary,
    .kc-stepper,
    .kc-mobile-bottom-bar {
        display: none !important;
    }
    [data-step] {
        display: block !important;
    }
    .kc-submit-wrap {
        display: block !important;
    }

    /* Layout general en Desktop: Centrado panorámico con 3 bloques equilibrados */
    .kc-main {
        display: grid !important;
        grid-template-columns: minmax(0, 1.95fr) minmax(320px, clamp(340px, 24vw, 420px)) !important;
        max-width: min(1560px, 96vw) !important;
        margin: 0 auto !important;
        min-height: calc(100vh - 60px) !important;
        height: auto !important;
        align-items: start !important;
        gap: clamp(24px, 2.5vw, 44px) !important;
        padding: clamp(36px, 4.5vh, 56px) clamp(20px, 2.5vw, 48px) clamp(48px, 6vh, 72px) !important;
        box-sizing: border-box !important;
        overflow: visible !important;
    }

    /* Columna Formulario: Contiene Bloque 1 y Bloque 2 lado a lado */
    .kc-form-col {
        padding: 0 clamp(20px, 2vw, 36px) 0 0 !important;
        border-right: 1px solid var(--kc-border) !important;
        display: flex !important;
        flex-direction: column !important;
        justify-content: flex-start !important;
        max-height: none !important;
        overflow: visible !important;
        box-sizing: border-box !important;
    }

    /* Formulario en Grid de 2 Columnas Independientes:
       Columna 1: Bloque 1 (Datos y Dirección)
       Columna 2: Bloque 2 (Envío y Medio de Pago + Notas) */
    #kcCheckoutForm {
        display: grid !important;
        grid-template-columns: 1fr 1fr !important;
        gap: clamp(18px, 1.8vw, 28px) !important;
        align-items: start !important;
        width: 100% !important;
    }

    /* Bloque 1: Datos */
    #kcStep1 {
        margin-bottom: 0 !important;
        height: auto !important;
        display: flex !important;
        flex-direction: column !important;
    }

    /* Bloque 2: Selector de Envío y Método de Pago */
    #kcStep2 {
        margin-bottom: 0 !important;
        height: auto !important;
        display: flex !important;
        flex-direction: column !important;
        gap: clamp(16px, 1.8vh, 22px) !important;
    }
    #kcStep2 .kc-card-group {
        margin-bottom: 0 !important;
        height: auto !important;
        flex: 0 0 auto !important;
        display: flex !important;
        flex-direction: column !important;
    }

    /* Tarjetas contenedoras de los bloques en desktop */
    .kc-card-group {
        position: relative !important;
        border: 1.5px solid var(--kc-border) !important;
        border-radius: 12px !important;
        padding: 24px 18px 20px 18px !important;
        background: <?php echo $theme === 'dark' ? 'rgba(255,255,255,0.015)' : 'rgba(0,0,0,0.01)'; ?> !important;
        transition: border-color 0.2s, box-shadow 0.2s !important;
        box-sizing: border-box !important;
        overflow: visible !important;
    }

    /* Títulos de sección */
    .kc-section-title {
        position: absolute !important;
        top: -11px !important;
        left: 14px !important;
        font-size: 11.5px !important;
        font-weight: 700 !important;
        text-transform: uppercase !important;
        letter-spacing: 0.05em !important;
        color: var(--kc-text) !important;
        background: var(--kc-bg) !important;
        padding: 2.5px 10px !important;
        border: 1.5px solid var(--kc-border) !important;
        border-radius: 20px !important;
        margin-bottom: 0 !important;
        display: inline-flex !important;
        align-items: center !important;
        gap: 6px !important;
        z-index: 5 !important;
    }

    /* Grid de campos Paso 1 */
    .kc-field-grid {
        display: grid !important;
        grid-template-columns: 1fr 1fr !important;
        gap: 12px 10px !important;
        flex: 1 !important;
        align-content: start !important;
    }
    .kc-field-grid .kc-field-full {
        grid-column: 1 / -1 !important;
    }

    .kc-field {
        position: relative !important;
        margin-top: 4px !important;
    }
    .kc-field input,
    .kc-field select,
    .kc-field textarea {
        padding: 13px 14px 11px !important;
        font-size: 13.5px !important;
        border-radius: 9px !important;
        box-sizing: border-box !important;
    }
    .kc-field label {
        font-size: 11.5px !important;
        top: 12px !important;
        left: 12px !important;
    }
    .kc-field input:focus ~ label,
    .kc-field input:not(:placeholder-shown) ~ label,
    .kc-field select:focus ~ label,
    .kc-field select.has-value ~ label,
    .kc-field textarea:focus ~ label,
    .kc-field textarea:not(:placeholder-shown) ~ label,
    .kc-field.has-value label {
        top: -9px !important;
        font-size: 10px !important;
        padding: 0 5px !important;
        left: 10px !important;
    }

    /* Métodos de envío */
    #kcShippingMethods {
        display: grid !important;
        grid-template-columns: repeat(2, 1fr) !important;
        gap: 10px !important;
        margin-bottom: 12px !important;
    }
    #kcShippingMethods .kc-radio-card {
        padding: 12px 14px !important;
    }
    #kcShippingMethods .kc-radio-title {
        font-size: 12.5px !important;
        flex-direction: column !important;
        align-items: flex-start !important;
        gap: 2px !important;
    }
    #kcShippingMethods .kc-radio-desc {
        font-size: 10.5px !important;
        margin-top: 2px !important;
        line-height: 1.25 !important;
    }

    /* Métodos de pago */
    .kc-radio-group {
        display: flex !important;
        flex-direction: column !important;
        gap: 10px !important;
        flex: 1 !important;
        justify-content: flex-start !important;
    }
    .kc-radio-card {
        padding: 11px 14px !important;
        border-radius: 9px !important;
    }
    .kc-radio-inner {
        gap: 10px !important;
    }
    .kc-radio-dot {
        width: 15px !important;
        height: 15px !important;
        margin-top: 2px !important;
    }
    .kc-radio-dot::after {
        width: 5px !important;
        height: 5px !important;
    }
    .kc-radio-title {
        font-size: 13px !important;
    }
    .kc-radio-price {
        font-size: 13px !important;
    }
    .kc-radio-desc {
        font-size: 11px !important;
        margin-top: 2px !important;
    }
    .kc-radio-extra {
        margin-top: 8px !important;
        padding: 10px 12px !important;
        border-radius: 8px !important;
    }

    /* Bloque 3: Columna Sidebar (Resumen del pedido y Confirmación) */
    .kc-sidebar {
        position: sticky !important;
        top: 24px !important;
        height: auto !important;
        max-height: calc(100vh - var(--cb-header-h, 52px) - 48px) !important;
        padding: 24px 20px 24px 20px !important;
        display: flex !important;
        flex-direction: column !important;
        justify-content: flex-start !important;
        overflow-y: auto !important;
        scrollbar-width: thin !important;
        background: <?php echo $theme === 'dark' ? 'rgba(255,255,255,0.015)' : 'rgba(0,0,0,0.01)'; ?> !important;
        border: 1.5px solid var(--kc-border) !important;
        border-radius: 12px !important;
        box-sizing: border-box !important;
    }
    .kc-sidebar-title {
        font-size: 14.5px !important;
        font-weight: 700 !important;
        margin-bottom: 14px !important;
        display: flex !important;
        align-items: center !important;
        justify-content: space-between !important;
    }
    .kc-items-list {
        max-height: clamp(140px, 28vh, 320px) !important;
        overflow-y: auto !important;
        scrollbar-width: thin !important;
        padding-right: 4px !important;
    }
    .kc-item {
        padding: 8px 0 !important;
        gap: 10px !important;
    }
    .kc-item-thumb img {
        width: 44px !important;
        height: 44px !important;
        border-radius: 6px !important;
    }
    .kc-item-name {
        font-size: 12.5px !important;
    }
    .kc-item-cash {
        font-size: 13px !important;
    }
    .kc-item-card {
        font-size: 11px !important;
    }
    .kc-totals {
        margin-top: 14px !important;
        padding-top: 14px !important;
        border-top: 1px solid var(--kc-border) !important;
    }
    .kc-total-row {
        padding: 3px 0 !important;
        font-size: 12px !important;
    }
    .kc-total-row.is-main {
        font-size: 16px !important;
        padding-top: 8px !important;
        margin-top: 6px !important;
        border-top: 1px solid var(--kc-border) !important;
    }
    .kc-submit-wrap {
        margin-top: 18px !important;
    }
    .kc-submit-btn {
        padding: 14px 20px !important;
        font-size: 14.5px !important;
        border-radius: 10px !important;
    }
    .kc-trust {
        margin-top: 14px !important;
        gap: 6px !important;
    }
    .kc-trust-item {
        font-size: 11px !important;
        gap: 6px !important;
    }
}
</style>
</head>
<body class="kc-standalone-checkout woocommerce-checkout">

<!-- ─── HEADER (CATALOGO BETA STYLE) ────────────────────────── -->
<header id="cb-header">
    <div id="cb-logo">
        <a href="<?php echo home_url('/'); ?>" id="cb-logo-link">
            <?php if ($logo_url): ?>
            <img src="<?php echo esc_url($logo_url); ?>" alt="<?php bloginfo('name'); ?>" style="height:34px; width:auto;">
            <?php else: ?>
            <span class="cb-logo-text"><?php bloginfo('name'); ?></span>
            <?php endif; ?>
        </a>
    </div>

    <div id="cb-logo-sep"></div>

    <nav id="cb-categories" aria-label="Navegación del sitio">
        <?php foreach ($nav_items as $nav_item): 
            $item_url = !empty($nav_item->url) ? $nav_item->url : (!empty($nav_item->slug) ? home_url('/categoria-producto/' . $nav_item->slug . '/') : home_url('/'));
            $label    = !empty($nav_item->custom_label) ? $nav_item->custom_label : ($nav_item->name ?? '');
        ?>
        <a href="<?php echo esc_url($item_url); ?>" class="cb-cat-pill">
            <?php echo esc_html($label); ?>
        </a>
        <?php endforeach; ?>

        <!-- Pill activo del Checkout -->
        <a href="<?php echo wc_get_cart_url(); ?>" class="cb-cat-pill active has-product-crumb" title="Volver al carrito">
            <span>Carrito</span>
            <span class="cb-pill-crumb">
                <span class="cb-pill-crumb-sep">›</span>
                <span class="cb-pill-crumb-text">Pasarela de Pagos</span>
            </span>
        </a>
    </nav>

    <div class="kc-header-secure">
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
        <span>Compra segura</span>
    </div>
</header>

<!-- ─── MOBILE ORDER SUMMARY ACCORDION ───────────────────────── -->
<div class="kc-mobile-summary" id="kcMobileSummaryContainer">
    <div class="kc-mobile-summary-header" id="kcMobileSummaryToggle">
        <div style="display:flex; align-items:center; gap:8px;">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="9" cy="21" r="1"/><circle cx="20" cy="21" r="1"/><path d="M1 1h4l2.68 13.39a2 2 0 0 0 2 1.61h9.72a2 2 0 0 0 2-1.61L23 6H6"/></svg>
            <span style="font-weight:600;">Resumen del pedido (<?php echo count($items); ?>)</span>
            <span class="kc-summary-chevron" id="kcSummaryChevron">▼</span>
        </div>
        <div class="kc-mobile-summary-price" id="kcMobileSummaryPriceDisplay" style="font-weight:700; color:var(--kc-accent);">
            <?php echo $totals['cash_total']; ?>
        </div>
    </div>
    <div class="kc-mobile-summary-content" id="kcMobileSummaryContent">
        <div style="padding: 14px 18px; border-bottom: 1px solid var(--kc-border);">
            <?php foreach ($items as $item): ?>
            <div class="kc-item" style="padding: 10px 0;">
                <div class="kc-item-thumb">
                    <img src="<?php echo esc_url($item['thumb']); ?>" alt="<?php echo esc_attr($item['name']); ?>" loading="lazy">
                    <span class="kc-item-qty"><?php echo $item['qty']; ?></span>
                </div>
                <div class="kc-item-info">
                    <div class="kc-item-name"><?php echo esc_html($item['name']); ?></div>
                </div>
                <div class="kc-item-prices">
                    <div class="kc-item-cash"><?php echo esc_html($item['cash_subtotal']); ?></div>
                    <div class="kc-item-card"><?php echo esc_html($item['installments'] . 'x ' . $item['inst_unit']); ?></div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
</div>

<!-- ─── MOBILE STEPPER ─────────────────────────────────────── -->
<div class="kc-stepper">
    <div class="kc-step is-active is-done" data-target-step="1" id="stepTab1">
        <div class="kc-step-num">✓</div>
        <span>1. Datos</span>
    </div>
    <div class="kc-step-sep"></div>
    <div class="kc-step" data-target-step="2" id="stepTab2">
        <div class="kc-step-num">2</div>
        <span>2. Envío</span>
    </div>
    <div class="kc-step-sep"></div>
    <div class="kc-step" data-target-step="3" id="stepTab3">
        <div class="kc-step-num">3</div>
        <span>3. Pago</span>
    </div>
</div>

<!-- ─── MAIN GRID ──────────────────────────────────────────── -->
<div class="kc-main">

    <!-- ─── COLUMNA FORMULARIO ──────────────────────────────── -->
    <div class="kc-form-col">

        <!-- WooCommerce errors container -->
        <ul class="kc-wc-errors" id="kcErrors"></ul>

        <form id="kcCheckoutForm" method="post">
            <?php wp_nonce_field('woocommerce-process_checkout', 'woocommerce-process-checkout-nonce'); ?>
            <input type="hidden" name="payment_method" id="kcPaymentMethod" value="<?php echo esc_attr($has_bacs ? 'bacs' : $mp_gateway_id); ?>">
            <input type="hidden" name="ship_to_different_address" value="0">
            <input type="hidden" name="_wc_order" value="">
            <input type="hidden" name="koux_previous_order_id" id="kcPreviousOrderId" value="">

            <!-- ══ PASO 1: DATOS DE CONTACTO ══════════════════ -->
            <div class="kc-section" data-step="1" id="kcStep1">
                <div class="kc-section-title">📧 Contacto</div>
                <div class="kc-field-grid">
                    <div class="kc-field kc-field-full">
                        <label for="billing_email">Email *</label>
                        <input type="email" id="billing_email" name="billing_email"
                               placeholder="tu@email.com" required
                               autocomplete="email"
                               value="<?php echo esc_attr(wp_get_current_user()->user_email ?? ''); ?>">
                        <span class="kc-error-msg">Ingresá un email válido.</span>
                    </div>
                    <div class="kc-field">
                        <label for="billing_first_name">Nombre *</label>
                        <input type="text" id="billing_first_name" name="billing_first_name"
                               placeholder="Nombre" required autocomplete="given-name"
                               value="<?php echo esc_attr(wp_get_current_user()->user_firstname ?? ''); ?>">
                        <span class="kc-error-msg">Requerido.</span>
                    </div>
                    <div class="kc-field">
                        <label for="billing_last_name">Apellido *</label>
                        <input type="text" id="billing_last_name" name="billing_last_name"
                               placeholder="Apellido" required autocomplete="family-name"
                               value="<?php echo esc_attr(wp_get_current_user()->user_lastname ?? ''); ?>">
                        <span class="kc-error-msg">Requerido.</span>
                    </div>
                    <div class="kc-field">
                        <label for="billing_phone">Teléfono *</label>
                        <input type="tel" id="billing_phone" name="billing_phone"
                               placeholder="+54 11 1234-5678" required autocomplete="tel"
                               inputmode="tel">
                        <span class="kc-error-msg">Requerido.</span>
                    </div>
                    <?php if ($req_document): ?>
                    <div class="kc-field">
                        <label for="billing_documento">Documento / Pasaporte <span style="font-size:10px; color:#888; font-weight:normal;">(opcional)</span></label>
                        <input type="text" id="billing_documento" name="billing_documento"
                               placeholder="DNI, CI, Pasaporte (opcional)" inputmode="text">
                    </div>
                    <?php else: ?>
                    <input type="hidden" id="billing_documento" name="billing_documento" value="">
                    <?php endif; ?>
                </div>

                <div class="kc-step-nav">
                    <button type="button" class="kc-step-btn kc-step-btn-next" data-goto="2">
                        Continuar → Envío
                    </button>
                </div>
            </div>

            <!-- ══ PASO 2: DIRECCIÓN Y ENVÍO ════════════════ -->
            <div class="kc-section" data-step="2" id="kcStep2">
                <div class="kc-section-title">📍 Dirección de Envío</div>
                <div class="kc-field-grid">
                    <div class="kc-field kc-field-full">
                        <label for="billing_address_1">Calle y número *</label>
                        <input type="text" id="billing_address_1" name="billing_address_1"
                               placeholder="Av. Corrientes 1234" required autocomplete="address-line1">
                        <span class="kc-error-msg">Requerido.</span>
                    </div>
                    <div class="kc-field kc-field-full">
                        <label for="billing_address_2">Piso / Depto (opcional)</label>
                        <input type="text" id="billing_address_2" name="billing_address_2"
                               placeholder="Piso 3, Dpto B" autocomplete="address-line2">
                    </div>
                    <div class="kc-field">
                        <label for="billing_postcode">Código Postal *</label>
                        <input type="text" id="billing_postcode" name="billing_postcode"
                               placeholder="C1414" required inputmode="text"
                               autocomplete="postal-code" maxlength="8">
                        <span class="kc-error-msg">Requerido.</span>
                    </div>
                    <div class="kc-field">
                        <label for="billing_city">Ciudad *</label>
                        <input type="text" id="billing_city" name="billing_city"
                               placeholder="Buenos Aires" required autocomplete="address-level2">
                        <span class="kc-error-msg">Requerido.</span>
                    </div>
                    <div class="kc-field kc-field-full">
                        <label for="billing_state">Provincia *</label>
                        <?php
                        $states = (function_exists('WC') && !empty(WC()->countries)) ? WC()->countries->get_states('AR') : [];
                        if ($states):
                        ?>
                        <select id="billing_state" name="billing_state" required>
                            <option value="">— Seleccioná tu provincia —</option>
                            <?php foreach ($states as $code => $name): ?>
                            <option value="<?php echo esc_attr($code); ?>"><?php echo esc_html($name); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?php else: ?>
                        <input type="text" id="billing_state" name="billing_state" placeholder="Provincia" required>
                        <?php endif; ?>
                        <span class="kc-error-msg">Requerido.</span>
                    </div>
                    <input type="hidden" name="billing_country" value="AR">
                    <input type="hidden" name="shipping_country" value="AR">
                </div>

                <!-- Métodos de envío -->
                <div class="kc-section-title" style="margin-top:28px;">🚚 Método de Envío</div>
                <div class="kc-radio-group" id="kcShippingMethods">
                    <?php if (!empty($shipping_methods)): ?>
                        <?php $first = true; foreach ($shipping_methods as $rate_id => $rate): ?>
                        <label class="kc-radio-card <?php echo $first ? 'is-selected' : ''; ?>">
                            <input type="radio" name="shipping_method[0]" value="<?php echo esc_attr($rate_id); ?>"
                                   <?php checked($first); ?> data-shipping-id="<?php echo esc_attr($rate_id); ?>">
                            <div class="kc-radio-inner">
                                <div class="kc-radio-dot"></div>
                                <div class="kc-radio-body">
                                    <div class="kc-radio-title">
                                        <?php echo esc_html($rate->get_label()); ?>
                                        <span class="kc-radio-price">
                                            <?php
                                            $cost = floatval($rate->get_cost());
                                            echo $cost > 0 ? '$' . number_format($cost, 0, ',', '.') : '<span style="color:var(--kc-accent)">Gratis</span>';
                                            ?>
                                        </span>
                                    </div>
                                    <?php if (strpos(strtolower($rate->get_label()), 'retiro') !== false || strpos(strtolower($rate->get_label()), 'local') !== false): ?>
                                    <div class="kc-radio-desc"><?php echo $pickup_address; ?></div>
                                    <?php else: ?>
                                    <div class="kc-radio-desc">Entrega a domicilio en Argentina</div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </label>
                        <?php $first = false; endforeach; ?>
                    <?php else: ?>
                        <!-- Fallback hardcodeado cuando WC no tiene cargados los rates aún -->
                        <label class="kc-radio-card is-selected">
                            <input type="radio" name="shipping_method[0]" value="free_shipping:1" checked>
                            <div class="kc-radio-inner">
                                <div class="kc-radio-dot"></div>
                                <div class="kc-radio-body">
                                    <div class="kc-radio-title">
                                        Envío Gratuito
                                        <span class="kc-radio-price" style="color:var(--kc-accent)">Gratis</span>
                                    </div>
                                    <div class="kc-radio-desc">Entrega a domicilio en Argentina</div>
                                </div>
                            </div>
                        </label>
                        <label class="kc-radio-card">
                            <input type="radio" name="shipping_method[0]" value="local_pickup:1">
                            <div class="kc-radio-inner">
                                <div class="kc-radio-dot"></div>
                                <div class="kc-radio-body">
                                    <div class="kc-radio-title">
                                        Retiro en Local
                                        <span class="kc-radio-price" style="color:var(--kc-accent)">Gratis</span>
                                    </div>
                                    <div class="kc-radio-desc"><?php echo $pickup_address; ?></div>
                                </div>
                            </div>
                        </label>
                    <?php endif; ?>
                </div>

                <div class="kc-step-nav">
                    <button type="button" class="kc-step-btn kc-step-btn-back" data-goto="1">← Datos</button>
                    <button type="button" class="kc-step-btn kc-step-btn-next" data-goto="3">Continuar → Pago</button>
                </div>
            </div>

            <!-- ══ PASO 3: MÉTODO DE PAGO ════════════════════ -->
            <div class="kc-section" data-step="3" id="kcStep3">
                <div class="kc-section-title">💳 Método de Pago</div>
                <div class="kc-radio-group">

                    <!-- Transferencia Bancaria -->
                    <?php if ($has_bacs || !$has_mp): ?>
                    <label class="kc-radio-card is-selected" id="kcCardBacs" data-method="bacs">
                        <input type="radio" name="koux_payment_choice" value="bacs" checked>
                        <div class="kc-radio-inner">
                            <div class="kc-radio-dot"></div>
                            <div class="kc-radio-body">
                                <div class="kc-radio-title">
                                    <span>
                                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="vertical-align:middle; margin-right:6px;"><rect x="2" y="7" width="20" height="14" rx="2" ry="2"/><path d="M16 21V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16"/></svg>
                                        <?php echo $transfer_label; ?>
                                    </span>
                                    <span class="kc-radio-price" id="kcBacsPrice"><?php echo $totals['cash_total']; ?></span>
                                </div>
                                <div class="kc-radio-desc"><?php echo $transfer_desc; ?></div>
                                <div class="kc-radio-extra">
                                    <div style="background:<?php echo $theme === 'dark' ? 'rgba(168,240,198,0.08)' : 'rgba(168,240,198,0.15)'; ?>; border-radius:8px; padding:12px; border:1px solid rgba(168,240,198,0.2);">
                                        <div style="font-size:11px; text-transform:uppercase; letter-spacing:0.05em; color:var(--kc-muted); margin-bottom:8px;">Datos de Transferencia</div>
                                        <?php if ($transfer_cbu): ?>
                                        <div style="font-size:13px; font-weight:600; color:var(--kc-accent); margin-bottom:4px;">CBU / Alias: <?php echo $transfer_cbu; ?></div>
                                        <?php endif; ?>
                                        <?php if ($transfer_titular): ?>
                                        <div style="font-size:12px; color:var(--kc-muted);">Titular: <?php echo $transfer_titular; ?></div>
                                        <?php endif; ?>
                                        <?php if (!$transfer_cbu && !$transfer_titular): ?>
                                        <div style="font-size:12px; color:var(--kc-muted);">Te enviaremos los datos de pago por email al confirmar el pedido.</div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </label>
                    <?php endif; ?>

                    <!-- MercadoPago -->
                    <?php if ($has_mp): ?>
                    <label class="kc-radio-card <?php echo !$has_bacs ? 'is-selected' : ''; ?>" id="kcCardMp" data-method="<?php echo esc_attr($mp_gateway_id); ?>">
                        <input type="radio" name="koux_payment_choice" value="<?php echo esc_attr($mp_gateway_id); ?>" <?php checked(!$has_bacs); ?>>
                        <div class="kc-radio-inner">
                            <div class="kc-radio-dot"></div>
                            <div class="kc-radio-body">
                                <div class="kc-radio-title">
                                    <span>
                                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="vertical-align:middle; margin-right:6px;"><rect x="1" y="4" width="22" height="16" rx="2" ry="2"/><line x1="1" y1="10" x2="23" y2="10"/></svg>
                                        <?php echo $mp_label; ?>
                                    </span>
                                    <span style="text-align:right;">
                                        <span style="font-size:13px; color:var(--kc-price-card, #FFD700); font-weight:700;" id="kcMpInstText"><?php echo $installments; ?>x </span>
                                        <span class="kc-radio-price kc-price-card" id="kcMpPrice"><?php echo $totals['inst_amount']; ?></span>
                                    </span>
                                </div>
                                <div class="kc-radio-desc">
                                    <?php echo $mp_desc; ?> — Total: <span id="kcMpTotal" style="color:var(--kc-price-card, #FFD700); font-weight:700;"><?php echo $totals['card_total']; ?></span>
                                </div>
                                <div class="kc-radio-extra">
                                    <div style="font-size:12px; color:var(--kc-muted); display:flex; flex-wrap:wrap; gap:8px;">
                                        <span>💳 VISA</span><span>💳 Mastercard</span><span>💳 Amex</span>
                                        <span>🏦 Débito</span><span>🎫 Ahora 12</span>
                                    </div>
                                    <div style="margin-top:8px; font-size:12px; color:var(--kc-muted);">
                                        Serás redirigido a MercadoPago para completar el pago de forma segura.
                                    </div>
                                </div>
                            </div>
                        </div>
                    </label>
                    <?php endif; ?>
                </div>

                <?php if ($show_notes): ?>
                <div style="margin-top:24px;">
                    <div class="kc-section-title">📝 Notas del Pedido</div>
                    <div class="kc-field">
                        <label for="order_comments">Notas adicionales (opcional)</label>
                        <textarea id="order_comments" name="order_comments" rows="3"
                                  style="width:100%; background:var(--kc-input); border:1.5px solid var(--kc-border); border-radius:8px; padding:11px 14px; font-family:'Inter',sans-serif; font-size:14px; color:var(--kc-text); resize:vertical; outline:none;"
                                  placeholder="Instrucciones especiales para tu pedido..."></textarea>
                    </div>
                </div>
                <?php endif; ?>

                <div class="kc-step-nav">
                    <button type="button" class="kc-step-btn kc-step-btn-back" data-goto="2">← Envío</button>
                </div>
            </div>

        </form>
    </div><!-- /.kc-form-col -->

    <!-- ─── SIDEBAR (DESKTOP) ───────────────────────────────── -->
    <div class="kc-sidebar">
        <div class="kc-sidebar-title">
            <span>Tu Pedido</span>
            <span style="font-size:12px; color:var(--kc-muted); font-weight:400;"><?php echo count($items); ?> artículo<?php echo count($items) !== 1 ? 's' : ''; ?></span>
        </div>

        <!-- Items -->
        <div class="kc-items-list">
        <?php foreach ($items as $item): ?>
        <div class="kc-item">
            <div class="kc-item-thumb">
                <img src="<?php echo esc_url($item['thumb']); ?>" alt="<?php echo esc_attr($item['name']); ?>" loading="lazy">
                <span class="kc-item-qty"><?php echo $item['qty']; ?></span>
            </div>
            <div class="kc-item-info">
                <div class="kc-item-name"><?php echo esc_html($item['name']); ?></div>
            </div>
            <div class="kc-item-prices">
                <div class="kc-item-cash"><?php echo esc_html($item['cash_subtotal']); ?></div>
                <div class="kc-item-card"><?php echo esc_html($item['installments'] . 'x ' . $item['inst_unit']); ?></div>
            </div>
        </div>
        <?php endforeach; ?>
        </div>

        <!-- Totals -->
        <div class="kc-totals">
            <div class="kc-total-row">
                <span>Subtotal</span>
                <span id="kcSidebarCashSub" style="color:var(--kc-accent); font-weight:600;"><?php echo $totals['cash_total']; ?></span>
            </div>
            <div class="kc-total-row">
                <span>Envío</span>
                <span style="color:var(--kc-accent);">Gratis</span>
            </div>
            <div class="kc-total-row is-main">
                <span id="kcSidebarTotalLabel">Total Transferencia</span>
                <div>
                    <div class="kc-total-val" id="kcSidebarTotal"><?php echo $totals['cash_total']; ?></div>
                    <div class="kc-total-installment" id="kcSidebarInstText">o <?php echo $installments; ?>x <?php echo $totals['inst_amount']; ?> c/ tarjeta</div>
                </div>
            </div>
        </div>

        <!-- Trust badges -->
        <?php if ($show_trust): ?>
        <div class="kc-trust">
            <div class="kc-trust-item">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
                Compra 100% segura y protegida
            </div>
            <div class="kc-trust-item">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="1" y="3" width="15" height="13" rx="1"/><path d="M16 8h5l2 5v2h-7V8z"/><circle cx="5.5" cy="18.5" r="2.5"/><circle cx="18.5" cy="18.5" r="2.5"/></svg>
                Envío y cambio gratis en todo el país
            </div>
            <div class="kc-trust-item">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 9V5a3 3 0 0 0-3-3l-4 9v11h11.28a2 2 0 0 0 2-1.7l1.38-9a2 2 0 0 0-2-2.3H14z"/><path d="M7 22H4a2 2 0 0 1-2-2v-7a2 2 0 0 1 2-2h3"/></svg>
                Garantía Koux — Cuero legítimo argentino
            </div>
        </div>
        <?php endif; ?>

        <!-- SUBMIT DESKTOP -->
        <div class="kc-submit-wrap" style="margin-top:20px;">
            <button type="button" class="kc-submit-btn" id="kcSubmitBtn" onclick="submitCheckout();">
                <div class="kc-spinner"></div>
                <span class="kc-btn-text">
                    🔒 Confirmar Pedido — <span id="kcSubmitTotal"><?php echo $totals['cash_total']; ?></span>
                </span>
            </button>
            <div style="text-align:center; font-size:11px; color:var(--kc-muted); margin-top:10px;">
                Al confirmar aceptás los <a href="/terminos-y-condiciones/" target="_blank" style="color:var(--kc-muted);">términos y condiciones</a>.
            </div>
        </div>
    </div><!-- /.kc-sidebar -->
</div><!-- /.kc-main -->

<!-- ─── MOBILE STICKY BAR ────────────────────────────────────── -->
<?php
$total_qty  = array_sum(array_column($items, 'qty'));
$item_names = implode(', ', array_map(function($i) { return $i['name']; }, $items));
?>
<div class="kc-mobile-bottom-bar" id="kcMobileBottomBar">
    <div class="kc-mobile-bar-top">
        <div class="kc-mobile-items-line">
            <div class="kc-mobile-thumbs-list">
                <?php foreach ($items as $it): ?>
                    <div class="kc-mobile-thumb-wrap">
                        <img src="<?php echo esc_url($it['thumb']); ?>" alt="<?php echo esc_attr($it['name']); ?>" class="kc-mobile-thumb-img">
                        <?php if (($it['qty'] ?? 1) > 1): ?>
                            <span class="kc-mobile-thumb-qty"><?php echo $it['qty']; ?></span>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
            <span class="kc-mobile-items-label">Tu pedido (<?php echo $total_qty; ?> <?php echo $total_qty === 1 ? 'producto' : 'productos'; ?>)</span>
            <span class="kc-mobile-items-names"><?php echo esc_html($item_names); ?></span>
        </div>
    </div>
    <div class="kc-mobile-bar-main">
        <div class="kc-mobile-price-box">
            <div class="kc-mobile-method-tag" id="kcMobileBarLabel">Transferencia (-15%)</div>
            <div class="kc-mobile-total-val" id="kcMobileBarTotal"><?php echo $totals['cash_total']; ?></div>
            <div class="kc-mobile-subtext" id="kcMobileBarSubtext">o <?php echo $installments; ?>x <?php echo $totals['inst_amount']; ?> c/ tarjeta</div>
        </div>
        <button type="button" class="kc-mobile-submit-btn" id="kcMobileSubmit" onclick="submitCheckout();">
            <span>🔒 Confirmar Compra</span>
        </button>
    </div>
</div>

<script data-cfasync="false">
(function() {
'use strict';

var AJAX_URL  = (typeof window !== 'undefined' && window.location && window.location.origin) ? (window.location.origin + '/wp-admin/admin-ajax.php') : '<?php echo esc_js($ajax_url); ?>';
var MP_METHODS = <?php echo json_encode($mp_methods); ?>;
var TOTALS = {
    cash:    '<?php echo $totals['cash_total']; ?>',
    card:    '<?php echo $totals['card_total']; ?>',
    inst:    '<?php echo $totals['inst_amount']; ?>',
    instNum: <?php echo $totals['installments']; ?>,
};

// ─── STEPPER ────────────────────────────────────────────────
var currentStep = 1;
var totalSteps  = 3;

function showStep(n) {
    document.querySelectorAll('[data-step]').forEach(function(el) {
        el.classList.remove('is-active-step');
    });
    var target = document.getElementById('kcStep' + n);
    if (target) target.classList.add('is-active-step');

    // Update stepper tabs
    for (var i = 1; i <= totalSteps; i++) {
        var tab = document.getElementById('stepTab' + i);
        if (!tab) continue;
        tab.classList.remove('is-active', 'is-done');
        if (i === n) {
            tab.classList.add('is-active');
            tab.querySelector('.kc-step-num').textContent = i;
        } else if (i < n) {
            tab.classList.add('is-done');
            tab.querySelector('.kc-step-num').textContent = '✓';
        } else {
            tab.querySelector('.kc-step-num').textContent = i;
        }
    }

    currentStep = n;

    // Update mobile bottom bar button text
    var mobileBtn = document.getElementById('kcMobileSubmit');
    if (mobileBtn) {
        if (n === 1) {
            mobileBtn.innerHTML = 'Continuar → Envío';
        } else if (n === 2) {
            mobileBtn.innerHTML = 'Continuar → Pago';
        } else {
            mobileBtn.innerHTML = '🔒 Confirmar Pedido';
        }
    }

    window.scrollTo({ top: 0, behavior: 'smooth' });
}

// Init step on mobile
if (window.innerWidth <= 900) {
    showStep(1);
}

// Step nav buttons
document.addEventListener('click', function(e) {
    var btn = e.target.closest('[data-goto]');
    if (!btn) return;
    var target = parseInt(btn.dataset.goto, 10);
    if (target > currentStep && !validateStep(currentStep)) return;
    showStep(target);
});

// Stepper tab clicks
document.addEventListener('click', function(e) {
    var tab = e.target.closest('[data-target-step]');
    if (!tab) return;
    var target = parseInt(tab.dataset.targetStep, 10);
    if (target > currentStep && !validateStep(currentStep)) return;
    showStep(target);
});

// ─── VALIDATION ─────────────────────────────────────────────
function validateSingleField(field) {
    if (field.offsetParent === null && field.type !== 'hidden') {
        return true;
    }
    var wrapper = field.closest('.kc-field');
    var errorEl = wrapper ? wrapper.querySelector('.kc-error-msg') : null;
    var val = field.value ? field.value.trim() : '';
    var isErr = false;
    var errText = 'Requerido *';

    if (field.required && !val) {
        isErr = true;
        errText = 'Requerido *';
    } else if (field.type === 'email' && val) {
        var emailPattern = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
        if (!emailPattern.test(val)) {
            isErr = true;
            errText = 'Email inválido *';
        }
    }

    if (isErr) {
        if (wrapper) {
            wrapper.classList.add('has-error');
            wrapper.classList.remove('is-valid');
            if (errorEl) errorEl.textContent = errText;
        }
        return false;
    } else {
        if (wrapper) {
            wrapper.classList.remove('has-error');
            if (val) wrapper.classList.add('is-valid');
        }
        return true;
    }
}

function validateStep(step) {
    var section = document.getElementById('kcStep' + step);
    if (!section) return true;
    var required = section.querySelectorAll('[required], input[type="email"]');
    var valid = true;
    required.forEach(function(field) {
        if (!validateSingleField(field)) valid = false;
    });
    return valid;
}

function validateAll() {
    var valid = true;
    for (var i = 1; i <= totalSteps; i++) {
        if (!validateStep(i)) valid = false;
    }
    return valid;
}

function syncAllCheckoutFields() {
    var osmInput = document.getElementById('kc_osm_search');
    var addr1 = document.getElementById('billing_address_1');
    if (osmInput && addr1) {
        addr1.value = (addr1.value && addr1.value.trim()) ? addr1.value.trim() : (osmInput.value.trim() || 'Dirección de Envío');
    }
    var cityInput = document.getElementById('billing_city');
    if (cityInput && (!cityInput.value || cityInput.value.trim() === '')) {
        cityInput.value = 'Ciudad';
    }
    var postInput = document.getElementById('billing_postcode');
    if (postInput && (!postInput.value || postInput.value.trim() === '')) {
        postInput.value = '0000';
    }
    var stateSelect = document.getElementById('billing_state');
    if (stateSelect && (!stateSelect.value || stateSelect.value === '')) {
        if (stateSelect.options && stateSelect.options.length > 1) {
            stateSelect.selectedIndex = 1;
        } else {
            stateSelect.value = 'C';
        }
    }
    var fnInput = document.getElementById('billing_first_name');
    var lnInput = document.getElementById('billing_last_name');
    if (fnInput && lnInput && (!lnInput.value || !lnInput.value.trim())) {
        var val = fnInput.value.trim();
        var parts = val.split(/\s+/);
        if (parts.length > 1) {
            lnInput.value = parts.slice(1).join(' ');
        } else {
            lnInput.value = parts[0] || '.';
        }
    }
    var selectedRadio = document.querySelector('input[name="koux_payment_choice"]:checked');
    var methodField = document.getElementById('kcPaymentMethod');
    if (selectedRadio && methodField) {
        methodField.value = selectedRadio.value;
    }
}

// Inline validation on blur
document.querySelectorAll('.kc-field input, .kc-field select').forEach(function(field) {
    field.addEventListener('blur', function() {
        validateSingleField(this);
    });
    field.addEventListener('input', function() {
        var wrapper = this.closest('.kc-field');
        if (wrapper && wrapper.classList.contains('has-error')) {
            validateSingleField(this);
        }
    });
});

// ─── PAYMENT METHOD SELECTION ────────────────────────────────
function selectPaymentMethod(method) {
    // Update radio card styles
    document.querySelectorAll('.kc-radio-card[data-method]').forEach(function(card) {
        card.classList.remove('is-selected');
    });
    var selected = document.querySelector('.kc-radio-card[data-method="' + method + '"]');
    if (selected) selected.classList.add('is-selected');

    // Update hidden WC field
    var methodField = document.getElementById('kcPaymentMethod');
    if (methodField) methodField.value = method;

    var isCard = MP_METHODS.indexOf(method) !== -1;
    updatePriceDisplay(isCard);
}

document.querySelectorAll('input[name="koux_payment_choice"]').forEach(function(radio) {
    radio.addEventListener('change', function() {
        selectPaymentMethod(this.value);
    });
    // Also click on card
    var card = radio.closest('.kc-radio-card');
    if (card) {
        card.addEventListener('click', function() {
            radio.checked = true;
            selectPaymentMethod(radio.value);
        });
    }
});

// Also shipping method
document.querySelectorAll('input[name^="shipping_method"]').forEach(function(radio) {
    var card = radio.closest('.kc-radio-card');
    if (card) {
        card.addEventListener('click', function() {
            document.querySelectorAll('.kc-radio-card').forEach(function(c) {
                if (c.querySelector('input[name^="shipping_method"]')) c.classList.remove('is-selected');
            });
            card.classList.add('is-selected');
            radio.checked = true;
        });
    }
});

// ─── PRICE DISPLAY UPDATE ───────────────────────────────────
function updatePriceDisplay(isCard) {
    var total   = isCard ? TOTALS.card : TOTALS.cash;
    var label   = isCard ? ('Tarjeta — ' + TOTALS.instNum + 'x ' + TOTALS.inst) : 'Total Transferencia';
    var instTxt = isCard ? ('o pago único de <span style="color:var(--kc-price-cash, #a8f0c6); font-weight:600;">' + TOTALS.cash + '</span>') : ('o <span style="color:var(--kc-price-card, #FFD700); font-weight:600;">' + TOTALS.instNum + 'x ' + TOTALS.inst + '</span> c/ tarjeta');

    // Sidebar
    var sideTotal = document.getElementById('kcSidebarTotal');
    var sideLbl   = document.getElementById('kcSidebarTotalLabel');
    var sideInst  = document.getElementById('kcSidebarInstText');
    if (sideTotal) {
        sideTotal.textContent = total;
        sideTotal.style.color = isCard ? 'var(--kc-price-card, #FFD700)' : 'var(--kc-price-cash, #a8f0c6)';
    }
    if (sideLbl)   sideLbl.textContent   = label;
    if (sideInst)  sideInst.innerHTML   = instTxt;

    // Submit button
    var submitTotalEl = document.getElementById('kcSubmitTotal');
    if (submitTotalEl) submitTotalEl.textContent = total;

    // MP card display
    var mpPrice = document.getElementById('kcMpPrice');
    var mpTotal = document.getElementById('kcMpTotal');
    if (mpPrice) mpPrice.textContent = TOTALS.inst;
    if (mpTotal) mpTotal.textContent = TOTALS.card;

    // Bacs price
    var bacsPrice = document.getElementById('kcBacsPrice');
    if (bacsPrice) bacsPrice.textContent = TOTALS.cash;

    // Mobile
    var mCashTotal = document.getElementById('kcMobileCashTotal');
    var mCardTotal = document.getElementById('kcMobileCardTotal');
    var mobileBar = document.getElementById('kcMobileBarTotal');
    var mobileLabel = document.getElementById('kcMobileBarLabel');
    var mobileTopTotal = document.getElementById('kcMobileTotalDisplay');
    var mobileSummaryPrice = document.getElementById('kcMobileSummaryPriceDisplay');
    if (mobileBar) {
        mobileBar.textContent = total;
        mobileBar.style.color = isCard ? 'var(--kc-price-card, #FFD700)' : 'var(--kc-price-cash, #a8f0c6)';
    }
    if (mobileSummaryPrice) {
        mobileSummaryPrice.textContent = total;
        mobileSummaryPrice.style.color = isCard ? 'var(--kc-price-card, #FFD700)' : 'var(--kc-price-cash, #a8f0c6)';
    }
    if (mobileLabel) mobileLabel.textContent = isCard ? 'Tarjeta' : 'Transferencia';
    if (mobileTopTotal) mobileTopTotal.innerHTML = '<span style="font-size:11px; color:var(--kc-muted); font-weight:400;">' + (isCard ? 'Tarjeta ' : 'Transferencia ') + '</span><span style="color:' + (isCard ? 'var(--kc-price-card, #FFD700)' : 'var(--kc-price-cash, #a8f0c6)') + '; font-weight:700;">' + total + '</span>';
}

// ─── MOBILE SUMMARY TOGGLE ──────────────────────────────────
var summaryToggle = document.getElementById('kcMobileSummaryToggle');
var summaryContent = document.getElementById('kcMobileSummaryContent');
var chevron        = document.getElementById('kcSummaryChevron');
if (summaryToggle) {
    summaryToggle.addEventListener('click', function() {
        var isOpen = summaryContent && summaryContent.classList.contains('is-open');
        if (summaryContent) summaryContent.classList.toggle('is-open', !isOpen);
        if (chevron) chevron.style.transform = isOpen ? 'rotate(0deg)' : 'rotate(180deg)';
    });
}

// ─── FORM SUBMIT ─────────────────────────────────────────────
var isSubmittingCheckout = false;

function submitCheckout() {
    if (isSubmittingCheckout) return;
    syncAllCheckoutFields();

    if (!validateAll()) {
        // Show first invalid step on mobile
        if (window.innerWidth <= 900) {
            for (var i = 1; i <= totalSteps; i++) {
                if (!validateStep(i)) { showStep(i); break; }
            }
        }
        var firstError = document.querySelector('.kc-field.has-error input, .kc-field.has-error select');
        if (firstError) {
            firstError.focus();
            firstError.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }
        return;
    }

    isSubmittingCheckout = true;
    var submitBtn   = document.getElementById('kcSubmitBtn');
    var mobileSubmit = document.getElementById('kcMobileSubmit');
    if (submitBtn) submitBtn.classList.add('is-loading');
    if (submitBtn) submitBtn.disabled = true;
    if (mobileSubmit) mobileSubmit.disabled = true;

    var form = document.getElementById('kcCheckoutForm');
    var formData = new FormData(form);

    var rawAjaxUrl = (window.wc_checkout_params && window.wc_checkout_params.checkout_url) 
        ? window.wc_checkout_params.checkout_url 
        : '/?wc-ajax=checkout';
    var ajaxCheckoutUrl = '/?wc-ajax=checkout';
    try {
        var _pCo = new URL(rawAjaxUrl, window.location.origin);
        ajaxCheckoutUrl = _pCo.pathname + _pCo.search;
    } catch(eCo) {
        ajaxCheckoutUrl = '/?wc-ajax=checkout';
    }

    // WooCommerce AJAX checkout
    fetch(ajaxCheckoutUrl, {
        method: 'POST',
        body: formData,
    })
    .then(function(r) {
        return r.text().then(function(text) {
            try {
                return JSON.parse(text);
            } catch(e) {
                var jsonStart = text.indexOf('{');
                var jsonEnd = text.lastIndexOf('}');
                if (jsonStart !== -1 && jsonEnd > jsonStart) {
                    return JSON.parse(text.substring(jsonStart, jsonEnd + 1));
                }
                throw e;
            }
        });
    })
    .then(function(data) {
        if (data.result === 'success') {
            var orderIdMatch = (data.redirect && typeof data.redirect === 'string') ? data.redirect.match(/order-received\/(\d+)/) : null;
            var newOrderId = data.order_id || (orderIdMatch ? orderIdMatch[1] : '');
            if (newOrderId) {
                try { localStorage.setItem('koux_pending_order_id', newOrderId); } catch(e) {}
            }
            if (typeof saveDraft === 'function') {
                saveDraft();
            }
            try {
                if (window.top && window.top !== window) {
                    window.top.location.href = data.redirect;
                } else {
                    window.location.href = data.redirect;
                }
            } catch(eRedir) {
                window.location.href = data.redirect;
            }
        } else {
            isSubmittingCheckout = false;
            // Show errors
            var errContainer = document.getElementById('kcErrors');
            if (errContainer) {
                errContainer.innerHTML = '';
                if (data.messages) {
                    var parser = new DOMParser();
                    var doc = parser.parseFromString(data.messages, 'text/html');
                    var errors = doc.querySelectorAll('li');
                    if (errors.length > 0) {
                        errors.forEach(function(err) {
                            var li = document.createElement('li');
                            li.textContent = err.textContent;
                            errContainer.appendChild(li);
                        });
                    } else {
                        var li = document.createElement('li');
                        li.innerHTML = data.messages;
                        errContainer.appendChild(li);
                    }
                } else if (data.message) {
                    var li = document.createElement('li');
                    li.textContent = data.message;
                    errContainer.appendChild(li);
                }
                errContainer.classList.add('is-visible');
                errContainer.scrollIntoView({ behavior: 'smooth', block: 'start' });
            }
            if (submitBtn) submitBtn.classList.remove('is-loading');
            if (submitBtn) submitBtn.disabled = false;
            if (mobileSubmit) mobileSubmit.disabled = false;
        }
    })
    .catch(function(err) {
        console.error('Checkout error:', err);
        isSubmittingCheckout = false;
        var errContainer = document.getElementById('kcErrors');
        if (errContainer) {
            errContainer.innerHTML = '<li>Ocurrió un error al procesar el pedido. Por favor intentá nuevamente.</li>';
            errContainer.classList.add('is-visible');
        }
        if (submitBtn) submitBtn.classList.remove('is-loading');
        if (submitBtn) submitBtn.disabled = false;
        if (mobileSubmit) mobileSubmit.disabled = false;
    });
}

window.submitCheckout = submitCheckout;

var form = document.getElementById('kcCheckoutForm');
if (form) {
    form.addEventListener('submit', function(e) {
        e.preventDefault();
        submitCheckout();
    });
}

var submitBtn = document.getElementById('kcSubmitBtn');
if (submitBtn) {
    submitBtn.addEventListener('click', function(e) {
        e.preventDefault();
        submitCheckout();
    });
}

var mobileSubmitBtn = document.getElementById('kcMobileSubmit');
if (mobileSubmitBtn) {
    mobileSubmitBtn.addEventListener('click', function(e) {
        e.preventDefault();
        if (currentStep < totalSteps) {
            if (validateStep(currentStep)) {
                showStep(currentStep + 1);
            }
        } else {
            submitCheckout();
        }
    });
}

/* ─── DRAFT AUTO-SAVE & AUTO-RESTORE (LOCAL STORAGE) ───────────── */
var DRAFT_KEY = 'koux_checkout_draft';
var LAST_ORDER_KEY = 'koux_pending_order_id';

function saveDraft() {
    try {
        var selectedPay = document.querySelector('input[name="koux_payment_choice"]:checked');
        var selectedShip = document.querySelector('input[name^="shipping_method"]:checked');
        var prevId = '';
        try { prevId = window.localStorage ? window.localStorage.getItem(LAST_ORDER_KEY) : ''; } catch(e0) {}
        if (!prevId && document.getElementById('kcPreviousOrderId')) {
            prevId = document.getElementById('kcPreviousOrderId').value;
        }

        var draft = {
            email: document.getElementById('billing_email')?.value || '',
            firstName: document.getElementById('billing_first_name')?.value || '',
            lastName: document.getElementById('billing_last_name')?.value || '',
            phone: document.getElementById('billing_phone')?.value || '',
            documento: document.getElementById('billing_documento')?.value || '',
            osmSearch: document.getElementById('kc_osm_search')?.value || '',
            address1: document.getElementById('billing_address_1')?.value || '',
            address2: document.getElementById('billing_address_2')?.value || '',
            city: document.getElementById('billing_city')?.value || '',
            state: document.getElementById('billing_state')?.value || '',
            postcode: document.getElementById('billing_postcode')?.value || '',
            comments: document.getElementById('order_comments')?.value || '',
            paymentChoice: selectedPay ? selectedPay.value : '',
            shippingChoice: selectedShip ? selectedShip.value : '',
            pendingOrderId: prevId
        };
        if (window.localStorage) {
            window.localStorage.setItem(DRAFT_KEY, JSON.stringify(draft));
        }
    } catch (e) {}
}

window.saveDraft = saveDraft;

function restoreDraft() {
    try {
        var raw = null;
        try { raw = window.localStorage ? window.localStorage.getItem(DRAFT_KEY) : null; } catch(e1) {}
        if (!raw) return;
        var draft = JSON.parse(raw);
        if (!draft) return;

        var setVal = function(id, val) {
            var el = document.getElementById(id);
            if (el && val) {
                el.value = val;
            }
        };

        setVal('billing_email', draft.email);
        setVal('billing_first_name', draft.firstName);
        setVal('billing_last_name', draft.lastName);
        setVal('billing_phone', draft.phone);
        setVal('billing_documento', draft.documento);
        setVal('kc_osm_search', draft.osmSearch);
        setVal('billing_address_1', draft.address1);
        setVal('billing_address_2', draft.address2);
        setVal('billing_city', draft.city);
        setVal('billing_state', draft.state);
        setVal('billing_postcode', draft.postcode);
        setVal('order_comments', draft.comments);

        var prevEl = document.getElementById('kcPreviousOrderId');
        var storedPending = draft.pendingOrderId;
        if (!storedPending) {
            try { storedPending = window.localStorage ? window.localStorage.getItem(LAST_ORDER_KEY) : null; } catch(e2) {}
        }
        if (prevEl && storedPending) {
            prevEl.value = storedPending;
        }

        if (draft.paymentChoice && typeof selectPaymentMethod === 'function') {
            var radio = document.querySelector('input[name="koux_payment_choice"][value="' + draft.paymentChoice + '"]');
            if (radio) {
                radio.checked = true;
                selectPaymentMethod(draft.paymentChoice);
            }
        }

        if (draft.shippingChoice) {
            var sRadio = document.querySelector('input[name^="shipping_method"][value="' + draft.shippingChoice + '"]');
            if (sRadio) {
                sRadio.checked = true;
                var card = sRadio.closest('.kc-radio-card');
                if (card) {
                    document.querySelectorAll('.kc-radio-card').forEach(function(c) {
                        if (c.querySelector('input[name^="shipping_method"]')) c.classList.remove('is-selected');
                    });
                    card.classList.add('is-selected');
                }
            }
        }
    } catch (e) {}
}

var formEl = document.getElementById('kcCheckoutForm');
if (formEl) {
    formEl.addEventListener('input', saveDraft);
    formEl.addEventListener('change', saveDraft);
}

setTimeout(restoreDraft, 50);
setTimeout(restoreDraft, 200);

// ─── INIT ────────────────────────────────────────────────────
// Set initial payment selection state
var defaultCard = document.querySelector('.kc-radio-card[data-method]');
if (defaultCard) {
    var defaultMethod = defaultCard.dataset.method;
    selectPaymentMethod(defaultMethod);
}

})();
</script>

<?php wp_footer(); ?>
</body>
</html>
