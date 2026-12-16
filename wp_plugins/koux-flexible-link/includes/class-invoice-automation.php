<?php
/**
 * Koux Invoice Automation — Main Orchestrator
 *
 * Handles WP-Cron hooks and coordinates the invoice processing pipeline:
 *   1. Connect to IMAP accounts
 *   2. Download PDF attachments
 *   3. Extract text from PDFs locally
 *   4. Send text to DeepSeek API for structured data
 *   5. Apply business rules (service vs. supplier)
 *   6. Write directly to Django MySQL
 *   7. Create payment orders
 *
 * @package KouxFlexible_WC_Integration
 */

if (!defined('ABSPATH')) {
    exit;
}

class Koux_Invoice_Automation {

    /**
     * Register all hooks for the invoice automation module.
     * Called from the main plugin's init().
     */
    public static function init() {
        // ── WP-Cron schedules ──
        add_filter('cron_schedules', [__CLASS__, 'add_cron_schedules']);

        // ── Cron actions ──
        add_action('koux_invoice_cron', [__CLASS__, 'scan_and_process']);
        add_action('koux_stats_cron', [__CLASS__, 'send_stats']);

        // ── Activation / deactivation (table creation) ──
        register_activation_hook(__FILE__, [__CLASS__, 'plugin_activate']);
        register_deactivation_hook(__FILE__, [__CLASS__, 'plugin_deactivate']);
    }

    /**
     * Activation: create WordPress custom tables, schedule cron events.
     */
    public static function plugin_activate() {
        self::create_tables();
        self::schedule_cron();
    }

    /**
     * Deactivation: unschedule our cron events.
     */
    public static function plugin_deactivate() {
        $ts = wp_next_scheduled('koux_invoice_cron');
        if ($ts) {
            wp_unschedule_event($ts, 'koux_invoice_cron');
        }
        $ts2 = wp_next_scheduled('koux_stats_cron');
        if ($ts2) {
            wp_unschedule_event($ts2, 'koux_stats_cron');
        }
    }

    /**
     * Create WordPress custom tables for the invoice module.
     */
    public static function create_tables() {
        global $wpdb;
        $charset = $wpdb->get_charset_collate();

        // ── IMAP accounts ──
        $table_imap = $wpdb->prefix . 'koux_imap_accounts';
        $sql_imap = "CREATE TABLE IF NOT EXISTS {$table_imap} (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(100) NOT NULL,
            host VARCHAR(200) NOT NULL,
            port INT NOT NULL DEFAULT 993,
            flags VARCHAR(100) NOT NULL DEFAULT '/imap/ssl/novalidate-cert',
            username VARCHAR(200) NOT NULL,
            password_encrypted VARCHAR(500) NOT NULL,
            folder VARCHAR(100) NOT NULL DEFAULT 'INBOX',
            processed_folder VARCHAR(100) DEFAULT NULL,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            process_from_date DATE DEFAULT NULL,
            last_connected_at DATETIME DEFAULT NULL,
            last_error VARCHAR(500) DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP
        ) {$charset};";

