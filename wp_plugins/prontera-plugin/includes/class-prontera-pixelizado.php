<?php
/**
 * Prontera Pixelizado — Módulo de Galería Masonry de Fotos y Videos.
 * 
 * Slug nativo: prontera_fotos
 * Shortcodes: [prontera_fotos], [prontera_pixelizado]
 */

if (!defined('ABSPATH')) { exit; }

class Prontera_Pixelizado {

    const QV_SLUG = 'prontera_fotos';

    public static function init() {
        add_filter('query_vars', [__CLASS__, 'query_vars']);
        add_action('parse_request', [__CLASS__, 'parse_request'], 4);
        add_action('template_redirect', [__CLASS__, 'template_redirect'], 1);

        add_shortcode('prontera_fotos', [__CLASS__, 'render_shortcode']);
        add_shortcode('prontera_pixelizado', [__CLASS__, 'render_shortcode']);
    }

    public static function query_vars($vars) {
        $vars[] = self::QV_SLUG;
        return $vars;
    }

    public static function parse_request($wp) {
        $req = trim($wp->request ?? '', '/');
        if (
            $req === self::QV_SLUG ||
            $req === 'categoria-producto/' . self::QV_SLUG ||
            $req === 'fotos' ||
            $req === 'pixelizado' ||
            strpos($req, 'foto-') === 0 ||
            isset($_GET[self::QV_SLUG]) ||
            (!empty($_GET['cb_raw_home']) && in_array($req, ['fotos', 'pixelizado', 'prontera_fotos', self::QV_SLUG], true))
        ) {
            $wp->query_vars[self::QV_SLUG] = '1';
        }
    }

    public static function template_redirect() {
        global $wp, $post;
        if (!empty($wp->query_vars[self::QV_SLUG])) {
            $instance_id = sanitize_key($_GET['id'] ?? '');
            if (empty($instance_id) && $post && !empty($post->post_name)) {
                if (strpos($post->post_name, 'foto-') === 0) {
                    $instance_id = substr($post->post_name, 5);
                }
            }
            if (empty($instance_id) && !empty($wp->request) && strpos(trim($wp->request, '/'), 'foto-') === 0) {
                $instance_id = substr(trim($wp->request, '/'), 5);
            }
            if (empty($instance_id) && $post && !empty($post->post_content)) {
                if (preg_match('/\[prontera_fotos\s+id=["\']?([a-zA-Z0-9_-]+)["\']?\]/', $post->post_content, $m)) {
                    $instance_id = $m[1];
                }
            }
            if (empty($instance_id)) $instance_id = 'default';

            self::render_standalone(true, $instance_id);
            exit;
        }
    }

    public static function default_items() {
        return [
            [
                'id' => 1, 'active' => true, 'type' => 'image',
                'src' => 'https://dcalcagno.com/wp-content/uploads/2025/07/Civil_-_Anita___Facu_-_085_-_-292fb292.jpg',
                'fullSrc' => 'https://dcalcagno.com/wp-content/uploads/2025/07/Civil_-_Anita___Facu_-_085_-_-292fb292.jpg',
                'title' => 'Anita & Facu', 'description' => 'Registro de Bodas Civiles'
            ],
            [
                'id' => 2, 'active' => true, 'type' => 'video', 'videoMode' => 'autoplay',
                'src' => 'https://dcalcagno.com/wp-content/uploads/2025/07/12noches.webm',
                'poster' => 'https://dcalcagno.com/wp-content/uploads/2025/07/Civil_Sabri_y_Tincho-217-6321aa16.jpg',
                'title' => 'Resumen en Video - Sabri & Tincho', 'description' => 'Video Highlight Civil - Reprod. Continua'
            ],
            [
                'id' => 3, 'active' => true, 'type' => 'image',
                'src' => 'https://dcalcagno.com/wp-content/uploads/2025/07/Civil_Celine_y_Mauro-270-ffadaaec.jpg',
                'fullSrc' => 'https://dcalcagno.com/wp-content/uploads/2025/07/Civil_Celine_y_Mauro-270-ffadaaec.jpg',
                'title' => 'Celine & Mauro', 'description' => 'Momentos Espontáneos'
            ],
            [
                'id' => 4, 'active' => true, 'type' => 'image',
                'src' => 'https://dcalcagno.com/wp-content/uploads/2025/07/Civil_Sabri_y_Tincho-217-6321aa16.jpg',
                'fullSrc' => 'https://dcalcagno.com/wp-content/uploads/2025/07/Civil_Sabri_y_Tincho-217-6321aa16.jpg',
                'title' => 'Sabri & Tincho', 'description' => 'Retrato de Civil'
            ],
            [
                'id' => 5, 'active' => true, 'type' => 'video', 'videoMode' => 'hover',
                'src' => 'https://dcalcagno.com/wp-content/uploads/revslider/dcalca/LEICA_100_anos__Short_film-Trim.webm',
                'poster' => 'https://dcalcagno.com/wp-content/uploads/2025/07/Civil_Vicky_y_Tom-184-98270e75.jpg',
                'title' => 'Cortometraje - Momentos Especiales', 'description' => 'Pasa el cursor para previsualizar - Clic para ver completo'
            ],
            [
                'id' => 6, 'active' => true, 'type' => 'image',
                'src' => 'https://dcalcagno.com/wp-content/uploads/2025/07/Civil_Vicky_y_Tom-184-98270e75.jpg',
                'fullSrc' => 'https://dcalcagno.com/wp-content/uploads/2025/07/Civil_Vicky_y_Tom-184-98270e75.jpg',
                'title' => 'Vicky & Tom', 'description' => 'Ceremonia Civil'
            ]
        ];
    }

    public static function get_instances() {
        $opts = get_option(Prontera_Plugin::SPA_OPT_KEY, []);
        $instances = $opts['pixelizado_instances'] ?? [];
        if (!is_array($instances) || empty($instances)) {
            $instances = [
                'default' => [
                    'id'       => 'default',
                    'title'    => $opts['pixelizado_title'] ?? 'Galería de Fotos & Videos',
                    'subtitle' => $opts['pixelizado_subtitle'] ?? 'Colección Exclusiva',
                    'items'    => $opts['pixelizado_items'] ?? self::default_items(),
                ]
            ];
        } else {
            if (!isset($instances['default'])) {
                $instances['default'] = [
                    'id'       => 'default',
                    'title'    => $opts['pixelizado_title'] ?? 'Galería de Fotos & Videos',
                    'subtitle' => $opts['pixelizado_subtitle'] ?? 'Colección Exclusiva',
                    'items'    => $opts['pixelizado_items'] ?? self::default_items(),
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
                'id'       => 'default',
                'title'    => 'Galería de Fotos & Videos',
                'subtitle' => 'Colección Exclusiva',
                'items'    => self::default_items(),
            ];
        }

        $items = $inst['items'] ?? self::default_items();
        $items = array_filter($items, function($it) {
            return !isset($it['active']) || !empty($it['active']);
        });

        return [
            'id'              => $inst['id'] ?? $instance_id,
            'title'           => $inst['title'] ?? ($default_inst['title'] ?? 'Galería de Fotos & Videos'),
            'subtitle'        => $inst['subtitle'] ?? ($default_inst['subtitle'] ?? 'Colección Exclusiva'),
            'hide_title'      => isset($inst['hide_title']) ? !empty($inst['hide_title']) : !empty($default_inst['hide_title']),
            'items'           => !empty($items) ? array_values($items) : self::default_items(),
            'layout'          => $inst['layout'] ?? ($default_inst['layout'] ?? 'grid'),
            'columns'         => $inst['columns'] ?? ($default_inst['columns'] ?? '3'),
            'aspect_ratio'    => $inst['aspect_ratio'] ?? ($default_inst['aspect_ratio'] ?? 'auto'),
            'container_width' => $inst['container_width'] ?? ($default_inst['container_width'] ?? 'full'),
            'title_font'      => $inst['title_font'] ?? ($default_inst['title_font'] ?? 'Montserrat, sans-serif'),
            'title_size'      => $inst['title_size'] ?? ($default_inst['title_size'] ?? '28px'),
            'btn_style'       => $inst['btn_style'] ?? ($default_inst['btn_style'] ?? 'solid'),
            'btn_bg'          => $inst['btn_bg'] ?? ($default_inst['btn_bg'] ?? '#00d4aa'),
            'btn_color'       => $inst['btn_color'] ?? ($default_inst['btn_color'] ?? '#0b0c18'),
            'btn_hover_bg'    => $inst['btn_hover_bg'] ?? ($default_inst['btn_hover_bg'] ?? '#059669'),
            'btn_hover_color' => $inst['btn_hover_color'] ?? ($default_inst['btn_hover_color'] ?? '#ffffff'),
            'btn_radius'      => $inst['btn_radius'] ?? ($default_inst['btn_radius'] ?? '8px'),
        ];
    }

    public static function render_shortcode($atts = []) {
        $atts = shortcode_atts([
            'id' => 'default',
        ], $atts, 'prontera_fotos');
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
        $cfg = self::get_config($instance_id);
        ?>
        <!DOCTYPE html>
        <html <?php language_attributes(); ?>>
        <head>
            <meta charset="<?php bloginfo('charset'); ?>">
            <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
            <title><?php echo esc_html(get_bloginfo('name') . ' — ' . $cfg['title']); ?></title>
            <link rel="preconnect" href="https://fonts.googleapis.com">
            <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
            <link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@300;400;500;600;700&family=Averia+Serif+Libre:wght@400;700&display=swap" rel="stylesheet">
            <?php wp_head(); ?>
        </head>
        <body style="margin:0; padding:0; background:#0d0d0f;">
            <?php self::render_frontend(true, $instance_id); ?>
            <?php wp_footer(); ?>
        </body>
        </html>
        <?php
    }

    public static function render_frontend($standalone = false, $instance_id = 'default') {
        $cfg = self::get_config($instance_id);
        $json_items = json_encode($cfg['items'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $wrapper_id = 'pixelizado-gallery-wrapper-' . sanitize_html_class($instance_id) . '-' . uniqid();

        $c_width = $cfg['container_width'] ?? 'full';
        $max_w = '100%';
        if ($c_width === 'boxed_large') $max_w = '1400px';
        elseif ($c_width === 'boxed') $max_w = '1200px';

        $cols = intval($cfg['columns'] ?? 3);
        if ($cols < 1 || $cols > 6) $cols = 3;

        $layout_mode = $cfg['layout'] ?? 'grid';
        $aspect = $cfg['aspect_ratio'] ?? 'auto';
        $aspect_css = '';
        if ($aspect === '1-1') $aspect_css = 'aspect-ratio: 1 / 1; object-fit: cover; height: 100%;';
        elseif ($aspect === '4-3') $aspect_css = 'aspect-ratio: 4 / 3; object-fit: cover; height: 100%;';
        elseif ($aspect === '16-9') $aspect_css = 'aspect-ratio: 16 / 9; object-fit: cover; height: 100%;';
        elseif ($aspect === '9-16') $aspect_css = 'aspect-ratio: 9 / 16; object-fit: cover; height: 100%;';
        ?>
        <style>
            #<?php echo $wrapper_id; ?> {
                --px-bg: #0d0d0f;
                --px-card-bg: #16161a;
                --px-text-main: #ffffff;
                --px-text-muted: rgba(255, 255, 255, 0.7);
                --px-accent: <?php echo esc_html($cfg['btn_bg'] ?? '#00d4aa'); ?>;
                --px-font-heading: <?php echo esc_html($cfg['title_font'] ?? "'Montserrat', sans-serif"); ?>;
                --px-font-body: 'Montserrat', sans-serif;
                --px-gap: 20px;
                --px-radius: <?php echo esc_html($cfg['btn_radius'] ?? '12px'); ?>;

                position: relative;
                width: 100%;
                min-height: <?php echo $standalone ? '100vh' : 'auto'; ?>;
                background-color: var(--px-bg);
                color: var(--px-text-main);
                font-family: var(--px-font-body);
                padding: 40px 20px;
                box-sizing: border-box;
                overflow-x: hidden;
                <?php if (!$standalone): ?>
                border-radius: 16px;
                <?php endif; ?>
            }

            #<?php echo $wrapper_id; ?> * {
                box-sizing: border-box;
                margin: 0; padding: 0;
            }

            #<?php echo $wrapper_id; ?> .gallery-header {
                text-align: center; margin-bottom: 40px; padding: 0 15px;
            }

            #<?php echo $wrapper_id; ?> .gallery-title {
                font-family: var(--px-font-heading);
                font-size: <?php echo esc_html($cfg['title_size'] ?? '2.8rem'); ?>;
                font-weight: 700;
                color: var(--px-text-main); letter-spacing: -0.5px; margin-bottom: 8px;
            }

