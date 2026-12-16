<?php
/**
 * Prontera Theme Wizard — Asistente Guiado Paso a Paso y Gestor de Temas SPA.
 * 
 * Permite crear, nombrar, personalizar, guardar y aplicar temas completos para la SPA.
 */

if (!defined('ABSPATH')) { exit; }

class Prontera_Theme_Wizard {

    const THEMES_OPT_KEY = 'prontera_spa_saved_themes';
    const ACTIVE_THEME_KEY = 'prontera_spa_active_theme_id';

    public static function init() {
        // Hooks de acciones del admin si son necesarios
    }

    public static function get_builtin_themes() {
        return [
            'prontera_dark_glass' => [
                'id'          => 'prontera_dark_glass',
                'name'        => 'Prontera Dark Glass (Predeterminado)',
                'description' => 'Estilo futurista translúcido con acentos neón #00d4aa, fondo #0a0a0c, vidrio morfeado y glow sutil.',
                'author'      => 'Prontera System',
                'created_at'  => '2026-08-14 00:00:00',
                'is_builtin'  => true,
                'colors'      => ['bg' => '#0a0a0c', 'card' => '#141418', 'text' => '#ffffff', 'accent' => '#00d4aa'],
                'options'     => [
                    'catalogo_beta_design'                 => 'minimal',
                    'catalogo_beta_single_design'          => 'drawer',
                    'catalogo_beta_columns_desktop'        => 3,
                    'catalogo_beta_columns_mobile'         => 2,
                    'catalogo_beta_border_radius'          => 12,
                    'catalogo_beta_bg_color'               => '#0a0a0c',
                    'catalogo_beta_card_bg'                => '#141418',
                    'catalogo_beta_text_color'             => '#ffffff',
                    'catalogo_beta_accent_color'           => '#00d4aa',
                    'catalogo_beta_price_color'            => '#a8f0c6',
                    'catalogo_beta_font_family'            => 'Outfit',
                    'catalogo_beta_font_weight_title'      => '600',
                    'catalogo_beta_header_layout'          => 'left_logo',
                    'catalogo_beta_header_height_desktop'  => 140,
                    'catalogo_beta_header_height_mobile'   => 52,
                    'catalogo_beta_header_bg_static'       => 'linear-gradient(180deg, rgba(10, 10, 10, 0.85) 0%, rgba(10, 10, 10, 0.35) 70%, rgba(10, 10, 10, 0) 100%)',
                    'catalogo_beta_header_bg_scrolled'     => 'rgba(10, 10, 10, 0.88)',
                    'catalogo_beta_header_blur_static'     => 16,
                    'catalogo_beta_header_blur_scrolled'   => 20,
                    'catalogo_beta_header_font_family'      => 'Outfit',
                    'catalogo_beta_header_font_weight'      => '600',
                    'catalogo_beta_header_text_transform' => 'uppercase',
                    'catalogo_beta_header_letter_spacing'  => '0.05em',
                    'catalogo_beta_header_button_style_dt' => 'glass_morphism',
                    'catalogo_beta_header_btn_hover_effects'=> ['glow', 'zoom'],
                    'catalogo_beta_header_btn_active_effects'=> ['glow', 'underline'],
                    'catalogo_beta_text_animation'         => 'slide_fade',
                    'catalogo_beta_hover_effect'           => 'glow',
                    'catalogo_beta_gallery_transition'     => 'crossfade',
                    'catalogo_beta_show_scroll_arrow'      => 1,
                    'catalogo_beta_scroll_arrow_style'     => 'minimal',
                    'catalogo_beta_logo_glow_enabled'       => 1,
                    'catalogo_beta_logo_glow_color'         => '#00d4aa',
                    'catalogo_beta_logo_glow_intensity'     => 'medium',
                ]
            ],
            'editorial_luxury' => [
                'id'          => 'editorial_luxury',
                'name'        => 'Editorial Luxury & Bodas',
                'description' => 'Diseño refinado estilo revista con tonos champán #c9a84c, tipografía serif elegante y animaciones suaves.',
                'author'      => 'Prontera System',
                'created_at'  => '2026-08-14 00:00:00',
                'is_builtin'  => true,
                'colors'      => ['bg' => '#0d0d0f', 'card' => '#16161a', 'text' => '#f8fafc', 'accent' => '#c9a84c'],
                'options'     => [
                    'catalogo_beta_design'                 => 'editorial',
                    'catalogo_beta_single_design'          => 'immersive',
                    'catalogo_beta_columns_desktop'        => 3,
                    'catalogo_beta_columns_mobile'         => 1,
                    'catalogo_beta_border_radius'          => 6,
                    'catalogo_beta_bg_color'               => '#0d0d0f',
                    'catalogo_beta_card_bg'                => '#16161a',
                    'catalogo_beta_text_color'             => '#f8fafc',
                    'catalogo_beta_accent_color'           => '#c9a84c',
                    'catalogo_beta_price_color'            => '#ffd700',
                    'catalogo_beta_font_family'            => 'Cinzel',
                    'catalogo_beta_font_weight_title'      => '500',
                    'catalogo_beta_header_layout'          => 'center_logo_split',
                    'catalogo_beta_header_height_desktop'  => 160,
                    'catalogo_beta_header_height_mobile'   => 60,
                    'catalogo_beta_header_bg_static'       => 'linear-gradient(180deg, rgba(13, 13, 15, 0.95) 0%, rgba(13, 13, 15, 0.4) 100%)',
                    'catalogo_beta_header_bg_scrolled'     => 'rgba(13, 13, 15, 0.92)',
                    'catalogo_beta_header_blur_static'     => 12,
                    'catalogo_beta_header_blur_scrolled'   => 18,
                    'catalogo_beta_header_font_family'      => 'Cinzel',
                    'catalogo_beta_header_font_weight'      => '500',
                    'catalogo_beta_header_text_transform' => 'uppercase',
                    'catalogo_beta_header_letter_spacing'  => '0.15em',
                    'catalogo_beta_header_button_style_dt' => 'outline_accent',
                    'catalogo_beta_header_btn_hover_effects'=> ['underline', 'spacing'],
                    'catalogo_beta_header_btn_active_effects'=> ['underline', 'indicator_dot'],
                    'catalogo_beta_text_animation'         => 'blur_in',
                    'catalogo_beta_hover_effect'           => 'lift_shadow',
                    'catalogo_beta_gallery_transition'     => 'zoom',
                    'catalogo_beta_show_scroll_arrow'      => 1,
                    'catalogo_beta_scroll_arrow_style'     => 'chevron',
                    'catalogo_beta_logo_glow_enabled'       => 1,
                    'catalogo_beta_logo_glow_color'         => '#c9a84c',
                    'catalogo_beta_logo_glow_intensity'     => 'subtle',
                ]
            ],
            'cyber_neon' => [
                'id'          => 'cyber_neon',
                'name'        => 'Cyber Neon & High Contrast',
                'description' => 'Diseño futurista brutalista con acentos amarillo neón #eeee22, fuentes geométricas y bordes audaces.',
                'author'      => 'Prontera System',
                'created_at'  => '2026-08-14 00:00:00',
                'is_builtin'  => true,
                'colors'      => ['bg' => '#050508', 'card' => '#0f101d', 'text' => '#ffffff', 'accent' => '#eeee22'],
                'options'     => [
                    'catalogo_beta_design'                 => 'brutalist',
                    'catalogo_beta_single_design'          => 'drawer',
                    'catalogo_beta_columns_desktop'        => 4,
                    'catalogo_beta_columns_mobile'         => 2,
                    'catalogo_beta_border_radius'          => 2,
                    'catalogo_beta_bg_color'               => '#050508',
                    'catalogo_beta_card_bg'                => '#0f101d',
                    'catalogo_beta_text_color'             => '#ffffff',
                    'catalogo_beta_accent_color'           => '#eeee22',
                    'catalogo_beta_price_color'            => '#38bdf8',
                    'catalogo_beta_font_family'            => 'Space Grotesk',
                    'catalogo_beta_font_weight_title'      => '700',
                    'catalogo_beta_header_layout'          => 'double_header',
                    'catalogo_beta_header_height_desktop'  => 140,
                    'catalogo_beta_header_height_mobile'   => 54,
                    'catalogo_beta_header_bg_static'       => 'rgba(5, 5, 8, 0.95)',
                    'catalogo_beta_header_bg_scrolled'     => 'rgba(5, 5, 8, 0.98)',
                    'catalogo_beta_header_blur_static'     => 8,
                    'catalogo_beta_header_blur_scrolled'   => 16,
                    'catalogo_beta_header_font_family'      => 'Space Grotesk',
                    'catalogo_beta_header_font_weight'      => '700',
                    'catalogo_beta_header_text_transform' => 'uppercase',
                    'catalogo_beta_header_letter_spacing'  => '0.1em',
                    'catalogo_beta_header_button_style_dt' => 'modern_uppercase',
                    'catalogo_beta_header_btn_hover_effects'=> ['glow', 'pulse'],
                    'catalogo_beta_header_btn_active_effects'=> ['highlight', 'border_glow'],
                    'catalogo_beta_text_animation'         => 'mask_reveal',
                    'catalogo_beta_hover_effect'           => 'border_beam',
                    'catalogo_beta_gallery_transition'     => 'slide',
                    'catalogo_beta_show_scroll_arrow'      => 1,
                    'catalogo_beta_scroll_arrow_style'     => 'pill',
                    'catalogo_beta_logo_glow_enabled'       => 1,
                    'catalogo_beta_logo_glow_color'         => '#eeee22',
                    'catalogo_beta_logo_glow_intensity'     => 'intense',
                ]
            ],
            'minimal_organic' => [
                'id'          => 'minimal_organic',
                'name'        => '🌿 Minimal Organic & Clean',
                'description' => 'Estilo limpio y orgánico con paleta neutra, tipografía sans-serif suave y bordes hiper pulidos.',
                'author'      => 'Prontera System',
                'created_at'  => '2026-08-14 00:00:00',
                'is_builtin'  => true,
                'colors'      => ['bg' => '#121214', 'card' => '#1a1a1e', 'text' => '#f1f5f9', 'accent' => '#38bdf8'],
                'options'     => [
                    'catalogo_beta_design'                 => 'minimal',
                    'catalogo_beta_single_design'          => 'drawer',
                    'catalogo_beta_columns_desktop'        => 3,
                    'catalogo_beta_columns_mobile'         => 2,
                    'catalogo_beta_border_radius'          => 16,
                    'catalogo_beta_bg_color'               => '#121214',
                    'catalogo_beta_card_bg'                => '#1a1a1e',
                    'catalogo_beta_text_color'             => '#f1f5f9',
                    'catalogo_beta_accent_color'           => '#38bdf8',
                    'catalogo_beta_price_color'            => '#a8f0c6',
                    'catalogo_beta_font_family'            => 'DM Sans',
                    'catalogo_beta_font_weight_title'      => '600',
                    'catalogo_beta_header_layout'          => 'left_logo',
                    'catalogo_beta_header_height_desktop'  => 130,
                    'catalogo_beta_header_height_mobile'   => 48,
                    'catalogo_beta_header_bg_static'       => 'rgba(18, 18, 20, 0.85)',
                    'catalogo_beta_header_bg_scrolled'     => 'rgba(18, 18, 20, 0.92)',
                    'catalogo_beta_header_blur_static'     => 20,
                    'catalogo_beta_header_blur_scrolled'   => 24,
                    'catalogo_beta_header_font_family'      => 'DM Sans',
                    'catalogo_beta_header_font_weight'      => '600',
                    'catalogo_beta_header_text_transform' => 'none',
                    'catalogo_beta_header_letter_spacing'  => '0px',
                    'catalogo_beta_header_button_style_dt' => 'pill_solid',
                    'catalogo_beta_header_btn_hover_effects'=> ['zoom'],
                    'catalogo_beta_header_btn_active_effects'=> ['indicator_dot'],
                    'catalogo_beta_text_animation'         => 'slide_fade',
                    'catalogo_beta_hover_effect'           => 'scale_image',
                    'catalogo_beta_gallery_transition'     => 'crossfade',
                    'catalogo_beta_show_scroll_arrow'      => 1,
                    'catalogo_beta_scroll_arrow_style'     => 'minimal',
                    'catalogo_beta_logo_glow_enabled'       => 0,
                    'catalogo_beta_logo_glow_color'         => '#38bdf8',
                    'catalogo_beta_logo_glow_intensity'     => 'subtle',
                ]
            ],
            'prontera_gold_romance' => [
                'id'          => 'prontera_gold_romance',
                'name'        => '💍 Prontera Gold & Romance',
                'description' => 'Estilo romántico de bodas y alta costura con tonos champagne oro #d4af37, fondo cálido #0c0a09 y fuente Playfair Display.',
                'author'      => 'Prontera System',
                'created_at'  => '2026-08-14 00:00:00',
                'is_builtin'  => true,
                'colors'      => ['bg' => '#0c0a09', 'card' => '#181512', 'text' => '#fef3c7', 'accent' => '#d4af37'],
                'options'     => [
                    'catalogo_beta_design'                 => 'editorial',
                    'catalogo_beta_single_design'          => 'immersive',
                    'catalogo_beta_columns_desktop'        => 3,
                    'catalogo_beta_columns_mobile'         => 1,
                    'catalogo_beta_border_radius'          => 8,
                    'catalogo_beta_bg_color'               => '#0c0a09',
                    'catalogo_beta_card_bg'                => '#181512',
                    'catalogo_beta_text_color'             => '#fef3c7',
                    'catalogo_beta_accent_color'           => '#d4af37',
                    'catalogo_beta_price_color'            => '#f59e0b',
                    'catalogo_beta_font_family'            => 'Playfair Display',
                    'catalogo_beta_font_weight_title'      => '500',
                    'catalogo_beta_header_layout'          => 'center_logo_split',
                    'catalogo_beta_header_height_desktop'  => 150,
                    'catalogo_beta_header_height_mobile'   => 56,
                    'catalogo_beta_header_bg_static'       => 'rgba(12, 10, 9, 0.9)',
                    'catalogo_beta_header_bg_scrolled'     => 'rgba(12, 10, 9, 0.95)',
                    'catalogo_beta_header_blur_static'     => 14,
                    'catalogo_beta_header_blur_scrolled'   => 22,
                    'catalogo_beta_header_font_family'      => 'Playfair Display',
                    'catalogo_beta_header_font_weight'      => '500',
                    'catalogo_beta_header_text_transform' => 'none',
                    'catalogo_beta_header_letter_spacing'  => '0.08em',
                    'catalogo_beta_header_button_style_dt' => 'outline_accent',
                    'catalogo_beta_header_btn_hover_effects'=> ['underline', 'spacing'],
                    'catalogo_beta_header_btn_active_effects'=> ['underline', 'indicator_dot'],
                    'catalogo_beta_text_animation'         => 'blur_in',
                    'catalogo_beta_hover_effect'           => 'lift_shadow',
                    'catalogo_beta_gallery_transition'     => 'zoom',
                    'catalogo_beta_show_scroll_arrow'      => 1,
                    'catalogo_beta_scroll_arrow_style'     => 'chevron',
                    'catalogo_beta_logo_glow_enabled'       => 1,
                    'catalogo_beta_logo_glow_color'         => '#d4af37',
                    'catalogo_beta_logo_glow_intensity'     => 'subtle',
                ]
            ],
            'neon_arcade_80s' => [
                'id'          => 'neon_arcade_80s',
                'name'        => '👾 Neon Arcade 80s',
                'description' => 'Estilo retro gaming con acentos magenta #ff007f y cyan #00f0ff, fondo nocturno #080010 y bordes glowing.',
                'author'      => 'Prontera System',
                'created_at'  => '2026-08-14 00:00:00',
                'is_builtin'  => true,
                'colors'      => ['bg' => '#080010', 'card' => '#140024', 'text' => '#ffffff', 'accent' => '#ff007f'],
                'options'     => [
                    'catalogo_beta_design'                 => 'brutalist',
                    'catalogo_beta_single_design'          => 'drawer',
                    'catalogo_beta_columns_desktop'        => 4,
                    'catalogo_beta_columns_mobile'         => 2,
                    'catalogo_beta_border_radius'          => 4,
                    'catalogo_beta_bg_color'               => '#080010',
                    'catalogo_beta_card_bg'                => '#140024',
                    'catalogo_beta_text_color'             => '#ffffff',
                    'catalogo_beta_accent_color'           => '#ff007f',
                    'catalogo_beta_price_color'            => '#00f0ff',
                    'catalogo_beta_font_family'            => 'Space Grotesk',
                    'catalogo_beta_font_weight_title'      => '700',
                    'catalogo_beta_header_layout'          => 'left_logo',
                    'catalogo_beta_header_height_desktop'  => 136,
                    'catalogo_beta_header_height_mobile'   => 50,
                    'catalogo_beta_header_bg_static'       => 'rgba(8, 0, 16, 0.92)',
                    'catalogo_beta_header_bg_scrolled'     => 'rgba(8, 0, 16, 0.98)',
                    'catalogo_beta_header_blur_static'     => 10,
                    'catalogo_beta_header_blur_scrolled'   => 20,
                    'catalogo_beta_header_font_family'      => 'Space Grotesk',
                    'catalogo_beta_header_font_weight'      => '700',
                    'catalogo_beta_header_text_transform' => 'uppercase',
                    'catalogo_beta_header_letter_spacing'  => '0.12em',
                    'catalogo_beta_header_button_style_dt' => 'modern_uppercase',
                    'catalogo_beta_header_btn_hover_effects'=> ['glow', 'pulse'],
                    'catalogo_beta_header_btn_active_effects'=> ['highlight', 'border_glow'],
                    'catalogo_beta_text_animation'         => 'mask_reveal',
                    'catalogo_beta_hover_effect'           => 'border_beam',
                    'catalogo_beta_gallery_transition'     => 'slide',
                    'catalogo_beta_show_scroll_arrow'      => 1,
                    'catalogo_beta_scroll_arrow_style'     => 'pill',
                    'catalogo_beta_logo_glow_enabled'       => 1,
                    'catalogo_beta_logo_glow_color'         => '#ff007f',
                    'catalogo_beta_logo_glow_intensity'     => 'intense',
                ]
            ],
            'sunset_coral_rose' => [
                'id'          => 'sunset_coral_rose',
                'name'        => '🌸 Sunset Coral & Velvet Rose',
                'description' => 'Paleta romántica contemporánea en tonos coral atardecer #fb7185, fondo ciruela aterciopelado #140910 y tipografía Syne.',
                'author'      => 'Prontera System',
                'created_at'  => '2026-08-14 00:00:00',
                'is_builtin'  => true,
                'colors'      => ['bg' => '#140910', 'card' => '#200e1c', 'text' => '#ffe4e6', 'accent' => '#fb7185'],
                'options'     => [
                    'catalogo_beta_design'                 => 'minimal',
                    'catalogo_beta_single_design'          => 'drawer',
                    'catalogo_beta_columns_desktop'        => 3,
                    'catalogo_beta_columns_mobile'         => 2,
                    'catalogo_beta_border_radius'          => 14,
                    'catalogo_beta_bg_color'               => '#140910',
                    'catalogo_beta_card_bg'                => '#200e1c',
                    'catalogo_beta_text_color'             => '#ffe4e6',
                    'catalogo_beta_accent_color'           => '#fb7185',
                    'catalogo_beta_price_color'            => '#fda4af',
                    'catalogo_beta_font_family'            => 'Syne',
                    'catalogo_beta_font_weight_title'      => '600',
                    'catalogo_beta_header_layout'          => 'left_logo',
                    'catalogo_beta_header_height_desktop'  => 138,
                    'catalogo_beta_header_height_mobile'   => 52,
                    'catalogo_beta_header_bg_static'       => 'rgba(20, 9, 16, 0.88)',
                    'catalogo_beta_header_bg_scrolled'     => 'rgba(20, 9, 16, 0.95)',
                    'catalogo_beta_header_blur_static'     => 16,
                    'catalogo_beta_header_blur_scrolled'   => 22,
                    'catalogo_beta_header_font_family'      => 'Syne',
                    'catalogo_beta_header_font_weight'      => '600',
                    'catalogo_beta_header_text_transform' => 'none',
                    'catalogo_beta_header_letter_spacing'  => '0.04em',
                    'catalogo_beta_header_button_style_dt' => 'glass_morphism',
                    'catalogo_beta_header_btn_hover_effects'=> ['glow', 'zoom'],
                    'catalogo_beta_header_btn_active_effects'=> ['glow', 'indicator_dot'],
                    'catalogo_beta_text_animation'         => 'slide_fade',
                    'catalogo_beta_hover_effect'           => 'glow',
                    'catalogo_beta_gallery_transition'     => 'crossfade',
                    'catalogo_beta_show_scroll_arrow'      => 1,
                    'catalogo_beta_scroll_arrow_style'     => 'minimal',
                    'catalogo_beta_logo_glow_enabled'       => 1,
                    'catalogo_beta_logo_glow_color'         => '#fb7185',
                    'catalogo_beta_logo_glow_intensity'     => 'medium',
                ]
            ],
            'emerald_royalty' => [
                'id'          => 'emerald_royalty',
                'name'        => 'Emerald Royalty & Imperial Gold',
                'description' => 'Diseño suntuoso de alta joyería con verde esmeralda #10b981, oro imperial #fbbf24 y fondo profundo #03140c.',
                'author'      => 'Prontera System',
                'created_at'  => '2026-08-14 00:00:00',
                'is_builtin'  => true,
                'colors'      => ['bg' => '#03140c', 'card' => '#072418', 'text' => '#ecfdf5', 'accent' => '#10b981'],
                'options'     => [
                    'catalogo_beta_design'                 => 'editorial',
                    'catalogo_beta_single_design'          => 'immersive',
                    'catalogo_beta_columns_desktop'        => 3,
                    'catalogo_beta_columns_mobile'         => 1,
                    'catalogo_beta_border_radius'          => 8,
                    'catalogo_beta_bg_color'               => '#03140c',
                    'catalogo_beta_card_bg'                => '#072418',
                    'catalogo_beta_text_color'             => '#ecfdf5',
                    'catalogo_beta_accent_color'           => '#10b981',
                    'catalogo_beta_price_color'            => '#fbbf24',
                    'catalogo_beta_font_family'            => 'Cinzel',
                    'catalogo_beta_font_weight_title'      => '500',
                    'catalogo_beta_header_layout'          => 'center_logo_split',
                    'catalogo_beta_header_height_desktop'  => 155,
                    'catalogo_beta_header_height_mobile'   => 58,
                    'catalogo_beta_header_bg_static'       => 'rgba(3, 20, 12, 0.9)',
                    'catalogo_beta_header_bg_scrolled'     => 'rgba(3, 20, 12, 0.96)',
                    'catalogo_beta_header_blur_static'     => 14,
                    'catalogo_beta_header_blur_scrolled'   => 20,
                    'catalogo_beta_header_font_family'      => 'Cinzel',
                    'catalogo_beta_header_font_weight'      => '500',
                    'catalogo_beta_header_text_transform' => 'uppercase',
                    'catalogo_beta_header_letter_spacing'  => '0.12em',
                    'catalogo_beta_header_button_style_dt' => 'outline_accent',
                    'catalogo_beta_header_btn_hover_effects'=> ['underline', 'spacing'],
                    'catalogo_beta_header_btn_active_effects'=> ['underline', 'indicator_dot'],
                    'catalogo_beta_text_animation'         => 'blur_in',
                    'catalogo_beta_hover_effect'           => 'lift_shadow',
                    'catalogo_beta_gallery_transition'     => 'zoom',
                    'catalogo_beta_show_scroll_arrow'      => 1,
                    'catalogo_beta_scroll_arrow_style'     => 'chevron',
                    'catalogo_beta_logo_glow_enabled'       => 1,
                    'catalogo_beta_logo_glow_color'         => '#10b981',
                    'catalogo_beta_logo_glow_intensity'     => 'medium',
                ]
            ],
            'vintage_warm_mocha' => [
                'id'          => 'vintage_warm_mocha',
                'name'        => '☕ Vintage Warm Mocha & Coffee',
                'description' => 'Estilo cálido y artesanal en tonos café moka #d97706, crema tostado #fef3c7 y fondo espresso #120c08.',
                'author'      => 'Prontera System',
                'created_at'  => '2026-08-14 00:00:00',
                'is_builtin'  => true,
                'colors'      => ['bg' => '#120c08', 'card' => '#1c140e', 'text' => '#fef3c7', 'accent' => '#d97706'],
                'options'     => [
                    'catalogo_beta_design'                 => 'minimal',
                    'catalogo_beta_single_design'          => 'drawer',
                    'catalogo_beta_columns_desktop'        => 3,
                    'catalogo_beta_columns_mobile'         => 2,
                    'catalogo_beta_border_radius'          => 10,
                    'catalogo_beta_bg_color'               => '#120c08',
                    'catalogo_beta_card_bg'                => '#1c140e',
                    'catalogo_beta_text_color'             => '#fef3c7',
                    'catalogo_beta_accent_color'           => '#d97706',
                    'catalogo_beta_price_color'            => '#f59e0b',
                    'catalogo_beta_font_family'            => 'Outfit',
                    'catalogo_beta_font_weight_title'      => '600',
                    'catalogo_beta_header_layout'          => 'left_logo',
                    'catalogo_beta_header_height_desktop'  => 135,
                    'catalogo_beta_header_height_mobile'   => 50,
                    'catalogo_beta_header_bg_static'       => 'rgba(18, 12, 8, 0.9)',
                    'catalogo_beta_header_bg_scrolled'     => 'rgba(18, 12, 8, 0.96)',
                    'catalogo_beta_header_blur_static'     => 14,
                    'catalogo_beta_header_blur_scrolled'   => 20,
                    'catalogo_beta_header_font_family'      => 'Outfit',
                    'catalogo_beta_header_font_weight'      => '600',
                    'catalogo_beta_header_text_transform' => 'none',
                    'catalogo_beta_header_letter_spacing'  => '0.04em',
                    'catalogo_beta_header_button_style_dt' => 'pill_solid',
                    'catalogo_beta_header_btn_hover_effects'=> ['lift'],
                    'catalogo_beta_header_btn_active_effects'=> ['indicator_dot'],
                    'catalogo_beta_text_animation'         => 'slide_fade',
                    'catalogo_beta_hover_effect'           => 'lift_shadow',
                    'catalogo_beta_gallery_transition'     => 'crossfade',
                    'catalogo_beta_show_scroll_arrow'      => 1,
                    'catalogo_beta_scroll_arrow_style'     => 'minimal',
                    'catalogo_beta_logo_glow_enabled'       => 1,
                    'catalogo_beta_logo_glow_color'         => '#d97706',
                    'catalogo_beta_logo_glow_intensity'     => 'subtle',
                ]
            ],
            'ocean_azure_tech' => [
                'id'          => 'ocean_azure_tech',
                'name'        => '🌊 Deep Ocean & Electric Azure',
                'description' => 'Diseño moderno futurista en azul abisal #030c14, acentos azure eléctrico #0284c7 y cyan luminoso #38bdf8.',
                'author'      => 'Prontera System',
                'created_at'  => '2026-08-14 00:00:00',
                'is_builtin'  => true,
                'colors'      => ['bg' => '#030c14', 'card' => '#081726', 'text' => '#f0f9ff', 'accent' => '#0284c7'],
                'options'     => [
                    'catalogo_beta_design'                 => 'brutalist',
                    'catalogo_beta_single_design'          => 'drawer',
                    'catalogo_beta_columns_desktop'        => 4,
                    'catalogo_beta_columns_mobile'         => 2,
                    'catalogo_beta_border_radius'          => 6,
                    'catalogo_beta_bg_color'               => '#030c14',
                    'catalogo_beta_card_bg'                => '#081726',
                    'catalogo_beta_text_color'             => '#f0f9ff',
                    'catalogo_beta_accent_color'           => '#0284c7',
                    'catalogo_beta_price_color'            => '#38bdf8',
                    'catalogo_beta_font_family'            => 'Space Grotesk',
                    'catalogo_beta_font_weight_title'      => '700',
                    'catalogo_beta_header_layout'          => 'double_header',
                    'catalogo_beta_header_height_desktop'  => 142,
                    'catalogo_beta_header_height_mobile'   => 54,
                    'catalogo_beta_header_bg_static'       => 'rgba(3, 12, 20, 0.92)',
                    'catalogo_beta_header_bg_scrolled'     => 'rgba(3, 12, 20, 0.98)',
                    'catalogo_beta_header_blur_static'     => 12,
                    'catalogo_beta_header_blur_scrolled'   => 22,
                    'catalogo_beta_header_font_family'      => 'Space Grotesk',
                    'catalogo_beta_header_font_weight'      => '700',
                    'catalogo_beta_header_text_transform' => 'uppercase',
                    'catalogo_beta_header_letter_spacing'  => '0.1em',
                    'catalogo_beta_header_button_style_dt' => 'modern_uppercase',
                    'catalogo_beta_header_btn_hover_effects'=> ['glow', 'zoom'],
                    'catalogo_beta_header_btn_active_effects'=> ['highlight', 'border_glow'],
                    'catalogo_beta_text_animation'         => 'slide_fade',
                    'catalogo_beta_hover_effect'           => 'border_beam',
                    'catalogo_beta_gallery_transition'     => 'slide',
                    'catalogo_beta_show_scroll_arrow'      => 1,
                    'catalogo_beta_scroll_arrow_style'     => 'pill',
                    'catalogo_beta_logo_glow_enabled'       => 1,
                    'catalogo_beta_logo_glow_color'         => '#0284c7',
                    'catalogo_beta_logo_glow_intensity'     => 'intense',
                ]
            ],
        ];
    }

