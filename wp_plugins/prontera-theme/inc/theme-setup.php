<?php
/**
 * PronteraTheme — Theme Setup
 * 
 * Registra soporte de features de WordPress, menús, y sidebars.
 *
 * @package PronteraTheme
 */

if (!defined('ABSPATH')) { exit; }

add_action('after_setup_theme', 'prontera_setup');
function prontera_setup() {
    // Soporte de idiomas
    load_theme_textdomain('prontera', PRONTERA_DIR . '/languages');

    // Soporte de features
    add_theme_support('automatic-feed-links');
    add_theme_support('title-tag');
    add_theme_support('post-thumbnails');
    add_theme_support('html5', [
        'search-form', 'comment-form', 'comment-list', 
        'gallery', 'caption', 'style', 'script',
    ]);
    add_theme_support('custom-logo', [
        'height'      => 80,
        'width'       => 250,
        'flex-height' => true,
        'flex-width'  => true,
    ]);
    add_theme_support('align-wide');
    add_theme_support('responsive-embeds');
    add_theme_support('editor-styles');
    add_theme_support('wp-block-styles');

    // WooCommerce
    add_theme_support('woocommerce');
    add_theme_support('wc-product-gallery-zoom');
    add_theme_support('wc-product-gallery-lightbox');
    add_theme_support('wc-product-gallery-slider');

    // Menú de navegación (fallback si el plugin no está activo)
    register_nav_menus([
        'primary' => __('Navegación Principal', 'prontera'),
    ]);

    // Tamaño de contenido
    if (!isset($content_width)) {
        $content_width = 1200;
    }
}

/**
 * Elimina el margin-top del admin bar para evitar conflictos con el layout 100dvh.
 */
add_action('get_header', 'prontera_remove_admin_bar_bump');
function prontera_remove_admin_bar_bump() {
    remove_action('wp_head', '_admin_bar_bump_cb');
}

/**
 * Agrega clases al body para que el plugin pueda detectar PronteraTheme.
 */
add_filter('body_class', 'prontera_body_classes');
function prontera_body_classes($classes) {
    $classes[] = 'prontera-theme';
    $classes[] = 'prontera-v' . PRONTERA_VERSION;
    
    // Indicador para el plugin de que este es el tema correcto
    $classes[] = 'koux-shell-active';
    
    return $classes;
}