            #<?php echo $wrapper_id; ?> .gallery-subtitle {
                font-size: 1rem; color: var(--px-accent); text-transform: uppercase;
                letter-spacing: 3px; font-weight: 500;
            }

            #<?php echo $wrapper_id; ?> .gallery-grid {
                max-width: <?php echo esc_html($max_w); ?>;
                margin: 0 auto;
                <?php if ($layout_mode === 'masonry'): ?>
                    column-count: <?php echo $cols; ?>;
                    column-gap: var(--px-gap);
                <?php elseif ($layout_mode === 'scroll_x'): ?>
                    display: flex;
                    overflow-x: auto;
                    gap: var(--px-gap);
                    scroll-snap-type: x mandatory;
                    padding-bottom: 16px;
                <?php else: ?>
                    display: grid;
                    grid-template-columns: repeat(<?php echo $cols; ?>, 1fr);
                    gap: var(--px-gap);
                <?php endif; ?>
            }

            @media (max-width: 992px) {
                #<?php echo $wrapper_id; ?> .gallery-grid {
                    <?php if ($layout_mode === 'masonry'): ?>
                        column-count: 2; column-gap: 16px;
                    <?php elseif ($layout_mode === 'grid'): ?>
                        grid-template-columns: repeat(2, 1fr); gap: 16px;
                    <?php endif; ?>
                }
            }

            @media (max-width: 600px) {
                #<?php echo $wrapper_id; ?> { padding: 20px 10px; }
                #<?php echo $wrapper_id; ?> .gallery-title { font-size: 1.8rem; }
                #<?php echo $wrapper_id; ?> .gallery-grid {
                    <?php if ($layout_mode === 'masonry'): ?>
                        column-count: 1; column-gap: 10px;
                    <?php elseif ($layout_mode === 'grid'): ?>
                        grid-template-columns: repeat(1, 1fr); gap: 12px;
                    <?php endif; ?>
                }
            }

            #<?php echo $wrapper_id; ?> .gallery-item {
                position: relative;
                <?php if ($layout_mode === 'masonry'): ?>
                    break-inside: avoid; margin-bottom: var(--px-gap);
                <?php elseif ($layout_mode === 'scroll_x'): ?>
                    flex: 0 0 320px; scroll-snap-align: start;
                <?php endif; ?>
                border-radius: var(--px-radius); overflow: hidden; background-color: var(--px-card-bg);
                cursor: pointer; box-shadow: 0 8px 24px rgba(0, 0, 0, 0.4);
                transform: translateZ(0); transition: transform 0.4s ease, box-shadow 0.4s ease;
            }

            <?php if (!empty($aspect_css)): ?>
            #<?php echo $wrapper_id; ?> .gallery-media {
                <?php echo $aspect_css; ?>
            }
            <?php endif; ?>

            #<?php echo $wrapper_id; ?> .gallery-item:hover {
                transform: translateY(-4px); box-shadow: 0 16px 36px rgba(0, 0, 0, 0.6);
            }

            #<?php echo $wrapper_id; ?> .media-wrapper {
                position: relative; width: 100%; overflow: hidden; display: block;
            }

            #<?php echo $wrapper_id; ?> .gallery-media {
                width: 100%; height: auto; display: block; object-fit: cover;
                transition: transform 0.6s ease, filter 0.6s ease;
            }

            #<?php echo $wrapper_id; ?> .gallery-item:hover .gallery-media {
                transform: scale(1.06); filter: brightness(0.9);
            }

            #<?php echo $wrapper_id; ?> .item-overlay {
                position: absolute; inset: 0;
                background: linear-gradient(to top, rgba(0, 0, 0, 0.85) 0%, rgba(0, 0, 0, 0.2) 60%, rgba(0, 0, 0, 0) 100%);
                opacity: 0; display: flex; flex-direction: column; justify-content: flex-end;
                padding: 24px; transition: opacity 0.4s ease; z-index: 2;
            }

            #<?php echo $wrapper_id; ?> .gallery-item:hover .item-overlay { opacity: 1; }

            #<?php echo $wrapper_id; ?> .item-title {
                font-family: var(--px-font-heading); font-size: 1.3rem; color: var(--px-text-main); font-weight: 700;
                transform: translateY(15px); transition: transform 0.4s ease;
            }

            #<?php echo $wrapper_id; ?> .item-desc {
                font-size: 0.85rem; color: var(--px-accent); margin-top: 4px;
                transform: translateY(15px); transition: transform 0.4s ease 0.05s;
            }

            #<?php echo $wrapper_id; ?> .gallery-item:hover .item-title,
            #<?php echo $wrapper_id; ?> .gallery-item:hover .item-desc { transform: translateY(0); }

            #<?php echo $wrapper_id; ?> .video-badge {
                position: absolute; top: 16px; right: 16px; padding: 6px 14px; border-radius: 20px;
                background: rgba(0, 0, 0, 0.65); backdrop-filter: blur(8px);
                border: 1px solid rgba(255, 255, 255, 0.3); display: flex; align-items: center; gap: 6px; z-index: 3;
                font-size: 0.75rem; font-weight: 600; letter-spacing: 1px; color: #ffffff; text-transform: uppercase;
            }

            #<?php echo $wrapper_id; ?> .video-badge svg { width: 14px; height: 14px; fill: currentColor; }

            #<?php echo $wrapper_id; ?> .gallery-video-hover-el {
                position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; opacity: 0; transition: opacity 0.4s ease;
            }

            #<?php echo $wrapper_id; ?> .gallery-item:hover .gallery-video-hover-el { opacity: 1; }

            #<?php echo $wrapper_id; ?> .lightbox-modal {
                position: fixed; inset: 0; z-index: 99999;
                background: rgba(10, 10, 12, 0.95); backdrop-filter: blur(16px);
                display: flex; align-items: center; justify-content: center;
                opacity: 0; visibility: hidden; transition: opacity 0.4s ease, visibility 0.4s ease;
            }

            #<?php echo $wrapper_id; ?> .lightbox-modal.active { opacity: 1; visibility: visible; }

            #<?php echo $wrapper_id; ?> .lightbox-container {
                position: relative; width: 90vw; height: 85vh; display: flex; flex-direction: column; align-items: center; justify-content: center;
            }

            #<?php echo $wrapper_id; ?> .lightbox-media-box {
                position: relative; max-width: 100%; max-height: calc(85vh - 70px);
                display: flex; align-items: center; justify-content: center; overflow: hidden; border-radius: 8px;
            }

            #<?php echo $wrapper_id; ?> .lightbox-media-box img,
            #<?php echo $wrapper_id; ?> .lightbox-media-box video {
                max-width: 90vw; max-height: calc(85vh - 70px); object-fit: contain; border-radius: 6px; outline: none;
            }

            #<?php echo $wrapper_id; ?> .lightbox-caption { margin-top: 16px; text-align: center; }
            #<?php echo $wrapper_id; ?> .lightbox-title { font-family: var(--px-font-heading); font-size: 1.4rem; font-weight: 700; color: var(--px-text-main); }
            #<?php echo $wrapper_id; ?> .lightbox-desc { font-size: 0.9rem; color: var(--px-accent); margin-top: 4px; }

            #<?php echo $wrapper_id; ?> .lightbox-close {
                position: absolute; top: 25px; right: 30px; font-size: 36px; color: var(--px-text-main); cursor: pointer; z-index: 100001;
                width: 48px; height: 48px; display: flex; align-items: center; justify-content: center; border-radius: 50%; background: rgba(255,255,255,0.1);
            }

            #<?php echo $wrapper_id; ?> .lightbox-nav {
                position: absolute; top: 50%; transform: translateY(-50%); width: 56px; height: 56px;
                background: rgba(255, 255, 255, 0.1); border: 1px solid rgba(255, 255, 255, 0.2); border-radius: 50%;
                color: var(--px-text-main); font-size: 24px; display: flex; align-items: center; justify-content: center; cursor: pointer; z-index: 100001;
            }
            #<?php echo $wrapper_id; ?> .lightbox-prev { left: 25px; }
            #<?php echo $wrapper_id; ?> .lightbox-next { right: 25px; }
            #<?php echo $wrapper_id; ?> .lightbox-counter { position: absolute; top: 30px; left: 35px; font-size: 0.9rem; letter-spacing: 2px; color: var(--px-text-muted); }
        </style>

        <div id="<?php echo $wrapper_id; ?>">
            <?php if (empty($cfg['hide_title'])): ?>
            <div class="gallery-header">
                <?php if (!empty($cfg['subtitle'])): ?>
                    <div class="gallery-subtitle"><?php echo esc_html($cfg['subtitle']); ?></div>
                <?php endif; ?>
                <?php if (!empty($cfg['title'])): ?>
                    <h1 class="gallery-title"><?php echo esc_html($cfg['title']); ?></h1>
                <?php endif; ?>
            </div>
            <?php endif; ?>

            <div class="gallery-grid" id="grid-<?php echo $wrapper_id; ?>"></div>

            <div class="lightbox-modal" id="lm-<?php echo $wrapper_id; ?>">
                <div class="lightbox-counter" id="lc-<?php echo $wrapper_id; ?>">01 / 10</div>
                <div class="lightbox-close" id="lclose-<?php echo $wrapper_id; ?>">&times;</div>
                <div class="lightbox-nav lightbox-prev" id="lprev-<?php echo $wrapper_id; ?>">&#10094;</div>
                <div class="lightbox-nav lightbox-next" id="lnext-<?php echo $wrapper_id; ?>">&#10095;</div>

                <div class="lightbox-container">
                    <div class="lightbox-media-box" id="lbox-<?php echo $wrapper_id; ?>"></div>
                    <div class="lightbox-caption">
                        <div class="lightbox-title" id="ltitle-<?php echo $wrapper_id; ?>"></div>
                        <div class="lightbox-desc" id="ldesc-<?php echo $wrapper_id; ?>"></div>
                    </div>
                </div>
            </div>
        </div>

        <script>
        (function() {
            var ITEMS = <?php echo $json_items; ?>;
            var wrapper = document.getElementById('<?php echo $wrapper_id; ?>');
            var grid = document.getElementById('grid-<?php echo $wrapper_id; ?>');
            var modal = document.getElementById('lm-<?php echo $wrapper_id; ?>');
            var mediaBox = document.getElementById('lbox-<?php echo $wrapper_id; ?>');
            var mTitle = document.getElementById('ltitle-<?php echo $wrapper_id; ?>');
            var mDesc = document.getElementById('ldesc-<?php echo $wrapper_id; ?>');
            var mCounter = document.getElementById('lc-<?php echo $wrapper_id; ?>');
            var mClose = document.getElementById('lclose-<?php echo $wrapper_id; ?>');
            var mPrev = document.getElementById('lprev-<?php echo $wrapper_id; ?>');
            var mNext = document.getElementById('lnext-<?php echo $wrapper_id; ?>');

            var activeIndex = 0;

            function render() {
                if (!grid || !ITEMS.length) return;
                grid.innerHTML = '';
                ITEMS.forEach(function(item, index) {
                    var card = document.createElement('div');
                    card.className = 'gallery-item';
                    card.setAttribute('data-index', index);

                    var mediaHTML = '';
                    if (item.type === 'video') {
                        var posterSrc = item.poster || '';
                        var mode = item.videoMode || 'hover';
                        var badge = '<div class="video-badge"><svg viewBox="0 0 24 24"><path d="M8 5v14l11-7z"/></svg><span>' + (mode === 'autoplay' ? 'Video Live' : 'Video') + '</span></div>';
                        if (mode === 'autoplay') {
                            mediaHTML = '<div class="media-wrapper"><video class="gallery-media" src="' + item.src + '" poster="' + posterSrc + '" autoplay loop muted playsinline></video>' + badge + '</div>';
                        } else {
                            mediaHTML = '<div class="media-wrapper"><img class="gallery-media" src="' + (posterSrc || item.src) + '" alt="" loading="lazy" /><video class="gallery-video-hover-el" src="' + item.src + '" loop muted playsinline></video>' + badge + '</div>';
                        }
                    } else {
                        mediaHTML = '<div class="media-wrapper"><img class="gallery-media" src="' + item.src + '" alt="" loading="lazy" /></div>';
                    }

                    var overlayHTML = '<div class="item-overlay">' + (item.title ? '<div class="item-title">' + item.title + '</div>' : '') + (item.description ? '<div class="item-desc">' + item.description + '</div>' : '') + '</div>';
                    card.innerHTML = mediaHTML + overlayHTML;

                    if (item.type === 'video' && item.videoMode === 'hover') {
                        var hvid = card.querySelector('.gallery-video-hover-el');
                        if (hvid) {
                            card.addEventListener('mouseenter', function(){ hvid.play().catch(function(){}); });
                            card.addEventListener('mouseleave', function(){ hvid.pause(); });
                        }
                    }

                    card.addEventListener('click', function(){ openLightbox(index); });
                    grid.appendChild(card);
                });

                if (mClose) mClose.addEventListener('click', closeLightbox);
                if (mPrev) mPrev.addEventListener('click', prevItem);
                if (mNext) mNext.addEventListener('click', nextItem);
                if (modal) modal.addEventListener('click', function(e){ if (e.target === modal) closeLightbox(); });
            }

            function openLightbox(index) {
                activeIndex = index;
                var item = ITEMS[activeIndex];
                if (!item) return;
                updateContent(item);
                modal.classList.add('active');
            }

            function updateContent(item) {
                if (!mediaBox) return;
                mediaBox.innerHTML = '';
                if (item.type === 'video') {
                    mediaBox.innerHTML = '<video src="' + item.src + '" controls autoplay playsinline></video>';
                } else {
                    mediaBox.innerHTML = '<img src="' + (item.fullSrc || item.src) + '" alt="" />';
                }
                if (mTitle) mTitle.textContent = item.title || '';
                if (mDesc) mDesc.textContent = item.description || '';
                if (mCounter) mCounter.textContent = String(activeIndex + 1).padStart(2, '0') + ' / ' + String(ITEMS.length).padStart(2, '0');
            }

            function closeLightbox() {
                if (modal) modal.classList.remove('active');
                setTimeout(function(){ if (mediaBox) mediaBox.innerHTML = ''; }, 400);
            }
            function prevItem() {
                activeIndex = (activeIndex - 1 + ITEMS.length) % ITEMS.length;
                updateContent(ITEMS[activeIndex]);
            }
            function nextItem() {
                activeIndex = (activeIndex + 1) % ITEMS.length;
                updateContent(ITEMS[activeIndex]);
            }

            // Exponer API para que el botón de swipe de Prontera SPA controle la Galería de Fotos
            window.pronteraNextSlide = function() {
                if (modal && modal.classList.contains('active')) {
                    nextItem();
                } else {
                    var scrollStep = window.innerHeight * 0.75;
                    var maxScroll = (document.documentElement.scrollHeight || document.body.scrollHeight) - window.innerHeight;
                    if (window.scrollY >= maxScroll - 30) {
                        window.scrollTo({ top: 0, behavior: 'smooth' });
                    } else {
                        window.scrollBy({ top: scrollStep, behavior: 'smooth' });
                    }
                }
                if (navigator.vibrate) {
                    try { navigator.vibrate(35); } catch(e){}
                }
            };

            window.pronteraPrevSlide = function() {
                if (modal && modal.classList.contains('active')) {
                    prevItem();
                } else {
                    window.scrollBy({ top: -window.innerHeight * 0.75, behavior: 'smooth' });
                }
                if (navigator.vibrate) {
                    try { navigator.vibrate(35); } catch(e){}
                }
            };

            // Soporte de gestos táctiles (Swipe horizontal hacia pestañas padre y vertical en lightbox)
            var touchStartX = 0;
            var touchStartY = 0;
            window.addEventListener('touchstart', function(e) {
                if (e.touches.length === 1) {
                    touchStartX = e.touches[0].clientX;
                    touchStartY = e.touches[0].clientY;
                }
            }, { passive: true });

            window.addEventListener('touchend', function(e) {
                if (e.changedTouches.length === 1) {
                    var diffX = e.changedTouches[0].clientX - touchStartX;
                    var diffY = touchStartY - e.changedTouches[0].clientY;

                    // Si modal lightbox está abierto, swipe horizontal cambia de foto
                    if (modal && modal.classList.contains('active')) {
                        if (Math.abs(diffX) > 40 && Math.abs(diffX) > Math.abs(diffY)) {
                            if (diffX < 0) nextItem();
                            else prevItem();
                        }
                        return;
                    }

                    // Swipe horizontal para navegar pestañas / swypes del catálogo padre
                    if (Math.abs(diffX) > 35 && Math.abs(diffX) > Math.abs(diffY) * 1.1) {
                        try {
                            var pWin = (window.parent && window.parent !== window) ? window.parent : window;
                            if (diffX < 0) {
                                var nextBtn = pWin.document.getElementById('cb-edge-next');
                                if (nextBtn) nextBtn.click();
                            } else {
                                var prevBtn = pWin.document.getElementById('cb-edge-prev');
                                if (prevBtn) prevBtn.click();
                            }
                        } catch(err){}
                    }
                }
            }, { passive: true });

            window.addEventListener('keydown', function(e) {
                if (!modal || !modal.classList.contains('active')) return;
                if (e.key === 'Escape') closeLightbox();
                if (e.key === 'ArrowLeft') prevItem();
                if (e.key === 'ArrowRight') nextItem();
            });

            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', render);
            } else {
                render();
            }
        })();
        </script>
        <?php
    }

    public static function render_admin_tab($opts) {
        $instances = self::get_instances();

        // Handle delete instance via GET
        if (!empty($_GET['action']) && $_GET['action'] === 'delete_pixelizado_instance' && !empty($_GET['instance']) && check_admin_referer('delete_px_inst_' . $_GET['instance'])) {
            $del_id = sanitize_key($_GET['instance']);
            if ($del_id !== 'default' && isset($instances[$del_id])) {
                unset($instances[$del_id]);
                $opts = Prontera_Plugin::get_spa_options();
                $opts['pixelizado_instances'] = $instances;
                update_option(Prontera_Plugin::SPA_OPT_KEY, $opts);
                echo '<script>window.location.href="admin.php?page=prontera-spa&tab=body&sub=paginas&page_mod=pixelizado";</script>';
                exit;
            }
        }

        // Handle create instance via GET
        if (!empty($_GET['action']) && $_GET['action'] === 'create_pixelizado_instance' && !empty($_GET['new_id']) && check_admin_referer('create_px_inst')) {
            $new_id = sanitize_key($_GET['new_id']);
            $new_title = sanitize_text_field($_GET['new_title'] ?? ('Galería ' . $new_id));
            if (!empty($new_id) && !isset($instances[$new_id])) {
                $base_cfg = $instances['default'] ?? reset($instances) ?: [];
                $instances[$new_id] = array_merge($base_cfg, [
                    'id'       => $new_id,
                    'title'    => $new_title,
                    'subtitle' => 'Colección Exclusiva',
                    'items'    => self::default_items(),
                ]);
                $opts = Prontera_Plugin::get_spa_options();
                $opts['pixelizado_instances'] = $instances;
                update_option(Prontera_Plugin::SPA_OPT_KEY, $opts);
                echo '<script>window.location.href="admin.php?page=prontera-spa&tab=body&sub=paginas&page_mod=pixelizado&instance=' . esc_js($new_id) . '";</script>';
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

        $active_inst = $instances[$active_id];
        $items = $active_inst['items'] ?? self::default_items();
        $p_title = $active_inst['title'] ?? 'Galería de Fotos & Videos';
        $p_subtitle = $active_inst['subtitle'] ?? 'Colección Exclusiva';
        $view_url = site_url('/' . self::QV_SLUG . ($active_id !== 'default' ? '?id=' . $active_id : ''));

        $p_layout    = $active_inst['layout'] ?? 'grid';
        $p_cols      = $active_inst['columns'] ?? '3';
        $p_aspect    = $active_inst['aspect_ratio'] ?? 'auto';
        $p_cwidth    = $active_inst['container_width'] ?? 'full';
        $p_tfont     = $active_inst['title_font'] ?? 'Montserrat, sans-serif';
        $p_tsize     = $active_inst['title_size'] ?? '28px';
        $p_bstyle    = $active_inst['btn_style'] ?? 'solid';
        $p_bbg       = $active_inst['btn_bg'] ?? '#00d4aa';
        $p_bcol      = $active_inst['btn_color'] ?? '#0b0c18';
        $p_bhbg      = $active_inst['btn_hover_bg'] ?? '#059669';
        $p_bhcol     = $active_inst['btn_hover_color'] ?? '#ffffff';
        $p_bradius   = $active_inst['btn_radius'] ?? '8px';
        ?>
        <style>
            .px-split-layout {
                display: grid;
                grid-template-columns: minmax(0, 1fr) minmax(0, 1.15fr);
                gap: 24px;
                align-items: start;
            }
            @media (max-width: 1280px) {
                .px-split-layout {
                    grid-template-columns: 1fr;
                }
                .px-sticky-preview {
                    position: static !important;
                    margin-top: 24px;
                }
            }
            .px-item-card {
                transition: transform 0.2s ease, box-shadow 0.2s ease, border-color 0.2s ease;
            }
            .px-item-card.dragging {
                opacity: 0.4;
                border: 2px dashed #2563eb !important;
                transform: scale(0.98);
            }
            .px-item-card.drag-over {
                border-top: 3px solid #2563eb !important;
                box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1);
            }
        </style>

        <div class="card">
            <!-- Header bar -->
            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px; margin-bottom:18px; border-bottom:1px solid var(--pn-border); padding-bottom:14px;">
                <div>
                    <h2 style="margin:0; color:var(--pn-text); font-size:16px; font-weight:500; display:flex; align-items:center; gap:8px;">
                        <?php echo Prontera_Admin_UI::icon('image', 16); ?> Pixelizado — Galerías de fotos y videos
                    </h2>
                    <p style="margin:4px 0 0 0; color:var(--pn-text-2); font-size:12.5px;">
                        Ruta virtual activa: <span class="pn-code-pill"><?php echo esc_html('/prontera_fotos' . ($active_id !== 'default' ? '?id=' . $active_id : '')); ?></span>
                    </p>
                </div>
                <div style="display:flex; align-items:center; gap:8px;">
                    <a href="admin.php?page=prontera-spa&tab=header&sub=menus" class="pn-btn" title="Activar, ocultar o reordenar en el menú">
                        <?php echo Prontera_Admin_UI::icon('menu', 14); ?> Visibilidad en menú
                    </a>
                    <a href="<?php echo esc_url($view_url); ?>" target="_blank" class="pn-btn">
                        <?php echo Prontera_Admin_UI::icon('external-link', 14); ?> Ver galería en vivo
                    </a>
                </div>
            </div>

            <!-- Instance Tab Navigator -->
            <div style="background:var(--pn-bg-page); padding:12px 14px; border-radius:10px; border:1px solid var(--pn-border); margin-bottom:20px;">
                <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px;">
                    <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                        <span style="font-size:12px; font-weight:500; color:var(--pn-text-3); margin-right:4px;">Galerías:</span>
                        <?php foreach ($instances as $inst_key => $inst_data): 
                            $is_act = ($active_id === $inst_key);
                            $cnt = count($inst_data['items'] ?? []);
                        ?>
                            <a href="admin.php?page=prontera-spa&tab=body&sub=paginas&page_mod=pixelizado&instance=<?php echo esc_attr($inst_key); ?>" class="pn-subtab<?php echo $is_act ? ' is-active' : ''; ?>" style="border:1px solid <?php echo $is_act ? 'var(--pn-border-strong)' : 'var(--pn-border)'; ?>;">
                                <span><?php echo esc_html($inst_data['title'] ?? $inst_key); ?></span>
                                <span class="pn-subtab-meta"><?php echo $cnt; ?></span>
                            </a>
                        <?php endforeach; ?>
                    </div>

                    <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                        <button type="button" onclick="pxCreateNewInstance()" class="pn-btn pn-btn--primary">Nueva galería</button>
                        <button type="button" onclick="pxCopyShortcode('<?php echo esc_js($active_id); ?>')" class="pn-btn">
                            <?php echo Prontera_Admin_UI::icon('copy', 13); ?> <code>[prontera_fotos<?php echo $active_id !== 'default' ? ' id="' . esc_html($active_id) . '"' : ''; ?>]</code>
                        </button>
                        <?php if ($active_id !== 'default'): ?>
                            <button type="button" onclick="pxDeleteCurrentInstance('<?php echo esc_js($active_id); ?>')" class="pn-btn pn-btn--danger">
                                <?php echo Prontera_Admin_UI::icon('trash', 13); ?> Eliminar
                            </button>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <script>
            function pxCreateNewInstance() {
                var slug = prompt("Ingresá el identificador único (Slug/ID) para la nueva galería:\n(ej: catalogo2, bodas_civiles, etc.)");
                if (!slug) return;
                slug = slug.toLowerCase().replace(/[^a-z0-9_-]/g, '');
                if (!slug) { alert('Identificador no válido.'); return; }
                var title = prompt("Ingresá el Título Principal de la nueva galería:", "Galería " + slug);
                if (title === null) return;
                var nonce = "<?php echo wp_create_nonce('create_px_inst'); ?>";
                window.location.href = 'admin.php?page=prontera-spa&tab=body&sub=paginas&page_mod=pixelizado&action=create_pixelizado_instance&new_id=' + encodeURIComponent(slug) + '&new_title=' + encodeURIComponent(title) + '&_wpnonce=' + nonce;
            }

            function pxDeleteCurrentInstance(instId) {
                if (confirm('¿Eliminar la galería "' + instId + '"? Esta acción no se puede deshacer.')) {
                    var nonce = "<?php echo wp_create_nonce('delete_px_inst_'); ?>" + instId;
                    window.location.href = 'admin.php?page=prontera-spa&tab=body&sub=paginas&page_mod=pixelizado&action=delete_pixelizado_instance&instance=' + encodeURIComponent(instId) + '&_wpnonce=' + nonce;
                }
            }

            function pxCopyShortcode(instId) {
                var sc = '[prontera_fotos' + (instId !== 'default' ? ' id="' + instId + '"' : '') + ']';
                if (navigator.clipboard) {
                    navigator.clipboard.writeText(sc).then(function() {
                        alert('Shortcode copiado al portapapeles: ' + sc);
                    });
                } else {
                    prompt('Copiá tu shortcode:', sc);
                }
            }
            </script>

            <form method="post" action="options.php" id="px-admin-form">
                <?php settings_fields(Prontera_Plugin::SPA_OPT_GROUP); ?>
                <input type="hidden" name="prontera_spa_options[tab_context]" value="pixelizado">
                <input type="hidden" name="prontera_spa_options[active_pixelizado_instance]" value="<?php echo esc_attr($active_id); ?>">
                <input type="hidden" name="prontera_spa_options[pixelizado_instances][<?php echo esc_attr($active_id); ?>][id]" value="<?php echo esc_attr($active_id); ?>">

                <!-- SPLIT VIEW CONTAINER (CONTROLS LEFT | STICKY LIVE PREVIEW RIGHT) -->
                <div class="px-split-layout">
                    <!-- LEFT COLUMN: CONTROLS & CARDS LIST -->
                    <div>
                        <!-- General & Header Titles -->
                        <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap:16px; margin-bottom:20px; background:#1f2937; padding:18px; border-radius:8px; border:1px solid #374151;">
                            <div>
                                <label style="display:block; font-size:11px; font-weight:700; color:#e5e7eb; text-transform:uppercase; margin-bottom:6px;">Título Principal de la Galería</label>
                                <input type="text" id="px-title-input-global" name="prontera_spa_options[pixelizado_instances][<?php echo esc_attr($active_id); ?>][title]" value="<?php echo esc_attr($p_title); ?>" placeholder="ej: Galería Civiles" style="width:100%; background:#111827; border:1px solid #374151; color:#f3f4f6; padding:8px 12px; border-radius:6px; font-size:14px; font-weight:700;">
                            </div>
                            <div>
                                <label style="display:block; font-size:11px; font-weight:700; color:#e5e7eb; text-transform:uppercase; margin-bottom:6px;">Subtítulo / Bajada Top</label>
                                <input type="text" id="px-subtitle-input-global" name="prontera_spa_options[pixelizado_instances][<?php echo esc_attr($active_id); ?>][subtitle]" value="<?php echo esc_attr($p_subtitle); ?>" placeholder="ej: Pixel Produxiones" style="width:100%; background:#111827; border:1px solid #374151; color:#f3f4f6; padding:8px 12px; border-radius:6px; font-size:14px;">
                            </div>
                            <div style="grid-column: 1 / -1; display:flex; align-items:center; gap:8px; padding-top:4px;">
                                <label style="display:flex; align-items:center; gap:8px; font-size:13px; font-weight:600; color:#e5e7eb; cursor:pointer; background:#111827; border:1px solid #374151; padding:8px 14px; border-radius:6px; width:100%;">
                                    <input type="checkbox" id="px-hidetitle-checkbox" name="prontera_spa_options[pixelizado_instances][<?php echo esc_attr($active_id); ?>][hide_title]" value="1" <?php checked(!empty($active_inst['hide_title'])); ?>>
                                    👁Ocultar Título y Subtítulo en Frontend
                                </label>
                            </div>
                        </div>

                        <!-- Advanced Layout, Columns & Container Width -->
                        <div class="pn-card">
                            <h4 class="pn-card-title" style="margin-bottom:14px;">Disposición, columnas y ancho del contenedor</h4>
                            <div style="display:flex; flex-direction:column; gap:14px;">
                                <?php
                                echo Prontera_Admin_UI::render_visual_select([
                                    'name'  => 'prontera_spa_options[pixelizado_instances][' . esc_attr($active_id) . '][layout]',
                                    'id'    => 'px-layout-select',
                                    'value' => $p_layout,
                                    'cols'  => 3,
                                    'label' => 'Modo de disposición',
                                    'options' => [
                                        'grid'     => ['title' => 'Grilla uniforme', 'sub' => 'Filas regulares', 'preview' => '<div class="pn-wf-grid" style="grid-template-columns:repeat(3,1fr);grid-template-rows:1fr 1fr;"><div class="pn-wf-cell"></div><div class="pn-wf-cell"></div><div class="pn-wf-cell"></div><div class="pn-wf-cell"></div><div class="pn-wf-cell"></div><div class="pn-wf-cell"></div></div>'],
                                        'masonry'  => ['title' => 'Masonry orgánico', 'sub' => 'Alturas variables', 'preview' => '<div style="display:flex;gap:3px;width:68px;height:36px;"><div style="flex:1;display:flex;flex-direction:column;gap:3px;"><div class="pn-wf-cell" style="height:20px;"></div><div class="pn-wf-cell" style="flex:1;"></div></div><div style="flex:1;display:flex;flex-direction:column;gap:3px;"><div class="pn-wf-cell" style="height:12px;"></div><div class="pn-wf-cell" style="flex:1;"></div></div><div style="flex:1;display:flex;flex-direction:column;gap:3px;"><div class="pn-wf-cell" style="height:24px;"></div><div class="pn-wf-cell" style="flex:1;"></div></div></div>'],
                                        'scroll_x' => ['title' => 'Carrusel horizontal', 'sub' => 'Desplazamiento lateral', 'preview' => '<div style="display:flex;gap:3px;width:76px;height:30px;overflow:hidden;"><div class="pn-wf-cell" style="width:26px;flex-shrink:0;"></div><div class="pn-wf-cell" style="width:26px;flex-shrink:0;"></div><div class="pn-wf-cell" style="width:26px;flex-shrink:0;opacity:0.5;"></div></div>'],
                                    ],
                                ]);
                                echo Prontera_Admin_UI::render_visual_select([
                                    'name'  => 'prontera_spa_options[pixelizado_instances][' . esc_attr($active_id) . '][columns]',
                                    'id'    => 'px-cols-select',
                                    'value' => $p_cols,
                                    'cols'  => 4,
                                    'label' => 'Columnas',
                                    'options' => [
                                        '2' => ['title' => '2 columnas', 'preview' => '<div class="pn-wf-grid" style="grid-template-columns:repeat(2,1fr);"><div class="pn-wf-cell"></div><div class="pn-wf-cell"></div></div>'],
                                        '3' => ['title' => '3 columnas', 'preview' => '<div class="pn-wf-grid" style="grid-template-columns:repeat(3,1fr);"><div class="pn-wf-cell"></div><div class="pn-wf-cell"></div><div class="pn-wf-cell"></div></div>'],
                                        '4' => ['title' => '4 columnas', 'preview' => '<div class="pn-wf-grid" style="grid-template-columns:repeat(4,1fr);"><div class="pn-wf-cell"></div><div class="pn-wf-cell"></div><div class="pn-wf-cell"></div><div class="pn-wf-cell"></div></div>'],
                                        '5' => ['title' => '5 columnas', 'preview' => '<div class="pn-wf-grid" style="grid-template-columns:repeat(5,1fr);"><div class="pn-wf-cell"></div><div class="pn-wf-cell"></div><div class="pn-wf-cell"></div><div class="pn-wf-cell"></div><div class="pn-wf-cell"></div></div>'],
                                    ],
                                ]);
                                echo Prontera_Admin_UI::render_visual_select([
                                    'name'  => 'prontera_spa_options[pixelizado_instances][' . esc_attr($active_id) . '][aspect_ratio]',
                                    'id'    => 'px-aspect-select',
                                    'value' => $p_aspect,
                                    'cols'  => 5,
                                    'label' => 'Proporción de aspecto',
                                    'options' => [
                                        'auto' => ['title' => 'Original', 'preview' => '<div class="pn-wf-ratio" style="width:36px;height:30px;border-style:dashed;">Auto</div>'],
                                        '1-1'  => ['title' => '1:1', 'preview' => '<div class="pn-wf-ratio" style="width:32px;height:32px;">1:1</div>'],
                                        '4-3'  => ['title' => '4:3', 'preview' => '<div class="pn-wf-ratio" style="width:38px;height:29px;">4:3</div>'],
                                        '16-9' => ['title' => '16:9', 'preview' => '<div class="pn-wf-ratio" style="width:46px;height:26px;">16:9</div>'],
                                        '9-16' => ['title' => '9:16', 'preview' => '<div class="pn-wf-ratio" style="width:22px;height:38px;">9:16</div>'],
                                    ],
                                ]);
                                echo Prontera_Admin_UI::render_visual_select([
                                    'name'  => 'prontera_spa_options[pixelizado_instances][' . esc_attr($active_id) . '][container_width]',
                                    'id'    => 'px-cwidth-select',
                                    'value' => $p_cwidth,
                                    'cols'  => 3,
                                    'label' => 'Ancho del contenedor',
                                    'options' => [
                                        'full'        => ['title' => '100% Completo', 'preview' => '<div style="width:72px;height:26px;border:1px solid rgba(237,237,237,0.14);border-radius:4px;padding:2px;"><div class="pn-wf-cell" style="width:100%;height:100%;"></div></div>'],
                                        'boxed_large' => ['title' => 'Máximo 1400px', 'preview' => '<div style="width:72px;height:26px;border:1px solid rgba(237,237,237,0.14);border-radius:4px;padding:2px 8px;"><div class="pn-wf-cell" style="width:100%;height:100%;"></div></div>'],
                                        'boxed'       => ['title' => 'Contenido 1200px', 'preview' => '<div style="width:72px;height:26px;border:1px solid rgba(237,237,237,0.14);border-radius:4px;padding:2px 14px;"><div class="pn-wf-cell" style="width:100%;height:100%;"></div></div>'],
                                    ],
                                ]);
                                ?>
                            </div>
                        </div>

                        <!-- Advanced Typography & Color Pickers -->
                        <div style="background:#1f2937; padding:18px; border-radius:8px; border:1px solid #374151; margin-bottom:24px;">
                            <h4 style="margin:0 0 14px 0; color:#f3f4f6; font-size:14px; text-transform:uppercase; font-weight:700; display:flex; align-items:center; gap:8px;">
                                🔤 Tipografía y Estilos de Botones / Badges
                            </h4>
                            <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap:14px;">
                                <div>
                                    <label style="display:block; font-size:11px; font-weight:700; color:#94a3b8; text-transform:uppercase; margin-bottom:4px;">Familia Tipográfica del Título</label>
                                    <input type="text" id="px-tfont-input" name="prontera_spa_options[pixelizado_instances][<?php echo esc_attr($active_id); ?>][title_font]" value="<?php echo esc_attr($p_tfont); ?>" placeholder="'Montserrat', sans-serif" style="width:100%; background:#111827; border:1px solid #374151; color:#f3f4f6; padding:8px 12px; border-radius:6px; font-size:13px;">
                                </div>
                                <div>
                                    <label style="display:block; font-size:11px; font-weight:700; color:#94a3b8; text-transform:uppercase; margin-bottom:4px;">Tamaño de Fuente del Título</label>
                                    <input type="text" id="px-tsize-input" name="prontera_spa_options[pixelizado_instances][<?php echo esc_attr($active_id); ?>][title_size]" value="<?php echo esc_attr($p_tsize); ?>" placeholder="28px" style="width:100%; background:#111827; border:1px solid #374151; color:#f3f4f6; padding:8px 12px; border-radius:6px; font-size:13px;">
                                </div>
                                <div>
                                    <label style="display:block; font-size:11px; font-weight:700; color:#94a3b8; text-transform:uppercase; margin-bottom:4px;">Color Principal / Acento</label>
                                    <input type="color" id="px-bbg-input" name="prontera_spa_options[pixelizado_instances][<?php echo esc_attr($active_id); ?>][btn_bg]" value="<?php echo esc_attr($p_bbg); ?>" style="width:100%; height:38px; background:#111827; border:1px solid #374151; border-radius:6px; cursor:pointer;">
                                </div>
                                <div>
                                    <label style="display:block; font-size:11px; font-weight:700; color:#94a3b8; text-transform:uppercase; margin-bottom:4px;">Color Hover Acento</label>
                                    <input type="color" id="px-bhbg-input" name="prontera_spa_options[pixelizado_instances][<?php echo esc_attr($active_id); ?>][btn_hover_bg]" value="<?php echo esc_attr($p_bhbg); ?>" style="width:100%; height:38px; background:#111827; border:1px solid #374151; border-radius:6px; cursor:pointer;">
                                </div>
                                <div>
                                    <label style="display:block; font-size:11px; font-weight:700; color:#94a3b8; text-transform:uppercase; margin-bottom:4px;">Borde Redondeado Cards</label>
                                    <input type="text" id="px-bradius-input" name="prontera_spa_options[pixelizado_instances][<?php echo esc_attr($active_id); ?>][btn_radius]" value="<?php echo esc_attr($p_bradius); ?>" placeholder="12px" style="width:100%; background:#111827; border:1px solid #374151; color:#f3f4f6; padding:8px 12px; border-radius:6px; font-size:13px;">
                                </div>
                            </div>
                        </div>

                        <!-- Section Header + Quick Add / Batch buttons -->
                        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:16px; flex-wrap:wrap; gap:12px;">
                            <h3 style="margin:0; color:#f3f4f6; font-size:18px; display:flex; align-items:center; gap:8px;">
                                📸 Galería de Fotos y Videos
                            </h3>
                            <div style="display:flex; align-items:center; gap:10px;">
                                <button type="button" class="px-quick-add-btn" style="background:#111827; color:#d1d5db; border:1px solid #374151; border-radius:6px; padding:8px 16px; font-weight:600; font-size:12px; cursor:pointer;">➕ Agregar Ítem</button>
                                <button type="button" class="px-quick-batch-btn" style="background:#2563eb; color:#fff; border:1px solid #2563eb; border-radius:6px; padding:8px 16px; font-weight:600; font-size:12px; cursor:pointer;">📸 Medios WP (Múltiples)</button>
                            </div>
                        </div>

                        <!-- Item Cards List Container with Drag and Drop -->
                        <div id="px-items-list" style="display:flex; flex-direction:column; gap:16px;">
                            <?php foreach ($items as $idx => $item): ?>
                            <div class="px-item-card" draggable="true" style="background:#111827; border:1px solid #374151; border-radius:8px; padding:18px; position:relative; cursor:move;">
                                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:14px; border-bottom:1px solid #374151; padding-bottom:10px;">
                                    <div style="display:flex; align-items:center; gap:10px;">
                                        <span class="drag-handle" style="cursor:grab; font-size:18px; color:#9ca3af; user-select:none;" title="Arrastrar para reordenar">⣿</span>
                                        <div class="px-thumb-box" style="width:42px; height:42px; border-radius:6px; background:#1f2937; border:1px solid #374151; overflow:hidden; display:flex; align-items:center; justify-content:center; flex-shrink:0;">
                                            <?php if (!empty($item['src'])): ?>
                                                <img src="<?php echo esc_url($item['src']); ?>" class="px-thumb-img" style="width:100%; height:100%; object-fit:cover;">
                                            <?php else: ?>
                                                <span class="px-thumb-ph" style="font-size:18px;"></span>
                                            <?php endif; ?>
                                        </div>
                                        <strong style="color:#f3f4f6; font-size:14px;">Ítem #<span class="px-item-index"><?php echo $idx + 1; ?></span></strong>
                                    </div>
                                    <div style="display:flex; align-items:center; gap:8px;">
                                        <div style="display:flex; background:#1f2937; border:1px solid #374151; border-radius:6px; overflow:hidden;">
                                            <button type="button" class="px-move-up" title="Subir ítem" style="background:transparent; color:#9ca3af; border:none; border-right:1px solid #374151; padding:6px 10px; cursor:pointer; font-size:13px; font-weight:600;">⬆</button>
                                            <button type="button" class="px-move-down" title="Bajar ítem" style="background:transparent; color:#9ca3af; border:none; padding:6px 10px; cursor:pointer; font-size:13px; font-weight:600;">⬇</button>
                                        </div>
                                        <label style="display:flex; align-items:center; gap:6px; font-size:12px; color:#d1d5db; cursor:pointer; background:#1f2937; border:1px solid #374151; border-radius:6px; padding:5px 10px;">
                                            <input type="checkbox" class="px-active-check" name="prontera_spa_options[pixelizado_instances][<?php echo esc_attr($active_id); ?>][items][<?php echo $idx; ?>][active]" value="1" <?php checked(!isset($item['active']) || !empty($item['active'])); ?>> Activo
                                        </label>
                                        <button type="button" class="px-delete-item" title="Remover ítem rápidamente" style="background:#dc2626; color:#fff; border:1px solid #dc2626; border-radius:6px; padding:6px 12px; font-size:12px; font-weight:600; cursor:pointer; display:inline-flex; align-items:center; gap:4px;">🗑Remover</button>
                                    </div>
                                </div>

                                <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap:14px;">
                                    <div>
                                        <label style="display:block; font-size:11px; font-weight:700; color:#94a3b8; text-transform:uppercase; margin-bottom:4px;">Tipo de Media</label>
                                        <select name="prontera_spa_options[pixelizado_instances][<?php echo esc_attr($active_id); ?>][items][<?php echo $idx; ?>][type]" class="px-type-select" style="width:100%; background:#111827; border:1px solid #374151; color:#f3f4f6; padding:8px 12px; border-radius:6px; font-size:13px;">
                                            <option value="image" <?php selected(($item['type'] ?? 'image') === 'image'); ?>>Imagen / Foto</option>
                                            <option value="video" <?php selected(($item['type'] ?? '') === 'video'); ?>>🎬 Video (.mp4 / .webm)</option>
                                        </select>
                                    </div>

                                    <div>
                                        <label style="display:block; font-size:11px; font-weight:700; color:#94a3b8; text-transform:uppercase; margin-bottom:4px;">Modo de Video (Si aplica)</label>
                                        <select name="prontera_spa_options[pixelizado_instances][<?php echo esc_attr($active_id); ?>][items][<?php echo $idx; ?>][videoMode]" class="px-videomode-select" style="width:100%; background:#111827; border:1px solid #374151; color:#f3f4f6; padding:8px 12px; border-radius:6px; font-size:13px;">
                                            <option value="hover" <?php selected(($item['videoMode'] ?? 'hover') === 'hover'); ?>>🖱Play en Hover (Cursor)</option>
                                            <option value="autoplay" <?php selected(($item['videoMode'] ?? '') === 'autoplay'); ?>>▶Autoplay / Reproducción Continua</option>
                                        </select>
                                    </div>

                                    <div>
                                        <label style="display:block; font-size:11px; font-weight:700; color:#94a3b8; text-transform:uppercase; margin-bottom:4px;">Título de la Foto / Video</label>
                                        <input type="text" class="px-title-input" name="prontera_spa_options[pixelizado_instances][<?php echo esc_attr($active_id); ?>][items][<?php echo $idx; ?>][title]" value="<?php echo esc_attr($item['title'] ?? ''); ?>" placeholder="ej: Anita & Facu" style="width:100%; background:#111827; border:1px solid #374151; color:#f3f4f6; padding:8px 12px; border-radius:6px; font-size:13px;">
                                    </div>

                                    <div>
                                        <label style="display:block; font-size:11px; font-weight:700; color:#94a3b8; text-transform:uppercase; margin-bottom:4px;">Descripción / Categoría</label>
                                        <input type="text" class="px-desc-input" name="prontera_spa_options[pixelizado_instances][<?php echo esc_attr($active_id); ?>][items][<?php echo $idx; ?>][description]" value="<?php echo esc_attr($item['description'] ?? ''); ?>" placeholder="ej: Registro de Bodas Civiles" style="width:100%; background:#111827; border:1px solid #374151; color:#f3f4f6; padding:8px 12px; border-radius:6px; font-size:13px;">
                                    </div>

                                    <div style="grid-column: span 2;">
                                        <label style="display:block; font-size:11px; font-weight:700; color:#94a3b8; text-transform:uppercase; margin-bottom:4px;">URL Imagen / Video Principal (src)</label>
                                        <div style="display:flex; gap:8px;">
                                            <input type="text" class="px-src-input" name="prontera_spa_options[pixelizado_instances][<?php echo esc_attr($active_id); ?>][items][<?php echo $idx; ?>][src]" value="<?php echo esc_attr($item['src'] ?? ''); ?>" placeholder="https://..." style="flex:1; background:#111827; border:1px solid #374151; color:#f3f4f6; padding:8px 12px; border-radius:6px; font-size:13px;">
                                            <button type="button" class="px-pick-media-single" style="background:#1f2937; color:#d1d5db; border:1px solid #374151; border-radius:6px; padding:6px 12px; font-size:12px; font-weight:600; cursor:pointer; flex-shrink:0;">Medios</button>
                                        </div>
                                    </div>

                                    <div style="grid-column: span 2;">
                                        <label style="display:block; font-size:11px; font-weight:700; color:#94a3b8; text-transform:uppercase; margin-bottom:4px;">URL Alta Res. (fullSrc) / Poster Video</label>
                                        <div style="display:flex; gap:8px;">
                                            <input type="text" class="px-fullsrc-input" name="prontera_spa_options[pixelizado_instances][<?php echo esc_attr($active_id); ?>][items][<?php echo $idx; ?>][fullSrc]" value="<?php echo esc_attr($item['fullSrc'] ?? $item['poster'] ?? ''); ?>" placeholder="https://..." style="flex:1; background:#111827; border:1px solid #374151; color:#f3f4f6; padding:8px 12px; border-radius:6px; font-size:13px;">
                                            <button type="button" class="px-pick-media-fullsrc" style="background:#1f2937; color:#d1d5db; border:1px solid #374151; border-radius:6px; padding:6px 12px; font-size:12px; font-weight:600; cursor:pointer; flex-shrink:0;">Medios</button>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        </div>

                        <div style="margin-top:20px; display:flex; flex-wrap:wrap; gap:12px; align-items:center;">
                            <button type="button" id="px-add-item" style="background:#1f2937; color:#d1d5db; border:1px dashed #4b5563; border-radius:6px; padding:10px 20px; font-weight:600; font-size:13px; cursor:pointer;">
                                ➕ Agregar Ítem Vacío
                            </button>
                            <button type="button" id="px-batch-media" style="background:#2563eb; color:#fff; border:1px solid #2563eb; border-radius:6px; padding:10px 20px; font-weight:600; font-size:13px; cursor:pointer; display:inline-flex; align-items:center; gap:6px;">
                                📸 Elegir / Cargar Múltiples de Galería de Medios
                            </button>
                        </div>
                    </div>

                    <!-- RIGHT COLUMN: INTERACTIVE STICKY LIVE PREVIEW -->
                    <div class="px-sticky-preview" style="position:sticky; top:32px;">
                        <div style="background:#1f2937; border:1px solid #374151; border-radius:8px; padding:20px; box-shadow:0 4px 6px -1px rgba(0,0,0,0.1);">
                            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:16px; border-bottom:1px solid #374151; padding-bottom:12px;">
                                <h3 style="margin:0; color:#f3f4f6; font-size:15px; font-weight:700; display:flex; align-items:center; gap:8px;">
                                    <span>👁</span> Previsualización en Vivo (Live Canvas)
                                </h3>
                                <span style="background:#374151; color:#93c5fd; font-size:11px; padding:3px 10px; border-radius:6px; font-weight:600; letter-spacing:0.5px;">EDICIÓN Y PREVIEW EN TIEMPO REAL</span>
                            </div>

                            <div id="px-live-preview-box" style="border-radius:6px; overflow:hidden; background:#111827; border:1px solid #374151; min-height:420px; max-height:80vh; overflow-y:auto; padding:20px 10px;">
                                <!-- Dynamically generated live gallery preview -->
                            </div>
                        </div>
                    </div>
                </div>
            </form>
        </div>

        <script>
        (function() {
            var form = document.getElementById('px-admin-form');
            var container = document.getElementById('px-items-list');
            var previewBox = document.getElementById('px-live-preview-box');
            var addBtn = document.getElementById('px-add-item');
            var batchMediaBtn = document.getElementById('px-batch-media');
            var activeInstId = "<?php echo esc_js($active_id); ?>";
            if (!container || !previewBox) return;

            function getFormValues() {
                var title = (document.getElementById('px-title-input-global') || {}).value || 'Galería de Fotos & Videos';
                var subtitle = (document.getElementById('px-subtitle-input-global') || {}).value || 'Colección Exclusiva';
                var hideTitle = (document.getElementById('px-hidetitle-checkbox') || {}).checked || false;
                var layout = (document.getElementById('px-layout-select') || {}).value || 'grid';
                var cols = (document.getElementById('px-cols-select') || {}).value || '3';
                var aspect = (document.getElementById('px-aspect-select') || {}).value || 'auto';
                var cwidth = (document.getElementById('px-cwidth-select') || {}).value || 'full';
                var font = (document.getElementById('px-tfont-input') || {}).value || 'Montserrat, sans-serif';
                var tsize = (document.getElementById('px-tsize-input') || {}).value || '28px';
                var bbg = (document.getElementById('px-bbg-input') || {}).value || '#00d4aa';
                var bhbg = (document.getElementById('px-bhbg-input') || {}).value || '#059669';
                var radius = (document.getElementById('px-bradius-input') || {}).value || '12px';

                var cards = container.querySelectorAll('.px-item-card');
                var items = [];
                cards.forEach(function(card, rawIdx) {
                    var actInp = card.querySelector('.px-active-check');
                    var typeInp = card.querySelector('.px-type-select');
                    var modeInp = card.querySelector('.px-videomode-select');
                    var titleInp = card.querySelector('.px-title-input');
                    var descInp = card.querySelector('.px-desc-input');
                    var srcInp = card.querySelector('.px-src-input');
                    var fullInp = card.querySelector('.px-fullsrc-input');

                    items.push({
                        rawIndex: rawIdx,
                        active: actInp ? actInp.checked : true,
                        type: typeInp ? typeInp.value : 'image',
                        videoMode: modeInp ? modeInp.value : 'hover',
                        title: titleInp ? titleInp.value : '',
                        description: descInp ? descInp.value : '',
                        src: srcInp ? srcInp.value : '',
                        fullSrc: fullInp ? fullInp.value : (srcInp ? srcInp.value : '')
                    });
                });

                return {
                    title: title, subtitle: subtitle, hide_title: hideTitle, layout: layout, columns: cols,
                    aspect_ratio: aspect, container_width: cwidth, title_font: font,
                    title_size: tsize, btn_bg: bbg, btn_hover_bg: bhbg, btn_radius: radius,
                    items: items
                };
            }

            function updateLivePreview() {
                var activeEl = document.activeElement;
                if (activeEl && (activeEl.isContentEditable || activeEl.closest('[contenteditable="true"]'))) {
                    return; // Preserve user focus & cursor while typing in canvas
                }

                var data = getFormValues();
                var activeItems = data.items.filter(function(it) { return it.active; });

                var maxW = '100%';
                var widthLabel = 'Edge-to-Edge 100%';
                if (data.container_width === 'boxed_large') { maxW = '1400px'; widthLabel = 'Boxed 1400px'; }
                else if (data.container_width === 'boxed') { maxW = '1200px'; widthLabel = 'Boxed 1200px'; }

                var aspectCss = '';
                var aspectLabel = 'Libre / Original';
                if (data.aspect_ratio === '1-1') { aspectCss = 'aspect-ratio: 1 / 1; object-fit: cover; height: 100%;'; aspectLabel = '1:1 Cuadrado'; }
                else if (data.aspect_ratio === '4-3') { aspectCss = 'aspect-ratio: 4 / 3; object-fit: cover; height: 100%;'; aspectLabel = '4:3 Fotografía'; }
                else if (data.aspect_ratio === '16-9') { aspectCss = 'aspect-ratio: 16 / 9; object-fit: cover; height: 100%;'; aspectLabel = '16:9 Cinema'; }
                else if (data.aspect_ratio === '9-16') { aspectCss = 'aspect-ratio: 9 / 16; object-fit: cover; height: 100%;'; aspectLabel = '9:16 Vertical'; }

                var gridStyle = '';
                var layoutLabel = 'Grid (' + data.columns + ' cols)';
                if (data.layout === 'masonry') {
                    gridStyle = 'column-count: ' + data.columns + '; column-gap: 16px;';
                    layoutLabel = 'Masonry (' + data.columns + ' cols)';
                } else if (data.layout === 'scroll_x') {
                    gridStyle = 'display: flex; overflow-x: auto; gap: 16px; padding-bottom: 12px; scroll-snap-type: x mandatory;';
                    layoutLabel = 'Scroll Horizontal';
                } else {
                    gridStyle = 'display: grid; grid-template-columns: repeat(' + data.columns + ', 1fr); gap: 16px;';
                }

                var headerHTML = data.hide_title ? '' : `
                    <div class="px-pv-header">
                        <div class="px-pv-subtitle px-pv-editable" contenteditable="true" data-pv-edit="global-subtitle" title="✏Hacé clic para editar el subtítulo in situ">${escapeHTML(data.subtitle || 'Subtítulo...')}</div>
                        <h2 class="px-pv-title px-pv-editable" contenteditable="true" data-pv-edit="global-title" title="✏Hacé clic para editar el título principal in situ">${escapeHTML(data.title || 'Título de galería...')}</h2>
                    </div>
                `;

                var html = `
                    <style>
                        .px-pv-wrapper {
                            --px-accent: ${data.btn_bg};
                            --px-font-heading: ${data.title_font};
                            --px-radius: ${data.btn_radius};
                            background: #0d0d0f;
                            color: #ffffff;
                            font-family: var(--px-font-heading);
                            padding: 16px 10px;
                        }
                        .px-pv-format-badge {
                            background: #111827; border: 1px solid #374151; border-radius: 6px;
                            padding: 6px 12px; margin-bottom: 16px; font-size: 11px; font-weight: 600; color: #9ca3af;
                            display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px;
                        }
                        .px-pv-header { text-align: center; margin-bottom: 24px; }
                        .px-pv-subtitle { font-size: 0.8rem; color: var(--px-accent); text-transform: uppercase; letter-spacing: 2px; font-weight: 600; margin-bottom:4px; display:inline-block; }
                        .px-pv-title { font-size: ${data.title_size}; font-weight: 700; color: #fff; margin:0; display:inline-block; }
                        .px-pv-editable {
                            outline: 1px dashed rgba(59, 130, 246, 0.4);
                            border-radius: 4px;
                            padding: 2px 6px;
                            transition: outline-color 0.2s, background 0.2s;
                            cursor: text;
                        }
                        .px-pv-editable:hover, .px-pv-editable:focus {
                            outline: 2px solid #2563eb !important;
                            background: rgba(37, 99, 235, 0.1);
                            box-shadow: none;
                        }
                        .px-pv-grid { max-width: ${maxW}; margin: 0 auto; ${gridStyle} }
                        .px-pv-item {
                            position: relative; border-radius: var(--px-radius); overflow: hidden; background: #1f2937;
                            box-shadow: 0 1px 3px rgba(0,0,0,0.2); transition: transform 0.2s ease, border-color 0.2s ease, box-shadow 0.2s ease;
                            margin-bottom: ${data.layout === 'masonry' ? '16px' : '0'};
                            cursor: grab; user-select: none;
                            ${data.layout === 'scroll_x' ? 'flex: 0 0 240px; scroll-snap-align: start;' : ''}
                        }
                        .px-pv-item:hover { transform: translateY(-2px); box-shadow: 0 4px 6px -1px rgba(0,0,0,0.3); }
                        .px-pv-item.pv-dragging { opacity: 0.3; transform: scale(0.95); border: 2px dashed #2563eb !important; }
                        .px-pv-item.pv-drag-over { border-top: 3px solid #2563eb !important; box-shadow: none; }
                        .px-pv-drag-tag {
                            position: absolute; top: 10px; left: 10px; padding: 4px 8px; border-radius: 4px;
                            background: #2563eb; color: #ffffff; font-size: 0.65rem; font-weight: 700;
                            z-index: 4; cursor: grab; display: flex; align-items: center; gap: 4px; box-shadow: 0 1px 2px rgba(0,0,0,0.2);
                        }
                        .px-pv-media { width: 100%; display: block; object-fit: cover; ${aspectCss} }
                        .px-pv-overlay {
                            position: absolute; inset: 0; background: linear-gradient(to top, rgba(17,24,39,0.95) 0%, rgba(17,24,39,0) 80%);
                            display: flex; flex-direction: column; justify-content: flex-end; padding: 14px; opacity: 0; transition: opacity 0.3s ease;
                        }
                        .px-pv-item:hover .px-pv-overlay, .px-pv-overlay:focus-within { opacity: 1; }
                        .px-pv-item-title { font-size: 1rem; font-weight: 700; color: #fff; display:block; }
                        .px-pv-item-desc { font-size: 0.75rem; color: #9ca3af; margin-top: 2px; display:block; }
                        .px-pv-badge {
                            position: absolute; top: 10px; right: 10px; padding: 4px 8px; border-radius: 6px;
                            background: #111827; border: 1px solid #374151;
                            color: #f3f4f6; font-size: 0.65rem; font-weight: 600; text-transform: uppercase; z-index: 3;
                        }
                    </style>
                    <div class="px-pv-wrapper">
                        <div class="px-pv-format-badge">
                            <span>Disposición: <strong>${layoutLabel}</strong></span>
                            <span>Proporción: <strong>${aspectLabel}</strong></span>
                            <span>✏<strong>Clic en títulos para editar in situ</strong></span>
                        </div>
                        ${headerHTML}
                        <div class="px-pv-grid" id="px-pv-grid-inner">
                `;

                if (!activeItems.length) {
                    html += '<div style="grid-column:1/-1; text-align:center; padding:40px; color:#64748b; font-size:14px;">No hay ítems activos para previsualizar.</div>';
                } else {
                    activeItems.forEach(function(it, i) {
                        var mediaHTML = '';
                        var isVid = (it.type === 'video');
                        var badgeHTML = isVid ? `<div class="px-pv-badge">🎬 ${it.videoMode === 'autoplay' ? 'Live' : 'Video'}</div>` : '';
                        var dragTag = `<div class="px-pv-drag-tag" title="Arrastrar para reordenar directamente en la preview">⣿ Mover</div>`;

                        if (isVid) {
                            if (it.videoMode === 'autoplay') {
                                mediaHTML = `<video class="px-pv-media" src="${it.src}" autoplay loop muted playsinline></video>${badgeHTML}`;
                            } else {
                                mediaHTML = `<img class="px-pv-media" src="${it.fullSrc || it.src}" onerror="this.src='https://via.placeholder.com/400x300?text=Video+Poster'" />${badgeHTML}`;
                            }
                        } else {
                            var imgUrl = it.src || 'https://via.placeholder.com/400x300?text=Foto+Preview';
                            mediaHTML = `<img class="px-pv-media" src="${imgUrl}" onerror="this.src='https://via.placeholder.com/400x300?text=Imagen+no+encontrada'" />`;
                        }

                        var overlayHTML = `
                            <div class="px-pv-overlay">
                                <div class="px-pv-item-title px-pv-editable" contenteditable="true" data-pv-edit="item-title" data-card-index="${it.rawIndex}" title="✏Hacé clic para editar el título in situ">${escapeHTML(it.title || 'Título de foto...')}</div>
                                <div class="px-pv-item-desc px-pv-editable" contenteditable="true" data-pv-edit="item-desc" data-card-index="${it.rawIndex}" title="✏Hacé clic para editar la descripción in situ">${escapeHTML(it.description || 'Descripción...')}</div>
                            </div>
                        `;

                        html += `<div class="px-pv-item" draggable="true" data-card-index="${it.rawIndex}">${dragTag}${mediaHTML}${overlayHTML}</div>`;
                    });
                }

                html += '</div></div>';
                previewBox.innerHTML = html;
            }

            // Direct Drag and Drop Engine ON Live Preview items
            var pvDragSrcIdx = null;

            previewBox.addEventListener('dragstart', function(e) {
                if (e.target.isContentEditable || e.target.closest('[contenteditable="true"]')) {
                    e.preventDefault();
                    return false;
                }
                var pvItem = e.target.closest('.px-pv-item');
                if (!pvItem) return;
                pvDragSrcIdx = parseInt(pvItem.getAttribute('data-card-index'), 10);
                pvItem.classList.add('pv-dragging');
                e.dataTransfer.effectAllowed = 'move';
                e.dataTransfer.setData('text/plain', '');
            });

            // In-place inline text editing event listener (Live Preview -> Left Column Form Sync)
            previewBox.addEventListener('input', function(e) {
                var target = e.target.closest('.px-pv-editable');
                if (!target) return;

                var editType = target.getAttribute('data-pv-edit');
                var newText = target.innerText.trim();

                if (editType === 'global-title') {
                    var inp = document.getElementById('px-title-input-global');
                    if (inp) inp.value = newText;
                } else if (editType === 'global-subtitle') {
                    var inp = document.getElementById('px-subtitle-input-global');
                    if (inp) inp.value = newText;
                } else if (editType === 'item-title') {
                    var idx = parseInt(target.getAttribute('data-card-index'), 10);
                    var cards = container.querySelectorAll('.px-item-card');
                    if (cards[idx]) {
                        var titleInp = cards[idx].querySelector('.px-title-input');
                        if (titleInp) titleInp.value = newText;
                    }
                } else if (editType === 'item-desc') {
                    var idx = parseInt(target.getAttribute('data-card-index'), 10);
                    var cards = container.querySelectorAll('.px-item-card');
                    if (cards[idx]) {
                        var descInp = cards[idx].querySelector('.px-desc-input');
                        if (descInp) descInp.value = newText;
                    }
                }
            });

            previewBox.addEventListener('dragover', function(e) {
                if (e.preventDefault) e.preventDefault();
                e.dataTransfer.dropEffect = 'move';
                var targetPv = e.target.closest('.px-pv-item');
                if (targetPv && pvDragSrcIdx !== null) {
                    previewBox.querySelectorAll('.px-pv-item').forEach(function(el){ el.classList.remove('pv-drag-over'); });
                    targetPv.classList.add('pv-drag-over');
                }
                return false;
            });

            previewBox.addEventListener('dragleave', function(e) {
                var targetPv = e.target.closest('.px-pv-item');
                if (targetPv) targetPv.classList.remove('pv-drag-over');
            });

            previewBox.addEventListener('drop', function(e) {
                if (e.stopPropagation) e.stopPropagation();
                var targetPv = e.target.closest('.px-pv-item');
                if (pvDragSrcIdx !== null && targetPv) {
                    var targetCardIdx = parseInt(targetPv.getAttribute('data-card-index'), 10);
                    if (!isNaN(pvDragSrcIdx) && !isNaN(targetCardIdx) && pvDragSrcIdx !== targetCardIdx) {
                        var cards = Array.from(container.querySelectorAll('.px-item-card'));
                        var srcCard = cards[pvDragSrcIdx];
                        var targetCard = cards[targetCardIdx];
                        if (srcCard && targetCard) {
                            if (pvDragSrcIdx < targetCardIdx) {
                                container.insertBefore(srcCard, targetCard.nextSibling);
                            } else {
                                container.insertBefore(srcCard, targetCard);
                            }
                            reindex();
                        }
                    }
                }
                pvDragSrcIdx = null;
                return false;
            });

            previewBox.addEventListener('dragend', function() {
                previewBox.querySelectorAll('.px-pv-item').forEach(function(el){
                    el.classList.remove('pv-dragging');
                    el.classList.remove('pv-drag-over');
                });
                pvDragSrcIdx = null;
            });

            function escapeHTML(str) {
                if (!str) return '';
                return str.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
            }

            function updateCardThumb(card) {
                var srcInp = card.querySelector('.px-src-input');
                var thumbBox = card.querySelector('.px-thumb-box');
                if (!srcInp || !thumbBox) return;
                var url = srcInp.value.trim();
                if (url) {
                    thumbBox.innerHTML = '<img src="' + url + '" class="px-thumb-img" style="width:100%; height:100%; object-fit:cover;" onerror="this.style.display=\'none\'">';
                } else {
                    thumbBox.innerHTML = '<span class="px-thumb-ph" style="font-size:18px;"></span>';
                }
            }

            function reindex() {
                var cards = container.querySelectorAll('.px-item-card');
                cards.forEach(function(card, idx) {
                    var num = card.querySelector('.px-item-index');
                    if (num) num.textContent = idx + 1;
                    var inputs = card.querySelectorAll('input, select');
                    inputs.forEach(function(inp) {
                        var name = inp.getAttribute('name');
                        if (name) {
                            inp.setAttribute('name', name.replace(/\[items\]\[\d+\]/, '[items][' + idx + ']'));
                        }
                    });
                    updateCardThumb(card);
                });
                updateLivePreview();
            }

            function createCard(itemData) {
                itemData = itemData || {};
                var idx = container.querySelectorAll('.px-item-card').length;
                var div = document.createElement('div');
                div.className = 'px-item-card';
                div.setAttribute('draggable', 'true');
                div.style.cssText = 'background:#111827; border:1px solid #374151; border-radius:8px; padding:18px; position:relative; cursor:move;';
                
                var srcVal = itemData.src || '';
                var fullSrcVal = itemData.fullSrc || itemData.src || '';
                var titleVal = itemData.title || '';
                var typeVal = itemData.type || 'image';

                div.innerHTML = `
                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:14px; border-bottom:1px solid #374151; padding-bottom:10px;">
                        <div style="display:flex; align-items:center; gap:10px;">
                            <span class="drag-handle" style="cursor:grab; font-size:18px; color:#9ca3af; user-select:none;" title="Arrastrar para reordenar">⣿</span>
                            <div class="px-thumb-box" style="width:42px; height:42px; border-radius:6px; background:#1f2937; border:1px solid #374151; overflow:hidden; display:flex; align-items:center; justify-content:center; flex-shrink:0;">
                                ${srcVal ? '<img src="' + srcVal + '" class="px-thumb-img" style="width:100%; height:100%; object-fit:cover;">' : '<span class="px-thumb-ph" style="font-size:18px;"></span>'}
                            </div>
                            <strong style="color:#f3f4f6; font-size:14px;">Ítem #<span class="px-item-index">${idx + 1}</span></strong>
                        </div>
                        <div style="display:flex; align-items:center; gap:8px;">
                            <div style="display:flex; background:#1f2937; border:1px solid #374151; border-radius:6px; overflow:hidden;">
                                <button type="button" class="px-move-up" title="Subir ítem" style="background:transparent; color:#9ca3af; border:none; border-right:1px solid #374151; padding:6px 10px; cursor:pointer; font-size:13px; font-weight:600;">⬆</button>
                                <button type="button" class="px-move-down" title="Bajar ítem" style="background:transparent; color:#9ca3af; border:none; padding:6px 10px; cursor:pointer; font-size:13px; font-weight:600;">⬇</button>
                            </div>
                            <label style="display:flex; align-items:center; gap:6px; font-size:12px; color:#d1d5db; cursor:pointer; background:#1f2937; border:1px solid #374151; border-radius:6px; padding:5px 10px;">
                                <input type="checkbox" class="px-active-check" name="prontera_spa_options[pixelizado_instances][${activeInstId}][items][${idx}][active]" value="1" checked> Activo
                            </label>
                            <button type="button" class="px-delete-item" title="Remover ítem rápidamente" style="background:#dc2626; color:#fff; border:1px solid #dc2626; border-radius:6px; padding:6px 12px; font-size:12px; font-weight:600; cursor:pointer; display:inline-flex; align-items:center; gap:4px;">🗑Remover</button>
                        </div>
                    </div>
                    <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap:14px;">
                        <div>
                            <label style="display:block; font-size:11px; font-weight:700; color:#94a3b8; text-transform:uppercase; margin-bottom:4px;">Tipo de Media</label>
                            <select name="prontera_spa_options[pixelizado_instances][${activeInstId}][items][${idx}][type]" class="px-type-select" style="width:100%; background:#111827; border:1px solid #374151; color:#f3f4f6; padding:8px 12px; border-radius:6px; font-size:13px;">
                                <option value="image" ${typeVal === 'image' ? 'selected' : ''}>Imagen / Foto</option>
                                <option value="video" ${typeVal === 'video' ? 'selected' : ''}>🎬 Video (.mp4 / .webm)</option>
                            </select>
                        </div>
                        <div>
                            <label style="display:block; font-size:11px; font-weight:700; color:#94a3b8; text-transform:uppercase; margin-bottom:4px;">Modo de Video</label>
                            <select name="prontera_spa_options[pixelizado_instances][${activeInstId}][items][${idx}][videoMode]" class="px-videomode-select" style="width:100%; background:#111827; border:1px solid #374151; color:#f3f4f6; padding:8px 12px; border-radius:6px; font-size:13px;">
                                <option value="hover">🖱Play en Hover</option>
                                <option value="autoplay">▶Autoplay Continua</option>
                            </select>
                        </div>
                        <div>
                            <label style="display:block; font-size:11px; font-weight:700; color:#94a3b8; text-transform:uppercase; margin-bottom:4px;">Título</label>
                            <input type="text" class="px-title-input" name="prontera_spa_options[pixelizado_instances][${activeInstId}][items][${idx}][title]" value="${titleVal}" placeholder="ej: Nueva Foto" style="width:100%; background:#111827; border:1px solid #374151; color:#f3f4f6; padding:8px 12px; border-radius:6px; font-size:13px;">
                        </div>
                        <div>
                            <label style="display:block; font-size:11px; font-weight:700; color:#94a3b8; text-transform:uppercase; margin-bottom:4px;">Descripción</label>
                            <input type="text" class="px-desc-input" name="prontera_spa_options[pixelizado_instances][${activeInstId}][items][${idx}][description]" value="" placeholder="ej: Detalle" style="width:100%; background:#111827; border:1px solid #374151; color:#f3f4f6; padding:8px 12px; border-radius:6px; font-size:13px;">
                        </div>
                        <div style="grid-column: span 2;">
                            <label style="display:block; font-size:11px; font-weight:700; color:#94a3b8; text-transform:uppercase; margin-bottom:4px;">URL Imagen / Video Principal</label>
                            <div style="display:flex; gap:8px;">
                                <input type="text" class="px-src-input" name="prontera_spa_options[pixelizado_instances][${activeInstId}][items][${idx}][src]" value="${srcVal}" placeholder="https://..." style="flex:1; background:#111827; border:1px solid #374151; color:#f3f4f6; padding:8px 12px; border-radius:6px; font-size:13px;">
                                <button type="button" class="px-pick-media-single" style="background:#1f2937; color:#d1d5db; border:1px solid #374151; border-radius:6px; padding:6px 12px; font-size:12px; font-weight:600; cursor:pointer; flex-shrink:0;">Medios</button>
                            </div>
                        </div>
                        <div style="grid-column: span 2;">
                            <label style="display:block; font-size:11px; font-weight:700; color:#94a3b8; text-transform:uppercase; margin-bottom:4px;">URL Alta Res. / Poster</label>
                            <div style="display:flex; gap:8px;">
                                <input type="text" class="px-fullsrc-input" name="prontera_spa_options[pixelizado_instances][${activeInstId}][items][${idx}][fullSrc]" value="${fullSrcVal}" placeholder="https://..." style="flex:1; background:#111827; border:1px solid #374151; color:#f3f4f6; padding:8px 12px; border-radius:6px; font-size:13px;">
                                <button type="button" class="px-pick-media-fullsrc" style="background:#1f2937; color:#d1d5db; border:1px solid #374151; border-radius:6px; padding:6px 12px; font-size:12px; font-weight:600; cursor:pointer; flex-shrink:0;">Medios</button>
                            </div>
                        </div>
                    </div>
                `;
                container.appendChild(div);
                reindex();
            }

            // Smart event listener: targeted DOM updates when typing in text inputs, avoid destroying contenteditable focus
            if (form) {
                form.addEventListener('input', function(e) {
                    var activeEl = document.activeElement;
                    if (activeEl && (activeEl.isContentEditable || activeEl.closest('[contenteditable="true"]'))) {
                        return; // Currently typing inside Live Preview canvas
                    }

                    if (activeEl && activeEl.tagName === 'INPUT' && activeEl.type === 'text') {
                        if (activeEl.id === 'px-title-input-global') {
                            var el = previewBox.querySelector('[data-pv-edit="global-title"]');
                            if (el) el.textContent = activeEl.value || 'Título de galería...';
                            return;
                        }
                        if (activeEl.id === 'px-subtitle-input-global') {
                            var el = previewBox.querySelector('[data-pv-edit="global-subtitle"]');
                            if (el) el.textContent = activeEl.value || 'Subtítulo...';
                            return;
                        }
                        if (activeEl.classList.contains('px-title-input')) {
                            var card = activeEl.closest('.px-item-card');
                            if (card) {
                                var idx = Array.from(container.querySelectorAll('.px-item-card')).indexOf(card);
                                var el = previewBox.querySelector('[data-pv-edit="item-title"][data-card-index="' + idx + '"]');
                                if (el) el.textContent = activeEl.value || 'Título de foto...';
                            }
                            return;
                        }
                        if (activeEl.classList.contains('px-desc-input')) {
                            var card = activeEl.closest('.px-item-card');
                            if (card) {
                                var idx = Array.from(container.querySelectorAll('.px-item-card')).indexOf(card);
                                var el = previewBox.querySelector('[data-pv-edit="item-desc"][data-card-index="' + idx + '"]');
                                if (el) el.textContent = activeEl.value || 'Descripción...';
                            }
                            return;
                        }
                    }

                    updateLivePreview();
                });

                form.addEventListener('change', function(e) {
                    var activeEl = document.activeElement;
                    if (activeEl && (activeEl.isContentEditable || activeEl.closest('[contenteditable="true"]'))) return;
                    updateLivePreview();
                });
            }

            // Click listener for single and batch WP Media, delete, move up/down
            container.addEventListener('click', function(e) {
                var btn = e.target.closest('button');
                if (!btn) return;

                if (btn.classList.contains('px-pick-media-single') || btn.classList.contains('px-pick-media-fullsrc')) {
                    if (typeof wp === 'undefined' || !wp.media) {
                        alert('Galería de Medios de WordPress no disponible.');
                        return;
                    }
                    var card = btn.closest('.px-item-card');
                    var isFull = btn.classList.contains('px-pick-media-fullsrc');
                    var frame = wp.media({
                        title: 'Seleccionar Imagen para el Ítem',
                        button: { text: 'Usar esta imagen' },
                        multiple: false
                    });
                    frame.on('select', function() {
                        var att = frame.state().get('selection').first().toJSON();
                        if (isFull) {
                            var fullInp = card.querySelector('.px-fullsrc-input');
                            if (fullInp) fullInp.value = att.url;
                        } else {
                            var srcInp = card.querySelector('.px-src-input');
                            var fullInp = card.querySelector('.px-fullsrc-input');
                            var titleInp = card.querySelector('.px-title-input');
                            if (srcInp) srcInp.value = att.url;
                            if (fullInp && !fullInp.value) fullInp.value = att.url;
                            if (titleInp && !titleInp.value && att.title) titleInp.value = att.title;
                            updateCardThumb(card);
                        }
                        updateLivePreview();
                    });
                    frame.open();
                } else if (btn.classList.contains('px-delete-item')) {
                    var card = btn.closest('.px-item-card');
                    if (card && confirm('¿Remover este ítem de la lista?')) {
                        card.remove();
                        reindex();
                    }
                } else if (btn.classList.contains('px-move-up')) {
                    var card = btn.closest('.px-item-card');
                    if (card && card.previousElementSibling) {
                        container.insertBefore(card, card.previousElementSibling);
                        reindex();
                    }
                } else if (btn.classList.contains('px-move-down')) {
                    var card = btn.closest('.px-item-card');
                    if (card && card.nextElementSibling) {
                        container.insertBefore(card.nextElementSibling, card);
                        reindex();
                    }
                }
            });

            function triggerBatchMedia() {
                if (typeof wp === 'undefined' || !wp.media) {
                    alert('Galería de Medios de WordPress no disponible.');
                    return;
                }
                var frame = wp.media({
                    title: 'Elegir / Cargar Múltiples Imágenes para Pixelizado',
                    button: { text: 'Agregar imágenes seleccionadas' },
                    multiple: true
                });
                frame.on('select', function() {
                    var selection = frame.state().get('selection');
                    selection.map(function(att) {
                        att = att.toJSON();
                        createCard({
                            src: att.url,
                            fullSrc: att.url,
                            title: att.title || att.filename || '',
                            type: att.type === 'video' ? 'video' : 'image'
                        });
                    });
                });
                frame.open();
            }

            if (addBtn) addBtn.addEventListener('click', function() { createCard(); });
            if (batchMediaBtn) batchMediaBtn.addEventListener('click', triggerBatchMedia);

            var quickAdd = document.querySelector('.px-quick-add-btn');
            var quickBatch = document.querySelector('.px-quick-batch-btn');
            if (quickAdd) quickAdd.addEventListener('click', function() { createCard(); });
            if (quickBatch) quickBatch.addEventListener('click', triggerBatchMedia);

            // Drag & Drop HTML5 Engine with smooth visual feedback
            var dragSrcEl = null;

            container.addEventListener('dragstart', function(e) {
                var card = e.target.closest('.px-item-card');
                if (!card) return;
                dragSrcEl = card;
                card.classList.add('dragging');
                e.dataTransfer.effectAllowed = 'move';
                e.dataTransfer.setData('text/plain', '');
            });

            container.addEventListener('dragover', function(e) {
                if (e.preventDefault) e.preventDefault();
                e.dataTransfer.dropEffect = 'move';
                var targetCard = e.target.closest('.px-item-card');
                if (targetCard && targetCard !== dragSrcEl) {
                    container.querySelectorAll('.px-item-card').forEach(function(c) { c.classList.remove('drag-over'); });
                    targetCard.classList.add('drag-over');
                }
                return false;
            });

            container.addEventListener('dragleave', function(e) {
                var targetCard = e.target.closest('.px-item-card');
                if (targetCard) targetCard.classList.remove('drag-over');
            });

            container.addEventListener('drop', function(e) {
                if (e.stopPropagation) e.stopPropagation();
                var targetCard = e.target.closest('.px-item-card');
                if (dragSrcEl && targetCard && dragSrcEl !== targetCard) {
                    var all = Array.from(container.querySelectorAll('.px-item-card'));
                    var srcIdx = all.indexOf(dragSrcEl);
                    var targetIdx = all.indexOf(targetCard);
                    if (srcIdx < targetIdx) {
                        container.insertBefore(dragSrcEl, targetCard.nextSibling);
                    } else {
                        container.insertBefore(dragSrcEl, targetCard);
                    }
                    reindex();
                }
                container.querySelectorAll('.px-item-card').forEach(function(c) {
                    c.classList.remove('drag-over');
                    c.classList.remove('dragging');
                });
                return false;
            });

            container.addEventListener('dragend', function(e) {
                container.querySelectorAll('.px-item-card').forEach(function(c) {
                    c.classList.remove('drag-over');
                    c.classList.remove('dragging');
                    c.style.opacity = '1';
                });
            });

            // Initial indexing & Live Preview render
            reindex();
        })();
        </script>
        <?php
    }
}

