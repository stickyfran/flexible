<?php
/**
 * PronteraTheme — WooCommerce Template
 *
 * Wrapper para páginas de WooCommerce (carrito, checkout, mi cuenta).
 * NO aplica scroll-snap — usa scroll libre con el mismo diseño visual.
 *
 * @package PronteraTheme
 */

get_header(); ?>

<main id="cb-catalog" class="cb-woo-page" role="main">
    <section class="cb-woo-container">
        <div class="cb-page-content">
            <?php woocommerce_content(); ?>
        </div>
    </section>
</main>

<?php get_footer(); ?>
