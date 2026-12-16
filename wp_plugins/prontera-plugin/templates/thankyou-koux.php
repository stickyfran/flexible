<?php
/**
 * KouxCheckout — Thank You page template.
 * Muestra la confirmación del pedido con instrucciones específicas por método de pago.
 */
if (!defined('ABSPATH')) { exit; }

if (!headers_sent()) {
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Expires: Wed, 11 Jan 1984 05:00:00 GMT');
    header('CDN-Cache-Control: no-store');
    header('Cloudflare-CDN-Cache-Control: no-store');
}

$order_id = 0;
if (!empty($_GET['key']) && function_exists('wc_get_order_id_by_order_key')) {
    $order_id = wc_get_order_id_by_order_key(wc_clean(wp_unslash($_GET['key'])));
}
if (!$order_id) {
    global $wp;
    $order_id = isset($wp->query_vars['order-received']) ? absint($wp->query_vars['order-received']) : 0;
}
if (!$order_id && !empty($_SERVER['REQUEST_URI'])) {
    if (preg_match('#order-received/(\d+)#', $_SERVER['REQUEST_URI'], $matches)) {
        $order_id = absint($matches[1]);
    }
}
if (!$order_id && !empty($_GET['order_id'])) {
    $order_id = absint($_GET['order_id']);
}

$order = ($order_id && function_exists('wc_get_order')) ? wc_get_order($order_id) : null;
if (!$order) {
    wp_redirect(home_url('/'));
    exit;
}

$opts            = Koux_Checkout::get_options();
$theme           = $opts['koux_checkout_theme'] ?? 'dark';
$accent          = esc_attr($opts['koux_checkout_accent_color'] ?? '#a8f0c6');
$mp_methods      = array_map('trim', explode(',', $opts['pricing_mp_methods'] ?? ''));
$factor          = floatval($opts['pricing_inflation_factor'] ?? 1.42857);
$installments    = intval($opts['pricing_installments'] ?? 6);
$transfer_cbu    = esc_html($opts['koux_checkout_transfer_cbu'] ?? '');
$transfer_titular = esc_html($opts['koux_checkout_transfer_titular'] ?? '');
$logo_url        = function_exists('get_custom_logo') ? wp_get_attachment_image_url(get_theme_mod('custom_logo'), 'medium') : '';

$payment_method  = $order->get_payment_method();
$is_transfer     = !in_array($payment_method, $mp_methods, true);
$order_number    = $order->get_order_number();
$billing_email   = $order->get_billing_email();
$billing_name    = $order->get_billing_first_name() . ' ' . $order->get_billing_last_name();
$order_total_raw = floatval($order->get_total());
$order_total_fmt = '$' . number_format($order_total_raw, 0, ',', '.');

// Calcular precios Koux para mostrar
$cash_total = 0;
foreach ($order->get_items() as $item) {
    $product = $item->get_product();
    if ($product) {
        $price_raw = class_exists('Koux_Catalogo_Beta') ? Koux_Catalogo_Beta::get_base_cash_price($product) : floatval(get_post_meta($product->get_id(), '_price', true));
        $cash_total += $price_raw * $item->get_quantity();
    }
}
// Si no pudimos recalcular, usamos el total del pedido
if ($cash_total <= 0) $cash_total = $order_total_raw;
$cash_fmt     = '$' . number_format($cash_total, 0, ',', '.');
$card_total   = $cash_total * $factor;
$card_fmt     = '$' . number_format($card_total, 0, ',', '.');
$inst_fmt     = '$' . number_format($card_total / max(1, $installments), 0, ',', '.');

// Colores
$bg_main    = $theme === 'dark' ? '#0d0d0d' : '#f8f8f5';
$bg_card    = $theme === 'dark' ? '#1a1a1a' : '#ffffff';
$border_c   = $theme === 'dark' ? 'rgba(255,255,255,0.1)' : 'rgba(0,0,0,0.08)';
$text_main  = $theme === 'dark' ? '#ffffff' : '#0d0d0d';
$text_muted = $theme === 'dark' ? 'rgba(255,255,255,0.5)' : 'rgba(0,0,0,0.45)';
?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo('charset'); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow">
<title>Pedido Confirmado #<?php echo $order_number; ?> — <?php bloginfo('name'); ?></title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
<?php wp_head(); ?>
<style>
*, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
html, body {
    font-family: 'Inter', -apple-system, sans-serif;
    background: <?php echo $bg_main; ?>;
    color: <?php echo $text_main; ?>;
    min-height: 100vh;
    font-size: 14px;
    line-height: 1.5;
    -webkit-font-smoothing: antialiased;
}

