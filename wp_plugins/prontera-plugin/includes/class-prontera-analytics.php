<?php
/**
 * Prontera Analytics — Sistema Integral de Telemetría Propia y Métricas para Prontera SPA.
 *
 * Captura, almacena y procesa interacciones de usuarios en tiempo real en la base de datos de WordPress,
 * genera reportes de rendimiento y sincroniza eventos con Google Analytics 4, Meta Pixel y Microsoft Clarity.
 */

if (!defined('ABSPATH')) { exit; }

class Prontera_Analytics {

    const TABLE_NAME   = 'koux_spa_events';
    const DB_VERSION   = '1.0.0';
    const OPTION_KEY   = 'prontera_analytics_options';

    public static function init() {
        // Inicializar tabla en BD si es necesario
        add_action('admin_init', [__CLASS__, 'check_db_table']);

        // Endpoints AJAX para captura de telemetría (públicos y autenticados)
        add_action('wp_ajax_koux_spa_event',        [__CLASS__, 'ajax_handle_event']);
        add_action('wp_ajax_nopriv_koux_spa_event', [__CLASS__, 'ajax_handle_event']);

        // Endpoints AJAX para el dashboard administrativo
        add_action('wp_ajax_koux_spa_get_stats',    [__CLASS__, 'ajax_get_stats']);
        add_action('wp_ajax_koux_spa_export_csv',   [__CLASS__, 'ajax_export_csv']);
        add_action('wp_ajax_koux_spa_clear_data',   [__CLASS__, 'ajax_clear_data']);

        // Cron para limpieza periódica de datos antiguos
        add_action('prontera_analytics_cleanup_cron', [__CLASS__, 'cleanup_old_events']);
        if (!wp_next_scheduled('prontera_analytics_cleanup_cron')) {
            wp_schedule_event(time(), 'daily', 'prontera_analytics_cleanup_cron');
        }
    }

    /**
     * Retorna las opciones de configuración de telemetría.
     */
    public static function get_options() {
        $defaults = [
            'enabled'              => true,
            'ga4_id'               => '',
            'meta_pixel_id'        => '',
            'clarity_id'           => '',
            'retention_days'       => 90,
            'geoip_enabled'        => true,
            'track_admin'          => false,
        ];
        $opts = get_option(self::OPTION_KEY, []);
        return wp_parse_args(is_array($opts) ? $opts : [], $defaults);
    }

    /**
     * Guarda y sanitiza las opciones.
     */
    public static function update_options($input) {
        $clean = [
            'enabled'              => !empty($input['enabled']),
            'ga4_id'               => sanitize_text_field($input['ga4_id'] ?? ''),
            'meta_pixel_id'        => sanitize_text_field($input['meta_pixel_id'] ?? ''),
            'clarity_id'           => sanitize_text_field($input['clarity_id'] ?? ''),
            'retention_days'       => max(7, min(365, intval($input['retention_days'] ?? 90))),
            'geoip_enabled'        => !empty($input['geoip_enabled']),
            'track_admin'          => !empty($input['track_admin']),
        ];
        update_option(self::OPTION_KEY, $clean);
        return $clean;
    }

    /**
     * Crea o actualiza la tabla de base de datos MySQL para eventos de la SPA.
     */
    public static function check_db_table() {
        $installed_ver = get_option('prontera_analytics_db_ver', '');
        if ($installed_ver === self::DB_VERSION) {
            return;
        }

        global $wpdb;
        $table_name = $wpdb->prefix . self::TABLE_NAME;
        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE $table_name (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            event_type VARCHAR(64) NOT NULL,
            session_id VARCHAR(64) NOT NULL,
            fingerprint VARCHAR(64) DEFAULT NULL,
            product_id BIGINT UNSIGNED DEFAULT NULL,
            product_name VARCHAR(255) DEFAULT NULL,
            category VARCHAR(128) DEFAULT NULL,
            utm_source VARCHAR(128) DEFAULT NULL,
            utm_medium VARCHAR(64) DEFAULT NULL,
            utm_campaign VARCHAR(128) DEFAULT NULL,
            utm_content VARCHAR(128) DEFAULT NULL,
            device_type VARCHAR(16) DEFAULT NULL,
            os_name VARCHAR(32) DEFAULT NULL,
            browser VARCHAR(32) DEFAULT NULL,
            screen_w SMALLINT UNSIGNED DEFAULT NULL,
            country VARCHAR(64) DEFAULT NULL,
            region VARCHAR(64) DEFAULT NULL,
            city VARCHAR(64) DEFAULT NULL,
            duration_ms INT UNSIGNED DEFAULT NULL,
            referrer TEXT DEFAULT NULL,
            page_url VARCHAR(512) DEFAULT NULL,
            value_ars DECIMAL(12,2) DEFAULT NULL,
            meta_json JSON DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            KEY idx_event_type (event_type),
            KEY idx_session (session_id),
            KEY idx_product (product_id),
            KEY idx_category (category),
            KEY idx_utm_source (utm_source),
            KEY idx_device (device_type),
            KEY idx_created (created_at)
        ) $charset_collate;";

        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        dbDelta($sql);

        update_option('prontera_analytics_db_ver', self::DB_VERSION);
    }

    /**
     * Obtiene la IP real del cliente.
     */
    public static function get_client_ip() {
        $ip_keys = [
            'HTTP_CF_CONNECTING_IP',
            'HTTP_X_FORWARDED_FOR',
            'HTTP_X_FORWARDED',
            'HTTP_FORWARDED_FOR',
            'HTTP_FORWARDED',
            'REMOTE_ADDR'
        ];
        foreach ($ip_keys as $key) {
            if (!empty($_SERVER[$key])) {
                $ips = explode(',', $_SERVER[$key]);
                $ip = trim($ips[0]);
                if (filter_var($ip, FILTER_VALIDATE_IP)) {
                    return $ip;
                }
            }
        }
        return '127.0.0.1';
    }

