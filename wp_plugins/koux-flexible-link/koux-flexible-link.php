<?php
/**
 * Plugin Name: Koux Flexible Link v1
 * Description: Sincronización de precios + Mercado Libre (proxy) + Seguimiento público de pedidos + Catálogo Mayorista + Automatización de Facturas (IMAP + DeepSeek AI) + Tabla de Talles por categoría.
 * Version: 1.0.2
 * Author: Koux Argentina
 *
 * Funcionalidades:
 * 1. Recibe pushes de precios desde Koux Flexible y actualiza productos/variaciones en WooCommerce.
 * 2. Integración con Mercado Libre (OAuth, fetch de órdenes) → expone REST para Django.
 * 3. Página pública /pedidos/AA{nro} para que los clientes vean el estado de su pedido,
 *    estado de producción, tracking de envío, garantía, etc.
 * 4. Catálogo mayorista /mayorista/ con precios con descuento configurable, sin cuotas ni precio en tarjeta.
 *
 * Seguridad/handshake (precios y ML pull):
 * - Koux Flexible llama al plugin con headers:
 *   X-Koux-ApiKey: <api_key>
 *   X-Koux-Timestamp: <unix seconds>
 *   X-Koux-Signature: <hex hmac_sha256(timestamp + "\n" + body, api_secret)>
 */

if (!defined('ABSPATH')) { exit; }

// ─── Invoice Automation module includes ───
require_once __DIR__ . '/includes/class-invoice-automation.php';
require_once __DIR__ . '/includes/class-imap-email.php';
require_once __DIR__ . '/includes/class-pdf-extractor.php';
require_once __DIR__ . '/includes/class-deepseek-api.php';
require_once __DIR__ . '/includes/class-invoice-processor.php';
require_once __DIR__ . '/includes/class-payment-manager.php';
require_once __DIR__ . '/includes/class-stats-webhook.php';
require_once __DIR__ . '/includes/class-invoice-admin.php';
require_once __DIR__ . '/includes/class-prompt-generator.php';
require_once __DIR__ . '/includes/class-uruguay.php';
require_once __DIR__ . '/includes/class-eventos.php';

class KouxFlexible_WC_Integration {
    const VERSION       = '1.0.2';
    const VERSION_TAG   = 'v1';
    const OPT_GROUP     = 'koux_wc_sync';
    const OPT_KEY       = 'koux_wc_sync_options';
    const SPA_OPT_GROUP = 'prontera_spa';
    const SPA_OPT_KEY   = 'prontera_spa_options';
    const REST_NS       = 'koux-sync/v1';

    // ─── Query vars para tracking público ───
    const QV_YEAR = 'koux_order_year';
    const QV_ORDER = 'koux_order_id';

    // ─── Query var para modo mayorista ───
    const QV_WHOLESALE = 'koux_wholesale';

    // ─── Conexión MySQL (lazy, una por request) ───
    private static $mysqli = null;
    private static $mysqli_error = '';

    // ─── Mercado Libre API endpoints ───
    const ML_AUTH_URL = 'https://auth.mercadolibre.com.ar/authorization';
    const ML_TOKEN_URL = 'https://api.mercadolibre.com/oauth/token';
    const ML_API = 'https://api.mercadolibre.com';

    // ═══════════════════════════════════════════════════════════
    //  INIT & HOOKS
    // ═══════════════════════════════════════════════════════════

    public static function init() {
        // Activation / deactivation
        register_activation_hook(__FILE__, [__CLASS__, 'plugin_activate']);
        register_deactivation_hook(__FILE__, [__CLASS__, 'plugin_deactivate']);

        // Admin
        add_action('admin_menu', [__CLASS__, 'admin_menu']);
        add_action('admin_init', [__CLASS__, 'register_settings']);
        add_action('admin_post_koux_test_db', [__CLASS__, 'ajax_test_db_connection']);
        add_action('admin_post_koux_uruguay_reset', [__CLASS__, 'admin_uruguay_reset']);

        // REST API
        add_action('rest_api_init', [__CLASS__, 'register_rest_routes']);

        // ── Tracking público (intercepta URL /pedidos/AA{nro}/) ──
        add_action('parse_request', [__CLASS__, 'tracking_redirect'], 0);
        add_filter('template_include', [__CLASS__, 'tracking_template'], 99);

        // ── Cron: sync ML orders cada 15 min ──
        add_filter('cron_schedules', [__CLASS__, 'ml_cron_schedules']);
        add_action('koux_ml_sync_cron', [__CLASS__, 'ml_sync_orders']);
        add_action('koux_ml_webhook_sync', [__CLASS__, 'ml_sync_all_attention']);

        // ── Invoice Automation: init modules ──
        Koux_Invoice_Automation::init();
        Koux_Payment_Manager::register();
        Koux_Invoice_Admin::init();

        // ── Pricing / Discount Illusion hooks (Cart logic) ──
        $pricing_opts = self::get_options();
        if (!empty($pricing_opts['pricing_enabled'])) {
            if (!empty($pricing_opts['pricing_enable_cart'])) {
                add_action('woocommerce_before_calculate_totals', [__CLASS__, 'pricing_inflate_cart_prices'], 10, 1);
                add_action('woocommerce_cart_calculate_fees', [__CLASS__, 'pricing_apply_cash_discount'], 20, 1);
                add_action('wp_footer', [__CLASS__, 'pricing_checkout_refresh_script']);
            }
        }

        // ── Uruguay module (mobile-first, independent) ──
        add_action('parse_request', [__CLASS__, 'uruguay_redirect'], 2);
        add_filter('template_include', [__CLASS__, 'uruguay_template'], 100);
        Koux_Uruguay::init();

        // ── Uruguay Admin (snapshot timeline + rollback) ──
        add_action('parse_request', [__CLASS__, 'uruguay_admin_redirect'], 3);
        add_filter('template_include', [__CLASS__, 'uruguay_admin_template'], 101);

        // ── Eventos module (mobile-first, independent) ──
        add_action('parse_request', [__CLASS__, 'eventos_redirect'], 2);
        add_filter('template_include', [__CLASS__, 'eventos_template'], 100);
        Koux_Eventos::init();
    }

    // ═══════════════════════════════════════════════════════════
    //  ACTIVATION / DEACTIVATION
    // ═══════════════════════════════════════════════════════════

    public static function plugin_activate() {
        self::create_ml_orders_table();
        self::create_ml_claims_table();
        self::create_ml_messages_table();
        self::create_ml_questions_table();
        self::ensure_last_status_change_column();
        if (!wp_next_scheduled('koux_ml_sync_cron')) {
            wp_schedule_event(time(), 'koux_ml_every_15min', 'koux_ml_sync_cron');
        }
        // Invoice Automation: create tables + schedule cron
        Koux_Invoice_Automation::plugin_activate();

        // Size Chart: preconfigure default category URLs
        self::ensure_default_size_charts();

        // Uruguay module: create tables
        Koux_Uruguay::create_tables();

        // Eventos module: create tables
        Koux_Eventos::create_tables();
    }

