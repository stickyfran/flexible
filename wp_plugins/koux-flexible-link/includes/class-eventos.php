<?php
/**
 * Koux Eventos Module — Gestión Integral de Eventos (Personas, Gastos, Ventas, Balance).
 *
 * Módulo 100% autónomo y emancipable (no depende de Django ni de WooCommerce).
 * Utiliza sus propias tablas en MySQL y está protegido con PIN 4642 (cookie de 30 días).
 *
 * @package KouxFlexible_WC_Integration
 */

if (!defined('ABSPATH')) { exit; }

class Koux_Eventos {

    const PIN = '4642';
    const COOKIE_NAME = 'koux_eventos_pin';
    const COOKIE_DAYS = 30;
    const NONCE_ACTION = 'koux_eventos';

    const TABLE_LIST      = 'koux_eventos_list';
    const TABLE_PERSONAS  = 'koux_eventos_personas';
    const TABLE_ITEMS     = 'koux_eventos_items';
    const TABLE_GASTOS    = 'koux_eventos_gastos';
    const TABLE_VENTAS    = 'koux_eventos_ventas';
    const TABLE_HISTORIAL = 'koux_eventos_historial';

    // ────────────────────────────────────────────────────────────
    //  INIT & HOOKS
    // ────────────────────────────────────────────────────────────

    public static function init() {
        // Auto-verificar tablas al primer acceso
        self::ensure_tables_and_seed();

        // AJAX endpoints
        $actions = [
            'check_pin',
            'get_state',
            'update_evento',
            'create_evento',
            'set_active_evento',
            'add_persona',
            'edit_persona',
            'delete_persona',
            'toggle_presente',
            'toggle_asistencia_pago',
            'save_item',
            'delete_item',
            'add_gasto',
            'edit_gasto',
            'delete_gasto',
            'add_venta',
            'delete_venta',
        ];

        foreach ($actions as $a) {
            add_action('wp_ajax_koux_eventos_' . $a, [__CLASS__, 'ajax_' . $a]);
            add_action('wp_ajax_nopriv_koux_eventos_' . $a, [__CLASS__, 'ajax_' . $a]);
        }
    }

    // ────────────────────────────────────────────────────────────
    //  TABLAS E INICIALIZACIÓN (SEED)
    // ────────────────────────────────────────────────────────────

    public static function create_tables() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $charset = $wpdb->get_charset_collate();

