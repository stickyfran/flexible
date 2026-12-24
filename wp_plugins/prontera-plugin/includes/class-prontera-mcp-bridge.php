<?php
/**
 * class-prontera-mcp-bridge.php — Puente REST API para control de Prontera SPA desde MCP (Antigravity).
 *
 * Expone endpoints seguros autenticados con HMAC-SHA256 para:
 * 1. Consultar y modificar ajustes de la interfaz SPA (prontera_spa_options).
 * 2. Aplicar presets de estilo (Minimalista Suizo, Editorial, Glowmorphism).
 * 3. Gestionar y restaurar puntos de backup (snapshots de opciones).
 * 4. Depuración y diagnóstico de salud (debug.log, memoria, endpoints AJAX).
 * 5. Purgar caché de fragmentos y transitorios en caliente.
 */

if (!defined('ABSPATH')) { exit; }

class Prontera_MCP_Bridge {
    const REST_NS = 'prontera-mcp/v1';

    public static function init() {
        add_action('rest_api_init', [__CLASS__, 'register_routes']);
    }

    public static function register_routes() {
        // ── 1. Settings (Ajustes de UI) ──
        register_rest_route(self::REST_NS, '/settings', [
            [
                'methods'             => 'GET',
                'callback'            => [__CLASS__, 'rest_get_settings'],
                'permission_callback' => [__CLASS__, 'auth_check'],
            ],
            [
                'methods'             => 'POST',
                'callback'            => [__CLASS__, 'rest_update_settings'],
                'permission_callback' => [__CLASS__, 'auth_check'],
            ],
        ]);

        // ── 2. Presets de Estilo ──
        register_rest_route(self::REST_NS, '/preset', [
            [
                'methods'             => 'GET',
                'callback'            => [__CLASS__, 'rest_list_presets'],
                'permission_callback' => [__CLASS__, 'auth_check'],
            ],
            [
                'methods'             => 'POST',
                'callback'            => [__CLASS__, 'rest_apply_preset'],
                'permission_callback' => [__CLASS__, 'auth_check'],
            ],
        ]);

        // ── 2b. Menús y Páginas Visibles ──
        register_rest_route(self::REST_NS, '/menus', [
            [
                'methods'             => 'GET',
                'callback'            => [__CLASS__, 'rest_get_menus'],
                'permission_callback' => [__CLASS__, 'auth_check'],
            ],
            [
                'methods'             => 'POST',
                'callback'            => [__CLASS__, 'rest_update_menus'],
                'permission_callback' => [__CLASS__, 'auth_check'],
            ],
        ]);

        // ── 2c. Experiencias (Videacao / Pixelizado / Nosotros) ──
        register_rest_route(self::REST_NS, '/experiences', [
            'methods'             => 'GET',
            'callback'            => [__CLASS__, 'rest_get_experiences'],
            'permission_callback' => [__CLASS__, 'auth_check'],
        ]);

        // ── 3. Backups / Snapshots ──
        register_rest_route(self::REST_NS, '/backups', [
            [
                'methods'             => 'GET',
                'callback'            => [__CLASS__, 'rest_list_backups'],
                'permission_callback' => [__CLASS__, 'auth_check'],
            ],
            [
                'methods'             => 'POST',
                'callback'            => [__CLASS__, 'rest_create_backup'],
                'permission_callback' => [__CLASS__, 'auth_check'],
            ],
        ]);

        register_rest_route(self::REST_NS, '/backups/restore', [
            'methods'             => 'POST',
            'callback'            => [__CLASS__, 'rest_restore_backup'],
            'permission_callback' => [__CLASS__, 'auth_check'],
        ]);

        // ── 4. Depuración y Diagnóstico ──
        register_rest_route(self::REST_NS, '/debug/health', [
            'methods'             => 'GET',
            'callback'            => [__CLASS__, 'rest_debug_health'],
            'permission_callback' => [__CLASS__, 'auth_check'],
        ]);

        register_rest_route(self::REST_NS, '/debug/logs', [
            'methods'             => 'GET',
            'callback'            => [__CLASS__, 'rest_debug_logs'],
            'permission_callback' => [__CLASS__, 'auth_check'],
        ]);

        // ── 5. Caché ──
        register_rest_route(self::REST_NS, '/cache/status', [
            'methods'             => 'GET',
            'callback'            => [__CLASS__, 'rest_cache_status'],
            'permission_callback' => [__CLASS__, 'auth_check'],
        ]);
        register_rest_route(self::REST_NS, '/cache/purge', [
            'methods'             => 'POST',
            'callback'            => [__CLASS__, 'rest_purge_cache'],
            'permission_callback' => [__CLASS__, 'auth_check'],
        ]);

        // ── 6. Analítica Web y Telemetría SPA ──
        register_rest_route(self::REST_NS, '/analytics/summary', [
            'methods'             => 'GET',
            'callback'            => [__CLASS__, 'rest_analytics_summary'],
            'permission_callback' => [__CLASS__, 'auth_check'],
        ]);
    }


    // ═══════════════════════════════════════════════════════════
    //  AUTENTICACIÓN HMAC-SHA256
    // ═══════════════════════════════════════════════════════════

