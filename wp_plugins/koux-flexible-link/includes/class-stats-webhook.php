<?php
/**
 * Koux Stats Webhook — Monthly statistics aggregation & Django sync.
 *
 * Computes:
 *   - Monthly fixed costs (service bills)
 *   - Upcoming expense projections
 *   - Insumo price variations (current vs. previous)
 *   - kWh consumption history
 *
 * Sends via REST POST to Django endpoint with HMAC-SHA256 auth.
 *
 * @package KouxFlexible_WC_Integration
 */

if (!defined('ABSPATH')) {
    exit;
}

class Koux_Stats_Webhook {

    /**
     * Calculate and send monthly statistics to Django.
     *
     * @return array|WP_Error
     */
    public function calculate_and_send() {
        $periodo = date('Y-m');
        $stats = $this->calculate_stats($periodo);

        // Write to local koux_monthly_stats table
        $this->write_local_stats($periodo, $stats);

        // Send to Django
        return $this->send_to_django($stats);
    }

    /**
     * Calculate all statistics for a given period.
     *
     * @param string $periodo  YYYY-MM
     * @return array
     */
    private function calculate_stats($periodo) {
        return [
            'periodo'       => $periodo,
            'generated_at'  => current_time('mysql'),
            'costos_fijos'  => $this->calculate_fixed_costs($periodo),
            'proximos_vencimientos' => $this->calculate_upcoming(),
            'variacion_precios_insumos' => $this->calculate_insumo_variations(),
            'registro_kwh'  => $this->get_kwh_history(),
        ];
    }

    /**
     * Calculate fixed costs for a given period from Django MySQL.
     *
     * @param string $periodo
     * @return array
     */
    private function calculate_fixed_costs($periodo) {
        $mysqli = $this->get_db();
        if (!$mysqli) {
            return ['total' => 0, 'detalle' => []];
        }

        $year = substr($periodo, 0, 4);
        $month = substr($periodo, 5, 2);
        $start_date = "{$year}-{$month}-01";
        $end_date = date('Y-m-t', strtotime($start_date));

        // Query comprobantecompra for the period
        $sql = "SELECT id, razon_social_emisor, total, fecha_emision, percepciones_iibb
                FROM fiscal_comprobantecompra
                WHERE fecha_emision >= ? AND fecha_emision <= ?
                ORDER BY fecha_emision ASC";

        $stmt = $mysqli->prepare($sql);
        if (!$stmt) {
            return ['total' => 0, 'detalle' => []];
        }

        $stmt->bind_param('ss', $start_date, $end_date);
        $stmt->execute();
        $result = $stmt->get_result();

        $total = 0;
        $detalle = [];

        while ($row = $result->fetch_assoc()) {
            $amount = floatval($row['total']);
            $total += $amount;
            $detalle[] = [
                'proveedor' => $row['razon_social_emisor'],
                'monto'     => $amount,
                'fecha'     => $row['fecha_emision'],
                'comprobante_id' => (int) $row['id'],
            ];
        }

        $stmt->close();

        return [
            'total'   => round($total, 2),
            'detalle' => $detalle,
        ];
    }

    /**
     * Calculate upcoming expenses within the next 30 days.
     * Queries WordPress CPT koux_payment for pending/overdue orders.
     *
     * @return array
     */
    private function calculate_upcoming() {
        $today = current_time('Y-m-d');
        $thirty_days = date('Y-m-d', strtotime('+30 days'));

        $posts = get_posts([
            'post_type'      => Koux_Payment_Manager::POST_TYPE,
            'posts_per_page' => -1,
            'meta_query'     => [
                'relation' => 'AND',
                [
                    'key'     => '_koux_payment_status',
                    'value'   => ['pending', 'overdue'],
                    'compare' => 'IN',
                ],
                [
                    'key'     => '_koux_payment_due_date',
                    'value'   => [$today, $thirty_days],
                    'compare' => 'BETWEEN',
                    'type'    => 'DATE',
                ],
            ],
        ]);

        $total_proyectado = 0;
        $items = [];

        foreach ($posts as $post) {
            $amount = floatval(get_post_meta($post->ID, '_koux_payment_amount', true));
            $due_date = get_post_meta($post->ID, '_koux_payment_due_date', true);
            $provider = get_post_meta($post->ID, '_koux_payment_provider', true);
            $status = get_post_meta($post->ID, '_koux_payment_status', true);

            $total_proyectado += $amount;
            $dias_restantes = $due_date ? (int) ((strtotime($due_date) - strtotime($today)) / 86400) : 0;

            $items[] = [
                'proveedor'      => $provider,
                'monto'          => $amount,
                'vencimiento'    => $due_date,
                'dias_restantes' => $dias_restantes,
                'estado'         => $status,
            ];
        }

        return [
            'total_proyectado' => round($total_proyectado, 2),
            'items'            => $items,
        ];
    }

