<?php
/**
 * Prontera Nosotros — Módulo de Presentación Institucional, Perfiles, Aptitudes & Video.
 * 
 * Diseñado como diapositiva 100vh de una sola vista (sin scroll vertical) con texto
 * institucional, reproductor de video y carrusel de perfiles con aptitudes y redes sociales.
 * 
 * Slug nativo: prontera_nosotros
 * Shortcodes: [prontera_nosotros], [prontera_about]
 */

if (!defined('ABSPATH')) { exit; }

class Prontera_Nosotros {

    const QV_SLUG = 'prontera_nosotros';

    public static function init() {
        add_filter('query_vars', [__CLASS__, 'query_vars']);
        add_action('parse_request', [__CLASS__, 'parse_request'], 4);
        add_action('template_redirect', [__CLASS__, 'template_redirect'], 1);

        add_shortcode('prontera_nosotros', [__CLASS__, 'render_shortcode']);
        add_shortcode('prontera_about', [__CLASS__, 'render_shortcode']);
    }

    public static function query_vars($vars) {
        $vars[] = self::QV_SLUG;
        return $vars;
    }

    public static function parse_request($wp) {
        $req = trim($wp->request, '/');
        if (
            $req === self::QV_SLUG ||
            $req === 'nosotros' ||
            $req === 'about' ||
            $req === 'categoria-producto/' . self::QV_SLUG ||
            strpos($req, 'nosotros-') === 0 ||
            strpos($req, 'about-') === 0 ||
            isset($_GET[self::QV_SLUG]) ||
            (!empty($_GET['cb_raw_home']) && (is_page('nosotros') || is_page('about')))
        ) {
            $wp->query_vars[self::QV_SLUG] = '1';
        }
    }

    public static function template_redirect() {
        global $wp, $post;
        if (!empty($wp->query_vars[self::QV_SLUG])) {
            $instance_id = sanitize_key($_GET['id'] ?? '');
            if (empty($instance_id) && $post && !empty($post->post_name)) {
                if (strpos($post->post_name, 'nosotros-') === 0) {
                    $instance_id = substr($post->post_name, 9);
                } elseif (strpos($post->post_name, 'about-') === 0) {
                    $instance_id = substr($post->post_name, 6);
                }
            }
            if (empty($instance_id) && !empty($wp->request)) {
                $req = trim($wp->request, '/');
                if (strpos($req, 'nosotros-') === 0) {
                    $instance_id = substr($req, 9);
                } elseif (strpos($req, 'about-') === 0) {
                    $instance_id = substr($req, 6);
                }
            }
            if (empty($instance_id) && $post && !empty($post->post_content)) {
                if (preg_match('/\[(?:prontera_nosotros|prontera_about)\s+id=["\']?([a-zA-Z0-9_-]+)["\']?\]/', $post->post_content, $m)) {
                    $instance_id = $m[1];
                }
            }
            if (empty($instance_id)) $instance_id = 'default';

            self::render_fullscreen_page($instance_id);
            exit;
        }
    }

    public static function default_team_members() {
        return [
            [
                'name'      => 'Franco Rossi',
                'role'      => 'Director Creativo & Fundador',
                'avatar'    => 'https://images.unsplash.com/photo-1534528741775-53994a69daeb?w=300&q=80',
                'skills'    => 'Dirección de Arte, Diseño Textil, Moldería',
                'bio'       => 'Obsesionado con la arquitectura de las prendas y los cortes vanguardistas.',
                'instagram' => 'https://instagram.com/',
                'linkedin'  => 'https://linkedin.com/',
                'twitter'   => '',
                'whatsapp'  => 'https://wa.me/5491100000000',
                'website'   => '',
            ],
            [
                'name'      => 'Valentina Paz',
                'role'      => 'Lead Designer & Estilismo',
                'avatar'    => 'https://images.unsplash.com/photo-1517841905240-472988babdf9?w=300&q=80',
                'skills'    => 'Colorimetría, Styling, Sostenibilidad',
                'bio'       => 'Curadora de paletas y texturas con enfoque en sustentabilidad y confort.',
                'instagram' => 'https://instagram.com/',
                'linkedin'  => 'https://linkedin.com/',
                'twitter'   => '',
                'whatsapp'  => '',
                'website'   => '',
            ],
            [
                'name'      => 'Matías Benítez',
                'role'      => 'Head of Tech & E-Commerce',
                'avatar'    => 'https://images.unsplash.com/photo-1507003211169-0a1dd7228f2d?w=300&q=80',
                'skills'    => 'Desarrollo SPA, UX/UI, Performance',
                'bio'       => 'Impulsando una experiencia digital ultra rápida, intuitiva y moderna.',
                'instagram' => '',
                'linkedin'  => 'https://linkedin.com/',
                'twitter'   => 'https://x.com/',
                'whatsapp'  => '',
                'website'   => '',
            ],
        ];
    }

    public static function default_instance($id = 'default', $title = 'Nosotros & Manifiesto') {
        return [
            'id'                       => $id,
            'title'                    => $title,
            'nosotros_enabled'         => true,
            'behind_header'            => false,
            'nosotros_title'           => 'NUESTRA HISTORIA & MANIFIESTO',
            'nosotros_subtitle'        => 'Diseño Independiente, Calidad de Autor & Visión',
            'nosotros_badge'           => 'EST. 2024 • BUENOS AIRES',
            'nosotros_story'           => 'Nacimos con la convicción de crear piezas atemporales que fusionan sastrería urbana y diseño contemporáneo. Cada prenda es confeccionada éticamente seleccionando materiales de primera línea para garantizar durabilidad y distinción.',
            'nosotros_video_url'       => 'https://assets.mixkit.co/videos/preview/mixkit-fashion-model-posing-in-a-neon-lighted-room-41617-large.mp4',
            'nosotros_video_poster'    => 'https://images.unsplash.com/photo-1515886657613-9f3515b0c78f?w=800&q=80',
            'nosotros_video_autoplay'  => true,
            'nosotros_video_muted'     => true,
            'nosotros_layout'          => 'apex',               // apex, horizon, terminal, luminary, manifesto, atlas, kinetic, polaroid, cosmos, luxe
            'nosotros_card_style'      => 'glassmorphism',
            'nosotros_card_align'      => 'left',               // left, center, right
            'nosotros_card_layout'     => 'stacked',            // stacked, horizontal, heroic,      // glassmorphism, minimal_dark, neon_glow, brutalist_card, gold_luxury
            'nosotros_color_primary'   => '#00d4aa',
            'nosotros_color_bg'        => '#07080f',
            'nosotros_color_text'      => '#94a3b8',
            'nosotros_color_accent'    => '#3b82f6',
            'nosotros_hide_linkedin'   => false,
            'nosotros_hide_whatsapp'   => false,
            'nosotros_hide_instagram'  => false,
            'nosotros_team_members'    => self::default_team_members(),
        ];
    }