    public static function auth_check($request) {
        $sync_opts = get_option('koux_wc_sync_options', []);
        $spa_opts  = get_option('prontera_spa_options', []);

        // Prioridad: koux_wc_sync_options -> prontera_spa_options -> constantes
        $api_key = $sync_opts['api_key'] ?? ($spa_opts['api_key'] ?? '');
        $api_secret = $sync_opts['api_secret'] ?? ($spa_opts['api_secret'] ?? '');

        if (!$api_key || !$api_secret) {
            return new WP_Error('prontera_mcp_unconfigured', 'Claves API no configuradas en WordPress.', ['status' => 500]);
        }

        $hdr_key = $request->get_header('x-koux-apikey') ?: $request->get_header('x-prontera-apikey');
        $hdr_ts  = $request->get_header('x-koux-timestamp') ?: $request->get_header('x-prontera-timestamp');
        $hdr_sig = $request->get_header('x-koux-signature') ?: $request->get_header('x-prontera-signature');

        if (!$hdr_key || !$hdr_ts || !$hdr_sig) {
            return new WP_Error('prontera_mcp_auth', 'Faltan cabeceras de autenticación HMAC.', ['status' => 401]);
        }

        if (!hash_equals($api_key, trim($hdr_key))) {
            return new WP_Error('prontera_mcp_auth', 'API key inválida.', ['status' => 401]);
        }

        $ts = intval($hdr_ts);
        $now = time();
        if ($ts <= 0 || abs($now - $ts) > 300) {
            return new WP_Error('prontera_mcp_auth', 'Firma expirada (desfase > 300s).', ['status' => 401]);
        }

        $raw_body = $request->get_body() ?: '';
        $expected = hash_hmac('sha256', $ts . "\n" . $raw_body, $api_secret);

        if (!hash_equals($expected, trim($hdr_sig))) {
            return new WP_Error('prontera_mcp_auth', 'Firma HMAC inválida.', ['status' => 401]);
        }

        return true;
    }

    // ═══════════════════════════════════════════════════════════
    //  1. SETTINGS ENDPOINTS
    // ═══════════════════════════════════════════════════════════

    public static function rest_get_settings($request) {
        $opts = class_exists('Prontera_Plugin') ? Prontera_Plugin::get_spa_options() : get_option('prontera_spa_options', []);
        $section = sanitize_key($request->get_param('section') ?: '');

        // Proteger credenciales privadas en el payload de salida
        unset($opts['api_key'], $opts['api_secret'], $opts['max_skew_seconds']);

        if (!empty($section) && $section !== 'all') {
            $filtered = [];
            $prefix_map = [
                'header'    => ['catalogo_beta_header_', 'catalogo_beta_logo_', 'catalogo_beta_menu_', 'catalogo_beta_pills_', 'catalogo_beta_cart_button_', 'catalogo_beta_category_config', 'catalogo_beta_initial_tab', 'catalogo_beta_show_category_hud'],
                'body'      => ['catalogo_beta_design', 'catalogo_beta_single_design', 'catalogo_beta_columns_', 'catalogo_beta_rows_', 'catalogo_beta_bg_', 'catalogo_beta_card_', 'catalogo_beta_text_', 'catalogo_beta_accent_', 'catalogo_beta_price_', 'catalogo_beta_installment_', 'catalogo_beta_font_', 'catalogo_beta_scale_', 'catalogo_beta_border_', 'catalogo_beta_image_', 'catalogo_beta_hover_', 'catalogo_beta_gallery_', 'catalogo_beta_home_', 'catalogo_beta_hero_', 'catalogo_beta_scroll_', 'catalogo_beta_intro_', 'catalogo_beta_sneak_', 'catalogo_beta_badge_', 'pricing_', 'wholesale_', 'koux_checkout_', 'size_chart_'],
                'footer'    => ['catalogo_beta_footer_', 'catalogo_beta_contact_', 'catalogo_beta_store_', 'catalogo_beta_whatsapp_', 'catalogo_beta_status_'],
                'identidad' => ['seo_'],
                'seo'       => ['seo_'],
                'inyectar'  => ['inject_'],
                'sistema'   => ['catalogo_beta_mode', 'catalogo_beta_enabled'],
            ];

            $prefixes = $prefix_map[$section] ?? null;
            foreach ($opts as $k => $v) {
                if ($prefixes !== null) {
                    foreach ($prefixes as $pf) {
                        if (strpos($k, $pf) === 0) {
                            $filtered[$k] = $v;
                            break;
                        }
                    }
                } elseif (strpos($k, $section) !== false) {
                    $filtered[$k] = $v;
                }
            }
            return rest_ensure_response([
                'success'    => true,
                'section'    => $section,
                'total_keys' => count($filtered),
                'options'    => $filtered,
            ]);
        }

        return rest_ensure_response([
            'success'    => true,
            'section'    => 'all',
            'total_keys' => count($opts),
            'options'    => $opts,
        ]);
    }