    /**
     * Resuelve país, provincia/región y ciudad mediante GeoIP.
     * Utiliza un caché transitorio para no saturar consultas en IPs recurrentes.
     */
    public static function resolve_geoip($ip) {
        if ($ip === '127.0.0.1' || $ip === '::1' || strpos($ip, '192.168.') === 0 || strpos($ip, '10.') === 0) {
            return ['country' => 'Local / Dev', 'region' => 'Buenos Aires', 'city' => 'Localhost'];
        }

        $cache_key = 'koux_geo_' . md5($ip);
        $cached = get_transient($cache_key);
        if ($cached !== false && is_array($cached)) {
            return $cached;
        }

        // Detectar país directamente desde headers de Cloudflare si está disponible
        $cf_country = !empty($_SERVER['HTTP_CF_IPCOUNTRY']) ? strtoupper(trim($_SERVER['HTTP_CF_IPCOUNTRY'])) : '';
        $country_names = [
            'AR' => 'Argentina', 'UY' => 'Uruguay', 'CL' => 'Chile', 'BR' => 'Brasil',
            'PY' => 'Paraguay', 'BO' => 'Bolivia', 'PE' => 'Perú', 'CO' => 'Colombia',
            'VE' => 'Venezuela', 'EC' => 'Ecuador', 'MX' => 'México', 'PA' => 'Panamá',
            'CR' => 'Costa Rica', 'DO' => 'República Dominicana', 'GT' => 'Guatemala',
            'HN' => 'Honduras', 'SV' => 'El Salvador', 'NI' => 'Nicaragua', 'CU' => 'Cuba',
            'PR' => 'Puerto Rico', 'US' => 'Estados Unidos', 'ES' => 'España', 'IT' => 'Italia',
            'FR' => 'Francia', 'DE' => 'Alemania', 'GB' => 'Reino Unido', 'CA' => 'Canadá',
            'PT' => 'Portugal', 'CH' => 'Suiza', 'NL' => 'Países Bajos', 'IL' => 'Israel',
            'AU' => 'Australia', 'JP' => 'Japón', 'CN' => 'China', 'KR' => 'Corea del Sur'
        ];
        $detected_country = 'Argentina';
        if ($cf_country) {
            if (isset($country_names[$cf_country])) {
                $detected_country = $country_names[$cf_country];
            } elseif (class_exists('Locale')) {
                $locale_name = \Locale::getDisplayRegion('-' . $cf_country, 'es');
                $detected_country = !empty($locale_name) ? $locale_name : $cf_country;
            } else {
                $detected_country = $cf_country;
            }
        }

        $cf_region = !empty($_SERVER['HTTP_CF_REGION']) ? sanitize_text_field($_SERVER['HTTP_CF_REGION']) : '';
        $cf_city   = !empty($_SERVER['HTTP_CF_IPCITY']) ? sanitize_text_field($_SERVER['HTTP_CF_IPCITY']) : '';

        if ($cf_country && ($cf_region || $cf_city)) {
            $res = [
                'country' => $detected_country,
                'region'  => $cf_region ?: 'Buenos Aires',
                'city'    => $cf_city ?: 'CABA',
            ];
            set_transient($cache_key, $res, 7 * DAY_IN_SECONDS);
            return $res;
        }

        $res = ['country' => $detected_country, 'region' => 'Buenos Aires', 'city' => 'Desconocido'];

        // Consulta ultra-rápida de respaldo a ip-api.com (formato JSON)
        $response = wp_remote_get("http://ip-api.com/json/{$ip}?fields=status,country,regionName,city", [
            'timeout'   => 0.8,
            'sslverify' => false,
        ]);

        if (!is_wp_error($response) && wp_remote_retrieve_response_code($response) === 200) {
            $data = json_decode(wp_remote_retrieve_body($response), true);
            if (!empty($data) && ($data['status'] ?? '') === 'success') {
                $res = [
                    'country' => sanitize_text_field($data['country'] ?? $detected_country),
                    'region'  => sanitize_text_field($data['regionName'] ?? 'Buenos Aires'),
                    'city'    => sanitize_text_field($data['city'] ?? 'CABA'),
                ];
            }
        }

        // Cachear resultado durante 7 días
        set_transient($cache_key, $res, 7 * DAY_IN_SECONDS);
        return $res;
    }

    /**
     * Handler AJAX para recibir y guardar eventos enviados desde el frontend SPA.
     */
    public static function ajax_handle_event() {
        $opts = self::get_options();
        if (empty($opts['enabled'])) {
            wp_send_json_success(['status' => 'disabled']);
        }

        // Evitar rastreo de administradores si está desactivado
        if (current_user_can('manage_options') && empty($opts['track_admin'])) {
            wp_send_json_success(['status' => 'ignored_admin']);
        }

        // Obtener payload (soporta JSON en php://input o variables POST)
        $raw_input = file_get_contents('php://input');
        $payload = [];
        if (!empty($raw_input)) {
            $decoded = json_decode($raw_input, true);
            if (is_array($decoded)) {
                $payload = $decoded;
            }
        }
        if (empty($payload) && !empty($_POST)) {
            $payload = $_POST;
        }

        $event_type = sanitize_key($payload['event_type'] ?? 'page_view');
        $session_id = sanitize_text_field($payload['session_id'] ?? '');
        if (empty($session_id)) {
            $session_id = 'sess_' . md5(self::get_client_ip() . ($_SERVER['HTTP_USER_AGENT'] ?? '') . date('Y-m-d'));
        }

        $ip = self::get_client_ip();
        $geo = (!empty($opts['geoip_enabled'])) ? self::resolve_geoip($ip) : ['country' => null, 'region' => null, 'city' => null];

        global $wpdb;
        $table_name = $wpdb->prefix . self::TABLE_NAME;

        $insert_data = [
            'event_type'   => $event_type,
            'session_id'   => substr($session_id, 0, 64),
            'fingerprint'  => sanitize_text_field(substr($payload['fingerprint'] ?? '', 0, 64)),
            'product_id'   => !empty($payload['product_id']) ? intval($payload['product_id']) : null,
            'product_name' => !empty($payload['product_name']) ? sanitize_text_field(substr($payload['product_name'], 0, 255)) : null,
            'category'     => !empty($payload['category']) ? sanitize_text_field(substr($payload['category'], 0, 128)) : null,
            'utm_source'   => !empty($payload['utm_source']) ? sanitize_text_field(substr($payload['utm_source'], 0, 128)) : null,
            'utm_medium'   => !empty($payload['utm_medium']) ? sanitize_text_field(substr($payload['utm_medium'], 0, 64)) : null,
            'utm_campaign' => !empty($payload['utm_campaign']) ? sanitize_text_field(substr($payload['utm_campaign'], 0, 128)) : null,
            'utm_content'  => !empty($payload['utm_content']) ? sanitize_text_field(substr($payload['utm_content'], 0, 128)) : null,
            'device_type'  => !empty($payload['device_type']) ? sanitize_text_field(substr($payload['device_type'], 0, 16)) : 'mobile',
            'os_name'      => !empty($payload['os_name']) ? sanitize_text_field(substr($payload['os_name'], 0, 32)) : 'unknown',
            'browser'      => !empty($payload['browser']) ? sanitize_text_field(substr($payload['browser'], 0, 32)) : 'unknown',
            'screen_w'     => !empty($payload['screen_w']) ? intval($payload['screen_w']) : null,
            'country'      => $geo['country'],
            'region'       => $geo['region'],
            'city'         => $geo['city'],
            'duration_ms'  => !empty($payload['duration_ms']) ? intval($payload['duration_ms']) : null,
            'referrer'     => !empty($payload['referrer']) ? esc_url_raw($payload['referrer']) : null,
            'page_url'     => !empty($payload['page_url']) ? esc_url_raw($payload['page_url']) : null,
            'value_ars'    => !empty($payload['value_ars']) ? floatval($payload['value_ars']) : null,
            'meta_json'    => !empty($payload['meta']) && is_array($payload['meta']) ? wp_json_encode($payload['meta']) : null,
            'created_at'   => current_time('mysql'),
        ];

        $wpdb->insert($table_name, $insert_data);

        wp_send_json_success(['recorded' => true, 'id' => $wpdb->insert_id]);
    }

