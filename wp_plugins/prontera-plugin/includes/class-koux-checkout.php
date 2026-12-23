<?php
/**
 * Koux Checkout — Reemplazo completo de WooCommerce Checkout.
 *
 * Arquitectura:
 *   - Desktop: Split-screen (formulario izq. | resumen derecho sticky)
 *   - Mobile:  Stepper de 3 pasos (Datos → Envío → Pago)
 *   - Intercepta template_include en is_checkout() y is_order_received_page()
 *   - Se integra con el esquema de precios Koux (inflación + descuento)
 */

if (!defined('ABSPATH')) { exit; }

class Koux_Checkout {

    const OPT_KEY = 'koux_wc_sync_options';

    // ═══════════════════════════════════════════════════════════
    //  INIT & HOOKS
    // ═══════════════════════════════════════════════════════════

    public static function init() {
        $opts = get_option(self::OPT_KEY, []);

        // Interceptar templates (prioridad alta para tener precedencia en thank you)
        add_filter('template_include', [__CLASS__, 'checkout_template'], 99);

        // Eliminar assets nativos WC en checkout
        add_action('wp_enqueue_scripts', [__CLASS__, 'dequeue_checkout_assets'], 9999);

        // Campos personalizados en WooCommerce y metadatos de orden
        add_filter('woocommerce_checkout_fields', [__CLASS__, 'add_custom_fields'], 99);
        add_action('woocommerce_checkout_create_order', [__CLASS__, 'on_checkout_create_order'], 10, 2);
        add_action('woocommerce_checkout_update_order_meta', [__CLASS__, 'save_custom_fields']);
        add_action('woocommerce_admin_order_data_after_billing_address', [__CLASS__, 'display_custom_field_in_admin'], 10, 1);
        add_action('woocommerce_after_checkout_validation', [__CLASS__, 'prevent_documento_blocking'], 999, 2);

        // AJAX endpoints propios
        add_action('wp_ajax_koux_checkout_get_totals', [__CLASS__, 'ajax_get_totals']);
        add_action('wp_ajax_nopriv_koux_checkout_get_totals', [__CLASS__, 'ajax_get_totals']);
        add_action('wp_ajax_koux_checkout_get_html', [__CLASS__, 'ajax_get_checkout_html']);
        add_action('wp_ajax_nopriv_koux_checkout_get_html', [__CLASS__, 'ajax_get_checkout_html']);
    }

    // ═══════════════════════════════════════════════════════════
    //  TEMPLATE INTERCEPT
    // ═══════════════════════════════════════════════════════════

    public static function checkout_template($template) {
        $opts = get_option(self::OPT_KEY, []);

        // Si está en modo test, solo mostrar a administradores
        if (($opts['koux_checkout_mode'] ?? 'production') === 'test' && !current_user_can('manage_options')) {
            return $template;
        }

        $is_order_received = (function_exists('is_order_received_page') && is_order_received_page())
            || (function_exists('is_wc_endpoint_url') && is_wc_endpoint_url('order-received'))
            || (!empty($_SERVER['REQUEST_URI']) && strpos($_SERVER['REQUEST_URI'], 'order-received') !== false)
            || (!empty($_GET['key']) && strpos((string)$_GET['key'], 'wc_order_') === 0);

        if ($is_order_received) {
            $tpl = __DIR__ . '/../templates/thankyou-koux.php';
            if (file_exists($tpl)) return $tpl;
        }

        if (function_exists('is_checkout') && is_checkout() && !$is_order_received && (!function_exists('is_wc_endpoint_url') || !is_wc_endpoint_url('order-pay'))) {
            $cat_tpl = __DIR__ . '/../templates/catalogo-beta.php';
            if (file_exists($cat_tpl)) {
                return $cat_tpl;
            }
            $tpl = __DIR__ . '/../templates/checkout-koux.php';
            if (file_exists($tpl)) return $tpl;
        }

        return $template;
    }

    // ═══════════════════════════════════════════════════════════
    //  SANITIZATION
    // ═══════════════════════════════════════════════════════════

