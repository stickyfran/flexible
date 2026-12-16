<?php
/**
 * Koux Uruguay Module — Mobile-first inventory management for camperas.
 *
 * Completely local & independent (no Django dependency).
 * Uses its own MySQL tables, protected by PIN cookie.
 *
 * @package KouxFlexible_WC_Integration
 */

if (!defined('ABSPATH')) { exit; }

class Koux_Uruguay {

    const PIN = '2003';
    const COOKIE_NAME = 'koux_uruguay_pin';
    const COOKIE_DAYS = 30;
    const NONCE_ACTION = 'koux_uruguay';

    const MODELOS_TABLE = 'koux_uruguay_modelos';
    const MOVIMIENTOS_TABLE = 'koux_uruguay_movimientos';
    const SNAPSHOTS_TABLE = 'koux_uruguay_snapshots';

    // ────────────────────────────────────────────────────────────
    //  INIT
    // ────────────────────────────────────────────────────────────

    public static function init() {
        // AJAX endpoints (public — PIN check happens inside each handler)
        $actions = [
            'check_pin',
            'get_modelos',
            'save_modelo',
            'vender',
            'cambiar',
            'get_historial',
            'delete_modelo',
            'get_nombres',
            'update_notas',
            'marcar_franqueado',
            'cancelar_franqueado',
        ];
        foreach ($actions as $a) {
            $hook = 'wp_ajax_koux_uruguay_' . $a;
            add_action($hook, [__CLASS__, 'ajax_' . $a]);
            // Also public (for nopriv users)
            add_action('wp_ajax_nopriv_koux_uruguay_' . $a, [__CLASS__, 'ajax_' . $a]);
        }

        // Admin-only AJAX endpoints (snapshot management)
        $admin_actions = ['get_snapshots', 'get_snapshot_detail', 'rollback_to_snapshot'];
        foreach ($admin_actions as $a) {
            add_action('wp_ajax_koux_uruguay_' . $a, [__CLASS__, 'ajax_' . $a]);
        }
    }

    // ────────────────────────────────────────────────────────────
    //  TABLE CREATION (called from plugin_activate)
    // ────────────────────────────────────────────────────────────

    public static function create_tables() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $charset = $wpdb->get_charset_collate();