    public static function get_instances() {
        $opts = Prontera_Plugin::get_spa_options();
        $instances = $opts['nosotros_instances'] ?? [];
        if (!is_array($instances) || empty($instances)) {
            // Check legacy fallback
            if (!empty($opts['nosotros_data']) && is_array($opts['nosotros_data'])) {
                $instances = [
                    'default' => array_merge(self::default_instance('default'), $opts['nosotros_data'], [
                        'id'    => 'default',
                        'title' => 'Nosotros & Manifiesto',
                    ])
                ];
            } else {
                $instances = [
                    'default' => self::default_instance('default')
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
        $defaults = self::default_instance($instance_id);

        if (!$inst) $inst = $defaults;
        return array_merge($defaults, $inst);
    }

    public static function get_options() {
        return self::get_config('default');
    }

    public static function sanitize_into(&$clean, $opts) {
        $existing = Prontera_Plugin::get_spa_options();
        $existing_instances = $existing['nosotros_instances'] ?? [];
        if (!is_array($existing_instances)) $existing_instances = [];

        // Support both nosotros_instances array (multi-instance admin form) and legacy nosotros_data
        $input_instances = $opts['nosotros_instances'] ?? [];
        if (empty($input_instances) && isset($opts['nosotros_data']) && is_array($opts['nosotros_data'])) {
            $input_instances = ['default' => $opts['nosotros_data']];
        }

        if (!is_array($input_instances) || empty($input_instances)) {
            if (!empty($existing_instances)) {
                $clean['nosotros_instances'] = $existing_instances;
            }
            return;
        }

        $layouts = ['apex', 'horizon', 'terminal', 'luminary', 'manifesto', 'atlas', 'kinetic', 'polaroid', 'cosmos', 'luxe', 'equipo_lider'];
        $styles = ['glassmorphism', 'minimal_dark', 'neon_glow', 'brutalist_card', 'gold_luxury'];
        $card_aligns = ['left', 'center', 'right'];
        $card_layouts = ['stacked', 'horizontal', 'heroic'];

        foreach ($input_instances as $inst_id => $input) {
            $inst_id = sanitize_key($inst_id);
            if (empty($inst_id) || !is_array($input)) continue;

            $def = self::default_instance($inst_id);
            $base = $existing_instances[$inst_id] ?? $def;

            $sanitized = [];
            $sanitized['id']                      = $inst_id;
            $sanitized['title']                   = sanitize_text_field($input['title'] ?? ($base['title'] ?? 'Nosotros & Manifiesto'));
            $sanitized['nosotros_enabled']        = !empty($input['nosotros_enabled']);
            $sanitized['behind_header']           = !empty($input['behind_header']);
            $sanitized['nosotros_title']          = sanitize_text_field($input['nosotros_title'] ?? ($base['nosotros_title'] ?? $def['nosotros_title']));
            $sanitized['nosotros_subtitle']       = sanitize_text_field($input['nosotros_subtitle'] ?? ($base['nosotros_subtitle'] ?? $def['nosotros_subtitle']));
            $sanitized['nosotros_badge']          = sanitize_text_field($input['nosotros_badge'] ?? ($base['nosotros_badge'] ?? $def['nosotros_badge']));
            $sanitized['nosotros_story']          = sanitize_textarea_field($input['nosotros_story'] ?? ($base['nosotros_story'] ?? $def['nosotros_story']));
            $sanitized['nosotros_video_url']      = esc_url_raw($input['nosotros_video_url'] ?? ($base['nosotros_video_url'] ?? $def['nosotros_video_url']));
            $sanitized['nosotros_video_poster']   = esc_url_raw($input['nosotros_video_poster'] ?? ($base['nosotros_video_poster'] ?? $def['nosotros_video_poster']));
            $sanitized['nosotros_video_autoplay'] = !empty($input['nosotros_video_autoplay']);
            $sanitized['nosotros_video_muted']    = !empty($input['nosotros_video_muted']);

            $sanitized['nosotros_layout']         = in_array($input['nosotros_layout'] ?? '', $layouts, true) ? $input['nosotros_layout'] : ($base['nosotros_layout'] ?? $def['nosotros_layout']);
            $sanitized['nosotros_card_style']     = in_array($input['nosotros_card_style'] ?? '', $styles, true) ? $input['nosotros_card_style'] : ($base['nosotros_card_style'] ?? $def['nosotros_card_style']);
            $sanitized['nosotros_card_align']     = in_array($input['nosotros_card_align'] ?? '', $card_aligns, true) ? $input['nosotros_card_align'] : ($base['nosotros_card_align'] ?? 'left');
            $sanitized['nosotros_card_layout']    = in_array($input['nosotros_card_layout'] ?? '', $card_layouts, true) ? $input['nosotros_card_layout'] : ($base['nosotros_card_layout'] ?? 'stacked');

            $sanitized['nosotros_color_primary']  = sanitize_hex_color($input['nosotros_color_primary'] ?? '') ?: ($base['nosotros_color_primary'] ?? $def['nosotros_color_primary']);
            $sanitized['nosotros_color_bg']       = sanitize_hex_color($input['nosotros_color_bg'] ?? '') ?: ($base['nosotros_color_bg'] ?? $def['nosotros_color_bg']);
            $sanitized['nosotros_color_text']     = sanitize_hex_color($input['nosotros_color_text'] ?? '') ?: ($base['nosotros_color_text'] ?? $def['nosotros_color_text']);
            $sanitized['nosotros_color_accent']   = sanitize_hex_color($input['nosotros_color_accent'] ?? '') ?: ($base['nosotros_color_accent'] ?? $def['nosotros_color_accent']);
            $sanitized['nosotros_hide_linkedin']  = !empty($input['nosotros_hide_linkedin']);
            $sanitized['nosotros_hide_whatsapp']  = !empty($input['nosotros_hide_whatsapp']);
            $sanitized['nosotros_hide_instagram'] = !empty($input['nosotros_hide_instagram']);

            $members = [];
            if (!empty($input['nosotros_team_members']) && is_array($input['nosotros_team_members'])) {
                foreach ($input['nosotros_team_members'] as $m) {
                    if (!is_array($m)) continue;
                    $name = sanitize_text_field($m['name'] ?? '');
                    if (empty($name)) continue;

                    // Clean WhatsApp URL / Phone
                    $wa = sanitize_text_field($m['whatsapp'] ?? '');
                    if (!empty($wa) && !preg_match('/^https?:\/\//i', $wa)) {
                        $clean_phone = preg_replace('/[^0-9]/', '', $wa);
                        if (!empty($clean_phone)) {
                            $wa = 'https://wa.me/' . $clean_phone;
                        }
                    }

                    // Clean LinkedIn URL
                    $li = sanitize_text_field($m['linkedin'] ?? '');
                    if (!empty($li) && !preg_match('/^https?:\/\//i', $li)) {
                        $li = 'https://' . ltrim($li, '/');
                    }

                    // Clean Instagram URL
                    $ig = sanitize_text_field($m['instagram'] ?? '');
                    if (!empty($ig) && !preg_match('/^https?:\/\//i', $ig)) {
                        if (strpos($ig, '@') === 0) {
                            $ig = 'https://instagram.com/' . substr($ig, 1);
                        } else {
                            $ig = 'https://' . ltrim($ig, '/');
                        }
                    }

                    $members[] = [
                        'name'       => $name,
                        'role'       => sanitize_text_field($m['role'] ?? ''),
                        'avatar'     => esc_url_raw($m['avatar'] ?? ''),
                        'skills'     => sanitize_text_field($m['skills'] ?? ''),
                        'bio'        => sanitize_textarea_field($m['bio'] ?? ''),
                        'instagram'  => esc_url_raw($ig),
                        'linkedin'   => esc_url_raw($li),
                        'twitter'    => esc_url_raw($m['twitter'] ?? ''),
                        'whatsapp'   => esc_url_raw($wa),
                        'website'    => esc_url_raw($m['website'] ?? ''),
                        'stat_value' => sanitize_text_field($m['stat_value'] ?? ''),
                        'stat_label' => sanitize_text_field($m['stat_label'] ?? ''),
                        'stat2_value'=> sanitize_text_field($m['stat2_value'] ?? ''),
                        'stat2_label'=> sanitize_text_field($m['stat2_label'] ?? ''),
                    ];
                }
            }
            $sanitized['nosotros_team_members'] = !empty($members) ? $members : ($base['nosotros_team_members'] ?? $def['nosotros_team_members']);

            $existing_instances[$inst_id] = $sanitized;
        }

        $clean['nosotros_instances'] = $existing_instances;
        if (isset($existing_instances['default'])) {
            $clean['nosotros_data'] = $existing_instances['default'];
        }
    }

    public static function render_shortcode($atts = []) {
        $atts = shortcode_atts([
            'id' => 'default',
        ], $atts, 'prontera_nosotros');
        $instance_id = sanitize_key($atts['id']);
        if (empty($instance_id)) $instance_id = 'default';

        ob_start();
        self::render_view_markup(false, $instance_id);
        return ob_get_clean();
    }

    public static function render_fullscreen_page($instance_id = 'default') {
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
            <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no, viewport-fit=cover">
            <title><?php echo esc_html(get_bloginfo('name') . ' — ' . ($cfg['title'] ?? 'Nosotros & Manifiesto')); ?></title>
            <?php wp_head(); ?>
            <style>
                html, body {
                    margin: 0 !important;
                    padding: 0 !important;
                    width: 100%;
                    min-height: 100vh;
                    min-height: 100dvh;
                    overflow-x: hidden !important;
                    overflow-y: auto !important;
                    background: var(--pn-bg, #07080f);
                    font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
                    color: #fff;
                    scroll-behavior: smooth;
                    -webkit-overflow-scrolling: touch;
                }
            </style>
        </head>
        <body class="prontera-nosotros-body">
            <?php self::render_view_markup(true, $instance_id); ?>
            <?php wp_footer(); ?>
        </body>
        </html>
        <?php
    }

    public static function render_view_markup($is_fullscreen_page = false, $instance_id = 'default') {
        $opts = self::get_config($instance_id);
        $behind_header = !empty($opts['behind_header']);
        $title     = $opts['nosotros_title'] ?? 'NUESTRA HISTORIA & MANIFIESTO';
        $subtitle  = $opts['nosotros_subtitle'] ?? '';
        $badge     = $opts['nosotros_badge'] ?? '';
        $story     = $opts['nosotros_story'] ?? '';
        $video_url = $opts['nosotros_video_url'] ?? '';
        $poster    = $opts['nosotros_video_poster'] ?? '';
        $layout    = $opts['nosotros_layout'] ?? 'apex';
        $cstyle    = $opts['nosotros_card_style'] ?? 'glassmorphism';
        $calign    = $opts['nosotros_card_align'] ?? 'left';
        $clayout   = $opts['nosotros_card_layout'] ?? 'stacked';
        $c_primary = $opts['nosotros_color_primary'] ?? '#00d4aa';
        $c_bg      = $opts['nosotros_color_bg'] ?? '#07080f';
        $c_text    = $opts['nosotros_color_text'] ?? '#94a3b8';
        $c_accent  = $opts['nosotros_color_accent'] ?? '#3b82f6';
        $hide_li   = !empty($opts['nosotros_hide_linkedin']);
        $hide_wa   = !empty($opts['nosotros_hide_whatsapp']);
        $hide_ig   = !empty($opts['nosotros_hide_instagram']);
        $team      = $opts['nosotros_team_members'] ?? [];
        $autoplay  = !empty($opts['nosotros_video_autoplay']);
        $muted     = !empty($opts['nosotros_video_muted']);
        $wrapper_id = 'prontera-nosotros-' . sanitize_html_class($instance_id) . '-' . uniqid();

        // ──────────────────────────────────────────────────────────────────────
        // TEMPLATE: Equipo Líder (Exactamente como screenshot: texto+título izq,
        // grilla de tarjetas de perfil derecha, expansión inline al clicar)
        // ──────────────────────────────────────────────────────────────────────
        if ($layout === 'equipo_lider') {
            list($r,$g,$b) = sscanf($c_primary, "#%02x%02x%02x");
            list($ar,$ag,$ab) = sscanf($c_accent, "#%02x%02x%02x");
            ?>
            <div class="pn-el-wrap<?php echo $behind_header ? ' pn-behind-header' : ''; ?>" id="<?php echo esc_attr($wrapper_id); ?>"
                 style="--pn-primary:<?php echo esc_attr($c_primary);?>; --pn-primary-rgb:<?php echo "$r, $g, $b";?>; --pn-bg:<?php echo esc_attr($c_bg);?>; --pn-text:<?php echo esc_attr($c_text);?>; --pn-accent:<?php echo esc_attr($c_accent);?>; --pn-accent-rgb:<?php echo "$ar, $ag, $ab";?>;">

                <?php if ($behind_header): ?>
                <style>
                    html, body { margin:0!important; padding:0!important; overflow-x:hidden!important; overflow-y:auto!important; }
                    #wpadminbar { display:none!important; }
                    #cb-header, .site-header, header.site-header, .prontera-header, #masthead {
                        position: fixed!important; top:0!important; left:0!important; right:0!important;
                        width:100%!important; z-index:999999!important;
                        background: linear-gradient(180deg, rgba(0,0,0,0.85) 0%, transparent 100%)!important;
                        backdrop-filter: blur(8px)!important;
                    }
                </style>
                <?php endif; ?>

                <!-- LEFT: Title + Story -->
                <div class="pn-el-left">
                    <?php if (!empty($badge)): ?>
                    <div class="pn-el-badge"><?php echo esc_html($badge); ?></div>
                    <?php endif; ?>

                    <h1 class="pn-el-title">
                        <?php
                        $words = explode(' ', $title);
                        $half = max(1, ceil(count($words) / 2));
                        $line1 = implode(' ', array_slice($words, 0, $half));
                        $line2 = implode(' ', array_slice($words, $half));
                        ?>
                        <span class="pn-el-title-solid"><?php echo esc_html($line1); ?></span>
                        <?php if ($line2): ?>
                        <br><span class="pn-el-title-outline"><?php echo esc_html($line2); ?></span>
                        <?php endif; ?>
                    </h1>

                    <?php if (!empty($subtitle)): ?>
                    <div class="pn-el-subtitle"><?php echo esc_html($subtitle); ?></div>
                    <?php endif; ?>

                    <?php if (!empty($story)): ?>
                    <p class="pn-el-story"><?php echo nl2br(esc_html($story)); ?></p>
                    <?php endif; ?>
                </div>

                <!-- RIGHT: Team Grid with Expand-in-Place -->
                <div class="pn-el-right">
                    <!-- Expanded Profile Panel (hidden by default, shown inline) -->
                    <div class="pn-el-expand-panel" id="<?php echo esc_attr($wrapper_id); ?>-expand" aria-hidden="true">
                        <div class="pn-el-expand-inner">
                            <div class="pn-el-expand-text">
                                <div class="pn-el-exp-name"></div>
                                <div class="pn-el-exp-role"></div>
                                <p class="pn-el-exp-bio"></p>
                                <div class="pn-el-exp-socials"></div>
                                <div class="pn-el-exp-stats">
                                    <div class="pn-el-exp-stat" id="<?php echo esc_attr($wrapper_id); ?>-stat1">
                                        <span class="pn-el-exp-stat-val"></span>
                                        <span class="pn-el-exp-stat-lbl"></span>
                                    </div>
                                    <div class="pn-el-exp-stat" id="<?php echo esc_attr($wrapper_id); ?>-stat2">
                                        <span class="pn-el-exp-stat-val"></span>
                                        <span class="pn-el-exp-stat-lbl"></span>
                                    </div>
                                </div>
                            </div>
                            <div class="pn-el-expand-avatar-wrap">
                                <img class="pn-el-exp-img" src="" alt="">
                                <button class="pn-el-exp-close" aria-label="Cerrar perfil">✕</button>
                            </div>
                        </div>
                    </div>

                    <!-- Grid of Cards -->
                    <div class="pn-el-grid" id="<?php echo esc_attr($wrapper_id); ?>-grid">
                        <?php foreach ($team as $idx => $member): ?>
                        <button class="pn-el-card"
                            type="button"
                            data-member-index="<?php echo (int)$idx; ?>"
                            data-name="<?php echo esc_attr($member['name'] ?? ''); ?>"
                            data-role="<?php echo esc_attr($member['role'] ?? ''); ?>"
                            data-bio="<?php echo esc_attr($member['bio'] ?? ''); ?>"
                            data-avatar="<?php echo esc_attr($member['avatar'] ?? ''); ?>"
                            data-linkedin="<?php echo $hide_li ? '' : esc_attr($member['linkedin'] ?? ''); ?>"
                            data-instagram="<?php echo $hide_ig ? '' : esc_attr($member['instagram'] ?? ''); ?>"
                            data-twitter="<?php echo esc_attr($member['twitter'] ?? ''); ?>"
                            data-whatsapp="<?php echo $hide_wa ? '' : esc_attr($member['whatsapp'] ?? ''); ?>"
                            data-website="<?php echo esc_attr($member['website'] ?? ''); ?>"
                            data-stat-value="<?php echo esc_attr($member['stat_value'] ?? ''); ?>"
                            data-stat-label="<?php echo esc_attr($member['stat_label'] ?? ''); ?>"
                            data-stat2-value="<?php echo esc_attr($member['stat2_value'] ?? ''); ?>"
                            data-stat2-label="<?php echo esc_attr($member['stat2_label'] ?? ''); ?>"
                            aria-expanded="false">
                            <!-- Name & Role at Top -->
                            <div class="pn-el-card-top">
                                <div class="pn-el-card-name"><?php echo esc_html($member['name'] ?? ''); ?></div>
                                <div class="pn-el-card-role"><?php echo esc_html($member['role'] ?? ''); ?></div>
                            </div>
                            <!-- Photo -->
                            <div class="pn-el-card-photo">
                                <?php if (!empty($member['avatar'])): ?>
                                <img src="<?php echo esc_url($member['avatar']); ?>" alt="<?php echo esc_attr($member['name'] ?? ''); ?>" loading="lazy">
                                <?php else: ?>
                                <div class="pn-el-card-avatar-placeholder">👤</div>
                                <?php endif; ?>
                            </div>
                        </button>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>

            <style>
            /* ═══════════════════════════════════════════════════════════════════
               TEMPLATE: EQUIPO LÍDER — layout replicando screenshot
               ─────────────────────────────────────────────────────────────────── */
            #<?php echo $wrapper_id; ?> {
                --pn-card-border: 12px;
                --pn-card-bg: rgba(255,255,255,0.06);
                --pn-expand-bg: #ffffff;
                --pn-expand-text: #0b0c18;
            }

            .pn-el-wrap {
                width: 100%;
                min-height: 100vh;
                min-height: 100dvh;
                background: var(--pn-bg, #07080f);
                color: #fff;
                display: grid;
                grid-template-columns: 1fr 1.35fr;
                gap: 0;
                align-items: center;
                padding: 60px 40px 60px 60px;
                box-sizing: border-box;
                position: relative;
                overflow-x: hidden;
                overflow-y: auto;
                font-family: inherit;
            }
            .pn-el-wrap.pn-behind-header {
                padding-top: calc(var(--cb-header-h, 80px) + 60px);
            }

            /* ── LEFT COLUMN ───────────────────────────────────────────────── */
            .pn-el-left {
                padding-right: 40px;
                display: flex;
                flex-direction: column;
                justify-content: center;
                gap: 16px;
            }
            .pn-el-badge {
                display: inline-block;
                background: rgba(var(--pn-primary-rgb), 0.15);
                color: var(--pn-primary);
                border: 1px solid rgba(var(--pn-primary-rgb), 0.35);
                border-radius: 16px;
                padding: 4px 14px;
                font-size: 11px;
                font-weight: 700;
                letter-spacing: 0.1em;
                text-transform: uppercase;
                width: fit-content;
            }
            .pn-el-title {
                font-size: clamp(42px, 6.5vw, 96px);
                font-weight: 600;
                line-height: 0.95;
                letter-spacing: -0.04em;
                text-transform: uppercase;
                margin: 0;
                color: #fff;
            }
            .pn-el-title-solid,
            .pn-el-title-outline {
                transition: color 0.35s cubic-bezier(0.25, 1, 0.5, 1),
                            -webkit-text-fill-color 0.35s cubic-bezier(0.25, 1, 0.5, 1),
                            -webkit-text-stroke 0.35s cubic-bezier(0.25, 1, 0.5, 1),
                            -webkit-text-stroke-color 0.35s cubic-bezier(0.25, 1, 0.5, 1);
            }
            .pn-el-title-solid {
                color: #fff;
                -webkit-text-fill-color: #fff;
                -webkit-text-stroke: 2px transparent;
                display: inline-block;
            }
            .pn-el-title-outline {
                -webkit-text-stroke: 2px #fff;
                -webkit-text-fill-color: transparent;
                color: transparent;
                display: block;
            }

            /* Hover inversion: hovering over cards / photos inverts hollow and filled text */
            .pn-el-wrap:has(.pn-el-card:hover) .pn-el-title-solid,
            .pn-el-wrap:has(.pn-el-expand-avatar-wrap:hover) .pn-el-title-solid,
            .pn-el-wrap:has(.pn-el-card-photo:hover) .pn-el-title-solid,
            .pn-el-wrap.pn-el-hover-invert .pn-el-title-solid {
                color: transparent;
                -webkit-text-fill-color: transparent;
                -webkit-text-stroke: 2px #fff;
            }
            .pn-el-wrap:has(.pn-el-card:hover) .pn-el-title-outline,
            .pn-el-wrap:has(.pn-el-expand-avatar-wrap:hover) .pn-el-title-outline,
            .pn-el-wrap:has(.pn-el-card-photo:hover) .pn-el-title-outline,
            .pn-el-wrap.pn-el-hover-invert .pn-el-title-outline {
                color: #fff;
                -webkit-text-fill-color: #fff;
                -webkit-text-stroke: 2px transparent;
            }
            .pn-el-subtitle {
                font-size: clamp(11px, 1.1vw, 14px);
                color: var(--pn-primary);
                font-weight: 700;
                letter-spacing: 0.06em;
                text-transform: uppercase;
                margin-top: 4px;
            }
            .pn-el-story {
                font-size: clamp(12px, 1.1vw, 14px);
                color: var(--pn-text, #94a3b8);
                line-height: 1.7;
                max-width: 400px;
                margin: 0;
            }

            /* ── RIGHT COLUMN ──────────────────────────────────────────────── */
            .pn-el-right {
                position: relative;
                display: flex;
                flex-direction: column;
                gap: 0;
            }

            /* ── EXPANDED PANEL ────────────────────────────────────────────── */
            .pn-el-expand-panel {
                display: grid;
                grid-template-rows: 0fr;
                transition: grid-template-rows 0.4s cubic-bezier(0.25, 1, 0.5, 1);
                overflow: hidden;
                margin-bottom: 0;
                border-radius: 16px;
            }
            .pn-el-expand-panel.pn-el-open {
                grid-template-rows: 1fr;
                margin-bottom: 16px;
            }
            .pn-el-expand-inner {
                overflow: hidden;
                background: var(--pn-expand-bg, #ffffff);
                border-radius: 16px;
                display: grid;
                grid-template-columns: 1fr auto;
                align-items: center;
                gap: 0;
                min-height: 0;
                position: relative;
                box-shadow: 0 20px 60px rgba(0,0,0,0.5);
            }
            .pn-el-expand-text {
                padding: 28px 32px;
                color: var(--pn-expand-text, #0b0c18);
                display: flex;
                flex-direction: column;
                gap: 10px;
            }
            .pn-el-exp-name {
                font-size: clamp(18px, 2.2vw, 28px);
                font-weight: 600;
                letter-spacing: -0.03em;
                text-transform: uppercase;
                color: #0b0c18;
                line-height: 1;
            }
            .pn-el-exp-role {
                font-size: 11px;
                font-weight: 600;
                letter-spacing: 0.12em;
                text-transform: uppercase;
                color: var(--pn-primary);
            }
            .pn-el-exp-bio {
                font-size: 13px;
                line-height: 1.6;
                color: #374151;
                margin: 0;
                max-width: 320px;
            }
            .pn-el-exp-socials {
                display: flex;
                gap: 10px;
                margin-top: 4px;
                flex-wrap: wrap;
            }
            .pn-el-exp-social-btn {
                display: inline-flex;
                align-items: center;
                gap: 6px;
                background: var(--pn-primary);
                color: #0b0c18;
                font-size: 11px;
                font-weight: 600;
                text-decoration: none;
                padding: 6px 14px;
                border-radius: 20px;
                transition: opacity 0.2s;
                letter-spacing: 0.05em;
            }
            .pn-el-exp-social-btn:hover { opacity: 0.8; }
            .pn-el-exp-stats {
                display: flex;
                gap: 24px;
                margin-top: 6px;
            }
            .pn-el-exp-stat {
                display: flex;
                flex-direction: column;
                gap: 2px;
            }
            .pn-el-exp-stat-val {
                font-size: clamp(20px, 2.5vw, 32px);
                font-weight: 600;
                color: #0b0c18;
                line-height: 1;
            }
            .pn-el-exp-stat-lbl {
                font-size: 11px;
                color: #6b7280;
                font-weight: 500;
            }
            .pn-el-expand-avatar-wrap {
                position: relative;
                width: 220px;
                min-width: 220px;
                height: 240px;
                overflow: visible;
                display: flex;
                align-items: flex-end;
                justify-content: center;
                background: linear-gradient(135deg, rgba(var(--pn-primary-rgb), 0.3) 0%, rgba(var(--pn-accent-rgb), 0.3) 100%);
                border-radius: 0 16px 16px 0;
                flex-shrink: 0;
            }
            .pn-el-exp-img {
                width: 100%;
                height: 100%;
                object-fit: cover;
                object-position: top center;
                border-radius: 0 16px 16px 0;
                display: block;
            }
            .pn-el-exp-close {
                position: absolute;
                top: 10px;
                right: 10px;
                background: rgba(0,0,0,0.5);
                color: #fff;
                border: none;
                border-radius: 50%;
                width: 28px;
                height: 28px;
                font-size: 12px;
                cursor: pointer;
                display: flex;
                align-items: center;
                justify-content: center;
                z-index: 10;
                transition: background 0.2s;
            }
            .pn-el-exp-close:hover { background: rgba(0,0,0,0.8); }

            /* ── CARDS GRID ────────────────────────────────────────────────── */
            .pn-el-grid {
                display: grid;
                grid-template-columns: repeat(3, 1fr);
                gap: 10px;
            }
            .pn-el-card {
                background: rgba(255,255,255,0.06);
                border: 1px solid rgba(255,255,255,0.1);
                border-radius: var(--pn-card-border);
                cursor: pointer;
                transition: transform 0.2s ease, border-color 0.2s ease, background 0.2s ease, box-shadow 0.2s ease;
                overflow: hidden;
                display: flex;
                flex-direction: column;
                padding: 0;
                text-align: left;
                color: #fff;
                font-family: inherit;
                position: relative;
                min-height: 160px;
                backdrop-filter: blur(8px);
                -webkit-backdrop-filter: blur(8px);
            }
            .pn-el-card:hover {
                transform: translateY(-3px);
                border-color: rgba(var(--pn-primary-rgb), 0.5);
                background: rgba(255,255,255,0.1);
                box-shadow: 0 8px 24px rgba(0,0,0,0.4), 0 0 0 1px rgba(var(--pn-primary-rgb), 0.3);
            }
            .pn-el-card.pn-el-card-active {
                border-color: var(--pn-primary);
                background: rgba(var(--pn-primary-rgb), 0.15);
                box-shadow: 0 0 0 2px var(--pn-primary), 0 8px 24px rgba(0,0,0,0.4);
            }
            .pn-el-card-top {
                padding: 14px 14px 8px;
                z-index: 2;
                position: relative;
            }
            .pn-el-card-name {
                font-size: clamp(13px, 1.3vw, 17px);
                font-weight: 600;
                letter-spacing: -0.02em;
                text-transform: uppercase;
                line-height: 1.1;
                color: #fff;
            }
            .pn-el-card-role {
                font-size: 9px;
                font-weight: 700;
                letter-spacing: 0.1em;
                text-transform: uppercase;
                color: rgba(255,255,255,0.65);
                margin-top: 3px;
            }
            .pn-el-card-photo {
                flex: 1;
                overflow: hidden;
                border-radius: 0 0 calc(var(--pn-card-border) - 2px) calc(var(--pn-card-border) - 2px);
                min-height: 100px;
            }
            .pn-el-card-photo img {
                width: 100%;
                height: 100%;
                object-fit: cover;
                object-position: top center;
                display: block;
                transition: transform 0.3s ease;
            }
            .pn-el-card:hover .pn-el-card-photo img { transform: scale(1.05); }
            .pn-el-card-avatar-placeholder {
                width: 100%;
                height: 100%;
                display: flex;
                align-items: center;
                justify-content: center;
                font-size: 40px;
                opacity: 0.4;
                background: rgba(255,255,255,0.05);
            }

            /* ── MOBILE ────────────────────────────────────────────────────── */
            @media (max-width: 768px) {
                .pn-el-wrap {
                    grid-template-columns: 1fr;
                    padding: 40px 20px;
                    min-height: auto;
                    align-items: flex-start;
                    gap: 30px;
                }
                .pn-el-left {
                    padding-right: 0;
                    gap: 12px;
                }
                .pn-el-title {
                    font-size: clamp(36px, 12vw, 64px);
                }
                .pn-el-title-solid {
                    -webkit-text-stroke-width: 1.5px;
                }
                .pn-el-title-outline {
                    -webkit-text-stroke: 1.5px #fff;
                }
                .pn-el-wrap:has(.pn-el-card:hover) .pn-el-title-solid,
                .pn-el-wrap:has(.pn-el-expand-avatar-wrap:hover) .pn-el-title-solid,
                .pn-el-wrap:has(.pn-el-card-photo:hover) .pn-el-title-solid,
                .pn-el-wrap.pn-el-hover-invert .pn-el-title-solid {
                    -webkit-text-stroke: 1.5px #fff;
                }
                .pn-el-wrap:has(.pn-el-card:hover) .pn-el-title-outline,
                .pn-el-wrap:has(.pn-el-expand-avatar-wrap:hover) .pn-el-title-outline,
                .pn-el-wrap:has(.pn-el-card-photo:hover) .pn-el-title-outline,
                .pn-el-wrap.pn-el-hover-invert .pn-el-title-outline {
                    -webkit-text-stroke: 1.5px transparent;
                }
                .pn-el-grid {
                    grid-template-columns: repeat(2, 1fr);
                    gap: 8px;
                }
                .pn-el-card { min-height: 140px; }
                .pn-el-expand-inner {
                    grid-template-columns: 1fr;
                }
                .pn-el-expand-avatar-wrap {
                    width: 100%;
                    min-width: auto;
                    height: 180px;
                    border-radius: 0 0 16px 16px;
                }
                .pn-el-exp-img { border-radius: 0 0 16px 16px; }
                .pn-el-expand-text { padding: 20px; }
                .pn-el-exp-stats { gap: 16px; }
            }
            @media (max-width: 480px) {
                .pn-el-grid {
                    grid-template-columns: repeat(2, 1fr);
                }
            }
            </style>

            <script>
            (function() {
                var wrapId = <?php echo json_encode($wrapper_id); ?>;
                var wrap = document.getElementById(wrapId);
                if (!wrap) return;

                var panel = document.getElementById(wrapId + '-expand');
                var grid  = document.getElementById(wrapId + '-grid');
                var activeCard = null;

                // Invert text effect on card / photo hover
                var cards = wrap.querySelectorAll('.pn-el-card');
                cards.forEach(function(card) {
                    card.addEventListener('mouseenter', function() {
                        wrap.classList.add('pn-el-hover-invert');
                    });
                    card.addEventListener('mouseleave', function() {
                        wrap.classList.remove('pn-el-hover-invert');
                    });
                });

                var expAvatar = panel ? panel.querySelector('.pn-el-expand-avatar-wrap') : null;
                if (expAvatar) {
                    expAvatar.addEventListener('mouseenter', function() {
                        wrap.classList.add('pn-el-hover-invert');
                    });
                    expAvatar.addEventListener('mouseleave', function() {
                        wrap.classList.remove('pn-el-hover-invert');
                    });
                }

                function openCard(card) {
                    if (activeCard) {
                        activeCard.classList.remove('pn-el-card-active');
                        activeCard.setAttribute('aria-expanded', 'false');
                    }
                    activeCard = card;
                    card.classList.add('pn-el-card-active');
                    card.setAttribute('aria-expanded', 'true');

                    var d = card.dataset;

                    panel.querySelector('.pn-el-exp-name').textContent = d.name || '';
                    panel.querySelector('.pn-el-exp-role').textContent = d.role || '';
                    panel.querySelector('.pn-el-exp-bio').textContent  = d.bio  || '';

                    // Avatar
                    var img = panel.querySelector('.pn-el-exp-img');
                    img.src = d.avatar || '';
                    img.alt = d.name || '';

                    // Socials
                    var socials = panel.querySelector('.pn-el-exp-socials');
                    socials.innerHTML = '';
                    var networks = [
                        { key: 'linkedin',  icon: '🔗', label: 'LinkedIn' },
                        { key: 'instagram', icon: '📸', label: 'Instagram' },
                        { key: 'twitter',   icon: '🐦', label: 'X / Twitter' },
                        { key: 'whatsapp',  icon: '💬', label: 'WhatsApp' },
                        { key: 'website',   icon: '🌐', label: 'Sitio Web' },
                    ];
                    networks.forEach(function(n) {
                        var val = (d[n.key] || '').trim();
                        if (val) {
                            var href = val;
                            if (n.key === 'whatsapp' && !/^https?:\/\//i.test(href)) {
                                var phone = href.replace(/[^0-9]/g, '');
                                href = 'https://wa.me/' + phone;
                            }
                            var a = document.createElement('a');
                            a.href = href;
                            a.target = '_blank';
                            a.rel = 'noopener noreferrer';
                            a.className = 'pn-el-exp-social-btn';
                            a.innerHTML = n.icon + ' ' + n.label;
                            socials.appendChild(a);
                        }
                    });

                    // Stats
                    var stat1 = panel.querySelector('#' + wrapId + '-stat1');
                    var stat2 = panel.querySelector('#' + wrapId + '-stat2');
                    if (d.statValue && d.statLabel) {
                        stat1.style.display = 'flex';
                        stat1.querySelector('.pn-el-exp-stat-val').textContent = d.statValue;
                        stat1.querySelector('.pn-el-exp-stat-lbl').textContent = d.statLabel;
                    } else {
                        stat1.style.display = 'none';
                    }
                    if (d.stat2Value && d.stat2Label) {
                        stat2.style.display = 'flex';
                        stat2.querySelector('.pn-el-exp-stat-val').textContent = d.stat2Value;
                        stat2.querySelector('.pn-el-exp-stat-lbl').textContent = d.stat2Label;
                    } else {
                        stat2.style.display = 'none';
                    }

                    // Open panel
                    panel.setAttribute('aria-hidden', 'false');
                    panel.classList.add('pn-el-open');
                    panel.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
                }

                function closePanel() {
                    panel.classList.remove('pn-el-open');
                    panel.setAttribute('aria-hidden', 'true');
                    if (activeCard) {
                        activeCard.classList.remove('pn-el-card-active');
                        activeCard.setAttribute('aria-expanded', 'false');
                    }
                    activeCard = null;
                }

                grid.addEventListener('click', function(e) {
                    var card = e.target.closest('.pn-el-card');
                    if (!card) return;
                    if (card === activeCard) {
                        closePanel();
                    } else {
                        openCard(card);
                    }
                });

                var closeBtn = panel.querySelector('.pn-el-exp-close');
                if (closeBtn) closeBtn.addEventListener('click', closePanel);

                // Keyboard close
                document.addEventListener('keydown', function(e) {
                    if (e.key === 'Escape') closePanel();
                });
            })();
            </script>
            <?php
            return; // End equipo_lider — skip default render below
        }
        // ──────────────────────────────────────────────────────────────────────
        // END TEMPLATE: Equipo Líder
        // ──────────────────────────────────────────────────────────────────────
        ?>
        <div class="prontera-nosotros-container prontera-layout-<?php echo esc_attr($layout); ?> prontera-style-<?php echo esc_attr($cstyle); ?> pn-card-align-<?php echo esc_attr($calign); ?> pn-card-layout-<?php echo esc_attr($clayout); ?> <?php echo $behind_header ? 'pn-behind-header' : ''; ?>" id="<?php echo esc_attr($wrapper_id); ?>" style="--pn-primary: <?php echo esc_attr($c_primary); ?>; <?php list($r,$g,$b) = sscanf($c_primary, "#%02x%02x%02x"); ?>--pn-primary-rgb: <?php echo "$r, $g, $b"; ?>;  --pn-bg: <?php echo esc_attr($c_bg); ?>; --pn-text: <?php echo esc_attr($c_text); ?>; --pn-accent: <?php echo esc_attr($c_accent); ?>;">
            
            <!-- Zona Superior: Hero Institucional & Video (Sin Scroll) -->
            <div class="pn-hero-zone">
                <div class="pn-text-col">
                    <?php if (!empty($badge)): ?>
                    <div class="pn-badge-wrap"><span class="pn-badge"><?php echo esc_html($badge); ?></span></div>
                    <?php endif; ?>
                    <?php if (!empty($subtitle)): ?>
                    <div class="pn-subtitle"><?php echo esc_html($subtitle); ?></div>
                    <?php endif; ?>
                    <h1 class="pn-main-title"><?php echo esc_html($title); ?></h1>
                    <p class="pn-story-p"><?php echo nl2br(esc_html($story)); ?></p>
                    
                    <div class="pn-values-row">
                        <span class="pn-val-pill">Calidad Premium</span>
                        <span class="pn-val-pill">Diseño Argentino</span>
                        <span class="pn-val-pill">Envíos Todo el País</span>
                    </div>
                </div>

                <?php if (!empty($video_url)): ?>
                <div class="pn-video-col">
                    <div class="pn-video-wrapper">
                        <video class="pn-video-el" src="<?php echo esc_url($video_url); ?>" poster="<?php echo esc_url($poster); ?>" <?php echo $autoplay ? 'autoplay' : ''; ?> <?php echo $muted ? 'muted' : ''; ?> loop playsinline></video>
                        <div class="pn-video-overlay">
                            <span class="pn-video-tag">Brand Reel</span>
                        </div>
                    </div>
                </div>
                <?php endif; ?>
            </div>

            <!-- Zona Inferior: Perfiles de Equipo, Aptitudes & Redes (Carrusel Horizontal 1-Screen) -->
            <div class="pn-team-zone">
                <div class="pn-team-header">
                    <div class="pn-team-title-wrap">
                        <span class="pn-team-heading">Equipo & Carta de Presentación</span>
                    </div>
                    <div class="pn-team-swipe-hint">
                        <span>Deslizá</span> ➔
                    </div>
                </div>

                <div class="pn-team-carousel">
                    <?php foreach ($team as $member): 
                        $skills_arr = array_filter(array_map('trim', explode(',', $member['skills'] ?? '')));
                    ?>
                    <div class="pn-member-card">
                        <div class="pn-card-top">
                            <?php if (!empty($member['avatar'])): ?>
                            <img class="pn-avatar" src="<?php echo esc_url($member['avatar']); ?>" alt="<?php echo esc_attr($member['name']); ?>">
                            <?php else: ?>
                            <div class="pn-avatar-placeholder">👤</div>
                            <?php endif; ?>
                            <div class="pn-member-info">
                                <h3 class="pn-member-name"><?php echo esc_html($member['name']); ?></h3>
                                <div class="pn-member-role"><?php echo esc_html($member['role']); ?></div>
                            </div>
                        </div>

                        <?php if (!empty($skills_arr)): ?>
                        <div class="pn-skills-row">
                            <?php foreach ($skills_arr as $sk): ?>
                            <span class="pn-skill-pill"><?php echo esc_html($sk); ?></span>
                            <?php endforeach; ?>
                        </div>
                        <?php endif; ?>

                        <?php if (!empty($member['bio'])): ?>
                        <p class="pn-member-bio"><?php echo esc_html($member['bio']); ?></p>
                        <?php endif; ?>

                        <!-- Redes Sociales -->
                        <div class="pn-social-row">
                            <?php if (!$hide_ig && !empty($member['instagram'])): ?>
                            <a href="<?php echo esc_url($member['instagram']); ?>" target="_blank" rel="noopener" class="pn-social-btn" title="Instagram">📸</a>
                            <?php endif; ?>
                            <?php if (!$hide_li && !empty($member['linkedin'])): ?>
                            <a href="<?php echo esc_url($member['linkedin']); ?>" target="_blank" rel="noopener" class="pn-social-btn" title="LinkedIn">💼</a>
                            <?php endif; ?>
                            <?php if (!empty($member['twitter'])): ?>
                            <a href="<?php echo esc_url($member['twitter']); ?>" target="_blank" rel="noopener" class="pn-social-btn" title="Twitter / X">🐦</a>
                            <?php endif; ?>
                            <?php if (!$hide_wa && !empty($member['whatsapp'])): 
                                $wa_url = $member['whatsapp'];
                                if (!preg_match('/^https?:\/\//i', $wa_url)) {
                                    $wa_url = 'https://wa.me/' . preg_replace('/[^0-9]/', '', $wa_url);
                                }
                            ?>
                            <a href="<?php echo esc_url($wa_url); ?>" target="_blank" rel="noopener" class="pn-social-btn" title="WhatsApp">💬</a>
                            <?php endif; ?>
                            <?php if (!empty($member['website'])): ?>
                            <a href="<?php echo esc_url($member['website']); ?>" target="_blank" rel="noopener" class="pn-social-btn" title="Sitio Web">🌐</a>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>

        </div>

        <style>
            <?php if (!empty($behind_header)): ?>
            html, body {
                margin: 0 !important;
                padding: 0 !important;
                overflow-x: hidden !important;
                overflow-y: auto !important;
            }
            #wpadminbar {
                display: none !important;
            }
            #cb-header, .site-header, header.site-header, .prontera-header, #masthead, .main-header {
                position: fixed !important;
                top: 0 !important;
                left: 0 !important;
                right: 0 !important;
                width: 100% !important;
                z-index: 999999 !important;
                pointer-events: auto !important;
                background: linear-gradient(180deg, rgba(0, 0, 0, 0.85) 0%, rgba(0, 0, 0, 0.4) 65%, rgba(0, 0, 0, 0) 100%) !important;
                backdrop-filter: blur(var(--cb-header-blur-static, 8px)) !important;
                -webkit-backdrop-filter: blur(var(--cb-header-blur-static, 8px)) !important;
                border-bottom: 1px solid rgba(255, 255, 255, 0.08) !important;
            }
            <?php endif; ?>

            .prontera-nosotros-container.pn-behind-header {
                padding-top: calc(var(--cb-header-h, 70px) + 20px) !important;
            }
            .prontera-nosotros-container {
                width: 100%;
                min-height: 100vh;
                min-height: 100dvh;
                overflow-x: hidden;
                overflow-y: auto;
                box-sizing: border-box;
                padding: 20px 24px;
                background: var(--pn-bg);
                color: #fff;
                display: flex;
                flex-direction: column;
                justify-content: space-between;
                position: relative;
                -webkit-overflow-scrolling: touch;
            }
            .pn-badge-wrap {
                margin-bottom: 8px;
            }
            .pn-badge {
                display: inline-block;
                background: rgba(var(--pn-primary-rgb), 0.15);
                color: var(--pn-primary);
                border: 1px solid rgba(var(--pn-primary-rgb), 0.3);
                border-radius: 12px;
                padding: 3px 10px;
                font-size: 10px;
                font-weight: 700;
                letter-spacing: 0.08em;
                text-transform: uppercase;
            }

            /* ══════ 📐 10 ESTRUCTURAS & LAYOUTS REDISEÑADOS (100vh) ══════ */

            /* 1. Apex Diagonal (Corte Diagonal de Alto Impacto) */
            .prontera-layout-apex .pn-hero-zone {
                display: grid;
                grid-template-columns: 1.25fr 1fr;
                gap: 0;
                align-items: stretch;
                flex: 1;
                min-height: 0;
                position: relative;
                overflow: hidden;
            }
            .prontera-layout-apex .pn-text-col {
                padding: 20px 26px;
                display: flex;
                flex-direction: column;
                justify-content: center;
                clip-path: polygon(0 0, 100% 0, 88% 100%, 0 100%);
                background: linear-gradient(135deg, rgba(255,255,255,0.03) 0%, rgba(var(--pn-primary-rgb, 0,212,170),0.08) 100%);
                z-index: 2;
            }
            .prontera-layout-apex .pn-main-title {
                font-size: clamp(24px, 3.4vw, 44px);
                font-weight: 600;
                line-height: 1.02;
                letter-spacing: -0.03em;
                text-transform: uppercase;
                background: linear-gradient(135deg, #ffffff 0%, var(--pn-primary, #00d4aa) 100%);
                -webkit-background-clip: text;
                -webkit-text-fill-color: transparent;
            }
            .prontera-layout-apex .pn-video-col {
                margin-left: -35px;
                width: calc(100% + 35px);
                height: 100%;
                max-height: none;
                z-index: 1;
            }
            .prontera-layout-apex .pn-video-wrapper {
                height: 100%;
                max-height: none;
                border-radius: 0 16px 16px 0;
                border-left: 2px solid var(--pn-primary, #00d4aa);
            }

            /* 2. Horizon Stack (3 Franjas Horizontales Tiers) */
            .prontera-layout-horizon .pn-hero-zone {
                display: flex;
                flex-direction: column;
                align-items: center;
                text-align: center;
                gap: 8px;
                flex: 1;
                min-height: 0;
                justify-content: space-evenly;
            }
            .prontera-layout-horizon .pn-text-col {
                max-width: 820px;
                display: flex;
                flex-direction: column;
                align-items: center;
                text-align: center;
            }
            .prontera-layout-horizon .pn-main-title {
                font-size: clamp(20px, 2.8vw, 34px);
                letter-spacing: 0.05em;
                text-transform: uppercase;
            }
            .prontera-layout-horizon .pn-values-row {
                justify-content: center;
            }
            .prontera-layout-horizon .pn-video-col {
                width: 100%;
                max-width: 860px;
                height: 130px;
                max-height: 140px;
            }
            .prontera-layout-horizon .pn-video-wrapper {
                height: 100%;
                border-radius: 8px;
                border: 1px solid rgba(255,255,255,0.15);
                box-shadow: 0 8px 25px rgba(0,0,0,0.6);
            }

            /* 3. Terminal / Hacker (Dark Monospace Tech) */
            .prontera-layout-terminal {
                font-family: "SF Mono", "Fira Code", "Courier New", monospace !important;
                background: #040508 !important;
                border: 1px solid rgba(var(--pn-primary-rgb, 0,212,170), 0.35);
            }
            .prontera-layout-terminal .pn-hero-zone {
                display: grid;
                grid-template-columns: 1.3fr 1fr;
                gap: 18px;
                align-items: center;
                flex: 1;
                min-height: 0;
            }
            .prontera-layout-terminal .pn-main-title {
                font-family: inherit;
                font-size: clamp(18px, 2.3vw, 30px);
                color: var(--pn-primary, #00d4aa) !important;
                -webkit-text-fill-color: var(--pn-primary, #00d4aa);
                text-shadow: 0 0 10px rgba(var(--pn-primary-rgb, 0,212,170), 0.5);
            }
            .prontera-layout-terminal .pn-main-title::before {
                content: "> ";
                color: #fff;
                opacity: 0.7;
            }
            .prontera-layout-terminal .pn-story-p {
                font-family: inherit;
                color: #86efac;
                font-size: 11px;
                line-height: 1.5;
            }
            .prontera-layout-terminal .pn-badge {
                border-radius: 0;
                background: #000;
                border: 1px solid var(--pn-primary, #00d4aa);
                color: var(--pn-primary, #00d4aa);
                font-family: inherit;
            }
            .prontera-layout-terminal .pn-val-pill {
                border-radius: 0;
                border: 1px dashed var(--pn-primary, #00d4aa);
                background: rgba(0,0,0,0.8);
                color: #fff;
                font-family: inherit;
                font-size: 9px;
            }
            .prontera-layout-terminal .pn-video-wrapper {
                border-radius: 0;
                border: 1px solid var(--pn-primary, #00d4aa);
                box-shadow: 0 0 20px rgba(var(--pn-primary-rgb, 0,212,170), 0.25);
            }
            .prontera-layout-terminal .pn-member-card {
                border-radius: 0 !important;
                border: 1px solid rgba(var(--pn-primary-rgb, 0,212,170), 0.4) !important;
                background: #080b12 !important;
                font-family: inherit;
            }
            .prontera-layout-terminal .pn-avatar {
                border-radius: 0 !important;
                border: 1px solid var(--pn-primary, #00d4aa);
            }

            /* 4. Luminary Centered (Portal Circular Flotante) */
            .prontera-layout-luminary .pn-hero-zone {
                display: grid;
                grid-template-columns: 1.2fr 1fr;
                gap: 24px;
                align-items: center;
                flex: 1;
                min-height: 0;
            }
            .prontera-layout-luminary .pn-video-col {
                display: flex;
                align-items: center;
                justify-content: center;
                height: 100%;
            }
            .prontera-layout-luminary .pn-video-wrapper {
                width: 175px;
                height: 175px;
                border-radius: 50%;
                max-height: none;
                border: 3px solid var(--pn-primary, #00d4aa);
                box-shadow: 0 0 35px rgba(var(--pn-primary-rgb, 0,212,170), 0.4), inset 0 0 20px rgba(0,0,0,0.8);
            }
            .prontera-layout-luminary .pn-main-title {
                font-size: clamp(24px, 3.4vw, 42px);
                font-weight: 600;
                background: linear-gradient(135deg, #ffffff 0%, var(--pn-primary, #00d4aa) 50%, var(--pn-accent, #3b82f6) 100%);
                -webkit-background-clip: text;
                -webkit-text-fill-color: transparent;
            }
            .prontera-layout-luminary .pn-val-pill {
                border-radius: 20px;
                padding: 4px 12px;
                background: rgba(var(--pn-primary-rgb, 0,212,170), 0.1);
                border-color: rgba(var(--pn-primary-rgb, 0,212,170), 0.3);
            }

            /* 5. Manifesto Maximalist (Tipografía Gigante 8vw) */
            .prontera-layout-manifesto .pn-video-col {
                position: absolute;
                inset: 0;
                width: 100%;
                height: 100%;
                max-height: 100% !important;
                z-index: 0;
                opacity: 0.22;
                filter: grayscale(0.8) contrast(1.2);
                pointer-events: none;
            }
            .prontera-layout-manifesto .pn-video-wrapper {
                width: 100%;
                height: 100%;
                max-height: 100%;
                border-radius: 0;
                border: none;
                box-shadow: none;
            }
            .prontera-layout-manifesto .pn-hero-zone {
                position: relative;
                z-index: 2;
                display: flex;
                flex-direction: column;
                justify-content: center;
                align-items: flex-start;
                flex: 1;
                min-height: 0;
                padding: 10px 0;
            }
            .prontera-layout-manifesto .pn-main-title {
                font-size: clamp(30px, 5.2vw, 62px);
                font-weight: 600;
                line-height: 0.95;
                letter-spacing: -0.04em;
                text-transform: uppercase;
                margin-bottom: 10px;
            }
            .prontera-layout-manifesto .pn-story-p {
                font-size: clamp(12px, 1.3vw, 15px);
                line-height: 1.5;
                color: #f1f5f9;
                max-width: 740px;
                -webkit-line-clamp: 3;
                text-shadow: 0 2px 10px rgba(0,0,0,0.8);
            }
            .prontera-layout-manifesto .pn-team-zone {
                position: relative;
                z-index: 2;
                backdrop-filter: blur(8px);
                background: rgba(0,0,0,0.45);
                border-radius: 14px;
                padding: 8px 12px;
                border: 1px solid rgba(255,255,255,0.1);
            }

            /* 6. Atlas Grid Asimétrico (Dashboard Modular) */
            .prontera-layout-atlas .pn-hero-zone {
                display: grid;
                grid-template-columns: 1.35fr 1fr;
                gap: 14px;
                align-items: stretch;
                flex: 1;
                min-height: 0;
            }
            .prontera-layout-atlas .pn-text-col {
                background: rgba(255,255,255,0.03);
                border: 1px solid rgba(255,255,255,0.1);
                border-top: 3px solid var(--pn-primary, #00d4aa);
                border-radius: 8px;
                padding: 16px 20px;
                display: flex;
                flex-direction: column;
                justify-content: center;
                position: relative;
            }
            .prontera-layout-atlas .pn-text-col::before {
                content: "SYS // MANIFESTO #01";
                position: absolute;
                top: 8px;
                right: 12px;
                font-size: 8px;
                font-weight: 600;
                letter-spacing: 0.1em;
                color: var(--pn-primary, #00d4aa);
                opacity: 0.8;
            }
            .prontera-layout-atlas .pn-video-col {
                height: 100%;
                max-height: none;
            }
            .prontera-layout-atlas .pn-video-wrapper {
                height: 100%;
                max-height: none;
                border-radius: 8px;
                border: 1px solid rgba(255,255,255,0.1);
                border-top: 3px solid var(--pn-accent, #3b82f6);
            }
            .prontera-layout-atlas .pn-team-zone {
                border-top: 1px solid rgba(255,255,255,0.1);
            }
            .prontera-layout-atlas .pn-member-card {
                border-radius: 6px;
                border: 1px solid rgba(255,255,255,0.08);
                background: rgba(15,18,30,0.9);
            }

            /* 7. Kinetic Split Motion (Borde de Luz Divisorio) */
            .prontera-layout-kinetic .pn-hero-zone {
                display: grid;
                grid-template-columns: 1fr 1fr;
                gap: 0;
                border: 1px solid rgba(255,255,255,0.12);
                border-radius: 16px;
                overflow: hidden;
                background: rgba(0,0,0,0.3);
                flex: 1;
                min-height: 0;
                align-items: stretch;
            }
            .prontera-layout-kinetic .pn-text-col {
                padding: 20px 24px;
                display: flex;
                flex-direction: column;
                justify-content: center;
                border-right: 2px solid var(--pn-primary, #00d4aa);
            }
            .prontera-layout-kinetic .pn-video-col {
                height: 100%;
                max-height: none;
            }
            .prontera-layout-kinetic .pn-video-wrapper {
                height: 100%;
                max-height: none;
                border-radius: 0;
                border: none;
            }
            .prontera-layout-kinetic .pn-main-title {
                font-size: clamp(22px, 3vw, 38px);
                font-weight: 600;
                line-height: 1.05;
            }

            /* 8. Polaroid Gallery (Tarjetas Blancas Craftsmanship) */
            .prontera-layout-polaroid .pn-hero-zone {
                display: grid;
                grid-template-columns: 1.4fr 1fr;
                gap: 20px;
                align-items: center;
                flex: 1;
                min-height: 0;
            }
            .prontera-layout-polaroid .pn-main-title {
                font-family: "Playfair Display", Georgia, serif;
                font-weight: 700;
                font-size: clamp(22px, 3vw, 36px);
                letter-spacing: 0.01em;
            }
            .prontera-layout-polaroid .pn-subtitle {
                font-family: "Playfair Display", Georgia, serif;
                font-style: italic;
                letter-spacing: 0.05em;
            }
            .prontera-layout-polaroid .pn-story-p {
                font-family: Georgia, serif;
                font-size: 12px;
                line-height: 1.55;
                color: #cbd5e1;
            }
            .prontera-layout-polaroid .pn-video-wrapper {
                border-radius: 10px;
                border: 3px solid #fff;
                box-shadow: 0 10px 30px rgba(0,0,0,0.7);
            }
            .prontera-layout-polaroid .pn-member-card {
                flex: 0 0 240px;
                background: #f8fafc !important;
                color: #0f172a !important;
                border-radius: 6px !important;
                padding: 10px !important;
                border: 1px solid #e2e8f0 !important;
                box-shadow: 0 10px 25px rgba(0,0,0,0.4) !important;
            }
            .prontera-layout-polaroid .pn-member-name {
                color: #0f172a !important;
                font-family: "Playfair Display", Georgia, serif;
                font-weight: 600;
                font-size: 13px;
            }
            .prontera-layout-polaroid .pn-member-role {
                color: #64748b !important;
                font-size: 10px;
                font-weight: 600;
                text-transform: uppercase;
            }
            .prontera-layout-polaroid .pn-member-bio {
                color: #475569 !important;
                font-family: Georgia, serif;
                font-size: 10px;
            }
            .prontera-layout-polaroid .pn-skill-pill {
                background: #e2e8f0 !important;
                color: #1e293b !important;
                border: none !important;
                font-size: 8px;
                font-weight: 700;
            }
            .prontera-layout-polaroid .pn-social-btn {
                background: #e2e8f0 !important;
                color: #0f172a !important;
            }
            .prontera-layout-polaroid .pn-avatar {
                border-radius: 4px !important;
                width: 40px !important;
                height: 40px !important;
                border: 1px solid #cbd5e1 !important;
            }

            /* 9. Cosmos Dark Universe (Nebulosa & Glow Estelar) */
            .prontera-layout-cosmos {
                background: radial-gradient(ellipse at 70% 30%, #151c38 0%, #080a14 60%, #030408 100%) !important;
            }
            .prontera-layout-cosmos .pn-hero-zone {
                display: grid;
                grid-template-columns: 1.2fr 1fr;
                gap: 22px;
                align-items: center;
                flex: 1;
                min-height: 0;
            }
            .prontera-layout-cosmos .pn-main-title {
                font-size: clamp(24px, 3.4vw, 42px);
                font-weight: 600;
                text-shadow: 0 0 25px rgba(var(--pn-primary-rgb, 0,212,170), 0.6), 0 0 50px rgba(var(--pn-accent-rgb, 59,130,246), 0.3);
            }
            .prontera-layout-cosmos .pn-badge {
                background: linear-gradient(135deg, rgba(var(--pn-primary-rgb, 0,212,170),0.3) 0%, rgba(var(--pn-accent-rgb, 59,130,246),0.3) 100%);
                border-color: rgba(var(--pn-primary-rgb, 0,212,170),0.6);
                box-shadow: 0 0 15px rgba(var(--pn-primary-rgb, 0,212,170),0.4);
            }
            .prontera-layout-cosmos .pn-video-wrapper {
                border-radius: 18px;
                border: 1px solid rgba(var(--pn-primary-rgb, 0,212,170),0.5);
                box-shadow: 0 0 35px rgba(var(--pn-primary-rgb, 0,212,170), 0.3), 0 0 70px rgba(var(--pn-accent-rgb, 59,130,246), 0.2);
            }
            .prontera-layout-cosmos .pn-member-card {
                border: 1px solid rgba(var(--pn-primary-rgb, 0,212,170),0.3);
                box-shadow: 0 0 18px rgba(var(--pn-primary-rgb, 0,212,170),0.15);
            }

            /* 10. Luxe Noir Editorial (Alta Costura Monocromo) */
            .prontera-layout-luxe {
                background: #000000 !important;
                color: #f5f5f5;
            }
            .prontera-layout-luxe .pn-hero-zone {
                display: grid;
                grid-template-columns: 1.3fr 1fr;
                gap: 26px;
                align-items: center;
                flex: 1;
                min-height: 0;
            }
            .prontera-layout-luxe .pn-main-title {
                font-family: "Didot", "Playfair Display", Georgia, serif;
                font-weight: 300;
                letter-spacing: 0.12em;
                text-transform: uppercase;
                font-size: clamp(20px, 2.8vw, 36px);
                color: #fff;
            }
            .prontera-layout-luxe .pn-subtitle {
                letter-spacing: 0.25em;
                font-size: 10px;
                font-weight: 600;
                text-transform: uppercase;
                color: var(--pn-primary, #00d4aa);
            }
            .prontera-layout-luxe .pn-story-p {
                font-family: Georgia, serif;
                font-style: italic;
                color: #a1a1aa;
                line-height: 1.6;
                font-size: 12px;
            }
            .prontera-layout-luxe .pn-val-pill {
                border-radius: 0;
                border: 1px solid rgba(255,255,255,0.2);
                background: transparent;
                letter-spacing: 0.1em;
                text-transform: uppercase;
                font-size: 9px;
            }
            .prontera-layout-luxe .pn-video-wrapper {
                border-radius: 0;
                border: 1px solid rgba(255,255,255,0.25);
                box-shadow: 0 15px 40px rgba(0,0,0,0.9);
            }
            .prontera-layout-luxe .pn-team-zone {
                border-top: 1px solid rgba(255,255,255,0.15);
            }
            .prontera-layout-luxe .pn-member-card {
                border-radius: 0;
                border: 1px solid rgba(255,255,255,0.1);
                background: #050505;
            }
            .prontera-layout-luxe .pn-avatar {
                border-radius: 0;
                border: 1px solid var(--pn-primary, #00d4aa);
            }
.pn-subtitle {
                color: var(--pn-primary);
                font-size: 11px;
                font-weight: 700;
                text-transform: uppercase;
                letter-spacing: 0.1em;
                margin-bottom: 4px;
            }
            .pn-main-title {
                font-size: clamp(18px, 2.8vw, 30px);
                font-weight: 600;
                letter-spacing: -0.02em;
                margin: 0 0 8px 0;
                line-height: 1.1;
                background: linear-gradient(135deg, #ffffff 0%, #cbd5e1 100%);
                -webkit-background-clip: text;
                -webkit-text-fill-color: transparent;
            }
            .pn-story-p {
                font-size: clamp(11px, 1.1vw, 13px);
                line-height: 1.45;
                color: #a0a0c0;
                margin: 0 0 10px 0;
                max-width: 680px;
                display: -webkit-box;
                -webkit-line-clamp: 4;
                -webkit-box-orient: vertical;
                overflow: hidden;
            }
            .pn-values-row {
                display: flex;
                flex-wrap: wrap;
                gap: 6px;
            }
            .pn-val-pill {
                background: rgba(255,255,255,0.05);
                border: 1px solid rgba(255,255,255,0.1);
                color: #cbd5e1;
                padding: 3px 8px;
                border-radius: 6px;
                font-size: 10px;
                font-weight: 600;
            }

            .pn-video-col {
                height: 100%;
                max-height: 220px;
                display: flex;
                align-items: center;
                justify-content: center;
            }
            .pn-video-wrapper {
                width: 100%;
                height: 100%;
                max-height: 200px;
                border-radius: 12px;
                overflow: hidden;
                position: relative;
                border: 1px solid rgba(255,255,255,0.15);
                box-shadow: 0 10px 30px rgba(0,0,0,0.5);
                background: #000;
            }
            .pn-video-el {
                width: 100%;
                height: 100%;
                object-fit: cover;
                display: block;
            }
            .pn-video-overlay {
                position: absolute;
                bottom: 8px;
                left: 8px;
            }
            .pn-video-tag {
                background: rgba(0,0,0,0.7);
                backdrop-filter: blur(8px);
                color: #fff;
                font-size: 9px;
                font-weight: 700;
                padding: 2px 8px;
                border-radius: 10px;
                border: 1px solid rgba(255,255,255,0.2);
            }

            
            /* ══════ 🎯 ALINEACIÓN & CENTRADO DE TARJETAS DE PRESENTACIÓN ══════ */
            
            /* Alineación: Izquierda */
            .prontera-nosotros-container.pn-card-align-left .pn-member-card {
                align-items: flex-start !important;
                text-align: left !important;
            }
            .prontera-nosotros-container.pn-card-align-left .pn-card-top {
                flex-direction: row !important;
                justify-content: flex-start !important;
                align-items: center !important;
                text-align: left !important;
                width: 100% !important;
            }
            .prontera-nosotros-container.pn-card-align-left .pn-avatar,
            .prontera-nosotros-container.pn-card-align-left .pn-avatar-placeholder {
                margin: 0 !important;
            }
            .prontera-nosotros-container.pn-card-align-left .pn-member-info {
                text-align: left !important;
                width: auto !important;
            }
            .prontera-nosotros-container.pn-card-align-left .pn-member-name,
            .prontera-nosotros-container.pn-card-align-left .pn-member-role,
            .prontera-nosotros-container.pn-card-align-left .pn-member-bio {
                text-align: left !important;
                width: 100% !important;
            }
            .prontera-nosotros-container.pn-card-align-left .pn-skills-row {
                justify-content: flex-start !important;
                width: 100% !important;
            }
            .prontera-nosotros-container.pn-card-align-left .pn-social-row {
                justify-content: flex-start !important;
                width: 100% !important;
            }

            /* Alineación: Centrado Total */
            .prontera-nosotros-container.pn-card-align-center .pn-member-card {
                align-items: center !important;
                text-align: center !important;
            }
            .prontera-nosotros-container.pn-card-align-center .pn-card-top {
                flex-direction: column !important;
                justify-content: center !important;
                align-items: center !important;
                text-align: center !important;
                width: 100% !important;
                gap: 6px !important;
            }
            .prontera-nosotros-container.pn-card-align-center .pn-avatar,
            .prontera-nosotros-container.pn-card-align-center .pn-avatar-placeholder {
                margin: 0 auto !important;
            }
            .prontera-nosotros-container.pn-card-align-center .pn-member-info {
                text-align: center !important;
                width: 100% !important;
            }
            .prontera-nosotros-container.pn-card-align-center .pn-member-name,
            .prontera-nosotros-container.pn-card-align-center .pn-member-role,
            .prontera-nosotros-container.pn-card-align-center .pn-member-bio {
                text-align: center !important;
                width: 100% !important;
            }
            .prontera-nosotros-container.pn-card-align-center .pn-skills-row {
                justify-content: center !important;
                width: 100% !important;
            }
            .prontera-nosotros-container.pn-card-align-center .pn-social-row {
                justify-content: center !important;
                width: 100% !important;
            }

            /* Alineación: Derecha */
            .prontera-nosotros-container.pn-card-align-right .pn-member-card {
                align-items: flex-end !important;
                text-align: right !important;
            }
            .prontera-nosotros-container.pn-card-align-right .pn-card-top {
                flex-direction: row-reverse !important;
                justify-content: flex-start !important;
                align-items: center !important;
                text-align: right !important;
                width: 100% !important;
            }
            .prontera-nosotros-container.pn-card-align-right .pn-avatar,
            .prontera-nosotros-container.pn-card-align-right .pn-avatar-placeholder {
                margin: 0 !important;
            }
            .prontera-nosotros-container.pn-card-align-right .pn-member-info {
                text-align: right !important;
                width: 100% !important;
            }
            .prontera-nosotros-container.pn-card-align-right .pn-member-name,
            .prontera-nosotros-container.pn-card-align-right .pn-member-role,
            .prontera-nosotros-container.pn-card-align-right .pn-member-bio {
                text-align: right !important;
                width: 100% !important;
            }
            .prontera-nosotros-container.pn-card-align-right .pn-skills-row {
                justify-content: flex-end !important;
                width: 100% !important;
            }
            .prontera-nosotros-container.pn-card-align-right .pn-social-row {
                justify-content: flex-end !important;
                width: 100% !important;
            }

            /* ══════ 📐 DISPOSICIÓN ESTRUCTURAL DE TARJETAS ══════ */
            
            /* Vertical Estándar */
            .prontera-nosotros-container.pn-card-layout-stacked .pn-member-card {
                flex: 0 0 280px !important;
            }

            /* Horizontal Compacta */
            .prontera-nosotros-container.pn-card-layout-horizontal .pn-member-card {
                flex: 0 0 330px !important;
                padding: 12px 14px !important;
            }
            .prontera-nosotros-container.pn-card-layout-horizontal .pn-card-top {
                flex-direction: row !important;
                align-items: center !important;
                gap: 12px !important;
            }
            .prontera-nosotros-container.pn-card-layout-horizontal .pn-avatar,
            .prontera-nosotros-container.pn-card-layout-horizontal .pn-avatar-placeholder {
                width: 44px !important;
                height: 44px !important;
                flex-shrink: 0 !important;
            }

            /* Retrato Heroico */
            .prontera-nosotros-container.pn-card-layout-heroic .pn-member-card {
                flex: 0 0 250px !important;
                padding: 16px 12px !important;
            }
            .prontera-nosotros-container.pn-card-layout-heroic .pn-card-top {
                flex-direction: column !important;
                align-items: center !important;
                margin-bottom: 4px !important;
            }
            .prontera-nosotros-container.pn-card-layout-heroic .pn-avatar,
            .prontera-nosotros-container.pn-card-layout-heroic .pn-avatar-placeholder {
                width: 58px !important;
                height: 58px !important;
                font-size: 26px !important;
                border-width: 3px !important;
                margin-bottom: 4px !important;
            }
            .prontera-nosotros-container.pn-card-layout-heroic .pn-member-name {
                font-size: 13.5px !important;
            }
.pn-card-top {
                justify-content: flex-start;
                text-align: left;
            }
            .prontera-nosotros-container.pn-card-align-left .pn-skills-row {
                justify-content: flex-start;
            }
            .prontera-nosotros-container.pn-card-align-left .pn-social-row {
                justify-content: flex-start;
            }

            .prontera-nosotros-container.pn-card-align-center .pn-member-card {
                text-align: center;
                align-items: center;
            }
            .prontera-nosotros-container.pn-card-align-center .pn-card-top {
                flex-direction: column;
                justify-content: center;
                align-items: center;
                text-align: center;
                gap: 4px;
            }
            .prontera-nosotros-container.pn-card-align-center .pn-member-info {
                text-align: center;
                width: 100%;
            }
            .prontera-nosotros-container.pn-card-align-center .pn-member-name,
            .prontera-nosotros-container.pn-card-align-center .pn-member-role,
            .prontera-nosotros-container.pn-card-align-center .pn-member-bio {
                text-align: center;
            }
            .prontera-nosotros-container.pn-card-align-center .pn-skills-row {
                justify-content: center;
            }
            .prontera-nosotros-container.pn-card-align-center .pn-social-row {
                justify-content: center;
                width: 100%;
            }

            .prontera-nosotros-container.pn-card-align-right .pn-member-card {
                text-align: right;
            }
            .prontera-nosotros-container.pn-card-align-right .pn-card-top {
                flex-direction: row-reverse;
                justify-content: flex-start;
                text-align: right;
            }
            .prontera-nosotros-container.pn-card-align-right .pn-member-info {
                text-align: right;
            }
            .prontera-nosotros-container.pn-card-align-right .pn-member-name,
            .prontera-nosotros-container.pn-card-align-right .pn-member-role,
            .prontera-nosotros-container.pn-card-align-right .pn-member-bio {
                text-align: right;
            }
            .prontera-nosotros-container.pn-card-align-right .pn-skills-row {
                justify-content: flex-end;
            }
            .prontera-nosotros-container.pn-card-align-right .pn-social-row {
                justify-content: flex-end;
            }

            /* ══════ 📐 DISPOSICIÓN ESTRUCTURAL DE TARJETAS ══════ */
            .prontera-nosotros-container.pn-card-layout-horizontal .pn-member-card {
                flex: 0 0 310px;
                padding: 10px 12px;
            }
            .prontera-nosotros-container.pn-card-layout-heroic .pn-member-card {
                flex: 0 0 250px;
                padding: 14px 10px;
            }
            .prontera-nosotros-container.pn-card-layout-heroic .pn-avatar,
            .prontera-nosotros-container.pn-card-layout-heroic .pn-avatar-placeholder {
                width: 50px;
                height: 50px;
                font-size: 22px;
                border-width: 2px;
            }

            /* Zona Equipo */
            .pn-team-zone {
                flex-shrink: 0;
                padding-top: 8px;
                border-top: 1px solid rgba(255,255,255,0.08);
            }
            .pn-team-header {
                display: flex;
                align-items: center;
                justify-content: space-between;
                margin-bottom: 8px;
            }
            .pn-team-title-wrap {
                display: flex;
                align-items: center;
                gap: 6px;
            }
            .pn-team-icon {
                font-size: 13px;
            }
            .pn-team-heading {
                font-size: 11px;
                font-weight: 600;
                text-transform: uppercase;
                letter-spacing: 0.08em;
                color: var(--pn-primary);
            }
            .pn-team-swipe-hint {
                font-size: 9px;
                color: #64748b;
                font-weight: 700;
                text-transform: uppercase;
            }

            .pn-team-carousel {
                display: flex;
                gap: 12px;
                overflow-x: auto;
                scroll-snap-type: x mandatory;
                padding-bottom: 4px;
                -webkit-overflow-scrolling: touch;
                scrollbar-width: none;
            }
            .pn-team-carousel::-webkit-scrollbar {
                display: none;
            }

            .pn-member-card {
                flex: 0 0 280px;
                scroll-snap-align: start;
                background: rgba(18, 20, 36, 0.75);
                backdrop-filter: blur(12px);
                border: 1px solid rgba(255,255,255,0.1);
                border-radius: 12px;
                padding: 12px;
                box-sizing: border-box;
                display: flex;
                flex-direction: column;
                justify-content: space-between;
                gap: 8px;
                transition: transform 0.2s ease, border-color 0.2s ease, box-shadow 0.2s ease;
            }
            .pn-member-card:hover {
                transform: translateY(-2px);
                border-color: rgba(var(--pn-primary-rgb), 0.4);
                box-shadow: 0 6px 20px rgba(var(--pn-primary-rgb),0.15);
            }

            /* ══════ 5 ESTILOS DE TARJETA CON ALTO CONTRASTE VISUAL ══════ */
            
            /* 1. Glassmorphism */
            .prontera-style-glassmorphism .pn-member-card {
                background: rgba(255, 255, 255, 0.05) !important;
                backdrop-filter: blur(20px) !important;
                -webkit-backdrop-filter: blur(20px) !important;
                border: 1px solid rgba(255, 255, 255, 0.18) !important;
                box-shadow: 0 12px 36px 0 rgba(0, 0, 0, 0.45) !important;
                border-radius: 14px !important;
            }
            .prontera-style-glassmorphism .pn-member-card:hover {
                border-color: rgba(255, 255, 255, 0.4) !important;
                box-shadow: 0 16px 40px rgba(0, 0, 0, 0.6) !important;
            }

            /* 2. Neón Glow */
            .prontera-style-neon_glow .pn-member-card {
                background: rgba(4, 8, 16, 0.95) !important;
                border: 2px solid var(--pn-primary, #00d4aa) !important;
                box-shadow: 0 0 24px rgba(var(--pn-primary-rgb, 0, 212, 170), 0.45), inset 0 0 15px rgba(var(--pn-primary-rgb, 0, 212, 170), 0.15) !important;
                border-radius: 12px !important;
            }
            .prontera-style-neon_glow .pn-member-name {
                color: #fff !important;
                text-shadow: 0 0 10px rgba(var(--pn-primary-rgb, 0, 212, 170), 0.7);
            }
            .prontera-style-neon_glow .pn-member-role {
                color: var(--pn-primary, #00d4aa) !important;
                text-shadow: 0 0 8px rgba(var(--pn-primary-rgb, 0, 212, 170), 0.5);
            }
            .prontera-style-neon_glow .pn-avatar {
                border: 2px solid var(--pn-primary, #00d4aa) !important;
                box-shadow: 0 0 14px rgba(var(--pn-primary-rgb, 0, 212, 170), 0.8) !important;
            }
            .prontera-style-neon_glow .pn-skill-pill {
                background: rgba(var(--pn-primary-rgb, 0, 212, 170), 0.2) !important;
                border: 1px solid var(--pn-primary, #00d4aa) !important;
                color: var(--pn-primary, #00d4aa) !important;
            }
            .prontera-style-neon_glow .pn-social-btn {
                border: 1px solid var(--pn-primary, #00d4aa) !important;
                color: var(--pn-primary, #00d4aa) !important;
            }

            /* 3. Brutalist Tech */
            .prontera-style-brutalist_card .pn-member-card {
                background: #000000 !important;
                border: 3px solid #ffffff !important;
                box-shadow: 6px 6px 0px var(--pn-primary, #00d4aa) !important;
                border-radius: 0px !important;
            }
            .prontera-style-brutalist_card .pn-avatar,
            .prontera-style-brutalist_card .pn-avatar-placeholder {
                border-radius: 0px !important;
                border: 2px solid #ffffff !important;
            }
            .prontera-style-brutalist_card .pn-member-name {
                font-family: monospace, sans-serif !important;
                text-transform: uppercase !important;
                font-weight: 600 !important;
                font-size: 13px !important;
                color: #fff !important;
            }
            .prontera-style-brutalist_card .pn-member-role {
                font-family: monospace !important;
                color: var(--pn-primary, #00d4aa) !important;
                font-weight: 600 !important;
            }
            .prontera-style-brutalist_card .pn-skill-pill {
                border-radius: 0px !important;
                background: #ffffff !important;
                color: #000000 !important;
                font-weight: 600 !important;
                font-family: monospace !important;
                border: none !important;
            }
            .prontera-style-brutalist_card .pn-social-btn {
                border-radius: 0px !important;
                background: #ffffff !important;
                color: #000000 !important;
                font-weight: bold;
            }

            /* 4. Minimal Dark */
            .prontera-style-minimal_dark .pn-member-card {
                background: #090b10 !important;
                border: 1px solid rgba(255, 255, 255, 0.08) !important;
                box-shadow: none !important;
                border-radius: 6px !important;
            }
            .prontera-style-minimal_dark .pn-avatar {
                border: 1px solid #334155 !important;
            }
            .prontera-style-minimal_dark .pn-member-name {
                color: #f1f5f9 !important;
                font-weight: 600;
            }
            .prontera-style-minimal_dark .pn-member-role {
                color: #64748b !important;
            }
            .prontera-style-minimal_dark .pn-skill-pill {
                background: #1e293b !important;
                border: 1px solid #334155 !important;
                color: #94a3b8 !important;
            }

            /* 5. Gold Luxury */
            .prontera-style-gold_luxury .pn-member-card {
                background: linear-gradient(135deg, #18140a 0%, #282010 50%, #120f06 100%) !important;
                border: 1.5px solid #c9a84c !important;
                box-shadow: 0 10px 30px rgba(201, 168, 76, 0.25), inset 0 1px 0 rgba(254, 240, 138, 0.3) !important;
                border-radius: 12px !important;
            }
            .prontera-style-gold_luxury .pn-member-name {
                color: #fef08a !important;
                font-family: "Playfair Display", Georgia, serif !important;
                font-size: 13px !important;
                font-weight: 700 !important;
            }
            .prontera-style-gold_luxury .pn-member-role {
                color: #c9a84c !important;
                font-family: "Playfair Display", Georgia, serif !important;
                font-style: italic !important;
                font-size: 11px !important;
            }
            .prontera-style-gold_luxury .pn-avatar {
                border: 2px solid #c9a84c !important;
                box-shadow: 0 0 12px rgba(201, 168, 76, 0.5) !important;
            }
            .prontera-style-gold_luxury .pn-skill-pill {
                background: rgba(201, 168, 76, 0.18) !important;
                border: 1px solid rgba(201, 168, 76, 0.5) !important;
                color: #fef08a !important;
            }
            .prontera-style-gold_luxury .pn-social-btn {
                background: rgba(201, 168, 76, 0.15) !important;
                border: 1px solid #c9a84c !important;
                color: #fef08a !important;
            }

            .pn-card-top {
                display: flex;
                align-items: center;
                gap: 10px;
            }
            .pn-avatar {
                width: 38px;
                height: 38px;
                border-radius: 50%;
                object-fit: cover;
                border: 2px solid var(--pn-primary, #00d4aa);
                flex-shrink: 0;
            }
            .pn-avatar-placeholder {
                width: 38px;
                height: 38px;
                border-radius: 50%;
                background: #1e293b;
                display: flex;
                align-items: center;
                justify-content: center;
                font-size: 18px;
                border: 1px solid rgba(255,255,255,0.1);
                flex-shrink: 0;
            }
            .pn-member-info {
                overflow: hidden;
            }
            .pn-member-name {
                font-size: 12px;
                font-weight: 700;
                color: #fff;
                margin: 0 0 2px 0;
                white-space: nowrap;
                overflow: hidden;
                text-overflow: ellipsis;
            }
            .pn-member-role {
                font-size: 10px;
                color: var(--pn-primary);
                font-weight: 600;
                white-space: nowrap;
                overflow: hidden;
                text-overflow: ellipsis;
            }

            .pn-skills-row {
                display: flex;
                flex-wrap: wrap;
                gap: 4px;
            }
            .pn-skill-pill {
                background: rgba(var(--pn-primary-rgb), 0.12);
                border: 1px solid rgba(var(--pn-primary-rgb), 0.25);
                color: var(--pn-primary);
                padding: 1px 6px;
                border-radius: 4px;
                font-size: 8.5px;
                font-weight: 700;
            }

            .pn-member-bio {
                font-size: 10.5px;
                color: var(--pn-text);
                line-height: 1.35;
                margin: 0;
                display: -webkit-box;
                -webkit-line-clamp: 2;
                -webkit-box-orient: vertical;
                overflow: hidden;
            }

            .pn-social-row {
                display: flex;
                align-items: center;
                gap: 6px;
                padding-top: 4px;
                border-top: 1px dashed rgba(255,255,255,0.08);
            }
            .pn-social-btn {
                width: 26px;
                height: 26px;
                border-radius: 6px;
                background: rgba(255,255,255,0.06);
                display: inline-flex;
                align-items: center;
                justify-content: center;
                text-decoration: none;
                font-size: 12px;
                transition: background-color 0.2s ease, border-color 0.2s ease, color 0.2s ease, opacity 0.2s ease;
            }
            .pn-social-btn:hover {
                background: var(--pn-primary, #00d4aa);
                transform: scale(1.1);
            }

            @media (max-width: 768px) {
                .prontera-nosotros-container {
                    padding: 12px 14px;
                }
                .pn-hero-zone {
                    grid-template-columns: 1fr !important;
                    gap: 10px !important;
                }
                .pn-video-col {
                    display: none;
                }
                .pn-member-card {
                    flex: 0 0 240px;
            }
        </style>
        <script>
        (function() {
            var c = document.getElementById('<?php echo esc_js($wrapper_id); ?>');
            if (!c) return;

            // Exponer API para que el botón de swipe de Prontera SPA controle la vista
            window.pronteraNextSlide = function() {
                var carousel = c.querySelector('.pn-team-carousel');
                if (carousel) {
                    carousel.scrollBy({ left: 260, behavior: 'smooth' });
                } else {
                    window.scrollBy({ top: window.innerHeight * 0.7, behavior: 'smooth' });
                }
                if (navigator.vibrate) {
                    try { navigator.vibrate(35); } catch(e){}
                }
            };

            window.pronteraPrevSlide = function() {
                var carousel = c.querySelector('.pn-team-carousel');
                if (carousel) {
                    carousel.scrollBy({ left: -260, behavior: 'smooth' });
                } else {
                    window.scrollBy({ top: -window.innerHeight * 0.7, behavior: 'smooth' });
                }
                if (navigator.vibrate) {
                    try { navigator.vibrate(35); } catch(e){}
                }
            };

            var carouselEl = c.querySelector('.pn-team-carousel');
            if (carouselEl) {
                carouselEl.addEventListener('wheel', function(e) {
                    if (Math.abs(e.deltaY) > Math.abs(e.deltaX)) {
                        if ((e.deltaY > 0 && carouselEl.scrollLeft + carouselEl.clientWidth < carouselEl.scrollWidth - 10) ||
                            (e.deltaY < 0 && carouselEl.scrollLeft > 10)) {
                            e.preventDefault();
                            carouselEl.scrollLeft += e.deltaY;
                        }
                    }
                }, { passive: false });
            }

            var startX = 0, startY = 0;
            c.addEventListener('touchstart', function(e) {
                if (e.touches.length === 1) {
                    startX = e.touches[0].clientX;
                    startY = e.touches[0].clientY;
                }
            }, { passive: true });
            c.addEventListener('touchend', function(e) {
                if (e.changedTouches.length === 1) {
                    var diffX = e.changedTouches[0].clientX - startX;
                    var diffY = e.changedTouches[0].clientY - startY;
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
        })();
        </script>
        <?php
    }

    public static function render_admin_tab($spa_opts) {
        $instances = self::get_instances();

        // Handle delete instance via GET
        if (!empty($_GET['action']) && $_GET['action'] === 'delete_nosotros_instance' && !empty($_GET['instance']) && check_admin_referer('delete_n_inst_' . $_GET['instance'])) {
            $del_id = sanitize_key($_GET['instance']);
            if ($del_id !== 'default' && isset($instances[$del_id])) {
                unset($instances[$del_id]);
                $opts = Prontera_Plugin::get_spa_options();
                $opts['nosotros_instances'] = $instances;
                update_option(Prontera_Plugin::SPA_OPT_KEY, $opts);
                echo '<script>window.location.href="admin.php?page=prontera-spa&tab=nosotros";</script>';
                exit;
            }
        }

        // Handle create instance via GET
        if (!empty($_GET['action']) && $_GET['action'] === 'create_nosotros_instance' && !empty($_GET['new_id']) && check_admin_referer('create_n_inst')) {
            $new_id = sanitize_key($_GET['new_id']);
            $new_title = sanitize_text_field($_GET['new_title'] ?? ('Nosotros ' . $new_id));
            if (!empty($new_id) && !isset($instances[$new_id])) {
                $base_cfg = $instances['default'] ?? reset($instances) ?: self::default_instance($new_id);
                $instances[$new_id] = array_merge($base_cfg, [
                    'id'    => $new_id,
                    'title' => $new_title,
                ]);
                $opts = Prontera_Plugin::get_spa_options();
                $opts['nosotros_instances'] = $instances;
                update_option(Prontera_Plugin::SPA_OPT_KEY, $opts);
                echo '<script>window.location.href="admin.php?page=prontera-spa&tab=nosotros&instance=' . esc_js($new_id) . '";</script>';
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
        $team       = $active_cfg['nosotros_team_members'] ?? [];
        $view_url   = site_url('/' . self::QV_SLUG . ($active_id !== 'default' ? '?id=' . $active_id : ''));
        ?>
        <style>
            .n-admin-container {
                background: #121424;
                border: 1px solid rgba(255,255,255,0.08);
                border-radius: 14px;
                padding: 22px;
                color: #fff;
                width: 100%;
                max-width: 100%;
                box-sizing: border-box;
                font-family: inherit;
            }
            .n-nav-bar {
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
            .n-split-layout {
                display: grid;
                grid-template-columns: 1fr 480px;
                gap: 22px;
                align-items: start;
            }
            @media (max-width: 1200px) {
                .n-split-layout { grid-template-columns: 1fr; }
            }
            .n-subtabs-nav {
                display: flex;
                gap: 8px;
                margin-bottom: 16px;
                border-bottom: 1px solid #374151;
                padding-bottom: 10px;
            }
            .n-subtab-btn {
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
            .n-subtab-btn:hover {
                color: #fff;
                border-color: #4b5563;
            }
            .n-subtab-btn.active {
                background: #2563eb;
                color: #ffffff;
                border-color: #2563eb;
                font-weight: 600;
                box-shadow: none;
            }
            .n-subtab-panel {
                display: none;
            }
            .n-subtab-panel.active {
                display: block;
            }
            .n-panel-card {
                background: #1f2937;
                border: 1px solid #374151;
                border-radius: 8px;
                padding: 16px 18px;
                margin-bottom: 16px;
            }
            .n-panel-card-title {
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
            .n-member-card-edit {
                background: #111827;
                border: 1px solid #374151;
                border-radius: 8px;
                padding: 14px;
                margin-bottom: 12px;
            }
            #n-live-preview-box {
                position: sticky;
                top: 32px;
                background: #111827;
                border: 1px solid #374151;
                border-radius: 8px;
                padding: 14px;
                box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1);
            }
        </style>

        <div class="n-admin-container">
            <!-- Header -->
            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px; margin-bottom:18px; border-bottom:1px solid #374151; padding-bottom:16px;">
                <div>
                    <h2 style="margin:0; color:#f3f4f6; font-size:20px; display:flex; align-items:center; gap:10px;">
                        <span>👥</span> Módulo Nosotros — Presentación Institucional, Manifiesto & Equipo
                    </h2>
                    <p style="margin:4px 0 0 0; color:#9ca3af; font-size:13px;">
                        Ruta virtual: <code style="background:#111827; color:#38bdf8; border:1px solid #374151; padding:2px 8px; border-radius:4px;"><?php echo esc_html('/prontera_nosotros' . ($active_id !== 'default' ? '?id=' . $active_id : '')); ?></code>
                    </p>
                </div>
                <div style="display:flex; align-items:center; gap:10px;">
                    <a href="<?php echo esc_url($view_url); ?>" target="_blank" style="background:#2563eb; color:#ffffff; padding:8px 16px; border-radius:6px; font-weight:600; font-size:12px; text-decoration:none; display:inline-flex; align-items:center; gap:6px;">
                        <span>🔗</span> Ver Nosotros en Vivo
                    </a>
                </div>
            </div>

            <!-- Instance Selector Bar -->
            <div class="n-nav-bar">
                <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                    <span style="font-size:11px; font-weight:700; color:#9ca3af; text-transform:uppercase; margin-right:4px;">📂 Páginas Nosotros:</span>
                    <?php foreach ($instances as $inst_key => $inst_data): 
                        $is_act = ($active_id === $inst_key);
                        $cnt = count($inst_data['nosotros_team_members'] ?? []);
                    ?>
                        <a href="admin.php?page=prontera-spa&tab=nosotros&instance=<?php echo esc_attr($inst_key); ?>" style="display:inline-flex; align-items:center; gap:6px; padding:6px 14px; border-radius:6px; font-size:12px; font-weight:600; text-decoration:none; transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease, opacity 0.15s ease; <?php echo $is_act ? 'background:#2563eb; color:#ffffff; border:1px solid #2563eb;' : 'background:#1f2937; color:#9ca3af; border:1px solid #374151;'; ?>">
                            👥 <?php echo esc_html($inst_data['title'] ?? $inst_key); ?>
                            <span style="background:<?php echo $is_act ? '#1d4ed8' : '#374151'; ?>; color:<?php echo $is_act ? '#ffffff' : '#d1d5db'; ?>; font-size:10px; padding:2px 6px; border-radius:4px; font-weight:700;"><?php echo $cnt; ?> miembros</span>
                        </a>
                    <?php endforeach; ?>
                </div>

                <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                    <button type="button" onclick="nCreateNewInstance()" style="background:#2563eb; color:#fff; border:1px solid #2563eb; border-radius:6px; padding:7px 14px; font-weight:600; font-size:12px; cursor:pointer;">
                        ➕ Nueva Página Nosotros
                    </button>
                    <button type="button" onclick="nCopyShortcode('<?php echo esc_js($active_id); ?>')" style="background:#1f2937; color:#d1d5db; border:1px solid #374151; border-radius:6px; padding:7px 12px; font-weight:600; font-size:12px; cursor:pointer;">
                        📋 Shortcode
                    </button>
                    <?php if ($active_id !== 'default'): ?>
                        <button type="button" onclick="nDeleteCurrentInstance('<?php echo esc_js($active_id); ?>')" style="background:#dc2626; color:#fff; border:1px solid #dc2626; border-radius:6px; padding:7px 12px; font-weight:600; font-size:12px; cursor:pointer;">
                            🗑Eliminar
                        </button>
                    <?php endif; ?>
                </div>
            </div>

            <script>
            function nCreateNewInstance() {
                var slug = prompt("Ingresá el identificador único (Slug/ID) para la nueva página de Nosotros:\n(ej: manifiesto, historia, equipo, etc.)");
                if (!slug) return;
                slug = slug.toLowerCase().replace(/[^a-z0-9_-]/g, '');
                if (!slug) { alert('Identificador no válido.'); return; }
                var title = prompt("Ingresá el Título de la página:", "Nosotros " + slug);
                if (title === null) return;
                var nonce = "<?php echo wp_create_nonce('create_n_inst'); ?>";
                window.location.href = 'admin.php?page=prontera-spa&tab=nosotros&action=create_nosotros_instance&new_id=' + encodeURIComponent(slug) + '&new_title=' + encodeURIComponent(title) + '&_wpnonce=' + nonce;
            }

            function nDeleteCurrentInstance(instId) {
                if (confirm('¿Estás seguro de eliminar la página de Nosotros "' + instId + '"? Esta acción no se puede deshacer.')) {
                    var nonce = "<?php echo wp_create_nonce('delete_n_inst_'); ?>" + instId;
                    window.location.href = 'admin.php?page=prontera-spa&tab=nosotros&action=delete_nosotros_instance&instance=' + encodeURIComponent(instId) + '&_wpnonce=' + nonce;
                }
            }

            function nCopyShortcode(instId) {
                var sc = '[prontera_nosotros' + (instId !== 'default' ? ' id="' + instId + '"' : '') + ']';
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

            <form method="post" action="options.php" id="n-admin-form">
                <?php settings_fields(Prontera_Plugin::SPA_OPT_GROUP); ?>
                <input type="hidden" name="prontera_spa_options[tab_context]" value="nosotros">
                <input type="hidden" name="prontera_spa_options[active_nosotros_instance]" value="<?php echo esc_attr($active_id); ?>">
                <input type="hidden" name="prontera_spa_options[nosotros_instances][<?php echo esc_attr($active_id); ?>][id]" value="<?php echo esc_attr($active_id); ?>">

                <!-- SPLIT VIEW: CONTROLS LEFT | STICKY PREVIEW RIGHT -->
                <div class="n-split-layout">
                    <!-- LEFT COLUMN -->
                    <div>
                        <!-- Subtabs Navigation -->
                        <div class="n-subtabs-nav">
                            <button type="button" class="n-subtab-btn active" data-tab="content">🎛1. Manifiesto & Video</button>
                            <button type="button" class="n-subtab-btn" data-tab="team">👥 2. Integrantes & Equipo (<span id="n-team-count"><?php echo count($team); ?></span>)</button>
                            <button type="button" class="n-subtab-btn" data-tab="layout">📐 3. Disposición & Estilos</button>
                            <button type="button" class="n-subtab-btn" data-tab="colors">4. Paleta de Colores</button>
                        </div>

                        <!-- ─── SUB-TAB 1: MANIFIESTO & VIDEO ─── -->
                        <div id="n-tab-content" class="n-subtab-panel active">
                            <!-- Nombre Global de la Instancia -->
                            <div class="n-panel-card">
                                <div class="n-panel-card-title">🏷Nombre de la Instancia</div>
                                <input type="text" id="n-title-input-global" name="prontera_spa_options[nosotros_instances][<?php echo esc_attr($active_id); ?>][title]" value="<?php echo esc_attr($active_cfg['title'] ?? 'Nosotros & Manifiesto'); ?>" placeholder="ej: Nosotros & Manifiesto" class="v-input-text" style="font-weight:700;">
                            </div>

                            <!-- Textos del Manifiesto -->
                            <div class="n-panel-card">
                                <div class="n-panel-card-title">📜 Textos Principales & Historia</div>
                                <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap:12px; margin-bottom:12px;">
                                    <div>
                                        <label class="v-field-label">Título Principal (H1)</label>
                                        <input type="text" id="n-main-title-input" name="prontera_spa_options[nosotros_instances][<?php echo esc_attr($active_id); ?>][nosotros_title]" value="<?php echo esc_attr($active_cfg['nosotros_title']); ?>" class="v-input-text">
                                    </div>
                                    <div>
                                        <label class="v-field-label">Subtítulo / Bajada</label>
                                        <input type="text" id="n-subtitle-input" name="prontera_spa_options[nosotros_instances][<?php echo esc_attr($active_id); ?>][nosotros_subtitle]" value="<?php echo esc_attr($active_cfg['nosotros_subtitle']); ?>" class="v-input-text">
                                    </div>
                                    <div>
                                        <label class="v-field-label">Badge de Año / Ubicación</label>
                                        <input type="text" id="n-badge-input" name="prontera_spa_options[nosotros_instances][<?php echo esc_attr($active_id); ?>][nosotros_badge]" value="<?php echo esc_attr($active_cfg['nosotros_badge']); ?>" class="v-input-text">
                                    </div>
                                </div>

                                <div>
                                    <label class="v-field-label">Carta de Presentación / Historia</label>
                                    <textarea id="n-story-input" name="prontera_spa_options[nosotros_instances][<?php echo esc_attr($active_id); ?>][nosotros_story]" rows="4" class="v-input-text" style="resize:vertical;"><?php echo esc_textarea($active_cfg['nosotros_story']); ?></textarea>
                                </div>
                            </div>

                            <!-- Video Institucional -->
                            <div class="n-panel-card">
                                <div class="n-panel-card-title">🎥 Video Institucional (Reel / Teaser)</div>
                                <div style="display:grid; grid-template-columns: 1fr; gap:10px; margin-bottom:12px;">
                                    <div>
                                        <label class="v-field-label">URL del Video (MP4 / WebM / Reel)</label>
                                        <div style="display:flex; gap:6px;">
                                            <input type="text" id="n-video-url-input" name="prontera_spa_options[nosotros_instances][<?php echo esc_attr($active_id); ?>][nosotros_video_url]" value="<?php echo esc_attr($active_cfg['nosotros_video_url']); ?>" placeholder="https://.../brand-video.mp4" class="v-input-text" style="flex:1;">
                                            <button type="button" id="n-pick-video-btn" style="background:#1f2937; color:#d1d5db; border:1px solid #374151; border-radius:6px; padding:6px 12px; font-size:12px; font-weight:600; cursor:pointer; flex-shrink:0;">🎬 Medios</button>
                                        </div>
                                    </div>
                                    <div>
                                        <label class="v-field-label">Poster / Miniatura de Video</label>
                                        <div style="display:flex; gap:6px;">
                                            <input type="text" id="n-poster-url-input" name="prontera_spa_options[nosotros_instances][<?php echo esc_attr($active_id); ?>][nosotros_video_poster]" value="<?php echo esc_attr($active_cfg['nosotros_video_poster']); ?>" placeholder="https://.../poster.jpg" class="v-input-text" style="flex:1;">
                                            <button type="button" id="n-pick-poster-btn" style="background:#1f2937; color:#d1d5db; border:1px solid #374151; border-radius:6px; padding:6px 12px; font-size:12px; font-weight:600; cursor:pointer; flex-shrink:0;">Medios</button>
                                        </div>
                                    </div>
                                </div>

                                <div style="display:flex; gap:16px;">
                                    <label class="v-toggle-row" style="flex:1;">
                                        <span>▶Reproducción Automática (Autoplay)</span>
                                        <label class="cb-toggle">
                                            <input type="checkbox" name="prontera_spa_options[nosotros_instances][<?php echo esc_attr($active_id); ?>][nosotros_video_autoplay]" value="1" <?php checked(!empty($active_cfg['nosotros_video_autoplay'])); ?>>
                                            <span class="cb-toggle-slider"></span>
                                        </label>
                                    </label>
                                    <label class="v-toggle-row" style="flex:1;">
                                        <span>🔇 Video Silenciado (Muted)</span>
                                        <label class="cb-toggle">
                                            <input type="checkbox" name="prontera_spa_options[nosotros_instances][<?php echo esc_attr($active_id); ?>][nosotros_video_muted]" value="1" <?php checked(!empty($active_cfg['nosotros_video_muted'])); ?>>
                                            <span class="cb-toggle-slider"></span>
                                        </label>
                                    </label>
                                </div>
                            </div>

                            <!-- Superposición & Header -->
                            <div class="n-panel-card">
                                <div class="n-panel-card-title">🕹Superposición & Header</div>
                                <div class="v-toggle-row">
                                    <label style="cursor:pointer;" for="n-behind-header-check">
                                        <span style="font-weight:700; color:#fff;">Pasar por Detrás del Header (Full Bleed)</span>
                                        <div style="font-size:11px; color:#94a3b8; margin-top:2px;">El módulo ocupa el 100% de la ventana hasta el borde superior de la pantalla y el menú/header flota con fondo translúcido difuminado por encima (igual que en Videacao).</div>
                                    </label>
                                    <label class="cb-toggle" style="flex-shrink:0;">
                                        <input type="checkbox" id="n-behind-header-check" name="prontera_spa_options[nosotros_instances][<?php echo esc_attr($active_id); ?>][behind_header]" value="1" <?php checked(!empty($active_cfg['behind_header'])); ?> onchange="updateNosotrosLivePreview()">
                                        <span class="cb-toggle-slider"></span>
                                    </label>
                                </div>
                            </div>
                        </div>

                        <!-- ─── SUB-TAB 2: INTEGRANTES & EQUIPO ─── -->
                        <div id="n-tab-team" class="n-subtab-panel">
                            <!-- Visibilidad Global de Redes Sociales -->
                            <div class="n-panel-card" style="margin-bottom:16px;">
                                <div class="n-panel-card-title">👁Visibilidad de Redes Sociales</div>
                                <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap:12px;">
                                    <div class="v-toggle-row" style="margin:0; background:rgba(0,0,0,0.2); padding:8px 12px; border-radius:8px; border:1px solid rgba(255,255,255,0.05);">
                                        <span style="font-size:12px; color:#cbd5e1; font-weight:600;">💼 Ocultar LinkedIn</span>
                                        <label class="cb-toggle">
                                            <input type="checkbox" name="prontera_spa_options[nosotros_instances][<?php echo esc_attr($active_id); ?>][nosotros_hide_linkedin]" value="1" <?php checked(!empty($active_cfg['nosotros_hide_linkedin'])); ?> onchange="updateNosotrosLivePreview()">
                                            <span class="cb-toggle-slider"></span>
                                        </label>
                                    </div>
                                    <div class="v-toggle-row" style="margin:0; background:rgba(0,0,0,0.2); padding:8px 12px; border-radius:8px; border:1px solid rgba(255,255,255,0.05);">
                                        <span style="font-size:12px; color:#cbd5e1; font-weight:600;">💬 Ocultar WhatsApp</span>
                                        <label class="cb-toggle">
                                            <input type="checkbox" name="prontera_spa_options[nosotros_instances][<?php echo esc_attr($active_id); ?>][nosotros_hide_whatsapp]" value="1" <?php checked(!empty($active_cfg['nosotros_hide_whatsapp'])); ?> onchange="updateNosotrosLivePreview()">
                                            <span class="cb-toggle-slider"></span>
                                        </label>
                                    </div>
                                    <div class="v-toggle-row" style="margin:0; background:rgba(0,0,0,0.2); padding:8px 12px; border-radius:8px; border:1px solid rgba(255,255,255,0.05);">
                                        <span style="font-size:12px; color:#cbd5e1; font-weight:600;">📸 Ocultar Instagram</span>
                                        <label class="cb-toggle">
                                            <input type="checkbox" name="prontera_spa_options[nosotros_instances][<?php echo esc_attr($active_id); ?>][nosotros_hide_instagram]" value="1" <?php checked(!empty($active_cfg['nosotros_hide_instagram'])); ?> onchange="updateNosotrosLivePreview()">
                                            <span class="cb-toggle-slider"></span>
                                        </label>
                                    </div>
                                </div>
                            </div>

                            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:14px; flex-wrap:wrap; gap:10px;">
                                <span style="font-size:13px; font-weight:600; color:#e5e7eb;">Perfiles del Equipo & Aptitudes</span>
                                <button type="button" id="n-add-member-btn" style="background:#2563eb; color:#ffffff; border:1px solid #2563eb; border-radius:6px; padding:6px 14px; font-weight:600; font-size:12px; cursor:pointer;">➕ Agregar Integrante</button>
                            </div>

                            <div id="n-members-list">
                                <?php foreach ($team as $idx => $m): ?>
                                <div class="n-member-card-edit" data-idx="<?php echo $idx; ?>">
                                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:10px; border-bottom:1px solid #374151; padding-bottom:8px;">
                                        <strong style="color:#f3f4f6; font-size:13px;">👤 #<?php echo $idx + 1; ?> — <span class="n-member-name-prev"><?php echo esc_html($m['name'] ?: 'Nuevo Integrante'); ?></span></strong>
                                        <button type="button" class="n-del-member-btn" style="background:#dc2626; border:1px solid #dc2626; color:#ffffff; border-radius:6px; padding:3px 8px; font-size:11px; cursor:pointer;">🗑Remover</button>
                                    </div>
                                    <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap:10px; margin-bottom:8px;">
                                        <div>
                                            <label class="v-field-label">Nombre Completo</label>
                                            <input type="text" class="n-inp-name v-input-text" name="prontera_spa_options[nosotros_instances][<?php echo esc_attr($active_id); ?>][nosotros_team_members][<?php echo $idx; ?>][name]" value="<?php echo esc_attr($m['name']); ?>">
                                        </div>
                                        <div>
                                            <label class="v-field-label">Rol / Cargo</label>
                                            <input type="text" class="n-inp-role v-input-text" name="prontera_spa_options[nosotros_instances][<?php echo esc_attr($active_id); ?>][nosotros_team_members][<?php echo $idx; ?>][role]" value="<?php echo esc_attr($m['role']); ?>">
                                        </div>
                                        <div>
                                            <label class="v-field-label">Avatar / Foto URL</label>
                                            <div style="display:flex; gap:4px;">
                                                <input type="text" class="n-inp-avatar v-input-text" name="prontera_spa_options[nosotros_instances][<?php echo esc_attr($active_id); ?>][nosotros_team_members][<?php echo $idx; ?>][avatar]" value="<?php echo esc_attr($m['avatar']); ?>" style="flex:1;">
                                                <button type="button" class="n-pick-avatar-btn" style="background:#1f2937; color:#d1d5db; border:1px solid #374151; border-radius:6px; padding:4px 8px; font-size:11px; cursor:pointer;"></button>
                                            </div>
                                        </div>
                                        <div>
                                            <label class="v-field-label">Aptitudes (separadas por coma)</label>
                                            <input type="text" class="n-inp-skills v-input-text" name="prontera_spa_options[nosotros_instances][<?php echo esc_attr($active_id); ?>][nosotros_team_members][<?php echo $idx; ?>][skills]" value="<?php echo esc_attr($m['skills']); ?>" placeholder="Dirección de Arte, Styling, UI/UX">
                                        </div>
                                    </div>
                                    <div style="margin-bottom:8px;">
                                        <label class="v-field-label">Bio Corta / Manifiesto Personal</label>
                                        <input type="text" class="n-inp-bio v-input-text" name="prontera_spa_options[nosotros_instances][<?php echo esc_attr($active_id); ?>][nosotros_team_members][<?php echo $idx; ?>][bio]" value="<?php echo esc_attr($m['bio']); ?>">
                                    </div>
                                    <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(130px, 1fr)); gap:8px;">
                                        <div>
                                            <label class="v-field-label">Instagram</label>
                                            <input type="text" class="v-input-text" name="prontera_spa_options[nosotros_instances][<?php echo esc_attr($active_id); ?>][nosotros_team_members][<?php echo $idx; ?>][instagram]" value="<?php echo esc_attr($m['instagram'] ?? ''); ?>" placeholder="https://instagram.com/...">
                                        </div>
                                        <div>
                                            <label class="v-field-label">LinkedIn</label>
                                            <input type="text" class="v-input-text" name="prontera_spa_options[nosotros_instances][<?php echo esc_attr($active_id); ?>][nosotros_team_members][<?php echo $idx; ?>][linkedin]" value="<?php echo esc_attr($m['linkedin'] ?? ''); ?>" placeholder="https://linkedin.com/...">
                                        </div>
                                        <div>
                                            <label class="v-field-label">WhatsApp</label>
                                            <input type="text" class="v-input-text" name="prontera_spa_options[nosotros_instances][<?php echo esc_attr($active_id); ?>][nosotros_team_members][<?php echo $idx; ?>][whatsapp]" value="<?php echo esc_attr($m['whatsapp'] ?? ''); ?>" placeholder="https://wa.me/...">
                                        </div>
                                    </div>
                                </div>
                                <?php endforeach; ?>
                            </div>
                        </div>

                        <!-- ─── SUB-TAB 3: DISPOSICIÓN & ESTILOS ─── -->
                        <div id="n-tab-layout" class="n-subtab-panel">
                            <!-- Selector Visual: Layout de Diapositiva (Menú Plegable) -->
                            <div class="n-panel-card">
                                <div class="n-panel-card-title" style="margin-bottom:8px;">📐 Disposición Estructural & Layout (100vh)</div>
                                <?php
                                $layouts = [
                                        'apex' => [
                                            'name' => '1. Apex Diagonal',
                                            'sub' => 'Corte Diagonal Asimétrico + Split Dinámico',
                                            'demo' => '<div style="display:flex; height:100%; border-radius:4px; overflow:hidden; position:relative; background:#070913; border:1px solid rgba(255,255,255,0.1);">' .
                                                '<div style="width:55%; padding:5px; display:flex; flex-direction:column; justify-content:center; gap:2px; z-index:2;">' .
                                                    '<div style="width:25%; height:3px; background:#00d4aa; border-radius:1px;"></div>' .
                                                    '<div style="font-size:8px; font-weight: 600; color:#fff; line-height:1;">APEX</div>' .
                                                    '<div style="width:80%; height:2px; background:rgba(255,255,255,0.3); margin-top:2px;"></div>' .
                                                '</div>' .
                                                '<div style="position:absolute; right:0; top:0; width:55%; height:100%; background:linear-gradient(135deg, #18223c 0%, #0d1222 100%); clip-path:polygon(20% 0, 100% 0, 100% 100%, 0% 100%); display:flex; align-items:center; justify-content:center; border-left:1px solid #00d4aa;">' .
                                                    '<div style="width:16px; height:16px; border-radius:50%; background:rgba(0,212,170,0.3); border:1px solid #00d4aa; display:flex; align-items:center; justify-content:center; font-size:7px; color:#00d4aa; margin-left:8px;">▶</div>' .
                                                '</div>' .
                                            '</div>'
                                        ],
                                        'horizon' => [
                                            'name' => '2. Horizon Stack',
                                            'sub' => '3 Franjas Horizontales Tiers + Video Panorámico',
                                            'demo' => '<div style="display:flex; flex-direction:column; height:100%; justify-content:space-between; padding:2px;">' .
                                                '<div style="text-align:center;">' .
                                                    '<div style="width:50%; height:4px; background:#fff; border-radius:2px; margin:0 auto 2px;"></div>' .
                                                    '<div style="width:70%; height:2px; background:rgba(255,255,255,0.3); border-radius:1px; margin:0 auto;"></div>' .
                                                '</div>' .
                                                '<div style="height:26px; background:linear-gradient(90deg, #131b2e 0%, #1e2942 50%, #131b2e 100%); border:1px solid rgba(0,212,170,0.4); border-radius:3px; display:flex; align-items:center; justify-content:center; gap:4px;">' .
                                                    '<span style="font-size:8px; color:#00d4aa;">▶</span> <span style="font-size:6px; color:#fff; font-weight:bold; letter-spacing:1px;">PANORAMIC</span>' .
                                                '</div>' .
                                                '<div style="display:flex; justify-content:center; gap:6px;">' .
                                                    '<div style="width:10px; height:10px; border-radius:50%; background:#00d4aa;"></div>' .
                                                    '<div style="width:10px; height:10px; border-radius:50%; background:#3b82f6;"></div>' .
                                                    '<div style="width:10px; height:10px; border-radius:50%; background:#eab308;"></div>' .
                                                '</div>' .
                                            '</div>'
                                        ],
                                        'terminal' => [
                                            'name' => '3. Terminal / Hacker',
                                            'sub' => 'Dark Monospace + Estética Cyberpunk',
                                            'demo' => '<div style="background:#000; border:1px solid #00d4aa; border-radius:3px; height:100%; padding:4px; box-sizing:border-box; display:flex; flex-direction:column; justify-content:space-between;">' .
                                                '<div style="display:flex; align-items:center; gap:2px; border-bottom:1px solid rgba(0,212,170,0.3); padding-bottom:2px;">' .
                                                    '<span style="font-size:6px; color:#00d4aa; font-family:monospace; font-weight:bold;">$ ./nosotros.sh</span>' .
                                                '</div>' .
                                                '<div style="display:grid; grid-template-columns:1.2fr 1fr; gap:4px; align-items:center;">' .
                                                    '<div style="font-size:6px; color:#86efac; font-family:monospace; line-height:1.2;">> MANIFEST<br>> ACTIVE</div>' .
                                                    '<div style="border:1px solid #00d4aa; height:20px; display:flex; align-items:center; justify-content:center; color:#00d4aa; font-size:7px;">[▶]</div>' .
                                                '</div>' .
                                                '<div style="display:flex; gap:3px;"><div style="width:8px; height:8px; background:#00d4aa;"></div><div style="width:8px; height:8px; background:#86efac;"></div></div>' .
                                            '</div>'
                                        ],
                                        'luminary' => [
                                            'name' => '4. Luminary Centered',
                                            'sub' => 'Portal Circular Flotante + Aura de Luz',
                                            'demo' => '<div style="display:grid; grid-template-columns:1.2fr 1fr; gap:4px; height:100%; align-items:center; padding:2px;">' .
                                                '<div style="display:flex; flex-direction:column; gap:2px;">' .
                                                    '<div style="width:25%; height:3px; background:#3b82f6; border-radius:2px;"></div>' .
                                                    '<div style="width:85%; height:5px; background:linear-gradient(135deg,#fff,#93c5fd); border-radius:2px;"></div>' .
                                                    '<div style="width:65%; height:3px; background:rgba(255,255,255,0.3); border-radius:1px;"></div>' .
                                                '</div>' .
                                                '<div style="display:flex; align-items:center; justify-content:center;">' .
                                                    '<div style="width:30px; height:30px; border-radius:50%; border:2px solid #3b82f6; background:#111827; display:flex; align-items:center; justify-content:center; font-size:8px; color:#3b82f6;">▶</div>' .
                                                '</div>' .
                                            '</div>'
                                        ],
                                        'manifesto' => [
                                            'name' => '5. Manifesto Maximalist',
                                            'sub' => 'Tipografía Display 8vw + Video Fondo Tenue',
                                            'demo' => '<div style="position:relative; height:100%; background:#101424; border-radius:3px; overflow:hidden; display:flex; flex-direction:column; justify-content:space-between; padding:5px; box-sizing:border-box;">' .
                                                '<div style="position:absolute; inset:0; opacity:0.25; display:flex; align-items:center; justify-content:center; font-size:16px;">🎬</div>' .
                                                '<div style="position:relative; z-index:2;">' .
                                                    '<div style="font-size:10px; font-weight: 600; color:#fff; line-height:0.95; letter-spacing:-0.03em;">WE ARE<br>CREATORS</div>' .
                                                    '<div style="width:80%; height:2px; background:rgba(255,255,255,0.4); margin-top:2px;"></div>' .
                                                '</div>' .
                                                '<div style="display:flex; gap:3px; position:relative; z-index:2;">' .
                                                    '<div style="flex:1; background:rgba(0,0,0,0.6); border:1px solid rgba(255,255,255,0.2); border-radius:2px; height:14px; display:flex; align-items:center; gap:2px; padding:1px;"><div style="width:8px; height:8px; border-radius:50%; background:#00d4aa;"></div></div>' .
                                                    '<div style="flex:1; background:rgba(0,0,0,0.6); border:1px solid rgba(255,255,255,0.2); border-radius:2px; height:14px; display:flex; align-items:center; gap:2px; padding:1px;"><div style="width:8px; height:8px; border-radius:50%; background:#3b82f6;"></div></div>' .
                                                '</div>' .
                                            '</div>'
                                        ],
                                        'atlas' => [
                                            'name' => '6. Atlas Grid Asimétrico',
                                            'sub' => 'Dashboard Modular + Paneles Estructurados',
                                            'demo' => '<div style="display:grid; grid-template-rows:1.4fr 1fr; gap:3px; height:100%;">' .
                                                '<div style="display:grid; grid-template-columns:1.3fr 1fr; gap:3px;">' .
                                                    '<div style="background:rgba(255,255,255,0.05); border:1px solid rgba(255,255,255,0.12); border-top:2px solid #00d4aa; border-radius:3px; padding:3px; display:flex; flex-direction:column; justify-content:center; gap:2px;">' .
                                                        '<div style="font-size:5px; color:#00d4aa; font-weight:bold;">#01 MANIFESTO</div>' .
                                                        '<div style="width:85%; height:3px; background:#fff; border-radius:1px;"></div>' .
                                                    '</div>' .
                                                    '<div style="background:#151b2b; border:1px solid rgba(255,255,255,0.12); border-top:2px solid #3b82f6; border-radius:3px; display:flex; align-items:center; justify-content:center; color:#3b82f6; font-size:8px;">▶</div>' .
                                                '</div>' .
                                                '<div style="display:grid; grid-template-columns:repeat(3, 1fr); gap:2px;">' .
                                                    '<div style="background:rgba(255,255,255,0.04); border:1px solid rgba(255,255,255,0.08); border-radius:2px; display:flex; align-items:center; justify-content:center;"><div style="width:8px; height:8px; border-radius:50%; background:#00d4aa;"></div></div>' .
                                                    '<div style="background:rgba(255,255,255,0.04); border:1px solid rgba(255,255,255,0.08); border-radius:2px; display:flex; align-items:center; justify-content:center;"><div style="width:8px; height:8px; border-radius:50%; background:#3b82f6;"></div></div>' .
                                                    '<div style="background:rgba(255,255,255,0.04); border:1px solid rgba(255,255,255,0.08); border-radius:2px; display:flex; align-items:center; justify-content:center;"><div style="width:8px; height:8px; border-radius:50%; background:#eab308;"></div></div>' .
                                                '</div>' .
                                            '</div>'
                                        ],
                                        'kinetic' => [
                                            'name' => '7. Kinetic Split Motion',
                                            'sub' => 'Split 50/50 Dual + Borde de Luz Central',
                                            'demo' => '<div style="display:grid; grid-template-columns:1fr 1fr; height:100%; border:1px solid rgba(255,255,255,0.15); border-radius:3px; overflow:hidden;">' .
                                                '<div style="background:rgba(255,255,255,0.04); border-right:2px solid #00d4aa; padding:4px; display:flex; flex-direction:column; justify-content:center; gap:2px;">' .
                                                    '<div style="width:30%; height:3px; background:#00d4aa; border-radius:1px;"></div>' .
                                                    '<div style="width:80%; height:4px; background:#fff; border-radius:1px;"></div>' .
                                                    '<div style="width:60%; height:2px; background:rgba(255,255,255,0.3); border-radius:1px;"></div>' .
                                                '</div>' .
                                                '<div style="background:linear-gradient(135deg, #18223c 0%, #0d1222 100%); display:flex; align-items:center; justify-content:center;">' .
                                                    '<div style="width:14px; height:14px; border-radius:50%; background:rgba(0,212,170,0.3); border:1px solid #00d4aa; display:flex; align-items:center; justify-content:center; font-size:7px; color:#00d4aa;">▶</div>' .
                                                '</div>' .
                                            '</div>'
                                        ],
                                        'polaroid' => [
                                            'name' => '8. Polaroid Gallery',
                                            'sub' => 'Tarjetas Blancas Craftsmanship + Foto Destacada',
                                            'demo' => '<div style="display:flex; flex-direction:column; height:100%; justify-content:space-between; padding:2px;">' .
                                                '<div style="display:grid; grid-template-columns:1.5fr 1fr; gap:4px; align-items:center;">' .
                                                    '<div><div style="font-size:7px; font-family:serif; color:#fff; font-weight:bold;">POLAROID</div><div style="width:70%; height:2px; background:rgba(255,255,255,0.3);"></div></div>' .
                                                    '<div style="border:1px solid #fff; height:16px; border-radius:2px; background:#111; display:flex; align-items:center; justify-content:center; color:#fff; font-size:6px;">▶</div>' .
                                                '</div>' .
                                                '<div style="display:flex; gap:4px;">' .
                                                    '<div style="flex:1; background:#fff; border-radius:2px; padding:2px; box-shadow:0 2px 6px rgba(0,0,0,0.5);"><div style="background:#222; height:14px; border-radius:1px; margin-bottom:1px;"></div><div style="width:60%; height:2px; background:#000;"></div></div>' .
                                                    '<div style="flex:1; background:#fff; border-radius:2px; padding:2px; box-shadow:0 2px 6px rgba(0,0,0,0.5);"><div style="background:#222; height:14px; border-radius:1px; margin-bottom:1px;"></div><div style="width:60%; height:2px; background:#000;"></div></div>' .
                                                '</div>' .
                                            '</div>'
                                        ],
                                        'cosmos' => [
                                            'name' => '9. Cosmos Dark Universe',
                                            'sub' => 'Nebulosa & Estilo Espacial + Portal Video',
                                            'demo' => '<div style="position:relative; height:100%; background:#1f2937; border-radius:3px; overflow:hidden; display:flex; grid-template-columns:1.2fr 1fr; gap:4px; align-items:center; padding:4px; box-sizing:border-box;">' .
                                                '<div style="flex:1.2; display:flex; flex-direction:column; gap:2px;">' .
                                                    '<div style="width:30%; height:3px; background:#2563eb; border-radius:1px;"></div>' .
                                                    '<div style="width:85%; height:4px; background:#fff; border-radius:1px;"></div>' .
                                                '</div>' .
                                                '<div style="flex:1; display:flex; align-items:center; justify-content:center;">' .
                                                    '<div style="width:24px; height:24px; border-radius:6px; border:1px solid #374151; background:#111827; display:flex; align-items:center; justify-content:center; color:#93c5fd; font-size:7px;">▶</div>' .
                                                '</div>' .
                                            '</div>'
                                        ],
                                        'luxe' => [
                                            'name' => '10. Luxe Noir Editorial',
                                            'sub' => 'Negro Absoluto + Tipografía Serif Minimalista',
                                            'demo' => '<div style="background:#000; border:1px solid rgba(255,255,255,0.2); border-radius:3px; height:100%; padding:5px; box-sizing:border-box; display:flex; flex-direction:column; justify-content:space-between;">' .
                                                '<div style="display:grid; grid-template-columns:1.4fr 1fr; gap:6px; align-items:center;">' .
                                                    '<div><div style="font-size:7px; font-family:serif; letter-spacing:1px; color:#fff;">LUXE NOIR</div><div style="width:80%; height:1px; background:#00d4aa; margin-top:2px;"></div></div>' .
                                                    '<div style="border:1px solid rgba(255,255,255,0.3); height:22px; display:flex; align-items:center; justify-content:center; color:#fff; font-size:6px;">▶</div>' .
                                                '</div>' .
                                                '<div style="display:flex; gap:3px; border-top:1px solid rgba(255,255,255,0.15); padding-top:2px;"><div style="width:7px; height:7px; border:1px solid #00d4aa;"></div><div style="width:7px; height:7px; border:1px solid #fff;"></div></div>' .
                                            '</div>'
                                        ],
                                        'equipo_lider' => [
                                            'name' => '⭐ Equipo Líder',
                                            'sub' => 'Título Bold Izquierda + Grilla Perfiles Interactiva (como screenshot)',
                                            'demo' => '<div style="display:grid; grid-template-columns:1fr 1.35fr; gap:4px; height:100%; align-items:center; padding:3px; background:#07080f; border-radius:3px; box-sizing:border-box;">' .
                                                '<div style="display:flex; flex-direction:column; gap:2px;">' .
                                                    '<div style="font-size:9px; font-weight: 600; color:#fff; line-height:0.9; letter-spacing:-1px; text-transform:uppercase;">EQUIPO<br><span style="-webkit-text-stroke:0.5px #fff; color:transparent;">LÍDER</span></div>' .
                                                    '<div style="width:80%; height:1.5px; background:rgba(255,255,255,0.3); border-radius:1px; margin-top:1px;"></div>' .
                                                '</div>' .
                                                '<div style="display:grid; grid-template-columns:repeat(3,1fr); gap:2px;">' .
                                                    '<div style="background:rgba(255,255,255,0.07); border:1px solid rgba(255,255,255,0.15); border-radius:3px; padding:2px; display:flex; flex-direction:column; gap:1px;">' .
                                                        '<div style="font-size:5px; font-weight: 600; color:#fff; text-transform:uppercase;">FABRI</div>' .
                                                        '<div style="flex:1; background:linear-gradient(135deg, #1a1a2e, #2d1b69); border-radius:2px; min-height:12px; display:flex; align-items:center; justify-content:center; font-size:7px;">👤</div>' .
                                                    '</div>' .
                                                    '<div style="background:rgba(255,255,255,0.07); border:1px solid rgba(255,255,255,0.15); border-radius:3px; padding:2px; display:flex; flex-direction:column; gap:1px;">' .
                                                        '<div style="font-size:5px; font-weight: 600; color:#fff; text-transform:uppercase;">LAUTI</div>' .
                                                        '<div style="flex:1; background:linear-gradient(135deg, #1a1a2e, #2d1b69); border-radius:2px; min-height:12px; display:flex; align-items:center; justify-content:center; font-size:7px;">👤</div>' .
                                                    '</div>' .
                                                    '<div style="background:rgba(255,255,255,0.07); border:1px solid rgba(255,255,255,0.15); border-radius:3px; padding:2px; display:flex; flex-direction:column; gap:1px;">' .
                                                        '<div style="font-size:5px; font-weight: 600; color:#fff; text-transform:uppercase;">DIE</div>' .
                                                        '<div style="flex:1; background:linear-gradient(135deg, #1a1a2e, #2d1b69); border-radius:2px; min-height:12px; display:flex; align-items:center; justify-content:center; font-size:7px;">👤</div>' .
                                                    '</div>' .
                                                '</div>' .
                                            '</div>'
                                        ]
                                    ];
                                    $curr_ly = $active_cfg['nosotros_layout'] ?? 'equipo_lider';
                                    $active_ly_info = $layouts[$curr_ly] ?? $layouts['equipo_lider'];
                                    ?>
                                    <div class="prontera-collapsible-picker" id="picker-nosotros-layout">
                                        <div class="pcp-header" onclick="togglePronteraPicker('picker-nosotros-layout')">
                                            <div class="pcp-summary">
                                                <div class="pcp-current-preview" style="width:70px; height:46px;">
                                                    <?php echo $active_ly_info['demo']; ?>
                                                </div>
                                                <div>
                                                    <div class="pcp-current-title"><?php echo esc_html($active_ly_info['name']); ?></div>
                                                    <div class="pcp-current-desc"><?php echo esc_html($active_ly_info['sub']); ?></div>
                                                </div>
                                            </div>
                                            <button type="button" class="pcp-toggle-btn">
                                                <span class="pcp-btn-text" data-text-open="Cambiar Layout (11 variantes)" data-text-close="Plegar Menú">Cambiar Layout (11 variantes)</span>
                                                <span class="pcp-btn-icon">▼</span>
                                            </button>
                                        </div>
                                        <div class="pcp-body">
                                            <div style="font-size:11px; color:#94a3b8; margin-bottom:12px; display:flex; align-items:center; justify-content:space-between;">
                                                <span>Haz clic sobre cualquier diseño para aplicarlo a la sección:</span>
                                                <span style="color:#2563eb; font-weight:700;">11 Diseños Disponibles</span>
                                            </div>
                                            <div class="pcp-grid" style="grid-template-columns: repeat(auto-fill, minmax(200px, 1fr));">
                                                <?php foreach ($layouts as $lk => $lv): 
                                                    $is_sel = ($curr_ly === $lk);
                                                ?>
                                                    <div class="pcp-card <?php echo $is_sel ? 'active' : ''; ?>"
                                                         data-title="<?php echo esc_attr($lv['name']); ?>"
                                                         data-desc="<?php echo esc_attr($lv['sub']); ?>"
                                                         onclick="selectPronteraPickerCard(this, 'picker-nosotros-layout')">
                                                        <input type="radio" name="prontera_spa_options[nosotros_instances][<?php echo esc_attr($active_id); ?>][nosotros_layout]" value="<?php echo esc_attr($lk); ?>" <?php checked($curr_ly, $lk); ?> onchange="if(typeof updateNosotrosLivePreview==='function') updateNosotrosLivePreview();">
                                                        <div class="pcp-card-header">
                                                            <span class="pcp-card-title"><?php echo esc_html($lv['name']); ?></span>
                                                        </div>
                                                        <div class="pcp-card-desc"><?php echo esc_html($lv['sub']); ?></div>
                                                        <div class="pcp-card-preview" style="height:64px;">
                                                            <?php echo $lv['demo']; ?>
                                                        </div>
                                                    </div>
                                                <?php endforeach; ?>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                            <!-- Selector Visual: Estilo de Tarjetas de Perfil -->
                            <div class="n-panel-card">
                                <div class="n-panel-card-title">Estilo de Tarjetas de Integrantes</div>
                                <div class="cb-vgrid cb-vgrid--3col">
                                    <?php
                                    $styles = [
                                        'glassmorphism'  => [
                                            'name' => 'Glassmorphism [Efecto Cristal]',
                                            'sub' => 'Translúcido y limpio',
                                            'demo' => '<div style="background:#1f2937; border:1px solid #374151; border-radius:6px; padding:6px; height:100%; display:flex; align-items:center; gap:6px; box-sizing:border-box;"><div style="width:20px; height:20px; border-radius:50%; background:#2563eb; border:1px solid #3b82f6;"></div><div><div style="width:40px; height:4px; background:#fff; border-radius:2px; margin-bottom:3px;"></div><div style="width:25px; height:3px; background:#93c5fd; border-radius:1px;"></div></div></div>'
                                        ],
                                        'neon_glow'      => [
                                            'name' => 'Borde Activo [Resaltado]',
                                            'sub' => 'Borde azul con acento nítido',
                                            'demo' => '<div style="background:#1f2937; border:1px solid #2563eb; border-radius:6px; padding:6px; height:100%; display:flex; align-items:center; gap:6px; box-sizing:border-box;"><div style="width:20px; height:20px; border-radius:50%; background:#2563eb; border:1px solid #2563eb;"></div><div><div style="width:40px; height:4px; background:#fff; border-radius:2px; margin-bottom:3px;"></div><div style="width:25px; height:3px; background:#93c5fd; border-radius:1px;"></div></div></div>'
                                        ],
                                        'minimal_dark'   => [
                                            'name' => 'Dark Minimal (Recomendado)',
                                            'sub' => 'Sobrio, plano y elegante sin brillos',
                                            'demo' => '<div style="background:#111420; border:1px solid rgba(255,255,255,0.08); border-radius:6px; padding:6px; height:100%; display:flex; align-items:center; gap:6px; box-sizing:border-box;"><div style="width:20px; height:20px; border-radius:50%; background:#252c42;"></div><div><div style="width:40px; height:4px; background:#fff; border-radius:2px; margin-bottom:3px;"></div><div style="width:25px; height:3px; background:#64748b; border-radius:1px;"></div></div></div>'
                                        ],
                                        'brutalist_card' => [
                                            'name' => 'Brutalist Tech',
                                            'sub' => 'Bordes rectos 2px alto impacto',
                                            'demo' => '<div style="background:#000; border:2px solid #2563eb; border-radius:0px; padding:6px; height:100%; display:flex; align-items:center; gap:6px; box-sizing:border-box;"><div style="width:20px; height:20px; border-radius:0px; background:#2563eb;"></div><div><div style="width:40px; height:4px; background:#fff; margin-bottom:3px;"></div><div style="width:25px; height:3px; background:#2563eb;"></div></div></div>'
                                        ],
                                        'gold_luxury'    => [
                                            'name' => 'Gold Luxury',
                                            'sub' => 'Acento dorado satinado premium',
                                            'demo' => '<div style="background:#1f2937; border:1px solid #c9a84c; border-radius:6px; padding:6px; height:100%; display:flex; align-items:center; gap:6px; box-sizing:border-box;"><div style="width:20px; height:20px; border-radius:50%; background:#c9a84c; border:1px solid #fef08a;"></div><div><div style="width:40px; height:4px; background:#fef08a; border-radius:2px; margin-bottom:3px;"></div><div style="width:25px; height:3px; background:#c9a84c; border-radius:1px;"></div></div></div>'
                                        ],
                                    ];
                                    $curr_st = $active_cfg['nosotros_card_style'];
                                    foreach ($styles as $sk => $sv):
                                        $is_sel = ($curr_st === $sk);
                                    ?>
                                    <label class="cb-vcard <?php echo $is_sel ? 'active' : ''; ?>" onclick="selectVCard(this)">
                                        <input type="radio" name="prontera_spa_options[nosotros_instances][<?php echo esc_attr($active_id); ?>][nosotros_card_style]" value="<?php echo esc_attr($sk); ?>" <?php checked($curr_st, $sk); ?> onchange="updateNosotrosLivePreview()">
                                        <div style="background:#090a14; border:1px solid rgba(255,255,255,0.1); border-radius:6px; padding:6px; height:48px; display:flex; flex-direction:column; justify-content:center; margin-bottom:6px;">
                                            <?php echo $sv['demo']; ?>
                                        </div>
                                        <div class="cb-vcard-title" style="font-size:11px;"><?php echo esc_html($sv['name']); ?></div>
                                        <div style="font-size:9px; color:#888;"><?php echo esc_html($sv['sub']); ?></div>
                                    </label>
                                    <?php endforeach; ?>
                                </div>
                            </div>

                            <!-- Selector: Alineación & Centrado del Contenido -->
                            <div class="n-panel-card">
                                <div class="n-panel-card-title">🎯 Alineación & Centrado del Contenido de la Tarjeta</div>
                                <div class="cb-vgrid cb-vgrid--3col">
                                    <?php
                                    $align_opts = [
                                        'left'   => ['name' => '⬅Izquierda', 'sub' => 'Alineación clásica a la izquierda'],
                                        'center' => ['name' => '🎯 Centrado Total', 'sub' => 'Avatar centrado, textos y redes al medio'],
                                        'right'  => ['name' => '➡Derecha', 'sub' => 'Alineación invertida hacia la derecha'],
                                    ];
                                    $curr_align = $active_cfg['nosotros_card_align'] ?? 'left';
                                    foreach ($align_opts as $ak => $av):
                                        $is_sel = ($curr_align === $ak);
                                    ?>
                                    <label class="cb-vcard <?php echo $is_sel ? 'active' : ''; ?>" onclick="selectVCard(this)">
                                        <input type="radio" name="prontera_spa_options[nosotros_instances][<?php echo esc_attr($active_id); ?>][nosotros_card_align]" value="<?php echo esc_attr($ak); ?>" <?php checked($curr_align, $ak); ?> onchange="updateNosotrosLivePreview()">
                                        <div class="cb-vcard-title" style="font-size:11px;"><?php echo esc_html($av['name']); ?></div>
                                        <div style="font-size:9px; color:#888;"><?php echo esc_html($av['sub']); ?></div>
                                    </label>
                                    <?php endforeach; ?>
                                </div>
                            </div>

                            <!-- Selector: Disposición Estructural de la Tarjeta -->
                            <div class="n-panel-card">
                                <div class="n-panel-card-title">📐 Disposición Estructural de la Tarjeta</div>
                                <div class="cb-vgrid cb-vgrid--3col">
                                    <?php
                                    $layout_opts = [
                                        'stacked'    => [
                                            'name' => '🗂Vertical Estándar',
                                            'sub' => 'Avatar arriba, bio al medio y redes abajo',
                                            'demo' => '<div style="display:flex; flex-direction:column; gap:3px; height:100%; justify-content:center;"><div style="display:flex; align-items:center; gap:4px;"><div style="width:14px; height:14px; border-radius:50%; background:#00d4aa;"></div><div style="width:35px; height:3px; background:#fff; border-radius:1px;"></div></div><div style="width:70%; height:2px; background:rgba(255,255,255,0.3); border-radius:1px;"></div></div>'
                                        ],
                                        'horizontal' => [
                                            'name' => '↔Horizontal Compacta',
                                            'sub' => 'Formato ancho panorámico 310px',
                                            'demo' => '<div style="display:flex; align-items:center; gap:5px; height:100%;"><div style="width:18px; height:18px; border-radius:50%; background:#3b82f6;"></div><div style="flex:1; display:flex; flex-direction:column; gap:2px;"><div style="width:80%; height:3px; background:#fff; border-radius:1px;"></div><div style="width:60%; height:2px; background:rgba(255,255,255,0.4); border-radius:1px;"></div></div></div>'
                                        ],
                                        'heroic'     => [
                                            'name' => '🌟 Retrato Heroico',
                                            'sub' => 'Avatar grande 50px protagonista',
                                            'demo' => '<div style="display:flex; flex-direction:column; align-items:center; gap:3px; height:100%; justify-content:center;"><div style="width:22px; height:22px; border-radius:50%; background:#00d4aa; border:1px solid #fff;"></div><div style="width:50%; height:3px; background:#fff; border-radius:1px;"></div></div>'
                                        ],
                                    ];
                                    $curr_card_ly = $active_cfg['nosotros_card_layout'] ?? 'stacked';
                                    foreach ($layout_opts as $ck => $cv):
                                        $is_sel = ($curr_card_ly === $ck);
                                    ?>
                                    <label class="cb-vcard <?php echo $is_sel ? 'active' : ''; ?>" onclick="selectVCard(this)">
                                        <input type="radio" name="prontera_spa_options[nosotros_instances][<?php echo esc_attr($active_id); ?>][nosotros_card_layout]" value="<?php echo esc_attr($ck); ?>" <?php checked($curr_card_ly, $ck); ?> onchange="updateNosotrosLivePreview()">
                                        <div style="background:#090a14; border:1px solid rgba(255,255,255,0.1); border-radius:6px; padding:4px; height:38px; display:flex; flex-direction:column; justify-content:center; margin-bottom:6px;">
                                            <?php echo $cv['demo']; ?>
                                        </div>
                                        <div class="cb-vcard-title" style="font-size:11px;"><?php echo esc_html($cv['name']); ?></div>
                                        <div style="font-size:9px; color:#888;"><?php echo esc_html($cv['sub']); ?></div>
                                    </label>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        </div>
                    </div>

                    
                                                <!-- ─── SUB-TAB 4: PALETA DE COLORES ─── -->
                        <div id="n-tab-colors" class="n-subtab-panel">
                            <!-- Presets Predeterminados -->
                            <div class="n-panel-card" style="margin-bottom:14px;">
                                <div class="n-panel-card-title">Paletas Predeterminadas (1-Click Presets)</div>
                                <p style="font-size:12px; color:#94a3b8; margin:0 0 14px 0;">Haz clic en cualquiera de las siguientes combinaciones predeterminadas para aplicarla instantáneamente a este módulo:</p>
                                
                                <div style="display:grid; grid-template-columns: repeat(auto-fill, minmax(200px, 1fr)); gap:10px;">
                                    
                                    <!-- 1. Emerald Mint (Default) -->
                                    <div class="n-color-preset-card" onclick="applyNosotrosColorPreset(this, '#00d4aa', '#07080f', '#94a3b8', '#3b82f6')" style="background:#111827; border:1px solid #374151; border-radius:8px; padding:8px 10px; cursor:pointer; display:flex; flex-direction:column; gap:6px; transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease, opacity 0.15s ease;">
                                        <div style="display:flex; justify-content:space-between; align-items:center;">
                                            <strong style="font-size:11px; color:#fff;">🌿 Emerald Mint</strong>
                                            <span style="font-size:8px; background:rgba(0,212,170,0.2); color:#00d4aa; padding:1px 5px; border-radius:4px; font-weight: 600;">DEFAULT</span>
                                        </div>
                                        <div style="display:flex; height:18px; border-radius:4px; overflow:hidden; border:1px solid rgba(255,255,255,0.15);">
                                            <div style="background:#07080f; flex:1.2;" title="Fondo (#07080f)"></div>
                                            <div style="background:#00d4aa; flex:1;" title="Principal (#00d4aa)"></div>
                                            <div style="background:#3b82f6; flex:0.8;" title="Acento (#3b82f6)"></div>
                                            <div style="background:#94a3b8; flex:0.8;" title="Texto (#94a3b8)"></div>
                                        </div>
                                    </div>

                                    <!-- 2. Cyberpunk Neon -->
                                    <div class="n-color-preset-card" onclick="applyNosotrosColorPreset(this, '#00ffcc', '#0d0221', '#a594f9', '#ff007f')" style="background:#111827; border:1px solid #374151; border-radius:8px; padding:8px 10px; cursor:pointer; display:flex; flex-direction:column; gap:6px; transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease, opacity 0.15s ease;">
                                        <div style="display:flex; justify-content:space-between; align-items:center;">
                                            <strong style="font-size:11px; color:#fff;">🔮 Cyberpunk Neon</strong>
                                            <span style="font-size:8px; background:rgba(255,0,127,0.2); color:#ff007f; padding:1px 5px; border-radius:4px; font-weight: 600;">HOT</span>
                                        </div>
                                        <div style="display:flex; height:18px; border-radius:4px; overflow:hidden; border:1px solid rgba(255,255,255,0.15);">
                                            <div style="background:#0d0221; flex:1.2;" title="Fondo (#0d0221)"></div>
                                            <div style="background:#00ffcc; flex:1;" title="Principal (#00ffcc)"></div>
                                            <div style="background:#ff007f; flex:0.8;" title="Acento (#ff007f)"></div>
                                            <div style="background:#a594f9; flex:0.8;" title="Texto (#a594f9)"></div>
                                        </div>
                                    </div>

                                    <!-- 3. Luxury Gold -->
                                    <div class="n-color-preset-card" onclick="applyNosotrosColorPreset(this, '#c9a84c', '#0d0b07', '#d4c5a9', '#fef08a')" style="background:#111827; border:1px solid #374151; border-radius:8px; padding:8px 10px; cursor:pointer; display:flex; flex-direction:column; gap:6px; transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease, opacity 0.15s ease;">
                                        <div style="display:flex; justify-content:space-between; align-items:center;">
                                            <strong style="font-size:11px; color:#fef08a;">Luxury Gold</strong>
                                            <span style="font-size:8px; background:rgba(201,168,76,0.2); color:#c9a84c; padding:1px 5px; border-radius:4px; font-weight: 600;">PREMIUM</span>
                                        </div>
                                        <div style="display:flex; height:18px; border-radius:4px; overflow:hidden; border:1px solid rgba(255,255,255,0.15);">
                                            <div style="background:#0d0b07; flex:1.2;" title="Fondo (#0d0b07)"></div>
                                            <div style="background:#c9a84c; flex:1;" title="Principal (#c9a84c)"></div>
                                            <div style="background:#fef08a; flex:0.8;" title="Acento (#fef08a)"></div>
                                            <div style="background:#d4c5a9; flex:0.8;" title="Texto (#d4c5a9)"></div>
                                        </div>
                                    </div>

                                    <!-- 4. Sunset Crimson -->
                                    <div class="n-color-preset-card" onclick="applyNosotrosColorPreset(this, '#f43f5e', '#0f0709', '#cbd5e1', '#fb923c')" style="background:#111827; border:1px solid #374151; border-radius:8px; padding:8px 10px; cursor:pointer; display:flex; flex-direction:column; gap:6px; transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease, opacity 0.15s ease;">
                                        <div style="display:flex; justify-content:space-between; align-items:center;">
                                            <strong style="font-size:11px; color:#fff;">🌅 Sunset Crimson</strong>
                                            <span style="font-size:8px; background:rgba(244,63,94,0.2); color:#f43f5e; padding:1px 5px; border-radius:4px; font-weight: 600;">VIBRANT</span>
                                        </div>
                                        <div style="display:flex; height:18px; border-radius:4px; overflow:hidden; border:1px solid rgba(255,255,255,0.15);">
                                            <div style="background:#0f0709; flex:1.2;" title="Fondo (#0f0709)"></div>
                                            <div style="background:#f43f5e; flex:1;" title="Principal (#f43f5e)"></div>
                                            <div style="background:#fb923c; flex:0.8;" title="Acento (#fb923c)"></div>
                                            <div style="background:#cbd5e1; flex:0.8;" title="Texto (#cbd5e1)"></div>
                                        </div>
                                    </div>

                                    <!-- 5. Nordic Clean Slate -->
                                    <div class="n-color-preset-card" onclick="applyNosotrosColorPreset(this, '#38bdf8', '#0f172a', '#94a3b8', '#818cf8')" style="background:#111827; border:1px solid #374151; border-radius:8px; padding:8px 10px; cursor:pointer; display:flex; flex-direction:column; gap:6px; transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease, opacity 0.15s ease;">
                                        <div style="display:flex; justify-content:space-between; align-items:center;">
                                            <strong style="font-size:11px; color:#fff;">❄Nordic Slate</strong>
                                            <span style="font-size:8px; background:rgba(56,189,248,0.2); color:#38bdf8; padding:1px 5px; border-radius:4px; font-weight: 600;">CLEAN</span>
                                        </div>
                                        <div style="display:flex; height:18px; border-radius:4px; overflow:hidden; border:1px solid rgba(255,255,255,0.15);">
                                            <div style="background:#0f172a; flex:1.2;" title="Fondo (#0f172a)"></div>
                                            <div style="background:#38bdf8; flex:1;" title="Principal (#38bdf8)"></div>
                                            <div style="background:#818cf8; flex:0.8;" title="Acento (#818cf8)"></div>
                                            <div style="background:#94a3b8; flex:0.8;" title="Texto (#94a3b8)"></div>
                                        </div>
                                    </div>

                                    <!-- 6. Violet Electric -->
                                    <div class="n-color-preset-card" onclick="applyNosotrosColorPreset(this, '#a855f7', '#0a0612', '#c4b5fd', '#ec4899')" style="background:#111827; border:1px solid #374151; border-radius:8px; padding:8px 10px; cursor:pointer; display:flex; flex-direction:column; gap:6px; transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease, opacity 0.15s ease;">
                                        <div style="display:flex; justify-content:space-between; align-items:center;">
                                            <strong style="font-size:11px; color:#fff;">Violet Electric</strong>
                                            <span style="font-size:8px; background:rgba(168,85,247,0.2); color:#a855f7; padding:1px 5px; border-radius:4px; font-weight: 600;">GLOW</span>
                                        </div>
                                        <div style="display:flex; height:18px; border-radius:4px; overflow:hidden; border:1px solid rgba(255,255,255,0.15);">
                                            <div style="background:#0a0612; flex:1.2;" title="Fondo (#0a0612)"></div>
                                            <div style="background:#a855f7; flex:1;" title="Principal (#a855f7)"></div>
                                            <div style="background:#ec4899; flex:0.8;" title="Acento (#ec4899)"></div>
                                            <div style="background:#c4b5fd; flex:0.8;" title="Texto (#c4b5fd)"></div>
                                        </div>
                                    </div>

                                    <!-- 7. Monochrome Obsidian -->
                                    <div class="n-color-preset-card" onclick="applyNosotrosColorPreset(this, '#ffffff', '#000000', '#a1a1aa', '#71717a')" style="background:#111827; border:1px solid #374151; border-radius:8px; padding:8px 10px; cursor:pointer; display:flex; flex-direction:column; gap:6px; transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease, opacity 0.15s ease;">
                                        <div style="display:flex; justify-content:space-between; align-items:center;">
                                            <strong style="font-size:11px; color:#fff;">🖤 Monochrome Noir</strong>
                                            <span style="font-size:8px; background:rgba(255,255,255,0.15); color:#fff; padding:1px 5px; border-radius:4px; font-weight: 600;">MINIMAL</span>
                                        </div>
                                        <div style="display:flex; height:18px; border-radius:4px; overflow:hidden; border:1px solid rgba(255,255,255,0.15);">
                                            <div style="background:#000000; flex:1.2;" title="Fondo (#000000)"></div>
                                            <div style="background:#ffffff; flex:1;" title="Principal (#ffffff)"></div>
                                            <div style="background:#71717a; flex:0.8;" title="Acento (#71717a)"></div>
                                            <div style="background:#a1a1aa; flex:0.8;" title="Texto (#a1a1aa)"></div>
                                        </div>
                                    </div>

                                    <!-- 8. Matrix Terminal -->
                                    <div class="n-color-preset-card" onclick="applyNosotrosColorPreset(this, '#00ff41', '#020d04', '#86efac', '#22c55e')" style="background:#0c0f1c; border:1px solid rgba(255,255,255,0.12); border-radius:8px; padding:8px 10px; cursor:pointer; display:flex; flex-direction:column; gap:6px; transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease, opacity 0.15s ease;">
                                        <div style="display:flex; justify-content:space-between; align-items:center;">
                                            <strong style="font-size:11px; color:#86efac;">💻 Matrix Terminal</strong>
                                            <span style="font-size:8px; background:rgba(0,255,65,0.2); color:#00ff41; padding:1px 5px; border-radius:4px; font-weight: 600;">CODE</span>
                                        </div>
                                        <div style="display:flex; height:18px; border-radius:4px; overflow:hidden; border:1px solid rgba(255,255,255,0.15);">
                                            <div style="background:#020d04; flex:1.2;" title="Fondo (#020d04)"></div>
                                            <div style="background:#00ff41; flex:1;" title="Principal (#00ff41)"></div>
                                            <div style="background:#22c55e; flex:0.8;" title="Acento (#22c55e)"></div>
                                            <div style="background:#86efac; flex:0.8;" title="Texto (#86efac)"></div>
                                        </div>
                                    </div>

                                </div>
                            </div>

                            <!-- Selector Manual Personalizado -->
                            <div class="n-panel-card">
                                <div class="n-panel-card-title">🎛Ajuste Fino de Colores (Personalizado)</div>
                                <p style="font-size:12px; color:#94a3b8; margin:0 0 16px 0;">Edita manualmente cada canal de color según la guía de tu marca. Los cambios impactan en tiempo real en la vista previa y en la página pública:</p>
                                
                                <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap:16px;">
                                    <div class="cb-input-group">
                                        <label class="v-field-label">Color Principal (Acentos, Bordes & Badges)</label>
                                        <div style="display:flex; gap:8px; align-items:center;">
                                            <input type="color" name="prontera_spa_options[nosotros_instances][<?php echo esc_attr($active_id); ?>][nosotros_color_primary]" value="<?php echo esc_attr($active_cfg['nosotros_color_primary'] ?? '#00d4aa'); ?>" style="width:44px; height:38px; padding:0; border:1px solid rgba(255,255,255,0.2); border-radius:8px; cursor:pointer; background:none;" oninput="this.nextElementSibling.value = this.value; updateNosotrosLivePreview();">
                                            <input type="text" class="v-input-text" value="<?php echo esc_attr($active_cfg['nosotros_color_primary'] ?? '#00d4aa'); ?>" style="flex-grow:1; font-family:monospace; font-weight:bold;" oninput="this.previousElementSibling.value = this.value; updateNosotrosLivePreview();">
                                        </div>
                                    </div>
                                    <div class="cb-input-group">
                                        <label class="v-field-label">Color de Fondo (Background 100vh)</label>
                                        <div style="display:flex; gap:8px; align-items:center;">
                                            <input type="color" name="prontera_spa_options[nosotros_instances][<?php echo esc_attr($active_id); ?>][nosotros_color_bg]" value="<?php echo esc_attr($active_cfg['nosotros_color_bg'] ?? '#07080f'); ?>" style="width:44px; height:38px; padding:0; border:1px solid rgba(255,255,255,0.2); border-radius:8px; cursor:pointer; background:none;" oninput="this.nextElementSibling.value = this.value; updateNosotrosLivePreview();">
                                            <input type="text" class="v-input-text" value="<?php echo esc_attr($active_cfg['nosotros_color_bg'] ?? '#07080f'); ?>" style="flex-grow:1; font-family:monospace; font-weight:bold;" oninput="this.previousElementSibling.value = this.value; updateNosotrosLivePreview();">
                                        </div>
                                    </div>
                                    <div class="cb-input-group">
                                        <label class="v-field-label">Color de Texto Secundario (Párrafos)</label>
                                        <div style="display:flex; gap:8px; align-items:center;">
                                            <input type="color" name="prontera_spa_options[nosotros_instances][<?php echo esc_attr($active_id); ?>][nosotros_color_text]" value="<?php echo esc_attr($active_cfg['nosotros_color_text'] ?? '#94a3b8'); ?>" style="width:44px; height:38px; padding:0; border:1px solid rgba(255,255,255,0.2); border-radius:8px; cursor:pointer; background:none;" oninput="this.nextElementSibling.value = this.value; updateNosotrosLivePreview();">
                                            <input type="text" class="v-input-text" value="<?php echo esc_attr($active_cfg['nosotros_color_text'] ?? '#94a3b8'); ?>" style="flex-grow:1; font-family:monospace; font-weight:bold;" oninput="this.previousElementSibling.value = this.value; updateNosotrosLivePreview();">
                                        </div>
                                    </div>
                                    <div class="cb-input-group">
                                        <label class="v-field-label">Color de Acento Secundario (Gradientes)</label>
                                        <div style="display:flex; gap:8px; align-items:center;">
                                            <input type="color" name="prontera_spa_options[nosotros_instances][<?php echo esc_attr($active_id); ?>][nosotros_color_accent]" value="<?php echo esc_attr($active_cfg['nosotros_color_accent'] ?? '#3b82f6'); ?>" style="width:44px; height:38px; padding:0; border:1px solid rgba(255,255,255,0.2); border-radius:8px; cursor:pointer; background:none;" oninput="this.nextElementSibling.value = this.value; updateNosotrosLivePreview();">
                                            <input type="text" class="v-input-text" value="<?php echo esc_attr($active_cfg['nosotros_color_accent'] ?? '#3b82f6'); ?>" style="flex-grow:1; font-family:monospace; font-weight:bold;" oninput="this.previousElementSibling.value = this.value; updateNosotrosLivePreview();">
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                            </div>
                        </div>

                    <!-- RIGHT COLUMN: STICKY INTERACTIVE PREVIEW -->
                    <div>
                        <div id="n-live-preview-box">
                            <!-- Rendered by JS updateNosotrosLivePreview() -->
                            <?php self::render_view_markup(true, $active_id); ?>
                        </div>
                    </div>
                </div>
            </form>
        </div>

        <script>
        (function() {
            var form = document.getElementById('n-admin-form');
            var container = document.getElementById('n-members-list');
            var activeInstId = "<?php echo esc_js($active_id); ?>";
            if (!form) return;
            // Preset color application
            window.applyNosotrosColorPreset = function(cardEl, primary, bg, text, accent) {
                var pPrimary = document.querySelector('input[name="prontera_spa_options[nosotros_instances][' + activeInstId + '][nosotros_color_primary]"][type="color"]');
                var pBg = document.querySelector('input[name="prontera_spa_options[nosotros_instances][' + activeInstId + '][nosotros_color_bg]"][type="color"]');
                var pText = document.querySelector('input[name="prontera_spa_options[nosotros_instances][' + activeInstId + '][nosotros_color_text]"][type="color"]');
                var pAccent = document.querySelector('input[name="prontera_spa_options[nosotros_instances][' + activeInstId + '][nosotros_color_accent]"][type="color"]');

                if (pPrimary) { pPrimary.value = primary; if (pPrimary.nextElementSibling) pPrimary.nextElementSibling.value = primary; }
                if (pBg) { pBg.value = bg; if (pBg.nextElementSibling) pBg.nextElementSibling.value = bg; }
                if (pText) { pText.value = text; if (pText.nextElementSibling) pText.nextElementSibling.value = text; }
                if (pAccent) { pAccent.value = accent; if (pAccent.nextElementSibling) pAccent.nextElementSibling.value = accent; }

                document.querySelectorAll('.n-color-preset-card').forEach(function(c) {
                    c.style.borderColor = '#374151';
                    c.style.boxShadow = 'none';
                });
                if (cardEl) {
                    cardEl.style.borderColor = '#2563eb';
                    cardEl.style.boxShadow = '0 1px 3px rgba(0,0,0,0.1)';
                }

                if (window.updateNosotrosLivePreview) {
                    window.updateNosotrosLivePreview();
                }
            };


            // Sub-Tab Switching
            document.querySelectorAll('.n-subtab-btn').forEach(function(btn) {
                btn.addEventListener('click', function() {
                    var tabKey = this.getAttribute('data-tab');
                    document.querySelectorAll('.n-subtab-btn').forEach(function(b){ b.classList.remove('active'); });
                    document.querySelectorAll('.n-subtab-panel').forEach(function(p){ p.classList.remove('active'); });
                    this.classList.add('active');
                    var panel = document.getElementById('n-tab-' + tabKey);
                    if (panel) panel.classList.add('active');
                });
            });

            // Media pickers for video and poster
            function setupMediaPicker(btnId, inpId, title) {
                var btn = document.getElementById(btnId);
                var inp = document.getElementById(inpId);
                if (!btn || !inp) return;
                btn.addEventListener('click', function() {
                    if (typeof wp !== 'undefined' && wp.media) {
                        var frame = wp.media({ title: title, multiple: false });
                        frame.on('select', function() {
                            var att = frame.state().get('selection').first().toJSON();
                            inp.value = att.url;
                            updateNosotrosLivePreview();
                        });
                        frame.open();
                    } else {
                        var newUrl = prompt("Ingresá la URL:", inp.value);
                        if (newUrl !== null) { inp.value = newUrl; updateNosotrosLivePreview(); }
                    }
                });
            }

            setupMediaPicker('n-pick-video-btn', 'n-video-url-input', 'Seleccionar Video Institucional');
            setupMediaPicker('n-pick-poster-btn', 'n-poster-url-input', 'Seleccionar Poster / Portada');

            // Add member
            var addBtn = document.getElementById('n-add-member-btn');
            if (addBtn && container) {
                addBtn.addEventListener('click', function() {
                    var idx = container.querySelectorAll('.n-member-card-edit').length;
                    var div = document.createElement('div');
                    div.className = 'n-member-card-edit';
                    div.setAttribute('data-idx', idx);
                    div.innerHTML = `
                        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:10px; border-bottom:1px solid #374151; padding-bottom:8px;">
                            <strong style="color:#f3f4f6; font-size:13px;">👤 #${idx + 1} — <span class="n-member-name-prev">Nuevo Integrante</span></strong>
                            <button type="button" class="n-del-member-btn" style="background:#dc2626; border:1px solid #dc2626; color:#ffffff; border-radius:6px; padding:3px 8px; font-size:11px; cursor:pointer;">🗑Remover</button>
                        </div>
                        <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap:10px; margin-bottom:8px;">
                            <div>
                                <label class="v-field-label">Nombre Completo</label>
                                <input type="text" class="n-inp-name v-input-text" name="prontera_spa_options[nosotros_instances][${activeInstId}][nosotros_team_members][${idx}][name]" value="Nuevo Integrante">
                            </div>
                            <div>
                                <label class="v-field-label">Rol / Cargo</label>
                                <input type="text" class="n-inp-role v-input-text" name="prontera_spa_options[nosotros_instances][${activeInstId}][nosotros_team_members][${idx}][role]" value="Especialista">
                            </div>
                            <div>
                                <label class="v-field-label">Avatar / Foto URL</label>
                                <div style="display:flex; gap:4px;">
                                    <input type="text" class="n-inp-avatar v-input-text" name="prontera_spa_options[nosotros_instances][${activeInstId}][nosotros_team_members][${idx}][avatar]" value="" style="flex:1;">
                                    <button type="button" class="n-pick-avatar-btn" style="background:#1f2937; color:#d1d5db; border:1px solid #374151; border-radius:6px; padding:4px 8px; font-size:11px; cursor:pointer;"></button>
                                </div>
                            </div>
                            <div>
                                <label class="v-field-label">Aptitudes</label>
                                <input type="text" class="n-inp-skills v-input-text" name="prontera_spa_options[nosotros_instances][${activeInstId}][nosotros_team_members][${idx}][skills]" value="Creatividad, Diseño">
                            </div>
                        </div>
                        <div style="margin-bottom:8px;">
                            <label class="v-field-label">Bio Corta</label>
                            <input type="text" class="n-inp-bio v-input-text" name="prontera_spa_options[nosotros_instances][${activeInstId}][nosotros_team_members][${idx}][bio]" value="Apasionado por la innovación y la excelencia.">
                        </div>
                        <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(130px, 1fr)); gap:8px;">
                            <div>
                                <label class="v-field-label">Instagram</label>
                                <input type="text" class="v-input-text" name="prontera_spa_options[nosotros_instances][${activeInstId}][nosotros_team_members][${idx}][instagram]" value="" placeholder="https://instagram.com/...">
                            </div>
                            <div>
                                <label class="v-field-label">LinkedIn</label>
                                <input type="text" class="v-input-text" name="prontera_spa_options[nosotros_instances][${activeInstId}][nosotros_team_members][${idx}][linkedin]" value="" placeholder="https://linkedin.com/...">
                            </div>
                            <div>
                                <label class="v-field-label">WhatsApp</label>
                                <input type="text" class="v-input-text" name="prontera_spa_options[nosotros_instances][${activeInstId}][nosotros_team_members][${idx}][whatsapp]" value="" placeholder="https://wa.me/...">
                            </div>
                        </div>
                    `;
                    container.appendChild(div);
                    reindexMembers();
                    updateNosotrosLivePreview();
                });
            }

            function reindexMembers() {
                var cards = container.querySelectorAll('.n-member-card-edit');
                var countBadge = document.getElementById('n-team-count');
                if (countBadge) countBadge.textContent = cards.length;

                cards.forEach(function(card, idx) {
                    card.setAttribute('data-idx', idx);
                    card.querySelectorAll('input').forEach(function(inp) {
                        var name = inp.getAttribute('name');
                        if (name) inp.setAttribute('name', name.replace(/\[nosotros_team_members\]\[\d+\]/, '[nosotros_team_members][' + idx + ']'));
                    });
                });
            }

            if (container) {
                container.addEventListener('click', function(e) {
                    var delBtn = e.target.closest('.n-del-member-btn');
                    if (delBtn) {
                        delBtn.closest('.n-member-card-edit').remove();
                        reindexMembers();
                        updateNosotrosLivePreview();
                        return;
                    }
                    var pickBtn = e.target.closest('.n-pick-avatar-btn');
                    if (pickBtn) {
                        var card = pickBtn.closest('.n-member-card-edit');
                        var inp = card.querySelector('.n-inp-avatar');
                        if (typeof wp !== 'undefined' && wp.media) {
                            var frame = wp.media({ title: 'Seleccionar Avatar', multiple: false });
                            frame.on('select', function() {
                                var att = frame.state().get('selection').first().toJSON();
                                if (inp) inp.value = att.url;
                                updateNosotrosLivePreview();
                            });
                            frame.open();
                        } else {
                            var newUrl = prompt("Ingresá la URL del avatar:", inp ? inp.value : '');
                            if (newUrl !== null && inp) { inp.value = newUrl; updateNosotrosLivePreview(); }
                        }
                    }
                });

                container.addEventListener('input', function(e) {
                    var card = e.target.closest('.n-member-card-edit');
                    if (card && e.target.classList.contains('n-inp-name')) {
                        var prev = card.querySelector('.n-member-name-prev');
                        if (prev) prev.textContent = e.target.value || 'Nuevo Integrante';
                    }
                    updateNosotrosLivePreview();
                });
            }

            window.updateNosotrosPreview = window.updateNosotrosLivePreview = function() {
                var sim = document.getElementById('n-live-preview-box');
                if (!sim) return;

                var containerEl = sim.querySelector('.prontera-nosotros-container');
                if (containerEl) {

                    var layoutRadio = document.querySelector('input[name="prontera_spa_options[nosotros_instances][' + activeInstId + '][nosotros_layout]"]:checked');
                    if (layoutRadio && layoutRadio.value) {
                        containerEl.className = containerEl.className.replace(/\bprontera-layout-[^\s]+\b/g, '');
                        containerEl.classList.add('prontera-layout-' + layoutRadio.value);
                    }

                    var styleRadio = document.querySelector('input[name="prontera_spa_options[nosotros_instances][' + activeInstId + '][nosotros_card_style]"]:checked');
                    if (styleRadio && styleRadio.value) {
                        containerEl.className = containerEl.className.replace(/\bprontera-style-[^\s]+\b/g, '');
                        containerEl.classList.add('prontera-style-' + styleRadio.value);
                    }

                    var alignRadio = document.querySelector('input[name="prontera_spa_options[nosotros_instances][' + activeInstId + '][nosotros_card_align]"]:checked');
                    if (alignRadio && alignRadio.value) {
                        containerEl.className = containerEl.className.replace(/\bpn-card-align-[^\s]+\b/g, '');
                        containerEl.classList.add('pn-card-align-' + alignRadio.value);
                    }

                    var cardLyRadio = document.querySelector('input[name="prontera_spa_options[nosotros_instances][' + activeInstId + '][nosotros_card_layout]"]:checked');
                    if (cardLyRadio && cardLyRadio.value) {
                        containerEl.className = containerEl.className.replace(/\bpn-card-layout-[^\s]+\b/g, '');
                        containerEl.classList.add('pn-card-layout-' + cardLyRadio.value);
                    }

                    var behindCheck = document.getElementById('n-behind-header-check');
                    if (behindCheck) {
                        if (behindCheck.checked) {
                            containerEl.classList.add('pn-behind-header');
                        } else {
                            containerEl.classList.remove('pn-behind-header');
                        }
                    }

                    // Apply Live Colors
                    var pPrimary = document.querySelector('input[name="prontera_spa_options[nosotros_instances][' + activeInstId + '][nosotros_color_primary]"][type="color"]');
                    var pBg = document.querySelector('input[name="prontera_spa_options[nosotros_instances][' + activeInstId + '][nosotros_color_bg]"][type="color"]');
                    var pText = document.querySelector('input[name="prontera_spa_options[nosotros_instances][' + activeInstId + '][nosotros_color_text]"][type="color"]');
                    var pAccent = document.querySelector('input[name="prontera_spa_options[nosotros_instances][' + activeInstId + '][nosotros_color_accent]"][type="color"]');
                    
                    if(pPrimary && pPrimary.value) {
                        containerEl.style.setProperty('--pn-primary', pPrimary.value);
                        var hex = pPrimary.value.replace('#', '');
                        if(hex.length === 6) {
                            var r = parseInt(hex.substring(0, 2), 16);
                            var g = parseInt(hex.substring(2, 4), 16);
                            var b = parseInt(hex.substring(4, 6), 16);
                            containerEl.style.setProperty('--pn-primary-rgb', r + ', ' + g + ', ' + b);
                        }
                    }
                    if(pBg && pBg.value) containerEl.style.setProperty('--pn-bg', pBg.value);
                    if(pText && pText.value) containerEl.style.setProperty('--pn-text', pText.value);
                    if(pAccent && pAccent.value) {
                        containerEl.style.setProperty('--pn-accent', pAccent.value);
                        var aHex = pAccent.value.replace('#', '');
                        if(aHex.length === 6) {
                            var ar = parseInt(aHex.substring(0, 2), 16);
                            var ag = parseInt(aHex.substring(2, 4), 16);
                            var ab = parseInt(aHex.substring(4, 6), 16);
                            containerEl.style.setProperty('--pn-accent-rgb', ar + ', ' + ag + ', ' + ab);
                        }
                    }

                    // Apply Live Colors
                    var pPrimary = document.querySelector('input[name="prontera_spa_options[nosotros_instances][' + activeInstId + '][nosotros_color_primary]"][type="color"]');
                    var pBg = document.querySelector('input[name="prontera_spa_options[nosotros_instances][' + activeInstId + '][nosotros_color_bg]"][type="color"]');
                    var pText = document.querySelector('input[name="prontera_spa_options[nosotros_instances][' + activeInstId + '][nosotros_color_text]"][type="color"]');
                    var pAccent = document.querySelector('input[name="prontera_spa_options[nosotros_instances][' + activeInstId + '][nosotros_color_accent]"][type="color"]');
                    
                    if(pPrimary) {
                        containerEl.style.setProperty('--pn-primary', pPrimary.value);
                        var hex = pPrimary.value.replace('#', '');
                        if(hex.length === 6) {
                            var r = parseInt(hex.substring(0, 2), 16);
                            var g = parseInt(hex.substring(2, 4), 16);
                            var b = parseInt(hex.substring(4, 6), 16);
                            containerEl.style.setProperty('--pn-primary-rgb', r + ', ' + g + ', ' + b);
                        }
                    }
                    if(pBg) containerEl.style.setProperty('--pn-bg', pBg.value);
                    if(pText) containerEl.style.setProperty('--pn-text', pText.value);
                    if(pAccent) containerEl.style.setProperty('--pn-accent', pAccent.value);


                    var styleRadio = document.querySelector('input[name="prontera_spa_options[nosotros_instances][' + activeInstId + '][nosotros_card_style]"]:checked');
                    if (styleRadio && styleRadio.value) {
                        containerEl.className = containerEl.className.replace(/\bprontera-style-[^\s]+\b/g, '');
                        containerEl.classList.add('prontera-style-' + styleRadio.value);
                    }
                }

                var title = (document.getElementById('n-main-title-input') || {}).value || 'NUESTRA HISTORIA & MANIFIESTO';
                var mainTitleEl = sim.querySelector('.pn-main-title');
                if (mainTitleEl) mainTitleEl.textContent = title;

                var subtitle = (document.getElementById('n-subtitle-input') || {}).value || '';
                var subEl = sim.querySelector('.pn-subtitle');
                if (subEl) subEl.textContent = subtitle;

                var badge = (document.getElementById('n-badge-input') || {}).value || '';
                var badgeEl = sim.querySelector('.pn-badge');
                if (badgeEl) badgeEl.textContent = badge;

                var story = (document.getElementById('n-story-input') || {}).value || '';
                var storyEl = sim.querySelector('.pn-story-p');
                if (storyEl) storyEl.innerHTML = story.replace(/\n/g, '<br>');

                var videoUrl = (document.getElementById('n-video-url-input') || {}).value || '';
                var videoEl = sim.querySelector('.pn-video-el');
                if (videoEl && videoUrl && videoEl.src !== videoUrl) {
                    videoEl.src = videoUrl;
                }
            };

            form.addEventListener('input', updateNosotrosLivePreview);
            form.addEventListener('change', updateNosotrosLivePreview);
        })();
        </script>
        <?php
    }
}
