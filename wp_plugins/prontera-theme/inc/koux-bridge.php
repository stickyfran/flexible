<?php
/**
 * PronteraTheme — Koux Plugin Bridge
 *
 * Sincroniza las variables CSS del plugin Koux con el tema.
 * El plugin define colores, tipografía, y dimensiones en su panel de admin.
 * Este bridge las inyecta como CSS custom properties en :root para que
 * las páginas estáticas compartan el mismo sistema de diseño.
 *
 * @package PronteraTheme
 */

if (!defined('ABSPATH')) { exit; }

/**
 * Genera las CSS variables compartidas leyendo las opciones del plugin Koux.
 * Se inyecta DENTRO del bloque prontera-critical en <head>.
 */
add_action('wp_head', 'prontera_bridge_css_variables', 2);
function prontera_bridge_css_variables() {
    // No inyectar en rutas de catálogo (el plugin ya las define)
    if (prontera_is_catalog_route()) {
        return;
    }

    // Si el plugin no está activo, usar defaults
    if (!class_exists('Koux_Catalogo_Beta')) {
        echo '<style id="prontera-vars">' . "\n";
        echo ':root {';
        echo '--cb-bg: #0a0a0a;';
        echo '--cb-card-bg: #141414;';
        echo '--cb-text: #ffffff;';
        echo '--cb-accent: #c9a84c;';
        echo '--cb-price: #a8f0c6;';
        echo '--cb-installment: #FFD700;';
        echo '--cb-header-bg: #0a0a0a;';
        echo "--cb-font: 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif;";
        echo '--cb-fw-title: 600;';
        echo '--cb-fs-title: 13px;';
        echo '--cb-fs-price: 17px;';
        echo '--cb-radius: 10px;';
        echo '--cb-header-h: 52px;';
        echo '--cb-header-h-dt: 140px;';
        echo '--cb-gap: 6px;';
        echo '--cb-peek-factor: 0.94;';
        echo '--cb-anim-duration: 0.45s;';
        echo '}';
        echo "\n" . '</style>' . "\n";
        return;
    }

    $opts = Koux_Catalogo_Beta::get_options();

    // Mapeo exacto de las mismas variables que usa catalogo-beta.php (líneas 241-295)
    $font      = $opts['catalogo_beta_font_family'] ?? 'Inter';
    $peek_map  = ['none' => '1.0', 'subtle' => '0.94', 'medium' => '0.88', 'large' => '0.82'];
    $sneak     = $opts['catalogo_beta_sneak_peek'] ?? 'subtle';
    $peek      = $peek_map[$sneak] ?? '0.94';

    $scale_title_dt = intval($opts['catalogo_beta_scale_title_desktop'] ?? intval($opts['catalogo_beta_desktop_font_scale'] ?? 40));
    $scale_price_dt = intval($opts['catalogo_beta_scale_price_desktop'] ?? intval($opts['catalogo_beta_desktop_font_scale'] ?? 40));
    $scale_aux_dt   = intval($opts['catalogo_beta_scale_aux_desktop']   ?? intval($opts['catalogo_beta_desktop_font_scale'] ?? 40));

    $vars = [
        '--cb-bg'                   => $opts['catalogo_beta_bg_color'] ?? '#0a0a0a',
        '--cb-card-bg'              => $opts['catalogo_beta_card_bg'] ?? '#141414',
        '--cb-text'                 => $opts['catalogo_beta_text_color'] ?? '#ffffff',
        '--cb-accent'               => $opts['catalogo_beta_accent_color'] ?? '#c9a84c',
        '--cb-price'                => $opts['catalogo_beta_price_color'] ?? '#a8f0c6',
        '--cb-installment'          => $opts['catalogo_beta_installment_color'] ?? '#FFD700',
        '--cb-header-bg'            => $opts['catalogo_beta_header_bg'] ?? '#0a0a0a',
        '--cb-font'                 => "'{$font}', -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif",
        '--cb-fw-title'             => $opts['catalogo_beta_font_weight_title'] ?? '600',
        '--cb-fs-title'             => intval($opts['catalogo_beta_font_size_title'] ?? 13) . 'px',
        '--cb-fs-price'             => intval($opts['catalogo_beta_font_size_price'] ?? 17) . 'px',
        '--cb-radius'               => intval($opts['catalogo_beta_border_radius'] ?? 10) . 'px',
        '--cb-cols'                 => intval($opts['catalogo_beta_columns_desktop'] ?? 3),
        '--cb-cols-mb'              => intval($opts['catalogo_beta_columns_mobile'] ?? 2),
        '--cb-rows-dt'              => intval($opts['catalogo_beta_rows_desktop'] ?? 1),
        '--cb-rows-mb'              => intval($opts['catalogo_beta_rows_mobile'] ?? 1),
        '--cb-gap'                  => '6px',
        '--cb-header-h'             => intval($opts['catalogo_beta_header_height_mobile'] ?? 52) . 'px',
        '--cb-header-h-dt'          => intval($opts['catalogo_beta_header_height_desktop'] ?? 140) . 'px',
        '--cb-header-px-mb'         => intval($opts['catalogo_beta_header_padding_x_mb'] ?? 12) . 'px',
        '--cb-header-px-dt'         => intval($opts['catalogo_beta_header_padding_x_dt'] ?? 32) . 'px',
        '--cb-header-gap-mb'        => intval($opts['catalogo_beta_header_gap_mb'] ?? 8) . 'px',
        '--cb-header-gap-dt'        => intval($opts['catalogo_beta_header_gap_dt'] ?? 20) . 'px',
        '--cb-header-bg-static'     => $opts['catalogo_beta_header_bg_static'] ?? 'linear-gradient(180deg, rgba(10, 10, 10, 0.85) 0%, rgba(10, 10, 10, 0.35) 70%, rgba(10, 10, 10, 0) 100%)',
        '--cb-header-bg-scrolled'   => $opts['catalogo_beta_header_bg_scrolled'] ?? 'rgba(10, 10, 10, 0.88)',
        '--cb-header-blur-static'   => intval($opts['catalogo_beta_header_blur_static'] ?? 16) . 'px',
        '--cb-header-blur-scrolled' => intval($opts['catalogo_beta_header_blur_scrolled'] ?? 20) . 'px',
        '--cb-header-border-color'  => (!isset($opts['catalogo_beta_header_border_bottom']) || !empty($opts['catalogo_beta_header_border_bottom'])) 
                                       ? ($opts['catalogo_beta_header_border_color'] ?? 'rgba(255, 255, 255, 0.08)') 
                                       : 'transparent',
        '--cb-img-ratio'            => str_replace('/', ' / ', $opts['catalogo_beta_image_ratio'] ?? '4/5'),
        '--cb-img-fit'              => $opts['catalogo_beta_image_fit'] ?? 'cover',
        '--cb-img-bg'               => $opts['catalogo_beta_image_bg'] ?? '#1a1a2e',
        '--cb-text-align'           => $opts['catalogo_beta_text_align'] ?? 'left',
        '--cb-peek-factor'          => $peek,
        '--cb-anim-duration'        => floatval($opts['catalogo_beta_anim_duration'] ?? 0.45) . 's',
        '--cb-dt-scale-title'       => round(1 + ($scale_title_dt / 100), 2),
        '--cb-dt-scale-price'       => round(1 + ($scale_price_dt / 100), 2),
        '--cb-dt-scale-aux'         => round(1 + ($scale_aux_dt / 100), 2),
        '--cb-logo-collapsed-size'  => intval($opts['catalogo_beta_logo_collapsed_size'] ?? 22) . 'px',
    ];

    echo '<style id="prontera-vars">' . "\n" . ':root {' . "\n";
    foreach ($vars as $prop => $val) {
        $safe_prop = preg_replace('/[^a-zA-Z0-9\-_]/', '', (string)$prop);
        $safe_val  = esc_attr(wp_strip_all_tags((string)$val));
        echo "  {$safe_prop}: {$safe_val};\n";
    }
    echo "}\n</style>\n";
}

