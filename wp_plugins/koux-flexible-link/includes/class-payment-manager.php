<?php
/**
 * Koux Payment Manager — Payment Order tracking via CPT.
 *
 * Creates and manages "Payment Orders" (CPT: koux_payment).
 * Tracks: provider, amount, due date, status (pending/paid/cancelled/overdue).
 * Auto-detects overdue payments on each cron execution.
 *
 * @package KouxFlexible_WC_Integration
 */

if (!defined('ABSPATH')) {
    exit;
}

class Koux_Payment_Manager {

    const POST_TYPE = 'koux_payment';

    /**
     * Register the custom post type and meta boxes.
     */
    public static function register() {
        add_action('init', [__CLASS__, 'register_post_type']);
        add_action('add_meta_boxes', [__CLASS__, 'add_meta_boxes']);
        add_action('save_post_' . self::POST_TYPE, [__CLASS__, 'save_meta'], 10, 2);
        add_action('admin_post_koux_payment_mark_paid', [__CLASS__, 'handle_mark_paid']);
        add_filter('manage_' . self::POST_TYPE . '_posts_columns', [__CLASS__, 'custom_columns']);
        add_action('manage_' . self::POST_TYPE . '_posts_custom_column', [__CLASS__, 'custom_column_content'], 10, 2);
        add_filter('manage_edit-' . self::POST_TYPE . '_sortable_columns', [__CLASS__, 'sortable_columns']);
    }

    /**
     * Register the Payment Order CPT.
     */
    public static function register_post_type() {
        $labels = [
            'name'               => 'Órdenes de Pago',
            'singular_name'      => 'Orden de Pago',
            'menu_name'          => 'Facturas y Pagos',
            'add_new'            => 'Nueva Orden',
            'add_new_item'       => 'Añadir Orden de Pago',
            'edit_item'          => 'Editar Orden de Pago',
            'view_item'          => 'Ver Orden',
            'search_items'       => 'Buscar Órdenes',
            'not_found'          => 'No se encontraron órdenes',
            'not_found_in_trash' => 'No hay órdenes en papelera',
        ];

        register_post_type(self::POST_TYPE, [
            'labels'       => $labels,
            'public'       => false,
            'show_ui'      => true,
            'show_in_menu' => false, // Added as submenu of WooCommerce
            'supports'     => ['title', 'custom-fields'],
            'capability_type' => 'post',
            'capabilities' => [
                'create_posts' => 'manage_woocommerce',
            ],
            'map_meta_cap' => true,
            'menu_icon'    => 'dashicons-money-alt',
        ]);
    }

    /**
     * Register meta boxes.
     */
    public static function add_meta_boxes() {
        add_meta_box(
            'koux_payment_details',
            'Detalles del Pago',
            [__CLASS__, 'render_meta_box'],
            self::POST_TYPE,
            'normal',
            'high'
        );

        add_meta_box(
            'koux_payment_actions',
            'Acciones',
            [__CLASS__, 'render_actions_box'],
            self::POST_TYPE,
            'side',
            'high'
        );
    }

    /**
     * Render the details meta box.
     */
    public static function render_meta_box($post) {
        wp_nonce_field('koux_payment_meta', 'koux_payment_nonce');

        $fields = [
            '_koux_payment_provider'     => ['Proveedor', 'text'],
            '_koux_payment_cuit'         => ['CUIT', 'text'],
            '_koux_payment_amount'       => ['Monto', 'number'],
            '_koux_payment_due_date'     => ['Fecha de Vencimiento', 'date'],
            '_koux_payment_status'       => [
                'Estado',
                'select',
                [
                    'pending'   => 'Pendiente',
                    'paid'      => 'Pagado',
                    'cancelled' => 'Cancelado',
                    'overdue'   => 'Vencido',
                ],
            ],
            '_koux_payment_paid_date'    => ['Fecha de Pago', 'datetime-local'],
            '_koux_payment_type'         => [
                'Tipo',
                'select',
                [
                    'service'  => 'Servicio',
                    'supplier' => 'Proveedor/Insumo',
                ],
            ],
            '_koux_payment_is_light'     => ['Es factura de luz?', 'checkbox'],
            '_koux_payment_kwh'          => ['Consumo kWh', 'number'],
            '_koux_payment_is_recurring' => ['Es gasto recurrente?', 'checkbox'],
            '_koux_payment_invoice_id'   => ['ID Comprobante (Django)', 'number'],
        ];

        echo '<table class="form-table">';
        foreach ($fields as $key => $config) {
            $value = get_post_meta($post->ID, $key, true);
            echo '<tr>';
            echo '<th><label for="' . esc_attr($key) . '">' . esc_html($config[0]) . '</label></th>';
            echo '<td>';
            if ($config[1] === 'select') {
                echo '<select name="' . esc_attr($key) . '" id="' . esc_attr($key) . '">';
                foreach ($config[2] as $opt_val => $opt_label) {
                    $selected = selected($value, $opt_val, false);
                    echo '<option value="' . esc_attr($opt_val) . '" ' . $selected . '>' . esc_html($opt_label) . '</option>';
                }
                echo '</select>';
            } elseif ($config[1] === 'checkbox') {
                echo '<input type="checkbox" name="' . esc_attr($key) . '" id="' . esc_attr($key) . '" value="1" ' . checked($value, '1', false) . ' />';
            } else {
                $type = $config[1];
                echo '<input type="' . esc_attr($type) . '" name="' . esc_attr($key) . '" id="' . esc_attr($key) . '" value="' . esc_attr($value) . '" class="regular-text" />';
            }
            echo '</td></tr>';
        }
        echo '</table>';
    }