    public static function rest_update_settings($request) {
        $body = json_decode($request->get_body(), true);
        if (!is_array($body) || empty($body['settings']) || !is_array($body['settings'])) {
            return new WP_Error('prontera_mcp_bad_request', 'Body debe incluir settings{}.', ['status' => 400]);
        }

        $incoming    = $body['settings'];
        $dry_run     = !empty($body['dry_run']);
        $confirm     = !empty($body['confirm']);
        $skip_backup = !empty($body['skip_auto_backup']);
        $existing    = class_exists('Prontera_Plugin') ? Prontera_Plugin::get_spa_options() : get_option('prontera_spa_options', []);

        // Protección explícita para scripts / inyección de código
        $has_inject_code = false;
        foreach (array_keys($incoming) as $k) {
            if (strpos((string)$k, 'inject_') === 0) {
                $has_inject_code = true;
                break;
            }
        }
        if ($has_inject_code && !$dry_run && !$confirm) {
            return new WP_Error(
                'prontera_mcp_confirm_required',
                'Modificar bloques de Inyectar requiere confirm=true (o ejecutá primero con dry_run=true).',
                ['status' => 409]
            );
        }

        // Sanitizar usando helpers existentes
        $candidate = $existing;
        $sanitized_input = [];
        foreach ($incoming as $key => $val) {
            $clean_key = sanitize_key($key);
            if (in_array($clean_key, ['api_key', 'api_secret', 'max_skew_seconds'], true)) continue;
            $sanitized_input[$clean_key] = $val;
        }

        // Aplicar sanitizadores específicos de Identidad/SEO e Inyectar si hay claves de esos dominios
        $has_seo = false;
        foreach (array_keys($sanitized_input) as $k) {
            if (strpos($k, 'seo_') === 0) { $has_seo = true; break; }
        }
        if (class_exists('Prontera_Admin_UI')) {
            if ($has_seo) {
                $seo_in = array_merge($existing, $sanitized_input, ['_prontera_identidad_submitted' => 1]);
                Prontera_Admin_UI::sanitize_into($candidate, $seo_in);
            }
            if ($has_inject_code) {
                $inj_in = array_merge($existing, $sanitized_input, ['_prontera_inyectar_submitted' => 1]);
                Prontera_Admin_UI::sanitize_into($candidate, $inj_in);
            }
        }

        // Resto de claves generales
        $changes = [];
        foreach ($sanitized_input as $k => $v) {
            if (!$has_seo || strpos($k, 'seo_') !== 0) {
                if (!$has_inject_code || strpos($k, 'inject_') !== 0) {
                    $candidate[$k] = $v;
                }
            }
            $prev = $existing[$k] ?? null;
            if ($prev !== ($candidate[$k] ?? null)) {
                $changes[$k] = ['from' => $prev, 'to' => $candidate[$k] ?? null];
            }
        }

        if ($dry_run) {
            return rest_ensure_response([
                'success'       => true,
                'dry_run'       => true,
                'would_change'  => count($changes),
                'diff'          => $changes,
                'message'       => 'Simulación completada sin escribir en base de datos.',
            ]);
        }

        // 1. Auto-Backup Preventivo (Zero-Break Protocol)
        if (!$skip_backup && class_exists('Prontera_Plugin')) {
            Prontera_Plugin::create_snapshot($existing, '[AUTO-MCP] Antes de modificar ajustes');
        }

        // 2. Guardar preservando credenciales y evitando doble sanitización destructiva
        if (class_exists('Prontera_Plugin')) {
            Prontera_Plugin::$is_restoring_snapshot = true;
        }
        update_option('prontera_spa_options', $candidate);
        if (class_exists('Prontera_Plugin')) {
            Prontera_Plugin::$is_restoring_snapshot = false;
            Prontera_Plugin::purge_all_cache();
        }

        return rest_ensure_response([
            'success'      => true,
            'dry_run'      => false,
            'updated_keys' => count($changes),
            'diff'         => $changes,
            'message'      => 'Se actualizaron ' . count($changes) . ' ajustes y se purgó la caché.',
        ]);
    }

    public static function rest_list_presets($request) {
        $builtin = ['minimalismo_suizo', 'editorial_zara', 'glow_saas'];
        $wizard  = (class_exists('Prontera_Theme_Wizard') && method_exists('Prontera_Theme_Wizard', 'get_saved_themes'))
            ? Prontera_Theme_Wizard::get_saved_themes()
            : [];
        $wizard_summary = [];
        foreach ($wizard as $tid => $t) {
            $wizard_summary[] = [
                'id'          => $tid,
                'name'        => $t['name'] ?? $tid,
                'description' => $t['description'] ?? '',
                'is_builtin'  => !empty($t['is_builtin']),
            ];
        }
        return rest_ensure_response([
            'success'         => true,
            'bridge_presets'  => $builtin,
            'wizard_themes'   => $wizard_summary,
            'active_theme_id' => get_option('prontera_spa_active_theme', 'prontera_dark_glass'),
        ]);
    }

    // ═══════════════════════════════════════════════════════════
    //  2B. MENÚS Y PÁGINAS VISIBLES + EXPERIENCIAS
    // ═══════════════════════════════════════════════════════════

    public static function rest_get_menus($request) {
        $opts    = class_exists('Prontera_Plugin') ? Prontera_Plugin::get_spa_options() : get_option('prontera_spa_options', []);
        $cat_cfg = is_array($opts['catalogo_beta_category_config'] ?? null) ? $opts['catalogo_beta_category_config'] : [];

        $items = [];
        foreach ($cat_cfg as $slug => $cfg) {
            if (!is_array($cfg)) continue;
            $items[] = [
                'slug'       => $slug,
                'enabled'    => !empty($cfg['enabled']),
                'label'      => (string) ($cfg['label'] ?? $slug),
                'order'      => intval($cfg['order'] ?? 0),
                'visibility' => in_array($cfg['visibility'] ?? 'both', ['both', 'desktop', 'mobile'], true) ? ($cfg['visibility'] ?? 'both') : 'both',
            ];
        }
        usort($items, function($a, $b) { return $a['order'] <=> $b['order']; });

        return rest_ensure_response([
            'success'     => true,
            'initial_tab' => (string) ($opts['catalogo_beta_initial_tab'] ?? ''),
            'total'       => count($items),
            'items'       => $items,
        ]);
    }