/**
 * Carga las Google Fonts configuradas en el plugin (las mismas que catalogo-beta.php usa).
 */
add_action('wp_head', 'prontera_bridge_google_fonts', 3);
function prontera_bridge_google_fonts() {
    if (prontera_is_catalog_route()) {
        return;
    }

    $gfonts_map = [
        'Inter'             => 'Inter:wght@100;200;300;400;500;600;700;800',
        'Outfit'            => 'Outfit:wght@100;200;300;400;500;600;700;800',
        'Space Grotesk'     => 'Space+Grotesk:wght@300;400;500;600;700',
        'Roboto'            => 'Roboto:wght@100;300;400;500;700',
        'DM Sans'           => 'DM+Sans:wght@100;200;300;400;500;600;700',
        'Plus Jakarta Sans' => 'Plus+Jakarta+Sans:wght@200;300;400;500;600;700;800',
        'Montserrat'        => 'Montserrat:wght@100;200;300;400;500;600;700;800;900',
    ];

    $font       = 'Inter';
    $swipe_font = 'Montserrat';

    if (class_exists('Koux_Catalogo_Beta')) {
        $opts       = Koux_Catalogo_Beta::get_options();
        $font       = $opts['catalogo_beta_font_family'] ?? 'Inter';
        $swipe_font = $opts['catalogo_beta_swipe_font_family'] ?? 'Montserrat';
    }

    $fonts = array_unique([$font, $swipe_font]);
    $queries = [];
    foreach ($fonts as $f) {
        if (isset($gfonts_map[$f])) {
            $queries[] = $gfonts_map[$f];
        }
    }

    if (empty($queries)) return;

    $query = implode('&family=', $queries);

    echo '<link rel="preconnect" href="https://fonts.googleapis.com">' . "\n";
    echo '<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>' . "\n";
    echo '<link href="https://fonts.googleapis.com/css2?family=' . esc_attr($query) . '&display=swap" rel="stylesheet">' . "\n";
}