/* Header */
.kc-header {
    display: flex; align-items: center; justify-content: space-between;
    padding: 0 32px; height: 60px;
    border-bottom: 1px solid <?php echo $border_c; ?>;
}
.kc-header-logo-text {
    font-size: 20px; font-weight: 700; letter-spacing:-0.03em;
    color: <?php echo $text_main; ?>; text-decoration:none;
}

/* Main */
.kc-ty-main {
    max-width: 640px;
    margin: 0 auto;
    padding: 48px 24px 80px;
}

/* Checkmark */
.kc-ty-check {
    width: 72px; height: 72px;
    border-radius: 50%;
    background: <?php echo $theme === 'dark' ? 'rgba(168,240,198,0.12)' : 'rgba(168,240,198,0.2)'; ?>;
    border: 2px solid <?php echo $accent; ?>;
    display: flex; align-items: center; justify-content: center;
    margin: 0 auto 24px;
    animation: popIn 0.5s cubic-bezier(0.34,1.56,0.64,1) both;
}
@keyframes popIn {
    from { transform: scale(0.6); opacity: 0; }
    to   { transform: scale(1); opacity: 1; }
}

.kc-ty-title {
    font-size: 26px; font-weight: 700; text-align: center;
    letter-spacing: -0.02em; margin-bottom: 8px;
}
.kc-ty-subtitle {
    text-align: center;
    color: <?php echo $text_muted; ?>;
    font-size: 14px;
    margin-bottom: 36px;
}
.kc-ty-subtitle strong { color: <?php echo $accent; ?>; }

/* Info cards */
.kc-ty-card {
    background: <?php echo $bg_card; ?>;
    border: 1px solid <?php echo $border_c; ?>;
    border-radius: 14px;
    padding: 20px;
    margin-bottom: 16px;
}
.kc-ty-card-title {
    font-size: 11px; font-weight: 600;
    text-transform: uppercase; letter-spacing: 0.1em;
    color: <?php echo $text_muted; ?>;
    margin-bottom: 14px;
    display: flex; align-items: center; gap: 8px;
}
.kc-ty-row {
    display: flex; justify-content: space-between;
    align-items: center; padding: 6px 0;
    border-bottom: 1px solid <?php echo $border_c; ?>;
    font-size: 13px;
}
.kc-ty-row:last-child { border-bottom: none; }
.kc-ty-row-label { color: <?php echo $text_muted; ?>; }
.kc-ty-row-val { font-weight: 500; }
.kc-ty-row.is-total {
    font-size: 16px; font-weight: 700;
    padding-top: 12px; margin-top: 8px;
}
.kc-ty-row.is-total .kc-ty-row-val {
    color: <?php echo $accent; ?>;
    font-size: 20px;
}

/* Transfer instructions */
.kc-transfer-box {
    background: <?php echo $theme === 'dark' ? 'rgba(168,240,198,0.06)' : 'rgba(168,240,198,0.1)'; ?>;
    border: 1px solid <?php echo $theme === 'dark' ? 'rgba(168,240,198,0.2)' : 'rgba(168,240,198,0.3)'; ?>;
    border-radius: 12px;
    padding: 20px;
    margin-bottom: 16px;
}
.kc-transfer-box-title {
    font-size: 14px; font-weight: 700; color: <?php echo $accent; ?>;
    margin-bottom: 12px;
    display: flex; align-items: center; gap: 8px;
}
.kc-transfer-data {
    font-size: 16px; font-weight: 700;
    letter-spacing: 0.02em;
    font-family: 'Courier New', monospace;
    color: <?php echo $text_main; ?>;
    padding: 10px 14px;
    background: <?php echo $theme === 'dark' ? 'rgba(0,0,0,0.3)' : 'rgba(0,0,0,0.05)'; ?>;
    border-radius: 8px;
    margin: 8px 0;
    cursor: pointer;
    display: flex; align-items: center; justify-content: space-between;
    transition: background 0.2s;
}
.kc-transfer-data:hover {
    background: <?php echo $theme === 'dark' ? 'rgba(0,0,0,0.5)' : 'rgba(0,0,0,0.08)'; ?>;
}
.kc-copy-btn { font-size: 11px; color: <?php echo $accent; ?>; font-family: 'Inter', sans-serif; }
.kc-transfer-note {
    font-size: 12px; color: <?php echo $text_muted; ?>;
    line-height: 1.5; margin-top: 10px;
}