    public static function rest_update_menus($request) {
        $body    = json_decode($request->get_body(), true);
        if (!is_array($body)) {
            return new WP_Error('prontera_mcp_bad_request', 'Body JSON inválido.', ['status' => 400]);
        }

        $dry_run  = !empty($body['dry_run']);
        $existing = class_exists('Prontera_Plugin') ? Prontera_Plugin::get_spa_options() : get_option('prontera_spa_options', []);
        $cat_cfg  = is_array($existing['catalogo_beta_category_config'] ?? null) ? $existing['catalogo_beta_category_config'] : [];
        $updated  = $cat_cfg;

        if (isset($body['items']) && is_array($body['items'])) {
            foreach ($body['items'] as $idx => $it) {
                if (!is_array($it) || empty($it['slug'])) continue;
                $slug = sanitize_key($it['slug']);
                $prev = is_array($updated[$slug] ?? null) ? $updated[$slug] : [];
                $vis  = sanitize_key($it['visibility'] ?? ($prev['visibility'] ?? 'both'));
                if (!in_array($vis, ['both', 'desktop', 'mobile'], true)) $vis = 'both';
                $updated[$slug] = array_merge($prev, [
                    'enabled'    => array_key_exists('enabled', $it) ? !empty($it['enabled']) : !empty($prev['enabled']),
                    'label'      => array_key_exists('label', $it) ? sanitize_text_field($it['label']) : ($prev['label'] ?? $slug),
                    'order'      => array_key_exists('order', $it) ? intval($it['order']) : (($idx + 1) * 10),
                    'visibility' => $vis,
                ]);
            }
        }

        $new_initial = array_key_exists('initial_tab', $body)
            ? sanitize_key((string) $body['initial_tab'])
            : (string) ($existing['catalogo_beta_initial_tab'] ?? '');

        if ($dry_run) {
            return rest_ensure_response([
                'success'     => true,
                'dry_run'     => true,
                'initial_tab' => $new_initial,
                'items_count' => count($updated),
                'items'       => $updated,
                'message'     => 'Simulación de actualización de menús completada.',
            ]);
        }

        if (class_exists('Prontera_Plugin')) {
            Prontera_Plugin::create_snapshot($existing, '[AUTO-MCP] Antes de modificar menús');
        }

        $existing['catalogo_beta_category_config'] = $updated;
        $existing['catalogo_beta_initial_tab']     = $new_initial;
        if (isset($updated['cart'])) {
            $existing['catalogo_beta_cart_button_enabled'] = !empty($updated['cart']['enabled']);
            if (!empty($updated['cart']['label'])) {
                $existing['catalogo_beta_cart_button_label'] = $updated['cart']['label'];
            }
        }

        if (class_exists('Prontera_Plugin')) {
            Prontera_Plugin::$is_restoring_snapshot = true;
        }
        update_option('prontera_spa_options', $existing);
        if (class_exists('Prontera_Plugin')) {
            Prontera_Plugin::$is_restoring_snapshot = false;
            Prontera_Plugin::purge_all_cache();
        }

        return rest_ensure_response([
            'success'     => true,
            'initial_tab' => $new_initial,
            'items_count' => count($updated),
            'message'     => 'Menús y visibilidad actualizados correctamente y caché purgada.',
        ]);
    }

    public static function rest_get_experiences($request) {
        $opts    = class_exists('Prontera_Plugin') ? Prontera_Plugin::get_spa_options() : get_option('prontera_spa_options', []);
        $cat_cfg = is_array($opts['catalogo_beta_category_config'] ?? null) ? $opts['catalogo_beta_category_config'] : [];

        $videacao = [];
        $v_insts = (class_exists('Prontera_Videacao') && method_exists('Prontera_Videacao', 'get_instances'))
            ? Prontera_Videacao::get_instances()
            : ($opts['videacao_instances'] ?? []);
        if (is_array($v_insts)) {
            foreach ($v_insts as $id => $v) {
                $menu_key = ($id === 'default') ? 'prontera_galeria' : $id;
                $videacao[] = [
                    'id'           => $id,
                    'menu_slug'    => $menu_key,
                    'title'        => $v['title'] ?? $id,
                    'slides_count' => is_array($v['slides'] ?? null) ? count($v['slides']) : 0,
                    'in_menu'      => !empty($cat_cfg[$menu_key]['enabled']),
                    'visibility'   => $cat_cfg[$menu_key]['visibility'] ?? 'both',
                    'url'          => home_url($id === 'default' ? '/prontera_galeria' : '/' . $id),
                ];
            }
        }

        $pixelizado = [];
        $p_insts = (class_exists('Prontera_Pixelizado') && method_exists('Prontera_Pixelizado', 'get_instances'))
            ? Prontera_Pixelizado::get_instances()
            : ($opts['pixelizado_instances'] ?? []);
        if (is_array($p_insts)) {
            foreach ($p_insts as $id => $p) {
                $menu_key = ($id === 'default') ? 'prontera_fotos' : ('foto_' . $id);
                $alt_key  = $id;
                $cfg_hit  = $cat_cfg[$menu_key] ?? ($cat_cfg[$alt_key] ?? []);
                $pixelizado[] = [
                    'id'          => $id,
                    'menu_slug'   => isset($cat_cfg[$alt_key]) ? $alt_key : $menu_key,
                    'title'       => $p['title'] ?? $id,
                    'items_count' => is_array($p['items'] ?? null) ? count($p['items']) : 0,
                    'layout'      => $p['layout'] ?? 'grid',
                    'in_menu'     => !empty($cfg_hit['enabled']),
                    'visibility'  => $cfg_hit['visibility'] ?? 'both',
                    'url'         => home_url($id === 'default' ? '/prontera_fotos' : '/prontera_fotos?id=' . $id),
                ];
            }
        }

        return rest_ensure_response([
            'success'    => true,
            'videacao'   => $videacao,
            'pixelizado' => $pixelizado,
        ]);
    }