    public static function sanitize_into(&$clean, $opts) {
        $post_spa  = (isset($_POST['prontera_spa_options']) && is_array($_POST['prontera_spa_options'])) ? wp_unslash($_POST['prontera_spa_options']) : [];
        $post_sync = (isset($_POST['koux_wc_sync_options']) && is_array($_POST['koux_wc_sync_options'])) ? wp_unslash($_POST['koux_wc_sync_options']) : [];
        $raw_post  = array_merge($post_sync, $post_spa, is_array($opts) ? $opts : []);

        $checkout_keys = [
            'koux_checkout_enabled', 'koux_checkout_thankyou', 'koux_checkout_mode',
            'koux_checkout_theme', 'koux_checkout_accent_color', 'koux_checkout_trust_badges',
            'koux_checkout_transfer_label', 'koux_checkout_transfer_desc', 'koux_checkout_transfer_cbu',
            'koux_checkout_transfer_titular', 'koux_checkout_mp_label', 'koux_checkout_mp_desc',
            'koux_checkout_mp_badges', 'koux_checkout_mp_disclaimer', 'koux_checkout_pickup_address',
            'koux_checkout_require_document', 'koux_checkout_notes'
        ];

        $is_spa_form = !empty($post_spa['_checkout_spa_form_submitted']);
        $is_biz_form = !empty($post_sync['_checkout_biz_form_submitted']) || !empty($post_sync['_checkout_form_submitted']);
        $has_any_checkout_field = false;
        foreach ($checkout_keys as $k) {
            if (isset($post_spa[$k]) || isset($post_sync[$k]) || (is_array($opts) && isset($opts[$k]))) {
                $has_any_checkout_field = true;
                break;
            }
        }

        // GUARD: Si la petición actual no envió ningún campo ni formulario de checkout,
        // no tocar los valores existentes en $clean.
        if (!$is_spa_form && !$is_biz_form && !$has_any_checkout_field) {
            return;
        }

        $existing = is_array($clean) && !empty($clean) ? $clean : get_option('prontera_spa_options', get_option('koux_wc_sync_options', []));
        if (!is_array($existing)) $existing = [];

        $get_val = function($key, $default = '') use ($raw_post, $existing) {
            if (array_key_exists($key, $raw_post)) {
                return $raw_post[$key];
            }
            return $existing[$key] ?? $default;
        };

        // Checkboxes del formulario SPA
        $spa_checkboxes = ['koux_checkout_trust_badges'];
        // Checkboxes del formulario Biz
        $biz_checkboxes = ['koux_checkout_enabled', 'koux_checkout_thankyou', 'koux_checkout_require_document', 'koux_checkout_notes'];

        $bool_val = function($key) use ($is_spa_form, $is_biz_form, $raw_post, $existing, $spa_checkboxes, $biz_checkboxes) {
            if ($is_spa_form && in_array($key, $spa_checkboxes, true)) {
                return !empty($raw_post[$key]);
            }
            if ($is_biz_form && in_array($key, $biz_checkboxes, true)) {
                return !empty($raw_post[$key]);
            }
            if (isset($raw_post[$key])) {
                return !empty($raw_post[$key]);
            }
            return !empty($existing[$key]);
        };

        $clean['koux_checkout_enabled']          = $bool_val('koux_checkout_enabled');
        $clean['koux_checkout_thankyou']         = $bool_val('koux_checkout_thankyou');
        $mode = $get_val('koux_checkout_mode', 'production');
        $clean['koux_checkout_mode']             = in_array($mode, ['production', 'test'], true) ? $mode : 'production';
        $theme = $get_val('koux_checkout_theme', 'dark');
        $clean['koux_checkout_theme']            = in_array($theme, ['dark', 'light'], true) ? $theme : 'dark';
        $clean['koux_checkout_accent_color']     = sanitize_hex_color($get_val('koux_checkout_accent_color', '#a8f0c6')) ?: '#a8f0c6';
        $clean['koux_checkout_trust_badges']     = $bool_val('koux_checkout_trust_badges');
        $clean['koux_checkout_transfer_label']   = sanitize_text_field($get_val('koux_checkout_transfer_label', 'Transferencia Bancaria'));
        $clean['koux_checkout_transfer_desc']    = sanitize_text_field($get_val('koux_checkout_transfer_desc', 'Precio especial por pago directo. Acreditación en 24hs.'));
        $clean['koux_checkout_transfer_cbu']     = sanitize_text_field($get_val('koux_checkout_transfer_cbu', ''));
        $clean['koux_checkout_transfer_titular'] = sanitize_text_field($get_val('koux_checkout_transfer_titular', ''));
        $clean['koux_checkout_mp_label']         = sanitize_text_field($get_val('koux_checkout_mp_label', 'Tarjeta de Crédito / Débito'));
        $clean['koux_checkout_mp_desc']          = sanitize_text_field($get_val('koux_checkout_mp_desc', 'Todas las tarjetas. Hasta 6 cuotas sin interés.'));
        $clean['koux_checkout_mp_badges']        = wp_kses_post($get_val('koux_checkout_mp_badges', '<span>💳 VISA</span><span>💳 Mastercard</span><span>💳 Amex</span><span>🏦 Débito</span><span>🎫 Ahora 12</span>'));
        $clean['koux_checkout_mp_disclaimer']    = sanitize_text_field($get_val('koux_checkout_mp_disclaimer', 'Serás redirigido a MercadoPago para completar el pago de forma segura.'));
        $clean['koux_checkout_pickup_address']   = sanitize_text_field($get_val('koux_checkout_pickup_address', 'Malabia 15, Villa Crespo, C.A.B.A.'));
        $clean['koux_checkout_require_document'] = $bool_val('koux_checkout_require_document');
        $clean['koux_checkout_notes']            = $bool_val('koux_checkout_notes');
    }

