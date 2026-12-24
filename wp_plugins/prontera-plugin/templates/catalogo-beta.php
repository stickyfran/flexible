<?php
/**
 * Catálogo Beta — Template standalone de catálogo snap-scroll premium.
 *
 * Renderiza el catálogo de productos con:
 * - Scroll snap por fila (mandatory, row-by-row)
 * - Imágenes 4:5 con object-fit: cover
 * - 3 variantes de diseño (minimal, editorial, brutalist)
 * - Colores y tipografía configurables desde el admin
 * - Filtro de categorías por pills con AJAX
 * - Infinite scroll con IntersectionObserver
 *
 * Cargado por Koux_Catalogo_Beta::catalogo_template() en la ruta
 * /categoria-producto/prueba/
 */

if (!defined('ABSPATH')) { exit; }

if (!headers_sent()) {
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0, post-check=0, pre-check=0');
    header('Pragma: no-cache');
    header('Expires: Wed, 11 Jan 1984 05:00:00 GMT');
    header('X-LiteSpeed-Cache-Control: no-cache');
    header('CDN-Cache-Control: no-store');
    header('Cloudflare-CDN-Cache-Control: no-store');
}

// ─── Datos de configuración ───────────────────────────────────────────────────
$cb_opts    = Koux_Catalogo_Beta::get_options();
$plugin_opts = get_option('koux_wc_sync_options', []);

$design        = $cb_opts['catalogo_beta_design']              ?? 'minimal';
$single_design = $cb_opts['catalogo_beta_single_design']       ?? 'drawer';
$bg         = $cb_opts['catalogo_beta_bg_color']            ?? '#0a0a0a';
$card_bg    = $cb_opts['catalogo_beta_card_bg']             ?? '#141414';
$text_color = $cb_opts['catalogo_beta_text_color']          ?? '#ffffff';
$accent     = $cb_opts['catalogo_beta_accent_color']        ?? '#c9a84c';
$price_c    = $cb_opts['catalogo_beta_price_color']         ?? '#a8f0c6';
$inst_c     = $cb_opts['catalogo_beta_installment_color']   ?? '#FFD700';
$header_bg  = $cb_opts['catalogo_beta_header_bg']           ?? '#0a0a0a';
$font       = $cb_opts['catalogo_beta_font_family']         ?? 'Inter';
$fw_title   = $cb_opts['catalogo_beta_font_weight_title']   ?? '600';
$fs_title   = intval($cb_opts['catalogo_beta_font_size_title'] ?? 13);
$fs_price   = intval($cb_opts['catalogo_beta_font_size_price'] ?? 17);
$radius     = intval($cb_opts['catalogo_beta_border_radius'] ?? 10);
$cols_dt    = intval($cb_opts['catalogo_beta_columns_desktop'] ?? 3);
$cols_mb    = intval($cb_opts['catalogo_beta_columns_mobile'] ?? 2);
$per_page   = intval($cb_opts['catalogo_beta_products_per_page'] ?? 24);
$show_cats   = !empty($cb_opts['catalogo_beta_show_category_filter']);
$show_inst   = !empty($cb_opts['catalogo_beta_show_installments']);
$img_ratio   = $cb_opts['catalogo_beta_image_ratio']         ?? '4/5';
$img_fit     = $cb_opts['catalogo_beta_image_fit']           ?? 'cover';
$img_bg      = $cb_opts['catalogo_beta_image_bg']            ?? '#1a1a2e';

$txt_align   = $cb_opts['catalogo_beta_text_align']          ?? 'left';
$compact_sp  = !empty($cb_opts['catalogo_beta_compact_spacing']);
$show_arrow  = !empty($cb_opts['catalogo_beta_show_scroll_arrow']);
$arrow_style = $cb_opts['catalogo_beta_scroll_arrow_style']  ?? 'minimal';
$text_anim   = $cb_opts['catalogo_beta_text_animation']      ?? 'slide_fade';
$gal_trans   = $cb_opts['catalogo_beta_gallery_transition']  ?? 'video_slide';
$sneak_peek  = $cb_opts['catalogo_beta_sneak_peek']          ?? 'subtle';
$intro_bnc   = !empty($cb_opts['catalogo_beta_intro_bounce']);
$rows_dt     = intval($cb_opts['catalogo_beta_rows_desktop'] ?? 1);
$rows_mb     = intval($cb_opts['catalogo_beta_rows_mobile'] ?? 1);
$arrow_hide  = !empty($cb_opts['catalogo_beta_scroll_arrow_autohide']);
$auto_gal_dt = !empty($cb_opts['catalogo_beta_auto_gallery_desktop']) || (!isset($cb_opts['catalogo_beta_auto_gallery_desktop']) && !empty($cb_opts['catalogo_beta_auto_gallery']));
$auto_gal_mb = !empty($cb_opts['catalogo_beta_auto_gallery_mobile'])  || (!isset($cb_opts['catalogo_beta_auto_gallery_mobile'])  && !empty($cb_opts['catalogo_beta_auto_gallery']));
$auto_int    = intval($cb_opts['catalogo_beta_auto_gallery_interval'] ?? 5);
$horiz_swipe = !empty($cb_opts['catalogo_beta_enable_horizontal_swipe']);
$edge_arrows       = !empty($cb_opts['catalogo_beta_show_edge_arrows']);
$edge_autocollapse = !empty($cb_opts['catalogo_beta_edge_arrows_autocollapse']);
$dt_contained      = !empty($cb_opts['catalogo_beta_desktop_contained']);
$intro_wiggle      = !empty($cb_opts['catalogo_beta_intro_wiggle']);

$anim_dur          = floatval($cb_opts['catalogo_beta_anim_duration'] ?? 0.45);
$cat_trans_dur     = floatval($cb_opts['catalogo_beta_cat_transition_duration'] ?? 0.35);
$price_merge_delay = intval($cb_opts['catalogo_beta_price_merge_delay'] ?? 600);
$price_unmerge_to  = intval($cb_opts['catalogo_beta_price_unmerge_timeout'] ?? 20000);
$price_fold_dir  = $cb_opts['catalogo_beta_price_fold_direction'] ?? 'unmerged_to_merged';
$edge_collapse_to  = intval($cb_opts['catalogo_beta_edge_collapse_timeout'] ?? 2500);
$title_overlay     = ($text_anim === 'title_overlay');
$title_anim_dur    = floatval($cb_opts['catalogo_beta_title_anim_duration'] ?? 1.2);
$dt_font_scale     = intval($cb_opts['catalogo_beta_desktop_font_scale'] ?? 40);

$scale_title_dt    = intval($cb_opts['catalogo_beta_scale_title_desktop'] ?? $dt_font_scale);
$scale_price_dt    = intval($cb_opts['catalogo_beta_scale_price_desktop'] ?? $dt_font_scale);
$scale_aux_dt      = intval($cb_opts['catalogo_beta_scale_aux_desktop']   ?? $dt_font_scale);
$factor_title_dt   = round(1 + ($scale_title_dt / 100), 2);
$factor_price_dt   = round(1 + ($scale_price_dt / 100), 2);
$factor_aux_dt     = round(1 + ($scale_aux_dt / 100), 2);

$logo_collapsed_sz = intval($cb_opts['catalogo_beta_logo_collapsed_size'] ?? 22);
$hover_effect      = $cb_opts['catalogo_beta_hover_effect'] ?? 'none';

$intro_mode_dt     = $cb_opts['catalogo_beta_intro_mode_desktop'] ?? 'slide_down';
$intro_mode_mb     = $cb_opts['catalogo_beta_intro_mode_mobile']  ?? 'slide_down';

// --- CONFIGURACIÓN DE LOGOS DUAL (DESKTOP & MÓVIL / DESPLEGADO & PLEGADO) ---
$logo_dt_type        = $cb_opts['catalogo_beta_logo_desktop_type'] ?? 'image_only';
$logo_dt_img_url     = !empty($cb_opts['catalogo_beta_logo_desktop_img_url']) ? $cb_opts['catalogo_beta_logo_desktop_img_url'] : ($cb_opts['catalogo_beta_logo_img_url'] ?? '');
$logo_dt_text        = $cb_opts['catalogo_beta_logo_desktop_text'] ?? '';
$logo_dt_tagline     = $cb_opts['catalogo_beta_logo_desktop_tagline'] ?? 'ARGENTINA';
$logo_dt_size        = intval($cb_opts['catalogo_beta_logo_desktop_size'] ?? 44);

$logo_dt_merge       = !isset($cb_opts['catalogo_beta_logo_desktop_merge']) || !empty($cb_opts['catalogo_beta_logo_desktop_merge']);
$logo_dt_col_type    = $cb_opts['catalogo_beta_logo_desktop_collapsed_type'] ?? 'image_only';
$logo_dt_col_img_url = !empty($cb_opts['catalogo_beta_logo_desktop_collapsed_img_url']) ? $cb_opts['catalogo_beta_logo_desktop_collapsed_img_url'] : (!empty($cb_opts['catalogo_beta_logo_icon_url']) ? $cb_opts['catalogo_beta_logo_icon_url'] : 'https://koux.com.ar/wp-content/uploads/2024/02/LogoBlancoTransparente-1.png');
$logo_dt_col_text    = $cb_opts['catalogo_beta_logo_desktop_collapsed_text'] ?? '';
$logo_dt_col_size    = intval($cb_opts['catalogo_beta_logo_desktop_collapsed_size'] ?? 36);

$logo_mb_type        = $cb_opts['catalogo_beta_logo_mobile_type'] ?? 'image_only';
$logo_mb_img_url     = !empty($cb_opts['catalogo_beta_logo_mobile_img_url']) ? $cb_opts['catalogo_beta_logo_mobile_img_url'] : (!empty($cb_opts['catalogo_beta_logo_img_url']) ? $cb_opts['catalogo_beta_logo_img_url'] : 'https://koux.com.ar/wp-content/uploads/2024/02/LogoBlancoTransparente-1.png');
$logo_mb_text        = $cb_opts['catalogo_beta_logo_mobile_text'] ?? '';
$logo_mb_tagline     = $cb_opts['catalogo_beta_logo_mobile_tagline'] ?? 'ARGENTINA';
$logo_mb_size        = intval($cb_opts['catalogo_beta_logo_mobile_size'] ?? 36);

$logo_mb_merge       = !isset($cb_opts['catalogo_beta_logo_mobile_merge']) || !empty($cb_opts['catalogo_beta_logo_mobile_merge']);
$logo_mb_autocollapse = !isset($cb_opts['catalogo_beta_logo_mobile_autocollapse']) || !empty($cb_opts['catalogo_beta_logo_mobile_autocollapse']);
$logo_mb_col_delay    = intval($cb_opts['catalogo_beta_logo_mobile_collapse_delay'] ?? 3000);
$logo_mb_perm_collapse = !isset($cb_opts['catalogo_beta_logo_mobile_permanent_collapse']) || !empty($cb_opts['catalogo_beta_logo_mobile_permanent_collapse']);
$logo_mb_col_type    = $cb_opts['catalogo_beta_logo_mobile_collapsed_type'] ?? 'image_only';
$logo_mb_col_img_url = !empty($cb_opts['catalogo_beta_logo_mobile_collapsed_img_url']) ? $cb_opts['catalogo_beta_logo_mobile_collapsed_img_url'] : (!empty($cb_opts['catalogo_beta_logo_icon_url']) ? $cb_opts['catalogo_beta_logo_icon_url'] : 'https://koux.com.ar/wp-content/uploads/2024/02/LogoBlancoTransparente-1.png');
$logo_mb_col_text    = $cb_opts['catalogo_beta_logo_mobile_collapsed_text'] ?? '';
$logo_mb_col_size    = intval($cb_opts['catalogo_beta_logo_mobile_collapsed_size'] ?? 30);

$logo_merge        = $logo_dt_merge || $logo_mb_merge;
$logo_type         = $cb_opts['catalogo_beta_logo_type'] ?? 'text_morph_icon';
$logo_fold_eff     = $cb_opts['catalogo_beta_logo_fold_effect'] ?? 'fade_shrink';
$logo_interact_m   = $cb_opts['catalogo_beta_logo_interaction_mode'] ?? 'scroll_auto';
$logo_img_url      = $logo_dt_img_url;
$logo_icon_url     = $logo_mb_col_img_url;
$logo_tagline      = $logo_dt_tagline;
$logo_tagline_align = $cb_opts['catalogo_beta_logo_tagline_align'] ?? 'left';
$logo_tagline_color = $cb_opts['catalogo_beta_logo_tagline_color'] ?? '';

$logo_glow_enabled   = !empty($cb_opts['catalogo_beta_logo_glow_enabled']);
$logo_glow_hover     = !empty($cb_opts['catalogo_beta_logo_glow_hover']);
$logo_glow_active    = !empty($cb_opts['catalogo_beta_logo_glow_active']);
$logo_glow_color     = $cb_opts['catalogo_beta_logo_glow_color'] ?? '#c9a84c';
$logo_glow_intensity = $cb_opts['catalogo_beta_logo_glow_intensity'] ?? 'medium';

$footer_enabled  = !isset($cb_opts['catalogo_beta_footer_enabled']) || !empty($cb_opts['catalogo_beta_footer_enabled']);
$footer_copy     = $cb_opts['catalogo_beta_footer_copyright'] ?? ('© ' . date('Y') . ' KOUX. Todos los derechos reservados.');
$footer_payments = !isset($cb_opts['catalogo_beta_footer_show_payments']) || !empty($cb_opts['catalogo_beta_footer_show_payments']);
$footer_shipping = !isset($cb_opts['catalogo_beta_footer_show_shipping']) || !empty($cb_opts['catalogo_beta_footer_show_shipping']);

$hdr_h_dt        = intval($cb_opts['catalogo_beta_header_height_desktop'] ?? 140);
$hdr_h_mb        = intval($cb_opts['catalogo_beta_header_height_mobile'] ?? 52);
$hdr_px_dt       = intval($cb_opts['catalogo_beta_header_padding_x_dt'] ?? 32);
$hdr_px_mb       = intval($cb_opts['catalogo_beta_header_padding_x_mb'] ?? 12);
$hdr_gap_dt      = intval($cb_opts['catalogo_beta_header_gap_dt'] ?? 20);
$hdr_gap_mb      = intval($cb_opts['catalogo_beta_header_gap_mb'] ?? 8);
$hdr_bg_static   = $cb_opts['catalogo_beta_header_bg_static'] ?? 'linear-gradient(180deg, rgba(10, 10, 10, 0.85) 0%, rgba(10, 10, 10, 0.35) 70%, rgba(10, 10, 10, 0) 100%)';
$hdr_bg_scrolled = $cb_opts['catalogo_beta_header_bg_scrolled'] ?? 'rgba(10, 10, 10, 0.88)';
$hdr_blur_static = intval($cb_opts['catalogo_beta_header_blur_static'] ?? 16);
$hdr_blur_scrolled = intval($cb_opts['catalogo_beta_header_blur_scrolled'] ?? 20);
$hdr_border_on   = !isset($cb_opts['catalogo_beta_header_border_bottom']) || !empty($cb_opts['catalogo_beta_header_border_bottom']);
$hdr_border_c    = $cb_opts['catalogo_beta_header_border_color'] ?? 'rgba(255, 255, 255, 0.08)';
$hdr_scaling     = !empty($cb_opts['catalogo_beta_header_element_scaling']);
$hdr_logo_dt     = intval($cb_opts['catalogo_beta_header_logo_size_dt'] ?? 16);
$hdr_pills_dt    = intval($cb_opts['catalogo_beta_header_pills_size_dt'] ?? 12);
$hdr_cart_dt     = intval($cb_opts['catalogo_beta_header_cart_icon_size_dt'] ?? 20);
$hdr_btn_dt      = $cb_opts['catalogo_beta_header_button_style_dt'] ?? 'minimal';
$hdr_btn_mb      = $cb_opts['catalogo_beta_header_button_style_mb'] ?? 'inherit';
$hdr_pills_shape = $cb_opts['catalogo_beta_header_pills_shape'] ?? 'pill';
$hdr_pills_glow_in = !empty($cb_opts['catalogo_beta_header_pills_glow_inner']);
$hdr_align_dt    = $cb_opts['catalogo_beta_header_align_dt'] ?? 'left';
$pills_autocollapse_dt = !empty($cb_opts['catalogo_beta_pills_autocollapse_desktop']);
$pills_autocollapse_mb = !empty($cb_opts['catalogo_beta_pills_autocollapse_mobile']);

$hdr_layout       = $cb_opts['catalogo_beta_header_layout'] ?? 'left_logo';
$hdr_topbar_on    = !empty($cb_opts['catalogo_beta_header_topbar_enabled']);
$hdr_topbar_text  = $cb_opts['catalogo_beta_header_topbar_text'] ?? '🚀 Envíos a todo el país | 6 Cuotas Sin Interés';
$hdr_hover_img    = $cb_opts['catalogo_beta_header_hover_image'] ?? '';
$menu_hover_eff   = $cb_opts['catalogo_beta_menu_hover_effect'] ?? 'none';

$hdr_font_fam = $cb_opts['catalogo_beta_header_font_family'] ?? 'inherit';
$hdr_font_fw  = $cb_opts['catalogo_beta_header_font_weight'] ?? '600';
$hdr_font_tt  = $cb_opts['catalogo_beta_header_text_transform'] ?? 'uppercase';
$hdr_font_ls  = $cb_opts['catalogo_beta_header_letter_spacing'] ?? '0.05em';
$hdr_btn_hover_c  = $cb_opts['catalogo_beta_header_btn_hover_color']  ?? '';
$hdr_btn_hover_bg = $cb_opts['catalogo_beta_header_btn_hover_bg']     ?? '';
$hdr_btn_active_c = $cb_opts['catalogo_beta_header_btn_active_color'] ?? '';
$hdr_btn_active_bg= $cb_opts['catalogo_beta_header_btn_active_bg']    ?? '';
$hdr_btn_underline= !empty($cb_opts['catalogo_beta_header_btn_underline']);
$hdr_btn_hover_eff  = isset($cb_opts['catalogo_beta_header_btn_hover_effects']) && is_array($cb_opts['catalogo_beta_header_btn_hover_effects']) ? $cb_opts['catalogo_beta_header_btn_hover_effects'] : [];
$hdr_btn_active_eff = isset($cb_opts['catalogo_beta_header_btn_active_effects']) && is_array($cb_opts['catalogo_beta_header_btn_active_effects']) ? $cb_opts['catalogo_beta_header_btn_active_effects'] : [];
if ($hdr_btn_underline && !in_array('underline', $hdr_btn_active_eff, true)) {
    $hdr_btn_active_eff[] = 'underline';
}
$hover_zoom_scale       = floatval($cb_opts['catalogo_beta_hover_zoom_scale'] ?? 1.08);
$hover_glow_size        = intval($cb_opts['catalogo_beta_hover_glow_size'] ?? 16);
$hover_lift_offset      = intval($cb_opts['catalogo_beta_hover_lift_offset'] ?? 3);
$hover_spacing_val      = floatval($cb_opts['catalogo_beta_hover_spacing_val'] ?? 0.12);
$hover_brightness_val   = floatval($cb_opts['catalogo_beta_hover_brightness_val'] ?? 1.30);
$hover_underline_thick  = intval($cb_opts['catalogo_beta_hover_underline_thick'] ?? 2);
$hover_tilt_angle       = intval($cb_opts['catalogo_beta_hover_tilt_angle'] ?? 10);

$active_zoom_scale      = floatval($cb_opts['catalogo_beta_active_zoom_scale'] ?? 1.06);
$active_glow_size       = intval($cb_opts['catalogo_beta_active_glow_size'] ?? 18);
$active_underline_thick = intval($cb_opts['catalogo_beta_active_underline_thick'] ?? 2);
$active_border_glow_size= intval($cb_opts['catalogo_beta_active_border_glow_size'] ?? 10);

$show_category_hud = !isset($cb_opts['catalogo_beta_show_category_hud']) || !empty($cb_opts['catalogo_beta_show_category_hud']);
$cart_disabled     = !empty($cb_opts['catalogo_beta_disable_cart']);

$logo_glow_enabled   = !empty($cb_opts['catalogo_beta_logo_glow_enabled']);
$logo_glow_hover     = !empty($cb_opts['catalogo_beta_logo_glow_hover']);
$logo_glow_active    = !empty($cb_opts['catalogo_beta_logo_glow_active']);
$logo_glow_color     = $cb_opts['catalogo_beta_logo_glow_color'] ?? '#c9a84c';
$logo_glow_intensity = $cb_opts['catalogo_beta_logo_glow_intensity'] ?? 'medium';

$home_mode   = $cb_opts['catalogo_beta_home_mode'] ?? 'native';
$home_slides = $cb_opts['catalogo_beta_home_slides'] ?? Koux_Catalogo_Beta::default_options()['catalogo_beta_home_slides'];

$hero_bg_mode       = $cb_opts['catalogo_beta_hero_bg_mode'] ?? 'image';
$hero_anim_engine   = $cb_opts['catalogo_beta_hero_animated_bg'] ?? 'saas_mesh_glow';
$hero_anim_color_1  = $cb_opts['catalogo_beta_hero_anim_color_1'] ?? '#00d4aa';
$hero_anim_color_2  = $cb_opts['catalogo_beta_hero_anim_color_2'] ?? '#3b82f6';
$hero_anim_speed    = $cb_opts['catalogo_beta_hero_anim_speed'] ?? 'normal';
$hero_anim_mouse_gw = !isset($cb_opts['catalogo_beta_hero_anim_mouse_glow']) || !empty($cb_opts['catalogo_beta_hero_anim_mouse_glow']) ? '1' : '0';
$hero_darkness      = intval($cb_opts['catalogo_beta_hero_overlay_darkness'] ?? 50) / 100;
$hero_img_dt        = !empty($cb_opts['catalogo_beta_hero_img_desktop']) ? $cb_opts['catalogo_beta_hero_img_desktop'] : 'https://koux.com.ar/wp-content/uploads/2024/02/cueros22-1.jpg';
$hero_img_mb        = !empty($cb_opts['catalogo_beta_hero_img_mobile']) ? $cb_opts['catalogo_beta_hero_img_mobile'] : $hero_img_dt;
$hero_title         = $cb_opts['catalogo_beta_hero_title'] ?? 'KOUX';
$hero_subtitle      = $cb_opts['catalogo_beta_hero_subtitle'] ?? 'Nueva Temporada';

$contact_drawer_enabled = !isset($cb_opts['catalogo_beta_contact_drawer_enabled']) || !empty($cb_opts['catalogo_beta_contact_drawer_enabled']);
$store_name            = !empty($cb_opts['catalogo_beta_store_name']) && $cb_opts['catalogo_beta_store_name'] !== 'Showroom Oficial KOUX' ? $cb_opts['catalogo_beta_store_name'] : 'Tienda Koux en Ciudad de Buenos Aires';
$store_address         = $cb_opts['catalogo_beta_store_address']         ?? 'Malabia 15, Villa Crespo, C.A.B.A., C1414DLA';
$store_hours           = $cb_opts['catalogo_beta_store_hours']           ?? 'Lun a Vie: 10:00 a 19:00 hs | Sáb: 10:00 a 14:00 hs';
$store_phone_raw       = $cb_opts['catalogo_beta_store_phone']           ?? '(+54) 9 11 2397 7082';
$store_phone           = (strpos($store_phone_raw, '4857-2351') !== false) ? '(+54) 9 11 2397 7082' : $store_phone_raw;
$store_email           = $cb_opts['catalogo_beta_store_email']           ?? 'cueros@koux.com.ar';
$store_photo           = $cb_opts['catalogo_beta_store_photo']           ?? 'https://koux.com.ar/wp-content/uploads/2024/02/cueros22-1.jpg';
$store_maps_query      = $cb_opts['catalogo_beta_store_maps_query']      ?? 'Malabia 15, Villa Crespo, Buenos Aires';
$wa_phone              = $cb_opts['catalogo_beta_whatsapp_phone']        ?? ($plugin_opts['whatsapp_phone'] ?? '5491123977082');
$wa_default_msg        = $cb_opts['catalogo_beta_whatsapp_default_msg']  ?? ($plugin_opts['whatsapp_message'] ?? '¡Hola KOUX! Quisiera hacer una consulta...');
$contact_scroll_trig   = !isset($cb_opts['catalogo_beta_contact_scroll_trigger']) || !empty($cb_opts['catalogo_beta_contact_scroll_trigger']);
$contact_btn_pos       = $cb_opts['catalogo_beta_contact_btn_position']  ?? 'right';
$contact_float_text    = $cb_opts['catalogo_beta_contact_float_text']     ?? 'WhatsApp & Local';
$contact_fold_delay   = floatval($cb_opts['catalogo_beta_contact_fold_delay'] ?? 3.5);
$contact_fold_opacity = floatval(($cb_opts['catalogo_beta_contact_fold_opacity'] ?? 35) / 100);
$contact_float_bottom_mb = intval($cb_opts['catalogo_beta_contact_float_bottom_mb'] ?? 20);
$status_badge_style     = $cb_opts['catalogo_beta_status_badge_style']     ?? 'pill';
$status_open_text       = $cb_opts['catalogo_beta_status_open_text']        ?? '🟢 Abierto ahora';
$status_closed_text     = $cb_opts['catalogo_beta_status_closed_text']      ?? '🔴 Cerrado ahora';
$contact_float_style    = $cb_opts['catalogo_beta_contact_float_style']     ?? 'pill';
$contact_btn_anim       = $cb_opts['catalogo_beta_contact_btn_animation']  ?? 'pulse';
$contact_drawer_effect  = $cb_opts['catalogo_beta_contact_drawer_effect']   ?? 'expand';
$wa_chips               = $cb_opts['catalogo_beta_whatsapp_chips']          ?? [
    ['label' => '📦 Envio y Cambio de talles', 'msg' => 'El envio y cambio es gratuito. Hablanos para realizar tu cambio'],
    ['label' => '📐 Ayuda de Talle', 'msg' => 'Revisa la tabla de talles de cada producto y no dudes en consultarnos por dudas'],
    ['label' => '💼 Mayoristas', 'msg' => 'Esperamos tu consulta por Whatsapp o nuestro local'],
    ['label' => '🇺🇾 Ventas Uruguay', 'msg' => 'Visita nuestra web de uruguay para visitarnos directamente en Montevideo! www.koux.uy'],
    ['label' => '✈️ Ventas Internacionales', 'msg' => 'Realizamos ventas internacionales con envio gratuito con la 3era unidad. Consultanos'],
];
$home_dots_display     = $cb_opts['catalogo_beta_home_dots_display']     ?? 'all';

$peek_map = [
    'none'   => '1.0',
    'subtle' => '0.94',
    'medium' => '0.88',
    'large'  => '0.82',
];
$peek_factor = $peek_map[$sneak_peek] ?? '0.94';

// ─── Detección de Producto Directo (SPA) ──────────────────────────────────
$requested_product_id = 0;
if (function_exists('is_product') && is_product()) {
    global $post;
    if ($post && $post->post_type === 'product') {
        $requested_product_id = $post->ID;
    }
}
$is_direct_checkout = function_exists('is_checkout') && is_checkout() && (!function_exists('is_order_received_page') || !is_order_received_page()) && (!function_exists('is_wc_endpoint_url') || !is_wc_endpoint_url('order-pay'));

// ─── Carga inicial de categorías y productos ─────────────────────────────
$categories   = $show_cats ? Koux_Catalogo_Beta::get_categories() : [];
$custom_pages = Koux_Catalogo_Beta::get_custom_pages();
$all_cfg      = Koux_Catalogo_Beta::get_all_category_config();
$index_cfg    = Koux_Catalogo_Beta::get_index_category_config();

$nav_items = [];

if (!empty($index_cfg['enabled'])) {
    $idx_item = new stdClass();
    $idx_item->is_page      = false;
    $idx_item->is_index     = true;
    $idx_item->slug         = 'index';
    $idx_item->custom_label = $index_cfg['label'];
    $idx_item->custom_order = intval($index_cfg['order'] ?? 0);
    $nav_items[] = $idx_item;
}

if (!empty($all_cfg['enabled'])) {
    $all_item = new stdClass();
    $all_item->is_page      = false;
    $all_item->slug         = 'all';
    $all_item->custom_label = $all_cfg['label'];
    $all_item->custom_order = intval($all_cfg['order'] ?? 10);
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

// Mapeo exhaustivo de páginas y módulos para navegación global (Header, Portada y Slides)
$all_pages_map = [];
$wp_pages_list = get_pages(['post_status' => 'publish', 'number' => 100]);
if (is_array($wp_pages_list)) {
    foreach ($wp_pages_list as $wp_p) {
        $p_url = get_permalink($wp_p->ID);
        if (!empty($wp_p->post_content)) {
            if (preg_match('/\[prontera_fotos\s+id=["\']?([a-zA-Z0-9_-]+)["\']?\]/', $wp_p->post_content, $m)) {
                $p_url = home_url('/prontera_fotos?id=' . $m[1]);
            } elseif (preg_match('/\[prontera_galeria\s+id=["\']?([a-zA-Z0-9_-]+)["\']?\]/', $wp_p->post_content, $m)) {
                $p_url = home_url('/prontera_galeria?id=' . $m[1]);
            }
        }
        $p_info = [
            'id'        => $wp_p->ID,
            'slug'      => $wp_p->post_name,
            'page_slug' => 'page_' . $wp_p->ID,
            'title'     => $wp_p->post_title,
            'url'       => $p_url,
        ];
        $all_pages_map[$wp_p->post_name]             = $p_info;
        $all_pages_map['page_' . $wp_p->ID]          = $p_info;
        $all_pages_map[strval($wp_p->ID)]            = $p_info;
        $all_pages_map[strtolower($wp_p->post_name)] = $p_info;
        $all_pages_map[strtolower($wp_p->post_title)] = $p_info;
    }
}

// Módulos virtuales de Prontera
$all_pages_map['prontera_galeria'] = [
    'id' => 0, 'slug' => 'prontera_galeria', 'page_slug' => 'prontera_galeria', 'title' => 'Galería de Videos', 'url' => home_url('/prontera_galeria')
];
$all_pages_map['prontera_fotos'] = [
    'id' => 0, 'slug' => 'prontera_fotos', 'page_slug' => 'prontera_fotos', 'title' => 'Galería de Fotos', 'url' => home_url('/prontera_fotos')
];
$all_pages_map['prontera_nosotros'] = [
    'id' => 0, 'slug' => 'prontera_nosotros', 'page_slug' => 'prontera_nosotros', 'title' => 'Nosotros', 'url' => home_url('/prontera_nosotros')
];

// Detección de Modo Mayorista y Categoría Solicitada vía URL
global $wp;
$is_wholesale = Koux_Catalogo_Beta::is_wholesale_mode();
$spa_opts     = function_exists('get_option') ? get_option('prontera_spa_options', []) : [];
$ws_opts      = get_option('koux_wc_sync_options', []);
$ws_slug      = !empty($spa_opts['wholesale_slug']) ? sanitize_title($spa_opts['wholesale_slug']) : (!empty($ws_opts['wholesale_slug']) ? sanitize_title($ws_opts['wholesale_slug']) : 'mayorista');
$ws_discount  = intval($spa_opts['wholesale_discount_percent'] ?? ($ws_opts['wholesale_discount_percent'] ?? 20));
if ($ws_discount <= 0 || $ws_discount > 100) $ws_discount = 20;
$ws_label     = !empty($spa_opts['wholesale_label']) ? $spa_opts['wholesale_label'] : ($ws_opts['wholesale_label'] ?? 'Precio mayorista');
$ws_color     = !empty($spa_opts['wholesale_price_color']) ? $spa_opts['wholesale_price_color'] : ($ws_opts['wholesale_price_color'] ?? '#00d4aa');
$ws_banner_enabled = isset($spa_opts['wholesale_banner_enabled']) ? !empty($spa_opts['wholesale_banner_enabled']) : true;
$ws_banner_title   = !empty($spa_opts['wholesale_banner_title']) ? $spa_opts['wholesale_banner_title'] : 'Portal Mayorista KOUX';
$ws_banner_disc    = !empty($spa_opts['wholesale_banner_discount_text']) ? $spa_opts['wholesale_banner_discount_text'] : ($ws_discount . '% OFF en Todo el Catálogo');
$ws_banner_btn_txt = !empty($spa_opts['wholesale_banner_btn_text']) ? $spa_opts['wholesale_banner_btn_text'] : 'Contactar Ventas Mayoristas';
$ws_banner_btn_url = !empty($spa_opts['wholesale_banner_btn_url']) ? $spa_opts['wholesale_banner_btn_url'] : ('https://wa.me/' . esc_attr($wa_phone) . '?text=' . rawurlencode('¡Hola! Quisiera realizar una consulta o pedido mayorista en KOUX.'));
$ws_advisor_header_btn = isset($spa_opts['wholesale_advisor_header_btn']) ? !empty($spa_opts['wholesale_advisor_header_btn']) : true;
$ws_advisor_text       = !empty($spa_opts['wholesale_advisor_text']) ? $spa_opts['wholesale_advisor_text'] : 'Asesor Mayorista';
$ws_advisor_display    = !empty($spa_opts['wholesale_advisor_display']) ? $spa_opts['wholesale_advisor_display'] : 'icon_text';
$ws_advisor_icon       = !empty($spa_opts['wholesale_advisor_icon']) ? $spa_opts['wholesale_advisor_icon'] : 'whatsapp';
$ws_advisor_url        = !empty($spa_opts['wholesale_advisor_url']) ? $spa_opts['wholesale_advisor_url'] : ('https://wa.me/' . esc_attr($wa_phone) . '?text=' . rawurlencode('¡Hola! Quisiera realizar una consulta o pedido mayorista en KOUX.'));
$ws_advisor_bg_color   = !empty($spa_opts['wholesale_advisor_bg_color']) ? $spa_opts['wholesale_advisor_bg_color'] : $ws_color;
$ws_advisor_txt_color  = !empty($spa_opts['wholesale_advisor_text_color']) ? $spa_opts['wholesale_advisor_text_color'] : '#0a0a0a';

$requested_cat_slug = '';
$req_str = trim($wp->request ?? '', '/');
$is_root_home = !$is_wholesale && (empty($req_str) || (function_exists('is_front_page') && is_front_page()) || (function_exists('is_home') && is_home()));

if (!$is_root_home) {
    if ($is_wholesale && preg_match('#^' . preg_quote($ws_slug, '#') . '/([^/]+)/?$#', $req_str, $wm)) {
        $requested_cat_slug = sanitize_title($wm[1]);
    } elseif (preg_match('#^(?:categoria-producto|categoria|category)/([^/]+)/?$#', $req_str, $cm)) {
        $requested_cat_slug = sanitize_title($cm[1]);
    } elseif (function_exists('is_product_category') && is_product_category()) {
        $queried_obj = get_queried_object();
        if ($queried_obj && !empty($queried_obj->slug)) {
            $requested_cat_slug = $queried_obj->slug;
        }
    } elseif (get_query_var('product_cat')) {
        $requested_cat_slug = get_query_var('product_cat');
    }
    if (empty($requested_cat_slug) && !empty($requested_product_id)) {
        if (preg_match('#^(?:producto|product)/([^/]+)/[^/]+/?$#', $req_str, $pm)) {
            $requested_cat_slug = sanitize_title($pm[1]);
        } else {
            $p_terms = get_the_terms($requested_product_id, 'product_cat');
            if (is_array($p_terms) && !empty($p_terms)) {
                $requested_cat_slug = $p_terms[0]->slug;
            }
        }
    }
}

if (!empty($requested_cat_slug)) {
    $initial_cat_slug = sanitize_title(trim($requested_cat_slug, '/'));
} elseif (!empty($all_cfg['enabled'])) {
    $initial_cat_slug = 'all';
} elseif (!empty($nav_items)) {
    $found_cat_slug = '';
    foreach ($nav_items as $item) {
        if (empty($item->is_page) && empty($item->is_index) && !empty($item->slug) && $item->slug !== 'all' && $item->slug !== 'index') {
            $found_cat_slug = sanitize_title(trim($item->slug, '/'));
            break;
        }
    }
    $initial_cat_slug = !empty($found_cat_slug) ? $found_cat_slug : reset($nav_items)->slug;
} else {
    $initial_cat_slug = 'all';
}

$logo_cfg   = class_exists('Prontera_Catalogo_Beta') ? Prontera_Catalogo_Beta::get_logo_category_config() : Koux_Catalogo_Beta::get_logo_category_config();
$logo_order = intval($logo_cfg['order'] ?? 0);
$logo_label = !empty($logo_cfg['label']) ? $logo_cfg['label'] : 'Inicio';

$cart_cfg   = class_exists('Prontera_Catalogo_Beta') ? Prontera_Catalogo_Beta::get_cart_category_config() : Koux_Catalogo_Beta::get_cart_category_config();
$cart_order = intval($cart_cfg['order'] ?? 999);
$cart_label = !empty($cart_cfg['label']) ? $cart_cfg['label'] : 'Carrito';
$cart_disabled_val = !empty($cb_opts['catalogo_beta_disable_cart']);
$cart_is_active = !empty($cart_cfg['enabled']) && empty($cart_disabled_val);

$edge_prev_label = '';
$edge_next_label = '';

// Construir secuencia completa respetando el orden de todos los elementos (logo, pills, cart)
$complete_seq = [];
$has_index_nav = false;

if (!empty($nav_items)) {
    foreach ($nav_items as $it) {
        if (!empty($it->is_index) || $it->slug === 'index') {
            $has_index_nav = true;
        }
        $complete_seq[] = [
            'type'  => (!empty($it->is_index) || $it->slug === 'index') ? 'index' : 'pill',
            'slug'  => $it->slug,
            'name'  => !empty($it->custom_label) ? $it->custom_label : ($it->name ?? ''),
            'order' => intval($it->custom_order ?? 0),
        ];
    }
}

if (!$has_index_nav) {
    $complete_seq[] = [
        'type'  => 'index',
        'slug'  => 'index',
        'name'  => $logo_label,
        'order' => $logo_order,
    ];
}

if ($cart_is_active) {
    $complete_seq[] = [
        'type'  => 'cart',
        'slug'  => 'cart',
        'name'  => $cart_label,
        'order' => $cart_order,
    ];
}

// Ordenar secuencia completa por su order ascendente
usort($complete_seq, function($a, $b) {
    return $a['order'] <=> $b['order'];
});

if (!empty($complete_seq)) {
    $seq_count = count($complete_seq);
    $curr_seq_idx = -1;
    if ($is_root_home || empty($initial_cat_slug)) {
        foreach ($complete_seq as $k => $it) {
            if ($it['type'] === 'index') {
                $curr_seq_idx = $k;
                break;
            }
        }
    } else {
        foreach ($complete_seq as $k => $it) {
            if ($it['slug'] === $initial_cat_slug) {
                $curr_seq_idx = $k;
                break;
            }
        }
    }
    if ($curr_seq_idx === -1) $curr_seq_idx = 0;

    $prev_seq_idx = ($curr_seq_idx > 0) ? $curr_seq_idx - 1 : $seq_count - 1;
    $next_seq_idx = ($curr_seq_idx < $seq_count - 1) ? $curr_seq_idx + 1 : 0;

    $edge_prev_label = $complete_seq[$prev_seq_idx]['name'];
    $edge_next_label = $complete_seq[$next_seq_idx]['name'];
}

$result   = Koux_Catalogo_Beta::get_products($per_page, 1, $initial_cat_slug);
$products = $result['products'];
$has_more = $result['has_more'];

// ─── Nonce AJAX ──────────────────────────────────────────────────────────────
$ajax_nonce = wp_create_nonce('koux_catalogo_nonce');
$ajax_url   = admin_url('admin-ajax.php');
if (is_ssl() || (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https') || (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on')) {
    $ajax_url = set_url_scheme($ajax_url, 'https');
}

// ─── Google Font URL ──────────────────────────────────────────────────────────
$swipe_font   = $cb_opts['catalogo_beta_swipe_font_family'] ?? 'Montserrat';
$swipe_weight = $cb_opts['catalogo_beta_swipe_font_weight'] ?? '400';

$gfonts_map = [
    'Inter'             => 'Inter:wght@100;200;300;400;500;600;700;800;900',
    'Outfit'            => 'Outfit:wght@100;200;300;400;500;600;700;800;900',
    'Space Grotesk'     => 'Space+Grotesk:wght@300;400;500;600;700',
    'Roboto'            => 'Roboto:wght@100;300;400;500;700;900',
    'DM Sans'           => 'DM+Sans:wght@100;200;300;400;500;600;700;800;900',
    'Plus Jakarta Sans' => 'Plus+Jakarta+Sans:wght@200;300;400;500;600;700;800',
    'Montserrat'        => 'Montserrat:wght@100;200;300;400;500;600;700;800;900',
    'Cinzel'            => 'Cinzel:wght@400;500;600;700;800;900',
    'Syne'              => 'Syne:wght@400;500;600;700;800',
    'Unbounded'         => 'Unbounded:wght@300;400;500;600;700;800;900',
    'Playfair Display'  => 'Playfair+Display:ital,wght@0,400;0,600;0,700;0,800;0,900;1,400',
    'Bebas Neue'        => 'Bebas+Neue:wght@400',
    'Manrope'           => 'Manrope:wght@300;400;500;600;700;800',
];
$fonts_to_load = array_filter(array_unique([$font, $swipe_font, $hdr_font_fam]), function($f) {
    return !empty($f) && $f !== 'inherit';
});
$gfont_queries = [];
foreach ($fonts_to_load as $f) {
    if (isset($gfonts_map[$f])) {
        $gfont_queries[] = $gfonts_map[$f];
    }
}
$gfont_query = implode('&family=', $gfont_queries);

while (ob_get_level() > 0) {
    ob_end_clean();
}
?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
    <meta charset="<?php bloginfo('charset'); ?>">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="<?php echo esc_attr($bg); ?>">
    <?php
    $cb_seo_is_wc = class_exists('WooCommerce');
    $cb_seo_name  = trim((string) get_bloginfo('name'));
    $cb_seo_desc  = trim((string) get_bloginfo('description'));
    $cb_resolved_seo = class_exists('Prontera_Admin_UI') ? Prontera_Admin_UI::get_resolved_seo($cb_opts) : null;
    if ($cb_resolved_seo && (!empty($cb_opts['seo_site_title']) || !empty($cb_opts['seo_meta_description']) || !empty($cb_opts['seo_og_title']))) {
        $cb_seo_name      = $cb_resolved_seo['site_name'];
        $cb_meta_title    = $cb_resolved_seo['title'];
        $cb_meta_desc     = $cb_resolved_seo['description'];
        $cb_og_title      = $cb_resolved_seo['og_title'];
        $cb_og_desc       = $cb_resolved_seo['og_desc'];
        $cb_canonical_url = $cb_resolved_seo['canonical'];
    } else {
        if ($cb_seo_is_wc) {
            $cb_meta_title = 'Catálogo — ' . $cb_seo_name;
            $cb_meta_desc  = 'Explorar el catálogo completo de ' . $cb_seo_name . '. Imágenes, precios y cuotas.';
        } else {
            $cb_meta_title = $cb_seo_desc !== '' ? ($cb_seo_name . ' — ' . $cb_seo_desc) : $cb_seo_name;
            $cb_meta_desc  = $cb_seo_desc !== '' ? $cb_seo_desc : $cb_seo_name;
        }
        $cb_og_title      = $cb_meta_title;
        $cb_og_desc       = $cb_meta_desc;
        $cb_req_path      = (isset($GLOBALS['wp']) && is_object($GLOBALS['wp']) && isset($GLOBALS['wp']->request)) ? $GLOBALS['wp']->request : '';
        $cb_canonical_url = home_url(add_query_arg([], $cb_req_path));
    }
    $GLOBALS['prontera_spa_seo_printed'] = true;
    ?>
    <title><?php echo esc_html($cb_meta_title); ?></title>
    <meta name="description" content="<?php echo esc_attr($cb_meta_desc); ?>">
    <meta property="og:type" content="website">
    <meta property="og:site_name" content="<?php echo esc_attr($cb_seo_name); ?>">
    <meta property="og:title" content="<?php echo esc_attr($cb_og_title); ?>">
    <meta property="og:description" content="<?php echo esc_attr($cb_og_desc); ?>">
    <meta property="og:url" content="<?php echo esc_url($cb_canonical_url); ?>">

    <!-- Google Fonts -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=<?php echo esc_attr($gfont_query); ?>&display=swap" rel="stylesheet">

    <?php wp_head(); ?>

    <?php
    $ka_opts = class_exists('Prontera_Analytics') ? Prontera_Analytics::get_options() : [];
    $ka_enabled = !empty($ka_opts['enabled']);
    $ka_ga4 = !empty($ka_opts['ga4_id']) ? esc_attr(trim($ka_opts['ga4_id'])) : '';
    $ka_pixel = !empty($ka_opts['meta_pixel_id']) ? esc_attr(trim($ka_opts['meta_pixel_id'])) : '';
    $ka_clarity = !empty($ka_opts['clarity_id']) ? esc_attr(trim($ka_opts['clarity_id'])) : '';
    ?>
    <?php if ($ka_enabled && !empty($ka_ga4)): ?>
    <!-- Google Analytics 4 (KouxAnalytics) -->
    <script async src="https://www.googletagmanager.com/gtag/js?id=<?php echo $ka_ga4; ?>"></script>
    <script>
      window.dataLayer = window.dataLayer || [];
      function gtag(){dataLayer.push(arguments);}
      gtag('js', new Date());
      gtag('config', '<?php echo $ka_ga4; ?>');
    </script>
    <?php endif; ?>

    <?php if ($ka_enabled && !empty($ka_pixel)): ?>
    <!-- Meta Pixel (KouxAnalytics) -->
    <script>
    !function(f,b,e,v,n,t,s)
    {if(f.fbq)return;n=f.fbq=function(){n.callMethod?
    n.callMethod.apply(n,arguments):n.queue.push(arguments)};
    if(!f._fbq)f._fbq=n;n.push=n;n.loaded=!0;n.version='2.0';
    n.queue=[];t=b.createElement(e);t.async=!0;
    t.src=v;s=b.getElementsByTagName(e)[0];
    s.parentNode.insertBefore(t,s)}(window, document,'script',
    'https://connect.facebook.net/en_US/fbevents.js');
    fbq('init', '<?php echo $ka_pixel; ?>');
    fbq('track', 'PageView');
    </script>
    <?php endif; ?>

    <?php if ($ka_enabled && !empty($ka_clarity)): ?>
    <!-- Microsoft Clarity (KouxAnalytics) -->
    <script type="text/javascript">
    (function(c,l,a,r,i,t,y){
        c[a]=c[a]||function(){(c[a].q=c[a].q||[]).push(arguments)};
        t=l.createElement(r);t.async=1;t.src="https://www.clarity.ms/tag/"+i;
        y=l.getElementsByTagName(r)[0];y.parentNode.insertBefore(t,y);
    })(window, document, "clarity", "script", "<?php echo $ka_clarity; ?>");
    </script>
    <?php endif; ?>

    <script>
    window.KOUX_ANALYTICS_CONFIG = <?php echo json_encode([
        'enabled'       => $ka_enabled,
        'ajax_url'      => '/wp-admin/admin-ajax.php',
        'ga4_id'        => $ka_ga4,
        'meta_pixel_id' => $ka_pixel,
        'clarity_id'    => $ka_clarity,
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); ?>;

    <?php
    $spa_opts_sc = function_exists('get_option') ? get_option('prontera_spa_options', []) : [];
    $sc_coords_fem  = !empty($spa_opts_sc['size_chart_coords_fem'])  ? $spa_opts_sc['size_chart_coords_fem']  : (class_exists('Prontera_Plugin') ? Prontera_Plugin::default_size_chart_coords_fem() : []);
    $sc_coords_masc = !empty($spa_opts_sc['size_chart_coords_masc']) ? $spa_opts_sc['size_chart_coords_masc'] : (class_exists('Prontera_Plugin') ? Prontera_Plugin::default_size_chart_coords_masc() : []);
    ?>
    window.KOUX_SIZE_CHART_CONFIG = {
        coords_fem: <?php echo json_encode($sc_coords_fem, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); ?>,
        coords_masc: <?php echo json_encode($sc_coords_masc, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); ?>
    };
    </script>

    <style>
    /* ─── Reset & Base ──────────────────────────────────────────────────── */
    *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }

    :root {
        --cb-bg:          <?php echo esc_attr($bg); ?>;
        --cb-card-bg:     <?php echo esc_attr($card_bg); ?>;
        --cb-text:        <?php echo esc_attr($text_color); ?>;
        --cb-accent:      <?php echo esc_attr($accent); ?>;
        --cb-price:       <?php echo esc_attr($price_c); ?>;
        --cb-installment: <?php echo esc_attr($inst_c); ?>;
        --cb-header-bg:   <?php echo esc_attr($header_bg); ?>;
        --cb-font:        '<?php echo esc_attr($font); ?>', -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif;
        --cb-fw-title:    <?php echo esc_attr($fw_title); ?>;
        --cb-fs-title:    <?php echo esc_attr($fs_title); ?>px;
        --cb-fs-price:    <?php echo esc_attr($fs_price); ?>px;
        --cb-radius:      <?php echo esc_attr($radius); ?>px;
        --cb-cols:        <?php echo esc_attr($cols_dt); ?>;
        --cb-cols-mb:     <?php echo esc_attr($cols_mb); ?>;
        --cb-rows-dt:     <?php echo esc_attr($rows_dt); ?>;
        --cb-rows-mb:     <?php echo esc_attr($rows_mb); ?>;
        --cb-gap:         6px;
        --cb-header-h:    <?php echo esc_attr($hdr_h_mb); ?>px;
        --cb-header-h-dt: <?php echo esc_attr($hdr_h_dt); ?>px;
        --cb-header-px-mb: <?php echo esc_attr($hdr_px_mb); ?>px;
        --cb-header-px-dt: <?php echo esc_attr($hdr_px_dt); ?>px;
        --cb-header-gap-mb: <?php echo esc_attr($hdr_gap_mb); ?>px;
        --cb-header-gap-dt: <?php echo esc_attr($hdr_gap_dt); ?>px;
        --cb-header-bg-static: <?php echo esc_attr(wp_strip_all_tags($hdr_bg_static)); ?>;
        --cb-header-bg-scrolled: <?php echo esc_attr(wp_strip_all_tags($hdr_bg_scrolled)); ?>;
        --cb-header-blur-static: <?php echo esc_attr($hdr_blur_static); ?>px;
        --cb-header-blur-scrolled: <?php echo esc_attr($hdr_blur_scrolled); ?>px;
        --cb-header-border-color: <?php echo $hdr_border_on ? esc_attr($hdr_border_c) : 'transparent'; ?>;
        --cb-header-logo-size-dt: <?php echo esc_attr($hdr_logo_dt); ?>px;
        --cb-header-pills-size-dt: <?php echo esc_attr($hdr_pills_dt); ?>px;
        --cb-header-cart-size-dt: <?php echo esc_attr($hdr_cart_dt); ?>px;
        --cb-header-font: <?php echo ($hdr_font_fam !== 'inherit') ? "'".esc_attr($hdr_font_fam)."', " : ''; ?>var(--cb-font);
        --cb-header-fw: <?php echo esc_attr($hdr_font_fw); ?>;
        --cb-header-tt: <?php echo esc_attr($hdr_font_tt); ?>;
        --cb-header-ls: <?php echo esc_attr($hdr_font_ls); ?>;
        --cb-img-ratio:   <?php echo esc_attr($img_ratio === 'auto' ? 'auto' : str_replace('/', ' / ', $img_ratio)); ?>;
        --cb-img-fit:     <?php echo esc_attr($img_fit); ?>;
        --cb-img-bg:      <?php echo esc_attr($img_bg); ?>;
        --cb-text-align:  <?php echo esc_attr($txt_align); ?>;
        --cb-price-justify: <?php echo $txt_align === 'center' ? 'center' : ($txt_align === 'right' ? 'flex-end' : 'flex-start'); ?>;
        --cb-peek-factor: <?php echo esc_attr($peek_factor); ?>;
        --cb-anim-duration: <?php echo esc_attr($anim_dur); ?>s;
        --cb-title-anim-dur: <?php echo esc_attr($title_anim_dur); ?>s;
        --cb-dt-scale-title: <?php echo esc_attr($factor_title_dt); ?>;
        --cb-dt-scale-price: <?php echo esc_attr($factor_price_dt); ?>;
        --cb-dt-scale-aux: <?php echo esc_attr($factor_aux_dt); ?>;
        --cb-logo-collapsed-size: <?php echo esc_attr($logo_collapsed_sz); ?>px;
        --cb-overlay-title-color: <?php echo esc_attr($cb_opts['catalogo_beta_title_overlay_color'] ?? '#FFD700'); ?>;
        --cb-initial-title-color: <?php echo esc_attr($cb_opts['catalogo_beta_initial_title_color'] ?? $cb_opts['catalogo_beta_title_overlay_color'] ?? '#FFD700'); ?>;
        --cb-final-title-color: <?php echo esc_attr($cb_opts['catalogo_beta_final_title_color'] ?? '#FFFFFF'); ?>;
        --cb-controls-fade-opacity: <?php echo floatval(($cb_opts['catalogo_beta_controls_autofade_opacity'] ?? 20) / 100); ?>;
        --cb-arrow-v-size-mb: <?php echo intval($cb_opts['catalogo_beta_arrow_vertical_size_mobile'] ?? 14); ?>px;
        --cb-arrow-v-size-dt: <?php echo intval($cb_opts['catalogo_beta_arrow_vertical_size_desktop'] ?? 18); ?>px;
        --cb-arrow-h-size-mb: <?php echo intval($cb_opts['catalogo_beta_arrow_horizontal_size_mobile'] ?? 14); ?>px;
        --cb-arrow-h-size-dt: <?php echo intval($cb_opts['catalogo_beta_arrow_horizontal_size_desktop'] ?? 20); ?>px;
        --cb-swipe-font: '<?php echo esc_attr($swipe_font); ?>', var(--cb-font);
        --cb-swipe-weight: <?php echo esc_attr($swipe_weight); ?>;
    }

    html, body {
        height: 100%;
        overflow: hidden;
        background: var(--cb-bg);
        color: var(--cb-text);
        font-family: var(--cb-font);
        -webkit-font-smoothing: antialiased;
        -moz-osx-font-smoothing: grayscale;
    }

    a { text-decoration: none; color: inherit; }
    img { display: block; max-width: 100%; }
    button { font-family: var(--cb-font); cursor: pointer; border: none; background: none; }

    /* ─── Layout principal ──────────────────────────────────────────────── */
    #cb-app {
        display: flex;
        flex-direction: column;
        height: 100vh; /* fallback */
        height: 100dvh;
        overflow: hidden;
    }

    /* ─── Header ────────────────────────────────────────────────────────── */
    #cb-header {
        position: fixed;
        top: 0;
        left: 0;
        right: 0;
        width: 100%;
        height: calc(var(--cb-header-h) + env(safe-area-inset-top, 0px));
        padding: env(safe-area-inset-top, 0px) var(--cb-header-px-mb) 0;
        flex-shrink: 0;
        background: var(--cb-header-bg-static);
        backdrop-filter: blur(var(--cb-header-blur-static));
        -webkit-backdrop-filter: blur(var(--cb-header-blur-static));
        border-bottom: 1px solid var(--cb-header-border-color);
        display: flex;
        align-items: center;
        gap: var(--cb-header-gap-mb);
        z-index: 100000;
        font-family: var(--cb-header-font);
        transition: background 0.35s ease, backdrop-filter 0.35s ease, border-color 0.35s ease, box-shadow 0.35s ease, height 0.35s ease;
    }

    /* Transiciones horizontales GPU-accelerated para páginas SPA (#cb-page-iframe) */
    #cb-page-iframe {
        transition: transform 0.28s cubic-bezier(0.22, 1, 0.36, 1), opacity 0.24s ease;
        transform: translate3d(0, 0, 0);
        opacity: 1;
    }
    #cb-page-iframe.cb-animating { will-change: transform, opacity; }
    #cb-page-iframe.cb-h-dragging { transition: none !important; will-change: transform; }
    #cb-page-iframe.cb-slide-out-left { transform: translate3d(-28px, 0, 0); opacity: 0; }
    #cb-page-iframe.cb-slide-out-right { transform: translate3d(28px, 0, 0); opacity: 0; }
    #cb-page-iframe.cb-slide-in-from-right { transition: none; transform: translate3d(28px, 0, 0); opacity: 0; }
    #cb-page-iframe.cb-slide-in-from-left { transition: none; transform: translate3d(-28px, 0, 0); opacity: 0; }
    .cb-edge-arrow.cb-peek-active {
        opacity: 1 !important;
        padding: 8px 14px !important;
        gap: 6px !important;
        border-color: rgba(255, 255, 255, 0.35) !important;
    }
    .cb-edge-arrow.cb-peek-active .cb-edge-label {
        max-width: 240px !important;
        opacity: 1 !important;
    }
    .cb-edge-arrow.cb-peek-ready {
        background: var(--cb-accent, #ffffff) !important;
        border-color: var(--cb-accent, #ffffff) !important;
        color: #000000 !important;
    }
    @media (prefers-reduced-motion: reduce) {
        #cb-page-iframe { transition: none !important; transform: none !important; }
    }

    #cb-header .cb-cat-pill,
    #cb-header .cb-logo-text,
    #cb-header #cb-logo-link,
    #cb-header .cb-topbar-text,
    #cb-header #cb-cart {
        font-family: var(--cb-header-font) !important;
        font-weight: var(--cb-header-fw);
        text-transform: var(--cb-header-tt);
        letter-spacing: var(--cb-header-ls);
    }

    /* Desktop Header & Granular Scaling */
    @media (min-width: 641px) {
        :root {
            --cb-header-h: var(--cb-header-h-dt);
            --cb-header-scale: <?php echo $hdr_scaling ? 'calc(var(--cb-header-h) / 70)' : '1'; ?>;
        }
        #cb-app {
            position: relative;
        }
        #cb-header {
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            width: 100%;
            height: var(--cb-header-h);
            z-index: 100000;
            background: var(--cb-header-bg-static);
            backdrop-filter: blur(var(--cb-header-blur-static));
            -webkit-backdrop-filter: blur(var(--cb-header-blur-static));
            border-bottom: 1px solid var(--cb-header-border-color);
            padding: 0 var(--cb-header-px-dt);
            gap: calc(var(--cb-header-gap-dt) * var(--cb-header-scale, 1));
            transition: background 0.35s ease, backdrop-filter 0.35s ease, border-color 0.35s ease, box-shadow 0.35s ease, height 0.35s ease;
        }
        #cb-header.is-scrolled,
        #cb-header.cb-logo-merged {
            position: fixed;
            background: var(--cb-header-bg-scrolled) !important;
            backdrop-filter: blur(var(--cb-header-blur-scrolled)) !important;
            -webkit-backdrop-filter: blur(var(--cb-header-blur-scrolled)) !important;
            border-bottom: 1px solid var(--cb-header-border-color) !important;
            box-shadow: 0 4px 24px rgba(0, 0, 0, 0.6) !important;
        }

        /* ─── Header Hover Effect (Imagen / Fondo) ────────────────────────── */
        #cb-header:hover {
            <?php if (!empty($hdr_hover_img)): ?>
                background: url('<?php echo esc_url($hdr_hover_img); ?>') center/cover no-repeat !important;
            <?php else: ?>
                backdrop-filter: blur(calc(var(--cb-header-blur-static, 16px) * 1.5)) !important;
                -webkit-backdrop-filter: blur(calc(var(--cb-header-blur-static, 16px) * 1.5)) !important;
            <?php endif; ?>
            transition: background 0.4s ease, backdrop-filter 0.4s ease;
        }

        /* ─── Disposiciones de Header Desktop ────────────────────────────────── */
        @media (min-width: 769px) {
            /* 1. Center Logo Split */
            #cb-header.cb-layout-center_logo_split {
                display: flex !important;
                align-items: center !important;
                justify-content: space-between !important;
            }
            #cb-header.cb-layout-center_logo_split #cb-logo {
                order: 2 !important;
                margin: 0 auto !important;
                flex-shrink: 0 !important;
            }
            #cb-header.cb-layout-center_logo_split #cb-logo-sep {
                display: none !important;
            }
            #cb-header.cb-layout-center_logo_split #cb-categories-left,
            #cb-header.cb-layout-center_logo_split .cb-categories-split:first-of-type {
                order: 1 !important;
                flex: 1 !important;
                display: flex !important;
                align-items: center !important;
                justify-content: flex-end !important;
                gap: 6px !important;
                overflow-x: auto !important;
                scrollbar-width: none !important;
            }
            #cb-header.cb-layout-center_logo_split #cb-categories-right,
            #cb-header.cb-layout-center_logo_split .cb-categories-split:last-of-type {
                order: 3 !important;
                flex: 1 !important;
                display: flex !important;
                align-items: center !important;
                justify-content: flex-start !important;
                gap: 6px !important;
                overflow-x: auto !important;
                scrollbar-width: none !important;
            }
            #cb-header.cb-layout-center_logo_split #cb-cart {
                order: 4 !important;
            }

            /* 2. Center Logo Below */
            #cb-header.cb-layout-center_logo_below {
                display: flex !important;
                flex-direction: column !important;
                justify-content: center !important;
                align-items: center !important;
                gap: 8px !important;
                padding-top: 10px !important;
                padding-bottom: 10px !important;
                height: auto !important;
                min-height: var(--cb-header-h-dt) !important;
            }
            #cb-header.cb-layout-center_logo_below #cb-logo {
                margin: 0 auto !important;
            }
            #cb-header.cb-layout-center_logo_below #cb-logo-sep {
                display: none !important;
            }
            #cb-header.cb-layout-center_logo_below #cb-categories {
                justify-content: center !important;
                width: 100% !important;
            }
            #cb-header.cb-layout-center_logo_below #cb-cart {
                position: absolute !important;
                right: var(--cb-header-px-dt) !important;
                top: 16px !important;
            }

            /* 3. Right Logo */
            #cb-header.cb-layout-right_logo {
                flex-direction: row-reverse !important;
            }
            #cb-header.cb-layout-right_logo #cb-categories {
                justify-content: flex-end !important;
            }
        }

        /* ─── Top Bar Promocional (Double Header) ────────────────────────── */
        .cb-header-topbar {
            width: 100%;
            background: rgba(255, 255, 255, 0.06);
            color: var(--cb-text);
            font-size: 11px;
            font-weight: 600;
            text-align: center;
            padding: 6px 16px;
            letter-spacing: 0.04em;
            border-bottom: 1px solid rgba(255, 255, 255, 0.08);
            position: relative;
            z-index: 1001;
            box-sizing: border-box;
            backdrop-filter: blur(8px);
            -webkit-backdrop-filter: blur(8px);
        }

        /* ─── Efectos Hover de Menú (Píldoras) ───────────────────────────── */
        /* 1. Scale */
        #cb-header.cb-menu-hover-scale .cb-cat-pill {
            transition: transform 0.25s cubic-bezier(0.34, 1.56, 0.64, 1), background 0.2s, color 0.2s, box-shadow 0.2s !important;
        }
        #cb-header.cb-menu-hover-scale .cb-cat-pill:hover {
            transform: scale(1.16) !important;
            z-index: 10 !important;
        }

        /* 2. Gravitational */
        #cb-header.cb-menu-hover-gravitational #cb-categories {
            perspective: 1000px;
        }
        #cb-header.cb-menu-hover-gravitational .cb-cat-pill {
            transition: transform 0.15s cubic-bezier(0.25, 1, 0.5, 1);
            will-change: transform;
        }

        #cb-catalog {
            height: 100vh;
            height: 100dvh;
            padding-top: var(--cb-header-h);
            scroll-padding-top: var(--cb-header-h);
            box-sizing: border-box;
        }

        /* Escalado proporcional e individual de elementos del header */
        #cb-logo {
            font-size: calc(var(--cb-header-logo-size-dt) * var(--cb-header-scale, 1));
        }
        #cb-logo a {
            height: auto;
            min-height: calc(var(--cb-header-logo-size-dt) * var(--cb-header-scale, 1));
            display: inline-flex; flex-shrink: 0;
            align-items: center;
        }
        #cb-logo .cb-logo-icon,
        #cb-header.cb-logo-merged #cb-logo.has-merge .cb-logo-icon {
            height: calc(max(var(--cb-header-logo-size-dt), var(--cb-logo-collapsed-size, 36px)) * var(--cb-header-scale, 1));
            max-height: calc(var(--cb-header-h) * 0.75);
            max-width: calc(260px * var(--cb-header-scale, 1));
        }
        #cb-logo-sep {
            height: calc(max(20px, var(--cb-header-logo-size-dt)) * var(--cb-header-scale, 1));
        }
        .cb-cat-pill {
            font-size: calc(var(--cb-header-pills-size-dt) * var(--cb-header-scale, 1));
            padding: calc(6px * var(--cb-header-scale, 1)) calc(16px * var(--cb-header-scale, 1));
            border-radius: calc(24px * var(--cb-header-scale, 1));
            gap: calc(8px * var(--cb-header-scale, 1));
        }
        .cb-btn-style-modern_uppercase .cb-cat-pill {
            font-size: calc(var(--cb-header-pills-size-dt) * var(--cb-header-scale, 1));
        }
        .cb-pill-crumb {
            font-size: calc(var(--cb-header-pills-size-dt) * var(--cb-header-scale, 1));
        }
        #cb-cart {
            font-size: calc(12px * var(--cb-header-scale, 1));
            padding: calc(6px * var(--cb-header-scale, 1)) calc(12px * var(--cb-header-scale, 1));
            gap: calc(8px * var(--cb-header-scale, 1));
        }
        #cb-cart svg {
            width: calc(var(--cb-header-cart-size-dt) * var(--cb-header-scale, 1));
            height: calc(var(--cb-header-cart-size-dt) * var(--cb-header-scale, 1));
        }

        #cb-categories {
            justify-content: <?php echo esc_attr($hdr_align_dt === 'center' ? 'center' : ($hdr_align_dt === 'right' ? 'flex-end' : 'flex-start')); ?>;
        }

        <?php if (!$pills_autocollapse_dt): ?>
        /* En Desktop, si no está activado el auto-contraer, el nombre del producto en el breadcrumb NO se contrae */
        .cb-pill-crumb.folded {
            max-width: 320px !important;
            opacity: 1 !important;
            transform: translateX(0) !important;
        }
        .cb-pill-crumb.folded .cb-pill-crumb-text,
        .cb-pill-crumb.folded .cb-pill-crumb-sep {
            opacity: 1 !important;
            transform: translateX(0) !important;
        }
        .cb-pill-crumb.folded .cb-pill-crumb-dot {
            display: none !important;
        }
        <?php endif; ?>
        .cb-cart-badge {
            font-size: calc(10px * var(--cb-header-scale, 1));
            min-width: calc(18px * var(--cb-header-scale, 1));
            height: calc(18px * var(--cb-header-scale, 1));
        }
    }

    #cb-logo {
        font-size: 16px;
        font-weight: 600;
        letter-spacing: 0.12em;
        color: var(--cb-text);
        text-transform: uppercase;
        white-space: nowrap;
        flex-shrink: 0;
        padding: 0 4px;
        transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease, opacity 0.15s ease;
        display: inline-flex; flex-shrink: 0;
        align-items: center;
    }

    #cb-logo a {
        color: inherit;
        display: inline-flex; flex-shrink: 0;
        align-items: center;
        position: relative;
        text-decoration: none;
    }

    /* ─── Responsive View Selector (Desktop > 768px vs Mobile <= 768px) ── */
    .cb-logo-view {
        display: inline-flex; flex-shrink: 0;
        align-items: center;
        position: relative;
    }

    .cb-logo-view--desktop {
        display: inline-flex; flex-shrink: 0;
        align-items: center;
    }

    .cb-logo-view--mobile {
        display: none;
        align-items: center;
    }

    @media (max-width: 768px) {
        .cb-logo-view--desktop {
            display: none !important;
        }
        .cb-logo-view--mobile {
            display: inline-flex !important;
        }
    }

    /* ─── Estados Desplegado vs Plegado ─── */
    .cb-logo-state {
        display: inline-flex; flex-shrink: 0;
        align-items: center;
        transition: opacity 0.4s cubic-bezier(0.16, 1, 0.3, 1),
                    max-width 0.4s cubic-bezier(0.16, 1, 0.3, 1),
                    transform 0.4s cubic-bezier(0.16, 1, 0.3, 1),
                    filter 0.4s ease;
    }

    .cb-logo-state--expanded {
        opacity: 1;
        max-width: 450px;
        transform: scale(1);
        pointer-events: auto;
    }

    .cb-logo-state--collapsed {
        opacity: 0;
        max-width: 0px;
        overflow: hidden;
        transform: scale(0.85);
        pointer-events: none;
        margin: 0;
        padding: 0;
    }

    /* Cuando el header está fusionado/plegado (Merged al Scroll o Autocollapse) */
    #cb-header.cb-logo-merged .cb-logo-view.has-desktop-merge .cb-logo-state--expanded,
    #cb-header.cb-logo-merged .cb-logo-view.has-mobile-merge .cb-logo-state--expanded {
        opacity: 0;
        max-width: 0px;
        overflow: hidden;
        pointer-events: none;
        transform: scale(0.85);
        margin: 0;
        padding: 0;
    }

    #cb-header.cb-logo-merged .cb-logo-view.has-desktop-merge .cb-logo-state--collapsed,
    #cb-header.cb-logo-merged .cb-logo-view.has-mobile-merge .cb-logo-state--collapsed {
        display: inline-flex; flex-shrink: 0;
        opacity: 1;
        max-width: 350px;
        overflow: visible;
        transform: scale(1);
        pointer-events: auto;
    }

    /* Variantes de Efecto de Plegado */
    #cb-header.cb-fold-none .cb-logo-state {
        transition: none !important;
    }
    #cb-header.cb-fold-fade .cb-logo-state {
        transition: opacity 0.35s ease !important;
    }
    #cb-header.cb-fold-slide_left .cb-logo-state--expanded {
        transition: opacity 0.35s ease, transform 0.35s cubic-bezier(0.16, 1, 0.3, 1), max-width 0.35s cubic-bezier(0.16, 1, 0.3, 1) !important;
    }
    #cb-header.cb-fold-slide_left.cb-logo-merged .cb-logo-state--expanded {
        transform: translateX(-24px) scale(0.85) !important;
    }

    /* ─── Tipografía e Imágenes del Logo ─── */
    #cb-logo .cb-logo-text {
        display: inline-block;
        max-width: 350px;
        overflow: hidden;
        white-space: nowrap;
        transition: color 0.35s ease, text-shadow 0.35s ease;
    }

    #cb-logo .cb-logo-text--collapsed {
        font-size: 13px;
        letter-spacing: 0.08em;
    }

    #cb-logo .cb-logo-main-img,
    #cb-logo .cb-logo-icon,
    #cb-logo .cb-logo-combo-img {
        width: auto;
        object-fit: contain;
        filter: drop-shadow(0 2px 4px rgba(0,0,0,0.3));
        transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease, opacity 0.15s ease;
    }

    #cb-logo .cb-logo-brand-wrap {
        display: inline-flex; flex-shrink: 0;
        flex-direction: column;
        align-items: <?php echo ($logo_tagline_align === 'center' ? 'center' : ($logo_tagline_align === 'right' ? 'flex-end' : 'flex-start')); ?>;
        text-align: <?php echo esc_attr($logo_tagline_align); ?>;
        line-height: 1.1;
    }

    #cb-logo .cb-logo-tagline {
        font-size: 8px;
        letter-spacing: 0.18em;
        color: <?php echo !empty($logo_tagline_color) ? esc_attr($logo_tagline_color) : 'var(--cb-accent, #c9a84c)'; ?>;
        text-align: <?php echo esc_attr($logo_tagline_align); ?>;
        font-weight: 700;
        text-transform: uppercase;
        max-height: 14px;
        opacity: 0.9;
        overflow: hidden;
    }

    #cb-logo .cb-logo-combo-wrap {
        display: inline-flex; flex-shrink: 0;
        align-items: center;
    }

    /* ─── Logo Glow & Iluminación (KOUX ARGENTINA) ───────────────────────── */
    <?php if ($logo_glow_enabled): ?>
    <?php
        $glow_col = !empty($logo_glow_color) ? $logo_glow_color : 'var(--cb-accent, #c9a84c)';
        $glow_map = [
            'subtle'  => '0 0 4px ' . $glow_col,
            'medium'  => '0 0 6px ' . $glow_col . ', 0 0 12px ' . $glow_col,
            'intense' => '0 0 9px ' . $glow_col . ', 0 0 18px ' . $glow_col,
        ];
        $shadow_val = $glow_map[$logo_glow_intensity] ?? $glow_map['subtle'];
    ?>
    <?php if ($logo_glow_hover): ?>
    #cb-logo a:hover .cb-logo-text,
    #cb-logo a:hover {
        color: <?php echo esc_attr($glow_col); ?> !important;
        text-shadow: <?php echo esc_attr(wp_strip_all_tags($shadow_val)); ?> !important;
    }
    #cb-logo a:hover img {
        filter: drop-shadow(0 0 8px <?php echo esc_attr($glow_col); ?>) !important;
    }
    <?php endif; ?>

    <?php if ($logo_glow_active): ?>
    #cb-logo.active a .cb-logo-text,
    #cb-logo.active a,
    #cb-logo a.active .cb-logo-text {
        color: <?php echo esc_attr($glow_col); ?> !important;
        text-shadow: <?php echo esc_attr(wp_strip_all_tags($shadow_val)); ?> !important;
    }
    #cb-logo.active img,
    #cb-logo a.active img {
        filter: drop-shadow(0 0 8px <?php echo esc_attr($glow_col); ?>) !important;
    }
    <?php endif; ?>
    <?php endif; ?>

    #cb-logo-sep {
        width: 1px;
        height: 20px;
        background: rgba(255,255,255,0.15);
        flex-shrink: 0;
    }

    /* ─── Categorías ────────────────────────────────────────────────────── */
    #cb-categories {
        display: flex;
        gap: 6px;
        overflow-x: auto;
        scrollbar-width: none;
        -webkit-overflow-scrolling: touch;
        flex: 1;
        align-items: center;
        padding: 4px 0;
    }
    #cb-categories::-webkit-scrollbar { display: none; }

    .cb-cat-pill {
        white-space: nowrap;
        padding: 5px 14px;
        border-radius: <?php echo ($hdr_pills_shape === 'sharp') ? '0px' : (($hdr_pills_shape === 'rectangular') ? '4px' : '20px'); ?>;
        border: 1px solid rgba(255,255,255,0.14);
        color: rgba(255,255,255,0.65);
        font-size: 12px;
        font-family: var(--cb-font);
        font-weight: 500;
        background: transparent;
        cursor: pointer;
        transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease, opacity 0.15s ease;
        letter-spacing: 0.02em;
        display: inline-flex; flex-shrink: 0;
        align-items: center;
        gap: 6px;
        max-width: 380px;
        overflow: hidden;
    }

    .cb-pill-shape-rectangular .cb-cat-pill {
        border-radius: 4px !important;
    }
    .cb-pill-shape-sharp .cb-cat-pill {
        border-radius: 0px !important;
    }

    .cb-cat-pill:hover {
        background: rgba(255,255,255,0.06);
        color: var(--cb-text);
    }

    .cb-cat-pill.active {
        background: var(--cb-accent);
        color: #000;
        border-color: var(--cb-accent);
        font-weight: 600;
    }

    .cb-cat-pill.has-product-crumb {
        background: rgba(255, 255, 255, 0.08);
        border-color: var(--cb-accent, #c9a84c);
        color: #fff;
        padding-right: 14px;
        <?php if ($hdr_pills_glow_in): ?>
        box-shadow: inset 0 0 12px rgba(201, 168, 76, 0.25);
        <?php else: ?>
        box-shadow: none !important;
        <?php endif; ?>
    }
    .cb-pill-no-glow-inner .cb-cat-pill.has-product-crumb {
        box-shadow: none !important;
    }

    /* ─── Responsive Scaling for Mobile Header Category Pills & Catalog Prices ─── */
    @media (max-width: 900px) {
        #cb-header {
            padding: 0 10px !important;
            gap: 6px !important;
        }
        #cb-categories {
            gap: 4px !important;
            padding: 2px 42px 2px 0 !important;
        }
        .cb-cat-pill {
            font-size: 11px !important;
            padding: 4px 10px !important;
            letter-spacing: 0.01em !important;
            <?php if ($hdr_pills_shape === 'sharp'): ?>
            border-radius: 0px !important;
            <?php elseif ($hdr_pills_shape === 'rectangular'): ?>
            border-radius: 4px !important;
            <?php else: ?>
            border-radius: 16px !important;
            <?php endif; ?>
            gap: 4px !important;
            flex-shrink: 0 !important;
        }
        .cb-price-amount {
            font-size: clamp(14px, 4vw, 18px) !important;
        }
        .cb-price-label {
            font-size: 0.75em !important;
            margin-left: 3px !important;
        }
        .cb-inst-text {
            font-size: 10.5px !important;
        }
        .cb-inst-total {
            font-size: 10px !important;
            margin-left: 2px !important;
        }
        .cb-edge-arrow {
            top: calc(50% - 48px) !important;
            transform: translateY(-50%) !important;
        }
        .cb-edge-arrow.hidden {
            transform: translateY(-50%) scale(0.85) !important;
        }
    }

    @media (max-width: 480px) {
        #cb-header {
            padding: 0 6px !important;
            gap: 4px !important;
        }
        #cb-categories {
            gap: 3px !important;
            padding: 2px 38px 2px 0 !important;
        }
        .cb-cat-pill {
            font-size: 10px !important;
            padding: 3px 8px !important;
            <?php if ($hdr_pills_shape === 'sharp'): ?>
            border-radius: 0px !important;
            <?php elseif ($hdr_pills_shape === 'rectangular'): ?>
            border-radius: 4px !important;
            <?php else: ?>
            border-radius: 14px !important;
            <?php endif; ?>
        }
        .cb-price-amount {
            font-size: clamp(12.5px, 3.8vw, 15.5px) !important;
        }
        .cb-price-label {
            font-size: 0.72em !important;
            margin-left: 2px !important;
        }
        .cb-inst-text {
            font-size: 9.5px !important;
        }
        .cb-inst-total {
            font-size: 9px !important;
            margin-left: 1px !important;
        }
    }

    /* ─── Estilos de Botones / Píldoras en Mobile (<= 640px) ─── */
    @media (max-width: 640px) {
        /* Texto que se ilumina / Minimalista en Mobile */
        .cb-btn-style-mb-text_glow .cb-cat-pill,
        .cb-btn-style-mb-minimal .cb-cat-pill,
        .cb-btn-style-minimal.cb-btn-style-mb-inherit .cb-cat-pill {
            background: transparent !important;
            border: none !important;
            box-shadow: none !important;
            padding: 4px 8px !important;
            color: rgba(255, 255, 255, 0.65) !important;
            letter-spacing: 0.04em !important;
            border-radius: 4px !important;
        }
        .cb-btn-style-mb-text_glow .cb-cat-pill:hover,
        .cb-btn-style-mb-minimal .cb-cat-pill:hover,
        .cb-btn-style-minimal.cb-btn-style-mb-inherit .cb-cat-pill:hover {
            color: #ffffff !important;
            background: transparent !important;
        }
        .cb-btn-style-mb-text_glow .cb-cat-pill.active,
        .cb-btn-style-mb-minimal .cb-cat-pill.active,
        .cb-btn-style-minimal.cb-btn-style-mb-inherit .cb-cat-pill.active {
            background: transparent !important;
            border: none !important;
            color: var(--cb-accent, #ffffff) !important;
            font-weight: 700 !important;
            text-shadow: 0 0 8px var(--cb-accent, rgba(201, 168, 76, 0.85)), 0 0 16px var(--cb-accent, rgba(201, 168, 76, 0.4)) !important;
            box-shadow: none !important;
        }
        .cb-btn-style-mb-text_glow .cb-cat-pill.has-product-crumb,
        .cb-btn-style-mb-minimal .cb-cat-pill.has-product-crumb,
        .cb-btn-style-minimal.cb-btn-style-mb-inherit .cb-cat-pill.has-product-crumb {
            background: transparent !important;
            border: none !important;
            box-shadow: none !important;
        }

        /* Rectangular Moderno en Mobile */
        .cb-btn-style-mb-modern_uppercase .cb-cat-pill,
        .cb-btn-style-modern_uppercase.cb-btn-style-mb-inherit .cb-cat-pill {
            font-family: var(--cb-header-font) !important;
            text-transform: var(--cb-header-tt, uppercase) !important;
            letter-spacing: var(--cb-header-ls, 0.08em) !important;
            font-weight: var(--cb-header-fw, 600) !important;
            border-radius: 4px !important;
            border: none !important;
            background: transparent !important;
        }
        .cb-btn-style-mb-modern_uppercase .cb-cat-pill.active,
        .cb-btn-style-modern_uppercase.cb-btn-style-mb-inherit .cb-cat-pill.active {
            border: none !important;
            background: transparent !important;
            color: var(--cb-accent, #ffffff) !important;
            text-shadow: 0 0 8px var(--cb-accent, rgba(201, 168, 76, 0.7)) !important;
        }

        /* Borde Acento Rectangular en Mobile */
        .cb-btn-style-mb-outline_accent .cb-cat-pill,
        .cb-btn-style-outline_accent.cb-btn-style-mb-inherit .cb-cat-pill {
            border-radius: 4px !important;
            border: 1px solid rgba(255, 255, 255, 0.2) !important;
            background: transparent !important;
        }
        .cb-btn-style-mb-outline_accent .cb-cat-pill.active,
        .cb-btn-style-outline_accent.cb-btn-style-mb-inherit .cb-cat-pill.active {
            border-color: var(--cb-accent, #c9a84c) !important;
            color: var(--cb-accent, #c9a84c) !important;
            background: rgba(201, 168, 76, 0.08) !important;
        }
    }

    @media (min-width: 641px) {
        /* modern_uppercase */
        .cb-btn-style-modern_uppercase .cb-cat-pill {
            font-family: var(--cb-header-font) !important;
            text-transform: var(--cb-header-tt, uppercase) !important;
            letter-spacing: var(--cb-header-ls, 0.12em) !important;
            font-weight: var(--cb-header-fw, 600) !important;
            font-size: calc((var(--cb-header-pills-size-dt) - 1px) * var(--cb-header-scale, 1));
            padding: 6px 14px;
            border-radius: 4px;
            border: none;
            background: transparent;
            transition: color 0.25s ease, background 0.25s ease, border-color 0.25s ease;
        }
        .cb-btn-style-modern_uppercase .cb-cat-pill:hover {
            color: <?php echo !empty($hdr_btn_hover_c) ? esc_attr($hdr_btn_hover_c) : 'var(--cb-accent)'; ?> !important;
            background: <?php echo !empty($hdr_btn_hover_bg) ? esc_attr($hdr_btn_hover_bg) : 'transparent'; ?> !important;
        }
        .cb-btn-style-modern_uppercase .cb-cat-pill.active {
            border: none !important;
            background: <?php echo !empty($hdr_btn_active_bg) ? esc_attr($hdr_btn_active_bg) : 'transparent'; ?> !important;
            color: <?php echo !empty($hdr_btn_active_c) ? esc_attr($hdr_btn_active_c) : 'var(--cb-accent)'; ?> !important;
            <?php if ($hdr_btn_underline): ?>
            border-bottom: 2px solid <?php echo !empty($hdr_btn_active_c) ? esc_attr($hdr_btn_active_c) : 'var(--cb-accent)'; ?> !important;
            border-radius: 0 !important;
            padding-bottom: 4px !important;
            <?php endif; ?>
        }
        
        /* pill_solid */
        .cb-btn-style-pill_solid .cb-cat-pill {
            border-radius: 30px;
            background: rgba(255,255,255,0.08);
            border: none;
            padding: 6px 16px;
            transition: color 0.25s ease, background 0.25s ease;
        }
        .cb-btn-style-pill_solid .cb-cat-pill:hover {
            background: <?php echo !empty($hdr_btn_hover_bg) ? esc_attr($hdr_btn_hover_bg) : 'rgba(255,255,255,0.15)'; ?> !important;
            color: <?php echo !empty($hdr_btn_hover_c) ? esc_attr($hdr_btn_hover_c) : 'inherit'; ?> !important;
        }
        .cb-btn-style-pill_solid .cb-cat-pill.active {
            background: <?php echo !empty($hdr_btn_active_bg) ? esc_attr($hdr_btn_active_bg) : 'var(--cb-accent)'; ?> !important;
            color: <?php echo !empty($hdr_btn_active_c) ? esc_attr($hdr_btn_active_c) : '#000000'; ?> !important;
            <?php if ($hdr_btn_underline): ?>
            border-bottom: 2px solid <?php echo !empty($hdr_btn_active_c) ? esc_attr($hdr_btn_active_c) : 'var(--cb-accent)'; ?> !important;
            <?php endif; ?>
        }

        /* outline_accent */
        .cb-btn-style-outline_accent .cb-cat-pill {
            border-radius: 6px;
            border: 1px solid rgba(255,255,255,0.2);
            padding: 5px 14px;
            background: transparent;
            transition: color 0.25s ease, background 0.25s ease, border-color 0.25s ease;
        }
        .cb-btn-style-outline_accent .cb-cat-pill:hover {
            border-color: <?php echo !empty($hdr_btn_hover_c) ? esc_attr($hdr_btn_hover_c) : 'rgba(255,255,255,0.5)'; ?> !important;
            background: <?php echo !empty($hdr_btn_hover_bg) ? esc_attr($hdr_btn_hover_bg) : 'transparent'; ?> !important;
            color: <?php echo !empty($hdr_btn_hover_c) ? esc_attr($hdr_btn_hover_c) : 'inherit'; ?> !important;
        }
        .cb-btn-style-outline_accent .cb-cat-pill.active {
            border-color: <?php echo !empty($hdr_btn_active_c) ? esc_attr($hdr_btn_active_c) : 'var(--cb-accent)'; ?> !important;
            color: <?php echo !empty($hdr_btn_active_c) ? esc_attr($hdr_btn_active_c) : 'var(--cb-accent)'; ?> !important;
            background: <?php echo !empty($hdr_btn_active_bg) ? esc_attr($hdr_btn_active_bg) : 'rgba(201,168,76, 0.08)'; ?> !important;
            <?php if ($hdr_btn_underline): ?>
            border-bottom: 2px solid <?php echo !empty($hdr_btn_active_c) ? esc_attr($hdr_btn_active_c) : 'var(--cb-accent)'; ?> !important;
            <?php endif; ?>
        }

        /* glass_morphism */
        .cb-btn-style-glass_morphism .cb-cat-pill {
            border-radius: 12px;
            background: rgba(255,255,255,0.05);
            border: 1px solid rgba(255,255,255,0.1);
            backdrop-filter: blur(8px);
            -webkit-backdrop-filter: blur(8px);
            padding: 6px 16px;
            box-shadow: 0 4px 12px rgba(0,0,0,0.1);
            transition: color 0.25s ease, background 0.25s ease, border-color 0.25s ease;
        }
        .cb-btn-style-glass_morphism .cb-cat-pill:hover {
            background: <?php echo !empty($hdr_btn_hover_bg) ? esc_attr($hdr_btn_hover_bg) : 'rgba(255,255,255,0.1)'; ?> !important;
            border-color: <?php echo !empty($hdr_btn_hover_c) ? esc_attr($hdr_btn_hover_c) : 'rgba(255,255,255,0.2)'; ?> !important;
            color: <?php echo !empty($hdr_btn_hover_c) ? esc_attr($hdr_btn_hover_c) : 'inherit'; ?> !important;
        }
        .cb-btn-style-glass_morphism .cb-cat-pill.active {
            background: <?php echo !empty($hdr_btn_active_bg) ? esc_attr($hdr_btn_active_bg) : 'rgba(255,255,255,0.15)'; ?> !important;
            border-color: <?php echo !empty($hdr_btn_active_c) ? esc_attr($hdr_btn_active_c) : 'rgba(255,255,255,0.35)'; ?> !important;
            color: <?php echo !empty($hdr_btn_active_c) ? esc_attr($hdr_btn_active_c) : '#fff'; ?> !important;
            box-shadow: 0 4px 16px rgba(255,255,255,0.05);
            <?php if ($hdr_btn_underline): ?>
            border-bottom: 2px solid <?php echo !empty($hdr_btn_active_c) ? esc_attr($hdr_btn_active_c) : 'var(--cb-accent)'; ?> !important;
            <?php endif; ?>
        }

        /* minimal */
        .cb-btn-style-minimal .cb-cat-pill:hover {
            color: <?php echo !empty($hdr_btn_hover_c) ? esc_attr($hdr_btn_hover_c) : 'var(--cb-accent)'; ?> !important;
            background: <?php echo !empty($hdr_btn_hover_bg) ? esc_attr($hdr_btn_hover_bg) : 'transparent'; ?> !important;
        }
        .cb-btn-style-minimal .cb-cat-pill.active {
            color: <?php echo !empty($hdr_btn_active_c) ? esc_attr($hdr_btn_active_c) : 'var(--cb-accent)'; ?> !important;
            background: <?php echo !empty($hdr_btn_active_bg) ? esc_attr($hdr_btn_active_bg) : 'transparent'; ?> !important;
            <?php if ($hdr_btn_underline): ?>
            border-bottom: 2px solid <?php echo !empty($hdr_btn_active_c) ? esc_attr($hdr_btn_active_c) : 'var(--cb-accent)'; ?> !important;
            <?php endif; ?>
        }
    }

    /* ─── Efectos Dinámicos de Hover & Activo (Plugin Prontera) ─── */
    @keyframes cb-btn-pulse-glow {
        0%, 100% {
            box-shadow: 0 0 6px <?php echo !empty($hdr_btn_hover_c) ? esc_attr($hdr_btn_hover_c) : 'var(--cb-accent, #00d4aa)'; ?>;
            transform: scale(1);
        }
        50% {
            box-shadow: 0 0 20px <?php echo !empty($hdr_btn_hover_c) ? esc_attr($hdr_btn_hover_c) : 'var(--cb-accent, #00d4aa)'; ?>;
            transform: scale(1.04);
        }
    }
    @keyframes cb-btn-shimmer-kf {
        0% { background-position: 200% 0; }
        100% { background-position: -200% 0; }
    }
    @keyframes cb-btn-jelly-kf {
        0% { transform: scale(1, 1); }
        30% { transform: scale(1.22, 0.78); }
        40% { transform: scale(0.78, 1.22); }
        50% { transform: scale(1.12, 0.88); }
        65% { transform: scale(0.96, 1.04); }
        75% { transform: scale(1.04, 0.96); }
        100% { transform: scale(1, 1); }
    }
    @keyframes cb-btn-gradient-kf {
        0% { background-position: 0% 50%; }
        50% { background-position: 100% 50%; }
        100% { background-position: 0% 50%; }
    }
    @keyframes cb-btn-shake-kf {
        0% { transform: translate(1px, 1px) rotate(0deg); }
        25% { transform: translate(-2px, 0px) rotate(-1deg); }
        50% { transform: translate(2px, -1px) rotate(1deg); }
        75% { transform: translate(-1px, 1px) rotate(0deg); }
        100% { transform: translate(1px, -1px) rotate(-1deg); }
    }
    @keyframes cb-btn-ripple-kf {
        0% { box-shadow: 0 0 0 0 <?php echo !empty($hdr_btn_hover_c) ? esc_attr($hdr_btn_hover_c) : 'rgba(0,212,170,0.7)'; ?>; }
        70% { box-shadow: 0 0 0 10px rgba(0, 0, 0, 0); }
        100% { box-shadow: 0 0 0 0 rgba(0, 0, 0, 0); }
    }

    .cb-cat-pill, #cb-header .cb-cat-pill {
        transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease, opacity 0.15s ease !important;
    }

    <?php if (!empty($hdr_btn_hover_eff)): ?>
    .cb-cat-pill:hover, #cb-header .cb-cat-pill:hover {
        <?php if (in_array('glow', $hdr_btn_hover_eff, true)): ?>
        box-shadow: 0 0 var(--cb-hover-glow, <?php echo esc_attr($hover_glow_size); ?>px) <?php echo !empty($hdr_btn_hover_c) ? esc_attr($hdr_btn_hover_c) : 'var(--cb-accent, rgba(0,212,170,0.6))'; ?> !important;
        text-shadow: 0 0 calc(var(--cb-hover-glow, <?php echo esc_attr($hover_glow_size); ?>px) / 2) <?php echo !empty($hdr_btn_hover_c) ? esc_attr($hdr_btn_hover_c) : 'var(--cb-accent, rgba(0,212,170,0.6))'; ?> !important;
        <?php endif; ?>
        <?php if (in_array('zoom', $hdr_btn_hover_eff, true)): ?>
        transform: scale(var(--cb-hover-zoom, <?php echo esc_attr($hover_zoom_scale); ?>)) !important;
        z-index: 5 !important;
        <?php endif; ?>
        <?php if (in_array('lift', $hdr_btn_hover_eff, true)): ?>
        transform: translateY(calc(var(--cb-hover-lift, <?php echo esc_attr($hover_lift_offset); ?>px) * -1)) !important;
        box-shadow: 0 8px 20px rgba(0,0,0,0.35) !important;
        <?php endif; ?>
        <?php if (in_array('underline', $hdr_btn_hover_eff, true)): ?>
        border-bottom: var(--cb-hover-underline, <?php echo esc_attr($hover_underline_thick); ?>px) solid <?php echo !empty($hdr_btn_hover_c) ? esc_attr($hdr_btn_hover_c) : 'var(--cb-accent, #00d4aa)'; ?> !important;
        <?php endif; ?>
        <?php if (in_array('spacing', $hdr_btn_hover_eff, true)): ?>
        letter-spacing: var(--cb-hover-spacing, <?php echo esc_attr($hover_spacing_val); ?>em) !important;
        <?php endif; ?>
        <?php if (in_array('brightness', $hdr_btn_hover_eff, true)): ?>
        filter: brightness(var(--cb-hover-brightness, <?php echo esc_attr($hover_brightness_val); ?>)) contrast(1.1) !important;
        <?php endif; ?>
        <?php if (in_array('pulse', $hdr_btn_hover_eff, true)): ?>
        animation: cb-btn-pulse-glow 1.5s infinite ease-in-out !important;
        <?php endif; ?>
        <?php if (in_array('shimmer', $hdr_btn_hover_eff, true)): ?>
        background: linear-gradient(110deg, rgba(20,20,36,0.9) 0%, rgba(20,20,36,0.9) 35%, rgba(255,255,255,0.4) 50%, rgba(20,20,36,0.9) 65%, rgba(20,20,36,0.9) 100%) !important;
        background-size: 200% 100% !important;
        animation: cb-btn-shimmer-kf 1.2s infinite linear !important;
        border-color: <?php echo !empty($hdr_btn_hover_c) ? esc_attr($hdr_btn_hover_c) : 'var(--cb-accent, #00d4aa)'; ?> !important;
        <?php endif; ?>
        <?php if (in_array('magnetic_tilt', $hdr_btn_hover_eff, true)): ?>
        transform: perspective(300px) rotateX(var(--cb-hover-tilt, <?php echo esc_attr($hover_tilt_angle); ?>deg)) rotateY(calc(var(--cb-hover-tilt, <?php echo esc_attr($hover_tilt_angle); ?>deg) * -0.8)) scale(var(--cb-hover-zoom, <?php echo esc_attr($hover_zoom_scale); ?>)) !important;
        box-shadow: 6px 6px 18px rgba(0,0,0,0.4), 0 0 var(--cb-hover-glow, <?php echo esc_attr($hover_glow_size); ?>px) <?php echo !empty($hdr_btn_hover_c) ? esc_attr($hdr_btn_hover_c) : 'rgba(0,212,170,0.4)'; ?> !important;
        border-color: <?php echo !empty($hdr_btn_hover_c) ? esc_attr($hdr_btn_hover_c) : 'var(--cb-accent, #00d4aa)'; ?> !important;
        <?php endif; ?>
        <?php if (in_array('border_trace', $hdr_btn_hover_eff, true)): ?>
        box-shadow: 0 0 0 2px <?php echo !empty($hdr_btn_hover_c) ? esc_attr($hdr_btn_hover_c) : 'rgba(0,212,170,0.6)'; ?>, 0 0 var(--cb-hover-glow, <?php echo esc_attr($hover_glow_size); ?>px) <?php echo !empty($hdr_btn_hover_c) ? esc_attr($hdr_btn_hover_c) : 'var(--cb-accent, #00d4aa)'; ?> !important;
        border-color: <?php echo !empty($hdr_btn_hover_c) ? esc_attr($hdr_btn_hover_c) : 'var(--cb-accent, #00d4aa)'; ?> !important;
        <?php endif; ?>
        <?php if (in_array('jelly', $hdr_btn_hover_eff, true)): ?>
        animation: cb-btn-jelly-kf 0.6s ease-in-out !important;
        border-color: <?php echo !empty($hdr_btn_hover_c) ? esc_attr($hdr_btn_hover_c) : 'var(--cb-accent, #00d4aa)'; ?> !important;
        <?php endif; ?>
        <?php if (in_array('glass_frost', $hdr_btn_hover_eff, true)): ?>
        background: rgba(255, 255, 255, 0.2) !important;
        backdrop-filter: blur(10px) !important;
        -webkit-backdrop-filter: blur(10px) !important;
        border-color: rgba(255, 255, 255, 0.5) !important;
        box-shadow: 0 8px 24px rgba(0,0,0,0.35) !important;
        <?php endif; ?>
        <?php if (in_array('gradient_flow', $hdr_btn_hover_eff, true)): ?>
        background: linear-gradient(135deg, #00d4aa, #3b82f6, #ec4899, #00d4aa) !important;
        background-size: 300% 300% !important;
        animation: cb-btn-gradient-kf 2s ease infinite !important;
        color: #000000 !important;
        font-weight: 600 !important;
        border-color: transparent !important;
        box-shadow: 0 0 var(--cb-hover-glow, <?php echo esc_attr($hover_glow_size); ?>px) <?php echo !empty($hdr_btn_hover_c) ? esc_attr($hdr_btn_hover_c) : 'rgba(0,212,170,0.6)'; ?> !important;
        <?php endif; ?>
        <?php if (in_array('shake', $hdr_btn_hover_eff, true)): ?>
        animation: cb-btn-shake-kf 0.35s ease-in-out infinite alternate !important;
        box-shadow: 0 0 12px rgba(255, 94, 98, 0.5) !important;
        <?php endif; ?>
        <?php if (in_array('ripple_wave', $hdr_btn_hover_eff, true)): ?>
        animation: cb-btn-ripple-kf 1.2s infinite !important;
        border-color: <?php echo !empty($hdr_btn_hover_c) ? esc_attr($hdr_btn_hover_c) : 'var(--cb-accent, #00d4aa)'; ?> !important;
        <?php endif; ?>
    }
    <?php endif; ?>

    <?php if (!empty($hdr_btn_active_eff)): ?>
    .cb-cat-pill.active, #cb-header .cb-cat-pill.active {
        <?php if (in_array('glow', $hdr_btn_active_eff, true)): ?>
        box-shadow: 0 0 var(--cb-active-glow, <?php echo esc_attr($active_glow_size); ?>px) <?php echo !empty($hdr_btn_active_c) ? esc_attr($hdr_btn_active_c) : 'var(--cb-accent, rgba(0,212,170,0.7))'; ?> !important;
        text-shadow: 0 0 calc(var(--cb-active-glow, <?php echo esc_attr($active_glow_size); ?>px) / 2) <?php echo !empty($hdr_btn_active_c) ? esc_attr($hdr_btn_active_c) : 'var(--cb-accent, rgba(0,212,170,0.7))'; ?> !important;
        <?php endif; ?>
        <?php if (in_array('zoom', $hdr_btn_active_eff, true)): ?>
        transform: scale(var(--cb-active-zoom, <?php echo esc_attr($active_zoom_scale); ?>)) !important;
        font-weight: 700 !important;
        <?php endif; ?>
        <?php if (in_array('underline', $hdr_btn_active_eff, true)): ?>
        border-bottom: var(--cb-active-underline, <?php echo esc_attr($active_underline_thick); ?>px) solid <?php echo !empty($hdr_btn_active_c) ? esc_attr($hdr_btn_active_c) : 'var(--cb-accent, #00d4aa)'; ?> !important;
        <?php endif; ?>
        <?php if (in_array('highlight', $hdr_btn_active_eff, true)): ?>
        background: <?php echo !empty($hdr_btn_active_bg) ? esc_attr($hdr_btn_active_bg) : 'var(--cb-accent, #00d4aa)'; ?> !important;
        color: <?php echo !empty($hdr_btn_active_c) ? esc_attr($hdr_btn_active_c) : '#000000'; ?> !important;
        box-shadow: 0 4px 14px rgba(0,0,0,0.25) !important;
        <?php endif; ?>
        <?php if (in_array('border_glow', $hdr_btn_active_eff, true)): ?>
        border: 1px solid <?php echo !empty($hdr_btn_active_c) ? esc_attr($hdr_btn_active_c) : 'var(--cb-accent, #00d4aa)'; ?> !important;
        box-shadow: inset 0 0 calc(var(--cb-active-border-glow, <?php echo esc_attr($active_border_glow_size); ?>px) * 0.8) <?php echo !empty($hdr_btn_active_c) ? esc_attr($hdr_btn_active_c) : 'var(--cb-accent, #00d4aa)'; ?>, 0 0 var(--cb-active-border-glow, <?php echo esc_attr($active_border_glow_size); ?>px) <?php echo !empty($hdr_btn_active_c) ? esc_attr($hdr_btn_active_c) : 'var(--cb-accent, #00d4aa)'; ?> !important;
        <?php endif; ?>
        <?php if (in_array('indicator_dot', $hdr_btn_active_eff, true)): ?>
        position: relative !important;
        <?php endif; ?>
    }

    <?php if (in_array('indicator_dot', $hdr_btn_active_eff, true)): ?>
    .cb-cat-pill.active::after, #cb-header .cb-cat-pill.active::after {
        content: '' !important;
        position: absolute !important;
        bottom: -4px !important;
        left: 50% !important;
        transform: translateX(-50%) !important;
        width: 5px !important;
        height: 5px !important;
        border-radius: 50% !important;
        background: <?php echo !empty($hdr_btn_active_c) ? esc_attr($hdr_btn_active_c) : 'var(--cb-accent, #00d4aa)'; ?> !important;
        box-shadow: 0 0 8px <?php echo !empty($hdr_btn_active_c) ? esc_attr($hdr_btn_active_c) : 'var(--cb-accent, #00d4aa)'; ?> !important;
    }
    <?php endif; ?>
    <?php endif; ?>

    .cb-pill-crumb {
        display: inline-flex; flex-shrink: 0;
        align-items: center;
        gap: 5px;
        font-size: 11px;
        font-weight: 700;
        color: var(--cb-accent, #c9a84c);
        white-space: nowrap;
        max-width: 250px;
        opacity: 1;
        transform: translateX(0);
        transition: max-width 0.45s cubic-bezier(0.16, 1, 0.3, 1),
                    opacity 0.35s cubic-bezier(0.16, 1, 0.3, 1),
                    transform 0.4s cubic-bezier(0.16, 1, 0.3, 1);
    }

    .cb-pill-crumb-sep {
        opacity: 0.6;
        font-size: 13px;
    }

    .cb-pill-crumb-dot {
        display: none;
        width: 6px;
        height: 6px;
        border-radius: 50%;
        background: var(--cb-accent, #c9a84c);
        box-shadow: none !important;
    }

    .cb-pill-crumb.folded {
        max-width: 10px;
        opacity: 0.85;
        overflow: hidden;
        margin-left: 2px;
    }

    .cb-pill-crumb.folded .cb-pill-crumb-text,
    .cb-pill-crumb.folded .cb-pill-crumb-sep {
        display: none;
    }

    .cb-pill-crumb.folded .cb-pill-crumb-dot {
        display: inline-block;
    }

    /* Re-desplegar nombre del producto al hacer hover en la pill */
    .cb-cat-pill.has-product-crumb:hover .cb-pill-crumb.folded {
        max-width: 250px;
        opacity: 1;
    }

    .cb-cat-pill.has-product-crumb:hover .cb-pill-crumb.folded .cb-pill-crumb-text,
    .cb-cat-pill.has-product-crumb:hover .cb-pill-crumb.folded .cb-pill-crumb-sep {
        display: inline-block;
    }

    .cb-cat-pill.has-product-crumb:hover .cb-pill-crumb.folded .cb-pill-crumb-dot {
        display: none;
    }

    /* ─── Checkout SPA View Drawer ───────────────────────────────────── */
    body.cb-checkout-open #cb-header {
        position: fixed !important;
        top: 0 !important;
        left: 0 !important;
        right: 0 !important;
        z-index: 100000 !important;
        background: var(--cb-header-bg-scrolled, #0d0d0d) !important;
        border-bottom: 1px solid var(--cb-header-border-color, rgba(255, 255, 255, 0.1)) !important;
        backdrop-filter: blur(var(--cb-header-blur-scrolled, 16px)) !important;
        -webkit-backdrop-filter: blur(var(--cb-header-blur-scrolled, 16px)) !important;
    }
    .cb-checkout-view-drawer {
        position: fixed;
        top: var(--cb-header-h, 52px) !important;
        left: 0; right: 0; bottom: 0;
        height: calc(100vh - var(--cb-header-h, 52px)) !important;
        height: calc(100dvh - var(--cb-header-h, 52px)) !important;
        max-height: none !important;
        z-index: 99990;
        background: #0a0a0a !important;
        overflow: hidden;
        display: flex !important;
        flex-direction: column !important;
        transform: translateY(100%);
        transition: transform 0.45s cubic-bezier(0.16, 1, 0.3, 1), opacity 0.4s ease;
        opacity: 0;
        pointer-events: none;
        -webkit-overflow-scrolling: touch;
        box-sizing: border-box;
    }
    @media (max-width: 900px) {
        .cb-checkout-view-drawer {
            top: 52px !important;
            height: calc(100vh - 52px) !important;
            height: calc(100dvh - 52px) !important;
        }
    }
    .cb-checkout-view-drawer.open,
    body.cb-checkout-open .cb-checkout-view-drawer {
        transform: translateY(0) !important;
        opacity: 1 !important;
        pointer-events: auto !important;
    }
    /* En Desktop las categorías siguen completamente activas y visibles para navegar */
    body.cb-checkout-open #cb-categories,
    body.cb-checkout-open #cb-categories-left,
    body.cb-checkout-open #cb-categories-right {
        opacity: 1 !important;
        pointer-events: auto !important;
    }
    #cb-checkout-content {
        width: 100%;
        flex: 1 1 auto !important;
        min-height: 0 !important;
        overflow-y: auto !important;
        -webkit-overflow-scrolling: touch !important;
        display: flex !important;
        flex-direction: column !important;
    }
    #cb-checkout-content .kc-mobile-summary,
    .kc-mobile-summary,
    #cb-checkout-content .kc-stepper,
    .kc-stepper {
        display: none !important;
    }

    /* ─── Blindaje Total: Ocultar todo elemento flotante del catálogo en Checkout ─── */
    body.cb-checkout-open .cb-edge-arrow,
    body.cb-checkout-open #cb-edge-prev,
    body.cb-checkout-open #cb-edge-next,
    body.cb-checkout-open #cb-cat-hud,
    body.cb-checkout-open .cb-scroll-indicator,
    body.cb-checkout-open #cb-scroll-indicator,
    body.cb-checkout-open #cb-progress,
    body.cb-checkout-open .cb-contact-float-btn,
    body.woocommerce-checkout .cb-contact-float-btn,
    body.cb-checkout-open [class*="whatsapp"],
    body.woocommerce-checkout [class*="whatsapp"],
    body.cb-checkout-open .joinchat,
    body.woocommerce-checkout .joinchat,
    body.cb-checkout-open #cb-home-dots,
    body.cb-checkout-open .cb-quick-contact-pills,
    body.cb-checkout-open .cb-side-cart-toggle {
        display: none !important;
        opacity: 0 !important;
        visibility: hidden !important;
        pointer-events: none !important;
    }

    /* ─── Blindaje Total: Barra Inferior Móvil de Checkout (Docked natural flex) ─── */
    #kcMobileBottomBar,
    .kc-mobile-bottom-bar {
        display: none !important;
    }
    @media (max-width: 900px) {
        #cb-checkout-content {
            width: 100% !important;
            height: auto !important;
            flex: 1 1 auto !important;
            min-height: 0 !important;
            overflow-y: auto !important;
            -webkit-overflow-scrolling: touch !important;
            display: flex !important;
            flex-direction: column !important;
        }

        #cb-checkout-view.open #kcMobileBottomBar,
        #cb-checkout-view.open .kc-mobile-bottom-bar,
        body.cb-checkout-open #kcMobileBottomBar,
        body.cb-checkout-open .kc-mobile-bottom-bar,
        body.woocommerce-checkout #kcMobileBottomBar,
        body.woocommerce-checkout .kc-mobile-bottom-bar {
            display: flex !important;
            flex-direction: column !important;
            flex: 0 0 auto !important;
            position: relative !important;
            bottom: auto !important;
            left: auto !important;
            right: auto !important;
            width: 100% !important;
            max-width: 100% !important;
            z-index: 100 !important;
            box-shadow: 0 -6px 24px rgba(0, 0, 0, 0.85) !important;
        }

        #cb-checkout-view:not(.open) #kcMobileBottomBar,
        #cb-checkout-view:not(.open) .kc-mobile-bottom-bar,
        body:not(.cb-checkout-open):not(.woocommerce-checkout) > #kcMobileBottomBar,
        body:not(.cb-checkout-open):not(.woocommerce-checkout) > .kc-mobile-bottom-bar,
        body:not(.cb-checkout-open):not(.woocommerce-checkout) #kcMobileBottomBar,
        body:not(.cb-checkout-open):not(.woocommerce-checkout) .kc-mobile-bottom-bar {
            display: none !important;
            visibility: hidden !important;
            opacity: 0 !important;
            pointer-events: none !important;
        }
    }

    /* ─── Carrito WooCommerce ────────────────────────────────────────────── */
    #cb-cart {
        flex-shrink: 0;
        padding: 6px 10px;
        border-radius: 8px;
        color: rgba(255,255,255,0.75);
        font-size: 12px;
        opacity: 0.45;
        transition: opacity 0.25s ease, color 0.25s ease, background 0.25s ease, box-shadow 0.25s ease;
        display: flex;
        align-items: center;
        gap: 6px;
        position: relative;
        text-decoration: none;
    }
    #cb-cart:hover {
        opacity: 0.85;
        color: #ffffff;
        background: rgba(255,255,255,0.06);
    }
    #cb-cart.active,
    #cb-cart.is-active,
    .cb-cat-pill.has-product-crumb#cb-cart {
        opacity: 1 !important;
        color: #ffffff !important;
        background: rgba(255,255,255,0.12) !important;
        box-shadow: 0 0 12px rgba(255,255,255,0.15) !important;
    }
    .cb-cart-badge {
        background: var(--cb-accent);
        color: #000;
        font-size: 10px;
        font-weight: 600;
        min-width: 16px;
        height: 16px;
        border-radius: 10px;
        display: inline-flex; flex-shrink: 0;
        align-items: center;
        justify-content: center;
        padding: 0 4px;
        box-shadow: 0 0 8px rgba(201, 168, 76, 0.4);
    }

    /* ─── Carrito Desplegable (Side Cart Drawer) ─────────────────────────── */
    .cb-cart-overlay {
        position: fixed;
        inset: 0;
        background: rgba(0, 0, 0, 0.55);
        backdrop-filter: blur(10px);
        -webkit-backdrop-filter: blur(10px);
        z-index: 100000;
        opacity: 0;
        pointer-events: none;
        transition: opacity 0.35s cubic-bezier(0.16, 1, 0.3, 1);
    }
    .cb-cart-overlay.open {
        opacity: 1;
        pointer-events: auto;
    }

    .cb-side-cart {
        position: fixed;
        top: 0;
        right: -100%;
        bottom: 0;
        width: 400px;
        max-width: 100vw;
        background: rgba(10, 10, 10, 0.65);
        backdrop-filter: blur(30px);
        -webkit-backdrop-filter: blur(30px);
        border-left: 1px solid rgba(255, 255, 255, 0.14);
        box-shadow: -10px 0 40px rgba(0, 0, 0, 0.8);
        z-index: 100001;
        display: flex;
        flex-direction: column;
        transition: right 0.4s cubic-bezier(0.16, 1, 0.3, 1);
        color: #e0e0e0;
        font-family: inherit;
    }
    .cb-side-cart.open {
        right: 0;
    }
    @media (max-width: 600px) {
        .cb-side-cart {
            width: 100vw;
            border-left: none;
        }
    }

    /* Supresión del botón flotante antiguo de WhatsApp en el entorno SPA */
    .koux-whatsapp-btn {
        display: none !important;
    }

    <?php if ($cart_disabled): ?>
    #cb-cart,
    #cb-side-cart,
    #cb-cart-overlay,
    .cb-cart-badge,
    .cb-pv-add-cart-btn {
        display: none !important;
        pointer-events: none !important;
        visibility: hidden !important;
    }
    <?php endif; ?>

    /* ─── Wholesale Advisor Button in Header ────────────────────────── */
    .cb-wholesale-advisor-btn {
        transition: transform 0.2s cubic-bezier(0.16, 1, 0.3, 1), box-shadow 0.2s ease, filter 0.2s ease;
    }
    .cb-wholesale-advisor-btn:hover {
        transform: translateY(-1px) scale(1.03);
        filter: brightness(1.08);
    }
    .cb-wholesale-advisor-btn:active {
        transform: scale(0.97);
    }
    @media (max-width: 540px) {
        .cb-wholesale-advisor-btn {
            padding: 5px 10px !important;
            font-size: 11px !important;
        }
    }

    /* ─── Contact & Location Bottom Sheet Drawer ─────────────────────────── */
    .cb-contact-overlay {
        position: fixed;
        inset: 0;
        background: rgba(0, 0, 0, 0.65);
        backdrop-filter: blur(12px);
        -webkit-backdrop-filter: blur(12px);
        z-index: 100010;
        opacity: 0;
        pointer-events: none;
        transition: opacity 0.35s cubic-bezier(0.16, 1, 0.3, 1);
    }
    .cb-contact-overlay.open {
        opacity: 1;
        pointer-events: auto;
    }

    .cb-contact-drawer {
        position: fixed;
        right: 24px;
        left: auto;
        bottom: 24px;
        width: 100%;
        max-width: 620px;
        max-height: 88vh;
        max-height: 88dvh;
        background: rgba(14, 14, 17, 0.95);
        backdrop-filter: blur(35px);
        -webkit-backdrop-filter: blur(35px);
        border: 1px solid rgba(255, 255, 255, 0.12);
        border-radius: 20px;
        box-shadow: 0 15px 50px rgba(0, 0, 0, 0.85);
        z-index: 100011;
        display: flex;
        flex-direction: column;
        color: #e0e0e0;
        overflow: hidden;
    }
    /* Variante tradicional: surge del inferior */
    .cb-contact-drawer.cb-drawer-anim--bottom {
        transform: translateY(100%);
        transition: transform 0.42s cubic-bezier(0.16, 1, 0.3, 1), opacity 0.35s cubic-bezier(0.16, 1, 0.3, 1);
    }
    .cb-contact-drawer.cb-drawer-anim--bottom.open {
        transform: translateY(0);
    }
    /* Variante expansiva: surge, expande y contrae dinámicamente como si el botón ocupara la ventana */
    .cb-contact-drawer.cb-drawer-anim--expand {
        transform-origin: var(--cb-drawer-origin, bottom right);
        transform: scale(0.06);
        opacity: 0;
        pointer-events: none;
        border-radius: 40px;
        transition: transform 0.42s cubic-bezier(0.19, 1, 0.22, 1), opacity 0.28s ease, border-radius 0.42s cubic-bezier(0.19, 1, 0.22, 1);
        will-change: transform, opacity, border-radius;
    }
    .cb-contact-drawer.cb-drawer-anim--expand.pos-left {
        right: auto;
        left: 24px;
        transform-origin: var(--cb-drawer-origin, bottom left);
    }
    .cb-contact-drawer.cb-drawer-anim--expand.open {
        transform: scale(1);
        opacity: 1;
        pointer-events: auto;
        border-radius: 20px;
    }
    /* El botón flotante se desvanece suavemente cuando el drawer expandido está abierto */
    .cb-contact-drawer.cb-drawer-anim--expand.open ~ #cb-contact-float-btn,
    body.cb-contact-open #cb-contact-float-btn {
        opacity: 0 !important;
        transform: scale(0.85) !important;
        pointer-events: none !important;
        transition: opacity 0.25s ease, transform 0.25s ease !important;
    }

    .cb-contact-drag-handle {
        width: 44px;
        height: 5px;
        background: rgba(255, 255, 255, 0.25);
        border-radius: 3px;
        margin: 10px auto 4px;
        cursor: grab;
        flex-shrink: 0;
    }

    .cb-contact-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        padding: 12px 24px 16px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.08);
        flex-shrink: 0;
    }
    .cb-contact-title-group {
        display: flex;
        align-items: center;
        gap: 10px;
    }
    .cb-contact-title {
        font-size: 16px;
        font-weight: 700;
        color: #ffffff;
        letter-spacing: 0.5px;
        margin: 0;
    }
    .cb-contact-status-badge {
        display: inline-flex; flex-shrink: 0;
        align-items: center;
        gap: 6px;
        font-size: 11px;
        font-weight: 600;
        padding: 4px 10px;
        color: #4ade80;
        transition: background-color 0.2s ease, border-color 0.2s ease, color 0.2s ease, opacity 0.2s ease;
        box-shadow: none !important;
    }
    .cb-status-badge--pill {
        border-radius: 12px;
        background: rgba(255, 255, 255, 0.06);
        border: 1px solid rgba(255, 255, 255, 0.14);
        box-shadow: none !important;
    }
    .cb-status-badge--square {
        border-radius: 4px;
        background: rgba(255, 255, 255, 0.06);
        border: 1px solid rgba(255, 255, 255, 0.14);
        box-shadow: none !important;
    }
    .cb-status-badge--glass {
        border-radius: 12px;
        background: rgba(255, 255, 255, 0.06);
        border: 1px solid rgba(255, 255, 255, 0.15);
        backdrop-filter: blur(10px);
        box-shadow: none !important;
    }
    .cb-status-badge--minimal {
        border-radius: 0;
        background: transparent;
        border: none;
        padding: 0;
        box-shadow: none !important;
    }
    .cb-status-badge--glowing {
        border-radius: 12px;
        background: rgba(255, 255, 255, 0.06);
        border: 1px solid rgba(255, 255, 255, 0.16);
        box-shadow: none !important;
    }

    .cb-contact-status-badge.closed.cb-status-badge--pill,
    .cb-contact-status-badge.closed.cb-status-badge--square {
        background: rgba(255, 255, 255, 0.05);
        color: #f87171;
        border-color: rgba(255, 255, 255, 0.14);
        box-shadow: none !important;
    }
    .cb-contact-status-badge.closed.cb-status-badge--glass {
        background: rgba(255, 255, 255, 0.05);
        color: #f87171;
        border-color: rgba(255, 255, 255, 0.15);
        box-shadow: none !important;
    }
    .cb-contact-status-badge.closed.cb-status-badge--minimal {
        background: transparent;
        color: #f87171;
        border: none;
        box-shadow: none !important;
    }
    .cb-contact-status-badge.closed.cb-status-badge--glowing {
        background: rgba(255, 255, 255, 0.05);
        color: #f87171;
        border-color: rgba(255, 255, 255, 0.16);
        box-shadow: none !important;
    }
    .cb-contact-status-dot {
        display: none !important;
    }
    .cb-contact-close {
        background: rgba(255, 255, 255, 0.06);
        border: 1px solid rgba(255, 255, 255, 0.12);
        color: #ccc;
        width: 34px;
        height: 34px;
        border-radius: 50%;
        display: flex;
        align-items: center;
        justify-content: center;
        cursor: pointer;
        transition: background-color 0.2s ease, border-color 0.2s ease, color 0.2s ease, opacity 0.2s ease;
        box-shadow: none !important;
    }
    .cb-contact-close:hover {
        background: rgba(255, 255, 255, 0.15);
        color: #fff;
        transform: scale(1.05);
    }

    .cb-contact-body {
        flex: 1;
        overflow-y: auto;
        -webkit-overflow-scrolling: touch;
        padding: 20px 24px 32px;
        display: flex;
        flex-direction: column;
        gap: 20px;
    }

    .cb-contact-grid {
        display: grid;
        grid-template-columns: 1fr 1fr;
        gap: 20px;
    }
    @media (max-width: 720px) {
        .cb-contact-grid {
            grid-template-columns: 1fr;
            gap: 10px;
        }
        .cb-contact-drawer {
            max-height: 92vh;
            max-height: 92dvh;
            border-radius: 18px 18px 0 0;
            left: 50% !important;
            right: auto !important;
            bottom: 0 !important;
            max-width: 100% !important;
            width: 100% !important;
            transform: translate(-50%, 100%);
        }
        .cb-contact-drawer.cb-drawer-anim--bottom.open {
            transform: translate(-50%, 0) !important;
        }
        .cb-contact-drawer.cb-drawer-anim--expand {
            bottom: max(6px, env(safe-area-inset-bottom, 6px)) !important;
            width: calc(100% - 12px) !important;
            border-radius: 18px;
            transform: translate(-50%, 0) scale(0.06);
        }
        .cb-contact-drawer.cb-drawer-anim--expand.open {
            transform: translate(-50%, 0) scale(1) !important;
            border-radius: 18px;
        }
        .cb-contact-header {
            padding: 8px 14px 10px;
        }
        .cb-contact-title {
            font-size: 14px;
        }
        .cb-contact-status-badge {
            font-size: 10px;
            padding: 2px 7px;
        }
        .cb-contact-body {
            padding: 10px 12px max(14px, env(safe-area-inset-bottom, 10px));
            gap: 10px;
        }
        .cb-contact-card {
            padding: 10px 12px !important;
            gap: 8px !important;
            border-radius: 12px !important;
        }
        .cb-contact-card-title {
            font-size: 12.5px !important;
            margin-bottom: 2px !important;
        }
        .cb-wa-preset-chips {
            gap: 5px !important;
        }
        .cb-wa-chip {
            font-size: 10px !important;
            padding: 4px 8px !important;
        }
        .cb-wa-input-wrapper {
            margin-top: 6px !important;
        }
        .cb-wa-send-btn {
            padding: 9px 14px !important;
            font-size: 11.5px !important;
            border-radius: 10px !important;
        }
        .cb-store-photo-frame {
            height: 75px !important;
        }
        .cb-store-info-list {
            gap: 4px !important;
            font-size: 10.5px !important;
        }
        .cb-store-actions {
            margin-top: 2px !important;
            gap: 6px !important;
        }
        .cb-store-btn {
            padding: 6px 8px !important;
            font-size: 10px !important;
        }
    }

    .cb-contact-card {
        background: rgba(24, 24, 28, 0.75);
        border: 1px solid rgba(255, 255, 255, 0.09);
        border-radius: 16px;
        padding: 18px;
        display: flex;
        flex-direction: column;
        gap: 14px;
        position: relative;
        overflow: hidden;
    }

    .cb-contact-card-title {
        font-size: 14px;
        font-weight: 700;
        color: #fff;
        display: flex;
        align-items: center;
        gap: 8px;
        margin: 0;
    }
    .cb-contact-card-title svg {
        color: var(--cb-accent, #c9a84c);
    }

    .cb-wa-card {
        background: rgba(24, 24, 28, 0.75);
        border: 1px solid rgba(255, 255, 255, 0.09);
    }
    .cb-wa-preset-chips {
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
    }
    .cb-wa-chip {
        background: rgba(255, 255, 255, 0.06);
        border: 1px solid rgba(255, 255, 255, 0.12);
        color: #ddd;
        font-size: 11px;
        padding: 6px 12px;
        border-radius: 20px;
        cursor: pointer;
        transition: background-color 0.2s ease, border-color 0.2s ease, color 0.2s ease, opacity 0.2s ease;
        user-select: none;
        box-shadow: none !important;
    }
    .cb-wa-chip:hover, .cb-wa-chip.active {
        background: rgba(255, 255, 255, 0.12);
        border-color: rgba(255, 255, 255, 0.3);
        color: #fff;
        box-shadow: none !important;
    }
    .cb-wa-input-wrapper {
        display: flex;
        flex-direction: column;
        gap: 8px;
    }
    .cb-wa-textarea {
        width: 100%;
        background: rgba(10, 10, 15, 0.75);
        border: 1px solid rgba(255, 255, 255, 0.12);
        border-radius: 10px;
        color: #fff;
        padding: 10px 12px;
        font-size: 12px;
        font-family: inherit;
        resize: none;
        outline: none;
        transition: border-color 0.2s ease;
        box-sizing: border-box;
    }
    .cb-wa-textarea:focus {
        border-color: #25D366;
    }
    .cb-wa-actions-row {
        display: flex;
        align-items: center;
        gap: 8px;
        width: 100%;
    }
    .cb-wa-send-btn {
        flex: 1;
        background: #25D366;
        color: #fff;
        border: none;
        border-radius: 8px;
        padding: 10px 14px;
        font-size: 12.5px;
        font-weight: 700;
        display: flex;
        align-items: center;
        justify-content: center;
        gap: 8px;
        cursor: pointer;
        text-decoration: none;
        box-shadow: none !important;
        transition: background 0.15s ease, transform 0.15s ease;
        height: 38px;
        box-sizing: border-box;
    }
    .cb-wa-send-btn svg {
        width: 17px;
        height: 17px;
        flex-shrink: 0;
    }
    .cb-wa-send-btn:hover {
        background: #20ba5a;
        transform: translateY(-1px);
        box-shadow: none !important;
    }
    .cb-wa-send-btn:active {
        transform: scale(0.98);
        box-shadow: none !important;
    }

    /* Botones plegados de Teléfono e Email a la derecha de WhatsApp */
    .cb-direct-folded-btn {
        display: inline-flex;
        align-items: center;
        background: rgba(255, 255, 255, 0.06);
        border: 1px solid rgba(255, 255, 255, 0.14);
        border-radius: 8px;
        height: 38px;
        padding: 0 10px;
        color: #e5e7eb;
        text-decoration: none;
        cursor: pointer;
        overflow: hidden;
        flex-shrink: 0;
        transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease, opacity 0.15s ease;
        box-shadow: none !important;
        box-sizing: border-box;
    }
    .cb-direct-folded-icon {
        display: flex;
        align-items: center;
        justify-content: center;
        width: 18px;
        height: 18px;
        color: #ffffff;
        flex-shrink: 0;
    }
    .cb-direct-folded-text {
        max-width: 0;
        opacity: 0;
        overflow: hidden;
        white-space: nowrap;
        font-size: 11.5px;
        font-weight: 600;
        letter-spacing: 0.2px;
        color: #ffffff;
        transition: max-width 0.35s cubic-bezier(0.16, 1, 0.3, 1), opacity 0.25s ease, margin-left 0.25s ease;
        margin-left: 0;
    }
    .cb-direct-folded-btn:hover,
    .cb-direct-folded-btn:focus {
        background: rgba(255, 255, 255, 0.12);
        border-color: rgba(255, 255, 255, 0.3);
        color: #fff;
        padding: 0 12px;
    }
    .cb-direct-folded-btn:hover .cb-direct-folded-text,
    .cb-direct-folded-btn:focus .cb-direct-folded-text {
        max-width: 220px;
        opacity: 1;
        margin-left: 8px;
    }

    .cb-store-info-list {
        display: flex;
        flex-direction: column;
        gap: 8px;
        font-size: 12px;
        color: rgba(255, 255, 255, 0.85);
    }
    .cb-store-info-item {
        display: flex;
        align-items: flex-start;
        gap: 8px;
        line-height: 1.4;
    }
    .cb-store-info-item svg {
        flex-shrink: 0;
        margin-top: 2px;
        color: var(--cb-accent, #c9a84c);
    }
    .cb-store-actions {
        display: flex;
        gap: 8px;
        margin-top: 4px;
    }
    .cb-store-btn {
        flex: 1;
        background: rgba(255, 255, 255, 0.07);
        border: 1px solid rgba(255, 255, 255, 0.14);
        color: #eee;
        border-radius: 8px;
        padding: 8px 10px;
        font-size: 11px;
        font-weight: 600;
        display: flex;
        align-items: center;
        justify-content: center;
        gap: 6px;
        cursor: pointer;
        text-decoration: none;
        box-shadow: none !important;
        transition: background-color 0.2s ease, border-color 0.2s ease, color 0.2s ease, opacity 0.2s ease;
    }
    .cb-store-btn:hover {
        background: rgba(255, 255, 255, 0.14);
        border-color: rgba(255, 255, 255, 0.3);
        color: #fff;
        box-shadow: none !important;
    }

    /* ─── Split 50/50: Fachada del Local + Google Maps ─── */
    .cb-location-split-card {
        padding: 10px !important;
    }
    .cb-location-split-grid {
        display: grid;
        grid-template-columns: 1fr 1fr;
        gap: 10px;
        height: 180px;
    }
    .cb-store-photo-pane {
        width: 100%;
        height: 100%;
        border-radius: 10px;
        overflow: hidden;
        position: relative;
        border: 1px solid rgba(255, 255, 255, 0.12);
        background: #111418;
    }
    .cb-store-photo-pane::after {
        content: '';
        position: absolute;
        inset: 0;
        pointer-events: none;
        background: linear-gradient(180deg, rgba(0,0,0,0.18) 0%, rgba(0,0,0,0) 35%, rgba(0,0,0,0) 70%, rgba(0,0,0,0.35) 100%);
        border-radius: 10px;
    }
    .cb-store-photo-pane img {
        width: 100%;
        height: 145%;
        object-fit: cover;
        display: block;
        animation: cb-photo-pan-vert 14s cubic-bezier(0.45, 0.05, 0.55, 0.95) infinite;
        will-change: transform;
    }
    @keyframes cb-photo-pan-vert {
        0% {
            transform: translateY(0);
        }
        42% {
            transform: translateY(-28%);
        }
        50% {
            transform: translateY(-28%);
        }
        92% {
            transform: translateY(0);
        }
        100% {
            transform: translateY(0);
        }
    }
    .cb-store-photo-badge {
        display: none !important;
    }
    .cb-maps-container {
        width: 100%;
        height: 100%;
        border-radius: 10px;
        overflow: hidden;
        border: 1px solid rgba(255, 255, 255, 0.12);
        position: relative;
    }
    .cb-maps-iframe {
        width: 100%;
        height: 100%;
        border: none;
        filter: brightness(0.92) contrast(1.05);
    }

    @media (max-width: 640px) {
        .cb-location-split-grid {
            grid-template-columns: 1fr;
            height: auto;
            gap: 8px;
        }
        .cb-store-photo-pane {
            height: 130px;
        }
        .cb-maps-container {
            height: 150px;
        }
    }

    .cb-contact-direct-actions {
        display: flex;
        gap: 12px;
    }
    @media (max-width: 500px) {
        .cb-contact-direct-actions {
            flex-direction: column;
        }
    }
    .cb-direct-btn {
        flex: 1;
        background: rgba(255, 255, 255, 0.05);
        border: 1px solid rgba(255, 255, 255, 0.1);
        border-radius: 12px;
        padding: 12px;
        display: flex;
        align-items: center;
        gap: 10px;
        color: #ddd;
        text-decoration: none;
        transition: background-color 0.2s ease, border-color 0.2s ease, color 0.2s ease, opacity 0.2s ease;
    }
    .cb-direct-btn:hover {
        background: rgba(255, 255, 255, 0.12);
        color: #fff;
        border-color: rgba(255, 255, 255, 0.25);
    }
    .cb-direct-icon {
        width: 36px;
        height: 36px;
        border-radius: 8px;
        background: rgba(255, 255, 255, 0.08);
        border: 1px solid rgba(255, 255, 255, 0.14);
        color: #ffffff;
        display: flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
        box-shadow: none !important;
    }
    .cb-direct-text-title {
        font-size: 11px;
        color: #888;
        display: block;
    }
    .cb-direct-text-val {
        font-size: 12px;
        font-weight: 700;
        color: #fff;
        display: block;
    }

    /* ─── Botón Flotante Animado ─────────────────────────────────────────── */
    .cb-contact-float-btn {
        position: fixed;
        bottom: 24px;
        right: 24px;
        z-index: 99999;
        background: rgba(255, 255, 255, 0.06);
        backdrop-filter: blur(16px);
        -webkit-backdrop-filter: blur(16px);
        border: 1px solid rgba(255, 255, 255, 0.18);
        box-shadow: none !important;
        border-radius: 8px;
        padding: 7px 14px 7px 8px;
        display: flex;
        align-items: center;
        gap: 8px;
        cursor: pointer;
        text-decoration: none;
        color: #ffffff;
        font-size: 11px;
        font-weight: 700;
        letter-spacing: 0.2px;
        line-height: 1.1;
        height: 44px;
        transition: transform 0.2s cubic-bezier(0.16, 1, 0.3, 1), background 0.2s, border-color 0.2s, opacity 0.3s;
        opacity: 1;
        overflow: hidden;
        -webkit-tap-highlight-color: transparent;
    }

    /* Variantes de Estilo del Botón Flotante */
    .cb-float-btn--pill { border-radius: 8px; }
    .cb-float-btn--square { border-radius: 8px; }
    .cb-float-btn--circle {
        border-radius: 8px !important;
        padding: 8px !important;
        gap: 0 !important;
    }
    .cb-float-btn--circle .cb-contact-float-text { display: none !important; }
    .cb-float-btn--glass {
        background: rgba(255, 255, 255, 0.08) !important;
        border: 1px solid rgba(255, 255, 255, 0.24) !important;
        backdrop-filter: blur(20px) !important;
        -webkit-backdrop-filter: blur(20px) !important;
        color: #ffffff !important;
    }
    .cb-float-btn--gradient {
        background: rgba(255, 255, 255, 0.06) !important;
        border: 1px solid rgba(255, 255, 255, 0.18) !important;
        color: #ffffff !important;
        box-shadow: none !important;
    }

    /* Animaciones del Botón Flotante */
    .cb-float-anim--pulse { animation: cb-float-pulse 3s infinite; }
    .cb-float-anim--bounce { animation: cb-float-bounce 2.5s infinite; }
    .cb-float-anim--glow { animation: cb-float-glow 2s infinite; }
    .cb-float-anim--none { animation: none !important; }

    @keyframes cb-float-bounce {
        0%, 20%, 50%, 80%, 100% { transform: translateY(0); }
        40% { transform: translateY(-6px); }
        60% { transform: translateY(-3px); }
    }
    @keyframes cb-float-glow {
        0%, 100% { border-color: rgba(255, 255, 255, 0.18); }
        50% { border-color: rgba(255, 255, 255, 0.45); }
    }

    .cb-contact-float-btn.pos-left {
        right: auto;
        left: 24px;
    }

    .cb-contact-float-text {
        transition: max-width 0.4s cubic-bezier(0.16, 1, 0.3, 1), opacity 0.35s ease, margin 0.35s ease;
        max-width: 160px;
        opacity: 1;
        white-space: nowrap;
        display: inline-block;
        font-size: 11px;
        font-weight: 700;
        letter-spacing: 0.2px;
        color: #ffffff;
    }
    .cb-contact-float-btn.cb-collapsed {
        padding: 7px 8px;
        border-radius: 8px;
        gap: 0;
    }
    .cb-contact-float-btn.cb-collapsed .cb-contact-float-text {
        max-width: 0;
        opacity: 0;
        margin: 0;
    }
    .cb-contact-float-btn.cb-faded {
        opacity: <?php echo $contact_fold_opacity; ?>;
    }
    .cb-contact-float-btn:hover,
    .cb-contact-float-btn:focus {
        opacity: 1 !important;
        transform: translateY(-2px);
        background: rgba(255, 255, 255, 0.1);
        border-color: rgba(255, 255, 255, 0.35);
        box-shadow: none !important;
        border-radius: 8px !important;
    }
    .cb-contact-float-btn:active {
        transform: scale(0.97);
        box-shadow: none !important;
        border-color: rgba(255, 255, 255, 0.4);
    }
    .cb-contact-float-btn:hover .cb-contact-float-text,
    .cb-contact-float-btn:focus .cb-contact-float-text {
        max-width: 200px !important;
        opacity: 1 !important;
    }

    @media (max-width: 767px) {
        .cb-contact-float-btn {
            bottom: max(<?php echo min($contact_float_bottom_mb, 20); ?>px, calc(env(safe-area-inset-bottom, 14px) + 6px));
            right: 14px;
            padding: 7px 12px 7px 8px;
            height: 44px;
            font-size: 11px;
            border-radius: 8px;
        }
        .cb-contact-float-btn.pos-left {
            left: 14px;
            right: auto;
        }
        .cb-contact-float-icon-wrapper {
            width: 26px;
            height: 26px;
        }
        .cb-contact-float-btn.cb-collapsed {
            padding: 7px 8px;
            border-radius: 8px;
        }
    }
    .cb-contact-float-icon-wrapper {
        width: 26px;
        height: 26px;
        border-radius: 6px;
        background: #25D366;
        display: flex;
        align-items: center;
        justify-content: center;
        color: #ffffff;
        box-shadow: none !important;
        flex-shrink: 0;
        position: relative;
    }
    .cb-contact-float-icon-wrapper svg {
        width: 15px;
        height: 15px;
    }
    .cb-contact-float-badge {
        position: absolute;
        top: -2px;
        right: -2px;
        width: 7px;
        height: 7px;
        border-radius: 50%;
        background: #c9a84c;
        border: 1px solid #111827;
    }

    @keyframes cb-float-pulse {
        0%, 100% {
            border-color: rgba(255, 255, 255, 0.18);
        }
        50% {
            border-color: rgba(255, 255, 255, 0.35);
        }
    }

    /* Off-Canvas Side Page (Izquierda/Derecha — Páginas WP sin Header propio) */
    .cb-side-index {
        position: fixed;
        top: 0;
        left: -100vw;
        width: 100vw;
        height: 100vh;
        height: 100dvh;
        background: var(--cb-bg, #0a0a0a);
        z-index: 9990;
        box-shadow: 10px 0 40px rgba(0, 0, 0, 0.8);
        transition: left 0.4s cubic-bezier(0.16, 1, 0.3, 1);
        color: #e0e0e0;
        display: flex;
        flex-direction: column;
        overflow: hidden;
    }
    .cb-side-index.open {
        left: 0;
    }
    #cb-side-page-close {
        position: absolute;
        top: calc(var(--cb-header-h, 60px) + 12px);
        right: 16px;
        z-index: 10000;
        width: 36px;
        height: 36px;
        display: flex;
        align-items: center;
        justify-content: center;
        border-radius: 999px;
        background: rgba(15, 23, 42, 0.65);
        color: #fff;
        border: 1px solid rgba(255, 255, 255, 0.18);
        backdrop-filter: blur(8px);
        -webkit-backdrop-filter: blur(8px);
        opacity: 0.85;
        transition: opacity 0.2s ease, transform 0.2s ease;
    }
    #cb-side-page-close:hover {
        opacity: 1;
        transform: scale(1.06);
    }
    #cb-side-page[data-is-home="1"] #cb-side-page-close {
        display: none !important;
    }
    #cb-index-overlay,
    #cb-page-overlay {
        position: fixed;
        top: 0;
        left: 0;
        right: 0;
        bottom: 0;
        background: rgba(0, 0, 0, 0.7);
        backdrop-filter: blur(8px);
        -webkit-backdrop-filter: blur(8px);
        z-index: 9980;
        opacity: 0;
        visibility: hidden;
        transition: opacity 0.3s ease, visibility 0.3s ease;
    }
    #cb-index-overlay.open,
    #cb-page-overlay.open,
    #cb-product-overlay.open {
        opacity: 1;
        visibility: visible;
    }

    /* ─── Single Product SPA View Drawer & Shimmer ─────────────────────── */
    #cb-product-overlay {
        position: fixed;
        top: 0; left: 0; right: 0; bottom: 0;
        background: rgba(0, 0, 0, 0.7);
        backdrop-filter: blur(10px);
        -webkit-backdrop-filter: blur(10px);
        z-index: 99940;
        opacity: 0;
        visibility: hidden;
        transition: opacity 0.35s ease, visibility 0.35s ease;
    }
    .cb-product-view-drawer {
        position: fixed;
        top: 0;
        right: 0;
        bottom: 0;
        width: 100%;
        max-width: 100vw;
        background: #0a0a0a;
        color: #fff;
        z-index: 99950;
        padding-top: var(--cb-header-h, 52px);
        scroll-padding-top: var(--cb-header-h, 52px);
        box-sizing: border-box;
        transform: translateX(100%);
        transition: transform 0.4s cubic-bezier(0.16, 1, 0.3, 1);
        display: flex;
        flex-direction: column;
        overflow-y: scroll;
        scroll-snap-type: y mandatory;
        scroll-behavior: smooth;
        -webkit-overflow-scrolling: touch;
        touch-action: pan-y;
        box-shadow: -10px 0 50px rgba(0,0,0,0.9);
        border-left: none;
        font-family: inherit;
    }
    .cb-product-view-drawer::-webkit-scrollbar { display: none; }
    .cb-product-view-drawer.open {
        transform: translateX(0);
    }
    /* Ocultar el botón flotante general del catálogo cuando el modal de single product está abierto en móvil */
    @media (max-width: 767px) {
        .cb-product-view-drawer.open ~ #cb-contact-float-btn,
        body.cb-product-modal-open #cb-contact-float-btn {
            display: none !important;
        }
    }

    /* ─── Image Zoom Overlay ────────────────────────────────────────────── */
    #cb-img-zoom-overlay {
        position: fixed;
        top: 0; left: 0; right: 0; bottom: 0;
        background: rgba(0, 0, 0, 0.95);
        backdrop-filter: blur(5px);
        -webkit-backdrop-filter: blur(5px);
        z-index: 1000000;
        display: flex;
        align-items: center;
        justify-content: center;
        opacity: 0;
        pointer-events: none;
        transition: opacity 0.3s ease;
    }
    #cb-img-zoom-overlay.active {
        opacity: 1;
        pointer-events: auto;
    }
    #cb-img-zoom-overlay img {
        max-width: 100vw;
        max-height: 100vh;
        max-height: 100dvh;
        object-fit: contain;
        transform: scale(0.95);
        transition: transform 0.3s cubic-bezier(0.16, 1, 0.3, 1);
        cursor: zoom-out;
    }
    #cb-img-zoom-overlay.active img {
        transform: scale(1);
    }

    .cb-pv-container {
        padding: 0;
        min-height: 100%;
        display: flex;
        flex-direction: column;
        width: 100%;
    }

    /* ─── Scroll Snap Stages ────────────────────────────────────────────── */
    .cb-pv-stage {
        scroll-snap-align: start;
        scroll-snap-stop: always;
        min-height: 100vh;
        min-height: 100dvh;
        width: 100%;
        box-sizing: border-box;
        position: relative;
        overflow: hidden;
        display: flex;
        flex-direction: column;
    }

    /* Close Button Floating Fixed */
    .cb-product-close-btn {
        position: fixed;
        top: calc(var(--cb-header-h, 52px) + 12px);
        left: 14px;
        z-index: 100010;
        background: rgba(20, 20, 20, 0.85);
        border: 1px solid rgba(255, 255, 255, 0.2);
        color: #fff;
        width: 36px;
        height: 36px;
        border-radius: 50%;
        display: flex;
        align-items: center;
        justify-content: center;
        cursor: pointer;
        backdrop-filter: blur(16px);
        -webkit-backdrop-filter: blur(16px);
        transition: background 0.2s, transform 0.2s;
        box-shadow: 0 4px 12px rgba(0,0,0,0.5);
    }
    .cb-product-close-btn:hover {
        background: var(--cb-accent, #c9a84c);
        color: #000;
        transform: scale(1.08);
    }

    /* Mobile Stages (< 768px) - Sticky Scroll Morphing System */
    @media (max-width: 767px) {
        .cb-pv-dt-wrapper {
            display: none !important;
        }

        .cb-pv-m-wrapper {
            position: relative;
            width: 100%;
        }

        /* Snap Anchors */
        .cb-pv-snap-anchor {
            scroll-snap-align: start;
            scroll-snap-stop: always;
            height: calc(100vh - var(--cb-header-h, 52px));
            height: calc(100dvh - var(--cb-header-h, 52px));
            width: 100%;
            box-sizing: border-box;
        }
        .cb-pv-m-stage3-anchor {
            padding: 8px 10px;
            position: relative;
            z-index: 10;
            background: #0a0a0a;
            height: calc(100vh - var(--cb-header-h, 52px));
            height: calc(100dvh - var(--cb-header-h, 52px));
            max-height: calc(100dvh - var(--cb-header-h, 52px));
            box-sizing: border-box;
            overflow: hidden;
            display: flex;
            flex-direction: column;
            justify-content: center;
        }

        /* Fixed UI overlay holding the SAME morphing elements */
        .cb-pv-m-sticky-ui {
            position: fixed;
            top: var(--cb-header-h, 52px);
            left: 0;
            right: 0;
            height: calc(100vh - var(--cb-header-h, 52px));
            height: calc(100dvh - var(--cb-header-h, 52px));
            width: 100%;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            padding: 10px 14px 16px 14px;
            box-sizing: border-box;
            pointer-events: none;
            transition: opacity 0.4s ease, transform 0.4s ease;
            z-index: 5;
        }
        .cb-pv-m-sticky-ui * {
            pointer-events: auto;
        }

        /* Morphing Elements Base & Transitions */
        .cb-pv-m-top-group {
            display: flex;
            gap: 12px;
            transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease, opacity 0.15s ease;
            width: 100%;
        }
        .cb-pv-m-top-group .cb-pv-gallery-main {
            border-radius: 12px;
            overflow: hidden;
            background: #121212;
            transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease, opacity 0.15s ease;
        }
        .cb-pv-m-top-group .cb-pv-gallery-main img {
            width: 100%;
            height: 100%;
            object-fit: cover;
        }

        .cb-pv-thumbs-container {
            transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease, opacity 0.15s ease;
        }

        .cb-pv-hero-summary-bar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            background: rgba(255, 255, 255, 0.04);
            border: 1px solid rgba(255, 255, 255, 0.1);
            padding: 12px 14px;
            border-radius: 8px;
            flex-shrink: 0;
            transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease, opacity 0.15s ease;
            box-shadow: none !important;
            backdrop-filter: none !important;
            -webkit-backdrop-filter: none !important;
        }
        .cb-pv-hero-summary-bar * {
            box-shadow: none !important;
            text-shadow: none !important;
        }
        .cb-pv-hero-name-col { display: flex; flex-direction: column; }
        .cb-pv-category-mini { font-size: 10px; text-transform: uppercase; letter-spacing: 0.08em; color: rgba(255,255,255,0.5); }
        .cb-pv-title-mini { font-size: 15px; font-weight: 600; color: #fff; margin: 2px 0 0; line-height: 1.2; }
        .cb-pv-hero-price-col { display: flex; flex-direction: column; align-items: flex-end; }
        .cb-pv-price-cash-mini { font-size: 16px; font-weight: 600; color: var(--cb-price, #a8f0c6); }
        .cb-pv-price-inst-mini { font-size: 11px; color: var(--cb-accent, #c9a84c); font-weight: 600; }

        .cb-pv-m-interaction-panel {
            display: flex;
            flex-direction: column;
            gap: 12px;
            transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease, opacity 0.15s ease;
        }

        /* ─── STAGE 1 STATE ─── */
        .cb-pv-m-sticky-ui.is-stage-1 .cb-pv-m-top-group {
            flex-direction: column;
            gap: 10px;
            width: 100%;
            flex: 1;
            min-height: 0;
        }
        .cb-pv-m-sticky-ui.is-stage-1 .cb-pv-gallery-main {
            width: 100%;
            flex: 1;
            min-height: 0;
            border-radius: 12px;
            overflow: hidden;
            background: #121212;
        }
        .cb-pv-m-sticky-ui.is-stage-1 .cb-pv-thumbs-container {
            height: 54px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            flex-shrink: 0;
            padding: 2px 0;
            width: 100%;
        }
        .cb-pv-m-sticky-ui.is-stage-1 .cb-pv-thumbs-list {
            display: flex;
            align-items: center;
            gap: 8px;
            overflow-x: auto;
            flex: 1;
            min-width: 0;
            height: 100%;
            scrollbar-width: none;
        }
        .cb-pv-m-sticky-ui.is-stage-1 .cb-pv-thumbs-list::-webkit-scrollbar {
            display: none;
        }
        .cb-pv-m-sticky-ui.is-stage-1 .cb-pv-thumbs-container .cb-pv-thumb-item {
            width: 68px;
            height: 50px;
            flex-shrink: 0;
        }
        .cb-pv-m-contact-action {
            display: flex;
            align-items: center;
            gap: 7px;
            padding: 7px 12px 7px 8px;
            background: rgba(255, 255, 255, 0.06);
            border: 1px solid rgba(255, 255, 255, 0.18);
            box-shadow: none !important;
            border-radius: 8px;
            color: #ffffff;
            font-size: 11px;
            font-weight: 700;
            cursor: pointer;
            white-space: nowrap;
            flex-shrink: 0;
            height: 44px;
            margin-left: auto;
            transition: transform 0.2s, background 0.2s, border-color 0.2s;
            -webkit-tap-highlight-color: transparent;
        }
        .cb-pv-m-contact-action:active {
            transform: scale(0.97);
            box-shadow: none !important;
            border-color: rgba(255, 255, 255, 0.35);
        }
        .cb-pv-m-contact-icon {
            width: 26px;
            height: 26px;
            border-radius: 6px;
            background: #25D366;
            display: flex;
            align-items: center;
            justify-content: center;
            color: #ffffff;
            flex-shrink: 0;
            box-shadow: none !important;
        }
        .cb-pv-m-contact-label {
            font-size: 11px;
            font-weight: 700;
            letter-spacing: 0.2px;
            color: #ffffff;
            line-height: 1.1;
        }
        .cb-pv-m-sticky-ui.is-stage-1 .cb-pv-m-interaction-panel {
            opacity: 1;
            transform: translateY(0);
            pointer-events: auto;
            max-height: none;
            overflow: visible;
            display: flex;
            flex-direction: column;
            gap: 8px;
            margin: 0;
            padding: 0;
            flex-shrink: 0;
        }
        .cb-pv-m-sticky-ui.is-stage-1 .cb-pv-hero-summary-bar {
            margin-top: 8px;
            flex-shrink: 0;
        }

        /* ─── STAGE 2 STATE (Description) ─── */
        .cb-pv-m-sticky-ui.is-stage-2 {
            opacity: 0;
            pointer-events: none;
            transform: translateY(-30px);
        }
        /* Stage 2: Full Description */
        .cb-pv-m-stage3-wrap {
            display: flex;
            flex-direction: column;
            gap: 16px;
        }
        .cb-pv-section-title {
            font-size: 16px;
            font-weight: 600;
            letter-spacing: 0.05em;
            color: var(--cb-accent, #c9a84c);
            text-transform: uppercase;
            border-bottom: 1px solid rgba(255, 255, 255, 0.1);
            padding-bottom: 8px;
        }
    }

    /* Desktop Header Alignment for Single Product View */
    @media (min-width: 641px) {
        .cb-product-view-drawer {
            padding-top: var(--cb-header-h);
            scroll-padding-top: var(--cb-header-h);
            box-sizing: border-box;
        }
        .cb-pv-container {
            padding: 0;
            min-height: 100%;
            display: flex;
            flex-direction: column;
            width: 100%;
        }
        .cb-pv-stage {
            min-height: calc(100vh - var(--cb-header-h));
            min-height: calc(100dvh - var(--cb-header-h));
        }
        .cb-product-close-btn {
            position: fixed;
            top: calc(var(--cb-header-h) + 16px);
            left: 16px;
            z-index: 99990;
            margin-bottom: 0;
            margin-left: 0;
        }
    }

    @media (min-width: 768px) {
        .cb-pv-m-wrapper {
            display: none !important;
        }
    }

    /* Desktop Stages (>= 768px) */
    @media (min-width: 768px) {
        .cb-pv-m-stage1-wrap,
        .cb-pv-m-stage2-wrap,
        .cb-pv-stage-3 {
            display: none !important;
        }

        /* Stage 1: Full Product Interaction */
        .cb-pv-stage-1 {
            padding: 30px 60px;
            justify-content: center;
        }
        .cb-pv-dt-stage1-wrap {
            display: grid;
            grid-template-columns: 1.1fr 0.9fr;
            gap: 48px;
            align-items: center;
            max-width: 1200px;
            margin: 0 auto;
            width: 100%;
            height: 100%;
        }
        .cb-pv-gallery-col {
            display: flex;
            flex-direction: column;
            gap: 14px;
        }
        .cb-pv-dt-stage1-wrap .cb-pv-gallery-main {
            width: 100%;
            max-height: 60vh;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 16px;
            overflow: hidden;
            background: rgba(255, 255, 255, 0.02);
        }
        .cb-pv-dt-stage1-wrap .cb-pv-gallery-main img {
            max-height: 60vh;
            max-width: 100%;
            width: auto;
            height: auto;
            object-fit: contain;
            border-radius: 16px;
            display: block;
        }
        .cb-pv-thumbs-dt {
            display: flex;
            gap: 10px;
            overflow-x: auto;
        }

        /* Stage 2: Desktop 2nd Scroll Description */
        .cb-pv-stage-2 {
            padding: clamp(16px, 3vh, 36px) clamp(20px, 4vw, 60px);
            overflow-y: auto;
            justify-content: center;
            align-items: center;
            background: #0a0a0a;
            box-sizing: border-box;
        }
        .cb-pv-dt-stage2-wrap {
            max-width: 1200px;
            margin: 0 auto;
            width: 100%;
            height: 100%;
            max-height: 100%;
            display: flex;
            flex-direction: column;
            justify-content: center;
        }
        .cb-pv-second-scroll {
            width: 100%;
            height: 100%;
            display: flex;
            flex-direction: column;
            justify-content: center;
        }
    }

    /* ─── Generic Product Quality Showcase (Blur-In Animation) ─────── */
    .cb-pv-features-container {
        width: 100%;
        display: flex;
        flex-direction: column;
        gap: clamp(10px, 2vh, 20px);
        box-sizing: border-box;
        justify-content: center;
    }
    .cb-pv-features-header {
        text-align: center;
        margin-bottom: 2px;
    }
    .cb-pv-features-badge {
        display: inline-block;
        font-size: clamp(9px, 1vw, 11px);
        font-weight: 600;
        letter-spacing: 2px;
        color: var(--cb-accent, #c9a84c);
        text-transform: uppercase;
        margin-bottom: 4px;
        background: rgba(201, 168, 76, 0.12);
        border: 1px solid rgba(201, 168, 76, 0.35);
        padding: 3px 10px;
        border-radius: 20px;
    }
    .cb-pv-features-title {
        font-size: clamp(16px, 2.2vw, 26px);
        font-weight: 600;
        color: #ffffff;
        letter-spacing: -0.01em;
        margin: 0;
        line-height: 1.2;
    }
    .cb-pv-features-grid {
        display: grid;
        grid-template-columns: repeat(3, 1fr);
        gap: clamp(8px, 1.4vw, 16px);
        width: 100%;
        box-sizing: border-box;
    }
    .cb-pv-feature-card {
        background: rgba(255, 255, 255, 0.03);
        border: 1px solid rgba(255, 255, 255, 0.08);
        border-radius: 12px;
        padding: clamp(8px, 1.5vh, 16px) clamp(10px, 1.2vw, 16px);
        display: flex;
        flex-direction: column;
        align-items: center;
        text-align: center;
        gap: 6px;
        box-shadow: 0 6px 20px rgba(0, 0, 0, 0.25);
        transition: transform 0.3s cubic-bezier(0.16, 1, 0.3, 1), border-color 0.3s ease, background 0.3s ease, box-shadow 0.3s ease;
        position: relative;
        overflow: hidden;
        animation: cbFeatureBlurIn 0.8s cubic-bezier(0.16, 1, 0.3, 1) both;
    }
    .cb-pv-feature-card:hover {
        transform: translateY(-3px);
        border-color: rgba(201, 168, 76, 0.45);
        background: rgba(255, 255, 255, 0.05);
        box-shadow: 0 12px 28px rgba(0, 0, 0, 0.4), 0 0 16px rgba(201, 168, 76, 0.15);
    }
    .cb-pv-feature-icon-wrap {
        width: clamp(38px, 4.5vh, 52px);
        height: clamp(38px, 4.5vh, 52px);
        border-radius: 50%;
        background: rgba(201, 168, 76, 0.08);
        border: 1px solid rgba(201, 168, 76, 0.25);
        display: flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
        transition: transform 0.3s ease, background 0.3s ease;
    }
    .cb-pv-feature-card:hover .cb-pv-feature-icon-wrap {
        transform: scale(1.08);
        background: rgba(201, 168, 76, 0.18);
        border-color: var(--cb-accent, #c9a84c);
    }
    .cb-pv-feature-icon-img {
        width: clamp(22px, 2.6vh, 30px);
        height: clamp(22px, 2.6vh, 30px);
        object-fit: contain;
        filter: brightness(0) invert(1);
    }
    .cb-pv-feature-name {
        font-size: clamp(11.5px, 1.1vw, 14px);
        font-weight: 700;
        color: #ffffff;
        line-height: 1.2;
        margin: 0;
        text-transform: uppercase;
        letter-spacing: 0.03em;
    }
    .cb-pv-feature-desc {
        font-size: clamp(10px, 0.95vw, 12px);
        color: rgba(255, 255, 255, 0.65);
        line-height: 1.35;
        margin: 0;
    }

    @keyframes cbFeatureBlurIn {
        0% {
            opacity: 0;
            filter: blur(14px);
            transform: translateY(24px) scale(0.96);
        }
        100% {
            opacity: 1;
            filter: blur(0px);
            transform: translateY(0) scale(1);
        }
    }

    /* Blur In delays per card for stagger effect */
    .cb-pv-feature-card:nth-child(1) { animation-delay: 0.05s; }
    .cb-pv-feature-card:nth-child(2) { animation-delay: 0.10s; }
    .cb-pv-feature-card:nth-child(3) { animation-delay: 0.15s; }
    .cb-pv-feature-card:nth-child(4) { animation-delay: 0.20s; }
    .cb-pv-feature-card:nth-child(5) { animation-delay: 0.25s; }
    .cb-pv-feature-card:nth-child(6) { animation-delay: 0.30s; }
    .cb-pv-feature-card:nth-child(7) { animation-delay: 0.35s; }
    .cb-pv-feature-card:nth-child(8) { animation-delay: 0.40s; }
    .cb-pv-feature-card:nth-child(9) { animation-delay: 0.45s; }

    @media (max-width: 900px) and (min-width: 768px) {
        .cb-pv-features-grid {
            grid-template-columns: repeat(3, 1fr);
            gap: 8px;
        }
        .cb-pv-feature-card {
            padding: 8px 6px;
            gap: 4px;
        }
        .cb-pv-feature-icon-wrap {
            width: 36px;
            height: 36px;
        }
        .cb-pv-feature-icon-img {
            width: 20px;
            height: 20px;
        }
        .cb-pv-feature-name {
            font-size: 11px;
        }
        .cb-pv-feature-desc {
            font-size: 9.5px;
        }
    }

    @media (max-width: 767px) {
        .cb-pv-m-stage3-wrap {
            padding-bottom: 0;
            height: 100%;
            display: flex;
            flex-direction: column;
            justify-content: center;
        }
        .cb-pv-second-scroll-mobile {
            height: 100%;
            display: flex;
            flex-direction: column;
            justify-content: center;
        }
        .cb-pv-features-container {
            gap: 6px;
            height: 100%;
            justify-content: space-between;
        }
        .cb-pv-features-header {
            margin-bottom: 2px;
            flex-shrink: 0;
        }
        .cb-pv-features-badge {
            font-size: 8.5px;
            padding: 2px 8px;
            margin-bottom: 2px;
            letter-spacing: 1px;
        }
        .cb-pv-features-title {
            font-size: 13.5px;
            line-height: 1.15;
        }
        .cb-pv-features-grid {
            grid-template-columns: repeat(3, 1fr);
            gap: 5px;
            flex-grow: 1;
            align-content: stretch;
        }
        .cb-pv-feature-card {
            flex-direction: column;
            text-align: center;
            padding: 5px 3px;
            gap: 3px;
            border-radius: 8px;
            align-items: center;
            justify-content: center;
            box-shadow: none;
            background: rgba(255, 255, 255, 0.035);
        }
        .cb-pv-feature-icon-wrap {
            width: 28px;
            height: 28px;
        }
        .cb-pv-feature-icon-img {
            width: 16px;
            height: 16px;
        }
        .cb-pv-feature-name {
            font-size: 9px;
            line-height: 1.15;
            letter-spacing: 0;
            display: -webkit-box;
            -webkit-line-clamp: 2;
            -webkit-box-orient: vertical;
            overflow: hidden;
        }
        .cb-pv-feature-desc {
            font-size: 7.5px;
            line-height: 1.15;
            opacity: 0.75;
            display: -webkit-box;
            -webkit-line-clamp: 2;
            -webkit-box-orient: vertical;
            overflow: hidden;
        }
    }

    .cb-single-mode-editorial .cb-pv-details {
        position: sticky;
        top: 24px;
    }
    .cb-pv-skeleton {
        display: flex;
        flex-direction: column;
        gap: 20px;
        margin-top: 40px;
    }
    .cb-shimmer {
        background: linear-gradient(90deg, rgba(255,255,255,0.04) 25%, rgba(255,255,255,0.08) 50%, rgba(255,255,255,0.04) 75%);
        background-size: 200% 100%;
        animation: cb-shimmer-anim 1.5s infinite;
        border-radius: 8px;
    }
    @keyframes cb-shimmer-anim {
        0% { background-position: 200% 0; }
        100% { background-position: -200% 0; }
    }
    .cb-pv-sk-gallery { height: 400px; width: 100%; }
    .cb-pv-sk-title { height: 32px; width: 60%; }
    .cb-pv-sk-price { height: 24px; width: 40%; }
    .cb-pv-sk-pills { height: 44px; width: 80%; }

    .cb-pv-grid {
        display: grid;
        grid-template-columns: 1fr 1fr;
        gap: 36px;
        margin-top: 30px;
    }
    @media (max-width: 768px) {
        .cb-pv-grid {
            grid-template-columns: 1fr;
            gap: 24px;
        }
    }
    .cb-pv-gallery-main {
        position: relative;
        border-radius: 12px;
        overflow: hidden;
        background: radial-gradient(circle at 50% 45%, rgba(255, 255, 255, 0.04) 0%, rgba(0, 0, 0, 0.15) 100%);
        display: flex;
        align-items: center;
        justify-content: center;
    }
    .cb-pv-gallery-main img {
        max-width: 100%;
        max-height: 100%;
        width: auto;
        height: auto;
        object-fit: contain;
        display: block;
        transition: opacity 0.3s ease;
    }
    /* Sin filter:blur ni will-change: en WebViews (Instagram/Facebook iOS/Android) el blur sobre
       imágenes grandes congelaba el render y la foto quedaba "cargando" indefinidamente. */
    .cb-pv-gallery-main img.cb-pv-main-img-el:not(.is-loaded) {
        opacity: 0.6;
    }
    .cb-pv-gallery-main img.cb-pv-main-img-el.is-loaded {
        opacity: 1;
    }
    .cb-pv-thumbs {
        display: flex;
        gap: 10px;
        margin-top: 12px;
        overflow-x: auto;
        padding-bottom: 4px;
    }
    .cb-pv-thumb-item {
        width: 68px;
        height: 85px;
        border-radius: 8px;
        overflow: hidden;
        cursor: pointer;
        border: 2px solid transparent;
        opacity: 0.6;
        transition: opacity 0.2s, border-color 0.2s;
        flex-shrink: 0;
    }
    .cb-pv-thumb-item.active,
    .cb-pv-thumb-item:hover {
        opacity: 1;
        border-color: var(--cb-accent, #c9a84c);
    }
    .cb-pv-thumb-item img {
        width: 100%;
        height: 100%;
        object-fit: cover;
    }
    .cb-pv-details {
        display: flex;
        flex-direction: column;
        gap: 16px;
    }
    .cb-pv-title {
        font-size: 26px;
        font-weight: 600;
        color: #fff;
        line-height: 1.2;
        letter-spacing: -0.01em;
    }
    .cb-pv-category {
        font-size: 12px;
        text-transform: uppercase;
        letter-spacing: 0.1em;
        color: rgba(255,255,255,0.5);
    }
    .cb-pv-price-card {
        background: rgba(255, 255, 255, 0.03);
        border: 1px solid rgba(255, 255, 255, 0.08);
        border-radius: 10px;
        padding: 16px;
    }
    .cb-pv-price-cash {
        font-size: 24px;
        font-weight: 600;
        color: #a8f0c6;
    }
    .cb-pv-price-cash-label {
        font-size: 13px;
        color: rgba(255,255,255,0.7);
        font-weight: 400;
        margin-left: 6px;
    }
    .cb-pv-price-inst {
        font-size: 14px;
        font-weight: 700;
        color: var(--cb-accent, #c9a84c);
        margin-top: 4px;
    }
    .cb-pv-size-section {
        margin-top: 8px;
    }
    .cb-pv-size-label {
        display: flex;
        justify-content: space-between;
        align-items: center;
        font-size: 12px;
        font-weight: 700;
        color: #fff;
        margin-bottom: 10px;
    }
    .cb-pv-select-text {
        font-size: 11px;
        font-weight: 700;
        letter-spacing: 0.8px;
        color: rgba(255, 255, 255, 0.65);
        text-transform: uppercase;
    }
    .cb-pv-size-guide-btn {
        background: rgba(255, 255, 255, 0.06);
        border: 1px solid rgba(255, 255, 255, 0.18);
        color: #ffffff;
        font-size: 11px;
        font-weight: 700;
        letter-spacing: 0.5px;
        text-transform: uppercase;
        padding: 5px 14px;
        border-radius: 8px;
        cursor: pointer;
        transition: background-color 0.2s ease, border-color 0.2s ease, color 0.2s ease, opacity 0.2s ease;
        display: inline-flex; flex-shrink: 0;
        align-items: center;
        justify-content: center;
        box-shadow: none !important;
        backdrop-filter: none !important;
        -webkit-backdrop-filter: none !important;
    }
    .cb-pv-size-guide-btn:hover {
        background: rgba(255, 255, 255, 0.12);
        border-color: rgba(255, 255, 255, 0.35);
        color: #ffffff;
        transform: translateY(-1px);
        box-shadow: none !important;
    }
    .cb-pv-size-guide-btn:active {
        transform: translateY(0);
        box-shadow: none !important;
    }

    @media (max-width: 767px) {
        .cb-pv-size-section {
            margin-top: 4px;
        }
        .cb-pv-size-label {
            display: none !important;
        }
        .cb-pv-size-pills {
            display: flex !important;
            flex-wrap: nowrap !important;
            overflow-x: auto !important;
            -webkit-overflow-scrolling: touch;
            gap: 6px !important;
            width: 100%;
            scrollbar-width: none;
            padding-bottom: 2px;
        }
        .cb-pv-size-pills::-webkit-scrollbar {
            display: none;
        }
        .cb-pv-size-pill {
            flex: 1 1 0px !important;
            min-width: 0 !important;
            padding: 8px 4px !important;
            font-size: 13px !important;
            border-radius: 8px !important;
            white-space: nowrap;
        }

        /* Mobile CTA box: 1/4 Guia de talles + 3/4 Añadir al carrito */
        .cb-pv-m-interaction-panel .cb-pv-cta-box {
            display: flex !important;
            gap: 8px !important;
            width: 100% !important;
            align-items: stretch !important;
        }
        .cb-pv-m-interaction-panel .cb-pv-cta-box .cb-pv-size-guide-btn {
            flex: 1 1 25% !important;
            max-width: 28% !important;
            min-width: 0 !important;
            padding: 0 6px !important;
            font-size: 11px !important;
            font-weight: 700 !important;
            line-height: 1.1 !important;
            text-align: center !important;
            border-radius: 8px !important;
            background: rgba(255, 255, 255, 0.06) !important;
            border: 1px solid rgba(255, 255, 255, 0.18) !important;
            color: #ffffff !important;
            display: inline-flex !important;
            align-items: center !important;
            justify-content: center !important;
            white-space: normal !important;
            box-shadow: none !important;
            backdrop-filter: none !important;
            -webkit-backdrop-filter: none !important;
        }
        .cb-pv-m-interaction-panel .cb-pv-cta-box .cb-pv-add-cart-btn {
            flex: 3 3 75% !important;
            min-width: 0 !important;
        }
    }
    .cb-pv-size-pills {
        display: flex;
        flex-wrap: wrap;
        gap: 10px;
    }
    .cb-pv-size-pill {
        background: rgba(255, 255, 255, 0.06);
        border: 1px solid rgba(255, 255, 255, 0.15);
        color: #fff;
        padding: 10px 20px;
        border-radius: 24px;
        font-size: 14px;
        font-weight: 700;
        cursor: pointer;
        transition: background-color 0.2s ease, border-color 0.2s ease, color 0.2s ease;
        min-width: 48px;
        text-align: center;
    }
    .cb-pv-size-pill:hover,
    .cb-pv-size-pill.active {
        background: var(--cb-accent, #c9a84c);
        color: #000;
        border-color: var(--cb-accent, #c9a84c);
        transform: translateY(-1px);
    }
    .cb-pv-size-pill.disabled,
    .cb-pv-size-pill.out-of-stock {
        opacity: 0.35;
        text-decoration: line-through;
        cursor: not-allowed;
        pointer-events: none;
        border-color: rgba(255, 255, 255, 0.1) !important;
        background: rgba(255, 255, 255, 0.02) !important;
    }

    /* ─── Footer del Catálogo ───────────────────────────────────────────── */
    .cb-footer {
        background: #08080f;
        border-top: 1px solid rgba(255, 255, 255, 0.08);
        color: rgba(255, 255, 255, 0.7);
        padding: 40px 20px 60px;
        margin-top: 40px;
        font-size: 13px;
        text-align: center;
        width: 100%;
        box-sizing: border-box;
    }
    .cb-footer-container {
        max-width: 1100px;
        margin: 0 auto;
        display: flex;
        flex-direction: column;
        align-items: center;
        gap: 20px;
    }
    .cb-footer-badges {
        display: flex;
        flex-wrap: wrap;
        justify-content: center;
        gap: 14px;
    }
    .cb-footer-badge-item {
        display: flex;
        align-items: center;
        gap: 8px;
        background: rgba(255, 255, 255, 0.04);
        border: 1px solid rgba(255, 255, 255, 0.08);
        padding: 8px 16px;
        border-radius: 20px;
        font-size: 12px;
        color: #e0e0e0;
    }
    .cb-footer-badge-item svg {
        color: var(--cb-accent, #c9a84c);
        flex-shrink: 0;
    }
    .cb-footer-copy {
        font-size: 12px;
        color: rgba(255, 255, 255, 0.4);
        margin-top: 6px;
    }
    .cb-pv-sticky-bar {
        position: fixed;
        bottom: 0;
        right: 0;
        width: 100%;
        max-width: 960px;
        background: rgba(10, 10, 10, 0.85);
        backdrop-filter: blur(24px);
        -webkit-backdrop-filter: blur(24px);
        border-top: 1px solid rgba(255, 255, 255, 0.12);
        padding: 14px 24px;
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 16px;
        z-index: 101;
    }
    .cb-pv-add-cart-btn {
        flex: 1;
        background: var(--cb-accent, #c9a84c);
        color: #000;
        font-weight: 600;
        font-size: 15px;
        border: none;
        padding: 14px 24px;
        border-radius: 30px;
        cursor: pointer;
        text-transform: uppercase;
        letter-spacing: 0.03em;
        transition: transform 0.2s, background 0.2s, box-shadow 0.2s;
        box-shadow: 0 4px 20px rgba(201, 168, 76, 0.3);
    }
    .cb-pv-add-cart-btn:hover {
        background: #dfb853;
        transform: scale(1.02);
    }
    .cb-pv-second-scroll {
        margin-top: 48px;
        border-top: 1px solid rgba(255, 255, 255, 0.08);
        padding-top: 36px;
    }
    #cb-side-index-close {
        position: absolute;
        top: 16px;
        right: 16px;
        z-index: 100000;
        background: rgba(0, 0, 0, 0.75);
        border: 1px solid rgba(255, 255, 255, 0.2);
        color: #fff;
        width: 40px;
        height: 40px;
        border-radius: 50%;
        display: flex;
        align-items: center;
        justify-content: center;
        cursor: pointer;
        backdrop-filter: blur(8px);
        transition: background 0.2s ease, transform 0.2s ease;
        box-shadow: 0 4px 12px rgba(0,0,0,0.5);
    }
    #cb-side-index-close:hover {
        background: var(--cb-accent, #c9a84c);
        color: #000;
        transform: scale(1.08);
    }
    #cb-side-index-inner {
        width: 100%;
        height: 100%;
        flex: 1;
        overflow: hidden;
    }

    #cb-side-cart-inner {
        display: flex;
        flex-direction: column;
        height: 100%;
        width: 100%;
    }

    .cb-side-cart-header {
        padding: 20px 22px;
        display: flex;
        align-items: center;
        justify-content: space-between;
        border-bottom: 1px solid rgba(255, 255, 255, 0.08);
    }
    .cb-side-cart-title {
        display: flex;
        align-items: center;
        gap: 10px;
        font-size: 16px;
        font-weight: 700;
        color: #fff;
        letter-spacing: 0.02em;
    }
    .cb-side-cart-title svg {
        color: var(--cb-accent, #c9a84c);
    }
    .cb-side-cart-badge-count {
        background: var(--cb-accent, #c9a84c);
        color: #000;
        font-size: 11px;
        font-weight: 600;
        padding: 2px 8px;
        border-radius: 12px;
    }
    .cb-side-cart-close {
        background: none;
        border: none;
        color: rgba(255, 255, 255, 0.6);
        font-size: 28px;
        cursor: pointer;
        line-height: 1;
        padding: 8px 12px;
        border-radius: 8px;
        transition: color 0.2s, background 0.2s;
    }
    .cb-side-cart-close:hover {
        color: #fff;
        background: rgba(255, 255, 255, 0.1);
    }

    .cb-side-cart-body {
        flex: 1;
        overflow-y: auto;
        padding: 16px 20px;
    }

    .cb-side-cart-empty {
        height: 100%;
        display: flex;
        flex-direction: column;
        align-items: center;
        justify-content: center;
        text-align: center;
        padding: 40px 20px;
    }
    .cb-side-cart-empty-icon {
        margin-bottom: 16px;
    }
    .cb-side-cart-empty-title {
        font-size: 16px;
        font-weight: 600;
        color: #fff;
        margin: 0 0 6px;
    }
    .cb-side-cart-empty-subtitle {
        font-size: 13px;
        color: rgba(255, 255, 255, 0.5);
        margin: 0 0 20px;
    }
    .cb-side-cart-explore-btn {
        background: rgba(255, 255, 255, 0.08);
        border: 1px solid rgba(255, 255, 255, 0.15);
        color: #fff;
        padding: 10px 20px;
        border-radius: 8px;
        font-size: 13px;
        font-weight: 600;
        cursor: pointer;
        transition: background-color 0.2s ease, border-color 0.2s ease, color 0.2s ease;
    }
    .cb-side-cart-explore-btn:hover {
        background: var(--cb-accent, #c9a84c);
        color: #000;
        border-color: var(--cb-accent, #c9a84c);
    }

    .cb-side-cart-items {
        list-style: none;
        margin: 0;
        padding: 0;
        display: flex;
        flex-direction: column;
        gap: 16px;
    }
    .cb-side-cart-item {
        display: flex;
        gap: 14px;
        padding-bottom: 16px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.06);
    }
    .cb-side-cart-item-thumb {
        width: 64px;
        height: 76px;
        border-radius: 8px;
        overflow: hidden;
        background: rgba(255, 255, 255, 0.05);
        flex-shrink: 0;
    }
    .cb-side-cart-item-thumb img {
        width: 100%;
        height: 100%;
        object-fit: cover;
    }
    .cb-side-cart-item-details {
        flex: 1;
        display: flex;
        flex-direction: column;
        justify-content: space-between;
    }
    .cb-side-cart-item-header {
        display: flex;
        justify-content: space-between;
        align-items: flex-start;
        gap: 8px;
    }
    .cb-side-cart-item-name {
        margin: 0;
        font-size: 13px;
        font-weight: 600;
        color: #fff;
        line-height: 1.3;
    }
    .cb-side-cart-remove {
        background: none;
        border: none;
        color: rgba(255, 255, 255, 0.4);
        font-size: 18px;
        cursor: pointer;
        padding: 0 4px;
        line-height: 1;
        transition: color 0.2s;
    }
    .cb-side-cart-remove:hover {
        color: #ff5555;
    }
    .cb-side-cart-item-price {
        margin: 4px 0;
        display: flex;
        flex-direction: column;
        gap: 2px;
    }
    .cb-side-cart-cash-price {
        font-size: 14px;
        font-weight: 700;
        color: var(--cb-price, #a8f0c6);
        line-height: 1.2;
    }
    .cb-side-cart-card-price {
        font-size: 11px;
        color: rgba(255, 255, 255, 0.55);
        line-height: 1.2;
    }
    .cb-side-cart-item-actions {
        display: flex;
        align-items: flex-end;
        justify-content: space-between;
        margin-top: 6px;
    }
    .cb-side-cart-item-prices {
        display: flex;
        flex-direction: column;
        align-items: flex-end;
        text-align: right;
    }
    .cb-side-cart-card-subtotal {
        font-size: 11px;
        font-weight: 300;
        line-height: 1.2;
        white-space: nowrap;
        display: flex;
        align-items: center;
        gap: 4px;
    }
    .cb-side-cart-card-total {
        color: rgba(255, 255, 255, 0.45);
        font-weight: 300;
    }
    .cb-side-cart-inst-text {
        color: var(--cb-accent, #c9a84c);
        font-weight: 300;
    }
    .cb-side-cart-qty-control {
        display: flex;
        align-items: center;
        background: rgba(255, 255, 255, 0.07);
        border: 1px solid rgba(255, 255, 255, 0.12);
        border-radius: 6px;
        overflow: hidden;
    }
    .cb-cart-qty-btn {
        background: none;
        border: none;
        color: #fff;
        width: 34px;
        height: 32px;
        font-size: 16px;
        font-weight: 700;
        cursor: pointer;
        transition: background 0.15s;
    }
    .cb-cart-qty-btn:hover {
        background: rgba(255, 255, 255, 0.15);
    }
    .cb-cart-qty-val {
        padding: 0 10px;
        font-size: 13px;
        font-weight: 700;
        color: #fff;
    }
    .cb-side-cart-item-subtotal {
        font-size: 13.5px;
        font-weight: 700;
        color: var(--cb-price, #a8f0c6);
        line-height: 1.2;
    }

    .cb-side-cart-footer {
        padding: 18px 20px calc(18px + env(safe-area-inset-bottom, 0px));
        border-top: 1px solid rgba(255, 255, 255, 0.08);
        background: rgba(10, 10, 10, 0.4);
        backdrop-filter: blur(12px);
        -webkit-backdrop-filter: blur(12px);
        display: flex;
        flex-direction: column;
        gap: 12px;
    }
    .cb-side-cart-totals-block {
        display: flex;
        flex-direction: column;
        gap: 8px;
        background: rgba(255, 255, 255, 0.03);
        border: 1px solid rgba(255, 255, 255, 0.08);
        padding: 12px 14px;
        border-radius: 8px;
    }
    .cb-side-cart-total-row {
        display: flex;
        justify-content: space-between;
        align-items: center;
        font-size: 13px;
        color: rgba(255, 255, 255, 0.9);
    }
    .cb-side-cart-total-row--transfer .cb-total-label {
        color: var(--cb-price, #a8f0c6);
        font-weight: 600;
    }
    .cb-side-cart-total-row--transfer .cb-total-amount {
        font-size: 16px;
        font-weight: 600;
        color: var(--cb-price, #a8f0c6);
    }
    .cb-side-cart-total-row--card {
        border-top: 1px dashed rgba(255, 255, 255, 0.1);
        padding-top: 8px;
        align-items: flex-start;
    }
    .cb-side-cart-total-row--card .cb-total-label {
        color: #fff;
        font-weight: 500;
        font-size: 12.5px;
    }
    .cb-side-cart-total-row--card .cb-total-amount {
        display: flex;
        flex-direction: column;
        align-items: flex-end;
        text-align: right;
    }
    .cb-total-inst-breakdown {
        font-size: 13px;
        font-weight: 700;
        color: var(--cb-accent, #c9a84c);
    }
    .cb-total-card-sub {
        font-size: 11px;
        color: rgba(255, 255, 255, 0.55);
        margin-top: 2px;
    }
    .cb-side-cart-badge-promo {
        display: flex;
        align-items: center;
        gap: 6px;
        font-size: 11px;
        color: rgba(255, 255, 255, 0.75);
        background: rgba(255, 255, 255, 0.05);
        border: 1px solid rgba(255, 255, 255, 0.1);
        padding: 6px 10px;
        border-radius: 6px;
        box-shadow: none !important;
    }
    .cb-side-cart-badge-promo svg {
        color: rgba(255, 255, 255, 0.65);
        flex-shrink: 0;
    }
    .cb-side-cart-checkout-btn {
        background: var(--cb-accent, #c9a84c);
        color: #000;
        text-decoration: none;
        padding: 12px 18px;
        border-radius: 8px;
        font-size: 14px;
        font-weight: 700;
        display: flex;
        align-items: center;
        justify-content: center;
        gap: 8px;
        transition: transform 0.2s, box-shadow 0.2s, background 0.2s;
        box-shadow: 0 4px 16px rgba(201, 168, 76, 0.3);
    }
    .cb-side-cart-checkout-btn:hover {
        background: #dfbd5a;
        transform: translateY(-1px);
        box-shadow: 0 6px 20px rgba(201, 168, 76, 0.45);
    }
    .cb-side-cart-view-cart-link {
        color: rgba(255, 255, 255, 0.6);
        text-decoration: none;
        text-align: center;
        font-size: 12px;
        transition: color 0.2s;
    }
    .cb-side-cart-view-cart-link:hover {
        color: #fff;
        text-decoration: underline;
    }

    /* ─── Catálogo snap-scroll ───────────────────────────────────────────── */
    #cb-catalog {
        flex: 1;
        overflow-y: scroll;
        overflow-x: hidden !important;
        scroll-snap-type: y mandatory;
        scroll-behavior: smooth;
        -webkit-overflow-scrolling: touch;
        overscroll-behavior-y: contain;
        scrollbar-width: none;
        background: var(--cb-bg);
        opacity: 1;
        transition: opacity 0.25s ease;
        padding-bottom: max(60px, env(safe-area-inset-bottom, 30px));
        box-sizing: border-box;
    }
    #cb-catalog.cb-catalog-init {
        opacity: 0 !important;
        visibility: hidden !important;
    }
    #cb-catalog::-webkit-scrollbar { display: none; }

    /* ─── Filas (snap targets) ──────────────────────────────────────────── */
    .cb-row {
        scroll-snap-align: start;
        scroll-snap-stop: always;
        height: calc((100dvh - var(--cb-header-h) - env(safe-area-inset-bottom, 0px)) * var(--cb-peek-factor));
        max-height: calc((100dvh - var(--cb-header-h) - env(safe-area-inset-bottom, 0px)) * var(--cb-peek-factor));
        min-height: calc((100svh - var(--cb-header-h) - env(safe-area-inset-bottom, 0px)) * var(--cb-peek-factor));
        display: grid;
        grid-template-columns: repeat(var(--cb-cols-mb, 2), 1fr);
        grid-template-rows: repeat(var(--cb-rows-mb, 1), 1fr);
        /* Each card row inside the grid gets equal share of the row height */
        grid-auto-rows: 1fr;
        gap: var(--cb-gap);
        padding: var(--cb-gap);
        align-items: stretch;   /* Cards stretch to fill cell height */
        transition: transform 0.3s cubic-bezier(0.2, 0.9, 0.3, 1), opacity 0.3s ease;
        will-change: transform, opacity;
        box-sizing: border-box;
        overflow: visible;       /* Allow card shadows and info block to render without clipping */
    }
    .cb-row:last-of-type {
        margin-bottom: max(50px, env(safe-area-inset-bottom, 30px));
    }
    @media (min-width: 768px) {
        .cb-row {
            grid-template-columns: repeat(var(--cb-cols, 3), 1fr);
            grid-template-rows: repeat(var(--cb-rows-dt, 1), 1fr);
            height:     calc((100dvh - var(--cb-header-h)) * var(--cb-peek-factor));
            max-height: calc((100dvh - var(--cb-header-h)) * var(--cb-peek-factor));
            min-height: calc((100vh  - var(--cb-header-h)) * var(--cb-peek-factor));
        }
    }

    /* ─── Cards: base ────────────────────────────────────────────────────── */
    .cb-card {
        border-radius: var(--cb-radius);
        overflow: hidden;
        background: var(--cb-card-bg);
        display: flex;
        flex-direction: column;
        position: relative;
        will-change: transform;
        min-height: 0;
        height: 100%;
        transition: transform 0.3s cubic-bezier(0.25, 1, 0.5, 1),
                    box-shadow 0.3s cubic-bezier(0.25, 1, 0.5, 1),
                    border-color 0.3s ease;
    }

    /* Hover Effect Variants — Strictly on :hover (mouse interaction), not on auto-gallery */
    .cb-hover-lift_shadow.cb-card:hover {
        transform: translateY(-5px) scale(1.015);
        box-shadow: 0 16px 36px rgba(0, 0, 0, 0.55), 0 0 1px rgba(255, 255, 255, 0.15);
        z-index: 5;
    }

    .cb-hover-scale_image.cb-card:hover .cb-card__image--primary {
        transform: scale(1.08);
    }

    .cb-hover-glow.cb-card:hover {
        box-shadow: 0 0 0 2px var(--cb-initial-title-color, #FFD700), 0 0 32px var(--cb-initial-title-color, #FFD700), 0 12px 36px rgba(0, 0, 0, 0.7);
        transform: translateY(-4px) scale(1.01);
        z-index: 5;
    }
    .cb-hover-glow.cb-card:hover .cb-card__name,
    .cb-hover-border_beam.cb-card:hover .cb-card__name {
        color: var(--cb-initial-title-color, #FFD700);
        text-shadow: 0 0 16px var(--cb-initial-title-color, #FFD700), 0 2px 10px rgba(0, 0, 0, 0.85);
    }

    /* Hover Effect: Border Beam & Glow (Línea de luz que recorre bordes) */
    .cb-hover-border_beam.cb-card {
        position: relative;
    }
    .cb-hover-border_beam.cb-card::before {
        content: '';
        position: absolute;
        top: -50%;
        left: -50%;
        width: 200%;
        height: 200%;
        background: conic-gradient(transparent 70%, var(--cb-accent) 92%, #ffffff 100%);
        opacity: 0;
        transition: opacity 0.35s ease;
        pointer-events: none;
        z-index: 10;
        transform-origin: center center;
    }
    .cb-hover-border_beam.cb-card:hover {
        box-shadow: 0 0 0 1px var(--cb-accent), 0 0 24px rgba(201, 168, 76, 0.4), 0 12px 36px rgba(0, 0, 0, 0.6);
        transform: translateY(-4px) scale(1.01);
        z-index: 5;
    }
    .cb-hover-border_beam.cb-card:hover::before {
        opacity: 1;
        animation: cb-beam-spin 3s linear infinite;
    }
    @keyframes cb-beam-spin {
        100% { transform: rotate(360deg); }
    }

    .cb-card__link {
        display: flex;
        flex-direction: column;
        flex: 1 1 0;
        min-height: 0;
        text-decoration: none;
        color: inherit;
        overflow: hidden;
    }

    /*
     * Image wrap: maintains the configured aspect ratio (default 4:5 portrait).
     * max-height: 100% → can't overflow the card.
     * width: auto      → derives width FROM height, so the portrait box is always fully visible.
     * margin: 0 auto   → centers horizontally inside the card if narrower than card width.
     *
     * This means: in a landscape cell (wider than tall), the image box becomes narrower
     * than the card width, showing the FULL jacket instead of cropping it.
     */
    .cb-card__image-wrap {
        position: relative;
        flex: 1 1 0;
        min-height: 0;
        /* Derive width from height and aspect ratio — this is the KEY fix */
        aspect-ratio: var(--cb-img-ratio, 4/5);
        max-height: calc(100% - 66px);
        max-width: 100%;
        width: auto;
        align-self: center;
        overflow: hidden;
        background: var(--cb-img-bg);
    }

    .cb-card__image {
        position: absolute;
        inset: 0;
        width: 100%;
        height: 100%;
        /* Within the correctly-sized 4:5 box, cover fills it without cropping the jacket */
        object-fit: var(--cb-img-fit, cover);
        object-position: center center;
        display: block;
        transition: transform 0.4s cubic-bezier(0.25, 0.46, 0.45, 0.94),
                    opacity 0.4s ease,
                    filter 0.4s cubic-bezier(0.25, 0.46, 0.45, 0.94);
    }

    .cb-card__image--primary {
        position: absolute;
        inset: 0;
        z-index: 1;
    }
    .cb-card__image--primary:not(.is-loaded) {
        filter: blur(14px);
        opacity: 0.35;
        transform: scale(1.04) translateZ(0);
        will-change: filter, opacity, transform;
    }
    .cb-card__image--primary.is-loaded {
        filter: blur(0px);
        opacity: 1;
        transform: scale(1) translateZ(0);
    }

    /* ── Video / Slide de catálogo (modo video_slide) ───────────────────── */
    .cb-card__video {
        position: absolute; inset: 0; z-index: 3;
        width: 100%; height: 100%;
        object-fit: var(--cb-img-fit, cover);
        opacity: 0; pointer-events: none;
        transition: opacity 0.35s ease;
    }
    .cb-card__video.is-shown { opacity: 1; }
    .cb-card--browsing .cb-card__video { opacity: 0 !important; }
    .cb-card__slider {
        position: absolute; inset: 0; z-index: 3;
        display: flex; opacity: 0; pointer-events: none;
        transition: opacity 0.2s ease, transform 0.35s cubic-bezier(0.3, 0.7, 0.2, 1);
        will-change: transform;
    }
    .cb-card__slider img {
        flex: 0 0 100%; width: 100%; height: 100%;
        object-fit: var(--cb-img-fit, cover); display: block;
    }
    .cb-card--browsing .cb-card__slider { opacity: 1; }
    /* Ficha de producto */
    .cb-pv-gallery-main video.cb-pv-video {
        position: absolute; inset: 0; z-index: 3; width: 100%; height: 100%;
        object-fit: contain; opacity: 0; pointer-events: none;
        transition: opacity 0.35s ease; background: transparent;
    }
    .cb-pv-gallery-main video.cb-pv-video.is-shown { opacity: 1; }
    .cb-pv-gallery-main.cb-pv-browsing video.cb-pv-video { opacity: 0 !important; }
    .cb-pv-gallery-main .cb-pv-slider {
        position: absolute; inset: 0; z-index: 3;
        display: flex; opacity: 0; pointer-events: none;
        transition: opacity 0.2s ease, transform 0.35s cubic-bezier(0.3, 0.7, 0.2, 1);
        will-change: transform;
    }
    .cb-pv-gallery-main .cb-pv-slider img {
        flex: 0 0 100%; width: 100%; height: 100%;
        max-width: 100%; max-height: 100%;
        object-fit: contain; display: block;
    }
    .cb-pv-gallery-main.cb-pv-browsing .cb-pv-slider { opacity: 1; }
    .cb-pv-thumb-video { position: relative; }
    .cb-pv-thumb-video .cb-pv-play {
        position: absolute; inset: 0; display: flex; align-items: center; justify-content: center;
        color: #fff; font-size: 16px; text-shadow: 0 1px 6px rgba(0,0,0,0.7); pointer-events: none;
    }
    @media (prefers-reduced-motion: reduce) {
        .cb-card__video, .cb-pv-gallery-main video.cb-pv-video { display: none; }
    }
    .cb-card__image--secondary {
        position: absolute;
        inset: 0;
        z-index: 2;
        opacity: 0;
        pointer-events: none;
    }
    .cb-card__image--secondary:not(.is-loaded) {
        filter: blur(14px);
    }
    .cb-card__image--secondary.is-loaded {
        filter: blur(0px);
    }

    /* Galería Dots */
    .cb-card__gallery-dots {
        position: absolute;
        bottom: 6px;
        left: 50%;
        transform: translateX(-50%);
        display: flex;
        gap: 4px;
        z-index: 3;
        pointer-events: none;
        <?php if (empty($cb_opts['catalogo_beta_show_gallery_dots'])): ?>
        display: none !important;
        <?php endif; ?>
    }
    .cb-gallery-dot {
        width: 5px;
        height: 5px;
        border-radius: 50%;
        background: rgba(255,255,255,0.4);
        transition: background 0.2s, transform 0.2s;
    }
    .cb-gallery-dot.active {
        background: #fff;
        transform: scale(1.3);
    }
    .cb-card.cb-card--active-mobile .cb-gallery-dot:first-child,
    .cb-card:hover .cb-gallery-dot:first-child {
        background: rgba(255,255,255,0.4);
        transform: scale(1);
    }
    .cb-card.cb-card--active-mobile .cb-gallery-dot:nth-child(2),
    .cb-card:hover .cb-gallery-dot:nth-child(2) {
        background: #fff;
        transform: scale(1.3);
    }

    /* Transiciones 2da Foto */
    /* Crossfade */
    .cb-gal-crossfade.cb-card:hover .cb-card__image--secondary,
    .cb-gal-crossfade.cb-card.cb-card--active-mobile .cb-card__image--secondary {
        opacity: 1;
        transform: scale(1.02);
    }
    /* Slide */
    .cb-gal-slide .cb-card__image--secondary {
        opacity: 1;
        transform: translateX(100%);
    }
    .cb-gal-slide.cb-card:hover .cb-card__image--secondary,
    .cb-gal-slide.cb-card.cb-card--active-mobile .cb-card__image--secondary {
        transform: translateX(0);
    }
    /* Zoom */
    .cb-gal-zoom .cb-card__image--secondary {
        transform: scale(1.15);
        opacity: 0;
    }
    .cb-gal-zoom.cb-card:hover .cb-card__image--primary,
    .cb-gal-zoom.cb-card.cb-card--active-mobile .cb-card__image--primary {
        transform: scale(0.92);
        opacity: 0.3;
    }
    .cb-gal-zoom.cb-card:hover .cb-card__image--secondary,
    .cb-gal-zoom.cb-card.cb-card--active-mobile .cb-card__image--secondary {
        opacity: 1;
        transform: scale(1);
    }

    /* Info bar: fixed height at bottom, does NOT compete with image */
    .cb-card__info {
        flex: 0 0 auto;
        min-height: 66px;
        box-sizing: border-box;
        padding: <?php echo $compact_sp ? '6px 8px 8px' : '10px 12px 12px'; ?>;
        display: flex;
        flex-direction: column;
        justify-content: flex-end;
        text-align: var(--cb-text-align);
        background: linear-gradient(to bottom, transparent 0%, var(--cb-card-bg) 100%);
        width: 100%;
    }

    .cb-card__name {
        font-size: var(--cb-final-title-fs, calc(var(--cb-fs-title) + 2px));
        font-weight: var(--cb-fw-title, 700);
        color: var(--cb-final-title-color, var(--cb-text));
        line-height: 1.25;
        margin-bottom: 5px;
        letter-spacing: -0.01em;
        text-transform: uppercase;
        transition: color 0.3s ease, text-shadow 0.3s ease, transform 0.3s ease;
    }

    /* ─── Price Block — animación "label merge" ──────────────────────────── */
    .cb-price-block {
        display: flex;
        flex-direction: column;
        gap: 3px;
        margin-bottom: 0;
    }

    /* Fila del precio: precio + etiqueta "en Transferencia" */
    /* Fila del precio: precio + etiqueta "en Transferencia" */
    .cb-price-row {
        display: flex;
        align-items: baseline;
        justify-content: var(--cb-price-justify, flex-start);
        gap: 0;
        overflow: hidden;
        position: relative;
        width: 100%;
    }

    .cb-price-amount {
        font-size: var(--cb-fs-price);
        font-weight: 700;
        color: var(--cb-price);
        letter-spacing: -0.02em;
        line-height: 1;
        position: relative;
        z-index: 2;
        transition: font-size 0.45s cubic-bezier(0.34, 1.56, 0.64, 1),
                    letter-spacing 0.45s ease;
    }

    .cb-price-amount--empty { opacity: 0.4; }

    /*
     * Etiqueta "en Transferencia":
     * Estado expandido (default): visible a la derecha del precio
     * Estado mergeado (.cb-price-merged): se mueve detrás del número, se achica y desvanece
     */
    .cb-price-label {
        font-size: 0.84em;
        font-weight: 550;
        color: rgba(255, 255, 255, 0.92);
        margin-left: 5px;
        max-width: 200px;
        white-space: nowrap;
        position: relative;
        z-index: 1;
        opacity: 1;
        transform: translateX(0) scale(1);
        transform-origin: left center;
        transition: opacity 0.4s ease,
                    max-width 0.45s cubic-bezier(0.34, 1.56, 0.64, 1),
                    transform 0.45s cubic-bezier(0.34, 1.56, 0.64, 1),
                    margin-left 0.45s ease,
                    font-size 0.45s ease;
    }

    /* Estado mergeado: el label se encoge detrás del precio */
    .cb-price-merged .cb-price-label {
        opacity: 0;
        max-width: 0px;
        transform: translateX(-100%) scale(0.4);
        margin-left: 0px;
        font-size: 0.3em;
        pointer-events: none;
    }
    /* El precio se hace un poco más grande cuando el label se fusiona */
    .cb-price-merged .cb-price-amount {
        letter-spacing: -0.03em;
    }

    /* Fila de cuotas: texto + total entre paréntesis */
    .cb-inst-row {
        display: flex;
        align-items: baseline;
        justify-content: var(--cb-price-justify, flex-start);
        gap: 0;
        overflow: hidden;
        position: relative;
        width: 100%;
    }

    .cb-inst-text {
        font-size: 12px;
        color: var(--cb-installment);
        font-weight: 600;
        line-height: 1.2;
        opacity: 0.95;
        position: relative;
        z-index: 2;
        transition: font-size 0.45s ease;
    }

    /*
     * Total de cuotas "($xxx.xxx)":
     * Estado expandido: visible a la derecha del texto cuotas
     * Estado mergeado: se mueve detrás y desaparece
     */
    .cb-inst-total {
        font-size: 11.5px;
        font-weight: 500;
        color: rgba(255, 255, 255, 0.78);
        font-style: italic;
        margin-left: 4px;
        max-width: 180px;
        white-space: nowrap;
        position: relative;
        z-index: 1;
        opacity: 1;
        transform: translateX(0) scale(1);
        transform-origin: left center;
        transition: opacity 0.4s ease,
                    max-width 0.45s cubic-bezier(0.34, 1.56, 0.64, 1),
                    transform 0.45s cubic-bezier(0.34, 1.56, 0.64, 1),
                    margin-left 0.45s ease;
    }
    .cb-inst-total--subtle { font-style: normal; color: rgba(255,255,255,0.55); }

    .cb-price-merged .cb-inst-total {
        opacity: 0;
        max-width: 0px;
        transform: translateX(-100%) scale(0.4);
        margin-left: 0px;
        pointer-events: none;
    }

    /* Hover en computadora: fuerza despliegue visual al pasar el cursor */
    @media (hover: hover) {
        .cb-price-block:hover .cb-price-label,
        .cb-price-block:hover .cb-inst-total {
            opacity: 1 !important;
            max-width: 220px !important;
            transform: translateX(0) scale(1) !important;
            pointer-events: auto !important;
        }
        .cb-price-block:hover .cb-price-amount {
            letter-spacing: normal !important;
        }
    }

    /* Punteros de precisión (mouse PC): fuerza siempre bloqueo y retención estricta fila por fila */
    @media (pointer: fine) {
        .cb-row {
            scroll-snap-stop: always !important;
            scroll-snap-align: start !important;
        }
    }

    /* Compat: antiguas clases por si quedara algo en el DOM */
    .cb-card__price--noprice { opacity: 0.4; }

    /* ─── Variante: MINIMAL ──────────────────────────────────────────────── */
    .cb-design-minimal .cb-card {
        box-shadow: 0 1px 8px rgba(0,0,0,0.25);
    }

    .cb-design-minimal .cb-card__name {
        font-weight: var(--cb-fw-title, 700);
        text-transform: uppercase;
        letter-spacing: 0.02em;
        font-size: var(--cb-final-title-fs, calc(var(--cb-fs-title) + 2px));
    }

    .cb-design-minimal .cb-card__info {
        background: var(--cb-card-bg);
    }

    /* ─── Variante: EDITORIAL ────────────────────────────────────────────── */
    .cb-design-editorial .cb-card {
        position: relative;
        box-shadow: 0 4px 24px rgba(0,0,0,0.4);
    }

    .cb-design-editorial .cb-card__image-wrap::after {
        content: '';
        position: absolute;
        inset: 0;
        background: linear-gradient(to bottom, transparent 40%, rgba(0,0,0,0.82) 100%);
        pointer-events: none;
    }

    .cb-design-editorial .cb-card__info {
        position: absolute;
        bottom: 0;
        left: 0;
        right: 0;
        padding: 10px 12px 12px;
        background: transparent;
        z-index: 2;
    }

    .cb-design-editorial .cb-card__name {
        font-weight: var(--cb-fw-title, 700);
        letter-spacing: 0.04em;
        font-size: var(--cb-final-title-fs, calc(var(--cb-fs-title) + 2px));
        text-shadow: 0 1px 3px rgba(0,0,0,0.5);
    }

    .cb-design-editorial .cb-price-amount {
        font-weight: 600;
        font-size: calc(var(--cb-fs-price) + 1px);
        text-shadow: 0 1px 4px rgba(0,0,0,0.5);
    }

    /* Badge de cuotas superpuesto en editorial */
    .cb-card__installment-badge {
        position: absolute;
        top: 10px;
        right: 10px;
        background: var(--cb-accent);
        color: #000;
        font-size: 10px;
        font-weight: 700;
        padding: 3px 8px;
        border-radius: 12px;
        z-index: 3;
        letter-spacing: 0.02em;
    }

    /* Card grande en editorial (feature card) */
    .cb-design-editorial .cb-card--feature {
        grid-column: span 2;
    }

    .cb-design-editorial .cb-card--feature .cb-card__name {
        font-size: calc(var(--cb-fs-title) + 3px);
    }

    /* ─── Variante: BRUTALIST ────────────────────────────────────────────── */
    .cb-design-brutalist .cb-card {
        border: 1px solid rgba(255,255,255,0.08);
        border-radius: calc(var(--cb-radius) * 0.6);
        transition: border-color 0.15s, transform 0.2s cubic-bezier(0.34, 1.56, 0.64, 1);
    }

    .cb-design-brutalist .cb-card:hover {
        border-color: var(--cb-accent);
    }

    .cb-design-brutalist .cb-card__image-wrap {
        position: relative;
    }

    /* Badge de precio dentro de la imagen (brutalist) */
    .cb-card__price-badge {
        position: absolute;
        bottom: 8px;
        left: 8px;
        background: rgba(0,0,0,0.72);
        backdrop-filter: blur(8px);
        -webkit-backdrop-filter: blur(8px);
        border: 1px solid rgba(255,255,255,0.12);
        border-radius: 6px;
        padding: 4px 8px;
        z-index: 2;
    }

    .cb-card__price-badge-cash {
        font-size: calc(var(--cb-fs-price) - 2px);
        font-weight: 600;
        color: var(--cb-price);
        letter-spacing: -0.02em;
    }

    .cb-design-brutalist .cb-card__info {
        background: color-mix(in srgb, var(--cb-card-bg), #000 20%);
        padding: 8px 10px 10px;
        border-top: 1px solid rgba(255,255,255,0.05);
    }

    .cb-design-brutalist .cb-card__name {
        font-weight: var(--cb-fw-title, 800);
        text-transform: uppercase;
        font-size: var(--cb-final-title-fs, calc(var(--cb-fs-title) + 2px));
        letter-spacing: 0.03em;
    }

    /* Línea cuotas inline (brutalist) */
    .cb-card__installment-line {
        display: flex;
        align-items: center;
        gap: 4px;
        margin-top: 2px;
    }

    .cb-card__installment-count {
        font-size: 11px;
        font-weight: 700;
        color: var(--cb-installment);
    }

    .cb-card__installment-sep {
        color: rgba(255,255,255,0.25);
        font-size: 11px;
    }

    .cb-card__installment-line .cb-card__installment {
        font-size: 11px;
        color: var(--cb-installment);
        font-weight: 600;
    }

    /* ─── Loading state ──────────────────────────────────────────────────── */
    @keyframes cb-shimmer {
        0%   { background-position: -200% center; }
        100% { background-position:  200% center; }
    }

    .cb-card--loading .cb-card__image {
        background: linear-gradient(90deg, #1a1a2e 25%, #2d2d44 50%, #1a1a2e 75%);
        background-size: 200% 100%;
        animation: cb-shimmer 1.5s infinite linear;
    }

    /* ─── Loader more / spinner ──────────────────────────────────────────── */
    #cb-loader {
        display: flex;
        align-items: center;
        justify-content: center;
        padding: 24px;
        color: rgba(255,255,255,0.3);
        font-size: 13px;
        gap: 8px;
    }

    @keyframes cb-spin {
        to { transform: rotate(360deg); }
    }

    .cb-spinner {
        width: 18px;
        height: 18px;
        border: 2px solid rgba(255,255,255,0.1);
        border-top-color: var(--cb-accent);
        border-radius: 50%;
        animation: cb-spin 0.7s linear infinite;
        display: none;
    }

    .cb-spinner.visible { display: block; }

    /* ─── Indicador de posición (dots) ──────────────────────────────────── */
    #cb-progress {
        position: fixed;
        right: 10px;
        top: 50%;
        transform: translateY(-50%);
        display: flex;
        flex-direction: column;
        gap: 6px;
        z-index: 200;
        pointer-events: none;
    }

    .cb-dot {
        width: 4px;
        height: 4px;
        border-radius: 50%;
        background: rgba(255,255,255,0.2);
        transition: background 0.2s, transform 0.2s;
    }

    .cb-dot.active {
        background: var(--cb-accent);
        transform: scale(1.6);
    }

    /* ─── Toast ──────────────────────────────────────────────────────────── */
    #cb-toast {
        position: fixed;
        bottom: 24px;
        left: 50%;
        transform: translateX(-50%) translateY(20px);
        background: rgba(30,30,30,0.9);
        backdrop-filter: blur(12px);
        color: #fff;
        font-size: 12px;
        padding: 8px 18px;
        border-radius: 20px;
        opacity: 0;
        pointer-events: none;
        transition: opacity 0.2s, transform 0.2s;
        white-space: nowrap;
        z-index: 500;
    }

    #cb-toast.show {
        opacity: 1;
        transform: translateX(-50%) translateY(0);
    }

    /* ─── Animación de entrada de cards y textos ───────────────────────── */
    @keyframes cb-card-in {
        from { opacity: 0; transform: translateY(12px); }
        to   { opacity: 1; transform: translateY(0); }
    }

    .cb-card {
        animation: cb-card-in 0.3s cubic-bezier(0.25, 0.46, 0.45, 0.94) both;
    }

    /* ─── Animaciones de Título de Productos & Precios ─────────── */

    /* Precio siempre se muestra al activar la fila */
    .cb-card .cb-price-block {
        opacity: 0;
        transform: translateY(6px);
        transition: opacity 0.4s cubic-bezier(0.16, 1, 0.3, 1),
                    transform 0.4s cubic-bezier(0.16, 1, 0.3, 1);
    }
    .cb-row--active .cb-card .cb-price-block,
    .cb-row.snapped .cb-card .cb-price-block {
        opacity: 1;
        transform: translateY(0);
        transition-delay: 0.18s;
    }

    /* ─── 1. Slide & Fade — entrada suave desde abajo ─── */
    .cb-anim-slide_fade .cb-card__name {
        opacity: 0;
        transform: translateY(14px);
        transition: opacity 0.5s cubic-bezier(0.16, 1, 0.3, 1),
                    transform 0.5s cubic-bezier(0.16, 1, 0.3, 1);
        transition-delay: 0.05s;
    }
    .cb-row--active .cb-anim-slide_fade .cb-card__name,
    .cb-row.snapped .cb-anim-slide_fade .cb-card__name {
        opacity: 1;
        transform: translateY(0);
    }

    /* ─── 2. Blur-In — materialización por desenfoque ─── */
    .cb-anim-blur_in .cb-card__name {
        opacity: 0;
        filter: blur(10px);
        transform: scale(0.94);
        transition: opacity 0.55s ease,
                    filter 0.55s ease,
                    transform 0.55s ease;
        transition-delay: 0.05s;
    }
    .cb-row--active .cb-anim-blur_in .cb-card__name,
    .cb-row.snapped .cb-anim-blur_in .cb-card__name {
        opacity: 1;
        filter: blur(0);
        transform: scale(1);
    }

    /* ─── 3. Mask Reveal — cortina que sube desde abajo ─── */
    .cb-anim-mask_reveal .cb-card__name {
        clip-path: inset(0 0 100% 0);
        transform: translateY(8px);
        transition: clip-path 0.5s cubic-bezier(0.25, 1, 0.5, 1),
                    transform 0.5s cubic-bezier(0.25, 1, 0.5, 1);
        transition-delay: 0.05s;
    }
    .cb-row--active .cb-anim-mask_reveal .cb-card__name,
    .cb-row.snapped .cb-anim-mask_reveal .cb-card__name {
        clip-path: inset(0 0 0% 0);
        transform: translateY(0);
    }

    /* ─── 4. Gold Flash — aparece con destello dorado y se asienta ─── */
    @keyframes cb-anim-gold-flash {
        0%   { opacity: 0; transform: scale(0.94) translateY(4px); color: transparent; text-shadow: none; }
        20%  { opacity: 1; transform: scale(1.04) translateY(0);   color: var(--cb-accent, #ffd700);
                text-shadow: 0 0 20px var(--cb-accent, #ffd700), 0 0 40px rgba(255,215,0,0.4); }
        60%  { opacity: 1; transform: scale(1.01) translateY(0);   color: var(--cb-accent, #ffd700);
                text-shadow: 0 0 10px rgba(255,215,0,0.3); }
        100% { opacity: 1; transform: scale(1) translateY(0);
                color: var(--cb-final-title-color, var(--cb-text, #fff)); text-shadow: none; }
    }
    .cb-anim-price_unfold .cb-card__name {
        opacity: 0;
        transform: scale(0.94) translateY(4px);
    }
    .cb-row--active .cb-anim-price_unfold .cb-card__name,
    .cb-row.snapped .cb-anim-price_unfold .cb-card__name {
        animation: cb-anim-gold-flash var(--cb-title-anim-dur, 0.9s) cubic-bezier(0.16, 1, 0.3, 1) forwards;
    }

    /* ─── 5. Spring Bounce — pop elástico desde escala 0 ─── */
    @keyframes cb-anim-spring-bounce {
        0%   { opacity: 0; transform: scale(0.45) translateY(10px); }
        55%  { opacity: 1; transform: scale(1.08) translateY(-2px); }
        75%  { transform: scale(0.97) translateY(1px); }
        90%  { transform: scale(1.02) translateY(0); }
        100% { opacity: 1; transform: scale(1) translateY(0); }
    }
    .cb-anim-elastic_pop .cb-card__name {
        opacity: 0;
        transform: scale(0.45) translateY(10px);
    }
    .cb-row--active .cb-anim-elastic_pop .cb-card__name,
    .cb-row.snapped .cb-anim-elastic_pop .cb-card__name {
        animation: cb-anim-spring-bounce var(--cb-title-anim-dur, 0.8s) cubic-bezier(0.34, 1.56, 0.64, 1) forwards;
    }

    /* ─── 6. Typewriter Neón — revelado letra a letra con glow ─── */
    @keyframes cb-anim-typewriter {
        0%  { clip-path: inset(0 100% 0 0); opacity: 0; }
        8%  { opacity: 1; }
        80% { clip-path: inset(0 0% 0 0); text-shadow: 0 0 14px var(--cb-accent, #00e5ff), 0 0 4px #fff; }
        100%{ clip-path: inset(0 0% 0 0); opacity: 1; text-shadow: none;
              color: var(--cb-final-title-color, var(--cb-text, #fff)); }
    }
    .cb-anim-typewriter_glow .cb-card__name {
        opacity: 0;
        clip-path: inset(0 100% 0 0);
        white-space: nowrap;
        overflow: hidden;
    }
    .cb-row--active .cb-anim-typewriter_glow .cb-card__name,
    .cb-row.snapped .cb-anim-typewriter_glow .cb-card__name {
        animation: cb-anim-typewriter var(--cb-title-anim-dur, 0.9s) steps(28, end) forwards;
    }

    /* ─── 7. Flip 3D — rotación en eje X desde perspectiva ─── */
    @keyframes cb-anim-flip-3d {
        0%   { opacity: 0; transform: perspective(500px) rotateX(-80deg) translateY(8px); }
        60%  { opacity: 1; transform: perspective(500px) rotateX(10deg) translateY(-2px); }
        80%  { transform: perspective(500px) rotateX(-3deg) translateY(0); }
        100% { opacity: 1; transform: perspective(500px) rotateX(0deg) translateY(0); }
    }
    .cb-anim-flip_3d .cb-card__name {
        opacity: 0;
        transform: perspective(500px) rotateX(-80deg) translateY(8px);
        transform-origin: top center;
    }
    .cb-row--active .cb-anim-flip_3d .cb-card__name,
    .cb-row.snapped .cb-anim-flip_3d .cb-card__name {
        animation: cb-anim-flip-3d var(--cb-title-anim-dur, 0.8s) cubic-bezier(0.16, 1, 0.3, 1) forwards;
    }

    /* ─── 8. Shimmer — rayo de luz dorado cruzando la tipografía ─── */
    /*
     * Técnica: background-clip:text con gradiente de posición animada.
     * El gradiente tiene una zona muy estrecha de luz intensa (5% de ancho)
     * que viaja de -100% a 200% → efecto de destello puro sobre los glifos.
     * Al 100% se resetea background-clip para devolver el color normal.
     */
    @keyframes cb-anim-shimmer-appear {
        0%   {
            opacity: 0;
            transform: translateY(6px);
        }
        18%  {
            opacity: 1;
            transform: translateY(0);
        }
        100% {
            opacity: 1;
            transform: translateY(0);
        }
    }
    @keyframes cb-anim-shimmer-beam {
        0%   { background-position: -120% center; }
        100% { background-position: 220% center; }
    }

    .cb-anim-shine_sweep .cb-card__name {
        opacity: 0;
        transform: translateY(6px);
        /* Gradiente: color base a izquierda/derecha, zona central blanca muy estrecha */
        background: linear-gradient(
            90deg,
            var(--cb-final-title-color, #fff) 0%,
            var(--cb-final-title-color, #fff) 40%,
            rgba(255,255,255,0.15)  43%,
            rgba(255,255,255,0.85)  46%,
            #fff                   48%,
            var(--cb-accent, #ffd700) 50%,
            #fff                   52%,
            rgba(255,255,255,0.85)  54%,
            rgba(255,255,255,0.15)  57%,
            var(--cb-final-title-color, #fff) 60%,
            var(--cb-final-title-color, #fff) 100%
        );
        background-size: 300% 100%;
        background-position: -120% center;
        -webkit-background-clip: text;
        background-clip: text;
        -webkit-text-fill-color: transparent;
        color: var(--cb-final-title-color, #fff);
        display: block;
    }
    .cb-row--active .cb-anim-shine_sweep .cb-card__name,
    .cb-row.snapped .cb-anim-shine_sweep .cb-card__name {
        /* Dos animaciones simultáneas: fade-in + beam sweep */
        animation:
            cb-anim-shimmer-appear var(--cb-title-anim-dur, 1.0s) cubic-bezier(0.16, 1, 0.3, 1) forwards,
            cb-anim-shimmer-beam   var(--cb-title-anim-dur, 1.0s) 0.18s cubic-bezier(0.4, 0, 0.2, 1) forwards;
    }

    /* ─── 9. Title Overlay Drop — el título cae desde arriba sobre la foto ─── */
    @keyframes cb-anim-overlay-drop {
        0%, 38% {
            font-size: var(--cb-overlay-title-fs, calc(var(--cb-fs-title) + 6px));
            font-weight: 600;
            letter-spacing: 0.04em;
            transform: translateY(-50px) scale(1.14);
            color: var(--cb-initial-title-color, #FFD700);
            text-shadow: 0 0 22px var(--cb-initial-title-color, #FFD700),
                         0 2px 12px rgba(0, 0, 0, 0.9);
        }
        100% {
            font-size: var(--cb-final-title-fs, var(--cb-fs-title));
            font-weight: var(--cb-fw-title, 700);
            letter-spacing: 0;
            transform: translateY(0) scale(1);
            color: var(--cb-final-title-color, #fff);
            text-shadow: none;
        }
    }
    .cb-anim-title_overlay .cb-card__name {
        position: relative;
        font-size: var(--cb-overlay-title-fs, calc(var(--cb-fs-title) + 6px));
        font-weight: 600;
        letter-spacing: 0.04em;
        transform: translateY(-50px) scale(1.14);
        color: var(--cb-initial-title-color, #FFD700);
        text-shadow: 0 0 22px var(--cb-initial-title-color, #FFD700),
                     0 2px 12px rgba(0, 0, 0, 0.9);
        z-index: 25;
        width: 100%;
    }
    .cb-row--active .cb-anim-title_overlay .cb-card__name,
    .cb-row.snapped .cb-anim-title_overlay .cb-card__name {
        animation: cb-anim-overlay-drop var(--cb-title-anim-dur, 1.2s) cubic-bezier(0.16, 1, 0.3, 1) forwards;
    }

    /* ─── 10. Sin Animación (Estático) ─── */
    .cb-anim-none .cb-card__name {
        opacity: 1 !important;
        transform: none !important;
        transition: none !important;
        animation: none !important;
        -webkit-text-fill-color: currentColor !important;
        background: none !important;
        background-clip: unset !important;
        -webkit-background-clip: unset !important;
    }
    .cb-anim-none .cb-price-block {
        opacity: 1 !important;
        transform: none !important;
        transition: none !important;
    }


    /* Flecha Indicadora de Scroll Vertical */
    .cb-scroll-indicator {
        position: fixed;
        bottom: 20px;
        left: 50%;
        transform: translateX(-50%);
        z-index: 99960;
        cursor: pointer;
        display: flex;
        align-items: center;
        gap: 6px;
        padding: 8px 14px;
        border-radius: 20px;
        background: rgba(20,20,20,0.78);
        backdrop-filter: blur(10px);
        -webkit-backdrop-filter: blur(10px);
        border: 1px solid rgba(255,255,255,0.12);
        color: var(--cb-accent);
        font-size: var(--cb-arrow-v-size-mb, 14px);
        font-weight: 600;
        transition: opacity 0.35s ease, transform 0.3s cubic-bezier(0.34, 1.56, 0.64, 1);
        animation: cb-indicator-bounce 2s infinite ease-in-out;
    }
    .cb-scroll-indicator svg {
        width: var(--cb-arrow-v-size-mb, 14px);
        height: var(--cb-arrow-v-size-mb, 14px);
        transition: transform 0.22s cubic-bezier(0.34, 1.56, 0.64, 1);
    }
    @media (min-width: 641px) {
        .cb-scroll-indicator {
            font-size: var(--cb-arrow-v-size-dt, 18px);
        }
        .cb-scroll-indicator svg {
            width: var(--cb-arrow-v-size-dt, 18px);
            height: var(--cb-arrow-v-size-dt, 18px);
        }
    }
    .cb-autofaded:not(:hover) {
        opacity: var(--cb-controls-fade-opacity, 0.2) !important;
    }
    .cb-autofaded:hover,
    .cb-scroll-indicator:hover,
    .cb-edge-arrow:hover {
        opacity: 1 !important;
    }
    .cb-scroll-indicator svg {
        transition: transform 0.22s cubic-bezier(0.34, 1.56, 0.64, 1);
    }
    .cb-scroll-indicator.cb-scroll-stretching svg {
        transform: scaleY(1.42) scaleX(0.9) translateY(1px);
    }
    @media (hover: hover) {
        .cb-scroll-indicator:hover {
            border-color: var(--cb-accent);
            box-shadow: 0 0 16px rgba(255,255,255,0.22);
        }
        .cb-scroll-indicator:hover svg {
            transform: scaleY(1.35) translateY(1px);
        }
        .cb-scroll-indicator.has-next-label:hover {
            padding: 8px 14px;
            gap: 8px;
        }
        .cb-scroll-indicator.has-next-label:hover .cb-scroll-next-label {
            max-width: min(72vw, 320px);
            opacity: 1;
            margin-right: 0;
        }
    }
    .cb-scroll-indicator {
        background: rgba(20, 20, 20, 0.88);
        backdrop-filter: blur(16px);
        -webkit-backdrop-filter: blur(16px);
        border: 1px solid rgba(255, 255, 255, 0.15);
        border-radius: <?php echo ($hdr_pills_shape === 'sharp') ? '0px' : (($hdr_pills_shape === 'rectangular') ? '4px' : '24px'); ?>;
        font-family: var(--cb-swipe-font);
        font-weight: var(--cb-swipe-weight);
        box-shadow: 0 8px 24px rgba(0, 0, 0, 0.5);
        max-width: calc(100vw - 32px);
        white-space: nowrap;
        overflow: hidden;
        transition: opacity 0.3s ease, transform 0.3s cubic-bezier(0.34, 1.56, 0.64, 1), padding 0.25s ease, gap 0.25s ease, border-color 0.25s ease, background 0.25s ease;
    }
    .cb-pill-shape-rectangular .cb-scroll-indicator,
    .cb-pill-shape-rectangular .cb-edge-arrow { border-radius: 4px !important; }
    .cb-pill-shape-sharp .cb-scroll-indicator,
    .cb-pill-shape-sharp .cb-edge-arrow { border-radius: 0px !important; }
    .cb-scroll-next-label {
        display: inline-block;
        max-width: 0;
        opacity: 0;
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
        font-size: 12px;
        line-height: 1.1;
        letter-spacing: 0.02em;
        color: #ffffff;
        transition: max-width 0.32s cubic-bezier(0.22, 1, 0.36, 1), opacity 0.22s ease;
        pointer-events: none;
    }
    .cb-scroll-indicator.cb-scroll-peeking {
        opacity: 1 !important;
        padding: 8px 14px !important;
        gap: 8px !important;
        border-color: var(--cb-accent, rgba(255,255,255,0.4)) !important;
        box-shadow: 0 8px 28px rgba(0,0,0,0.65) !important;
    }
    .cb-scroll-indicator.cb-scroll-peeking .cb-scroll-next-label {
        max-width: min(72vw, 320px) !important;
        opacity: 1 !important;
    }
    .cb-scroll-indicator.hidden {
        opacity: 0;
        pointer-events: none;
        transform: translateX(-50%) translateY(12px);
    }
    @keyframes cb-indicator-bounce {
        0%, 20%, 50%, 80%, 100% { transform: translateX(-50%) translateY(0); }
        40% { transform: translateX(-50%) translateY(-6px); }
        60% { transform: translateX(-50%) translateY(-3px); }
    }

    /* ─── Responsive mobile ──────────────────────────────────────────────── */
    @media (max-width: 640px) {
        :root {
            --cb-cols:    var(--cb-cols-mb);
            --cb-gap:     4px;
            --cb-header-h: 52px;
            --cb-final-title-fs: calc(var(--cb-fs-title) + 2px);
        }

        #cb-header { padding: 0 8px; gap: 8px; }
        #cb-logo { font-size: 14px; padding: 0 4px; }

        .cb-cat-pill { font-size: 11px; padding: 4px 10px; }

        .cb-card__image-wrap {
            max-height: calc(100% - 56px);
        }
        .cb-card__info {
            min-height: 52px;
            padding: 5px 6px 6px;
        }
        .cb-card__name,
        .cb-design-minimal .cb-card__name,
        .cb-design-editorial .cb-card__name,
        .cb-design-brutalist .cb-card__name,
        .cb-card .cb-card__name {
            font-size: var(--cb-final-title-fs, calc(var(--cb-fs-title) + 1px)) !important;
            font-weight: var(--cb-fw-title, 700) !important;
            margin-bottom: 2px;
            line-height: 1.15;
        }
        .cb-price-block { gap: 1px; }
        .cb-card__price { font-size: var(--cb-fs-price); }
        .cb-price-amount { font-size: var(--cb-fs-price); line-height: 1.1; }
        .cb-price-label { font-size: 0.8em; font-weight: 550; }
        .cb-inst-text { font-size: 11px; line-height: 1.15; }
        .cb-inst-total { font-size: 10.5px; }
        .cb-card__installment { font-size: 10.5px; }
        .cb-card__price-badge-cash { font-size: calc(var(--cb-fs-price) - 2px); }
        .cb-card__installment-badge { font-size: 9.5px; padding: 2px 5px; }

        #cb-progress { display: none; }
    }

    /* ─── Escala de Tipografía en Desktop (%) ──────────────────────────────── */
    @media (min-width: 641px) {
        :root {
            --cb-final-title-fs: calc((var(--cb-fs-title) + 3px) * var(--cb-dt-scale-title, 1.4));
            --cb-overlay-title-fs: calc((var(--cb-fs-title) + 6px) * var(--cb-dt-scale-title, 1.4));
        }
        .cb-card__name,
        .cb-design-minimal .cb-card__name,
        .cb-design-editorial .cb-card__name,
        .cb-design-brutalist .cb-card__name,
        .cb-card .cb-card__name {
            font-size: var(--cb-final-title-fs) !important;
            font-weight: var(--cb-fw-title, 700) !important;
        }
        .cb-price-amount {
            font-size: calc(var(--cb-fs-price) * var(--cb-dt-scale-price, 1.4));
        }
        .cb-price-label {
            font-size: calc(0.84em * var(--cb-dt-scale-aux, 1.4));
        }
        .cb-inst-text {
            font-size: calc(12px * var(--cb-dt-scale-aux, 1.4));
        }
        .cb-inst-total {
            font-size: calc(11.5px * var(--cb-dt-scale-aux, 1.4));
        }
    }

    /* Columnas 1 en mobile si está configurado así */
    <?php if ($cols_mb === 1): ?>
    @media (max-width: 640px) {
        :root { --cb-cols-mb: 1; }
        .cb-design-editorial .cb-card--feature { grid-column: span 1; }
    }
    <?php endif; ?>

    /* Editorial: feature card (1 grande + 2 normales) */
    <?php if ($design === 'editorial'): ?>
    @media (min-width: 641px) {
        /* Cada grupo de 3: el primero ocupa 2 columnas */
        .cb-card:nth-child(3n+1) { grid-column: span 2; }
    }
    <?php endif; ?>

    /* ─── Desktop Contained Mode (Reserva de espacio lateral solo para flechas no expandidas) ─── */
    @media (min-width: 768px) {
        .cb-contained-layout .cb-row:not(.cb-hero-section),
        .cb-catalog--contained .cb-row:not(.cb-hero-section) {
            padding-left: calc(var(--cb-arrow-h-size-dt, 20px) + 38px);
            padding-right: calc(var(--cb-arrow-h-size-dt, 20px) + 38px);
        }
        .cb-contained-layout .cb-edge-arrow--prev,
        body:has(.cb-catalog--contained) .cb-edge-arrow--prev {
            left: 10px;
        }
        .cb-contained-layout .cb-edge-arrow--next,
        body:has(.cb-catalog--contained) .cb-edge-arrow--next {
            right: 10px;
        }
    }

    /* ─── Edge Floating Category Hint Arrows ────────────────────────────── */
    .cb-edge-arrow {
        position: fixed;
        top: 50%;
        transform: translateY(-50%);
        z-index: 99995;
        background: rgba(20, 20, 20, 0.88);
        backdrop-filter: blur(16px);
        -webkit-backdrop-filter: blur(16px);
        border: 1px solid rgba(255, 255, 255, 0.15);
        color: var(--cb-text);
        padding: 8px 14px;
        border-radius: <?php echo ($hdr_pills_shape === 'sharp') ? '0px' : (($hdr_pills_shape === 'rectangular') ? '4px' : '24px'); ?>;
        font-size: var(--cb-arrow-h-size-mb, 14px);
        font-family: var(--cb-swipe-font);
        font-weight: var(--cb-swipe-weight);
        display: flex;
        align-items: center;
        gap: 6px;
        cursor: pointer;
        box-shadow: 0 8px 24px rgba(0,0,0,0.5);
        transition: opacity 0.35s ease, transform 0.35s ease, border-color 0.25s ease, background 0.25s ease;
        user-select: none;
        white-space: nowrap;
    }
    .cb-edge-arrow svg {
        width: var(--cb-arrow-h-size-mb, 14px);
        height: var(--cb-arrow-h-size-mb, 14px);
        flex-shrink: 0;
    }
    @media (min-width: 641px) {
        .cb-edge-arrow {
            font-size: var(--cb-arrow-h-size-dt, 20px);
        }
        .cb-edge-arrow svg {
            width: var(--cb-arrow-h-size-dt, 20px);
            height: var(--cb-arrow-h-size-dt, 20px);
        }
    }
    .cb-edge-label {
        max-width: 280px;
        opacity: 1;
        white-space: nowrap !important;
        overflow: hidden !important;
        text-overflow: ellipsis;
        transition: max-width 0.4s cubic-bezier(0.4, 0, 0.2, 1), opacity 0.35s ease;
        display: inline-block;
        vertical-align: middle;
        line-height: 1;
    }
    .cb-edge-arrow.collapsed .cb-edge-label {
        max-width: 0px !important;
        opacity: 0 !important;
        margin: 0 !important;
        padding: 0 !important;
    }
    .cb-edge-arrow.collapsed {
        padding: 8px 10px;
        gap: 0;
    }
    .cb-edge-arrow--prev {
        left: 12px;
        animation: cb-pulse-left 2.5s infinite ease-in-out;
    }
    .cb-edge-arrow--next {
        right: 12px;
        animation: cb-pulse-right 2.5s infinite ease-in-out;
    }
    .cb-edge-arrow.hidden {
        opacity: 0;
        pointer-events: none;
        transform: translateY(-50%) scale(0.85);
    }

    /* Desktop Hover en Flechas Flotantes Laterales */
    @media (hover: hover) {
        .cb-edge-arrow:hover {
            border-color: var(--cb-accent);
            box-shadow: 0 0 20px rgba(255,255,255,0.25);
        }
        .cb-edge-arrow--prev:hover {
            transform: translateY(-50%) scale(1.06) translateX(-3px) !important;
        }
        .cb-edge-arrow--next:hover {
            transform: translateY(-50%) scale(1.06) translateX(3px) !important;
        }
        .cb-edge-arrow:hover .cb-edge-label {
            max-width: 140px !important;
            opacity: 1 !important;
        }
    }

    /* Estiramiento en interacción para Flechas Flotantes Laterales */
    .cb-edge-arrow.cb-edge-stretching.cb-edge-arrow--prev {
        transform: translateY(-50%) scale(1.06) translateX(-5px) !important;
    }
    .cb-edge-arrow.cb-edge-stretching.cb-edge-arrow--next {
        transform: translateY(-50%) scale(1.06) translateX(5px) !important;
    }

    /* ─── Drag Feedback en Píldoras de Categorías y Flechas Flotantes ─────── */
    .cb-cat-pill {
        transition: background 0.2s ease, color 0.2s ease, border-color 0.2s ease, transform 0.25s cubic-bezier(0.34, 1.56, 0.64, 1), box-shadow 0.2s ease;
    }
    .cb-cat-pill.cb-pill-drag-target {
        background: rgba(201, 168, 76, 0.35) !important;
        color: #ffffff !important;
        border-color: var(--cb-accent) !important;
        transform: translateY(-1px) !important;
        box-shadow: 0 0 12px rgba(201, 168, 76, 0.35) !important;
    }
    .cb-cat-pill.cb-pill-drag-ready {
        background: var(--cb-accent) !important;
        color: #000000 !important;
        font-weight: 700 !important;
        border-color: var(--cb-accent) !important;
        transform: translateY(-2px) !important;
        box-shadow: 0 0 20px var(--cb-accent) !important;
    }

    .cb-edge-arrow.cb-edge-drag-target {
        background: var(--cb-accent) !important;
        color: #000000 !important;
        border-color: var(--cb-accent) !important;
        transform: translateY(-50%) scale(1.08) !important;
        box-shadow: 0 0 22px var(--cb-accent) !important;
    }
    .cb-edge-arrow.cb-edge-drag-ready {
        transform: translateY(-50%) scale(1.22) !important;
        box-shadow: 0 0 28px var(--cb-accent) !important;
    }
    @keyframes cb-pulse-left {
        0%, 100% { transform: translateY(-50%) translateX(0); }
        50% { transform: translateY(-50%) translateX(-4px); }
    }
    @keyframes cb-pulse-right {
        0%, 100% { transform: translateY(-50%) translateX(0); }
        50% { transform: translateY(-50%) translateX(4px); }
    }

    /* ─── Category Transition HUD ────────────────────────────────────────── */
    #cb-cat-hud {
        position: fixed;
        top: calc(var(--cb-header-h) + 16px);
        left: 50%;
        transform: translateX(-50%) translateY(-10px);
        z-index: 200000;
        background: rgba(10, 10, 10, 0.92);
        backdrop-filter: blur(20px);
        -webkit-backdrop-filter: blur(20px);
        border: 1px solid var(--cb-accent);
        color: var(--cb-accent);
        padding: 6px 16px;
        border-radius: 20px;
        font-size: 12px;
        font-family: var(--cb-swipe-font);
        font-weight: var(--cb-swipe-weight);
        letter-spacing: 0.05em;
        text-transform: uppercase;
        pointer-events: none;
        opacity: 0;
        transition: opacity 0.25s ease, transform 0.25s ease;
        box-shadow: 0 4px 20px rgba(0,0,0,0.4);
    }
    #cb-cat-hud.show {
        opacity: 1;
        transform: translateX(-50%) translateY(0);
    }
    @media (min-width: 641px) {
        #cb-cat-hud {
            top: calc(var(--cb-header-h) / 2);
            transform: translate(-50%, -70%);
        }
        #cb-cat-hud.show {
            transform: translate(-50%, -50%);
        }
    }
    <?php if (!$show_category_hud): ?>
    #cb-cat-hud { display: none !important; opacity: 0 !important; visibility: hidden !important; pointer-events: none !important; }
    <?php endif; ?>

    /* ─── Micro-interacción al snap ──────────────────────────────────────── */
    .cb-row.snapping .cb-card {
        transform: scale(0.98);
    }

    .cb-row.snapped .cb-card {
        transform: scale(1);
        transition: transform 0.25s cubic-bezier(0.34, 1.56, 0.64, 1);
    }

    /* ─── Inicio SPA Nativa (cb-home-canvas) ───────────────────────────── */
    .cb-home-canvas {
        position: fixed;
        inset: 0;
        top: 0;
        left: 0;
        width: 100vw;
        height: 100dvh;
        height: 100vh;
        z-index: 50;
        background: var(--cb-bg);
        overflow-y: scroll;
        scroll-snap-type: y mandatory;
        -webkit-overflow-scrolling: touch;
        opacity: 1;
        visibility: visible;
        transition: opacity 0.35s ease, visibility 0.35s ease;
    }

    .cb-home-canvas.hidden {
        opacity: 0;
        visibility: hidden;
        pointer-events: none;
    }

    .cb-home-slide {
        scroll-snap-align: start;
        scroll-snap-stop: always;
        position: relative;
        width: 100%;
        height: 100dvh;
        height: 100vh;
        display: flex;
        flex-direction: column;
        justify-content: flex-end;
        align-items: flex-start;
        padding: calc(var(--cb-header-h) + 24px) max(20px, 4vw) max(32px, 6vh) max(20px, 4vw);
        box-sizing: border-box;
        overflow: hidden;
    }

    .cb-slide-media {
        position: absolute;
        inset: 0;
        width: 100%;
        height: 100%;
        z-index: 0;
    }

    .cb-slide-anim-bg {
        position: absolute;
        inset: 0;
        width: 100%;
        height: 100%;
        overflow: hidden;
        background: #080812;
        z-index: 0;
        pointer-events: none;
    }

    .cb-slide-anim-bg--hybrid {
        background: transparent !important;
        mix-blend-mode: screen;
        z-index: 1;
    }

    .cb-anim-canvas {
        position: absolute;
        inset: 0;
        width: 100%;
        height: 100%;
        display: block;
        pointer-events: none;
    }

    .cb-hero-anim-bg {
        position: absolute;
        inset: 0;
        width: 100%;
        height: 100%;
        overflow: hidden;
        z-index: 0;
    }

    .cb-slide-img {
        width: 100%;
        height: 100%;
        object-fit: cover;
        object-position: center;
        transition: transform 0.8s cubic-bezier(0.25, 1, 0.5, 1);
    }

    .cb-home-slide:hover .cb-slide-img {
        transform: scale(1.03);
    }

    .cb-slide-overlay {
        position: absolute;
        inset: 0;
        z-index: 2;
        pointer-events: none;
    }

    .cb-slide-content {
        position: relative;
        z-index: 2;
        max-width: 680px;
        display: flex;
        flex-direction: column;
        gap: 12px;
        align-items: flex-start;
        animation: cbSlideFadeUp 0.6s cubic-bezier(0.16, 1, 0.3, 1) both;
    }

    .cb-slide-badge {
        display: inline-flex; flex-shrink: 0;
        align-items: center;
        padding: 5px 14px;
        color: var(--cb-accent, #c9a84c);
        font-size: 11px;
        font-weight: 700;
        letter-spacing: 0.1em;
        text-transform: uppercase;
        backdrop-filter: blur(8px);
        transition: background-color 0.3s ease, border-color 0.3s ease, color 0.3s ease, opacity 0.3s ease;
    }
    .cb-slide-badge--pill {
        border-radius: 20px;
        background: rgba(201, 168, 76, 0.18);
        border: 1px solid rgba(201, 168, 76, 0.4);
    }
    .cb-slide-badge--square {
        border-radius: 6px;
        background: rgba(201, 168, 76, 0.15);
        border: 1px solid rgba(201, 168, 76, 0.5);
    }
    .cb-slide-badge--sharp {
        border-radius: 0px;
        background: rgba(0, 0, 0, 0.4);
        border: 1px solid rgba(255, 255, 255, 0.15);
        border-left: 3px solid var(--cb-accent, #c9a84c);
        padding: 4px 10px;
    }
    .cb-slide-badge--glowing {
        border-radius: 20px;
        background: rgba(201, 168, 76, 0.25);
        border: 1px solid rgba(201, 168, 76, 0.8);
        box-shadow: 0 0 15px rgba(201, 168, 76, 0.4);
    }
    .cb-slide-badge--minimal {
        border-radius: 0;
        background: transparent;
        border: none;
        padding: 0;
        letter-spacing: 0.15em;
    }
    .cb-slide-badge--tag {
        border-radius: 4px 0 0 4px;
        background: rgba(201, 168, 76, 0.2);
        border: 1px solid rgba(201, 168, 76, 0.5);
        clip-path: polygon(0 0, calc(100% - 8px) 0, 100% 50%, calc(100% - 8px) 100%, 0 100%);
        padding-right: 18px;
    }

    .cb-slide-title {
        font-size: clamp(2rem, 5.5vw, 4.2rem);
        font-weight: 600;
        line-height: 1.05;
        letter-spacing: 0.02em;
        text-transform: uppercase;
        color: #ffffff;
        margin: 0;
        text-shadow: 0 4px 20px rgba(0,0,0,0.7);
    }

    .cb-slide-desc {
        font-size: clamp(0.88rem, 1.8vw, 1.15rem);
        color: rgba(255,255,255,0.85);
        line-height: 1.45;
        margin: 0;
        max-width: 520px;
        text-shadow: 0 2px 10px rgba(0,0,0,0.8);
    }

    .cb-slide-btn {
        margin-top: 8px;
        display: inline-flex; flex-shrink: 0;
        align-items: center;
        gap: 10px;
        padding: 14px 28px;
        border-radius: 30px;
        background: var(--cb-btn-bg, #ffffff);
        color: var(--cb-btn-text, #000000);
        font-size: 13px;
        font-weight: 600;
        letter-spacing: 0.08em;
        text-transform: uppercase;
        box-shadow: 0 8px 24px rgba(0,0,0,0.4);
        transition: transform 0.25s ease, background 0.25s ease, color 0.25s ease, box-shadow 0.25s ease, border-color 0.25s ease;
        border: 1px solid transparent;
        cursor: pointer;
        text-decoration: none;
    }

    .cb-slide-btn--pill { border-radius: 30px; }
    .cb-slide-btn--square { border-radius: 6px; }
    .cb-slide-btn--glass {
        background: var(--cb-btn-bg, rgba(255, 255, 255, 0.12)) !important;
        color: var(--cb-btn-text, #ffffff) !important;
        border: 1px solid rgba(255, 255, 255, 0.3) !important;
        backdrop-filter: blur(12px) !important;
    }
    .cb-slide-btn--glass:hover {
        background: var(--cb-btn-hbg, rgba(201, 168, 76, 0.3)) !important;
        border-color: var(--cb-btn-hbg, #c9a84c) !important;
    }
    .cb-slide-btn--outline {
        background: var(--cb-btn-bg, transparent) !important;
        color: var(--cb-btn-text, #ffffff) !important;
        border: 2px solid var(--cb-btn-border, #ffffff) !important;
    }
    .cb-slide-btn--outline:hover {
        background: var(--cb-btn-hbg, #ffffff) !important;
        color: var(--cb-btn-htext, #000000) !important;
    }
    .cb-slide-btn--accent {
        background: var(--cb-btn-bg, var(--cb-accent, #c9a84c)) !important;
        color: var(--cb-btn-text, #000000) !important;
    }

    .cb-slide-btn:hover {
        background: var(--cb-btn-hbg, var(--cb-accent, #c9a84c)) !important;
        color: var(--cb-btn-htext, #000000) !important;
        transform: translateY(-2px);
        box-shadow: 0 12px 30px rgba(0, 0, 0, 0.5);
    }

    .cb-home-dots {
        position: fixed;
        right: 20px;
        top: 50%;
        transform: translateY(-50%);
        z-index: 60;
        display: flex;
        flex-direction: column;
        gap: 12px;
    }
    .cb-home-dots.hidden {
        display: none !important;
    }
    .cb-dots-hide-desktop {
        display: none !important;
    }
    @media (max-width: 767px) {
        .cb-dots-hide-mobile {
            display: none !important;
        }
        .cb-dots-hide-desktop {
            display: flex !important;
        }
    }

    .cb-home-dot {
        width: 8px;
        height: 8px;
        border-radius: 50%;
        background: rgba(255, 255, 255, 0.35);
        border: 1px solid rgba(0, 0, 0, 0.4);
        transition: transform 0.3s ease, background 0.3s ease;
    }

    .cb-home-dot.active {
        background: var(--cb-accent, #c9a84c);
        transform: scale(1.4);
        box-shadow: 0 0 12px var(--cb-accent, #c9a84c);
    }

    @media (max-width: 767px) {
        .cb-home-slide {
            height: 100dvh !important;
            height: 100vh !important;
            min-height: 0 !important;
            max-height: 100dvh !important;
            padding: calc(var(--cb-header-h, 52px) + 8px) 16px max(70px, calc(env(safe-area-inset-bottom, 16px) + 60px)) 16px !important;
            box-sizing: border-box !important;
            overflow: hidden !important;
            justify-content: flex-end !important;
        }
        .cb-slide-content {
            gap: 8px !important;
            max-width: 100% !important;
            margin: 0 !important;
        }
        .cb-slide-badge {
            font-size: 10px !important;
            padding: 3px 10px !important;
        }
        .cb-slide-title {
            font-size: clamp(1.4rem, 6.2vw, 2.1rem) !important;
            line-height: 1.05 !important;
            margin: 0 !important;
        }
        .cb-slide-desc {
            font-size: clamp(0.78rem, 3.2vw, 0.92rem) !important;
            line-height: 1.3 !important;
            margin: 0 !important;
            display: -webkit-box;
            -webkit-line-clamp: 3;
            -webkit-box-orient: vertical;
            overflow: hidden;
        }
        .cb-slide-btn {
            padding: 10px 20px !important;
            font-size: 11.5px !important;
            margin-top: 2px !important;
            letter-spacing: 0.05em !important;
        }
        .cb-home-dots {
            right: 8px;
            gap: 8px;
        }
    }

    /* ─── HTML Size Chart Modal System (Masculino & Ramona) ─────────────── */
    .koux-sc-overlay {
        display: none;
        position: fixed;
        top: 0; left: 0; right: 0; bottom: 0;
        background: rgba(8, 9, 15, 0.88);
        backdrop-filter: blur(20px);
        -webkit-backdrop-filter: blur(20px);
        z-index: 999999;
        align-items: center;
        justify-content: center;
        padding: 16px;
    }
    .koux-sc-overlay.koux-sc-visible {
        display: flex !important;
    }
    .koux-sc-modal {
        position: relative;
        background: linear-gradient(145deg, #131629 0%, #0d0e19 100%);
        border: 1px solid rgba(255, 255, 255, 0.12);
        border-radius: 20px;
        padding: 26px;
        max-width: 640px;
        width: 100%;
        color: #fff;
        box-shadow: 0 25px 60px rgba(0, 0, 0, 0.8), inset 0 1px 1px rgba(255, 255, 255, 0.12);
        max-height: 90vh;
        overflow-y: auto;
        font-family: system-ui, -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
    }
    .koux-sc-close {
        position: absolute;
        top: 16px;
        right: 16px;
        background: rgba(255, 255, 255, 0.08);
        border: 1px solid rgba(255, 255, 255, 0.12);
        color: #fff;
        width: 34px;
        height: 34px;
        border-radius: 50%;
        font-size: 20px;
        cursor: pointer;
        display: flex;
        align-items: center;
        justify-content: center;
        transition: background-color 0.2s ease, border-color 0.2s ease, color 0.2s ease, opacity 0.2s ease;
        z-index: 10;
    }
    .koux-sc-close:hover {
        background: rgba(239, 68, 68, 0.85);
        border-color: rgba(239, 68, 68, 1);
        transform: scale(1.05);
    }
    .koux-sc-top-bar {
        display: flex;
        justify-content: space-between;
        align-items: flex-start;
        gap: 16px;
        margin-bottom: 14px;
    }
    .koux-sc-badge {
        font-size: 10px;
        font-weight: 600;
        letter-spacing: 1.5px;
        color: #c9a84c;
        text-transform: uppercase;
        margin-bottom: 4px;
    }
    .koux-sc-title {
        font-size: 20px;
        font-weight: 600;
        margin: 0 0 2px 0;
        color: #ffffff;
        line-height: 1.25;
    }
    .koux-sc-brand {
        font-size: 11px;
        font-weight: 700;
        letter-spacing: 2px;
        color: rgba(255, 255, 255, 0.45);
        text-transform: uppercase;
    }
    .koux-sc-unit-switch {
        display: flex;
        background: rgba(0, 0, 0, 0.4);
        padding: 3px;
        border-radius: 20px;
        border: 1px solid rgba(255, 255, 255, 0.1);
    }
    .koux-sg-unit-btn {
        background: transparent;
        border: none;
        color: rgba(255, 255, 255, 0.6);
        padding: 5px 14px;
        border-radius: 16px;
        font-size: 11px;
        font-weight: 700;
        cursor: pointer;
        transition: background-color 0.2s ease, border-color 0.2s ease, color 0.2s ease, opacity 0.2s ease;
    }
    .koux-sg-unit-btn.active {
        background: linear-gradient(135deg, #c9a84c 0%, #a68432 100%);
        color: #000;
        box-shadow: 0 2px 8px rgba(201, 168, 76, 0.3);
    }
    .koux-sc-info-note {
        background: rgba(201, 168, 76, 0.08);
        border: 1px solid rgba(201, 168, 76, 0.2);
        border-radius: 10px;
        padding: 8px 12px;
        font-size: 12px;
        color: #e2e8f0;
        margin-bottom: 14px;
        display: flex;
        align-items: center;
        gap: 8px;
    }
    .koux-sc-tags-bar {
        display: flex;
        flex-wrap: wrap;
        gap: 6px;
        margin-bottom: 16px;
    }
    .koux-sc-tag {
        background: rgba(255, 255, 255, 0.05);
        border: 1px solid rgba(255, 255, 255, 0.08);
        color: #cbd5e1;
        padding: 4px 10px;
        border-radius: 12px;
        font-size: 11px;
        font-weight: 600;
    }
    .koux-sc-table-container {
        width: 100%;
        overflow-x: auto;
        border-radius: 12px;
        border: 1px solid rgba(255, 255, 255, 0.08);
        background: rgba(0, 0, 0, 0.25);
        margin-bottom: 14px;
        -webkit-overflow-scrolling: touch;
    }
    .koux-size-table {
        width: 100%;
        border-collapse: separate;
        border-spacing: 0;
        font-size: 13px;
    }
    .koux-size-table th {
        background: rgba(255, 255, 255, 0.06);
        color: #94a3b8;
        font-weight: 700;
        padding: 12px 10px;
        text-align: center;
        border-bottom: 1px solid rgba(255, 255, 255, 0.08);
        white-space: nowrap;
    }
    .koux-size-table th.sticky-col {
        text-align: left;
        padding-left: 14px;
        position: sticky;
        left: 0;
        background: #14172a;
        z-index: 3;
        box-shadow: 2px 0 5px rgba(0,0,0,0.3);
    }
    .sc-size-pill {
        display: inline-block;
        background: rgba(201, 168, 76, 0.15);
        color: #c9a84c;
        border: 1px solid rgba(201, 168, 76, 0.3);
        padding: 2px 10px;
        border-radius: 12px;
        font-weight: 600;
        font-size: 12px;
    }
    .koux-size-table td {
        padding: 11px 12px;
        text-align: center;
        color: #f1f5f9;
        font-weight: 600;
        border-bottom: 1px solid rgba(255, 255, 255, 0.04);
        transition: background 0.15s ease;
        white-space: nowrap;
    }
    .koux-size-table td.sticky-col {
        position: sticky;
        left: 0;
        background: #14172a;
        z-index: 2;
        text-align: left;
        padding-left: 14px;
        color: #cbd5e1;
        font-weight: 700;
        box-shadow: 2px 0 5px rgba(0,0,0,0.3);
    }
    .koux-size-table tr:hover td {
        background: rgba(201, 168, 76, 0.1);
        color: #fff;
    }
    .koux-size-table tr:hover td.sticky-col {
        background: #1c2038;
        color: #c9a84c;
    }
    /* ─── Interactive Vector SVG Diagram & Part Highlighting ─────────────── */
    .koux-sc-diagram-wrap {
        background: rgba(10, 14, 26, 0.6);
        border: 1px solid rgba(255, 255, 255, 0.1);
        border-radius: 14px;
        padding: 14px 12px;
        margin-bottom: 14px;
        text-align: center;
    }
    .koux-sc-svg-diagram {
        max-width: 100%;
        height: auto;
        max-height: 220px;
        margin: 0 auto;
        display: block;
        overflow: visible;
    }
    .sc-jacket-base {
        fill: rgba(30, 35, 60, 0.35);
        stroke: rgba(255, 255, 255, 0.4);
        stroke-width: 2px;
        stroke-linecap: round;
        stroke-linejoin: round;
    }
    .sc-jacket-detail {
        fill: none;
        stroke: rgba(255, 255, 255, 0.28);
        stroke-width: 1.5px;
        stroke-linecap: round;
        stroke-linejoin: round;
    }
    /* Vector Female Diagram (FemVectorizada.svg) */
    .koux-sc-fem-svg .cls-0 { fill: none; stroke: rgba(255, 255, 255, 0.55); stroke-width: 0.65; stroke-miterlimit: 10; }
    .koux-sc-fem-svg .cls-1 { fill: none; stroke: rgba(255, 255, 255, 0.35); stroke-width: 0.35; stroke-linecap: round; stroke-linejoin: round; stroke-dasharray: 6,1,.4,1,0.4,1; }
    .koux-sc-fem-svg .cls-2 { fill: none; stroke: rgba(255, 255, 255, 0.3); stroke-width: 0.25; stroke-linecap: round; stroke-linejoin: round; }
    .koux-sc-fem-svg .cls-3 { fill: none; stroke: rgba(255, 255, 255, 0.45); stroke-width: 0.45; stroke-linecap: round; stroke-linejoin: round; }
    .koux-sc-fem-svg .cls-4 { fill: none; stroke: rgba(255, 255, 255, 0.4); stroke-width: 0.35; stroke-miterlimit: 10; }
    .koux-sc-fem-svg .cls-5 { fill: none; stroke: rgba(255, 255, 255, 0.35); stroke-width: 0.3; stroke-miterlimit: 10; }
    .koux-sc-fem-svg .cls-6 { fill: none; stroke: rgba(255, 255, 255, 0.3); stroke-width: 0.25; stroke-miterlimit: 10; }
    .koux-sc-fem-svg .cls-7 { fill: none; stroke: rgba(255, 255, 255, 0.35); stroke-width: 0.3; stroke-linecap: round; stroke-linejoin: round; }
    .koux-sc-fem-svg .cls-8 { fill: rgba(255, 255, 255, 0.15); stroke: rgba(255, 255, 255, 0.35); stroke-width: 0.3; stroke-miterlimit: 10; }
    .sc-part-group {
        cursor: pointer;
        transition: background-color 0.25s ease, border-color 0.25s ease, color 0.25s ease, transform 0.25s ease;
    }
    .sc-part-group .part-highlight-fill {
        fill: rgba(239, 68, 68, 0.0);
        transition: background-color 0.25s ease, border-color 0.25s ease, color 0.25s ease, transform 0.25s ease;
    }
    .sc-part-group .part-highlight-stroke {
        stroke: rgba(239, 68, 68, 0.5);
        stroke-width: 2.5px;
        transition: background-color 0.25s ease, border-color 0.25s ease, color 0.25s ease, transform 0.25s ease;
    }
    .sc-part-group .part-indicator {
        stroke: #ef4444;
        transition: background-color 0.25s ease, border-color 0.25s ease, color 0.25s ease, transform 0.25s ease;
    }
    .sc-part-group text {
        fill: #ef4444;
        font-weight: 700;
        transition: background-color 0.25s ease, border-color 0.25s ease, color 0.25s ease, transform 0.25s ease;
    }
    .sc-part-group:hover,
    .sc-part-group.active {
        filter: drop-shadow(0 0 8px rgba(255, 51, 68, 0.9)) drop-shadow(0 0 16px rgba(255, 51, 68, 0.6));
    }
    .sc-part-group:hover .part-highlight-fill,
    .sc-part-group.active .part-highlight-fill {
        fill: rgba(255, 51, 68, 0.3) !important;
    }
    .sc-part-group:hover .part-highlight-stroke,
    .sc-part-group.active .part-highlight-stroke {
        stroke: #ff3344 !important;
        stroke-width: 3.5px !important;
    }
    .sc-part-group:hover .part-indicator,
    .sc-part-group.active .part-indicator {
        stroke: #ffffff !important;
        stroke-width: 3px !important;
    }
    .sc-part-group:hover text,
    .sc-part-group.active text {
        fill: #ffffff !important;
        font-weight: 600 !important;
        text-shadow: 0 0 8px #ff3344;
    }

    .koux-sc-tag[data-part] {
        cursor: pointer;
        transition: background-color 0.2s ease, border-color 0.2s ease, color 0.2s ease, opacity 0.2s ease;
    }
    .koux-sc-tag[data-part]:hover,
    .koux-sc-tag[data-part].active {
        background: rgba(239, 68, 68, 0.25) !important;
        border-color: rgba(239, 68, 68, 0.6) !important;
        color: #ffffff !important;
        box-shadow: 0 0 10px rgba(239, 68, 68, 0.4);
        transform: translateY(-1px);
    }

    .koux-size-table tr[data-part] {
        cursor: pointer;
        transition: background-color 0.2s ease, border-color 0.2s ease, color 0.2s ease, opacity 0.2s ease;
    }
    .koux-size-table tr[data-part].active td {
        background: rgba(239, 68, 68, 0.18) !important;
        color: #ffffff !important;
    }
    .koux-size-table tr[data-part].active td.sticky-col {
        background: #2a1520 !important;
        color: #ff5566 !important;
    }

    @media (max-width: 767px) {
        .koux-sc-overlay {
            padding: 0 !important;
            align-items: stretch !important;
            justify-content: stretch !important;
        }
        .koux-sc-modal {
            padding: calc(10px + env(safe-area-inset-top, 0px)) 12px calc(14px + env(safe-area-inset-bottom, 8px)) 12px !important;
            border-radius: 0 !important;
            max-height: 100dvh !important;
            max-height: 100vh !important;
            height: 100dvh !important;
            height: 100vh !important;
            width: 100% !important;
            max-width: 100% !important;
            box-sizing: border-box !important;
            border: none !important;
            display: flex !important;
            flex-direction: column !important;
            overflow-y: auto !important;
            -webkit-overflow-scrolling: touch !important;
        }
        .koux-sc-wrapper {
            display: flex !important;
            flex-direction: column !important;
            min-height: 100% !important;
            width: 100% !important;
        }
        .koux-sc-top-bar {
            margin-bottom: 6px !important;
            gap: 6px !important;
            padding-right: 32px !important; /* espacio para la cruz */
        }
        .koux-sc-title {
            font-size: 15px !important;
            line-height: 1.2 !important;
        }
        .koux-sc-brand {
            font-size: 9px !important;
            letter-spacing: 1px !important;
        }
        .koux-sc-close {
            top: calc(8px + env(safe-area-inset-top, 0px)) !important;
            right: 10px !important;
            width: 30px !important;
            height: 30px !important;
            font-size: 18px !important;
            background: rgba(255, 255, 255, 0.12) !important;
        }
        .koux-sc-info-note {
            padding: 5px 8px !important;
            font-size: 10px !important;
            margin-bottom: 6px !important;
        }
        .koux-sc-diagram-wrap {
            padding: 4px 2px !important;
            margin-bottom: 6px !important;
            border-radius: 8px !important;
            flex-shrink: 0 !important;
            background: rgba(10, 14, 26, 0.45) !important;
        }
        .koux-sc-svg-diagram {
            max-height: 175px !important;
            width: 100% !important;
        }
        .koux-sc-tags-bar {
            gap: 4px !important;
            margin-bottom: 6px !important;
            justify-content: center !important;
        }
        .koux-sc-tag {
            font-size: 9.5px !important;
            padding: 3px 8px !important;
        }
        .koux-sc-table-container {
            margin-bottom: 6px !important;
            flex: 1 1 auto !important;
            border-radius: 8px !important;
        }
        .koux-size-table th, .koux-size-table td {
            padding: 6px 3px !important;
            font-size: 11px !important;
        }
        .sc-size-pill {
            padding: 1px 5px !important;
            font-size: 10px !important;
        }
        .koux-sc-footnote {
            margin-top: 4px !important;
            font-size: 9px !important;
            text-align: center !important;
            opacity: 0.75 !important;
        }
    }
    /* Visibilidad independiente por dispositivo (Menús y páginas visibles) */
    @media (max-width: 768px) {
        .cb-vis-desktop { display: none !important; }
    }
    @media (min-width: 769px) {
        .cb-vis-mobile { display: none !important; }
    }
    </style>
<!-- CACHE BUSTER 2026-09-01 -->
</head>
<body class="cb-design-<?php echo esc_attr($design); ?><?php echo $dt_contained ? ' cb-contained-layout' : ''; ?>" style="background: <?php echo esc_attr($bg); ?>;">
<?php if (function_exists('wp_body_open')) { wp_body_open(); } ?>

<!-- HUD de categoría activa -->
<div id="cb-cat-hud" aria-hidden="true"></div>

<!-- Flechas indicadoras flotantes laterales de categoría -->
<?php if ($edge_arrows && $show_cats): ?>
<button type="button" class="cb-edge-arrow cb-edge-arrow--prev" id="cb-edge-prev" aria-label="Categoría anterior">
    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M15 18l-6-6 6-6"/></svg>
    <span class="cb-edge-label"><?php echo esc_html($edge_prev_label); ?></span>
</button>
<button type="button" class="cb-edge-arrow cb-edge-arrow--next" id="cb-edge-next" aria-label="Categoría siguiente">
    <span class="cb-edge-label"><?php echo esc_html($edge_next_label); ?></span>
    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M9 18l6-6-6-6"/></svg>
</button>
<?php endif; ?>

<div id="cb-app">

    <!-- ─── Header Unificado Prontera SPA ────────────────────────────────── -->
    <?php 
    if (class_exists('Prontera_Header')) {
        Prontera_Header::render('spa', $initial_cat_slug);
    }
    ?>

    <?php if (($home_mode ?? 'native') === 'native'): ?>
    <!-- ─── Inicio SPA Nativa (Snap Scroll Diapositivas 100vh) ───────────── -->
    <?php 
    $cb_text_anim_val = $opt['catalogo_beta_home_text_animation'] ?? 'typewriter'; 
    $g_dots_color = $cb_opts['catalogo_beta_home_dots_color'] ?? '';
    $g_btn_bg     = $cb_opts['catalogo_beta_home_btn_bg'] ?? '';
    $g_btn_txt    = $cb_opts['catalogo_beta_home_btn_text'] ?? '';
    $g_btn_hbg    = $cb_opts['catalogo_beta_home_btn_hover_bg'] ?? '';
    $g_btn_htxt   = $cb_opts['catalogo_beta_home_btn_hover_text'] ?? '';
    $g_badge_bg   = $cb_opts['catalogo_beta_home_badge_bg'] ?? '';
    ?>
    <div id="cb-home-canvas" class="cb-home-canvas cb-anim-<?php echo esc_attr($cb_text_anim_val); ?><?php if (!empty($is_wholesale) || !empty($requested_product_id) || !empty($cb_opts['catalogo_beta_initial_tab']) || (!empty($initial_cat_slug) && $initial_cat_slug !== 'all' && empty($is_root_home))) echo ' hidden'; ?>" data-text-anim="<?php echo esc_attr($cb_text_anim_val); ?>">
        <?php
        $dots_display_class = '';
        if (($home_dots_display ?? 'all') === 'desktop') {
            $dots_display_class = ' cb-dots-hide-mobile';
        } else if (($home_dots_display ?? 'all') === 'mobile') {
            $dots_display_class = ' cb-dots-hide-desktop';
        } else if (($home_dots_display ?? 'all') === 'none') {
            $dots_display_class = ' hidden';
        }
        ?>
        <?php if (!empty($g_dots_color)): ?>
        <style>
            .cb-home-dot { background: <?php echo esc_attr($g_dots_color); ?> !important; opacity: 0.4; }
            .cb-home-dot.active { background: <?php echo esc_attr($g_dots_color); ?> !important; opacity: 1; border-color: <?php echo esc_attr($g_dots_color); ?> !important; box-shadow: 0 0 10px <?php echo esc_attr($g_dots_color); ?> !important; }
        </style>
        <?php endif; ?>
        <!-- Indicador de Navegación Vertical (Puntos / Dots) -->
        <div id="cb-home-dots" class="cb-home-dots<?php echo $dots_display_class; ?>">
            <?php 
            $slide_count = 0;
            if (!empty($home_slides) && is_array($home_slides)):
                foreach ($home_slides as $s_item) {
                    if (empty($s_item['active'])) continue;
                    $slide_count++;
                    $act_dot = ($slide_count === 1) ? ' active' : '';
                    echo '<button type="button" class="cb-home-dot' . $act_dot . '" data-slide-index="' . ($slide_count - 1) . '" aria-label="Ir a diapositiva ' . $slide_count . '"></button>';
                }
            endif;
            ?>
        </div>

        <?php 
        $s_idx = 0;
        if (!empty($home_slides) && is_array($home_slides)):
            foreach ($home_slides as $slide): 
                if (empty($slide['active'])) continue;
                $s_idx++;
                $slide_type = $slide['slide_type'] ?? 'banner';

                if ($slide_type === 'nosotros' && class_exists('Prontera_Nosotros')):
        ?>
        <section class="cb-home-slide cb-home-slide--nosotros" data-slide-index="<?php echo $s_idx - 1; ?>" style="padding:0; overflow:hidden;">
            <?php Prontera_Nosotros::render_view_markup(); ?>
        </section>
        <?php 
                    continue;
                endif;

                $darkness  = intval($slide['overlay_darkness'] ?? 50) / 100;
                $bg_mode   = $slide['bg_mode'] ?? 'image';
                $anim_bg   = $slide['animated_bg'] ?? 'saas_mesh_glow';
                $anim_col1 = !empty($slide['anim_color_1']) ? $slide['anim_color_1'] : '#00d4aa';
                $anim_col2 = !empty($slide['anim_color_2']) ? $slide['anim_color_2'] : '#3b82f6';
                $anim_spd  = $slide['anim_speed'] ?? 'normal';
                $anim_mg   = (!isset($slide['anim_mouse_glow']) || !empty($slide['anim_mouse_glow'])) ? '1' : '0';

                $img_dt    = !empty($slide['image_desktop']) ? $slide['image_desktop'] : 'https://koux.com.ar/wp-content/uploads/2024/02/cueros22-1.jpg';
                $img_mb    = !empty($slide['image_mobile']) ? $slide['image_mobile'] : $img_dt;
                $b_style   = !empty($slide['badge_style']) ? $slide['badge_style'] : 'pill';
                $btn_style = !empty($slide['button_style']) ? $slide['button_style'] : 'pill';
                $btn_cat   = !empty($slide['button_category']) ? $slide['button_category'] : 'all';

                $btn_bg    = !empty($slide['button_bg_color'])   ? $slide['button_bg_color']   : $g_btn_bg;
                $btn_txt   = !empty($slide['button_text_color']) ? $slide['button_text_color'] : $g_btn_txt;
                $btn_hbg   = !empty($slide['button_hover_bg'])   ? $slide['button_hover_bg']   : $g_btn_hbg;
                $btn_htxt  = !empty($slide['button_hover_text']) ? $slide['button_hover_text'] : $g_btn_htxt;
                $title_col = !empty($slide['title_color'])       ? $slide['title_color']       : '';
                $badge_bg  = !empty($slide['badge_color'])       ? $slide['badge_color']       : $g_badge_bg;
                $badge_txt = !empty($slide['badge_text_color'])  ? $slide['badge_text_color']  : '';
        ?>
        <section class="cb-home-slide" data-slide-index="<?php echo $s_idx - 1; ?>">
            <div class="cb-slide-media">
                <?php if ($bg_mode === 'image' || $bg_mode === 'hybrid'): ?>
                <picture>
                    <source media="(max-width: 768px)" srcset="<?php echo esc_url($img_mb); ?>">
                    <img src="<?php echo esc_url($img_dt); ?>" alt="<?php echo esc_attr($slide['title'] ?? 'KOUX'); ?>" class="cb-slide-img" loading="eager" />
                </picture>
                <?php endif; ?>

                <?php if ($bg_mode === 'animated' || $bg_mode === 'hybrid'): ?>
                <div class="cb-slide-anim-bg<?php echo ($bg_mode === 'hybrid') ? ' cb-slide-anim-bg--hybrid' : ''; ?>" data-cb-anim-engine="<?php echo esc_attr($anim_bg); ?>" data-cb-anim-c1="<?php echo esc_attr($anim_col1); ?>" data-cb-anim-c2="<?php echo esc_attr($anim_col2); ?>" data-cb-anim-speed="<?php echo esc_attr($anim_spd); ?>" data-cb-anim-mouse="<?php echo esc_attr($anim_mg); ?>">
                    <canvas class="cb-anim-canvas"></canvas>
                </div>
                <?php endif; ?>

                <?php
                if ($bg_mode === 'animated') {
                    $overlay_style = "background: linear-gradient(180deg, rgba(10,10,10,0.02) 0%, rgba(10,10,10," . round($darkness * 0.25, 2) . ") 50%, rgba(10,10,10," . round($darkness * 0.65, 2) . ") 100%);";
                } else {
                    $overlay_style = "background: linear-gradient(180deg, rgba(10,10,10,0.2) 0%, rgba(10,10,10,{$darkness}) 65%, rgba(10,10,10,0.95) 100%);";
                }
                ?>
                <div class="cb-slide-overlay" style="<?php echo esc_attr($overlay_style); ?>"></div>
            </div>

            <div class="cb-slide-content">
                <?php if (!empty($slide['badge'])): 
                    $badge_styles = [];
                    if (!empty($badge_bg))  $badge_styles[] = "background: {$badge_bg} !important; border-color: {$badge_bg} !important;";
                    if (!empty($badge_txt)) $badge_styles[] = "color: {$badge_txt} !important;";
                    $badge_attr = !empty($badge_styles) ? ' style="' . esc_attr(implode(' ', $badge_styles)) . '"' : '';
                ?>
                    <span class="cb-slide-badge cb-slide-badge--<?php echo esc_attr($b_style); ?>"<?php echo $badge_attr; ?>><?php echo esc_html($slide['badge']); ?></span>
                <?php endif; ?>

                <?php if (!empty($slide['title'])): ?>
                    <h2 class="cb-slide-title"<?php echo !empty($title_col) ? ' style="color:' . esc_attr($title_col) . ' !important;"' : ''; ?>><?php echo esc_html($slide['title']); ?></h2>
                <?php endif; ?>

                <?php if (!empty($slide['description'])): ?>
                    <p class="cb-slide-desc"><?php echo esc_html($slide['description']); ?></p>
                <?php endif; ?>

                <?php if (!empty($slide['button_text'])): 
                    $btn_vars = [];
                    if (!empty($btn_bg))   $btn_vars[] = "--cb-btn-bg: {$btn_bg}; background: {$btn_bg} !important;";
                    if (!empty($btn_txt))  $btn_vars[] = "--cb-btn-text: {$btn_txt}; color: {$btn_txt} !important;";
                    if (!empty($btn_hbg))  $btn_vars[] = "--cb-btn-hbg: {$btn_hbg};";
                    if (!empty($btn_htxt)) $btn_vars[] = "--cb-btn-htext: {$btn_htxt};";
                    $btn_vars_attr = !empty($btn_vars) ? ' style="' . esc_attr(implode(' ', $btn_vars)) . '"' : '';
                ?>
                    <button type="button" class="cb-slide-btn cb-slide-btn--<?php echo esc_attr($btn_style); ?>"<?php echo $btn_vars_attr; ?> onclick="event.stopPropagation(); if(typeof window.KouxAnalytics==='object'){window.KouxAnalytics.track('slide_click',{category:'<?php echo esc_js($btn_cat); ?>'});} if(typeof window.switchCategory==='function'){window.switchCategory('<?php echo esc_js($btn_cat); ?>');}else if(typeof switchCategory==='function'){switchCategory('<?php echo esc_js($btn_cat); ?>');}">
                        <?php echo esc_html($slide['button_text']); ?>
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M5 12h14M12 5l7 7-7 7"/></svg>
                    </button>
                <?php endif; ?>
            </div>
        </section>
        <?php 
            endforeach;
        endif;
        ?>
    </div>
    <?php endif; ?>

    <!-- ─── Catálogo snap-scroll ─────────────────────────────────────────── -->
    <main id="cb-catalog" class="cb-catalog-init<?php echo $dt_contained ? ' cb-catalog--contained' : ''; ?>" role="main" aria-label="Catálogo de productos">

        <?php
        // Parallax Hero Section (solo en inicio y categoría "all")
        $is_home_hero = ($initial_cat_slug === 'all' && (is_front_page() || is_home()));
        if ($is_home_hero):
        ?>
        <div class="cb-row cb-hero-section" style="padding: 0; margin: 0; height: calc(100dvh - var(--cb-header-h)); display: flex; justify-content: center; align-items: flex-end; position: relative; overflow: hidden; border-radius: 0;">
            <!-- Fondo Parallax / Animado -->
            <div class="cb-hero-bg" style="position: absolute; top: 0; left: 0; width: 100%; height: 120%; z-index: 0; will-change: transform; pointer-events: none;">
                <?php if ($hero_bg_mode === 'image' || $hero_bg_mode === 'hybrid'): ?>
                <picture>
                    <source media="(max-width: 768px)" srcset="<?php echo esc_url($hero_img_mb); ?>">
                    <img src="<?php echo esc_url($hero_img_dt); ?>" alt="<?php echo esc_attr($hero_title); ?>" style="width: 100%; height: 100%; object-fit: cover; object-position: center 30%;" id="cb-hero-parallax-img" />
                </picture>
                <?php endif; ?>

                <?php if ($hero_bg_mode === 'animated' || $hero_bg_mode === 'hybrid'): ?>
                <div class="cb-slide-anim-bg cb-hero-anim-bg<?php echo ($hero_bg_mode === 'hybrid') ? ' cb-slide-anim-bg--hybrid' : ''; ?>" data-cb-anim-engine="<?php echo esc_attr($hero_anim_engine); ?>" data-cb-anim-c1="<?php echo esc_attr($hero_anim_color_1); ?>" data-cb-anim-c2="<?php echo esc_attr($hero_anim_color_2); ?>" data-cb-anim-speed="<?php echo esc_attr($hero_anim_speed); ?>" data-cb-anim-mouse="<?php echo esc_attr($hero_anim_mouse_gw); ?>">
                    <canvas class="cb-anim-canvas"></canvas>
                </div>
                <?php endif; ?>

                <div style="position: absolute; top:0; left:0; width:100%; height:100%; background: linear-gradient(0deg, var(--cb-bg) 0%, rgba(10,10,10,<?php echo $hero_darkness * 0.3; ?>) 60%, rgba(10,10,10,<?php echo $hero_darkness; ?>) 100%);"></div>
            </div>
            
            <!-- Contenido Frontal -->
            <div class="cb-hero-content" style="position: relative; z-index: 1; text-align: center; padding-bottom: max(60px, 12vh); width: 100%;">
                <h1 style="font-size: clamp(3rem, 8vw, 6.5rem); font-weight: 600; letter-spacing: 0.15em; text-transform: uppercase; margin: 0; color: #fff; text-shadow: 0 4px 24px rgba(0,0,0,0.8);"><?php echo esc_html($hero_title); ?></h1>
                <?php if (!empty($hero_subtitle)): ?>
                <p style="font-size: clamp(0.9rem, 2vw, 1.2rem); font-weight: 500; opacity: 0.9; letter-spacing: 0.25em; margin-top: 0.5rem; text-shadow: 0 2px 10px rgba(0,0,0,0.8); text-transform: uppercase;"><?php echo esc_html($hero_subtitle); ?></p>
                <?php endif; ?>
            </div>
            
            <script>
                // Simple Parallax Effect on Scroll
                (function(){
                    var catalog = document.getElementById('cb-catalog');
                    var heroImg = document.getElementById('cb-hero-parallax-img');
                    if (catalog && heroImg) {
                        catalog.addEventListener('scroll', function() {
                            var scroll = catalog.scrollTop;
                            if (scroll < window.innerHeight) {
                                heroImg.style.transform = 'translateY(' + (scroll * 0.4) + 'px)';
                            }
                        }, {passive: true});
                    }
                })();
            </script>
        </div>
        <?php endif; ?>

        <?php
        // Agrupar productos en bloques por pantalla (snap targets).
        // En mobile se agrupan en (cols_mb * rows_mb) productos (ej. 2x2 = 4 productos por fila).
        // En desktop se agrupan en (cols_dt * rows_dt) productos (ej. 3x1 = 3 productos por fila).
        $is_mobile_req = wp_is_mobile() || (!empty($_SERVER['HTTP_USER_AGENT']) && preg_match('/Mobile|Android|iPhone|iPad|iPod|IEMobile|Opera Mini/i', $_SERVER['HTTP_USER_AGENT']));
        $chunk_size = $is_mobile_req ? max(1, $cols_mb * $rows_mb) : max(1, $cols_dt * $rows_dt);
        $chunks = array_chunk($products, $chunk_size);
        foreach ($chunks as $row_idx => $row_products):
        ?>
        <div class="cb-row<?php if ($row_idx === 0) echo ' cb-row--active snapped'; ?>" data-row="<?php echo esc_attr($row_idx); ?>">
            <?php foreach ($row_products as $product): ?>
                <?php echo Koux_Catalogo_Beta::render_product_card($product, $cb_opts, $plugin_opts, $is_wholesale, $row_idx < 2); ?>
            <?php endforeach; ?>
        </div>
        <?php endforeach; ?>

        <!-- Sentinel para infinite scroll -->
        <div id="cb-sentinel" style="height: 1px; visibility: hidden; <?php if (!$has_more) echo 'display: none;'; ?>"></div>

        <!-- Loader -->
        <div id="cb-loader" <?php if (!$has_more) echo 'style="display:none"'; ?>>
            <span class="cb-spinner" id="cb-spinner"></span>
            <span id="cb-loader-text">Cargando más productos…</span>
        </div>

    </main>

    <!-- ─── Footer Administrable del Catálogo ──────────────────────────────────── -->
    <?php if ($footer_enabled): ?>
    <footer class="cb-footer">
        <div class="cb-footer-container">
            <?php if ($footer_payments || $footer_shipping): ?>
                <div class="cb-footer-badges">
                    <?php if ($footer_payments): ?>
                        <div class="cb-footer-badge-item">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="1" y="4" width="22" height="16" rx="2" ry="2"/><line x1="1" y1="10" x2="23" y2="10"/></svg>
                            <span>Hasta 6 Cuotas Sin Interés con Mercado Pago</span>
                        </div>
                    <?php endif; ?>
                    <?php if ($footer_shipping): ?>
                        <div class="cb-footer-badge-item">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="1" y="3" width="15" height="13"/><polygon points="16 8 20 8 23 11 23 16 16 16 16 8"/><circle cx="5.5" cy="18.5" r="2.5"/><circle cx="18.5" cy="18.5" r="2.5"/></svg>
                            <span>Envíos a Todo el País</span>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
            
            <!-- Datos de Contacto y Links Legales -->
            <div class="cb-footer-contact" style="margin-top: 24px; margin-bottom: 24px; font-size: 11px; color: rgba(255,255,255,0.65); line-height: 1.8;">
                <p>cueros@koux.com.ar | Malabia 15, Villa Crespo, C.A.B.A., C.P.A: C1414DLA</p>
                <p>Teléfono: (+54) 9 11 2397 7082 | Whatsapp: (+54) 9 11 2397-7082</p>
            </div>
            
            <div class="cb-footer-legal" style="display: flex; justify-content: center; gap: 16px; margin-bottom: 24px; font-size: 11px;">
                <a href="https://www.argentina.gob.ar/produccion/defensadelconsumidor" target="_blank" rel="noopener" style="color: rgba(255,255,255,0.8); text-decoration: underline; text-underline-offset: 2px;">Defensa del Consumidor</a>
                <span style="color: rgba(255,255,255,0.2);">|</span>
                <a href="<?php echo esc_url(home_url('/arrepentimiento')); ?>" style="color: rgba(255,255,255,0.8); text-decoration: underline; text-underline-offset: 2px;">Botón de Arrepentimiento</a>
            </div>

            <p class="cb-footer-copy"><?php echo esc_html($footer_copy); ?></p>
        </div>
    </footer>
    <?php endif; ?>

    <!-- Sentinel para gatillar el Drawer Inferior al scrollear al fondo -->
    <div id="cb-bottom-sentinel" style="height: 10px; width: 100%; visibility: hidden;"></div>

</div>

<!-- ─── Indicador de posición ──────────────────────────────────────────────── -->
<div id="cb-progress" aria-hidden="true"></div>

<!-- ─── Flecha Indicadora de Scroll ────────────────────────────────────────── -->
<?php if ($show_arrow): ?>
<div id="cb-scroll-indicator" class="cb-scroll-indicator cb-scroll-indicator--<?php echo esc_attr($arrow_style); ?>" role="button" aria-label="Deslizar a la siguiente fila">
    <span class="cb-scroll-next-label" id="cb-scroll-next-label"></span>
    <?php if ($arrow_style === 'pill'): ?>
        <span>Deslizá para explorar</span>
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M12 5v14M19 12l-7 7-7-7"/></svg>
    <?php elseif ($arrow_style === 'chevron'): ?>
        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M7 13l5 5 5-5M7 6l5 5 5-5"/></svg>
    <?php else: ?>
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 5v14M19 12l-7 7-7-7"/></svg>
    <?php endif; ?>
</div>
<?php endif; ?>

<!-- ─── Toast ──────────────────────────────────────────────────────────────── -->
<div id="cb-toast" role="status" aria-live="polite"></div>

<?php wp_footer(); ?>

<script data-cfasync="false">
(function() {
    'use strict';

    // ─── Config ──────────────────────────────────────────────────────────────
    window.CB_PAGES_MAP = <?php echo json_encode($all_pages_map, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); ?> || {};

    window.fetchWithRetry = function(url, options, retries) {
        retries = typeof retries !== 'undefined' ? retries : 3;
        var delays = [600, 1200, 2000];
        return new Promise(function(resolve, reject) {
            function attempt(n) {
                var currentAttempt = retries - n;
                var currentDelay = delays[currentAttempt] || 1500;
                
                // Timeout por intento (8 segundos) para evitar bloqueos indefinidos en móviles
                var timeoutId = null;
                var attemptController = null;
                var fetchOpts = Object.assign({}, options);
                
                if (window.AbortController) {
                    attemptController = new AbortController();
                    if (options && options.signal) {
                        options.signal.addEventListener('abort', function() {
                            attemptController.abort();
                        });
                    }
                    fetchOpts.signal = attemptController.signal;
                    timeoutId = setTimeout(function() {
                        attemptController.abort();
                    }, 8000);
                }

                fetch(url, fetchOpts)
                    .then(function(response) {
                        if (timeoutId) clearTimeout(timeoutId);
                        var isAborted = (options && options.signal && options.signal.aborted);
                        if (!response.ok && response.status >= 500 && n > 1 && !isAborted) {
                            setTimeout(function() { attempt(n - 1); }, currentDelay);
                            return;
                        }
                        resolve(response);
                    })
                    .catch(function(err) {
                        if (timeoutId) clearTimeout(timeoutId);
                        var isAborted = false;
                        if (options && options.signal && options.signal.aborted) isAborted = true;
                        if (err.name === 'AbortError' || err.code === 20 || (err.message && err.message.toLowerCase().indexOf('abort') !== -1)) {
                            // Si fue abortado por timeout interno y quedan reintentos, reintentamos
                            if (attemptController && attemptController.signal.aborted && !(options && options.signal && options.signal.aborted) && n > 1) {
                                setTimeout(function() { attempt(n - 1); }, currentDelay);
                                return;
                            }
                            isAborted = true;
                        }
                        
                        if (n === 1 || isAborted) {
                            return reject(err);
                        }
                        setTimeout(function() { attempt(n - 1); }, currentDelay);
                    });
            }
            attempt(retries);
        });
    };

    var AJAX_URL    = (function() {
        if (typeof window !== 'undefined' && window.location && window.location.origin) {
            return window.location.origin + '/wp-admin/admin-ajax.php';
        }
        var u = <?php echo json_encode($ajax_url); ?> || '/wp-admin/admin-ajax.php';
        if (window.location.protocol === 'https:' && u.indexOf('http://') === 0) {
            u = u.replace('http://', 'https://');
        }
        return u;
    })();
    var NONCE       = <?php echo json_encode($ajax_nonce); ?>;
    var PER_PAGE    = <?php echo intval($per_page); ?>;
    var DESIGN        = <?php echo json_encode($design); ?>;
    var SINGLE_DESIGN = <?php echo json_encode($single_design); ?>;
    var COLS_DT     = <?php echo intval($cols_dt); ?>;
    var COLS_MB     = <?php echo intval($cols_mb); ?>;
    var ROWS_DT     = <?php echo intval($rows_dt); ?>;
    var ROWS_MB     = <?php echo intval($rows_mb); ?>;
    var TEXT_ANIM   = <?php echo json_encode($text_anim); ?>;
    var GAL_TRANS   = <?php echo json_encode($gal_trans); ?>;
    var INTRO_BNC   = <?php echo $intro_bnc ? 'true' : 'false'; ?>;
    var ARROW_HIDE  = <?php echo $arrow_hide ? 'true' : 'false'; ?>;
    var AUTO_GAL_DT = <?php echo $auto_gal_dt ? 'true' : 'false'; ?>;
    var AUTO_GAL_MB = <?php echo $auto_gal_mb ? 'true' : 'false'; ?>;
    var AUTO_INT    = <?php echo intval($auto_int); ?>;
    var HORIZ_SWIPE = <?php echo $horiz_swipe ? 'true' : 'false'; ?>;
    var EDGE_ARROWS = <?php echo $edge_arrows ? 'true' : 'false'; ?>;
    var EDGE_AUTOCOLLAPSE = <?php echo $edge_autocollapse ? 'true' : 'false'; ?>;
    var INTRO_WIGGLE= <?php echo $intro_wiggle ? 'true' : 'false'; ?>;
    var CAT_TRANS_DUR = <?php echo json_encode($cat_trans_dur); ?>;
    var PRICE_MERGE_DELAY = <?php echo intval($price_merge_delay); ?>;
    var PRICE_UNMERGE_TIMEOUT = <?php echo intval($price_unmerge_to); ?>;
    var PRICE_FOLD_DIR = <?php echo json_encode($price_fold_dir); ?>;
    var EDGE_COLLAPSE_TIMEOUT = <?php echo intval($edge_collapse_to); ?>;
    var TITLE_OVERLAY = <?php echo $title_overlay ? 'true' : 'false'; ?>;
    var LOGO_DT_MERGE = <?php echo $logo_dt_merge ? 'true' : 'false'; ?>;
    var LOGO_MB_MERGE = <?php echo $logo_mb_merge ? 'true' : 'false'; ?>;
    var LOGO_MERGE    = <?php echo ($logo_dt_merge || $logo_mb_merge) ? 'true' : 'false'; ?>;
    var LOGO_INTERACT_M = <?php echo json_encode($logo_interact_m); ?>;
    var LOGO_MB_AUTOCOLLAPSE = <?php echo $logo_mb_autocollapse ? 'true' : 'false'; ?>;
    var LOGO_MB_COL_DELAY    = <?php echo intval($logo_mb_col_delay); ?>;
    var LOGO_MB_PERM_COLLAPSE = <?php echo $logo_mb_perm_collapse ? 'true' : 'false'; ?>;
    var INTRO_MODE_DT = <?php echo json_encode($intro_mode_dt); ?>;
    var INTRO_MODE_MB = <?php echo json_encode($intro_mode_mb); ?>;
    var HOME_URL      = <?php echo json_encode(wp_make_link_relative(home_url('/'))); ?>;
    var IS_ROOT_HOME  = <?php echo !empty($is_root_home) ? 'true' : 'false'; ?>;
    var IS_WHOLESALE       = <?php echo !empty($is_wholesale) ? 'true' : 'false'; ?>;
    var WHOLESALE_SLUG     = <?php echo json_encode($ws_slug); ?>;
    var WHOLESALE_DISCOUNT = <?php echo intval($ws_discount); ?>;
    var WHOLESALE_LABEL    = <?php echo json_encode($ws_label); ?>;
    var WHOLESALE_COLOR    = <?php echo json_encode($ws_color); ?>;
    var WHOLESALE_BASE_URL = <?php echo json_encode(wp_make_link_relative(home_url('/' . $ws_slug . '/'))); ?>;
    window.IS_WHOLESALE    = IS_WHOLESALE;
    window.WHOLESALE_SLUG  = WHOLESALE_SLUG;
    window.WHOLESALE_BASE_URL = WHOLESALE_BASE_URL;
    var IS_CART_DISABLED = <?php echo (!empty($cart_disabled_val) || empty($cart_is_active)) ? 'true' : 'false'; ?>;
    window.IS_CART_DISABLED = IS_CART_DISABLED;
    var LOGO_ORDER    = <?php echo intval($logo_order); ?>;
    var LOGO_LABEL    = <?php echo json_encode($logo_label); ?>;
    var CART_ORDER    = <?php echo intval($cart_order); ?>;
    var CART_LABEL    = <?php echo json_encode($cart_label); ?>;
    var INDEX_ORDER   = <?php echo intval($index_cfg['order'] ?? 0); ?>;
    var INDEX_LABEL   = <?php echo json_encode(!empty($index_cfg['label']) ? $index_cfg['label'] : 'Inicio'); ?>;
    var INDEX_ENABLED = <?php echo !empty($index_cfg['enabled']) ? 'true' : 'false'; ?>;

    var edgeCollapseTimer = null;
    var logoMobileTimer   = null;

    function safePushState(stateObj, title, url) {
        if (!window.history || !window.history.pushState) return;
        try {
            var safeUrl = url;
            if (safeUrl && typeof safeUrl === 'string') {
                try {
                    var parsed = new URL(safeUrl, window.location.origin);
                    safeUrl = parsed.pathname + parsed.search + parsed.hash;
                } catch(e2) {
                    safeUrl = safeUrl.replace(/^https?:\/\/[^\/]+/i, '');
                }
            }
            window.history.pushState(stateObj, title || '', safeUrl);
        } catch(e) {
            console.warn('safePushState error caught & prevented:', e);
        }
    }

    function safeReplaceState(stateObj, title, url) {
        if (!window.history || !window.history.replaceState) return;
        try {
            var safeUrl = url;
            if (safeUrl && typeof safeUrl === 'string') {
                try {
                    var parsed = new URL(safeUrl, window.location.origin);
                    safeUrl = parsed.pathname + parsed.search + parsed.hash;
                } catch(e2) {
                    safeUrl = safeUrl.replace(/^https?:\/\/[^\/]+/i, '');
                }
            }
            window.history.replaceState(stateObj, title || '', safeUrl);
        } catch(e) {
            console.warn('safeReplaceState error caught & prevented:', e);
        }
    }

    // ─── Motor de Telemetría KouxAnalytics (Telemetría Propia & Event Bus) ────
    var KouxAnalytics = (function() {
        'use strict';
        var cfg = window.KOUX_ANALYTICS_CONFIG || { enabled: true, ajax_url: '/wp-admin/admin-ajax.php' };

        // 1. Session ID persistence
        var SESSION_KEY = 'koux_spa_session_id';
        var sessionId = '';
        try {
            sessionId = sessionStorage.getItem(SESSION_KEY);
            if (!sessionId) {
                sessionId = 'ks_' + Date.now().toString(36) + '_' + Math.random().toString(36).substring(2, 9);
                sessionStorage.setItem(SESSION_KEY, sessionId);
            }
        } catch(e) {
            sessionId = 'ks_' + Date.now().toString(36);
        }

        // 2. UTM capture & persistence
        var UTM_KEY = 'koux_spa_utms';
        var utms = {};
        try {
            var savedUtms = sessionStorage.getItem(UTM_KEY);
            if (savedUtms) {
                utms = JSON.parse(savedUtms);
            }
        } catch(e) {}

        try {
            var urlParams = new URLSearchParams(window.location.search);
            var hasNew = false;
            ['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term'].forEach(function(k) {
                var val = urlParams.get(k);
                if (val) {
                    utms[k] = val;
                    hasNew = true;
                }
            });
            if (hasNew) {
                sessionStorage.setItem(UTM_KEY, JSON.stringify(utms));
            }
        } catch(e) {}

        // 3. Device and Browser detection
        function detectDevice() {
            var ua = navigator.userAgent || '';
            var isMobile = /Android|webOS|iPhone|iPod|BlackBerry|IEMobile|Opera Mini/i.test(ua);
            var isTablet = /iPad|Tablet|PlayBook/i.test(ua) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
            var devType = isTablet ? 'tablet' : (isMobile ? 'mobile' : 'desktop');

            var os = 'Unknown';
            if (/iPhone|iPad|iPod/i.test(ua)) os = 'iOS';
            else if (/Android/i.test(ua)) os = 'Android';
            else if (/Macintosh|Mac OS X/i.test(ua)) os = 'macOS';
            else if (/Windows NT/i.test(ua)) os = 'Windows';
            else if (/Linux/i.test(ua)) os = 'Linux';

            var browser = 'Other';
            if (/CriOS|Chrome/i.test(ua) && !/Edge|Edg|OPR/i.test(ua)) browser = 'Chrome';
            else if (/Safari/i.test(ua) && !/Chrome|CriOS/i.test(ua)) browser = 'Safari';
            else if (/Firefox|FxiOS/i.test(ua)) browser = 'Firefox';
            else if (/Edg/i.test(ua)) browser = 'Edge';

            return {
                device_type: devType,
                os_name: os,
                browser: browser,
                screen_w: window.screen ? window.screen.width : window.innerWidth
            };
        }

        var devInfo = detectDevice();

        // 4. Send Event to WordPress MySQL Database
        function sendEvent(eventType, payload) {
            if (!cfg.enabled) return;
            payload = payload || {};
            var data = {
                event_type: eventType,
                session_id: sessionId,
                utm_source: utms.utm_source || '',
                utm_medium: utms.utm_medium || '',
                utm_campaign: utms.utm_campaign || '',
                utm_content: utms.utm_content || '',
                device_type: devInfo.device_type,
                os_name: devInfo.os_name,
                browser: devInfo.browser,
                screen_w: devInfo.screen_w,
                page_url: window.location.href,
                referrer: document.referrer || '',
                product_id: payload.product_id || null,
                product_name: payload.product_name || '',
                category: payload.category || '',
                duration_ms: payload.duration_ms || null,
                value_ars: payload.value_ars || null,
                meta: payload.meta || null
            };

            var endpoint = (cfg.ajax_url || '/wp-admin/admin-ajax.php') + '?action=koux_spa_event';
            var jsonStr = JSON.stringify(data);

            try {
                if (navigator.sendBeacon) {
                    var blob = new Blob([jsonStr], { type: 'application/json' });
                    navigator.sendBeacon(endpoint, blob);
                } else if (window.fetch) {
                    fetchWithRetry(endpoint, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: jsonStr,
                        keepalive: true
                    }).catch(function() {});
                }
            } catch(e) {}
        }

        // 5. Unified Track Method (Internal Telemetry + GA4 + Meta Pixel + GTM + Clarity)
        function track(eventType, payload) {
            payload = payload || {};
            // Telemetría nativa
            sendEvent(eventType, payload);

            // Google Analytics 4
            if (typeof window.gtag === 'function') {
                try {
                    if (eventType === 'page_view') {
                        window.gtag('event', 'page_view', { page_location: window.location.href });
                    } else if (eventType === 'product_view') {
                        window.gtag('event', 'view_item', {
                            items: [{ item_id: payload.product_id, item_name: payload.product_name, item_category: payload.category, price: payload.value_ars }]
                        });
                    } else if (eventType === 'add_to_cart') {
                        window.gtag('event', 'add_to_cart', {
                            items: [{ item_id: payload.product_id, item_name: payload.product_name, item_category: payload.category, price: payload.value_ars }]
                        });
                    } else if (eventType === 'checkout_start') {
                        window.gtag('event', 'begin_checkout', { value: payload.value_ars, currency: 'ARS' });
                    }
                } catch(e) {}
            }

            // Google Tag Manager dataLayer
            if (window.dataLayer && Array.isArray(window.dataLayer)) {
                try {
                    window.dataLayer.push({
                        event: 'koux_' + eventType,
                        product_id: payload.product_id,
                        product_name: payload.product_name,
                        category: payload.category,
                        value: payload.value_ars
                    });
                } catch(e) {}
            }

            // Meta Pixel (Facebook / Instagram)
            if (typeof window.fbq === 'function') {
                try {
                    if (eventType === 'page_view') {
                        window.fbq('track', 'PageView');
                    } else if (eventType === 'product_view') {
                        window.fbq('track', 'ViewContent', {
                            content_ids: [payload.product_id],
                            content_name: payload.product_name,
                            content_category: payload.category,
                            value: payload.value_ars,
                            currency: 'ARS'
                        });
                    } else if (eventType === 'add_to_cart') {
                        window.fbq('track', 'AddToCart', {
                            content_ids: [payload.product_id],
                            content_name: payload.product_name,
                            value: payload.value_ars,
                            currency: 'ARS'
                        });
                    } else if (eventType === 'checkout_start') {
                        window.fbq('track', 'InitiateCheckout', {
                            value: payload.value_ars,
                            currency: 'ARS'
                        });
                    }
                } catch(e) {}
            }

            // Microsoft Clarity Custom Events
            if (typeof window.clarity === 'function') {
                try {
                    window.clarity('event', eventType);
                    if (payload.product_name) {
                        window.clarity('set', 'last_product', payload.product_name);
                    }
                } catch(e) {}
            }
        }

        return {
            track: track,
            sendEvent: sendEvent,
            detectDevice: detectDevice,
            getSessionId: function() { return sessionId; }
        };
    })();
    window.KouxAnalytics = KouxAnalytics;

    var _kaProductStartTime = 0;
    var _kaCurrentProductId = null;
    var _kaCurrentProductName = '';

    // ─── Touch: Feedback Háptico Premium (Vibración) ──────────────────────────
    function triggerHaptic(type) {
        if (typeof navigator === 'undefined' || typeof navigator.vibrate !== 'function') return;
        try {
            if (type === 'light') {
                navigator.vibrate(50); // Incrementado para asegurar activación en motores lineales lentos
            } else if (type === 'medium') {
                navigator.vibrate(80); // Fuerte feedback de preparación
            } else if (type === 'switch' || type === 'success') {
                navigator.vibrate([60, 50, 60]); // Doble pulso robusto
            }
        } catch (err) {}
    }

    function updateHeaderLogoMerged(isScrolled) {
        var isMobile = (window.innerWidth < 768);
        var mergeActive = isMobile ? LOGO_MB_MERGE : LOGO_DT_MERGE;
        var headerEl = document.getElementById('cb-header');
        if (!headerEl) return;

        if (!mergeActive) {
            headerEl.classList.remove('cb-logo-merged');
            return;
        }

        if (LOGO_INTERACT_M === 'click_toggle') return; // En modo manual por click no se fuerza por scroll

        var shouldMerge = isScrolled;
        if (isMobile && LOGO_MB_PERM_COLLAPSE) {
            if (headerEl.classList.contains('cb-logo-merged')) {
                shouldMerge = true;
            }
        }
        headerEl.classList.toggle('cb-logo-merged', shouldMerge);
    }

    function scheduleLogoMobileCollapse() {
        if (!LOGO_MB_AUTOCOLLAPSE || !LOGO_MB_MERGE || window.innerWidth >= 768) return;
        var headerEl = document.getElementById('cb-header');
        if (!headerEl) return;

        clearTimeout(logoMobileTimer);
        logoMobileTimer = setTimeout(function() {
            headerEl.classList.add('cb-logo-merged');
        }, LOGO_MB_COL_DELAY);
    }

    function resetEdgeArrowCollapseTimer(wasCollapsed) {
        if (!EDGE_AUTOCOLLAPSE) return;
        var prevBtn = document.getElementById('cb-edge-prev');
        var nextBtn = document.getElementById('cb-edge-next');
        if (!prevBtn && !nextBtn) return;

        if (prevBtn) prevBtn.classList.remove('collapsed');
        if (nextBtn) nextBtn.classList.remove('collapsed');

        clearTimeout(edgeCollapseTimer);
        var delay = wasCollapsed ? 400 : EDGE_COLLAPSE_TIMEOUT;
        edgeCollapseTimer = setTimeout(function() {
            if (prevBtn) prevBtn.classList.add('collapsed');
            if (nextBtn) nextBtn.classList.add('collapsed');
        }, delay);
    }

    // ─── Estado ───────────────────────────────────────────────────────────────
    var state = {
        currentCategory: <?php echo json_encode($initial_cat_slug); ?>,
        page: 1,
        loading: false,
        hasMore: <?php echo $has_more ? 'true' : 'false'; ?>,
        totalRows: <?php echo count($chunks); ?>,
        currentRow: 0,
        hasScrolledPastFirst: false,
    };

    var currentAbortController = null;
    var categoryProductsCache = {};
    var CAT_CACHE_VERSION = '20261116_v4';

    // Purgar versiones antiguas o sin versionar de localStorage para evitar mezclas de productos obsoletos
    try {
        if (window.localStorage) {
            for (var lsi = localStorage.length - 1; lsi >= 0; lsi--) {
                var lk = localStorage.key(lsi);
                if (lk && lk.indexOf('koux_cat_cache_') === 0 && lk.indexOf('koux_cat_cache_' + CAT_CACHE_VERSION) === -1) {
                    localStorage.removeItem(lk);
                }
            }
        }
    } catch(e) {}

    // ─── DOM refs ─────────────────────────────────────────────────────────────
    var catalog  = document.getElementById('cb-catalog');
    var progress = document.getElementById('cb-progress');
    var toast    = document.getElementById('cb-toast');
    var sentinel = document.getElementById('cb-sentinel');
    if (!sentinel && catalog) {
        sentinel = document.createElement('div');
        sentinel.id = 'cb-sentinel';
        sentinel.style.height = '1px';
        sentinel.style.visibility = 'hidden';
        catalog.appendChild(sentinel);
    }
    var spinner  = document.getElementById('cb-spinner');
    var loader   = document.getElementById('cb-loader');

    // ─── SSR Cache Hydration ──────────────────────────────────────────────────
    // Hidratar la caché en memoria con las tarjetas de productos renderizadas por PHP en la carga inicial
    (function hydrateInitialCategory() {
        var initCat = <?php echo json_encode(!empty($initial_cat_slug) ? $initial_cat_slug : (!empty($nav_items) ? reset($nav_items)->slug : 'all')); ?>;
        if (!initCat) initCat = 'all';
        if (!catalog) return;
        var cards = catalog.querySelectorAll('.cb-card');
        if (cards.length > 0) {
            var tempContainer = document.createElement('div');
            cards.forEach(function(c) {
                tempContainer.appendChild(c.cloneNode(true));
            });
            categoryProductsCache[initCat] = {
                html: tempContainer.innerHTML,
                hasMore: <?php echo $has_more ? 'true' : 'false'; ?>
            };
        }
    })();

    // ─── Toast & HUD ──────────────────────────────────────────────────────────
    var toastTimer;
    function showToast(msg) {
        toast.textContent = msg;
        toast.classList.add('show');
        clearTimeout(toastTimer);
        toastTimer = setTimeout(function() { toast.classList.remove('show'); }, 2200);
    }

    var SHOW_CAT_HUD = <?php echo $show_category_hud ? 'true' : 'false'; ?>;
    function showCategoryHUD(name) {
        if (!SHOW_CAT_HUD || document.body.classList.contains('cb-checkout-open')) return;
        var hud = document.getElementById('cb-cat-hud');
        if (!hud) return;
        hud.textContent = name;
        hud.classList.add('show');
        clearTimeout(hud._timer);
        hud._timer = setTimeout(function() {
            hud.classList.remove('show');
        }, 1200);
    }

    function getPillBaseText(pill) {
        if (!pill) return '';
        var clone = pill.cloneNode(true);
        var crumb = clone.querySelector('.cb-pill-crumb');
        if (crumb) crumb.remove();
        return clone.textContent.trim();
    }

    // ─── Secuencia Unificada de Navegación (Posición Relativa de Inicio, Pestañas y Carrito) ─
    function getNavigationSequence() {
        var pills = Array.from(document.querySelectorAll('.cb-cat-pill'));
        var hasIndexPill = pills.some(function(p) { return p.dataset.slug === 'index'; });

        var items = [];

        pills.forEach(function(p, i) {
            items.push({
                type: p.dataset.slug === 'index' ? 'index' : 'pill',
                pill: p,
                pillIdx: i,
                name: getPillBaseText(p),
                slug: p.dataset.slug,
                order: parseInt(p.dataset.order || 0, 10)
            });
        });

        if (!hasIndexPill) {
            var effectiveOrder = (typeof LOGO_ORDER !== 'undefined') ? LOGO_ORDER : INDEX_ORDER;
            var effectiveLabel = (typeof LOGO_LABEL !== 'undefined' && LOGO_LABEL) ? LOGO_LABEL : (INDEX_LABEL || 'Inicio');
            items.push({
                type: 'index',
                pill: null,
                pillIdx: -1,
                name: effectiveLabel,
                slug: 'index',
                order: effectiveOrder
            });
        }

        var cartBtn = document.getElementById('cb-cart');
        if (cartBtn && (!window.IS_CART_DISABLED || window.IS_CART_DISABLED === false)) {
            var cartOrder = parseInt(cartBtn.style.order || cartBtn.getAttribute('data-order') || (typeof CART_ORDER !== 'undefined' ? CART_ORDER : 999), 10);
            var cartLabel = (typeof CART_LABEL !== 'undefined' && CART_LABEL) ? CART_LABEL : 'Carrito';
            items.push({
                type: 'cart',
                pill: null,
                pillIdx: -1,
                cartBtn: cartBtn,
                name: cartLabel,
                slug: 'cart',
                order: cartOrder
            });
        }

        // Ordenar todos los elementos según su 'order' ascendente
        items.sort(function(a, b) {
            return a.order - b.order;
        });

        return items;
    }

    function getCurrentSeqIndex(seq) {
        if (!seq || seq.length === 0) return -1;

        // 1. Si el carrito lateral está abierto
        var sideCart = document.getElementById('cb-side-cart');
        if (sideCart && sideCart.classList.contains('open')) {
            var cartIdx = seq.findIndex(function(it) { return it.type === 'cart'; });
            if (cartIdx !== -1) return cartIdx;
        }

        // 2. Si la página lateral (drawer iframe) está abierta
        var sidePage = document.getElementById('cb-side-page');
        if (sidePage && sidePage.classList.contains('open')) {
            var activePill = document.querySelector('.cb-cat-pill.active');
            if (activePill) {
                var idx = seq.findIndex(function(it) { return it.pill === activePill || it.slug === activePill.dataset.slug; });
                if (idx !== -1) return idx;
            }
        }

        // 3. Píldora activa normal en el catálogo
        var activePill = document.querySelector('.cb-cat-pill.active');
        if (activePill) {
            var idx = seq.findIndex(function(it) { return it.pill === activePill || it.slug === activePill.dataset.slug; });
            if (idx !== -1) return idx;
        }

        // 4. Portada / Inicio activo (Home canvas o logo activo)
        var logoEl = document.getElementById('cb-logo');
        var homeCanvas = document.getElementById('cb-home-canvas');
        var isHomeOpen = homeCanvas && !homeCanvas.classList.contains('hidden');
        var isHomeActive = (logoEl && logoEl.classList.contains('active')) || isHomeOpen;

        if (isHomeActive || !activePill) {
            var homeIdx = seq.findIndex(function(it) { return it.type === 'index'; });
            if (homeIdx !== -1) return homeIdx;
        }

        return 0;
    }

    function navigateToSeqItem(item) {
        if (!item) return;
        if (item.type === 'index') {
            openSideIndex();
            if (typeof showCategoryHUD === 'function') showCategoryHUD(item.name || 'Inicio');
            if (typeof updateEdgeArrows === 'function') updateEdgeArrows();
        } else if (item.type === 'cart') {
            var cartBtn = document.getElementById('cb-cart');
            if (cartBtn) {
                cartBtn.click();
            } else if (typeof openSideCart === 'function') {
                openSideCart();
            }
            if (typeof showCategoryHUD === 'function') showCategoryHUD(item.name || 'Carrito');
            if (typeof updateEdgeArrows === 'function') updateEdgeArrows();
        } else if (item.pill) {
            item.pill.click();
        }
    }

    // ─── Actualizar Flechas Indicadoras Flotantes de Orilla ────────────────────
    function updateEdgeArrows(wasCollapsed) {
        if (!EDGE_ARROWS) return;
        var prevBtn = document.getElementById('cb-edge-prev');
        var nextBtn = document.getElementById('cb-edge-next');
        if (!prevBtn || !nextBtn) return;

        var checkoutDrawer = document.getElementById('cb-checkout-view');
        var isCheckoutOpen = checkoutDrawer && checkoutDrawer.classList.contains('open');

        if (isCheckoutOpen) {
            prevBtn.classList.add('hidden');
            nextBtn.classList.add('hidden');
            return;
        }

        var seq = getNavigationSequence();
        if (seq.length === 0) {
            prevBtn.classList.add('hidden');
            nextBtn.classList.add('hidden');
            return;
        }

        var currentSeqIdx = getCurrentSeqIndex(seq);
        var prevSeqIdx = (currentSeqIdx > 0) ? currentSeqIdx - 1 : seq.length - 1;
        var nextSeqIdx = (currentSeqIdx < seq.length - 1) ? currentSeqIdx + 1 : 0;

        var prevTarget = seq[prevSeqIdx];
        var nextTarget = seq[nextSeqIdx];

        var prevLbl = prevBtn.querySelector('.cb-edge-label');
        if (prevLbl) prevLbl.textContent = prevTarget ? (prevTarget.name || 'Anterior') : 'Anterior';
        prevBtn.classList.remove('hidden');

        var nextLbl = nextBtn.querySelector('.cb-edge-label');
        if (nextLbl) nextLbl.textContent = nextTarget ? (nextTarget.name || 'Siguiente') : 'Siguiente';
        nextBtn.classList.remove('hidden');

        resetEdgeArrowCollapseTimer(wasCollapsed);
    }

    // ─── Progress dots ────────────────────────────────────────────────────────
    function buildProgressDots() {
        var rows = catalog.querySelectorAll('.cb-row');
        progress.innerHTML = '';
        rows.forEach(function(_, i) {
            var dot = document.createElement('div');
            dot.className = 'cb-dot' + (i === 0 ? ' active' : '');
            dot.dataset.row = i;
            progress.appendChild(dot);
        });
    }

    function updateProgressDots(rowIdx) {
        progress.querySelectorAll('.cb-dot').forEach(function(dot, i) {
            dot.classList.toggle('active', i === rowIdx);
        });
    }

    var snapObserver;
    var priceMergeTimer = null;
    var lastMergedRow = -1;

    function mergePricesInRow(row) {
        row.querySelectorAll('.cb-price-block').forEach(function(block) {
            block.classList.add('cb-price-merged');
        });
    }

    function unmergePricesInRow(row) {
        row.querySelectorAll('.cb-price-block').forEach(function(block) {
            block.classList.remove('cb-price-merged');
        });
    }

    function triggerPriceMerge(row, rowIdx) {
        if (!row) return;

        var isNewRow = (rowIdx !== lastMergedRow);
        var hasMergedBlock = !!row.querySelector('.cb-price-merged');
        var hasUnmergedBlock = !!row.querySelector('.cb-price-block:not(.cb-price-merged)');

        if (PRICE_FOLD_DIR === 'merged_to_unmerged') {
            // Modo Inverso: Comienza PLEGADO (merged) -> se DESPLIEGA (unmerged) tras delay
            catalog.querySelectorAll('.cb-row').forEach(function(r) {
                if (r !== row) mergePricesInRow(r);
            });

            if (isNewRow || hasMergedBlock) {
                clearTimeout(priceMergeTimer);
                lastMergedRow = rowIdx;

                setTimeout(function() {
                    unmergePricesInRow(row);
                }, PRICE_MERGE_DELAY);

                priceMergeTimer = setTimeout(function() {
                    mergePricesInRow(row);
                    lastMergedRow = -1;
                }, PRICE_UNMERGE_TIMEOUT);
            }
        } else {
            // Modo Normal: Comienza DESPLEGADO (unmerged) -> se PLEGA (merged) tras delay
            catalog.querySelectorAll('.cb-row').forEach(function(r) {
                if (r !== row) unmergePricesInRow(r);
            });

            if (isNewRow || hasUnmergedBlock) {
                clearTimeout(priceMergeTimer);
                lastMergedRow = rowIdx;

                setTimeout(function() {
                    mergePricesInRow(row);
                }, PRICE_MERGE_DELAY);

                priceMergeTimer = setTimeout(function() {
                    unmergePricesInRow(row);
                    lastMergedRow = -1;
                }, PRICE_UNMERGE_TIMEOUT);
            }
        }
    }

    function initSnapObserver() {
        if (snapObserver) snapObserver.disconnect();

        var rows = catalog.querySelectorAll('.cb-row');
        snapObserver = new IntersectionObserver(function(entries) {
            entries.forEach(function(entry) {
                if (entry.isIntersecting && entry.intersectionRatio > 0.4) {
                    var rowIdx = parseInt(entry.target.dataset.row, 10);
                    state.currentRow = rowIdx;
                    updateProgressDots(rowIdx);

                    rows.forEach(function(r) {
                        r.classList.remove('snapping', 'snapped', 'cb-row--active');
                    });
                    entry.target.classList.add('snapped', 'cb-row--active');

                    // Animar merge/despliegue de precios al enfocar fila
                    triggerPriceMerge(entry.target, rowIdx);

                    // Lógica de Logo Merge en Header
                    updateHeaderLogoMerged(rowIdx > 0 || (catalog && catalog.scrollTop > 30));

                    // Lógica de flecha indicadora de scroll vertical
                    var scrollArrow = document.getElementById('cb-scroll-indicator');
                    if (scrollArrow) {
                        if (ARROW_HIDE) {
                            if (rowIdx > 0) {
                                scrollArrow.classList.add('hidden');
                            } else {
                                scrollArrow.classList.remove('hidden');
                            }
                        } else {
                            var isLastRow = (rowIdx >= state.totalRows - 1) && !state.hasMore;
                            if (isLastRow) {
                                scrollArrow.classList.add('hidden');
                            } else {
                                scrollArrow.classList.remove('hidden');
                            }
                        }
                    }
                }
            });
        }, {
            root: catalog,
            threshold: 0.4,
        });

        var allAnimClasses = [
            'cb-anim-none', 'cb-anim-slide_fade', 'cb-anim-blur_in', 'cb-anim-mask_reveal',
            'cb-anim-price_unfold', 'cb-anim-elastic_pop', 'cb-anim-typewriter_glow',
            'cb-anim-flip_3d', 'cb-anim-shine_sweep', 'cb-anim-title_overlay'
        ];
        rows.forEach(function(row) {
            row.querySelectorAll('.cb-card').forEach(function(card) {
                allAnimClasses.forEach(function(cls) { card.classList.remove(cls); });
                if (TEXT_ANIM) {
                    card.classList.add('cb-anim-' + TEXT_ANIM);
                }
                if (GAL_TRANS && !card.classList.contains('cb-gal-' + GAL_TRANS)) {
                    card.classList.add('cb-gal-' + GAL_TRANS);
                }
            });
            snapObserver.observe(row);
        });

        // Garantizar activación y despliegue inicial en la fila activa/primera fila al cargar o re-inicializar
        var initialRow = catalog.querySelector('.cb-row[data-row="' + state.currentRow + '"]') || catalog.querySelector('.cb-row');
        if (initialRow) {
            initialRow.classList.add('cb-row--active', 'snapped');
            triggerPriceMerge(initialRow, state.currentRow || 0);
        }
    }

    // Scroll listener en catálogo para efecto estirado de flecha y logo merge fluido
    var scrollStretchTimer = null;
    var catalogScrollTicking = false;
    if (catalog) {
        var indicator = document.getElementById('cb-scroll-indicator');
        var headerEl  = document.getElementById('cb-header');
        catalog.addEventListener('scroll', function() {
            if (!catalogScrollTicking) {
                window.requestAnimationFrame(function() {
                    if (indicator) {
                        indicator.classList.add('cb-scroll-stretching');
                        clearTimeout(scrollStretchTimer);
                        scrollStretchTimer = setTimeout(function() {
                            indicator.classList.remove('cb-scroll-stretching');
                        }, 150);
                    }

                    if (headerEl) {
                        var isScrolled = catalog.scrollTop > 30 || state.currentRow > 0;
                        headerEl.classList.toggle('is-scrolled', isScrolled);
                        updateHeaderLogoMerged(isScrolled);
                    }
                    catalogScrollTicking = false;
                });
                catalogScrollTicking = true;
            }
        }, { passive: true });
    }

    // Scroll listener en barra de categorías para estiramiento y re-pliegue rápido de flechas laterales
    var categoriesNav = document.getElementById('cb-categories');
    var categoryScrollTimer = null;
    var categoryScrollTicking = false;
    if (categoriesNav) {
        var prevBtn = document.getElementById('cb-edge-prev');
        var nextBtn = document.getElementById('cb-edge-next');
        categoriesNav.addEventListener('scroll', function() {
            if (!categoryScrollTicking) {
                window.requestAnimationFrame(function() {
                    if (prevBtn) prevBtn.classList.add('cb-edge-stretching');
                    if (nextBtn) nextBtn.classList.add('cb-edge-stretching');

                    clearTimeout(categoryScrollTimer);
                    categoryScrollTimer = setTimeout(function() {
                        if (prevBtn) prevBtn.classList.remove('cb-edge-stretching');
                        if (nextBtn) nextBtn.classList.remove('cb-edge-stretching');
                        resetEdgeArrowCollapseTimer(true);
                    }, 200);
                    categoryScrollTicking = false;
                });
                categoryScrollTicking = true;
            }
        }, { passive: true });
    }

    // ─── Cambiar Categoría / Navegar a Páginas o Módulos ─────────────────────
    function switchCategory(pillEl, direction, fromPopstate) {
        var logoEl = document.getElementById('cb-logo');
        var homeCanvas = document.getElementById('cb-home-canvas');
        var sidePage = document.getElementById('cb-side-page');
        var viewDrawer = document.getElementById('cb-product-view');
        var checkoutDrawer = document.getElementById('cb-checkout-view');
        var sideCart = document.getElementById('cb-side-cart');
        
        var isHomeOpen = (homeCanvas && !homeCanvas.classList.contains('hidden'));
        var isLogoActive = (logoEl && logoEl.classList.contains('active'));
        var isSidePageOpen = (sidePage && sidePage.classList.contains('open'));
        var isProductOpen = (viewDrawer && viewDrawer.classList.contains('open'));
        var isCheckoutOpen = (checkoutDrawer && checkoutDrawer.classList.contains('open'));
        var isCartOpen = (sideCart && sideCart.classList.contains('open'));

        // Cerrar modales auxiliares si estaban abiertos
        if (isCheckoutOpen && typeof closeCheckoutView === 'function') closeCheckoutView(true);
        if (isCartOpen && typeof closeSideCart === 'function') closeSideCart();
        if (isProductOpen && typeof closeProductView === 'function') closeProductView(true);
        if (typeof closeSideIndex === 'function') closeSideIndex();
        if (typeof closeSidePage === 'function') closeSidePage();

        // Caso 1: Se pasó un string (ej: 'buzos', 'page_148', 'prontera_galeria', 'all', 'https://...')
        if (typeof pillEl === 'string') {
            var rawTarget = pillEl.trim();
            var targetSlug = rawTarget.toLowerCase();

            // A) URL directa
            if (rawTarget.indexOf('http://') === 0 || rawTarget.indexOf('https://') === 0 || rawTarget.indexOf('/') === 0) {
                if (typeof closeNativeHome === 'function') closeNativeHome();
                if (typeof openSidePage === 'function') openSidePage(rawTarget);
                return;
            }

            // B) Mapeo en CB_PAGES_MAP (Páginas WP y Módulos Virtuales)
            if (window.CB_PAGES_MAP) {
                var pInfo = window.CB_PAGES_MAP[rawTarget] || window.CB_PAGES_MAP[targetSlug];
                if (pInfo && pInfo.url) {
                    if (typeof closeNativeHome === 'function') closeNativeHome();
                    if (typeof openSidePage === 'function') openSidePage(pInfo.url);
                    if (typeof showCategoryHUD === 'function') showCategoryHUD(pInfo.title || targetSlug.toUpperCase());
                    if (typeof updateEdgeArrows === 'function') updateEdgeArrows();
                    return;
                }
            }

            // C) Inicio / Home / Índice
            if (targetSlug === 'index' || targetSlug === 'home') {
                if (typeof openSideIndex === 'function') openSideIndex();
                return;
            }

            // D) Buscar píldora en el header
            var pillFound = null;
            if (targetSlug === 'all') {
                pillFound = document.querySelector('.cb-cat-pill[data-slug="all"]');
            } else {
                pillFound = document.querySelector('.cb-cat-pill[data-slug="' + targetSlug + '"]') ||
                            document.querySelector('.cb-cat-pill[data-page-slug="' + targetSlug + '"]') ||
                            document.querySelector('.cb-cat-pill[data-post-name="' + targetSlug + '"]') ||
                            document.querySelector('.cb-cat-pill[data-slug="page_' + targetSlug + '"]');
                if (!pillFound) {
                    var allPills = document.querySelectorAll('.cb-cat-pill');
                    allPills.forEach(function(p) {
                        var pSlug = (p.dataset.slug || '').toLowerCase().trim();
                        var pPost = (p.dataset.postName || '').toLowerCase().trim();
                        var pText = (p.textContent || '').toLowerCase().trim();
                        var pUrl  = (p.dataset.pageUrl || '').toLowerCase().trim();
                        if (pSlug === targetSlug || pPost === targetSlug || pText === targetSlug || (pUrl && pUrl.indexOf('/' + targetSlug) !== -1)) {
                            if (!pillFound) pillFound = p;
                        }
                    });
                }
            }

            if (pillFound) {
                pillEl = pillFound;
            } else {
                // Categoría de WooCommerce no encontrada en píldoras visibles
                if (typeof closeNativeHome === 'function') closeNativeHome();
                if (typeof closeSidePage === 'function') closeSidePage();

                var allPills = document.querySelectorAll('.cb-cat-pill');
                allPills.forEach(function(p) { p.classList.remove('active'); });

                state.currentCategory = targetSlug;
                state.page = 1;
                state.currentRow = 0;
                state.hasMore = true;
                lastMergedRow = -1;

                if (typeof window.KouxAnalytics === 'object') {
                    window.KouxAnalytics.track('category_view', { category: targetSlug });
                }

                showCategoryHUD(targetSlug.toUpperCase());
                updateEdgeArrows();
                loadProducts(true, direction);
                return;
            }
        }

        // Caso 2: Se pasó un elemento DOM (<button class="cb-cat-pill"> o <a class="cb-cat-pill">)
        var isPage = pillEl.dataset.isPage === '1';
        var isIndex = pillEl.classList.contains('cb-index-pill') || pillEl.dataset.slug === 'index';
        var slug = pillEl.dataset.slug || 'all';

        if (isIndex) {
            if (typeof openSideIndex === 'function') openSideIndex();
            showCategoryHUD(pillEl.textContent.trim());
            updateEdgeArrows();
            return;
        }

        if (isPage) {
            if (typeof closeNativeHome === 'function') closeNativeHome();
            var allPills = document.querySelectorAll('.cb-cat-pill');
            allPills.forEach(function(p) { p.classList.remove('active'); });
            pillEl.classList.add('active');
            pillEl.scrollIntoView({ behavior: 'smooth', inline: 'center', block: 'nearest' });

            if (typeof window.KouxAnalytics === 'object') {
                window.KouxAnalytics.track('page_view', { category: pillEl.textContent.trim() });
            }

            var pageUrl = pillEl.dataset.pageUrl || (window.CB_PAGES_MAP && window.CB_PAGES_MAP[slug] ? window.CB_PAGES_MAP[slug].url : '');
            if (typeof openSidePage === 'function') openSidePage(pageUrl);
            showCategoryHUD(pillEl.textContent.trim());
            updateEdgeArrows();
            return;
        }

        // Caso 3: Categoría de Productos de WooCommerce
        if (typeof closeNativeHome === 'function') closeNativeHome();
        if (typeof closeSidePage === 'function') closeSidePage();

        var wasInOverlayOrHome = isHomeOpen || isLogoActive || isSidePageOpen || isProductOpen;

        // Si la categoría ya es la activa y estábamos directamente viendo el catálogo sin overlays, scroll al inicio
        if (slug === state.currentCategory && !wasInOverlayOrHome) {
            var mainCatalog = document.getElementById('cb-catalog');
            if (mainCatalog) mainCatalog.scrollTop = 0;
            return;
        }

        var allPills = document.querySelectorAll('.cb-cat-pill');
        allPills.forEach(function(p) { p.classList.remove('active'); });
        pillEl.classList.add('active');
        pillEl.scrollIntoView({ behavior: 'smooth', inline: 'center', block: 'nearest' });

        state.currentCategory = slug || 'all';
        state.page = 1;
        state.currentRow = 0;
        state.hasMore = true;
        lastMergedRow = -1;

        if (!fromPopstate) {
            if (IS_WHOLESALE) {
                var wsUrl = (slug === 'all' || !slug) ? WHOLESALE_BASE_URL : (WHOLESALE_BASE_URL + slug + '/');
                safePushState({ cbCategory: slug, isWholesale: true }, '', wsUrl);
            } else {
                var normUrl = (slug === 'all' || !slug) ? HOME_URL : (HOME_URL.replace(/\/+$/, '') + '/categoria-producto/' + slug + '/');
                safePushState({ cbCategory: slug, isWholesale: false }, '', normUrl);
            }
        }

        if (typeof window.KouxAnalytics === 'object') {
            window.KouxAnalytics.track('category_view', { category: slug });
        }

        showCategoryHUD(pillEl.textContent.trim());
        updateEdgeArrows();

        if (window.innerWidth < 768 && LOGO_MB_AUTOCOLLAPSE) {
            var headerEl = document.getElementById('cb-header');
            if (headerEl) {
                if (!LOGO_MB_PERM_COLLAPSE || !headerEl.classList.contains('cb-logo-merged')) {
                    headerEl.classList.remove('cb-logo-merged');
                    scheduleLogoMobileCollapse();
                }
            }
        }

        loadProducts(true, direction);
    }
    window.switchCategory = switchCategory;

    // ─── Delegated Click Listener de Filtro de Categorías ──────────────────────────
    document.addEventListener('click', function(e) {
        var pill = e.target.closest('.cb-cat-pill');
        if (!pill) return;

        // Evitar recarga de página por enlaces nativos en modo SPA
        if (pill.tagName === 'A' || pill.tagName === 'BUTTON') {
            e.preventDefault();
        }

        var allPills   = Array.from(document.querySelectorAll('.cb-cat-pill'));
        var activePill = document.querySelector('.cb-cat-pill.active');
        var currentIdx = allPills.indexOf(activePill);
        var targetIdx  = allPills.indexOf(pill);
        var dir        = targetIdx > currentIdx ? 'next' : 'prev';

        switchCategory(pill, dir);
    });

    // ─── Click Event Listeners en Flechas Flotantes de Orilla ───────────────
    document.getElementById('cb-edge-prev')?.addEventListener('click', function() {
        var checkoutDrawer = document.getElementById('cb-checkout-view');
        var isCheckoutOpen = checkoutDrawer && checkoutDrawer.classList.contains('open');
        var sideCart = document.getElementById('cb-side-cart');
        var isCartOpen = sideCart && sideCart.classList.contains('open');

        if (isCheckoutOpen) {
            return;
        }

        var productDrawer = document.getElementById('cb-product-view');
        if (productDrawer && productDrawer.classList.contains('open')) {
            closeProductView();
            return;
        }

        var seq = getNavigationSequence();
        if (seq.length === 0) return;

        var currentSeqIdx = getCurrentSeqIndex(seq);
        if (isCartOpen) closeSideCart();

        var prevSeqIdx = (currentSeqIdx > 0) ? currentSeqIdx - 1 : seq.length - 1;
        navigateToSeqItem(seq[prevSeqIdx]);
    });

    document.getElementById('cb-edge-next')?.addEventListener('click', function() {
        var checkoutDrawer = document.getElementById('cb-checkout-view');
        var isCheckoutOpen = checkoutDrawer && checkoutDrawer.classList.contains('open');
        var sideCart = document.getElementById('cb-side-cart');
        var isCartOpen = sideCart && sideCart.classList.contains('open');

        if (isCheckoutOpen) {
            return;
        }

        var productDrawer = document.getElementById('cb-product-view');
        if (productDrawer && productDrawer.classList.contains('open')) {
            closeProductView();
            return;
        }

        var seq = getNavigationSequence();
        if (seq.length === 0) return;

        var currentSeqIdx = getCurrentSeqIndex(seq);
        if (isCartOpen) closeSideCart();

        var nextSeqIdx = (currentSeqIdx < seq.length - 1) ? currentSeqIdx + 1 : 0;
        navigateToSeqItem(seq[nextSeqIdx]);
    });

    // ─── Renderizado y transiciones robustas de productos ─────────────────────
    function renderProductCardsFromHtml(html, reset, direction) {
        if (reset) {
            catalog.querySelectorAll('.cb-row').forEach(function(r) { r.remove(); });
            catalog.scrollTop = 0;
        }

        var tmpDiv = document.createElement('div');
        tmpDiv.innerHTML = html || '';
        var cards = Array.from(tmpDiv.querySelectorAll('.cb-card'));
        if (cards.length === 0) {
            cards = Array.from(tmpDiv.children);
        }

        if (cards.length === 0) {
            if (reset) {
                catalog.insertAdjacentHTML('afterbegin',
                    '<div class="cb-row cb-fallback-row" data-row="0" style="align-items:center;justify-content:center;display:flex;opacity:0.6;font-size:14px;min-height:50vh;text-align:center;padding:20px;">' +
                    '<div>No se encontraron productos disponibles en esta sección.</div>' +
                    '</div>'
                );
            }
        } else {
            var existingRows = catalog.querySelectorAll('.cb-row').length;
            var isMobile = window.innerWidth < 768;
            var chunkSize = isMobile ? (COLS_MB * ROWS_MB) : (COLS_DT * ROWS_DT);
            if (chunkSize < 1) chunkSize = 1;
            var chunks = chunkArray(cards, chunkSize);
            var insertRef = sentinel || loader;

            chunks.forEach(function(chunk, ci) {
                var row = document.createElement('div');
                row.className = 'cb-row';
                row.dataset.row = existingRows + ci;

                if (reset && direction) {
                    var startTx = direction === 'next' ? '60px' : '-60px';
                    var transDuration = (typeof CAT_TRANS_DUR === 'number' && CAT_TRANS_DUR > 0) ? CAT_TRANS_DUR : 0.35;
                    row.style.transform = 'translateX(' + startTx + ')';
                    row.style.opacity = '0';
                    row.style.transition = 'transform ' + transDuration + 's cubic-bezier(0.16, 1, 0.3, 1), opacity ' + transDuration + 's ease';
                }

                chunk.forEach(function(c, idx) {
                    c.style.animationDelay = (idx * 40) + 'ms';
                    // Garantizar que las imágenes dentro de snap-container carguen sin esperar viewport del documento
                    c.querySelectorAll('img').forEach(function(im) {
                        if (im.getAttribute('loading') === 'lazy') im.setAttribute('loading', 'eager');
                        if (im.complete && im.naturalWidth > 0) im.classList.add('is-loaded');
                    });
                    setTimeout(function() {
                        c.querySelectorAll('.cb-card__image--primary:not(.is-loaded)').forEach(function(im) {
                            im.classList.add('is-loaded');
                        });
                    }, 600);
                    row.appendChild(c);
                });
                catalog.insertBefore(row, insertRef);

                if (reset && direction) {
                    requestAnimationFrame(function() {
                        setTimeout(function() {
                            row.style.transform = 'translateX(0)';
                            row.style.opacity = '1';
                        }, 20);
                    });
                    // Fallback de seguridad para garantizar visibilidad ante reflow tardío
                    var safetyDelay = Math.round(((typeof CAT_TRANS_DUR === 'number' ? CAT_TRANS_DUR : 0.35) * 1000) + 100);
                    setTimeout(function() {
                        row.style.transform = 'none';
                        row.style.opacity = '1';
                    }, safetyDelay);
                }
            });

            state.totalRows = catalog.querySelectorAll('.cb-row').length;
        }

        initSnapObserver();
        buildProgressDots();

        if (!state.hasMore && loader) {
            loader.style.display = 'none';
        }
        if (sentinel) {
            sentinel.style.display = state.hasMore ? 'block' : 'none';
        }
        if (window.CBVideo && typeof window.CBVideo.refresh === 'function') {
            window.CBVideo.refresh();
        }
    }

    // ─── Fallback de Error con Reintento ──────────────────────────────────────
    function renderCatalogFallback(catSlug, errorMsg) {
        var cleanCat = catSlug === 'all' ? 'el catálogo' : ('"' + catSlug + '"');
        var existingRows = catalog ? catalog.querySelectorAll('.cb-row:not(.cb-fallback-row)') : [];

        // Si ya hay productos visibles en pantalla, NUNCA romper la vista ni borrar el catálogo
        if (existingRows.length > 0) {
            existingRows.forEach(function(r) {
                r.style.transition = 'transform 0.3s cubic-bezier(0.16, 1, 0.3, 1), opacity 0.3s ease';
                r.style.transform = 'translateX(0)';
                r.style.opacity = '1';
            });
            showToast('⚠️ Sin conexión para ' + cleanCat + '. Tocá la categoría para reintentar.');
            return;
        }

        // Si la pantalla estaba 100% vacía, mostrar fallback centrado
        catalog.querySelectorAll('.cb-row').forEach(function(r) { r.remove(); });
        catalog.scrollTop = 0;
        var errHtml = '<div class="cb-row cb-fallback-row" data-row="0" style="min-height:50vh;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:16px;padding:30px;text-align:center;">' +
            '<div style="font-size:24px;opacity:0.8;">⚠️</div>' +
            '<div style="font-size:15px;font-weight:600;letter-spacing:0.02em;">No pudimos cargar los productos de ' + cleanCat + '</div>' +
            '<div style="font-size:12px;opacity:0.6;max-width:320px;">' + (errorMsg || 'Hubo un inconveniente de conexión con el servidor.') + '</div>' +
            '<div style="display:flex;gap:10px;margin-top:10px;">' +
                '<button type="button" id="cb-retry-btn" style="background:#111;color:#fff;border:1px solid #333;padding:8px 18px;border-radius:20px;font-size:12px;font-weight:600;cursor:pointer;letter-spacing:0.05em;text-transform:uppercase;">Reintentar</button>' +
                '<button type="button" id="cb-view-all-btn" style="background:transparent;color:inherit;border:1px solid currentColor;padding:8px 18px;border-radius:20px;font-size:12px;font-weight:600;cursor:pointer;letter-spacing:0.05em;text-transform:uppercase;opacity:0.7;">Ver Todo</button>' +
            '</div>' +
        '</div>';
        catalog.insertAdjacentHTML('afterbegin', errHtml);

        var retryBtn = document.getElementById('cb-retry-btn');
        if (retryBtn) {
            retryBtn.onclick = function() {
                loadProducts(true, null, true);
            };
        }
        var allBtn = document.getElementById('cb-view-all-btn');
        if (allBtn) {
            allBtn.onclick = function() {
                switchCategory('all');
            };
        }
    }

    // ─── Carga de productos (AJAX con AbortController, Caché en memoria y Fallback) ──
    function loadProducts(reset, direction, bypassCache) {
        if (reset && currentAbortController) {
            try {
                currentAbortController.abort();
            } catch(e) {}
            state.loading = false;
        }

        if (state.loading) return;
        if (!state.hasMore && !reset) return;

        var catToLoad = state.currentCategory || 'all';

        // 1. Si es reset y ya tenemos la página 1 de esta categoría en memoria, render inmediato
        if (reset && !bypassCache && categoryProductsCache && categoryProductsCache[catToLoad]) {
            var cached = categoryProductsCache[catToLoad];
            state.page = 1;
            state.hasMore = cached.hasMore;
            renderProductCardsFromHtml(cached.html, true, direction);
            return;
        }

        // 2. Si falló la memoria pero tenemos respaldo offline en localStorage (máx 2h)
        if (reset && !bypassCache && window.localStorage) {
            try {
                var lsKey = 'koux_cat_cache_' + CAT_CACHE_VERSION + '_' + catToLoad;
                var rawLs = localStorage.getItem(lsKey);
                if (rawLs) {
                    var parsed = JSON.parse(rawLs);
                    var age = Date.now() - (parsed.time || 0);
                    if (age < 2 * 3600 * 1000 && parsed.html) {
                        state.page = 1;
                        state.hasMore = !!parsed.hasMore;
                        if (categoryProductsCache) {
                            categoryProductsCache[catToLoad] = { html: parsed.html, hasMore: parsed.hasMore };
                        }
                        renderProductCardsFromHtml(parsed.html, true, direction);
                        // Continuamos en segundo plano para actualizar precios frescos
                    }
                }
            } catch(e) {}
        }

        if (bypassCache && categoryProductsCache) {
            delete categoryProductsCache[catToLoad];
        }

        currentAbortController = new AbortController();
        var signal = currentAbortController.signal;

        state.loading = true;
        if (spinner) { spinner.classList.add('visible'); }
        if (loader) { loader.style.display = 'flex'; }

        if (reset) {
            state.page = 1;
            var existingRows = catalog.querySelectorAll('.cb-row');
            if (direction && existingRows.length > 0) {
                var tx = direction === 'next' ? '-60px' : '60px';
                existingRows.forEach(function(r) {
                    r.style.transition = 'transform 0.25s ease, opacity 0.25s ease';
                    r.style.transform = 'translateX(' + tx + ')';
                    r.style.opacity = '0';
                });
            }
        } else {
            state.page++;
        }

        var fd = new FormData();
        fd.append('action',       'koux_catalogo_load_more');
        fd.append('nonce',        NONCE);
        fd.append('page',         state.page);
        fd.append('category',     catToLoad);
        fd.append('is_wholesale', IS_WHOLESALE ? '1' : '0');
        fd.append('_t',           Date.now().toString());
        if (bypassCache) {
            fd.append('nocache',  '1');
        }

        fetchWithRetry(AJAX_URL, { method: 'POST', body: fd, signal: signal })
            .then(function(r) {
                if (r.status === 429) {
                    throw new Error('rate_limited');
                }
                return r.text().then(function(text) {
                    try {
                        return JSON.parse(text);
                    } catch(e) {
                        var jsonStart = text.indexOf('{');
                        var jsonEnd = text.lastIndexOf('}');
                        if (jsonStart !== -1 && jsonEnd > jsonStart) {
                            try {
                                return JSON.parse(text.substring(jsonStart, jsonEnd + 1));
                            } catch(e2) {}
                        }
                        console.error('AJAX load_more parse error. Response was:', text);
                        throw new Error('Formato de respuesta no reconocido');
                    }
                });
            })
            .then(function(res) {
                if (!res || !res.success) {
                    var errMsg = (res && res.data && res.data.message) ? res.data.message : 'Error al cargar productos.';
                    console.warn('loadProducts unsuccessful response:', res);
                    if (reset) {
                        renderCatalogFallback(catToLoad, errMsg);
                    } else {
                        showToast(errMsg);
                    }
                    return;
                }

                var data = res.data;
                state.hasMore = !!data.has_more;

                // Guardar página 1 en caché en memoria y persistir en localStorage
                if (state.page === 1) {
                    if (categoryProductsCache) {
                        categoryProductsCache[catToLoad] = {
                            html: data.html || '',
                            hasMore: state.hasMore
                        };
                    }
                    if (window.localStorage && data.html) {
                        try {
                            localStorage.setItem('koux_cat_cache_' + CAT_CACHE_VERSION + '_' + catToLoad, JSON.stringify({
                                html: data.html,
                                hasMore: state.hasMore,
                                time: Date.now()
                            }));
                        } catch(e) {}
                    }
                }

                renderProductCardsFromHtml(data.html, reset, direction);
            })
            .catch(function(err) {
                if (
                    err.name === 'AbortError' ||
                    err.code === 20 ||
                    (signal && signal.aborted) ||
                    (err.message && err.message.toLowerCase().indexOf('abort') !== -1)
                ) {
                    return;
                }
                console.error('Error in loadProducts:', err);
                if (reset) {
                    // Auto-reintento silencioso saltando caché antes de mostrar cartel
                    if (!bypassCache) {
                        setTimeout(function() {
                            loadProducts(true, direction, true);
                        }, 500);
                        return;
                    }
                    var msg = (err.message === 'rate_limited') 
                        ? 'Servidor temporalmente ocupado. Por favor, aguarde unos instantes y reintente.'
                        : 'Error de red al cargar el catálogo.';
                    renderCatalogFallback(catToLoad, msg);
                }
            })
            .finally(function() {
                state.loading = false;
                if (spinner) spinner.classList.remove('visible');
            });
    }

    // ─── Infinite scroll ──────────────────────────────────────────────────────
    if (sentinel) {
        var scrollObserver = new IntersectionObserver(function(entries) {
            if (entries[0].isIntersecting && state.hasMore && !state.loading) {
                loadProducts(false);
            }
        }, {
            root: catalog,
            rootMargin: '0px 0px 300px 0px',
            threshold: 0,
        });
        scrollObserver.observe(sentinel);
    }

    // ─── Helper: chunk array ──────────────────────────────────────────────────
    function chunkArray(arr, size) {
        var out = [];
        for (var i = 0; i < arr.length; i += size) {
            out.push(arr.slice(i, i + size));
        }
        return out;
    }

    // ─── Keyboard navigation (←→ = categorías, ↑↓ = filas) ─────────────────
    document.addEventListener('keydown', function(e) {
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            e.preventDefault();
            var rows = Array.from(catalog.querySelectorAll('.cb-row'));
            if (!rows.length) return;
            var headerEl = document.getElementById('cb-header');
            var headerH = headerEl ? headerEl.offsetHeight : 70;
            var currentIdx = 0;
            var minDistance = Infinity;
            rows.forEach(function(row, idx) {
                var rect = row.getBoundingClientRect();
                var dist = Math.abs(rect.top - headerH);
                if (dist < minDistance) {
                    minDistance = dist;
                    currentIdx = idx;
                }
            });
            var target = currentIdx + (e.key === 'ArrowDown' ? 1 : -1);
            target = Math.max(0, Math.min(rows.length - 1, target));
            if (rows[target]) {
                rows[target].scrollIntoView({
                    behavior: 'smooth',
                    block: 'start'
                });
                state.currentRow = target;
                updateProgressDots(target);
                if (target >= rows.length - 2 && state.hasMore && !state.loading) {
                    loadProducts(false, 1);
                }
            }
        } else if (e.key === 'ArrowLeft' || e.key === 'ArrowRight') {
            var sideCart = document.getElementById('cb-side-cart');
            var sideIndex = document.getElementById('cb-side-index');
            var isCartOpen = sideCart && sideCart.classList.contains('open');
            var isIndexOpen = sideIndex && sideIndex.classList.contains('open');

            if (isCartOpen) {
                if (e.key === 'ArrowLeft') closeSideCart();
                return;
            }
            if (isIndexOpen) {
                if (e.key === 'ArrowRight' || e.key === 'Escape') closeSideIndex();
                return;
            }

            var seq = getNavigationSequence();
            if (seq.length > 0) {
                var currentSeqIdx = getCurrentSeqIndex(seq);
                if (e.key === 'ArrowRight') {
                    var nextSeqIdx = (currentSeqIdx < seq.length - 1) ? currentSeqIdx + 1 : 0;
                    navigateToSeqItem(seq[nextSeqIdx]);
                } else {
                    var prevSeqIdx = (currentSeqIdx > 0) ? currentSeqIdx - 1 : seq.length - 1;
                    navigateToSeqItem(seq[prevSeqIdx]);
                }
            }
        }
    });

    // ─── Micro-animación al scroll ────────────────────────────────────────────
    var scrollTimer;
    var isScrollSnappingActive = false;
    catalog.addEventListener('scroll', function() {
        if (!isScrollSnappingActive) {
            isScrollSnappingActive = true;
            catalog.querySelectorAll('.cb-row').forEach(function(r) {
                r.classList.add('snapping');
                r.classList.remove('snapped');
            });
        }
        clearTimeout(scrollTimer);
        scrollTimer = setTimeout(function() {
            isScrollSnappingActive = false;
            catalog.querySelectorAll('.cb-row').forEach(function(r) {
                r.classList.remove('snapping');
            });
        }, 120);

        resetEdgeArrowCollapseTimer();

        var scrollArrow = document.getElementById('cb-scroll-indicator');
        if (scrollArrow) {
            if (ARROW_HIDE && catalog.scrollTop > 35) {
                state.hasScrolledPastFirst = true;
                scrollArrow.classList.add('hidden');
            } else if (!ARROW_HIDE) {
                var isLastRow = (state.currentRow >= state.totalRows - 1) && !state.hasMore;
                if (!isLastRow) {
                    scrollArrow.classList.remove('hidden');
                }
            }
        }
    }, { passive: true });

    // ─── Despliegue Manual de Precio al hacer Clic/Tap ───────────────────────
    if (catalog) {
        catalog.addEventListener('click', function(e) {
            var priceBlock = e.target.closest('.cb-price-block');
            if (priceBlock) {
                var row = priceBlock.closest('.cb-row');
                if (row) {
                    unmergePricesInRow(row);
                    clearTimeout(priceMergeTimer);
                    priceMergeTimer = setTimeout(function() {
                        if (PRICE_FOLD_DIR === 'merged_to_unmerged') mergePricesInRow(row);
                        else unmergePricesInRow(row);
                    }, PRICE_UNMERGE_TIMEOUT);
                }
            }
        });
    }

    // ─── Scroll Vertical Puro Nativo (Prontera 1.0 Standard - CSS Scroll Snap Mandatory) ───
    // El scroll vertical es manejado 100% de forma nativa por el navegador mediante CSS Scroll Snap
    // (scroll-snap-type: y mandatory; scroll-snap-stop: always), garantizando el avance perfecto fila por fila
    // idéntico en desktop y móvil sin secuestro de eventos por JS.

    // ─── Touch: Swipe Gestual de Alta Retención y Bloqueo de Ángulo Estricto ─
    if (HORIZ_SWIPE) {
        function bindHorizontalSwipe(containerEl) {
            if (!containerEl) return;
            var touchStartX = 0;
            var touchStartY = 0;
            var lastDiffX = 0;
            var touchDiffX = 0;
            var isHorizontalDrag = false;
            var isVerticalLocked = false;
            var thresholdFired = false;
            var lightHapticFired = false;
            var readyHapticFired = false;
            var activeRowEl = null;

            containerEl.addEventListener('touchstart', function(e) {
                if (e.touches.length === 1) {
                    var targetEl = e.target;
                    if (targetEl && (
                        targetEl.closest('#cb-header') ||
                        targetEl.closest('#cb-categories') ||
                        targetEl.closest('#cb-size-chart-modal') ||
                        targetEl.closest('#cb-product-view') ||
                        targetEl.closest('.koux-sc-table-container') ||
                        targetEl.closest('.cb-modal') ||
                        targetEl.closest('#cb-side-cart') ||
                        targetEl.closest('#cb-side-page') ||
                        targetEl.closest('#cb-contact-drawer')
                    )) {
                        isVerticalLocked = true;
                        return;
                    }
                    touchStartX = e.touches[0].clientX;
                    touchStartY = e.touches[0].clientY;
                    lastDiffX = 0;
                    touchDiffX = 0;
                    isHorizontalDrag = false;
                    isVerticalLocked = false;
                    thresholdFired = false;
                    lightHapticFired = false;
                    readyHapticFired = false;
                    activeRowEl = document.querySelector('.cb-row--active') || document.querySelector('.cb-row') || document.querySelector('.cb-home-slide');
                }
            }, { passive: true });

            containerEl.addEventListener('touchmove', function(e) {
                if (e.touches.length !== 1 || isVerticalLocked) return;
                var currentX = e.touches[0].clientX;
                var currentY = e.touches[0].clientY;
                var diffX = currentX - touchStartX;
                var diffY = currentY - touchStartY;
                lastDiffX = diffX;

                // Bloqueo estricto de eje: si el usuario se mueve verticalmente, bloquear horizontal para no interferir con scroll
                if (!isHorizontalDrag && !isVerticalLocked) {
                    if (Math.abs(diffY) > 15 && Math.abs(diffY) > Math.abs(diffX) * 1.2) {
                        isVerticalLocked = true;
                        return;
                    }
                    if (Math.abs(diffX) > 24 && Math.abs(diffX) > Math.abs(diffY) * 1.5) {
                        isHorizontalDrag = true;
                    }
                }

                if (isHorizontalDrag) {
                    // Desplegar flecha si estaba contraída
                    resetEdgeArrowCollapseTimer();

                    // Amortiguación magnética sutil
                    touchDiffX = diffX * (0.35 / (1 + Math.abs(diffX) / 380));
                    if (activeRowEl && activeRowEl !== containerEl) {
                        activeRowEl.style.transition = 'none';
                        activeRowEl.style.transform = 'translateX(' + touchDiffX + 'px)';
                    }

                    // Feedback visual en flechas de orilla y píldoras
                    var isNext = diffX < 0;
                    var prevEdge = document.getElementById('cb-edge-prev');
                    var nextEdge = document.getElementById('cb-edge-next');
                    var activeEdge = isNext ? nextEdge : prevEdge;
                    var inactiveEdge = isNext ? prevEdge : nextEdge;

                    if (inactiveEdge) inactiveEdge.classList.remove('cb-edge-drag-target', 'cb-edge-drag-ready');

                    var rawThreshold = Math.max(70, window.innerWidth * 0.18);
                    var isReady = Math.abs(diffX) > rawThreshold;

                    if (activeEdge) {
                        activeEdge.classList.add('cb-edge-drag-target');
                        activeEdge.classList.toggle('cb-edge-drag-ready', isReady);
                    }

                    var seq = getNavigationSequence();
                    if (seq.length > 0) {
                        var currentSeqIdx = getCurrentSeqIndex(seq);
                        var targetSeqIdx = isNext ? ((currentSeqIdx < seq.length - 1) ? currentSeqIdx + 1 : 0) : ((currentSeqIdx > 0) ? currentSeqIdx - 1 : seq.length - 1);
                        var targetItem = seq[targetSeqIdx];
                        
                        document.querySelectorAll('.cb-cat-pill').forEach(function(p) {
                            if (targetItem && targetItem.pill === p) {
                                p.classList.add('cb-pill-drag-target');
                                p.classList.toggle('cb-pill-drag-ready', isReady);
                            } else if (!p.classList.contains('active')) {
                                p.classList.remove('cb-pill-drag-target', 'cb-pill-drag-ready');
                            }
                        });
                    }

                    // Prevenir spam de motor háptico (si salta directo a ready, ignorar light)
                    if (isReady && !readyHapticFired) {
                        readyHapticFired = true;
                        lightHapticFired = true; // Saltear light
                        thresholdFired = true;
                        triggerHaptic('medium');
                    } else if (Math.abs(diffX) > 20 && !lightHapticFired) {
                        lightHapticFired = true;
                        triggerHaptic('light');
                    }
                }
            }, { passive: true });

            containerEl.addEventListener('touchend', function(e) {
                if (!isHorizontalDrag) return;

                // Limpiar clases de drag feedback en flechas y píldoras
                var prevEdge = document.getElementById('cb-edge-prev');
                var nextEdge = document.getElementById('cb-edge-next');
                if (prevEdge) prevEdge.classList.remove('cb-edge-drag-target', 'cb-edge-drag-ready', 'cb-edge-stretching');
                if (nextEdge) nextEdge.classList.remove('cb-edge-drag-target', 'cb-edge-drag-ready', 'cb-edge-stretching');

                document.querySelectorAll('.cb-cat-pill').forEach(function(p) {
                    p.classList.remove('cb-pill-drag-target', 'cb-pill-drag-ready');
                });

                if (activeRowEl && activeRowEl !== containerEl) {
                    activeRowEl.style.transition = 'transform 0.3s cubic-bezier(0.2, 0.9, 0.3, 1), opacity 0.3s ease';
                    activeRowEl.style.transform = 'translateX(0)';
                }

                var endX = (e.changedTouches && e.changedTouches.length > 0) ? e.changedTouches[0].clientX : (touchStartX + lastDiffX);
                var diffX = endX - touchStartX;
                if (diffX === 0 && lastDiffX !== 0) diffX = lastDiffX;

                var rawThreshold = Math.max(70, window.innerWidth * 0.18);
                var didTrigger = thresholdFired || (Math.abs(diffX) > rawThreshold);

                if (didTrigger) {
                    triggerHaptic('switch');
                    var seq = getNavigationSequence();
                    var isNext = diffX < 0;

                    if (seq.length > 0) {
                        var currentSeqIdx = getCurrentSeqIndex(seq);
                        if (currentSeqIdx !== -1) {
                            var nextSeqIdx = isNext ? ((currentSeqIdx < seq.length - 1) ? currentSeqIdx + 1 : 0) : ((currentSeqIdx > 0) ? currentSeqIdx - 1 : seq.length - 1);
                            navigateToSeqItem(seq[nextSeqIdx]);
                        }
                    }
                } else {
                    resetEdgeArrowCollapseTimer(true);
                }

                isHorizontalDrag = false;
                touchDiffX = 0;
                lastDiffX = 0;
            }, { passive: true });
        }

        // Registrar un único listener global a nivel de app/viewport para evitar duplicidad de eventos
        var rootContainer = document.getElementById('cb-app') || document.getElementById('cb-viewport') || catalog;
        if (rootContainer) bindHorizontalSwipe(rootContainer);
    }

    // ─── Auto-Galería ─────────────────────────────────────────────────────────
    var autoGalleryTimer = null;
    function initAutoGallery() {
        if (autoGalleryTimer) {
            clearInterval(autoGalleryTimer);
            autoGalleryTimer = null;
        }
        if (!AUTO_GAL_DT && !AUTO_GAL_MB) return;
        autoGalleryTimer = setInterval(function() {
            var isMobile = window.innerWidth < 768;
            var shouldRun = isMobile ? AUTO_GAL_MB : AUTO_GAL_DT;
            if (!shouldRun) return;

            var activeRow = catalog.querySelector('.cb-row--active') || catalog.querySelector('.cb-row');
            if (!activeRow) return;
            var galCards = activeRow.querySelectorAll('.cb-card--has-gallery');
            // Transición simultánea en sincronía perfecta para todas las tarjetas
            galCards.forEach(function(card) {
                card.classList.add('cb-card--active-mobile');
            });
            setTimeout(function() {
                galCards.forEach(function(card) {
                    card.classList.remove('cb-card--active-mobile');
                });
            }, 2500);
        }, Math.max(3, AUTO_INT) * 1000);
    }

    // ─── Flecha de Scroll / Swype Vertical Unificada (Prontera SPA + Videacao + Drawers) ──
    var scrollArrow = document.getElementById('cb-scroll-indicator');
    var scrollNextLabelEl = document.getElementById('cb-scroll-next-label');
    if (scrollArrow) {
        window.cbSetScrollNextLabel = function(title, isPeeking) {
            if (!scrollNextLabelEl) scrollNextLabelEl = document.getElementById('cb-scroll-next-label');
            if (title) {
                if (scrollNextLabelEl) scrollNextLabelEl.textContent = title;
                scrollArrow.classList.add('has-next-label');
                scrollArrow.setAttribute('title', title);
                if (isPeeking) {
                    scrollArrow.classList.add('cb-scroll-peeking');
                } else {
                    scrollArrow.classList.remove('cb-scroll-peeking');
                }
            } else {
                if (scrollNextLabelEl) scrollNextLabelEl.textContent = '';
                scrollArrow.classList.remove('has-next-label', 'cb-scroll-peeking');
                scrollArrow.removeAttribute('title');
            }
        };

        function syncGlobalScrollNextTitle() {
            var sidePage = document.getElementById('cb-side-page');
            var pageIframe = document.getElementById('cb-page-iframe');
            var nextTitle = '';
            if (sidePage && sidePage.classList.contains('open') && pageIframe) {
                try {
                    var iWin = pageIframe.contentWindow;
                    if (iWin && typeof iWin.pronteraGetNextSlideTitle === 'function') {
                        nextTitle = iWin.pronteraGetNextSlideTitle() || '';
                    }
                } catch(e) {}
            }
            window.cbSetScrollNextLabel(nextTitle, false);
        }
        scrollArrow.addEventListener('mouseenter', syncGlobalScrollNextTitle);
        scrollArrow.addEventListener('focus', syncGlobalScrollNextTitle);

        scrollArrow.addEventListener('click', function() {
            var viewDrawer = document.getElementById('cb-product-view');
            var sidePage = document.getElementById('cb-side-page');
            var pageIframe = document.getElementById('cb-page-iframe');

            // 1. Si la página lateral (Videacao / Galería / WP) está abierta, delegar avance al iframe
            if (sidePage && sidePage.classList.contains('open') && pageIframe) {
                try {
                    var iWin = pageIframe.contentWindow;
                    if (iWin) {
                        if (typeof iWin.pronteraNextSlide === 'function') {
                            iWin.pronteraNextSlide();
                            setTimeout(function() {
                                var nextT = (typeof iWin.pronteraGetNextSlideTitle === 'function') ? (iWin.pronteraGetNextSlideTitle() || '') : '';
                                if (nextT) {
                                    window.cbSetScrollNextLabel(nextT, true);
                                    clearTimeout(window._cbScrollPeekTimer);
                                    window._cbScrollPeekTimer = setTimeout(function() {
                                        if (scrollArrow) scrollArrow.classList.remove('cb-scroll-peeking');
                                    }, 1600);
                                } else {
                                    syncGlobalScrollNextTitle();
                                }
                            }, 40);
                            return;
                        }
                        var iArrow = iWin.document.querySelector('.v-scroll-indicator, .next-arrow');
                        if (iArrow) {
                            iArrow.click();
                            return;
                        }
                        iWin.scrollBy({ top: iWin.innerHeight * 0.8, behavior: 'smooth' });
                        return;
                    }
                } catch(e) {}
            }

            // 2. Si la vista de producto está abierta, avanzar al siguiente stage
            if (viewDrawer && viewDrawer.classList.contains('open')) {
                var visibleStages = Array.from(viewDrawer.querySelectorAll('.cb-pv-stage')).filter(function(st) {
                    return window.getComputedStyle(st).display !== 'none';
                });
                var currentScroll = viewDrawer.scrollTop;
                var drawerHeight = viewDrawer.clientHeight || window.innerHeight;
                var currentIdx = Math.round(currentScroll / drawerHeight);
                var nextStage = visibleStages[currentIdx + 1];
                if (nextStage) {
                    nextStage.scrollIntoView({ behavior: 'smooth', block: 'start' });
                }
                return;
            }

            // 3. Catálogo principal: avanzar a la siguiente fila de productos
            if (catalog) {
                var rows = Array.from(catalog.querySelectorAll('.cb-row'));
                if (!rows.length) return;
                var headerEl = document.getElementById('cb-header');
                var headerH = headerEl ? headerEl.offsetHeight : 70;
                var currentIdx = 0;
                var minDistance = Infinity;
                rows.forEach(function(row, idx) {
                    var rect = row.getBoundingClientRect();
                    var dist = Math.abs(rect.top - headerH);
                    if (dist < minDistance) {
                        minDistance = dist;
                        currentIdx = idx;
                    }
                });
                var nextRow = currentIdx + 1;
                if (rows[nextRow]) {
                    rows[nextRow].scrollIntoView({
                        behavior: 'smooth',
                        block: 'start'
                    });
                    state.currentRow = nextRow;
                    updateProgressDots(nextRow);
                    if (nextRow >= rows.length - 2 && state.hasMore && !state.loading) {
                        loadProducts(false, 1);
                    }
                }
            }
        });
    }

    // ─── Mobile Tap en Galería ───────────────────────────────────────────────
    catalog.addEventListener('touchstart', function(e) {
        var card = e.target.closest('.cb-card--has-gallery');
        if (card) {
            var allCards = catalog.querySelectorAll('.cb-card--has-gallery');
            allCards.forEach(function(c) { if (c !== card) c.classList.remove('cb-card--active-mobile'); });
            card.classList.toggle('cb-card--active-mobile');
        }
    }, { passive: true });

    // ─── Intro Wiggle Horizontal (Peek Affordance) ───────────────────────────
    function triggerIntroWiggle() {
        if (!INTRO_WIGGLE) return;
        setTimeout(function() {
            var firstRow = catalog.querySelector('.cb-row');
            if (!firstRow) return;
            firstRow.style.transition = 'transform 0.35s cubic-bezier(0.34, 1.56, 0.64, 1)';
            firstRow.style.transform = 'translateX(-22px)';
            setTimeout(function() {
                firstRow.style.transform = 'translateX(0)';
            }, 380);
        }, 700);
    }

    // ─── Animación de Intro (bounce: 1->2->1 vs slide_down: 2->1) ────────────
    var introAnimDone = false;
    function triggerIntroAnimation() {
        if (introAnimDone) return;

        var isMobile = window.innerWidth < 768;
        var mode = isMobile ? INTRO_MODE_MB : INTRO_MODE_DT;

        if (!mode || mode === 'none') return;

        var rows = catalog ? catalog.querySelectorAll('.cb-row') : [];
        if (rows.length < 1) return;

        if (mode === 'slide_down') {
            if (rows.length >= 2) {
                introAnimDone = true;
                setTimeout(function() {
                    catalog.scrollTo({ top: 0, behavior: 'smooth' });
                }, 350);
            }
        } else if (mode === 'bounce') {
            introAnimDone = true;
            setTimeout(function() {
                catalog.scrollBy({ top: 38, behavior: 'smooth' });
                setTimeout(function() {
                    catalog.scrollBy({ top: -38, behavior: 'smooth' });
                }, 450);
            }, 600);
        }
    }

    // ─── Rechunk Inicial para Viewport Activo ───────────────────────────
    function rechunkCatalogRows() {
        var isMobile = window.innerWidth < 768;
        var targetChunk = isMobile ? (COLS_MB * ROWS_MB) : (COLS_DT * ROWS_DT);
        if (targetChunk < 1) targetChunk = 1;

        var allCards = Array.from(catalog.querySelectorAll('.cb-card'));
        if (allCards.length === 0) return;

        var existingRows = catalog.querySelectorAll('.cb-row');
        existingRows.forEach(function(r) { r.remove(); });

        var chunks = chunkArray(allCards, targetChunk);
        var insertRef = sentinel || loader;

        var mode = isMobile ? INTRO_MODE_MB : INTRO_MODE_DT;
        var initialActiveIdx = (mode === 'slide_down' && chunks.length >= 2) ? 1 : 0;

        chunks.forEach(function(chunk, ci) {
            var row = document.createElement('div');
            row.className = 'cb-row' + (ci === initialActiveIdx ? ' cb-row--active snapped' : '');
            row.dataset.row = ci;
            chunk.forEach(function(c) {
                row.appendChild(c);
            });
            catalog.insertBefore(row, insertRef);
        });

        state.totalRows = chunks.length;
    }

    // ─── Auto-transparencia por inactividad ──────────────────────────────────
    var CONTROLS_AUTOFADE = <?php echo !empty($cb_opts['catalogo_beta_controls_autofade']) ? 'true' : 'false'; ?>;
    var CONTROLS_FADE_DELAY = <?php echo intval($cb_opts['catalogo_beta_controls_autofade_delay'] ?? 2500); ?>;

    function initControlsAutofade() {
        if (!CONTROLS_AUTOFADE) return;

        var timer = null;
        function resetFade() {
            var scrollArrow = document.getElementById('cb-scroll-indicator');
            var edgePrev    = document.getElementById('cb-edge-prev');
            var edgeNext    = document.getElementById('cb-edge-next');
            var items       = [scrollArrow, edgePrev, edgeNext];

            items.forEach(function(el) {
                if (el) el.classList.remove('cb-autofaded');
            });
            if (timer) clearTimeout(timer);
            timer = setTimeout(function() {
                items.forEach(function(el) {
                    if (el && !el.matches(':hover')) {
                        el.classList.add('cb-autofaded');
                    }
                });
            }, CONTROLS_FADE_DELAY);
        }

        ['scroll', 'mousemove', 'touchstart', 'touchmove', 'click', 'keydown'].forEach(function(evt) {
            window.addEventListener(evt, resetFade, { passive: true });
        });
        if (catalog) {
            catalog.addEventListener('scroll', resetFade, { passive: true });
        }

        ['cb-scroll-indicator', 'cb-edge-prev', 'cb-edge-next'].forEach(function(id) {
            var el = document.getElementById(id);
            if (el) {
                el.addEventListener('mouseenter', function() {
                    el.classList.remove('cb-autofaded');
                    resetFade();
                });
            }
        });

        resetFade();
    }

    // ─── Init App (Garantizar ejecución única) ────────────────────────────────
    function initApp() {
        if (window._cbAppInitialized) return;
        window._cbAppInitialized = true;

        if (typeof window.KouxAnalytics === 'object' && typeof window.KouxAnalytics.track === 'function') {
            window.KouxAnalytics.track('page_view');
        }

        rechunkCatalogRows();

        // Si la animación es slide_down, posicionar inmediatamente en Fila 2 (offsetTop) ANTES de initSnapObserver
        var isMobile = window.innerWidth < 768;
        var mode = isMobile ? INTRO_MODE_MB : INTRO_MODE_DT;
        var rows = catalog ? catalog.querySelectorAll('.cb-row') : [];

        if (mode === 'slide_down' && rows.length >= 2 && catalog) {
            state.currentRow = 1;
            catalog.scrollTop = rows[1].offsetTop;
        } else if (catalog) {
            catalog.scrollTop = 0;
        }

        requestAnimationFrame(function() {
            if (catalog) catalog.classList.remove('cb-catalog-init');
        });

        buildProgressDots();
        initSnapObserver();
        initAutoGallery();
        
        if (typeof updateProgressDots === 'function') {
            updateProgressDots();
        }

        triggerIntroAnimation();
        initControlsAutofade();
        initSideCartEvents();
        initCheckoutSwipe();
        initSidePageEvents();
        initHomeDotsObserver();
        if (typeof PronteraAnimatedBackgrounds !== 'undefined' && typeof PronteraAnimatedBackgrounds.init === 'function') {
            PronteraAnimatedBackgrounds.init();
        }
        initProductViewEvents();
        initContactDrawerEvents();
        scheduleLogoMobileCollapse();
        if (typeof updateEdgeArrows === 'function') updateEdgeArrows();

        var isDirectCheckout = <?php echo !empty($is_direct_checkout) ? 'true' : 'false'; ?>;
        var pIdToOpen = <?php echo intval($requested_product_id ?? 0); ?>;
        window.INITIAL_TAB_SLUG = <?php echo json_encode(sanitize_key($cb_opts['catalogo_beta_initial_tab'] ?? '')); ?>;
        window.openConfiguredInitialTab = function() {
            var slug = window.INITIAL_TAB_SLUG || '';
            if (!slug) return false;
            var info = (window.CB_PAGES_MAP && window.CB_PAGES_MAP[slug]) ? window.CB_PAGES_MAP[slug] : null;
            var targetPill = document.querySelector('.cb-cat-pill[data-slug="' + slug + '"]');
            if (!targetPill && info) {
                if (info.page_slug) {
                    targetPill = document.querySelector('.cb-cat-pill[data-slug="' + info.page_slug + '"]');
                }
                if (!targetPill && info.url) {
                    targetPill = document.querySelector('.cb-cat-pill[data-page-url="' + info.url + '"]');
                }
                if (!targetPill && info.title) {
                    var wantTitle = String(info.title).trim().toLowerCase();
                    targetPill = Array.from(document.querySelectorAll('.cb-cat-pill')).find(function(p) {
                        return (p.textContent || '').trim().toLowerCase() === wantTitle;
                    }) || null;
                }
            }
            if (targetPill) {
                targetPill.click();
                return true;
            }
            if (info && info.url && typeof openSidePage === 'function') {
                openSidePage(info.url);
                return true;
            }
            return false;
        };
        if (isDirectCheckout || (window.location.pathname && (window.location.pathname.indexOf('/checkout') !== -1 || window.location.pathname.indexOf('/finalizar-compra') !== -1))) {
            setTimeout(function() {
                if (typeof openCheckoutView === 'function') openCheckoutView();
            }, 60);
        } else if (pIdToOpen > 0) {
            setTimeout(function() {
                openProductView(pIdToOpen, window.location.pathname + window.location.search + window.location.hash, 'Producto', true);
            }, 50);
        } else if (IS_ROOT_HOME) {
            if (!window.openConfiguredInitialTab() && typeof openSideIndex === 'function') {
                openSideIndex();
            }
        } else {
            if (window.history && !window.history.state) {
                safeReplaceState({ cbCategory: state.currentCategory || 'all', isWholesale: IS_WHOLESALE }, '', window.location.href);
            }
            var activePill = document.querySelector('.cb-cat-pill.active');
            var pills = Array.from(document.querySelectorAll('.cb-cat-pill'));
            if (!activePill && pills.length > 0) {
                pills[0].click();
            } else if (activePill && activePill.dataset.isPage === '1') {
                openSidePage(activePill.dataset.pageUrl);
            }
            triggerIntroAnimation();
        }
    }

    // ─── Checkout SPA Drawer ──────────────────────────────────────────────────
    window._kouxCartNeedsRefresh = false;

    window.openCheckoutView = function() {
        var drawer  = document.getElementById('cb-checkout-view');
        var overlay = document.getElementById('cb-checkout-overlay');
        var content = document.getElementById('cb-checkout-content');
        if (!drawer || !content) return;

        if (typeof window.KouxAnalytics === 'object' && typeof window.KouxAnalytics.track === 'function') {
            window.KouxAnalytics.track('checkout_start', {
                category: 'Checkout'
            });
        }

        if (typeof closeSideCart === 'function') closeSideCart();
        if (typeof closeProductView === 'function') closeProductView(true);

        // Save the currently active pill's original state
        var prevActivePill = document.querySelector('.cb-cat-pill.active');
        if (prevActivePill) {
            window._checkoutPrevPill = prevActivePill;
            prevActivePill.classList.remove('active');
        }

        var cartBtn = document.getElementById('cb-cart');
        if (cartBtn) {
            cartBtn.classList.add('active');
            updateHeaderBreadcrumbPill('Pasarela de Pagos', false, null, cartBtn);
        }

        safePushState({ cbCheckoutView: true }, '', '<?php echo esc_js(function_exists('wc_get_checkout_url') ? wc_get_checkout_url() : home_url('/checkout/')); ?>');

        document.body.classList.add('cb-checkout-open');
        if (drawer) drawer.classList.add('open');
        if (overlay) overlay.classList.add('open');

        if (typeof updateEdgeArrows === 'function') updateEdgeArrows();

        if (!content.innerHTML.trim() || window._kouxCartNeedsRefresh) {
            window._kouxCartNeedsRefresh = false;
            content.innerHTML = '<div style="padding: 20px 14px; max-width: 480px; margin: 0 auto; width: 100%; display: flex; flex-direction: column; gap: 10px; box-sizing: border-box;"><div style="height: 160px; border-radius: 10px; background: rgba(255,255,255,0.05); border: 1px solid rgba(255,255,255,0.08);"></div><div style="height: 44px; border-radius: 8px; background: rgba(255,255,255,0.05); border: 1px solid rgba(255,255,255,0.08);"></div><div style="height: 44px; border-radius: 8px; background: rgba(255,255,255,0.05); border: 1px solid rgba(255,255,255,0.08);"></div></div>';
            var formData = new FormData();
            formData.append('action', 'koux_checkout_get_html');

            fetchWithRetry(AJAX_URL, { method: 'POST', body: formData })
                .then(function(r) { return r.text(); })
                .then(function(rawText) {
                    var html = '';
                    try {
                        var res = JSON.parse(rawText);
                        if (res.success && res.data && res.data.html) {
                            html = res.data.html;
                        } else if (res.data && res.data.html) {
                            html = res.data.html;
                        }
                    } catch(e) {
                        html = rawText;
                    }
                    if (html) {
                        var prevBar = drawer.querySelector('#kcMobileBottomBar');
                        if (prevBar) prevBar.remove();
                        content.innerHTML = html;
                        var scripts = content.querySelectorAll('script');
                        scripts.forEach(function(s) {
                            var newScript = document.createElement('script');
                            newScript.textContent = s.textContent;
                            document.body.appendChild(newScript);
                        });
                        var newBar = content.querySelector('#kcMobileBottomBar') || drawer.querySelector('#kcMobileBottomBar') || document.getElementById('kcMobileBottomBar');
                        if (newBar && newBar.parentNode !== drawer) {
                            drawer.appendChild(newBar);
                        }
                    }
                })
                .catch(function(e) {
                    console.error('Error al cargar checkout:', e);
                });
        } else {
            var existingBar = drawer.querySelector('#kcMobileBottomBar') || content.querySelector('#kcMobileBottomBar') || document.getElementById('kcMobileBottomBar');
            if (existingBar && existingBar.parentNode !== drawer) {
                drawer.appendChild(existingBar);
            }
        }
    };

    window.refreshCheckoutView = function() {
        var drawer  = document.getElementById('cb-checkout-view');
        var content = document.getElementById('cb-checkout-content');
        if (!drawer || !content || !drawer.classList.contains('open')) return;

        var formData = new FormData();
        formData.append('action', 'koux_checkout_get_html');

        fetchWithRetry(AJAX_URL, { method: 'POST', body: formData })
            .then(function(r) { return r.text(); })
            .then(function(rawText) {
                var html = '';
                try {
                    var res = JSON.parse(rawText);
                    if (res.success && res.data && res.data.html) {
                        html = res.data.html;
                    } else if (res.data && res.data.html) {
                        html = res.data.html;
                    }
                } catch(e) {
                    html = rawText;
                }
                if (html) {
                    var prevBar = drawer.querySelector('#kcMobileBottomBar');
                    if (prevBar) prevBar.remove();
                    content.innerHTML = html;
                    var scripts = content.querySelectorAll('script');
                    scripts.forEach(function(s) {
                        var newScript = document.createElement('script');
                        newScript.textContent = s.textContent;
                        document.body.appendChild(newScript);
                    });
                    var newBar = content.querySelector('#kcMobileBottomBar') || drawer.querySelector('#kcMobileBottomBar') || document.getElementById('kcMobileBottomBar');
                    if (newBar && newBar.parentNode !== drawer) {
                        drawer.appendChild(newBar);
                    }
                }
            })
            .catch(function(e) {
                console.error('Error al actualizar checkout:', e);
            });
    };

    window.closeCheckoutView = function(skipHistory) {
        var drawer  = document.getElementById('cb-checkout-view');
        var overlay = document.getElementById('cb-checkout-overlay');

        document.body.classList.remove('cb-checkout-open');

        // Retirar inmediatamente cualquier barra flotante que haya quedado huérfana en el body
        var orphanedBar = document.body.querySelector(':scope > #kcMobileBottomBar');
        if (orphanedBar) orphanedBar.remove();

        if (drawer) drawer.classList.remove('open');
        if (overlay) overlay.classList.remove('open');

        // Restore the previous pill state
        var cartBtn = document.getElementById('cb-cart');
        if (cartBtn) {
            cartBtn.classList.remove('active');
            cartBtn.classList.remove('has-product-crumb');
            var crumb = cartBtn.querySelector('.cb-pill-crumb');
            if (crumb) crumb.remove();
        }

        if (window._checkoutPrevPill) {
            window._checkoutPrevPill.classList.add('active');
            delete window._checkoutPrevPill;
        }

        resetHeaderBreadcrumbPill();

        if (!skipHistory && window.history) {
            if (window.history.state && window.history.state.cbCheckoutView) {
                window.history.back();
            } else {
                safePushState(null, '', HOME_URL);
            }
        }

        if (typeof updateEdgeArrows === 'function') updateEdgeArrows();
    };

    // ─── Checkout Drawer Swipe Handler (disabled to prevent accidental closing on form interactions) ───
    function initCheckoutSwipe() {
        // Disabled intentionally so micro-touch movements during form filling do not close the checkout.
    }

    var currentActiveVariationId = null;
    var savedCatalogScrollTop = 0;
    var savedRowIndex = 0;
    var crumbTimer = null;

    function updateHeaderBreadcrumbPill(pName, startTimer, parentLabel, targetEl) {
        clearTimeout(crumbTimer);
        var activePill = targetEl || document.querySelector('.cb-cat-pill.active');
        if (!activePill) return;

        // If a parentLabel is provided, override the pill's visible text
        if (parentLabel) {
            var childNodes = activePill.childNodes;
            for (var i = 0; i < childNodes.length; i++) {
                if (childNodes[i].nodeType === 3 && childNodes[i].textContent.trim()) {
                    // Save original text for restoration later
                    activePill._originalText = childNodes[i].textContent.trim();
                    childNodes[i].textContent = parentLabel;
                    break;
                }
            }
        }

        var existingCrumb = activePill.querySelector('.cb-pill-crumb');
        if (!existingCrumb) {
            existingCrumb = document.createElement('span');
            existingCrumb.className = 'cb-pill-crumb';
            activePill.appendChild(existingCrumb);
        }

        activePill.classList.add('has-product-crumb');
        var txt = pName ? pName : 'Cargando...';
        existingCrumb.innerHTML = '<span class="cb-pill-crumb-sep"> - </span><span class="cb-pill-crumb-text">' + txt + '</span><span class="cb-pill-crumb-dot" title="' + txt + '"></span>';
        existingCrumb.classList.remove('folded');

        var isDesktop = window.innerWidth > 640;
        var shouldCollapseDesktop = <?php echo $pills_autocollapse_dt ? 'true' : 'false'; ?>;
        var shouldCollapseMobile  = <?php echo $pills_autocollapse_mb ? 'true' : 'false'; ?>;
        var willCollapse = isDesktop ? shouldCollapseDesktop : shouldCollapseMobile;

        if (startTimer && willCollapse) {
            crumbTimer = setTimeout(function() {
                foldHeaderBreadcrumbPill();
            }, 2500);
        }
    }

    function foldHeaderBreadcrumbPill() {
        var isDesktop = window.innerWidth > 640;
        var shouldCollapseDesktop = <?php echo $pills_autocollapse_dt ? 'true' : 'false'; ?>;
        var shouldCollapseMobile  = <?php echo $pills_autocollapse_mb ? 'true' : 'false'; ?>;
        if (isDesktop && !shouldCollapseDesktop) return; // No contraer en Desktop si no está activado
        if (!isDesktop && !shouldCollapseMobile) return; // No contraer en Móvil si no está activado

        var activePill = document.querySelector('.cb-cat-pill.active');
        if (!activePill) return;
        var crumb = activePill.querySelector('.cb-pill-crumb');
        if (crumb) {
            crumb.classList.add('folded');
        }
    }

    function resetHeaderBreadcrumbPill() {
        clearTimeout(crumbTimer);
        var pills = document.querySelectorAll('.cb-cat-pill');
        pills.forEach(function(pill) {
            pill.classList.remove('has-product-crumb');
            var crumb = pill.querySelector('.cb-pill-crumb');
            if (crumb) crumb.remove();
        });
    }

    window.openProductView = function(productId, productUrl, productName, isDirectLanding) {
        var drawer  = document.getElementById('cb-product-view');
        var overlay = document.getElementById('cb-product-overlay');
        var skeleton= document.getElementById('cb-pv-skeleton');
        var content = document.getElementById('cb-pv-content');
        var catalog = document.getElementById('cb-catalog');

        if (!drawer) return;

        _kaProductStartTime = Date.now();
        _kaCurrentProductId = productId;
        _kaCurrentProductName = productName || ('Producto #' + productId);

        if (typeof window.KouxAnalytics === 'object' && typeof window.KouxAnalytics.track === 'function') {
            window.KouxAnalytics.track('product_view', {
                product_id: productId,
                product_name: _kaCurrentProductName,
                category: state.currentCategory || ''
            });
        }

        // Persist catalog position
        if (catalog) {
            savedCatalogScrollTop = catalog.scrollTop;
        }
        savedRowIndex = state.currentRow;

        drawer.classList.remove('cb-single-mode-drawer', 'cb-single-mode-immersive', 'cb-single-mode-editorial', 'is-scrolled');
        drawer.classList.add('cb-single-mode-' + (SINGLE_DESIGN || 'drawer'));
        drawer.scrollTop = 0;
        drawer.classList.add('open');
        document.body.classList.add('cb-product-modal-open');
        if (overlay) overlay.classList.add('open');
        if (skeleton) skeleton.style.display = 'flex';
        if (content) { content.style.display = 'none'; content.innerHTML = ''; }

        if (typeof updateEdgeArrows === 'function') updateEdgeArrows();

        var scrollArrow = document.getElementById('cb-scroll-indicator');
        if (scrollArrow) scrollArrow.classList.remove('hidden');

        // Update header pill breadcrumb
        updateHeaderBreadcrumbPill(productName, false);

        if (isDirectLanding) {
            safeReplaceState({ cbProductView: true, productId: productId, isDirectLanding: true }, '', productUrl || window.location.href);
        } else if (productUrl) {
            safePushState({ cbProductView: true, productId: productId }, '', productUrl);
        }

        var formData = new FormData();
        formData.append('action', 'koux_get_product_detail');
        formData.append('product_id', productId);
        formData.append('is_wholesale', IS_WHOLESALE ? '1' : '0');

        // Token: ignora respuestas viejas si el usuario abrió otro producto
        var reqToken = (window._cbPvReqToken = (window._cbPvReqToken || 0) + 1);

        // Lectura completa (headers + body) con límite de tiempo: en WebViews de Instagram
        // el body podía quedar colgado y el skeleton giraba para siempre.
        function cbPvRequest(useGet) {
            var p = useGet
                ? fetch(AJAX_URL + (AJAX_URL.indexOf('?') === -1 ? '?' : '&') + 'action=koux_get_product_detail&product_id=' + encodeURIComponent(productId) + '&is_wholesale=' + (IS_WHOLESALE ? '1' : '0') + '&_=' + Date.now(), { method: 'GET', credentials: 'same-origin', cache: 'no-store' })
                : fetchWithRetry(AJAX_URL, { method: 'POST', body: formData, credentials: 'same-origin' }, 2);
            var full = p.then(function(r) {
                if (r.status === 429) throw new Error('rate_limited');
                return r.text().then(function(text) {
                    try { return JSON.parse(text); } catch(e) { throw new Error('parse_error'); }
                });
            });
            return Promise.race([full, new Promise(function(_, rej) {
                setTimeout(function() { rej(new Error('timeout')); }, useGet ? 10000 : 12000);
            })]);
        }

        cbPvRequest(false)
            .catch(function(e) {
                if (reqToken !== window._cbPvReqToken) throw e;
                if (e && e.message === 'rate_limited') throw e;
                return cbPvRequest(true); // Fallback GET (evita bloqueos de POST en apps)
            })
            .then(function(res) {
                if (reqToken !== window._cbPvReqToken) return;
                if (res && res.success && res.data) {
                    if (res.data.name) _kaCurrentProductName = res.data.name;
                    renderProductViewData(res.data);
                    updateHeaderBreadcrumbPill(res.data.name, true);
                } else {
                    var msg = (res && res.data && res.data.message) ? res.data.message : 'No se pudo cargar la información del producto.';
                    throw new Error(msg);
                }
            })
            .catch(function(e) {
                if (reqToken !== window._cbPvReqToken) return;
                console.error('Error al obtener detalle del producto:', e);
                if (skeleton) skeleton.style.display = 'none';
                if (content) {
                    content.style.display = 'block';
                    var errMsg = (e.message === 'rate_limited')
                        ? 'El servidor está recibiendo muchas consultas. Por favor, aguarde unos segundos y vuelva a intentarlo.'
                        : ((e.message === 'timeout' || e.message === 'parse_error' || !e.message) ? 'La conexión está lenta. Tocá reintentar.' : e.message);
                    content.innerHTML = '<div style="padding:40px 20px;text-align:center;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:14px;min-height:50vh;">' +
                        '<div style="font-size:28px;">⚠️</div>' +
                        '<div style="font-size:15px;color:#fff;font-weight:600;">' + errMsg + '</div>' +
                        '<button type="button" onclick="openProductView(' + productId + ', \'' + (productUrl || '') + '\', \'' + (productName || '') + '\')" style="margin-top:10px;background:#c9a84c;color:#0a0a0a;border:none;padding:10px 22px;border-radius:20px;font-size:12px;font-weight:700;cursor:pointer;text-transform:uppercase;letter-spacing:0.05em;">Reintentar</button>' +
                        '</div>';
                }
            });
    };

    window.closeProductView = function(skipHistory) {
        var drawer  = document.getElementById('cb-product-view');
        var overlay = document.getElementById('cb-product-overlay');
        var catalog = document.getElementById('cb-catalog');

        document.body.classList.remove('cb-product-modal-open');

        if (_kaProductStartTime && _kaCurrentProductId) {
            var elapsed = Date.now() - _kaProductStartTime;
            if (elapsed > 800 && typeof window.KouxAnalytics === 'object' && typeof window.KouxAnalytics.sendEvent === 'function') {
                window.KouxAnalytics.sendEvent('product_duration', {
                    product_id: _kaCurrentProductId,
                    product_name: _kaCurrentProductName,
                    duration_ms: elapsed
                });
            }
            _kaProductStartTime = 0;
            _kaCurrentProductId = null;
        }

        if (drawer) {
            drawer.classList.remove('open', 'is-scrolled');
            drawer.style.transform = '';
            drawer.style.transition = '';
        }
        if (overlay) overlay.classList.remove('open');

        if (typeof updateEdgeArrows === 'function') updateEdgeArrows();

        // Reset breadcrumb pill
        resetHeaderBreadcrumbPill();

        // Restore catalog scroll position
        if (catalog && savedCatalogScrollTop > 0) {
            catalog.scrollTop = savedCatalogScrollTop;
        }
        if (typeof updateProgressDots === 'function') {
            updateProgressDots(savedRowIndex);
        }

        var wasDirectLanding = !!(window.history && window.history.state && window.history.state.isDirectLanding);
        if (!skipHistory) {
            if (wasDirectLanding) {
                safePushState({ cbCategory: state.currentCategory || 'all' }, '', HOME_URL);
            } else if (window.history && window.history.state && window.history.state.cbProductView) {
                window.history.back();
            }
        }
    };

    function renderProductViewData(data) {
        if (data && data.name) {
            _kaCurrentProductName = data.name;
        }
        var skeleton= document.getElementById('cb-pv-skeleton');
        var content = document.getElementById('cb-pv-content');
        if (skeleton) skeleton.style.display = 'none';
        if (!content) return;

        var firstInStockVar = null;
        if (data.is_variable && data.variations && data.variations.length) {
            firstInStockVar = data.variations.find(function(v) { return v.is_in_stock; }) || data.variations[0];
        }
        currentActiveVariationId = firstInStockVar ? firstInStockVar.variation_id : null;

        var mainImg = data.gallery.length ? data.gallery[0] : null;
        var thumbsHtml = '';

        if (data.gallery && data.gallery.length > 0) {
            data.gallery.forEach(function(g, idx) {
                thumbsHtml += '<div class="cb-pv-thumb-item ' + (idx === 0 ? 'active' : '') + '" data-img-url="' + g.url + '" data-img-srcset="' + (g.srcset||'') + '">' +
                    '<img src="' + g.thumb + '" alt="' + g.alt + '" loading="lazy">' +
                '</div>';
            });
        }

        var pvGalUrls = (data.gallery || []).map(function(g) { return g && g.url ? g.url : ''; }).filter(Boolean);
        var pvGalAttr = pvGalUrls.length > 1 ? ' data-pv-gallery="' + JSON.stringify(pvGalUrls).replace(/"/g, '&quot;') + '"' : '';
        var pvVid = data.video || {};
        var videoHtml = '';
        if (pvVid.mp4 || pvVid.webm) {
            videoHtml = '<video class="cb-pv-video" muted loop playsinline preload="none" disablepictureinpicture aria-hidden="true" tabindex="-1"' +
                (pvVid.mp4 ? ' data-src="' + pvVid.mp4 + '"' : '') +
                (pvVid.webm ? ' data-src-webm="' + pvVid.webm + '"' : '') + '></video>';
            if (mainImg) {
                thumbsHtml += '<div class="cb-pv-thumb-item cb-pv-thumb-video" data-video="1">' +
                    '<img src="' + (mainImg.thumb || mainImg.url) + '" alt="Video" loading="lazy"><span class="cb-pv-play">&#9654;</span></div>';
            }
        }

        var pricing = data.pricing || {};
        var isWs = pricing.is_wholesale || IS_WHOLESALE;
        var priceCashHtml = '';
        var priceInstHtml = '';
        var priceLabelHtml = '';
        var wsColor = pricing.wholesale_color || WHOLESALE_COLOR || '#00d4aa';
        var wsLabel = pricing.wholesale_label || WHOLESALE_LABEL || 'Precio mayorista';
        var wsDisc = pricing.wholesale_discount || WHOLESALE_DISCOUNT || 20;

        if (isWs) {
            var origPrice = pricing.original_price ? '$' + pricing.original_price : '';
            priceCashHtml = '<span style="color:' + wsColor + ' !important;">$' + (pricing.cash_price || '') + '</span>';
            priceLabelHtml = '<span class="cb-pv-price-cash-label" style="color:' + wsColor + ' !important;">' + wsLabel + '</span>';
            priceInstHtml = origPrice ? '<div style="font-size:13px; opacity:0.75; margin-top:3px;"><span style="text-decoration:line-through;">Lista: ' + origPrice + '</span> <strong style="color:' + wsColor + '; margin-left:6px;">(' + wsDisc + '% OFF)</strong></div>' : '';
        } else {
            priceCashHtml = pricing.cash_price ? '$' + pricing.cash_price : '';
            priceLabelHtml = '<span class="cb-pv-price-cash-label">en transferencia</span>';
            var instTotal = pricing.installment_total || (pricing.installment_amount ? Math.round(parseFloat(String(pricing.installment_amount).replace(/\./g, '')) * (parseInt(pricing.installments, 10) || 1)).toLocaleString('es-AR') : '');
            priceInstHtml = pricing.installment_amount ? '<div class="cb-pv-price-inst">' + pricing.installments + ' pagos de $' + pricing.installment_amount + (instTotal ? ' <span class="cb-inst-total">($' + instTotal + ')</span>' : '') + '</div>' : '';
        }

        var attributesHtml = '';
        if (data.is_variable && data.attributes && data.attributes.length > 0) {
            data.attributes.forEach(function(attr) {
                attributesHtml += '<div class="cb-pv-size-section">';
                attributesHtml += '<div class="cb-pv-size-label"><span class="cb-pv-select-text">SELECCIONAR ' + attr.name.toUpperCase() + ':</span>';
                if (data.size_chart_url) {
                    attributesHtml += '<button type="button" class="cb-pv-size-guide-btn" data-sc-url="' + data.size_chart_url + '">Guía de Talles</button>';
                }
                attributesHtml += '</div>';
                attributesHtml += '<div class="cb-pv-size-pills">';

                attr.options.forEach(function(opt, optIdx) {
                    var attrKey = attr.taxonomy;
                    var isOut = false;
                    var isSelected = false;
                    
                    if (firstInStockVar && firstInStockVar.attributes) {
                        var varVal = String(firstInStockVar.attributes[attrKey] || firstInStockVar.attributes['attribute_' + attrKey] || '').toLowerCase();
                        isSelected = (varVal === String(opt.slug).toLowerCase() || (varVal === '' && optIdx === 0));
                    }
                    
                    // Check if ANY variation with this option is out of stock
                    var hasStock = data.variations ? data.variations.some(function(v) {
                        var val = String(v.attributes[attrKey] || v.attributes['attribute_' + attrKey] || '').toLowerCase();
                        return (val === String(opt.slug).toLowerCase() || val === '') && v.is_in_stock;
                    }) : true;
                    isOut = !hasStock;
                    
                    var pillClasses = 'cb-pv-size-pill' + (isOut ? ' out-of-stock' : '') + (isSelected ? ' active' : '');
                    var disAttr = isOut ? ' disabled title="Sin stock"' : '';
                    attributesHtml += '<button type="button" class="' + pillClasses + '" data-slug="' + opt.slug + '"' + disAttr + '>' + opt.name + '</button>';
                });

                attributesHtml += '</div></div>';
            });
        } else if (data.size_chart_url) {
            attributesHtml += '<div class="cb-pv-size-section"><div class="cb-pv-size-label"><button type="button" class="cb-pv-size-guide-btn" data-sc-url="' + data.size_chart_url + '">Guía de Talles</button></div></div>';
        }

        var qualityShowcaseHtml = '' +
            '<div class="cb-pv-features-container">' +
                '<div class="cb-pv-features-header">' +
                    '<span class="cb-pv-features-badge">CALIDAD & DISTINCIÓN KOUX</span>' +
                    '<h4 class="cb-pv-features-title">CONFECCIÓN ARTESANAL DE PRIMERA LÍNEA</h4>' +
                '</div>' +
                '<div class="cb-pv-features-grid">' +
                    '<div class="cb-pv-feature-card">' +
                        '<div class="cb-pv-feature-icon-wrap">' +
                            '<img class="cb-pv-feature-icon-img" src="https://koux.com.ar/wp-content/uploads/revslider/descripcionproducto/noun_durable_29529301.png" alt="Herrajes metálicos">' +
                        '</div>' +
                        '<div class="cb-pv-feature-info">' +
                            '<h5 class="cb-pv-feature-name">Herrajes metálicos y de calidad</h5>' +
                            '<p class="cb-pv-feature-desc">Cierres YKK y botones de alta duración para máxima resistencia.</p>' +
                        '</div>' +
                    '</div>' +
                    '<div class="cb-pv-feature-card">' +
                        '<div class="cb-pv-feature-icon-wrap">' +
                            '<img class="cb-pv-feature-icon-img" src="https://koux.com.ar/wp-content/uploads/revslider/descripcionproducto/noun_leather_7489041.png" alt="Cuero de Primera línea">' +
                        '</div>' +
                        '<div class="cb-pv-feature-info">' +
                            '<h5 class="cb-pv-feature-name">Cuero de Primera línea</h5>' +
                            '<p class="cb-pv-feature-desc">Cuero legítimo argentino seleccionado a mano, suave y resistente.</p>' +
                        '</div>' +
                    '</div>' +
                    '<div class="cb-pv-feature-card">' +
                        '<div class="cb-pv-feature-icon-wrap">' +
                            '<img class="cb-pv-feature-icon-img" src="https://koux.com.ar/wp-content/uploads/revslider/descripcionproducto/noun_lifespan_22897131.png" alt="Alta durabilidad">' +
                        '</div>' +
                        '<div class="cb-pv-feature-info">' +
                            '<h5 class="cb-pv-feature-name">Alta durabilidad</h5>' +
                            '<p class="cb-pv-feature-desc">Materiales nobles y costuras reforzadas con hasta 10 años de duración.</p>' +
                        '</div>' +
                    '</div>' +
                    '<div class="cb-pv-feature-card">' +
                        '<div class="cb-pv-feature-icon-wrap">' +
                            '<img class="cb-pv-feature-icon-img" src="https://koux.com.ar/wp-content/uploads/revslider/descripcionproducto/noun_Water_27429531.png" alt="Resistente al agua">' +
                        '</div>' +
                        '<div class="cb-pv-feature-info">' +
                            '<h5 class="cb-pv-feature-name">Resistente al agua</h5>' +
                            '<p class="cb-pv-feature-desc">Tratamiento especial del cuero ideal para protegerte ante lluvias y humedad.</p>' +
                        '</div>' +
                    '</div>' +
                    '<div class="cb-pv-feature-card">' +
                        '<div class="cb-pv-feature-icon-wrap">' +
                            '<img class="cb-pv-feature-icon-img" src="https://koux.com.ar/wp-content/uploads/revslider/descripcionproducto/noun_Frosty-day_7752661.png" alt="Para todos los climas">' +
                        '</div>' +
                        '<div class="cb-pv-feature-info">' +
                            '<h5 class="cb-pv-feature-name">Para todos los climas</h5>' +
                            '<p class="cb-pv-feature-desc">Aislamiento térmico natural adaptable a todas las estaciones del año.</p>' +
                        '</div>' +
                    '</div>' +
                    '<div class="cb-pv-feature-card">' +
                        '<div class="cb-pv-feature-icon-wrap">' +
                            '<img class="cb-pv-feature-icon-img" src="https://koux.com.ar/wp-content/uploads/revslider/descripcionproducto/noun_Wind_11741481.png" alt="Efecto cortaviento">' +
                        '</div>' +
                        '<div class="cb-pv-feature-info">' +
                            '<h5 class="cb-pv-feature-name">Efecto cortaviento</h5>' +
                            '<p class="cb-pv-feature-desc">Ideal para protegerte de fuertes vientos cálidos y helados en tus traslados.</p>' +
                        '</div>' +
                    '</div>' +
                    '<div class="cb-pv-feature-card">' +
                        '<div class="cb-pv-feature-icon-wrap">' +
                            '<img class="cb-pv-feature-icon-img" src="https://koux.com.ar/wp-content/uploads/revslider/descripcionproducto/noun_Motorcycle_17919861.png" alt="Protección a motociclistas">' +
                        '</div>' +
                        '<div class="cb-pv-feature-info">' +
                            '<h5 class="cb-pv-feature-name">Protección a motociclistas</h5>' +
                            '<p class="cb-pv-feature-desc">Resistencia frente a la abrasión y calidad insuperable para viajes cotidianos.</p>' +
                        '</div>' +
                    '</div>' +
                    '<div class="cb-pv-feature-card">' +
                        '<div class="cb-pv-feature-icon-wrap">' +
                            '<img class="cb-pv-feature-icon-img" src="https://koux.com.ar/wp-content/uploads/revslider/descripcionproducto/noun_ecologic_21348081.png" alt="Eco-friendly">' +
                        '</div>' +
                        '<div class="cb-pv-feature-info">' +
                            '<h5 class="cb-pv-feature-name">Eco-friendly</h5>' +
                            '<p class="cb-pv-feature-desc">Somos una industria derivada que cuida sus procesos con curtiembres responsables.</p>' +
                        '</div>' +
                    '</div>' +
                    '<div class="cb-pv-feature-card">' +
                        '<div class="cb-pv-feature-icon-wrap">' +
                            '<img class="cb-pv-feature-icon-img" src="https://koux.com.ar/wp-content/uploads/revslider/descripcionproducto/noun_pocket_21906701.png" alt="Practicidad en la moda">' +
                        '</div>' +
                        '<div class="cb-pv-feature-info">' +
                            '<h5 class="cb-pv-feature-name">Practicidad en la moda</h5>' +
                            '<p class="cb-pv-feature-desc">Diseños pensados con bolsillos internos y ergonomía para el día a día.</p>' +
                        '</div>' +
                    '</div>' +
                '</div>' +
            '</div>';

        var cleanExtraContent = (data.content_html || '').replace(/\[\/?vc_[^\]]*\]/gi, '').trim();
        var extraDescMobile = cleanExtraContent ? '<div class="cb-pv-extra-desc" style="margin-top:24px; padding-top:20px; border-top:1px solid rgba(255,255,255,0.08); font-size:13px; color:rgba(255,255,255,0.75); line-height:1.6;">' + cleanExtraContent + '</div>' : '';
        var extraDescDesktop = cleanExtraContent ? '<div class="cb-pv-extra-desc" style="margin-top:32px; padding-top:24px; border-top:1px solid rgba(255,255,255,0.08); font-size:14px; color:rgba(255,255,255,0.75); line-height:1.6;">' + cleanExtraContent + '</div>' : '';

        var html = '' +
            /* ─── MOBILE STICKY STAGE SYSTEM (Morphing single elements) ─── */
            '<div class="cb-pv-m-wrapper">' +
                '<div class="cb-pv-snap-anchor" data-m-stage="1"></div>' +
                '<div class="cb-pv-snap-anchor cb-pv-m-stage3-anchor" data-m-stage="2">' +
                '<div class="cb-pv-m-stage3-wrap">' +
                    '<div class="cb-pv-second-scroll-mobile">' +
                        qualityShowcaseHtml +
                        extraDescMobile +
                    '</div>' +
                '</div>' +
                '</div>' +
                
                '<div class="cb-pv-m-sticky-ui is-stage-1">' +
                    '<div class="cb-pv-m-top-group">' +
                        '<div class="cb-pv-gallery-main"' + pvGalAttr + '>' +
                            (mainImg ? '<img class="cb-pv-main-img-el" src="' + mainImg.url + '" srcset="' + (mainImg.srcset||'') + '" alt="' + mainImg.alt + '" onload="if(this.naturalWidth)this.classList.add(\'is-loaded\');">' : '') +
                            videoHtml +
                        '</div>' +
                        '<div class="cb-pv-thumbs-container">' +
                            '<div class="cb-pv-thumbs-list">' + thumbsHtml + '</div>' +
                            (CONTACT_ENABLED ? '<button type="button" class="cb-pv-m-contact-action" id="cb-pv-m-contact-btn">' +
                                '<span class="cb-pv-m-contact-icon"><svg width="15" height="15" viewBox="0 0 512 512" fill="currentColor"><path d="M256.064 0C114.624 0 0 114.304 0 255.808c0 56.16 18.272 108.192 48.736 150.688L0 512l108.736-30.72C150.176 509.44 199.68 523.2 256.064 523.2c141.44 0 256-114.304 256-255.808S397.504 0 256.064 0zm128.32 372.928c-10.688 22.528-35.136 38.4-57.728 42.112-14.528 2.368-32.768 4.256-94.624-20.224-79.808-31.552-131.2-107.776-135.2-112.704-3.904-4.896-32.64-43.36-32.64-82.688 0-39.36 20.704-58.944 28.288-67.136 7.552-8.192 16.512-10.24 22.016-10.24 5.472 0 10.944.064 15.744.256 5.024.192 11.776-1.92 18.432 14.08 6.656 16 22.592 55.36 24.576 59.392 2.016 4.032 3.36 8.768 1.024 14.08-2.368 5.376-5.248 7.808-8.704 12.48-3.456 4.704-6.112 7.68-3.84 11.808 2.24 4.096 17.344 27.52 37.184 44.48 25.6 21.888 47.168 28.672 53.952 31.872 6.752 3.2 10.688 2.688 14.624-1.6 3.904-4.288 16.64-19.456 21.12-26.176 4.448-6.656 8.896-5.536 15.04-3.328 6.144 2.24 39.2 18.496 45.888 21.856 6.72 3.36 11.2 5.024 12.864 7.84 1.632 2.816 1.632 16.384-5.024 38.912z"/></svg></span>' +
                                '<span class="cb-pv-m-contact-label">' + (CONTACT_FLOAT_TEXT || 'WhatsApp & Local') + '</span>' +
                            '</button>' : '') +
                        '</div>' +
                    '</div>' +
                    '<div class="cb-pv-m-interaction-panel">' +
                        attributesHtml +
                        '<div class="cb-pv-cta-box">' +
                            (data.size_chart_url ? '<button type="button" class="cb-pv-size-guide-btn" data-sc-url="' + data.size_chart_url + '">Guía de talles</button>' : '') +
                            '<button type="button" class="cb-pv-add-cart-btn" data-product-id="' + data.id + '">AÑADIR AL CARRITO</button>' +
                        '</div>' +
                    '</div>' +
                    '<div class="cb-pv-hero-summary-bar">' +
                        '<div class="cb-pv-hero-name-col">' +
                            '<span class="cb-pv-category-mini">' + (data.category_name || '') + '</span>' +
                            '<h2 class="cb-pv-title-mini">' + data.name + '</h2>' +
                        '</div>' +
                        '<div class="cb-pv-hero-price-col">' +
                            '<span class="cb-pv-price-cash-mini">' + priceCashHtml + (isWs ? ' <small style="color:' + wsColor + '; font-weight:700; font-size:11px;">' + wsLabel + '</small>' : '') + '</span>' +
                            (!isWs && pricing.installment_amount ? '<span class="cb-pv-price-inst-mini">' + pricing.installments + ' pagos de $' + pricing.installment_amount + '</span>' : '') +
                        '</div>' +
                    '</div>' +
                '</div>' +
            '</div>' +

            /* ─── DESKTOP STAGES (hidden on mobile) ─── */
            '<div class="cb-pv-dt-wrapper">' +
                '<section class="cb-pv-stage cb-pv-stage-1">' +
                    '<div class="cb-pv-dt-stage1-wrap">' +
                        '<div class="cb-pv-gallery-col">' +
                            '<div class="cb-pv-gallery-main"' + pvGalAttr + '>' +
                                (mainImg ? '<img class="cb-pv-main-img-el" src="' + mainImg.url + '" srcset="' + (mainImg.srcset||'') + '" alt="' + mainImg.alt + '" onload="if(this.naturalWidth)this.classList.add(\'is-loaded\');">' : '') +
                            videoHtml +
                            '</div>' +
                            '<div class="cb-pv-thumbs-dt">' + thumbsHtml + '</div>' +
                        '</div>' +
                        '<div class="cb-pv-details">' +
                            '<div class="cb-pv-details-header">' +
                                '<div class="cb-pv-category">' + (data.category_name || '') + '</div>' +
                                '<h1 class="cb-pv-title">' + data.name + '</h1>' +
                            '</div>' +
                            '<div class="cb-pv-price-card">' +
                                '<div class="cb-pv-price-cash">' + priceCashHtml + ' ' + priceLabelHtml + '</div>' +
                                priceInstHtml +
                            '</div>' +
                            (data.short_description ? '<div class="cb-pv-short-desc" style="font-size:14px; opacity:0.8; line-height:1.5;">' + data.short_description + '</div>' : '') +
                            attributesHtml +
                            '<div class="cb-pv-cta-box" style="margin-top:16px;">' +
                                '<button type="button" class="cb-pv-add-cart-btn" data-product-id="' + data.id + '" style="width:100%;">AÑADIR AL CARRITO</button>' +
                            '</div>' +
                        '</div>' +
                    '</div>' +
                '</section>' +
                '<section class="cb-pv-stage cb-pv-stage-2">' +
                    '<div class="cb-pv-dt-stage2-wrap">' +
                        '<div class="cb-pv-second-scroll">' +
                            qualityShowcaseHtml +
                            extraDescDesktop +
                        '</div>' +
                    '</div>' +
                '</section>' +
            '</div>';

        content.innerHTML = html;
        content.style.display = 'block';

        bindProductViewEvents(data);
    };

    window.getSizeChartPresetHTML = function(type) {
        var str = String(type || '').toLowerCase();
        var isRamona = (str.indexOf('ramona') !== -1 || str.indexOf('femenin') !== -1 || str.indexOf('mujer') !== -1);
        
        var title = isRamona ? 'Tabla de Talles — Modelo Ramona' : 'Tabla de Talles — Masculino';
        var brand = 'KOUX CUEROS';

        var cfg = window.KOUX_SIZE_CHART_CONFIG || {};
        var coordsFem = cfg.coords_fem || {};
        var coordsMasc = cfg.coords_masc || {};

        var rowsHtml = '';
        if (isRamona) {
            rowsHtml = '' +
                '<tr data-part="mangas">' +
                    '<td class="sticky-col">Mangas</td>' +
                    '<td data-cm="60" data-in="23.6">60</td>' +
                    '<td data-cm="61" data-in="24.0">61</td>' +
                    '<td data-cm="62" data-in="24.4">62</td>' +
                    '<td data-cm="63" data-in="24.8">63</td>' +
                    '<td data-cm="64" data-in="25.2">64</td>' +
                '</tr>' +
                '<tr data-part="espalda">' +
                    '<td class="sticky-col">Espalda</td>' +
                    '<td data-cm="34" data-in="13.4">34</td>' +
                    '<td data-cm="36" data-in="14.2">36</td>' +
                    '<td data-cm="38" data-in="15.0">38</td>' +
                    '<td data-cm="40" data-in="15.7">40</td>' +
                    '<td data-cm="42" data-in="16.5">42</td>' +
                '</tr>' +
                '<tr data-part="cadera">' +
                    '<td class="sticky-col">Cont. Cadera</td>' +
                    '<td data-cm="84" data-in="33.1">84</td>' +
                    '<td data-cm="88" data-in="34.6">88</td>' +
                    '<td data-cm="95" data-in="37.4">95</td>' +
                    '<td data-cm="102" data-in="40.2">102</td>' +
                    '<td data-cm="112" data-in="44.1">112</td>' +
                '</tr>' +
                '<tr data-part="cintura">' +
                    '<td class="sticky-col">Cont. Cintura</td>' +
                    '<td data-cm="80-82" data-in="31.5-32.3">80-82</td>' +
                    '<td data-cm="84-88" data-in="33.1-34.6">84-88</td>' +
                    '<td data-cm="89-91" data-in="35.0-35.8">89-91</td>' +
                    '<td data-cm="93-95" data-in="36.6-37.4">93-95</td>' +
                    '<td data-cm="104-106" data-in="40.9-41.7">104-106</td>' +
                '</tr>' +
                '<tr data-part="busto">' +
                    '<td class="sticky-col">Cont. Busto</td>' +
                    '<td data-cm="90-92" data-in="35.4-36.2">90-92</td>' +
                    '<td data-cm="98-100" data-in="38.6-39.4">98-100</td>' +
                    '<td data-cm="102-104" data-in="40.2-40.9">102-104</td>' +
                    '<td data-cm="104-106" data-in="40.9-41.7">104-106</td>' +
                    '<td data-cm="112-114" data-in="44.1-44.9">112-114</td>' +
                '</tr>' +
                '<tr data-part="prenda">' +
                    '<td class="sticky-col">Largo de prenda</td>' +
                    '<td data-cm="55" data-in="21.7">55</td>' +
                    '<td data-cm="56" data-in="22.0">56</td>' +
                    '<td data-cm="58" data-in="22.8">58</td>' +
                    '<td data-cm="59" data-in="23.2">59</td>' +
                    '<td data-cm="60" data-in="23.6">60</td>' +
                '</tr>';
        } else {
            rowsHtml = '' +
                '<tr data-part="mangas">' +
                    '<td class="sticky-col">Mangas</td>' +
                    '<td data-cm="66" data-in="26.0">66</td>' +
                    '<td data-cm="67" data-in="26.4">67</td>' +
                    '<td data-cm="68" data-in="26.8">68</td>' +
                    '<td data-cm="69" data-in="27.2">69</td>' +
                    '<td data-cm="70" data-in="27.6">70</td>' +
                '</tr>' +
                '<tr data-part="espalda">' +
                    '<td class="sticky-col">Espalda</td>' +
                    '<td data-cm="44" data-in="17.3">44</td>' +
                    '<td data-cm="46" data-in="18.1">46</td>' +
                    '<td data-cm="48" data-in="18.9">48</td>' +
                    '<td data-cm="50" data-in="19.7">50</td>' +
                    '<td data-cm="50" data-in="19.7">50</td>' +
                '</tr>' +
                '<tr data-part="cadera">' +
                    '<td class="sticky-col">Cont. Cadera</td>' +
                    '<td data-cm="96" data-in="37.8">96</td>' +
                    '<td data-cm="100" data-in="39.4">100</td>' +
                    '<td data-cm="104" data-in="40.9">104</td>' +
                    '<td data-cm="110" data-in="43.3">110</td>' +
                    '<td data-cm="117" data-in="46.1">117</td>' +
                '</tr>' +
                '<tr data-part="hombros">' +
                    '<td class="sticky-col">Hombros</td>' +
                    '<td data-cm="14" data-in="5.5">14</td>' +
                    '<td data-cm="15" data-in="5.9">15</td>' +
                    '<td data-cm="16" data-in="6.3">16</td>' +
                    '<td data-cm="17" data-in="6.7">17</td>' +
                    '<td data-cm="17" data-in="6.7">17</td>' +
                '</tr>' +
                '<tr data-part="prenda">' +
                    '<td class="sticky-col">Largo de prenda</td>' +
                    '<td data-cm="66" data-in="26.0">66</td>' +
                    '<td data-cm="66" data-in="26.0">66</td>' +
                    '<td data-cm="67" data-in="26.4">67</td>' +
                    '<td data-cm="68" data-in="26.8">68</td>' +
                    '<td data-cm="68" data-in="26.8">68</td>' +
                '</tr>';
        }

        var tagsHtml = isRamona ?
            '<span class="koux-sc-tag" data-part="busto">Contorno Busto</span>' +
            '<span class="koux-sc-tag" data-part="cintura">Cont. Cintura</span>' +
            '<span class="koux-sc-tag" data-part="cadera">Cont. Cadera</span>' +
            '<span class="koux-sc-tag" data-part="espalda">Espalda</span>' +
            '<span class="koux-sc-tag" data-part="mangas">Largo Manga</span>' +
            '<span class="koux-sc-tag" data-part="prenda">Largo Prenda</span>'
            :
            '<span class="koux-sc-tag" data-part="hombros">Hombros</span>' +
            '<span class="koux-sc-tag" data-part="espalda">Espalda</span>' +
            '<span class="koux-sc-tag" data-part="mangas">Largo Mangas</span>' +
            '<span class="koux-sc-tag" data-part="prenda">Largo Prenda</span>' +
            '<span class="koux-sc-tag" data-part="cadera">Cont. Cadera</span>';

        // Overlay highlights interpolados con coordenadas configurables
        var femBusto   = coordsFem.busto   || {cx: 92.5, cy: 66, rx: 28, ry: 10, text_y: 60, label: 'Contorno Busto'};
        var femCintura = coordsFem.cintura || {cx: 92.5, cy: 86, rx: 24, ry: 8,  text_y: 83, label: 'Cont. Cintura'};
        var femCadera  = coordsFem.cadera  || {cx: 92.5, cy: 118, rx: 31, ry: 8, text_y: 115, label: 'Cont. Cadera'};
        var femEspalda = coordsFem.espalda || {x1: 60, y1: 44, x2: 125, y2: 44, text_y: 41, label: 'Espalda'};
        var femMangas  = coordsFem.mangas  || {x1: 34, y1: 46, x2: 24, y2: 164, text_x: 16, text_y: 106, label: 'Largo Manga'};
        var femPrenda  = coordsFem.prenda  || {x1: 153, y1: 16, x2: 153, y2: 124, text_x: 160, text_y: 72, label: 'Largo Prenda'};

        var mascHombros = coordsMasc.hombros || {x1: 92, y1: 72, x2: 258, y2: 72, text_y: 66, label: 'Hombros / Espalda'};
        var mascEspalda = coordsMasc.espalda || {x1: 122, y1: 120, x2: 228, y2: 120, text_y: 116, label: 'Espalda'};
        var mascMangas  = coordsMasc.mangas  || {x1: 315, y1: 82, x2: 325, y2: 242, text_x: 332, text_y: 162, label: 'Largo Mangas'};
        var mascPrenda  = coordsMasc.prenda  || {x1: 175, y1: 36, x2: 175, y2: 255, text_x: 186, text_y: 150, label: 'Largo Prenda'};
        var mascCadera  = coordsMasc.cadera  || {x1: 120, y1: 266, x2: 230, y2: 266, text_y: 282, label: 'Contorno Cadera'};

        var femHighlights = '' +
            '<!-- 1. BUSTO -->' +
            '<g class="sc-part-group" data-part="busto">' +
                '<ellipse cx="' + femBusto.cx + '" cy="' + femBusto.cy + '" rx="' + femBusto.rx + '" ry="' + femBusto.ry + '" fill="none" stroke="#ef4444" stroke-width="1.4" stroke-dasharray="2.5,1.5" class="part-highlight-stroke" />' +
                '<line x1="' + (femBusto.cx - femBusto.rx) + '" y1="' + femBusto.cy + '" x2="' + (femBusto.cx + femBusto.rx) + '" y2="' + femBusto.cy + '" stroke="#ef4444" stroke-width="1.4" class="part-highlight-stroke" />' +
                '<text x="' + femBusto.cx + '" y="' + (femBusto.text_y || (femBusto.cy - 6)) + '" fill="#ef4444" font-size="5.5" font-weight="700" text-anchor="middle">' + (femBusto.label || 'Contorno Busto') + '</text>' +
            '</g>' +

            '<!-- 2. CINTURA -->' +
            '<g class="sc-part-group" data-part="cintura">' +
                '<ellipse cx="' + femCintura.cx + '" cy="' + femCintura.cy + '" rx="' + femCintura.rx + '" ry="' + femCintura.ry + '" fill="none" stroke="#ef4444" stroke-width="1.4" stroke-dasharray="2.5,1.5" class="part-highlight-stroke" />' +
                '<line x1="' + (femCintura.cx - femCintura.rx) + '" y1="' + femCintura.cy + '" x2="' + (femCintura.cx + femCintura.rx) + '" y2="' + femCintura.cy + '" stroke="#ef4444" stroke-width="1.4" class="part-highlight-stroke" />' +
                '<text x="' + femCintura.cx + '" y="' + (femCintura.text_y || (femCintura.cy - 3)) + '" fill="#ef4444" font-size="5.5" font-weight="700" text-anchor="middle">' + (femCintura.label || 'Cont. Cintura') + '</text>' +
            '</g>' +

            '<!-- 3. CADERA -->' +
            '<g class="sc-part-group" data-part="cadera">' +
                '<ellipse cx="' + femCadera.cx + '" cy="' + femCadera.cy + '" rx="' + femCadera.rx + '" ry="' + femCadera.ry + '" fill="none" stroke="#ef4444" stroke-width="1.4" stroke-dasharray="2.5,1.5" class="part-highlight-stroke" />' +
                '<line x1="' + (femCadera.cx - femCadera.rx) + '" y1="' + femCadera.cy + '" x2="' + (femCadera.cx + femCadera.rx) + '" y2="' + femCadera.cy + '" stroke="#ef4444" stroke-width="1.4" class="part-highlight-stroke" />' +
                '<text x="' + femCadera.cx + '" y="' + (femCadera.text_y || (femCadera.cy - 3)) + '" fill="#ef4444" font-size="5.5" font-weight="700" text-anchor="middle">' + (femCadera.label || 'Cont. Cadera') + '</text>' +
            '</g>' +

            '<!-- 4. ESPALDA -->' +
            '<g class="sc-part-group" data-part="espalda">' +
                '<line x1="' + femEspalda.x1 + '" y1="' + femEspalda.y1 + '" x2="' + femEspalda.x2 + '" y2="' + femEspalda.y2 + '" stroke="#ef4444" stroke-width="1.4" stroke-dasharray="2,1" class="part-highlight-stroke" />' +
                '<line x1="' + femEspalda.x1 + '" y1="' + (femEspalda.y1 - 4) + '" x2="' + femEspalda.x1 + '" y2="' + (femEspalda.y1 + 4) + '" stroke="#ef4444" stroke-width="1.2" class="part-indicator" />' +
                '<line x1="' + femEspalda.x2 + '" y1="' + (femEspalda.y2 - 4) + '" x2="' + femEspalda.x2 + '" y2="' + (femEspalda.y2 + 4) + '" stroke="#ef4444" stroke-width="1.2" class="part-indicator" />' +
                '<text x="' + ((femEspalda.x1 + femEspalda.x2) / 2) + '" y="' + (femEspalda.text_y || (femEspalda.y1 - 3)) + '" fill="#ef4444" font-size="5.5" font-weight="700" text-anchor="middle">' + (femEspalda.label || 'Espalda') + '</text>' +
            '</g>' +

            '<!-- 5. MANGAS -->' +
            '<g class="sc-part-group" data-part="mangas">' +
                '<line x1="' + femMangas.x1 + '" y1="' + femMangas.y1 + '" x2="' + femMangas.x2 + '" y2="' + femMangas.y2 + '" stroke="#ef4444" stroke-width="1.4" stroke-dasharray="2,1" class="part-highlight-stroke" />' +
                '<line x1="' + (femMangas.x1 - 5) + '" y1="' + femMangas.y1 + '" x2="' + (femMangas.x1 + 5) + '" y2="' + femMangas.y1 + '" stroke="#ef4444" stroke-width="1.2" class="part-indicator" />' +
                '<line x1="' + (femMangas.x2 - 5) + '" y1="' + femMangas.y2 + '" x2="' + (femMangas.x2 + 5) + '" y2="' + femMangas.y2 + '" stroke="#ef4444" stroke-width="1.2" class="part-indicator" />' +
                '<text x="' + (femMangas.text_x || (femMangas.x2 - 8)) + '" y="' + (femMangas.text_y || ((femMangas.y1 + femMangas.y2) / 2)) + '" fill="#ef4444" font-size="5" font-weight="700" text-anchor="end">' + (femMangas.label || 'Largo Manga') + '</text>' +
            '</g>' +

            '<!-- 6. LARGO PRENDA -->' +
            '<g class="sc-part-group" data-part="prenda">' +
                '<line x1="' + femPrenda.x1 + '" y1="' + femPrenda.y1 + '" x2="' + femPrenda.x2 + '" y2="' + femPrenda.y2 + '" stroke="#ef4444" stroke-width="1.4" stroke-dasharray="2,1" class="part-highlight-stroke" />' +
                '<line x1="' + (femPrenda.x1 - 5) + '" y1="' + femPrenda.y1 + '" x2="' + (femPrenda.x1 + 5) + '" y2="' + femPrenda.y1 + '" stroke="#ef4444" stroke-width="1.2" class="part-indicator" />' +
                '<line x1="' + (femPrenda.x2 - 5) + '" y1="' + femPrenda.y2 + '" x2="' + (femPrenda.x2 + 5) + '" y2="' + femPrenda.y2 + '" stroke="#ef4444" stroke-width="1.2" class="part-indicator" />' +
                '<text x="' + (femPrenda.text_x || (femPrenda.x1 + 7)) + '" y="' + (femPrenda.text_y || ((femPrenda.y1 + femPrenda.y2) / 2)) + '" fill="#ef4444" font-size="5" font-weight="700" text-anchor="start">' + (femPrenda.label || 'Largo Prenda') + '</text>' +
            '</g>';

        var mascHighlights = '' +
            '<!-- 1. HOMBROS / ESPALDA -->' +
            '<g class="sc-part-group" data-part="hombros">' +
                '<path class="part-highlight-fill" d="M148 54 C130 68, 108 76, 92 82 L122 120 L228 120 L258 82 C242 76, 220 68, 202 54 Z" />' +
                '<path class="part-highlight-stroke" d="M148 54 C130 68, 108 76, 92 82 M202 54 C220 68, 242 76, 258 82" fill="none" stroke="#ef4444" stroke-width="2.5" />' +
                '<line class="part-indicator" x1="' + mascHombros.x1 + '" y1="' + mascHombros.y1 + '" x2="' + mascHombros.x2 + '" y2="' + mascHombros.y2 + '" stroke="#ef4444" stroke-width="2" stroke-dasharray="4,3" />' +
                '<circle cx="' + mascHombros.x1 + '" cy="' + mascHombros.y1 + '" r="3" fill="#ef4444" />' +
                '<circle cx="' + mascHombros.x2 + '" cy="' + mascHombros.y2 + '" r="3" fill="#ef4444" />' +
                '<text x="' + ((mascHombros.x1 + mascHombros.x2) / 2) + '" y="' + (mascHombros.text_y || (mascHombros.y1 - 6)) + '" fill="#ef4444" font-size="10" font-weight="700" text-anchor="middle">' + (mascHombros.label || 'Hombros / Espalda') + '</text>' +
            '</g>' +

            '<!-- 2. ESPALDA ALTERNATIVA -->' +
            '<g class="sc-part-group" data-part="espalda">' +
                '<path class="part-highlight-fill" d="M122 120 L92 82 L258 82 L228 120 Z" />' +
                '<line class="part-highlight-stroke" x1="' + mascEspalda.x1 + '" y1="' + mascEspalda.y1 + '" x2="' + mascEspalda.x2 + '" y2="' + mascEspalda.y2 + '" stroke="#ef4444" stroke-width="2.5" />' +
                '<line class="part-indicator" x1="' + mascEspalda.x1 + '" y1="' + (mascEspalda.y1 - 6) + '" x2="' + mascEspalda.x1 + '" y2="' + (mascEspalda.y1 + 6) + '" stroke="#ef4444" stroke-width="2" />' +
                '<line class="part-indicator" x1="' + mascEspalda.x2 + '" y1="' + (mascEspalda.y2 - 6) + '" x2="' + mascEspalda.x2 + '" y2="' + (mascEspalda.y2 + 6) + '" stroke="#ef4444" stroke-width="2" />' +
                '<text x="' + ((mascEspalda.x1 + mascEspalda.x2) / 2) + '" y="' + (mascEspalda.text_y || (mascEspalda.y1 - 4)) + '" fill="#ef4444" font-size="10" font-weight="700" text-anchor="middle">' + (mascEspalda.label || 'Espalda') + '</text>' +
            '</g>' +

            '<!-- 3. MANGAS (Izquierda y Derecha) -->' +
            '<g class="sc-part-group" data-part="mangas">' +
                '<!-- Left Sleeve -->' +
                '<path class="part-highlight-fill part-highlight-stroke" d="M92 82 L42 242 L74 245 L122 120 Z" fill="rgba(239, 68, 68, 0.05)" stroke="#ef4444" stroke-width="2.5" />' +
                '<path class="part-highlight-stroke" d="M66 160 L58 243" fill="none" stroke="#ef4444" stroke-width="1.5" />' +
                '<line class="part-highlight-stroke" x1="44" y1="225" x2="72" y2="228" stroke="#ef4444" stroke-width="2" />' +
                '<!-- Right Sleeve -->' +
                '<path class="part-highlight-fill part-highlight-stroke" d="M258 82 L308 242 L276 245 L228 120 Z" fill="rgba(239, 68, 68, 0.05)" stroke="#ef4444" stroke-width="2.5" />' +
                '<path class="part-highlight-stroke" d="M284 160 L292 243" fill="none" stroke="#ef4444" stroke-width="1.5" />' +
                '<line class="part-highlight-stroke" x1="306" y1="225" x2="278" y2="228" stroke="#ef4444" stroke-width="2" />' +
                '<!-- Dimension Indicator -->' +
                '<path class="part-indicator" d="M' + mascMangas.x1 + ' ' + mascMangas.y1 + ' L' + mascMangas.x2 + ' ' + mascMangas.y2 + '" stroke="#ef4444" stroke-width="2" fill="none" />' +
                '<line class="part-indicator" x1="' + (mascMangas.x1 - 7) + '" y1="' + mascMangas.y1 + '" x2="' + (mascMangas.x1 + 5) + '" y2="' + mascMangas.y1 + '" stroke="#ef4444" stroke-width="2" />' +
                '<line class="part-indicator" x1="' + (mascMangas.x2 - 7) + '" y1="' + mascMangas.y2 + '" x2="' + (mascMangas.x2 + 5) + '" y2="' + mascMangas.y2 + '" stroke="#ef4444" stroke-width="2" />' +
                '<text x="' + (mascMangas.text_x || (mascMangas.x2 + 7)) + '" y="' + (mascMangas.text_y || ((mascMangas.y1 + mascMangas.y2) / 2)) + '" fill="#ef4444" font-size="10" font-weight="700">' + (mascMangas.label || 'Largo Mangas') + '</text>' +
            '</g>' +

            '<!-- 4. LARGO PRENDA -->' +
            '<g class="sc-part-group" data-part="prenda">' +
                '<line class="part-highlight-stroke part-indicator" x1="' + mascPrenda.x1 + '" y1="' + mascPrenda.y1 + '" x2="' + mascPrenda.x2 + '" y2="' + mascPrenda.y2 + '" stroke="#ef4444" stroke-width="3" />' +
                '<line class="part-indicator" x1="' + (mascPrenda.x1 - 10) + '" y1="' + mascPrenda.y1 + '" x2="' + (mascPrenda.x1 + 10) + '" y2="' + mascPrenda.y1 + '" stroke="#ef4444" stroke-width="2" />' +
                '<line class="part-indicator" x1="' + (mascPrenda.x2 - 10) + '" y1="' + mascPrenda.y2 + '" x2="' + (mascPrenda.x2 + 10) + '" y2="' + mascPrenda.y2 + '" stroke="#ef4444" stroke-width="2" />' +
                '<text x="' + (mascPrenda.text_x || (mascPrenda.x1 + 11)) + '" y="' + (mascPrenda.text_y || ((mascPrenda.y1 + mascPrenda.y2) / 2)) + '" fill="#ef4444" font-size="10" font-weight="700">' + (mascPrenda.label || 'Largo Prenda') + '</text>' +
            '</g>' +

            '<!-- 5. CONTORNO CADERA -->' +
            '<g class="sc-part-group" data-part="cadera">' +
                '<path class="part-highlight-fill part-highlight-stroke" d="M120 232 L120 255 L230 255 L230 232 Z" fill="rgba(239, 68, 68, 0.05)" stroke="#ef4444" stroke-width="2.5" />' +
                '<line class="part-indicator" x1="' + mascCadera.x1 + '" y1="' + mascCadera.y1 + '" x2="' + mascCadera.x2 + '" y2="' + mascCadera.y2 + '" stroke="#ef4444" stroke-width="2" />' +
                '<line class="part-indicator" x1="' + mascCadera.x1 + '" y1="' + (mascCadera.y1 - 6) + '" x2="' + mascCadera.x1 + '" y2="' + (mascCadera.y1 + 6) + '" stroke="#ef4444" stroke-width="2" />' +
                '<line class="part-indicator" x1="' + mascCadera.x2 + '" y1="' + (mascCadera.y2 - 6) + '" x2="' + mascCadera.x2 + '" y2="' + (mascCadera.y2 + 6) + '" stroke="#ef4444" stroke-width="2" />' +
                '<text x="' + ((mascCadera.x1 + mascCadera.x2) / 2) + '" y="' + (mascCadera.text_y || (mascCadera.y1 + 16)) + '" fill="#ef4444" font-size="10" font-weight="700" text-anchor="middle">' + (mascCadera.label || 'Contorno Cadera') + '</text>' +
            '</g>';

        var diagramHtml = isRamona ?
            '<div class="koux-sc-diagram-wrap">' +
                '<svg class="koux-sc-svg-diagram koux-sc-fem-svg" viewBox="0 0 185 185" xmlns="http://www.w3.org/2000/svg">' +
                    '<path class="cls-0" d="m79.9 16.8c-0.7 0.9-2.3 2.2-3.1 2.2-1-0.1-2.6 0.7-3.4 1.7-1.1-0.1-3.5 0.7-4.5 2-1.1-0.2-3.5 0.9-4.2 2v-0.1c-0.9 0-2.8 0.6-3.8 1.9-1.7-0.1-3.4 1-4.2 2.2-1.5 0.7-2.5 3.6-2.3 5-1 0.7-1.9 2.8-1.8 4.6-0.9 0.7-1.6 3.2-1.2 4.5-1 0.8-2.2 2.9-1.5 4.8-1.1 0.9-2.2 3.8-1.3 5.4-1.3 1.3-2.1 3.4-1.2 5-1 1.4-1.4 4.4-0.5 5.4 0 0-2.3 10.9-3.2 20.3-1.3 14.9-2.5 30.5-2.7 35.9-1.3 1.3-1.5 7.5-0.2 10.1-1.4 2.3-1.2 7.6 0.3 9.8-1 1.9-1.4 6.6 0.2 8.4-1.1 2.6-1.4 6.5-0.1 8.7-0.7 2-1.6 7.6-0.4 8.6 0 0 4.8 1.4 7.7 1.2l10.7-2.2 3-1.5c0.2-1.8 0.4-9.5 0.8-12.3-0.1-3.5-1-6.6-0.5-9.3s-0.4-2.1-0.1-9.7c0.4-4.4 0.4-12 0.4-12-0.3 3.5 1.8 4.9 11.4 6.5l5.7 0.9 17 0.4 4.2 0.3c13.6-0.2 29.3-1.9 29.1-9.8v-1.2"/>' +
                    '<path class="cls-0" d="m125.4 83c-0.4 2.9-1.4 10-0.9 12.6 2.4 8.5 2.7 11.6 4.5 17.5l1.5 4.6c0.2 2.5 0.7 1.8 0.5 1.5l0.1-0.7c0-1.6-0.3 1.7-0.1 0.1l0.1-0.9v2.6-3.8c0-1.6-0.1 1.3 0 0.5s0 0.5 0 0.5"/>' +
                    '<path class="cls-0" d="m63.3 119c-0.9-1.1-5.2-0.7-9.5 1-4.4 1.1-8.6 1.9-12.9-0.3"/>' +
                    '<path class="cls-0" d="m64.3 108.7-1 10.1c4.3 4 12.4 6.3 21.9 6.4l10.6 0.4h2.5c6.7 0.6 27.4 0.1 31.3-8l0.6-0.8"/>' +
                    '<path class="cls-0" d="m41.2 147.9c3.8 0.8 6.8 1.1 12.9-0.3"/>' +
                    '<path class="cls-0" d="m41.1 139.4c2.9 0.7 6.8 0.9 12.7 0"/>' +
                    '<path class="cls-0" d="m40.9 129.7c2.1 0.8 7.8 1 12.4 0"/>' +
                    '<path class="cls-0" d="m41.2 156.6c3.6 1.3 7.7 1.3 13.3-0.2"/>' +
                    '<path class="cls-0" d="m79.9 16.8c-0.3 3-9.5 16.1-10.2 20.3l1.8 3.2h3.9l8.7-16"/>' +
                    '<path class="cls-0" d="m81.1 12.7c0.7 5.9 2.1 11 5.3 15.9 2.4 4 5 9.5 10.3 17.9 1 1.4 7.5 14.6 9 21.5l24.1-18 3.1-3 1.9-5.8-0.4 1.4v-0.3-0.1-0.1-0.2-0.2l0.1-0.1 0.9-5.9c-2.5-3.8-8.7-6.4-14.3-9.2l-8.1-10.4-1.8-2.6c-3.3-3.6-6.2-3.6-14.3-3.7-6.9 0.3-13.7-0.7-15.9 3.4l-0.3 2.2"/>' +
                    '<path class="cls-0" d="m82.4 19c6.2-1.8 19.2-2.9 28.1 0.5"/>' +
                    '<path class="cls-0" d="m80.9 12.7c0.6-2.2 3.1-3 6.2-3h8.9c6-0.2 12.3-0.1 15.1 3.2l-0.6 9.5c-3 5.5-6.3 17.1-11.7 28.6"/>' +
                    '<path class="cls-0" d="m61.2 45.7c1.6 3.4 4.9 16 5.6 22.9l2.8 16.1 0.1 1.2-1.3 7.1c-0.6 2.3-3.5 7-3.7 9-0.1 2.1-0.2 9.1-0.7 9.5l0.1-6.3c-1.7-10.2 0-14.4 0-20.8 1.5-5.3 0.4-4.5 0.8-9.5 0.9-1.2 1.4-2.2 1.9-5.7"/>' +
                    '<path class="cls-0" d="m61.2 45.7c4.4 5.2 6.7 10.1 11.7 24.4 1.4 4.4 1.3 7.6 2.1 11.8"/>' +
                    '<path class="cls-0" d="m132.2 47.8c-6.3 8.3-10.7 15.1-13.8 31.1v0.6l-0.3 2.2"/>' +
                    '<path class="cls-0" d="m131.6 51.5c3.6 8.2 4.6 12.9 4.3 12.5 1.6 10.1 0 34.4-1.3 60-0.2 14.1-3.5 31.7-3.6 43h0.1c2 1 6.9 2.5 10.3 0.5 0.6-0.3 1.5-1.3 1.5-1.3 0.3-0.6 0.3-0.1-0.1 0.2 0.4-0.3 0.3-5.4-0.3-9.4 1.1-1.3 1.5-6.1 0.5-8.4 1.1-1.3 1.6-4.7 0.5-7.4 1.4-1.2 1.7-5.6 0.5-8.6 1-1 1.7-7 0.5-9.6 1.1-12.9 1-22.1-1.5-57.5 0.9-0.8 0.7-3.4-0.1-5.5 0.8-1.5 0.3-4.3-0.9-5.5 1.1-1.9 0.5-3.9-0.6-5.5 0.8-1.5 0.2-3.6-0.9-4.6 0.7-1.5 0.1-3.7-0.7-4.7 0.4-1.8-0.3-3.6-1.4-4.7 0.5-1.5-0.5-4.6-1.9-5-0.4-1.4-2.8-2.5-3.5-2.4-1-1.2-2.4-2.5-4.6-2.4-1-1.1-2.4-2.1-5-1.8-1.5-1.3-2.5-2.2-4.4-1.8-0.6-0.6-2.4-1.6-2.9-1.5"/>' +
                    '<path class="cls-0" d="m111.1 13.1c2.6 5.6 17.5 22.3 17.1 23.5l-4.4 2.9-13.7-16.9"/>' +
                    '<path class="cls-0" d="m126 38.1 8.6 5.3c0.6 0.5 0.6 0 0.2 0.7l-29.4 23.1"/>' +
                    '<path class="cls-0" d="m72.9 40.4-6.8 6.7v0.3c17.1 8.7 32.6 12.6 39.4 18.6v2.2l-0.8-0.8 0.8 0.3v-0.6l0.1 0.9 0.1 1 29-22-0.1-0.5v-0.1l0.2-0.2v-0.1c0.9-1 1.1-1.5-0.1-2.5l-4.5-2.7"/>' +
                    '<path class="cls-0" d="m58.8 34.4c0.9-1.5 4.8-3.8 19.1-12.3"/>' +
                    '<path class="cls-0" d="m134.4 46.9-2.8 10.1-5.2 18.9-0.2 3.2-0.5 2.9c0.1 3.1 1.2 14.7 1.2 15"/>' +
                    '<path class="cls-0" d="m54.8 165-1.4-35.7 2.1-42.9c0.6-8.8 3-15.5 3.6-21.8 0.8-5 4-12.7 4-12.9l-1.1-4.8"/>' +
                    '<path class="cls-0" d="m61.1 46-7 19.6c-0.3 0.4-0.5 0.9-1.1 0.8l-6.1-2.8"/>' +
                    '<path class="cls-0" d="m54.9 33.6 4.2 2.4 0.7 0.3"/>' +
                    '<polyline class="cls-0" points="52.6 38.4 60.1 41.9 60.2 41.9"/>' +
                    '<path class="cls-0" d="m51.4 42.7 9 4.5h0.2"/>' +
                    '<path class="cls-0" d="m49.7 47.5 9 4.1h0.1"/>' +
                    '<path class="cls-0" d="m48.5 52.9 8.3 3.2"/>' +
                    '<line class="cls-0" x1="47.2" x2="55.2" y1="57.9" y2="61.2"/>' +
                    '<path class="cls-0" d="m133.5 46.9 6.1 19.5c0.3 0.6 1 0.6 1.5 0.5l1.5-0.5h0.1l0.1-0.1h0.1 0.1l0.1-0.1 0.9-0.3"/>' +
                    '<path class="cls-0" d="m139.2 29.9"/>' +
                    '<path class="cls-0" d="m138.3 30-3.9 12.6s-0.6 2.1 0.4 4.4"/>' +
                    '<path class="cls-0" d="m138.4 35.1-4 1.9"/>' +
                    '<line class="cls-0" x1="139.8" x2="133.4" y1="38.6" y2="41.5"/>' +
                    '<path class="cls-0" d="m140.5 44.4-7.1 2.8"/>' +
                    '<path class="cls-0" d="m141.4 49-6.9 2.7"/>' +
                    '<path class="cls-0" d="m142 54.5-6.1 1.9"/>' +
                    '<path class="cls-0" d="m143.1 59.7-6.2 2.2"/>' +
                    '<path class="cls-0" d="m134.2 156.6"/>' +
                    '<path class="cls-1" d="m52.1 120.4c0.9-14.3 1.1-29.8 2-38.5 2.6-15.8 4.7-25 8-31.9l0.4-1"/>' +
                    '<path class="cls-1" d="m135.9 123.9c-0.5-20.3 3-34.9 1.8-54.9-0.7-7.3-3.3-14.3-6-21l0.4-1.1"/>' +
                    '<path class="cls-1" d="m73.6 83c-0.9-5-1-7.6-1.9-10.7-2.6-7.8-5.2-16.6-8.6-22.4"/>' +
                    '<path class="cls-1" d="m119 80c1.2-7.6 4.1-20.5 12.4-30"/>' +
                    '<path class="cls-1" d="m95.9 127.2c2.3-19.6 8.6-41.7 8.5-57.8"/>' +
                    '<path class="cls-1" d="m101.8 127.5 2.2-17.1 5.6-31.2c1.5-6.6 4.3-14.3 5.4-19.3"/>' +
                    '<path class="cls-0" d="m134.2 156.6"/>' +
                    '<path class="cls-0" d="m132.1 167.4c-2.1-0.8-4.7-2-5.2-3.2-0.5-2.2 0.3-1.8 0.8-11 0.7-6 1.9-9.3 2.3-12.3l0.9-2.8c0.8-2.2-0.4-7.4 0.2-10.5l0.3-1.9-0.3-9.3"/>' +
                    '<path class="cls-0" d="m134.2 156.6c2.7 0.9 6.3 1.3 8.4 0.4l0.3-0.1h0.1v-0.1h0.1"/>' +
                    '<path class="cls-0" d="m132.7 27.4-1.7 4.7h-0.1"/>' +
                    '<line class="cls-0" x1="127.9" x2="128" y1="29" y2="29"/>' +
                    '<path class="cls-0" d="m126.4 24-0.2-0.1"/>' +
                    '<path class="cls-0" d="m122.1 26.6 1.3-3.2"/>' +
                    '<path class="cls-0" d="m118.7 24c0.3-1.3 0.1-0.4 0.7-2.3v-0.1"/>' +
                    '<path class="cls-0" d="m60.6 26.7 2.1 4.4h0.2"/>' +
                    '<path class="cls-0" d="m56.9 28.7c0.8 1.4 1.7 4.9 2 6.7l0.2 2.1 2.1 8.2"/>' +
                    '<polyline class="cls-0" points="64.4 24.7 66.5 28.7 66.6 29"/>' +
                    '<path class="cls-0" d="m68.9 22.9 1.8 3.5v0.1"/>' +
                    '<path class="cls-0" d="m73.2 20.7 1.5 3.3h0.2"/>' +
                    '<polyline class="cls-0" points="76.9 19.1 77.9 22.1 78.1 22"/>' +
                    '<path class="cls-1" d="m41.4 118.7c4.5 1.8 7.7 1.5 12.6 0.3 3.1-0.6 5.4-2.1 9.1-1.1"/>' +
                    '<path class="cls-5" d="m64.4 109.1c2 3.4 8.1 6 17.1 6.8l14.6 0.6h6.9c7.4-0.1 20.9-1.4 24.1-6.9"/>' +
                    '<path class="cls-0" d="m64.4 108.4c2.6 3 8.2 4.7 13.7 5.6l19.4 1 4.6-0.3c7.6-0.3 22.1-2.3 24.9-7.7"/>' +
                    '<path class="cls-1" d="m63.1 119c3.8 4.1 14.3 6.4 21.4 6.2l11.4 0.4h6.3c6.5-0.1 23.7-0.6 27.2-7.7"/>' +
                    '<path class="cls-0" d="m134.2 124.1"/>' +
                    '<path class="cls-3" d="m134.2 124c2.8 1.6 6.3 1.2 10.3-0.6"/>' +
                    '<path class="cls-1" d="m135.1 123.6c2.9 0.8 6.4 0 9.5-1.2"/>' +
                    '<path class="cls-0" d="m133.9 148.4c3.2 0.8 6.2 1.1 9.3 0.3"/>' +
                    '<path class="cls-0" d="m133.4 141.1c3 0.5 7.1 1.4 10.1 0.4"/>' +
                    '<path class="cls-0" d="m133.6 132.7c3.9 0.7 7.5 1.2 10.5-0.1"/>' +
                    '<path class="cls-2" d="m81.3 13.6c0.4 4.5 0.2 5.3-1.1 8l-8.3 15.3v0.1m2.5 2.3 8.8-14.8 0.2-1.5"/>' +
                    '<path class="cls-2" d="m111.4 15.6c3.5 7.3 13.8 16.5 15.5 20.1h0.1v0.1"/>' +
                    '<path class="cls-2" d="m110.9 20.5 3.8 5.9 8.8 11.6h0.1"/>' +
                    '<path class="cls-5" d="m105.1 65.2c6.4-4.1 26.8-18.6 27.6-20.8l-7.3-5"/>' +
                    '<path class="cls-2" d="m74.4 40.6-5.4 6.3c7.5 4.1 14.2 6.7 24.5 10.8 4.6 1.7 8.6 4.4 10.9 6.3"/>' +
                    '<path class="cls-6" d="m74.1 40.3-5.1 6.6 23.9 10.8c4.7 1.7 9.5 4.2 12.1 7.3l-0.1 0.6"/>' +
                    '<circle class="cls-6" cx="72.9" cy="46.4" r="1.6"/>' +
                    '<circle class="cls-6" cx="73.4" cy="36.9" r="1.4"/>' +
                    '<ellipse class="cls-4" cx="79.7" cy="25.7" rx="1.1" ry="1.1"/>' +
                    '<circle class="cls-6" cx="116.4" cy="25.6" r="1.2"/>' +
                    '<circle class="cls-6" cx="124.5" cy="35.7" r="1.2"/>' +
                    '<circle class="cls-6" cx="128.4" cy="44.5" r="1.6"/>' +
                    '<path class="cls-6" d="m70.4 49.4"/>' +
                    '<path class="cls-7" d="m82.5 27.5c1.2-0.5 2.4 0 1.7 1.1-1.5 2.4-7.2 9.1-8.5 11.1"/>' +
                    '<path class="cls-6" d="m113.5 27.5c-0.4 0.1-1.4 0.6-1 1.2 1 1.7 5 5.4 7.7 7.4"/>' +
                    '<polygon class="cls-8" points="66.6 49.5 67 48.4 82.9 56 94.5 60.5 100.1 63.2 104.6 66.5 106.2 68.9 105.4 69.6 101.9 66.7 96.6 64 85.2 59.1 75.7 54"/>' +
                    '<polygon class="cls-4" points="79.5 110.9 76.1 111.2 73.6 82.9 76.1 82.4"/>' +
                    '<circle class="cls-6" cx="74.4" cy="87.7" r=".6"/>' +
                    '<path class="cls-4" d="m74 86.9-0.6-4 2.2-0.3s0.5 2.5-0.1 2.8c-0.8 0-0.6-0.3-0.6-0.3l-0.2-1.4-0.5 0.2 0.3 1.8 0.7 0.4v0.7h-1l-0.2 0.1z"/>' +
                    '<polygon class="cls-4" points="73.2 94.2 74.5 94.4 74.1 88.9 74.7 88.5 73.5 82.9 72.4 82.9"/>' +
                    '<polygon class="cls-6" points="76.7 110.4 82.4 109.9 74.6 111.1"/>' +
                    '<line class="cls-6" x1="74.2" x2="76.2" y1="89.4" y2="110.6"/>' +
                    '<polygon class="cls-6" points="75.9 86.1 77.9 110.1 77.4 110.2 77.2 109.9 76.4 110 74.4 86.2"/>' +
                    '<path class="cls-6" d="m75 88.1-0.4 2 0.3 0.1-0.2 0.7h0.3v0.6l0.1 0.2-0.1 0.2 0.1 0.2-0.1 0.3 0.2 0.1-0.1 0.5h0.1v0.5h0.3l-0.4 0.4 0.4 0.5-0.3 0.1 0.3 0.1-0.1 0.3 0.1 0.3-0.3 0.3 0.4 0.2-0.2 0.2 0.2 0.1v0.5h0.3l-0.3 0.4h0.3l-0.2 0.2 0.4 0.1-0.4 0.4 0.4 0.1-0.2 0.3 0.3 0.2-0.3 0.4 0.3 0.4v0.1l-0.2 0.1 0.1 0.5h0.3l-0.3 0.3 0.3 0.1-0.3 0.4 0.4 0.2-0.4 0.2 0.5 0.3-0.2 0.3 0.2 0.1-0.2 0.4 0.2 0.2-0.2 0.2 0.3 0.2-0.1 0.4h0.1v0.4l0.3 0.1-0.3 0.1 0.3 0.3-0.1 0.3h0.1l-0.3 0.4 0.4 0.1-0.2 0.4 0.2 0.4-0.1 0.1h0.2l-0.2 0.4 0.4 0.2-0.3 0.2 0.4 0.2-0.3 0.3 0.3 0.2-0.1 0.4h0.2l-0.2 0.2 0.2 0.3-0.1 0.4 0.4 0.1-0.3 0.4h0.5"/>' +
                    '<polygon class="cls-4" points="113.6 109.9 117 110.4 119.9 81.5 117.1 81.1"/>' +
                    '<circle class="cls-6" cx="118.7" cy="87.4" r=".5"/>' +
                    '<path class="cls-4" d="m119 86.4 0.9-3.8-2-0.6s-0.7 2.6 0 2.9l0.6-0.2 0.2-1.3h0.5l-0.2 1.7-0.6 0.6 0.1 0.7h0.9z"/>' +
                    '<polygon class="cls-4" points="119.2 93.5 117.9 93.6 118.4 87.7 118 87.5 118.4 81.5 120.5 81.7"/>' +
                    '<polygon class="cls-6" points="115.6 109.6 110.2 109.6 117.1 109.9"/>' +
                    '<line class="cls-6" x1="118.1" x2="116.4" y1="89.4" y2="110.9"/>' +
                    '<polygon class="cls-6" points="117.1 85.7 115 109 116 109.1 116.2 108.9 116.6 108.9 118.6 85.9"/>' +
                    '<path class="cls-6" d="m117.6 87.6 0.4 2.3-0.3 0.1 0.3 0.7h-0.3v0.7 0.2l0.2 0.1-0.2 0.3 0.2 0.2-0.3 0.2v0.5h-0.1v0.3l-0.1 0.2 0.2 0.2-0.2 0.5 0.1 0.1-0.1 0.4-0.3 0.1 0.3 0.3-0.3 0.2 0.3 0.3-0.3 0.2v0.4h-0.2l0.2 0.4-0.2 0.2 0.2 0.2-0.2 0.1v0.5h-0.3l0.4 0.4h-0.4l0.3 0.5-0.3 0.1 0.1 0.1-0.1 0.4-0.2 0.1 0.2 0.3-0.2 0.2 0.2 0.3-0.2 0.2v0.5l-0.2 0.1 0.2 0.4-0.3 0.3 0.5 0.1-0.5 0.2 0.1 0.3-0.1 0.4 0.3 0.2-0.4 0.1v0.4h-0.1l0.3 0.4-0.3 0.1 0.2 0.5-0.2 0.3 0.2 0.2-0.4 0.1 0.2 0.4-0.2 0.4 0.2 0.1-0.3 0.4 0.4 0.1-0.5 0.3 0.2 0.2v0.4l-0.1 0.1v0.5"/>' +
                    '<path class="cls-4" d="m97.2 127.5 3.3-24.9 6-31.6-0.4 0.1 3.1 1.9-4.5 24-4.5 30.6"/>' +
                    '<path class="cls-6" d="m101 112.2-0.4 4.8-0.7 7.5-1.9-0.3 0.6-6.6 1.9-14.2 4-22.7 2.2-9.3"/>' +
                    '<polygon class="cls-6" points="107.9 75.9 106.9 77.5 107 84.5 108.5 84.5 108.6 77.9"/>' +
                    '<path class="cls-4" d="m106.5 75.4 0.4-2.2c0-0.2 2-0.2 2-0.1s0.1 2.5-0.7 2.6h-0.3l-0.2-1.7h-0.3l-0.2 1.5-0.5 0.1v0.9h1.3l-0.1 0.5s0 0.5-0.5 0.6c-0.8 0-1-1.2-1-1.2"/>' +
                    '<ellipse class="cls-6" cx="107.6" cy="78.5" rx=".5" ry=".5"/>' +
                    '<polygon class="cls-6" points="98 124.2 98.1 122.6 100 122.6 99.7 124.4"/>' +
                    '<path class="cls-6" d="m98.6 122.6 0.8-7.2 3.2-19.8 4-18 0.5-0.1-3.6 18.5-3.5 26.6"/>' +
                    '<path class="cls-7" d="m44.4 166.1 0.1 1 0.5 0.5s1.2-0.5 1.2-0.7"/>' +
                    '<polygon class="cls-6" points="44.1 167.7 46 167.7 45.7 173.9 43.7 173.7"/>' +
                    '<circle class="cls-6" cx="45.1" cy="168.4" r=".5"/>' +
                    '<circle class="cls-6" cx="45.2" cy="167" r=".6"/>' +
                    '<path class="cls-7" d="m139.1 167.6 0.9 0.8c0.1 0.1 1.1-0.9 1.2-1.2 0.2-0.2 0-0.5 0-0.5"/>' +
                    '<polygon class="cls-6" points="141.5 169 139.2 169 139.6 175.1 141.4 175"/>' +
                    '<circle class="cls-6" cx="140.1" cy="169.6" r=".6"/>' +
                    '<circle class="cls-6" cx="140.2" cy="168.1" r=".5"/>' +
                    '<path class="cls-5" d="m108.2 73 4.8-11.3"/>' +
                    '<polygon class="cls-6" points="106.9 72.4 106.6 72.4 111.4 63 111.9 62.5"/>' +
                    femHighlights +
                '</svg>' +
            '</div>'
            :
            '<div class="koux-sc-diagram-wrap">' +
                '<svg class="koux-sc-svg-diagram" viewBox="0 0 360 300" xmlns="http://www.w3.org/2000/svg">' +
                    '<g transform="translate(10, 0)">' +
                        '<!-- Non-interactive Base Garment Outline & Details (Jacket from uploaded PNG) -->' +
                        '<!-- Stand-up Collar -->' +
                        '<path class="sc-jacket-base" d="M145 36 C157 24, 193 24, 205 36 L202 54 C185 47, 165 47, 148 54 Z" />' +
                        '<circle cx="184" cy="42" r="3" fill="#ffffff" stroke="none" />' +
                        '<!-- Center Zipper -->' +
                        '<line class="sc-jacket-detail" x1="175" y1="54" x2="175" y2="255" stroke-width="2" />' +
                        '<!-- Chest Pockets -->' +
                        '<line class="sc-jacket-detail" x1="126" y1="110" x2="158" y2="110" stroke-width="2.5" />' +
                        '<line class="sc-jacket-detail" x1="192" y1="110" x2="224" y2="110" stroke-width="2.5" />' +
                        '<!-- Hand Pockets -->' +
                        '<line class="sc-jacket-detail" x1="134" y1="180" x2="134" y2="235" stroke-width="2.5" />' +
                        '<line class="sc-jacket-detail" x1="216" y1="180" x2="216" y2="235" stroke-width="2.5" />' +
                        '<!-- Body Silhouette -->' +
                        '<path class="sc-jacket-base" d="M122 120 L120 255 L230 255 L228 120 Z" />' +
                        mascHighlights +
                    '</g>' +
                '</svg>' +
            '</div>';
        return '' +
            '<div class="koux-sc-wrapper">' +
                '<div class="koux-sc-top-bar">' +
                    '<div>' +
                        '<div class="koux-sc-badge">GUÍA DE TALLES</div>' +
                        '<h3 class="koux-sc-title">' + title + '</h3>' +
                        '<div class="koux-sc-brand">' + brand + '</div>' +
                    '</div>' +
                    '<div class="koux-sc-unit-switch">' +
                        '<button type="button" class="koux-sg-unit-btn active" data-unit="cm">CM</button>' +
                        '<button type="button" class="koux-sg-unit-btn" data-unit="in">IN</button>' +
                    '</div>' +
                '</div>' +
                
                '<div class="koux-sc-info-note">' +
                    '<span class="koux-sc-icon">📏</span> Todos los valores se encuentran expresados en <strong class="koux-sc-unit-label">centímetros (cm)</strong>' +
                '</div>' +

                diagramHtml +

                '<div class="koux-sc-tags-bar">' + tagsHtml + '</div>' +

                '<div class="koux-sc-table-container">' +
                    '<table class="koux-size-table" data-current-unit="cm">' +
                        '<thead>' +
                            '<tr>' +
                                '<th class="sticky-col">MEDIDA</th>' +
                                '<th><span class="sc-size-pill">S</span></th>' +
                                '<th><span class="sc-size-pill">M</span></th>' +
                                '<th><span class="sc-size-pill">L</span></th>' +
                                '<th><span class="sc-size-pill">XL</span></th>' +
                                '<th><span class="sc-size-pill">XXL</span></th>' +
                            '</tr>' +
                        '</thead>' +
                        '<tbody>' +
                            rowsHtml +
                        '</tbody>' +
                    '</table>' +
                '</div>' +

                '<div class="koux-sc-footnote">' +
                    '💡 Compare estos valores con una prenda, no con su cuerpo' +
                '</div>' +
            '</div>';
    };

    window.openSizeChartModal = function(urlOrHtml) {
        var overlay = document.getElementById('koux-size-chart-overlay');
        if (!overlay) {
            overlay = document.createElement('div');
            overlay.id = 'koux-size-chart-overlay';
            overlay.className = 'koux-sc-overlay';
            overlay.setAttribute('role', 'dialog');
            overlay.innerHTML = '<div class="koux-sc-modal">' +
                '<button type="button" class="koux-sc-close" aria-label="Cerrar">&times;</button>' +
                '<div id="koux-sc-body"></div>' +
                '</div>';
            document.body.appendChild(overlay);

            overlay.querySelector('.koux-sc-close').addEventListener('click', function() {
                overlay.classList.remove('koux-sc-visible');
            });
            overlay.addEventListener('click', function(e) {
                if (e.target === overlay) overlay.classList.remove('koux-sc-visible');
            });

            // Evitar que el desplazamiento horizontal de tablas dentro del modal active el swipe de categorías
            ['touchstart', 'touchmove', 'touchend'].forEach(function(evt) {
                overlay.addEventListener(evt, function(e) {
                    e.stopPropagation();
                }, { passive: true });
            });
        }

        var body = overlay.querySelector('#koux-sc-body');
        if (body) {
            var inputStr = String(urlOrHtml || '').trim();
            var lowerStr = inputStr.toLowerCase();

            if (lowerStr === 'html_masculino' || lowerStr === 'masculino' || lowerStr === 'hombre' || lowerStr.indexOf('tabladetallesmasculina') !== -1 || lowerStr === 'remeras' || lowerStr === 'pantalones' || lowerStr === 'buzos' || lowerStr === 'camperas' || lowerStr === 'hoodie' || lowerStr === 'chomba') {
                body.innerHTML = window.getSizeChartPresetHTML('html_masculino');
            } else if (lowerStr === 'html_ramona' || lowerStr === 'ramona' || lowerStr === 'femenino' || lowerStr === 'femenina' || lowerStr === 'mujer' || lowerStr.indexOf('tabladetallesramona') !== -1) {
                body.innerHTML = window.getSizeChartPresetHTML('html_ramona');
            } else if (inputStr.startsWith('http://') || inputStr.startsWith('https://') || inputStr.startsWith('/')) {
                body.innerHTML = '<img src="' + inputStr + '" alt="Tabla de Talles" style="max-width:100%; border-radius:12px; display:block; margin:0 auto; box-shadow:0 10px 30px rgba(0,0,0,0.5);">';
            } else if (inputStr && inputStr.indexOf('<') !== -1 && inputStr.indexOf('>') !== -1) {
                body.innerHTML = inputStr;
            } else {
                body.innerHTML = window.getSizeChartPresetHTML('html_masculino');
            }
        }

        overlay.classList.add('koux-sc-visible');

        safePushState({ cbModal: 'size_chart' }, '', window.location.href);

        // Unit toggles inside size guide modal
        overlay.querySelectorAll('.koux-sg-unit-btn').forEach(function(btn) {
            btn.addEventListener('click', function() {
                var unit = this.dataset.unit;
                overlay.querySelectorAll('.koux-sg-unit-btn').forEach(function(b) {
                    b.classList.remove('active');
                });
                this.classList.add('active');

                var label = overlay.querySelector('.koux-sc-unit-label');
                if (label) {
                    label.textContent = (unit === 'in') ? 'pulgadas (in)' : 'centímetros (cm)';
                }

                var table = overlay.querySelector('.koux-size-table');
                if (table) {
                    table.dataset.currentUnit = unit;
                    table.querySelectorAll('td[data-cm]').forEach(function(td) {
                        td.textContent = (unit === 'in') ? td.dataset.in : td.dataset.cm;
                    });
                }
            });
        });

        // Bidirectional Measurement Part Highlighting (SVG Diagram <-> Table <-> Tags)
        (function bindPartEvents() {
            var partGroups = overlay.querySelectorAll('.sc-part-group');
            var tags = overlay.querySelectorAll('.koux-sc-tag[data-part]');
            var rows = overlay.querySelectorAll('.koux-size-table tr[data-part]');

            function setHighlight(part) {
                if (!part) return;
                partGroups.forEach(function(el) { el.classList.toggle('active', el.dataset.part === part); });
                tags.forEach(function(el) { el.classList.toggle('active', el.dataset.part === part); });
                rows.forEach(function(el) { el.classList.toggle('active', el.dataset.part === part); });
            }

            function clearHighlight() {
                partGroups.forEach(function(el) { el.classList.remove('active'); });
                tags.forEach(function(el) { el.classList.remove('active'); });
                rows.forEach(function(el) { el.classList.remove('active'); });
            }

            [partGroups, tags, rows].forEach(function(list) {
                list.forEach(function(item) {
                    var p = item.dataset.part;
                    item.addEventListener('mouseenter', function() { setHighlight(p); });
                    item.addEventListener('mouseleave', clearHighlight);
                    item.addEventListener('click', function() { setHighlight(p); });
                    item.addEventListener('touchstart', function() { setHighlight(p); }, {passive: true});
                });
            });
        })();
    };

    window.openImageZoom = function(src, srcset) {
        var overlay = document.getElementById('cb-img-zoom-overlay');
        if (!overlay) {
            overlay = document.createElement('div');
            overlay.id = 'cb-img-zoom-overlay';
            overlay.innerHTML = '<img>';
            document.body.appendChild(overlay);
            
            var closeZoom = function() {
                if (overlay.classList.contains('active')) {
                    overlay.classList.remove('active');
                }
            };
            overlay.addEventListener('click', closeZoom);
            window.addEventListener('wheel', closeZoom, {passive: true});
            window.addEventListener('touchmove', closeZoom, {passive: true});
        }
        var img = overlay.querySelector('img');
        img.src = src;
        if (srcset) img.srcset = srcset;
        
        // Trigger reflow
        void overlay.offsetWidth;
        overlay.classList.add('active');

        safePushState({ cbModal: 'image_zoom' }, '', window.location.href);
    };

    function bindProductViewEvents(data) {
        var content = document.getElementById('cb-pv-content');
        if (!content) return;

        content.querySelectorAll('.cb-pv-thumb-item').forEach(function(thumb) {
            thumb.addEventListener('click', function() {
                if (this.dataset.video) {
                    content.querySelectorAll('.cb-pv-thumb-item').forEach(function(t) { t.classList.toggle('active', !!t.dataset.video); });
                    if (window.CBVideo) window.CBVideo.pvShow(content, true);
                    return;
                }
                if (window.CBVideo) window.CBVideo.pvShow(content, false);
                var url = this.dataset.imgUrl;
                var srcset = this.dataset.imgSrcset;
                content.querySelectorAll('.cb-pv-thumb-item').forEach(function(t) {
                    t.classList.toggle('active', t.dataset.imgUrl === url);
                });
                content.querySelectorAll('.cb-pv-main-img-el').forEach(function(img) {
                    if (img.src !== url) {
                        img.classList.remove('is-loaded');
                    }
                    img.src = url;
                    if (srcset) img.srcset = srcset;
                    if (img.complete && img.naturalWidth > 0) {
                        img.classList.add('is-loaded');
                    }
                });
            });
        });

        var contactBtn = content.querySelector('#cb-pv-m-contact-btn');
        if (contactBtn) {
            contactBtn.addEventListener('click', function(e) {
                e.preventDefault();
                e.stopPropagation();
                if (typeof window.openContactDrawer === 'function') {
                    window.openContactDrawer(contactBtn);
                }
            });
        }

        content.querySelectorAll('.cb-pv-main-img-el').forEach(function(mainImg) {
            if (mainImg.complete && mainImg.naturalWidth > 0) {
                mainImg.classList.add('is-loaded');
            }
            // Fallback para WebViews (Instagram/Facebook): si 'load' nunca dispara, mostrar igual
            mainImg.addEventListener('load', function() { mainImg.classList.add('is-loaded'); });
            mainImg.addEventListener('error', function() { mainImg.classList.add('is-loaded'); });
            setTimeout(function() { mainImg.classList.add('is-loaded'); }, 2500);
            mainImg.style.cursor = 'zoom-in';
            mainImg.addEventListener('click', function() {
                if (typeof window.openImageZoom === 'function') {
                    window.openImageZoom(this.src, this.srcset);
                }
            });
        });

        // Mobile Sticky Morphing Observer
        var viewDrawer = document.getElementById('cb-product-view');
        var stickyUi   = content.querySelector('.cb-pv-m-sticky-ui');
        var snapAnchors = content.querySelectorAll('.cb-pv-snap-anchor');

        if (stickyUi && snapAnchors.length > 0 && window.IntersectionObserver) {
            var mObserver = new IntersectionObserver(function(entries) {
                entries.forEach(function(entry) {
                    if (entry.isIntersecting) {
                        var stage = entry.target.dataset.mStage;
                        stickyUi.classList.remove('is-stage-1', 'is-stage-2', 'is-stage-3');
                        stickyUi.classList.add('is-stage-' + stage);
                    }
                });
            }, {
                root: viewDrawer,
                threshold: 0.4
            });

            snapAnchors.forEach(function(anchor) {
                mObserver.observe(anchor);
            });
        }

        content.querySelectorAll('.cb-pv-size-pill').forEach(function(pill) {
            pill.addEventListener('click', function() {
                if (this.classList.contains('out-of-stock') || this.classList.contains('disabled')) return;
                var slug = this.dataset.slug;
                
                var parentGroup = this.closest('.cb-pv-size-pills');
                var clickedSlug = this.dataset.slug.toLowerCase();
                
                var allGroups = Array.from(content.querySelectorAll('.cb-pv-size-pills'));
                var clickedGroupIdx = allGroups.indexOf(parentGroup);
                var numAttributes = (data.attributes && data.attributes.length) ? data.attributes.length : 1;
                var attrIdx = clickedGroupIdx >= 0 ? (clickedGroupIdx % numAttributes) : 0;

                // Sync active state across duplicate groups (Mobile & Desktop)
                allGroups.forEach(function(group, gIdx) {
                    if ((gIdx % numAttributes) === attrIdx) {
                        group.querySelectorAll('.cb-pv-size-pill').forEach(function(p) {
                            p.classList.remove('active');
                            if (p.dataset.slug.toLowerCase() === clickedSlug) {
                                p.classList.add('active');
                            }
                        });
                    }
                });
                
                // Now gather selected attributes accurately per attribute index
                var selectedAttrs = {};
                if (data.attributes && data.attributes.length) {
                    data.attributes.forEach(function(attr, aIdx) {
                        allGroups.forEach(function(group, gIdx) {
                            if ((gIdx % numAttributes) === aIdx) {
                                var activePill = group.querySelector('.cb-pv-size-pill.active');
                                if (activePill) {
                                    selectedAttrs[attr.taxonomy] = activePill.dataset.slug.toLowerCase();
                                }
                            }
                        });
                    });
                }

                function getVarAttrVal(v, taxonomy) {
                    if (!v || !v.attributes) return '';
                    var tax = String(taxonomy || '').toLowerCase().replace(/^attribute_/, '');
                    for (var k in v.attributes) {
                        var cleanK = String(k || '').toLowerCase().replace(/^attribute_/, '');
                        if (cleanK === tax) {
                            return String(v.attributes[k] || '').toLowerCase();
                        }
                    }
                    return '';
                }

                if (data.variations) {
                    var bestVar = null;
                    var bestScore = -1;

                    data.variations.forEach(function(v) {
                        if (!v.attributes) return;
                        var score = 0;
                        var valid = true;

                        Object.keys(selectedAttrs).forEach(function(attrKey) {
                            if (!valid) return;
                            var targetVal = selectedAttrs[attrKey];
                            var varVal = getVarAttrVal(v, attrKey);

                            if (varVal === targetVal) {
                                score += 2; // Exact match
                            } else if (varVal === '') {
                                score += 1; // Wildcard match
                            } else {
                                valid = false; // Mismatched attribute value
                            }
                        });

                        if (valid && score > bestScore) {
                            bestScore = score;
                            bestVar = v;
                        }
                    });

                    if (bestVar) {
                        currentActiveVariationId = bestVar.variation_id;
                        var addBtns = content.querySelectorAll('.cb-pv-add-cart-btn');
                        if (bestVar.is_in_stock === false) {
                            addBtns.forEach(function(b) { b.disabled = true; b.textContent = 'SIN STOCK'; });
                        } else {
                            addBtns.forEach(function(b) { b.disabled = false; b.textContent = 'AÑADIR AL CARRITO'; });
                        }
                        if (bestVar.image && bestVar.image.url) {
                            content.querySelectorAll('.cb-pv-main-img-el').forEach(function(img) {
                                if (img.src !== bestVar.image.url) {
                                    img.src = bestVar.image.url;
                                    if (bestVar.image.srcset) img.srcset = bestVar.image.srcset;
                                }
                            });
                        }
                        if (bestVar.pricing && bestVar.pricing.cash_price) {
                            content.querySelectorAll('.cb-pv-price-cash').forEach(function(el) {
                                el.textContent = '$' + bestVar.pricing.cash_price;
                            });
                            if (bestVar.pricing.installment_amount) {
                                content.querySelectorAll('.cb-pv-inst-amount').forEach(function(el) {
                                    el.textContent = '$' + bestVar.pricing.installment_amount;
                                });
                            }
                        }
                    } else {
                        currentActiveVariationId = null;
                    }
                }
            });
        });

        content.querySelectorAll('.cb-pv-size-guide-btn').forEach(function(btn) {
            btn.addEventListener('click', function() {
                var url = this.dataset.scUrl;
                if (url && typeof window.openSizeChartModal === 'function') {
                    window.openSizeChartModal(url);
                } else if (url) {
                    window.open(url, '_blank');
                }
            });
        });

        content.querySelectorAll('.cb-pv-add-cart-btn').forEach(function(addBtn) {
            addBtn.addEventListener('click', function() {
                var allAddBtns = content.querySelectorAll('.cb-pv-add-cart-btn');

                var formData = new FormData();
                formData.append('action', 'koux_catalogo_add_to_cart');
                formData.append('nonce', NONCE);
                
                if (data.is_variable) {
                    if (!currentActiveVariationId) {
                        alert('Por favor selecciona una opción antes de añadir al carrito.');
                        return;
                    }
                    formData.append('product_id', data.id);
                    formData.append('variation_id', currentActiveVariationId);
                    
                    var selectedAttrs = {};
                    if (data.attributes && data.attributes.length) {
                        var allGroups = Array.from(content.querySelectorAll('.cb-pv-size-pills'));
                        var numAttributes = data.attributes.length;
                        data.attributes.forEach(function(attr, aIdx) {
                            allGroups.forEach(function(group, gIdx) {
                                if ((gIdx % numAttributes) === aIdx) {
                                    var activePill = group.querySelector('.cb-pv-size-pill.active');
                                    if (activePill) {
                                        selectedAttrs[attr.taxonomy] = activePill.dataset.slug.toLowerCase();
                                    }
                                }
                            });
                        });
                    }

                    if (data.variations) {
                        var foundVar = data.variations.find(function(v) { return v.variation_id === currentActiveVariationId; });
                        if (foundVar && foundVar.attributes) {
                            for (var key in foundVar.attributes) {
                                var val = foundVar.attributes[key];
                                if (!val) {
                                    var cleanKey = key.replace(/^attribute_/, '');
                                    if (selectedAttrs[cleanKey]) {
                                        val = selectedAttrs[cleanKey];
                                    }
                                }
                                formData.append(key, val);
                            }
                        }
                    }
                } else {
                    formData.append('product_id', data.id);
                }
                
                formData.append('quantity', 1);
                
                allAddBtns.forEach(function(b) { b.disabled = true; b.textContent = 'AÑADIENDO...'; });

                fetchWithRetry(AJAX_URL, { method: 'POST', body: formData })
                    .then(function(r) {
                        return r.text().then(function(text) {
                            try {
                                return JSON.parse(text);
                            } catch(e) {
                                var jsonStart = text.indexOf('{');
                                var jsonEnd = text.lastIndexOf('}');
                                if (jsonStart !== -1 && jsonEnd > jsonStart) {
                                    return JSON.parse(text.substring(jsonStart, jsonEnd + 1));
                                }
                                throw e;
                            }
                        });
                    })
                    .then(function(res) {
                        if (res.success && res.data) {
                            if (typeof window.KouxAnalytics === 'object' && typeof window.KouxAnalytics.track === 'function') {
                                window.KouxAnalytics.track('add_to_cart', {
                                    product_id: data.id,
                                    product_name: data.name,
                                    category: state.currentCategory || '',
                                    value_ars: parseFloat(data.raw_price || 0)
                                });
                            }
                            var inner = document.getElementById('cb-side-cart-inner');
                            if (inner && res.data.html) {
                                inner.innerHTML = res.data.html;
                            }
                            // Update badge
                            var count = res.data.cart_count || 0;
                            
                            // Let's rely on initSideCartEvents's updateCartBadge or a global one
                            if (typeof window.updateCartBadgeGlobal === 'function') {
                                window.updateCartBadgeGlobal(count);
                            } else {
                                var cartBtn = document.getElementById('cb-cart');
                                if (cartBtn) {
                                    var badge = cartBtn.querySelector('.cb-cart-badge');
                                    if (count > 0) {
                                        if (!badge) { badge = document.createElement('span'); badge.className = 'cb-cart-badge'; cartBtn.appendChild(badge); }
                                        badge.textContent = count;
                                    } else if (badge) { badge.remove(); }
                                }
                            }
                        } else if (res.success === false) {
                            alert(res.data ? res.data.message : 'No se pudo añadir al carrito. Revise el stock y las opciones.');
                            allAddBtns.forEach(function(b) {
                                b.disabled = false;
                                b.textContent = 'AÑADIR AL CARRITO';
                            });
                            return;
                        }

                        allAddBtns.forEach(function(b) {
                            b.disabled = false;
                            b.textContent = '¡AÑADIDO!';
                            setTimeout(function() { b.textContent = 'AÑADIR AL CARRITO'; }, 2000);
                        });

                        if (typeof window.openSideCart === 'function') window.openSideCart();
                        if (window.jQuery && jQuery(document.body)) {
                            jQuery(document.body).trigger('wc_fragment_refresh');
                        }
                    })
                    .catch(function(err) {
                        console.error('Add to cart error:', err);
                        showToast('Error de red. Por favor, reintente en unos segundos.');
                        allAddBtns.forEach(function(b) {
                            b.disabled = false;
                            b.textContent = 'AÑADIR AL CARRITO';
                        });
                        if (typeof window.openSideCart === 'function') window.openSideCart();
                    });
            });
        });

        // Deferred initialization for RevSlider 7 (SR7) in second scroll
        var secondScroll = content.querySelector('.cb-pv-second-scroll');
        if (secondScroll && window.IntersectionObserver) {
            var sr7Observer = new IntersectionObserver(function(entries, observer) {
                entries.forEach(function(entry) {
                    if (entry.isIntersecting) {
                        if (window.SR7 && typeof window.SR7.init === 'function') {
                            try { window.SR7.init(); } catch(e){}
                        }
                        if (window.jQuery) {
                            try { jQuery(window).trigger('resize'); } catch(e){}
                        }
                        observer.unobserve(entry.target);
                    }
                });
            }, { rootMargin: '100px 0px' });
            sr7Observer.observe(secondScroll);
        }
    }

    function initProductViewEvents() {
        var overlay = document.getElementById('cb-product-overlay');
        var closeBtn= document.getElementById('cb-product-view-close');
        var viewDrawer = document.getElementById('cb-product-view');
        var logoLink = document.getElementById('cb-logo-link') || document.querySelector('#cb-logo a');

        if (overlay) overlay.addEventListener('click', function() { closeProductView(); });
        if (closeBtn) closeBtn.addEventListener('click', function() { closeProductView(); });

        if (logoLink) {
            logoLink.addEventListener('click', function(e) {
                if (viewDrawer && viewDrawer.classList.contains('open')) {
                    e.preventDefault();
                    e.stopPropagation();
                    closeProductView();
                }
            }, true);
        }

        // Gesture Touch: Swipe horizontal a la derecha con arrastre fluido para cerrar la vista del producto
        if (viewDrawer) {
            var pvTouchStartX = 0;
            var pvTouchStartY = 0;
            var pvIsHorizontal = false;
            var pvIsLocked = false;

            viewDrawer.addEventListener('touchstart', function(e) {
                if (e.touches.length === 1) {
                    if (e.target.closest('.cb-pv-size-pills, .cb-pv-thumbs, .cb-pv-desc-text, .koux-sc-table-container, #koux-size-chart-overlay, #cb-img-zoom-overlay')) {
                        return;
                    }
                    pvTouchStartX = e.touches[0].clientX;
                    pvTouchStartY = e.touches[0].clientY;
                    pvIsHorizontal = false;
                    pvIsLocked = false;
                }
            }, { passive: true });

            viewDrawer.addEventListener('touchmove', function(e) {
                if (e.touches.length !== 1 || pvIsLocked) return;
                var currentX = e.touches[0].clientX;
                var currentY = e.touches[0].clientY;
                var diffX = currentX - pvTouchStartX;
                var diffY = currentY - pvTouchStartY;

                if (!pvIsHorizontal && !pvIsLocked) {
                    if (Math.abs(diffY) > 12 && Math.abs(diffY) > Math.abs(diffX)) {
                        pvIsLocked = true;
                        return;
                    }
                    if (Math.abs(diffX) > 15 && Math.abs(diffX) > Math.abs(diffY) * 1.2) {
                        pvIsHorizontal = true;
                    }
                }

                if (pvIsHorizontal) {
                    viewDrawer.style.transition = 'none';
                    viewDrawer.style.transform = 'translateX(' + diffX + 'px)';
                }
            }, { passive: true });

            viewDrawer.addEventListener('touchend', function(e) {
                if (pvIsHorizontal) {
                    var diffX = 0;
                    if (e.changedTouches.length === 1) {
                        diffX = e.changedTouches[0].clientX - pvTouchStartX;
                    }
                    if (Math.abs(diffX) > 55) {
                        closeProductView();
                    } else {
                        viewDrawer.style.transition = 'transform 0.35s cubic-bezier(0.16, 1, 0.3, 1)';
                        viewDrawer.style.transform = 'translateX(0)';
                    }
                }
                pvIsHorizontal = false;
                pvIsLocked = false;
            }, { passive: true });

            viewDrawer.addEventListener('scroll', function() {
                var isScrolled = viewDrawer.scrollTop > 35;
                viewDrawer.classList.toggle('is-scrolled', isScrolled);
                if (isScrolled) {
                    foldHeaderBreadcrumbPill();
                }

                var scrollArrow = document.getElementById('cb-scroll-indicator');
                if (scrollArrow) {
                    var isAtEnd = (viewDrawer.scrollTop + viewDrawer.clientHeight) >= (viewDrawer.scrollHeight - 50);
                    scrollArrow.classList.toggle('hidden', isAtEnd);
                }
            }, { passive: true });
        }

        document.addEventListener('click', function(e) {
            var cardLink = e.target.closest('.cb-card__link, .cb-card');
            if (cardLink) {
                var pId = cardLink.dataset.productId || cardLink.getAttribute('data-product-id');
                if (pId) {
                    e.preventDefault();
                    var pUrl = cardLink.getAttribute('href') || '';
                    var titleEl = cardLink.querySelector('.cb-card__name') || cardLink.querySelector('.cb-card__title') || cardLink.querySelector('h2');
                    var pName = titleEl ? titleEl.textContent.trim() : '';
                    openProductView(pId, pUrl, pName);
                }
            }
        });

        var isPopstateHandling = false;
        window.addEventListener('popstate', function(e) {
            if (isPopstateHandling) return;
            isPopstateHandling = true;
            setTimeout(function() { isPopstateHandling = false; }, 80);

            var imgZoom = document.getElementById('cb-img-zoom-overlay');
            if (imgZoom && imgZoom.classList.contains('active')) {
                imgZoom.classList.remove('active');
                return;
            }
            var scOverlay = document.getElementById('koux-size-chart-overlay');
            if (scOverlay && scOverlay.classList.contains('koux-sc-visible')) {
                scOverlay.classList.remove('koux-sc-visible');
                return;
            }
            var contactDrawer = document.getElementById('cb-contact-drawer');
            if (contactDrawer && contactDrawer.classList.contains('open')) {
                if (typeof closeContactDrawer === 'function') closeContactDrawer();
                return;
            }
            var sideCart = document.getElementById('cb-side-cart');
            if (sideCart && sideCart.classList.contains('open')) {
                if (typeof closeSideCart === 'function') closeSideCart();
                return;
            }
            var checkoutView = document.getElementById('cb-checkout-view');
            if (checkoutView && checkoutView.classList.contains('open')) {
                if (typeof closeCheckoutView === 'function') closeCheckoutView(true);
                return;
            }
            var sidePage = document.getElementById('cb-side-page');
            if (sidePage && sidePage.classList.contains('open')) {
                if (typeof closeSidePage === 'function') closeSidePage();
                return;
            }
            var view = document.getElementById('cb-product-view');
            if (view && view.classList.contains('open')) {
                closeProductView(true);
                return;
            }
            if (e.state && e.state.cbProductView && e.state.productId) {
                if (!view || !view.classList.contains('open')) {
                    openProductView(e.state.productId, window.location.href, 'Producto', true);
                }
                return;
            }
            var targetCat = null;
            if (e.state && typeof e.state.cbCategory !== 'undefined') {
                targetCat = e.state.cbCategory || 'all';
            } else {
                var pm = (window.location.pathname || '').match(/\/(?:categoria-producto|categoria|category)\/([^\/]+)\/?/);
                targetCat = pm ? pm[1] : 'all';
            }
            if (targetCat && targetCat !== state.currentCategory) {
                var targetPill = document.querySelector('.cb-cat-pill[data-slug="' + targetCat + '"]') ||
                                 document.querySelector('.cb-cat-pill[data-category="' + targetCat + '"]');
                if (targetPill) {
                    switchCategory(targetPill, undefined, true);
                } else {
                    switchCategory(targetCat, undefined, true);
                }
            }
        });
    }

    // ─── Side Page Drawer (Páginas Estáticas de WP & Índice) ──────────────────
    window.openSidePage = function(pageUrl) {
        var sidePage    = document.getElementById('cb-side-page');
        var pageOverlay = document.getElementById('cb-page-overlay');
        var pageIframe  = document.getElementById('cb-page-iframe');

        var targetUrl = pageUrl || HOME_URL;
        var isHome = false;
        try {
            var cleanTarget = targetUrl.split('?')[0].replace(/\/+$/, '');
            var cleanHome   = HOME_URL.split('?')[0].replace(/\/+$/, '');
            if (!cleanTarget || cleanTarget === cleanHome || cleanTarget === window.location.origin) {
                isHome = true;
            }
        } catch(e) {}

        if (sidePage) {
            sidePage.setAttribute('data-is-home', isHome ? '1' : '0');
        }

        if (targetUrl) {
            var normTarget = (function(u) {
                try {
                    var parsed = new URL(u, window.location.origin);
                    return (parsed.pathname.replace(/\/+$/, '') + (parsed.search || '')).toLowerCase();
                } catch(e) {
                    return (u || '').replace(/\/+$/, '').toLowerCase();
                }
            })(targetUrl);

            var pills = Array.from(document.querySelectorAll('.cb-cat-pill'));
            var prevActiveIdx = pills.findIndex(function(p) { return p.classList.contains('active'); });
            var targetPill = pills.find(function(p) {
                var pUrl = p.dataset.pageUrl || '';
                if (!pUrl) return false;
                try {
                    var parsed = new URL(pUrl, window.location.origin);
                    var normP = (parsed.pathname.replace(/\/+$/, '') + (parsed.search || '')).toLowerCase();
                    return normP === normTarget;
                } catch(e) {
                    return pUrl.replace(/\/+$/, '').toLowerCase() === normTarget;
                }
            });
            var nextActiveIdx = targetPill ? pills.indexOf(targetPill) : -1;
            var navDir = (prevActiveIdx !== -1 && nextActiveIdx !== -1 && nextActiveIdx < prevActiveIdx) ? -1 : 1;

            if (targetPill) {
                pills.forEach(function(p) { p.classList.remove('active'); });
                targetPill.classList.add('active');
                targetPill.scrollIntoView({ behavior: 'smooth', inline: 'center', block: 'nearest' });
            }

            if (!isHome) {
                var logoEl = document.getElementById('cb-logo');
                if (logoEl) logoEl.classList.remove('active');
                if (typeof closeNativeHome === 'function') closeNativeHome();
            }

            var sep = targetUrl.indexOf('?') !== -1 ? '&' : '?';
            var urlToLoad = targetUrl + (targetUrl.indexOf('cb_raw_home') === -1 ? (sep + 'cb_raw_home=1') : '');
            if (pageIframe && pageIframe.src !== urlToLoad) {
                pageIframe.dataset.navDir = String(navDir);
                pageIframe.classList.add('cb-animating');
                pageIframe.classList.remove('cb-slide-in-from-right', 'cb-slide-in-from-left', 'cb-slide-out-left', 'cb-slide-out-right');
                pageIframe.classList.add(navDir >= 0 ? 'cb-slide-out-left' : 'cb-slide-out-right');
                setTimeout(function() {
                    pageIframe.src = urlToLoad;
                }, 90);
            }

            if (typeof window.KouxAnalytics === 'object' && typeof window.KouxAnalytics.track === 'function') {
                window.KouxAnalytics.track('page_view', {
                    page_url: targetUrl,
                    category: targetPill ? targetPill.textContent.trim() : (isHome ? 'Inicio' : 'Página')
                });
            }
        }

        if (sidePage) sidePage.classList.add('open');
        if (pageOverlay) pageOverlay.classList.add('open');
        if (typeof updateEdgeArrows === 'function') updateEdgeArrows();
        safePushState({ cbModal: 'side_page' }, '', window.location.href);
    };

    window.closeSidePage = function() {
        var sidePage    = document.getElementById('cb-side-page');
        var pageOverlay = document.getElementById('cb-page-overlay');
        if (sidePage) sidePage.classList.remove('open');
        if (pageOverlay) pageOverlay.classList.remove('open');
        var logoEl = document.getElementById('cb-logo');
        if (logoEl) logoEl.classList.remove('active');
        if (typeof updateEdgeArrows === 'function') updateEdgeArrows();
    };

    var HOME_MODE = <?php echo json_encode($home_mode ?? 'native'); ?>;

    window.openNativeHome = function() {
        var homeCanvas  = document.getElementById('cb-home-canvas');
        var mainCatalog = document.getElementById('cb-catalog');

        if (homeCanvas) {
            homeCanvas.classList.remove('hidden');
            homeCanvas.querySelectorAll('.cb-home-slide').forEach(function(s) {
                s.style.transform = 'translateX(0)';
            });
        }
        if (mainCatalog) {
            mainCatalog.style.display = 'none';
            mainCatalog.querySelectorAll('.cb-row').forEach(function(r) {
                r.style.transform = 'translateX(0)';
            });
        }

        document.querySelectorAll('.cb-cat-pill').forEach(function(p) { p.classList.remove('active'); });
        var logoEl = document.getElementById('cb-logo');
        if (logoEl) logoEl.classList.add('active');

        if (HOME_URL) {
            safePushState(null, '', HOME_URL);
        }
        if (typeof updateEdgeArrows === 'function') updateEdgeArrows();
    };

    window.closeNativeHome = function() {
        var homeCanvas  = document.getElementById('cb-home-canvas');
        var mainCatalog = document.getElementById('cb-catalog');

        if (homeCanvas) homeCanvas.classList.add('hidden');
        if (mainCatalog) {
            mainCatalog.style.display = 'block';
            mainCatalog.querySelectorAll('.cb-row').forEach(function(r) {
                r.style.transform = 'translateX(0)';
            });
        }

        var logoEl = document.getElementById('cb-logo');
        if (logoEl) logoEl.classList.remove('active');
    };

    window.openSideIndex = function() {
        if (typeof window.openConfiguredInitialTab === 'function' && window.openConfiguredInitialTab()) {
            return;
        }
        if (typeof closeSidePage === 'function') closeSidePage();
        if (typeof closeSideCart === 'function') closeSideCart();
        if (typeof closeProductView === 'function') closeProductView(true);
        if (typeof closeCheckoutView === 'function') closeCheckoutView(true);

        if (HOME_MODE === 'native') {
            openNativeHome();
        } else {
            document.querySelectorAll('.cb-cat-pill').forEach(function(p) { p.classList.remove('active'); });
            var logoEl = document.getElementById('cb-logo');
            if (logoEl) logoEl.classList.add('active');
            openSidePage(HOME_URL);
            if (typeof updateEdgeArrows === 'function') updateEdgeArrows();
        }
    };

    window.closeSideIndex = function() {
        if (HOME_MODE === 'native') {
            closeNativeHome();
        } else {
            closeSidePage();
        }
    };

    function initHomeDotsObserver() {
        var canvas = document.getElementById('cb-home-canvas');
        if (!canvas) return;
        var slides = canvas.querySelectorAll('.cb-home-slide');
        var dots = canvas.querySelectorAll('.cb-home-dot');
        if (!slides.length || !dots.length) return;

        dots.forEach(function(dot) {
            dot.addEventListener('click', function() {
                var idx = parseInt(this.getAttribute('data-slide-index') || '0', 10);
                if (slides[idx]) {
                    slides[idx].scrollIntoView({ behavior: 'smooth' });
                }
            });
        });

        if ('IntersectionObserver' in window) {
            function runCBTypewriter(slideEl) {
                if (!slideEl) return;
                var titleEl = slideEl.querySelector('.cb-slide-title');
                var badgeEl = slideEl.querySelector('.cb-slide-badge');
                var descEl  = slideEl.querySelector('.cb-slide-desc');
                var btnEl   = slideEl.querySelector('.cb-slide-btn');

                if (btnEl) {
                    btnEl.style.opacity = '0';
                    btnEl.style.transform = 'translateY(12px)';
                }

                function type(el, text, speed, cb) {
                    if (!el) { if (cb) cb(); return; }
                    el.style.opacity = '1';
                    el.style.transform = 'none';
                    el.innerHTML = '<span class="cb-tw-t"></span><span class="cb-tw-cursor">|</span>';
                    var tSpan = el.querySelector('.cb-tw-t');
                    var k = 0;
                    var it = setInterval(function() {
                        if (k < text.length) {
                            tSpan.textContent += text.charAt(k);
                            k++;
                        } else {
                            clearInterval(it);
                            setTimeout(function() {
                                var cur = el.querySelector('.cb-tw-cursor');
                                if (cur) cur.remove();
                                if (cb) cb();
                            }, 100);
                        }
                    }, speed);
                }

                var badgeT = badgeEl ? (badgeEl.getAttribute('data-orig') || badgeEl.textContent.trim()) : '';
                if (badgeEl && !badgeEl.getAttribute('data-orig')) badgeEl.setAttribute('data-orig', badgeT);

                var titleT = titleEl ? (titleEl.getAttribute('data-orig') || titleEl.textContent.trim()) : '';
                if (titleEl && !titleEl.getAttribute('data-orig')) titleEl.setAttribute('data-orig', titleT);

                var descT = descEl ? (descEl.getAttribute('data-orig') || descEl.textContent.trim()) : '';
                if (descEl && !descEl.getAttribute('data-orig')) descEl.setAttribute('data-orig', descT);

                if (badgeEl) badgeEl.textContent = '';
                if (titleEl) titleEl.textContent = '';
                if (descEl) descEl.textContent = '';

                type(badgeEl, badgeT, 25, function() {
                    type(titleEl, titleT, 30, function() {
                        type(descEl, descT, 20, function() {
                            if (btnEl) {
                                btnEl.style.transition = 'opacity 0.4s ease, transform 0.4s ease';
                                btnEl.style.opacity = '1';
                                btnEl.style.transform = 'none';
                            }
                        });
                    });
                });
            }

            var observer = new IntersectionObserver(function(entries) {
                entries.forEach(function(entry) {
                    if (entry.isIntersecting) {
                        var idx = parseInt(entry.target.getAttribute('data-slide-index') || '0', 10);
                        dots.forEach(function(d, dIdx) {
                            d.classList.toggle('active', dIdx === idx);
                        });
                        entry.target.classList.add('cb-slide-active');
                        var animMode = canvas.getAttribute('data-text-anim') || 'typewriter';
                        if (animMode === 'typewriter') {
                            runCBTypewriter(entry.target);
                        }
                    }
                });
            }, { root: canvas, threshold: 0.5 });

            slides.forEach(function(s) { observer.observe(s); });
        }
    }

    // ─── Motor de Fondos Animados de Software (Glows, Cyber Mesh, Tron 3D & AI) ──
    var PronteraAnimatedBackgrounds = (function() {
        'use strict';

        function hexToRgba(hex, alpha) {
            if (!hex || typeof hex !== 'string') hex = '#00d4aa';
            hex = hex.replace('#', '').trim();
            if (hex.length === 3) {
                hex = hex[0] + hex[0] + hex[1] + hex[1] + hex[2] + hex[2];
            }
            var num = parseInt(hex, 16);
            if (isNaN(num)) return 'rgba(0, 212, 170, ' + alpha + ')';
            var r = (num >> 16) & 255;
            var g = (num >> 8) & 255;
            var b = num & 255;
            return 'rgba(' + r + ', ' + g + ', ' + b + ', ' + alpha + ')';
        }

        function hexToRgb(hex) {
            if (!hex || typeof hex !== 'string') hex = '#00d4aa';
            hex = hex.replace('#', '').trim();
            if (hex.length === 3) {
                hex = hex[0] + hex[0] + hex[1] + hex[1] + hex[2] + hex[2];
            }
            var num = parseInt(hex, 16);
            if (isNaN(num)) return { r: 0, g: 212, b: 170 };
            return {
                r: (num >> 16) & 255,
                g: (num >> 8) & 255,
                b: num & 255
            };
        }

        function getSpeedMultiplier(speedStr) {
            if (speedStr === 'slow') return 0.5;
            if (speedStr === 'fast') return 1.8;
            return 1.0;
        }

        var engines = {
            // 1. Vercel & Linear Mesh Glow: Soft flowing radial gradient orbs with glowing chromatic diffusion
            saas_mesh_glow: {
                init: function(ctx, w, h, c1, c2) {
                    var rgb1 = hexToRgb(c1);
                    var rgb2 = hexToRgb(c2);
                    var orbs = [
                        { x: w * 0.25, y: h * 0.35, vx: 0.6, vy: 0.4, r: Math.max(w, h) * 0.38, rgb: rgb1, phase: 0 },
                        { x: w * 0.75, y: h * 0.65, vx: -0.5, vy: -0.6, r: Math.max(w, h) * 0.42, rgb: rgb2, phase: Math.PI },
                        { x: w * 0.5, y: h * 0.2, vx: 0.4, vy: -0.3, r: Math.max(w, h) * 0.32, rgb: rgb1, phase: Math.PI / 2 },
                        { x: w * 0.8, y: h * 0.25, vx: -0.3, vy: 0.5, r: Math.max(w, h) * 0.35, rgb: rgb2, phase: Math.PI * 1.5 },
                        { x: w * 0.3, y: h * 0.8, vx: 0.5, vy: -0.4, r: Math.max(w, h) * 0.3, rgb: rgb1, phase: 2 }
                    ];
                    return { orbs: orbs, t: 0 };
                },
                render: function(ctx, w, h, state, c1, c2, spd, mouse) {
                    state.t += 0.012 * spd;
                    ctx.fillStyle = '#060710';
                    ctx.fillRect(0, 0, w, h);

                    // Mesh grid
                    ctx.strokeStyle = 'rgba(255, 255, 255, 0.025)';
                    ctx.lineWidth = 1;
                    var gridSize = 40;
                    for (var gx = 0; gx < w; gx += gridSize) {
                        ctx.beginPath();
                        ctx.moveTo(gx, 0);
                        ctx.lineTo(gx, h);
                        ctx.stroke();
                    }
                    for (var gy = 0; gy < h; gy += gridSize) {
                        ctx.beginPath();
                        ctx.moveTo(0, gy);
                        ctx.lineTo(w, gy);
                        ctx.stroke();
                    }

                    ctx.globalCompositeOperation = 'screen';
                    state.orbs.forEach(function(orb, idx) {
                        orb.x += Math.sin(state.t + orb.phase) * orb.vx * 1.5 * spd;
                        orb.y += Math.cos(state.t * 0.8 + orb.phase) * orb.vy * 1.5 * spd;

                        var pulseR = orb.r * (1 + Math.sin(state.t * 1.2 + idx) * 0.15);
                        var grad = ctx.createRadialGradient(orb.x, orb.y, 0, orb.x, orb.y, pulseR);
                        grad.addColorStop(0, 'rgba(' + orb.rgb.r + ',' + orb.rgb.g + ',' + orb.rgb.b + ', 0.45)');
                        grad.addColorStop(0.5, 'rgba(' + orb.rgb.r + ',' + orb.rgb.g + ',' + orb.rgb.b + ', 0.18)');
                        grad.addColorStop(1, 'rgba(' + orb.rgb.r + ',' + orb.rgb.g + ',' + orb.rgb.b + ', 0)');
                        ctx.fillStyle = grad;
                        ctx.beginPath();
                        ctx.arc(orb.x, orb.y, pulseR, 0, Math.PI * 2);
                        ctx.fill();
                    });

                    // Interactive Cursor Aura
                    if (mouse && mouse.active) {
                        var mGrad = ctx.createRadialGradient(mouse.x, mouse.y, 0, mouse.x, mouse.y, Math.max(w, h) * 0.28);
                        mGrad.addColorStop(0, hexToRgba(c1, 0.5));
                        mGrad.addColorStop(0.4, hexToRgba(c2, 0.2));
                        mGrad.addColorStop(1, 'rgba(0,0,0,0)');
                        ctx.fillStyle = mGrad;
                        ctx.beginPath();
                        ctx.arc(mouse.x, mouse.y, Math.max(w, h) * 0.28, 0, Math.PI * 2);
                        ctx.fill();
                    }
                    ctx.globalCompositeOperation = 'source-over';
                }
            },

            // 2. Tron 3D Cyber Matrix & Dual Horizon Grid: Immersive 3D perspective grid with dual floor/ceiling, glowing cyber sun, horizon laser and rising cyber particles
            cyber_grid_horizon: {
                init: function(ctx, w, h, c1, c2) {
                    var particles = [];
                    var numP = Math.min(50, Math.floor((w * h) / 12000) + 20);
                    for (var i = 0; i < numP; i++) {
                        particles.push({
                            x: Math.random() * w,
                            y: Math.random() * h,
                            vy: -0.3 - Math.random() * 0.7,
                            vx: (Math.random() - 0.5) * 0.3,
                            size: 1 + Math.random() * 2.5,
                            alpha: 0.15 + Math.random() * 0.65,
                            color: (i % 3 === 0) ? c2 : c1
                        });
                    }

                    var stars = [];
                    var numStars = Math.min(70, Math.floor(w / 12) + 25);
                    for (var s = 0; s < numStars; s++) {
                        stars.push({
                            x: Math.random() * w,
                            y: Math.random() * h * 0.52,
                            size: 0.8 + Math.random() * 1.6,
                            alpha: 0.2 + Math.random() * 0.7,
                            twinkle: Math.random() * Math.PI * 2
                        });
                    }

                    return { offset: 0, particles: particles, stars: stars, t: 0 };
                },
                render: function(ctx, w, h, state, c1, c2, spd, mouse) {
                    state.t += 0.015 * spd;
                    state.offset = (state.offset + 1.4 * spd) % 50;

                    // Deep synthwave cyber gradient filling 100% of the canvas
                    var bgGrad = ctx.createLinearGradient(0, 0, 0, h);
                    bgGrad.addColorStop(0, '#030308');
                    bgGrad.addColorStop(0.35, '#070618');
                    bgGrad.addColorStop(0.5, '#0d0b24');
                    bgGrad.addColorStop(0.65, '#070618');
                    bgGrad.addColorStop(1, '#02030a');
                    ctx.fillStyle = bgGrad;
                    ctx.fillRect(0, 0, w, h);

                    var isMobile = w < 768;
                    var horizonY = h * (isMobile ? 0.45 : 0.5);
                    var vanishingX = w * 0.5;

                    if (mouse && mouse.active) {
                        vanishingX += (mouse.x - w * 0.5) * 0.18;
                    }

                    // 1. Stars in the upper half
                    state.stars.forEach(function(st) {
                        st.twinkle += 0.03 * spd;
                        var a = st.alpha * (0.6 + 0.4 * Math.sin(st.twinkle));
                        ctx.fillStyle = hexToRgba('#ffffff', a);
                        ctx.beginPath();
                        ctx.arc(st.x, st.y, st.size, 0, Math.PI * 2);
                        ctx.fill();
                    });

                    // 2. Glowing Neon Cyber Sun at Horizon
                    var sunR = Math.min(w, h) * (isMobile ? 0.22 : 0.16);
                    var sunGrad = ctx.createLinearGradient(vanishingX, horizonY - sunR * 1.2, vanishingX, horizonY);
                    sunGrad.addColorStop(0, hexToRgba(c1, 0.95));
                    sunGrad.addColorStop(0.6, hexToRgba(c2, 0.8));
                    sunGrad.addColorStop(1, hexToRgba(c2, 0.05));

                    ctx.save();
                    ctx.beginPath();
                    ctx.arc(vanishingX, horizonY, sunR, Math.PI, 0, false);
                    ctx.fillStyle = sunGrad;
                    ctx.shadowColor = c1;
                    ctx.shadowBlur = 30;
                    ctx.fill();
                    ctx.restore();

                    // Sun horizontal scanline cuts
                    var sunCuts = 6;
                    for (var sc = 1; sc <= sunCuts; sc++) {
                        var cutY = horizonY - (sc / (sunCuts + 1)) * sunR;
                        var cutH = 1 + sc * 0.8;
                        ctx.fillStyle = '#070618';
                        ctx.fillRect(vanishingX - sunR * 1.1, cutY, sunR * 2.2, cutH);
                    }

                    // 3. Glowing Horizon Atmospheric Glow
                    var hGrad = ctx.createRadialGradient(vanishingX, horizonY, 5, vanishingX, horizonY, Math.max(w, h) * 0.55);
                    hGrad.addColorStop(0, hexToRgba(c1, 0.5));
                    hGrad.addColorStop(0.25, hexToRgba(c2, 0.25));
                    hGrad.addColorStop(0.6, hexToRgba(c1, 0.08));
                    hGrad.addColorStop(1, 'rgba(0,0,0,0)');
                    ctx.fillStyle = hGrad;
                    ctx.fillRect(0, 0, w, h);

                    // 4. CEILING 3D GRID (Upper Screen)
                    var ceilingLines = isMobile ? 18 : 28;
                    var cSpread = w / (isMobile ? 7 : 12);
                    ctx.strokeStyle = hexToRgba(c1, 0.18);
                    ctx.lineWidth = 1;
                    for (var ci = -ceilingLines; ci <= ceilingLines; ci++) {
                        var cxTop = vanishingX + ci * cSpread;
                        ctx.beginPath();
                        ctx.moveTo(vanishingX, horizonY);
                        ctx.lineTo(cxTop, 0);
                        ctx.stroke();
                    }
                    var numCeilHoriz = 8;
                    for (var cj = 1; cj <= numCeilHoriz; cj++) {
                        var cNorm = (cj * 40 - state.offset) / (numCeilHoriz * 40);
                        if (cNorm < 0) cNorm += 1;
                        var cy = horizonY - Math.pow(cNorm, 2) * horizonY;
                        var cAlpha = cNorm * 0.22;
                        ctx.strokeStyle = hexToRgba(c1, cAlpha);
                        ctx.beginPath();
                        ctx.moveTo(0, cy);
                        ctx.lineTo(w, cy);
                        ctx.stroke();
                    }

                    // 5. Horizon Laser Line
                    ctx.strokeStyle = hexToRgba(c1, 0.95);
                    ctx.lineWidth = 2.5;
                    ctx.shadowColor = c1;
                    ctx.shadowBlur = 18;
                    ctx.beginPath();
                    ctx.moveTo(0, horizonY);
                    ctx.lineTo(w, horizonY);
                    ctx.stroke();
                    ctx.shadowBlur = 0;

                    // 6. FLOOR 3D PERSPECTIVE GRID (Lower Screen)
                    var floorLines = isMobile ? 22 : 36;
                    var fSpread = w / (isMobile ? 6 : 11);
                    ctx.strokeStyle = hexToRgba(c2, 0.4);
                    ctx.lineWidth = 1.2;
                    for (var fi = -floorLines; fi <= floorLines; fi++) {
                        var fxBottom = vanishingX + fi * fSpread;
                        ctx.beginPath();
                        ctx.moveTo(vanishingX, horizonY);
                        ctx.lineTo(fxBottom, h);
                        ctx.stroke();
                    }

                    // Moving horizontal scanlines (Floor)
                    var numFloorHoriz = 16;
                    for (var fj = 0; fj < numFloorHoriz; fj++) {
                        var fNorm = (fj * 50 + state.offset) / (numFloorHoriz * 50);
                        var fy = horizonY + Math.pow(fNorm, 2.2) * (h - horizonY);
                        var fAlpha = 0.15 + fNorm * 0.7;
                        ctx.strokeStyle = hexToRgba(c1, fAlpha);
                        ctx.lineWidth = 1 + fNorm * 2;
                        ctx.beginPath();
                        ctx.moveTo(0, fy);
                        ctx.lineTo(w, fy);
                        ctx.stroke();
                    }

                    // 7. Rising Cyber Dust / Luminous Sparks
                    state.particles.forEach(function(p) {
                        p.y += p.vy * spd;
                        p.x += p.vx * spd;
                        if (p.y < 0) {
                            p.y = h;
                            p.x = Math.random() * w;
                        }
                        if (p.x < 0) p.x = w;
                        if (p.x > w) p.x = 0;

                        ctx.fillStyle = hexToRgba(p.color, p.alpha);
                        ctx.shadowColor = p.color;
                        ctx.shadowBlur = 6;
                        ctx.beginPath();
                        ctx.arc(p.x, p.y, p.size, 0, Math.PI * 2);
                        ctx.fill();
                    });
                    ctx.shadowBlur = 0;
                }
            },

            // 3. AI Neural Nodes & Data Stream: Interconnected nodes with data packets and reactive proximity
            neural_constellation: {
                init: function(ctx, w, h, c1, c2) {
                    var count = Math.min(65, Math.floor((w * h) / 18000) + 25);
                    var nodes = [];
                    for (var i = 0; i < count; i++) {
                        nodes.push({
                            x: Math.random() * w,
                            y: Math.random() * h,
                            vx: (Math.random() - 0.5) * 0.8,
                            vy: (Math.random() - 0.5) * 0.8,
                            radius: 1.8 + Math.random() * 2.5,
                            color: (i % 2 === 0) ? c1 : c2
                        });
                    }
                    var packets = [];
                    for (var k = 0; k < 12; k++) {
                        packets.push({ from: 0, to: 1, prog: Math.random(), speed: 0.008 + Math.random() * 0.015 });
                    }
                    return { nodes: nodes, packets: packets, t: 0 };
                },
                render: function(ctx, w, h, state, c1, c2, spd, mouse) {
                    state.t += 0.01 * spd;
                    ctx.fillStyle = '#05060d';
                    ctx.fillRect(0, 0, w, h);

                    var maxDist = 130;
                    var nodes = state.nodes;

                    nodes.forEach(function(n) {
                        n.x += n.vx * spd;
                        n.y += n.vy * spd;

                        if (n.x < 0 || n.x > w) n.vx *= -1;
                        if (n.y < 0 || n.y > h) n.vy *= -1;

                        if (mouse && mouse.active) {
                            var dxm = mouse.x - n.x;
                            var dym = mouse.y - n.y;
                            var distM = Math.sqrt(dxm * dxm + dym * dym);
                            if (distM < 160 && distM > 1) {
                                n.x += (dxm / distM) * 0.8 * spd;
                                n.y += (dym / distM) * 0.8 * spd;
                            }
                        }

                        ctx.fillStyle = n.color;
                        ctx.shadowColor = n.color;
                        ctx.shadowBlur = 6;
                        ctx.beginPath();
                        ctx.arc(n.x, n.y, n.radius, 0, Math.PI * 2);
                        ctx.fill();
                        ctx.shadowBlur = 0;
                    });

                    var links = [];
                    for (var i = 0; i < nodes.length; i++) {
                        for (var j = i + 1; j < nodes.length; j++) {
                            var dx = nodes[i].x - nodes[j].x;
                            var dy = nodes[i].y - nodes[j].y;
                            var dist = Math.sqrt(dx * dx + dy * dy);
                            if (dist < maxDist) {
                                var alpha = (1 - dist / maxDist) * 0.4;
                                ctx.strokeStyle = hexToRgba((i % 2 === 0 ? c1 : c2), alpha);
                                ctx.lineWidth = 1;
                                ctx.beginPath();
                                ctx.moveTo(nodes[i].x, nodes[i].y);
                                ctx.lineTo(nodes[j].x, nodes[j].y);
                                ctx.stroke();
                                links.push({ n1: nodes[i], n2: nodes[j] });
                            }
                        }
                    }

                    if (links.length > 0) {
                        state.packets.forEach(function(pk, idx) {
                            var link = links[idx % links.length];
                            if (link) {
                                pk.prog += pk.speed * spd;
                                if (pk.prog > 1) pk.prog = 0;
                                var px = link.n1.x + (link.n2.x - link.n1.x) * pk.prog;
                                var py = link.n1.y + (link.n2.y - link.n1.y) * pk.prog;
                                ctx.fillStyle = '#ffffff';
                                ctx.shadowColor = c1;
                                ctx.shadowBlur = 10;
                                ctx.beginPath();
                                ctx.arc(px, py, 2.5, 0, Math.PI * 2);
                                ctx.fill();
                                ctx.shadowBlur = 0;
                            }
                        });
                    }
                }
            },

            // 4. Stripe Spectral Aurora Waves: Flowing spectral sinus waves and light curtains
            aurora_wave_glow: {
                init: function(ctx, w, h, c1, c2) {
                    return { t: 0 };
                },
                render: function(ctx, w, h, state, c1, c2, spd, mouse) {
                    state.t += 0.008 * spd;
                    ctx.fillStyle = '#050611';
                    ctx.fillRect(0, 0, w, h);

                    ctx.globalCompositeOperation = 'screen';
                    var numWaves = 4;
                    for (var wIdx = 0; wIdx < numWaves; wIdx++) {
                        var color = (wIdx % 2 === 0) ? c1 : c2;
                        var baseHeight = h * (0.35 + wIdx * 0.15);
                        var grad = ctx.createLinearGradient(0, baseHeight - 120, 0, baseHeight + 150);
                        grad.addColorStop(0, 'rgba(0,0,0,0)');
                        grad.addColorStop(0.4, hexToRgba(color, 0.45));
                        grad.addColorStop(1, 'rgba(0,0,0,0)');

                        ctx.fillStyle = grad;
                        ctx.beginPath();
                        ctx.moveTo(0, h);
                        ctx.lineTo(0, baseHeight);

                        var step = w / 20;
                        for (var x = 0; x <= w + step; x += step) {
                            var freq = 0.003 + wIdx * 0.0015;
                            var y = baseHeight + Math.sin(x * freq + state.t * 2 + wIdx) * 60 + Math.cos(x * freq * 0.5 - state.t) * 40;
                            if (mouse && mouse.active) {
                                var d = Math.abs(x - mouse.x);
                                if (d < 200) {
                                    y += (1 - d / 200) * 35 * Math.sin(state.t * 4);
                                }
                            }
                            ctx.lineTo(x, y);
                        }
                        ctx.lineTo(w, h);
                        ctx.closePath();
                        ctx.fill();
                    }
                    ctx.globalCompositeOperation = 'source-over';
                }
            },

            // 5. Quantum Code & Digital Matrix: Streaming digital glyph columns with bright heads & glow
            quantum_matrix_stream: {
                init: function(ctx, w, h, c1, c2) {
                    var colWidth = 20;
                    var numCols = Math.floor(w / colWidth) + 1;
                    var columns = [];
                    var chars = '01アイウエオカキクケコサシスセソタチツテトナニヌネノハヒフヘホマミムメモヤユヨラリルレロワヲン*+<>{}[]~#';
                    for (var i = 0; i < numCols; i++) {
                        columns.push({
                            x: i * colWidth,
                            y: Math.random() * -h,
                            speed: 2 + Math.random() * 4,
                            len: 12 + Math.floor(Math.random() * 16)
                        });
                    }
                    return { columns: columns, chars: chars, t: 0 };
                },
                render: function(ctx, w, h, state, c1, c2, spd, mouse) {
                    state.t++;
                    ctx.fillStyle = 'rgba(4, 5, 10, 0.25)';
                    ctx.fillRect(0, 0, w, h);

                    ctx.font = '13px monospace';
                    state.columns.forEach(function(col) {
                        col.y += col.speed * spd;
                        if (col.y > h + col.len * 18) {
                            col.y = -Math.random() * 100;
                            col.speed = 2 + Math.random() * 4;
                        }

                        for (var j = 0; j < col.len; j++) {
                            var charY = col.y - j * 18;
                            if (charY < 0 || charY > h) continue;

                            var char = state.chars[Math.floor(Math.random() * state.chars.length)];
                            if (j === 0) {
                                ctx.fillStyle = '#ffffff';
                                ctx.shadowColor = c1;
                                ctx.shadowBlur = 10;
                            } else if (j < 4) {
                                ctx.fillStyle = c1;
                                ctx.shadowColor = c1;
                                ctx.shadowBlur = 5;
                            } else {
                                var alpha = 1 - j / col.len;
                                ctx.fillStyle = hexToRgba(c2, alpha * 0.7);
                                ctx.shadowBlur = 0;
                            }
                            ctx.fillText(char, col.x, charY);
                        }
                        ctx.shadowBlur = 0;
                    });
                }
            },

            // 6. Microchip PCB Circuit Flow: Orthogonal traces with pulsating luminous energy packets
            tech_circuit_flow: {
                init: function(ctx, w, h, c1, c2) {
                    var traces = [];
                    var numTraces = Math.min(28, Math.floor(w / 45));
                    for (var i = 0; i < numTraces; i++) {
                        var x0 = Math.floor(Math.random() * (w / 30)) * 30;
                        var y0 = Math.floor(Math.random() * (h / 30)) * 30;
                        var points = [{ x: x0, y: y0 }];
                        var cx = x0, cy = y0;
                        var segments = 3 + Math.floor(Math.random() * 5);
                        for (var s = 0; s < segments; s++) {
                            var dir = Math.floor(Math.random() * 4);
                            var len = (1 + Math.floor(Math.random() * 4)) * 30;
                            if (dir === 0) cx += len;
                            else if (dir === 1) cx -= len;
                            else if (dir === 2) cy += len;
                            else cy -= len;
                            points.push({ x: cx, y: cy });
                        }
                        traces.push({
                            points: points,
                            prog: Math.random(),
                            speed: 0.004 + Math.random() * 0.008,
                            color: (i % 2 === 0) ? c1 : c2
                        });
                    }
                    return { traces: traces };
                },
                render: function(ctx, w, h, state, c1, c2, spd, mouse) {
                    ctx.fillStyle = '#06070e';
                    ctx.fillRect(0, 0, w, h);

                    ctx.fillStyle = 'rgba(255, 255, 255, 0.04)';
                    var g = 30;
                    for (var x = 0; x < w; x += g) {
                        for (var y = 0; y < h; y += g) {
                            ctx.fillRect(x - 1, y - 1, 2, 2);
                        }
                    }

                    state.traces.forEach(function(tr) {
                        tr.prog = (tr.prog + tr.speed * spd) % 1;
                        var pts = tr.points;

                        ctx.strokeStyle = hexToRgba(tr.color, 0.22);
                        ctx.lineWidth = 1.5;
                        ctx.beginPath();
                        ctx.moveTo(pts[0].x, pts[0].y);
                        for (var i = 1; i < pts.length; i++) {
                            ctx.lineTo(pts[i].x, pts[i].y);
                        }
                        ctx.stroke();

                        ctx.fillStyle = hexToRgba(tr.color, 0.5);
                        ctx.beginPath();
                        ctx.arc(pts[0].x, pts[0].y, 3, 0, Math.PI * 2);
                        ctx.arc(pts[pts.length - 1].x, pts[pts.length - 1].y, 3, 0, Math.PI * 2);
                        ctx.fill();

                        var totalSegs = pts.length - 1;
                        var segIdx = Math.floor(tr.prog * totalSegs);
                        var segProg = (tr.prog * totalSegs) - segIdx;
                        if (pts[segIdx] && pts[segIdx + 1]) {
                            var px = pts[segIdx].x + (pts[segIdx + 1].x - pts[segIdx].x) * segProg;
                            var py = pts[segIdx].y + (pts[segIdx + 1].y - pts[segIdx].y) * segProg;

                            ctx.fillStyle = '#ffffff';
                            ctx.shadowColor = tr.color;
                            ctx.shadowBlur = 12;
                            ctx.beginPath();
                            ctx.arc(px, py, 3.5, 0, Math.PI * 2);
                            ctx.fill();
                            ctx.shadowBlur = 0;
                        }
                    });
                }
            },

            // 7. Hyperdrive 3D Space Warp: 3D stars accelerating with velocity trails and cosmic glow
            particle_warp_field: {
                init: function(ctx, w, h, c1, c2) {
                    var count = Math.min(180, Math.floor((w * h) / 7000) + 80);
                    var stars = [];
                    for (var i = 0; i < count; i++) {
                        stars.push({
                            x: (Math.random() - 0.5) * w * 2,
                            y: (Math.random() - 0.5) * h * 2,
                            z: Math.random() * 1000,
                            pz: 1000,
                            color: (i % 2 === 0) ? c1 : c2
                        });
                    }
                    return { stars: stars };
                },
                render: function(ctx, w, h, state, c1, c2, spd, mouse) {
                    ctx.fillStyle = 'rgba(4, 4, 10, 0.35)';
                    ctx.fillRect(0, 0, w, h);

                    var cx = w / 2;
                    var cy = h / 2;
                    if (mouse && mouse.active) {
                        cx += (mouse.x - w / 2) * 0.2;
                        cy += (mouse.y - h / 2) * 0.2;
                    }

                    var warpSpeed = 16 * spd;
                    state.stars.forEach(function(star) {
                        star.pz = star.z;
                        star.z -= warpSpeed;

                        if (star.z <= 0) {
                            star.z = 1000;
                            star.pz = 1000;
                            star.x = (Math.random() - 0.5) * w * 2;
                            star.y = (Math.random() - 0.5) * h * 2;
                        }

                        var k = 250 / star.z;
                        var px = star.x * k + cx;
                        var py = star.y * k + cy;

                        var pk = 250 / star.pz;
                        var prevX = star.x * pk + cx;
                        var prevY = star.y * pk + cy;

                        if (px >= 0 && px <= w && py >= 0 && py <= h) {
                            var alpha = (1 - star.z / 1000);
                            ctx.strokeStyle = hexToRgba(star.color, alpha);
                            ctx.lineWidth = Math.max(1, (1 - star.z / 1000) * 2.5);
                            ctx.beginPath();
                            ctx.moveTo(prevX, prevY);
                            ctx.lineTo(px, py);
                            ctx.stroke();
                        }
                    });
                }
            },

            // 8. 3D Polygonal Wireframe & Glass: Rotating 3D wireframe polygons in glowing neon
            geometric_isometric_glass: {
                init: function(ctx, w, h, c1, c2) {
                    var polyhedra = [
                        { x: w * 0.2, y: h * 0.4, size: Math.min(w, h) * 0.18, rx: 0, ry: 0, rz: 0, vrx: 0.008, vry: 0.012, color: c1 },
                        { x: w * 0.8, y: h * 0.6, size: Math.min(w, h) * 0.22, rx: 1, ry: 1, rz: 0, vrx: -0.01, vry: 0.009, color: c2 },
                        { x: w * 0.5, y: h * 0.75, size: Math.min(w, h) * 0.14, rx: 2, ry: 0.5, rz: 1, vrx: 0.012, vry: -0.007, color: c1 }
                    ];
                    var phi = (1 + Math.sqrt(5)) / 2;
                    var baseVerts = [
                        [-1, phi, 0], [1, phi, 0], [-1, -phi, 0], [1, -phi, 0],
                        [0, -1, phi], [0, 1, phi], [0, -1, -phi], [0, 1, -phi],
                        [phi, 0, -1], [phi, 0, 1], [-phi, 0, -1], [-phi, 0, 1]
                    ];
                    var edges = [
                        [0,11],[0,5],[0,1],[0,7],[0,10],
                        [1,5],[1,9],[1,8],[1,7],
                        [2,11],[2,10],[2,6],[2,4],
                        [3,9],[3,8],[3,6],[3,4],
                        [4,5],[4,9],[5,11],[6,7],[6,10],[7,8],[8,9],[10,11]
                    ];
                    return { polyhedra: polyhedra, baseVerts: baseVerts, edges: edges, t: 0 };
                },
                render: function(ctx, w, h, state, c1, c2, spd, mouse) {
                    state.t += 0.01 * spd;
                    ctx.fillStyle = '#060711';
                    ctx.fillRect(0, 0, w, h);

                    state.polyhedra.forEach(function(poly) {
                        poly.rx += poly.vrx * spd;
                        poly.ry += poly.vry * spd;

                        var sinX = Math.sin(poly.rx), cosX = Math.cos(poly.rx);
                        var sinY = Math.sin(poly.ry), cosY = Math.cos(poly.ry);

                        var projVerts = state.baseVerts.map(function(v) {
                            var y1 = v[1] * cosX - v[2] * sinX;
                            var z1 = v[1] * sinX + v[2] * cosX;
                            var x2 = v[0] * cosY + z1 * sinY;
                            var z2 = -v[0] * sinY + z1 * cosY;

                            var scale = poly.size / 2.2;
                            return {
                                x: poly.x + x2 * scale,
                                y: poly.y + y1 * scale,
                                z: z2
                            };
                        });

                        ctx.strokeStyle = hexToRgba(poly.color, 0.45);
                        ctx.lineWidth = 1.5;
                        ctx.shadowColor = poly.color;
                        ctx.shadowBlur = 8;

                        state.edges.forEach(function(edge) {
                            var v1 = projVerts[edge[0]];
                            var v2 = projVerts[edge[1]];
                            ctx.beginPath();
                            ctx.moveTo(v1.x, v1.y);
                            ctx.lineTo(v2.x, v2.y);
                            ctx.stroke();
                        });
                        ctx.shadowBlur = 0;

                        projVerts.forEach(function(pv) {
                            ctx.fillStyle = '#ffffff';
                            ctx.beginPath();
                            ctx.arc(pv.x, pv.y, 2, 0, Math.PI * 2);
                            ctx.fill();
                        });
                    });
                }
            }
        };

        function setupContainer(container) {
            if (container._cbAnimInitialized) return;
            container._cbAnimInitialized = true;

            var canvas = container.querySelector('canvas.cb-anim-canvas');
            if (!canvas) {
                canvas = document.createElement('canvas');
                canvas.className = 'cb-anim-canvas';
                container.appendChild(canvas);
            }

            var ctx = canvas.getContext('2d');
            if (!ctx) return;

            var engineName = container.getAttribute('data-cb-anim-engine') || 'saas_mesh_glow';
            var c1 = container.getAttribute('data-cb-anim-c1') || '#00d4aa';
            var c2 = container.getAttribute('data-cb-anim-c2') || '#3b82f6';
            var spdStr = container.getAttribute('data-cb-anim-speed') || 'normal';
            var enableMouse = container.getAttribute('data-cb-anim-mouse') !== '0';
            var spdMultiplier = getSpeedMultiplier(spdStr);

            var engine = engines[engineName] || engines.saas_mesh_glow;
            var animState = null;
            var isVisible = true;
            var rafId = null;
            var lastW = 0;
            var lastH = 0;

            var mouseState = { x: 0, y: 0, active: false };

            if (enableMouse) {
                var targetEl = container.closest('.cb-home-slide') || container.closest('.cb-hero-section') || container;
                targetEl.addEventListener('mousemove', function(e) {
                    var rect = container.getBoundingClientRect();
                    mouseState.x = e.clientX - rect.left;
                    mouseState.y = e.clientY - rect.top;
                    mouseState.active = true;
                }, { passive: true });

                targetEl.addEventListener('mouseleave', function() {
                    mouseState.active = false;
                }, { passive: true });
            }

            function resize() {
                var rect = container.getBoundingClientRect();
                var dpr = Math.min(window.devicePixelRatio || 1, 2);
                var w = Math.max(10, Math.floor(rect.width || container.clientWidth || window.innerWidth));
                var h = Math.max(10, Math.floor(rect.height || container.clientHeight || window.innerHeight));

                if (canvas.width !== Math.floor(w * dpr) || canvas.height !== Math.floor(h * dpr)) {
                    canvas.width = Math.floor(w * dpr);
                    canvas.height = Math.floor(h * dpr);
                }

                ctx.setTransform(1, 0, 0, 1, 0, 0);
                ctx.scale(dpr, dpr);

                lastW = w;
                lastH = h;
                animState = engine.init(ctx, w, h, c1, c2);
            }

            function loop() {
                if (!isVisible) {
                    rafId = null;
                    return;
                }

                var rect = container.getBoundingClientRect();
                var w = Math.max(10, Math.floor(rect.width || container.clientWidth || window.innerWidth));
                var h = Math.max(10, Math.floor(rect.height || container.clientHeight || window.innerHeight));

                if (!animState || Math.abs(w - lastW) > 2 || Math.abs(h - lastH) > 2) {
                    resize();
                    w = lastW;
                    h = lastH;
                }

                engine.render(ctx, w, h, animState, c1, c2, spdMultiplier, mouseState);
                rafId = requestAnimationFrame(loop);
            }

            resize();
            window.addEventListener('resize', resize, { passive: true });
            window.addEventListener('orientationchange', function() {
                setTimeout(resize, 100);
            }, { passive: true });

            if ('ResizeObserver' in window) {
                var ro = new ResizeObserver(function() {
                    resize();
                });
                ro.observe(container);
            }

            if ('IntersectionObserver' in window) {
                var obs = new IntersectionObserver(function(entries) {
                    entries.forEach(function(entry) {
                        isVisible = entry.isIntersecting;
                        if (isVisible && !rafId) {
                            rafId = requestAnimationFrame(loop);
                        }
                    });
                }, { threshold: 0.05 });
                obs.observe(container);
            } else {
                rafId = requestAnimationFrame(loop);
            }
        }

        function init() {
            var elements = document.querySelectorAll('.cb-slide-anim-bg');
            elements.forEach(function(el) {
                setupContainer(el);
            });
        }

        return {
            init: init,
            setupContainer: setupContainer
        };
    })();

    function initSidePageEvents() {
        var sidePage    = document.getElementById('cb-side-page');
        var pageOverlay = document.getElementById('cb-page-overlay');
        var pageClose   = document.getElementById('cb-side-page-close');
        var logoLink     = document.getElementById('cb-logo-link') || document.querySelector('#cb-logo a');

        if (logoLink) {
            logoLink.addEventListener('click', function(e) {
                if (LOGO_INTERACT_M === 'click_toggle') {
                    var headerEl = document.getElementById('cb-header');
                    if (headerEl) {
                        headerEl.classList.toggle('cb-logo-merged');
                    }
                }
                // If it's just #, prevent default
                if (logoLink.getAttribute('href') === '#') {
                    e.preventDefault();
                    openSideIndex();
                    if (typeof showCategoryHUD === 'function') showCategoryHUD('Inicio');
                    if (typeof updateEdgeArrows === 'function') updateEdgeArrows();
                }
            });
        }

        if (pageOverlay) pageOverlay.addEventListener('click', closeSidePage);
        if (pageClose) pageClose.addEventListener('click', closeSidePage);

        // Ocultar encabezados dentro del iframe de las páginas de WP / Índice, y agregar soporte de swype
        var pageIframe = document.getElementById('cb-page-iframe');
        if (pageIframe) {
            pageIframe.addEventListener('load', function() {
                try {
                    var doc = pageIframe.contentDocument || pageIframe.contentWindow.document;
                    if (doc) {
                        var sidePage = document.getElementById('cb-side-page');
                        var isHome = sidePage && sidePage.getAttribute('data-is-home') === '1';
                        var hasAbout = !!doc.querySelector('.dc-about, .dc-about__deco, .aboutme-hero, .am-container, .aboutme-container, .aboutme-wrapper');
                        var hasVideo = !!doc.querySelector('.prontera-videacao-slider');
                        var iframePath = '';
                        try { iframePath = (pageIframe.contentWindow && pageIframe.contentWindow.location && pageIframe.contentWindow.location.pathname) || ''; } catch(e){}
                        var isFullBleed = isHome || hasVideo || hasAbout || /\/(about|about-me|aboutme|films|tvshows|commercials|others)\/?$/i.test(iframePath);
                        var hdrEl = document.getElementById('cb-header');
                        var hdrH = hdrEl ? Math.ceil(hdrEl.getBoundingClientRect().height) : 60;

                        var style = doc.createElement('style');
                        var hideChrome = 'header, #cb-header, #site-header, .site-header, #masthead, .elementor-location-header, .wh-header, nav.main-navigation, footer, .site-footer, #wpadminbar { display: none !important; } ';
                        var resetWrappers = 'html, body, #page, #content, .site, .site-content, .site-main, #primary, main, .ast-container, article, .entry-content, .wp-site-blocks, .wp-block-post-content, .wp-block-group, .elementor-section-wrap, .elementor, .elementor-section, .elementor-top-section, .rev_slider_wrapper, rs-module-wrap { padding-top: 0 !important; margin-top: 0 !important; } ';
                        if (isFullBleed) {
                            var aboutPadCss = hasAbout
                                ? '.dc-about { padding-top: ' + hdrH + 'px !important; min-height: 100vh !important; min-height: 100dvh !important; } '
                                : '';
                            style.innerHTML = hideChrome + resetWrappers +
                                'html, body, #page, #content, .site-content, #primary, main, .ast-container, article, .entry-content { background: transparent !important; } ' +
                                'html, body { min-height: 100vh !important; min-height: 100dvh !important; overflow: auto !important; -webkit-overflow-scrolling: touch !important; } ' +
                                aboutPadCss;
                        } else {
                            style.innerHTML = hideChrome +
                                'body, html { padding-top: ' + (hdrH + 16) + 'px !important; margin-top: 0 !important; background: transparent !important; overflow: auto !important; -webkit-overflow-scrolling: touch !important; }';
                        }
                        doc.head.appendChild(style);
                        var dDir = parseInt(pageIframe.dataset.navDir || '1', 10);
                        pageIframe.classList.remove('cb-slide-out-left', 'cb-slide-out-right');
                        pageIframe.classList.add(dDir >= 0 ? 'cb-slide-in-from-right' : 'cb-slide-in-from-left');
                        requestAnimationFrame(function() {
                            requestAnimationFrame(function() {
                                pageIframe.classList.remove('cb-slide-in-from-right', 'cb-slide-in-from-left');
                                setTimeout(function() { pageIframe.classList.remove('cb-animating'); }, 320);
                            });
                        });

                        var docTouchStartX = 0;
                        var docTouchStartY = 0;
                        var docLightFired = false;
                        var docReadyFired = false;
                        var docVerticalLocked = false;
                        var docHorizontalDrag = false;
                        var docIgnoreForVideacao = false;

                        doc.addEventListener('touchstart', function(e) {
                            if (e.touches.length === 1) {
                                docIgnoreForVideacao = !!(e.target && e.target.closest && e.target.closest('.prontera-videacao-slider'));
                                docTouchStartX = e.touches[0].clientX;
                                docTouchStartY = e.touches[0].clientY;
                                docLightFired = false;
                                docReadyFired = false;
                                docVerticalLocked = false;
                                docHorizontalDrag = false;
                            }
                        }, { passive: true });

                        doc.addEventListener('touchmove', function(e) {
                            if (docIgnoreForVideacao) return;
                            if (e.touches.length !== 1 || docVerticalLocked) return;
                            var currentX = e.touches[0].clientX;
                            var currentY = e.touches[0].clientY;
                            var diffX = currentX - docTouchStartX;
                            var diffY = currentY - docTouchStartY;

                            if (!docHorizontalDrag && !docVerticalLocked) {
                                if (Math.abs(diffY) > 15 && Math.abs(diffY) > Math.abs(diffX) * 1.2) {
                                    docVerticalLocked = true;
                                    return;
                                }
                                if (Math.abs(diffX) > 20 && Math.abs(diffX) > Math.abs(diffY) * 1.5) {
                                    docHorizontalDrag = true;
                                }
                            }

                            if (docHorizontalDrag) {
                                var threshold = Math.max(65, window.innerWidth * 0.15);
                                var isReady = Math.abs(diffX) > threshold;
                                if (typeof window.cbUpdateHorizontalPeek === 'function') {
                                    window.cbUpdateHorizontalPeek(diffX);
                                }
                                if (isReady && !docReadyFired) {
                                    docReadyFired = true;
                                    docLightFired = true;
                                    triggerHaptic('medium');
                                } else if (Math.abs(diffX) > (threshold * 0.5) && !docLightFired) {
                                    docLightFired = true;
                                    triggerHaptic('light');
                                }
                            }
                        }, { passive: true });

                        doc.addEventListener('touchend', function(e) {
                            if (docIgnoreForVideacao) { docIgnoreForVideacao = false; return; }
                            if (e.changedTouches.length === 1 && docHorizontalDrag) {
                                var endX = e.changedTouches[0].clientX;
                                var diffX = endX - docTouchStartX;
                                var threshold = Math.max(65, window.innerWidth * 0.15);
                                var committed = Math.abs(diffX) > threshold;
                                if (typeof window.cbClearHorizontalPeek === 'function') {
                                    window.cbClearHorizontalPeek(committed);
                                }
                                
                                if (committed) {
                                    triggerHaptic('switch');
                                    var seq = getNavigationSequence();
                                    if (seq.length > 0) {
                                        var isNext = diffX < 0;
                                        var currentSeqIdx = getCurrentSeqIndex(seq);
                                        if (currentSeqIdx !== -1) {
                                            var nextSeqIdx = isNext ? ((currentSeqIdx < seq.length - 1) ? currentSeqIdx + 1 : 0) : ((currentSeqIdx > 0) ? currentSeqIdx - 1 : seq.length - 1);
                                            navigateToSeqItem(seq[nextSeqIdx]);
                                        }
                                    }
                                }
                            }
                        }, { passive: true });

                        doc.addEventListener('touchcancel', function() {
                            if (docIgnoreForVideacao) { docIgnoreForVideacao = false; return; }
                            if (docHorizontalDrag && typeof window.cbClearHorizontalPeek === 'function') {
                                window.cbClearHorizontalPeek(false);
                            }
                            docHorizontalDrag = false;
                        }, { passive: true });
                    }
                } catch(err) {}
            });
        }

        // Peek horizontal unificado en los botones #cb-edge-prev / #cb-edge-next existentes
        window.cbUpdateHorizontalPeek = function(diffX) {
            var iframe = document.getElementById('cb-page-iframe');
            var prevBtn = document.getElementById('cb-edge-prev');
            var nextBtn = document.getElementById('cb-edge-next');
            var seq = (typeof getNavigationSequence === 'function') ? getNavigationSequence() : [];
            if (!seq.length) return;
            var curIdx = (typeof getCurrentSeqIndex === 'function') ? getCurrentSeqIndex(seq) : -1;
            if (curIdx === -1) return;

            var threshold = Math.max(60, window.innerWidth * 0.15);
            var isNext = diffX < 0;
            var targetIdx = isNext ? ((curIdx < seq.length - 1) ? curIdx + 1 : 0) : ((curIdx > 0) ? curIdx - 1 : seq.length - 1);
            var label = (seq[targetIdx] && seq[targetIdx].name) ? seq[targetIdx].name : '';
            var isReady = Math.abs(diffX) >= threshold;

            if (iframe) {
                iframe.classList.add('cb-h-dragging');
                var damped = Math.max(-52, Math.min(52, diffX * 0.35));
                iframe.style.transform = 'translate3d(' + damped.toFixed(1) + 'px, 0, 0)';
            }

            if (isNext) {
                if (prevBtn) prevBtn.classList.remove('cb-peek-active', 'cb-peek-ready');
                if (nextBtn) {
                    var nLbl = nextBtn.querySelector('.cb-edge-label');
                    if (nLbl && label) nLbl.textContent = label;
                    nextBtn.classList.remove('collapsed', 'hidden');
                    nextBtn.classList.add('cb-peek-active');
                    nextBtn.classList.toggle('cb-peek-ready', isReady);
                }
            } else {
                if (nextBtn) nextBtn.classList.remove('cb-peek-active', 'cb-peek-ready');
                if (prevBtn) {
                    var pLbl = prevBtn.querySelector('.cb-edge-label');
                    if (pLbl && label) pLbl.textContent = label;
                    prevBtn.classList.remove('collapsed', 'hidden');
                    prevBtn.classList.add('cb-peek-active');
                    prevBtn.classList.toggle('cb-peek-ready', isReady);
                }
            }
        };
        window.cbClearHorizontalPeek = function(committed) {
            var iframe = document.getElementById('cb-page-iframe');
            var prevBtn = document.getElementById('cb-edge-prev');
            var nextBtn = document.getElementById('cb-edge-next');
            if (prevBtn) {
                prevBtn.classList.remove('cb-peek-active', 'cb-peek-ready');
                prevBtn.classList.add('collapsed');
            }
            if (nextBtn) {
                nextBtn.classList.remove('cb-peek-active', 'cb-peek-ready');
                nextBtn.classList.add('collapsed');
            }
            if (iframe) {
                iframe.classList.remove('cb-h-dragging');
                iframe.style.transform = '';
            }
        };

        // Gesture Touch: Deslizar a la izquierda/derecha para navegar entre píldoras
        var pageTouchStartX = 0;
        var pageTouchStartY = 0;
        var pageLightFired = false;
        var pageReadyFired = false;
        var pageVerticalLocked = false;
        var pageHorizontalDrag = false;

        if (sidePage) {
            sidePage.addEventListener('touchstart', function(e) {
                if (e.touches.length === 1) {
                    pageTouchStartX = e.touches[0].clientX;
                    pageTouchStartY = e.touches[0].clientY;
                    pageLightFired = false;
                    pageReadyFired = false;
                    pageVerticalLocked = false;
                    pageHorizontalDrag = false;
                }
            }, { passive: true });

            sidePage.addEventListener('touchmove', function(e) {
                if (e.touches.length !== 1 || pageVerticalLocked) return;
                var currentX = e.touches[0].clientX;
                var currentY = e.touches[0].clientY;
                var diffX = currentX - pageTouchStartX;
                var diffY = currentY - pageTouchStartY;

                if (!pageHorizontalDrag && !pageVerticalLocked) {
                    if (Math.abs(diffY) > 15 && Math.abs(diffY) > Math.abs(diffX) * 1.2) {
                        pageVerticalLocked = true;
                        return;
                    }
                    if (Math.abs(diffX) > 20 && Math.abs(diffX) > Math.abs(diffY) * 1.5) {
                        pageHorizontalDrag = true;
                    }
                }

                if (pageHorizontalDrag) {
                    var threshold = Math.max(65, window.innerWidth * 0.15);
                    var isReady = Math.abs(diffX) > threshold;
                    if (isReady && !pageReadyFired) {
                        pageReadyFired = true;
                        pageLightFired = true;
                        triggerHaptic('medium');
                    } else if (Math.abs(diffX) > (threshold * 0.5) && !pageLightFired) {
                        pageLightFired = true;
                        triggerHaptic('light');
                    }
                }
            }, { passive: true });

            sidePage.addEventListener('touchend', function(e) {
                if (e.changedTouches.length === 1 && pageHorizontalDrag) {
                    var endX = e.changedTouches[0].clientX;
                    var endY = e.changedTouches[0].clientY;
                    var diffX = endX - pageTouchStartX;
                    var threshold = Math.max(65, window.innerWidth * 0.15);

                    if (Math.abs(diffX) > threshold) {
                        triggerHaptic('switch');
                        var seq = getNavigationSequence();
                        if (seq.length > 0) {
                            var isNext = diffX < 0;
                            var currentSeqIdx = getCurrentSeqIndex(seq);
                            if (currentSeqIdx !== -1) {
                                var nextSeqIdx = isNext ? ((currentSeqIdx < seq.length - 1) ? currentSeqIdx + 1 : 0) : ((currentSeqIdx > 0) ? currentSeqIdx - 1 : seq.length - 1);
                                navigateToSeqItem(seq[nextSeqIdx]);
                            }
                        }
                    }
                }
            }, { passive: true });
        }
    }

    // ─── Side Cart Interactivity & AJAX ───────────────────────────────────────
    window.openSideCart = function() {
        if (window.IS_CART_DISABLED) return;
        var sideCart    = document.getElementById('cb-side-cart');
        var cartOverlay = document.getElementById('cb-cart-overlay');
        var cartBtn     = document.getElementById('cb-cart');
        if (sideCart) sideCart.classList.add('open');
        if (cartOverlay) cartOverlay.classList.add('open');
        if (cartBtn) cartBtn.classList.add('active');
        safePushState({ cbModal: 'cart' }, '', window.location.href);
    };

    window.closeSideCart = function() {
        var sideCart    = document.getElementById('cb-side-cart');
        var cartOverlay = document.getElementById('cb-cart-overlay');
        var cartBtn     = document.getElementById('cb-cart');
        if (sideCart) sideCart.classList.remove('open');
        if (cartOverlay) cartOverlay.classList.remove('open');
        if (cartBtn) cartBtn.classList.remove('active');
    };

    function initSideCartEvents() {
        var sideCart    = document.getElementById('cb-side-cart');
        var cartOverlay = document.getElementById('cb-cart-overlay');
        var cartBtn     = document.getElementById('cb-cart');

        if (cartBtn) {
            cartBtn.addEventListener('click', function(e) {
                var checkoutDrawer = document.getElementById('cb-checkout-view');
                if (checkoutDrawer && checkoutDrawer.classList.contains('open')) {
                    e.preventDefault();
                    if (typeof closeCheckoutView === 'function') closeCheckoutView();
                    return;
                }
                var action = this.dataset.action || 'cart';
                if (action === 'cart') {
                    e.preventDefault();
                    openSideCart();
                } else if (action === 'page') {
                    e.preventDefault();
                    var pageUrl = this.dataset.pageUrl || HOME_URL;
                    var label = this.dataset.label || '';
                    if (typeof openSidePage === 'function') openSidePage(pageUrl);
                    if (label && typeof showCategoryHUD === 'function') showCategoryHUD(label);
                }
            });
        }

        if (cartOverlay) {
            cartOverlay.addEventListener('click', closeSideCart);
        }

        // Gesture Touch: Deslizar de izquierda a derecha sobre el carrito para cerrarlo y volver al catálogo
        var cartTouchStartX = 0;
        var cartTouchStartY = 0;
        if (sideCart) {
            sideCart.addEventListener('touchstart', function(e) {
                if (e.touches.length === 1) {
                    cartTouchStartX = e.touches[0].clientX;
                    cartTouchStartY = e.touches[0].clientY;
                }
            }, { passive: true });

            sideCart.addEventListener('touchend', function(e) {
                if (e.changedTouches.length === 1) {
                    var endX = e.changedTouches[0].clientX;
                    var endY = e.changedTouches[0].clientY;
                    var diffX = endX - cartTouchStartX;
                    var diffY = endY - cartTouchStartY;

                    if (Math.abs(diffX) > 40 && Math.abs(diffX) > Math.abs(diffY) * 1.1) {
                        var seq = getNavigationSequence();
                        if (seq.length > 0) {
                            closeSideCart();
                            var currentSeqIdx = getCurrentSeqIndex(seq);
                            if (diffX < 0) {
                                // Swipe left -> Next item (e.g. index/logo)
                                var nextSeqIdx = (currentSeqIdx < seq.length - 1) ? currentSeqIdx + 1 : 0;
                                navigateToSeqItem(seq[nextSeqIdx]);
                            } else {
                                // Swipe right -> Prev item (e.g. bolsos)
                                var prevSeqIdx = (currentSeqIdx > 0) ? currentSeqIdx - 1 : seq.length - 1;
                                navigateToSeqItem(seq[prevSeqIdx]);
                            }
                        } else {
                            closeSideCart();
                        }
                    }
                }
            }, { passive: true });
        }

        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') closeSideCart();
        });

        document.addEventListener('click', function(e) {
            if (e.target.closest('#cb-side-cart-close') || e.target.closest('#cb-side-cart-close-btn')) {
                closeSideCart();
            }

            var qtyBtn = e.target.closest('.cb-cart-qty-btn');
            if (qtyBtn) {
                var key = qtyBtn.dataset.key;
                var qty = parseInt(qtyBtn.dataset.qty, 10);
                updateCartQty(key, qty);
            }

            var removeBtn = e.target.closest('.cb-side-cart-remove');
            if (removeBtn) {
                var key = removeBtn.dataset.key;
                removeCartItem(key);
            }
        });
    }

    // ─── Contact Drawer & Location Interactivity ──────────────────────────────
    var CONTACT_ENABLED = <?php echo json_encode($contact_drawer_enabled); ?>;
    var CONTACT_SCROLL_TRIG = <?php echo json_encode($contact_scroll_trig); ?>;
    var WA_PHONE = <?php echo json_encode($wa_phone); ?>;
    var STATUS_BADGE_STYLE = <?php echo json_encode($status_badge_style); ?>;
    var STATUS_OPEN_TXT    = <?php echo json_encode($status_open_text); ?>;
    var STATUS_CLOSED_TXT  = <?php echo json_encode($status_closed_text); ?>;
    var CONTACT_FLOAT_TEXT = <?php echo json_encode($contact_float_text); ?>;

    function calculateDrawerOrigin(drawer, floatBtn) {
        if (!drawer || !floatBtn) return;
        var btnRect = floatBtn.getBoundingClientRect();
        if (btnRect.width === 0 && btnRect.height === 0) return;

        var btnCenterX = btnRect.left + (btnRect.width / 2);
        var btnCenterY = btnRect.top + (btnRect.height / 2);

        var isMobile = window.innerWidth <= 720;
        var drawerWidth = isMobile ? Math.max(280, window.innerWidth - 12) : Math.min(620, window.innerWidth - 48);
        var drawerLeft = isMobile ? ((window.innerWidth - drawerWidth) / 2) : (window.innerWidth - drawerWidth - 24);

        var originXPercent = ((btnCenterX - drawerLeft) / drawerWidth) * 100;
        originXPercent = Math.max(2, Math.min(98, originXPercent));

        var drawerHeight = drawer.offsetHeight || (window.innerHeight * 0.85);
        var drawerBottomOffset = isMobile ? 6 : 24;
        var drawerTop = window.innerHeight - drawerBottomOffset - drawerHeight;

        var originYPercent = ((btnCenterY - drawerTop) / drawerHeight) * 100;
        originYPercent = Math.max(2, Math.min(100, originYPercent));

        drawer.style.setProperty('--cb-drawer-origin', originXPercent.toFixed(2) + '% ' + originYPercent.toFixed(2) + '%');
    }

    window.openContactDrawer = function(triggerEl) {
        var drawer   = document.getElementById('cb-contact-drawer');
        var overlay  = document.getElementById('cb-contact-overlay');
        var floatBtn = triggerEl || document.getElementById('cb-contact-float-btn') || document.getElementById('cb-pv-m-contact-btn');

        if (drawer && drawer.classList.contains('cb-drawer-anim--expand')) {
            // Aseguramos que arranque cerrado sin animación activa previa
            drawer.classList.remove('open');
            calculateDrawerOrigin(drawer, floatBtn);
            // Forzar reflow para fijar el origen y el estado inicial scale(0.06)
            void drawer.offsetWidth;
        }

        document.body.classList.add('cb-contact-open');
        requestAnimationFrame(function() {
            if (drawer) drawer.classList.add('open');
            if (overlay) overlay.classList.add('open');
        });
        updateStoreStatus();
        safePushState({ cbModal: 'contact' }, '', window.location.href);
    };

    window.closeContactDrawer = function() {
        var drawer   = document.getElementById('cb-contact-drawer');
        var overlay  = document.getElementById('cb-contact-overlay');
        var floatBtn = document.getElementById('cb-contact-float-btn') || document.getElementById('cb-pv-m-contact-btn');

        if (drawer && floatBtn && drawer.classList.contains('cb-drawer-anim--expand')) {
            calculateDrawerOrigin(drawer, floatBtn);
        }

        document.body.classList.remove('cb-contact-open');
        if (drawer) drawer.classList.remove('open');
        if (overlay) overlay.classList.remove('open');
        try { sessionStorage.setItem('cb_contact_dismissed', '1'); } catch(e){}
    };

    window.copyStoreAddress = function(text) {
        if (!text) return;
        var copyBtnText = document.getElementById('cb-copy-text');
        var orig = copyBtnText ? copyBtnText.textContent : 'Copiar Dirección';

        function showSuccess() {
            if (copyBtnText) {
                copyBtnText.textContent = '¡Copiado!';
                setTimeout(function() { copyBtnText.textContent = orig; }, 2000);
            }
        }

        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(showSuccess).catch(function() { fallbackCopy(text); });
        } else {
            fallbackCopy(text);
        }

        function fallbackCopy(str) {
            var textarea = document.createElement('textarea');
            textarea.value = str;
            document.body.appendChild(textarea);
            textarea.select();
            try { document.execCommand('copy'); showSuccess(); } catch(e){}
            document.body.removeChild(textarea);
        }
    };

    function updateStoreStatus() {
        var badgeText = document.getElementById('cb-contact-status-text');
        var badgeEl   = document.getElementById('cb-contact-status');
        if (!badgeText || !badgeEl) return;

        var now = new Date();
        var utc = now.getTime() + (now.getTimezoneOffset() * 60000);
        var bsAsTime = new Date(utc + (3600000 * -3));

        var day  = bsAsTime.getDay();
        var hour = bsAsTime.getHours();

        var isOpen = false;
        if (day >= 1 && day <= 5) {
            if (hour >= 10 && hour < 19) isOpen = true;
        } else if (day === 6) {
            if (hour >= 10 && hour < 14) isOpen = true;
        }

        var bClass = 'cb-contact-status-badge cb-status-badge--' + (STATUS_BADGE_STYLE || 'pill');

        if (isOpen) {
            badgeEl.className = bClass;
            badgeText.textContent = STATUS_OPEN_TXT || 'Abierto ahora';
        } else {
            badgeEl.className = bClass + ' closed';
            badgeText.textContent = STATUS_CLOSED_TXT || 'Cerrado ahora';
        }
    }

    function initContactDrawerEvents() {
        if (!CONTACT_ENABLED) return;
        updateStoreStatus();

        var drawer   = document.getElementById('cb-contact-drawer');
        var overlay  = document.getElementById('cb-contact-overlay');
        var closeBtn = document.getElementById('cb-contact-close');
        var waBtn    = document.getElementById('cb-wa-trigger-link');
        var chips    = document.querySelectorAll('.cb-wa-chip');
        var selectedWaMsg = <?php echo json_encode($wa_default_msg); ?> || '';

        var floatBtn = document.getElementById('cb-contact-float-btn');
        var floatBtnTimer = null;
        var isFloatHovered = false;

        var FOLD_DELAY_MS = <?php echo intval($contact_fold_delay * 1000); ?>;

        function foldFloatBtn() {
            if (floatBtn && !isFloatHovered) {
                floatBtn.classList.add('cb-collapsed', 'cb-faded');
            }
        }

        function expandFloatBtn() {
            if (floatBtn) {
                floatBtn.classList.remove('cb-collapsed', 'cb-faded');
            }
            clearTimeout(floatBtnTimer);
            if (!isFloatHovered) {
                floatBtnTimer = setTimeout(foldFloatBtn, FOLD_DELAY_MS);
            }
        }

        if (floatBtn) {
            floatBtn.addEventListener('click', function(e) {
                e.preventDefault();
                e.stopPropagation();
                openContactDrawer(floatBtn);
            });

            floatBtn.addEventListener('mouseenter', function() {
                isFloatHovered = true;
                clearTimeout(floatBtnTimer);
                if (floatBtn) {
                    floatBtn.classList.remove('cb-collapsed', 'cb-faded');
                }
            });

            floatBtn.addEventListener('mouseleave', function() {
                isFloatHovered = false;
                clearTimeout(floatBtnTimer);
                floatBtnTimer = setTimeout(foldFloatBtn, FOLD_DELAY_MS);
            });

            floatBtn.addEventListener('touchstart', expandFloatBtn, { passive: true });

            // Iniciar temporizador de plegado en icono compacto y semi-transparente
            floatBtnTimer = setTimeout(foldFloatBtn, FOLD_DELAY_MS);

            // Re-expandir temporalmente ante scroll o actividad táctil
            ['scroll', 'touchmove'].forEach(function(evt) {
                window.addEventListener(evt, expandFloatBtn, { passive: true });
            });
            var catalogEl = document.getElementById('cb-catalog');
            var homeCanvas = document.getElementById('cb-home-canvas');
            if (catalogEl) catalogEl.addEventListener('scroll', expandFloatBtn, { passive: true });
            if (homeCanvas) homeCanvas.addEventListener('scroll', expandFloatBtn, { passive: true });
        }

        if (closeBtn) closeBtn.addEventListener('click', closeContactDrawer);
        if (overlay) overlay.addEventListener('click', closeContactDrawer);

        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') closeContactDrawer();
        });

        var expBox   = document.getElementById('cb-badge-explanation');
        var expContent = expBox ? expBox.querySelector('.cb-badge-explanation-content') : null;

        function updateWaLink(msg) {
            if (!waBtn) return;
            var text = (typeof msg !== 'undefined') ? msg : selectedWaMsg;
            var cleanPhone = String(WA_PHONE || '').replace(/[^0-9]/g, '');
            var url = 'https://wa.me/' + cleanPhone;
            if (text && text.trim() !== '') {
                url += '?text=' + encodeURIComponent(text.trim());
            }
            waBtn.href = url;
        }

        chips.forEach(function(chip) {
            chip.addEventListener('click', function() {
                var wasActive = chip.classList.contains('active');
                chips.forEach(function(c) { c.classList.remove('active'); });
                if (!wasActive) {
                    chip.classList.add('active');
                    var msg = chip.getAttribute('data-msg') || '';
                    selectedWaMsg = msg;
                    if (expBox && expContent) {
                        expContent.textContent = msg;
                        expBox.style.display = msg.trim() !== '' ? 'block' : 'none';
                    }
                } else {
                    selectedWaMsg = <?php echo json_encode($wa_default_msg); ?> || '';
                    if (expBox) {
                        expBox.style.display = 'none';
                    }
                }
                updateWaLink(selectedWaMsg);
            });
        });

        updateWaLink(selectedWaMsg);

        var touchStartY = 0;
        var touchStartX = 0;
        if (drawer) {
            drawer.addEventListener('touchstart', function(e) {
                if (e.touches.length === 1) {
                    touchStartY = e.touches[0].clientY;
                    touchStartX = e.touches[0].clientX;
                }
            }, { passive: true });

            drawer.addEventListener('touchend', function(e) {
                if (e.changedTouches.length === 1) {
                    var endY = e.changedTouches[0].clientY;
                    var endX = e.changedTouches[0].clientX;
                    var diffY = endY - touchStartY;
                    var diffX = Math.abs(endX - touchStartX);

                    var bodyEl = drawer.querySelector('.cb-contact-body');
                    var isAtTop = bodyEl ? bodyEl.scrollTop <= 5 : true;

                    if (diffY > 50 && diffY > diffX && isAtTop) {
                        closeContactDrawer();
                    }
                }
            }, { passive: true });
        }

        if (CONTACT_SCROLL_TRIG) {
            function checkScrollBottomTrigger() {
                var sideCart = document.getElementById('cb-side-cart');
                var checkoutView = document.getElementById('cb-checkout-view');
                var productView = document.getElementById('cb-product-view');
                var contactDrawer = document.getElementById('cb-contact-drawer');

                var isCartOpen = sideCart && sideCart.classList.contains('open');
                var isCheckoutOpen = checkoutView && checkoutView.classList.contains('open');
                var isProductOpen = productView && productView.classList.contains('open');
                var isContactOpen = contactDrawer && contactDrawer.classList.contains('open');

                if (isCartOpen || isCheckoutOpen || isProductOpen || isContactOpen) return;

                var isDismissed = false;
                try { isDismissed = sessionStorage.getItem('cb_contact_dismissed') === '1'; } catch(e){}
                if (isDismissed) return;

                // Detección de fondo en el Catálogo #cb-catalog
                var catalogEl = document.getElementById('cb-catalog');
                if (catalogEl && catalogEl.style.display !== 'none') {
                    if (catalogEl.scrollTop > 50 && catalogEl.scrollHeight > catalogEl.clientHeight + 100) {
                        var scrollBottom = catalogEl.scrollTop + catalogEl.clientHeight;
                        if (scrollBottom >= catalogEl.scrollHeight - 60) {
                            openContactDrawer();
                            return;
                        }
                    }
                }

                // Detección de fondo en la Portada #cb-home-canvas
                var homeCanvas = document.getElementById('cb-home-canvas');
                if (homeCanvas && !homeCanvas.classList.contains('hidden')) {
                    if (homeCanvas.scrollTop > 50 && homeCanvas.scrollHeight > homeCanvas.clientHeight + 100) {
                        var homeScrollBottom = homeCanvas.scrollTop + homeCanvas.clientHeight;
                        if (homeScrollBottom >= homeCanvas.scrollHeight - 60) {
                            openContactDrawer();
                            return;
                        }
                    }
                }

                // Detección de fondo en window/document
                var docElement = document.documentElement;
                if (window.scrollY > 50 && docElement.scrollHeight > window.innerHeight + 100) {
                    if (window.innerHeight + window.scrollY >= docElement.scrollHeight - 60) {
                        openContactDrawer();
                    }
                }
            }

            var catalogEl = document.getElementById('cb-catalog');
            var homeCanvas = document.getElementById('cb-home-canvas');
            if (catalogEl) catalogEl.addEventListener('scroll', checkScrollBottomTrigger, { passive: true });
            if (homeCanvas) homeCanvas.addEventListener('scroll', checkScrollBottomTrigger, { passive: true });
            window.addEventListener('scroll', checkScrollBottomTrigger, { passive: true });

            var sentinel = document.getElementById('cb-bottom-sentinel');
            if (sentinel && window.IntersectionObserver) {
                var obsOptions = catalogEl ? { root: catalogEl, threshold: 0.1 } : { threshold: 0.1 };
                var observer = new IntersectionObserver(function(entries) {
                    entries.forEach(function(entry) {
                        if (entry.isIntersecting) {
                            var currentScroll = (catalogEl && catalogEl.style.display !== 'none') ? catalogEl.scrollTop : (homeCanvas && !homeCanvas.classList.contains('hidden')) ? homeCanvas.scrollTop : window.scrollY;
                            if (currentScroll > 50) {
                                checkScrollBottomTrigger();
                            }
                        }
                    });
                }, obsOptions);
                observer.observe(sentinel);
            }
        }
    }

        function updateCartQty(key, qty) {
            var formData = new FormData();
            formData.append('action', 'koux_catalogo_cart_update_qty');
            formData.append('nonce', NONCE);
            formData.append('key', key);
            formData.append('qty', qty);

            fetchWithRetry(AJAX_URL, { method: 'POST', body: formData })
                .then(function(res) { return res.json(); })
                .then(function(data) {
                    if (data.success) {
                        var inner = document.getElementById('cb-side-cart-inner');
                        if (inner) inner.innerHTML = data.data.html;
                        updateCartBadge(data.data.cart_count);
                        if (window.jQuery && jQuery(document.body)) {
                            jQuery(document.body).trigger('wc_fragment_refresh');
                        }
                    }
                })
                .catch(function(err) { console.error(err); });
        }

        function removeCartItem(key) {
            var formData = new FormData();
            formData.append('action', 'koux_catalogo_cart_remove_item');
            formData.append('nonce', NONCE);
            formData.append('key', key);

            fetchWithRetry(AJAX_URL, { method: 'POST', body: formData })
                .then(function(res) { return res.json(); })
                .then(function(data) {
                    if (data.success) {
                        var inner = document.getElementById('cb-side-cart-inner');
                        if (inner) inner.innerHTML = data.data.html;
                        updateCartBadge(data.data.cart_count);
                        if (window.jQuery && jQuery(document.body)) {
                            jQuery(document.body).trigger('wc_fragment_refresh');
                        }
                    }
                })
                .catch(function(err) { console.error(err); });
        }

        window.updateCartBadgeGlobal = function(count) {
            window._kouxCartNeedsRefresh = true;
            var cartBtn = document.getElementById('cb-cart');
            if (!cartBtn) return;
            var badge = cartBtn.querySelector('.cb-cart-badge');
            if (count > 0) {
                if (!badge) {
                    badge = document.createElement('span');
                    badge.className = 'cb-cart-badge';
                    cartBtn.appendChild(badge);
                }
                badge.textContent = count;
            } else if (badge) {
                badge.remove();
            }
        };

        function updateCartBadge(count) {
            window.updateCartBadgeGlobal(count);
        }

        if (window.jQuery) {
            jQuery(document.body).on('wc_fragment_refresh', function() {
                window._kouxCartNeedsRefresh = true;
                if (typeof window.refreshCheckoutView === 'function') {
                    window.refreshCheckoutView();
                }
            });
        }

    // Progressive Blur-up Image Handler
    function markImgLoaded(img) {
        if (img && (img.naturalWidth > 0 || img.complete)) {
            img.classList.add('is-loaded');
        }
    }
    document.addEventListener('load', function(e) {
        if (e.target && e.target.tagName === 'IMG' && (e.target.classList.contains('cb-card__image') || e.target.classList.contains('cb-pv-main-img-el'))) {
            markImgLoaded(e.target);
        }
    }, true);
    document.querySelectorAll('.cb-card__image--primary, .cb-pv-main-img-el').forEach(markImgLoaded);
    setTimeout(function() {
        document.querySelectorAll('.cb-card__image--primary:not(.is-loaded), .cb-pv-main-img-el:not(.is-loaded)').forEach(function(img) {
            img.classList.add('is-loaded');
        });
    }, 2000);

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initApp);
    } else {
        initApp();
    }

})();
</script>

<?php if (!$cart_disabled): ?>
<!-- ─── Side Cart Drawer HTML Structure ──────────────────────────────────── -->
<div id="cb-cart-overlay" class="cb-cart-overlay"></div>
<aside id="cb-side-cart" class="cb-side-cart" aria-label="Carrito de compras">
    <div id="cb-side-cart-inner">
        <?php echo Koux_Catalogo_Beta::render_side_cart_html(); ?>
    </div>
</aside>
<?php endif; ?>

<!-- ─── Off-Canvas Side Page HTML Structure (Páginas Estáticas WP & Índice) ─── -->
<div id="cb-page-overlay" class="cb-overlay"></div>
<aside id="cb-side-page" class="cb-side-index" role="dialog" aria-label="Página de Contenido" aria-modal="true">
    <button id="cb-side-page-close" aria-label="Volver al catálogo" title="Volver al catálogo (Esc / Swipe →)">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
            <line x1="18" y1="6" x2="6" y2="18"></line>
            <line x1="6" y1="6" x2="18" y2="18"></line>
        </svg>
    </button>
    <div id="cb-side-page-inner" style="width:100%; height:100%; flex:1; overflow-y:auto; -webkit-overflow-scrolling:touch;">
        <iframe id="cb-page-iframe" src="about:blank" title="Página de Contenido" style="width:100%; height:100%; border:none; background:#0a0a0a; display:block;"></iframe>
    </div>
</aside>

<!-- ─── Off-Canvas Single Product SPA View Structure ──────────────────────── -->
<div id="cb-product-overlay" class="cb-overlay"></div>
<aside id="cb-product-view" class="cb-product-view-drawer" role="dialog" aria-label="Ficha de Producto" aria-modal="true">
    <button id="cb-product-view-close" class="cb-product-close-btn" aria-label="Volver al catálogo" title="Volver al catálogo">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
            <line x1="18" y1="6" x2="6" y2="18"></line>
            <line x1="6" y1="6" x2="18" y2="18"></line>
        </svg>
    </button>
    <div id="cb-product-view-inner" class="cb-pv-container">
        <!-- Skeleton Loading State -->
        <div id="cb-pv-skeleton" class="cb-pv-skeleton">
            <div class="cb-pv-sk-gallery cb-shimmer"></div>
            <div class="cb-pv-sk-line cb-pv-sk-title cb-shimmer"></div>
            <div class="cb-pv-sk-line cb-pv-sk-price cb-shimmer"></div>
            <div class="cb-pv-sk-line cb-pv-sk-pills cb-shimmer"></div>
        </div>
        <!-- Loaded Content State -->
        <div id="cb-pv-content" class="cb-pv-content" style="display:none;"></div>
    </div>
</aside>

<!-- ─── Off-Canvas Checkout SPA View Structure ──────────────────────── -->
<div id="cb-checkout-overlay" class="cb-overlay" onclick="window.closeCheckoutView();"></div>
<aside id="cb-checkout-view" class="cb-checkout-view-drawer" role="dialog" aria-label="Pasarela de Pagos" aria-modal="true">
    <div id="cb-checkout-content"></div>
</aside>

<?php if ($contact_drawer_enabled): ?>
<!-- ─── Bottom Sheet Contact & Location Drawer HTML Structure ──────────────── -->
<div id="cb-contact-overlay" class="cb-contact-overlay"></div>
<aside id="cb-contact-drawer" class="cb-contact-drawer cb-drawer-anim--<?php echo esc_attr($contact_drawer_effect); ?> <?php echo $contact_btn_pos === 'left' ? 'pos-left' : ''; ?>" role="dialog" aria-label="Ubicación y Contacto" aria-modal="true">
    <div class="cb-contact-drag-handle"></div>
    <div class="cb-contact-header">
        <div class="cb-contact-title-group">
            <h3 class="cb-contact-title"><?php echo esc_html($store_name); ?></h3>
            <?php
            $bs_as_tz = new DateTimeZone('America/Argentina/Buenos_Aires');
            $now_bs_as = new DateTime('now', $bs_as_tz);
            $day_num = intval($now_bs_as->format('N'));
            $hour_num = intval($now_bs_as->format('G'));
            $is_store_open = false;
            if ($day_num >= 1 && $day_num <= 5) {
                if ($hour_num >= 10 && $hour_num < 19) $is_store_open = true;
            } else if ($day_num === 6) {
                if ($hour_num >= 10 && $hour_num < 14) $is_store_open = true;
            }
            $init_status_cls = 'cb-contact-status-badge cb-status-badge--' . esc_attr($status_badge_style) . ($is_store_open ? '' : ' closed');
            $init_status_txt = $is_store_open ? $status_open_text : $status_closed_text;
            ?>
            <span id="cb-contact-status" class="<?php echo $init_status_cls; ?>">
                <span id="cb-contact-status-text"><?php echo esc_html($init_status_txt); ?></span>
            </span>
        </div>
        <button id="cb-contact-close" class="cb-contact-close" aria-label="Cerrar ventana de contacto" title="Cerrar (Esc)">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                <line x1="18" y1="6" x2="6" y2="18"></line>
                <line x1="6" y1="6" x2="18" y2="18"></line>
            </svg>
        </button>
    </div>
    
    <div class="cb-contact-body">
        <!-- Main 2-Column Grid -->
        <div class="cb-contact-grid">
            
            <!-- Columna 1: Consultas Frecuentes -->
            <div class="cb-contact-card cb-wa-card">
                <h4 class="cb-contact-card-title">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                        <circle cx="12" cy="12" r="10"/><path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"/><line x1="12" y1="17" x2="12.01" y2="17"/>
                    </svg>
                    Consultas frecuentes
                </h4>

                <div class="cb-wa-preset-chips">
                    <?php 
                    if (is_array($wa_chips)) {
                        foreach ($wa_chips as $chip) {
                            if (empty($chip['label'])) continue;
                            echo '<span class="cb-wa-chip" data-msg="' . esc_attr($chip['msg'] ?? '') . '">' . esc_html($chip['label']) . '</span>';
                        }
                    }
                    ?>
                </div>

                <div id="cb-badge-explanation" class="cb-badge-explanation" style="display:none; margin-top: 12px; padding: 12px 14px; background: rgba(255,255,255,0.06); border: 1px solid rgba(255,255,255,0.12); border-left: 2px solid rgba(255,255,255,0.28); border-radius: 10px; font-size: 13px; color: #eee; line-height: 1.5;">
                    <div class="cb-badge-explanation-content"></div>
                </div>

                <div class="cb-wa-input-wrapper" style="margin-top: 14px;">
                    <div class="cb-wa-actions-row">
                        <a id="cb-wa-trigger-link" href="#" target="_blank" rel="noopener noreferrer" class="cb-wa-send-btn">
                            <svg width="18" height="18" viewBox="0 0 512 512" fill="currentColor">
                                <path d="M256.064 0C114.624 0 0 114.304 0 255.808c0 56.16 18.272 108.192 48.736 150.688L0 512l108.736-30.72C150.176 509.44 199.68 523.2 256.064 523.2c141.44 0 256-114.304 256-255.808S397.504 0 256.064 0zm128.32 372.928c-10.688 22.528-35.136 38.4-57.728 42.112-14.528 2.368-32.768 4.256-94.624-20.224-79.808-31.552-131.2-107.776-135.2-112.704-3.904-4.896-32.64-43.36-32.64-82.688 0-39.36 20.704-58.944 28.288-67.136 7.552-8.192 16.512-10.24 22.016-10.24 5.472 0 10.944.064 15.744.256 5.024.192 11.776-1.92 18.432 14.08 6.656 16 22.592 55.36 24.576 59.392 2.016 4.032 3.36 8.768 1.024 14.08-2.368 5.376-5.248 7.808-8.704 12.48-3.456 4.704-6.112 7.68-3.84 11.808 2.24 4.096 17.344 27.52 37.184 44.48 25.6 21.888 47.168 28.672 53.952 31.872 6.752 3.2 10.688 2.688 14.624-1.6 3.904-4.288 16.64-19.456 21.12-26.176 4.448-6.656 8.896-5.536 15.04-3.328 6.144 2.24 39.2 18.496 45.888 21.856 6.72 3.36 11.2 5.024 12.864 7.84 1.632 2.816 1.632 16.384-5.024 38.912z"/>
                            </svg>
                            <span>Abrir Chat WhatsApp</span>
                        </a>

                        <?php if (!empty($store_phone)): ?>
                        <a href="tel:<?php echo esc_attr(preg_replace('/[^0-9+]/', '', $store_phone)); ?>" class="cb-direct-folded-btn" title="Llamar: <?php echo esc_attr($store_phone); ?>">
                            <div class="cb-direct-folded-icon">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M22 16.92v3a2 2 0 01-2.18 2 19.79 19.79 0 01-8.63-3.07 19.5 19.5 0 01-6-6 19.79 19.79 0 01-3.07-8.67A2 2 0 014.11 2h3a2 2 0 012 1.72 12.84 12.84 0 00.7 2.81 2 2 0 01-.45 2.11L8.09 9.91a16 16 0 006 6l1.27-1.27a2 2 0 012.11-.45 12.84 12.84 0 002.81.7A2 2 0 0122 16.92z"/></svg>
                            </div>
                            <span class="cb-direct-folded-text"><?php echo esc_html($store_phone); ?></span>
                        </a>
                        <?php endif; ?>

                        <?php if (!empty($store_email)): ?>
                        <!--email_off-->
                        <a href="mailto:<?php echo esc_attr($store_email); ?>" class="cb-direct-folded-btn" title="Email: <?php echo esc_attr($store_email); ?>">
                            <div class="cb-direct-folded-icon">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/><polyline points="22,6 12,13 2,6"/></svg>
                            </div>
                            <span class="cb-direct-folded-text"><?php echo esc_html($store_email); ?></span>
                        </a>
                        <!--/email_off-->
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Columna 2: Showroom, Dirección y Horarios -->
            <div class="cb-contact-card">
                <h4 class="cb-contact-card-title">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0118 0z"/><circle cx="12" cy="10" r="3"/>
                    </svg>
                    Local & Showroom
                </h4>

                <div class="cb-store-info-list">
                    <div class="cb-store-info-item">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 9l9-7 9 7v11a2 2 0 01-2 2H5a2 2 0 01-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/></svg>
                        <span><strong>Dirección:</strong> <?php echo esc_html($store_address); ?></span>
                    </div>
                    <div class="cb-store-info-item">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                        <span><strong>Horarios:</strong> <?php echo esc_html($store_hours); ?></span>
                    </div>
                </div>

                <div class="cb-store-actions">
                    <button type="button" class="cb-store-btn" onclick="copyStoreAddress('<?php echo esc_js($store_address); ?>')">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="9" y="9" width="13" height="13" rx="2" ry="2"/><path d="M5 15H4a2 2 0 01-2-2V4a2 2 0 012-2h9a2 2 0 012 2v1"/></svg>
                        <span id="cb-copy-text">Copiar Dirección</span>
                    </button>
                    <a href="https://www.google.com/maps/search/?api=1&query=<?php echo urlencode($store_maps_query); ?>" target="_blank" rel="noopener noreferrer" class="cb-store-btn">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polygon points="3 11 22 2 13 21 11 13 3 11"/></svg>
                        Abrir GPS
                    </a>
                </div>
            </div>

        </div>

        <!-- Fila Split 50/50: Fachada del Local + Google Maps -->
        <div class="cb-contact-card cb-location-split-card">
            <div class="cb-location-split-grid">
                <div class="cb-store-photo-pane">
                    <img src="https://koux.com.ar/wp-content/uploads/2026/10/LocalFrente-scaled.webp" alt="Local KOUX Fachada Oficial" loading="lazy" decoding="async">
                </div>
                <div class="cb-maps-container">
                    <iframe class="cb-maps-iframe" src="https://maps.google.com/maps?q=<?php echo urlencode($store_maps_query); ?>&t=&z=16&ie=UTF8&iwloc=&output=embed" loading="lazy" title="Mapa de Ubicación <?php echo esc_attr($store_name); ?>"></iframe>
                </div>
            </div>
        </div>



    </div>
</aside>

<!-- Botón Flotante Animado de Contacto & Local -->
<button type="button" id="cb-contact-float-btn" class="cb-contact-float-btn cb-float-btn--<?php echo esc_attr($contact_float_style); ?> cb-float-anim--<?php echo esc_attr($contact_btn_anim); ?> <?php echo $contact_btn_pos === 'left' ? 'pos-left' : ''; ?>" aria-label="Contacto y Ubicación del Local">
    <div class="cb-contact-float-icon-wrapper">
        <svg width="18" height="18" viewBox="0 0 512 512" fill="currentColor">
            <path d="M256.064 0C114.624 0 0 114.304 0 255.808c0 56.16 18.272 108.192 48.736 150.688L0 512l108.736-30.72C150.176 509.44 199.68 523.2 256.064 523.2c141.44 0 256-114.304 256-255.808S397.504 0 256.064 0zm128.32 372.928c-10.688 22.528-35.136 38.4-57.728 42.112-14.528 2.368-32.768 4.256-94.624-20.224-79.808-31.552-131.2-107.776-135.2-112.704-3.904-4.896-32.64-43.36-32.64-82.688 0-39.36 20.704-58.944 28.288-67.136 7.552-8.192 16.512-10.24 22.016-10.24 5.472 0 10.944.064 15.744.256 5.024.192 11.776-1.92 18.432 14.08 6.656 16 22.592 55.36 24.576 59.392 2.016 4.032 3.36 8.768 1.024 14.08-2.368 5.376-5.248 7.808-8.704 12.48-3.456 4.704-6.112 7.68-3.84 11.808 2.24 4.096 17.344 27.52 37.184 44.48 25.6 21.888 47.168 28.672 53.952 31.872 6.752 3.2 10.688 2.688 14.624-1.6 3.904-4.288 16.64-19.456 21.12-26.176 4.448-6.656 8.896-5.536 15.04-3.328 6.144 2.24 39.2 18.496 45.888 21.856 6.72 3.36 11.2 5.024 12.864 7.84 1.632 2.816 1.632 16.384-5.024 38.912z"/>
        </svg>
        <span class="cb-contact-float-badge"></span>
    </div>
    <span class="cb-contact-float-text"><?php echo esc_html($contact_float_text); ?></span>
</button>
<?php endif; ?>

<script data-cfasync="false">
/* JS Efecto Gravitacional para Píldoras del Menú (Prontera SPA) */
(function() {
    var nav = document.getElementById('cb-categories');
    if (!nav || !document.querySelector('#cb-header.cb-menu-hover-gravitational')) return;

    var pills = nav.querySelectorAll('.cb-cat-pill');
    nav.addEventListener('mousemove', function(e) {
        var mouseX = e.clientX;
        pills.forEach(function(pill) {
            var rect = pill.getBoundingClientRect();
            var pillCenter = rect.left + rect.width / 2;
            var dist = Math.abs(mouseX - pillCenter);
            var maxDist = 160;
            if (dist < maxDist) {
                var factor = 1 - (dist / maxDist);
                var scale = 1 + (factor * 0.28);
                pill.style.transform = 'scale(' + scale + ') translateY(' + (-factor * 3) + 'px)';
                pill.style.zIndex = Math.round(factor * 10) + 1;
            } else {
                pill.style.transform = 'scale(1) translateY(0)';
                pill.style.zIndex = '1';
            }
        });
    });

    nav.addEventListener('mouseleave', function() {
        pills.forEach(function(pill) {
            pill.style.transform = 'scale(1) translateY(0)';
            pill.style.zIndex = '1';
        });
    });
})();
</script>

<script>
/* Video + Slide (catálogo y ficha). Modo gallery_transition = video_slide.
   Tarjeta: foto -> a los 2 s video (queda) -> hover / mantener (táctil): vuelve la foto y
   pasa rápido por la galería -> al soltar vuelve al video.
   Ficha simple: foto -> a los 2 s video (queda) + soporte de hover/mantener para slide por galería;
   miniaturas permiten fijar fotos o volver al video.
   Robusto ante cambio de categoría, popstate (botón atrás), bfcache, pestaña oculta y cajones. */
(function () {
    'use strict';
    var REVEAL_MS = 2000, FIRST_STEP_MS = 280, STEP_MS = 550, HOLD_MS = 180;
    var conn = navigator.connection || {};
    var reduced = !!(window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches);
    var slowNet = !!(conn.saveData || /(^|-)2g$|3g/.test(conn.effectiveType || ''));
    var noVideo = reduced || slowNet;
    var canHover = !!(window.matchMedia && matchMedia('(hover: hover) and (pointer: fine)').matches);
    var MAX_ACTIVE = window.innerWidth < 768 ? 3 : 8;
    var ctls = new Set(), pvs = new Set(), active = new Set();
    var io = null, pvIo = null, pumpT = 0;

    function catalogCovered() {
        var hc = document.getElementById('cb-home-canvas');
        return !!document.querySelector('#cb-product-view.open, #cb-checkout-view.open, #cb-side-page.open') ||
               !!(hc && !hc.classList.contains('hidden'));
    }
    function pvOpen() {
        return !!document.querySelector('#cb-product-view.open') && !document.querySelector('#cb-checkout-view.open');
    }
    function idle(fn) { (window.requestIdleCallback || function (f) { return setTimeout(f, 200); })(fn); }

    function attachSources(v) {
        if (v.__cbSrc) return;
        v.__cbSrc = true;
        var w = v.getAttribute('data-src-webm'), m = v.getAttribute('data-src');
        function add(u, t) { var el = document.createElement('source'); el.src = u; el.type = t; v.appendChild(el); }
        if (w && v.canPlayType && v.canPlayType('video/webm; codecs="vp9"')) add(w, 'video/webm');
        if (m) add(m, 'video/mp4');
        v.load();
    }
    function resetVideo(v) {
        while (v.firstChild) v.removeChild(v.firstChild);
        v.__cbSrc = false;
        v.classList.remove('is-shown');
    }
    function safePlay(v, onFail) {
        try { var pr = v.play(); if (pr && pr.catch) pr.catch(onFail); } catch (e) { onFail(); }
    }
    function pump() {
        clearTimeout(pumpT);
        pumpT = setTimeout(function () {
            ctls.forEach(function (c) { if (c.visible && !active.has(c)) c.update(); });
        }, 60);
    }

    /* ───────────── Tarjetas del catálogo ───────────── */
    function Ctl(card) {
        var self = this;
        this.card = card;
        this.video = card.querySelector('video.cb-card__video');
        this.wrap = card.querySelector('.cb-card__image-wrap');
        this.extra = [];
        try { this.extra = JSON.parse(card.getAttribute('data-gallery') || '[]') || []; } catch (e) {}
        this.visible = false; this.browsing = false; this.shown = false; this.playing = false;
        this.revealReady = false; this.dead = false;
        this.timer = 0; this.holdT = 0; this.stepT = 0; this.firstT = 0; this.resetT = 0; this.skipClickUntil = 0;
        this.slider = null; this.idx = 0;
        card.classList.remove('cb-card--browsing');
        if (this.wrap) {
            this.wrap.querySelectorAll('.cb-card__slider').forEach(function (oldS) { oldS.remove(); });
            var prim = this.wrap.querySelector('.cb-card__image--primary');
            if (prim && prim.complete && prim.naturalWidth > 0) prim.classList.add('is-loaded');
        }
        if (this.video) {
            var v = this.video;
            resetVideo(v);
            v.addEventListener('playing', function () { self.playing = true; self.tryReveal(); });
            v.addEventListener('error', function (e) {
                if (e.target === v || e.target === v.lastElementChild) self.killVideo();
            }, true);
        }
    }
    Ctl.prototype.want = function () {
        return this.visible && !document.hidden && this.card.isConnected && !catalogCovered();
    };
    Ctl.prototype.buildSlider = function () {
        if (this.slider || !this.extra.length || !this.wrap) return;
        var prim = this.wrap.querySelector('.cb-card__image--primary');
        var s = document.createElement('div');
        s.className = 'cb-card__slider';
        s.setAttribute('aria-hidden', 'true');
        [prim ? (prim.currentSrc || prim.src) : ''].concat(this.extra).forEach(function (u) {
            if (!u) return;
            var im = new Image(); im.decoding = 'async'; im.alt = ''; im.src = u; s.appendChild(im);
        });
        var ref = this.video || prim;
        if (ref && ref.parentNode === this.wrap) this.wrap.insertBefore(s, ref.nextSibling); else this.wrap.appendChild(s);
        this.slider = s;
    };
    Ctl.prototype.startSteps = function () {
        var self = this, s = this.slider;
        if (!s || this.stepT || this.firstT || s.children.length < 2) return;
        clearTimeout(this.resetT);
        this.idx = 0;
        s.style.transform = 'translateX(0)';
        this.firstT = setTimeout(function () {
            self.firstT = 0;
            if (!self.browsing || !s.isConnected) return;
            self.idx = 1;
            s.style.transform = 'translateX(-100%)';
            self.stepT = setInterval(function () {
                self.idx = (self.idx + 1) % s.children.length;
                s.style.transform = 'translateX(-' + (self.idx * 100) + '%)';
            }, STEP_MS);
        }, FIRST_STEP_MS);
    };
    Ctl.prototype.stopSteps = function () {
        clearTimeout(this.firstT); this.firstT = 0;
        clearInterval(this.stepT); this.stepT = 0;
    };
    Ctl.prototype.resetSlider = function () {
        this.idx = 0;
        if (this.slider) this.slider.style.transform = 'translateX(0)';
    };
    Ctl.prototype.pauseVideo = function () {
        if (this.video) { try { this.video.pause(); } catch (e) {} }
        this.playing = false;
        if (active.delete(this)) pump();
    };
    Ctl.prototype.clearReveal = function () { clearTimeout(this.timer); this.timer = 0; this.revealReady = false; };
    Ctl.prototype.tryReveal = function () {
        if (!this.revealReady || !this.playing || this.browsing || this.dead || this.shown || !this.video) return;
        this.shown = true;
        try { this.video.currentTime = 0; } catch (e) {}
        this.video.classList.add('is-shown');
        var self = this;
        idle(function () { if (self.card.isConnected) self.buildSlider(); });
    };
    Ctl.prototype.suspend = function () {
        this.pauseVideo(); this.clearReveal(); this.stopSteps();
        clearTimeout(this.holdT);
        this.browsing = false;
        this.shown = false;
        if (this.video) this.video.classList.remove('is-shown');
        this.card.classList.remove('cb-card--browsing');
        this.resetSlider();
    };
    Ctl.prototype.killVideo = function () {
        var v = this.video;
        this.dead = true;
        this.pauseVideo(); this.clearReveal();
        if (v && v.parentNode) v.parentNode.removeChild(v);
        this.video = null;
    };
    Ctl.prototype.update = function () {
        var self = this, v = this.video;
        if (!this.want()) { this.suspend(); return; }
        if (this.browsing) {
            this.buildSlider();
            this.card.classList.add('cb-card--browsing');
            this.pauseVideo(); this.clearReveal();
            this.startSteps();
            return;
        }
        if (this.card.classList.contains('cb-card--browsing')) {
            this.card.classList.remove('cb-card--browsing');
            this.stopSteps();
            clearTimeout(this.resetT);
            this.resetT = setTimeout(function () { if (!self.browsing) self.resetSlider(); }, 260);
        }
        if (!v || this.dead || noVideo) {
            if (this.extra.length) idle(function () { if (self.card.isConnected) self.buildSlider(); });
            return;
        }
        if (!active.has(this) && active.size >= MAX_ACTIVE) return;
        attachSources(v);
        active.add(this);
        safePlay(v, function () { self.pauseVideo(); });
        if (this.shown) {
            v.classList.add('is-shown');
        } else if (!this.timer) {
            this.timer = setTimeout(function () { self.timer = 0; self.revealReady = true; self.tryReveal(); }, REVEAL_MS);
        }
    };
    Ctl.prototype.destroy = function () {
        if (io) { try { io.unobserve(this.card); } catch (e) {} }
        this.suspend();
        clearTimeout(this.resetT);
        ctls.delete(this); active.delete(this);
        this.card.__cbc = null;
    };
    function bindCard(c) {
        var card = c.card;
        if (canHover) {
            card.addEventListener('mouseenter', function () { c.browsing = true; c.update(); });
            card.addEventListener('mouseleave', function () { c.browsing = false; c.update(); });
        } else {
            var end = function () {
                clearTimeout(c.holdT);
                if (c.browsing) {
                    c.skipClickUntil = Date.now() + 450;
                    c.browsing = false;
                    c.update();
                }
            };
            card.addEventListener('touchstart', function () {
                clearTimeout(c.holdT);
                c.holdT = setTimeout(function () { c.browsing = true; c.update(); }, HOLD_MS);
            }, { passive: true });
            card.addEventListener('touchmove', end, { passive: true });
            card.addEventListener('touchend', end, { passive: true });
            card.addEventListener('touchcancel', end, { passive: true });
            card.addEventListener('contextmenu', function (e) { if (c.browsing) e.preventDefault(); });
            card.addEventListener('click', function (e) {
                if (Date.now() < c.skipClickUntil) { e.preventDefault(); e.stopPropagation(); }
            }, true);
        }
    }

    /* ───────────── Galería de la ficha de producto simple ───────────── */
    function Pv(gal) {
        var self = this;
        this.gal = gal;
        this.video = gal.querySelector('video.cb-pv-video');
        this.gallery = [];
        try { this.gallery = JSON.parse(gal.getAttribute('data-pv-gallery') || '[]') || []; } catch (e) {}
        this.visible = false; this.browsing = false; this.shown = false; this.picked = false;
        this.playing = false; this.revealReady = false; this.dead = !this.video;
        this.timer = 0; this.holdT = 0; this.firstT = 0; this.stepT = 0; this.resetT = 0; this.skipClickUntil = 0;
        this.slider = null; this.idx = 0;
        gal.classList.remove('cb-pv-browsing');
        if (this.video) {
            var v = this.video;
            resetVideo(v);
            v.addEventListener('playing', function () { self.playing = true; self.tryReveal(); });
            v.addEventListener('error', function (e) {
                if (e.target === v || e.target === v.lastElementChild) self.kill();
            }, true);
        }
        this.bindEvents();
    }
    Pv.prototype.want = function () { return this.visible && !document.hidden && this.gal.isConnected && pvOpen(); };
    Pv.prototype.pause = function () { if (this.video) { try { this.video.pause(); } catch (e) {} } this.playing = false; };
    Pv.prototype.clear = function () { clearTimeout(this.timer); this.timer = 0; this.revealReady = false; };
    Pv.prototype.buildSlider = function () {
        if (this.slider || this.gallery.length < 2) return;
        var s = document.createElement('div');
        s.className = 'cb-pv-slider';
        s.setAttribute('aria-hidden', 'true');
        this.gallery.forEach(function (u) {
            if (!u) return;
            var im = new Image(); im.decoding = 'async'; im.alt = ''; im.src = u; s.appendChild(im);
        });
        this.gal.appendChild(s);
        this.slider = s;
    };
    Pv.prototype.startSteps = function () {
        var self = this, s = this.slider;
        if (!s || this.stepT || this.firstT || s.children.length < 2) return;
        clearTimeout(this.resetT);
        this.idx = 0;
        s.style.transform = 'translateX(0)';
        this.firstT = setTimeout(function () {
            self.firstT = 0;
            if (!self.browsing || !s.isConnected) return;
            self.idx = 1;
            s.style.transform = 'translateX(-100%)';
            self.stepT = setInterval(function () {
                self.idx = (self.idx + 1) % s.children.length;
                s.style.transform = 'translateX(-' + (self.idx * 100) + '%)';
            }, STEP_MS);
        }, FIRST_STEP_MS);
    };
    Pv.prototype.stopSteps = function () {
        clearTimeout(this.firstT); this.firstT = 0;
        clearInterval(this.stepT); this.stepT = 0;
    };
    Pv.prototype.resetSlider = function () {
        this.idx = 0;
        if (this.slider) this.slider.style.transform = 'translateX(0)';
    };
    Pv.prototype.suspend = function () {
        this.pause(); this.clear(); this.stopSteps();
        clearTimeout(this.holdT);
        this.browsing = false;
        this.gal.classList.remove('cb-pv-browsing');
        this.resetSlider();
    };
    Pv.prototype.kill = function () {
        this.dead = true; this.pause(); this.clear();
        if (this.video && this.video.parentNode) this.video.parentNode.removeChild(this.video);
        this.video = null;
    };
    Pv.prototype.syncThumbs = function () {
        var root = this.gal.closest('#cb-pv-content') || document;
        root.querySelectorAll('.cb-pv-thumb-item').forEach(function (t) { t.classList.toggle('active', !!t.dataset.video); });
    };
    Pv.prototype.tryReveal = function () {
        if (!this.revealReady || !this.playing || this.browsing || this.shown || this.picked || this.dead || !this.video) return;
        this.shown = true;
        try { this.video.currentTime = 0; } catch (e) {}
        this.video.classList.add('is-shown');
        this.syncThumbs();
    };
    Pv.prototype.show = function (flag) {
        if (this.dead || !this.video) return;
        if (flag) {
            this.picked = false; this.shown = true;
            this.video.classList.add('is-shown');
            this.update();
        } else {
            this.picked = true; this.shown = false;
            this.video.classList.remove('is-shown');
            this.pause(); this.clear();
        }
    };
    Pv.prototype.update = function () {
        var self = this;
        if (!this.want()) { this.suspend(); return; }
        if (this.browsing && !this.picked && this.gallery.length > 1) {
            this.buildSlider();
            this.gal.classList.add('cb-pv-browsing');
            this.pause(); this.clear();
            this.startSteps();
            return;
        }
        if (this.gal.classList.contains('cb-pv-browsing')) {
            this.gal.classList.remove('cb-pv-browsing');
            this.stopSteps();
            clearTimeout(this.resetT);
            this.resetT = setTimeout(function () { if (!self.browsing) self.resetSlider(); }, 260);
        }
        if (noVideo || this.dead || !this.video) return;
        if (this.picked) return;
        attachSources(this.video);
        safePlay(this.video, function () { self.pause(); });
        if (this.shown) this.video.classList.add('is-shown');
        else if (!this.timer) this.timer = setTimeout(function () { self.timer = 0; self.revealReady = true; self.tryReveal(); }, REVEAL_MS);
    };
    Pv.prototype.bindEvents = function () {
        if (this.gallery.length < 2) return;
        var self = this, gal = this.gal;
        if (canHover) {
            gal.addEventListener('mouseenter', function () { self.browsing = true; self.update(); });
            gal.addEventListener('mouseleave', function () { self.browsing = false; self.update(); });
        } else {
            var end = function () {
                clearTimeout(self.holdT);
                if (self.browsing) {
                    self.skipClickUntil = Date.now() + 450;
                    self.browsing = false;
                    self.update();
                }
            };
            gal.addEventListener('touchstart', function () {
                clearTimeout(self.holdT);
                self.holdT = setTimeout(function () { self.browsing = true; self.update(); }, HOLD_MS);
            }, { passive: true });
            gal.addEventListener('touchmove', end, { passive: true });
            gal.addEventListener('touchend', end, { passive: true });
            gal.addEventListener('touchcancel', end, { passive: true });
            gal.addEventListener('contextmenu', function (e) { if (self.browsing) e.preventDefault(); });
            gal.addEventListener('click', function (e) {
                if (Date.now() < self.skipClickUntil) { e.preventDefault(); e.stopPropagation(); }
            }, true);
        }
    };

    /* ───────────── Escaneo / ciclo de vida ───────────── */
    function sweep() {
        ctls.forEach(function (c) { if (!c.card.isConnected) c.destroy(); });
        pvs.forEach(function (p) {
            if (!p.gal.isConnected) {
                p.suspend();
                if (pvIo) { try { pvIo.unobserve(p.gal); } catch (e) {} }
                pvs.delete(p);
            }
        });
    }
    function scan() {
        document.querySelectorAll('.cb-card--vs').forEach(function (card) {
            if (card.__cbc) return;
            var c = new Ctl(card);
            card.__cbc = c; ctls.add(c); bindCard(c);
            if (io) io.observe(card); else { c.killVideo(); c.visible = true; }
        });
        document.querySelectorAll('.cb-pv-gallery-main').forEach(function (gal) {
            if (gal.__cbp) return;
            if (!gal.querySelector('video.cb-pv-video') && !gal.getAttribute('data-pv-gallery')) return;
            var p = new Pv(gal);
            gal.__cbp = p; pvs.add(p);
            if (pvIo) pvIo.observe(gal); else { p.kill(); p.visible = true; }
        });
        sweep();
    }
    function refreshAll() {
        sweep();
        ctls.forEach(function (c) { c.update(); });
        pvs.forEach(function (p) { p.update(); });
    }

    if ('IntersectionObserver' in window) {
        io = new IntersectionObserver(function (entries) {
            entries.forEach(function (en) {
                var c = en.target.__cbc;
                if (!c) return;
                c.visible = en.isIntersecting;
                c.update();
            });
        }, { threshold: 0.5 });
        pvIo = new IntersectionObserver(function (entries) {
            entries.forEach(function (en) {
                var p = en.target.__cbp;
                if (!p) return;
                p.visible = en.isIntersecting;
                p.update();
            });
        }, { threshold: 0.3 });
    }

    window.CBVideo = {
        pvShow: function (root, flag) {
            (root || document).querySelectorAll('.cb-pv-gallery-main').forEach(function (g) { if (g.__cbp) g.__cbp.show(flag); });
        },
        refresh: function () { scan(); refreshAll(); }
    };

    document.addEventListener('visibilitychange', refreshAll);
    window.addEventListener('pagehide', function () {
        ctls.forEach(function (c) { c.suspend(); });
        pvs.forEach(function (p) { p.suspend(); });
    });
    window.addEventListener('pageshow', function (e) { if (e.persisted) setTimeout(function () { scan(); refreshAll(); }, 100); });
    window.addEventListener('popstate', function () { setTimeout(function () { scan(); refreshAll(); }, 300); });
    ['cb-product-view', 'cb-checkout-view', 'cb-side-page', 'cb-home-canvas'].forEach(function (id) {
        var el = document.getElementById(id);
        if (el && window.MutationObserver) new MutationObserver(refreshAll).observe(el, { attributes: true, attributeFilter: ['class'] });
    });
    if (window.MutationObserver) {
        var sched = 0;
        new MutationObserver(function () {
            if (sched) return;
            sched = requestAnimationFrame(function () { sched = 0; scan(); });
        }).observe(document.body, { childList: true, subtree: true });
    }
    scan();
})();
</script>

</body>
</html>
