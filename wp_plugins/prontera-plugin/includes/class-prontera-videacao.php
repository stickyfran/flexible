<?php
/**
 * Prontera Videacao — Módulo de Slider de Video con Scroll Preciso.
 * 
 * Slug nativo: prontera_galeria
 * Shortcodes: [prontera_galeria], [prontera_videacao]
 */

if (!defined('ABSPATH')) { exit; }

class Prontera_Videacao {

    const QV_SLUG = 'prontera_galeria';

    public static function init() {
        add_filter('query_vars', [__CLASS__, 'query_vars']);
        add_action('parse_request', [__CLASS__, 'parse_request'], 4);
        add_action('template_redirect', [__CLASS__, 'template_redirect'], 1);

        add_shortcode('prontera_galeria', [__CLASS__, 'render_shortcode']);
        add_shortcode('prontera_videacao', [__CLASS__, 'render_shortcode']);

        add_action('wp_ajax_prontera_import_videacao_instance', [__CLASS__, 'ajax_import_instance']);
    }

    public static function query_vars($vars) {
        $vars[] = self::QV_SLUG;
        return $vars;
    }

    public static function parse_request($wp) {
        $req = trim($wp->request ?? '', '/');
        $opts = function_exists('get_option') ? get_option('prontera_spa_options', []) : [];
        $v_insts = $opts['videacao_instances'] ?? [];
        $known_slugs = is_array($v_insts) ? array_keys($v_insts) : [];

        if (
            $req === self::QV_SLUG ||
            $req === 'categoria-producto/' . self::QV_SLUG ||
            $req === 'videos' ||
            $req === 'videacao' ||
            strpos($req, 'video-') === 0 ||
            in_array($req, $known_slugs, true) ||
            isset($_GET[self::QV_SLUG]) ||
            (!empty($_GET['cb_raw_home']) && (in_array($req, ['videos', 'videacao', 'prontera_galeria', self::QV_SLUG], true) || in_array($req, $known_slugs, true)))
        ) {
            $wp->query_vars[self::QV_SLUG] = '1';
        }
    }

    public static function template_redirect() {
        global $wp, $post;

        $should_render = !empty($wp->query_vars[self::QV_SLUG]);
        if (!$should_render && is_singular() && $post) {
            if (has_shortcode($post->post_content, 'prontera_galeria') || has_shortcode($post->post_content, 'prontera_videacao')) {
                $should_render = true;
            }
        }

        if ($should_render) {
            $instance_id = sanitize_key($_GET['id'] ?? '');
            if (empty($instance_id) && $post && !empty($post->post_content)) {
                if (preg_match('/\[(?:prontera_galeria|prontera_videacao)\s+id=["\']?([a-zA-Z0-9_-]+)["\']?\]/', $post->post_content, $m)) {
                    $instance_id = $m[1];
                }
            }
            if (empty($instance_id) && $post && !empty($post->post_name)) {
                if (strpos($post->post_name, 'video-') === 0) {
                    $instance_id = substr($post->post_name, 6);
                } else {
                    $instance_id = $post->post_name;
                }
            }
            if (empty($instance_id) && !empty($wp->request)) {
                $req_slug = trim($wp->request, '/');
                if (strpos($req_slug, 'video-') === 0) {
                    $instance_id = substr($req_slug, 6);
                } else {
                    $instance_id = $req_slug;
                }
            }
            if (empty($instance_id)) $instance_id = 'default';

            self::render_standalone(true, $instance_id);
            exit;
        }
    }

    public static function default_slides() {
        return [
            [
                'id'          => 1,
                'active'      => true,
                'label'       => 'Salado Cine',
                'title'       => 'La noche de 12 años',
                'info'        => '2018 - ALVARO BRECHNER',
                'bgVideo'     => 'https://dcalcagno.com/wp-content/uploads/2025/07/12noches.webm',
                'fullVideo'   => 'https://dcalcagno.com/wp-content/uploads/2025/07/12noches.webm',
                'button_text' => 'Ver Completo',
            ],
            [
                'id'          => 2,
                'active'      => true,
                'label'       => 'Leica',
                'title'       => '100 años',
                'info'        => '2018 - TINO & JONES',
                'bgVideo'     => 'https://dcalcagno.com/wp-content/uploads/revslider/dcalca/LEICA_100_anos__Short_film-Trim.webm',
                'fullVideo'   => 'https://dcalcagno.com/wp-content/uploads/revslider/dcalca/LEICA_100_anos__Short_film-Trim.webm',
                'button_text' => 'Ver Completo',
            ],
            [
                'id'          => 3,
                'active'      => true,
                'label'       => 'U FILMS',
                'title'       => '9',
                'info'        => '2020 - M. BARRENECHEA - N. BRANCA',
                'bgVideo'     => 'https://dcalcagno.com/wp-content/uploads/revslider/reproductor/9FilmTrailer.webm',
                'fullVideo'   => 'https://dcalcagno.com/wp-content/uploads/revslider/reproductor/9FilmTrailer.webm',
                'button_text' => 'Ver Completo',
            ],
        ];
    }

    public static function get_instances() {
        $opts = Prontera_Plugin::get_spa_options();
        $instances = $opts['videacao_instances'] ?? [];
        if (!is_array($instances) || empty($instances)) {
            // Check legacy fallback
            if (!empty($opts['videacao_slides'])) {
                $instances = [
                    'default' => [
                        'id'     => 'default',
                        'title'  => 'Galería de Videos Principal',
                        'slides' => $opts['videacao_slides'] ?? self::default_slides(),
                    ]
                ];
            } else {
                $instances = [
                    'default' => [
                        'id'     => 'default',
                        'title'  => 'Galería de Videos Principal',
                        'slides' => $opts['videacao_slides'] ?? self::default_slides(),
                    ]
                ];
            }
        }
        return $instances;
    }

    public static function get_config($instance_id = 'default') {
        $instances = self::get_instances();
        if (empty($instance_id) || !isset($instances[$instance_id])) {
            $instance_id = 'default';
        }
        $inst = $instances[$instance_id] ?? reset($instances);
        $default_inst = $instances['default'] ?? [];

        if (!$inst) {
            $inst = [
                'id'     => 'default',
                'title'  => 'Galería de Videos',
                'slides' => self::default_slides(),
            ];
        }

        $slides = $inst['slides'] ?? self::default_slides();
        $slides = array_filter($slides, function($s) {
            return !isset($s['active']) || !empty($s['active']);
        });

        return [
            'id'                  => $inst['id'] ?? $instance_id,
            'title'               => $inst['title'] ?? ($default_inst['title'] ?? 'Galería de Videos'),
            'slides'              => !empty($slides) ? array_values($slides) : self::default_slides(),
            'slider_height'       => $inst['slider_height'] ?? ($default_inst['slider_height'] ?? '100vh'),
            'container_width'     => $inst['container_width'] ?? ($default_inst['container_width'] ?? 'full'),
            'content_position'    => $inst['content_position'] ?? ($default_inst['content_position'] ?? 'centered'),
            'behind_header'       => isset($inst['behind_header']) ? !empty($inst['behind_header']) : (!empty($default_inst['behind_header']) || (($default_inst['content_position'] ?? '') === 'behind_header')),
            'text_align'          => $inst['text_align'] ?? ($default_inst['text_align'] ?? 'left'),
            'content_align_h'     => $inst['content_align_h'] ?? ($default_inst['content_align_h'] ?? 'left'),
            'show_cta_button'     => !isset($inst['show_cta_button']) || !empty($inst['show_cta_button']),
            'cta_align'           => $inst['cta_align'] ?? ($default_inst['cta_align'] ?? 'inherit'),
            'cta_open_mode'       => $inst['cta_open_mode'] ?? ($default_inst['cta_open_mode'] ?? 'modal'),
            'title_color'         => $inst['title_color'] ?? ($default_inst['title_color'] ?? '#ffffff'),
            'show_counter'        => !isset($inst['show_counter']) || !empty($inst['show_counter']),
            'counter_style'       => $inst['counter_style'] ?? ($default_inst['counter_style'] ?? 'dash_three'),
            'show_next_arrow'     => !isset($inst['show_next_arrow']) || !empty($inst['show_next_arrow']),
            'bg_overlay_opacity'  => intval($inst['bg_overlay_opacity'] ?? ($default_inst['bg_overlay_opacity'] ?? 35)),
            'nav_style'           => $inst['nav_style'] ?? ($default_inst['nav_style'] ?? 'glass'),
            'nav_color'           => $inst['nav_color'] ?? ($default_inst['nav_color'] ?? '#00d4aa'),
            'nav_hover_color'     => $inst['nav_hover_color'] ?? ($default_inst['nav_hover_color'] ?? '#ffffff'),
            'title_font'          => $inst['title_font'] ?? ($default_inst['title_font'] ?? "'Averia Serif Libre', serif"),
            'title_size'          => $inst['title_size'] ?? ($default_inst['title_size'] ?? '48px'),
            'label_font'          => $inst['label_font'] ?? ($default_inst['label_font'] ?? "'Averia Serif Libre', serif"),
            'label_size'          => $inst['label_size'] ?? ($default_inst['label_size'] ?? '48px'),
            'label_underline'     => isset($inst['label_underline']) ? !empty($inst['label_underline']) : (!empty($default_inst['label_underline']) || true),
            'info_font'           => $inst['info_font'] ?? ($default_inst['info_font'] ?? "'Montserrat', sans-serif"),
            'cta_style'           => (!empty($inst['cta_style']) && $inst['cta_style'] !== 'solid') ? $inst['cta_style'] : ($default_inst['cta_style'] ?? 'solid_pill'),
            'cta_bg'              => $inst['cta_bg'] ?? ($default_inst['cta_bg'] ?? '#00d4aa'),
            'cta_color'           => $inst['cta_color'] ?? ($default_inst['cta_color'] ?? '#0b0c18'),
            'cta_hover_bg'        => $inst['cta_hover_bg'] ?? ($default_inst['cta_hover_bg'] ?? '#ffffff'),
            'cta_hover_color'     => $inst['cta_hover_color'] ?? ($default_inst['cta_hover_color'] ?? '#0b0c18'),
            'cta_radius'          => $inst['cta_radius'] ?? ($default_inst['cta_radius'] ?? '30px'),
            'text_animation'      => $inst['text_animation'] ?? ($default_inst['text_animation'] ?? 'typewriter'),
        ];
    }

    public static function get_slides($instance_id = 'default') {
        $cfg = self::get_config($instance_id);
        return $cfg['slides'];
    }

    public static function render_shortcode($atts = []) {
        $atts = shortcode_atts([
            'id' => 'default',
        ], $atts, 'prontera_galeria');
        $instance_id = sanitize_key($atts['id']);
        if (empty($instance_id)) $instance_id = 'default';

        ob_start();
        self::render_frontend(false, $instance_id);
        return ob_get_clean();
    }

    public static function render_standalone($is_standalone = true, $instance_id = 'default') {
        if (empty($instance_id)) {
            $instance_id = sanitize_key($_GET['id'] ?? 'default');
        }
        if (empty($instance_id)) $instance_id = 'default';
        status_header(200);
        header('Content-Type: text/html; charset=UTF-8');
        $instances = self::get_instances();
        $inst_title = $instances[$instance_id]['title'] ?? 'Galería de Videos';
        ?>
        <!DOCTYPE html>
        <html <?php language_attributes(); ?>>
        <head>
            <meta charset="<?php bloginfo('charset'); ?>">
            <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
            <title><?php echo esc_html(get_bloginfo('name') . ' — ' . $inst_title); ?></title>
            <link rel="preconnect" href="https://fonts.googleapis.com">
            <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
            <link href="https://fonts.googleapis.com/css2?family=Averia+Serif+Libre:wght@300;400;700&family=Bebas+Neue&family=Cinzel:wght@700;800&family=JetBrains+Mono:wght@500;700;800&family=Montserrat:wght@400;500;700;800;900&family=Playfair+Display:ital,wght@0,700;1,400&family=Plus+Jakarta+Sans:wght@500;700;800&family=Space+Grotesk:wght@700&family=Space+Mono:wght@400;700&family=Syne:wght@700;800&display=swap" rel="stylesheet">
            <?php wp_head(); ?>
        </head>
        <body style="margin:0; padding:0; background:#0c0c0c; overflow:hidden;">
            <?php self::render_frontend(true, $instance_id); ?>
            <?php wp_footer(); ?>
        </body>
        </html>
        <?php
    }