    // ═══════════════════════════════════════════════════════════
    //  ASSET MANAGEMENT
    // ═══════════════════════════════════════════════════════════

    public static function dequeue_checkout_assets() {
        $is_chk = function_exists('is_checkout') && is_checkout();
        $is_rcv = function_exists('is_order_received_page') && is_order_received_page();
        if (!$is_chk && !$is_rcv) return;

        // Eliminar checkout-wc si existe
        wp_dequeue_style('checkout-wc');
        wp_dequeue_script('checkout-wc');

        // Mantener WooCommerce core scripts para procesamiento
        // Solo eliminamos estilos visuales de WC que compiten con el diseño
        wp_dequeue_style('woocommerce-layout');
        wp_dequeue_style('woocommerce-smallscreen');
        wp_dequeue_style('woocommerce-general');
    }

    // ═══════════════════════════════════════════════════════════
    //  CAMPOS PERSONALIZADOS
    // ═══════════════════════════════════════════════════════════

    public static function add_custom_fields($fields) {
        $opts = get_option(self::OPT_KEY, []);

        // Campo Documento/Pasaporte: SIEMPRE required => false para que jamás trabe una compra
        $fields['billing']['billing_documento'] = [
            'label'       => __('Documento / Pasaporte', 'koux'),
            'placeholder' => 'DNI, CI, Pasaporte (opcional)...',
            'required'    => false,
            'class'       => ['form-row-wide'],
            'priority'    => 31,
        ];

        return $fields;
    }

    public static function prevent_documento_blocking($data, $errors) {
        // Garantizar que la compra NUNCA se trabe por documento / pasaporte / DNI / identificación
        if ($errors && is_object($errors) && method_exists($errors, 'remove')) {
            $errors->remove('billing_documento_required');
            $errors->remove('billing_documento');
            $errors->remove('billing_identification_number_required');
            $errors->remove('billing_identification_number');
            $errors->remove('billing_dni_required');
            $errors->remove('billing_dni');
            $errors->remove('billing_cuit_dni_required');
            $errors->remove('billing_cuit_dni');
            $errors->remove('billing_cuit_required');
            $errors->remove('billing_cuit');
        }

        // Si WooCommerce o alguna pasarela inyectó una notificación de error exigiendo Documento / Pasaporte / DNI, la removemos
        if (function_exists('wc_get_notices') && function_exists('wc_clear_notices') && function_exists('wc_add_notice')) {
            $notices = wc_get_notices('error');
            if (!empty($notices)) {
                $cleaned = [];
                $removed = false;
                foreach ($notices as $n) {
                    $text = is_array($n) ? ($n['notice'] ?? '') : (string)$n;
                    if (stripos($text, 'documento') !== false 
                        || stripos($text, 'pasaporte') !== false
                        || stripos($text, 'identificación') !== false
                        || stripos($text, 'identificacion') !== false
                        || stripos($text, 'dni') !== false
                        || stripos($text, 'cuit') !== false) {
                        $removed = true;
                        continue;
                    }
                    $cleaned[] = $n;
                }
                if ($removed) {
                    wc_clear_notices();
                    foreach ($cleaned as $cn) {
                        $t = is_array($cn) ? ($cn['notice'] ?? '') : (string)$cn;
                        if ($t) wc_add_notice($t, 'error');
                    }
                }
            }
        }
    }