        // Modelos table
        $table_modelos = $wpdb->prefix . self::MODELOS_TABLE;
        $sql_modelos = "CREATE TABLE IF NOT EXISTS {$table_modelos} (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            nombre VARCHAR(100) NOT NULL,
            talle VARCHAR(10) NOT NULL,
            cantidad INT UNSIGNED NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_modelo_talle (nombre, talle),
            KEY idx_nombre (nombre)
        ) {$charset};";
        dbDelta($sql_modelos);

        // Movimientos table (with ROLLBACK, FRANQUEADO, FRANQUEO_CANCELADO, PAGO_CLIENTE types)
        $table_mov = $wpdb->prefix . self::MOVIMIENTOS_TABLE;
        $sql_mov = "CREATE TABLE IF NOT EXISTS {$table_mov} (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            modelo_id INT UNSIGNED NOT NULL,
            tipo ENUM('INCORPORACION','VENTA','CAMBIO','ROLLBACK','FRANQUEADO','FRANQUEO_CANCELADO','PAGO_CLIENTE') NOT NULL,
            cantidad INT UNSIGNED NOT NULL DEFAULT 1,
            modelo_relacionado_id INT UNSIGNED NULL,
            franqueado TINYINT(1) NOT NULL DEFAULT 0,
            fecha DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            notas TEXT NULL,
            KEY idx_modelo_fecha (modelo_id, fecha),
            KEY idx_tipo_fecha (tipo, fecha)
        ) {$charset};";
        dbDelta($sql_mov);

        // Ensure existing ENUM includes 'ROLLBACK', 'FRANQUEADO', 'FRANQUEO_CANCELADO', 'PAGO_CLIENTE'
        $wpdb->query("ALTER TABLE {$table_mov} MODIFY COLUMN tipo ENUM('INCORPORACION','VENTA','CAMBIO','ROLLBACK','FRANQUEADO','FRANQUEO_CANCELADO','PAGO_CLIENTE') NOT NULL");

        // Ensure franqueado column exists
        $col = $wpdb->get_var("SHOW COLUMNS FROM {$table_mov} LIKE 'franqueado'");
        if (!$col) {
            $wpdb->query("ALTER TABLE {$table_mov} ADD COLUMN franqueado TINYINT(1) NOT NULL DEFAULT 0 AFTER modelo_relacionado_id");
        }

        // Snapshots table
        $table_snap = $wpdb->prefix . self::SNAPSHOTS_TABLE;
        $sql_snap = "CREATE TABLE IF NOT EXISTS {$table_snap} (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            trigger_action VARCHAR(50) NOT NULL,
            trigger_modelo_id INT UNSIGNED NULL,
            trigger_movimiento_id INT UNSIGNED NULL,
            modelos_json LONGTEXT NOT NULL,
            movimientos_json LONGTEXT NOT NULL,
            modelos_count INT UNSIGNED NOT NULL DEFAULT 0,
            movimientos_count INT UNSIGNED NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_created (created_at),
            KEY idx_action (trigger_action),
            KEY idx_modelo (trigger_modelo_id)
        ) {$charset};";
        dbDelta($sql_snap);
    }

    // ────────────────────────────────────────────────────────────
    //  PIN VALIDATION
    // ────────────────────────────────────────────────────────────

    public static function verify_pin(): bool {
        if (!isset($_COOKIE[self::COOKIE_NAME])) {
            return false;
        }
        $stored = $_COOKIE[self::COOKIE_NAME];
        $expected = hash('sha256', self::PIN . wp_salt('auth'));
        return hash_equals($expected, $stored);
    }

    public static function set_pin_cookie() {
        $value = hash('sha256', self::PIN . wp_salt('auth'));
        setcookie(self::COOKIE_NAME, $value, time() + self::COOKIE_DAYS * DAY_IN_SECONDS, COOKIEPATH, '', is_ssl(), false);
    }

    // ────────────────────────────────────────────────────────────
    //  SNAPSHOT (backup automático)
    // ────────────────────────────────────────────────────────────

    public static function tomar_snapshot(string $trigger_action, ?int $modelo_id = null, ?int $movimiento_id = null): int {
        global $wpdb;
        $table_mod = $wpdb->prefix . self::MODELOS_TABLE;
        $table_mov = $wpdb->prefix . self::MOVIMIENTOS_TABLE;
        $table_snap = $wpdb->prefix . self::SNAPSHOTS_TABLE;

        $modelos = $wpdb->get_results("SELECT * FROM {$table_mod} ORDER BY id", ARRAY_A);
        $movimientos = $wpdb->get_results("SELECT * FROM {$table_mov} ORDER BY id", ARRAY_A);

        $wpdb->insert($table_snap, [
            'trigger_action'        => $trigger_action,
            'trigger_modelo_id'     => $modelo_id,
            'trigger_movimiento_id'  => $movimiento_id,
            'modelos_json'          => wp_json_encode($modelos ?: []),
            'movimientos_json'      => wp_json_encode($movimientos ?: []),
            'modelos_count'         => count($modelos ?: []),
            'movimientos_count'     => count($movimientos ?: []),
        ], ['%s', '%d', '%d', '%s', '%s', '%d', '%d']);

        return $wpdb->insert_id;
    }

    // ────────────────────────────────────────────────────────────
    //  AJAX: check_pin
    // ────────────────────────────────────────────────────────────

    public static function ajax_check_pin() {
        $pin = sanitize_text_field($_POST['pin'] ?? '');
        if ($pin === self::PIN) {
            self::set_pin_cookie();
            wp_send_json_success(['ok' => true]);
        } else {
            wp_send_json_error(['ok' => false, 'error' => 'PIN incorrecto']);
        }
    }

    // ────────────────────────────────────────────────────────────
    //  AJAX: get_modelos
    // ────────────────────────────────────────────────────────────

    public static function ajax_get_modelos() {
        if (!self::verify_pin()) {
            wp_send_json_error(['error' => 'No autorizado'], 403);
        }
        global $wpdb;
        $table = $wpdb->prefix . self::MODELOS_TABLE;
        $rows = $wpdb->get_results(
            "SELECT id, nombre, talle, cantidad FROM {$table} ORDER BY nombre ASC, talle ASC",
            ARRAY_A
        );
        if ($rows === null) {
            wp_send_json_error(['error' => 'Error de base de datos']);
        }
        wp_send_json_success($rows);
    }

    // ────────────────────────────────────────────────────────────
    //  AJAX: save_modelo (create or update)
    // ────────────────────────────────────────────────────────────

    public static function ajax_save_modelo() {
        if (!self::verify_pin()) {
            wp_send_json_error(['error' => 'No autorizado'], 403);
        }
        global $wpdb;
        $table = $wpdb->prefix . self::MODELOS_TABLE;

        $id = absint($_POST['id'] ?? 0);
        $nombre = sanitize_text_field($_POST['nombre'] ?? '');
        $talle = sanitize_text_field($_POST['talle'] ?? '');
        $cantidad = absint($_POST['cantidad'] ?? 0);

        if (empty($nombre) || empty($talle)) {
            wp_send_json_error(['error' => 'Nombre y talle son requeridos']);
        }

        if ($id > 0) {
            // Update existing
            $existing = $wpdb->get_row(
                $wpdb->prepare("SELECT id, cantidad FROM {$table} WHERE id = %d", $id),
                ARRAY_A
            );
            if (!$existing) {
                wp_send_json_error(['error' => 'Modelo no encontrado']);
            }

            // Check unique constraint (ignore self)
            $dup = $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT id FROM {$table} WHERE nombre = %s AND talle = %s AND id != %d LIMIT 1",
                    $nombre, $talle, $id
                )
            );
            if ($dup) {
                wp_send_json_error(['error' => 'Ya existe ese modelo con ese talle']);
            }

            $wpdb->update(
                $table,
                ['nombre' => $nombre, 'talle' => $talle],
                ['id' => $id],
                ['%s', '%s'],
                ['%d']
            );
            self::tomar_snapshot('save_modelo', $id, null);
            wp_send_json_success(['id' => $id, 'updated' => true]);
        } else {
            // Check if exists already — if so, add stock instead of creating duplicate
            $dup_id = $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT id FROM {$table} WHERE nombre = %s AND talle = %s LIMIT 1",
                    $nombre, $talle
                )
            );
            if ($dup_id) {
                // Add to existing stock
                $wpdb->query($wpdb->prepare(
                    "UPDATE {$table} SET cantidad = cantidad + %d WHERE id = %d",
                    $cantidad, $dup_id
                ));
                // Register INCORPORACION
                if ($cantidad > 0) {
                    self::registrar_movimiento($dup_id, 'INCORPORACION', $cantidad);
                }
                self::tomar_snapshot('save_modelo', $dup_id, null);
                wp_send_json_success(['id' => $dup_id, 'updated' => true, 'added_stock' => true]);
                return;
            }

            $wpdb->insert(
                $table,
                ['nombre' => $nombre, 'talle' => $talle, 'cantidad' => $cantidad],
                ['%s', '%s', '%d']
            );
            $new_id = $wpdb->insert_id;

            // Auto-register INCORPORACION if quantity > 0
            if ($cantidad > 0) {
                self::registrar_movimiento($new_id, 'INCORPORACION', $cantidad);
            }

            self::tomar_snapshot('save_modelo', $new_id, null);
            wp_send_json_success(['id' => $new_id, 'updated' => false]);
        }
    }

    // ────────────────────────────────────────────────────────────
    //  AJAX: vender
    // ────────────────────────────────────────────────────────────

    public static function ajax_vender() {
        if (!self::verify_pin()) {
            wp_send_json_error(['error' => 'No autorizado'], 403);
        }
        global $wpdb;
        $table = $wpdb->prefix . self::MODELOS_TABLE;

        $modelo_id = absint($_POST['modelo_id'] ?? 0);
        if (!$modelo_id) {
            wp_send_json_error(['error' => 'Modelo inválido']);
        }

        $modelo = $wpdb->get_row(
            $wpdb->prepare("SELECT id, cantidad FROM {$table} WHERE id = %d", $modelo_id),
            ARRAY_A
        );
        if (!$modelo) {
            wp_send_json_error(['error' => 'Modelo no encontrado']);
        }
        if ((int) $modelo['cantidad'] < 1) {
            wp_send_json_error(['error' => 'Sin stock disponible']);
        }

        // Decrement
        $new_cantidad = (int) $modelo['cantidad'] - 1;
        $wpdb->update(
            $table,
            ['cantidad' => $new_cantidad],
            ['id' => $modelo_id],
            ['%d'],
            ['%d']
        );

        // Register movimiento
        $mov_id = self::registrar_movimiento($modelo_id, 'VENTA', 1);

        self::tomar_snapshot('vender', $modelo_id, $mov_id);
        wp_send_json_success([
            'nueva_cantidad' => $new_cantidad,
            'movimiento_id'  => $mov_id,
        ]);
    }

    // ────────────────────────────────────────────────────────────
    //  AJAX: cambiar
    // ────────────────────────────────────────────────────────────

    public static function ajax_cambiar() {
        if (!self::verify_pin()) {
            wp_send_json_error(['error' => 'No autorizado'], 403);
        }
        global $wpdb;
        $table_mov = $wpdb->prefix . self::MOVIMIENTOS_TABLE;
        $table_mod = $wpdb->prefix . self::MODELOS_TABLE;

        $venta_mov_id = absint($_POST['venta_movimiento_id'] ?? 0);
        $reemplazo_modelo_id = absint($_POST['modelo_reemplazo_id'] ?? 0);

        if (!$venta_mov_id || !$reemplazo_modelo_id) {
            wp_send_json_error(['error' => 'Datos incompletos']);
        }

        // Validate the original venta movement
        $venta_mov = $wpdb->get_row(
            $wpdb->prepare("SELECT id, modelo_id, cantidad FROM {$table_mov} WHERE id = %d AND tipo = 'VENTA'", $venta_mov_id),
            ARRAY_A
        );
        if (!$venta_mov) {
            wp_send_json_error(['error' => 'Movimiento de venta no encontrado']);
        }

        $modelo_original_id = (int) $venta_mov['modelo_id'];

        // Validate reemplazo has stock
        $reemplazo = $wpdb->get_row(
            $wpdb->prepare("SELECT id, cantidad FROM {$table_mod} WHERE id = %d", $reemplazo_modelo_id),
            ARRAY_A
        );
        if (!$reemplazo) {
            wp_send_json_error(['error' => 'Modelo de reemplazo no encontrado']);
        }
        if ((int) $reemplazo['cantidad'] < 1) {
            wp_send_json_error(['error' => 'El reemplazo no tiene stock disponible']);
        }

        // 1. Return original to stock
        $wpdb->query($wpdb->prepare(
            "UPDATE {$table_mod} SET cantidad = cantidad + %d WHERE id = %d",
            (int) $venta_mov['cantidad'], $modelo_original_id
        ));

        // 2. Decrement reemplazo
        $wpdb->query($wpdb->prepare(
            "UPDATE {$table_mod} SET cantidad = cantidad - %d WHERE id = %d",
            (int) $venta_mov['cantidad'], $reemplazo_modelo_id
        ));

        // 3. Register CAMBIO movement
        $notas = sprintf('Cambio de venta #%d', $venta_mov_id);
        $wpdb->insert(
            $table_mov,
            [
                'modelo_id'            => $reemplazo_modelo_id,
                'tipo'                 => 'CAMBIO',
                'cantidad'             => (int) $venta_mov['cantidad'],
                'modelo_relacionado_id' => $modelo_original_id,
                'notas'               => $notas,
            ],
            ['%d', '%s', '%d', '%d', '%s']
        );

        $mov_id = $wpdb->insert_id;
        self::tomar_snapshot('cambiar', $reemplazo_modelo_id, $mov_id);
        wp_send_json_success(['ok' => true]);
    }

    // ────────────────────────────────────────────────────────────
    //  AJAX: get_historial
    // ────────────────────────────────────────────────────────────

    public static function ajax_get_historial() {
        if (!self::verify_pin()) {
            wp_send_json_error(['error' => 'No autorizado'], 403);
        }
        global $wpdb;
        $table_mov = $wpdb->prefix . self::MOVIMIENTOS_TABLE;
        $table_mod = $wpdb->prefix . self::MODELOS_TABLE;

        $page = max(1, absint($_GET['page'] ?? 1));
        $per_page = min(50, max(10, absint($_GET['per_page'] ?? 50)));
        $offset = ($page - 1) * $per_page;
        $filtro = sanitize_text_field($_GET['filtro'] ?? '');

        // Construir cláusula WHERE según el filtro
        $where_sql = "1=1";
        if ($filtro === 'carga') {
            $where_sql = "m.tipo = 'INCORPORACION'";
        } elseif ($filtro === 'venta') {
            $where_sql = "m.tipo IN ('VENTA', 'CAMBIO')";
        } elseif ($filtro === 'pagos') {
            $where_sql = "m.tipo IN ('VENTA', 'PAGO_CLIENTE')";
        } elseif ($filtro === 'franqueo') {
            $where_sql = "m.tipo IN ('FRANQUEADO', 'FRANQUEO_CANCELADO')";
        }

        $rows = $wpdb->get_results(
            "SELECT m.id, m.tipo, m.cantidad, m.fecha, m.notas, m.franqueado,
                    m.modelo_id, m.modelo_relacionado_id,
                    mo.nombre AS modelo_nombre, mo.talle AS modelo_talle,
                    mr.nombre AS rel_nombre, mr.talle AS rel_talle,
                    vm.franqueado AS venta_franqueado
             FROM {$table_mov} m
             LEFT JOIN {$table_mod} mo ON mo.id = m.modelo_id
             LEFT JOIN {$table_mod} mr ON mr.id = m.modelo_relacionado_id
             LEFT JOIN {$table_mov} vm ON (m.tipo IN ('FRANQUEADO','FRANQUEO_CANCELADO') AND vm.id = m.modelo_relacionado_id)
             WHERE {$where_sql}
             ORDER BY m.fecha DESC, m.id DESC
             LIMIT {$per_page} OFFSET {$offset}",
            ARRAY_A
        );

        $total = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table_mov} m WHERE {$where_sql}");

        if ($rows === null) {
            wp_send_json_error(['error' => 'Error de base de datos']);
        }

        wp_send_json_success([
            'items'      => $rows,
            'total'      => $total,
            'page'       => $page,
            'per_page'   => $per_page,
            'has_more'   => ($offset + $per_page) < $total,
        ]);
    }

    // ────────────────────────────────────────────────────────────
    //  AJAX: marcar_franqueado
    // ────────────────────────────────────────────────────────────

    public static function ajax_marcar_franqueado() {
        if (!self::verify_pin()) {
            wp_send_json_error(['error' => 'No autorizado'], 403);
        }
        global $wpdb;
        $table_mov = $wpdb->prefix . self::MOVIMIENTOS_TABLE;
        $table_mod = $wpdb->prefix . self::MODELOS_TABLE;

        $mov_id = absint($_POST['movimiento_id'] ?? 0);
        if (!$mov_id) {
            wp_send_json_error(['error' => 'ID de venta inválido']);
        }

        // Buscar la venta
        $venta = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$table_mov} WHERE id = %d AND tipo = 'VENTA'", $mov_id),
            ARRAY_A
        );
        if (!$venta) {
            wp_send_json_error(['error' => 'Movimiento de venta no encontrado']);
        }

        // Marcar la venta como franqueada
        $wpdb->update(
            $table_mov,
            ['franqueado' => 1],
            ['id' => $mov_id],
            ['%d'],
            ['%d']
        );

        // Obtener datos del modelo para detalle
        $modelo = $wpdb->get_row(
            $wpdb->prepare("SELECT nombre, talle FROM {$table_mod} WHERE id = %d", (int) $venta['modelo_id']),
            ARRAY_A
        );
        $mod_nombre = $modelo ? "{$modelo['nombre']} {$modelo['talle']}" : "Modelo #{$venta['modelo_id']}";
        $nota = sprintf('Pago a casa matriz Franco por venta #%d (%s)', $mov_id, $mod_nombre);

        // Registrar evento FRANQUEADO en el historial (referencia venta original en modelo_relacionado_id)
        $nuevo_mov_id = self::registrar_movimiento(
            (int) $venta['modelo_id'],
            'FRANQUEADO',
            (int) $venta['cantidad'],
            $mov_id,
            $nota
        );

        self::tomar_snapshot('marcar_franqueado', (int) $venta['modelo_id'], $nuevo_mov_id);

        wp_send_json_success([
            'ok'            => true,
            'movimiento_id' => $mov_id,
            'franqueado'    => 1,
            'log_id'        => $nuevo_mov_id,
        ]);
    }

    // ────────────────────────────────────────────────────────────
    //  AJAX: cancelar_franqueado
    // ────────────────────────────────────────────────────────────

    public static function ajax_cancelar_franqueado() {
        if (!self::verify_pin()) {
            wp_send_json_error(['error' => 'No autorizado'], 403);
        }
        global $wpdb;
        $table_mov = $wpdb->prefix . self::MOVIMIENTOS_TABLE;
        $table_mod = $wpdb->prefix . self::MODELOS_TABLE;

        $mov_id = absint($_POST['movimiento_id'] ?? 0);
        if (!$mov_id) {
            wp_send_json_error(['error' => 'ID de venta inválido']);
        }

        // Buscar la venta
        $venta = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$table_mov} WHERE id = %d AND tipo = 'VENTA'", $mov_id),
            ARRAY_A
        );
        if (!$venta) {
            wp_send_json_error(['error' => 'Movimiento de venta no encontrado']);
        }

        // Desmarcar la venta
        $wpdb->update(
            $table_mov,
            ['franqueado' => 0],
            ['id' => $mov_id],
            ['%d'],
            ['%d']
        );

        // Obtener datos del modelo para detalle
        $modelo = $wpdb->get_row(
            $wpdb->prepare("SELECT nombre, talle FROM {$table_mod} WHERE id = %d", (int) $venta['modelo_id']),
            ARRAY_A
        );
        $mod_nombre = $modelo ? "{$modelo['nombre']} {$modelo['talle']}" : "Modelo #{$venta['modelo_id']}";
        $nota = sprintf('Cancelación de franqueo de venta #%d (%s)', $mov_id, $mod_nombre);

        // Registrar evento FRANQUEO_CANCELADO en el historial
        $nuevo_mov_id = self::registrar_movimiento(
            (int) $venta['modelo_id'],
            'FRANQUEO_CANCELADO',
            (int) $venta['cantidad'],
            $mov_id,
            $nota
        );

        self::tomar_snapshot('cancelar_franqueado', (int) $venta['modelo_id'], $nuevo_mov_id);

        wp_send_json_success([
            'ok'            => true,
            'movimiento_id' => $mov_id,
            'franqueado'    => 0,
            'log_id'        => $nuevo_mov_id,
        ]);
    }

    // ────────────────────────────────────────────────────────────
    //  AJAX: delete_modelo
    // ────────────────────────────────────────────────────────────

    public static function ajax_delete_modelo() {
        if (!self::verify_pin()) {
            wp_send_json_error(['error' => 'No autorizado'], 403);
        }
        global $wpdb;
        $table = $wpdb->prefix . self::MODELOS_TABLE;
        $id = absint($_POST['modelo_id'] ?? 0);
        if (!$id) {
            wp_send_json_error(['error' => 'ID inválido']);
        }
        $wpdb->delete($table, ['id' => $id], ['%d']);
        self::tomar_snapshot('delete_modelo', $id, null);
        wp_send_json_success(['ok' => true]);
    }

    // ────────────────────────────────────────────────────────────
    //  AJAX: get_nombres (autocomplete suggestions)
    // ────────────────────────────────────────────────────────────

    public static function ajax_get_nombres() {
        if (!self::verify_pin()) {
            wp_send_json_error(['error' => 'No autorizado'], 403);
        }
        global $wpdb;
        $table = $wpdb->prefix . self::MODELOS_TABLE;
        $nombres = $wpdb->get_col("SELECT DISTINCT nombre FROM {$table} ORDER BY nombre ASC");
        wp_send_json_success($nombres);
    }

    // ────────────────────────────────────────────────────────────
    //  AJAX: update_notas
    // ────────────────────────────────────────────────────────────

    public static function ajax_update_notas() {
        if (!self::verify_pin()) {
            wp_send_json_error(['error' => 'No autorizado'], 403);
        }
        global $wpdb;
        $table = $wpdb->prefix . self::MOVIMIENTOS_TABLE;

        $id = absint($_POST['id'] ?? 0);
        $notas = sanitize_textarea_field($_POST['notas'] ?? '');

        if (!$id) {
            wp_send_json_error(['error' => 'ID inválido']);
        }

        $wpdb->update(
            $table,
            ['notas' => $notas],
            ['id' => $id],
            ['%s'],
            ['%d']
        );

        self::tomar_snapshot('update_notas', null, $id);
        wp_send_json_success(['ok' => true]);
    }

    // ────────────────────────────────────────────────────────────
    //  ADMIN: reset tables
    // ────────────────────────────────────────────────────────────

    public static function admin_reset_tables() {
        if (!current_user_can('manage_woocommerce')) {
            wp_die('No autorizado');
        }
        check_admin_referer('koux_uruguay_reset');

        global $wpdb;
        $table_mod = $wpdb->prefix . self::MODELOS_TABLE;
        $table_mov = $wpdb->prefix . self::MOVIMIENTOS_TABLE;

        $wpdb->query("DROP TABLE IF EXISTS {$table_mov}");
        $wpdb->query("DROP TABLE IF EXISTS {$table_mod}");

        // Recreate
        self::create_tables();

        wp_redirect(admin_url('admin.php?page=koux-flexible-sync&tab=sync&uruguay_reset=1'));
        exit;
    }

    // ────────────────────────────────────────────────────────────
    //  HELPERS
    // ────────────────────────────────────────────────────────────

    private static function registrar_movimiento(int $modelo_id, string $tipo, int $cantidad, ?int $relacionado_id = null, string $notas = ''): int {
        global $wpdb;
        $table = $wpdb->prefix . self::MOVIMIENTOS_TABLE;
        $data = [
            'modelo_id' => $modelo_id,
            'tipo'      => $tipo,
            'cantidad'  => $cantidad,
        ];
        $format = ['%d', '%s', '%d'];
        if ($relacionado_id !== null) {
            $data['modelo_relacionado_id'] = $relacionado_id;
            $format[] = '%d';
        }
        if (!empty($notas)) {
            $data['notas'] = $notas;
            $format[] = '%s';
        }
        $wpdb->insert($table, $data, $format);
        return $wpdb->insert_id;
    }

    // ────────────────────────────────────────────────────────────
    //  AJAX: get_snapshots (lista paginada de snapshots)
    // ────────────────────────────────────────────────────────────

    public static function ajax_get_snapshots() {
        if (!self::verify_pin()) {
            wp_send_json_error(['error' => 'No autorizado'], 403);
        }
        global $wpdb;
        $table = $wpdb->prefix . self::SNAPSHOTS_TABLE;

        $page = max(1, absint($_GET['page'] ?? 1));
        $per_page = min(50, max(10, absint($_GET['per_page'] ?? 30)));
        $offset = ($page - 1) * $per_page;

        $rows = $wpdb->get_results(
            "SELECT id, trigger_action, trigger_modelo_id, trigger_movimiento_id,
                    modelos_count, movimientos_count, created_at
             FROM {$table}
             ORDER BY created_at DESC
             LIMIT {$per_page} OFFSET {$offset}",
            ARRAY_A
        );

        $total = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table}");

        if ($rows === null) {
            wp_send_json_error(['error' => 'Error de base de datos']);
        }

        wp_send_json_success([
            'items'    => $rows,
            'total'    => $total,
            'page'     => $page,
            'per_page' => $per_page,
            'has_more' => ($offset + $per_page) < $total,
        ]);
    }

    // ────────────────────────────────────────────────────────────
    //  AJAX: get_snapshot_detail (devuelve JSON completos)
    // ────────────────────────────────────────────────────────────

    public static function ajax_get_snapshot_detail() {
        if (!self::verify_pin()) {
            wp_send_json_error(['error' => 'No autorizado'], 403);
        }
        global $wpdb;
        $table = $wpdb->prefix . self::SNAPSHOTS_TABLE;
        $id = absint($_GET['snapshot_id'] ?? 0);

        if (!$id) {
            wp_send_json_error(['error' => 'ID inválido']);
        }

        $snap = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$table} WHERE id = %d", $id),
            ARRAY_A
        );

        if (!$snap) {
            wp_send_json_error(['error' => 'Snapshot no encontrado']);
        }

        // Parse JSON
        $snap['modelos'] = json_decode($snap['modelos_json'], true);
        $snap['movimientos'] = json_decode($snap['movimientos_json'], true);
        unset($snap['modelos_json'], $snap['movimientos_json']);

        wp_send_json_success($snap);
    }

    // ────────────────────────────────────────────────────────────
    //  AJAX: rollback_to_snapshot (restaurar estado + ROLLBACK)
    // ────────────────────────────────────────────────────────────

    public static function ajax_rollback_to_snapshot() {
        if (!self::verify_pin()) {
            wp_send_json_error(['error' => 'No autorizado'], 403);
        }
        global $wpdb;
        $table_snap = $wpdb->prefix . self::SNAPSHOTS_TABLE;
        $table_mod = $wpdb->prefix . self::MODELOS_TABLE;
        $table_mov = $wpdb->prefix . self::MOVIMIENTOS_TABLE;

        $snap_id = absint($_POST['snapshot_id'] ?? 0);
        if (!$snap_id) {
            wp_send_json_error(['error' => 'ID de snapshot inválido']);
        }

        // Obtener snapshot
        $snap = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$table_snap} WHERE id = %d", $snap_id),
            ARRAY_A
        );
        if (!$snap) {
            wp_send_json_error(['error' => 'Snapshot no encontrado']);
        }

        // 1. Pre-rollback snapshot (safety net)
        $pre_snap_id = self::tomar_snapshot('pre_rollback', null, $snap_id);

        $modelos = json_decode($snap['modelos_json'], true);
        $movimientos = json_decode($snap['movimientos_json'], true);

        if (!is_array($modelos) || !is_array($movimientos)) {
            wp_send_json_error(['error' => 'Datos de snapshot corruptos']);
        }

        // 2. Restaurar modelos
        $wpdb->query("DELETE FROM {$table_mod}");
        foreach ($modelos as $m) {
            $wpdb->insert(
                $table_mod,
                [
                    'id'         => (int) $m['id'],
                    'nombre'     => $m['nombre'],
                    'talle'      => $m['talle'],
                    'cantidad'   => (int) $m['cantidad'],
                    'created_at' => $m['created_at'],
                    'updated_at' => $m['updated_at'],
                ],
                ['%d', '%s', '%s', '%d', '%s', '%s']
            );
        }

        // 3. Restaurar movimientos
        $wpdb->query("DELETE FROM {$table_mov}");
        foreach ($movimientos as $mv) {
            $wpdb->insert(
                $table_mov,
                [
                    'id'                    => (int) $mv['id'],
                    'modelo_id'             => (int) $mv['modelo_id'],
                    'tipo'                  => $mv['tipo'],
                    'cantidad'              => (int) $mv['cantidad'],
                    'modelo_relacionado_id' => !empty($mv['modelo_relacionado_id']) ? (int) $mv['modelo_relacionado_id'] : null,
                    'franqueado'            => !empty($mv['franqueado']) ? 1 : 0,
                    'fecha'                 => $mv['fecha'],
                    'notas'                 => $mv['notas'] ?? null,
                ],
                ['%d', '%d', '%s', '%d', '%d', '%d', '%s', '%s']
            );
        }

        // 4. Registrar movimiento ROLLBACK en el historial
        self::registrar_movimiento(
            0,
            'ROLLBACK',
            0,
            null,
            sprintf(
                'Rollback al snapshot #%d (%s). Pre-rollback snapshot: #%d',
                $snap_id,
                $snap['created_at'],
                $pre_snap_id
            )
        );

        wp_send_json_success([
            'ok'             => true,
            'pre_snapshot_id' => $pre_snap_id,
            'restored_modelos' => count($modelos),
            'restored_movimientos' => count($movimientos),
        ]);
    }
}
