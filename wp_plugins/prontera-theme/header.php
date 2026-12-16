<?php
/**
 * PronteraTheme — Header
 *
 * Estructura idéntica a catalogo-beta.php (líneas 221-3000):
 * - <!DOCTYPE html> con un solo <meta viewport>
 * - Fondo oscuro inmediato (via prontera-critical CSS)
 * - #cb-app como contenedor flex de altura completa
 * - #cb-header con el mismo markup que el catálogo
 *
 * @package PronteraTheme
 */

if (!defined('ABSPATH')) { exit; }

$cb_opts = class_exists('Koux_Catalogo_Beta') ? Koux_Catalogo_Beta::get_options() : [];
$bg      = $cb_opts['catalogo_beta_bg_color'] ?? '#0a0a0a';
$hdr_btn = $cb_opts['catalogo_beta_header_button_style_dt'] ?? 'minimal';
?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
    <meta charset="<?php bloginfo('charset'); ?>">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="<?php echo esc_attr($bg); ?>">
    <?php wp_head(); ?>
</head>
<body <?php body_class('cb-design-minimal'); ?> style="background: <?php echo esc_attr($bg); ?>;">
<?php wp_body_open(); ?>

<?php do_action('prontera_before_header'); ?>

<div id="cb-app">
    <?php if (empty($_GET['cb_raw_home'])) { do_action('prontera_header'); } ?>
    <?php do_action('prontera_after_header'); ?>