    public static function on_checkout_create_order($order, $data) {
        if (!$order) return;
        $opts = get_option(self::OPT_KEY, []);

        // Definir origen de orden explícito
        $order->set_created_via('checkout');

        // Guardar documento / DNI (con fallback seguro 00000000 para pasarelas/facturación)
        $doc_val = !empty($_POST['billing_documento']) ? sanitize_text_field($_POST['billing_documento']) : '00000000';
        $order->update_meta_data('_billing_documento', $doc_val);
        $order->update_meta_data('_billing_cuit_dni', $doc_val);
        $order->update_meta_data('_billing_dni', $doc_val);
        $order->update_meta_data('_billing_identification_number', $doc_val);

        // Manejar pedidos pendientes previos si el cliente regresó de pasarela para cambiar de medio de pago
        $prev_order_id = !empty($_POST['koux_previous_order_id']) ? absint($_POST['koux_previous_order_id']) : (WC()->session ? absint(WC()->session->get('order_awaiting_payment')) : 0);
        if ($prev_order_id && $prev_order_id !== $order->get_id()) {
            $prev_order = wc_get_order($prev_order_id);
            if ($prev_order && $prev_order->has_status(['pending', 'failed', 'on-hold'])) {
                $order->update_meta_data('_koux_replaces_order', $prev_order_id);
                $prev_order->update_meta_data('_koux_replaced_by', $order->get_id());
                $prev_order->update_status('cancelled', sprintf(__('Cancelado automáticamente: Reemplazado por pedido #%d al cambiar método de pago.', 'koux'), $order->get_id()));
                $order->add_order_note(sprintf(__('🔄 [KouxCheckout] Reemplaza al pedido pendiente #%d (Cliente regresó a la tienda y cambió su forma de pago).', 'koux'), $prev_order_id));
            }
        }

        // Asegurar título descriptivo y metadatos del método de pago
        $method = $order->get_payment_method();
        if ($method === 'bacs') {
            $label = !empty($opts['koux_checkout_transfer_label']) ? $opts['koux_checkout_transfer_label'] : 'Transferencia Bancaria';
            $order->set_payment_method_title($label);
            $order->update_meta_data('_koux_checkout_state', 'transfer_confirmed');
        } elseif (strpos($method, 'mercado') !== false || strpos($method, 'mp') !== false) {
            $label = !empty($opts['koux_checkout_mp_label']) ? $opts['koux_checkout_mp_label'] : 'Mercado Pago (Tarjetas)';
            $order->set_payment_method_title($label);
            $order->update_meta_data('_koux_checkout_state', 'pending_gateway');
            $order->add_order_note(__('[KouxCheckout] Pedido generado para pago con Mercado Pago. Esperando confirmación de pasarela.', 'koux'));
        }
    }

    public static function save_custom_fields($order_id) {
        $doc_val = !empty($_POST['billing_documento']) ? sanitize_text_field($_POST['billing_documento']) : '00000000';
        update_post_meta($order_id, '_billing_documento', $doc_val);
        update_post_meta($order_id, '_billing_cuit_dni', $doc_val);
        update_post_meta($order_id, '_billing_dni', $doc_val);
        update_post_meta($order_id, '_billing_identification_number', $doc_val);
    }