/* Order items */
.kc-ty-item {
    display: flex; gap: 12px; padding: 10px 0;
    border-bottom: 1px solid <?php echo $border_c; ?>;
}
.kc-ty-item:last-child { border-bottom: none; }
.kc-ty-item img {
    width: 56px; height: 56px; border-radius: 8px; object-fit: cover;
    background: <?php echo $bg_card; ?>;
}
.kc-ty-item-info { flex: 1; }
.kc-ty-item-name { font-size: 13px; font-weight: 500; }
.kc-ty-item-qty  { font-size: 12px; color: <?php echo $text_muted; ?>; }
.kc-ty-item-price{ font-size: 14px; font-weight: 700; color: <?php echo $accent; ?>; }

/* CTA buttons */
.kc-ty-ctas {
    display: flex; gap: 12px; margin-top: 32px;
    flex-wrap: wrap;
}
.kc-ty-btn-primary {
    flex: 1;
    background: <?php echo $accent; ?>; color: #0d0d0d;
    border: none; border-radius: 12px;
    padding: 15px 24px; font-size: 15px; font-weight: 700;
    font-family: 'Inter', sans-serif;
    cursor: pointer; text-decoration: none;
    display: flex; align-items: center; justify-content: center; gap: 8px;
    transition: opacity 0.2s;
    min-width: 200px;
}
.kc-ty-btn-primary:hover { opacity: 0.9; }
.kc-ty-btn-secondary {
    flex: 1; min-width: 160px;
    background: transparent;
    border: 1.5px solid <?php echo $border_c; ?>;
    border-radius: 12px;
    padding: 15px 24px; font-size: 14px; font-weight: 500;
    font-family: 'Inter', sans-serif;
    color: <?php echo $text_main; ?>;
    cursor: pointer; text-decoration: none;
    display: flex; align-items: center; justify-content: center; gap: 8px;
    transition: border-color 0.2s;
}
.kc-ty-btn-secondary:hover { border-color: <?php echo $accent; ?>; }

@media (max-width: 600px) {
    .kc-ty-main { padding: 32px 16px 60px; }
    .kc-ty-title { font-size: 22px; }
    .kc-ty-ctas { flex-direction: column; }
    .kc-header { padding: 0 16px; }
}
</style>
</head>
<body>

<header class="kc-header">
    <?php if ($logo_url): ?>
    <a href="<?php echo home_url('/'); ?>" class="kc-header-logo-text">
        <img src="<?php echo esc_url($logo_url); ?>" alt="<?php bloginfo('name'); ?>" style="height:36px; width:auto;">
    </a>
    <?php else: ?>
    <a href="<?php echo home_url('/'); ?>" class="kc-header-logo-text"><?php bloginfo('name'); ?></a>
    <?php endif; ?>
    <div style="font-size:12px; color:<?php echo $text_muted; ?>;">
        Pedido #<?php echo esc_html($order_number); ?>
    </div>
</header>