    public static function get_saved_themes() {
        $custom = get_option(self::THEMES_OPT_KEY, []);
        if (!is_array($custom)) $custom = [];
        return array_merge(self::get_builtin_themes(), $custom);
    }

    public static function save_theme($name, $description, $options, $id = null) {
        $name = sanitize_text_field($name);
        $description = sanitize_text_field($description);
        if (empty($name)) $name = 'Nuevo Tema Personalizado';

        if (empty($id)) {
            $id = 'theme_custom_' . time() . '_' . substr(md5(uniqid()), 0, 4);
        } else {
            $id = sanitize_key($id);
        }

        $custom = get_option(self::THEMES_OPT_KEY, []);
        if (!is_array($custom)) $custom = [];

        $colors = [
            'bg'     => $options['catalogo_beta_bg_color'] ?? '#0a0a0c',
            'card'   => $options['catalogo_beta_card_bg'] ?? '#141418',
            'text'   => $options['catalogo_beta_text_color'] ?? '#ffffff',
            'accent' => $options['catalogo_beta_accent_color'] ?? '#00d4aa',
        ];

        $custom[$id] = [
            'id'          => $id,
            'name'        => $name,
            'description' => $description,
            'author'      => 'Usuario Prontera',
            'created_at'  => date('Y-m-d H:i:s'),
            'is_builtin'  => false,
            'colors'      => $colors,
            'options'     => $options,
        ];

        update_option(self::THEMES_OPT_KEY, $custom);
        return $id;
    }