/**
 * Renderiza el header unificado Koux.
 * Se hookea a 'prontera_header' para que el header sea idéntico
 * al del catálogo (líneas 2952-3000 de catalogo-beta.php).
 */
add_action('prontera_header', 'prontera_render_koux_header');
function prontera_render_koux_header() {
    if (class_exists('Prontera_Header')) {
        Prontera_Header::render('theme');
        return;
    }

    if (!class_exists('Koux_Catalogo_Beta')) {
        // Fallback: header mínimo sin el plugin
        echo '<div id="cb-logo"><a href="' . esc_url(home_url('/')) . '"><span class="cb-logo-text">' . get_bloginfo('name') . '</span></a></div>';
        return;
    }

    $opts       = Koux_Catalogo_Beta::get_options();
    $show_cats  = !empty($opts['catalogo_beta_show_category_filter']);
    $logo_merge = !isset($opts['catalogo_beta_logo_merge']) || !empty($opts['catalogo_beta_logo_merge']);

    // Obtener items de navegación (categorías + páginas custom)
    $categories   = $show_cats ? Koux_Catalogo_Beta::get_categories() : [];
    $custom_pages = Koux_Catalogo_Beta::get_custom_pages();
    $all_cfg      = Koux_Catalogo_Beta::get_all_category_config();

    $nav_items = [];
    if ($all_cfg['enabled']) {
        $all_item = new stdClass();
        $all_item->is_page      = false;
        $all_item->slug         = 'all';
        $all_item->custom_label = $all_cfg['label'];
        $all_item->custom_order = intval($all_cfg['order'] ?? 0);
        $nav_items[] = $all_item;
    }
    foreach ($categories as $cat) {
        $cat->is_page = false;
        $nav_items[]  = $cat;
    }
    foreach ($custom_pages as $page) {
        $nav_items[] = $page;
    }
    usort($nav_items, function($a, $b) {
        return $a->custom_order <=> $b->custom_order;
    });

    // Detectar item activo
    $current_page_id = is_page() ? get_the_ID() : 0;
    $qo              = get_queried_object();
    $current_cat     = (is_product_category() && $qo && isset($qo->slug)) ? $qo->slug : '';

    // ─── Logo ───
    $is_home = (is_front_page() || is_home());
    $logo_classes = $logo_merge ? 'has-merge' : '';
    if ($is_home) {
        $logo_classes .= ' active';
    }
    ?>
    <div id="cb-logo" class="<?php echo esc_attr(trim($logo_classes)); ?>">
        <a href="<?php echo esc_url(home_url('/')); ?>" title="<?php echo esc_attr(get_bloginfo('name')); ?>">
            <span class="cb-logo-text"><?php bloginfo('name'); ?></span>
            <?php if ($logo_merge): ?>
                <?php
                $custom_logo_id = get_theme_mod('custom_logo');
                $logo_src = $custom_logo_id ? wp_get_attachment_image_url($custom_logo_id, 'full') : (function_exists('get_site_icon_url') && get_site_icon_url() ? get_site_icon_url() : '');
                if (empty($logo_src)) {
                    $logo_src = get_template_directory_uri() . '/assets/img/logo.png';
                }
                ?>
                <img class="cb-logo-icon" src="<?php echo esc_url($logo_src); ?>" alt="<?php echo esc_attr(get_bloginfo('name')); ?> Logo">
            <?php endif; ?>
        </a>
    </div>

    <?php if ($show_cats && !empty($nav_items)): ?>
    <div id="cb-logo-sep"></div>
    <nav id="cb-categories" aria-label="Navegación del sitio">
        <?php foreach ($nav_items as $item):
            // Determinar si está activo
            $active = '';
            if (!empty($item->is_page)):
                if (isset($item->page_id) && $item->page_id == $current_page_id) {
                    $active = ' active';
                }
                $url = get_permalink($item->page_id);
                ?>
                <a href="<?php echo esc_url($url); ?>" 
                   class="cb-cat-pill cb-page-pill<?php echo $active; ?>"
                   data-slug="<?php echo esc_attr($item->slug); ?>">
                    <?php echo esc_html($item->custom_label); ?>
                </a>
            <?php else:
                if ($item->slug === 'all' && (is_front_page() || is_home())) {
                    $active = ' active';
                } elseif ($item->slug === $current_cat) {
                    $active = ' active';
                }
                // Las categorías del catálogo linquean al home (SPA)
                $url = $item->slug === 'all' 
                    ? home_url('/') 
                    : home_url('/categoria-producto/' . $item->slug . '/');
                ?>
                <a href="<?php echo esc_url($url); ?>" 
                   class="cb-cat-pill<?php echo $active; ?>"
                   data-slug="<?php echo esc_attr($item->slug); ?>">
                    <?php echo esc_html($item->custom_label ?? $item->name); ?>
                </a>
            <?php endif; ?>
        <?php endforeach; ?>
    </nav>
    <?php endif; ?>

    <?php
    // ─── Carrito ───
    $cart_url   = function_exists('wc_get_cart_url') ? wc_get_cart_url() : home_url('/carrito/');
    $cart_count = (function_exists('WC') && WC()->cart) ? WC()->cart->get_cart_contents_count() : 0;
    ?>
    <a id="cb-cart" href="<?php echo esc_url($cart_url); ?>" title="Ver Carrito de Compras">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <circle cx="9" cy="21" r="1"/><circle cx="20" cy="21" r="1"/>
            <path d="M1 1h4l2.68 13.39a2 2 0 0 0 2 1.61h9.72a2 2 0 0 0 2-1.61L23 6H6"/>
        </svg>
        <?php if ($cart_count > 0): ?>
            <span class="cb-cart-badge"><?php echo esc_html($cart_count); ?></span>
        <?php endif; ?>
    </a>
    <?php
}