    public static function rest_cache_status($request) {
        return rest_ensure_response([
            'success' => true,
            'layers'  => [
                'litespeed_plugin'    => class_exists('\LiteSpeed\Purge') || class_exists('LiteSpeed_Cache_Purge'),
                'hostinger_cache'     => class_exists('\Hostinger\WpPlugin\Cache\Purge'),
                'wp_object_cache'     => function_exists('wp_using_ext_object_cache') ? (bool) wp_using_ext_object_cache() : false,
                'opcache_available'   => function_exists('opcache_reset'),
                'categories_cached'   => get_transient('koux_cat_beta_categories') !== false,
            ],
            'last_daily_backup' => get_option('prontera_spa_last_daily_backup_date', ''),
        ]);
    }

    // ═══════════════════════════════════════════════════════════
    //  2. PRESETS DE ESTILO
    // ═══════════════════════════════════════════════════════════

    public static function rest_apply_preset($request) {
        $body = json_decode($request->get_body(), true);
        $preset = sanitize_key($body['preset'] ?? '');

        $presets = [
            'minimalismo_suizo' => [
                'catalogo_beta_hover_effect'             => 'scale_image',
                'catalogo_beta_header_button_style_dt'   => 'minimal',
                'catalogo_beta_header_button_style_mb'   => 'minimal',
                'catalogo_beta_header_pills_shape'       => 'sharp',
                'catalogo_beta_header_pills_glow_inner'  => 0,
                'catalogo_beta_pills_autocollapse_mobile'=> 0,
                'catalogo_beta_header_btn_hover_effects' => ['zoom'],
                'catalogo_beta_header_btn_active_effects'=> ['underline'],
                'catalogo_beta_logo_glow_enabled'        => 0,
                'catalogo_beta_logo_glow_hover'          => 0,
                'catalogo_beta_logo_glow_active'         => 0,
                'catalogo_beta_hero_bg_mode'             => 'image',
                'catalogo_beta_hero_anim_mouse_glow'     => 0,
                'catalogo_beta_text_animation'           => 'none',
                'catalogo_beta_contact_float_style'      => 'pill',
                'catalogo_beta_contact_btn_animation'    => 'none',
                'catalogo_beta_status_badge_style'       => 'minimal',
            ],
            'editorial_zara' => [
                'catalogo_beta_hover_effect'             => 'none',
                'catalogo_beta_header_button_style_dt'   => 'modern_uppercase',
                'catalogo_beta_header_button_style_mb'   => 'minimal',
                'catalogo_beta_header_pills_shape'       => 'rectangular',
                'catalogo_beta_header_pills_glow_inner'  => 0,
                'catalogo_beta_header_btn_active_effects'=> ['highlight'],
                'catalogo_beta_logo_glow_enabled'        => 0,
                'catalogo_beta_hero_bg_mode'             => 'image',
                'catalogo_beta_text_animation'           => 'mask_reveal',
                'catalogo_beta_contact_float_style'      => 'square',
                'catalogo_beta_contact_btn_animation'    => 'none',
                'catalogo_beta_status_badge_style'       => 'square',
            ],
            'glow_saas' => [
                'catalogo_beta_hover_effect'             => 'border_beam',
                'catalogo_beta_header_button_style_dt'   => 'glass_morphism',
                'catalogo_beta_header_button_style_mb'   => 'text_glow',
                'catalogo_beta_header_pills_shape'       => 'pill',
                'catalogo_beta_header_pills_glow_inner'  => 1,
                'catalogo_beta_header_btn_hover_effects' => ['glow', 'pulse'],
                'catalogo_beta_header_btn_active_effects'=> ['glow', 'border_glow'],
                'catalogo_beta_logo_glow_enabled'        => 1,
                'catalogo_beta_logo_glow_hover'          => 1,
                'catalogo_beta_logo_glow_active'         => 1,
                'catalogo_beta_hero_bg_mode'             => 'animated',
                'catalogo_beta_hero_anim_mouse_glow'     => 1,
                'catalogo_beta_text_animation'           => 'typewriter_glow',
                'catalogo_beta_contact_float_style'      => 'glass',
                'catalogo_beta_contact_btn_animation'    => 'glow',
                'catalogo_beta_status_badge_style'       => 'glass',
            ],
        ];

        if (!isset($presets[$preset])) {
            return new WP_Error(
                'prontera_mcp_invalid_preset',
                "Preset no reconocido. Disponibles: " . implode(', ', array_keys($presets)),
                ['status' => 400]
            );
        }

        $existing = get_option('prontera_spa_options', []);

        // Snapshot preventivo
        if (class_exists('Prontera_Plugin')) {
            Prontera_Plugin::create_snapshot($existing, "[AUTO-MCP] Preset aplicado: $preset");
        }

        foreach ($presets[$preset] as $k => $v) {
            $existing[$k] = $v;
        }

        update_option('prontera_spa_options', $existing);

        if (class_exists('Prontera_Plugin')) {
            Prontera_Plugin::purge_all_cache();
        }

        return rest_ensure_response([
            'success'       => true,
            'preset'        => $preset,
            'keys_changed'  => count($presets[$preset]),
            'message'       => "Preset '$preset' aplicado correctamente y caché purgada.",
        ]);
    }

    // ═══════════════════════════════════════════════════════════
    //  3. BACKUPS / SNAPSHOTS
    // ═══════════════════════════════════════════════════════════

    public static function rest_list_backups($request) {
        $history = get_option('prontera_spa_backups_history', []);
        if (!is_array($history)) $history = [];

        $list = [];
        foreach ($history as $s) {
            $list[] = [
                'id'        => $s['id'] ?? '',
                'timestamp' => $s['timestamp'] ?? 0,
                'time_str'  => $s['time_str'] ?? '',
                'note'      => $s['note'] ?? 'Sin nota',
                'keys_count'=> isset($s['spa_options']) && is_array($s['spa_options']) ? count($s['spa_options']) : 0,
            ];
        }

        return rest_ensure_response([
            'success'   => true,
            'total'     => count($list),
            'snapshots' => $list,
        ]);
    }

