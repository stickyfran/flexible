<?php
/**
 * Koux Catálogo Beta — Módulo de catálogo snap-scroll premium.
 *
 * Crea la ruta virtual /categoria-producto/prueba que muestra un catálogo
 * con scroll snap por fila, imágenes 4:5, estética Apple-grade y múltiples
 * variantes de diseño intercambiables desde el panel de administración.
 *
 * Patrones: igual que el módulo Uruguay (virtual-page hijacking).
 */

if (!defined('ABSPATH')) { exit; }

class Koux_Catalogo_Beta {

    // Query var para detectar la ruta virtual
    const QV_CATALOGO = 'koux_catalogo_beta';

    // Slug de la ruta virtual (sin el prefijo de categoría de WC)
    const SLUG = 'prueba';

    // Full path que interceptamos
    const PATH = 'categoria-producto/prueba';

    // ═══════════════════════════════════════════════════════════
    //  INIT — se llama desde el plugin principal
    // ═══════════════════════════════════════════════════════════

    public static function init() {
        // Routing
        add_action('parse_request', [__CLASS__, 'catalogo_redirect'], 4);
        add_filter('template_include', [__CLASS__, 'catalogo_template'], 999999);
        add_action('template_redirect', [__CLASS__, 'catalogo_template_redirect'], 1);
        add_filter('query_vars', [__CLASS__, 'catalogo_query_vars']);
        add_filter('redirect_canonical', [__CLASS__, 'prevent_canonical_redirect'], 10, 2);

        // AJAX: load more products (infinite scroll + category filter)
        add_action('wp_ajax_koux_catalogo_load_more',        [__CLASS__, 'ajax_load_more']);
        add_action('wp_ajax_nopriv_koux_catalogo_load_more', [__CLASS__, 'ajax_load_more']);

        // AJAX & WooCommerce Fragments: Side Cart
        add_action('wp_ajax_koux_catalogo_cart_update_qty',        [__CLASS__, 'ajax_cart_update_qty']);
        add_action('wp_ajax_nopriv_koux_catalogo_cart_update_qty', [__CLASS__, 'ajax_cart_update_qty']);

        add_action('wp_ajax_koux_catalogo_cart_remove_item',        [__CLASS__, 'ajax_cart_remove_item']);
        add_action('wp_ajax_nopriv_koux_catalogo_cart_remove_item', [__CLASS__, 'ajax_cart_remove_item']);

        add_action('wp_ajax_koux_catalogo_get_side_cart',          [__CLASS__, 'ajax_get_side_cart']);
        add_action('wp_ajax_nopriv_koux_catalogo_get_side_cart',   [__CLASS__, 'ajax_get_side_cart']);

        // AJAX: Single product details (SPA)
        add_action('wp_ajax_koux_get_product_detail',        [__CLASS__, 'ajax_get_product_detail']);
        add_action('wp_ajax_nopriv_koux_get_product_detail', [__CLASS__, 'ajax_get_product_detail']);
        
        add_action('wp_ajax_koux_catalogo_add_to_cart',        [__CLASS__, 'ajax_add_to_cart']);
        add_action('wp_ajax_nopriv_koux_catalogo_add_to_cart', [__CLASS__, 'ajax_add_to_cart']);
        add_action('wp_ajax_prontera_apply_command',           [__CLASS__, 'ajax_apply_command']);

        add_filter('woocommerce_add_to_cart_fragments', [__CLASS__, 'add_to_cart_fragments']);
        
        // Detectar si PronteraTheme está activo y limpiar assets
        add_action('wp_enqueue_scripts', [__CLASS__, 'dequeue_for_catalog'], 9999);

        // WooCommerce Product Custom Fields (Entrega Inmediata & Deshabilitar Venta)
        add_action('woocommerce_product_options_general_product_data', [__CLASS__, 'product_options_general_custom_fields']);
        add_action('woocommerce_process_product_meta', [__CLASS__, 'save_product_custom_fields']);
        add_action('woocommerce_product_quick_edit_end', [__CLASS__, 'quick_edit_custom_fields']);
        add_action('woocommerce_product_bulk_edit_end', [__CLASS__, 'bulk_edit_custom_fields']);
        add_action('woocommerce_product_quick_edit_save', [__CLASS__, 'save_quick_bulk_edit_fields']);
        add_action('woocommerce_product_bulk_edit_save', [__CLASS__, 'save_quick_bulk_edit_fields']);
        add_action('admin_enqueue_scripts', [__CLASS__, 'enqueue_admin_product_scripts']);
        add_filter('manage_edit-product_columns', [__CLASS__, 'add_product_admin_columns'], 20);
        add_action('manage_product_posts_custom_column', [__CLASS__, 'render_product_admin_column'], 10, 2);
        add_filter('woocommerce_is_purchasable', [__CLASS__, 'filter_is_purchasable'], 10, 2);
    }

    /**
     * Cuando PronteraTheme está activo y estamos en ruta de catálogo,
     * desencola todos los assets del tema y de WooCommerce para que
     * catalogo-beta.php tenga control total sin conflictos de CSS.
     */
    public static function dequeue_for_catalog() {
        // Solo actuar si estamos en ruta de catálogo
        if (empty($GLOBALS['wp']->query_vars[self::QV_CATALOGO])) {
            return;
        }
        
        // Desencolar PronteraTheme (si está activo)
        wp_dequeue_style('prontera-base');
        wp_dequeue_style('prontera-pages');
        wp_dequeue_style('prontera-woo');
        wp_dequeue_script('prontera-scroll-snap');
        wp_dequeue_script('prontera-nav-bridge');
        
        // Desencolar WooCommerce CSS (catálogo tiene su propio)
        wp_dequeue_style('woocommerce-layout');
        wp_dequeue_style('woocommerce-general');
        wp_dequeue_style('woocommerce-smallscreen');
        wp_dequeue_style('wc-blocks-style');
        wp_dequeue_style('wc-blocks-vendors-style');
        
        // Desencolar WordPress core CSS innecesario
        wp_dequeue_style('wp-block-library');
        wp_dequeue_style('wp-block-library-theme');
        wp_dequeue_style('global-styles');
        wp_dequeue_style('classic-theme-styles');
        
        // Desencolar scripts innecesarios
        wp_dequeue_script('wp-embed');
    }

    /**
     * Evita que WordPress ejecute un 301/302 canonical redirect desde la raíz hacia una categoría.
     */
    public static function prevent_canonical_redirect($redirect_url, $requested_url) {
        $opts = self::get_options();
        if (!empty($opts['catalogo_beta_enabled']) && ($opts['catalogo_beta_mode'] ?? 'production') === 'production') {
            if (empty($_GET['cb_raw_home']) && empty($_GET['cb_legacy'])) {
                return false;
            }
        }
        return $redirect_url;
    }

    // ═══════════════════════════════════════════════════════════
    //  ROUTING — virtual page hijack
    // ═══════════════════════════════════════════════════════════

    public static function catalogo_query_vars($vars) {
        $vars[] = self::QV_CATALOGO;
        $vars[] = 'koux_wholesale';
        return $vars;
    }

    /**
     * Detectar si la request actual está en modo mayorista.
     */
    public static function is_wholesale_mode(): bool {
        if (isset($_POST['is_wholesale'])) {
            return !empty($_POST['is_wholesale']) && $_POST['is_wholesale'] !== '0' && $_POST['is_wholesale'] !== 'false';
        }
        if (isset($_GET['is_wholesale'])) {
            return !empty($_GET['is_wholesale']) && $_GET['is_wholesale'] !== '0' && $_GET['is_wholesale'] !== 'false';
        }
        if (!empty($_GET['koux_wholesale'])) {
            return true;
        }
        $val = get_query_var('koux_wholesale');
        if ($val === '1' || $val === true || $val === 1) {
            return true;
        }
        if (!empty($GLOBALS['wp']->query_vars['koux_wholesale'])) {
            return true;
        }
        $spa_opts = function_exists('get_option') ? get_option('prontera_spa_options', []) : [];
        $ws_opts = get_option('koux_wc_sync_options', []);
        $ws_slug = !empty($spa_opts['wholesale_slug']) ? sanitize_title($spa_opts['wholesale_slug']) : (!empty($ws_opts['wholesale_slug']) ? sanitize_title($ws_opts['wholesale_slug']) : 'mayorista');
        $uri = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
        if ($uri && preg_match('#^/' . preg_quote($ws_slug, '#') . '(/.*)?$#', $uri)) {
            return true;
        }
        return false;
    }

    /**
     * Detecta las URLs de catálogo según el modo de activación (Pruebas o Producción) y activa el query var.
     */
    public static function catalogo_redirect($wp) {
        if ((defined('DOING_AJAX') && DOING_AJAX) || is_admin()) {
            return;
        }
        if (!empty($_GET['cb_raw_home']) || !empty($_GET['cb_legacy'])) {
            return;
        }

        $opts = self::get_options();
        if (empty($opts['catalogo_beta_enabled'])) {
            return;
        }

        $request = trim($wp->request ?? '', '/');
        $mode = $opts['catalogo_beta_mode'] ?? 'production';

        $spa_opts = function_exists('get_option') ? get_option('prontera_spa_options', []) : [];
        $ws_opts = get_option('koux_wc_sync_options', []);
        $ws_slug = !empty($spa_opts['wholesale_slug']) ? sanitize_title($spa_opts['wholesale_slug']) : (!empty($ws_opts['wholesale_slug']) ? sanitize_title($ws_opts['wholesale_slug']) : 'mayorista');

        // Match wholesale routes (/mayorista/ y /mayorista/{categoria}/)
        if ($request === $ws_slug || strpos($request, $ws_slug . '/') === 0) {
            $wp->query_vars[self::QV_CATALOGO] = '1';
            $wp->query_vars['koux_wholesale'] = '1';
            if (preg_match('#^' . preg_quote($ws_slug, '#') . '/([^/]+)/?$#', $request, $matches)) {
                $wp->query_vars['product_cat'] = sanitize_title($matches[1]);
            }
            if (!headers_sent()) {
                header('X-Koux-Catalogo: matched_wholesale');
            }
            return;
        }

        if ($mode === 'production') {
            if (
                $request === '' ||
                $request === self::PATH || $request === self::PATH . '/' ||
                strpos($request, 'categoria-producto') === 0 ||
                strpos($request, 'categoria/') === 0 ||
                strpos($request, 'category/') === 0 ||
                strpos($request, 'producto/') === 0 ||
                $request === 'tienda' || $request === 'shop' ||
                $request === 'carrito' || $request === 'cart' ||
                $request === 'finalizar-compra' || $request === 'checkout' ||
                (function_exists('is_shop') && is_shop()) ||
                (function_exists('is_product_category') && is_product_category())
            ) {
                $wp->query_vars[self::QV_CATALOGO] = '1';
                if (preg_match('#^(?:categoria-producto|categoria|category)/([^/]+)/?$#', $request, $matches)) {
                    $wp->query_vars['product_cat'] = sanitize_title($matches[1]);
                }
                if (!headers_sent()) {
                    header('X-Koux-Catalogo: matched_production');
                }
            } else {
                if (!headers_sent()) {
                    header('X-Koux-Catalogo-Request: ' . $request);
                }
            }
        } else {
            if ($request === self::PATH || $request === self::PATH . '/') {
                $wp->query_vars[self::QV_CATALOGO] = '1';
                if (!headers_sent()) {
                    header('X-Koux-Catalogo: matched_test');
                }
            }
        }
    }

    /**
     * Cuando el query var está activo o estamos en modo producción en tienda/categoría, carga el template standalone.
     */
    public static function catalogo_template_redirect() {
        if (!headers_sent()) {
            header('X-Koux-Redirect: checking');
        }
        if (!empty($_GET['cb_raw_home']) || !empty($_GET['cb_legacy'])) {
            return;
        }

        global $wp;
        $opts = self::get_options();
        $mode = $opts['catalogo_beta_mode'] ?? 'production';

        $has_order_key = !empty($_GET['key']) && (strpos((string)$_GET['key'], 'wc_order_') === 0);
        $is_order_received = (function_exists('is_order_received_page') && is_order_received_page()) 
            || (function_exists('is_wc_endpoint_url') && (is_wc_endpoint_url('order-received') || is_wc_endpoint_url('order-pay')))
            || (!empty($_SERVER['REQUEST_URI']) && (strpos($_SERVER['REQUEST_URI'], 'order-received') !== false || strpos($_SERVER['REQUEST_URI'], 'order-pay') !== false))
            || $has_order_key;

        if ($is_order_received) {
            return;
        }

        $should_load = false;
        if (!empty($wp->query_vars[self::QV_CATALOGO]) || self::is_wholesale_mode()) {
            $should_load = true;
        } elseif (!empty($opts['catalogo_beta_enabled']) && $mode === 'production') {
            if (
                (function_exists('is_shop') && is_shop()) || 
                (function_exists('is_product_category') && is_product_category()) ||
                (function_exists('is_product') && is_product()) ||
                (function_exists('is_cart') && is_cart()) ||
                (function_exists('is_checkout') && is_checkout()) ||
                (function_exists('is_front_page') && is_front_page()) ||
                (function_exists('is_home') && is_home())
            ) {
                $should_load = true;
            }
        }

        if ($should_load) {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            if (!headers_sent()) {
                header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0, post-check=0, pre-check=0');
                header('Pragma: no-cache');
                header('Expires: Wed, 11 Jan 1984 05:00:00 GMT');
                header('X-LiteSpeed-Cache-Control: no-cache');
                header('CDN-Cache-Control: no-store');
                header('Cloudflare-CDN-Cache-Control: no-store');
            }
            $tpl = __DIR__ . '/../templates/catalogo-beta.php';
            if (file_exists($tpl)) {
                include $tpl;
                exit;
            }
        }
    }

    public static function catalogo_template($template) {
        add_action('wp_footer', function() use ($template) {
            echo "<!-- DEBUG: catalogo_template reached. template=$template -->";
        });
        if (!empty($_GET['cb_raw_home']) || !empty($_GET['cb_legacy'])) {
            return $template;
        }

        global $wp;
        $opts = self::get_options();
        $mode = $opts['catalogo_beta_mode'] ?? 'production';

        $has_order_key = !empty($_GET['key']) && (strpos((string)$_GET['key'], 'wc_order_') === 0);
        $is_order_received = (function_exists('is_order_received_page') && is_order_received_page()) 
            || (function_exists('is_wc_endpoint_url') && (is_wc_endpoint_url('order-received') || is_wc_endpoint_url('order-pay')))
            || (!empty($_SERVER['REQUEST_URI']) && (strpos($_SERVER['REQUEST_URI'], 'order-received') !== false || strpos($_SERVER['REQUEST_URI'], 'order-pay') !== false))
            || $has_order_key;

        if ($is_order_received) {
            return $template;
        }

        if (!empty($wp->query_vars[self::QV_CATALOGO])) {
            $tpl = __DIR__ . '/../templates/catalogo-beta.php';
            if (file_exists($tpl)) {
                return $tpl;
            }
        } elseif (!empty($opts['catalogo_beta_enabled']) && $mode === 'production') {
            if (
                (function_exists('is_shop') && is_shop()) || 
                (function_exists('is_product_category') && is_product_category()) ||
                (function_exists('is_product') && is_product()) ||
                (function_exists('is_cart') && is_cart()) ||
                (function_exists('is_checkout') && is_checkout()) ||
                (function_exists('is_front_page') && is_front_page()) ||
                (function_exists('is_home') && is_home())
            ) {
                $tpl = __DIR__ . '/../templates/catalogo-beta.php';
                if (file_exists($tpl)) {
                    return $tpl;
                }
            }
        }
        return $template;
    }

    // ═══════════════════════════════════════════════════════════
    //  SETTINGS — defaults, sanitize, get
    // ═══════════════════════════════════════════════════════════

    /**
     * Valores por defecto del módulo.
     * NOTA: se almacenan mezclados dentro de la misma option del plugin principal
     * (self::OPT_KEY de KouxFlexible_WC_Integration) para mantener la misma
     * lógica de merge que ya usa el plugin.
     */
    public static function default_options() {
        return [
            // General
            'catalogo_beta_enabled'             => true,
            'catalogo_beta_product_order'       => [],
            'catalogo_beta_design'              => 'minimal',
            'catalogo_beta_single_design'       => 'drawer',
            'catalogo_beta_columns_desktop'     => 3,
            'catalogo_beta_columns_mobile'      => 2,
            'catalogo_beta_rows_desktop'        => 1,
            'catalogo_beta_rows_mobile'         => 1,
            'catalogo_beta_products_per_page'   => 24,
            'catalogo_beta_show_all_categories' => true,
            'catalogo_beta_header_height_desktop' => 140,
            // Colores
            'catalogo_beta_bg_color'            => '#0a0a0a',
            'catalogo_beta_card_bg'             => '#141414',
            'catalogo_beta_text_color'          => '#ffffff',
            'catalogo_beta_accent_color'        => '#c9a84c',
            'catalogo_beta_price_color'         => '#a8f0c6',
            'catalogo_beta_installment_color'   => '#FFD700',
            'catalogo_beta_header_bg'           => '#0a0a0a',
            // Tipografía
            'catalogo_beta_font_family'         => 'Montserrat',
            'catalogo_beta_font_weight_title'   => '600',
            'catalogo_beta_font_size_title'     => 13,
            'catalogo_beta_font_size_price'     => 17,
            'catalogo_beta_scale_title_desktop' => 40,
            'catalogo_beta_scale_price_desktop' => 40,
            'catalogo_beta_scale_aux_desktop'   => 40,
            'catalogo_beta_desktop_font_scale'  => 40,
            // Layout & Imágenes
            'catalogo_beta_border_radius'       => 10,
            'catalogo_beta_show_category_filter'=> true,
            'catalogo_beta_show_installments'   => true,
            'catalogo_beta_image_ratio'         => '4/5',
            'catalogo_beta_image_fit'           => 'cover',
            'catalogo_beta_image_bg'            => '#1a1a2e',
            'catalogo_beta_text_align'          => 'left',
            'catalogo_beta_compact_spacing'     => true,
            'catalogo_beta_logo_collapsed_size' => 36,
            // Indicador Scroll
            'catalogo_beta_show_scroll_arrow'   => true,
            'catalogo_beta_scroll_arrow_style'  => 'minimal',
            'catalogo_beta_scroll_arrow_autohide' => true,
            'catalogo_beta_videacao_global_scroll_btn' => true,
            'catalogo_beta_controls_autofade'         => true,
            'catalogo_beta_controls_autofade_delay'   => 2500,
            'catalogo_beta_controls_autofade_opacity' => 20,
            'catalogo_beta_arrow_vertical_size_mobile'   => 14,
            'catalogo_beta_arrow_vertical_size_desktop'  => 18,
            'catalogo_beta_arrow_horizontal_size_mobile' => 14,
            'catalogo_beta_arrow_horizontal_size_desktop'=> 20,
            'catalogo_beta_enable_horizontal_swipe' => true,
            'catalogo_beta_show_edge_arrows'        => true,
            'catalogo_beta_edge_arrows_autocollapse'=> true,
            'catalogo_beta_desktop_contained'       => false,
            'catalogo_beta_intro_wiggle'            => true,
            'catalogo_beta_swipe_font_family'       => 'Montserrat',
            'catalogo_beta_swipe_font_weight'       => '400',
            // Animaciones y Segunda Foto
            'catalogo_beta_text_animation'      => 'slide_fade',
            'catalogo_beta_hover_effect'        => 'none',
            'catalogo_beta_gallery_transition'  => 'video_slide',
            'catalogo_beta_enable_secondary_img'=> true,
            'catalogo_beta_show_gallery_dots'   => true,
            'catalogo_beta_auto_gallery'        => false,
            'catalogo_beta_auto_gallery_desktop' => true,
            'catalogo_beta_auto_gallery_mobile'  => false,
            'catalogo_beta_auto_gallery_interval' => 5,
            'catalogo_beta_anim_duration'         => 0.45,
            'catalogo_beta_cat_transition_duration' => 0.35,
            'catalogo_beta_price_merge_delay'     => 600,
            'catalogo_beta_price_unmerge_timeout' => 20000,
            'catalogo_beta_price_fold_direction'  => 'unmerged_to_merged',
            'catalogo_beta_edge_collapse_timeout' => 2500,
            'catalogo_beta_title_overlay_anim'    => false,
            'catalogo_beta_title_anim_duration'   => 1.2,
            'catalogo_beta_title_overlay_color'   => '#FFD700',
            'catalogo_beta_initial_title_color'   => '#FFD700',
            'catalogo_beta_final_title_color'     => '#FFFFFF',
            // ─── Logos & Marca (Desktop & Móvil / Desplegado & Plegado) ──────
            'catalogo_beta_logo_desktop_type'            => 'image_only', // 'image_only' | 'text_only' | 'image_text' | 'brand_tagline'
            'catalogo_beta_logo_desktop_img_url'         => '',
            'catalogo_beta_logo_desktop_text'            => '',
            'catalogo_beta_logo_desktop_tagline'         => 'ARGENTINA',
            'catalogo_beta_logo_desktop_size'            => 44,
            'catalogo_beta_logo_desktop_merge'           => true,
            'catalogo_beta_logo_desktop_collapsed_type'  => 'image_only', // 'image_only' | 'text_only' | 'image_text'
            'catalogo_beta_logo_desktop_collapsed_img_url' => '',
            'catalogo_beta_logo_desktop_collapsed_text'  => '',
            'catalogo_beta_logo_desktop_collapsed_size'  => 36,

            'catalogo_beta_logo_mobile_type'             => 'image_only', // 'image_only' | 'text_only' | 'image_text' | 'brand_tagline'
            'catalogo_beta_logo_mobile_img_url'          => '',
            'catalogo_beta_logo_mobile_text'             => '',
            'catalogo_beta_logo_mobile_tagline'          => 'ARGENTINA',
            'catalogo_beta_logo_mobile_size'             => 36,
            'catalogo_beta_logo_mobile_merge'            => true,
            'catalogo_beta_logo_mobile_collapsed_type'   => 'image_only', // 'image_only' | 'text_only' | 'image_text'
            'catalogo_beta_logo_mobile_collapsed_img_url'=> '',
            'catalogo_beta_logo_mobile_collapsed_text'   => '',
            'catalogo_beta_logo_mobile_collapsed_size'   => 30,

            // Legacy fallbacks y opciones avanzadas de plegado
            'catalogo_beta_logo_merge'            => true,
            'catalogo_beta_logo_icon_url'         => '',
            'catalogo_beta_logo_img_url'          => '',
            'catalogo_beta_logo_interaction_mode' => 'scroll_auto',
            'catalogo_beta_logo_fold_effect'      => 'fade_shrink',
            'catalogo_beta_logo_tagline_align'    => 'left',
            'catalogo_beta_logo_tagline_color'    => '',
            'catalogo_beta_logo_mobile_autocollapse' => true,
            'catalogo_beta_logo_mobile_collapse_delay' => 3000,
            'catalogo_beta_logo_mobile_permanent_collapse' => true,
            'catalogo_beta_logo_glow_enabled'     => true,
            'catalogo_beta_logo_glow_hover'       => true,
            'catalogo_beta_logo_glow_active'      => true,
            'catalogo_beta_logo_glow_color'       => '#c9a84c',
            'catalogo_beta_logo_glow_intensity'   => 'medium',
            // Sneak Peek & Intro Animation
            'catalogo_beta_sneak_peek'            => 'subtle',
            'catalogo_beta_intro_bounce'          => false,
            'catalogo_beta_intro_mode_desktop'    => 'slide_down',
            'catalogo_beta_intro_mode_mobile'     => 'slide_down',
            // Configuración del Header (Desktop & Mobile)
            'catalogo_beta_header_layout'          => 'left_logo',
            'catalogo_beta_header_topbar_enabled'  => false,
            'catalogo_beta_header_topbar_text'     => 'Envíos a todo el país | 6 Cuotas Sin Interés',
            'catalogo_beta_header_hover_image'     => '',
            'catalogo_beta_menu_hover_effect'      => 'none',
            'catalogo_beta_header_height_desktop'       => 140,
            'catalogo_beta_header_height_mobile'        => 52,
            'catalogo_beta_header_padding_x_dt'         => 32,
            'catalogo_beta_header_padding_x_mb'         => 12,
            'catalogo_beta_header_gap_dt'               => 20,
            'catalogo_beta_header_gap_mb'               => 8,
            'catalogo_beta_header_bg_static'            => 'linear-gradient(180deg, rgba(10, 10, 10, 0.85) 0%, rgba(10, 10, 10, 0.35) 70%, rgba(10, 10, 10, 0) 100%)',
            'catalogo_beta_header_bg_scrolled'          => 'rgba(10, 10, 10, 0.88)',
            'catalogo_beta_header_blur_static'          => 16,
            'catalogo_beta_header_blur_scrolled'        => 20,
            'catalogo_beta_header_border_bottom'        => true,
            'catalogo_beta_header_border_color'         => 'rgba(255, 255, 255, 0.08)',
            'catalogo_beta_header_element_scaling'      => false,
            'catalogo_beta_header_logo_size_dt'         => 16,
            'catalogo_beta_header_pills_size_dt'        => 12,
            'catalogo_beta_header_cart_icon_size_dt'    => 20,
            'catalogo_beta_header_button_style_dt'      => 'minimal',
            'catalogo_beta_header_button_style_mb'      => 'inherit',
            'catalogo_beta_header_pills_shape'          => 'pill',
            'catalogo_beta_header_pills_glow_inner'     => false,
            'catalogo_beta_header_align_dt'             => 'left',
            'catalogo_beta_pills_autocollapse_desktop'  => false,
            'catalogo_beta_pills_autocollapse_mobile'   => false,
            // Tipografía y Estilos del Header
            'catalogo_beta_header_font_family'          => 'inherit',
            'catalogo_beta_header_font_weight'          => '600',
            'catalogo_beta_header_text_transform'       => 'uppercase',
            'catalogo_beta_header_letter_spacing'        => '0.05em',
            'catalogo_beta_header_btn_hover_color'       => '',
            'catalogo_beta_header_btn_hover_bg'          => '',
            'catalogo_beta_header_btn_active_color'      => '',
            'catalogo_beta_header_btn_active_bg'         => '',
            'catalogo_beta_header_btn_underline'         => false,
            'catalogo_beta_header_btn_hover_effects'     => [],
            'catalogo_beta_header_btn_active_effects'    => [],
            'catalogo_beta_show_category_hud'            => true,
            'catalogo_beta_cart_button_enabled'          => true,
            'catalogo_beta_cart_button_action'           => 'cart',
            'catalogo_beta_cart_button_display_mode'     => 'icon_only',
            'catalogo_beta_cart_button_label'            => 'Carrito',
            'catalogo_beta_cart_button_url'              => '',
            // Modo de Activación
            'catalogo_beta_mode'                  => 'production', // 'test' | 'production'
            // Footer del Catálogo
            'catalogo_beta_footer_enabled'        => true,
            'catalogo_beta_footer_copyright'      => '© ' . date('Y') . ' KOUX. Todos los derechos reservados.',
            'catalogo_beta_footer_show_payments'  => true,
            'catalogo_beta_footer_show_shipping'  => true,

            // Inicio SPA Nativa & Portada
            'catalogo_beta_home_mode'             => 'native',
            'catalogo_beta_initial_tab'           => '',
            'catalogo_beta_home_dots_display'     => 'all',
            'catalogo_beta_home_btn_bg'           => '#ffffff',
            'catalogo_beta_home_btn_text'         => '#000000',
            'catalogo_beta_home_btn_hover_bg'     => '#c9a84c',
            'catalogo_beta_home_btn_hover_text'   => '#000000',
            'catalogo_beta_home_dots_color'       => '#ffffff',
            'catalogo_beta_home_badge_bg'         => '#00d4aa',

            // Portada / Hero Parallax Background (Software Animations & Glows)
            'catalogo_beta_hero_bg_mode'          => 'image',           // image, animated, hybrid
            'catalogo_beta_hero_animated_bg'      => 'saas_mesh_glow',  // saas_mesh_glow, cyber_grid_horizon, neural_constellation, aurora_wave_glow, quantum_matrix_stream, tech_circuit_flow, particle_warp_field, geometric_isometric_glass
            'catalogo_beta_hero_anim_color_1'     => '#00d4aa',
            'catalogo_beta_hero_anim_color_2'     => '#3b82f6',
            'catalogo_beta_hero_anim_speed'       => 'normal',          // slow, normal, fast
            'catalogo_beta_hero_anim_mouse_glow'  => true,
            'catalogo_beta_hero_overlay_darkness' => 50,
            'catalogo_beta_hero_img_desktop'      => 'https://koux.com.ar/wp-content/uploads/2024/02/cueros22-1.jpg',
            'catalogo_beta_hero_img_mobile'       => '',
            'catalogo_beta_hero_title'            => 'KOUX',
            'catalogo_beta_hero_subtitle'         => 'Nueva Temporada',

            'catalogo_beta_home_slides'           => [
                [
                    'id'                => 1,
                    'active'            => true,
                    'bg_mode'           => 'animated',
                    'animated_bg'       => 'saas_mesh_glow',
                    'anim_color_1'      => '#00d4aa',
                    'anim_color_2'      => '#3b82f6',
                    'anim_speed'        => 'normal',
                    'anim_mouse_glow'   => true,
                    'image_desktop'     => 'https://koux.com.ar/wp-content/uploads/2024/02/cueros22-1.jpg',
                    'image_mobile'      => 'https://koux.com.ar/wp-content/uploads/2024/02/cueros22-1.jpg',
                    'badge'             => 'NUEVA TEMPORADA 2026',
                    'badge_style'       => 'pill',
                    'title'             => 'DISEÑO ATEMPORAL & ELEGANCIA',
                    'description'       => 'Confección artesanal en cuero legítimo argentino. Envíos a todo el país.',
                    'button_text'       => 'EXPLORAR COLECCIÓN',
                    'button_style'      => 'pill',
                    'button_category'   => 'all',
                    'text_align'        => 'left',
                    'overlay_darkness'  => 50,
                ],
                [
                    'id'                => 2,
                    'active'            => true,
                    'bg_mode'           => 'animated',
                    'animated_bg'       => 'cyber_grid_horizon',
                    'anim_color_1'      => '#8b5cf6',
                    'anim_color_2'      => '#06b6d4',
                    'anim_speed'        => 'normal',
                    'anim_mouse_glow'   => true,
                    'image_desktop'     => 'https://koux.com.ar/wp-content/uploads/2024/02/cueros22-1.jpg',
                    'image_mobile'      => 'https://koux.com.ar/wp-content/uploads/2024/02/cueros22-1.jpg',
                    'badge'             => 'EDICIÓN EXCLUSIVA',
                    'badge_style'       => 'pill',
                    'title'             => 'CAMPERAS & CHAQUETAS',
                    'description'       => 'Cortes impecables, máxima durabilidad y 6 cuotas sin interés.',
                    'button_text'       => 'VER CAMPERAS',
                    'button_style'      => 'pill',
                    'button_category'   => 'masculino',
                    'text_align'        => 'left',
                    'overlay_darkness'  => 45,
                ],
                [
                    'id'                => 3,
                    'active'            => true,
                    'bg_mode'           => 'animated',
                    'animated_bg'       => 'neural_constellation',
                    'anim_color_1'      => '#ffd700',
                    'anim_color_2'      => '#ff5722',
                    'anim_speed'        => 'normal',
                    'anim_mouse_glow'   => true,
                    'image_desktop'     => 'https://koux.com.ar/wp-content/uploads/2024/02/cueros22-1.jpg',
                    'image_mobile'      => 'https://koux.com.ar/wp-content/uploads/2024/02/cueros22-1.jpg',
                    'badge'             => 'ACCESORIOS PREMIUM',
                    'badge_style'       => 'pill',
                    'title'             => 'BOLSOS & CARTERAS',
                    'description'       => 'El complemento perfecto para acompañar tu estilo todos los días.',
                    'button_text'       => 'VER BOLSOS',
                    'button_style'      => 'pill',
                    'button_category'   => 'bolsos-y-carteras',
                    'text_align'        => 'left',
                    'overlay_darkness'  => 50,
                ],
            ],

            // Contacto, WhatsApp & Ubicación (Bottom Sheet Drawer)
            'catalogo_beta_contact_drawer_enabled' => true,
            'catalogo_beta_store_name'            => 'Tienda Koux en Ciudad de Buenos Aires',
            'catalogo_beta_store_address'         => 'Malabia 15, Villa Crespo, C.A.B.A., C1414DLA',
            'catalogo_beta_store_hours'           => 'Lun a Vie: 10:00 a 19:00 hs | Sáb: 10:00 a 14:00 hs',
            'catalogo_beta_store_phone'           => '(+54) 9 11 2397 7082',
            'catalogo_beta_store_email'           => 'cueros@koux.com.ar',
            'catalogo_beta_store_photo'           => 'https://koux.com.ar/wp-content/uploads/2024/02/cueros22-1.jpg',
            'catalogo_beta_store_maps_query'      => 'Malabia 15, Villa Crespo, Buenos Aires',
            'catalogo_beta_whatsapp_phone'        => '5491123977082',
            'catalogo_beta_whatsapp_default_msg'  => '¡Hola KOUX! Quisiera hacer una consulta...',
            'catalogo_beta_contact_scroll_trigger'=> true,
            'catalogo_beta_contact_btn_position'  => 'right',
            'catalogo_beta_contact_float_text'      => 'WhatsApp & Local',
            'catalogo_beta_contact_fold_delay'     => 3.5,
            'catalogo_beta_contact_fold_opacity'   => 35,
            'catalogo_beta_contact_float_bottom_mb'=> 20,
            'catalogo_beta_status_badge_style'     => 'pill',
            'catalogo_beta_status_open_text'        => '🟢 Abierto ahora',
            'catalogo_beta_status_closed_text'      => '🔴 Cerrado ahora',
            'catalogo_beta_contact_float_style'     => 'pill',
            'catalogo_beta_contact_btn_animation'  => 'pulse',
            'catalogo_beta_contact_drawer_effect'   => 'expand',
            'catalogo_beta_whatsapp_chips'         => [
                ['label' => '📦 Envio y Cambio de talles', 'msg' => 'El envio y cambio es gratuito. Hablanos para realizar tu cambio'],
                ['label' => '📐 Ayuda de Talle', 'msg' => 'Revisa la tabla de talles de cada producto y no dudes en consultarnos por dudas'],
                ['label' => '💼 Mayoristas', 'msg' => 'Esperamos tu consulta por Whatsapp o nuestro local'],
                ['label' => '🇺🇾 Ventas Uruguay', 'msg' => 'Visita nuestra web de uruguay para visitarnos directamente en Montevideo! www.koux.uy'],
                ['label' => '✈Ventas Internacionales', 'msg' => 'Realizamos ventas internacionales con envio gratuito con la 3era unidad. Consultanos'],
            ],

            // ─── Entrega Inmediata & Disponibilidad / Stock ────────
            'catalogo_beta_hide_out_of_stock'       => false,
            'catalogo_beta_hide_disabled_sale'      => false,
            'catalogo_beta_badge_inmediata_enabled' => true,
            'catalogo_beta_badge_inmediata_text'    => 'Entrega Inmediata',
            'catalogo_beta_badge_inmediata_bg'      => '#10b981',
            'catalogo_beta_badge_inmediata_color'   => '#ffffff',
        ];
    }

    /**
     * Retorna la lista de checkboxes que existen físicamente en cada categoría/pestaña.
     * De esta forma, al guardar una pestaña particular (ej. Contenido Central),
     * los checkboxes de otras pestañas (ej. Header o Footer) NO son interpretados como desmarcados.
     */
    public static function get_registered_checkboxes_by_category($category = 'all') {
        $header_checkboxes = [
            'catalogo_beta_pills_autocollapse_desktop',
            'catalogo_beta_pills_autocollapse_mobile',
            'catalogo_beta_header_border_bottom',
            'catalogo_beta_header_element_scaling',
            'catalogo_beta_header_pills_glow_inner',
            'catalogo_beta_show_category_hud',
            'catalogo_beta_logo_desktop_merge',
            'catalogo_beta_logo_mobile_merge',
            'catalogo_beta_logo_mobile_autocollapse',
            'catalogo_beta_logo_mobile_permanent_collapse',
            'catalogo_beta_logo_glow_enabled',
            'catalogo_beta_logo_glow_hover',
            'catalogo_beta_logo_glow_active',
            'catalogo_beta_header_topbar_enabled',
            'catalogo_beta_header_btn_underline',
            'catalogo_beta_cart_button_enabled',
        ];

        $footer_checkboxes = [
            'catalogo_beta_footer_enabled',
            'catalogo_beta_footer_show_payments',
            'catalogo_beta_footer_show_shipping',
            'catalogo_beta_contact_drawer_enabled',
            'catalogo_beta_contact_scroll_trigger',
        ];

        $contenido_checkboxes = [
            'catalogo_beta_enabled',
            'catalogo_beta_show_all_categories',
            'catalogo_beta_show_category_filter',
            'catalogo_beta_compact_spacing',
            'catalogo_beta_enable_horizontal_swipe',
            'catalogo_beta_show_scroll_arrow',
            'catalogo_beta_videacao_global_scroll_btn',
            'catalogo_beta_scroll_arrow_autohide',
            'catalogo_beta_videacao_global_scroll_btn',
            'catalogo_beta_intro_wiggle',
            'catalogo_beta_intro_bounce',
            'catalogo_beta_show_edge_arrows',
            'catalogo_beta_edge_arrows_autocollapse',
            'catalogo_beta_desktop_contained',
            'catalogo_beta_controls_autofade',
            'catalogo_beta_enable_secondary_img',
            'catalogo_beta_auto_gallery',
            'catalogo_beta_auto_gallery_desktop',
            'catalogo_beta_auto_gallery_mobile',
            'catalogo_beta_show_gallery_dots',
            'catalogo_beta_badge_inmediata_enabled',
            'catalogo_beta_show_installments',
            'catalogo_beta_title_overlay_anim',
            'catalogo_beta_hide_out_of_stock',
            'catalogo_beta_hide_disabled_sale',
            'catalogo_beta_hero_anim_mouse_glow',
        ];

        $header_menus_checkboxes = [];
        $header_estilos_checkboxes = $header_checkboxes;

        $body_estilos_checkboxes = [
            'catalogo_beta_show_scroll_arrow',
            'catalogo_beta_videacao_global_scroll_btn',
            'catalogo_beta_scroll_arrow_autohide',
            'catalogo_beta_intro_wiggle',
            'catalogo_beta_intro_bounce',
            'catalogo_beta_show_edge_arrows',
            'catalogo_beta_edge_arrows_autocollapse',
            'catalogo_beta_desktop_contained',
            'catalogo_beta_controls_autofade',
        ];

        $body_portada_checkboxes = [
            'catalogo_beta_hero_anim_mouse_glow',
        ];

        $body_wc_catalogo_checkboxes = [
            'catalogo_beta_enabled',
            'catalogo_beta_show_all_categories',
            'catalogo_beta_show_category_filter',
            'catalogo_beta_compact_spacing',
            'catalogo_beta_enable_horizontal_swipe',
            'catalogo_beta_enable_secondary_img',
            'catalogo_beta_auto_gallery',
            'catalogo_beta_auto_gallery_desktop',
            'catalogo_beta_auto_gallery_mobile',
            'catalogo_beta_show_gallery_dots',
            'catalogo_beta_badge_inmediata_enabled',
            'catalogo_beta_hide_out_of_stock',
            'catalogo_beta_hide_disabled_sale',
        ];

        $body_wc_pricing_checkboxes = [
            'catalogo_beta_show_installments',
            'catalogo_beta_title_overlay_anim',
        ];

        if ($category === 'header_menus') {
            return $header_menus_checkboxes;
        }
        if ($category === 'header_estilos' || $category === 'header') {
            return $header_estilos_checkboxes;
        }
        if ($category === 'body_estilos') {
            return $body_estilos_checkboxes;
        }
        if ($category === 'body_portada') {
            return $body_portada_checkboxes;
        }
        if ($category === 'body_wc_catalogo') {
            return $body_wc_catalogo_checkboxes;
        }
        if ($category === 'body_wc_pricing') {
            return $body_wc_pricing_checkboxes;
        }
        if ($category === 'footer') {
            return $footer_checkboxes;
        }
        if ($category === 'contenido') {
            return $contenido_checkboxes;
        }

        return array_values(array_unique(array_merge($header_checkboxes, $footer_checkboxes, $contenido_checkboxes)));
    }

    /**
     * Retorna la lista de TODOS los campos asignados y renderizados para cada categoría.
     * Esto permite aislar y blindar el guardado por pestaña: si se guarda desde Header,
     * los campos pertenecientes a Contenido o Footer JAMÁS se sobreescriben ni caen a defaults.
     */
    public static function get_fields_by_category($category = 'all') {
        $header_fields = [
            'catalogo_beta_cart_button_action',
            'catalogo_beta_cart_button_display_mode',
            'catalogo_beta_cart_button_enabled',
            'catalogo_beta_cart_button_label',
            'catalogo_beta_cart_button_url',
            'catalogo_beta_header_align_dt',
            'catalogo_beta_header_bg',
            'catalogo_beta_header_bg_scrolled',
            'catalogo_beta_header_bg_static',
            'catalogo_beta_header_blur_scrolled',
            'catalogo_beta_header_blur_static',
            'catalogo_beta_header_border_bottom',
            'catalogo_beta_header_border_color',
            'catalogo_beta_header_btn_active_bg',
            'catalogo_beta_header_btn_active_color',
            'catalogo_beta_header_btn_active_effects',
            'catalogo_beta_header_btn_hover_bg',
            'catalogo_beta_header_btn_hover_color',
            'catalogo_beta_header_btn_hover_effects',
            'catalogo_beta_header_btn_underline',
            'catalogo_beta_header_button_style_dt',
            'catalogo_beta_header_button_style_mb',
            'catalogo_beta_header_cart_icon_size_dt',
            'catalogo_beta_header_element_scaling',
            'catalogo_beta_header_font_family',
            'catalogo_beta_header_font_weight',
            'catalogo_beta_header_gap_dt',
            'catalogo_beta_header_gap_mb',
            'catalogo_beta_header_height_desktop',
            'catalogo_beta_header_height_mobile',
            'catalogo_beta_header_hover_image',
            'catalogo_beta_header_layout',
            'catalogo_beta_header_letter_spacing',
            'catalogo_beta_header_logo_size_dt',
            'catalogo_beta_header_padding_x_dt',
            'catalogo_beta_header_padding_x_mb',
            'catalogo_beta_header_pills_glow_inner',
            'catalogo_beta_header_pills_shape',
            'catalogo_beta_header_pills_size_dt',
            'catalogo_beta_header_text_transform',
            'catalogo_beta_initial_tab',
            'catalogo_beta_category_config',
            'catalogo_beta_header_topbar_enabled',
            'catalogo_beta_header_topbar_text',
            'catalogo_beta_logo_desktop_collapsed_img_url',
            'catalogo_beta_logo_desktop_collapsed_size',
            'catalogo_beta_logo_desktop_collapsed_text',
            'catalogo_beta_logo_desktop_collapsed_type',
            'catalogo_beta_logo_desktop_img_url',
            'catalogo_beta_logo_desktop_merge',
            'catalogo_beta_logo_desktop_size',
            'catalogo_beta_logo_desktop_tagline',
            'catalogo_beta_logo_desktop_text',
            'catalogo_beta_logo_desktop_type',
            'catalogo_beta_logo_fold_effect',
            'catalogo_beta_logo_glow_active',
            'catalogo_beta_logo_glow_color',
            'catalogo_beta_logo_glow_enabled',
            'catalogo_beta_logo_glow_hover',
            'catalogo_beta_logo_glow_intensity',
            'catalogo_beta_logo_icon_url',
            'catalogo_beta_logo_img_url',
            'catalogo_beta_logo_interaction_mode',
            'catalogo_beta_logo_merge',
            'catalogo_beta_logo_mobile_autocollapse',
            'catalogo_beta_logo_mobile_collapse_delay',
            'catalogo_beta_logo_mobile_collapsed_img_url',
            'catalogo_beta_logo_mobile_collapsed_size',
            'catalogo_beta_logo_mobile_collapsed_text',
            'catalogo_beta_logo_mobile_collapsed_type',
            'catalogo_beta_logo_mobile_img_url',
            'catalogo_beta_logo_mobile_merge',
            'catalogo_beta_logo_mobile_permanent_collapse',
            'catalogo_beta_logo_mobile_size',
            'catalogo_beta_logo_mobile_tagline',
            'catalogo_beta_logo_mobile_text',
            'catalogo_beta_logo_mobile_type',
            'catalogo_beta_logo_tagline_align',
            'catalogo_beta_logo_tagline_color',
            'catalogo_beta_menu_hover_effect',
            'catalogo_beta_pills_autocollapse_desktop',
            'catalogo_beta_pills_autocollapse_mobile',
            'catalogo_beta_show_category_hud',
        ];

        $footer_fields = [
            'catalogo_beta_contact_btn_animation',
            'catalogo_beta_contact_btn_position',
            'catalogo_beta_contact_drawer_effect',
            'catalogo_beta_contact_drawer_enabled',
            'catalogo_beta_contact_float_bottom_mb',
            'catalogo_beta_contact_float_style',
            'catalogo_beta_contact_float_text',
            'catalogo_beta_contact_fold_delay',
            'catalogo_beta_contact_fold_opacity',
            'catalogo_beta_contact_scroll_trigger',
            'catalogo_beta_footer_copyright',
            'catalogo_beta_footer_enabled',
            'catalogo_beta_footer_show_payments',
            'catalogo_beta_footer_show_shipping',
            'catalogo_beta_status_badge_style',
            'catalogo_beta_status_closed_text',
            'catalogo_beta_status_open_text',
            'catalogo_beta_store_address',
            'catalogo_beta_store_email',
            'catalogo_beta_store_hours',
            'catalogo_beta_store_maps_query',
            'catalogo_beta_store_name',
            'catalogo_beta_store_phone',
            'catalogo_beta_store_photo',
            'catalogo_beta_whatsapp_chips',
            'catalogo_beta_whatsapp_default_msg',
            'catalogo_beta_whatsapp_phone',
        ];

        $contenido_fields = [
            'catalogo_beta_accent_color',
            'catalogo_beta_anim_duration',
            'catalogo_beta_arrow_horizontal_size_desktop',
            'catalogo_beta_arrow_horizontal_size_mobile',
            'catalogo_beta_arrow_vertical_size_desktop',
            'catalogo_beta_arrow_vertical_size_mobile',
            'catalogo_beta_auto_gallery',
            'catalogo_beta_auto_gallery_desktop',
            'catalogo_beta_auto_gallery_interval',
            'catalogo_beta_auto_gallery_mobile',
            'catalogo_beta_badge_inmediata_bg',
            'catalogo_beta_badge_inmediata_color',
            'catalogo_beta_badge_inmediata_enabled',
            'catalogo_beta_badge_inmediata_text',
            'catalogo_beta_bg_color',
            'catalogo_beta_border_radius',
            'catalogo_beta_card_bg',
            'catalogo_beta_cat_transition_duration',
            'catalogo_beta_category_config',
            'catalogo_beta_columns_desktop',
            'catalogo_beta_columns_mobile',
            'catalogo_beta_compact_spacing',
            'catalogo_beta_controls_autofade',
            'catalogo_beta_controls_autofade_delay',
            'catalogo_beta_controls_autofade_opacity',
            'catalogo_beta_design',
            'catalogo_beta_desktop_contained',
            'catalogo_beta_desktop_font_scale',
            'catalogo_beta_edge_arrows_autocollapse',
            'catalogo_beta_edge_collapse_timeout',
            'catalogo_beta_enable_horizontal_swipe',
            'catalogo_beta_enable_secondary_img',
            'catalogo_beta_enabled',
            'catalogo_beta_final_title_color',
            'catalogo_beta_font_family',
            'catalogo_beta_font_size_price',
            'catalogo_beta_font_size_title',
            'catalogo_beta_font_weight_title',
            'catalogo_beta_gallery_transition',
            'catalogo_beta_hero_anim_color_1',
            'catalogo_beta_hero_anim_color_2',
            'catalogo_beta_hero_anim_mouse_glow',
            'catalogo_beta_hero_anim_speed',
            'catalogo_beta_hero_animated_bg',
            'catalogo_beta_hero_bg_mode',
            'catalogo_beta_hero_img_desktop',
            'catalogo_beta_hero_img_mobile',
            'catalogo_beta_hero_overlay_darkness',
            'catalogo_beta_hero_subtitle',
            'catalogo_beta_hero_title',
            'catalogo_beta_hide_disabled_sale',
            'catalogo_beta_hide_out_of_stock',
            'catalogo_beta_home_badge_bg',
            'catalogo_beta_home_btn_bg',
            'catalogo_beta_home_btn_hover_bg',
            'catalogo_beta_home_btn_hover_text',
            'catalogo_beta_home_btn_text',
            'catalogo_beta_home_dots_color',
            'catalogo_beta_home_dots_display',
            'catalogo_beta_home_mode',
            'catalogo_beta_initial_tab',
            'catalogo_beta_home_slides',
            'catalogo_beta_home_text_animation',
            'catalogo_beta_hover_effect',
            'catalogo_beta_image_bg',
            'catalogo_beta_image_fit',
            'catalogo_beta_image_ratio',
            'catalogo_beta_initial_title_color',
            'catalogo_beta_installment_color',
            'catalogo_beta_intro_bounce',
            'catalogo_beta_intro_mode_desktop',
            'catalogo_beta_intro_mode_mobile',
            'catalogo_beta_intro_wiggle',
            'catalogo_beta_logo_collapsed_size',
            'catalogo_beta_mode',
            'catalogo_beta_price_color',
            'catalogo_beta_price_fold_direction',
            'catalogo_beta_price_merge_delay',
            'catalogo_beta_price_unmerge_timeout',
            'catalogo_beta_product_order',
            'catalogo_beta_products_per_page',
            'catalogo_beta_rows_desktop',
            'catalogo_beta_rows_mobile',
            'catalogo_beta_scale_aux_desktop',
            'catalogo_beta_scale_price_desktop',
            'catalogo_beta_scale_title_desktop',
            'catalogo_beta_scroll_arrow_autohide',
            'catalogo_beta_videacao_global_scroll_btn',
            'catalogo_beta_scroll_arrow_style',
            'catalogo_beta_show_all_categories',
            'catalogo_beta_show_category_filter',
            'catalogo_beta_show_edge_arrows',
            'catalogo_beta_show_gallery_dots',
            'catalogo_beta_show_installments',
            'catalogo_beta_show_scroll_arrow',
            'catalogo_beta_videacao_global_scroll_btn',
            'catalogo_beta_single_design',
            'catalogo_beta_sneak_peek',
            'catalogo_beta_swipe_font_family',
            'catalogo_beta_swipe_font_weight',
            'catalogo_beta_text_align',
            'catalogo_beta_text_animation',
            'catalogo_beta_text_color',
            'catalogo_beta_title_anim_duration',
            'catalogo_beta_title_overlay_anim',
            'catalogo_beta_title_overlay_color',
            'pricing_cash_label',
            'pricing_installment_prefix',
            'pricing_text_color',
            'pricing_total_prefix',
            'pricing_total_suffix',
        ];

        $header_menus_fields = [
            'catalogo_beta_category_config',
            'catalogo_beta_initial_tab',
        ];
        $header_estilos_fields = array_values(array_diff($header_fields, $header_menus_fields));

        $body_estilos_fields = [
            'catalogo_beta_accent_color',
            'catalogo_beta_arrow_horizontal_size_desktop',
            'catalogo_beta_arrow_horizontal_size_mobile',
            'catalogo_beta_arrow_vertical_size_desktop',
            'catalogo_beta_arrow_vertical_size_mobile',
            'catalogo_beta_bg_color',
            'catalogo_beta_border_radius',
            'catalogo_beta_card_bg',
            'catalogo_beta_cat_transition_duration',
            'catalogo_beta_controls_autofade',
            'catalogo_beta_controls_autofade_delay',
            'catalogo_beta_controls_autofade_opacity',
            'catalogo_beta_desktop_contained',
            'catalogo_beta_desktop_font_scale',
            'catalogo_beta_edge_arrows_autocollapse',
            'catalogo_beta_final_title_color',
            'catalogo_beta_font_family',
            'catalogo_beta_font_size_price',
            'catalogo_beta_font_size_title',
            'catalogo_beta_font_weight_title',
            'catalogo_beta_header_bg',
            'catalogo_beta_initial_title_color',
            'catalogo_beta_installment_color',
            'catalogo_beta_intro_bounce',
            'catalogo_beta_intro_mode_desktop',
            'catalogo_beta_intro_mode_mobile',
            'catalogo_beta_intro_wiggle',
            'catalogo_beta_logo_collapsed_size',
            'catalogo_beta_price_color',
            'catalogo_beta_scale_aux_desktop',
            'catalogo_beta_scale_price_desktop',
            'catalogo_beta_scale_title_desktop',
            'catalogo_beta_scroll_arrow_autohide',
            'catalogo_beta_scroll_arrow_style',
            'catalogo_beta_show_edge_arrows',
            'catalogo_beta_show_scroll_arrow',
            'catalogo_beta_sneak_peek',
            'catalogo_beta_swipe_font_family',
            'catalogo_beta_swipe_font_weight',
            'catalogo_beta_text_color',
            'catalogo_beta_videacao_global_scroll_btn',
        ];

        $body_portada_fields = [
            'catalogo_beta_hero_anim_color_1',
            'catalogo_beta_hero_anim_color_2',
            'catalogo_beta_hero_anim_mouse_glow',
            'catalogo_beta_hero_anim_speed',
            'catalogo_beta_hero_animated_bg',
            'catalogo_beta_hero_bg_mode',
            'catalogo_beta_hero_img_desktop',
            'catalogo_beta_hero_img_mobile',
            'catalogo_beta_hero_overlay_darkness',
            'catalogo_beta_hero_subtitle',
            'catalogo_beta_hero_title',
            'catalogo_beta_home_badge_bg',
            'catalogo_beta_home_btn_bg',
            'catalogo_beta_home_btn_hover_bg',
            'catalogo_beta_home_btn_hover_text',
            'catalogo_beta_home_btn_text',
            'catalogo_beta_home_dots_color',
            'catalogo_beta_home_dots_display',
            'catalogo_beta_home_mode',
            'catalogo_beta_home_slides',
            'catalogo_beta_home_text_animation',
        ];

        $body_wc_catalogo_fields = [
            'catalogo_beta_auto_gallery',
            'catalogo_beta_auto_gallery_desktop',
            'catalogo_beta_auto_gallery_interval',
            'catalogo_beta_auto_gallery_mobile',
            'catalogo_beta_badge_inmediata_bg',
            'catalogo_beta_badge_inmediata_color',
            'catalogo_beta_badge_inmediata_enabled',
            'catalogo_beta_badge_inmediata_text',
            'catalogo_beta_columns_desktop',
            'catalogo_beta_columns_mobile',
            'catalogo_beta_compact_spacing',
            'catalogo_beta_design',
            'catalogo_beta_enable_horizontal_swipe',
            'catalogo_beta_enable_secondary_img',
            'catalogo_beta_enabled',
            'catalogo_beta_gallery_transition',
            'catalogo_beta_hide_disabled_sale',
            'catalogo_beta_hide_out_of_stock',
            'catalogo_beta_hover_effect',
            'catalogo_beta_image_bg',
            'catalogo_beta_image_fit',
            'catalogo_beta_image_ratio',
            'catalogo_beta_mode',
            'catalogo_beta_product_order',
            'catalogo_beta_products_per_page',
            'catalogo_beta_rows_desktop',
            'catalogo_beta_rows_mobile',
            'catalogo_beta_show_all_categories',
            'catalogo_beta_show_category_filter',
            'catalogo_beta_show_gallery_dots',
            'catalogo_beta_single_design',
            'catalogo_beta_text_align',
        ];

        $body_wc_pricing_fields = [
            'catalogo_beta_anim_duration',
            'catalogo_beta_edge_collapse_timeout',
            'catalogo_beta_installment_color',
            'catalogo_beta_price_color',
            'catalogo_beta_price_fold_direction',
            'catalogo_beta_price_merge_delay',
            'catalogo_beta_price_unmerge_timeout',
            'catalogo_beta_show_installments',
            'catalogo_beta_text_animation',
            'catalogo_beta_title_anim_duration',
            'catalogo_beta_title_overlay_anim',
            'catalogo_beta_title_overlay_color',
            'pricing_cash_label',
            'pricing_installment_prefix',
            'pricing_text_color',
            'pricing_total_prefix',
            'pricing_total_suffix',
        ];

        $footer_fields = array_merge($footer_fields, [
            'catalogo_beta_footer_style',
            'catalogo_beta_footer_instagram',
            'catalogo_beta_footer_facebook',
            'catalogo_beta_footer_tiktok',
            'catalogo_beta_footer_terms_url',
            'catalogo_beta_footer_privacy_url',
            'catalogo_beta_footer_repentance_url',
            'catalogo_beta_footer_custom_links',
        ]);

        if ($category === 'header_menus') {
            return $header_menus_fields;
        }
        if ($category === 'header_estilos') {
            return $header_estilos_fields;
        }
        if ($category === 'header') {
            return $header_fields;
        }
        if ($category === 'body_estilos') {
            return $body_estilos_fields;
        }
        if ($category === 'body_portada') {
            return $body_portada_fields;
        }
        if ($category === 'body_wc_catalogo') {
            return $body_wc_catalogo_fields;
        }
        if ($category === 'body_wc_pricing') {
            return $body_wc_pricing_fields;
        }
        if ($category === 'footer') {
            return $footer_fields;
        }
        if ($category === 'contenido') {
            return $contenido_fields;
        }

        return array_values(array_unique(array_merge($header_fields, $footer_fields, $contenido_fields)));
    }

    /**
     * Retorna la lista global de todos los checkboxes registrados (retrocompatibilidad).
     */
    public static function get_registered_checkboxes() {
        return self::get_registered_checkboxes_by_category('all');
    }

    /**
     * Sanitiza los campos del módulo de forma 100% defensiva.
     * Se llama desde KouxFlexible_WC_Integration::sanitize_options() pasando
     * el array completo $clean por referencia.
     */
    public static function sanitize_into(&$clean, $opts) {
        $post_spa  = (isset($_POST['prontera_spa_options']) && is_array($_POST['prontera_spa_options'])) ? wp_unslash($_POST['prontera_spa_options']) : [];
        $post_sync = (isset($_POST['koux_wc_sync_options']) && is_array($_POST['koux_wc_sync_options'])) ? wp_unslash($_POST['koux_wc_sync_options']) : [];
        $raw_post  = array_merge($post_sync, $post_spa);
        if (is_array($opts) && !empty($opts)) {
            $raw_post = array_merge($opts, $raw_post);
        }

        // GUARD: Si la petición NO proviene del formulario de catálogo beta y no contiene campos catalogo_beta_,
        // no tocar nada de la configuración existente en $clean.
        $is_catalogo_form = !empty($raw_post['_catalogo_form_submitted']);
        $has_any_cat_field = false;
        foreach (array_keys($raw_post) as $k) {
            if (strpos((string)$k, 'catalogo_beta_') === 0) {
                $has_any_cat_field = true;
                break;
            }
        }
        if (!$is_catalogo_form && !$has_any_cat_field) {
            return;
        }

        $existing_spa  = get_option('prontera_spa_options', []);
        $existing_sync = get_option('koux_wc_sync_options', []);
        $existing = array_merge(
            is_array($existing_sync) ? $existing_sync : [],
            is_array($existing_spa) ? $existing_spa : [],
            is_array($clean) ? $clean : []
        );

        if (isset($existing['catalogo_beta_store_name']) && $existing['catalogo_beta_store_name'] === 'Showroom Oficial KOUX') {
            $existing['catalogo_beta_store_name'] = 'Tienda Koux en Ciudad de Buenos Aires';
        }
        if (isset($existing['catalogo_beta_store_phone']) && strpos($existing['catalogo_beta_store_phone'], '4857-2351') !== false) {
            $existing['catalogo_beta_store_phone'] = '(+54) 9 11 2397 7082';
        }
        $defaults = self::default_options();

        $present_checkboxes = [];
        if (!empty($raw_post['_cb_checkbox_fields']) && is_string($raw_post['_cb_checkbox_fields'])) {
            $present_checkboxes = array_flip(array_map('trim', explode(',', $raw_post['_cb_checkbox_fields'])));
        }

        // Detección estricta de categoría/pestaña activa para blindar guardado aislado
        $active_category = !empty($raw_post['_cb_active_category']) ? sanitize_key($raw_post['_cb_active_category']) : null;
        $allowed_fields_for_cat = null;
        if ($active_category && in_array($active_category, ['header', 'header_menus', 'header_estilos', 'contenido', 'body_estilos', 'body_portada', 'body_wc_catalogo', 'body_wc_pricing', 'footer'], true)) {
            $allowed_fields_for_cat = array_flip(self::get_fields_by_category($active_category));
        }

        // Helper defensivo para leer valores escalares/arrays preservando existentes
        $get_val = function($key, $fallback = null) use ($raw_post, $existing, $defaults, $allowed_fields_for_cat) {
            // Si la petición proviene de una pestaña específica y la clave NO pertenece a ella,
            // jamás aceptar el valor del POST ni caer a defaults: preservar estrictamente $existing.
            if ($allowed_fields_for_cat !== null && !isset($allowed_fields_for_cat[$key])) {
                if (array_key_exists($key, $existing)) {
                    return $existing[$key];
                }
                if ($fallback !== null) {
                    return $fallback;
                }
                return $defaults[$key] ?? null;
            }

            if (array_key_exists($key, $raw_post)) {
                return $raw_post[$key];
            }
            if (array_key_exists($key, $existing)) {
                return $existing[$key];
            }
            if ($fallback !== null) {
                return $fallback;
            }
            return $defaults[$key] ?? null;
        };

        // Helper defensivo para booleanos (checkboxes):
        // Solo evalúa a false si el checkbox estaba efectivamente registrado en el formulario enviado y vino desmarcado.
        // Si no estaba en el formulario (otro tab o campo no renderizado), preserva el valor existente.
        $bool_val = function($key) use ($raw_post, $existing, $defaults, $present_checkboxes, $is_catalogo_form, $allowed_fields_for_cat) {
            // Si la clave no pertenece a la categoría activa, preservar estrictamente el valor previo existente
            if ($allowed_fields_for_cat !== null && !isset($allowed_fields_for_cat[$key])) {
                if (array_key_exists($key, $existing)) {
                    return !empty($existing[$key]);
                }
                return !empty($defaults[$key] ?? false);
            }

            if (array_key_exists($key, $raw_post)) {
                return !empty($raw_post[$key]);
            }
            if ($is_catalogo_form && !empty($present_checkboxes) && isset($present_checkboxes[$key])) {
                return false;
            }
            if (array_key_exists($key, $existing)) {
                return !empty($existing[$key]);
            }
            return !empty($defaults[$key] ?? false);
        };

        $clean['catalogo_beta_enabled']              = $bool_val('catalogo_beta_enabled');
        $design = $get_val('catalogo_beta_design', 'minimal');
        $clean['catalogo_beta_design']               = in_array($design, ['minimal', 'editorial', 'brutalist'], true) ? $design : 'minimal';
        $single_design = $get_val('catalogo_beta_single_design', 'drawer');
        $clean['catalogo_beta_single_design']        = in_array($single_design, ['drawer', 'immersive', 'editorial'], true) ? $single_design : 'drawer';
        $clean['catalogo_beta_columns_desktop']      = max(2, min(4, intval($get_val('catalogo_beta_columns_desktop', 3))));
        $clean['catalogo_beta_columns_mobile']       = max(1, min(2, intval($get_val('catalogo_beta_columns_mobile', 2))));
        $clean['catalogo_beta_rows_desktop']         = max(1, min(4, intval($get_val('catalogo_beta_rows_desktop', 1))));
        $clean['catalogo_beta_rows_mobile']          = max(1, min(4, intval($get_val('catalogo_beta_rows_mobile', 1))));
        $clean['catalogo_beta_products_per_page']    = max(4, min(96, intval($get_val('catalogo_beta_products_per_page', 24))));
        $clean['catalogo_beta_show_all_categories']  = $bool_val('catalogo_beta_show_all_categories');
        $clean['catalogo_beta_header_height_desktop']= max(40, min(300, intval($get_val('catalogo_beta_header_height_desktop', 140))));

        // Colores
        $clean['catalogo_beta_bg_color']             = sanitize_hex_color($get_val('catalogo_beta_bg_color', '#0a0a0a')) ?: '#0a0a0a';
        $clean['catalogo_beta_card_bg']              = sanitize_hex_color($get_val('catalogo_beta_card_bg', '#141414')) ?: '#141414';
        $clean['catalogo_beta_text_color']           = sanitize_hex_color($get_val('catalogo_beta_text_color', '#ffffff')) ?: '#ffffff';
        $clean['catalogo_beta_accent_color']         = sanitize_hex_color($get_val('catalogo_beta_accent_color', '#c9a84c')) ?: '#c9a84c';
        $clean['catalogo_beta_price_color']          = sanitize_hex_color($get_val('catalogo_beta_price_color', '#a8f0c6')) ?: '#a8f0c6';
        $clean['catalogo_beta_installment_color']    = sanitize_hex_color($get_val('catalogo_beta_installment_color', '#FFD700')) ?: '#FFD700';
        $clean['catalogo_beta_header_bg']            = sanitize_hex_color($get_val('catalogo_beta_header_bg', '#0a0a0a')) ?: '#0a0a0a';

        // Tipografía
        $allowed_fonts = ['Inter', 'Outfit', 'Space Grotesk', 'Roboto', 'DM Sans', 'Plus Jakarta Sans', 'Montserrat'];
        $font = $get_val('catalogo_beta_font_family', 'Inter');
        $clean['catalogo_beta_font_family']          = in_array($font, $allowed_fonts, true) ? $font : 'Inter';
        $allowed_weights = ['300', '400', '500', '600', '700', '800'];
        $weight = $get_val('catalogo_beta_font_weight_title', '600');
        $clean['catalogo_beta_font_weight_title']    = in_array($weight, $allowed_weights, true) ? $weight : '600';
        $clean['catalogo_beta_font_size_title']      = max(10, min(24, intval($get_val('catalogo_beta_font_size_title', 13))));
        $clean['catalogo_beta_font_size_price']      = max(12, min(32, intval($get_val('catalogo_beta_font_size_price', 17))));
        $clean['catalogo_beta_scale_title_desktop']  = max(0, min(200, intval($get_val('catalogo_beta_scale_title_desktop', 40))));
        $clean['catalogo_beta_scale_price_desktop']  = max(0, min(200, intval($get_val('catalogo_beta_scale_price_desktop', 40))));
        $clean['catalogo_beta_scale_aux_desktop']    = max(0, min(200, intval($get_val('catalogo_beta_scale_aux_desktop', 40))));
        $clean['catalogo_beta_desktop_font_scale']   = $clean['catalogo_beta_scale_title_desktop'];

        // Layout
        $clean['catalogo_beta_border_radius']        = max(0, min(32, intval($get_val('catalogo_beta_border_radius', 10))));
        $clean['catalogo_beta_show_category_filter'] = $bool_val('catalogo_beta_show_category_filter');
        $clean['catalogo_beta_show_installments']    = $bool_val('catalogo_beta_show_installments');
        $clean['catalogo_beta_logo_collapsed_size']  = max(14, min(120, intval($get_val('catalogo_beta_logo_collapsed_size', 36))));

        // Imágenes
        $ratios = ['1/1', '4/5', '3/4', '16/9', 'auto'];
        $clean['catalogo_beta_image_ratio']          = in_array($get_val('catalogo_beta_image_ratio', '4/5'), $ratios, true) ? $get_val('catalogo_beta_image_ratio', '4/5') : '4/5';
        $clean['catalogo_beta_image_fit']            = ($get_val('catalogo_beta_image_fit', 'cover')) === 'contain' ? 'contain' : 'cover';
        $clean['catalogo_beta_image_bg']             = sanitize_hex_color($get_val('catalogo_beta_image_bg', '#1a1a2e')) ?: '#1a1a2e';

        // Alineación y Espaciado
        $aligns = ['left', 'center', 'right'];
        $clean['catalogo_beta_text_align']           = in_array($get_val('catalogo_beta_text_align', 'left'), $aligns, true) ? $get_val('catalogo_beta_text_align', 'left') : 'left';
        $clean['catalogo_beta_compact_spacing']      = $bool_val('catalogo_beta_compact_spacing');

        // Indicador Scroll
        $clean['catalogo_beta_show_scroll_arrow']    = $bool_val('catalogo_beta_show_scroll_arrow');
        $arrow_styles = ['minimal', 'pill', 'chevron'];
        $clean['catalogo_beta_scroll_arrow_style']   = in_array($get_val('catalogo_beta_scroll_arrow_style', 'minimal'), $arrow_styles, true) ? $get_val('catalogo_beta_scroll_arrow_style', 'minimal') : 'minimal';
        $clean['catalogo_beta_scroll_arrow_autohide']= $bool_val('catalogo_beta_scroll_arrow_autohide');
        $clean['catalogo_beta_videacao_global_scroll_btn'] = $bool_val('catalogo_beta_videacao_global_scroll_btn');

        // Gestos y Affordance Horizontal
        $clean['catalogo_beta_enable_horizontal_swipe'] = $bool_val('catalogo_beta_enable_horizontal_swipe');
        $clean['catalogo_beta_show_edge_arrows']        = $bool_val('catalogo_beta_show_edge_arrows');
        $clean['catalogo_beta_edge_arrows_autocollapse']= $bool_val('catalogo_beta_edge_arrows_autocollapse');
        $clean['catalogo_beta_desktop_contained']       = $bool_val('catalogo_beta_desktop_contained');
        $clean['catalogo_beta_intro_wiggle']            = $bool_val('catalogo_beta_intro_wiggle');
        $swipe_font = $get_val('catalogo_beta_swipe_font_family', 'Montserrat');
        $clean['catalogo_beta_swipe_font_family']       = in_array($swipe_font, $allowed_fonts, true) ? $swipe_font : 'Montserrat';
        $allowed_swipe_weights = ['100', '200', '300', '400', '500', '600', '700', '800'];
        $swipe_weight = $get_val('catalogo_beta_swipe_font_weight', '400');
        $clean['catalogo_beta_swipe_font_weight']       = in_array($swipe_weight, $allowed_swipe_weights, true) ? $swipe_weight : '400';

        // Animaciones y Segunda Foto
        $anim_styles = ['none', 'slide_fade', 'blur_in', 'mask_reveal', 'title_overlay', 'price_unfold', 'elastic_pop', 'typewriter_glow', 'flip_3d', 'shine_sweep'];
        $clean['catalogo_beta_text_animation']       = in_array($get_val('catalogo_beta_text_animation', 'slide_fade'), $anim_styles, true) ? $get_val('catalogo_beta_text_animation', 'slide_fade') : 'slide_fade';
        $hover_styles = ['none', 'lift_shadow', 'scale_image', 'glow', 'border_beam'];
        $clean['catalogo_beta_hover_effect']         = in_array($get_val('catalogo_beta_hover_effect', 'none'), $hover_styles, true) ? $get_val('catalogo_beta_hover_effect', 'none') : 'none';
        $gal_styles = ['crossfade', 'slide', 'zoom', 'video_slide'];
        $clean['catalogo_beta_gallery_transition']   = in_array($get_val('catalogo_beta_gallery_transition', 'video_slide'), $gal_styles, true) ? $get_val('catalogo_beta_gallery_transition', 'video_slide') : 'video_slide';
        $clean['catalogo_beta_enable_secondary_img'] = $bool_val('catalogo_beta_enable_secondary_img');
        $clean['catalogo_beta_show_gallery_dots']    = $bool_val('catalogo_beta_show_gallery_dots');
        $clean['catalogo_beta_auto_gallery']         = $bool_val('catalogo_beta_auto_gallery');
        $clean['catalogo_beta_auto_gallery_desktop'] = $bool_val('catalogo_beta_auto_gallery_desktop');
        $clean['catalogo_beta_auto_gallery_mobile']  = $bool_val('catalogo_beta_auto_gallery_mobile');
        $clean['catalogo_beta_auto_gallery_interval']= max(2, min(15, intval($get_val('catalogo_beta_auto_gallery_interval', 5))));
        $clean['catalogo_beta_anim_duration']        = max(0.1, min(3.0, floatval($get_val('catalogo_beta_anim_duration', 0.45))));
        $clean['catalogo_beta_cat_transition_duration'] = max(0.1, min(3.0, floatval($get_val('catalogo_beta_cat_transition_duration', 0.35))));
        $clean['catalogo_beta_price_merge_delay']    = max(0, min(5000, intval($get_val('catalogo_beta_price_merge_delay', 600))));
        $clean['catalogo_beta_price_unmerge_timeout']= max(1000, min(120000, intval($get_val('catalogo_beta_price_unmerge_timeout', 20000))));
        $fold_dirs = ['unmerged_to_merged', 'merged_to_unmerged'];
        $clean['catalogo_beta_price_fold_direction'] = in_array($get_val('catalogo_beta_price_fold_direction', 'unmerged_to_merged'), $fold_dirs, true) ? $get_val('catalogo_beta_price_fold_direction', 'unmerged_to_merged') : 'unmerged_to_merged';

        // Configuración de efectos de título
        $clean['catalogo_beta_edge_collapse_timeout'] = max(500, min(30000, intval($get_val('catalogo_beta_edge_collapse_timeout', 2500))));
        $clean['catalogo_beta_title_overlay_anim']    = $bool_val('catalogo_beta_title_overlay_anim');
        $clean['catalogo_beta_title_anim_duration']   = max(0.1, min(10.0, floatval($get_val('catalogo_beta_title_anim_duration', 1.2))));
        $clean['catalogo_beta_title_overlay_color']   = sanitize_hex_color($get_val('catalogo_beta_title_overlay_color', '#FFD700')) ?: '#FFD700';
        $clean['catalogo_beta_initial_title_color']   = sanitize_hex_color($get_val('catalogo_beta_initial_title_color', '#FFD700')) ?: '#FFD700';
        $clean['catalogo_beta_final_title_color']     = sanitize_hex_color($get_val('catalogo_beta_final_title_color', '#FFFFFF')) ?: '#FFFFFF';

        // ─── Logos & Marca (Desktop & Móvil / Desplegado & Plegado) ──────
        $logo_types_all = ['image_only', 'text_only', 'image_text', 'brand_tagline'];
        $logo_types_col = ['image_only', 'text_only', 'image_text'];
        
        $clean['catalogo_beta_logo_desktop_type']             = in_array($get_val('catalogo_beta_logo_desktop_type', 'image_only'), $logo_types_all, true) ? $get_val('catalogo_beta_logo_desktop_type', 'image_only') : 'image_only';
        $clean['catalogo_beta_logo_desktop_img_url']          = esc_url_raw($get_val('catalogo_beta_logo_desktop_img_url', ''));
        $clean['catalogo_beta_logo_desktop_text']             = sanitize_text_field($get_val('catalogo_beta_logo_desktop_text', ''));
        $clean['catalogo_beta_logo_desktop_tagline']          = sanitize_text_field($get_val('catalogo_beta_logo_desktop_tagline', 'ARGENTINA'));
        $clean['catalogo_beta_logo_desktop_size']             = max(14, min(150, intval($get_val('catalogo_beta_logo_desktop_size', 44))));
        $clean['catalogo_beta_logo_desktop_merge']            = $bool_val('catalogo_beta_logo_desktop_merge');
        $clean['catalogo_beta_logo_desktop_collapsed_type']   = in_array($get_val('catalogo_beta_logo_desktop_collapsed_type', 'image_only'), $logo_types_col, true) ? $get_val('catalogo_beta_logo_desktop_collapsed_type', 'image_only') : 'image_only';
        $clean['catalogo_beta_logo_desktop_collapsed_img_url']= esc_url_raw($get_val('catalogo_beta_logo_desktop_collapsed_img_url', ''));
        $clean['catalogo_beta_logo_desktop_collapsed_text']   = sanitize_text_field($get_val('catalogo_beta_logo_desktop_collapsed_text', ''));
        $clean['catalogo_beta_logo_desktop_collapsed_size']   = max(14, min(100, intval($get_val('catalogo_beta_logo_desktop_collapsed_size', 36))));

        $clean['catalogo_beta_logo_mobile_type']              = in_array($get_val('catalogo_beta_logo_mobile_type', 'image_only'), $logo_types_all, true) ? $get_val('catalogo_beta_logo_mobile_type', 'image_only') : 'image_only';
        $clean['catalogo_beta_logo_mobile_img_url']           = esc_url_raw($get_val('catalogo_beta_logo_mobile_img_url', ''));
        $clean['catalogo_beta_logo_mobile_text']              = sanitize_text_field($get_val('catalogo_beta_logo_mobile_text', ''));
        $clean['catalogo_beta_logo_mobile_tagline']           = sanitize_text_field($get_val('catalogo_beta_logo_mobile_tagline', 'ARGENTINA'));
        $clean['catalogo_beta_logo_mobile_size']              = max(14, min(120, intval($get_val('catalogo_beta_logo_mobile_size', 36))));
        $clean['catalogo_beta_logo_mobile_merge']             = $bool_val('catalogo_beta_logo_mobile_merge');
        $clean['catalogo_beta_logo_mobile_collapsed_type']    = in_array($get_val('catalogo_beta_logo_mobile_collapsed_type', 'image_only'), $logo_types_col, true) ? $get_val('catalogo_beta_logo_mobile_collapsed_type', 'image_only') : 'image_only';
        $clean['catalogo_beta_logo_mobile_collapsed_img_url'] = esc_url_raw($get_val('catalogo_beta_logo_mobile_collapsed_img_url', ''));
        $clean['catalogo_beta_logo_mobile_collapsed_text']    = sanitize_text_field($get_val('catalogo_beta_logo_mobile_collapsed_text', ''));
        $clean['catalogo_beta_logo_mobile_collapsed_size']    = max(14, min(100, intval($get_val('catalogo_beta_logo_mobile_collapsed_size', 30))));

        // Legacy fallbacks y opciones avanzadas de interacción y efectos de logo
        $clean['catalogo_beta_logo_merge']                    = $bool_val('catalogo_beta_logo_merge');
        $clean['catalogo_beta_logo_icon_url']                 = esc_url_raw($get_val('catalogo_beta_logo_icon_url', ''));
        $clean['catalogo_beta_logo_img_url']                  = esc_url_raw($get_val('catalogo_beta_logo_img_url', ''));
        $interact_modes = ['scroll_auto', 'click_toggle', 'none'];
        $clean['catalogo_beta_logo_interaction_mode']         = in_array($get_val('catalogo_beta_logo_interaction_mode', 'scroll_auto'), $interact_modes, true) ? $get_val('catalogo_beta_logo_interaction_mode', 'scroll_auto') : 'scroll_auto';
        $fold_effects = ['fade_shrink', 'fade', 'slide_left', 'none'];
        $clean['catalogo_beta_logo_fold_effect']              = in_array($get_val('catalogo_beta_logo_fold_effect', 'fade_shrink'), $fold_effects, true) ? $get_val('catalogo_beta_logo_fold_effect', 'fade_shrink') : 'fade_shrink';
        $tagline_aligns = ['left', 'center', 'right'];
        $clean['catalogo_beta_logo_tagline_align']            = in_array($get_val('catalogo_beta_logo_tagline_align', 'left'), $tagline_aligns, true) ? $get_val('catalogo_beta_logo_tagline_align', 'left') : 'left';
        $clean['catalogo_beta_logo_tagline_color']            = sanitize_hex_color($get_val('catalogo_beta_logo_tagline_color', '')) ?: '';
        $clean['catalogo_beta_logo_mobile_autocollapse']      = $bool_val('catalogo_beta_logo_mobile_autocollapse');
        $clean['catalogo_beta_logo_mobile_collapse_delay']     = max(500, min(15000, intval($get_val('catalogo_beta_logo_mobile_collapse_delay', 3000))));
        $clean['catalogo_beta_logo_mobile_permanent_collapse'] = $bool_val('catalogo_beta_logo_mobile_permanent_collapse');
        $clean['catalogo_beta_logo_glow_enabled']             = $bool_val('catalogo_beta_logo_glow_enabled');
        $clean['catalogo_beta_logo_glow_hover']               = $bool_val('catalogo_beta_logo_glow_hover');
        $clean['catalogo_beta_logo_glow_active']              = $bool_val('catalogo_beta_logo_glow_active');
        $clean['catalogo_beta_logo_glow_color']               = sanitize_text_field($get_val('catalogo_beta_logo_glow_color', '#c9a84c'));
        $clean['catalogo_beta_logo_glow_intensity']           = in_array($get_val('catalogo_beta_logo_glow_intensity', 'medium'), ['subtle', 'medium', 'intense'], true) ? $get_val('catalogo_beta_logo_glow_intensity', 'medium') : 'medium';

        // Auto-transparencia de controles
        $clean['catalogo_beta_controls_autofade']             = $bool_val('catalogo_beta_controls_autofade');
        $clean['catalogo_beta_controls_autofade_delay']       = max(500, min(30000, intval($get_val('catalogo_beta_controls_autofade_delay', 2500))));
        $clean['catalogo_beta_controls_autofade_opacity']     = max(0, min(100, intval($get_val('catalogo_beta_controls_autofade_opacity', 20))));

        // Tamaños de Flechas
        $clean['catalogo_beta_arrow_vertical_size_mobile']    = max(8, min(48, intval($get_val('catalogo_beta_arrow_vertical_size_mobile', 14))));
        $clean['catalogo_beta_arrow_vertical_size_desktop']   = max(8, min(64, intval($get_val('catalogo_beta_arrow_vertical_size_desktop', 18))));
        $clean['catalogo_beta_arrow_horizontal_size_mobile']  = max(8, min(48, intval($get_val('catalogo_beta_arrow_horizontal_size_mobile', 14))));
        $clean['catalogo_beta_arrow_horizontal_size_desktop'] = max(8, min(64, intval($get_val('catalogo_beta_arrow_horizontal_size_desktop', 20))));

        // Sneak Peek & Intro Animation
        $peeks = ['none', 'subtle', 'medium', 'large'];
        $clean['catalogo_beta_sneak_peek']           = in_array($get_val('catalogo_beta_sneak_peek', 'subtle'), $peeks, true) ? $get_val('catalogo_beta_sneak_peek', 'subtle') : 'subtle';
        $clean['catalogo_beta_intro_bounce']         = $bool_val('catalogo_beta_intro_bounce');

        $intro_modes = ['none', 'bounce', 'slide_down'];
        $clean['catalogo_beta_intro_mode_desktop']  = in_array($get_val('catalogo_beta_intro_mode_desktop', 'slide_down'), $intro_modes, true) ? $get_val('catalogo_beta_intro_mode_desktop', 'slide_down') : 'slide_down';
        $clean['catalogo_beta_intro_mode_mobile']   = in_array($get_val('catalogo_beta_intro_mode_mobile', 'slide_down'), $intro_modes, true) ? $get_val('catalogo_beta_intro_mode_mobile', 'slide_down') : 'slide_down';

        // Configuración Granular del Header (Desktop & Mobile)
        $clean['catalogo_beta_header_height_desktop']  = max(40, min(300, intval($get_val('catalogo_beta_header_height_desktop', 140))));
        $clean['catalogo_beta_header_height_mobile']   = max(30, min(150, intval($get_val('catalogo_beta_header_height_mobile', 52))));
        $clean['catalogo_beta_header_padding_x_dt']    = max(0, min(120, intval($get_val('catalogo_beta_header_padding_x_dt', 32))));
        $clean['catalogo_beta_header_padding_x_mb']    = max(0, min(60, intval($get_val('catalogo_beta_header_padding_x_mb', 12))));
        $clean['catalogo_beta_header_gap_dt']          = max(0, min(80, intval($get_val('catalogo_beta_header_gap_dt', 20))));
        $clean['catalogo_beta_header_gap_mb']          = max(0, min(40, intval($get_val('catalogo_beta_header_gap_mb', 8))));
        $clean['catalogo_beta_header_bg_static']       = sanitize_text_field($get_val('catalogo_beta_header_bg_static', 'linear-gradient(180deg, rgba(10, 10, 10, 0.85) 0%, rgba(10, 10, 10, 0.35) 70%, rgba(10, 10, 10, 0) 100%)'));
        $clean['catalogo_beta_header_bg_scrolled']     = sanitize_text_field($get_val('catalogo_beta_header_bg_scrolled', 'rgba(10, 10, 10, 0.88)'));
        $clean['catalogo_beta_header_blur_static']     = max(0, min(50, intval($get_val('catalogo_beta_header_blur_static', 16))));
        $clean['catalogo_beta_header_blur_scrolled']   = max(0, min(50, intval($get_val('catalogo_beta_header_blur_scrolled', 20))));
        $clean['catalogo_beta_header_border_bottom']   = $bool_val('catalogo_beta_header_border_bottom');
        $clean['catalogo_beta_header_border_color']    = sanitize_text_field($get_val('catalogo_beta_header_border_color', 'rgba(255, 255, 255, 0.08)'));
        $clean['catalogo_beta_header_element_scaling'] = $bool_val('catalogo_beta_header_element_scaling');
        $clean['catalogo_beta_header_logo_size_dt']    = max(10, min(80, intval($get_val('catalogo_beta_header_logo_size_dt', 16))));
        $clean['catalogo_beta_header_pills_size_dt']   = max(8, min(30, intval($get_val('catalogo_beta_header_pills_size_dt', 12))));
        $clean['catalogo_beta_header_cart_icon_size_dt'] = max(12, min(60, intval($get_val('catalogo_beta_header_cart_icon_size_dt', 20))));

        $btn_styles_dt = ['minimal', 'modern_uppercase', 'pill_solid', 'outline_accent', 'glass_morphism'];
        $clean['catalogo_beta_header_button_style_dt'] = in_array($get_val('catalogo_beta_header_button_style_dt', 'minimal'), $btn_styles_dt, true) ? $get_val('catalogo_beta_header_button_style_dt', 'minimal') : 'minimal';
        $btn_styles_mb = ['inherit', 'text_glow', 'minimal', 'modern_uppercase', 'pill_solid', 'outline_accent', 'glass_morphism'];
        $clean['catalogo_beta_header_button_style_mb'] = in_array($get_val('catalogo_beta_header_button_style_mb', 'inherit'), $btn_styles_mb, true) ? $get_val('catalogo_beta_header_button_style_mb', 'inherit') : 'inherit';
        $pill_shapes = ['pill', 'rectangular', 'sharp'];
        $clean['catalogo_beta_header_pills_shape'] = in_array($get_val('catalogo_beta_header_pills_shape', 'pill'), $pill_shapes, true) ? $get_val('catalogo_beta_header_pills_shape', 'pill') : 'pill';
        $clean['catalogo_beta_header_pills_glow_inner'] = $bool_val('catalogo_beta_header_pills_glow_inner');
        $aligns_dt = ['left', 'center', 'right'];
        $clean['catalogo_beta_header_align_dt'] = in_array($get_val('catalogo_beta_header_align_dt', 'left'), $aligns_dt, true) ? $get_val('catalogo_beta_header_align_dt', 'left') : 'left';
        $clean['catalogo_beta_pills_autocollapse_desktop'] = $bool_val('catalogo_beta_pills_autocollapse_desktop');
        $clean['catalogo_beta_pills_autocollapse_mobile']  = $bool_val('catalogo_beta_pills_autocollapse_mobile');

        $layouts = ['left_logo', 'center_logo_split', 'center_logo_below', 'right_logo', 'double_header'];
        $clean['catalogo_beta_header_layout']         = in_array($get_val('catalogo_beta_header_layout', 'left_logo'), $layouts, true) ? $get_val('catalogo_beta_header_layout', 'left_logo') : 'left_logo';
        $clean['catalogo_beta_header_topbar_enabled'] = $bool_val('catalogo_beta_header_topbar_enabled');
        $clean['catalogo_beta_header_topbar_text']    = sanitize_text_field($get_val('catalogo_beta_header_topbar_text', 'Envíos a todo el país | 6 Cuotas Sin Interés'));
        $clean['catalogo_beta_header_hover_image']    = esc_url_raw($get_val('catalogo_beta_header_hover_image', ''));
        $menu_effects = ['none', 'scale', 'gravitational'];
        $clean['catalogo_beta_menu_hover_effect']     = in_array($get_val('catalogo_beta_menu_hover_effect', 'none'), $menu_effects, true) ? $get_val('catalogo_beta_menu_hover_effect', 'none') : 'none';

        // Sanitización Tipografía y Estilos de Botones del Header
        $header_fonts = ['inherit', 'Inter', 'Outfit', 'Space Grotesk', 'Roboto', 'DM Sans', 'Plus Jakarta Sans', 'Montserrat', 'Cinzel', 'Syne', 'Unbounded', 'Playfair Display', 'Bebas Neue', 'Manrope'];
        $clean['catalogo_beta_header_font_family']    = in_array($get_val('catalogo_beta_header_font_family', 'inherit'), $header_fonts, true) ? $get_val('catalogo_beta_header_font_family', 'inherit') : 'inherit';
        $header_weights = ['300', '400', '500', '600', '700', '800', '900'];
        $clean['catalogo_beta_header_font_weight']    = in_array($get_val('catalogo_beta_header_font_weight', '600'), $header_weights, true) ? $get_val('catalogo_beta_header_font_weight', '600') : '600';
        $header_transforms = ['uppercase', 'none', 'lowercase', 'capitalize'];
        $clean['catalogo_beta_header_text_transform'] = in_array($get_val('catalogo_beta_header_text_transform', 'uppercase'), $header_transforms, true) ? $get_val('catalogo_beta_header_text_transform', 'uppercase') : 'uppercase';
        $header_spacings = ['0px', '0.05em', '0.1em', '0.15em', '0.2em', '0.3em', '1px', '2px', '3px'];
        $clean['catalogo_beta_header_letter_spacing']  = in_array($get_val('catalogo_beta_header_letter_spacing', '0.05em'), $header_spacings, true) ? $get_val('catalogo_beta_header_letter_spacing', '0.05em') : '0.05em';
        $clean['catalogo_beta_header_btn_hover_color']  = sanitize_text_field($get_val('catalogo_beta_header_btn_hover_color', ''));
        $clean['catalogo_beta_header_btn_hover_bg']     = sanitize_text_field($get_val('catalogo_beta_header_btn_hover_bg', ''));
        $clean['catalogo_beta_header_btn_active_color'] = sanitize_text_field($get_val('catalogo_beta_header_btn_active_color', ''));
        $clean['catalogo_beta_header_btn_active_bg']    = sanitize_text_field($get_val('catalogo_beta_header_btn_active_bg', ''));
        $clean['catalogo_beta_header_btn_underline']    = $bool_val('catalogo_beta_header_btn_underline');

        // Sanitización Tipografía y Estilos de Botones del Header (Solo si active_category es header o all)
        if ($active_category === null || $active_category === 'all' || $active_category === 'header') {
            $allowed_hover_eff = ['glow', 'zoom', 'lift', 'underline', 'spacing', 'brightness', 'pulse'];
            if (array_key_exists('catalogo_beta_header_btn_hover_effects', $raw_post) && is_array($raw_post['catalogo_beta_header_btn_hover_effects'])) {
                $clean['catalogo_beta_header_btn_hover_effects'] = array_values(array_intersect($raw_post['catalogo_beta_header_btn_hover_effects'], $allowed_hover_eff));
            } else if (!array_key_exists('catalogo_beta_header_btn_hover_effects', $raw_post)) {
                $clean['catalogo_beta_header_btn_hover_effects'] = $existing['catalogo_beta_header_btn_hover_effects'] ?? [];
            } else {
                $clean['catalogo_beta_header_btn_hover_effects'] = [];
            }

            $allowed_active_eff = ['glow', 'zoom', 'underline', 'highlight', 'border_glow', 'indicator_dot'];
            if (array_key_exists('catalogo_beta_header_btn_active_effects', $raw_post) && is_array($raw_post['catalogo_beta_header_btn_active_effects'])) {
                $clean['catalogo_beta_header_btn_active_effects'] = array_values(array_intersect($raw_post['catalogo_beta_header_btn_active_effects'], $allowed_active_eff));
            } else if (!array_key_exists('catalogo_beta_header_btn_active_effects', $raw_post)) {
                $clean['catalogo_beta_header_btn_active_effects'] = $existing['catalogo_beta_header_btn_active_effects'] ?? [];
            } else {
                $clean['catalogo_beta_header_btn_active_effects'] = [];
            }
            if (!empty($clean['catalogo_beta_header_btn_underline']) && !in_array('underline', $clean['catalogo_beta_header_btn_active_effects'], true)) {
                $clean['catalogo_beta_header_btn_active_effects'][] = 'underline';
            }
        } else {
            $clean['catalogo_beta_header_btn_hover_effects']  = $existing['catalogo_beta_header_btn_hover_effects'] ?? [];
            $clean['catalogo_beta_header_btn_active_effects'] = $existing['catalogo_beta_header_btn_active_effects'] ?? [];
        }
        $clean['catalogo_beta_show_category_hud'] = $bool_val('catalogo_beta_show_category_hud');

        $clean['catalogo_beta_cart_button_enabled']      = $bool_val('catalogo_beta_cart_button_enabled');
        $cart_actions = ['cart', 'page', 'link'];
        $clean['catalogo_beta_cart_button_action']       = in_array($get_val('catalogo_beta_cart_button_action', 'cart'), $cart_actions, true) ? $get_val('catalogo_beta_cart_button_action', 'cart') : 'cart';
        $cart_displays = ['icon_only', 'text_only', 'icon_text'];
        $clean['catalogo_beta_cart_button_display_mode'] = in_array($get_val('catalogo_beta_cart_button_display_mode', 'icon_only'), $cart_displays, true) ? $get_val('catalogo_beta_cart_button_display_mode', 'icon_only') : 'icon_only';
        $clean['catalogo_beta_cart_button_label']        = sanitize_text_field($get_val('catalogo_beta_cart_button_label', 'Carrito'));
        $clean['catalogo_beta_cart_button_url']          = esc_url_raw($get_val('catalogo_beta_cart_button_url', ''));

        // Modo de Activación (Solo actualizar si viene en la petición)
        if (array_key_exists('catalogo_beta_mode', $raw_post)) {
            $mode = $raw_post['catalogo_beta_mode'];
            $clean['catalogo_beta_mode'] = in_array($mode, ['test', 'production'], true) ? $mode : 'test';
        }

        // Footer del Catálogo
        $clean['catalogo_beta_footer_enabled']       = $bool_val('catalogo_beta_footer_enabled');
        $clean['catalogo_beta_footer_copyright']     = sanitize_text_field($get_val('catalogo_beta_footer_copyright', '© ' . date('Y') . ' KOUX. Todos los derechos reservados.'));
        $clean['catalogo_beta_footer_show_payments'] = $bool_val('catalogo_beta_footer_show_payments');
        $clean['catalogo_beta_footer_show_shipping'] = $bool_val('catalogo_beta_footer_show_shipping');

        // Editor de Categorías del Header (Aislar estrictamente: solo actualizar si vino en POST y es válido)
        if (isset($raw_post['catalogo_beta_category_config']) && is_array($raw_post['catalogo_beta_category_config'])) {
            $cat_config = $clean['catalogo_beta_category_config'] ?? ($existing['catalogo_beta_category_config'] ?? []);
            if (!is_array($cat_config)) $cat_config = [];
            foreach ($raw_post['catalogo_beta_category_config'] as $slug => $c_data) {
                $slug_clean = sanitize_key($slug);
                $prev_entry = (isset($cat_config[$slug_clean]) && is_array($cat_config[$slug_clean])) ? $cat_config[$slug_clean] : [];
                $vis_raw = sanitize_key($c_data['visibility'] ?? ($prev_entry['visibility'] ?? 'both'));
                $vis_clean = in_array($vis_raw, ['both', 'desktop', 'mobile'], true) ? $vis_raw : 'both';
                $cat_config[$slug_clean] = array_merge($prev_entry, [
                    'enabled'    => !empty($c_data['enabled']),
                    'label'      => sanitize_text_field($c_data['label'] ?? ($prev_entry['label'] ?? '')),
                    'order'      => isset($c_data['order']) ? intval($c_data['order']) : intval($prev_entry['order'] ?? 0),
                    'visibility' => $vis_clean,
                ]);
            }
            if (isset($cat_config['cart'])) {
                $clean['catalogo_beta_cart_button_enabled'] = !empty($cat_config['cart']['enabled']);
                if (!empty($cat_config['cart']['label'])) {
                    $clean['catalogo_beta_cart_button_label'] = $cat_config['cart']['label'];
                }
            }
            $clean['catalogo_beta_category_config'] = $cat_config;
        } else {
            $clean['catalogo_beta_category_config'] = $existing['catalogo_beta_category_config'] ?? [];
        }

        // Inicio SPA Nativa & Slides & Portada
        $clean['catalogo_beta_home_mode']             = ($get_val('catalogo_beta_home_mode', 'native')) === 'offcanvas' ? 'offcanvas' : 'native';
        $clean['catalogo_beta_initial_tab']           = sanitize_key($get_val('catalogo_beta_initial_tab', ''));
        $dots_disp = strtolower($get_val('catalogo_beta_home_dots_display', 'all'));
        $clean['catalogo_beta_home_dots_display']     = in_array($dots_disp, ['all', 'desktop', 'mobile', 'none'], true) ? $dots_disp : 'all';
        $clean['catalogo_beta_home_btn_bg']           = sanitize_hex_color($get_val('catalogo_beta_home_btn_bg', '#ffffff')) ?: '#ffffff';
        $clean['catalogo_beta_home_btn_text']         = sanitize_hex_color($get_val('catalogo_beta_home_btn_text', '#000000')) ?: '#000000';
        $clean['catalogo_beta_home_btn_hover_bg']     = sanitize_hex_color($get_val('catalogo_beta_home_btn_hover_bg', '#c9a84c')) ?: '#c9a84c';
        $clean['catalogo_beta_home_btn_hover_text']   = sanitize_hex_color($get_val('catalogo_beta_home_btn_hover_text', '#000000')) ?: '#000000';
        $clean['catalogo_beta_home_dots_color']       = sanitize_hex_color($get_val('catalogo_beta_home_dots_color', '#ffffff')) ?: '#ffffff';
        $clean['catalogo_beta_home_badge_bg']         = sanitize_hex_color($get_val('catalogo_beta_home_badge_bg', '#00d4aa')) ?: '#00d4aa';

        // Portada / Hero Parallax Background Settings
        $valid_bg_modes = ['image', 'animated', 'hybrid'];
        $valid_engines  = [
            'saas_mesh_glow', 
            'cyber_grid_horizon', 
            'neural_constellation', 
            'aurora_wave_glow', 
            'quantum_matrix_stream', 
            'tech_circuit_flow', 
            'particle_warp_field', 
            'geometric_isometric_glass'
        ];
        $valid_speeds   = ['slow', 'normal', 'fast'];

        $clean['catalogo_beta_hero_bg_mode']          = in_array($get_val('catalogo_beta_hero_bg_mode', 'image'), $valid_bg_modes, true) ? $get_val('catalogo_beta_hero_bg_mode', 'image') : 'image';
        $clean['catalogo_beta_hero_animated_bg']      = in_array($get_val('catalogo_beta_hero_animated_bg', 'saas_mesh_glow'), $valid_engines, true) ? $get_val('catalogo_beta_hero_animated_bg', 'saas_mesh_glow') : 'saas_mesh_glow';
        $clean['catalogo_beta_hero_anim_color_1']     = sanitize_hex_color($get_val('catalogo_beta_hero_anim_color_1', '#00d4aa')) ?: '#00d4aa';
        $clean['catalogo_beta_hero_anim_color_2']     = sanitize_hex_color($get_val('catalogo_beta_hero_anim_color_2', '#3b82f6')) ?: '#3b82f6';
        $clean['catalogo_beta_hero_anim_speed']       = in_array($get_val('catalogo_beta_hero_anim_speed', 'normal'), $valid_speeds, true) ? $get_val('catalogo_beta_hero_anim_speed', 'normal') : 'normal';
        $clean['catalogo_beta_hero_anim_mouse_glow']  = $bool_val('catalogo_beta_hero_anim_mouse_glow');
        $clean['catalogo_beta_hero_overlay_darkness'] = max(0, min(100, intval($get_val('catalogo_beta_hero_overlay_darkness', 50))));
        $clean['catalogo_beta_hero_img_desktop']      = esc_url_raw($get_val('catalogo_beta_hero_img_desktop', ''));
        $clean['catalogo_beta_hero_img_mobile']       = esc_url_raw($get_val('catalogo_beta_hero_img_mobile', ''));
        $clean['catalogo_beta_hero_title']            = sanitize_text_field($get_val('catalogo_beta_hero_title', 'KOUX'));
        $clean['catalogo_beta_hero_subtitle']         = sanitize_text_field($get_val('catalogo_beta_hero_subtitle', 'Nueva Temporada'));

        // Slides de Portada (Aislar estrictamente: solo actualizar si la pestaña es contenido o all)
        if (($active_category === null || $active_category === 'all' || $active_category === 'contenido') && isset($raw_post['catalogo_beta_home_slides']) && is_array($raw_post['catalogo_beta_home_slides'])) {
            $slides = [];
            foreach ($raw_post['catalogo_beta_home_slides'] as $index => $slide) {
                if (!is_array($slide)) continue;
                $clean_bg_mode   = in_array($slide['bg_mode'] ?? 'image', $valid_bg_modes, true) ? $slide['bg_mode'] : 'image';
                $clean_anim_bg   = in_array($slide['animated_bg'] ?? 'saas_mesh_glow', $valid_engines, true) ? $slide['animated_bg'] : 'saas_mesh_glow';
                $clean_col_1     = sanitize_hex_color($slide['anim_color_1'] ?? '') ?: '';
                $clean_col_2     = sanitize_hex_color($slide['anim_color_2'] ?? '') ?: '';
                $clean_speed     = in_array($slide['anim_speed'] ?? 'normal', $valid_speeds, true) ? $slide['anim_speed'] : 'normal';
                $clean_mouse_gw  = !empty($slide['anim_mouse_glow']);

                $slides[] = [
                    'id'                => intval($slide['id'] ?? ($index + 1)),
                    'active'            => !empty($slide['active']),
                    'bg_mode'           => $clean_bg_mode,
                    'animated_bg'       => $clean_anim_bg,
                    'anim_color_1'      => $clean_col_1,
                    'anim_color_2'      => $clean_col_2,
                    'anim_speed'        => $clean_speed,
                    'anim_mouse_glow'   => $clean_mouse_gw,
                    'image_desktop'     => esc_url_raw($slide['image_desktop'] ?? ''),
                    'image_mobile'      => esc_url_raw($slide['image_mobile'] ?? ''),
                    'badge'             => sanitize_text_field($slide['badge'] ?? ''),
                    'badge_style'       => in_array($slide['badge_style'] ?? 'pill', ['pill', 'square', 'sharp', 'glowing', 'minimal', 'tag'], true) ? $slide['badge_style'] : 'pill',
                    'badge_color'       => sanitize_hex_color($slide['badge_color'] ?? '') ?: '',
                    'badge_text_color'  => sanitize_hex_color($slide['badge_text_color'] ?? '') ?: '',
                    'title'             => sanitize_text_field($slide['title'] ?? ''),
                    'title_color'       => sanitize_hex_color($slide['title_color'] ?? '') ?: '',
                    'description'       => sanitize_textarea_field($slide['description'] ?? ''),
                    'button_text'       => sanitize_text_field($slide['button_text'] ?? ''),
                    'button_style'      => in_array($slide['button_style'] ?? 'pill', ['pill', 'square', 'glass', 'outline', 'accent'], true) ? $slide['button_style'] : 'pill',
                    'button_category'   => sanitize_title($slide['button_category'] ?? 'all'),
                    'button_bg_color'   => sanitize_hex_color($slide['button_bg_color'] ?? '') ?: '',
                    'button_text_color' => sanitize_hex_color($slide['button_text_color'] ?? '') ?: '',
                    'button_hover_bg'   => sanitize_hex_color($slide['button_hover_bg'] ?? '') ?: '',
                    'button_hover_text' => sanitize_hex_color($slide['button_hover_text'] ?? '') ?: '',
                    'text_align'        => in_array($slide['text_align'] ?? 'left', ['left', 'center', 'right'], true) ? $slide['text_align'] : 'left',
                    'overlay_darkness'  => max(0, min(100, intval($slide['overlay_darkness'] ?? 50))),
                ];
            }
            $clean['catalogo_beta_home_slides'] = $slides;
        } else {
            // NUNCA sobreescribir con valores demo vacíos si el array no vino en el submit o si estamos en otra pestaña. Preservar existentes.
            $clean['catalogo_beta_home_slides'] = $existing['catalogo_beta_home_slides'] ?? ($defaults['catalogo_beta_home_slides'] ?? []);
        }

        // Contacto, WhatsApp & Ubicación (Bottom Sheet Drawer)
        $clean['catalogo_beta_contact_drawer_enabled']  = $bool_val('catalogo_beta_contact_drawer_enabled');
        $clean['catalogo_beta_store_name']             = sanitize_text_field($get_val('catalogo_beta_store_name', 'Tienda Koux en Ciudad de Buenos Aires'));
        if ($clean['catalogo_beta_store_name'] === 'Showroom Oficial KOUX') {
            $clean['catalogo_beta_store_name'] = 'Tienda Koux en Ciudad de Buenos Aires';
        }
        $clean['catalogo_beta_store_address']          = sanitize_text_field($get_val('catalogo_beta_store_address', 'Malabia 15, Villa Crespo, C.A.B.A., C1414DLA'));
        $clean['catalogo_beta_store_hours']            = sanitize_text_field($get_val('catalogo_beta_store_hours', 'Lun a Vie: 10:00 a 19:00 hs | Sáb: 10:00 a 14:00 hs'));
        $clean['catalogo_beta_store_phone']            = sanitize_text_field($get_val('catalogo_beta_store_phone', '(+54) 9 11 2397 7082'));
        if (strpos($clean['catalogo_beta_store_phone'], '4857-2351') !== false) {
            $clean['catalogo_beta_store_phone'] = '(+54) 9 11 2397 7082';
        }
        $clean['catalogo_beta_store_email']            = sanitize_email($get_val('catalogo_beta_store_email', 'cueros@koux.com.ar'));
        $clean['catalogo_beta_store_photo']            = esc_url_raw($get_val('catalogo_beta_store_photo', ''));
        $clean['catalogo_beta_store_maps_query']       = sanitize_text_field($get_val('catalogo_beta_store_maps_query', 'Malabia 15, Villa Crespo, Buenos Aires'));
        $clean['catalogo_beta_whatsapp_phone']         = preg_replace('/[^0-9]/', '', $get_val('catalogo_beta_whatsapp_phone', '5491123977082'));
        $clean['catalogo_beta_whatsapp_default_msg']   = sanitize_textarea_field($get_val('catalogo_beta_whatsapp_default_msg', ''));
        $clean['catalogo_beta_contact_scroll_trigger'] = $bool_val('catalogo_beta_contact_scroll_trigger');
        $pos = strtolower($get_val('catalogo_beta_contact_btn_position', 'right'));
        $clean['catalogo_beta_contact_btn_position']   = in_array($pos, ['left', 'right'], true) ? $pos : 'right';
        $clean['catalogo_beta_contact_float_text']       = sanitize_text_field($get_val('catalogo_beta_contact_float_text', 'WhatsApp & Local'));
        $clean['catalogo_beta_contact_fold_delay']      = max(0.5, min(30, floatval($get_val('catalogo_beta_contact_fold_delay', 3.5))));
        $clean['catalogo_beta_contact_fold_opacity']    = max(5, min(100, intval($get_val('catalogo_beta_contact_fold_opacity', 35))));
        $clean['catalogo_beta_contact_float_bottom_mb'] = max(0, min(300, intval($get_val('catalogo_beta_contact_float_bottom_mb', 20))));
        $status_badge = $get_val('catalogo_beta_status_badge_style', 'pill');
        $clean['catalogo_beta_status_badge_style']     = in_array($status_badge, ['pill', 'square', 'glass', 'minimal', 'glowing'], true) ? $status_badge : 'pill';
        $clean['catalogo_beta_status_open_text']        = sanitize_text_field($get_val('catalogo_beta_status_open_text', '🟢 Abierto ahora'));
        $clean['catalogo_beta_status_closed_text']      = sanitize_text_field($get_val('catalogo_beta_status_closed_text', '🔴 Cerrado ahora'));
        $contact_style = $get_val('catalogo_beta_contact_float_style', 'pill');
        $clean['catalogo_beta_contact_float_style']     = in_array($contact_style, ['pill', 'square', 'circle', 'glass', 'gradient'], true) ? $contact_style : 'pill';
        $contact_anim = $get_val('catalogo_beta_contact_btn_animation', 'pulse');
        $clean['catalogo_beta_contact_btn_animation']  = in_array($contact_anim, ['pulse', 'bounce', 'glow', 'none'], true) ? $contact_anim : 'pulse';
        $drawer_effect = $get_val('catalogo_beta_contact_drawer_effect', 'expand');
        $clean['catalogo_beta_contact_drawer_effect']   = in_array($drawer_effect, ['expand', 'bottom'], true) ? $drawer_effect : 'expand';

        // ─── Entrega Inmediata & Disponibilidad / Stock ────────
        $clean['catalogo_beta_hide_out_of_stock']       = $bool_val('catalogo_beta_hide_out_of_stock');
        $clean['catalogo_beta_hide_disabled_sale']      = $bool_val('catalogo_beta_hide_disabled_sale');
        $clean['catalogo_beta_badge_inmediata_enabled'] = $bool_val('catalogo_beta_badge_inmediata_enabled');
        $clean['catalogo_beta_badge_inmediata_text']    = sanitize_text_field($get_val('catalogo_beta_badge_inmediata_text', 'Entrega Inmediata'));
        $clean['catalogo_beta_badge_inmediata_bg']      = sanitize_hex_color($get_val('catalogo_beta_badge_inmediata_bg', '#10b981')) ?: '#10b981';
        $clean['catalogo_beta_badge_inmediata_color']   = sanitize_hex_color($get_val('catalogo_beta_badge_inmediata_color', '#ffffff')) ?: '#ffffff';

        // Chips de WhatsApp (Aislar estrictamente: solo actualizar si la pestaña es footer o all)
        if (($active_category === null || $active_category === 'all' || $active_category === 'footer') && isset($raw_post['catalogo_beta_whatsapp_chips']) && is_array($raw_post['catalogo_beta_whatsapp_chips'])) {
            $chips = [];
            foreach ($raw_post['catalogo_beta_whatsapp_chips'] as $chip) {
                if (!is_array($chip)) continue;
                $lbl = sanitize_text_field($chip['label'] ?? '');
                $msg = sanitize_text_field($chip['msg'] ?? '');
                if ($lbl !== '') {
                    $chips[] = [
                        'label' => $lbl,
                        'msg'   => $msg,
                    ];
                }
            }
            $clean['catalogo_beta_whatsapp_chips'] = $chips;
        } else {
            $clean['catalogo_beta_whatsapp_chips'] = $existing['catalogo_beta_whatsapp_chips'] ?? $defaults['catalogo_beta_whatsapp_chips'];
        }

        // Orden de Productos (Aislar estrictamente: solo actualizar si la pestaña es contenido o all)
        if (($active_category === null || $active_category === 'all' || $active_category === 'contenido') && isset($raw_post['catalogo_beta_product_order']) && is_array($raw_post['catalogo_beta_product_order'])) {
            $orders = $existing['catalogo_beta_product_order'] ?? [];
            if (!is_array($orders)) $orders = [];
            foreach ($raw_post['catalogo_beta_product_order'] as $c_slug => $id_list) {
                $c_slug = sanitize_title($c_slug);
                if (is_array($id_list)) {
                    $ids = array_values(array_unique(array_filter(array_map('intval', $id_list))));
                    $orders[$c_slug] = $ids;
                    foreach ($ids as $menu_idx => $p_id) {
                        if ($p_id > 0) {
                            wp_update_post([
                                'ID'         => $p_id,
                                'menu_order' => $menu_idx + 1,
                            ]);
                        }
                    }
                }
            }
            $clean['catalogo_beta_product_order'] = $orders;
        } else {
            $clean['catalogo_beta_product_order'] = $existing['catalogo_beta_product_order'] ?? [];
        }
    }

    /**
     * Lee los settings combinados (defaults + guardados).
     */
    public static function get_options() {
        $all = get_option('prontera_spa_options', []);
        if (empty($all) || !is_array($all)) {
            $all = get_option('koux_wc_sync_options', []);
        }
        $defaults = self::default_options();
        $opts = wp_parse_args($all, $defaults);
        if (!isset($all['catalogo_beta_enabled']) || $all['catalogo_beta_enabled'] === '' || $all['catalogo_beta_enabled'] === null) {
            $opts['catalogo_beta_enabled'] = true;
        }
        if (!empty($opts['catalogo_beta_store_name']) && $opts['catalogo_beta_store_name'] === 'Showroom Oficial KOUX') {
            $opts['catalogo_beta_store_name'] = 'Tienda Koux en Ciudad de Buenos Aires';
        }
        if (!empty($opts['catalogo_beta_store_phone']) && strpos($opts['catalogo_beta_store_phone'], '4857-2351') !== false) {
            $opts['catalogo_beta_store_phone'] = '(+54) 9 11 2397 7082';
        }
        return $opts;
    }

    // ═══════════════════════════════════════════════════════════
    //  PRODUCT QUERY
    // ═══════════════════════════════════════════════════════════

    /**
     * Retorna productos de WooCommerce para el catálogo.
     *
     * @param int    $per_page  Cantidad de productos.
     * @param int    $page      Número de página (1-based).
     * @param string $cat_slug  Slug de categoría ('all' para todas).
     * @return array { products: WC_Product[], has_more: bool, total: int }
     */
    public static function get_products($per_page = 24, $page = 1, $cat_slug = 'all') {
        if (!function_exists('wc_get_products')) {
            return ['products' => [], 'has_more' => false, 'total' => 0];
        }
        $cat_slug = (!empty($cat_slug) && $cat_slug !== 'all') ? sanitize_title(trim((string)$cat_slug, '/')) : 'all';
        $opts = self::get_options();
        $saved_orders = $opts['catalogo_beta_product_order'] ?? [];
        $cat_key = ($cat_slug && $cat_slug !== 'all') ? $cat_slug : 'all';
        $order_ids = ($cat_key !== 'all') ? ($saved_orders[$cat_key] ?? []) : ($saved_orders['all'] ?? []);
        $hide_out_of_stock = !empty($opts['catalogo_beta_hide_out_of_stock']);
        $hide_disabled_sale = !empty($opts['catalogo_beta_hide_disabled_sale']);

        // Si no hay orden manual personalizado, usar paginación nativa de WooCommerce en DB
        if (empty($order_ids) || !is_array($order_ids)) {
            $args = [
                'status'   => 'publish',
                'limit'    => $per_page,
                'page'     => $page,
                'orderby'  => 'menu_order title',
                'order'    => 'ASC',
                'paginate' => true,
                'return'   => 'objects',
            ];

            if ($cat_slug && $cat_slug !== 'all') {
                $args['category'] = [$cat_slug];
            }
            if ($hide_out_of_stock) {
                $args['stock_status'] = 'instock';
            }
            if ($hide_disabled_sale) {
                $args['meta_query'] = [
                    'relation' => 'OR',
                    [
                        'key'     => '_prontera_disable_sale',
                        'value'   => 'yes',
                        'compare' => '!=',
                    ],
                    [
                        'key'     => '_prontera_disable_sale',
                        'compare' => 'NOT EXISTS',
                    ],
                ];
            }

            $query_res = wc_get_products($args);
            $products  = is_object($query_res) && isset($query_res->products) ? $query_res->products : (is_array($query_res) ? $query_res : []);
            $total     = is_object($query_res) && isset($query_res->total) ? $query_res->total : count($products);

            return [
                'products' => $products,
                'has_more' => ($page * $per_page) < $total,
                'total'    => $total,
            ];
        }

        // Si hay orden manual personalizado, solicitar únicamente IDs (ultraligero en memoria)
        $args = [
            'status'   => 'publish',
            'limit'    => -1,
            'orderby'  => 'menu_order title',
            'order'    => 'ASC',
            'return'   => 'ids',
        ];

        if ($cat_slug && $cat_slug !== 'all') {
            $args['category'] = [$cat_slug];
        }
        if ($hide_out_of_stock) {
            $args['stock_status'] = 'instock';
        }
        if ($hide_disabled_sale) {
            $args['meta_query'] = [
                'relation' => 'OR',
                [
                    'key'     => '_prontera_disable_sale',
                    'value'   => 'yes',
                    'compare' => '!=',
                ],
                [
                    'key'     => '_prontera_disable_sale',
                    'compare' => 'NOT EXISTS',
                ],
            ];
        }

        $all_ids = wc_get_products($args);
        if (!is_array($all_ids)) $all_ids = [];
        $total   = count($all_ids);

        $order_map = array_flip(array_map('intval', $order_ids));
        usort($all_ids, function($a, $b) use ($order_map) {
            $pos_a = $order_map[$a] ?? 999999;
            $pos_b = $order_map[$b] ?? 999999;
            if ($pos_a === $pos_b) {
                return $a - $b;
            }
            return $pos_a - $pos_b;
        });

        $paged_ids = array_slice($all_ids, ($page - 1) * $per_page, $per_page);
        $paged_products = [];
        if (!empty($paged_ids)) {
            $batch_products = wc_get_products([
                'include' => $paged_ids,
                'limit'   => count($paged_ids),
                'orderby' => 'post__in',
            ]);
            if (is_array($batch_products) && count($batch_products) > 0) {
                $prod_map = [];
                foreach ($batch_products as $bp) {
                    if (is_object($bp) && method_exists($bp, 'get_id')) {
                        $prod_map[$bp->get_id()] = $bp;
                    }
                }
                foreach ($paged_ids as $id) {
                    if (isset($prod_map[$id])) {
                        $paged_products[] = $prod_map[$id];
                    }
                }
            } else {
                foreach ($paged_ids as $id) {
                    $p = wc_get_product($id);
                    if ($p) {
                        $paged_products[] = $p;
                    }
                }
            }
        }

        return [
            'products' => $paged_products,
            'has_more' => ($page * $per_page) < $total,
            'total'    => $total,
        ];
    }

    /**
     * Retorna todas las categorías de productos visibles respetando el Editor de Categorías.
     *
     * @return WP_Term[]
     */
    public static function get_categories() {
        $transient_key = 'koux_cat_beta_categories';
        $cached = get_transient($transient_key);
        if ($cached !== false && is_array($cached)) {
            return $cached;
        }

        $terms = get_terms([
            'taxonomy'   => 'product_cat',
            'hide_empty' => true,
            'orderby'    => 'count',
            'order'      => 'DESC',
            'exclude'    => [get_option('default_product_cat')],
        ]);

        if (is_wp_error($terms) || empty($terms)) {
            return [];
        }

        $opts   = self::get_options();
        $config = $opts['catalogo_beta_category_config'] ?? [];

        $filtered = [];
        $i = 1;
        foreach ($terms as $term) {
            $slug  = $term->slug;
            $c_opt = $config[$slug] ?? null;

            // Si está explícitamente configurada y deshabilitada, se oculta
            if ($c_opt && isset($c_opt['enabled']) && !$c_opt['enabled']) {
                continue;
            }

            // Nombre personalizado si existe
            if ($c_opt && !empty($c_opt['label'])) {
                $term->custom_label = $c_opt['label'];
            } else {
                $term->custom_label = $term->name;
            }

            // Orden personalizado y visibilidad por dispositivo
            $term->custom_order = isset($c_opt['order']) ? intval($c_opt['order']) : ($i * 10);
            $vis = $c_opt['visibility'] ?? 'both';
            $term->visibility   = in_array($vis, ['both', 'desktop', 'mobile'], true) ? $vis : 'both';

            $filtered[] = $term;
            $i++;
        }

        // Ordenar por custom_order ascendente
        usort($filtered, function($a, $b) {
            return $a->custom_order <=> $b->custom_order;
        });

        set_transient($transient_key, $filtered, 12 * HOUR_IN_SECONDS);

        return $filtered;
    }

    public static function get_header_nav_items() {
        $items = [];
        $pages = get_pages(['post_status' => 'publish', 'number' => 100, 'sort_column' => 'post_title']);
        if (is_array($pages)) {
            foreach ($pages as $p) {
                $item = new \stdClass();
                $item->slug = $p->post_name;
                $item->name = $p->post_title;
                $item->custom_label = $p->post_title;
                $item->is_page = true;
                $items[] = $item;
            }
        }
        $v_item = new \stdClass();
        $v_item->slug = 'prontera_galeria';
        $v_item->name = '🎥 Galería de Videos (prontera_galeria)';
        $v_item->custom_label = '🎥 Galería de Videos';
        $v_item->is_page = true;
        $items[] = $v_item;

        $px_item = new \stdClass();
        $px_item->slug = 'prontera_fotos';
        $px_item->name = 'Galería de Fotos (prontera_fotos)';
        $px_item->custom_label = 'Galería de Fotos';
        $px_item->is_page = true;
        $items[] = $px_item;

        $ab_item = new \stdClass();
        $ab_item->slug = 'prontera_nosotros';
        $ab_item->name = 'Nosotros (prontera_nosotros)';
        $ab_item->custom_label = 'Nosotros';
        $ab_item->is_page = true;
        $items[] = $ab_item;

        return $items;
    }

    /**
     * Retorna la configuración para la opción 'Todos' del header.
     *
     * @return array { enabled: bool, label: string }
     */
    public static function get_all_category_config() {
        $opts   = self::get_options();
        $config = $opts['catalogo_beta_category_config']['all'] ?? [];
        $vis    = $config['visibility'] ?? 'both';
        return [
            'enabled'    => !isset($config['enabled']) || !empty($config['enabled']),
            'label'      => !empty($config['label']) ? $config['label'] : 'Todos',
            'order'      => intval($config['order'] ?? 0),
            'visibility' => in_array($vis, ['both', 'desktop', 'mobile'], true) ? $vis : 'both',
        ];
    }

    /**
     * Retorna la configuración para la opción 'Índice' (Página de Inicio) del header.
     *
     * @return array { enabled: bool, label: string, order: int, visibility: string }
     */
    public static function get_index_category_config() {
        $opts   = self::get_options();
        $config = $opts['catalogo_beta_category_config']['index'] ?? [];
        $vis    = $config['visibility'] ?? 'both';
        return [
            'enabled'    => !isset($config['enabled']) || !empty($config['enabled']),
            'label'      => !empty($config['label']) ? $config['label'] : 'Índice',
            'order'      => intval($config['order'] ?? 0),
            'visibility' => in_array($vis, ['both', 'desktop', 'mobile'], true) ? $vis : 'both',
        ];
    }

    /**
     * Retorna la configuración para el Logo / Portada principal (Posición Relativa en la SPA).
     *
     * @return array { enabled: bool, label: string, order: int, visibility: string }
     */
    public static function get_logo_category_config() {
        $opts   = self::get_options();
        $config = $opts['catalogo_beta_category_config']['logo'] ?? [];
        $vis    = $config['visibility'] ?? 'both';
        return [
            'enabled'    => true,
            'label'      => !empty($config['label']) ? $config['label'] : 'Inicio',
            'order'      => isset($config['order']) ? intval($config['order']) : intval($opts['catalogo_beta_category_config']['index']['order'] ?? 0),
            'visibility' => in_array($vis, ['both', 'desktop', 'mobile'], true) ? $vis : 'both',
        ];
    }

    /**
     * Retorna la configuración para el botón del Carrito en el Header.
     *
     * @return array { enabled: bool, label: string, order: int, visibility: string }
     */
    public static function get_cart_category_config() {
        $opts   = self::get_options();
        $config = $opts['catalogo_beta_category_config']['cart'] ?? [];
        $enabled = isset($config['enabled']) ? !empty($config['enabled']) : (!isset($opts['catalogo_beta_cart_button_enabled']) || !empty($opts['catalogo_beta_cart_button_enabled']));
        $vis    = $config['visibility'] ?? 'both';
        return [
            'enabled'    => $enabled,
            'label'      => !empty($config['label']) ? $config['label'] : ($opts['catalogo_beta_cart_button_label'] ?? 'Carrito'),
            'order'      => isset($config['order']) ? intval($config['order']) : 999,
            'visibility' => in_array($vis, ['both', 'desktop', 'mobile'], true) ? $vis : 'both',
        ];
    }

    /**
     * Retorna las páginas de WordPress configuradas para agregarse como píldoras de navegación en el header.
     *
     * @return array
     */
    public static function get_custom_pages() {
        $opts   = self::get_options();
        $config = $opts['catalogo_beta_category_config'] ?? [];
        $result = [];

        $pages = get_pages([
            'post_status' => 'publish',
            'sort_column' => 'menu_order, post_title',
        ]);

        $already_added_slugs = [];

        if (!empty($pages) && !is_wp_error($pages)) {
            foreach ($pages as $p) {
                $slug_id   = 'page_' . $p->ID;
                $slug_name = $p->post_name;
                $c_opt = $config[$slug_id] ?? ($config[$slug_name] ?? null);

                if (!$c_opt || empty($c_opt['enabled'])) {
                    continue;
                }

                $chosen_slug = isset($config[$slug_name]) ? $slug_name : $slug_id;

                $item = new stdClass();
                $item->is_page      = true;
                $item->page_id      = $p->ID;
                $item->slug         = $chosen_slug;
                $item->post_name    = $p->post_name;
                $item->name         = $p->post_title;
                $item->custom_label = !empty($c_opt['label']) ? $c_opt['label'] : $p->post_title;
                $item->custom_order = isset($c_opt['order']) ? intval($c_opt['order']) : 100;
                $p_vis = $c_opt['visibility'] ?? 'both';
                $item->visibility   = in_array($p_vis, ['both', 'desktop', 'mobile'], true) ? $p_vis : 'both';
                $item->url          = get_permalink($p->ID);

                if (!empty($p->post_content)) {
                    if (preg_match('/\[prontera_fotos\s+id=["\']?([a-zA-Z0-9_-]+)["\']?\]/', $p->post_content, $m)) {
                        $item->url = home_url('/prontera_fotos?id=' . $m[1]);
                    } elseif (preg_match('/\[(?:prontera_galeria|prontera_videacao)\s+id=["\']?([a-zA-Z0-9_-]+)["\']?\]/', $p->post_content, $m)) {
                        $item->url = home_url('/prontera_galeria?id=' . $m[1]);
                    }
                }

                $already_added_slugs[$slug_name] = true;
                $already_added_slugs[$slug_id]   = true;
                $result[] = $item;
            }
        }

        // Virtual Videacao Instances (e.g. films, tvshows, commercials, others)
        $v_insts = $opts['videacao_instances'] ?? [];
        if (is_array($v_insts)) {
            foreach ($v_insts as $v_id => $v_data) {
                if (empty($v_id) || $v_id === 'default' || isset($already_added_slugs[$v_id])) continue;
                $v_c_opt = $config[$v_id] ?? null;
                if ($v_c_opt && !empty($v_c_opt['enabled'])) {
                    $v_vis = $v_c_opt['visibility'] ?? 'both';
                    $item = new stdClass();
                    $item->is_page      = true;
                    $item->page_id      = 0;
                    $item->slug         = $v_id;
                    $item->post_name    = $v_id;
                    $item->name         = !empty($v_data['title']) ? $v_data['title'] : ucfirst($v_id);
                    $item->custom_label = !empty($v_c_opt['label']) ? $v_c_opt['label'] : $item->name;
                    $item->custom_order = isset($v_c_opt['order']) ? intval($v_c_opt['order']) : 50;
                    $item->visibility   = in_array($v_vis, ['both', 'desktop', 'mobile'], true) ? $v_vis : 'both';
                    $item->url          = home_url('/' . $v_id);
                    $already_added_slugs[$v_id] = true;
                    $result[] = $item;
                }
            }
        }

        // Virtual Pixelizado / Fotazao Instances
        $p_insts = $opts['pixelizado_instances'] ?? [];
        if (is_array($p_insts)) {
            foreach ($p_insts as $p_id => $p_data) {
                if (empty($p_id) || $p_id === 'default') continue;
                $pslug_pref = 'foto_' . $p_id;
                if (isset($already_added_slugs[$p_id]) || isset($already_added_slugs[$pslug_pref])) continue;
                $p_c_opt = $config[$pslug_pref] ?? ($config[$p_id] ?? null);
                $chosen_p_slug = isset($config[$pslug_pref]) ? $pslug_pref : $p_id;
                if ($p_c_opt && !empty($p_c_opt['enabled'])) {
                    $p_vis = $p_c_opt['visibility'] ?? 'both';
                    $item = new stdClass();
                    $item->is_page      = true;
                    $item->page_id      = 0;
                    $item->slug         = $chosen_p_slug;
                    $item->post_name    = $p_id;
                    $item->name         = !empty($p_data['title']) ? $p_data['title'] : ucfirst($p_id);
                    $item->custom_label = !empty($p_c_opt['label']) ? $p_c_opt['label'] : $item->name;
                    $item->custom_order = isset($p_c_opt['order']) ? intval($p_c_opt['order']) : 55;
                    $item->visibility   = in_array($p_vis, ['both', 'desktop', 'mobile'], true) ? $p_vis : 'both';
                    $item->url          = home_url('/prontera_fotos?id=' . $p_id);
                    $already_added_slugs[$p_id] = true;
                    $already_added_slugs[$pslug_pref] = true;
                    $result[] = $item;
                }
            }
        }

        // Virtual Page: Videacao (prontera_galeria)
        $v_c_opt = $config['prontera_galeria'] ?? null;
        if ($v_c_opt && !empty($v_c_opt['enabled']) && !isset($already_added_slugs['prontera_galeria'])) {
            $v_vis = $v_c_opt['visibility'] ?? 'both';
            $v_item = new stdClass();
            $v_item->is_page      = true;
            $v_item->page_id      = 0;
            $v_item->slug         = 'prontera_galeria';
            $v_item->name         = 'Galería de Videos';
            $v_item->custom_label = !empty($v_c_opt['label']) ? $v_c_opt['label'] : 'Galería Videos';
            $v_item->custom_order = isset($v_c_opt['order']) ? intval($v_c_opt['order']) : 90;
            $v_item->visibility   = in_array($v_vis, ['both', 'desktop', 'mobile'], true) ? $v_vis : 'both';
            $v_item->url          = home_url('/prontera_galeria');
            $result[] = $v_item;
        }

        // Virtual Page: Pixelizado (prontera_fotos)
        $p_c_opt = $config['prontera_fotos'] ?? null;
        if ($p_c_opt && !empty($p_c_opt['enabled']) && !isset($already_added_slugs['prontera_fotos'])) {
            $p_vis = $p_c_opt['visibility'] ?? 'both';
            $p_item = new stdClass();
            $p_item->is_page      = true;
            $p_item->page_id      = 0;
            $p_item->slug         = 'prontera_fotos';
            $p_item->name         = 'Galería de Fotos';
            $p_item->custom_label = !empty($p_c_opt['label']) ? $p_c_opt['label'] : 'Galería Fotos';
            $p_item->custom_order = isset($p_c_opt['order']) ? intval($p_c_opt['order']) : 91;
            $p_item->visibility   = in_array($p_vis, ['both', 'desktop', 'mobile'], true) ? $p_vis : 'both';
            $p_item->url          = home_url('/prontera_fotos');
            $result[] = $p_item;
        }

        // Virtual Page: Nosotros (prontera_nosotros)
        $n_c_opt = $config['prontera_nosotros'] ?? null;
        if ($n_c_opt && !empty($n_c_opt['enabled']) && !isset($already_added_slugs['prontera_nosotros'])) {
            $n_vis = $n_c_opt['visibility'] ?? 'both';
            $n_item = new stdClass();
            $n_item->is_page      = true;
            $n_item->page_id      = 0;
            $n_item->slug         = 'prontera_nosotros';
            $n_item->name         = 'Nosotros y Manifiesto';
            $n_item->custom_label = !empty($n_c_opt['label']) ? $n_c_opt['label'] : 'Nosotros';
            $n_item->custom_order = isset($n_c_opt['order']) ? intval($n_c_opt['order']) : 92;
            $n_item->visibility   = in_array($n_vis, ['both', 'desktop', 'mobile'], true) ? $n_vis : 'both';
            $n_item->url          = home_url('/prontera_nosotros');
            $result[] = $n_item;
        }

        // Virtual Page: About Me (Daniela Calcagno)
        if (!isset($already_added_slugs['aboutme']) && !isset($already_added_slugs['about-me'])) {
            $ab_c_opt = $config['aboutme'] ?? ($config['prontera_aboutme'] ?? null);
            if ($ab_c_opt && !empty($ab_c_opt['enabled'])) {
                $ab_vis = $ab_c_opt['visibility'] ?? 'both';
                $ab_item = new stdClass();
                $ab_item->is_page      = true;
                $ab_item->page_id      = 0;
                $ab_item->slug         = 'aboutme';
                $ab_item->name         = 'About Me';
                $ab_item->custom_label = !empty($ab_c_opt['label']) ? $ab_c_opt['label'] : 'aboutme';
                $ab_item->custom_order = isset($ab_c_opt['order']) ? intval($ab_c_opt['order']) : 60;
                $ab_item->visibility   = in_array($ab_vis, ['both', 'desktop', 'mobile'], true) ? $ab_vis : 'both';
                $ab_item->url          = home_url('/aboutme');
                $result[] = $ab_item;
            }
        }

        return $result;
    }

    // ═══════════════════════════════════════════════════════════
    //  PRICING — reutiliza la lógica del plugin principal
    // ═══════════════════════════════════════════════════════════

    /**
     * Calcula precios y cuotas para un producto (soporta modo Minorista y Mayorista).
     *
     * @param  WC_Product $product
     * @param  array      $plugin_opts  Opciones del plugin principal.
     * @param  bool|null  $is_wholesale Modo mayorista forzado o auto-detectado.
     * @return array
     */
    public static function calculate_pricing($product, $plugin_opts, $is_wholesale = null) {
        if (!$product || !is_object($product)) {
            return null;
        }

        if ($is_wholesale === null) {
            $is_wholesale = self::is_wholesale_mode();
        }

        // Precio base (efectivo / lista)
        if (method_exists($product, 'is_type') && $product->is_type('variable')) {
            $price = floatval($product->get_variation_regular_price('min', true) ?: $product->get_variation_price('min', true));
        } else {
            $reg_p  = method_exists($product, 'get_regular_price') ? $product->get_regular_price() : '';
            $meta_p = get_post_meta($product->get_id(), '_price', true);
            $price  = floatval($reg_p ?: ($meta_p ?: (method_exists($product, 'get_price') ? $product->get_price() : 0)));
        }

        if ($price <= 0) {
            $price = floatval(method_exists($product, 'get_price') ? $product->get_price() : 0);
        }

        if ($price <= 0) {
            return null;
        }

        if ($is_wholesale) {
            $spa_opts  = function_exists('get_option') ? get_option('prontera_spa_options', []) : [];
            $discount  = intval($spa_opts['wholesale_discount_percent'] ?? ($plugin_opts['wholesale_discount_percent'] ?? 20));
            if ($discount <= 0 || $discount > 100) $discount = 20;
            $ws_price  = round($price * (100 - $discount) / 100, 2);
            $ws_label  = !empty($spa_opts['wholesale_label']) ? $spa_opts['wholesale_label'] : ($plugin_opts['wholesale_label'] ?? 'Precio mayorista');
            $ws_color  = !empty($spa_opts['wholesale_price_color']) ? $spa_opts['wholesale_price_color'] : ($plugin_opts['wholesale_price_color'] ?? '#00d4aa');

            return [
                'is_wholesale'       => true,
                'cash_price'         => number_format($ws_price, 0, ',', '.'),
                'raw_price'          => $ws_price,
                'original_price'     => number_format($price, 0, ',', '.'),
                'wholesale_discount' => $discount,
                'wholesale_label'    => $ws_label,
                'wholesale_color'    => $ws_color,
                'installments'       => 0,
                'installment_amount' => '',
                'installment_total'  => '',
                'mp_price'           => '',
            ];
        }

        $factor       = floatval($plugin_opts['pricing_inflation_factor'] ?? 1.42857);
        if ($factor <= 0) $factor = 1.42857;
        $installments = max(1, intval($plugin_opts['pricing_installments'] ?? 6));

        $mp_price    = $price * $factor;
        $installment = $mp_price / $installments;

        return [
            'is_wholesale'       => false,
            'cash_price'         => number_format($price, 0, ',', '.'),
            'mp_price'           => number_format($mp_price, 0, ',', '.'),
            'installment_amount' => number_format($installment, 0, ',', '.'),
            'installment_total'  => number_format($mp_price, 0, ',', '.'),
            'installments'       => $installments,
            'raw_price'          => $price,
        ];
    }

    /**
     * Renderiza el HTML de una card de producto.
     * Se usa tanto en el template PHP inicial como en el AJAX de load-more.
     *
     * @param WC_Product $product
     * @param array      $opts        Opciones del catálogo beta.
     * @param array      $plugin_opts Opciones generales del plugin.
     * @param bool|null  $is_wholesale Modo mayorista.
     * @return string HTML de la card.
     */
    public static function render_product_card($product, $opts, $plugin_opts, $is_wholesale = null, $is_eager = false) {
        if ($is_wholesale === null) {
            $is_wholesale = self::is_wholesale_mode();
        }
        $id          = $product->get_id();
        $name        = $product->get_name();
        $link        = get_permalink($id);
        $img_id      = $product->get_image_id();
        $img_url     = $img_id ? wp_get_attachment_image_url($img_id, 'woocommerce_single') : wc_placeholder_img_src('woocommerce_single');
        $img_srcset  = $img_id ? wp_get_attachment_image_srcset($img_id, 'woocommerce_single') : '';
        $pricing     = self::calculate_pricing($product, $plugin_opts, $is_wholesale);
        $show_inst   = !empty($opts['catalogo_beta_show_installments']);
        $design      = $opts['catalogo_beta_design'] ?? 'minimal';
        $radius      = intval($opts['catalogo_beta_border_radius'] ?? 10);
        $enable_sec  = !empty($opts['catalogo_beta_enable_secondary_img']);
        $gal_trans   = $opts['catalogo_beta_gallery_transition'] ?? 'video_slide';
        $hover_fx    = $opts['catalogo_beta_hover_effect'] ?? 'none';
        $text_anim   = $opts['catalogo_beta_text_animation'] ?? 'slide_fade';

        $img2_url    = '';
        $img2_srcset = '';
        if ($enable_sec) {
            $gallery_ids = $product->get_gallery_image_ids();
            if (!empty($gallery_ids)) {
                $img2_id     = $gallery_ids[0];
                $img2_url    = wp_get_attachment_image_url($img2_id, 'woocommerce_single');
                $img2_srcset = wp_get_attachment_image_srcset($img2_id, 'woocommerce_single');
            }
        }

        // Video opcional (sin video => no se renderiza nada, cae a imagen)
        $video_mp4  = (string) get_post_meta($id, '_prontera_video_url', true);
        $video_webm = (string) get_post_meta($id, '_prontera_video_webm_url', true);

        // Modo "video_slide": imagen -> video (2 s) -> en hover slide rápido por la galería.
        $is_vs    = ($gal_trans === 'video_slide');
        $vs_extra = [];
        if ($is_vs) {
            $img2_url = '';
            $img2_srcset = '';
            if ($enable_sec) {
                foreach (array_slice($product->get_gallery_image_ids(), 0, 6) as $vs_gid) {
                    $vs_u = wp_get_attachment_image_url($vs_gid, 'woocommerce_single');
                    if ($vs_u) $vs_extra[] = $vs_u;
                }
            }
        } else {
            $video_mp4  = '';
            $video_webm = '';
        }

        // Check entrega inmediata & stock / sale status
        $is_inmediata     = (get_post_meta($id, '_prontera_entrega_inmediata', true) === 'yes');
        $is_sale_disabled = (get_post_meta($id, '_prontera_disable_sale', true) === 'yes') || !$product->is_purchasable();
        $is_out_of_stock  = !$product->is_in_stock();

        $badge_inm_enabled = !isset($opts['catalogo_beta_badge_inmediata_enabled']) || !empty($opts['catalogo_beta_badge_inmediata_enabled']);
        $badge_inm_text    = !empty($opts['catalogo_beta_badge_inmediata_text']) ? $opts['catalogo_beta_badge_inmediata_text'] : 'Entrega Inmediata';
        $badge_inm_bg      = !empty($opts['catalogo_beta_badge_inmediata_bg']) ? $opts['catalogo_beta_badge_inmediata_bg'] : '#10b981';
        $badge_inm_color   = !empty($opts['catalogo_beta_badge_inmediata_color']) ? $opts['catalogo_beta_badge_inmediata_color'] : '#ffffff';

        ob_start();
        ?>
        <article class="cb-card cb-card--<?php echo esc_attr($design); ?> cb-anim-<?php echo esc_attr($text_anim); ?> cb-gal-<?php echo esc_attr($gal_trans); ?> cb-hover-<?php echo esc_attr($hover_fx); ?><?php if ($img2_url) echo ' cb-card--has-gallery'; ?><?php if ($is_vs) echo ' cb-card--vs'; ?><?php if (!empty($pricing['is_wholesale'])) echo ' cb-card--wholesale'; ?><?php if ($is_sale_disabled) echo ' cb-card--sale-disabled'; elseif ($is_out_of_stock) echo ' cb-card--out-of-stock'; ?><?php if ($is_inmediata) echo ' cb-card--inmediata'; ?>" data-product-id="<?php echo esc_attr($id); ?>"<?php if ($is_vs && $vs_extra) echo ' data-gallery="' . esc_attr(wp_json_encode($vs_extra)) . '"'; ?>>
            <a href="<?php echo esc_url($link); ?>" class="cb-card__link" aria-label="<?php echo esc_attr($name); ?>" data-product-id="<?php echo esc_attr($id); ?>">
                <div class="cb-card__image-wrap">
                    <img
                        class="cb-card__image cb-card__image--primary"
                        src="<?php echo esc_url($img_url); ?>"
                        <?php if ($img_srcset): ?>srcset="<?php echo esc_attr($img_srcset); ?>"<?php endif; ?>
                        alt="<?php echo esc_attr($name); ?>"
                        loading="<?php echo $is_eager ? 'eager' : 'lazy'; ?>"
                        decoding="async"
                        onload="if(this.naturalWidth||this.complete)this.classList.add('is-loaded');"
                    >
                    <?php if ($video_mp4 || $video_webm): ?>
                    <video class="cb-card__video" muted loop playsinline preload="none" disablepictureinpicture aria-hidden="true" tabindex="-1"<?php if ($video_mp4) echo ' data-src="' . esc_url($video_mp4) . '"'; ?><?php if ($video_webm) echo ' data-src-webm="' . esc_url($video_webm) . '"'; ?>></video>
                    <?php endif; ?>
                    <?php if ($img2_url): ?>
                    <img
                        class="cb-card__image cb-card__image--secondary"
                        src="<?php echo esc_url($img2_url); ?>"
                        <?php if ($img2_srcset): ?>srcset="<?php echo esc_attr($img2_srcset); ?>"<?php endif; ?>
                        alt="<?php echo esc_attr($name); ?> - Foto 2"
                        loading="lazy"
                        decoding="async"
                        onload="if(this.naturalWidth||this.complete)this.classList.add('is-loaded');"
                    >
                    <?php if ($img2_url && !empty($opts['catalogo_beta_show_gallery_dots'])): ?>
                    <div class="cb-card__gallery-dots" aria-hidden="true">
                        <span class="cb-gallery-dot active"></span>
                        <span class="cb-gallery-dot"></span>
                    </div>
                    <?php endif; ?>
                    <?php endif; ?>

                    <?php if ($is_sale_disabled): ?>
                    <div class="cb-card__status-badge cb-card__status-badge--disabled">
                        NO DISPONIBLE
                    </div>
                    <?php elseif ($is_out_of_stock): ?>
                    <div class="cb-card__status-badge cb-card__status-badge--outofstock">
                        SIN STOCK
                    </div>
                    <?php endif; ?>

                    <?php if (!empty($pricing['is_wholesale'])): ?>
                    <div class="cb-card__wholesale-badge" style="position:absolute; top:8px; left:8px; background:<?php echo esc_attr($pricing['wholesale_color']); ?>; color:#0a0a0a; font-weight: 600; font-size:10px; padding:3px 7px; border-radius:4px; z-index:4; letter-spacing:0.04em; text-transform:uppercase; box-shadow: 0 2px 8px rgba(0,0,0,0.4);">
                        <?php echo esc_html($pricing['wholesale_discount']); ?>% OFF MAYORISTA
                    </div>
                    <?php elseif ($design === 'brutalist' && $pricing): ?>
                    <div class="cb-card__price-badge">
                        <span class="cb-card__price-badge-cash">$<?php echo esc_html($pricing['cash_price']); ?></span>
                    </div>
                    <?php endif; ?>
                    <?php if (empty($pricing['is_wholesale']) && $design === 'editorial' && $show_inst && $pricing): ?>
                    <div class="cb-card__installment-badge">
                        <?php echo esc_html($pricing['installments']); ?>p de $<?php echo esc_html($pricing['installment_amount']); ?>
                    </div>
                    <?php endif; ?>

                    <?php if ($is_inmediata && $badge_inm_enabled && !$is_sale_disabled && !$is_out_of_stock): ?>
                    <div class="cb-card__inmediata-badge" style="position:absolute; <?php echo (!empty($pricing['is_wholesale']) ? 'bottom:8px; left:8px;' : 'top:8px; left:8px;'); ?> background:<?php echo esc_attr($badge_inm_bg); ?>; color:<?php echo esc_attr($badge_inm_color); ?>;">
                        <?php echo esc_html($badge_inm_text); ?>
                    </div>
                    <?php endif; ?>
                </div>

                <div class="cb-card__info">
                    <h2 class="cb-card__name"><?php echo esc_html($name); ?></h2>
                    <?php if ($pricing): ?>
                        <?php
                        $fold_dir = $opts['catalogo_beta_price_fold_direction'] ?? 'unmerged_to_merged';
                        $pb_class = ($fold_dir === 'merged_to_unmerged') ? 'cb-price-block cb-price-merged' : 'cb-price-block';
                        ?>
                        <?php if (!empty($pricing['is_wholesale'])): ?>
                        <div class="<?php echo $pb_class; ?> cb-price-block--wholesale">
                            <div class="cb-price-row">
                                <span class="cb-price-amount" style="color:<?php echo esc_attr($pricing['wholesale_color']); ?> !important;">$<?php echo esc_html($pricing['cash_price']); ?></span>
                                <span class="cb-price-label" style="color:<?php echo esc_attr($pricing['wholesale_color']); ?> !important;"><?php echo esc_html($pricing['wholesale_label']); ?></span>
                            </div>
                            <div class="cb-inst-row cb-wholesale-orig-row" style="opacity:0.6; font-size:12px; margin-top:2px;">
                                <span class="cb-inst-text" style="text-decoration:line-through;">Lista: $<?php echo esc_html($pricing['original_price']); ?></span>
                            </div>
                        </div>
                        <?php elseif ($design !== 'brutalist'): ?>
                        <div class="<?php echo $pb_class; ?>">
                            <div class="cb-price-row">
                                <span class="cb-price-amount">$<?php echo esc_html($pricing['cash_price']); ?></span>
                                <span class="cb-price-label">en Transferencia</span>
                            </div>
                            <?php if ($show_inst && $design !== 'editorial'): ?>
                            <div class="cb-inst-row">
                                <span class="cb-inst-text"><?php echo esc_html($pricing['installments']); ?> pagos de $<?php echo esc_html($pricing['installment_amount']); ?></span>
                                <span class="cb-inst-total">($<?php echo esc_html($pricing['installment_total'] ?? number_format(floatval(str_replace('.', '', $pricing['installment_amount'] ?? '0')) * intval($pricing['installments'] ?? 1), 0, ',', '.')); ?>)</span>
                            </div>
                            <?php endif; ?>
                        </div>
                        <?php endif; ?>
                        <?php if (empty($pricing['is_wholesale']) && $design === 'brutalist'): ?>
                        <div class="<?php echo $pb_class; ?>">
                            <div class="cb-inst-row">
                                <span class="cb-inst-text"><?php echo esc_html($pricing['installments']); ?>p · $<?php echo esc_html($pricing['installment_amount']); ?></span>
                                <span class="cb-inst-total cb-inst-total--subtle"><?php echo esc_html($pricing['installments']); ?>p</span>
                            </div>
                        </div>
                        <?php endif; ?>
                    <?php else: ?>
                        <div class="cb-price-block">
                            <div class="cb-price-row">
                                <span class="cb-price-amount cb-price-amount--empty">—</span>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>
            </a>
        </article>
        <?php
        return ob_get_clean();
    }

    public static function ajax_load_more() {
        try {
            $page         = max(1, intval($_POST['page'] ?? 1));
            $cat_slug     = sanitize_text_field($_POST['category'] ?? 'all');
            if (isset($_POST['is_wholesale'])) {
                $is_wholesale = !empty($_POST['is_wholesale']) && $_POST['is_wholesale'] !== '0' && $_POST['is_wholesale'] !== 'false';
            } else {
                $is_wholesale = self::is_wholesale_mode();
            }

            // Cache transient para página 1 (alivia carga masiva de DB ante múltiples visitas concurrentes)
            $transient_key = 'koux_cat_p1_' . substr(md5($cat_slug . '_' . ($is_wholesale ? '1' : '0')), 0, 20);
            if ($page === 1 && empty($_POST['nocache'])) {
                $cached_payload = get_transient($transient_key);
                if ($cached_payload && is_array($cached_payload)) {
                    while (ob_get_level() > 0) {
                        ob_end_clean();
                    }
                    if (!headers_sent()) {
                        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
                        header('Pragma: no-cache');
                        header('Expires: Wed, 11 Jan 1984 05:00:00 GMT');
                        header('CDN-Cache-Control: no-store');
                        header('Cloudflare-CDN-Cache-Control: no-store');
                    }
                    wp_send_json_success($cached_payload);
                    return;
                }
            }

            $opts        = self::get_options();
            $plugin_opts = get_option('koux_wc_sync_options', []);
            $per_page    = intval($opts['catalogo_beta_products_per_page'] ?? 24);

            $result   = self::get_products($per_page, $page, $cat_slug);
            $products = $result['products'] ?? [];

            $html = '';
            foreach ($products as $product) {
                if (!$product || !is_object($product) || !is_a($product, 'WC_Product')) continue;
                $html .= self::render_product_card($product, $opts, $plugin_opts, $is_wholesale);
            }

            while (ob_get_level() > 0) {
                ob_end_clean();
            }

            if (!headers_sent()) {
                header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
                header('Pragma: no-cache');
                header('Expires: Wed, 11 Jan 1984 05:00:00 GMT');
                header('CDN-Cache-Control: no-store');
                header('Cloudflare-CDN-Cache-Control: no-store');
            }

            $payload = [
                'html'     => $html,
                'has_more' => $result['has_more'] ?? false,
                'total'    => $result['total'] ?? 0,
                'page'     => $page,
            ];

            if ($page === 1) {
                set_transient($transient_key, $payload, 3 * MINUTE_IN_SECONDS);
            }

            wp_send_json_success($payload);
        } catch (\Throwable $e) {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            wp_send_json_error([
                'message' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Obtiene el precio base en efectivo de un producto o variación sin la inflación del carrito.
     */
    public static function get_base_cash_price($_product) {
        if (!$_product) return 0.0;

        $price = 0.0;
        $sale = $_product->get_sale_price();
        $reg  = $_product->get_regular_price();

        if ($sale !== '' && $sale !== null && floatval($sale) > 0) {
            $price = floatval($sale);
        } elseif ($reg !== '' && $reg !== null && floatval($reg) > 0) {
            $price = floatval($reg);
        } else {
            $meta = get_post_meta($_product->get_id(), '_price', true);
            if ($meta !== '' && $meta !== null && floatval($meta) > 0) {
                $price = floatval($meta);
            }
        }

        if ($price <= 0.0) {
            $price = floatval($_product->get_price());
        }

        if (self::is_wholesale_mode()) {
            $plugin_opts = get_option('koux_wc_sync_options', []);
            $spa_opts    = function_exists('get_option') ? get_option('prontera_spa_options', []) : [];
            $discount    = intval($plugin_opts['wholesale_discount_percent'] ?? ($spa_opts['wholesale_discount_percent'] ?? 20));
            if ($discount > 0 && $discount <= 100) {
                $price = round($price * (100 - $discount) / 100, 2);
            }
            return $price;
        }

        $plugin_opts = get_option('koux_wc_sync_options', []);
        $factor      = floatval($plugin_opts['pricing_inflation_factor'] ?? 1.42857);
        if ($factor > 1.0 && $price > 0.0) {
            $meta_price = floatval(get_post_meta($_product->get_id(), '_price', true));
            if ($meta_price > 0.0 && abs($price - round($meta_price * $factor, 2)) < 1.0) {
                $price = $meta_price;
            }
        }

        return $price;
    }

    /**
     * Renderiza la estructura interna del Carrito Desplegable (Side Cart)
     */
    public static function render_side_cart_html() {
        ob_start();
        $cart = (function_exists('WC') && WC()->cart) ? WC()->cart : null;
        $items = $cart ? $cart->get_cart() : [];
        $cart_count = $cart ? $cart->get_cart_contents_count() : 0;
        $subtotal = $cart ? $cart->get_cart_subtotal() : '$0';
        $checkout_url = function_exists('wc_get_checkout_url') ? wc_get_checkout_url() : home_url('/finalizar-compra/');
        $cart_url = function_exists('wc_get_cart_url') ? wc_get_cart_url() : home_url('/carrito/');
        $is_wholesale = self::is_wholesale_mode();
        $ws_opts = get_option('koux_wc_sync_options', []);
        $ws_color = !empty($ws_opts['wholesale_price_color']) ? $ws_opts['wholesale_price_color'] : '#00d4aa';
        $ws_label = !empty($ws_opts['wholesale_label']) ? $ws_opts['wholesale_label'] : 'Precio mayorista';
        ?>
        <div class="cb-side-cart-header">
            <div class="cb-side-cart-title">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <circle cx="9" cy="21" r="1"/><circle cx="20" cy="21" r="1"/>
                    <path d="M1 1h4l2.68 13.39a2 2 0 0 0 2 1.61h9.72a2 2 0 0 0 2-1.61L23 6H6"/>
                </svg>
                <span>Tu Carrito<?php if ($is_wholesale) echo ' <small style="color:' . esc_attr($ws_color) . '; font-weight:700;">(Mayorista)</small>'; ?></span>
                <span class="cb-side-cart-badge-count"><?php echo esc_html($cart_count); ?></span>
            </div>
            <button type="button" class="cb-side-cart-close" id="cb-side-cart-close" aria-label="Cerrar carrito">&times;</button>
        </div>

        <div class="cb-side-cart-body">
            <?php if (empty($items)): ?>
                <div class="cb-side-cart-empty">
                    <div class="cb-side-cart-empty-icon">
                        <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="rgba(255,255,255,0.2)" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">
                            <circle cx="9" cy="21" r="1"/><circle cx="20" cy="21" r="1"/>
                            <path d="M1 1h4l2.68 13.39a2 2 0 0 0 2 1.61h9.72a2 2 0 0 0 2-1.61L23 6H6"/>
                        </svg>
                    </div>
                    <p class="cb-side-cart-empty-title">Tu carrito está vacío</p>
                    <p class="cb-side-cart-empty-subtitle">Descubre nuestros productos y suma tus favoritos.</p>
                    <button type="button" class="cb-side-cart-explore-btn" id="cb-side-cart-close-btn">Explorar Productos</button>
                </div>
            <?php else: ?>
                <ul class="cb-side-cart-items">
                    <?php foreach ($items as $cart_item_key => $cart_item): 
                        $_product   = apply_filters('woocommerce_cart_item_product', $cart_item['data'], $cart_item, $cart_item_key);
                        if (!$_product || !$_product->exists() || $cart_item['quantity'] < 1) continue;

                        $plugin_opts    = get_option('koux_wc_sync_options', []);
                        $factor         = floatval($plugin_opts['pricing_inflation_factor'] ?? 1.42857);
                        if ($factor <= 0) $factor = 1.42857;
                        $installments   = intval($plugin_opts['pricing_installments'] ?? 6);
                        $inst_prefix    = $plugin_opts['pricing_installment_prefix'] ?? 'pagos de';

                        $product_name   = $_product->get_name();
                        $thumbnail      = $_product->get_image('thumbnail');
                        $quantity       = intval($cart_item['quantity']);

                        $cash_unit_num   = self::get_base_cash_price($_product);
                        $cash_line_total = $cash_unit_num * $quantity;
                        $card_line_total = $cash_line_total * $factor;
                        $inst_amount     = $card_line_total / max(1, $installments);

                        $line_subtotal_str = '$' . number_format($cash_line_total, 0, ',', '.');
                        $card_subtotal_str = '$' . number_format($card_line_total, 0, ',', '.');
                        $inst_amount_str   = '$' . number_format($inst_amount, 0, ',', '.');
                        $card_inst_line    = $card_subtotal_str . ' ' . $installments . ' ' . $inst_prefix . ' ' . $inst_amount_str;
                    ?>
                        <li class="cb-side-cart-item" data-key="<?php echo esc_attr($cart_item_key); ?>">
                            <div class="cb-side-cart-item-thumb">
                                <?php echo $thumbnail; ?>
                            </div>
                            <div class="cb-side-cart-item-details">
                                <div class="cb-side-cart-item-header">
                                    <h4 class="cb-side-cart-item-name"><?php echo esc_html($product_name); ?></h4>
                                    <button type="button" class="cb-side-cart-remove" data-key="<?php echo esc_attr($cart_item_key); ?>" title="Eliminar producto">&times;</button>
                                </div>
                                <div class="cb-side-cart-item-actions">
                                    <div class="cb-side-cart-qty-control">
                                        <button type="button" class="cb-cart-qty-btn cb-cart-qty-minus" data-key="<?php echo esc_attr($cart_item_key); ?>" data-qty="<?php echo $quantity - 1; ?>">-</button>
                                        <span class="cb-cart-qty-val"><?php echo $quantity; ?></span>
                                        <button type="button" class="cb-cart-qty-btn cb-cart-qty-plus" data-key="<?php echo esc_attr($cart_item_key); ?>" data-qty="<?php echo $quantity + 1; ?>">+</button>
                                    </div>
                                    <div class="cb-side-cart-item-prices">
                                        <?php if ($is_wholesale): ?>
                                            <div class="cb-side-cart-item-subtotal" style="color:<?php echo esc_attr($ws_color); ?> !important; font-weight:700;"><?php echo esc_html($line_subtotal_str); ?></div>
                                            <div style="font-size:11px; color:<?php echo esc_attr($ws_color); ?>; opacity:0.85;"><?php echo esc_html($ws_label); ?></div>
                                        <?php else: ?>
                                            <div class="cb-side-cart-card-subtotal">
                                                <span class="cb-side-cart-card-total"><?php echo esc_html($card_subtotal_str); ?></span>
                                                <span class="cb-side-cart-inst-text"><?php echo esc_html($installments . ' ' . $inst_prefix . ' ' . $inst_amount_str); ?></span>
                                            </div>
                                            <div class="cb-side-cart-item-subtotal"><?php echo esc_html($line_subtotal_str); ?></div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>

        <?php if (!empty($items)): ?>
            <?php
            $plugin_opts  = get_option('koux_wc_sync_options', []);
            $factor       = floatval($plugin_opts['pricing_inflation_factor'] ?? 1.42857);
            if ($factor <= 0) $factor = 1.42857;
            $installments = intval($plugin_opts['pricing_installments'] ?? 6);

            $cash_total_num = 0;
            if ($cart) {
                foreach ($items as $cart_item) {
                    if (!empty($cart_item['data'])) {
                        $cash_total_num += self::get_base_cash_price($cart_item['data']) * intval($cart_item['quantity']);
                    }
                }
            }

            $mp_total_num    = $cash_total_num * $factor;
            $installment_num = $mp_total_num / max(1, $installments);
            ?>
            <div class="cb-side-cart-footer">
                <?php if ($is_wholesale): ?>
                    <div class="cb-side-cart-totals-block">
                        <div class="cb-side-cart-total-row cb-side-cart-total-row--transfer">
                            <span class="cb-total-label" style="color:<?php echo esc_attr($ws_color); ?>;">Total Pedido Mayorista:</span>
                            <span class="cb-total-amount" style="color:<?php echo esc_attr($ws_color); ?>;">$<?php echo number_format($cash_total_num, 0, ',', '.'); ?></span>
                        </div>
                    </div>
                    <div class="cb-side-cart-badge-promo" style="border-color:rgba(0,212,170,0.3); background:rgba(0,212,170,0.08); color:<?php echo esc_attr($ws_color); ?>;">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
                        <span>Precios mayoristas aplicados directamente</span>
                    </div>
                <?php else: ?>
                    <div class="cb-side-cart-totals-block">
                        <div class="cb-side-cart-total-row cb-side-cart-total-row--transfer">
                            <span class="cb-total-label">Total Pago Transferencia:</span>
                            <span class="cb-total-amount">$<?php echo number_format($cash_total_num, 0, ',', '.'); ?></span>
                        </div>
                        <div class="cb-side-cart-total-row cb-side-cart-total-row--card">
                            <span class="cb-total-label">Total Pago Tarjeta:</span>
                            <span class="cb-total-amount">
                                <span class="cb-total-inst-breakdown"><?php echo esc_html($installments); ?> cuotas de $<?php echo number_format($installment_num, 0, ',', '.'); ?></span>
                                <span class="cb-total-card-sub">($<?php echo number_format($mp_total_num, 0, ',', '.'); ?>)</span>
                            </span>
                        </div>
                    </div>
                    <div class="cb-side-cart-badge-promo">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
                        <span>Hasta <?php echo esc_html($installments); ?> cuotas fijas o 1 pago en transferencia</span>
                    </div>
                <?php endif; ?>
                <a href="<?php echo esc_url($checkout_url); ?>" class="cb-side-cart-checkout-btn" onclick="if (window.openCheckoutView) { event.preventDefault(); window.openCheckoutView(); }">
                    <span>Finalizar Compra</span>
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                </a>
                <a href="<?php echo esc_url($cart_url); ?>" class="cb-side-cart-view-cart-link">Ver Carrito Completo</a>
            </div>
        <?php endif; ?>
        <?php
        return ob_get_clean();
    }

    public static function ajax_cart_update_qty() {
        if (!headers_sent()) {
            header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
            header('Pragma: no-cache');
            header('Expires: Wed, 11 Jan 1984 05:00:00 GMT');
            header('CDN-Cache-Control: no-store');
            header('Cloudflare-CDN-Cache-Control: no-store');
        }
        if (!empty($_POST['nonce'])) {
            wp_verify_nonce($_POST['nonce'], 'koux_catalogo_nonce');
        }
        $cart_item_key = sanitize_text_field($_POST['key'] ?? '');
        $qty           = intval($_POST['qty'] ?? 1);

        if ($cart_item_key && function_exists('WC') && WC()->cart) {
            if ($qty > 0) {
                WC()->cart->set_quantity($cart_item_key, $qty);
            } else {
                WC()->cart->remove_cart_item($cart_item_key);
            }
        }

        $cart_count = (function_exists('WC') && WC()->cart) ? WC()->cart->get_cart_contents_count() : 0;
        $html       = self::render_side_cart_html();

        wp_send_json_success([
            'html'       => $html,
            'cart_count' => $cart_count,
        ]);
    }

    public static function ajax_cart_remove_item() {
        if (!headers_sent()) {
            header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
            header('Pragma: no-cache');
            header('Expires: Wed, 11 Jan 1984 05:00:00 GMT');
            header('CDN-Cache-Control: no-store');
            header('Cloudflare-CDN-Cache-Control: no-store');
        }
        if (!empty($_POST['nonce'])) {
            wp_verify_nonce($_POST['nonce'], 'koux_catalogo_nonce');
        }
        $cart_item_key = sanitize_text_field($_POST['key'] ?? '');

        if ($cart_item_key && function_exists('WC') && WC()->cart) {
            WC()->cart->remove_cart_item($cart_item_key);
        }

        $cart_count = (function_exists('WC') && WC()->cart) ? WC()->cart->get_cart_contents_count() : 0;
        $html       = self::render_side_cart_html();

        wp_send_json_success([
            'html'       => $html,
            'cart_count' => $cart_count,
        ]);
    }

    public static function ensure_wc_session() {
        if (!function_exists('WC')) return;
        if (null === WC()->session) {
            $session_class = apply_filters('woocommerce_session_handler', 'WC_Session_Handler');
            WC()->session = new $session_class();
            WC()->session->init();
        }
        if (WC()->session && !WC()->session->has_session()) {
            WC()->session->set_customer_session_cookie(true);
        }
        if (null === WC()->customer) {
            WC()->customer = new WC_Customer(get_current_user_id(), true);
        }
        if (null === WC()->cart) {
            WC()->cart = new WC_Cart();
        }
    }

    public static function ajax_apply_command() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Permisos insuficientes.'], 403);
        }
        check_ajax_referer('prontera_cmd_nonce', 'nonce');
        $raw = isset($_POST['command']) ? wp_unslash($_POST['command']) : '';
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || empty($decoded)) {
            wp_send_json_error(['message' => 'JSON inválido. Debe ser un objeto como {"clave": valor}.']);
        }
        $opts = get_option('prontera_spa_options', []);
        if (!is_array($opts)) $opts = [];
        $updated = [];
        foreach ($decoded as $k => $v) {
            $key = sanitize_key($k);
            if ($key === '') continue;
            $opts[$key] = is_string($v) ? sanitize_text_field($v) : $v;
            $updated[] = $key;
        }
        update_option('prontera_spa_options', $opts);
        wp_send_json_success(['updated' => $updated, 'message' => 'Aplicado correctamente (' . count($updated) . ' opciones). Recargando...']);
    }

    public static function ajax_add_to_cart() {
        if (!headers_sent()) {
            header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
            header('Pragma: no-cache');
            header('Expires: Wed, 11 Jan 1984 05:00:00 GMT');
            header('CDN-Cache-Control: no-store');
            header('Cloudflare-CDN-Cache-Control: no-store');
        }
        self::ensure_wc_session();
        if (!empty($_POST['nonce'])) {
            wp_verify_nonce($_POST['nonce'], 'koux_catalogo_nonce');
        }
        $product_id   = absint($_POST['product_id'] ?? 0);
        $variation_id = absint($_POST['variation_id'] ?? 0);
        $quantity     = absint($_POST['quantity'] ?? 1);
        
        $variation    = [];
        if ($variation_id) {
            foreach ($_POST as $key => $val) {
                if (strpos($key, 'attribute_') === 0) {
                    $variation[$key] = sanitize_text_field($val);
                }
            }
        }
        
        if ($product_id > 0 && function_exists('WC') && WC()->cart) {
            $p_obj = wc_get_product($product_id);
            if (!$p_obj) {
                wp_send_json_error(['message' => 'Producto no encontrado.']);
                return;
            }

            // Validar si la venta está deshabilitada o el producto no es comprable
            if (get_post_meta($product_id, '_prontera_disable_sale', true) === 'yes' || !$p_obj->is_purchasable()) {
                wp_send_json_error(['message' => 'Este producto no está disponible para la venta en este momento.']);
                return;
            }

            // Validar stock general
            if (!$p_obj->is_in_stock()) {
                wp_send_json_error(['message' => 'Lo sentimos, este producto se encuentra actualmente sin stock.']);
                return;
            }

            if ($p_obj->is_type('variable') && !$variation_id) {
                $vars = $p_obj->get_available_variations();
                if (!empty($vars[0]['variation_id'])) {
                    $variation_id = $vars[0]['variation_id'];
                    $variation = $vars[0]['attributes'] ?? [];
                }
            }

            // Si se seleccionó variación, validar stock de la variación
            if ($variation_id > 0) {
                $var_obj = wc_get_product($variation_id);
                if ($var_obj && !$var_obj->is_in_stock()) {
                    wp_send_json_error(['message' => 'Lo sentimos, la opción seleccionada no cuenta con stock disponible.']);
                    return;
                }
            }

            $added = WC()->cart->add_to_cart($product_id, $quantity, $variation_id, $variation);
            if ($added) {
                if (WC()->session && !WC()->session->has_session()) {
                    WC()->session->set_customer_session_cookie(true);
                }
                $html = self::render_side_cart_html();
                $cart_count = WC()->cart->get_cart_contents_count();
                wp_send_json_success([
                    'html' => $html,
                    'cart_count' => $cart_count
                ]);
            } else {
                wp_send_json_error(['message' => 'No se pudo añadir al carrito. Verifica las opciones seleccionadas o el stock disponible.']);
            }
        } else {
            wp_send_json_error(['message' => 'Producto no válido.']);
        }
    }

    public static function ajax_get_side_cart() {
        if (!headers_sent()) {
            header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
            header('Pragma: no-cache');
            header('Expires: Wed, 11 Jan 1984 05:00:00 GMT');
            header('CDN-Cache-Control: no-store');
            header('Cloudflare-CDN-Cache-Control: no-store');
        }
        $cart_count = (function_exists('WC') && WC()->cart) ? WC()->cart->get_cart_contents_count() : 0;
        $html       = self::render_side_cart_html();

        wp_send_json_success([
            'html'       => $html,
            'cart_count' => $cart_count,
        ]);
    }

    /**
     * AJAX handler to return complete product data JSON for SPA Single Product View.
     */
    public static function ajax_get_product_detail() {
        $product_id = isset($_POST['product_id']) ? intval($_POST['product_id']) : (isset($_GET['product_id']) ? intval($_GET['product_id']) : 0);
        if (!$product_id) {
            wp_send_json_error(['message' => 'ID de producto inválido']);
        }

        $product = wc_get_product($product_id);
        if (!$product) {
            wp_send_json_error(['message' => 'Producto no encontrado']);
        }

        if (isset($_POST['is_wholesale'])) {
            $is_wholesale = !empty($_POST['is_wholesale']) && $_POST['is_wholesale'] !== '0' && $_POST['is_wholesale'] !== 'false';
        } elseif (isset($_GET['is_wholesale'])) {
            $is_wholesale = !empty($_GET['is_wholesale']) && $_GET['is_wholesale'] !== '0' && $_GET['is_wholesale'] !== 'false';
        } else {
            $is_wholesale = self::is_wholesale_mode();
        }

        $transient_key = 'koux_pdetail_' . $product_id . '_' . ($is_wholesale ? '1' : '0');
        if (empty($_POST['nocache'])) {
            $cached_data = get_transient($transient_key);
            if ($cached_data && is_array($cached_data)) {
                while (ob_get_level() > 0) {
                    ob_end_clean();
                }
                if (!headers_sent()) {
                    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
                    header('Pragma: no-cache');
                    header('Expires: Wed, 11 Jan 1984 05:00:00 GMT');
                    header('CDN-Cache-Control: no-store');
                    header('Cloudflare-CDN-Cache-Control: no-store');
                }
                wp_send_json_success($cached_data);
                return;
            }
        }

        $plugin_opts = get_option('koux_wc_sync_options', get_option('koux_price_sync_options', []));
        $pricing = self::calculate_pricing($product, $plugin_opts, $is_wholesale);

        // Galería de imágenes
        $gallery = [];
        $main_img_id = $product->get_image_id();
        if ($main_img_id) {
            $gallery[] = [
                'id'     => $main_img_id,
                'url'    => wp_get_attachment_image_url($main_img_id, 'full'),
                'thumb'  => wp_get_attachment_image_url($main_img_id, 'woocommerce_single'),
                'srcset' => wp_get_attachment_image_srcset($main_img_id, 'full'),
                'alt'    => esc_attr($product->get_name()),
            ];
        }
        $gallery_ids = $product->get_gallery_image_ids();
        if (!empty($gallery_ids)) {
            foreach ($gallery_ids as $g_id) {
                $gallery[] = [
                    'id'     => $g_id,
                    'url'    => wp_get_attachment_image_url($g_id, 'full'),
                    'thumb'  => wp_get_attachment_image_url($g_id, 'woocommerce_single'),
                    'srcset' => wp_get_attachment_image_srcset($g_id, 'full'),
                    'alt'    => esc_attr($product->get_name()),
                ];
            }
        }
        if (empty($gallery)) {
            $placeholder = wc_placeholder_img_src('full');
            $gallery[] = [
                'id'     => 0,
                'url'    => $placeholder,
                'thumb'  => $placeholder,
                'srcset' => '',
                'alt'    => esc_attr($product->get_name()),
            ];
        }

        // Variaciones y Atributos (Talles / Colores)
        $is_variable = $product->is_type('variable');
        $attributes = [];
        $variations_json = [];

        if ($is_variable) {
            $get_variations = $product->get_available_variations();
            foreach ($get_variations as $var) {
                $var_obj = wc_get_product($var['variation_id']);
                $var_pricing = $var_obj ? self::calculate_pricing($var_obj, $plugin_opts, $is_wholesale) : $pricing;
                $variations_json[] = [
                    'variation_id' => $var['variation_id'],
                    'attributes'   => $var['attributes'],
                    'is_in_stock'  => $var['is_in_stock'],
                    'price_html'   => $var['price_html'],
                    'pricing'      => $var_pricing,
                    'image'        => [
                        'url'    => $var['image']['url'] ?? '',
                        'thumb'  => $var['image']['thumb_src'] ?? ($var['image']['url'] ?? ''),
                        'srcset' => $var['image']['srcset'] ?? '',
                    ],
                ];
            }

            $raw_attributes = $product->get_variation_attributes();
            foreach ($raw_attributes as $attr_name => $options) {
                $tax_obj = taxonomy_exists($attr_name) ? get_taxonomy($attr_name) : null;
                $label = $tax_obj ? $tax_obj->labels->singular_name : wc_attribute_label($attr_name);
                
                $terms_data = [];
                foreach ($options as $opt) {
                    if (taxonomy_exists($attr_name)) {
                        $t = get_term_by('slug', $opt, $attr_name);
                        $terms_data[] = [
                            'slug' => $opt,
                            'name' => $t ? $t->name : $opt,
                        ];
                    } else {
                        $terms_data[] = [
                            'slug' => $opt,
                            'name' => $opt,
                        ];
                    }
                }
                
                $attributes[] = [
                    'name'     => $attr_name,
                    'taxonomy' => $attr_name,
                    'label'    => $label,
                    'options'  => $terms_data,
                ];
            }
        }

        // Guía de Talles URL / Preset (HTML, Imagen o "none" por categoría)
        $size_chart_url = '';
        $cats = wp_get_post_terms($product_id, 'product_cat', ['fields' => 'ids']);
        if (!empty($cats)) {
            $sc_map = get_option('koux_size_chart_category_map', []);
            $spa_opts = get_option('prontera_spa_options', []);
            $spa_urls = $spa_opts['size_chart_urls'] ?? [];

            $explicit_found = false;
            foreach ($cats as $cat_id) {
                $val = '';
                if (isset($sc_map[$cat_id])) {
                    $val = trim($sc_map[$cat_id]);
                } elseif (isset($spa_urls[$cat_id])) {
                    $val = trim($spa_urls[$cat_id]);
                }

                if ($val !== '') {
                    $explicit_found = true;
                    if ($val !== 'none') {
                        $size_chart_url = $val;
                    }
                    break;
                }
            }

            // Automatic fallback based on category slug/name ONLY IF no explicit setting was found
            if (!$explicit_found && empty($size_chart_url)) {
                foreach ($cats as $cat_id) {
                    $term = get_term($cat_id, 'product_cat');
                    if ($term && !is_wp_error($term)) {
                        $slug = strtolower($term->slug);
                        $name = strtolower($term->name);
                        if (strpos($slug, 'femenin') !== false || strpos($name, 'femenin') !== false ||
                            strpos($slug, 'ramona') !== false || strpos($name, 'ramona') !== false ||
                            strpos($slug, 'mujer') !== false || strpos($name, 'mujer') !== false) {
                            $size_chart_url = 'html_ramona';
                            break;
                        } elseif (strpos($slug, 'pantalon') !== false || strpos($name, 'pantalon') !== false ||
                            strpos($slug, 'jean') !== false || strpos($name, 'jean') !== false ||
                            strpos($slug, 'cargo') !== false || strpos($name, 'cargo') !== false ||
                            strpos($slug, 'bermuda') !== false || strpos($name, 'bermuda') !== false ||
                            strpos($slug, 'short') !== false || strpos($name, 'short') !== false ||
                            strpos($slug, 'remera') !== false || strpos($name, 'remera') !== false ||
                            strpos($slug, 'buzo') !== false || strpos($name, 'buzo') !== false ||
                            strpos($slug, 'campera') !== false || strpos($name, 'campera') !== false ||
                            strpos($slug, 'hoodie') !== false || strpos($name, 'hoodie') !== false ||
                            strpos($slug, 'sweater') !== false || strpos($name, 'sweater') !== false ||
                            strpos($slug, 'chomba') !== false || strpos($name, 'chomba') !== false ||
                            strpos($slug, 'masculin') !== false || strpos($name, 'masculin') !== false ||
                            strpos($slug, 'hombre') !== false || strpos($name, 'hombre') !== false) {
                            $size_chart_url = 'html_masculino';
                            break;
                        }
                    }
                }
            }
        }

        // Contenido / Descripción procesada con shortcodes (RevSlider)
        $raw_content = $product->get_description();
        $content_rendered = do_shortcode($raw_content);
        // Limpiar shortcodes residuales de page builders (Visual Composer / WPBakery / etc) que no están activos
        $content_rendered = preg_replace('/\[\/?vc_[^\]]*\]/', '', $content_rendered);
        $content_rendered = trim($content_rendered);

        $opts             = self::get_options();
        $is_inmediata     = (get_post_meta($product_id, '_prontera_entrega_inmediata', true) === 'yes');
        $is_sale_disabled = (get_post_meta($product_id, '_prontera_disable_sale', true) === 'yes') || !$product->is_purchasable();
        $is_in_stock      = $product->is_in_stock();
        $stock_status     = $product->get_stock_status();

        $payload = [
            'id'                  => $product->get_id(),
            'name'                => $product->get_name(),
            'slug'                => $product->get_slug(),
            'permalink'           => get_permalink($product->get_id()),
            'pricing'             => $pricing,
            'gallery'             => $gallery,
            'video'               => [
                'mp4'  => (string) get_post_meta($product->get_id(), '_prontera_video_url', true),
                'webm' => (string) get_post_meta($product->get_id(), '_prontera_video_webm_url', true),
            ],
            'is_variable'         => $is_variable,
            'attributes'          => $attributes,
            'variations'          => $variations_json,
            'size_chart_url'      => $size_chart_url,
            'short_description'   => apply_filters('woocommerce_short_description', $product->get_short_description()),
            'content_html'        => $content_rendered,
            'category_name'       => !empty($cats) ? get_term_field('name', $cats[0], 'product_cat') : '',
            'add_to_cart_url'     => esc_url($product->add_to_cart_url()),
            'is_entrega_inmediata'=> $is_inmediata,
            'is_in_stock'         => $is_in_stock,
            'stock_status'        => $stock_status,
            'is_sale_disabled'    => $is_sale_disabled,
            'is_purchasable'      => $product->is_purchasable() && !$is_sale_disabled,
            'badge_inmediata_text'=> !empty($opts['catalogo_beta_badge_inmediata_text']) ? $opts['catalogo_beta_badge_inmediata_text'] : 'Entrega Inmediata',
            'badge_inmediata_bg'  => !empty($opts['catalogo_beta_badge_inmediata_bg']) ? $opts['catalogo_beta_badge_inmediata_bg'] : '#10b981',
            'badge_inmediata_color'=> !empty($opts['catalogo_beta_badge_inmediata_color']) ? $opts['catalogo_beta_badge_inmediata_color'] : '#ffffff',
        ];

        set_transient($transient_key, $payload, 5 * MINUTE_IN_SECONDS);

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        if (!headers_sent()) {
            header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
            header('Pragma: no-cache');
            header('Expires: Wed, 11 Jan 1984 05:00:00 GMT');
            header('CDN-Cache-Control: no-store');
            header('Cloudflare-CDN-Cache-Control: no-store');
        }

        wp_send_json_success($payload);
    }

    public static function add_to_cart_fragments($fragments) {
        $cart_count = (function_exists('WC') && WC()->cart) ? WC()->cart->get_cart_contents_count() : 0;
        $badge_html = '<span class="cb-cart-badge">' . esc_html($cart_count) . '</span>';
        if ($cart_count <= 0) {
            $badge_html = '';
        }
        $fragments['.cb-cart-badge'] = $badge_html;
        $fragments['#cb-side-cart-inner'] = '<div id="cb-side-cart-inner">' . self::render_side_cart_html() . '</div>';
        return $fragments;
    }

    // ═══════════════════════════════════════════════════════════
    //  WOOCOMMERCE PRODUCT META: ENTREGA INMEDIATA & VENTA
    // ═══════════════════════════════════════════════════════════

    /**
     * Campos personalizados en la pestaña General de la edición de producto.
     */
    public static function product_options_general_custom_fields() {
        echo '<div class="options_group show_if_simple show_if_variable" style="border-top: 1px solid #ddd; padding-top: 10px; margin-top: 10px;">';
        
        woocommerce_wp_checkbox([
            'id'          => '_prontera_entrega_inmediata',
            'label'       => __('Entrega Inmediata', 'prontera'),
            'description' => __('Marcar este producto para despacho / entrega inmediata (muestra badge destacado en catálogo y ficha).', 'prontera'),
            'desc_tip'    => false,
        ]);

        woocommerce_wp_checkbox([
            'id'          => '_prontera_disable_sale',
            'label'       => __('🚫 Deshabilitar Venta', 'prontera'),
            'description' => __('Mantiene el producto visible en el catálogo pero desactiva la compra (muestra "No disponible para venta" y bloquea añadir al carrito).', 'prontera'),
            'desc_tip'    => false,
        ]);

        woocommerce_wp_text_input([
            'id'          => '_prontera_video_url',
            'label'       => __('🎬 Video catálogo (MP4)', 'prontera'),
            'description' => __('URL de un MP4 H.264 corto (3-6 s, sin audio, ~540x720, <1 MB). Opcional: si está vacío se muestra solo la imagen.', 'prontera'),
            'desc_tip'    => true,
            'type'        => 'url',
        ]);
        woocommerce_wp_text_input([
            'id'          => '_prontera_video_webm_url',
            'label'       => __('🎬 Video catálogo (WebM, opcional)', 'prontera'),
            'description' => __('Alternativa VP9 más liviana (opcional).', 'prontera'),
            'desc_tip'    => true,
            'type'        => 'url',
        ]);

        echo '</div>';
    }

    /**
     * Guarda los metadatos de producto al guardar en WP Admin.
     */
    public static function save_product_custom_fields($post_id) {
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;
        if (!current_user_can('edit_post', $post_id)) return;

        $inmediata = isset($_POST['_prontera_entrega_inmediata']) ? 'yes' : 'no';
        update_post_meta($post_id, '_prontera_entrega_inmediata', $inmediata);

        $disabled = isset($_POST['_prontera_disable_sale']) ? 'yes' : 'no';
        update_post_meta($post_id, '_prontera_disable_sale', $disabled);

        foreach (['_prontera_video_url', '_prontera_video_webm_url'] as $vk) {
            $vv = isset($_POST[$vk]) ? esc_url_raw(wp_unslash($_POST[$vk])) : '';
            if ($vv !== '') update_post_meta($post_id, $vk, $vv); else delete_post_meta($post_id, $vk);
        }

        delete_transient('koux_pdetail_' . $post_id . '_0');
        delete_transient('koux_pdetail_' . $post_id . '_1');

        // Los listados (página 1 por categoría) llevan el HTML de las tarjetas: invalidar.
        global $wpdb;
        $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_koux\\_cat\\_p1\\_%' OR option_name LIKE '\\_transient\\_timeout\\_koux\\_cat\\_p1\\_%'");
    }

    /**
     * Campos en Edición Rápida (Quick Edit).
     */
    public static function quick_edit_custom_fields() {
        ?>
        <fieldset class="inline-edit-col-right" style="margin-top: 8px;">
            <div class="inline-edit-col">
                <span class="title" style="font-weight:700; color:#c9a84c;">Prontera SPA</span>
                <div class="inline-edit-group wp-clearfix">
                    <label class="alignleft" style="margin-bottom:6px; cursor:pointer;">
                        <input type="checkbox" name="_prontera_entrega_inmediata" value="yes">
                        <span class="checkbox-title">Entrega Inmediata</span>
                    </label>
                </div>
                <div class="inline-edit-group wp-clearfix">
                    <label class="alignleft" style="cursor:pointer;">
                        <input type="checkbox" name="_prontera_disable_sale" value="yes">
                        <span class="checkbox-title">🚫 Deshabilitar Venta (Solo exhibición)</span>
                    </label>
                </div>
            </div>
        </fieldset>
        <?php
    }

    /**
     * Campos en Edición Masiva (Bulk Edit).
     */
    public static function bulk_edit_custom_fields() {
        ?>
        <div class="inline-edit-col" style="margin-top:8px;">
            <span class="title" style="font-weight:700; color:#c9a84c;">Prontera SPA</span>
            <div class="inline-edit-group wp-clearfix" style="margin-bottom:6px;">
                <label class="alignleft">
                    <span class="title" style="width:130px; display:inline-block;">Entrega Inmediata:</span>
                    <select name="_prontera_entrega_inmediata_bulk">
                        <option value="">— Sin cambios —</option>
                        <option value="yes">Activar (ON)</option>
                        <option value="no">Desactivar (OFF)</option>
                    </select>
                </label>
            </div>
            <div class="inline-edit-group wp-clearfix">
                <label class="alignleft">
                    <span class="title" style="width:130px; display:inline-block;">🚫 Deshabilitar Venta:</span>
                    <select name="_prontera_disable_sale_bulk">
                        <option value="">— Sin cambios —</option>
                        <option value="yes">Deshabilitar venta (ON)</option>
                        <option value="no">Habilitar venta (OFF)</option>
                    </select>
                </label>
            </div>
        </div>
        <?php
    }

    /**
     * Guarda los valores de Quick Edit y Bulk Edit.
     */
    public static function save_quick_bulk_edit_fields($product) {
        $product_id = is_numeric($product) ? intval($product) : (is_object($product) && method_exists($product, 'get_id') ? $product->get_id() : 0);
        if (!$product_id) return;

        // Quick Edit individual
        if (isset($_POST['_inline_edit']) || isset($_POST['_prontera_entrega_inmediata'])) {
            $val = !empty($_POST['_prontera_entrega_inmediata']) ? 'yes' : 'no';
            update_post_meta($product_id, '_prontera_entrega_inmediata', $val);
        }
        if (isset($_POST['_inline_edit']) || isset($_POST['_prontera_disable_sale'])) {
            $val = !empty($_POST['_prontera_disable_sale']) ? 'yes' : 'no';
            update_post_meta($product_id, '_prontera_disable_sale', $val);
        }

        // Bulk Edit masivo
        if (!empty($_REQUEST['_prontera_entrega_inmediata_bulk'])) {
            $val = $_REQUEST['_prontera_entrega_inmediata_bulk'] === 'yes' ? 'yes' : 'no';
            update_post_meta($product_id, '_prontera_entrega_inmediata', $val);
        }
        if (!empty($_REQUEST['_prontera_disable_sale_bulk'])) {
            $val = $_REQUEST['_prontera_disable_sale_bulk'] === 'yes' ? 'yes' : 'no';
            update_post_meta($product_id, '_prontera_disable_sale', $val);
        }

        delete_transient('koux_pdetail_' . $product_id . '_0');
        delete_transient('koux_pdetail_' . $product_id . '_1');
    }

    /**
     * JS para sincronizar el estado de los checkboxes en el modal de Quick Edit.
     */
    public static function enqueue_admin_product_scripts($hook) {
        if ($hook === 'edit.php' && isset($_GET['post_type']) && $_GET['post_type'] === 'product') {
            ?>
            <script>
            jQuery(function($) {
                $(document).on('click', '.editinline', function() {
                    var $row = $(this).closest('tr');
                    var id = $row.attr('id').replace('post-', '');
                    var $editRow = $('#edit-' + id);
                    var isImm = $row.find('.prontera-quick-inmediata').val() === 'yes';
                    var isDis = $row.find('.prontera-quick-disable-sale').val() === 'yes';
                    $editRow.find('input[name="_prontera_entrega_inmediata"]').prop('checked', isImm);
                    $editRow.find('input[name="_prontera_disable_sale"]').prop('checked', isDis);
                });
            });
            </script>
            <?php
        }
    }

    /**
     * Añade columna de badges Prontera SPA en la lista de productos de WooCommerce.
     */
    public static function add_product_admin_columns($columns) {
        $new = [];
        foreach ($columns as $key => $val) {
            $new[$key] = $val;
            if ($key === 'name') {
                $new['prontera_spa_badges'] = __('Prontera SPA', 'prontera');
            }
        }
        return $new;
    }

    /**
     * Renderiza el contenido de la columna de badges Prontera SPA en la lista de productos.
     */
    public static function render_product_admin_column($column, $post_id) {
        if ($column === 'prontera_spa_badges') {
            $is_imm = get_post_meta($post_id, '_prontera_entrega_inmediata', true) === 'yes';
            $is_dis = get_post_meta($post_id, '_prontera_disable_sale', true) === 'yes';

            echo '<div style="display:flex; flex-direction:column; gap:4px; font-size:11px;">';
            if ($is_imm) {
                echo '<span style="background:#10b981; color:#fff; padding:2px 6px; border-radius:4px; font-weight:600; display:inline-block; width:fit-content;">Inmediata</span>';
            }
            if ($is_dis) {
                echo '<span style="background:#ef4444; color:#fff; padding:2px 6px; border-radius:4px; font-weight:600; display:inline-block; width:fit-content;">🚫 Venta pausada</span>';
            }
            if (!$is_imm && !$is_dis) {
                echo '<span style="color:#888;">—</span>';
            }
            echo '<input type="hidden" class="prontera-quick-inmediata" value="' . ($is_imm ? 'yes' : 'no') . '">';
            echo '<input type="hidden" class="prontera-quick-disable-sale" value="' . ($is_dis ? 'yes' : 'no') . '">';
            echo '</div>';
        }
    }

    /**
     * Filtro para deshabilitar compra nativa en WooCommerce si _prontera_disable_sale está activo.
     */
    public static function filter_is_purchasable($is_purchasable, $product) {
        if (!$is_purchasable) {
            return false;
        }
        $product_id = is_object($product) ? $product->get_id() : intval($product);
        if ($product_id) {
            if (get_post_meta($product_id, '_prontera_disable_sale', true) === 'yes') {
                return false;
            }
            if (is_object($product) && $product->is_type('variation')) {
                $parent_id = $product->get_parent_id();
                if ($parent_id && get_post_meta($parent_id, '_prontera_disable_sale', true) === 'yes') {
                    return false;
                }
            }
        }
        return $is_purchasable;
    }

    // ═══════════════════════════════════════════════════════════
    //  ADMIN TAB RENDER
    // ═══════════════════════════════════════════════════════════

    /**
     * ═══════════════════════════════════════════════════════════════════════════
     *  POLÍTICA DE DESARROLLO DE AJUSTES (VISUAL INTERFACE GUIDELINES)
     * ═══════════════════════════════════════════════════════════════════════════
     *  IMPORTANTE PARA FUTURAS FEATURES Y MODIFICACIONES:
     *  Toda nueva opción visual o de comportamiento agregada al Catálogo Beta DEBE:
     *   1. Estar expuesta en default_options() y sanitizada en sanitize_into().
     *   2. Implementarse en render_settings_tab() mediante TARJETAS VISUALES 
     *      CLICKEABLES (.cb-vcard) o Sliders con mini-previsualización contextual,
     *      EVITANDO menús desplegables <select> abstractos.
     *   3. Actualizar la función JS updateCBPreview() para inyectar su variable
     *      CSS o reflejar su efecto en tiempo real dentro del Device Simulator 2.0.
     * ═══════════════════════════════════════════════════════════════════════════
     */
    public static function render_settings_tab($opts, $target_category = null) {
        $d = wp_parse_args($opts, self::default_options());
        $form_url = admin_url('options.php');

        $categories_for_order = [];
        if (taxonomy_exists('product_cat')) {
            $cat_terms = get_terms([
                'taxonomy'   => 'product_cat',
                'hide_empty' => false,
                'orderby'    => 'name',
                'order'      => 'ASC',
                'exclude'    => [get_option('default_product_cat')],
            ]);
            if (!is_wp_error($cat_terms) && !empty($cat_terms)) {
                $categories_for_order = $cat_terms;
            }
        }

        $raw_all_products = function_exists('wc_get_products') ? wc_get_products([
            'status'   => 'publish',
            'limit'    => -1,
            'orderby'  => 'menu_order title',
            'order'    => 'ASC',
            'return'   => 'objects',
        ]) : [];

        $products_js_data = [];
        if (!empty($raw_all_products) && is_array($raw_all_products)) {
            foreach ($raw_all_products as $p) {
                if (!is_object($p)) continue;
                $p_id    = $p->get_id();
                $img_id  = $p->get_image_id();
                $img_src = $img_id ? wp_get_attachment_image_url($img_id, 'thumbnail') : '';
                $cats    = wp_get_post_terms($p_id, 'product_cat', ['fields' => 'slugs']);
                if (is_wp_error($cats)) $cats = [];

                $is_imm  = (get_post_meta($p_id, '_prontera_entrega_inmediata', true) === 'yes');
                $is_dis  = (get_post_meta($p_id, '_prontera_disable_sale', true) === 'yes') || (method_exists($p, 'is_purchasable') && !$p->is_purchasable());
                $is_out  = method_exists($p, 'is_in_stock') ? !$p->is_in_stock() : false;

                $products_js_data[] = [
                    'id'              => $p_id,
                    'title'           => $p->get_name(),
                    'image'           => $img_src,
                    'price_formatted' => method_exists($p, 'get_price_html') ? wp_strip_all_tags($p->get_price_html()) : '',
                    'categories'      => $cats,
                    'menu_order'      => method_exists($p, 'get_menu_order') ? $p->get_menu_order() : 0,
                    'is_inmediata'    => $is_imm,
                    'is_sale_disabled'=> $is_dis,
                    'is_out_of_stock' => $is_out,
                ];
            }
        }
        $custom_product_orders = $d['catalogo_beta_product_order'] ?? [];

        $fonts = [
            'Inter'             => 'Inter',
            'Outfit'            => 'Outfit',
            'Space Grotesk'     => 'Space Grotesk',
            'Roboto'            => 'Roboto',
            'DM Sans'           => 'DM Sans',
            'Plus Jakarta Sans' => 'Plus Jakarta Sans',
            'Montserrat'        => 'Montserrat',
        ];
        ?>
        <style>
        /* Modo Oscuro Global en WP Admin para la pestaña Catálogo — Rampa grafito unificada */
        body.wp-admin,
        #wpbody,
        #wpbody-content,
        #wpcontent,
        #wpwrap {
            background-color: #09090b !important;
            color: #f4f4f5 !important;
        }

        #wpbody-content .wrap > h1 {
            color: #f4f4f5 !important;
            font-weight: 600 !important;
            letter-spacing: -0.01em;
        }

        .nav-tab-wrapper {
            border-bottom: 1px solid rgba(255,255,255,0.08) !important;
            margin-bottom: 20px !important;
        }
        .nav-tab {
            background: #18181b !important;
            border-color: rgba(255,255,255,0.08) !important;
            color: #a1a1aa !important;
            border-top-left-radius: 8px !important;
            border-top-right-radius: 8px !important;
            transition: background-color 0.15s ease, color 0.15s ease !important;
        }
        .nav-tab:hover {
            background: #27272a !important;
            color: #f4f4f5 !important;
        }
        .nav-tab-active,
        .nav-tab-active:hover {
            background: #09090b !important;
            border-color: rgba(255,255,255,0.12) rgba(255,255,255,0.12) #09090b !important;
            color: #f4f4f5 !important;
            font-weight: 600 !important;
        }

        .cb-admin-wrap { max-width: 100% !important; width: 100% !important; margin-top: 12px; font-family: Inter, ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; color: #f4f4f5; }
        .cb-admin-section { background: #18181b; border: 1px solid rgba(255,255,255,0.08); border-radius: 12px; padding: 20px; margin-bottom: 20px; }
        .cb-admin-section h3 { color: #f4f4f5; margin: 0 0 16px; font-size: 14px; font-weight: 600; letter-spacing: 0; display: flex; align-items: center; justify-content: space-between; gap: 12px; border-bottom: 1px solid rgba(255,255,255,0.08); padding-bottom: 12px; }
        .cb-admin-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap: 16px; }
        .cb-admin-field { display: flex; flex-direction: column; gap: 4px; }
        .cb-admin-field label { color: #a1a1aa; font-size: 12px; font-weight: 500; letter-spacing: 0; }
        .cb-admin-field input[type="text"],
        .cb-admin-field input[type="number"],
        .cb-admin-field input[type="url"],
        .cb-admin-field select { background: var(--pn-bg-raised, #232325) !important; border: 1px solid var(--pn-border-strong, rgba(237,237,237,0.14)) !important; border-radius: 8px !important; color: var(--pn-text, #ededed) !important; padding: 8px 12px !important; font-size: 13px !important; width: 100% !important; transition: border-color 140ms ease, box-shadow 140ms ease !important; }
        .cb-admin-field input[type="text"]:focus,
        .cb-admin-field input[type="number"]:focus,
        .cb-admin-field input[type="url"]:focus,
        .cb-admin-field select:focus { border-color: var(--pn-accent-border, rgba(212,175,90,0.36)) !important; outline: none !important; box-shadow: 0 0 0 2px rgba(212, 175, 90, 0.2) !important; }
        .cb-admin-field input[type="range"] { width: 100%; accent-color: var(--pn-accent, #d4af5a); cursor: pointer; }
        .cb-admin-field .cb-range-val { color: var(--pn-accent, #d4af5a); font-size: 12px; font-weight: 500; text-align: right; font-variant-numeric: tabular-nums; }
        .cb-color-row { display: flex; align-items: center; gap: 8px; }
        .cb-color-row input[type="color"] { width: 36px; height: 34px; border-radius: 6px; border: 1px solid #4b5563; background: #374151; cursor: pointer; padding: 2px; }
        .cb-color-row input[type="text"] { flex: 1; }
        .cb-toggle-row { display: flex; align-items: center; gap: 10px; }
        .cb-toggle { position: relative; width: 40px; height: 22px; flex-shrink: 0; }
        .cb-toggle input { opacity: 0; width: 0; height: 0; }
        .cb-toggle-slider { position: absolute; inset: 0; border-radius: 9999px; background: #4b5563; cursor: pointer; transition: background 0.15s; }
        .cb-toggle-slider::before { content: ''; position: absolute; left: 3px; top: 3px; width: 16px; height: 16px; border-radius: 50%; background: #ffffff; transition: transform 0.15s; }
        .cb-toggle input:checked + .cb-toggle-slider { background: #2563eb; }
        .cb-toggle input:checked + .cb-toggle-slider::before { transform: translateX(18px); }
        .cb-toggle-label { color: #e5e7eb; font-size: 13px; font-weight: 500; cursor: pointer; }
        
        .cb-save-btn { background: #2563eb !important; color: #ffffff !important; border: 1px solid #1d4ed8 !important; border-radius: 6px !important; padding: 8px 20px !important; font-size: 13px !important; font-weight: 600 !important; cursor: pointer !important; transition: background 0.15s !important; display: inline-flex; align-items: center; gap: 6px; box-shadow: 0 1px 2px rgba(0,0,0,0.05); }
        .cb-save-btn:hover { background: #1d4ed8 !important; }
        .cb-admin-url { color: #60a5fa; text-decoration: none; font-weight: 500; }
        .cb-admin-url:hover { text-decoration: underline; color: #93c5fd; }

        /* Barra Sticky Superior de Control y Buscador */
        .cb-sticky-toolbar { position: sticky; top: 32px; z-index: 100; background: #18181b; border: 1px solid rgba(255,255,255,0.08); border-radius: 12px; padding: 12px 16px; margin-bottom: 20px; display: flex; flex-direction: column; gap: 12px; }
        .cb-search-wrapper { position: relative; flex: 1; min-width: 200px; max-width: 400px; }
        .cb-search-icon { position: absolute; left: 12px; top: 50%; transform: translateY(-50%); color: #a1a1aa; font-size: 13px; pointer-events: none; }
        .cb-search-input { background: #27272a !important; border: 1px solid rgba(255,255,255,0.1) !important; border-radius: 8px !important; color: #f4f4f5 !important; padding: 8px 12px 8px 36px !important; font-size: 13px !important; width: 100% !important; transition: border-color 0.15s !important; }
        .cb-search-input:focus { border-color: #3b82f6 !important; box-shadow: 0 0 0 2px rgba(59, 130, 246, 0.2) !important; outline: none !important; }
        .cb-search-clear { position: absolute; right: 10px; top: 50%; transform: translateY(-50%); background: none; border: none; color: #a1a1aa; cursor: pointer; font-size: 13px; display: none; }
        
        .cb-subnav-pills { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 4px; padding-top: 12px; border-top: 1px solid rgba(255,255,255,0.08); width: 100%; }
        .cb-subnav-pill { background: #09090b; border: 1px solid rgba(255,255,255,0.08); color: #a1a1aa; border-radius: 6px; padding: 6px 12px; font-size: 12px; font-weight: 500; cursor: pointer; transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease; user-select: none; text-align: center; display: inline-flex; align-items: center; gap: 6px; white-space: nowrap; }
        .cb-subnav-pill:hover { background: #27272a; color: #f4f4f5; }
        .cb-subnav-pill.active { background: #f4f4f5; color: #09090b; border-color: #f4f4f5; font-weight: 600; }

        .cb-admin-section.hidden-by-filter { display: none !important; }
        .cb-search-counter { font-size: 12px; color: #a1a1aa; font-weight: 500; display: none; }
        
        .cb-scope-badge { display: inline-flex; align-items: center; gap: 6px; background: #09090b; border: 1px solid rgba(255,255,255,0.08); color: #a1a1aa; font-size: 11px; font-weight: 500; padding: 4px 8px; border-radius: 6px; margin-left: auto; text-transform: none; letter-spacing: normal; }
        
        /* Device Segmentation Controls */
        .cb-device-switch-bar { display: flex; align-items: center; gap: 8px; background: #18181b; border: 1px solid rgba(255,255,255,0.08); border-radius: 8px; padding: 8px 12px; margin-bottom: 16px; flex-wrap: wrap; }
        .cb-device-switch-label { font-size: 12px; font-weight: 500; color: #a1a1aa; margin-right: 4px; display: inline-flex; align-items: center; gap: 6px; }
        .cb-device-tab-btn { background: #27272a; border: 1px solid rgba(255,255,255,0.08); color: #a1a1aa; padding: 6px 12px; border-radius: 6px; font-size: 12px; font-weight: 500; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease; user-select: none; }
        .cb-device-tab-btn:hover { background: #3f3f46; color: #f4f4f5; }
        .cb-device-tab-btn.active { background: #f4f4f5; color: #09090b; border-color: #f4f4f5; font-weight: 600; }

        .cb-device-card { background: #09090b; border: 1px solid rgba(255,255,255,0.08); border-radius: 8px; padding: 16px; margin-bottom: 16px; position: relative; transition: border-color 0.15s ease; }
        .cb-device-card--desktop { border-top: 2px solid rgba(255,255,255,0.2); }
        .cb-device-card--mobile { border-top: 2px solid rgba(255,255,255,0.2); }
        .cb-device-card--global { border-top: 2px solid rgba(255,255,255,0.12); }

        .cb-device-badge { display: inline-flex; align-items: center; gap: 6px; font-size: 11px; font-weight: 500; padding: 2px 8px; border-radius: 4px; }
        .cb-device-badge--desktop { background: rgba(255,255,255,0.06); color: #e4e4e7; border: 1px solid rgba(255,255,255,0.1); }
        .cb-device-badge--mobile { background: rgba(255,255,255,0.06); color: #e4e4e7; border: 1px solid rgba(255,255,255,0.1); }
        .cb-device-badge--global { background: rgba(255,255,255,0.04); color: #a1a1aa; border: 1px solid rgba(255,255,255,0.08); }

        /* Visual Cards Grid & Styles Flowbite */
        .cb-vgrid { display: grid; grid-template-columns: repeat(auto-fill, minmax(200px, 1fr)); gap: 12px; margin-top: 8px; }
        .cb-vgrid--2col { grid-template-columns: repeat(2, 1fr); }
        .cb-vgrid--3col { grid-template-columns: repeat(3, 1fr); }
        .cb-vgrid--4col { grid-template-columns: repeat(4, 1fr); }
        @media (max-width: 768px) { .cb-vgrid--2col, .cb-vgrid--3col, .cb-vgrid--4col { grid-template-columns: 1fr; } }
        
        .cb-vcard { position: relative; background: #111827; border: 1px solid #374151; border-radius: 8px; padding: 12px; cursor: pointer; transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease, transform 0.15s ease; display: flex; flex-direction: column; gap: 6px; user-select: none; }
        .cb-vcard:hover { border-color: #4b5563; background: #1f2937; }
        .cb-vcard.active { border-color: #3b82f6; background: rgba(37, 99, 235, 0.1); box-shadow: 0 0 0 1px #3b82f6; }
        .cb-vcard input[type="radio"] { display: none; }
        .cb-vcard-header { display: flex; align-items: center; gap: 8px; }
        .cb-vcard-icon { font-size: 16px; line-height: 1; }
        .cb-vcard-title { font-weight: 600; color: #f9fafb; font-size: 12px; flex: 1; }
        .cb-vcard-badge { font-size: 10px; background: #374151; color: #9ca3af; padding: 2px 6px; border-radius: 4px; }
        .cb-vcard.active .cb-vcard-badge { background: #1e3a8a; color: #93c5fd; font-weight: 700; }
        .cb-vcard-demo { margin-top: 6px; background: #111827; border: 1px solid #374151; border-radius: 6px; padding: 8px; font-size: 11px; color: #9ca3af; }

        /* Snippet Preview Boxes Flowbite */
        .cb-snippet-box { background: #111827; border: 1px solid #374151; border-radius: 8px; padding: 14px; margin-top: 16px; }
        .cb-snippet-header { font-size: 11px; font-weight: 700; color: #93c5fd; text-transform: uppercase; letter-spacing: 0.05em; margin-bottom: 10px; }
        .cb-snippet-preview { background: #030712; border: 1px solid #1f2937; border-radius: 6px; padding: 12px; }

        /* Simulator Frame & Device Styles */
        .cb-sim-outer { padding: 20px 12px; border-radius: 10px; display: flex; justify-content: center; overflow: hidden; background: #111827; border: 1px solid #374151; }
        .cb-sim-device { position: relative; background: #000; box-shadow: 0 10px 25px rgba(0,0,0,0.5); transition: width 0.3s cubic-bezier(0.25, 1, 0.5, 1), height 0.3s cubic-bezier(0.25, 1, 0.5, 1); margin: 0 auto; }
        .cb-sim-mode--mobile { width: 390px; height: 660px; border-radius: 32px; border: 8px solid #374151; }
        .cb-sim-mode--desktop { width: 100%; max-width: 780px; height: 560px; border-radius: 8px; border: 2px solid #374151; }
        .cb-sim-notch { display: none; }
        .cb-sim-mode--mobile .cb-sim-notch { display: block; position: absolute; top: 6px; left: 50%; transform: translateX(-50%); width: 90px; height: 18px; background: #374151; border-radius: 10px; z-index: 100; }
        .cb-sim-screen { width: 100%; height: 100%; background: var(--cb-bg, #0a0a0a); color: var(--cb-text, #fff); font-family: var(--cb-font, sans-serif); position: relative; overflow: hidden; display: flex; flex-direction: column; border-radius: inherit; }
        .cb-sim-header { height: 48px; background: var(--cb-header-bg, #0a0a0a); display: flex; align-items: center; padding: 0 12px; gap: 10px; z-index: 10; border-bottom: 1px solid rgba(255,255,255,0.06); flex-shrink: 0; }
        .cb-sim-logo { font-weight: 700; font-size: 13px; letter-spacing: 1px; }
        .cb-sim-cats { display: flex; gap: 4px; overflow-x: auto; scrollbar-width: none; }
        .cb-sim-pill { background: rgba(255,255,255,0.08); border: none; color: #fff; font-size: 10px; padding: 3px 8px; border-radius: 12px; white-space: nowrap; cursor: pointer; }
        .cb-sim-pill.active { background: var(--cb-accent, #c9a84c); color: #000; font-weight: 600; }
        .cb-sim-catalog { flex: 1; overflow-y: auto; scroll-snap-type: y mandatory; scroll-behavior: smooth; position: relative; }
        .cb-sim-row { scroll-snap-align: start; scroll-snap-stop: always; height: calc(((100% - 48px) / var(--cb-rows-mb, 1)) * var(--cb-peek-factor, 0.94)); max-height: calc(((100% - 48px) / var(--cb-rows-mb, 1)) * var(--cb-peek-factor, 0.94)); display: grid; grid-template-columns: repeat(var(--cb-cols-mb, 2), 1fr); grid-auto-rows: 1fr; gap: 6px; padding: 6px; align-items: stretch; box-sizing: border-box; overflow: hidden; }
        .cb-sim-mode--desktop .cb-sim-row { grid-template-columns: repeat(var(--cb-cols, 3), 1fr); height: calc(((100% - 48px) / var(--cb-rows-dt, 1)) * var(--cb-peek-factor, 0.94)); max-height: calc(((100% - 48px) / var(--cb-rows-dt, 1)) * var(--cb-peek-factor, 0.94)); }
        .cb-sim-card { background: var(--cb-card-bg, #141414); border-radius: var(--cb-radius, 10px); overflow: hidden; display: flex; flex-direction: column; position: relative; box-shadow: 0 4px 12px rgba(0,0,0,0.3); min-height: 0; height: 100%; }
        .cb-sim-arrow { position: absolute; bottom: 12px; left: 50%; transform: translateX(-50%); z-index: 20; cursor: pointer; background: #1f2937; border: 1px solid #374151; color: #f9fafb; padding: 5px 10px; border-radius: 6px; font-size: 10px; font-weight: 600; display: flex; align-items: center; gap: 4px; transition: opacity 0.3s ease; }
        .cb-sim-arrow.hidden { opacity: 0; pointer-events: none; }
        .cb-sim-progress { position: absolute; right: 6px; top: 50%; transform: translateY(-50%); display: flex; flex-direction: column; gap: 4px; z-index: 20; }
        .cb-sim-progress span { width: 3px; height: 3px; border-radius: 50%; background: rgba(255,255,255,0.3); }
        .cb-sim-progress span.active { background: var(--cb-accent, #c9a84c); transform: scale(1.4); }

        /* Estilos del Menú Interactivo de Ordenamiento de Productos */
        .cb-order-cat-btn { background: #111827; border: 1px solid #374151; color: #9ca3af; padding: 6px 14px; border-radius: 6px; font-size: 12px; font-weight: 500; cursor: pointer; transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease, transform 0.15s ease; user-select: none; }
        .cb-order-cat-btn:hover { background: #374151; color: #f9fafb; border-color: #4b5563; }
        .cb-order-cat-btn.active { background: #2563eb; color: #ffffff; border-color: #1d4ed8; font-weight: 600; }

        .cb-product-order-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(180px, 1fr)); gap: 14px; background: #111827; border: 1px solid #374151; border-radius: 8px; padding: 16px; min-height: 220px; }
        .cb-order-card { background: #1f2937; border: 1px solid #374151; border-radius: 8px; padding: 10px; position: relative; cursor: grab; transition: transform 0.15s ease, box-shadow 0.15s ease, border-color 0.15s ease; display: flex; flex-direction: column; gap: 8px; user-select: none; }
        .cb-order-card:active { cursor: grabbing; }
        .cb-order-card.dragging { opacity: 0.4; border-color: #3b82f6; transform: scale(0.96); }
        .cb-order-card.drag-over { border-color: #2563eb; outline: 2px solid #2563eb; transform: translateY(-2px); }

        .cb-order-card-badge { position: absolute; top: 6px; left: 6px; background: #2563eb; color: #ffffff; font-size: 10px; font-weight: 700; padding: 2px 7px; border-radius: 4px; z-index: 2; }
        .cb-order-card-drag-handle { position: absolute; top: 6px; right: 6px; color: #9ca3af; font-size: 14px; z-index: 2; cursor: grab; }

        .cb-order-card-img-frame { width: 100%; height: 120px; border-radius: 6px; overflow: hidden; background: #111827; display: flex; align-items: center; justify-content: center; }
        .cb-order-card-img-frame img { width: 100%; height: 100%; object-fit: cover; }

        .cb-order-card-title { font-size: 12px; font-weight: 600; color: #f9fafb; line-height: 1.3; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .cb-order-card-meta { display: flex; align-items: center; justify-content: space-between; font-size: 11px; }
        .cb-order-card-price { font-weight: 700; color: #34d399; }

        .cb-order-card-controls { display: flex; align-items: center; justify-content: space-between; gap: 3px; background: #111827; padding: 4px; border-radius: 6px; border: 1px solid #374151; margin-top: auto; }
        .cb-order-btn { background: #374151; border: 1px solid #4b5563; color: #d1d5db; font-size: 10px; font-weight: 600; padding: 4px 6px; border-radius: 4px; cursor: pointer; transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease, transform 0.15s ease; flex: 1; text-align: center; }
        .cb-order-btn:hover { background: #2563eb; color: #ffffff; border-color: #1d4ed8; }
        </style>

        <?php
        $active_category = !empty($target_category) ? $target_category : sanitize_text_field($_GET['tab'] ?? 'contenido');
        if (in_array($active_category, ['order', 'cards', 'layout', 'motion', 'home', 'catalogo', 'pricing', 'design', 'experiencia'], true)) {
            $active_category = 'contenido';
        }
        $is_header_tab = in_array($active_category, ['header', 'header_menus', 'header_estilos'], true);

        $is_sec_visible = function($cat, $sub = '') use ($active_category) {
            if ($active_category === 'header_menus') {
                return ($cat === 'header' && $sub === 'categories');
            }
            if ($active_category === 'header_estilos') {
                return ($cat === 'header' && $sub !== 'categories');
            }
            if ($active_category === 'body_estilos') {
                return ($cat === 'design' || ($cat === 'catalogo' && $sub === 'motion'));
            }
            if ($active_category === 'body_portada') {
                return ($cat === 'home');
            }
            if ($active_category === 'body_wc_catalogo') {
                return ($cat === 'catalogo' && $sub !== 'motion');
            }
            if ($active_category === 'body_wc_pricing') {
                return ($cat === 'pricing');
            }
            if ($active_category === 'contenido') {
                return in_array($cat, ['home', 'catalogo', 'pricing', 'design', 'experiencia'], true);
            }
            return ($active_category === $cat);
        };
        ?>
        <div class="cb-admin-wrap" data-active-category="<?php echo esc_attr($active_category); ?>">
            <form method="post" action="<?php echo esc_url($form_url); ?>" id="cb-admin-form">
                <?php settings_fields('prontera_spa'); ?>
                <input type="hidden" name="prontera_spa_options[_catalogo_form_submitted]" value="1">
                <input type="hidden" name="prontera_spa_options[_cb_active_category]" value="<?php echo esc_attr($active_category); ?>">
                <input type="hidden" name="prontera_spa_options[_cb_checkbox_fields]" id="cb-checkbox-fields-input" value="<?php echo esc_attr(implode(',', self::get_registered_checkboxes_by_category($active_category))); ?>">

                <!-- ─── Barra de Búsqueda y Navegación Interna ────────────────── -->
                <div class="cb-sticky-toolbar">
                    <div style="width: 100%; display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px;">
                        <div class="cb-search-wrapper">
                            <span class="cb-search-icon"><?php echo Prontera_Admin_UI::icon('search', 14); ?></span>
                            <input type="text" id="cb-admin-search" class="cb-search-input" placeholder="<?php
                                switch ($active_category) {
                                    case 'header_menus': echo 'Buscar en menús y páginas visibles'; break;
                                    case 'header_estilos':
                                    case 'header': echo 'Buscar en estilos del header, logo o botones'; break;
                                    case 'body_estilos': echo 'Buscar en tipografía, paleta o transiciones'; break;
                                    case 'body_portada': echo 'Buscar en portada y diapositivas'; break;
                                    case 'body_wc_catalogo': echo 'Buscar en orden, grilla, tarjetas o stock'; break;
                                    case 'body_wc_pricing': echo 'Buscar en precios, cuotas o animaciones'; break;
                                    case 'footer': echo 'Buscar en footer, redes, legales o WhatsApp'; break;
                                    default: echo 'Buscar ajustes en esta sección'; break;
                                }
                            ?>" oninput="filterCBAdminSearch(this.value)">
                            <button type="button" id="cb-search-clear" class="cb-search-clear" onclick="clearCBAdminSearch()" title="Limpiar búsqueda">&times;</button>
                        </div>
                        <span id="cb-search-counter" class="cb-search-counter"></span>
                        <button type="submit" class="cb-save-btn">
                            <?php echo Prontera_Admin_UI::icon('save', 14); ?> Guardar cambios
                        </button>
                    </div>

                    <?php if (!in_array($active_category, ['header_menus', 'body_portada', 'body_wc_pricing'], true)): ?>
                    <div class="pn-quick-nav-bar" style="margin: 4px 0 0 0; padding: 8px 12px; display: flex; align-items: center; gap: 6px; flex-wrap: wrap;">
                        <span style="font-size: 11.5px; font-weight: 500; color: var(--pn-text-3); margin-right: 4px;">Ir a:</span>
                        <?php if ($active_category === 'header_estilos' || $active_category === 'header'): ?>
                            <a href="#sec-header-layout" class="pn-quick-anchor-btn" onclick="jumpToCBSection('sec-header-layout', 'header'); return false;">Estilos y layout</a>
                            <a href="#sec-header-logo" class="pn-quick-anchor-btn" onclick="jumpToCBSection('sec-header-logo', 'logo'); return false;">Logo desplegado y plegado</a>
                            <?php if ($active_category === 'header'): ?>
                                <a href="#sec-header-categories" class="pn-quick-anchor-btn" onclick="jumpToCBSection('sec-header-categories', 'categories'); return false;">Menú y categorías</a>
                            <?php endif; ?>
                        <?php elseif ($active_category === 'body_estilos'): ?>
                            <a href="#sec-cat-design" class="pn-quick-anchor-btn" onclick="jumpToCBSection('sec-cat-design', 'typography'); return false;">Tipografía y radios</a>
                            <a href="#sec-cat-colors" class="pn-quick-anchor-btn" onclick="jumpToCBSection('sec-cat-colors', 'colors'); return false;">Paleta de colores</a>
                            <a href="#sec-cat-motion" class="pn-quick-anchor-btn" onclick="jumpToCBSection('sec-cat-motion', 'motion'); return false;">Transiciones y scroll</a>
                        <?php elseif ($active_category === 'body_wc_catalogo'): ?>
                            <a href="#sec-cat-order" class="pn-quick-anchor-btn" onclick="jumpToCBSection('sec-cat-order', 'order'); return false;">Orden de productos</a>
                            <a href="#sec-cat-layout" class="pn-quick-anchor-btn" onclick="jumpToCBSection('sec-cat-layout', 'layout'); return false;">Grilla y proporciones</a>
                            <a href="#sec-cat-cards" class="pn-quick-anchor-btn" onclick="jumpToCBSection('sec-cat-cards', 'cards'); return false;">Tarjetas</a>
                            <a href="#sec-cat-product" class="pn-quick-anchor-btn" onclick="jumpToCBSection('sec-cat-product', 'product'); return false;">Ficha SPA</a>
                            <a href="#sec-cat-hover" class="pn-quick-anchor-btn" onclick="jumpToCBSection('sec-cat-hover', 'cards'); return false;">Hover y galería</a>
                            <a href="#sec-cat-stock" class="pn-quick-anchor-btn" onclick="jumpToCBSection('sec-cat-stock', 'cards'); return false;">Stock y entrega inmediata</a>
                        <?php elseif ($active_category === 'footer'): ?>
                            <a href="#sec-footer-general" class="pn-quick-anchor-btn" onclick="jumpToCBSection('sec-footer-general', 'footer'); return false;">Estructura, redes y legales</a>
                            <a href="#sec-footer-contact" class="pn-quick-anchor-btn" onclick="jumpToCBSection('sec-footer-contact', 'contact'); return false;">Local y WhatsApp</a>
                        <?php else: ?>
                            <a href="#sec-home-hero" class="pn-quick-anchor-btn" onclick="jumpToCBSection('sec-home-hero', 'home'); return false;">Portada</a>
                            <a href="#sec-cat-order" class="pn-quick-anchor-btn" onclick="jumpToCBSection('sec-cat-order', 'order'); return false;">Orden</a>
                            <a href="#sec-cat-layout" class="pn-quick-anchor-btn" onclick="jumpToCBSection('sec-cat-layout', 'layout'); return false;">Grilla</a>
                            <a href="#sec-cat-cards" class="pn-quick-anchor-btn" onclick="jumpToCBSection('sec-cat-cards', 'cards'); return false;">Tarjetas</a>
                            <a href="#sec-cat-motion" class="pn-quick-anchor-btn" onclick="jumpToCBSection('sec-cat-motion', 'motion'); return false;">Transiciones</a>
                            <a href="#sec-cat-pricing" class="pn-quick-anchor-btn" onclick="jumpToCBSection('sec-cat-pricing', 'pricing'); return false;">Precios</a>
                            <a href="#sec-cat-design" class="pn-quick-anchor-btn" onclick="jumpToCBSection('sec-cat-design', 'typography'); return false;">Tipografía y colores</a>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                </div>

                <!-- ─── Split View Layout (Controles a la Izquierda | Simulador a la Derecha) ───────────────── -->
                <div class="koux-split-container">
                    <div class="cb-controls-column">

                <!-- ═══════════════════════════════════════════════════════════
                     SECCIÓN 0: Orden Personalizado de Productos (Drag & Drop)
                ═══════════════════════════════════════════════════════════ -->
                <div id="sec-cat-order" class="cb-admin-section<?php echo (!$is_sec_visible('catalogo', 'order')) ? ' hidden-by-filter' : ''; ?>" data-category="catalogo" data-subtab="order">
                    <h3>
                        <span>Orden de productos por categoría</span>
                        <?php echo Prontera_Admin_UI::scope_badge('both'); ?>
                    </h3>
                    <p style="color:#a0a0c0; font-size:12px; margin-bottom:16px; line-height:1.5;">
                        Organizá la secuencia exacta en que deseas mostrar las prendas en el catálogo.
                        Podés cambiar de categoría, <strong>arrastrar y soltar</strong> las tarjetas de producto en cualquier dirección (arriba, abajo, izquierda, derecha) o usar los <strong>botones de flechas</strong> para desplazar cada prenda.
                    </p>

                    <!-- Selector de Categoría para Reordenar -->
                    <div style="background: #141424; border: 1px solid #282844; padding: 12px 16px; border-radius: 10px; margin-bottom: 18px; display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px;">
                        <div style="display: flex; align-items: center; gap: 10px; flex-wrap: wrap;">
                            <span style="font-size: 11px; font-weight: 700; color: #c9a84c; text-transform: uppercase; letter-spacing: 0.05em;">Categoría a ordenar:</span>
                            <div id="cb-order-cat-pills" style="display: flex; flex-wrap: wrap; gap: 6px;">
                                <button type="button" class="cb-order-cat-btn active" data-cat="all" onclick="selectOrderCategory('all', this)">🌟 Todas las Prendas (Índice)</button>
                                <?php foreach ($categories_for_order as $cat_term): ?>
                                <button type="button" class="cb-order-cat-btn" data-cat="<?php echo esc_attr($cat_term->slug); ?>" onclick="selectOrderCategory('<?php echo esc_attr($cat_term->slug); ?>', this)"><?php echo esc_html($cat_term->name); ?></button>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        <div style="display: flex; align-items: center; gap: 8px;">
                            <button type="button" onclick="resetCurrentCategoryOrder()" style="background: #202034; border: 1px solid #343454; color: #aaa; padding: 6px 12px; border-radius: 6px; font-size: 11px; font-weight: 600; cursor: pointer; transition: background-color 0.2s ease, border-color 0.2s ease, color 0.2s ease;" title="Restablecer al orden por defecto">🔄 Restablecer Orden</button>
                        </div>
                    </div>

                    <!-- Contenedor del Grid Reordenable (Replica del Catálogo) -->
                    <div id="cb-product-order-grid" class="cb-product-order-grid">
                        <!-- Renderizado dinámico vía JS -->
                    </div>
                </div>
                <!-- ═══════════════════════════════════════════════════════════
                     SECCIÓN 1: Layout & Estructura del Grid
                ═══════════════════════════════════════════════════════════ -->
                <div id="sec-cat-layout" class="cb-admin-section<?php echo (!$is_sec_visible('catalogo', 'layout')) ? ' hidden-by-filter' : ''; ?>" data-category="catalogo" data-subtab="layout">
                    <h3>
                        <span>Layout y estructura de la grilla</span>
                        <?php echo Prontera_Admin_UI::scope_badge('both'); ?>
                    </h3>

                    <!-- Device Switcher Bar -->
                    <div class="cb-device-switch-bar">
                        <span class="cb-device-switch-label">Filtrar por dispositivo:</span>
                        <button type="button" class="cb-device-tab-btn active" onclick="cbFilterDevice('all', this)">Todos</button>
                        <button type="button" class="cb-device-tab-btn" onclick="cbFilterDevice('desktop', this)"><?php echo Prontera_Admin_UI::icon('monitor', 13); ?> Desktop</button>
                        <button type="button" class="cb-device-tab-btn" onclick="cbFilterDevice('mobile', this)"><?php echo Prontera_Admin_UI::icon('smartphone', 13); ?> Móvil</button>
                    </div>

                    <div style="display:flex; flex-wrap:wrap; gap:20px; margin-bottom:18px;">
                        <div class="cb-toggle-row">
                            <label class="cb-toggle">
                                <input type="checkbox" name="prontera_spa_options[catalogo_beta_enabled]" value="1" <?php checked(!empty($d['catalogo_beta_enabled'])); ?>>
                                <span class="cb-toggle-slider"></span>
                            </label>
                            <span class="cb-toggle-label">Activar Catálogo SPA en vivo</span>
                        </div>
                        <div class="cb-toggle-row">
                            <label class="cb-toggle">
                                <input type="checkbox" name="prontera_spa_options[catalogo_beta_show_category_filter]" value="1"
                                    <?php checked(!empty($d['catalogo_beta_show_category_filter'])); ?> onchange="updateCBPreview()">
                                <span class="cb-toggle-slider"></span>
                            </label>
                            <span class="cb-toggle-label">Mostrar filtro de categorías superior</span>
                        </div>
                        <div class="cb-toggle-row">
                            <label class="cb-toggle">
                                <input type="checkbox" name="prontera_spa_options[catalogo_beta_compact_spacing]" value="1"
                                    <?php checked(!empty($d['catalogo_beta_compact_spacing'])); ?> onchange="updateCBPreview()">
                                <span class="cb-toggle-slider"></span>
                            </label>
                            <span class="cb-toggle-label">Espaciado compacto sin huecos</span>
                        </div>
                        <div class="cb-toggle-row">
                            <label class="cb-toggle">
                                <input type="checkbox" name="prontera_spa_options[catalogo_beta_enable_horizontal_swipe]" value="1"
                                    <?php checked(!empty($d['catalogo_beta_enable_horizontal_swipe'])); ?> onchange="updateCBPreview()">
                                <span class="cb-toggle-slider"></span>
                            </label>
                            <span class="cb-toggle-label">Navegación horizontal (swipe) entre categorías</span>
                        </div>
                    </div>

                    <div style="margin-bottom:18px;">
                        <?php
                        echo Prontera_Admin_UI::render_visual_select([
                            'name'    => 'prontera_spa_options[catalogo_beta_mode]',
                            'value'   => $d['catalogo_beta_mode'] ?? 'test',
                            'cols'    => 2,
                            'label'   => 'Modo de activación del catálogo',
                            'scope'   => 'global',
                            'options' => [
                                'test' => [
                                    'title'   => 'Modo pruebas',
                                    'sub'     => 'Solo activo en /categoria-producto/prueba/',
                                    'preview' => '<div style="display:flex;flex-direction:column;align-items:center;gap:3px;"><span style="font-family:var(--pn-mono);font-size:10px;color:var(--pn-text-2);background:#19191b;border:1px solid rgba(237,237,237,0.12);padding:2px 8px;border-radius:4px;">/categoria-producto/prueba/</span><span style="font-size:9px;color:var(--pn-text-3);">Ruta aislada</span></div>',
                                ],
                                'production' => [
                                    'title'   => 'Modo producción',
                                    'sub'     => 'Reemplaza toda la tienda y categorías WooCommerce',
                                    'preview' => '<div style="display:flex;flex-direction:column;align-items:center;gap:3px;"><span style="font-family:var(--pn-mono);font-size:10px;color:var(--pn-ok);background:rgba(52,211,153,0.12);border:1px solid rgba(52,211,153,0.3);padding:2px 8px;border-radius:4px;">/tienda/ + /categoria/*</span><span style="font-size:9px;color:var(--pn-text-3);">Tienda completa</span></div>',
                                ],
                            ],
                        ]);
                        ?>
                    </div>

                    <p style="color:var(--pn-text-3); font-size:12px; margin:0 0 16px;">
                        Vista de pruebas:
                        <a class="cb-admin-url" href="<?php echo esc_url(home_url('/categoria-producto/prueba/')); ?>" target="_blank" style="color:var(--pn-accent);">
                            <?php echo esc_html(home_url('/categoria-producto/prueba/')); ?>
                        </a>
                    </p>

                    <!-- BLOQUE 1: SECTOR DESKTOP -->
                    <div class="cb-device-card cb-device-card--desktop">
                        <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:14px; flex-wrap:wrap; gap:8px;">
                            <h4 style="margin:0; font-size:13.5px; font-weight:500; color:var(--pn-text); display:flex; align-items:center; gap:8px;">
                                <?php echo Prontera_Admin_UI::icon('monitor', 15); ?> Grilla Desktop (pantallas &gt; 640px)
                            </h4>
                            <?php echo Prontera_Admin_UI::scope_badge('desktop'); ?>
                        </div>
                        <div class="pn-grid pn-grid--2">
                            <?php
                            echo Prontera_Admin_UI::render_visual_select([
                                'name'     => 'prontera_spa_options[catalogo_beta_columns_desktop]',
                                'value'    => $d['catalogo_beta_columns_desktop'],
                                'cols'     => 3,
                                'label'    => 'Columnas Desktop',
                                'onchange' => 'updateCBPreview()',
                                'options'  => [
                                    '2' => ['title' => '2 columnas', 'sub' => 'Editorial amplia', 'preview' => '<div class="pn-wf-grid" style="grid-template-columns:repeat(2,1fr);"><div class="pn-wf-cell"></div><div class="pn-wf-cell"></div></div>'],
                                    '3' => ['title' => '3 columnas', 'sub' => 'Equilibrada', 'preview' => '<div class="pn-wf-grid" style="grid-template-columns:repeat(3,1fr);"><div class="pn-wf-cell"></div><div class="pn-wf-cell"></div><div class="pn-wf-cell"></div></div>'],
                                    '4' => ['title' => '4 columnas', 'sub' => 'Catálogo denso', 'preview' => '<div class="pn-wf-grid" style="grid-template-columns:repeat(4,1fr);"><div class="pn-wf-cell"></div><div class="pn-wf-cell"></div><div class="pn-wf-cell"></div><div class="pn-wf-cell"></div></div>'],
                                ],
                            ]);
                            echo Prontera_Admin_UI::render_visual_select([
                                'name'     => 'prontera_spa_options[catalogo_beta_rows_desktop]',
                                'value'    => $d['catalogo_beta_rows_desktop'] ?? 1,
                                'cols'     => 3,
                                'label'    => 'Filas por pantalla (Desktop)',
                                'onchange' => 'updateCBPreview()',
                                'options'  => [
                                    '1' => ['title' => '1 fila', 'sub' => '100% alto', 'preview' => '<div class="pn-wf-grid" style="grid-template-rows:1fr;"><div class="pn-wf-cell"></div></div>'],
                                    '2' => ['title' => '2 filas', 'sub' => 'Doble fila', 'preview' => '<div class="pn-wf-grid" style="grid-template-rows:1fr 1fr;"><div class="pn-wf-cell"></div><div class="pn-wf-cell"></div></div>'],
                                    '3' => ['title' => '3 filas', 'sub' => 'Vista compacta', 'preview' => '<div class="pn-wf-grid" style="grid-template-rows:1fr 1fr 1fr;"><div class="pn-wf-cell"></div><div class="pn-wf-cell"></div><div class="pn-wf-cell"></div></div>'],
                                ],
                            ]);
                            ?>
                        </div>
                    </div>

                    <!-- BLOQUE 2: SECTOR MÓVIL -->
                    <div class="cb-device-card cb-device-card--mobile">
                        <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:14px; flex-wrap:wrap; gap:8px;">
                            <h4 style="margin:0; font-size:13.5px; font-weight:500; color:var(--pn-text); display:flex; align-items:center; gap:8px;">
                                <?php echo Prontera_Admin_UI::icon('smartphone', 15); ?> Grilla Móvil (pantallas &le; 640px)
                            </h4>
                            <?php echo Prontera_Admin_UI::scope_badge('mobile'); ?>
                        </div>
                        <div class="pn-grid pn-grid--2">
                            <?php
                            echo Prontera_Admin_UI::render_visual_select([
                                'name'     => 'prontera_spa_options[catalogo_beta_columns_mobile]',
                                'value'    => $d['catalogo_beta_columns_mobile'],
                                'cols'     => 2,
                                'label'    => 'Columnas Móvil',
                                'onchange' => 'updateCBPreview()',
                                'options'  => [
                                    '1' => ['title' => '1 columna', 'sub' => 'Prenda protagonista', 'preview' => '<div class="pn-wf-phone" style="grid-template-columns:1fr;"><div class="pn-wf-cell"></div></div>'],
                                    '2' => ['title' => '2 columnas', 'sub' => 'Grilla doble', 'preview' => '<div class="pn-wf-phone" style="grid-template-columns:1fr 1fr;"><div class="pn-wf-cell"></div><div class="pn-wf-cell"></div></div>'],
                                ],
                            ]);
                            echo Prontera_Admin_UI::render_visual_select([
                                'name'     => 'prontera_spa_options[catalogo_beta_rows_mobile]',
                                'value'    => $d['catalogo_beta_rows_mobile'] ?? 1,
                                'cols'     => 3,
                                'label'    => 'Filas por pantalla (Móvil)',
                                'onchange' => 'updateCBPreview()',
                                'options'  => [
                                    '1' => ['title' => '1 fila', 'sub' => 'Pantalla completa', 'preview' => '<div class="pn-wf-phone" style="grid-template-rows:1fr;"><div class="pn-wf-cell"></div></div>'],
                                    '2' => ['title' => '2 filas', 'sub' => 'Más productos', 'preview' => '<div class="pn-wf-phone" style="grid-template-rows:1fr 1fr;"><div class="pn-wf-cell"></div><div class="pn-wf-cell"></div></div>'],
                                    '3' => ['title' => '3 filas', 'sub' => 'Compacto', 'preview' => '<div class="pn-wf-phone" style="grid-template-rows:1fr 1fr 1fr;"><div class="pn-wf-cell"></div><div class="pn-wf-cell"></div><div class="pn-wf-cell"></div></div>'],
                                ],
                            ]);
                            ?>
                        </div>
                    </div>

                    <!-- BLOQUE 3: AJUSTES GLOBALES -->
                    <div class="cb-device-card cb-device-card--global">
                        <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:14px; flex-wrap:wrap; gap:8px;">
                            <h4 style="margin:0; font-size:13.5px; font-weight:500; color:var(--pn-text); display:flex; align-items:center; gap:8px;">
                                <?php echo Prontera_Admin_UI::icon('image', 15); ?> Proporción, ajuste y alineación de productos
                            </h4>
                            <?php echo Prontera_Admin_UI::scope_badge('both'); ?>
                        </div>

                        <div style="margin-bottom:16px;">
                            <?php
                            echo Prontera_Admin_UI::render_visual_select([
                                'name'     => 'prontera_spa_options[catalogo_beta_image_ratio]',
                                'value'    => $d['catalogo_beta_image_ratio'],
                                'cols'     => 5,
                                'label'    => 'Proporción de imagen',
                                'onchange' => 'updateCBPreview()',
                                'options'  => [
                                    '4/5'  => ['title' => '4:5 Vertical', 'sub' => 'Recomendado', 'preview' => '<div class="pn-wf-ratio" style="width:28px;height:35px;">4:5</div>'],
                                    '3/4'  => ['title' => '3:4 Retrato', 'sub' => 'Cuerpo entero', 'preview' => '<div class="pn-wf-ratio" style="width:27px;height:36px;">3:4</div>'],
                                    '1/1'  => ['title' => '1:1 Cuadrado', 'sub' => 'Accesorios', 'preview' => '<div class="pn-wf-ratio" style="width:34px;height:34px;">1:1</div>'],
                                    '16/9' => ['title' => '16:9 Ancho', 'sub' => 'Editorial', 'preview' => '<div class="pn-wf-ratio" style="width:46px;height:26px;">16:9</div>'],
                                    'auto' => ['title' => 'Original', 'sub' => 'Sin recorte', 'preview' => '<div class="pn-wf-ratio" style="width:36px;height:30px;border-style:dashed;">Auto</div>'],
                                ],
                            ]);
                            ?>
                        </div>

                        <div class="pn-grid pn-grid--2" style="margin-bottom:16px;">
                            <?php
                            echo Prontera_Admin_UI::render_visual_select([
                                'name'     => 'prontera_spa_options[catalogo_beta_image_fit]',
                                'value'    => $d['catalogo_beta_image_fit'],
                                'cols'     => 2,
                                'label'    => 'Ajuste de imagen',
                                'onchange' => 'updateCBPreview()',
                                'options'  => [
                                    'cover'   => ['title' => 'Cover (llenar)', 'sub' => 'Recorta bordes sin márgenes', 'preview' => '<div style="width:48px;height:34px;border-radius:4px;background:rgba(212,175,90,0.22);border:1px solid rgba(212,175,90,0.45);"></div>'],
                                    'contain' => ['title' => 'Contain (completa)', 'sub' => 'Muestra toda la foto con fondo', 'preview' => '<div style="width:48px;height:34px;border-radius:4px;background:#19191b;border:1px solid rgba(237,237,237,0.16);display:flex;align-items:center;justify-content:center;"><div style="width:24px;height:28px;border-radius:2px;background:rgba(212,175,90,0.28);border:1px solid rgba(212,175,90,0.5);"></div></div>'],
                                ],
                            ]);
                            echo Prontera_Admin_UI::render_visual_select([
                                'name'     => 'prontera_spa_options[catalogo_beta_text_align]',
                                'value'    => $d['catalogo_beta_text_align'],
                                'cols'     => 3,
                                'label'    => 'Alineación de texto',
                                'onchange' => 'updateCBPreview()',
                                'options'  => [
                                    'left'   => ['title' => 'Izquierda', 'preview' => '<div style="width:52px;display:flex;flex-direction:column;align-items:flex-start;gap:4px;"><div style="width:44px;height:4px;background:#71717a;border-radius:2px;"></div><div style="width:28px;height:4px;background:#52525b;border-radius:2px;"></div></div>'],
                                    'center' => ['title' => 'Centro', 'preview' => '<div style="width:52px;display:flex;flex-direction:column;align-items:center;gap:4px;"><div style="width:44px;height:4px;background:#71717a;border-radius:2px;"></div><div style="width:28px;height:4px;background:#52525b;border-radius:2px;"></div></div>'],
                                    'right'  => ['title' => 'Derecha', 'preview' => '<div style="width:52px;display:flex;flex-direction:column;align-items:flex-end;gap:4px;"><div style="width:44px;height:4px;background:#71717a;border-radius:2px;"></div><div style="width:28px;height:4px;background:#52525b;border-radius:2px;"></div></div>'],
                                ],
                            ]);
                            ?>
                        </div>

                        <div class="cb-admin-grid">
                            <div class="cb-admin-field">
                                <label>Productos por carga</label>
                                <input type="number" name="prontera_spa_options[catalogo_beta_products_per_page]"
                                       value="<?php echo esc_attr($d['catalogo_beta_products_per_page']); ?>"
                                       min="4" max="96" step="4" onchange="updateCBPreview()">
                            </div>
                            <div class="cb-admin-field">
                                <label>Color de relleno (Contain)</label>
                                <div class="cb-color-row">
                                    <input type="color"
                                           value="<?php echo esc_attr($d['catalogo_beta_image_bg']); ?>"
                                           oninput="this.nextElementSibling.value=this.value; updateCBPreview();"
                                           onchange="this.nextElementSibling.value=this.value; updateCBPreview();">
                                    <input type="text"
                                           name="prontera_spa_options[catalogo_beta_image_bg]"
                                           value="<?php echo esc_attr($d['catalogo_beta_image_bg']); ?>"
                                           maxlength="7"
                                           oninput="this.previousElementSibling.value=this.value; updateCBPreview();"
                                           style="width: 90px; font-family:var(--pn-mono);">
                                </div>
                            </div>
                        </div>

                        <!-- Guía de Dimensiones Recomendadas por Aspect Ratio -->
                        <div style="background: rgba(37, 99, 235, 0.08); border: 1px solid #374151; border-radius: 8px; padding: 12px 14px; margin-top: 14px; font-size: 11.5px; color: #d1d5db;">
                            <strong style="color: #93c5fd; font-size: 12px; display: flex; align-items: center; gap: 6px; margin-bottom: 6px;">
                                📐 Guía de Resolución Ideal de Fotografías por Aspect Ratio:
                            </strong>
                            <ul style="margin: 0; padding-left: 18px; line-height: 1.6;">
                                <li><strong>4:5 (Vertical Moda - Recomendado):</strong> <span style="color:#6ee7b7;">800 × 1000 px</span> (o 1200 × 1500 px Retina/4K). Es el estándar global para moda y tiendas textil.</li>
                                <li><strong>1:1 (Cuadrado Estándar):</strong> <span style="color:#6ee7b7;">800 × 800 px</span> (o 1000 × 1000 px). Formato universal ideal para calzado, accesorios u objetos.</li>
                                <li><strong>3:4 (Retrato Alto):</strong> <span style="color:#6ee7b7;">750 × 1000 px</span> (o 900 × 1200 px). Excelente para encuadres de cuerpo entero de modelos sin cortar calzado.</li>
                                <li><strong>16:9 (Horizontal / Panorámico):</strong> <span style="color:#6ee7b7;">1200 × 675 px</span> (o 1920 × 1080 px). Recomendado para banners o fotografía apaisada.</li>
                                <li><strong>Original (Auto):</strong> Se aconseja subir las imágenes manteniendo un ancho fijo constante de <span style="color:#6ee7b7;">800 px</span>.</li>
                            </ul>
                        </div>
                    </div>

                    <!-- Contextual Snippet Preview Box Sección 1 -->
                    <div class="cb-snippet-box">
                        <div class="cb-snippet-header">🔍 Recuadro de Vista Previa Contextual: Grid, Proporción & Alineación</div>
                        <div class="cb-snippet-preview" id="cb-snip1-box" style="display:flex; flex-direction:column; gap:10px;">
                            <div id="cb-snip1-cats" style="display:flex; gap:6px; font-size:10px; border-bottom:1px solid #374151; padding-bottom:6px;">
                                <span style="background:#2563eb; color:#fff; padding:2px 8px; border-radius:4px; font-weight:600;">Todos</span>
                                <span style="background:#1f2937; color:#9ca3af; padding:2px 8px; border-radius:4px;">Camperas</span>
                            </div>
                            <div id="cb-snip1-grid" style="display:grid; grid-template-columns: 1fr 1fr; gap:8px;">
                                <div style="background:#1f2937; border:1px solid #374151; border-radius:6px; overflow:hidden; display:flex; flex-direction:column;">
                                    <div id="cb-snip1-img-wrap" style="aspect-ratio:4/5; background:#111827; width:100%; position:relative;">
                                        <img id="cb-snip1-img" src="https://images.unsplash.com/photo-1544441893-675973e31985?w=200&q=80" style="width:100%; height:100%; object-fit:cover;">
                                    </div>
                                    <div id="cb-snip1-info" style="padding:6px; text-align:left;">
                                        <div style="font-size:11px; font-weight:600; color:#fff;">Campera Puffer</div>
                                        <div style="font-size:12px; font-weight:bold; color:#34d399;">$89.000</div>
                                    </div>
                                </div>
                                <div style="background:#1f2937; border:1px solid #374151; border-radius:6px; overflow:hidden; display:flex; flex-direction:column;">
                                    <div id="cb-snip1-img-wrap2" style="aspect-ratio:4/5; background:#111827; width:100%; position:relative;">
                                        <img id="cb-snip1-img2" src="https://images.unsplash.com/photo-1556905055-8f358a7a47b2?w=200&q=80" style="width:100%; height:100%; object-fit:cover;">
                                    </div>
                                    <div id="cb-snip1-info2" style="padding:6px; text-align:left;">
                                        <div style="font-size:11px; font-weight:600; color:#fff;">Buzo Oversized</div>
                                        <div style="font-size:12px; font-weight:bold; color:#34d399;">$64.000</div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- ═══════════════════════════════════════════════════════════
                     SECCIÓN 2: Variante de Diseño de Tarjeta
                ═══════════════════════════════════════════════════════════ -->
                <div id="sec-cat-cards" class="cb-admin-section<?php echo (!$is_sec_visible('catalogo', 'cards')) ? ' hidden-by-filter' : ''; ?>" data-category="catalogo" data-subtab="cards">
                    <h3>
                        <span>Variante de diseño de tarjeta</span>
                        <?php echo Prontera_Admin_UI::scope_badge('both'); ?>
                    </h3>
                    <p style="color:#888; font-size:12px; margin-top:-10px; margin-bottom:14px;">Elegí el estilo estético general de las tarjetas de producto:</p>

                    <div class="cb-vgrid cb-vgrid--3col" style="margin-bottom:16px;">
                        <label class="cb-vcard <?php echo $d['catalogo_beta_design'] === 'minimal' ? 'active' : ''; ?>" onclick="selectVCard(this)">
                            <input type="radio" name="prontera_spa_options[catalogo_beta_design]" value="minimal" <?php checked($d['catalogo_beta_design'], 'minimal'); ?> onchange="updateCBPreview()">
                            <div class="cb-vcard-header">
                                <span class="cb-vcard-icon">◻</span>
                                <span class="cb-vcard-title">Minimal Grid</span>
                                <span class="cb-vcard-badge">Zara / Apple</span>
                            </div>
                            <div class="cb-vcard-desc">Grid sobrio e impecable. La imagen es la gran protagonista, textos limpios y tipografía liviana.</div>
                        </label>

                        <label class="cb-vcard <?php echo $d['catalogo_beta_design'] === 'editorial' ? 'active' : ''; ?>" onclick="selectVCard(this)">
                            <input type="radio" name="prontera_spa_options[catalogo_beta_design]" value="editorial" <?php checked($d['catalogo_beta_design'], 'editorial'); ?> onchange="updateCBPreview()">
                            <div class="cb-vcard-header">
                                <span class="cb-vcard-icon">▧</span>
                                <span class="cb-vcard-title">Editorial Magazine</span>
                                <span class="cb-vcard-badge">Vogue / Net-a-Porter</span>
                            </div>
                            <div class="cb-vcard-desc">Layout estilo revista digital. Badges flotantes de cuotas sobre las fotos y tipografías destacadas.</div>
                        </label>

                        <label class="cb-vcard <?php echo $d['catalogo_beta_design'] === 'brutalist' ? 'active' : ''; ?>" onclick="selectVCard(this)">
                            <input type="radio" name="prontera_spa_options[catalogo_beta_design]" value="brutalist" <?php checked($d['catalogo_beta_design'], 'brutalist'); ?> onchange="updateCBPreview()">
                            <div class="cb-vcard-header">
                                <span class="cb-vcard-icon">▪</span>
                                <span class="cb-vcard-title">Brutalist App</span>
                                <span class="cb-vcard-badge">GOAT / StockX</span>
                            </div>
                            <div class="cb-vcard-desc">Estética urbana native app. Bordes sólidos, contraste alto y pill badges de precios.</div>
                        </label>
                    </div>

                    <!-- Contextual Snippet Preview Box Sección 2 -->
                    <div class="cb-snippet-box">
                        <div class="cb-snippet-header">🔍 Recuadro de Vista Previa Contextual: Variante de Diseño Seleccionada</div>
                        <div class="cb-snippet-preview" style="background:#0a0a0a; display:flex; justify-content:center;">
                            <div id="cb-snip2-card" style="width:180px; background:#141414; border-radius:10px; overflow:hidden; position:relative; border:1px solid #282840;">
                                <div style="width:100%; aspect-ratio:4/5; background:#1a1a2e; position:relative;">
                                    <img src="https://images.unsplash.com/photo-1544441893-675973e31985?w=300&q=80" style="width:100%; height:100%; object-fit:cover;">
                                    <div id="cb-snip2-badge-edit" style="position:absolute; bottom:6px; left:6px; background:rgba(0,0,0,0.7); color:#fff; font-size:9px; padding:2px 6px; border-radius:4px; display:none;">6p de $21.190</div>
                                    <div id="cb-snip2-badge-brut" style="position:absolute; top:6px; right:6px; background:#c9a84c; color:#000; font-weight:bold; font-size:10px; padding:2px 6px; border-radius:4px; display:none;">$89.000</div>
                                </div>
                                <div style="padding:8px;">
                                    <div style="font-size:12px; font-weight:bold; color:#fff;">Campera Puffer Matte</div>
                                    <div id="cb-snip2-price" style="font-size:13px; font-weight:bold; color:#a8f0c6; margin-top:2px;">$89.000</div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- ═══════════════════════════════════════════════════════════
                     SECCIÓN 2.5: Variante de Diseño de Ficha de Producto (Single-Page SPA)
                ═══════════════════════════════════════════════════════════ -->
                <div id="sec-cat-product" class="cb-admin-section<?php echo (!$is_sec_visible('catalogo', 'product')) ? ' hidden-by-filter' : ''; ?>" data-category="catalogo" data-subtab="product">
                    <h3>
                        <span>Variante de ficha de producto</span>
                        <?php echo Prontera_Admin_UI::scope_badge('both'); ?>
                    </h3>
                    <p style="color:#888; font-size:12px; margin-top:-10px; margin-bottom:14px;">Elegí el estilo estético cuando el usuario abre un producto desde el catálogo (sin recargar la página):</p>

                    <div class="cb-vgrid cb-vgrid--3col" style="margin-bottom:16px;">
                        <label class="cb-vcard <?php echo ($d['catalogo_beta_single_design'] ?? 'drawer') === 'drawer' ? 'active' : ''; ?>" onclick="selectVCard(this)">
                            <input type="radio" name="prontera_spa_options[catalogo_beta_single_design]" value="drawer" <?php checked($d['catalogo_beta_single_design'] ?? 'drawer', 'drawer'); ?> onchange="updateCBPreview()">
                            <div class="cb-vcard-header">
                                <span class="cb-vcard-icon">📱</span>
                                <span class="cb-vcard-title">App Drawer</span>
                                <span class="cb-vcard-badge">Nike / Shopify App</span>
                            </div>
                            <div class="cb-vcard-desc">Panel lateral deslizable de cristal esmerilado con galería compacta, píldoras táctiles y barra flotante de compra.</div>
                        </label>

                        <label class="cb-vcard <?php echo ($d['catalogo_beta_single_design'] ?? 'drawer') === 'immersive' ? 'active' : ''; ?>" onclick="selectVCard(this)">
                            <input type="radio" name="prontera_spa_options[catalogo_beta_single_design]" value="immersive" <?php checked($d['catalogo_beta_single_design'] ?? 'drawer', 'immersive'); ?> onchange="updateCBPreview()">
                            <div class="cb-vcard-header">
                                <span class="cb-vcard-icon">🎬</span>
                                <span class="cb-vcard-title">Immersive Full-Screen</span>
                                <span class="cb-vcard-badge">TikTok / Balenciaga</span>
                            </div>
                            <div class="cb-vcard-desc">Experiencia vertical inmersiva a pantalla completa (100vh) con tarjeta flotante de cristal en el tercio inferior.</div>
                        </label>

                        <label class="cb-vcard <?php echo ($d['catalogo_beta_single_design'] ?? 'drawer') === 'editorial' ? 'active' : ''; ?>" onclick="selectVCard(this)">
                            <input type="radio" name="prontera_spa_options[catalogo_beta_single_design]" value="editorial" <?php checked($d['catalogo_beta_single_design'] ?? 'drawer', 'editorial'); ?> onchange="updateCBPreview()">
                            <div class="cb-vcard-header">
                                <span class="cb-vcard-icon"></span>
                                <span class="cb-vcard-title">Modern Editorial</span>
                                <span class="cb-vcard-badge">Apple / SSENSE</span>
                            </div>
                            <div class="cb-vcard-desc">Galería estructurada amplia con formato de grilla fotográfica simétrica y ficha de detalles fija al hacer scroll.</div>
                        </label>
                    </div>
                </div>

                <!-- ═══════════════════════════════════════════════════════════
                     SECCIÓN 3: Carga Inicial & Gestos de Scroll
                ═══════════════════════════════════════════════════════════ -->
                <div id="sec-cat-motion" class="cb-admin-section<?php echo (!$is_sec_visible('catalogo', 'motion')) ? ' hidden-by-filter' : ''; ?>" data-category="catalogo" data-subtab="motion">
                    <h3>
                        <span>Carga inicial, gestos y animaciones de scroll</span>
                        <?php echo Prontera_Admin_UI::scope_badge('both'); ?>
                    </h3>

                    <label style="color:#aaa; font-size:11px; font-weight:600; text-transform:uppercase; letter-spacing:0.05em; display:block; margin-bottom:8px;">
                        Modo de Carga Inicial (Intro Mode) — Indicar comportamiento al entrar a la página:
                    </label>

                    <div style="display:grid; grid-template-columns: 1fr 1fr; gap:16px; margin-bottom:20px;">
                        <div>
                            <span style="color:#c9a84c; font-size:12px; font-weight:600; display:block; margin-bottom:6px;">💻 Configuración Desktop</span>
                            <div class="cb-vgrid cb-vgrid--1col">
                                <label class="cb-vcard <?php echo ($d['catalogo_beta_intro_mode_desktop'] ?? 'slide_down') === 'slide_down' ? 'active' : ''; ?>" onclick="selectVCard(this)">
                                    <input type="radio" name="prontera_spa_options[catalogo_beta_intro_mode_desktop]" value="slide_down" <?php checked($d['catalogo_beta_intro_mode_desktop'] ?? 'slide_down', 'slide_down'); ?> onchange="updateCBPreview()">
                                    <div class="cb-vcard-header">
                                        <span class="cb-vcard-icon">⬇</span>
                                        <span class="cb-vcard-title">Deslizar 2 ➔ 1</span>
                                    </div>
                                    <div class="cb-vcard-desc">Pasa fluidamente de la fila 2 a la 1 sin hacer rebotes raros. (Fix 1-2-1)</div>
                                </label>

                                <label class="cb-vcard <?php echo ($d['catalogo_beta_intro_mode_desktop'] ?? 'slide_down') === 'bounce' ? 'active' : ''; ?>" onclick="selectVCard(this)">
                                    <input type="radio" name="prontera_spa_options[catalogo_beta_intro_mode_desktop]" value="bounce" <?php checked($d['catalogo_beta_intro_mode_desktop'] ?? 'slide_down', 'bounce'); ?> onchange="updateCBPreview()">
                                    <div class="cb-vcard-header">
                                        <span class="cb-vcard-icon">↕</span>
                                        <span class="cb-vcard-title">Bounce Intro (1 ➔ 2 ➔ 1)</span>
                                    </div>
                                    <div class="cb-vcard-desc">Hace un rebote vertical rápido de cortesía para mostrar la fila 2.</div>
                                </label>

                                <label class="cb-vcard <?php echo ($d['catalogo_beta_intro_mode_desktop'] ?? 'slide_down') === 'none' ? 'active' : ''; ?>" onclick="selectVCard(this)">
                                    <input type="radio" name="prontera_spa_options[catalogo_beta_intro_mode_desktop]" value="none" <?php checked($d['catalogo_beta_intro_mode_desktop'] ?? 'slide_down', 'none'); ?> onchange="updateCBPreview()">
                                    <div class="cb-vcard-header">
                                        <span class="cb-vcard-icon">🛑</span>
                                        <span class="cb-vcard-title">Sin Animación</span>
                                    </div>
                                    <div class="cb-vcard-desc">Carga fija directamente en Fila 1 de inmediato.</div>
                                </label>
                            </div>
                        </div>

                        <div>
                            <span style="color:#c9a84c; font-size:12px; font-weight:600; display:block; margin-bottom:6px;">📱 Configuración Mobile</span>
                            <div class="cb-vgrid cb-vgrid--1col">
                                <label class="cb-vcard <?php echo ($d['catalogo_beta_intro_mode_mobile'] ?? 'slide_down') === 'slide_down' ? 'active' : ''; ?>" onclick="selectVCard(this)">
                                    <input type="radio" name="prontera_spa_options[catalogo_beta_intro_mode_mobile]" value="slide_down" <?php checked($d['catalogo_beta_intro_mode_mobile'] ?? 'slide_down', 'slide_down'); ?> onchange="updateCBPreview()">
                                    <div class="cb-vcard-header">
                                        <span class="cb-vcard-icon">⬇</span>
                                        <span class="cb-vcard-title">Deslizar 2 ➔ 1</span>
                                    </div>
                                    <div class="cb-vcard-desc">Solución recomendada para móviles. Evita textos invisibles.</div>
                                </label>

                                <label class="cb-vcard <?php echo ($d['catalogo_beta_intro_mode_mobile'] ?? 'slide_down') === 'bounce' ? 'active' : ''; ?>" onclick="selectVCard(this)">
                                    <input type="radio" name="prontera_spa_options[catalogo_beta_intro_mode_mobile]" value="bounce" <?php checked($d['catalogo_beta_intro_mode_mobile'] ?? 'slide_down', 'bounce'); ?> onchange="updateCBPreview()">
                                    <div class="cb-vcard-header">
                                        <span class="cb-vcard-icon">↕</span>
                                        <span class="cb-vcard-title">Bounce Intro (1 ➔ 2 ➔ 1)</span>
                                    </div>
                                    <div class="cb-vcard-desc">Rebote clásico para dar affordance de scroll.</div>
                                </label>

                                <label class="cb-vcard <?php echo ($d['catalogo_beta_intro_mode_mobile'] ?? 'slide_down') === 'none' ? 'active' : ''; ?>" onclick="selectVCard(this)">
                                    <input type="radio" name="prontera_spa_options[catalogo_beta_intro_mode_mobile]" value="none" <?php checked($d['catalogo_beta_intro_mode_mobile'] ?? 'slide_down', 'none'); ?> onchange="updateCBPreview()">
                                    <div class="cb-vcard-header">
                                        <span class="cb-vcard-icon">🛑</span>
                                        <span class="cb-vcard-title">Sin Animación</span>
                                    </div>
                                    <div class="cb-vcard-desc">Aparece estático en la fila 1 instantáneamente.</div>
                                </label>
                            </div>
                        </div>
                    </div>

                    <!-- Indicador Flechas y Sneak Peek -->
                    <div style="margin-bottom:16px;">
                        <?php
                        echo Prontera_Admin_UI::render_visual_select([
                            'name'     => 'prontera_spa_options[catalogo_beta_sneak_peek]',
                            'value'    => $d['catalogo_beta_sneak_peek'],
                            'cols'     => 4,
                            'label'    => 'Vista previa de fila siguiente (Sneak Peek)',
                            'onchange' => 'updateCBPreview()',
                            'options'  => [
                                'none'   => ['title' => 'Desactivado', 'sub' => '100% alto completo', 'preview' => '<div class="pn-wf-phone" style="grid-template-rows:1fr;"><div class="pn-wf-cell"></div></div>'],
                                'subtle' => ['title' => 'Sutil (6%)', 'sub' => 'Asoma el borde', 'preview' => '<div class="pn-wf-phone" style="grid-template-rows:1fr 4px;"><div class="pn-wf-cell"></div><div class="pn-wf-cell" style="opacity:0.55;"></div></div>'],
                                'medium' => ['title' => 'Medio (12%)', 'sub' => 'Recomendado', 'preview' => '<div class="pn-wf-phone" style="grid-template-rows:1fr 8px;"><div class="pn-wf-cell"></div><div class="pn-wf-cell" style="opacity:0.65;"></div></div>'],
                                'large'  => ['title' => 'Amplio (18%)', 'sub' => 'Asoma el título', 'preview' => '<div class="pn-wf-phone" style="grid-template-rows:1fr 12px;"><div class="pn-wf-cell"></div><div class="pn-wf-cell" style="opacity:0.75;"></div></div>'],
                            ],
                        ]);
                        ?>
                    </div>
                    <div class="cb-admin-grid" style="margin-bottom:16px;">
                        <div class="cb-admin-field">
                            <label>Tamaño Logo Contraído (px)</label>
                            <input type="number" step="1" min="14" max="80" name="prontera_spa_options[catalogo_beta_logo_collapsed_size]"
                                   value="<?php echo esc_attr($d['catalogo_beta_logo_collapsed_size'] ?? 22); ?>" onchange="updateCBPreview()">
                        </div>
                        <div class="cb-admin-field">
                            <label style="display:flex; justify-content:space-between; align-items:center;">
                                <span>🔄 Transición al Cambiar Categoría (s)</span>
                                <span class="cb-range-val" id="cb-cat-trans-dur-val" style="color:#60a5fa; font-weight:700;"><?php echo esc_html($d['catalogo_beta_cat_transition_duration'] ?? 0.35); ?>s</span>
                            </label>
                            <input type="range" name="prontera_spa_options[catalogo_beta_cat_transition_duration]" min="0.1" max="1.5" step="0.05"
                                   value="<?php echo esc_attr($d['catalogo_beta_cat_transition_duration'] ?? 0.35); ?>"
                                   oninput="document.getElementById('cb-cat-trans-dur-val').textContent = parseFloat(this.value).toFixed(2) + 's'; updateCBPreview();" style="width:100%;">
                            <p style="font-size:10px; color:#9ca3af; margin:4px 0 0 0;">Duración del desplazamiento horizontal y desvanecimiento al alternar categorías en el catálogo (Default: 0.35s / Suave: 0.60s - 0.80s).</p>
                        </div>
                    </div>

                    <label style="color:#aaa; font-size:11px; font-weight:600; text-transform:uppercase; letter-spacing:0.05em; display:block; margin-bottom:8px;">
                        Indicador de Scroll Flotante (Flecha Inferior):
                    </label>
                    <div class="cb-vgrid cb-vgrid--3col" style="margin-bottom:16px;">
                        <label class="cb-vcard <?php echo $d['catalogo_beta_scroll_arrow_style'] === 'minimal' ? 'active' : ''; ?>" onclick="selectVCard(this)">
                            <input type="radio" name="prontera_spa_options[catalogo_beta_scroll_arrow_style]" value="minimal" <?php checked($d['catalogo_beta_scroll_arrow_style'], 'minimal'); ?> onchange="updateCBPreview()">
                            <div class="cb-vcard-header">
                                <span class="cb-vcard-icon">↓</span>
                                <span class="cb-vcard-title">Flecha Minimalista</span>
                            </div>
                            <div class="cb-vcard-demo">↓ Flecha delgada en fondo de cristal</div>
                        </label>

                        <label class="cb-vcard <?php echo $d['catalogo_beta_scroll_arrow_style'] === 'pill' ? 'active' : ''; ?>" onclick="selectVCard(this)">
                            <input type="radio" name="prontera_spa_options[catalogo_beta_scroll_arrow_style]" value="pill" <?php checked($d['catalogo_beta_scroll_arrow_style'], 'pill'); ?> onchange="updateCBPreview()">
                            <div class="cb-vcard-header">
                                <span class="cb-vcard-icon">🏷</span>
                                <span class="cb-vcard-title">Píldora con Texto</span>
                            </div>
                            <div class="cb-vcard-demo">"Deslizá para explorar ↓"</div>
                        </label>

                        <label class="cb-vcard <?php echo $d['catalogo_beta_scroll_arrow_style'] === 'chevron' ? 'active' : ''; ?>" onclick="selectVCard(this)">
                            <input type="radio" name="prontera_spa_options[catalogo_beta_scroll_arrow_style]" value="chevron" <?php checked($d['catalogo_beta_scroll_arrow_style'], 'chevron'); ?> onchange="updateCBPreview()">
                            <div class="cb-vcard-header">
                                <span class="cb-vcard-icon">⨠</span>
                                <span class="cb-vcard-title">Chevron Doble</span>
                            </div>
                            <div class="cb-vcard-demo">︾ Ícono chevron animado</div>
                        </label>
                    </div>

                    <div style="display:flex; flex-wrap:wrap; gap:20px; margin-bottom:16px;">
                        <div class="cb-toggle-row">
                            <label class="cb-toggle">
                                <input type="checkbox" name="prontera_spa_options[catalogo_beta_show_scroll_arrow]" value="1"
                                    <?php checked(!empty($d['catalogo_beta_show_scroll_arrow'])); ?> onchange="updateCBPreview()">
                                <span class="cb-toggle-slider"></span>
                            </label>
                            <span class="cb-toggle-label">Mostrar flecha indicadora de scroll</span>
                        </div>
                        <div class="cb-toggle-row">
                            <label class="cb-toggle">
                                <input type="checkbox" name="prontera_spa_options[catalogo_beta_scroll_arrow_autohide]" value="1"
                                    <?php checked(!empty($d['catalogo_beta_scroll_arrow_autohide'])); ?> onchange="updateCBPreview()">
                                <span class="cb-toggle-slider"></span>
                            </label>
                            <span class="cb-toggle-label">Ocultar flecha automáticamente tras el primer scroll</span>
                        </div>
                        <div class="cb-toggle-row">
                            <label class="cb-toggle">
                                <input type="checkbox" name="prontera_spa_options[catalogo_beta_videacao_global_scroll_btn]" value="1"
                                    <?php checked(!isset($d['catalogo_beta_videacao_global_scroll_btn']) || !empty($d['catalogo_beta_videacao_global_scroll_btn'])); ?> onchange="updateCBPreview()">
                                <span class="cb-toggle-slider"></span>
                            </label>
                            <span class="cb-toggle-label">Usar botón de scroll global en pestañas de Videação (oculta el propio)</span>
                        </div>
                        <div class="cb-toggle-row">
                            <label class="cb-toggle">
                                <input type="checkbox" name="prontera_spa_options[catalogo_beta_intro_wiggle]" value="1"
                                    <?php checked(!empty($d['catalogo_beta_intro_wiggle'])); ?> onchange="updateCBPreview()">
                                <span class="cb-toggle-slider"></span>
                            </label>
                            <span class="cb-toggle-label">Wiggle hint (pequeño balanceo inicial)</span>
                        </div>
                        <div class="cb-toggle-row">
                            <label class="cb-toggle">
                                <input type="checkbox" name="prontera_spa_options[catalogo_beta_show_edge_arrows]" value="1"
                                    <?php checked(!empty($d['catalogo_beta_show_edge_arrows'])); ?> onchange="updateCBPreview()">
                                <span class="cb-toggle-slider"></span>
                            </label>
                            <span class="cb-toggle-label">Flechas indicadoras flotantes en orillas (‹ / ›)</span>
                        </div>
                        <div class="cb-toggle-row">
                            <label class="cb-toggle">
                                <input type="checkbox" name="prontera_spa_options[catalogo_beta_edge_arrows_autocollapse]" value="1"
                                    <?php checked(!empty($d['catalogo_beta_edge_arrows_autocollapse'])); ?> onchange="updateCBPreview()">
                                <span class="cb-toggle-slider"></span>
                            </label>
                            <span class="cb-toggle-label">Auto-contraer texto de flechas laterales tras inactividad</span>
                        </div>
                        <div class="cb-toggle-row">
                            <label class="cb-toggle">
                                <input type="checkbox" name="prontera_spa_options[catalogo_beta_desktop_contained]" value="1"
                                    <?php checked(!empty($d['catalogo_beta_desktop_contained'])); ?> onchange="updateCBPreview()">
                                <span class="cb-toggle-slider"></span>
                            </label>
                            <span class="cb-toggle-label">🖥Reservar espacio lateral solo en Desktop para flechas (Contención & Sneak Peek elegante)</span>
                        </div>
                        <div style="background:var(--pn-surface, #15171c); border:1px solid var(--pn-border, #262932); border-radius:6px; padding:10px 12px; margin: 12px 0;">
                            <p style="margin:0; font-size:12px; color:var(--pn-text-2, #a1a6b3); display:flex; align-items:center; gap:8px;">
                                <?php echo Prontera_Admin_UI::icon('info', 14); ?>
                                <span><strong style="color:var(--pn-text, #f4f5f7);">Logos y plegado:</strong> La transición de logo texto a isotipo, auto-pliegue móvil y tiempos de colapso se gestionan en <a href="?page=prontera-spa&tab=header&sub=estilos#sec-header-logo" style="color:var(--pn-accent, #d4af5a); text-decoration:underline; font-weight:500;">Header &rarr; Estilos y transiciones</a>.</span>
                            </p>
                        </div>
                    </div>

                    <div style="border-top:1px solid var(--pn-border, #262932); padding-top:16px; margin-top:16px;">
                        <label style="color:var(--pn-text, #f4f5f7); font-size:12px; font-weight:500; display:block; margin-bottom:12px;">
                            Controles de flechas y auto-transparencia por inactividad
                        </label>
                        <div style="margin-bottom:14px;">
                            <?php
                            echo Prontera_Admin_UI::render_visual_select([
                                'name'     => 'prontera_spa_options[catalogo_beta_swipe_font_family]',
                                'value'    => $d['catalogo_beta_swipe_font_family'] ?? 'Montserrat',
                                'cols'     => 4,
                                'label'    => 'Fuente de indicadores y swipes horizontales',
                                'onchange' => 'updateCBPreview()',
                                'options'  => [
                                    'Montserrat'        => ['title' => 'Montserrat', 'sub' => 'Geométrica', 'preview' => '<span style="font-family:Montserrat,sans-serif;font-size:18px;font-weight:600;color:var(--pn-text);">Aa</span>'],
                                    'Inter'             => ['title' => 'Inter', 'sub' => 'UI neutra', 'preview' => '<span style="font-family:Inter,sans-serif;font-size:18px;font-weight:600;color:var(--pn-text);">Aa</span>'],
                                    'Outfit'            => ['title' => 'Outfit', 'sub' => 'Contemporánea', 'preview' => '<span style="font-family:Outfit,sans-serif;font-size:18px;font-weight:600;color:var(--pn-text);">Aa</span>'],
                                    'Space Grotesk'     => ['title' => 'Space Grotesk', 'sub' => 'Editorial tech', 'preview' => '<span style="font-family:\'Space Grotesk\',sans-serif;font-size:18px;font-weight:600;color:var(--pn-text);">Aa</span>'],
                                    'Roboto'            => ['title' => 'Roboto', 'sub' => 'Neo-grotesca', 'preview' => '<span style="font-family:Roboto,sans-serif;font-size:18px;font-weight:600;color:var(--pn-text);">Aa</span>'],
                                    'DM Sans'           => ['title' => 'DM Sans', 'sub' => 'Bajo contraste', 'preview' => '<span style="font-family:\'DM Sans\',sans-serif;font-size:18px;font-weight:600;color:var(--pn-text);">Aa</span>'],
                                    'Plus Jakarta Sans' => ['title' => 'Plus Jakarta', 'sub' => 'Moderna', 'preview' => '<span style="font-family:\'Plus Jakarta Sans\',sans-serif;font-size:18px;font-weight:600;color:var(--pn-text);">Aa</span>'],
                                ],
                            ]);
                            ?>
                        </div>
                        <div style="margin-bottom:16px;">
                            <?php
                            echo Prontera_Admin_UI::render_visual_select([
                                'name'     => 'prontera_spa_options[catalogo_beta_swipe_font_weight]',
                                'value'    => (string) ($d['catalogo_beta_swipe_font_weight'] ?? '400'),
                                'cols'     => 4,
                                'label'    => 'Peso tipográfico del indicador swipe',
                                'onchange' => 'updateCBPreview()',
                                'options'  => [
                                    '100' => ['title' => '100 · Thin', 'preview' => '<span style="font-size:16px;font-weight:100;color:var(--pn-text);letter-spacing:.08em;">SWIPE</span>'],
                                    '300' => ['title' => '300 · Light', 'preview' => '<span style="font-size:16px;font-weight:300;color:var(--pn-text);letter-spacing:.08em;">SWIPE</span>'],
                                    '400' => ['title' => '400 · Regular', 'preview' => '<span style="font-size:16px;font-weight:400;color:var(--pn-text);letter-spacing:.08em;">SWIPE</span>'],
                                    '500' => ['title' => '500 · Medium', 'preview' => '<span style="font-size:16px;font-weight:500;color:var(--pn-text);letter-spacing:.08em;">SWIPE</span>'],
                                    '600' => ['title' => '600 · SemiBold', 'preview' => '<span style="font-size:16px;font-weight:600;color:var(--pn-text);letter-spacing:.08em;">SWIPE</span>'],
                                    '700' => ['title' => '700 · Bold', 'preview' => '<span style="font-size:16px;font-weight:700;color:var(--pn-text);letter-spacing:.08em;">SWIPE</span>'],
                                    '800' => ['title' => '800 · ExtraBold', 'preview' => '<span style="font-size:16px;font-weight:800;color:var(--pn-text);letter-spacing:.08em;">SWIPE</span>'],
                                ],
                            ]);
                            ?>
                        </div>
                        <div class="cb-admin-grid">
                            <div class="cb-admin-field">
                                 <label>Opacidad Transparente <span class="cb-range-val" id="cb-fade-op-val"><?php echo esc_html($d['catalogo_beta_controls_autofade_opacity'] ?? 20); ?>%</span></label>
                                 <input type="range" name="prontera_spa_options[catalogo_beta_controls_autofade_opacity]" min="0" max="100" step="5"
                                        value="<?php echo esc_attr($d['catalogo_beta_controls_autofade_opacity'] ?? 20); ?>"
                                        oninput="document.getElementById('cb-fade-op-val').textContent=this.value+'%'; updateCBPreview();">
                             </div>
                            <div class="cb-admin-field">
                                <label>Flecha Vertical (Móvil) <span class="cb-range-val" id="cb-v-size-mb-val"><?php echo esc_html($d['catalogo_beta_arrow_vertical_size_mobile'] ?? 14); ?>px</span></label>
                                <input type="range" name="prontera_spa_options[catalogo_beta_arrow_vertical_size_mobile]" min="8" max="48" step="1"
                                       value="<?php echo esc_attr($d['catalogo_beta_arrow_vertical_size_mobile'] ?? 14); ?>"
                                       oninput="document.getElementById('cb-v-size-mb-val').textContent=this.value+'px'; updateCBPreview();">
                            </div>
                            <div class="cb-admin-field">
                                <label>Flecha Vertical (Desktop) <span class="cb-range-val" id="cb-v-size-dt-val"><?php echo esc_html($d['catalogo_beta_arrow_vertical_size_desktop'] ?? 18); ?>px</span></label>
                                <input type="range" name="prontera_spa_options[catalogo_beta_arrow_vertical_size_desktop]" min="8" max="64" step="1"
                                       value="<?php echo esc_attr($d['catalogo_beta_arrow_vertical_size_desktop'] ?? 18); ?>"
                                       oninput="document.getElementById('cb-v-size-dt-val').textContent=this.value+'px'; updateCBPreview();">
                            </div>
                            <div class="cb-admin-field">
                                <label>Flecha Horizontal (Móvil) <span class="cb-range-val" id="cb-h-size-mb-val"><?php echo esc_html($d['catalogo_beta_arrow_horizontal_size_mobile'] ?? 14); ?>px</span></label>
                                <input type="range" name="prontera_spa_options[catalogo_beta_arrow_horizontal_size_mobile]" min="8" max="48" step="1"
                                       value="<?php echo esc_attr($d['catalogo_beta_arrow_horizontal_size_mobile'] ?? 14); ?>"
                                       oninput="document.getElementById('cb-h-size-mb-val').textContent=this.value+'px'; updateCBPreview();">
                            </div>
                            <div class="cb-admin-field">
                                <label>Flecha Horizontal (Desktop) <span class="cb-range-val" id="cb-h-size-dt-val"><?php echo esc_html($d['catalogo_beta_arrow_horizontal_size_desktop'] ?? 20); ?>px</span></label>
                                <input type="range" name="prontera_spa_options[catalogo_beta_arrow_horizontal_size_desktop]" min="8" max="64" step="1"
                                       value="<?php echo esc_attr($d['catalogo_beta_arrow_horizontal_size_desktop'] ?? 20); ?>"
                                       oninput="document.getElementById('cb-h-size-dt-val').textContent=this.value+'px'; updateCBPreview();">
                            </div>
                            <div class="cb-admin-field">
                                <label>Inactividad Transparencia (ms)</label>
                                <input type="number" step="250" min="500" max="30000" name="prontera_spa_options[catalogo_beta_controls_autofade_delay]"
                                       value="<?php echo esc_attr($d['catalogo_beta_controls_autofade_delay'] ?? 2500); ?>" onchange="updateCBPreview()">
                            </div>
                            <div class="cb-admin-field">
                                <label>Opacidad Transparente <span class="cb-range-val" id="cb-fade-op-val"><?php echo esc_html($d['catalogo_beta_controls_autofade_opacity'] ?? 20); ?>%</span></label>
                                <input type="range" name="prontera_spa_options[catalogo_beta_controls_autofade_opacity]" min="0" max="100" step="5"
                                       value="<?php echo esc_attr($d['catalogo_beta_controls_autofade_opacity'] ?? 20); ?>"
                                       oninput="document.getElementById('cb-fade-op-val').textContent=this.value+'%'; updateCBPreview();">
                            </div>
                        </div>

                        <div style="display:flex; flex-wrap:wrap; gap:20px; margin-top:14px;">
                            <div class="cb-toggle-row">
                                <label class="cb-toggle">
                                    <input type="checkbox" name="prontera_spa_options[catalogo_beta_controls_autofade]" value="1"
                                        <?php checked(!empty($d['catalogo_beta_controls_autofade'])); ?> onchange="updateCBPreview()">
                                    <span class="cb-toggle-slider"></span>
                                </label>
                                <span class="cb-toggle-label">Auto-transparencia de controles tras inactividad (Swipe & Scroll)</span>
                            </div>
                        </div>
                    </div>

                    <!-- Contextual Snippet Preview Box Sección 3 -->
                    <div class="cb-snippet-box">
                        <div class="cb-snippet-header">🔍 Recuadro de Vista Previa Contextual: Flecha de Scroll & Sneak Peek</div>
                        <div class="cb-snippet-preview" style="background:#0a0a0a; height:120px; position:relative; overflow:hidden; border-radius:8px;">
                            <div style="font-size:10px; color:#888; text-align:center; padding-top:6px;">Fila 1 (100% Pantalla)</div>
                            <div id="cb-snip3-sneak" style="position:absolute; bottom:0; left:0; right:0; height:20px; background:#141414; border-top:1px solid #333; font-size:9px; color:#666; display:flex; align-items:center; justify-content:center;">
                                Fila Siguiente (Sneak Peek)
                            </div>
                            <div id="cb-snip3-arrow" style="position:absolute; bottom:28px; left:50%; transform:translateX(-50%); background:rgba(20,20,20,0.9); border:1px solid rgba(255,255,255,0.2); color:#c9a84c; padding:3px 10px; border-radius:12px; font-size:10px; font-weight:bold;">
                                ↓
                            </div>
                        </div>
                    </div>
                </div>

                <!-- ═══════════════════════════════════════════════════════════
                     SECCIÓN 4: Interacción de Tarjetas (Hover & Galería)
                ═══════════════════════════════════════════════════════════ -->
                <div id="sec-cat-hover" class="cb-admin-section<?php echo (!$is_sec_visible('catalogo', 'cards')) ? ' hidden-by-filter' : ''; ?>" data-category="catalogo" data-subtab="cards">
                    <h3>
                        <span>Interacción de tarjetas y galería</span>
                        <?php echo Prontera_Admin_UI::scope_badge('both'); ?>
                    </h3>

                    <label style="color:#aaa; font-size:11px; font-weight:600; text-transform:uppercase; letter-spacing:0.05em; display:block; margin-bottom:8px;">
                        Efectos de Hover / Click en Tarjetas:
                    </label>
                    <div class="cb-vgrid cb-vgrid--4col" style="margin-bottom:20px;">
                        <label class="cb-vcard <?php echo ($d['catalogo_beta_hover_effect'] ?? 'none') === 'none' ? 'active' : ''; ?>" onclick="selectVCard(this)">
                            <input type="radio" name="prontera_spa_options[catalogo_beta_hover_effect]" value="none" <?php checked($d['catalogo_beta_hover_effect'] ?? 'none', 'none'); ?> onchange="updateCBPreview()">
                            <div class="cb-vcard-header">
                                <span class="cb-vcard-icon">⏹</span>
                                <span class="cb-vcard-title">Sin Efecto</span>
                            </div>
                            <div class="cb-vcard-desc">Simple e instantáneo.</div>
                        </label>

                        <label class="cb-vcard <?php echo ($d['catalogo_beta_hover_effect'] ?? 'none') === 'lift_shadow' ? 'active' : ''; ?>" onclick="selectVCard(this)">
                            <input type="radio" name="prontera_spa_options[catalogo_beta_hover_effect]" value="lift_shadow" <?php checked($d['catalogo_beta_hover_effect'] ?? 'none', 'lift_shadow'); ?> onchange="updateCBPreview()">
                            <div class="cb-vcard-header">
                                <span class="cb-vcard-icon">⬆</span>
                                <span class="cb-vcard-title">Elevación Suave</span>
                            </div>
                            <div class="cb-vcard-desc">La tarjeta flota sutilmente con sombra profunda.</div>
                        </label>

                        <label class="cb-vcard <?php echo ($d['catalogo_beta_hover_effect'] ?? 'none') === 'scale_image' ? 'active' : ''; ?>" onclick="selectVCard(this)">
                            <input type="radio" name="prontera_spa_options[catalogo_beta_hover_effect]" value="scale_image" <?php checked($d['catalogo_beta_hover_effect'] ?? 'none', 'scale_image'); ?> onchange="updateCBPreview()">
                            <div class="cb-vcard-header">
                                <span class="cb-vcard-icon">🔍</span>
                                <span class="cb-vcard-title">Zoom Imagen</span>
                                <span class="cb-vcard-badge" style="background:#10b981; color:#fff;">Recomendado Minimal</span>
                            </div>
                            <div class="cb-vcard-desc">Zoom progresivo continuo sobre la foto. Diseño limpio y sobrio.</div>
                        </label>

                        <label class="cb-vcard <?php echo ($d['catalogo_beta_hover_effect'] ?? 'none') === 'glow' ? 'active' : ''; ?>" onclick="selectVCard(this)">
                            <input type="radio" name="prontera_spa_options[catalogo_beta_hover_effect]" value="glow" <?php checked($d['catalogo_beta_hover_effect'] ?? 'none', 'glow'); ?> onchange="updateCBPreview()">
                            <div class="cb-vcard-header">
                                <span class="cb-vcard-icon"></span>
                                <span class="cb-vcard-title">Resplandor Dorado</span>
                                <span class="cb-vcard-badge" style="background:#f59e0b; color:#000;">Glowmorphism</span>
                            </div>
                            <div class="cb-vcard-desc">Borde con resplandor neón dorado sutil [Efecto Glow].</div>
                        </label>

                        <label class="cb-vcard <?php echo ($d['catalogo_beta_hover_effect'] ?? 'none') === 'border_beam' ? 'active' : ''; ?>" onclick="selectVCard(this)">
                            <input type="radio" name="prontera_spa_options[catalogo_beta_hover_effect]" value="border_beam" <?php checked($d['catalogo_beta_hover_effect'] ?? 'none', 'border_beam'); ?> onchange="updateCBPreview()">
                            <div class="cb-vcard-header">
                                <span class="cb-vcard-icon"></span>
                                <span class="cb-vcard-title">Línea de Luz & Glow</span>
                                <span class="cb-vcard-badge" style="background:#ef4444; color:#fff;">Efecto IA / Magic Card</span>
                            </div>
                            <div class="cb-vcard-desc">Haz de luz brillante que recorre los bordes (Border Beam / Magic Card UI). Desactivar para estética minimalista.</div>
                        </label>
                    </div>

                    <label style="color:#aaa; font-size:11px; font-weight:600; text-transform:uppercase; letter-spacing:0.05em; display:block; margin-bottom:8px;">
                        Transición a la 2ª Foto del Producto:
                    </label>
                    <div class="cb-vgrid cb-vgrid--3col" style="margin-bottom:18px;">
                        <label class="cb-vcard <?php echo ($d['catalogo_beta_gallery_transition'] ?? 'video_slide') === 'crossfade' ? 'active' : ''; ?>" onclick="selectVCard(this)">
                            <input type="radio" name="prontera_spa_options[catalogo_beta_gallery_transition]" value="crossfade" <?php checked($d['catalogo_beta_gallery_transition'] ?? 'video_slide', 'crossfade'); ?> onchange="updateCBPreview()">
                            <div class="cb-vcard-header">
                                <span class="cb-vcard-icon">🌌</span>
                                <span class="cb-vcard-title">Crossfade Apple</span>
                            </div>
                            <div class="cb-vcard-desc">Desvanecimiento elegante y suave.</div>
                        </label>

                        <label class="cb-vcard <?php echo ($d['catalogo_beta_gallery_transition'] ?? 'video_slide') === 'slide' ? 'active' : ''; ?>" onclick="selectVCard(this)">
                            <input type="radio" name="prontera_spa_options[catalogo_beta_gallery_transition]" value="slide" <?php checked($d['catalogo_beta_gallery_transition'] ?? 'video_slide', 'slide'); ?> onchange="updateCBPreview()">
                            <div class="cb-vcard-header">
                                <span class="cb-vcard-icon">↔</span>
                                <span class="cb-vcard-title">Slide Horizontal</span>
                            </div>
                            <div class="cb-vcard-desc">Estilo Zara/Asos, la 2ª foto entra deslizándose.</div>
                        </label>

                        <label class="cb-vcard <?php echo ($d['catalogo_beta_gallery_transition'] ?? 'video_slide') === 'zoom' ? 'active' : ''; ?>" onclick="selectVCard(this)">
                            <input type="radio" name="prontera_spa_options[catalogo_beta_gallery_transition]" value="zoom" <?php checked($d['catalogo_beta_gallery_transition'] ?? 'video_slide', 'zoom'); ?> onchange="updateCBPreview()">
                            <div class="cb-vcard-header">
                                <span class="cb-vcard-icon">💥</span>
                                <span class="cb-vcard-title">Zoom & Swap</span>
                            </div>
                            <div class="cb-vcard-desc">Efecto dinámico editorial con escalado.</div>
                        </label>

                        <label class="cb-vcard <?php echo ($d['catalogo_beta_gallery_transition'] ?? 'video_slide') === 'video_slide' ? 'active' : ''; ?>" onclick="selectVCard(this)">
                            <input type="radio" name="prontera_spa_options[catalogo_beta_gallery_transition]" value="video_slide" <?php checked($d['catalogo_beta_gallery_transition'] ?? 'video_slide', 'video_slide'); ?> onchange="updateCBPreview()">
                            <div class="cb-vcard-header">
                                <span class="cb-vcard-icon">🎬</span>
                                <span class="cb-vcard-title">Imagen → Video → Slide</span>
                            </div>
                            <div class="cb-vcard-desc">Foto principal, a los 2 s el video (queda ahí). En hover/mantener: vuelve la foto y pasa rápido por la galería.</div>
                        </label>
                    </div>

                    <div class="cb-admin-grid" style="margin-bottom:16px;">
                        <div class="cb-admin-field">
                            <label>Intervalo Auto-Galería (segundos)</label>
                            <select name="prontera_spa_options[catalogo_beta_auto_gallery_interval]" onchange="updateCBPreview()">
                                <option value="3" <?php selected($d['catalogo_beta_auto_gallery_interval'] ?? 5, 3); ?>>3 segundos (Rápido)</option>
                                <option value="5" <?php selected($d['catalogo_beta_auto_gallery_interval'] ?? 5, 5); ?>>5 segundos (Recomendado)</option>
                                <option value="8" <?php selected($d['catalogo_beta_auto_gallery_interval'] ?? 5, 8); ?>>8 segundos (Sutil)</option>
                            </select>
                        </div>
                    </div>

                    <div style="display:flex; flex-wrap:wrap; gap:20px; margin-bottom:16px;">
                        <div class="cb-toggle-row">
                            <label class="cb-toggle">
                                <input type="checkbox" name="prontera_spa_options[catalogo_beta_enable_secondary_img]" value="1"
                                    <?php checked(!empty($d['catalogo_beta_enable_secondary_img'])); ?> onchange="updateCBPreview()">
                                <span class="cb-toggle-slider"></span>
                            </label>
                            <span class="cb-toggle-label">Activar 2ª foto en hover / touch</span>
                        </div>
                        <div class="cb-toggle-row">
                            <label class="cb-toggle">
                                <input type="checkbox" name="prontera_spa_options[catalogo_beta_auto_gallery_desktop]" value="1"
                                    <?php checked(!empty($d['catalogo_beta_auto_gallery_desktop'])); ?> onchange="updateCBPreview()">
                                <span class="cb-toggle-slider"></span>
                            </label>
                            <span class="cb-toggle-label">Auto-Galería Desktop</span>
                        </div>
                        <div class="cb-toggle-row">
                            <label class="cb-toggle">
                                <input type="checkbox" name="prontera_spa_options[catalogo_beta_show_gallery_dots]" value="1"
                                    <?php checked(!empty($d['catalogo_beta_show_gallery_dots'])); ?> onchange="updateCBPreview()">
                                <span class="cb-toggle-slider"></span>
                            </label>
                            <span class="cb-toggle-label">Mostrar circulitos indicadores de fotos (Galería Dots)</span>
                        </div>
                        <div class="cb-toggle-row">
                            <label class="cb-toggle">
                                <input type="checkbox" name="prontera_spa_options[catalogo_beta_auto_gallery_mobile]" value="1"
                                    <?php checked(!empty($d['catalogo_beta_auto_gallery_mobile'])); ?> onchange="updateCBPreview()">
                                <span class="cb-toggle-slider"></span>
                            </label>
                            <span class="cb-toggle-label">Auto-Galería Mobile</span>
                        </div>
                    </div>

                    <!-- Contextual Snippet Preview Box Sección 4 -->
                    <div class="cb-snippet-box">
                        <div class="cb-snippet-header">🔍 Recuadro de Vista Previa Contextual: Prueba Interactivamente el Hover aquí (Posá el Mouse)</div>
                        <div class="cb-snippet-preview" style="background:#0a0a0a; display:flex; justify-content:center; padding:20px;">
                            <div id="cb-snip4-card" style="width:160px; background:#141414; border-radius:10px; overflow:hidden; transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease, opacity 0.15s ease; cursor:pointer;" onmouseenter="this.classList.add('hover-test')" onmouseleave="this.classList.remove('hover-test')">
                                <div style="width:100%; aspect-ratio:4/5; background:#1a1a2e; position:relative; overflow:hidden;">
                                    <img id="cb-snip4-img1" src="https://images.unsplash.com/photo-1544441893-675973e31985?w=300&q=80" style="width:100%; height:100%; object-fit:cover; transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease, opacity 0.15s ease; position:absolute; inset:0;">
                                    <img id="cb-snip4-img2" src="https://images.unsplash.com/photo-1551028719-00167b16eac5?w=300&q=80" style="width:100%; height:100%; object-fit:cover; transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease, opacity 0.15s ease; position:absolute; inset:0; opacity:0;">
                                </div>
                                <div style="padding:8px; text-align:center;">
                                    <div style="font-size:11px; font-weight:bold; color:#fff;">Pasa el mouse aquí</div>
                                    <div style="font-size:10px; color:#c9a84c;">Probar Hover & Galería</div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- ═══════════════════════════════════════════════════════════
                     SECCIÓN 4.5: Entrega Inmediata & Disponibilidad de Stock / Venta
                ═══════════════════════════════════════════════════════════ -->
                <div id="sec-cat-stock" class="cb-admin-section<?php echo (!$is_sec_visible('catalogo', 'cards')) ? ' hidden-by-filter' : ''; ?>" data-category="catalogo" data-subtab="cards">
                    <h3>
                        <span>Entrega inmediata y estado de stock</span>
                        <?php echo Prontera_Admin_UI::scope_badge('both'); ?>
                    </h3>
                    <p style="color:#888; font-size:12px; margin-top:-10px; margin-bottom:14px;">Configurá cómo se entienden y muestran los productos con entrega inmediata, sin stock o con venta pausada en el catálogo:</p>

                    <!-- FILTRO DE PRODUCTOS SIN STOCK (OUT OF STOCK) -->
                    <label style="color:#aaa; font-size:11px; font-weight:600; text-transform:uppercase; letter-spacing:0.05em; display:block; margin-bottom:8px;">
                        Comportamiento de Productos Agotados / Sin Stock:
                    </label>
                    <div class="cb-vgrid cb-vgrid--2col" style="margin-bottom:20px;">
                        <label class="cb-vcard <?php echo empty($d['catalogo_beta_hide_out_of_stock']) ? 'active' : ''; ?>" onclick="selectVCard(this)">
                            <input type="radio" name="prontera_spa_options[catalogo_beta_hide_out_of_stock]" value="0" <?php checked(empty($d['catalogo_beta_hide_out_of_stock'])); ?> onchange="updateCBPreview()">
                            <div class="cb-vcard-header">
                                <span class="cb-vcard-icon">🏷</span>
                                <span class="cb-vcard-title">Mostrar con Badge (Default OFF)</span>
                                <span class="cb-vcard-badge">Recomendado</span>
                            </div>
                            <div class="cb-vcard-desc">Los productos sin stock se muestran en el catálogo con badge "SIN STOCK", imagen atenuada y botón de compra deshabilitado.</div>
                        </label>

                        <label class="cb-vcard <?php echo !empty($d['catalogo_beta_hide_out_of_stock']) ? 'active' : ''; ?>" onclick="selectVCard(this)">
                            <input type="radio" name="prontera_spa_options[catalogo_beta_hide_out_of_stock]" value="1" <?php checked(!empty($d['catalogo_beta_hide_out_of_stock'])); ?> onchange="updateCBPreview()">
                            <div class="cb-vcard-header">
                                <span class="cb-vcard-icon">👁‍🗨</span>
                                <span class="cb-vcard-title">Ocultar del Catálogo (ON)</span>
                                <span class="cb-vcard-badge">Filtro Automático</span>
                            </div>
                            <div class="cb-vcard-desc">Excluye automáticamente de la grilla de productos todos los ítems que no tengan existencias.</div>
                        </label>
                    </div>

                    <!-- FILTRO DE PRODUCTOS CON VENTA DESHABILITADA -->
                    <label style="color:#aaa; font-size:11px; font-weight:600; text-transform:uppercase; letter-spacing:0.05em; display:block; margin-bottom:8px;">
                        Comportamiento de Productos con Venta Deshabilitada / Pausada:
                    </label>
                    <div class="cb-vgrid cb-vgrid--2col" style="margin-bottom:20px;">
                        <label class="cb-vcard <?php echo empty($d['catalogo_beta_hide_disabled_sale']) ? 'active' : ''; ?>" onclick="selectVCard(this)">
                            <input type="radio" name="prontera_spa_options[catalogo_beta_hide_disabled_sale]" value="0" <?php checked(empty($d['catalogo_beta_hide_disabled_sale'])); ?> onchange="updateCBPreview()">
                            <div class="cb-vcard-header">
                                <span class="cb-vcard-icon">🔒</span>
                                <span class="cb-vcard-title">Mostrar con Badge (Default OFF)</span>
                                <span class="cb-vcard-badge">Exhibición</span>
                            </div>
                            <div class="cb-vcard-desc">Los productos marcados con "Deshabilitar Venta" se exhiben con badge "NO DISPONIBLE" y compra bloqueada.</div>
                        </label>

                        <label class="cb-vcard <?php echo !empty($d['catalogo_beta_hide_disabled_sale']) ? 'active' : ''; ?>" onclick="selectVCard(this)">
                            <input type="radio" name="prontera_spa_options[catalogo_beta_hide_disabled_sale]" value="1" <?php checked(!empty($d['catalogo_beta_hide_disabled_sale'])); ?> onchange="updateCBPreview()">
                            <div class="cb-vcard-header">
                                <span class="cb-vcard-icon">🚫</span>
                                <span class="cb-vcard-title">Ocultar del Catálogo (ON)</span>
                                <span class="cb-vcard-badge">Oculto</span>
                            </div>
                            <div class="cb-vcard-desc">Excluye de la grilla aquellos productos que el administrador ha pausado para la venta.</div>
                        </label>
                    </div>

                    <!-- PERSONALIZACIÓN DEL BADGE ENTREGA INMEDIATA -->
                    <div style="background: rgba(16, 185, 129, 0.08); border: 1px solid rgba(16, 185, 129, 0.25); border-radius: 8px; padding: 14px 18px; margin-bottom: 20px;">
                        <div class="cb-toggle-row" style="margin-bottom: 12px;">
                            <label class="cb-toggle">
                                <input type="checkbox" name="prontera_spa_options[catalogo_beta_badge_inmediata_enabled]" value="1"
                                    <?php checked(!empty($d['catalogo_beta_badge_inmediata_enabled'])); ?> onchange="updateCBPreview()">
                                <span class="cb-toggle-slider"></span>
                            </label>
                            <span class="cb-toggle-label" style="font-weight:700; color:#fff; font-size:13px;">
                                Mostrar badge flotante "Entrega Inmediata" en tarjetas y ficha de producto
                            </span>
                        </div>
                        <div style="display:grid; grid-template-columns: 2fr 1fr 1fr; gap:12px; align-items:flex-end;">
                            <div>
                                <label style="font-size:11px; color:#aaa; display:block; margin-bottom:4px;">Texto del Badge:</label>
                                <input type="text" name="prontera_spa_options[catalogo_beta_badge_inmediata_text]" value="<?php echo esc_attr($d['catalogo_beta_badge_inmediata_text'] ?? 'Entrega Inmediata'); ?>" style="width:100%; background:#0c0c18; color:#fff; border:1px solid #333; border-radius:6px; padding:7px 10px; font-size:12px;">
                            </div>
                            <div>
                                <label style="font-size:11px; color:#aaa; display:block; margin-bottom:4px;">Color Fondo:</label>
                                <input type="color" name="prontera_spa_options[catalogo_beta_badge_inmediata_bg]" value="<?php echo esc_attr($d['catalogo_beta_badge_inmediata_bg'] ?? '#10b981'); ?>" style="width:100%; height:34px; background:#0c0c18; border:1px solid #333; border-radius:6px; padding:2px; cursor:pointer;">
                            </div>
                            <div>
                                <label style="font-size:11px; color:#aaa; display:block; margin-bottom:4px;">Color Texto:</label>
                                <input type="color" name="prontera_spa_options[catalogo_beta_badge_inmediata_color]" value="<?php echo esc_attr($d['catalogo_beta_badge_inmediata_color'] ?? '#ffffff'); ?>" style="width:100%; height:34px; background:#0c0c18; border:1px solid #333; border-radius:6px; padding:2px; cursor:pointer;">
                            </div>
                        </div>
                        <p style="color:#a0a0c0; font-size:11px; margin-top:10px; line-height:1.4;">
                            ℹPara marcar un producto individual como Entrega Inmediata o Deshabilitar su venta, editá el producto en WooCommerce (pestaña General), o usá <strong>Edición Rápida / Masiva</strong> en la lista de Productos.
                        </p>
                    </div>
                </div>

                <!-- ═══════════════════════════════════════════════════════════
                     SECCIÓN 5: Precios, Cuotas & Formato Visual
                ═══════════════════════════════════════════════════════════ -->
                <div id="sec-cat-pricing" class="cb-admin-section<?php echo (!$is_sec_visible('pricing', 'pricing')) ? ' hidden-by-filter' : ''; ?>" data-category="pricing" data-subtab="pricing">
                    <h3>
                        <span>Precios, cuotas y formato visual</span>
                        <?php echo Prontera_Admin_UI::scope_badge('global'); ?>
                    </h3>

                    <!-- FORMATO DE TEXTO Y COLORES DE PRECIOS -->
                    <div style="background: #141424; border: 1px solid #282844; border-radius: 10px; padding: 16px; margin-bottom: 20px;">
                        <h4 style="margin: 0 0 14px 0; color: #00d4aa; font-size: 13px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em;">🏷Textos y Colores de Precios en Tienda</h4>
                        <div class="cb-admin-grid" style="margin-bottom: 14px;">
                            <div class="cb-admin-field">
                                <label>Texto "en efectivo"</label>
                                <input type="text" name="prontera_spa_options[pricing_cash_label]" value="<?php echo esc_attr($d['pricing_cash_label'] ?? 'en efectivo'); ?>" onchange="updateCBPreview()">
                            </div>
                            <div class="cb-admin-field">
                                <label>Texto antes de cuota</label>
                                <input type="text" name="prontera_spa_options[pricing_installment_prefix]" value="<?php echo esc_attr($d['pricing_installment_prefix'] ?? 'pagos de'); ?>" onchange="updateCBPreview()">
                            </div>
                            <div class="cb-admin-field">
                                <label>Prefijo del total</label>
                                <input type="text" name="prontera_spa_options[pricing_total_prefix]" value="<?php echo esc_attr($d['pricing_total_prefix'] ?? '('); ?>" onchange="updateCBPreview()">
                            </div>
                            <div class="cb-admin-field">
                                <label>Sufijo del total</label>
                                <input type="text" name="prontera_spa_options[pricing_total_suffix]" value="<?php echo esc_attr($d['pricing_total_suffix'] ?? ')'); ?>" onchange="updateCBPreview()">
                            </div>
                        </div>
                        <div class="cb-admin-grid">
                            <div class="cb-admin-field">
                                <label>Color del precio en efectivo</label>
                                <div class="cb-color-row">
                                    <input type="color" value="<?php echo esc_attr($d['catalogo_beta_price_color'] ?? ($d['pricing_cash_color'] ?? '#a8f0c6')); ?>" onchange="this.nextElementSibling.value=this.value; updateCBPreview();">
                                    <input type="text" name="prontera_spa_options[catalogo_beta_price_color]" value="<?php echo esc_attr($d['catalogo_beta_price_color'] ?? ($d['pricing_cash_color'] ?? '#a8f0c6')); ?>" onchange="this.previousElementSibling.value=this.value; updateCBPreview();">
                                </div>
                            </div>
                            <div class="cb-admin-field">
                                <label>Color de las cuotas</label>
                                <div class="cb-color-row">
                                    <input type="color" value="<?php echo esc_attr($d['catalogo_beta_installment_color'] ?? ($d['pricing_installment_color'] ?? '#FFD700')); ?>" onchange="this.nextElementSibling.value=this.value; updateCBPreview();">
                                    <input type="text" name="prontera_spa_options[catalogo_beta_installment_color]" value="<?php echo esc_attr($d['catalogo_beta_installment_color'] ?? ($d['pricing_installment_color'] ?? '#FFD700')); ?>" onchange="this.previousElementSibling.value=this.value; updateCBPreview();">
                                </div>
                            </div>
                            <div class="cb-admin-field">
                                <label>Color texto complementario</label>
                                <div class="cb-color-row">
                                    <input type="color" value="<?php echo esc_attr($d['pricing_text_color'] ?? '#ffffff'); ?>" onchange="this.nextElementSibling.value=this.value; updateCBPreview();">
                                    <input type="text" name="prontera_spa_options[pricing_text_color]" value="<?php echo esc_attr($d['pricing_text_color'] ?? '#ffffff'); ?>" onchange="this.previousElementSibling.value=this.value; updateCBPreview();">
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- TOGGLE CRÍTICO DE MOSTRAR CUOTAS -->
                    <div style="background: rgba(201, 168, 76, 0.08); border: 1px solid rgba(201, 168, 76, 0.3); border-radius: 8px; padding: 14px 18px; margin-bottom: 20px;">
                        <div class="cb-toggle-row">
                            <label class="cb-toggle">
                                <input type="checkbox" name="prontera_spa_options[catalogo_beta_show_installments]" value="1"
                                    <?php checked(!empty($d['catalogo_beta_show_installments'])); ?> onchange="updateCBPreview()">
                                <span class="cb-toggle-slider"></span>
                            </label>
                            <span class="cb-toggle-label" style="font-weight:700; color:#fff; font-size:14px;">
                                💳 Mostrar información de cuotas / pagos (Ej: 6 pagos de $15.238)
                            </span>
                        </div>
                    </div>

                    <!-- Dirección de Plegado -->
                    <label style="color:#aaa; font-size:11px; font-weight:600; text-transform:uppercase; letter-spacing:0.05em; display:block; margin-bottom:8px;">
                        Dirección del Plegado de Precio / Cuotas:
                    </label>
                    <div class="cb-vgrid cb-vgrid--2col" style="margin-bottom:20px;">
                        <label class="cb-vcard <?php echo ($d['catalogo_beta_price_fold_direction'] ?? 'unmerged_to_merged') === 'unmerged_to_merged' ? 'active' : ''; ?>" onclick="selectVCard(this)">
                            <input type="radio" name="prontera_spa_options[catalogo_beta_price_fold_direction]" value="unmerged_to_merged" <?php checked($d['catalogo_beta_price_fold_direction'] ?? 'unmerged_to_merged', 'unmerged_to_merged'); ?> onchange="updateCBPreview()">
                            <div class="cb-vcard-header">
                                <span class="cb-vcard-icon">⬇</span>
                                <span class="cb-vcard-title">Desplegado ➔ Plegado (Normal)</span>
                            </div>
                            <div class="cb-vcard-desc">El precio empieza desplegado con las cuotas visibles y se pliega a un badge compacto tras el retraso.</div>
                            <div class="cb-vcard-demo">
                                <span style="color:#a8f0c6; font-weight:bold;">$89.000 (6 pagos)</span> ➔ <span style="color:#c9a84c;">$89.000</span>
                            </div>
                        </label>

                        <label class="cb-vcard <?php echo ($d['catalogo_beta_price_fold_direction'] ?? 'unmerged_to_merged') === 'merged_to_unmerged' ? 'active' : ''; ?>" onclick="selectVCard(this)">
                            <input type="radio" name="prontera_spa_options[catalogo_beta_price_fold_direction]" value="merged_to_unmerged" <?php checked($d['catalogo_beta_price_fold_direction'] ?? 'unmerged_to_merged', 'merged_to_unmerged'); ?> onchange="updateCBPreview()">
                            <div class="cb-vcard-header">
                                <span class="cb-vcard-icon">⬆</span>
                                <span class="cb-vcard-title">Plegado ➔ Desplegado (Inverso)</span>
                            </div>
                            <div class="cb-vcard-desc">El precio empieza como un badge compacto y se despliega mostrando cuotas al scrollear o parar.</div>
                            <div class="cb-vcard-demo">
                                <span style="color:#c9a84c;">$89.000</span> ➔ <span style="color:#a8f0c6; font-weight:bold;">$89.000 (6 pagos)</span>
                            </div>
                        </label>
                        </label>
                    </div>

                    <div class="cb-admin-grid" style="margin-bottom:16px;">
                        <div class="cb-admin-field">
                            <label>Retraso Plegado Precio (ms)</label>
                            <input type="number" step="50" min="0" max="5000" name="prontera_spa_options[catalogo_beta_price_merge_delay]"
                                   value="<?php echo esc_attr($d['catalogo_beta_price_merge_delay'] ?? 600); ?>" onchange="updateCBPreview()">
                        </div>
                        <div class="cb-admin-field">
                            <label>Inactividad Despliegue (ms)</label>
                            <input type="number" step="1000" min="1000" max="120000" name="prontera_spa_options[catalogo_beta_price_unmerge_timeout]"
                                   value="<?php echo esc_attr($d['catalogo_beta_price_unmerge_timeout'] ?? 20000); ?>" onchange="updateCBPreview()">
                        </div>
                        <div class="cb-admin-field">
                            <label>Duración Animación Texto (s)</label>
                            <input type="number" step="0.05" min="0.1" max="3" name="prontera_spa_options[catalogo_beta_anim_duration]"
                                   value="<?php echo esc_attr($d['catalogo_beta_anim_duration'] ?? 0.45); ?>" onchange="updateCBPreview()">
                        </div>
                        <div class="cb-admin-field">
                            <label>Duración Animación Título (s)</label>
                            <input type="number" step="0.1" min="0.2" max="5.0" name="prontera_spa_options[catalogo_beta_title_anim_duration]"
                                   value="<?php echo esc_attr($d['catalogo_beta_title_anim_duration'] ?? 1.2); ?>" onchange="updateCBPreview()">
                        </div>
                        <div class="cb-admin-field">
                            <label>Tiempo Pliegue Flechas Laterales (ms)</label>
                            <input type="number" step="100" min="500" max="15000" name="prontera_spa_options[catalogo_beta_edge_collapse_timeout]"
                                   value="<?php echo esc_attr($d['catalogo_beta_edge_collapse_timeout'] ?? 2500); ?>" onchange="updateCBPreview()">
                        </div>
                    </div>

                    <!-- Selector Visual de Animación del Título de Productos -->
                    <div style="margin-top:24px; border-top:1px solid #2d2d48; padding-top:20px;">
                        <label style="color:#c9a84c; font-size:12px; font-weight:700; text-transform:uppercase; letter-spacing:0.05em; display:block; margin-bottom:4px;">
                            Efecto de Animación del Título del Producto:
                        </label>
                        <div style="font-size:12px; color:#aaa; margin-bottom:14px;">
                            Elegí el efecto de aparición cuando una fila de productos entra en la pantalla. <em>Nota: El nombre del producto queda fijo y permanente una vez finalizada la animación (sin reinicio).</em>
                        </div>

                        <?php
                        $curr_title_anim = $d['catalogo_beta_text_animation'] ?? (!empty($d['catalogo_beta_title_overlay_anim']) ? 'title_overlay' : 'slide_fade');
                        $title_anims_data = [
                            'price_unfold' => [
                                'name' => 'Despliegue Cápsula (Estilo Precio)',
                                'sub'  => 'Surge como una cápsula compacta y se despliega horizontalmente revelando el texto.',
                                'badge'=> 'Recomendado',
                                'demo' => '<div style="background:rgba(201,168,76,0.18); border:1px solid #c9a84c; color:#c9a84c; border-radius:12px; padding:3px 10px; font-size:11px; font-weight:700; white-space:nowrap; overflow:hidden; animation:vAnimPriceUnfold 2.5s infinite ease-in-out;">$ 45.000 CAMPERA</div>',
                            ],
                            'title_overlay' => [
                                'name' => '⬇Caída Overlay desde Foto',
                                'sub'  => 'El título aparece dorado sobre la foto y desciende aterrizando suavemente.',
                                'badge'=> 'Editorial',
                                'demo' => '<span style="font-size:11px; font-weight: 600; animation:vAnimTitleOverlay 2.5s infinite ease-in-out;">PROD EN FOTO ➔ FINAL</span>',
                            ],
                            'slide_fade' => [
                                'name' => '↗Deslizamiento & Fade (Slide)',
                                'sub'  => 'Desplazamiento vertical fluido ascendente desde abajo con desvanecimiento alfa.',
                                'badge'=> 'Fluido',
                                'demo' => '<span style="font-size:11px; font-weight:700; color:#fff; animation:vAnimSlideFade 2.5s infinite ease-out;">▲ TOP SILK $32.000</span>',
                            ],
                            'blur_in' => [
                                'name' => '💡 Enfoque Neón (Blur-In) [Efecto Glow]',
                                'sub'  => 'Efecto óptico de cristal desenfocado con resplandor neón que se enfoca nítido.',
                                'badge'=> 'Efecto Glow',
                                'demo' => '<span style="font-size:11px; font-weight: 600; animation:vAnimBlurIn 2.5s infinite ease-in-out;">VESTIDO VELVET</span>',
                            ],
                            'mask_reveal' => [
                                'name' => '🎭 Cortina Editorial (Mask Reveal)',
                                'sub'  => 'Develado limpio estilo editorial de moda de abajo hacia arriba con corte.',
                                'badge'=> 'Recomendado Editorial',
                                'demo' => '<span style="font-size:11px; font-weight: 600; color:#00d4aa; border-bottom:2px solid #00d4aa; animation:vAnimMaskReveal 2.5s infinite ease-in-out;">MASK REVEAL</span>',
                            ],
                            'elastic_pop' => [
                                'name' => '🎈 Pop Elástico (Spring Bounce)',
                                'sub'  => 'Emerge con un suave rebote elástico dinámico de escala y amortiguación física.',
                                'badge'=> 'Dinámico',
                                'demo' => '<span style="font-size:11px; font-weight: 600; color:#fbbf24; animation:vAnimElasticPop 2.5s infinite cubic-bezier(0.175,0.885,0.32,1.275);">POP! $ 28.500</span>',
                            ],
                            'typewriter_glow' => [
                                'name' => '⌨Máquina de Escribir (Typewriter Glow) [Efecto IA]',
                                'sub'  => 'Escritura rápida letra por letra con halo de luz y cursor parpadeante estilo AI terminal.',
                                'badge'=> 'Efecto IA',
                                'demo' => '<span style="font-size:11px; font-weight:700; white-space:nowrap; overflow:hidden; display:inline-block; border-right:2px solid #00d4aa; font-family:monospace; animation:vAnimTypewriterGlow 2.5s infinite steps(12);">PRONTERA_</span>',
                            ],
                            'flip_3d' => [
                                'name' => '🔄 Giro Flip 3D',
                                'sub'  => 'Rotación tridimensional sobre el eje superior que cae y se asienta de frente.',
                                'badge'=> '3D',
                                'demo' => '<span style="font-size:11px; font-weight: 600; color:#38bdf8; display:inline-block; animation:vAnimFlip3D 2.5s infinite ease-out;">3D FLIP ROTATE</span>',
                            ],
                            'shine_sweep' => [
                                'name' => '🌟 Barrido Shimmer / Brillo Neón [Efecto IA Beam]',
                                'sub'  => 'Un haz de luz brillante que recorre el texto (Light beam sweep).',
                                'badge'=> 'Efecto IA Beam',
                                'demo' => '<span style="font-size:11px; font-weight: 600; color:#fff; background:linear-gradient(90deg, #c9a84c 0%, #fff 50%, #c9a84c 100%); background-size:120px 100%; -webkit-background-clip:text; -webkit-text-fill-color:transparent; animation:vAnimShineSweep 2.5s infinite linear;">DESTELLO GOLD</span>',
                            ],
                            'none' => [
                                'name' => '🛑 Sin Animación (Estático)',
                                'sub'  => 'El título y los precios aparecen de forma instantánea sin transiciones ni retrasos.',
                                'badge'=> 'Recomendado Minimal',
                                'demo' => '<span style="font-size:11px; font-weight:700; color:#888;">ESTÁTICO DIRECTO</span>',
                            ],
                        ];
                        $active_anim_info = $title_anims_data[$curr_title_anim] ?? $title_anims_data['price_unfold'];
                        ?>
                        <div class="prontera-collapsible-picker" id="picker-title-anim">
                            <!-- Cabecera Plegada con Previsualización Real en Vivo -->
                            <div class="pcp-header" onclick="togglePronteraPicker('picker-title-anim')">
                                <div class="pcp-current-info">
                                    <span class="pcp-current-badge">Efecto Seleccionado</span>
                                    <strong class="pcp-current-title"><?php echo esc_html($active_anim_info['name']); ?></strong>
                                    <span class="pcp-current-desc"><?php echo esc_html($active_anim_info['sub']); ?></span>
                                </div>
                                <div class="pcp-current-preview">
                                    <?php echo $active_anim_info['demo']; ?>
                                </div>
                                <button type="button" class="pcp-toggle-btn">
                                    <span class="pcp-btn-text" data-text-open="Cambiar Animación (10 estilos)" data-text-close="Plegar Menú">Cambiar Animación (10 estilos)</span>
                                    <span class="pcp-btn-icon">▼</span>
                                </button>
                            </div>

                            <!-- Listado Desplegable con Grilla de Resultados en Vivo -->
                            <div class="pcp-body">
                                <div style="font-size:11px; color:#94a3b8; margin-bottom:12px; display:flex; align-items:center; justify-content:space-between;">
                                    <span>Haz clic sobre cualquier estilo para aplicarlo en el catálogo y ver la previsualización:</span>
                                    <span style="color:#00d4aa; font-weight:700;">10 Efectos Disponibles</span>
                                </div>
                                <div class="pcp-grid">
                                    <?php foreach ($title_anims_data as $tak => $tav): 
                                        $is_active = ($curr_title_anim === $tak);
                                    ?>
                                        <div class="pcp-card <?php echo $is_active ? 'active' : ''; ?>" 
                                             data-title="<?php echo esc_attr($tav['name']); ?>" 
                                             data-desc="<?php echo esc_attr($tav['sub']); ?>"
                                             onclick="selectPronteraPickerCard(this, 'picker-title-anim')">
                                            <input type="radio" name="prontera_spa_options[catalogo_beta_text_animation]" value="<?php echo esc_attr($tak); ?>" <?php checked($curr_title_anim, $tak); ?>>
                                            <div class="pcp-card-header">
                                                <span class="pcp-card-title"><?php echo esc_html($tav['name']); ?></span>
                                                <span class="pcp-card-badge"><?php echo esc_html($tav['badge']); ?></span>
                                            </div>
                                            <div class="pcp-card-desc"><?php echo esc_html($tav['sub']); ?></div>
                                            <div class="pcp-card-preview">
                                                <?php echo $tav['demo']; ?>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Contextual Snippet Preview Box Sección 5 -->
                    <div class="cb-snippet-box">
                        <div class="cb-snippet-header">🔍 Recuadro de Vista Previa Contextual: Plegado de Precios y Animación de Título</div>
                        <div class="cb-snippet-preview" style="background:#0a0a0a; padding:16px; border-radius:8px;">
                            <div id="cb-snip5-box" style="background:#141414; padding:10px; border-radius:6px;">
                                <div style="font-size:11px; color:#aaa; margin-bottom:4px;">Vista Previa de Título & Precio:</div>
                                <div id="cb-snip5-title" style="font-size:14px; font-weight:700; color:#fff; margin-bottom:4px;">Vestido Velvet SPA</div>
                                <div id="cb-snip5-price" style="font-size:15px; font-weight:bold; color:#a8f0c6; margin-top:4px;">$89.000 <span style="font-size:10px; color:#aaa;">en Transferencia</span></div>
                                <div id="cb-snip5-inst" style="font-size:11px; color:#FFD700; margin-top:2px;">6 pagos de $21.190 ($127.140)</div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- ═══════════════════════════════════════════════════════════
                     SECCIÓN 6: Tipografía & Escalas con Recuadro Aislado (Snippets)
                ═══════════════════════════════════════════════════════════ -->
                <div id="sec-cat-design" class="cb-admin-section<?php echo (!$is_sec_visible('design', 'typography')) ? ' hidden-by-filter' : ''; ?>" data-category="design" data-subtab="typography">
                    <h3>
                        <span>Tipografía y escalado desktop</span>
                        <?php echo Prontera_Admin_UI::scope_badge('both'); ?>
                    </h3>

                    <div style="margin-bottom:16px;">
                        <?php
                        $font_vopts = [];
                        foreach ($fonts as $font_val => $font_label) {
                            $font_vopts[$font_val] = [
                                'title'   => $font_label,
                                'preview' => '<div style="font-family:\'' . esc_attr($font_val) . '\',sans-serif;text-align:center;"><div style="font-size:18px;font-weight:500;color:var(--pn-text);line-height:1.1;">Aa</div><div style="font-size:10px;color:var(--pn-text-3);">Campera</div></div>',
                            ];
                        }
                        echo Prontera_Admin_UI::render_visual_select([
                            'name'     => 'prontera_spa_options[catalogo_beta_font_family]',
                            'value'    => $d['catalogo_beta_font_family'],
                            'cols'     => 4,
                            'label'    => 'Familia tipográfica global',
                            'onchange' => 'updateCBPreview()',
                            'options'  => $font_vopts,
                        ]);
                        ?>
                    </div>

                    <div style="margin-bottom:16px;">
                        <?php
                        $weight_vopts = [];
                        foreach (['300' => 'Light', '400' => 'Regular', '500' => 'Medium', '600' => 'SemiBold', '700' => 'Bold', '800' => 'ExtraBold'] as $w => $wl) {
                            $weight_vopts[$w] = [
                                'title'   => $wl . ' ' . $w,
                                'preview' => '<div style="font-size:16px;font-weight:' . intval($w) . ';color:var(--pn-text);">Título ' . esc_html($w) . '</div>',
                            ];
                        }
                        echo Prontera_Admin_UI::render_visual_select([
                            'name'     => 'prontera_spa_options[catalogo_beta_font_weight_title]',
                            'value'    => $d['catalogo_beta_font_weight_title'],
                            'cols'     => 3,
                            'label'    => 'Peso de los títulos',
                            'onchange' => 'updateCBPreview()',
                            'options'  => $weight_vopts,
                        ]);
                        ?>
                    </div>

                    <div class="cb-admin-grid" style="margin-bottom:16px;">
                        <div class="cb-admin-field">
                            <label>Tamaño Título <span class="cb-range-val" id="cb-title-size-val"><?php echo esc_html($d['catalogo_beta_font_size_title']); ?>px</span></label>
                            <input type="range" name="prontera_spa_options[catalogo_beta_font_size_title]"
                                   min="10" max="24" step="1"
                                   value="<?php echo esc_attr($d['catalogo_beta_font_size_title']); ?>"
                                   oninput="document.getElementById('cb-title-size-val').textContent=this.value+'px'; updateCBPreview();">
                        </div>
                        <div class="cb-admin-field">
                            <label>Tamaño Precio <span class="cb-range-val" id="cb-price-size-val"><?php echo esc_html($d['catalogo_beta_font_size_price']); ?>px</span></label>
                            <input type="range" name="prontera_spa_options[catalogo_beta_font_size_price]"
                                   min="12" max="32" step="1"
                                   value="<?php echo esc_attr($d['catalogo_beta_font_size_price']); ?>"
                                   oninput="document.getElementById('cb-price-size-val').textContent=this.value+'px'; updateCBPreview();">
                        </div>
                        <div class="cb-admin-field">
                            <label>Border Radius Cards <span class="cb-range-val" id="cb-radius-val"><?php echo esc_html($d['catalogo_beta_border_radius']); ?>px</span></label>
                            <input type="range" name="prontera_spa_options[catalogo_beta_border_radius]"
                                   min="0" max="32" step="1"
                                   value="<?php echo esc_attr($d['catalogo_beta_border_radius']); ?>"
                                   oninput="document.getElementById('cb-radius-val').textContent=this.value+'px'; updateCBPreview();">
                        </div>
                    </div>

                    <div style="border-top:1px solid #2d2d48; padding-top:16px; margin-top:16px;">
                        <label style="color:#c9a84c; font-size:12px; font-weight:700; text-transform:uppercase; letter-spacing:0.05em; display:block; margin-bottom:12px;">
                            Aumentos Porcentuales Granulares en Desktop (respecto a Mobile):
                        </label>
                        <div class="cb-admin-grid">
                            <div class="cb-admin-field">
                                <label>Aumento Título Desktop <span class="cb-range-val" id="cb-scale-title-val">+<?php echo esc_html($d['catalogo_beta_scale_title_desktop'] ?? 40); ?>%</span></label>
                                <input type="range" name="prontera_spa_options[catalogo_beta_scale_title_desktop]"
                                       min="0" max="200" step="5"
                                       value="<?php echo esc_attr($d['catalogo_beta_scale_title_desktop'] ?? 40); ?>"
                                       oninput="document.getElementById('cb-scale-title-val').textContent='+'+this.value+'%'; updateCBPreview();">
                            </div>
                            <div class="cb-admin-field">
                                <label>Aumento Precio Desktop <span class="cb-range-val" id="cb-scale-price-val">+<?php echo esc_html($d['catalogo_beta_scale_price_desktop'] ?? 40); ?>%</span></label>
                                <input type="range" name="prontera_spa_options[catalogo_beta_scale_price_desktop]"
                                       min="0" max="200" step="5"
                                       value="<?php echo esc_attr($d['catalogo_beta_scale_price_desktop'] ?? 40); ?>"
                                       oninput="document.getElementById('cb-scale-price-val').textContent='+'+this.value+'%'; updateCBPreview();">
                            </div>
                            <div class="cb-admin-field">
                                <label>Aumento Auxiliares Desktop <span class="cb-range-val" id="cb-scale-aux-val">+<?php echo esc_html($d['catalogo_beta_scale_aux_desktop'] ?? 40); ?>%</span></label>
                                <input type="range" name="prontera_spa_options[catalogo_beta_scale_aux_desktop]"
                                       min="0" max="200" step="5"
                                       value="<?php echo esc_attr($d['catalogo_beta_scale_aux_desktop'] ?? 40); ?>"
                                       oninput="document.getElementById('cb-scale-aux-val').textContent='+'+this.value+'%'; updateCBPreview();">
                            </div>
                        </div>
                    </div>

                    <!-- Contextual Snippet Preview Box Sección 6 -->
                    <div class="cb-snippet-box">
                        <div class="cb-snippet-header">🔍 Recuadro de Vista Previa Contextual: Comparación Móvil vs Desktop</div>
                        <div class="cb-snippet-preview" id="cb-snippet-card" style="display:grid; grid-template-columns: 1fr 1fr; gap:16px;">
                            <div style="background:#141414; padding:12px; border-radius:8px; border:1px solid #333;">
                                <div style="font-size:9px; color:#888; text-transform:uppercase; margin-bottom:6px;">📱 En Dispositivos Móviles:</div>
                                <div id="cb-snippet-name" style="color:var(--cb-text,#fff); font-family:var(--cb-font,sans-serif); font-size:var(--cb-fs-title,13px); font-weight:var(--cb-fw-title,600);">
                                    Campera Puffer Matte
                                </div>
                                <div id="cb-snippet-price" style="color:var(--cb-price,#a8f0c6); font-family:var(--cb-font,sans-serif); font-size:var(--cb-fs-price,17px); font-weight:700; margin-top:2px;">
                                    $89.000
                                </div>
                                <div id="cb-snippet-inst" style="color:var(--cb-installment,#FFD700); font-family:var(--cb-font,sans-serif); font-size:10px; margin-top:2px;">
                                    6 pagos de $21.190
                                </div>
                            </div>
                            <div style="background:#141414; padding:12px; border-radius:8px; border:1px solid #c9a84c;">
                                <div style="font-size:9px; color:#c9a84c; text-transform:uppercase; margin-bottom:6px;">💻 En Desktop (con aumento %):</div>
                                <div id="cb-snip6-dt-name" style="color:var(--cb-text,#fff); font-family:var(--cb-font,sans-serif); font-weight:var(--cb-fw-title,600);">
                                    Campera Puffer Matte
                                </div>
                                <div id="cb-snip6-dt-price" style="color:var(--cb-price,#a8f0c6); font-family:var(--cb-font,sans-serif); font-weight:700; margin-top:2px;">
                                    $89.000
                                </div>
                                <div id="cb-snip6-dt-inst" style="color:var(--cb-installment,#FFD700); font-family:var(--cb-font,sans-serif); margin-top:2px;">
                                    6 pagos de $21.190
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- ═══════════════════════════════════════════════════════════
                     SECCIÓN 7: Paleta de Colores
                ═══════════════════════════════════════════════════════════ -->
                <div id="sec-cat-colors" class="cb-admin-section<?php echo (!$is_sec_visible('design', 'colors')) ? ' hidden-by-filter' : ''; ?>" data-category="design" data-subtab="colors">
                    <h3>
                        <span>Paleta de colores base</span>
                        <?php echo Prontera_Admin_UI::scope_badge('global'); ?>
                    </h3>
                    <div class="cb-admin-grid">
                        <?php
                        $color_fields = [
                            'catalogo_beta_bg_color'            => 'Fondo principal',
                            'catalogo_beta_card_bg'             => 'Fondo de tarjetas',
                            'catalogo_beta_text_color'          => 'Texto principal',
                            'catalogo_beta_accent_color'        => 'Acento / hover',
                            'catalogo_beta_price_color'         => 'Precio efectivo',
                            'catalogo_beta_installment_color'   => 'Cuotas',
                            'catalogo_beta_initial_title_color' => 'Título animado (Color Inicial)',
                            'catalogo_beta_final_title_color'   => 'Título animado (Color Final)',
                            'catalogo_beta_header_bg'           => 'Fondo del header',
                        ];
                        foreach ($color_fields as $field => $label):
                            $val = esc_attr($d[$field] ?? '#000000');
                        ?>
                        <div class="cb-admin-field">
                            <label><?php echo esc_html($label); ?></label>
                            <div class="cb-color-row">
                                <input type="color"
                                       value="<?php echo $val; ?>"
                                       oninput="this.nextElementSibling.value=this.value; updateCBPreview();"
                                       onchange="this.nextElementSibling.value=this.value; updateCBPreview();">
                                <input type="text"
                                       name="prontera_spa_options[<?php echo esc_attr($field); ?>]"
                                       value="<?php echo $val; ?>"
                                       maxlength="7"
                                       oninput="this.previousElementSibling.value=this.value; updateCBPreview();"
                                       style="width: 90px;">
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>

                    <div style="text-align:right; margin-top:14px; margin-bottom:16px;">
                        <button type="button" class="button" onclick="resetCBColors()" style="font-size:11px; color:#888;">
                            ↺ Restaurar Colores Por Defecto
                        </button>
                    </div>

                    <!-- Contextual Snippet Preview Box Sección 7 -->
                    <div class="cb-snippet-box">
                        <div class="cb-snippet-header">🔍 Recuadro de Vista Previa Contextual: Desglose Completo de Colores</div>
                        <div id="cb-snip7-bg" style="background:#0a0a0a; padding:16px; border-radius:8px;">
                            <div id="cb-snip7-header" style="background:#0a0a0a; padding:8px 12px; border-radius:6px; margin-bottom:10px; display:flex; justify-content:space-between; align-items:center; border-bottom:1px solid rgba(255,255,255,0.1);">
                                <span style="font-weight:bold; font-size:12px;">Header BG</span>
                                <span id="cb-snip7-accent" style="font-size:10px; background:#c9a84c; color:#000; padding:2px 6px; border-radius:4px; font-weight:bold;">Acento Hover</span>
                            </div>
                            <div id="cb-snip7-card" style="background:#141414; padding:12px; border-radius:8px; border:1px solid rgba(255,255,255,0.05);">
                                <div id="cb-snip7-text" style="color:#ffffff; font-weight:600; font-size:13px;">Texto Principal de Producto</div>
                                <div id="cb-snip7-price" style="color:#a8f0c6; font-weight:700; font-size:15px; margin-top:2px;">$89.000 (Precio Efectivo)</div>
                                <div id="cb-snip7-inst" style="color:#FFD700; font-size:11px; margin-top:2px;">6 pagos de $21.190 (Cuotas)</div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- ═══════════════════════════════════════════════════════════
                     SECCIÓN 7.5: Personalización y Ajustes del Header (Desktop & Mobile)
                ═══════════════════════════════════════════════════════════ -->
                <div id="sec-header-layout" class="cb-admin-section<?php echo (!$is_sec_visible('header', 'header')) ? ' hidden-by-filter' : ''; ?>" data-category="header" data-subtab="header">
                    <h3>
                        <span>Estilos, altura y estructura del header</span>
                        <?php echo Prontera_Admin_UI::scope_badge('both'); ?>
                    </h3>
                    <p style="color:#9ca3af; font-size:12px; margin-bottom:18px;">
                        Controlá de forma completamente granular la altura, márgenes, fondos, transparencia y comportamiento del header en Desktop y Mobile.
                    </p>

                    <!-- Device Switcher Bar -->
                    <div class="cb-device-switch-bar">
                        <span class="cb-device-switch-label">Filtrar por dispositivo:</span>
                        <button type="button" class="cb-device-tab-btn active" onclick="cbFilterDevice('all', this)"><span>👁</span> Todos</button>
                        <button type="button" class="cb-device-tab-btn" onclick="cbFilterDevice('desktop', this)"><span>🖥</span> Solo Desktop</button>
                        <button type="button" class="cb-device-tab-btn" onclick="cbFilterDevice('mobile', this)"><span>📱</span> Solo Móvil</button>
                    </div>

                    <!-- ══════════════════════════════════════════════════
                         BLOQUE 1: 🖥SECTOR DESKTOP (Pantallas > 640px)
                    ══════════════════════════════════════════════════ -->
                    <div class="cb-device-card cb-device-card--desktop">
                        <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:14px; flex-wrap:wrap; gap:8px;">
                            <h4 style="margin:0; font-size:14px; font-weight:700; color:#f9fafb; display:flex; align-items:center; gap:8px;">
                                <span>🖥</span> Ajustes Exclusivos de Desktop
                            </h4>
                            <span class="cb-device-badge cb-device-badge--desktop">🖥Sector Desktop</span>
                        </div>
                        <p style="color:#9ca3af; font-size:11px; margin-bottom:16px;">Configuración de disposición, altura, márgenes, efectos hover y comportamiento para computadoras de escritorio y pantallas anchas (> 640px).</p>

                        <!-- Disposición Estructural & Visual Cards -->
                        <div style="background:#1f2937; padding:16px; border-radius:8px; margin-bottom:16px; border:1px solid #374151;">
                            <h5 style="margin:0 0 10px 0; font-size:13px; font-weight:600; color:#93c5fd; text-transform:uppercase; letter-spacing:0.05em;">📐 Disposición Estructural del Header</h5>
                            
                            <input type="hidden" id="cb_hdr_layout_input" name="prontera_spa_options[catalogo_beta_header_layout]" value="<?php echo esc_attr($d['catalogo_beta_header_layout'] ?? 'left_logo'); ?>">
                            <input type="hidden" id="cb_menu_hover_input" name="prontera_spa_options[catalogo_beta_menu_hover_effect]" value="<?php echo esc_attr($d['catalogo_beta_menu_hover_effect'] ?? 'none'); ?>">

                            <div style="margin-bottom:16px;">
                                <label style="color:#9ca3af; font-size:11px; font-weight:700; text-transform:uppercase; display:block; margin-bottom:10px;">Seleccioná la disposición del Header (Desktop):</label>
                                
                                <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(170px, 1fr)); gap:12px;">
                                    <?php
                                    $layouts_list = [
                                        'left_logo'          => ['title' => 'Logo Izq / Menú Der', 'desc' => 'Predeterminado clásico', 'icon' => '🏷⋯ '],
                                        'center_logo_split'  => ['title' => 'Logo Centro / Dividido', 'desc' => 'Menú a ambos lados', 'icon' => '⋯ 🏷'],
                                        'center_logo_below'  => ['title' => 'Logo Centro / Abajo', 'desc' => 'Doble nivel vertical', 'icon' => '🏷<br>⋯ ⋯'],
                                        'right_logo'         => ['title' => 'Logo Der / Menú Izq', 'desc' => 'Inverso vanguardista', 'icon' => '⋯ 🏷'],
                                        'double_header'      => ['title' => 'Double Header', 'desc' => 'Top Bar Promocional + Main', 'icon' => '📢 TopBar<br>🏷⋯ '],
                                    ];
                                    $curr_layout = $d['catalogo_beta_header_layout'] ?? 'left_logo';
                                    foreach ($layouts_list as $l_key => $l_info):
                                        $is_sel = ($curr_layout === $l_key);
                                    ?>
                                    <div class="cb-hdr-card <?php echo $is_sel ? 'selected' : ''; ?>" onclick="setCBHeaderLayout('<?php echo $l_key; ?>', this)" style="background: <?php echo $is_sel ? 'rgba(37, 99, 235, 0.2)' : '#111827'; ?>; border: 1px solid <?php echo $is_sel ? '#2563eb' : '#374151'; ?>; border-radius: 8px; padding: 12px; cursor: pointer; text-align: center; transition: background-color 0.2s ease, border-color 0.2s ease, color 0.2s ease, opacity 0.2s ease;">
                                        <div style="font-size: 18px; margin-bottom: 6px;"><?php echo $l_info['icon']; ?></div>
                                        <div style="font-size: 12px; font-weight: 700; color: #fff; margin-bottom: 2px;"><?php echo esc_html($l_info['title']); ?></div>
                                        <div style="font-size: 10px; color: #9ca3af;"><?php echo esc_html($l_info['desc']); ?></div>
                                    </div>
                                    <?php endforeach; ?>
                                </div>
                            </div>

                            <!-- Top Bar Promocional -->
                            <div style="margin-top:14px; padding-top:14px; border-top:1px dashed #374151;">
                                <h5 style="margin:0 0 10px 0; font-size:12px; color:#f9fafb;">Top Bar Promocional (Utility Bar)</h5>
                                <div style="display:flex; gap:16px; flex-wrap:wrap; align-items:center;">
                                    <label class="cb-toggle">
                                        <input type="checkbox" name="prontera_spa_options[catalogo_beta_header_topbar_enabled]" value="1" <?php checked(!empty($d['catalogo_beta_header_topbar_enabled'])); ?>>
                                        <span class="cb-toggle-slider"></span>
                                    </label>
                                    <span class="cb-toggle-label">Activar Top Bar Promocional en Header</span>
                                    
                                    <input type="text" name="prontera_spa_options[catalogo_beta_header_topbar_text]" value="<?php echo esc_attr($d['catalogo_beta_header_topbar_text'] ?? 'Envíos a todo el país | 6 Cuotas Sin Interés'); ?>" placeholder="Texto de la barra superior..." style="flex:1; min-width:240px;">
                                </div>
                            </div>
                        </div>

                        <!-- Fondo e Imagen en Hover para Header Plegado (Desktop) -->
                        <div style="background:#1f2937; padding:16px; border-radius:8px; margin-bottom:16px; border:1px solid #374151;">
                            <h5 style="margin:0 0 6px 0; font-size:13px; color:#f9fafb;">Fondo e Imagen en Hover (Header Sticky / Plegado Desktop)</h5>
                            <p style="color:#9ca3af; font-size:11px; margin-bottom:10px;">Configurá una imagen o textura de fondo que se revelará suavemente al pasar el mouse por el header en estado plegado.</p>
                            <div class="cb-admin-field">
                                <label>URL de Imagen de Fondo para Hover (Opcional)</label>
                                <input type="url" name="prontera_spa_options[catalogo_beta_header_hover_image]" value="<?php echo esc_url($d['catalogo_beta_header_hover_image'] ?? ''); ?>" placeholder="https://..." style="width:100%;">
                            </div>
                        </div>

                        <!-- Efectos Hover en Píldoras del Menú Desktop -->
                        <div style="background:#1f2937; padding:16px; border-radius:8px; margin-bottom:16px; border:1px solid #374151;">
                            <h5 style="margin:0 0 10px 0; font-size:13px; color:#93c5fd; text-transform:uppercase; letter-spacing:0.05em;">🧲 Efectos de Animación Hover en Botones del Menú (Desktop)</h5>
                            
                            <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(180px, 1fr)); gap:12px;">
                                <?php
                                $effects_list = [
                                    'none'          => ['title' => 'Sin Animación Especial', 'desc' => 'Estándar minimalista (Default)', 'icon' => '⏹'],
                                    'scale'         => ['title' => 'Escala Magnética Simple', 'desc' => 'El botón se agranda al señalarlo', 'icon' => '🔍'],
                                    'gravitational' => ['title' => 'Efecto Gravitacional', 'desc' => 'Estilo Dock macOS (Afecta vecinos)', 'icon' => '🧲'],
                                ];
                                $curr_effect = $d['catalogo_beta_menu_hover_effect'] ?? 'none';
                                foreach ($effects_list as $e_key => $e_info):
                                    $is_e_sel = ($curr_effect === $e_key);
                                ?>
                                <div class="cb-menu-card <?php echo $is_e_sel ? 'selected' : ''; ?>" onclick="setCBMenuHoverEffect('<?php echo $e_key; ?>', this)" style="background: <?php echo $is_e_sel ? 'rgba(37, 99, 235, 0.2)' : '#111827'; ?>; border: 1px solid <?php echo $is_e_sel ? '#2563eb' : '#374151'; ?>; border-radius: 8px; padding: 12px; cursor: pointer; text-align: center; transition: background-color 0.2s ease, border-color 0.2s ease, color 0.2s ease, opacity 0.2s ease;">
                                    <div style="font-size: 18px; margin-bottom: 6px;"><?php echo $e_info['icon']; ?></div>
                                    <div style="font-size: 12px; font-weight: 700; color: #fff; margin-bottom: 2px;"><?php echo esc_html($e_info['title']); ?></div>
                                    <div style="font-size: 10px; color: #9ca3af;"><?php echo esc_html($e_info['desc']); ?></div>
                                </div>
                                <?php endforeach; ?>
                            </div>
                        </div>

                        <script>
                        function setCBHeaderLayout(val, el) {
                            document.getElementById('cb_hdr_layout_input').value = val;
                            document.querySelectorAll('.cb-hdr-card').forEach(function(c) {
                                c.style.background = '#111827';
                                c.style.borderColor = '#374151';
                            });
                            el.style.background = 'rgba(37, 99, 235, 0.2)';
                            el.style.borderColor = '#2563eb';
                            if (typeof updateCBPreview === 'function') updateCBPreview();
                        }

                        function setCBMenuHoverEffect(val, el) {
                            document.getElementById('cb_menu_hover_input').value = val;
                            document.querySelectorAll('.cb-menu-card').forEach(function(c) {
                                c.style.background = '#111827';
                                c.style.borderColor = '#374151';
                            });
                            el.style.background = 'rgba(37, 99, 235, 0.2)';
                            el.style.borderColor = '#2563eb';
                            if (typeof updateCBPreview === 'function') updateCBPreview();
                        }
                        </script>
                        
                        <!-- Dimensiones Desktop -->
                        <div style="background:#1f2937; padding:16px; border-radius:8px; margin-bottom:16px; border:1px solid #374151;">
                            <h5 style="margin:0 0 12px 0; font-size:13px; color:#f9fafb;">Estructura y Dimensiones Desktop</h5>
                            <div class="cb-admin-grid">
                                <div class="cb-admin-field">
                                    <label>Altura Header Desktop (px)</label>
                                    <input type="number" name="prontera_spa_options[catalogo_beta_header_height_desktop]"
                                           value="<?php echo esc_attr($d['catalogo_beta_header_height_desktop'] ?? 140); ?>"
                                           min="40" max="300" step="5" onchange="updateCBPreview()">
                                </div>
                                <div class="cb-admin-field">
                                    <label>Padding Horizontal Desktop (px)</label>
                                    <input type="number" name="prontera_spa_options[catalogo_beta_header_padding_x_dt]"
                                           value="<?php echo esc_attr($d['catalogo_beta_header_padding_x_dt'] ?? 32); ?>"
                                           min="0" max="120" step="4" onchange="updateCBPreview()">
                                </div>
                                <div class="cb-admin-field">
                                    <label>Gap / Espaciado Desktop (px)</label>
                                    <input type="number" name="prontera_spa_options[catalogo_beta_header_gap_dt]"
                                           value="<?php echo esc_attr($d['catalogo_beta_header_gap_dt'] ?? 20); ?>"
                                           min="0" max="80" step="2" onchange="updateCBPreview()">
                                </div>
                            </div>
                        </div>

                        <!-- Tamaños y Estilos de Elementos Desktop -->
                        <div style="background:#1f2937; padding:16px; border-radius:8px; margin-bottom:16px; border:1px solid #374151;">
                            <h5 style="margin:0 0 4px 0; font-size:13px; color:#f9fafb;">Tamaño de Elementos y Estilos Desktop</h5>
                            <p style="color:#9ca3af; font-size:11px; margin-bottom:12px;">Definí el tamaño exacto del logo, botones de categoría y carrito en Desktop.</p>
                            <div class="cb-admin-grid">
                                <div class="cb-admin-field">
                                    <label>Tamaño Texto / Isotipo Logo Desktop (px)</label>
                                    <input type="number" name="prontera_spa_options[catalogo_beta_header_logo_size_dt]"
                                           value="<?php echo esc_attr($d['catalogo_beta_header_logo_size_dt'] ?? 16); ?>"
                                           min="10" max="80" step="1" onchange="updateCBPreview()">
                                </div>
                                <div class="cb-admin-field">
                                    <label>Tamaño Fuente Píldoras / Categorías Desktop (px)</label>
                                    <input type="number" name="prontera_spa_options[catalogo_beta_header_pills_size_dt]"
                                           value="<?php echo esc_attr($d['catalogo_beta_header_pills_size_dt'] ?? 12); ?>"
                                           min="8" max="32" step="1" onchange="updateCBPreview()">
                                </div>
                                <div class="cb-admin-field">
                                    <label>Tamaño Ícono Carrito Desktop (px)</label>
                                    <input type="number" name="prontera_spa_options[catalogo_beta_header_cart_icon_size_dt]"
                                           value="<?php echo esc_attr($d['catalogo_beta_header_cart_icon_size_dt'] ?? 20); ?>"
                                           min="12" max="60" step="1" onchange="updateCBPreview()">
                                </div>
                                <div class="cb-admin-field" style="grid-column: 1 / -1;">
                                    <label style="margin-bottom:8px; display:block;">Estilo Botones Desktop (hacé click para elegir)</label>
                                    <?php
                                    $cur_btn_dt = $d['catalogo_beta_header_button_style_dt'] ?? 'minimal';
                                    $dt_btn_options = [
                                        'minimal'          => ['label' => 'Minimalista', 'desc' => 'Solo texto limpio', 'preview' => 'color:#f9fafb; background:transparent; border:1px solid transparent;'],
                                        'modern_uppercase' => ['label' => 'Moderno Uppercase', 'desc' => 'Rectangular sobrio', 'preview' => 'color:#f9fafb; background:rgba(255,255,255,0.06); border:1px solid rgba(255,255,255,0.18); border-radius:4px; text-transform:uppercase; font-size:10px; letter-spacing:0.08em;'],
                                        'pill_solid'       => ['label' => 'Píldora Sólida', 'desc' => 'Clásica ovalada', 'preview' => 'color:#0a0a0a; background:#f9fafb; border:1px solid #f9fafb; border-radius:999px; font-weight:700;'],
                                        'outline_accent'   => ['label' => 'Borde Acento', 'desc' => 'Rectangular con borde', 'preview' => 'color:#c9a84c; background:transparent; border:1.5px solid #c9a84c; border-radius:4px;'],
                                        'glass_morphism'   => ['label' => 'Translúcido Minimal', 'desc' => 'Fondo suave / Sin halo', 'preview' => 'color:#f9fafb; background:rgba(255,255,255,0.12); border:1px solid rgba(255,255,255,0.22); border-radius:8px; backdrop-filter:blur(6px);'],
                                    ];
                                    ?>
                                    <div style="display:grid; grid-template-columns:repeat(auto-fill, minmax(175px, 1fr)); gap:8px;">
                                        <?php foreach ($dt_btn_options as $opt_val => $opt_meta): $is_sel = ($cur_btn_dt === $opt_val); ?>
                                        <label style="display:flex; flex-direction:column; gap:8px; padding:10px 12px; background:<?php echo $is_sel ? 'rgba(99,102,241,0.16)' : '#0f172a'; ?>; border:1.5px solid <?php echo $is_sel ? '#6366f1' : 'rgba(255,255,255,0.1)'; ?>; border-radius:8px; cursor:pointer; transition:all 0.15s ease;">
                                            <div style="display:flex; align-items:center; gap:8px;">
                                                <input type="radio" name="prontera_spa_options[catalogo_beta_header_button_style_dt]" value="<?php echo esc_attr($opt_val); ?>" <?php checked($is_sel); ?> onchange="this.closest('div[style*=grid]').querySelectorAll('label').forEach(function(l){l.style.borderColor='rgba(255,255,255,0.1)';l.style.background='#0f172a';}); this.closest('label').style.borderColor='#6366f1'; this.closest('label').style.background='rgba(99,102,241,0.16)'; if(typeof updateCBPreview==='function') updateCBPreview();" style="margin:0;">
                                                <span style="font-size:12px; font-weight:600; color:#f9fafb;"><?php echo esc_html($opt_meta['label']); ?></span>
                                            </div>
                                            <div style="display:flex; align-items:center; justify-content:center; min-height:34px; background:#09090b; border-radius:6px; padding:4px 8px;">
                                                <span style="display:inline-block; padding:5px 12px; font-size:11px; line-height:1; <?php echo esc_attr($opt_meta['preview']); ?>">Categoría</span>
                                            </div>
                                            <span style="font-size:10px; color:#9ca3af;"><?php echo esc_html($opt_meta['desc']); ?></span>
                                        </label>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                                <div class="cb-admin-field" style="grid-column: 1 / -1;">
                                    <label style="margin-bottom:8px; display:block;">Forma de las Píldoras / Botones (hacé click para elegir)</label>
                                    <?php
                                    $cur_pill_shape = $d['catalogo_beta_header_pills_shape'] ?? 'pill';
                                    $pill_shape_options = [
                                        'pill'        => ['label' => 'Píldora Redondeada', 'desc' => 'Ovalada / Pill UI (999px)', 'radius' => '999px'],
                                        'rectangular' => ['label' => 'Rectangular Moderno', 'desc' => 'Minimal suave (4px)', 'radius' => '4px'],
                                        'sharp'       => ['label' => 'Rectangular Puro', 'desc' => 'Bordes rectos / Suizo (0px)', 'radius' => '0px'],
                                    ];
                                    ?>
                                    <div style="display:grid; grid-template-columns:repeat(auto-fill, minmax(175px, 1fr)); gap:8px;">
                                        <?php foreach ($pill_shape_options as $opt_val => $opt_meta): $is_sel = ($cur_pill_shape === $opt_val); ?>
                                        <label style="display:flex; flex-direction:column; gap:8px; padding:10px 12px; background:<?php echo $is_sel ? 'rgba(99,102,241,0.16)' : '#0f172a'; ?>; border:1.5px solid <?php echo $is_sel ? '#6366f1' : 'rgba(255,255,255,0.1)'; ?>; border-radius:8px; cursor:pointer; transition:all 0.15s ease;">
                                            <div style="display:flex; align-items:center; gap:8px;">
                                                <input type="radio" name="prontera_spa_options[catalogo_beta_header_pills_shape]" value="<?php echo esc_attr($opt_val); ?>" <?php checked($is_sel); ?> onchange="this.closest('div[style*=grid]').querySelectorAll('label').forEach(function(l){l.style.borderColor='rgba(255,255,255,0.1)';l.style.background='#0f172a';}); this.closest('label').style.borderColor='#6366f1'; this.closest('label').style.background='rgba(99,102,241,0.16)'; if(typeof updateCBPreview==='function') updateCBPreview();" style="margin:0;">
                                                <span style="font-size:12px; font-weight:600; color:#f9fafb;"><?php echo esc_html($opt_meta['label']); ?></span>
                                            </div>
                                            <div style="display:flex; align-items:center; justify-content:center; min-height:34px; background:#09090b; border-radius:6px; padding:4px 8px;">
                                                <span style="display:inline-block; padding:5px 14px; font-size:11px; line-height:1; color:#f9fafb; background:rgba(255,255,255,0.1); border:1px solid rgba(255,255,255,0.3); border-radius:<?php echo esc_attr($opt_meta['radius']); ?>;">Categoría</span>
                                            </div>
                                            <span style="font-size:10px; color:#9ca3af;"><?php echo esc_html($opt_meta['desc']); ?></span>
                                        </label>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                                <div class="cb-admin-field" style="grid-column: 1 / -1;">
                                    <?php
                                    echo Prontera_Admin_UI::render_visual_select([
                                        'name'     => 'prontera_spa_options[catalogo_beta_header_align_dt]',
                                        'value'    => $d['catalogo_beta_header_align_dt'] ?? 'left',
                                        'cols'     => 3,
                                        'scope'    => 'desktop',
                                        'label'    => 'Alineación de botones del menú en Desktop',
                                        'onchange' => 'updateCBPreview()',
                                        'options'  => [
                                            'left'   => ['title' => 'Izquierda', 'sub' => 'Junto al logo', 'preview' => '<div style="width:92px;height:20px;border:1px solid rgba(237,237,237,0.14);border-radius:4px;padding:0 5px;display:flex;align-items:center;gap:4px;"><span style="width:14px;height:6px;background:var(--pn-accent);border-radius:2px;"></span><span style="width:12px;height:4px;background:#71717a;border-radius:2px;"></span><span style="width:12px;height:4px;background:#71717a;border-radius:2px;"></span></div>'],
                                            'center' => ['title' => 'Centrado', 'sub' => 'Simétrico', 'preview' => '<div style="width:92px;height:20px;border:1px solid rgba(237,237,237,0.14);border-radius:4px;padding:0 5px;display:flex;align-items:center;justify-content:center;gap:4px;"><span style="width:12px;height:4px;background:var(--pn-accent);border-radius:2px;"></span><span style="width:12px;height:4px;background:#71717a;border-radius:2px;"></span><span style="width:12px;height:4px;background:#71717a;border-radius:2px;"></span></div>'],
                                            'right'  => ['title' => 'Derecha', 'sub' => 'Alineado al borde', 'preview' => '<div style="width:92px;height:20px;border:1px solid rgba(237,237,237,0.14);border-radius:4px;padding:0 5px;display:flex;align-items:center;justify-content:flex-end;gap:4px;"><span style="width:12px;height:4px;background:#71717a;border-radius:2px;"></span><span style="width:12px;height:4px;background:#71717a;border-radius:2px;"></span><span style="width:12px;height:4px;background:var(--pn-accent);border-radius:2px;"></span></div>'],
                                        ],
                                    ]);
                                    ?>
                                </div>
                            </div>
                        </div>

                        <!-- Comportamiento Desktop -->
                        <div class="cb-toggle-row">
                            <label class="cb-toggle">
                                <input type="checkbox" name="prontera_spa_options[catalogo_beta_pills_autocollapse_desktop]" value="1" <?php checked(!empty($d['catalogo_beta_pills_autocollapse_desktop'])); ?>>
                                <span class="cb-toggle-slider"></span>
                            </label>
                            <span class="cb-toggle-label">Auto-contraer Nombre de Producto en Desktop (Si se desactiva, queda fijo ej: "Masculino - NombreProducto")</span>
                        </div>
                    </div>

                    <!-- ══════════════════════════════════════════════════
                         BLOQUE 2: 📱 SECTOR MÓVIL (Pantallas <= 640px)
                    ══════════════════════════════════════════════════ -->
                    <div class="cb-device-card cb-device-card--mobile">
                        <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:14px; flex-wrap:wrap; gap:8px;">
                            <h4 style="margin:0; font-size:14px; font-weight:700; color:#f9fafb; display:flex; align-items:center; gap:8px;">
                                <span>📱</span> Ajustes Exclusivos de Móvil
                            </h4>
                            <span class="cb-device-badge cb-device-badge--mobile">📱 Sector Móvil</span>
                        </div>
                        <p style="color:#9ca3af; font-size:11px; margin-bottom:16px;">Dimensiones, paddings compactos, estilos de botones táctiles y comportamiento de colapso para celulares y pantallas reducidas (<= 640px).</p>

                        <div class="cb-admin-grid" style="margin-bottom:16px;">
                            <div class="cb-admin-field" style="grid-column: 1 / -1;">
                                <label style="margin-bottom:8px; display:block;">Estilo Botones / Píldoras Mobile (hacé click para elegir)</label>
                                <?php
                                $cur_btn_mb = $d['catalogo_beta_header_button_style_mb'] ?? 'inherit';
                                $mb_btn_options = [
                                    'inherit'          => ['label' => 'Heredar de Desktop', 'desc' => 'Usa el mismo estilo', 'preview' => 'color:#a5b4fc; background:rgba(99,102,241,0.12); border:1px dashed #6366f1; border-radius:6px;'],
                                    'text_glow'        => ['label' => 'Texto Luminoso', 'desc' => 'Contraste alto', 'preview' => 'color:#ffffff; background:transparent; border:1px solid transparent; font-weight:700; letter-spacing:0.04em;'],
                                    'minimal'          => ['label' => 'Minimalista', 'desc' => 'Solo texto limpio', 'preview' => 'color:#f9fafb; background:transparent; border:1px solid transparent;'],
                                    'modern_uppercase' => ['label' => 'Rectangular Moderno', 'desc' => '4px sobrio', 'preview' => 'color:#f9fafb; background:rgba(255,255,255,0.06); border:1px solid rgba(255,255,255,0.18); border-radius:4px; text-transform:uppercase; font-size:10px; letter-spacing:0.08em;'],
                                    'outline_accent'   => ['label' => 'Borde Acento', 'desc' => 'Rectangular con borde', 'preview' => 'color:#c9a84c; background:transparent; border:1.5px solid #c9a84c; border-radius:4px;'],
                                    'pill_solid'       => ['label' => 'Píldora Sólida', 'desc' => 'Redondeada clásica', 'preview' => 'color:#0a0a0a; background:#f9fafb; border:1px solid #f9fafb; border-radius:999px; font-weight:700;'],
                                    'glass_morphism'   => ['label' => 'Translúcido Minimal', 'desc' => 'Fondo suave / Sin halo', 'preview' => 'color:#f9fafb; background:rgba(255,255,255,0.12); border:1px solid rgba(255,255,255,0.22); border-radius:8px; backdrop-filter:blur(6px);'],
                                ];
                                ?>
                                <div style="display:grid; grid-template-columns:repeat(auto-fill, minmax(175px, 1fr)); gap:8px;">
                                    <?php foreach ($mb_btn_options as $opt_val => $opt_meta): $is_sel = ($cur_btn_mb === $opt_val); ?>
                                    <label style="display:flex; flex-direction:column; gap:8px; padding:10px 12px; background:<?php echo $is_sel ? 'rgba(99,102,241,0.16)' : '#0f172a'; ?>; border:1.5px solid <?php echo $is_sel ? '#6366f1' : 'rgba(255,255,255,0.1)'; ?>; border-radius:8px; cursor:pointer; transition:all 0.15s ease;">
                                        <div style="display:flex; align-items:center; gap:8px;">
                                            <input type="radio" name="prontera_spa_options[catalogo_beta_header_button_style_mb]" value="<?php echo esc_attr($opt_val); ?>" <?php checked($is_sel); ?> onchange="this.closest('div[style*=grid]').querySelectorAll('label').forEach(function(l){l.style.borderColor='rgba(255,255,255,0.1)';l.style.background='#0f172a';}); this.closest('label').style.borderColor='#6366f1'; this.closest('label').style.background='rgba(99,102,241,0.16)'; if(typeof updateCBPreview==='function') updateCBPreview();" style="margin:0;">
                                            <span style="font-size:12px; font-weight:600; color:#f9fafb;"><?php echo esc_html($opt_meta['label']); ?></span>
                                        </div>
                                        <div style="display:flex; align-items:center; justify-content:center; min-height:34px; background:#09090b; border-radius:6px; padding:4px 8px;">
                                            <span style="display:inline-block; padding:5px 12px; font-size:11px; line-height:1; <?php echo esc_attr($opt_meta['preview']); ?>">Categoría</span>
                                        </div>
                                        <span style="font-size:10px; color:#9ca3af;"><?php echo esc_html($opt_meta['desc']); ?></span>
                                    </label>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                            <div class="cb-admin-field">
                                <label>Altura Header Mobile (px)</label>
                                <input type="number" name="prontera_spa_options[catalogo_beta_header_height_mobile]"
                                       value="<?php echo esc_attr($d['catalogo_beta_header_height_mobile'] ?? 52); ?>"
                                       min="30" max="120" step="2" onchange="updateCBPreview()">
                            </div>
                            <div class="cb-admin-field">
                                <label>Padding Horizontal Mobile (px)</label>
                                <input type="number" name="prontera_spa_options[catalogo_beta_header_padding_x_mb]"
                                       value="<?php echo esc_attr($d['catalogo_beta_header_padding_x_mb'] ?? 12); ?>"
                                       min="0" max="40" step="2" onchange="updateCBPreview()">
                            </div>
                            <div class="cb-admin-field">
                                <label>Espaciado / Gap Mobile (px)</label>
                                <input type="number" name="prontera_spa_options[catalogo_beta_header_gap_mb]"
                                       value="<?php echo esc_attr($d['catalogo_beta_header_gap_mb'] ?? 8); ?>"
                                       min="0" max="30" step="2" onchange="updateCBPreview()">
                            </div>
                        </div>

                        <!-- Comportamiento Mobile -->
                        <div class="cb-toggle-row">
                            <label class="cb-toggle">
                                <input type="checkbox" name="prontera_spa_options[catalogo_beta_pills_autocollapse_mobile]" value="1" <?php checked(!empty($d['catalogo_beta_pills_autocollapse_mobile'])); ?>>
                                <span class="cb-toggle-slider"></span>
                            </label>
                            <span class="cb-toggle-label">Auto-contraer Nombre de Producto en Móvil (Desactivado: queda fijo ej: "Masculino - NombreProducto" sin plegarse en un punto)</span>
                        </div>
                    </div>

                    <!-- ══════════════════════════════════════════════════
                         BLOQUE 3: 🌐 AJUSTES GLOBALES (Desktop & Móvil)
                    ══════════════════════════════════════════════════ -->
                    <div class="cb-device-card cb-device-card--global">
                        <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:14px; flex-wrap:wrap; gap:8px;">
                            <h4 style="margin:0; font-size:14px; font-weight:700; color:#f9fafb; display:flex; align-items:center; gap:8px;">
                                <span>🌐</span> Ajustes Globales (Desktop & Móvil)
                            </h4>
                            <span class="cb-device-badge cb-device-badge--global">🌐 Ajustes Globales</span>
                        </div>
                        <p style="color:#9ca3af; font-size:11px; margin-bottom:16px;">Fuentes tipográficas, paletas de colores hover/activo, fondos, transparencias y acción del carrito compartidos entre todos los dispositivos.</p>

                        <!-- Tipografía del Header -->
                        <div style="background:var(--pn-bg-1, #111317); padding:16px; border-radius:8px; margin-bottom:16px; border:1px solid var(--pn-border, #262932);">
                            <h5 style="margin:0 0 4px 0; font-size:13px; font-weight:500; color:var(--pn-text, #f4f5f7);">Tipografía del header</h5>
                            <p style="color:var(--pn-text-3, #717684); font-size:12px; margin:0 0 14px 0;">Fuente, peso, transformación y espaciado de letras del logo, menú y topbar.</p>

                            <div style="margin-bottom:14px;">
                                <?php
                                echo Prontera_Admin_UI::render_visual_select([
                                    'name'     => 'prontera_spa_options[catalogo_beta_header_font_family]',
                                    'value'    => $d['catalogo_beta_header_font_family'] ?? 'inherit',
                                    'cols'     => 4,
                                    'label'    => 'Familia tipográfica',
                                    'onchange' => 'updateCBPreview()',
                                    'options'  => [
                                        'inherit'           => ['title' => 'Heredar del sitio', 'sub' => 'Default', 'preview' => '<span style="font-size:17px;font-weight:500;color:var(--pn-text-2);">Aa</span>'],
                                        'Inter'             => ['title' => 'Inter', 'sub' => 'Clean sans', 'preview' => '<span style="font-family:Inter,sans-serif;font-size:18px;font-weight:600;color:var(--pn-text);">Aa</span>'],
                                        'Outfit'            => ['title' => 'Outfit', 'sub' => 'Contemporánea', 'preview' => '<span style="font-family:Outfit,sans-serif;font-size:18px;font-weight:600;color:var(--pn-text);">Aa</span>'],
                                        'Space Grotesk'     => ['title' => 'Space Grotesk', 'sub' => 'Geométrica', 'preview' => '<span style="font-family:\'Space Grotesk\',sans-serif;font-size:18px;font-weight:600;color:var(--pn-text);">Aa</span>'],
                                        'Montserrat'        => ['title' => 'Montserrat', 'sub' => 'Bold sans', 'preview' => '<span style="font-family:Montserrat,sans-serif;font-size:18px;font-weight:600;color:var(--pn-text);">Aa</span>'],
                                        'Plus Jakarta Sans' => ['title' => 'Plus Jakarta', 'sub' => 'Moderna UX', 'preview' => '<span style="font-family:\'Plus Jakarta Sans\',sans-serif;font-size:18px;font-weight:600;color:var(--pn-text);">Aa</span>'],
                                        'DM Sans'           => ['title' => 'DM Sans', 'sub' => 'Bajo contraste', 'preview' => '<span style="font-family:\'DM Sans\',sans-serif;font-size:18px;font-weight:600;color:var(--pn-text);">Aa</span>'],
                                        'Roboto'            => ['title' => 'Roboto', 'sub' => 'Neo-grotesca', 'preview' => '<span style="font-family:Roboto,sans-serif;font-size:18px;font-weight:600;color:var(--pn-text);">Aa</span>'],
                                        'Cinzel'            => ['title' => 'Cinzel', 'sub' => 'Serif clásica', 'preview' => '<span style="font-family:Cinzel,serif;font-size:18px;font-weight:600;color:var(--pn-text);">Aa</span>'],
                                        'Syne'              => ['title' => 'Syne', 'sub' => 'Display', 'preview' => '<span style="font-family:Syne,sans-serif;font-size:18px;font-weight:700;color:var(--pn-text);">Aa</span>'],
                                        'Unbounded'         => ['title' => 'Unbounded', 'sub' => 'Tech display', 'preview' => '<span style="font-family:Unbounded,sans-serif;font-size:16px;font-weight:600;color:var(--pn-text);">Aa</span>'],
                                        'Playfair Display'  => ['title' => 'Playfair', 'sub' => 'Editorial serif', 'preview' => '<span style="font-family:\'Playfair Display\',serif;font-size:18px;font-weight:600;color:var(--pn-text);">Aa</span>'],
                                        'Bebas Neue'        => ['title' => 'Bebas Neue', 'sub' => 'Condensada', 'preview' => '<span style="font-family:\'Bebas Neue\',sans-serif;font-size:21px;letter-spacing:.04em;color:var(--pn-text);">AA</span>'],
                                        'Manrope'           => ['title' => 'Manrope', 'sub' => 'Semi-geométrica', 'preview' => '<span style="font-family:Manrope,sans-serif;font-size:18px;font-weight:600;color:var(--pn-text);">Aa</span>'],
                                    ],
                                ]);
                                ?>
                            </div>

                            <div style="margin-bottom:14px;">
                                <?php
                                echo Prontera_Admin_UI::render_visual_select([
                                    'name'     => 'prontera_spa_options[catalogo_beta_header_font_weight]',
                                    'value'    => (string) ($d['catalogo_beta_header_font_weight'] ?? '600'),
                                    'cols'     => 4,
                                    'label'    => 'Peso tipográfico',
                                    'onchange' => 'updateCBPreview()',
                                    'options'  => [
                                        '300' => ['title' => '300 · Light', 'preview' => '<span style="font-size:13px;font-weight:300;color:var(--pn-text);">Menú</span>'],
                                        '400' => ['title' => '400 · Regular', 'preview' => '<span style="font-size:13px;font-weight:400;color:var(--pn-text);">Menú</span>'],
                                        '500' => ['title' => '500 · Medium', 'preview' => '<span style="font-size:13px;font-weight:500;color:var(--pn-text);">Menú</span>'],
                                        '600' => ['title' => '600 · SemiBold', 'preview' => '<span style="font-size:13px;font-weight:600;color:var(--pn-text);">Menú</span>'],
                                        '700' => ['title' => '700 · Bold', 'preview' => '<span style="font-size:13px;font-weight:700;color:var(--pn-text);">Menú</span>'],
                                        '800' => ['title' => '800 · ExtraBold', 'preview' => '<span style="font-size:13px;font-weight:800;color:var(--pn-text);">Menú</span>'],
                                        '900' => ['title' => '900 · Black', 'preview' => '<span style="font-size:13px;font-weight:900;color:var(--pn-text);">Menú</span>'],
                                    ],
                                ]);
                                ?>
                            </div>

                            <div style="margin-bottom:14px;">
                                <?php
                                echo Prontera_Admin_UI::render_visual_select([
                                    'name'     => 'prontera_spa_options[catalogo_beta_header_text_transform]',
                                    'value'    => $d['catalogo_beta_header_text_transform'] ?? 'uppercase',
                                    'cols'     => 4,
                                    'label'    => 'Transformación de texto',
                                    'onchange' => 'updateCBPreview()',
                                    'options'  => [
                                        'uppercase'  => ['title' => 'Mayúsculas', 'preview' => '<span style="font-size:11px;font-weight:600;text-transform:uppercase;letter-spacing:.05em;color:var(--pn-text);">CAMPERAS</span>'],
                                        'none'       => ['title' => 'Normal / Mixto', 'preview' => '<span style="font-size:12px;font-weight:500;color:var(--pn-text);">Camperas</span>'],
                                        'lowercase'  => ['title' => 'Minúsculas', 'preview' => '<span style="font-size:12px;font-weight:500;text-transform:lowercase;color:var(--pn-text);">camperas</span>'],
                                        'capitalize' => ['title' => 'Capitalizar', 'preview' => '<span style="font-size:12px;font-weight:500;text-transform:capitalize;color:var(--pn-text);">Nueva Colección</span>'],
                                    ],
                                ]);
                                ?>
                            </div>

                            <div>
                                <?php
                                echo Prontera_Admin_UI::render_visual_select([
                                    'name'     => 'prontera_spa_options[catalogo_beta_header_letter_spacing]',
                                    'value'    => $d['catalogo_beta_header_letter_spacing'] ?? '0.05em',
                                    'cols'     => 3,
                                    'label'    => 'Espaciado de letras (tracking)',
                                    'onchange' => 'updateCBPreview()',
                                    'options'  => [
                                        '0px'    => ['title' => 'Normal (0px)', 'preview' => '<span style="font-size:11px;letter-spacing:0px;color:var(--pn-text);">PRONTERA</span>'],
                                        '0.05em' => ['title' => 'Sutil (0.05em)', 'preview' => '<span style="font-size:11px;letter-spacing:0.05em;color:var(--pn-text);">PRONTERA</span>'],
                                        '0.1em'  => ['title' => 'Medio (0.1em)', 'preview' => '<span style="font-size:11px;letter-spacing:0.1em;color:var(--pn-text);">PRONTERA</span>'],
                                        '0.15em' => ['title' => 'Amplio (0.15em)', 'preview' => '<span style="font-size:11px;letter-spacing:0.15em;color:var(--pn-text);">PRONTERA</span>'],
                                        '0.2em'  => ['title' => 'Muy amplio (0.2em)', 'preview' => '<span style="font-size:11px;letter-spacing:0.2em;color:var(--pn-text);">PRONTERA</span>'],
                                        '0.3em'  => ['title' => 'Editorial (0.3em)', 'preview' => '<span style="font-size:11px;letter-spacing:0.3em;color:var(--pn-text);">PRONTERA</span>'],
                                    ],
                                ]);
                                ?>
                            </div>
                        </div>

                        <!-- Personalización de Colores (Hover & Activo/Select) -->
                        <div style="background:var(--pn-bg-1, #111317); padding:16px; border-radius:8px; margin-bottom:16px; border:1px solid var(--pn-border, #262932);">
                            <h5 style="margin:0 0 4px 0; font-size:13px; font-weight:500; color:var(--pn-text, #f4f5f7);">
                                Colores y efectos de botones del header
                            </h5>
                            <p style="color:var(--pn-text-3, #717684); font-size:12px; margin:0 0 14px 0;">Elegí los colores en hover y estado activo, probá paletas rápidas y pasá el cursor por cada tarjeta de efecto para ver su comportamiento en vivo.</p>
                            
                            <div class="cb-admin-grid">
                                <div class="cb-admin-field">
                                    <label>Color texto / borde en hover</label>
                                    <div style="display:flex; align-items:center; gap:8px;">
                                        <input type="color" class="cb-color-picker-swatch"
                                               value="<?php echo esc_attr((!empty($d['catalogo_beta_header_btn_hover_color']) && preg_match('/^#[0-9A-Fa-f]{6}$/', $d['catalogo_beta_header_btn_hover_color'])) ? $d['catalogo_beta_header_btn_hover_color'] : '#2563eb'); ?>"
                                               oninput="this.nextElementSibling.value=this.value; updateCBPreview();"
                                               style="width:36px; height:36px; padding:0; border:1px solid var(--pn-border-2, #323642); border-radius:6px; cursor:pointer; background:none; flex-shrink:0;">
                                        <input type="text" name="prontera_spa_options[catalogo_beta_header_btn_hover_color]"
                                               value="<?php echo esc_attr($d['catalogo_beta_header_btn_hover_color'] ?? ''); ?>"
                                               placeholder="ej: #d4af5a o var(--cb-accent)"
                                               oninput="if(this.value.match(/^#[0-9A-Fa-f]{6}$/)) this.previousElementSibling.value=this.value; updateCBPreview();"
                                               style="flex:1;">
                                    </div>
                                </div>
                                <div class="cb-admin-field">
                                    <label>Color fondo en hover (opcional)</label>
                                    <div style="display:flex; align-items:center; gap:8px;">
                                        <input type="color" class="cb-color-picker-swatch"
                                               value="<?php echo esc_attr((!empty($d['catalogo_beta_header_btn_hover_bg']) && preg_match('/^#[0-9A-Fa-f]{6}$/', $d['catalogo_beta_header_btn_hover_bg'])) ? $d['catalogo_beta_header_btn_hover_bg'] : '#1e293b'); ?>"
                                               oninput="this.nextElementSibling.value=this.value; updateCBPreview();"
                                               style="width:36px; height:36px; padding:0; border:1px solid var(--pn-border-2, #323642); border-radius:6px; cursor:pointer; background:none; flex-shrink:0;">
                                        <input type="text" name="prontera_spa_options[catalogo_beta_header_btn_hover_bg]"
                                               value="<?php echo esc_attr($d['catalogo_beta_header_btn_hover_bg'] ?? ''); ?>"
                                               placeholder="ej: rgba(255,255,255,0.08)"
                                               oninput="if(this.value.match(/^#[0-9A-Fa-f]{6}$/)) this.previousElementSibling.value=this.value; updateCBPreview();"
                                               style="flex:1;">
                                    </div>
                                </div>
                                <div class="cb-admin-field">
                                    <label>Color texto / borde en activo</label>
                                    <div style="display:flex; align-items:center; gap:8px;">
                                        <input type="color" class="cb-color-picker-swatch"
                                               value="<?php echo esc_attr((!empty($d['catalogo_beta_header_btn_active_color']) && preg_match('/^#[0-9A-Fa-f]{6}$/', $d['catalogo_beta_header_btn_active_color'])) ? $d['catalogo_beta_header_btn_active_color'] : '#3b82f6'); ?>"
                                               oninput="this.nextElementSibling.value=this.value; updateCBPreview();"
                                               style="width:36px; height:36px; padding:0; border:1px solid var(--pn-border-2, #323642); border-radius:6px; cursor:pointer; background:none; flex-shrink:0;">
                                        <input type="text" name="prontera_spa_options[catalogo_beta_header_btn_active_color]"
                                               value="<?php echo esc_attr($d['catalogo_beta_header_btn_active_color'] ?? ''); ?>"
                                               placeholder="ej: #d4af5a o #ffffff"
                                               oninput="if(this.value.match(/^#[0-9A-Fa-f]{6}$/)) this.previousElementSibling.value=this.value; updateCBPreview();"
                                               style="flex:1;">
                                    </div>
                                </div>
                                <div class="cb-admin-field">
                                    <label>Color fondo en activo (opcional)</label>
                                    <div style="display:flex; align-items:center; gap:8px;">
                                        <input type="color" class="cb-color-picker-swatch"
                                               value="<?php echo esc_attr((!empty($d['catalogo_beta_header_btn_active_bg']) && preg_match('/^#[0-9A-Fa-f]{6}$/', $d['catalogo_beta_header_btn_active_bg'])) ? $d['catalogo_beta_header_btn_active_bg'] : '#1e3a8a'); ?>"
                                               oninput="this.nextElementSibling.value=this.value; updateCBPreview();"
                                               style="width:36px; height:36px; padding:0; border:1px solid var(--pn-border-2, #323642); border-radius:6px; cursor:pointer; background:none; flex-shrink:0;">
                                        <input type="text" name="prontera_spa_options[catalogo_beta_header_btn_active_bg]"
                                               value="<?php echo esc_attr($d['catalogo_beta_header_btn_active_bg'] ?? ''); ?>"
                                               placeholder="ej: rgba(212,175,90,0.14)"
                                               oninput="if(this.value.match(/^#[0-9A-Fa-f]{6}$/)) this.previousElementSibling.value=this.value; updateCBPreview();"
                                               style="flex:1;">
                                    </div>
                                </div>
                            </div>

                            <!-- Paletas rápidas -->
                            <div style="margin-top:12px; display:flex; align-items:center; gap:8px; flex-wrap:wrap; background:var(--pn-bg-0, #0b0c0e); padding:8px 12px; border-radius:6px; border:1px solid var(--pn-border, #262932);">
                                <span style="font-size:11px; color:var(--pn-text-3, #717684); font-weight:500; margin-right:2px;">Paletas rápidas:</span>
                                <button type="button" class="cb-preset-btn" onclick="applyCBPresetColor('#d4af5a', '#ffffff')" style="background:var(--pn-surface); color:var(--pn-text); border:1px solid var(--pn-border-2); border-radius:5px; padding:4px 10px; font-size:11px; font-weight:500; cursor:pointer; display:inline-flex; align-items:center; gap:6px;"><span style="width:8px;height:8px;border-radius:99px;background:#d4af5a;"></span>Gold &amp; White</button>
                                <button type="button" class="cb-preset-btn" onclick="applyCBPresetColor('#ffffff', 'rgba(255,255,255,0.15)')" style="background:var(--pn-surface); color:var(--pn-text); border:1px solid var(--pn-border-2); border-radius:5px; padding:4px 10px; font-size:11px; font-weight:500; cursor:pointer; display:inline-flex; align-items:center; gap:6px;"><span style="width:8px;height:8px;border-radius:99px;background:#f4f5f7;"></span>Blanco sobrio</button>
                                <button type="button" class="cb-preset-btn" onclick="applyCBPresetColor('#2563eb', '#3b82f6')" style="background:var(--pn-surface); color:var(--pn-text); border:1px solid var(--pn-border-2); border-radius:5px; padding:4px 10px; font-size:11px; font-weight:500; cursor:pointer; display:inline-flex; align-items:center; gap:6px;"><span style="width:8px;height:8px;border-radius:99px;background:#3b82f6;"></span>Azul</button>
                                <button type="button" class="cb-preset-btn" onclick="applyCBPresetColor('#10b981', '#34d399')" style="background:var(--pn-surface); color:var(--pn-text); border:1px solid var(--pn-border-2); border-radius:5px; padding:4px 10px; font-size:11px; font-weight:500; cursor:pointer; display:inline-flex; align-items:center; gap:6px;"><span style="width:8px;height:8px;border-radius:99px;background:#10b981;"></span>Esmeralda</button>
                                <button type="button" class="cb-preset-btn" onclick="applyCBPresetColor('#8b5cf6', '#a78bfa')" style="background:var(--pn-surface); color:var(--pn-text); border:1px solid var(--pn-border-2); border-radius:5px; padding:4px 10px; font-size:11px; font-weight:500; cursor:pointer; display:inline-flex; align-items:center; gap:6px;"><span style="width:8px;height:8px;border-radius:99px;background:#8b5cf6;"></span>Violeta</button>
                            </div>

                            <style>
                            .pn-eff-card{display:flex;flex-direction:column;gap:8px;background:var(--pn-bg-0,#0b0c0e);border:1px solid var(--pn-border,#262932);border-radius:6px;padding:10px;cursor:pointer;transition:border-color 140ms ease;}
                            .pn-eff-card:hover{border-color:var(--pn-border-2,#323642);}
                            .pn-eff-card:has(input:checked){border-color:var(--pn-accent,#d4af5a);background:rgba(212,175,90,.06);}
                            .pn-eff-stage{height:36px;border-radius:5px;background:var(--pn-surface,#15171c);border:1px solid var(--pn-border,#262932);display:flex;align-items:center;justify-content:center;overflow:hidden;}
                            .pn-eff-pill{font-size:11px;font-weight:500;color:var(--pn-text-2,#a1a6b3);padding:4px 10px;border-radius:4px;position:relative;transition:transform 180ms ease,letter-spacing 180ms ease,filter 180ms ease,color 180ms ease,box-shadow 180ms ease;}
                            .pn-eff-card[data-eff="h-zoom"]:hover .pn-eff-pill{transform:scale(1.1);color:var(--pn-text);}
                            .pn-eff-card[data-eff="h-lift"]:hover .pn-eff-pill{transform:translateY(-2px);color:var(--pn-text);}
                            .pn-eff-card[data-eff="h-underline"] .pn-eff-pill::after{content:"";position:absolute;left:10px;right:10px;bottom:1px;height:1.5px;background:var(--pn-accent,#d4af5a);transform:scaleX(0);transition:transform 180ms ease;}
                            .pn-eff-card[data-eff="h-underline"]:hover .pn-eff-pill{color:var(--pn-text);}
                            .pn-eff-card[data-eff="h-underline"]:hover .pn-eff-pill::after{transform:scaleX(1);}
                            .pn-eff-card[data-eff="h-spacing"]:hover .pn-eff-pill{letter-spacing:.14em;color:var(--pn-text);}
                            .pn-eff-card[data-eff="h-brightness"]:hover .pn-eff-pill{filter:brightness(1.35);color:#fff;}
                            .pn-eff-card[data-eff="h-glow"]:hover .pn-eff-pill{color:#fff;box-shadow:0 0 12px rgba(212,175,90,.45);}
                            </style>

                            <!-- Efectos de Hover Seleccionables -->
                            <div style="margin-top:16px; padding-top:14px; border-top:1px solid var(--pn-border, #262932);">
                                <h6 style="margin:0 0 4px 0; font-size:12px; font-weight:500; color:var(--pn-text, #f4f5f7);">
                                    Efectos de hover <span style="color:var(--pn-text-3);font-weight:400;">— pasá el cursor sobre cada muestra</span>
                                </h6>
                                <?php
                                $h_effects = $d['catalogo_beta_header_btn_hover_effects'] ?? [];
                                if (!is_array($h_effects)) $h_effects = [];
                                $hover_cards = [
                                    'zoom'       => ['title' => 'Zoom sutil', 'sub' => 'Escala 1.08 sin halos.', 'eff' => 'h-zoom'],
                                    'lift'       => ['title' => 'Elevación', 'sub' => 'Desplazamiento vertical limpio.', 'eff' => 'h-lift'],
                                    'underline'  => ['title' => 'Subrayado dinámico', 'sub' => 'Línea inferior en hover.', 'eff' => 'h-underline'],
                                    'spacing'    => ['title' => 'Espaciado de letras', 'sub' => 'Expansión suave de tracking.', 'eff' => 'h-spacing'],
                                    'brightness' => ['title' => 'Brillo sutil', 'sub' => 'Mayor contraste del texto.', 'eff' => 'h-brightness'],
                                    'glow'       => ['title' => 'Glow / Halo', 'sub' => 'Opcional, aura alrededor.', 'eff' => 'h-glow'],
                                ];
                                ?>
                                <div style="display:grid; grid-template-columns: repeat(auto-fill, minmax(195px, 1fr)); gap:10px; margin-top:10px;">
                                    <?php foreach ($hover_cards as $hkey => $hc): ?>
                                    <label class="pn-eff-card" data-eff="<?php echo esc_attr($hc['eff']); ?>">
                                        <div class="pn-eff-stage"><span class="pn-eff-pill">Colección</span></div>
                                        <div style="display:flex; align-items:flex-start; gap:8px;">
                                            <input type="checkbox" name="prontera_spa_options[catalogo_beta_header_btn_hover_effects][]" value="<?php echo esc_attr($hkey); ?>" <?php checked(in_array($hkey, $h_effects, true)); ?> onchange="updateCBPreview()" style="margin-top:2px;">
                                            <div>
                                                <strong style="display:block; font-size:12px; font-weight:500; color:var(--pn-text);"><?php echo esc_html($hc['title']); ?></strong>
                                                <span style="font-size:11px; color:var(--pn-text-3);"><?php echo esc_html($hc['sub']); ?></span>
                                            </div>
                                        </div>
                                    </label>
                                    <?php endforeach; ?>
                                </div>
                            </div>

                            <!-- Efectos de Activo / Seleccionado Seleccionables -->
                            <div style="margin-top:16px; padding-top:14px; border-top:1px solid var(--pn-border, #262932);">
                                <h6 style="margin:0 0 4px 0; font-size:12px; font-weight:500; color:var(--pn-text, #f4f5f7);">
                                    Efectos de ítem activo
                                </h6>
                                <p style="color:var(--pn-text-3, #717684); font-size:11px; margin:0 0 10px 0;">Indicador visual continuo para la pestaña o categoría actualmente abierta.</p>
                                <?php
                                $a_effects = $d['catalogo_beta_header_btn_active_effects'] ?? [];
                                if (!is_array($a_effects)) $a_effects = [];
                                if (!empty($d['catalogo_beta_header_btn_underline']) && !in_array('underline', $a_effects, true)) {
                                    $a_effects[] = 'underline';
                                }
                                $active_cards = [
                                    'underline'     => ['title' => 'Barrita inferior', 'sub' => 'Línea limpia en la base.', 'stage' => '<span style="font-size:11px;font-weight:600;color:var(--pn-text);padding:3px 6px;border-bottom:2px solid var(--pn-accent,#d4af5a);">Colección</span>'],
                                    'highlight'     => ['title' => 'Insignia sólida', 'sub' => 'Fondo de contraste limpio.', 'stage' => '<span style="font-size:11px;font-weight:600;color:#0b0c0e;background:var(--pn-accent,#d4af5a);padding:3px 10px;border-radius:4px;">Colección</span>'],
                                    'zoom'          => ['title' => 'Texto destacado', 'sub' => 'Escala y peso mayor.', 'stage' => '<span style="font-size:13px;font-weight:700;color:var(--pn-text);">Colección</span>'],
                                    'glow'          => ['title' => 'Resplandor activo', 'sub' => 'Opcional, aura continua.', 'stage' => '<span style="font-size:11px;font-weight:600;color:#fff;padding:3px 9px;border-radius:4px;box-shadow:0 0 10px rgba(212,175,90,.45);">Colección</span>'],
                                    'border_glow'   => ['title' => 'Borde contraste', 'sub' => 'Marco perimetral nítido.', 'stage' => '<span style="font-size:11px;font-weight:600;color:var(--pn-text);padding:3px 9px;border-radius:4px;border:1px solid var(--pn-accent,#d4af5a);">Colección</span>'],
                                    'indicator_dot' => ['title' => 'Punto indicador', 'sub' => 'Dot discreto debajo.', 'stage' => '<span style="display:inline-flex;flex-direction:column;align-items:center;gap:2px;font-size:11px;font-weight:600;color:var(--pn-text);">Colección<span style="width:4px;height:4px;border-radius:99px;background:var(--pn-accent,#d4af5a);"></span></span>'],
                                ];
                                ?>
                                <div style="display:grid; grid-template-columns: repeat(auto-fill, minmax(195px, 1fr)); gap:10px;">
                                    <?php foreach ($active_cards as $akey => $ac): ?>
                                    <label class="pn-eff-card">
                                        <div class="pn-eff-stage"><?php echo $ac['stage']; ?></div>
                                        <div style="display:flex; align-items:flex-start; gap:8px;">
                                            <input type="checkbox" name="prontera_spa_options[catalogo_beta_header_btn_active_effects][]" value="<?php echo esc_attr($akey); ?>" <?php checked(in_array($akey, $a_effects, true)); ?> onchange="updateCBPreview()" style="margin-top:2px;">
                                            <div>
                                                <strong style="display:block; font-size:12px; font-weight:500; color:var(--pn-text);"><?php echo esc_html($ac['title']); ?></strong>
                                                <span style="font-size:11px; color:var(--pn-text-3);"><?php echo esc_html($ac['sub']); ?></span>
                                            </div>
                                        </div>
                                    </label>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        </div>

                        <!-- Configuración del Botón del Carrito / Acción Personalizada -->
                        <div style="background:#1f2937; padding:18px; border-radius:8px; margin-bottom:16px; border:1px solid #374151;">
                            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:8px; flex-wrap:wrap; gap:8px;">
                                <h5 style="margin:0; font-size:13px; color:#93c5fd; text-transform:uppercase; letter-spacing:0.05em; display:flex; align-items:center; gap:6px;">
                                    Botón del Carrito / Acción Personalizada del Header
                                </h5>
                                <span style="font-size:11px; background:#1e3a8a; color:#93c5fd; border:1px solid #1d4ed8; padding:2px 8px; border-radius:4px; font-weight:600;">
                                    ☰ Gestionado en Categorías & Páginas (Drag & Drop)
                                </span>
                            </div>
                            <p style="color:#9ca3af; font-size:11px; margin-bottom:14px;">La <strong>activación, orden y posición relativa</strong> del botón del carrito se configuran en el <strong>Editor Drag & Drop del Menú</strong>. Desde aquí podés personalizar su comportamiento al hacer clic y su estilo visual.</p>

                            <div style="margin-bottom:14px;">
                                <?php
                                echo Prontera_Admin_UI::render_visual_select([
                                    'name'     => 'prontera_spa_options[catalogo_beta_cart_button_action]',
                                    'value'    => $d['catalogo_beta_cart_button_action'] ?? 'cart',
                                    'cols'     => 3,
                                    'label'    => 'Acción al hacer clic en el botón derecho del header',
                                    'onchange' => 'updateCBPreview()',
                                    'options'  => [
                                        'cart' => ['title' => 'Carrito WooCommerce', 'sub' => 'Abre carrito lateral', 'preview' => '<div style="display:flex;align-items:center;gap:6px;color:var(--pn-text-2);">' . Prontera_Admin_UI::icon('shopping-bag', 16) . '<span style="font-size:11px;">Carrito (2)</span></div>'],
                                        'page' => ['title' => 'Panel deslizante', 'sub' => 'Abre página o módulo', 'preview' => '<div style="display:flex;align-items:center;gap:6px;color:var(--pn-text-2);">' . Prontera_Admin_UI::icon('layout', 16) . '<span style="font-size:11px;">Drawer SPA</span></div>'],
                                        'link' => ['title' => 'Enlace externo', 'sub' => 'WhatsApp o URL', 'preview' => '<div style="display:flex;align-items:center;gap:6px;color:var(--pn-text-2);">' . Prontera_Admin_UI::icon('external-link', 16) . '<span style="font-size:11px;">URL directa</span></div>'],
                                    ],
                                ]);
                                ?>
                            </div>
                            <div style="margin-bottom:14px;">
                                <?php
                                echo Prontera_Admin_UI::render_visual_select([
                                    'name'     => 'prontera_spa_options[catalogo_beta_cart_button_display_mode]',
                                    'value'    => $d['catalogo_beta_cart_button_display_mode'] ?? 'icon_only',
                                    'cols'     => 3,
                                    'label'    => 'Presentación visual del botón',
                                    'onchange' => 'updateCBPreview()',
                                    'options'  => [
                                        'icon_only' => ['title' => 'Solo ícono', 'preview' => '<span style="display:inline-flex;align-items:center;justify-content:center;width:30px;height:30px;border-radius:8px;border:1px solid var(--pn-border-strong);color:var(--pn-text);">' . Prontera_Admin_UI::icon('shopping-bag', 14) . '</span>'],
                                        'text_only' => ['title' => 'Solo texto', 'preview' => '<span style="display:inline-flex;padding:5px 10px;border-radius:6px;border:1px solid var(--pn-border-strong);color:var(--pn-text);font-size:11px;font-weight:500;">Carrito</span>'],
                                        'icon_text' => ['title' => 'Ícono y texto', 'preview' => '<span style="display:inline-flex;align-items:center;gap:5px;padding:5px 10px;border-radius:6px;border:1px solid var(--pn-border-strong);color:var(--pn-text);font-size:11px;font-weight:500;">' . Prontera_Admin_UI::icon('shopping-bag', 13) . 'Carrito</span>'],
                                    ],
                                ]);
                                ?>
                            </div>
                            <div class="cb-admin-grid">
                                <div class="cb-admin-field" style="grid-column: 1 / -1;">
                                    <label>URL de destino (para páginas o enlaces)</label>
                                    <input type="text" name="prontera_spa_options[catalogo_beta_cart_button_url]"
                                           value="<?php echo esc_attr($d['catalogo_beta_cart_button_url'] ?? ''); ?>"
                                           placeholder="ej: /contacto/ o https://wa.me/54911..." onchange="updateCBPreview()">
                                </div>
                            </div>
                        </div>

                        <!-- Fondos, Transparencia & Bordes -->
                        <div style="background:#1f2937; padding:18px; border-radius:8px; margin-bottom:16px; border:1px solid #374151;">
                            <h5 style="margin:0 0 12px 0; font-size:13px; color:#93c5fd; text-transform:uppercase; letter-spacing:0.05em;">
                                Fondos, Transparencia & Desenfoque
                            </h5>
                            <div class="cb-admin-grid" style="margin-bottom:16px;">
                                <div class="cb-admin-field" style="grid-column: span 2;">
                                    <label>Fondo Estático / Inicial (Admite RGBA o linear-gradient para Glassmorphism)</label>
                                    <div class="cb-color-row" style="display:flex; align-items:center; gap:8px;">
                                        <input type="text" id="cb_hdr_bg_static_input" name="prontera_spa_options[catalogo_beta_header_bg_static]" value="<?php echo esc_attr($d['catalogo_beta_header_bg_static'] ?? 'linear-gradient(180deg, rgba(10, 10, 10, 0.85) 0%, rgba(10, 10, 10, 0.35) 70%, rgba(10, 10, 10, 0) 100%)'); ?>" maxlength="160" oninput="updateCBPreview();" style="flex:1; min-width:260px;">
                                    </div>
                                    <div style="margin-top:6px; display:flex; flex-wrap:wrap; gap:6px;">
                                        <button type="button" class="button button-small" style="background:#111827; color:#93c5fd; border:1px solid #3b82f6;" onclick="document.getElementById('cb_hdr_bg_static_input').value='linear-gradient(180deg, rgba(10, 10, 10, 0.85) 0%, rgba(10, 10, 10, 0.35) 70%, rgba(10, 10, 10, 0) 100%)'; updateCBPreview();">Glass Gradiente Original</button>
                                        <button type="button" class="button button-small" style="background:#111827; color:#93c5fd; border:1px solid #374151;" onclick="document.getElementById('cb_hdr_bg_static_input').value='rgba(10, 10, 10, 0.65)'; updateCBPreview();">🍸 Glass Sutil</button>
                                        <button type="button" class="button button-small" style="background:#111827; color:#93c5fd; border:1px solid #374151;" onclick="document.getElementById('cb_hdr_bg_static_input').value='rgba(10, 10, 10, 0.85)'; updateCBPreview();">🌫Glass Oscuro</button>
                                        <button type="button" class="button button-small" style="background:#111827; color:#93c5fd; border:1px solid #374151;" onclick="document.getElementById('cb_hdr_bg_static_input').value='rgba(0, 0, 0, 0)'; updateCBPreview();">🪟 Transparente 100%</button>
                                    </div>
                                </div>
                                <div class="cb-admin-field" style="grid-column: span 2;">
                                    <label>Fondo al Hacer Scroll (Fijo / Merged)</label>
                                    <div class="cb-color-row" style="display:flex; align-items:center; gap:8px;">
                                        <input type="text" id="cb_hdr_bg_scrolled_input" name="prontera_spa_options[catalogo_beta_header_bg_scrolled]" value="<?php echo esc_attr($d['catalogo_beta_header_bg_scrolled'] ?? 'rgba(10, 10, 10, 0.88)'); ?>" maxlength="160" oninput="updateCBPreview();" style="flex:1; min-width:260px;">
                                    </div>
                                    <div style="margin-top:6px; display:flex; flex-wrap:wrap; gap:6px;">
                                        <button type="button" class="button button-small" style="background:#111827; color:#93c5fd; border:1px solid #3b82f6;" onclick="document.getElementById('cb_hdr_bg_scrolled_input').value='rgba(10, 10, 10, 0.88)'; updateCBPreview();">🌫Glass Scroll (Recomendado)</button>
                                        <button type="button" class="button button-small" style="background:#111827; color:#93c5fd; border:1px solid #374151;" onclick="document.getElementById('cb_hdr_bg_scrolled_input').value='rgba(10, 10, 10, 0.95)'; updateCBPreview();">⬛ Oscuro Denso</button>
                                    </div>
                                </div>
                                <div class="cb-admin-field">
                                    <label>Blur / Desenfoque Estático (px)</label>
                                    <input type="number" name="prontera_spa_options[catalogo_beta_header_blur_static]"
                                           value="<?php echo esc_attr($d['catalogo_beta_header_blur_static'] ?? 16); ?>"
                                           min="0" max="50" step="1">
                                </div>
                                <div class="cb-admin-field">
                                    <label>Blur / Desenfoque al Scroll (px)</label>
                                    <input type="number" name="prontera_spa_options[catalogo_beta_header_blur_scrolled]"
                                           value="<?php echo esc_attr($d['catalogo_beta_header_blur_scrolled'] ?? 20); ?>"
                                           min="0" max="50" step="1">
                                </div>
                                <div class="cb-admin-field">
                                    <label>Color Borde Inferior</label>
                                    <div class="cb-color-row">
                                        <input type="text" name="prontera_spa_options[catalogo_beta_header_border_color]" value="<?php echo esc_attr($d['catalogo_beta_header_border_color'] ?? 'rgba(255, 255, 255, 0.08)'); ?>" maxlength="40" oninput="updateCBPreview();" style="width:180px;">
                                    </div>
                                </div>
                            </div>

                            <div style="display:flex; flex-wrap:wrap; gap:20px;">
                                <div class="cb-toggle-row">
                                    <label class="cb-toggle">
                                        <input type="checkbox" name="prontera_spa_options[catalogo_beta_header_border_bottom]" value="1" <?php checked(!empty($d['catalogo_beta_header_border_bottom'])); ?>>
                                        <span class="cb-toggle-slider"></span>
                                    </label>
                                    <span class="cb-toggle-label">Mostrar Borde Inferior en el Header</span>
                                </div>
                            </div>
                        </div>

                        <!-- Toggles Adicionales Globales -->
                        <div style="display:flex; flex-wrap:wrap; gap:20px; margin-bottom:18px;">
                            <div class="cb-toggle-row">
                                <label class="cb-toggle">
                                    <input type="checkbox" name="prontera_spa_options[catalogo_beta_header_element_scaling]" value="1" <?php checked(!empty($d['catalogo_beta_header_element_scaling'])); ?>>
                                    <span class="cb-toggle-slider"></span>
                                </label>
                                <span class="cb-toggle-label">Auto-escalar Elementos Proporcionalmente a la Altura del Header (Opcional)</span>
                            </div>
                            <div class="cb-toggle-row">
                                <label class="cb-toggle">
                                    <input type="checkbox" name="prontera_spa_options[catalogo_beta_header_pills_glow_inner]" value="1" <?php checked(!empty($d['catalogo_beta_header_pills_glow_inner'])); ?>>
                                    <span class="cb-toggle-slider"></span>
                                </label>
                                <span class="cb-toggle-label">Glow Interno en Píldora de Producto [Opcional] (Desactivado: elimina resplandor artificial)</span>
                            </div>
                            <div class="cb-toggle-row">
                                <label class="cb-toggle">
                                    <input type="checkbox" name="prontera_spa_options[catalogo_beta_show_category_hud]" value="1" <?php checked(!isset($d['catalogo_beta_show_category_hud']) || !empty($d['catalogo_beta_show_category_hud'])); ?> onchange="updateCBPreview()">
                                    <span class="cb-toggle-slider"></span>
                                </label>
                                <span class="cb-toggle-label">Mostrar Cartel Flotante HUD al Cambiar de Sección</span>
                            </div>
                        </div>

                        <!-- Contextual Snippet Preview Box Header -->
                        <div class="cb-snippet-box">
                            <div class="cb-snippet-header">🔍 Recuadro de Vista Previa Contextual: Encabezado Configurado</div>
                            <div class="cb-snippet-preview">
                                <div id="cb-snip-header-demo" style="background:#111827; padding:12px 16px; border-radius:6px; display:flex; align-items:center; justify-content:space-between; border:1px solid #374151;">
                                    <div style="display:flex; align-items:center; gap:8px;">
                                        <span style="font-size:14px; font-weight:700; color:#f9fafb; display:inline-flex; align-items:center; gap:6px;">PRONTERA SPA <span style="font-size:10px; font-weight:700; background:#2563eb; color:#fff; border-radius:4px; padding:1px 6px;">v1</span></span>
                                    </div>
                                    <div style="display:flex; gap:8px;">
                                        <span style="background:#2563eb; color:#fff; padding:3px 10px; border-radius:4px; font-size:11px; font-weight:600;">Colección</span>
                                        <span style="background:#1f2937; color:#9ca3af; padding:3px 10px; border-radius:4px; font-size:11px;">Novedades</span>
                                    </div>
                                    <div style="font-size:12px; color:#9ca3af;">Carrito</div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- ═══════════════════════════════════════════════════════════
                     SECCIÓN DEDICADA: Gestión Integral de Logos & Marca (Desktop & Móvil)
                ═══════════════════════════════════════════════════════════ -->
                <div id="sec-header-logo" class="cb-admin-section<?php echo (!$is_sec_visible('header', 'logo')) ? ' hidden-by-filter' : ''; ?>" data-category="header" data-subtab="logo">
                    <h3>
                        <span>Logotipos y marca (desplegado y plegado)</span>
                        <?php echo Prontera_Admin_UI::scope_badge('both'); ?>
                    </h3>
                    <p style="color:#9ca3af; font-size:12px; margin-bottom:18px;">
                        Configurá de forma totalmente independiente los logos para <strong>Desktop</strong> y <strong>Móvil</strong>, tanto en su estado <strong>Desplegado</strong> (en portada/tope) como <strong>Plegado</strong> (al hacer scroll o contraerse). Cada estado puede ser Solo Imagen, Solo Texto o Imagen + Texto, con imágenes y dimensiones distintas.
                    </p>

                    <!-- Device Switcher Bar -->
                    <div class="cb-device-switch-bar">
                        <span class="cb-device-switch-label">Filtrar por dispositivo:</span>
                        <button type="button" class="cb-device-tab-btn active" onclick="cbFilterDevice('all', this)"><span>👁</span> Todos</button>
                        <button type="button" class="cb-device-tab-btn" onclick="cbFilterDevice('desktop', this)"><span>🖥</span> Solo Desktop</button>
                        <button type="button" class="cb-device-tab-btn" onclick="cbFilterDevice('mobile', this)"><span>📱</span> Solo Móvil</button>
                    </div>

                    <!-- ══════════════════════════════════════════════════
                         BLOQUE 1: 🖥SECTOR DESKTOP (Logos en Computadoras)
                    ══════════════════════════════════════════════════ -->
                    <div class="cb-device-card cb-device-card--desktop">
                        <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:14px; flex-wrap:wrap; gap:8px;">
                            <h4 style="margin:0; font-size:14px; font-weight:700; color:#f9fafb; display:flex; align-items:center; gap:8px;">
                                <span>🖥</span> Logos Exclusivos de Desktop
                            </h4>
                            <span class="cb-device-badge cb-device-badge--desktop">🖥Sector Desktop</span>
                        </div>
                        <p style="color:#9ca3af; font-size:11px; margin-bottom:16px;">Configuración de logo principal (desplegado) e isotipo compacto (plegado al hacer scroll) para computadoras.</p>

                        <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(320px, 1fr)); gap:16px;">
                            <!-- 🖥1. DESKTOP DESPLEGADO -->
                            <div style="background:#1f2937; border:1px solid #374151; border-radius:8px; padding:16px;">
                                <h5 style="margin:0 0 10px 0; color:#93c5fd; font-size:13px; font-weight:600; text-transform:uppercase; letter-spacing:0.05em; display:flex; align-items:center; gap:8px;">
                                    <span>🖥</span> 1. Logo Desktop Desplegado (Principal)
                                </h5>
                                <p style="font-size:11px; color:#9ca3af; margin-bottom:12px;">Estado visual en computadoras cuando la página está en el tope superior.</p>

                                <div style="margin-bottom:12px;">
                                    <?php
                                    echo Prontera_Admin_UI::render_visual_select([
                                        'name'     => 'prontera_spa_options[catalogo_beta_logo_desktop_type]',
                                        'id'       => 'cb-logo-dt-type-select',
                                        'value'    => $d['catalogo_beta_logo_desktop_type'] ?? 'image_only',
                                        'cols'     => 2,
                                        'label'    => 'Tipo de logo desktop desplegado',
                                        'onchange' => 'updateCBPreview()',
                                        'options'  => [
                                            'image_only'    => ['title' => 'Solo imagen', 'sub' => 'PNG / SVG / WebP', 'preview' => '<div style="width:26px;height:18px;border-radius:3px;background:var(--pn-accent,#d4af5a);opacity:.85;"></div>'],
                                            'text_only'     => ['title' => 'Solo texto', 'sub' => 'Wordmark', 'preview' => '<span style="font-size:12px;font-weight:700;letter-spacing:.08em;color:var(--pn-text);">MARCA</span>'],
                                            'image_text'    => ['title' => 'Imagen + texto', 'sub' => 'Isotexto', 'preview' => '<div style="display:flex;align-items:center;gap:5px;"><span style="width:14px;height:14px;border-radius:3px;background:var(--pn-accent,#d4af5a);"></span><span style="font-size:11px;font-weight:600;color:var(--pn-text);">MARCA</span></div>'],
                                            'brand_tagline' => ['title' => 'Texto + bajada', 'sub' => 'Con tagline', 'preview' => '<div style="display:flex;flex-direction:column;align-items:center;line-height:1.1;"><span style="font-size:11px;font-weight:700;color:var(--pn-text);">MARCA</span><span style="font-size:8px;letter-spacing:.12em;color:var(--pn-text-3);">ARGENTINA</span></div>'],
                                        ],
                                    ]);
                                    ?>
                                </div>

                                <div class="cb-admin-field" style="margin-bottom:12px;">
                                    <label style="font-size:11px; font-weight:700; color:#9ca3af;">Imagen Desktop Desplegado:</label>
                                    <div style="display:flex; align-items:center; gap:10px;">
                                        <div id="cb-logo-dt-img-preview-wrap" style="width:48px; height:48px; border-radius:6px; background:#111827; border:1px solid #4b5563; display:flex; align-items:center; justify-content:center; overflow:hidden; flex-shrink:0;">
                                            <?php 
                                            $dt_img_val = !empty($d['catalogo_beta_logo_desktop_img_url']) ? $d['catalogo_beta_logo_desktop_img_url'] : ($d['catalogo_beta_logo_img_url'] ?? '');
                                            if (!empty($dt_img_val)): ?>
                                            <img src="<?php echo esc_url($dt_img_val); ?>" style="max-width:100%; max-height:100%; object-fit:contain;">
                                            <?php else: ?>
                                            <span style="font-size:9px; color:#6b7280;">(Sin img)</span>
                                            <?php endif; ?>
                                        </div>
                                        <div style="flex:1;">
                                            <input type="text" id="cb-logo-dt-img-url-input" name="prontera_spa_options[catalogo_beta_logo_desktop_img_url]"
                                                   value="<?php echo esc_attr($dt_img_val); ?>"
                                                   placeholder="https://.../logo-desktop.png" style="width:100%; font-size:11px; margin-bottom:4px;" onchange="updateDynamicLogoPreview('cb-logo-dt-img-url-input', 'cb-logo-dt-img-preview-wrap')">
                                            <div style="display:flex; gap:6px;">
                                                <button type="button" class="button button-small" onclick="selectWPLogoDynamic('cb-logo-dt-img-url-input', 'cb-logo-dt-img-preview-wrap', 'Seleccionar Logo Desktop Desplegado')" style="font-size:11px;">Elegir</button>
                                                <button type="button" class="button button-small" onclick="clearWPLogoDynamic('cb-logo-dt-img-url-input', 'cb-logo-dt-img-preview-wrap')" style="font-size:11px; color:#ef4444;">✕</button>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <div style="display:grid; grid-template-columns:1fr 1fr; gap:10px; margin-bottom:12px;">
                                    <div class="cb-admin-field">
                                        <label style="font-size:11px; font-weight:700; color:#9ca3af;">Texto (Opcional):</label>
                                        <input type="text" name="prontera_spa_options[catalogo_beta_logo_desktop_text]" value="<?php echo esc_attr($d['catalogo_beta_logo_desktop_text'] ?? ''); ?>" placeholder="<?php bloginfo('name'); ?>" style="width:100%; font-size:11px;" onchange="updateCBPreview()">
                                    </div>
                                    <div class="cb-admin-field">
                                        <label style="font-size:11px; font-weight:700; color:#9ca3af;">Bajada / Tagline:</label>
                                        <input type="text" name="prontera_spa_options[catalogo_beta_logo_desktop_tagline]" value="<?php echo esc_attr($d['catalogo_beta_logo_desktop_tagline'] ?? 'ARGENTINA'); ?>" placeholder="ARGENTINA" style="width:100%; font-size:11px;" onchange="updateCBPreview()">
                                    </div>
                                </div>

                                <div style="margin-bottom:12px;">
                                    <?php
                                    echo Prontera_Admin_UI::render_visual_select([
                                        'name'     => 'prontera_spa_options[catalogo_beta_logo_tagline_align]',
                                        'value'    => $d['catalogo_beta_logo_tagline_align'] ?? 'left',
                                        'cols'     => 3,
                                        'label'    => 'Alineación de bajada / tagline',
                                        'onchange' => 'updateCBPreview()',
                                        'options'  => [
                                            'left'   => ['title' => 'Izquierda', 'preview' => '<div style="width:70%;display:flex;flex-direction:column;align-items:flex-start;gap:2px;"><span style="width:70%;height:4px;background:var(--pn-text-2);border-radius:1px;"></span><span style="width:45%;height:2px;background:var(--pn-accent,#d4af5a);border-radius:1px;"></span></div>'],
                                            'center' => ['title' => 'Centrado', 'preview' => '<div style="width:70%;display:flex;flex-direction:column;align-items:center;gap:2px;"><span style="width:70%;height:4px;background:var(--pn-text-2);border-radius:1px;"></span><span style="width:45%;height:2px;background:var(--pn-accent,#d4af5a);border-radius:1px;"></span></div>'],
                                            'right'  => ['title' => 'Derecha', 'preview' => '<div style="width:70%;display:flex;flex-direction:column;align-items:flex-end;gap:2px;"><span style="width:70%;height:4px;background:var(--pn-text-2);border-radius:1px;"></span><span style="width:45%;height:2px;background:var(--pn-accent,#d4af5a);border-radius:1px;"></span></div>'],
                                        ],
                                    ]);
                                    ?>
                                </div>
                                <div class="cb-admin-field" style="margin-bottom:12px;">
                                    <label style="font-size:11px; font-weight:500; color:var(--pn-text-2);">Color bajada (opcional)</label>
                                    <input type="text" name="prontera_spa_options[catalogo_beta_logo_tagline_color]" value="<?php echo esc_attr($d['catalogo_beta_logo_tagline_color'] ?? ''); ?>" placeholder="Heredar o #d4af5a" style="width:100%; font-size:11px;" onchange="updateCBPreview()">
                                </div>

                                <div class="cb-admin-field">
                                    <label style="font-size:11px; font-weight:700; color:#9ca3af;">Altura / Tamaño Máximo (px):</label>
                                    <input type="number" name="prontera_spa_options[catalogo_beta_logo_desktop_size]" value="<?php echo esc_attr($d['catalogo_beta_logo_desktop_size'] ?? 44); ?>" min="14" max="150" step="2" onchange="updateCBPreview()" style="width:100%;">
                                </div>
                            </div>

                            <!-- 🖥2. DESKTOP PLEGADO (SCROLL / STICKY) -->
                            <div style="background:#1f2937; border:1px solid #374151; border-radius:8px; padding:16px;">
                                <h5 style="margin:0 0 10px 0; color:#93c5fd; font-size:13px; font-weight:600; text-transform:uppercase; letter-spacing:0.05em; display:flex; align-items:center; gap:8px;">
                                    <span>🖥</span> 2. Logo Desktop Plegado (Al Scrollear)
                                </h5>
                                <p style="font-size:11px; color:#9ca3af; margin-bottom:12px;">Estado visual en computadoras cuando el header se contrae al bajar la página.</p>

                                <div class="cb-toggle-row" style="margin-bottom:12px;">
                                    <label class="cb-toggle">
                                        <input type="checkbox" name="prontera_spa_options[catalogo_beta_logo_desktop_merge]" value="1" <?php checked(!isset($d['catalogo_beta_logo_desktop_merge']) || !empty($d['catalogo_beta_logo_desktop_merge'])); ?>>
                                        <span class="cb-toggle-slider"></span>
                                    </label>
                                    <span class="cb-toggle-label" style="font-size:12px; font-weight:600; color:#f9fafb;">Activar Plegado / Merge al Scroll en Desktop</span>
                                </div>

                                <div style="margin-bottom:14px;">
                                    <?php
                                    echo Prontera_Admin_UI::render_visual_select([
                                        'name'     => 'prontera_spa_options[catalogo_beta_logo_interaction_mode]',
                                        'value'    => $d['catalogo_beta_logo_interaction_mode'] ?? 'scroll_auto',
                                        'cols'     => 3,
                                        'label'    => 'Modo de plegado Desktop',
                                        'onchange' => 'updateCBPreview()',
                                        'options'  => [
                                            'scroll_auto'  => ['title' => 'Al scrollear', 'sub' => 'Automático', 'preview' => '<div style="font-size:10px;color:var(--pn-text-2);font-family:var(--pn-mono);">scroll ↓</div>'],
                                            'click_toggle' => ['title' => 'Al hacer clic', 'sub' => 'Manual en logo', 'preview' => '<div style="font-size:10px;color:var(--pn-text-2);font-family:var(--pn-mono);">click</div>'],
                                            'none'         => ['title' => 'Sin plegado', 'sub' => 'Siempre fijo', 'preview' => '<div style="font-size:10px;color:var(--pn-text-3);font-family:var(--pn-mono);">fijo</div>'],
                                        ],
                                    ]);
                                    ?>
                                </div>
                                <div style="margin-bottom:14px;">
                                    <?php
                                    echo Prontera_Admin_UI::render_visual_select([
                                        'name'     => 'prontera_spa_options[catalogo_beta_logo_fold_effect]',
                                        'value'    => $d['catalogo_beta_logo_fold_effect'] ?? 'fade_shrink',
                                        'cols'     => 4,
                                        'label'    => 'Efecto de transición al plegar',
                                        'onchange' => 'updateCBPreview()',
                                        'options'  => [
                                            'fade_shrink' => ['title' => 'Desvanecer y escalar', 'replay' => true, 'preview' => '<span class="pn-demo-expand" style="font-size:10px;font-weight:500;color:var(--pn-text);">LOGO</span>'],
                                            'fade'        => ['title' => 'Solo desvanecer', 'replay' => true, 'preview' => '<span class="pn-demo-fadeup" style="font-size:10px;font-weight:500;color:var(--pn-text);">LOGO</span>'],
                                            'slide_left'  => ['title' => 'Deslizar izquierda', 'replay' => true, 'preview' => '<span class="pn-demo-slideup" style="font-size:10px;font-weight:500;color:var(--pn-text);">← LOGO</span>'],
                                            'none'        => ['title' => 'Instantáneo', 'preview' => '<span style="font-size:10px;color:var(--pn-text-3);">0ms</span>'],
                                        ],
                                    ]);
                                    ?>
                                </div>

                                <div style="margin-bottom:12px;">
                                    <?php
                                    echo Prontera_Admin_UI::render_visual_select([
                                        'name'     => 'prontera_spa_options[catalogo_beta_logo_desktop_collapsed_type]',
                                        'id'       => 'cb-logo-dt-col-type-select',
                                        'value'    => $d['catalogo_beta_logo_desktop_collapsed_type'] ?? 'image_only',
                                        'cols'     => 3,
                                        'label'    => 'Tipo de logo desktop plegado',
                                        'onchange' => 'updateCBPreview()',
                                        'options'  => [
                                            'image_only' => ['title' => 'Isotipo', 'preview' => '<div style="width:18px;height:18px;border-radius:4px;background:var(--pn-accent,#d4af5a);"></div>'],
                                            'text_only'  => ['title' => 'Texto compacto', 'preview' => '<span style="font-size:10px;font-weight:700;color:var(--pn-text);">MK</span>'],
                                            'image_text' => ['title' => 'Icono + texto', 'preview' => '<div style="display:flex;align-items:center;gap:4px;"><span style="width:12px;height:12px;border-radius:3px;background:var(--pn-accent,#d4af5a);"></span><span style="font-size:10px;font-weight:600;color:var(--pn-text);">MK</span></div>'],
                                        ],
                                    ]);
                                    ?>
                                </div>

                                <div class="cb-admin-field" style="margin-bottom:12px;">
                                    <label style="font-size:11px; font-weight:700; color:#9ca3af;">Imagen Desktop Plegado (Isotipo / Icono):</label>
                                    <div style="display:flex; align-items:center; gap:10px;">
                                        <div id="cb-logo-dt-col-img-preview-wrap" style="width:48px; height:48px; border-radius:6px; background:#111827; border:1px solid #4b5563; display:flex; align-items:center; justify-content:center; overflow:hidden; flex-shrink:0;">
                                            <?php 
                                            $dt_col_img_val = !empty($d['catalogo_beta_logo_desktop_collapsed_img_url']) ? $d['catalogo_beta_logo_desktop_collapsed_img_url'] : (!empty($d['catalogo_beta_logo_icon_url']) ? $d['catalogo_beta_logo_icon_url'] : 'https://koux.com.ar/wp-content/uploads/2024/02/LogoBlancoTransparente-1.png');
                                            if (!empty($dt_col_img_val)): ?>
                                            <img src="<?php echo esc_url($dt_col_img_val); ?>" style="max-width:100%; max-height:100%; object-fit:contain;">
                                            <?php else: ?>
                                            <span style="font-size:9px; color:#6b7280;">(Sin img)</span>
                                            <?php endif; ?>
                                        </div>
                                        <div style="flex:1;">
                                            <input type="text" id="cb-logo-dt-col-img-url-input" name="prontera_spa_options[catalogo_beta_logo_desktop_collapsed_img_url]"
                                                   value="<?php echo esc_attr($dt_col_img_val); ?>"
                                                   placeholder="https://.../isotipo-desktop.png" style="width:100%; font-size:11px; margin-bottom:4px;" onchange="updateDynamicLogoPreview('cb-logo-dt-col-img-url-input', 'cb-logo-dt-col-img-preview-wrap')">
                                            <div style="display:flex; gap:6px;">
                                                <button type="button" class="button button-small" onclick="selectWPLogoDynamic('cb-logo-dt-col-img-url-input', 'cb-logo-dt-col-img-preview-wrap', 'Seleccionar Isotipo Desktop Plegado')" style="font-size:11px;">Elegir</button>
                                                <button type="button" class="button button-small" onclick="clearWPLogoDynamic('cb-logo-dt-col-img-url-input', 'cb-logo-dt-col-img-preview-wrap')" style="font-size:11px; color:#ef4444;">✕</button>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <div style="display:grid; grid-template-columns:1fr 1fr; gap:10px;">
                                    <div class="cb-admin-field">
                                        <label style="font-size:11px; font-weight:700; color:#9ca3af;">Texto Compacto:</label>
                                        <input type="text" name="prontera_spa_options[catalogo_beta_logo_desktop_collapsed_text]" value="<?php echo esc_attr($d['catalogo_beta_logo_desktop_collapsed_text'] ?? ''); ?>" placeholder="<?php bloginfo('name'); ?>" style="width:100%; font-size:11px;" onchange="updateCBPreview()">
                                    </div>
                                    <div class="cb-admin-field">
                                        <label style="font-size:11px; font-weight:700; color:#9ca3af;">Altura Plegado (px):</label>
                                        <input type="number" name="prontera_spa_options[catalogo_beta_logo_desktop_collapsed_size]" value="<?php echo esc_attr($d['catalogo_beta_logo_desktop_collapsed_size'] ?? 36); ?>" min="14" max="100" step="2" onchange="updateCBPreview()" style="width:100%;">
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- ══════════════════════════════════════════════════
                         BLOQUE 2: 📱 SECTOR MÓVIL (Logos en Celulares)
                    ══════════════════════════════════════════════════ -->
                    <div class="cb-device-card cb-device-card--mobile">
                        <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:14px; flex-wrap:wrap; gap:8px;">
                            <h4 style="margin:0; font-size:14px; font-weight:700; color:#f9fafb; display:flex; align-items:center; gap:8px;">
                                <span>📱</span> Logos Exclusivos de Móvil
                            </h4>
                            <span class="cb-device-badge cb-device-badge--mobile">📱 Sector Móvil</span>
                        </div>
                        <p style="color:#9ca3af; font-size:11px; margin-bottom:16px;">Configuración de logo en portada (desplegado) e isotipo compacto con autocollapse para celulares.</p>

                        <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(320px, 1fr)); gap:16px;">
                            <!-- 📱 3. MÓVIL DESPLEGADO -->
                            <div style="background:#1f2937; border:1px solid #374151; border-radius:8px; padding:16px;">
                                <h5 style="margin:0 0 10px 0; color:#d8b4fe; font-size:13px; font-weight:600; text-transform:uppercase; letter-spacing:0.05em; display:flex; align-items:center; gap:8px;">
                                    <span>📱</span> 3. Logo Móvil Desplegado (Portada)
                                </h5>
                                <p style="font-size:11px; color:#9ca3af; margin-bottom:12px;">Estado visual en celulares al inicio / tope de la pantalla.</p>

                                <div style="margin-bottom:12px;">
                                    <?php
                                    echo Prontera_Admin_UI::render_visual_select([
                                        'name'     => 'prontera_spa_options[catalogo_beta_logo_mobile_type]',
                                        'id'       => 'cb-logo-mb-type-select',
                                        'value'    => $d['catalogo_beta_logo_mobile_type'] ?? 'image_only',
                                        'cols'     => 2,
                                        'label'    => 'Tipo de logo móvil desplegado',
                                        'onchange' => 'updateCBPreview()',
                                        'options'  => [
                                            'image_only'    => ['title' => 'Solo imagen', 'sub' => 'PNG / SVG / WebP', 'preview' => '<div style="width:24px;height:16px;border-radius:3px;background:var(--pn-accent,#d4af5a);opacity:.85;"></div>'],
                                            'text_only'     => ['title' => 'Solo texto', 'sub' => 'Wordmark', 'preview' => '<span style="font-size:11px;font-weight:700;letter-spacing:.08em;color:var(--pn-text);">MARCA</span>'],
                                            'image_text'    => ['title' => 'Imagen + texto', 'sub' => 'Isotexto', 'preview' => '<div style="display:flex;align-items:center;gap:5px;"><span style="width:12px;height:12px;border-radius:3px;background:var(--pn-accent,#d4af5a);"></span><span style="font-size:10px;font-weight:600;color:var(--pn-text);">MARCA</span></div>'],
                                            'brand_tagline' => ['title' => 'Texto + bajada', 'sub' => 'Con tagline', 'preview' => '<div style="display:flex;flex-direction:column;align-items:center;line-height:1.1;"><span style="font-size:10px;font-weight:700;color:var(--pn-text);">MARCA</span><span style="font-size:7px;letter-spacing:.12em;color:var(--pn-text-3);">ARGENTINA</span></div>'],
                                        ],
                                    ]);
                                    ?>
                                </div>

                                <div class="cb-admin-field" style="margin-bottom:12px;">
                                    <label style="font-size:11px; font-weight:700; color:#9ca3af;">Imagen Móvil Desplegado:</label>
                                    <div style="display:flex; align-items:center; gap:10px;">
                                        <div id="cb-logo-mb-img-preview-wrap" style="width:48px; height:48px; border-radius:6px; background:#111827; border:1px solid #4b5563; display:flex; align-items:center; justify-content:center; overflow:hidden; flex-shrink:0;">
                                            <?php 
                                            $mb_img_val = !empty($d['catalogo_beta_logo_mobile_img_url']) ? $d['catalogo_beta_logo_mobile_img_url'] : (!empty($d['catalogo_beta_logo_img_url']) ? $d['catalogo_beta_logo_img_url'] : 'https://koux.com.ar/wp-content/uploads/2024/02/LogoBlancoTransparente-1.png');
                                            if (!empty($mb_img_val)): ?>
                                            <img src="<?php echo esc_url($mb_img_val); ?>" style="max-width:100%; max-height:100%; object-fit:contain;">
                                            <?php else: ?>
                                            <span style="font-size:9px; color:#6b7280;">(Sin img)</span>
                                            <?php endif; ?>
                                        </div>
                                        <div style="flex:1;">
                                            <input type="text" id="cb-logo-mb-img-url-input" name="prontera_spa_options[catalogo_beta_logo_mobile_img_url]"
                                                   value="<?php echo esc_attr($mb_img_val); ?>"
                                                   placeholder="https://.../logo-mobile.png" style="width:100%; font-size:11px; margin-bottom:4px;" onchange="updateDynamicLogoPreview('cb-logo-mb-img-url-input', 'cb-logo-mb-img-preview-wrap')">
                                            <div style="display:flex; gap:6px;">
                                                <button type="button" class="button button-small" onclick="selectWPLogoDynamic('cb-logo-mb-img-url-input', 'cb-logo-mb-img-preview-wrap', 'Seleccionar Logo Móvil Desplegado')" style="font-size:11px;">Elegir</button>
                                                <button type="button" class="button button-small" onclick="clearWPLogoDynamic('cb-logo-mb-img-url-input', 'cb-logo-mb-img-preview-wrap')" style="font-size:11px; color:#ef4444;">✕</button>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <div style="display:grid; grid-template-columns:1fr 1fr; gap:10px; margin-bottom:12px;">
                                    <div class="cb-admin-field">
                                        <label style="font-size:11px; font-weight:700; color:#9ca3af;">Texto Móvil:</label>
                                        <input type="text" name="prontera_spa_options[catalogo_beta_logo_mobile_text]" value="<?php echo esc_attr($d['catalogo_beta_logo_mobile_text'] ?? ''); ?>" placeholder="<?php bloginfo('name'); ?>" style="width:100%; font-size:11px;" onchange="updateCBPreview()">
                                    </div>
                                    <div class="cb-admin-field">
                                        <label style="font-size:11px; font-weight:700; color:#9ca3af;">Bajada Móvil:</label>
                                        <input type="text" name="prontera_spa_options[catalogo_beta_logo_mobile_tagline]" value="<?php echo esc_attr($d['catalogo_beta_logo_mobile_tagline'] ?? 'ARGENTINA'); ?>" placeholder="ARGENTINA" style="width:100%; font-size:11px;" onchange="updateCBPreview()">
                                    </div>
                                </div>

                                <div class="cb-admin-field">
                                    <label style="font-size:11px; font-weight:700; color:#9ca3af;">Altura / Tamaño Máximo Móvil (px):</label>
                                    <input type="number" name="prontera_spa_options[catalogo_beta_logo_mobile_size]" value="<?php echo esc_attr($d['catalogo_beta_logo_mobile_size'] ?? 36); ?>" min="14" max="120" step="2" onchange="updateCBPreview()" style="width:100%;">
                                </div>
                            </div>

                            <!-- 📱 4. MÓVIL PLEGADO (SCROLL / AUTOCOLLAPSE) -->
                            <div style="background:#1f2937; border:1px solid #374151; border-radius:8px; padding:16px;">
                                <h5 style="margin:0 0 10px 0; color:#d8b4fe; font-size:13px; font-weight:600; text-transform:uppercase; letter-spacing:0.05em; display:flex; align-items:center; gap:8px;">
                                    <span>📱</span> 4. Logo Móvil Plegado (Isotipo / Scroll)
                                </h5>
                                <p style="font-size:11px; color:#9ca3af; margin-bottom:12px;">Estado visual compacto en celulares al scrollear o tras auto-colapso.</p>

                                <div class="cb-toggle-row" style="margin-bottom:8px;">
                                    <label class="cb-toggle">
                                        <input type="checkbox" name="prontera_spa_options[catalogo_beta_logo_mobile_merge]" value="1" <?php checked(!isset($d['catalogo_beta_logo_mobile_merge']) || !empty($d['catalogo_beta_logo_mobile_merge'])); ?>>
                                        <span class="cb-toggle-slider"></span>
                                    </label>
                                    <span class="cb-toggle-label" style="font-size:12px; font-weight:600; color:#f9fafb;">Activar Plegado / Isotipo al Scroll en Móvil</span>
                                </div>

                                <div class="cb-toggle-row" style="margin-bottom:8px;">
                                    <label class="cb-toggle">
                                        <input type="checkbox" name="prontera_spa_options[catalogo_beta_logo_mobile_autocollapse]" value="1" <?php checked(!isset($d['catalogo_beta_logo_mobile_autocollapse']) || !empty($d['catalogo_beta_logo_mobile_autocollapse'])); ?>>
                                        <span class="cb-toggle-slider"></span>
                                    </label>
                                    <span class="cb-toggle-label" style="font-size:11px; color:#cbd5e1;">Auto-contraer Logo en Móvil tras inactividad</span>
                                </div>

                                <div class="cb-toggle-row" style="margin-bottom:12px;">
                                    <label class="cb-toggle">
                                        <input type="checkbox" name="prontera_spa_options[catalogo_beta_logo_mobile_permanent_collapse]" value="1" <?php checked(!isset($d['catalogo_beta_logo_mobile_permanent_collapse']) || !empty($d['catalogo_beta_logo_mobile_permanent_collapse'])); ?>>
                                        <span class="cb-toggle-slider"></span>
                                    </label>
                                    <span class="cb-toggle-label" style="font-size:11px; color:#cbd5e1;">Pliegue permanente (no re-desplegar al subir)</span>
                                </div>

                                <div class="cb-admin-field" style="margin-bottom:14px; background:#111827; border:1px solid #374151; border-radius:6px; padding:10px 12px;">
                                    <label style="font-size:11px; font-weight:700; color:#9ca3af; display:flex; justify-content:space-between; align-items:center; margin-bottom:6px;">
                                        <span>⏱Tiempo de Auto-contracción en Móvil:</span>
                                        <span class="cb-range-val" id="cb-logo-mb-delay-val" style="color:#d8b4fe; font-weight:700; font-size:12px;"><?php echo esc_html($d['catalogo_beta_logo_mobile_collapse_delay'] ?? 3000); ?>ms</span>
                                    </label>
                                    <input type="range" name="prontera_spa_options[catalogo_beta_logo_mobile_collapse_delay]" min="500" max="10000" step="250"
                                           value="<?php echo esc_attr($d['catalogo_beta_logo_mobile_collapse_delay'] ?? 3000); ?>"
                                           oninput="document.getElementById('cb-logo-mb-delay-val').textContent=this.value+'ms'; updateCBPreview();" style="width:100%;">
                                    <p style="font-size:10px; color:#6b7280; margin:4px 0 0 0;">Demora tras ingresar a la tienda o cambiar de sección antes de replegar el logo a su versión compacta.</p>
                                </div>

                                <div style="margin-bottom:12px;">
                                    <?php
                                    echo Prontera_Admin_UI::render_visual_select([
                                        'name'     => 'prontera_spa_options[catalogo_beta_logo_mobile_collapsed_type]',
                                        'id'       => 'cb-logo-mb-col-type-select',
                                        'value'    => $d['catalogo_beta_logo_mobile_collapsed_type'] ?? 'image_only',
                                        'cols'     => 3,
                                        'label'    => 'Tipo de logo móvil plegado',
                                        'onchange' => 'updateCBPreview()',
                                        'options'  => [
                                            'image_only' => ['title' => 'Isotipo', 'preview' => '<div style="width:16px;height:16px;border-radius:4px;background:var(--pn-accent,#d4af5a);"></div>'],
                                            'text_only'  => ['title' => 'Texto compacto', 'preview' => '<span style="font-size:10px;font-weight:700;color:var(--pn-text);">MK</span>'],
                                            'image_text' => ['title' => 'Icono + texto', 'preview' => '<div style="display:flex;align-items:center;gap:4px;"><span style="width:11px;height:11px;border-radius:3px;background:var(--pn-accent,#d4af5a);"></span><span style="font-size:10px;font-weight:600;color:var(--pn-text);">MK</span></div>'],
                                        ],
                                    ]);
                                    ?>
                                </div>

                                <div class="cb-admin-field" style="margin-bottom:12px;">
                                    <label style="font-size:11px; font-weight:700; color:#9ca3af;">Imagen Móvil Plegado (Isotipo / Icono):</label>
                                    <div style="display:flex; align-items:center; gap:10px;">
                                        <div id="cb-logo-mb-col-img-preview-wrap" style="width:48px; height:48px; border-radius:6px; background:#111827; border:1px solid #4b5563; display:flex; align-items:center; justify-content:center; overflow:hidden; flex-shrink:0;">
                                            <?php 
                                            $mb_col_img_val = !empty($d['catalogo_beta_logo_mobile_collapsed_img_url']) ? $d['catalogo_beta_logo_mobile_collapsed_img_url'] : (!empty($d['catalogo_beta_logo_icon_url']) ? $d['catalogo_beta_logo_icon_url'] : 'https://koux.com.ar/wp-content/uploads/2024/02/LogoBlancoTransparente-1.png');
                                            if (!empty($mb_col_img_val)): ?>
                                            <img src="<?php echo esc_url($mb_col_img_val); ?>" style="max-width:100%; max-height:100%; object-fit:contain;">
                                            <?php else: ?>
                                            <span style="font-size:9px; color:#6b7280;">(Sin img)</span>
                                            <?php endif; ?>
                                        </div>
                                        <div style="flex:1;">
                                            <input type="text" id="cb-logo-mb-col-img-url-input" name="prontera_spa_options[catalogo_beta_logo_mobile_collapsed_img_url]"
                                                   value="<?php echo esc_attr($mb_col_img_val); ?>"
                                                   placeholder="https://.../isotipo-mobile.png" style="width:100%; font-size:11px; margin-bottom:4px;" onchange="updateDynamicLogoPreview('cb-logo-mb-col-img-url-input', 'cb-logo-mb-col-img-preview-wrap')">
                                            <div style="display:flex; gap:6px;">
                                                <button type="button" class="button button-small" onclick="selectWPLogoDynamic('cb-logo-mb-col-img-url-input', 'cb-logo-mb-col-img-preview-wrap', 'Seleccionar Isotipo Móvil Plegado')" style="font-size:11px;">Elegir</button>
                                                <button type="button" class="button button-small" onclick="clearWPLogoDynamic('cb-logo-mb-col-img-url-input', 'cb-logo-mb-col-img-preview-wrap')" style="font-size:11px; color:#ef4444;">✕</button>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <div style="display:grid; grid-template-columns:1fr 1fr; gap:10px;">
                                    <div class="cb-admin-field">
                                        <label style="font-size:11px; font-weight:700; color:#9ca3af;">Texto Compacto:</label>
                                        <input type="text" name="prontera_spa_options[catalogo_beta_logo_mobile_collapsed_text]" value="<?php echo esc_attr($d['catalogo_beta_logo_mobile_collapsed_text'] ?? ''); ?>" placeholder="<?php bloginfo('name'); ?>" style="width:100%; font-size:11px;" onchange="updateCBPreview()">
                                    </div>
                                    <div class="cb-admin-field">
                                        <label style="font-size:11px; font-weight:700; color:#9ca3af;">Altura Plegado (px):</label>
                                        <input type="number" name="prontera_spa_options[catalogo_beta_logo_mobile_collapsed_size]" value="<?php echo esc_attr($d['catalogo_beta_logo_mobile_collapsed_size'] ?? 30); ?>" min="14" max="100" step="2" onchange="updateCBPreview()" style="width:100%;">
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- ══════════════════════════════════════════════════
                         BLOQUE 3: 🌐 AJUSTES GLOBALES (Iluminación & Glow)
                    ══════════════════════════════════════════════════ -->
                    <div class="cb-device-card cb-device-card--global">
                        <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:14px; flex-wrap:wrap; gap:8px;">
                            <h4 style="margin:0; font-size:14px; font-weight:700; color:#f9fafb; display:flex; align-items:center; gap:8px;">
                                <span>🌐</span> Efectos de Iluminación y Glow en Logo
                            </h4>
                            <span class="cb-device-badge cb-device-badge--global">🌐 Ajustes Globales</span>
                        </div>
                        <p style="color:#9ca3af; font-size:11px; margin-bottom:12px;">Aplica halos de luz alrededor del logo. Para un diseño Flowbite limpio y minimalista, mantené estos toggles desactivados.</p>
                        
                        <div style="display:flex; flex-wrap:wrap; gap:20px; margin-bottom:14px;">
                            <div class="cb-toggle-row">
                                <label class="cb-toggle">
                                    <input type="checkbox" name="prontera_spa_options[catalogo_beta_logo_glow_enabled]" value="1" <?php checked(!empty($d['catalogo_beta_logo_glow_enabled'])); ?>>
                                    <span class="cb-toggle-slider"></span>
                                </label>
                                <span class="cb-toggle-label">Activar Resplandor (Glow) General en Logo</span>
                            </div>
                            <div class="cb-toggle-row">
                                <label class="cb-toggle">
                                    <input type="checkbox" name="prontera_spa_options[catalogo_beta_logo_glow_hover]" value="1" <?php checked(!empty($d['catalogo_beta_logo_glow_hover'])); ?>>
                                    <span class="cb-toggle-slider"></span>
                                </label>
                                <span class="cb-toggle-label">Iluminar Glow al pasar cursor (:hover)</span>
                            </div>
                            <div class="cb-toggle-row">
                                <label class="cb-toggle">
                                    <input type="checkbox" name="prontera_spa_options[catalogo_beta_logo_glow_active]" value="1" <?php checked(!empty($d['catalogo_beta_logo_glow_active'])); ?>>
                                    <span class="cb-toggle-slider"></span>
                                </label>
                                <span class="cb-toggle-label">Iluminar Glow en Portada / Inicio (.active)</span>
                            </div>
                        </div>

                        <div class="cb-admin-grid">
                            <div class="cb-admin-field">
                                <label>Color del Resplandor (Glow)</label>
                                <div class="cb-color-row">
                                    <input type="color" value="<?php echo esc_attr($d['catalogo_beta_logo_glow_color'] ?? '#c9a84c'); ?>" oninput="this.nextElementSibling.value=this.value; updateCBPreview();">
                                    <input type="text" name="prontera_spa_options[catalogo_beta_logo_glow_color]" value="<?php echo esc_attr($d['catalogo_beta_logo_glow_color'] ?? '#c9a84c'); ?>" maxlength="7" oninput="this.previousElementSibling.value=this.value; updateCBPreview();" style="width:90px;">
                                </div>
                            </div>
                            <div class="cb-admin-field" style="grid-column: 1 / -1;">
                                <?php
                                echo Prontera_Admin_UI::render_visual_select([
                                    'name'     => 'prontera_spa_options[catalogo_beta_logo_glow_intensity]',
                                    'value'    => $d['catalogo_beta_logo_glow_intensity'] ?? 'medium',
                                    'cols'     => 3,
                                    'label'    => 'Intensidad del realce del logo',
                                    'onchange' => 'updateCBPreview()',
                                    'options'  => [
                                        'subtle'  => ['title' => 'Sutil', 'preview' => '<span style="font-size:11px;font-weight:500;color:var(--pn-text);opacity:0.85;">BRAND</span>'],
                                        'medium'  => ['title' => 'Media', 'preview' => '<span style="font-size:11px;font-weight:500;color:var(--pn-text);text-shadow:0 0 8px rgba(212,175,90,0.45);">BRAND</span>'],
                                        'intense' => ['title' => 'Alta', 'preview' => '<span style="font-size:11px;font-weight:500;color:var(--pn-accent);text-shadow:0 0 14px rgba(212,175,90,0.65);">BRAND</span>'],
                                    ],
                                ]);
                                ?>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- ═══════════════════════════════════════════════════════════
                     SECCIÓN 8: Editor de Categorías del Header
                ═══════════════════════════════════════════════════════════ -->
                <div id="sec-header-categories" class="cb-admin-section<?php echo (!$is_sec_visible('header', 'categories')) ? ' hidden-by-filter' : ''; ?>" data-category="header" data-subtab="categories">
                    <h3>
                        <span>Categorías, páginas y orden del menú</span>
                        <?php echo Prontera_Admin_UI::scope_badge('both'); ?>
                    </h3>
                    <p style="color:var(--pn-text-2); font-size:12.5px; margin-bottom:16px;">
                        Centro único de navegación para Desktop y Móvil. Arrastrá filas o usá los controles para definir el orden exacto, elegí visibilidad independiente por dispositivo y activá páginas, módulos de Videacao o galerías de Pixelizado/Fotazao.
                    </p>

                    <!-- Vista Previa Dual en Vivo (Desktop + Móvil) -->
                    <div class="pn-nav-preview-grid" id="pn-dual-nav-preview">
                        <div class="pn-nav-preview-box">
                            <div class="pn-nav-preview-head">
                                <span style="display:inline-flex;align-items:center;gap:6px;font-weight:500;color:var(--pn-text);"><?php echo Prontera_Admin_UI::icon('monitor', 13); ?> Vista previa Desktop</span>
                                <span id="pn-nav-count-dt" style="font-family:var(--pn-mono);font-size:11px;color:var(--pn-text-3);">0 ítems</span>
                            </div>
                            <div class="pn-nav-preview-bar" id="pn-nav-preview-dt"></div>
                        </div>
                        <div class="pn-nav-preview-box">
                            <div class="pn-nav-preview-head">
                                <span style="display:inline-flex;align-items:center;gap:6px;font-weight:500;color:var(--pn-text);"><?php echo Prontera_Admin_UI::icon('smartphone', 13); ?> Vista previa Móvil</span>
                                <span id="pn-nav-count-mb" style="font-family:var(--pn-mono);font-size:11px;color:var(--pn-text-3);">0 ítems</span>
                            </div>
                            <div class="pn-nav-preview-bar" id="pn-nav-preview-mb"></div>
                        </div>
                    </div>
                    <div id="cb-cat-pills-live-preview" style="display:none;"></div>

                    <?php
                    $all_wc_terms = [];
                    if (taxonomy_exists('product_cat')) {
                        $wc_terms_res = get_terms([
                            'taxonomy'   => 'product_cat',
                            'hide_empty' => false,
                            'exclude'    => [get_option('default_product_cat')],
                        ]);
                        if (!is_wp_error($wc_terms_res) && !empty($wc_terms_res)) {
                            $all_wc_terms = $wc_terms_res;
                        }
                    }
                    $wp_all_pages = get_pages(['post_status' => 'publish', 'sort_column' => 'post_title']);
                    $cat_cfg = $d['catalogo_beta_category_config'] ?? [];

                    // 1. Logo (Siempre existe como elemento ordenable en la SPA)
                    $logo_cfg_val = $cat_cfg['logo'] ?? [];
                    $logo_order_val = isset($logo_cfg_val['order']) ? intval($logo_cfg_val['order']) : intval($cat_cfg['index']['order'] ?? 0);
                    $logo_label_val = !empty($logo_cfg_val['label']) ? $logo_cfg_val['label'] : (!empty($cat_cfg['index']['label']) ? $cat_cfg['index']['label'] : 'Inicio');

                    $master_items = [];

                    // Logo Principal
                    $master_items['logo'] = [
                        'slug'        => 'logo',
                        'name'        => 'Logo (Portada Principal)',
                        'group'       => 'logo',
                        'group_label' => 'Logo Principal',
                        'badge'       => 'LOGO',
                        'badge_color' => '#00d4aa',
                        'url'         => home_url('/'),
                        'is_active'   => true, // Logo is always active
                        'order'       => $logo_order_val,
                        'label'       => $logo_label_val,
                        'placeholder' => 'Inicio',
                        'is_deletable'=> false,
                    ];

                    // Grupo 1: Galerías de Fotos
                    // 1.1 prontera_fotos virtual
                    $pf_cfg = $cat_cfg['prontera_fotos'] ?? [];
                    $pf_active = !empty($pf_cfg['enabled']);
                    $master_items['prontera_fotos'] = [
                        'slug'        => 'prontera_fotos',
                        'name'        => '📸 Galería de Fotos (Módulo Principal)',
                        'group'       => 'photos',
                        'group_label' => '📸 1. Galerías de Fotos',
                        'badge'       => 'Galería Fotos',
                        'badge_color' => '#a855f7',
                        'url'         => home_url('/prontera_fotos'),
                        'is_active'   => $pf_active,
                        'order'       => intval($pf_cfg['order'] ?? 91),
                        'label'       => $pf_cfg['label'] ?? '📸 Galería Fotos',
                        'placeholder' => '📸 Galería Fotos',
                        'is_deletable'=> true,
                    ];

                    // 1.2 Páginas WP con shortcode [prontera_fotos
                    $used_wp_page_ids = [];
                    if (!empty($wp_all_pages) && !is_wp_error($wp_all_pages)) {
                        foreach ($wp_all_pages as $wpage) {
                            $p_content = $wpage->post_content ?? '';
                            if (preg_match('/\[prontera_fotos\s+id=["\']?([a-zA-Z0-9_-]+)["\']?\]/', $p_content, $m)) {
                                $pslug_id = 'page_' . $wpage->ID;
                                $pslug_name = $wpage->post_name;
                                $pslug = isset($cat_cfg[$pslug_name]) && !isset($cat_cfg[$pslug_id]) ? $pslug_name : $pslug_id;
                                $p_cfg = $cat_cfg[$pslug_id] ?? ($cat_cfg[$pslug_name] ?? []);
                                $master_items[$pslug] = [
                                    'slug'        => $pslug,
                                    'name'        => '📸 ' . $wpage->post_title . ' (ID: ' . $wpage->ID . ')',
                                    'group'       => 'photos',
                                    'group_label' => '📸 1. Galerías de Fotos',
                                    'badge'       => 'Subgalería Foto',
                                    'badge_color' => '#a855f7',
                                    'url'         => home_url('/prontera_fotos?id=' . $m[1]),
                                    'is_active'   => !empty($p_cfg['enabled']),
                                    'order'       => intval($p_cfg['order'] ?? 100),
                                    'label'       => $p_cfg['label'] ?? $wpage->post_title,
                                    'placeholder' => $wpage->post_title,
                                    'is_deletable'=> true,
                                ];
                                $used_wp_page_ids[] = $wpage->ID;
                            }
                        }
                    }

                    // 1.3 Instancias virtuales de Pixelizado / Fotazao
                    $p_insts_admin = $d['pixelizado_instances'] ?? [];
                    if (is_array($p_insts_admin)) {
                        foreach ($p_insts_admin as $p_id => $p_data) {
                            if (empty($p_id) || $p_id === 'default') continue;
                            $pslug_pref = 'foto_' . $p_id;
                            if (isset($master_items[$p_id]) || isset($master_items[$pslug_pref])) continue;
                            $p_cfg_key = isset($cat_cfg[$p_id]) && !isset($cat_cfg[$pslug_pref]) ? $p_id : $pslug_pref;
                            $p_cfg = $cat_cfg[$p_cfg_key] ?? [];
                            $p_title = !empty($p_data['title']) ? $p_data['title'] : ucfirst($p_id);
                            $master_items[$p_cfg_key] = [
                                'slug'        => $p_cfg_key,
                                'name'        => $p_title . ' (Fotazao: ' . $p_id . ')',
                                'group'       => 'photos',
                                'group_label' => '1. Fotazao / Galerías de fotos',
                                'badge'       => 'Fotazao',
                                'badge_color' => '#a1a1aa',
                                'url'         => home_url('/prontera_fotos?id=' . $p_id),
                                'is_active'   => !empty($p_cfg['enabled']),
                                'order'       => isset($p_cfg['order']) ? intval($p_cfg['order']) : 55,
                                'label'       => !empty($p_cfg['label']) ? $p_cfg['label'] : $p_title,
                                'visibility'  => in_array($p_cfg['visibility'] ?? 'both', ['both', 'desktop', 'mobile'], true) ? ($p_cfg['visibility'] ?? 'both') : 'both',
                                'placeholder' => $p_title,
                                'is_deletable'=> true,
                            ];
                        }
                    }

                    // Grupo 2: Videacao (Reels & Videos)
                    // 2.1 prontera_galeria virtual
                    $vg_cfg = $cat_cfg['prontera_galeria'] ?? [];
                    $vg_active = !empty($vg_cfg['enabled']);
                    $master_items['prontera_galeria'] = [
                        'slug'        => 'prontera_galeria',
                        'name'        => '🎥 Videacao / Reels (Módulo Principal)',
                        'group'       => 'videos',
                        'group_label' => '🎥 2. Videacao (Reels & Videos)',
                        'badge'       => 'Videacao',
                        'badge_color' => '#ec4899',
                        'url'         => home_url('/prontera_galeria'),
                        'is_active'   => $vg_active,
                        'order'       => intval($vg_cfg['order'] ?? 90),
                        'label'       => $vg_cfg['label'] ?? '🎥 Galería Videos',
                        'placeholder' => '🎥 Galería Videos',
                        'is_deletable'=> true,
                    ];

                    // 2.2 Páginas WP con shortcode [prontera_galeria o [prontera_videacao
                    $used_wp_page_slugs = [];
                    if (!empty($wp_all_pages) && !is_wp_error($wp_all_pages)) {
                        foreach ($wp_all_pages as $wpage) {
                            if (in_array($wpage->ID, $used_wp_page_ids, true)) continue;
                            $p_content = $wpage->post_content ?? '';
                            if (preg_match('/\[(?:prontera_galeria|prontera_videacao|videacao)\s*(?:id=["\']?([a-zA-Z0-9_-]+)["\']?)?\]/', $p_content, $m)) {
                                $pslug_id = 'page_' . $wpage->ID;
                                $pslug_name = $wpage->post_name;
                                $pslug = isset($cat_cfg[$pslug_name]) && !isset($cat_cfg[$pslug_id]) ? $pslug_name : $pslug_id;
                                $p_cfg = $cat_cfg[$pslug_id] ?? ($cat_cfg[$pslug_name] ?? []);
                                $sub_url = !empty($m[1]) ? home_url('/prontera_galeria?id=' . $m[1]) : get_permalink($wpage->ID);
                                $master_items[$pslug] = [
                                    'slug'        => $pslug,
                                    'name'        => '🎥 ' . $wpage->post_title . ' (ID: ' . $wpage->ID . ')',
                                    'group'       => 'videos',
                                    'group_label' => '🎥 2. Videacao (Reels & Videos)',
                                    'badge'       => 'Videacao WP',
                                    'badge_color' => '#ec4899',
                                    'url'         => $sub_url,
                                    'is_active'   => !empty($p_cfg['enabled']),
                                    'order'       => intval($p_cfg['order'] ?? 100),
                                    'label'       => $p_cfg['label'] ?? $wpage->post_title,
                                    'placeholder' => $wpage->post_title,
                                    'is_deletable'=> true,
                                ];
                                $used_wp_page_ids[] = $wpage->ID;
                                $used_wp_page_slugs[$pslug_name] = true;
                            }
                        }
                    }

                    // 2.3 Instancias virtuales de Videacao (e.g. films, tvshows, commercials, others)
                    $all_wp_page_slugs = [];
                    if (!empty($wp_all_pages) && !is_wp_error($wp_all_pages)) {
                        foreach ($wp_all_pages as $wp_slug_check) {
                            if (!empty($wp_slug_check->post_name)) {
                                $all_wp_page_slugs[$wp_slug_check->post_name] = true;
                            }
                        }
                    }
                    $v_insts_admin = $d['videacao_instances'] ?? [];
                    if (is_array($v_insts_admin)) {
                        foreach ($v_insts_admin as $v_id => $v_data) {
                            if (empty($v_id) || $v_id === 'default' || isset($master_items[$v_id]) || isset($used_wp_page_slugs[$v_id]) || isset($all_wp_page_slugs[$v_id])) continue;
                            $v_cfg = $cat_cfg[$v_id] ?? [];
                            $v_title = !empty($v_data['title']) ? $v_data['title'] : ucfirst($v_id);
                            $master_items[$v_id] = [
                                'slug'        => $v_id,
                                'name'        => '🎥 ' . $v_title . ' (Instancia: ' . $v_id . ')',
                                'group'       => 'videos',
                                'group_label' => '🎥 2. Videacao (Reels & Videos)',
                                'badge'       => 'Videacao',
                                'badge_color' => '#ec4899',
                                'url'         => home_url('/' . $v_id),
                                'is_active'   => !empty($v_cfg['enabled']),
                                'order'       => isset($v_cfg['order']) ? intval($v_cfg['order']) : 50,
                                'label'       => !empty($v_cfg['label']) ? $v_cfg['label'] : $v_title,
                                'placeholder' => $v_title,
                                'is_deletable'=> true,
                            ];
                        }
                    }

                    // Grupo 3: Páginas de WordPress
                    // 3.1 prontera_nosotros virtual
                    $pn_cfg = $cat_cfg['prontera_nosotros'] ?? [];
                    $pn_active = !empty($pn_cfg['enabled']);
                    $master_items['prontera_nosotros'] = [
                        'slug'        => 'prontera_nosotros',
                        'name'        => 'Módulo Nosotros (Virtual)',
                        'group'       => 'wppages',
                        'group_label' => '📄 3. Páginas de WordPress',
                        'badge'       => 'Módulo Virtual',
                        'badge_color' => '#3b82f6',
                        'url'         => home_url('/prontera_nosotros'),
                        'is_active'   => $pn_active,
                        'order'       => intval($pn_cfg['order'] ?? 92),
                        'label'       => $pn_cfg['label'] ?? 'Nosotros',
                        'placeholder' => 'Nosotros',
                        'is_deletable'=> true,
                    ];

                    // 3.2 Resto de páginas WP publicadas
                    if (!empty($wp_all_pages) && !is_wp_error($wp_all_pages)) {
                        foreach ($wp_all_pages as $wpage) {
                            if (in_array($wpage->ID, $used_wp_page_ids, true)) continue;
                            $pslug_id = 'page_' . $wpage->ID;
                            $pslug_name = $wpage->post_name;
                            $pslug = isset($cat_cfg[$pslug_name]) && !isset($cat_cfg[$pslug_id]) ? $pslug_name : $pslug_id;
                            $p_cfg = $cat_cfg[$pslug_id] ?? ($cat_cfg[$pslug_name] ?? []);
                            $master_items[$pslug] = [
                                'slug'        => $pslug,
                                'name'        => '📄 ' . $wpage->post_title,
                                'group'       => 'wppages',
                                'group_label' => '📄 3. Páginas de WordPress',
                                'badge'       => 'Página WP',
                                'badge_color' => '#3b82f6',
                                'url'         => get_permalink($wpage->ID),
                                'is_active'   => !empty($p_cfg['enabled']),
                                'order'       => intval($p_cfg['order'] ?? 100),
                                'label'       => $p_cfg['label'] ?? $wpage->post_title,
                                'placeholder' => $wpage->post_title,
                                'is_deletable'=> true,
                            ];
                        }
                    }

                    // Grupo 4: Categorías de Tienda & Filtros Globales (WooCommerce)
                    // 4.1 index (Pestaña Opcional Índice/Inicio)
                    $idx_cfg = $cat_cfg['index'] ?? [];
                    $idx_active = !empty($idx_cfg['enabled']);
                    $master_items['index'] = [
                        'slug'        => 'index',
                        'name'        => '📑 Pestaña "Inicio / Índice" (Píldora en Menú)',
                        'group'       => 'store',
                        'group_label' => '4. Categorías de Tienda y Filtros',
                        'badge'       => 'Pestaña Header',
                        'badge_color' => '#c9a84c',
                        'url'         => home_url('/'),
                        'is_active'   => $idx_active,
                        'order'       => intval($idx_cfg['order'] ?? 0),
                        'label'       => $idx_cfg['label'] ?? 'Índice',
                        'placeholder' => 'Índice',
                        'is_deletable'=> true,
                    ];

                    // 4.2 all (Filtro Todos)
                    $all_cfg = $cat_cfg['all'] ?? [];
                    $all_active = !isset($all_cfg['enabled']) || !empty($all_cfg['enabled']);
                    $master_items['all'] = [
                        'slug'        => 'all',
                        'name'        => '🌟 Todos (Catálogo Global)',
                        'group'       => 'store',
                        'group_label' => '4. Categorías de Tienda y Filtros',
                        'badge'       => 'Filtro Catálogo',
                        'badge_color' => '#c9a84c',
                        'url'         => '#',
                        'is_active'   => $all_active,
                        'order'       => intval($all_cfg['order'] ?? 10),
                        'label'       => $all_cfg['label'] ?? 'Todos',
                        'placeholder' => 'Todos',
                        'is_deletable'=> true,
                    ];

                    // 4.3 cart (Botón del Carrito en el Header)
                    $cart_cfg_val = $cat_cfg['cart'] ?? [];
                    $cart_is_active = !empty($cart_cfg_val) ? !empty($cart_cfg_val['enabled']) : (!isset($d['catalogo_beta_cart_button_enabled']) || !empty($d['catalogo_beta_cart_button_enabled']));
                    $cart_order_val = isset($cart_cfg_val['order']) ? intval($cart_cfg_val['order']) : 999;
                    $cart_label_val = !empty($cart_cfg_val['label']) ? $cart_cfg_val['label'] : ($d['catalogo_beta_cart_button_label'] ?? 'Carrito');

                    $master_items['cart'] = [
                        'slug'        => 'cart',
                        'name'        => 'Botón del Carrito / Acción Header',
                        'group'       => 'store',
                        'group_label' => '4. Categorías de Tienda y Filtros',
                        'badge'       => 'CARRITO',
                        'badge_color' => '#3b82f6',
                        'url'         => home_url('/carrito/'),
                        'is_active'   => $cart_is_active,
                        'order'       => $cart_order_val,
                        'label'       => $cart_label_val,
                        'placeholder' => 'Carrito',
                        'is_deletable'=> true,
                    ];

                    // 4.4 Categorías WooCommerce
                    if (!empty($all_wc_terms) && !is_wp_error($all_wc_terms)) {
                        $wc_idx = 1;
                        foreach ($all_wc_terms as $term) {
                            $slug = $term->slug;
                            $t_cfg = $cat_cfg[$slug] ?? [];
                            $t_active = !isset($t_cfg['enabled']) || !empty($t_cfg['enabled']);
                            $master_items[$slug] = [
                                'slug'        => $slug,
                                'name'        => '👗 ' . $term->name . ' (' . $term->count . ' prod.)',
                                'group'       => 'store',
                                'group_label' => '4. Categorías de Tienda y Filtros',
                                'badge'       => 'Categoría Tienda',
                                'badge_color' => '#10b981',
                                'url'         => get_term_link($term),
                                'is_active'   => $t_active,
                                'order'       => isset($t_cfg['order']) ? intval($t_cfg['order']) : ($wc_idx * 10),
                                'label'       => $t_cfg['label'] ?? $term->name,
                                'placeholder' => $term->name,
                                'is_deletable'=> true,
                            ];
                            $wc_idx++;
                        }
                    }

                    // Normalizar visibilidad por defecto en todos los master_items
                    foreach ($master_items as $mk => &$m_it) {
                        if (empty($m_it['visibility'])) {
                            $mv = $cat_cfg[$mk]['visibility'] ?? 'both';
                            $m_it['visibility'] = in_array($mv, ['both', 'desktop', 'mobile'], true) ? $mv : 'both';
                        }
                    }
                    unset($m_it);

                    // Separar activos e inactivos
                    $active_items = [];
                    $inactive_items_by_group = [
                        'photos'  => [],
                        'videos'  => [],
                        'wppages' => [],
                        'store'   => [],
                    ];

                    foreach ($master_items as $k => $item) {
                        if (!empty($item['is_active'])) {
                            $active_items[] = $item;
                        } else {
                            $inactive_items_by_group[$item['group']][] = $item;
                        }
                    }

                    // Ordenar activos por su 'order'
                    usort($active_items, function($a, $b) {
                        return $a['order'] <=> $b['order'];
                    });
                    $cur_initial_tab = $d['catalogo_beta_initial_tab'] ?? '';
                    ?>

                    <div style="margin-bottom:16px; padding:12px 14px; background:var(--pn-bg-page); border:1px solid var(--pn-border); border-radius:10px; display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:10px;">
                        <div>
                            <label for="cb-initial-tab-select" style="display:block; font-size:12.5px; font-weight:500; color:var(--pn-text);">Vista inicial al entrar a la raíz (/)</label>
                            <span style="font-size:11.5px; color:var(--pn-text-3);">Elegí qué botón del menú abre directo al visitar el sitio. En Auto usa la Portada o la página de inicio de WordPress.</span>
                        </div>
                        <select id="cb-initial-tab-select" name="prontera_spa_options[catalogo_beta_initial_tab]" onchange="pronteraRenderDualNavPreview()" style="min-width:220px;">
                            <option value="" <?php selected($cur_initial_tab, ''); ?>>Auto (Portada / WordPress)</option>
                            <?php foreach ($master_items as $ai): if (in_array($ai['slug'], ['cart', 'logo', 'index'], true)) continue; ?>
                            <option value="<?php echo esc_attr($ai['slug']); ?>" <?php selected($cur_initial_tab, $ai['slug']); ?>><?php echo esc_html($ai['label'] ?: $ai['name']); ?> (<?php echo esc_html($ai['slug']); ?>)<?php echo empty($ai['is_active']) ? ' — inactivo' : ''; ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <!-- Contenedor oculto de persistencia para ítems deshabilitados -->
                    <div id="cb-disabled-items-inputs" style="display:none;">
                        <?php foreach ($inactive_items_by_group as $grp => $grp_items): ?>
                            <?php foreach ($grp_items as $inact_item): ?>
                                <input type="hidden"
                                       name="prontera_spa_options[catalogo_beta_category_config][<?php echo esc_attr($inact_item['slug']); ?>][enabled]"
                                       value="0"
                                       data-slug="<?php echo esc_attr($inact_item['slug']); ?>">
                            <?php endforeach; ?>
                        <?php endforeach; ?>
                    </div>

                    <style>
                    .cb-active-table { width: 100%; border-collapse: collapse; font-size: 12.5px; margin-bottom: 8px; }
                    .cb-active-table th { text-align: left; padding: 9px 10px; background: var(--pn-bg-sidebar); color: var(--pn-text-3); font-size: 11.5px; font-weight: 500; border-bottom: 1px solid var(--pn-border); }
                    .cb-active-table td { padding: 9px 10px; border-bottom: 1px solid var(--pn-border); vertical-align: middle; }
                    .cb-draggable-row { background: var(--pn-bg-page); transition: background-color 140ms ease; user-select: none; }
                    .cb-draggable-row:hover { background: var(--pn-bg-raised); }
                    .cb-draggable-row.cb-row-dragging { opacity: 0.45; outline: 1px dashed var(--pn-accent); }
                    .cb-draggable-row.cb-row-drag-over { border-top: 2px solid var(--pn-accent); }
                    .cb-drag-handle { cursor: grab; display: inline-flex; align-items: center; justify-content: center; width: 24px; height: 24px; border-radius: 5px; background: var(--pn-bg-raised); color: var(--pn-text-2); font-size: 13px; }
                    .cb-drag-handle:hover { color: var(--pn-text); }
                    .cb-drag-handle:active { cursor: grabbing; }
                    .cb-move-btn { background: var(--pn-bg-raised); border: 1px solid var(--pn-border); color: var(--pn-text-2); border-radius: 4px; padding: 2px 5px; font-size: 10px; cursor: pointer; }
                    .cb-move-btn:hover { background: var(--pn-primary-bg); color: var(--pn-primary-ink); border-color: var(--pn-primary-bg); }
                    .cb-pos-badge { background: var(--pn-bg-sidebar); border: 1px solid var(--pn-border); color: var(--pn-text-2); padding: 2px 6px; border-radius: 4px; font-size: 11px; font-family: var(--pn-mono); font-variant-numeric: tabular-nums; display: inline-block; min-width: 24px; text-align: center; }
                    .cb-slug-badge { font-size: 10.5px; background: var(--pn-bg-sidebar); border: 1px solid var(--pn-border); color: var(--pn-text-3); padding: 1px 6px; border-radius: 4px; font-family: var(--pn-mono); margin-left: 6px; }
                    .cb-btn-trash { background: var(--pn-err-soft); border: 1px solid rgba(248, 113, 113, 0.25); color: var(--pn-err); border-radius: 6px; padding: 5px 10px; font-size: 11.5px; font-weight: 500; cursor: pointer; display: inline-flex; align-items: center; gap: 4px; }
                    .cb-btn-trash:hover { background: rgba(248, 113, 113, 0.2); border-color: rgba(248, 113, 113, 0.45); }
                    .cb-avail-card { background: var(--pn-bg-page); border: 1px solid var(--pn-border); border-radius: 8px; padding: 10px 12px; display: flex; justify-content: space-between; align-items: center; gap: 10px; transition: background-color 140ms ease, border-color 140ms ease; }
                    .cb-avail-card:hover { background: var(--pn-bg-raised); border-color: var(--pn-border-strong); }
                    .cb-btn-add { background: var(--pn-primary-bg); color: var(--pn-primary-ink); border: 1px solid var(--pn-primary-bg); border-radius: 6px; padding: 5px 10px; font-weight: 500; font-size: 11.5px; cursor: pointer; white-space: nowrap; display: inline-flex; align-items: center; gap: 4px; }
                    .cb-btn-add:hover { background: #dcdcdc; }
                    </style>

                    <!-- ─── 1. TABLA DE ELEMENTOS ACTIVOS DEL HEADER (DRAG & DROP) ─── -->
                    <div style="background: var(--pn-bg-page); border: 1px solid var(--pn-border); border-radius: 10px; padding: 16px; margin-bottom: 20px;">
                        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px;">
                            <div style="font-weight: 500; color: var(--pn-text); font-size: 13.5px; display: flex; align-items: center; gap: 8px;">
                                <?php echo Prontera_Admin_UI::icon('menu', 15); ?> Elementos activos en el menú
                            </div>
                            <div style="font-size: 12px; color: var(--pn-text-3); font-family: var(--pn-mono); font-variant-numeric: tabular-nums;">
                                Activos: <strong id="cb-active-count" style="color: var(--pn-text);"><?php echo count($active_items); ?></strong>
                            </div>
                        </div>

                        <div style="overflow-x: auto;">
                            <table class="cb-active-table" id="cb-active-nav-items-table">
                                <thead>
                                    <tr>
                                        <th style="width: 112px; text-align: center;">Orden</th>
                                        <th style="width: 120px;">Tipo</th>
                                        <th>Página / Módulo</th>
                                        <th style="min-width: 160px;">Etiqueta en header</th>
                                        <th style="width: 168px;">Visibilidad</th>
                                        <th style="width: 90px; text-align: right;">Acción</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php 
                                    $pos_counter = 1;
                                    foreach ($active_items as $item): 
                                        $is_logo = ($item['slug'] === 'logo');
                                        $item_vis = $item['visibility'] ?? 'both';
                                    ?>
                                    <tr class="cb-draggable-row"
                                        data-slug="<?php echo esc_attr($item['slug']); ?>"
                                        data-group="<?php echo esc_attr($item['group']); ?>"
                                        data-orig-name="<?php echo esc_attr($item['name']); ?>"
                                        data-badge="<?php echo esc_attr($item['badge']); ?>"
                                        data-badge-color="<?php echo esc_attr($item['badge_color']); ?>"
                                        data-url="<?php echo esc_attr($item['url']); ?>"
                                        style="<?php echo $is_logo ? 'border-left: 2px solid var(--pn-accent);' : ''; ?>">
                                        
                                        <!-- Drag Handle & Order -->
                                        <td class="cb-drag-handle-cell" style="text-align: center;">
                                            <div style="display: flex; align-items: center; justify-content: center; gap: 4px;">
                                                <span class="cb-drag-handle" title="Arrastrar para reordenar">☰</span>
                                                <button type="button" class="cb-move-btn" onclick="moveRowDirect(this, -1)" title="Subir">▲</button>
                                                <button type="button" class="cb-move-btn" onclick="moveRowDirect(this, 1)" title="Bajar">▼</button>
                                                <span class="cb-pos-badge">#<?php echo $pos_counter; ?></span>
                                            </div>
                                            <input type="hidden"
                                                   class="cb-item-order-input"
                                                   name="prontera_spa_options[catalogo_beta_category_config][<?php echo esc_attr($item['slug']); ?>][order]"
                                                   value="<?php echo intval($item['order']); ?>">
                                            <input type="hidden"
                                                   class="cb-item-enabled-input"
                                                   name="prontera_spa_options[catalogo_beta_category_config][<?php echo esc_attr($item['slug']); ?>][enabled]"
                                                   value="1">
                                        </td>

                                        <!-- Badge de Tipo -->
                                        <td>
                                            <span class="pn-pill"><?php echo esc_html($item['badge']); ?></span>
                                        </td>

                                        <!-- Nombre Original & Slug -->
                                        <td>
                                            <span style="color: var(--pn-text); font-weight: 500;"><?php echo esc_html($item['name']); ?></span>
                                            <span class="cb-slug-badge"><?php echo esc_html($item['slug']); ?></span>
                                            <?php if (!empty($item['url']) && $item['url'] !== '#'): ?>
                                                <a href="<?php echo esc_url($item['url']); ?>" target="_blank" style="color: var(--pn-text-3); text-decoration: none; font-size: 11px; margin-left: 4px;" title="Abrir enlace">↗</a>
                                            <?php endif; ?>
                                        </td>

                                        <!-- Custom Label -->
                                        <td>
                                            <input type="text"
                                                   class="cb-item-label-input"
                                                   name="prontera_spa_options[catalogo_beta_category_config][<?php echo esc_attr($item['slug']); ?>][label]"
                                                   value="<?php echo esc_attr($item['label']); ?>"
                                                   placeholder="<?php echo esc_attr($item['placeholder']); ?>"
                                                   style="width: 100%;"
                                                   oninput="pronteraRenderDualNavPreview(); if(typeof updateCBPreview==='function') updateCBPreview();">
                                        </td>

                                        <!-- Visibilidad Desktop / Móvil / Ambos -->
                                        <td>
                                            <input type="hidden"
                                                   class="cb-item-vis-input"
                                                   name="prontera_spa_options[catalogo_beta_category_config][<?php echo esc_attr($item['slug']); ?>][visibility]"
                                                   value="<?php echo esc_attr($item_vis); ?>">
                                            <div class="pn-vis-seg" role="group" aria-label="Visibilidad por dispositivo">
                                                <button type="button" class="pn-vis-btn<?php echo $item_vis === 'both' ? ' is-active' : ''; ?>" data-vis="both" onclick="pronteraSetRowVis(this, 'both')" title="Visible en Desktop y Móvil">Ambos</button>
                                                <button type="button" class="pn-vis-btn<?php echo $item_vis === 'desktop' ? ' is-active' : ''; ?>" data-vis="desktop" onclick="pronteraSetRowVis(this, 'desktop')" title="Solo Desktop">DT</button>
                                                <button type="button" class="pn-vis-btn<?php echo $item_vis === 'mobile' ? ' is-active' : ''; ?>" data-vis="mobile" onclick="pronteraSetRowVis(this, 'mobile')" title="Solo Móvil">MB</button>
                                            </div>
                                        </td>

                                        <!-- Acciones -->
                                        <td style="text-align: right;">
                                            <?php if ($is_logo): ?>
                                                <span class="pn-pill">Fijo</span>
                                            <?php else: ?>
                                                <button type="button"
                                                        class="cb-btn-trash"
                                                        onclick="disableNavItem('<?php echo esc_js($item['slug']); ?>')"
                                                        title="Ocultar del menú">
                                                    Quitar
                                                </button>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                    <?php 
                                        $pos_counter++;
                                    endforeach; 
                                    ?>
                                </tbody>
                            </table>
                        </div>

                        <div id="cb-active-empty-state" style="<?php echo empty($active_items) ? 'display:block;' : 'display:none;'; ?> text-align:center; padding: 24px; color: #888;">
                            No hay elementos activos en el menú. ¡Añadí páginas o categorías desde el panel inferior!
                        </div>
                    </div>

                    <!-- ─── 2. LISTADO DE PÁGINAS DISPONIBLES PARA AÑADIR ─── -->
                    <div style="background: var(--pn-bg-1, #111317); border: 1px solid var(--pn-border, #262932); border-radius: 8px; padding: 18px;">
                        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 16px; flex-wrap: wrap; gap: 12px;">
                            <div>
                                <h4 style="margin: 0; color: var(--pn-text, #f4f5f7); font-size: 13px; font-weight: 500; display: flex; align-items: center; gap: 8px;">
                                    <?php echo Prontera_Admin_UI::icon('plus', 15); ?>
                                    <span>Páginas y módulos disponibles para añadir</span>
                                </h4>
                                <div style="font-size: 12px; color: var(--pn-text-3, #717684); margin-top: 2px;">
                                    Hacé clic en <strong style="color:var(--pn-text-2);">Añadir</strong> para incorporar cualquier galería Fotazao, Videacao, página o categoría al menú.
                                </div>
                            </div>
                            <input type="text"
                                   id="cb-avail-search"
                                   placeholder="Filtrar disponibles..."
                                   oninput="filterAvailableItems(this.value)"
                                   style="background: var(--pn-bg-0, #0b0c0e); border: 1px solid var(--pn-border-2, #323642); border-radius: 6px; color: var(--pn-text, #f4f5f7); padding: 6px 10px; font-size: 12px; min-width: 220px;">
                        </div>

                        <?php
                        $avail_groups = [
                            'photos'  => ['label' => '1. Galerías de fotos (Pixelizado / Fotazao)', 'icon' => 'image'],
                            'videos'  => ['label' => '2. Videacao (Reels y videos)', 'icon' => 'film'],
                            'wppages' => ['label' => '3. Páginas de WordPress', 'icon' => 'file-text'],
                            'store'   => ['label' => '4. Categorías de tienda y filtros', 'icon' => 'shopping-bag'],
                        ];
                        foreach ($avail_groups as $gkey => $gmeta):
                        ?>
                        <div class="cb-avail-group-wrap" style="margin-bottom: 18px;">
                            <div style="font-size: 12px; font-weight: 500; color: var(--pn-text-2, #a1a6b3); margin-bottom: 8px; display: flex; align-items: center; gap: 6px;">
                                <?php echo Prontera_Admin_UI::icon($gmeta['icon'], 14); ?>
                                <span><?php echo esc_html($gmeta['label']); ?></span>
                            </div>
                            <div class="cb-avail-grid" style="display: grid; grid-template-columns: repeat(auto-fill, minmax(260px, 1fr)); gap: 8px;">
                                <?php foreach ($master_items as $k => $item): ?>
                                    <?php if ($item['group'] === $gkey): ?>
                                    <div class="cb-avail-card"
                                         data-slug="<?php echo esc_attr($item['slug']); ?>"
                                         data-group="<?php echo esc_attr($gkey); ?>"
                                         data-search="<?php echo esc_attr(strtolower($item['name'] . ' ' . $item['slug'])); ?>"
                                         style="<?php echo $item['is_active'] ? 'display:none;' : 'display:flex;'; ?> align-items:center; justify-content:space-between; gap:10px; background:var(--pn-surface, #15171c); border:1px solid var(--pn-border, #262932); border-radius:6px; padding:10px 12px;">
                                        <div style="min-width:0;">
                                            <div style="font-weight: 500; color: var(--pn-text, #f4f5f7); font-size: 13px; white-space:nowrap; overflow:hidden; text-overflow:ellipsis;"><?php echo esc_html($item['name']); ?></div>
                                            <div style="font-size: 11px; color: var(--pn-text-3, #717684); font-family: var(--pn-mono, monospace);"><?php echo esc_html($item['slug']); ?></div>
                                        </div>
                                        <button type="button"
                                                class="pn-btn"
                                                style="padding:4px 10px; font-size:12px; flex-shrink:0;"
                                                onclick="enableNavItem('<?php echo esc_js($item['slug']); ?>', '<?php echo esc_js($item['group']); ?>', '<?php echo esc_js($item['name']); ?>', '<?php echo esc_js($item['label']); ?>', '<?php echo esc_js($item['url']); ?>', '<?php echo esc_js($item['badge']); ?>', '<?php echo esc_js($item['badge_color']); ?>')">
                                            Añadir
                                        </button>
                                    </div>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>

                <script>
                // ─── DRAG & DROP Y GESTIÓN DE ELEMENTOS DEL HEADER ───
                var dragSrcRow = null;

                function escHtml(str) {
                    if (!str) return '';
                    return String(str).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#039;');
                }

                function initTableDragAndDrop() {
                    var tableBody = document.querySelector('#cb-active-nav-items-table tbody');
                    if (!tableBody) return;

                    var rows = tableBody.querySelectorAll('tr.cb-draggable-row');
                    rows.forEach(function(row) {
                        row.setAttribute('draggable', 'true');

                        row.ondragstart = function(e) {
                            dragSrcRow = this;
                            this.classList.add('cb-row-dragging');
                            e.dataTransfer.effectAllowed = 'move';
                            e.dataTransfer.setData('text/html', this.innerHTML);
                        };

                        row.ondragover = function(e) {
                            e.preventDefault();
                            e.dataTransfer.dropEffect = 'move';
                            var targetRow = this;
                            if (targetRow && targetRow !== dragSrcRow) {
                                var bounding = targetRow.getBoundingClientRect();
                                var offset = bounding.y + (bounding.height / 2);
                                if (e.clientY - offset > 0) {
                                    targetRow.parentNode.insertBefore(dragSrcRow, targetRow.nextSibling);
                                } else {
                                    targetRow.parentNode.insertBefore(dragSrcRow, targetRow);
                                }
                            }
                        };

                        row.ondragenter = function(e) {
                            if (this !== dragSrcRow) {
                                this.classList.add('cb-row-drag-over');
                            }
                        };

                        row.ondragleave = function(e) {
                            this.classList.remove('cb-row-drag-over');
                        };

                        row.ondragend = function() {
                            this.classList.remove('cb-row-dragging');
                            document.querySelectorAll('tr.cb-draggable-row').forEach(function(r) {
                                r.classList.remove('cb-row-drag-over', 'cb-row-dragging');
                            });
                            recalculateTableOrders();
                            if (typeof updateCBPreview === 'function') updateCBPreview();
                        };
                    });
                }

                function moveRowDirect(btn, direction) {
                    var row = btn.closest('tr.cb-draggable-row');
                    if (!row) return;
                    var parent = row.parentNode;
                    if (direction === -1 && row.previousElementSibling && row.previousElementSibling.classList.contains('cb-draggable-row')) {
                        parent.insertBefore(row, row.previousElementSibling);
                    } else if (direction === 1 && row.nextElementSibling && row.nextElementSibling.classList.contains('cb-draggable-row')) {
                        parent.insertBefore(row.nextElementSibling, row);
                    }
                    recalculateTableOrders();
                    if (typeof updateCBPreview === 'function') updateCBPreview();
                }

                function recalculateTableOrders() {
                    var rows = document.querySelectorAll('#cb-active-nav-items-table tbody tr.cb-draggable-row');
                    var countEl = document.getElementById('cb-active-count');
                    if (countEl) countEl.textContent = rows.length;

                    rows.forEach(function(row, idx) {
                        var orderInput = row.querySelector('.cb-item-order-input');
                        if (orderInput) {
                            var newOrd = (idx + 1) * 10;
                            orderInput.value = newOrd;
                        }
                        var posBadge = row.querySelector('.cb-pos-badge');
                        if (posBadge) {
                            posBadge.textContent = '#' + (idx + 1);
                        }
                    });

                    checkEmptyActiveState();
                }

                function checkEmptyActiveState() {
                    var rows = document.querySelectorAll('#cb-active-nav-items-table tbody tr.cb-draggable-row');
                    var emptyState = document.getElementById('cb-active-empty-state');
                    if (emptyState) {
                        emptyState.style.display = (rows.length === 0) ? 'block' : 'none';
                    }
                }

                function disableNavItem(slug) {
                    var row = document.querySelector('#cb-active-nav-items-table tr[data-slug="' + slug + '"]');
                    if (!row) return;

                    row.style.transition = 'all 0.25s ease';
                    row.style.opacity = '0';
                    row.style.transform = 'translateX(20px)';

                    setTimeout(function() {
                        row.remove();

                        // Agregar input hidden para enviar enabled = 0 al guardar
                        var disabledContainer = document.getElementById('cb-disabled-items-inputs');
                        if (disabledContainer) {
                            var existing = disabledContainer.querySelector('input[data-slug="' + slug + '"]');
                            if (!existing) {
                                var hid = document.createElement('input');
                                hid.type = 'hidden';
                                hid.name = 'prontera_spa_options[catalogo_beta_category_config][' + slug + '][enabled]';
                                hid.value = '0';
                                hid.setAttribute('data-slug', slug);
                                disabledContainer.appendChild(hid);
                            }
                        }

                        // Mostrar tarjeta en la lista de disponibles
                        var availCard = document.querySelector('.cb-avail-card[data-slug="' + slug + '"]');
                        if (availCard) {
                            availCard.style.display = 'flex';
                        }

                        recalculateTableOrders();
                        if (typeof updateCBPreview === 'function') updateCBPreview();
                    }, 250);
                }

                function enableNavItem(slug, group, name, customLabel, url, badge, badgeColor) {
                    // Ocultar de la lista de disponibles
                    var availCard = document.querySelector('.cb-avail-card[data-slug="' + slug + '"]');
                    if (availCard) {
                        availCard.style.display = 'none';
                    }

                    // Quitar de inputs deshabilitados si estaba presente
                    var disabledContainer = document.getElementById('cb-disabled-items-inputs');
                    if (disabledContainer) {
                        var existing = disabledContainer.querySelector('input[data-slug="' + slug + '"]');
                        if (existing) existing.remove();
                    }

                    var tableBody = document.querySelector('#cb-active-nav-items-table tbody');
                    var currentRows = tableBody.querySelectorAll('tr.cb-draggable-row');
                    var nextOrder = (currentRows.length + 1) * 10;
                    var newPos = currentRows.length + 1;

                    var isLogo = (slug === 'logo');
                    var badgeStyle = 'background: ' + badgeColor + '22; color: ' + badgeColor + '; border: 1px solid ' + badgeColor + '55;';
                    var viewLink = (url && url !== '#') ? '<a href="' + escHtml(url) + '" target="_blank" style="color: #00d4aa; text-decoration: none; font-size: 11px; margin-left: 6px;" title="Ver enlace">↗</a>' : '';

                    var tr = document.createElement('tr');
                    tr.className = 'cb-draggable-row';
                    tr.setAttribute('data-slug', slug);
                    tr.setAttribute('data-group', group);
                    tr.setAttribute('data-orig-name', name);
                    tr.setAttribute('data-badge', badge);
                    tr.setAttribute('data-badge-color', badgeColor);
                    tr.setAttribute('data-url', url);
                    tr.style.background = 'rgba(0, 212, 170, 0.15)';
                    tr.style.transition = 'background 1s ease';

                    tr.innerHTML = '<td class="cb-drag-handle-cell" style="text-align: center;">' +
                        '<div style="display: flex; align-items: center; justify-content: center; gap: 4px;">' +
                            '<span class="cb-drag-handle" title="Arrastrá para reordenar">☰</span>' +
                            '<button type="button" class="cb-move-btn" onclick="moveRowDirect(this, -1)" title="Subir">▲</button>' +
                            '<button type="button" class="cb-move-btn" onclick="moveRowDirect(this, 1)" title="Bajar">▼</button>' +
                            '<span class="cb-pos-badge">#' + newPos + '</span>' +
                        '</div>' +
                        '<input type="hidden" class="cb-item-order-input" name="prontera_spa_options[catalogo_beta_category_config][' + escHtml(slug) + '][order]" value="' + nextOrder + '">' +
                        '<input type="hidden" class="cb-item-enabled-input" name="prontera_spa_options[catalogo_beta_category_config][' + escHtml(slug) + '][enabled]" value="1">' +
                        '</td>' +
                        '<td>' +
                        '<span class="pn-pill">' + escHtml(badge) + '</span>' +
                        '</td>' +
                        '<td>' +
                        '<span style="color: var(--pn-text); font-weight: 500;">' + escHtml(name) + '</span>' +
                        '<span class="cb-slug-badge">' + escHtml(slug) + '</span>' +
                        viewLink +
                        '</td>' +
                        '<td>' +
                        '<input type="text" class="cb-item-label-input" name="prontera_spa_options[catalogo_beta_category_config][' + escHtml(slug) + '][label]" value="' + escHtml(customLabel) + '" placeholder="' + escHtml(name) + '" style="width: 100%;" oninput="pronteraRenderDualNavPreview(); if(typeof updateCBPreview===\'function\') updateCBPreview();">' +
                        '</td>' +
                        '<td>' +
                        '<input type="hidden" class="cb-item-vis-input" name="prontera_spa_options[catalogo_beta_category_config][' + escHtml(slug) + '][visibility]" value="both">' +
                        '<div class="pn-vis-seg" role="group">' +
                            '<button type="button" class="pn-vis-btn is-active" data-vis="both" onclick="pronteraSetRowVis(this, \'both\')">Ambos</button>' +
                            '<button type="button" class="pn-vis-btn" data-vis="desktop" onclick="pronteraSetRowVis(this, \'desktop\')">DT</button>' +
                            '<button type="button" class="pn-vis-btn" data-vis="mobile" onclick="pronteraSetRowVis(this, \'mobile\')">MB</button>' +
                        '</div>' +
                        '</td>' +
                        '<td style="text-align: right;">' +
                        '<button type="button" class="cb-btn-trash" onclick="disableNavItem(\'' + escHtml(slug) + '\')" title="Ocultar del menú">Quitar</button>' +
                        '</td>';

                    tableBody.appendChild(tr);

                    setTimeout(function() {
                        tr.style.background = '';
                    }, 900);

                    initTableDragAndDrop();
                    recalculateTableOrders();
                    pronteraRenderDualNavPreview();
                    if (typeof updateCBPreview === 'function') updateCBPreview();
                }

                window.pronteraSetRowVis = function(btn, vis) {
                    var row = btn && btn.closest('tr.cb-draggable-row');
                    if (!row) return;
                    var inp = row.querySelector('.cb-item-vis-input');
                    if (inp) inp.value = vis;
                    row.querySelectorAll('.pn-vis-btn').forEach(function(b) {
                        b.classList.toggle('is-active', b.getAttribute('data-vis') === vis);
                    });
                    pronteraRenderDualNavPreview();
                };

                window.pronteraRenderDualNavPreview = function() {
                    var dtBar = document.getElementById('pn-nav-preview-dt');
                    var mbBar = document.getElementById('pn-nav-preview-mb');
                    if (!dtBar || !mbBar) return;
                    var rows = document.querySelectorAll('#cb-active-nav-items-table tbody tr.cb-draggable-row');
                    var initSel = document.getElementById('cb-initial-tab-select');
                    var initSlug = initSel ? initSel.value : '';
                    var dtHtml = '', mbHtml = '', dtCount = 0, mbCount = 0;

                    rows.forEach(function(r) {
                        var slug = r.getAttribute('data-slug') || '';
                        var visInput = r.querySelector('.cb-item-vis-input');
                        var vis = visInput ? visInput.value : 'both';
                        var lblInput = r.querySelector('.cb-item-label-input');
                        var lbl = (lblInput && lblInput.value.trim()) ? lblInput.value.trim() : (r.getAttribute('data-orig-name') || slug);
                        var isInit = (initSlug && slug === initSlug);

                        var chip = '';
                        if (slug === 'logo') {
                            chip = '<span class="pn-nav-pv-logo">' + escHtml(lbl) + '</span>';
                        } else if (slug === 'cart') {
                            chip = '<span class="pn-nav-pv-cart">' + escHtml(lbl) + '</span>';
                        } else {
                            chip = '<span class="pn-nav-pv-pill' + (isInit ? ' is-initial' : '') + '">' + escHtml(lbl) + '</span>';
                        }

                        if (vis === 'both' || vis === 'desktop') { dtHtml += chip; dtCount++; }
                        if (vis === 'both' || vis === 'mobile')  { mbHtml += chip; mbCount++; }
                    });

                    dtBar.innerHTML = dtHtml || '<span style="font-size:11px;color:var(--pn-text-3);">Sin ítems en Desktop</span>';
                    mbBar.innerHTML = mbHtml || '<span style="font-size:11px;color:var(--pn-text-3);">Sin ítems en Móvil</span>';
                    var cDt = document.getElementById('pn-nav-count-dt');
                    var cMb = document.getElementById('pn-nav-count-mb');
                    if (cDt) cDt.textContent = dtCount + ' ítems';
                    if (cMb) cMb.textContent = mbCount + ' ítems';
                };

                var _origRecalcOrders = recalculateTableOrders;
                recalculateTableOrders = function() {
                    _origRecalcOrders();
                    pronteraRenderDualNavPreview();
                };

                function filterAvailableItems(query) {
                    var q = (query || '').toLowerCase().trim();
                    var cards = document.querySelectorAll('.cb-avail-card');
                    cards.forEach(function(card) {
                        var slug = card.dataset.slug;
                        var isActive = !!document.querySelector('#cb-active-nav-items-table tr[data-slug="' + slug + '"]');
                        if (isActive) {
                            card.style.display = 'none';
                            return;
                        }
                        var sText = card.dataset.search || '';
                        if (!q || sText.indexOf(q) !== -1) {
                            card.style.display = 'flex';
                        } else {
                            card.style.display = 'none';
                        }
                    });
                }

                // Inicializar Drag & Drop y vista previa dual en carga del DOM
                document.addEventListener('DOMContentLoaded', function() {
                    initTableDragAndDrop();
                    pronteraRenderDualNavPreview();
                });
                if (document.readyState !== 'loading') {
                    initTableDragAndDrop();
                    pronteraRenderDualNavPreview();
                }
                </script>

                <!-- ═══════════════════════════════════════════════════════════
                     SECCIÓN 8: Footer del Catálogo
                ═══════════════════════════════════════════════════════════ -->
                <div id="sec-footer-general" class="cb-admin-section<?php echo (!$is_sec_visible('footer', 'footer')) ? ' hidden-by-filter' : ''; ?>" data-category="footer" data-subtab="footer">
                    <h3>
                        <span>Estructura del pie, redes sociales y legales</span>
                        <?php echo Prontera_Admin_UI::scope_badge('both'); ?>
                    </h3>
                    
                    <div style="display:flex; flex-wrap:wrap; gap:20px; margin-bottom:18px;">
                        <div class="cb-toggle-row">
                            <label class="cb-toggle">
                                <input type="checkbox" name="prontera_spa_options[catalogo_beta_footer_enabled]" value="1" <?php checked(!empty($d['catalogo_beta_footer_enabled'])); ?>>
                                <span class="cb-toggle-slider"></span>
                            </label>
                            <span class="cb-toggle-label">Mostrar footer en el sitio</span>
                        </div>
                        <div class="cb-toggle-row">
                            <label class="cb-toggle">
                                <input type="checkbox" name="prontera_spa_options[catalogo_beta_footer_show_payments]" value="1" <?php checked(!empty($d['catalogo_beta_footer_show_payments'])); ?>>
                                <span class="cb-toggle-slider"></span>
                            </label>
                            <span class="cb-toggle-label">Mostrar medios de pago y cuotas</span>
                        </div>
                        <div class="cb-toggle-row">
                            <label class="cb-toggle">
                                <input type="checkbox" name="prontera_spa_options[catalogo_beta_footer_show_shipping]" value="1" <?php checked(!empty($d['catalogo_beta_footer_show_shipping'])); ?>>
                                <span class="cb-toggle-slider"></span>
                            </label>
                            <span class="cb-toggle-label">Mostrar información de envíos</span>
                        </div>
                    </div>

                    <div style="margin-bottom:18px;">
                        <?php
                        echo Prontera_Admin_UI::render_visual_select([
                            'name'  => 'prontera_spa_options[catalogo_beta_footer_style]',
                            'value' => $d['catalogo_beta_footer_style'] ?? 'minimal',
                            'cols'  => 3,
                            'label' => 'Disposición visual del footer',
                            'options' => [
                                'minimal'  => ['title' => 'Barra minimalista', 'sub' => 'Una línea compacta', 'preview' => '<div style="width:92px;display:flex;justify-content:space-between;align-items:center;border-top:1px solid rgba(237,237,237,0.16);padding-top:6px;"><span style="width:28px;height:4px;background:#71717a;border-radius:2px;"></span><span style="width:22px;height:4px;background:#52525b;border-radius:2px;"></span></div>'],
                                'columns'  => ['title' => 'Columnas estructuradas', 'sub' => 'Marca, enlaces y legales', 'preview' => '<div style="width:92px;display:grid;grid-template-columns:repeat(3,1fr);gap:6px;border-top:1px solid rgba(237,237,237,0.16);padding-top:6px;"><div style="display:flex;flex-direction:column;gap:3px;"><span style="height:4px;background:#71717a;border-radius:2px;"></span><span style="height:3px;background:#3f3f46;border-radius:2px;"></span></div><div style="display:flex;flex-direction:column;gap:3px;"><span style="height:4px;background:#71717a;border-radius:2px;"></span><span style="height:3px;background:#3f3f46;border-radius:2px;"></span></div><div style="display:flex;flex-direction:column;gap:3px;"><span style="height:4px;background:#71717a;border-radius:2px;"></span><span style="height:3px;background:#3f3f46;border-radius:2px;"></span></div></div>'],
                                'centered' => ['title' => 'Editorial centrado', 'sub' => 'Bloque simétrico', 'preview' => '<div style="width:92px;display:flex;flex-direction:column;align-items:center;gap:4px;border-top:1px solid rgba(237,237,237,0.16);padding-top:6px;"><span style="width:44px;height:4px;background:#71717a;border-radius:2px;"></span><span style="width:60px;height:3px;background:#3f3f46;border-radius:2px;"></span></div>'],
                            ],
                        ]);
                        ?>
                    </div>

                    <div class="cb-admin-grid" style="margin-bottom:16px;">
                        <div class="cb-admin-field" style="grid-column: span 2;">
                            <label>Texto de copyright</label>
                            <input type="text" name="prontera_spa_options[catalogo_beta_footer_copyright]"
                                   value="<?php echo esc_attr($d['catalogo_beta_footer_copyright'] ?? ''); ?>">
                        </div>
                        <div class="cb-admin-field">
                            <label>Instagram (URL)</label>
                            <input type="url" name="prontera_spa_options[catalogo_beta_footer_instagram]"
                                   value="<?php echo esc_attr($d['catalogo_beta_footer_instagram'] ?? ''); ?>" placeholder="https://instagram.com/...">
                        </div>
                        <div class="cb-admin-field">
                            <label>Facebook (URL)</label>
                            <input type="url" name="prontera_spa_options[catalogo_beta_footer_facebook]"
                                   value="<?php echo esc_attr($d['catalogo_beta_footer_facebook'] ?? ''); ?>" placeholder="https://facebook.com/...">
                        </div>
                        <div class="cb-admin-field">
                            <label>TikTok (URL)</label>
                            <input type="url" name="prontera_spa_options[catalogo_beta_footer_tiktok]"
                                   value="<?php echo esc_attr($d['catalogo_beta_footer_tiktok'] ?? ''); ?>" placeholder="https://tiktok.com/@...">
                        </div>
                        <div class="cb-admin-field">
                            <label>Términos y condiciones (URL)</label>
                            <input type="url" name="prontera_spa_options[catalogo_beta_footer_terms_url]"
                                   value="<?php echo esc_attr($d['catalogo_beta_footer_terms_url'] ?? ''); ?>" placeholder="https://.../terminos/">
                        </div>
                        <div class="cb-admin-field">
                            <label>Política de privacidad (URL)</label>
                            <input type="url" name="prontera_spa_options[catalogo_beta_footer_privacy_url]"
                                   value="<?php echo esc_attr($d['catalogo_beta_footer_privacy_url'] ?? ''); ?>" placeholder="https://.../privacidad/">
                        </div>
                        <div class="cb-admin-field">
                            <label>Botón de arrepentimiento / Defensa del consumidor (URL)</label>
                            <input type="url" name="prontera_spa_options[catalogo_beta_footer_repentance_url]"
                                   value="<?php echo esc_attr($d['catalogo_beta_footer_repentance_url'] ?? ''); ?>" placeholder="https://.../arrepentimiento/">
                        </div>
                    </div>

                    <!-- Vista Previa Contextual Footer -->
                    <div class="cb-snippet-box">
                        <div class="cb-snippet-header">Vista previa del pie renderizado</div>
                        <div class="cb-snippet-preview" style="padding:16px; border-radius:8px; text-align:center;">
                            <div style="display:flex; justify-content:center; gap:14px; margin-bottom:8px; font-size:11.5px; color:var(--pn-text-2); flex-wrap:wrap;">
                                <span>Mercado Pago · 3 y 6 cuotas</span>
                                <span>Envíos a todo el país</span>
                            </div>
                            <div style="font-size:11.5px; color:var(--pn-text-3);">
                                <?php echo esc_html($d['catalogo_beta_footer_copyright'] ?? '© 2026 Prontera SPA — Todos los derechos reservados'); ?>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- ═══════════════════════════════════════════════════════════
                     SECCIÓN 9: Inicio SPA Nativa & Diapositivas Snap
                ═══════════════════════════════════════════════════════════ -->
                <div id="sec-home-hero" class="cb-admin-section<?php echo (!$is_sec_visible('home', 'home')) ? ' hidden-by-filter' : ''; ?>" data-category="home" data-subtab="home">
                    <h3>
                        <span>Portada SPA y diapositivas a pantalla completa</span>
                        <?php echo Prontera_Admin_UI::scope_badge('both'); ?>
                    </h3>
                    <p style="color:#aaa; font-size:12px; margin-bottom:16px;">
                        Configurá la experiencia nativa de la Página de Inicio con diapositivas verticales de pantalla completa, botones de llamado a la acción (CTA) y banners dinámicos.
                    </p>

                    <div style="display:flex; flex-wrap:wrap; gap:20px; align-items:center; margin-bottom:20px;">
                        <div class="cb-toggle-row">
                            <label class="cb-toggle">
                                <input type="checkbox" name="prontera_spa_options[catalogo_beta_home_mode]" value="native" <?php checked(($d['catalogo_beta_home_mode'] ?? 'native') === 'native'); ?>>
                                <span class="cb-toggle-slider"></span>
                            </label>
                            <span class="cb-toggle-label">Activar Inicio SPA Nativa (Desactivar iframe / WordPress estático)</span>
                        </div>

                        <div style="width:100%;">
                            <?php
                            echo Prontera_Admin_UI::render_visual_select([
                                'name'  => 'prontera_spa_options[catalogo_beta_home_dots_display]',
                                'value' => $d['catalogo_beta_home_dots_display'] ?? 'all',
                                'cols'  => 4,
                                'label' => 'Indicadores laterales de diapositiva (dots)',
                                'options' => [
                                    'all'     => ['title' => 'Desktop y móvil', 'preview' => '<div style="display:flex;align-items:center;gap:8px;color:var(--pn-text-2);">' . Prontera_Admin_UI::icon('monitor', 14) . Prontera_Admin_UI::icon('smartphone', 14) . '</div>'],
                                    'desktop' => ['title' => 'Solo Desktop', 'preview' => '<div style="display:flex;align-items:center;gap:6px;color:var(--pn-text-2);">' . Prontera_Admin_UI::icon('monitor', 15) . '</div>'],
                                    'mobile'  => ['title' => 'Solo móvil', 'preview' => '<div style="display:flex;align-items:center;gap:6px;color:var(--pn-text-2);">' . Prontera_Admin_UI::icon('smartphone', 15) . '</div>'],
                                    'none'    => ['title' => 'Ocultos', 'preview' => '<span style="font-size:11px;color:var(--pn-text-3);">Desactivado</span>'],
                                ],
                            ]);
                            ?>
                        </div>
                    </div>

                    <!-- 🎬 ANIMACIÓN DE ENTRADA DE TEXTOS EN PORTADA -->
                    <div style="background: #141424; border: 1px solid #282844; border-radius: 10px; padding: 16px; margin-bottom: 20px;">
                        <div style="font-size: 13px; font-weight: 700; color: #fff; margin-bottom: 4px;">🎬 Animación de Entrada / Carga de Textos en Portada</div>
                        <p style="font-size: 11px; color: #888; margin-top: 0; margin-bottom: 12px;">Elegí el efecto dinámico al aparecer los títulos y descripciones de cada banner de portada.</p>
                        
                        <div class="cb-vgrid cb-vgrid--4col">
                            <?php
                            $cb_text_anims = [
                                'typewriter' => [
                                    'name' => '⌨Typewriter',
                                    'sub' => 'Escribe letra a letra con cursor dinámico',
                                    'demo' => '<div style="background:#090a14; padding:6px; border-radius:4px; height:38px; display:flex; align-items:center; justify-content:center; font-family:monospace; font-size:10px; color:#00d4aa; font-weight:700;">NUEVA COLECCIÓN<span style="animation:v-tw-blink 0.8s infinite; color:#fff;">|</span></div>'
                                ],
                                'fade_up' => [
                                    'name' => 'Fade In Up',
                                    'sub' => 'Elevación suave y fluida desde abajo',
                                    'demo' => '<div style="background:#090a14; padding:6px; border-radius:4px; height:38px; display:flex; flex-direction:column; align-items:center; justify-content:center; gap:2px;"><span style="font-size:9px; color:#fff; font-weight: 600;">↑ REVEAL UP</span><div style="width:30px; height:2px; background:#00d4aa;"></div></div>'
                                ],
                                'blur_in' => [
                                    'name' => '🔍 Blur Reveal',
                                    'sub' => 'Desenfoque radial a nitidez',
                                    'demo' => '<div style="background:#090a14; padding:6px; border-radius:4px; height:38px; display:flex; align-items:center; justify-content:center; font-size:10px; color:#38bdf8; font-weight: 600; filter:blur(1px);">CINEMATIC</div>'
                                ],
                                'letter_spacing' => [
                                    'name' => '📐 Letter Spacing',
                                    'sub' => 'Expansión de caracteres',
                                    'demo' => '<div style="background:#090a14; padding:6px; border-radius:4px; height:38px; display:flex; align-items:center; justify-content:center; font-size:9px; color:#fef08a; font-weight: 600; letter-spacing:2px;">EXPAND</div>'
                                ],
                                'mask_wipe' => [
                                    'name' => '🎴 Mask Wipe',
                                    'sub' => 'Corte de telón horizontal',
                                    'demo' => '<div style="background:#090a14; padding:6px; border-radius:4px; height:38px; display:flex; align-items:center; justify-content:center;"><div style="background:#00d4aa; color:#000; font-size:8px; font-weight: 600; padding:2px 8px; border-radius:2px; clip-path:polygon(0 0, 100% 0, 85% 100%, 0 100%);">REVEAL ➔</div></div>'
                                ],
                                'none' => [
                                    'name' => '⛔ Estático',
                                    'sub' => 'Aparece instantáneo sin animación',
                                    'demo' => '<div style="background:#090a14; padding:6px; border-radius:4px; height:38px; display:flex; align-items:center; justify-content:center; font-size:10px; color:#aaa; font-weight:700;">ESTÁTICO</div>'
                                ]
                            ];
                            $curr_cb_anim = $d['catalogo_beta_home_text_animation'] ?? 'typewriter';
                            foreach ($cb_text_anims as $ak => $av):
                                $is_sel = ($curr_cb_anim === $ak);
                            ?>
                            <label class="cb-vcard <?php echo $is_sel ? 'active' : ''; ?>" onclick="selectVCard(this)">
                                <input type="radio" name="prontera_spa_options[catalogo_beta_home_text_animation]" value="<?php echo esc_attr($ak); ?>" <?php checked($curr_cb_anim, $ak); ?>>
                                <div class="cb-vcard-title" style="font-size:11px; margin-bottom:2px;"><?php echo esc_html($av['name']); ?></div>
                                <div style="font-size:9px; color:#888; margin-bottom:6px; line-height:1.2;"><?php echo esc_html($av['sub']); ?></div>
                                <?php echo $av['demo']; ?>
                            </label>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <!-- COLORES GLOBALES DE PORTADA & BOTONES -->
                    <div style="background: #141424; border: 1px solid #282844; border-radius: 10px; padding: 16px; margin-bottom: 20px;">
                        <div style="font-size: 13px; font-weight: 700; color: #fff; margin-bottom: 4px;">Colores Globales de Portada, Botones & Indicadores</div>
                        <p style="font-size: 11px; color: #888; margin-top: 0; margin-bottom: 12px;">Definí la paleta de colores por defecto para los botones de acción, texto, hover y puntos de navegación vertical.</p>

                        <div class="cb-admin-grid" style="grid-template-columns: repeat(auto-fill, minmax(200px, 1fr)); gap:12px;">
                            <div class="cb-admin-field">
                                <label>Fondo Botón CTA (Global)</label>
                                <div class="cb-color-row" style="display:flex; gap:6px; align-items:center;">
                                    <input type="color" value="<?php echo esc_attr($d['catalogo_beta_home_btn_bg'] ?? '#ffffff'); ?>" oninput="this.nextElementSibling.value=this.value; if(typeof updateCBPreview==='function')updateCBPreview();">
                                    <input type="text" class="cb-input-hex" name="prontera_spa_options[catalogo_beta_home_btn_bg]" value="<?php echo esc_attr($d['catalogo_beta_home_btn_bg'] ?? '#ffffff'); ?>" placeholder="#ffffff" oninput="this.previousElementSibling.value=this.value; if(typeof updateCBPreview==='function')updateCBPreview();" style="width:90px; font-family:monospace; background:#0b0b16; color:#fff; border:1px solid #333; border-radius:6px; padding:6px 8px;">
                                </div>
                            </div>
                            <div class="cb-admin-field">
                                <label>Texto Botón CTA (Global)</label>
                                <div class="cb-color-row" style="display:flex; gap:6px; align-items:center;">
                                    <input type="color" value="<?php echo esc_attr($d['catalogo_beta_home_btn_text'] ?? '#000000'); ?>" oninput="this.nextElementSibling.value=this.value; if(typeof updateCBPreview==='function')updateCBPreview();">
                                    <input type="text" class="cb-input-hex" name="prontera_spa_options[catalogo_beta_home_btn_text]" value="<?php echo esc_attr($d['catalogo_beta_home_btn_text'] ?? '#000000'); ?>" placeholder="#000000" oninput="this.previousElementSibling.value=this.value; if(typeof updateCBPreview==='function')updateCBPreview();" style="width:90px; font-family:monospace; background:#0b0b16; color:#fff; border:1px solid #333; border-radius:6px; padding:6px 8px;">
                                </div>
                            </div>
                            <div class="cb-admin-field">
                                <label>Fondo Botón Hover (Global)</label>
                                <div class="cb-color-row" style="display:flex; gap:6px; align-items:center;">
                                    <input type="color" value="<?php echo esc_attr($d['catalogo_beta_home_btn_hover_bg'] ?? '#c9a84c'); ?>" oninput="this.nextElementSibling.value=this.value; if(typeof updateCBPreview==='function')updateCBPreview();">
                                    <input type="text" class="cb-input-hex" name="prontera_spa_options[catalogo_beta_home_btn_hover_bg]" value="<?php echo esc_attr($d['catalogo_beta_home_btn_hover_bg'] ?? '#c9a84c'); ?>" placeholder="#c9a84c" oninput="this.previousElementSibling.value=this.value; if(typeof updateCBPreview==='function')updateCBPreview();" style="width:90px; font-family:monospace; background:#0b0b16; color:#fff; border:1px solid #333; border-radius:6px; padding:6px 8px;">
                                </div>
                            </div>
                            <div class="cb-admin-field">
                                <label>Texto Botón Hover (Global)</label>
                                <div class="cb-color-row" style="display:flex; gap:6px; align-items:center;">
                                    <input type="color" value="<?php echo esc_attr($d['catalogo_beta_home_btn_hover_text'] ?? '#000000'); ?>" oninput="this.nextElementSibling.value=this.value; if(typeof updateCBPreview==='function')updateCBPreview();">
                                    <input type="text" class="cb-input-hex" name="prontera_spa_options[catalogo_beta_home_btn_hover_text]" value="<?php echo esc_attr($d['catalogo_beta_home_btn_hover_text'] ?? '#000000'); ?>" placeholder="#000000" oninput="this.previousElementSibling.value=this.value; if(typeof updateCBPreview==='function')updateCBPreview();" style="width:90px; font-family:monospace; background:#0b0b16; color:#fff; border:1px solid #333; border-radius:6px; padding:6px 8px;">
                                </div>
                            </div>
                            <div class="cb-admin-field">
                                <label>Puntos / Dots de Navegación</label>
                                <div class="cb-color-row" style="display:flex; gap:6px; align-items:center;">
                                    <input type="color" value="<?php echo esc_attr($d['catalogo_beta_home_dots_color'] ?? '#ffffff'); ?>" oninput="this.nextElementSibling.value=this.value; if(typeof updateCBPreview==='function')updateCBPreview();">
                                    <input type="text" class="cb-input-hex" name="prontera_spa_options[catalogo_beta_home_dots_color]" value="<?php echo esc_attr($d['catalogo_beta_home_dots_color'] ?? '#ffffff'); ?>" placeholder="#ffffff" oninput="this.previousElementSibling.value=this.value; if(typeof updateCBPreview==='function')updateCBPreview();" style="width:90px; font-family:monospace; background:#0b0b16; color:#fff; border:1px solid #333; border-radius:6px; padding:6px 8px;">
                                </div>
                            </div>
                            <div class="cb-admin-field">
                                <label>Badge / Etiqueta Global</label>
                                <div class="cb-color-row" style="display:flex; gap:6px; align-items:center;">
                                    <input type="color" value="<?php echo esc_attr($d['catalogo_beta_home_badge_bg'] ?? '#00d4aa'); ?>" oninput="this.nextElementSibling.value=this.value; if(typeof updateCBPreview==='function')updateCBPreview();">
                                    <input type="text" class="cb-input-hex" name="prontera_spa_options[catalogo_beta_home_badge_bg]" value="<?php echo esc_attr($d['catalogo_beta_home_badge_bg'] ?? '#00d4aa'); ?>" placeholder="#00d4aa" oninput="this.previousElementSibling.value=this.value; if(typeof updateCBPreview==='function')updateCBPreview();" style="width:90px; font-family:monospace; background:#0b0b16; color:#fff; border:1px solid #333; border-radius:6px; padding:6px 8px;">
                                </div>
                            </div>
                        </div>
                    </div>

                    <?php
                    $cb_anim_engines = [
                        'saas_mesh_glow' => [
                            'name'  => '🔮 Vercel & Linear Mesh Glow [Estilo AI SaaS]',
                            'sub'   => 'Orbes de neón radiales fluidos con mallas de gradiente y aura de cursor',
                            'badge' => 'AI SaaS Glow',
                            'icon'  => '🔮',
                            'c1'    => '#00d4aa',
                            'c2'    => '#3b82f6',
                            'demo'  => '<div style="width:100%; height:100%; border-radius:4px; background:radial-gradient(circle at 30% 30%, #00d4aa 0%, transparent 60%), radial-gradient(circle at 70% 70%, #3b82f6 0%, #090a14 70%); filter:blur(4px); opacity:0.9;"></div>'
                        ],
                        'cyber_grid_horizon' => [
                            'name'  => '🌐 Tron 3D Cyber Matrix & Horizon',
                            'sub'   => 'Rejilla 3D en perspectiva con horizonte iluminado y barrido láser',
                            'badge' => 'Cyberpunk',
                            'icon'  => '🌐',
                            'c1'    => '#8b5cf6',
                            'c2'    => '#06b6d4',
                            'demo'  => '<div style="width:100%; height:100%; border-radius:4px; background:linear-gradient(to bottom, #090a14 0%, #1e113a 60%, #8b5cf6 100%); position:relative; overflow:hidden;"><div style="position:absolute; bottom:0; left:0; right:0; height:60%; background:repeating-linear-gradient(90deg, transparent, transparent 10px, rgba(6,182,212,0.5) 10px, rgba(6,182,212,0.5) 11px), repeating-linear-gradient(0deg, transparent, transparent 6px, rgba(6,182,212,0.5) 6px, rgba(6,182,212,0.5) 7px); transform:perspective(40px) rotateX(45deg); transform-origin:bottom;"></div></div>'
                        ],
                        'neural_constellation' => [
                            'name'  => '🧠 AI Neural Nodes & Data Stream [Efecto IA]',
                            'sub'   => 'Constelación de nodos interconectados con haces de datos de IA reactivos',
                            'badge' => 'Efecto IA',
                            'icon'  => '🧠',
                            'c1'    => '#ffd700',
                            'c2'    => '#ff5722',
                            'demo'  => '<div style="width:100%; height:100%; border-radius:4px; background:#070710; position:relative; overflow:hidden;"><div style="position:absolute; width:6px; height:6px; background:#ffd700; border-radius:50%; top:20%; left:25%;"></div><div style="position:absolute; width:8px; height:8px; background:#ff5722; border-radius:50%; top:55%; left:65%;"></div><div style="position:absolute; width:5px; height:5px; background:#ffd700; border-radius:50%; top:70%; left:30%;"></div><svg style="position:absolute; inset:0; width:100%; height:100%;"><line x1=\"25%\" y1=\"20%\" x2=\"65%\" y2=\"55%\" stroke=\"rgba(255,215,0,0.4)\" stroke-dasharray=\"3,2\"/><line x1=\"65%\" y1=\"55%\" x2=\"30%\" y2=\"70%\" stroke=\"rgba(255,87,34,0.4)\" stroke-dasharray=\"3,2\"/></svg></div>'
                        ],
                        'aurora_wave_glow' => [
                            'name'  => '🌊 Stripe Spectral Aurora Waves',
                            'sub'   => 'Cortinas y olas de luz espectral con gradientes fluidos y suaves',
                            'badge' => 'Olas Fluidas',
                            'icon'  => '🌊',
                            'c1'    => '#ec4899',
                            'c2'    => '#3b82f6',
                            'demo'  => '<div style="width:100%; height:100%; border-radius:4px; background:linear-gradient(135deg, #090a14 0%, #3b82f6 40%, #ec4899 80%, #090a14 100%); opacity:0.85; filter:blur(4px);"></div>'
                        ],
                        'quantum_matrix_stream' => [
                            'name'  => '💻 Quantum Code & Digital Matrix',
                            'sub'   => 'Lluvia y pulsos de caracteres digitales, glifos y matrices de código',
                            'badge' => 'Matrix',
                            'icon'  => '💻',
                            'c1'    => '#10b981',
                            'c2'    => '#34d399',
                            'demo'  => '<div style="width:100%; height:100%; border-radius:4px; background:#040a08; font-family:monospace; font-size:9px; color:#34d399; line-height:1.1; overflow:hidden; padding:4px; opacity:0.85;">0101101<br>10KOUX1<br>0110010</div>'
                        ],
                        'tech_circuit_flow' => [
                            'name'  => 'Microchip PCB Circuit Flow',
                            'sub'   => 'Trazas electrónicas ortogonales con pulsos de energía luminosa',
                            'badge' => 'Hardware',
                            'icon'  => '',
                            'c1'    => '#38bdf8',
                            'c2'    => '#f59e0b',
                            'demo'  => '<div style="width:100%; height:100%; border-radius:4px; background:#070d10; position:relative; overflow:hidden;"><div style="position:absolute; top:18px; left:10px; width:50px; height:2px; background:#38bdf8;"></div><div style="position:absolute; top:18px; left:60px; width:2px; height:18px; background:#38bdf8;"></div><div style="position:absolute; top:34px; left:58px; width:6px; height:6px; background:#f59e0b; border-radius:50%;"></div></div>'
                        ],
                        'particle_warp_field' => [
                            'name'  => 'Hyperdrive 3D Space Warp',
                            'sub'   => 'Flujo 3D de estrellas y partículas con estelas de velocidad y resplandor',
                            'badge' => 'Sci-Fi',
                            'icon'  => '',
                            'c1'    => '#6366f1',
                            'c2'    => '#a855f7',
                            'demo'  => '<div style="width:100%; height:100%; border-radius:4px; background:radial-gradient(circle at center, #6366f1 0%, #090a14 65%); position:relative; overflow:hidden;"><div style="position:absolute; top:50%; left:50%; width:90px; height:1px; background:linear-gradient(90deg, transparent, #a855f7, #fff); transform:translate(-50%,-50%) rotate(35deg);"></div><div style="position:absolute; top:50%; left:50%; width:70px; height:1px; background:linear-gradient(90deg, transparent, #6366f1, #fff); transform:translate(-50%,-50%) rotate(-45deg);"></div><div style="position:absolute; top:50%; left:50%; width:80px; height:1px; background:linear-gradient(90deg, transparent, #a855f7, #fff); transform:translate(-50%,-50%) rotate(80deg);"></div></div>'
                        ],
                        'geometric_isometric_glass' => [
                            'name'  => '3D Polygonal Wireframe & Malla',
                            'sub'   => 'Cuerpos geométricos 3D e isométricos con aristas definidas',
                            'badge' => 'Minimal 3D',
                            'icon'  => '',
                            'c1'    => '#06b6d4',
                            'c2'    => '#ec4899',
                            'demo'  => '<div style="width:100%; height:100%; border-radius:4px; background:#080b14; display:flex; align-items:center; justify-content:center;"><div style="width:24px; height:24px; border:1px solid #06b6d4; transform:rotate(45deg); background:rgba(236,72,153,0.15);"></div></div>'
                        ],
                    ];
                    $curr_hero_shader = $d['catalogo_beta_hero_animated_bg'] ?? 'saas_mesh_glow';
                    $active_hero_shader_info = $cb_anim_engines[$curr_hero_shader] ?? $cb_anim_engines['saas_mesh_glow'];
                    ?>

                    <!-- 🌌 CONFIGURACIÓN DE PORTADA / HERO PARALLAX (FONDOS ANIMADOS DE SOFTWARE) -->
                    <div style="background: #1f2937; border: 1px solid #374151; border-radius: 8px; padding: 16px; margin-bottom: 20px;">
                        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; margin-bottom:4px;">
                            <div style="font-size: 14px; font-weight: 700; color: #f9fafb; display:flex; align-items:center; gap:8px;">
                                🌌 Portada Principal & Parallax Hero (Fondos Animados de Software)
                            </div>
                            <span style="font-size:10px; background:#374151; color:#93c5fd; border:1px solid #4b5563; padding:3px 8px; border-radius:6px; font-weight:700;">Motor de Portada SPA</span>
                        </div>
                        <p style="font-size: 11px; color: #9ca3af; margin-top: 0; margin-bottom: 14px;">
                            Personalizá el fondo de la portada principal (Hero Section) con animaciones de software de alta gama (glows, rejillas 3D, constelaciones IA, auroras espectrales o circuitos).
                        </p>

                        <!-- Menú Plegable Desplegable: Motor de Animación Software -->
                        <div style="margin-bottom:16px;">
                            <label style="font-size:12px; font-weight:700; color:#c9a84c; display:block; margin-bottom:8px;">
                                🌌 Motor Gráfico de Animación Software (8 Efectos):
                            </label>
                            <div class="prontera-collapsible-picker" id="picker-hero-shaders">
                                <div class="pcp-header" onclick="togglePronteraPicker('picker-hero-shaders')">
                                    <div class="pcp-summary">
                                        <div class="pcp-current-preview" style="width:60px; height:42px;">
                                            <?php echo $active_hero_shader_info['demo']; ?>
                                        </div>
                                        <div>
                                            <div class="pcp-current-title"><?php echo esc_html($active_hero_shader_info['name']); ?></div>
                                            <div class="pcp-current-desc"><?php echo esc_html($active_hero_shader_info['sub']); ?></div>
                                        </div>
                                    </div>
                                    <button type="button" class="pcp-toggle-btn">
                                        <span class="pcp-btn-text" data-text-open="Cambiar Motor (8 shaders)" data-text-close="Plegar Menú">Cambiar Motor (8 shaders)</span>
                                        <span class="pcp-btn-icon">▼</span>
                                    </button>
                                </div>
                                <div class="pcp-body">
                                    <div style="font-size:11px; color:#94a3b8; margin-bottom:12px; display:flex; align-items:center; justify-content:space-between;">
                                        <span>Seleccioná el motor gráfico para aplicarlo en el fondo del Hero:</span>
                                        <span style="color:#60a5fa; font-weight:700;">8 Motores Disponibles</span>
                                    </div>
                                    <div class="pcp-grid">
                                        <?php foreach ($cb_anim_engines as $eng_k => $eng_v): 
                                            $is_eng_active = ($curr_hero_shader === $eng_k);
                                        ?>
                                            <div class="pcp-card <?php echo $is_eng_active ? 'active' : ''; ?>"
                                                 data-title="<?php echo esc_attr($eng_v['name']); ?>"
                                                 data-desc="<?php echo esc_attr($eng_v['sub']); ?>"
                                                 onclick="selectPronteraPickerCard(this, 'picker-hero-shaders')">
                                                <input type="radio" name="prontera_spa_options[catalogo_beta_hero_animated_bg]" value="<?php echo esc_attr($eng_k); ?>" <?php checked($curr_hero_shader, $eng_k); ?>>
                                                <div class="pcp-card-header">
                                                    <span class="pcp-card-title"><?php echo esc_html($eng_v['name']); ?></span>
                                                    <span class="pcp-card-badge"><?php echo esc_html($eng_v['badge']); ?></span>
                                                </div>
                                                <div class="pcp-card-desc"><?php echo esc_html($eng_v['sub']); ?></div>
                                                <div class="pcp-card-preview" style="height:48px;">
                                                    <?php echo $eng_v['demo']; ?>
                                                </div>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div style="margin-bottom:14px;">
                            <?php
                            echo Prontera_Admin_UI::render_visual_select([
                                'name'  => 'prontera_spa_options[catalogo_beta_hero_bg_mode]',
                                'value' => $d['catalogo_beta_hero_bg_mode'] ?? 'image',
                                'cols'  => 3,
                                'label' => 'Modo de fondo de portada',
                                'options' => [
                                    'image'    => ['title' => 'Imagen estática', 'sub' => 'Recomendado editorial', 'preview' => '<div style="width:68px;height:36px;border-radius:4px;background:#232325;border:1px solid rgba(237,237,237,0.14);display:flex;align-items:center;justify-content:center;color:var(--pn-text-2);">' . Prontera_Admin_UI::icon('image', 15) . '</div>'],
                                    'animated' => ['title' => 'Canvas animado', 'sub' => 'Fondo dinámico', 'preview' => '<div style="width:68px;height:36px;border-radius:4px;background:linear-gradient(135deg,#232325 0%,#141415 100%);border:1px solid var(--pn-accent-border);display:flex;align-items:center;justify-content:center;color:var(--pn-accent);">' . Prontera_Admin_UI::icon('activity', 15) . '</div>'],
                                    'hybrid'   => ['title' => 'Híbrido', 'sub' => 'Foto + capa dinámica', 'preview' => '<div style="width:68px;height:36px;border-radius:4px;background:#232325;border:1px dashed var(--pn-border-strong);display:flex;align-items:center;justify-content:center;color:var(--pn-text-2);">' . Prontera_Admin_UI::icon('layers', 15) . '</div>'],
                                ],
                            ]);
                            ?>
                        </div>

                        <div class="cb-admin-grid" style="grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap:12px; margin-bottom:14px;">
                            <div class="cb-admin-field">
                                <label>Color primario de acento</label>
                                <div class="cb-color-row" style="display:flex; gap:6px; align-items:center;">
                                    <input type="color" value="<?php echo esc_attr($d['catalogo_beta_hero_anim_color_1'] ?? '#00d4aa'); ?>" oninput="this.nextElementSibling.value=this.value;">
                                    <input type="text" class="cb-input-hex" name="prontera_spa_options[catalogo_beta_hero_anim_color_1]" value="<?php echo esc_attr($d['catalogo_beta_hero_anim_color_1'] ?? '#00d4aa'); ?>" placeholder="#00d4aa" oninput="this.previousElementSibling.value=this.value;" style="width:90px; font-family:var(--pn-mono);">
                                </div>
                            </div>

                            <div class="cb-admin-field">
                                <label>Color secundario</label>
                                <div class="cb-color-row" style="display:flex; gap:6px; align-items:center;">
                                    <input type="color" value="<?php echo esc_attr($d['catalogo_beta_hero_anim_color_2'] ?? '#3b82f6'); ?>" oninput="this.nextElementSibling.value=this.value;">
                                    <input type="text" class="cb-input-hex" name="prontera_spa_options[catalogo_beta_hero_anim_color_2]" value="<?php echo esc_attr($d['catalogo_beta_hero_anim_color_2'] ?? '#3b82f6'); ?>" placeholder="#3b82f6" oninput="this.previousElementSibling.value=this.value;" style="width:90px; font-family:var(--pn-mono);">
                                </div>
                            </div>

                            <div class="cb-admin-field">
                                <label>Velocidad de animación</label>
                                <select name="prontera_spa_options[catalogo_beta_hero_anim_speed]">
                                    <option value="slow" <?php selected(($d['catalogo_beta_hero_anim_speed'] ?? 'normal') === 'slow'); ?>>Lenta (suave)</option>
                                    <option value="normal" <?php selected(($d['catalogo_beta_hero_anim_speed'] ?? 'normal') === 'normal'); ?>>Normal (equilibrada)</option>
                                    <option value="fast" <?php selected(($d['catalogo_beta_hero_anim_speed'] ?? 'normal') === 'fast'); ?>>Rápida</option>
                                </select>
                            </div>

                            <div class="cb-admin-field">
                                <label>Oscuridad Gradiente Hero (%)</label>
                                <input type="number" min="0" max="100" name="prontera_spa_options[catalogo_beta_hero_overlay_darkness]" value="<?php echo esc_attr($d['catalogo_beta_hero_overlay_darkness'] ?? 50); ?>">
                            </div>

                            <div class="cb-admin-field" style="display:flex; align-items:flex-end;">
                                <label style="display:flex; align-items:center; gap:8px; cursor:pointer; font-size:12px; color:#cbd5e1; padding:8px 0;">
                                    <input type="checkbox" name="prontera_spa_options[catalogo_beta_hero_anim_mouse_glow]" value="1" <?php checked(!isset($d['catalogo_beta_hero_anim_mouse_glow']) || !empty($d['catalogo_beta_hero_anim_mouse_glow'])); ?>>
                                    <span>Aura interactiva al mover el cursor / mouse [Efecto IA Glow]</span>
                                </label>
                            </div>
                        </div>

                        <div class="cb-admin-grid" style="grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap:12px;">
                            <div class="cb-admin-field">
                                <label>Título Portada (Hero)</label>
                                <input type="text" name="prontera_spa_options[catalogo_beta_hero_title]" value="<?php echo esc_attr($d['catalogo_beta_hero_title'] ?? 'KOUX'); ?>" placeholder="ej: KOUX">
                            </div>
                            <div class="cb-admin-field">
                                <label>Subtítulo Portada (Hero)</label>
                                <input type="text" name="prontera_spa_options[catalogo_beta_hero_subtitle]" value="<?php echo esc_attr($d['catalogo_beta_hero_subtitle'] ?? 'Nueva Temporada'); ?>" placeholder="ej: Nueva Temporada">
                            </div>
                            <div class="cb-admin-field">
                                <label>Imagen Portada Desktop (Modo Imagen / Híbrido)</label>
                                <div style="display:flex; gap:8px;">
                                    <input type="text" class="cb-hero-img-dt" name="prontera_spa_options[catalogo_beta_hero_img_desktop]" value="<?php echo esc_attr($d['catalogo_beta_hero_img_desktop'] ?? ''); ?>" placeholder="https://...">
                                    <button type="button" class="cb-pick-media-generic" style="background:#1e293b; color:#00d4aa; border:1px solid #00d4aa; border-radius:6px; padding:6px 12px; font-size:12px; font-weight:700; cursor:pointer; flex-shrink:0;">Medios</button>
                                </div>
                            </div>
                            <div class="cb-admin-field">
                                <label>Imagen Portada Móvil (Opcional)</label>
                                <div style="display:flex; gap:8px;">
                                    <input type="text" class="cb-hero-img-mb" name="prontera_spa_options[catalogo_beta_hero_img_mobile]" value="<?php echo esc_attr($d['catalogo_beta_hero_img_mobile'] ?? ''); ?>" placeholder="https://...">
                                    <button type="button" class="cb-pick-media-generic" style="background:#1e293b; color:#00d4aa; border:1px solid #00d4aa; border-radius:6px; padding:6px 12px; font-size:12px; font-weight:700; cursor:pointer; flex-shrink:0;">Medios</button>
                                </div>
                            </div>
                        </div>
                    </div>

                    <?php
                    $slides = $d['catalogo_beta_home_slides'] ?? [];
                    $all_cats = self::get_categories();
                    $header_nav_items = self::get_header_nav_items();
                    $page_nav_items = array_filter($header_nav_items, function($it) { return !empty($it->is_page); });
                    ?>
                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:16px; flex-wrap:wrap; gap:12px;">
                        <h4 style="margin:0; color:#fff; font-size:16px; display:flex; align-items:center; gap:8px;">
                            Diapositivas / Banners del Slider Principal
                        </h4>
                        <div style="display:flex; align-items:center; gap:10px;">
                            <button type="button" class="cb-quick-add-slide" style="background:#1e293b; color:#00d4aa; border:1px solid #00d4aa; border-radius:8px; padding:8px 16px; font-weight:700; font-size:12px; cursor:pointer;">➕ Agregar Banner</button>
                            <button type="button" id="cb-batch-media-slides" style="background:#059669; color:#fff; border:none; border-radius:8px; padding:8px 16px; font-weight:700; font-size:12px; cursor:pointer; display:inline-flex; align-items:center; gap:6px;">📸 Medios WP (Múltiples)</button>
                        </div>
                    </div>

                    <div id="cb-slides-editor" style="display:flex; flex-direction:column; gap:16px;">
                        <?php foreach ($slides as $idx => $slide): 
                            $sl_bg_mode   = $slide['bg_mode'] ?? 'image';
                            $sl_anim_bg   = $slide['animated_bg'] ?? 'saas_mesh_glow';
                            $sl_anim_c1   = $slide['anim_color_1'] ?? '#00d4aa';
                            $sl_anim_c2   = $slide['anim_color_2'] ?? '#3b82f6';
                            $sl_anim_spd  = $slide['anim_speed'] ?? 'normal';
                            $sl_anim_mg   = !isset($slide['anim_mouse_glow']) || !empty($slide['anim_mouse_glow']);
                        ?>
                        <div class="cb-slide-item-card" style="background:#1f2937; border:1px solid #374151; border-radius:8px; padding:16px; position:relative;">
                            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:12px; border-bottom:1px solid #374151; padding-bottom:8px;">
                                <div style="display:flex; align-items:center; gap:10px;">
                                    <span class="drag-handle" style="cursor:grab; font-size:18px; color:#9ca3af; user-select:none;" title="Arrastrar para reordenar">⣿</span>
                                    <div class="cb-slide-thumb-box" style="width:42px; height:42px; border-radius:6px; background:#111827; border:1px solid #374151; overflow:hidden; display:flex; align-items:center; justify-content:center; flex-shrink:0;">
                                        <?php if (!empty($slide['image_desktop'])): ?>
                                            <img src="<?php echo esc_url($slide['image_desktop']); ?>" class="cb-slide-thumb-img" style="width:100%; height:100%; object-fit:cover;">
                                        <?php else: ?>
                                            <span class="cb-slide-thumb-ph" style="font-size:18px;">🔮</span>
                                        <?php endif; ?>
                                    </div>
                                    <strong style="color:#f9fafb; font-size:13px;">Diapositiva #<span class="cb-slide-index"><?php echo $idx + 1; ?></span></strong>
                                </div>
                                <div style="display:flex; align-items:center; gap:8px;">
                                    <div style="display:flex; background:#111827; border:1px solid #374151; border-radius:6px; overflow:hidden;">
                                        <button type="button" class="cb-move-up" title="Subir diapositiva" style="background:transparent; color:#d1d5db; border:none; border-right:1px solid #374151; padding:6px 10px; cursor:pointer; font-size:13px; font-weight:700;">⬆</button>
                                        <button type="button" class="cb-move-down" title="Bajar diapositiva" style="background:transparent; color:#d1d5db; border:none; padding:6px 10px; cursor:pointer; font-size:13px; font-weight:700;">⬇</button>
                                    </div>
                                    <label style="display:flex; align-items:center; gap:6px; font-size:12px; color:#ccc; cursor:pointer; background:#111827; border:1px solid #374151; border-radius:6px; padding:5px 10px;">
                                        <input type="checkbox" name="prontera_spa_options[catalogo_beta_home_slides][<?php echo $idx; ?>][active]" value="1" <?php checked(!empty($slide['active'])); ?>> Activa
                                    </label>
                                    <button type="button" class="cb-delete-slide" title="Remover diapositiva rápidamente" style="background:#ef4444; color:#fff; border:none; border-radius:6px; padding:6px 12px; font-size:12px; font-weight:700; cursor:pointer; display:inline-flex; align-items:center; gap:4px;">🗑Remover</button>
                                </div>
                            </div>
                            <input type="hidden" name="prontera_spa_options[catalogo_beta_home_slides][<?php echo $idx; ?>][id]" value="<?php echo esc_attr($slide['id'] ?? ($idx + 1)); ?>">

                            <!-- Visual Banner 16:9 Live Preview Card -->
                            <div class="cb-slide-preview-card" style="background:#111827; border-radius:8px; border:1px solid #374151; padding:16px; margin-bottom:14px; text-align:center; position:relative; overflow:hidden; min-height:100px; display:flex; flex-direction:column; align-items:center; justify-content:center; gap:6px;">
                                <?php if (!empty($slide['badge'])): ?>
                                    <span style="position:relative; z-index:2; background:<?php echo esc_attr($slide['badge_color'] ?: '#3b82f6'); ?>; color:<?php echo esc_attr($slide['badge_text_color'] ?: '#fff'); ?>; font-size:9px; font-weight:700; padding:2px 8px; border-radius:4px; text-transform:uppercase;"><?php echo esc_html($slide['badge']); ?></span>
                                <?php endif; ?>
                                <h4 style="position:relative; z-index:2; margin:0; color:<?php echo esc_attr($slide['title_color'] ?: '#fff'); ?>; font-size:14px; font-weight: 600;"><?php echo esc_html($slide['title'] ?? 'TÍTULO DE BANNER'); ?></h4>
                                <?php if (!empty($slide['description'])): ?>
                                    <p style="position:relative; z-index:2; margin:0; color:#aaa; font-size:10px;"><?php echo esc_html($slide['description']); ?></p>
                                <?php endif; ?>
                                <?php if (!empty($slide['button_text'])): ?>
                                    <span style="position:relative; z-index:2; background:<?php echo esc_attr($slide['button_bg_color'] ?: '#2563eb'); ?>; color:<?php echo esc_attr($slide['button_text_color'] ?: '#fff'); ?>; font-size:10px; font-weight:700; padding:4px 12px; border-radius:6px; margin-top:4px; display:inline-block;"><?php echo esc_html($slide['button_text']); ?></span>
                                <?php endif; ?>
                            </div>

                            <!-- 🔮 SELECTOR DE TIPO DE FONDO Y MOTOR DE ANIMACIÓN -->
                            <div style="background:#111827; border:1px solid #374151; border-radius:6px; padding:12px; margin-bottom:14px;">
                                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:10px; flex-wrap:wrap; gap:8px;">
                                    <label style="font-size:12px; font-weight:700; color:#f9fafb; margin:0;">🔮 Tipo de Fondo para esta Diapositiva</label>
                                    <div style="display:flex; gap:6px;">
                                        <label style="font-size:11px; color:#ccc; display:flex; align-items:center; gap:4px; cursor:pointer; background:#1f2937; padding:4px 8px; border-radius:6px; border:1px solid #374151;">
                                            <input type="radio" name="prontera_spa_options[catalogo_beta_home_slides][<?php echo $idx; ?>][bg_mode]" value="image" <?php checked($sl_bg_mode === 'image'); ?>> Imagen
                                        </label>
                                        <label style="font-size:11px; color:#ccc; display:flex; align-items:center; gap:4px; cursor:pointer; background:#1f2937; padding:4px 8px; border-radius:6px; border:1px solid #374151;">
                                            <input type="radio" name="prontera_spa_options[catalogo_beta_home_slides][<?php echo $idx; ?>][bg_mode]" value="animated" <?php checked($sl_bg_mode === 'animated'); ?>> Animado Software
                                        </label>
                                        <label style="font-size:11px; color:#ccc; display:flex; align-items:center; gap:4px; cursor:pointer; background:#1f2937; padding:4px 8px; border-radius:6px; border:1px solid #374151;">
                                            <input type="radio" name="prontera_spa_options[catalogo_beta_home_slides][<?php echo $idx; ?>][bg_mode]" value="hybrid" <?php checked($sl_bg_mode === 'hybrid'); ?>> Híbrido
                                        </label>
                                    </div>
                                </div>

                                <div class="cb-admin-grid" style="grid-template-columns: repeat(auto-fill, minmax(180px, 1fr)); gap:10px;">
                                    <div class="cb-admin-field">
                                        <label>Motor de Animación Software</label>
                                        <select name="prontera_spa_options[catalogo_beta_home_slides][<?php echo $idx; ?>][animated_bg]">
                                            <?php foreach ($cb_anim_engines as $eng_k => $eng_v): ?>
                                                <option value="<?php echo esc_attr($eng_k); ?>" <?php selected($sl_anim_bg === $eng_k); ?>>
                                                    <?php echo esc_html($eng_v['name']); ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>

                                    <div class="cb-admin-field">
                                        <label>Color Glow Primario</label>
                                        <div class="cb-color-row" style="display:flex; gap:6px; align-items:center;">
                                            <input type="color" value="<?php echo esc_attr($sl_anim_c1 ?: '#3b82f6'); ?>" oninput="this.nextElementSibling.value=this.value;">
                                            <input type="text" class="cb-input-hex" name="prontera_spa_options[catalogo_beta_home_slides][<?php echo $idx; ?>][anim_color_1]" value="<?php echo esc_attr($sl_anim_c1); ?>" placeholder="#3b82f6" oninput="this.previousElementSibling.value=this.value;" style="width:85px; font-family:monospace; background:#1f2937; color:#fff; border:1px solid #374151; border-radius:6px; padding:5px 8px; font-size:11px;">
                                        </div>
                                    </div>

                                    <div class="cb-admin-field">
                                        <label>Color Glow Secundario</label>
                                        <div class="cb-color-row" style="display:flex; gap:6px; align-items:center;">
                                            <input type="color" value="<?php echo esc_attr($sl_anim_c2 ?: '#6366f1'); ?>" oninput="this.nextElementSibling.value=this.value;">
                                            <input type="text" class="cb-input-hex" name="prontera_spa_options[catalogo_beta_home_slides][<?php echo $idx; ?>][anim_color_2]" value="<?php echo esc_attr($sl_anim_c2); ?>" placeholder="#6366f1" oninput="this.previousElementSibling.value=this.value;" style="width:85px; font-family:monospace; background:#1f2937; color:#fff; border:1px solid #374151; border-radius:6px; padding:5px 8px; font-size:11px;">
                                        </div>
                                    </div>

                                    <div class="cb-admin-field">
                                        <label>Velocidad</label>
                                        <select name="prontera_spa_options[catalogo_beta_home_slides][<?php echo $idx; ?>][anim_speed]">
                                            <option value="slow" <?php selected($sl_anim_spd === 'slow'); ?>>🍃 Lenta (Suave)</option>
                                            <option value="normal" <?php selected($sl_anim_spd === 'normal'); ?>>Normal</option>
                                            <option value="fast" <?php selected($sl_anim_spd === 'fast'); ?>>Rápida</option>
                                        </select>
                                    </div>

                                    <div class="cb-admin-field" style="display:flex; align-items:flex-end; padding-bottom:4px;">
                                        <label style="display:flex; align-items:center; gap:6px; cursor:pointer; font-size:11px; color:#cbd5e1;">
                                            <input type="checkbox" name="prontera_spa_options[catalogo_beta_home_slides][<?php echo $idx; ?>][anim_mouse_glow]" value="1" <?php checked($sl_anim_mg); ?>>
                                            <span>Aura de cursor</span>
                                        </label>
                                    </div>
                                </div>
                            </div>

                            <div class="cb-admin-grid" style="grid-template-columns: repeat(auto-fill, minmax(200px, 1fr)); gap:12px;">
                                <div class="cb-admin-field">
                                    <label>Badge / Etiqueta Top</label>
                                    <input type="text" name="prontera_spa_options[catalogo_beta_home_slides][<?php echo $idx; ?>][badge]" value="<?php echo esc_attr($slide['badge'] ?? ''); ?>" placeholder="ej: NUEVA TEMPORADA (vacío = ocultar)">
                                </div>

                                <div class="cb-admin-field">
                                    <label>Forma / Estilo del Badge</label>
                                    <select name="prontera_spa_options[catalogo_beta_home_slides][<?php echo $idx; ?>][badge_style]">
                                        <option value="pill" <?php selected(($slide['badge_style'] ?? 'pill') === 'pill'); ?>>💊 Píldora Redondeada (Clásico)</option>
                                        <option value="square" <?php selected(($slide['badge_style'] ?? '') === 'square'); ?>>🔲 Rectángulo Suave (Recomendado Minimal)</option>
                                        <option value="sharp" <?php selected(($slide['badge_style'] ?? '') === 'sharp'); ?>>▪Caja Recta Minimalista (Recomendado Suizo)</option>
                                        <option value="glowing" <?php selected(($slide['badge_style'] ?? '') === 'glowing'); ?>>Resplandor Dorado</option>
                                        <option value="minimal" <?php selected(($slide['badge_style'] ?? '') === 'minimal'); ?>>🔤 Texto Limpio sin Fondo (Recomendado Editorial)</option>
                                        <option value="tag" <?php selected(($slide['badge_style'] ?? '') === 'tag'); ?>>🏷Etiqueta Recortada (Tag)</option>
                                    </select>
                                </div>

                                <div class="cb-admin-field">
                                    <label>Color Fondo Badge</label>
                                    <div class="cb-color-row" style="display:flex; gap:6px; align-items:center;">
                                        <input type="color" value="<?php echo esc_attr($slide['badge_color'] ?: '#3b82f6'); ?>" oninput="this.nextElementSibling.value=this.value;">
                                        <input type="text" class="cb-input-hex" name="prontera_spa_options[catalogo_beta_home_slides][<?php echo $idx; ?>][badge_color]" value="<?php echo esc_attr($slide['badge_color'] ?? ''); ?>" placeholder="Heredar global" oninput="this.previousElementSibling.value=this.value;" style="width:90px; font-family:monospace; background:#111827; color:#fff; border:1px solid #374151; border-radius:6px; padding:5px 8px; font-size:11px;">
                                    </div>
                                </div>

                                <div class="cb-admin-field">
                                    <label>Título Principal</label>
                                    <input type="text" class="cb-slide-title-input" name="prontera_spa_options[catalogo_beta_home_slides][<?php echo $idx; ?>][title]" value="<?php echo esc_attr($slide['title'] ?? ''); ?>" placeholder="ej: CAMPERAS DE CUERO">
                                </div>

                                <div class="cb-admin-field">
                                    <label>Color del Título</label>
                                    <div class="cb-color-row" style="display:flex; gap:6px; align-items:center;">
                                        <input type="color" value="<?php echo esc_attr($slide['title_color'] ?: '#ffffff'); ?>" oninput="this.nextElementSibling.value=this.value;">
                                        <input type="text" class="cb-input-hex" name="prontera_spa_options[catalogo_beta_home_slides][<?php echo $idx; ?>][title_color]" value="<?php echo esc_attr($slide['title_color'] ?? ''); ?>" placeholder="#ffffff" oninput="this.previousElementSibling.value=this.value;" style="width:90px; font-family:monospace; background:#111827; color:#fff; border:1px solid #374151; border-radius:6px; padding:5px 8px; font-size:11px;">
                                    </div>
                                </div>

                                <div class="cb-admin-field">
                                    <label>Texto del Botón CTA</label>
                                    <input type="text" name="prontera_spa_options[catalogo_beta_home_slides][<?php echo $idx; ?>][button_text]" value="<?php echo esc_attr($slide['button_text'] ?? ''); ?>" placeholder="ej: VER COLECCIÓN">
                                </div>

                                <div class="cb-admin-field">
                                    <label>Estilo del Botón CTA</label>
                                    <select name="prontera_spa_options[catalogo_beta_home_slides][<?php echo $idx; ?>][button_style]">
                                        <option value="pill" <?php selected(($slide['button_style'] ?? 'pill') === 'pill'); ?>>💊 Píldora Sólida</option>
                                        <option value="square" <?php selected(($slide['button_style'] ?? '') === 'square'); ?>>🔲 Rectángulo Moderno (Recomendado Minimal)</option>
                                        <option value="glass" <?php selected(($slide['button_style'] ?? '') === 'glass'); ?>>Botón Semi-transparente</option>
                                        <option value="outline" <?php selected(($slide['button_style'] ?? '') === 'outline'); ?>>🔲 Delimitado Outline (Recomendado Editorial)</option>
                                        <option value="accent" <?php selected(($slide['button_style'] ?? '') === 'accent'); ?>>🌟 Sólido Accent</option>
                                    </select>
                                </div>

                                <div class="cb-admin-field">
                                    <label>Fondo Botón CTA (Este slide)</label>
                                    <div class="cb-color-row" style="display:flex; gap:6px; align-items:center;">
                                        <input type="color" value="<?php echo esc_attr($slide['button_bg_color'] ?: '#ffffff'); ?>" oninput="this.nextElementSibling.value=this.value;">
                                        <input type="text" class="cb-input-hex" name="prontera_spa_options[catalogo_beta_home_slides][<?php echo $idx; ?>][button_bg_color]" value="<?php echo esc_attr($slide['button_bg_color'] ?? ''); ?>" placeholder="Heredar global" oninput="this.previousElementSibling.value=this.value;" style="width:90px; font-family:monospace; background:#111827; color:#fff; border:1px solid #374151; border-radius:6px; padding:5px 8px; font-size:11px;">
                                    </div>
                                </div>

                                <div class="cb-admin-field">
                                    <label>Texto Botón CTA (Este slide)</label>
                                    <div class="cb-color-row" style="display:flex; gap:6px; align-items:center;">
                                        <input type="color" value="<?php echo esc_attr($slide['button_text_color'] ?: '#000000'); ?>" oninput="this.nextElementSibling.value=this.value;">
                                        <input type="text" class="cb-input-hex" name="prontera_spa_options[catalogo_beta_home_slides][<?php echo $idx; ?>][button_text_color]" value="<?php echo esc_attr($slide['button_text_color'] ?? ''); ?>" placeholder="Heredar global" oninput="this.previousElementSibling.value=this.value;" style="width:90px; font-family:monospace; background:#111827; color:#fff; border:1px solid #374151; border-radius:6px; padding:5px 8px; font-size:11px;">
                                    </div>
                                </div>

                                <div class="cb-admin-field">
                                    <label>Fondo Botón Hover (Este slide)</label>
                                    <div class="cb-color-row" style="display:flex; gap:6px; align-items:center;">
                                        <input type="color" value="<?php echo esc_attr($slide['button_hover_bg'] ?: '#c9a84c'); ?>" oninput="this.nextElementSibling.value=this.value;">
                                        <input type="text" class="cb-input-hex" name="prontera_spa_options[catalogo_beta_home_slides][<?php echo $idx; ?>][button_hover_bg]" value="<?php echo esc_attr($slide['button_hover_bg'] ?? ''); ?>" placeholder="Heredar global" oninput="this.previousElementSibling.value=this.value;" style="width:90px; font-family:monospace; background:#111827; color:#fff; border:1px solid #374151; border-radius:6px; padding:5px 8px; font-size:11px;">
                                    </div>
                                </div>

                                <div class="cb-admin-field">
                                    <label>Texto Botón Hover (Este slide)</label>
                                    <div class="cb-color-row" style="display:flex; gap:6px; align-items:center;">
                                        <input type="color" value="<?php echo esc_attr($slide['button_hover_text'] ?: '#000000'); ?>" oninput="this.nextElementSibling.value=this.value;">
                                        <input type="text" class="cb-input-hex" name="prontera_spa_options[catalogo_beta_home_slides][<?php echo $idx; ?>][button_hover_text]" value="<?php echo esc_attr($slide['button_hover_text'] ?? ''); ?>" placeholder="Heredar global" oninput="this.previousElementSibling.value=this.value;" style="width:90px; font-family:monospace; background:#111827; color:#fff; border:1px solid #374151; border-radius:6px; padding:5px 8px; font-size:11px;">
                                    </div>
                                </div>

                                <div class="cb-admin-field">
                                    <label>Destino al hacer Click</label>
                                    <select name="prontera_spa_options[catalogo_beta_home_slides][<?php echo $idx; ?>][button_category]">
                                        <option value="all" <?php selected(($slide['button_category'] ?? 'all') === 'all'); ?>>🌟 Todas las Categorías (Inicio)</option>
                                        
                                        <?php if (!empty($all_cats)): ?>
                                        <optgroup label="Categorías de Productos (WooCommerce)">
                                            <?php foreach ($all_cats as $cat_item): ?>
                                                <option value="<?php echo esc_attr($cat_item->slug); ?>" <?php selected(($slide['button_category'] ?? '') === $cat_item->slug); ?>>
                                                    Categoría: <?php echo esc_html($cat_item->name); ?> (<?php echo esc_html($cat_item->slug); ?>)
                                                </option>
                                            <?php endforeach; ?>
                                        </optgroup>
                                        <?php endif; ?>

                                        <?php if (!empty($page_nav_items)): ?>
                                        <optgroup label="📄 Páginas y Módulos del Header">
                                            <?php foreach ($page_nav_items as $nav_item): ?>
                                                <option value="<?php echo esc_attr($nav_item->slug); ?>" <?php selected(($slide['button_category'] ?? '') === $nav_item->slug); ?>>
                                                    Página/Módulo: <?php echo esc_html($nav_item->custom_label ?? $nav_item->name); ?> (<?php echo esc_html($nav_item->slug); ?>)
                                                </option>
                                            <?php endforeach; ?>
                                        </optgroup>
                                        <?php endif; ?>
                                    </select>
                                </div>

                                <div class="cb-admin-field" style="grid-column: span 2;">
                                    <label>URL Imagen Desktop (Modo Imagen / Híbrido)</label>
                                    <div style="display:flex; gap:8px;">
                                        <input type="text" class="cb-slide-img-dt" name="prontera_spa_options[catalogo_beta_home_slides][<?php echo $idx; ?>][image_desktop]" value="<?php echo esc_attr($slide['image_desktop'] ?? ''); ?>" placeholder="https://..." onchange="if(typeof updateCBPreview==='function')updateCBPreview()">
                                        <button type="button" class="cb-pick-media-dt" style="background:#374151; color:#fff; border:1px solid #4b5563; border-radius:6px; padding:6px 12px; font-size:12px; font-weight:700; cursor:pointer; flex-shrink:0;">Medios</button>
                                    </div>
                                </div>

                                <div class="cb-admin-field" style="grid-column: span 2;">
                                    <label>URL Imagen Móvil (Opcional)</label>
                                    <div style="display:flex; gap:8px;">
                                        <input type="text" class="cb-slide-img-mb" name="prontera_spa_options[catalogo_beta_home_slides][<?php echo $idx; ?>][image_mobile]" value="<?php echo esc_attr($slide['image_mobile'] ?? ''); ?>" placeholder="https://..." onchange="if(typeof updateCBPreview==='function')updateCBPreview()">
                                        <button type="button" class="cb-pick-media-mb" style="background:#374151; color:#fff; border:1px solid #4b5563; border-radius:6px; padding:6px 12px; font-size:12px; font-weight:700; cursor:pointer; flex-shrink:0;">Medios</button>
                                    </div>
                                </div>

                                <div class="cb-admin-field" style="grid-column: span 2;">
                                    <label>Descripción / Bajada</label>
                                    <input type="text" name="prontera_spa_options[catalogo_beta_home_slides][<?php echo $idx; ?>][description]" value="<?php echo esc_attr($slide['description'] ?? ''); ?>" placeholder="Descripción corta del banner...">
                                </div>

                                <div class="cb-admin-field">
                                    <label>Oscuridad Gradiente (%)</label>
                                    <input type="number" min="0" max="100" name="prontera_spa_options[catalogo_beta_home_slides][<?php echo $idx; ?>][overlay_darkness]" value="<?php echo esc_attr($slide['overlay_darkness'] ?? 50); ?>">
                                </div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>

                    <div style="margin-top:16px; display:flex; flex-wrap:wrap; gap:12px; align-items:center;">
                        <button type="button" class="cb-quick-add-slide" style="background:#1e293b; color:#00d4aa; border:1px dashed #00d4aa; border-radius:8px; padding:10px 20px; font-weight:700; font-size:13px; cursor:pointer;">
                            ➕ Agregar Diapositiva Vacía
                        </button>
                    </div>
                </div>

                <template id="cb-blank-slide-template">
                    <div class="cb-slide-item-card" style="background:#0b0b16; border:1px solid #282844; border-radius:10px; padding:16px; position:relative;">
                        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:12px; border-bottom:1px solid rgba(255,255,255,0.06); padding-bottom:8px;">
                            <div style="display:flex; align-items:center; gap:10px;">
                                <span class="drag-handle" style="cursor:grab; font-size:18px; color:#00d4aa; user-select:none;" title="Arrastrar para reordenar">⣿</span>
                                <div class="cb-slide-thumb-box" style="width:42px; height:42px; border-radius:8px; background:#14162a; border:1px solid rgba(255,255,255,0.15); overflow:hidden; display:flex; align-items:center; justify-content:center; flex-shrink:0;">
                                    <span class="cb-slide-thumb-ph" style="font-size:18px;">🔮</span>
                                </div>
                                <strong style="color:#00d4aa; font-size:13px;">Diapositiva #<span class="cb-slide-index">1</span></strong>
                            </div>
                            <div style="display:flex; align-items:center; gap:8px;">
                                <div style="display:flex; background:#14162a; border:1px solid rgba(255,255,255,0.15); border-radius:6px; overflow:hidden;">
                                    <button type="button" class="cb-move-up" title="Subir diapositiva" style="background:transparent; color:#00d4aa; border:none; border-right:1px solid rgba(255,255,255,0.1); padding:6px 10px; cursor:pointer; font-size:13px; font-weight:700;">⬆</button>
                                    <button type="button" class="cb-move-down" title="Bajar diapositiva" style="background:transparent; color:#00d4aa; border:none; padding:6px 10px; cursor:pointer; font-size:13px; font-weight:700;">⬇</button>
                                </div>
                                <label style="display:flex; align-items:center; gap:6px; font-size:12px; color:#ccc; cursor:pointer; background:#14162a; border:1px solid rgba(255,255,255,0.15); border-radius:6px; padding:5px 10px;">
                                    <input type="checkbox" name="prontera_spa_options[catalogo_beta_home_slides][0][active]" value="1" checked> Activa
                                </label>
                                <button type="button" class="cb-delete-slide" title="Remover diapositiva rápidamente" style="background:#ef4444; color:#fff; border:none; border-radius:6px; padding:6px 12px; font-size:12px; font-weight:700; cursor:pointer; display:inline-flex; align-items:center; gap:4px;">🗑Remover</button>
                            </div>
                        </div>
                        <input type="hidden" name="prontera_spa_options[catalogo_beta_home_slides][0][id]" value="1">

                        <!-- Visual Banner 16:9 Live Preview Card -->
                        <div class="cb-slide-preview-card" style="background:linear-gradient(135deg, #101124 0%, #06070d 100%); border-radius:8px; border:1px solid rgba(0,212,170,0.3); padding:16px; margin-bottom:14px; text-align:center; position:relative; overflow:hidden; min-height:100px; display:flex; flex-direction:column; align-items:center; justify-content:center; gap:6px;">
                            <div class="cb-slide-card-glow-layer" style="position:absolute; inset:0; background:radial-gradient(circle at 30% 40%, rgba(0,212,170,0.25), transparent 60%), radial-gradient(circle at 70% 60%, rgba(59,130,246,0.2), transparent 60%); pointer-events:none;"></div>
                            <span style="position:relative; z-index:2; background:#00d4aa; color:#000; font-size:9px; font-weight: 600; padding:2px 8px; border-radius:10px; text-transform:uppercase;">NUEVO</span>
                            <h4 style="position:relative; z-index:2; margin:0; color:#fff; font-size:14px; font-weight: 600;">NUEVO BANNER</h4>
                            <span style="position:relative; z-index:2; background:#00d4aa; color:#000; font-size:10px; font-weight: 600; padding:4px 12px; border-radius:12px; margin-top:4px; display:inline-block;">VER COLECCIÓN</span>
                        </div>

                        <!-- 🔮 SELECTOR DE TIPO DE FONDO Y MOTOR DE ANIMACIÓN -->
                        <div style="background:#14162a; border:1px solid #282844; border-radius:8px; padding:12px; margin-bottom:14px;">
                            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:10px; flex-wrap:wrap; gap:8px;">
                                <label style="font-size:12px; font-weight:700; color:#00d4aa; margin:0;">🔮 Tipo de Fondo para esta Diapositiva</label>
                                <div style="display:flex; gap:6px;">
                                    <label style="font-size:11px; color:#ccc; display:flex; align-items:center; gap:4px; cursor:pointer; background:#0b0b16; padding:4px 8px; border-radius:6px; border:1px solid #333;">
                                        <input type="radio" name="prontera_spa_options[catalogo_beta_home_slides][0][bg_mode]" value="image"> Imagen
                                    </label>
                                    <label style="font-size:11px; color:#ccc; display:flex; align-items:center; gap:4px; cursor:pointer; background:#0b0b16; padding:4px 8px; border-radius:6px; border:1px solid #333;">
                                        <input type="radio" name="prontera_spa_options[catalogo_beta_home_slides][0][bg_mode]" value="animated" checked> Animado Software
                                    </label>
                                    <label style="font-size:11px; color:#ccc; display:flex; align-items:center; gap:4px; cursor:pointer; background:#0b0b16; padding:4px 8px; border-radius:6px; border:1px solid #333;">
                                        <input type="radio" name="prontera_spa_options[catalogo_beta_home_slides][0][bg_mode]" value="hybrid"> Híbrido
                                    </label>
                                </div>
                            </div>

                            <div class="cb-admin-grid" style="grid-template-columns: repeat(auto-fill, minmax(180px, 1fr)); gap:10px;">
                                <div class="cb-admin-field">
                                    <label>Motor de Animación Software</label>
                                    <select name="prontera_spa_options[catalogo_beta_home_slides][0][animated_bg]">
                                        <?php foreach ($cb_anim_engines as $eng_k => $eng_v): ?>
                                            <option value="<?php echo esc_attr($eng_k); ?>"><?php echo esc_html($eng_v['name']); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>

                                <div class="cb-admin-field">
                                    <label>Color Glow Primario</label>
                                    <div class="cb-color-row" style="display:flex; gap:6px; align-items:center;">
                                        <input type="color" value="#00d4aa" oninput="this.nextElementSibling.value=this.value;">
                                        <input type="text" class="cb-input-hex" name="prontera_spa_options[catalogo_beta_home_slides][0][anim_color_1]" value="#00d4aa" placeholder="#00d4aa" oninput="this.previousElementSibling.value=this.value;" style="width:85px; font-family:monospace; background:#0b0b16; color:#fff; border:1px solid #333; border-radius:6px; padding:5px 8px; font-size:11px;">
                                    </div>
                                </div>

                                <div class="cb-admin-field">
                                    <label>Color Glow Secundario</label>
                                    <div class="cb-color-row" style="display:flex; gap:6px; align-items:center;">
                                        <input type="color" value="#3b82f6" oninput="this.nextElementSibling.value=this.value;">
                                        <input type="text" class="cb-input-hex" name="prontera_spa_options[catalogo_beta_home_slides][0][anim_color_2]" value="#3b82f6" placeholder="#3b82f6" oninput="this.previousElementSibling.value=this.value;" style="width:85px; font-family:monospace; background:#0b0b16; color:#fff; border:1px solid #333; border-radius:6px; padding:5px 8px; font-size:11px;">
                                    </div>
                                </div>

                                <div class="cb-admin-field">
                                    <label>Velocidad</label>
                                    <select name="prontera_spa_options[catalogo_beta_home_slides][0][anim_speed]">
                                        <option value="slow">🍃 Lenta (Suave)</option>
                                        <option value="normal" selected>Normal</option>
                                        <option value="fast">Rápida</option>
                                    </select>
                                </div>

                                <div class="cb-admin-field" style="display:flex; align-items:flex-end; padding-bottom:4px;">
                                    <label style="display:flex; align-items:center; gap:6px; cursor:pointer; font-size:11px; color:#cbd5e1;">
                                        <input type="checkbox" name="prontera_spa_options[catalogo_beta_home_slides][0][anim_mouse_glow]" value="1" checked>
                                        <span>Aura de cursor</span>
                                    </label>
                                </div>
                            </div>
                        </div>

                        <div class="cb-admin-grid" style="grid-template-columns: repeat(auto-fill, minmax(200px, 1fr)); gap:12px;">
                            <div class="cb-admin-field">
                                <label>Badge / Etiqueta Top</label>
                                <input type="text" name="prontera_spa_options[catalogo_beta_home_slides][0][badge]" value="" placeholder="ej: NUEVA TEMPORADA (vacío = ocultar)">
                            </div>

                            <div class="cb-admin-field">
                                <label>Forma / Estilo del Badge</label>
                                <select name="prontera_spa_options[catalogo_beta_home_slides][0][badge_style]">
                                    <option value="pill">💊 Píldora Redondeada (Clásico)</option>
                                    <option value="square">🔲 Rectángulo Suave</option>
                                    <option value="sharp">▪Caja Recta Minimalista</option>
                                    <option value="glowing">Resplandor Dorado</option>
                                    <option value="minimal">🔤 Texto Limpio sin Fondo</option>
                                    <option value="tag">🏷Etiqueta Recortada (Tag)</option>
                                </select>
                            </div>

                            <div class="cb-admin-field">
                                <label>Color Fondo Badge</label>
                                <div class="cb-color-row" style="display:flex; gap:6px; align-items:center;">
                                    <input type="color" value="#3b82f6" oninput="this.nextElementSibling.value=this.value;">
                                    <input type="text" class="cb-input-hex" name="prontera_spa_options[catalogo_beta_home_slides][0][badge_color]" value="" placeholder="Heredar global" oninput="this.previousElementSibling.value=this.value;" style="width:90px; font-family:monospace; background:#111827; color:#fff; border:1px solid #374151; border-radius:6px; padding:5px 8px; font-size:11px;">
                                </div>
                            </div>

                            <div class="cb-admin-field">
                                <label>Título Principal</label>
                                <input type="text" class="cb-slide-title-input" name="prontera_spa_options[catalogo_beta_home_slides][0][title]" value="" placeholder="ej: NUEVO BANNER">
                            </div>

                            <div class="cb-admin-field">
                                <label>Color del Título</label>
                                <div class="cb-color-row" style="display:flex; gap:6px; align-items:center;">
                                    <input type="color" value="#ffffff" oninput="this.nextElementSibling.value=this.value;">
                                    <input type="text" class="cb-input-hex" name="prontera_spa_options[catalogo_beta_home_slides][0][title_color]" value="" placeholder="#ffffff" oninput="this.previousElementSibling.value=this.value;" style="width:90px; font-family:monospace; background:#111827; color:#fff; border:1px solid #374151; border-radius:6px; padding:5px 8px; font-size:11px;">
                                </div>
                            </div>

                            <div class="cb-admin-field">
                                <label>Texto del Botón CTA</label>
                                <input type="text" name="prontera_spa_options[catalogo_beta_home_slides][0][button_text]" value="VER COLECCIÓN" placeholder="ej: VER COLECCIÓN">
                            </div>

                            <div class="cb-admin-field">
                                <label>Estilo del Botón CTA</label>
                                <select name="prontera_spa_options[catalogo_beta_home_slides][0][button_style]">
                                    <option value="pill">💊 Píldora Sólida</option>
                                    <option value="square">🔲 Rectángulo Moderno</option>
                                    <option value="glass">Semi-transparente</option>
                                    <option value="outline">🔲 Delimitado Outline</option>
                                    <option value="accent">🌟 Sólido Accent</option>
                                </select>
                            </div>

                            <div class="cb-admin-field">
                                <label>Fondo Botón CTA (Este slide)</label>
                                <div class="cb-color-row" style="display:flex; gap:6px; align-items:center;">
                                    <input type="color" value="#ffffff" oninput="this.nextElementSibling.value=this.value;">
                                    <input type="text" class="cb-input-hex" name="prontera_spa_options[catalogo_beta_home_slides][0][button_bg_color]" value="" placeholder="Heredar global" oninput="this.previousElementSibling.value=this.value;" style="width:90px; font-family:monospace; background:#111827; color:#fff; border:1px solid #374151; border-radius:6px; padding:5px 8px; font-size:11px;">
                                </div>
                            </div>

                            <div class="cb-admin-field">
                                <label>Texto Botón CTA (Este slide)</label>
                                <div class="cb-color-row" style="display:flex; gap:6px; align-items:center;">
                                    <input type="color" value="#000000" oninput="this.nextElementSibling.value=this.value;">
                                    <input type="text" class="cb-input-hex" name="prontera_spa_options[catalogo_beta_home_slides][0][button_text_color]" value="" placeholder="Heredar global" oninput="this.previousElementSibling.value=this.value;" style="width:90px; font-family:monospace; background:#111827; color:#fff; border:1px solid #374151; border-radius:6px; padding:5px 8px; font-size:11px;">
                                </div>
                            </div>

                            <div class="cb-admin-field">
                                <label>Fondo Botón Hover (Este slide)</label>
                                <div class="cb-color-row" style="display:flex; gap:6px; align-items:center;">
                                    <input type="color" value="#c9a84c" oninput="this.nextElementSibling.value=this.value;">
                                    <input type="text" class="cb-input-hex" name="prontera_spa_options[catalogo_beta_home_slides][0][button_hover_bg]" value="" placeholder="Heredar global" oninput="this.previousElementSibling.value=this.value;" style="width:90px; font-family:monospace; background:#111827; color:#fff; border:1px solid #374151; border-radius:6px; padding:5px 8px; font-size:11px;">
                                </div>
                            </div>

                            <div class="cb-admin-field">
                                <label>Texto Botón Hover (Este slide)</label>
                                <div class="cb-color-row" style="display:flex; gap:6px; align-items:center;">
                                    <input type="color" value="#000000" oninput="this.nextElementSibling.value=this.value;">
                                    <input type="text" class="cb-input-hex" name="prontera_spa_options[catalogo_beta_home_slides][0][button_hover_text]" value="" placeholder="Heredar global" oninput="this.previousElementSibling.value=this.value;" style="width:90px; font-family:monospace; background:#111827; color:#fff; border:1px solid #374151; border-radius:6px; padding:5px 8px; font-size:11px;">
                                </div>
                            </div>

                            <div class="cb-admin-field">
                                <label>Destino al hacer Click</label>
                                <select name="prontera_spa_options[catalogo_beta_home_slides][0][button_category]">
                                    <option value="all">🌟 Todas las Categorías (Inicio)</option>
                                    <?php if (!empty($all_cats)): ?>
                                    <optgroup label="Categorías de Productos (WooCommerce)">
                                        <?php foreach ($all_cats as $cat_item): ?>
                                            <option value="<?php echo esc_attr($cat_item->slug); ?>">Categoría: <?php echo esc_html($cat_item->name); ?> (<?php echo esc_html($cat_item->slug); ?>)</option>
                                        <?php endforeach; ?>
                                    </optgroup>
                                    <?php endif; ?>

                                    <?php 
                                    if (!empty($page_nav_items)):
                                    ?>
                                    <optgroup label="📄 Páginas y Módulos del Header">
                                        <?php foreach ($page_nav_items as $nav_item): ?>
                                            <option value="<?php echo esc_attr($nav_item->slug); ?>">Página/Módulo: <?php echo esc_html($nav_item->custom_label ?? $nav_item->name); ?> (<?php echo esc_html($nav_item->slug); ?>)</option>
                                        <?php endforeach; ?>
                                    </optgroup>
                                    <?php endif; ?>
                                </select>
                            </div>

                            <div class="cb-admin-field" style="grid-column: span 2;">
                                <label>URL Imagen Desktop (Modo Imagen / Híbrido)</label>
                                <div style="display:flex; gap:8px;">
                                    <input type="text" class="cb-slide-img-dt" name="prontera_spa_options[catalogo_beta_home_slides][0][image_desktop]" value="" placeholder="https://..." onchange="if(typeof updateCBPreview==='function')updateCBPreview()">
                                    <button type="button" class="cb-pick-media-dt" style="background:#374151; color:#fff; border:1px solid #4b5563; border-radius:6px; padding:6px 12px; font-size:12px; font-weight:700; cursor:pointer; flex-shrink:0;">Medios</button>
                                </div>
                            </div>

                            <div class="cb-admin-field" style="grid-column: span 2;">
                                <label>URL Imagen Móvil (Opcional)</label>
                                <div style="display:flex; gap:8px;">
                                    <input type="text" class="cb-slide-img-mb" name="prontera_spa_options[catalogo_beta_home_slides][0][image_mobile]" value="" placeholder="https://..." onchange="if(typeof updateCBPreview==='function')updateCBPreview()">
                                    <button type="button" class="cb-pick-media-mb" style="background:#374151; color:#fff; border:1px solid #4b5563; border-radius:6px; padding:6px 12px; font-size:12px; font-weight:700; cursor:pointer; flex-shrink:0;">Medios</button>
                                </div>
                            </div>

                            <div class="cb-admin-field" style="grid-column: span 2;">
                                <label>Descripción / Bajada</label>
                                <input type="text" name="prontera_spa_options[catalogo_beta_home_slides][0][description]" value="" placeholder="Descripción corta del banner...">
                            </div>

                            <div class="cb-admin-field">
                                <label>Oscuridad Gradiente (%)</label>
                                <input type="number" min="0" max="100" name="prontera_spa_options[catalogo_beta_home_slides][0][overlay_darkness]" value="50">
                            </div>
                        </div>
                    </div>
                </template>

                <script>
                (function() {
                    var container = document.getElementById('cb-slides-editor');
                    if (!container) return;

                    function openWPMediaPicker(title, multiple, callback) {
                        if (typeof wp !== 'undefined' && wp.media) {
                            try {
                                var frame = wp.media({
                                    title: title || 'Seleccionar Imagen',
                                    button: { text: 'Usar imagen seleccionada' },
                                    multiple: !!multiple
                                });
                                frame.on('select', function() {
                                    var selection = frame.state().get('selection');
                                    if (multiple) {
                                        var items = selection.map(function(att) { return att.toJSON(); });
                                        callback(items);
                                    } else {
                                        var item = selection.first().toJSON();
                                        callback([item]);
                                    }
                                });
                                frame.open();
                                return;
                            } catch (err) {
                                console.warn('wp.media frame error, falling back to prompt:', err);
                            }
                        }
                        var url = prompt('Ingresá la URL de la imagen:');
                        if (url && url.trim() !== '') {
                            callback([{ url: url.trim(), title: '' }]);
                        }
                    }

                    function updateCardThumb(card) {
                        var dtInp = card.querySelector('.cb-slide-img-dt');
                        var thumbBox = card.querySelector('.cb-slide-thumb-box');
                        if (!dtInp || !thumbBox) return;
                        var url = dtInp.value.trim();
                        if (url) {
                            thumbBox.innerHTML = '<img src="' + url + '" class="cb-slide-thumb-img" style="width:100%; height:100%; object-fit:cover;" onerror="this.style.display=\'none\'">';
                        } else {
                            thumbBox.innerHTML = '<span class="cb-slide-thumb-ph" style="font-size:18px;">🔮</span>';
                        }
                    }

                    function reindex() {
                        var cards = container.querySelectorAll('.cb-slide-item-card');
                        cards.forEach(function(card, idx) {
                            var num = card.querySelector('.cb-slide-index');
                            if (num) num.textContent = idx + 1;
                            var inputs = card.querySelectorAll('input, select');
                            inputs.forEach(function(inp) {
                                var name = inp.getAttribute('name');
                                if (name) {
                                    inp.setAttribute('name', name.replace(/(koux_wc_sync_options|prontera_spa_options)\[catalogo_beta_home_slides\]\[\d+\]/, 'prontera_spa_options[catalogo_beta_home_slides][' + idx + ']'));
                                }
                            });
                            updateCardThumb(card);
                        });
                        if (typeof updateCBPreview === 'function') updateCBPreview();
                    }

                    function addBlankSlide(defaultUrl, defaultTitle) {
                        var template = document.getElementById('cb-blank-slide-template');
                        var tempDiv = document.createElement('div');
                        if (template) {
                            tempDiv.innerHTML = template.innerHTML;
                        } else {
                            var firstCard = container.querySelector('.cb-slide-item-card');
                            if (firstCard) {
                                tempDiv.appendChild(firstCard.cloneNode(true));
                            }
                        }
                        var newCard = tempDiv.firstElementChild;
                        if (!newCard) return;

                        if (defaultUrl) {
                            var dtInp = newCard.querySelector('.cb-slide-img-dt');
                            var mbInp = newCard.querySelector('.cb-slide-img-mb');
                            if (dtInp) dtInp.value = defaultUrl;
                            if (mbInp) mbInp.value = defaultUrl;
                        }
                        if (defaultTitle) {
                            var titleInp = newCard.querySelector('.cb-slide-title-input');
                            if (titleInp) titleInp.value = defaultTitle;
                        }

                        container.appendChild(newCard);
                        reindex();
                    }

                    document.addEventListener('click', function(e) {
                        var btn = e.target.closest('button');
                        if (!btn) return;

                        if (btn.classList.contains('cb-pick-media-generic')) {
                            var field = btn.closest('.cb-admin-field');
                            var inp = field ? field.querySelector('input[type="text"]') : null;
                            openWPMediaPicker('Seleccionar Imagen para Portada', false, function(items) {
                                if (items && items.length > 0 && inp) {
                                    inp.value = items[0].url;
                                }
                            });
                        } else if (btn.classList.contains('cb-pick-media-dt')) {
                            var card = btn.closest('.cb-slide-item-card');
                            if (!card) return;
                            openWPMediaPicker('Seleccionar Imagen Desktop para Diapositiva', false, function(items) {
                                if (items && items.length > 0) {
                                    var att = items[0];
                                    var dtInp = card.querySelector('.cb-slide-img-dt');
                                    var mbInp = card.querySelector('.cb-slide-img-mb');
                                    var titleInp = card.querySelector('.cb-slide-title-input');
                                    if (dtInp) dtInp.value = att.url;
                                    if (mbInp && !mbInp.value) mbInp.value = att.url;
                                    if (titleInp && !titleInp.value && att.title) titleInp.value = att.title;
                                    updateCardThumb(card);
                                    if (typeof updateCBPreview === 'function') updateCBPreview();
                                }
                            });
                        } else if (btn.classList.contains('cb-pick-media-mb')) {
                            var card = btn.closest('.cb-slide-item-card');
                            if (!card) return;
                            openWPMediaPicker('Seleccionar Imagen Móvil para Diapositiva', false, function(items) {
                                if (items && items.length > 0) {
                                    var att = items[0];
                                    var mbInp = card.querySelector('.cb-slide-img-mb');
                                    if (mbInp) mbInp.value = att.url;
                                    updateCardThumb(card);
                                    if (typeof updateCBPreview === 'function') updateCBPreview();
                                }
                            });
                        } else if (btn.id === 'cb-batch-media-slides') {
                            openWPMediaPicker('Elegir / Cargar Múltiples Diapositivas para Portada', true, function(items) {
                                if (items && items.length > 0) {
                                    items.forEach(function(att) {
                                        addBlankSlide(att.url, att.title || att.filename || '');
                                    });
                                }
                            });
                        } else if (btn.classList.contains('cb-quick-add-slide')) {
                            addBlankSlide();
                        } else if (btn.classList.contains('cb-delete-slide')) {
                            var card = btn.closest('.cb-slide-item-card');
                            if (card && confirm('¿Remover esta diapositiva de la lista?')) {
                                card.remove();
                                reindex();
                            }
                        } else if (btn.classList.contains('cb-move-up')) {
                            var card = btn.closest('.cb-slide-item-card');
                            if (card && card.previousElementSibling) {
                                container.insertBefore(card, card.previousElementSibling);
                                reindex();
                            }
                        } else if (btn.classList.contains('cb-move-down')) {
                            var card = btn.closest('.cb-slide-item-card');
                            if (card && card.nextElementSibling) {
                                container.insertBefore(card.nextElementSibling, card);
                                reindex();
                            }
                        }
                    });

                    container.addEventListener('input', function(e) {
                        if (e.target.classList.contains('cb-slide-img-dt')) {
                            var card = e.target.closest('.cb-slide-item-card');
                            if (card) updateCardThumb(card);
                        }
                    });

                    reindex();
                })();
                </script>

                <!-- ═══════════════════════════════════════════════════════════
                     SECCIÓN 10: Contacto, WhatsApp & Ubicación del Local (Bottom Drawer)
                ═══════════════════════════════════════════════════════════ -->
                <div id="sec-footer-contact" class="cb-admin-section<?php echo (!$is_sec_visible('footer', 'contact')) ? ' hidden-by-filter' : ''; ?>" data-category="footer" data-subtab="contact">
                    <h3>
                        <span>Contacto, WhatsApp y ubicación del local</span>
                        <?php echo Prontera_Admin_UI::scope_badge('both'); ?>
                    </h3>
                    <p style="color:#aaa; font-size:12px; margin-bottom:16px;">
                        Configurá la ventana desplegable inferior (Bottom Sheet Modal) que integra el botón flotante con WhatsApp, información del Showroom, mapa embebido de Google Maps y horarios de atención en vivo.
                    </p>

                    <div style="display:flex; flex-wrap:wrap; gap:20px; margin-bottom:20px;">
                        <div class="cb-toggle-row">
                            <label class="cb-toggle">
                                <input type="checkbox" name="prontera_spa_options[catalogo_beta_contact_drawer_enabled]" value="1" <?php checked(!empty($d['catalogo_beta_contact_drawer_enabled'])); ?>>
                                <span class="cb-toggle-slider"></span>
                            </label>
                            <span class="cb-toggle-label">Activar Drawer Inferior de Contacto & Local</span>
                        </div>
                        <div class="cb-toggle-row">
                            <label class="cb-toggle">
                                <input type="checkbox" name="prontera_spa_options[catalogo_beta_contact_scroll_trigger]" value="1" <?php checked(!empty($d['catalogo_beta_contact_scroll_trigger'])); ?>>
                                <span class="cb-toggle-slider"></span>
                            </label>
                            <span class="cb-toggle-label">Desplegar automáticamente al scrollear al fondo de la página</span>
                        </div>
                    </div>

                    <div class="cb-admin-grid">
                        <div class="cb-admin-field">
                            <label>Nombre del Local / Showroom</label>
                            <input type="text" name="prontera_spa_options[catalogo_beta_store_name]"
                                   value="<?php echo esc_attr(!empty($d['catalogo_beta_store_name']) && $d['catalogo_beta_store_name'] !== 'Showroom Oficial KOUX' ? $d['catalogo_beta_store_name'] : 'Tienda Koux en Ciudad de Buenos Aires'); ?>">
                        </div>

                        <div class="cb-admin-field">
                            <label>Número de WhatsApp (con código de país)</label>
                            <input type="text" name="prontera_spa_options[catalogo_beta_whatsapp_phone]"
                                   value="<?php echo esc_attr($d['catalogo_beta_whatsapp_phone'] ?? '5491123977082'); ?>" placeholder="5491123977082">
                        </div>

                        <div class="cb-admin-field" style="grid-column: span 2;">
                            <label>Dirección Física del Local</label>
                            <input type="text" name="prontera_spa_options[catalogo_beta_store_address]"
                                   value="<?php echo esc_attr($d['catalogo_beta_store_address'] ?? 'Malabia 15, Villa Crespo, C.A.B.A., C1414DLA'); ?>">
                        </div>

                        <div class="cb-admin-field" style="grid-column: span 2;">
                            <label>Horarios de Atención</label>
                            <input type="text" name="prontera_spa_options[catalogo_beta_store_hours]"
                                   value="<?php echo esc_attr($d['catalogo_beta_store_hours'] ?? 'Lun a Vie: 10:00 a 19:00 hs | Sáb: 10:00 a 14:00 hs'); ?>">
                        </div>

                        <div class="cb-admin-field">
                            <label>Teléfono de Contacto Directo</label>
                            <input type="text" name="prontera_spa_options[catalogo_beta_store_phone]"
                                   value="<?php echo esc_attr(!empty($d['catalogo_beta_store_phone']) && strpos($d['catalogo_beta_store_phone'], '4857-2351') === false ? $d['catalogo_beta_store_phone'] : '(+54) 9 11 2397 7082'); ?>">
                        </div>

                        <div class="cb-admin-field">
                            <label>Correo Electrónico</label>
                            <input type="email" name="prontera_spa_options[catalogo_beta_store_email]"
                                   value="<?php echo esc_attr($d['catalogo_beta_store_email'] ?? 'cueros@koux.com.ar'); ?>">
                        </div>

                        <div class="cb-admin-field" style="grid-column: span 2;">
                            <label>Búsqueda para Google Maps (Dirección o Coordenadas)</label>
                            <input type="text" name="prontera_spa_options[catalogo_beta_store_maps_query]"
                                   value="<?php echo esc_attr($d['catalogo_beta_store_maps_query'] ?? 'Malabia 15, Villa Crespo, Buenos Aires'); ?>">
                        </div>

                        <div class="cb-admin-field" style="grid-column: span 2;">
                            <label>URL Foto del Showroom / Local</label>
                            <input type="text" name="prontera_spa_options[catalogo_beta_store_photo]"
                                   value="<?php echo esc_attr($d['catalogo_beta_store_photo'] ?? ''); ?>" placeholder="https://koux.com.ar/wp-content/uploads/...">
                        </div>

                        <div class="cb-admin-field" style="grid-column: span 2;">
                            <label>Mensaje Predeterminado de WhatsApp</label>
                            <textarea name="prontera_spa_options[catalogo_beta_whatsapp_default_msg]" rows="2" style="width:100%; background:#111827; color:#fff; border:1px solid #374151; border-radius:6px; padding:8px;"><?php echo esc_textarea($d['catalogo_beta_whatsapp_default_msg'] ?? '¡Hola KOUX! Quisiera hacer una consulta...'); ?></textarea>
                        </div>

                        <div style="grid-column: 1 / -1; margin-top: 8px;">
                            <?php
                            echo Prontera_Admin_UI::render_visual_select([
                                'name'  => 'prontera_spa_options[catalogo_beta_status_badge_style]',
                                'value' => $d['catalogo_beta_status_badge_style'] ?? 'pill',
                                'cols'  => 5,
                                'label' => 'Estilo del indicador de estado (Abierto / Cerrado)',
                                'options' => [
                                    'pill'    => ['title' => 'Píldora', 'preview' => '<span style="padding:3px 10px;border-radius:999px;background:rgba(52,211,153,0.14);border:1px solid rgba(52,211,153,0.35);color:#34d399;font-size:10px;">Abierto</span>'],
                                    'square'  => ['title' => 'Rectangular', 'preview' => '<span style="padding:3px 9px;border-radius:4px;background:#232325;border:1px solid rgba(237,237,237,0.14);color:#ededed;font-size:10px;">Abierto</span>'],
                                    'minimal' => ['title' => 'Texto limpio', 'preview' => '<span style="color:#ededed;font-size:10.5px;display:inline-flex;align-items:center;gap:5px;"><span style="width:6px;height:6px;border-radius:50%;background:#34d399;"></span>Abierto</span>'],
                                    'glass'   => ['title' => 'Translúcido', 'preview' => '<span style="padding:3px 9px;border-radius:6px;background:rgba(255,255,255,0.08);border:1px solid rgba(255,255,255,0.16);color:#ededed;font-size:10px;">Abierto</span>'],
                                    'glowing' => ['title' => 'Acento sólido', 'preview' => '<span style="padding:3px 9px;border-radius:6px;background:#ededed;color:#0f0f10;font-size:10px;font-weight:500;">Abierto</span>'],
                                ],
                            ]);
                            ?>
                        </div>

                        <div class="cb-admin-field">
                            <label>Texto cuando el local está abierto</label>
                            <input type="text" name="prontera_spa_options[catalogo_beta_status_open_text]"
                                   value="<?php echo esc_attr($d['catalogo_beta_status_open_text'] ?? 'Abierto ahora'); ?>" placeholder="Abierto ahora">
                        </div>

                        <div class="cb-admin-field">
                            <label>Texto cuando el local está cerrado</label>
                            <input type="text" name="prontera_spa_options[catalogo_beta_status_closed_text]"
                                   value="<?php echo esc_attr($d['catalogo_beta_status_closed_text'] ?? 'Cerrado ahora'); ?>" placeholder="Cerrado ahora">
                        </div>

                        <div style="grid-column: 1 / -1;">
                            <?php
                            echo Prontera_Admin_UI::render_visual_select([
                                'name'  => 'prontera_spa_options[catalogo_beta_contact_float_style]',
                                'value' => $d['catalogo_beta_contact_float_style'] ?? 'pill',
                                'cols'  => 5,
                                'label' => 'Estilo del botón flotante de contacto',
                                'options' => [
                                    'square'   => ['title' => 'Rectangular', 'preview' => '<span style="padding:5px 10px;border-radius:6px;background:#232325;border:1px solid rgba(237,237,237,0.18);color:#ededed;font-size:10px;">WhatsApp</span>'],
                                    'pill'     => ['title' => 'Píldora', 'preview' => '<span style="padding:5px 11px;border-radius:999px;background:#ededed;color:#0f0f10;font-size:10px;font-weight:500;">WhatsApp</span>'],
                                    'circle'   => ['title' => 'Solo ícono', 'preview' => '<span style="width:28px;height:28px;border-radius:50%;background:#ededed;color:#0f0f10;display:inline-flex;align-items:center;justify-content:center;font-size:10px;font-weight:600;">WA</span>'],
                                    'glass'    => ['title' => 'Translúcido', 'preview' => '<span style="padding:5px 10px;border-radius:8px;background:rgba(255,255,255,0.08);border:1px solid rgba(255,255,255,0.18);color:#ededed;font-size:10px;">WhatsApp</span>'],
                                    'gradient' => ['title' => 'Verde WhatsApp', 'preview' => '<span style="padding:5px 10px;border-radius:999px;background:#16a34a;color:#fff;font-size:10px;font-weight:500;">WhatsApp</span>'],
                                ],
                            ]);
                            ?>
                        </div>

                        <div style="grid-column: 1 / -1;">
                            <?php
                            echo Prontera_Admin_UI::render_visual_select([
                                'name'  => 'prontera_spa_options[catalogo_beta_contact_btn_animation]',
                                'value' => $d['catalogo_beta_contact_btn_animation'] ?? 'pulse',
                                'cols'  => 4,
                                'label' => 'Animación del botón flotante (pasá el cursor o pulsá Probar)',
                                'options' => [
                                    'none'   => ['title' => 'Estático', 'sub' => 'Sin movimiento', 'preview' => '<span style="padding:4px 10px;border-radius:6px;background:#232325;border:1px solid var(--pn-border-strong);color:var(--pn-text);font-size:10px;">Contacto</span>'],
                                    'pulse'  => ['title' => 'Pulso suave', 'sub' => 'Escala sutil', 'replay' => true, 'preview' => '<span class="pn-demo-pulse" style="padding:4px 10px;border-radius:6px;background:#232325;border:1px solid var(--pn-accent-border);color:var(--pn-text);font-size:10px;">Contacto</span>'],
                                    'bounce' => ['title' => 'Elevación', 'sub' => 'Desplazamiento vertical', 'replay' => true, 'preview' => '<span class="pn-demo-bounce" style="padding:4px 10px;border-radius:6px;background:#232325;border:1px solid var(--pn-accent-border);color:var(--pn-text);font-size:10px;">Contacto</span>'],
                                    'glow'   => ['title' => 'Anillo sutil', 'sub' => 'Realce de borde', 'replay' => true, 'preview' => '<span class="pn-demo-glow" style="padding:4px 10px;border-radius:6px;background:#232325;border:1px solid var(--pn-accent-border);color:var(--pn-text);font-size:10px;">Contacto</span>'],
                                ],
                            ]);
                            ?>
                        </div>

                        <div style="grid-column: 1 / -1;">
                            <div class="pn-grid pn-grid--2">
                                <?php
                                echo Prontera_Admin_UI::render_visual_select([
                                    'name'  => 'prontera_spa_options[catalogo_beta_contact_drawer_effect]',
                                    'value' => $d['catalogo_beta_contact_drawer_effect'] ?? 'expand',
                                    'cols'  => 2,
                                    'label' => 'Transición al abrir ventana de contacto',
                                    'options' => [
                                        'expand' => ['title' => 'Expansión desde botón', 'replay' => true, 'preview' => '<div class="pn-demo-expand" style="width:52px;height:30px;border-radius:6px;background:#232325;border:1px solid var(--pn-accent-border);"></div>'],
                                        'bottom' => ['title' => 'Deslizar desde abajo', 'replay' => true, 'preview' => '<div class="pn-demo-slideup" style="width:60px;height:26px;border-radius:6px 6px 0 0;background:#232325;border:1px solid var(--pn-accent-border);margin-top:8px;"></div>'],
                                    ],
                                ]);
                                echo Prontera_Admin_UI::render_visual_select([
                                    'name'  => 'prontera_spa_options[catalogo_beta_contact_btn_position]',
                                    'value' => $d['catalogo_beta_contact_btn_position'] ?? 'right',
                                    'cols'  => 2,
                                    'label' => 'Ubicación del botón flotante',
                                    'options' => [
                                        'right' => ['title' => 'Inferior derecha', 'preview' => '<div style="width:64px;height:38px;border:1px solid rgba(237,237,237,0.16);border-radius:5px;position:relative;"><span style="position:absolute;right:5px;bottom:5px;width:14px;height:8px;border-radius:999px;background:var(--pn-accent);"></span></div>'],
                                        'left'  => ['title' => 'Inferior izquierda', 'preview' => '<div style="width:64px;height:38px;border:1px solid rgba(237,237,237,0.16);border-radius:5px;position:relative;"><span style="position:absolute;left:5px;bottom:5px;width:14px;height:8px;border-radius:999px;background:var(--pn-accent);"></span></div>'],
                                    ],
                                ]);
                                ?>
                            </div>
                        </div>

                        <div class="cb-admin-field">
                            <label>Texto del botón flotante</label>
                            <input type="text" name="prontera_spa_options[catalogo_beta_contact_float_text]"
                                   value="<?php echo esc_attr($d['catalogo_beta_contact_float_text'] ?? 'WhatsApp & Local'); ?>" placeholder="WhatsApp & Local">
                        </div>

                        <div class="cb-admin-field">
                            <label>Tiempo Inactividad para Plegado (segundos)</label>
                            <input type="number" step="0.5" min="0.5" max="30" name="prontera_spa_options[catalogo_beta_contact_fold_delay]"
                                   value="<?php echo esc_attr($d['catalogo_beta_contact_fold_delay'] ?? 3.5); ?>">
                        </div>

                        <div class="cb-admin-field">
                            <label>Opacidad al Plegar en Icono (%)</label>
                            <input type="number" min="5" max="100" name="prontera_spa_options[catalogo_beta_contact_fold_opacity]"
                                   value="<?php echo esc_attr($d['catalogo_beta_contact_fold_opacity'] ?? 35); ?>">
                        </div>

                        <div class="cb-admin-field">
                            <label>Elevación Vertical en Móvil (bottom px)</label>
                            <input type="number" min="0" max="300" name="prontera_spa_options[catalogo_beta_contact_float_bottom_mb]"
                                   value="<?php echo esc_attr($d['catalogo_beta_contact_float_bottom_mb'] ?? 20); ?>">
                        </div>

                        <div class="cb-admin-field" style="grid-column: span 2; margin-top: 15px; background: #1f2937; padding: 16px; border-radius: 8px; border: 1px solid #374151;">
                            <h4 style="color:#f9fafb; margin:0 0 8px 0; font-size:14px; display:flex; align-items:center; gap:6px;">💬 Badges / Chips Explicativos de WhatsApp</h4>
                            <p style="color:#9ca3af; font-size:12px; margin-bottom:14px; line-height:1.4;">Personalizá los badges de texto explicativo que ven los usuarios en la sección de contacto. Podés definir el título del badge, el texto explicativo / mensaje que envía a WhatsApp, agregar nuevos o eliminar los existentes.</p>

                            <!-- Paleta de Emojis para Copiar & Pegar -->
                            <div style="background: #111827; border: 1px solid #374151; padding: 12px 14px; border-radius: 8px; margin-bottom: 16px;">
                                <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 8px;">
                                    <span style="font-size: 11px; font-weight: 700; color: #9ca3af; text-transform: uppercase; letter-spacing: 0.05em;">📋 Paleta de Emojis Rápida (Hacé clic en cualquier emoji para copiar o insertar)</span>
                                    <span id="cb-emoji-toast" style="font-size: 11px; font-weight: 700; color: #25D366; opacity: 0; transition: opacity 0.2s ease;">¡Emoji copiado!</span>
                                </div>
                                <div class="cb-emoji-picker-list" style="display: flex; flex-wrap: wrap; gap: 6px; user-select: none;">
                                    <?php
                                    $emojis = ['','📐','🏬','💼','🇺🇾','✈','🚚','📦','💬','📱','🏷','','⭐','','','🎯','💡','❓','📍','⏰','💸','💳','🎁','','📞','✉','ℹ','🔎','💯','✅','🟢','🔴','🟡','➡','👇','👋','🙌','🤝','👕','🧥','👖','👟'];
                                    foreach ($emojis as $em):
                                    ?>
                                    <button type="button" onclick="copyEmojiToClipboard('<?php echo $em; ?>', this)" style="background: #1f2937; border: 1px solid #374151; color: #fff; font-size: 16px; width: 34px; height: 34px; border-radius: 6px; cursor: pointer; display: flex; align-items: center; justify-content: center; transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease, transform 0.15s ease;" title="Copiar / Insertar <?php echo $em; ?>"><?php echo $em; ?></button>
                                    <?php endforeach; ?>
                                </div>
                            </div>

                            <div id="cb-wa-chips-container" style="display:flex; flex-direction:column; gap:10px;">
                                <?php 
                                $wa_chips = $d['catalogo_beta_whatsapp_chips'] ?? self::default_options()['catalogo_beta_whatsapp_chips'];
                                if (!is_array($wa_chips)) $wa_chips = [];
                                foreach ($wa_chips as $c_idx => $chip): 
                                ?>
                                <div class="cb-wa-chip-row" style="display:flex; gap:10px; align-items:center; background:#111827; border:1px solid #374151; padding:10px; border-radius:8px;">
                                    <div style="flex:1;">
                                        <label style="font-size:11px; color:#aaa; display:block; margin-bottom:4px;">Texto del Badge / Chip (con emoji)</label>
                                        <input type="text" name="prontera_spa_options[catalogo_beta_whatsapp_chips][<?php echo $c_idx; ?>][label]" value="<?php echo esc_attr($chip['label'] ?? ''); ?>" placeholder="ej: Consultar Stock" style="width:100%; background:#1f2937; color:#fff; border:1px solid #374151; border-radius:4px; padding:6px;">
                                    </div>
                                    <div style="flex:2;">
                                        <label style="font-size:11px; color:#aaa; display:block; margin-bottom:4px;">Texto explicativo / mensaje al hacer clic</label>
                                        <input type="text" name="prontera_spa_options[catalogo_beta_whatsapp_chips][<?php echo $c_idx; ?>][msg]" value="<?php echo esc_attr($chip['msg'] ?? ''); ?>" placeholder="ej: ¡Hola! Quisiera consultar disponibilidad..." style="width:100%; background:#1f2937; color:#fff; border:1px solid #374151; border-radius:4px; padding:6px;">
                                    </div>
                                    <button type="button" onclick="this.closest('.cb-wa-chip-row').remove();" style="background:#ef4444; color:#fff; border:none; padding:8px 12px; border-radius:6px; cursor:pointer; font-size:12px; height:34px; align-self:flex-end;" title="Eliminar este badge">🗑</button>
                                </div>
                                <?php endforeach; ?>
                            </div>

                            <button type="button" onclick="addWaChipRow()" style="margin-top:14px; background:#25D366; color:#000; font-weight:bold; border:none; padding:9px 16px; border-radius:6px; cursor:pointer; font-size:12px; display:inline-flex; align-items:center; gap:6px;">
                                ➕ Agregar Nuevo Badge Explicativo
                            </button>
                        </div>
                    </div>

                    <!-- Contextual Snippet Preview Box Contact Drawer -->
                    <div class="cb-snippet-box">
                        <div class="cb-snippet-header">🔍 Recuadro de Vista Previa Contextual: Bottom Sheet Drawer de Contacto</div>
                        <div class="cb-snippet-preview" style="background:#111827; padding:16px; border-radius:8px; border:1px solid #374151;">
                            <div style="background:#1f2937; border-radius:8px; padding:14px; border:1px solid #374151;">
                                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:8px;">
                                    <strong style="font-size:13px; color:#f9fafb;"><?php echo esc_html(!empty($d['catalogo_beta_store_name']) && $d['catalogo_beta_store_name'] !== 'Showroom Oficial KOUX' ? $d['catalogo_beta_store_name'] : 'Tienda Koux en Ciudad de Buenos Aires'); ?></strong>
                                    <span style="background:rgba(37,211,102,0.15); color:#25D366; font-size:9px; font-weight:700; padding:2px 8px; border-radius:4px;">🟢 ABIERTO AHORA</span>
                                </div>
                                <p style="font-size:11px; color:#9ca3af; margin:0 0 10px 0;"><?php echo esc_html($d['catalogo_beta_store_address'] ?? 'Malabia 15, Villa Crespo, C.A.B.A.'); ?></p>
                                <div style="display:flex; gap:6px; flex-wrap:wrap; margin-bottom:10px;">
                                    <span style="background:#25D366; color:#000; font-size:10px; font-weight:700; padding:4px 10px; border-radius:6px;">📦 Envio y Cambio de talles</span>
                                    <span style="background:#111827; border:1px solid #374151; color:#d1d5db; font-size:10px; padding:4px 10px; border-radius:6px;">📐 Ayuda de Talle</span>
                                </div>
                                <div style="background:#25D366; color:#000; font-weight:700; font-size:12px; padding:8px; border-radius:6px; text-align:center;">
                                    💬 Abrir Chat de WhatsApp Directo
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <div style="text-align:center; margin-top:24px;">
                    <button type="submit" class="cb-save-btn">Guardar Todos los Ajustes del Catálogo</button>
                </div>
            </div> <!-- /cb-controls-column -->

                    <!-- ─── COLUMNA DERECHA: Live Preview Simulator Sticky ─────────────────── -->
                    <div class="cb-simulator-column">
                        <div class="koux-preview-card" style="position:sticky; top:40px;">
                            <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:16px;">
                                <span class="koux-preview-badge">Live Simulator SPA</span>
                                <div style="display:flex; gap:6px;">
                                    <button type="button" id="cb-sim-btn-desktop" class="button button-primary" onclick="switchSimDevice('desktop')">💻 Desktop</button>
                                    <button type="button" id="cb-sim-btn-mobile" class="button" onclick="switchSimDevice('mobile')">📱 Mobile</button>
                                </div>
                            </div>

                            <div id="cb-sim-device" class="cb-sim-device cb-sim-mode--desktop">
                                <div id="cb-sim-screen" class="cb-sim-screen" style="background:#111827; border-radius:8px; border:1px solid #374151; padding:16px; min-height:480px; max-height:720px; overflow-y:auto;">
                                    
                                    <!-- Header Simulator -->
                                    <div id="cb-sim-header" style="background:#1f2937; padding:12px 16px; border-radius:6px; margin-bottom:14px; display:flex; align-items:center; justify-content:space-between; border:1px solid #374151;">
                                        <div style="display:flex; align-items:center; gap:8px;">
                                            <span style="font-size:14px; font-weight:700; color:#f9fafb; letter-spacing:0.5px; display:inline-flex; align-items:center; gap:6px;">🌸 PRONTERA SPA <span style="font-size:10px; font-weight:700; background:#2563eb; color:#fff; border-radius:4px; padding:1px 6px;">v1</span></span>
                                        </div>
                                        <div style="display:flex; gap:12px; font-size:12px; color:#9ca3af;">
                                            <span>🔍 Buscar</span>
                                            <span>Carrito (<strong id="cb-sim-cart-count" style="color:#2563eb;">0</strong>)</span>
                                        </div>
                                    </div>

                                    <!-- Hero Banner Simulator -->
                                    <div id="cb-sim-hero" style="background:#1f2937; border:1px solid #374151; padding:20px; border-radius:8px; margin-bottom:16px; text-align:center;">
                                        <h4 id="cb-sim-hero-title" style="margin:0 0 6px 0; color:#f9fafb; font-size:15px; font-weight:700;">Experiencia & Catalog Frontend</h4>
                                        <p id="cb-sim-hero-sub" style="margin:0; color:#9ca3af; font-size:11px;">Personalización visual e interacción en vivo</p>
                                    </div>

                                    <!-- Category Filters Simulator -->
                                    <div id="cb-sim-cats" style="display:flex; gap:6px; margin-bottom:16px; overflow-x:auto; padding-bottom:4px;">
                                        <span style="background:#2563eb; color:#fff; padding:4px 10px; border-radius:6px; font-size:10px; font-weight:600;">🌟 Todas</span>
                                        <span style="background:#374151; color:#d1d5db; padding:4px 10px; border-radius:6px; font-size:10px; font-weight:500;">👗 Vestidos</span>
                                        <span style="background:#374151; color:#d1d5db; padding:4px 10px; border-radius:6px; font-size:10px; font-weight:500;">👚 Tops</span>
                                    </div>

                                    <!-- Product Grid Simulator -->
                                    <div id="cb-sim-grid" style="display:grid; grid-template-columns: repeat(2, 1fr); gap:12px;">
                                        <!-- Card 1 -->
                                        <div class="cb-sim-card-demo" style="background:#1f2937; border-radius:8px; overflow:hidden; border:1px solid #374151; position:relative;">
                                            <div style="aspect-ratio:4/5; background:#111827; position:relative; overflow:hidden;">
                                                <img src="https://images.unsplash.com/photo-1544441893-675973e31985?w=300&q=80" style="width:100%; height:100%; object-fit:cover;">
                                                <span id="cb-sim-badge1" style="position:absolute; top:6px; right:6px; background:#2563eb; color:#fff; font-size:9px; font-weight:700; padding:2px 6px; border-radius:4px;">-20% OFF</span>
                                            </div>
                                            <div style="padding:10px;">
                                                <div id="cb-sim-title1" style="font-size:12px; font-weight:600; color:#f9fafb; margin-bottom:4px;">Top Prontera Silk</div>
                                                <div id="cb-sim-price1" style="font-size:14px; font-weight:700; color:#2563eb;">$34.900</div>
                                                <div id="cb-sim-inst1" style="font-size:10px; color:#f59e0b; margin-top:2px;">3 cuotas sin interés de $11.633</div>
                                            </div>
                                        </div>
                                        <!-- Card 2 -->
                                        <div class="cb-sim-card-demo" style="background:#1f2937; border-radius:8px; overflow:hidden; border:1px solid #374151; position:relative;">
                                            <div style="aspect-ratio:4/5; background:#111827; position:relative; overflow:hidden;">
                                                <img src="https://images.unsplash.com/photo-1556905055-8f358a7a47b2?w=300&q=80" style="width:100%; height:100%; object-fit:cover;">
                                            </div>
                                            <div style="padding:10px;">
                                                <div id="cb-sim-title2" style="font-size:12px; font-weight:600; color:#f9fafb; margin-bottom:4px;">Vestido Velvet SPA</div>
                                                <div id="cb-sim-price2" style="font-size:14px; font-weight:700; color:#2563eb;">$58.000</div>
                                                <div id="cb-sim-inst2" style="font-size:10px; color:#f59e0b; margin-top:2px;">3 cuotas sin interés de $19.333</div>
                                            </div>
                                        </div>
                                    </div>

                                    <!-- Floating WhatsApp Button Simulator -->
                                    <div id="cb-sim-wa-float" style="position:sticky; bottom:10px; margin-top:16px; margin-left:auto; display:inline-flex; align-items:center; gap:6px; background:#25D366; color:#000; font-weight:700; font-size:11px; padding:6px 12px; border-radius:6px; box-shadow:0 1px 3px rgba(0,0,0,0.3); width:fit-content;">
                                        <span>💬 Consultar WhatsApp</span>
                                    </div>

                                </div>
                            </div>
                        </div>
                    </div> <!-- /cb-simulator-column -->

                </div> <!-- /koux-split-container -->
            </form>
        </div>

        <script>
        // Filtrar bloques por dispositivo (Desktop / Móvil / Todos)
        window.cbFilterDevice = function(mode, btn) {
            if (btn) {
                var bar = btn.closest('.cb-device-switch-bar');
                if (bar) {
                    bar.querySelectorAll('.cb-device-tab-btn').forEach(function(b) { b.classList.remove('active'); });
                    btn.classList.add('active');
                }
            }
            var section = btn ? btn.closest('.cb-admin-section') : document;
            if (!section) section = document;
            var desktopCards = section.querySelectorAll('.cb-device-card--desktop');
            var mobileCards = section.querySelectorAll('.cb-device-card--mobile');
            if (mode === 'desktop') {
                desktopCards.forEach(function(c) { c.style.display = ''; });
                mobileCards.forEach(function(c) { c.style.display = 'none'; });
            } else if (mode === 'mobile') {
                desktopCards.forEach(function(c) { c.style.display = 'none'; });
                mobileCards.forEach(function(c) { c.style.display = ''; });
            } else {
                desktopCards.forEach(function(c) { c.style.display = ''; });
                mobileCards.forEach(function(c) { c.style.display = ''; });
            }
        };

        // Función para seleccionar tarjeta visual (.cb-vcard)
        function selectVCard(cardEl) {
            const radio = cardEl.querySelector('input[type="radio"]');
            if (radio) {
                radio.checked = true;
                const grid = cardEl.closest('.cb-vgrid');
                if (grid) {
                    grid.querySelectorAll('.cb-vcard').forEach(c => c.classList.remove('active'));
                }
                cardEl.classList.add('active');
                updateCBPreview();
            }
        }

        // Sync color pickers bidireccional
        document.querySelectorAll('.cb-color-row').forEach(row => {
            const [picker, text] = row.querySelectorAll('input');
            if (picker && text) {
                picker.addEventListener('input', () => { text.value = picker.value; updateCBPreview(); });
                text.addEventListener('input', () => {
                    if (/^#[0-9a-fA-F]{6}$/.test(text.value)) picker.value = text.value;
                    updateCBPreview();
                });
            }
        });

        // Escucha universal en el formulario
        document.getElementById('cb-admin-form')?.addEventListener('change', updateCBPreview);
        document.getElementById('cb-admin-form')?.addEventListener('input', updateCBPreview);

        function getFieldVal(name) {
            const el = document.querySelector(`[name="prontera_spa_options[${name}]"]:checked`) ||
                       document.querySelector(`[name="prontera_spa_options[${name}]"]`) ||
                       document.querySelector(`[name="koux_wc_sync_options[${name}]"]:checked`) ||
                       document.querySelector(`[name="koux_wc_sync_options[${name}]"]`);
            return el ? el.value : '';
        }

        window.selectWPLogoDynamic = function(inputId, previewId, title) {
            if (typeof wp === 'undefined' || !wp.media) {
                var url = prompt('Ingresá la URL directa de la imagen:');
                if (url) {
                    var inp = document.getElementById(inputId);
                    if (inp) { inp.value = url.trim(); updateDynamicLogoPreview(inputId, previewId); }
                }
                return;
            }
            var frame = wp.media({
                title: title || 'Seleccionar Imagen de Logo',
                button: { text: 'Usar esta imagen' },
                multiple: false,
                library: { type: 'image' }
            });
            frame.on('select', function() {
                var attachment = frame.state().get('selection').first().toJSON();
                var inp = document.getElementById(inputId);
                if (inp && attachment && attachment.url) {
                    inp.value = attachment.url;
                    updateDynamicLogoPreview(inputId, previewId);
                    if (typeof updateCBPreview === 'function') updateCBPreview();
                }
            });
            frame.open();
        };

        window.clearWPLogoDynamic = function(inputId, previewId) {
            var inp = document.getElementById(inputId);
            if (inp) {
                inp.value = '';
                updateDynamicLogoPreview(inputId, previewId);
                if (typeof updateCBPreview === 'function') updateCBPreview();
            }
        };

        window.updateDynamicLogoPreview = function(inputId, previewId) {
            var inp = document.getElementById(inputId);
            var wrap = document.getElementById(previewId);
            if (!inp || !wrap) return;
            var val = inp.value.trim();
            if (val) {
                wrap.innerHTML = '<img src="' + val + '" style="max-width:100%; max-height:100%; object-fit:contain;">';
            } else {
                wrap.innerHTML = '<span style="font-size:9px; color:#555;">(Sin img)</span>';
            }
        };

        window.selectWPLogoMedia = function(type) {
            var inputId = (type === 'icon') ? 'cb-logo-icon-url-input' : 'cb-logo-img-url-input';
            var previewId = (type === 'icon') ? 'cb-logo-icon-preview-wrap' : 'cb-logo-img-preview-wrap';
            var title = (type === 'icon') ? 'Seleccionar Logo Móvil / Isotipo Contraído' : 'Seleccionar Logo Principal Completo';
            selectWPLogoDynamic(inputId, previewId, title);
        };

        window.clearWPLogoMedia = function(type) {
            var inputId = (type === 'icon') ? 'cb-logo-icon-url-input' : 'cb-logo-img-url-input';
            var previewId = (type === 'icon') ? 'cb-logo-icon-preview-wrap' : 'cb-logo-img-preview-wrap';
            clearWPLogoDynamic(inputId, previewId);
        };

        window.updateLogoPreview = function(type) {
            var inputId = (type === 'icon') ? 'cb-logo-icon-url-input' : 'cb-logo-img-url-input';
            var previewId = (type === 'icon') ? 'cb-logo-icon-preview-wrap' : 'cb-logo-img-preview-wrap';
            updateDynamicLogoPreview(inputId, previewId);
        };

        function switchSimDevice(mode) {
            const dev = document.getElementById('cb-sim-device');
            const btnMob = document.getElementById('cb-sim-btn-mobile');
            const btnDt  = document.getElementById('cb-sim-btn-desktop');

            if (mode === 'mobile') {
                dev.className = 'cb-sim-device cb-sim-mode--mobile';
                dev.style.maxWidth = '375px';
                dev.style.margin = '0 auto';
                btnMob.classList.add('active', 'button-primary');
                btnDt.classList.remove('active', 'button-primary');
            } else {
                dev.className = 'cb-sim-device cb-sim-mode--desktop';
                dev.style.maxWidth = '100%';
                dev.style.margin = '0';
                btnDt.classList.add('active', 'button-primary');
                btnMob.classList.remove('active', 'button-primary');
            }
            updateCBPreview();
        }

        function restartSimScroll() {
            const catalog = document.getElementById('cb-sim-catalog');
            if (catalog) catalog.scrollTo({ top: 0, behavior: 'smooth' });
        }

        let simObserver;
        function initSimObserver() {
            const catalog = document.getElementById('cb-sim-catalog');
            if (!catalog) return;
            if (simObserver) simObserver.disconnect();

            const rows = catalog.querySelectorAll('.cb-sim-row');
            const dots = document.querySelectorAll('#cb-sim-progress span');
            const arrow = document.getElementById('cb-sim-arrow');

            simObserver = new IntersectionObserver((entries) => {
                entries.forEach(entry => {
                    if (entry.isIntersecting && entry.intersectionRatio > 0.4) {
                        const rowIdx = parseInt(entry.target.dataset.row, 10);
                        rows.forEach(r => r.classList.remove('cb-sim-row--active'));
                        entry.target.classList.add('cb-sim-row--active');

                        dots.forEach((d, i) => d.classList.toggle('active', i === rowIdx));
                        if (arrow) {
                            if (rowIdx > 0) arrow.classList.add('hidden');
                            else arrow.classList.remove('hidden');
                        }
                    }
                });
            }, { root: catalog, threshold: 0.4 });

            rows.forEach(r => simObserver.observe(r));
        }

        function applyCBPresetColor(hoverColor, activeColor) {
            const hCol = document.querySelector('[name="prontera_spa_options[catalogo_beta_header_btn_hover_color]"]');
            const aCol = document.querySelector('[name="prontera_spa_options[catalogo_beta_header_btn_active_color]"]');
            if (hCol) {
                hCol.value = hoverColor;
                if (hCol.previousElementSibling && hCol.previousElementSibling.type === 'color' && hoverColor.startsWith('#')) {
                    hCol.previousElementSibling.value = hoverColor;
                }
            }
            if (aCol) {
                aCol.value = activeColor;
                if (aCol.previousElementSibling && aCol.previousElementSibling.type === 'color' && activeColor.startsWith('#')) {
                    aCol.previousElementSibling.value = activeColor;
                }
            }
            updateCBPreview();
        }

        function updateCBPreview() {
            const screen = document.getElementById('cb-sim-screen');
            if (!screen) return;

            const bg       = getFieldVal('catalogo_beta_card_bg')          || '#141424';
            const text     = getFieldVal('catalogo_beta_text_color')        || '#ffffff';
            const price    = getFieldVal('catalogo_beta_price_color')       || '#00d4aa';
            const inst     = getFieldVal('catalogo_beta_installment_color') || '#f59e0b';
            const accent   = getFieldVal('catalogo_beta_accent_color')      || '#00d4aa';
            const font     = getFieldVal('catalogo_beta_font_family')       || 'Inter';
            const weight   = getFieldVal('catalogo_beta_font_weight_title') || '600';
            const titleSz  = getFieldVal('catalogo_beta_font_size_title')   || '13';
            const priceSz  = getFieldVal('catalogo_beta_font_size_price')   || '17';
            const radius   = getFieldVal('catalogo_beta_border_radius')     || '10';
            const mainBg   = getFieldVal('catalogo_beta_bg_color')          || '#0a0a0a';
            const headerBg = getFieldVal('catalogo_beta_header_bg')        || '#141424';
            const imgBg    = getFieldVal('catalogo_beta_image_bg')          || '#1a1d30';
            const imgFit   = getFieldVal('catalogo_beta_image_fit')         || 'cover';
            const txtAlign = getFieldVal('catalogo_beta_text_align')        || 'left';
            const colsDt   = getFieldVal('catalogo_beta_columns_desktop')     || '2';
            const colsMb   = getFieldVal('catalogo_beta_columns_mobile')      || '1';
            const design   = getFieldVal('catalogo_beta_design')              || 'minimal';

            const btnHoverC  = getFieldVal('catalogo_beta_header_btn_hover_color')  || accent;
            const btnHoverBg = getFieldVal('catalogo_beta_header_btn_hover_bg')     || 'transparent';
            const btnActiveC = getFieldVal('catalogo_beta_header_btn_active_color') || '#c9a84c';
            const btnActiveBg= getFieldVal('catalogo_beta_header_btn_active_bg')    || 'rgba(201,168,76,0.15)';

            const showInst  = document.querySelector('[name="prontera_spa_options[catalogo_beta_show_installments]"]')?.checked ?? true;
            const showCats  = document.querySelector('[name="prontera_spa_options[catalogo_beta_show_category_filter]"]')?.checked ?? true;

            // Update Main Live Simulator Canvas Grid
            const simGrid = document.getElementById('cb-sim-grid');
            const dtContained = document.querySelector('[name="prontera_spa_options[catalogo_beta_desktop_contained]"]')?.checked ?? false;
            if (simGrid) {
                const isMobile = document.getElementById('cb-sim-device')?.classList.contains('cb-sim-mode--mobile');
                const cols = isMobile ? colsMb : colsDt;
                simGrid.style.gridTemplateColumns = `repeat(${cols}, 1fr)`;
                simGrid.style.padding = (!isMobile && dtContained) ? '8px 48px' : '6px';
            }

            const simTitles = [document.getElementById('cb-sim-title1'), document.getElementById('cb-sim-title2')];
            simTitles.forEach(t => {
                if (t) {
                    t.style.color = text;
                    t.style.fontFamily = font;
                    t.style.fontWeight = weight;
                }
            });

            const simPrices = [document.getElementById('cb-sim-price1'), document.getElementById('cb-sim-price2')];
            simPrices.forEach(p => {
                if (p) {
                    p.style.color = price;
                    p.style.fontFamily = font;
                }
            });

            const simInsts = [document.getElementById('cb-sim-inst1'), document.getElementById('cb-sim-inst2')];
            simInsts.forEach(i => {
                if (i) {
                    i.style.color = inst;
                    i.style.display = showInst ? 'block' : 'none';
                }
            });

            const simCards = document.querySelectorAll('.cb-sim-card-demo');
            simCards.forEach(c => {
                c.style.background = bg;
                c.style.borderRadius = radius + 'px';
            });

            const badge1 = document.getElementById('cb-sim-badge1');
            if (badge1) badge1.style.background = accent;

            const simCats = document.getElementById('cb-sim-cats');
            if (simCats) simCats.style.display = showCats ? 'flex' : 'none';

            let imgRatio = getFieldVal('catalogo_beta_image_ratio') || '4/5';
            if (imgRatio === 'auto') imgRatio = '4/5';

            // ─── ACTUALIZAR VISTAS PREVIAS CONTEXTUALES DE LAS 7 SECCIONES ───

            // Snippet 1: Aspect Ratio, Image Fit, Background & Align
            const snip1Wrap1 = document.getElementById('cb-snip1-img-wrap');
            const snip1Wrap2 = document.getElementById('cb-snip1-img-wrap2');
            const snip1Img1  = document.getElementById('cb-snip1-img');
            const snip1Img2  = document.getElementById('cb-snip1-img2');
            const snip1Info1 = document.getElementById('cb-snip1-info');
            const snip1Info2 = document.getElementById('cb-snip1-info2');
            const snip1Cats  = document.getElementById('cb-snip1-cats');
            if (snip1Wrap1 && snip1Wrap2) {
                snip1Wrap1.style.aspectRatio = imgRatio;
                snip1Wrap2.style.aspectRatio = imgRatio;
                snip1Wrap1.style.background = imgBg;
                snip1Wrap2.style.background = imgBg;
            }
            if (snip1Img1 && snip1Img2) {
                snip1Img1.style.objectFit = imgFit;
                snip1Img2.style.objectFit = imgFit;
            }
            if (snip1Info1 && snip1Info2) {
                snip1Info1.style.textAlign = txtAlign;
                snip1Info2.style.textAlign = txtAlign;
            }
            if (snip1Cats) snip1Cats.style.display = showCats ? 'flex' : 'none';

            // Snippet 2: Variante de Diseño
            const bEdit = document.getElementById('cb-snip2-badge-edit');
            const bBrut = document.getElementById('cb-snip2-badge-brut');
            if (bEdit && bBrut) {
                bEdit.style.display = (design === 'editorial' && showInst) ? 'block' : 'none';
                bBrut.style.display = (design === 'brutalist') ? 'block' : 'none';
            }

            // Snippet 3: Flechas & Sneak Peek
            const snip3Arrow = document.getElementById('cb-snip3-arrow');
            if (snip3Arrow) {
                snip3Arrow.style.display = showArrow ? 'block' : 'none';
                if (arrowSt === 'pill') snip3Arrow.innerHTML = 'Deslizá ↓';
                else if (arrowSt === 'chevron') snip3Arrow.innerHTML = '︾';
                else snip3Arrow.innerHTML = '↓';
            }

            // Snippet 5: Plegado de Precios & Texto
            const snip5Title = document.getElementById('cb-snip5-title');
            const titleAnim  = getFieldVal('catalogo_beta_text_animation') || 'slide_fade';
            if (snip5Title) {
                snip5Title.style.fontFamily = font;
                snip5Title.style.fontWeight = weight;
                snip5Title.style.color = text;
            }

            const snip5Price = document.getElementById('cb-snip5-price');
            const snip5Inst  = document.getElementById('cb-snip5-inst');
            if (snip5Price && snip5Inst) {
                snip5Inst.style.display = showInst ? 'block' : 'none';
                if (foldDir === 'merged_to_unmerged') {
                    snip5Price.innerHTML = '$89.000 <span style="font-size:9px; background:#c9a84c; color:#000; padding:2px 4px; border-radius:3px;">Plegado Inicial</span>';
                } else {
                    snip5Price.innerHTML = '$89.000 <span style="font-size:10px; color:#aaa;">en Transferencia (Desplegado)</span>';
                }
            }

            // Snippet 6: Comparativo Escalas Desktop vs Mobile
            const dtName = document.getElementById('cb-snip6-dt-name');
            const dtPrice = document.getElementById('cb-snip6-dt-price');
            const dtInst = document.getElementById('cb-snip6-dt-inst');
            if (dtName && dtPrice && dtInst) {
                const titleBase = parseInt(titleSz, 10);
                const priceBase = parseInt(priceSz, 10);
                dtName.style.fontSize = Math.round(titleBase * (1 + scaleT / 100)) + 'px';
                dtPrice.style.fontSize = Math.round(priceBase * (1 + scaleP / 100)) + 'px';
                dtInst.style.fontSize = Math.round(10 * (1 + scaleA / 100)) + 'px';
                dtInst.style.display = showInst ? 'block' : 'none';
            }

            // Snippet 7: Desglose Completo de Colores
            const snip7Bg     = document.getElementById('cb-snip7-bg');
            const snip7Head   = document.getElementById('cb-snip7-header');
            const snip7Card   = document.getElementById('cb-snip7-card');
            const snip7Text   = document.getElementById('cb-snip7-text');
            const snip7Price  = document.getElementById('cb-snip7-price');
            const snip7Inst   = document.getElementById('cb-snip7-inst');
            const snip7Accent = document.getElementById('cb-snip7-accent');

            if (snip7Bg)     snip7Bg.style.background = mainBg;
            if (snip7Head)   snip7Head.style.background = headerBg;
            if (snip7Card)   snip7Card.style.background = bg;
            if (snip7Text)   snip7Text.style.color = text;
            if (snip7Price)  snip7Price.style.color = price;
            if (snip7Inst)   { snip7Inst.style.color = inst; snip7Inst.style.display = showInst ? 'block' : 'none'; }
            if (snip7Accent) snip7Accent.style.background = accent;

            // Inyectar variables CSS al simulador principal
            screen.style.setProperty('--cb-bg', mainBg);
            screen.style.setProperty('--cb-card-bg', bg);
            screen.style.setProperty('--cb-text', text);
            screen.style.setProperty('--cb-accent', accent);
            screen.style.setProperty('--cb-price', price);
            screen.style.setProperty('--cb-installment', inst);
            screen.style.setProperty('--cb-initial-title-color', getFieldVal('catalogo_beta_initial_title_color') || '#FFD700');
            screen.style.setProperty('--cb-final-title-color', getFieldVal('catalogo_beta_final_title_color') || '#FFFFFF');
            screen.style.setProperty('--cb-header-bg', headerBg);
            screen.style.setProperty('--cb-font', `'${font}', -apple-system, sans-serif`);
            screen.style.setProperty('--cb-fw-title', weight);
            screen.style.setProperty('--cb-fs-title', titleSz + 'px');
            screen.style.setProperty('--cb-fs-price', priceSz + 'px');
            screen.style.setProperty('--cb-radius', radius + 'px');
            screen.style.setProperty('--cb-img-ratio', imgRatio);
            screen.style.setProperty('--cb-img-fit', imgFit);
            screen.style.setProperty('--cb-img-bg', imgBg);
            screen.style.setProperty('--cb-text-align', txtAlign);
            screen.style.setProperty('--cb-cols', colsDt);
            screen.style.setProperty('--cb-cols-mb', colsMb);
            screen.style.setProperty('--cb-rows-dt', rowsDt);
            screen.style.setProperty('--cb-rows-mb', rowsMb);

            // Toggle elementos de visibilidad
            const headerCats = document.getElementById('cb-sim-cats');
            if (headerCats) headerCats.style.display = showCats ? 'flex' : 'none';

            screen.querySelectorAll('.cb-sim-inst').forEach(el => {
                el.style.display = showInst ? 'block' : 'none';
            });

            // Flecha indicadora
            const arrowEl = document.getElementById('cb-sim-arrow');
            const arrowInner = document.getElementById('cb-sim-arrow-inner');
            if (arrowEl && arrowInner) {
                if (!showArrow) {
                    arrowEl.style.display = 'none';
                } else {
                    arrowEl.style.display = 'flex';
                    if (arrowSt === 'pill') {
                        arrowInner.innerHTML = '<span>Deslizá para explorar</span> <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M12 5v14M19 12l-7 7-7-7"/></svg>';
                    } else if (arrowSt === 'chevron') {
                        arrowInner.innerHTML = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M7 13l5 5 5-5M7 6l5 5 5-5"/></svg>';
                    } else {
                        arrowInner.innerHTML = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M12 5v14M19 12l-7 7-7-7"/></svg>';
                    }
                }
            }

            // Aplicar clases de animación y galería a cards simuladas
            screen.querySelectorAll('.cb-sim-card').forEach(card => {
                card.className = `cb-sim-card cb-anim-${textAnim} cb-gal-${galTrans}` + (card.classList.contains('cb-sim-card--extra') ? ' cb-sim-card--extra' : '');
                
                const secImg = card.querySelector('.cb-sim-img--secondary');
                const dots = card.querySelector('.cb-sim-dots');
                if (secImg) secImg.style.display = secImgEn ? 'block' : 'none';
                if (dots) dots.style.display = secImgEn ? 'flex' : 'none';
            });

            // Actualizar Vista Previa de Píldoras del Menú (Snippet 8)
            const catPillsBox = document.getElementById('cb-cat-pills-live-preview');
            if (catPillsBox) {
                const activeRows = document.querySelectorAll('#cb-active-nav-items-table tbody tr.cb-draggable-row');
                let pillsHtml = '';
                activeRows.forEach((r, idx) => {
                    const slug = r.dataset.slug;
                    const lblInput = r.querySelector('.cb-item-label-input');
                    let text = (lblInput && lblInput.value.trim()) ? lblInput.value.trim() : (r.dataset.origName || slug);
                    const isLogo = (slug === 'logo');
                    const isCart = (slug === 'cart');
                    let bgStyle = 'background: #141424; border: 1px solid #282844; color: #fff;';
                    let icon = '';
                    if (isLogo) {
                        bgStyle = 'background: #00d4aa; color: #000; font-weight: 700;';
                        icon = '';
                    } else if (isCart) {
                        bgStyle = 'background: rgba(59, 130, 246, 0.25); color: #60a5fa; border: 1px solid rgba(59, 130, 246, 0.45); font-weight: 700;';
                        icon = '';
                    } else if (idx === 1) {
                        bgStyle = 'background: #c9a84c; color: #000;';
                    }
                    pillsHtml += `<span style="${bgStyle} padding: 4px 12px; border-radius: 14px; font-size: 11px; font-weight: 600; display: inline-flex; align-items: center; gap: 4px;">${icon}${escHtml(text)}</span>`;
                });
                if (!pillsHtml) {
                    pillsHtml = '<span style="color: #888; font-size: 11px; font-style: italic;">No hay elementos activos en el menú del header.</span>';
                }
                catPillsBox.innerHTML = pillsHtml;
            }
        }

        function resetCBColors() {
            const defaults = {
                'catalogo_beta_bg_color':          '#0a0a0a',
                'catalogo_beta_card_bg':           '#141414',
                'catalogo_beta_text_color':        '#ffffff',
                'catalogo_beta_accent_color':      '#c9a84c',
                'catalogo_beta_price_color':       '#a8f0c6',
                'catalogo_beta_installment_color': '#FFD700',
                'catalogo_beta_title_overlay_color': '#FFD700',
                'catalogo_beta_initial_title_color': '#FFD700',
                'catalogo_beta_final_title_color':   '#FFFFFF',
                'catalogo_beta_header_bg':         '#0a0a0a',
                'catalogo_beta_image_bg':          '#1a1a2e',
            };
            Object.entries(defaults).forEach(([key, val]) => {
                const row = document.querySelector(`[name="prontera_spa_options[${key}]"]`) || document.querySelector(`[name="koux_wc_sync_options[${key}]"]`);
                if (row) {
                    row.value = val;
                    const picker = row.previousElementSibling;
                    if (picker && picker.type === 'color') picker.value = val;
                }
            });
            updateCBPreview();
        }

        // Click en flecha simulador -> scroll a fila 1
        document.getElementById('cb-sim-arrow')?.addEventListener('click', () => {
            const catalog = document.getElementById('cb-sim-catalog');
            const rows = catalog?.querySelectorAll('.cb-sim-row');
            if (rows && rows[1]) {
                rows[1].scrollIntoView({ behavior: 'smooth' });
            }
        });

        // Filtrado por Sub-Pestañas y Buscador en Tiempo Real del Panel Admin
        var activeCategory = '<?php echo esc_js($active_category); ?>';
        var isCatMatch = function(secCat, secSub) {
            if (activeCategory === 'header_menus') {
                return secCat === 'header' && secSub === 'categories';
            }
            if (activeCategory === 'header_estilos') {
                return secCat === 'header' && secSub !== 'categories';
            }
            if (activeCategory === 'body_estilos') {
                return secCat === 'design' || (secCat === 'catalogo' && secSub === 'motion');
            }
            if (activeCategory === 'body_portada') {
                return secCat === 'home';
            }
            if (activeCategory === 'body_wc_catalogo') {
                return secCat === 'catalogo' && secSub !== 'motion';
            }
            if (activeCategory === 'body_wc_pricing') {
                return secCat === 'pricing';
            }
            if (activeCategory === 'contenido') {
                return ['home', 'catalogo', 'pricing', 'design', 'experiencia'].indexOf(secCat) !== -1;
            }
            return secCat === activeCategory;
        };

        var defaultSubTab = 'all';

        var urlInitParams = new URLSearchParams(window.location.search);
        window.currentCBSubTab = urlInitParams.get('subtab') || defaultSubTab;

        window.setCBSubTab = function(tabKey, skipScroll) {
            window.currentCBSubTab = tabKey;
            document.querySelectorAll('.cb-subnav-pill').forEach(btn => {
                btn.classList.toggle('active', btn.getAttribute('data-subtab') === tabKey);
            });
            const searchVal = document.getElementById('cb-admin-search')?.value || '';
            if (searchVal.trim() !== '') {
                filterCBAdminSearch(searchVal);
            } else {
                document.querySelectorAll('.cb-admin-section').forEach(sec => {
                    const secCat = sec.getAttribute('data-category') || 'catalogo';
                    const secTab = sec.getAttribute('data-subtab') || '';
                    if (!isCatMatch(secCat, secTab)) {
                        sec.classList.add('hidden-by-filter');
                    } else if (tabKey === 'all' || !secTab || secTab === tabKey) {
                        sec.classList.remove('hidden-by-filter');
                    } else {
                        sec.classList.add('hidden-by-filter');
                    }
                });
                const counter = document.getElementById('cb-search-counter');
                if (counter) counter.style.display = 'none';
            }
            // Scroll al inicio del contenido cuando el usuario cambia de subtab interactivamente
            if (!skipScroll) {
                var cbControls = document.querySelector('.cb-controls-column') || document.querySelector('.koux-dashboard-content');
                if (cbControls) {
                    cbControls.scrollIntoView({ behavior: 'smooth', block: 'start' });
                } else {
                    window.scrollTo({ top: 0, behavior: 'smooth' });
                }
            }
        };

        // Salto rápido a sección específica garantizando que esté visible
        window.jumpToCBSection = function(sectionId, subTabKey) {
            if (subTabKey) {
                // Si la sección pertenece a una subtab específica, activar esa subtab o 'all'
                if (window.currentCBSubTab !== 'all' && window.currentCBSubTab !== subTabKey) {
                    window.setCBSubTab('all', true);
                }
            }
            var targetEl = document.getElementById(sectionId);
            if (targetEl) {
                targetEl.classList.remove('hidden-by-filter');
                targetEl.scrollIntoView({ behavior: 'smooth', block: 'start' });
                targetEl.style.transition = 'box-shadow 0.3s ease, outline 0.3s ease';
                targetEl.style.outline = '2px solid #3b82f6';
                targetEl.style.boxShadow = '0 0 20px rgba(59, 130, 246, 0.4)';
                setTimeout(function() {
                    targetEl.style.outline = '';
                    targetEl.style.boxShadow = '';
                }, 1800);
            }
        };

        window.filterCBAdminSearch = function(query) {
            const cleanQ = query.toLowerCase().trim();
            const clearBtn = document.getElementById('cb-search-clear');
            const counter = document.getElementById('cb-search-counter');
            if (clearBtn) clearBtn.style.display = cleanQ.length > 0 ? 'block' : 'none';

            if (cleanQ === '') {
                setCBSubTab(window.currentCBSubTab || defaultSubTab, true);
                return;
            }

            let matchCount = 0;
            document.querySelectorAll('.cb-admin-section').forEach(sec => {
                const secCat = sec.getAttribute('data-category') || 'catalogo';
                const secSub = sec.getAttribute('data-subtab') || '';
                if (!isCatMatch(secCat, secSub)) {
                    sec.classList.add('hidden-by-filter');
                    return;
                }
                const text = sec.innerText.toLowerCase();
                const matches = text.includes(cleanQ);
                if (matches) {
                    sec.classList.remove('hidden-by-filter');
                    matchCount++;
                } else {
                    sec.classList.add('hidden-by-filter');
                }
            });

            if (counter) {
                counter.style.display = 'inline-block';
                counter.textContent = matchCount > 0 ? `${matchCount} sección(es) encontrada(s)` : 'Sin resultados';
            }
        };

        window.clearCBAdminSearch = function() {
            const input = document.getElementById('cb-admin-search');
            if (input) input.value = '';
            filterCBAdminSearch('');
        };

        window.copyEmojiToClipboard = function(emojiStr, btnEl) {
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(emojiStr);
            } else {
                const ta = document.createElement('textarea');
                ta.value = emojiStr;
                document.body.appendChild(ta);
                ta.select();
                document.execCommand('copy');
                document.body.removeChild(ta);
            }

            if (document.activeElement && (document.activeElement.tagName === 'INPUT' || document.activeElement.tagName === 'TEXTAREA')) {
                const input = document.activeElement;
                const start = input.selectionStart || 0;
                const end = input.selectionEnd || 0;
                const val = input.value;
                input.value = val.substring(0, start) + emojiStr + val.substring(end);
                input.selectionStart = input.selectionEnd = start + emojiStr.length;
                input.dispatchEvent(new Event('input', { bubbles: true }));
            }

            const toast = document.getElementById('cb-emoji-toast');
            if (toast) {
                toast.textContent = '¡Emoji ' + emojiStr + ' copiado al portapapeles!';
                toast.style.opacity = '1';
                setTimeout(() => { toast.style.opacity = '0'; }, 2000);
            }
            if (btnEl) {
                btnEl.style.borderColor = '#25D366';
                btnEl.style.transform = 'scale(1.2)';
                setTimeout(() => {
                    btnEl.style.borderColor = '#282840';
                    btnEl.style.transform = 'scale(1)';
                }, 200);
            }
        };

        window.addWaChipRow = function() {
            const container = document.getElementById('cb-wa-chips-container');
            if (!container) return;
            const idx = Date.now();
            const row = document.createElement('div');
            row.className = 'cb-wa-chip-row';
            row.style.cssText = 'display:flex; gap:10px; align-items:center; background:#141424; border:1px solid #282844; padding:10px; border-radius:8px;';
            row.innerHTML = `
                <div style="flex:1;">
                    <label style="font-size:11px; color:#aaa; display:block; margin-bottom:4px;">Texto del Badge / Chip (con emoji)</label>
                    <input type="text" name="prontera_spa_options[catalogo_beta_whatsapp_chips][${idx}][label]" value="" placeholder="ej: Consultar Stock" style="width:100%; background:#0c0c18; color:#fff; border:1px solid #333; border-radius:4px; padding:6px;">
                </div>
                <div style="flex:2;">
                    <label style="font-size:11px; color:#aaa; display:block; margin-bottom:4px;">Texto explicativo / mensaje al hacer clic</label>
                    <input type="text" name="prontera_spa_options[catalogo_beta_whatsapp_chips][${idx}][msg]" value="" placeholder="ej: ¡Hola! Quisiera consultar..." style="width:100%; background:#0c0c18; color:#fff; border:1px solid #333; border-radius:4px; padding:6px;">
                </div>
                <button type="button" onclick="this.closest('.cb-wa-chip-row').remove();" style="background:#ef4444; color:#fff; border:none; padding:8px 12px; border-radius:6px; cursor:pointer; font-size:12px; height:34px; align-self:flex-end;" title="Eliminar este badge">🗑</button>
            `;
            container.appendChild(row);
        };

        // ── JS Menú Interactivo de Orden de Productos (Drag & Drop) ──
        (function() {
            let allProductsData = <?php echo json_encode($products_js_data); ?>;
            let savedOrdersMap = <?php echo json_encode($custom_product_orders); ?>;
            let currentCategory = 'all';

            window.selectOrderCategory = function(catSlug, btnEl) {
                currentCategory = catSlug;
                document.querySelectorAll('.cb-order-cat-btn').forEach(b => b.classList.remove('active'));
                if (btnEl) btnEl.classList.add('active');
                renderProductOrderGrid();
            };

            window.renderProductOrderGrid = function() {
                const grid = document.getElementById('cb-product-order-grid');
                if (!grid) return;

                let categoryProducts = allProductsData.filter(p => {
                    if (currentCategory === 'all') return true;
                    return p.categories && p.categories.includes(currentCategory);
                });

                let orderIds = savedOrdersMap[currentCategory] || [];
                if (orderIds && orderIds.length > 0) {
                    let orderMap = {};
                    orderIds.forEach((id, idx) => { orderMap[id] = idx; });
                    categoryProducts.sort((a, b) => {
                        let posA = orderMap[a.id] !== undefined ? orderMap[a.id] : 999999;
                        let posB = orderMap[b.id] !== undefined ? orderMap[b.id] : 999999;
                        if (posA === posB) return a.menu_order - b.menu_order;
                        return posA - posB;
                    });
                }

                grid.innerHTML = '';
                if (categoryProducts.length === 0) {
                    grid.innerHTML = '<div style="grid-column: 1/-1; text-align: center; color: #777; padding: 40px;">No hay prendas publicadas en esta categoría.</div>';
                    return;
                }

                categoryProducts.forEach((p, idx) => {
                    const card = document.createElement('div');
                    card.className = 'cb-order-card';
                    card.draggable = true;
                    card.dataset.productId = p.id;

                    const imgSrc = p.image || 'data:image/svg+xml;utf8,<svg xmlns="http://www.w3.org/2000/svg" width="100" height="100" viewBox="0 0 24 24" fill="none" stroke="%23555" stroke-width="1"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="M21 15l-5-5L5 21"/></svg>';

                    card.innerHTML = `
                        <span class="cb-order-card-badge">#${idx + 1}</span>
                        <span class="cb-order-card-drag-handle" title="Arrastrar para mover">⠿</span>
                        <input type="hidden" name="prontera_spa_options[catalogo_beta_product_order][${currentCategory}][]" value="${p.id}">
                        <div class="cb-order-card-img-frame">
                            <img src="${imgSrc}" alt="${p.title}" loading="lazy">
                        </div>
                        <div class="cb-order-card-title" title="${p.title}">${p.title}</div>
                        <div class="cb-order-card-meta" style="display:flex; flex-wrap:wrap; gap:4px; align-items:center;">
                            <span class="cb-order-card-price">${p.price_formatted}</span>
                            ${p.is_inmediata ? '<span style="background:#10b981; color:#fff; font-size:9px; font-weight:700; padding:1px 5px; border-radius:3px;">Inmediata</span>' : ''}
                            ${p.is_sale_disabled ? '<span style="background:#ef4444; color:#fff; font-size:9px; font-weight:700; padding:1px 5px; border-radius:3px;">🚫 Venta pausada</span>' : ''}
                            ${p.is_out_of_stock ? '<span style="background:#4b5563; color:#fff; font-size:9px; font-weight:700; padding:1px 5px; border-radius:3px;">Sin stock</span>' : ''}
                        </div>
                        <div class="cb-order-card-controls">
                            <button type="button" class="cb-order-btn" onclick="moveCard(this, 'first')" title="Mover al inicio">⏮</button>
                            <button type="button" class="cb-order-btn" onclick="moveCard(this, 'prev')" title="Mover izquierda / arriba">◀</button>
                            <button type="button" class="cb-order-btn" onclick="moveCard(this, 'next')" title="Mover derecha / abajo">▶</button>
                            <button type="button" class="cb-order-btn" onclick="moveCard(this, 'last')" title="Mover al final">⏭</button>
                        </div>
                    `;

                    card.addEventListener('dragstart', handleDragStart);
                    card.addEventListener('dragover', handleDragOver);
                    card.addEventListener('dragleave', handleDragLeave);
                    card.addEventListener('drop', handleDrop);
                    card.addEventListener('dragend', handleDragEnd);

                    grid.appendChild(card);
                });
            };

            window.moveCard = function(btn, direction) {
                const card = btn.closest('.cb-order-card');
                const grid = card.parentNode;
                const cards = Array.from(grid.querySelectorAll('.cb-order-card'));
                const index = cards.indexOf(card);

                if (direction === 'prev' && index > 0) {
                    grid.insertBefore(card, cards[index - 1]);
                } else if (direction === 'next' && index < cards.length - 1) {
                    grid.insertBefore(cards[index + 1], card);
                } else if (direction === 'first' && index > 0) {
                    grid.insertBefore(card, cards[0]);
                } else if (direction === 'last' && index < cards.length - 1) {
                    grid.appendChild(card);
                }
                updateOrderBadges();
            };

            window.resetCurrentCategoryOrder = function() {
                if (confirm('¿Restablecer el orden de prendas en esta categoría?')) {
                    savedOrdersMap[currentCategory] = [];
                    renderProductOrderGrid();
                }
            };

            function updateOrderBadges() {
                const grid = document.getElementById('cb-product-order-grid');
                if (!grid) return;
                const cards = grid.querySelectorAll('.cb-order-card');
                cards.forEach((c, i) => {
                    const badge = c.querySelector('.cb-order-card-badge');
                    if (badge) badge.textContent = '#' + (i + 1);
                });
            }

            let draggedCard = null;

            function handleDragStart(e) {
                draggedCard = this;
                this.classList.add('dragging');
                e.dataTransfer.effectAllowed = 'move';
                e.dataTransfer.setData('text/plain', this.dataset.productId);
            }

            function handleDragOver(e) {
                e.preventDefault();
                e.dataTransfer.dropEffect = 'move';
                if (this !== draggedCard) {
                    this.classList.add('drag-over');
                }
            }

            function handleDragLeave() {
                this.classList.remove('drag-over');
            }

            function handleDrop(e) {
                e.preventDefault();
                this.classList.remove('drag-over');
                if (draggedCard && this !== draggedCard) {
                    const grid = this.parentNode;
                    const cards = Array.from(grid.querySelectorAll('.cb-order-card'));
                    const draggedIdx = cards.indexOf(draggedCard);
                    const targetIdx = cards.indexOf(this);

                    if (draggedIdx < targetIdx) {
                        grid.insertBefore(draggedCard, this.nextSibling);
                    } else {
                        grid.insertBefore(draggedCard, this);
                    }
                    updateOrderBadges();
                }
            }

            function handleDragEnd() {
                this.classList.remove('dragging');
                document.querySelectorAll('.cb-order-card').forEach(c => c.classList.remove('drag-over'));
            }

            document.addEventListener('DOMContentLoaded', () => {
                renderProductOrderGrid();
            });
            if (document.readyState !== 'loading') {
                renderProductOrderGrid();
            }
        })();

        // Sincronización defensiva de checkboxes antes del guardado (Evita sobreescritura entre pestañas)
        function prepareCBAdminCheckboxes() {
            var form = document.getElementById('cb-admin-form');
            if (!form) return;
            var hiddenInput = document.getElementById('cb-checkbox-fields-input') || form.querySelector('input[name="prontera_spa_options[_cb_checkbox_fields]"]');
            if (!hiddenInput) return;
            var checkboxes = form.querySelectorAll('input[type="checkbox"]');
            var names = [];
            checkboxes.forEach(function(cb) {
                // Si el checkbox está en una sección oculta de otra pestaña, no registrarlo
                if (cb.closest('.hidden-by-filter')) return;
                var m = cb.name && cb.name.match(/^prontera_spa_options\[([a-zA-Z0-9_-]+)\]$/);
                if (m && m[1] && names.indexOf(m[1]) === -1) {
                    names.push(m[1]);
                }
            });
            if (names.length > 0) {
                hiddenInput.value = names.join(',');
            }
        }
        window.prepareCBAdminCheckboxes = prepareCBAdminCheckboxes;

        var prevAdminSubmit = window.prepareAdminSubmit;
        window.prepareAdminSubmit = function() {
            if (typeof prevAdminSubmit === 'function') {
                try { prevAdminSubmit(); } catch(e) {}
            }
            prepareCBAdminCheckboxes();
        };

        var cbAdminFormEl = document.getElementById('cb-admin-form');
        if (cbAdminFormEl) {
            cbAdminFormEl.addEventListener('submit', function() {
                prepareCBAdminCheckboxes();
            });
        }

        // Init observer y preview en load
        document.addEventListener('DOMContentLoaded', () => {
            initSimObserver();
            setCBSubTab(window.currentCBSubTab || defaultSubTab, true);
            updateCBPreview();
        });
        if (document.readyState !== 'loading') {
            initSimObserver();
            setCBSubTab(window.currentCBSubTab || defaultSubTab, true);
            updateCBPreview();
        }
        </script>
        <?php
    }
}
