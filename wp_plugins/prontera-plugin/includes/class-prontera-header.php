<?php
/**
 * Prontera Header — Motor Centralizado y Unificado de Navegación para Prontera SPA.
 *
 * Provee una fuente de verdad única para el renderizado del Header en:
 * - Catálogo SPA (catalogo-beta.php)
 * - Tema Prontera (header.php / koux-bridge.php)
 * - Pasarela Checkout Koux (checkout-koux.php)
 * - Módulos individuales de experiencia (Videacao, Pixelizado, Nosotros)
 *
 * Soporta todas las disposiciones (Layout Engine), efectos de hover (Gravitacional, Escala, Minimal),
 * estados colapsables de logotipo responsivo (Desktop/Móvil), y separación de categorías vs experiencia.
 *
 * @package PronteraPlugin
 */

if (!defined('ABSPATH')) { exit; }

class Prontera_Header {

    /**
     * Retorna todas las opciones del header parseadas con sus valores por defecto seguros.
     */
    public static function get_options() {
        $spa_opts = class_exists('Koux_Catalogo_Beta') ? Koux_Catalogo_Beta::get_options() : get_option('prontera_spa_options', []);
        return $spa_opts;
    }

    /**
     * Retorna la lista ordenada de elementos de navegación para el header.
     * Clasifica los ítems en 'store' (categorías de producto) y 'brand' (módulos multimedia y páginas).
     */
    public static function get_nav_items() {
        $opts       = self::get_options();
        $show_cats  = !empty($opts['catalogo_beta_show_category_filter']);
        if (!$show_cats) {
            return [
                'all'   => [],
                'store' => [],
                'brand' => [],
            ];
        }

        $categories   = class_exists('Koux_Catalogo_Beta') ? Koux_Catalogo_Beta::get_categories() : [];
        $custom_pages = class_exists('Koux_Catalogo_Beta') ? Koux_Catalogo_Beta::get_custom_pages() : [];
        $all_cfg      = class_exists('Koux_Catalogo_Beta') ? Koux_Catalogo_Beta::get_all_category_config() : ['enabled' => true, 'label' => 'Todos', 'order' => 10];
        $index_cfg    = class_exists('Koux_Catalogo_Beta') ? Koux_Catalogo_Beta::get_index_category_config() : ['enabled' => false, 'label' => 'Inicio', 'order' => 0];

        $nav_items = [];

        // 1. Pestaña Índice (si está habilitada)
        if (!empty($index_cfg['enabled'])) {
            $idx_item = new stdClass();
            $idx_item->is_page      = false;
            $idx_item->is_index     = true;
            $idx_item->group        = 'store';
            $idx_item->slug         = 'index';
            $idx_item->name         = $index_cfg['label'];
            $idx_item->custom_label = $index_cfg['label'];
            $idx_item->custom_order = intval($index_cfg['order'] ?? 0);
            $idx_item->visibility   = $index_cfg['visibility'] ?? 'both';
            $idx_item->url          = home_url('/');
            $nav_items[] = $idx_item;
        }

        // 2. Filtro Todos
        if (!empty($all_cfg['enabled'])) {
            $all_item = new stdClass();
            $all_item->is_page      = false;
            $all_item->is_index     = false;
            $all_item->group        = 'store';
            $all_item->slug         = 'all';
            $all_item->name         = $all_cfg['label'];
            $all_item->custom_label = $all_cfg['label'];
            $all_item->custom_order = intval($all_cfg['order'] ?? 10);
            $all_item->visibility   = $all_cfg['visibility'] ?? 'both';
            $all_item->url          = home_url('/');
            $nav_items[] = $all_item;
        }

        // 3. Categorías de WooCommerce
        foreach ($categories as $cat) {
            $cat->is_page  = false;
            $cat->is_index = false;
            $cat->group    = 'store';
            $cat->url      = home_url('/categoria-producto/' . $cat->slug . '/');
            $nav_items[]   = $cat;
        }

        // 4. Páginas personalizadas y módulos (Videacao, Pixelizado, Nosotros, WP Pages)
        foreach ($custom_pages as $page) {
            $page->group = 'brand';
            $nav_items[] = $page;
        }

        // Ordenar según custom_order ascendente
        usort($nav_items, function($a, $b) {
            return ($a->custom_order ?? 0) <=> ($b->custom_order ?? 0);
        });

        $store_items = [];
        $brand_items = [];
        foreach ($nav_items as $it) {
            if (($it->group ?? 'store') === 'brand') {
                $brand_items[] = $it;
            } else {
                $store_items[] = $it;
            }
        }

        return [
            'all'   => $nav_items,
            'store' => $store_items,
            'brand' => $brand_items,
        ];
    }

