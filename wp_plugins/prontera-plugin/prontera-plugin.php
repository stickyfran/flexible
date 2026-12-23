<?php
/**
 * Plugin Name: Prontera Plugin (Theme & Frontend Experience) v1
 * Description: Motor visual y de experiencia frontend para Prontera (Catálogo Beta Snap-Scroll, SPA Engine, KouxCheckout visual, Size Chart & Theme Wizard).
 * Version: 1.9.0
 * Author: Prontera / Koux Argentina
 */

if (!defined('ABSPATH')) { exit; }

// ─── Direct Inclusions of Prontera Frontend Modules ───
require_once __DIR__ . '/includes/class-prontera-header.php';
require_once __DIR__ . '/includes/class-catalogo-beta.php';
require_once __DIR__ . '/includes/class-koux-checkout.php';
require_once __DIR__ . '/includes/class-prontera-videacao.php';
require_once __DIR__ . '/includes/class-prontera-pixelizado.php';
require_once __DIR__ . '/includes/class-prontera-nosotros.php';
require_once __DIR__ . '/includes/class-prontera-theme-wizard.php';
require_once __DIR__ . '/includes/class-prontera-analytics.php';
require_once __DIR__ . '/includes/class-prontera-aboutme.php';
require_once __DIR__ . '/includes/class-prontera-mcp-bridge.php';
require_once __DIR__ . '/includes/class-prontera-admin-ui.php';

class Prontera_Plugin {
    const VERSION       = '1.9.1';
    const VERSION_TAG   = 'v1';
    const SPA_OPT_GROUP = 'prontera_spa';
    const SPA_OPT_KEY   = 'prontera_spa_options';

    /**
     * Flag de control para evitar que la sanitización estándar de formularios
     * altere o destruya datos legítimos durante una restauración de backup/snapshot.
     */
    public static $is_restoring_snapshot = false;

    public static function get_admin_cap() {
        return (current_user_can('manage_woocommerce') || !current_user_can('manage_options')) ? 'manage_woocommerce' : 'manage_options';
    }

    public static function can_manage() {
        return current_user_can('manage_options') || current_user_can('manage_woocommerce');
    }

    public static function init() {
        self::handle_cors_headers();
        add_action('init', [__CLASS__, 'handle_cors_headers'], 1);

        // Inicializar puente REST para control MCP (Antigravity)
        Prontera_MCP_Bridge::init();

        register_activation_hook(__FILE__, [__CLASS__, 'plugin_activate']);

        // Admin Menu & Settings
        add_action('admin_menu', [__CLASS__, 'admin_menu']);
        add_action('admin_init', [__CLASS__, 'register_settings']);
        add_action('admin_enqueue_scripts', [__CLASS__, 'enqueue_admin_media']);

        // Size Chart (Tabla de Talles) frontend hooks
        if (class_exists('WooCommerce')) {
            add_action('woocommerce_single_product_summary', [__CLASS__, 'render_size_chart_button'], 35);
            add_action('wp_footer', [__CLASS__, 'render_size_chart_modal']);
            add_action('wp_enqueue_scripts', [__CLASS__, 'enqueue_size_chart_styles']);
        }
        add_shortcode('koux_tabla_talles', [__CLASS__, 'shortcode_tabla_talles']);

        // Pricing visual formatting frontend hooks
        $pricing_opts = get_option('koux_wc_sync_options', []);
        if (class_exists('WooCommerce') && !empty($pricing_opts['pricing_enabled']) && !empty($pricing_opts['pricing_enable_frontend'])) {
            add_filter('woocommerce_get_price_html', [__CLASS__, 'pricing_format_price_html'], 999, 2);
            add_action('wp_head', [__CLASS__, 'pricing_enqueue_styles']);
            add_action('wp_footer', [__CLASS__, 'pricing_variation_script']);
        }

        // WooCommerce Wholesale Price Filters
        if (class_exists('WooCommerce')) {
            add_filter('woocommerce_product_get_price', [__CLASS__, 'wholesale_product_get_price'], 999, 2);
            add_filter('woocommerce_product_get_regular_price', [__CLASS__, 'wholesale_product_get_price'], 999, 2);
            add_filter('woocommerce_product_get_sale_price', [__CLASS__, 'wholesale_product_get_price'], 999, 2);
            add_filter('woocommerce_get_price_html', [__CLASS__, 'wholesale_format_price_html'], 1000, 2);
            add_filter('woocommerce_available_variation', [__CLASS__, 'wholesale_available_variation'], 999, 3);
        }

        // Direct cache purge handler (Protegido por token para evitar ataques de denegación de servicio por vaciado de caché)
        add_action('init', function() {
            if (isset($_GET['koux_force_purge'])) {
                $token = $_GET['token'] ?? $_GET['key'] ?? '';
                $expected = defined('KOUX_PURGE_TOKEN') ? KOUX_PURGE_TOKEN : 'Temporal207PurgeAuthKey';
                if (!empty($token) && hash_equals($expected, (string)$token)) {
                    self::purge_all_cache();
                    echo "PURGED_COMPLETELY";
                } else {
                    status_header(403);
                    echo "FORBIDDEN";
                }
                exit;
            }
        }, 1);

        // Cache purge AJAX & direct hook (LiteSpeed, Hostinger CDN, WP Cache) - Protected (Admin only)
        add_action('wp_ajax_prontera_purge_cache', [__CLASS__, 'ajax_purge_cache']);
        add_action('init', [__CLASS__, 'handle_direct_cache_purge'], 1);

        // ─── Auto Snapshots on Options Update ───
        add_action('update_option_' . self::SPA_OPT_KEY, [__CLASS__, 'on_spa_options_updated'], 10, 3);

        // ─── Automatic Daily Backup (Cron & Daily Heartbeat) ───
        add_action('prontera_spa_daily_backup_cron', [__CLASS__, 'run_daily_auto_backup']);
        if (!wp_next_scheduled('prontera_spa_daily_backup_cron')) {
            wp_schedule_event(time(), 'daily', 'prontera_spa_daily_backup_cron');
        }
        add_action('init', [__CLASS__, 'maybe_run_daily_backup'], 20);
        add_action('init', [__CLASS__, 'maybe_restore_user_preferences'], 25);

        // Initialize sub-modules
        Koux_Catalogo_Beta::init();
        Koux_Checkout::init();
        Prontera_Videacao::init();
        Prontera_Pixelizado::init();
        Prontera_Nosotros::init();
        Prontera_Theme_Wizard::init();
        Prontera_Analytics::init();
        Prontera_Aboutme::init();
        Prontera_Admin_UI::init();
    }

    public static function plugin_activate() {
        self::ensure_default_size_charts();
        if (!wp_next_scheduled('prontera_spa_daily_backup_cron')) {
            wp_schedule_event(time(), 'daily', 'prontera_spa_daily_backup_cron');
        }
    }

