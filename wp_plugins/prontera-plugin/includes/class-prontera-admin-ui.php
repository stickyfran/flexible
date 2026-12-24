<?php
/**
 * class-prontera-admin-ui.php — Sistema de diseño unslop, íconos lineales,
 * selectores visuales interactivos, Identidad/SEO, Inyección de código y Diagnóstico MCP.
 *
 * Inspirado en los principios de diseño de unslop (Damir Sokolovsky, @heydamir, CC BY 4.0):
 * rampa neutra Graphite, grilla de 4px, iconografía lineal 16px trazo 1.5,
 * un único acento medido y previews interactivos reales en cada control.
 */

if (!defined('ABSPATH')) { exit; }

class Prontera_Admin_UI {

    /**
     * Inicializa los hooks de frontend para Identidad/SEO e Inyectar.
     */
    public static function init() {
        add_action('wp_head', [__CLASS__, 'output_seo_head'], 2);
        add_action('wp_head', [__CLASS__, 'output_inject_head'], 99);
        add_action('wp_body_open', [__CLASS__, 'output_inject_body'], 5);
        add_action('wp_footer', [__CLASS__, 'output_inject_footer'], 99);
        add_filter('wp_sitemaps_enabled', [__CLASS__, 'filter_wp_sitemaps_enabled'], 20);
        add_filter('pre_get_document_title', [__CLASS__, 'filter_document_title'], 20);
    }

    /**
     * Valores por defecto para Identidad/SEO, Inyectar y extras de Footer.
     */
    public static function default_options() {
        $site_name = function_exists('get_bloginfo') ? (string) get_bloginfo('name') : '';
        $site_desc = function_exists('get_bloginfo') ? (string) get_bloginfo('description') : '';

        return [
            // ─── Identidad de la página & SEO ───
            'seo_site_title'         => '',
            'seo_site_tagline'       => '',
            'seo_title_template'     => '%page% — %site%',
            'seo_meta_description'   => '',
            'seo_keywords'           => '',
            'seo_favicon_url'        => '',
            'seo_apple_touch_icon'   => '',
            'seo_theme_color'        => '#0a0a0a',
            'seo_og_image_url'       => '',
            'seo_og_title'           => '',
            'seo_og_description'     => '',
            'seo_twitter_card'       => 'summary_large_image',
            'seo_robots_index'       => true,
            'seo_robots_follow'      => true,
            'seo_canonical_base'     => '',
            'seo_sitemap_enabled'    => true,
            'seo_schema_enabled'     => true,
            'seo_schema_type'        => class_exists('WooCommerce') ? 'Store' : 'Organization',
            'seo_schema_org_name'    => $site_name,
            'seo_schema_org_logo'    => '',
            'seo_schema_same_as'     => '',
            'seo_google_verify'      => '',
            'seo_meta_domain_verify' => '',

            // ─── Inyectar: Tracking & Código personalizado ───
            'inject_meta_pixel_enabled' => false,
            'inject_meta_pixel_id'      => '',
            'inject_ga4_enabled'        => false,
            'inject_ga4_id'             => '',
            'inject_gtm_enabled'        => false,
            'inject_gtm_id'             => '',
            'inject_clarity_enabled'    => false,
            'inject_clarity_id'         => '',
            'inject_custom_css_enabled' => false,
            'inject_custom_css'         => '',
            'inject_head_enabled'       => false,
            'inject_head_code'          => '',
            'inject_body_enabled'       => false,
            'inject_body_code'          => '',
            'inject_footer_enabled'     => false,
            'inject_footer_code'        => '',

            // ─── Extras de Footer (estilo, redes y legales) ───
            'catalogo_beta_footer_style'          => 'minimal',
            'catalogo_beta_footer_instagram'      => '',
            'catalogo_beta_footer_facebook'       => '',
            'catalogo_beta_footer_tiktok'         => '',
            'catalogo_beta_footer_terms_url'      => '',
            'catalogo_beta_footer_privacy_url'    => '',
            'catalogo_beta_footer_repentance_url' => '',
            'catalogo_beta_footer_custom_links'   => '',
            '_seo_default_name_ref'               => $site_name,
            '_seo_default_desc_ref'               => $site_desc,
        ];
    }

    /**
     * Sanitiza únicamente las opciones del formulario de Identidad/SEO o Inyectar cuando se envían.
     */
    public static function sanitize_into(&$clean, $input) {
        if (!is_array($input)) return;

        // ─── Identidad & SEO ───
        if (!empty($input['_prontera_identidad_submitted'])) {
            $clean['seo_site_title']         = sanitize_text_field(trim($input['seo_site_title'] ?? ''));
            $clean['seo_site_tagline']       = sanitize_text_field(trim($input['seo_site_tagline'] ?? ''));
            $clean['seo_title_template']     = sanitize_text_field(trim($input['seo_title_template'] ?? '%page% — %site%'));
            $clean['seo_meta_description']   = sanitize_textarea_field(trim($input['seo_meta_description'] ?? ''));
            $clean['seo_keywords']           = sanitize_text_field(trim($input['seo_keywords'] ?? ''));
            $clean['seo_favicon_url']        = esc_url_raw(trim($input['seo_favicon_url'] ?? ''));
            $clean['seo_apple_touch_icon']   = esc_url_raw(trim($input['seo_apple_touch_icon'] ?? ''));
            $clean['seo_theme_color']        = sanitize_hex_color($input['seo_theme_color'] ?? '#0a0a0a') ?: '#0a0a0a';
            $clean['seo_og_image_url']       = esc_url_raw(trim($input['seo_og_image_url'] ?? ''));
            $clean['seo_og_title']           = sanitize_text_field(trim($input['seo_og_title'] ?? ''));
            $clean['seo_og_description']     = sanitize_textarea_field(trim($input['seo_og_description'] ?? ''));
            $tc = sanitize_key($input['seo_twitter_card'] ?? 'summary_large_image');
            $clean['seo_twitter_card']       = in_array($tc, ['summary_large_image', 'summary'], true) ? $tc : 'summary_large_image';
            $clean['seo_robots_index']       = !empty($input['seo_robots_index']);
            $clean['seo_robots_follow']      = !empty($input['seo_robots_follow']);
            $clean['seo_canonical_base']     = esc_url_raw(trim($input['seo_canonical_base'] ?? ''));
            $clean['seo_sitemap_enabled']    = !empty($input['seo_sitemap_enabled']);
            $clean['seo_schema_enabled']     = !empty($input['seo_schema_enabled']);
            $st = sanitize_text_field($input['seo_schema_type'] ?? 'Organization');
            $clean['seo_schema_type']        = in_array($st, ['Organization', 'Store', 'LocalBusiness', 'Person'], true) ? $st : 'Organization';
            $clean['seo_schema_org_name']    = sanitize_text_field(trim($input['seo_schema_org_name'] ?? ''));
            $clean['seo_schema_org_logo']    = esc_url_raw(trim($input['seo_schema_org_logo'] ?? ''));
            $clean['seo_schema_same_as']     = sanitize_textarea_field(trim($input['seo_schema_same_as'] ?? ''));
            $clean['seo_google_verify']      = sanitize_text_field(trim($input['seo_google_verify'] ?? ''));
            $clean['seo_meta_domain_verify'] = sanitize_text_field(trim($input['seo_meta_domain_verify'] ?? ''));

            // Sincronizar nombre y descripción de WP si el administrador lo solicitó explícitamente
            if (!empty($input['seo_sync_wp_identity']) && current_user_can('manage_options')) {
                if ($clean['seo_site_title'] !== '') {
                    update_option('blogname', $clean['seo_site_title']);
                }
                if ($clean['seo_site_tagline'] !== '') {
                    update_option('blogdescription', $clean['seo_site_tagline']);
                }
            }
        }

        // ─── Inyectar (Tracking & Código) ───
        if (!empty($input['_prontera_inyectar_submitted'])) {
            $clean['inject_meta_pixel_enabled'] = !empty($input['inject_meta_pixel_enabled']);
            $clean['inject_meta_pixel_id']      = preg_replace('/[^0-9]/', '', (string) ($input['inject_meta_pixel_id'] ?? ''));
            $clean['inject_ga4_enabled']        = !empty($input['inject_ga4_enabled']);
            $clean['inject_ga4_id']             = preg_replace('/[^A-Za-z0-9_-]/', '', strtoupper(trim((string) ($input['inject_ga4_id'] ?? ''))));
            $clean['inject_gtm_enabled']        = !empty($input['inject_gtm_enabled']);
            $clean['inject_gtm_id']             = preg_replace('/[^A-Za-z0-9_-]/', '', strtoupper(trim((string) ($input['inject_gtm_id'] ?? ''))));
            $clean['inject_clarity_enabled']    = !empty($input['inject_clarity_enabled']);
            $clean['inject_clarity_id']         = preg_replace('/[^A-Za-z0-9_-]/', '', trim((string) ($input['inject_clarity_id'] ?? '')));

            $clean['inject_custom_css_enabled'] = !empty($input['inject_custom_css_enabled']);
            $clean['inject_head_enabled']       = !empty($input['inject_head_enabled']);
            $clean['inject_body_enabled']       = !empty($input['inject_body_enabled']);
            $clean['inject_footer_enabled']     = !empty($input['inject_footer_enabled']);

            // Solo usuarios con unfiltered_html o manage_options pueden guardar código raw
            if (current_user_can('unfiltered_html') || current_user_can('manage_options')) {
                $clean['inject_custom_css'] = wp_strip_all_tags((string) ($input['inject_custom_css'] ?? ''));
                $clean['inject_head_code']  = (string) ($input['inject_head_code'] ?? '');
                $clean['inject_body_code']  = (string) ($input['inject_body_code'] ?? '');
                $clean['inject_footer_code']= (string) ($input['inject_footer_code'] ?? '');
            }
        }

        // ─── Extras de Footer (guardados junto con el formulario de Footer) ───
        if (isset($input['catalogo_beta_footer_style'])) {
            $fs = sanitize_key($input['catalogo_beta_footer_style']);
            $clean['catalogo_beta_footer_style'] = in_array($fs, ['minimal', 'columns', 'centered'], true) ? $fs : 'minimal';
        }
        foreach (['catalogo_beta_footer_instagram', 'catalogo_beta_footer_facebook', 'catalogo_beta_footer_tiktok', 'catalogo_beta_footer_terms_url', 'catalogo_beta_footer_privacy_url', 'catalogo_beta_footer_repentance_url'] as $url_k) {
            if (isset($input[$url_k])) {
                $clean[$url_k] = esc_url_raw(trim($input[$url_k]));
            }
        }
        if (isset($input['catalogo_beta_footer_custom_links'])) {
            $clean['catalogo_beta_footer_custom_links'] = sanitize_textarea_field($input['catalogo_beta_footer_custom_links']);
        }
    }

    /**
     * Resuelve los metadatos SEO efectivos para el request actual (usado por catalogo-beta.php y wp_head).
     */
    public static function get_resolved_seo($opts = null) {
        if (!is_array($opts)) {
            $opts = class_exists('Prontera_Plugin') ? Prontera_Plugin::get_spa_options() : get_option('prontera_spa_options', []);
        }
        $wp_name = trim((string) get_bloginfo('name'));
        $wp_desc = trim((string) get_bloginfo('description'));

        $site_name = trim((string) ($opts['seo_site_title'] ?? '')) !== '' ? trim((string) $opts['seo_site_title']) : $wp_name;
        $tagline   = trim((string) ($opts['seo_site_tagline'] ?? '')) !== '' ? trim((string) $opts['seo_site_tagline']) : $wp_desc;
        $template  = trim((string) ($opts['seo_title_template'] ?? '%page% — %site%'));

        if (is_front_page() || is_home()) {
            $page_title = $tagline !== '' ? ($site_name . ' — ' . $tagline) : $site_name;
        } else {
            $raw_page = function_exists('wp_get_document_title') ? trim((string) get_the_title()) : '';
            if ($raw_page !== '' && strpos($template, '%page%') !== false) {
                $page_title = str_replace(['%page%', '%site%'], [$raw_page, $site_name], $template);
            } else {
                $page_title = $tagline !== '' ? ($site_name . ' — ' . $tagline) : $site_name;
            }
        }

        $meta_desc = trim((string) ($opts['seo_meta_description'] ?? ''));
        if ($meta_desc === '') {
            $meta_desc = $tagline !== '' ? $tagline : $site_name;
        }

        $req_path = (isset($GLOBALS['wp']) && is_object($GLOBALS['wp']) && isset($GLOBALS['wp']->request)) ? trim((string) $GLOBALS['wp']->request, '/') : '';
        $base     = trim((string) ($opts['seo_canonical_base'] ?? ''));
        if ($base !== '') {
            $canonical = rtrim($base, '/') . ($req_path !== '' ? '/' . $req_path . '/' : '/');
        } else {
            $canonical = home_url($req_path !== '' ? '/' . $req_path . '/' : '/');
        }

        $robots_parts = [
            (!isset($opts['seo_robots_index']) || !empty($opts['seo_robots_index'])) ? 'index' : 'noindex',
            (!isset($opts['seo_robots_follow']) || !empty($opts['seo_robots_follow'])) ? 'follow' : 'nofollow',
        ];

        return [
            'site_name'    => $site_name,
            'tagline'      => $tagline,
            'title'        => $page_title,
            'description'  => $meta_desc,
            'keywords'     => trim((string) ($opts['seo_keywords'] ?? '')),
            'favicon'      => trim((string) ($opts['seo_favicon_url'] ?? '')),
            'apple_icon'   => trim((string) ($opts['seo_apple_touch_icon'] ?? '')),
            'theme_color'  => trim((string) ($opts['seo_theme_color'] ?? '#0a0a0a')),
            'og_image'     => trim((string) ($opts['seo_og_image_url'] ?? '')),
            'og_title'     => trim((string) ($opts['seo_og_title'] ?? '')) !== '' ? trim((string) $opts['seo_og_title']) : $page_title,
            'og_desc'      => trim((string) ($opts['seo_og_description'] ?? '')) !== '' ? trim((string) $opts['seo_og_description']) : $meta_desc,
            'twitter_card' => trim((string) ($opts['seo_twitter_card'] ?? 'summary_large_image')),
            'robots'       => implode(', ', $robots_parts),
            'canonical'    => $canonical,
            'schema_on'    => !isset($opts['seo_schema_enabled']) || !empty($opts['seo_schema_enabled']),
            'schema_type'  => trim((string) ($opts['seo_schema_type'] ?? 'Organization')),
            'schema_name'  => trim((string) ($opts['seo_schema_org_name'] ?? '')) !== '' ? trim((string) $opts['seo_schema_org_name']) : $site_name,
            'schema_logo'  => trim((string) ($opts['seo_schema_org_logo'] ?? '')),
            'schema_same'  => trim((string) ($opts['seo_schema_same_as'] ?? '')),
            'google_ver'   => trim((string) ($opts['seo_google_verify'] ?? '')),
            'meta_ver'     => trim((string) ($opts['seo_meta_domain_verify'] ?? '')),
        ];
    }

    public static function filter_document_title($title) {
        if (is_admin()) return $title;
        $opts = get_option('prontera_spa_options', []);
        if (empty($opts['seo_site_title']) && empty($opts['seo_meta_description'])) {
            return $title;
        }
        $seo = self::get_resolved_seo($opts);
        return $seo['title'] ?: $title;
    }

    public static function filter_wp_sitemaps_enabled($enabled) {
        $opts = get_option('prontera_spa_options', []);
        if (isset($opts['seo_sitemap_enabled'])) {
            return !empty($opts['seo_sitemap_enabled']);
        }
        return $enabled;
    }