<div class="kc-ty-main">

    <!-- Checkmark animado -->
    <div class="kc-ty-check">
        <svg width="36" height="36" viewBox="0 0 24 24" fill="none" stroke="<?php echo $accent; ?>" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
            <polyline points="20 6 9 17 4 12"/>
        </svg>
    </div>

    <h1 class="kc-ty-title">¡Pedido confirmado!</h1>
    <p class="kc-ty-subtitle">
        Gracias, <strong><?php echo esc_html(trim($billing_name)); ?></strong>. Tu pedido
        <strong>#<?php echo esc_html($order_number); ?></strong> fue recibido.
        <?php if ($billing_email): ?>
        Enviamos la confirmación a <strong><?php echo esc_html($billing_email); ?></strong>.
        <?php endif; ?>
    </p>

    <?php if ($is_transfer): ?>
    <!-- ─── INSTRUCCIONES DE TRANSFERENCIA ───────────── -->
    <div class="kc-transfer-box">
        <div class="kc-transfer-box-title">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="7" width="20" height="14" rx="2" ry="2"/><path d="M16 21V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16"/></svg>
            Realizá la transferencia para confirmar tu pedido
        </div>
        <div class="kc-ty-row" style="border:none; padding-bottom:0;">
            <span class="kc-ty-row-label">Monto a transferir</span>
            <span style="font-size:22px; font-weight: 600; color:<?php echo $accent; ?>;"><?php echo $cash_fmt; ?></span>
        </div>
        <?php if ($transfer_cbu): ?>
        <div style="margin-top:14px;">
            <div style="font-size:11px; color:<?php echo $text_muted; ?>; text-transform:uppercase; letter-spacing:0.05em; margin-bottom:6px;">CBU / Alias</div>
            <div class="kc-transfer-data" id="kcCopyData" onclick="copyToClipboard('<?php echo esc_js($transfer_cbu); ?>', this)">
                <span><?php echo $transfer_cbu; ?></span>
                <span class="kc-copy-btn">📋 Copiar</span>
            </div>
        </div>
        <?php endif; ?>
        <?php if ($transfer_titular): ?>
        <div class="kc-ty-row" style="margin-top:8px;">
            <span class="kc-ty-row-label">Titular</span>
            <span class="kc-ty-row-val"><?php echo $transfer_titular; ?></span>
        </div>
        <?php endif; ?>
        <div class="kc-transfer-note">
            ⏳ <strong>Importante:</strong> Enviá el comprobante de transferencia a
            <strong>cueros@koux.com.ar</strong> o por WhatsApp para agilizar la confirmación.
            Tu pedido será procesado dentro de las 24hs hábiles de confirmado el pago.
        </div>
    </div>
    <?php else: ?>
    <!-- ─── PAGO CON TARJETA (MP) ─────────────────────── -->
    <div class="kc-ty-card">
        <div class="kc-ty-card-title">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="1" y="4" width="22" height="16" rx="2" ry="2"/><line x1="1" y1="10" x2="23" y2="10"/></svg>
            Pago con Tarjeta
        </div>
        <div class="kc-ty-row">
            <span class="kc-ty-row-label">Total</span>
            <span style="font-size:20px; font-weight: 600; color:<?php echo $accent; ?>;"><?php echo $card_fmt; ?></span>
        </div>
        <div class="kc-ty-row">
            <span class="kc-ty-row-label">En <?php echo $installments; ?> cuotas de</span>
            <span class="kc-ty-row-val"><?php echo $inst_fmt; ?> / cuota</span>
        </div>
        <div class="kc-transfer-note" style="margin-top:12px;">
            Tu pago fue procesado por MercadoPago. Recibirás la confirmación por email.
        </div>
    </div>
    <?php endif; ?>

    <!-- ─── DETALLE DEL PEDIDO ────────────────────────── -->
    <div class="kc-ty-card">
        <div class="kc-ty-card-title">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 2L3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4z"/><line x1="3" y1="6" x2="21" y2="6"/><path d="M16 10a4 4 0 0 1-8 0"/></svg>
            Artículos del Pedido
        </div>
        <?php foreach ($order->get_items() as $item):
            $product   = $item->get_product();
            $thumb_url = $product ? wp_get_attachment_image_url($product->get_image_id(), [60,60]) : wc_placeholder_img_src('thumbnail');
            $price_raw = $product ? floatval($product->get_price()) : 0;
            $price_fmt = '$' . number_format($price_raw, 0, ',', '.');
        ?>
        <div class="kc-ty-item">
            <?php if ($thumb_url): ?>
            <img src="<?php echo esc_url($thumb_url); ?>" alt="<?php echo esc_attr($item->get_name()); ?>" loading="lazy">
            <?php endif; ?>
            <div class="kc-ty-item-info">
                <div class="kc-ty-item-name"><?php echo esc_html($item->get_name()); ?></div>
                <div class="kc-ty-item-qty">Cantidad: <?php echo $item->get_quantity(); ?></div>
            </div>
            <div class="kc-ty-item-price"><?php echo $price_fmt; ?></div>
        </div>
        <?php endforeach; ?>

        <div class="kc-ty-row is-total">
            <span class="kc-ty-row-label">Total Transferencia</span>
            <span class="kc-ty-row-val"><?php echo $cash_fmt; ?></span>
        </div>
    </div>

    <!-- ─── DATOS DEL CLIENTE ────────────────────────── -->
    <div class="kc-ty-card">
        <div class="kc-ty-card-title">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
            Información de Contacto
        </div>
        <div class="kc-ty-row">
            <span class="kc-ty-row-label">Nombre</span>
            <span class="kc-ty-row-val"><?php echo esc_html(trim($billing_name)); ?></span>
        </div>
        <div class="kc-ty-row">
            <span class="kc-ty-row-label">Email</span>
            <span class="kc-ty-row-val"><?php echo esc_html($billing_email); ?></span>
        </div>
        <?php $phone = $order->get_billing_phone(); if ($phone): ?>
        <div class="kc-ty-row">
            <span class="kc-ty-row-label">Teléfono</span>
            <span class="kc-ty-row-val"><?php echo esc_html($phone); ?></span>
        </div>
        <?php endif; ?>
        <?php $addr = trim($order->get_billing_address_1() . ' ' . $order->get_billing_address_2()); if ($addr): ?>
        <div class="kc-ty-row">
            <span class="kc-ty-row-label">Dirección</span>
            <span class="kc-ty-row-val"><?php echo esc_html($addr . ', ' . $order->get_billing_city()); ?></span>
        </div>
        <?php endif; ?>
        <?php $doc = get_post_meta($order->get_id(), '_billing_documento', true); if ($doc): ?>
        <div class="kc-ty-row">
            <span class="kc-ty-row-label">Documento</span>
            <span class="kc-ty-row-val"><?php echo esc_html($doc); ?></span>
        </div>
        <?php endif; ?>
    </div>

    <!-- ─── CTAs ─────────────────────────────────────── -->
    <div class="kc-ty-ctas">
        <a href="<?php echo home_url('/'); ?>" class="kc-ty-btn-primary">
            👗 Seguir Comprando
        </a>
        <a href="<?php echo $order->get_view_order_url(); ?>" class="kc-ty-btn-secondary">
            Ver Pedido
        </a>
    </div>