        // ── Email automation rules ──
        $table_rules = $wpdb->prefix . 'koux_email_rules';
        $sql_rules = "CREATE TABLE IF NOT EXISTS {$table_rules} (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            rule_name VARCHAR(100) NOT NULL,
            email_domain VARCHAR(200) NOT NULL,
            subject_match VARCHAR(255) DEFAULT NULL,
            invoice_type VARCHAR(20) NOT NULL DEFAULT 'auto' COMMENT 'service|supplier|auto',
            service_type VARCHAR(50) DEFAULT NULL COMMENT 'luz|internet|gas|agua|alquiler|otro',
            is_recurring TINYINT(1) NOT NULL DEFAULT 1,
            action_on_process VARCHAR(20) NOT NULL DEFAULT 'register' COMMENT 'register|register_and_pay',
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            priority INT NOT NULL DEFAULT 10,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_domain (email_domain),
            KEY idx_active_priority (is_active, priority)
        ) {$charset};";

        // ── Invoice processing queue ──
        $table_queue = $wpdb->prefix . 'koux_invoice_queue';
        $sql_queue = "CREATE TABLE IF NOT EXISTS {$table_queue} (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            imap_account_id BIGINT UNSIGNED DEFAULT NULL,
            email_from VARCHAR(200) NOT NULL,
            email_subject VARCHAR(500) NOT NULL,
            email_date DATETIME NOT NULL,
            attachment_filename VARCHAR(200) DEFAULT NULL,
            raw_text LONGTEXT DEFAULT NULL COMMENT 'Texto extraído del PDF',
            deepseek_response LONGTEXT DEFAULT NULL COMMENT 'JSON de DeepSeek',
            matched_rule_id BIGINT UNSIGNED DEFAULT NULL,
            invoice_type VARCHAR(20) DEFAULT NULL COMMENT 'service|supplier|unknown',
            status VARCHAR(20) NOT NULL DEFAULT 'pending' COMMENT 'pending|processing|done|error|skipped',
            error_message VARCHAR(500) DEFAULT NULL,
            django_comprobante_id BIGINT UNSIGNED DEFAULT NULL,
            payment_order_id BIGINT UNSIGNED DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            processed_at DATETIME DEFAULT NULL,
            KEY idx_status (status),
            KEY idx_created (created_at)
        ) {$charset};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql_imap);
        dbDelta($sql_rules);
        dbDelta($sql_queue);

        // ── Django MySQL tables (created on the remote Django DB) ──
        self::create_django_tables();
    }

    /**
     * Create tables in Django MySQL (via the existing db_connect()).
     */
    private static function create_django_tables() {
        // Only attempt if the main plugin has a DB connection
        if (!method_exists('KouxFlexible_WC_Integration', 'db_connect')) {
            return;
        }

        $kwh_sql = "CREATE TABLE IF NOT EXISTS koux_kwh_records (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            periodo VARCHAR(7) NOT NULL COMMENT 'YYYY-MM',
            proveedor VARCHAR(100) NOT NULL,
            consumo_kwh DECIMAL(10,2) NOT NULL,
            costo_total DECIMAL(12,2) NOT NULL,
            comprobante_compra_id BIGINT UNSIGNED NULL,
            fecha_emision DATE NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_periodo_proveedor (periodo, proveedor),
            KEY idx_periodo (periodo)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";

        $stats_sql = "CREATE TABLE IF NOT EXISTS koux_monthly_stats (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            periodo VARCHAR(7) NOT NULL COMMENT 'YYYY-MM',
            costo_fijo_total DECIMAL(12,2) NOT NULL DEFAULT 0,
            gasto_proyectado DECIMAL(12,2) NOT NULL DEFAULT 0,
            insumos_actualizados INT NOT NULL DEFAULT 0,
            variacion_precio_promedio DECIMAL(6,2) NOT NULL DEFAULT 0,
            total_kwh DECIMAL(10,2) NOT NULL DEFAULT 0,
            payload_json LONGTEXT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_periodo (periodo)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";

        // Execute via the main plugin's MySQL connection
        $mysqli = KouxFlexible_WC_Integration::get_db_connection();
        if ($mysqli) {
            @$mysqli->query($kwh_sql);
            @$mysqli->query($stats_sql);
        }
    }

    /**
     * Add custom WP-Cron schedules.
     */
    public static function add_cron_schedules($schedules) {
        $schedules['koux_invoice_every_15min'] = [
            'interval' => 900,
            'display'  => 'Cada 15 minutos (KouX Facturas)',
        ];
        $schedules['koux_stats_daily'] = [
            'interval' => 86400,
            'display'  => 'Cada 24 horas (KouX Estadísticas)',
        ];
        return $schedules;
    }

    /**
     * Schedule cron events if not already scheduled.
     */
    public static function schedule_cron() {
        if (!wp_next_scheduled('koux_invoice_cron')) {
            wp_schedule_event(time(), 'koux_invoice_every_15min', 'koux_invoice_cron');
        }
        if (!wp_next_scheduled('koux_stats_cron')) {
            wp_schedule_event(time(), 'koux_stats_daily', 'koux_stats_cron');
        }
    }

    /**
     * WP-Cron entry point: scan all active IMAP accounts and process invoices.
     */
    public static function scan_and_process() {
        $imap = new Koux_IMAP_Email();
        $extractor = new Koux_PDF_Extractor();
        $deepseek = new Koux_DeepSeek_API();
        $processor = new Koux_Invoice_Processor();
        $payment_manager = new Koux_Payment_Manager();

        $accounts = $imap->get_all_accounts();
        if (empty($accounts)) {
            return;
        }

        foreach ($accounts as $account) {
            try {
                $emails = $imap->process_account($account);
                if (empty($emails)) {
                    continue;
                }

                foreach ($emails as $email_data) {
                    self::process_single_email(
                        $email_data,
                        $account,
                        $extractor,
                        $deepseek,
                        $processor,
                        $payment_manager,
                        $imap
                    );
                }
            } catch (\Exception $e) {
                error_log('KouX Invoice: Error en cuenta ' . $account->name . ': ' . $e->getMessage());
                $imap->update_account_error($account->id, $e->getMessage());
            }
        }
    }

    /**
     * Process a single email with attachments.
     */
    private static function process_single_email($email_data, $account, $extractor, $deepseek, $processor, $payment_manager, $imap) {
        global $wpdb;
        $queue_table = $wpdb->prefix . 'koux_invoice_queue';

        if (empty($email_data['attachments'])) {
            $imap->mark_seen($email_data['msg_num']);
            return;
        }

        foreach ($email_data['attachments'] as $attachment) {
            // Insert queue record
            $wpdb->insert($queue_table, [
                'imap_account_id'    => $account->id,
                'email_from'         => $email_data['from']['email'],
                'email_subject'      => $email_data['subject'],
                'email_date'         => $email_data['date'],
                'attachment_filename' => $attachment['filename'],
                'status'             => 'processing',
                'matched_rule_id'    => $email_data['matched_rule']->id ?? null,
            ]);
            $queue_id = $wpdb->insert_id;

            try {
                // 1. Extract text from PDF locally
                $raw_text = $extractor->extract_text($attachment['tmp_path']);
                $wpdb->update($queue_table, ['raw_text' => $raw_text], ['id' => $queue_id]);

                // 2. Check if scanned (very little text)
                if ($extractor->is_scanned_pdf($raw_text, $attachment['tmp_path'])) {
                    $wpdb->update($queue_table, [
                        'status'         => 'skipped',
                        'error_message'  => 'PDF escaneado (sin texto extraíble). Requiere revisión manual.',
                    ], ['id' => $queue_id]);
                    continue;
                }

                // 3. Send to DeepSeek
                $deepseek_result = $deepseek->analyze_text($raw_text, $email_data['matched_rule']);
                $wpdb->update($queue_table, [
                    'deepseek_response' => json_encode($deepseek_result, JSON_UNESCAPED_UNICODE),
                    'invoice_type'      => $deepseek_result['tipo_documento'] ?? 'unknown',
                ], ['id' => $queue_id]);

                // 4. Apply business rules & write to Django MySQL
                $process_result = $processor->process($deepseek_result, $email_data['matched_rule']);

                // 5. Create payment order
                $payment_id = $payment_manager->create_from_invoice($deepseek_result, $process_result);

                // 6. Update queue as done
                $wpdb->update($queue_table, [
                    'status'                 => 'done',
                    'django_comprobante_id'  => $process_result['comprobante_id'] ?? null,
                    'payment_order_id'       => $payment_id,
                    'processed_at'           => current_time('mysql'),
                ], ['id' => $queue_id]);

            } catch (\Exception $e) {
                $wpdb->update($queue_table, [
                    'status'         => 'error',
                    'error_message'  => $e->getMessage(),
                ], ['id' => $queue_id]);
                error_log('KouX Invoice: Error procesando queue_id=' . $queue_id . ': ' . $e->getMessage());
            }

            // Mark email as seen and move to processed folder
            $imap->mark_seen($email_data['msg_num']);
            if (!empty($account->processed_folder)) {
                $imap->move_to_folder($email_data['msg_num'], $account->processed_folder);
            }

            // Clean up temp file
            if (!empty($attachment['tmp_path']) && file_exists($attachment['tmp_path'])) {
                wp_delete_file($attachment['tmp_path']);
            }
        }
    }

    /**
     * WP-Cron entry: calculate stats and send to Django.
     */
    public static function send_stats() {
        $webhook = new Koux_Stats_Webhook();
        $result = $webhook->calculate_and_send();
        if (is_wp_error($result)) {
            error_log('KouX Invoice Stats: ' . $result->get_error_message());
        }
    }
}