    /**
     * Emite metadatos SEO, favicon, Open Graph, robots, canonical y JSON-LD en wp_head.
     */
    public static function output_seo_head() {
        if (is_admin()) return;
        $opts = class_exists('Prontera_Plugin') ? Prontera_Plugin::get_spa_options() : get_option('prontera_spa_options', []);
        $seo  = self::get_resolved_seo($opts);
        $spa_already_printed = !empty($GLOBALS['prontera_spa_seo_printed']);

        if (!$spa_already_printed) {
            if ($seo['description'] !== '') {
                echo '<meta name="description" content="' . esc_attr($seo['description']) . '">' . "\n";
            }
            if ($seo['og_title'] !== '') {
                echo '<meta property="og:type" content="website">' . "\n";
                echo '<meta property="og:site_name" content="' . esc_attr($seo['site_name']) . '">' . "\n";
                echo '<meta property="og:title" content="' . esc_attr($seo['og_title']) . '">' . "\n";
                echo '<meta property="og:description" content="' . esc_attr($seo['og_desc']) . '">' . "\n";
                echo '<meta property="og:url" content="' . esc_url($seo['canonical']) . '">' . "\n";
            }
        }

        if ($seo['keywords'] !== '') {
            echo '<meta name="keywords" content="' . esc_attr($seo['keywords']) . '">' . "\n";
        }
        echo '<meta name="robots" content="' . esc_attr($seo['robots']) . '">' . "\n";
        echo '<link rel="canonical" href="' . esc_url($seo['canonical']) . '">' . "\n";

        if ($seo['favicon'] !== '') {
            echo '<link rel="icon" href="' . esc_url($seo['favicon']) . '">' . "\n";
        }
        if ($seo['apple_icon'] !== '') {
            echo '<link rel="apple-touch-icon" href="' . esc_url($seo['apple_icon']) . '">' . "\n";
        }
        if ($seo['og_image'] !== '') {
            echo '<meta property="og:image" content="' . esc_url($seo['og_image']) . '">' . "\n";
            echo '<meta name="twitter:image" content="' . esc_url($seo['og_image']) . '">' . "\n";
        }
        echo '<meta name="twitter:card" content="' . esc_attr($seo['twitter_card']) . '">' . "\n";
        echo '<meta name="twitter:title" content="' . esc_attr($seo['og_title']) . '">' . "\n";
        echo '<meta name="twitter:description" content="' . esc_attr($seo['og_desc']) . '">' . "\n";

        if ($seo['google_ver'] !== '') {
            echo '<meta name="google-site-verification" content="' . esc_attr($seo['google_ver']) . '">' . "\n";
        }
        if ($seo['meta_ver'] !== '') {
            echo '<meta name="facebook-domain-verification" content="' . esc_attr($seo['meta_ver']) . '">' . "\n";
        }

        if ($seo['schema_on']) {
            $schema = [
                '@context' => 'https://schema.org',
                '@type'    => $seo['schema_type'],
                'name'     => $seo['schema_name'],
                'url'      => home_url('/'),
            ];
            if ($seo['description'] !== '') {
                $schema['description'] = $seo['description'];
            }
            if ($seo['schema_logo'] !== '') {
                $schema['logo'] = $seo['schema_logo'];
            } elseif ($seo['og_image'] !== '') {
                $schema['image'] = $seo['og_image'];
            }
            if ($seo['schema_same'] !== '') {
                $same_lines = array_values(array_filter(array_map('trim', preg_split('/\r?\n/', $seo['schema_same']))));
                if (!empty($same_lines)) {
                    $schema['sameAs'] = $same_lines;
                }
            }
            echo '<script type="application/ld+json">' . wp_json_encode($schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . '</script>' . "\n";
        }
    }

    /**
     * Emite CSS personalizado, Tracking Pixels y código <head> en el frontend público.
     */
    public static function output_inject_head() {
        if (is_admin()) return;
        $opts = get_option('prontera_spa_options', []);
        if (!is_array($opts)) return;

        // Evitar duplicar GA4/Meta Pixel/Clarity si Prontera_Analytics ya los está emitiendo en catalogo-beta
        $ka_opts = class_exists('Prontera_Analytics') ? Prontera_Analytics::get_options() : [];
        $ka_on   = !empty($ka_opts['enabled']);

        if (!empty($opts['inject_gtm_enabled']) && !empty($opts['inject_gtm_id'])) {
            $gtm = esc_js(trim($opts['inject_gtm_id']));
            echo "<!-- Prontera Inject: Google Tag Manager -->\n";
            echo "<script>(function(w,d,s,l,i){w[l]=w[l]||[];w[l].push({'gtm.start':new Date().getTime(),event:'gtm.js'});var f=d.getElementsByTagName(s)[0],j=d.createElement(s),dl=l!='dataLayer'?'&l='+l:'';j.async=true;j.src='https://www.googletagmanager.com/gtm.js?id='+i+dl;f.parentNode.insertBefore(j,f);})(window,document,'script','dataLayer','{$gtm}');</script>\n";
        }

        if (!empty($opts['inject_ga4_enabled']) && !empty($opts['inject_ga4_id'])) {
            $ga4 = trim($opts['inject_ga4_id']);
            if (!$ka_on || empty($ka_opts['ga4_id']) || trim($ka_opts['ga4_id']) !== $ga4) {
                $ga4_e = esc_attr($ga4);
                echo "<!-- Prontera Inject: GA4 -->\n";
                echo "<script async src=\"https://www.googletagmanager.com/gtag/js?id={$ga4_e}\"></script>\n";
                echo "<script>window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments);}gtag('js',new Date());gtag('config','" . esc_js($ga4) . "');</script>\n";
            }
        }

        if (!empty($opts['inject_meta_pixel_enabled']) && !empty($opts['inject_meta_pixel_id'])) {
            $px = trim($opts['inject_meta_pixel_id']);
            if (!$ka_on || empty($ka_opts['meta_pixel_id']) || trim($ka_opts['meta_pixel_id']) !== $px) {
                $px_j = esc_js($px);
                echo "<!-- Prontera Inject: Meta Pixel -->\n";
                echo "<script>!function(f,b,e,v,n,t,s){if(f.fbq)return;n=f.fbq=function(){n.callMethod?n.callMethod.apply(n,arguments):n.queue.push(arguments)};if(!f._fbq)f._fbq=n;n.push=n;n.loaded=!0;n.version='2.0';n.queue=[];t=b.createElement(e);t.async=!0;t.src=v;s=b.getElementsByTagName(e)[0];s.parentNode.insertBefore(t,s)}(window,document,'script','https://connect.facebook.net/en_US/fbevents.js');fbq('init','{$px_j}');fbq('track','PageView');</script>\n";
            }
        }

        if (!empty($opts['inject_clarity_enabled']) && !empty($opts['inject_clarity_id'])) {
            $cl = trim($opts['inject_clarity_id']);
            if (!$ka_on || empty($ka_opts['clarity_id']) || trim($ka_opts['clarity_id']) !== $cl) {
                $cl_j = esc_js($cl);
                echo "<!-- Prontera Inject: Microsoft Clarity -->\n";
                echo "<script>(function(c,l,a,r,i,t,y){c[a]=c[a]||function(){(c[a].q=c[a].q||[]).push(arguments)};t=l.createElement(r);t.async=1;t.src='https://www.clarity.ms/tag/'+i;y=l.getElementsByTagName(r)[0];y.parentNode.insertBefore(t,y);})(window,document,'clarity','script','{$cl_j}');</script>\n";
            }
        }

        if (!empty($opts['inject_custom_css_enabled']) && !empty($opts['inject_custom_css'])) {
            echo "<style id=\"prontera-custom-css\">\n" . wp_strip_all_tags($opts['inject_custom_css']) . "\n</style>\n";
        }

        if (!empty($opts['inject_head_enabled']) && !empty($opts['inject_head_code'])) {
            echo "<!-- Prontera Inject: Head -->\n" . $opts['inject_head_code'] . "\n";
        }
    }

    public static function output_inject_body() {
        if (is_admin()) return;
        $opts = get_option('prontera_spa_options', []);
        if (!is_array($opts)) return;

        if (!empty($opts['inject_gtm_enabled']) && !empty($opts['inject_gtm_id'])) {
            $gtm = esc_attr(trim($opts['inject_gtm_id']));
            echo "<noscript><iframe src=\"https://www.googletagmanager.com/ns.html?id={$gtm}\" height=\"0\" width=\"0\" style=\"display:none;visibility:hidden\"></iframe></noscript>\n";
        }
        if (!empty($opts['inject_body_enabled']) && !empty($opts['inject_body_code'])) {
            echo "<!-- Prontera Inject: Body -->\n" . $opts['inject_body_code'] . "\n";
        }
    }

    public static function output_inject_footer() {
        if (is_admin()) return;
        $opts = get_option('prontera_spa_options', []);
        if (!is_array($opts)) return;

        if (!empty($opts['inject_footer_enabled']) && !empty($opts['inject_footer_code'])) {
            echo "<!-- Prontera Inject: Footer -->\n" . $opts['inject_footer_code'] . "\n";
        }
    }

    // ═══════════════════════════════════════════════════════════
    //  ICONOGRAFÍA LINEAL (LUCIDE 16px, STROKE 1.5, CERO EMOJIS)
    // ═══════════════════════════════════════════════════════════

    public static function icon($name, $size = 16) {
        $s = intval($size);
        $paths = [
            'panel-top'     => '<rect x="3" y="3" width="18" height="18" rx="2"/><path d="M3 9h18"/>',
            'layout'        => '<rect x="3" y="3" width="18" height="18" rx="2"/><path d="M3 9h18"/><path d="M9 21V9"/>',
            'panel-bottom'  => '<rect x="3" y="3" width="18" height="18" rx="2"/><path d="M3 15h18"/>',
            'globe'         => '<circle cx="12" cy="12" r="10"/><path d="M12 2a14.5 14.5 0 0 0 0 20 14.5 14.5 0 0 0 0-20"/><path d="M2 12h20"/>',
            'hard-drive'    => '<line x1="22" y1="12" x2="2" y2="12"/><path d="M5.45 5.11 2 12v6a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-6l-3.45-6.89A2 2 0 0 0 16.76 4H7.24a2 2 0 0 0-1.79 1.11z"/><line x1="6" y1="16" x2="6.01" y2="16"/><line x1="10" y1="16" x2="10.01" y2="16"/>',
            'code'          => '<polyline points="16 18 22 12 16 6"/><polyline points="8 6 2 12 8 18"/>',
            'menu'          => '<line x1="4" y1="6" x2="20" y2="6"/><line x1="4" y1="12" x2="20" y2="12"/><line x1="4" y1="18" x2="20" y2="18"/>',
            'sliders'       => '<line x1="4" y1="21" x2="4" y2="14"/><line x1="4" y1="10" x2="4" y2="3"/><line x1="12" y1="21" x2="12" y2="12"/><line x1="12" y1="8" x2="12" y2="3"/><line x1="20" y1="21" x2="20" y2="16"/><line x1="20" y1="12" x2="20" y2="3"/><line x1="2" y1="14" x2="6" y2="14"/><line x1="10" y1="8" x2="14" y2="8"/><line x1="18" y1="16" x2="22" y2="16"/>',
            'layers'        => '<polygon points="12 2 2 7 12 12 22 7 12 2"/><polyline points="2 17 12 22 22 17"/><polyline points="2 12 12 17 22 12"/>',
            'shopping-bag'  => '<path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4z"/><line x1="3" y1="6" x2="21" y2="6"/><path d="M16 10a4 4 0 0 1-8 0"/>',
            'palette'       => '<circle cx="13.5" cy="6.5" r=".5" fill="currentColor"/><circle cx="17.5" cy="10.5" r=".5" fill="currentColor"/><circle cx="8.5" cy="7.5" r=".5" fill="currentColor"/><circle cx="6.5" cy="12.5" r=".5" fill="currentColor"/><path d="M12 2C6.5 2 2 6.5 2 12s4.5 10 10 10c.926 0 1.648-.746 1.648-1.688 0-.437-.18-.835-.437-1.125-.29-.289-.438-.652-.438-1.125a1.64 1.64 0 0 1 1.668-1.668h1.996c3.051 0 5.555-2.503 5.555-5.554C21.965 6.012 17.461 2 12 2z"/>',
            'film'          => '<rect x="2" y="2" width="20" height="20" rx="2.18" ry="2.18"/><line x1="7" y1="2" x2="7" y2="22"/><line x1="17" y1="2" x2="17" y2="22"/><line x1="2" y1="12" x2="22" y2="12"/><line x1="2" y1="7" x2="7" y2="7"/><line x1="2" y1="17" x2="7" y2="17"/><line x1="17" y1="17" x2="22" y2="17"/><line x1="17" y1="7" x2="22" y2="7"/>',
            'image'         => '<rect x="3" y="3" width="18" height="18" rx="2" ry="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/>',
            'users'         => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
            'home'          => '<path d="m3 9 9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/>',
            'bar-chart'     => '<line x1="12" y1="20" x2="12" y2="10"/><line x1="18" y1="20" x2="18" y2="4"/><line x1="6" y1="20" x2="6" y2="16"/>',
            'terminal'      => '<polyline points="4 17 10 11 4 5"/><line x1="12" y1="19" x2="20" y2="19"/>',
            'refresh'       => '<path d="M21 12a9 9 0 0 0-9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/><path d="M3 3v5h5"/><path d="M3 12a9 9 0 0 0 9 9 9.75 9.75 0 0 0 6.74-2.74L21 16"/><path d="M16 16h5v5"/>',
            'external-link' => '<path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/><polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/>',
            'save'          => '<path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/><polyline points="17 21 17 13 7 13 7 21"/><polyline points="7 3 7 8 15 8"/>',
            'chevron-down'  => '<polyline points="6 9 12 15 18 9"/>',
            'chevron-right' => '<polyline points="9 18 15 12 9 6"/>',
            'sidebar-left'  => '<rect x="3" y="3" width="18" height="18" rx="2"/><line x1="9" y1="3" x2="9" y2="21"/>',
            'alert-triangle'=> '<path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/>',
            'search'        => '<circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/>',
            'monitor'       => '<rect x="2" y="3" width="20" height="14" rx="2"/><line x1="8" y1="21" x2="16" y2="21"/><line x1="12" y1="17" x2="12" y2="21"/>',
            'smartphone'    => '<rect x="5" y="2" width="14" height="20" rx="2"/><line x1="12" y1="18" x2="12.01" y2="18"/>',
            'check'         => '<polyline points="20 6 9 17 4 12"/>',
            'play'          => '<polygon points="6 3 20 12 6 21 6 3"/>',
            'ruler'         => '<path d="M21.3 15.3a2.4 2.4 0 0 1 0 3.4l-2.6 2.6a2.4 2.4 0 0 1-3.4 0L2.7 8.7a2.41 2.41 0 0 1 0-3.4l2.6-2.6a2.41 2.41 0 0 1 3.4 0Z"/><path d="m14.5 12.5 2-2"/><path d="m11.5 9.5 2-2"/><path d="m8.5 6.5 2-2"/><path d="m17.5 15.5 2-2"/>',
            'credit-card'   => '<rect x="2" y="5" width="20" height="14" rx="2"/><line x1="2" y1="10" x2="22" y2="10"/>',
            'building'      => '<rect x="4" y="2" width="16" height="20" rx="2"/><path d="M9 22v-4h6v4"/><path d="M8 6h.01"/><path d="M16 6h.01"/><path d="M12 6h.01"/><path d="M12 10h.01"/><path d="M12 14h.01"/><path d="M16 10h.01"/><path d="M16 14h.01"/><path d="M8 10h.01"/><path d="M8 14h.01"/>',
            'tag'           => '<path d="M12 2H2v10l9.29 9.29c.94.94 2.48.94 3.42 0l6.58-6.58c.94-.94.94-2.48 0-3.42L12 2Z"/><path d="M7 7h.01"/>',
            'upload'        => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/>',
            'download'      => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/>',
            'copy'          => '<rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/>',
            'trash'         => '<polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/>',
            'activity'      => '<polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/>',
            'info'          => '<circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/>',
            'plus'          => '<line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/>',
            'x'             => '<line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>',
        ];
        $d = $paths[$name] ?? $paths['sliders'];
        return '<svg class="pn-ico" width="' . $s . '" height="' . $s . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $d . '</svg>';
    }

    // ═══════════════════════════════════════════════════════════
    //  SELECTOR VISUAL INTERACTIVO REUTILIZABLE (BACKED BY SELECT)
    // ═══════════════════════════════════════════════════════════

    /**
     * Renderiza un grupo de tarjetas visuales interactivas respaldado por un <select> real
     * oculto visualmente para mantener 100% de compatibilidad con formularios y JS de preview.
     *
     * @param array $cfg [
     *   'name' => 'prontera_spa_options[key]',
     *   'id' => 'optional-select-id',
     *   'value' => 'current',
     *   'onchange' => 'updateCBPreview()',
     *   'cols' => 3, // 2, 3, 4, 'auto'
     *   'scope' => 'desktop'|'mobile'|'global'|'',
     *   'label' => 'Título de la opción',
     *   'hint' => 'Descripción corta opcional',
     *   'options' => [
     *     'val' => ['title' => '...', 'sub' => '...', 'preview' => '<div ...>', 'replay' => false]
     *   ]
     * ]
     */
    public static function render_visual_select($cfg) {
        $name     = $cfg['name'] ?? '';
        $id       = $cfg['id'] ?? '';
        $current  = (string) ($cfg['value'] ?? '');
        $onchange = $cfg['onchange'] ?? '';
        $cols     = $cfg['cols'] ?? 3;
        $label    = $cfg['label'] ?? '';
        $hint     = $cfg['hint'] ?? '';
        $scope    = $cfg['scope'] ?? '';
        $options  = $cfg['options'] ?? [];
        $uid      = 'pnvp_' . substr(md5($name . '_' . $id), 0, 8);

        $grid_cls = 'pn-vpick-grid';
        if (in_array($cols, [2, 3, 4, 5], true)) {
            $grid_cls .= ' pn-vpick-grid--' . $cols;
        }

        ob_start();
        ?>
        <div class="pn-vpick" id="<?php echo esc_attr($uid); ?>" data-vpick="1">
            <?php if ($label !== ''): ?>
                <div class="pn-vpick-head">
                    <span class="pn-vpick-label"><?php echo esc_html($label); ?></span>
                    <?php if ($scope !== ''): ?>
                        <?php echo self::scope_badge($scope); ?>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
            <?php if ($hint !== ''): ?>
                <p class="pn-vpick-hint"><?php echo esc_html($hint); ?></p>
            <?php endif; ?>

            <select class="pn-sr-select"
                    <?php if ($id !== '') echo 'id="' . esc_attr($id) . '"'; ?>
                    name="<?php echo esc_attr($name); ?>"
                    <?php if ($onchange !== '') echo 'onchange="' . esc_attr($onchange) . '"'; ?>>
                <?php foreach ($options as $val => $opt): ?>
                    <option value="<?php echo esc_attr((string)$val); ?>" <?php selected($current, (string)$val); ?>>
                        <?php echo esc_html($opt['title'] ?? (string)$val); ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <div class="<?php echo esc_attr($grid_cls); ?>" role="radiogroup" aria-label="<?php echo esc_attr($label); ?>">
                <?php foreach ($options as $val => $opt):
                    $is_act = ((string)$current === (string)$val);
                    $has_replay = !empty($opt['replay']);
                ?>
                    <div class="pn-vpick-card<?php echo $is_act ? ' is-active' : ''; ?>"
                         role="radio"
                         tabindex="0"
                         aria-checked="<?php echo $is_act ? 'true' : 'false'; ?>"
                         data-val="<?php echo esc_attr((string)$val); ?>"
                         onclick="pronteraVpickSelect(this)"
                         onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();pronteraVpickSelect(this);}">
                        <div class="pn-vpick-preview<?php echo $has_replay ? ' pn-vpick-preview--anim' : ''; ?>">
                            <?php echo $opt['preview'] ?? ''; ?>
                            <?php if ($has_replay): ?>
                                <button type="button" class="pn-replay-btn" title="Probar animación" onclick="event.stopPropagation(); pronteraReplayCard(this);">
                                    <?php echo self::icon('play', 12); ?> Probar
                                </button>
                            <?php endif; ?>
                        </div>
                        <div class="pn-vpick-meta">
                            <span class="pn-vpick-title"><?php echo esc_html($opt['title'] ?? (string)$val); ?></span>
                            <span class="pn-vpick-check" aria-hidden="true"><?php echo self::icon('check', 12); ?></span>
                        </div>
                        <?php if (!empty($opt['sub'])): ?>
                            <div class="pn-vpick-sub"><?php echo esc_html($opt['sub']); ?></div>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php
        return ob_get_clean();
    }