    public static function render_frontend($standalone = false, $instance_id = 'default') {
        $cfg = self::get_config($instance_id);
        $slides = $cfg['slides'];
        $json_slides = json_encode($slides, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $wrapper_id = 'dc-slider-wrapper-' . sanitize_html_class($instance_id) . '-' . uniqid();

        $h = $cfg['slider_height'] ?? '100vh';
        $h_css = 'height: 100vh; height: 100dvh;';
        if ($h === '700px') $h_css = 'height: 700px;';
        elseif ($h === '600px') $h_css = 'height: 600px;';
        elseif ($h === '16-9') $h_css = 'aspect-ratio: 16 / 9; height: auto; min-height: 480px;';

        $c_w = $cfg['container_width'] ?? 'full';
        $max_w = '100%';
        if ($c_w === 'boxed_large') $max_w = '1400px';
        elseif ($c_w === 'boxed') $max_w = '1200px';

        $v_behind = !empty($cfg['behind_header']);
        $c_pos = $cfg['content_position'] ?? 'centered';
        $align_css = 'align-items: center;';
        if ($c_pos === 'below_header') {
            $align_css = 'align-items: flex-start; padding-top: 110px;';
        } elseif ($c_pos === 'bottom') {
            $align_css = 'align-items: flex-end; padding-bottom: 90px;';
        } elseif ($c_pos === 'behind_header') {
            $align_css = 'align-items: center;';
            $v_behind = true;
        }

        $t_align = $cfg['text_align'] ?? 'left';
        $h_pos = $cfg['content_align_h'] ?? $t_align;
        if (empty($h_pos)) $h_pos = $t_align;

        $justify_css = 'justify-content: flex-start;';
        $content_margin = 'margin-right: auto; margin-left: 0;';
        if ($t_align === 'center' || $h_pos === 'center') {
            $justify_css = 'justify-content: center;';
            $content_margin = 'margin: 0 auto;';
        } elseif ($t_align === 'right' || $h_pos === 'right') {
            $justify_css = 'justify-content: flex-end;';
            $content_margin = 'margin-left: auto; margin-right: 0;';
        }

        $text_align_css = 'text-align: ' . esc_attr($t_align) . ';';

        $show_btn = !empty($cfg['show_cta_button']);
        $btn_align = $cfg['cta_align'] ?? 'inherit';
        $btn_wrap_align = 'justify-content: flex-start;';
        if ($btn_align === 'center' || ($btn_align === 'inherit' && $t_align === 'center')) {
            $btn_wrap_align = 'justify-content: center; margin: 0 auto;';
        } elseif ($btn_align === 'right' || ($btn_align === 'inherit' && $t_align === 'right')) {
            $btn_wrap_align = 'justify-content: flex-end; margin-left: auto; margin-right: 0;';
        } elseif ($btn_align === 'left') {
            $btn_wrap_align = 'justify-content: flex-start; margin-right: auto; margin-left: 0;';
        }

        $overlay_alpha = floatval(($cfg['bg_overlay_opacity'] ?? 35) / 100);
        $title_color = $cfg['title_color'] ?? '#ffffff';

        $behind_css = $v_behind ? 'position: fixed !important; top: 0 !important; left: 0 !important; right: 0 !important; bottom: 0 !important; width: 100vw !important; height: 100vh !important; height: 100dvh !important; min-height: 100dvh !important; margin: 0 !important; padding: 0 !important; z-index: 1 !important;' : '';
        ?>
        <style>
            <?php if ($v_behind): ?>
            html, body {
                margin: 0 !important;
                padding: 0 !important;
                overflow: hidden !important;
            }
            #wpadminbar {
                display: none !important;
            }
            #cb-header, .site-header, header.site-header, .prontera-header {
                position: fixed !important;
                top: 0 !important;
                left: 0 !important;
                right: 0 !important;
                width: 100% !important;
                z-index: 999999 !important;
                pointer-events: auto !important;
            }
            #<?php echo $wrapper_id; ?> .slide-content {
                padding-top: calc(var(--cb-header-h, 70px) + 20px) !important;
            }
            <?php endif; ?>

            #<?php echo $wrapper_id; ?> {
                --cta-bg: <?php echo esc_html($cfg['cta_bg'] ?? '#00d4aa'); ?>;
                <?php list($r,$g,$b) = sscanf($cfg['cta_bg'] ?? '#00d4aa', "#%02x%02x%02x"); ?>
                --cta-bg-rgb: <?php echo "$r, $g, $b"; ?>;
                --color-pink: <?php echo esc_html(!empty($cfg['title_color']) && $cfg['title_color'] !== '#ffffff' ? $cfg['title_color'] : '#ffd3e0'); ?>;
                --cta-col: <?php echo esc_html($cfg['cta_color'] ?? '#0b0c18'); ?>;
                --cta-hover-bg: <?php echo esc_html($cfg['cta_hover_bg'] ?? '#ffffff'); ?>;
                <?php list($hr,$hg,$hb) = sscanf($cfg['cta_hover_bg'] ?? '#ffffff', "#%02x%02x%02x"); ?>
                --cta-hover-bg-rgb: <?php echo "$hr, $hg, $hb"; ?>;
                --cta-hover-col: <?php echo esc_html($cfg['cta_hover_color'] ?? '#0b0c18'); ?>;
                --cta-rad: <?php echo esc_html($cfg['cta_radius'] ?? '50px'); ?>;
                --title-color: <?php echo esc_html($cfg['title_color'] ?? '#ffd3e0'); ?>;
                --color-white: #ffffff;
                --color-bg: #0c0c0c;
                --font-main: <?php echo esc_html($cfg['title_font'] ?? "'Averia Serif Libre', serif"); ?>;
                --font-label: <?php echo esc_html($cfg['label_font'] ?? "'Averia Serif Libre', serif"); ?>;
                --font-info: <?php echo esc_html($cfg['info_font'] ?? "'Montserrat', sans-serif"); ?>;
                --title-size: <?php echo esc_html($cfg['title_size'] ?? '50px'); ?>;
                --title-lh: 1.2;
                --subtitle-size: <?php echo esc_html($cfg['title_size'] ?? '50px'); ?>;
                --subtitle-lh: 1.1;
                --label-size: <?php echo esc_html($cfg['label_size'] ?? '50px'); ?>;
                --label-underline: <?php echo !empty($cfg['label_underline']) ? 'underline' : 'none'; ?>;
                --info-size: <?php echo esc_html($cfg['info_size'] ?? '20px'); ?>;
                --btn-padding: 0 50px;
                --btn-height: 50px;

                position: relative;
                width: <?php echo $standalone ? '100vw' : '100%'; ?>;
                max-width: <?php echo esc_html($max_w); ?>;
                margin: 0 auto;
                <?php echo $behind_css; ?>
                <?php if ($standalone): ?>
                margin-left: calc(50% - 50vw);
                <?php echo $h_css; ?>
                <?php else: ?>
                <?php echo $h_css; ?>
                border-radius: 16px;
                <?php endif; ?>
                overflow: hidden;
                background-color: var(--color-bg);
                font-family: var(--font-main);
                color: var(--color-white);
                overscroll-behavior: none;
                touch-action: pan-x;
                box-sizing: border-box;
            }

            @media (max-width: 768px) {
                #<?php echo $wrapper_id; ?> {
                    --title-size: 30px;
                    --subtitle-size: 30px;
                    --info-size: 14px;
                    --btn-padding: 0 28px;
                    --btn-height: 44px;
                }
            }

            #<?php echo $wrapper_id; ?> * {
                box-sizing: border-box;
                margin: 0;
                padding: 0;
            }

            #<?php echo $wrapper_id; ?> .slider-container {
                position: relative;
                width: 100%;
                height: 100%;
            }

            #<?php echo $wrapper_id; ?> .slide {
                position: absolute;
                top: 0; left: 0; width: 100%; height: 100%;
                opacity: 0; visibility: hidden;
                transform: translate3d(0, 0, 0);
                transition: transform 0.38s cubic-bezier(0.22, 1, 0.36, 1), opacity 0.25s ease, visibility 0.38s ease;
                z-index: 1;
                display: flex; <?php echo $align_css; ?> <?php echo $justify_css; ?>
            }
            #<?php echo $wrapper_id; ?> .slide.v-animating { will-change: transform; }
            #<?php echo $wrapper_id; ?> .slide.v-dragging {
                transition: none !important;
                opacity: 1 !important;
                visibility: visible !important;
                will-change: transform;
            }
            #<?php echo $wrapper_id; ?> .slide.v-enter-next { transition: none; transform: translate3d(0, 100%, 0); opacity: 1; visibility: visible; z-index: 3; }
            #<?php echo $wrapper_id; ?> .slide.v-enter-prev { transition: none; transform: translate3d(0, -100%, 0); opacity: 1; visibility: visible; z-index: 3; }
            #<?php echo $wrapper_id; ?> .slide.v-exit-next { transform: translate3d(0, -100%, 0); opacity: 1; visibility: visible; z-index: 2; }
            #<?php echo $wrapper_id; ?> .slide.v-exit-prev { transform: translate3d(0, 100%, 0); opacity: 1; visibility: visible; z-index: 2; }

            #<?php echo $wrapper_id; ?> .slide.active {
                opacity: 1; visibility: visible; z-index: 2;
                transform: translate3d(0, 0, 0);
            }
            @media (prefers-reduced-motion: reduce) {
                #<?php echo $wrapper_id; ?> .slide,
                #<?php echo $wrapper_id; ?>-modal,
                #<?php echo $wrapper_id; ?>-modal .v-modal-box {
                    transition: none !important;
                    transform: none !important;
                }
            }

            #<?php echo $wrapper_id; ?> .bg-video-container {
                position: absolute; top: 0; left: 0; width: 100%; height: 100%;
                z-index: -1; overflow: hidden; background: #000;
            }

            #<?php echo $wrapper_id; ?> .bg-video-container::after {
                content: ''; position: absolute; top: 0; left: 0; width: 100%; height: 100%;
                background: rgba(0,0,0,<?php echo esc_attr($overlay_alpha); ?>);
            }

            #<?php echo $wrapper_id; ?> .bg-video {
                width: 100%; height: 100%;
                object-fit: cover; object-position: center;
                transform: scale(1.02);
                transition: transform 10s linear;
            }

            #<?php echo $wrapper_id; ?> .slide-content {
                position: relative; z-index: 10;
                padding: 0 8vw; max-width: 900px;
                width: 100%;
                box-sizing: border-box;
                <?php echo $content_margin; ?>
                <?php echo $text_align_css; ?>
            }

            #<?php echo $wrapper_id; ?> .label {
                font-family: var(--font-label);
                font-size: var(--label-size, 50px); font-weight: 700;
                line-height: var(--title-lh, 1.2);
                text-decoration: var(--label-underline, underline);
                letter-spacing: -1px;
                color: var(--color-white, #ffffff); margin-bottom: 8px;
                transform: translateY(30px); opacity: 0;
                transition: transform 0.6s cubic-bezier(0.25, 1, 0.5, 1), opacity 0.6s ease;
                <?php echo ($t_align === 'center') ? 'margin-left:auto; margin-right:auto; display:table;' : (($t_align === 'right') ? 'margin-left:auto; margin-right:0; display:table;' : 'margin-right:auto; margin-left:0; display:table;'); ?>
            }

            #<?php echo $wrapper_id; ?> .title {
                font-family: var(--font-main);
                font-size: var(--subtitle-size, var(--title-size)); font-weight: 700; line-height: var(--subtitle-lh, var(--title-lh));
                color: var(--color-pink, #ffd3e0); letter-spacing: -3px; margin-bottom: 12px;
                transform: translateY(30px); opacity: 0;
                transition: transform 0.6s cubic-bezier(0.25, 1, 0.5, 1), opacity 0.6s ease;
                transition-delay: 0.1s;
                text-align: <?php echo esc_attr($t_align); ?>;
            }

            #<?php echo $wrapper_id; ?> .info {
                font-family: var(--font-info, var(--font-label));
                font-size: var(--info-size, 20px); font-weight: 400; letter-spacing: 0;
                color: var(--color-white, #ffffff);
                margin-top: 15px; margin-bottom: 25px; opacity: 0.9;
                transform: translateY(30px); opacity: 0;
                transition: transform 0.6s cubic-bezier(0.25, 1, 0.5, 1), opacity 0.6s ease;
                transition-delay: 0.2s;
                text-align: <?php echo esc_attr($t_align); ?>;
            }

            #<?php echo $wrapper_id; ?> .btn-view-wrap {
                display: flex;
                width: 100%;
                <?php echo $btn_wrap_align; ?>
                margin-top: 15px;
            }

            #<?php echo $wrapper_id; ?> .btn-view {
                font-family: var(--font-label); font-size: 14px; font-weight: 600;
                color: <?php echo esc_html($cfg['cta_color'] ?? '#0b0c18'); ?>; text-transform: uppercase; text-decoration: none;
                line-height: var(--btn-height); height: var(--btn-height);
                padding: var(--btn-padding); background: <?php echo esc_html($cfg['cta_bg'] ?? '#00d4aa'); ?>;
                border: 1px solid <?php echo esc_html($cfg['cta_bg'] ?? '#00d4aa'); ?>;
                border-radius: <?php echo esc_html($cfg['cta_radius'] ?? '30px'); ?>; cursor: pointer;
                box-shadow: 0px 4px 15px rgba(0,0,0,0.3);
                display: inline-flex; align-items: center; justify-content: center;
                transform: translateY(30px); opacity: 0;
                transition: transform 0.6s cubic-bezier(0.25, 1, 0.5, 1), opacity 0.6s ease, background 0.3s, color 0.3s, border-color 0.3s;
                transition-delay: 0.3s;
            }


            /* ══════ 🔘 ESTILOS DE BOTÓN CTA DE ALTO IMPACTO ══════ */
            
            /* 1. Píldora Sólida */
            #<?php echo $wrapper_id; ?>.v-btn-style-solid_pill .btn-view,
            .v-btn-style-solid_pill .btn-view {
                background: var(--cta-bg, #00d4aa) !important;
                color: var(--cta-col, #0b0c18) !important;
                border-radius: var(--cta-rad, 30px) !important;
                border: 1px solid var(--cta-bg, #00d4aa) !important;
                box-shadow: 0 4px 15px rgba(0,0,0,0.35) !important;
            }
            #<?php echo $wrapper_id; ?>.v-btn-style-solid_pill .btn-view:hover,
            .v-btn-style-solid_pill .btn-view:hover {
                background: var(--cta-hover-bg, #ffffff) !important;
                color: var(--cta-hover-col, #0b0c18) !important;
                border-color: var(--cta-hover-bg, #ffffff) !important;
                box-shadow: 0 6px 20px rgba(0,0,0,0.5) !important;
            }

            /* 2. Glassmorphism Cristal */
            #<?php echo $wrapper_id; ?>.v-btn-style-glassmorphism .btn-view,
            .v-btn-style-glassmorphism .btn-view {
                background: rgba(var(--cta-bg-rgb, 255, 255, 255), 0.18) !important;
                color: var(--cta-col, #ffffff) !important;
                backdrop-filter: blur(14px) !important;
                -webkit-backdrop-filter: blur(14px) !important;
                border: 1.5px solid var(--cta-bg, rgba(255, 255, 255, 0.4)) !important;
                border-radius: var(--cta-rad, 30px) !important;
                box-shadow: 0 8px 24px rgba(0,0,0,0.4), inset 0 1px 0 rgba(255,255,255,0.4) !important;
            }
            #<?php echo $wrapper_id; ?>.v-btn-style-glassmorphism .btn-view:hover,
            .v-btn-style-glassmorphism .btn-view:hover {
                background: var(--cta-hover-bg, rgba(255, 255, 255, 0.3)) !important;
                color: var(--cta-hover-col, #ffffff) !important;
                border-color: var(--cta-hover-bg, #ffffff) !important;
                box-shadow: 0 10px 30px rgba(var(--cta-bg-rgb, 0, 212, 170), 0.5) !important;
            }

            /* 3. Neón Cyberpunk */
            #<?php echo $wrapper_id; ?>.v-btn-style-neon_glow .btn-view,
            .v-btn-style-neon_glow .btn-view {
                background: rgba(11, 12, 24, 0.95) !important;
                color: var(--cta-col, var(--cta-bg, #00d4aa)) !important;
                border: 2px solid var(--cta-bg, #00d4aa) !important;
                border-radius: var(--cta-rad, 30px) !important;
                box-shadow: 0 0 20px var(--cta-bg, #00d4aa), inset 0 0 12px rgba(var(--cta-bg-rgb, 0, 212, 170), 0.25) !important;
                text-shadow: 0 0 8px var(--cta-bg, #00d4aa) !important;
            }
            #<?php echo $wrapper_id; ?>.v-btn-style-neon_glow .btn-view:hover,
            .v-btn-style-neon_glow .btn-view:hover {
                background: var(--cta-hover-bg, var(--cta-bg, #00d4aa)) !important;
                color: var(--cta-hover-col, #0b0c18) !important;
                border-color: var(--cta-hover-bg, var(--cta-bg, #00d4aa)) !important;
                box-shadow: 0 0 32px var(--cta-hover-bg, var(--cta-bg, #00d4aa)) !important;
                text-shadow: none !important;
            }

            /* 4. Brutalist Sharp Tech */
            #<?php echo $wrapper_id; ?>.v-btn-style-brutalist_tech .btn-view,
            .v-btn-style-brutalist_tech .btn-view {
                background: var(--cta-bg, #ffffff) !important;
                color: var(--cta-col, #000000) !important;
                border: 2.5px solid var(--cta-col, #000000) !important;
                border-radius: 0px !important;
                box-shadow: 5px 5px 0px var(--cta-hover-bg, #00d4aa) !important;
                font-family: monospace, sans-serif !important;
                font-weight: 600 !important;
                letter-spacing: 1px !important;
                transform: none !important;
            }
            #<?php echo $wrapper_id; ?>.v-btn-style-brutalist_tech .btn-view:hover,
            .v-btn-style-brutalist_tech .btn-view:hover {
                background: var(--cta-hover-bg, #00d4aa) !important;
                color: var(--cta-hover-col, #000000) !important;
                border-color: var(--cta-hover-col, #000000) !important;
                box-shadow: 2px 2px 0px var(--cta-col, #000000) !important;
                transform: translate(3px, 3px) !important;
            }

            /* 5. Minimal Ghost Outline / Outline Pill (Mantis Theme) */
            #<?php echo $wrapper_id; ?>.v-btn-style-minimal_outline .btn-view,
            .v-btn-style-minimal_outline .btn-view,
            #<?php echo $wrapper_id; ?>.v-btn-style-outline_pill .btn-view,
            .v-btn-style-outline_pill .btn-view {
                background: transparent !important;
                color: var(--cta-col, #ffffff) !important;
                border: 1px solid var(--cta-bg, #ffffff) !important;
                border-radius: var(--cta-rad, 50px) !important;
                padding: var(--btn-padding, 0 50px) !important;
                height: var(--btn-height, 50px) !important;
                line-height: var(--btn-height, 50px) !important;
                font-family: var(--font-main) !important;
                font-size: 16px !important;
                font-weight: 400 !important;
                text-transform: uppercase !important;
                box-shadow: 0px 2px 5px rgba(0,0,0,0.3) !important;
                transition: transform 0.6s cubic-bezier(0.25, 1, 0.5, 1), opacity 0.6s ease, background 0.3s, color 0.3s !important;
            }
            #<?php echo $wrapper_id; ?>.v-btn-style-minimal_outline .btn-view:hover,
            .v-btn-style-minimal_outline .btn-view:hover,
            #<?php echo $wrapper_id; ?>.v-btn-style-outline_pill .btn-view:hover,
            .v-btn-style-outline_pill .btn-view:hover {
                background: var(--cta-hover-bg, #ffffff) !important;
                color: var(--cta-hover-col, #0c0c0c) !important;
                border-color: var(--cta-hover-bg, #ffffff) !important;
            }

            /* 6. Luxury Gold Satin */
            #<?php echo $wrapper_id; ?>.v-btn-style-gold_luxury .btn-view,
            .v-btn-style-gold_luxury .btn-view {
                background: linear-gradient(135deg, rgba(var(--cta-bg-rgb, 201, 168, 76), 0.25) 0%, #151006 100%) !important;
                color: var(--cta-col, #fef08a) !important;
                border: 1.5px solid var(--cta-bg, #c9a84c) !important;
                border-radius: var(--cta-rad, 6px) !important;
                box-shadow: 0 8px 24px rgba(var(--cta-bg-rgb, 201, 168, 76), 0.35), inset 0 1px 0 rgba(254, 240, 138, 0.4) !important;
                font-family: 'Playfair Display', Georgia, serif !important;
                font-style: italic !important;
                letter-spacing: 1px !important;
            }
            #<?php echo $wrapper_id; ?>.v-btn-style-gold_luxury .btn-view:hover,
            .v-btn-style-gold_luxury .btn-view:hover {
                background: var(--cta-hover-bg, #c9a84c) !important;
                color: var(--cta-hover-col, #000000) !important;
                border-color: var(--cta-hover-bg, #c9a84c) !important;
                box-shadow: 0 10px 30px rgba(var(--cta-bg-rgb, 201, 168, 76), 0.6) !important;
            }

            /* 7. Magnetic Gradient Sunset */
            #<?php echo $wrapper_id; ?>.v-btn-style-magnetic_gradient .btn-view,
            .v-btn-style-magnetic_gradient .btn-view {
                background: linear-gradient(135deg, var(--cta-bg, #00d4aa) 0%, var(--cta-hover-bg, #3b82f6) 100%) !important;
                color: var(--cta-col, #ffffff) !important;
                border: none !important;
                border-radius: var(--cta-rad, 30px) !important;
                box-shadow: 0 8px 25px rgba(var(--cta-bg-rgb, 0, 212, 170), 0.45) !important;
            }
            #<?php echo $wrapper_id; ?>.v-btn-style-magnetic_gradient .btn-view:hover,
            .v-btn-style-magnetic_gradient .btn-view:hover {
                background: linear-gradient(135deg, var(--cta-hover-bg, #3b82f6) 0%, var(--cta-bg, #00d4aa) 100%) !important;
                color: var(--cta-hover-col, #ffffff) !important;
                box-shadow: 0 10px 30px rgba(var(--cta-hover-bg-rgb, 59, 130, 246), 0.6) !important;
            }

            /* 8. Terminal Command Tag */
            #<?php echo $wrapper_id; ?>.v-btn-style-terminal_tag .btn-view,
            .v-btn-style-terminal_tag .btn-view {
                background: #090a14 !important;
                color: var(--cta-col, var(--cta-bg, #00d4aa)) !important;
                border: 1.5px solid var(--cta-bg, #00d4aa) !important;
                border-radius: 4px !important;
                font-family: monospace !important;
                letter-spacing: 2px !important;
                box-shadow: 0 0 12px rgba(var(--cta-bg-rgb, 0,212,170), 0.25) !important;
            }
            #<?php echo $wrapper_id; ?>.v-btn-style-terminal_tag .btn-view:hover,
            .v-btn-style-terminal_tag .btn-view:hover {
                background: var(--cta-hover-bg, var(--cta-bg, #00d4aa)) !important;
                color: var(--cta-hover-col, #000000) !important;
                border-color: var(--cta-hover-bg, var(--cta-bg, #00d4aa)) !important;
            }
            
            #<?php echo $wrapper_id; ?> .btn-view {
                transition: transform 0.35s cubic-bezier(0.22, 1, 0.36, 1), opacity 0.35s ease, background-color 0.22s ease, color 0.22s ease, border-color 0.22s ease !important;
                -webkit-tap-highlight-color: transparent;
            }
            #<?php echo $wrapper_id; ?> .btn-view:hover {
                background: <?php echo esc_html($cfg['cta_hover_bg'] ?? '#ffffff'); ?> !important;
                color: <?php echo esc_html($cfg['cta_hover_color'] ?? '#0b0c18'); ?> !important;
                border-color: <?php echo esc_html($cfg['cta_hover_bg'] ?? '#ffffff'); ?> !important;
                transform: translateY(-1px) !important;
            }
            #<?php echo $wrapper_id; ?> .btn-view:focus-visible {
                outline: 2px solid #ffffff !important;
                outline-offset: 3px !important;
            }
            #<?php echo $wrapper_id; ?> .btn-view:active {
                transform: scale(0.97) !important;
            }

            #<?php echo $wrapper_id; ?> .slide.active .label,
            #<?php echo $wrapper_id; ?> .slide.active .title,
            #<?php echo $wrapper_id; ?> .slide.active .info,
            #<?php echo $wrapper_id; ?> .slide.active .btn-view {
                transform: translateY(0); opacity: 1;
            }


            /* ══════ 🎬 ANIMACIONES DE CARGA DE TEXTO EN PORTADA ══════ */
            .tw-cursor {
                display: inline-block;
                color: var(--cta-bg, #00d4aa);
                font-weight: 300;
                margin-left: 2px;
                animation: v-tw-blink 0.8s infinite;
            }
            @keyframes v-tw-blink {
                0%, 100% { opacity: 1; }
                50% { opacity: 0; }
            }

            /* 1. Fade Up */
            .v-anim-fade_up .slide.active .label { transform: translateY(0); opacity: 1; transition: transform 0.6s cubic-bezier(0.16, 1, 0.3, 1), opacity 0.6s ease; transition-delay: 0.1s; }
            .v-anim-fade_up .slide.active .title { transform: translateY(0); opacity: 1; transition: transform 0.7s cubic-bezier(0.16, 1, 0.3, 1), opacity 0.7s ease; transition-delay: 0.25s; }
            .v-anim-fade_up .slide.active .info { transform: translateY(0); opacity: 1; transition: transform 0.7s cubic-bezier(0.16, 1, 0.3, 1), opacity 0.7s ease; transition-delay: 0.4s; }
            .v-anim-fade_up .slide.active .btn-view { transform: translateY(0); opacity: 1; transition: transform 0.7s cubic-bezier(0.16, 1, 0.3, 1), opacity 0.7s ease; transition-delay: 0.55s; }

            /* 2. Blur Reveal */
            .v-anim-blur_in .label, .v-anim-blur_in .title, .v-anim-blur_in .info, .v-anim-blur_in .btn-view { filter: blur(14px); opacity: 0; transform: scale(0.97); }
            .v-anim-blur_in .slide.active .label { filter: blur(0); opacity: 1; transform: scale(1); transition: filter 0.6s ease, opacity 0.6s ease, transform 0.6s ease; transition-delay: 0.1s; }
            .v-anim-blur_in .slide.active .title { filter: blur(0); opacity: 1; transform: scale(1); transition: filter 0.8s ease, opacity 0.8s ease, transform 0.8s ease; transition-delay: 0.25s; }
            .v-anim-blur_in .slide.active .info { filter: blur(0); opacity: 1; transform: scale(1); transition: filter 0.8s ease, opacity 0.8s ease, transform 0.8s ease; transition-delay: 0.4s; }
            .v-anim-blur_in .slide.active .btn-view { filter: blur(0); opacity: 1; transform: scale(1); transition: filter 0.8s ease, opacity 0.8s ease, transform 0.8s ease; transition-delay: 0.55s; }

            /* 3. Letter Spacing Cinematic Expansion */
            .v-anim-letter_spacing .title { letter-spacing: -6px; opacity: 0; }
            .v-anim-letter_spacing .slide.active .label { opacity: 1; transform: translateY(0); transition: opacity 0.5s ease; }
            .v-anim-letter_spacing .slide.active .title { letter-spacing: -1px; opacity: 1; transform: translateY(0); transition: letter-spacing 1s cubic-bezier(0.16, 1, 0.3, 1), opacity 0.8s ease; transition-delay: 0.15s; }
            .v-anim-letter_spacing .slide.active .info { opacity: 0.85; transform: translateY(0); transition: opacity 0.8s ease; transition-delay: 0.45s; }
            .v-anim-letter_spacing .slide.active .btn-view { opacity: 1; transform: translateY(0); transition: opacity 0.8s ease; transition-delay: 0.6s; }

            /* 4. Mask Wipe */
            .v-anim-mask_wipe .title, .v-anim-mask_wipe .label, .v-anim-mask_wipe .info { clip-path: polygon(0 0, 0 0, 0 100%, 0 100%); opacity: 0; }
            .v-anim-mask_wipe .slide.active .label { clip-path: polygon(0 0, 100% 0, 100% 100%, 0 100%); opacity: 1; transition: clip-path 0.6s cubic-bezier(0.16, 1, 0.3, 1), opacity 0.3s; transition-delay: 0.1s; }
            .v-anim-mask_wipe .slide.active .title { clip-path: polygon(0 0, 100% 0, 100% 100%, 0 100%); opacity: 1; transition: clip-path 0.8s cubic-bezier(0.16, 1, 0.3, 1), opacity 0.3s; transition-delay: 0.25s; }
            .v-anim-mask_wipe .slide.active .info { clip-path: polygon(0 0, 100% 0, 100% 100%, 0 100%); opacity: 1; transition: clip-path 0.8s cubic-bezier(0.16, 1, 0.3, 1), opacity 0.3s; transition-delay: 0.45s; }
            .v-anim-mask_wipe .slide.active .btn-view { opacity: 1; transform: translateY(0); transition: opacity 0.6s ease; transition-delay: 0.6s; }

            #<?php echo $wrapper_id; ?> .counter-wrapper {
                position: absolute; bottom: 40px; right: 40px; z-index: 20;
                font-size: 14px; letter-spacing: 2px; display: flex; align-items: center; gap: 10px; opacity: 0.8;
                font-family: var(--font-label, sans-serif);
                color: #ffffff;
            }
            #<?php echo $wrapper_id; ?>.v-counter-pill .counter-wrapper {
                font-size: 13px; letter-spacing: 2px; gap: 8px; opacity: 0.85;
                background: rgba(14, 15, 26, 0.65); backdrop-filter: blur(10px);
                padding: 6px 12px; border-radius: 20px; border: 1px solid rgba(255,255,255,0.1);
            }
            @media (max-width: 768px) {
                #<?php echo $wrapper_id; ?> .counter-wrapper {
                    bottom: 20px; right: 20px; font-size: 11px;
                }
            }

            /* Botón / Flecha de siguiente diapositiva (Mantis Bouncing Chevron) */
            #<?php echo $wrapper_id; ?> .next-arrow {
                position: absolute; bottom: 40px; left: 50%; transform: translateX(-50%);
                z-index: 25; cursor: pointer; width: 40px; height: 40px;
                display: flex; justify-content: center; align-items: center;
                opacity: 0.7; transition: opacity 0.3s;
                animation: v-next-bounce 2s infinite;
                color: #ffffff;
            }
            #<?php echo $wrapper_id; ?> .next-arrow:hover {
                opacity: 1;
            }
            #<?php echo $wrapper_id; ?> .next-arrow[data-next-title]::after,
            #<?php echo $wrapper_id; ?> .v-scroll-indicator[data-next-title]::after {
                content: attr(data-next-title);
                position: absolute;
                bottom: calc(100% + 10px);
                left: 50%;
                transform: translateX(-50%) translateY(4px);
                background: rgba(10, 10, 12, 0.86);
                color: #ffffff;
                border: 1px solid rgba(255, 255, 255, 0.16);
                backdrop-filter: blur(8px);
                -webkit-backdrop-filter: blur(8px);
                padding: 5px 12px;
                border-radius: 999px;
                font-size: 11px;
                font-weight: 500;
                letter-spacing: 0.02em;
                text-transform: none;
                white-space: nowrap;
                pointer-events: none;
                opacity: 0;
                transition: opacity 0.18s ease, transform 0.18s ease;
                max-width: min(82vw, 340px);
                overflow: hidden;
                text-overflow: ellipsis;
            }
            @media (hover: hover) {
                #<?php echo $wrapper_id; ?> .next-arrow[data-next-title]:hover::after,
                #<?php echo $wrapper_id; ?> .v-scroll-indicator[data-next-title]:hover::after {
                    opacity: 1;
                    transform: translateX(-50%) translateY(0);
                }
            }
            #<?php echo $wrapper_id; ?> .next-arrow svg {
                width: 24px; height: 24px; fill: currentColor;
            }
            @keyframes v-next-bounce {
                0%, 20%, 50%, 80%, 100% { transform: translateY(0) translateX(-50%); }
                40% { transform: translateY(-10px) translateX(-50%); }
                60% { transform: translateY(-5px) translateX(-50%); }
            }

            /* Botón de Swype / Scroll Vertical Unificado con Prontera SPA (estilo pill) */
            #<?php echo $wrapper_id; ?> .v-scroll-indicator {
                position: absolute; bottom: 30px; left: 50%; transform: translateX(-50%);
                z-index: 9999 !important; pointer-events: auto !important; cursor: pointer !important;
                display: flex; align-items: center; gap: 7px;
                padding: 8px 16px; border-radius: 24px;
                background: rgba(14, 15, 26, 0.78);
                backdrop-filter: blur(12px); -webkit-backdrop-filter: blur(12px);
                border: 1px solid rgba(255, 255, 255, 0.15);
                color: #ffffff;
                font-family: var(--font-label, sans-serif);
                font-size: 11px; font-weight: 700; letter-spacing: 0.05em; text-transform: uppercase;
                user-select: none;
                transition: opacity 0.35s ease, transform 0.3s cubic-bezier(0.34, 1.56, 0.64, 1), background 0.25s, border-color 0.25s, color 0.25s;
                animation: v-indicator-bounce 2s infinite ease-in-out;
                box-shadow: 0 4px 20px rgba(0,0,0,0.4);
            }
            #<?php echo $wrapper_id; ?> .v-scroll-indicator svg {
                width: 13px; height: 13px; stroke: currentColor;
                transition: transform 0.22s cubic-bezier(0.34, 1.56, 0.64, 1);
            }
            #<?php echo $wrapper_id; ?> .v-scroll-indicator:hover {
                background: rgba(0, 212, 170, 0.18);
                border-color: var(--color-pink, #00d4aa);
                color: var(--color-pink, #00d4aa);
                box-shadow: 0 0 20px rgba(0,212,170,0.35);
                transform: translateX(-50%) scale(1.04);
            }
            #<?php echo $wrapper_id; ?> .v-scroll-indicator:hover svg {
                transform: scaleY(1.35) translateY(1px);
            }
            @keyframes v-indicator-bounce {
                0%, 20%, 50%, 80%, 100% { transform: translateX(-50%) translateY(0); }
                40% { transform: translateX(-50%) translateY(-6px); }
                60% { transform: translateX(-50%) translateY(-3px); }
            }
            @media (max-width: 640px) {
                #<?php echo $wrapper_id; ?> .v-scroll-indicator {
                    bottom: 20px;
                    padding: 7px 13px;
                    font-size: 10px;
                }
                #<?php echo $wrapper_id; ?> .v-scroll-indicator svg {
                    width: 11px; height: 11px;
                }
            }

            /* Modal Video Lightbox (animación GPU + centrado 100dvh en desktop y móvil) */
            #<?php echo $wrapper_id; ?>-modal {
                position: fixed; inset: 0; z-index: 999999;
                width: 100vw; height: 100vh; height: 100dvh;
                padding: max(56px, env(safe-area-inset-top, 16px)) 16px max(20px, env(safe-area-inset-bottom, 16px));
                box-sizing: border-box;
                background: rgba(0, 0, 0, 0.9); backdrop-filter: blur(12px); -webkit-backdrop-filter: blur(12px);
                display: flex; align-items: center; justify-content: center;
                opacity: 0; visibility: hidden; pointer-events: none;
                transition: opacity 0.26s ease, visibility 0.26s ease;
            }
            #<?php echo $wrapper_id; ?>-modal.active { opacity: 1; visibility: visible; pointer-events: auto; }
            #<?php echo $wrapper_id; ?>-modal .v-modal-box {
                position: relative;
                width: min(94vw, 1100px);
                max-height: calc(100dvh - 96px);
                aspect-ratio: 16 / 9;
                background: #000; border-radius: 14px; overflow: hidden;
                box-shadow: 0 24px 60px rgba(0, 0, 0, 0.85);
                border: 1px solid rgba(255, 255, 255, 0.14);
                transform: scale(0.93) translate3d(0, 12px, 0);
                opacity: 0;
                transition: transform 0.28s cubic-bezier(0.22, 1, 0.36, 1), opacity 0.24s ease;
            }
            #<?php echo $wrapper_id; ?>-modal.active .v-modal-box {
                transform: scale(1) translate3d(0, 0, 0);
                opacity: 1;
            }
            #<?php echo $wrapper_id; ?>-modal .v-modal-close {
                position: fixed;
                top: max(14px, env(safe-area-inset-top, 14px));
                right: 16px;
                z-index: 1000001;
                width: 42px; height: 42px; border-radius: 9999px;
                display: flex; align-items: center; justify-content: center;
                background: rgba(15, 23, 42, 0.8); color: #fff;
                border: 1px solid rgba(255, 255, 255, 0.22);
                font-size: 22px; line-height: 1; cursor: pointer;
                opacity: 0.9; transition: opacity 0.2s ease, transform 0.18s ease, background-color 0.2s ease;
            }
            #<?php echo $wrapper_id; ?>-modal .v-modal-close:hover { opacity: 1; background: rgba(30, 41, 59, 0.95); transform: scale(1.06); }
            #<?php echo $wrapper_id; ?>-modal .v-modal-close:focus-visible { outline: 2px solid #fff; outline-offset: 2px; }
        </style>

        <?php 
        $cta_style_cls = 'v-btn-style-' . esc_attr((!empty($cfg['cta_style']) && $cfg['cta_style'] !== 'solid') ? $cfg['cta_style'] : 'solid_pill');
        $text_anim_cls = 'v-anim-' . esc_attr($cfg['text_animation'] ?? 'typewriter');
        ?>
        <div id="<?php echo $wrapper_id; ?>" class="prontera-videacao-slider <?php echo $cta_style_cls; ?> <?php echo $text_anim_cls; ?>" data-text-anim="<?php echo esc_attr($cfg['text_animation'] ?? 'typewriter'); ?>">
            <div class="slider-container">
                <?php foreach ($slides as $i => $slide): ?>
                <div class="slide <?php echo $i === 0 ? 'active' : ''; ?>" data-index="<?php echo $i; ?>">
                    <div class="bg-video-container">
                        <?php if (!empty($slide['bgVideo'])): ?>
                            <?php if (preg_match('/\.(mp4|webm|ogv)$/i', $slide['bgVideo'])): ?>
                                <video class="bg-video" autoplay loop muted playsinline poster="<?php echo esc_url($slide['poster'] ?? ''); ?>">
                                    <source src="<?php echo esc_url($slide['bgVideo']); ?>" type="video/webm">
                                </video>
                            <?php else: ?>
                                <img src="<?php echo esc_url($slide['bgVideo']); ?>" class="bg-video" alt="">
                            <?php endif; ?>
                        <?php endif; ?>
                    </div>
                    <div class="slide-content">
                        <?php if (!empty($slide['label'])): ?>
                            <div class="label"><?php echo esc_html($slide['label']); ?></div>
                        <?php endif; ?>
                        <div class="title"><?php echo esc_html($slide['title'] ?? ''); ?></div>
                        <?php if (!empty($slide['info'])): ?>
                            <div class="info"><?php echo esc_html($slide['info']); ?></div>
                        <?php endif; ?>
                        <?php
                        $btn_video_url = !empty($slide['fullVideo']) ? $slide['fullVideo'] : ($slide['bgVideo'] ?? '');
                        $btn_is_img = !empty($btn_video_url) && preg_match('/\.(jpg|jpeg|png|gif|webp)(\?|$)/i', $btn_video_url);
                        if ($show_btn && !empty($btn_video_url) && !$btn_is_img):
                        ?>
                            <div class="btn-view-wrap">
                                <?php if (($cfg['cta_open_mode'] ?? 'modal') === 'direct_link'): ?>
                                    <a href="<?php echo esc_url($btn_video_url); ?>" target="_blank" rel="noopener" class="btn-view">
                                        <?php echo esc_html(!empty($slide['button_text']) ? $slide['button_text'] : 'Ver Completo'); ?>
                                    </a>
                                <?php else: ?>
                                    <button type="button" class="btn-view open-v-modal" data-url="<?php echo esc_url($btn_video_url); ?>">
                                        <?php echo esc_html(!empty($slide['button_text']) ? $slide['button_text'] : 'Ver Completo'); ?>
                                    </button>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endforeach; ?>

                <?php if (!empty($cfg['show_counter'])): ?>
                <div class="counter-wrapper">
                    <?php if (($cfg['counter_style'] ?? '') === 'dash_three'): ?>
                        <span class="v-current">001</span>
                        <span>&mdash;</span>
                        <span class="v-total"><?php echo str_pad(count($slides), 3, '0', STR_PAD_LEFT); ?></span>
                    <?php else: ?>
                        <span class="v-current">01</span> / <span class="v-total"><?php echo str_pad(count($slides), 2, '0', STR_PAD_LEFT); ?></span>
                    <?php endif; ?>
                </div>
                <?php endif; ?>

                <?php
                $spa_opts_v = get_option('prontera_spa_options', []);
                $use_global_scroll_btn = !isset($spa_opts_v['catalogo_beta_videacao_global_scroll_btn']) || !empty($spa_opts_v['catalogo_beta_videacao_global_scroll_btn']);
                ?>
                <?php if (!empty($cfg['show_next_arrow'])): ?>
                    <?php if (($cfg['arrow_style'] ?? 'bouncing_chevron') === 'pill'): ?>
                    <div class="v-scroll-indicator cb-scroll-indicator cb-scroll-indicator--pill next-arrow" role="button" aria-label="Deslizar a la siguiente diapositiva" title="Deslizar para explorar">
                        <span>Deslizá para explorar</span>
                        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M12 5v14M19 12l-7 7-7-7"/></svg>
                    </div>
                    <?php else: ?>
                    <div class="next-arrow" id="<?php echo $wrapper_id; ?>-next-btn" role="button" aria-label="Siguiente diapositiva" title="Siguiente">
                        <svg viewBox="0 0 24 24">
                            <path d="M7.41 8.59L12 13.17l4.59-4.58L18 10l-6 6-6-6 1.41-1.41z"/>
                        </svg>
                    </div>
                    <?php endif; ?>
                    <?php if ($use_global_scroll_btn): ?>
                    <script>
                    try {
                        if (window.self !== window.top) {
                            var _vOwnArrow = document.querySelector('#<?php echo $wrapper_id; ?> .v-scroll-indicator, #<?php echo $wrapper_id; ?> .next-arrow');
                            if (_vOwnArrow) _vOwnArrow.style.display = 'none';
                        }
                    } catch(e) {}
                    </script>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>

        <div id="<?php echo $wrapper_id; ?>-modal">
            <div class="v-modal-box">
                <button type="button" class="v-modal-close" title="Cerrar video">✕</button>
                <div class="v-modal-body" style="width:100%; height:100%;"></div>
            </div>
        </div>

        <script>
        (function() {
            var wrapper = document.getElementById('<?php echo $wrapper_id; ?>');
            var modal = document.getElementById('<?php echo $wrapper_id; ?>-modal');
            if (!wrapper) return;

            var slides = wrapper.querySelectorAll('.slide');
            var total = slides.length;
            var currentIdx = 0;
            var currentEl = wrapper.querySelector('.v-current');
            var arrow = wrapper.querySelector('.next-arrow') || wrapper.querySelector('.v-scroll-indicator');
            var isScrolling = false;
            var animTimer = null;
            var padLen = <?php echo (($cfg['counter_style'] ?? '') === 'dash_three') ? '3' : '2'; ?>;

            function clearSlideState(el) {
                if (!el) return;
                el.classList.remove('v-animating', 'v-dragging', 'v-enter-next', 'v-enter-prev', 'v-exit-next', 'v-exit-prev');
                el.style.transform = '';
                el.style.zIndex = '';
            }

            function updateCounter() {
                if (currentEl) {
                    currentEl.textContent = String(currentIdx + 1).padStart(padLen, '0');
                }
                if (typeof syncNextArrowTitle === 'function') syncNextArrowTitle();
            }

            function cleanupAllExcept(activeIdx) {
                for (var i = 0; i < total; i++) {
                    clearSlideState(slides[i]);
                    if (i === activeIdx) {
                        slides[i].classList.add('active');
                    } else {
                        slides[i].classList.remove('active');
                    }
                }
            }

            function goToSlide(idx, dirOverride) {
                if (total <= 1) return;
                var prevIdx = currentIdx;
                var nextIdx = (idx + total) % total;
                if (prevIdx === nextIdx) return;

                if (animTimer) {
                    clearTimeout(animTimer);
                    animTimer = null;
                }
                cleanupAllExcept(prevIdx);

                var goingNext = (typeof dirOverride === 'number') ? (dirOverride > 0) : (idx > prevIdx);
                var outEl = slides[prevIdx];
                var inEl = slides[nextIdx];

                outEl.classList.add('v-animating');
                inEl.classList.add('v-animating');
                inEl.classList.add(goingNext ? 'v-enter-next' : 'v-enter-prev');

                // Force reflow so the starting ±100% position is committed before animating
                void inEl.offsetHeight;

                requestAnimationFrame(function() {
                    outEl.classList.remove('active');
                    outEl.classList.add(goingNext ? 'v-exit-next' : 'v-exit-prev');
                    inEl.classList.remove('v-enter-next', 'v-enter-prev');
                    inEl.classList.add('active');
                });

                animTimer = setTimeout(function() {
                    clearSlideState(outEl);
                    clearSlideState(inEl);
                    animTimer = null;
                }, 410);

                currentIdx = nextIdx;
                updateCounter();
                if (navigator.vibrate) {
                    try { navigator.vibrate(20); } catch(e){}
                }
            }

            function getNextSlideTitle() {
                if (total <= 1) return '';
                var nextSlide = slides[(currentIdx + 1) % total];
                if (!nextSlide) return '';
                var tEl = nextSlide.querySelector('.title');
                return tEl ? tEl.textContent.trim() : '';
            }

            function syncNextArrowTitle(isPeeking) {
                var nt = getNextSlideTitle();
                if (arrow) {
                    if (nt) {
                        arrow.setAttribute('data-next-title', nt);
                        arrow.setAttribute('title', nt);
                    } else {
                        arrow.removeAttribute('data-next-title');
                        arrow.removeAttribute('title');
                    }
                }
                try {
                    var pWin = getParentWin();
                    if (pWin && typeof pWin.cbSetScrollNextLabel === 'function') {
                        pWin.cbSetScrollNextLabel(nt, !!isPeeking);
                    }
                } catch(e){}
            }

            // Exponer funciones globales para que el botón de Prontera SPA controle la navegación vertical de Videacao
            window.pronteraNextSlide = function() {
                goToSlide(currentIdx + 1);
                syncNextArrowTitle();
            };
            window.pronteraPrevSlide = function() {
                goToSlide(currentIdx - 1);
                syncNextArrowTitle();
            };
            window.pronteraGetNextSlideTitle = getNextSlideTitle;

            syncNextArrowTitle();

            if (arrow) {
                arrow.addEventListener('click', function(e) {
                    e.stopPropagation();
                    e.preventDefault();
                    goToSlide(currentIdx + 1);
                });
            }

            // Wheel / Trackpad Scroll Navigation
            wrapper.addEventListener('wheel', function(e) {
                if (modal && modal.classList.contains('active')) return;
                if (isScrolling) return;
                if (Math.abs(e.deltaY) > 15) {
                    e.preventDefault();
                    isScrolling = true;
                    if (e.deltaY > 0) {
                        goToSlide(currentIdx + 1);
                    } else {
                        goToSlide(currentIdx - 1);
                    }
                    setTimeout(function() { isScrolling = false; }, 600);
                }
            }, { passive: false });

            // Touch Swipe Navigation (Mobile) - Reels 1:1 Vertical Drag + Horizontal Peek
            var touchStartX = 0;
            var touchStartY = 0;
            var touchStartTime = 0;
            var touchIsDragging = false;
            var dragAxis = null; // 'v' | 'h' | null
            var activeDragSlide = null;
            var peekSlide = null;
            var peekDir = 0; // +1 next (below), -1 prev (above)
            var containerH = 0;

            function getParentWin() {
                try {
                    return (window.parent && window.parent !== window) ? window.parent : window;
                } catch(err) {
                    return window;
                }
            }

            function finishVerticalDrag(shouldCommit, dy) {
                if (!activeDragSlide) return;
                var cur = activeDragSlide;
                var target = peekSlide;
                var dir = peekDir;
                var nextIdx = (currentIdx + dir + total) % total;

                if (animTimer) {
                    clearTimeout(animTimer);
                    animTimer = null;
                }

                cur.classList.remove('v-dragging');
                cur.classList.add('v-animating');
                if (target) {
                    target.classList.remove('v-dragging');
                    target.classList.add('v-animating');
                }

                if (shouldCommit && target && dir !== 0 && nextIdx !== currentIdx) {
                    isScrolling = true;
                    cur.style.transform = 'translate3d(0, ' + (dir > 0 ? '-100%' : '100%') + ', 0)';
                    target.style.transform = 'translate3d(0, 0, 0)';
                    currentIdx = nextIdx;
                    updateCounter();
                    if (navigator.vibrate) {
                        try { navigator.vibrate(20); } catch(e){}
                    }
                    animTimer = setTimeout(function() {
                        cleanupAllExcept(currentIdx);
                        isScrolling = false;
                        animTimer = null;
                    }, 400);
                } else {
                    cur.style.transform = 'translate3d(0, 0, 0)';
                    if (target && dir !== 0) {
                        target.style.transform = 'translate3d(0, ' + (dir > 0 ? '100%' : '-100%') + ', 0)';
                    }
                    animTimer = setTimeout(function() {
                        cleanupAllExcept(currentIdx);
                        animTimer = null;
                    }, 400);
                }

                activeDragSlide = null;
                peekSlide = null;
                peekDir = 0;
            }

            wrapper.addEventListener('touchstart', function(e) {
                if (modal && modal.classList.contains('active')) return;
                if (e.touches.length === 1) {
                    touchStartX = e.touches[0].clientX;
                    touchStartY = e.touches[0].clientY;
                    touchStartTime = Date.now();
                    touchIsDragging = true;
                    dragAxis = null;
                    containerH = wrapper.clientHeight || window.innerHeight;
                }
            }, { passive: true });

            wrapper.addEventListener('touchmove', function(e) {
                if (modal && modal.classList.contains('active')) return;
                if (!touchIsDragging || e.touches.length !== 1) return;

                var curX = e.touches[0].clientX;
                var curY = e.touches[0].clientY;
                var diffX = curX - touchStartX;
                var diffY = curY - touchStartY; // >0 dragging down (prev), <0 dragging up (next)

                if (!dragAxis) {
                    if (Math.abs(diffX) < 8 && Math.abs(diffY) < 8) return;
                    if (Math.abs(diffY) >= Math.abs(diffX) * 0.9) {
                        dragAxis = 'v';
                    } else {
                        dragAxis = 'h';
                    }
                }

                if (dragAxis === 'h') {
                    var pWin = getParentWin();
                    if (typeof pWin.cbUpdateHorizontalPeek === 'function') {
                        pWin.cbUpdateHorizontalPeek(diffX);
                    }
                    return;
                }

                if (dragAxis === 'v' && total > 1) {
                    e.preventDefault();
                    if (arrow) arrow.classList.add('cb-scroll-stretching');

                    if (isScrolling) return;

                    if (animTimer) {
                        clearTimeout(animTimer);
                        animTimer = null;
                    }

                    var desiredDir = diffY < 0 ? 1 : (diffY > 0 ? -1 : 0);
                    if (!activeDragSlide) {
                        activeDragSlide = slides[currentIdx];
                        activeDragSlide.classList.add('v-dragging');
                        activeDragSlide.style.zIndex = '2';
                    }

                    if (desiredDir !== peekDir) {
                        if (peekSlide && peekSlide !== activeDragSlide) {
                            clearSlideState(peekSlide);
                            peekSlide.classList.remove('active');
                        }
                        peekDir = desiredDir;
                        if (peekDir !== 0) {
                            var pIdx = (currentIdx + peekDir + total) % total;
                            peekSlide = slides[pIdx];
                            peekSlide.classList.add('v-dragging');
                            peekSlide.style.zIndex = '3';
                        } else {
                            peekSlide = null;
                        }
                    }

                    activeDragSlide.style.transform = 'translate3d(0, ' + diffY + 'px, 0)';
                    if (peekSlide && peekDir !== 0) {
                        var offset = (peekDir * containerH) + diffY;
                        peekSlide.style.transform = 'translate3d(0, ' + offset + 'px, 0)';
                        var peekTitleEl = peekSlide.querySelector('.title');
                        var peekTitle = peekTitleEl ? peekTitleEl.textContent.trim() : '';
                        try {
                            var pWinV = getParentWin();
                            if (pWinV && typeof pWinV.cbSetScrollNextLabel === 'function') {
                                pWinV.cbSetScrollNextLabel(peekTitle, true);
                            }
                        } catch(e){}
                    }
                }
            }, { passive: false });

            function handleTouchEnd(e, isCancel) {
                if (!touchIsDragging) return;
                touchIsDragging = false;
                if (arrow) arrow.classList.remove('cb-scroll-stretching');

                var touch = (e.changedTouches && e.changedTouches.length === 1) ? e.changedTouches[0] : null;
                var endX = touch ? touch.clientX : touchStartX;
                var endY = touch ? touch.clientY : touchStartY;
                var diffX = endX - touchStartX;
                var diffY = endY - touchStartY;
                var dt = Math.max(16, Date.now() - touchStartTime);
                var pWin = getParentWin();

                if (dragAxis === 'h') {
                    var hThreshold = Math.max(60, (pWin.innerWidth || window.innerWidth) * 0.15);
                    var commitH = !isCancel && Math.abs(diffX) > hThreshold;
                    if (typeof pWin.cbClearHorizontalPeek === 'function') {
                        pWin.cbClearHorizontalPeek(commitH);
                    }
                    if (commitH) {
                        try {
                            if (diffX < 0) {
                                var nextBtn = pWin.document.getElementById('cb-edge-next');
                                if (nextBtn) nextBtn.click();
                            } else {
                                var prevBtn = pWin.document.getElementById('cb-edge-prev');
                                if (prevBtn) prevBtn.click();
                            }
                        } catch(err){}
                    }
                    dragAxis = null;
                    return;
                }

                if (dragAxis === 'v' && activeDragSlide) {
                    var velocityY = diffY / dt;
                    var distThreshold = containerH * 0.16;
                    var shouldCommit = !isCancel && (Math.abs(diffY) > distThreshold || (Math.abs(velocityY) > 0.35 && Math.abs(diffY) > 28));
                    finishVerticalDrag(shouldCommit, diffY);
                    syncNextArrowTitle(false);
                }
                dragAxis = null;
            }

            wrapper.addEventListener('touchend', function(e) { handleTouchEnd(e, false); }, { passive: true });
            wrapper.addEventListener('touchcancel', function(e) { handleTouchEnd(e, true); }, { passive: true });

            // Keyboard Navigation
            document.addEventListener('keydown', function(e) {
                if (modal && modal.classList.contains('active')) return;
                if (e.key === 'ArrowDown' || e.key === 'PageDown') {
                    goToSlide(currentIdx + 1);
                } else if (e.key === 'ArrowUp' || e.key === 'PageUp') {
                    goToSlide(currentIdx - 1);
                }
            });

            // Click Handler for Modal & Slide Background
            wrapper.addEventListener('click', function(e) {
                var btnModal = e.target.closest('.open-v-modal');
                if (btnModal) {
                    var url = btnModal.getAttribute('data-url');
                    if (url && modal) {
                        var body = modal.querySelector('.v-modal-body');
                        if (url.indexOf('youtube.com') !== -1 || url.indexOf('youtu.be') !== -1) {
                            var ytId = url.split('v=')[1] || url.split('/').pop();
                            body.innerHTML = '<iframe src="https://www.youtube.com/embed/' + ytId + '?autoplay=1" style="width:100%; height:100%; border:none;" allow="autoplay; encrypted-media" allowfullscreen></iframe>';
                        } else if (url.indexOf('vimeo.com') !== -1) {
                            var vmId = url.split('/').pop();
                            body.innerHTML = '<iframe src="https://player.vimeo.com/video/' + vmId + '?autoplay=1" style="width:100%; height:100%; border:none;" allow="autoplay; fullscreen" allowfullscreen></iframe>';
                        } else {
                            body.innerHTML = '<video src="' + url + '" style="width:100%; height:100%; object-fit:contain;" controls autoplay></video>';
                        }
                        modal.classList.add('active');
                    }
                    return;
                }
                var btnArrow = e.target.closest('.v-scroll-indicator') || e.target.closest('.next-arrow');
                if (btnArrow) {
                    e.preventDefault();
                    e.stopPropagation();
                    goToSlide(currentIdx + 1);
                    return;
                }

                // Advance to next slide on clicking slide background
                if (!modal || !modal.classList.contains('active')) {
                    goToSlide(currentIdx + 1);
                }
            });

            if (modal) {
                var closeBtn = modal.querySelector('.v-modal-close');
                var closeTimer = null;
                function closeModal() {
                    modal.classList.remove('active');
                    var body = modal.querySelector('.v-modal-body');
                    if (body) {
                        var vids = body.querySelectorAll('video');
                        vids.forEach(function(v) { try { v.pause(); v.src = ''; } catch(e){} });
                        clearTimeout(closeTimer);
                        closeTimer = setTimeout(function() {
                            if (!modal.classList.contains('active')) body.innerHTML = '';
                        }, 240);
                    }
                }
                if (closeBtn) closeBtn.addEventListener('click', closeModal);
                modal.addEventListener('click', function(e) {
                    if (e.target === modal) closeModal();
                });
                document.addEventListener('keydown', function(e) {
                    if (e.key === 'Escape' && modal.classList.contains('active')) closeModal();
                });
            }
            <?php if ($v_behind): ?>
            try {
                var pWin = (window.parent && window.parent !== window) ? window.parent : window;
                var pHdr = pWin.document.getElementById('cb-header') || pWin.document.querySelector('.site-header') || pWin.document.querySelector('header');
                if (pHdr) {
                    pHdr.style.setProperty('position', 'fixed', 'important');
                    pHdr.style.setProperty('top', '0', 'important');
                    pHdr.style.setProperty('left', '0', 'important');
                    pHdr.style.setProperty('right', '0', 'important');
                    pHdr.style.setProperty('width', '100%', 'important');
                    pHdr.style.setProperty('z-index', '999999', 'important');
                }
            } catch(e) {}
            <?php endif; ?>
        })();
        </script>
        <?php
    }

    public static function ajax_import_instance() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Permisos insuficientes']);
        }
        check_ajax_referer('prontera_videacao_import_nonce', 'nonce');

        $raw_json = stripslashes($_POST['json_data'] ?? '');
        if (empty($raw_json)) {
            wp_send_json_error(['message' => 'El código JSON está vacío.']);
        }

        $decoded = json_decode($raw_json, true);
        if (!$decoded || !is_array($decoded)) {
            wp_send_json_error(['message' => 'Formato JSON inválido. Verificá la sintaxis.']);
        }

        $target_instance = sanitize_key($_POST['instance_id'] ?? '');
        $instances = self::get_instances();
        $default_inst = $instances['default'] ?? [];

        if (isset($decoded[0]) && is_array($decoded[0])) {
            // Es un array plano de diapositivas
            $slides = $decoded;
            $title  = !empty($_POST['new_title']) ? sanitize_text_field($_POST['new_title']) : ('Slider ' . ($target_instance ?: 'Nuevo'));
            $cfg    = $default_inst;
            $cfg['slides'] = $slides;
            $cfg['title']  = $title;
        } else {
            // Es un objeto completo de configuración
            $cfg    = $decoded;
            $slides = $decoded['slides'] ?? self::default_slides();
            $title  = $decoded['title'] ?? (!empty($_POST['new_title']) ? sanitize_text_field($_POST['new_title']) : 'Slider Videacao');
            $cfg['slides'] = $slides;
            $cfg['title']  = $title;
            if (empty($target_instance) && !empty($decoded['id'])) {
                $target_instance = sanitize_key($decoded['id']);
            }
        }

        if (empty($target_instance)) {
            $target_instance = !empty($cfg['id']) ? sanitize_key($cfg['id']) : sanitize_title($title);
        }
        if (empty($target_instance)) {
            $target_instance = 'slider_' . time();
        }

        $cfg['id'] = $target_instance;
        $instances[$target_instance] = array_merge($default_inst, $cfg);

        $opts = Prontera_Plugin::get_spa_options();
        $opts['videacao_instances'] = $instances;
        update_option(Prontera_Plugin::SPA_OPT_KEY, $opts);

        wp_send_json_success([
            'instance_id' => $target_instance,
            'title'       => $title,
            'slides_count'=> count($slides),
            'message'     => 'Slider "' . esc_html($title) . '" importado con éxito (' . count($slides) . ' diapositivas).'
        ]);
    }

    public static function render_admin_tab($opts) {
        $instances = self::get_instances();

        // Handle delete instance via GET
        if (!empty($_GET['action']) && $_GET['action'] === 'delete_videacao_instance' && !empty($_GET['instance']) && check_admin_referer('delete_v_inst_' . $_GET['instance'])) {
            $del_id = sanitize_key($_GET['instance']);
            if ($del_id !== 'default' && isset($instances[$del_id])) {
                unset($instances[$del_id]);
                $opts = Prontera_Plugin::get_spa_options();
                $opts['videacao_instances'] = $instances;
                update_option(Prontera_Plugin::SPA_OPT_KEY, $opts);
                echo '<script>window.location.href="admin.php?page=prontera-spa&tab=body&sub=paginas&page_mod=videacao";</script>';
                exit;
            }
        }

        // Handle create instance via GET
        if (!empty($_GET['action']) && $_GET['action'] === 'create_videacao_instance' && !empty($_GET['new_id']) && check_admin_referer('create_v_inst')) {
            $new_id = sanitize_key($_GET['new_id']);
            $new_title = sanitize_text_field($_GET['new_title'] ?? ('Slider ' . $new_id));
            if (!empty($new_id) && !isset($instances[$new_id])) {
                $base_cfg = $instances['default'] ?? reset($instances) ?: [];
                $instances[$new_id] = array_merge($base_cfg, [
                    'id'     => $new_id,
                    'title'  => $new_title,
                    'slides' => self::default_slides(),
                ]);
                $opts = Prontera_Plugin::get_spa_options();
                $opts['videacao_instances'] = $instances;
                update_option(Prontera_Plugin::SPA_OPT_KEY, $opts);
                echo '<script>window.location.href="admin.php?page=prontera-spa&tab=body&sub=paginas&page_mod=videacao&instance=' . esc_js($new_id) . '";</script>';
                exit;
            }
        }

        if (function_exists('wp_enqueue_media')) {
            wp_enqueue_media();
        }

        $active_id = sanitize_key($_GET['instance'] ?? 'default');
        if (empty($active_id) || !isset($instances[$active_id])) {
            $active_id = 'default';
        }

        $active_cfg = self::get_config($active_id);
        $slides     = $active_cfg['slides'];
        $v_title    = $active_cfg['title'];
        $view_url   = site_url('/' . self::QV_SLUG . ($active_id !== 'default' ? '?id=' . $active_id : ''));

        $v_sheight  = $active_cfg['slider_height'] ?? '100vh';
        $v_cwidth   = $active_cfg['container_width'] ?? 'full';
        $v_cpos     = $active_cfg['content_position'] ?? 'centered';
        $v_talign   = $active_cfg['text_align'] ?? 'left';
        $v_hpos     = $active_cfg['content_align_h'] ?? 'left';
        $v_showbtn  = !empty($active_cfg['show_cta_button']);
        $v_btnalign = $active_cfg['cta_align'] ?? 'inherit';
        $v_btnmode  = $active_cfg['cta_open_mode'] ?? 'modal';
        $v_tcolor   = $active_cfg['title_color'] ?? '#ffffff';
        $v_showcnt  = !empty($active_cfg['show_counter']);
        $v_showarr  = !empty($active_cfg['show_next_arrow']);
        $v_overlay  = intval($active_cfg['bg_overlay_opacity'] ?? 35);
        $v_behind   = !empty($active_cfg['behind_header']);

        $v_tfont    = $active_cfg['title_font'] ?? 'Averia Serif Libre, serif';
        $v_tsize    = $active_cfg['title_size'] ?? '48px';
        $v_lfont    = $active_cfg['label_font'] ?? 'Montserrat, sans-serif';
        $v_lsize    = $active_cfg['label_size'] ?? '12px';
        $v_ctabg    = $active_cfg['cta_bg'] ?? '#00d4aa';
        $v_ctacol   = $active_cfg['cta_color'] ?? '#0b0c18';
        $v_ctahbg   = $active_cfg['cta_hover_bg'] ?? '#ffffff';
        $v_ctahcol  = $active_cfg['cta_hover_color'] ?? '#0b0c18';
        $v_ctarad   = $active_cfg['cta_radius'] ?? '30px';
        ?>
        <style>
            .v-admin-container {
                background: #111827;
                border: 1px solid #374151;
                border-radius: 8px;
                padding: 22px;
                color: #f3f4f6;
                width: 100%;
                max-width: 100%;
                box-sizing: border-box;
                font-family: inherit;
            }
            .v-admin-header {
                display: flex;
                justify-content: space-between;
                align-items: center;
                flex-wrap: wrap;
                gap: 12px;
                margin-bottom: 18px;
                border-bottom: 1px solid #374151;
                padding-bottom: 16px;
            }
            .v-nav-bar {
                background: #1f2937;
                padding: 12px 16px;
                border-radius: 8px;
                border: 1px solid #374151;
                margin-bottom: 20px;
                display: flex;
                justify-content: space-between;
                align-items: center;
                flex-wrap: wrap;
                gap: 12px;
            }
            .v-split-layout {
                display: grid;
                grid-template-columns: 1fr 440px;
                gap: 22px;
                align-items: start;
            }
            @media (max-width: 1200px) {
                .v-split-layout { grid-template-columns: 1fr; }
            }
            .v-subtabs-nav {
                display: flex;
                gap: 8px;
                margin-bottom: 16px;
                border-bottom: 1px solid #374151;
                padding-bottom: 10px;
            }
            .v-subtab-btn {
                background: #1f2937;
                color: #9ca3af;
                border: 1px solid #374151;
                border-radius: 6px;
                padding: 7px 16px;
                font-size: 12px;
                font-weight: 600;
                cursor: pointer;
                display: inline-flex;
                align-items: center;
                gap: 6px;
                transition: background-color 0.2s ease, border-color 0.2s ease, color 0.2s ease, opacity 0.2s ease;
            }
            .v-subtab-btn:hover {
                color: #fff;
                border-color: #4b5563;
            }
            .v-subtab-btn.active {
                background: #2563eb;
                color: #ffffff;
                border-color: #2563eb;
                font-weight: 600;
                box-shadow: none;
            }
            .v-subtab-panel {
                display: none;
            }
            .v-subtab-panel.active {
                display: block;
            }
            .v-panel-card {
                background: #1f2937;
                border: 1px solid #374151;
                border-radius: 8px;
                padding: 16px 18px;
                margin-bottom: 16px;
            }
            .v-panel-card-title {
                margin: 0 0 12px 0;
                color: #f3f4f6;
                font-size: 13px;
                text-transform: uppercase;
                letter-spacing: 0.05em;
                font-weight: 700;
                display: flex;
                align-items: center;
                gap: 8px;
            }
            .v-pill-group {
                display: inline-flex;
                background: #111827;
                border: 1px solid #374151;
                border-radius: 6px;
                padding: 3px;
                gap: 3px;
            }
            .v-pill-btn {
                background: transparent;
                color: #94a3b8;
                border: none;
                border-radius: 4px;
                padding: 6px 12px;
                font-size: 12px;
                font-weight: 600;
                cursor: pointer;
                transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease, transform 0.15s ease;
                display: inline-flex;
                align-items: center;
                gap: 5px;
            }
            .v-pill-btn:hover {
                color: #fff;
                background: #374151;
            }
            .v-pill-btn.active {
                background: #2563eb;
                color: #ffffff;
                font-weight: 600;
                box-shadow: none;
            }
            .v-toggle-row {
                display: flex;
                align-items: center;
                justify-content: space-between;
                padding: 8px 12px;
                background: #111827;
                border: 1px solid #374151;
                border-radius: 6px;
                margin-bottom: 8px;
            }
            .v-toggle-row label {
                font-size: 12px;
                font-weight: 600;
                color: #e5e7eb;
                display: flex;
                align-items: center;
                gap: 6px;
            }
            .v-field-label {
                display: block;
                font-size: 11px;
                font-weight: 700;
                color: #94a3b8;
                text-transform: uppercase;
                margin-bottom: 5px;
            }
            .v-input-text {
                width: 100%;
                background: #111827;
                border: 1px solid #374151;
                color: #f3f4f6;
                padding: 8px 12px;
                border-radius: 6px;
                font-size: 13px;
                box-sizing: border-box;
            }
            .v-input-color {
                width: 100%;
                height: 38px;
                background: #111827;
                border: 1px solid #374151;
                border-radius: 6px;
                cursor: pointer;
                box-sizing: border-box;
                padding: 2px;
            }
            #v-live-preview-box {
                position: sticky;
                top: 32px;
                background: #111827;
                border: 1px solid #374151;
                border-radius: 8px;
                padding: 16px;
                box-shadow: 0 4px 6px -1px rgba(0,0,0,0.3);
            }
            .v-slide-card {
                background: #1f2937;
                border: 1px solid #374151;
                border-radius: 8px;
                margin-bottom: 12px;
                overflow: hidden;
                transition: border-color 0.15s ease;
            }
            .v-slide-card:hover {
                border-color: #2563eb;
            }
            .v-slide-card-header {
                display: flex;
                justify-content: space-between;
                align-items: center;
                padding: 10px 14px;
                background: #111827;
                cursor: pointer;
                user-select: none;
            }
            .v-slide-card-body {
                padding: 14px;
                display: block;
                border-top: 1px solid #374151;
            }
            .v-slide-card.collapsed .v-slide-card-body {
                display: none;
            }
        </style>

        <div class="v-admin-container">
            <!-- Header -->
            <div class="v-admin-header">
                <div>
                    <h2 style="margin:0; color:var(--pn-text); font-size:16px; font-weight:500; display:flex; align-items:center; gap:8px;">
                        <?php echo Prontera_Admin_UI::icon('film', 16); ?> Videacao — Sliders de video y teasers
                    </h2>
                    <p style="margin:4px 0 0 0; color:var(--pn-text-2); font-size:12.5px;">
                        Ruta virtual: <span class="pn-code-pill"><?php echo esc_html('/prontera_galeria' . ($active_id !== 'default' ? '?id=' . $active_id : '')); ?></span>
                    </p>
                </div>
                <div style="display:flex; align-items:center; gap:8px;">
                    <a href="admin.php?page=prontera-spa&tab=header&sub=menus" class="pn-btn" title="Activar, ocultar o reordenar en el menú">
                        <?php echo Prontera_Admin_UI::icon('menu', 14); ?> Visibilidad en menú
                    </a>
                    <a href="<?php echo esc_url($view_url); ?>" target="_blank" class="pn-btn">
                        <?php echo Prontera_Admin_UI::icon('external-link', 14); ?> Ver slider en vivo
                    </a>
                </div>
            </div>

            <!-- Instance Selector Bar -->
            <div class="v-nav-bar">
                <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                    <span style="font-size:12px; font-weight:500; color:var(--pn-text-3); margin-right:4px;">Sliders:</span>
                    <?php foreach ($instances as $inst_key => $inst_data): 
                        $is_act = ($active_id === $inst_key);
                        $cnt = count($inst_data['slides'] ?? []);
                    ?>
                        <a href="admin.php?page=prontera-spa&tab=body&sub=paginas&page_mod=videacao&instance=<?php echo esc_attr($inst_key); ?>" class="pn-subtab<?php echo $is_act ? ' is-active' : ''; ?>" style="border:1px solid <?php echo $is_act ? 'var(--pn-border-strong)' : 'var(--pn-border)'; ?>;">
                            <span><?php echo esc_html($inst_data['title'] ?? $inst_key); ?></span>
                            <span class="pn-subtab-meta"><?php echo $cnt; ?></span>
                        </a>
                    <?php endforeach; ?>
                </div>

                <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                    <button type="button" onclick="vCreateNewInstance()" class="pn-btn pn-btn--primary">Nuevo slider</button>
                    <button type="button" onclick="vCopyShortcode('<?php echo esc_js($active_id); ?>')" class="pn-btn">
                        <?php echo Prontera_Admin_UI::icon('copy', 13); ?> Shortcode
                    </button>
                    <?php if ($active_id !== 'default'): ?>
                        <button type="button" onclick="vDeleteCurrentInstance('<?php echo esc_js($active_id); ?>')" class="pn-btn pn-btn--danger">
                            <?php echo Prontera_Admin_UI::icon('trash', 13); ?> Eliminar
                        </button>
                    <?php endif; ?>
                </div>
            </div>

            <script>
            function vCreateNewInstance() {
                var slug = prompt("Ingresá el identificador único (Slug/ID) para el nuevo slider de videos:\n(ej: nuevasformas, videacao2, etc.)");
                if (!slug) return;
                slug = slug.toLowerCase().replace(/[^a-z0-9_-]/g, '');
                if (!slug) { alert('Identificador no válido.'); return; }
                var title = prompt("Ingresá el Título Principal del nuevo slider:", "Galería de Videos " + slug);
                if (title === null) return;
                var nonce = "<?php echo wp_create_nonce('create_v_inst'); ?>";
                window.location.href = 'admin.php?page=prontera-spa&tab=body&sub=paginas&page_mod=videacao&action=create_videacao_instance&new_id=' + encodeURIComponent(slug) + '&new_title=' + encodeURIComponent(title) + '&_wpnonce=' + nonce;
            }

            function vDeleteCurrentInstance(instId) {
                if (confirm('¿Eliminar el slider de videos "' + instId + '"? Esta acción no se puede deshacer.')) {
                    var nonce = "<?php echo wp_create_nonce('delete_v_inst_'); ?>" + instId;
                    window.location.href = 'admin.php?page=prontera-spa&tab=body&sub=paginas&page_mod=videacao&action=delete_videacao_instance&instance=' + encodeURIComponent(instId) + '&_wpnonce=' + nonce;
                }
            }

            function vCopyShortcode(instId) {
                var sc = '[prontera_galeria' + (instId !== 'default' ? ' id="' + instId + '"' : '') + ']';
                if (navigator.clipboard) {
                    navigator.clipboard.writeText(sc).then(function() {
                        if (typeof showPronteraToast === 'function') showPronteraToast('Shortcode copiado: ' + sc, 'success');
                        else alert('Shortcode copiado al portapapeles: ' + sc);
                    });
                } else {
                    prompt('Copiá tu shortcode:', sc);
                }
            }
            </script>

            <form method="post" action="options.php" id="v-admin-form">
                <?php settings_fields(Prontera_Plugin::SPA_OPT_GROUP); ?>
                <input type="hidden" name="prontera_spa_options[tab_context]" value="videacao">
                <input type="hidden" name="prontera_spa_options[active_videacao_instance]" value="<?php echo esc_attr($active_id); ?>">
                <input type="hidden" name="prontera_spa_options[videacao_instances][<?php echo esc_attr($active_id); ?>][id]" value="<?php echo esc_attr($active_id); ?>">

                <!-- SPLIT VIEW: CONTROLS LEFT | STICKY PREVIEW RIGHT -->
                <div class="v-split-layout">
                    <!-- LEFT COLUMN -->
                    <div>
                        <!-- Sub-Tabs Navigation -->
                        <div class="v-subtabs-nav">
                            <button type="button" class="v-subtab-btn active" data-tab="layout">1. Disposición y botones</button>
                            <button type="button" class="v-subtab-btn" data-tab="style">2. Colores y tipografía</button>
                            <button type="button" class="v-subtab-btn" data-tab="slides">3. Diapositivas (<span id="v-slides-count"><?php echo count($slides); ?></span>)</button>
                        </div>

                        <!-- ─── SUB-TAB 1: DISPOSICIÓN & BOTONES ─── -->
                        <div id="v-tab-layout" class="v-subtab-panel active">
                            <!-- Título Global -->
                            <div class="v-panel-card">
                                <div class="v-panel-card-title">🏷Nombre del Slider</div>
                                <input type="text" id="v-title-input-global" name="prontera_spa_options[videacao_instances][<?php echo esc_attr($active_id); ?>][title]" value="<?php echo esc_attr($v_title); ?>" placeholder="ej: Galería de Videos Principal" class="v-input-text" style="font-weight:700;">
                            </div>

                            <!-- Alineación de Títulos y Textos -->
                            <div class="v-panel-card">
                                <div class="v-panel-card-title">🔤 Alineación de Título & Textos</div>
                                <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px;">
                                    <span style="font-size:12px; color:#94a3b8;">Alineación del bloque textual (Marca, Título, Info):</span>
                                    <div class="v-pill-group" data-target="v-text-align-input">
                                        <button type="button" class="v-pill-btn <?php echo $v_talign === 'left' ? 'active' : ''; ?>" data-val="left">⬅Izquierda</button>
                                        <button type="button" class="v-pill-btn <?php echo $v_talign === 'center' ? 'active' : ''; ?>" data-val="center">↔Centro</button>
                                        <button type="button" class="v-pill-btn <?php echo $v_talign === 'right' ? 'active' : ''; ?>" data-val="right">➡Derecha</button>
                                    </div>
                                    <input type="hidden" id="v-text-align-input" name="prontera_spa_options[videacao_instances][<?php echo esc_attr($active_id); ?>][text_align]" value="<?php echo esc_attr($v_talign); ?>">
                                </div>
                            </div>

                            <!-- Botón de Acción CTA -->
                            <div class="v-panel-card">
                                <div class="v-panel-card-title">🔘 Botón de Acción CTA ("Ver Completo")</div>
                                
                                <div class="v-toggle-row" style="margin-bottom:12px;">
                                    <label>
                                        <span>Mostrar Botón CTA en Diapositivas</span>
                                    </label>
                                    <label class="cb-toggle">
                                        <input type="checkbox" id="v-show-cta-check" name="prontera_spa_options[videacao_instances][<?php echo esc_attr($active_id); ?>][show_cta_button]" value="1" <?php checked($v_showbtn); ?> onchange="updateVLivePreview()">
                                        <span class="cb-toggle-slider"></span>
                                    </label>
                                </div>

                                <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap:12px;">
                                    <div>
                                        <label class="v-field-label">Alineación del Botón</label>
                                        <div class="v-pill-group" data-target="v-btn-align-input" style="width:100%; display:flex;">
                                            <button type="button" class="v-pill-btn <?php echo $v_btnalign === 'inherit' ? 'active' : ''; ?>" data-val="inherit" style="flex:1;">🔄 Auto</button>
                                            <button type="button" class="v-pill-btn <?php echo $v_btnalign === 'left' ? 'active' : ''; ?>" data-val="left" style="flex:1;">⬅Izq</button>
                                            <button type="button" class="v-pill-btn <?php echo $v_btnalign === 'center' ? 'active' : ''; ?>" data-val="center" style="flex:1;">↔Cen</button>
                                            <button type="button" class="v-pill-btn <?php echo $v_btnalign === 'right' ? 'active' : ''; ?>" data-val="right" style="flex:1;">➡Der</button>
                                        </div>
                                        <input type="hidden" id="v-btn-align-input" name="prontera_spa_options[videacao_instances][<?php echo esc_attr($active_id); ?>][cta_align]" value="<?php echo esc_attr($v_btnalign); ?>">
                                    </div>
                                    <div>
                                        <label class="v-field-label">Modo de Apertura</label>
                                        <div class="v-pill-group" data-target="v-cta-open-mode-input" style="width:100%; display:flex;">
                                            <button type="button" class="v-pill-btn <?php echo $v_btnmode === 'modal' ? 'active' : ''; ?>" data-val="modal" style="flex:1;">🎬 Modal Popup</button>
                                            <button type="button" class="v-pill-btn <?php echo $v_btnmode === 'direct_link' ? 'active' : ''; ?>" data-val="direct_link" style="flex:1;">🔗 Link Nueva Pestaña</button>
                                        </div>
                                        <input type="hidden" id="v-cta-open-mode-input" name="prontera_spa_options[videacao_instances][<?php echo esc_attr($active_id); ?>][cta_open_mode]" value="<?php echo esc_attr($v_btnmode); ?>">
                                    </div>
                                </div>
                            </div>

                            <!-- Posición & Dimensiones -->
                            <div class="v-panel-card">
                                <div class="v-panel-card-title">Dimensiones y posición en pantalla</div>
                                <div style="display:flex; flex-direction:column; gap:14px; margin-bottom:14px;">
                                    <?php
                                    echo Prontera_Admin_UI::render_visual_select([
                                        'name'     => 'prontera_spa_options[videacao_instances][' . esc_attr($active_id) . '][slider_height]',
                                        'id'       => 'v-sheight-select',
                                        'value'    => $v_sheight,
                                        'cols'     => 4,
                                        'label'    => 'Alto del slider',
                                        'onchange' => 'updateVLivePreview()',
                                        'options'  => [
                                            '100vh' => ['title' => '100vh Fullscreen', 'preview' => '<div class="pn-wf-ratio" style="width:52px;height:36px;">100vh</div>'],
                                            '700px' => ['title' => '700px Alto', 'preview' => '<div class="pn-wf-ratio" style="width:52px;height:30px;">700px</div>'],
                                            '600px' => ['title' => '600px Estándar', 'preview' => '<div class="pn-wf-ratio" style="width:52px;height:25px;">600px</div>'],
                                            '16-9'  => ['title' => '16:9 Cinema', 'preview' => '<div class="pn-wf-ratio" style="width:56px;height:31px;">16:9</div>'],
                                        ],
                                    ]);
                                    echo Prontera_Admin_UI::render_visual_select([
                                        'name'     => 'prontera_spa_options[videacao_instances][' . esc_attr($active_id) . '][container_width]',
                                        'id'       => 'v-cwidth-select',
                                        'value'    => $v_cwidth,
                                        'cols'     => 3,
                                        'label'    => 'Ancho del contenedor',
                                        'onchange' => 'updateVLivePreview()',
                                        'options'  => [
                                            'full'        => ['title' => '100% Ancho completo', 'preview' => '<div style="width:72px;height:28px;border:1px solid rgba(237,237,237,0.14);border-radius:4px;padding:2px;"><div class="pn-wf-cell" style="width:100%;height:100%;"></div></div>'],
                                            'boxed_large' => ['title' => 'Boxed 1400px', 'preview' => '<div style="width:72px;height:28px;border:1px solid rgba(237,237,237,0.14);border-radius:4px;padding:2px 8px;"><div class="pn-wf-cell" style="width:100%;height:100%;"></div></div>'],
                                            'boxed'       => ['title' => 'Boxed 1200px', 'preview' => '<div style="width:72px;height:28px;border:1px solid rgba(237,237,237,0.14);border-radius:4px;padding:2px 14px;"><div class="pn-wf-cell" style="width:100%;height:100%;"></div></div>'],
                                        ],
                                    ]);
                                    echo Prontera_Admin_UI::render_visual_select([
                                        'name'     => 'prontera_spa_options[videacao_instances][' . esc_attr($active_id) . '][content_position]',
                                        'id'       => 'v-cpos-select',
                                        'value'    => $v_cpos,
                                        'cols'     => 4,
                                        'label'    => 'Posición vertical del contenido',
                                        'onchange' => 'updateVLivePreview()',
                                        'options'  => [
                                            'centered'      => ['title' => 'Centro vertical', 'preview' => '<div style="width:52px;height:36px;border:1px solid rgba(237,237,237,0.16);border-radius:4px;display:flex;align-items:center;justify-content:center;"><span style="width:28px;height:6px;background:var(--pn-accent);border-radius:2px;"></span></div>'],
                                            'behind_header' => ['title' => 'Detrás del header', 'preview' => '<div style="width:52px;height:36px;border:1px solid rgba(237,237,237,0.16);border-radius:4px;position:relative;background:rgba(212,175,90,0.12);"><div style="height:8px;border-bottom:1px dashed rgba(237,237,237,0.28);"></div></div>'],
                                            'below_header'  => ['title' => 'Debajo del header', 'preview' => '<div style="width:52px;height:36px;border:1px solid rgba(237,237,237,0.16);border-radius:4px;display:flex;flex-direction:column;"><div style="height:9px;background:#232325;border-bottom:1px solid rgba(237,237,237,0.14);"></div><div style="flex:1;padding:4px;"><span style="display:block;width:26px;height:5px;background:var(--pn-accent);border-radius:2px;"></span></div></div>'],
                                            'bottom'        => ['title' => 'Parte inferior', 'preview' => '<div style="width:52px;height:36px;border:1px solid rgba(237,237,237,0.16);border-radius:4px;display:flex;align-items:flex-end;justify-content:center;padding-bottom:5px;"><span style="width:28px;height:6px;background:var(--pn-accent);border-radius:2px;"></span></div>'],
                                        ],
                                    ]);
                                    ?>
                                </div>

                                <!-- Oscurecimiento de Fondo -->
                                <div style="margin-top:10px;">
                                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:4px;">
                                        <label class="v-field-label" style="margin:0;">🌑 Oscurecimiento de Fondo (Overlay Opacity)</label>
                                        <span id="v-overlay-badge" style="font-size:11px; font-weight: 600; color:#00d4aa; background:#14162a; padding:2px 8px; border-radius:10px;"><?php echo $v_overlay; ?>%</span>
                                    </div>
                                    <input type="range" id="v-overlay-slider" name="prontera_spa_options[videacao_instances][<?php echo esc_attr($active_id); ?>][bg_overlay_opacity]" min="0" max="90" step="5" value="<?php echo esc_attr($v_overlay); ?>" style="width:100%; accent-color:#00d4aa; cursor:pointer;" oninput="document.getElementById('v-overlay-badge').textContent=this.value+'%'; updateVLivePreview();">
                                </div>
                            </div>

                            <!-- Controles de Interfaz & Header -->
                            <div class="v-panel-card">
                                <div class="v-panel-card-title">🕹Controles de Interfaz & Superposición</div>
                                <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap:10px;">
                                    <div class="v-toggle-row">
                                        <label><span>Detrás del Header (Full Bleed)</span></label>
                                        <label class="cb-toggle">
                                            <input type="checkbox" id="v-behind-header-check" name="prontera_spa_options[videacao_instances][<?php echo esc_attr($active_id); ?>][behind_header]" value="1" <?php checked($v_behind || $v_cpos === 'behind_header'); ?> onchange="updateVLivePreview()">
                                            <span class="cb-toggle-slider"></span>
                                        </label>
                                    </div>
                                    <div class="v-toggle-row">
                                        <label><span>🔢 Contador (01 / 03)</span></label>
                                        <label class="cb-toggle">
                                            <input type="checkbox" id="v-show-counter-check" name="prontera_spa_options[videacao_instances][<?php echo esc_attr($active_id); ?>][show_counter]" value="1" <?php checked($v_showcnt); ?> onchange="updateVLivePreview()">
                                            <span class="cb-toggle-slider"></span>
                                        </label>
                                    </div>
                                    <div class="v-toggle-row">
                                        <label><span>⬇Flecha Siguiente Slide</span></label>
                                        <label class="cb-toggle">
                                            <input type="checkbox" id="v-show-arrow-check" name="prontera_spa_options[videacao_instances][<?php echo esc_attr($active_id); ?>][show_next_arrow]" value="1" <?php checked($v_showarr); ?> onchange="updateVLivePreview()">
                                            <span class="cb-toggle-slider"></span>
                                        </label>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- ─── SUB-TAB 2: ESTILOS DE BOTÓN, COLORES & TIPOGRAFÍAS ─── -->
                        <div id="v-tab-style" class="v-subtab-panel">
                            
                            <!-- 🔘 1. ESTILOS DE BOTÓN CTA (EN HORIZONTAL CON PREVIEW DEBAJO) -->
                            <div class="v-panel-card">
                                <div class="v-panel-card-title">🔘 Estilos Visuales del Botón CTA ("Ver Completo")</div>
                                <p style="font-size:12px; color:#94a3b8; margin-top:-6px; margin-bottom:14px;">Elegí el acabado y personalidad gráfica del botón de acción.</p>
                                
                                <div class="cb-vgrid cb-vgrid--4col">
                                    <?php
                                    $cta_styles = [
                                        'solid_pill' => [
                                            'name' => 'Píldora Sólida',
                                            'sub' => 'Clásico moderno relleno',
                                            'demo' => '<div style="background:#111827; padding:8px; border-radius:6px; display:flex; justify-content:center; align-items:center; height:46px;"><div style="background:#2563eb; color:#fff; font-size:10px; font-weight:700; padding:6px 14px; border-radius:6px;">VER COMPLETO</div></div>'
                                        ],
                                        'glassmorphism' => [
                                            'name' => 'Glassmorphism [Efecto Cristal]',
                                            'sub' => 'Cristal translúcido y limpio',
                                            'demo' => '<div style="background:#111827; padding:8px; border-radius:6px; display:flex; justify-content:center; align-items:center; height:46px;"><div style="background:#1f2937; color:#fff; font-size:10px; font-weight:700; padding:6px 14px; border-radius:6px; border:1px solid #374151;">VER COMPLETO</div></div>'
                                        ],
                                        'neon_glow' => [
                                            'name' => 'Borde Acento [Resaltado]',
                                            'sub' => 'Contorno nítido y moderno',
                                            'demo' => '<div style="background:#111827; padding:8px; border-radius:6px; display:flex; justify-content:center; align-items:center; height:46px;"><div style="background:#1f2937; color:#93c5fd; font-size:10px; font-weight:700; padding:6px 14px; border-radius:6px; border:1px solid #2563eb;">VER COMPLETO</div></div>'
                                        ],
                                        'brutalist_tech' => [
                                            'name' => 'Brutalist Tech',
                                            'sub' => 'Bordes rectos y contraste sólido',
                                            'demo' => '<div style="background:#000; padding:8px; border-radius:6px; display:flex; justify-content:center; align-items:center; height:46px;"><div style="background:#fff; color:#000; font-size:10px; font-weight: 600; font-family:monospace; padding:5px 12px; border-radius:0px; box-shadow:3px 3px 0px #2563eb;">VER COMPLETO</div></div>'
                                        ],
                                        'minimal_outline' => [
                                            'name' => 'Minimal Ghost (Recomendado Minimal)',
                                            'sub' => 'Contorno ultra sobrio y elegante sin brillos',
                                            'demo' => '<div style="background:#111827; padding:8px; border-radius:6px; display:flex; justify-content:center; align-items:center; height:46px;"><div style="background:transparent; color:#fff; font-size:10px; font-weight:700; padding:5px 14px; border-radius:6px; border:1px solid #4b5563;">VER COMPLETO</div></div>'
                                        ],
                                        'gold_luxury' => [
                                            'name' => 'Gold Luxury',
                                            'sub' => 'Acento satinado dorado de cine',
                                            'demo' => '<div style="background:#0c0a06; padding:8px; border-radius:6px; display:flex; justify-content:center; align-items:center; height:46px;"><div style="background:linear-gradient(135deg,#2a2010,#151006); color:#fef08a; font-size:10px; font-weight:700; font-family:serif; font-style:italic; padding:6px 14px; border-radius:4px; border:1px solid #c9a84c; box-shadow:0 4px 12px rgba(201,168,76,0.3);">VER COMPLETO</div></div>'
                                        ],
                                        'magnetic_gradient' => [
                                            'name' => 'Magnetic Sunset',
                                            'sub' => 'Gradiente dinámico en 45 grados',
                                            'demo' => '<div style="background:#090a14; padding:8px; border-radius:6px; display:flex; justify-content:center; align-items:center; height:46px;"><div style="background:linear-gradient(135deg,#00d4aa,#3b82f6); color:#fff; font-size:10px; font-weight: 600; padding:6px 14px; border-radius:20px; box-shadow:0 4px 14px rgba(59,130,246,0.4);">VER COMPLETO</div></div>'
                                        ],
                                        'terminal_tag' => [
                                            'name' => 'Terminal Hacker',
                                            'sub' => 'Estilo prompt [ > VER COMPLETO ]',
                                            'demo' => '<div style="background:#000; padding:8px; border-radius:6px; display:flex; justify-content:center; align-items:center; height:46px;"><div style="background:#090a14; color:#00d4aa; font-size:10px; font-weight:700; font-family:monospace; padding:5px 10px; border-radius:3px; border:1px solid #00d4aa;">[ > VER COMPLETO ]</div></div>'
                                        ]
                                    ];
                                    $curr_btn_style = $active_cfg['cta_style'] ?? 'solid_pill';
                                    foreach ($cta_styles as $bk => $bv):
                                        $is_sel = ($curr_btn_style === $bk);
                                    ?>
                                    <label class="cb-vcard <?php echo $is_sel ? 'active' : ''; ?>" onclick="selectVCard(this)">
                                        <input type="radio" name="prontera_spa_options[videacao_instances][<?php echo esc_attr($active_id); ?>][cta_style]" value="<?php echo esc_attr($bk); ?>" <?php checked($curr_btn_style, $bk); ?> onchange="updateVLivePreview()">
                                        <div class="cb-vcard-title" style="font-size:12px; margin-bottom:2px;"><?php echo esc_html($bv['name']); ?></div>
                                        <div style="font-size:10px; color:#888; margin-bottom:8px; line-height:1.2;"><?php echo esc_html($bv['sub']); ?></div>
                                        <?php echo $bv['demo']; ?>
                                    </label>
                                    <?php endforeach; ?>
                                </div>
                            </div>

                            <!-- 🔤 2. TIPOGRAFÍA DEL TÍTULO PRINCIPAL (EN HORIZONTAL CON DEMO TIPOGRÁFICA DEBAJO) -->
                            <div class="v-panel-card">
                                <div class="v-panel-card-title">🔤 Tipografía del Título Principal (Display & Headline)</div>
                                <p style="font-size:12px; color:#94a3b8; margin-top:-6px; margin-bottom:14px;">Seleccioná la fuente protagonista para el título del slider.</p>
                                
                                <div class="cb-vgrid cb-vgrid--4col">
                                    <?php
                                    $title_fonts = [
                                        "'Averia Serif Libre', serif" => [
                                            'name' => 'Averia Serif Libre',
                                            'sub' => 'Display cine & editorial cálido',
                                            'sample' => 'LA NOCHE DE 12 AÑOS',
                                            'font_style' => "font-family:'Averia Serif Libre', serif; font-weight:700;"
                                        ],
                                        "'Syne', sans-serif" => [
                                            'name' => 'Syne Bold',
                                            'sub' => 'Vanguardista hiper-geométrico',
                                            'sample' => 'CINEMA PARADISO',
                                            'font_style' => "font-family:'Syne', sans-serif; font-weight: 600; letter-spacing:-1px;"
                                        ],
                                        "'Cinzel', serif" => [
                                            'name' => 'Cinzel Monumental',
                                            'sub' => 'Inscripción romana de lujo',
                                            'sample' => 'LEICA 100 YEARS',
                                            'font_style' => "font-family:'Cinzel', serif; font-weight:700; letter-spacing:1px;"
                                        ],
                                        "'Playfair Display', serif" => [
                                            'name' => 'Playfair Display',
                                            'sub' => 'Alta gama editorial & moda',
                                            'sample' => 'THE MASTERPIECE',
                                            'font_style' => "font-family:'Playfair Display', serif; font-weight:700;"
                                        ],
                                        "'Bebas Neue', sans-serif" => [
                                            'name' => 'Bebas Neue',
                                            'sub' => 'Display condensado gigante',
                                            'sample' => 'BLOCKBUSTER FILM',
                                            'font_style' => "font-family:'Bebas Neue', sans-serif; font-size:18px; letter-spacing:1px;"
                                        ],
                                        "'Space Grotesk', sans-serif" => [
                                            'name' => 'Space Grotesk',
                                            'sub' => 'Neo-grotesca tech contemporánea',
                                            'sample' => 'CYBER MOTION 2026',
                                            'font_style' => "font-family:'Space Grotesk', sans-serif; font-weight:700;"
                                        ],
                                        "'Montserrat', sans-serif" => [
                                            'name' => 'Montserrat Bold',
                                            'sub' => 'Sans moderna y nítida',
                                            'sample' => 'DOCUMENTARY REEL',
                                            'font_style' => "font-family:'Montserrat', sans-serif; font-weight: 600;"
                                        ],
                                        "'JetBrains Mono', monospace" => [
                                            'name' => 'JetBrains Mono',
                                            'sub' => 'Monospace técnica de autor',
                                            'sample' => 'DIRECTOR_CUT.RAW',
                                            'font_style' => "font-family:'JetBrains Mono', monospace; font-weight:700; font-size:11px;"
                                        ]
                                    ];
                                    $curr_tfont = $active_cfg['title_font'] ?? "'Averia Serif Libre', serif";
                                    foreach ($title_fonts as $fk => $fv):
                                        $is_sel = ($curr_tfont === $fk || stripslashes($curr_tfont) === stripslashes($fk));
                                    ?>
                                    <label class="cb-vcard <?php echo $is_sel ? 'active' : ''; ?>" onclick="selectVCard(this)">
                                        <input type="radio" name="prontera_spa_options[videacao_instances][<?php echo esc_attr($active_id); ?>][title_font]" value="<?php echo esc_attr($fk); ?>" <?php checked($is_sel); ?> onchange="document.getElementById('v-tfont-input').value=this.value; updateVLivePreview();">
                                        <div class="cb-vcard-title" style="font-size:12px; margin-bottom:2px;"><?php echo esc_html($fv['name']); ?></div>
                                        <div style="font-size:10px; color:#888; margin-bottom:8px; line-height:1.2;"><?php echo esc_html($fv['sub']); ?></div>
                                        <div style="background:#090a14; border:1px solid rgba(255,255,255,0.1); border-radius:6px; padding:10px 8px; height:46px; display:flex; align-items:center; justify-content:center; text-align:center; box-sizing:border-box;">
                                            <span style="<?php echo esc_attr($fv['font_style']); ?> color:#fff; font-size:13px; line-height:1.1; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;"><?php echo esc_html($fv['sample']); ?></span>
                                        </div>
                                    </label>
                                    <?php endforeach; ?>
                                </div>
                                <input type="hidden" id="v-tfont-input" name="prontera_spa_options[videacao_instances][<?php echo esc_attr($active_id); ?>][title_font]" value="<?php echo esc_attr($curr_tfont); ?>">
                            </div>

                            <!-- 🏷3. TIPOGRAFÍAS DE ETIQUETA / MARCA & INFORMACIÓN -->
                            <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap:14px; margin-bottom:14px;">
                                
                                <!-- Fuente de Etiqueta / Marca -->
                                <div class="v-panel-card">
                                    <div class="v-panel-card-title">🏷Tipografía de Etiqueta / Marca</div>
                                    <div class="cb-vgrid cb-vgrid--2col">
                                        <?php
                                        $label_fonts = [
                                            "'Montserrat', sans-serif" => [
                                                'name' => 'Montserrat Tracking',
                                                'sub' => 'Clásica de marca universal',
                                                'sample' => 'SALADO CINE',
                                                'style' => "font-family:'Montserrat', sans-serif; font-weight: 600; letter-spacing:2px; color:#00d4aa;"
                                            ],
                                            "'Space Mono', monospace" => [
                                                'name' => 'Space Mono',
                                                'sub' => 'Ficha técnica contemporánea',
                                                'sample' => 'PRODUCCIÓN_01',
                                                'style' => "font-family:'Space Mono', monospace; font-weight:700; letter-spacing:1px; color:#00d4aa;"
                                            ],
                                            "'Cinzel', serif" => [
                                                'name' => 'Cinzel Mayúsculas',
                                                'sub' => 'Elegancia y prestigio',
                                                'sample' => 'PREMIERE 2026',
                                                'style' => "font-family:'Cinzel', serif; font-weight:700; letter-spacing:2px; color:#00d4aa;"
                                            ],
                                            "'Plus Jakarta Sans', sans-serif" => [
                                                'name' => 'Plus Jakarta Sans',
                                                'sub' => 'Moderna ultra nítida',
                                                'sample' => 'STUDIO REEL',
                                                'style' => "font-family:'Plus Jakarta Sans', sans-serif; font-weight: 600; letter-spacing:1.5px; color:#00d4aa;"
                                            ]
                                        ];
                                        $curr_lfont = $active_cfg['label_font'] ?? "'Montserrat', sans-serif";
                                        foreach ($label_fonts as $lk => $lv):
                                            $is_sel = ($curr_lfont === $lk || stripslashes($curr_lfont) === stripslashes($lk));
                                        ?>
                                        <label class="cb-vcard <?php echo $is_sel ? 'active' : ''; ?>" onclick="selectVCard(this)">
                                            <input type="radio" name="prontera_spa_options[videacao_instances][<?php echo esc_attr($active_id); ?>][label_font]" value="<?php echo esc_attr($lk); ?>" <?php checked($is_sel); ?> onchange="document.getElementById('v-lfont-input').value=this.value; updateVLivePreview();">
                                            <div class="cb-vcard-title" style="font-size:11px;"><?php echo esc_html($lv['name']); ?></div>
                                            <div style="font-size:9px; color:#888; margin-bottom:6px;"><?php echo esc_html($lv['sub']); ?></div>
                                            <div style="background:#090a14; border:1px solid rgba(255,255,255,0.1); border-radius:4px; padding:6px; display:flex; align-items:center; justify-content:center;">
                                                <span style="<?php echo esc_attr($lv['style']); ?> font-size:10px;"><?php echo esc_html($lv['sample']); ?></span>
                                            </div>
                                        </label>
                                        <?php endforeach; ?>
                                    </div>
                                    <input type="hidden" id="v-lfont-input" name="prontera_spa_options[videacao_instances][<?php echo esc_attr($active_id); ?>][label_font]" value="<?php echo esc_attr($curr_lfont); ?>">
                                </div>

                                <!-- Fuente de Info / Año / Director -->
                                <div class="v-panel-card">
                                    <div class="v-panel-card-title">ℹTipografía de Info / Director / Año</div>
                                    <div class="cb-vgrid cb-vgrid--2col">
                                        <?php
                                        $info_fonts = [
                                            "'Montserrat', sans-serif" => [
                                                'name' => 'Montserrat Regular',
                                                'sub' => 'Lectura clara y limpia',
                                                'sample' => '2018 — ÁLVARO BRECHNER',
                                                'style' => "font-family:'Montserrat', sans-serif; font-weight:400; color:#e2e8f0;"
                                            ],
                                            "'Playfair Display', serif" => [
                                                'name' => 'Playfair Italic',
                                                'sub' => 'Cursiva de autor y cine',
                                                'sample' => '2018 — Dir. Álvaro Brechner',
                                                'style' => "font-family:'Playfair Display', serif; font-style:italic; color:#e2e8f0;"
                                            ],
                                            "'JetBrains Mono', monospace" => [
                                                'name' => 'JetBrains Mono',
                                                'sub' => 'Ficha técnica / Raw info',
                                                'sample' => 'YEAR: 2018 // DIR: BRECHNER',
                                                'style' => "font-family:'JetBrains Mono', monospace; font-size:9px; color:#cbd5e1;"
                                            ],
                                            "'Plus Jakarta Sans', sans-serif" => [
                                                'name' => 'Plus Jakarta Sans',
                                                'sub' => 'UI refinada contemporánea',
                                                'sample' => '2018 • Álvaro Brechner',
                                                'style' => "font-family:'Plus Jakarta Sans', sans-serif; font-weight:500; color:#e2e8f0;"
                                            ]
                                        ];
                                        $curr_ifont = $active_cfg['info_font'] ?? "'Montserrat', sans-serif";
                                        foreach ($info_fonts as $ik => $iv):
                                            $is_sel = ($curr_ifont === $ik || stripslashes($curr_ifont) === stripslashes($ik));
                                        ?>
                                        <label class="cb-vcard <?php echo $is_sel ? 'active' : ''; ?>" onclick="selectVCard(this)">
                                            <input type="radio" name="prontera_spa_options[videacao_instances][<?php echo esc_attr($active_id); ?>][info_font]" value="<?php echo esc_attr($ik); ?>" <?php checked($is_sel); ?> onchange="document.getElementById('v-ifont-input').value=this.value; updateVLivePreview();">
                                            <div class="cb-vcard-title" style="font-size:11px;"><?php echo esc_html($iv['name']); ?></div>
                                            <div style="font-size:9px; color:#888; margin-bottom:6px;"><?php echo esc_html($iv['sub']); ?></div>
                                            <div style="background:#090a14; border:1px solid rgba(255,255,255,0.1); border-radius:4px; padding:6px; display:flex; align-items:center; justify-content:center;">
                                                <span style="<?php echo esc_attr($iv['style']); ?> font-size:10px;"><?php echo esc_html($iv['sample']); ?></span>
                                            </div>
                                        </label>
                                        <?php endforeach; ?>
                                    </div>
                                    <input type="hidden" id="v-ifont-input" name="prontera_spa_options[videacao_instances][<?php echo esc_attr($active_id); ?>][info_font]" value="<?php echo esc_attr($curr_ifont); ?>">
                                </div>
                            </div>

                            <!-- 4. COLORES & TAMAÑOS AVANZADOS -->
                            <div class="v-panel-card">
                                <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:12px;">
                                    <div class="v-panel-card-title" style="margin-bottom:0;">Ajustes Detallados de Color & Tamaño</div>
                                    <button type="button" id="v-reset-colors-btn" onclick="vResetColorsToDefault()" style="background:#1e293b; color:#00d4aa; border:1px solid #00d4aa; border-radius:6px; padding:5px 12px; font-size:11px; font-weight:700; cursor:pointer; display:inline-flex; align-items:center; gap:5px; transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease, opacity 0.15s ease;" title="Restaurar todos los colores y tamaños a los valores predeterminados">
                                        <span>🔄</span> Volver a Predeterminado
                                    </button>
                                </div>
                                <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(140px, 1fr)); gap:12px; margin-bottom:12px;">
                                    <div>
                                        <label class="v-field-label">Color Título</label>
                                        <input type="color" id="v-tcolor-input" name="prontera_spa_options[videacao_instances][<?php echo esc_attr($active_id); ?>][title_color]" value="<?php echo esc_attr($v_tcolor); ?>" class="v-input-color">
                                    </div>
                                    <div>
                                        <label class="v-field-label">Fondo Botón</label>
                                        <input type="color" id="v-ctabg-input" name="prontera_spa_options[videacao_instances][<?php echo esc_attr($active_id); ?>][cta_bg]" value="<?php echo esc_attr($v_ctabg); ?>" class="v-input-color">
                                    </div>
                                    <div>
                                        <label class="v-field-label">Texto Botón</label>
                                        <input type="color" id="v-ctacol-input" name="prontera_spa_options[videacao_instances][<?php echo esc_attr($active_id); ?>][cta_color]" value="<?php echo esc_attr($v_ctacol); ?>" class="v-input-color">
                                    </div>
                                    <div>
                                        <label class="v-field-label">Fondo Hover</label>
                                        <input type="color" id="v-ctahbg-input" name="prontera_spa_options[videacao_instances][<?php echo esc_attr($active_id); ?>][cta_hover_bg]" value="<?php echo esc_attr($v_ctahbg); ?>" class="v-input-color">
                                    </div>
                                    <div>
                                        <label class="v-field-label">Texto Hover</label>
                                        <input type="color" id="v-ctahcol-input" name="prontera_spa_options[videacao_instances][<?php echo esc_attr($active_id); ?>][cta_hover_color]" value="<?php echo esc_attr($v_ctahcol); ?>" class="v-input-color">
                                    </div>
                                </div>
                                <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap:12px;">
                                    <div>
                                        <label class="v-field-label">Tamaño Título Principal</label>
                                        <input type="text" id="v-tsize-input" name="prontera_spa_options[videacao_instances][<?php echo esc_attr($active_id); ?>][title_size]" value="<?php echo esc_attr($v_tsize); ?>" placeholder="48px" class="v-input-text">
                                    </div>
                                    <div>
                                        <label class="v-field-label">Tamaño Etiqueta / Marca</label>
                                        <input type="text" id="v-lsize-input" name="prontera_spa_options[videacao_instances][<?php echo esc_attr($active_id); ?>][label_size]" value="<?php echo esc_attr($v_lsize); ?>" placeholder="12px" class="v-input-text">
                                    </div>
                                    <div>
                                        <label class="v-field-label">Radio Redondez Botón</label>
                                        <input type="text" id="v-ctarad-input" name="prontera_spa_options[videacao_instances][<?php echo esc_attr($active_id); ?>][cta_radius]" value="<?php echo esc_attr($v_ctarad); ?>" placeholder="30px" class="v-input-text">
                                    </div>
                                </div>
                            </div>

                        </div>

                        <!-- ─── SUB-TAB 3: DIAPOSITIVAS ─── -->
                        <div id="v-tab-slides" class="v-subtab-panel">
                            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:14px; flex-wrap:wrap; gap:10px;">
                                <span style="font-size:13px; font-weight:700; color:#94a3b8;">Lista de Diapositivas (Arrastrá para ordenar)</span>
                                <div style="display:flex; gap:8px;">
                                    <button type="button" class="v-quick-add-btn" style="background:#1e293b; color:#00d4aa; border:1px solid #00d4aa; border-radius:8px; padding:6px 14px; font-weight:700; font-size:12px; cursor:pointer;">➕ Agregar</button>
                                    <button type="button" class="v-quick-batch-btn" style="background:#059669; color:#fff; border:none; border-radius:8px; padding:6px 14px; font-weight:700; font-size:12px; cursor:pointer;">📸 Medios WP</button>
                                </div>
                            </div>

                            <div id="v-slides-list">
                                <?php foreach ($slides as $idx => $slide): ?>
                                <div class="v-slide-card" draggable="true">
                                    <div class="v-slide-card-header">
                                        <div style="display:flex; align-items:center; gap:10px;">
                                            <span class="drag-handle" style="cursor:grab; font-size:16px; color:#00d4aa; user-select:none;">⣿</span>
                                            <div class="v-thumb-box" style="width:36px; height:36px; border-radius:6px; background:#090a14; border:1px solid rgba(255,255,255,0.15); overflow:hidden; display:flex; align-items:center; justify-content:center; flex-shrink:0;">
                                                <?php if (!empty($slide['bgVideo'])): ?>
                                                    <img src="<?php echo esc_url($slide['bgVideo']); ?>" class="v-thumb-img" style="width:100%; height:100%; object-fit:cover;" onerror="this.style.display='none'">
                                                <?php else: ?>
                                                    <span class="v-thumb-ph" style="font-size:16px;">🎬</span>
                                                <?php endif; ?>
                                            </div>
                                            <strong style="color:#fff; font-size:13px;">#<span class="v-slide-index"><?php echo $idx + 1; ?></span> <span class="v-card-title-preview" style="color:#00d4aa; margin-left:4px;"><?php echo esc_html($slide['title'] ?: 'Sin Título'); ?></span></strong>
                                        </div>
                                        <div style="display:flex; align-items:center; gap:6px;">
                                            <div style="display:flex; background:#090a14; border:1px solid rgba(255,255,255,0.12); border-radius:6px; overflow:hidden;">
                                                <button type="button" class="v-move-up" title="Subir" style="background:transparent; color:#00d4aa; border:none; border-right:1px solid rgba(255,255,255,0.1); padding:4px 8px; cursor:pointer; font-size:12px;">⬆</button>
                                                <button type="button" class="v-move-down" title="Bajar" style="background:transparent; color:#00d4aa; border:none; padding:4px 8px; cursor:pointer; font-size:12px;">⬇</button>
                                            </div>
                                            <label style="display:flex; align-items:center; gap:4px; font-size:11px; color:#a0a0c0; cursor:pointer; background:#090a14; border:1px solid rgba(255,255,255,0.12); border-radius:6px; padding:4px 8px;">
                                                <input type="checkbox" class="v-active-check" name="prontera_spa_options[videacao_instances][<?php echo esc_attr($active_id); ?>][slides][<?php echo $idx; ?>][active]" value="1" <?php checked(!isset($slide['active']) || !empty($slide['active'])); ?>> Activa
                                            </label>
                                            <button type="button" class="v-toggle-collapse" title="Expandir/Colapsar detalles" style="background:#090a14; color:#94a3b8; border:1px solid rgba(255,255,255,0.12); border-radius:6px; padding:4px 8px; font-size:11px; cursor:pointer;">▼</button>
                                            <button type="button" class="v-delete-slide" title="Eliminar" style="background:#ef4444; color:#fff; border:none; border-radius:6px; padding:4px 8px; font-size:11px; cursor:pointer;">🗑</button>
                                        </div>
                                    </div>

                                    <div class="v-slide-card-body">
                                        <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap:10px; margin-bottom:10px;">
                                            <div>
                                                <label class="v-field-label">Etiqueta / Marca</label>
                                                <input type="text" class="v-label-input v-input-text" name="prontera_spa_options[videacao_instances][<?php echo esc_attr($active_id); ?>][slides][<?php echo $idx; ?>][label]" value="<?php echo esc_attr($slide['label'] ?? ''); ?>" placeholder="ej: Salado Cine">
                                            </div>
                                            <div>
                                                <label class="v-field-label">Título del Proyecto</label>
                                                <input type="text" class="v-title-input v-input-text" name="prontera_spa_options[videacao_instances][<?php echo esc_attr($active_id); ?>][slides][<?php echo $idx; ?>][title]" value="<?php echo esc_attr($slide['title'] ?? ''); ?>" placeholder="ej: La noche de 12 años">
                                            </div>
                                            <div>
                                                <label class="v-field-label">Año / Info / Director</label>
                                                <input type="text" class="v-info-input v-input-text" name="prontera_spa_options[videacao_instances][<?php echo esc_attr($active_id); ?>][slides][<?php echo $idx; ?>][info]" value="<?php echo esc_attr($slide['info'] ?? ''); ?>" placeholder="ej: 2018 - ALVARO BRECHNER">
                                            </div>
                                            <div>
                                                <label class="v-field-label">Texto del Botón CTA</label>
                                                <input type="text" class="v-btntext-input v-input-text" name="prontera_spa_options[videacao_instances][<?php echo esc_attr($active_id); ?>][slides][<?php echo $idx; ?>][button_text]" value="<?php echo esc_attr($slide['button_text'] ?? 'Ver Completo'); ?>" placeholder="ej: Ver Completo">
                                            </div>
                                        </div>

                                        <div style="display:grid; grid-template-columns: 1fr; gap:10px;">
                                            <div>
                                                <label class="v-field-label">Video / Imagen de Fondo (Loop .webm / .mp4)</label>
                                                <div style="display:flex; gap:6px;">
                                                    <input type="text" class="v-bgvideo-input v-input-text" name="prontera_spa_options[videacao_instances][<?php echo esc_attr($active_id); ?>][slides][<?php echo $idx; ?>][bgVideo]" value="<?php echo esc_attr($slide['bgVideo'] ?? ''); ?>" placeholder="https://.../video.webm" style="flex:1;">
                                                    <button type="button" class="v-pick-media-bg" style="background:#1e293b; color:#00d4aa; border:1px solid #00d4aa; border-radius:6px; padding:6px 12px; font-size:12px; font-weight:700; cursor:pointer; flex-shrink:0;">Medios</button>
                                                </div>
                                            </div>
                                            <div>
                                                <label class="v-field-label v-fullvideo-label"><?php echo ($v_btnmode === 'direct_link') ? '🔗 Enlace de Destino (Nueva Pestaña / URL / Link)' : '🎬 Video Completo Popup (.mp4 / Vimeo / YouTube)'; ?></label>
                                                <div style="display:flex; gap:6px;">
                                                    <input type="text" class="v-fullvideo-input v-input-text" name="prontera_spa_options[videacao_instances][<?php echo esc_attr($active_id); ?>][slides][<?php echo $idx; ?>][fullVideo]" value="<?php echo esc_attr($slide['fullVideo'] ?? ''); ?>" placeholder="<?php echo ($v_btnmode === 'direct_link') ? 'https://ejemplo.com o /mi-pagina' : 'https://.../full.mp4'; ?>" style="flex:1;">
                                                    <button type="button" class="v-btn-prompt-url" style="background:#1e293b; color:#38bdf8; border:1px solid #38bdf8; border-radius:6px; padding:6px 10px; font-size:12px; font-weight:700; cursor:pointer; flex-shrink:0;" title="Ingresar enlace URL directamente">🔗 URL</button>
                                                    <button type="button" class="v-pick-media-full" style="background:#1e293b; color:#00d4aa; border:1px solid #00d4aa; border-radius:6px; padding:6px 10px; font-size:12px; font-weight:700; cursor:pointer; flex-shrink:0;" title="Elegir archivo de la biblioteca de medios">🎬 Medios</button>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <?php endforeach; ?>
                            </div>

                            <div style="margin-top:14px; display:flex; gap:10px;">
                                <button type="button" id="v-add-slide" style="background:#1e293b; color:#00d4aa; border:1px dashed #00d4aa; border-radius:8px; padding:8px 16px; font-weight:700; font-size:12px; cursor:pointer;">
                                    ➕ Agregar Diapositiva Vacía
                                </button>
                                <button type="button" id="v-batch-media" style="background:#059669; color:#fff; border:none; border-radius:8px; padding:8px 16px; font-weight:700; font-size:12px; cursor:pointer; display:inline-flex; align-items:center; gap:6px;">
                                    📸 Cargar Múltiples de Medios
                                </button>
                            </div>
                        </div>
                    </div>

                    <!-- RIGHT COLUMN: STICKY INTERACTIVE PREVIEW -->
                    <div>
                        <div id="v-live-preview-box">
                            <!-- Rendered by JS updateVLivePreview() -->
                        </div>
                    </div>
                </div>

                <!-- ─── SECCIÓN INFERIOR: IMPORTAR / EXPORTAR JSON ─── -->
                <div class="v-json-tools-card" style="margin-top: 24px; background: #0c0d18; border: 1px solid rgba(255,255,255,0.08); border-radius: 12px; padding: 20px;">
                    <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; margin-bottom: 16px; border-bottom: 1px solid rgba(255,255,255,0.06); padding-bottom: 12px;">
                        <div style="display: flex; align-items: center; gap: 8px;">
                            <span style="font-size: 18px;">📦</span>
                            <div>
                                <strong style="color: #fff; font-size: 14px;">Importar / Exportar Slider Videacao (JSON)</strong>
                                <div style="font-size: 11px; color: #94a3b8;">Exportá la configuración y diapositivas de este slider para respaldo, o pegá un JSON para importar diapositivas en bloque.</div>
                            </div>
                        </div>
                        <span style="font-size: 11px; background: rgba(0, 212, 170, 0.15); color: #00d4aa; border: 1px solid rgba(0, 212, 170, 0.3); padding: 3px 10px; border-radius: 12px; font-weight: 700;">
                            Slider Activo: <?php echo esc_html($active_id); ?>
                        </span>
                    </div>

                    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(360px, 1fr)); gap: 20px;">
                        
                        <!-- EXPORTAR -->
                        <div style="background: #14162a; border: 1px solid rgba(255,255,255,0.06); border-radius: 10px; padding: 16px;">
                            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px;">
                                <span style="font-weight: 700; color: #00d4aa; font-size: 13px; display: flex; align-items: center; gap: 6px;">
                                    <span>📤</span> Exportar Slider Actual
                                </span>
                                <span style="font-size: 11px; color: #888;">(JSON completo)</span>
                            </div>
                            <textarea id="v-export-json-text" readonly style="width: 100%; height: 180px; font-family: monospace; font-size: 11px; background: #090a14; color: #a0a0c0; border: 1px solid rgba(255,255,255,0.1); border-radius: 8px; padding: 10px; resize: vertical; box-sizing: border-box; margin-bottom: 12px;"><?php echo esc_textarea(json_encode($active_cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)); ?></textarea>
                            
                            <div style="display: flex; gap: 8px; flex-wrap: wrap;">
                                <button type="button" id="v-copy-export-json-btn" style="background: #00d4aa; color: #0b0c18; border: none; border-radius: 6px; padding: 8px 14px; font-weight: 700; font-size: 12px; cursor: pointer; display: inline-flex; align-items: center; gap: 6px;">
                                    <span>📋</span> Copiar JSON al Portapapeles
                                </button>
                                <button type="button" id="v-download-export-json-btn" style="background: #1e293b; color: #fff; border: 1px solid rgba(255,255,255,0.15); border-radius: 6px; padding: 8px 14px; font-weight: 600; font-size: 12px; cursor: pointer; display: inline-flex; align-items: center; gap: 6px;">
                                    <span></span> Descargar .json
                                </button>
                                <button type="button" id="v-refresh-export-json-btn" title="Actualizar JSON con los cambios actuales del formulario" style="background: #1e293b; color: #94a3b8; border: 1px solid rgba(255,255,255,0.1); border-radius: 6px; padding: 8px 10px; font-size: 12px; cursor: pointer;">
                                    🔄
                                </button>
                            </div>
                        </div>

                        <!-- IMPORTAR -->
                        <div style="background: #14162a; border: 1px solid rgba(255,255,255,0.06); border-radius: 10px; padding: 16px;">
                            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px;">
                                <span style="font-weight: 700; color: #38bdf8; font-size: 13px; display: flex; align-items: center; gap: 6px;">
                                    <span>📥</span> Importar JSON
                                </span>
                                <label style="font-size: 11px; color: #38bdf8; cursor: pointer; display: inline-flex; align-items: center; gap: 4px; background: rgba(56, 189, 248, 0.1); border: 1px solid rgba(56, 189, 248, 0.3); padding: 2px 8px; border-radius: 4px;">
                                    📂 Cargar Archivo .json
                                    <input type="file" id="v-import-file-input" accept=".json" style="display: none;">
                                </label>
                            </div>
                            <textarea id="v-import-json-text" placeholder="Pegá aquí el JSON del slider (formato objeto completo { id, title, slides: [...] } o array plano de diapositivas [ ... ] )..." style="width: 100%; height: 180px; font-family: monospace; font-size: 11px; background: #090a14; color: #38bdf8; border: 1px solid rgba(56,189,248,0.3); border-radius: 8px; padding: 10px; resize: vertical; box-sizing: border-box; margin-bottom: 12px;"></textarea>
                            
                            <div style="display: flex; gap: 8px; flex-wrap: wrap;">
                                <button type="button" id="v-apply-import-json-btn" style="background: linear-gradient(135deg, #38bdf8 0%, #0284c7 100%); color: #fff; border: none; border-radius: 6px; padding: 8px 14px; font-weight: 700; font-size: 12px; cursor: pointer; display: inline-flex; align-items: center; gap: 6px;">
                                    <span></span> Aplicar al Slider Actual ("<?php echo esc_html($active_id); ?>")
                                </button>
                                <button type="button" id="v-create-import-json-btn" style="background: #1e293b; color: #38bdf8; border: 1px solid rgba(56,189,248,0.4); border-radius: 6px; padding: 8px 14px; font-weight: 600; font-size: 12px; cursor: pointer; display: inline-flex; align-items: center; gap: 6px;">
                                    <span>➕</span> Importar como Nuevo Slider
                                </button>
                            </div>
                        </div>

                    </div>
                </div>

            </form>
        </div>

        <script>
        (function() {
            var container = document.getElementById('v-slides-list');
            var previewBox = document.getElementById('v-live-preview-box');
            var form = document.getElementById('v-admin-form');
            var activeInstId = "<?php echo esc_js($active_id); ?>";
            var activeSlideIdx = 0;
            if (!container) return;

            // Sub-Tab Switching
            document.querySelectorAll('.v-subtab-btn').forEach(function(btn) {
                btn.addEventListener('click', function() {
                    var tabKey = this.getAttribute('data-tab');
                    document.querySelectorAll('.v-subtab-btn').forEach(function(b){ b.classList.remove('active'); });
                    document.querySelectorAll('.v-subtab-panel').forEach(function(p){ p.classList.remove('active'); });
                    this.classList.add('active');
                    var panel = document.getElementById('v-tab-' + tabKey);
                    if (panel) panel.classList.add('active');
                });
            });

            // Segmented Pill Buttons
            document.querySelectorAll('.v-pill-group').forEach(function(grp) {
                var targetId = grp.getAttribute('data-target');
                var hiddenInput = document.getElementById(targetId);
                grp.querySelectorAll('.v-pill-btn').forEach(function(pBtn) {
                    pBtn.addEventListener('click', function(e) {
                        e.preventDefault();
                        grp.querySelectorAll('.v-pill-btn').forEach(function(b){ b.classList.remove('active'); });
                        this.classList.add('active');
                        var val = this.getAttribute('data-val');
                        if (hiddenInput) {
                            hiddenInput.value = val;
                            if (targetId === 'v-cta-open-mode-input') {
                                var isDirect = (val === 'direct_link');
                                document.querySelectorAll('.v-fullvideo-label').forEach(function(lbl) {
                                    lbl.textContent = isDirect ? '🔗 Enlace de Destino (Nueva Pestaña / URL / Link)' : '🎬 Video Completo Popup (.mp4 / Vimeo / YouTube)';
                                });
                                document.querySelectorAll('.v-fullvideo-input').forEach(function(inp) {
                                    inp.placeholder = isDirect ? 'https://ejemplo.com o /mi-pagina' : 'https://.../full.mp4';
                                });
                            }
                            updateVLivePreview();
                        }
                    });
                });
            });

            function updateCardThumb(card) {
                var bgInp = card.querySelector('.v-bgvideo-input');
                var thumbBox = card.querySelector('.v-thumb-box');
                var titleInp = card.querySelector('.v-title-input');
                var titlePrev = card.querySelector('.v-card-title-preview');
                if (titleInp && titlePrev) {
                    titlePrev.textContent = titleInp.value || 'Sin Título';
                }
                if (!bgInp || !thumbBox) return;
                var url = bgInp.value.trim();
                thumbBox.innerHTML = url ? '<img src="' + url + '" class="v-thumb-img" style="width:100%; height:100%; object-fit:cover;" onerror="this.style.display=\'none\'">' : '<span class="v-thumb-ph" style="font-size:16px;">🎬</span>';
            }

            function reindex() {
                var cards = container.querySelectorAll('.v-slide-card');
                var countBadge = document.getElementById('v-slides-count');
                if (countBadge) countBadge.textContent = cards.length;

                cards.forEach(function(card, idx) {
                    var num = card.querySelector('.v-slide-index');
                    if (num) num.textContent = idx + 1;
                    card.querySelectorAll('input, select').forEach(function(inp) {
                        var name = inp.getAttribute('name');
                        if (name) inp.setAttribute('name', name.replace(/\[slides\]\[\d+\]/, '[slides][' + idx + ']'));
                    });
                });
                updateVLivePreview();
            }

            function getVFormValues() {
                var title = (document.getElementById('v-title-input-global') || {}).value || 'Galería de Videos';
                var height = (document.getElementById('v-sheight-select') || {}).value || '100vh';
                var width = (document.getElementById('v-cwidth-select') || {}).value || 'full';
                var pos = (document.getElementById('v-cpos-select') || {}).value || 'centered';
                var tfont = (document.getElementById('v-tfont-input') || {}).value || "'Averia Serif Libre', serif";
                var lfont = (document.getElementById('v-lfont-input') || {}).value || "'Montserrat', sans-serif";
                var ifont = (document.getElementById('v-ifont-input') || {}).value || "'Montserrat', sans-serif";
                var ctaStyleRadio = document.querySelector('input[name="prontera_spa_options[videacao_instances][' + activeInstId + '][cta_style]"]:checked');
                var ctaStyle = ctaStyleRadio ? ctaStyleRadio.value : 'solid_pill';
                var animRadio = document.querySelector('input[name="prontera_spa_options[videacao_instances][' + activeInstId + '][text_animation]"]:checked');
                var textAnim = animRadio ? animRadio.value : 'typewriter';
                var tsize = (document.getElementById('v-tsize-input') || {}).value || '48px';
                var lsize = (document.getElementById('v-lsize-input') || {}).value || '12px';
                var tcolor = (document.getElementById('v-tcolor-input') || {}).value || '#ffffff';
                var ctabg = (document.getElementById('v-ctabg-input') || {}).value || '#00d4aa';
                var ctacol = (document.getElementById('v-ctacol-input') || {}).value || '#0b0c18';
                var ctahbg = (document.getElementById('v-ctahbg-input') || {}).value || '#ffffff';
                var ctahcol = (document.getElementById('v-ctahcol-input') || {}).value || '#0b0c18';
                var ctarad = (document.getElementById('v-ctarad-input') || {}).value || '30px';

                var talign = (document.getElementById('v-text-align-input') || {}).value || 'left';
                var btnalign = (document.getElementById('v-btn-align-input') || {}).value || 'inherit';
                var showBtn = (document.getElementById('v-show-cta-check') || {}).checked !== false;
                var showCounter = (document.getElementById('v-show-counter-check') || {}).checked !== false;
                var showArrow = (document.getElementById('v-show-arrow-check') || {}).checked !== false;
                var overlay = parseInt((document.getElementById('v-overlay-slider') || {}).value || 35, 10);

                var cards = container.querySelectorAll('.v-slide-card');
                var slides = [];
                cards.forEach(function(card, rawIdx) {
                    var actCheck = card.querySelector('.v-active-check');
                    var lblInp = card.querySelector('.v-label-input');
                    var titleInp = card.querySelector('.v-title-input');
                    var infoInp = card.querySelector('.v-info-input');
                    var btnInp = card.querySelector('.v-btntext-input');
                    var bgInp = card.querySelector('.v-bgvideo-input');
                    var fullInp = card.querySelector('.v-fullvideo-input');

                    slides.push({
                        rawIndex: rawIdx,
                        active: actCheck ? actCheck.checked : true,
                        label: lblInp ? lblInp.value : '',
                        title: titleInp ? titleInp.value : '',
                        info: infoInp ? infoInp.value : '',
                        button_text: btnInp ? btnInp.value : 'Ver Completo',
                        bgVideo: bgInp ? bgInp.value : '',
                        fullVideo: fullInp ? fullInp.value : ''
                    });
                });

                return {
                    title: title, slider_height: height, container_width: width, content_position: pos,
                    title_font: tfont, title_size: tsize, title_color: tcolor, label_font: lfont, label_size: lsize, info_font: ifont,
                    cta_style: ctaStyle, text_animation: textAnim, cta_bg: ctabg, cta_color: ctacol, cta_hover_bg: ctahbg, cta_hover_color: ctahcol, cta_radius: ctarad,
                    text_align: talign, cta_align: btnalign, show_cta_button: showBtn, show_counter: showCounter,
                    show_next_arrow: showArrow, bg_overlay_opacity: overlay,
                    slides: slides
                };
            }

            function hexToRgb(hex) {
                if (!hex) return '0, 212, 170';
                hex = hex.replace('#', '');
                if (hex.length === 3) hex = hex[0]+hex[0] + hex[1]+hex[1] + hex[2]+hex[2];
                if (hex.length !== 6) return '0, 212, 170';
                var r = parseInt(hex.substring(0, 2), 16) || 0;
                var g = parseInt(hex.substring(2, 4), 16) || 0;
                var b = parseInt(hex.substring(4, 6), 16) || 0;
                return r + ', ' + g + ', ' + b;
            }

            window.vResetColorsToDefault = function() {
                var tcolor = document.getElementById('v-tcolor-input');
                var ctabg = document.getElementById('v-ctabg-input');
                var ctacol = document.getElementById('v-ctacol-input');
                var ctahbg = document.getElementById('v-ctahbg-input');
                var ctahcol = document.getElementById('v-ctahcol-input');
                var tsize = document.getElementById('v-tsize-input');
                var lsize = document.getElementById('v-lsize-input');
                var ctarad = document.getElementById('v-ctarad-input');

                if (tcolor) tcolor.value = '#ffffff';
                if (ctabg) ctabg.value = '#00d4aa';
                if (ctacol) ctacol.value = '#0b0c18';
                if (ctahbg) ctahbg.value = '#ffffff';
                if (ctahcol) ctahcol.value = '#0b0c18';
                if (tsize) tsize.value = '48px';
                if (lsize) lsize.value = '12px';
                if (ctarad) ctarad.value = '30px';

                updateVLivePreview();
                if (typeof showPronteraToast === 'function') {
                    showPronteraToast('Colores y tamaños restaurados a predeterminado', 'success');
                }
            };

            function updateVLivePreview() {
                if (!previewBox) return;
                var activeEl = document.activeElement;
                if (activeEl && (activeEl.isContentEditable || activeEl.closest('[contenteditable="true"]'))) {
                    return; // Preserve user focus while typing in canvas
                }

                var data = getVFormValues();
                var activeSlides = data.slides.filter(function(s) { return s.active; });

                if (activeSlideIdx >= activeSlides.length) {
                    activeSlideIdx = Math.max(0, activeSlides.length - 1);
                }

                var currentSlide = activeSlides[activeSlideIdx] || activeSlides[0] || null;

                var alignCss = 'align-items: center;';
                if (data.content_position === 'below_header') {
                    alignCss = 'align-items: flex-start; padding-top: 45px;';
                } else if (data.content_position === 'bottom') {
                    alignCss = 'align-items: flex-end; padding-bottom: 35px;';
                }

                var tAlign = data.text_align || 'left';
                var hJustify = 'flex-start';
                var contentMargin = 'margin-right: auto; margin-left: 0;';
                if (tAlign === 'center') {
                    hJustify = 'center';
                    contentMargin = 'margin: 0 auto;';
                } else if (tAlign === 'right') {
                    hJustify = 'flex-end';
                    contentMargin = 'margin-left: auto; margin-right: 0;';
                }

                var btnAlign = data.cta_align || 'inherit';
                var btnJustify = 'flex-start';
                if (btnAlign === 'center' || (btnAlign === 'inherit' && tAlign === 'center')) {
                    btnJustify = 'center';
                } else if (btnAlign === 'right' || (btnAlign === 'inherit' && tAlign === 'right')) {
                    btnJustify = 'flex-end';
                } else if (btnAlign === 'left') {
                    btnJustify = 'flex-start';
                }

                var navTabsHTML = '';
                activeSlides.forEach(function(s, idx) {
                    var isCurrent = (idx === activeSlideIdx);
                    navTabsHTML += `
                        <div class="v-pv-tab ${isCurrent ? 'active' : ''}" draggable="true" data-slide-index="${idx}" data-raw-index="${s.rawIndex}" title="Hacé clic para previsualizar">
                            ⣿ ${escapeHTML(s.title || 'Diapositiva ' + (idx + 1))}
                        </div>
                    `;
                });

                var mediaHTML = '';
                var bgUrl = currentSlide ? currentSlide.bgVideo : '';
                if (bgUrl) {
                    if (bgUrl.indexOf('.mp4') !== -1 || bgUrl.indexOf('.webm') !== -1) {
                        mediaHTML = `<video class="v-pv-bg-media" src="${bgUrl}" autoplay loop muted playsinline></video>`;
                    } else {
                        mediaHTML = `<img class="v-pv-bg-media" src="${bgUrl}" onerror="this.style.display='none'" />`;
                    }
                } else {
                    mediaHTML = `<div style="display:flex; align-items:center; justify-content:center; height:100%; color:#475569; font-size:13px; font-weight:700;">🎬 Sin Video de Fondo</div>`;
                }

                var btnHTML = '';
                if (data.show_cta_button && currentSlide) {
                    btnHTML = `
                        <div class="v-pv-btn-wrap" style="display:flex; justify-content:${btnJustify}; margin-top:14px;">
                            <span class="v-pv-btn v-pv-btn-${data.cta_style} v-pv-editable" contenteditable="true" data-v-edit="button_text" data-card-index="${currentSlide.rawIndex}" title="✏Hacé clic para editar el texto del botón">${escapeHTML(currentSlide.button_text || 'Ver Completo')}</span>
                        </div>
                    `;
                }

                var slideContentHTML = '';
                if (currentSlide) {
                    slideContentHTML = `
                        <div class="v-pv-slide-content" style="text-align:${tAlign};">
                            <div class="v-pv-label v-pv-editable" contenteditable="true" data-v-edit="label" data-card-index="${currentSlide.rawIndex}" title="✏Hacé clic para editar la etiqueta in situ">${escapeHTML(currentSlide.label || 'Marca / Label...')}</div>
                            <h2 class="v-pv-title v-pv-editable" contenteditable="true" data-v-edit="title" data-card-index="${currentSlide.rawIndex}" style="color:${data.title_color};" title="✏Hacé clic para editar el título in situ">${escapeHTML(currentSlide.title || 'Título Película...')}</h2>
                            <div class="v-pv-info v-pv-editable" contenteditable="true" data-v-edit="info" data-card-index="${currentSlide.rawIndex}" title="✏Hacé clic para editar la información in situ">${escapeHTML(currentSlide.info || 'Año - Director...')}</div>
                            ${btnHTML}
                        </div>
                    `;
                }

                var isDirectLink = (data.cta_open_mode === 'direct_link');
                var fullDisplay = currentSlide ? (currentSlide.fullVideo ? (isDirectLink ? currentSlide.fullVideo : currentSlide.fullVideo.split('/').pop()) : (isDirectLink ? 'Ingresar URL...' : 'Elegir Video...')) : '';
                var mediaPickersHTML = currentSlide ? `
                    <div class="v-pv-media-bar">
                        <button type="button" class="v-pv-media-btn" data-v-pick="bgVideo" data-card-index="${currentSlide.rawIndex}">🎥 Fondo: <strong>${escapeHTML(currentSlide.bgVideo.split('/').pop() || 'Elegir...')}</strong></button>
                        <button type="button" class="v-pv-media-btn" data-v-pick="fullVideo" data-card-index="${currentSlide.rawIndex}">${isDirectLink ? '🔗 Enlace URL' : '🎬 Video Popup'}: <strong>${escapeHTML(fullDisplay)}</strong></button>
                    </div>
                ` : '';

                var arrowHTML = data.show_next_arrow ? `
                    <div class="v-pv-next-arrow" title="Siguiente Diapositiva">
                        <span>Deslizá</span>
                        <svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M12 5v14M19 12l-7 7-7-7"/></svg>
                    </div>
                ` : '';

                var counterHTML = data.show_counter ? `
                    <div class="v-pv-counter">
                        ${String(activeSlideIdx + 1).padStart(2, '0')} / ${String(activeSlides.length).padStart(2, '0')}
                    </div>
                ` : '';

                var overlayAlpha = (data.bg_overlay_opacity / 100).toFixed(2);

                var html = `
                    <style>
                        .v-pv-wrapper {
                            --cta-bg: ${data.cta_bg};
                            --cta-col: ${data.cta_color};
                            --cta-hover-bg: ${data.cta_hover_bg};
                            --cta-hover-col: ${data.cta_hover_color};
                            --cta-rad: ${data.cta_radius};
                            --title-font: ${data.title_font};
                            --title-color: ${data.title_color};
                            --title-size: ${data.title_size};
                            --label-size: ${data.label_size};
                            --cta-bg-rgb: ${hexToRgb(data.cta_bg)};
                            --cta-hover-bg-rgb: ${hexToRgb(data.cta_hover_bg)};
                            background: #000000;
                            color: #ffffff;
                            border-radius: 12px;
                            overflow: hidden;
                            position: relative;
                            padding: 12px;
                        }
                        .v-pv-badge-bar {
                            background: #14162a; border: 1px solid rgba(0,212,170,0.3); border-radius: 8px;
                            padding: 6px 12px; margin-bottom: 10px; font-size: 11px; font-weight: 700; color: #00d4aa;
                            display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 6px;
                        }
                        .v-pv-tabs-bar {
                            display: flex; gap: 6px; overflow-x: auto; padding-bottom: 6px; margin-bottom: 10px;
                        }
                        .v-pv-tab {
                            background: #14162a; color: #94a3b8; border: 1px solid rgba(255,255,255,0.15);
                            border-radius: 14px; padding: 3px 10px; font-size: 11px; font-weight: 700; cursor: pointer;
                            white-space: nowrap; transition: background-color 0.2s ease, border-color 0.2s ease, color 0.2s ease, opacity 0.2s ease;
                        }
                        .v-pv-tab.active { background: #00d4aa; color: #0b0c18; border-color: #00d4aa; font-weight: 600; }
                        .v-pv-stage {
                            position: relative; width: 100%; height: 260px; border-radius: 10px; overflow: hidden;
                            background: #050505; display: flex; ${alignCss} justify-content: ${hJustify}; padding: 18px; box-sizing: border-box;
                        }
                        .v-pv-stage::after {
                            content: ''; position: absolute; inset: 0; background: rgba(0,0,0,${overlayAlpha}); z-index: 2;
                        }
                        .v-pv-bg-media {
                            position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; z-index: 1;
                        }
                        .v-pv-slide-content {
                            position: relative; z-index: 5; width: 100%; max-width: 600px; text-align: ${tAlign}; ${contentMargin}
                        }
                        .v-pv-label {
                            font-family: ${data.label_font}; color: var(--cta-bg); font-size: 10px; font-weight: 600; text-transform: uppercase;
                            letter-spacing: 2px; margin-bottom: 4px; display: table;
                            ${tAlign === 'center' ? 'margin-left:auto; margin-right:auto;' : (tAlign === 'right' ? 'margin-left:auto; margin-right:0;' : 'margin-right:auto; margin-left:0;')}
                        }
                        .v-pv-title {
                            font-family: ${data.title_font}; font-size: 22px; font-weight: 700;
                            line-height: 1.2; margin-bottom: 6px; display: block; text-align: ${tAlign};
                        }
                        .v-pv-info {
                            font-family: ${data.info_font}; font-size: 11px; color: rgba(255,255,255,0.8); display: block; text-align: ${tAlign};
                        }
                        .v-pv-btn {
                            display: inline-block; font-size: 11px; font-weight: 600; text-transform: uppercase; padding: 7px 18px;
                            cursor: pointer; transition: background-color 0.2s ease, border-color 0.2s ease, color 0.2s ease, opacity 0.2s ease;
                        }
                        /* Live preview button style variations (High contrast & distinct styles) */
                        .v-pv-btn {
                            display: inline-flex; align-items: center; justify-content: center;
                            font-size: 11px; font-weight: 600; text-transform: uppercase; padding: 8px 20px;
                            cursor: pointer; transition: background-color 0.2s ease, border-color 0.2s ease, color 0.2s ease, opacity 0.2s ease; user-select: none;
                        }
                        .v-pv-btn-solid_pill {
                            background: var(--cta-bg, #00d4aa) !important;
                            color: var(--cta-col, #0b0c18) !important;
                            border-radius: var(--cta-rad, 24px) !important;
                            border: 1px solid var(--cta-bg, #00d4aa) !important;
                            box-shadow: 0 4px 14px rgba(0,0,0,0.4) !important;
                        }
                        .v-pv-btn-glassmorphism {
                            background: rgba(var(--cta-bg-rgb, 255, 255, 255), 0.18) !important;
                            color: var(--cta-col, #ffffff) !important;
                            border-radius: var(--cta-rad, 6px) !important;
                            border: 1.5px solid var(--cta-bg, #374151) !important;
                            box-shadow: 0 2px 4px rgba(0,0,0,0.3) !important;
                        }
                        .v-pv-btn-neon_glow {
                            background: #1f2937 !important;
                            color: var(--cta-col, #93c5fd) !important;
                            border-radius: var(--cta-rad, 6px) !important;
                            border: 1.5px solid var(--cta-bg, #2563eb) !important;
                            box-shadow: none !important;
                            text-shadow: none !important;
                        }
                        .v-pv-btn-brutalist_tech {
                            background: var(--cta-bg, #ffffff) !important;
                            color: var(--cta-col, #000000) !important;
                            border-radius: 0px !important;
                            border: 2px solid var(--cta-col, #000000) !important;
                            box-shadow: 3px 3px 0px var(--cta-hover-bg, #2563eb) !important;
                            font-family: monospace, sans-serif !important;
                            font-weight: 600 !important;
                            letter-spacing: 1px !important;
                        }
                        .v-pv-btn-minimal_outline {
                            background: transparent !important;
                            color: var(--cta-col, #ffffff) !important;
                            border-radius: var(--cta-rad, 6px) !important;
                            border: 1.5px solid var(--cta-bg, #4b5563) !important;
                            box-shadow: none !important;
                        }
                        .v-pv-btn-gold_luxury {
                            background: #1f2937 !important;
                            color: var(--cta-col, #fef08a) !important;
                            border-radius: var(--cta-rad, 6px) !important;
                            border: 1.5px solid var(--cta-bg, #c9a84c) !important;
                            box-shadow: 0 2px 4px rgba(0,0,0,0.3) !important;
                            font-family: 'Playfair Display', serif !important;
                            font-style: italic !important;
                            letter-spacing: 1px !important;
                        }
                        .v-pv-btn-magnetic_gradient {
                            background: #2563eb !important;
                            color: var(--cta-col, #ffffff) !important;
                            border-radius: var(--cta-rad, 6px) !important;
                            border: 1px solid #1d4ed8 !important;
                            box-shadow: 0 2px 4px rgba(0,0,0,0.3) !important;
                        }
                        .v-pv-btn-terminal_tag {
                            background: #111827 !important;
                            color: var(--cta-col, #93c5fd) !important;
                            border-radius: 4px !important;
                            border: 1px solid var(--cta-bg, #374151) !important;
                            font-family: monospace !important;
                            letter-spacing: 1.5px !important;
                            box-shadow: none !important;
                        }</style>
                    <div class="v-pv-wrapper">
                        <div class="v-pv-badge-bar">
                            <span>🎬 <strong>${escapeHTML(data.title)}</strong></span>
                            <span>Alineación: <strong>${tAlign.toUpperCase()}</strong></span>
                        </div>
                        <div class="v-pv-tabs-bar">
                            ${navTabsHTML}
                        </div>
                        <div class="v-pv-stage">
                            ${mediaHTML}
                            ${slideContentHTML}
                            ${arrowHTML}
                            ${counterHTML}
                        </div>
                        ${mediaPickersHTML}
                    </div>
                `;

                previewBox.innerHTML = html;
            }

            // Direct Tab Drag & Drop in Preview
            var vTabDragSrcIdx = null;

            previewBox.addEventListener('dragstart', function(e) {
                var tab = e.target.closest('.v-pv-tab');
                if (!tab) return;
                vTabDragSrcIdx = parseInt(tab.getAttribute('data-raw-index'), 10);
                tab.classList.add('pv-dragging');
                e.dataTransfer.effectAllowed = 'move';
                e.dataTransfer.setData('text/plain', '');
            });

            previewBox.addEventListener('dragover', function(e) {
                if (e.preventDefault) e.preventDefault();
                e.dataTransfer.dropEffect = 'move';
                var targetTab = e.target.closest('.v-pv-tab');
                if (targetTab && vTabDragSrcIdx !== null) {
                    previewBox.querySelectorAll('.v-pv-tab').forEach(function(el){ el.classList.remove('pv-drag-over'); });
                    targetTab.classList.add('pv-drag-over');
                }
                return false;
            });

            previewBox.addEventListener('drop', function(e) {
                if (e.stopPropagation) e.stopPropagation();
                var targetTab = e.target.closest('.v-pv-tab');
                if (vTabDragSrcIdx !== null && targetTab) {
                    var targetRawIdx = parseInt(targetTab.getAttribute('data-raw-index'), 10);
                    if (!isNaN(vTabDragSrcIdx) && !isNaN(targetRawIdx) && vTabDragSrcIdx !== targetRawIdx) {
                        var cards = Array.from(container.querySelectorAll('.v-slide-card'));
                        var srcCard = cards[vTabDragSrcIdx];
                        var targetCard = cards[targetRawIdx];
                        if (srcCard && targetCard) {
                            if (vTabDragSrcIdx < targetRawIdx) {
                                container.insertBefore(srcCard, targetCard.nextSibling);
                            } else {
                                container.insertBefore(srcCard, targetCard);
                            }
                            reindex();
                        }
                    }
                }
                vTabDragSrcIdx = null;
                return false;
            });

            previewBox.addEventListener('dragend', function() {
                previewBox.querySelectorAll('.v-pv-tab').forEach(function(el){
                    el.classList.remove('pv-dragging');
                    el.classList.remove('pv-drag-over');
                });
                vTabDragSrcIdx = null;
            });

            // In-place Text Editing (Live Preview -> Left Column Form Sync)
            previewBox.addEventListener('input', function(e) {
                var target = e.target.closest('.v-pv-editable');
                if (!target) return;

                var editType = target.getAttribute('data-v-edit');
                var rawIdx = parseInt(target.getAttribute('data-card-index'), 10);
                var newText = target.innerText.trim();

                var cards = container.querySelectorAll('.v-slide-card');
                var card = cards[rawIdx];
                if (!card) return;

                if (editType === 'label') {
                    var inp = card.querySelector('.v-label-input');
                    if (inp) inp.value = newText;
                } else if (editType === 'title') {
                    var inp = card.querySelector('.v-title-input');
                    if (inp) inp.value = newText;
                    var titlePrev = card.querySelector('.v-card-title-preview');
                    if (titlePrev) titlePrev.textContent = newText || 'Sin Título';
                } else if (editType === 'info') {
                    var inp = card.querySelector('.v-info-input');
                    if (inp) inp.value = newText;
                } else if (editType === 'button_text') {
                    var inp = card.querySelector('.v-btntext-input');
                    if (inp) inp.value = newText;
                }
            });

            // Tab Switching, Next Arrow & Interactive Media Picker Buttons in Live Preview
            previewBox.addEventListener('click', function(e) {
                var arrowBtn = e.target.closest('.v-pv-next-arrow');
                if (arrowBtn) {
                    e.preventDefault();
                    e.stopPropagation();
                    var activeSlides = getVFormValues().slides.filter(function(s){ return s.active; });
                    if (activeSlides.length > 1) {
                        activeSlideIdx = (activeSlideIdx + 1) % activeSlides.length;
                        updateVLivePreview();
                    }
                    return;
                }

                var tab = e.target.closest('.v-pv-tab');
                if (tab) {
                    activeSlideIdx = parseInt(tab.getAttribute('data-slide-index'), 10);
                    updateVLivePreview();
                    return;
                }

                var mediaBtn = e.target.closest('[data-v-pick]');
                if (mediaBtn) {
                    var fieldType = mediaBtn.getAttribute('data-v-pick');
                    var rawIdx = parseInt(mediaBtn.getAttribute('data-card-index'), 10);
                    var cards = container.querySelectorAll('.v-slide-card');
                    var card = cards[rawIdx];
                    if (!card) return;

                    var selector = (fieldType === 'fullVideo') ? '.v-fullvideo-input' : '.v-bgvideo-input';
                    var targetInput = card.querySelector(selector);
                    var currentMode = (document.getElementById('v-cta-open-mode-input') || {}).value;

                    if (fieldType === 'fullVideo' && currentMode === 'direct_link') {
                        var newUrl = prompt("Ingresá la URL o Enlace de destino (ej: https://ejemplo.com o /contacto):", targetInput ? targetInput.value : '');
                        if (newUrl !== null && targetInput) {
                            targetInput.value = newUrl.trim();
                            updateVLivePreview();
                        }
                        return;
                    }

                    if (typeof wp !== 'undefined' && wp.media) {
                        var frame = wp.media({ title: 'Seleccionar Video / Imagen para ' + fieldType, multiple: false });
                        frame.on('select', function() {
                            var att = frame.state().get('selection').first().toJSON();
                            if (targetInput) targetInput.value = att.url;
                            if (fieldType === 'bgVideo') updateCardThumb(card);
                            updateVLivePreview();
                        });
                        frame.open();
                    } else {
                        var newUrl = prompt("Ingresá la URL para " + fieldType + ":", targetInput ? targetInput.value : '');
                        if (newUrl !== null && targetInput) {
                            targetInput.value = newUrl.trim();
                            if (fieldType === 'bgVideo') updateCardThumb(card);
                            updateVLivePreview();
                        }
                    }
                }
            });

            function createCard(data) {
                data = data || {};
                var idx = container.querySelectorAll('.v-slide-card').length;
                var div = document.createElement('div');
                div.className = 'v-slide-card';
                div.setAttribute('draggable', 'true');

                var bgVal = data.bgVideo || data.url || '';
                var fullVal = data.fullVideo || bgVal || '';
                var labelVal = data.label || '';
                var titleVal = data.title || '';
                var infoVal = data.info || '';
                var btnTxtVal = data.button_text || 'Ver Completo';

                div.innerHTML = `
                    <div class="v-slide-card-header">
                        <div style="display:flex; align-items:center; gap:10px;">
                            <span class="drag-handle" style="cursor:grab; font-size:16px; color:#00d4aa; user-select:none;">⣿</span>
                            <div class="v-thumb-box" style="width:36px; height:36px; border-radius:6px; background:#090a14; border:1px solid rgba(255,255,255,0.15); overflow:hidden; display:flex; align-items:center; justify-content:center; flex-shrink:0;">
                                ${bgVal ? '<img src="' + bgVal + '" class="v-thumb-img" style="width:100%; height:100%; object-fit:cover;" onerror="this.style.display=\'none\'">' : '<span class="v-thumb-ph" style="font-size:16px;">🎬</span>'}
                            </div>
                            <strong style="color:#fff; font-size:13px;">#<span class="v-slide-index">${idx + 1}</span> <span class="v-card-title-preview" style="color:#00d4aa; margin-left:4px;">${escapeHTML(titleVal || 'Nueva Diapositiva')}</span></strong>
                        </div>
                        <div style="display:flex; align-items:center; gap:6px;">
                            <div style="display:flex; background:#090a14; border:1px solid rgba(255,255,255,0.12); border-radius:6px; overflow:hidden;">
                                <button type="button" class="v-move-up" title="Subir" style="background:transparent; color:#00d4aa; border:none; border-right:1px solid rgba(255,255,255,0.1); padding:4px 8px; cursor:pointer; font-size:12px;">⬆</button>
                                <button type="button" class="v-move-down" title="Bajar" style="background:transparent; color:#00d4aa; border:none; padding:4px 8px; cursor:pointer; font-size:12px;">⬇</button>
                            </div>
                            <label style="display:flex; align-items:center; gap:4px; font-size:11px; color:#a0a0c0; cursor:pointer; background:#090a14; border:1px solid rgba(255,255,255,0.12); border-radius:6px; padding:4px 8px;">
                                <input type="checkbox" class="v-active-check" name="prontera_spa_options[videacao_instances][${activeInstId}][slides][${idx}][active]" value="1" checked> Activa
                            </label>
                            <button type="button" class="v-toggle-collapse" title="Expandir/Colapsar detalles" style="background:#090a14; color:#94a3b8; border:1px solid rgba(255,255,255,0.12); border-radius:6px; padding:4px 8px; font-size:11px; cursor:pointer;">▼</button>
                            <button type="button" class="v-delete-slide" title="Eliminar" style="background:#ef4444; color:#fff; border:none; border-radius:6px; padding:4px 8px; font-size:11px; cursor:pointer;">🗑</button>
                        </div>
                    </div>

                    <div class="v-slide-card-body">
                        <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap:10px; margin-bottom:10px;">
                            <div>
                                <label class="v-field-label">Etiqueta / Marca</label>
                                <input type="text" class="v-label-input v-input-text" name="prontera_spa_options[videacao_instances][${activeInstId}][slides][${idx}][label]" value="${labelVal}" placeholder="ej: Salado Cine">
                            </div>
                            <div>
                                <label class="v-field-label">Título del Proyecto</label>
                                <input type="text" class="v-title-input v-input-text" name="prontera_spa_options[videacao_instances][${activeInstId}][slides][${idx}][title]" value="${titleVal}" placeholder="ej: La noche de 12 años">
                            </div>
                            <div>
                                <label class="v-field-label">Año / Info / Director</label>
                                <input type="text" class="v-info-input v-input-text" name="prontera_spa_options[videacao_instances][${activeInstId}][slides][${idx}][info]" value="${infoVal}" placeholder="ej: 2018 - ALVARO BRECHNER">
                            </div>
                            <div>
                                <label class="v-field-label">Texto del Botón CTA</label>
                                <input type="text" class="v-btntext-input v-input-text" name="prontera_spa_options[videacao_instances][${activeInstId}][slides][${idx}][button_text]" value="${btnTxtVal}" placeholder="ej: Ver Completo">
                            </div>
                        </div>

                        <div style="display:grid; grid-template-columns: 1fr; gap:10px;">
                            <div>
                                <label class="v-field-label">Video / Imagen de Fondo (Loop .webm / .mp4)</label>
                                <div style="display:flex; gap:6px;">
                                    <input type="text" class="v-bgvideo-input v-input-text" name="prontera_spa_options[videacao_instances][${activeInstId}][slides][${idx}][bgVideo]" value="${bgVal}" placeholder="https://.../video.webm" style="flex:1;">
                                    <button type="button" class="v-pick-media-bg" style="background:#1e293b; color:#00d4aa; border:1px solid #00d4aa; border-radius:6px; padding:6px 12px; font-size:12px; font-weight:700; cursor:pointer; flex-shrink:0;">Medios</button>
                                </div>
                            </div>
                            <div>
                                <label class="v-field-label">Video Completo Popup / Enlace Externo (.mp4 / Youtube / Vimeo / Link)</label>
                                <div style="display:flex; gap:6px;">
                                    <input type="text" class="v-fullvideo-input v-input-text" name="prontera_spa_options[videacao_instances][${activeInstId}][slides][${idx}][fullVideo]" value="${fullVal}" placeholder="https://.../full.mp4" style="flex:1;">
                                    <button type="button" class="v-pick-media-full" style="background:#1e293b; color:#00d4aa; border:1px solid #00d4aa; border-radius:6px; padding:6px 12px; font-size:12px; font-weight:700; cursor:pointer; flex-shrink:0;">🎬 Medios</button>
                                </div>
                            </div>
                        </div>
                    </div>
                `;
                container.appendChild(div);
                reindex();
            }

            container.addEventListener('click', function(e) {
                var btn = e.target.closest('button');
                if (!btn) return;
                var card = btn.closest('.v-slide-card');
                if (!card) return;

                if (btn.classList.contains('v-toggle-collapse')) {
                    card.classList.toggle('collapsed');
                    btn.textContent = card.classList.contains('collapsed') ? '▲' : '▼';
                } else if (btn.classList.contains('v-btn-prompt-url')) {
                    var inp = card.querySelector('.v-fullvideo-input');
                    var currentMode = (document.getElementById('v-cta-open-mode-input') || {}).value;
                    var promptTitle = (currentMode === 'direct_link') ? "Ingresá la URL o Link de destino (ej: https://ejemplo.com o /contacto):" : "Ingresá la URL del video completo (.mp4 / Vimeo / YouTube):";
                    var newUrl = prompt(promptTitle, inp ? inp.value : '');
                    if (newUrl !== null && inp) {
                        inp.value = newUrl.trim();
                        updateVLivePreview();
                    }
                } else if (btn.classList.contains('v-pick-media-bg') || btn.classList.contains('v-pick-media-full')) {
                    var isFull = btn.classList.contains('v-pick-media-full');
                    var currentMode = (document.getElementById('v-cta-open-mode-input') || {}).value;
                    
                    if (isFull && currentMode === 'direct_link') {
                        var inp = card.querySelector('.v-fullvideo-input');
                        var choice = confirm("¿Deseas ingresar una URL / Link externo? Presiona 'Aceptar' para escribir el link, o 'Cancelar' para buscar un archivo de la biblioteca de medios.");
                        if (choice) {
                            var newUrl = prompt("Ingresá la URL o enlace de destino para la nueva pestaña (ej: https://...):", inp ? inp.value : '');
                            if (newUrl !== null && inp) {
                                inp.value = newUrl.trim();
                                updateVLivePreview();
                            }
                            return;
                        }
                    }

                    if (typeof wp !== 'undefined' && wp.media) {
                        var frame = wp.media({ title: isFull ? 'Seleccionar Video Completo / Archivo' : 'Seleccionar Video / Imagen de Fondo', multiple: false });
                        frame.on('select', function() {
                            var att = frame.state().get('selection').first().toJSON();
                            var inp = card.querySelector(isFull ? '.v-fullvideo-input' : '.v-bgvideo-input');
                            if (inp) inp.value = att.url;
                            if (!isFull) updateCardThumb(card);
                            updateVLivePreview();
                        });
                        frame.open();
                    } else {
                        var inp = card.querySelector(isFull ? '.v-fullvideo-input' : '.v-bgvideo-input');
                        var newUrl = prompt("Ingresá la URL del medio para " + (isFull ? "Video Completo / Link" : "Video de Fondo") + ":", inp ? inp.value : '');
                        if (newUrl !== null && inp) {
                            inp.value = newUrl.trim();
                            if (!isFull) updateCardThumb(card);
                            updateVLivePreview();
                        }
                    }
                } else if (btn.classList.contains('v-delete-slide')) {
                    if (confirm('¿Eliminar esta diapositiva?')) { card.remove(); reindex(); }
                } else if (btn.classList.contains('v-move-up') && card.previousElementSibling) {
                    container.insertBefore(card, card.previousElementSibling); reindex();
                } else if (btn.classList.contains('v-move-down') && card.nextElementSibling) {
                    container.insertBefore(card.nextElementSibling, card); reindex();
                }
            });

            var triggerBatch = function() {
                if (typeof wp === 'undefined' || !wp.media) {
                    alert('Galería de Medios no disponible.');
                    return;
                }
                var frame = wp.media({ title: 'Seleccionar Diapositivas Múltiples', multiple: true });
                frame.on('select', function() {
                    frame.state().get('selection').each(function(att) {
                        createCard({ bgVideo: att.toJSON().url, title: att.toJSON().title });
                    });
                });
                frame.open();
            };

            var addSlideBtn = document.getElementById('v-add-slide');
            if (addSlideBtn) addSlideBtn.addEventListener('click', function() { createCard(); });
            var batchBtn = document.getElementById('v-batch-media');
            if (batchBtn) batchBtn.addEventListener('click', triggerBatch);

            var quickAdd = document.querySelector('.v-quick-add-btn');
            var quickBatch = document.querySelector('.v-quick-batch-btn');
            if (quickAdd) quickAdd.addEventListener('click', function() { createCard(); });
            if (quickBatch) quickBatch.addEventListener('click', triggerBatch);

            // Listeners for Real-time Live Preview Updates from Left Column Controls
            if (form) {
                form.addEventListener('input', function(e) {
                    if (e.target.classList.contains('v-bgvideo-input') || e.target.classList.contains('v-title-input')) {
                        updateCardThumb(e.target.closest('.v-slide-card'));
                    }
                    updateVLivePreview();
                });
                form.addEventListener('change', updateVLivePreview);
                form.addEventListener('keyup', updateVLivePreview);
            }

            function escapeHTML(str) {
                if (!str) return '';
                return str.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
            }

            // ─── Import / Export JSON Handlers ───
            var exportTextarea = document.getElementById('v-export-json-text');
            var importTextarea = document.getElementById('v-import-json-text');
            var copyExportBtn = document.getElementById('v-copy-export-json-btn');
            var downloadExportBtn = document.getElementById('v-download-export-json-btn');
            var refreshExportBtn = document.getElementById('v-refresh-export-json-btn');
            var importFileInput = document.getElementById('v-import-file-input');
            var applyImportBtn = document.getElementById('v-apply-import-json-btn');
            var createImportBtn = document.getElementById('v-create-import-json-btn');
            var importNonce = "<?php echo esc_js(wp_create_nonce('prontera_videacao_import_nonce')); ?>";

            function buildCurrentInstanceJSON() {
                var slides = [];
                container.querySelectorAll('.v-slide-card').forEach(function(card, idx) {
                    var bg = card.querySelector('.v-bgvideo-input') ? card.querySelector('.v-bgvideo-input').value : '';
                    var full = card.querySelector('.v-fullvideo-input') ? card.querySelector('.v-fullvideo-input').value : '';
                    var lbl = card.querySelector('.v-label-input') ? card.querySelector('.v-label-input').value : '';
                    var tit = card.querySelector('.v-title-input') ? card.querySelector('.v-title-input').value : '';
                    var inf = card.querySelector('.v-info-input') ? card.querySelector('.v-info-input').value : '';
                    var btn = card.querySelector('.v-btntext-input') ? card.querySelector('.v-btntext-input').value : 'Ver Completo';
                    var act = card.querySelector('.v-active-check') ? card.querySelector('.v-active-check').checked : true;
                    slides.push({
                        id: idx + 1,
                        active: act,
                        label: lbl,
                        title: tit,
                        info: inf,
                        bgVideo: bg,
                        fullVideo: full,
                        button_text: btn
                    });
                });

                var titleInput = document.getElementById('v-title-input-global');
                var sHeight = document.getElementById('v-sheight-select');
                var cWidth = document.getElementById('v-cwidth-select');
                var cPos = document.getElementById('v-cpos-select');
                var tAlign = document.getElementById('v-text-align-input');
                var showBtn = document.getElementById('v-show-cta-check');
                var btnAlign = document.getElementById('v-btn-align-input');
                var btnMode = document.getElementById('v-cta-open-mode-input');
                var overlay = document.getElementById('v-overlay-slider');
                var behind = document.getElementById('v-behind-header-check');
                var showCnt = document.getElementById('v-show-counter-check');
                var showArr = document.getElementById('v-show-arrow-check');
                var tFont = document.getElementById('v-tfont-input');
                var tSize = document.getElementById('v-tsize-input');
                var tColor = document.getElementById('v-tcolor-input');
                var lFont = document.getElementById('v-lfont-input');
                var lSize = document.getElementById('v-lsize-input');
                var ctaStyle = document.getElementById('v-cta-style-select');
                var ctaBg = document.getElementById('v-ctabg-input');
                var ctaColor = document.getElementById('v-ctacol-input');
                var ctaHoverBg = document.getElementById('v-ctahbg-input');
                var ctaHoverCol = document.getElementById('v-ctahcol-input');
                var ctaRad = document.getElementById('v-ctarad-input');

                return {
                    id: activeInstId,
                    title: titleInput ? titleInput.value : 'Slider Videacao',
                    slider_height: sHeight ? sHeight.value : '100vh',
                    container_width: cWidth ? cWidth.value : 'full',
                    content_position: cPos ? cPos.value : 'centered',
                    behind_header: behind ? behind.checked : true,
                    text_align: tAlign ? tAlign.value : 'left',
                    content_align_h: tAlign ? tAlign.value : 'left',
                    show_cta_button: showBtn ? showBtn.checked : true,
                    cta_align: btnAlign ? btnAlign.value : 'inherit',
                    cta_open_mode: btnMode ? btnMode.value : 'modal',
                    title_color: tColor ? tColor.value : '#ffffff',
                    show_counter: showCnt ? showCnt.checked : true,
                    show_next_arrow: showArr ? showArr.checked : true,
                    bg_overlay_opacity: overlay ? parseInt(overlay.value, 10) : 35,
                    title_font: tFont ? tFont.value : 'Averia Serif Libre, serif',
                    title_size: tSize ? tSize.value : '48px',
                    label_font: lFont ? lFont.value : 'Montserrat, sans-serif',
                    label_size: lSize ? lSize.value : '12px',
                    cta_style: ctaStyle ? ctaStyle.value : 'solid',
                    cta_bg: ctaBg ? ctaBg.value : '#00d4aa',
                    cta_color: ctaColor ? ctaColor.value : '#0b0c18',
                    cta_hover_bg: ctaHoverBg ? ctaHoverBg.value : '#ffffff',
                    cta_hover_color: ctaHoverCol ? ctaHoverCol.value : '#0b0c18',
                    cta_radius: ctaRad ? ctaRad.value : '30px',
                    slides: slides
                };
            }

            function updateExportTextarea() {
                if (!exportTextarea) return;
                var obj = buildCurrentInstanceJSON();
                exportTextarea.value = JSON.stringify(obj, null, 2);
            }

            if (refreshExportBtn) {
                refreshExportBtn.addEventListener('click', function() {
                    updateExportTextarea();
                    if (typeof showPronteraToast === 'function') showPronteraToast('JSON actualizado con los cambios actuales', 'success');
                });
            }

            if (copyExportBtn && exportTextarea) {
                copyExportBtn.addEventListener('click', function() {
                    updateExportTextarea();
                    if (navigator.clipboard) {
                        navigator.clipboard.writeText(exportTextarea.value).then(function() {
                            copyExportBtn.textContent = '✅ ¡Copiado!';
                            setTimeout(function() { copyExportBtn.innerHTML = '<span>📋</span> Copiar JSON al Portapapeles'; }, 2000);
                            if (typeof showPronteraToast === 'function') showPronteraToast('JSON copiado al portapapeles con éxito', 'success');
                        });
                    } else {
                        exportTextarea.select();
                        document.execCommand('copy');
                        alert('JSON copiado al portapapeles');
                    }
                });
            }

            if (downloadExportBtn && exportTextarea) {
                downloadExportBtn.addEventListener('click', function() {
                    updateExportTextarea();
                    var blob = new Blob([exportTextarea.value], { type: 'application/json' });
                    var url = URL.createObjectURL(blob);
                    var a = document.createElement('a');
                    a.href = url;
                    a.download = (activeInstId || 'videacao') + '-slider.json';
                    document.body.appendChild(a);
                    a.click();
                    document.body.removeChild(a);
                    URL.revokeObjectURL(url);
                });
            }

            if (importFileInput && importTextarea) {
                importFileInput.addEventListener('change', function(e) {
                    var file = e.target.files[0];
                    if (!file) return;
                    var reader = new FileReader();
                    reader.onload = function(evt) {
                        importTextarea.value = evt.target.result;
                        if (typeof showPronteraToast === 'function') showPronteraToast('Archivo JSON cargado en el editor', 'success');
                    };
                    reader.readAsText(file);
                });
            }

            if (applyImportBtn && importTextarea) {
                applyImportBtn.addEventListener('click', function() {
                    var raw = importTextarea.value.trim();
                    if (!raw) {
                        alert('Por favor pegá un código JSON o seleccioná un archivo .json.');
                        return;
                    }
                    try {
                        var parsed = JSON.parse(raw);
                        var slidesToLoad = [];
                        var isFullObj = false;

                        if (Array.isArray(parsed)) {
                            slidesToLoad = parsed;
                        } else if (parsed && typeof parsed === 'object') {
                            isFullObj = true;
                            slidesToLoad = parsed.slides || [];
                        } else {
                            throw new Error('Formato no reconocido');
                        }

                        if (!slidesToLoad.length) {
                            if (!confirm('El JSON no contiene diapositivas en "slides". ¿Deseas continuar igualmente?')) return;
                        }

                        // Apply fields if full object
                        if (isFullObj) {
                            if (parsed.title && document.getElementById('v-title-input-global')) {
                                document.getElementById('v-title-input-global').value = parsed.title;
                            }
                            if (parsed.slider_height && document.getElementById('v-sheight-select')) {
                                document.getElementById('v-sheight-select').value = parsed.slider_height;
                            }
                            if (parsed.container_width && document.getElementById('v-cwidth-select')) {
                                document.getElementById('v-cwidth-select').value = parsed.container_width;
                            }
                            if (parsed.content_position && document.getElementById('v-cpos-select')) {
                                document.getElementById('v-cpos-select').value = parsed.content_position;
                            }
                            if (typeof parsed.behind_header !== 'undefined' && document.getElementById('v-behind-header-check')) {
                                document.getElementById('v-behind-header-check').checked = !!parsed.behind_header;
                            }
                            if (parsed.text_align && document.getElementById('v-text-align-input')) {
                                document.getElementById('v-text-align-input').value = parsed.text_align;
                                var grp = document.querySelector('.v-pill-group[data-target="v-text-align-input"]');
                                if (grp) {
                                    grp.querySelectorAll('.v-pill-btn').forEach(function(b) {
                                        b.classList.toggle('active', b.getAttribute('data-val') === parsed.text_align);
                                    });
                                }
                            }
                            if (typeof parsed.show_cta_button !== 'undefined' && document.getElementById('v-show-cta-check')) {
                                document.getElementById('v-show-cta-check').checked = !!parsed.show_cta_button;
                            }
                            if (parsed.cta_align && document.getElementById('v-btn-align-input')) {
                                document.getElementById('v-btn-align-input').value = parsed.cta_align;
                                var grp2 = document.querySelector('.v-pill-group[data-target="v-btn-align-input"]');
                                if (grp2) {
                                    grp2.querySelectorAll('.v-pill-btn').forEach(function(b) {
                                        b.classList.toggle('active', b.getAttribute('data-val') === parsed.cta_align);
                                    });
                                }
                            }
                            if (parsed.cta_open_mode && document.getElementById('v-cta-open-mode-input')) {
                                document.getElementById('v-cta-open-mode-input').value = parsed.cta_open_mode;
                                var grp3 = document.querySelector('.v-pill-group[data-target="v-cta-open-mode-input"]');
                                if (grp3) {
                                    grp3.querySelectorAll('.v-pill-btn').forEach(function(b) {
                                        b.classList.toggle('active', b.getAttribute('data-val') === parsed.cta_open_mode);
                                    });
                                }
                            }
                            if (typeof parsed.bg_overlay_opacity !== 'undefined' && document.getElementById('v-overlay-slider')) {
                                document.getElementById('v-overlay-slider').value = parsed.bg_overlay_opacity;
                                if (document.getElementById('v-overlay-badge')) document.getElementById('v-overlay-badge').textContent = parsed.bg_overlay_opacity + '%';
                            }
                            if (typeof parsed.show_counter !== 'undefined' && document.getElementById('v-show-counter-check')) {
                                document.getElementById('v-show-counter-check').checked = !!parsed.show_counter;
                            }
                            if (typeof parsed.show_next_arrow !== 'undefined' && document.getElementById('v-show-arrow-check')) {
                                document.getElementById('v-show-arrow-check').checked = !!parsed.show_next_arrow;
                            }
                            if (parsed.title_font && document.getElementById('v-tfont-input')) document.getElementById('v-tfont-input').value = parsed.title_font;
                            if (parsed.title_size && document.getElementById('v-tsize-input')) document.getElementById('v-tsize-input').value = parsed.title_size;
                            if (parsed.title_color && document.getElementById('v-tcolor-input')) document.getElementById('v-tcolor-input').value = parsed.title_color;
                            if (parsed.label_font && document.getElementById('v-lfont-input')) document.getElementById('v-lfont-input').value = parsed.label_font;
                            if (parsed.label_size && document.getElementById('v-lsize-input')) document.getElementById('v-lsize-input').value = parsed.label_size;
                            if (parsed.cta_style && document.getElementById('v-cta-style-select')) document.getElementById('v-cta-style-select').value = parsed.cta_style;
                            if (parsed.cta_bg && document.getElementById('v-ctabg-input')) document.getElementById('v-ctabg-input').value = parsed.cta_bg;
                            if (parsed.cta_color && document.getElementById('v-ctacol-input')) document.getElementById('v-ctacol-input').value = parsed.cta_color;
                            if (parsed.cta_hover_bg && document.getElementById('v-ctahbg-input')) document.getElementById('v-ctahbg-input').value = parsed.cta_hover_bg;
                            if (parsed.cta_hover_color && document.getElementById('v-ctahcol-input')) document.getElementById('v-ctahcol-input').value = parsed.cta_hover_color;
                            if (parsed.cta_radius && document.getElementById('v-ctarad-input')) document.getElementById('v-ctarad-input').value = parsed.cta_radius;
                        }

                        // Reemplazar diapositivas
                        container.innerHTML = '';
                        slidesToLoad.forEach(function(s) {
                            createCard(s);
                        });
                        reindex();
                        updateVLivePreview();
                        updateExportTextarea();

                        // Switch to slides subtab
                        var slidesTabBtn = document.querySelector('.v-subtab-btn[data-tab="slides"]');
                        if (slidesTabBtn) slidesTabBtn.click();

                        var msg = '¡JSON aplicado al slider actual (' + slidesToLoad.length + ' diapositivas)! Hacé clic en "Guardar Cambios" para persistir.';
                        if (typeof showPronteraToast === 'function') showPronteraToast(msg, 'success');
                        else alert(msg);

                    } catch(err) {
                        alert('Error al parsear el JSON: ' + err.message);
                    }
                });
            }

            if (createImportBtn && importTextarea) {
                createImportBtn.addEventListener('click', function() {
                    var raw = importTextarea.value.trim();
                    if (!raw) {
                        alert('Por favor pegá un código JSON o seleccioná un archivo .json.');
                        return;
                    }
                    try {
                        var parsed = JSON.parse(raw);
                        var defaultSlug = (parsed && parsed.id) ? parsed.id : '';
                        var defaultTitle = (parsed && parsed.title) ? parsed.title : '';

                        var slug = prompt("Ingresá el identificador único (Slug/ID) para el nuevo slider de videos:\n(ej: films, tvshows, commercials, others, etc.)", defaultSlug);
                        if (!slug) return;
                        slug = slug.toLowerCase().replace(/[^a-z0-9_-]/g, '');

                        var title = prompt("Ingresá el título para el nuevo slider:", defaultTitle || ('Slider ' + slug));
                        if (!title) title = 'Slider ' + slug;

                        createImportBtn.disabled = true;
                        createImportBtn.textContent = '⏳ Creando e importando...';

                        var formData = new FormData();
                        formData.append('action', 'prontera_import_videacao_instance');
                        formData.append('nonce', importNonce);
                        formData.append('instance_id', slug);
                        formData.append('new_title', title);
                        formData.append('json_data', raw);

                        fetch(ajaxurl, {
                            method: 'POST',
                            body: formData
                        })
                        .then(function(res) { return res.json(); })
                        .then(function(data) {
                            if (data.success) {
                                if (typeof showPronteraToast === 'function') showPronteraToast(data.data.message || 'Slider creado con éxito', 'success');
                                setTimeout(function() {
                                    window.location.href = 'admin.php?page=prontera-spa&tab=videacao&instance=' + encodeURIComponent(data.data.instance_id || slug);
                                }, 600);
                            } else {
                                alert('Error al importar: ' + (data.data ? data.data.message : 'Error desconocido'));
                                createImportBtn.disabled = false;
                                createImportBtn.innerHTML = '<span>➕</span> Importar como Nuevo Slider';
                            }
                        })
                        .catch(function(e) {
                            alert('Error de conexión al importar: ' + e.message);
                            createImportBtn.disabled = false;
                            createImportBtn.innerHTML = '<span>➕</span> Importar como Nuevo Slider';
                        });

                    } catch(err) {
                        alert('Error al parsear el JSON: ' + err.message);
                    }
                });
            }

            // Initial render
            updateVLivePreview();
        })();
        </script>
        <?php
    }
}