    public static function display_custom_field_in_admin($order) {
        $doc = get_post_meta($order->get_id(), '_billing_documento', true);
        if ($doc) {
            echo '<p><strong>Documento / Pasaporte:</strong> ' . esc_html($doc) . '</p>';
        }

        // Indicador de recuperación de venta
        $method = $order->get_payment_method();
        $status = $order->get_status();
        if ($status === 'pending' && (strpos($method, 'mercado') !== false || strpos($method, 'mp') !== false)) {
            echo '<div style="background:#fff3cd; color:#856404; padding:8px 12px; border-radius:6px; border:1px solid #ffeeba; margin:8px 0; font-size:12px;">';
            echo '<strong>Pago pendiente en Mercado Pago:</strong> El cliente inició la compra pero aún no finalizó el pago en la pasarela.';
            echo '</div>';
        }

        $phone = preg_replace('/[^0-9]/', '', $order->get_billing_phone());
        if ($phone) {
            if (substr($phone, 0, 2) === '15' && strlen($phone) === 10) {
                $phone = '54911' . substr($phone, 2);
            } elseif (substr($phone, 0, 3) !== '549' && strlen($phone) <= 11) {
                $phone = '549' . ltrim($phone, '0');
            }
            $client_name = trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name());
            $wa_msg = rawurlencode("Hola " . ($client_name ?: 'amigo') . ", te escribimos de Koux por tu pedido #" . $order->get_order_number() . ". ¿Pudiste completar el pago o necesitás ayuda con algún otro medio de pago?");
            $wa_url = "https://wa.me/{$phone}?text={$wa_msg}";
            echo '<p style="margin-top:6px;"><a href="' . esc_url($wa_url) . '" target="_blank" class="button button-small" style="background:#25D366; color:#fff; border:none; display:inline-flex; align-items:center; gap:4px; font-weight:600;">💬 Asistir al cliente por WhatsApp</a></p>';
        }
    }

    // ═══════════════════════════════════════════════════════════
    //  AJAX: Calcular totales dinámicos por método de pago
    // ═══════════════════════════════════════════════════════════

    public static function ajax_get_totals() {
        if (!headers_sent()) {
            header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
            header('Pragma: no-cache');
            header('Expires: Wed, 11 Jan 1984 05:00:00 GMT');
            header('CDN-Cache-Control: no-store');
            header('Cloudflare-CDN-Cache-Control: no-store');
        }

        if (class_exists('Koux_Catalogo_Beta')) {
            Koux_Catalogo_Beta::ensure_wc_session();
        }

        $opts         = get_option(self::OPT_KEY, []);
        $factor       = floatval($opts['pricing_inflation_factor'] ?? 1.42857);
        $installments = intval($opts['pricing_installments'] ?? 6);
        $mp_methods   = array_map('trim', explode(',', $opts['pricing_mp_methods'] ?? ''));
        $payment      = sanitize_text_field($_POST['payment_method'] ?? '');

        if (!WC()->cart) {
            wp_send_json_error(['message' => 'No hay carrito activo']);
        }

        // Calcular totales base (sin inflación) desde los precios almacenados
        $cash_total = 0;
        foreach (WC()->cart->get_cart() as $item) {
            if (!empty($item['data'])) {
                $c_unit = class_exists('Koux_Catalogo_Beta') ? Koux_Catalogo_Beta::get_base_cash_price($item['data']) : floatval($item['data']->get_price());
                $cash_total += $c_unit * intval($item['quantity']);
            }
        }

        if (method_exists(WC()->cart, 'get_discount_total')) {
            $discount = floatval(WC()->cart->get_discount_total());
            $cart_subtotal = method_exists(WC()->cart, 'get_subtotal') ? floatval(WC()->cart->get_subtotal()) : 0;
            if ($discount > 0) {
                if ($cart_subtotal > 0 && abs($cart_subtotal - $cash_total) > 0.01) {
                    $discount = ($discount / $cart_subtotal) * $cash_total;
                }
                $cash_total = max(0, $cash_total - $discount);
            }
        }

        $card_total      = $cash_total * $factor;
        $installment_amt = $card_total / max(1, $installments);

        $is_card = in_array($payment, $mp_methods, true);

        wp_send_json_success([
            'is_card'          => $is_card,
            'cash_total'       => '$' . number_format($cash_total, 0, ',', '.'),
            'card_total'       => '$' . number_format($card_total, 0, ',', '.'),
            'installments'     => $installments,
            'installment_amt'  => '$' . number_format($installment_amt, 0, ',', '.'),
            'display_total'    => $is_card
                ? number_format($card_total, 0, ',', '.')
                : number_format($cash_total, 0, ',', '.'),
            'display_currency' => '$',
        ]);
    }

    public static function ajax_get_checkout_html() {
        if (!headers_sent()) {
            header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
            header('Pragma: no-cache');
            header('Expires: Wed, 11 Jan 1984 05:00:00 GMT');
            header('CDN-Cache-Control: no-store');
            header('Cloudflare-CDN-Cache-Control: no-store');
        }

        if (class_exists('Koux_Catalogo_Beta')) {
            Koux_Catalogo_Beta::ensure_wc_session();
        }
        ob_start();
        include __DIR__ . '/../templates/checkout-koux-inner.php';
        $html = ob_get_clean();
        wp_send_json_success(['html' => $html]);
    }

    // ═══════════════════════════════════════════════════════════
    //  HELPERS
    // ═══════════════════════════════════════════════════════════

    public static function get_options() {
        $sync = get_option(self::OPT_KEY, []);
        $spa  = get_option('prontera_spa_options', []);
        if (is_array($spa) && is_array($sync)) {
            return array_merge($sync, $spa);
        }
        return is_array($sync) ? $sync : (is_array($spa) ? $spa : []);
    }

    public static function get_cart_items_with_pricing() {
        $opts         = get_option(self::OPT_KEY, []);
        $factor       = floatval($opts['pricing_inflation_factor'] ?? 1.42857);
        $installments = intval($opts['pricing_installments'] ?? 6);

        $items = [];
        if (!WC()->cart) return $items;

        foreach (WC()->cart->get_cart() as $key => $cart_item) {
            $_product = $cart_item['data'];
            if (!$_product || !$_product->exists()) continue;

            $qty       = intval($cart_item['quantity']);
            $cash_unit = class_exists('Koux_Catalogo_Beta') ? Koux_Catalogo_Beta::get_base_cash_price($_product) : floatval($_product->get_price());
            $card_unit = $cash_unit * $factor;
            $inst_unit = ($card_unit * $qty) / max(1, $installments);

            $thumb_id = $_product->get_image_id();
            $thumb_url = $thumb_id
                ? wp_get_attachment_image_url($thumb_id, [120, 120])
                : wc_placeholder_img_src('thumbnail');

            $items[] = [
                'key'           => $key,
                'name'          => $_product->get_name(),
                'qty'           => $qty,
                'thumb'         => $thumb_url,
                'cash_unit'     => '$' . number_format($cash_unit, 0, ',', '.'),
                'card_unit'     => '$' . number_format($card_unit, 0, ',', '.'),
                'cash_subtotal' => '$' . number_format($cash_unit * $qty, 0, ',', '.'),
                'card_subtotal' => '$' . number_format($card_unit * $qty, 0, ',', '.'),
                'inst_unit'     => '$' . number_format($inst_unit, 0, ',', '.'),
                'installments'  => $installments,
                'raw_cash'      => $cash_unit * $qty,
                'raw_card'      => $card_unit * $qty,
            ];
        }

        return $items;
    }

    public static function get_cart_totals() {
        $opts         = get_option(self::OPT_KEY, []);
        $factor       = floatval($opts['pricing_inflation_factor'] ?? 1.42857);
        $installments = intval($opts['pricing_installments'] ?? 6);

        $cash_total = 0;
        if (WC()->cart) {
            foreach (WC()->cart->get_cart() as $item) {
                if (!empty($item['data'])) {
                    $c_unit = class_exists('Koux_Catalogo_Beta') ? Koux_Catalogo_Beta::get_base_cash_price($item['data']) : floatval($item['data']->get_price());
                    $cash_total += $c_unit * intval($item['quantity']);
                }
            }
            if (method_exists(WC()->cart, 'get_discount_total')) {
                $discount = floatval(WC()->cart->get_discount_total());
                $cart_subtotal = method_exists(WC()->cart, 'get_subtotal') ? floatval(WC()->cart->get_subtotal()) : 0;
                if ($discount > 0) {
                    if ($cart_subtotal > 0 && abs($cart_subtotal - $cash_total) > 0.01) {
                        $discount = ($discount / $cart_subtotal) * $cash_total;
                    }
                    $cash_total = max(0, $cash_total - $discount);
                }
            }
        }

        $card_total  = $cash_total * $factor;
        $inst_amount = $card_total / max(1, $installments);

        return [
            'cash_total'      => '$' . number_format($cash_total, 0, ',', '.'),
            'card_total'      => '$' . number_format($card_total, 0, ',', '.'),
            'installments'    => $installments,
            'inst_amount'     => '$' . number_format($inst_amount, 0, ',', '.'),
            'raw_cash'        => $cash_total,
            'raw_card'        => $card_total,
        ];
    }

    // ═══════════════════════════════════════════════════════════
    //  PANEL DE ADMINISTRACIÓN
    // ═══════════════════════════════════════════════════════════

    public static function render_settings_tab($opts) {
        self::render_spa_settings_tab($opts);
    }

    /**
     * Tab de Apariencia del Checkout (Prontera SPA Engine)
     */
    public static function render_spa_settings_tab($opts) {
        $d = $opts;
        ?>
        <div style="max-width:900px; padding: 20px 0;">
            <div class="notice notice-info inline" style="margin-bottom:24px;">
                <p>
                    <strong>KouxCheckout (Apariencia SPA)</strong> — Configuración estética del checkout distraction-free (colores, temas, badges y textos de pago).
                </p>
            </div>

            <form method="post" action="options.php" id="koux-checkout-spa-form">
                <?php settings_fields('prontera_spa'); ?>
                <input type="hidden" name="prontera_spa_options[_checkout_spa_form_submitted]" value="1">

                <!-- ─── Diseño ─── -->
                <h2 style="margin-top:0; border-bottom:1px solid var(--pn-border); padding-bottom:10px; font-size:15px; font-weight:500;">Tema y colores del checkout</h2>
                <table class="form-table" style="margin-bottom:24px;">
                    <tr>
                        <th>Tema visual</th>
                        <td>
                            <div class="cb-vgrid cb-vgrid--2col" style="max-width:420px;">
                                <?php
                                $c_theme = $d['koux_checkout_theme'] ?? 'dark';
                                ?>
                                <label class="cb-vcard <?php echo $c_theme === 'dark' ? 'active' : ''; ?>" onclick="selectVCard(this)">
                                    <input type="radio" name="prontera_spa_options[koux_checkout_theme]" value="dark" <?php checked($c_theme, 'dark'); ?>>
                                    <div style="background:#0f0f10; border:1px solid rgba(237,237,237,0.12); border-radius:6px; height:60px; display:flex; flex-direction:column; padding:8px; margin-bottom:6px; gap:6px;">
                                        <div style="height:6px; width:40%; background:#3f3f46; border-radius:3px;"></div>
                                        <div style="flex:1; background:#19191b; border-radius:4px; border:1px solid rgba(237,237,237,0.08);"></div>
                                    </div>
                                    <div class="cb-vcard-title">Oscuro (recomendado)</div>
                                </label>

                                <label class="cb-vcard <?php echo $c_theme === 'light' ? 'active' : ''; ?>" onclick="selectVCard(this)">
                                    <input type="radio" name="prontera_spa_options[koux_checkout_theme]" value="light" <?php checked($c_theme, 'light'); ?>>
                                    <div style="background:#fafafa; border:1px solid #d4d4d8; border-radius:6px; height:60px; display:flex; flex-direction:column; padding:8px; margin-bottom:6px; gap:6px;">
                                        <div style="height:6px; width:40%; background:#a1a1aa; border-radius:3px;"></div>
                                        <div style="flex:1; background:#ffffff; border-radius:4px; border:1px solid #e4e4e7;"></div>
                                    </div>
                                    <div class="cb-vcard-title">Claro</div>
                                </label>
                            </div>
                        </td>
                    </tr>
                    <tr>
                        <th>Color de acento</th>
                        <td>
                            <input type="color" name="prontera_spa_options[koux_checkout_accent_color]"
                                   value="<?php echo esc_attr($d['koux_checkout_accent_color'] ?? '#a8f0c6'); ?>">
                            <span style="color:var(--pn-text-3); font-size:12px; margin-left:8px;">Precios destacados y botones principales</span>
                        </td>
                    </tr>
                    <tr>
                        <th>Insignias de confianza</th>
                        <td>
                            <label style="display:inline-flex; align-items:center; gap:8px; color:var(--pn-text); cursor:pointer;">
                                <input type="checkbox" name="prontera_spa_options[koux_checkout_trust_badges]" value="1"
                                       <?php checked(!empty($d['koux_checkout_trust_badges']) || !isset($d['koux_checkout_trust_badges'])); ?>>
                                Mostrar envío, garantía y compra protegida
                            </label>
                        </td>
                    </tr>
                </table>

                <!-- ─── Textos de Pagos ─── -->
                <h2 style="border-bottom:1px solid var(--pn-border); padding-bottom:10px; font-size:15px; font-weight:500;">Textos y etiquetas de pago</h2>
                <table class="form-table" style="margin-bottom:24px;">
                    <tr>
                        <th>Transferencia — Label</th>
                        <td>
                            <input type="text" name="prontera_spa_options[koux_checkout_transfer_label]"
                                   value="<?php echo esc_attr($d['koux_checkout_transfer_label'] ?? 'Transferencia Bancaria'); ?>"
                                   class="regular-text">
                        </td>
                    </tr>
                    <tr>
                        <th>Transferencia — Descripción</th>
                        <td>
                            <input type="text" name="prontera_spa_options[koux_checkout_transfer_desc]"
                                   value="<?php echo esc_attr($d['koux_checkout_transfer_desc'] ?? 'Precio especial por pago directo. Acreditación en 24hs.'); ?>"
                                   class="large-text">
                        </td>
                    </tr>
                    <tr>
                        <th>MercadoPago — Label</th>
                        <td>
                            <input type="text" name="prontera_spa_options[koux_checkout_mp_label]"
                                   value="<?php echo esc_attr($d['koux_checkout_mp_label'] ?? 'Tarjeta de Crédito / Débito'); ?>"
                                   class="regular-text">
                        </td>
                    </tr>
                    <tr>
                        <th>MercadoPago — Descripción</th>
                        <td>
                            <input type="text" name="prontera_spa_options[koux_checkout_mp_desc]"
                                   value="<?php echo esc_attr($d['koux_checkout_mp_desc'] ?? 'Todas las tarjetas. Hasta 6 cuotas sin interés.'); ?>"
                                   class="large-text">
                        </td>
                    </tr>
                </table>
            </form>
        </div>
        <?php
    }

    /**
     * Tab de Configuración de Negocio del Checkout (Koux Flexible)
     */
    public static function render_biz_settings_tab($opts) {
        $d = $opts;
        ?>
        <div style="max-width:900px; padding: 20px 0;">
            <div class="notice notice-info inline" style="margin-bottom:24px;">
                <p>
                    <strong>KouxCheckout (Datos de Negocio & Banco)</strong> — Configuración de pasarelas, datos bancarios (CBU) y dirección de retiro en local.
                </p>
            </div>

            <form method="post" action="options.php">
                <?php settings_fields('koux_wc_sync'); ?>
                <input type="hidden" name="koux_wc_sync_options[_checkout_biz_form_submitted]" value="1">

                <!-- ─── General ─── -->
                <h2 style="margin-top:0; border-bottom:1px solid #e0e0e0; padding-bottom:8px;">Estado & Modo</h2>
                <table class="form-table" style="margin-bottom:24px;">
                    <tr>
                        <th>Habilitar KouxCheckout</th>
                        <td>
                            <label>
                                <input type="checkbox" name="koux_wc_sync_options[koux_checkout_enabled]" value="1"
                                       <?php checked(!empty($d['koux_checkout_enabled'])); ?>>
                                Reemplazar <code>/finalizar-compra/</code> con el checkout Koux
                            </label>
                        </td>
                    </tr>
                    <tr>
                        <th>También reemplazar Thank You page</th>
                        <td>
                            <label>
                                <input type="checkbox" name="koux_wc_sync_options[koux_checkout_thankyou]" value="1"
                                       <?php checked(!empty($d['koux_checkout_thankyou'])); ?>>
                                Reemplazar la página de <em>Pedido recibido</em>
                            </label>
                        </td>
                    </tr>
                    <tr>
                        <th>Modo</th>
                        <td>
                            <select name="koux_wc_sync_options[koux_checkout_mode]">
                                <option value="production" <?php selected($d['koux_checkout_mode'] ?? 'production', 'production'); ?>>Producción</option>
                                <option value="test" <?php selected($d['koux_checkout_mode'] ?? 'production', 'test'); ?>>Test (solo admins)</option>
                            </select>
                        </td>
                    </tr>
                </table>

                <!-- ─── Datos de Transferencia ─── -->
                <h2 style="border-bottom:1px solid #e0e0e0; padding-bottom:8px;">🏦 Datos Bancarios (Transferencia)</h2>
                <table class="form-table" style="margin-bottom:24px;">
                    <tr>
                        <th>CBU / Alias</th>
                        <td>
                            <input type="text" name="koux_wc_sync_options[koux_checkout_transfer_cbu]"
                                   value="<?php echo esc_attr($d['koux_checkout_transfer_cbu'] ?? ''); ?>"
                                   class="regular-text" placeholder="CBU o Alias">
                            <p class="description">Se muestra en la página de confirmación tras elegir transferencia.</p>
                        </td>
                    </tr>
                    <tr>
                        <th>Titular de la Cuenta</th>
                        <td>
                            <input type="text" name="koux_wc_sync_options[koux_checkout_transfer_titular]"
                                   value="<?php echo esc_attr($d['koux_checkout_transfer_titular'] ?? ''); ?>"
                                   class="regular-text" placeholder="Nombre del titular de la cuenta">
                        </td>
                    </tr>
                </table>

                <!-- ─── Envío & Retiro ─── -->
                <h2 style="border-bottom:1px solid #e0e0e0; padding-bottom:8px;">📦 Retiro en Local</h2>
                <table class="form-table" style="margin-bottom:24px;">
                    <tr>
                        <th>Dirección del Local</th>
                        <td>
                            <input type="text" name="koux_wc_sync_options[koux_checkout_pickup_address]"
                                   value="<?php echo esc_attr($d['koux_checkout_pickup_address'] ?? 'Malabia 15, Villa Crespo, C.A.B.A.'); ?>"
                                   class="large-text" placeholder="Dirección del local">
                            <p class="description">Se muestra cuando el cliente elige <em>Retiro en Local</em>.</p>
                        </td>
                    </tr>
                </table>

                <!-- ─── Campos ─── -->
                <h2 style="border-bottom:1px solid #e0e0e0; padding-bottom:8px;">📝 Campos del Formulario</h2>
                <table class="form-table" style="margin-bottom:24px;">
                    <tr>
                        <th>Campo Documento / Pasaporte</th>
                        <td>
                            <label>
                                <input type="checkbox" name="koux_wc_sync_options[koux_checkout_require_document]" value="1"
                                       <?php checked(!empty($d['koux_checkout_require_document']) || !isset($d['koux_checkout_require_document'])); ?>>
                                Solicitar DNI / Pasaporte (obligatorio)
                            </label>
                        </td>
                    </tr>
                    <tr>
                        <th>Campo Notas del Pedido</th>
                        <td>
                            <label>
                                <input type="checkbox" name="koux_wc_sync_options[koux_checkout_notes]" value="1"
                                       <?php checked(!empty($d['koux_checkout_notes'])); ?>>
                                Mostrar campo de notas opcionales
                            </label>
                        </td>
                    </tr>
                </table>
            </form>
        </div>
        <?php
    }
}