        // 1. Tabla de Eventos
        $t_list = $wpdb->prefix . self::TABLE_LIST;
        $sql_list = "CREATE TABLE IF NOT EXISTS {$t_list} (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            nombre VARCHAR(150) NOT NULL,
            fecha DATE NULL,
            precio_entrada_default DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            activo TINYINT(1) NOT NULL DEFAULT 1,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY idx_activo (activo)
        ) {$charset};";
        dbDelta($sql_list);

        // 2. Tabla de Personas
        $t_personas = $wpdb->prefix . self::TABLE_PERSONAS;
        $sql_personas = "CREATE TABLE IF NOT EXISTS {$t_personas} (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            evento_id INT UNSIGNED NOT NULL DEFAULT 1,
            nombre VARCHAR(150) NOT NULL,
            telefono VARCHAR(50) NULL,
            asiento VARCHAR(50) NULL,
            mesa VARCHAR(50) NULL,
            asistio TINYINT(1) NOT NULL DEFAULT 0,
            pagado TINYINT(1) NOT NULL DEFAULT 0,
            monto_entrada DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            metodo_pago VARCHAR(50) NOT NULL DEFAULT 'efectivo',
            venta_entrada_id INT UNSIGNED NULL,
            notas TEXT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_evento (evento_id),
            KEY idx_asistio (asistio),
            KEY idx_pagado (pagado),
            KEY idx_mesa (mesa)
        ) {$charset};";
        dbDelta($sql_personas);

        // 3. Tabla de Ítems (Catálogo rápido del evento)
        $t_items = $wpdb->prefix . self::TABLE_ITEMS;
        $sql_items = "CREATE TABLE IF NOT EXISTS {$t_items} (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            evento_id INT UNSIGNED NOT NULL DEFAULT 1,
            nombre VARCHAR(150) NOT NULL,
            precio_sugerido DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            es_entrada TINYINT(1) NOT NULL DEFAULT 0,
            activo TINYINT(1) NOT NULL DEFAULT 1,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_evento (evento_id),
            KEY idx_activo (activo)
        ) {$charset};";
        dbDelta($sql_items);

        // 4. Tabla de Gastos
        $t_gastos = $wpdb->prefix . self::TABLE_GASTOS;
        $sql_gastos = "CREATE TABLE IF NOT EXISTS {$t_gastos} (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            evento_id INT UNSIGNED NOT NULL DEFAULT 1,
            concepto VARCHAR(255) NOT NULL,
            categoria VARCHAR(100) NOT NULL DEFAULT 'general',
            monto DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            metodo_pago VARCHAR(50) NOT NULL DEFAULT 'efectivo',
            notas TEXT NULL,
            fecha DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_evento (evento_id),
            KEY idx_fecha (fecha)
        ) {$charset};";
        dbDelta($sql_gastos);

        // 5. Tabla de Ventas
        $t_ventas = $wpdb->prefix . self::TABLE_VENTAS;
        $sql_ventas = "CREATE TABLE IF NOT EXISTS {$t_ventas} (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            evento_id INT UNSIGNED NOT NULL DEFAULT 1,
            persona_id INT UNSIGNED NULL,
            item_id INT UNSIGNED NULL,
            concepto VARCHAR(255) NOT NULL,
            cantidad INT UNSIGNED NOT NULL DEFAULT 1,
            monto DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            metodo_pago VARCHAR(50) NOT NULL DEFAULT 'efectivo',
            es_asistencia TINYINT(1) NOT NULL DEFAULT 0,
            fecha DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            notas TEXT NULL,
            KEY idx_evento (evento_id),
            KEY idx_persona (persona_id),
            KEY idx_es_asistencia (es_asistencia),
            KEY idx_fecha (fecha)
        ) {$charset};";
        dbDelta($sql_ventas);

        // 6. Tabla de Historial de Modificaciones
        $t_historial = $wpdb->prefix . self::TABLE_HISTORIAL;
        $sql_historial = "CREATE TABLE IF NOT EXISTS {$t_historial} (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            evento_id INT UNSIGNED NOT NULL DEFAULT 1,
            persona_id INT UNSIGNED NULL,
            persona_nombre VARCHAR(150) NOT NULL,
            campo VARCHAR(50) NOT NULL DEFAULT 'datos',
            detalle VARCHAR(255) NOT NULL,
            valor_anterior TEXT NULL,
            valor_nuevo TEXT NULL,
            confirmado TINYINT(1) NOT NULL DEFAULT 1,
            fecha DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_evento (evento_id),
            KEY idx_persona (persona_id),
            KEY idx_fecha (fecha)
        ) {$charset};";
        dbDelta($sql_historial);
    }

    public static function ensure_tables_and_seed() {
        global $wpdb;
        $t_list      = $wpdb->prefix . self::TABLE_LIST;
        $t_personas  = $wpdb->prefix . self::TABLE_PERSONAS;
        $t_historial = $wpdb->prefix . self::TABLE_HISTORIAL;

        // Comprobar si existe la tabla de eventos y la tabla de historial
        $exists = $wpdb->get_var("SHOW TABLES LIKE '{$t_list}'");
        $hist_exists = $wpdb->get_var("SHOW TABLES LIKE '{$t_historial}'");
        if (!$exists || !$hist_exists) {
            self::create_tables();
        }

        // Migración silenciosa de columnas asiento y mesa en personas si no existen
        $has_asiento = $wpdb->get_results("SHOW COLUMNS FROM {$t_personas} LIKE 'asiento'");
        if (empty($has_asiento)) {
            $wpdb->query("ALTER TABLE {$t_personas} ADD COLUMN asiento VARCHAR(50) NULL AFTER telefono");
        }
        $has_mesa = $wpdb->get_results("SHOW COLUMNS FROM {$t_personas} LIKE 'mesa'");
        if (empty($has_mesa)) {
            $wpdb->query("ALTER TABLE {$t_personas} ADD COLUMN mesa VARCHAR(50) NULL AFTER asiento");
        }

        if (get_option('koux_eventos_db_version') === '1.2.0') {
            return;
        }

        // Comprobar si hay al menos un evento activo
        $count = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$t_list}");
        if ($count === 0) {
            $wpdb->insert($t_list, [
                'nombre'                 => 'Evento 1: Cata de Vinos 31/10',
                'fecha'                  => '2026-10-31',
                'precio_entrada_default' => 15000.00,
                'activo'                 => 1,
            ], ['%s', '%s', '%f', '%d']);
            $evento_id = $wpdb->insert_id;

            // Seed inicial de productos para la cata
            $t_items = $wpdb->prefix . self::TABLE_ITEMS;
            $sample_items = [
                ['nombre' => 'Entrada Cata', 'precio' => 15000.00, 'es_entrada' => 1],
                ['nombre' => 'Copa de Vino Extra', 'precio' => 4000.00, 'es_entrada' => 0],
                ['nombre' => 'Botella Vino Reserva', 'precio' => 18000.00, 'es_entrada' => 0],
                ['nombre' => 'Picada / Maridaje', 'precio' => 8500.00, 'es_entrada' => 0],
            ];
            foreach ($sample_items as $item) {
                $wpdb->insert($t_items, [
                    'evento_id'       => $evento_id,
                    'nombre'          => $item['nombre'],
                    'precio_sugerido' => $item['precio'],
                    'es_entrada'      => $item['es_entrada'],
                    'activo'          => 1,
                ], ['%d', '%s', '%f', '%d', '%d']);
            }
        }

        update_option('koux_eventos_db_version', '1.1.0');
    }

    // ────────────────────────────────────────────────────────────
    //  SEGURIDAD: VALIDACIÓN Y COOKIE DEL PIN 4642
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

    private static function check_auth() {
        if (!self::verify_pin()) {
            wp_send_json_error(['error' => 'No autorizado. Ingresá el PIN.'], 403);
            exit;
        }
    }

    // ────────────────────────────────────────────────────────────
    //  HELPERS DE EVENTO ACTIVO
    // ────────────────────────────────────────────────────────────

    public static function get_active_evento_id(): int {
        global $wpdb;
        $t_list = $wpdb->prefix . self::TABLE_LIST;
        $id = (int) $wpdb->get_var("SELECT id FROM {$t_list} WHERE activo = 1 ORDER BY id DESC LIMIT 1");
        if (!$id) {
            $id = (int) $wpdb->get_var("SELECT id FROM {$t_list} ORDER BY id ASC LIMIT 1");
        }
        return $id ?: 1;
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
    //  AJAX: get_state (Estado completo para la SPA)
    // ────────────────────────────────────────────────────────────

    public static function ajax_get_state() {
        self::check_auth();
        global $wpdb;

        $evento_id = isset($_POST['evento_id']) ? absint($_POST['evento_id']) : 0;
        if (!$evento_id) {
            $evento_id = self::get_active_evento_id();
        }

        $t_list      = $wpdb->prefix . self::TABLE_LIST;
        $t_personas  = $wpdb->prefix . self::TABLE_PERSONAS;
        $t_items     = $wpdb->prefix . self::TABLE_ITEMS;
        $t_gastos    = $wpdb->prefix . self::TABLE_GASTOS;
        $t_ventas    = $wpdb->prefix . self::TABLE_VENTAS;
        $t_historial = $wpdb->prefix . self::TABLE_HISTORIAL;

        // 1. Evento actual
        $evento = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$t_list} WHERE id = %d", $evento_id), ARRAY_A);
        if (!$evento) {
            $evento = $wpdb->get_row("SELECT * FROM {$t_list} ORDER BY id DESC LIMIT 1", ARRAY_A);
            $evento_id = (int) $evento['id'];
        }

        // 2. Lista de eventos disponibles (incluyendo precio_entrada_default)
        $eventos_list = $wpdb->get_results("SELECT id, nombre, fecha, precio_entrada_default, activo FROM {$t_list} ORDER BY id DESC", ARRAY_A);

        // 3. Personas del evento
        $personas = $wpdb->get_results(
            $wpdb->prepare("SELECT * FROM {$t_personas} WHERE evento_id = %d ORDER BY nombre ASC", $evento_id),
            ARRAY_A
        );

        // 4. Ítems vendibles activos
        $items = $wpdb->get_results(
            $wpdb->prepare("SELECT * FROM {$t_items} WHERE evento_id = %d AND activo = 1 ORDER BY es_entrada DESC, nombre ASC", $evento_id),
            ARRAY_A
        );

        // 5. Gastos
        $gastos = $wpdb->get_results(
            $wpdb->prepare("SELECT * FROM {$t_gastos} WHERE evento_id = %d ORDER BY fecha DESC, id DESC", $evento_id),
            ARRAY_A
        );

        // 6. Ventas (con join o nombres)
        $ventas = $wpdb->get_results(
            $wpdb->prepare("
                SELECT v.*, p.nombre AS persona_nombre, i.nombre AS item_nombre
                FROM {$t_ventas} v
                LEFT JOIN {$t_personas} p ON p.id = v.persona_id
                LEFT JOIN {$t_items} i ON i.id = v.item_id
                WHERE v.evento_id = %d
                ORDER BY v.fecha DESC, v.id DESC
            ", $evento_id),
            ARRAY_A
        );

        // 7. Cálculo del Balance en tiempo real
        $tot_ingresos = 0.0;
        $tot_entradas = 0.0;
        $tot_ventas_extra = 0.0;
        $tot_costo_items = 0.0;      // 70% de costo sobre productos / ítems vendidos
        $tot_beneficio_items = 0.0;  // 30% de ganancia sobre productos / ítems vendidos
        $efectivo_ing = 0.0;
        $transf_ing = 0.0;

        foreach ($ventas as $v) {
            $m = (float) $v['monto'];
            $tot_ingresos += $m;
            if (!empty($v['es_asistencia'])) {
                $tot_entradas += $m;
            } else {
                $tot_ventas_extra += $m;
                $tot_costo_items += ($m * 0.70);
                $tot_beneficio_items += ($m * 0.30);
            }
            if (($v['metodo_pago'] ?? '') === 'efectivo') {
                $efectivo_ing += $m;
            } else {
                $transf_ing += $m;
            }
        }

        $tot_gastos = 0.0;
        $tot_gastos_insumos = 0.0;
        $tot_gastos_capital = 0.0;
        $efectivo_gas = 0.0;
        $transf_gas = 0.0;

        // Clasificación de Insumos según regla solicitada:
        // Grasa vacuna, carré 2k, verdura, osobuco, gráfica, moldes, harina, alquiler butacones = INSUMOS; el resto = CAPITAL
        $keywords_insumos = ['grasa', 'carre', 'carré', 'verdura', 'osobuco', 'grafica', 'gráfica', 'moldes', 'harina', 'butacones'];

        foreach ($gastos as &$g) {
            $m = (float) $g['monto'];
            $tot_gastos += $m;

            $c_lower = mb_strtolower($g['concepto'] ?? '', 'UTF-8');
            $es_insumo = false;
            foreach ($keywords_insumos as $kw) {
                if (mb_strpos($c_lower, $kw) !== false) {
                    $es_insumo = true;
                    break;
                }
            }

            if ($es_insumo) {
                $g['tipo_clasificacion'] = 'insumos';
                $tot_gastos_insumos += $m;
            } else {
                $g['tipo_clasificacion'] = 'capital';
                $tot_gastos_capital += $m;
            }

            if (($g['metodo_pago'] ?? '') === 'efectivo') {
                $efectivo_gas += $m;
            } else {
                $transf_gas += $m;
            }
        }
        unset($g);

        $tot_anotados = count($personas ?: []);
        $tot_asistentes = 0;
        $tot_pagados = 0;
        foreach ($personas as $p) {
            if (!empty($p['asistio'])) $tot_asistentes++;
            if (!empty($p['pagado'])) $tot_pagados++;
        }

        // Total gastos integrales = Gastos operativos registrados + Costo de reposición (70% ítems)
        $tot_gastos_con_costo_items = $tot_gastos + $tot_costo_items;
        // Balance neto final deducido el 70% de costo de ítems
        $balance_neto_real = $tot_ingresos - $tot_gastos_con_costo_items;

        // 7. Historial de Modificaciones
        $historial = $wpdb->get_results(
            $wpdb->prepare("SELECT * FROM {$t_historial} WHERE evento_id = %d ORDER BY fecha DESC, id DESC LIMIT 100", $evento_id),
            ARRAY_A
        );

        $balance = [
            'total_ingresos'             => $tot_ingresos,
            'total_entradas'             => $tot_entradas,
            'total_ventas_extra'         => $tot_ventas_extra,
            'total_costo_items'          => $tot_costo_items,
            'total_beneficio_items'      => $tot_beneficio_items,
            'total_gastos'               => $tot_gastos,
            'total_gastos_insumos'       => $tot_gastos_insumos,
            'total_gastos_capital'       => $tot_gastos_capital,
            'total_gastos_con_items'     => $tot_gastos_con_costo_items,
            'balance_neto'               => $balance_neto_real,
            'balance_neto_sin_costo'     => $tot_ingresos - $tot_gastos,
            'efectivo_ingresos'          => $efectivo_ing,
            'efectivo_gastos'            => $efectivo_gas,
            'efectivo_neto'              => $efectivo_ing - $efectivo_gas,
            'transferencia_ingresos'     => $transf_ing,
            'transferencia_gastos'       => $transf_gas,
            'transferencia_neto'         => $transf_ing - $transf_gas,
            'total_anotados'             => $tot_anotados,
            'total_asistentes'           => $tot_asistentes,
            'total_pagados'              => $tot_pagados,
            'ticket_promedio'            => ($tot_pagados > 0) ? ($tot_ingresos / $tot_pagados) : 0,
        ];

        wp_send_json_success([
            'evento'       => $evento,
            'eventos_list' => $eventos_list,
            'personas'     => $personas ?: [],
            'items'        => $items ?: [],
            'gastos'       => $gastos ?: [],
            'ventas'       => $ventas ?: [],
            'balance'      => $balance,
            'historial'    => $historial ?: [],
        ]);
    }

    // ────────────────────────────────────────────────────────────
    //  AJAX: update_evento / create_evento / set_active_evento
    // ────────────────────────────────────────────────────────────

    public static function ajax_update_evento() {
        self::check_auth();
        global $wpdb;
        $t_list = $wpdb->prefix . self::TABLE_LIST;

        $id = absint($_POST['id'] ?? 0);
        $nombre = sanitize_text_field($_POST['nombre'] ?? '');
        $precio = floatval(str_replace(',', '.', $_POST['precio_entrada_default'] ?? 0));

        if (!$id || empty($nombre)) {
            wp_send_json_error(['error' => 'Datos inválidos']);
        }

        $wpdb->update($t_list, [
            'nombre'                 => $nombre,
            'precio_entrada_default' => $precio,
        ], ['id' => $id], ['%s', '%f'], ['%d']);

        wp_send_json_success(['ok' => true]);
    }

    public static function ajax_create_evento() {
        self::check_auth();
        global $wpdb;
        $t_list = $wpdb->prefix . self::TABLE_LIST;
        $t_items = $wpdb->prefix . self::TABLE_ITEMS;

        $nombre = sanitize_text_field($_POST['nombre'] ?? '');
        $fecha = sanitize_text_field($_POST['fecha'] ?? date('Y-m-d'));
        $precio = floatval(str_replace(',', '.', $_POST['precio_entrada_default'] ?? 0));

        if (empty($nombre)) {
            wp_send_json_error(['error' => 'El nombre del evento es requerido']);
        }

        // Marcar los demás como inactivos
        $wpdb->query("UPDATE {$t_list} SET activo = 0");

        $wpdb->insert($t_list, [
            'nombre'                 => $nombre,
            'fecha'                  => $fecha,
            'precio_entrada_default' => $precio,
            'activo'                 => 1,
        ], ['%s', '%s', '%f', '%d']);

        $new_id = $wpdb->insert_id;

        // Crear ítem de entrada básico
        if ($precio > 0) {
            $wpdb->insert($t_items, [
                'evento_id'       => $new_id,
                'nombre'          => 'Entrada General',
                'precio_sugerido' => $precio,
                'es_entrada'      => 1,
                'activo'          => 1,
            ], ['%d', '%s', '%f', '%d', '%d']);
        }

        wp_send_json_success(['ok' => true, 'evento_id' => $new_id]);
    }

    public static function ajax_set_active_evento() {
        self::check_auth();
        global $wpdb;
        $t_list = $wpdb->prefix . self::TABLE_LIST;
        $id = absint($_POST['evento_id'] ?? 0);
        if (!$id) {
            wp_send_json_error(['error' => 'ID inválido']);
        }
        $wpdb->query("UPDATE {$t_list} SET activo = 0");
        $wpdb->update($t_list, ['activo' => 1], ['id' => $id], ['%d'], ['%d']);
        wp_send_json_success(['ok' => true, 'evento_id' => $id]);
    }

    // ────────────────────────────────────────────────────────────
    //  AJAX: PERSONAS
    // ────────────────────────────────────────────────────────────

    public static function ajax_add_persona() {
        self::check_auth();
        global $wpdb;
        $t_personas = $wpdb->prefix . self::TABLE_PERSONAS;
        $t_ventas   = $wpdb->prefix . self::TABLE_VENTAS;

        $evento_id = absint($_POST['evento_id'] ?? self::get_active_evento_id());
        $nombre    = sanitize_text_field(wp_unslash($_POST['nombre'] ?? ''));
        $telefono  = sanitize_text_field(wp_unslash($_POST['telefono'] ?? ''));
        $asiento   = sanitize_text_field(wp_unslash($_POST['asiento'] ?? ''));
        $mesa      = sanitize_text_field(wp_unslash($_POST['mesa'] ?? ''));
        $notas     = sanitize_textarea_field(wp_unslash($_POST['notas'] ?? ''));
        $pagado    = !empty($_POST['pagado']) ? 1 : 0;
        $monto     = floatval(str_replace(',', '.', $_POST['monto_entrada'] ?? 0));
        $metodo    = sanitize_text_field(wp_unslash($_POST['metodo_pago'] ?? 'efectivo'));

        if (empty($nombre)) {
            wp_send_json_error(['error' => 'El nombre es obligatorio']);
        }

        $wpdb->insert($t_personas, [
            'evento_id'        => $evento_id,
            'nombre'           => $nombre,
            'telefono'         => $telefono,
            'asiento'          => $asiento,
            'mesa'             => $mesa,
            'asistio'          => $pagado,
            'pagado'           => $pagado,
            'monto_entrada'    => $monto,
            'metodo_pago'      => $metodo,
            'venta_entrada_id' => null,
            'notas'            => $notas,
        ], ['%d', '%s', '%s', '%s', '%s', '%d', '%d', '%f', '%s', '%s', '%s']);

        $persona_id = $wpdb->insert_id;

        // Si se agregó ya pagado, crear la venta de entrada asociada
        if ($pagado && $monto > 0) {
            $wpdb->insert($t_ventas, [
                'evento_id'     => $evento_id,
                'persona_id'    => $persona_id,
                'item_id'       => null,
                'concepto'      => 'Entrada - ' . $nombre,
                'cantidad'      => 1,
                'monto'         => $monto,
                'metodo_pago'   => $metodo,
                'es_asistencia' => 1,
                'notas'         => 'Cobro de entrada al registrar persona',
            ], ['%d', '%d', '%d', '%s', '%d', '%f', '%s', '%d', '%s']);
            $venta_id = $wpdb->insert_id;

            $wpdb->update($t_personas, ['venta_entrada_id' => $venta_id], ['id' => $persona_id], ['%d'], ['%d']);
        }

        wp_send_json_success(['ok' => true, 'persona_id' => $persona_id]);
    }

    public static function ajax_edit_persona() {
        self::check_auth();
        global $wpdb;
        $t_personas  = $wpdb->prefix . self::TABLE_PERSONAS;
        $t_ventas    = $wpdb->prefix . self::TABLE_VENTAS;
        $t_historial = $wpdb->prefix . self::TABLE_HISTORIAL;

        $id         = absint($_POST['id'] ?? 0);
        $nombre     = sanitize_text_field(wp_unslash($_POST['nombre'] ?? ''));
        $telefono   = sanitize_text_field(wp_unslash($_POST['telefono'] ?? ''));
        $asiento    = sanitize_text_field(wp_unslash($_POST['asiento'] ?? ''));
        $mesa       = sanitize_text_field(wp_unslash($_POST['mesa'] ?? ''));
        $notas      = sanitize_textarea_field(wp_unslash($_POST['notas'] ?? ''));
        $confirmado = isset($_POST['confirmado']) ? (!empty($_POST['confirmado']) ? 1 : 0) : 1;

        if (!$id || empty($nombre)) {
            wp_send_json_error(['error' => 'Datos incompletos']);
        }

        $old = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$t_personas} WHERE id = %d", $id), ARRAY_A);
        if (!$old) {
            wp_send_json_error(['error' => 'Persona no encontrada']);
        }

        $evento_id = (int) $old['evento_id'];
        $diffs = [];

        if (trim($old['nombre']) !== trim($nombre)) {
            $diffs[] = [
                'campo'    => 'nombre',
                'detalle'  => 'Nombre modificado',
                'anterior' => $old['nombre'],
                'nuevo'    => $nombre,
            ];
        }

        if (trim($old['telefono'] ?? '') !== trim($telefono)) {
            $diffs[] = [
                'campo'    => 'telefono',
                'detalle'  => 'Teléfono modificado',
                'anterior' => $old['telefono'] ?? '',
                'nuevo'    => $telefono,
            ];
        }

        if (trim($old['asiento'] ?? '') !== trim($asiento)) {
            $diffs[] = [
                'campo'    => 'asiento',
                'detalle'  => 'Asiento modificado',
                'anterior' => $old['asiento'] ?? '',
                'nuevo'    => $asiento,
            ];
        }

        if (trim($old['mesa'] ?? '') !== trim($mesa)) {
            $diffs[] = [
                'campo'    => 'mesa',
                'detalle'  => 'Mesa modificada',
                'anterior' => $old['mesa'] ?? '',
                'nuevo'    => $mesa,
            ];
        }

        if (trim($old['notas'] ?? '') !== trim($notas)) {
            $diffs[] = [
                'campo'    => 'notas',
                'detalle'  => 'Observación/Notas modificada',
                'anterior' => $old['notas'] ?? '',
                'nuevo'    => $notas,
            ];
        }

        // Registrar cambios en el historial (guarda ambos: anterior y nuevo)
        foreach ($diffs as $d) {
            $wpdb->insert($t_historial, [
                'evento_id'      => $evento_id,
                'persona_id'     => $id,
                'persona_nombre' => $nombre,
                'campo'          => $d['campo'],
                'detalle'        => $d['detalle'],
                'valor_anterior' => $d['anterior'],
                'valor_nuevo'    => $d['nuevo'],
                'confirmado'     => $confirmado,
                'fecha'          => current_time('mysql'),
            ], ['%d', '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%s']);
        }

        $wpdb->update($t_personas, [
            'nombre'   => $nombre,
            'telefono' => $telefono,
            'asiento'  => $asiento,
            'mesa'     => $mesa,
            'notas'    => $notas,
        ], ['id' => $id], ['%s', '%s', '%s', '%s', '%s'], ['%d']);

        // Actualizar concepto de venta si existe
        if (!empty($old['venta_entrada_id']) && trim($old['nombre']) !== trim($nombre)) {
            $wpdb->update($t_ventas, [
                'concepto' => 'Entrada - ' . $nombre,
            ], ['id' => $old['venta_entrada_id']], ['%s'], ['%d']);
        }

        wp_send_json_success([
            'ok'         => true,
            'cambios'    => count($diffs),
            'confirmado' => $confirmado,
        ]);
    }

    public static function ajax_delete_persona() {
        self::check_auth();
        global $wpdb;
        $t_personas = $wpdb->prefix . self::TABLE_PERSONAS;
        $t_ventas   = $wpdb->prefix . self::TABLE_VENTAS;

        $id = absint($_POST['id'] ?? ($_POST['persona_id'] ?? 0));
        if (!$id) {
            wp_send_json_error(['error' => 'ID inválido']);
        }

        $persona = $wpdb->get_row($wpdb->prepare("SELECT venta_entrada_id FROM {$t_personas} WHERE id = %d", $id), ARRAY_A);
        if ($persona && !empty($persona['venta_entrada_id'])) {
            $wpdb->delete($t_ventas, ['id' => $persona['venta_entrada_id']], ['%d']);
        }

        $wpdb->delete($t_personas, ['id' => $id], ['%d']);
        wp_send_json_success(['ok' => true]);
    }

    public static function ajax_toggle_presente() {
        self::check_auth();
        global $wpdb;
        $t_personas  = $wpdb->prefix . self::TABLE_PERSONAS;
        $t_historial = $wpdb->prefix . self::TABLE_HISTORIAL;

        $id = absint($_POST['id'] ?? ($_POST['persona_id'] ?? 0));
        if (!$id) {
            wp_send_json_error(['error' => 'Persona inválida']);
        }

        $persona = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$t_personas} WHERE id = %d", $id), ARRAY_A);
        if (!$persona) {
            wp_send_json_error(['error' => 'Persona no encontrada']);
        }

        $new_asistio = isset($_POST['asistio']) ? (!empty($_POST['asistio']) ? 1 : 0) : ($persona['asistio'] ? 0 : 1);

        $wpdb->update($t_personas, ['asistio' => $new_asistio], ['id' => $id], ['%d'], ['%d']);

        // Registrar asistencia en el historial
        $wpdb->insert($t_historial, [
            'evento_id'      => (int) $persona['evento_id'],
            'persona_id'     => $id,
            'persona_nombre' => $persona['nombre'],
            'campo'          => 'asistencia',
            'detalle'        => $new_asistio ? 'Asistencia registrada' : 'Marcado como ausente',
            'valor_anterior' => $persona['asistio'] ? 'Presente' : 'Ausente',
            'valor_nuevo'    => $new_asistio ? 'Presente' : 'Ausente',
            'confirmado'     => 1,
            'fecha'          => current_time('mysql'),
        ], ['%d', '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%s']);

        wp_send_json_success([
            'ok'      => true,
            'id'      => $id,
            'asistio' => $new_asistio,
        ]);
    }

    public static function ajax_toggle_asistencia_pago() {
        self::check_auth();
        global $wpdb;
        $t_personas = $wpdb->prefix . self::TABLE_PERSONAS;
        $t_ventas   = $wpdb->prefix . self::TABLE_VENTAS;
        $t_list     = $wpdb->prefix . self::TABLE_LIST;

        $persona_id = absint($_POST['persona_id'] ?? ($_POST['id'] ?? 0));
        $pagar      = (!empty($_POST['pagar']) || (!empty($_POST['pagado']) && $_POST['pagado'] != '0')) ? 1 : 0;
        $monto      = isset($_POST['monto']) ? floatval(str_replace(',', '.', $_POST['monto'])) : null;
        $metodo     = sanitize_text_field($_POST['metodo_pago'] ?? 'efectivo');

        if (!$persona_id) {
            wp_send_json_error(['error' => 'Persona inválida']);
        }

        $persona = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$t_personas} WHERE id = %d", $persona_id), ARRAY_A);
        if (!$persona) {
            wp_send_json_error(['error' => 'Persona no encontrada']);
        }

        $evento_id = (int) $persona['evento_id'];

        if ($pagar) {
            // Confirmar Pago
            if ($monto === null || $monto <= 0) {
                // Obtener precio base del evento
                $precio_def = (float) $wpdb->get_var($wpdb->prepare("SELECT precio_entrada_default FROM {$t_list} WHERE id = %d", $evento_id));
                $monto = $precio_def ?: 15000.00;
            }

            // Si ya tenía venta vinculada, actualizarla; si no, crearla
            if (!empty($persona['venta_entrada_id'])) {
                $wpdb->update($t_ventas, [
                    'monto'       => $monto,
                    'metodo_pago' => $metodo,
                    'concepto'    => 'Entrada - ' . $persona['nombre'],
                ], ['id' => $persona['venta_entrada_id']], ['%f', '%s', '%s'], ['%d']);
                $venta_id = $persona['venta_entrada_id'];
            } else {
                $wpdb->insert($t_ventas, [
                    'evento_id'     => $evento_id,
                    'persona_id'    => $persona_id,
                    'item_id'       => null,
                    'concepto'      => 'Entrada - ' . $persona['nombre'],
                    'cantidad'      => 1,
                    'monto'         => $monto,
                    'metodo_pago'   => $metodo,
                    'es_asistencia' => 1,
                    'notas'         => 'Cobro confirmado en tab Personas',
                ], ['%d', '%d', '%d', '%s', '%d', '%f', '%s', '%d', '%s']);
                $venta_id = $wpdb->insert_id;
            }

            // Al cobrar, si no estaba presente, lo dejamos como estaba o lo marcamos si se pasó marcar_presente
            $asistio_val = isset($_POST['marcar_presente']) ? (!empty($_POST['marcar_presente']) ? 1 : 0) : $persona['asistio'];

            $wpdb->update($t_personas, [
                'asistio'          => $asistio_val,
                'pagado'           => 1,
                'monto_entrada'    => $monto,
                'metodo_pago'      => $metodo,
                'venta_entrada_id' => $venta_id,
            ], ['id' => $persona_id], ['%d', '%d', '%f', '%s', '%d'], ['%d']);

            wp_send_json_success([
                'ok'            => true,
                'asistio'       => $asistio_val,
                'pagado'        => 1,
                'monto_entrada' => $monto,
                'metodo_pago'   => $metodo,
                'venta_id'      => $venta_id,
            ]);
        } else {
            // Desmarcar Pago (anular venta pero preservar asistencia)
            if (!empty($persona['venta_entrada_id'])) {
                $wpdb->delete($t_ventas, ['id' => $persona['venta_entrada_id']], ['%d']);
            }

            $wpdb->update($t_personas, [
                'pagado'           => 0,
                'venta_entrada_id' => null,
            ], ['id' => $persona_id], ['%d', '%s'], ['%d']);

            wp_send_json_success([
                'ok'      => true,
                'asistio' => (int) $persona['asistio'],
                'pagado'  => 0,
            ]);
        }
    }

    // ────────────────────────────────────────────────────────────
    //  AJAX: ITEMS (Catálogo)
    // ────────────────────────────────────────────────────────────

    public static function ajax_save_item() {
        self::check_auth();
        global $wpdb;
        $t_items = $wpdb->prefix . self::TABLE_ITEMS;

        $id        = absint($_POST['id'] ?? 0);
        $evento_id = absint($_POST['evento_id'] ?? self::get_active_evento_id());
        $nombre    = sanitize_text_field($_POST['nombre'] ?? '');
        $precio    = floatval(str_replace(',', '.', $_POST['precio_sugerido'] ?? 0));
        $es_ent    = !empty($_POST['es_entrada']) ? 1 : 0;

        if (empty($nombre)) {
            wp_send_json_error(['error' => 'El nombre del producto es obligatorio']);
        }

        if ($id > 0) {
            $wpdb->update($t_items, [
                'nombre'          => $nombre,
                'precio_sugerido' => $precio,
                'es_entrada'      => $es_ent,
            ], ['id' => $id], ['%s', '%f', '%d'], ['%d']);
            wp_send_json_success(['ok' => true, 'id' => $id]);
        } else {
            $wpdb->insert($t_items, [
                'evento_id'       => $evento_id,
                'nombre'          => $nombre,
                'precio_sugerido' => $precio,
                'es_entrada'      => $es_ent,
                'activo'          => 1,
            ], ['%d', '%s', '%f', '%d', '%d']);
            wp_send_json_success(['ok' => true, 'id' => $wpdb->insert_id]);
        }
    }

    public static function ajax_delete_item() {
        self::check_auth();
        global $wpdb;
        $t_items = $wpdb->prefix . self::TABLE_ITEMS;
        $id = absint($_POST['id'] ?? 0);
        if (!$id) {
            wp_send_json_error(['error' => 'ID inválido']);
        }
        $wpdb->update($t_items, ['activo' => 0], ['id' => $id], ['%d'], ['%d']);
        wp_send_json_success(['ok' => true]);
    }

    // ────────────────────────────────────────────────────────────
    //  AJAX: GASTOS
    // ────────────────────────────────────────────────────────────

    public static function ajax_add_gasto() {
        self::check_auth();
        global $wpdb;
        $t_gastos = $wpdb->prefix . self::TABLE_GASTOS;

        $evento_id  = absint($_POST['evento_id'] ?? self::get_active_evento_id());
        $concepto   = sanitize_text_field($_POST['concepto'] ?? '');
        $categoria  = sanitize_text_field($_POST['categoria'] ?? 'general');
        $monto      = floatval(str_replace(',', '.', $_POST['monto'] ?? 0));
        $metodo     = sanitize_text_field($_POST['metodo_pago'] ?? 'efectivo');
        $notas      = sanitize_textarea_field($_POST['notas'] ?? '');

        if (empty($concepto) || $monto < 0) {
            wp_send_json_error(['error' => 'Concepto y monto válidos son requeridos']);
        }

        $wpdb->insert($t_gastos, [
            'evento_id'   => $evento_id,
            'concepto'    => $concepto,
            'categoria'   => $categoria,
            'monto'       => $monto,
            'metodo_pago' => $metodo,
            'notas'       => $notas,
            'fecha'       => current_time('mysql'),
        ], ['%d', '%s', '%s', '%f', '%s', '%s', '%s']);

        wp_send_json_success(['ok' => true, 'gasto_id' => $wpdb->insert_id]);
    }

    public static function ajax_edit_gasto() {
        self::check_auth();
        global $wpdb;
        $t_gastos = $wpdb->prefix . self::TABLE_GASTOS;

        $id        = absint($_POST['id'] ?? 0);
        $concepto  = sanitize_text_field($_POST['concepto'] ?? '');
        $monto     = floatval(str_replace(',', '.', $_POST['monto'] ?? 0));
        $metodo    = sanitize_text_field($_POST['metodo_pago'] ?? 'efectivo');
        $notas     = sanitize_textarea_field($_POST['notas'] ?? '');

        if (!$id || empty($concepto) || $monto < 0) {
            wp_send_json_error(['error' => 'ID, concepto y monto válidos son requeridos']);
        }

        $wpdb->update($t_gastos, [
            'concepto'    => $concepto,
            'monto'       => $monto,
            'metodo_pago' => $metodo,
            'notas'       => $notas,
        ], ['id' => $id], ['%s', '%f', '%s', '%s'], ['%d']);

        wp_send_json_success(['ok' => true]);
    }

    public static function ajax_delete_gasto() {
        self::check_auth();
        global $wpdb;
        $t_gastos = $wpdb->prefix . self::TABLE_GASTOS;
        $id = absint($_POST['id'] ?? ($_POST['gasto_id'] ?? 0));
        if (!$id) {
            wp_send_json_error(['error' => 'ID inválido']);
        }
        $wpdb->delete($t_gastos, ['id' => $id], ['%d']);
        wp_send_json_success(['ok' => true]);
    }

    // ────────────────────────────────────────────────────────────
    //  AJAX: VENTAS
    // ────────────────────────────────────────────────────────────

    public static function ajax_add_venta() {
        self::check_auth();
        global $wpdb;
        $t_ventas = $wpdb->prefix . self::TABLE_VENTAS;

        $evento_id   = absint($_POST['evento_id'] ?? self::get_active_evento_id());
        $persona_id  = !empty($_POST['persona_id']) ? absint($_POST['persona_id']) : null;
        $item_id     = !empty($_POST['item_id']) ? absint($_POST['item_id']) : null;
        $concepto    = sanitize_text_field($_POST['concepto'] ?? '');
        $cantidad    = max(1, absint($_POST['cantidad'] ?? 1));
        $monto       = floatval(str_replace(',', '.', $_POST['monto'] ?? 0));
        $metodo      = sanitize_text_field($_POST['metodo_pago'] ?? 'efectivo');
        $notas       = sanitize_textarea_field($_POST['notas'] ?? '');

        if (empty($concepto) || $monto <= 0) {
            wp_send_json_error(['error' => 'Concepto y monto válido son requeridos']);
        }

        $wpdb->insert($t_ventas, [
            'evento_id'     => $evento_id,
            'persona_id'    => $persona_id,
            'item_id'       => $item_id,
            'concepto'      => $concepto,
            'cantidad'      => $cantidad,
            'monto'         => $monto,
            'metodo_pago'   => $metodo,
            'es_asistencia' => 0,
            'fecha'         => current_time('mysql'),
            'notas'         => $notas,
        ], ['%d', '%d', '%d', '%s', '%d', '%f', '%s', '%d', '%s', '%s']);

        wp_send_json_success(['ok' => true, 'venta_id' => $wpdb->insert_id]);
    }

    public static function ajax_delete_venta() {
        self::check_auth();
        global $wpdb;
        $t_ventas   = $wpdb->prefix . self::TABLE_VENTAS;
        $t_personas = $wpdb->prefix . self::TABLE_PERSONAS;

        $id = absint($_POST['id'] ?? ($_POST['venta_id'] ?? 0));
        if (!$id) {
            wp_send_json_error(['error' => 'ID inválido']);
        }

        $venta = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$t_ventas} WHERE id = %d", $id), ARRAY_A);
        if (!$venta) {
            wp_send_json_error(['error' => 'Venta no encontrada']);
        }

        // Si era una venta de asistencia de persona, desmarcar a la persona
        if (!empty($venta['es_asistencia']) && !empty($venta['persona_id'])) {
            $wpdb->update($t_personas, [
                'asistio'          => 0,
                'pagado'           => 0,
                'venta_entrada_id' => null,
            ], ['id' => $venta['persona_id']], ['%d', '%d', '%s'], ['%d']);
        }

        $wpdb->delete($t_ventas, ['id' => $id], ['%d']);
        wp_send_json_success(['ok' => true]);
    }
}
