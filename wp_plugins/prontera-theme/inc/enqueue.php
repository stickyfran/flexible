<?php
/**
 * PronteraTheme — Enqueue Scripts & Styles
 *
 * Estrategia de carga:
 * 1. prontera-base.css se inyecta INLINE en <head> (prioridad 1) para
 *    eliminar layout shift. El fondo oscuro se aplica inmediatamente.
 * 2. prontera-pages.css solo se carga en páginas estáticas (no catálogo).
 * 3. En rutas de catálogo, el plugin desencola TODO y usa su propio CSS.
 *
 * @package PronteraTheme
 */

if (!defined('ABSPATH')) { exit; }

/**
 * Inyecta el CSS base directamente en <head> como inline style.
 * Prioridad 1 = primer estilo que el browser procesa.
 * Esto elimina el flash blanco y el CLS por completo.
 */
add_action('wp_head', 'prontera_inline_critical_css', 1);
function prontera_inline_critical_css() {
    // Si estamos en ruta de catálogo, el plugin maneja todo
    if (prontera_is_catalog_route()) {
        return;
    }

    $css_path = PRONTERA_DIR . '/assets/css/prontera-base.css';
    if (!file_exists($css_path)) {
        return;
    }

    $mtime     = filemtime($css_path) ?: 1;
    $cache_key = 'pn_crit_css_' . $mtime;
    $css       = get_transient($cache_key);

    if ($css === false || !is_string($css)) {
        $css = file_get_contents($css_path);
        set_transient($cache_key, $css, 30 * DAY_IN_SECONDS);
    }

    echo '<style id="prontera-critical">' . "\n" . $css . "\n" . '</style>' . "\n";
}

/**
 * Encola CSS y JS para páginas estáticas.
 */
add_action('wp_enqueue_scripts', 'prontera_enqueue_assets', 10);
function prontera_enqueue_assets() {
    // Si estamos en ruta de catálogo, no cargar nada del tema
    if (prontera_is_catalog_route()) {
        return;
    }

    // CSS de páginas estáticas (scroll-snap sections, bloques Gutenberg)
    if (is_page() || is_singular() || (function_exists('is_front_page') && is_front_page()) || (function_exists('is_home') && is_home())) {
        wp_enqueue_style(
            'prontera-pages',
            PRONTERA_URI . '/assets/css/prontera-pages.css',
            [],
            PRONTERA_VERSION
        );
    }

    // CSS de WooCommerce (carrito, checkout, mi cuenta)
    if (function_exists('is_woocommerce') && (is_cart() || is_checkout() || is_account_page())) {
        wp_enqueue_style(
            'prontera-woo',
            PRONTERA_URI . '/assets/css/prontera-woo.css',
            [],
            PRONTERA_VERSION
        );
    }

    // JS de scroll-snap para páginas estáticas
    if (is_page() || (function_exists('is_front_page') && is_front_page()) || (function_exists('is_home') && is_home())) {
        wp_enqueue_script(
            'prontera-scroll-snap',
            PRONTERA_URI . '/assets/js/scroll-snap.js',
            [],
            PRONTERA_VERSION,
            true // Cargar en footer
        );
    }

    // JS de sincronización de navegación
    wp_enqueue_script(
        'prontera-nav-bridge',
        PRONTERA_URI . '/assets/js/nav-bridge.js',
        [],
        PRONTERA_VERSION,
        true
    );
}

/**
 * Desencola CSS/JS innecesario de WordPress core y WooCommerce
 * en TODAS las páginas del tema (el catálogo los desencola por su cuenta).
 */
add_action('wp_enqueue_scripts', 'prontera_dequeue_unnecessary', 100);
function prontera_dequeue_unnecessary() {
    if (prontera_is_catalog_route()) {
        return;
    }

    // Emoji scripts (WordPress los carga siempre)
    remove_action('wp_head', 'print_emoji_detection_script', 7);
    remove_action('wp_print_styles', 'print_emoji_styles');

    // WordPress embed (oEmbed)
    wp_dequeue_script('wp-embed');
}

/**
 * Detecta si la request actual es una ruta de catálogo
 * manejada por el plugin Koux.
 */
function prontera_is_catalog_route() {
    global $wp;
    
    // Verificar si el plugin seteo el query var
    if (!empty($wp->query_vars['koux_catalogo_beta'])) {
        return true;
    }
    
    // Verificar si la clase del plugin existe y tiene opciones
    if (!class_exists('Koux_Catalogo_Beta')) {
        return false;
    }
    
    return false;
}