    /**
     * Calculate insumo price variations from Django MySQL.
     *
     * @return array
     */
    private function calculate_insumo_variations() {
        $mysqli = $this->get_db();
        if (!$mysqli) {
            return ['total_insumos_actualizados' => 0, 'detalle' => []];
        }

        // Get current prices
        $current = $mysqli->query(
            "SELECT id, nombre, costo_unitario, moneda
             FROM produccion_insumo
             WHERE is_deleted = 0
             ORDER BY nombre"
        );

        if (!$current) {
            return ['total_insumos_actualizados' => 0, 'detalle' => []];
        }

        $detalle = [];
        $total_variacion = 0;
        $count = 0;

        while ($row = $current->fetch_assoc()) {
            $insumo_id = (int) $row['id'];
            $costo_actual = floatval($row['costo_unitario']);

            // Get previous cost from historialprecioinsumo
            $stmt = $mysqli->prepare(
                "SELECT costo_unitario, fecha
                 FROM produccion_historialprecioinsumo
                 WHERE insumo_id = ? AND costo_unitario != ?
                 ORDER BY fecha DESC
                 LIMIT 1"
            );
            if ($stmt) {
                $stmt->bind_param('id', $insumo_id, $costo_actual);
                $stmt->execute();
                $hist_result = $stmt->get_result();
                $hist_row = $hist_result->fetch_assoc();
                $stmt->close();

                if ($hist_row) {
                    $costo_anterior = floatval($hist_row['costo_unitario']);
                    $variacion = $costo_anterior > 0
                        ? round(($costo_actual - $costo_anterior) / $costo_anterior * 100, 2)
                        : 0;

                    $total_variacion += $variacion;
                    $count++;

                    $detalle[] = [
                        'insumo'               => $row['nombre'],
                        'costo_anterior'       => $costo_anterior,
                        'costo_actual'         => $costo_actual,
                        'variacion_porcentual' => $variacion,
                        'fecha_actualizacion'  => $hist_row['fecha'],
                    ];
                }
            }
        }

        return [
            'total_insumos_actualizados' => $count,
            'variacion_promedio'         => $count > 0 ? round($total_variacion / $count, 2) : 0,
            'detalle'                    => $detalle,
        ];
    }

    /**
     * Get kWh consumption history from Django MySQL.
     *
     * @return array
     */
    private function get_kwh_history() {
        $mysqli = $this->get_db();
        if (!$mysqli) {
            return [];
        }

        $result = $mysqli->query(
            "SELECT periodo, proveedor, consumo_kwh, costo_total, fecha_emision
             FROM koux_kwh_records
             ORDER BY periodo DESC
             LIMIT 12"
        );

        if (!$result) {
            return [];
        }

        $records = [];
        while ($row = $result->fetch_assoc()) {
            $records[] = [
                'periodo'    => $row['periodo'],
                'proveedor'  => $row['proveedor'],
                'consumo_kwh' => floatval($row['consumo_kwh']),
                'costo'      => floatval($row['costo_total']),
            ];
        }

        return $records;
    }