    /**
     * Render the actions meta box.
     */
    public static function render_actions_box($post) {
        $status = get_post_meta($post->ID, '_koux_payment_status', true);

        echo '<div style="text-align:center;">';
        echo '<p><strong>Estado actual:</strong> ';
        echo '<span class="koux-payment-status koux-status-' . esc_attr($status) . '">' . esc_html(ucfirst($status)) . '</span></p>';

        if ($status !== 'paid' && $status !== 'cancelled') {
            $mark_url = admin_url('admin-post.php?action=koux_payment_mark_paid&post_id=' . $post->ID);
            $mark_url = wp_nonce_url($mark_url, 'koux_mark_paid_' . $post->ID);
            echo '<a href="' . esc_url($mark_url) . '" class="button button-primary" style="background:#22c55e;border-color:#16a34a;">';
            echo '✓ Marcar como Pagado</a>';
        }
        echo '</div>';

        // CSS for status badges
        echo '<style>
            .koux-payment-status {
                display:inline-block; padding:3px 10px; border-radius:4px;
                font-weight:600; font-size:12px;
            }
            .koux-status-pending { background:#fef3c7; color:#92400e; }
            .koux-status-paid { background:#d1fae5; color:#065f46; }
            .koux-status-cancelled { background:#fce4ec; color:#c62828; }
            .koux-status-overdue { background:#fce4ec; color:#b71c1c; }
        </style>';
    }

    /**
     * Save meta fields.
     */
    public static function save_meta($post_id, $post) {
        if (!isset($_POST['koux_payment_nonce']) || !wp_verify_nonce($_POST['koux_payment_nonce'], 'koux_payment_meta')) {
            return;
        }
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }
        if (!current_user_can('manage_woocommerce')) {
            return;
        }

        $fields = [
            '_koux_payment_provider', '_koux_payment_cuit',
            '_koux_payment_amount', '_koux_payment_due_date',
            '_koux_payment_status', '_koux_payment_paid_date',
            '_koux_payment_type', '_koux_payment_kwh',
            '_koux_payment_invoice_id',
        ];

        foreach ($fields as $key) {
            if (isset($_POST[$key])) {
                update_post_meta($post_id, $key, sanitize_text_field($_POST[$key]));
            }
        }

        // Checkboxes
        foreach (['_koux_payment_is_light', '_koux_payment_is_recurring'] as $key) {
            update_post_meta($post_id, $key, isset($_POST[$key]) ? '1' : '0');
        }
    }

    /**
     * Handle the "Mark as Paid" action.
     */
    public static function handle_mark_paid() {
        $post_id = intval($_GET['post_id'] ?? 0);
        if (!$post_id) {
            wp_die('ID de orden inválido.');
        }

        if (!wp_verify_nonce($_GET['_wpnonce'] ?? '', 'koux_mark_paid_' . $post_id)) {
            wp_die('Nonce inválido.');
        }

        if (!current_user_can('manage_woocommerce')) {
            wp_die('No autorizado.');
        }

        update_post_meta($post_id, '_koux_payment_status', 'paid');
        update_post_meta($post_id, '_koux_payment_paid_date', current_time('mysql'));

        wp_redirect(admin_url('edit.php?post_type=' . self::POST_TYPE . '&mark=paid'));
        exit;
    }

    /**
     * Custom admin columns.
     */
    public static function custom_columns($columns) {
        return [
            'cb'          => '<input type="checkbox" />',
            'title'       => 'Orden',
            'provider'    => 'Proveedor',
            'amount'      => 'Monto',
            'due_date'    => 'Vencimiento',
            'status'      => 'Estado',
            'type'        => 'Tipo',
            'date'        => 'Creada',
        ];
    }

    /**
     * Custom column content.
     */
    public static function custom_column_content($column, $post_id) {
        switch ($column) {
            case 'provider':
                echo esc_html(get_post_meta($post_id, '_koux_payment_provider', true));
                break;
            case 'amount':
                $amount = floatval(get_post_meta($post_id, '_koux_payment_amount', true));
                echo '$' . number_format($amount, 2, ',', '.');
                break;
            case 'due_date':
                $date = get_post_meta($post_id, '_koux_payment_due_date', true);
                if ($date) {
                    echo esc_html(date('d/m/Y', strtotime($date)));
                }
                break;
            case 'status':
                $status = get_post_meta($post_id, '_koux_payment_status', true);
                $labels = [
                    'pending'   => 'Pendiente',
                    'paid'      => 'Pagado',
                    'cancelled' => 'Cancelado',
                    'overdue'   => 'Vencido',
                ];
                $label = $labels[$status] ?? ucfirst($status);
                echo '<span class="koux-payment-status koux-status-' . esc_attr($status) . '">' . esc_html($label) . '</span>';
                break;
            case 'type':
                $type = get_post_meta($post_id, '_koux_payment_type', true);
                $types = ['service' => '🔌 Servicio', 'supplier' => '📦 Insumo'];
                echo $types[$type] ?? esc_html($type);
                break;
        }
    }

    /**
     * Sortable columns.
     */
    public static function sortable_columns($columns) {
        $columns['amount'] = 'amount';
        $columns['due_date'] = 'due_date';
        $columns['status'] = 'status';
        return $columns;
    }

    /**
     * Check for overdue payments and update their status.
     * Called from WP-Cron.
     */
    public static function check_overdue() {
        $posts = get_posts([
            'post_type'      => self::POST_TYPE,
            'posts_per_page' => -1,
            'meta_query'     => [
                'relation' => 'AND',
                [
                    'key'   => '_koux_payment_status',
                    'value' => 'pending',
                ],
                [
                    'key'     => '_koux_payment_due_date',
                    'value'   => current_time('Y-m-d'),
                    'compare' => '<',
                    'type'    => 'DATE',
                ],
            ],
        ]);

        foreach ($posts as $post) {
            update_post_meta($post->ID, '_koux_payment_status', 'overdue');
        }
    }

    /**
     * Create a payment order from an invoice processing result.
     *
     * @param array $deepseek_result  DeepSeek JSON data
     * @param array $process_result   Processor result
     * @return int|null  Post ID of created payment order
     */
    public function create_from_invoice($deepseek_result, $process_result) {
        $title = sprintf(
            '%s — $%.2f',
            $deepseek_result['proveedor'] ?? 'Proveedor',
            floatval($deepseek_result['total'] ?? 0)
        );

        $post_data = [
            'post_title'   => $title,
            'post_type'    => self::POST_TYPE,
            'post_status'  => 'publish',
            'post_author'  => get_current_user_id() ?: 1,
        ];

        $post_id = wp_insert_post($post_data);
        if (!$post_id || is_wp_error($post_id)) {
            return null;
        }

        // Set meta fields
        $meta = [
            '_koux_payment_provider'     => $deepseek_result['proveedor'] ?? '',
            '_koux_payment_cuit'         => $deepseek_result['cuit_proveedor'] ?? '',
            '_koux_payment_amount'       => floatval($deepseek_result['total'] ?? 0),
            '_koux_payment_due_date'     => $deepseek_result['fecha_vencimiento'] ?? '',
            '_koux_payment_status'       => 'pending',
            '_koux_payment_paid_date'    => '',
            '_koux_payment_type'         => $deepseek_result['tipo_documento'] === 'supplier_invoice' ? 'supplier' : 'service',
            '_koux_payment_is_light'     => !empty($deepseek_result['es_factura_luz']) ? '1' : '0',
            '_koux_payment_kwh'          => strval($deepseek_result['consumo_kwh'] ?? ''),
            '_koux_payment_is_recurring' => '1',
            '_koux_payment_invoice_id'   => strval($process_result['comprobante_id'] ?? ''),
        ];

        foreach ($meta as $key => $value) {
            update_post_meta($post_id, $key, $value);
        }

        return $post_id;
    }
}