    /**
     * Agrega la columna last_status_change si no existe (dbDelta no maneja ALTER TABLE).
     */
    private static function ensure_last_status_change_column() {
        global $wpdb;
        $table = $wpdb->prefix . self::ML_ORDERS_TABLE;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $col = $wpdb->get_var($wpdb->prepare(
            "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND COLUMN_NAME = 'last_status_change'",
            DB_NAME,
            $table
        ));
        if (!$col) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->query("ALTER TABLE `{$table}` ADD COLUMN `last_status_change` DATETIME NULL");
        }
    }

    public static function plugin_deactivate() {
        $ts = wp_next_scheduled('koux_ml_sync_cron');
        if ($ts) {
            wp_unschedule_event($ts, 'koux_ml_sync_cron');
        }
        // Invoice Automation: unschedule cron
        Koux_Invoice_Automation::plugin_deactivate();
    }

    public static function ml_cron_schedules($schedules) {
        $schedules['koux_ml_every_15min'] = [
            'interval' => 900,
            'display'  => 'Cada 15 minutos (KouX ML Sync)',
        ];
        // Invoice Automation schedules
        $schedules['koux_invoice_every_15min'] = [
            'interval' => 900,
            'display'  => 'Cada 15 minutos (KouX Facturas)',
        ];
        $schedules['koux_stats_daily'] = [
            'interval' => 86400,
            'display'  => 'Cada 24 horas (KouX Estadísticas)',
        ];
        return $schedules;
    }

    // ═══════════════════════════════════════════════════════════
    //  ML ORDERS TABLE
    // ═══════════════════════════════════════════════════════════

    const ML_ORDERS_TABLE    = 'koux_ml_orders';
    const ML_CLAIMS_TABLE    = 'koux_ml_claims';
    const ML_MESSAGES_TABLE  = 'koux_ml_messages';
    const ML_QUESTIONS_TABLE = 'koux_ml_questions';

    private static function create_ml_orders_table() {
        global $wpdb;
        $table = $wpdb->prefix . self::ML_ORDERS_TABLE;
        $charset = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE IF NOT EXISTS {$table} (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            ml_order_id VARCHAR(64) NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'pending',
            raw_json LONGTEXT NOT NULL,
            processed TINYINT(1) NOT NULL DEFAULT 0,
            processed_at DATETIME NULL,
            last_status_change DATETIME NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_ml_order_id (ml_order_id),
            KEY idx_processed (processed, created_at),
            KEY idx_last_status_change (last_status_change)
        ) {$charset};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);
    }

    private static function create_ml_claims_table() {
        global $wpdb;
        $table = $wpdb->prefix . self::ML_CLAIMS_TABLE;
        $charset = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE IF NOT EXISTS {$table} (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            ml_claim_id VARCHAR(64) NOT NULL,
            ml_order_id VARCHAR(64) NOT NULL,
            claim_type VARCHAR(30) NOT NULL DEFAULT '',
            status VARCHAR(20) NOT NULL DEFAULT 'open',
            raw_json LONGTEXT NOT NULL,
            processed TINYINT(1) NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_ml_claim (ml_claim_id, ml_order_id),
            KEY idx_processed (processed),
            KEY idx_order_id (ml_order_id)
        ) {$charset};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);
    }

    private static function create_ml_messages_table() {
        global $wpdb;
        $table = $wpdb->prefix . self::ML_MESSAGES_TABLE;
        $charset = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE IF NOT EXISTS {$table} (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            ml_message_id VARCHAR(64) NOT NULL,
            ml_order_id VARCHAR(64) NOT NULL,
            sender_role VARCHAR(20) NOT NULL DEFAULT 'buyer',
            sender_name VARCHAR(120) NOT NULL DEFAULT '',
            message_text LONGTEXT NOT NULL,
            is_unread TINYINT(1) NOT NULL DEFAULT 1,
            raw_json LONGTEXT NOT NULL,
            processed TINYINT(1) NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_ml_message (ml_message_id, ml_order_id),
            KEY idx_processed (processed),
            KEY idx_order_id (ml_order_id)
        ) {$charset};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);
    }

    private static function create_ml_questions_table() {
        global $wpdb;
        $table = $wpdb->prefix . self::ML_QUESTIONS_TABLE;
        $charset = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE IF NOT EXISTS {$table} (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            ml_question_id VARCHAR(64) NOT NULL,
            ml_item_id VARCHAR(64) NOT NULL DEFAULT '',
            ml_item_title VARCHAR(255) NOT NULL DEFAULT '',
            question_text LONGTEXT NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'unanswered',
            answer_text LONGTEXT NOT NULL,
            raw_json LONGTEXT NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_ml_question (ml_question_id),
            KEY idx_status (status)
        ) {$charset};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);
    }


    // ═══════════════════════════════════════════════════════════
    //  ADMIN MENU
    // ═══════════════════════════════════════════════════════════

    // ═══════════════════════════════════════════════════════════
    //  ADMIN MENU
    // ═══════════════════════════════════════════════════════════

    public static function admin_menu() {
        // 🏢 Koux Flexible (Sincronización & Negocio)
        add_menu_page(
            'Koux Flexible Sync v1',
            'Koux Flexible v1',
            'manage_woocommerce',
            'koux-flexible-sync',
            [__CLASS__, 'render_page'],
            'dashicons-update',
            30
        );
    }

    // ═══════════════════════════════════════════════════════════
    //  SETTINGS
    // ═══════════════════════════════════════════════════════════

    public static function register_settings() {
        // 🏢 1. Koux Flexible - Opciones de Negocio
        register_setting(self::OPT_GROUP, self::OPT_KEY, [
            'type' => 'array',
            'sanitize_callback' => [__CLASS__, 'sanitize_options'],
            'default' => self::default_options(),
        ]);
    }

    /**
     * Opciones de Negocio (koux_wc_sync_options)
     */
    private static function default_options() {
        return [
            // Price sync
            'api_key'              => '',
            'api_secret'           => '',
            'max_skew_seconds'     => 300,
            // MySQL conexión remota (Django)
            'db_host'              => '',
            'db_port'              => '3306',
            'db_name'              => '',
            'db_user'              => '',
            'db_password'          => '',
            // Garantía
            'garantia_anios'       => 1,
            'garantia_terminos'    => '',
            // Mercado Libre
            'ml_app_id'            => '',
            'ml_client_secret'     => '',
            'ml_site_id'           => 'MLA',
            'ml_timeout_s'         => 25,
            'ml_access_token'      => '',
            'ml_refresh_token'     => '',
            'ml_expires_at'        => 0,
            'ml_seller_id'         => '',
            // Pricing (Lógica Financiera)
            'pricing_enabled'          => true,
            'pricing_enable_cart'      => true,
            'pricing_enable_frontend'  => true,
            'pricing_inflation_factor' => '1.42857',
            'pricing_cash_discount'    => 30,
            'pricing_installments'     => 6,
            'pricing_mp_methods'       => 'woo-mercado-pago-basic,woo-mercado-pago-custom,woo-mercado-pago-ticket',
            // Mayorista (Lógica B2B)
            'wholesale_enabled'          => false,
            'wholesale_slug'             => 'mayorista',
            'wholesale_discount_percent' => 20,
            'wholesale_menu_items'       => '',
            // Invoice Automation
            'deepseek_api_key'         => '',
            'stats_webhook_url'        => '',
            'stats_webhook_api_key'    => '',
            'stats_webhook_api_secret' => '',
            'invoice_temp_dir'         => '',
            // KouxCheckout (Datos de Negocio & Banco)
            'koux_checkout_enabled'          => false,
            'koux_checkout_thankyou'         => true,
            'koux_checkout_mode'             => 'production',
            'koux_checkout_transfer_cbu'     => '',
            'koux_checkout_transfer_titular' => '',
            'koux_checkout_pickup_address'   => 'Malabia 15, Villa Crespo, C.A.B.A.',
            'koux_checkout_require_document' => true,
            'koux_checkout_notes'            => false,
        ];
    }

    /**
     * Opciones de Prontera SPA / Theme (prontera_spa_options)
     */
    public static function default_spa_options() {
        return [
            // Estilos visuales de Precios
            'pricing_cash_label'         => 'en efectivo',
            'pricing_installment_prefix' => 'pagos de',
            'pricing_total_prefix'       => '(',
            'pricing_total_suffix'       => ')',
            'pricing_cash_color'         => '#a8f0c6',
            'pricing_installment_color'  => '#FFD700',
            'pricing_text_color'         => '#ffffff',
            // Mayorista Visual
            'wholesale_label'            => 'Precio mayorista',
            'wholesale_price_color'      => '#00d4aa',
            // Size Chart (Tabla de Talles)
            'size_chart_urls'              => [],
            'size_chart_button_text'       => '📐 Tabla de Talles',
            'size_chart_button_text_color'  => '#000000',
            'size_chart_button_bg_color'    => '#eeee22',
            // Checkout SPA / Apariencia
            'koux_checkout_theme'          => 'dark',
            'koux_checkout_accent_color'   => '#a8f0c6',
            'koux_checkout_trust_badges'   => true,
            'koux_checkout_transfer_label' => 'Transferencia Bancaria',
            'koux_checkout_transfer_desc'  => 'Precio especial por pago directo. Acreditación en 24hs.',
            'koux_checkout_mp_label'       => 'Tarjeta de Crédito / Débito',
            'koux_checkout_mp_desc'        => 'Todas las tarjetas. Hasta 6 cuotas sin interés.',
        ] + Koux_Catalogo_Beta::default_options();
    }

    public static function sanitize_options($opts) {
        $existing = get_option(self::OPT_KEY, []);
        if (is_array($existing)) {
            $opts = array_merge($existing, $opts);
        }

        $clean = [];
        // Price sync
        $clean['api_key']          = sanitize_text_field(trim($opts['api_key'] ?? ''));
        $clean['api_secret']       = sanitize_text_field(trim($opts['api_secret'] ?? ''));
        $clean['max_skew_seconds'] = intval($opts['max_skew_seconds'] ?? 300);
        if ($clean['max_skew_seconds'] <= 0) $clean['max_skew_seconds'] = 300;

        // MySQL
        $clean['db_host']     = sanitize_text_field(trim($opts['db_host'] ?? ''));
        $clean['db_port']     = intval($opts['db_port'] ?? 3306);
        if ($clean['db_port'] <= 0) $clean['db_port'] = 3306;
        $clean['db_name']     = sanitize_text_field(trim($opts['db_name'] ?? ''));
        $clean['db_user']     = sanitize_text_field(trim($opts['db_user'] ?? ''));
        $clean['db_password'] = $opts['db_password'] ?? '';

        // Garantía
        $clean['garantia_anios']    = max(0, intval($opts['garantia_anios'] ?? 1));
        $clean['garantia_terminos'] = wp_kses_post($opts['garantia_terminos'] ?? '');

        // Mercado Libre (config)
        $clean['ml_app_id']        = sanitize_text_field(trim($opts['ml_app_id'] ?? ''));
        $clean['ml_client_secret'] = sanitize_text_field(trim($opts['ml_client_secret'] ?? ''));
        $clean['ml_site_id']       = sanitize_text_field(trim($opts['ml_site_id'] ?? 'MLA'));
        $clean['ml_timeout_s']     = intval($opts['ml_timeout_s'] ?? 25);
        if ($clean['ml_timeout_s'] <= 0) $clean['ml_timeout_s'] = 25;
        $clean['ml_access_token']  = $opts['ml_access_token'] ?? '';
        $clean['ml_refresh_token'] = $opts['ml_refresh_token'] ?? '';
        $clean['ml_expires_at']    = intval($opts['ml_expires_at'] ?? 0);
        $clean['ml_seller_id']     = sanitize_text_field(trim($opts['ml_seller_id'] ?? ''));

        // Pricing logic
        $clean['pricing_enabled']          = !empty($opts['pricing_enabled']);
        $clean['pricing_enable_cart']      = !empty($opts['pricing_enable_cart']);
        $clean['pricing_enable_frontend']  = !empty($opts['pricing_enable_frontend']);
        $clean['pricing_inflation_factor'] = str_replace(',', '.', trim(strval($opts['pricing_inflation_factor'] ?? '1.42857')));
        $factor = floatval($clean['pricing_inflation_factor']);
        if ($factor <= 0) $factor = 1.42857;
        $clean['pricing_inflation_factor'] = (string) $factor;
        $clean['pricing_cash_discount']    = intval($opts['pricing_cash_discount'] ?? 30);
        if ($clean['pricing_cash_discount'] < 0 || $clean['pricing_cash_discount'] > 100) $clean['pricing_cash_discount'] = 30;
        $clean['pricing_installments']     = max(1, intval($opts['pricing_installments'] ?? 6));
        $clean['pricing_mp_methods']       = sanitize_text_field(trim($opts['pricing_mp_methods'] ?? ''));

        // Mayorista logic
        $clean['wholesale_enabled']          = !empty($opts['wholesale_enabled']);
        $clean['wholesale_slug']             = sanitize_title_with_dashes(trim($opts['wholesale_slug'] ?? 'mayorista'));
        if (empty($clean['wholesale_slug'])) $clean['wholesale_slug'] = 'mayorista';
        $clean['wholesale_discount_percent'] = intval($opts['wholesale_discount_percent'] ?? 20);
        if ($clean['wholesale_discount_percent'] < 0 || $clean['wholesale_discount_percent'] > 100) $clean['wholesale_discount_percent'] = 20;
        $clean['wholesale_menu_items']       = sanitize_textarea_field($opts['wholesale_menu_items'] ?? '');

        // Invoice Automation
        $clean['deepseek_api_key']         = sanitize_text_field(trim($opts['deepseek_api_key'] ?? ''));
        $clean['stats_webhook_url']        = esc_url_raw(trim($opts['stats_webhook_url'] ?? ''));
        $clean['stats_webhook_api_key']    = sanitize_text_field(trim($opts['stats_webhook_api_key'] ?? ''));
        $clean['stats_webhook_api_secret'] = sanitize_text_field(trim($opts['stats_webhook_api_secret'] ?? ''));
        $clean['invoice_temp_dir']         = sanitize_text_field(trim($opts['invoice_temp_dir'] ?? ''));

        // KouxCheckout business logic
        $clean['koux_checkout_enabled']          = !empty($opts['koux_checkout_enabled']);
        $clean['koux_checkout_thankyou']         = !empty($opts['koux_checkout_thankyou']);
        $clean['koux_checkout_mode']             = in_array($opts['koux_checkout_mode'] ?? 'production', ['production', 'test'], true) ? $opts['koux_checkout_mode'] : 'production';
        $clean['koux_checkout_transfer_cbu']     = sanitize_text_field(trim($opts['koux_checkout_transfer_cbu'] ?? ''));
        $clean['koux_checkout_transfer_titular'] = sanitize_text_field(trim($opts['koux_checkout_transfer_titular'] ?? ''));
        $clean['koux_checkout_pickup_address']   = sanitize_text_field(trim($opts['koux_checkout_pickup_address'] ?? ''));
        $clean['koux_checkout_require_document'] = !empty($opts['koux_checkout_require_document']);
        $clean['koux_checkout_notes']            = !empty($opts['koux_checkout_notes']);

        return $clean;
    }

    public static function sanitize_spa_options($opts) {
        $existing = get_option(self::SPA_OPT_KEY, []);
        if (is_array($existing)) {
            $opts = array_merge($existing, $opts);
        }

        $clean = [];

        // Pricing visual
        $clean['pricing_cash_label']         = sanitize_text_field(trim($opts['pricing_cash_label'] ?? 'en efectivo'));
        $clean['pricing_installment_prefix'] = sanitize_text_field(trim($opts['pricing_installment_prefix'] ?? 'pagos de'));
        $clean['pricing_total_prefix']       = sanitize_text_field(trim($opts['pricing_total_prefix'] ?? '('));
        $clean['pricing_total_suffix']       = sanitize_text_field(trim($opts['pricing_total_suffix'] ?? ')'));
        $clean['pricing_cash_color']         = sanitize_hex_color($opts['pricing_cash_color'] ?? '#a8f0c6') ?: '#a8f0c6';
        $clean['pricing_installment_color']  = sanitize_hex_color($opts['pricing_installment_color'] ?? '#FFD700') ?: '#FFD700';
        $clean['pricing_text_color']         = sanitize_hex_color($opts['pricing_text_color'] ?? '#ffffff') ?: '#ffffff';

        // Mayorista visual
        $clean['wholesale_label']            = sanitize_text_field(trim($opts['wholesale_label'] ?? 'Precio mayorista'));
        $clean['wholesale_price_color']      = sanitize_hex_color($opts['wholesale_price_color'] ?? '#00d4aa') ?: '#00d4aa';

        // Size Chart
        $clean['size_chart_urls'] = [];
        $raw_urls = $opts['size_chart_urls'] ?? [];
        if (is_array($raw_urls)) {
            foreach ($raw_urls as $cat_id => $url) {
                $cat_id = intval($cat_id);
                $val = trim($url);
                if ($cat_id > 0 && !empty($val)) {
                    if (in_array($val, ['html_masculino', 'html_ramona', 'masculino', 'ramona', 'femenino', 'none'], true)) {
                        $clean['size_chart_urls'][$cat_id] = $val;
                    } elseif (strpos($val, '<') !== false) {
                        $clean['size_chart_urls'][$cat_id] = wp_kses_post($val);
                    } else {
                        $clean['size_chart_urls'][$cat_id] = esc_url_raw($val);
                    }
                }
            }
        }
        $clean['size_chart_button_text']      = sanitize_text_field($opts['size_chart_button_text'] ?? '📐 Tabla de Talles');
        $clean['size_chart_button_text_color'] = sanitize_hex_color($opts['size_chart_button_text_color'] ?? '#000000') ?: '#000000';
        $clean['size_chart_button_bg_color']   = sanitize_hex_color($opts['size_chart_button_bg_color'] ?? '#eeee22') ?: '#eeee22';

        // KouxCheckout SPA / Apariencia
        $clean['koux_checkout_theme']          = in_array($opts['koux_checkout_theme'] ?? 'dark', ['dark', 'light', 'minimal'], true) ? $opts['koux_checkout_theme'] : 'dark';
        $clean['koux_checkout_accent_color']   = sanitize_hex_color($opts['koux_checkout_accent_color'] ?? '#a8f0c6') ?: '#a8f0c6';
        $clean['koux_checkout_trust_badges']   = !empty($opts['koux_checkout_trust_badges']);
        $clean['koux_checkout_transfer_label'] = sanitize_text_field(trim($opts['koux_checkout_transfer_label'] ?? 'Transferencia Bancaria'));
        $clean['koux_checkout_transfer_desc']  = sanitize_text_field(trim($opts['koux_checkout_transfer_desc'] ?? 'Precio especial por pago directo. Acreditación en 24hs.'));
        $clean['koux_checkout_mp_label']       = sanitize_text_field(trim($opts['koux_checkout_mp_label'] ?? 'Tarjeta de Crédito / Débito'));
        $clean['koux_checkout_mp_desc']        = sanitize_text_field(trim($opts['koux_checkout_mp_desc'] ?? 'Todas las tarjetas. Hasta 6 cuotas sin interés.'));

        // Catálogo Beta
        Koux_Catalogo_Beta::sanitize_into($clean, $opts);

        return $clean;
    }

    public static function get_options() {
        $opts = get_option(self::OPT_KEY, []);
        return wp_parse_args($opts, self::default_options());
    }

    public static function get_spa_options() {
        $spa_opts = get_option(self::SPA_OPT_KEY, null);
        if ($spa_opts === null || empty($spa_opts)) {
            // Auto-migration from legacy single option key if present
            $legacy = get_option(self::OPT_KEY, []);
            if (!empty($legacy)) {
                $spa_opts = [];
                $spa_keys_exact = [
                    'pricing_cash_label', 'pricing_installment_prefix', 'pricing_total_prefix', 'pricing_total_suffix',
                    'pricing_cash_color', 'pricing_installment_color', 'pricing_text_color',
                    'wholesale_label', 'wholesale_price_color',
                    'size_chart_urls', 'size_chart_button_text', 'size_chart_button_text_color', 'size_chart_button_bg_color',
                    'koux_checkout_theme', 'koux_checkout_accent_color', 'koux_checkout_trust_badges',
                    'koux_checkout_transfer_label', 'koux_checkout_transfer_desc', 'koux_checkout_mp_label', 'koux_checkout_mp_desc',
                ];
                foreach ($legacy as $k => $v) {
                    if (strpos($k, 'catalogo_beta_') === 0 || strpos($k, 'size_chart_') === 0 || in_array($k, $spa_keys_exact, true)) {
                        $spa_opts[$k] = $v;
                    }
                }
                if (!empty($spa_opts)) {
                    update_option(self::SPA_OPT_KEY, $spa_opts);
                }
            }
        }
        return wp_parse_args($spa_opts ?: [], self::default_spa_options());
    }

    public static function get_combined_options() {
        return array_merge(self::get_options(), self::get_spa_options());
    }


    private static function admin_notice($type, $msg) {
        printf('<div class="notice notice-%s"><p>%s</p></div>', esc_attr($type), wp_kses_post($msg));
    }

    // ═══════════════════════════════════════════════════════════
    //  HELPERS
    // ═══════════════════════════════════════════════════════════

    private static function hmac_signature($timestamp, $body, $secret) {
        $data = $timestamp . "\n" . $body;
        return hash_hmac('sha256', $data, $secret);
    }

    private static function generate_token($bytes) {
        return bin2hex(random_bytes($bytes));
    }

    // ═══════════════════════════════════════════════════════════
    //  MYSQL CONNECTION (Lazy, singleton per request)
    // ═══════════════════════════════════════════════════════════

    private static function db_connect() {
        if (self::$mysqli !== null) {
            return self::$mysqli;
        }
        $opts = self::get_options();
        if (empty($opts['db_host']) || empty($opts['db_name']) || empty($opts['db_user'])) {
            self::$mysqli_error = 'Faltan datos de conexión a la base de datos.';
            return null;
        }

        $host = $opts['db_host'];
        $port = (int) $opts['db_port'];

        $mysqli = @new mysqli();
        if (defined('MYSQLI_OPT_CONNECT_TIMEOUT')) {
            $mysqli->options(MYSQLI_OPT_CONNECT_TIMEOUT, 5);
        }
        $mysqli->real_connect($host, $opts['db_user'], $opts['db_password'], $opts['db_name'], $port);
        if ($mysqli->connect_error) {
            self::$mysqli_error = 'Error de conexión MySQL: ' . $mysqli->connect_error;
            return null;
        }

        $mysqli->set_charset('utf8mb4');
        self::$mysqli = $mysqli;
        return $mysqli;
    }

    private static function db_query($sql, $types = '', $params = []) {
        $mysqli = self::db_connect();
        if (!$mysqli) return null;

        $stmt = $mysqli->prepare($sql);
        if (!$stmt) {
            self::$mysqli_error = 'Query prepare error: ' . $mysqli->error;
            return null;
        }

        if ($types && $params) {
            $stmt->bind_param($types, ...$params);
        }

        if (!$stmt->execute()) {
            self::$mysqli_error = 'Query execute error: ' . $stmt->error;
            $stmt->close();
            return null;
        }

        $result = $stmt->get_result();
        $stmt->close();
        return $result;
    }

    private static function db_disconnect() {
        if (self::$mysqli) {
            self::$mysqli->close();
            self::$mysqli = null;
        }
        self::$mysqli_error = '';
    }

    /**
     * Public accessor for the lazy MySQL connection (Django).
     * Used by Invoice Automation module classes.
     *
     * @return mysqli|null
     */
    public static function get_db_connection() {
        return self::db_connect();
    }

    public static function test_db_connection() {
        $mysqli = self::db_connect();
        if (!$mysqli) {
            return [false, self::$mysqli_error];
        }
        return [true, 'Conexión exitosa a ' . self::get_options()['db_name'] . '@' . self::get_options()['db_host']];
    }

    public static function ajax_test_db_connection() {
        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error('No autorizado.');
            return;
        }
        check_admin_referer('koux_test_db_nonce', 'koux_test_db_nonce');

        $host = sanitize_text_field($_POST['db_host'] ?? '');
        $port = intval($_POST['db_port'] ?? 3306);
        $name = sanitize_text_field($_POST['db_name'] ?? '');
        $user = sanitize_text_field($_POST['db_user'] ?? '');
        $pass = $_POST['db_password'] ?? '';

        if (!$host || !$name || !$user) {
            wp_send_json_error('Faltan datos de conexión.');
            return;
        }

        $mysqli = @new mysqli($host, $user, $pass, $name, $port);
        if ($mysqli->connect_error) {
            wp_send_json_error('Error: ' . $mysqli->connect_error);
            return;
        }
        $mysqli->close();
        wp_send_json_success('Conexión exitosa a ' . $name . '@' . $host);
    }

    // ═══════════════════════════════════════════════════════════
    //  REST API – ALL ROUTES
    // ═══════════════════════════════════════════════════════════

    public static function register_rest_routes() {
        // Price sync
        register_rest_route(self::REST_NS, '/prices', [
            'methods'             => 'POST',
            'callback'            => [__CLASS__, 'rest_prices'],
            'permission_callback' => '__return_true',
        ]);

        // ML OAuth
        register_rest_route(self::REST_NS, '/ml/oauth/start', [
            'methods'             => 'GET',
            'callback'            => [__CLASS__, 'rest_ml_oauth_start'],
            'permission_callback' => '__return_true',
        ]);
        register_rest_route(self::REST_NS, '/ml/oauth/callback', [
            'methods'             => 'GET',
            'callback'            => [__CLASS__, 'rest_ml_oauth_callback'],
            'permission_callback' => '__return_true',
        ]);
        register_rest_route(self::REST_NS, '/ml/oauth/status', [
            'methods'             => 'GET',
            'callback'            => [__CLASS__, 'rest_ml_oauth_status'],
            'permission_callback' => '__return_true',
        ]);

        // ML Orders – para Django pull (protegidos con HMAC)
        // ML status-updates (must be registered BEFORE /ml/orders/{ml_order_id})
        register_rest_route(self::REST_NS, '/ml/orders/status-updates', [
            'methods'             => 'GET',
            'callback'            => [__CLASS__, 'rest_ml_status_updates'],
            'permission_callback' => '__return_true',
        ]);
        register_rest_route(self::REST_NS, '/ml/orders', [
            'methods'             => 'GET',
            'callback'            => [__CLASS__, 'rest_ml_orders_list'],
            'permission_callback' => '__return_true',
        ]);
        register_rest_route(self::REST_NS, '/ml/orders/(?P<ml_order_id>[a-zA-Z0-9\-_]+)', [
            'methods'             => 'GET',
            'callback'            => [__CLASS__, 'rest_ml_orders_get'],
            'permission_callback' => '__return_true',
        ]);
        register_rest_route(self::REST_NS, '/ml/orders/(?P<ml_order_id>[a-zA-Z0-9\-_]+)/processed', [
            'methods'             => 'POST',
            'callback'            => [__CLASS__, 'rest_ml_orders_mark_processed'],
            'permission_callback' => '__return_true',
        ]);

        // ML sync (trigger manual)
        register_rest_route(self::REST_NS, '/ml/sync', [
            'methods'             => 'POST',
            'callback'            => [__CLASS__, 'rest_ml_sync'],
            'permission_callback' => '__return_true',
        ]);

        // ML Messages
        register_rest_route(self::REST_NS, '/ml/messages', [
            'methods'             => 'GET',
            'callback'            => [__CLASS__, 'rest_ml_messages_list'],
            'permission_callback' => '__return_true',
        ]);
        register_rest_route(self::REST_NS, '/ml/messages/reply', [
            'methods'             => 'POST',
            'callback'            => [__CLASS__, 'rest_ml_messages_reply'],
            'permission_callback' => '__return_true',
        ]);
        register_rest_route(self::REST_NS, '/ml/messages/(?P<ml_message_id>[a-zA-Z0-9\-_]+)/processed', [
            'methods'             => 'POST',
            'callback'            => [__CLASS__, 'rest_ml_messages_mark_processed'],
            'permission_callback' => '__return_true',
        ]);

        // ML Questions
        register_rest_route(self::REST_NS, '/ml/questions/pending', [
            'methods'             => 'GET',
            'callback'            => [__CLASS__, 'rest_ml_questions_pending'],
            'permission_callback' => '__return_true',
        ]);
        register_rest_route(self::REST_NS, '/ml/questions/reply', [
            'methods'             => 'POST',
            'callback'            => [__CLASS__, 'rest_ml_questions_reply'],
            'permission_callback' => '__return_true',
        ]);

        // ML Claims
        register_rest_route(self::REST_NS, '/ml/claims', [
            'methods'             => 'GET',
            'callback'            => [__CLASS__, 'rest_ml_claims_list'],
            'permission_callback' => '__return_true',
        ]);
        register_rest_route(self::REST_NS, '/ml/claims/(?P<ml_claim_id>[a-zA-Z0-9\-_]+)/processed', [
            'methods'             => 'POST',
            'callback'            => [__CLASS__, 'rest_ml_claims_mark_processed'],
            'permission_callback' => '__return_true',
        ]);

        // ML Webhooks (notificaciones de ML → WP)
        register_rest_route(self::REST_NS, '/ml/webhooks', [
            'methods'             => 'POST',
            'callback'            => [__CLASS__, 'rest_ml_webhooks'],
            'permission_callback' => '__return_true',
        ]);

        // ML Shipments tracking update (Django → WP → ML)
        register_rest_route(self::REST_NS, '/ml/shipments/(?P<shipment_id>[a-zA-Z0-9\-_]+)/tracking', [
            'methods'             => 'POST',
            'callback'            => [__CLASS__, 'rest_ml_shipment_tracking'],
            'permission_callback' => '__return_true',
        ]);

        // ML Shipment Label download (Django → WP → ML)
        register_rest_route(self::REST_NS, '/ml/shipments/(?P<shipment_id>[a-zA-Z0-9\-_]+)/label', [
            'methods'             => 'GET',
            'callback'            => [__CLASS__, 'rest_ml_shipment_label'],
            'permission_callback' => '__return_true',
        ]);

        // ML Items / Publications management (Django → WP → ML)
        register_rest_route(self::REST_NS, '/ml/items', [
            'methods'             => 'GET',
            'callback'            => [__CLASS__, 'rest_ml_items_list'],
            'permission_callback' => '__return_true',
        ]);
        register_rest_route(self::REST_NS, '/ml/items', [
            'methods'             => 'POST',
            'callback'            => [__CLASS__, 'rest_ml_items_create'],
            'permission_callback' => '__return_true',
        ]);
        register_rest_route(self::REST_NS, '/ml/items/validate', [
            'methods'             => 'POST',
            'callback'            => [__CLASS__, 'rest_ml_items_validate'],
            'permission_callback' => '__return_true',
        ]);
        register_rest_route(self::REST_NS, '/ml/items/bulk-update-prices', [
            'methods'             => 'POST',
            'callback'            => [__CLASS__, 'rest_ml_items_bulk_update_prices'],
            'permission_callback' => '__return_true',
        ]);
        register_rest_route(self::REST_NS, '/ml/items/(?P<item_id>[a-zA-Z0-9\-_]+)', [
            'methods'             => 'GET',
            'callback'            => [__CLASS__, 'rest_ml_items_get'],
            'permission_callback' => '__return_true',
        ]);
        register_rest_route(self::REST_NS, '/ml/items/(?P<item_id>[a-zA-Z0-9\-_]+)', [
            'methods'             => 'PUT',
            'callback'            => [__CLASS__, 'rest_ml_items_update'],
            'permission_callback' => '__return_true',
        ]);
        register_rest_route(self::REST_NS, '/ml/items/(?P<item_id>[a-zA-Z0-9\-_]+)/description', [
            'methods'             => 'PUT',
            'callback'            => [__CLASS__, 'rest_ml_items_update_description'],
            'permission_callback' => '__return_true',
        ]);
        register_rest_route(self::REST_NS, '/ml/items/(?P<item_id>[a-zA-Z0-9\-_]+)/pictures', [
            'methods'             => 'PUT',
            'callback'            => [__CLASS__, 'rest_ml_items_update_pictures'],
            'permission_callback' => '__return_true',
        ]);

        // Plugin self-update (Django → WP push)
        register_rest_route(self::REST_NS, '/plugin-update', [
            'methods'             => 'POST',
            'callback'            => [__CLASS__, 'rest_plugin_update'],
            'permission_callback' => '__return_true',
        ]);

        // Theme self-update (Django → WP push)
        register_rest_route(self::REST_NS, '/theme-update', [
            'methods'             => 'POST',
            'callback'            => [__CLASS__, 'rest_theme_update'],
            'permission_callback' => '__return_true',
        ]);

        // Uruguay PWA manifest
        register_rest_route(self::REST_NS, '/uruguay-manifest', [
            'methods'             => 'GET',
            'callback'            => [__CLASS__, 'rest_uruguay_manifest'],
            'permission_callback' => '__return_true',
        ]);
    }

    // ═══════════════════════════════════════════════════════════
    //  HMAC AUTH (shared with price sync and ML endpoints)
    // ═══════════════════════════════════════════════════════════

    /**
     * Verifica HMAC auth. Para ML GET requests sin body, usa '' como body.
     * Devuelve true o WP_Error.
     */
    private static function auth_ok($request, $raw_body = '') {
        $opts = self::get_options();
        $api_key = $opts['api_key'] ?? '';
        $api_secret = $opts['api_secret'] ?? '';
        $max_skew = intval($opts['max_skew_seconds'] ?? 300);
        if (!$api_key || !$api_secret) {
            return new WP_Error('koux_sync_auth', 'Plugin no configurado: generá credenciales en WooCommerce → Koux Flexible Sync.', ['status' => 500]);
        }

        $hdr_key = $request->get_header('x-koux-apikey');
        $hdr_ts  = $request->get_header('x-koux-timestamp');
        $hdr_sig = $request->get_header('x-koux-signature');
        if (!$hdr_key || !$hdr_ts || !$hdr_sig) {
            return new WP_Error('koux_sync_auth', 'Faltan headers de autenticación.', ['status' => 401]);
        }
        if (!hash_equals($api_key, trim($hdr_key))) {
            return new WP_Error('koux_sync_auth', 'API key inválida.', ['status' => 401]);
        }

        $ts = intval($hdr_ts);
        $now = time();
        if ($ts <= 0 || abs($now - $ts) > $max_skew) {
            return new WP_Error('koux_sync_auth', 'Timestamp fuera de ventana.', ['status' => 401]);
        }

        $expected = self::hmac_signature($ts, $raw_body, $api_secret);
        if (!hash_equals($expected, trim($hdr_sig))) {
            return new WP_Error('koux_sync_auth', 'Firma inválida.', ['status' => 401]);
        }
        return true;
    }

    // ═══════════════════════════════════════════════════════════
    //  REST API – PRICE SYNC
    // ═══════════════════════════════════════════════════════════

    public static function rest_prices($request) {
        if (!class_exists('WC_Product')) {
            return new WP_Error('koux_sync', 'WooCommerce no está activo.', ['status' => 500]);
        }

        $raw = $request->get_body();
        $auth = self::auth_ok($request, $raw);
        if (is_wp_error($auth)) return $auth;

        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return new WP_Error('koux_sync', 'JSON inválido.', ['status' => 400]);
        }
        $items = $data['items'] ?? [];
        $dry = !empty($data['dry_run']);
        if (!is_array($items) || empty($items)) {
            return new WP_Error('koux_sync', 'Body debe incluir items[].', ['status' => 400]);
        }

        $updated = 0;
        $not_found = [];
        $not_variable = [];
        $missing_sku = [];
        $missing_variation = [];
        $errors = [];

        foreach ($items as $it) {
            $product_id = intval($it['product_id'] ?? 0);
            $sku = trim(strval($it['sku'] ?? ''));
            $price = strval($it['regular_price'] ?? '');
            if ($product_id <= 0 || $price === '') {
                $errors[] = ['item' => $it, 'error' => 'Faltan product_id/regular_price'];
                continue;
            }

            $product = wc_get_product($product_id);
            if (!$product) {
                $not_found[] = $product_id;
                continue;
            }

            $type = $product->get_type();
            if ($type === 'variable') {
                $variation_ids = $product->get_children();
                if ($sku !== '') {
                    $found_var = null;
                    foreach ($variation_ids as $vid) {
                        $v = wc_get_product($vid);
                        if (!$v) continue;
                        $vsku = trim($v->get_sku());
                        if ($vsku === '') continue;
                        if ($vsku === $sku) { $found_var = $v; break; }
                    }
                    if (!$found_var) {
                        $missing_variation[] = ['product_id' => $product_id, 'sku' => $sku];
                        continue;
                    }
                    if (!$dry) {
                        $found_var->set_regular_price($price);
                        $found_var->set_sale_price('');
                        $found_var->set_price($price);
                        $found_var->save();
                        if (class_exists('WC_Product_Variable')) {
                            WC_Product_Variable::sync($product_id);
                        }
                        wc_delete_product_transients($product_id);
                    }
                    $updated++;
                } else {
                    if (!$variation_ids) {
                        $missing_variation[] = ['product_id' => $product_id, 'sku' => ''];
                        continue;
                    }
                    if (!$dry) {
                        foreach ($variation_ids as $vid) {
                            $v = wc_get_product($vid);
                            if (!$v) continue;
                            $v->set_regular_price($price);
                            $v->set_sale_price('');
                            $v->set_price($price);
                            $v->save();
                            $updated++;
                        }
                        if (class_exists('WC_Product_Variable')) {
                            WC_Product_Variable::sync($product_id);
                        }
                        wc_delete_product_transients($product_id);
                    } else {
                        $updated += count($variation_ids);
                    }
                }
            } elseif ($type === 'simple') {
                if (!$dry) {
                    $product->set_regular_price($price);
                    $product->set_sale_price('');
                    $product->set_price($price);
                    $product->save();
                    wc_delete_product_transients($product_id);
                }
                $updated++;
            } else {
                $not_variable[] = ['product_id' => $product_id, 'type' => $type];
            }
        }

        if (!$dry && $updated > 0) {
            if (function_exists('rocket_clean_domain')) {
                rocket_clean_domain();
            }
            if (has_action('litespeed_purge_all')) {
                do_action('litespeed_purge_all');
            }
            if (function_exists('wp_cache_flush')) {
                wp_cache_flush();
            }
        }

        return [
            'ok'                => true,
            'dry_run'           => $dry,
            'updated'           => $updated,
            'not_found'         => array_values(array_unique($not_found)),
            'not_variable'      => $not_variable,
            'missing_sku'       => $missing_sku,
            'missing_variation' => $missing_variation,
            'errors'            => $errors,
        ];
    }

    // ═══════════════════════════════════════════════════════════
    //  MERCADO LIBRE – OAUTH
    // ═══════════════════════════════════════════════════════════

    private static function ml_authorization_url($state) {
        $opts = self::get_options();
        $app_id = $opts['ml_app_id'] ?? '';
        $redirect_uri = rest_url(self::REST_NS . '/ml/oauth/callback');
        $q = http_build_query([
            'response_type' => 'code',
            'client_id'     => $app_id,
            'redirect_uri'  => $redirect_uri,
            'state'         => $state,
        ]);
        return self::ML_AUTH_URL . '?' . $q;
    }

    private static function ml_exchange_code($code) {
        $opts = self::get_options();
        $app_id = $opts['ml_app_id'] ?? '';
        $secret = $opts['ml_client_secret'] ?? '';
        $redirect_uri = rest_url(self::REST_NS . '/ml/oauth/callback');
        $timeout = $opts['ml_timeout_s'] ?? 25;

        $data = [
            'grant_type'    => 'authorization_code',
            'client_id'     => $app_id,
            'client_secret' => $secret,
            'code'          => $code,
            'redirect_uri'  => $redirect_uri,
        ];

        $resp = wp_remote_post(self::ML_TOKEN_URL, [
            'body'    => $data,
            'timeout' => $timeout,
        ]);

        if (is_wp_error($resp)) {
            return new WP_Error('ml_api', 'Error de conexión con ML: ' . $resp->get_error_message());
        }
        $status = wp_remote_retrieve_response_code($resp);
        $body = wp_remote_retrieve_body($resp);
        if ($status !== 200) {
            return new WP_Error('ml_api', 'ML token HTTP ' . $status . ': ' . substr($body, 0, 400));
        }
        return json_decode($body, true);
    }

    private static function ml_refresh_token($refresh_token) {
        $opts = self::get_options();
        $app_id = $opts['ml_app_id'] ?? '';
        $secret = $opts['ml_client_secret'] ?? '';
        $timeout = $opts['ml_timeout_s'] ?? 25;

        $data = [
            'grant_type'    => 'refresh_token',
            'client_id'     => $app_id,
            'client_secret' => $secret,
            'refresh_token' => $refresh_token,
        ];

        $resp = wp_remote_post(self::ML_TOKEN_URL, [
            'body'    => $data,
            'timeout' => $timeout,
        ]);

        if (is_wp_error($resp)) {
            return new WP_Error('ml_api', 'ML refresh error: ' . $resp->get_error_message());
        }
        $status = wp_remote_retrieve_response_code($resp);
        $body = wp_remote_retrieve_body($resp);
        if ($status !== 200) {
            return new WP_Error('ml_api', 'ML refresh HTTP ' . $status . ': ' . substr($body, 0, 400));
        }
        return json_decode($body, true);
    }

    /**
     * Retorna access_token vigente, refrescándolo si es necesario.
     * Guarda en opciones. Si no hay token o falla, devuelve WP_Error.
     */
    private static function ml_ensure_fresh_token() {
        $opts = self::get_options();
        $access = $opts['ml_access_token'] ?? '';
        $refresh = $opts['ml_refresh_token'] ?? '';
        $expires_at = intval($opts['ml_expires_at'] ?? 0);

        if (empty($access) && empty($refresh)) {
            return new WP_Error('ml_auth', 'No hay token de Mercado Libre. Conectá la app desde WooCommerce → Koux Flexible Sync → Mercado Libre.');
        }

        // Si no ha expirado (con 60 segundos de margen), devolver actual
        if ($expires_at > 0 && $expires_at > (time() + 60)) {
            return $access;
        }

        if (empty($refresh)) {
            return new WP_Error('ml_auth', 'Token ML expirado sin refresh. Reconectá la app.');
        }

        $data = self::ml_refresh_token($refresh);
        if (is_wp_error($data)) {
            return $data;
        }

        $new_access = $data['access_token'] ?? '';
        $new_refresh = $data['refresh_token'] ?? $refresh;
        $exp_in = intval($data['expires_in'] ?? 0);

        $opts['ml_access_token'] = $new_access;
        $opts['ml_refresh_token'] = $new_refresh;
        $opts['ml_expires_at'] = time() + max($exp_in - 60, 300);
        update_option(self::OPT_KEY, $opts);

        return $new_access;
    }

    private static function ml_api_get($path, $access_token, $params = []) {
        $opts = self::get_options();
        $timeout = $opts['ml_timeout_s'] ?? 25;
        $url = self::ML_API . $path;
        if (!empty($params)) {
            $url .= '?' . http_build_query($params);
        }
        $resp = wp_remote_get($url, [
            'headers' => [
                'Authorization' => 'Bearer ' . $access_token,
            ],
            'timeout' => $timeout,
        ]);
        if (is_wp_error($resp)) {
            return new WP_Error('ml_api', 'ML API error: ' . $resp->get_error_message());
        }
        $status = wp_remote_retrieve_response_code($resp);
        $body = wp_remote_retrieve_body($resp);
        if ($status !== 200) {
            return new WP_Error('ml_api', 'ML API HTTP ' . $status . ' [' . $path . ']: ' . substr($body, 0, 400));
        }
        return json_decode($body, true);
    }

    private static function ml_api_put($path, $access_token, $data = []) {
        $opts = self::get_options();
        $timeout = $opts['ml_timeout_s'] ?? 25;
        $url = self::ML_API . $path;
        $resp = wp_remote_request($url, [
            'method'  => 'PUT',
            'headers' => [
                'Authorization' => 'Bearer ' . $access_token,
                'Content-Type'  => 'application/json',
            ],
            'body'    => json_encode($data, JSON_UNESCAPED_UNICODE),
            'timeout' => $timeout,
        ]);
        if (is_wp_error($resp)) {
            return new WP_Error('ml_api', 'ML API error: ' . $resp->get_error_message());
        }
        $status = wp_remote_retrieve_response_code($resp);
        $body = wp_remote_retrieve_body($resp);
        if ($status < 200 || $status >= 300) {
            return new WP_Error('ml_api', 'ML API HTTP ' . $status . ' [' . $path . ']: ' . substr($body, 0, 1200));
        }
        return json_decode($body, true);
    }

    private static function ml_api_post($path, $access_token, $data = []) {
        $opts = self::get_options();
        $timeout = $opts['ml_timeout_s'] ?? 25;
        $url = self::ML_API . $path;
        $resp = wp_remote_post($url, [
            'headers' => [
                'Authorization' => 'Bearer ' . $access_token,
                'Content-Type'  => 'application/json',
            ],
            'body'    => is_string($data) ? $data : json_encode($data, JSON_UNESCAPED_UNICODE),
            'timeout' => $timeout,
        ]);
        if (is_wp_error($resp)) {
            return new WP_Error('ml_api', 'ML API error: ' . $resp->get_error_message());
        }
        $status = wp_remote_retrieve_response_code($resp);
        $body = wp_remote_retrieve_body($resp);
        if ($status < 200 || $status >= 300) {
            return new WP_Error('ml_api', 'ML API HTTP ' . $status . ' [' . $path . ']: ' . substr($body, 0, 1200));
        }
        return json_decode($body, true);
    }

    private static function ml_get_my_user($access_token) {
        return self::ml_api_get('/users/me', $access_token);
    }

    private static function ml_search_items($access_token, $seller_id, $offset = 0, $limit = 50, $status = null, $query = null) {
        $params = [
            'offset' => max(0, $offset),
            'limit'  => min(100, max(1, $limit)),
        ];
        if (!empty($status)) {
            $params['status'] = $status;
        }
        if (!empty($query)) {
            $params['q'] = $query;
        }
        return self::ml_api_get('/users/' . urlencode($seller_id) . '/items/search', $access_token, $params);
    }

    private static function ml_search_orders($access_token, $seller_id, $offset = 0, $limit = 50) {
        return self::ml_api_get('/orders/search', $access_token, [
            'seller' => $seller_id,
            'offset' => max(0, $offset),
            'limit'  => min(50, max(1, $limit)),
        ]);
    }

    private static function ml_get_order($access_token, $order_id) {
        $order = self::ml_api_get('/orders/' . urlencode($order_id), $access_token);
        if (is_wp_error($order) || !is_array($order)) {
            return $order;
        }

        // Enriquecer con datos de facturación (DNI / CUIT)
        $billing = self::ml_api_get('/orders/' . urlencode($order_id) . '/billing_info', $access_token);
        if (!is_wp_error($billing) && is_array($billing)) {
            $order['billing_info'] = $billing;
        }

        // Enriquecer con dirección de entrega y datos de contacto de envío si hay shipment id
        $ship_id = $order['shipping']['id'] ?? null;
        if ($ship_id) {
            $shipment = self::ml_api_get('/shipments/' . urlencode($ship_id), $access_token);
            if (!is_wp_error($shipment) && is_array($shipment)) {
                $order['shipping'] = $shipment;
            }
        }

        return $order;
    }

    private static function ml_get_order_claims($access_token, $order_id) {
        return self::ml_api_get('/orders/' . urlencode($order_id) . '/claims', $access_token);
    }

    /**
     * Store claims in koux_ml_claims table (UPSERT by ml_claim_id + ml_order_id).
     */
    private static function ml_store_claims($ml_order_id, $claims) {
        global $wpdb;
        $table = $wpdb->prefix . self::ML_CLAIMS_TABLE;

        foreach ($claims as $claim) {
            $claim_id = strval($claim['id'] ?? '');
            if (empty($claim_id)) continue;

            $claim_type = substr(strval($claim['type'] ?? ''), 0, 30);
            $claim_status = substr(strval($claim['status'] ?? 'open'), 0, 20);
            $raw = json_encode($claim, JSON_UNESCAPED_UNICODE);

            // Check if exists
            $exists = $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$table} WHERE ml_claim_id = %s AND ml_order_id = %s",
                $claim_id,
                $ml_order_id
            ));

            if ($exists > 0) {
                $wpdb->update(
                    $table,
                    [
                        'status'   => $claim_status,
                        'raw_json' => $raw,
                    ],
                    [
                        'ml_claim_id' => $claim_id,
                        'ml_order_id' => $ml_order_id,
                    ],
                    ['%s', '%s'],
                    ['%s', '%s']
                );
            } else {
                $wpdb->insert($table, [
                    'ml_claim_id' => $claim_id,
                    'ml_order_id' => $ml_order_id,
                    'claim_type'  => $claim_type,
                    'status'      => $claim_status,
                    'raw_json'    => $raw,
                    'processed'   => 0,
                ]);
            }
        }
    }


    // ═══════════════════════════════════════════════════════════
    //  REST API – ML OAUTH
    // ═══════════════════════════════════════════════════════════

    public static function rest_ml_oauth_start($request) {
        $opts = self::get_options();
        if (empty($opts['ml_app_id']) || empty($opts['ml_client_secret'])) {
            return new WP_Error('ml_config', 'Configurá ML App ID y ML Client Secret en WooCommerce → Koux Flexible Sync → Mercado Libre.', ['status' => 400]);
        }
        $state = self::generate_token(24);
        // Store state in a transient (15 min TTL)
        set_transient('koux_ml_oauth_state_' . $state, $state, 900);
        $auth_url = self::ml_authorization_url($state);
        return new WP_REST_Response([
            'ok'      => true,
            'auth_url' => $auth_url,
        ]);
    }

    public static function rest_ml_oauth_callback($request) {
        $code = $request->get_param('code');
        $state = $request->get_param('state');
        $error = $request->get_param('error');

        if ($error) {
            return new WP_Error('ml_oauth', 'ML rechazó la autorización: ' . sanitize_text_field($error), ['status' => 400]);
        }
        if (!$code || !$state) {
            return new WP_Error('ml_oauth', 'Faltan parámetros code/state.', ['status' => 400]);
        }

        // Verify state
        $stored = get_transient('koux_ml_oauth_state_' . $state);
        if (!$stored || $stored !== $state) {
            return new WP_Error('ml_oauth', 'State inválido o expirado.', ['status' => 403]);
        }
        delete_transient('koux_ml_oauth_state_' . $state);

        $data = self::ml_exchange_code($code);
        if (is_wp_error($data)) {
            return $data;
        }

        $access = $data['access_token'] ?? '';
        $refresh = $data['refresh_token'] ?? '';
        $exp_in = intval($data['expires_in'] ?? 0);

        // Get seller info
        $me = self::ml_get_my_user($access);
        $seller_id = '';
        if (!is_wp_error($me) && isset($me['id'])) {
            $seller_id = strval($me['id']);
        }

        $opts = self::get_options();
        $opts['ml_access_token'] = $access;
        $opts['ml_refresh_token'] = $refresh;
        $opts['ml_expires_at'] = time() + max($exp_in - 60, 300);
        $opts['ml_seller_id'] = $seller_id;
        update_option(self::OPT_KEY, $opts);

        return new WP_REST_Response([
            'ok'        => true,
            'seller_id' => $seller_id,
            'message'   => 'Conexión con Mercado Libre exitosa.',
        ]);
    }

    public static function rest_ml_oauth_status($request) {
        $opts = self::get_options();
        $has_token = !empty($opts['ml_access_token']);
        $expires_at = intval($opts['ml_expires_at'] ?? 0);
        $remaining = max(0, $expires_at - time());

        return new WP_REST_Response([
            'ok'            => true,
            'connected'     => $has_token,
            'seller_id'     => $opts['ml_seller_id'] ?? '',
            'expires_at'    => $expires_at ? date('c', $expires_at) : null,
            'seconds_left'  => $remaining,
            'needs_refresh' => $has_token && $remaining < 3600,
        ]);
    }

    // ═══════════════════════════════════════════════════════════
    //  ML ORDERS SYNC (fetch from ML API, store in local table)
    // ═══════════════════════════════════════════════════════════

    public static function ml_sync_orders() {
        $token = self::ml_ensure_fresh_token();
        if (is_wp_error($token)) {
            error_log('KouX ML Sync: ' . $token->get_error_message());
            return ['ok' => false, 'error' => $token->get_error_message()];
        }

        $opts = self::get_options();
        $seller_id = $opts['ml_seller_id'] ?? '';
        if (empty($seller_id)) {
            $me = self::ml_get_my_user($token);
            if (is_wp_error($me)) {
                error_log('KouX ML Sync: no se pudo obtener seller_id');
                return ['ok' => false, 'error' => 'No se pudo obtener seller_id'];
            }
            $seller_id = strval($me['id'] ?? '');
            $opts['ml_seller_id'] = $seller_id;
            update_option(self::OPT_KEY, $opts);
        }

        global $wpdb;
        $table = $wpdb->prefix . self::ML_ORDERS_TABLE;
        $new_count = 0;
        $offset = 0;
        $limit = 50;
        $max_pages = 5; // limit to 250 orders per sync

        $now_gmt = current_time('mysql', 1);

        for ($page = 0; $page < $max_pages; $page++) {
            $data = self::ml_search_orders($token, $seller_id, $offset, $limit);
            if (is_wp_error($data)) {
                error_log('KouX ML Sync: search error: ' . $data->get_error_message());
                break;
            }

            $results = $data['results'] ?? [];
            if (empty($results)) break;

            foreach ($results as $order) {
                $ml_id = strval($order['id'] ?? '');
                $new_status = substr($order['status'] ?? 'pending', 0, 20);
                if (empty($ml_id)) continue;

                // Get full order detail
                $detail = self::ml_get_order($token, $ml_id);
                if (is_wp_error($detail)) continue;
                $raw = json_encode($detail, JSON_UNESCAPED_UNICODE);

                // FETCH CLAIMS for this order (legacy endpoint + mediations)
                $claims = self::ml_get_order_claims($token, $ml_id);
                if (!is_wp_error($claims) && !empty($claims)) {
                    self::ml_store_claims($ml_id, $claims);
                }
                if (!empty($detail['mediations']) && is_array($detail['mediations'])) {
                    $med_claims = [];
                    foreach ($detail['mediations'] as $med) {
                        $cid = strval($med['id'] ?? '');
                        if (!$cid) continue;
                        $c_detail = self::ml_api_get('/post-purchase/v1/claims/' . urlencode($cid), $token);
                        if (!is_wp_error($c_detail) && is_array($c_detail) && !empty($c_detail['id'])) {
                            $med_claims[] = $c_detail;
                        }
                    }
                    if (!empty($med_claims)) {
                        self::ml_store_claims($ml_id, $med_claims);
                    }
                }

                // Check if already exists → UPDATE, else INSERT
                $existing = $wpdb->get_row($wpdb->prepare(
                    "SELECT id, status FROM {$table} WHERE ml_order_id = %s",
                    $ml_id
                ), ARRAY_A);

                if ($existing) {
                    $update_data = [
                        'raw_json' => $raw,
                    ];
                    $update_types = ['%s'];

                    // Track status change
                    if ($existing['status'] !== $new_status) {
                        $update_data['status'] = $new_status;
                        $update_data['last_status_change'] = $now_gmt;
                        $update_types[] = '%s';
                        $update_types[] = '%s';
                    }

                    $wpdb->update(
                        $table,
                        $update_data,
                        ['id' => $existing['id']],
                        $update_types,
                        ['%d']
                    );
                } else {
                    $wpdb->insert($table, [
                        'ml_order_id'        => $ml_id,
                        'status'             => $new_status,
                        'raw_json'           => $raw,
                        'processed'          => 0,
                        'last_status_change' => $now_gmt,
                    ]);
                    $new_count++;
                }
            }

            $total = intval($data['paging']['total'] ?? 0);
            $offset += $limit;
            if ($offset >= $total) break;
        }

        return ['ok' => true, 'new_orders' => $new_count];
    }

    // ═══════════════════════════════════════════════════════════
    //  REST API – ML ORDERS (for Django pull, HMAC-protected)
    // ═══════════════════════════════════════════════════════════

    /**
     * Auth helper for ML endpoints that require HMAC.
     * GET requests without body: body = '' (empty string).
     * POST/PUT/PATCH requests: body = request body (or explicit $raw_body).
     */
    private static function ml_auth_check($request, $raw_body = null) {
        if ($raw_body !== null) {
            $body = $raw_body;
        } else {
            $method = strtoupper($request->get_method());
            $body = in_array($method, ['POST', 'PUT', 'PATCH'], true) ? $request->get_body() : '';
        }
        return self::auth_ok($request, $body);
    }

    public static function rest_ml_orders_list($request) {
        $auth = self::ml_auth_check($request);
        if (is_wp_error($auth)) return $auth;

        global $wpdb;
        $table = $wpdb->prefix . self::ML_ORDERS_TABLE;

        $limit = min(100, max(1, intval($request->get_param('limit') ?? 50)));
        $offset = max(0, intval($request->get_param('offset') ?? 0));

        $total = intval($wpdb->get_var(
            "SELECT COUNT(*) FROM {$table} WHERE processed = 0"
        ));

        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id, ml_order_id, status, raw_json, created_at
             FROM {$table}
             WHERE processed = 0
             ORDER BY created_at ASC
             LIMIT %d OFFSET %d",
            $limit,
            $offset
        ), ARRAY_A);

        $orders = [];
        foreach ($rows as $row) {
            $raw = json_decode($row['raw_json'], true);
            $orders[] = [
                'id'            => intval($row['id']),
                'ml_order_id'   => $row['ml_order_id'],
                'status'        => $row['status'],
                'date_created'  => $raw['date_created'] ?? null,
                'total_amount'  => $raw['total_amount'] ?? null,
                'currency_id'   => $raw['currency_id'] ?? 'ARS',
                'buyer'         => $raw['buyer'] ?? null,
                'order_items'   => $raw['order_items'] ?? [],
                'shipping'      => $raw['shipping'] ?? null,
                'payments'      => $raw['payments'] ?? [],
                'raw_json'      => $raw,
            ];
        }

        return new WP_REST_Response([
            'ok'     => true,
            'total'  => $total,
            'offset' => $offset,
            'limit'  => $limit,
            'orders' => $orders,
        ]);
    }

    public static function rest_ml_orders_get($request) {
        $auth = self::ml_auth_check($request);
        if (is_wp_error($auth)) return $auth;

        $ml_order_id = $request->get_param('ml_order_id');

        global $wpdb;
        $table = $wpdb->prefix . self::ML_ORDERS_TABLE;

        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT id, ml_order_id, status, raw_json, processed, created_at
             FROM {$table}
             WHERE ml_order_id = %s",
            $ml_order_id
        ), ARRAY_A);

        if (!$row) {
            return new WP_Error('ml_not_found', 'Orden ML no encontrada.', ['status' => 404]);
        }

        $raw = json_decode($row['raw_json'], true);
        $debug_log = [];

        // Si no tiene la clave billing_info o no tiene la clave receiver_address en shipping (debido a que se guardó antes de la actualización), forzar actualización
        if (!isset($raw['billing_info']) || (isset($raw['shipping']) && is_array($raw['shipping']) && !isset($raw['shipping']['receiver_address']))) {
            $debug_log[] = "refresh condition matched";
            $token = self::ml_ensure_fresh_token();
            if (is_wp_error($token)) {
                $debug_log[] = "token error: " . $token->get_error_message();
            } else {
                $debug_log[] = "token ok";
                $detail = self::ml_get_order($token, $ml_order_id);
                if (is_wp_error($detail)) {
                    $debug_log[] = "ml_get_order error: " . $detail->get_error_message();
                } else if (!is_array($detail)) {
                    $debug_log[] = "ml_get_order returned non-array";
                } else {
                    $debug_log[] = "ml_get_order ok. billing_info present: " . (isset($detail['billing_info']) ? 'yes' : 'no') . ". shipping.receiver_address present: " . (isset($detail['shipping']['receiver_address']) ? 'yes' : 'no');
                    $raw = $detail;
                    $updated = $wpdb->update(
                        $table,
                        ['raw_json' => json_encode($detail, JSON_UNESCAPED_UNICODE)],
                        ['ml_order_id' => $ml_order_id],
                        ['%s'],
                        ['%s']
                    );
                    $debug_log[] = "db update result: " . ($updated === false ? 'fail' : 'ok (' . $updated . ' rows)');
                }
            }
        } else {
            $debug_log[] = "refresh condition not matched (already enriched)";
        }

        return new WP_REST_Response([
            'ok'            => true,
            'id'            => intval($row['id']),
            'ml_order_id'   => $row['ml_order_id'],
            'processed'     => (bool) $row['processed'],
            'date_created'  => $raw['date_created'] ?? null,
            'order'         => $raw,
            '_debug'        => $debug_log,
        ]);
    }

    public static function rest_ml_orders_mark_processed($request) {
        $auth = self::ml_auth_check($request);
        if (is_wp_error($auth)) return $auth;

        $ml_order_id = $request->get_param('ml_order_id');

        global $wpdb;
        $table = $wpdb->prefix . self::ML_ORDERS_TABLE;

        $updated = $wpdb->update(
            $table,
            [
                'processed'    => 1,
                'processed_at' => current_time('mysql'),
            ],
            ['ml_order_id' => $ml_order_id],
            ['%d', '%s'],
            ['%s']
        );

        if ($updated === false) {
            return new WP_Error('ml_db_error', 'Error al actualizar la orden.', ['status' => 500]);
        }

        return new WP_REST_Response([
            'ok'    => true,
            'message' => 'Orden marcada como procesada.',
        ]);
    }

    public static function rest_ml_sync($request) {
        $auth = self::ml_auth_check($request);
        if (is_wp_error($auth)) return $auth;

        $result = self::ml_sync_orders();
        return new WP_REST_Response($result);
    }

    // ═══════════════════════════════════════════════════════════
    //  REST API – ML MESSAGES & QUESTIONS
    // ═══════════════════════════════════════════════════════════

    public static function ml_sync_all_attention() {
        self::ml_sync_orders();
        self::ml_sync_messages();
    }

    public static function ml_sync_messages() {
        $token = self::ml_ensure_fresh_token();
        if (is_wp_error($token)) return 0;

        $opts = self::get_options();
        $seller_id = strval($opts['ml_seller_id'] ?? '');
        if (!$seller_id) return 0;

        self::create_ml_messages_table();
        $unread = self::ml_api_get('/messages/unread', $token, ['role' => 'seller', 'tag' => 'post_sale']);
        if (is_wp_error($unread) || empty($unread['results'])) return 0;

        global $wpdb;
        $table = $wpdb->prefix . self::ML_MESSAGES_TABLE;
        $orders_table = $wpdb->prefix . self::ML_ORDERS_TABLE;
        $synced = 0;

        foreach ($unread['results'] as $item) {
            $resource = strval($item['resource'] ?? '');
            if (!$resource) continue;
            $pack_id = basename(dirname($resource));
            if (!$pack_id || !is_numeric($pack_id)) {
                $parts = explode('/', trim($resource, '/'));
                $pack_id = $parts[2] ?? '';
            }
            if (!$pack_id) continue;

            $pack_msgs = self::ml_api_get('/messages/packs/' . urlencode($pack_id) . '/sellers/' . urlencode($seller_id), $token, ['tag' => 'post_sale', 'limit' => 20]);
            if (is_wp_error($pack_msgs) || empty($pack_msgs['messages'])) continue;

            $ml_order_id = strval($wpdb->get_var($wpdb->prepare(
                "SELECT ml_order_id FROM {$orders_table} WHERE raw_json LIKE %s LIMIT 1",
                '%"pack_id":' . $wpdb->esc_like($pack_id) . '%'
            )) ?: $pack_id);

            foreach ($pack_msgs['messages'] as $msg) {
                $mid = strval($msg['id'] ?? '');
                if (!$mid) continue;
                $from_id = strval($msg['from']['user_id'] ?? '');
                $sender_role = ($from_id === $seller_id) ? 'seller' : 'buyer';
                $text = strval($msg['text'] ?? '');
                $created_raw = strval($msg['message_date']['created'] ?? '');
                $created_sql = $created_raw ? gmdate('Y-m-d H:i:s', strtotime($created_raw)) : current_time('mysql', 1);

                $exists = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE ml_message_id = %s AND ml_order_id = %s", $mid, $ml_order_id));
                if ($exists > 0) continue;

                $wpdb->insert($table, [
                    'ml_message_id' => $mid,
                    'ml_order_id'   => $ml_order_id,
                    'sender_role'   => $sender_role,
                    'sender_name'   => $sender_role === 'seller' ? 'Koux' : 'Comprador',
                    'message_text'  => $text,
                    'is_unread'     => $sender_role === 'buyer' ? 1 : 0,
                    'raw_json'      => json_encode($msg, JSON_UNESCAPED_UNICODE),
                    'processed'     => 0,
                    'created_at'    => $created_sql,
                ]);
                $synced++;
            }
        }
        return $synced;
    }

    public static function rest_ml_messages_list($request) {
        $auth = self::ml_auth_check($request);
        if (is_wp_error($auth)) return $auth;

        self::ml_sync_messages();

        global $wpdb;
        $table = $wpdb->prefix . self::ML_MESSAGES_TABLE;
        $limit = min(100, max(1, intval($request->get_param('limit') ?? 50)));

        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT ml_message_id, ml_order_id, sender_role, sender_name, message_text, is_unread, created_at
             FROM {$table} WHERE processed = 0 ORDER BY created_at DESC LIMIT %d",
            $limit
        ), ARRAY_A);

        $messages = [];
        foreach ($rows ?: [] as $row) {
            $messages[] = [
                'ml_message_id' => $row['ml_message_id'],
                'ml_order_id'   => $row['ml_order_id'],
                'sender_role'   => $row['sender_role'],
                'sender_name'   => $row['sender_name'],
                'message_text'  => $row['message_text'],
                'is_unread'     => (bool)$row['is_unread'],
                'date_created'  => $row['created_at'],
            ];
        }

        return new WP_REST_Response(['ok' => true, 'messages' => $messages]);
    }

    public static function rest_ml_messages_mark_processed($request) {
        $auth = self::ml_auth_check($request);
        if (is_wp_error($auth)) return $auth;

        global $wpdb;
        $table = $wpdb->prefix . self::ML_MESSAGES_TABLE;
        $wpdb->update($table, ['processed' => 1], ['ml_message_id' => $request->get_param('ml_message_id')], ['%d'], ['%s']);
        return new WP_REST_Response(['ok' => true]);
    }

    public static function rest_ml_messages_reply($request) {
        $auth = self::ml_auth_check($request);
        if (is_wp_error($auth)) return $auth;

        $body = json_decode($request->get_body(), true) ?: [];
        $ml_order_id = sanitize_text_field($body['ml_order_id'] ?? '');
        $message_text = trim(strval($body['message_text'] ?? ''));
        if (!$ml_order_id || !$message_text) {
            return new WP_Error('ml_msg', 'Faltan ml_order_id o message_text.', ['status' => 400]);
        }

        $token = self::ml_ensure_fresh_token();
        if (is_wp_error($token)) return $token;
        $opts = self::get_options();
        $seller_id = strval($opts['ml_seller_id'] ?? '');

        global $wpdb;
        $orders_table = $wpdb->prefix . self::ML_ORDERS_TABLE;
        $raw_json = $wpdb->get_var($wpdb->prepare("SELECT raw_json FROM {$orders_table} WHERE ml_order_id = %s LIMIT 1", $ml_order_id));
        $raw = $raw_json ? json_decode($raw_json, true) : [];
        $pack_id = strval($raw['pack_id'] ?? $ml_order_id);
        $buyer_id = strval($raw['buyer']['id'] ?? '');

        $payload = ['from' => ['user_id' => $seller_id], 'text' => $message_text];
        if ($buyer_id) $payload['to'] = ['user_id' => $buyer_id];

        $res = self::ml_api_post('/messages/packs/' . urlencode($pack_id) . '/sellers/' . urlencode($seller_id) . '?tag=post_sale', $token, $payload);
        if (is_wp_error($res)) return $res;

        return new WP_REST_Response(['ok' => true, 'result' => $res]);
    }

    public static function rest_ml_questions_pending($request) {
        $auth = self::ml_auth_check($request);
        if (is_wp_error($auth)) return $auth;

        $token = self::ml_ensure_fresh_token();
        if (is_wp_error($token)) return $token;
        $opts = self::get_options();
        $seller_id = strval($opts['ml_seller_id'] ?? '');

        $res = self::ml_api_get('/my/received_questions/search', $token, ['status' => 'UNANSWERED', 'sort_fields' => 'date_created', 'sort_types' => 'DESC']);
        if (is_wp_error($res) && $seller_id) {
            $res = self::ml_api_get('/questions/search', $token, ['seller_id' => $seller_id, 'status' => 'UNANSWERED']);
        }
        if (is_wp_error($res)) return $res;

        $questions = [];
        foreach ($res['questions'] ?? [] as $q) {
            $questions[] = [
                'ml_question_id' => strval($q['id'] ?? ''),
                'ml_item_id'     => strval($q['item_id'] ?? ''),
                'ml_item_title'  => strval($q['item_title'] ?? ''),
                'question_text'  => strval($q['text'] ?? ''),
                'status'         => 'unanswered',
                'answer_text'    => '',
                'date_created'   => strval($q['date_created'] ?? ''),
            ];
        }

        return new WP_REST_Response(['ok' => true, 'questions' => $questions]);
    }

    public static function rest_ml_questions_reply($request) {
        $auth = self::ml_auth_check($request);
        if (is_wp_error($auth)) return $auth;

        $body = json_decode($request->get_body(), true) ?: [];
        $question_id = sanitize_text_field($body['question_id'] ?? '');
        $text = trim(strval($body['text'] ?? ''));
        if (!$question_id || !$text) {
            return new WP_Error('ml_question', 'Faltan question_id o text.', ['status' => 400]);
        }

        $token = self::ml_ensure_fresh_token();
        if (is_wp_error($token)) return $token;

        $res = self::ml_api_post('/answers', $token, ['question_id' => intval($question_id), 'text' => $text]);
        if (is_wp_error($res)) return $res;

        return new WP_REST_Response(['ok' => true, 'result' => $res]);
    }

    // ═══════════════════════════════════════════════════════════
    //  REST API – ML CLAIMS
    // ═══════════════════════════════════════════════════════════

    public static function rest_ml_claims_list($request) {
        $auth = self::ml_auth_check($request);
        if (is_wp_error($auth)) return $auth;

        global $wpdb;
        $table = $wpdb->prefix . self::ML_CLAIMS_TABLE;

        $limit = min(100, max(1, intval($request->get_param('limit') ?? 50)));
        $offset = max(0, intval($request->get_param('offset') ?? 0));
        $order_id_filter = sanitize_text_field($request->get_param('ml_order_id') ?? '');

        $where = 'WHERE processed = 0';
        $params = [];
        if ($order_id_filter) {
            $where .= ' AND ml_order_id = %s';
            $params[] = $order_id_filter;
        }

        $total = intval($wpdb->get_var(
            $order_id_filter
                ? $wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE processed = 0 AND ml_order_id = %s", $order_id_filter)
                : "SELECT COUNT(*) FROM {$table} WHERE processed = 0"
        ));

        $query = $wpdb->prepare(
            "SELECT id, ml_claim_id, ml_order_id, claim_type, status, raw_json, created_at
             FROM {$table}
             {$where}
             ORDER BY created_at DESC
             LIMIT %d OFFSET %d",
            ...($params ? array_merge($params, [$limit, $offset]) : [$limit, $offset])
        );
        $rows = $wpdb->get_results($query, ARRAY_A);

        $claims = [];
        foreach ($rows as $row) {
            $claims[] = [
                'id'          => intval($row['id']),
                'ml_claim_id' => $row['ml_claim_id'],
                'ml_order_id' => $row['ml_order_id'],
                'type'        => $row['claim_type'],
                'status'      => $row['status'],
                'date_created' => $row['created_at'],
            ];
        }

        return new WP_REST_Response([
            'ok'     => true,
            'total'  => $total,
            'offset' => $offset,
            'limit'  => $limit,
            'claims' => $claims,
        ]);
    }

    public static function rest_ml_claims_mark_processed($request) {
        $auth = self::ml_auth_check($request);
        if (is_wp_error($auth)) return $auth;

        $ml_claim_id = $request->get_param('ml_claim_id');

        global $wpdb;
        $table = $wpdb->prefix . self::ML_CLAIMS_TABLE;

        $updated = $wpdb->update(
            $table,
            ['processed' => 1],
            ['ml_claim_id' => $ml_claim_id],
            ['%d'],
            ['%s']
        );

        if ($updated === false) {
            return new WP_Error('ml_db_error', 'Error al actualizar el claim.', ['status' => 500]);
        }

        return new WP_REST_Response([
            'ok'    => true,
            'message' => 'Claim marcado como procesado.',
        ]);
    }


    /**
     * GET /ml/orders/status-updates?since=YYYY-MM-DD HH:MM:SS
     * Retorna órdenes que cambiaron de status después de la fecha indicada.
     */
    public static function rest_ml_status_updates($request) {
        $auth = self::ml_auth_check($request);
        if (is_wp_error($auth)) return $auth;

        global $wpdb;
        $table = $wpdb->prefix . self::ML_ORDERS_TABLE;

        $since = sanitize_text_field($request->get_param('since') ?? '');
        $limit = min(100, max(1, intval($request->get_param('limit') ?? 50)));

        $where = '';
        $params = [];
        if ($since) {
            $where = 'WHERE last_status_change >= %s';
            $params[] = $since;
        }

        $total = intval($wpdb->get_var(
            $since
                ? $wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE last_status_change >= %s", $since)
                : "SELECT COUNT(*) FROM {$table}"
        ));

        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id, ml_order_id, status, raw_json, processed, last_status_change, created_at
             FROM {$table}
             {$where}
             ORDER BY last_status_change DESC
             LIMIT %d",
            ...($params ? array_merge($params, [$limit]) : [$limit])
        ), ARRAY_A);

        $updates = [];
        foreach ($rows as $row) {
            $raw = json_decode($row['raw_json'], true);
            $updates[] = [
                'id'                 => intval($row['id']),
                'ml_order_id'        => $row['ml_order_id'],
                'status'             => $row['status'],
                'processed'          => (bool) $row['processed'],
                'last_status_change' => $row['last_status_change'],
                'date_created'       => $raw['date_created'] ?? null,
                'total_amount'       => $raw['total_amount'] ?? null,
                'currency_id'        => $raw['currency_id'] ?? 'ARS',
            ];
        }

        return new WP_REST_Response([
            'ok'      => true,
            'total'   => $total,
            'since'   => $since ?: null,
            'limit'   => $limit,
            'updates' => $updates,
        ]);
    }

    // ═══════════════════════════════════════════════════════════
    //  TRACKING PÚBLICO – URL DIRECT MATCH
    // ═══════════════════════════════════════════════════════════
    //
    // Interceptamos parse_request (MUY temprano, antes de
    // cualquier redirección canónica de WordPress o plugins).
    // Matcheamos URL directamente contra /pedidos/AA{nro}/

    public static function tracking_redirect($wp) {
        $request_uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
        if (!preg_match('#^/pedidos/(\d{2})(\d+)/?$#', $request_uri, $matches)) {
            return;
        }

        $GLOBALS['koux_tracking_order_id'] = (int) $matches[2];
        $GLOBALS['koux_tracking_year']     = (int) $matches[1];

        // Virtual page — fuerza a WP a servir la página como si fuera una page normal
        $wp->query_vars = ['pagename' => 'koux-tracking'];
        $wp->query_vars['post_type'] = 'page';
        status_header(200);
        nocache_headers();

        // Marcar que estamos en tracking (lo usa el filter template_include)
        $GLOBALS['koux_tracking_active'] = true;
    }

    /**
     * Intercepta el template de WordPress cuando estamos en modo tracking.
     * Devuelve la ruta a nuestro template público en lugar del theme default.
     */
    public static function tracking_template($template) {
        if (!empty($GLOBALS['koux_tracking_active'])) {
            $tracking_tpl = plugin_dir_path(__FILE__) . 'templates/order-tracking.php';
            if (file_exists($tracking_tpl)) {
                return $tracking_tpl;
            }
        }
        return $template;
    }

    public static function flush_rewrite() {
        // No-op: usamos parse_request directo, no rewrite rules
    }

    // ═══════════════════════════════════════════════════════════
    //  ORDER RESOLVER – Consulta datos desde Django MySQL
    // ═══════════════════════════════════════════════════════════

    /**
     * Resuelve un pedido WooCommerce a sus datos completos desde Django.
     *
     * @param int $woo_order_id  El ID de la orden en WooCommerce
     * @return array  [ 'found' => bool, 'data' => array, 'error' => string ]
     */
    public static function resolve_order($woo_order_id) {
        $mysqli = self::db_connect();
        if (!$mysqli) {
            return ['found' => false, 'data' => null, 'error' => self::$mysqli_error];
        }

        // ── 1. Buscar PedidoExternoVinculo → Pedido + Estado ──
        $result = self::db_query(
            "SELECT
                pev.pedido_id,
                p.fecha_creacion,
                p.estado_envio,
                p.requiere_envio,
                p.direccion_envio,
                p.localidad_envio,
                p.telefono_envio,
                p.notas,
                p.monto_total,
                p.monto_sena,
                p.moneda_pago,
                p.nombre_comprador,
                ep.nombre AS estado_logistico_nombre,
                ep.color AS estado_logistico_color,
                ep.icono AS estado_logistico_icono
            FROM ventas_pedidoexternovinculo pev
            JOIN ventas_pedido p ON p.id = pev.pedido_id AND p.is_deleted = 0
            LEFT JOIN ventas_estadopedido ep ON ep.id = p.estado_logistico_id
            WHERE pev.source = 'woocommerce'
              AND pev.external_id = ?
            LIMIT 1",
            's',
            [(string) $woo_order_id]
        );

        if (!$result || $result->num_rows === 0) {
            return ['found' => false, 'data' => null, 'error' => ''];
        }

        $row = $result->fetch_assoc();
        $pedido_id = (int) $row['pedido_id'];

        // ── 2. Items (DetallePedido → UnidadFisica → Modelo) ──
        $items_result = self::db_query(
            "SELECT
                d.id,
                d.precio_final_cobrado,
                d.descripcion,
                uf.estado_produccion,
                uf.notas_produccion,
                uf.es_personalizada,
                m.nombre AS modelo_nombre,
                m.talle AS modelo_talle,
                m.color AS modelo_color,
                m.genero AS modelo_genero
            FROM ventas_detallepedido d
            LEFT JOIN produccion_unidadfisica uf ON uf.id = d.unidad_fisica_id AND uf.is_deleted = 0
            LEFT JOIN produccion_modelo m ON m.id = uf.modelo_id
            WHERE d.pedido_id = ?
              AND d.is_deleted = 0",
            'i',
            [$pedido_id]
        );

        $items = [];
        if ($items_result) {
            while ($item = $items_result->fetch_assoc()) {
                $items[] = $item;
            }
        }

        // ── 3. Tracking (MovimientoEnvio) ──
        $tracking_result = self::db_query(
            "SELECT
                me.estado,
                me.tramo,
                me.costo,
                me.numero_seguimiento,
                me.notas,
                me.fecha,
                me.correo_estado,
                me.correo_eventos_json,
                me.correo_consultado_en
            FROM ventas_movimientoenvio me
            WHERE me.pedido_id = ?
            ORDER BY me.fecha ASC",
            'i',
            [$pedido_id]
        );

        $tracking = [];
        if ($tracking_result) {
            while ($t = $tracking_result->fetch_assoc()) {
                $tracking[] = $t;
            }
        }

        // ── 4. Pagos (PagoPedido) ──
        $pagos_result = self::db_query(
            "SELECT
                pp.monto,
                pp.notas,
                pp.fecha,
                mp.nombre AS metodo_pago
            FROM ventas_pagopedido pp
            LEFT JOIN ventas_metodopago mp ON mp.id = pp.metodo_pago_id
            WHERE pp.pedido_id = ?
            ORDER BY pp.fecha ASC",
            'i',
            [$pedido_id]
        );

        $pagos = [];
        if ($pagos_result) {
            while ($p = $pagos_result->fetch_assoc()) {
                $pagos[] = $p;
            }
        }

        // ── 5. Mapear labels de estado de envío ──
        $estado_envio_label = self::estado_envio_label($row['estado_envio']);

        // ── 6. Mapear labels de estado de producción ──
        foreach ($items as &$it) {
            $it['estado_produccion_label'] = self::estado_produccion_label($it['estado_produccion'] ?? '');
            $it['estado_produccion_icon']  = self::estado_produccion_icon($it['estado_produccion'] ?? '');
            $it['estado_produccion_color'] = self::estado_produccion_color($it['estado_produccion'] ?? '');
        }
        unset($it);

        $data = [
            'woo_order_id'            => $woo_order_id,
            'pedido_id'               => $pedido_id,
            'fecha_creacion'          => $row['fecha_creacion'],
            'estado_logistico_nombre'  => $row['estado_logistico_nombre'],
            'estado_logistico_color'   => $row['estado_logistico_color'],
            'estado_logistico_icono'   => $row['estado_logistico_icono'],
            'estado_envio'             => $row['estado_envio'],
            'estado_envio_label'       => $estado_envio_label,
            'requiere_envio'           => (bool) $row['requiere_envio'],
            'direccion_envio'          => $row['direccion_envio'],
            'localidad_envio'          => $row['localidad_envio'],
            'telefono_envio'           => $row['telefono_envio'],
            'notas'                    => $row['notas'],
            'monto_total'              => $row['monto_total'],
            'monto_sena'               => $row['monto_sena'],
            'moneda_pago'              => $row['moneda_pago'],
            'nombre_comprador'         => $row['nombre_comprador'],
            'items'                    => $items,
            'tracking'                 => $tracking,
            'pagos'                    => $pagos,
        ];

        return ['found' => true, 'data' => $data, 'error' => ''];
    }

    /**
     * Resuelve un pedido local de Django a su WooCommerce order ID.
     *
     * @param int $pedido_id  ID local de Django (ventas_pedido.id)
     * @return int|null  WooCommerce order ID, o null si no hay vínculo
     */
    public static function resolve_woo_id_from_pedido($pedido_id) {
        $mysqli = self::db_connect();
        if (!$mysqli) return null;

        $result = self::db_query(
            "SELECT external_id FROM ventas_pedidoexternovinculo
             WHERE pedido_id = ? AND source = 'woocommerce'
             LIMIT 1",
            'i',
            [$pedido_id]
        );

        if ($result && $result->num_rows > 0) {
            $row = $result->fetch_assoc();
            return (int) $row['external_id'];
        }
        return null;
    }

    /**
     * Resuelve un pedido directamente por su ID local de Django
     * (sin necesidad de vínculo WooCommerce).
     * Se usa para pedidos creados manualmente en Django que no fueron importados.
     *
     * @param int $pedido_id  ID local de Django (ventas_pedido.id)
     * @return array  ['found' => bool, 'data' => array|null, 'error' => string]
     */
    public static function resolve_order_by_pedido_direct($pedido_id) {
        $mysqli = self::db_connect();
        if (!$mysqli) {
            return ['found' => false, 'data' => null, 'error' => self::$mysqli_error];
        }

        // ── 1. Pedido + Estado ──
        $result = self::db_query(
            "SELECT
                p.id AS pedido_id,
                p.fecha_creacion,
                p.estado_envio,
                p.requiere_envio,
                p.direccion_envio,
                p.localidad_envio,
                p.telefono_envio,
                p.notas,
                p.monto_total,
                p.monto_sena,
                p.moneda_pago,
                p.nombre_comprador,
                ep.nombre AS estado_logistico_nombre,
                ep.color AS estado_logistico_color,
                ep.icono AS estado_logistico_icono
            FROM ventas_pedido p
            LEFT JOIN ventas_estadopedido ep ON ep.id = p.estado_logistico_id
            WHERE p.id = ? AND p.is_deleted = 0
            LIMIT 1",
            'i',
            [$pedido_id]
        );

        if (!$result || $result->num_rows === 0) {
            return ['found' => false, 'data' => null, 'error' => ''];
        }

        $row = $result->fetch_assoc();

        // ── 2. Items ──
        $items_result = self::db_query(
            "SELECT
                d.id, d.precio_final_cobrado, d.descripcion,
                uf.estado_produccion, uf.notas_produccion, uf.es_personalizada,
                m.nombre AS modelo_nombre, m.talle AS modelo_talle,
                m.color AS modelo_color, m.genero AS modelo_genero
            FROM ventas_detallepedido d
            LEFT JOIN produccion_unidadfisica uf ON uf.id = d.unidad_fisica_id AND uf.is_deleted = 0
            LEFT JOIN produccion_modelo m ON m.id = uf.modelo_id
            WHERE d.pedido_id = ? AND d.is_deleted = 0",
            'i', [$pedido_id]
        );

        $items = [];
        if ($items_result) {
            while ($it = $items_result->fetch_assoc()) { $items[] = $it; }
        }

        // ── 3. Tracking ──
        $tracking_result = self::db_query(
            "SELECT estado, tramo, costo, numero_seguimiento, notas, fecha,
                    correo_estado, correo_eventos_json, correo_consultado_en
             FROM ventas_movimientoenvio
             WHERE pedido_id = ? ORDER BY fecha ASC",
            'i', [$pedido_id]
        );
        $tracking = [];
        if ($tracking_result) {
            while ($t = $tracking_result->fetch_assoc()) { $tracking[] = $t; }
        }

        // ── 4. Pagos ──
        $pagos_result = self::db_query(
            "SELECT pp.monto, pp.notas, pp.fecha, mp.nombre AS metodo_pago
             FROM ventas_pagopedido pp
             LEFT JOIN ventas_metodopago mp ON mp.id = pp.metodo_pago_id
             WHERE pp.pedido_id = ? ORDER BY pp.fecha ASC",
            'i', [$pedido_id]
        );
        $pagos = [];
        if ($pagos_result) {
            while ($p = $pagos_result->fetch_assoc()) { $pagos[] = $p; }
        }

        // Mapear labels
        $estado_envio_label = self::estado_envio_label($row['estado_envio']);
        foreach ($items as &$it) {
            $it['estado_produccion_label'] = self::estado_produccion_label($it['estado_produccion'] ?? '');
            $it['estado_produccion_icon']  = self::estado_produccion_icon($it['estado_produccion'] ?? '');
            $it['estado_produccion_color'] = self::estado_produccion_color($it['estado_produccion'] ?? '');
        }
        unset($it);

        $data = [
            'woo_order_id'            => 0,
            'pedido_id'               => $pedido_id,
            'fecha_creacion'          => $row['fecha_creacion'],
            'estado_logistico_nombre'  => $row['estado_logistico_nombre'],
            'estado_logistico_color'   => $row['estado_logistico_color'],
            'estado_logistico_icono'   => $row['estado_logistico_icono'],
            'estado_envio'             => $row['estado_envio'],
            'estado_envio_label'       => $estado_envio_label,
            'requiere_envio'           => (bool) $row['requiere_envio'],
            'direccion_envio'          => $row['direccion_envio'],
            'localidad_envio'          => $row['localidad_envio'],
            'telefono_envio'           => $row['telefono_envio'],
            'notas'                    => $row['notas'],
            'monto_total'              => $row['monto_total'],
            'monto_sena'               => $row['monto_sena'],
            'moneda_pago'              => $row['moneda_pago'],
            'nombre_comprador'         => $row['nombre_comprador'],
            'items'                    => $items,
            'tracking'                 => $tracking,
            'pagos'                    => $pagos,
        ];

        return ['found' => true, 'data' => $data, 'error' => ''];
    }

    /**
     * Estilos visuales oscuros unificados para todo el panel de administración (Prontera SPA y Koux Flexible).
     */
    private static function render_admin_dark_styles() {
        ?>
        <style>
        /* ═══════════════════════════════════════════════════════════ */
        /* KOUX & PRONTERA UNIFIED DARK THEME SYSTEM & FULL-WIDTH UI  */
        /* ═══════════════════════════════════════════════════════════ */

        /* 1. Global WP Admin Canvas & Full Width Expansion */
        body.wp-admin,
        #wpbody,
        #wpbody-content,
        #wpcontent,
        #wpwrap {
            background-color: #080911 !important;
            color: #e0e0e0 !important;
        }

        #wpbody-content {
            padding-bottom: 40px !important;
        }

        .koux-admin-wrap {
            margin: 12px 20px 0 0 !important;
            max-width: 100% !important;
            width: calc(100% - 20px) !important;
            box-sizing: border-box !important;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Oxygen-Sans, Ubuntu, Cantarell, "Helvetica Neue", sans-serif;
        }

        /* 2. Dashboard Main Grid (Sidebar + Content Area) */
        .koux-dashboard-grid {
            display: grid;
            grid-template-columns: 280px 1fr;
            gap: 24px;
            align-items: start;
        }

        @media (max-width: 1080px) {
            .koux-dashboard-grid {
                grid-template-columns: 1fr;
            }
        }

        /* Sidebar Navigation */
        .koux-sidebar-card {
            background: #101221;
            border: 1px solid rgba(255, 255, 255, 0.08);
            border-radius: 16px;
            padding: 20px 14px;
            box-shadow: 0 8px 24px rgba(0, 0, 0, 0.25);
            position: sticky;
            top: 40px;
        }

        .koux-sidebar-group-title {
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.8px;
            color: #64748b;
            padding: 8px 12px 6px 12px;
            margin-top: 12px;
            display: flex;
            align-items: center;
            justify-content: space-between;
        }
        .koux-sidebar-group-title:first-child { margin-top: 0; }

        .koux-sidebar-menu {
            list-style: none;
            padding: 0;
            margin: 0;
        }

        .koux-sidebar-menu-item a {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 10px 14px;
            color: #cbd5e1;
            text-decoration: none;
            font-size: 13px;
            font-weight: 500;
            border-radius: 10px;
            transition: all 0.2s ease;
            margin-bottom: 3px;
            border: 1px solid transparent;
        }

        .koux-sidebar-menu-item a:hover {
            background: rgba(255, 255, 255, 0.05);
            color: #ffffff;
            transform: translateX(2px);
        }

        .koux-sidebar-menu-item a.active {
            background: linear-gradient(135deg, rgba(0, 212, 170, 0.15) 0%, rgba(59, 130, 246, 0.15) 100%);
            border-color: rgba(0, 212, 170, 0.4);
            color: #00d4aa;
            font-weight: 700;
        }

        /* 3. Split View Layout (Controls on Left, Live Preview on Right) */
        .koux-split-container {
            display: grid;
            grid-template-columns: minmax(360px, 1fr) minmax(420px, 1.2fr);
            gap: 24px;
            align-items: start;
        }

        @media (max-width: 1380px) {
            .koux-split-container {
                grid-template-columns: 1fr;
            }
        }

        /* Live Preview sticky card on right */
        .koux-preview-card {
            background: #121424;
            border: 1px solid rgba(0, 212, 170, 0.25);
            border-radius: 16px;
            padding: 24px;
            box-shadow: 0 12px 36px rgba(0, 0, 0, 0.4);
            position: sticky;
            top: 40px;
        }

        .koux-preview-badge {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            background: rgba(0, 212, 170, 0.12);
            color: #00d4aa;
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.8px;
            padding: 4px 10px;
            border-radius: 6px;
            margin-bottom: 16px;
        }

        .koux-preview-canvas {
            background: #0a0b14;
            border: 1px dashed rgba(255, 255, 255, 0.15);
            border-radius: 12px;
            padding: 24px;
            min-height: 240px;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            position: relative;
        }

        /* ═══════════════════════════════════════════════════════════ */
        /* COMPREHENSIVE DARK MODE OVERRIDES (NO MORE WHITE BOXES)     */
        /* ═══════════════════════════════════════════════════════════ */

        /* General Containers, Cards, Postboxes & Fieldsets */
        .wrap .card,
        .wrap .postbox,
        .wrap .stuffbox,
        .wrap .welcome-panel,
        .koux-admin-wrap .card,
        .koux-admin-wrap .postbox,
        .koux-admin-wrap .stuffbox,
        .koux-admin-wrap fieldset,
        .koux-dashboard-content .card,
        .koux-dashboard-content .postbox {
            background: #121424 !important;
            border: 1px solid rgba(255, 255, 255, 0.08) !important;
            border-radius: 16px !important;
            box-shadow: 0 8px 24px rgba(0, 0, 0, 0.25) !important;
            padding: 24px !important;
            margin-bottom: 24px !important;
            color: #cbd5e1 !important;
        }

        .postbox-header,
        .postbox .hndle,
        .stuffbox .hndle {
            background: #16192e !important;
            border-bottom: 1px solid rgba(255, 255, 255, 0.08) !important;
            color: #00d4aa !important;
            padding: 12px 18px !important;
        }

        .postbox .inside,
        .stuffbox .inside {
            background: #121424 !important;
            color: #cbd5e1 !important;
            padding: 16px !important;
        }

        /* Headings */
        .wrap h1, .wrap h2, .wrap h3, .wrap h4,
        .koux-admin-wrap h1, .koux-admin-wrap h2, .koux-admin-wrap h3, .koux-admin-wrap h4 {
            color: #00d4aa !important;
            font-weight: 700 !important;
        }
        .wrap h2, .wrap h3,
        .koux-admin-wrap h2, .koux-admin-wrap h3 {
            font-size: 16px !important;
            margin-top: 0 !important;
            margin-bottom: 16px !important;
            border-bottom: 1px solid rgba(255, 255, 255, 0.08) !important;
            padding-bottom: 10px !important;
        }

        /* Tables & List Tables (Widefat, Form Table, Striped) */
        .wrap table,
        .wrap table.widefat,
        .wrap table.form-table,
        .wrap table.wp-list-table,
        .koux-admin-wrap table,
        .koux-admin-wrap table.widefat,
        .koux-admin-wrap table.form-table,
        .koux-admin-wrap table.wp-list-table {
            background: #121424 !important;
            border: 1px solid rgba(255, 255, 255, 0.08) !important;
            border-radius: 12px !important;
            color: #cbd5e1 !important;
            overflow: hidden !important;
            width: 100% !important;
            border-collapse: separate !important;
            border-spacing: 0 !important;
        }

        .wrap table.widefat th,
        .wrap table.form-table th,
        .wrap table.wp-list-table th,
        .koux-admin-wrap table.widefat th,
        .koux-admin-wrap table.form-table th,
        .koux-admin-wrap table.wp-list-table th,
        .koux-admin-wrap table thead th {
            background: #16192e !important;
            color: #00d4aa !important;
            font-size: 13px !important;
            font-weight: 700 !important;
            padding: 12px 16px !important;
            border-bottom: 1px solid rgba(255, 255, 255, 0.08) !important;
        }

        .wrap table.widefat td,
        .wrap table.form-table td,
        .wrap table.wp-list-table td,
        .koux-admin-wrap table.widefat td,
        .koux-admin-wrap table.form-table td,
        .koux-admin-wrap table.wp-list-table td,
        .koux-admin-wrap table tbody td {
            background: #101221 !important;
            color: #e0e0e0 !important;
            padding: 12px 16px !important;
            border-top: 1px solid rgba(255, 255, 255, 0.04) !important;
        }

        .wrap table.striped > tbody > tr:nth-child(odd),
        .wrap table.widefat tbody tr:nth-child(even),
        .koux-admin-wrap table.striped > tbody > tr:nth-child(odd),
        .koux-admin-wrap table.widefat tbody tr:nth-child(even),
        .koux-admin-wrap tr.alternate {
            background: #141628 !important;
        }
        .wrap table.widefat tbody tr:hover td,
        .koux-admin-wrap table.widefat tbody tr:hover td {
            background: #1a1d36 !important;
        }

        /* All Form Inputs, Textareas, Selects & Option Elements */
        .wrap input[type=text],
        .wrap input[type=number],
        .wrap input[type=password],
        .wrap input[type=url],
        .wrap input[type=email],
        .wrap input[type=search],
        .wrap input[type=tel],
        .wrap input[type=date],
        .wrap input[type=datetime-local],
        .wrap select,
        .wrap textarea,
        .koux-admin-wrap input[type=text],
        .koux-admin-wrap input[type=number],
        .koux-admin-wrap input[type=password],
        .koux-admin-wrap input[type=url],
        .koux-admin-wrap input[type=email],
        .koux-admin-wrap input[type=search],
        .koux-admin-wrap input[type=tel],
        .koux-admin-wrap input[type=date],
        .koux-admin-wrap input[type=datetime-local],
        .koux-admin-wrap select,
        .koux-admin-wrap textarea {
            background: #1a1d30 !important;
            border: 1px solid rgba(255, 255, 255, 0.15) !important;
            color: #ffffff !important;
            border-radius: 8px !important;
            padding: 9px 14px !important;
            font-size: 13px !important;
            transition: all 0.2s ease !important;
            box-shadow: none !important;
        }

        .wrap select option,
        .koux-admin-wrap select option {
            background: #101221 !important;
            color: #ffffff !important;
            padding: 6px 10px !important;
        }

        .wrap input:focus,
        .wrap select:focus,
        .wrap textarea:focus,
        .koux-admin-wrap input:focus,
        .koux-admin-wrap select:focus,
        .koux-admin-wrap textarea:focus {
            border-color: #00d4aa !important;
            box-shadow: 0 0 0 3px rgba(0, 212, 170, 0.25) !important;
            outline: none !important;
            background: #20243d !important;
        }

        /* Checkboxes & Radios */
        .wrap input[type=checkbox],
        .wrap input[type=radio],
        .koux-admin-wrap input[type=checkbox],
        .koux-admin-wrap input[type=radio] {
            background: #1a1d30 !important;
            border: 1px solid rgba(255, 255, 255, 0.25) !important;
            border-radius: 4px !important;
            width: 18px !important;
            height: 18px !important;
        }

        .wrap input[type=checkbox]:checked,
        .wrap input[type=radio]:checked,
        .koux-admin-wrap input[type=checkbox]:checked,
        .koux-admin-wrap input[type=radio]:checked {
            background: #00d4aa !important;
            border-color: #00d4aa !important;
        }

        /* Buttons (Primary & Secondary) */
        .wrap .button-primary,
        .wrap input[type=submit].button-primary,
        .koux-admin-wrap .button-primary,
        .koux-admin-wrap input[type=submit].button-primary {
            background: linear-gradient(135deg, #00d4aa 0%, #00b390 100%) !important;
            color: #0b0c10 !important;
            font-weight: 700 !important;
            border: none !important;
            border-radius: 10px !important;
            padding: 10px 24px !important;
            font-size: 13px !important;
            cursor: pointer !important;
            box-shadow: 0 4px 16px rgba(0, 212, 170, 0.3) !important;
            transition: all 0.2s ease !important;
            text-shadow: none !important;
        }

        .wrap .button-primary:hover,
        .wrap input[type=submit].button-primary:hover,
        .koux-admin-wrap .button-primary:hover,
        .koux-admin-wrap input[type=submit].button-primary:hover {
            background: linear-gradient(135deg, #02e0b4 0%, #00c7a0 100%) !important;
            box-shadow: 0 6px 22px rgba(0, 212, 170, 0.45) !important;
            transform: translateY(-1px) !important;
        }

        .wrap .button,
        .wrap .button-secondary,
        .koux-admin-wrap .button,
        .koux-admin-wrap .button-secondary {
            background: #1a1d30 !important;
            color: #cbd5e1 !important;
            border: 1px solid rgba(255, 255, 255, 0.15) !important;
            border-radius: 8px !important;
            padding: 8px 16px !important;
            font-size: 13px !important;
            transition: all 0.2s ease !important;
        }

        .wrap .button:hover,
        .wrap .button-secondary:hover,
        .koux-admin-wrap .button:hover,
        .koux-admin-wrap .button-secondary:hover {
            background: #252a45 !important;
            color: #ffffff !important;
            border-color: rgba(255, 255, 255, 0.3) !important;
        }

        /* WP Notices, Alerts & Updated Blocks */
        .wrap .notice,
        .wrap .updated,
        .wrap .error,
        .koux-admin-wrap .notice,
        .koux-admin-wrap .updated,
        .koux-admin-wrap .error {
            background: #121528 !important;
            border: 1px solid rgba(255, 255, 255, 0.1) !important;
            border-left: 4px solid #00d4aa !important;
            color: #f1f5f9 !important;
            border-radius: 8px !important;
            padding: 12px 16px !important;
            margin-bottom: 20px !important;
        }
        .wrap .notice-success, .koux-admin-wrap .notice-success { border-left-color: #10b981 !important; }
        .wrap .notice-warning, .koux-admin-wrap .notice-warning { border-left-color: #f59e0b !important; }
        .wrap .notice-error, .wrap .error, .koux-admin-wrap .notice-error, .koux-admin-wrap .error { border-left-color: #f43f5e !important; }

        /* Code Snippets & Monospace Blocks */
        .wrap code, .wrap pre, .wrap kbd,
        .koux-admin-wrap code, .koux-admin-wrap pre, .koux-admin-wrap kbd {
            background: #090a12 !important;
            color: #00d4aa !important;
            border: 1px solid rgba(255, 255, 255, 0.1) !important;
            border-radius: 6px !important;
            padding: 6px 10px !important;
            font-family: SFMono-Regular, Consolas, "Liberation Mono", Menlo, monospace !important;
            font-size: 12px !important;
        }

        /* Nav Tab Wrapper (Sub-tabs) */
        .nav-tab-wrapper,
        .koux-admin-wrap .nav-tab-wrapper {
            border-bottom: 1px solid rgba(255, 255, 255, 0.1) !important;
            margin-bottom: 20px !important;
        }

        .nav-tab,
        .koux-admin-wrap .nav-tab {
            background: #14172a !important;
            color: #94a3b8 !important;
            border: 1px solid rgba(255, 255, 255, 0.08) !important;
            border-bottom: none !important;
            border-radius: 8px 8px 0 0 !important;
            padding: 8px 16px !important;
            font-size: 13px !important;
            font-weight: 600 !important;
            transition: all 0.2s ease !important;
        }

        .nav-tab-active,
        .nav-tab:hover,
        .koux-admin-wrap .nav-tab-active,
        .koux-admin-wrap .nav-tab:hover {
            background: #1e223c !important;
            color: #00d4aa !important;
            border-color: #00d4aa !important;
        }

        /* Select2 Dropdown Component Overrides */
        .select2-container--default .select2-selection--single,
        .select2-container--default .select2-selection--multiple {
            background-color: #1a1d30 !important;
            border: 1px solid rgba(255, 255, 255, 0.15) !important;
            border-radius: 8px !important;
            color: #ffffff !important;
            min-height: 38px !important;
        }

        .select2-container--default .select2-selection--single .select2-selection__rendered {
            color: #ffffff !important;
            line-height: 38px !important;
        }

        .select2-dropdown {
            background-color: #101221 !important;
            border: 1px solid rgba(255, 255, 255, 0.15) !important;
            color: #ffffff !important;
        }

        .select2-results__option {
            background-color: #101221 !important;
            color: #cbd5e1 !important;
        }

        .select2-results__option--highlighted[aria-selected] {
            background-color: #00d4aa !important;
            color: #000000 !important;
        }

        /* Quick Toast Notification */
        .koux-toast {
            position: fixed;
            bottom: 24px;
            right: 24px;
            background: #101221;
            color: #00d4aa;
            border: 1px solid #00d4aa;
            padding: 12px 20px;
            border-radius: 10px;
            font-size: 13px;
            font-weight: 600;
            box-shadow: 0 10px 30px rgba(0,0,0,0.5);
            z-index: 99999;
            display: none;
        }
        </style>

        <script>
        document.addEventListener('DOMContentLoaded', function() {
            // Live Search Filter for Settings
            const searchInput = document.getElementById('koux-settings-search');
            if (searchInput) {
                searchInput.addEventListener('input', function(e) {
                    const query = e.target.value.toLowerCase().trim();
                    const rows = document.querySelectorAll('.form-table tr, .koux-sidebar-menu-item');
                    rows.forEach(row => {
                        const text = row.textContent.toLowerCase();
                        if (query === '' || text.includes(query)) {
                            row.style.display = '';
                        } else {
                            row.style.display = 'none';
                        }
                    });
                });
            }
        });
        </script>
        <?php
    }

    // ═══════════════════════════════════════════════════════════
    //  ADMIN PAGE RENDER - PRONTERA SPA (THEME & FRONTEND)
    // ═══════════════════════════════════════════════════════════

    public static function render_spa_page() {
        if (!current_user_can('manage_woocommerce')) {
            wp_die('No autorizado.');
        }

        $spa_opts   = self::get_spa_options();
        $active_tab = sanitize_text_field($_GET['tab'] ?? 'catalogo');

        ?>
        <div class="wrap koux-admin-wrap">
            <?php self::render_admin_dark_styles(); ?>

            <!-- Contenido Principal 100% Ancho Completo sin Sidebar Lateral Comprimido -->
            <?php if ($active_tab !== 'catalogo'): ?>
            <!-- Barra Superior de Módulos (para pestañas secundarias) -->
            <div class="koux-top-module-bar" style="background:#121424; border:1px solid rgba(255,255,255,0.08); border-radius:14px; padding:12px 20px; margin-bottom:20px; display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:12px;">
                <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                    <span style="font-size:11px; font-weight:700; color:#00d4aa; text-transform:uppercase; letter-spacing:1px; margin-right:8px; display:inline-flex; align-items:center; gap:6px;">🎨 Prontera SPA <span style="background:linear-gradient(135deg, #00d4aa 0%, #3b82f6 100%); color:#000; padding:1px 6px; border-radius:10px; font-size:10px; font-weight:800;">v1</span></span>
                    <a href="?page=prontera-spa&tab=catalogo" style="background:#141424; color:#a0a0c0; border:1px solid rgba(255,255,255,0.08); padding:6px 14px; border-radius:20px; font-size:12px; font-weight:600; text-decoration:none; display:inline-flex; align-items:center; gap:6px;">
                        <span>🛍️</span> Catálogo Beta (SPA)
                    </a>
                    <a href="?page=prontera-spa&tab=checkout" style="background:<?php echo $active_tab === 'checkout' ? 'linear-gradient(135deg, rgba(0, 212, 170, 0.2) 0%, rgba(59, 130, 246, 0.2) 100%)' : '#141424'; ?>; color:<?php echo $active_tab === 'checkout' ? '#00d4aa' : '#a0a0c0'; ?>; border:1px solid <?php echo $active_tab === 'checkout' ? '#00d4aa' : 'rgba(255,255,255,0.08)'; ?>; padding:6px 14px; border-radius:20px; font-size:12px; font-weight:600; text-decoration:none; display:inline-flex; align-items:center; gap:6px;">
                        <span>🛒</span> Checkout SPA
                    </a>
                    <a href="?page=prontera-spa&tab=sizechart" style="background:<?php echo $active_tab === 'sizechart' ? 'linear-gradient(135deg, rgba(0, 212, 170, 0.2) 0%, rgba(59, 130, 246, 0.2) 100%)' : '#141424'; ?>; color:<?php echo $active_tab === 'sizechart' ? '#00d4aa' : '#a0a0c0'; ?>; border:1px solid <?php echo $active_tab === 'sizechart' ? '#00d4aa' : 'rgba(255,255,255,0.08)'; ?>; padding:6px 14px; border-radius:20px; font-size:12px; font-weight:600; text-decoration:none; display:inline-flex; align-items:center; gap:6px;">
                        <span>📐</span> Tabla de Talles
                    </a>
                    <a href="?page=prontera-spa&tab=pricing" style="background:<?php echo $active_tab === 'pricing' ? 'linear-gradient(135deg, rgba(0, 212, 170, 0.2) 0%, rgba(59, 130, 246, 0.2) 100%)' : '#141424'; ?>; color:<?php echo $active_tab === 'pricing' ? '#00d4aa' : '#a0a0c0'; ?>; border:1px solid <?php echo $active_tab === 'pricing' ? '#00d4aa' : 'rgba(255,255,255,0.08)'; ?>; padding:6px 14px; border-radius:20px; font-size:12px; font-weight:600; text-decoration:none; display:inline-flex; align-items:center; gap:6px;">
                        <span>🎨</span> Precios
                    </a>
                </div>
            </div>
            <?php endif; ?>

            <div class="koux-dashboard-content" style="width:100% !important; max-width:100% !important;">
                <?php if ($active_tab === 'checkout'): ?>
                    <?php Koux_Checkout::render_spa_settings_tab($spa_opts); ?>
                <?php elseif ($active_tab === 'sizechart'): ?>
                    <?php self::render_size_chart_tab($spa_opts); ?>
                <?php elseif ($active_tab === 'pricing'): ?>
                    <?php self::render_pricing_visual_tab($spa_opts); ?>
                <?php else: ?>
                    <?php Koux_Catalogo_Beta::render_settings_tab($spa_opts); ?>
                <?php endif; ?>
            </div>
        </div>
        <?php
    }

    // ═══════════════════════════════════════════════════════════
    //  ADMIN PAGE RENDER - KOUX FLEXIBLE (NEGOCIO & SYNC)
    // ═══════════════════════════════════════════════════════════

    public static function render_page() {
        if (!current_user_can('manage_woocommerce')) {
            wp_die('No autorizado.');
        }

        // ── Acción POST: generar nuevas credenciales ──
        if (isset($_POST['koux_generate_creds'])) {
            check_admin_referer('koux_sync_generate', 'koux_sync_nonce');
            $opts = self::get_options();
            $opts['api_key'] = self::generate_token(16);
            $opts['api_secret'] = self::generate_token(32);
            update_option(self::OPT_KEY, $opts);
            self::admin_notice('success', 'Credenciales generadas. Copialas a Koux Flexible (se muestran abajo).');
        }

        $opts = self::get_options();
        $active_tab = sanitize_text_field($_GET['tab'] ?? 'sync');

        ?>
        <div class="wrap koux-admin-wrap">
            <?php self::render_admin_dark_styles(); ?>

            <!-- Dashboard Grid Layout -->
            <div class="koux-dashboard-grid">
                <!-- Sidebar Lateral Fijo -->
                <div class="koux-sidebar-card">
                    <div class="koux-sidebar-search" style="margin-bottom: 12px; position: relative;">
                        <input type="search" id="koux-settings-search" placeholder="🔍 Buscar ajuste..." style="width:100%; background:rgba(10,11,20,0.8)!important; padding:8px 12px!important; border-radius:8px!important; font-size:12px!important;" />
                    </div>

                    <div class="koux-sidebar-group-title">
                        <span>💰 Comercial & Negocio</span>
                    </div>
                    <ul class="koux-sidebar-menu">
                        <li class="koux-sidebar-menu-item">
                            <a href="?page=koux-flexible-sync&tab=sync" class="<?php echo $active_tab === 'sync' ? 'active' : ''; ?>">
                                <span>🔄</span> Sync Precios (API)
                            </a>
                        </li>
                        <li class="koux-sidebar-menu-item">
                            <a href="?page=koux-flexible-sync&tab=tracking" class="<?php echo $active_tab === 'tracking' ? 'active' : ''; ?>">
                                <span>📦</span> Seguimiento & MySQL
                            </a>
                        </li>
                        <li class="koux-sidebar-menu-item">
                            <a href="?page=koux-flexible-sync&tab=pricing" class="<?php echo $active_tab === 'pricing' ? 'active' : ''; ?>">
                                <span>💰</span> Precios (Lógica Financiera)
                            </a>
                        </li>
                        <li class="koux-sidebar-menu-item">
                            <a href="<?php echo admin_url('admin.php?page=prontera-spa-wholesale'); ?>" style="color:#00d4aa;">
                                <span>🏬</span> Mayorista B2B (Prontera SPA) ↗
                            </a>
                        </li>
                        <li class="koux-sidebar-menu-item">
                            <a href="?page=koux-flexible-sync&tab=checkout" class="<?php echo $active_tab === 'checkout' ? 'active' : ''; ?>">
                                <span>🛒</span> Checkout (CBU & Retiro)
                            </a>
                        </li>
                        <li class="koux-sidebar-menu-item">
                            <a href="?page=koux-flexible-sync&tab=uruguay" class="<?php echo $active_tab === 'uruguay' ? 'active' : ''; ?>">
                                <span>🧥</span> Uruguay
                            </a>
                        </li>
                    </ul>

                    <div class="koux-sidebar-group-title">
                        <span>🔌 Integraciones</span>
                    </div>
                    <ul class="koux-sidebar-menu">
                        <li class="koux-sidebar-menu-item">
                            <a href="?page=koux-flexible-sync&tab=mercadolibre" class="<?php echo $active_tab === 'mercadolibre' ? 'active' : ''; ?>">
                                <span>🔌</span> Mercado Libre
                            </a>
                        </li>
                        <li class="koux-sidebar-menu-item">
                            <a href="?page=koux-flexible-sync&tab=invoices&invoice_tab=dashboard" class="<?php echo $active_tab === 'invoices' ? 'active' : ''; ?>">
                                <span>📋</span> Facturación (AFIP)
                            </a>
                        </li>
                    </ul>
                </div>

                <!-- Contenido Principal -->
                <div class="koux-dashboard-content">
                    <?php if ($active_tab === 'sync'): ?>
                        <?php self::render_sync_tab($opts); ?>
                    <?php elseif ($active_tab === 'wholesale'): ?>
                        <?php self::render_wholesale_tab($opts); ?>
                    <?php elseif ($active_tab === 'mercadolibre'): ?>
                        <?php self::render_mercadolibre_tab($opts); ?>
                    <?php elseif ($active_tab === 'pricing'): ?>
                        <?php self::render_pricing_logic_tab($opts); ?>
                    <?php elseif ($active_tab === 'invoices'): ?>
                        <?php Koux_Invoice_Admin::render_inline_page(); ?>
                    <?php elseif ($active_tab === 'uruguay'): ?>
                        <?php self::render_uruguay_tab(); ?>
                    <?php elseif ($active_tab === 'checkout'): ?>
                        <?php Koux_Checkout::render_biz_settings_tab($opts); ?>
                    <?php else: ?>
                        <?php self::render_tracking_tab($opts); ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <?php
    }

    // ─── Labels de estado de envío ───
    private static function estado_envio_label($key) {
        $map = [
            'ENVIAR'            => 'Empaquetar',
            'EN_CAMINO'         => 'En Camino',
            'ENTREGADO'         => 'Entregado',
            'DEVOLUCION'        => 'Devolución',
            'CAMBIO'            => 'Cambio',
            'ENVIO_KOUX'        => 'Envío hacia Koux',
            'RECIBIDO_KOUX'     => 'Recibido en Koux',
            'CAMBIO_ENVIAR'     => 'Enviar Cambio',
            'CAMBIO_EN_CAMINO'  => 'Cambio en Camino',
            'CAMBIO_ENTREGADO'  => 'Cambio Entregado',
        ];
        return $map[$key] ?? $key;
    }

    // ─── Labels de estado de producción ───
    private static function estado_produccion_label($key) {
        $map = [
            'PENDIENTE'      => 'Pendiente de Inicio',
            'CORTE'          => 'En Taller de Corte',
            'CORTE_LISTO'    => 'Corte Listo',
            'CONFECCION'     => 'En Confección',
            'STOCK'          => 'En Stock',
            'VENDIDO'        => 'Vendido / Entregado',
            'PERSONALIZADA'  => 'Personalizada',
        ];
        return $map[$key] ?? ($key ?: '—');
    }

    private static function estado_produccion_icon($key) {
        $map = [
            'PENDIENTE'      => '⏳',
            'CORTE'          => '✂️',
            'CORTE_LISTO'    => '✅',
            'CONFECCION'     => '🪡',
            'STOCK'          => '📦',
            'VENDIDO'        => '🏁',
            'PERSONALIZADA'  => '📐',
        ];
        return $map[$key] ?? '📋';
    }

    private static function estado_produccion_color($key) {
        $map = [
            'PENDIENTE'      => '#6b7280',
            'CORTE'          => '#f59e0b',
            'CORTE_LISTO'    => '#10b981',
            'CONFECCION'     => '#3b82f6',
            'STOCK'          => '#22c55e',
            'VENDIDO'        => '#16a34a',
            'PERSONALIZADA'  => '#8b5cf6',
        ];
        return $map[$key] ?? '#6b7280';
    }

    // ═══════════════════════════════════════════════════════════
    //  GARANTÍA
    // ═══════════════════════════════════════════════════════════

    /**
     * Calcula datos de garantía a partir de la fecha de creación del pedido.
     */
    public static function calcular_garantia($fecha_creacion) {
        $opts = self::get_options();
        $anios = (int) ($opts['garantia_anios'] ?? 1);

        try {
            $fecha_compra = new DateTime($fecha_creacion);
        } catch (\Exception $e) {
            return [
                'fecha_compra'      => '',
                'fecha_vencimiento'  => '',
                'dias_restantes'     => 0,
                'vigente'           => false,
                'duracion_anios'    => $anios,
            ];
        }

        $fecha_vencimiento = (clone $fecha_compra)->modify("+{$anios} years");
        $ahora = new DateTime();
        $vigente = $ahora <= $fecha_vencimiento;
        $dias_restantes = 0;
        if ($vigente) {
            $dias_restantes = (int) $ahora->diff($fecha_vencimiento)->days;
        }

        return [
            'fecha_compra'      => $fecha_compra->format('d/m/Y'),
            'fecha_vencimiento'  => $fecha_vencimiento->format('d/m/Y'),
            'dias_restantes'     => $dias_restantes,
            'vigente'           => $vigente,
            'duracion_anios'    => $anios,
        ];
    }


    /**
     * Render Uruguay module admin tab.
    */
   private static function render_uruguay_tab() {
       $reset_url = admin_url('admin-post.php?action=koux_uruguay_reset&_wpnonce=' . wp_create_nonce('koux_uruguay_reset'));
       $reset_done = !empty($_GET['uruguay_reset']);
       ?>
       <div style="margin-top: 16px;">
           <h2>🧥 Uruguay — Gestión de Camperas</h2>
           <p>Módulo independiente para gestionar inventario local de camperas en <code><?php echo esc_html(home_url('/uruguay/')); ?></code></p>
           <p>PIN de acceso: <strong>2003</strong></p>

           <p style="margin-top:12px;">
               <a href="<?php echo esc_url(home_url('/uruguayadmin/')); ?>" class="button button-primary" target="_blank">
                   🕒 Historial de cambios y Rollback
               </a>
           </p>

           <?php if ($reset_done): ?>
           <div class="notice notice-success inline">
               <p>✅ Tablas de Uruguay reiniciadas correctamente.</p>
           </div>
           <?php endif; ?>

           <hr>
           <h3>⚠️ Peligro</h3>
           <p>Esto borra TODOS los modelos y movimientos del módulo Uruguay. No afecta otros datos.</p>
           <p>
               <a href="<?php echo esc_url($reset_url); ?>"
                  class="button button-secondary"
                  onclick="return confirm('¿Estás seguro? Se van a borrar todos los modelos y el historial del módulo Uruguay.');">
                  🗑️ Reiniciar tablas de Uruguay
               </a>
           </p>
       </div>
       <?php
   }

   private static function render_sync_tab($opts) {
        ?>
        <div style="margin-top: 16px;">
            <p>Koux Flexible envía a este sitio los precios calculados y el plugin actualiza el <strong>regular_price</strong> de productos/variaciones por SKU.</p>

            <h2>Configuración</h2>
            <form method="post" action="options.php">
                <?php settings_fields(self::OPT_GROUP); ?>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="api_key">API Key</label></th>
                        <td><input name="<?php echo esc_attr(self::OPT_KEY); ?>[api_key]" id="api_key"
                                   value="<?php echo esc_attr($opts['api_key'] ?? ''); ?>" class="regular-text" autocomplete="new-password" placeholder="ej: 73b004f0278357aaa8fa9acfae39c364" /></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="api_secret">API Secret</label></th>
                        <td>
                            <div style="display:flex;gap:8px;align-items:center;">
                                <input name="<?php echo esc_attr(self::OPT_KEY); ?>[api_secret]" id="api_secret"
                                       type="password" value="<?php echo esc_attr($opts['api_secret'] ?? ''); ?>"
                                       class="regular-text" autocomplete="new-password" placeholder="ej: 56a6feeb12d7d85bc91022dfeb213afe..." />
                                <button type="button" class="button button-secondary" id="koux-toggle-secret"
                                        onclick="var el=document.getElementById('api_secret');el.type=el.type==='password'?'text':'password';this.textContent=el.type==='password'?'? Mostrar':'? Ocultar';">
                                    ? Mostrar
                                </button>
                            </div>
                            <?php if (!empty($opts['api_secret'])): ?>
                            <p class="description">✅ Credenciales configuradas. Copialas desde la tabla de abajo.</p>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="max_skew_seconds">Ventana timestamp (seg)</label></th>
                        <td><input name="<?php echo esc_attr(self::OPT_KEY); ?>[max_skew_seconds]" id="max_skew_seconds"
                                   value="<?php echo esc_attr($opts['max_skew_seconds'] ?? 300); ?>" class="small-text" /></td>
                    </tr>
                </table>
                <?php submit_button('Guardar configuración'); ?>
            </form>

            <hr />
            <h2>Credenciales actuales</h2>
            <p>Estas credenciales son usadas tanto por <strong>Price Sync</strong> como por <strong>ML Pull</strong> (Django consulta órdenes ML al plugin).</p>

            <?php if (!empty($opts['api_key'])): ?>
            <table class="widefat striped" style="max-width:650px;">
                <thead><tr><th style="width:140px;">Campo</th><th>Valor</th></tr></thead>
                <tbody>
                    <tr><td><strong>URL / Endpoint</strong></td><td><code><?php echo esc_html(rest_url(self::REST_NS . '/prices')); ?></code></td></tr>
                    <tr><td><strong>API Key</strong></td><td><code><?php echo esc_html($opts['api_key']); ?></code></td></tr>
                    <tr><td><strong>API Secret</strong></td>
                        <td>
                            <code id="koux-secret-display" style="user-select:all;">
                                <?php echo esc_html($opts['api_secret']); ?>
                            </code>
                        </td>
                    </tr>
                </tbody>
            </table>
            <?php else: ?>
            <p>No hay credenciales generadas. Usá el botón de abajo o completá los campos manualmente.</p>
            <?php endif; ?>

            <form method="post" style="margin-top:14px;">
                <?php wp_nonce_field('koux_sync_generate', 'koux_sync_nonce'); ?>
                <?php submit_button('🔄 Generar nuevas credenciales', 'secondary', 'koux_generate_creds'); ?>
                <p class="description">Al generar nuevas, las anteriores dejarán de funcionar. Actualizá Koux Flexible con las nuevas.</p>
            </form>
        </div>
        <?php
    }

    private static function render_tracking_tab($opts) {
        ?>
        <div style="margin-top: 16px;">
            <p>Página pública donde los clientes pueden consultar el estado de su pedido, producción, envío y garantía.</p>
            <p><strong>URL de ejemplo:</strong> <code><?php echo esc_html(home_url('/pedidos/26130/')); ?></code> (año 2026, orden WooCommerce #130)</p>

            <form method="post" action="options.php">
                <?php settings_fields(self::OPT_GROUP); ?>

                <h2>Conexión a Base de Datos (Django/MySQL)</h2>
                <p>El plugin se conecta directamente a la base de datos MySQL donde corre Django para obtener datos enriquecidos de producción, tracking y garantía.</p>

                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="db_host">MySQL Host</label></th>
                        <td><input name="<?php echo esc_attr(self::OPT_KEY); ?>[db_host]" id="db_host"
                                   value="<?php echo esc_attr($opts['db_host'] ?? ''); ?>" class="regular-text"
                                   placeholder="ej: mysql.koux.com.ar" /></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="db_port">Puerto</label></th>
                        <td><input name="<?php echo esc_attr(self::OPT_KEY); ?>[db_port]" id="db_port"
                                   value="<?php echo esc_attr($opts['db_port'] ?? '3306'); ?>" class="small-text" /></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="db_name">Base de Datos</label></th>
                        <td><input name="<?php echo esc_attr(self::OPT_KEY); ?>[db_name]" id="db_name"
                                   value="<?php echo esc_attr($opts['db_name'] ?? ''); ?>" class="regular-text"
                                   placeholder="ej: u195825958_koux_flexible" /></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="db_user">Usuario</label></th>
                        <td><input name="<?php echo esc_attr(self::OPT_KEY); ?>[db_user]" id="db_user"
                                   value="<?php echo esc_attr($opts['db_user'] ?? ''); ?>" class="regular-text" autocomplete="off" /></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="db_password">Contraseña</label></th>
                        <td><input name="<?php echo esc_attr(self::OPT_KEY); ?>[db_password]" id="db_password"
                                   type="password" value="<?php echo esc_attr($opts['db_password'] ?? ''); ?>" class="regular-text" autocomplete="off" /></td>
                    </tr>
                </table>

                <p>
                    <button type="button" id="koux-test-db-btn" class="button button-secondary">
                        🔌 Probar Conexión MySQL
                    </button>
                    <span id="koux-test-db-result" style="margin-left: 10px; font-weight: 600;"></span>
                </p>

                <hr />

                <h2>Garantía</h2>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="garantia_anios">Duración de garantía (años)</label></th>
                        <td><input name="<?php echo esc_attr(self::OPT_KEY); ?>[garantia_anios]" id="garantia_anios"
                                   type="number" min="0" max="10" step="1"
                                   value="<?php echo esc_attr($opts['garantia_anios'] ?? 1); ?>" class="small-text" /></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="garantia_terminos">Bases y Condiciones de Garantía</label></th>
                        <td>
                            <?php
                            wp_editor(
                                $opts['garantia_terminos'] ?? '',
                                'garantia_terminos',
                                [
                                    'textarea_name' => self::OPT_KEY . '[garantia_terminos]',
                                    'textarea_rows' => 10,
                                    'media_buttons' => false,
                                    'teeny'         => true,
                                ]
                            );
                            ?>
                            <p class="description">Este texto se mostrará en la página de seguimiento cuando el cliente expanda "Ver bases y condiciones".</p>
                        </td>
                    </tr>
                </table>

                <?php submit_button('Guardar configuración de Seguimiento'); ?>
            </form>

            <hr />

            <h2>Cómo compartir el enlace con tus clientes</h2>
            <p>El formato es: <code><?php echo esc_html(home_url('/pedidos/AA')); ?>{número_de_orden}</code></p>
            <p>Donde <strong>AA</strong> son los últimos 2 dígitos del año (ej: 26 para 2026) y <strong>{número_de_orden}</strong> es el ID de la orden en WooCommerce.</p>
            <p>Ejemplos:</p>
            <ul style="list-style: disc; padding-left: 20px;">
                <li>Orden #130 del 2026 → <a href="<?php echo esc_attr(home_url('/pedidos/26130/')); ?>" target="_blank"><?php echo esc_html(home_url('/pedidos/26130/')); ?></a></li>
                <li>Orden #487 del 2025 → <a href="<?php echo esc_attr(home_url('/pedidos/25487/')); ?>" target="_blank"><?php echo esc_html(home_url('/pedidos/25487/')); ?></a></li>
            </ul>
            <p><em>Nota: El año se usa como prefijo opcional para organización visual. El plugin usa principalmente el número de orden.</em></p>
        </div>
        <script>
        (function() {
            var btn = document.getElementById('koux-test-db-btn');
            var res = document.getElementById('koux-test-db-result');
            if (!btn || !res) return;
            btn.addEventListener('click', function() {
                res.textContent = '⏳ Probando...';
                res.style.color = '#6b7280';
                var formData = new FormData();
                formData.append('action', 'koux_test_db');
                formData.append('koux_test_db_nonce', '<?php echo wp_create_nonce("koux_test_db_nonce"); ?>');
                formData.append('db_host', document.getElementById('db_host').value);
                formData.append('db_port', document.getElementById('db_port').value);
                formData.append('db_name', document.getElementById('db_name').value);
                formData.append('db_user', document.getElementById('db_user').value);
                formData.append('db_password', document.getElementById('db_password').value);

                fetch('<?php echo esc_js(admin_url("admin-post.php")); ?>', {
                    method: 'POST',
                    body: formData
                })
                .then(function(r) { return r.json(); })
                .then(function(j) {
                    if (j.success) {
                        res.textContent = '✅ ' + j.data;
                        res.style.color = '#16a34a';
                    } else {
                        res.textContent = '❌ ' + j.data;
                        res.style.color = '#dc2626';
                    }
                })
                .catch(function() {
                    res.textContent = '❌ Error de red al probar conexión.';
                    res.style.color = '#dc2626';
                });
            });
        })();
        </script>
        <?php
    }

    // ═══════════════════════════════════════════════════════════
    //  ADMIN – MERCADO LIBRE TAB
    // ═══════════════════════════════════════════════════════════

    private static function render_mercadolibre_tab($opts) {
        $ml_app_id = $opts['ml_app_id'] ?? '';
        $ml_client_secret = $opts['ml_client_secret'] ?? '';
        $ml_site_id = $opts['ml_site_id'] ?? 'MLA';
        $ml_timeout_s = $opts['ml_timeout_s'] ?? 25;
        $has_token = !empty($opts['ml_access_token']);
        $seller_id = $opts['ml_seller_id'] ?? '';
        $expires_at = intval($opts['ml_expires_at'] ?? 0);
        $remaining = max(0, $expires_at - time());
        $oauth_callback_url  = rest_url(self::REST_NS . '/ml/oauth/callback');
        $webhook_callback_url = rest_url(self::REST_NS . '/ml/webhooks');
        ?>
        <div style="margin-top: 16px;">
            <h2>Integración con Mercado Libre</h2>
            <p>El plugin actúa como <strong>proxy</strong> entre Mercado Libre y Koux Flexible (Django).</p>
            <ul style="list-style: disc; padding-left: 20px;">
                <li>Mercado Libre envía notificaciones a este sitio (<code>koux.com.ar</code>).</li>
                <li>El plugin sincroniza periódicamente las órdenes desde la API de ML.</li>
                <li>Django consulta (<strong>pull</strong>) las órdenes desde este plugin via REST API.</li>
            </ul>

            <h3>Estado de la Conexión</h3>
            <?php if ($has_token): ?>
                <div class="notice notice-success inline">
                    <p>✅ Conectado como <strong><?php echo esc_html($seller_id ?: '?'); ?></strong></p>
                    <p>Token expira en: <strong><?php echo esc_html(gmdate('H:i:s', $remaining)); ?></strong></p>
                </div>
            <?php else: ?>
                <div class="notice notice-warning inline">
                    <p>🔴 No conectado. Configurá los datos de la aplicación de Mercado Libre y autorizá el acceso.</p>
                </div>
            <?php endif; ?>

            <h3>Configuración de la App de Mercado Libre</h3>
            <p>Creá una aplicación en <a href="https://developers.mercadolibre.com.ar/" target="_blank">developers.mercadolibre.com.ar</a> y configurá estas dos URLs:</p>
            <table class="widefat striped" style="max-width:700px;">
                <thead><tr><th style="width:180px;">Campo en ML</th><th>Valor</th></tr></thead>
                <tbody>
                    <tr>
                        <td><strong>Redirect URI</strong></td>
                        <td><code><?php echo esc_html($oauth_callback_url); ?></code></td>
                    </tr>
                    <tr>
                        <td><strong>Notifications URL</strong></td>
                        <td><code><?php echo esc_html($webhook_callback_url); ?></code></td>
                    </tr>
                </tbody>
            </table>
            <p class="description">📌 <strong>Redirect URI:</strong> Para el flujo OAuth (inicio de sesión con ML).<br>
            📌 <strong>Notifications URL:</strong> Para que ML envíe notificaciones de eventos (órdenes nuevas, cambios de estado, reclamos).</p>

            <form method="post" action="options.php">
                <?php settings_fields(self::OPT_GROUP); ?>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="ml_app_id">App ID</label></th>
                        <td><input name="<?php echo esc_attr(self::OPT_KEY); ?>[ml_app_id]" id="ml_app_id"
                                   value="<?php echo esc_attr($ml_app_id); ?>" class="regular-text" /></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="ml_client_secret">Client Secret</label></th>
                        <td><input name="<?php echo esc_attr(self::OPT_KEY); ?>[ml_client_secret]" id="ml_client_secret"
                                   type="password" value="<?php echo esc_attr($ml_client_secret); ?>"
                                   class="regular-text" autocomplete="off" /></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="ml_site_id">Site ID</label></th>
                        <td><input name="<?php echo esc_attr(self::OPT_KEY); ?>[ml_site_id]" id="ml_site_id"
                                   value="<?php echo esc_attr($ml_site_id); ?>" class="small-text" /></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="ml_timeout_s">Timeout (seg)</label></th>
                        <td><input name="<?php echo esc_attr(self::OPT_KEY); ?>[ml_timeout_s]" id="ml_timeout_s"
                                   type="number" min="5" max="60" step="1"
                                   value="<?php echo esc_attr($ml_timeout_s); ?>" class="small-text" /></td>
                    </tr>
                </table>
                <?php submit_button('Guardar configuración de Mercado Libre'); ?>
            </form>

            <hr />

            <h3>Autorizar Aplicación</h3>
            <p>Después de guardar App ID y Client Secret, hacé clic en "Conectar" para autorizar el acceso a Mercado Libre.</p>
            <button id="koux-ml-connect-btn" class="button button-primary">
                🔗 Conectar Mercado Libre
            </button>
            <span id="koux-ml-connect-status" style="margin-left: 10px; font-weight: 600;"></span>
            <script>
            (function() {
                var btn = document.getElementById('koux-ml-connect-btn');
                var status = document.getElementById('koux-ml-connect-status');
                if (!btn) return;
                btn.addEventListener('click', function() {
                    status.textContent = '⏳ Conectando...';
                    status.style.color = '#6b7280';
                    btn.disabled = true;
                    fetch('<?php echo esc_js(rest_url(self::REST_NS . '/ml/oauth/start')); ?>')
                        .then(function(r) { return r.json(); })
                        .then(function(j) {
                            if (j.ok && j.auth_url) {
                                status.textContent = '';
                                window.open(j.auth_url, '_blank');
                            } else {
                                status.textContent = '❌ Error: no se pudo obtener la URL de autorización.';
                                status.style.color = '#dc2626';
                                btn.disabled = false;
                            }
                        })
                        .catch(function(err) {
                            status.textContent = '❌ Error de red: ' + err.message;
                            status.style.color = '#dc2626';
                            btn.disabled = false;
                        });
                });
            })();
            </script>

            <hr />

            <h3>REST API para Django</h3>
            <p>Django consulta las órdenes desde estos endpoints (usando las mismas credenciales HMAC del Price Sync):</p>
            <table class="widefat striped" style="max-width:700px;">
                <thead><tr><th>Endpoint</th><th>Descripción</th></tr></thead>
                <tbody>
                    <tr><td><code>GET <?php echo esc_html(rest_url(self::REST_NS . '/ml/orders')); ?></code></td><td>Lista órdenes ML pendientes</td></tr>
                    <tr><td><code>GET <?php echo esc_html(rest_url(self::REST_NS . '/ml/orders/{id}')); ?></code></td><td>Detalle de una orden</td></tr>
                    <tr><td><code>POST <?php echo esc_html(rest_url(self::REST_NS . '/ml/orders/{id}/processed')); ?></code></td><td>Marca orden como procesada</td></tr>
                    <tr><td><code>POST <?php echo esc_html(rest_url(self::REST_NS . '/ml/sync')); ?></code></td><td>Dispara sincronización manual</td></tr>
                    <tr><td><code>GET <?php echo esc_html(rest_url(self::REST_NS . '/ml/oauth/status')); ?></code></td><td>Estado de la conexión ML</td></tr>
                </tbody>
            </table>

            <h3>Credenciales HMAC para Django</h3>
            <p>Django usa las mismas credenciales del <strong>Price Sync</strong> (arriba en la pestaña "Sincronización de Precios") para autenticarse en estos endpoints.</p>

            <h3>Cron de Sincronización</h3>
            <p>El plugin sincroniza órdenes desde Mercado Libre automáticamente cada 15 minutos.</p>
            <p>Próxima ejecución programada: 
                <?php
                $next = wp_next_scheduled('koux_ml_sync_cron');
                echo $next ? esc_html(gmdate('Y-m-d H:i:s', $next)) : '—';
                ?>
            </p>
            <p>Total de órdenes en tabla local: 
                <?php
                global $wpdb;
                $table = $wpdb->prefix . self::ML_ORDERS_TABLE;
                $total = $wpdb->get_var("SELECT COUNT(*) FROM {$table}");
                $pending = $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE processed = 0");
                echo intval($total) . ' (' . intval($pending) . ' pendientes)';
                ?>
            </p>
        </div>
        <?php
        }

    // ═══════════════════════════════════════════════════════════
    //  ML WEBHOOKS – Receive notifications from Mercado Libre
    // ═══════════════════════════════════════════════════════════

    /**
     * POST /ml/webhooks
     * Recibe notificaciones de Mercado Libre (topic: orders, claims, etc).
     * ML envía el resource como query param: /ml/webhooks?topic=orders&resource_id=123
     */
    public static function rest_ml_webhooks($request) {
        $body = json_decode($request->get_body(), true);
        if (!is_array($body)) $body = [];

        $topic = sanitize_text_field($request->get_param('topic') ?: ($body['topic'] ?? ''));
        $resource = sanitize_text_field($body['resource'] ?? '');
        $resource_id = sanitize_text_field($request->get_param('resource_id') ?: '');
        if (empty($resource_id) && !empty($resource)) {
            $parts = explode('/', trim($resource, '/'));
            $resource_id = sanitize_text_field(end($parts) ?: $resource);
        }

        if (empty($topic) || empty($resource_id)) {
            return new WP_Error('ml_webhook', 'Faltan topic/resource.', ['status' => 400]);
        }

        // Store webhook event for async processing
        global $wpdb;
        $table_name = $wpdb->prefix . 'koux_ml_webhooks';
        self::ensure_webhooks_table();

        $wpdb->insert($table_name, [
            'topic'       => $topic,
            'resource_id' => $resource_id,
            'raw_json'    => json_encode($body, JSON_UNESCAPED_UNICODE),
            'processed'   => 0,
        ]);

        // Trigger immediate sync for relevant topics
        if (in_array($topic, ['orders', 'orders_v2', 'claims', 'questions', 'messages'], true)) {
            if (!wp_next_scheduled('koux_ml_webhook_sync')) {
                wp_schedule_single_event(time() + 5, 'koux_ml_webhook_sync');
            }
        }

        return new WP_REST_Response(['ok' => true, 'message' => 'Webhook recibido.'], 200);
    }

    private static function ensure_webhooks_table() {
        global $wpdb;
        $table = $wpdb->prefix . 'koux_ml_webhooks';
        $charset = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE IF NOT EXISTS {$table} (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            topic VARCHAR(50) NOT NULL,
            resource_id VARCHAR(64) NOT NULL,
            raw_json LONGTEXT NOT NULL,
            processed TINYINT(1) NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_processed (processed, created_at),
            KEY idx_topic (topic)
        ) {$charset};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);
    }

    // ═══════════════════════════════════════════════════════════
    //  ML SHIPMENTS – Update tracking on Mercado Libre
    // ═══════════════════════════════════════════════════════════

    /**
     * POST /ml/shipments/{shipment_id}/tracking
     * Django envía número de tracking para actualizar en Mercado Libre.
     *
     * Body JSON: { "tracking_number": "ABC123", "carrier": "correo_argentino" }
     */
    public static function rest_ml_shipment_tracking($request) {
        $auth = self::ml_auth_check($request);
        if (is_wp_error($auth)) return $auth;

        $shipment_id = $request->get_param('shipment_id');
        $body = json_decode($request->get_body(), true);
        $tracking_number = sanitize_text_field($body['tracking_number'] ?? '');
        $carrier = sanitize_text_field($body['carrier'] ?? 'correo_argentino');

        if (empty($shipment_id) || empty($tracking_number)) {
            return new WP_Error('ml_shipment', 'Faltan shipment_id/tracking_number.', ['status' => 400]);
        }

        $token = self::ml_ensure_fresh_token();
        if (is_wp_error($token)) {
            return $token;
        }

        $opts = self::get_options();
        $timeout = $opts['ml_timeout_s'] ?? 25;

        $data = [
            'tracking_number' => $tracking_number,
            'carrier'         => $carrier,
            'status'          => 'shipped',
        ];

        $resp = wp_remote_post(self::ML_API . '/shipments/' . urlencode($shipment_id), [
            'headers' => [
                'Authorization' => 'Bearer ' . $token,
                'Content-Type'  => 'application/json',
            ],
            'body'    => json_encode($data, JSON_UNESCAPED_UNICODE),
            'method'  => 'PUT',
            'timeout' => $timeout,
        ]);

        if (is_wp_error($resp)) {
            return new WP_Error('ml_api', 'Error al actualizar tracking: ' . $resp->get_error_message(), ['status' => 500]);
        }

        $status = wp_remote_retrieve_response_code($resp);
        $resp_body = wp_remote_retrieve_body($resp);

        if ($status < 200 || $status >= 300) {
            return new WP_Error('ml_api', 'ML rechazó tracking update HTTP ' . $status . ': ' . substr($resp_body, 0, 400), ['status' => $status]);
        }

        return new WP_REST_Response([
            'ok'      => true,
            'message' => 'Tracking actualizado en Mercado Libre.',
            'data'    => json_decode($resp_body, true),
        ]);
    }

    /**
     * GET /ml/shipments/{shipment_id}/label
     * Descarga la etiqueta PDF/ZIP de Mercado Libre para un shipment.
     */
    public static function rest_ml_shipment_label($request) {
        $auth = self::ml_auth_check($request);
        if (is_wp_error($auth)) return $auth;

        $shipment_id = $request->get_param('shipment_id');

        if (empty($shipment_id)) {
            return new WP_Error('ml_shipment', 'Falta shipment_id.', ['status' => 400]);
        }

        $token = self::ml_ensure_fresh_token();
        if (is_wp_error($token)) {
            return $token;
        }

        $opts = self::get_options();
        $timeout = $opts['ml_timeout_s'] ?? 25;

        // Mercado Libre API para etiquetas PDF
        $url = self::ML_API . '/shipment_labels?shipment_ids=' . urlencode($shipment_id) . '&response_type=pdf';

        $resp = wp_remote_get($url, [
            'headers' => [
                'Authorization' => 'Bearer ' . $token,
            ],
            'timeout' => $timeout,
        ]);

        if (is_wp_error($resp)) {
            return new WP_Error('ml_api', 'Error al obtener etiqueta: ' . $resp->get_error_message(), ['status' => 500]);
        }

        $status = wp_remote_retrieve_response_code($resp);
        $resp_body = wp_remote_retrieve_body($resp);

        if ($status < 200 || $status >= 300) {
            return new WP_Error('ml_api', 'ML rechazó descarga de etiqueta HTTP ' . $status . ': ' . substr($resp_body, 0, 400), ['status' => $status]);
        }
        
        $content_type = wp_remote_retrieve_header($resp, 'content-type');

        // Retornamos el binario encodado en base64 para que el JSON pase sin problemas,
        // o podríamos retornar raw response. Como es API REST JSON, base64 es lo más seguro.
        return new WP_REST_Response([
            'ok'           => true,
            'content_type' => $content_type,
            'filename'     => "Etiqueta_ML_{$shipment_id}.pdf",
            'base64_data'  => base64_encode($resp_body),
        ]);
    }

    /**
     * GET /ml/items
     * Obtiene lista de publicaciones del vendedor en Mercado Libre.
     */
    public static function rest_ml_items_list($request) {
        $auth = self::ml_auth_check($request);
        if (is_wp_error($auth)) return $auth;

        $token = self::ml_ensure_fresh_token();
        if (is_wp_error($token)) return $token;

        $opts = self::get_options();
        $seller_id = $opts['ml_seller_id'] ?? '';
        if (empty($seller_id)) {
            $me = self::ml_get_my_user($token);
            if (is_wp_error($me)) return $me;
            $seller_id = strval($me['id'] ?? '');
            $opts['ml_seller_id'] = $seller_id;
            update_option(self::OPT_KEY, $opts);
        }

        $offset = intval($request->get_param('offset') ?? 0);
        $limit  = intval($request->get_param('limit') ?? 50);
        $status = $request->get_param('status');
        $query  = $request->get_param('q');

        $search = self::ml_search_items($token, $seller_id, $offset, $limit, $status, $query);
        if (is_wp_error($search)) return $search;

        $item_ids = $search['results'] ?? [];
        $items_detail = [];

        if (!empty($item_ids)) {
            // Multiget items up to 50 at a time
            $chunks = array_chunk($item_ids, 20);
            foreach ($chunks as $chunk) {
                $ids_str = implode(',', $chunk);
                $res = self::ml_api_get('/items', $token, ['ids' => $ids_str]);
                if (!is_wp_error($res) && is_array($res)) {
                    foreach ($res as $item_node) {
                        if (($item_node['code'] ?? 0) === 200 && !empty($item_node['body'])) {
                            $b = $item_node['body'];
                            $items_detail[] = [
                                'id'                 => $b['id'] ?? '',
                                'title'              => $b['title'] ?? '',
                                'price'              => $b['price'] ?? 0,
                                'thumbnail'          => $b['thumbnail'] ?? '',
                                'status'             => $b['status'] ?? '',
                                'available_quantity' => $b['available_quantity'] ?? 0,
                                'permalink'          => $b['permalink'] ?? '',
                                'category_id'        => $b['category_id'] ?? '',
                                'listing_type_id'    => $b['listing_type_id'] ?? '',
                            ];
                        }
                    }
                }
            }
        }

        return new WP_REST_Response([
            'ok'      => true,
            'total'   => intval($search['paging']['total'] ?? count($items_detail)),
            'offset'  => $offset,
            'limit'   => $limit,
            'results' => $items_detail,
        ]);
    }

    /**
     * POST /ml/items/validate
     * Valida un payload de publicación nueva contra /items/validate en Mercado Libre sin publicarlo.
     */
    public static function rest_ml_items_validate($request) {
        $auth = self::ml_auth_check($request, $request->get_body());
        if (is_wp_error($auth)) return $auth;

        $body = $request->get_json_params();
        if (empty($body) || !is_array($body)) {
            return new WP_Error('ml_item_validate', 'Body JSON inválido.', ['status' => 400]);
        }

        unset($body['description_plain_text'], $body['pause_after_create']);

        $token = self::ml_ensure_fresh_token();
        if (is_wp_error($token)) return $token;

        $res = self::ml_api_post('/items/validate', $token, $body);
        if (is_wp_error($res)) {
            return new WP_REST_Response([
                'ok'    => false,
                'valid' => false,
                'error' => $res->get_error_message(),
            ], 200);
        }

        return new WP_REST_Response([
            'ok'    => true,
            'valid' => true,
            'data'  => $res,
        ], 200);
    }

    /**
     * POST /ml/items
     * Crea una publicación nueva en Mercado Libre y opcionalmente carga descripción y la pausa.
     */
    public static function rest_ml_items_create($request) {
        $auth = self::ml_auth_check($request, $request->get_body());
        if (is_wp_error($auth)) return $auth;

        $body = $request->get_json_params();
        if (empty($body) || !is_array($body)) {
            return new WP_Error('ml_item_create', 'Body JSON inválido.', ['status' => 400]);
        }

        if (empty($body['title']) || empty($body['category_id']) || empty($body['listing_type_id']) || (empty($body['price']) && empty($body['variations']))) {
            return new WP_Error('ml_item_create', 'Faltan campos obligatorios (title, category_id, listing_type_id, price o variations).', ['status' => 400]);
        }

        $description_text = trim(strval($body['description_plain_text'] ?? ''));
        $pause_after = !empty($body['pause_after_create']);
        unset($body['description_plain_text'], $body['pause_after_create']);

        $token = self::ml_ensure_fresh_token();
        if (is_wp_error($token)) return $token;

        $created = self::ml_api_post('/items', $token, $body);
        if (is_wp_error($created)) return $created;

        $new_id = strval($created['id'] ?? '');
        $description_ok = true;
        $description_error = '';
        $paused_after_create = false;
        $pause_error = '';

        if ($new_id !== '' && $description_text !== '') {
            $desc_res = self::ml_api_post('/items/' . urlencode($new_id) . '/description', $token, [
                'plain_text' => $description_text,
            ]);
            if (is_wp_error($desc_res)) {
                $description_ok = false;
                $description_error = $desc_res->get_error_message();
            }
        }

        if ($new_id !== '' && $pause_after) {
            $pause_res = self::ml_api_put('/items/' . urlencode($new_id), $token, [
                'status' => 'paused',
            ]);
            if (is_wp_error($pause_res)) {
                $pause_error = $pause_res->get_error_message();
            } else {
                $paused_after_create = true;
                $created['status'] = $pause_res['status'] ?? 'paused';
            }
        }

        return new WP_REST_Response([
            'ok'                  => true,
            'item'                => $created,
            'description_ok'      => $description_ok,
            'description_error'   => $description_error,
            'paused_after_create' => $paused_after_create,
            'pause_error'         => $pause_error,
        ], 201);
    }

    /**
     * GET /ml/items/{item_id}
     * Obtiene detalle completo de una publicación de ML (con descripción).
     */
    public static function rest_ml_items_get($request) {
        $auth = self::ml_auth_check($request);
        if (is_wp_error($auth)) return $auth;

        $item_id = $request->get_param('item_id');
        if (empty($item_id)) {
            return new WP_Error('ml_item', 'Falta item_id.', ['status' => 400]);
        }

        $token = self::ml_ensure_fresh_token();
        if (is_wp_error($token)) return $token;

        $detail = self::ml_api_get('/items/' . urlencode($item_id), $token);
        if (is_wp_error($detail)) return $detail;

        $desc = self::ml_api_get('/items/' . urlencode($item_id) . '/description', $token);
        $plain_text = '';
        if (!is_wp_error($desc) && isset($desc['plain_text'])) {
            $plain_text = $desc['plain_text'];
        }

        $detail['description'] = $plain_text;

        return new WP_REST_Response([
            'ok'   => true,
            'item' => $detail,
        ]);
    }

    /**
     * PUT /ml/items/{item_id}
     * Actualiza campos de la publicación en Mercado Libre (title, price, available_quantity, status, etc.)
     */
    public static function rest_ml_items_update($request) {
        $auth = self::ml_auth_check($request, $request->get_body());
        if (is_wp_error($auth)) return $auth;

        $item_id = $request->get_param('item_id');
        if (empty($item_id)) {
            return new WP_Error('ml_item', 'Falta item_id.', ['status' => 400]);
        }

        $body = $request->get_json_params();
        if (empty($body) || !is_array($body)) {
            return new WP_Error('ml_item', 'Body JSON inválido.', ['status' => 400]);
        }

        $token = self::ml_ensure_fresh_token();
        if (is_wp_error($token)) return $token;

        $res = self::ml_api_put('/items/' . urlencode($item_id), $token, $body);
        if (is_wp_error($res)) return $res;

        return new WP_REST_Response([
            'ok'   => true,
            'item' => $res,
        ]);
    }

    /**
     * PUT /ml/items/{item_id}/description
     * Actualiza la descripción de una publicación en Mercado Libre.
     */
    public static function rest_ml_items_update_description($request) {
        $auth = self::ml_auth_check($request, $request->get_body());
        if (is_wp_error($auth)) return $auth;

        $item_id = $request->get_param('item_id');
        if (empty($item_id)) {
            return new WP_Error('ml_item', 'Falta item_id.', ['status' => 400]);
        }

        $body = $request->get_json_params();
        $desc_text = strval($body['description'] ?? '');

        $token = self::ml_ensure_fresh_token();
        if (is_wp_error($token)) return $token;

        $res = self::ml_api_put('/items/' . urlencode($item_id) . '/description', $token, [
            'plain_text' => $desc_text,
        ]);
        if (is_wp_error($res)) return $res;

        return new WP_REST_Response([
            'ok'   => true,
            'data' => $res,
        ]);
    }

    /**
     * PUT /ml/items/{item_id}/pictures
     * Actualiza las imágenes de una publicación en Mercado Libre (reordena/agrega/quita).
     */
    public static function rest_ml_items_update_pictures($request) {
        $auth = self::ml_auth_check($request, $request->get_body());
        if (is_wp_error($auth)) return $auth;

        $item_id = $request->get_param('item_id');
        if (empty($item_id)) {
            return new WP_Error('ml_item', 'Falta item_id.', ['status' => 400]);
        }

        $body = $request->get_json_params();
        $pictures = $body['pictures'] ?? [];

        $token = self::ml_ensure_fresh_token();
        if (is_wp_error($token)) return $token;

        $res = self::ml_api_put('/items/' . urlencode($item_id), $token, [
            'pictures' => $pictures,
        ]);
        if (is_wp_error($res)) return $res;

        return new WP_REST_Response([
            'ok'   => true,
            'item' => $res,
        ]);
    }

    /**
     * POST /ml/items/bulk-update-prices
     * Actualización masiva de precios en Mercado Libre.
     * Payload: { "items": [ {"ml_item_id": "MLA...", "price": 12345.67}, ... ], "dry_run": false }
     */
    public static function rest_ml_items_bulk_update_prices($request) {
        $auth = self::ml_auth_check($request, $request->get_body());
        if (is_wp_error($auth)) return $auth;

        $body = $request->get_json_params();
        $items = $body['items'] ?? [];
        $dry_run = !empty($body['dry_run']);

        if (empty($items) || !is_array($items)) {
            return new WP_Error('ml_bulk', 'No se proporcionaron ítems para actualizar.', ['status' => 400]);
        }

        $token = self::ml_ensure_fresh_token();
        if (is_wp_error($token)) return $token;

        $updated = 0;
        $errors = [];

        foreach ($items as $it) {
            $ml_id = strval($it['ml_item_id'] ?? $it['id'] ?? '');
            $var_id = strval($it['ml_variation_id'] ?? $it['variation_id'] ?? '');
            $price = floatval($it['price'] ?? 0);
            if (empty($ml_id) || $price <= 0) {
                continue;
            }

            if ($dry_run) {
                $updated++;
                continue;
            }

            if (!empty($var_id)) {
                $payload = [
                    'variations' => [
                        [
                            'id'    => is_numeric($var_id) ? intval($var_id) : $var_id,
                            'price' => $price,
                        ]
                    ]
                ];
            } else {
                $payload = ['price' => $price];
            }

            $res = self::ml_api_put('/items/' . urlencode($ml_id), $token, $payload);

            if (is_wp_error($res)) {
                $errors[] = [
                    'ml_item_id' => $ml_id,
                    'error'      => $res->get_error_message(),
                ];
            } else {
                $updated++;
            }
        }

        return new WP_REST_Response([
            'ok'      => true,
            'updated' => $updated,
            'dry_run' => $dry_run,
            'errors'  => $errors,
        ]);
    }

    // ═══════════════════════════════════════════════════════════
    //  PRICING / DISCOUNT ILLUSION – HELPERS
    // ═══════════════════════════════════════════════════════════

    /**
     * Formateador de precios sin decimales con separador de miles (formato ARS).
     */
    private static function pricing_format_number($price) {
        return number_format((float) $price, 0, ',', '.');
    }

    /**
     * Obtener las opciones de pricing con defaults.
     */
    private static function pricing_opts() {
        return self::get_options();
    }

    // ═══════════════════════════════════════════════════════════
    //  WHOLESALE / MAYORISTA
    // ═══════════════════════════════════════════════════════════

    const WHOLESALE_QUERY_VAR = 'koux_wholesale';

    /**
     * Intercepta /mayorista/ y /mayorista/{categoria}/ via parse_request
     * (mismo mecanismo que el tracking público).
     */
    public static function wholesale_redirect($wp) {
        $request_uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
        $opts = self::get_options();
        $slug = !empty($opts['wholesale_slug']) ? sanitize_title($opts['wholesale_slug']) : 'mayorista';

        // Match /mayorista/ (shop/catalog)
        if (preg_match('#^/' . preg_quote($slug, '#') . '/?$#', $request_uri)) {
            $shop_page_id = wc_get_page_id('shop');
            if ($shop_page_id > 0) {
                $wp->query_vars = [
                    'page_id' => $shop_page_id,
                    'post_type' => 'product',
                    self::WHOLESALE_QUERY_VAR => '1',
                ];
                status_header(200);
                nocache_headers();
                return;
            }
        }

        // Match /mayorista/{category_slug}/
        if (preg_match('#^/' . preg_quote($slug, '#') . '/([^/]+)/?$#', $request_uri, $matches)) {
            $category_slug = sanitize_title($matches[1]);
            $wp->query_vars = [
                'product_cat' => $category_slug,
                self::WHOLESALE_QUERY_VAR => '1',
            ];
            status_header(200);
            nocache_headers();
            return;
        }
    }

    /**
     * Registrar query var para modo mayorista.
     */
    public static function wholesale_query_vars($qvars) {
        $qvars[] = self::WHOLESALE_QUERY_VAR;
        return $qvars;
    }

    /**
     * Hook cuando se guardan las opciones del plugin: no necesita flush
     * porque wholesale_redirect usa parse_request, no rewrite rules.
     */
    public static function wholesale_on_option_update($old_value, $value) {
        // No-op: wholesale usa parse_request, no rewrite rules
    }

    // ═══════════════════════════════════════════════════════════
    //  URUGUAY MODULE — /uruguay/ (mobile-first, independent)
    // ═══════════════════════════════════════════════════════════

    public static function uruguay_redirect($wp) {
        $request_uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
        if (!preg_match('#^/uruguay/?$#', $request_uri)) {
            return;
        }

        $GLOBALS['koux_uruguay_active'] = true;

        // Virtual page — no post type, just our template
        $wp->query_vars = ['pagename' => 'koux-uruguay'];
        $wp->query_vars['post_type'] = 'page';
        status_header(200);
        nocache_headers();
    }

    public static function uruguay_template($template) {
        if (!empty($GLOBALS['koux_uruguay_active'])) {
            $tpl = plugin_dir_path(__FILE__) . 'templates/uruguay.php';
            if (file_exists($tpl)) {
                return $tpl;
            }
        }
        return $template;
    }

    // ═══════════════════════════════════════════════════════════
    //  URUGUAY ADMIN — /uruguayadmin/ (snapshot timeline + rollback)
    // ═══════════════════════════════════════════════════════════

    public static function uruguay_admin_redirect($wp) {
        $request_uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
        if (!preg_match('#^/uruguayadmin/?$#', $request_uri)) {
            return;
        }

        $GLOBALS['koux_uruguay_admin_active'] = true;

        $wp->query_vars = ['pagename' => 'koux-uruguay-admin'];
        $wp->query_vars['post_type'] = 'page';
        status_header(200);
        nocache_headers();
    }

    public static function uruguay_admin_template($template) {
        if (!empty($GLOBALS['koux_uruguay_admin_active'])) {
            $tpl = plugin_dir_path(__FILE__) . 'templates/uruguay-admin.php';
            if (file_exists($tpl)) {
                return $tpl;
            }
        }
        return $template;
    }

    // ═══════════════════════════════════════════════════════════
    //  EVENTOS MODULE — /eventos/ (mobile-first, independent)
    // ═══════════════════════════════════════════════════════════

    public static function eventos_redirect($wp) {
        $request_uri = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
        if (!preg_match('#^/eventos/?$#', $request_uri)) {
            return;
        }

        $GLOBALS['koux_eventos_active'] = true;

        // Virtual page — no post type, just our template
        $wp->query_vars = ['pagename' => 'koux-eventos'];
        $wp->query_vars['post_type'] = 'page';
        status_header(200);
        nocache_headers();
    }

    public static function eventos_template($template) {
        if (!empty($GLOBALS['koux_eventos_active'])) {
            global $wp_query;
            if ($wp_query) {
                $wp_query->is_404 = false;
            }
            status_header(200);
            $tpl = plugin_dir_path(__FILE__) . 'templates/eventos.php';
            if (file_exists($tpl)) {
                return $tpl;
            }
        }
        return $template;
    }

    /**
     * Serve PWA manifest for Uruguay module.
     */
    public static function rest_uruguay_manifest() {
        $manifest = [
            'name'             => 'Koux Uruguay',
            'short_name'       => 'Uruguay',
            'description'      => 'Gestión local de camperas — Uruguay',
            'start_url'        => home_url('/uruguay/'),
            'display'          => 'standalone',
            'background_color' => '#0f0f0f',
            'theme_color'      => '#0f0f0f',
            'icons'            => [
                [
                    'src'   => 'data:image/svg+xml,%3Csvg xmlns=\'http://www.w3.org/2000/svg\' viewBox=\'0 0 192 192\'%3E%3Crect width=\'192\' height=\'192\' rx=\'32\' fill=\'%230f0f0f\'/%3E%3Ctext x=\'96\' y=\'130\' font-size=\'100\' font-family=\'Arial\' text-anchor=\'middle\' fill=\'%2310b981\'%3EU%3C/text%3E%3C/svg%3E',
                    'sizes' => '192x192',
                    'type'  => 'image/svg+xml',
                ],
            ],
        ];
        return new WP_REST_Response($manifest, 200, ['Content-Type' => 'application/json']);
    }

    /**
     * Admin: reset Uruguay module tables.
     */
    public static function admin_uruguay_reset() {
        Koux_Uruguay::admin_reset_tables();
    }

    /**
     * Detectar si la request actual está en modo mayorista.
     */
    public static function is_wholesale_mode(): bool {
        if (class_exists('Prontera_Plugin')) {
            return Prontera_Plugin::is_wholesale_mode();
        }
        if (class_exists('Koux_Catalogo_Beta')) {
            return Koux_Catalogo_Beta::is_wholesale_mode();
        }
        $val = get_query_var(self::WHOLESALE_QUERY_VAR);
        return $val === '1' || $val === true || $val === 1;
    }

    /**
     * Aplicar descuento mayorista al precio de un producto.
     */
    public static function wholesale_product_get_price($price, $product) {
        if (!self::is_wholesale_mode()) {
            return $price;
        }
        $opts = self::get_options();
        $discount = intval($opts['wholesale_discount_percent'] ?? 20);
        if ($discount <= 0) {
            return $price;
        }
        $float_price = floatval($price);
        if ($float_price <= 0) {
            return $price;
        }
        $discounted = $float_price * (100 - $discount) / 100;
        return (string) round($discounted, 2);
    }

    /**
     * Generar HTML de precio mayorista (solo precio con descuento, sin cuotas/tarjeta).
     */
    public static function wholesale_format_price_html($price_html, $product) {
        if (!self::is_wholesale_mode()) {
            return $price_html;
        }
        if (is_admin() || !$product->is_purchasable()) {
            return $price_html;
        }

        $opts = self::get_options();
        $currency = get_woocommerce_currency_symbol();
        $label = $opts['wholesale_label'] ?? 'Precio mayorista';
        $color = $opts['wholesale_price_color'] ?? '#00d4aa';

        if ($product->get_type() === 'variable') {
            $min = (float) $product->get_variation_price('min');
            $max = (float) $product->get_variation_price('max');
            $discount = intval($opts['wholesale_discount_percent'] ?? 20);
            $min_disc = $min * (100 - $discount) / 100;
            $max_disc = $max * (100 - $discount) / 100;

            if ($min_disc === $max_disc) {
                return sprintf(
                    '<span class="woocommerce-Price-amount amount" style="display:block;">
                        <strong style="color:%s;font-weight:700;font-size:24px;">%s%s</strong>
                        <span style="font-size:14px;color:%s;">%s</span>
                    </span>',
                    esc_attr($color),
                    $currency,
                    self::pricing_format_number($min_disc),
                    esc_attr($color),
                    esc_html($label)
                );
            }
            return sprintf(
                '<span class="woocommerce-Price-amount amount" style="display:block;">
                    <strong style="color:%s;font-weight:700;font-size:24px;">%s%s – %s%s</strong>
                    <span style="font-size:14px;color:%s;">%s</span>
                </span>',
                esc_attr($color),
                $currency,
                self::pricing_format_number($min_disc),
                $currency,
                self::pricing_format_number($max_disc),
                esc_attr($color),
                esc_html($label)
            );
        }

        $precio = (float) $product->get_price();
        return sprintf(
            '<span class="woocommerce-Price-amount amount" style="display:block;">
                <strong style="color:%s;font-weight:700;font-size:24px;">%s%s</strong>
                <span style="font-size:14px;color:%s;">%s</span>
            </span>',
            esc_attr($color),
            $currency,
            self::pricing_format_number($precio),
            esc_attr($color),
            esc_html($label)
        );
    }

    /**
     * Modificar datos de variación vía JS en modo mayorista.
     */
    public static function wholesale_available_variation($variation_data, $product, $variation) {
        if (!self::is_wholesale_mode()) {
            return $variation_data;
        }
        $opts = self::get_options();
        $discount = intval($opts['wholesale_discount_percent'] ?? 20);

        if (isset($variation_data['display_price'])) {
            $variation_data['display_price'] = round(
                floatval($variation_data['display_price']) * (100 - $discount) / 100,
                2
            );
        }
        if (isset($variation_data['display_regular_price'])) {
            $variation_data['display_regular_price'] = round(
                floatval($variation_data['display_regular_price']) * (100 - $discount) / 100,
                2
            );
        }
        return $variation_data;
    }

    /**
     * Reescribir links de categorías dentro del modo mayorista.
     */
    public static function wholesale_term_link($url, $term, $taxonomy) {
        if (!self::is_wholesale_mode()) {
            return $url;
        }
        if ($taxonomy !== 'product_cat') {
            return $url;
        }

        $opts = self::get_options();
        $slug = !empty($opts['wholesale_slug']) ? sanitize_title($opts['wholesale_slug']) : 'mayorista';
        $term_slug = is_object($term) ? $term->slug : (is_string($term) ? $term : '');

        return home_url('/' . $slug . '/' . $term_slug . '/');
    }

    /**
     * Modificar defaults del breadcrumb para modo mayorista.
     */
    public static function wholesale_breadcrumb_defaults($defaults) {
        if (!self::is_wholesale_mode()) {
            return $defaults;
        }
        $opts = self::get_options();
        $defaults['home'] = 'Mayorista';
        return $defaults;
    }

    /**
     * Modificar breadcrumbs en modo mayorista.
     */
    public static function wholesale_breadcrumb($crumbs, $breadcrumb) {
        if (!self::is_wholesale_mode()) {
            return $crumbs;
        }
        // Replace first (home) crumb with link to mayorista
        $opts = self::get_options();
        $slug = !empty($opts['wholesale_slug']) ? sanitize_title($opts['wholesale_slug']) : 'mayorista';
        if (!empty($crumbs)) {
            $crumbs[0][0] = 'Mayorista';
            $crumbs[0][1] = home_url('/' . $slug . '/');
        }
        return $crumbs;
    }

    /**
     * Inyectar estilos CSS para el modo mayorista.
     */
    public static function wholesale_enqueue_styles() {
        if (!self::is_wholesale_mode()) {
            return;
        }
        $opts = self::get_options();
        $color = esc_attr($opts['wholesale_price_color'] ?? '#00d4aa');

        $css = "
            .woocommerce-Price-amount.amount strong {
                color: {$color} !important;
            }
            .koux-wholesale-badge {
                display: inline-block;
                background: {$color};
                color: #000;
                padding: 2px 10px;
                border-radius: 4px;
                font-size: 12px;
                font-weight: 700;
                text-transform: uppercase;
                margin-bottom: 8px;
            }
        ";
        wp_add_inline_style('woocommerce-general', $css);
    }

    /**
     * Reescribir URLs del menú de navegación en modo mayorista.
     * Si hay ítems configurados en wholesale_menu_items, los usa.
     * Si no, reescribe /categoria-producto/{slug} → /mayorista/{slug}
     */
    public static function wholesale_nav_menu_objects($items, $args) {
        if (!self::is_wholesale_mode()) {
            return $items;
        }
        $opts = self::get_options();
        $slug = !empty($opts['wholesale_slug']) ? sanitize_title($opts['wholesale_slug']) : 'mayorista';
        $menu_config = trim($opts['wholesale_menu_items'] ?? '');

        // If custom menu items are configured, replace all items
        if (!empty($menu_config)) {
            $lines = explode("\n", $menu_config);
            $new_items = [];
            $i = 0;
            foreach ($lines as $line) {
                $line = trim($line);
                if (empty($line)) continue;
                $parts = explode('|', $line, 2);
                if (count($parts) < 2) continue;
                $label = trim($parts[0]);
                $url = trim($parts[1]);
                if (empty($label) || empty($url)) continue;

                // Convert relative URLs to absolute
                if (strpos($url, 'http') !== 0 && strpos($url, '//') !== 0) {
                    $url = home_url($url);
                }

                // Find matching original item by position, or create new stdClass item
                if (isset($items[$i])) {
                    $items[$i]->title = $label;
                    $items[$i]->url = $url;
                }
                $i++;
            }
            return $items;
        }

        // Default: rewrite /categoria-producto/{slug} → /mayorista/{slug}
        $home_url = home_url('/');
        $cat_base = '/' . sanitize_title(get_option('woocommerce_permalinks', [])['category_base'] ?? 'categoria-producto') . '/';

        foreach ($items as $item) {
            if (empty($item->url)) continue;
            $url = $item->url;

            if (preg_match('#^' . preg_quote($home_url, '#') . preg_quote(trim($cat_base, '/'), '#') . '/([^/]+)/?$#', $url, $m)) {
                $item->url = home_url('/' . $slug . '/' . $m[1] . '/');
            }
        }
        return $items;
    }

    // ═══════════════════════════════════════════════════════════
    //  PARTE 1: LÓGICA DE CARRITO Y CHECKOUT
    // ═══════════════════════════════════════════════════════════

    /**
     * 1. Inflar el precio base en el carrito según el factor configurado.
     */
    public static function pricing_inflate_cart_prices($cart) {
        if (is_admin() && !defined('DOING_AJAX')) return;

        $opts = self::pricing_opts();
        $factor = floatval($opts['pricing_inflation_factor'] ?? 1.42857);
        if ($factor <= 0) $factor = 1.42857;

        foreach ($cart->get_cart() as $cart_item) {
            $precio_real = $cart_item['data']->get_price();
            $cart_item['data']->set_price($precio_real * $factor);
        }
    }

    /**
     * 2. Aplicar el descuento simulado en los demás medios de pago (Efectivo/Transferencia).
     */
    public static function pricing_apply_cash_discount($cart) {
        if (is_admin() && !defined('DOING_AJAX')) return;

        $opts = self::pricing_opts();
        $metodo_pago_elegido = WC()->session->get('chosen_payment_method');
        $metodos_mp = array_map('trim', explode(',', $opts['pricing_mp_methods'] ?? ''));
        $descuento = intval($opts['pricing_cash_discount'] ?? 30);

        if (!empty($metodo_pago_elegido) && !in_array($metodo_pago_elegido, $metodos_mp)) {
            $subtotal_carrito = $cart->get_cart_contents_total();
            $monto_descuento = $subtotal_carrito * ($descuento / 100);
            $cart->add_fee('Descuento en efectivo', -$monto_descuento, true, '');
        }
    }

    /**
     * 3. Refrescar totales en checkout al cambiar de método de pago.
     */
    public static function pricing_checkout_refresh_script() {
        if (!is_checkout() || is_wc_endpoint_url()) return;
        ?>
        <script type="text/javascript">
            jQuery(function($) {
                $(document.body).on('change', 'input[name="payment_method"]', function() {
                    $('body').trigger('update_checkout');
                });
            });
        </script>
        <?php
    }

    // ═══════════════════════════════════════════════════════════
    //  PARTE 2: DISEÑO FRONTEND DE PRECIOS
    // ═══════════════════════════════════════════════════════════

    /**
     * 4. Cambiar el HTML del precio en la tienda y páginas de producto.
     */
    public static function pricing_format_price_html($price_html, $product) {
        // En modo mayorista no mostramos el formato de cuotas
        if (self::is_wholesale_mode()) return $price_html;
        if (is_admin() || !$product->is_purchasable()) return $price_html;

        $opts = self::pricing_opts();
        $factor = floatval($opts['pricing_inflation_factor'] ?? 1.42857);
        if ($factor <= 0) $factor = 1.42857;
        $installments = max(1, intval($opts['pricing_installments'] ?? 6));
        $cash_label = $opts['pricing_cash_label'] ?? 'en efectivo';
        $installment_prefix = $opts['pricing_installment_prefix'] ?? 'pagos de';
        $total_prefix = $opts['pricing_total_prefix'] ?? '(';
        $total_suffix = $opts['pricing_total_suffix'] ?? ')';

        // El precio configurado en WooCommerce se considera precio EFECTIVO
        $precio_efectivo = (float) $product->get_price();
        $precio_mp = $precio_efectivo * $factor;
        $valor_cuota = $precio_mp / $installments;
        $currency = get_woocommerce_currency_symbol();

        return sprintf(
            '<span class="woocommerce-Price-amount amount" style="display: block;">
                <span class="full-price-row" style="display: block; margin-bottom: 4px;">
                    <strong style="color: %s !important; font-weight: 700 !important; font-size: 24px;">%s%s</strong>
                    <span class="koux-cash-label" style="font-size: 16px; font-weight: 400; color: %s;">%s</span>
                </span>
                <span class="installment-info-row" style="display: block; font-size: 16px;">
                    <strong style="color: %s !important; font-weight: 700 !important;">%d %s %s%s</strong>
                    <i class="koux-installment-total" style="font-style: italic; font-weight: 400; color: %s;">%s%s%s%s</i>
                </span>
            </span>',
            esc_attr($opts['pricing_cash_color'] ?? '#a8f0c6'),
            $currency,
            self::pricing_format_number($precio_efectivo),
            esc_attr($opts['pricing_text_color'] ?? '#ffffff'),
            esc_html($cash_label),
            esc_attr($opts['pricing_installment_color'] ?? '#FFD700'),
            $installments,
            esc_html($installment_prefix),
            $currency,
            self::pricing_format_number($valor_cuota),
            esc_attr($opts['pricing_text_color'] ?? '#ffffff'),
            esc_html($total_prefix),
            $currency,
            self::pricing_format_number($precio_mp),
            esc_html($total_suffix)
        );
    }

    /**
     * 5. Inyectar los estilos CSS para precios.
     */
    public static function pricing_enqueue_styles() {
        $opts = self::pricing_opts();
        $cash_color = esc_attr($opts['pricing_cash_color'] ?? '#a8f0c6');
        $installment_color = esc_attr($opts['pricing_installment_color'] ?? '#FFD700');
        $text_color = esc_attr($opts['pricing_text_color'] ?? '#ffffff');

        echo "<style id='koux-pricing-custom-hover-css'>
            .woocommerce-Price-amount.amount {
                display: block !important;
            }
            .full-price-row strong {
                color: {$cash_color} !important;
            }
            .installment-info-row strong {
                color: {$installment_color} !important;
            }
            .full-price-row span,
            .installment-info-row i {
                color: {$text_color} !important;
            }
            .product_item:hover .full-price-row span,
            .product_item:hover .installment-info-row i,
            .product_item--inner:hover .full-price-row span,
            .product_item--inner:hover .installment-info-row i,
            .product-inner:hover .full-price-row span,
            .product-inner:hover .installment-info-row i,
            .product:hover .full-price-row span,
            .product:hover .installment-info-row i,
            li.product:hover .full-price-row span,
            li.product:hover .installment-info-row i,
            .product_item:hover .koux-cash-label,
            .product_item:hover .koux-installment-total,
            .product_item--inner:hover .koux-cash-label,
            .product_item--inner:hover .koux-installment-total {
                color: #000000 !important;
            }
            @media (max-width: 768px) {
                .full-price-row strong { font-size: 20px !important; }
                .full-price-row span { font-size: 14px !important; }
                .installment-info-row,
                .installment-info-row strong,
                .installment-info-row i { font-size: 14px !important; }
            }
        </style>";
    }

    /**
     * 6. Actualizar precios dinámicamente vía JS (Productos variables).
     */
    public static function pricing_variation_script() {
        // En modo mayorista no inyectamos el script de cuotas/inflado
        if (self::is_wholesale_mode()) return;
        if (!is_product()) return;

        $opts = self::pricing_opts();
        $factor = floatval($opts['pricing_inflation_factor'] ?? 1.42857);
        if ($factor <= 0) $factor = 1.42857;
        $installments = max(1, intval($opts['pricing_installments'] ?? 6));
        $cash_label = esc_js($opts['pricing_cash_label'] ?? 'en efectivo');
        $installment_prefix = esc_js($opts['pricing_installment_prefix'] ?? 'pagos de');
        $total_prefix = esc_js($opts['pricing_total_prefix'] ?? '(');
        $total_suffix = esc_js($opts['pricing_total_suffix'] ?? ')');
        $cash_color = esc_js($opts['pricing_cash_color'] ?? '#a8f0c6');
        $installment_color = esc_js($opts['pricing_installment_color'] ?? '#FFD700');
        $text_color = esc_js($opts['pricing_text_color'] ?? '#ffffff');
        $currency = get_woocommerce_currency_symbol();

        ?>
        <script>
        jQuery(document).ready(function($) {
            $(document).on('found_variation', function(event, variation) {
                var precioEfectivo = variation.display_price;
                var precioMP = precioEfectivo * <?php echo $factor; ?>;
                var cuota = precioMP / <?php echo $installments; ?>;
                var currency = '<?php echo $currency; ?>';

                var formatNumber = function(num) {
                    return Math.round(num).toLocaleString('es-ES');
                };

                var htmlString =
                    '<span class="full-price-row" style="display: block; margin-bottom: 4px;">' +
                        '<strong style="color: <?php echo $cash_color; ?> !important; font-weight: 700 !important; font-size: 24px;">' +
                            currency + formatNumber(precioEfectivo) +
                        '</strong> ' +
                        '<span class="koux-cash-label" style="font-size: 16px; font-weight: 400; color: <?php echo $text_color; ?>;"><?php echo $cash_label; ?></span>' +
                    '</span>' +
                    '<span class="installment-info-row" style="display: block; font-size: 16px;">' +
                        '<strong style="color: <?php echo $installment_color; ?> !important; font-weight: 700 !important;">' +
                            '<?php echo $installments; ?> <?php echo $installment_prefix; ?> ' + currency + formatNumber(cuota) +
                        '</strong> ' +
                        '<i class="koux-installment-total" style="font-style: italic; font-weight: 400; color: <?php echo $text_color; ?>;">' +
                            '<?php echo $total_prefix; ?>' + currency + formatNumber(precioMP) + '<?php echo $total_suffix; ?>' +
                        '</i>' +
                    '</span>';

                $('.woocommerce-Price-amount.amount').html(htmlString);
            });
        });
        </script>
        <?php
    }

    // ═══════════════════════════════════════════════════════════
    //  ADMIN – PRICING TAB
    // ═══════════════════════════════════════════════════════════

    /**
     * Pestaña de Lógica Financiera de Precios (Koux Flexible).
     */
    private static function render_pricing_logic_tab($opts) {
        $enabled      = !empty($opts['pricing_enabled']);
        $enable_cart  = !empty($opts['pricing_enable_cart']);
        $enable_front = !empty($opts['pricing_enable_frontend']);
        $factor       = $opts['pricing_inflation_factor'] ?? '1.42857';
        $discount     = intval($opts['pricing_cash_discount'] ?? 30);
        $installments = intval($opts['pricing_installments'] ?? 6);
        $mp_methods   = $opts['pricing_mp_methods'] ?? '';
        ?>
        <div style="margin-top: 16px;">
            <h2>💰 Precios & Lógica Financiera</h2>
            <p>Configuración de la ilusión de descuento: inflado de precios en carrito para Mercado Pago + descuento simulado para otros medios de pago.</p>

            <form method="post" action="options.php">
                <?php settings_fields(self::OPT_GROUP); ?>

                <h3>⚙️ Estado General</h3>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="pricing_enabled">Activar lógica de precios</label></th>
                        <td>
                            <label>
                                <input name="<?php echo esc_attr(self::OPT_KEY); ?>[pricing_enabled]" type="checkbox" value="1" <?php checked($enabled); ?> />
                                Habilitar todas las funciones de precios (inflado y descuento en carrito)
                            </label>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="pricing_enable_cart">Lógica de carrito</label></th>
                        <td>
                            <label>
                                <input name="<?php echo esc_attr(self::OPT_KEY); ?>[pricing_enable_cart]" type="checkbox" value="1" <?php checked($enable_cart); ?> />
                                Inflar precios en carrito y aplicar descuento simulado
                            </label>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="pricing_enable_frontend">Formato visual en tienda</label></th>
                        <td>
                            <label>
                                <input name="<?php echo esc_attr(self::OPT_KEY); ?>[pricing_enable_frontend]" type="checkbox" value="1" <?php checked($enable_front); ?> />
                                Activar formato visual de precio en efectivo + cuotas
                            </label>
                        </td>
                    </tr>
                </table>

                <h3>🛒 Lógica de Carrito</h3>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="pricing_inflation_factor">Factor de inflación</label></th>
                        <td>
                            <input name="<?php echo esc_attr(self::OPT_KEY); ?>[pricing_inflation_factor]" id="pricing_inflation_factor"
                                   type="text" value="<?php echo esc_attr($factor); ?>" class="small-text" />
                            <p class="description">Ej: 1.42857 = 42.857% de incremento. Usar punto como separador decimal. El precio en WooCommerce se multiplica por este valor en el carrito.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="pricing_cash_discount">Descuento por efectivo (%)</label></th>
                        <td>
                            <input name="<?php echo esc_attr(self::OPT_KEY); ?>[pricing_cash_discount]" id="pricing_cash_discount"
                                   type="number" min="0" max="100" step="1"
                                   value="<?php echo esc_attr($discount); ?>" class="small-text" />
                            <p class="description">Porcentaje de descuento que se aplica al subtotal del carrito cuando NO se paga con Mercado Pago.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="pricing_installments">Cantidad de cuotas</label></th>
                        <td>
                            <input name="<?php echo esc_attr(self::OPT_KEY); ?>[pricing_installments]" id="pricing_installments"
                                   type="number" min="1" max="24" step="1"
                                   value="<?php echo esc_attr($installments); ?>" class="small-text" />
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="pricing_mp_methods">Métodos de Mercado Pago</label></th>
                        <td>
                            <input name="<?php echo esc_attr(self::OPT_KEY); ?>[pricing_mp_methods]" id="pricing_mp_methods"
                                   type="text" value="<?php echo esc_attr($mp_methods); ?>" class="regular-text" />
                            <p class="description">IDs de métodos de pago separados por coma. Estos métodos NO recibirán el descuento simulado.</p>
                        </td>
                    </tr>
                </table>

                <?php submit_button('Guardar Lógica de Precios'); ?>
            </form>
        </div>
        <?php
    }

    /**
     * Pestaña de Estilos Visuales de Precios (Prontera SPA).
     */
    private static function render_pricing_visual_tab($spa_opts) {
        $comb = self::get_combined_options();
        $cash_label   = $spa_opts['pricing_cash_label'] ?? 'en efectivo';
        $inst_prefix  = $spa_opts['pricing_installment_prefix'] ?? 'pagos de';
        $total_prefix = $spa_opts['pricing_total_prefix'] ?? '(';
        $total_suffix = $spa_opts['pricing_total_suffix'] ?? ')';
        $cash_color   = $spa_opts['pricing_cash_color'] ?? '#a8f0c6';
        $inst_color   = $spa_opts['pricing_installment_color'] ?? '#FFD700';
        $text_color   = $spa_opts['pricing_text_color'] ?? '#ffffff';
        $factor       = floatval($comb['pricing_inflation_factor'] ?? 1.42857);
        $installments = intval($comb['pricing_installments'] ?? 6);
        $currency     = get_woocommerce_currency_symbol();
        
        $precio_ejemplo = 10000;
        $precio_mp_ejemplo = $precio_ejemplo * $factor;
        $cuota_ejemplo = $precio_mp_ejemplo / max(1, $installments);
        ?>
        <div class="koux-split-container">
            <!-- Columna Izquierda: Formulario de Controles -->
            <div class="koux-controls-column">
                <div class="card">
                    <h2>🎨 Precios & Estilos Visuales</h2>
                    <p style="color:#94a3b8;font-size:13px;margin-bottom:20px;">
                        Personalización estética de etiquetas, cuotas y colores de precios en la tienda y catálogo SPA.
                    </p>

                    <form method="post" action="options.php">
                        <?php settings_fields(self::SPA_OPT_GROUP); ?>

                        <h3>🎨 Formato y Colores en Tienda</h3>
                        <table class="form-table" role="presentation">
                            <tr>
                                <th scope="row"><label for="pricing_cash_label">Texto "en efectivo"</label></th>
                                <td>
                                    <input name="<?php echo esc_attr(self::SPA_OPT_KEY); ?>[pricing_cash_label]" id="pricing_cash_label"
                                           type="text" value="<?php echo esc_attr($cash_label); ?>" 
                                           oninput="document.getElementById('live-cash-label').innerText = ' ' + this.value;" />
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="pricing_installment_prefix">Texto antes de cuota</label></th>
                                <td>
                                    <input name="<?php echo esc_attr(self::SPA_OPT_KEY); ?>[pricing_installment_prefix]" id="pricing_installment_prefix"
                                           type="text" value="<?php echo esc_attr($inst_prefix); ?>" 
                                           oninput="document.getElementById('live-inst-prefix').innerText = ' ' + this.value + ' ';" />
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="pricing_total_prefix">Prefijo del total</label></th>
                                <td>
                                    <input name="<?php echo esc_attr(self::SPA_OPT_KEY); ?>[pricing_total_prefix]" id="pricing_total_prefix"
                                           type="text" value="<?php echo esc_attr($total_prefix); ?>" 
                                           oninput="document.getElementById('live-total-prefix').innerText = this.value;" />
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="pricing_total_suffix">Sufijo del total</label></th>
                                <td>
                                    <input name="<?php echo esc_attr(self::SPA_OPT_KEY); ?>[pricing_total_suffix]" id="pricing_total_suffix"
                                           type="text" value="<?php echo esc_attr($total_suffix); ?>" 
                                           oninput="document.getElementById('live-total-suffix').innerText = this.value;" />
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="pricing_cash_color">Color del precio en efectivo</label></th>
                                <td>
                                    <input name="<?php echo esc_attr(self::SPA_OPT_KEY); ?>[pricing_cash_color]" id="pricing_cash_color"
                                           type="color" value="<?php echo esc_attr($cash_color); ?>" 
                                           oninput="document.getElementById('live-cash-price').style.color = this.value;" />
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="pricing_installment_color">Color de las cuotas</label></th>
                                <td>
                                    <input name="<?php echo esc_attr(self::SPA_OPT_KEY); ?>[pricing_installment_color]" id="pricing_installment_color"
                                           type="color" value="<?php echo esc_attr($inst_color); ?>" 
                                           oninput="document.getElementById('live-inst-price').style.color = this.value;" />
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="pricing_text_color">Color texto complementario</label></th>
                                <td>
                                    <input name="<?php echo esc_attr(self::SPA_OPT_KEY); ?>[pricing_text_color]" id="pricing_text_color"
                                           type="color" value="<?php echo esc_attr($text_color); ?>" 
                                           oninput="document.querySelectorAll('.live-text-color').forEach(el => el.style.color = this.value);" />
                                </td>
                            </tr>
                        </table>

                        <?php submit_button('Guardar Estilos de Precios'); ?>
                    </form>
                </div>
            </div>

            <!-- Columna Derecha: Previsualización en Vivo de Etiqueta de Precio -->
            <div class="koux-preview-column">
                <div class="koux-preview-card">
                    <div class="koux-preview-badge">
                        <span>👁️ Previsualización de Precios en Tienda</span>
                    </div>
                    <p style="font-size:12px;color:#94a3b8;margin-bottom:16px;">
                        Así se formateará el bloque de precios en tus productos individuales y catálogo:
                    </p>

                    <div class="koux-preview-canvas" style="background:#0a0b14;padding:24px;border-radius:14px;border:1px solid rgba(255,255,255,0.08);align-items:flex-start;">
                        <div style="background:#121424;padding:20px;border-radius:12px;width:100%;box-sizing:border-box;border:1px solid rgba(255,255,255,0.05);">
                            <!-- Cash Price Row -->
                            <span style="display:block;margin-bottom:6px;">
                                <strong id="live-cash-price" style="color:<?php echo esc_attr($cash_color); ?>;font-weight:700;font-size:24px;">
                                    <?php echo $currency . self::pricing_format_number($precio_ejemplo); ?>
                                </strong>
                                <span class="live-text-color" id="live-cash-label" style="font-size:16px;font-weight:400;color:<?php echo esc_attr($text_color); ?>;">
                                    <?php echo ' ' . esc_html($cash_label); ?>
                                </span>
                            </span>

                            <!-- Installment Price Row -->
                            <span style="display:block;font-size:16px;">
                                <strong id="live-inst-price" style="color:<?php echo esc_attr($inst_color); ?>;font-weight:700;">
                                    <?php echo esc_html($installments); ?><span id="live-inst-prefix"><?php echo ' ' . esc_html($inst_prefix) . ' '; ?></span><?php echo $currency . self::pricing_format_number($cuota_ejemplo); ?>
                                </strong>
                                <i class="live-text-color" style="font-style:italic;font-weight:400;color:<?php echo esc_attr($text_color); ?>;">
                                    <span id="live-total-prefix"><?php echo esc_html($total_prefix); ?></span><?php echo $currency . self::pricing_format_number($precio_mp_ejemplo); ?><span id="live-total-suffix"><?php echo esc_html($total_suffix); ?></span>
                                </i>
                            </span>
                            
                            <p style="color:#64748b;font-size:12px;margin-top:12px;margin-bottom:0;">
                                💡 Calculado dinámicamente para un producto base de <?php echo $currency . self::pricing_format_number($precio_ejemplo); ?>.
                            </p>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <?php
    }

    /**
     * Pestaña de configuración del catálogo mayorista.
     */
    private static function render_wholesale_tab($opts) {
        ?>
        <div style="margin-top: 16px; background:#fff; border:1px solid #c3c4c7; border-left:4px solid #00d4aa; padding:20px; border-radius:4px; box-shadow:0 1px 3px rgba(0,0,0,0.05);">
            <h2 style="margin-top:0; color:#1e293b; display:flex; align-items:center; gap:8px;">
                <span>🏬</span> Portal Mayorista B2B (Centralizado en Prontera SPA)
            </h2>
            <p style="font-size:14px; color:#475569; line-height:1.6; max-width:700px;">
                El setup, personalización visual, reglas de descuentos, rutas amigables y toda la lógica del catálogo mayorista se encuentran ahora centralizados de forma nativa en <strong>Prontera SPA</strong>.
            </p>
            <div style="margin-top:20px;">
                <a href="<?php echo admin_url('admin.php?page=prontera-spa-wholesale'); ?>" class="button button-primary button-hero" style="background:#00d4aa; border-color:#00b894; color:#0a0a0a; font-weight:800; text-shadow:none;">
                    ⚙️ Abrir Configuración Mayorista en Prontera SPA ↗
                </a>
            </div>
        </div>
        <?php
    }

    // ═══════════════════════════════════════════════════════════
    //  ADMIN – WOOCOMMERCE SNIPPETS TAB
    // ═══════════════════════════════════════════════════════════

    private static function render_snippets_tab($opts) {
        $replace_tabs          = !empty($opts['woocommerce_snippets_replace_tabs']);
        $hide_sale_flash       = !empty($opts['woocommerce_snippets_hide_sale_flash']);
        $hide_reset_variations = !empty($opts['woocommerce_snippets_hide_reset_variations']);
        ?>
        <div style="margin-top: 16px;">
            <h2>🧩 Fragmentos WooCommerce</h2>
            <p>Estos fragmentos de código estaban siendo gestionados por un plugin de snippets externo. Activá/desactivá cada uno según necesites.</p>

            <form method="post" action="options.php">
                <?php settings_fields(self::OPT_GROUP); ?>

                <table class="form-table" role="presentation">

                    {{-- Snippet 1: Reemplazar tabs por descripción larga --}}
                    <tr>
                        <th scope="row">
                            <label for="woocommerce_snippets_replace_tabs">
                                Reemplazar tabs de producto por descripción larga
                            </label>
                        </th>
                        <td>
                            <label>
                                <input type="hidden" name="<?php echo esc_attr(self::OPT_KEY); ?>[woocommerce_snippets_replace_tabs]" value="0" />
                                <input name="<?php echo esc_attr(self::OPT_KEY); ?>[woocommerce_snippets_replace_tabs]"
                                       type="checkbox" value="1" <?php checked($replace_tabs); ?> />
                                Reemplazar los tabs nativos de WooCommerce (descripción, información adicional, reseñas)
                                por el contenido completo del producto (<code>the_content()</code>).
                            </label>
                            <p class="description">Código equivalentes:</p>
                            <pre style="background:#f0f0f1;padding:10px;border-radius:4px;font-size:12px;overflow-x:auto;"><code><?php echo esc_html(
"remove_action( 'woocommerce_after_single_product_summary', 'woocommerce_output_product_data_tabs', 10 );
add_action( 'woocommerce_after_single_product_summary', 'snippet_output_long_description', 10 );"
); ?></code></pre>
                        </td>
                    </tr>

                    {{-- Snippet 2: Ocultar sale flash --}}
                    <tr>
                        <th scope="row">
                            <label for="woocommerce_snippets_hide_sale_flash">
                                Ocultar etiqueta de oferta (Sale Flash)
                            </label>
                        </th>
                        <td>
                            <label>
                                <input type="hidden" name="<?php echo esc_attr(self::OPT_KEY); ?>[woocommerce_snippets_hide_sale_flash]" value="0" />
                                <input name="<?php echo esc_attr(self::OPT_KEY); ?>[woocommerce_snippets_hide_sale_flash]"
                                       type="checkbox" value="1" <?php checked($hide_sale_flash); ?> />
                                Ocultar el badge/sello "¡Oferta!" que aparece en los productos con precio rebajado.
                            </label>
                            <p class="description">Código equivalentes:</p>
                            <pre style="background:#f0f0f1;padding:10px;border-radius:4px;font-size:12px;overflow-x:auto;"><code><?php echo esc_html(
"add_filter( 'woocommerce_sale_flash', '__return_false' );"
); ?></code></pre>
                        </td>
                    </tr>

                    {{-- Snippet 3: Ocultar link "Limpiar" de variaciones --}}
                    <tr>
                        <th scope="row">
                            <label for="woocommerce_snippets_hide_reset_variations">
                                Ocultar link "Limpiar" de variaciones
                            </label>
                        </th>
                        <td>
                            <label>
                                <input type="hidden" name="<?php echo esc_attr(self::OPT_KEY); ?>[woocommerce_snippets_hide_reset_variations]" value="0" />
                                <input name="<?php echo esc_attr(self::OPT_KEY); ?>[woocommerce_snippets_hide_reset_variations]"
                                       type="checkbox" value="1" <?php checked($hide_reset_variations); ?> />
                                Ocultar el link "Limpiar" que permite reiniciar las variaciones seleccionadas en los productos variables.
                            </label>
                            <p class="description">Código equivalentes:</p>
                            <pre style="background:#f0f0f1;padding:10px;border-radius:4px;font-size:12px;overflow-x:auto;"><code><?php echo esc_html(
"add_filter( 'woocommerce_reset_variations_link', '__return_empty_string', 9999 );"
); ?></code></pre>
                        </td>
                    </tr>

                </table>

                <?php submit_button('Guardar configuración de Fragmentos'); ?>
            </form>

            <hr />
            <h3>💡 Notas</h3>
            <ul style="list-style: disc; padding-left: 20px;">
                <li>Todos estos fragmentos están <strong>activados por defecto</strong> para mantener el comportamiento actual de la web.</li>
                <li>Desactivá los mismos fragmentos en tu plugin de snippets antes o después de activarlos aquí para evitar duplicación.</li>
                <li>Los cambios se aplican inmediatamente después de guardar.</li>
            </ul>
        </div>
        <?php
    }

    /**
     * Callback para el snippet de descripción larga.
     * Reemplaza los tabs nativos de WooCommerce por el contenido completo del producto.
     */
    public static function snippet_output_long_description() {
        ?>
        <div class="woocommerce-tabs">
            <?php the_content(); ?>
        </div>
        <?php
    }

    // ═══════════════════════════════════════════════════════════
    //  SIZE CHART – ADMIN TAB
    // ═══════════════════════════════════════════════════════════

    /**
     * Render the admin tab for configuring size chart images per category.
     */
    private static function render_size_chart_tab($opts) {
        $size_chart_urls = $opts['size_chart_urls'] ?? [];
        $btn_text  = $opts['size_chart_button_text'] ?? '📐 Tabla de Talles';
        $btn_color = $opts['size_chart_button_text_color'] ?? '#000000';
        $btn_bg    = $opts['size_chart_button_bg_color'] ?? '#eeee22';
        $categories = get_terms([
            'taxonomy'   => 'product_cat',
            'hide_empty' => false,
            'orderby'    => 'name',
            'order'      => 'ASC',
        ]);
        ?>
        <div class="koux-split-container">
            <!-- Columna Izquierda: Formulario de Configuración -->
            <div class="koux-controls-column">
                <div class="card">
                    <h2>📐 Tabla de Talles — Configuración</h2>
                    <p style="color:#94a3b8;font-size:13px;margin-bottom:20px;">
                       Asigná una imagen de guía de talles a cada categoría de producto. 
                       Si una categoría tiene una URL configurada, se mostrará el botón en la ficha individual de producto.
                    </p>

                    <form method="post" action="options.php">
                        <?php settings_fields(self::SPA_OPT_GROUP); ?>

                        <h3>🎨 Personalización del Botón</h3>
                        <table class="form-table" role="presentation">
                            <tr>
                                <th scope="row"><label for="size_chart_button_text">Texto del botón</label></th>
                                <td>
                                    <input type="text"
                                        name="<?php echo esc_attr(self::SPA_OPT_KEY); ?>[size_chart_button_text]"
                                        id="size_chart_button_text"
                                        value="<?php echo esc_attr($btn_text); ?>"
                                        oninput="document.getElementById('size-chart-live-btn').innerText = this.value || '📐 Tabla de Talles';" />
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="size_chart_button_text_color">Color del texto</label></th>
                                <td>
                                    <input type="color"
                                        name="<?php echo esc_attr(self::SPA_OPT_KEY); ?>[size_chart_button_text_color]"
                                        id="size_chart_button_text_color"
                                        value="<?php echo esc_attr($btn_color); ?>"
                                        oninput="document.getElementById('size-chart-live-btn').style.color = this.value;" />
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="size_chart_button_bg_color">Color de fondo</label></th>
                                <td>
                                    <input type="color"
                                        name="<?php echo esc_attr(self::SPA_OPT_KEY); ?>[size_chart_button_bg_color]"
                                        id="size_chart_button_bg_color"
                                        value="<?php echo esc_attr($btn_bg); ?>"
                                        oninput="document.getElementById('size-chart-live-btn').style.backgroundColor = this.value;" />
                                </td>
                            </tr>
                        </table>

                        <h3 style="margin-top:30px;">📂 Tabla de Talles por Categoría</h3>
                        <?php if (is_wp_error($categories) || empty($categories)): ?>
                            <div class="notice notice-warning">
                                <p>No se encontraron categorías de producto. Asegurate de que WooCommerce esté activo.</p>
                            </div>
                        <?php else: ?>
                            <table class="widefat striped" style="border-radius:10px;overflow:hidden;margin-bottom:20px;">
                                <thead>
                                    <tr>
                                        <th style="width:35%;">Categoría</th>
                                        <th>Tabla de Talles Asignada</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($categories as $cat):
                                        $cat_id = $cat->term_id;
                                        $current_url = $size_chart_urls[$cat_id] ?? '';
                                        $preset_val = 'custom';
                                        if ($current_url === 'none') {
                                            $preset_val = 'none';
                                        } elseif ($current_url === 'html_masculino' || strpos($current_url, 'Masculina') !== false) {
                                            $preset_val = 'html_masculino';
                                        } elseif ($current_url === 'html_ramona' || strpos($current_url, 'Ramona') !== false) {
                                            $preset_val = 'html_ramona';
                                        } elseif (empty($current_url)) {
                                            $cat_name_lower = strtolower($cat->name);
                                            if (strpos($cat_name_lower, 'hombre') !== false || strpos($cat_name_lower, 'masculin') !== false) {
                                                $preset_val = 'html_masculino';
                                                $current_url = 'html_masculino';
                                            } elseif (strpos($cat_name_lower, 'ramona') !== false || strpos($cat_name_lower, 'femenin') !== false || strpos($cat_name_lower, 'mujer') !== false) {
                                                $preset_val = 'html_ramona';
                                                $current_url = 'html_ramona';
                                            } else {
                                                $preset_val = 'none';
                                                $current_url = 'none';
                                            }
                                        }
                                    ?>
                                    <tr>
                                        <td>
                                            <strong><?php echo esc_html($cat->name); ?></strong>
                                            <br><small style="color:#64748b;">ID: <?php echo intval($cat_id); ?> | <?php echo intval($cat->count); ?> prods</small>
                                        </td>
                                        <td>
                                            <select style="margin-bottom:6px;width:100%;max-width:340px;background:#1e2238;color:#fff;border:1px solid rgba(255,255,255,0.12);border-radius:6px;padding:6px 10px;" onchange="
                                                var input = document.getElementById('sc_input_<?php echo intval($cat_id); ?>');
                                                if (this.value !== 'custom') { input.value = this.value; }
                                            ">
                                                <option value="html_masculino" <?php selected($preset_val, 'html_masculino'); ?>>👔 Masculino (Tabla HTML Elegante)</option>
                                                <option value="html_ramona" <?php selected($preset_val, 'html_ramona'); ?>>👗 Femenino — Modelo Ramona (Tabla HTML Elegante)</option>
                                                <option value="custom" <?php selected($preset_val, 'custom'); ?>>🖼️ URL de Imagen / HTML Personalizado</option>
                                                <option value="none" <?php selected($preset_val, 'none'); ?>>🚫 Ninguna (Sin Tabla de Talles)</option>
                                            </select>
                                            <br>
                                            <input type="text"
                                                id="sc_input_<?php echo intval($cat_id); ?>"
                                                name="<?php echo esc_attr(self::SPA_OPT_KEY); ?>[size_chart_urls][<?php echo intval($cat_id); ?>]"
                                                value="<?php echo esc_attr($current_url); ?>"
                                                placeholder="html_masculino, html_ramona o https://..." style="width:100%;max-width:340px;" />
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        <?php endif; ?>

                        <?php submit_button('Guardar Tablas de Talles'); ?>
                    </form>
                </div>
            </div>

            <!-- Columna Derecha: Live Preview Sticky Mockup -->
            <div class="koux-preview-column">
                <div class="koux-preview-card">
                    <div class="koux-preview-badge">
                        <span>✨ Previsualización en Vivo</span>
                    </div>
                    <p style="font-size:12px;color:#94a3b8;margin-bottom:16px;">
                        Así es exactamente como se verá el botón en la ficha individual de tu producto en WooCommerce / Prontera SPA:
                    </p>

                    <div class="koux-preview-canvas" style="background:#131525;padding:24px;border-radius:14px;border:1px solid rgba(255,255,255,0.08);">
                        <!-- Fake Product Card Skeleton -->
                        <div style="width:100%;max-width:320px;background:#0d0e1a;border-radius:12px;padding:16px;border:1px solid rgba(255,255,255,0.05);text-align:left;">
                            <div style="width:100%;height:140px;background:#1a1d30;border-radius:8px;display:flex;align-items:center;justify-content:center;color:#64748b;font-size:32px;margin-bottom:12px;">
                                👕
                            </div>
                            <div style="font-weight:700;color:#ffffff;font-size:15px;margin-bottom:4px;">Campera de Cuero Koux</div>
                            <div style="color:#00d4aa;font-weight:700;font-size:16px;margin-bottom:12px;">$ 185.000 <span style="font-size:12px;color:#64748b;font-weight:normal;">(en efectivo)</span></div>
                            
                            <!-- Dynamic Live Size Chart Button -->
                            <button type="button" id="size-chart-live-btn" style="width:100%;padding:12px;background:<?php echo esc_attr($btn_bg); ?>;color:<?php echo esc_attr($btn_color); ?>;border:none;border-radius:10px;font-weight:700;font-size:13px;cursor:pointer;transition:all 0.2s ease;box-shadow:0 4px 14px rgba(0,0,0,0.2);">
                                <?php echo esc_html($btn_text); ?>
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <?php
    }

    /**
     * Preconfigure default size chart URLs for known categories ("Femenina", "Masculina").
     * Runs on plugin activation or when size_chart_urls is empty.
     */
    private static function ensure_default_size_charts() {
        $opts = self::get_options();
        $size_chart_urls = $opts['size_chart_urls'] ?? [];

        // If already configured, don't override
        if (!empty($size_chart_urls)) {
            return;
        }

        $defaults = [
            'femenina'  => 'html_ramona',
            'ramona'    => 'html_ramona',
            'mujer'     => 'html_ramona',
            'masculina' => 'html_masculino',
            'hombre'    => 'html_masculino',
        ];

        foreach ($defaults as $slug => $url) {
            $term = get_term_by('slug', $slug, 'product_cat');
            if ($term && !is_wp_error($term)) {
                $size_chart_urls[$term->term_id] = $url;
            }
        }

        if (!empty($size_chart_urls)) {
            $opts['size_chart_urls'] = $size_chart_urls;
            update_option(self::OPT_KEY, $opts);
        }
    }

    // ═══════════════════════════════════════════════════════════
    //  SIZE CHART – FRONTEND (single product page)
    // ═══════════════════════════════════════════════════════════

    /**
     * Render "Tabla de Talles" button on single product page.
     * Hooked at woocommerce_single_product_summary priority 35 (near add-to-cart).
     */
    public static function render_size_chart_button() {
        if (!is_product()) return;

        $product = wc_get_product();
        if (!$product) return;

        $opts = self::get_options();
        $size_chart_urls = $opts['size_chart_urls'] ?? [];
        if (empty($size_chart_urls)) return;

        // Get product categories, find the first one with a size chart URL
        $cat_ids = $product->get_category_ids();
        $image_url = '';
        foreach ($cat_ids as $cat_id) {
            if (!empty($size_chart_urls[$cat_id])) {
                $image_url = $size_chart_urls[$cat_id];
                break;
            }
        }

        if (empty($image_url)) return;

        $btn_text = $opts['size_chart_button_text'] ?? '📐 Tabla de Talles';

        ?>
        <div class="koux-size-chart-wrapper">
            <button type="button" class="koux-size-chart-btn"
                    data-size-chart-url="<?php echo esc_attr($image_url); ?>">
                <?php echo esc_html($btn_text); ?>
            </button>
        </div>
        <div class="clearfix"></div>
        <?php
    }

    /**
     * Enqueue inline CSS for size chart button and modal.
     */
    public static function enqueue_size_chart_styles() {
        if (!is_product()) return;

        $opts = self::get_options();
        $btn_color = $opts['size_chart_button_text_color'] ?? '#000000';
        $btn_bg    = $opts['size_chart_button_bg_color'] ?? '#eeee22';
        $btn_hover = self::darken_hex_color($btn_bg, 20);

        wp_register_style('koux-size-chart', false);
        wp_enqueue_style('koux-size-chart');
        wp_add_inline_style('koux-size-chart', '
            .koux-size-chart-wrapper {
                margin: 12px 0;
            }
            .koux-size-chart-btn {
                display: inline-block;
                padding: 10px 20px;
                background: ' . $btn_bg . ';
                color: ' . $btn_color . ';
                border: none;
                border-radius: 5px;
                cursor: pointer;
                font-size: 15px;
                font-weight: 600;
                transition: background 0.2s;
            }
            .koux-size-chart-btn:hover {
                background: ' . $btn_hover . ';
            }
            .koux-sc-overlay {
                display: none;
                position: fixed;
                top: 0; left: 0; right: 0; bottom: 0;
                background: rgba(0,0,0,0.75);
                z-index: 99999;
                justify-content: center;
                align-items: center;
                padding: 20px;
            }
            .koux-sc-overlay.koux-sc-visible {
                display: flex;
            }
            .koux-sc-modal {
                position: relative;
                background: #fff;
                border-radius: 8px;
                max-width: 90vw;
                max-height: 90vh;
                overflow: auto;
                box-shadow: 0 20px 60px rgba(0,0,0,0.3);
                animation: kouxScFadeIn 0.2s ease;
            }
            @keyframes kouxScFadeIn {
                from { opacity: 0; transform: scale(0.95); }
                to   { opacity: 1; transform: scale(1); }
            }
            .koux-sc-close {
                position: absolute;
                top: 10px; right: 14px;
                background: rgba(0,0,0,0.6);
                color: #fff;
                border: none;
                border-radius: 50%;
                width: 32px; height: 32px;
                font-size: 18px;
                line-height: 30px;
                cursor: pointer;
                z-index: 2;
                text-align: center;
            }
            .koux-sc-close:hover {
                background: rgba(0,0,0,0.85);
            }
            .koux-sc-modal img {
                display: block;
                max-width: 100%;
                height: auto;
                border-radius: 8px;
            }
        ');
    }

    /**
     * Darken a hex color by a given amount (0-255).
     *
     * @param string $hex  Hex color (e.g. "#eeee22" or "eeee22").
     * @param int    $amount  Amount to darken (0-255). Default 20.
     * @return string  Darkened hex color with leading #.
     */
    private static function darken_hex_color($hex, $amount = 20) {
        $hex = ltrim($hex, '#');
        if (strlen($hex) === 3) {
            $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        }
        $r = max(0, hexdec(substr($hex, 0, 2)) - $amount);
        $g = max(0, hexdec(substr($hex, 2, 2)) - $amount);
        $b = max(0, hexdec(substr($hex, 4, 2)) - $amount);
        return '#' . sprintf('%02x%02x%02x', $r, $g, $b);
    }

    /**
     * Render the size chart modal (hidden by default) in wp_footer.
     */
    public static function render_size_chart_modal() {
        if (!is_product()) return;
        ?>
        <script>
        (function() {
            var btns = document.querySelectorAll('.koux-size-chart-btn');
            btns.forEach(function(btn) {
                btn.addEventListener('click', function() {
                    var url = this.getAttribute('data-size-chart-url');
                    if (url && typeof window.openSizeChartModal === 'function') {
                        window.openSizeChartModal(url);
                    }
                });
            });
        })();
        </script>
        <?php
    }

    /**
     * Shortcode [koux_tabla_talles] para renderizar tablas de medidas interactivas.
     */
    public static function shortcode_tabla_talles($atts) {
        $atts = shortcode_atts([
            'titulo' => 'Tabla de Medidas',
            'tipo'   => 'estandar',
        ], $atts, 'koux_tabla_talles');

        ob_start();
        ?>
        <div class="koux-size-guide-modal-content">
            <div class="koux-size-guide-header" style="display:flex; justify-space-between; align-items:center; margin-bottom:14px;">
                <h3 class="koux-sg-title" style="margin:0; font-size:18px; font-weight:800; color:#fff;"><?php echo esc_html($atts['titulo']); ?></h3>
                <div class="koux-sg-unit-toggle" style="display:flex; gap:6px; background:rgba(255,255,255,0.08); padding:3px; border-radius:20px;">
                    <button type="button" class="koux-sg-unit-btn active" data-unit="cm" style="background:#c9a84c; color:#000; font-weight:800; border:none; padding:4px 12px; border-radius:16px; cursor:pointer; font-size:12px;">CM</button>
                    <button type="button" class="koux-sg-unit-btn" data-unit="in" style="background:transparent; color:#fff; font-weight:600; border:none; padding:4px 12px; border-radius:16px; cursor:pointer; font-size:12px;">IN</button>
                </div>
            </div>
            <div class="koux-size-table-responsive" style="overflow-x:auto;">
                <table class="koux-size-table" data-current-unit="cm" style="width:100%; border-collapse:collapse; text-align:center; font-size:14px; color:#e0e0e0;">
                    <thead>
                        <tr style="border-bottom:2px solid rgba(255,255,255,0.15); color:#fff; font-weight:700;">
                            <th style="padding:10px;">Talle</th>
                            <th style="padding:10px;">Ancho</th>
                            <th style="padding:10px;">Alto</th>
                            <th style="padding:10px;">Profundidad</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr style="border-bottom:1px solid rgba(255,255,255,0.06);"><td style="padding:10px; font-weight:800; color:var(--cb-accent, #c9a84c);">S</td><td style="padding:10px;" data-cm="20 cm" data-in="7.8 in">20 cm</td><td style="padding:10px;" data-cm="14 cm" data-in="5.5 in">14 cm</td><td style="padding:10px;" data-cm="5 cm" data-in="2.0 in">5 cm</td></tr>
                        <tr style="border-bottom:1px solid rgba(255,255,255,0.06);"><td style="padding:10px; font-weight:800; color:var(--cb-accent, #c9a84c);">M</td><td style="padding:10px;" data-cm="22 cm" data-in="8.6 in">22 cm</td><td style="padding:10px;" data-cm="16 cm" data-in="6.3 in">16 cm</td><td style="padding:10px;" data-cm="6 cm" data-in="2.3 in">6 cm</td></tr>
                        <tr style="border-bottom:1px solid rgba(255,255,255,0.06);"><td style="padding:10px; font-weight:800; color:var(--cb-accent, #c9a84c);">L</td><td style="padding:10px;" data-cm="25 cm" data-in="9.8 in">25 cm</td><td style="padding:10px;" data-cm="18 cm" data-in="7.0 in">18 cm</td><td style="padding:10px;" data-cm="7 cm" data-in="2.7 in">7 cm</td></tr>
                        <tr style="border-bottom:1px solid rgba(255,255,255,0.06);"><td style="padding:10px; font-weight:800; color:var(--cb-accent, #c9a84c);">XL</td><td style="padding:10px;" data-cm="28 cm" data-in="11.0 in">28 cm</td><td style="padding:10px;" data-cm="20 cm" data-in="7.8 in">20 cm</td><td style="padding:10px;" data-cm="8 cm" data-in="3.1 in">8 cm</td></tr>
                    </tbody>
                </table>
            </div>
            <p class="koux-sg-tip" style="margin-top:12px; font-size:12px; opacity:0.6; text-align:center;">💡 Medidas tomadas sobre superficie plana sin estirar.</p>
        </div>
        <?php
        return ob_get_clean();
    }

    // ═══════════════════════════════════════════════════════════
    //  PLUGIN SELF-UPDATE (Django → WP push)
    // ═══════════════════════════════════════════════════════════

    /**
     * REST endpoint: receive a base64-encoded ZIP of the plugin and self-update.
     *
     * Called by Django management command `push_wp_plugin`.
     *
     * POST /wp-json/koux-sync/v1/plugin-update
     *
     * Body (JSON):
     * {
     *   "plugin_zip_b64": "<base64 of plugin ZIP>",
     *   "version": "0.7.0"          // optional, for logging
     * }
     *
     * Auth: HMAC-SHA256 (same as price sync).
     */
    public static function rest_plugin_update($request) {
        $raw = $request->get_body();
        $auth = self::auth_ok($request, $raw);
        if (is_wp_error($auth)) {
            return $auth;
        }

        $data = json_decode($raw, true);
        if (!is_array($data) || empty($data['plugin_zip_b64'])) {
            return new WP_Error(
                'koux_update',
                'Falta plugin_zip_b64 (base64 del ZIP del plugin) en el body.',
                ['status' => 400]
            );
        }

        $version = sanitize_text_field($data['version'] ?? 'unknown');

        // Decode ZIP
        $zip_binary = base64_decode($data['plugin_zip_b64'], true);
        if ($zip_binary === false) {
            return new WP_Error('koux_update', 'Base64 inválido.', ['status' => 400]);
        }

        // Write to temp file
        $tmp_zip = tempnam(sys_get_temp_dir(), 'koux-update-');
        if ($tmp_zip === false) {
            return new WP_Error('koux_update', 'No se pudo crear archivo temporal.', ['status' => 500]);
        }
        file_put_contents($tmp_zip, $zip_binary);

        // Validate ZIP
        $zip = new ZipArchive();
        $res = $zip->open($tmp_zip);
        if ($res !== true) {
            @unlink($tmp_zip);
            return new WP_Error('koux_update', 'No se pudo abrir el ZIP: código ' . $res, ['status' => 400]);
        }

        // Detect which plugin is inside the ZIP
        $target_slug = '';
        $main_file_name = '';

        if ($zip->locateName('koux-flexible-link/koux-flexible-link.php') !== false || $zip->locateName('koux-flexible-link.php') !== false) {
            $target_slug = 'koux-flexible-link';
            $main_file_name = 'koux-flexible-link.php';
        } elseif ($zip->locateName('prontera-plugin/prontera-plugin.php') !== false || $zip->locateName('prontera-plugin.php') !== false) {
            $target_slug = 'prontera-plugin';
            $main_file_name = 'prontera-plugin.php';
        } else {
            $zip->close();
            @unlink($tmp_zip);
            return new WP_Error(
                'koux_update',
                'El ZIP no contiene un plugin reconocido (koux-flexible-link o prontera-plugin).',
                ['status' => 400]
            );
        }

        // ── Backup target plugin if exists ──
        $plugin_dir = WP_PLUGIN_DIR . '/' . $target_slug;
        $backup_base = WP_CONTENT_DIR . '/koux-plugin-backups';
        $backup_dir = $backup_base . '/' . $target_slug . '-' . date('Ymd-His');

        if (!is_dir($backup_base)) {
            wp_mkdir_p($backup_base);
        }

        if (is_dir($plugin_dir)) {
            self::copy_dir_recursive($plugin_dir, $backup_dir);
        }

        $extract_ok = false;
        $extract_error = '';

        $has_folder = $zip->locateName($target_slug . '/' . $main_file_name) !== false;

        if (is_dir($plugin_dir)) {
            self::remove_dir_contents($plugin_dir);
        } else {
            wp_mkdir_p($plugin_dir);
        }

        if ($has_folder) {
            $extract_ok = $zip->extractTo(WP_PLUGIN_DIR);
            if (!$extract_ok) {
                $extract_error = 'Error extrayendo el ZIP a ' . WP_PLUGIN_DIR;
            }
        } else {
            $extract_ok = $zip->extractTo($plugin_dir);
            if (!$extract_ok) {
                $extract_error = 'Error extrayendo el ZIP a ' . $plugin_dir;
            }
        }

        $zip->close();
        @unlink($tmp_zip);

        if (!$extract_ok) {
            if (is_dir($backup_dir)) {
                self::copy_dir_recursive($backup_dir, $plugin_dir);
            }
            return new WP_Error(
                'koux_update',
                'Error al extraer. Se restauró el backup. ' . $extract_error,
                ['status' => 500]
            );
        }

        self::cleanup_old_backups($backup_base, 5);

        wp_clean_plugins_cache();
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
        if (!function_exists('validate_plugin')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        if ($target_slug === 'koux-flexible-link') {
            self::plugin_activate();
        }

        $new_version = $version;
        $plugin_file = $plugin_dir . '/' . $main_file_name;
        if (file_exists($plugin_file)) {
            $plugin_data = get_plugin_data($plugin_file);
            if (!empty($plugin_data['Version'])) {
                $new_version = $plugin_data['Version'];
            }
        }

        return [
            'ok'             => true,
            'version'        => $new_version,
            'backup_path'    => $backup_dir,
            'message'        => 'Plugin actualizado correctamente desde Koux Flexible.',
        ];
    }

    /**
     * Theme self-update endpoint.
     *
     * Called by Django management command `push_wp_theme`.
     *
     * POST /wp-json/koux-sync/v1/theme-update
     *
     * Body (JSON):
     * {
     *   "theme_zip_b64": "<base64 of theme ZIP>",
     *   "version": "1.0.0"          // optional, for logging
     * }
     *
     * Auth: HMAC-SHA256 (same as price sync).
     */
    public static function rest_theme_update($request) {
        $raw = $request->get_body();
        $auth = self::auth_ok($request, $raw);
        if (is_wp_error($auth)) {
            return $auth;
        }

        $data = json_decode($raw, true);
        if (!is_array($data) || empty($data['theme_zip_b64'])) {
            return new WP_Error(
                'koux_theme_update',
                'Falta theme_zip_b64 (base64 del ZIP del tema) en el body.',
                ['status' => 400]
            );
        }

        $version = sanitize_text_field($data['version'] ?? 'unknown');

        // Decode ZIP
        $zip_binary = base64_decode($data['theme_zip_b64'], true);
        if ($zip_binary === false) {
            return new WP_Error('koux_theme_update', 'Base64 inválido.', ['status' => 400]);
        }

        // Write to temp file
        $tmp_zip = tempnam(sys_get_temp_dir(), 'koux-theme-update-');
        if ($tmp_zip === false) {
            return new WP_Error('koux_theme_update', 'No se pudo crear archivo temporal.', ['status' => 500]);
        }
        file_put_contents($tmp_zip, $zip_binary);

        // Validate ZIP
        $zip = new ZipArchive();
        $res = $zip->open($tmp_zip);
        if ($res !== true) {
            @unlink($tmp_zip);
            return new WP_Error('koux_theme_update', 'No se pudo abrir el ZIP: código ' . $res, ['status' => 400]);
        }

        // Verify the ZIP contains style.css
        $theme_dir_name = 'prontera-theme';
        $main_file_found = $zip->locateName($theme_dir_name . '/style.css') !== false;
        if (!$main_file_found) {
            $main_file_found = $zip->locateName('style.css') !== false;
        }
        if (!$main_file_found) {
            $zip->close();
            @unlink($tmp_zip);
            return new WP_Error(
                'koux_theme_update',
                'El ZIP no contiene style.css de prontera-theme.',
                ['status' => 400]
            );
        }

        // ── Backup current theme ──
        $theme_dir = get_theme_root() . '/' . $theme_dir_name;
        $backup_base = WP_CONTENT_DIR . '/koux-theme-backups';
        $backup_dir = $backup_base . '/' . $theme_dir_name . '-' . date('Ymd-His');

        if (!is_dir($backup_base)) {
            wp_mkdir_p($backup_base);
        }

        // Copy current theme to backup directory if it exists
        if (is_dir($theme_dir)) {
            self::copy_dir_recursive($theme_dir, $backup_dir);
            self::remove_dir_contents($theme_dir);
        }

        $extract_ok = false;
        $extract_error = '';

        // Determine extract path: if ZIP has folder prefix, extract to WP_CONTENT_DIR/themes
        $has_folder = $zip->locateName($theme_dir_name . '/style.css') !== false;
        $themes_dir = get_theme_root();

        if ($has_folder) {
            $extract_ok = $zip->extractTo($themes_dir);
            if (!$extract_ok) {
                $extract_error = 'Error extrayendo el ZIP a ' . $themes_dir;
            }
        } else {
            if (!is_dir($theme_dir)) {
                wp_mkdir_p($theme_dir);
            }
            $extract_ok = $zip->extractTo($theme_dir);
            if (!$extract_ok) {
                $extract_error = 'Error extrayendo el ZIP a ' . $theme_dir;
            }
        }

        $zip->close();
        @unlink($tmp_zip);

        if (!$extract_ok) {
            if (is_dir($backup_dir)) {
                self::copy_dir_recursive($backup_dir, $theme_dir);
            }
            return new WP_Error(
                'koux_theme_update',
                'Error al extraer. Se restauró el backup si existía. ' . $extract_error,
                ['status' => 500]
            );
        }

        // Clean up outdated backups (keep last 5)
        self::cleanup_old_backups($backup_base, 5);

        // Force WordPress to re-scan themes
        wp_clean_themes_cache();

        // Try to get new version from style.css
        $new_version = $version;
        $style_file = $theme_dir . '/style.css';
        if (file_exists($style_file) && function_exists('wp_get_theme')) {
            $theme_obj = wp_get_theme($theme_dir_name);
            if ($theme_obj->exists() && $theme_obj->get('Version')) {
                $new_version = $theme_obj->get('Version');
            }
        }

        return [
            'ok'             => true,
            'version'        => $new_version,
            'backup_path'    => $backup_dir,
            'message'        => 'Tema WP Prontera actualizado correctamente desde Koux Flexible.',
        ];
    }

    /**
     * Recursively copy directory contents.
     */
    private static function copy_dir_recursive($src, $dst) {
        if (!is_dir($src)) {
            return;
        }
        if (!is_dir($dst)) {
            wp_mkdir_p($dst);
        }
        $items = scandir($src);
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $s = $src . '/' . $item;
            $d = $dst . '/' . $item;
            if (is_dir($s)) {
                self::copy_dir_recursive($s, $d);
            } else {
                copy($s, $d);
            }
        }
    }

    /**
     * Remove all contents of a directory (but keep the directory itself).
     */
    private static function remove_dir_contents($dir) {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir);
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path)) {
                self::remove_dir_recursive($path);
            } else {
                @unlink($path);
            }
        }
    }

    /**
     * Recursively remove a directory and all its contents.
     */
    private static function remove_dir_recursive($dir) {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir);
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path)) {
                self::remove_dir_recursive($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    /**
     * Keep only the N most recent backup directories.
     */
    private static function cleanup_old_backups($backup_base, $keep = 5) {
        if (!is_dir($backup_base)) {
            return;
        }
        $dirs = glob($backup_base . '/koux-flexible-woocommerce-price-sync-*');
        if (count($dirs) <= $keep) {
            return;
        }
        // Sort by name (which includes timestamp) ascending
        sort($dirs);
        $to_remove = array_slice($dirs, 0, count($dirs) - $keep);
        foreach ($to_remove as $d) {
            self::remove_dir_recursive($d);
        }
    }

    // ═══════════════════════════════════════════════════════════
    //  SIZE SELECTOR SWATCHES – ADMIN TAB
    // ═══════════════════════════════════════════════════════════

    /**
     * Render the admin tab for configuring the Size Selector Swatches ("Estilo Selector Talles").
     */
    private static function render_swatches_tab($opts) {
        $enabled             = !empty($opts['swatches_enabled']);
        $bg_color            = $opts['swatches_bg_color'] ?? '#2d2d44';
        $text_color          = $opts['swatches_text_color'] ?? '#ffffff';
        $selected_bg         = $opts['swatches_selected_bg_color'] ?? '#00d4aa';
        $selected_text       = $opts['swatches_selected_text_color'] ?? '#000000';
        $hover_bg            = $opts['swatches_hover_bg_color'] ?? '#3d3d5c';
        $hover_text          = $opts['swatches_hover_text_color'] ?? '#000000';
        $border_radius       = $opts['swatches_border_radius'] ?? '30px';
        $font_size           = $opts['swatches_font_size'] ?? '14px';
        $padding             = $opts['swatches_padding'] ?? '8px 18px';
        ?>
        <div style="margin-top: 16px;">
            <h2>🎨 Estilo Selector Talles</h2>
            <p>Personalizá el aspecto visual del selector de talles en las páginas de producto.
               Reemplaza el <code><select></code> nativo por botones interactivos (swatches),
               replicando la funcionalidad del plugin Variation Swatches.</p>

            <form method="post" action="options.php">
                <?php settings_fields(self::OPT_GROUP); ?>

                <h3>⚙️ Activación</h3>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row">
                            <label for="swatches_enabled">Activar selector de talles personalizado</label>
                        </th>
                        <td>
                            <label>
                                <input type="hidden" name="<?php echo esc_attr(self::OPT_KEY); ?>[swatches_enabled]" value="0" />
                                <input name="<?php echo esc_attr(self::OPT_KEY); ?>[swatches_enabled]"
                                       type="checkbox" value="1" <?php checked($enabled); ?> />
                                Reemplazar el <code><select></code> nativo por botones interactivos (swatches)
                            </label>
                            <p class="description">Al activarlo, los selectores de talles se mostrarán como botones clickeables con el estilo configurado abajo.</p>
                        </td>
                    </tr>
                </table>

                <h3>🎨 Colores</h3>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="swatches_bg_color">Fondo del botón</label></th>
                        <td>
                            <input type="color"
                                name="<?php echo esc_attr(self::OPT_KEY); ?>[swatches_bg_color]"
                                id="swatches_bg_color"
                                value="<?php echo esc_attr($bg_color); ?>" />
                            <span style="margin-left:8px;font-size:13px;color:#888;"><?php echo esc_html($bg_color); ?></span>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="swatches_text_color">Color del texto</label></th>
                        <td>
                            <input type="color"
                                name="<?php echo esc_attr(self::OPT_KEY); ?>[swatches_text_color]"
                                id="swatches_text_color"
                                value="<?php echo esc_attr($text_color); ?>" />
                            <span style="margin-left:8px;font-size:13px;color:#888;"><?php echo esc_html($text_color); ?></span>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="swatches_selected_bg_color">Fondo seleccionado</label></th>
                        <td>
                            <input type="color"
                                name="<?php echo esc_attr(self::OPT_KEY); ?>[swatches_selected_bg_color]"
                                id="swatches_selected_bg_color"
                                value="<?php echo esc_attr($selected_bg); ?>" />
                            <span style="margin-left:8px;font-size:13px;color:#888;"><?php echo esc_html($selected_bg); ?></span>
                            <p class="description">Color de fondo cuando el talle está seleccionado.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="swatches_selected_text_color">Texto seleccionado</label></th>
                        <td>
                            <input type="color"
                                name="<?php echo esc_attr(self::OPT_KEY); ?>[swatches_selected_text_color]"
                                id="swatches_selected_text_color"
                                value="<?php echo esc_attr($selected_text); ?>" />
                            <span style="margin-left:8px;font-size:13px;color:#888;"><?php echo esc_html($selected_text); ?></span>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="swatches_hover_bg_color">Fondo hover</label></th>
                        <td>
                            <input type="color"
                                name="<?php echo esc_attr(self::OPT_KEY); ?>[swatches_hover_bg_color]"
                                id="swatches_hover_bg_color"
                                value="<?php echo esc_attr($hover_bg); ?>" />
                            <span style="margin-left:8px;font-size:13px;color:#888;"><?php echo esc_html($hover_bg); ?></span>
                            <p class="description">Color de fondo al pasar el mouse.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="swatches_hover_text_color">Texto hover</label></th>
                        <td>
                            <input type="color"
                                name="<?php echo esc_attr(self::OPT_KEY); ?>[swatches_hover_text_color]"
                                id="swatches_hover_text_color"
                                value="<?php echo esc_attr($hover_text); ?>" />
                            <span style="margin-left:8px;font-size:13px;color:#888;"><?php echo esc_html($hover_text); ?></span>
                            <p class="description">Color del texto al pasar el mouse.</p>
                        </td>
                    </tr>
                </table>

                <h3>📐 Dimensiones</h3>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="swatches_border_radius">Border radius</label></th>
                        <td>
                            <input type="text"
                                name="<?php echo esc_attr(self::OPT_KEY); ?>[swatches_border_radius]"
                                id="swatches_border_radius"
                                value="<?php echo esc_attr($border_radius); ?>"
                                class="small-text"
                                placeholder="30px" />
                            <p class="description">Redondeado de las esquinas. Ej: <code>30px</code> (píldora), <code>8px</code> (ligero), <code>0</code> (cuadrado).</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="swatches_font_size">Font size</label></th>
                        <td>
                            <input type="text"
                                name="<?php echo esc_attr(self::OPT_KEY); ?>[swatches_font_size]"
                                id="swatches_font_size"
                                value="<?php echo esc_attr($font_size); ?>"
                                class="small-text"
                                placeholder="14px" />
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="swatches_padding">Padding</label></th>
                        <td>
                            <input type="text"
                                name="<?php echo esc_attr(self::OPT_KEY); ?>[swatches_padding]"
                                id="swatches_padding"
                                value="<?php echo esc_attr($padding); ?>"
                                class="regular-text"
                                placeholder="8px 18px" />
                            <p class="description">Espaciado interno. Formato: <code>vertical horizontal</code>. Ej: <code>8px 18px</code>.</p>
                        </td>
                    </tr>
                </table>

                <h3>👁️ Vista Previa</h3>
                <div style="background:#1a1a2e;padding:24px;border-radius:8px;max-width:500px;margin-top:10px;">
                    <label style="display:block;color:#ccc;font-size:13px;margin-bottom:10px;">Talle</label>
                    <div style="display:flex;flex-wrap:wrap;gap:8px;">
                        <?php
                        $preview_talles = ['XS', 'S', 'M', 'L', 'XL', 'XXL'];
                        foreach ($preview_talles as $i => $talle):
                            $is_selected = ($talle === 'M');
                            $item_bg = $is_selected ? $selected_bg : $bg_color;
                            $item_color = $is_selected ? $selected_text : $text_color;
                            $item_border = $is_selected ? $selected_bg : 'transparent';
                            $item_font_weight = $is_selected ? '700' : '400';
                        ?>
                            <span style="display:inline-block;cursor:pointer;background:<?php echo esc_attr($item_bg); ?>;color:<?php echo esc_attr($item_color); ?>;border-radius:<?php echo esc_attr($border_radius); ?>;font-size:<?php echo esc_attr($font_size); ?>;padding:<?php echo esc_attr($padding); ?>;border:2px solid <?php echo esc_attr($item_border); ?>;font-weight:<?php echo esc_attr($item_font_weight); ?>;transition:all 0.2s ease;user-select:none;">
                                <?php echo esc_html($talle); ?>
                            </span>
                        <?php endforeach; ?>
                    </div>
                    <p style="color:#888;font-size:12px;margin-top:10px;">Preview con los colores configurados arriba. "M" muestra el estado seleccionado.</p>
                </div>

                <?php submit_button('Guardar configuración de Selector de Talles'); ?>
            </form>

            <hr />

            <h3>💡 Información</h3>
            <ul style="list-style: disc; padding-left: 20px;">
                <li>Al activar esta opción, los <code><select></code> de variaciones se reemplazan por botones interactivos.</li>
                <li>El <code><select></code> original se mantiene oculto para preservar la compatibilidad con WooCommerce.</li>
                <li>Si usás el plugin <strong>Variation Swatches</strong>, podés desactivarlo y usar esta configuración nativa.</li>
                <li>Los cambios se aplican inmediatamente después de guardar.</li>
            </ul>
        </div>
        <?php
    }

    // ═══════════════════════════════════════════════════════════
    //  SIZE SELECTOR SWATCHES – FRONTEND
    // ═══════════════════════════════════════════════════════════

    /**
     * Replace the native WooCommerce <select> dropdown with custom button swatches.
     * Hooked into 'woocommerce_dropdown_variation_attribute_options_html'.
     *
     * @param string $html  The original <select> HTML.
     * @param array  $args  Arguments including 'attribute', 'product', 'selected', etc.
     * @return string  Modified HTML with hidden <select> + visible <ul> buttons.
     */
    public static function swatches_replace_select($html, $args) {
        // Only replace if this is a visible attribute (not used for variation meta)
        if (empty($args['attribute']) || empty($args['product'])) {
            return $html;
        }

        $product      = $args['product'];
        $attribute    = $args['attribute'];
        $selected     = $args['selected'] ?? '';
        $name         = $args['name'] ?? 'attribute_' . sanitize_title($attribute);
        $id           = $args['id'] ?? sanitize_title($attribute);
        $show_option_none = $args['show_option_none'] ?? true;

        // Get available options for this attribute
        $options = $product->get_variation_attributes();
        $attribute_options = $options[$attribute] ?? [];

        if (empty($attribute_options)) {
            return $html;
        }

        $attribute_name = esc_attr($name);

        // Build the buttons list
        $buttons = '';
        foreach ($attribute_options as $option) {
            $option_esc = esc_attr($option);
            $selected_class = ($selected === $option) ? ' koux-var-selected' : '';
            $buttons .= sprintf(
                '<li class="koux-var-item%s" data-value="%s" role="radio" aria-checked="%s" tabindex="0">
                    <span class="koux-var-item-span">%s</span>
                </li>',
                $selected_class,
                $option_esc,
                ($selected === $option) ? 'true' : 'false',
                esc_html($option)
            );
        }

        // Wrap select in a container and append the buttons
        $container = '<div class="koux-swatches-wrapper">';
        $container .= $html; // Keep original <select> (hidden via CSS)
        $container .= sprintf(
            '<ul class="koux-variation-items" data-attribute_name="%s" role="radiogroup" aria-label="%s">%s</ul>',
            $attribute_name,
            esc_attr(wc_attribute_label($attribute)),
            $buttons
        );
        $container .= '</div>';

        return $container;
    }

    /**
     * Enqueue inline CSS for the size selector swatches based on admin configuration.
     */
    public static function enqueue_swatches_styles() {
        if (!is_product()) return;

        $opts = self::get_options();

        $bg_color        = $opts['swatches_bg_color'] ?? '#2d2d44';
        $text_color      = $opts['swatches_text_color'] ?? '#ffffff';
        $selected_bg     = $opts['swatches_selected_bg_color'] ?? '#00d4aa';
        $selected_text   = $opts['swatches_selected_text_color'] ?? '#000000';
        $hover_bg        = $opts['swatches_hover_bg_color'] ?? '#3d3d5c';
        $hover_text      = $opts['swatches_hover_text_color'] ?? '#000000';
        $border_radius   = $opts['swatches_border_radius'] ?? '30px';
        $font_size       = $opts['swatches_font_size'] ?? '14px';
        $padding         = $opts['swatches_padding'] ?? '8px 18px';

        wp_register_style('koux-swatches', false);
        wp_enqueue_style('koux-swatches');
        wp_add_inline_style('koux-swatches', '
            .koux-swatches-wrapper {
                display: block;
            }
            .koux-swatches-wrapper select {
                display: none !important;
            }
            .koux-variation-items {
                display: flex;
                flex-wrap: wrap;
                gap: 8px;
                list-style: none;
                margin: 0;
                padding: 0;
            }
            .koux-var-item {
                display: inline-block;
                cursor: pointer;
                background: ' . $bg_color . ';
                color: ' . $text_color . ';
                border-radius: ' . $border_radius . ';
                font-size: ' . $font_size . ';
                padding: ' . $padding . ';
                border: 2px solid transparent;
                transition: all 0.2s ease;
                user-select: none;
                text-align: center;
                line-height: 1.2;
                min-width: 40px;
            }
            .koux-var-item:hover {
                background: ' . $hover_bg . ';
                color: ' . $hover_text . ';
            }
            .koux-var-item.koux-var-selected {
                background: ' . $selected_bg . ';
                color: ' . $selected_text . ';
                border-color: ' . $selected_bg . ';
                font-weight: 700;
            }
            .koux-var-item.koux-var-selected:hover {
                background: ' . $selected_bg . ';
                color: ' . $selected_text . ';
            }
            .koux-var-item .koux-var-item-span {
                display: block;
                pointer-events: none;
            }
        ');
    }

    /**
     * Inline JavaScript to handle swatch button clicks, syncing with the hidden <select>.
     * Output in wp_footer.
     */
    public static function swatches_inline_script() {
        if (!is_product()) return;
        ?>
        <script>
        (function() {
            // Initialize all swatches containers on the page
            var wrappers = document.querySelectorAll('.koux-swatches-wrapper');
            if (!wrappers.length) return;

            wrappers.forEach(function(wrapper) {
                var select = wrapper.querySelector('select');
                var items = wrapper.querySelectorAll('.koux-var-item');
                if (!select || !items.length) return;

                // Find initially selected option and mark it
                var currentVal = select.value;
                items.forEach(function(item) {
                    if (item.getAttribute('data-value') === currentVal) {
                        item.classList.add('koux-var-selected');
                        item.setAttribute('aria-checked', 'true');
                    }
                });

                // Handle click on any swatch item
                items.forEach(function(item) {
                    item.addEventListener('click', function() {
                        var value = this.getAttribute('data-value');

                        // Update hidden select
                        select.value = value;

                        // Update visual state: remove selected from all, add to clicked
                        items.forEach(function(sib) {
                            sib.classList.remove('koux-var-selected');
                            sib.setAttribute('aria-checked', 'false');
                        });
                        this.classList.add('koux-var-selected');
                        this.setAttribute('aria-checked', 'true');

                        // Trigger change event on the select so WooCommerce variation logic runs
                        var event = new Event('change', { bubbles: true });
                        select.dispatchEvent(event);
                    });

                    // Keyboard support (Enter/Space)
                    item.addEventListener('keydown', function(e) {
                        if (e.key === 'Enter' || e.key === ' ') {
                            e.preventDefault();
                            this.click();
                        }
                    });
                });

                // When select changes from external JS (e.g., reset link), sync buttons
                select.addEventListener('change', function() {
                    var val = this.value;
                    items.forEach(function(item) {
                        if (item.getAttribute('data-value') === val) {
                            item.classList.add('koux-var-selected');
                            item.setAttribute('aria-checked', 'true');
                        } else {
                            item.classList.remove('koux-var-selected');
                            item.setAttribute('aria-checked', 'false');
                        }
                    });
                });
            });
        })();
        </script>
        <?php
    }

    // ═══════════════════════════════════════════════════════════
    //  WHATSAPP FLOATING BUTTON — ADMIN TAB
    // ═══════════════════════════════════════════════════════════

    /**
     * Render the WhatsApp Floating Button configuration tab.
     */
    private static function render_whatsapp_tab($opts) {
        $enabled      = !empty($opts['whatsapp_enabled']);
        $phone        = $opts['whatsapp_phone'] ?? '5491123977082';
        $message      = $opts['whatsapp_message'] ?? '';
        $position     = $opts['whatsapp_position'] ?? 'right';
        $bg_color     = $opts['whatsapp_bg_color'] ?? '#25D366';
        $icon_color   = $opts['whatsapp_icon_color'] ?? '#ffffff';
        $size          = $opts['whatsapp_size'] ?? 56;
        $delay         = $opts['whatsapp_delay'] ?? 3;
        $mobile_only   = !empty($opts['whatsapp_mobile_only']);
        $exclude_pages = $opts['whatsapp_exclude_pages'] ?? '/uruguay/';
        ?>
        <div style="margin-top: 16px;">
            <h2>💬 Botón Flotante de WhatsApp</h2>
            <p>Agrega un botón flotante de WhatsApp en la esquina inferior del sitio.
               Los clientes hacen clic y se abre una conversación directa con el número configurado.
               <br><em>Desactivá el plugin <strong>Join.chat</strong> (Creame WhatsApp) si lo tenés activo para evitar duplicados.</em></p>

            <form method="post" action="options.php">
                <?php settings_fields(self::OPT_GROUP); ?>

                <h3>⚙️ Activación</h3>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row">
                            <label for="whatsapp_enabled">Activar botón flotante</label>
                        </th>
                        <td>
                            <label>
                                <input type="hidden" name="<?php echo esc_attr(self::OPT_KEY); ?>[whatsapp_enabled]" value="0" />
                                <input name="<?php echo esc_attr(self::OPT_KEY); ?>[whatsapp_enabled]"
                                       type="checkbox" value="1" <?php checked($enabled); ?> />
                                Mostrar el botón flotante de WhatsApp en el sitio
                            </label>
                        </td>
                    </tr>
                </table>

                <h3>📞 Número y Mensaje</h3>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="whatsapp_phone">Número de WhatsApp</label></th>
                        <td>
                            <input name="<?php echo esc_attr(self::OPT_KEY); ?>[whatsapp_phone]"
                                   id="whatsapp_phone" type="text"
                                   value="<?php echo esc_attr($phone); ?>"
                                   class="regular-text" placeholder="5491123977082" />
                            <p class="description">Código de país + código de área + número, solo dígitos (ej: <code>5491123977082</code>).</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="whatsapp_message">Mensaje predefinido</label></th>
                        <td>
                            <textarea name="<?php echo esc_attr(self::OPT_KEY); ?>[whatsapp_message]"
                                      id="whatsapp_message" class="large-text" rows="2"
                                      placeholder="Hola, quería consultar sobre..."><?php echo esc_textarea($message); ?></textarea>
                            <p class="description">Texto que se precarga en el chat. Dejalo vacío para no enviar mensaje predefinido.</p>
                        </td>
                    </tr>
                </table>

                <h3>🎨 Apariencia</h3>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row">Posición</th>
                        <td>
                            <label style="margin-right:20px;">
                                <input type="radio" name="<?php echo esc_attr(self::OPT_KEY); ?>[whatsapp_position]"
                                       value="right" <?php checked($position, 'right'); ?> />
                                📍 Derecha
                            </label>
                            <label>
                                <input type="radio" name="<?php echo esc_attr(self::OPT_KEY); ?>[whatsapp_position]"
                                       value="left" <?php checked($position, 'left'); ?> />
                                📍 Izquierda
                            </label>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="whatsapp_bg_color">Color de fondo</label></th>
                        <td>
                            <input type="color"
                                   name="<?php echo esc_attr(self::OPT_KEY); ?>[whatsapp_bg_color]"
                                   id="whatsapp_bg_color"
                                   value="<?php echo esc_attr($bg_color); ?>" />
                            <span style="margin-left:8px;font-size:13px;color:#888;"><?php echo esc_html($bg_color); ?></span>
                            <p class="description">Color de fondo del botón. Default: <code>#25D366</code> (verde WhatsApp).</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="whatsapp_icon_color">Color del ícono</label></th>
                        <td>
                            <input type="color"
                                   name="<?php echo esc_attr(self::OPT_KEY); ?>[whatsapp_icon_color]"
                                   id="whatsapp_icon_color"
                                   value="<?php echo esc_attr($icon_color); ?>" />
                            <span style="margin-left:8px;font-size:13px;color:#888;"><?php echo esc_html($icon_color); ?></span>
                            <p class="description">Color del ícono de WhatsApp. Default: <code>#ffffff</code> (blanco).</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="whatsapp_size">Tamaño del botón (px)</label></th>
                        <td>
                            <input name="<?php echo esc_attr(self::OPT_KEY); ?>[whatsapp_size]"
                                   id="whatsapp_size" type="number" min="32" max="120"
                                   value="<?php echo intval($size); ?>" class="small-text" />
                            <span style="margin-left:8px;font-size:13px;color:#888;">px</span>
                            <p class="description">Entre 32 y 120 px. Default: <code>56</code>.</p>
                        </td>
                    </tr>
                </table>

                <h3>⏱️ Comportamiento</h3>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="whatsapp_delay">Demora en aparecer (segundos)</label></th>
                        <td>
                            <input name="<?php echo esc_attr(self::OPT_KEY); ?>[whatsapp_delay]"
                                   id="whatsapp_delay" type="number" min="0" max="60"
                                   value="<?php echo intval($delay); ?>" class="small-text" />
                            <span style="margin-left:8px;font-size:13px;color:#888;">seg</span>
                            <p class="description">Tiempo de espera antes de mostrar el botón. <code>0</code> = sin demora.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Solo en móviles</th>
                        <td>
                            <label>
                                <input type="hidden" name="<?php echo esc_attr(self::OPT_KEY); ?>[whatsapp_mobile_only]" value="0" />
                                <input name="<?php echo esc_attr(self::OPT_KEY); ?>[whatsapp_mobile_only]"
                                       type="checkbox" value="1" <?php checked($mobile_only); ?> />
                                Mostrar solo en dispositivos móviles (ocultar en desktop)
                            </label>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="whatsapp_exclude_pages">Excluir en páginas</label></th>
                        <td>
                            <textarea name="<?php echo esc_attr(self::OPT_KEY); ?>[whatsapp_exclude_pages]"
                                      id="whatsapp_exclude_pages" class="large-text" rows="3"
                                      placeholder="/uruguay/&#10;/pedidos/"><?php echo esc_textarea($exclude_pages); ?></textarea>
                            <p class="description">Rutas donde NO se muestra el botón. Una por línea. Ej: <code>/uruguay/</code>, <code>/pedidos/</code>.</p>
                        </td>
                    </tr>
                </table>

                <?php submit_button('Guardar configuración de WhatsApp'); ?>
            </form>

            <?php if ($enabled): ?>
            <hr>
            <h3>👁️ Vista previa</h3>
            <p style="background:#f0f0f1;padding:12px;border-radius:6px;">
                El botón se verá así en el frontend (esquina inferior <?php echo $position === 'right' ? 'derecha' : 'izquierda'; ?>):
            </p>
            <div style="position:relative;height:120px;background:#f9f9f9;border:1px dashed #ccc;border-radius:8px;margin-top:8px;overflow:hidden;">
                <a href="#" onclick="return false;" style="
                    position: absolute;
                    bottom: 16px;
                    <?php echo $position; ?>: 16px;
                    width: <?php echo intval($size); ?>px;
                    height: <?php echo intval($size); ?>px;
                    background: <?php echo esc_attr($bg_color); ?>;
                    border-radius: 50%;
                    display: flex;
                    align-items: center;
                    justify-content: center;
                    box-shadow: 0 4px 12px rgba(0,0,0,0.25);
                    cursor: default;
                ">
                    <svg viewBox="0 0 512 512" width="<?php echo intval($size * 0.55); ?>" height="<?php echo intval($size * 0.55); ?>">
                        <path fill="<?php echo esc_attr($icon_color); ?>" d="M256.064 0C114.624 0 0 114.304 0 255.808c0 56.16 18.272 108.192 48.736 150.688L0 512l108.736-30.72C150.176 509.44 199.68 523.2 256.064 523.2c141.44 0 256-114.304 256-255.808S397.504 0 256.064 0zm128.32 372.928c-10.688 22.528-35.136 38.4-57.728 42.112-14.528 2.368-32.768 4.256-94.624-20.224-79.808-31.552-131.2-107.776-135.2-112.704-3.904-4.896-32.64-43.36-32.64-82.688 0-39.36 20.704-58.944 28.288-67.136 7.552-8.192 16.512-10.24 22.016-10.24 5.472 0 10.944.064 15.744.256 5.024.192 11.776-1.92 18.432 14.08 6.656 16 22.592 55.36 24.576 59.392 2.016 4.032 3.36 8.768 1.024 14.08-2.368 5.376-5.248 7.808-8.704 12.48-3.456 4.704-6.112 7.68-3.84 11.808 2.24 4.096 17.344 27.52 37.184 44.48 25.6 21.888 47.168 28.672 53.952 31.872 6.752 3.2 10.688 2.688 14.624-1.6 3.904-4.288 16.64-19.456 21.12-26.176 4.448-6.656 8.896-5.536 15.04-3.328 6.144 2.24 39.2 18.496 45.888 21.856 6.72 3.36 11.2 5.024 12.864 7.84 1.632 2.816 1.632 16.384-5.024 38.912z"/>
                    </svg>
                </a>
            </div>
            <?php endif; ?>
        </div>
        <?php
    }

    /**
     * Check if current page should be excluded from WhatsApp button.
     */
    private static function is_whatsapp_excluded(): bool {
        if (!empty($GLOBALS['koux_eventos_active'])) return true;
        $request_uri = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
        if ($request_uri && preg_match('#^/eventos/?#', $request_uri)) return true;

        $opts = self::get_options();
        $raw = $opts['whatsapp_exclude_pages'] ?? '';
        if (empty(trim($raw))) return false;

        $request_uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
        $lines = explode("\n", $raw);
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') continue;
            // Support wildcard: if line ends with *, do prefix match
            if (substr($line, -1) === '*') {
                $prefix = rtrim(substr($line, 0, -1), '/');
                if (strpos($request_uri, $prefix) === 0) {
                    return true;
                }
            } else {
                // Exact match (with or without trailing slash)
                $path = rtrim($line, '/');
                $req  = rtrim($request_uri, '/');
                if ($req === $path) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Render the floating WhatsApp button in the frontend footer.
     */
    public static function render_whatsapp_button() {
        $opts     = self::get_options();
        $phone    = $opts['whatsapp_phone'] ?? '';
        $message  = $opts['whatsapp_message'] ?? '';
        $position = $opts['whatsapp_position'] ?? 'right';
        $bg_color = $opts['whatsapp_bg_color'] ?? '#25D366';
        $icon_clr = $opts['whatsapp_icon_color'] ?? '#ffffff';
        $size     = intval($opts['whatsapp_size'] ?? 56);
        $delay    = intval($opts['whatsapp_delay'] ?? 3);

        if (empty($phone)) return;

        $url = 'https://api.whatsapp.com/send?phone=' . urlencode($phone);
        if (!empty(trim($message))) {
            $url .= '&text=' . urlencode(trim($message));
        }

        $icon_size = intval($size * 0.55);
        ?>
        <a href="<?php echo esc_url($url); ?>"
           class="koux-whatsapp-btn"
           target="_blank"
           rel="noopener noreferrer"
           aria-label="Contactar por WhatsApp"
           style="
               --koux-wa-bg: <?php echo esc_attr($bg_color); ?>;
               --koux-wa-icon: <?php echo esc_attr($icon_clr); ?>;
               --koux-wa-size: <?php echo $size; ?>px;
               --koux-wa-icon-size: <?php echo $icon_size; ?>px;
               --koux-wa-delay: <?php echo $delay; ?>s;
               --koux-wa-pos: <?php echo $position === 'left' ? 'left' : 'right'; ?>;
           ">
            <svg viewBox="0 0 512 512" width="<?php echo $icon_size; ?>" height="<?php echo $icon_size; ?>">
                <path fill="currentColor" d="M256.064 0C114.624 0 0 114.304 0 255.808c0 56.16 18.272 108.192 48.736 150.688L0 512l108.736-30.72C150.176 509.44 199.68 523.2 256.064 523.2c141.44 0 256-114.304 256-255.808S397.504 0 256.064 0zm128.32 372.928c-10.688 22.528-35.136 38.4-57.728 42.112-14.528 2.368-32.768 4.256-94.624-20.224-79.808-31.552-131.2-107.776-135.2-112.704-3.904-4.896-32.64-43.36-32.64-82.688 0-39.36 20.704-58.944 28.288-67.136 7.552-8.192 16.512-10.24 22.016-10.24 5.472 0 10.944.064 15.744.256 5.024.192 11.776-1.92 18.432 14.08 6.656 16 22.592 55.36 24.576 59.392 2.016 4.032 3.36 8.768 1.024 14.08-2.368 5.376-5.248 7.808-8.704 12.48-3.456 4.704-6.112 7.68-3.84 11.808 2.24 4.096 17.344 27.52 37.184 44.48 25.6 21.888 47.168 28.672 53.952 31.872 6.752 3.2 10.688 2.688 14.624-1.6 3.904-4.288 16.64-19.456 21.12-26.176 4.448-6.656 8.896-5.536 15.04-3.328 6.144 2.24 39.2 18.496 45.888 21.856 6.72 3.36 11.2 5.024 12.864 7.84 1.632 2.816 1.632 16.384-5.024 38.912z"/>
            </svg>
        </a>
        <?php
    }

    /**
     * Enqueue inline CSS for the WhatsApp floating button.
     */
    public static function enqueue_whatsapp_styles() {
        wp_register_style('koux-whatsapp', false);
        wp_enqueue_style('koux-whatsapp');
        wp_add_inline_style('koux-whatsapp', '
            .koux-whatsapp-btn {
                position: fixed;
                bottom: 20px;
                ' . (self::get_options()['whatsapp_position'] === 'left' ? 'left' : 'right') . ': 20px;
                z-index: 9999;
                width: var(--koux-wa-size);
                height: var(--koux-wa-size);
                background: var(--koux-wa-bg);
                border-radius: 50%;
                display: flex;
                align-items: center;
                justify-content: center;
                box-shadow: 0 4px 12px rgba(0,0,0,0.25);
                text-decoration: none;
                transition: transform 0.3s ease, box-shadow 0.3s ease;
                animation: koux-wa-fadein 0.5s ease forwards;
                opacity: 0;
                animation-delay: var(--koux-wa-delay, 3s);
                color: var(--koux-wa-icon, #ffffff);
            }
            .koux-whatsapp-btn:hover {
                transform: scale(1.1);
                box-shadow: 0 6px 20px rgba(0,0,0,0.35);
            }
            .koux-whatsapp-btn:focus {
                outline: 2px solid var(--koux-wa-bg);
                outline-offset: 3px;
            }
            @keyframes koux-wa-fadein {
                0%   { opacity: 0; transform: scale(0.5); }
                70%  { opacity: 1; transform: scale(1.08); }
                100% { opacity: 1; transform: scale(1); }
            }
            @media (max-width: 768px) {
                .koux-whatsapp-btn {
                    bottom: 16px;
                    ' . (self::get_options()['whatsapp_position'] === 'left' ? 'left' : 'right') . ': 16px;
                }
            }
        ');
    }
}

KouxFlexible_WC_Integration::init();
