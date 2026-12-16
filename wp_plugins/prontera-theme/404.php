<?php
/**
 * PronteraTheme — 404 Page
 * @package PronteraTheme
 */

get_header(); ?>

<main id="cb-catalog" class="cb-static-page" role="main">
    <section class="cb-row cb-page-section" data-section="0">
        <div class="cb-page-content" style="text-align: center;">
            <p style="font-size: 8rem; font-weight: 900; color: var(--cb-accent); line-height: 1; margin-bottom: 0.5rem;">404</p>
            <h1 style="font-size: 1.5rem; font-weight: 600; margin-bottom: 1rem;">Página no encontrada</h1>
            <p style="color: rgba(255,255,255,0.5); margin-bottom: 2rem;">
                La página que buscás no existe o fue movida.
            </p>
            <a href="<?php echo esc_url(home_url('/')); ?>" 
               class="cb-cat-pill active" 
               style="display: inline-flex; padding: 12px 28px; font-size: 14px; font-weight: 700; border-radius: 8px;">
                ← Volver al catálogo
            </a>
        </div>
    </section>
</main>

<?php get_footer(); ?>