    public static function delete_theme($id) {
        $id = sanitize_key($id);
        $custom = get_option(self::THEMES_OPT_KEY, []);
        if (is_array($custom) && isset($custom[$id])) {
            unset($custom[$id]);
            update_option(self::THEMES_OPT_KEY, $custom);
            return true;
        }
        return false;
    }

    public static function render_admin_tab($spa_opts, $message = '', $status = '') {
        $saved_themes = self::get_saved_themes();
        $active_theme_id = get_option(self::ACTIVE_THEME_KEY, 'prontera_dark_glass');

        // Handle POST Actions
        if (!empty($_POST['prontera_theme_action']) && check_admin_referer('prontera_theme_wizard_nonce')) {
            $action = sanitize_key($_POST['prontera_theme_action']);

            if ($action === 'apply_theme') {
                $tid = sanitize_key($_POST['theme_id'] ?? '');
                if (self::apply_theme($tid)) {
                    $active_theme_id = $tid;
                    $spa_opts = Prontera_Plugin::get_spa_options();
                    $message = '¡Tema "' . esc_html($saved_themes[$tid]['name'] ?? $tid) . '" activado con éxito en toda la SPA!';
                    $status = 'success';
                }
            } elseif ($action === 'save_wizard_theme') {
                $name = sanitize_text_field($_POST['wizard_theme_name'] ?? '');
                $desc = sanitize_text_field($_POST['wizard_theme_desc'] ?? '');
                $editing_id = sanitize_key($_POST['wizard_editing_id'] ?? '');

                // Collect theme options from wizard POST
                $opts = [
                    'catalogo_beta_design'                 => sanitize_text_field($_POST['w_design'] ?? 'minimal'),
                    'catalogo_beta_single_design'          => sanitize_text_field($_POST['w_single_design'] ?? 'drawer'),
                    'catalogo_beta_columns_desktop'        => max(2, min(4, intval($_POST['w_cols_dt'] ?? 3))),
                    'catalogo_beta_columns_mobile'         => max(1, min(2, intval($_POST['w_cols_mb'] ?? 2))),
                    'catalogo_beta_border_radius'          => max(0, min(32, intval($_POST['w_radius'] ?? 12))),
                    'catalogo_beta_bg_color'               => sanitize_hex_color($_POST['w_bg_color'] ?? '#0a0a0c') ?: '#0a0a0c',
                    'catalogo_beta_card_bg'                => sanitize_hex_color($_POST['w_card_bg'] ?? '#141418') ?: '#141418',
                    'catalogo_beta_text_color'             => sanitize_hex_color($_POST['w_text_color'] ?? '#ffffff') ?: '#ffffff',
                    'catalogo_beta_accent_color'           => sanitize_hex_color($_POST['w_accent_color'] ?? '#00d4aa') ?: '#00d4aa',
                    'catalogo_beta_price_color'            => sanitize_hex_color($_POST['w_price_color'] ?? '#a8f0c6') ?: '#a8f0c6',
                    'catalogo_beta_font_family'            => sanitize_text_field($_POST['w_font'] ?? 'Outfit'),
                    'catalogo_beta_font_weight_title'      => sanitize_text_field($_POST['w_font_weight'] ?? '600'),
                    'catalogo_beta_header_layout'          => sanitize_text_field($_POST['w_h_layout'] ?? 'left_logo'),
                    'catalogo_beta_header_height_desktop'  => max(40, min(300, intval($_POST['w_h_height_dt'] ?? 140))),
                    'catalogo_beta_header_height_mobile'   => max(30, min(150, intval($_POST['w_h_height_mb'] ?? 52))),
                    'catalogo_beta_header_bg_static'       => sanitize_text_field($_POST['w_h_bg_static'] ?? 'rgba(10, 10, 10, 0.85)'),
                    'catalogo_beta_header_bg_scrolled'     => sanitize_text_field($_POST['w_h_bg_scrolled'] ?? 'rgba(10, 10, 10, 0.92)'),
                    'catalogo_beta_header_blur_static'     => max(0, min(50, intval($_POST['w_h_blur_st'] ?? 16))),
                    'catalogo_beta_header_blur_scrolled'   => max(0, min(50, intval($_POST['w_h_blur_sc'] ?? 20))),
                    'catalogo_beta_header_font_family'      => sanitize_text_field($_POST['w_h_font'] ?? 'Outfit'),
                    'catalogo_beta_header_font_weight'      => sanitize_text_field($_POST['w_h_weight'] ?? '600'),
                    'catalogo_beta_header_text_transform' => sanitize_text_field($_POST['w_h_transform'] ?? 'uppercase'),
                    'catalogo_beta_header_letter_spacing'  => sanitize_text_field($_POST['w_h_spacing'] ?? '0.05em'),
                    'catalogo_beta_header_button_style_dt' => sanitize_text_field($_POST['w_h_btn_style'] ?? 'glass_morphism'),
                    'catalogo_beta_header_btn_hover_effects'=> is_array($_POST['w_h_hover_eff'] ?? null) ? array_values($_POST['w_h_hover_eff']) : ['glow', 'zoom'],
                    'catalogo_beta_header_btn_active_effects'=> is_array($_POST['w_h_active_eff'] ?? null) ? array_values($_POST['w_h_active_eff']) : ['glow', 'underline'],
                    'catalogo_beta_text_animation'         => sanitize_text_field($_POST['w_text_anim'] ?? 'slide_fade'),
                    'catalogo_beta_hover_effect'           => sanitize_text_field($_POST['w_card_hover'] ?? 'glow'),
                    'catalogo_beta_gallery_transition'     => sanitize_text_field($_POST['w_gal_trans'] ?? 'crossfade'),
                    'catalogo_beta_show_scroll_arrow'      => !empty($_POST['w_show_arrow']) ? 1 : 0,
                    'catalogo_beta_scroll_arrow_style'     => sanitize_text_field($_POST['w_arrow_style'] ?? 'minimal'),
                    'catalogo_beta_logo_glow_enabled'       => !empty($_POST['w_glow_enable']) ? 1 : 0,
                    'catalogo_beta_logo_glow_color'         => sanitize_text_field($_POST['w_glow_color'] ?? '#00d4aa'),
                    'catalogo_beta_logo_glow_intensity'     => sanitize_text_field($_POST['w_glow_intensity'] ?? 'medium'),
                ];

                $saved_id = self::save_theme($name, $desc, $opts, $editing_id);
                $saved_themes = self::get_saved_themes();

                if (!empty($_POST['wizard_activate_immediately'])) {
                    self::apply_theme($saved_id);
                    $active_theme_id = $saved_id;
                    $spa_opts = Prontera_Plugin::get_spa_options();
                    $message = '¡Tema "' . esc_html($name) . '" guardado y activado de inmediato!';
                } else {
                    $message = '¡Tema "' . esc_html($name) . '" guardado exitosamente en tus presets!';
                }
                $status = 'success';
            } elseif ($action === 'delete_theme') {
                $tid = sanitize_key($_POST['theme_id'] ?? '');
                if (self::delete_theme($tid)) {
                    $saved_themes = self::get_saved_themes();
                    $message = 'Tema eliminado de tus presets.';
                    $status = 'success';
                }
            } elseif ($action === 'duplicate_theme') {
                $tid = sanitize_key($_POST['theme_id'] ?? '');
                if (isset($saved_themes[$tid])) {
                    $orig = $saved_themes[$tid];
                    $new_name = $orig['name'] . ' (Copia)';
                    $new_id = self::save_theme($new_name, $orig['description'], $orig['options']);
                    $saved_themes = self::get_saved_themes();
                    $message = '¡Tema duplicado como "' . esc_html($new_name) . '"!';
                    $status = 'success';
                }
            }
        }
        ?>

        <div class="koux-split-container">
            <div class="koux-controls-column" style="flex: 1; min-width: 100%;">
                <div class="card">
                    <div style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 16px; margin-bottom: 20px;">
                        <div>
                            <h2 style="margin: 0; display: flex; align-items: center; gap: 10px; font-size: 20px;">
                                <span></span> Creador de Temas & Presets Visuales
                            </h2>
                            <p style="color: #94a3b8; font-size: 13px; margin: 4px 0 0 0;">
                                Diseñá y guardá combinaciones completas de colores, fuentes, layouts de header y animaciones. Podés aplicar cualquier tema guardado con 1 clic.
                            </p>
                        </div>
                        <div>
                            <button type="button" onclick="openThemeWizard()" style="background: #2563eb; color: #fff; border: 1px solid #1d4ed8; border-radius: 6px; padding: 10px 20px; font-size: 14px; font-weight: 600; cursor: pointer; display: inline-flex; align-items: center; gap: 8px; box-shadow: 0 1px 2px rgba(0, 0, 0, 0.05); transition: background 0.15s;">
                                <span>🪄</span> Abrir Asistente Wizard (Paso a Paso)
                            </button>
                        </div>
                    </div>

                    <?php if (!empty($message)): ?>
                        <div style="background: <?php echo $status === 'success' ? 'rgba(37, 99, 235, 0.15)' : 'rgba(239, 68, 68, 0.15)'; ?>; border: 1px solid <?php echo $status === 'success' ? '#2563eb' : '#ef4444'; ?>; color: <?php echo $status === 'success' ? '#93c5fd' : '#f87171'; ?>; padding: 12px 16px; border-radius: 6px; margin-bottom: 20px; font-weight: 600;">
                            <?php echo esc_html($message); ?>
                        </div>
                    <?php endif; ?>

                    <!-- Grid de Temas Guardados -->
                    <div style="display: grid; grid-template-columns: repeat(auto-fill, minmax(320px, 1fr)); gap: 20px; margin-top: 24px;">
                        <?php foreach ($saved_themes as $tid => $theme): 
                            $is_active = ($tid === $active_theme_id);
                            $colors = $theme['colors'] ?? ['bg' => '#0a0a0c', 'card' => '#141418', 'text' => '#fff', 'accent' => '#00d4aa'];
                        ?>
                            <div style="background: #1f2937; border: 1px solid <?php echo $is_active ? '#2563eb' : '#374151'; ?>; border-radius: 8px; padding: 20px; position: relative; display: flex; flex-direction: column; justify-content: space-between;">
                                <?php if ($is_active): ?>
                                    <span style="position: absolute; top: -10px; right: 16px; background: #2563eb; color: #fff; padding: 2px 8px; border-radius: 4px; font-size: 10px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.5px;">
                                        Tema Activo
                                    </span>
                                <?php endif; ?>

                                <div>
                                    <h3 style="margin: 0 0 6px 0; color: #fff; font-size: 16px; font-weight: 600;">
                                        <?php echo esc_html($theme['name']); ?>
                                    </h3>
                                    <p style="color: #94a3b8; font-size: 12px; margin: 0 0 16px 0; line-height: 1.4;">
                                        <?php echo esc_html($theme['description'] ?? ''); ?>
                                    </p>

                                    <!-- Vista Previa Visual Mockup -->
                                    <?php
                                    $bg_clr     = $colors['bg'] ?? '#0a0a0c';
                                    $card_clr   = $colors['card'] ?? '#141418';
                                    $accent_clr = $colors['accent'] ?? '#00d4aa';
                                    $text_clr   = $colors['text'] ?? '#ffffff';
                                    $price_clr  = $theme['options']['catalogo_beta_price_color'] ?? $accent_clr;
                                    $font_fam   = $theme['options']['catalogo_beta_font_family'] ?? 'Outfit';
                                    $radius     = intval($theme['options']['catalogo_beta_border_radius'] ?? 10);
                                    ?>
                                    <div style="background: <?php echo esc_attr($bg_clr); ?>; border: 1px solid rgba(255,255,255,0.12); border-radius: 12px; padding: 12px; margin-bottom: 14px; box-shadow: inset 0 2px 10px rgba(0,0,0,0.6); position: relative; overflow: hidden;">
                                        <!-- Mini Header Mockup -->
                                        <div style="display: flex; align-items: center; justify-content: space-between; padding-bottom: 8px; margin-bottom: 10px; border-bottom: 1px solid rgba(255,255,255,0.08);">
                                            <div style="display: flex; align-items: center; gap: 6px;">
                                                <span style="display: inline-block; width: 8px; height: 8px; border-radius: 50%; background: <?php echo esc_attr($accent_clr); ?>;"></span>
                                                <span style="font-size: 11px; font-weight: 600; color: <?php echo esc_attr($accent_clr); ?>; letter-spacing: 0.5px; font-family: '<?php echo esc_attr($font_fam); ?>', sans-serif;">PRONTERA</span>
                                            </div>
                                            <div style="display: flex; gap: 4px;">
                                                <span style="background: <?php echo esc_attr($accent_clr); ?>22; color: <?php echo esc_attr($accent_clr); ?>; border: 1px solid <?php echo esc_attr($accent_clr); ?>66; border-radius: 4px; padding: 1px 6px; font-size: 8px; font-weight: 700;">INICIO</span>
                                                <span style="color: <?php echo esc_attr($text_clr); ?>99; padding: 1px 4px; font-size: 8px; font-weight: 600;">COLECCIÓN</span>
                                            </div>
                                        </div>

                                        <!-- Mini Product Card Mockup -->
                                        <div style="background: <?php echo esc_attr($card_clr); ?>; border-radius: <?php echo $radius; ?>px; border: 1px solid rgba(255,255,255,0.08); padding: 8px 10px; display: flex; gap: 10px; align-items: center; box-shadow: 0 4px 12px rgba(0,0,0,0.4);">
                                            <div style="width: 40px; height: 40px; border-radius: 6px; background: linear-gradient(135deg, <?php echo esc_attr($accent_clr); ?>33 0%, rgba(0,0,0,0.5) 100%); display: flex; align-items: center; justify-content: center; font-size: 18px; flex-shrink: 0; border: 1px solid <?php echo esc_attr($accent_clr); ?>33;">
                                                👗
                                            </div>
                                            <div style="flex: 1; min-width: 0;">
                                                <div style="font-size: 11px; font-weight: 700; color: <?php echo esc_attr($text_clr); ?>; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; margin-bottom: 2px; font-family: '<?php echo esc_attr($font_fam); ?>', sans-serif;">
                                                    Prenda Prontera
                                                </div>
                                                <div style="display: flex; align-items: center; justify-content: space-between; gap: 4px;">
                                                    <span style="font-size: 11px; font-weight: 600; color: <?php echo esc_attr($price_clr); ?>;">$89.900</span>
                                                    <span style="background: <?php echo esc_attr($accent_clr); ?>; color: #000; font-size: 8px; font-weight: 600; padding: 2px 7px; border-radius: 4px; letter-spacing: 0.3px;">+ ADD</span>
                                                </div>
                                            </div>
                                        </div>
                                    </div>

                                    <!-- Paleta de Colores Muestra -->
                                    <div style="display: flex; gap: 8px; margin-bottom: 16px; align-items: center; background: #111827; padding: 6px 10px; border-radius: 6px; border: 1px solid #374151;">
                                        <span style="font-size: 10px; color: #9ca3af; font-weight: 600; text-transform: uppercase; margin-right: 4px;">Colores:</span>
                                        <div style="width: 18px; height: 18px; border-radius: 50%; background: <?php echo esc_attr($colors['bg']); ?>; border: 1px solid rgba(255,255,255,0.4);" title="Fondo Principal: <?php echo esc_attr($colors['bg']); ?>"></div>
                                        <div style="width: 18px; height: 18px; border-radius: 50%; background: <?php echo esc_attr($colors['card']); ?>; border: 1px solid rgba(255,255,255,0.4);" title="Tarjetas: <?php echo esc_attr($colors['card']); ?>"></div>
                                        <div style="width: 18px; height: 18px; border-radius: 50%; background: <?php echo esc_attr($colors['accent']); ?>; border: 1px solid rgba(255,255,255,0.4);" title="Acento: <?php echo esc_attr($colors['accent']); ?>"></div>
                                        <div style="width: 18px; height: 18px; border-radius: 50%; background: <?php echo esc_attr($price_clr); ?>; border: 1px solid rgba(255,255,255,0.4);" title="Precios: <?php echo esc_attr($price_clr); ?>"></div>
                                        <div style="width: 18px; height: 18px; border-radius: 50%; background: <?php echo esc_attr($colors['text']); ?>; border: 1px solid rgba(255,255,255,0.4);" title="Texto: <?php echo esc_attr($colors['text']); ?>"></div>
                                    </div>
                                </div>

                                <div style="display: flex; gap: 8px; flex-wrap: wrap; margin-top: 12px; padding-top: 12px; border-top: 1px solid rgba(255,255,255,0.06);">
                                    <?php if (!$is_active): ?>
                                        <form method="post" action="?page=prontera-spa&tab=themewizard" style="margin: 0; flex: 1;">
                                            <?php wp_nonce_field('prontera_theme_wizard_nonce'); ?>
                                            <input type="hidden" name="prontera_theme_action" value="apply_theme">
                                            <input type="hidden" name="theme_id" value="<?php echo esc_attr($tid); ?>">
                                            <button type="submit" style="width: 100%; background: #00d4aa; color: #000; border: none; border-radius: 8px; padding: 8px 12px; font-size: 12px; font-weight: 600; cursor: pointer;">
                                                Activar Tema
                                            </button>
                                        </form>
                                    <?php else: ?>
                                        <button type="button" disabled style="flex: 1; background: rgba(0,212,170,0.15); color: #00d4aa; border: 1px solid #00d4aa; border-radius: 8px; padding: 8px 12px; font-size: 12px; font-weight: 600;">
                                            ✓ En Uso Activo
                                        </button>
                                    <?php endif; ?>

                                    <button type="button" onclick="openThemeWizard('<?php echo esc_js($tid); ?>')" style="background: rgba(168, 85, 247, 0.2); color: #c084fc; border: 1px solid #a855f7; border-radius: 8px; padding: 8px 10px; font-size: 12px; font-weight: 700; cursor: pointer;" title="Editar o personalizar en el Wizard">
                                        ✏Editar
                                    </button>

                                    <form method="post" action="?page=prontera-spa&tab=themewizard" style="margin: 0;">
                                        <?php wp_nonce_field('prontera_theme_wizard_nonce'); ?>
                                        <input type="hidden" name="prontera_theme_action" value="duplicate_theme">
                                        <input type="hidden" name="theme_id" value="<?php echo esc_attr($tid); ?>">
                                        <button type="submit" style="background: #1e293b; color: #cbd5e1; border: 1px solid rgba(255,255,255,0.1); border-radius: 8px; padding: 8px 10px; font-size: 12px; font-weight: 600; cursor: pointer;" title="Duplicar como editable">
                                            📋 Clonar
                                        </button>
                                    </form>

                                    <?php if (empty($theme['is_builtin'])): ?>
                                        <form method="post" action="?page=prontera-spa&tab=themewizard" style="margin: 0;" onsubmit="return confirm('¿Eliminar este tema personalizado?');">
                                            <?php wp_nonce_field('prontera_theme_wizard_nonce'); ?>
                                            <input type="hidden" name="prontera_theme_action" value="delete_theme">
                                            <input type="hidden" name="theme_id" value="<?php echo esc_attr($tid); ?>">
                                            <button type="submit" style="background: rgba(239,68,68,0.15); color: #f87171; border: 1px solid rgba(239,68,68,0.3); border-radius: 8px; padding: 8px 10px; font-size: 12px; cursor: pointer;">
                                                🗑</button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        </div>

        <!-- Modal Interactivo del Wizard Paso a Paso con Selectores Visuales 1.5 -->
        <style>
        /* ─── Prontera Theme Wizard Visual Radio Cards & Mockups ─── */
        .tw-vgrid {
            display: grid;
            gap: 12px;
            margin-bottom: 16px;
        }
        .tw-vgrid-2 { grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); }
        .tw-vgrid-3 { grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); }
        .tw-vgrid-4 { grid-template-columns: repeat(auto-fit, minmax(140px, 1fr)); }

        .tw-vcard {
            background: #14162a;
            border: 2px solid rgba(255, 255, 255, 0.08);
            border-radius: 12px;
            padding: 12px;
            cursor: pointer;
            transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease, opacity 0.15s ease;
            position: relative;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            user-select: none;
        }
        .tw-vcard:hover {
            border-color: rgba(168, 85, 247, 0.5);
            background: #374151;
            transform: translateY(-2px);
            box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.3);
        }
        .tw-vcard.selected,
        .tw-vcard:has(input[type="radio"]:checked) {
            border-color: #2563eb;
            background: rgba(37, 99, 235, 0.1);
        }
        .tw-vcard input[type="radio"],
        .tw-vcard input[type="checkbox"] {
            position: absolute;
            opacity: 0;
            pointer-events: none;
        }
        .tw-vcard-indicator {
            position: absolute;
            top: 8px;
            right: 8px;
            width: 18px;
            height: 18px;
            border-radius: 4px;
            border: 1px solid #4b5563;
            background: #111827;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 10px;
            font-weight: 700;
            color: transparent;
            transition: background-color 0.2s ease, border-color 0.2s ease, color 0.2s ease, opacity 0.2s ease;
            z-index: 2;
        }
        .tw-vcard.selected .tw-vcard-indicator,
        .tw-vcard:has(input[type="radio"]:checked) .tw-vcard-indicator,
        .tw-vcard:has(input[type="checkbox"]:checked) .tw-vcard-indicator {
            border-color: #2563eb;
            background: #2563eb;
            color: #fff;
        }

        .tw-vcard-mockup {
            background: #080912;
            border: 1px solid rgba(255, 255, 255, 0.08);
            border-radius: 8px;
            padding: 8px;
            margin-bottom: 10px;
            min-height: 52px;
            display: flex;
            align-items: center;
            justify-content: center;
            overflow: hidden;
            position: relative;
        }
        .tw-vcard-title {
            font-size: 12px;
            font-weight: 700;
            color: #fff;
            margin-bottom: 2px;
            display: flex;
            align-items: center;
            gap: 6px;
        }
        .tw-vcard-desc {
            font-size: 10px;
            color: #94a3b8;
            line-height: 1.3;
        }

        /* Preset mini card */
        .tw-preset-pill {
            background: #1f2937;
            border: 1px solid #374151;
            border-radius: 6px;
            padding: 8px 10px;
            cursor: pointer;
            transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease, transform 0.15s ease;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
        }
        .tw-preset-pill:hover {
            border-color: #2563eb;
            background: #374151;
        }
        </style>

        <div id="theme-wizard-modal" style="display: none; position: fixed; top: 0; left: 0; width: 100vw; height: 100vh; background: rgba(17, 24, 39, 0.8); z-index: 999999; overflow-y: auto; padding: 24px 16px;">
            <div style="max-width: 920px; margin: 0 auto; background: #1f2937; border: 1px solid #374151; border-radius: 8px; padding: 28px; box-shadow: 0 20px 25px -5px rgba(0,0,0,0.5); color: #f9fafb; position: relative;">
                
                <button type="button" onclick="closeThemeWizard()" style="position: absolute; top: 20px; right: 20px; background: #374151; color: #9ca3af; border: none; border-radius: 6px; width: 32px; height: 32px; font-size: 16px; cursor: pointer; transition: background 0.15s;">
                    ✕
                </button>

                <!-- Wizard Header & Indicator -->
                <div style="text-align: center; margin-bottom: 24px;">
                    <span style="background: #374151; color: #93c5fd; border: 1px solid #4b5563; padding: 4px 12px; border-radius: 4px; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.5px;">
                        🪄 Asistente Guiado de Temas (Selectores Visuales)
                    </span>
                    <h2 style="margin: 10px 0 6px 0; font-size: 22px; color: #f9fafb; font-weight: 700;">
                        Construí tu propio Tema Personalizado
                    </h2>
                    <p style="color: #9ca3af; font-size: 13px; margin: 0;">
                        Seleccioná visualmente cada componente antes de aplicarlo.
                    </p>
                </div>

                <!-- Wizard Progress Bar -->
                <div style="display: flex; gap: 8px; margin-bottom: 26px; position: relative;">
                    <div class="tw-step-indicator active" data-step="1" onclick="jumpToWizardStep(1)" style="flex: 1; padding: 10px 6px; background: #2563eb; border: 1px solid #1d4ed8; border-radius: 6px; text-align: center; font-size: 11px; font-weight: 600; color: #fff; cursor: pointer;">
                        1. 🏷Identidad
                    </div>
                    <div class="tw-step-indicator" data-step="2" onclick="jumpToWizardStep(2)" style="flex: 1; padding: 10px 6px; background: #111827; border: 1px solid #374151; border-radius: 6px; text-align: center; font-size: 11px; font-weight: 500; color: #9ca3af; cursor: pointer;">
                        2. 🏷Header
                    </div>
                    <div class="tw-step-indicator" data-step="3" onclick="jumpToWizardStep(3)" style="flex: 1; padding: 10px 6px; background: #111827; border: 1px solid #374151; border-radius: 6px; text-align: center; font-size: 11px; font-weight: 500; color: #9ca3af; cursor: pointer;">
                        3. 📐 Cuerpo & Grid
                    </div>
                    <div class="tw-step-indicator" data-step="4" onclick="jumpToWizardStep(4)" style="flex: 1; padding: 10px 6px; background: #111827; border: 1px solid #374151; border-radius: 6px; text-align: center; font-size: 11px; font-weight: 500; color: #9ca3af; cursor: pointer;">
                        4. Efectos
                    </div>
                    <div class="tw-step-indicator" data-step="5" onclick="jumpToWizardStep(5)" style="flex: 1; padding: 10px 6px; background: #111827; border: 1px solid #374151; border-radius: 6px; text-align: center; font-size: 11px; font-weight: 500; color: #9ca3af; cursor: pointer;">
                        5. Guardar
                    </div>
                </div>

                <form method="post" action="?page=prontera-spa&tab=themewizard" id="theme-wizard-form">
                    <?php wp_nonce_field('prontera_theme_wizard_nonce'); ?>
                    <input type="hidden" name="prontera_theme_action" value="save_wizard_theme">
                    <input type="hidden" name="wizard_editing_id" value="">

                    <!-- PASO 1: Identidad -->
                    <div class="tw-step-panel" data-step="1" style="display: block;">
                        <h3 style="color: #a855f7; margin-top: 0; font-size: 16px; margin-bottom: 16px; display: flex; align-items: center; gap: 8px;">
                            <span>🏷</span> Paso 1: Nombre, Identidad & Plantilla Base
                        </h3>
                        
                        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 16px; margin-bottom: 20px;">
                            <div>
                                <label style="display: block; font-size: 12px; font-weight: 700; color: #cbd5e1; margin-bottom: 6px;">Nombre del Tema (*)</label>
                                <input type="text" name="wizard_theme_name" placeholder="Ej: Bodas Gold Minimal 2026" required style="width: 100%; background: #14162a; border: 1px solid rgba(255,255,255,0.15); color: #fff; padding: 10px 14px; border-radius: 8px; font-size: 14px; font-weight: 600;">
                            </div>
                            <div>
                                <label style="display: block; font-size: 12px; font-weight: 700; color: #cbd5e1; margin-bottom: 6px;">Descripción Corta</label>
                                <input type="text" name="wizard_theme_desc" placeholder="Ej: Tonos champagne y tipografía refinada para bodas." style="width: 100%; background: #14162a; border: 1px solid rgba(255,255,255,0.15); color: #fff; padding: 10px 14px; border-radius: 8px; font-size: 13px;">
                            </div>
                        </div>

                        <!-- Selector Visual de Plantillas Preset -->
                        <div style="background: #14162a; padding: 16px; border-radius: 14px; border: 1px solid rgba(255,255,255,0.08);">
                            <label style="display: block; font-size: 12px; font-weight: 700; color: #00d4aa; text-transform: uppercase; margin-bottom: 4px;">Selector Rápido de Plantillas Preset (1 Clic)</label>
                            <p style="color: #94a3b8; font-size: 11px; margin: 0 0 14px 0;">Elegí una plantilla base para precargar instantáneamente todos los colores, tipografías y efectos:</p>
                            
                            <div style="display: grid; grid-template-columns: repeat(auto-fill, minmax(200px, 1fr)); gap: 10px; max-height: 220px; overflow-y: auto; padding-right: 4px;">
                                <?php foreach (self::get_saved_themes() as $bt_id => $bt): 
                                    $clrs = $bt['colors'] ?? ['bg' => '#0a0a0c', 'accent' => '#00d4aa'];
                                ?>
                                    <div class="tw-preset-pill" onclick="loadPresetIntoWizard('<?php echo esc_js($bt_id); ?>', false)">
                                        <div style="min-width: 0;">
                                            <div style="font-size: 11px; font-weight: 700; color: #fff; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;"><?php echo esc_html($bt['name']); ?></div>
                                            <div style="font-size: 9px; color: #94a3b8;"><?php echo esc_html($bt['options']['catalogo_beta_font_family'] ?? 'Outfit'); ?></div>
                                        </div>
                                        <div style="display: flex; gap: 3px; flex-shrink: 0;">
                                            <span style="width: 10px; height: 10px; border-radius: 50%; background: <?php echo esc_attr($clrs['bg']); ?>; border: 1px solid rgba(255,255,255,0.3);"></span>
                                            <span style="width: 10px; height: 10px; border-radius: 50%; background: <?php echo esc_attr($clrs['accent']); ?>; border: 1px solid rgba(255,255,255,0.3);"></span>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>

                    <!-- PASO 2: Header & Menú -->
                    <div class="tw-step-panel" data-step="2" style="display: none;">
                        <h3 style="color: #a855f7; margin-top: 0; font-size: 16px; margin-bottom: 16px; display: flex; align-items: center; gap: 8px;">
                            <span>🏷</span> Paso 2: Cabecera, Navegación & Header (Selectores Visuales)
                        </h3>

                        <!-- Header Layout Visual Radio Cards -->
                        <label style="display: block; font-size: 11px; font-weight: 700; color: #94a3b8; text-transform: uppercase; margin-bottom: 8px;">Disposición de Layout (Header):</label>
                        <div class="tw-vgrid tw-vgrid-2">
                            <!-- Left Logo -->
                            <label class="tw-vcard selected" onclick="selectTwVCard(this)">
                                <input type="radio" name="w_h_layout" value="left_logo" checked>
                                <span class="tw-vcard-indicator">✓</span>
                                <div class="tw-vcard-mockup" style="justify-content: space-between; padding: 8px 12px;">
                                    <span style="font-size: 9px; font-weight: 600; color: #00d4aa; display: flex; align-items: center; gap: 4px;"><span style="width: 5px; height: 5px; border-radius: 50%; background: #00d4aa;"></span> LOGO</span>
                                    <span style="display: flex; gap: 4px;">
                                        <span style="background: rgba(0,212,170,0.2); color: #00d4aa; padding: 2px 5px; border-radius: 3px; font-size: 7px; font-weight: 700;">INICIO</span>
                                        <span style="color: #888; padding: 2px 4px; font-size: 7px;">CATÁLOGO</span>
                                    </span>
                                </div>
                                <div class="tw-vcard-title">Logo Izquierda | Menú Derecha</div>
                                <div class="tw-vcard-desc">Disposición clásica y elegante más utilizada en e-commerce.</div>
                            </label>

                            <!-- Center Logo Split -->
                            <label class="tw-vcard" onclick="selectTwVCard(this)">
                                <input type="radio" name="w_h_layout" value="center_logo_split">
                                <span class="tw-vcard-indicator">✓</span>
                                <div class="tw-vcard-mockup" style="justify-content: space-between; padding: 8px 10px;">
                                    <span style="color: #888; font-size: 7px;">INICIO</span>
                                    <span style="font-size: 9px; font-weight: 600; color: #00d4aa; display: flex; align-items: center; gap: 4px;"><span style="width: 5px; height: 5px; border-radius: 50%; background: #00d4aa;"></span> LOGO</span>
                                    <span style="color: #888; font-size: 7px;">CATÁLOGO</span>
                                </div>
                                <div class="tw-vcard-title">Logo Centro | Menú Dividido</div>
                                <div class="tw-vcard-desc">Alta costura y bodas con logo centrado en el medio del menú.</div>
                            </label>

                            <!-- Double Header -->
                            <label class="tw-vcard" onclick="selectTwVCard(this)">
                                <input type="radio" name="w_h_layout" value="double_header">
                                <span class="tw-vcard-indicator">✓</span>
                                <div class="tw-vcard-mockup" style="flex-direction: column; gap: 4px; padding: 6px 10px;">
                                    <div style="width: 100%; background: rgba(0,212,170,0.15); color: #00d4aa; text-align: center; font-size: 6px; font-weight: 600; border-radius: 2px; padding: 1px 0;">ENVÍOS A TODO EL PAÍS</div>
                                    <div style="width: 100%; display: flex; justify-content: space-between; align-items: center;">
                                        <span style="font-size: 8px; font-weight: 600; color: #fff;">LOGO</span>
                                        <span style="font-size: 7px; color: #00d4aa;">MENÚ ⋯</span>
                                    </div>
                                </div>
                                <div class="tw-vcard-title">Double Header (Top Bar)</div>
                                <div class="tw-vcard-desc">Franja superior de anuncios y cabecera principal debajo.</div>
                            </label>

                            <!-- Right Logo -->
                            <label class="tw-vcard" onclick="selectTwVCard(this)">
                                <input type="radio" name="w_h_layout" value="right_logo">
                                <span class="tw-vcard-indicator">✓</span>
                                <div class="tw-vcard-mockup" style="justify-content: space-between; padding: 8px 12px;">
                                    <span style="display: flex; gap: 4px;">
                                        <span style="background: rgba(0,212,170,0.2); color: #00d4aa; padding: 2px 5px; border-radius: 3px; font-size: 7px; font-weight: 700;">INICIO</span>
                                        <span style="color: #888; padding: 2px 4px; font-size: 7px;">CATÁLOGO</span>
                                    </span>
                                    <span style="font-size: 9px; font-weight: 600; color: #00d4aa;">LOGO ●</span>
                                </div>
                                <div class="tw-vcard-title">Logo Derecha | Menú Izquierda</div>
                                <div class="tw-vcard-desc">Estilo vanguardista e inverso moderno.</div>
                            </label>
                        </div>

                        <!-- Estilo de Botones del Header (Visual Cards) -->
                        <label style="display: block; font-size: 11px; font-weight: 700; color: #94a3b8; text-transform: uppercase; margin-bottom: 8px;">Estilo de Botones del Header:</label>
                        <div class="tw-vgrid tw-vgrid-3">
                            <label class="tw-vcard selected" onclick="selectTwVCard(this)">
                                <input type="radio" name="w_h_btn_style" value="glass_morphism" checked>
                                <span class="tw-vcard-indicator">✓</span>
                                <div class="tw-vcard-mockup">
                                    <span style="background: #374151; border: 1px solid #4b5563; border-radius: 6px; padding: 4px 10px; font-size: 9px; color: #f9fafb; font-weight: 600;">Glassmorphism</span>
                                </div>
                                <div class="tw-vcard-title">Glassmorphism</div>
                                <div class="tw-vcard-desc">Translúcido y moderno.</div>
                            </label>

                            <label class="tw-vcard" onclick="selectTwVCard(this)">
                                <input type="radio" name="w_h_btn_style" value="outline_accent">
                                <span class="tw-vcard-indicator">✓</span>
                                <div class="tw-vcard-mockup">
                                    <span style="border: 1px solid #2563eb; color: #93c5fd; border-radius: 6px; padding: 4px 10px; font-size: 9px; font-weight: 700;">Outline Acento</span>
                                </div>
                                <div class="tw-vcard-title">Borde Neón</div>
                                <div class="tw-vcard-desc">Contorno fino y brillante.</div>
                            </label>

                            <label class="tw-vcard" onclick="selectTwVCard(this)">
                                <input type="radio" name="w_h_btn_style" value="pill_solid">
                                <span class="tw-vcard-indicator">✓</span>
                                <div class="tw-vcard-mockup">
                                    <span style="background: #00d4aa; color: #000; border-radius: 20px; padding: 4px 12px; font-size: 9px; font-weight: 600;">Píldora Sólida</span>
                                </div>
                                <div class="tw-vcard-title">Píldora Sólida</div>
                                <div class="tw-vcard-desc">Botón redondeado con color pleno.</div>
                            </label>

                            <label class="tw-vcard" onclick="selectTwVCard(this)">
                                <input type="radio" name="w_h_btn_style" value="modern_uppercase">
                                <span class="tw-vcard-indicator">✓</span>
                                <div class="tw-vcard-mockup">
                                    <span style="color: #fff; letter-spacing: 2px; font-size: 8px; font-weight: 600;">MAYÚSCULAS</span>
                                </div>
                                <div class="tw-vcard-title">Mayúsculas Tech</div>
                                <div class="tw-vcard-desc">Tracking amplio minimalista.</div>
                            </label>

                            <label class="tw-vcard" onclick="selectTwVCard(this)">
                                <input type="radio" name="w_h_btn_style" value="minimal">
                                <span class="tw-vcard-indicator">✓</span>
                                <div class="tw-vcard-mockup">
                                    <span style="color: #cbd5e1; font-size: 9px; font-weight: 600; display: flex; align-items: center; gap: 4px;"><span style="width: 4px; height: 4px; border-radius: 50%; background: #00d4aa;"></span> Minimal</span>
                                </div>
                                <div class="tw-vcard-title">Minimal Limpio</div>
                                <div class="tw-vcard-desc">Texto con punto indicador.</div>
                            </label>
                        </div>

                        <!-- Selector Visual de Tipografía -->
                        <label style="display: block; font-size: 11px; font-weight: 700; color: #94a3b8; text-transform: uppercase; margin-bottom: 8px;">Tipografía del Header & General:</label>
                        <div class="tw-vgrid tw-vgrid-4">
                            <?php
                            $fonts = [
                                'Outfit'          => ['name' => 'Outfit', 'sub' => 'Moderna Sans', 'font' => 'Outfit, sans-serif'],
                                'Inter'           => ['name' => 'Inter', 'sub' => 'Limpia Minimal', 'font' => 'Inter, sans-serif'],
                                'Space Grotesk'   => ['name' => 'Space Grotesk', 'sub' => 'Brutalist Tech', 'font' => "'Space Grotesk', sans-serif"],
                                'Cinzel'          => ['name' => 'Cinzel', 'sub' => 'Luxury Serif', 'font' => 'Cinzel, serif'],
                                'Syne'            => ['name' => 'Syne', 'sub' => 'Fashion Boutique', 'font' => 'Syne, sans-serif'],
                                'Playfair Display'=> ['name' => 'Playfair Display', 'sub' => 'Romantic Romance', 'font' => "'Playfair Display', serif"],
                                'DM Sans'         => ['name' => 'DM Sans', 'sub' => 'Soft Geometric', 'font' => "'DM Sans', sans-serif"],
                            ];
                            foreach ($fonts as $f_key => $f_info):
                            ?>
                                <label class="tw-vcard <?php echo $f_key === 'Outfit' ? 'selected' : ''; ?>" onclick="selectTwVCard(this)">
                                    <input type="radio" name="w_font" value="<?php echo esc_attr($f_key); ?>" <?php checked($f_key, 'Outfit'); ?>>
                                    <input type="hidden" name="w_h_font" value="<?php echo esc_attr($f_key); ?>">
                                    <span class="tw-vcard-indicator">✓</span>
                                    <div class="tw-vcard-mockup" style="font-family: <?php echo $f_info['font']; ?>; font-size: 13px; font-weight: 700; color: #fff; text-align: center;">
                                        Prontera SPA
                                    </div>
                                    <div class="tw-vcard-title"><?php echo esc_html($f_info['name']); ?></div>
                                    <div class="tw-vcard-desc"><?php echo esc_html($f_info['sub']); ?></div>
                                </label>
                            <?php endforeach; ?>
                        </div>

                        <!-- Alturas y Dimensiones -->
                        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 14px; background: #14162a; padding: 14px; border-radius: 12px; border: 1px solid rgba(255,255,255,0.08);">
                            <div>
                                <label style="display: block; font-size: 10px; font-weight: 700; color: #94a3b8; text-transform: uppercase; margin-bottom: 4px;">Alto Header Desktop (px)</label>
                                <input type="number" name="w_h_height_dt" value="140" min="40" max="300" style="width: 100%; background: #0c0d18; border: 1px solid rgba(255,255,255,0.15); color: #fff; padding: 8px 12px; border-radius: 6px; font-size: 13px;">
                            </div>
                            <div>
                                <label style="display: block; font-size: 10px; font-weight: 700; color: #94a3b8; text-transform: uppercase; margin-bottom: 4px;">Alto Header Mobile (px)</label>
                                <input type="number" name="w_h_height_mb" value="52" min="30" max="150" style="width: 100%; background: #0c0d18; border: 1px solid rgba(255,255,255,0.15); color: #fff; padding: 8px 12px; border-radius: 6px; font-size: 13px;">
                            </div>
                        </div>
                    </div>

                    <!-- PASO 3: Cuerpo & Grid -->
                    <div class="tw-step-panel" data-step="3" style="display: none;">
                        <h3 style="color: #a855f7; margin-top: 0; font-size: 16px; margin-bottom: 16px; display: flex; align-items: center; gap: 8px;">
                            <span>📐</span> Paso 3: Diseño de Tarjetas, Ficha de Producto & Paleta de Color
                        </h3>

                        <!-- Modo de Diseño SPA (Visual Cards) -->
                        <label style="display: block; font-size: 11px; font-weight: 700; color: #94a3b8; text-transform: uppercase; margin-bottom: 8px;">Arquetipo de Diseño SPA:</label>
                        <div class="tw-vgrid tw-vgrid-3">
                            <label class="tw-vcard selected" onclick="selectTwVCard(this)">
                                <input type="radio" name="w_design" value="minimal" checked>
                                <span class="tw-vcard-indicator">✓</span>
                                <div class="tw-vcard-mockup">
                                    <div style="width: 50px; height: 42px; background: #1a1a2e; border-radius: 8px; border: 1px solid rgba(255,255,255,0.1); display: flex; align-items: center; justify-content: center; font-size: 14px;">👗</div>
                                </div>
                                <div class="tw-vcard-title">Minimalista Flotante</div>
                                <div class="tw-vcard-desc">Bordes redondeados, fotos limpias y tipografía liviana.</div>
                            </label>

                            <label class="tw-vcard" onclick="selectTwVCard(this)">
                                <input type="radio" name="w_design" value="editorial">
                                <span class="tw-vcard-indicator">✓</span>
                                <div class="tw-vcard-mockup">
                                    <div style="width: 50px; height: 42px; background: #181512; border-radius: 4px; border: 1px solid #d4af37; display: flex; flex-direction: column; align-items: center; justify-content: center;">
                                        <span style="font-size: 6px; color: #d4af37; font-family: 'Playfair Display', serif;">VOGUE</span>
                                        <span style="font-size: 10px;"></span>
                                    </div>
                                </div>
                                <div class="tw-vcard-title">Editorial Magazine</div>
                                <div class="tw-vcard-desc">Estilo revista con tipografía Serif y badges flotantes.</div>
                            </label>

                            <label class="tw-vcard" onclick="selectTwVCard(this)">
                                <input type="radio" name="w_design" value="brutalist">
                                <span class="tw-vcard-indicator">✓</span>
                                <div class="tw-vcard-mockup">
                                    <div style="width: 50px; height: 42px; background: #000; border-radius: 0px; border: 2px solid #00f0ff; display: flex; align-items: center; justify-content: center; font-weight: 600; font-size: 9px; color: #ff007f;">APP</div>
                                </div>
                                <div class="tw-vcard-title">Brutalista / Neón</div>
                                <div class="tw-vcard-desc">Bordes rectos sólidos, contraste extremo y estética urbana.</div>
                            </label>
                        </div>

                        <!-- Ficha de Producto Modal (Visual Cards) -->
                        <label style="display: block; font-size: 11px; font-weight: 700; color: #94a3b8; text-transform: uppercase; margin-bottom: 8px;">Diseño de Ficha de Producto (Modal):</label>
                        <div class="tw-vgrid tw-vgrid-2">
                            <label class="tw-vcard selected" onclick="selectTwVCard(this)">
                                <input type="radio" name="w_single_design" value="drawer" checked>
                                <span class="tw-vcard-indicator">✓</span>
                                <div class="tw-vcard-mockup" style="gap: 4px; padding: 6px 10px;">
                                    <div style="flex: 1; height: 38px; background: rgba(255,255,255,0.05); border-radius: 4px;"></div>
                                    <div style="width: 55px; height: 38px; background: #1f2347; border-left: 2px solid #a855f7; border-radius: 0 4px 4px 0; display: flex; align-items: center; justify-content: center; font-size: 14px;">📱</div>
                                </div>
                                <div class="tw-vcard-title">App Drawer Lateral</div>
                                <div class="tw-vcard-desc">Panel lateral deslizable que mantiene visible el catálogo detrás.</div>
                            </label>

                            <label class="tw-vcard" onclick="selectTwVCard(this)">
                                <input type="radio" name="w_single_design" value="immersive">
                                <span class="tw-vcard-indicator">✓</span>
                                <div class="tw-vcard-mockup" style="padding: 6px 10px;">
                                    <div style="width: 100%; height: 38px; background: #111827; border: 1px solid #374151; border-radius: 6px; display: flex; align-items: center; justify-content: center; font-size: 14px;"></div>
                                </div>
                                <div class="tw-vcard-title">Immersive Fullscreen Modal</div>
                                <div class="tw-vcard-desc">Experiencia inmersiva a pantalla completa con imagen protagónica.</div>
                            </label>
                        </div>

                        <!-- Columnas Desktop (Visual Cards) -->
                        <label style="display: block; font-size: 11px; font-weight: 700; color: #94a3b8; text-transform: uppercase; margin-bottom: 8px;">Columnas en Desktop:</label>
                        <div class="tw-vgrid tw-vgrid-3">
                            <label class="tw-vcard" onclick="selectTwVCard(this)">
                                <input type="radio" name="w_cols_dt" value="2">
                                <span class="tw-vcard-indicator">✓</span>
                                <div class="tw-vcard-mockup" style="gap: 6px;">
                                    <div style="flex: 1; height: 36px; background: #1e293b; border-radius: 4px;"></div>
                                    <div style="flex: 1; height: 36px; background: #1e293b; border-radius: 4px;"></div>
                                </div>
                                <div class="tw-vcard-title">2 Columnas (Panorama)</div>
                                <div class="tw-vcard-desc">Tarjetas grandes de alto impacto.</div>
                            </label>

                            <label class="tw-vcard selected" onclick="selectTwVCard(this)">
                                <input type="radio" name="w_cols_dt" value="3" checked>
                                <span class="tw-vcard-indicator">✓</span>
                                <div class="tw-vcard-mockup" style="gap: 4px;">
                                    <div style="flex: 1; height: 36px; background: #1e293b; border-radius: 4px;"></div>
                                    <div style="flex: 1; height: 36px; background: #1e293b; border-radius: 4px;"></div>
                                    <div style="flex: 1; height: 36px; background: #1e293b; border-radius: 4px;"></div>
                                </div>
                                <div class="tw-vcard-title">3 Columnas (Estándar)</div>
                                <div class="tw-vcard-desc">El balance óptimo de catálogo.</div>
                            </label>

                            <label class="tw-vcard" onclick="selectTwVCard(this)">
                                <input type="radio" name="w_cols_dt" value="4">
                                <span class="tw-vcard-indicator">✓</span>
                                <div class="tw-vcard-mockup" style="gap: 3px;">
                                    <div style="flex: 1; height: 36px; background: #1e293b; border-radius: 2px;"></div>
                                    <div style="flex: 1; height: 36px; background: #1e293b; border-radius: 2px;"></div>
                                    <div style="flex: 1; height: 36px; background: #1e293b; border-radius: 2px;"></div>
                                    <div style="flex: 1; height: 36px; background: #1e293b; border-radius: 2px;"></div>
                                </div>
                                <div class="tw-vcard-title">4 Columnas (Compactas)</div>
                                <div class="tw-vcard-desc">Grilla densa para tiendas con muchos ítems.</div>
                            </label>
                        </div>

                        <!-- Paleta de Colores & Bordes -->
                        <div style="background: #14162a; padding: 16px; border-radius: 14px; border: 1px solid rgba(255,255,255,0.08); margin-top: 14px;">
                            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px;">
                                <label style="font-size: 11px; font-weight: 700; color: #00d4aa; text-transform: uppercase;">Paleta Cromática del Tema</label>
                                <div style="display: flex; align-items: center; gap: 8px;">
                                    <span style="font-size: 10px; color: #94a3b8;">Curvatura Bordes:</span>
                                    <input type="number" name="w_radius" value="12" min="0" max="32" onchange="updateWizardSummary()" style="width: 55px; background: #0c0d18; border: 1px solid rgba(255,255,255,0.15); color: #fff; padding: 4px 6px; border-radius: 4px; font-size: 12px; text-align: center;">
                                    <span style="font-size: 10px; color: #94a3b8;">px</span>
                                </div>
                            </div>

                            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(130px, 1fr)); gap: 10px;">
                                <div>
                                    <label style="display: block; font-size: 10px; font-weight: 700; color: #94a3b8; text-transform: uppercase; margin-bottom: 4px;">Fondo General</label>
                                    <input type="color" name="w_bg_color" value="#0a0a0c" onchange="updateWizardSummary()" style="width: 100%; height: 36px; background: #0c0d18; border: 1px solid rgba(255,255,255,0.15); border-radius: 6px; cursor: pointer;">
                                </div>
                                <div>
                                    <label style="display: block; font-size: 10px; font-weight: 700; color: #94a3b8; text-transform: uppercase; margin-bottom: 4px;">Fondo Tarjetas</label>
                                    <input type="color" name="w_card_bg" value="#141418" onchange="updateWizardSummary()" style="width: 100%; height: 36px; background: #0c0d18; border: 1px solid rgba(255,255,255,0.15); border-radius: 6px; cursor: pointer;">
                                </div>
                                <div>
                                    <label style="display: block; font-size: 10px; font-weight: 700; color: #94a3b8; text-transform: uppercase; margin-bottom: 4px;">Color Texto</label>
                                    <input type="color" name="w_text_color" value="#ffffff" onchange="updateWizardSummary()" style="width: 100%; height: 36px; background: #0c0d18; border: 1px solid rgba(255,255,255,0.15); border-radius: 6px; cursor: pointer;">
                                </div>
                                <div>
                                    <label style="display: block; font-size: 10px; font-weight: 700; color: #94a3b8; text-transform: uppercase; margin-bottom: 4px;">Color Acento</label>
                                    <input type="color" name="w_accent_color" value="#00d4aa" onchange="updateWizardSummary()" style="width: 100%; height: 36px; background: #0c0d18; border: 1px solid rgba(255,255,255,0.15); border-radius: 6px; cursor: pointer;">
                                </div>
                                <div>
                                    <label style="display: block; font-size: 10px; font-weight: 700; color: #94a3b8; text-transform: uppercase; margin-bottom: 4px;">Color Precios</label>
                                    <input type="color" name="w_price_color" value="#a8f0c6" onchange="updateWizardSummary()" style="width: 100%; height: 36px; background: #0c0d18; border: 1px solid rgba(255,255,255,0.15); border-radius: 6px; cursor: pointer;">
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- PASO 4: Efectos & Motion -->
                    <div class="tw-step-panel" data-step="4" style="display: none;">
                        <h3 style="color: #a855f7; margin-top: 0; font-size: 16px; margin-bottom: 16px; display: flex; align-items: center; gap: 8px;">
                            <span></span> Paso 4: Animaciones, Efectos & Motion (Selectores Visuales)
                        </h3>

                        <!-- Animación de Textos (Visual Cards) -->
                        <label style="display: block; font-size: 11px; font-weight: 700; color: #94a3b8; text-transform: uppercase; margin-bottom: 8px;">Animación de Aparición de Textos:</label>
                        <div class="tw-vgrid tw-vgrid-4">
                            <label class="tw-vcard" onclick="selectTwVCard(this)">
                                <input type="radio" name="w_text_anim" value="price_unfold">
                                <span class="tw-vcard-indicator">✓</span>
                                <div class="tw-vcard-mockup" style="font-size: 20px;">↔</div>
                                <div class="tw-vcard-title">Despliegue Precio</div>
                                <div class="tw-vcard-desc">Cápsula resplandeciente que se expande a texto.</div>
                            </label>

                            <label class="tw-vcard selected" onclick="selectTwVCard(this)">
                                <input type="radio" name="w_text_anim" value="slide_fade" checked>
                                <span class="tw-vcard-indicator">✓</span>
                                <div class="tw-vcard-mockup" style="font-size: 20px;">🪄 ↗</div>
                                <div class="tw-vcard-title">Slide Fade</div>
                                <div class="tw-vcard-desc">Desplazamiento vertical suave con desvanecido.</div>
                            </label>

                            <label class="tw-vcard" onclick="selectTwVCard(this)">
                                <input type="radio" name="w_text_anim" value="blur_in">
                                <span class="tw-vcard-indicator">✓</span>
                                <div class="tw-vcard-mockup" style="font-size: 20px;">🌫🔍</div>
                                <div class="tw-vcard-title">Blur In</div>
                                <div class="tw-vcard-desc">Enfoque progresivo desde desenfoque.</div>
                            </label>

                            <label class="tw-vcard" onclick="selectTwVCard(this)">
                                <input type="radio" name="w_text_anim" value="mask_reveal">
                                <span class="tw-vcard-indicator">✓</span>
                                <div class="tw-vcard-mockup" style="font-size: 20px;">🪟 ↔</div>
                                <div class="tw-vcard-title">Mask Reveal</div>
                                <div class="tw-vcard-desc">Revelado tipo máscara cinematográfica.</div>
                            </label>

                            <label class="tw-vcard" onclick="selectTwVCard(this)">
                                <input type="radio" name="w_text_anim" value="title_overlay">
                                <span class="tw-vcard-indicator">✓</span>
                                <div class="tw-vcard-mockup" style="font-size: 20px;">🏷⬆</div>
                                <div class="tw-vcard-title">Title Overlay</div>
                                <div class="tw-vcard-desc">Superposición flotante sobre la foto.</div>
                            </label>

                            <label class="tw-vcard" onclick="selectTwVCard(this)">
                                <input type="radio" name="w_text_anim" value="elastic_pop">
                                <span class="tw-vcard-indicator">✓</span>
                                <div class="tw-vcard-mockup" style="font-size: 20px;">🎈 💥</div>
                                <div class="tw-vcard-title">Elastic Pop</div>
                                <div class="tw-vcard-desc">Rebote dinámico elástico con escala.</div>
                            </label>

                            <label class="tw-vcard" onclick="selectTwVCard(this)">
                                <input type="radio" name="w_text_anim" value="typewriter_glow">
                                <span class="tw-vcard-indicator">✓</span>
                                <div class="tw-vcard-mockup" style="font-size: 20px;">⌨💡</div>
                                <div class="tw-vcard-title">Typewriter</div>
                                <div class="tw-vcard-desc">Máquina de escribir con destello neón.</div>
                            </label>

                            <label class="tw-vcard" onclick="selectTwVCard(this)">
                                <input type="radio" name="w_text_anim" value="flip_3d">
                                <span class="tw-vcard-indicator">✓</span>
                                <div class="tw-vcard-mockup" style="font-size: 20px;">🔄 📐</div>
                                <div class="tw-vcard-title">Flip 3D</div>
                                <div class="tw-vcard-desc">Giro tridimensional superior.</div>
                            </label>

                            <label class="tw-vcard" onclick="selectTwVCard(this)">
                                <input type="radio" name="w_text_anim" value="shine_sweep">
                                <span class="tw-vcard-indicator">✓</span>
                                <div class="tw-vcard-mockup" style="font-size: 20px;">🌟 </div>
                                <div class="tw-vcard-title">Shine Sweep</div>
                                <div class="tw-vcard-desc">Barrido de haz de luz brillante.</div>
                            </label>

                            <label class="tw-vcard" onclick="selectTwVCard(this)">
                                <input type="radio" name="w_text_anim" value="none">
                                <span class="tw-vcard-indicator">✓</span>
                                <div class="tw-vcard-mockup" style="font-size: 20px;">🛑 ⏸</div>
                                <div class="tw-vcard-title">Estático</div>
                                <div class="tw-vcard-desc">Sin animación previa.</div>
                            </label>
                        </div>

                        <!-- Hover en Tarjetas (Visual Cards) -->
                        <label style="display: block; font-size: 11px; font-weight: 700; color: #94a3b8; text-transform: uppercase; margin-bottom: 8px;">Efecto de Interacción Hover en Tarjetas:</label>
                        <div class="tw-vgrid tw-vgrid-4">
                            <label class="tw-vcard selected" onclick="selectTwVCard(this)">
                                <input type="radio" name="w_card_hover" value="glow" checked>
                                <span class="tw-vcard-indicator">✓</span>
                                <div class="tw-vcard-mockup" style="border-color: #2563eb;">
                                    <span style="font-size: 16px;"></span>
                                </div>
                                <div class="tw-vcard-title">Glow Resplandor</div>
                                <div class="tw-vcard-desc">Aura brillante alrededor de la tarjeta.</div>
                            </label>

                            <label class="tw-vcard" onclick="selectTwVCard(this)">
                                <input type="radio" name="w_card_hover" value="lift_shadow">
                                <span class="tw-vcard-indicator">✓</span>
                                <div class="tw-vcard-mockup" style="box-shadow: 0 8px 16px rgba(0,0,0,0.8);">
                                    <span style="font-size: 16px;"></span>
                                </div>
                                <div class="tw-vcard-title">Elevación 3D</div>
                                <div class="tw-vcard-desc">Flota con sombra profunda.</div>
                            </label>

                            <label class="tw-vcard" onclick="selectTwVCard(this)">
                                <input type="radio" name="w_card_hover" value="scale_image">
                                <span class="tw-vcard-indicator">✓</span>
                                <div class="tw-vcard-mockup">
                                    <span style="font-size: 16px;">🔍</span>
                                </div>
                                <div class="tw-vcard-title">Zoom Imagen</div>
                                <div class="tw-vcard-desc">Escala suavemente la foto sin mover la tarjeta.</div>
                            </label>

                            <label class="tw-vcard" onclick="selectTwVCard(this)">
                                <input type="radio" name="w_card_hover" value="border_beam">
                                <span class="tw-vcard-indicator">✓</span>
                                <div class="tw-vcard-mockup" style="border: 2px dashed #a855f7;">
                                    <span style="font-size: 16px;">💫</span>
                                </div>
                                <div class="tw-vcard-title">Border Beam</div>
                                <div class="tw-vcard-desc">Haz de luz brillante que recorre el borde.</div>
                            </label>
                        </div>

                        <!-- Transición de Galería & Scroll Arrow (Visual Cards) -->
                        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 14px;">
                            <div>
                                <label style="display: block; font-size: 11px; font-weight: 700; color: #94a3b8; text-transform: uppercase; margin-bottom: 8px;">Transición de Galería (2ª Foto):</label>
                                <div class="tw-vgrid tw-vgrid-3">
                                    <label class="tw-vcard selected" onclick="selectTwVCard(this)">
                                        <input type="radio" name="w_gal_trans" value="crossfade" checked>
                                        <span class="tw-vcard-indicator">✓</span>
                                        <div class="tw-vcard-mockup" style="font-size: 16px;">🌌</div>
                                        <div class="tw-vcard-title" style="font-size: 11px;">Crossfade</div>
                                    </label>
                                    <label class="tw-vcard" onclick="selectTwVCard(this)">
                                        <input type="radio" name="w_gal_trans" value="zoom">
                                        <span class="tw-vcard-indicator">✓</span>
                                        <div class="tw-vcard-mockup" style="font-size: 16px;">💥</div>
                                        <div class="tw-vcard-title" style="font-size: 11px;">Zoom</div>
                                    </label>
                                    <label class="tw-vcard" onclick="selectTwVCard(this)">
                                        <input type="radio" name="w_gal_trans" value="slide">
                                        <span class="tw-vcard-indicator">✓</span>
                                        <div class="tw-vcard-mockup" style="font-size: 16px;">↔</div>
                                        <div class="tw-vcard-title" style="font-size: 11px;">Slide</div>
                                    </label>
                                    <label class="tw-vcard" onclick="selectTwVCard(this)">
                                        <input type="radio" name="w_gal_trans" value="video_slide">
                                        <span class="tw-vcard-indicator">✓</span>
                                        <div class="tw-vcard-mockup" style="font-size: 16px;">🎬</div>
                                        <div class="tw-vcard-title" style="font-size: 11px;">Video + Slide</div>
                                    </label>
                                </div>
                            </div>

                            <div>
                                <label style="display: block; font-size: 11px; font-weight: 700; color: #94a3b8; text-transform: uppercase; margin-bottom: 8px;">Indicador de Scroll Flecha:</label>
                                <div class="tw-vgrid tw-vgrid-3">
                                    <label class="tw-vcard selected" onclick="selectTwVCard(this)">
                                        <input type="radio" name="w_arrow_style" value="minimal" checked>
                                        <span class="tw-vcard-indicator">✓</span>
                                        <div class="tw-vcard-mockup" style="font-size: 16px;">⬇</div>
                                        <div class="tw-vcard-title" style="font-size: 11px;">Minimal</div>
                                    </label>
                                    <label class="tw-vcard" onclick="selectTwVCard(this)">
                                        <input type="radio" name="w_arrow_style" value="chevron">
                                        <span class="tw-vcard-indicator">✓</span>
                                        <div class="tw-vcard-mockup" style="font-size: 16px;">🔻</div>
                                        <div class="tw-vcard-title" style="font-size: 11px;">Chevron</div>
                                    </label>
                                    <label class="tw-vcard" onclick="selectTwVCard(this)">
                                        <input type="radio" name="w_arrow_style" value="pill">
                                        <span class="tw-vcard-indicator">✓</span>
                                        <div class="tw-vcard-mockup" style="font-size: 16px;">🔘</div>
                                        <div class="tw-vcard-title" style="font-size: 11px;">Pill</div>
                                    </label>
                                </div>
                            </div>
                        </div>

                        <!-- Glow del Logo -->
                        <div style="background: #14162a; padding: 14px; border-radius: 12px; border: 1px solid rgba(255,255,255,0.08); margin-top: 10px;">
                            <div style="display: flex; gap: 16px; align-items: center; flex-wrap: wrap;">
                                <label style="font-size: 13px; color: #fff; display: flex; align-items: center; gap: 8px; cursor: pointer; font-weight: 700;">
                                    <input type="checkbox" name="w_glow_enable" value="1" checked style="width: 16px; height: 16px;">
                                    Glow Neón en Logo del Header
                                </label>
                                <div style="display: flex; align-items: center; gap: 6px;">
                                    <label style="font-size: 10px; color: #94a3b8; font-weight: 700;">Color Glow:</label>
                                    <input type="color" name="w_glow_color" value="#00d4aa" style="height: 32px; background: #0c0d18; border: 1px solid rgba(255,255,255,0.15); border-radius: 4px; cursor: pointer;">
                                </div>
                                <div style="display: flex; align-items: center; gap: 6px;">
                                    <label style="font-size: 10px; color: #94a3b8; font-weight: 700;">Intensidad:</label>
                                    <select name="w_glow_intensity" style="background: #0c0d18; border: 1px solid rgba(255,255,255,0.15); color: #fff; padding: 4px 8px; border-radius: 4px; font-size: 12px;">
                                        <option value="subtle">Sutil</option>
                                        <option value="medium" selected>Media</option>
                                        <option value="intense">Intensa</option>
                                    </select>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- PASO 5: Previsualización en Vivo & Guardar -->
                    <div class="tw-step-panel" data-step="5" style="display: none;">
                        <h3 style="color: #a855f7; margin-top: 0; font-size: 16px; margin-bottom: 16px; display: flex; align-items: center; gap: 8px;">
                            <span></span> Paso 5: Simulador Visual en Vivo & Confirmación
                        </h3>

                        <div style="background: #14162a; border: 1px solid rgba(168, 85, 247, 0.3); border-radius: 16px; padding: 20px; margin-bottom: 20px;">
                            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px;">
                                <div>
                                    <h4 id="tw-preview-name" style="margin: 0; color: #fff; font-size: 18px; font-weight: 600;">Mi Tema Personalizado</h4>
                                    <p id="tw-preview-desc" style="color: #94a3b8; font-size: 12px; margin: 2px 0 0 0;">Resumen visual interactivo con tus ajustes seleccionados.</p>
                                </div>
                                <span style="background: #374151; color: #93c5fd; border: 1px solid #4b5563; padding: 3px 8px; border-radius: 4px; font-size: 10px; font-weight: 700;">
                                    LIVE SIMULATOR
                                </span>
                            </div>
                            
                            <!-- Simulador Visual Live de Tarjeta & Header -->
                            <div id="tw-live-mockup-card" style="background: #111827; border: 1px solid #374151; border-radius: 8px; padding: 18px; margin-bottom: 16px; transition: background-color 0.3s ease, border-color 0.3s ease, color 0.3s ease, opacity 0.3s ease;">
                                <!-- Live Header Mock -->
                                <div id="tw-mock-header" style="background: #1f2937; border-radius: 6px; padding: 10px 16px; display: flex; align-items: center; justify-content: space-between; margin-bottom: 16px; border: 1px solid #374151;">
                                    <div style="display: flex; align-items: center; gap: 8px;">
                                        <span style="display: inline-block; width: 8px; height: 8px; border-radius: 50%; background: #2563eb;" id="tw-mock-dot"></span>
                                        <span id="tw-mock-logo" style="font-weight: 700; font-size: 14px; color: #f9fafb; letter-spacing: 0.5px;">PRONTERA</span>
                                    </div>
                                    <div style="display: flex; gap: 8px;" id="tw-mock-nav">
                                        <span id="tw-mock-btn-1" style="background: #2563eb; color: #fff; border: 1px solid #1d4ed8; border-radius: 4px; padding: 4px 10px; font-size: 10px; font-weight: 600;">INICIO</span>
                                        <span id="tw-mock-btn-2" style="color: #9ca3af; padding: 4px 10px; font-size: 10px; font-weight: 500;">COLECCIÓN</span>
                                    </div>
                                </div>

                                <!-- Live Product Card Mock -->
                                <div style="display: grid; grid-template-columns: 90px 1fr; gap: 16px; background: #1f2937; border-radius: 8px; padding: 14px; border: 1px solid #374151; box-shadow: 0 4px 6px -1px rgba(0,0,0,0.3);" id="tw-mock-card-body">
                                    <div style="width: 90px; height: 90px; background: #111827; border-radius: 6px; display: flex; align-items: center; justify-content: center; font-size: 28px; border: 1px solid #374151;" id="tw-mock-img">
                                        👗
                                    </div>
                                    <div style="display: flex; flex-direction: column; justify-content: center;">
                                        <span id="tw-mock-product-title" style="font-size: 14px; font-weight: 600; color: #f9fafb; margin-bottom: 4px;">Vestido Gala Prontera</span>
                                        <span id="tw-mock-product-price" style="font-size: 13px; font-weight: 700; color: #2563eb; margin-bottom: 10px;">$124.900</span>
                                        <div style="display: flex; gap: 8px; align-items: center;">
                                            <button type="button" id="tw-mock-add-btn" style="background: #2563eb; color: #fff; border: none; border-radius: 6px; padding: 5px 12px; font-size: 11px; font-weight: 600; cursor: default; width: fit-content;">
                                                Añadir al Carrito
                                            </button>
                                            <span id="tw-mock-badge" style="font-size: 9px; color: #9ca3af; font-weight: 500;">6 Cuotas Sin Interés</span>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <div style="display: flex; align-items: center; gap: 10px; background: #111827; padding: 12px 16px; border-radius: 6px; border: 1px solid #374151;">
                                <label style="font-size: 13px; color: #f9fafb; display: flex; align-items: center; gap: 8px; cursor: pointer; font-weight: 600;">
                                    <input type="checkbox" name="wizard_activate_immediately" value="1" checked style="width: 18px; height: 18px;">
                                    Activar y aplicar este tema inmediatamente en la tienda SPA al guardar
                                </label>
                            </div>
                        </div>
                    </div>

                    <!-- Wizard Modal Nav Controls -->
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-top: 24px; padding-top: 18px; border-top: 1px solid #374151;">
                        <button type="button" id="tw-btn-prev" onclick="changeWizardStep(-1)" style="display: none; background: #374151; color: #f9fafb; border: 1px solid #4b5563; border-radius: 6px; padding: 8px 16px; font-weight: 600; font-size: 13px; cursor: pointer;">
                            ⬅Anterior
                        </button>
                        <div></div>
                        <button type="button" id="tw-btn-next" onclick="changeWizardStep(1)" style="background: #2563eb; color: #fff; border: 1px solid #1d4ed8; border-radius: 6px; padding: 8px 20px; font-weight: 600; font-size: 13px; cursor: pointer;">
                            Siguiente ➡</button>
                        <button type="submit" id="tw-btn-save" style="display: none; background: #2563eb; color: #fff; border: 1px solid #1d4ed8; border-radius: 6px; padding: 8px 22px; font-weight: 600; font-size: 13px; cursor: pointer;">
                            Guardar Tema & Finalizar
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <script>
        var currentTwStep = 1;
        var allPresets = <?php echo json_encode(self::get_saved_themes()); ?>;

        function openThemeWizard(presetId) {
            document.getElementById('theme-wizard-modal').style.display = 'block';
            currentTwStep = 1;
            document.querySelector('input[name="wizard_editing_id"]').value = '';
            updateWizardStepUI();
            if (presetId && allPresets[presetId]) {
                loadPresetIntoWizard(presetId, true);
            }
        }

        function closeThemeWizard() {
            document.getElementById('theme-wizard-modal').style.display = 'none';
        }

        function jumpToWizardStep(step) {
            currentTwStep = step;
            updateWizardStepUI();
        }

        function changeWizardStep(dir) {
            currentTwStep += dir;
            if (currentTwStep < 1) currentTwStep = 1;
            if (currentTwStep > 5) currentTwStep = 5;
            updateWizardStepUI();
        }

        function selectTwVCard(cardEl) {
            var radio = cardEl.querySelector('input[type="radio"]');
            if (radio) {
                radio.checked = true;
                var name = radio.name;
                document.querySelectorAll('input[type="radio"][name="' + name + '"]').forEach(function(r) {
                    var c = r.closest('.tw-vcard');
                    if (c) c.classList.remove('selected');
                });
                cardEl.classList.add('selected');

                if (name === 'w_font') {
                    var hFont = document.querySelector('input[name="w_h_font"]');
                    if (hFont) hFont.value = radio.value;
                }
                updateWizardSummary();
            }
        }

        function updateWizardStepUI() {
            var panels = document.querySelectorAll('.tw-step-panel');
            panels.forEach(function(p) {
                p.style.display = (parseInt(p.getAttribute('data-step')) === currentTwStep) ? 'block' : 'none';
            });

            var indicators = document.querySelectorAll('.tw-step-indicator');
            indicators.forEach(function(ind) {
                var st = parseInt(ind.getAttribute('data-step'));
                if (st === currentTwStep) {
                    ind.style.background = '#181b33';
                    ind.style.borderColor = '#a855f7';
                    ind.style.color = '#a855f7';
                } else if (st < currentTwStep) {
                    ind.style.background = 'rgba(0, 212, 170, 0.1)';
                    ind.style.borderColor = '#00d4aa';
                    ind.style.color = '#00d4aa';
                } else {
                    ind.style.background = '#121424';
                    ind.style.borderColor = 'rgba(255,255,255,0.08)';
                    ind.style.color = '#64748b';
                }
            });

            document.getElementById('tw-btn-prev').style.display = (currentTwStep > 1) ? 'inline-block' : 'none';
            if (currentTwStep === 5) {
                document.getElementById('tw-btn-next').style.display = 'none';
                document.getElementById('tw-btn-save').style.display = 'inline-block';
                updateWizardSummary();
            } else {
                document.getElementById('tw-btn-next').style.display = 'inline-block';
                document.getElementById('tw-btn-save').style.display = 'none';
            }
        }

        function getTwVal(name, defaultVal) {
            var radio = document.querySelector('input[type="radio"][name="' + name + '"]:checked');
            if (radio) return radio.value;
            var el = document.querySelector('[name="' + name + '"]');
            if (el) return el.value;
            return defaultVal;
        }

        function updateWizardSummary() {
            var name = document.querySelector('input[name="wizard_theme_name"]').value || 'Mi Tema Personalizado';
            var desc = document.querySelector('input[name="wizard_theme_desc"]').value || 'Resumen visual interactivo con tus ajustes seleccionados.';
            var pName = document.getElementById('tw-preview-name');
            if (pName) pName.innerText = name;
            var pDesc = document.getElementById('tw-preview-desc');
            if (pDesc) pDesc.innerText = desc;

            var bg = document.querySelector('input[name="w_bg_color"]').value || '#0a0a0c';
            var cardBg = document.querySelector('input[name="w_card_bg"]').value || '#141418';
            var textClr = document.querySelector('input[name="w_text_color"]').value || '#ffffff';
            var accentClr = document.querySelector('input[name="w_accent_color"]').value || '#00d4aa';
            var priceClr = document.querySelector('input[name="w_price_color"]').value || '#a8f0c6';
            var font = getTwVal('w_font', 'Outfit');
            var radius = (document.querySelector('input[name="w_radius"]').value || 12) + 'px';

            var card = document.getElementById('tw-live-mockup-card');
            if (card) {
                card.style.background = bg;
                card.style.fontFamily = font;
            }
            var mockBody = document.getElementById('tw-mock-card-body');
            if (mockBody) {
                mockBody.style.background = cardBg;
                mockBody.style.borderRadius = radius;
            }
            var mockTitle = document.getElementById('tw-mock-product-title');
            if (mockTitle) {
                mockTitle.style.color = textClr;
                mockTitle.style.fontFamily = font;
            }
            var mockPrice = document.getElementById('tw-mock-product-price');
            if (mockPrice) mockPrice.style.color = priceClr;
            var mockBtn = document.getElementById('tw-mock-add-btn');
            if (mockBtn) {
                mockBtn.style.background = accentClr;
                mockBtn.style.color = '#000';
            }
            var mockLogo = document.getElementById('tw-mock-logo');
            if (mockLogo) {
                mockLogo.style.color = accentClr;
                mockLogo.style.fontFamily = font;
            }
            var mockDot = document.getElementById('tw-mock-dot');
            if (mockDot) mockDot.style.background = accentClr;
            var mockBtn1 = document.getElementById('tw-mock-btn-1');
            if (mockBtn1) {
                mockBtn1.style.color = accentClr;
                mockBtn1.style.borderColor = accentClr;
            }
        }

        function loadPresetIntoWizard(presetId, isEditing) {
            if (!presetId || !allPresets[presetId]) return;
            var p = allPresets[presetId];
            var opts = p.options || {};

            if (isEditing && !p.is_builtin) {
                document.querySelector('input[name="wizard_editing_id"]').value = p.id;
                document.querySelector('input[name="wizard_theme_name"]').value = p.name;
            } else {
                document.querySelector('input[name="wizard_editing_id"]').value = '';
                document.querySelector('input[name="wizard_theme_name"]').value = p.name + ' (Personalizado)';
            }
            document.querySelector('input[name="wizard_theme_desc"]').value = p.description || '';

            if (opts.catalogo_beta_design) setFormRadioVal('w_design', opts.catalogo_beta_design);
            if (opts.catalogo_beta_single_design) setFormRadioVal('w_single_design', opts.catalogo_beta_single_design);
            if (opts.catalogo_beta_columns_desktop) setFormRadioVal('w_cols_dt', opts.catalogo_beta_columns_desktop);
            if (opts.catalogo_beta_border_radius !== undefined) setFormInputVal('w_radius', opts.catalogo_beta_border_radius);
            if (opts.catalogo_beta_bg_color) setFormInputVal('w_bg_color', opts.catalogo_beta_bg_color);
            if (opts.catalogo_beta_card_bg) setFormInputVal('w_card_bg', opts.catalogo_beta_card_bg);
            if (opts.catalogo_beta_text_color) setFormInputVal('w_text_color', opts.catalogo_beta_text_color);
            if (opts.catalogo_beta_accent_color) setFormInputVal('w_accent_color', opts.catalogo_beta_accent_color);
            if (opts.catalogo_beta_price_color) setFormInputVal('w_price_color', opts.catalogo_beta_price_color);
            if (opts.catalogo_beta_font_family) setFormRadioVal('w_font', opts.catalogo_beta_font_family);
            if (opts.catalogo_beta_header_layout) setFormRadioVal('w_h_layout', opts.catalogo_beta_header_layout);
            if (opts.catalogo_beta_header_button_style_dt) setFormRadioVal('w_h_btn_style', opts.catalogo_beta_header_button_style_dt);
            if (opts.catalogo_beta_header_height_desktop) setFormInputVal('w_h_height_dt', opts.catalogo_beta_header_height_desktop);
            if (opts.catalogo_beta_header_height_mobile) setFormInputVal('w_h_height_mb', opts.catalogo_beta_header_height_mobile);
            if (opts.catalogo_beta_text_animation) setFormRadioVal('w_text_anim', opts.catalogo_beta_text_animation);
            if (opts.catalogo_beta_hover_effect) setFormRadioVal('w_card_hover', opts.catalogo_beta_hover_effect);
            if (opts.catalogo_beta_gallery_transition) setFormRadioVal('w_gal_trans', opts.catalogo_beta_gallery_transition);
            if (opts.catalogo_beta_scroll_arrow_style) setFormRadioVal('w_arrow_style', opts.catalogo_beta_scroll_arrow_style);
            if (opts.catalogo_beta_logo_glow_color) setFormInputVal('w_glow_color', opts.catalogo_beta_logo_glow_color);
            if (opts.catalogo_beta_logo_glow_intensity) setFormInputVal('w_glow_intensity', opts.catalogo_beta_logo_glow_intensity);

            updateWizardSummary();
        }

        function setFormRadioVal(name, val) {
            var radio = document.querySelector('input[type="radio"][name="' + name + '"][value="' + val + '"]');
            if (radio) {
                radio.checked = true;
                document.querySelectorAll('input[type="radio"][name="' + name + '"]').forEach(function(r) {
                    var c = r.closest('.tw-vcard');
                    if (c) {
                        if (r.value == val) c.classList.add('selected');
                        else c.classList.remove('selected');
                    }
                });
            }
        }

        function setFormInputVal(name, val) {
            var el = document.querySelector('[name="' + name + '"]');
            if (el) el.value = val;
        }
        </script>
        <?php
    }
}