    /**
     * Write statistics to the local koux_monthly_stats table in Django MySQL.
     *
     * @param string $periodo
     * @param array  $stats
     */
    private function write_local_stats($periodo, $stats) {
        $mysqli = $this->get_db();
        if (!$mysqli) {
            return;
        }

        $total_kwh = 0;
        foreach ($stats['registro_kwh'] as $kwh) {
            if ($kwh['periodo'] === $periodo) {
                $total_kwh = $kwh['consumo_kwh'];
                break;
            }
        }

        $payload_json = json_encode($stats, JSON_UNESCAPED_UNICODE);

        $sql = "INSERT INTO koux_monthly_stats
                (periodo, costo_fijo_total, gasto_proyectado, insumos_actualizados,
                 variacion_precio_promedio, total_kwh, payload_json, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
                ON DUPLICATE KEY UPDATE
                    costo_fijo_total = VALUES(costo_fijo_total),
                    gasto_proyectado = VALUES(gasto_proyectado),
                    insumos_actualizados = VALUES(insumos_actualizados),
                    variacion_precio_promedio = VALUES(variacion_precio_promedio),
                    total_kwh = VALUES(total_kwh),
                    payload_json = VALUES(payload_json)";

        $stmt = $mysqli->prepare($sql);
        if ($stmt) {
            $costo_fijo = $stats['costos_fijos']['total'];
            $gasto_proy = $stats['proximos_vencimientos']['total_proyectado'];
            $insumos_up = $stats['variacion_precios_insumos']['total_insumos_actualizados'];
            $var_prom   = $stats['variacion_precios_insumos']['variacion_promedio'] ?? 0;

            $stmt->bind_param('sddidd',
                $periodo,
                $costo_fijo,
                $gasto_proy,
                $insumos_up,
                $var_prom,
                $total_kwh,
                $payload_json
            );
            $stmt->execute();
            $stmt->close();
        }
    }

    /**
     * Send statistics to Django via REST POST with HMAC auth.
     *
     * @param array $stats
     * @return array|WP_Error
     */
    private function send_to_django($stats) {
        $config = $this->get_webhook_config();
        if (!$config) {
            return new WP_Error('no_config', 'Webhook URL no configurada.');
        }

        $payload = json_encode($stats, JSON_UNESCAPED_UNICODE);
        $timestamp = time();
        $signature = hash_hmac('sha256', $timestamp . "\n" . $payload, $config['secret']);

        $response = wp_remote_post($config['url'], [
            'headers' => [
                'Content-Type'      => 'application/json',
                'X-Koux-ApiKey'     => $config['api_key'],
                'X-Koux-Timestamp'  => (string) $timestamp,
                'X-Koux-Signature'  => $signature,
            ],
            'body'    => $payload,
            'timeout' => 25,
        ]);

        if (is_wp_error($response)) {
            error_log('KouX Stats Webhook: Error de conexión: ' . $response->get_error_message());
            return $response;
        }

        $status = wp_remote_retrieve_response_code($response);
        if ($status < 200 || $status >= 300) {
            $body = wp_remote_retrieve_body($response);
            $error = new WP_Error('http_error', "HTTP {$status}: " . mb_substr($body, 0, 200));
            error_log('KouX Stats Webhook: ' . $error->get_error_message());
            return $error;
        }

        return [
            'ok'     => true,
            'status' => $status,
        ];
    }

    /**
     * Get webhook configuration from plugin options.
     *
     * @return array|null  ['url', 'api_key', 'secret']
     */
    private function get_webhook_config() {
        if (!class_exists('KouxFlexible_WC_Integration')) {
            return null;
        }

        $opts = get_option('koux_wc_sync_options', []);

        $url = $opts['stats_webhook_url'] ?? '';
        $api_key = $opts['stats_webhook_api_key'] ?? '';
        $secret = $opts['stats_webhook_api_secret'] ?? '';

        if (empty($url)) {
            return null;
        }

        // Fallback to main API credentials if webhook-specific ones aren't set
        if (empty($api_key)) {
            $api_key = $opts['api_key'] ?? '';
        }
        if (empty($secret)) {
            $secret = $opts['api_secret'] ?? '';
        }

        if (empty($api_key) || empty($secret)) {
            return null;
        }

        return [
            'url'      => $url,
            'api_key'  => $api_key,
            'secret'   => $secret,
        ];
    }

    /**
     * Get the existing MySQL connection from the main plugin.
     *
     * @return mysqli|null
     */
    private function get_db() {
        if (!method_exists('KouxFlexible_WC_Integration', 'get_db_connection')) {
            return null;
        }
        return KouxFlexible_WC_Integration::get_db_connection();
    }
}
