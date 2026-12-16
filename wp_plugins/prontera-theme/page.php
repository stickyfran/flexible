<?php
/**
 * PronteraTheme — Page Template
 *
 * Renderiza páginas estáticas (Contacto, Nosotros, etc.) con el mismo
 * sistema de scroll-snap que el catálogo. Cada bloque Group de nivel
 * superior o separador <!-- cb-snap --> crea una sección snap.
 *
 * @package PronteraTheme
 */

get_header(); ?>

<main id="cb-catalog" class="cb-static-page" role="main">
    <?php do_action('prontera_before_page_content'); ?>

    <?php while (have_posts()): the_post(); ?>
        <?php
        // the_content() pasa por el filtro prontera_auto_snap_sections
        // que wrappea automáticamente el contenido en secciones snap
        the_content();
        ?>
    <?php endwhile; ?>

    <?php do_action('prontera_after_page_content'); ?>
</main>

<?php get_footer(); ?>