    /**
     * Garantizar soporte CORS para dominios propios.
     * Evita bloqueos entre www.koux.com.ar y koux.com.ar en navegadores in-app (Instagram, TikTok, etc.)
     */
    public static function handle_cors_headers() {
        // Host canónico: www.* → dominio raíz (301). Evita orígenes distintos (CORS, pushState,
        // cookies de sesión/carrito separadas) al entrar desde Instagram, anuncios, QR, etc.
        $host = isset($_SERVER['HTTP_HOST']) ? strtolower($_SERVER['HTTP_HOST']) : '';
        $method = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET';
        if (strpos($host, 'www.') === 0 && in_array($method, ['GET', 'HEAD'], true)
            && !headers_sent() && (!defined('DOING_AJAX') || !DOING_AJAX)
            && strpos($_SERVER['REQUEST_URI'] ?? '', '/wp-admin/admin-ajax.php') === false) {
            $target_host = substr($host, 4);
            $site_host = parse_url(get_option('home'), PHP_URL_HOST);
            if ($target_host === 'koux.com.ar' || $target_host === 'prontera.com.ar' || ($site_host && strtolower($site_host) === $target_host)) {
                header('Location: https://' . $target_host . ($_SERVER['REQUEST_URI'] ?? '/'), true, 301);
                header('Cache-Control: public, max-age=3600');
                exit;
            }
        }
        if (!empty($_SERVER['HTTP_ORIGIN'])) {
            $origin = $_SERVER['HTTP_ORIGIN'];
            $parsed = parse_url($origin, PHP_URL_HOST);
            if ($parsed && (
                $parsed === 'koux.com.ar' ||
                $parsed === 'www.koux.com.ar' ||
                $parsed === 'prontera.com.ar' ||
                $parsed === 'www.prontera.com.ar' ||
                strpos($parsed, 'koux') !== false ||
                strpos($parsed, 'prontera') !== false
            )) {
                if (!headers_sent()) {
                    header("Access-Control-Allow-Origin: " . $origin);
                    header("Access-Control-Allow-Credentials: true");
                    header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
                    header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, Origin, Accept");
                }
                if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
                    status_header(200);
                    exit;
                }
            }
        }
    }

    /**
     * Auto-restauración de preferencias del usuario si fueron reseteadas
     * involuntariamente por guardados anteriores de sub-pestañas.
     */
    public static function maybe_restore_user_preferences() {
        $flag = get_option('prontera_spa_pref_restored_glass_20261024', false);
        if ($flag) return;

        $opts = get_option(self::SPA_OPT_KEY, []);
        if (is_array($opts)) {
            $changed = false;
            // Si la tipografía se había caído al default 'Inter', restaurar 'Montserrat'
            if (empty($opts['catalogo_beta_font_family']) || $opts['catalogo_beta_font_family'] === 'Inter') {
                $opts['catalogo_beta_font_family'] = 'Montserrat';
                $changed = true;
            }

            // Restaurar Glass Transparency si el fondo del header quedó como negro plano o color sólido opaco
            $bg_static = trim($opts['catalogo_beta_header_bg_static'] ?? '');
            if (empty($bg_static) || in_array(strtolower($bg_static), ['#0a0a0a', '#111827', '#000000', '#000', '#030712', 'rgb(10,10,10)', 'rgb(0,0,0)'], true)) {
                $opts['catalogo_beta_header_bg_static'] = 'linear-gradient(180deg, rgba(10, 10, 10, 0.85) 0%, rgba(10, 10, 10, 0.35) 70%, rgba(10, 10, 10, 0) 100%)';
                $opts['catalogo_beta_header_blur_static'] = 16;
                $changed = true;
            }

            $bg_scrolled = trim($opts['catalogo_beta_header_bg_scrolled'] ?? '');
            if (empty($bg_scrolled) || in_array(strtolower($bg_scrolled), ['#0a0a0a', '#111827', '#000000', '#000', '#030712'], true)) {
                $opts['catalogo_beta_header_bg_scrolled'] = 'rgba(10, 10, 10, 0.88)';
                $opts['catalogo_beta_header_blur_scrolled'] = 20;
                $changed = true;
            }

            if ($changed) {
                self::$is_restoring_snapshot = true;
                update_option(self::SPA_OPT_KEY, $opts);
                self::$is_restoring_snapshot = false;
            }
        }
        update_option('prontera_spa_pref_restored_glass_20261024', true);
    }

    public static function admin_menu() {
        $cap = self::get_admin_cap();

        // Menú principal único: Prontera SPA (Sin submenús repetitivos y fragmentados en WP)
        add_menu_page(
            'Prontera SPA',
            'Prontera SPA',
            $cap,
            'prontera-spa',
            [__CLASS__, 'render_spa_page'],
            'dashicons-admin-appearance',
            29
        );
    }

    public static function render_spa_header_page() {
        self::render_spa_page('header');
    }

    public static function render_spa_home_page() {
        self::render_spa_page('home');
    }

    public static function render_spa_pricing_page() {
        self::render_spa_page('pricing');
    }

    public static function render_spa_design_page() {
        self::render_spa_page('design');
    }

    public static function render_spa_footer_page() {
        self::render_spa_page('footer');
    }

    public static function render_spa_checkout_page() {
        $sub = sanitize_text_field($_GET['sub'] ?? 'checkout');
        self::render_spa_page('checkout', $sub);
    }

    public static function render_spa_experiencia_page() {
        $sub = sanitize_text_field($_GET['sub'] ?? 'videacao');
        self::render_spa_page('experiencia', $sub);
    }

    public static function render_spa_sistema_page() {
        $sub = sanitize_text_field($_GET['sub'] ?? 'themewizard');
        self::render_spa_page('sistema', $sub);
    }

    // ─── Envoltorios de Retrocompatibilidad (Legacy Wrappers) ───
    public static function render_spa_analytics_page() {
        self::render_spa_page('sistema', 'analytics');
    }

    public static function render_spa_categories_page() {
        self::render_spa_page('header', 'categories');
    }

    public static function render_spa_logo_page() {
        self::render_spa_page('header', 'logo');
    }

    public static function render_spa_sizechart_page() {
        self::render_spa_page('checkout', 'sizechart');
    }

    public static function render_spa_wholesale_page() {
        self::render_spa_page('checkout', 'wholesale');
    }

    public static function render_spa_videacao_page() {
        self::render_spa_page('experiencia', 'videacao');
    }

    public static function render_spa_pixelizado_page() {
        self::render_spa_page('experiencia', 'pixelizado');
    }

    public static function render_spa_nosotros_page() {
        self::render_spa_page('experiencia', 'nosotros');
    }

    public static function render_spa_themewizard_page() {
        self::render_spa_page('sistema', 'themewizard');
    }

    public static function render_spa_backup_page() {
        self::render_spa_page('sistema', 'backup');
    }

    public static function enqueue_admin_media($hook) {
        if (is_admin() && is_string($hook) && strpos($hook, 'prontera-spa') !== false && function_exists('wp_enqueue_media')) {
            wp_enqueue_media();
        }
    }

    public static function register_settings() {
        register_setting(self::SPA_OPT_GROUP, self::SPA_OPT_KEY, [
            'type' => 'array',
            'sanitize_callback' => [__CLASS__, 'sanitize_spa_options'],
            'default' => self::default_spa_options(),
        ]);
        // NOTA: koux_wc_sync_options es propiedad de koux-flexible-link.
        // No se registra aquí para evitar conflictos de doble sanitización.
    }

    public static function default_size_chart_coords_fem() {
        return [
            'busto'   => ['type' => 'ellipse', 'cx' => 92.5, 'cy' => 66.0,  'rx' => 28.0, 'ry' => 10.0, 'label' => 'Contorno Busto', 'text_y' => 60.0],
            'cintura' => ['type' => 'ellipse', 'cx' => 92.5, 'cy' => 86.0,  'rx' => 24.0, 'ry' => 8.0,  'label' => 'Cont. Cintura',  'text_y' => 83.0],
            'cadera'  => ['type' => 'ellipse', 'cx' => 92.5, 'cy' => 118.0, 'rx' => 31.0, 'ry' => 8.0,  'label' => 'Cont. Cadera',   'text_y' => 115.0],
            'espalda' => ['type' => 'line',    'x1' => 60.0, 'y1' => 44.0,  'x2' => 125.0, 'y2' => 44.0, 'label' => 'Espalda',       'text_y' => 41.0],
            'mangas'  => ['type' => 'line',    'x1' => 34.0, 'y1' => 46.0,  'x2' => 24.0,  'y2' => 164.0, 'label' => 'Largo Manga',  'text_x' => 16.0, 'text_y' => 106.0],
            'prenda'  => ['type' => 'line',    'x1' => 153.0, 'y1' => 16.0, 'x2' => 153.0, 'y2' => 124.0, 'label' => 'Largo Prenda', 'text_x' => 160.0, 'text_y' => 72.0],
        ];
    }

    public static function default_size_chart_coords_masc() {
        return [
            'hombros' => ['type' => 'line', 'x1' => 92.0,  'y1' => 72.0,  'x2' => 258.0, 'y2' => 72.0,  'label' => 'Hombros / Espalda', 'text_y' => 66.0],
            'espalda' => ['type' => 'line', 'x1' => 122.0, 'y1' => 120.0, 'x2' => 228.0, 'y2' => 120.0, 'label' => 'Espalda',           'text_y' => 116.0],
            'mangas'  => ['type' => 'line', 'x1' => 315.0, 'y1' => 82.0,  'x2' => 325.0, 'y2' => 242.0, 'label' => 'Largo Mangas',      'text_x' => 332.0, 'text_y' => 162.0],
            'prenda'  => ['type' => 'line', 'x1' => 175.0, 'y1' => 36.0,  'x2' => 175.0, 'y2' => 255.0, 'label' => 'Largo Prenda',      'text_x' => 186.0, 'text_y' => 150.0],
            'cadera'  => ['type' => 'line', 'x1' => 120.0, 'y1' => 266.0, 'x2' => 230.0, 'y2' => 266.0, 'label' => 'Contorno Cadera',  'text_y' => 282.0],
        ];
    }

    public static function get_spa_options() {
        $spa_defaults = self::default_spa_options();
        if (class_exists('Prontera_Admin_UI') && method_exists('Prontera_Admin_UI', 'default_options')) {
            $spa_defaults = array_merge($spa_defaults, Prontera_Admin_UI::default_options());
        }
        if (class_exists('Koux_Catalogo_Beta') && method_exists('Koux_Catalogo_Beta', 'default_options')) {
            $spa_defaults = array_merge($spa_defaults, Koux_Catalogo_Beta::default_options());
        }
        $existing_sync = get_option('koux_wc_sync_options', []);
        $existing_spa  = get_option(self::SPA_OPT_KEY, []);
        return array_merge(
            $spa_defaults,
            is_array($existing_sync) ? $existing_sync : [],
            is_array($existing_spa) ? $existing_spa : []
        );
    }

    public static function default_spa_options() {
        return [
            'pricing_cash_label'         => 'en efectivo',
            'pricing_installment_prefix' => 'pagos de',
            'pricing_total_prefix'       => '(',
            'pricing_total_suffix'       => ')',
            'pricing_cash_color'         => '#a8f0c6',
            'pricing_installment_color'  => '#FFD700',
            'pricing_text_color'         => '#ffffff',
            'wholesale_enabled'          => true,
            'wholesale_slug'             => 'mayorista',
            'wholesale_discount_percent' => 20,
            'wholesale_label'            => 'Precio mayorista',
            'wholesale_price_color'      => '#00d4aa',
            'wholesale_menu_items'       => '',
            'wholesale_banner_enabled'   => true,
            'wholesale_banner_title'     => 'Portal Mayorista KOUX',
            'wholesale_banner_btn_text'  => 'Contactar Ventas Mayoristas',
            'wholesale_banner_btn_url'   => 'https://wa.me/5491123456789',
            'wholesale_banner_discount_text' => '20% OFF en Todo el Catálogo',
            'wholesale_advisor_header_btn'   => true,
            'wholesale_advisor_text'         => 'Asesor Mayorista',
            'wholesale_advisor_display'      => 'icon_text',
            'wholesale_advisor_icon'         => 'whatsapp',
            'wholesale_advisor_url'          => 'https://wa.me/5491123456789?text=Hola%20quiero%20hacer%20un%20pedido%20mayorista',
            'wholesale_advisor_bg_color'     => '#00d4aa',
            'wholesale_advisor_text_color'   => '#0a0a0a',
            'size_chart_urls'              => [],
            'size_chart_button_text'       => '📐 Tabla de Talles',
            'size_chart_button_text_color'  => '#000000',
            'size_chart_button_bg_color'    => '#eeee22',
            'size_chart_coords_fem'        => self::default_size_chart_coords_fem(),
            'size_chart_coords_masc'       => self::default_size_chart_coords_masc(),
            'koux_checkout_theme'          => 'dark',
            'koux_checkout_accent_color'     => '#a8f0c6',
            'koux_checkout_trust_badges'     => true,
            'koux_checkout_transfer_label'   => 'Transferencia Bancaria',
            'koux_checkout_transfer_desc'    => 'Precio especial por pago directo. Acreditación en 24hs.',
            'koux_checkout_mp_label'         => 'Tarjeta de Crédito / Débito',
            'koux_checkout_mp_desc'          => 'Todas las tarjetas. Hasta 6 cuotas sin interés.',
            'videacao_slides'                => Prontera_Videacao::default_slides(),
            'pixelizado_title'               => 'Galería de Fotos & Videos',
            'pixelizado_subtitle'            => 'Colección Exclusiva',
            'pixelizado_items'               => Prontera_Pixelizado::default_items(),
        ];
    }

    public static function sanitize_spa_options($input) {
        // BYPASS DEFENSIVO: Si estamos restaurando un snapshot/backup legítimo o importando JSON,
        // no procesar como formulario web parcial: sanitizar de forma limpia y preservar intacto.
        if (self::$is_restoring_snapshot && is_array($input)) {
            return $input;
        }

        $merged_input = is_array($input) ? $input : [];
        if (empty($merged_input) && isset($_POST['prontera_spa_options']) && is_array($_POST['prontera_spa_options'])) {
            $merged_input = wp_unslash($_POST['prontera_spa_options']);
        }

        $existing = self::get_spa_options();
        $clean    = $existing;

        // Preservar o actualizar credenciales de sincronización
        $existing_sync = get_option('koux_wc_sync_options', []);
        if (!is_array($existing_sync)) $existing_sync = [];

        if (!empty($merged_input['api_key'])) {
            $clean['api_key'] = sanitize_text_field(trim($merged_input['api_key']));
        } elseif (!empty($existing_sync['api_key'])) {
            $clean['api_key'] = $existing_sync['api_key'];
        }

        if (!empty($merged_input['api_secret'])) {
            $clean['api_secret'] = sanitize_text_field(trim($merged_input['api_secret']));
        } elseif (!empty($existing_sync['api_secret'])) {
            $clean['api_secret'] = $existing_sync['api_secret'];
        }

        if (!empty($merged_input['max_skew_seconds'])) {
            $clean['max_skew_seconds'] = intval($merged_input['max_skew_seconds']);
        } elseif (!empty($existing_sync['max_skew_seconds'])) {
            $clean['max_skew_seconds'] = $existing_sync['max_skew_seconds'];
        }

        if (class_exists('Koux_Catalogo_Beta') && method_exists('Koux_Catalogo_Beta', 'sanitize_into')) {
            Koux_Catalogo_Beta::sanitize_into($clean, $merged_input);
        }
        if (class_exists('Koux_Checkout') && method_exists('Koux_Checkout', 'sanitize_into')) {
            Koux_Checkout::sanitize_into($clean, $merged_input);
        }
        if (class_exists('Prontera_Nosotros') && method_exists('Prontera_Nosotros', 'sanitize_into')) {
            Prontera_Nosotros::sanitize_into($clean, $merged_input);
        }
        if (class_exists('Prontera_Admin_UI') && method_exists('Prontera_Admin_UI', 'sanitize_into')) {
            Prontera_Admin_UI::sanitize_into($clean, $merged_input);
        }

        if (isset($merged_input['videacao_instances']) && is_array($merged_input['videacao_instances'])) {
            $existing_v_inst = $existing['videacao_instances'] ?? [];
            if (!is_array($existing_v_inst)) $existing_v_inst = [];

            foreach ($merged_input['videacao_instances'] as $inst_id => $inst_data) {
                $inst_id = sanitize_key($inst_id);
                if (empty($inst_id)) continue;

                $v_title = sanitize_text_field($inst_data['title'] ?? 'Galería de Videos');
                $slides = [];
                if (!empty($inst_data['slides']) && is_array($inst_data['slides'])) {
                    foreach ($inst_data['slides'] as $s) {
                        if (!is_array($s)) continue;
                        $slides[] = [
                            'active'      => !empty($s['active']),
                            'label'       => sanitize_text_field($s['label'] ?? ''),
                            'title'       => sanitize_text_field($s['title'] ?? ''),
                            'info'        => sanitize_text_field($s['info'] ?? ''),
                            'button_text' => sanitize_text_field($s['button_text'] ?? 'Ver Completo'),
                            'bgVideo'     => esc_url_raw($s['bgVideo'] ?? ''),
                            'fullVideo'   => esc_url_raw($s['fullVideo'] ?? ''),
                        ];
                    }
                }

                $existing_v_inst[$inst_id] = [
                    'id'                  => $inst_id,
                    'title'               => $v_title,
                    'slides'              => $slides,
                    'slider_height'       => sanitize_text_field($inst_data['slider_height'] ?? '100vh'),
                    'container_width'     => sanitize_text_field($inst_data['container_width'] ?? 'full'),
                    'content_position'    => sanitize_text_field($inst_data['content_position'] ?? 'centered'),
                    'behind_header'       => !empty($inst_data['behind_header']) || (($inst_data['content_position'] ?? '') === 'behind_header'),
                    'text_align'          => sanitize_text_field($inst_data['text_align'] ?? 'left'),
                    'content_align_h'     => sanitize_text_field($inst_data['content_align_h'] ?? 'left'),
                    'show_cta_button'     => !empty($inst_data['show_cta_button']),
                    'cta_align'           => sanitize_text_field($inst_data['cta_align'] ?? 'inherit'),
                    'cta_open_mode'       => sanitize_text_field($inst_data['cta_open_mode'] ?? 'modal'),
                    'title_color'         => sanitize_hex_color($inst_data['title_color'] ?? '#ffffff') ?: '#ffffff',
                    'show_counter'        => !empty($inst_data['show_counter']),
                    'counter_style'       => sanitize_text_field($inst_data['counter_style'] ?? 'dash_three'),
                    'show_next_arrow'     => !empty($inst_data['show_next_arrow']),
                    'bg_overlay_opacity'  => intval($inst_data['bg_overlay_opacity'] ?? 35),
                    'nav_style'           => sanitize_text_field($inst_data['nav_style'] ?? 'glass'),
                    'nav_color'           => sanitize_hex_color($inst_data['nav_color'] ?? '#00d4aa') ?: '#00d4aa',
                    'nav_hover_color'     => sanitize_hex_color($inst_data['nav_hover_color'] ?? '#ffffff') ?: '#ffffff',
                    'title_font'          => sanitize_text_field($inst_data['title_font'] ?? 'Averia Serif Libre, serif'),
                    'title_size'          => sanitize_text_field($inst_data['title_size'] ?? '48px'),
                    'label_font'          => sanitize_text_field($inst_data['label_font'] ?? "'Montserrat', sans-serif"),
                    'label_size'          => sanitize_text_field($inst_data['label_size'] ?? '12px'),
                    'label_underline'     => !empty($inst_data['label_underline']),
                    'info_font'           => sanitize_text_field($inst_data['info_font'] ?? "'Montserrat', sans-serif"),
                    'cta_style'           => sanitize_text_field($inst_data['cta_style'] ?? 'solid_pill'),
                    'cta_bg'              => sanitize_hex_color($inst_data['cta_bg'] ?? '#00d4aa') ?: '#00d4aa',
                    'cta_color'           => sanitize_hex_color($inst_data['cta_color'] ?? '#0b0c18') ?: '#0b0c18',
                    'cta_hover_bg'        => sanitize_hex_color($inst_data['cta_hover_bg'] ?? '#ffffff') ?: '#ffffff',
                    'cta_hover_color'     => sanitize_hex_color($inst_data['cta_hover_color'] ?? '#0b0c18') ?: '#0b0c18',
                    'cta_radius'          => sanitize_text_field($inst_data['cta_radius'] ?? '30px'),
                    'text_animation'      => sanitize_text_field($inst_data['text_animation'] ?? 'typewriter'),
                ];

                if ($inst_id === 'default') {
                    $clean['videacao_slides'] = $slides;
                }
            }
            $clean['videacao_instances'] = $existing_v_inst;
        } elseif (isset($input['videacao_slides']) && is_array($input['videacao_slides'])) {
            $clean_v = [];
            foreach ($input['videacao_slides'] as $s) {
                if (!is_array($s)) continue;
                $clean_v[] = [
                    'active'      => !empty($s['active']),
                    'label'       => sanitize_text_field($s['label'] ?? ''),
                    'title'       => sanitize_text_field($s['title'] ?? ''),
                    'info'        => sanitize_text_field($s['info'] ?? ''),
                    'button_text' => sanitize_text_field($s['button_text'] ?? 'Ver Completo'),
                    'bgVideo'     => esc_url_raw($s['bgVideo'] ?? ''),
                    'fullVideo'   => esc_url_raw($s['fullVideo'] ?? ''),
                ];
            }
            $clean['videacao_slides'] = $clean_v;
        }

        if (isset($merged_input['pixelizado_instances']) && is_array($merged_input['pixelizado_instances'])) {
            $existing_p_inst = $existing['pixelizado_instances'] ?? [];
            if (!is_array($existing_p_inst)) $existing_p_inst = [];

            foreach ($merged_input['pixelizado_instances'] as $inst_id => $inst_data) {
                $inst_id = sanitize_key($inst_id);
                if (empty($inst_id)) continue;

                $p_title    = sanitize_text_field($inst_data['title'] ?? 'Galería de Fotos & Videos');
                $p_subtitle = sanitize_text_field($inst_data['subtitle'] ?? '');

                $items = [];
                if (!empty($inst_data['items']) && is_array($inst_data['items'])) {
                    foreach ($inst_data['items'] as $it) {
                        if (!is_array($it)) continue;
                        $items[] = [
                            'active'      => !empty($it['active']),
                            'type'        => in_array($it['type'] ?? '', ['image', 'video'], true) ? $it['type'] : 'image',
                            'videoMode'   => in_array($it['videoMode'] ?? '', ['hover', 'autoplay'], true) ? $it['videoMode'] : 'hover',
                            'title'       => sanitize_text_field($it['title'] ?? ''),
                            'description' => sanitize_text_field($it['description'] ?? ''),
                            'src'         => esc_url_raw($it['src'] ?? ''),
                            'fullSrc'     => esc_url_raw($it['fullSrc'] ?? ''),
                        ];
                    }
                }

                $existing_p_inst[$inst_id] = [
                    'id'              => $inst_id,
                    'title'           => $p_title,
                    'subtitle'        => $p_subtitle,
                    'hide_title'      => !empty($inst_data['hide_title']),
                    'items'           => $items,
                    'layout'          => sanitize_text_field($inst_data['layout'] ?? 'grid'),
                    'columns'         => sanitize_text_field($inst_data['columns'] ?? '3'),
                    'aspect_ratio'    => sanitize_text_field($inst_data['aspect_ratio'] ?? 'auto'),
                    'container_width' => sanitize_text_field($inst_data['container_width'] ?? 'full'),
                    'title_font'      => sanitize_text_field($inst_data['title_font'] ?? 'Montserrat, sans-serif'),
                    'title_size'      => sanitize_text_field($inst_data['title_size'] ?? '28px'),
                    'btn_style'       => sanitize_text_field($inst_data['btn_style'] ?? 'solid'),
                    'btn_bg'          => sanitize_hex_color($inst_data['btn_bg'] ?? '#00d4aa') ?: '#00d4aa',
                    'btn_color'       => sanitize_hex_color($inst_data['btn_color'] ?? '#0b0c18') ?: '#0b0c18',
                    'btn_hover_bg'    => sanitize_hex_color($inst_data['btn_hover_bg'] ?? '#059669') ?: '#059669',
                    'btn_hover_color' => sanitize_hex_color($inst_data['btn_hover_color'] ?? '#ffffff') ?: '#ffffff',
                    'btn_radius'      => sanitize_text_field($inst_data['btn_radius'] ?? '8px'),
                ];

                if ($inst_id === 'default') {
                    $clean['pixelizado_title']    = $p_title;
                    $clean['pixelizado_subtitle'] = $p_subtitle;
                    $clean['pixelizado_items']    = $items;
                }
            }
            $clean['pixelizado_instances'] = $existing_p_inst;
        } else {
            if (isset($input['pixelizado_title'])) {
                $clean['pixelizado_title']    = sanitize_text_field($input['pixelizado_title']);
                $clean['pixelizado_subtitle'] = sanitize_text_field($input['pixelizado_subtitle'] ?? '');
            }

            if (isset($input['pixelizado_items']) && is_array($input['pixelizado_items'])) {
                $clean_p = [];
                foreach ($input['pixelizado_items'] as $it) {
                    if (!is_array($it)) continue;
                    $clean_p[] = [
                        'active'      => !empty($it['active']),
                        'type'        => in_array($it['type'] ?? '', ['image', 'video'], true) ? $it['type'] : 'image',
                        'videoMode'   => in_array($it['videoMode'] ?? '', ['hover', 'autoplay'], true) ? $it['videoMode'] : 'hover',
                        'title'       => sanitize_text_field($it['title'] ?? ''),
                        'description' => sanitize_text_field($it['description'] ?? ''),
                        'src'         => esc_url_raw($it['src'] ?? ''),
                        'fullSrc'     => esc_url_raw($it['fullSrc'] ?? ''),
                    ];
                }
                $clean['pixelizado_items'] = $clean_p;
            }
        }

        if (class_exists('Prontera_Nosotros') && method_exists('Prontera_Nosotros', 'sanitize_into')) {
            Prontera_Nosotros::sanitize_into($clean, $merged_input);
        }

        if (isset($input['pricing_cash_label'])) {
            $clean['pricing_cash_label']         = sanitize_text_field($input['pricing_cash_label']);
            $clean['pricing_installment_prefix'] = sanitize_text_field($input['pricing_installment_prefix'] ?? 'pagos de');
            $clean['pricing_total_prefix']       = sanitize_text_field($input['pricing_total_prefix'] ?? '(');
            $clean['pricing_total_suffix']       = sanitize_text_field($input['pricing_total_suffix'] ?? ')');
            $clean['pricing_cash_color']         = sanitize_hex_color($input['pricing_cash_color'] ?? '#a8f0c6') ?: '#a8f0c6';
            $clean['pricing_installment_color']  = sanitize_hex_color($input['pricing_installment_color'] ?? '#FFD700') ?: '#FFD700';
            $clean['pricing_text_color']         = sanitize_hex_color($input['pricing_text_color'] ?? '#ffffff') ?: '#ffffff';
        }

        if (isset($input['size_chart_button_text'])) {
            $clean['size_chart_button_text']       = sanitize_text_field($input['size_chart_button_text']);
            $clean['size_chart_button_text_color']  = sanitize_hex_color($input['size_chart_button_text_color'] ?? '#000000') ?: '#000000';
            $clean['size_chart_button_bg_color']    = sanitize_hex_color($input['size_chart_button_bg_color'] ?? '#eeee22') ?: '#eeee22';
            $urls = [];
            if (!empty($input['size_chart_urls']) && is_array($input['size_chart_urls'])) {
                foreach ($input['size_chart_urls'] as $cat_id => $url) {
                    $val = trim($url);
                    if (in_array($val, ['html_masculino', 'html_ramona', 'masculino', 'ramona', 'femenino', 'none'], true)) {
                        $urls[intval($cat_id)] = $val;
                    } elseif (strpos($val, '<') !== false) {
                        $urls[intval($cat_id)] = wp_kses_post($val);
                    } else {
                        $urls[intval($cat_id)] = esc_url_raw($val);
                    }
                }
            }
            $clean['size_chart_urls'] = $urls;
        }

        if (isset($input['size_chart_coords_fem'])) {
            $fem_data = $input['size_chart_coords_fem'];
            if (is_string($fem_data)) {
                $decoded = json_decode(stripslashes($fem_data), true);
                if (is_array($decoded)) $fem_data = $decoded;
            }
            if (is_array($fem_data)) {
                $sanitized_fem = [];
                foreach ($fem_data as $key => $props) {
                    if (!is_array($props)) continue;
                    $clean_props = [];
                    foreach ($props as $pk => $pv) {
                        if (is_numeric($pv)) {
                            $clean_props[sanitize_key($pk)] = floatval($pv);
                        } else {
                            $clean_props[sanitize_key($pk)] = sanitize_text_field(strval($pv));
                        }
                    }
                    $sanitized_fem[sanitize_key($key)] = $clean_props;
                }
                if (!empty($sanitized_fem)) {
                    $clean['size_chart_coords_fem'] = $sanitized_fem;
                }
            }
        }

        if (isset($input['size_chart_coords_masc'])) {
            $masc_data = $input['size_chart_coords_masc'];
            if (is_string($masc_data)) {
                $decoded = json_decode(stripslashes($masc_data), true);
                if (is_array($decoded)) $masc_data = $decoded;
            }
            if (is_array($masc_data)) {
                $sanitized_masc = [];
                foreach ($masc_data as $key => $props) {
                    if (!is_array($props)) continue;
                    $clean_props = [];
                    foreach ($props as $pk => $pv) {
                        if (is_numeric($pv)) {
                            $clean_props[sanitize_key($pk)] = floatval($pv);
                        } else {
                            $clean_props[sanitize_key($pk)] = sanitize_text_field(strval($pv));
                        }
                    }
                    $sanitized_masc[sanitize_key($key)] = $clean_props;
                }
                if (!empty($sanitized_masc)) {
                    $clean['size_chart_coords_masc'] = $sanitized_masc;
                }
            }
        }

        if (isset($input['wholesale_slug']) || isset($merged_input['wholesale_slug']) || isset($input['wholesale_discount_percent']) || isset($merged_input['wholesale_discount_percent']) || isset($input['wholesale_enabled']) || isset($merged_input['wholesale_enabled'])) {
            $src = !empty($merged_input) ? $merged_input : $input;
            $clean['wholesale_enabled']          = !empty($src['wholesale_enabled']);
            $clean['wholesale_slug']             = sanitize_title_with_dashes(trim($src['wholesale_slug'] ?? 'mayorista'));
            if (empty($clean['wholesale_slug'])) $clean['wholesale_slug'] = 'mayorista';
            $disc = intval($src['wholesale_discount_percent'] ?? 20);
            if ($disc < 0 || $disc > 100) $disc = 20;
            $clean['wholesale_discount_percent'] = $disc;
            $clean['wholesale_label']            = sanitize_text_field(trim($src['wholesale_label'] ?? 'Precio mayorista'));
            $clean['wholesale_price_color']      = sanitize_hex_color($src['wholesale_price_color'] ?? '#00d4aa') ?: '#00d4aa';
            $clean['wholesale_menu_items']       = sanitize_textarea_field($src['wholesale_menu_items'] ?? '');
            $clean['wholesale_banner_enabled']   = !empty($src['wholesale_banner_enabled']);
            $clean['wholesale_banner_title']     = sanitize_text_field(trim($src['wholesale_banner_title'] ?? 'Portal Mayorista KOUX'));
            $clean['wholesale_banner_btn_text']  = sanitize_text_field(trim($src['wholesale_banner_btn_text'] ?? 'Contactar Ventas Mayoristas'));
            $clean['wholesale_banner_btn_url']   = esc_url_raw(trim($src['wholesale_banner_btn_url'] ?? 'https://wa.me/5491123456789'));
            $clean['wholesale_banner_discount_text'] = sanitize_text_field(trim($src['wholesale_banner_discount_text'] ?? '20% OFF en Todo el Catálogo'));
            $clean['wholesale_advisor_header_btn']   = !empty($src['wholesale_advisor_header_btn']);
            $clean['wholesale_advisor_text']         = sanitize_text_field(trim($src['wholesale_advisor_text'] ?? 'Asesor Mayorista'));
            $clean['wholesale_advisor_display']      = in_array($src['wholesale_advisor_display'] ?? '', ['icon_text', 'icon_only', 'text_only'], true) ? $src['wholesale_advisor_display'] : 'icon_text';
            $clean['wholesale_advisor_icon']         = in_array($src['wholesale_advisor_icon'] ?? '', ['whatsapp', 'chat', 'support'], true) ? $src['wholesale_advisor_icon'] : 'whatsapp';
            $clean['wholesale_advisor_url']          = esc_url_raw(trim($src['wholesale_advisor_url'] ?? 'https://wa.me/5491123456789'));
            $clean['wholesale_advisor_bg_color']     = sanitize_hex_color($src['wholesale_advisor_bg_color'] ?? '#00d4aa') ?: '#00d4aa';
        }

        // ── Sincronización Automática Defensiva de Opciones Duplicadas / Compartidas ──
        if (!empty($clean['pricing_cash_color']) && empty($clean['catalogo_beta_price_color'])) {
            $clean['catalogo_beta_price_color'] = $clean['pricing_cash_color'];
        } elseif (!empty($clean['catalogo_beta_price_color']) && empty($clean['pricing_cash_color'])) {
            $clean['pricing_cash_color'] = $clean['catalogo_beta_price_color'];
        }

        if (!empty($clean['pricing_installment_color']) && empty($clean['catalogo_beta_installment_color'])) {
            $clean['catalogo_beta_installment_color'] = $clean['pricing_installment_color'];
        } elseif (!empty($clean['catalogo_beta_installment_color']) && empty($clean['pricing_installment_color'])) {
            $clean['pricing_installment_color'] = $clean['catalogo_beta_installment_color'];
        }

        // NO sobreescribir catalogo_beta_header_bg_static con catalogo_beta_header_bg (#0a0a0a).
        // Si catalogo_beta_header_bg_static no está definido pero catalogo_beta_header_bg sí, solo usar como fallback inicial.
        if (empty($clean['catalogo_beta_header_bg_static']) && !empty($clean['catalogo_beta_header_bg'])) {
            $clean['catalogo_beta_header_bg_static'] = $clean['catalogo_beta_header_bg'];
        }

        self::auto_sync_gallery_pages_and_header_nav($clean);

        return $clean;
    }

    public static function auto_sync_gallery_pages_and_header_nav(&$clean) {
        if (!is_array($clean)) return;

        $cat_cfg = $clean['catalogo_beta_category_config'] ?? [];
        if (!is_array($cat_cfg)) {
            $existing_opts = get_option('prontera_spa_options', []);
            $cat_cfg = $existing_opts['catalogo_beta_category_config'] ?? [];
        }
        if (!is_array($cat_cfg)) $cat_cfg = [];

        // 1. Videación instances (ONLY custom instances get auto WP pages; 'default' uses virtual 'prontera_galeria')
        $v_insts = $clean['videacao_instances'] ?? [];
        if (is_array($v_insts)) {
            foreach ($v_insts as $id => $v_data) {
                if (empty($id) || $id === 'default') continue;
                $title = !empty($v_data['title']) ? $v_data['title'] : ('Galería de Videos ' . ucfirst($id));
                
                $existing_p = get_page_by_path($id);
                $slug = ($existing_p && $existing_p->post_type === 'page') ? $id : 'video-' . $id;
                $page_id = self::ensure_gallery_page($title, $slug, '[prontera_galeria id="' . esc_attr($id) . '"]');

                if ($page_id) {
                    $pslug = 'page_' . $page_id;
                    if (!isset($cat_cfg[$pslug]) && !isset($cat_cfg[$id]) && !isset($cat_cfg[$slug])) {
                        $preset = $cat_cfg[$slug] ?? ($cat_cfg[$id] ?? null);
                        $cat_cfg[$pslug] = [
                            'enabled' => isset($preset['enabled']) ? (!empty($preset['enabled']) ? 1 : 0) : 1,
                            'label'   => !empty($preset['label']) ? $preset['label'] : $title,
                            'order'   => isset($preset['order']) ? intval($preset['order']) : 50,
                        ];
                    }
                }
            }
        }

        // 2. Pixelizado instances (ONLY custom instances get auto WP pages; 'default' uses virtual 'prontera_fotos')
        $p_insts = $clean['pixelizado_instances'] ?? [];
        if (is_array($p_insts)) {
            foreach ($p_insts as $id => $p_data) {
                if (empty($id) || $id === 'default') continue;
                $title = !empty($p_data['title']) ? $p_data['title'] : ('Galería de Fotos ' . ucfirst($id));

                $existing_p = get_page_by_path($id);
                $slug = ($existing_p && $existing_p->post_type === 'page') ? $id : 'foto-' . $id;
                $page_id = self::ensure_gallery_page($title, $slug, '[prontera_fotos id="' . esc_attr($id) . '"]');

                if ($page_id) {
                    $pslug = 'page_' . $page_id;
                    if (!isset($cat_cfg[$pslug]) && !isset($cat_cfg[$id]) && !isset($cat_cfg[$slug])) {
                        $preset = $cat_cfg[$slug] ?? ($cat_cfg[$id] ?? null);
                        $cat_cfg[$pslug] = [
                            'enabled' => isset($preset['enabled']) ? (!empty($preset['enabled']) ? 1 : 0) : 1,
                            'label'   => !empty($preset['label']) ? $preset['label'] : $title,
                            'order'   => isset($preset['order']) ? intval($preset['order']) : 55,
                        ];
                    }
                }
            }
        }

        // 3. Nosotros instances (ONLY custom instances get auto WP pages; 'default' uses virtual 'prontera_nosotros')
        $n_insts = $clean['nosotros_instances'] ?? [];
        if (is_array($n_insts)) {
            foreach ($n_insts as $id => $n_data) {
                if (empty($id) || $id === 'default') continue;
                $title = !empty($n_data['title']) ? $n_data['title'] : ('Nosotros ' . ucfirst($id));

                $existing_p = get_page_by_path($id);
                $slug = ($existing_p && $existing_p->post_type === 'page') ? $id : 'nosotros-' . $id;
                $page_id = self::ensure_gallery_page($title, $slug, '[prontera_nosotros id="' . esc_attr($id) . '"]');

                if ($page_id) {
                    $pslug = 'page_' . $page_id;
                    if (!isset($cat_cfg[$pslug]) && !isset($cat_cfg[$id]) && !isset($cat_cfg[$slug])) {
                        $preset = $cat_cfg[$slug] ?? ($cat_cfg[$id] ?? null);
                        $cat_cfg[$pslug] = [
                            'enabled' => isset($preset['enabled']) ? (!empty($preset['enabled']) ? 1 : 0) : 1,
                            'label'   => !empty($preset['label']) ? $preset['label'] : $title,
                            'order'   => isset($preset['order']) ? intval($preset['order']) : 58,
                        ];
                    }
                }
            }
        }

        // Default virtual modules: ONLY set if not present at all. NEVER overwrite user's enabled toggle!
        if (!isset($cat_cfg['prontera_galeria'])) {
            $cat_cfg['prontera_galeria'] = ['enabled' => 0, 'label' => '🎥 Galería Videos', 'order' => 90];
        }

        if (!isset($cat_cfg['prontera_fotos'])) {
            $cat_cfg['prontera_fotos'] = ['enabled' => 0, 'label' => '📸 Galería Fotos', 'order' => 91];
        }

        if (!isset($cat_cfg['prontera_nosotros'])) {
            $cat_cfg['prontera_nosotros'] = ['enabled' => 0, 'label' => 'Nosotros', 'order' => 92];
        } else {
            if (isset($cat_cfg['prontera_nosotros']['label'])) {
                $cat_cfg['prontera_nosotros']['label'] = trim(str_replace(['👥', '  '], ['', ' '], $cat_cfg['prontera_nosotros']['label']));
            }
        }

        // 4. About Me page (Daniela Calcagno) - Only sync if explicitly enabled in category config
        if (class_exists('Prontera_Aboutme')) {
            if (!empty($cat_cfg['aboutme']['enabled']) || !empty($cat_cfg['prontera_aboutme']['enabled'])) {
                $ab_page_id = Prontera_Aboutme::ensure_wp_page();
                if ($ab_page_id) {
                    $ab_pslug = 'page_' . $ab_page_id;
                    if (!isset($cat_cfg[$ab_pslug]) && !isset($cat_cfg['aboutme']) && !isset($cat_cfg['prontera_aboutme'])) {
                        $ab_preset = $cat_cfg['aboutme'] ?? ($cat_cfg['prontera_aboutme'] ?? null);
                        $cat_cfg[$ab_pslug] = [
                            'enabled' => isset($ab_preset['enabled']) ? (!empty($ab_preset['enabled']) ? 1 : 0) : 1,
                            'label'   => !empty($ab_preset['label']) ? $ab_preset['label'] : 'aboutme',
                            'order'   => isset($ab_preset['order']) ? intval($ab_preset['order']) : 60,
                        ];
                    }
                }
            }
        }

        $clean['catalogo_beta_category_config'] = $cat_cfg;
    }

    private static function ensure_gallery_page($title, $slug, $shortcode) {
        $existing = get_page_by_path($slug);
        if (!$existing && (strpos($slug, 'video-') === 0 || strpos($slug, 'foto-') === 0 || strpos($slug, 'nosotros-') === 0)) {
            $alt_slug = substr($slug, strpos($slug, '-') + 1);
            $existing = get_page_by_path($alt_slug);
        }
        if ($existing && $existing->post_type === 'page') {
            if (strpos($existing->post_content, $shortcode) === false) {
                wp_update_post([
                    'ID'           => $existing->ID,
                    'post_content' => $shortcode,
                ]);
            }
            return $existing->ID;
        }

        $query = new WP_Query([
            'post_type'      => 'page',
            'post_status'    => 'publish',
            's'              => $shortcode,
            'posts_per_page' => 1,
        ]);
        if (!empty($query->posts)) {
            return $query->posts[0]->ID;
        }

        $page_id = wp_insert_post([
            'post_title'   => $title,
            'post_name'    => $slug,
            'post_content' => $shortcode,
            'post_status'  => 'publish',
            'post_type'    => 'page',
        ]);

        return is_wp_error($page_id) ? 0 : $page_id;
    }

    public static function render_spa_page($tab = null, $subtab = null) {
        if (!self::can_manage()) {
            wp_die('No autorizado.');
        }

        if (function_exists('wp_enqueue_media')) {
            wp_enqueue_media();
        }

        $import_message = '';
        $import_status  = '';
        if (!empty($_POST['prontera_spa_import_action']) && check_admin_referer('prontera_spa_import_nonce')) {
            $raw_json = trim(stripslashes($_POST['prontera_backup_json'] ?? ''));
            if (!empty($raw_json)) {
                $decoded = json_decode($raw_json, true);
                if (is_array($decoded)) {
                    $spa_data = null;
                    $sync_data = null;

                    if (isset($decoded['prontera_spa_options']) && is_array($decoded['prontera_spa_options'])) {
                        $spa_data = $decoded['prontera_spa_options'];
                    }
                    if (isset($decoded['koux_wc_sync_options']) && is_array($decoded['koux_wc_sync_options'])) {
                        $sync_data = $decoded['koux_wc_sync_options'];
                    }
                    if (isset($decoded['koux_price_sync_options']) && is_array($decoded['koux_price_sync_options'])) {
                        update_option('koux_price_sync_options', $decoded['koux_price_sync_options']);
                    }
                    if (isset($decoded['koux_size_chart_category_map']) && is_array($decoded['koux_size_chart_category_map'])) {
                        update_option('koux_size_chart_category_map', $decoded['koux_size_chart_category_map']);
                    }
                    if (isset($decoded['prontera_analytics_options']) && is_array($decoded['prontera_analytics_options'])) {
                        update_option('prontera_analytics_options', $decoded['prontera_analytics_options']);
                    }

                    if (!$spa_data && !$sync_data) {
                        unset($decoded['_meta']);
                        $spa_data = $decoded;
                        $sync_data = $decoded;
                    }

                    // Excluir claves API y credenciales del sistema para no sobreescribir la seguridad del sitio
                    if (is_array($spa_data)) {
                        unset($spa_data['api_key'], $spa_data['api_secret'], $spa_data['max_skew_seconds']);
                    }
                    if (is_array($sync_data)) {
                        unset($sync_data['api_key'], $sync_data['api_secret'], $sync_data['max_skew_seconds']);
                    }

                    if ($spa_data) {
                        self::$is_restoring_snapshot = true;
                        $sanitized = is_array($spa_data) ? $spa_data : self::sanitize_spa_options($spa_data);
                        update_option(self::SPA_OPT_KEY, $sanitized);
                        self::$is_restoring_snapshot = false;
                        if ($sync_data && is_array($sync_data)) {
                            $existing_sync = get_option('koux_wc_sync_options', []);
                            if (is_array($existing_sync)) {
                                if (!empty($existing_sync['api_key'])) $sync_data['api_key'] = $existing_sync['api_key'];
                                if (!empty($existing_sync['api_secret'])) $sync_data['api_secret'] = $existing_sync['api_secret'];
                                if (!empty($existing_sync['max_skew_seconds'])) $sync_data['max_skew_seconds'] = $existing_sync['max_skew_seconds'];
                            }
                            update_option('koux_wc_sync_options', $sync_data);
                        }
                        self::purge_all_cache();
                        $import_message = '¡Backup restaurado con éxito! Se aplicaron todos los parámetros (Catálogo, Checkout, Diseños, Talles y Precios) sin alterar credenciales API.';
                        $import_status  = 'success';
                    } else {
                        $import_message = 'El JSON ingresado no contiene datos válidos de configuración.';
                        $import_status  = 'error';
                    }
                } else {
                    $import_message = 'Error al procesar el JSON: Formato o sintaxis inválida.';
                    $import_status  = 'error';
                }
            }
        }

        // Handle Restore Snapshot Action
        if (!empty($_POST['prontera_restore_snapshot_action']) && check_admin_referer('prontera_restore_snapshot_nonce')) {
            $snap_id = sanitize_key($_POST['prontera_restore_snapshot_id'] ?? '');
            if (!empty($snap_id)) {
                $history = get_option('prontera_spa_backups_history', []);
                $target_snap = null;
                if (is_array($history)) {
                    foreach ($history as $s) {
                        if (isset($s['id']) && $s['id'] === $snap_id) {
                            $target_snap = $s;
                            break;
                        }
                    }
                }

                if ($target_snap && !empty($target_snap['spa_options'])) {
                    // 1. Restaurar prontera_spa_options
                    $restored_opts = $target_snap['spa_options'];
                    $existing_opts = get_option(self::SPA_OPT_KEY, []);
                    if (!empty($existing_opts['api_key'])) {
                        $restored_opts['api_key'] = $existing_opts['api_key'];
                    }
                    if (!empty($existing_opts['api_secret'])) {
                        $restored_opts['api_secret'] = $existing_opts['api_secret'];
                    }
                    if (!empty($existing_opts['max_skew_seconds'])) {
                        $restored_opts['max_skew_seconds'] = $existing_opts['max_skew_seconds'];
                    }
                    self::$is_restoring_snapshot = true;
                    update_option(self::SPA_OPT_KEY, $restored_opts);
                    self::$is_restoring_snapshot = false;

                    // 2. Restaurar koux_wc_sync_options
                    if (isset($target_snap['koux_wc_sync_options']) && is_array($target_snap['koux_wc_sync_options'])) {
                        $restored_sync = $target_snap['koux_wc_sync_options'];
                        $existing_sync = get_option('koux_wc_sync_options', []);
                        if (is_array($existing_sync)) {
                            if (!empty($existing_sync['api_key'])) $restored_sync['api_key'] = $existing_sync['api_key'];
                            if (!empty($existing_sync['api_secret'])) $restored_sync['api_secret'] = $existing_sync['api_secret'];
                            if (!empty($existing_sync['max_skew_seconds'])) $restored_sync['max_skew_seconds'] = $existing_sync['max_skew_seconds'];
                        }
                        update_option('koux_wc_sync_options', $restored_sync);
                    }

                    // 3. Restaurar koux_price_sync_options
                    if (isset($target_snap['koux_price_sync_options']) && is_array($target_snap['koux_price_sync_options'])) {
                        update_option('koux_price_sync_options', $target_snap['koux_price_sync_options']);
                    }

                    // 4. Restaurar koux_size_chart_category_map
                    if (isset($target_snap['koux_size_chart_category_map']) && is_array($target_snap['koux_size_chart_category_map'])) {
                        update_option('koux_size_chart_category_map', $target_snap['koux_size_chart_category_map']);
                    }

                    // 5. Restaurar prontera_analytics_options
                    if (isset($target_snap['prontera_analytics_options']) && is_array($target_snap['prontera_analytics_options'])) {
                        update_option('prontera_analytics_options', $target_snap['prontera_analytics_options']);
                    }

                    self::purge_all_cache();

                    $import_message = '¡Punto de restauración del ' . esc_html($target_snap['time_str'] ?? '') . ' aplicado con éxito en todos los parámetros!';
                    $import_status  = 'success';
                } else {
                    $import_message = 'No se encontró la versión solicitada para restaurar.';
                    $import_status  = 'error';
                }
            }
        }

        // Handle Delete Snapshot Action
        if (!empty($_GET['action']) && $_GET['action'] === 'delete_snapshot' && !empty($_GET['snap_id']) && check_admin_referer('delete_snap_' . $_GET['snap_id'])) {
            $del_snap_id = sanitize_key($_GET['snap_id']);
            $history = get_option('prontera_spa_backups_history', []);
            if (is_array($history)) {
                $history = array_filter($history, function($s) use ($del_snap_id) {
                    return isset($s['id']) && $s['id'] !== $del_snap_id;
                });
                update_option('prontera_spa_backups_history', array_values($history), 'no');
                $import_message = 'Punto de restauración eliminado del historial.';
                $import_status  = 'success';
            }
        }

        // Handle Rename Snapshot Action
        if (!empty($_POST['prontera_rename_snapshot_action']) && check_admin_referer('prontera_rename_snapshot_nonce')) {
            $snap_id = sanitize_key($_POST['prontera_rename_snapshot_id'] ?? '');
            $new_name = sanitize_text_field($_POST['prontera_rename_snapshot_name'] ?? '');
            if (!empty($snap_id) && !empty($new_name)) {
                $history = get_option('prontera_spa_backups_history', []);
                if (is_array($history)) {
                    foreach ($history as &$s) {
                        if (isset($s['id']) && $s['id'] === $snap_id) {
                            $s['note'] = $new_name;
                            break;
                        }
                    }
                    unset($s);
                    update_option('prontera_spa_backups_history', $history, 'no');
                    $import_message = '¡Backup renombrado exitosamente a "' . esc_html($new_name) . '"!';
                    $import_status  = 'success';
                }
            }
        }

        // Handle Manual Snapshot Action
        if (!empty($_POST['prontera_create_manual_snapshot']) && check_admin_referer('prontera_manual_snap_nonce')) {
            $custom_name = sanitize_text_field($_POST['manual_snapshot_name'] ?? '');
            if (empty($custom_name)) {
                $custom_name = 'Punto de Restauración Manual';
            }
            $current_opts = get_option(self::SPA_OPT_KEY, self::default_spa_options());
            self::create_snapshot($current_opts, $custom_name);
            $import_message = '¡Punto de restauración manual "' . esc_html($custom_name) . '" creado con éxito!';
            $import_status  = 'success';
        }

        $default_tab = 'header';
        $raw_tab     = !empty($tab) ? sanitize_key($tab) : sanitize_key($_GET['tab'] ?? $default_tab);
        $raw_sub     = !empty($subtab) ? sanitize_key($subtab) : sanitize_key($_GET['sub'] ?? '');
        $page_mod    = sanitize_key($_GET['page_mod'] ?? '');
        $wc_mod      = sanitize_key($_GET['wc_mod'] ?? '');
        $spa_opts    = self::get_spa_options();

        // ─── Normalización jerárquica con retrocompatibilidad 100% para URLs viejas ───
        $active_tab = $raw_tab;
        $active_sub = $raw_sub;

        if ($raw_tab === 'header') {
            $active_tab = 'header';
            if (in_array($raw_sub, ['menus', 'categories'], true)) {
                $active_sub = 'menus';
            } else {
                $active_sub = 'estilos';
            }
        } elseif (in_array($raw_tab, ['body', 'contenido', 'home', 'catalogo', 'pricing', 'design', 'experiencia', 'videacao', 'pixelizado', 'nosotros', 'aboutme', 'themewizard', 'checkout', 'wholesale', 'sizechart'], true)) {
            $active_tab = 'body';
            if ($raw_tab === 'design' || $raw_tab === 'themewizard' || ($raw_tab === 'body' && $raw_sub === 'estilos')) {
                $active_sub = 'estilos';
            } elseif (in_array($raw_tab, ['home', 'experiencia', 'videacao', 'pixelizado', 'nosotros', 'aboutme'], true) || ($raw_tab === 'body' && $raw_sub === 'paginas')) {
                $active_sub = 'paginas';
                if ($page_mod === '') {
                    if ($raw_tab === 'videacao' || $raw_sub === 'videacao') $page_mod = 'videacao';
                    elseif ($raw_tab === 'pixelizado' || $raw_sub === 'pixelizado') $page_mod = 'pixelizado';
                    elseif (in_array($raw_tab, ['nosotros', 'aboutme'], true) || in_array($raw_sub, ['nosotros', 'aboutme'], true)) $page_mod = 'nosotros';
                    else $page_mod = 'portada';
                }
            } else {
                $active_sub = 'woocommerce';
                if ($wc_mod === '') {
                    if ($raw_tab === 'pricing' || $raw_sub === 'pricing') $wc_mod = 'pricing';
                    elseif ($raw_tab === 'sizechart' || $raw_sub === 'sizechart') $wc_mod = 'sizechart';
                    elseif ($raw_tab === 'wholesale' || $raw_sub === 'wholesale') $wc_mod = 'wholesale';
                    elseif ($raw_tab === 'checkout' || $raw_sub === 'checkout') $wc_mod = 'checkout';
                    else $wc_mod = 'catalogo';
                }
            }
        } elseif ($raw_tab === 'footer') {
            $active_tab = 'footer';
            $active_sub = '';
        } elseif (in_array($raw_tab, ['identidad', 'seo'], true)) {
            $active_tab = 'identidad';
            $active_sub = '';
        } elseif (in_array($raw_tab, ['sistema', 'backup', 'analytics'], true)) {
            if ($raw_tab === 'sistema' && $raw_sub === 'themewizard') {
                $active_tab = 'body';
                $active_sub = 'estilos';
            } else {
                $active_tab = 'sistema';
                if ($raw_tab === 'analytics' || $raw_sub === 'analytics') $active_sub = 'analytics';
                elseif ($raw_sub === 'integraciones') $active_sub = 'integraciones';
                else $active_sub = 'backups';
            }
        } elseif (in_array($raw_tab, ['inyectar', 'inject', 'scripts'], true)) {
            $active_tab = 'inyectar';
            $active_sub = '';
        } else {
            $active_tab = 'header';
            $active_sub = 'estilos';
        }

        if ($active_tab === 'body' && $active_sub === 'paginas' && !in_array($page_mod, ['portada', 'videacao', 'pixelizado', 'nosotros'], true)) {
            $page_mod = 'portada';
        }
        if ($active_tab === 'body' && $active_sub === 'woocommerce' && !in_array($wc_mod, ['catalogo', 'pricing', 'checkout', 'sizechart', 'wholesale'], true)) {
            $wc_mod = 'catalogo';
        }

        $sidebar_tree = [
            'estructura' => [
                'section' => 'Estructura del sitio',
                'items'   => [
                    'header' => [
                        'label'    => 'Header',
                        'icon'     => 'panel-top',
                        'children' => [
                            'menus'   => ['label' => 'Menús y páginas visibles', 'url' => '?page=prontera-spa&tab=header&sub=menus'],
                            'estilos' => ['label' => 'Estilos y transiciones',   'url' => '?page=prontera-spa&tab=header&sub=estilos'],
                        ],
                    ],
                    'body' => [
                        'label'    => 'Body',
                        'icon'     => 'layout',
                        'children' => [
                            'estilos'     => ['label' => 'Estilos y transiciones', 'url' => '?page=prontera-spa&tab=body&sub=estilos'],
                            'paginas'     => ['label' => 'Páginas visibles',       'url' => '?page=prontera-spa&tab=body&sub=paginas'],
                            'woocommerce' => ['label' => 'WooCommerce',            'url' => '?page=prontera-spa&tab=body&sub=woocommerce'],
                        ],
                    ],
                    'footer' => [
                        'label' => 'Footer',
                        'icon'  => 'panel-bottom',
                        'url'   => '?page=prontera-spa&tab=footer',
                    ],
                ],
            ],
            'plataforma' => [
                'section' => 'Identidad y operación',
                'items'   => [
                    'identidad' => [
                        'label' => 'Identidad de la página',
                        'icon'  => 'globe',
                        'url'   => '?page=prontera-spa&tab=identidad',
                    ],
                    'sistema' => [
                        'label'    => 'Backup y Sistema',
                        'icon'     => 'hard-drive',
                        'children' => [
                            'backups'       => ['label' => 'Copias de seguridad', 'url' => '?page=prontera-spa&tab=sistema&sub=backups'],
                            'analytics'     => ['label' => 'Analytics y métricas', 'url' => '?page=prontera-spa&tab=sistema&sub=analytics'],
                            'integraciones' => ['label' => 'MCP y diagnóstico',    'url' => '?page=prontera-spa&tab=sistema&sub=integraciones'],
                        ],
                    ],
                    'inyectar' => [
                        'label' => 'Inyectar',
                        'icon'  => 'code',
                        'url'   => '?page=prontera-spa&tab=inyectar',
                    ],
                ],
            ],
        ];

        // Metadatos de cabecera y breadcrumb según ruta activa
        $view_meta_map = [
            'header:menus'       => ['parent' => 'Header', 'title' => 'Menús y páginas visibles', 'desc' => 'Ordená categorías, páginas WordPress y experiencias visibles en desktop y móvil'],
            'header:estilos'     => ['parent' => 'Header', 'title' => 'Estilos y transiciones', 'desc' => 'Disposición del encabezado, logo desplegado y plegado, transparencias y efectos de botón'],
            'body:estilos'       => ['parent' => 'Body', 'title' => 'Estilos y transiciones', 'desc' => 'Presets visuales del Theme Wizard, paleta global, tipografía, radios y gestos de navegación'],
            'body:paginas'       => ['parent' => 'Body', 'title' => 'Páginas visibles', 'desc' => 'Configuración de Portada, galerías Videacao, Pixelizado y páginas institucionales Nosotros / About Me'],
            'body:woocommerce'   => ['parent' => 'Body', 'title' => 'WooCommerce', 'desc' => 'Catálogo SPA, precios y cuotas, checkout Koux, tabla de talles y portal mayorista'],
            'footer:'            => ['parent' => 'Prontera SPA', 'title' => 'Footer', 'desc' => 'Pie de página, enlaces legales, redes sociales, datos del local y botón flotante de WhatsApp'],
            'identidad:'         => ['parent' => 'Prontera SPA', 'title' => 'Identidad de la página', 'desc' => 'Nombre del sitio, favicons, tarjetas Open Graph, indexación SEO, sitemap y datos estructurados JSON-LD'],
            'sistema:backups'    => ['parent' => 'Backup y Sistema', 'title' => 'Copias de seguridad', 'desc' => 'Exportación e importación JSON, snapshots automáticos diarios y restauración en un clic'],
            'sistema:analytics'  => ['parent' => 'Backup y Sistema', 'title' => 'Analytics y métricas', 'desc' => 'Sesiones, visualizaciones de catálogo, conversiones, dispositivos y configuración de telemetría'],
            'sistema:integraciones' => ['parent' => 'Backup y Sistema', 'title' => 'MCP y diagnóstico', 'desc' => 'Estado del puente REST prontera-mcp/v1, Koux Flexible, purga de caché y consola de comandos'],
            'inyectar:'          => ['parent' => 'Prontera SPA', 'title' => 'Inyectar', 'desc' => 'Píxeles de seguimiento, CSS personalizado y bloques de código en head, body y footer'],
        ];
        $meta_key  = $active_tab . ':' . $active_sub;
        $view_meta = $view_meta_map[$meta_key] ?? ['parent' => 'Prontera SPA', 'title' => 'Configuración', 'desc' => ''];

        $has_ajax_save_form = !(
            ($active_tab === 'sistema' && in_array($active_sub, ['backups', 'integraciones'], true))
        );

        $v_instances = class_exists('Prontera_Videacao') && method_exists('Prontera_Videacao', 'get_instances') ? Prontera_Videacao::get_instances() : [];
        $p_instances = class_exists('Prontera_Pixelizado') && method_exists('Prontera_Pixelizado', 'get_instances') ? Prontera_Pixelizado::get_instances() : [];
        $n_instances = class_exists('Prontera_Nosotros') && method_exists('Prontera_Nosotros', 'get_instances') ? Prontera_Nosotros::get_instances() : [];
        $wc_active   = class_exists('WooCommerce');
        ?>
        <div class="wrap koux-admin-wrap">
            <?php self::render_admin_dark_styles(); ?>

            <div id="prontera-admin-shell" class="pn-shell">
                <div class="pn-sidebar-backdrop" onclick="pronteraCloseMobileSidebar()"></div>

                <!-- ─── Menú Lateral Izquierdo Jerárquico ─── -->
                <aside class="pn-sidebar" aria-label="Navegación de Prontera SPA">
                    <div class="pn-brand">
                        <div class="pn-brand-left">
                            <span class="pn-brand-mark">P</span>
                            <div class="pn-brand-text">
                                <span class="pn-brand-name">Prontera SPA</span>
                                <span class="pn-brand-ver">v<?php echo esc_html(self::VERSION); ?></span>
                            </div>
                        </div>
                        <button type="button" class="pn-collapse-btn" onclick="pronteraToggleSidebar()" title="Contraer o expandir menú">
                            <?php echo Prontera_Admin_UI::icon('sidebar-left', 15); ?>
                        </button>
                        <button type="button" class="pn-mobile-close-btn" onclick="pronteraCloseMobileSidebar()" aria-label="Cerrar menú">
                            <?php echo Prontera_Admin_UI::icon('x', 15); ?>
                        </button>
                    </div>

                    <nav class="pn-nav-scroll">
                        <?php foreach ($sidebar_tree as $group_block): ?>
                            <div class="pn-sidebar-section-label"><?php echo esc_html($group_block['section']); ?></div>
                            <?php foreach ($group_block['items'] as $cat_key => $cat_item):
                                $is_cat_active = ($active_tab === $cat_key);
                                $has_children  = !empty($cat_item['children']);
                            ?>
                                <?php if ($has_children): ?>
                                    <div class="pn-nav-group<?php echo $is_cat_active ? ' is-open' : ''; ?>">
                                        <button type="button"
                                                class="pn-nav-trigger<?php echo $is_cat_active ? ' is-active' : ''; ?>"
                                                onclick="pronteraToggleNavGroup(this)"
                                                title="<?php echo esc_attr($cat_item['label']); ?>">
                                            <?php echo Prontera_Admin_UI::icon($cat_item['icon'], 16); ?>
                                            <span class="pn-nav-label"><?php echo esc_html($cat_item['label']); ?></span>
                                            <span class="pn-nav-caret"><?php echo Prontera_Admin_UI::icon('chevron-right', 14); ?></span>
                                        </button>
                                        <div class="pn-nav-children">
                                            <?php foreach ($cat_item['children'] as $sub_key => $sub_item):
                                                $is_sub_active = ($is_cat_active && $active_sub === $sub_key);
                                            ?>
                                                <a href="<?php echo esc_url($sub_item['url']); ?>"
                                                   class="pn-nav-sublink<?php echo $is_sub_active ? ' is-active' : ''; ?>">
                                                    <span class="pn-nav-sublink-text"><?php echo esc_html($sub_item['label']); ?></span>
                                                </a>
                                            <?php endforeach; ?>
                                        </div>
                                    </div>
                                <?php else: ?>
                                    <div class="pn-nav-group">
                                        <a href="<?php echo esc_url($cat_item['url']); ?>"
                                           class="pn-nav-link<?php echo $is_cat_active ? ' is-active' : ''; ?>"
                                           title="<?php echo esc_attr($cat_item['label']); ?>">
                                            <?php echo Prontera_Admin_UI::icon($cat_item['icon'], 16); ?>
                                            <span class="pn-nav-label"><?php echo esc_html($cat_item['label']); ?></span>
                                        </a>
                                    </div>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        <?php endforeach; ?>
                    </nav>

                    <div class="pn-sidebar-footer">
                        <div class="pn-sidebar-footer-meta">
                            <span><span class="pn-status-dot"></span>Producción</span>
                            <span style="font-family:var(--pn-mono);"><?php echo $wc_active ? 'WC' : 'Web'; ?></span>
                        </div>
                    </div>
                </aside>

                <!-- ─── Área Principal ─── -->
                <div class="pn-main">
                    <header class="pn-topbar">
                        <div class="pn-topbar-left">
                            <button type="button" class="pn-mobile-menu-btn" onclick="pronteraToggleSidebar()" aria-label="Abrir menú">
                                <?php echo Prontera_Admin_UI::icon('menu', 16); ?>
                            </button>
                            <div class="pn-breadcrumb">
                                <span class="pn-bc-parent"><?php echo esc_html($view_meta['parent']); ?></span>
                                <span class="pn-bc-sep">/</span>
                                <span class="pn-bc-current"><?php echo esc_html($view_meta['title']); ?></span>
                            </div>
                        </div>

                        <div class="pn-topbar-actions">
                            <button type="button" id="pn-purge-cache-btn" class="pn-btn" onclick="pronteraPurgeGlobalCache(this)">
                                <?php echo Prontera_Admin_UI::icon('refresh', 14); ?>
                                <span class="pn-hide-mobile">Purgar caché</span>
                            </button>
                            <a href="<?php echo esc_url(home_url('/')); ?>" target="_blank" class="pn-btn">
                                <?php echo Prontera_Admin_UI::icon('external-link', 14); ?>
                                <span class="pn-hide-mobile">Ver sitio</span>
                            </a>
                            <?php if ($has_ajax_save_form): ?>
                                <button type="button" id="pn-topbar-save-btn" class="pn-btn pn-btn--primary" onclick="pronteraGlobalAjaxSave(event)">
                                    <?php echo Prontera_Admin_UI::icon('save', 14); ?>
                                    <span>Guardar</span>
                                    <span class="pn-kbd pn-hide-mobile">Ctrl S</span>
                                </button>
                            <?php endif; ?>
                        </div>
                    </header>

                    <main class="pn-workspace koux-dashboard-content">
                        <div class="pn-page-header">
                            <div>
                                <h1 class="pn-page-title"><?php echo esc_html($view_meta['title']); ?></h1>
                                <?php if (!empty($view_meta['desc'])): ?>
                                    <p class="pn-page-desc"><?php echo esc_html($view_meta['desc']); ?></p>
                                <?php endif; ?>
                            </div>
                        </div>

                        <?php
                        try {
                            if ($active_tab === 'header') {
                                $scope = ($active_sub === 'menus') ? 'header_menus' : 'header_estilos';
                                Koux_Catalogo_Beta::render_settings_tab($spa_opts, $scope);
                            } elseif ($active_tab === 'body' && $active_sub === 'estilos') {
                                ?>
                                <details class="pn-card" style="padding:16px 20px !important; margin-bottom:20px !important;" <?php echo (!empty($import_message) || !empty($_POST['prontera_theme_action'])) ? 'open' : ''; ?>>
                                    <summary style="cursor:pointer; list-style:none; display:flex; align-items:center; justify-content:space-between; gap:12px;">
                                        <span class="pn-card-title"><?php echo Prontera_Admin_UI::icon('palette'); ?> Presets visuales y Theme Wizard</span>
                                        <span class="pn-pill">Cambiar o crear tema completo</span>
                                    </summary>
                                    <div style="margin-top:16px; padding-top:16px; border-top:1px solid var(--pn-border);">
                                        <?php Prontera_Theme_Wizard::render_admin_tab($spa_opts, $import_message, $import_status); ?>
                                    </div>
                                </details>
                                <?php
                                Koux_Catalogo_Beta::render_settings_tab($spa_opts, 'body_estilos');
                            } elseif ($active_tab === 'body' && $active_sub === 'paginas') {
                                ?>
                                <div class="pn-subtabs" role="tablist" aria-label="Páginas visibles">
                                    <a href="?page=prontera-spa&tab=body&sub=paginas&page_mod=portada" class="pn-subtab<?php echo $page_mod === 'portada' ? ' is-active' : ''; ?>">
                                        <?php echo Prontera_Admin_UI::icon('home', 14); ?>
                                        <span>Portada / Home</span>
                                        <span class="pn-subtab-meta"><?php echo count($spa_opts['catalogo_beta_home_slides'] ?? []); ?></span>
                                    </a>
                                    <a href="?page=prontera-spa&tab=body&sub=paginas&page_mod=videacao" class="pn-subtab<?php echo $page_mod === 'videacao' ? ' is-active' : ''; ?>">
                                        <?php echo Prontera_Admin_UI::icon('film', 14); ?>
                                        <span>Videacao</span>
                                        <span class="pn-subtab-meta"><?php echo count($v_instances); ?></span>
                                    </a>
                                    <a href="?page=prontera-spa&tab=body&sub=paginas&page_mod=pixelizado" class="pn-subtab<?php echo $page_mod === 'pixelizado' ? ' is-active' : ''; ?>">
                                        <?php echo Prontera_Admin_UI::icon('image', 14); ?>
                                        <span>Pixelizado</span>
                                        <span class="pn-subtab-meta"><?php echo count($p_instances); ?></span>
                                    </a>
                                    <a href="?page=prontera-spa&tab=body&sub=paginas&page_mod=nosotros" class="pn-subtab<?php echo $page_mod === 'nosotros' ? ' is-active' : ''; ?>">
                                        <?php echo Prontera_Admin_UI::icon('users', 14); ?>
                                        <span>Nosotros y About Me</span>
                                        <span class="pn-subtab-meta"><?php echo count($n_instances); ?></span>
                                    </a>
                                </div>
                                <?php
                                if ($page_mod === 'videacao') {
                                    Prontera_Videacao::render_admin_tab($spa_opts);
                                } elseif ($page_mod === 'pixelizado') {
                                    Prontera_Pixelizado::render_admin_tab($spa_opts);
                                } elseif ($page_mod === 'nosotros') {
                                    $cat_cfg = $spa_opts['catalogo_beta_category_config'] ?? [];
                                    $ab_enabled = !empty($cat_cfg['aboutme']['enabled']) || !empty($cat_cfg['prontera_aboutme']['enabled']);
                                    ?>
                                    <div class="pn-card" style="display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:12px;">
                                        <div>
                                            <div class="pn-card-title"><?php echo Prontera_Admin_UI::icon('users', 15); ?> Módulo About Me incrustado</div>
                                            <p class="pn-card-sub">Ruta directa <code>/aboutme</code> y shortcode <code>[prontera_aboutme]</code>. Su visibilidad en el menú se controla desde Header / Menús y páginas visibles.</p>
                                        </div>
                                        <div style="display:flex; align-items:center; gap:8px;">
                                            <span class="pn-pill <?php echo $ab_enabled ? 'pn-pill--ok' : ''; ?>"><?php echo $ab_enabled ? 'Visible en menú' : 'Solo enlace directo'; ?></span>
                                            <a href="<?php echo esc_url(home_url('/aboutme')); ?>" target="_blank" class="pn-btn">
                                                <?php echo Prontera_Admin_UI::icon('external-link', 14); ?> Abrir /aboutme
                                            </a>
                                        </div>
                                    </div>
                                    <?php
                                    Prontera_Nosotros::render_admin_tab($spa_opts);
                                } else {
                                    Koux_Catalogo_Beta::render_settings_tab($spa_opts, 'body_portada');
                                }
                            } elseif ($active_tab === 'body' && $active_sub === 'woocommerce') {
                                if (!$wc_active) {
                                    echo '<div class="pn-alert pn-alert--warn">' . Prontera_Admin_UI::icon('alert-triangle', 16) . '<div><strong>WooCommerce no está activo en este sitio.</strong> Podés preconfigurar las opciones igualmente; entrarán en efecto solo si WooCommerce está habilitado.</div></div>';
                                }
                                ?>
                                <div class="pn-subtabs" role="tablist" aria-label="Módulos de WooCommerce">
                                    <a href="?page=prontera-spa&tab=body&sub=woocommerce&wc_mod=catalogo" class="pn-subtab<?php echo $wc_mod === 'catalogo' ? ' is-active' : ''; ?>">
                                        <?php echo Prontera_Admin_UI::icon('shopping-bag', 14); ?>
                                        <span>Catálogo SPA</span>
                                    </a>
                                    <a href="?page=prontera-spa&tab=body&sub=woocommerce&wc_mod=pricing" class="pn-subtab<?php echo $wc_mod === 'pricing' ? ' is-active' : ''; ?>">
                                        <?php echo Prontera_Admin_UI::icon('tag', 14); ?>
                                        <span>Precios y cuotas</span>
                                    </a>
                                    <a href="?page=prontera-spa&tab=body&sub=woocommerce&wc_mod=checkout" class="pn-subtab<?php echo $wc_mod === 'checkout' ? ' is-active' : ''; ?>">
                                        <?php echo Prontera_Admin_UI::icon('credit-card', 14); ?>
                                        <span>Checkout Koux</span>
                                    </a>
                                    <a href="?page=prontera-spa&tab=body&sub=woocommerce&wc_mod=sizechart" class="pn-subtab<?php echo $wc_mod === 'sizechart' ? ' is-active' : ''; ?>">
                                        <?php echo Prontera_Admin_UI::icon('ruler', 14); ?>
                                        <span>Tabla de talles</span>
                                    </a>
                                    <a href="?page=prontera-spa&tab=body&sub=woocommerce&wc_mod=wholesale" class="pn-subtab<?php echo $wc_mod === 'wholesale' ? ' is-active' : ''; ?>">
                                        <?php echo Prontera_Admin_UI::icon('building', 14); ?>
                                        <span>Portal mayorista</span>
                                    </a>
                                </div>
                                <?php
                                if ($wc_mod === 'pricing') {
                                    Koux_Catalogo_Beta::render_settings_tab($spa_opts, 'body_wc_pricing');
                                } elseif ($wc_mod === 'checkout') {
                                    echo '<div class="pn-card">';
                                    Koux_Checkout::render_spa_settings_tab($spa_opts);
                                    echo '</div>';
                                } elseif ($wc_mod === 'sizechart') {
                                    self::render_size_chart_tab($spa_opts);
                                } elseif ($wc_mod === 'wholesale') {
                                    self::render_wholesale_tab($spa_opts);
                                } else {
                                    Koux_Catalogo_Beta::render_settings_tab($spa_opts, 'body_wc_catalogo');
                                }
                            } elseif ($active_tab === 'footer') {
                                Koux_Catalogo_Beta::render_settings_tab($spa_opts, 'footer');
                            } elseif ($active_tab === 'identidad') {
                                Prontera_Admin_UI::render_identidad_tab($spa_opts);
                            } elseif ($active_tab === 'sistema') {
                                ?>
                                <div class="pn-subtabs" role="tablist" aria-label="Sistema y copias de seguridad">
                                    <a href="?page=prontera-spa&tab=sistema&sub=backups" class="pn-subtab<?php echo $active_sub === 'backups' ? ' is-active' : ''; ?>">
                                        <?php echo Prontera_Admin_UI::icon('hard-drive', 14); ?>
                                        <span>Copias de seguridad</span>
                                    </a>
                                    <a href="?page=prontera-spa&tab=sistema&sub=analytics" class="pn-subtab<?php echo $active_sub === 'analytics' ? ' is-active' : ''; ?>">
                                        <?php echo Prontera_Admin_UI::icon('bar-chart', 14); ?>
                                        <span>Analytics y métricas</span>
                                    </a>
                                    <a href="?page=prontera-spa&tab=sistema&sub=integraciones" class="pn-subtab<?php echo $active_sub === 'integraciones' ? ' is-active' : ''; ?>">
                                        <?php echo Prontera_Admin_UI::icon('terminal', 14); ?>
                                        <span>MCP y diagnóstico</span>
                                    </a>
                                </div>
                                <?php
                                if ($active_sub === 'analytics') {
                                    echo '<div class="pn-card">';
                                    Prontera_Analytics::render_dashboard();
                                    echo '</div>';
                                } elseif ($active_sub === 'integraciones') {
                                    Prontera_Admin_UI::render_integraciones_tab($spa_opts);
                                } else {
                                    self::render_backup_tab($spa_opts, $import_message, $import_status);
                                }
                            } elseif ($active_tab === 'inyectar') {
                                Prontera_Admin_UI::render_inyectar_tab($spa_opts);
                            }
                        } catch (\Throwable $e) {
                            echo '<div class="pn-alert pn-alert--err">';
                            echo Prontera_Admin_UI::icon('alert-triangle', 16);
                            echo '<div><strong>Aviso de compatibilidad:</strong> No se pudo cargar este módulo: ' . esc_html($e->getMessage()) . '<br>';
                            echo '<span style="color:var(--pn-text-3); font-family:var(--pn-mono); font-size:11px;">' . esc_html($e->getFile()) . ':' . intval($e->getLine()) . '</span></div>';
                            echo '</div>';
                        }
                        ?>
                    </main>
                </div>
            </div>

            <?php if ($has_ajax_save_form): ?>
            <!-- Botón Flotante Global de Guardar Cambios -->
            <div id="prontera-floating-save-container" class="pn-floating-save-wrap">
                <button type="button" id="prontera-global-save-btn" class="pn-floating-save-btn" onclick="pronteraGlobalAjaxSave(event)">
                    <span class="pn-save-icon"><?php echo Prontera_Admin_UI::icon('save', 14); ?></span>
                    <span class="pn-save-spinner" style="display:none;">...</span>
                    <span class="pn-save-text">Guardar cambios</span>
                    <span class="pn-save-kbd">Ctrl S</span>
                </button>
            </div>
            <?php endif; ?>

            <!-- Notificación Flotante Toast -->
            <div id="prontera-floating-toast" class="pn-toast" style="display:none;" role="status" aria-live="polite">
                <div class="pn-toast-icon"><?php echo Prontera_Admin_UI::icon('check', 14); ?></div>
                <div class="pn-toast-content">
                    <div class="pn-toast-title">Cambios guardados</div>
                    <div class="pn-toast-msg">Se actualizaron los ajustes sin recargar la página</div>
                </div>
                <button type="button" class="pn-toast-close" onclick="closePronteraToast()" aria-label="Cerrar">×</button>
            </div>
        </div>
        <?php
    }

    /**
     * Vista Unificada de Checkout & Ventas (Sin submenús)
     */
    public static function render_unified_checkout_tab($spa_opts) {
        ?>
        <div class="pn-unified-tab-container">
            <div class="pn-quick-nav-bar">
                <span style="font-size:11px; font-weight: 600; color:#38bdf8; text-transform:uppercase; letter-spacing:0.5px;">📍 Secciones Rápidas:</span>
                <a href="#sec-checkout-pasarela" class="pn-quick-anchor-btn">Pasarela Checkout SPA</a>
                <a href="#sec-checkout-wholesale" class="pn-quick-anchor-btn">🏬 Portal Mayorista B2B</a>
                <a href="#sec-checkout-sizechart" class="pn-quick-anchor-btn">📐 Guía & Tabla de Talles</a>
            </div>

            <div id="sec-checkout-pasarela" class="pn-unified-card" style="background:#1f2937; border:1px solid #374151; border-radius:8px; padding:20px; margin-bottom:24px;">
                <div style="font-size:15px; font-weight: 600; color:#fff; margin-bottom:14px; display:flex; align-items:center; gap:8px;">
                    Pasarela Checkout SPA (Diseño, Acentos, Badges & Medios de Pago)
                </div>
                <?php Koux_Checkout::render_spa_settings_tab($spa_opts); ?>
            </div>

            <div id="sec-checkout-wholesale" class="pn-unified-card" style="background:#1f2937; border:1px solid #374151; border-radius:8px; padding:20px; margin-bottom:24px;">
                <div style="font-size:15px; font-weight: 600; color:#fff; margin-bottom:14px; display:flex; align-items:center; gap:8px;">
                    <span>🏬</span> Portal Mayorista B2B (Precios Especiales, Descuentos & Asesor Directo)
                </div>
                <?php self::render_wholesale_tab($spa_opts); ?>
            </div>

            <div id="sec-checkout-sizechart" class="pn-unified-card" style="background:#1f2937; border:1px solid #374151; border-radius:8px; padding:20px; margin-bottom:24px;">
                <div style="font-size:15px; font-weight: 600; color:#fff; margin-bottom:14px; display:flex; align-items:center; gap:8px;">
                    <span>📐</span> Guía & Tabla de Talles SVG Interactivas por Categoría
                </div>
                <?php self::render_size_chart_tab($spa_opts); ?>
            </div>
        </div>
        <?php
    }

    /**
     * Vista Unificada de Sistema & Ajustes (Sin submenús)
     */
    public static function render_unified_sistema_tab($spa_opts, $import_message = null, $import_status = null) {
        ?>
        <div class="pn-unified-tab-container">
            <div class="pn-quick-nav-bar">
                <span style="font-size:11px; font-weight: 600; color:#fbbf24; text-transform:uppercase; letter-spacing:0.5px;">📍 Secciones Rápidas:</span>
                <a href="#sec-sistema-wizard" class="pn-quick-anchor-btn">🪄 Asistente Wizard (Presets)</a>
                <a href="#sec-sistema-backup" class="pn-quick-anchor-btn">Copias de seguridad y snapshots</a>
                <a href="#sec-sistema-analytics" class="pn-quick-anchor-btn">📊 Métricas & Telemetría SPA</a>
            </div>

            <div id="sec-sistema-wizard" class="pn-unified-card" style="background:#1f2937; border:1px solid #374151; border-radius:8px; padding:20px; margin-bottom:24px;">
                <div style="font-size:15px; font-weight: 600; color:#fff; margin-bottom:14px; display:flex; align-items:center; gap:8px;">
                    <span>🪄</span> Asistente Wizard & Presets Visuales
                </div>
                <?php Prontera_Theme_Wizard::render_admin_tab($spa_opts, $import_message, $import_status); ?>
            </div>

            <div id="sec-sistema-backup" class="pn-unified-card" style="background:#1f2937; border:1px solid #374151; border-radius:8px; padding:20px; margin-bottom:24px;">
                <div style="font-size:15px; font-weight: 600; color:#fff; margin-bottom:14px; display:flex; align-items:center; gap:8px;">
                    Copias de seguridad, exportación y snapshots
                </div>
                <?php self::render_backup_tab($spa_opts, $import_message, $import_status); ?>
            </div>

            <div id="sec-sistema-analytics" class="pn-unified-card" style="background:#1f2937; border:1px solid #374151; border-radius:8px; padding:20px; margin-bottom:24px;">
                <div style="font-size:15px; font-weight: 600; color:#fff; margin-bottom:14px; display:flex; align-items:center; gap:8px;">
                    <span>📊</span> Telemetría, Eventos de Compra & Métricas SPA
                </div>
                <?php Prontera_Analytics::render_dashboard(); ?>
            </div>
        </div>
        <?php
    }

    private static function render_backup_tab($opts, $import_message = '', $import_status = '') {
        $spa_opts        = get_option(self::SPA_OPT_KEY, self::default_spa_options());
        $sync_opts       = get_option('koux_wc_sync_options', []);
        $price_sync_opts = get_option('koux_price_sync_options', []);
        $sc_map          = get_option('koux_size_chart_category_map', []);
        $analytics_opts  = get_option('prontera_analytics_options', []);

        // Excluir claves API y credenciales privadas del archivo exportado
        if (is_array($spa_opts)) {
            unset($spa_opts['api_key'], $spa_opts['api_secret'], $spa_opts['max_skew_seconds']);
        }
        if (is_array($sync_opts)) {
            unset($sync_opts['api_key'], $sync_opts['api_secret'], $sync_opts['max_skew_seconds']);
        }
        if (is_array($price_sync_opts)) {
            unset($price_sync_opts['api_key'], $price_sync_opts['api_secret']);
        }
        
        $export_payload = [
            '_meta' => [
                'app'         => 'Prontera SPA',
                'version'     => self::VERSION,
                'exported_at' => date('Y-m-d H:i:s'),
                'site_url'    => get_site_url(),
            ],
            'prontera_spa_options'         => $spa_opts,
            'koux_wc_sync_options'         => $sync_opts,
            'koux_price_sync_options'      => $price_sync_opts,
            'koux_size_chart_category_map' => $sc_map,
            'prontera_analytics_options'   => $analytics_opts,
        ];
        
        $json_export = json_encode($export_payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        ?>
        <div class="koux-split-container">
            <div class="koux-controls-column" style="flex: 1; min-width: 100%;">
                <div class="card">
                    <h2>Guardar y cargar configuraciones</h2>
                    <p style="color:#94a3b8;font-size:13px;margin-bottom:20px;">
                       Exportá toda la apariencia y comportamiento de la SPA (Catálogo, Checkout, Diseños, Galerías, Tabla de Talles, Precios y Telemetría) en un archivo JSON seguro.
                       Podés respaldar tu configuración antes de realizar modificaciones o migrarla a otra tienda.
                    </p>

                    <?php if (!empty($import_message)): ?>
                        <div class="pn-alert <?php echo $import_status === 'success' ? 'pn-alert--ok' : 'pn-alert--err'; ?>">
                            <?php echo Prontera_Admin_UI::icon($import_status === 'success' ? 'check' : 'alert-triangle', 16); ?>
                            <div><?php echo esc_html($import_message); ?></div>
                        </div>
                    <?php endif; ?>

                    <div class="pn-grid pn-grid--2">
                        <!-- Columna Exportar -->
                        <div style="background: var(--pn-bg-page); border: 1px solid var(--pn-border); border-radius: 10px; padding: 16px;">
                            <h3 class="pn-card-title" style="margin-bottom: 6px;">
                                <?php echo Prontera_Admin_UI::icon('upload', 15); ?> Exportar configuración actual
                            </h3>
                            <p class="pn-field-hint" style="margin-bottom: 12px;">
                                Copiá el JSON o descargá el archivo para guardar un respaldo completo de la configuración SPA.
                            </p>
                            <textarea id="prontera-export-json" class="pn-code-area" readonly style="width: 100%; height: 240px; resize: vertical; margin-bottom: 12px;"><?php echo esc_textarea($json_export); ?></textarea>
                            
                            <div style="display: flex; gap: 8px; flex-wrap: wrap;">
                                <button type="button" class="pn-btn pn-btn--primary" onclick="copyPronteraExportJson()">
                                    <?php echo Prontera_Admin_UI::icon('copy', 14); ?> Copiar al portapapeles
                                </button>
                                <button type="button" class="pn-btn" onclick="downloadPronteraExportJson()">
                                    <?php echo Prontera_Admin_UI::icon('download', 14); ?> Descargar JSON
                                </button>
                            </div>
                        </div>

                        <!-- Columna Importar -->
                        <div style="background: var(--pn-bg-page); border: 1px solid var(--pn-border); border-radius: 10px; padding: 16px;">
                            <h3 class="pn-card-title" style="margin-bottom: 6px;">
                                <?php echo Prontera_Admin_UI::icon('download', 15); ?> Restaurar desde archivo o JSON
                            </h3>
                            <p class="pn-field-hint" style="margin-bottom: 12px;">
                                Pegá un respaldo JSON guardado previamente o seleccioná un archivo <code>.json</code>.
                            </p>

                            <form method="post" action="?page=prontera-spa&tab=sistema&sub=backups" onsubmit="return confirm('¿Sobrescribir la configuración actual de la SPA con este backup?');">
                                <?php wp_nonce_field('prontera_spa_import_nonce'); ?>
                                <input type="hidden" name="prontera_spa_import_action" value="1">

                                <div style="margin-bottom: 10px;">
                                    <input type="file" id="prontera-import-file-input" accept=".json" style="font-size: 12px; color: var(--pn-text-2);" onchange="loadBackupFile(event)">
                                </div>

                                <textarea id="prontera-import-json" class="pn-code-area" name="prontera_backup_json" placeholder="Pegá aquí el JSON de respaldo..." style="width: 100%; height: 196px; resize: vertical; margin-bottom: 12px;" required></textarea>

                                <button type="submit" class="pn-btn pn-btn--primary">
                                    <?php echo Prontera_Admin_UI::icon('refresh', 14); ?> Restaurar configuración
                                </button>
                            </form>
                        </div>
                    </div>

                    <!-- Sección de Historial de Versiones Automáticas (Snapshots) -->
                    <?php
                    $history = get_option('prontera_spa_backups_history', []);
                    if (!is_array($history)) $history = [];
                    self::purge_old_snapshots($history);
                    ?>
                    <div style="margin-top: 20px; background: var(--pn-bg-page); border: 1px solid var(--pn-border); border-radius: 10px; padding: 16px;">
                        <div style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 12px; margin-bottom: 16px;">
                            <div>
                                <h3 class="pn-card-title" style="margin: 0;">
                                    <?php echo Prontera_Admin_UI::icon('hard-drive', 15); ?> Historial de snapshots automáticos
                                </h3>
                                <p class="pn-field-hint" style="margin-top: 4px;">
                                    Cada cambio o respaldo diario genera un punto de restauración. Se conservan todas las versiones de hoy y una versión diaria hasta 100 copias.
                                </p>
                            </div>
                            <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                                <form method="post" action="?page=prontera-spa&tab=sistema&sub=backups" style="margin: 0; display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                                    <?php wp_nonce_field('prontera_manual_snap_nonce'); ?>
                                    <input type="hidden" name="prontera_create_manual_snapshot" value="1">
                                    <input type="text" name="manual_snapshot_name" placeholder="Nombre del snapshot (opcional)" style="width: 220px;">
                                    <button type="submit" class="pn-btn pn-btn--primary">Crear backup</button>
                                </form>
                                <span class="pn-pill" style="font-family:var(--pn-mono); font-variant-numeric:tabular-nums;">
                                    <?php echo count($history); ?> / 100
                                </span>
                            </div>
                        </div>

                        <?php if (empty($history)): ?>
                            <div style="background: var(--pn-bg-sidebar); border: 1px dashed var(--pn-border-strong); border-radius: 8px; padding: 24px; text-align: center; color: var(--pn-text-3); font-size: 12.5px;">
                                Aún no hay versiones automáticas registradas. Se creará una copia diaria y en cada guardado.
                            </div>
                        <?php else: ?>
                            <div style="overflow-x: auto;">
                                <table class="pn-table">
                                    <thead>
                                        <tr>
                                            <th>Fecha y hora</th>
                                            <th>Nota</th>
                                            <th>Retención</th>
                                            <th style="text-align: right;">Acciones</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php 
                                        $today = date('Y-m-d');
                                        foreach ($history as $snap):
                                            $is_today = ($snap['date_str'] ?? '') === $today;
                                            $snap_payload = [
                                                '_meta' => [
                                                    'app'         => 'Prontera SPA (Snapshot)',
                                                    'timestamp'   => $snap['timestamp'],
                                                    'exported_at' => $snap['time_str'],
                                                    'site_url'    => get_site_url(),
                                                ],
                                                'prontera_spa_options'         => $snap['spa_options'],
                                                'koux_wc_sync_options'         => $snap['koux_wc_sync_options'] ?? [],
                                                'koux_price_sync_options'      => $snap['koux_price_sync_options'] ?? [],
                                                'koux_size_chart_category_map' => $snap['koux_size_chart_category_map'] ?? [],
                                                'prontera_analytics_options'   => $snap['prontera_analytics_options'] ?? [],
                                            ];
                                            $snap_json = json_encode($snap_payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
                                        ?>
                                            <tr>
                                                <td style="font-family: var(--pn-mono); font-variant-numeric: tabular-nums; font-size: 12px;">
                                                    <?php echo esc_html($snap['time_str'] ?? ''); ?>
                                                </td>
                                                <td style="color: var(--pn-text);">
                                                    <?php echo esc_html($snap['note'] ?? 'Modificación'); ?>
                                                </td>
                                                <td>
                                                    <?php if ($is_today): ?>
                                                        <span class="pn-pill pn-pill--ok">Hoy</span>
                                                    <?php else: ?>
                                                        <span class="pn-pill">Diario</span>
                                                    <?php endif; ?>
                                                </td>
                                                <td style="text-align: right;">
                                                    <div style="display: inline-flex; gap: 6px; align-items: center; justify-content: flex-end;">
                                                        <form method="post" action="?page=prontera-spa&tab=sistema&sub=backups" style="margin:0;" onsubmit="return confirm('¿Restaurar la configuración al punto <?php echo esc_js($snap['time_str']); ?>?');">
                                                            <?php wp_nonce_field('prontera_restore_snapshot_nonce'); ?>
                                                            <input type="hidden" name="prontera_restore_snapshot_action" value="1">
                                                            <input type="hidden" name="prontera_restore_snapshot_id" value="<?php echo esc_attr($snap['id']); ?>">
                                                            <button type="submit" class="pn-btn pn-btn--primary" style="height:28px; padding:0 10px; font-size:11.5px;">Restaurar</button>
                                                        </form>
                                                        <button type="button" class="pn-btn" style="height:28px; padding:0 10px; font-size:11.5px;" onclick="promptRenameSnap('<?php echo esc_js($snap['id']); ?>', '<?php echo esc_js($snap['note'] ?? ''); ?>')">Renombrar</button>
                                                        <button type="button" class="pn-btn" style="height:28px; padding:0 10px; font-size:11.5px;" onclick="downloadSingleSnap('<?php echo esc_js($snap['id']); ?>')">JSON</button>
                                                        <a href="<?php echo esc_url(wp_nonce_url('?page=prontera-spa&tab=sistema&sub=backups&action=delete_snapshot&snap_id=' . $snap['id'], 'delete_snap_' . $snap['id'])); ?>" onclick="return confirm('¿Eliminar este snapshot del historial?');" class="pn-btn pn-btn--danger" style="height:28px; padding:0 8px;" title="Eliminar">
                                                            <?php echo Prontera_Admin_UI::icon('trash', 13); ?>
                                                        </a>
                                                    </div>
                                                    <script>
                                                        if (!window.snapData) window.snapData = {};
                                                        window.snapData['<?php echo esc_js($snap['id']); ?>'] = <?php echo $snap_json; ?>;
                                                    </script>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    </div>

                </div>
            </div>
        </div>

        <!-- Form Oculto para Renombrar Snapshot -->
        <form id="prontera-rename-snap-form" method="post" action="?page=prontera-spa&tab=sistema&sub=backups" style="display: none;">
            <?php wp_nonce_field('prontera_rename_snapshot_nonce'); ?>
            <input type="hidden" name="prontera_rename_snapshot_action" value="1">
            <input type="hidden" id="prontera_rename_snap_id" name="prontera_rename_snapshot_id" value="">
            <input type="hidden" id="prontera_rename_snap_name" name="prontera_rename_snapshot_name" value="">
        </form>

        <script>
        function copyPronteraExportJson() {
            var txt = document.getElementById('prontera-export-json');
            txt.select();
            txt.setSelectionRange(0, 999999);
            navigator.clipboard.writeText(txt.value).then(function() {
                alert('¡Configuración copiada al portapapeles con éxito!');
            }, function() {
                document.execCommand('copy');
                alert('¡Configuración copiada al portapapeles!');
            });
        }

        function downloadPronteraExportJson() {
            var txt = document.getElementById('prontera-export-json').value;
            var blob = new Blob([txt], { type: 'application/json' });
            var url = URL.createObjectURL(blob);
            var a = document.createElement('a');
            var filename = 'prontera-spa-backup-' + new Date().toISOString().slice(0,10) + '.json';
            a.href = url;
            a.download = filename;
            document.body.appendChild(a);
            a.click();
            document.body.removeChild(a);
            URL.revokeObjectURL(url);
        }

        function downloadSingleSnap(id) {
            if (!window.snapData || !window.snapData[id]) return;
            var payload = JSON.stringify(window.snapData[id], null, 2);
            var blob = new Blob([payload], { type: 'application/json' });
            var url = URL.createObjectURL(blob);
            var a = document.createElement('a');
            a.href = url;
            a.download = 'prontera-snapshot-' + id + '.json';
            document.body.appendChild(a);
            a.click();
            document.body.removeChild(a);
            URL.revokeObjectURL(url);
        }

        function promptRenameSnap(id, currentName) {
            var newName = prompt('Ingresá el nuevo nombre para este punto de backup:', currentName);
            if (newName !== null && newName.trim() !== '') {
                document.getElementById('prontera_rename_snap_id').value = id;
                document.getElementById('prontera_rename_snap_name').value = newName.trim();
                document.getElementById('prontera-rename-snap-form').submit();
            }
        }

        function loadBackupFile(evt) {
            var file = evt.target.files[0];
            if (!file) return;
            var reader = new FileReader();
            reader.onload = function(e) {
                document.getElementById('prontera-import-json').value = e.target.result;
            };
            reader.readAsText(file);
        }
        </script>
        <?php
    }

    public static function on_spa_options_updated($old_val, $value, $option_name) {
        if (empty($value) || !is_array($value) || $old_val === $value) return;

        $tab = sanitize_key($_GET['tab'] ?? 'catalogo');
        $tab_names = [
            'header'      => 'Header',
            'body'        => 'Body',
            'home'        => 'Portada',
            'catalogo'    => 'Catálogo SPA',
            'pricing'     => 'Precios y cuotas',
            'design'      => 'Estilos y transiciones',
            'footer'      => 'Footer',
            'identidad'   => 'Identidad y SEO',
            'inyectar'    => 'Inyectar código',
            'checkout'    => 'Checkout Koux',
            'sizechart'   => 'Tabla de talles',
            'wholesale'   => 'Portal mayorista',
            'videacao'    => 'Videacao',
            'pixelizado'  => 'Pixelizado',
            'nosotros'    => 'Nosotros',
            'experiencia' => 'Páginas visibles',
            'sistema'     => 'Backup y Sistema',
            'analytics'   => 'Analytics',
            'backup'      => 'Copias de seguridad',
        ];
        $note = 'Modificación en ' . ($tab_names[$tab] ?? 'Configuración');

        if (!empty($_POST['prontera_restore_snapshot_action'])) {
            $note = 'Restauración desde Historial de Versiones';
        } elseif (!empty($_POST['prontera_spa_import_action'])) {
            $note = 'Importación de Backup JSON';
        }

        self::create_snapshot($value, $note);
        self::purge_all_cache();
    }

    public static function handle_direct_cache_purge() {
        if (!empty($_GET['prontera_purge_cache'])) {
            if (!self::can_manage()) {
                wp_die('Acceso denegado. Se requieren permisos de administrador para purgar caché.', 'Error de Permisos', ['response' => 403]);
            }
            if (!check_admin_referer('prontera_direct_purge_nonce')) {
                wp_die('Enlace de purga expirado o inválido.', 'Error de Seguridad', ['response' => 403]);
            }
            $opts = get_option(self::SPA_OPT_KEY, []);
            if (isset($opts['catalogo_beta_category_config']['prontera_nosotros'])) {
                $p_nos = $opts['catalogo_beta_category_config']['prontera_nosotros'];
                $p_nos['label'] = trim(str_replace(['👥', '  '], ['', ' '], $p_nos['label'] ?? 'Nosotros')) ?: 'Nosotros';
                if (!empty($_GET['prontera_disable_nosotros']) || strpos($p_nos['label'], '👥') !== false || $p_nos['label'] === 'Nosotros') {
                    $p_nos['enabled'] = false;
                }
                $opts['catalogo_beta_category_config']['prontera_nosotros'] = $p_nos;
                update_option(self::SPA_OPT_KEY, $opts);
            }
            self::purge_all_cache();
            if (isset($_GET['prontera_diag'])) {
                $diag = [
                    'status' => 'success',
                    'message' => 'Caché purgada correctamente.',
                    'nosotros_config' => $opts['catalogo_beta_category_config']['prontera_nosotros'] ?? 'not_set',
                    'time' => date('Y-m-d H:i:s'),
                ];
                echo json_encode($diag, JSON_PRETTY_PRINT);
                exit;
            }
            if (!empty($_GET['prontera_direct_redirect'])) {
                wp_redirect(admin_url('admin.php?page=prontera-spa'));
                exit;
            }
        }
    }

    public static function ajax_purge_cache() {
        check_ajax_referer('prontera_purge_cache_nonce', 'nonce');
        if (!self::can_manage()) {
            wp_send_json_error(['message' => 'No autorizado.'], 403);
        }
        self::purge_all_cache();
        wp_send_json_success(['message' => 'Caché global purgada exitosamente (LiteSpeed & Hostinger CDN).']);
    }

    public static function purge_all_cache() {
        // 1. LiteSpeed Cache Plugin
        if (class_exists('\LiteSpeed\Purge')) {
            try { \LiteSpeed\Purge::purge_all(); } catch(\Throwable $e) {}
        }
        if (class_exists('LiteSpeed_Cache_Purge')) {
            try { \LiteSpeed_Cache_Purge::purge_all(); } catch(\Throwable $e) {}
        }
        if (has_action('litespeed_purge_all')) {
            do_action('litespeed_purge_all');
        }
        if (has_action('litespeed_purge_url')) {
            do_action('litespeed_purge_url', home_url('/'));
            do_action('litespeed_purge_url', home_url('/tienda/'));
            do_action('litespeed_purge_url', home_url('/categoria-producto/prueba/'));
        }

        // 2. LiteSpeed Direct Headers
        if (!headers_sent()) {
            header('X-LiteSpeed-Purge: *');
            header('X-LiteSpeed-Cache-Control: no-cache, no-store, must-revalidate, max-age=0');
            header('Cache-Control: no-cache, no-store, must-revalidate, max-age=0');
        }

        // 3. WordPress Core Object Cache
        if (function_exists('wp_cache_flush')) {
            wp_cache_flush();
        }

        // 4. OPcache reset
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }

        // 5. Hostinger Cache / CDN
        if (class_exists('\Hostinger\WpPlugin\Cache\Purge')) {
            try { \Hostinger\WpPlugin\Cache\Purge::purge_all(); } catch(\Throwable $e) {}
        }
        if (has_action('hostinger_purge_cache')) {
            do_action('hostinger_purge_cache');
        }

        // 6. W3 Total Cache / WP Super Cache / WP Rocket / Autoptimize
        if (function_exists('w3tc_flush_all')) {
            w3tc_flush_all();
        }
        if (function_exists('wp_cache_clear_cache')) {
            wp_cache_clear_cache();
        }
        if (function_exists('rocket_clean_domain')) {
            rocket_clean_domain();
        }
        if (class_exists('AutoptimizeCache')) {
            AutoptimizeCache::clearall();
        }
        if (function_exists('cloudflare_purge_cache')) {
            try { cloudflare_purge_cache(); } catch (\Throwable $e) {}
        }
        if (has_action('cloudflare_purge_everything')) {
            do_action('cloudflare_purge_everything');
        }

        // 7. Prontera Internal Transients
        delete_transient('koux_cat_beta_categories');
    }

    public static function maybe_run_daily_backup() {
        if (defined('WP_INSTALLING') && WP_INSTALLING) {
            return;
        }

        $today = date('Y-m-d');
        $last_daily = get_option('prontera_spa_last_daily_backup_date', '');
        if ($last_daily === $today) {
            return;
        }

        $history = get_option('prontera_spa_backups_history', []);
        if (is_array($history) && !empty($history)) {
            $first_snap_date = $history[0]['date_str'] ?? (!empty($history[0]['timestamp']) ? date('Y-m-d', $history[0]['timestamp']) : '');
            if ($first_snap_date === $today) {
                update_option('prontera_spa_last_daily_backup_date', $today, 'no');
                return;
            }
        }

        self::run_daily_auto_backup();
    }

    public static function run_daily_auto_backup() {
        $today = date('Y-m-d');
        $current_opts = get_option(self::SPA_OPT_KEY, self::default_spa_options());
        if (is_array($current_opts) && !empty($current_opts)) {
            self::create_snapshot($current_opts, 'Backup Diario Automático');
            update_option('prontera_spa_last_daily_backup_date', $today, 'no');
        }
    }

    public static function create_snapshot($spa_options, $note = 'Versión Automática') {
        if (!is_array($spa_options) || empty($spa_options)) {
            return;
        }

        $clean_opts = $spa_options;
        unset($clean_opts['api_key'], $clean_opts['api_secret'], $clean_opts['max_skew_seconds']);

        $history = get_option('prontera_spa_backups_history', []);
        if (!is_array($history)) $history = [];

        $now = time();
        if (!empty($history[0]['timestamp']) && ($now - $history[0]['timestamp']) < 5) {
            return;
        }

        $snap_id = 'snap_' . $now . '_' . substr(md5(uniqid()), 0, 4);

        $sync_opts = get_option('koux_wc_sync_options', []);
        if (is_array($sync_opts)) {
            unset($sync_opts['api_key'], $sync_opts['api_secret'], $sync_opts['max_skew_seconds']);
        }
        $price_opts = get_option('koux_price_sync_options', []);
        if (is_array($price_opts)) {
            unset($price_opts['api_key'], $price_opts['api_secret']);
        }

        $new_snap = [
            'id'                           => $snap_id,
            'timestamp'                    => $now,
            'date_str'                     => date('Y-m-d', $now),
            'time_str'                     => date('Y-m-d H:i:s', $now),
            'note'                         => $note,
            'spa_options'                  => $clean_opts,
            'koux_wc_sync_options'         => $sync_opts,
            'koux_price_sync_options'      => $price_opts,
            'koux_size_chart_category_map' => get_option('koux_size_chart_category_map', []),
            'prontera_analytics_options'   => get_option('prontera_analytics_options', []),
        ];

        array_unshift($history, $new_snap);
        self::purge_old_snapshots($history);
        update_option('prontera_spa_backups_history', $history, 'no');
    }

    public static function purge_old_snapshots(&$history) {
        if (!is_array($history) || empty($history)) {
            $history = [];
            return;
        }

        $today = date('Y-m-d');
        $by_date = [];

        foreach ($history as $snap) {
            if (!is_array($snap) || empty($snap['timestamp'])) continue;
            $d_str = !empty($snap['date_str']) ? $snap['date_str'] : date('Y-m-d', $snap['timestamp']);
            if (!isset($by_date[$d_str])) {
                $by_date[$d_str] = [];
            }
            $by_date[$d_str][] = $snap;
        }

        $purged = [];

        foreach ($by_date as $d_str => $snaps) {
            usort($snaps, function($a, $b) {
                return ($b['timestamp'] ?? 0) <=> ($a['timestamp'] ?? 0);
            });

            if ($d_str === $today) {
                foreach ($snaps as $s) {
                    $purged[] = $s;
                }
            } else {
                $purged[] = $snaps[0];
            }
        }

        usort($purged, function($a, $b) {
            return ($b['timestamp'] ?? 0) <=> ($a['timestamp'] ?? 0);
        });

        $history = array_slice($purged, 0, 100);
    }

    public static function render_admin_dark_styles() {
        ?>
        <style>
            body.wp-admin,
            #wpbody,
            #wpbody-content,
            #wpcontent,
            #wpwrap {
                background-color: #09090b !important;
                color: #f4f4f5 !important;
            }
            .koux-admin-wrap { color: #f4f4f5; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; }
            .koux-admin-wrap .card { background: #18181b; border: 1px solid rgba(255,255,255,0.08); border-radius: 12px; padding: 20px; color: #f4f4f5; }
            .koux-admin-wrap h2, .koux-admin-wrap h3 { color: #f4f4f5; font-weight: 600; }
            .koux-admin-wrap table.form-table th { color: #a1a1aa; font-size: 13px; font-weight: 500; }
            .koux-admin-wrap input[type=text], .koux-admin-wrap input[type=number], .koux-admin-wrap input[type=url], .koux-admin-wrap select, .koux-admin-wrap textarea {
                background: #27272a !important; border: 1px solid rgba(255,255,255,0.1) !important; color: #f4f4f5 !important; border-radius: 8px !important; padding: 8px 12px !important; font-size: 13px !important;
            }
            .koux-admin-wrap input[type=text]:focus, .koux-admin-wrap input[type=number]:focus, .koux-admin-wrap input[type=url]:focus, .koux-admin-wrap select:focus, .koux-admin-wrap textarea:focus {
                border-color: #3b82f6 !important; outline: none !important; box-shadow: 0 0 0 2px rgba(59, 130, 246, 0.2) !important;
            }
            .koux-split-container { display: flex; gap: 20px; flex-wrap: wrap; }
            .koux-controls-column { flex: 1; min-width: 320px; }
            .koux-preview-column { width: 380px; min-width: 300px; position: sticky; top: 32px; align-self: flex-start; }
            
            /* Botón Flotante Global de Guardar */
            .pn-floating-save-wrap {
                position: fixed;
                bottom: 24px;
                right: 24px;
                z-index: 999999;
                display: flex;
                align-items: center;
                gap: 8px;
            }
            .pn-floating-save-btn {
                background: #f4f4f5;
                color: #09090b !important;
                font-weight: 600;
                font-size: 13px;
                padding: 8px 16px;
                border-radius: 8px;
                border: 1px solid rgba(255,255,255,0.2);
                cursor: pointer;
                box-shadow: 0 8px 20px rgba(0, 0, 0, 0.28);
                display: inline-flex;
                align-items: center;
                gap: 8px;
                transition: background-color 0.15s ease, transform 0.15s ease;
            }
            .pn-floating-save-btn:hover {
                background: #e4e4e7;
            }
            .pn-floating-save-btn:active {
                transform: scale(0.98);
            }
            .pn-floating-save-btn.pn-saving {
                background: #3f3f46;
                color: #f4f4f5 !important;
                border-color: rgba(255,255,255,0.12);
                cursor: wait;
            }
            .pn-floating-save-btn.pn-saved {
                background: #059669;
                color: #ffffff !important;
                border-color: #047857;
            }
            .pn-save-kbd {
                background: rgba(0, 0, 0, 0.12);
                color: #52525b;
                font-size: 11px;
                font-weight: 500;
                padding: 2px 6px;
                border-radius: 4px;
                margin-left: 4px;
                border: 1px solid rgba(0, 0, 0, 0.1);
            }

            /* Toast Notificación Flotante */
            .pn-toast {
                position: fixed;
                bottom: 80px;
                right: 24px;
                z-index: 999999;
                background: #18181b;
                border: 1px solid rgba(255,255,255,0.12);
                box-shadow: 0 12px 28px rgba(0, 0, 0, 0.35);
                border-radius: 8px;
                padding: 12px 16px;
                display: flex;
                align-items: center;
                gap: 12px;
                max-width: 400px;
                color: #f4f4f5;
                transform: translateY(16px);
                opacity: 0;
                transition: transform 0.2s ease-out, opacity 0.2s ease-out;
                pointer-events: auto;
            }
            .pn-toast.pn-toast--show {
                transform: translateY(0);
                opacity: 1;
            }
            .pn-toast-icon {
                width: 28px;
                height: 28px;
                border-radius: 6px;
                background: rgba(37, 99, 235, 0.15);
                border: 1px solid #2563eb;
                color: #60a5fa;
                display: flex;
                align-items: center;
                justify-content: center;
                font-size: 14px;
                font-weight: 700;
                flex-shrink: 0;
            }
            .pn-toast-title {
                font-size: 13px;
                font-weight: 600;
                color: #f9fafb;
                margin-bottom: 2px;
            }
            .pn-toast-msg {
                font-size: 11px;
                color: #9ca3af;
                line-height: 1.35;
            }
            .pn-toast-close {
                background: transparent;
                border: none;
                color: #9ca3af;
                font-size: 18px;
                cursor: pointer;
                padding: 0 4px;
                line-height: 1;
                transition: color 0.15s;
            }
            .pn-toast-close:hover {
                color: #ffffff;
            }
            .pn-toast.pn-toast--error {
                border-color: #991b1b;
            }
            .pn-toast.pn-toast--error .pn-toast-icon {
                background: rgba(220, 38, 38, 0.15);
                border-color: #dc2626;
                color: #f87171;
            }

            /* ══════ 🎛PRONTERA ACCORDION PICKER FLOWBITE STYLE ══════ */
            .prontera-collapsible-picker {
                background: #1f2937;
                border: 1px solid #374151;
                border-radius: 8px;
                margin-bottom: 16px;
                overflow: hidden;
                transition: border-color 0.15s;
            }
            .prontera-collapsible-picker.is-open {
                border-color: #3b82f6;
            }
            .pcp-header {
                padding: 12px 16px;
                display: flex;
                align-items: center;
                justify-content: space-between;
                gap: 14px;
                cursor: pointer;
                background: #111827;
                user-select: none;
                transition: background 0.15s;
            }
            .pcp-header:hover {
                background: #1e293b;
            }
            .pcp-current-info {
                display: flex;
                flex-direction: column;
                gap: 2px;
                flex: 1;
            }
            .pcp-current-badge {
                font-size: 10px;
                font-weight: 700;
                text-transform: uppercase;
                letter-spacing: 0.05em;
                color: #93c5fd;
                background: #1e3a8a;
                border: 1px solid #1d4ed8;
                padding: 2px 6px;
                border-radius: 4px;
                align-self: flex-start;
            }
            .pcp-current-title {
                font-size: 13px;
                font-weight: 600;
                color: #f9fafb;
                display: flex;
                align-items: center;
                gap: 8px;
            }
            .pcp-current-desc {
                font-size: 11px;
                color: #9ca3af;
            }
            .pcp-current-preview {
                background: #111827;
                border: 1px solid #374151;
                border-radius: 6px;
                padding: 6px 12px;
                min-width: 130px;
                height: 40px;
                display: flex;
                align-items: center;
                justify-content: center;
            }
            .pcp-toggle-btn {
                background: #374151;
                border: 1px solid #4b5563;
                color: #f9fafb;
                padding: 6px 12px;
                border-radius: 6px;
                font-size: 11px;
                font-weight: 600;
                cursor: pointer;
                display: inline-flex;
                align-items: center;
                gap: 6px;
                transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease, opacity 0.15s ease;
                white-space: nowrap;
            }
            .pcp-header:hover .pcp-toggle-btn {
                background: #2563eb;
                border-color: #1d4ed8;
                color: #ffffff;
            }
            .pcp-body {
                padding: 16px;
                background: #1f2937;
                border-top: 1px solid #374151;
                display: none;
            }
            .prontera-collapsible-picker.is-open .pcp-body {
                display: block;
            }
            .pcp-grid {
                display: grid;
                grid-template-columns: repeat(auto-fill, minmax(240px, 1fr));
                gap: 12px;
            }
            .pcp-card {
                background: #111827;
                border: 1px solid #374151;
                border-radius: 8px;
                padding: 12px;
                cursor: pointer;
                display: flex;
                flex-direction: column;
                gap: 8px;
                transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease, opacity 0.15s ease;
                position: relative;
            }
            .pcp-card:hover {
                border-color: #4b5563;
                background: #1f2937;
            }
            .pcp-card.active {
                border-color: #3b82f6;
                background: rgba(37, 99, 235, 0.1);
                box-shadow: 0 0 0 1px #3b82f6;
            }
            .pcp-card input[type=radio] {
                position: absolute;
                opacity: 0;
                pointer-events: none;
            }
            .pcp-card-header {
                display: flex;
                align-items: center;
                justify-content: space-between;
            }
            .pcp-card-title {
                font-size: 12px;
                font-weight: 600;
                color: #f9fafb;
                display: flex;
                align-items: center;
                gap: 6px;
            }
            .pcp-card-badge {
                font-size: 9px;
                font-weight: 700;
                background: #374151;
                color: #9ca3af;
                padding: 2px 6px;
                border-radius: 4px;
            }
            .pcp-card.active .pcp-card-badge {
                background: #1e3a8a;
                color: #93c5fd;
            }
            .pcp-card-desc {
                font-size: 11px;
                color: #9ca3af;
                line-height: 1.35;
            }
            .pcp-card-preview {
                background: #111827;
                border: 1px solid #374151;
                border-radius: 6px;
                padding: 6px;
                height: 44px;
                display: flex;
                align-items: center;
                justify-content: center;
                overflow: hidden;
            }
            .pn-quick-nav-bar {
                background: #1f2937;
                border: 1px solid #374151;
                border-radius: 8px;
                padding: 10px 16px;
                margin-bottom: 20px;
                display: flex;
                gap: 8px;
                align-items: center;
                flex-wrap: wrap;
                position: sticky;
                top: 48px;
                z-index: 99;
                box-shadow: 0 1px 3px rgba(0,0,0,0.1);
            }
            .pn-quick-anchor-btn {
                background: #111827;
                color: #9ca3af;
                border: 1px solid #374151;
                padding: 5px 12px;
                border-radius: 6px;
                font-size: 12px;
                font-weight: 500;
                text-decoration: none;
                transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease, transform 0.15s ease;
            }
            .pn-quick-anchor-btn:hover {
                background: #374151;
                color: #ffffff;
                border-color: #4b5563;
            }

            /* Keyframes de Demostración Real en Vivo */
            @keyframes vAnimPriceUnfold {
                0%, 100% { max-width: 32px; opacity: 0.7; }
                50% { max-width: 140px; opacity: 1; }
            }
            @keyframes vAnimTitleOverlay {
                0%, 10% { transform: translateY(-16px); color: #ffd700; opacity: 0; }
                50%, 90% { transform: translateY(0); color: #ffffff; opacity: 1; }
                100% { transform: translateY(0); opacity: 1; }
            }
            @keyframes vAnimSlideFade {
                0%, 10% { transform: translateY(12px); opacity: 0; }
                40%, 90% { transform: translateY(0); opacity: 1; }
                100% { transform: translateY(0); opacity: 1; }
            }
            @keyframes vAnimBlurIn {
                0%, 10% { filter: blur(4px); opacity: 0.2; color: #93c5fd; }
                40%, 90% { filter: blur(0); opacity: 1; color: #ffffff; }
                100% { filter: blur(0); opacity: 1; }
            }
            @keyframes vAnimMaskReveal {
                0%, 10% { clip-path: polygon(0 100%, 100% 100%, 100% 100%, 0 100%); opacity: 0.3; }
                40%, 90% { clip-path: polygon(0 0, 100% 0, 100% 100%, 0 100%); opacity: 1; }
                100% { clip-path: polygon(0 0, 100% 0, 100% 100%, 0 100%); }
            }
            @keyframes vAnimElasticPop {
                0%, 10% { transform: scale(0.5); opacity: 0; }
                45% { transform: scale(1.15); opacity: 1; }
                60%, 90% { transform: scale(1); opacity: 1; }
                100% { transform: scale(1); }
            }
            @keyframes vAnimTypewriterGlow {
                0%, 10% { width: 0; opacity: 0.5; color: #93c5fd; }
                50%, 90% { width: 100px; opacity: 1; color: #ffffff; }
                100% { width: 100px; }
            }
            @keyframes vAnimFlip3D {
                0%, 10% { transform: perspective(250px) rotateX(90deg); opacity: 0; }
                45%, 90% { transform: perspective(250px) rotateX(0deg); opacity: 1; }
                100% { transform: perspective(250px) rotateX(0deg); }
            }
            @keyframes vAnimShineSweep {
                0%, 10% { background-position: -120px 0; }
                50%, 90% { background-position: 120px 0; }
                100% { background-position: 120px 0; }
            }
        </style>
        <?php
        if (class_exists('Prontera_Admin_UI')) {
            Prontera_Admin_UI::render_styles();
        }
        ?>
        <script>
        window.togglePronteraPicker = function(pickerId) {
            var el = document.getElementById(pickerId);
            if (!el) return;
            var isOpen = el.classList.toggle('is-open');
            var btnText = el.querySelector('.pcp-btn-text');
            var btnIcon = el.querySelector('.pcp-btn-icon');
            if (btnIcon) btnIcon.textContent = isOpen ? '▲' : '▼';
            if (btnText && btnText.getAttribute('data-text-close')) {
                btnText.textContent = isOpen ? btnText.getAttribute('data-text-close') : btnText.getAttribute('data-text-open');
            }
        };

        window.selectPronteraPickerCard = function(cardEl, pickerId) {
            if (!cardEl) return;
            var picker = document.getElementById(pickerId);
            if (!picker) return;
            var radio = cardEl.querySelector('input[type="radio"]');
            if (radio) {
                radio.checked = true;
                picker.querySelectorAll('.pcp-card').forEach(function(c) { c.classList.remove('active'); });
                cardEl.classList.add('active');

                // Actualizar resumen en la cabecera
                var titleText = cardEl.getAttribute('data-title') || cardEl.querySelector('.pcp-card-title')?.innerText || '';
                var descText  = cardEl.getAttribute('data-desc') || cardEl.querySelector('.pcp-card-desc')?.innerText || '';
                var demoHtml  = cardEl.querySelector('.pcp-card-preview')?.innerHTML || '';

                var curTitle = picker.querySelector('.pcp-current-title');
                var curDesc  = picker.querySelector('.pcp-current-desc');
                var curPrev  = picker.querySelector('.pcp-current-preview');

                if (curTitle) curTitle.innerHTML = titleText;
                if (curDesc) curDesc.innerText = descText;
                if (curPrev) curPrev.innerHTML = demoHtml;

                if (typeof updateCBPreview === 'function') updateCBPreview();
                if (typeof updateNosotrosLivePreview === 'function') updateNosotrosLivePreview();
                try {
                    radio.dispatchEvent(new Event('change', { bubbles: true }));
                } catch(err){}
            }
        };
        window.selectVCard = function(cardEl, ev) {
            if (!cardEl) return;
            var radio = cardEl.querySelector('input[type="radio"]');
            if (radio) {
                radio.checked = true;
                var grid = cardEl.closest('.cb-vgrid') || cardEl.parentElement;
                if (grid) {
                    grid.querySelectorAll('.cb-vcard').forEach(function(c) { c.classList.remove('active'); });
                }
                cardEl.classList.add('active');
                if (typeof updateCBPreview === 'function') updateCBPreview();
                if (typeof updateNosotrosLivePreview === 'function') updateNosotrosLivePreview();
                if (typeof updateNosotrosPreview === 'function') updateNosotrosPreview();
                try {
                    radio.dispatchEvent(new Event('change', { bubbles: true }));
                } catch(err){}
                return;
            }
            var chk = cardEl.querySelector('input[type="checkbox"]');
            if (chk) {
                if (cardEl.tagName !== 'LABEL') {
                    chk.checked = !chk.checked;
                }
                setTimeout(function() {
                    if (chk.checked) {
                        cardEl.classList.add('active');
                    } else {
                        cardEl.classList.remove('active');
                    }
                    var badge = cardEl.querySelector('.cb-vcard-badge');
                    if (badge) {
                        badge.textContent = chk.checked ? '✓ Activo' : '+ Elegir';
                    }
                    if (typeof updateCBPreview === 'function') updateCBPreview();
                    if (typeof updateNosotrosPreview === 'function') updateNosotrosPreview();
                }, 10);
                return;
            }
        };

        document.addEventListener('change', function(e) {
            if (!e.target) return;
            if (e.target.matches('.cb-vcard input[type="checkbox"]')) {
                var card = e.target.closest('.cb-vcard');
                if (card) {
                    if (e.target.checked) {
                        card.classList.add('active');
                    } else {
                        card.classList.remove('active');
                    }
                    var badge = card.querySelector('.cb-vcard-badge');
                    if (badge) {
                        badge.textContent = e.target.checked ? '✓ Activo' : '+ Elegir';
                    }
                }
            } else if (e.target.matches('.cb-vcard input[type="radio"]')) {
                var card = e.target.closest('.cb-vcard');
                if (card) {
                    var grid = card.closest('.cb-vgrid') || card.parentElement;
                    if (grid) {
                        grid.querySelectorAll('.cb-vcard').forEach(function(c) { c.classList.remove('active'); });
                    }
                    card.classList.add('active');
                }
            }
        });

        // ══════ TRACKING DE CAMBIOS & FORMATEO DE HORA ESPAÑOL ══════
        var pronteraModifiedFeatures = new Set();

        function getFieldFriendlyName(el) {
            if (!el) return '';
            var label = el.closest('label')?.innerText?.trim() ||
                        el.closest('.cb-admin-field')?.querySelector('label')?.innerText?.trim() ||
                        el.closest('.cb-vcard')?.querySelector('.cb-vcard-title')?.innerText?.trim() ||
                        el.closest('tr')?.querySelector('th label')?.innerText?.trim() ||
                        el.closest('.cb-admin-section')?.querySelector('h3, h4, h5')?.innerText?.trim();
            if (label) {
                label = label.replace(/^[\p{Emoji}\s\d\.\-—]+/u, '').trim();
                if (label.length > 28) label = label.substring(0, 26) + '...';
                return label;
            }
            var name = el.getAttribute('name') || '';
            name = name.replace(/.*\[([^\]]+)\]$/, '$1').replace('catalogo_beta_', '').replace(/_/g, ' ');
            return name ? name.charAt(0).toUpperCase() + name.slice(1) : '';
        }

        document.addEventListener('input', function(e) {
            if (e.target && e.target.closest('.koux-dashboard-content')) {
                var name = getFieldFriendlyName(e.target);
                if (name) pronteraModifiedFeatures.add(name);
            }
        });
        document.addEventListener('change', function(e) {
            if (e.target && e.target.closest('.koux-dashboard-content')) {
                var name = getFieldFriendlyName(e.target);
                if (name) pronteraModifiedFeatures.add(name);
            }
        });

        function formatPronteraSpanishTime(date) {
            var hours = date.getHours();
            var minutes = String(date.getMinutes()).padStart(2, '0');
            var seconds = String(date.getSeconds()).padStart(2, '0');
            var ampm = hours >= 12 ? 'p. m.' : 'a. m.';
            hours = hours % 12;
            hours = hours ? hours : 12;
            var strHours = String(hours).padStart(2, '0');
            return strHours + ':' + minutes + ':' + seconds + ' ' + ampm;
        }

        // ══════ GUARDADO ASÍNCRONO AJAX GLOBAL SIN RECARGA ══════
        window.pronteraGlobalAjaxSave = function(e) {
            if (e && e.preventDefault) e.preventDefault();

            var activeForm = document.querySelector('#cb-admin-form') ||
                             document.querySelector('#prontera-identidad-form') ||
                             document.querySelector('#prontera-inyectar-form') ||
                             document.querySelector('#prontera-wholesale-form') ||
                             document.querySelector('#koux-size-chart-admin-form') ||
                             document.querySelector('#n-admin-form') ||
                             document.querySelector('#prontera-nosotros-form') ||
                             document.querySelector('#px-admin-form') ||
                             document.querySelector('#v-admin-form') ||
                             document.querySelector('.koux-dashboard-content form[action="options.php"]');

            if (!activeForm) {
                showPronteraToast('No hay formulario editable en esta vista.', 'error', 'Sin cambios pendientes');
                return;
            }

            var btn = document.getElementById('prontera-global-save-btn');
            var topBtn = document.getElementById('pn-topbar-save-btn');
            if (btn) {
                btn.classList.remove('pn-saved');
                btn.classList.add('pn-saving');
                btn.disabled = true;
                var icon = btn.querySelector('.pn-save-icon');
                var spin = btn.querySelector('.pn-save-spinner');
                var text = btn.querySelector('.pn-save-text');
                if (icon) icon.style.display = 'none';
                if (spin) spin.style.display = 'inline';
                if (text) text.textContent = 'Guardando...';
            }
            if (topBtn) {
                topBtn.disabled = true;
            }

            if (typeof prepareAdminSubmit === 'function') {
                try { prepareAdminSubmit(); } catch(err) {}
            }

            // Aislamiento hermético: deshabilitar temporalmente inputs dentro de secciones ocultas (.hidden-by-filter)
            // para que new FormData() solo serialice los controles visibles de la pestaña actual.
            var disabledInputs = [];
            var hiddenSections = activeForm.querySelectorAll('.hidden-by-filter');
            hiddenSections.forEach(function(sec) {
                var els = sec.querySelectorAll('input, select, textarea');
                els.forEach(function(el) {
                    if (!el.disabled) {
                        el.disabled = true;
                        disabledInputs.push(el);
                    }
                });
            });

            var formData = new FormData(activeForm);

            // Re-habilitar los elementos para no afectar la interfaz visual ni búsquedas live
            disabledInputs.forEach(function(el) {
                el.disabled = false;
            });

            var actionUrl = activeForm.getAttribute('action') || 'options.php';

            fetch(actionUrl, {
                method: 'POST',
                body: formData,
                headers: {
                    'X-Requested-With': 'XMLHttpRequest'
                }
            })
            .then(function(res) {
                if (btn) {
                    btn.classList.remove('pn-saving');
                    btn.classList.add('pn-saved');
                    btn.disabled = false;
                    var icon = btn.querySelector('.pn-save-icon');
                    var spin = btn.querySelector('.pn-save-spinner');
                    var text = btn.querySelector('.pn-save-text');
                    if (spin) spin.style.display = 'none';
                    if (icon) icon.style.display = 'inline';
                    if (text) text.textContent = 'Guardado';

                    setTimeout(function() {
                        btn.classList.remove('pn-saved');
                        if (text) text.textContent = 'Guardar cambios';
                    }, 2500);
                }
                if (topBtn) topBtn.disabled = false;

                var now = new Date();
                var timeStr = formatPronteraSpanishTime(now);
                var message = '';

                if (pronteraModifiedFeatures.size > 0) {
                    var items = Array.from(pronteraModifiedFeatures);
                    var previewItems = items.slice(0, 3).join(', ');
                    if (items.length > 3) previewItems += ' y ' + (items.length - 3) + ' más';
                    message = 'Guardado en: ' + previewItems + ' (' + timeStr + ')';
                    pronteraModifiedFeatures.clear();
                } else {
                    message = 'Configuración confirmada (' + timeStr + ')';
                }

                showPronteraToast(message, 'success', 'Cambios guardados');
            })
            .catch(function(err) {
                if (btn) {
                    btn.classList.remove('pn-saving');
                    btn.disabled = false;
                    var icon = btn.querySelector('.pn-save-icon');
                    var spin = btn.querySelector('.pn-save-spinner');
                    var text = btn.querySelector('.pn-save-text');
                    if (spin) spin.style.display = 'none';
                    if (icon) icon.style.display = 'inline';
                    if (text) text.textContent = 'Reintentar';
                }
                if (topBtn) topBtn.disabled = false;
                showPronteraToast('No se pudo guardar: ' + (err.message || 'Error de red'), 'error', 'Error al guardar');
            });
        };

        var pronteraToastTimeout;
        window.showPronteraToast = function(msg, type, title) {
            type = type || 'success';
            var toast = document.getElementById('prontera-floating-toast');
            if (!toast) return;

            clearTimeout(pronteraToastTimeout);
            toast.className = 'pn-toast ' + (type === 'error' ? 'pn-toast--error' : 'pn-toast--success');
            var iconEl = toast.querySelector('.pn-toast-icon');
            var titleEl = toast.querySelector('.pn-toast-title');
            var msgEl = toast.querySelector('.pn-toast-msg');

            if (iconEl) iconEl.textContent = (type === 'error' ? '!' : '✓');
            if (titleEl) titleEl.textContent = title || (type === 'error' ? 'Error al guardar' : '¡Cambios Guardados Exitosamente!');
            if (msgEl) msgEl.textContent = msg;

            toast.style.display = 'flex';
            setTimeout(function() {
                toast.classList.add('pn-toast--show');
            }, 10);

            pronteraToastTimeout = setTimeout(function() {
                closePronteraToast();
            }, 4800);
        };

        window.closePronteraToast = function() {
            var toast = document.getElementById('prontera-floating-toast');
            if (!toast) return;
            toast.classList.remove('pn-toast--show');
            setTimeout(function() {
                toast.style.display = 'none';
            }, 350);
        };

        window.pronteraPurgeGlobalCache = function(btn) {
            if (!btn) btn = document.getElementById('pn-purge-cache-btn');
            var origHtml = btn ? btn.innerHTML : '';
            if (btn) {
                btn.disabled = true;
                btn.textContent = 'Purgando...';
            }
            var formData = new FormData();
            formData.append('action', 'prontera_purge_cache');
            formData.append('nonce', '<?php echo esc_js(wp_create_nonce('prontera_purge_cache_nonce')); ?>');

            fetch('<?php echo esc_url(admin_url('admin-ajax.php')); ?>', {
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                body: formData
            })
            .then(function(r) { return r.json(); })
            .then(function(data) {
                if (btn) {
                    btn.disabled = false;
                    btn.textContent = 'Caché purgada';
                    setTimeout(function() {
                        btn.innerHTML = origHtml || 'Purgar caché';
                    }, 2600);
                }
                showPronteraToast('Caché global purgada en LiteSpeed, Hostinger CDN y transients SPA', 'success', 'Caché purgada');
            })
            .catch(function(err) {
                if (btn) {
                    btn.disabled = false;
                    btn.innerHTML = origHtml || 'Purgar caché';
                }
                showPronteraToast('Error de conexión al purgar la caché', 'error', 'Error al purgar');
            });
        };

        // Atajo de teclado: Ctrl+S / Cmd+S
        document.addEventListener('keydown', function(e) {
            if ((e.ctrlKey || e.metaKey) && e.key === 's') {
                e.preventDefault();
                pronteraGlobalAjaxSave();
            }
        });

        // Interceptar envío de cualquier formulario en .koux-dashboard-content
        document.addEventListener('submit', function(e) {
            if (e.target && e.target.closest('.koux-dashboard-content')) {
                var action = e.target.getAttribute('action') || '';
                if (action.includes('options.php')) {
                    e.preventDefault();
                    pronteraGlobalAjaxSave(e);
                }
            }
        });
        </script>
        <?php
    }

private static function render_size_chart_tab($opts) {
        $size_chart_urls = $opts['size_chart_urls'] ?? [];
        $btn_text  = $opts['size_chart_button_text'] ?? '📐 Tabla de Talles';
        $btn_color = $opts['size_chart_button_text_color'] ?? '#000000';
        $btn_bg    = $opts['size_chart_button_bg_color'] ?? '#eeee22';
        $coords_fem  = !empty($opts['size_chart_coords_fem'])  ? $opts['size_chart_coords_fem']  : self::default_size_chart_coords_fem();
        $coords_masc = !empty($opts['size_chart_coords_masc']) ? $opts['size_chart_coords_masc'] : self::default_size_chart_coords_masc();
        $default_fem  = self::default_size_chart_coords_fem();
        $default_masc = self::default_size_chart_coords_masc();
        $categories = get_terms([
            'taxonomy'   => 'product_cat',
            'hide_empty' => false,
            'orderby'    => 'name',
            'order'      => 'ASC',
        ]);
        ?>
        <form method="post" action="options.php" id="koux-size-chart-admin-form">
            <?php settings_fields(self::SPA_OPT_GROUP); ?>

            <!-- Inputs ocultos que transmiten el JSON de coordenadas al guardar -->
            <input type="hidden" id="input_sc_coords_fem" name="<?php echo esc_attr(self::SPA_OPT_KEY); ?>[size_chart_coords_fem]" value="<?php echo esc_attr(json_encode($coords_fem)); ?>" />
            <input type="hidden" id="input_sc_coords_masc" name="<?php echo esc_attr(self::SPA_OPT_KEY); ?>[size_chart_coords_masc]" value="<?php echo esc_attr(json_encode($coords_masc)); ?>" />

            <div class="koux-split-container">
                <div class="koux-controls-column">
                    <div class="card">
                        <h2>Tabla de talles</h2>
                        <p style="color:var(--pn-text-2);font-size:13px;margin-bottom:20px;">
                           Asigná una guía de talles (Masculina, Femenina/Ramona o personalizada) a cada categoría de producto.
                           Si una categoría tiene guía configurada, se muestra el botón en la ficha del producto.
                        </p>

                        <h3>Personalización del Botón</h3>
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
                                                <option value="none" <?php selected($preset_val, 'none'); ?>>🚫 Ninguna (Sin Tabla de Talles)</option>
                                                <option value="custom" <?php selected($preset_val, 'custom'); ?>>URL de Imagen / HTML Personalizado</option>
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
                    </div>
                </div>

                <div class="koux-preview-column">
                    <div class="koux-preview-card">
                        <div class="koux-preview-badge">
                            <span>Previsualización en Vivo</span>
                        </div>
                        <p style="font-size:12px;color:#94a3b8;margin-bottom:16px;">
                            Así es exactamente como se verá el botón en la ficha individual de tu producto en WooCommerce / Prontera SPA:
                        </p>

                        <div class="koux-preview-canvas" style="background:#1f2937;padding:24px;border-radius:8px;border:1px solid #374151;">
                            <div style="width:100%;max-width:320px;background:#111827;border-radius:8px;padding:16px;border:1px solid #374151;text-align:left;">
                                <div style="width:100%;height:140px;background:#1f2937;border-radius:6px;display:flex;align-items:center;justify-content:center;color:#64748b;font-size:32px;margin-bottom:12px;">
                                    👕
                                </div>
                                <div style="font-weight:700;color:#ffffff;font-size:15px;margin-bottom:4px;">Campera de Cuero Koux</div>
                                <div style="color:#2563eb;font-weight:700;font-size:16px;margin-bottom:12px;">$ 185.000 <span style="font-size:12px;color:#64748b;font-weight:normal;">(en efectivo)</span></div>
                                
                                <button type="button" id="size-chart-live-btn" style="width:100%;padding:12px;background:<?php echo esc_attr($btn_bg); ?>;color:<?php echo esc_attr($btn_color); ?>;border:none;border-radius:6px;font-weight:600;font-size:13px;cursor:pointer;transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease, opacity 0.15s ease;box-shadow:0 1px 2px rgba(0,0,0,0.2);">
                                    <?php echo esc_html($btn_text); ?>
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- ═════════════════════════════════════════════════════════════════════ -->
            <!-- 🎛PANEL DE CONTROL DE LÍNEAS DE CORTE Y DESTAQUES SVG                -->
            <!-- ═════════════════════════════════════════════════════════════════════ -->
            <div class="card" style="margin-top:24px;background:#1f2937;border:1px solid #374151;border-radius:8px;padding:24px;">
                <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:14px;margin-bottom:20px;">
                    <div>
                        <h2 style="margin:0 0 6px 0;color:#fff;font-size:18px;display:flex;align-items:center;gap:8px;">
                            <span>🎛</span> Calibrador de Líneas de Corte y Destaques SVG
                        </h2>
                        <p style="color:#94a3b8;font-size:13px;margin:0;">
                            Ajustá en tiempo real las cotas, alturas y radios de cada medida sobre los diagramas vectoriales para que calcen exacto con las prendas.
                        </p>
                    </div>
                    <div style="display:gap:10px;align-items:center;">
                        <!-- Selector de Silueta -->
                        <div class="koux-sc-model-toggle" style="background:#111827;padding:4px;border-radius:6px;border:1px solid #374151;display:flex;gap:4px;">
                            <button type="button" class="sc-tab-btn active" data-model="fem" onclick="switchSizeChartModel('fem')" style="padding:7px 14px;border-radius:4px;border:none;background:#2563eb;color:#fff;font-weight:600;font-size:12px;cursor:pointer;">
                                👗 Femenino (Ramona)
                            </button>
                            <button type="button" class="sc-tab-btn" data-model="masc" onclick="switchSizeChartModel('masc')" style="padding:7px 14px;border-radius:4px;border:none;background:transparent;color:#94a3b8;font-weight:600;font-size:12px;cursor:pointer;">
                                👔 Masculino
                            </button>
                        </div>
                        <button type="button" onclick="resetCurrentModelCoords()" style="padding:8px 14px;border-radius:6px;border:1px solid rgba(239,68,68,0.3);background:rgba(239,68,68,0.12);color:#ef4444;font-size:12px;font-weight:600;cursor:pointer;">
                            ↺ Restablecer Valores
                        </button>
                    </div>
                </div>

                <div style="display:grid;grid-template-columns:1fr 1fr;gap:24px;align-items:start;" id="koux-sc-calibration-grid">
                    <!-- Columna Izquierda: Sliders / Controles de Coordenadas -->
                    <div id="koux-sc-controls-fem" class="sc-controls-panel" style="display:block;">
                        <h3 style="color:#93c5fd;font-size:14px;margin-top:0;margin-bottom:14px;text-transform:uppercase;letter-spacing:0.5px;">
                            Medidas Femeninas (ViewBox: 185 × 185)
                        </h3>
                        <div class="sc-param-group" style="background:#111827;padding:14px;border-radius:6px;border:1px solid #374151;margin-bottom:12px;">
                            <strong style="color:#fff;font-size:13px;display:block;margin-bottom:8px;">1. Contorno de Busto (Elipse)</strong>
                            <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;font-size:12px;color:#cbd5e1;">
                                <label>Centro Y: <span id="val_fem_busto_cy">66</span>
                                    <input type="range" min="30" max="110" step="0.5" id="slider_fem_busto_cy" oninput="updateFemParam('busto', 'cy', this.value)" style="width:100%;">
                                </label>
                                <label>Radio X (Ancho): <span id="val_fem_busto_rx">28</span>
                                    <input type="range" min="10" max="50" step="0.5" id="slider_fem_busto_rx" oninput="updateFemParam('busto', 'rx', this.value)" style="width:100%;">
                                </label>
                            </div>
                        </div>

                        <div class="sc-param-group" style="background:#111827;padding:14px;border-radius:6px;border:1px solid #374151;margin-bottom:12px;">
                            <strong style="color:#fff;font-size:13px;display:block;margin-bottom:8px;">2. Contorno de Cintura (Elipse)</strong>
                            <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;font-size:12px;color:#cbd5e1;">
                                <label>Centro Y: <span id="val_fem_cintura_cy">86</span>
                                    <input type="range" min="60" max="130" step="0.5" id="slider_fem_cintura_cy" oninput="updateFemParam('cintura', 'cy', this.value)" style="width:100%;">
                                </label>
                                <label>Radio X (Ancho): <span id="val_fem_cintura_rx">24</span>
                                    <input type="range" min="10" max="50" step="0.5" id="slider_fem_cintura_rx" oninput="updateFemParam('cintura', 'rx', this.value)" style="width:100%;">
                                </label>
                            </div>
                        </div>

                        <div class="sc-param-group" style="background:#111827;padding:14px;border-radius:6px;border:1px solid #374151;margin-bottom:12px;">
                            <strong style="color:#fff;font-size:13px;display:block;margin-bottom:8px;">3. Contorno de Cadera (Elipse)</strong>
                            <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;font-size:12px;color:#cbd5e1;">
                                <label>Centro Y: <span id="val_fem_cadera_cy">118</span>
                                    <input type="range" min="90" max="150" step="0.5" id="slider_fem_cadera_cy" oninput="updateFemParam('cadera', 'cy', this.value)" style="width:100%;">
                                </label>
                                <label>Radio X (Ancho): <span id="val_fem_cadera_rx">31</span>
                                    <input type="range" min="15" max="60" step="0.5" id="slider_fem_cadera_rx" oninput="updateFemParam('cadera', 'rx', this.value)" style="width:100%;">
                                </label>
                            </div>
                        </div>

                        <div class="sc-param-group" style="background:#111827;padding:14px;border-radius:6px;border:1px solid #374151;margin-bottom:12px;">
                            <strong style="color:#fff;font-size:13px;display:block;margin-bottom:8px;">4. Espalda (Línea Horizontal)</strong>
                            <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;font-size:12px;color:#cbd5e1;">
                                <label>Altura Y: <span id="val_fem_espalda_y">44</span>
                                    <input type="range" min="20" max="80" step="0.5" id="slider_fem_espalda_y" oninput="updateFemParam('espalda', 'y1', this.value); updateFemParam('espalda', 'y2', this.value);" style="width:100%;">
                                </label>
                                <label>Ancho (Extremos X): <span id="val_fem_espalda_w">65</span>
                                    <input type="range" min="30" max="100" step="0.5" id="slider_fem_espalda_w" oninput="updateFemEspaldaWidth(this.value)" style="width:100%;">
                                </label>
                            </div>
                        </div>

                        <div class="sc-param-group" style="background:#111827;padding:14px;border-radius:6px;border:1px solid #374151;margin-bottom:12px;">
                            <strong style="color:#fff;font-size:13px;display:block;margin-bottom:8px;">5. Largo Manga (Cota Lateral)</strong>
                            <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;font-size:12px;color:#cbd5e1;">
                                <label>Extremo Superior Y1: <span id="val_fem_mangas_y1">46</span>
                                    <input type="range" min="20" max="90" step="0.5" id="slider_fem_mangas_y1" oninput="updateFemParam('mangas', 'y1', this.value)" style="width:100%;">
                                </label>
                                <label>Extremo Puño Y2: <span id="val_fem_mangas_y2">164</span>
                                    <input type="range" min="110" max="185" step="0.5" id="slider_fem_mangas_y2" oninput="updateFemParam('mangas', 'y2', this.value)" style="width:100%;">
                                </label>
                            </div>
                        </div>

                        <div class="sc-param-group" style="background:#111827;padding:14px;border-radius:6px;border:1px solid #374151;">
                            <strong style="color:#fff;font-size:13px;display:block;margin-bottom:8px;">6. Largo Prenda (Cota Vertical)</strong>
                            <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;font-size:12px;color:#cbd5e1;">
                                <label>Inicio Cuello Y1: <span id="val_fem_prenda_y1">16</span>
                                    <input type="range" min="5" max="50" step="0.5" id="slider_fem_prenda_y1" oninput="updateFemParam('prenda', 'y1', this.value)" style="width:100%;">
                                </label>
                                <label>Ruedo Inferior Y2: <span id="val_fem_prenda_y2">124</span>
                                    <input type="range" min="80" max="175" step="0.5" id="slider_fem_prenda_y2" oninput="updateFemParam('prenda', 'y2', this.value)" style="width:100%;">
                                </label>
                            </div>
                        </div>
                    </div>

                    <!-- Columna Izquierda: Sliders Masculino -->
                    <div id="koux-sc-controls-masc" class="sc-controls-panel" style="display:none;">
                        <h3 style="color:#93c5fd;font-size:14px;margin-top:0;margin-bottom:14px;text-transform:uppercase;letter-spacing:0.5px;">
                            Medidas Masculinas (ViewBox: 360 × 300)
                        </h3>
                        <div class="sc-param-group" style="background:#111827;padding:14px;border-radius:6px;border:1px solid #374151;margin-bottom:12px;">
                            <strong style="color:#fff;font-size:13px;display:block;margin-bottom:8px;">1. Hombros / Espalda</strong>
                            <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;font-size:12px;color:#cbd5e1;">
                                <label>Altura Y: <span id="val_masc_hombros_y">72</span>
                                    <input type="range" min="40" max="120" step="1" id="slider_masc_hombros_y" oninput="updateMascParam('hombros', 'y1', this.value); updateMascParam('hombros', 'y2', this.value);" style="width:100%;">
                                </label>
                                <label>Ancho (Extremos X): <span id="val_masc_hombros_w">166</span>
                                    <input type="range" min="100" max="220" step="1" id="slider_masc_hombros_w" oninput="updateMascHombrosWidth(this.value)" style="width:100%;">
                                </label>
                            </div>
                        </div>

                        <div class="sc-param-group" style="background:#111827;padding:14px;border-radius:6px;border:1px solid #374151;margin-bottom:12px;">
                            <strong style="color:#fff;font-size:13px;display:block;margin-bottom:8px;">2. Espalda (Ancho de Pecho)</strong>
                            <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;font-size:12px;color:#cbd5e1;">
                                <label>Altura Y: <span id="val_masc_espalda_y">120</span>
                                    <input type="range" min="80" max="170" step="1" id="slider_masc_espalda_y" oninput="updateMascParam('espalda', 'y1', this.value); updateMascParam('espalda', 'y2', this.value);" style="width:100%;">
                                </label>
                                <label>Ancho (Extremos X): <span id="val_masc_espalda_w">106</span>
                                    <input type="range" min="70" max="160" step="1" id="slider_masc_espalda_w" oninput="updateMascEspaldaWidth(this.value)" style="width:100%;">
                                </label>
                            </div>
                        </div>

                        <div class="sc-param-group" style="background:#111827;padding:14px;border-radius:6px;border:1px solid #374151;margin-bottom:12px;">
                            <strong style="color:#fff;font-size:13px;display:block;margin-bottom:8px;">3. Largo Mangas (Cota Lateral)</strong>
                            <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;font-size:12px;color:#cbd5e1;">
                                <label>Inicio Hombro Y1: <span id="val_masc_mangas_y1">82</span>
                                    <input type="range" min="40" max="130" step="1" id="slider_masc_mangas_y1" oninput="updateMascParam('mangas', 'y1', this.value)" style="width:100%;">
                                </label>
                                <label>Puño Manga Y2: <span id="val_masc_mangas_y2">242</span>
                                    <input type="range" min="180" max="290" step="1" id="slider_masc_mangas_y2" oninput="updateMascParam('mangas', 'y2', this.value)" style="width:100%;">
                                </label>
                            </div>
                        </div>

                        <div class="sc-param-group" style="background:#111827;padding:14px;border-radius:6px;border:1px solid #374151;margin-bottom:12px;">
                            <strong style="color:#fff;font-size:13px;display:block;margin-bottom:8px;">4. Largo Prenda (Cota Central)</strong>
                            <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;font-size:12px;color:#cbd5e1;">
                                <label>Inicio Cuello Y1: <span id="val_masc_prenda_y1">36</span>
                                    <input type="range" min="10" max="80" step="1" id="slider_masc_prenda_y1" oninput="updateMascParam('prenda', 'y1', this.value)" style="width:100%;">
                                </label>
                                <label>Ruedo Final Y2: <span id="val_masc_prenda_y2">255</span>
                                    <input type="range" min="180" max="290" step="1" id="slider_masc_prenda_y2" oninput="updateMascParam('prenda', 'y2', this.value)" style="width:100%;">
                                </label>
                            </div>
                        </div>

                        <div class="sc-param-group" style="background:#111827;padding:14px;border-radius:6px;border:1px solid #374151;">
                            <strong style="color:#fff;font-size:13px;display:block;margin-bottom:8px;">5. Contorno Cadera (Ruedo Inferior)</strong>
                            <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;font-size:12px;color:#cbd5e1;">
                                <label>Altura Y: <span id="val_masc_cadera_y">266</span>
                                    <input type="range" min="210" max="295" step="1" id="slider_masc_cadera_y" oninput="updateMascParam('cadera', 'y1', this.value); updateMascParam('cadera', 'y2', this.value);" style="width:100%;">
                                </label>
                                <label>Ancho (Extremos X): <span id="val_masc_cadera_w">110</span>
                                    <input type="range" min="70" max="180" step="1" id="slider_masc_cadera_w" oninput="updateMascCaderaWidth(this.value)" style="width:100%;">
                                </label>
                            </div>
                        </div>
                    </div>

                    <!-- Columna Derecha: Canvas Visual Interactivo SVG -->
                    <div style="background:#111827;padding:20px;border-radius:8px;border:1px solid #374151;text-align:center;">
                        <div style="font-size:11px;color:#64748b;margin-bottom:12px;text-transform:uppercase;letter-spacing:1px;font-weight:700;">
                            Previsualización de Silueta & Destaques en Vivo
                        </div>

                        <!-- Visor Femenino -->
                        <div id="sc-svg-canvas-fem" style="display:flex;justify-content:center;align-items:center;min-height:340px;">
                            <svg id="admin_preview_svg_fem" class="koux-sc-fem-svg" viewBox="0 0 185 185" xmlns="http://www.w3.org/2000/svg" style="max-height:340px;width:100%;max-width:320px;filter:drop-shadow(0 8px 24px rgba(0,0,0,0.5));">
                                '<path class="cls-0" d="m79.9 16.8c-0.7 0.9-2.3 2.2-3.1 2.2-1-0.1-2.6 0.7-3.4 1.7-1.1-0.1-3.5 0.7-4.5 2-1.1-0.2-3.5 0.9-4.2 2v-0.1c-0.9 0-2.8 0.6-3.8 1.9-1.7-0.1-3.4 1-4.2 2.2-1.5 0.7-2.5 3.6-2.3 5-1 0.7-1.9 2.8-1.8 4.6-0.9 0.7-1.6 3.2-1.2 4.5-1 0.8-2.2 2.9-1.5 4.8-1.1 0.9-2.2 3.8-1.3 5.4-1.3 1.3-2.1 3.4-1.2 5-1 1.4-1.4 4.4-0.5 5.4 0 0-2.3 10.9-3.2 20.3-1.3 14.9-2.5 30.5-2.7 35.9-1.3 1.3-1.5 7.5-0.2 10.1-1.4 2.3-1.2 7.6 0.3 9.8-1 1.9-1.4 6.6 0.2 8.4-1.1 2.6-1.4 6.5-0.1 8.7-0.7 2-1.6 7.6-0.4 8.6 0 0 4.8 1.4 7.7 1.2l10.7-2.2 3-1.5c0.2-1.8 0.4-9.5 0.8-12.3-0.1-3.5-1-6.6-0.5-9.3s-0.4-2.1-0.1-9.7c0.4-4.4 0.4-12 0.4-12-0.3 3.5 1.8 4.9 11.4 6.5l5.7 0.9 17 0.4 4.2 0.3c13.6-0.2 29.3-1.9 29.1-9.8v-1.2"/>' +
'<path class="cls-0" d="m125.4 83c-0.4 2.9-1.4 10-0.9 12.6 2.4 8.5 2.7 11.6 4.5 17.5l1.5 4.6c0.2 2.5 0.7 1.8 0.5 1.5l0.1-0.7c0-1.6-0.3 1.7-0.1 0.1l0.1-0.9v2.6-3.8c0-1.6-0.1 1.3 0 0.5s0 0.5 0 0.5"/>' +
'<path class="cls-0" d="m63.3 119c-0.9-1.1-5.2-0.7-9.5 1-4.4 1.1-8.6 1.9-12.9-0.3"/>' +
'<path class="cls-0" d="m64.3 108.7-1 10.1c4.3 4 12.4 6.3 21.9 6.4l10.6 0.4h2.5c6.7 0.6 27.4 0.1 31.3-8l0.6-0.8"/>' +
'<path class="cls-0" d="m41.2 147.9c3.8 0.8 6.8 1.1 12.9-0.3"/>' +
'<path class="cls-0" d="m41.1 139.4c2.9 0.7 6.8 0.9 12.7 0"/>' +
'<path class="cls-0" d="m40.9 129.7c2.1 0.8 7.8 1 12.4 0"/>' +
'<path class="cls-0" d="m41.2 156.6c3.6 1.3 7.7 1.3 13.3-0.2"/>' +
'<path class="cls-0" d="m79.9 16.8c-0.3 3-9.5 16.1-10.2 20.3l1.8 3.2h3.9l8.7-16"/>' +
'<path class="cls-0" d="m81.1 12.7c0.7 5.9 2.1 11 5.3 15.9 2.4 4 5 9.5 10.3 17.9 1 1.4 7.5 14.6 9 21.5l24.1-18 3.1-3 1.9-5.8-0.4 1.4v-0.3-0.1-0.1-0.2-0.2l0.1-0.1 0.9-5.9c-2.5-3.8-8.7-6.4-14.3-9.2l-8.1-10.4-1.8-2.6c-3.3-3.6-6.2-3.6-14.3-3.7-6.9 0.3-13.7-0.7-15.9 3.4l-0.3 2.2"/>' +
'<path class="cls-0" d="m82.4 19c6.2-1.8 19.2-2.9 28.1 0.5"/>' +
'<path class="cls-0" d="m80.9 12.7c0.6-2.2 3.1-3 6.2-3h8.9c6-0.2 12.3-0.1 15.1 3.2l-0.6 9.5c-3 5.5-6.3 17.1-11.7 28.6"/>' +
'<path class="cls-0" d="m61.2 45.7c1.6 3.4 4.9 16 5.6 22.9l2.8 16.1 0.1 1.2-1.3 7.1c-0.6 2.3-3.5 7-3.7 9-0.1 2.1-0.2 9.1-0.7 9.5l0.1-6.3c-1.7-10.2 0-14.4 0-20.8 1.5-5.3 0.4-4.5 0.8-9.5 0.9-1.2 1.4-2.2 1.9-5.7"/>' +
'<path class="cls-0" d="m61.2 45.7c4.4 5.2 6.7 10.1 11.7 24.4 1.4 4.4 1.3 7.6 2.1 11.8"/>' +
'<path class="cls-0" d="m132.2 47.8c-6.3 8.3-10.7 15.1-13.8 31.1v0.6l-0.3 2.2"/>' +
'<path class="cls-0" d="m131.6 51.5c3.6 8.2 4.6 12.9 4.3 12.5 1.6 10.1 0 34.4-1.3 60-0.2 14.1-3.5 31.7-3.6 43h0.1c2 1 6.9 2.5 10.3 0.5 0.6-0.3 1.5-1.3 1.5-1.3 0.3-0.6 0.3-0.1-0.1 0.2 0.4-0.3 0.3-5.4-0.3-9.4 1.1-1.3 1.5-6.1 0.5-8.4 1.1-1.3 1.6-4.7 0.5-7.4 1.4-1.2 1.7-5.6 0.5-8.6 1-1 1.7-7 0.5-9.6 1.1-12.9 1-22.1-1.5-57.5 0.9-0.8 0.7-3.4-0.1-5.5 0.8-1.5 0.3-4.3-0.9-5.5 1.1-1.9 0.5-3.9-0.6-5.5 0.8-1.5 0.2-3.6-0.9-4.6 0.7-1.5 0.1-3.7-0.7-4.7 0.4-1.8-0.3-3.6-1.4-4.7 0.5-1.5-0.5-4.6-1.9-5-0.4-1.4-2.8-2.5-3.5-2.4-1-1.2-2.4-2.5-4.6-2.4-1-1.1-2.4-2.1-5-1.8-1.5-1.3-2.5-2.2-4.4-1.8-0.6-0.6-2.4-1.6-2.9-1.5"/>' +
'<path class="cls-0" d="m111.1 13.1c2.6 5.6 17.5 22.3 17.1 23.5l-4.4 2.9-13.7-16.9"/>' +
'<path class="cls-0" d="m126 38.1 8.6 5.3c0.6 0.5 0.6 0 0.2 0.7l-29.4 23.1"/>' +
'<path class="cls-0" d="m72.9 40.4-6.8 6.7v0.3c17.1 8.7 32.6 12.6 39.4 18.6v2.2l-0.8-0.8 0.8 0.3v-0.6l0.1 0.9 0.1 1 29-22-0.1-0.5v-0.1l0.2-0.2v-0.1c0.9-1 1.1-1.5-0.1-2.5l-4.5-2.7"/>' +
'<path class="cls-0" d="m58.8 34.4c0.9-1.5 4.8-3.8 19.1-12.3"/>' +
'<path class="cls-0" d="m134.4 46.9-2.8 10.1-5.2 18.9-0.2 3.2-0.5 2.9c0.1 3.1 1.2 14.7 1.2 15"/>' +
'<path class="cls-0" d="m54.8 165-1.4-35.7 2.1-42.9c0.6-8.8 3-15.5 3.6-21.8 0.8-5 4-12.7 4-12.9l-1.1-4.8"/>' +
'<path class="cls-0" d="m61.1 46-7 19.6c-0.3 0.4-0.5 0.9-1.1 0.8l-6.1-2.8"/>' +
'<path class="cls-0" d="m54.9 33.6 4.2 2.4 0.7 0.3"/>' +
'<polyline class="cls-0" points="52.6 38.4 60.1 41.9 60.2 41.9"/>' +
'<path class="cls-0" d="m51.4 42.7 9 4.5h0.2"/>' +
'<path class="cls-0" d="m49.7 47.5 9 4.1h0.1"/>' +
'<path class="cls-0" d="m48.5 52.9 8.3 3.2"/>' +
'<line class="cls-0" x1="47.2" x2="55.2" y1="57.9" y2="61.2"/>' +
'<path class="cls-0" d="m133.5 46.9 6.1 19.5c0.3 0.6 1 0.6 1.5 0.5l1.5-0.5h0.1l0.1-0.1h0.1 0.1l0.1-0.1 0.9-0.3"/>' +
'<path class="cls-0" d="m139.2 29.9"/>' +
'<path class="cls-0" d="m138.3 30-3.9 12.6s-0.6 2.1 0.4 4.4"/>' +
'<path class="cls-0" d="m138.4 35.1-4 1.9"/>' +
'<line class="cls-0" x1="139.8" x2="133.4" y1="38.6" y2="41.5"/>' +
'<path class="cls-0" d="m140.5 44.4-7.1 2.8"/>' +
'<path class="cls-0" d="m141.4 49-6.9 2.7"/>' +
'<path class="cls-0" d="m142 54.5-6.1 1.9"/>' +
'<path class="cls-0" d="m143.1 59.7-6.2 2.2"/>' +
'<path class="cls-0" d="m134.2 156.6"/>' +
'<path class="cls-1" d="m52.1 120.4c0.9-14.3 1.1-29.8 2-38.5 2.6-15.8 4.7-25 8-31.9l0.4-1"/>' +
'<path class="cls-1" d="m135.9 123.9c-0.5-20.3 3-34.9 1.8-54.9-0.7-7.3-3.3-14.3-6-21l0.4-1.1"/>' +
'<path class="cls-1" d="m73.6 83c-0.9-5-1-7.6-1.9-10.7-2.6-7.8-5.2-16.6-8.6-22.4"/>' +
'<path class="cls-1" d="m119 80c1.2-7.6 4.1-20.5 12.4-30"/>' +
'<path class="cls-1" d="m95.9 127.2c2.3-19.6 8.6-41.7 8.5-57.8"/>' +
'<path class="cls-1" d="m101.8 127.5 2.2-17.1 5.6-31.2c1.5-6.6 4.3-14.3 5.4-19.3"/>' +
'<path class="cls-0" d="m134.2 156.6"/>' +
'<path class="cls-0" d="m132.1 167.4c-2.1-0.8-4.7-2-5.2-3.2-0.5-2.2 0.3-1.8 0.8-11 0.7-6 1.9-9.3 2.3-12.3l0.9-2.8c0.8-2.2-0.4-7.4 0.2-10.5l0.3-1.9-0.3-9.3"/>' +
'<path class="cls-0" d="m134.2 156.6c2.7 0.9 6.3 1.3 8.4 0.4l0.3-0.1h0.1v-0.1h0.1"/>' +
'<path class="cls-0" d="m132.7 27.4-1.7 4.7h-0.1"/>' +
'<line class="cls-0" x1="127.9" x2="128" y1="29" y2="29"/>' +
'<path class="cls-0" d="m126.4 24-0.2-0.1"/>' +
'<path class="cls-0" d="m122.1 26.6 1.3-3.2"/>' +
'<path class="cls-0" d="m118.7 24c0.3-1.3 0.1-0.4 0.7-2.3v-0.1"/>' +
'<path class="cls-0" d="m60.6 26.7 2.1 4.4h0.2"/>' +
'<path class="cls-0" d="m56.9 28.7c0.8 1.4 1.7 4.9 2 6.7l0.2 2.1 2.1 8.2"/>' +
'<polyline class="cls-0" points="64.4 24.7 66.5 28.7 66.6 29"/>' +
'<path class="cls-0" d="m68.9 22.9 1.8 3.5v0.1"/>' +
'<path class="cls-0" d="m73.2 20.7 1.5 3.3h0.2"/>' +
'<polyline class="cls-0" points="76.9 19.1 77.9 22.1 78.1 22"/>' +
'<path class="cls-1" d="m41.4 118.7c4.5 1.8 7.7 1.5 12.6 0.3 3.1-0.6 5.4-2.1 9.1-1.1"/>' +
'<path class="cls-5" d="m64.4 109.1c2 3.4 8.1 6 17.1 6.8l14.6 0.6h6.9c7.4-0.1 20.9-1.4 24.1-6.9"/>' +
'<path class="cls-0" d="m64.4 108.4c2.6 3 8.2 4.7 13.7 5.6l19.4 1 4.6-0.3c7.6-0.3 22.1-2.3 24.9-7.7"/>' +
'<path class="cls-1" d="m63.1 119c3.8 4.1 14.3 6.4 21.4 6.2l11.4 0.4h6.3c6.5-0.1 23.7-0.6 27.2-7.7"/>' +
'<path class="cls-0" d="m134.2 124.1"/>' +
'<path class="cls-3" d="m134.2 124c2.8 1.6 6.3 1.2 10.3-0.6"/>' +
'<path class="cls-1" d="m135.1 123.6c2.9 0.8 6.4 0 9.5-1.2"/>' +
'<path class="cls-0" d="m133.9 148.4c3.2 0.8 6.2 1.1 9.3 0.3"/>' +
'<path class="cls-0" d="m133.4 141.1c3 0.5 7.1 1.4 10.1 0.4"/>' +
'<path class="cls-0" d="m133.6 132.7c3.9 0.7 7.5 1.2 10.5-0.1"/>' +
'<path class="cls-2" d="m81.3 13.6c0.4 4.5 0.2 5.3-1.1 8l-8.3 15.3v0.1m2.5 2.3 8.8-14.8 0.2-1.5"/>' +
'<path class="cls-2" d="m111.4 15.6c3.5 7.3 13.8 16.5 15.5 20.1h0.1v0.1"/>' +
'<path class="cls-2" d="m110.9 20.5 3.8 5.9 8.8 11.6h0.1"/>' +
'<path class="cls-5" d="m105.1 65.2c6.4-4.1 26.8-18.6 27.6-20.8l-7.3-5"/>' +
'<path class="cls-2" d="m74.4 40.6-5.4 6.3c7.5 4.1 14.2 6.7 24.5 10.8 4.6 1.7 8.6 4.4 10.9 6.3"/>' +
'<path class="cls-6" d="m74.1 40.3-5.1 6.6 23.9 10.8c4.7 1.7 9.5 4.2 12.1 7.3l-0.1 0.6"/>' +
'<circle class="cls-6" cx="72.9" cy="46.4" r="1.6"/>' +
'<circle class="cls-6" cx="73.4" cy="36.9" r="1.4"/>' +
'<ellipse class="cls-4" cx="79.7" cy="25.7" rx="1.1" ry="1.1"/>' +
'<circle class="cls-6" cx="116.4" cy="25.6" r="1.2"/>' +
'<circle class="cls-6" cx="124.5" cy="35.7" r="1.2"/>' +
'<circle class="cls-6" cx="128.4" cy="44.5" r="1.6"/>' +
'<path class="cls-6" d="m70.4 49.4"/>' +
'<path class="cls-7" d="m82.5 27.5c1.2-0.5 2.4 0 1.7 1.1-1.5 2.4-7.2 9.1-8.5 11.1"/>' +
'<path class="cls-6" d="m113.5 27.5c-0.4 0.1-1.4 0.6-1 1.2 1 1.7 5 5.4 7.7 7.4"/>' +
'<polygon class="cls-8" points="66.6 49.5 67 48.4 82.9 56 94.5 60.5 100.1 63.2 104.6 66.5 106.2 68.9 105.4 69.6 101.9 66.7 96.6 64 85.2 59.1 75.7 54"/>' +
'<polygon class="cls-4" points="79.5 110.9 76.1 111.2 73.6 82.9 76.1 82.4"/>' +
'<circle class="cls-6" cx="74.4" cy="87.7" r=".6"/>' +
'<path class="cls-4" d="m74 86.9-0.6-4 2.2-0.3s0.5 2.5-0.1 2.8c-0.8 0-0.6-0.3-0.6-0.3l-0.2-1.4-0.5 0.2 0.3 1.8 0.7 0.4v0.7h-1l-0.2 0.1z"/>' +
'<polygon class="cls-4" points="73.2 94.2 74.5 94.4 74.1 88.9 74.7 88.5 73.5 82.9 72.4 82.9"/>' +
'<polygon class="cls-6" points="76.7 110.4 82.4 109.9 74.6 111.1"/>' +
'<line class="cls-6" x1="74.2" x2="76.2" y1="89.4" y2="110.6"/>' +
'<polygon class="cls-6" points="75.9 86.1 77.9 110.1 77.4 110.2 77.2 109.9 76.4 110 74.4 86.2"/>' +
'<path class="cls-6" d="m75 88.1-0.4 2 0.3 0.1-0.2 0.7h0.3v0.6l0.1 0.2-0.1 0.2 0.1 0.2-0.1 0.3 0.2 0.1-0.1 0.5h0.1v0.5h0.3l-0.4 0.4 0.4 0.5-0.3 0.1 0.3 0.1-0.1 0.3 0.1 0.3-0.3 0.3 0.4 0.2-0.2 0.2 0.2 0.1v0.5h0.3l-0.3 0.4h0.3l-0.2 0.2 0.4 0.1-0.4 0.4 0.4 0.1-0.2 0.3 0.3 0.2-0.3 0.4 0.3 0.4v0.1l-0.2 0.1 0.1 0.5h0.3l-0.3 0.3 0.3 0.1-0.3 0.4 0.4 0.2-0.4 0.2 0.5 0.3-0.2 0.3 0.2 0.1-0.2 0.4 0.2 0.2-0.2 0.2 0.3 0.2-0.1 0.4h0.1v0.4l0.3 0.1-0.3 0.1 0.3 0.3-0.1 0.3h0.1l-0.3 0.4 0.4 0.1-0.2 0.4 0.2 0.4-0.1 0.1h0.2l-0.2 0.4 0.4 0.2-0.3 0.2 0.4 0.2-0.3 0.3 0.3 0.2-0.1 0.4h0.2l-0.2 0.2 0.2 0.3-0.1 0.4 0.4 0.1-0.3 0.4h0.5"/>' +
'<polygon class="cls-4" points="113.6 109.9 117 110.4 119.9 81.5 117.1 81.1"/>' +
'<circle class="cls-6" cx="118.7" cy="87.4" r=".5"/>' +
'<path class="cls-4" d="m119 86.4 0.9-3.8-2-0.6s-0.7 2.6 0 2.9l0.6-0.2 0.2-1.3h0.5l-0.2 1.7-0.6 0.6 0.1 0.7h0.9z"/>' +
'<polygon class="cls-4" points="119.2 93.5 117.9 93.6 118.4 87.7 118 87.5 118.4 81.5 120.5 81.7"/>' +
'<polygon class="cls-6" points="115.6 109.6 110.2 109.6 117.1 109.9"/>' +
'<line class="cls-6" x1="118.1" x2="116.4" y1="89.4" y2="110.9"/>' +
'<polygon class="cls-6" points="117.1 85.7 115 109 116 109.1 116.2 108.9 116.6 108.9 118.6 85.9"/>' +
'<path class="cls-6" d="m117.6 87.6 0.4 2.3-0.3 0.1 0.3 0.7h-0.3v0.7 0.2l0.2 0.1-0.2 0.3 0.2 0.2-0.3 0.2v0.5h-0.1v0.3l-0.1 0.2 0.2 0.2-0.2 0.5 0.1 0.1-0.1 0.4-0.3 0.1 0.3 0.3-0.3 0.2 0.3 0.3-0.3 0.2v0.4h-0.2l0.2 0.4-0.2 0.2 0.2 0.2-0.2 0.1v0.5h-0.3l0.4 0.4h-0.4l0.3 0.5-0.3 0.1 0.1 0.1-0.1 0.4-0.2 0.1 0.2 0.3-0.2 0.2 0.2 0.3-0.2 0.2v0.5l-0.2 0.1 0.2 0.4-0.3 0.3 0.5 0.1-0.5 0.2 0.1 0.3-0.1 0.4 0.3 0.2-0.4 0.1v0.4h-0.1l0.3 0.4-0.3 0.1 0.2 0.5-0.2 0.3 0.2 0.2-0.4 0.1 0.2 0.4-0.2 0.4 0.2 0.1-0.3 0.4 0.4 0.1-0.5 0.3 0.2 0.2v0.4l-0.1 0.1v0.5"/>' +
'<path class="cls-4" d="m97.2 127.5 3.3-24.9 6-31.6-0.4 0.1 3.1 1.9-4.5 24-4.5 30.6"/>' +
'<path class="cls-6" d="m101 112.2-0.4 4.8-0.7 7.5-1.9-0.3 0.6-6.6 1.9-14.2 4-22.7 2.2-9.3"/>' +
'<polygon class="cls-6" points="107.9 75.9 106.9 77.5 107 84.5 108.5 84.5 108.6 77.9"/>' +
'<path class="cls-4" d="m106.5 75.4 0.4-2.2c0-0.2 2-0.2 2-0.1s0.1 2.5-0.7 2.6h-0.3l-0.2-1.7h-0.3l-0.2 1.5-0.5 0.1v0.9h1.3l-0.1 0.5s0 0.5-0.5 0.6c-0.8 0-1-1.2-1-1.2"/>' +
'<ellipse class="cls-6" cx="107.6" cy="78.5" rx=".5" ry=".5"/>' +
'<polygon class="cls-6" points="98 124.2 98.1 122.6 100 122.6 99.7 124.4"/>' +
'<path class="cls-6" d="m98.6 122.6 0.8-7.2 3.2-19.8 4-18 0.5-0.1-3.6 18.5-3.5 26.6"/>' +
'<path class="cls-7" d="m44.4 166.1 0.1 1 0.5 0.5s1.2-0.5 1.2-0.7"/>' +
'<polygon class="cls-6" points="44.1 167.7 46 167.7 45.7 173.9 43.7 173.7"/>' +
'<circle class="cls-6" cx="45.1" cy="168.4" r=".5"/>' +
'<circle class="cls-6" cx="45.2" cy="167" r=".6"/>' +
'<path class="cls-7" d="m139.1 167.6 0.9 0.8c0.1 0.1 1.1-0.9 1.2-1.2 0.2-0.2 0-0.5 0-0.5"/>' +
'<polygon class="cls-6" points="141.5 169 139.2 169 139.6 175.1 141.4 175"/>' +
'<circle class="cls-6" cx="140.1" cy="169.6" r=".6"/>' +
'<circle class="cls-6" cx="140.2" cy="168.1" r=".5"/>' +
'<path class="cls-5" d="m108.2 73 4.8-11.3"/>' +
'<polygon class="cls-6" points="106.9 72.4 106.6 72.4 111.4 63 111.9 62.5"/>' +
                                <g id="admin_fem_highlights_group"></g>
                            </svg>
                        </div>

                        <!-- Visor Masculino -->
                        <div id="sc-svg-canvas-masc" style="display:none;justify-content:center;align-items:center;min-height:340px;">
                            <svg id="admin_preview_svg_masc" viewBox="0 0 360 300" xmlns="http://www.w3.org/2000/svg" style="max-height:340px;width:100%;max-width:360px;filter:drop-shadow(0 8px 24px rgba(0,0,0,0.5));">
                                <g transform="translate(10, 0)">
                                    <!-- Base Jacket -->
                                    <path class="sc-jacket-base" d="M145 36 C157 24, 193 24, 205 36 L202 54 C185 47, 165 47, 148 54 Z" fill="none" stroke="rgba(255,255,255,0.4)" stroke-width="2" />
                                    <circle cx="184" cy="42" r="3" fill="#ffffff" stroke="none" />
                                    <line class="sc-jacket-detail" x1="175" y1="54" x2="175" y2="255" stroke="rgba(255,255,255,0.3)" stroke-width="2" />
                                    <line class="sc-jacket-detail" x1="126" y1="110" x2="158" y2="110" stroke="rgba(255,255,255,0.3)" stroke-width="2.5" />
                                    <line class="sc-jacket-detail" x1="192" y1="110" x2="224" y2="110" stroke="rgba(255,255,255,0.3)" stroke-width="2.5" />
                                    <line class="sc-jacket-detail" x1="134" y1="180" x2="134" y2="235" stroke="rgba(255,255,255,0.3)" stroke-width="2.5" />
                                    <line class="sc-jacket-detail" x1="216" y1="180" x2="216" y2="235" stroke="rgba(255,255,255,0.3)" stroke-width="2.5" />
                                    <path class="sc-jacket-base" d="M122 120 L120 255 L230 255 L228 120 Z" fill="none" stroke="rgba(255,255,255,0.4)" stroke-width="2" />
                                    <g id="admin_masc_highlights_group"></g>
                                </g>
                            </svg>
                        </div>
                    </div>
                </div>
            </div>
        </form>

        <script>
        var currentSCModel = 'fem';
        var currentCoordsFem = <?php echo json_encode($coords_fem); ?>;
        var currentCoordsMasc = <?php echo json_encode($coords_masc); ?>;
        var defaultCoordsFem = <?php echo json_encode($default_fem); ?>;
        var defaultCoordsMasc = <?php echo json_encode($default_masc); ?>;

        function switchSizeChartModel(model) {
            currentSCModel = model;
            var tabBtns = document.querySelectorAll('.sc-tab-btn');
            tabBtns.forEach(function(b) {
                if (b.getAttribute('data-model') === model) {
                    b.classList.add('active');
                    b.style.background = '#2563eb';
                    b.style.color = '#fff';
                } else {
                    b.classList.remove('active');
                    b.style.background = 'transparent';
                    b.style.color = '#94a3b8';
                }
            });
            document.getElementById('koux-sc-controls-fem').style.display = model === 'fem' ? 'block' : 'none';
            document.getElementById('koux-sc-controls-masc').style.display = model === 'masc' ? 'block' : 'none';
            document.getElementById('sc-svg-canvas-fem').style.display = model === 'fem' ? 'flex' : 'none';
            document.getElementById('sc-svg-canvas-masc').style.display = model === 'masc' ? 'flex' : 'none';
            renderAdminHighlights();
        }

        function updateFemParam(part, prop, val) {
            val = parseFloat(val);
            if (!currentCoordsFem[part]) currentCoordsFem[part] = {};
            currentCoordsFem[part][prop] = val;
            var labelSpan = document.getElementById('val_fem_' + part + '_' + prop);
            if (labelSpan) labelSpan.textContent = val;
            renderAdminHighlights();
            syncCoordsToHiddenInputs();
        }

        function updateFemEspaldaWidth(w) {
            w = parseFloat(w);
            var center = 92.5;
            currentCoordsFem.espalda.x1 = Math.round((center - w / 2) * 10) / 10;
            currentCoordsFem.espalda.x2 = Math.round((center + w / 2) * 10) / 10;
            document.getElementById('val_fem_espalda_w').textContent = w;
            renderAdminHighlights();
            syncCoordsToHiddenInputs();
        }

        function updateMascParam(part, prop, val) {
            val = parseFloat(val);
            if (!currentCoordsMasc[part]) currentCoordsMasc[part] = {};
            currentCoordsMasc[part][prop] = val;
            var labelSpan = document.getElementById('val_masc_' + part + '_' + prop);
            if (labelSpan) labelSpan.textContent = val;
            renderAdminHighlights();
            syncCoordsToHiddenInputs();
        }

        function updateMascHombrosWidth(w) {
            w = parseFloat(w);
            var center = 175;
            currentCoordsMasc.hombros.x1 = Math.round(center - w / 2);
            currentCoordsMasc.hombros.x2 = Math.round(center + w / 2);
            document.getElementById('val_masc_hombros_w').textContent = w;
            renderAdminHighlights();
            syncCoordsToHiddenInputs();
        }

        function updateMascEspaldaWidth(w) {
            w = parseFloat(w);
            var center = 175;
            currentCoordsMasc.espalda.x1 = Math.round(center - w / 2);
            currentCoordsMasc.espalda.x2 = Math.round(center + w / 2);
            document.getElementById('val_masc_espalda_w').textContent = w;
            renderAdminHighlights();
            syncCoordsToHiddenInputs();
        }

        function updateMascCaderaWidth(w) {
            w = parseFloat(w);
            var center = 175;
            currentCoordsMasc.cadera.x1 = Math.round(center - w / 2);
            currentCoordsMasc.cadera.x2 = Math.round(center + w / 2);
            document.getElementById('val_masc_cadera_w').textContent = w;
            renderAdminHighlights();
            syncCoordsToHiddenInputs();
        }

        function syncCoordsToHiddenInputs() {
            document.getElementById('input_sc_coords_fem').value = JSON.stringify(currentCoordsFem);
            document.getElementById('input_sc_coords_masc').value = JSON.stringify(currentCoordsMasc);
        }

        function resetCurrentModelCoords() {
            if (confirm('¿Restablecer las líneas de corte a las coordenadas de fábrica?')) {
                if (currentSCModel === 'fem') {
                    currentCoordsFem = JSON.parse(JSON.stringify(defaultCoordsFem));
                    initFemSliders();
                } else {
                    currentCoordsMasc = JSON.parse(JSON.stringify(defaultCoordsMasc));
                    initMascSliders();
                }
                renderAdminHighlights();
                syncCoordsToHiddenInputs();
            }
        }

        function initFemSliders() {
            var c = currentCoordsFem;
            if (c.busto) {
                document.getElementById('slider_fem_busto_cy').value = c.busto.cy;
                document.getElementById('val_fem_busto_cy').textContent = c.busto.cy;
                document.getElementById('slider_fem_busto_rx').value = c.busto.rx;
                document.getElementById('val_fem_busto_rx').textContent = c.busto.rx;
            }
            if (c.cintura) {
                document.getElementById('slider_fem_cintura_cy').value = c.cintura.cy;
                document.getElementById('val_fem_cintura_cy').textContent = c.cintura.cy;
                document.getElementById('slider_fem_cintura_rx').value = c.cintura.rx;
                document.getElementById('val_fem_cintura_rx').textContent = c.cintura.rx;
            }
            if (c.cadera) {
                document.getElementById('slider_fem_cadera_cy').value = c.cadera.cy;
                document.getElementById('val_fem_cadera_cy').textContent = c.cadera.cy;
                document.getElementById('slider_fem_cadera_rx').value = c.cadera.rx;
                document.getElementById('val_fem_cadera_rx').textContent = c.cadera.rx;
            }
            if (c.espalda) {
                document.getElementById('slider_fem_espalda_y').value = c.espalda.y1;
                document.getElementById('val_fem_espalda_y').textContent = c.espalda.y1;
                var w = Math.round(c.espalda.x2 - c.espalda.x1);
                document.getElementById('slider_fem_espalda_w').value = w;
                document.getElementById('val_fem_espalda_w').textContent = w;
            }
            if (c.mangas) {
                document.getElementById('slider_fem_mangas_y1').value = c.mangas.y1;
                document.getElementById('val_fem_mangas_y1').textContent = c.mangas.y1;
                document.getElementById('slider_fem_mangas_y2').value = c.mangas.y2;
                document.getElementById('val_fem_mangas_y2').textContent = c.mangas.y2;
            }
            if (c.prenda) {
                document.getElementById('slider_fem_prenda_y1').value = c.prenda.y1;
                document.getElementById('val_fem_prenda_y1').textContent = c.prenda.y1;
                document.getElementById('slider_fem_prenda_y2').value = c.prenda.y2;
                document.getElementById('val_fem_prenda_y2').textContent = c.prenda.y2;
            }
        }

        function initMascSliders() {
            var c = currentCoordsMasc;
            if (c.hombros) {
                document.getElementById('slider_masc_hombros_y').value = c.hombros.y1;
                document.getElementById('val_masc_hombros_y').textContent = c.hombros.y1;
                var w = Math.round(c.hombros.x2 - c.hombros.x1);
                document.getElementById('slider_masc_hombros_w').value = w;
                document.getElementById('val_masc_hombros_w').textContent = w;
            }
            if (c.espalda) {
                document.getElementById('slider_masc_espalda_y').value = c.espalda.y1;
                document.getElementById('val_masc_espalda_y').textContent = c.espalda.y1;
                var w = Math.round(c.espalda.x2 - c.espalda.x1);
                document.getElementById('slider_masc_espalda_w').value = w;
                document.getElementById('val_masc_espalda_w').textContent = w;
            }
            if (c.mangas) {
                document.getElementById('slider_masc_mangas_y1').value = c.mangas.y1;
                document.getElementById('val_masc_mangas_y1').textContent = c.mangas.y1;
                document.getElementById('slider_masc_mangas_y2').value = c.mangas.y2;
                document.getElementById('val_masc_mangas_y2').textContent = c.mangas.y2;
            }
            if (c.prenda) {
                document.getElementById('slider_masc_prenda_y1').value = c.prenda.y1;
                document.getElementById('val_masc_prenda_y1').textContent = c.prenda.y1;
                document.getElementById('slider_masc_prenda_y2').value = c.prenda.y2;
                document.getElementById('val_masc_prenda_y2').textContent = c.prenda.y2;
            }
            if (c.cadera) {
                document.getElementById('slider_masc_cadera_y').value = c.cadera.y1;
                document.getElementById('val_masc_cadera_y').textContent = c.cadera.y1;
                var w = Math.round(c.cadera.x2 - c.cadera.x1);
                document.getElementById('slider_masc_cadera_w').value = w;
                document.getElementById('val_masc_cadera_w').textContent = w;
            }
        }

        function renderAdminHighlights() {
            var femG = document.getElementById('admin_fem_highlights_group');
            if (femG) {
                var fb = currentCoordsFem.busto   || {cx: 92.5, cy: 66, rx: 28, ry: 10, text_y: 60, label: 'Contorno Busto'};
                var fc = currentCoordsFem.cintura || {cx: 92.5, cy: 86, rx: 24, ry: 8,  text_y: 83, label: 'Cont. Cintura'};
                var fcd = currentCoordsFem.cadera || {cx: 92.5, cy: 118, rx: 31, ry: 8, text_y: 115, label: 'Cont. Cadera'};
                var fe = currentCoordsFem.espalda || {x1: 60, y1: 44, x2: 125, y2: 44, text_y: 41, label: 'Espalda'};
                var fm = currentCoordsFem.mangas  || {x1: 34, y1: 46, x2: 24, y2: 164, text_x: 16, text_y: 106, label: 'Largo Manga'};
                var fp = currentCoordsFem.prenda  || {x1: 153, y1: 16, x2: 153, y2: 124, text_x: 160, text_y: 72, label: 'Largo Prenda'};

                femG.innerHTML =
                    '<!-- Busto -->' +
                    '<g>' +
                        '<ellipse cx="' + fb.cx + '" cy="' + fb.cy + '" rx="' + fb.rx + '" ry="' + fb.ry + '" fill="none" stroke="#ef4444" stroke-width="1.4" stroke-dasharray="2.5,1.5" />' +
                        '<line x1="' + (fb.cx - fb.rx) + '" y1="' + fb.cy + '" x2="' + (fb.cx + fb.rx) + '" y2="' + fb.cy + '" stroke="#ef4444" stroke-width="1.4" />' +
                        '<text x="' + fb.cx + '" y="' + (fb.text_y || (fb.cy - 6)) + '" fill="#ef4444" font-size="5.5" font-weight="700" text-anchor="middle">' + (fb.label || 'Contorno Busto') + '</text>' +
                    '</g>' +
                    '<!-- Cintura -->' +
                    '<g>' +
                        '<ellipse cx="' + fc.cx + '" cy="' + fc.cy + '" rx="' + fc.rx + '" ry="' + fc.ry + '" fill="none" stroke="#ef4444" stroke-width="1.4" stroke-dasharray="2.5,1.5" />' +
                        '<line x1="' + (fc.cx - fc.rx) + '" y1="' + fc.cy + '" x2="' + (fc.cx + fc.rx) + '" y2="' + fc.cy + '" stroke="#ef4444" stroke-width="1.4" />' +
                        '<text x="' + fc.cx + '" y="' + (fc.text_y || (fc.cy - 5)) + '" fill="#ef4444" font-size="5.5" font-weight="700" text-anchor="middle">' + (fc.label || 'Cont. Cintura') + '</text>' +
                    '</g>' +
                    '<!-- Cadera -->' +
                    '<g>' +
                        '<ellipse cx="' + fcd.cx + '" cy="' + fcd.cy + '" rx="' + fcd.rx + '" ry="' + fcd.ry + '" fill="none" stroke="#ef4444" stroke-width="1.4" stroke-dasharray="2.5,1.5" />' +
                        '<line x1="' + (fcd.cx - fcd.rx) + '" y1="' + fcd.cy + '" x2="' + (fcd.cx + fcd.rx) + '" y2="' + fcd.cy + '" stroke="#ef4444" stroke-width="1.4" />' +
                        '<text x="' + fcd.cx + '" y="' + (fcd.text_y || (fcd.cy - 5)) + '" fill="#ef4444" font-size="5.5" font-weight="700" text-anchor="middle">' + (fcd.label || 'Cont. Cadera') + '</text>' +
                    '</g>' +
                    '<!-- Espalda -->' +
                    '<g>' +
                        '<line x1="' + fe.x1 + '" y1="' + fe.y1 + '" x2="' + fe.x2 + '" y2="' + fe.y2 + '" stroke="#ef4444" stroke-width="1.4" />' +
                        '<line x1="' + fe.x1 + '" y1="' + (fe.y1 - 3) + '" x2="' + fe.x1 + '" y2="' + (fe.y1 + 3) + '" stroke="#ef4444" stroke-width="1.4" />' +
                        '<line x1="' + fe.x2 + '" y1="' + (fe.y2 - 3) + '" x2="' + fe.x2 + '" y2="' + (fe.y2 + 3) + '" stroke="#ef4444" stroke-width="1.4" />' +
                        '<text x="' + ((fe.x1 + fe.x2) / 2) + '" y="' + (fe.text_y || (fe.y1 - 3)) + '" fill="#ef4444" font-size="5.5" font-weight="700" text-anchor="middle">' + (fe.label || 'Espalda') + '</text>' +
                    '</g>' +
                    '<!-- Manga -->' +
                    '<g>' +
                        '<path d="M' + fm.x1 + ' ' + fm.y1 + ' L' + fm.x2 + ' ' + fm.y2 + '" stroke="#ef4444" stroke-width="1.4" fill="none" />' +
                        '<line x1="' + (fm.x1 - 3) + '" y1="' + fm.y1 + '" x2="' + (fm.x1 + 3) + '" y2="' + fm.y1 + '" stroke="#ef4444" stroke-width="1.4" />' +
                        '<line x1="' + (fm.x2 - 3) + '" y1="' + fm.y2 + '" x2="' + (fm.x2 + 3) + '" y2="' + fm.y2 + '" stroke="#ef4444" stroke-width="1.4" />' +
                        '<text x="' + (fm.text_x || 16) + '" y="' + (fm.text_y || 106) + '" fill="#ef4444" font-size="5.2" font-weight="700" transform="rotate(-90 ' + (fm.text_x || 16) + ' ' + (fm.text_y || 106) + ')" text-anchor="middle">' + (fm.label || 'Largo Manga') + '</text>' +
                    '</g>' +
                    '<!-- Prenda -->' +
                    '<g>' +
                        '<line x1="' + fp.x1 + '" y1="' + fp.y1 + '" x2="' + fp.x2 + '" y2="' + fp.y2 + '" stroke="#ef4444" stroke-width="1.4" />' +
                        '<line x1="' + (fp.x1 - 4) + '" y1="' + fp.y1 + '" x2="' + (fp.x1 + 4) + '" y2="' + fp.y1 + '" stroke="#ef4444" stroke-width="1.4" />' +
                        '<line x1="' + (fp.x2 - 4) + '" y1="' + fp.y2 + '" x2="' + (fp.x2 + 4) + '" y2="' + fp.y2 + '" stroke="#ef4444" stroke-width="1.4" />' +
                        '<text x="' + (fp.text_x || 160) + '" y="' + (fp.text_y || 72) + '" fill="#ef4444" font-size="5.2" font-weight="700" transform="rotate(90 ' + (fp.text_x || 160) + ' ' + (fp.text_y || 72) + ')" text-anchor="middle">' + (fp.label || 'Largo Prenda') + '</text>' +
                    '</g>';
            }

            var mascG = document.getElementById('admin_masc_highlights_group');
            if (mascG) {
                var mh = currentCoordsMasc.hombros || {x1: 92, y1: 72, x2: 258, y2: 72, text_y: 66, label: 'Hombros / Espalda'};
                var me = currentCoordsMasc.espalda || {x1: 122, y1: 120, x2: 228, y2: 120, text_y: 116, label: 'Espalda'};
                var mm = currentCoordsMasc.mangas  || {x1: 315, y1: 82, x2: 325, y2: 242, text_x: 332, text_y: 162, label: 'Largo Mangas'};
                var mp = currentCoordsMasc.prenda  || {x1: 175, y1: 36, x2: 175, y2: 255, text_x: 186, text_y: 150, label: 'Largo Prenda'};
                var mc = currentCoordsMasc.cadera  || {x1: 120, y1: 266, x2: 230, y2: 266, text_y: 282, label: 'Contorno Cadera'};

                mascG.innerHTML =
                    '<!-- 1. Hombros -->' +
                    '<g>' +
                        '<line x1="' + mh.x1 + '" y1="' + mh.y1 + '" x2="' + mh.x2 + '" y2="' + mh.y2 + '" stroke="#ef4444" stroke-width="2" stroke-dasharray="4,3" />' +
                        '<circle cx="' + mh.x1 + '" cy="' + mh.y1 + '" r="3" fill="#ef4444" />' +
                        '<circle cx="' + mh.x2 + '" cy="' + mh.y2 + '" r="3" fill="#ef4444" />' +
                        '<text x="' + ((mh.x1 + mh.x2) / 2) + '" y="' + (mh.text_y || (mh.y1 - 6)) + '" fill="#ef4444" font-size="10" font-weight="700" text-anchor="middle">' + (mh.label || 'Hombros / Espalda') + '</text>' +
                    '</g>' +
                    '<!-- 2. Espalda -->' +
                    '<g>' +
                        '<line x1="' + me.x1 + '" y1="' + me.y1 + '" x2="' + me.x2 + '" y2="' + me.y2 + '" stroke="#ef4444" stroke-width="2.5" />' +
                        '<line x1="' + me.x1 + '" y1="' + (me.y1 - 6) + '" x2="' + me.x1 + '" y2="' + (me.y1 + 6) + '" stroke="#ef4444" stroke-width="2" />' +
                        '<line x1="' + me.x2 + '" y1="' + (me.y2 - 6) + '" x2="' + me.x2 + '" y2="' + (me.y2 + 6) + '" stroke="#ef4444" stroke-width="2" />' +
                        '<text x="' + ((me.x1 + me.x2) / 2) + '" y="' + (me.text_y || (me.y1 - 4)) + '" fill="#ef4444" font-size="10" font-weight="700" text-anchor="middle">' + (me.label || 'Espalda') + '</text>' +
                    '</g>' +
                    '<!-- 3. Mangas -->' +
                    '<g>' +
                        '<path d="M' + mm.x1 + ' ' + mm.y1 + ' L' + mm.x2 + ' ' + mm.y2 + '" stroke="#ef4444" stroke-width="2" fill="none" />' +
                        '<line x1="' + (mm.x1 - 7) + '" y1="' + mm.y1 + '" x2="' + (mm.x1 + 5) + '" y2="' + mm.y1 + '" stroke="#ef4444" stroke-width="2" />' +
                        '<line x1="' + (mm.x2 - 7) + '" y1="' + mm.y2 + '" x2="' + (mm.x2 + 5) + '" y2="' + mm.y2 + '" stroke="#ef4444" stroke-width="2" />' +
                        '<text x="' + (mm.text_x || (mm.x1 + 17)) + '" y="' + (mm.text_y || ((mm.y1 + mm.y2) / 2)) + '" fill="#ef4444" font-size="10" font-weight="700">' + (mm.label || 'Largo Mangas') + '</text>' +
                    '</g>' +
                    '<!-- 4. Largo Prenda -->' +
                    '<g>' +
                        '<line x1="' + mp.x1 + '" y1="' + mp.y1 + '" x2="' + mp.x2 + '" y2="' + mp.y2 + '" stroke="#ef4444" stroke-width="3" />' +
                        '<line x1="' + (mp.x1 - 10) + '" y1="' + mp.y1 + '" x2="' + (mp.x1 + 10) + '" y2="' + mp.y1 + '" stroke="#ef4444" stroke-width="2" />' +
                        '<line x1="' + (mp.x1 - 10) + '" y1="' + mp.y2 + '" x2="' + (mp.x1 + 10) + '" y2="' + mp.y2 + '" stroke="#ef4444" stroke-width="2" />' +
                        '<text x="' + (mp.text_x || (mp.x1 + 11)) + '" y="' + (mp.text_y || ((mp.y1 + mp.y2) / 2)) + '" fill="#ef4444" font-size="10" font-weight="700">' + (mp.label || 'Largo Prenda') + '</text>' +
                    '</g>' +
                    '<!-- 5. Cadera -->' +
                    '<g>' +
                        '<line x1="' + mc.x1 + '" y1="' + mc.y1 + '" x2="' + mc.x2 + '" y2="' + mc.y2 + '" stroke="#ef4444" stroke-width="2" />' +
                        '<line x1="' + mc.x1 + '" y1="' + (mc.y1 - 6) + '" x2="' + mc.x1 + '" y2="' + (mc.y1 + 6) + '" stroke="#ef4444" stroke-width="2" />' +
                        '<line x1="' + mc.x2 + '" y1="' + (mc.y2 - 6) + '" x2="' + mc.x2 + '" y2="' + (mc.y2 + 6) + '" stroke="#ef4444" stroke-width="2" />' +
                        '<text x="' + ((mc.x1 + mc.x2) / 2) + '" y="' + (mc.text_y || (mc.y1 + 16)) + '" fill="#ef4444" font-size="10" font-weight="700" text-anchor="middle">' + (mc.label || 'Contorno Cadera') + '</text>' +
                    '</g>';
            }
        }

        // Inicialización al cargar la pestaña
        document.addEventListener('DOMContentLoaded', function() {
            initFemSliders();
            initMascSliders();
            renderAdminHighlights();
        });
        setTimeout(function() {
            initFemSliders();
            initMascSliders();
            renderAdminHighlights();
        }, 200);
        </script>
        <?php
    }

    private static function ensure_default_size_charts() {
        $opts = self::get_spa_options();
        $size_chart_urls = $opts['size_chart_urls'] ?? [];

        $defaults = [
            'femenino'  => 'html_ramona',
            'femenina'  => 'html_ramona',
            'ramona'    => 'html_ramona',
            'mujer'     => 'html_ramona',
            'masculino' => 'html_masculino',
            'masculina' => 'html_masculino',
            'hombre'    => 'html_masculino',
            'remeras'   => 'html_masculino',
            'pantalones'=> 'html_masculino',
        ];

        $changed = false;
        foreach ($defaults as $slug => $url) {
            $term = get_term_by('slug', $slug, 'product_cat');
            if ($term && !is_wp_error($term) && empty($size_chart_urls[$term->term_id])) {
                $size_chart_urls[$term->term_id] = $url;
                $changed = true;
            }
        }

        if ($changed || empty($opts['size_chart_urls'])) {
            $opts['size_chart_urls'] = $size_chart_urls;
            update_option(self::SPA_OPT_KEY, $opts);
        }
    }

    public static function render_size_chart_button() {
        if (!function_exists('is_product') || !is_product() || !function_exists('wc_get_product')) return;

        $product = wc_get_product();
        if (!$product) return;

        $opts = self::get_spa_options();
        $size_chart_urls = $opts['size_chart_urls'] ?? [];
        if (empty($size_chart_urls)) return;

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
            <button type="button" class="koux-size-chart-btn" data-size-chart-url="<?php echo esc_attr($image_url); ?>">
                <?php echo esc_html($btn_text); ?>
            </button>
        </div>
        <div class="clearfix"></div>
        <?php
    }

    public static function enqueue_size_chart_styles() {
        if (!function_exists('is_product') || !is_product()) return;

        $opts = self::get_spa_options();
        $btn_color = $opts['size_chart_button_text_color'] ?? '#000000';
        $btn_bg    = $opts['size_chart_button_bg_color'] ?? '#eeee22';
        $btn_hover = self::darken_hex_color($btn_bg, 20);

        wp_register_style('koux-size-chart', false);
        wp_enqueue_style('koux-size-chart');
        wp_add_inline_style('koux-size-chart', '
            .koux-size-chart-wrapper { margin: 12px 0; }
            .koux-size-chart-btn {
                display: inline-block; padding: 10px 20px; background: ' . $btn_bg . '; color: ' . $btn_color . ';
                border: none; border-radius: 5px; cursor: pointer; font-size: 15px; font-weight: 600; transition: background 0.2s;
            }
            .koux-size-chart-btn:hover { background: ' . $btn_hover . '; }
            .koux-sc-overlay {
                display: none; position: fixed; top: 0; left: 0; right: 0; bottom: 0;
                background: rgba(0,0,0,0.75); z-index: 99999; justify-content: center; align-items: center; padding: 20px;
            }
            .koux-sc-overlay.koux-sc-visible { display: flex; }
            .koux-sc-modal {
                position: relative; background: #fff; border-radius: 8px; max-width: 90vw; max-height: 90vh; overflow: auto;
                box-shadow: 0 20px 60px rgba(0,0,0,0.3); animation: kouxScFadeIn 0.2s ease;
            }
            @keyframes kouxScFadeIn { from { opacity: 0; transform: scale(0.95); } to { opacity: 1; transform: scale(1); } }
            .koux-sc-close {
                position: absolute; top: 10px; right: 14px; background: rgba(0,0,0,0.6); color: #fff; border: none;
                border-radius: 50%; width: 32px; height: 32px; font-size: 18px; line-height: 30px; cursor: pointer; z-index: 2; text-align: center;
            }
            .koux-sc-close:hover { background: rgba(0,0,0,0.85); }
            .koux-sc-modal img { display: block; max-width: 100%; height: auto; border-radius: 8px; }
        ');
    }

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

    public static function render_size_chart_modal() {
        if (!function_exists('is_product') || !is_product()) return;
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

    public static function shortcode_tabla_talles($atts) {
        $atts = shortcode_atts([
            'titulo' => 'Tabla de Medidas',
            'tipo'   => 'estandar',
        ], $atts, 'koux_tabla_talles');

        ob_start();
        ?>
        <div class="koux-size-guide-modal-content">
            <div class="koux-size-guide-header" style="display:flex; justify-content:space-between; align-items:center; margin-bottom:14px;">
                <h3 class="koux-sg-title" style="margin:0; font-size:18px; font-weight: 600; color:#fff;"><?php echo esc_html($atts['titulo']); ?></h3>
                <div class="koux-sg-unit-toggle" style="display:flex; gap:6px; background:rgba(255,255,255,0.08); padding:3px; border-radius:20px;">
                    <button type="button" class="koux-sg-unit-btn active" data-unit="cm" style="background:#c9a84c; color:#000; font-weight: 600; border:none; padding:4px 12px; border-radius:16px; cursor:pointer; font-size:12px;">CM</button>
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
                        <tr style="border-bottom:1px solid rgba(255,255,255,0.06);"><td style="padding:10px; font-weight: 600; color:var(--cb-accent, #c9a84c);">S</td><td style="padding:10px;" data-cm="20 cm" data-in="7.8 in">20 cm</td><td style="padding:10px;" data-cm="14 cm" data-in="5.5 in">14 cm</td><td style="padding:10px;" data-cm="5 cm" data-in="2.0 in">5 cm</td></tr>
                        <tr style="border-bottom:1px solid rgba(255,255,255,0.06);"><td style="padding:10px; font-weight: 600; color:var(--cb-accent, #c9a84c);">M</td><td style="padding:10px;" data-cm="22 cm" data-in="8.6 in">22 cm</td><td style="padding:10px;" data-cm="16 cm" data-in="6.3 in">16 cm</td><td style="padding:10px;" data-cm="6 cm" data-in="2.3 in">6 cm</td></tr>
                        <tr style="border-bottom:1px solid rgba(255,255,255,0.06);"><td style="padding:10px; font-weight: 600; color:var(--cb-accent, #c9a84c);">L</td><td style="padding:10px;" data-cm="25 cm" data-in="9.8 in">25 cm</td><td style="padding:10px;" data-cm="18 cm" data-in="7.0 in">18 cm</td><td style="padding:10px;" data-cm="7 cm" data-in="2.7 in">7 cm</td></tr>
                        <tr style="border-bottom:1px solid rgba(255,255,255,0.06);"><td style="padding:10px; font-weight: 600; color:var(--cb-accent, #c9a84c);">XL</td><td style="padding:10px;" data-cm="28 cm" data-in="11.0 in">28 cm</td><td style="padding:10px;" data-cm="20 cm" data-in="7.8 in">20 cm</td><td style="padding:10px;" data-cm="8 cm" data-in="3.1 in">8 cm</td></tr>
                    </tbody>
                </table>
            </div>
            <p class="koux-sg-tip" style="margin-top:12px; font-size:12px; opacity:0.6; text-align:center;">💡 Medidas tomadas sobre superficie plana sin estirar.</p>
        </div>
        <?php
        return ob_get_clean();
    }

    private static function render_pricing_visual_tab($spa_opts) {
        $comb = get_option('koux_wc_sync_options', []);
        $cash_label   = $spa_opts['pricing_cash_label'] ?? 'en efectivo';
        $inst_prefix  = $spa_opts['pricing_installment_prefix'] ?? 'pagos de';
        $total_prefix = $spa_opts['pricing_total_prefix'] ?? '(';
        $total_suffix = $spa_opts['pricing_total_suffix'] ?? ')';
        $cash_color   = $spa_opts['pricing_cash_color'] ?? '#a8f0c6';
        $inst_color   = $spa_opts['pricing_installment_color'] ?? '#FFD700';
        $text_color   = $spa_opts['pricing_text_color'] ?? '#ffffff';
        $factor       = floatval($comb['pricing_inflation_factor'] ?? 1.42857);
        $installments = intval($comb['pricing_installments'] ?? 6);
        $currency     = function_exists('get_woocommerce_currency_symbol') ? get_woocommerce_currency_symbol() : '$';
        
        $precio_ejemplo = 10000;
        $precio_mp_ejemplo = $precio_ejemplo * $factor;
        $cuota_ejemplo = $precio_mp_ejemplo / max(1, $installments);
        ?>
        <div class="koux-split-container">
            <div class="koux-controls-column">
                <div class="card">
                    <h2>Precios & Estilos Visuales</h2>
                    <p style="color:#94a3b8;font-size:13px;margin-bottom:20px;">
                        Personalización estética de etiquetas, cuotas y colores de precios en la tienda y catálogo SPA.
                    </p>

                    <form method="post" action="options.php">
                        <?php settings_fields(self::SPA_OPT_GROUP); ?>

                        <h3>Formato y Colores en Tienda</h3>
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
                    </form>
                </div>
            </div>

            <div class="koux-preview-column">
                <div class="koux-preview-card">
                    <div class="koux-preview-badge">
                        <span>👁Previsualización de Precios en Tienda</span>
                    </div>
                    <p style="font-size:12px;color:#94a3b8;margin-bottom:16px;">
                        Así se formateará el bloque de precios en tus productos individuales y catálogo:
                    </p>

                    <div class="koux-preview-canvas" style="background:#111827;padding:24px;border-radius:8px;border:1px solid #374151;align-items:flex-start;">
                        <div style="background:#1f2937;padding:20px;border-radius:8px;width:100%;box-sizing:border-box;border:1px solid #374151;">
                            <span style="display:block;margin-bottom:6px;">
                                <strong id="live-cash-price" style="color:<?php echo esc_attr($cash_color); ?>;font-weight:700;font-size:24px;">
                                    <?php echo $currency . self::pricing_format_number($precio_ejemplo); ?>
                                </strong>
                                <span class="live-text-color" id="live-cash-label" style="font-size:16px;font-weight:400;color:<?php echo esc_attr($text_color); ?>;">
                                    <?php echo ' ' . esc_html($cash_label); ?>
                                </span>
                            </span>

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

    public static function pricing_format_price_html($price_html, $product) {
        if (self::is_wholesale_mode()) return $price_html;
        if (is_admin() || !$product || !$product->is_purchasable()) return $price_html;

        $opts = self::get_spa_options();
        $biz_opts = get_option('koux_wc_sync_options', []);
        $factor = floatval($biz_opts['pricing_inflation_factor'] ?? 1.42857);
        if ($factor <= 0) $factor = 1.42857;
        $installments = max(1, intval($biz_opts['pricing_installments'] ?? 6));
        $cash_label = $opts['pricing_cash_label'] ?? 'en efectivo';
        $installment_prefix = $opts['pricing_installment_prefix'] ?? 'pagos de';
        $total_prefix = $opts['pricing_total_prefix'] ?? '(';
        $total_suffix = $opts['pricing_total_suffix'] ?? ')';

        $precio_efectivo = (float) $product->get_price();
        $precio_mp = $precio_efectivo * $factor;
        $valor_cuota = $precio_mp / $installments;
        $currency = function_exists('get_woocommerce_currency_symbol') ? get_woocommerce_currency_symbol() : '$';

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

    public static function pricing_enqueue_styles() {
        $opts = self::get_spa_options();
        $cash_color = esc_attr($opts['pricing_cash_color'] ?? '#a8f0c6');
        $installment_color = esc_attr($opts['pricing_installment_color'] ?? '#FFD700');
        $text_color = esc_attr($opts['pricing_text_color'] ?? '#ffffff');

        echo "<style id='prontera-pricing-custom-css'>
            .woocommerce-Price-amount.amount { display: block !important; }
            .full-price-row strong { color: {$cash_color} !important; }
            .installment-info-row strong { color: {$installment_color} !important; }
            .full-price-row span, .installment-info-row i { color: {$text_color} !important; }
        </style>";
    }

    public static function pricing_variation_script() {
        if (self::is_wholesale_mode()) return;
        if (!function_exists('is_product') || !is_product()) return;

        $opts = self::get_spa_options();
        $biz_opts = get_option('koux_wc_sync_options', []);
        $factor = floatval($biz_opts['pricing_inflation_factor'] ?? 1.42857);
        if ($factor <= 0) $factor = 1.42857;
        $installments = max(1, intval($biz_opts['pricing_installments'] ?? 6));
        $cash_label = esc_js($opts['pricing_cash_label'] ?? 'en efectivo');
        $installment_prefix = esc_js($opts['pricing_installment_prefix'] ?? 'pagos de');
        $total_prefix = esc_js($opts['pricing_total_prefix'] ?? '(');
        $total_suffix = esc_js($opts['pricing_total_suffix'] ?? ')');
        $cash_color = esc_js($opts['pricing_cash_color'] ?? '#a8f0c6');
        $installment_color = esc_js($opts['pricing_installment_color'] ?? '#FFD700');
        $text_color = esc_js($opts['pricing_text_color'] ?? '#ffffff');
        $currency = function_exists('get_woocommerce_currency_symbol') ? get_woocommerce_currency_symbol() : '$';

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

    private static function pricing_format_number($number) {
        return number_format((float) $number, 0, ',', '.');
    }

    // ═══════════════════════════════════════════════════════════
    //  🏬 PORTAL MAYORISTA (PRONTERA SPA)
    // ═══════════════════════════════════════════════════════════

    /**
     * Obtiene la configuración consolidada del portal mayorista desde prontera_spa_options.
     */
    public static function get_wholesale_options() {
        $spa_opts = self::get_spa_options();
        $ws_opts = get_option('koux_wc_sync_options', []);
        return [
            'enabled'               => isset($spa_opts['wholesale_enabled']) ? !empty($spa_opts['wholesale_enabled']) : !empty($ws_opts['wholesale_enabled']),
            'slug'                  => !empty($spa_opts['wholesale_slug']) ? sanitize_title($spa_opts['wholesale_slug']) : (!empty($ws_opts['wholesale_slug']) ? sanitize_title($ws_opts['wholesale_slug']) : 'mayorista'),
            'discount_percent'      => intval($spa_opts['wholesale_discount_percent'] ?? ($ws_opts['wholesale_discount_percent'] ?? 20)),
            'label'                 => !empty($spa_opts['wholesale_label']) ? $spa_opts['wholesale_label'] : ($ws_opts['wholesale_label'] ?? 'Precio mayorista'),
            'price_color'           => !empty($spa_opts['wholesale_price_color']) ? $spa_opts['wholesale_price_color'] : ($ws_opts['wholesale_price_color'] ?? '#00d4aa'),
            'menu_items'            => $spa_opts['wholesale_menu_items'] ?? ($ws_opts['wholesale_menu_items'] ?? ''),
            'banner_enabled'        => isset($spa_opts['wholesale_banner_enabled']) ? !empty($spa_opts['wholesale_banner_enabled']) : true,
            'banner_title'          => !empty($spa_opts['wholesale_banner_title']) ? $spa_opts['wholesale_banner_title'] : 'Portal Mayorista KOUX',
            'banner_btn_text'       => !empty($spa_opts['wholesale_banner_btn_text']) ? $spa_opts['wholesale_banner_btn_text'] : 'Contactar Ventas Mayoristas',
            'banner_btn_url'        => !empty($spa_opts['wholesale_banner_btn_url']) ? $spa_opts['wholesale_banner_btn_url'] : 'https://wa.me/5491123456789',
            'banner_discount_text'  => !empty($spa_opts['wholesale_banner_discount_text']) ? $spa_opts['wholesale_banner_discount_text'] : '20% OFF en Todo el Catálogo',
            'advisor_header_btn'    => isset($spa_opts['wholesale_advisor_header_btn']) ? !empty($spa_opts['wholesale_advisor_header_btn']) : true,
            'advisor_text'          => !empty($spa_opts['wholesale_advisor_text']) ? $spa_opts['wholesale_advisor_text'] : 'Asesor Mayorista',
            'advisor_display'       => !empty($spa_opts['wholesale_advisor_display']) ? $spa_opts['wholesale_advisor_display'] : 'icon_text',
            'advisor_icon'          => !empty($spa_opts['wholesale_advisor_icon']) ? $spa_opts['wholesale_advisor_icon'] : 'whatsapp',
            'advisor_url'           => !empty($spa_opts['wholesale_advisor_url']) ? $spa_opts['wholesale_advisor_url'] : (!empty($spa_opts['wholesale_banner_btn_url']) ? $spa_opts['wholesale_banner_btn_url'] : 'https://wa.me/5491123456789'),
            'advisor_bg_color'      => !empty($spa_opts['wholesale_advisor_bg_color']) ? $spa_opts['wholesale_advisor_bg_color'] : '#00d4aa',
            'advisor_text_color'    => !empty($spa_opts['wholesale_advisor_text_color']) ? $spa_opts['wholesale_advisor_text_color'] : '#0a0a0a',
        ];
    }

    /**
     * Detecta si la petición actual corresponde al modo mayorista.
     */
    public static function is_wholesale_mode(): bool {
        if (class_exists('Koux_Catalogo_Beta')) {
            return Koux_Catalogo_Beta::is_wholesale_mode();
        }
        $val = get_query_var('koux_wholesale');
        return $val === '1' || $val === true || $val === 1;
    }

    public static function wholesale_product_get_price($price, $product) {
        if (!self::is_wholesale_mode()) {
            return $price;
        }
        $ws = self::get_wholesale_options();
        if (empty($ws['enabled'])) return $price;
        $discount = $ws['discount_percent'];
        if ($discount <= 0) return $price;
        $float_price = floatval($price);
        if ($float_price <= 0) return $price;
        return (string) round($float_price * (100 - $discount) / 100, 2);
    }

    public static function wholesale_format_price_html($price_html, $product) {
        if (!self::is_wholesale_mode()) {
            return $price_html;
        }
        $ws = self::get_wholesale_options();
        if (empty($ws['enabled'])) return $price_html;
        $label = $ws['label'];
        $color = $ws['price_color'];
        $currency = function_exists('get_woocommerce_currency_symbol') ? get_woocommerce_currency_symbol() : '$';
        
        if ($product && $product->is_type('variable')) {
            $min_price = floatval($product->get_variation_price('min', true));
            if ($min_price > 0) {
                return '<span class="price cb-wholesale-price-tag" style="color:' . esc_attr($color) . ' !important; font-weight:700;">' . $currency . number_format($min_price, 0, ',', '.') . ' <span style="font-size:13px; font-weight:500;">' . esc_html($label) . '</span></span>';
            }
        } elseif ($product) {
            $price = floatval($product->get_price());
            if ($price > 0) {
                return '<span class="price cb-wholesale-price-tag" style="color:' . esc_attr($color) . ' !important; font-weight:700;">' . $currency . number_format($price, 0, ',', '.') . ' <span style="font-size:13px; font-weight:500;">' . esc_html($label) . '</span></span>';
            }
        }
        return $price_html;
    }

    public static function wholesale_available_variation($variation_data, $product, $variation) {
        if (!self::is_wholesale_mode()) {
            return $variation_data;
        }
        $ws = self::get_wholesale_options();
        if (empty($ws['enabled'])) return $variation_data;
        $price = floatval($variation->get_price());
        $currency = function_exists('get_woocommerce_currency_symbol') ? get_woocommerce_currency_symbol() : '$';
        $variation_data['price_html'] = '<span class="price cb-wholesale-price-tag" style="color:' . esc_attr($ws['price_color']) . ' !important; font-weight:700;">' . $currency . number_format($price, 0, ',', '.') . ' <span style="font-size:13px; font-weight:500;">' . esc_html($ws['label']) . '</span></span>';
        $variation_data['display_price'] = $price;
        $variation_data['display_regular_price'] = floatval($variation->get_regular_price());
        return $variation_data;
    }

    /**
     * Renderiza la pestaña visual completa del Portal Mayorista en Prontera SPA.
     */
    public static function render_wholesale_tab($spa_opts) {
        $ws_opts     = self::get_wholesale_options();
        $ws_enabled  = !empty($ws_opts['enabled']);
        $ws_slug     = $ws_opts['slug'];
        $ws_discount = $ws_opts['discount_percent'];
        $ws_label    = $ws_opts['label'];
        $ws_color    = $ws_opts['price_color'];
        $ws_menu     = $ws_opts['menu_items'];
        $b_enabled   = !empty($ws_opts['banner_enabled']);
        $b_title     = $ws_opts['banner_title'];
        $b_btn_text  = $ws_opts['banner_btn_text'];
        $b_btn_url   = $ws_opts['banner_btn_url'];
        $b_disc_text = $ws_opts['banner_discount_text'];
        
        $adv_enabled = !empty($ws_opts['advisor_header_btn']);
        $adv_text    = $ws_opts['advisor_text'];
        $adv_display = $ws_opts['advisor_display'];
        $adv_icon    = $ws_opts['advisor_icon'];
        $adv_url     = $ws_opts['advisor_url'];
        $adv_bg      = $ws_opts['advisor_bg_color'];
        $adv_txt_col = $ws_opts['advisor_text_color'];

        $currency    = function_exists('get_woocommerce_currency_symbol') ? get_woocommerce_currency_symbol() : '$';
        $precio_ejemplo = 100000;
        $precio_ws = round($precio_ejemplo * (100 - $ws_discount) / 100);
        ?>
        <div class="koux-split-container">
            <div class="koux-controls-column">
                <div class="card">
                    <div class="pn-card-header">
                        <div>
                            <h2 class="pn-card-title" style="font-size:16px;"><?php echo Prontera_Admin_UI::icon('building', 16); ?> Portal mayorista B2B</h2>
                            <p class="pn-card-sub">Precios mayoristas, banner superior, botón de asesor directo en header y enlaces del catálogo B2B</p>
                        </div>
                        <?php echo Prontera_Admin_UI::scope_badge('both'); ?>
                    </div>

                    <form id="prontera-wholesale-form" method="post" action="options.php">
                        <?php settings_fields(self::SPA_OPT_GROUP); ?>

                        <!-- SECCIÓN 1: REGLAS Y PRECIOS -->
                        <div style="background:#111827; border:1px solid #374151; border-radius:8px; padding:18px; margin-bottom:20px;">
                            <h3 style="margin:0 0 16px 0; font-size:14px; font-weight:700; color:#f9fafb; text-transform:uppercase; letter-spacing:0.5px;">
                                Parámetros del Catálogo Mayorista
                            </h3>

                            <table class="form-table" role="presentation" style="margin:0;">
                                <tr>
                                    <th scope="row" style="padding:10px 0; color:#e2e8f0; font-size:13px;"><label for="wholesale_enabled">Activar Portal Mayorista</label></th>
                                    <td style="padding:10px 0;">
                                        <label class="pn-switch" style="display:inline-flex; align-items:center; gap:10px; cursor:pointer;">
                                            <input type="hidden" name="<?php echo esc_attr(self::SPA_OPT_KEY); ?>[wholesale_enabled]" value="0" />
                                            <input name="<?php echo esc_attr(self::SPA_OPT_KEY); ?>[wholesale_enabled]" id="wholesale_enabled" type="checkbox" value="1" <?php checked($ws_enabled); ?> onchange="updateWSPreview()" />
                                            <span style="color:#cbd5e1; font-size:13px; font-weight:600;">Habilitar rutas y precios mayoristas</span>
                                        </label>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row" style="padding:10px 0; color:#e2e8f0; font-size:13px;"><label for="wholesale_slug">URL Slug del Portal</label></th>
                                    <td style="padding:10px 0;">
                                        <div style="display:flex; align-items:center; gap:6px;">
                                            <span style="color:#64748b; font-family:monospace;">/</span>
                                            <input name="<?php echo esc_attr(self::SPA_OPT_KEY); ?>[wholesale_slug]" id="wholesale_slug" type="text" value="<?php echo esc_attr($ws_slug); ?>" style="width:160px; background:#1f2937; border:1px solid #374151; color:#fff; padding:6px 10px; border-radius:6px; font-weight:600;" oninput="updateWSPreview()" />
                                            <span style="color:#64748b; font-family:monospace;">/</span>
                                        </div>
                                        <p class="description" style="color:#64748b; font-size:11px; margin-top:4px;">Ej: <code>mayorista</code> → <code>/mayorista/</code> y <code>/mayorista/{categoria}/</code></p>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row" style="padding:10px 0; color:#e2e8f0; font-size:13px;"><label for="wholesale_discount_percent">% Descuento Mayorista</label></th>
                                    <td style="padding:10px 0;">
                                        <div style="display:flex; align-items:center; gap:8px;">
                                            <input name="<?php echo esc_attr(self::SPA_OPT_KEY); ?>[wholesale_discount_percent]" id="wholesale_discount_percent" type="number" min="0" max="100" step="1" value="<?php echo esc_attr($ws_discount); ?>" style="width:90px; background:#1f2937; border:1px solid #374151; color:#fff; padding:6px 10px; border-radius:6px; font-weight:700; font-size:15px;" oninput="updateWSPreview()" />
                                            <span style="font-weight:700; color:#3b82f6;">% OFF</span>
                                        </div>
                                        <p class="description" style="color:#64748b; font-size:11px; margin-top:4px;">Se calcula automáticamente sobre el precio base en efectivo de cada producto.</p>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row" style="padding:10px 0; color:#e2e8f0; font-size:13px;"><label for="wholesale_label">Etiqueta de Precio</label></th>
                                    <td style="padding:10px 0;">
                                        <input name="<?php echo esc_attr(self::SPA_OPT_KEY); ?>[wholesale_label]" id="wholesale_label" type="text" value="<?php echo esc_attr($ws_label); ?>" style="width:240px; background:#1f2937; border:1px solid #374151; color:#fff; padding:6px 10px; border-radius:6px;" oninput="updateWSPreview()" />
                                        <p class="description" style="color:#64748b; font-size:11px; margin-top:4px;">Texto mostrado junto al importe (ej: "Precio mayorista" o "X Mayor").</p>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row" style="padding:10px 0; color:#e2e8f0; font-size:13px;"><label for="wholesale_price_color">Color del Precio y Badge</label></th>
                                    <td style="padding:10px 0;">
                                        <div style="display:flex; align-items:center; gap:10px;">
                                            <input name="<?php echo esc_attr(self::SPA_OPT_KEY); ?>[wholesale_price_color]" id="wholesale_price_color" type="color" value="<?php echo esc_attr($ws_color); ?>" style="width:44px; height:36px; border:none; border-radius:6px; cursor:pointer; background:none;" oninput="updateWSPreview()" />
                                            <input type="text" id="wholesale_price_color_hex" value="<?php echo esc_attr($ws_color); ?>" style="width:100px; background:#1f2937; border:1px solid #374151; color:#fff; padding:6px 10px; border-radius:6px; font-family:monospace;" oninput="document.getElementById('wholesale_price_color').value = this.value; updateWSPreview();" />
                                        </div>
                                    </td>
                                </tr>
                            </table>
                        </div>

                        <!-- 💬 SECCIÓN 2: BOTÓN DE ASESOR / COMUNICARSE EN EL HEADER (REEMPLAZA AL CARRITO) -->
                        <div style="background:#111827; border:1px solid #374151; border-radius:8px; padding:18px; margin-bottom:20px;">
                            <h3 style="margin:0 0 16px 0; font-size:14px; font-weight:700; color:#f9fafb; text-transform:uppercase; letter-spacing:0.5px; display:flex; align-items:center; gap:8px;">
                                <span>💬</span> Botón de Asesor en el Header (Reemplazo de Carrito en Mayorista)
                            </h3>
                            <p style="color:#94a3b8; font-size:12px; margin-top:-6px; margin-bottom:16px;">
                                En modo mayorista, este botón sustituye al icono de carrito de compras en la barra superior fija, permitiendo que el cliente contacte directamente con tu asesor o canal de WhatsApp.
                            </p>

                            <table class="form-table" role="presentation" style="margin:0;">
                                <tr>
                                    <th scope="row" style="padding:10px 0; color:#e2e8f0; font-size:13px;"><label for="wholesale_advisor_header_btn">Mostrar Botón en Header</label></th>
                                    <td style="padding:10px 0;">
                                        <label class="pn-switch" style="display:inline-flex; align-items:center; gap:10px; cursor:pointer;">
                                            <input type="hidden" name="<?php echo esc_attr(self::SPA_OPT_KEY); ?>[wholesale_advisor_header_btn]" value="0" />
                                            <input name="<?php echo esc_attr(self::SPA_OPT_KEY); ?>[wholesale_advisor_header_btn]" id="wholesale_advisor_header_btn" type="checkbox" value="1" <?php checked($adv_enabled); ?> onchange="updateWSPreview()" />
                                            <span style="color:#cbd5e1; font-size:13px; font-weight:600;">Reemplazar carrito por botón de Asesor Mayorista</span>
                                        </label>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row" style="padding:10px 0; color:#e2e8f0; font-size:13px;"><label for="wholesale_advisor_text">Texto del Botón</label></th>
                                    <td style="padding:10px 0;">
                                        <input name="<?php echo esc_attr(self::SPA_OPT_KEY); ?>[wholesale_advisor_text]" id="wholesale_advisor_text" type="text" value="<?php echo esc_attr($adv_text); ?>" style="width:100%; max-width:320px; background:#0c0d18; border:1px solid rgba(255,255,255,0.15); color:#fff; padding:6px 10px; border-radius:6px;" oninput="updateWSPreview()" />
                                        <p class="description" style="color:#64748b; font-size:11px; margin-top:4px;">Ej: <code>Asesor Mayorista</code>, <code>Contactar Ventas</code>, o <code>WhatsApp</code></p>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row" style="padding:10px 0; color:var(--pn-text-2); font-size:12.5px;"><label for="wholesale_advisor_display">Modo de visualización</label></th>
                                    <td style="padding:10px 0;">
                                        <?php
                                        echo Prontera_Admin_UI::render_visual_select([
                                            'name'     => self::SPA_OPT_KEY . '[wholesale_advisor_display]',
                                            'id'       => 'wholesale_advisor_display',
                                            'value'    => $adv_display,
                                            'cols'     => 3,
                                            'onchange' => 'updateWSPreview()',
                                            'options'  => [
                                                'icon_text' => [
                                                    'title'   => 'Ícono y texto',
                                                    'sub'     => 'Recomendado',
                                                    'preview' => '<span style="display:inline-flex;align-items:center;gap:5px;padding:4px 9px;border-radius:999px;background:#ededed;color:#0f0f10;font-size:10px;font-weight:500;">' . Prontera_Admin_UI::icon('users', 11) . 'Asesor</span>',
                                                ],
                                                'icon_only' => [
                                                    'title'   => 'Solo ícono',
                                                    'sub'     => 'Compacto',
                                                    'preview' => '<span style="display:inline-flex;align-items:center;justify-content:center;width:28px;height:28px;border-radius:999px;background:#ededed;color:#0f0f10;">' . Prontera_Admin_UI::icon('users', 13) . '</span>',
                                                ],
                                                'text_only' => [
                                                    'title'   => 'Solo texto',
                                                    'sub'     => 'Tipográfico',
                                                    'preview' => '<span style="display:inline-flex;align-items:center;padding:4px 9px;border-radius:6px;border:1px solid rgba(237,237,237,0.2);color:#ededed;font-size:10px;font-weight:500;">Asesor B2B</span>',
                                                ],
                                            ],
                                        ]);
                                        ?>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row" style="padding:10px 0; color:var(--pn-text-2); font-size:12.5px;"><label for="wholesale_advisor_icon">Ícono de comunicación</label></th>
                                    <td style="padding:10px 0;">
                                        <?php
                                        echo Prontera_Admin_UI::render_visual_select([
                                            'name'     => self::SPA_OPT_KEY . '[wholesale_advisor_icon]',
                                            'id'       => 'wholesale_advisor_icon',
                                            'value'    => $adv_icon,
                                            'cols'     => 3,
                                            'onchange' => 'updateWSPreview()',
                                            'options'  => [
                                                'whatsapp' => [
                                                    'title'   => 'WhatsApp',
                                                    'sub'     => 'Símbolo directo',
                                                    'preview' => '<span style="display:inline-flex;align-items:center;justify-content:center;width:30px;height:30px;border-radius:8px;background:rgba(52,211,153,0.14);border:1px solid rgba(52,211,153,0.35);color:#34d399;font-size:11px;font-weight:600;font-family:var(--pn-mono);">WA</span>',
                                                ],
                                                'chat' => [
                                                    'title'   => 'Conversación',
                                                    'sub'     => 'Burbuja limpia',
                                                    'preview' => '<span style="display:inline-flex;align-items:center;justify-content:center;width:30px;height:30px;border-radius:8px;background:var(--pn-bg-raised);border:1px solid var(--pn-border-strong);color:var(--pn-text);">' . Prontera_Admin_UI::icon('activity', 14) . '</span>',
                                                ],
                                                'support' => [
                                                    'title'   => 'Soporte',
                                                    'sub'     => 'Atención directa',
                                                    'preview' => '<span style="display:inline-flex;align-items:center;justify-content:center;width:30px;height:30px;border-radius:8px;background:var(--pn-bg-raised);border:1px solid var(--pn-border-strong);color:var(--pn-text);">' . Prontera_Admin_UI::icon('users', 14) . '</span>',
                                                ],
                                            ],
                                        ]);
                                        ?>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row" style="padding:10px 0; color:#e2e8f0; font-size:13px;"><label for="wholesale_advisor_url">Enlace Directo (WhatsApp / URL)</label></th>
                                    <td style="padding:10px 0;">
                                        <input name="<?php echo esc_attr(self::SPA_OPT_KEY); ?>[wholesale_advisor_url]" id="wholesale_advisor_url" type="url" value="<?php echo esc_attr($adv_url); ?>" style="width:100%; max-width:420px; background:#0c0d18; border:1px solid rgba(255,255,255,0.15); color:#fff; padding:6px 10px; border-radius:6px;" oninput="updateWSPreview()" />
                                        <p class="description" style="color:#64748b; font-size:11px; margin-top:4px;">Ej: <code>https://wa.me/5491123456789?text=Hola%20quiero%20hacer%20un%20pedido%20mayorista</code></p>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row" style="padding:10px 0; color:#e2e8f0; font-size:13px;"><label for="wholesale_advisor_bg_color">Colores del Botón</label></th>
                                    <td style="padding:10px 0;">
                                        <div style="display:flex; align-items:center; gap:16px; flex-wrap:wrap;">
                                            <div style="display:flex; align-items:center; gap:8px;">
                                                <span style="font-size:12px; color:#cbd5e1;">Fondo:</span>
                                                <input name="<?php echo esc_attr(self::SPA_OPT_KEY); ?>[wholesale_advisor_bg_color]" id="wholesale_advisor_bg_color" type="color" value="<?php echo esc_attr($adv_bg); ?>" style="width:36px; height:32px; border:none; border-radius:6px; cursor:pointer; background:none;" oninput="updateWSPreview()" />
                                                <input type="text" id="wholesale_advisor_bg_color_hex" value="<?php echo esc_attr($adv_bg); ?>" style="width:90px; background:#0c0d18; border:1px solid rgba(255,255,255,0.15); color:#fff; padding:4px 8px; border-radius:6px; font-family:monospace; font-size:12px;" oninput="document.getElementById('wholesale_advisor_bg_color').value = this.value; updateWSPreview();" />
                                            </div>
                                            <div style="display:flex; align-items:center; gap:8px;">
                                                <span style="font-size:12px; color:#cbd5e1;">Texto/Icono:</span>
                                                <input name="<?php echo esc_attr(self::SPA_OPT_KEY); ?>[wholesale_advisor_text_color]" id="wholesale_advisor_text_color" type="color" value="<?php echo esc_attr($adv_txt_col); ?>" style="width:36px; height:32px; border:none; border-radius:6px; cursor:pointer; background:none;" oninput="updateWSPreview()" />
                                                <input type="text" id="wholesale_advisor_text_color_hex" value="<?php echo esc_attr($adv_txt_col); ?>" style="width:90px; background:#0c0d18; border:1px solid rgba(255,255,255,0.15); color:#fff; padding:4px 8px; border-radius:6px; font-family:monospace; font-size:12px;" oninput="document.getElementById('wholesale_advisor_text_color').value = this.value; updateWSPreview();" />
                                            </div>
                                        </div>
                                    </td>
                                </tr>
                            </table>
                        </div>

                        <!-- 📢 SECCIÓN 3: BANNER SUPERIOR EXCLUSIVO -->
                        <div style="background:rgba(255,255,255,0.02); border:1px solid rgba(255,255,255,0.06); border-radius:12px; padding:18px; margin-bottom:20px;">
                            <h3 style="margin:0 0 16px 0; font-size:14px; font-weight:700; color:#a855f7; text-transform:uppercase; letter-spacing:0.5px;">
                                📢 Banner Superior Mayorista
                            </h3>

                            <table class="form-table" role="presentation" style="margin:0;">
                                <tr>
                                    <th scope="row" style="padding:10px 0; color:#e2e8f0; font-size:13px;"><label for="wholesale_banner_enabled">Mostrar Banner Superior</label></th>
                                    <td style="padding:10px 0;">
                                        <label class="pn-switch" style="display:inline-flex; align-items:center; gap:10px; cursor:pointer;">
                                            <input type="hidden" name="<?php echo esc_attr(self::SPA_OPT_KEY); ?>[wholesale_banner_enabled]" value="0" />
                                            <input name="<?php echo esc_attr(self::SPA_OPT_KEY); ?>[wholesale_banner_enabled]" id="wholesale_banner_enabled" type="checkbox" value="1" <?php checked($b_enabled); ?> onchange="updateWSPreview()" />
                                            <span style="color:#cbd5e1; font-size:13px; font-weight:600;">Habilitar banner flotante en la cabecera del catálogo mayorista</span>
                                        </label>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row" style="padding:10px 0; color:#e2e8f0; font-size:13px;"><label for="wholesale_banner_title">Título del Banner</label></th>
                                    <td style="padding:10px 0;">
                                        <input name="<?php echo esc_attr(self::SPA_OPT_KEY); ?>[wholesale_banner_title]" id="wholesale_banner_title" type="text" value="<?php echo esc_attr($b_title); ?>" style="width:100%; max-width:380px; background:#0c0d18; border:1px solid rgba(255,255,255,0.15); color:#fff; padding:6px 10px; border-radius:6px;" oninput="updateWSPreview()" />
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row" style="padding:10px 0; color:#e2e8f0; font-size:13px;"><label for="wholesale_banner_discount_text">Texto de Descuento</label></th>
                                    <td style="padding:10px 0;">
                                        <input name="<?php echo esc_attr(self::SPA_OPT_KEY); ?>[wholesale_banner_discount_text]" id="wholesale_banner_discount_text" type="text" value="<?php echo esc_attr($b_disc_text); ?>" style="width:100%; max-width:380px; background:#0c0d18; border:1px solid rgba(255,255,255,0.15); color:#fff; padding:6px 10px; border-radius:6px;" oninput="updateWSPreview()" />
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row" style="padding:10px 0; color:#e2e8f0; font-size:13px;"><label for="wholesale_banner_btn_text">Texto del Botón CTA</label></th>
                                    <td style="padding:10px 0;">
                                        <input name="<?php echo esc_attr(self::SPA_OPT_KEY); ?>[wholesale_banner_btn_text]" id="wholesale_banner_btn_text" type="text" value="<?php echo esc_attr($b_btn_text); ?>" style="width:100%; max-width:380px; background:#0c0d18; border:1px solid rgba(255,255,255,0.15); color:#fff; padding:6px 10px; border-radius:6px;" oninput="updateWSPreview()" />
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row" style="padding:10px 0; color:#e2e8f0; font-size:13px;"><label for="wholesale_banner_btn_url">Enlace del Botón (WhatsApp / Contacto)</label></th>
                                    <td style="padding:10px 0;">
                                        <input name="<?php echo esc_attr(self::SPA_OPT_KEY); ?>[wholesale_banner_btn_url]" id="wholesale_banner_btn_url" type="url" value="<?php echo esc_attr($b_btn_url); ?>" style="width:100%; max-width:380px; background:#0c0d18; border:1px solid rgba(255,255,255,0.15); color:#fff; padding:6px 10px; border-radius:6px;" oninput="updateWSPreview()" />
                                    </td>
                                </tr>
                            </table>
                        </div>

                        <!-- 📋 SECCIÓN 4: MENÚ DE NAVEGACIÓN (OPCIONAL) -->
                        <div style="background:rgba(255,255,255,0.02); border:1px solid rgba(255,255,255,0.06); border-radius:12px; padding:18px;">
                            <h3 style="margin:0 0 16px 0; font-size:14px; font-weight:700; color:#38bdf8; text-transform:uppercase; letter-spacing:0.5px;">
                                📋 Menú de Navegación Personalizado (Opcional)
                            </h3>
                            <textarea name="<?php echo esc_attr(self::SPA_OPT_KEY); ?>[wholesale_menu_items]" id="wholesale_menu_items" rows="4" style="width:100%; background:#0c0d18; border:1px solid rgba(255,255,255,0.15); color:#fff; padding:8px 12px; border-radius:6px; font-family:monospace; font-size:12px;"><?php echo esc_textarea($ws_menu); ?></textarea>
                            <p class="description" style="color:#64748b; font-size:11px; margin-top:4px;">
                                Si deseas sobreescribir el menú del header en modo mayorista, ingresa una línea por ítem: <code>Etiqueta | URL</code>. Dejar vacío para usar las categorías estándar sincronizadas.
                            </p>
                        </div>
                    </form>
                </div>
            </div>

            <!-- COLUMNA DERECHA: PREVISUALIZACIÓN Y RUTAS -->
            <div class="koux-preview-column">
                <div class="koux-preview-card" style="background:#1f2937; border:1px solid #374151; border-radius:8px; padding:24px; position:sticky; top:20px;">
                    <div class="koux-preview-badge" style="margin-bottom:14px; display:inline-flex; align-items:center; gap:6px; background:#374151; color:#93c5fd; padding:3px 10px; border-radius:6px; font-size:11px; font-weight:700; border:1px solid #4b5563;">
                        <span>👁Previsualización Mayorista en Tiempo Real</span>
                    </div>

                    <!-- Header Preview with Advisor Button -->
                    <div style="background:#111827; border:1px solid #374151; border-radius:6px; padding:10px 14px; margin-bottom:14px; display:flex; align-items:center; justify-content:space-between;">
                        <div style="font-size:12px; font-weight: 600; letter-spacing:0.1em; color:#fff;">KOUX</div>
                        <div id="ws-prev-header-btn-wrap">
                            <a id="ws-prev-header-btn" href="javascript:void(0);" style="display:inline-flex; align-items:center; gap:6px; background:<?php echo esc_attr($adv_bg); ?>; color:<?php echo esc_attr($adv_txt_col); ?>; border-radius:6px; padding:5px 12px; font-size:11px; font-weight:700; text-decoration:none;">
                                <span id="ws-prev-header-icon">
                                    <?php if ($adv_icon === 'chat'): ?>💬<?php elseif ($adv_icon === 'support'): ?>🎧<?php else: ?>🟢<?php endif; ?>
                                </span>
                                <span id="ws-prev-header-text" style="font-size:11px; font-weight:700; text-transform:uppercase;"><?php echo esc_html($adv_text); ?></span>
                            </a>
                        </div>
                    </div>

                    <!-- Mini Banner Preview -->
                    <div id="ws-preview-banner" style="background:#111827; border:1px solid #374151; border-radius:6px; padding:12px 16px; margin-bottom:18px; display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:10px;">
                        <div>
                            <div id="ws-prev-banner-title" style="font-size:13px; font-weight: 600; color:#fff; letter-spacing:0.5px;"><?php echo esc_html($b_title); ?></div>
                            <div id="ws-prev-banner-disc" style="font-size:11px; font-weight:700; color:<?php echo esc_attr($ws_color); ?>; margin-top:2px;"><?php echo esc_html($b_disc_text); ?></div>
                        </div>
                        <span id="ws-prev-banner-btn" style="background:<?php echo esc_attr($ws_color); ?>; color:#0a0a0a; font-weight: 600; font-size:10px; padding:5px 10px; border-radius:6px; text-transform:uppercase; letter-spacing:0.5px;">
                            <?php echo esc_html($b_btn_text); ?>
                        </span>
                    </div>

                    <!-- Card Preview -->
                    <div style="background:#111827; border:1px solid #374151; border-radius:6px; padding:16px; max-width:280px; margin:0 auto 20px auto; position:relative; overflow:hidden;">
                        <!-- Badge -->
                        <div id="ws-prev-card-badge" style="position:absolute; top:12px; left:12px; background:<?php echo esc_attr($ws_color); ?>; color:#0a0a0a; font-weight: 600; font-size:10px; padding:3px 7px; border-radius:4px; z-index:4; letter-spacing:0.04em; text-transform:uppercase;">
                            <span id="ws-prev-badge-pct"><?php echo esc_html($ws_discount); ?></span>% OFF MAYORISTA
                        </div>

                        <!-- Card Image -->
                        <div style="width:100%; aspect-ratio:3/4; background:#1f2937; border-radius:6px; display:flex; align-items:center; justify-content:center; margin-bottom:12px; color:#64748b; font-size:36px;">
                            🧥
                        </div>

                        <!-- Card Info -->
                        <div style="font-size:13px; font-weight:700; color:#fff; margin-bottom:6px;">CAMPERA BOMBER KOUX</div>
                        <div style="display:flex; align-items:baseline; gap:8px;">
                            <span id="ws-prev-card-price" style="font-size:18px; font-weight: 600; color:<?php echo esc_attr($ws_color); ?>;">
                                <?php echo $currency . number_format($precio_ws, 0, ',', '.'); ?>
                            </span>
                            <span id="ws-prev-card-label" style="font-size:11px; font-weight:600; color:<?php echo esc_attr($ws_color); ?>;">
                                <?php echo esc_html($ws_label); ?>
                            </span>
                        </div>
                        <div style="font-size:11px; color:#64748b; text-decoration:line-through; margin-top:2px;">
                            <?php echo $currency . number_format($precio_ejemplo, 0, ',', '.'); ?>
                        </div>
                    </div>

                    <!-- URLs Table -->
                    <div style="background:#111827; border:1px solid #374151; border-radius:6px; padding:14px;">
                        <div style="font-size:11px; font-weight:700; color:#9ca3af; text-transform:uppercase; letter-spacing:0.5px; margin-bottom:10px;">
                            🔗 URLs Activas del Portal Mayorista
                        </div>
                        <div style="display:flex; flex-direction:column; gap:6px; font-size:12px;">
                            <a id="ws-prev-url-home" href="<?php echo esc_url(home_url('/' . $ws_slug . '/')); ?>" target="_blank" style="color:#60a5fa; text-decoration:none; word-break:break-all; display:flex; align-items:center; gap:6px;">
                                <span>↗</span> <code>/<?php echo esc_html($ws_slug); ?>/</code> (Catálogo Completo)
                            </a>
                            <a id="ws-prev-url-cat" href="<?php echo esc_url(home_url('/' . $ws_slug . '/camperas/')); ?>" target="_blank" style="color:#94a3b8; text-decoration:none; word-break:break-all; display:flex; align-items:center; gap:6px;">
                                <span>↗</span> <code>/<?php echo esc_html($ws_slug); ?>/{categoria}/</code>
                            </a>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <script>
        function updateWSPreview() {
            var discEl = document.getElementById('wholesale_discount_percent');
            var disc = discEl ? (parseInt(discEl.value) || 0) : 20;
            if (disc < 0) disc = 0;
            if (disc > 100) disc = 100;
            var slugEl = document.getElementById('wholesale_slug');
            var slug = slugEl ? (slugEl.value.trim() || 'mayorista') : 'mayorista';
            var labelEl = document.getElementById('wholesale_label');
            var label = labelEl ? (labelEl.value.trim() || 'Precio mayorista') : 'Precio mayorista';
            var colorEl = document.getElementById('wholesale_price_color');
            var color = colorEl ? (colorEl.value || '#00d4aa') : '#00d4aa';
            var hexInput = document.getElementById('wholesale_price_color_hex');
            if (hexInput) hexInput.value = color;

            var basePrice = 100000;
            var wsPrice = Math.round(basePrice * (100 - disc) / 100);
            var formattedPrice = '$' + wsPrice.toLocaleString('es-AR');

            var badgePct = document.getElementById('ws-prev-badge-pct');
            if (badgePct) badgePct.textContent = disc;

            var badge = document.getElementById('ws-prev-card-badge');
            if (badge) badge.style.backgroundColor = color;

            var cardPrice = document.getElementById('ws-prev-card-price');
            if (cardPrice) {
                cardPrice.textContent = formattedPrice;
                cardPrice.style.color = color;
            }

            var cardLabel = document.getElementById('ws-prev-card-label');
            if (cardLabel) {
                cardLabel.textContent = label;
                cardLabel.style.color = color;
            }

            var bTitleEl = document.getElementById('wholesale_banner_title');
            var bDiscEl = document.getElementById('wholesale_banner_discount_text');
            var bBtnEl = document.getElementById('wholesale_banner_btn_text');

            var prevBTitle = document.getElementById('ws-prev-banner-title');
            if (prevBTitle && bTitleEl) prevBTitle.textContent = bTitleEl.value;
            var prevBDisc = document.getElementById('ws-prev-banner-disc');
            if (prevBDisc && bDiscEl) {
                prevBDisc.textContent = bDiscEl.value;
                prevBDisc.style.color = color;
            }
            var prevBBtn = document.getElementById('ws-prev-banner-btn');
            if (prevBBtn && bBtnEl) {
                prevBBtn.textContent = bBtnEl.value;
                prevBBtn.style.backgroundColor = color;
            }

            // Advisor Header Button Preview
            var advTextEl = document.getElementById('wholesale_advisor_text');
            var advDispEl = document.getElementById('wholesale_advisor_display');
            var advIconEl = document.getElementById('wholesale_advisor_icon');
            var advBgEl   = document.getElementById('wholesale_advisor_bg_color');
            var advTxtEl  = document.getElementById('wholesale_advisor_text_color');
            var advBgHex  = document.getElementById('wholesale_advisor_bg_color_hex');
            var advTxtHex = document.getElementById('wholesale_advisor_text_color_hex');

            if (advBgHex && advBgEl) advBgHex.value = advBgEl.value;
            if (advTxtHex && advTxtEl) advTxtHex.value = advTxtEl.value;

            var prevHBtn = document.getElementById('ws-prev-header-btn');
            var prevHText = document.getElementById('ws-prev-header-text');
            var prevHIcon = document.getElementById('ws-prev-header-icon');

            if (prevHBtn && advBgEl && advTxtEl) {
                prevHBtn.style.backgroundColor = advBgEl.value;
                prevHBtn.style.color = advTxtEl.value;
            }
            if (prevHText && advTextEl) {
                prevHText.textContent = advTextEl.value || 'Asesor Mayorista';
                prevHText.style.display = (advDispEl && advDispEl.value === 'icon_only') ? 'none' : 'inline';
            }
            if (prevHIcon && advIconEl) {
                prevHIcon.style.display = (advDispEl && advDispEl.value === 'text_only') ? 'none' : 'inline';
                if (advIconEl.value === 'chat') {
                    prevHIcon.textContent = '💬';
                } else if (advIconEl.value === 'support') {
                    prevHIcon.textContent = '🎧';
                } else {
                    prevHIcon.textContent = '🟢';
                }
            }

            var urlHome = document.getElementById('ws-prev-url-home');
            if (urlHome) {
                urlHome.innerHTML = '<span>↗</span> <code>/' + slug + '/</code> (Catálogo Completo)';
            }
            var urlCat = document.getElementById('ws-prev-url-cat');
            if (urlCat) {
                urlCat.innerHTML = '<span>↗</span> <code>/' + slug + '/{categoria}/</code>';
            }
        }
        </script>
        <?php
    }
}

Prontera_Plugin::init();