</div><!-- /.kc-ty-main -->

<script data-cfasync="false">
try {
    localStorage.removeItem('koux_checkout_draft');
    localStorage.removeItem('koux_pending_order_id');
} catch(e) {}

function copyToClipboard(text, el) {
    function setSuccess() {
        var btn = el.querySelector('.kc-copy-btn');
        if (btn) {
            var orig = btn.textContent;
            btn.textContent = '✓ Copiado!';
            setTimeout(function() { btn.textContent = orig; }, 2000);
        }
    }
    if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(text).then(setSuccess).catch(function() {
            fallbackCopy(text);
        });
    } else {
        fallbackCopy(text);
    }
    function fallbackCopy(val) {
        var ta = document.createElement('textarea');
        ta.value = val;
        ta.style.position = 'fixed';
        ta.style.top = '-9999px';
        document.body.appendChild(ta);
        ta.focus();
        ta.select();
        try {
            if (document.execCommand('copy')) {
                setSuccess();
            }
        } catch(e) {}
        document.body.removeChild(ta);
    }
}
</script>

<?php
$an_opts = class_exists('Prontera_Analytics') ? Prontera_Analytics::get_options() : [];
$an_enabled = !empty($an_opts['enabled']);
if ($an_enabled && $order):
    $items_data = [];
    foreach ($order->get_items() as $item) {
        $p = $item->get_product();
        $items_data[] = [
            'id'       => $p ? $p->get_id() : 0,
            'name'     => $item->get_name(),
            'quantity' => $item->get_quantity(),
            'price'    => floatval($item->get_total()),
        ];
    }
?>
<script data-cfasync="false">
(function() {
    var orderData = {
        order_id: <?php echo intval($order->get_id()); ?>,
        order_number: <?php echo json_encode($order->get_order_number()); ?>,
        value: <?php echo floatval($order->get_total()); ?>,
        currency: <?php echo json_encode($order->get_currency()); ?>,
        payment_method: <?php echo json_encode($order->get_payment_method_title()); ?>,
        items: <?php echo json_encode($items_data, JSON_UNESCAPED_UNICODE); ?>
    };
    // Limpieza de borradores y órdenes previas
    try {
        localStorage.removeItem('koux_checkout_draft');
        localStorage.removeItem('koux_pending_order_id');
    } catch(e) {}

    // Telemetría Propia
    try {
        var xhr = new XMLHttpRequest();
        var telemetryUrl = (typeof window !== 'undefined' && window.location && window.location.origin) ? (window.location.origin + '/wp-admin/admin-ajax.php?action=koux_spa_event') : '<?php echo admin_url('admin-ajax.php?action=koux_spa_event'); ?>';
        xhr.open('POST', telemetryUrl, true);
        xhr.setRequestHeader('Content-Type', 'application/json');
        xhr.send(JSON.stringify({
            event_type: 'purchase',
            value_ars: orderData.value,
            product_name: 'Pedido #' + orderData.order_number,
            meta: orderData
        }));
    } catch(e) {}

    // Google Analytics 4 Purchase
    if (typeof window.gtag === 'function') {
        try {
            window.gtag('event', 'purchase', {
                transaction_id: String(orderData.order_id),
                value: orderData.value,
                currency: orderData.currency,
                items: orderData.items.map(function(it) {
                    return { item_id: it.id, item_name: it.name, price: it.price, quantity: it.quantity };
                })
            });
        } catch(e) {}
    }

    // Meta Pixel Purchase
    if (typeof window.fbq === 'function') {
        try {
            window.fbq('track', 'Purchase', {
                value: orderData.value,
                currency: orderData.currency,
                content_type: 'product'
            });
        } catch(e) {}
    }
})();
</script>
<?php endif; ?>

<?php wp_footer(); ?>
</body>
</html>
