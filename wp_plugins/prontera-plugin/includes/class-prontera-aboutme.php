<?php
/**
 * Prontera About Me — Módulo Incrustado de Presentación Profesional (Daniela Calcagno)
 * 
 * Slugs: /aboutme, /about-me, /prontera_aboutme
 * Shortcodes: [prontera_aboutme], [prontera_about_me]
 * 
 * @package PronteraPlugin
 */

if (!defined('ABSPATH')) { exit; }

class Prontera_Aboutme {

    const QV_SLUG = 'prontera_aboutme';

    public static function init() {
        add_filter('query_vars', [__CLASS__, 'query_vars']);
        add_action('parse_request', [__CLASS__, 'parse_request'], 4);
        add_action('template_redirect', [__CLASS__, 'template_redirect'], 1);

        add_shortcode('prontera_aboutme', [__CLASS__, 'render_shortcode']);
        add_shortcode('prontera_about_me', [__CLASS__, 'render_shortcode']);
    }

    public static function query_vars($vars) {
        $vars[] = self::QV_SLUG;
        return $vars;
    }

    public static function parse_request($wp) {
        $req = trim($wp->request ?? '', '/');
        if (
            $req === self::QV_SLUG ||
            $req === 'aboutme' ||
            $req === 'about-me' ||
            isset($_GET[self::QV_SLUG]) ||
            (!empty($_GET['cb_raw_home']) && in_array($req, ['aboutme', 'about-me', self::QV_SLUG], true))
        ) {
            $wp->query_vars[self::QV_SLUG] = '1';
        }
    }

    public static function template_redirect() {
        global $wp, $post;
        $should_render = !empty($wp->query_vars[self::QV_SLUG]);

        if (!$should_render && is_singular() && $post) {
            if (
                in_array($post->post_name, ['aboutme', 'about-me'], true) ||
                has_shortcode($post->post_content, 'prontera_aboutme') ||
                has_shortcode($post->post_content, 'prontera_about_me')
            ) {
                $should_render = true;
            }
        }

        if ($should_render) {
            self::render_fullscreen_page();
            exit;
        }
    }

    public static function render_shortcode($atts = []) {
        ob_start();
        self::render_content();
        return ob_get_clean();
    }

    public static function render_fullscreen_page() {
        status_header(200);
        header('Content-Type: text/html; charset=UTF-8');
        ?>
        <!DOCTYPE html>
        <html <?php language_attributes(); ?>>
        <head>
            <meta charset="<?php bloginfo('charset'); ?>">
            <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no, viewport-fit=cover">
            <title><?php echo esc_html(get_bloginfo('name') . ' — About Daniela Calcagno'); ?></title>
            <link rel="preconnect" href="https://fonts.googleapis.com">
            <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
            <link href="https://fonts.googleapis.com/css2?family=Italianno&family=Montserrat:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
            <?php wp_head(); ?>
            <style>
                html, body {
                    margin: 0 !important;
                    padding: 0 !important;
                    width: 100% !important;
                    min-height: 100vh !important;
                    overflow-x: hidden !important;
                    background: #2a3d45 !important;
                }
                #wpadminbar { display: none !important; }
                .dc-about {
                    margin-left: 0 !important;
                    width: 100% !important;
                    max-width: 100% !important;
                }
            </style>
        </head>
        <body class="prontera-aboutme-body" style="margin:0; padding:0; background:#2a3d45;">
            <?php self::render_content(); ?>
            <?php wp_footer(); ?>
        </body>
        </html>
        <?php
    }

    public static function render_content() {
        $bundled_file = __DIR__ . '/../templates/aboutme/aboutme_complete.html';
        if (file_exists($bundled_file)) {
            readfile($bundled_file);
            return;
        }

        $complete_file = dirname(__DIR__, 2) . '/aboutme/aboutme_complete.html';
        if (file_exists($complete_file)) {
            readfile($complete_file);
            return;
        }

        // Fallback dinámico si los archivos están en carpetas separadas
        $css_file  = file_exists(__DIR__ . '/../templates/aboutme/css.txt') ? __DIR__ . '/../templates/aboutme/css.txt' : (dirname(__DIR__, 2) . '/aboutme/css.txt');
        $html_file = file_exists(__DIR__ . '/../templates/aboutme/html.txt') ? __DIR__ . '/../templates/aboutme/html.txt' : (dirname(__DIR__, 2) . '/aboutme/html.txt');
        $js_file   = file_exists(__DIR__ . '/../templates/aboutme/js.txt') ? __DIR__ . '/../templates/aboutme/js.txt' : (dirname(__DIR__, 2) . '/aboutme/js.txt');

        if (file_exists($css_file)) {
            echo '<style>' . file_get_contents($css_file) . '</style>';
        }
        if (file_exists($html_file)) {
            echo file_get_contents($html_file);
        }
        if (file_exists($js_file)) {
            echo '<script>' . file_get_contents($js_file) . '</script>';
        }
    }

    /**
     * Asegura que exista la página de WordPress 'About Me' con slug 'aboutme'.
     */
    public static function ensure_wp_page() {
        $slug = 'aboutme';
        $existing = get_page_by_path($slug);
        if ($existing && $existing->post_type === 'page') {
            if (strpos($existing->post_content, '[prontera_aboutme]') === false) {
                wp_update_post([
                    'ID'           => $existing->ID,
                    'post_content' => '[prontera_aboutme]',
                ]);
            }
            return $existing->ID;
        }

        $query = new WP_Query([
            'post_type'      => 'page',
            'post_status'    => 'publish',
            's'              => '[prontera_aboutme]',
            'posts_per_page' => 1,
        ]);
        if (!empty($query->posts)) {
            return $query->posts[0]->ID;
        }

        $page_id = wp_insert_post([
            'post_title'   => 'About Me',
            'post_name'    => $slug,
            'post_content' => '[prontera_aboutme]',
            'post_status'  => 'publish',
            'post_type'    => 'page',
        ]);

        return is_wp_error($page_id) ? 0 : $page_id;
    }
}