    public static function rest_create_backup($request) {
        $body = json_decode($request->get_body(), true);
        $note = sanitize_text_field($body['note'] ?? 'Backup manual vía MCP');

        $spa_opts = get_option('prontera_spa_options', []);
        if (class_exists('Prontera_Plugin')) {
            Prontera_Plugin::create_snapshot($spa_opts, $note);
        }

        $history = get_option('prontera_spa_backups_history', []);
        $latest = $history[0] ?? null;

        return rest_ensure_response([
            'success'   => true,
            'snapshot'  => $latest ? [
                'id'       => $latest['id'] ?? '',
                'time_str' => $latest['time_str'] ?? '',
                'note'     => $latest['note'] ?? $note,
            ] : null,
            'message'   => "Punto de restauración creado con éxito: '$note'.",
        ]);
    }

    public static function rest_restore_backup($request) {
        $body = json_decode($request->get_body(), true);
        $snap_id = sanitize_key($body['snapshot_id'] ?? '');
        $dry_run = !empty($body['dry_run']);
        $confirm = !empty($body['confirm']);

        if (empty($snap_id)) {
            return new WP_Error('prontera_mcp_bad_request', 'Falta snapshot_id.', ['status' => 400]);
        }

        $history = get_option('prontera_spa_backups_history', []);
        $target = null;
        if (is_array($history)) {
            foreach ($history as $s) {
                if (isset($s['id']) && $s['id'] === $snap_id) {
                    $target = $s;
                    break;
                }
            }
        }

        if (!$target || empty($target['spa_options'])) {
            return new WP_Error('prontera_mcp_not_found', "Snapshot '$snap_id' no encontrado.", ['status' => 404]);
        }

        if ($dry_run) {
            return rest_ensure_response([
                'success'     => true,
                'dry_run'     => true,
                'snapshot_id' => $snap_id,
                'time_str'    => $target['time_str'] ?? '',
                'note'        => $target['note'] ?? '',
                'keys_count'  => count($target['spa_options']),
                'message'     => "Simulación: se restauraría '$snap_id' preservando api_key y api_secret.",
            ]);
        }

        if (!$confirm) {
            return new WP_Error(
                'prontera_mcp_confirm_required',
                'Restaurar un backup es una acción destructiva: pasá confirm=true (o probá primero con dry_run=true).',
                ['status' => 409]
            );
        }

        // Restaurar opciones preservando credenciales
        $restored_opts = $target['spa_options'];
        $existing_opts = get_option('prontera_spa_options', []);
        if (!empty($existing_opts['api_key'])) $restored_opts['api_key'] = $existing_opts['api_key'];
        if (!empty($existing_opts['api_secret'])) $restored_opts['api_secret'] = $existing_opts['api_secret'];
        if (!empty($existing_opts['max_skew_seconds'])) $restored_opts['max_skew_seconds'] = $existing_opts['max_skew_seconds'];

        if (class_exists('Prontera_Plugin')) {
            Prontera_Plugin::$is_restoring_snapshot = true;
        }
        update_option('prontera_spa_options', $restored_opts);
        if (class_exists('Prontera_Plugin')) {
            Prontera_Plugin::$is_restoring_snapshot = false;
        }

        if (isset($target['koux_wc_sync_options']) && is_array($target['koux_wc_sync_options'])) {
            $sync_opts = $target['koux_wc_sync_options'];
            $existing_sync = get_option('koux_wc_sync_options', []);
            if (!empty($existing_sync['api_key'])) $sync_opts['api_key'] = $existing_sync['api_key'];
            if (!empty($existing_sync['api_secret'])) $sync_opts['api_secret'] = $existing_sync['api_secret'];
            update_option('koux_wc_sync_options', $sync_opts);
        }

        if (class_exists('Prontera_Plugin')) {
            Prontera_Plugin::purge_all_cache();
        }

        return rest_ensure_response([
            'success'     => true,
            'snapshot_id' => $snap_id,
            'restored_at' => $target['time_str'] ?? '',
            'message'     => "Snapshot '$snap_id' (" . ($target['note'] ?? '') . ") restaurado exitosamente.",
        ]);
    }

    // ═══════════════════════════════════════════════════════════
    //  4. DEBUG & DIAGNOSTICS
    // ═══════════════════════════════════════════════════════════

    public static function rest_debug_health($request) {
        global $wp_version, $wpdb;

        $memory_limit = ini_get('memory_limit');
        $php_version  = phpversion();
        $wc_active    = class_exists('WooCommerce');
        $wc_version   = $wc_active ? WC()->version : 'No activo';

        $spa_opts = get_option('prontera_spa_options', []);
        $sync_opts = get_option('koux_wc_sync_options', []);
        $history = get_option('prontera_spa_backups_history', []);

        return rest_ensure_response([
            'success' => true,
            'environment' => [
                'wordpress_version' => $wp_version,
                'php_version'       => $php_version,
                'memory_limit'      => $memory_limit,
                'woocommerce_active'=> $wc_active,
                'woocommerce_version'=> $wc_version,
            ],
            'prontera_plugin' => [
                'version'           => defined('Prontera_Plugin::VERSION') ? Prontera_Plugin::VERSION : '1.9.0',
                'options_configured'=> count($spa_opts),
                'snapshots_stored'  => is_array($history) ? count($history) : 0,
                'sync_active'       => !empty($sync_opts['pricing_enabled']),
            ],
            'database' => [
                'prefix'            => $wpdb->prefix,
                'status'            => 'conectada',
            ],
        ]);
    }