    /**
     * Etiqueta sobria de alcance de dispositivo (Desktop / Móvil / Ambos).
     */
    public static function scope_badge($scope) {
        $map = [
            'desktop' => ['icon' => 'monitor',    'label' => 'Desktop'],
            'mobile'  => ['icon' => 'smartphone', 'label' => 'Móvil'],
            'both'    => ['icon' => 'layers',     'label' => 'Desktop y móvil'],
            'global'  => ['icon' => 'globe',      'label' => 'Todo el sitio'],
        ];
        $item = $map[$scope] ?? ['icon' => 'layers', 'label' => ucfirst((string)$scope)];
        return '<span class="pn-scope pn-scope--' . esc_attr($scope) . '">' . self::icon($item['icon'], 12) . '<span>' . esc_html($item['label']) . '</span></span>';
    }

    // ═══════════════════════════════════════════════════════════
    //  SISTEMA DE ESTILOS UNSLOP (GRAPHITE RAMP + SIDEBAR + PICKERS)
    // ═══════════════════════════════════════════════════════════

    public static function render_styles() {
        ?>
        <style id="prontera-unslop-design-system">
            :root {
                --pn-bg-sidebar: #0f0f10;
                --pn-bg-page: #141415;
                --pn-bg-surface: #19191b;
                --pn-bg-raised: #232325;
                --pn-bg-hover: #2a2a2d;
                --pn-border: rgba(237, 237, 237, 0.08);
                --pn-border-strong: rgba(237, 237, 237, 0.14);
                --pn-text: #ededed;
                --pn-text-2: #a1a1aa;
                --pn-text-3: #71717a;
                --pn-accent: #d4af5a;
                --pn-accent-soft: rgba(212, 175, 90, 0.12);
                --pn-accent-border: rgba(212, 175, 90, 0.36);
                --pn-primary-bg: #ededed;
                --pn-primary-ink: #0f0f10;
                --pn-ok: #34d399;
                --pn-ok-soft: rgba(52, 211, 153, 0.12);
                --pn-warn: #f59e0b;
                --pn-warn-soft: rgba(245, 158, 11, 0.12);
                --pn-err: #f87171;
                --pn-err-soft: rgba(248, 113, 113, 0.12);
                --pn-radius-panel: 14px;
                --pn-radius-card: 12px;
                --pn-radius-ctrl: 8px;
                --pn-radius-sm: 6px;
                --pn-ease: cubic-bezier(0.22, 1, 0.36, 1);
                --pn-font: Inter, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
                --pn-mono: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
            }

            /* Reset del lienzo WP Admin a rampa Graphite */
            body.wp-admin,
            #wpbody,
            #wpbody-content,
            #wpcontent,
            #wpwrap {
                background-color: var(--pn-bg-page) !important;
                color: var(--pn-text) !important;
            }
            #wpcontent { padding-left: 0 !important; }
            #wpbody-content { padding-bottom: 84px !important; }

            .koux-admin-wrap {
                margin: 0 !important;
                padding: 0 !important;
                color: var(--pn-text);
                font-family: var(--pn-font);
                font-size: 13px;
                line-height: 1.5;
                -webkit-font-smoothing: antialiased;
            }
            .koux-admin-wrap * { box-sizing: border-box; }
            .pn-ico { display: inline-block; vertical-align: middle; flex-shrink: 0; }

            /* ─── Shell Principal con Sidebar Izquierdo ─── */
            .pn-shell {
                display: flex;
                min-height: calc(100vh - 32px);
                width: 100%;
                background: var(--pn-bg-page);
            }

            .pn-sidebar {
                width: 256px;
                flex-shrink: 0;
                background: var(--pn-bg-sidebar);
                border-right: 1px solid var(--pn-border);
                display: flex;
                flex-direction: column;
                position: sticky;
                top: 32px;
                height: calc(100vh - 32px);
                transition: width 180ms var(--pn-ease), transform 180ms var(--pn-ease);
                z-index: 40;
            }
            .pn-shell.is-collapsed .pn-sidebar { width: 64px; }
            .pn-shell.is-collapsed .pn-brand-text,
            .pn-shell.is-collapsed .pn-nav-label,
            .pn-shell.is-collapsed .pn-nav-caret,
            .pn-shell.is-collapsed .pn-nav-children,
            .pn-shell.is-collapsed .pn-sidebar-section-label,
            .pn-shell.is-collapsed .pn-sidebar-footer-meta { display: none !important; }
            .pn-shell.is-collapsed .pn-nav-trigger,
            .pn-shell.is-collapsed .pn-nav-link { justify-content: center; padding: 0; }
            .pn-shell.is-collapsed .pn-brand { justify-content: center; padding: 12px 8px; }

            .pn-brand {
                height: 56px;
                padding: 0 16px;
                border-bottom: 1px solid var(--pn-border);
                display: flex;
                align-items: center;
                justify-content: space-between;
                gap: 8px;
                flex-shrink: 0;
            }
            .pn-brand-left { display: flex; align-items: center; gap: 10px; min-width: 0; }
            .pn-brand-mark {
                width: 24px;
                height: 24px;
                border-radius: 6px;
                background: var(--pn-bg-raised);
                border: 1px solid var(--pn-border-strong);
                color: var(--pn-text);
                display: inline-flex;
                align-items: center;
                justify-content: center;
                font-size: 12px;
                font-weight: 600;
                flex-shrink: 0;
            }
            .pn-brand-text { display: flex; flex-direction: column; min-width: 0; }
            .pn-brand-name { font-size: 13px; font-weight: 600; color: var(--pn-text); line-height: 1.2; white-space: nowrap; }
            .pn-brand-ver { font-size: 11px; color: var(--pn-text-3); font-family: var(--pn-mono); font-variant-numeric: tabular-nums; }

            .pn-collapse-btn {
                width: 28px;
                height: 28px;
                border-radius: var(--pn-radius-sm);
                border: 1px solid transparent;
                background: transparent;
                color: var(--pn-text-2);
                cursor: pointer;
                display: inline-flex;
                align-items: center;
                justify-content: center;
                transition: background-color 140ms var(--pn-ease), color 140ms var(--pn-ease);
            }
            .pn-collapse-btn:hover { background: var(--pn-bg-raised); color: var(--pn-text); }

            .pn-nav-scroll {
                flex: 1;
                overflow-y: auto;
                padding: 12px 10px 20px;
                scrollbar-width: thin;
                scrollbar-color: rgba(237,237,237,0.12) transparent;
            }
            .pn-sidebar-section-label {
                font-size: 11px;
                font-weight: 500;
                color: var(--pn-text-3);
                padding: 16px 10px 6px;
                letter-spacing: 0;
            }
            .pn-sidebar-section-label:first-child { padding-top: 4px; }

