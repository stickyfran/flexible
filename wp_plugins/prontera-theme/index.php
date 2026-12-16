<?php
/**
 * PronteraTheme — Index (Fallback Template)
 *
 * Si el plugin Koux no está activo y esta es la home page,
 * muestra un mensaje simple. En producción, el plugin intercepta
 * todas las rutas del catálogo vía template_include.
 *
 * @package PronteraTheme
 */

get_header(); ?>

<main id="cb-catalog" class="cb-static-page" role="main">
    <section class="cb-row cb-page-section">
        <div class="cb-page-content">
            <?php if (have_posts()): ?>
                <?php while (have_posts()): the_post(); ?>
                    <article <?php post_class(); ?>>
                        <h2><a href="<?php the_permalink(); ?>"><?php the_title(); ?></a></h2>
                        <div class="entry-summary"><?php the_excerpt(); ?></div>
                    </article>
                <?php endwhile; ?>
            <?php else: ?>
                <div style="text-align: center; padding: 4rem 2rem;">
                    <h1 style="color: var(--cb-accent); font-size: 2rem;">KOUX</h1>
                    <p style="opacity: 0.6; margin-top: 1rem;">Catálogo cargando...</p>
                </div>
            <?php endif; ?>
        </div>
    </section>
</main>

<?php get_footer(); ?>