    public static function rest_debug_logs($request) {
        $lines_count = intval($request->get_param('lines') ?: 50);
        if ($lines_count <= 0 || $lines_count > 300) $lines_count = 50;

        $log_file = WP_CONTENT_DIR . '/debug.log';
        if (!file_exists($log_file) || !is_readable($log_file)) {
            return rest_ensure_response([
                'success' => true,
                'log_found' => false,
                'message' => 'El archivo wp-content/debug.log no existe o WP_DEBUG_LOG está inactivo.',
                'lines' => [],
            ]);
        }

        $content = file($log_file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $total = count($content);
        $slice = array_slice($content, max(0, $total - $lines_count));

        return rest_ensure_response([
            'success'   => true,
            'log_found' => true,
            'total_lines_file' => $total,
            'lines_returned'   => count($slice),
            'lines'     => $slice,
        ]);
    }

    // ═══════════════════════════════════════════════════════════
    //  5. PURGA DE CACHÉ
    // ═══════════════════════════════════════════════════════════

    public static function rest_purge_cache($request) {
        if (class_exists('Prontera_Plugin')) {
            Prontera_Plugin::purge_all_cache();
        }

        // Purgar transients comunes de WooCommerce / Prontera
        delete_transient('prontera_spa_catalog_cache');
        delete_transient('koux_catalogo_filters');

        return rest_ensure_response([
            'success' => true,
            'message' => 'Caché de Prontera SPA y transitorios purgados con éxito.',
        ]);
    }

    // ═══════════════════════════════════════════════════════════
    //  6. ANALÍTICA Y TELEMETRÍA DE LA SPA
    // ═══════════════════════════════════════════════════════════

    public static function rest_analytics_summary($request) {
        global $wpdb;
        $table_name = $wpdb->prefix . 'koux_spa_events';

        // Verificar si la tabla de telemetría existe
        $table_exists = $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $table_name));
        if ($table_exists !== $table_name) {
            return rest_ensure_response([
                'success'      => false,
                'table_exists' => false,
                'message'      => "La tabla {$table_name} aún no existe o no tiene eventos registrados.",
                'summary' => [
                    'total_sessions'      => 0,
                    'total_page_views'    => 0,
                    'total_product_views' => 0,
                    'total_add_to_cart'   => 0,
                    'total_checkouts'     => 0,
                    'total_purchases'     => 0,
                    'total_revenue_ars'   => 0,
                ],
                'top_products'    => [],
                'abandoned_carts' => [],
                'utm_sources'     => [],
            ]);
        }

        $days = intval($request->get_param('days') ?: 30);
        if ($days < 1) $days = 1;
        if ($days > 180) $days = 180;

        $limit = intval($request->get_param('limit') ?: 10);
        if ($limit < 1) $limit = 10;
        if ($limit > 50) $limit = 50;