            .pn-nav-group { margin-bottom: 2px; }
            .pn-nav-trigger,
            .pn-nav-link {
                width: 100%;
                height: 34px;
                padding: 0 10px;
                border-radius: var(--pn-radius-ctrl);
                border: 1px solid transparent;
                background: transparent;
                color: var(--pn-text-2);
                font-size: 13px;
                font-weight: 400;
                text-decoration: none;
                display: flex;
                align-items: center;
                gap: 10px;
                cursor: pointer;
                text-align: left;
                transition: background-color 140ms var(--pn-ease), color 140ms var(--pn-ease), border-color 140ms var(--pn-ease);
            }
            .pn-nav-trigger:hover,
            .pn-nav-link:hover {
                background: var(--pn-bg-surface);
                color: var(--pn-text);
            }
            .pn-nav-link.is-active,
            .pn-nav-trigger.is-active {
                background: var(--pn-bg-raised);
                color: var(--pn-text);
                border-color: var(--pn-border);
                font-weight: 500;
            }
            .pn-nav-link.is-active .pn-ico,
            .pn-nav-trigger.is-active .pn-ico { color: var(--pn-accent); }
            .pn-nav-label { flex: 1; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
            .pn-nav-caret { color: var(--pn-text-3); transition: transform 160ms var(--pn-ease); display: inline-flex; }
            .pn-nav-group.is-open > .pn-nav-trigger .pn-nav-caret { transform: rotate(90deg); }

            .pn-nav-children {
                display: none;
                flex-direction: column;
                gap: 2px;
                margin: 2px 0 6px 17px;
                padding-left: 12px;
                border-left: 1px solid var(--pn-border);
            }
            .pn-nav-group.is-open > .pn-nav-children { display: flex; }

            .pn-nav-sublink {
                height: 32px;
                padding: 0 10px;
                border-radius: var(--pn-radius-sm);
                border: 1px solid transparent;
                color: var(--pn-text-2);
                font-size: 12.5px;
                font-weight: 400;
                text-decoration: none;
                display: flex;
                align-items: center;
                justify-content: space-between;
                gap: 8px;
                transition: background-color 140ms var(--pn-ease), color 140ms var(--pn-ease), border-color 140ms var(--pn-ease);
            }
            .pn-nav-sublink:hover { background: var(--pn-bg-surface); color: var(--pn-text); }
            .pn-nav-sublink.is-active {
                background: var(--pn-bg-raised);
                color: var(--pn-text);
                border-color: var(--pn-border);
                font-weight: 500;
            }
            .pn-nav-sublink.is-active::before {
                content: '';
                width: 4px;
                height: 4px;
                border-radius: 50%;
                background: var(--pn-accent);
                margin-right: 4px;
                flex-shrink: 0;
            }
            .pn-nav-sublink-text { flex: 1; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }

            .pn-sidebar-footer {
                padding: 12px;
                border-top: 1px solid var(--pn-border);
                display: flex;
                flex-direction: column;
                gap: 6px;
                flex-shrink: 0;
            }
            .pn-sidebar-footer-meta {
                display: flex;
                align-items: center;
                justify-content: space-between;
                font-size: 11px;
                color: var(--pn-text-3);
                padding: 0 4px;
            }
            .pn-status-dot {
                width: 6px;
                height: 6px;
                border-radius: 50%;
                background: var(--pn-ok);
                display: inline-block;
                margin-right: 6px;
            }
            .pn-status-dot--muted { background: var(--pn-text-3); }

            /* ─── Área Principal & Topbar ─── */
            .pn-main {
                flex: 1;
                min-width: 0;
                display: flex;
                flex-direction: column;
            }

            .pn-topbar {
                height: 56px;
                padding: 0 24px;
                background: var(--pn-bg-page);
                border-bottom: 1px solid var(--pn-border);
                display: flex;
                align-items: center;
                justify-content: space-between;
                gap: 16px;
                position: sticky;
                top: 32px;
                z-index: 30;
            }
            .pn-topbar-left { display: flex; align-items: center; gap: 12px; min-width: 0; }
            .pn-mobile-menu-btn {
                display: none;
                width: 34px;
                height: 34px;
                border-radius: var(--pn-radius-ctrl);
                border: 1px solid var(--pn-border);
                background: var(--pn-bg-surface);
                color: var(--pn-text);
                align-items: center;
                justify-content: center;
                cursor: pointer;
            }
            .pn-breadcrumb {
                display: flex;
                align-items: center;
                gap: 8px;
                min-width: 0;
                font-size: 13px;
            }
            .pn-bc-parent { color: var(--pn-text-2); white-space: nowrap; }
            .pn-bc-sep { color: var(--pn-text-3); }
            .pn-bc-current { color: var(--pn-text); font-weight: 500; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }

            .pn-topbar-actions { display: flex; align-items: center; gap: 8px; flex-shrink: 0; }

            .pn-btn {
                height: 34px;
                padding: 0 12px;
                border-radius: var(--pn-radius-ctrl);
                border: 1px solid var(--pn-border-strong);
                background: var(--pn-bg-surface);
                color: var(--pn-text);
                font-size: 12.5px;
                font-weight: 500;
                font-family: inherit;
                text-decoration: none;
                display: inline-flex;
                align-items: center;
                gap: 6px;
                cursor: pointer;
                white-space: nowrap;
                transition: background-color 140ms var(--pn-ease), border-color 140ms var(--pn-ease), color 140ms var(--pn-ease), transform 120ms var(--pn-ease);
            }
            .pn-btn:hover { background: var(--pn-bg-raised); color: var(--pn-text); border-color: rgba(237,237,237,0.22); }
            .pn-btn:active { transform: scale(0.98); }
            .pn-btn:focus-visible { outline: none; box-shadow: 0 0 0 2px rgba(212, 175, 90, 0.45); }

            .pn-btn--primary {
                background: var(--pn-primary-bg);
                color: var(--pn-primary-ink) !important;
                border-color: var(--pn-primary-bg);
            }
            .pn-btn--primary:hover { background: #dcdcdc; border-color: #dcdcdc; color: var(--pn-primary-ink) !important; }
            .pn-btn--danger {
                background: var(--pn-err-soft);
                color: var(--pn-err) !important;
                border-color: rgba(248, 113, 113, 0.25);
            }
            .pn-btn--danger:hover { background: rgba(248, 113, 113, 0.2); border-color: rgba(248, 113, 113, 0.4); }

            .pn-kbd {
                font-family: var(--pn-mono);
                font-size: 10.5px;
                font-weight: 500;
                padding: 1px 5px;
                border-radius: 4px;
                background: rgba(15, 15, 16, 0.14);
                border: 1px solid rgba(15, 15, 16, 0.16);
                color: inherit;
                letter-spacing: 0;
            }
            .pn-btn:not(.pn-btn--primary) .pn-kbd {
                background: var(--pn-bg-raised);
                border-color: var(--pn-border);
                color: var(--pn-text-2);
            }

            /* ─── Contenido del Workspace ─── */
            .pn-workspace {
                padding: 24px;
                width: 100%;
                max-width: 1560px;
            }
            .pn-page-header {
                margin-bottom: 20px;
                display: flex;
                align-items: flex-end;
                justify-content: space-between;
                flex-wrap: wrap;
                gap: 12px;
            }
            .pn-page-title {
                margin: 0;
                font-size: 20px;
                font-weight: 500;
                color: var(--pn-text);
                letter-spacing: -0.015em;
                line-height: 1.25;
            }
            .pn-page-desc {
                margin: 4px 0 0;
                font-size: 13px;
                color: var(--pn-text-2);
                max-width: 760px;
            }

            /* Sub-switcher horizontal limpio para sub-módulos (Páginas visibles / WooCommerce / Sistema) */
            .pn-subtabs {
                display: flex;
                align-items: center;
                gap: 4px;
                padding: 4px;
                background: var(--pn-bg-sidebar);
                border: 1px solid var(--pn-border);
                border-radius: 10px;
                margin-bottom: 20px;
                overflow-x: auto;
                scrollbar-width: none;
            }
            .pn-subtabs::-webkit-scrollbar { display: none; }
            .pn-subtab {
                height: 32px;
                padding: 0 12px;
                border-radius: var(--pn-radius-sm);
                border: 1px solid transparent;
                color: var(--pn-text-2);
                font-size: 12.5px;
                font-weight: 400;
                text-decoration: none;
                display: inline-flex;
                align-items: center;
                gap: 8px;
                white-space: nowrap;
                transition: background-color 140ms var(--pn-ease), color 140ms var(--pn-ease), border-color 140ms var(--pn-ease);
            }
            .pn-subtab:hover { background: var(--pn-bg-surface); color: var(--pn-text); }
            .pn-subtab.is-active {
                background: var(--pn-bg-raised);
                color: var(--pn-text);
                border-color: var(--pn-border-strong);
                font-weight: 500;
            }
            .pn-subtab.is-active .pn-ico { color: var(--pn-accent); }
            .pn-subtab-meta {
                font-family: var(--pn-mono);
                font-size: 11px;
                color: var(--pn-text-3);
                font-variant-numeric: tabular-nums;
            }

            /* ─── Cards y Formularios Sobrios ─── */
            .pn-card,
            .koux-admin-wrap .card,
            .koux-admin-wrap .cb-admin-section,
            .koux-admin-wrap .pn-unified-card,
            .koux-admin-wrap .v-panel-card,
            .koux-admin-wrap .n-panel-card {
                background: var(--pn-bg-surface) !important;
                border: 1px solid var(--pn-border) !important;
                border-radius: var(--pn-radius-card) !important;
                padding: 20px !important;
                margin: 0 0 20px 0 !important;
                max-width: 100% !important;
                color: var(--pn-text) !important;
                box-shadow: none !important;
            }
            .pn-card-header {
                display: flex;
                align-items: center;
                justify-content: space-between;
                gap: 12px;
                padding-bottom: 12px;
                margin-bottom: 16px;
                border-bottom: 1px solid var(--pn-border);
            }
            .pn-card-title {
                margin: 0;
                font-size: 14px;
                font-weight: 500;
                color: var(--pn-text);
                display: inline-flex;
                align-items: center;
                gap: 8px;
            }
            .pn-card-sub {
                margin: 2px 0 0;
                font-size: 12px;
                color: var(--pn-text-2);
            }

            .pn-grid { display: grid; gap: 16px; }
            .pn-grid--2 { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .pn-grid--3 { grid-template-columns: repeat(3, minmax(0, 1fr)); }
            .pn-grid--4 { grid-template-columns: repeat(4, minmax(0, 1fr)); }
            @media (max-width: 900px) {
                .pn-grid--2, .pn-grid--3, .pn-grid--4 { grid-template-columns: 1fr; }
            }

            .pn-field { display: flex; flex-direction: column; gap: 6px; }
            .pn-field label {
                font-size: 12px;
                font-weight: 500;
                color: var(--pn-text-2);
                display: flex;
                align-items: center;
                justify-content: space-between;
                gap: 8px;
            }
            .pn-field-hint { font-size: 11.5px; color: var(--pn-text-3); line-height: 1.4; margin: 0; }

            .koux-admin-wrap input[type="text"],
            .koux-admin-wrap input[type="number"],
            .koux-admin-wrap input[type="url"],
            .koux-admin-wrap input[type="email"],
            .koux-admin-wrap select,
            .koux-admin-wrap textarea {
                background: var(--pn-bg-raised) !important;
                border: 1px solid var(--pn-border-strong) !important;
                color: var(--pn-text) !important;
                border-radius: var(--pn-radius-ctrl) !important;
                padding: 8px 12px !important;
                font-size: 13px !important;
                font-family: var(--pn-font);
                transition: border-color 140ms var(--pn-ease), box-shadow 140ms var(--pn-ease) !important;
                box-shadow: none !important;
            }
            .koux-admin-wrap textarea.pn-code-area {
                font-family: var(--pn-mono) !important;
                font-size: 12px !important;
                line-height: 1.55 !important;
                background: var(--pn-bg-sidebar) !important;
            }
            .koux-admin-wrap input:focus,
            .koux-admin-wrap select:focus,
            .koux-admin-wrap textarea:focus {
                border-color: var(--pn-accent-border) !important;
                outline: none !important;
                box-shadow: 0 0 0 2px rgba(212, 175, 90, 0.2) !important;
            }

            /* Switch limpio */
            .pn-switch-row {
                display: flex;
                align-items: center;
                justify-content: space-between;
                gap: 12px;
                padding: 12px 14px;
                background: var(--pn-bg-page);
                border: 1px solid var(--pn-border);
                border-radius: var(--pn-radius-ctrl);
            }
            .pn-switch-meta { display: flex; flex-direction: column; gap: 2px; min-width: 0; }
            .pn-switch-title { font-size: 13px; font-weight: 500; color: var(--pn-text); display: inline-flex; align-items: center; gap: 8px; flex-wrap: wrap; }
            .pn-switch-desc { font-size: 11.5px; color: var(--pn-text-3); }

            .pn-toggle { position: relative; width: 38px; height: 22px; flex-shrink: 0; display: inline-block; }
            .pn-toggle input { opacity: 0; width: 0; height: 0; position: absolute; }
            .pn-toggle-track {
                position: absolute;
                inset: 0;
                border-radius: 11px;
                background: var(--pn-bg-raised);
                border: 1px solid var(--pn-border-strong);
                cursor: pointer;
                transition: background-color 140ms var(--pn-ease), border-color 140ms var(--pn-ease);
            }
            .pn-toggle-track::before {
                content: '';
                position: absolute;
                left: 2px;
                top: 2px;
                width: 16px;
                height: 16px;
                border-radius: 50%;
                background: var(--pn-text-2);
                transition: transform 140ms var(--pn-ease), background-color 140ms var(--pn-ease);
            }
            .pn-toggle input:checked + .pn-toggle-track {
                background: var(--pn-accent);
                border-color: var(--pn-accent);
            }
            .pn-toggle input:checked + .pn-toggle-track::before {
                transform: translateX(16px);
                background: var(--pn-bg-sidebar);
            }

            /* Scope Badges (Desktop / Móvil / Global) */
            .pn-scope {
                display: inline-flex;
                align-items: center;
                gap: 4px;
                height: 22px;
                padding: 0 8px;
                border-radius: var(--pn-radius-sm);
                border: 1px solid var(--pn-border);
                background: var(--pn-bg-page);
                color: var(--pn-text-2);
                font-size: 11px;
                font-weight: 400;
                white-space: nowrap;
            }
            .pn-scope .pn-ico { color: var(--pn-text-3); }

            /* Alertas semánticas sobrias */
            .pn-alert {
                display: flex;
                align-items: flex-start;
                gap: 12px;
                padding: 12px 16px;
                border-radius: var(--pn-radius-ctrl);
                border: 1px solid var(--pn-border);
                background: var(--pn-bg-surface);
                margin-bottom: 20px;
                font-size: 12.5px;
                color: var(--pn-text-2);
            }
            .pn-alert strong { color: var(--pn-text); font-weight: 500; }
            .pn-alert--warn { border-color: rgba(245, 158, 11, 0.28); background: rgba(245, 158, 11, 0.06); }
            .pn-alert--warn .pn-ico { color: var(--pn-warn); margin-top: 2px; }
            .pn-alert--ok { border-color: rgba(52, 211, 153, 0.28); background: rgba(52, 211, 153, 0.06); }
            .pn-alert--ok .pn-ico { color: var(--pn-ok); margin-top: 2px; }
            .pn-alert--err { border-color: rgba(248, 113, 113, 0.28); background: rgba(248, 113, 113, 0.06); }
            .pn-alert--err .pn-ico { color: var(--pn-err); margin-top: 2px; }

            /* ─── Selector Visual Interactivo (.pn-vpick) ─── */
            .pn-sr-select { display: none !important; }
            .pn-vpick { display: flex; flex-direction: column; gap: 8px; width: 100%; }
            .pn-vpick-head { display: flex; align-items: center; justify-content: space-between; gap: 8px; }
            .pn-vpick-label { font-size: 12px; font-weight: 500; color: var(--pn-text-2); }
            .pn-vpick-hint { font-size: 11.5px; color: var(--pn-text-3); margin: -4px 0 2px; }

            .pn-vpick-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(156px, 1fr)); gap: 8px; }
            .pn-vpick-grid--2 { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .pn-vpick-grid--3 { grid-template-columns: repeat(3, minmax(0, 1fr)); }
            .pn-vpick-grid--4 { grid-template-columns: repeat(4, minmax(0, 1fr)); }
            .pn-vpick-grid--5 { grid-template-columns: repeat(5, minmax(0, 1fr)); }
            @media (max-width: 780px) {
                .pn-vpick-grid--3, .pn-vpick-grid--4, .pn-vpick-grid--5 { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            }

            .pn-vpick-card {
                background: var(--pn-bg-page);
                border: 1px solid var(--pn-border);
                border-radius: 10px;
                padding: 8px;
                display: flex;
                flex-direction: column;
                gap: 8px;
                cursor: pointer;
                user-select: none;
                transition: background-color 140ms var(--pn-ease), border-color 140ms var(--pn-ease);
            }
            .pn-vpick-card:hover { background: var(--pn-bg-raised); border-color: var(--pn-border-strong); }
            .pn-vpick-card:focus-visible { outline: none; box-shadow: 0 0 0 2px rgba(212, 175, 90, 0.45); }
            .pn-vpick-card.is-active {
                background: var(--pn-bg-raised);
                border-color: var(--pn-accent-border);
            }
            .pn-vpick-preview {
                position: relative;
                height: 58px;
                background: var(--pn-bg-sidebar);
                border: 1px solid var(--pn-border);
                border-radius: 6px;
                display: flex;
                align-items: center;
                justify-content: center;
                padding: 6px;
                overflow: hidden;
            }
            .pn-vpick-preview--anim {
                height: 76px;
                padding-bottom: 28px;
            }
            .pn-vpick-meta {
                display: flex;
                align-items: center;
                justify-content: space-between;
                gap: 6px;
                padding: 0 2px;
            }
            .pn-vpick-title { font-size: 12px; font-weight: 500; color: var(--pn-text); line-height: 1.25; }
            .pn-vpick-check {
                width: 16px;
                height: 16px;
                border-radius: 4px;
                border: 1px solid var(--pn-border-strong);
                display: inline-flex;
                align-items: center;
                justify-content: center;
                color: transparent;
                flex-shrink: 0;
                transition: background-color 140ms var(--pn-ease), border-color 140ms var(--pn-ease), color 140ms var(--pn-ease);
            }
            .pn-vpick-card.is-active .pn-vpick-check {
                background: var(--pn-accent);
                border-color: var(--pn-accent);
                color: var(--pn-bg-sidebar);
            }
            .pn-vpick-sub { font-size: 11px; color: var(--pn-text-3); padding: 0 2px; line-height: 1.3; margin-top: -4px; }

            .pn-replay-btn {
                position: absolute;
                right: 4px;
                bottom: 4px;
                height: 20px;
                padding: 0 6px;
                border-radius: 4px;
                border: 1px solid var(--pn-border-strong);
                background: rgba(15, 15, 16, 0.88);
                color: var(--pn-text-2);
                font-size: 10px;
                font-weight: 500;
                display: inline-flex;
                align-items: center;
                gap: 3px;
                cursor: pointer;
                transition: color 140ms var(--pn-ease), border-color 140ms var(--pn-ease);
            }
            .pn-replay-btn:hover { color: var(--pn-text); border-color: var(--pn-accent-border); }

            /* Mini-wireframes dentro de .pn-vpick-preview */
            .pn-wf-grid { display: grid; gap: 3px; width: 72px; height: 38px; }
            .pn-wf-cell { background: #2c2c30; border: 1px solid rgba(237,237,237,0.1); border-radius: 3px; }
            .pn-vpick-card.is-active .pn-wf-cell { background: rgba(212, 175, 90, 0.22); border-color: rgba(212, 175, 90, 0.45); }
            .pn-wf-phone { width: 26px; height: 42px; border: 1px solid rgba(237,237,237,0.22); border-radius: 5px; padding: 3px; display: grid; gap: 2px; background: #141415; }
            .pn-wf-ratio { border: 1px solid rgba(237,237,237,0.28); background: rgba(237,237,237,0.06); border-radius: 3px; display: flex; align-items: center; justify-content: center; font-family: var(--pn-mono); font-size: 9px; color: var(--pn-text-2); }
            .pn-vpick-card.is-active .pn-wf-ratio { border-color: var(--pn-accent); background: var(--pn-accent-soft); color: var(--pn-text); }

            /* Animaciones de demostración (solo activas en hover o al pulsar Probar) */
            @keyframes pnDemoPulse { 0%, 100% { transform: scale(1); } 50% { transform: scale(1.06); } }
            @keyframes pnDemoBounce { 0%, 100% { transform: translateY(0); } 45% { transform: translateY(-5px); } }
            @keyframes pnDemoFadeUp { 0% { opacity: 0; transform: translateY(8px); } 100% { opacity: 1; transform: translateY(0); } }
            @keyframes pnDemoExpand { 0% { opacity: 0.3; transform: scale(0.75); } 100% { opacity: 1; transform: scale(1); } }
            @keyframes pnDemoSlideUp { 0% { opacity: 0.3; transform: translateY(14px); } 100% { opacity: 1; transform: translateY(0); } }
            @keyframes pnDemoGlowRing { 0%, 100% { box-shadow: 0 0 0 0 rgba(212, 175, 90, 0); } 50% { box-shadow: 0 0 0 4px rgba(212, 175, 90, 0.35); } }
            .pn-vpick-card:hover .pn-demo-pulse, .pn-vpick-card.is-replaying .pn-demo-pulse { animation: pnDemoPulse 520ms var(--pn-ease) 1; }
            .pn-vpick-card:hover .pn-demo-bounce, .pn-vpick-card.is-replaying .pn-demo-bounce { animation: pnDemoBounce 480ms var(--pn-ease) 1; }
            .pn-vpick-card:hover .pn-demo-fadeup, .pn-vpick-card.is-replaying .pn-demo-fadeup { animation: pnDemoFadeUp 420ms var(--pn-ease) 1; }
            .pn-vpick-card:hover .pn-demo-expand, .pn-vpick-card.is-replaying .pn-demo-expand { animation: pnDemoExpand 380ms var(--pn-ease) 1; }
            .pn-vpick-card:hover .pn-demo-slideup, .pn-vpick-card.is-replaying .pn-demo-slideup { animation: pnDemoSlideUp 380ms var(--pn-ease) 1; }
            .pn-vpick-card:hover .pn-demo-glow, .pn-vpick-card.is-replaying .pn-demo-glow { animation: pnDemoGlowRing 560ms var(--pn-ease) 1; }

            /* ─── Armonización Unslop sobre módulos existentes (cero azul/violeta/neón) ─── */
            .koux-admin-wrap .cb-sticky-toolbar {
                background: var(--pn-bg-surface) !important;
                border: 1px solid var(--pn-border) !important;
                border-radius: var(--pn-radius-card) !important;
                top: 96px !important;
                z-index: 20 !important;
            }
            .koux-admin-wrap .cb-admin-section h3 {
                color: var(--pn-text) !important;
                font-size: 14px !important;
                font-weight: 500 !important;
                text-transform: none !important;
                letter-spacing: 0 !important;
                border-bottom: 1px solid var(--pn-border) !important;
            }
            .koux-admin-wrap .cb-device-card,
            .koux-admin-wrap .cb-snippet-box,
            .koux-admin-wrap .cb-sim-outer,
            .koux-admin-wrap .prontera-collapsible-picker,
            .koux-admin-wrap .pcp-header,
            .koux-admin-wrap .pcp-body,
            .koux-admin-wrap .pcp-card,
            .koux-admin-wrap .cb-vcard,
            .koux-admin-wrap .n-admin-container,
            .koux-admin-wrap .n-nav-bar,
            .koux-admin-wrap .n-member-card-edit,
            .koux-admin-wrap #n-live-preview-box,
            .koux-admin-wrap .v-admin-container,
            .koux-admin-wrap .px-admin-container {
                background: var(--pn-bg-page) !important;
                border-color: var(--pn-border) !important;
                box-shadow: none !important;
            }
            .koux-admin-wrap .cb-vcard,
            .koux-admin-wrap .pcp-card {
                border-radius: 10px !important;
            }
            .koux-admin-wrap .cb-vcard:hover,
            .koux-admin-wrap .pcp-card:hover {
                background: var(--pn-bg-raised) !important;
                border-color: var(--pn-border-strong) !important;
            }
            .koux-admin-wrap .cb-vcard.active,
            .koux-admin-wrap .pcp-card.active {
                background: var(--pn-bg-raised) !important;
                border-color: var(--pn-accent-border) !important;
                box-shadow: none !important;
            }
            .koux-admin-wrap .cb-vcard.active .cb-vcard-badge,
            .koux-admin-wrap .pcp-card.active .pcp-card-badge,
            .koux-admin-wrap .pcp-current-badge {
                background: var(--pn-accent-soft) !important;
                color: var(--pn-accent) !important;
                border-color: var(--pn-accent-border) !important;
                text-transform: none !important;
                letter-spacing: 0 !important;
            }
            .koux-admin-wrap .cb-toggle input:checked + .cb-toggle-slider {
                background: var(--pn-accent) !important;
            }
            .koux-admin-wrap .cb-save-btn {
                background: var(--pn-primary-bg) !important;
                color: var(--pn-primary-ink) !important;
                border: 1px solid var(--pn-primary-bg) !important;
                border-radius: var(--pn-radius-ctrl) !important;
                font-weight: 500 !important;
            }
            .koux-admin-wrap .cb-save-btn:hover { background: #dcdcdc !important; }
            .koux-admin-wrap .pn-quick-nav-bar {
                background: var(--pn-bg-page) !important;
                border: 1px solid var(--pn-border) !important;
                border-radius: var(--pn-radius-ctrl) !important;
                box-shadow: none !important;
                position: static !important;
            }
            .koux-admin-wrap .pn-quick-anchor-btn {
                background: var(--pn-bg-surface) !important;
                border: 1px solid var(--pn-border) !important;
                color: var(--pn-text-2) !important;
                border-radius: var(--pn-radius-sm) !important;
            }
            .koux-admin-wrap .pn-quick-anchor-btn:hover {
                background: var(--pn-bg-raised) !important;
                color: var(--pn-text) !important;
                border-color: var(--pn-border-strong) !important;
            }
            .koux-admin-wrap .cb-snippet-header {
                color: var(--pn-text-2) !important;
                text-transform: none !important;
                letter-spacing: 0 !important;
                font-weight: 500 !important;
            }
            .koux-admin-wrap .cb-snippet-preview {
                background: var(--pn-bg-sidebar) !important;
                border-color: var(--pn-border) !important;
            }
            .koux-admin-wrap .cb-order-cat-btn.active,
            .koux-admin-wrap .koux-range-btn.active,
            .koux-admin-wrap .n-subtab-btn.active,
            .koux-admin-wrap .v-subtab-btn.active {
                background: var(--pn-primary-bg) !important;
                color: var(--pn-primary-ink) !important;
                border-color: var(--pn-primary-bg) !important;
            }
            .koux-admin-wrap .koux-stat-card {
                background: var(--pn-bg-surface) !important;
                border: 1px solid var(--pn-border) !important;
                border-radius: var(--pn-radius-card) !important;
            }
            .koux-admin-wrap .koux-stat-card > div:nth-child(2) {
                font-variant-numeric: tabular-nums;
                font-weight: 500 !important;
            }
            .koux-admin-wrap table.form-table th {
                color: var(--pn-text-2) !important;
                font-size: 12.5px !important;
                font-weight: 500 !important;
            }
            .koux-admin-wrap .cb-range-val {
                color: var(--pn-accent) !important;
                font-family: var(--pn-mono);
                font-variant-numeric: tabular-nums;
                font-weight: 500 !important;
            }
            .koux-admin-wrap input[type="range"] { accent-color: var(--pn-accent) !important; }

            /* ─── Botón Flotante Guardar & Toast ─── */
            .pn-floating-save-wrap {
                position: fixed;
                bottom: 20px;
                right: 24px;
                z-index: 99999;
                display: flex;
                align-items: center;
                gap: 8px;
            }
            .pn-floating-save-btn {
                height: 38px;
                padding: 0 14px;
                background: var(--pn-primary-bg);
                color: var(--pn-primary-ink) !important;
                font-weight: 500;
                font-size: 13px;
                border-radius: var(--pn-radius-ctrl);
                border: 1px solid rgba(255, 255, 255, 0.18);
                cursor: pointer;
                box-shadow: 0 8px 24px rgba(0, 0, 0, 0.36);
                display: inline-flex;
                align-items: center;
                gap: 8px;
                transition: background-color 140ms var(--pn-ease), transform 120ms var(--pn-ease);
            }
            .pn-floating-save-btn:hover { background: #dcdcdc; }
            .pn-floating-save-btn:active { transform: scale(0.98); }
            .pn-floating-save-btn.pn-saving { background: var(--pn-bg-raised); color: var(--pn-text) !important; border-color: var(--pn-border-strong); cursor: wait; }
            .pn-floating-save-btn.pn-saved { background: #14532d; color: #dcfce7 !important; border-color: rgba(52, 211, 153, 0.35); }
            .pn-save-kbd {
                font-family: var(--pn-mono);
                background: rgba(15, 15, 16, 0.12);
                color: #3f3f46;
                font-size: 10.5px;
                font-weight: 500;
                padding: 1px 5px;
                border-radius: 4px;
                border: 1px solid rgba(15, 15, 16, 0.14);
            }
            .pn-floating-save-btn.pn-saved .pn-save-kbd,
            .pn-floating-save-btn.pn-saving .pn-save-kbd { color: inherit; background: rgba(255,255,255,0.1); border-color: rgba(255,255,255,0.15); }

            .pn-toast {
                position: fixed;
                bottom: 72px;
                right: 24px;
                z-index: 99999;
                background: var(--pn-bg-surface);
                border: 1px solid var(--pn-border-strong);
                box-shadow: 0 12px 32px rgba(0, 0, 0, 0.42);
                border-radius: 10px;
                padding: 12px 14px;
                display: flex;
                align-items: center;
                gap: 12px;
                max-width: 400px;
                color: var(--pn-text);
                transform: translateY(10px);
                opacity: 0;
                transition: transform 160ms var(--pn-ease), opacity 160ms var(--pn-ease);
            }
            .pn-toast.pn-toast--show { transform: translateY(0); opacity: 1; }
            .pn-toast-icon {
                width: 26px;
                height: 26px;
                border-radius: var(--pn-radius-sm);
                background: var(--pn-ok-soft);
                border: 1px solid rgba(52, 211, 153, 0.3);
                color: var(--pn-ok);
                display: flex;
                align-items: center;
                justify-content: center;
                font-size: 13px;
                flex-shrink: 0;
            }
            .pn-toast.pn-toast--error .pn-toast-icon { background: var(--pn-err-soft); border-color: rgba(248,113,113,0.3); color: var(--pn-err); }
            .pn-toast-title { font-size: 13px; font-weight: 500; color: var(--pn-text); }
            .pn-toast-msg { font-size: 12px; color: var(--pn-text-2); line-height: 1.35; }
            .pn-toast-close { background: transparent; border: none; color: var(--pn-text-3); font-size: 16px; cursor: pointer; padding: 2px 4px; }
            .pn-toast-close:hover { color: var(--pn-text); }

            /* ─── Previews SEO (Google SERP & Open Graph Card) ─── */
            .pn-serp-card {
                background: #121214;
                border: 1px solid var(--pn-border);
                border-radius: 10px;
                padding: 14px 16px;
            }
            .pn-serp-url { display: flex; align-items: center; gap: 8px; font-size: 12px; color: var(--pn-text-2); margin-bottom: 4px; }
            .pn-serp-fav { width: 16px; height: 16px; border-radius: 4px; background: var(--pn-bg-raised); border: 1px solid var(--pn-border); object-fit: contain; flex-shrink: 0; }
            .pn-serp-title { font-size: 16px; font-weight: 500; color: #8ab4f8; line-height: 1.3; margin-bottom: 4px; word-break: break-word; }
            .pn-serp-desc { font-size: 12.5px; color: var(--pn-text-2); line-height: 1.45; }
            .pn-og-card {
                background: #121214;
                border: 1px solid var(--pn-border);
                border-radius: 10px;
                overflow: hidden;
            }
            .pn-og-img {
                height: 136px;
                background: var(--pn-bg-raised);
                display: flex;
                align-items: center;
                justify-content: center;
                color: var(--pn-text-3);
                font-size: 12px;
                background-size: cover;
                background-position: center;
                border-bottom: 1px solid var(--pn-border);
            }
            .pn-og-body { padding: 12px 14px; }
            .pn-og-host { font-size: 11px; color: var(--pn-text-3); font-family: var(--pn-mono); margin-bottom: 2px; }
            .pn-og-title { font-size: 13px; font-weight: 500; color: var(--pn-text); margin-bottom: 2px; }
            .pn-og-desc { font-size: 12px; color: var(--pn-text-2); line-height: 1.35; }
            .pn-char-meter { font-family: var(--pn-mono); font-size: 11px; font-variant-numeric: tabular-nums; color: var(--pn-text-3); }
            .pn-char-meter.is-warn { color: var(--pn-warn); }
            .pn-char-meter.is-ok { color: var(--pn-ok); }

            /* Tabla técnica sobria */
            .pn-table { width: 100%; border-collapse: collapse; font-size: 12.5px; }
            .pn-table th {
                text-align: left;
                padding: 8px 12px;
                color: var(--pn-text-3);
                font-weight: 500;
                font-size: 11.5px;
                border-bottom: 1px solid var(--pn-border);
            }
            .pn-table td {
                padding: 10px 12px;
                color: var(--pn-text);
                border-bottom: 1px solid var(--pn-border);
                vertical-align: middle;
            }
            .pn-table tr:last-child td { border-bottom: none; }
            .pn-code-pill {
                font-family: var(--pn-mono);
                font-size: 11.5px;
                background: var(--pn-bg-page);
                border: 1px solid var(--pn-border);
                color: var(--pn-text-2);
                padding: 2px 6px;
                border-radius: 4px;
            }
            .pn-pill {
                display: inline-flex;
                align-items: center;
                gap: 5px;
                padding: 2px 8px;
                border-radius: 6px;
                font-size: 11px;
                font-weight: 500;
                border: 1px solid var(--pn-border);
                background: var(--pn-bg-raised);
                color: var(--pn-text-2);
            }
            .pn-pill--ok { background: var(--pn-ok-soft); border-color: rgba(52,211,153,0.28); color: var(--pn-ok); }
            .pn-pill--warn { background: var(--pn-warn-soft); border-color: rgba(245,158,11,0.28); color: var(--pn-warn); }

            /* ─── Dual-Device Live Header Preview & Segmented Visibility Control ─── */
            .pn-nav-preview-grid {
                display: grid;
                grid-template-columns: 1.5fr 1fr;
                gap: 12px;
                margin-bottom: 18px;
            }
            @media (max-width: 900px) { .pn-nav-preview-grid { grid-template-columns: 1fr; } }
            .pn-nav-preview-box {
                background: var(--pn-bg-page);
                border: 1px solid var(--pn-border);
                border-radius: 10px;
                padding: 12px 14px;
                display: flex;
                flex-direction: column;
                gap: 10px;
            }
            .pn-nav-preview-head {
                display: flex;
                align-items: center;
                justify-content: space-between;
                font-size: 11.5px;
                color: var(--pn-text-2);
            }
            .pn-nav-preview-bar {
                background: var(--pn-bg-sidebar);
                border: 1px solid var(--pn-border);
                border-radius: 8px;
                padding: 8px 12px;
                display: flex;
                align-items: center;
                gap: 8px;
                overflow-x: auto;
                scrollbar-width: none;
                min-height: 40px;
            }
            .pn-nav-preview-bar::-webkit-scrollbar { display: none; }
            .pn-nav-pv-logo {
                font-size: 11px;
                font-weight: 600;
                color: var(--pn-text);
                padding: 3px 8px;
                border-radius: 5px;
                background: var(--pn-bg-raised);
                border: 1px solid var(--pn-border-strong);
                white-space: nowrap;
                flex-shrink: 0;
            }
            .pn-nav-pv-pill {
                font-size: 11px;
                font-weight: 400;
                color: var(--pn-text-2);
                padding: 3px 9px;
                border-radius: 5px;
                border: 1px solid transparent;
                white-space: nowrap;
                flex-shrink: 0;
            }
            .pn-nav-pv-pill.is-initial {
                color: var(--pn-text);
                background: var(--pn-accent-soft);
                border-color: var(--pn-accent-border);
                font-weight: 500;
            }
            .pn-nav-pv-cart {
                margin-left: auto;
                font-size: 10.5px;
                color: var(--pn-text-2);
                padding: 3px 8px;
                border-radius: 5px;
                border: 1px solid var(--pn-border);
                white-space: nowrap;
                flex-shrink: 0;
            }
            .pn-vis-seg {
                display: inline-flex;
                background: var(--pn-bg-sidebar);
                border: 1px solid var(--pn-border);
                border-radius: 6px;
                padding: 2px;
                gap: 2px;
            }
            .pn-vis-btn {
                height: 24px;
                padding: 0 7px;
                border-radius: 4px;
                border: none;
                background: transparent;
                color: var(--pn-text-3);
                font-size: 11px;
                font-weight: 500;
                cursor: pointer;
                display: inline-flex;
                align-items: center;
                gap: 3px;
                transition: background-color 140ms var(--pn-ease), color 140ms var(--pn-ease);
            }
            .pn-vis-btn:hover { color: var(--pn-text); }
            .pn-vis-btn.is-active {
                background: var(--pn-bg-raised);
                color: var(--pn-accent);
            }

            /* ─── Responsive Móvil (Sidebar como Drawer) ─── */
            .pn-mobile-close-btn {
                display: none;
                width: 28px;
                height: 28px;
                border-radius: var(--pn-radius-sm);
                border: 1px solid var(--pn-border);
                background: transparent;
                color: var(--pn-text-2);
                align-items: center;
                justify-content: center;
                cursor: pointer;
            }
            .pn-mobile-close-btn:hover { background: var(--pn-bg-raised); color: var(--pn-text); }

            .pn-sidebar-backdrop {
                display: none;
                position: fixed;
                inset: 0;
                background: rgba(0, 0, 0, 0.65);
                z-index: 100000;
            }
            .pn-shell.is-mobile-open .pn-sidebar-backdrop { display: block; }

            @media (max-width: 960px) {
                .pn-mobile-menu-btn { display: inline-flex; }
                .pn-mobile-close-btn { display: inline-flex; }
                .pn-collapse-btn { display: none; }
                .pn-sidebar {
                    position: fixed;
                    left: 0;
                    top: 0;
                    height: 100vh;
                    width: 272px !important;
                    transform: translateX(-100%);
                    z-index: 100001;
                }
                .pn-shell.is-mobile-open .pn-sidebar { transform: translateX(0); }
                .pn-topbar { top: 0; padding: 0 16px; }
                .pn-workspace { padding: 16px; }
                .pn-topbar-actions .pn-hide-mobile { display: none; }
                .pn-floating-save-wrap { right: 16px; bottom: 16px; }
                .pn-floating-save-btn .pn-save-kbd { display: none; }
            }

            @media (prefers-reduced-motion: reduce) {
                *, *::before, *::after {
                    animation-duration: 0.01ms !important;
                    animation-iteration-count: 1 !important;
                    transition-duration: 0.01ms !important;
                }
            }
        </style>
        <script>
        (function() {
            window.pronteraToggleSidebar = function() {
                var shell = document.getElementById('prontera-admin-shell');
                if (!shell) return;
                if (window.innerWidth <= 960) {
                    shell.classList.toggle('is-mobile-open');
                } else {
                    var collapsed = shell.classList.toggle('is-collapsed');
                    try { localStorage.setItem('prontera_sidebar_collapsed', collapsed ? '1' : '0'); } catch(e) {}
                }
            };

            window.pronteraCloseMobileSidebar = function() {
                var shell = document.getElementById('prontera-admin-shell');
                if (shell) shell.classList.remove('is-mobile-open');
            };

            window.pronteraToggleNavGroup = function(btn) {
                var group = btn && btn.closest('.pn-nav-group');
                if (!group) return;
                var shell = document.getElementById('prontera-admin-shell');
                if (shell && shell.classList.contains('is-collapsed') && window.innerWidth > 960) {
                    var firstLink = group.querySelector('.pn-nav-sublink');
                    if (firstLink && firstLink.href) {
                        window.location.href = firstLink.href;
                        return;
                    }
                }
                group.classList.toggle('is-open');
            };

            window.pronteraVpickSelect = function(card) {
                if (!card) return;
                var wrap = card.closest('.pn-vpick');
                if (!wrap) return;
                var val = card.getAttribute('data-val');
                wrap.querySelectorAll('.pn-vpick-card').forEach(function(c) {
                    var active = (c === card);
                    c.classList.toggle('is-active', active);
                    c.setAttribute('aria-checked', active ? 'true' : 'false');
                });
                var sel = wrap.querySelector('select.pn-sr-select');
                if (sel) {
                    sel.value = val;
                    try {
                        sel.dispatchEvent(new Event('change', { bubbles: true }));
                        sel.dispatchEvent(new Event('input', { bubbles: true }));
                    } catch(e) {}
                }
            };

            window.pronteraReplayCard = function(btn) {
                var card = btn && btn.closest('.pn-vpick-card');
                if (!card) return;
                card.classList.remove('is-replaying');
                void card.offsetWidth;
                card.classList.add('is-replaying');
                setTimeout(function() { card.classList.remove('is-replaying'); }, 650);
            };

            window.pronteraOpenMediaPicker = function(targetInputId, previewElId) {
                if (typeof wp === 'undefined' || !wp.media) {
                    alert('La biblioteca de medios de WordPress no está disponible en esta vista.');
                    return;
                }
                var frame = wp.media({
                    title: 'Seleccionar imagen',
                    button: { text: 'Usar imagen' },
                    multiple: false
                });
                frame.on('select', function() {
                    var att = frame.state().get('selection').first().toJSON();
                    var input = document.getElementById(targetInputId);
                    if (input && att.url) {
                        input.value = att.url;
                        input.dispatchEvent(new Event('input', { bubbles: true }));
                        input.dispatchEvent(new Event('change', { bubbles: true }));
                    }
                    if (previewElId && att.url) {
                        var pv = document.getElementById(previewElId);
                        if (pv) {
                            if (pv.tagName === 'IMG') pv.src = att.url;
                            else pv.style.backgroundImage = 'url(' + att.url + ')';
                        }
                    }
                });
                frame.open();
            };

            document.addEventListener('DOMContentLoaded', function() {
                try {
                    if (window.innerWidth > 960 && localStorage.getItem('prontera_sidebar_collapsed') === '1') {
                        var shell = document.getElementById('prontera-admin-shell');
                        if (shell) shell.classList.add('is-collapsed');
                    }
                } catch(e) {}
            });
        })();
        </script>
        <?php
    }

    // ═══════════════════════════════════════════════════════════
    //  PANEL 4: IDENTIDAD DE LA PÁGINA & SEO
    // ═══════════════════════════════════════════════════════════

    public static function render_identidad_tab($opts) {
        $d = wp_parse_args($opts, self::default_options());
        $wp_name = (string) get_bloginfo('name');
        $wp_desc = (string) get_bloginfo('description');
        $site_url = home_url('/');
        $host_label = parse_url($site_url, PHP_URL_HOST) ?: $site_url;

        $eff_title = trim($d['seo_site_title']) !== '' ? $d['seo_site_title'] : $wp_name;
        $eff_tag   = trim($d['seo_site_tagline']) !== '' ? $d['seo_site_tagline'] : $wp_desc;
        $eff_desc  = trim($d['seo_meta_description']) !== '' ? $d['seo_meta_description'] : ($eff_tag ?: $eff_title);
        $eff_og_t  = trim($d['seo_og_title']) !== '' ? $d['seo_og_title'] : ($eff_tag ? $eff_title . ' — ' . $eff_tag : $eff_title);
        $eff_og_d  = trim($d['seo_og_description']) !== '' ? $d['seo_og_description'] : $eff_desc;
        $sitemap_url = home_url('/wp-sitemap.xml');
        ?>
        <form method="post" action="options.php" id="prontera-identidad-form">
            <?php settings_fields(Prontera_Plugin::SPA_OPT_GROUP); ?>
            <input type="hidden" name="prontera_spa_options[_prontera_identidad_submitted]" value="1">

            <div class="koux-split-container" style="align-items:flex-start;">
                <div class="koux-controls-column" style="min-width:0;">

                    <!-- Bloque 1: Identidad del sitio e íconos -->
                    <div class="pn-card">
                        <div class="pn-card-header">
                            <div>
                                <h3 class="pn-card-title"><?php echo self::icon('globe'); ?> Identidad básica e íconos</h3>
                                <p class="pn-card-sub">Cómo se identifica el sitio en pestañas del navegador, marcadores y accesos móviles</p>
                            </div>
                            <?php echo self::scope_badge('global'); ?>
                        </div>

                        <div class="pn-grid pn-grid--2" style="margin-bottom:16px;">
                            <div class="pn-field">
                                <label for="seo_site_title">
                                    <span>Nombre del sitio</span>
                                    <span class="pn-char-meter" id="pn-seo-title-count">0 / 60</span>
                                </label>
                                <input type="text" id="seo_site_title" name="prontera_spa_options[seo_site_title]"
                                       value="<?php echo esc_attr($d['seo_site_title']); ?>"
                                       placeholder="<?php echo esc_attr($wp_name); ?>"
                                       oninput="pronteraUpdateSeoPreview()">
                                <p class="pn-field-hint">Si queda vacío, usa el título de WordPress (<?php echo esc_html($wp_name); ?>).</p>
                            </div>

                            <div class="pn-field">
                                <label for="seo_site_tagline">Descripción corta / Tagline</label>
                                <input type="text" id="seo_site_tagline" name="prontera_spa_options[seo_site_tagline]"
                                       value="<?php echo esc_attr($d['seo_site_tagline']); ?>"
                                       placeholder="<?php echo esc_attr($wp_desc); ?>"
                                       oninput="pronteraUpdateSeoPreview()">
                                <p class="pn-field-hint">Se combina en portada cuando no hay un título manual.</p>
                            </div>
                        </div>

                        <div class="pn-switch-row" style="margin-bottom:16px;">
                            <div class="pn-switch-meta">
                                <span class="pn-switch-title">Sincronizar con ajustes generales de WordPress</span>
                                <span class="pn-switch-desc">Al guardar, actualiza también el título y la descripción corta nativos de WordPress</span>
                            </div>
                            <label class="pn-toggle">
                                <input type="checkbox" name="prontera_spa_options[seo_sync_wp_identity]" value="1">
                                <span class="pn-toggle-track"></span>
                            </label>
                        </div>

                        <div class="pn-grid pn-grid--3">
                            <div class="pn-field">
                                <label for="seo_favicon_url">Favicon (32×32 o SVG)</label>
                                <div style="display:flex; gap:6px;">
                                    <input type="url" id="seo_favicon_url" name="prontera_spa_options[seo_favicon_url]"
                                           value="<?php echo esc_attr($d['seo_favicon_url']); ?>"
                                           placeholder="https://..." style="flex:1; min-width:0;"
                                           oninput="pronteraUpdateSeoPreview()">
                                    <button type="button" class="pn-btn" onclick="pronteraOpenMediaPicker('seo_favicon_url', 'pn-serp-fav-img')">Medios</button>
                                </div>
                            </div>

                            <div class="pn-field">
                                <label for="seo_apple_touch_icon">Ícono móvil (180×180)</label>
                                <div style="display:flex; gap:6px;">
                                    <input type="url" id="seo_apple_touch_icon" name="prontera_spa_options[seo_apple_touch_icon]"
                                           value="<?php echo esc_attr($d['seo_apple_touch_icon']); ?>"
                                           placeholder="https://..." style="flex:1; min-width:0;">
                                    <button type="button" class="pn-btn" onclick="pronteraOpenMediaPicker('seo_apple_touch_icon')">Medios</button>
                                </div>
                            </div>

                            <div class="pn-field">
                                <label for="seo_theme_color">Color de barra del navegador</label>
                                <div style="display:flex; align-items:center; gap:8px;">
                                    <input type="color" id="seo_theme_color_picker" value="<?php echo esc_attr($d['seo_theme_color']); ?>"
                                           style="width:36px; height:36px; padding:2px; border-radius:8px; border:1px solid var(--pn-border-strong); background:var(--pn-bg-raised); cursor:pointer;"
                                           oninput="document.getElementById('seo_theme_color').value=this.value;">
                                    <input type="text" id="seo_theme_color" name="prontera_spa_options[seo_theme_color]"
                                           value="<?php echo esc_attr($d['seo_theme_color']); ?>" style="flex:1; font-family:var(--pn-mono);"
                                           oninput="if(/^#[0-9a-fA-F]{6}$/.test(this.value)){document.getElementById('seo_theme_color_picker').value=this.value;}">
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Bloque 2: SEO y Buscadores -->
                    <div class="pn-card">
                        <div class="pn-card-header">
                            <div>
                                <h3 class="pn-card-title"><?php echo self::icon('search'); ?> SEO, indexación y buscadores</h3>
                                <p class="pn-card-sub">Meta etiquetas, directivas de rastreo, URL canónica y mapa del sitio</p>
                            </div>
                            <?php echo self::scope_badge('global'); ?>
                        </div>

                        <div class="pn-grid pn-grid--2" style="margin-bottom:16px;">
                            <div class="pn-field">
                                <label for="seo_title_template">Plantilla de título en páginas internas</label>
                                <input type="text" id="seo_title_template" name="prontera_spa_options[seo_title_template]"
                                       value="<?php echo esc_attr($d['seo_title_template']); ?>"
                                       placeholder="%page% — %site%">
                                <p class="pn-field-hint">Variables disponibles: <code>%page%</code> y <code>%site%</code>.</p>
                            </div>

                            <div class="pn-field">
                                <label for="seo_canonical_base">Dominio canónico base</label>
                                <input type="url" id="seo_canonical_base" name="prontera_spa_options[seo_canonical_base]"
                                       value="<?php echo esc_attr($d['seo_canonical_base']); ?>"
                                       placeholder="<?php echo esc_attr($site_url); ?>">
                                <p class="pn-field-hint">Dejar vacío para usar la URL principal configurada en WordPress.</p>
                            </div>
                        </div>

                        <div class="pn-field" style="margin-bottom:16px;">
                            <label for="seo_meta_description">
                                <span>Meta descripción por defecto</span>
                                <span class="pn-char-meter" id="pn-seo-desc-count">0 / 160</span>
                            </label>
                            <textarea id="seo_meta_description" name="prontera_spa_options[seo_meta_description]" rows="3"
                                      placeholder="Resumen claro del sitio o tienda para resultados de búsqueda (entre 120 y 155 caracteres)"
                                      oninput="pronteraUpdateSeoPreview()"><?php echo esc_textarea($d['seo_meta_description']); ?></textarea>
                        </div>

                        <div class="pn-field" style="margin-bottom:16px;">
                            <label for="seo_keywords">Palabras clave secundarias (opcional)</label>
                            <input type="text" id="seo_keywords" name="prontera_spa_options[seo_keywords]"
                                   value="<?php echo esc_attr($d['seo_keywords']); ?>"
                                   placeholder="camperas de cuero, indumentaria argentina, envíos a todo el país">
                        </div>

                        <div class="pn-grid pn-grid--3" style="margin-bottom:16px;">
                            <div class="pn-switch-row">
                                <div class="pn-switch-meta">
                                    <span class="pn-switch-title">Permitir indexación</span>
                                    <span class="pn-switch-desc"><code>index</code> en motores de búsqueda</span>
                                </div>
                                <label class="pn-toggle">
                                    <input type="checkbox" name="prontera_spa_options[seo_robots_index]" value="1" <?php checked(!empty($d['seo_robots_index'])); ?>>
                                    <span class="pn-toggle-track"></span>
                                </label>
                            </div>

                            <div class="pn-switch-row">
                                <div class="pn-switch-meta">
                                    <span class="pn-switch-title">Seguir enlaces</span>
                                    <span class="pn-switch-desc"><code>follow</code> para rastreadores</span>
                                </div>
                                <label class="pn-toggle">
                                    <input type="checkbox" name="prontera_spa_options[seo_robots_follow]" value="1" <?php checked(!empty($d['seo_robots_follow'])); ?>>
                                    <span class="pn-toggle-track"></span>
                                </label>
                            </div>

                            <div class="pn-switch-row">
                                <div class="pn-switch-meta">
                                    <span class="pn-switch-title">Sitemap XML nativo</span>
                                    <span class="pn-switch-desc"><a href="<?php echo esc_url($sitemap_url); ?>" target="_blank" style="color:var(--pn-accent); text-decoration:none;">Ver wp-sitemap.xml</a></span>
                                </div>
                                <label class="pn-toggle">
                                    <input type="checkbox" name="prontera_spa_options[seo_sitemap_enabled]" value="1" <?php checked(!empty($d['seo_sitemap_enabled'])); ?>>
                                    <span class="pn-toggle-track"></span>
                                </label>
                            </div>
                        </div>

                        <div class="pn-grid pn-grid--2">
                            <div class="pn-field">
                                <label for="seo_google_verify">Verificación Google Search Console</label>
                                <input type="text" id="seo_google_verify" name="prontera_spa_options[seo_google_verify]"
                                       value="<?php echo esc_attr($d['seo_google_verify']); ?>"
                                       placeholder="Token del atributo content">
                            </div>
                            <div class="pn-field">
                                <label for="seo_meta_domain_verify">Verificación de dominio Meta</label>
                                <input type="text" id="seo_meta_domain_verify" name="prontera_spa_options[seo_meta_domain_verify]"
                                       value="<?php echo esc_attr($d['seo_meta_domain_verify']); ?>"
                                       placeholder="Token facebook-domain-verification">
                            </div>
                        </div>
                    </div>

                    <!-- Bloque 3: Open Graph & Redes -->
                    <div class="pn-card">
                        <div class="pn-card-header">
                            <div>
                                <h3 class="pn-card-title"><?php echo self::icon('image'); ?> Open Graph y tarjetas para redes</h3>
                                <p class="pn-card-sub">Cómo aparece el enlace cuando se comparte por WhatsApp, Instagram, X o Facebook</p>
                            </div>
                        </div>

                        <div class="pn-field" style="margin-bottom:16px;">
                            <label for="seo_og_image_url">Imagen para compartir (recomendado 1200 × 630 px)</label>
                            <div style="display:flex; gap:8px;">
                                <input type="url" id="seo_og_image_url" name="prontera_spa_options[seo_og_image_url]"
                                       value="<?php echo esc_attr($d['seo_og_image_url']); ?>"
                                       placeholder="https://..." style="flex:1;"
                                       oninput="pronteraUpdateSeoPreview()">
                                <button type="button" class="pn-btn" onclick="pronteraOpenMediaPicker('seo_og_image_url', 'pn-og-preview-img')">Elegir imagen</button>
                            </div>
                        </div>

                        <div class="pn-grid pn-grid--2" style="margin-bottom:16px;">
                            <div class="pn-field">
                                <label for="seo_og_title">Título para redes (opcional)</label>
                                <input type="text" id="seo_og_title" name="prontera_spa_options[seo_og_title]"
                                       value="<?php echo esc_attr($d['seo_og_title']); ?>"
                                       placeholder="Si está vacío usa el título principal"
                                       oninput="pronteraUpdateSeoPreview()">
                            </div>
                            <div class="pn-field">
                                <label for="seo_og_description">Descripción para redes (opcional)</label>
                                <input type="text" id="seo_og_description" name="prontera_spa_options[seo_og_description]"
                                       value="<?php echo esc_attr($d['seo_og_description']); ?>"
                                       placeholder="Si está vacía usa la meta descripción"
                                       oninput="pronteraUpdateSeoPreview()">
                            </div>
                        </div>

                        <?php
                        echo self::render_visual_select([
                            'name'     => 'prontera_spa_options[seo_twitter_card]',
                            'id'       => 'seo_twitter_card',
                            'value'    => $d['seo_twitter_card'],
                            'cols'     => 2,
                            'label'    => 'Formato de tarjeta al compartir (X / WhatsApp)',
                            'onchange' => 'pronteraUpdateSeoPreview()',
                            'options'  => [
                                'summary_large_image' => [
                                    'title'   => 'Imagen grande superior',
                                    'sub'     => 'Banner ancho 16:9 arriba del título',
                                    'preview' => '<div style="width:84px;display:flex;flex-direction:column;gap:3px;"><div style="height:24px;border-radius:3px;background:#2c2c30;border:1px solid rgba(237,237,237,0.12);"></div><div style="height:5px;width:70%;background:#52525b;border-radius:2px;"></div><div style="height:4px;width:90%;background:#3f3f46;border-radius:2px;"></div></div>',
                                ],
                                'summary' => [
                                    'title'   => 'Miniatura compacta lateral',
                                    'sub'     => 'Cuadro 1:1 a la izquierda del texto',
                                    'preview' => '<div style="width:92px;display:flex;align-items:center;gap:6px;"><div style="width:28px;height:28px;border-radius:4px;background:#2c2c30;border:1px solid rgba(237,237,237,0.12);flex-shrink:0;"></div><div style="flex:1;display:flex;flex-direction:column;gap:3px;"><div style="height:5px;width:80%;background:#52525b;border-radius:2px;"></div><div style="height:4px;width:100%;background:#3f3f46;border-radius:2px;"></div></div></div>',
                                ],
                            ],
                        ]);
                        ?>
                    </div>

                    <!-- Bloque 4: Datos estructurados (JSON-LD Schema) -->
                    <div class="pn-card">
                        <div class="pn-card-header">
                            <div>
                                <h3 class="pn-card-title"><?php echo self::icon('code'); ?> Datos estructurados (Schema JSON-LD)</h3>
                                <p class="pn-card-sub">Ayuda a Google a reconocer el tipo de entidad, logo oficial y perfiles verificados</p>
                            </div>
                        </div>

                        <div class="pn-switch-row" style="margin-bottom:16px;">
                            <div class="pn-switch-meta">
                                <span class="pn-switch-title">Emitir JSON-LD en el encabezado</span>
                                <span class="pn-switch-desc">Publica datos estructurados válidos según schema.org en todas las vistas</span>
                            </div>
                            <label class="pn-toggle">
                                <input type="checkbox" name="prontera_spa_options[seo_schema_enabled]" value="1" <?php checked(!empty($d['seo_schema_enabled'])); ?>>
                                <span class="pn-toggle-track"></span>
                            </label>
                        </div>

                        <div style="margin-bottom:16px;">
                            <?php
                            echo self::render_visual_select([
                                'name'  => 'prontera_spa_options[seo_schema_type]',
                                'id'    => 'seo_schema_type',
                                'value' => $d['seo_schema_type'],
                                'cols'  => 4,
                                'label' => 'Tipo de entidad principal',
                                'options' => [
                                    'Store' => [
                                        'title'   => 'Tienda',
                                        'sub'     => 'E-commerce y catálogo',
                                        'preview' => '<div style="display:flex;flex-direction:column;align-items:center;gap:4px;color:var(--pn-text-2);">' . self::icon('shopping-bag', 18) . '<span style="font-family:var(--pn-mono);font-size:9px;">Store</span></div>',
                                    ],
                                    'Organization' => [
                                        'title'   => 'Organización',
                                        'sub'     => 'Marca o estudio',
                                        'preview' => '<div style="display:flex;flex-direction:column;align-items:center;gap:4px;color:var(--pn-text-2);">' . self::icon('building', 18) . '<span style="font-family:var(--pn-mono);font-size:9px;">Organization</span></div>',
                                    ],
                                    'LocalBusiness' => [
                                        'title'   => 'Local físico',
                                        'sub'     => 'Showroom con dirección',
                                        'preview' => '<div style="display:flex;flex-direction:column;align-items:center;gap:4px;color:var(--pn-text-2);">' . self::icon('home', 18) . '<span style="font-family:var(--pn-mono);font-size:9px;">LocalBusiness</span></div>',
                                    ],
                                    'Person' => [
                                        'title'   => 'Persona',
                                        'sub'     => 'Portfolio profesional',
                                        'preview' => '<div style="display:flex;flex-direction:column;align-items:center;gap:4px;color:var(--pn-text-2);">' . self::icon('users', 18) . '<span style="font-family:var(--pn-mono);font-size:9px;">Person</span></div>',
                                    ],
                                ],
                            ]);
                            ?>
                        </div>

                        <div class="pn-grid pn-grid--2" style="margin-bottom:16px;">
                            <div class="pn-field">
                                <label for="seo_schema_org_name">Nombre de entidad</label>
                                <input type="text" id="seo_schema_org_name" name="prontera_spa_options[seo_schema_org_name]"
                                       value="<?php echo esc_attr($d['seo_schema_org_name']); ?>"
                                       placeholder="<?php echo esc_attr($wp_name); ?>">
                            </div>
                            <div class="pn-field">
                                <label for="seo_schema_org_logo">Logo oficial (URL)</label>
                                <div style="display:flex; gap:6px;">
                                    <input type="url" id="seo_schema_org_logo" name="prontera_spa_options[seo_schema_org_logo]"
                                           value="<?php echo esc_attr($d['seo_schema_org_logo']); ?>"
                                           placeholder="https://..." style="flex:1; min-width:0;">
                                    <button type="button" class="pn-btn" onclick="pronteraOpenMediaPicker('seo_schema_org_logo')">Medios</button>
                                </div>
                            </div>
                        </div>

                        <div class="pn-field">
                            <label for="seo_schema_same_as">Perfiles sociales verificados (una URL por línea)</label>
                            <textarea id="seo_schema_same_as" name="prontera_spa_options[seo_schema_same_as]" rows="3"
                                      placeholder="https://instagram.com/tu_marca&#10;https://facebook.com/tu_marca"><?php echo esc_textarea($d['seo_schema_same_as']); ?></textarea>
                        </div>
                    </div>

                </div>

                <!-- Columna Derecha Sticky: Previews en vivo -->
                <div class="koux-preview-column" style="width:360px; flex-shrink:0;">
                    <div class="pn-card">
                        <div class="pn-card-header" style="margin-bottom:12px;">
                            <h3 class="pn-card-title"><?php echo self::icon('search'); ?> Resultado en buscadores</h3>
                        </div>
                        <div class="pn-serp-card" style="margin-bottom:16px;">
                            <div class="pn-serp-url">
                                <?php if (!empty($d['seo_favicon_url'])): ?>
                                    <img id="pn-serp-fav-img" class="pn-serp-fav" src="<?php echo esc_url($d['seo_favicon_url']); ?>" alt="">
                                <?php else: ?>
                                    <img id="pn-serp-fav-img" class="pn-serp-fav" src="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='16' height='16'%3E%3Crect width='16' height='16' rx='3' fill='%23232325'/%3E%3C/svg%3E" alt="">
                                <?php endif; ?>
                                <span id="pn-serp-host"><?php echo esc_html($host_label); ?></span>
                            </div>
                            <div class="pn-serp-title" id="pn-serp-title"><?php echo esc_html($eff_og_t); ?></div>
                            <div class="pn-serp-desc" id="pn-serp-desc"><?php echo esc_html($eff_desc); ?></div>
                        </div>

                        <div class="pn-card-header" style="margin-bottom:12px;">
                            <h3 class="pn-card-title"><?php echo self::icon('image'); ?> Vista al compartir enlace</h3>
                        </div>
                        <div class="pn-og-card">
                            <div id="pn-og-preview-img" class="pn-og-img" style="<?php echo !empty($d['seo_og_image_url']) ? 'background-image:url(' . esc_url($d['seo_og_image_url']) . ');' : ''; ?>">
                                <?php echo empty($d['seo_og_image_url']) ? 'Sin imagen OG (1200 × 630)' : ''; ?>
                            </div>
                            <div class="pn-og-body">
                                <div class="pn-og-host"><?php echo esc_html($host_label); ?></div>
                                <div class="pn-og-title" id="pn-og-title-pv"><?php echo esc_html($eff_og_t); ?></div>
                                <div class="pn-og-desc" id="pn-og-desc-pv"><?php echo esc_html($eff_og_d); ?></div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </form>
        <script>
        window.pronteraUpdateSeoPreview = function() {
            var wpName = <?php echo wp_json_encode($wp_name); ?>;
            var wpDesc = <?php echo wp_json_encode($wp_desc); ?>;
            var sTitle = (document.getElementById('seo_site_title')?.value || '').trim() || wpName;
            var sTag   = (document.getElementById('seo_site_tagline')?.value || '').trim() || wpDesc;
            var sDesc  = (document.getElementById('seo_meta_description')?.value || '').trim() || sTag || sTitle;
            var ogT    = (document.getElementById('seo_og_title')?.value || '').trim() || (sTag ? (sTitle + ' — ' + sTag) : sTitle);
            var ogD    = (document.getElementById('seo_og_description')?.value || '').trim() || sDesc;
            var ogImg  = (document.getElementById('seo_og_image_url')?.value || '').trim();
            var fav    = (document.getElementById('seo_favicon_url')?.value || '').trim();

            var elTitle = document.getElementById('pn-serp-title');
            var elDesc  = document.getElementById('pn-serp-desc');
            var elOgT   = document.getElementById('pn-og-title-pv');
            var elOgD   = document.getElementById('pn-og-desc-pv');
            var elOgImg = document.getElementById('pn-og-preview-img');
            var elFav   = document.getElementById('pn-serp-fav-img');

            if (elTitle) elTitle.textContent = ogT;
            if (elDesc)  elDesc.textContent  = sDesc;
            if (elOgT)   elOgT.textContent   = ogT;
            if (elOgD)   elOgD.textContent   = ogD;
            if (elOgImg) {
                if (ogImg) {
                    elOgImg.style.backgroundImage = 'url(' + ogImg + ')';
                    elOgImg.textContent = '';
                } else {
                    elOgImg.style.backgroundImage = '';
                    elOgImg.textContent = 'Sin imagen OG (1200 × 630)';
                }
            }
            if (elFav && fav) elFav.src = fav;

            var tc = document.getElementById('pn-seo-title-count');
            if (tc) {
                var tl = ogT.length;
                tc.textContent = tl + ' / 60';
                tc.className = 'pn-char-meter ' + (tl > 60 ? 'is-warn' : (tl >= 20 ? 'is-ok' : ''));
            }
            var dc = document.getElementById('pn-seo-desc-count');
            if (dc) {
                var dl = sDesc.length;
                dc.textContent = dl + ' / 160';
                dc.className = 'pn-char-meter ' + (dl > 160 ? 'is-warn' : (dl >= 70 ? 'is-ok' : ''));
            }
        };
        document.addEventListener('DOMContentLoaded', pronteraUpdateSeoPreview);
        if (document.readyState !== 'loading') pronteraUpdateSeoPreview();
        </script>
        <?php
    }

    // ═══════════════════════════════════════════════════════════
    //  PANEL 6: INYECTAR (TRACKING, CSS & SNIPPETS HEAD/BODY/FOOTER)
    // ═══════════════════════════════════════════════════════════

    public static function render_inyectar_tab($opts) {
        $d = wp_parse_args($opts, self::default_options());
        $can_raw = current_user_can('unfiltered_html') || current_user_can('manage_options');
        ?>
        <form method="post" action="options.php" id="prontera-inyectar-form">
            <?php settings_fields(Prontera_Plugin::SPA_OPT_GROUP); ?>
            <input type="hidden" name="prontera_spa_options[_prontera_inyectar_submitted]" value="1">

            <div class="pn-alert pn-alert--warn">
                <?php echo self::icon('alert-triangle', 18); ?>
                <div>
                    <strong>Zona de código directo en el frontend público.</strong>
                    Los bloques activos se ejecutan en cada visita del sitio. Un script mal cerrado o CSS agresivo puede afectar el rendimiento o el diseño. Podés activar o pausar cada bloque de forma independiente sin borrar su contenido.
                    <?php if (!$can_raw): ?>
                        <br>Tu usuario no posee permisos <code>unfiltered_html</code>; los bloques de código raw están en solo lectura.
                    <?php endif; ?>
                </div>
            </div>

            <!-- Bloque 1: Píxeles y Tracking -->
            <div class="pn-card">
                <div class="pn-card-header">
                    <div>
                        <h3 class="pn-card-title"><?php echo self::icon('activity'); ?> Píxeles y etiquetas de seguimiento</h3>
                        <p class="pn-card-sub">Activación individual por plataforma sin duplicar etiquetas ya configuradas en Analytics</p>
                    </div>
                    <?php echo self::scope_badge('global'); ?>
                </div>

                <div class="pn-grid pn-grid--2">
                    <!-- Meta Pixel -->
                    <div style="background:var(--pn-bg-page); border:1px solid var(--pn-border); border-radius:10px; padding:14px; display:flex; flex-direction:column; gap:12px;">
                        <div style="display:flex; align-items:center; justify-content:space-between; gap:10px;">
                            <div>
                                <div style="font-size:13px; font-weight:500; color:var(--pn-text);">Meta Pixel (Facebook e Instagram)</div>
                                <div style="font-size:11.5px; color:var(--pn-text-3);">Inyecta <code>fbevents.js</code> y evento <code>PageView</code></div>
                            </div>
                            <label class="pn-toggle">
                                <input type="checkbox" name="prontera_spa_options[inject_meta_pixel_enabled]" value="1" <?php checked(!empty($d['inject_meta_pixel_enabled'])); ?>>
                                <span class="pn-toggle-track"></span>
                            </label>
                        </div>
                        <div class="pn-field">
                            <label for="inject_meta_pixel_id">Pixel ID numérico</label>
                            <input type="text" id="inject_meta_pixel_id" name="prontera_spa_options[inject_meta_pixel_id]"
                                   value="<?php echo esc_attr($d['inject_meta_pixel_id']); ?>"
                                   placeholder="123456789012345" style="font-family:var(--pn-mono);">
                        </div>
                    </div>

                    <!-- GA4 -->
                    <div style="background:var(--pn-bg-page); border:1px solid var(--pn-border); border-radius:10px; padding:14px; display:flex; flex-direction:column; gap:12px;">
                        <div style="display:flex; align-items:center; justify-content:space-between; gap:10px;">
                            <div>
                                <div style="font-size:13px; font-weight:500; color:var(--pn-text);">Google Analytics 4</div>
                                <div style="font-size:11.5px; color:var(--pn-text-3);">Etiqueta <code>gtag.js</code> en <code>&lt;head&gt;</code></div>
                            </div>
                            <label class="pn-toggle">
                                <input type="checkbox" name="prontera_spa_options[inject_ga4_enabled]" value="1" <?php checked(!empty($d['inject_ga4_enabled'])); ?>>
                                <span class="pn-toggle-track"></span>
                            </label>
                        </div>
                        <div class="pn-field">
                            <label for="inject_ga4_id">Measurement ID</label>
                            <input type="text" id="inject_ga4_id" name="prontera_spa_options[inject_ga4_id]"
                                   value="<?php echo esc_attr($d['inject_ga4_id']); ?>"
                                   placeholder="G-XXXXXXXXXX" style="font-family:var(--pn-mono);">
                        </div>
                    </div>

                    <!-- GTM -->
                    <div style="background:var(--pn-bg-page); border:1px solid var(--pn-border); border-radius:10px; padding:14px; display:flex; flex-direction:column; gap:12px;">
                        <div style="display:flex; align-items:center; justify-content:space-between; gap:10px;">
                            <div>
                                <div style="font-size:13px; font-weight:500; color:var(--pn-text);">Google Tag Manager</div>
                                <div style="font-size:11.5px; color:var(--pn-text-3);">Script en <code>&lt;head&gt;</code> y <code>&lt;noscript&gt;</code> al abrir <code>&lt;body&gt;</code></div>
                            </div>
                            <label class="pn-toggle">
                                <input type="checkbox" name="prontera_spa_options[inject_gtm_enabled]" value="1" <?php checked(!empty($d['inject_gtm_enabled'])); ?>>
                                <span class="pn-toggle-track"></span>
                            </label>
                        </div>
                        <div class="pn-field">
                            <label for="inject_gtm_id">Container ID</label>
                            <input type="text" id="inject_gtm_id" name="prontera_spa_options[inject_gtm_id]"
                                   value="<?php echo esc_attr($d['inject_gtm_id']); ?>"
                                   placeholder="GTM-XXXXXXX" style="font-family:var(--pn-mono);">
                        </div>
                    </div>

                    <!-- Clarity -->
                    <div style="background:var(--pn-bg-page); border:1px solid var(--pn-border); border-radius:10px; padding:14px; display:flex; flex-direction:column; gap:12px;">
                        <div style="display:flex; align-items:center; justify-content:space-between; gap:10px;">
                            <div>
                                <div style="font-size:13px; font-weight:500; color:var(--pn-text);">Microsoft Clarity</div>
                                <div style="font-size:11.5px; color:var(--pn-text-3);">Mapas de calor y grabaciones de sesión</div>
                            </div>
                            <label class="pn-toggle">
                                <input type="checkbox" name="prontera_spa_options[inject_clarity_enabled]" value="1" <?php checked(!empty($d['inject_clarity_enabled'])); ?>>
                                <span class="pn-toggle-track"></span>
                            </label>
                        </div>
                        <div class="pn-field">
                            <label for="inject_clarity_id">Project ID</label>
                            <input type="text" id="inject_clarity_id" name="prontera_spa_options[inject_clarity_id]"
                                   value="<?php echo esc_attr($d['inject_clarity_id']); ?>"
                                   placeholder="abcdefgh12" style="font-family:var(--pn-mono);">
                        </div>
                    </div>
                </div>
            </div>

            <!-- Bloque 2: CSS Personalizado -->
            <div class="pn-card">
                <div class="pn-card-header">
                    <div>
                        <h3 class="pn-card-title"><?php echo self::icon('palette'); ?> CSS personalizado</h3>
                        <p class="pn-card-sub">Se envuelve automáticamente en <code>&lt;style id="prontera-custom-css"&gt;</code> dentro de <code>wp_head</code></p>
                    </div>
                    <label class="pn-toggle" title="Activar o pausar bloque CSS">
                        <input type="checkbox" name="prontera_spa_options[inject_custom_css_enabled]" value="1" <?php checked(!empty($d['inject_custom_css_enabled'])); ?>>
                        <span class="pn-toggle-track"></span>
                    </label>
                </div>
                <textarea class="pn-code-area" name="prontera_spa_options[inject_custom_css]" rows="6" style="width:100%;"
                          <?php echo !$can_raw ? 'readonly' : ''; ?>
                          placeholder="/* Reglas CSS adicionales para el frontend */"><?php echo esc_textarea($d['inject_custom_css']); ?></textarea>
            </div>

            <!-- Bloque 3: Snippets HTML / JS por zona -->
            <div class="pn-grid pn-grid--3">
                <div class="pn-card" style="margin-bottom:0 !important;">
                    <div class="pn-card-header">
                        <div>
                            <h3 class="pn-card-title"><?php echo self::icon('code'); ?> Bloque Head</h3>
                            <p class="pn-card-sub">Antes de cerrar <code>&lt;/head&gt;</code></p>
                        </div>
                        <label class="pn-toggle" title="Activar o pausar Head">
                            <input type="checkbox" name="prontera_spa_options[inject_head_enabled]" value="1" <?php checked(!empty($d['inject_head_enabled'])); ?>>
                            <span class="pn-toggle-track"></span>
                        </label>
                    </div>
                    <textarea class="pn-code-area" name="prontera_spa_options[inject_head_code]" rows="8" style="width:100%;"
                              <?php echo !$can_raw ? 'readonly' : ''; ?>
                              placeholder="<!-- Meta tags, fuentes o scripts de cabecera -->"><?php echo esc_textarea($d['inject_head_code']); ?></textarea>
                </div>

                <div class="pn-card" style="margin-bottom:0 !important;">
                    <div class="pn-card-header">
                        <div>
                            <h3 class="pn-card-title"><?php echo self::icon('code'); ?> Bloque Body</h3>
                            <p class="pn-card-sub">Al abrir <code>&lt;body&gt;</code> (<code>wp_body_open</code>)</p>
                        </div>
                        <label class="pn-toggle" title="Activar o pausar Body">
                            <input type="checkbox" name="prontera_spa_options[inject_body_enabled]" value="1" <?php checked(!empty($d['inject_body_enabled'])); ?>>
                            <span class="pn-toggle-track"></span>
                        </label>
                    </div>
                    <textarea class="pn-code-area" name="prontera_spa_options[inject_body_code]" rows="8" style="width:100%;"
                              <?php echo !$can_raw ? 'readonly' : ''; ?>
                              placeholder="<!-- Etiquetas noscript o banners iniciales -->"><?php echo esc_textarea($d['inject_body_code']); ?></textarea>
                </div>

                <div class="pn-card" style="margin-bottom:0 !important;">
                    <div class="pn-card-header">
                        <div>
                            <h3 class="pn-card-title"><?php echo self::icon('code'); ?> Bloque Footer</h3>
                            <p class="pn-card-sub">Antes de cerrar <code>&lt;/body&gt;</code></p>
                        </div>
                        <label class="pn-toggle" title="Activar o pausar Footer">
                            <input type="checkbox" name="prontera_spa_options[inject_footer_enabled]" value="1" <?php checked(!empty($d['inject_footer_enabled'])); ?>>
                            <span class="pn-toggle-track"></span>
                        </label>
                    </div>
                    <textarea class="pn-code-area" name="prontera_spa_options[inject_footer_code]" rows="8" style="width:100%;"
                              <?php echo !$can_raw ? 'readonly' : ''; ?>
                              placeholder="<!-- Chats externos, widgets o scripts diferidos -->"><?php echo esc_textarea($d['inject_footer_code']); ?></textarea>
                </div>
            </div>
        </form>
        <?php
    }

    // ═══════════════════════════════════════════════════════════
    //  PANEL 5C: INTEGRACIONES (MCP BRIDGE / KOUX) & DIAGNÓSTICO
    // ═══════════════════════════════════════════════════════════

    public static function render_integraciones_tab($opts) {
        $sync_opts  = get_option('koux_wc_sync_options', []);
        $has_key    = !empty($sync_opts['api_key']) || !empty($opts['api_key']);
        $has_secret = !empty($sync_opts['api_secret']) || !empty($opts['api_secret']);
        $mcp_ready  = ($has_key && $has_secret);
        $wc_active  = class_exists('WooCommerce');
        $rest_base  = rest_url('prontera-mcp/v1');
        $last_daily = get_option('prontera_spa_last_daily_backup_date', 'Sin registrar');
        $history    = get_option('prontera_spa_backups_history', []);
        $snap_count = is_array($history) ? count($history) : 0;
        $next_cron  = wp_next_scheduled('prontera_spa_daily_backup_cron');
        ?>
        <div class="pn-grid pn-grid--4" style="margin-bottom:20px;">
            <div class="pn-card" style="margin-bottom:0 !important;">
                <div style="font-size:12px; color:var(--pn-text-2); margin-bottom:8px;">MCP Bridge / Koux</div>
                <div style="font-size:18px; font-weight:500; color:var(--pn-text); margin-bottom:6px;">
                    <?php echo $mcp_ready ? 'Configurado' : 'Sin credenciales'; ?>
                </div>
                <span class="pn-pill <?php echo $mcp_ready ? 'pn-pill--ok' : 'pn-pill--warn'; ?>">
                    <span class="pn-status-dot <?php echo $mcp_ready ? '' : 'pn-status-dot--muted'; ?>" style="margin-right:2px;"></span>
                    HMAC-SHA256
                </span>
            </div>

            <div class="pn-card" style="margin-bottom:0 !important;">
                <div style="font-size:12px; color:var(--pn-text-2); margin-bottom:8px;">WooCommerce</div>
                <div style="font-size:18px; font-weight:500; color:var(--pn-text); margin-bottom:6px;">
                    <?php echo $wc_active ? 'Activo' : 'No instalado'; ?>
                </div>
                <span class="pn-pill"><?php echo $wc_active ? 'Modo tienda SPA' : 'Modo portfolio / web'; ?></span>
            </div>

            <div class="pn-card" style="margin-bottom:0 !important;">
                <div style="font-size:12px; color:var(--pn-text-2); margin-bottom:8px;">Snapshots guardados</div>
                <div style="font-size:18px; font-weight:500; color:var(--pn-text); font-family:var(--pn-mono); font-variant-numeric:tabular-nums; margin-bottom:6px;">
                    <?php echo intval($snap_count); ?> / 100
                </div>
                <span class="pn-pill">Último diario: <?php echo esc_html($last_daily); ?></span>
            </div>

            <div class="pn-card" style="margin-bottom:0 !important;">
                <div style="font-size:12px; color:var(--pn-text-2); margin-bottom:8px;">Entorno WordPress</div>
                <div style="font-size:18px; font-weight:500; color:var(--pn-text); font-family:var(--pn-mono); font-variant-numeric:tabular-nums; margin-bottom:6px;">
                    PHP <?php echo esc_html(PHP_VERSION); ?>
                </div>
                <span class="pn-pill">Prontera v<?php echo esc_html(Prontera_Plugin::VERSION); ?></span>
            </div>
        </div>

        <div class="pn-grid pn-grid--2" style="margin-bottom:20px;">
            <div class="pn-card" style="margin-bottom:0 !important;">
                <div class="pn-card-header">
                    <div>
                        <h3 class="pn-card-title"><?php echo self::icon('activity'); ?> Endpoints REST del MCP Bridge</h3>
                        <p class="pn-card-sub">Namespace <code>prontera-mcp/v1</code> autenticado con cabeceras HMAC</p>
                    </div>
                </div>
                <table class="pn-table">
                    <thead>
                        <tr>
                            <th>Método</th>
                            <th>Ruta</th>
                            <th>Función</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr><td><span class="pn-code-pill">GET / POST</span></td><td><code>/settings</code></td><td>Lectura por sección y escritura validada con <code>dry_run</code></td></tr>
                        <tr><td><span class="pn-code-pill">GET / POST</span></td><td><code>/menus</code></td><td>Listar, activar, reordenar y fijar visibilidad desktop/móvil</td></tr>
                        <tr><td><span class="pn-code-pill">GET</span></td><td><code>/experiences</code></td><td>Instancias Videacao y Pixelizado/Fotazao activas</td></tr>
                        <tr><td><span class="pn-code-pill">GET / POST</span></td><td><code>/preset</code></td><td>Listar o aplicar presets con snapshot preventivo</td></tr>
                        <tr><td><span class="pn-code-pill">GET / POST</span></td><td><code>/backups</code></td><td>Listar, crear o restaurar snapshots (con <code>confirm</code>)</td></tr>
                        <tr><td><span class="pn-code-pill">GET</span></td><td><code>/debug/health</code></td><td>Estado de memoria, WP y logs</td></tr>
                        <tr><td><span class="pn-code-pill">GET / POST</span></td><td><code>/cache/status</code> · <code>/cache/purge</code></td><td>Estado de capas y purga en caliente</td></tr>
                        <tr><td><span class="pn-code-pill">GET</span></td><td><code>/analytics/summary</code></td><td>Resumen de telemetría SPA</td></tr>
                    </tbody>
                </table>
                <p class="pn-field-hint" style="margin-top:12px;">
                    Base REST: <code><?php echo esc_html($rest_base); ?></code>
                </p>
            </div>

            <div class="pn-card" style="margin-bottom:0 !important;">
                <div class="pn-card-header">
                    <div>
                        <h3 class="pn-card-title"><?php echo self::icon('hard-drive'); ?> Mantenimiento y caché</h3>
                        <p class="pn-card-sub">Capas limpiadas al purgar caché y estado de tareas programadas</p>
                    </div>
                </div>
                <table class="pn-table" style="margin-bottom:16px;">
                    <tbody>
                        <tr>
                            <td style="color:var(--pn-text-2);">LiteSpeed / Hostinger CDN</td>
                            <td style="text-align:right;"><span class="pn-pill">Incluido en purga</span></td>
                        </tr>
                        <tr>
                            <td style="color:var(--pn-text-2);">Object Cache y Transients SPA</td>
                            <td style="text-align:right;"><span class="pn-pill">Incluido en purga</span></td>
                        </tr>
                        <tr>
                            <td style="color:var(--pn-text-2);">Backup diario automático</td>
                            <td style="text-align:right; font-family:var(--pn-mono); font-size:12px; color:var(--pn-text-2);">
                                <?php echo $next_cron ? esc_html(date_i18n('Y-m-d H:i', $next_cron)) : 'Pendiente de programar'; ?>
                            </td>
                        </tr>
                        <tr>
                            <td style="color:var(--pn-text-2);">Límite de memoria PHP</td>
                            <td style="text-align:right; font-family:var(--pn-mono); font-size:12px; color:var(--pn-text-2);">
                                <?php echo esc_html(ini_get('memory_limit')); ?>
                            </td>
                        </tr>
                    </tbody>
                </table>

                <div style="display:flex; gap:8px; flex-wrap:wrap;">
                    <button type="button" class="pn-btn pn-btn--primary" onclick="pronteraPurgeGlobalCache(this)">
                        <?php echo self::icon('refresh', 14); ?> Purgar caché global ahora
                    </button>
                    <a href="<?php echo esc_url(wp_nonce_url(admin_url('admin.php?page=prontera-spa&tab=sistema&sub=integraciones&prontera_purge_cache=1&prontera_diag=1'), 'prontera_direct_purge_nonce')); ?>" target="_blank" class="pn-btn">
                        <?php echo self::icon('external-link', 14); ?> Ver diagnóstico JSON
                    </a>
                </div>
            </div>
        </div>

        <!-- Herramienta avanzada: Consola JSON de comandos rápidos -->
        <div class="pn-card">
            <div class="pn-card-header">
                <div>
                    <h3 class="pn-card-title"><?php echo self::icon('terminal'); ?> Consola de comandos JSON</h3>
                    <p class="pn-card-sub">Aplica claves directas sobre <code>prontera_spa_options</code> con snapshot preventivo automático</p>
                </div>
            </div>
            <div style="display:flex; flex-direction:column; gap:10px;">
                <textarea id="cb-cmd-input" class="pn-code-area" rows="4"
                          placeholder='{"catalogo_beta_header_bg_static": "transparent", "catalogo_beta_header_border_bottom": false}'></textarea>
                <div style="display:flex; align-items:center; gap:12px;">
                    <button type="button" id="cb-cmd-apply-btn" class="pn-btn pn-btn--primary"
                            onclick="(function(){var txt=document.getElementById('cb-cmd-input').value.trim();var st=document.getElementById('cb-cmd-status');st.style.color='var(--pn-text-2)';st.textContent='Aplicando...';var fd=new FormData();fd.append('action','prontera_apply_command');fd.append('nonce','<?php echo esc_js(wp_create_nonce('prontera_cmd_nonce')); ?>');fd.append('command',txt);fetch(ajaxurl,{method:'POST',body:fd}).then(function(r){return r.json();}).then(function(res){if(res&&res.success){st.style.color='var(--pn-ok)';st.textContent=res.data.message;setTimeout(function(){location.reload();},800);}else{st.style.color='var(--pn-err)';st.textContent=(res&&res.data&&res.data.message)||'Error al aplicar.';}}).catch(function(){st.style.color='var(--pn-err)';st.textContent='Error de red.';});})();">
                        Aplicar comando
                    </button>
                    <span id="cb-cmd-status" style="font-size:12px; color:var(--pn-text-2);"></span>
                </div>
            </div>
        </div>
        <?php
    }
}
