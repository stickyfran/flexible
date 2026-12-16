<?php
/**
 * PronteraTheme — Scroll Snap System
 *
 * Divide automáticamente el contenido de páginas estáticas en secciones
 * que hacen snap al scroll, idéntico al comportamiento del catálogo.
 *
 * Tres modos de crear secciones:
 * 1. Bloques Group de Gutenberg con clase "cb-page-section" (manual)
 * 2. Comentarios HTML <!-- cb-snap --> como separadores (manual)
 * 3. Auto-detección: cada bloque Group/Cover/Columns de nivel superior (automático)
 *
 * @package PronteraTheme
 */

if (!defined('ABSPATH')) { exit; }

/**
 * Filtro de contenido que wrappea secciones en contenedores snap.
 * Solo se aplica en páginas (no posts, no catálogo).
 */
add_filter('the_content', 'prontera_auto_snap_sections', 5);
function prontera_auto_snap_sections($content) {
    // Solo en páginas del frontend (no admin, no catálogo)
    if (is_admin() || !is_page() || prontera_is_catalog_route()) {
        return $content;
    }

    // Si el contenido ya no tiene nada, retornar vacío
    $content = trim($content);
    if (empty($content)) {
        return $content;
    }

    $post_id   = get_the_ID();
    $post_mod  = get_the_modified_time('U') ?: '0';
    $cache_key = 'pn_snap_' . $post_id . '_' . $post_mod;
    $cached    = get_transient($cache_key);
    if ($cached !== false && is_string($cached)) {
        return $cached;
    }

    $output = '';

    // ─── Modo 1: Separadores <!-- cb-snap --> ───
    if (strpos($content, '<!-- cb-snap -->') !== false) {
        $sections = preg_split('/<!--\s*cb-snap\s*-->/', $content);
        foreach ($sections as $i => $section) {
            $section = trim($section);
            if (empty($section)) continue;
            $output .= '<section class="cb-row cb-page-section" data-section="' . esc_attr($i) . '">'
                     . '<div class="cb-page-content">' . $section . '</div>'
                     . '</section>';
        }
        set_transient($cache_key, $output, 7 * DAY_IN_SECONDS);
        return $output;
    }

    // ─── Modo 2: Auto-detección de bloques de nivel superior ───
    // Si hay bloques Group con la clase cb-page-section, el usuario ya los definió
    if (strpos($content, 'cb-page-section') !== false) {
        $output = prontera_ensure_sections($content);
        set_transient($cache_key, $output, 7 * DAY_IN_SECONDS);
        return $output;
    }

    // ─── Modo 3: Wrappear todo en una sola sección ───
    // Si no hay separadores ni secciones explícitas, crear una sola sección
    $output = '<section class="cb-row cb-page-section" data-section="0">'
            . '<div class="cb-page-content">' . $content . '</div>'
            . '</section>';
    set_transient($cache_key, $output, 7 * DAY_IN_SECONDS);
    return $output;
}

/**
 * Asegura que todo el contenido esté dentro de secciones snap.
 * El contenido que ya tiene clase cb-page-section se deja intacto.
 * El contenido suelto entre secciones se wrappea en una sección nueva.
 */
function prontera_ensure_sections($content) {
    // Usar DOMDocument para parsear
    $doc = new DOMDocument();
    // Suprimir warnings de HTML5
    libxml_use_internal_errors(true);
    $encoded = function_exists('mb_convert_encoding') ? mb_convert_encoding($content, 'HTML-ENTITIES', 'UTF-8') : $content;
    $doc->loadHTML(
        '<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=UTF-8"></head><body>' . $encoded . '</body></html>',
        LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
    );
    libxml_clear_errors();

    $body = $doc->getElementsByTagName('body')->item(0);
    if (!$body) return $content;

    $output = '';
    $buffer = '';
    $section_idx = 0;

    foreach ($body->childNodes as $node) {
        $html = $doc->saveHTML($node);

        // Si es un elemento con clase cb-page-section, flush buffer y agregar
        if ($node instanceof DOMElement) {
            $classes = $node->getAttribute('class') ?? '';
            if (strpos($classes, 'cb-page-section') !== false) {
                // Flush buffer como sección
                if (trim($buffer)) {
                    $output .= '<section class="cb-row cb-page-section" data-section="' . $section_idx . '">'
                             . '<div class="cb-page-content">' . $buffer . '</div>'
                             . '</section>';
                    $section_idx++;
                    $buffer = '';
                }
                // Agregar la sección existente con las clases cb-row
                // Agregar cb-row si no la tiene
                if (strpos($classes, 'cb-row') === false) {
                    $node->setAttribute('class', 'cb-row ' . $classes);
                }
                $node->setAttribute('data-section', $section_idx);
                $output .= $doc->saveHTML($node);
                $section_idx++;
                continue;
            }
        }

        $buffer .= $html;
    }

    // Flush remaining buffer
    if (trim($buffer)) {
        $output .= '<section class="cb-row cb-page-section" data-section="' . $section_idx . '">'
                 . '<div class="cb-page-content">' . $buffer . '</div>'
                 . '</section>';
    }

    return $output;
}