        // 1. Resumen Global / Embudo (KPIs)
        $kpi = $wpdb->get_row($wpdb->prepare("
            SELECT 
                COUNT(DISTINCT session_id) as total_sessions,
                COUNT(CASE WHEN event_type IN ('page_view', 'view') THEN 1 END) as total_page_views,
                COUNT(CASE WHEN event_type = 'product_view' THEN 1 END) as total_product_views,
                COUNT(CASE WHEN event_type = 'add_to_cart' THEN 1 END) as total_add_to_cart,
                COUNT(CASE WHEN event_type IN ('checkout_start', 'initiate_checkout') THEN 1 END) as total_checkouts,
                COUNT(CASE WHEN event_type = 'purchase' THEN 1 END) as total_purchases,
                COALESCE(SUM(CASE WHEN event_type = 'purchase' THEN value_ars ELSE 0 END), 0) as total_revenue_ars,
                AVG(CASE WHEN event_type = 'product_duration' AND duration_ms > 0 THEN duration_ms END) as avg_duration_ms
            FROM {$table_name}
            WHERE created_at >= DATE_SUB(NOW(), INTERVAL %d DAY)
        ", $days), ARRAY_A);

        $total_sessions      = intval($kpi['total_sessions'] ?? 0);
        $total_product_views = intval($kpi['total_product_views'] ?? 0);
        $total_add_to_cart   = intval($kpi['total_add_to_cart'] ?? 0);
        $total_checkouts     = intval($kpi['total_checkouts'] ?? 0);
        $total_purchases     = intval($kpi['total_purchases'] ?? 0);
        $total_revenue_ars   = floatval($kpi['total_revenue_ars'] ?? 0);

        $view_to_cart_rate     = $total_product_views > 0 ? round(($total_add_to_cart / $total_product_views) * 100, 2) : 0.0;
        $cart_to_checkout_rate = $total_add_to_cart > 0 ? round(($total_checkouts / $total_add_to_cart) * 100, 2) : 0.0;
        $checkout_to_purchase_rate = $total_checkouts > 0 ? round(($total_purchases / $total_checkouts) * 100, 2) : 0.0;
        $overall_conversion_rate   = $total_sessions > 0 ? round(($total_purchases / $total_sessions) * 100, 2) : 0.0;
        $average_order_value       = $total_purchases > 0 ? round($total_revenue_ars / $total_purchases, 2) : 0.0;

        // 2. Top Productos por Interés (Vistas y Añadidos al Carrito)
        $top_products = $wpdb->get_results($wpdb->prepare("
            SELECT 
                product_id,
                MAX(product_name) as name,
                MAX(category) as category,
                COUNT(CASE WHEN event_type = 'product_view' THEN 1 END) as views,
                COUNT(CASE WHEN event_type = 'add_to_cart' THEN 1 END) as carts,
                COUNT(CASE WHEN event_type = 'purchase' THEN 1 END) as purchases,
                ROUND(AVG(CASE WHEN event_type = 'product_duration' AND duration_ms > 0 THEN duration_ms / 1000 END), 1) as avg_seconds
            FROM {$table_name}
            WHERE created_at >= DATE_SUB(NOW(), INTERVAL %d DAY)
              AND product_id IS NOT NULL 
              AND product_id > 0
            GROUP BY product_id
            ORDER BY views DESC
            LIMIT %d
        ", $days, $limit), ARRAY_A);

        // Enriquecer con precio actual e imagen de WooCommerce si está disponible
        if (!empty($top_products) && function_exists('wc_get_product')) {
            foreach ($top_products as &$prod) {
                $pid = intval($prod['product_id']);
                $wc_p = wc_get_product($pid);
                if ($wc_p) {
                    $prod['price_ars'] = floatval($wc_p->get_price());
                    $prod['stock_status'] = $wc_p->get_stock_status();
                    $prod['permalink'] = $wc_p->get_permalink();
                    $image_id = $wc_p->get_image_id();
                    $prod['image_url'] = $image_id ? wp_get_attachment_image_url($image_id, 'medium') : '';
                }
            }
            unset($prod);
        }

        // 3. Carritos Abandonados (Alta intención sin compra)
        $abandoned = $wpdb->get_results($wpdb->prepare("
            SELECT 
                product_id,
                MAX(product_name) as name,
                MAX(category) as category,
                COUNT(CASE WHEN event_type = 'add_to_cart' THEN 1 END) as carts,
                COUNT(CASE WHEN event_type = 'purchase' THEN 1 END) as purchases,
                (COUNT(CASE WHEN event_type = 'add_to_cart' THEN 1 END) - COUNT(CASE WHEN event_type = 'purchase' THEN 1 END)) as abandoned_count
            FROM {$table_name}
            WHERE created_at >= DATE_SUB(NOW(), INTERVAL %d DAY)
              AND product_id IS NOT NULL 
              AND product_id > 0
            GROUP BY product_id
            HAVING abandoned_count > 0
            ORDER BY abandoned_count DESC
            LIMIT %d
        ", $days, $limit), ARRAY_A);

        if (!empty($abandoned) && function_exists('wc_get_product')) {
            foreach ($abandoned as &$ab) {
                $pid = intval($ab['product_id']);
                $wc_p = wc_get_product($pid);
                if ($wc_p) {
                    $price = floatval($wc_p->get_price());
                    $ab['price_ars'] = $price;
                    $ab['lost_potential_ars'] = round($price * intval($ab['abandoned_count']), 2);
                    $ab['permalink'] = $wc_p->get_permalink();
                }
            }
            unset($ab);
        }

        // 4. Rendimiento por Fuentes de Tráfico (UTMs)
        $utms = $wpdb->get_results($wpdb->prepare("
            SELECT 
                COALESCE(NULLIF(utm_source, ''), 'directo / orgánico') as source,
                COALESCE(NULLIF(utm_medium, ''), 'none') as medium,
                COALESCE(NULLIF(utm_campaign, ''), 'sin_campaña') as campaign,
                COUNT(DISTINCT session_id) as sessions,
                COUNT(CASE WHEN event_type = 'product_view' THEN 1 END) as product_views,
                COUNT(CASE WHEN event_type = 'add_to_cart' THEN 1 END) as carts,
                COUNT(CASE WHEN event_type = 'purchase' THEN 1 END) as purchases,
                COALESCE(SUM(CASE WHEN event_type = 'purchase' THEN value_ars ELSE 0 END), 0) as revenue_ars
            FROM {$table_name}
            WHERE created_at >= DATE_SUB(NOW(), INTERVAL %d DAY)
            GROUP BY utm_source, utm_medium, utm_campaign
            ORDER BY sessions DESC
            LIMIT 10
        ", $days), ARRAY_A);

        // 5. Dispositivos
        $devices = $wpdb->get_results($wpdb->prepare("
            SELECT 
                COALESCE(device_type, 'desconocido') as device,
                COUNT(DISTINCT session_id) as count
            FROM {$table_name}
            WHERE created_at >= DATE_SUB(NOW(), INTERVAL %d DAY)
            GROUP BY device_type
            ORDER BY count DESC
        ", $days), ARRAY_A);

        return rest_ensure_response([
            'success'      => true,
            'table_exists' => true,
            'period_days'  => $days,
            'kpis' => [
                'total_sessions'            => $total_sessions,
                'total_page_views'          => intval($kpi['total_page_views'] ?? 0),
                'total_product_views'       => $total_product_views,
                'total_add_to_cart'         => $total_add_to_cart,
                'total_checkouts'           => $total_checkouts,
                'total_purchases'           => $total_purchases,
                'total_revenue_ars'         => $total_revenue_ars,
                'average_order_value_ars'   => $average_order_value,
                'conversion_rates' => [
                    'overall_conversion_pct'     => $overall_conversion_rate,
                    'view_to_cart_pct'           => $view_to_cart_rate,
                    'cart_to_checkout_pct'       => $cart_to_checkout_rate,
                    'checkout_to_purchase_pct'   => $checkout_to_purchase_rate,
                ],
            ],
            'top_products'    => $top_products,
            'abandoned_carts' => $abandoned,
            'traffic_sources' => $utms,
            'devices'         => $devices,
        ]);
    }
}