    /**
     * Obtiene estadísticas agregadas para el dashboard administrativo.
     */
    public static function ajax_get_stats() {
        if (!current_user_can('manage_options') && !current_user_can('manage_woocommerce')) {
            wp_send_json_error(['message' => 'No autorizado']);
        }

        $range = sanitize_text_field($_GET['range'] ?? '30d');
        global $wpdb;
        $table_name = $wpdb->prefix . self::TABLE_NAME;

        $date_where = "created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)";
        if ($range === 'today') {
            $date_where = "DATE(created_at) = CURDATE()";
        } elseif ($range === '7d') {
            $date_where = "created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)";
        } elseif ($range === 'all') {
            $date_where = "1=1";
        }

        // 1. Métricas Generales (KPIs)
        $kpi = $wpdb->get_row("
            SELECT 
                COUNT(DISTINCT session_id) as total_sessions,
                COUNT(CASE WHEN event_type = 'page_view' THEN 1 END) as total_page_views,
                COUNT(CASE WHEN event_type = 'product_view' THEN 1 END) as total_product_views,
                COUNT(CASE WHEN event_type = 'add_to_cart' THEN 1 END) as total_add_to_cart,
                COUNT(CASE WHEN event_type = 'checkout_start' THEN 1 END) as total_checkouts,
                COUNT(CASE WHEN event_type = 'purchase' THEN 1 END) as total_purchases,
                COALESCE(SUM(CASE WHEN event_type = 'purchase' THEN value_ars ELSE 0 END), 0) as total_revenue_ars,
                AVG(CASE WHEN event_type = 'product_duration' AND duration_ms > 0 THEN duration_ms END) as avg_product_duration_ms
            FROM $table_name
            WHERE $date_where
        ", ARRAY_A);

        // 2. Tendencia Diaria (Sesiones y Vistas de Producto)
        $trend = $wpdb->get_results("
            SELECT 
                DATE(created_at) as date_val,
                COUNT(DISTINCT session_id) as sessions,
                COUNT(CASE WHEN event_type = 'product_view' THEN 1 END) as product_views,
                COUNT(CASE WHEN event_type = 'add_to_cart' THEN 1 END) as add_to_carts
            FROM $table_name
            WHERE $date_where
            GROUP BY DATE(created_at)
            ORDER BY date_val ASC
        ", ARRAY_A);

        // 3. Top Camperas / Productos vistos
        $top_products = $wpdb->get_results("
            SELECT 
                product_id,
                MAX(product_name) as name,
                MAX(category) as category,
                COUNT(CASE WHEN event_type = 'product_view' THEN 1 END) as views,
                COUNT(CASE WHEN event_type = 'add_to_cart' THEN 1 END) as carts,
                AVG(CASE WHEN event_type = 'product_duration' AND duration_ms > 0 THEN duration_ms END) as avg_duration_ms
            FROM $table_name
            WHERE $date_where AND product_id IS NOT NULL AND product_id > 0
            GROUP BY product_id
            ORDER BY views DESC
            LIMIT 15
        ", ARRAY_A);

        // 4. Dispositivos y Sistemas Operativos
        $devices = $wpdb->get_results("
            SELECT 
                COALESCE(device_type, 'mobile') as device,
                COUNT(DISTINCT session_id) as count
            FROM $table_name
            WHERE $date_where
            GROUP BY device_type
            ORDER BY count DESC
        ", ARRAY_A);

        $os_list = $wpdb->get_results("
            SELECT 
                COALESCE(os_name, 'Desconocido') as os,
                COUNT(DISTINCT session_id) as count
            FROM $table_name
            WHERE $date_where
            GROUP BY os_name
            ORDER BY count DESC
            LIMIT 6
        ", ARRAY_A);

        // 5. Fuentes de Tráfico (UTMs y Referrers)
        $sources = $wpdb->get_results("
            SELECT 
                COALESCE(utm_source, 'Directo / Orgánico') as source,
                COALESCE(utm_campaign, '—') as campaign,
                COUNT(DISTINCT session_id) as sessions,
                COUNT(CASE WHEN event_type = 'product_view' THEN 1 END) as product_views,
                COUNT(CASE WHEN event_type = 'add_to_cart' THEN 1 END) as carts
            FROM $table_name
            WHERE $date_where
            GROUP BY utm_source, utm_campaign
            ORDER BY sessions DESC
            LIMIT 10
        ", ARRAY_A);

        // 6. Ciudades y Regiones
        $cities = $wpdb->get_results("
            SELECT 
                CONCAT(COALESCE(city, 'Desconocido'), ', ', COALESCE(region, '')) as location,
                COUNT(DISTINCT session_id) as sessions,
                COUNT(CASE WHEN event_type = 'product_view' THEN 1 END) as views
            FROM $table_name
            WHERE $date_where AND city IS NOT NULL AND city != ''
            GROUP BY location
            ORDER BY sessions DESC
            LIMIT 10
        ", ARRAY_A);

        // 7. Últimas Sesiones en Vivo (Explorador)
        $recent_sessions = $wpdb->get_results("
            SELECT 
                session_id,
                MAX(device_type) as device_type,
                MAX(os_name) as os_name,
                MAX(city) as city,
                MAX(utm_source) as utm_source,
                COUNT(CASE WHEN event_type = 'product_view' THEN 1 END) as products_viewed,
                COUNT(CASE WHEN event_type = 'add_to_cart' THEN 1 END) as carts,
                MIN(created_at) as started_at,
                MAX(created_at) as last_seen
            FROM $table_name
            WHERE $date_where
            GROUP BY session_id
            ORDER BY last_seen DESC
            LIMIT 25
        ", ARRAY_A);

        wp_send_json_success([
            'kpi'             => $kpi,
            'trend'           => $trend,
            'top_products'    => $top_products,
            'devices'         => $devices,
            'os_list'         => $os_list,
            'sources'         => $sources,
            'cities'          => $cities,
            'recent_sessions' => $recent_sessions,
        ]);
    }

    /**
     * Exporta todos los eventos a un archivo CSV estructurado.
     */
    public static function ajax_export_csv() {
        if (!current_user_can('manage_options') && !current_user_can('manage_woocommerce')) {
            wp_die('No autorizado.');
        }

        global $wpdb;
        $table_name = $wpdb->prefix . self::TABLE_NAME;

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=koux_analytics_export_' . date('Y-m-d_His') . '.csv');

        $output = fopen('php://output', 'w');
        // Encabezados
        fputcsv($output, [
            'ID', 'Fecha', 'Tipo Evento', 'Sesion ID', 'Producto ID', 'Producto',
            'Categoria', 'UTM Source', 'UTM Medium', 'UTM Campaign', 'Dispositivo',
            'SO', 'Navegador', 'Pais', 'Region', 'Ciudad', 'Duracion (seg)', 'Valor ARS', 'URL'
        ]);

        $results = $wpdb->get_results("SELECT * FROM $table_name ORDER BY id DESC LIMIT 10000", ARRAY_A);
        if (!empty($results)) {
            foreach ($results as $row) {
                fputcsv($output, [
                    $row['id'],
                    $row['created_at'],
                    $row['event_type'],
                    $row['session_id'],
                    $row['product_id'],
                    $row['product_name'],
                    $row['category'],
                    $row['utm_source'],
                    $row['utm_medium'],
                    $row['utm_campaign'],
                    $row['device_type'],
                    $row['os_name'],
                    $row['browser'],
                    $row['country'],
                    $row['region'],
                    $row['city'],
                    !empty($row['duration_ms']) ? round($row['duration_ms'] / 1000, 1) : '',
                    $row['value_ars'],
                    $row['page_url']
                ]);
            }
        }
        fclose($output);
        exit;
    }

    /**
     * Limpia la base de datos de eventos antiguos o vacía todos los registros.
     */
    public static function ajax_clear_data() {
        if ((!current_user_can('manage_options') && !current_user_can('manage_woocommerce')) || !check_admin_referer('koux_spa_clear_nonce')) {
            wp_send_json_error(['message' => 'No autorizado']);
        }

        $type = sanitize_key($_POST['clear_type'] ?? 'all');
        global $wpdb;
        $table_name = $wpdb->prefix . self::TABLE_NAME;

        if ($type === 'all') {
            $wpdb->query("TRUNCATE TABLE $table_name");
            wp_send_json_success(['message' => 'Todos los datos de telemetría han sido eliminados.']);
        } else {
            $days = intval($_POST['days'] ?? 90);
            $wpdb->query($wpdb->prepare("DELETE FROM $table_name WHERE created_at < DATE_SUB(NOW(), INTERVAL %d DAY)", $days));
            wp_send_json_success(['message' => "Se eliminaron registros con más de {$days} días de antigüedad."]);
        }
    }

    /**
     * Cron diario para depuración de registros antiguos.
     */
    public static function cleanup_old_events() {
        $opts = self::get_options();
        $days = intval($opts['retention_days'] ?? 90);
        if ($days <= 0) return;

        global $wpdb;
        $table_name = $wpdb->prefix . self::TABLE_NAME;
        $wpdb->query($wpdb->prepare("DELETE FROM $table_name WHERE created_at < DATE_SUB(NOW(), INTERVAL %d DAY)", $days));
    }

    /**
     * Renderiza el panel principal de Telemetría & Analytics en WP Admin.
     */
    public static function render_dashboard() {
        // Procesar guardado de opciones de configuración
        $save_message = '';
        if (!empty($_POST['koux_save_analytics_settings']) && check_admin_referer('koux_analytics_settings_nonce')) {
            self::update_options($_POST['prontera_analytics']);
            $save_message = '¡Configuración de Analytics guardada exitosamente!';
        }

        $opts = self::get_options();
        ?>
        <div class="koux-analytics-dashboard">
            <?php if (!empty($save_message)): ?>
                <div style="background:rgba(37, 99, 235, 0.15); border:1px solid #2563eb; color:#93c5fd; padding:12px 16px; border-radius:6px; margin-bottom:20px; font-weight:600; display:flex; align-items:center; gap:8px;">
                    <span>✅</span> <?php echo esc_html($save_message); ?>
                </div>
            <?php endif; ?>

            <!-- Cabecera y Filtros -->
            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:16px; margin-bottom:24px;">
                <div>
                    <h2 style="color:#ffffff; font-size:22px; margin:0 0 6px 0; font-weight: 600; display:flex; align-items:center; gap:10px;">
                        <span>📊</span> Telemetría de Marca & Interacciones (Prontera SPA)
                        <span style="font-size:11px; background:#374151; color:#f59e0b; border:1px solid #4b5563; padding:2px 8px; border-radius:4px; font-weight:700;">EN VIVO</span>
                    </h2>
                    <p style="color:#94a3b8; margin:0; font-size:13px;">Métricas de tráfico, visualización de camperas, comportamiento de compra y geolocalización.</p>
                </div>

                <div style="display:flex; gap:10px; align-items:center;">
                    <!-- Rango de fecha -->
                    <div style="background:#111827; border:1px solid #374151; border-radius:6px; padding:3px; display:inline-flex;">
                        <button type="button" class="koux-range-btn" data-range="today" style="background:transparent; color:#9ca3af; border:none; padding:6px 14px; border-radius:4px; font-size:12px; font-weight:500; cursor:pointer;">Hoy</button>
                        <button type="button" class="koux-range-btn" data-range="7d" style="background:transparent; color:#9ca3af; border:none; padding:6px 14px; border-radius:4px; font-size:12px; font-weight:500; cursor:pointer;">7 Días</button>
                        <button type="button" class="koux-range-btn active" data-range="30d" style="background:#2563eb; color:#ffffff; border:none; padding:6px 14px; border-radius:4px; font-size:12px; font-weight:600; cursor:pointer;">30 Días</button>
                        <button type="button" class="koux-range-btn" data-range="all" style="background:transparent; color:#9ca3af; border:none; padding:6px 14px; border-radius:4px; font-size:12px; font-weight:500; cursor:pointer;">Todo</button>
                    </div>

                    <!-- Botón Exportar CSV -->
                    <a href="<?php echo admin_url('admin-ajax.php?action=koux_spa_export_csv'); ?>" target="_blank" style="background:#374151; color:#f9fafb; border:1px solid #4b5563; padding:6px 14px; border-radius:6px; font-size:12px; font-weight:600; text-decoration:none; display:inline-flex; align-items:center; gap:6px;">
                        <span>📥</span> Exportar CSV
                    </a>
                </div>
            </div>

            <!-- Fila de Tarjetas KPI -->
            <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(200px, 1fr)); gap:16px; margin-bottom:24px;">
                <div class="koux-stat-card" style="background:#1f2937; border:1px solid #374151; border-radius:8px; padding:18px;">
                    <div style="font-size:11px; font-weight:700; color:#94a3b8; text-transform:uppercase; margin-bottom:6px; display:flex; justify-content:space-between;">
                        <span>👥 Sesiones Únicas</span>
                        <span style="color:#2563eb;">●</span>
                    </div>
                    <div id="kpi-sessions" style="font-size:28px; font-weight: 600; color:#ffffff;">—</div>
                    <div style="font-size:11px; color:#64748b; margin-top:4px;">Visitantes en el período</div>
                </div>

                <div class="koux-stat-card" style="background:#1f2937; border:1px solid #374151; border-radius:8px; padding:18px;">
                    <div style="font-size:11px; font-weight:700; color:#94a3b8; text-transform:uppercase; margin-bottom:6px; display:flex; justify-content:space-between;">
                        <span>👁Vistas de Camperas</span>
                        <span style="color:#38bdf8;">●</span>
                    </div>
                    <div id="kpi-product-views" style="font-size:28px; font-weight: 600; color:#38bdf8;">—</div>
                    <div style="font-size:11px; color:#64748b; margin-top:4px;">Aperturas del visor lateral</div>
                </div>

                <div class="koux-stat-card" style="background:#1f2937; border:1px solid #374151; border-radius:8px; padding:18px;">
                    <div style="font-size:11px; font-weight:700; color:#94a3b8; text-transform:uppercase; margin-bottom:6px; display:flex; justify-content:space-between;">
                        <span>Agregados al Carrito</span>
                        <span style="color:#f59e0b;">●</span>
                    </div>
                    <div id="kpi-add-to-cart" style="font-size:28px; font-weight: 600; color:#f59e0b;">—</div>
                    <div id="kpi-cart-rate" style="font-size:11px; color:#64748b; margin-top:4px;">Tasa de conversión: —%</div>
                </div>

                <div class="koux-stat-card" style="background:#1f2937; border:1px solid #374151; border-radius:8px; padding:18px;">
                    <div style="font-size:11px; font-weight:700; color:#94a3b8; text-transform:uppercase; margin-bottom:6px; display:flex; justify-content:space-between;">
                        <span>💳 Checkouts Iniciados</span>
                        <span style="color:#a855f7;">●</span>
                    </div>
                    <div id="kpi-checkouts" style="font-size:28px; font-weight: 600; color:#a855f7;">—</div>
                    <div style="font-size:11px; color:#64748b; margin-top:4px;">Intenciones de compra</div>
                </div>

                <div class="koux-stat-card" style="background:#1f2937; border:1px solid #374151; border-radius:8px; padding:18px;">
                    <div style="font-size:11px; font-weight:700; color:#94a3b8; text-transform:uppercase; margin-bottom:6px; display:flex; justify-content:space-between;">
                        <span>⏱Tiempo en Ficha</span>
                        <span style="color:#10b981;">●</span>
                    </div>
                    <div id="kpi-avg-time" style="font-size:28px; font-weight: 600; color:#10b981;">—</div>
                    <div style="font-size:11px; color:#64748b; margin-top:4px;">Promedio mirando fotos/talles</div>
                </div>

                <div class="koux-stat-card" style="background:#1f2937; border:1px solid #374151; border-radius:8px; padding:18px;">
                    <div style="font-size:11px; font-weight:700; color:#94a3b8; text-transform:uppercase; margin-bottom:6px; display:flex; justify-content:space-between;">
                        <span>Pedidos / Ventas</span>
                        <span style="color:#ec4899;">●</span>
                    </div>
                    <div id="kpi-purchases" style="font-size:28px; font-weight: 600; color:#ec4899;">—</div>
                    <div id="kpi-revenue" style="font-size:11px; color:#64748b; margin-top:4px;">Facturación: $0</div>
                </div>
            </div>

            <!-- Gráfico de Tendencia & Desglose de Dispositivos -->
            <div style="display:grid; grid-template-columns:2fr 1fr; gap:20px; margin-bottom:24px;">
                <!-- Gráfico de Actividad Diaria -->
                <div style="background:#1f2937; border:1px solid #374151; border-radius:8px; padding:20px;">
                    <div style="font-size:14px; font-weight:700; color:#ffffff; margin-bottom:14px; display:flex; justify-content:space-between; align-items:center;">
                        <span>📈 Evolución de Visitas y Vistas de Productos</span>
                        <span style="font-size:11px; color:#64748b;">(Sesiones vs Camperas Vistas)</span>
                    </div>
                    <div style="position:relative; height:240px;">
                        <canvas id="koux-trend-chart"></canvas>
                    </div>
                </div>

                <!-- Gráfico de Dispositivos & SO -->
                <div style="background:#1f2937; border:1px solid #374151; border-radius:8px; padding:20px;">
                    <div style="font-size:14px; font-weight:700; color:#ffffff; margin-bottom:14px;">
                        📱 Móvil vs Desktop & SO
                    </div>
                    <div style="position:relative; height:160px; margin-bottom:12px;">
                        <canvas id="koux-device-chart"></canvas>
                    </div>
                    <div id="koux-os-breakdown" style="display:flex; flex-wrap:wrap; gap:8px; justify-content:center;">
                        <!-- Inyectado vía JS -->
                    </div>
                </div>
            </div>

            <!-- Ranking de Camperas Más Vistas & Fuentes de Tráfico -->
            <div style="display:grid; grid-template-columns:1.5fr 1fr; gap:20px; margin-bottom:24px;">
                <!-- Ranking de Camperas -->
                <div style="background:#1f2937; border:1px solid #374151; border-radius:8px; padding:20px;">
                    <div style="font-size:14px; font-weight:700; color:#ffffff; margin-bottom:14px; display:flex; justify-content:space-between; align-items:center;">
                        <span>🧥 Camperas con Mayor Interés</span>
                        <span style="font-size:11px; background:#374151; color:#93c5fd; border:1px solid #4b5563; padding:2px 8px; border-radius:4px; font-weight:700;">Top 15</span>
                    </div>
                    <div style="overflow-x:auto;">
                        <table style="width:100%; border-collapse:collapse; font-size:12px; text-align:left;">
                            <thead>
                                <tr style="border-bottom:1px solid #374151; color:#94a3b8;">
                                    <th style="padding:8px 6px;">Producto</th>
                                    <th style="padding:8px 6px; text-align:center;">Vistas</th>
                                    <th style="padding:8px 6px; text-align:center;">Tiempo Medio</th>
                                    <th style="padding:8px 6px; text-align:center;">Al Carrito</th>
                                    <th style="padding:8px 6px; text-align:right;">Conversión</th>
                                </tr>
                            </thead>
                            <tbody id="koux-top-products-tbody">
                                <tr><td colspan="5" style="padding:16px; text-align:center; color:#64748b;">Cargando datos...</td></tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Fuentes de Tráfico & UTMs -->
                <div style="background:#1f2937; border:1px solid #374151; border-radius:8px; padding:20px;">
                    <div style="font-size:14px; font-weight:700; color:#ffffff; margin-bottom:14px;">
                        🎯 Fuentes de Tráfico & Campañas
                    </div>
                    <div style="overflow-x:auto;">
                        <table style="width:100%; border-collapse:collapse; font-size:12px; text-align:left;">
                            <thead>
                                <tr style="border-bottom:1px solid #374151; color:#94a3b8;">
                                    <th style="padding:8px 6px;">Origen / Campaña</th>
                                    <th style="padding:8px 6px; text-align:center;">Sesiones</th>
                                    <th style="padding:8px 6px; text-align:right;">Carritos</th>
                                </tr>
                            </thead>
                            <tbody id="koux-sources-tbody">
                                <tr><td colspan="3" style="padding:16px; text-align:center; color:#64748b;">Cargando fuentes...</td></tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- Geolocalización & Explorador de Sesiones -->
            <div style="display:grid; grid-template-columns:1fr 2fr; gap:20px; margin-bottom:30px;">
                <!-- Geolocalización -->
                <div style="background:#1f2937; border:1px solid #374151; border-radius:8px; padding:20px;">
                    <div style="font-size:14px; font-weight:700; color:#ffffff; margin-bottom:14px;">
                        📍 Ciudades y Zonas Top
                    </div>
                    <div id="koux-cities-list">
                        <!-- Inyectado vía JS -->
                    </div>
                </div>

                <!-- Explorador de Sesiones en Vivo -->
                <div style="background:#1f2937; border:1px solid #374151; border-radius:8px; padding:20px;">
                    <div style="font-size:14px; font-weight:700; color:#ffffff; margin-bottom:14px; display:flex; justify-content:space-between;">
                        <span>⏱Sesiones Recientes en Vivo</span>
                        <span style="font-size:11px; color:#64748b;">Últimas 25 visitas</span>
                    </div>
                    <div style="overflow-x:auto; max-height:280px;">
                        <table style="width:100%; border-collapse:collapse; font-size:11px; text-align:left;">
                            <thead>
                                <tr style="border-bottom:1px solid #374151; color:#94a3b8;">
                                    <th style="padding:6px;">Hora</th>
                                    <th style="padding:6px;">Ubicación</th>
                                    <th style="padding:6px;">Dispositivo</th>
                                    <th style="padding:6px;">Origen</th>
                                    <th style="padding:6px; text-align:center;">Camperas Vistas</th>
                                    <th style="padding:6px; text-align:center;">Carrito</th>
                                </tr>
                            </thead>
                            <tbody id="koux-recent-sessions-tbody">
                                <tr><td colspan="6" style="padding:16px; text-align:center; color:#64748b;">Cargando sesiones...</td></tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- Configuración e Integraciones Externas -->
            <div style="background:#1f2937; border:1px solid #374151; border-radius:8px; padding:24px; margin-top:30px;">
                <h3 style="color:#ffffff; font-size:16px; margin:0 0 16px 0; font-weight:700; display:flex; align-items:center; gap:8px;">
                    <span></span> Configuración de Telemetría & Conexión con Plataformas Externas
                </h3>

                <form method="post" action="">
                    <?php wp_nonce_field('koux_analytics_settings_nonce'); ?>
                    
                    <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(280px, 1fr)); gap:20px; margin-bottom:20px;">
                        <div>
                            <label style="color:#cbd5e1; font-weight:700; font-size:12px; display:block; margin-bottom:6px;">Google Analytics 4 (Measurement ID)</label>
                            <input type="text" name="prontera_analytics[ga4_id]" value="<?php echo esc_attr($opts['ga4_id']); ?>" placeholder="ej: G-XXXXXXXXXX" style="width:100%; background:#111827; color:#fff; border:1px solid #374151; border-radius:6px; padding:8px 12px; font-size:13px;">
                            <span style="color:#64748b; font-size:11px;">Envía eventos automáticamente al dataLayer de Google.</span>
                        </div>

                        <div>
                            <label style="color:#cbd5e1; font-weight:700; font-size:12px; display:block; margin-bottom:6px;">Meta Pixel ID (Instagram & Facebook)</label>
                            <input type="text" name="prontera_analytics[meta_pixel_id]" value="<?php echo esc_attr($opts['meta_pixel_id']); ?>" placeholder="ej: 123456789012345" style="width:100%; background:#111827; color:#fff; border:1px solid #374151; border-radius:6px; padding:8px 12px; font-size:13px;">
                            <span style="color:#64748b; font-size:11px;">Dispara ViewContent, AddToCart e InitiateCheckout.</span>
                        </div>

                        <div>
                            <label style="color:#cbd5e1; font-weight:700; font-size:12px; display:block; margin-bottom:6px;">Microsoft Clarity ID (Heatmaps & Videos)</label>
                            <input type="text" name="prontera_analytics[clarity_id]" value="<?php echo esc_attr($opts['clarity_id']); ?>" placeholder="ej: abcdefgh12" style="width:100%; background:#111827; color:#fff; border:1px solid #374151; border-radius:6px; padding:8px 12px; font-size:13px;">
                            <span style="color:#64748b; font-size:11px;">Graba pantallas y mapas de calor 100% gratis.</span>
                        </div>

                        <div>
                            <label style="color:#cbd5e1; font-weight:700; font-size:12px; display:block; margin-bottom:6px;">Retención de Datos en BD</label>
                            <select name="prontera_analytics[retention_days]" style="width:100%; background:#111827; color:#fff; border:1px solid #374151; border-radius:6px; padding:8px 12px; font-size:13px;">
                                <option value="30" <?php selected($opts['retention_days'], 30); ?>>30 Días</option>
                                <option value="90" <?php selected($opts['retention_days'], 90); ?>>90 Días (Recomendado)</option>
                                <option value="180" <?php selected($opts['retention_days'], 180); ?>>180 Días (6 Meses)</option>
                                <option value="365" <?php selected($opts['retention_days'], 365); ?>>365 Días (1 Año)</option>
                            </select>
                            <span style="color:#64748b; font-size:11px;">Los registros más antiguos se purgan automáticamente.</span>
                        </div>
                    </div>

                    <div style="display:flex; gap:20px; align-items:center; flex-wrap:wrap; margin-bottom:20px;">
                        <label style="display:flex; align-items:center; gap:8px; color:#cbd5e1; font-size:12px; font-weight:700; cursor:pointer;">
                            <input type="checkbox" name="prontera_analytics[enabled]" value="1" <?php checked($opts['enabled']); ?>>
                            Activar telemetría nativa de Prontera SPA
                        </label>

                        <label style="display:flex; align-items:center; gap:8px; color:#cbd5e1; font-size:12px; font-weight:700; cursor:pointer;">
                            <input type="checkbox" name="prontera_analytics[geoip_enabled]" value="1" <?php checked($opts['geoip_enabled']); ?>>
                            Activar resolución geográfica de Ciudad/Provincia por IP
                        </label>

                        <label style="display:flex; align-items:center; gap:8px; color:#cbd5e1; font-size:12px; font-weight:700; cursor:pointer;">
                            <input type="checkbox" name="prontera_analytics[track_admin]" value="1" <?php checked($opts['track_admin']); ?>>
                            Registrar también visitas de usuarios administradores
                        </label>
                    </div>

                    <div style="display:flex; justify-content:space-between; align-items:center;">
                        <button type="submit" name="koux_save_analytics_settings" value="1" style="background:#2563eb; color:#ffffff; border:1px solid #1d4ed8; padding:8px 20px; border-radius:6px; font-size:13px; font-weight:600; cursor:pointer;">
                            Guardar Configuración de Analytics
                        </button>

                        <button type="button" onclick="kouxClearAnalyticsData()" style="background:#374151; color:#f87171; border:1px solid #ef4444; padding:8px 16px; border-radius:6px; font-size:12px; font-weight:600; cursor:pointer;">
                            🗑Purgar Datos Antiguos
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Carga de Chart.js para renderizado de gráficos -->
        <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>

        <script>
        (function() {
            var currentRange = '30d';
            var trendChart = null;
            var deviceChart = null;

            function formatDuration(ms) {
                if (!ms || ms <= 0) return '0s';
                var sec = Math.round(ms / 1000);
                if (sec < 60) return sec + 's';
                var min = Math.floor(sec / 60);
                var remSec = sec % 60;
                return min + 'm ' + remSec + 's';
            }

            function loadStats(range) {
                currentRange = range;
                var xhr = new XMLHttpRequest();
                xhr.open('GET', '<?php echo admin_url('admin-ajax.php?action=koux_spa_get_stats&range='); ?>' + range, true);
                xhr.onload = function() {
                    if (xhr.status >= 200 && xhr.status < 400) {
                        try {
                            var resp = JSON.parse(xhr.responseText);
                            if (resp.success && resp.data) {
                                renderStats(resp.data);
                            }
                        } catch(e) {
                            console.error('Error parseando stats:', e);
                        }
                    }
                };
                xhr.send();
            }

            function renderStats(data) {
                // 1. KPIs
                var kpi = data.kpi || {};
                var sessions = parseInt(kpi.total_sessions || '0', 10);
                var pViews = parseInt(kpi.total_product_views || '0', 10);
                var carts = parseInt(kpi.total_add_to_cart || '0', 10);
                var checkouts = parseInt(kpi.total_checkouts || '0', 10);
                var purchases = parseInt(kpi.total_purchases || '0', 10);
                var revenue = parseFloat(kpi.total_revenue_ars || '0');
                var avgDuration = parseFloat(kpi.avg_product_duration_ms || '0');

                document.getElementById('kpi-sessions').textContent = sessions.toLocaleString();
                document.getElementById('kpi-product-views').textContent = pViews.toLocaleString();
                document.getElementById('kpi-add-to-cart').textContent = carts.toLocaleString();
                document.getElementById('kpi-checkouts').textContent = checkouts.toLocaleString();
                document.getElementById('kpi-avg-time').textContent = formatDuration(avgDuration);
                if (document.getElementById('kpi-purchases')) {
                    document.getElementById('kpi-purchases').textContent = purchases.toLocaleString();
                }
                if (document.getElementById('kpi-revenue')) {
                    document.getElementById('kpi-revenue').textContent = 'Facturación: $' + revenue.toLocaleString();
                }

                var rate = sessions > 0 ? ((carts / sessions) * 100).toFixed(1) : '0';
                document.getElementById('kpi-cart-rate').textContent = 'Tasa de conversión: ' + rate + '%';

                // 2. Gráfico de Tendencia
                var trend = data.trend || [];
                var labels = [];
                var sessData = [];
                var viewsData = [];
                trend.forEach(function(item) {
                    labels.push(item.date_val ? item.date_val.substring(5) : '');
                    sessData.push(parseInt(item.sessions || '0', 10));
                    viewsData.push(parseInt(item.product_views || '0', 10));
                });

                var ctxTrend = document.getElementById('koux-trend-chart').getContext('2d');
                if (trendChart) trendChart.destroy();
                trendChart = new Chart(ctxTrend, {
                    type: 'line',
                    data: {
                        labels: labels,
                        datasets: [
                            {
                                label: 'Sesiones Únicas',
                                data: sessData,
                                borderColor: '#2563eb',
                                backgroundColor: 'rgba(37, 99, 235, 0.1)',
                                tension: 0.3,
                                fill: true,
                                pointRadius: 3
                            },
                            {
                                label: 'Vistas de Camperas',
                                data: viewsData,
                                borderColor: '#38bdf8',
                                backgroundColor: 'rgba(56, 189, 248, 0.05)',
                                tension: 0.3,
                                fill: true,
                                pointRadius: 3
                            }
                        ]
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        plugins: {
                            legend: { labels: { color: '#94a3b8', font: { size: 11 } } }
                        },
                        scales: {
                            x: { grid: { color: 'rgba(255,255,255,0.05)' }, ticks: { color: '#64748b' } },
                            y: { grid: { color: 'rgba(255,255,255,0.05)' }, ticks: { color: '#64748b', precision: 0 } }
                        }
                    }
                });

                // 3. Gráfico de Dispositivos
                var devices = data.devices || [];
                var devLabels = [];
                var devCounts = [];
                devices.forEach(function(d) {
                    devLabels.push(d.device === 'mobile' ? 'Móvil' : (d.device === 'desktop' ? 'Desktop' : 'Tablet'));
                    devCounts.push(parseInt(d.count || '0', 10));
                });
                if (devLabels.length === 0) {
                    devLabels = ['Sin datos'];
                    devCounts = [1];
                }

                var ctxDev = document.getElementById('koux-device-chart').getContext('2d');
                if (deviceChart) deviceChart.destroy();
                deviceChart = new Chart(ctxDev, {
                    type: 'doughnut',
                    data: {
                        labels: devLabels,
                        datasets: [{
                            data: devCounts,
                            backgroundColor: ['#2563eb', '#38bdf8', '#818cf8'],
                            borderColor: '#1f2937',
                            borderWidth: 2
                        }]
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        plugins: {
                            legend: { position: 'bottom', labels: { color: '#94a3b8', font: { size: 11 } } }
                        }
                    }
                });

                // Desglose de SO
                var osList = data.os_list || [];
                var osContainer = document.getElementById('koux-os-breakdown');
                osContainer.innerHTML = '';
                osList.forEach(function(o) {
                    var span = document.createElement('span');
                    span.style.cssText = 'background:#374151; color:#d1d5db; padding:3px 8px; border-radius:4px; font-size:10px; font-weight:600;';
                    span.textContent = o.os + ': ' + o.count;
                    osContainer.appendChild(span);
                });

                // 4. Ranking de Camperas
                var products = data.top_products || [];
                var pTbody = document.getElementById('koux-top-products-tbody');
                pTbody.innerHTML = '';
                if (products.length === 0) {
                    pTbody.innerHTML = '<tr><td colspan="5" style="padding:16px; text-align:center; color:#64748b;">Aún no hay visitas a camperas registradas.</td></tr>';
                } else {
                    products.forEach(function(p) {
                        var tr = document.createElement('tr');
                        tr.style.borderBottom = '1px solid #374151';
                        var pViewsNum = parseInt(p.views || '0', 10);
                        var pCartsNum = parseInt(p.carts || '0', 10);
                        var convRate = pViewsNum > 0 ? ((pCartsNum / pViewsNum) * 100).toFixed(1) : '0';

                        tr.innerHTML = '<td style="padding:10px 6px; font-weight:700; color:#f8fafc;">' + (p.name || 'Producto #' + p.product_id) + '<div style="font-size:10px; color:#64748b; font-weight:normal;">' + (p.category || 'Sin categoría') + '</div></td>' +
                            '<td style="padding:10px 6px; text-align:center; color:#38bdf8; font-weight:700;">' + pViewsNum + '</td>' +
                            '<td style="padding:10px 6px; text-align:center; color:#10b981;">' + formatDuration(parseFloat(p.avg_duration_ms || '0')) + '</td>' +
                            '<td style="padding:10px 6px; text-align:center; color:#f59e0b; font-weight:700;">' + pCartsNum + '</td>' +
                            '<td style="padding:10px 6px; text-align:right; font-weight: 600; color:' + (parseFloat(convRate) > 10 ? '#38bdf8' : '#cbd5e1') + ';">' + convRate + '%</td>';
                        pTbody.appendChild(tr);
                    });
                }

                // 5. Fuentes de Tráfico
                var sources = data.sources || [];
                var sTbody = document.getElementById('koux-sources-tbody');
                sTbody.innerHTML = '';
                if (sources.length === 0) {
                    sTbody.innerHTML = '<tr><td colspan="3" style="padding:16px; text-align:center; color:#64748b;">Sin fuentes registradas aún.</td></tr>';
                } else {
                    sources.forEach(function(s) {
                        var tr = document.createElement('tr');
                        tr.style.borderBottom = '1px solid #374151';
                        tr.innerHTML = '<td style="padding:8px 6px; font-weight:700; color:#f8fafc;">' + s.source + (s.campaign && s.campaign !== '—' ? '<div style="font-size:10px; color:#38bdf8;">' + s.campaign + '</div>' : '') + '</td>' +
                            '<td style="padding:8px 6px; text-align:center; color:#38bdf8;">' + s.sessions + '</td>' +
                            '<td style="padding:8px 6px; text-align:right; color:#f59e0b; font-weight:700;">' + s.carts + '</td>';
                        sTbody.appendChild(tr);
                    });
                }

                // 6. Ciudades Top
                var cities = data.cities || [];
                var cList = document.getElementById('koux-cities-list');
                cList.innerHTML = '';
                if (cities.length === 0) {
                    cList.innerHTML = '<div style="color:#64748b; font-size:12px; padding:10px 0;">Esperando datos de geolocalización...</div>';
                } else {
                    cities.forEach(function(c) {
                        var row = document.createElement('div');
                        row.style.cssText = 'display:flex; justify-content:space-between; padding:8px 0; border-bottom:1px solid #374151; font-size:12px;';
                        row.innerHTML = '<span style="color:#cbd5e1; font-weight:600;">' + c.location + '</span><span style="color:#38bdf8; font-weight:700;">' + c.sessions + ' sesiones</span>';
                        cList.appendChild(row);
                    });
                }

                // 7. Sesiones Recientes
                var sessionsList = data.recent_sessions || [];
                var sessTbody = document.getElementById('koux-recent-sessions-tbody');
                sessTbody.innerHTML = '';
                if (sessionsList.length === 0) {
                    sessTbody.innerHTML = '<tr><td colspan="6" style="padding:16px; text-align:center; color:#64748b;">No hay sesiones recientes.</td></tr>';
                } else {
                    sessionsList.forEach(function(sess) {
                        var tr = document.createElement('tr');
                        tr.style.borderBottom = '1px solid #374151';
                        var timeStr = sess.last_seen ? sess.last_seen.substring(11, 16) : '';
                        tr.innerHTML = '<td style="padding:6px; color:#94a3b8;">' + timeStr + '</td>' +
                            '<td style="padding:6px; color:#cbd5e1; font-weight:600;">' + (sess.city || 'Desconocido') + '</td>' +
                            '<td style="padding:6px; color:#38bdf8;">' + (sess.device_type === 'mobile' ? '📱 ' : '💻 ') + (sess.os_name || '') + '</td>' +
                            '<td style="padding:6px; color:#a855f7;">' + (sess.utm_source || 'Directo') + '</td>' +
                            '<td style="padding:6px; text-align:center; color:#38bdf8; font-weight:700;">' + sess.products_viewed + '</td>' +
                            '<td style="padding:6px; text-align:center; font-weight: 600; color:' + (parseInt(sess.carts || '0', 10) > 0 ? '#f59e0b' : '#64748b') + ';">' + (parseInt(sess.carts || '0', 10) > 0 ? '✅ Sí' : '—') + '</td>';
                        sessTbody.appendChild(tr);
                    });
                }
            }

            // Bind Botones de Rango de Fecha
            document.querySelectorAll('.koux-range-btn').forEach(function(btn) {
                btn.addEventListener('click', function() {
                    document.querySelectorAll('.koux-range-btn').forEach(function(b) {
                        b.classList.remove('active');
                        b.style.background = 'transparent';
                        b.style.color = '#94a3b8';
                    });
                    this.classList.add('active');
                    this.style.background = '#2563eb';
                    this.style.color = '#ffffff';
                    loadStats(this.getAttribute('data-range'));
                });
            });

            // Carga inicial
            loadStats('30d');

            // Función de purga de datos
            window.kouxClearAnalyticsData = function() {
                if (!confirm('¿Estás seguro de que deseas purgar los datos antiguos de telemetría? Esta acción no se puede deshacer.')) {
                    return;
                }
                var xhr = new XMLHttpRequest();
                xhr.open('POST', '<?php echo admin_url('admin-ajax.php'); ?>', true);
                xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
                xhr.onload = function() {
                    alert('Purga completada.');
                    loadStats(currentRange);
                };
                xhr.send('action=koux_spa_clear_data&clear_type=days&days=90&_wpnonce=<?php echo wp_create_nonce('koux_spa_clear_nonce'); ?>');
            };
        })();
        </script>
        <?php
    }
}