    /**
     * Renderiza el markup HTML completo del Header Unificado.
     *
     * @param string $context Contexto de ejecución: 'spa' | 'theme' | 'checkout'
     * @param string $initial_cat_slug Categoría activa por defecto ('all', 'index', o slug específico)
     */
    public static function render($context = 'spa', $initial_cat_slug = 'all') {
        $opts = self::get_options();

        // ─── Variables de Configuración de Header ───
        $hdr_layout      = $opts['catalogo_beta_header_layout'] ?? 'left_logo';
        $hdr_btn_dt      = $opts['catalogo_beta_header_button_style_dt'] ?? 'minimal';
        $hdr_btn_mb      = $opts['catalogo_beta_header_button_style_mb'] ?? 'inherit';
        $pills_shape     = $opts['catalogo_beta_header_pills_shape'] ?? 'pill';
        $pills_glow_in   = !empty($opts['catalogo_beta_header_pills_glow_inner']);
        $menu_hover_eff  = $opts['catalogo_beta_menu_hover_effect'] ?? 'none';
        $show_cats       = !empty($opts['catalogo_beta_show_category_filter']);

        // Topbar
        $hdr_topbar_on   = !empty($opts['catalogo_beta_header_topbar_enabled']);
        $hdr_topbar_text = $opts['catalogo_beta_header_topbar_text'] ?? 'Envíos a todo el país | 6 Cuotas Sin Interés';

        // Logotipo Desktop & Móvil
        $default_koux_logo   = 'https://koux.com.ar/wp-content/uploads/2024/02/LogoBlancoTransparente-1.png';

        $logo_dt_type        = $opts['catalogo_beta_logo_desktop_type'] ?? 'image_only';
        $logo_dt_img_url     = !empty($opts['catalogo_beta_logo_desktop_img_url']) ? $opts['catalogo_beta_logo_desktop_img_url'] : ($opts['catalogo_beta_logo_img_url'] ?? '');
        $logo_dt_text        = $opts['catalogo_beta_logo_desktop_text'] ?? '';
        $logo_dt_tagline     = $opts['catalogo_beta_logo_desktop_tagline'] ?? 'ARGENTINA';
        $logo_dt_size        = intval($opts['catalogo_beta_logo_desktop_size'] ?? 44);
        $logo_dt_merge       = !isset($opts['catalogo_beta_logo_desktop_merge']) || !empty($opts['catalogo_beta_logo_desktop_merge']);
        $logo_dt_col_type    = $opts['catalogo_beta_logo_desktop_collapsed_type'] ?? 'image_only';
        $logo_dt_col_img_url = !empty($opts['catalogo_beta_logo_desktop_collapsed_img_url']) ? $opts['catalogo_beta_logo_desktop_collapsed_img_url'] : (!empty($opts['catalogo_beta_logo_icon_url']) ? $opts['catalogo_beta_logo_icon_url'] : $default_koux_logo);
        $logo_dt_col_text    = $opts['catalogo_beta_logo_desktop_collapsed_text'] ?? '';
        $logo_dt_col_size    = intval($opts['catalogo_beta_logo_desktop_collapsed_size'] ?? 36);

        // Logotipo Mobile
        $logo_mb_type        = $opts['catalogo_beta_logo_mobile_type'] ?? 'image_only';
        $logo_mb_img_url     = !empty($opts['catalogo_beta_logo_mobile_img_url']) ? $opts['catalogo_beta_logo_mobile_img_url'] : (!empty($opts['catalogo_beta_logo_img_url']) ? $opts['catalogo_beta_logo_img_url'] : $default_koux_logo);
        $logo_mb_text        = $opts['catalogo_beta_logo_mobile_text'] ?? '';
        $logo_mb_tagline     = $opts['catalogo_beta_logo_mobile_tagline'] ?? 'ARGENTINA';
        $logo_mb_size        = intval($opts['catalogo_beta_logo_mobile_size'] ?? 36);
        $logo_mb_merge       = !isset($opts['catalogo_beta_logo_mobile_merge']) || !empty($opts['catalogo_beta_logo_mobile_merge']);
        $logo_mb_col_type    = $opts['catalogo_beta_logo_mobile_collapsed_type'] ?? 'image_only';
        $logo_mb_col_img_url = !empty($opts['catalogo_beta_logo_mobile_collapsed_img_url']) ? $opts['catalogo_beta_logo_mobile_collapsed_img_url'] : (!empty($opts['catalogo_beta_logo_icon_url']) ? $opts['catalogo_beta_logo_icon_url'] : $default_koux_logo);
        $logo_mb_col_text    = $opts['catalogo_beta_logo_mobile_collapsed_text'] ?? '';
        $logo_mb_col_size    = intval($opts['catalogo_beta_logo_mobile_collapsed_size'] ?? 30);

        // Fallbacks de imagen si están vacíos
        $custom_logo_id = get_theme_mod('custom_logo');
        $site_icon_url  = function_exists('get_site_icon_url') && get_site_icon_url() ? get_site_icon_url() : '';
        $wp_logo_url    = $custom_logo_id ? wp_get_attachment_image_url($custom_logo_id, 'full') : ($site_icon_url ?: $default_koux_logo);

        if (empty($logo_dt_img_url)) $logo_dt_img_url = $wp_logo_url;
        if (empty($logo_dt_col_img_url)) $logo_dt_col_img_url = $default_koux_logo;
        if (empty($logo_mb_img_url)) $logo_mb_img_url = $default_koux_logo;
        if (empty($logo_mb_col_img_url)) $logo_mb_col_img_url = $default_koux_logo;

        // Efectos e interacciones de Logo
        $logo_fold_eff     = $opts['catalogo_beta_logo_fold_effect'] ?? 'fade_shrink';
        $logo_interact_m   = !empty($opts['catalogo_beta_logo_interaction_mode']) ? $opts['catalogo_beta_logo_interaction_mode'] : ($opts['catalogo_beta_logo_interact_mode'] ?? 'scroll_auto');
        $logo_type         = ($logo_dt_type === 'text_only') ? 'text_only' : 'icon_only';

        // Mayorista
        $is_wholesale      = class_exists('Koux_Catalogo_Beta') ? Koux_Catalogo_Beta::is_wholesale_mode() : false;
        $ws_opts           = get_option('koux_wc_sync_options', []);
        $ws_advisor_header_btn = !empty($opts['wholesale_advisor_header_btn']) || !empty($ws_opts['wholesale_advisor_header_btn']);
        $ws_advisor_phone  = !empty($opts['wholesale_advisor_phone']) ? $opts['wholesale_advisor_phone'] : ($ws_opts['wholesale_advisor_phone'] ?? '');
        $ws_advisor_text   = !empty($opts['wholesale_advisor_text']) ? $opts['wholesale_advisor_text'] : ($ws_opts['wholesale_advisor_text'] ?? 'Asesor Mayorista');
        $ws_advisor_icon   = !empty($opts['wholesale_advisor_icon']) ? $opts['wholesale_advisor_icon'] : ($ws_opts['wholesale_advisor_icon'] ?? 'whatsapp');
        $ws_advisor_display= !empty($opts['wholesale_advisor_display']) ? $opts['wholesale_advisor_display'] : ($ws_opts['wholesale_advisor_display'] ?? 'icon_text');
        $ws_advisor_bg_color = !empty($opts['wholesale_advisor_bg_color']) ? $opts['wholesale_advisor_bg_color'] : ($ws_opts['wholesale_advisor_bg_color'] ?? '#00d4aa');
        $ws_advisor_txt_color= !empty($opts['wholesale_advisor_txt_color']) ? $opts['wholesale_advisor_txt_color'] : ($ws_opts['wholesale_advisor_txt_color'] ?? '#000000');
        $ws_clean_phone    = preg_replace('/[^0-9]/', '', (string)$ws_advisor_phone);
        $ws_advisor_url    = !empty($ws_clean_phone) ? 'https://wa.me/' . $ws_clean_phone . '?text=' . urlencode('Hola! Quiero comunicarme con un asesor de ventas mayorista.') : '#';

        $ws_banner_enabled = !empty($opts['wholesale_top_banner_enabled']) || !empty($ws_opts['wholesale_top_banner_enabled']);
        $ws_banner_title   = !empty($opts['wholesale_top_banner_title']) ? $opts['wholesale_top_banner_title'] : ($ws_opts['wholesale_top_banner_title'] ?? 'Portal Mayorista KOUX');
        $ws_banner_disc    = !empty($opts['wholesale_top_banner_desc']) ? $opts['wholesale_top_banner_desc'] : ($ws_opts['wholesale_top_banner_desc'] ?? 'Precios exclusivos por bulto cerrado.');
        $ws_banner_btn_txt = !empty($opts['wholesale_top_banner_btn_text']) ? $opts['wholesale_top_banner_btn_text'] : ($ws_opts['wholesale_top_banner_btn_text'] ?? 'Contactar Asesor');
        $ws_banner_btn_url = $ws_advisor_url;
        $ws_color          = !empty($opts['wholesale_accent_color']) ? $opts['wholesale_accent_color'] : ($ws_opts['wholesale_accent_color'] ?? '#00d4aa');

        // Navegación
        $nav_data  = self::get_nav_items();
        $nav_items = $nav_data['all'];

        // En contexto no SPA (ej. checkout o tema tradicional), los ítems se renderizan como links <a>
        $is_spa_mode = ($context === 'spa');

        // Clases del Header
        $header_classes = [
            'cb-btn-style-' . esc_attr($hdr_btn_dt),
            'cb-btn-style-mb-' . esc_attr($hdr_btn_mb),
            'cb-pill-shape-' . esc_attr($pills_shape),
            ($pills_glow_in ? 'cb-pill-glow-inner' : 'cb-pill-no-glow-inner'),
            'cb-layout-' . esc_attr($hdr_layout),
            'cb-menu-hover-' . esc_attr($menu_hover_eff),
            'cb-logo-type-' . esc_attr($logo_type),
            'cb-fold-' . esc_attr($logo_fold_eff),
            'cb-interact-' . esc_attr($logo_interact_m),
            'pn-header-unified',
        ];
        ?>

        <?php if ($hdr_topbar_on || $hdr_layout === 'double_header'): ?>
        <div class="cb-header-topbar">
            <div class="cb-topbar-content">
                <span><?php echo esc_html($hdr_topbar_text); ?></span>
                <?php if ($is_wholesale && !empty($ws_clean_phone)): ?>
                <a href="<?php echo esc_url($ws_advisor_url); ?>" target="_blank" rel="noopener" class="cb-topbar-ws-link">
                    <span>💬 Asesor WhatsApp</span>
                </a>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

        <!-- ─── Header Unificado Prontera ────────────────────────────────── -->
        <header id="cb-header" class="<?php echo esc_attr(implode(' ', $header_classes)); ?>" role="banner">

            <?php
            // Helper para renderizar el bloque del Logo
            $render_logo_html = function() use (
                $logo_dt_merge, $logo_mb_merge, $logo_dt_type, $logo_dt_img_url, $logo_dt_text, $logo_dt_tagline, $logo_dt_size,
                $logo_dt_col_type, $logo_dt_col_img_url, $logo_dt_col_text, $logo_dt_col_size,
                $logo_mb_type, $logo_mb_img_url, $logo_mb_text, $logo_mb_tagline, $logo_mb_size,
                $logo_mb_col_type, $logo_mb_col_img_url, $logo_mb_col_text, $logo_mb_col_size,
                $is_spa_mode, $initial_cat_slug
            ) {
                $is_home_active = is_front_page() || is_home();
                $logo_container_class = ($logo_dt_merge || $logo_mb_merge) ? 'has-merge' : '';
                if ($is_home_active && (!$is_spa_mode || empty($initial_cat_slug) || $initial_cat_slug === 'index')) {
                    $logo_container_class .= ' active';
                }
                ?>
                <div id="cb-logo" class="<?php echo esc_attr(trim($logo_container_class)); ?>">
                    <a href="<?php echo $is_spa_mode ? '#' : esc_url(home_url('/')); ?>" id="cb-logo-link" title="Ver Página de Inicio (Portada)">

                        <!-- 🖥DESKTOP LOGO VIEW (> 768px) -->
                        <div class="cb-logo-view cb-logo-view--desktop <?php echo $logo_dt_merge ? 'has-desktop-merge' : ''; ?>">
                            <!-- Desktop Desplegado (Expanded) -->
                            <div class="cb-logo-state cb-logo-state--expanded">
                                <?php if ($logo_dt_type === 'image_only'): ?>
                                    <?php if (!empty($logo_dt_img_url)): ?>
                                    <img class="cb-logo-main-img" src="<?php echo esc_url($logo_dt_img_url); ?>" alt="<?php bloginfo('name'); ?>" style="max-height:<?php echo $logo_dt_size; ?>px;">
                                    <?php else: ?>
                                    <span class="cb-logo-text"><?php echo !empty($logo_dt_text) ? esc_html($logo_dt_text) : get_bloginfo('name'); ?></span>
                                    <?php endif; ?>
                                <?php elseif ($logo_dt_type === 'brand_tagline'): ?>
                                    <div class="cb-logo-brand-wrap">
                                        <span class="cb-logo-text"><?php echo !empty($logo_dt_text) ? esc_html($logo_dt_text) : get_bloginfo('name'); ?></span>
                                        <?php if (!empty($logo_dt_tagline)): ?>
                                        <span class="cb-logo-tagline"><?php echo esc_html($logo_dt_tagline); ?></span>
                                        <?php endif; ?>
                                    </div>
                                <?php elseif ($logo_dt_type === 'image_text'): ?>
                                    <div class="cb-logo-combo-wrap" style="display:flex; align-items:center; gap:8px;">
                                        <?php if (!empty($logo_dt_img_url)): ?>
                                        <img class="cb-logo-combo-img" src="<?php echo esc_url($logo_dt_img_url); ?>" alt="<?php bloginfo('name'); ?>" style="max-height:<?php echo $logo_dt_size; ?>px;">
                                        <?php endif; ?>
                                        <span class="cb-logo-text"><?php echo !empty($logo_dt_text) ? esc_html($logo_dt_text) : get_bloginfo('name'); ?></span>
                                    </div>
                                <?php else: /* text_only */ ?>
                                    <span class="cb-logo-text"><?php echo !empty($logo_dt_text) ? esc_html($logo_dt_text) : get_bloginfo('name'); ?></span>
                                <?php endif; ?>
                            </div>

                            <!-- Desktop Plegado (Collapsed on Scroll) -->
                            <?php if ($logo_dt_merge): ?>
                            <div class="cb-logo-state cb-logo-state--collapsed">
                                <?php if ($logo_dt_col_type === 'image_only'): ?>
                                    <img class="cb-logo-icon" src="<?php echo esc_url($logo_dt_col_img_url); ?>" alt="<?php bloginfo('name'); ?>" style="max-height:<?php echo $logo_dt_col_size; ?>px;">
                                <?php elseif ($logo_dt_col_type === 'image_text'): ?>
                                    <div class="cb-logo-combo-wrap" style="display:flex; align-items:center; gap:6px;">
                                        <img class="cb-logo-icon" src="<?php echo esc_url($logo_dt_col_img_url); ?>" alt="<?php bloginfo('name'); ?>" style="max-height:<?php echo $logo_dt_col_size; ?>px;">
                                        <span class="cb-logo-text cb-logo-text--collapsed"><?php echo !empty($logo_dt_col_text) ? esc_html($logo_dt_col_text) : get_bloginfo('name'); ?></span>
                                    </div>
                                <?php else: /* text_only */ ?>
                                    <span class="cb-logo-text cb-logo-text--collapsed"><?php echo !empty($logo_dt_col_text) ? esc_html($logo_dt_col_text) : get_bloginfo('name'); ?></span>
                                <?php endif; ?>
                            </div>
                            <?php endif; ?>
                        </div>

                        <!-- 📱 MOBILE LOGO VIEW (<= 768px) -->
                        <div class="cb-logo-view cb-logo-view--mobile <?php echo $logo_mb_merge ? 'has-mobile-merge' : ''; ?>">
                            <!-- Mobile Desplegado (Expanded) -->
                            <div class="cb-logo-state cb-logo-state--expanded">
                                <?php if ($logo_mb_type === 'image_only'): ?>
                                    <?php if (!empty($logo_mb_img_url)): ?>
                                    <img class="cb-logo-main-img" src="<?php echo esc_url($logo_mb_img_url); ?>" alt="<?php bloginfo('name'); ?>" style="max-height:<?php echo $logo_mb_size; ?>px;">
                                    <?php else: ?>
                                    <span class="cb-logo-text"><?php echo !empty($logo_mb_text) ? esc_html($logo_mb_text) : get_bloginfo('name'); ?></span>
                                    <?php endif; ?>
                                <?php elseif ($logo_mb_type === 'brand_tagline'): ?>
                                    <div class="cb-logo-brand-wrap">
                                        <span class="cb-logo-text"><?php echo !empty($logo_mb_text) ? esc_html($logo_mb_text) : get_bloginfo('name'); ?></span>
                                        <?php if (!empty($logo_mb_tagline)): ?>
                                        <span class="cb-logo-tagline"><?php echo esc_html($logo_mb_tagline); ?></span>
                                        <?php endif; ?>
                                    </div>
                                <?php elseif ($logo_mb_type === 'image_text'): ?>
                                    <div class="cb-logo-combo-wrap" style="display:flex; align-items:center; gap:6px;">
                                        <?php if (!empty($logo_mb_img_url)): ?>
                                        <img class="cb-logo-combo-img" src="<?php echo esc_url($logo_mb_img_url); ?>" alt="<?php bloginfo('name'); ?>" style="max-height:<?php echo $logo_mb_size; ?>px;">
                                        <?php endif; ?>
                                        <span class="cb-logo-text"><?php echo !empty($logo_mb_text) ? esc_html($logo_mb_text) : get_bloginfo('name'); ?></span>
                                    </div>
                                <?php else: /* text_only */ ?>
                                    <span class="cb-logo-text"><?php echo !empty($logo_mb_text) ? esc_html($logo_mb_text) : get_bloginfo('name'); ?></span>
                                <?php endif; ?>
                            </div>

                            <!-- Mobile Plegado (Collapsed on Scroll) -->
                            <?php if ($logo_mb_merge): ?>
                            <div class="cb-logo-state cb-logo-state--collapsed">
                                <?php if ($logo_mb_col_type === 'image_only'): ?>
                                    <img class="cb-logo-icon" src="<?php echo esc_url($logo_mb_col_img_url); ?>" alt="<?php bloginfo('name'); ?>" style="max-height:<?php echo $logo_mb_col_size; ?>px;">
                                <?php elseif ($logo_mb_col_type === 'image_text'): ?>
                                    <div class="cb-logo-combo-wrap" style="display:flex; align-items:center; gap:5px;">
                                        <img class="cb-logo-icon" src="<?php echo esc_url($logo_mb_col_img_url); ?>" alt="<?php bloginfo('name'); ?>" style="max-height:<?php echo $logo_mb_col_size; ?>px;">
                                        <span class="cb-logo-text cb-logo-text--collapsed"><?php echo !empty($logo_mb_col_text) ? esc_html($logo_mb_col_text) : get_bloginfo('name'); ?></span>
                                    </div>
                                <?php else: /* text_only */ ?>
                                    <span class="cb-logo-text cb-logo-text--collapsed"><?php echo !empty($logo_mb_col_text) ? esc_html($logo_mb_col_text) : get_bloginfo('name'); ?></span>
                                <?php endif; ?>
                            </div>
                            <?php endif; ?>
                        </div>

                    </a>
                </div>
                <?php
            };

            // Helper para renderizar un item de píldora
            $first_nav_slug = !empty($nav_items) ? reset($nav_items)->slug : '';
            $render_pill_item = function($item) use ($is_spa_mode, $initial_cat_slug, $first_nav_slug) {
                $is_page  = !empty($item->is_page);
                $is_index = !empty($item->is_index) || $item->slug === 'index';
                $label    = !empty($item->custom_label) ? $item->custom_label : ($item->name ?? '');
                $slug     = $item->slug ?? '';
                $order    = intval($item->custom_order ?? 0);
                $url      = $item->url ?? home_url('/');

                $is_active = false;
                if ($is_spa_mode) {
                    if (!empty($initial_cat_slug)) {
                        $is_active = ($slug === $initial_cat_slug);
                    } else {
                        $is_active = ($slug === 'all' || $slug === 'index' || $slug === $first_nav_slug);
                    }
                } else {
                    $cur_id = is_page() ? get_the_ID() : 0;
                    $cur_cat= (function_exists('is_product_category') && is_product_category() && $qo && isset($qo->slug)) ? $qo->slug : '';

                    if ($is_page && isset($item->page_id) && $item->page_id == $cur_id) {
                        $is_active = true;
                    } elseif ($slug === 'all' && (is_front_page() || is_home())) {
                        $is_active = true;
                    } elseif ($slug === $cur_cat) {
                        $is_active = true;
                    }
                }

                $active_class = $is_active ? ' active' : '';
                $pill_type_class = $is_page ? ' cb-page-pill' : ($is_index ? ' cb-index-pill' : '');
                if (($item->group ?? '') === 'brand') {
                    $pill_type_class .= ' cb-brand-pill';
                }
                $vis = $item->visibility ?? 'both';
                if ($vis === 'desktop') {
                    $pill_type_class .= ' cb-vis-desktop';
                } elseif ($vis === 'mobile') {
                    $pill_type_class .= ' cb-vis-mobile';
                }

                if ($is_spa_mode) {
                    ?>
                    <button type="button" class="cb-cat-pill<?php echo esc_attr($pill_type_class . $active_class); ?>"
                            data-slug="<?php echo esc_attr($slug); ?>"
                            data-post-name="<?php echo esc_attr($item->post_name ?? $slug); ?>"
                            data-order="<?php echo intval($order); ?>"
                            <?php if ($is_page): ?>
                            data-is-page="1"
                            data-page-url="<?php echo esc_url($url); ?>"
                            <?php endif; ?>>
                        <?php echo esc_html($label); ?>
                    </button>
                    <?php
                } else {
                    ?>
                    <a href="<?php echo esc_url($url); ?>"
                       class="cb-cat-pill<?php echo esc_attr($pill_type_class . $active_class); ?>"
                       data-slug="<?php echo esc_attr($slug); ?>">
                        <?php echo esc_html($label); ?>
                    </a>
                    <?php
                }
            };
            ?>

            <?php
            // ─── Disposición: Logo Izquierda (Default / Fallback) ───
            if ($hdr_layout !== 'center_logo_split' && $hdr_layout !== 'right_logo'):
                $render_logo_html();
            endif;
            ?>

            <?php if ($show_cats && !empty($nav_items)): ?>
                <?php if ($hdr_layout !== 'center_logo_split'): ?>
                <div id="cb-logo-sep"></div>
                <nav id="cb-categories" aria-label="Navegación del sitio">
                    <?php foreach ($nav_items as $item): ?>
                        <?php $render_pill_item($item); ?>
                    <?php endforeach; ?>
                </nav>
                <?php else: ?>
                <!-- Disposición: Logo Centro / Menú Dividido (Split) -->
                <?php
                $half_count = ceil(count($nav_items) / 2);
                $left_items = array_slice($nav_items, 0, $half_count);
                $right_items = array_slice($nav_items, $half_count);
                ?>
                <nav id="cb-categories-left" class="cb-categories-split" aria-label="Navegación izquierda">
                    <?php foreach ($left_items as $item): ?>
                        <?php $render_pill_item($item); ?>
                    <?php endforeach; ?>
                </nav>

                <?php $render_logo_html(); ?>

                <nav id="cb-categories-right" class="cb-categories-split" aria-label="Navegación derecha">
                    <?php foreach ($right_items as $item): ?>
                        <?php $render_pill_item($item); ?>
                    <?php endforeach; ?>
                </nav>
                <?php endif; ?>
            <?php endif; ?>

            <?php
            // ─── Disposición: Logo Derecha ───
            if ($hdr_layout === 'right_logo'):
                $render_logo_html();
            endif;
            ?>

            <!-- ─── Acciones de E-commerce & Herramientas ─────────────────── -->
            <div class="cb-header-actions" style="display:flex; align-items:center; gap:8px; margin-left:auto;">
                <?php if (!empty($is_wholesale)): ?>
                    <?php if (!empty($ws_advisor_header_btn)): ?>
                    <a id="cb-wholesale-advisor-btn" href="<?php echo esc_url($ws_advisor_url); ?>" target="_blank" rel="noopener" title="<?php echo esc_attr($ws_advisor_text); ?>" class="cb-cart-action-btn cb-wholesale-advisor-btn cb-display-<?php echo esc_attr($ws_advisor_display); ?>" style="order: 998; display:inline-flex; align-items:center; gap:6px; background:<?php echo esc_attr($ws_advisor_bg_color); ?>; color:<?php echo esc_attr($ws_advisor_txt_color); ?>; border-radius:100px; padding:6px 14px; font-size:12px; font-weight:700; text-decoration:none; box-shadow:0 2px 10px rgba(0,212,170,0.3); transition:transform 0.2s ease, opacity 0.2s ease; z-index:10; border:none; cursor:pointer;">
                        <?php if ($ws_advisor_display !== 'text_only'): ?>
                            <?php if ($ws_advisor_icon === 'whatsapp'): ?>
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor" style="flex-shrink:0;">
                                    <path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347m-5.421 7.403h-.004a9.87 9.87 0 01-5.031-1.378l-.361-.214-3.741.982.998-3.648-.235-.374a9.86 9.86 0 01-1.51-5.26c.001-5.45 4.436-9.884 9.888-9.884 2.64 0 5.122 1.03 6.988 2.898a9.825 9.825 0 012.893 6.994c-.003 5.45-4.437 9.884-9.885 9.884m8.413-18.297A11.815 11.815 0 0012.05 0C5.495 0 .16 5.335.157 11.892c0 2.096.547 4.142 1.588 5.945L.057 24l6.305-1.654a11.882 11.882 0 005.683 1.448h.005c6.554 0 11.89-5.335 11.893-11.893a11.821 11.821 0 00-3.48-8.413z"/>
                                </svg>
                            <?php elseif ($ws_advisor_icon === 'support'): ?>
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink:0;">
                                    <path d="M3 18v-6a9 9 0 0 1 18 0v6"/><path d="M21 19a2 2 0 0 1-2 2h-1a2 2 0 0 1-2-2v-3a2 2 0 0 1 2-2h3zM3 19a2 2 0 0 0 2 2h1a2 2 0 0 0 2-2v-3a2 2 0 0 0-2-2H3z"/>
                                </svg>
                            <?php else: ?>
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink:0;">
                                    <path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/>
                                </svg>
                            <?php endif; ?>
                        <?php endif; ?>
                        <?php if ($ws_advisor_display !== 'icon_only'): ?>
                            <span class="cb-wholesale-advisor-label" style="font-size:11px; font-weight:700; text-transform:var(--cb-header-tt, uppercase); letter-spacing:0.04em; white-space:nowrap;"><?php echo esc_html($ws_advisor_text); ?></span>
                        <?php endif; ?>
                    </a>
                    <?php endif; ?>
                <?php endif; ?>

                <?php
                // Botón del Carrito
                $cart_cfg_val      = class_exists('Koux_Catalogo_Beta') ? Koux_Catalogo_Beta::get_cart_category_config() : ['enabled' => true, 'label' => 'Carrito', 'order' => 999];
                $cart_disabled_val = !empty($opts['catalogo_beta_disable_cart']);
                $cart_btn_enabled  = !$cart_disabled_val && $cart_cfg_val['enabled'];
                $cart_btn_action   = $opts['catalogo_beta_cart_button_action'] ?? 'cart';
                $cart_btn_display  = $opts['catalogo_beta_cart_button_display_mode'] ?? 'icon_only';
                $cart_btn_label    = $cart_cfg_val['label'];
                $cart_btn_url      = $opts['catalogo_beta_cart_button_url'] ?? '';
                $cart_order        = intval($cart_cfg_val['order'] ?? 999);
                $cart_vis          = $cart_cfg_val['visibility'] ?? 'both';
                $cart_vis_cls      = $cart_vis === 'desktop' ? ' cb-vis-desktop' : ($cart_vis === 'mobile' ? ' cb-vis-mobile' : '');

                if ($cart_btn_enabled):
                    $cart_url   = function_exists('wc_get_cart_url') ? wc_get_cart_url() : home_url('/carrito/');
                    $cart_count = (function_exists('WC') && WC()->cart) ? WC()->cart->get_cart_contents_count() : 0;

                    $href_val = $is_spa_mode ? 'javascript:void(0);' : esc_url($cart_url);
                    $extra_attrs = ' data-action="' . esc_attr($cart_btn_action) . '"';
                    $btn_title = 'Ver Carrito de Compras';

                    if ($cart_btn_action === 'cart') {
                        if (!$is_spa_mode) $href_val = esc_url($cart_url);
                    } elseif ($cart_btn_action === 'page') {
                        $target_page = !empty($cart_btn_url) ? esc_url($cart_btn_url) : home_url('/contacto/');
                        $extra_attrs .= ' data-page-url="' . esc_attr($target_page) . '" data-label="' . esc_attr($cart_btn_label) . '"';
                        $btn_title = esc_attr($cart_btn_label);
                        if (!$is_spa_mode) $href_val = $target_page;
                    } elseif ($cart_btn_action === 'link') {
                        $href_val = !empty($cart_btn_url) ? esc_url($cart_btn_url) : home_url('/contacto/');
                        $extra_attrs .= ' target="_blank" rel="noopener"';
                        $btn_title = esc_attr($cart_btn_label);
                    }
                ?>
                <a id="cb-cart" href="<?php echo $href_val; ?>" <?php echo $extra_attrs; ?> title="<?php echo esc_attr($btn_title); ?>" class="cb-cart-action-btn cb-btn-action-<?php echo esc_attr($cart_btn_action); ?> cb-display-<?php echo esc_attr($cart_btn_display); ?><?php echo esc_attr($cart_vis_cls); ?>" style="order: <?php echo intval($cart_order); ?>;">
                    <?php if ($cart_btn_display === 'icon_only' || $cart_btn_display === 'icon_text'): ?>
                        <?php if ($cart_btn_action === 'cart'): ?>
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <circle cx="9" cy="21" r="1"/><circle cx="20" cy="21" r="1"/>
                                <path d="M1 1h4l2.68 13.39a2 2 0 0 0 2 1.61h9.72a2 2 0 0 0 2-1.61L23 6H6"/>
                            </svg>
                        <?php else: ?>
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/>
                            </svg>
                        <?php endif; ?>
                    <?php endif; ?>

                    <?php if ($cart_btn_display === 'text_only' || $cart_btn_display === 'icon_text'): ?>
                        <span class="cb-cart-label" style="font-size:12px; font-weight:600; text-transform:var(--cb-header-tt, uppercase); <?php echo $cart_btn_display === 'icon_text' ? 'margin-left:5px;' : ''; ?>"><?php echo esc_html($cart_btn_label); ?></span>
                    <?php endif; ?>

                    <?php if ($cart_btn_action === 'cart' && $cart_count > 0): ?>
                        <span class="cb-cart-badge"><?php echo esc_html($cart_count); ?></span>
                    <?php endif; ?>
                </a>
                <?php endif; ?>
            </div>
        </header>

        <?php if (!empty($is_wholesale) && $ws_banner_enabled): ?>
        <!-- ─── Banner Superior Modo Mayorista ──────────────────────────────── -->
        <div class="cb-wholesale-top-strip" style="position: sticky; top: var(--cb-header-h, 50px); left: 0; right: 0; z-index: 85; background: rgba(10, 14, 20, 0.96); backdrop-filter: blur(16px); -webkit-backdrop-filter: blur(16px); border-bottom: 1px solid rgba(0, 212, 170, 0.35); padding: 8px 16px; display: flex; align-items: center; justify-content: space-between; gap: 12px;">
            <div style="display: flex; align-items: center; gap: 10px;">
                <span style="display: inline-flex; align-items: center; justify-content: center; width: 22px; height: 22px; border-radius: 50%; background: <?php echo esc_attr($ws_color); ?>; color: #050505; font-size: 12px; font-weight: 600; box-shadow: 0 0 10px <?php echo esc_attr($ws_color); ?>;">%</span>
                <div style="line-height: 1.2;">
                    <strong style="color: <?php echo esc_attr($ws_color); ?>; font-size: 12px; letter-spacing: 0.06em; text-transform: uppercase;"><?php echo esc_html($ws_banner_title); ?></strong>
                    <span style="color: #ffffff; font-size: 11px; opacity: 0.85; margin-left: 6px;"><?php echo esc_html($ws_banner_disc); ?></span>
                </div>
            </div>
            <a href="<?php echo esc_url($ws_banner_btn_url); ?>" target="_blank" rel="noopener" style="display: inline-flex; align-items: center; gap: 6px; padding: 5px 14px; border-radius: 100px; background: <?php echo esc_attr($ws_color); ?>; color: #000; font-size: 11px; font-weight: 700; text-decoration: none; letter-spacing: 0.03em; white-space: nowrap; box-shadow: 0 2px 8px rgba(0,212,170,0.3);">
                <span>💬 <?php echo esc_html($ws_banner_btn_txt); ?></span>
            </a>
        </div>
        <?php endif; ?>

        <?php
    }
}
