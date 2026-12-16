<?php
/**
 * Koux Invoice Admin — Admin UI for the Invoice Automation module.
 *
 * Provides:
 *   - 📄 Facturas: unified workspace (stats + queue + processing)
 *   - 💳 Pagos: embedded payment list with quick actions
 *   - ⚙️ Configuración: accordion with IMAP accounts, rules, settings
 *
 * @package KouxFlexible_WC_Integration
 */

if (!defined('ABSPATH')) {
    exit;
}

class Koux_Invoice_Admin {

    /**
     * Register admin hooks.
     */
    public static function init() {
        // AJAX handlers (admin-side)
        add_action('wp_ajax_koux_process_deepseek', [__CLASS__, 'ajax_process_deepseek']);
        add_action('wp_ajax_koux_generate_prompt', [__CLASS__, 'ajax_generate_prompt']);
        add_action('wp_ajax_koux_process_json', [__CLASS__, 'ajax_process_json']);
        add_action('wp_ajax_koux_mark_payment_paid', [__CLASS__, 'ajax_mark_payment_paid']);
        add_action('wp_ajax_koux_create_rule_quick', [__CLASS__, 'ajax_create_rule_quick']);
        add_action('wp_ajax_koux_browse_inbox', [__CLASS__, 'ajax_browse_inbox']);
        add_action('wp_ajax_koux_add_email_to_queue', [__CLASS__, 'ajax_add_email_to_queue']);
        add_action('wp_ajax_koux_add_emails_batch_to_queue', [__CLASS__, 'ajax_add_emails_batch_to_queue']);
        add_action('wp_ajax_koux_process_inbox_emails', [__CLASS__, 'ajax_process_inbox_emails']);

        // Admin POST handlers
        add_action('admin_post_koux_imap_save', [__CLASS__, 'handle_imap_save']);
        add_action('admin_post_koux_imap_delete', [__CLASS__, 'handle_imap_delete']);
        add_action('admin_post_koux_rule_save', [__CLASS__, 'handle_rule_save']);
        add_action('admin_post_koux_rule_delete', [__CLASS__, 'handle_rule_delete']);
        add_action('admin_post_koux_invoice_retry', [__CLASS__, 'handle_retry']);
        add_action('admin_post_koux_process_prompt', [__CLASS__, 'handle_process_prompt']);
        add_action('admin_post_koux_invoice_manual_upload', [__CLASS__, 'handle_manual_upload']);

        // Styles
        add_action('admin_enqueue_scripts', [__CLASS__, 'enqueue_styles']);
    }

    /**
     * Enqueue admin styles (inline, no external files).
     */
    public static function enqueue_styles($hook) {
        // Hook can be: koux-flexible-sync (main plugin page) or edit.php?post_type=koux_payment
        if (strpos($hook, 'koux-flexible-sync') === false && strpos($hook, 'koux_payment') === false && strpos($hook, 'post.php') === false) {
            return;
        }
        echo '<style>
            .koux-admin-wrap { max-width:100%; }
            .koux-admin-wrap .form-table th { width:200px; color: #94a3b8 !important; }
            .koux-status-badge {
                display:inline-block; padding:3px 10px; border-radius:6px;
                font-size:11px; font-weight:700; text-transform:uppercase; letter-spacing:0.5px;
            }
            .koux-status-pending { background:rgba(245, 158, 11, 0.15); color:#f59e0b; border: 1px solid rgba(245, 158, 11, 0.3); }
            .koux-status-processing { background:rgba(59, 130, 246, 0.15); color:#3b82f6; border: 1px solid rgba(59, 130, 246, 0.3); }
            .koux-status-done { background:rgba(16, 185, 129, 0.15); color:#10b981; border: 1px solid rgba(16, 185, 129, 0.3); }
            .koux-status-error { background:rgba(244, 63, 94, 0.15); color:#f43f5e; border: 1px solid rgba(244, 63, 94, 0.3); }
            .koux-status-skipped { background:rgba(100, 116, 139, 0.15); color:#94a3b8; border: 1px solid rgba(100, 116, 139, 0.3); }
            .koux-status-paid { background:rgba(16, 185, 129, 0.15); color:#10b981; border: 1px solid rgba(16, 185, 129, 0.3); }
            .koux-status-overdue { background:rgba(244, 63, 94, 0.15); color:#f43f5e; border: 1px solid rgba(244, 63, 94, 0.3); }
            .koux-dashboard-card {
                background:#121424; border:1px solid rgba(255,255,255,0.08); border-radius:14px;
                padding:20px; margin-bottom:16px; display:inline-block;
                min-width:180px; margin-right:12px; box-shadow: 0 4px 16px rgba(0,0,0,0.25);
            }
            .koux-dashboard-card h3 { margin:0 0 6px 0; font-size:13px; color:#94a3b8 !important; font-weight:600; }
            .koux-dashboard-card .value { font-size:26px; font-weight:800; color:#00d4aa; }
            .koux-dashboard-card .sub { font-size:11px; color:#64748b; }
            .koux-nav-tab-wrapper { margin-bottom:16px; border-bottom: 1px solid rgba(255,255,255,0.1); }
            .koux-action-bar {
                background:#121424; border:1px solid rgba(255,255,255,0.08); border-radius:14px;
                padding:20px; margin:16px 0; box-shadow: 0 4px 16px rgba(0,0,0,0.25);
            }
            .koux-action-bar textarea {
                width:100%; min-height:120px; font-family:monospace; font-size:12px; background:#1a1d30 !important; color:#ffffff !important; border:1px solid rgba(255,255,255,0.15) !important; border-radius:8px !important; padding:10px !important;
            }
            .koux-action-bar .koux-btn-row { margin-bottom:10px; }
            .koux-action-bar .koux-btn-row .button { margin-right:8px; }
            .koux-toggle-section { margin:12px 0; }
            .koux-toggle-section summary {
                cursor:pointer; font-weight:600; padding:10px 14px;
                background:#16192e; color:#00d4aa; border-radius:8px; font-size:14px; border:1px solid rgba(255,255,255,0.08);
            }
            .koux-toggle-section summary:hover { background:#1e223c; }
            .koux-toggle-section .koux-toggle-content {
                padding:16px; background:#121424; border:1px solid rgba(255,255,255,0.08); border-top:none;
                border-radius:0 0 12px 12px;
            }
            .koux-spinner { display:none; }
            .koux-result-item {
                padding:8px 12px; margin:6px 0; border-radius:6px;
                font-size:12px; font-weight:600;
            }
            .koux-result-item.success { background:rgba(16, 185, 129, 0.15); color:#10b981; border:1px solid rgba(16, 185, 129, 0.3); }
            .koux-result-item.error { background:rgba(244, 63, 94, 0.15); color:#f43f5e; border:1px solid rgba(244, 63, 94, 0.3); }
            .koux-prompt-textarea { display:none; }
            .koux-json-textarea { display:block; }
            .koux-config-section {
                border:1px solid rgba(255,255,255,0.08); border-radius:12px; margin-bottom:14px; overflow:hidden; background:#121424;
            }
            .koux-config-section summary {
                cursor:pointer; font-weight:700; padding:12px 16px;
                background:#16192e; color:#00d4aa; font-size:14px;
            }
            .koux-config-section summary:hover { background:#1e223c; }
            .koux-config-section .koux-config-body {
                padding:16px; border-top:1px solid rgba(255,255,255,0.08); background:#121424;
            }
            .koux-table-wrap { overflow-x:auto; }
            .koux-table-wrap table { margin-top:8px; }
            .koux-process-btn { font-size:11px; min-height:28px; line-height:26px; }
            .koux-process-btn:disabled { opacity:0.6; cursor:not-allowed; }
            .koux-row-spinner { display:none; vertical-align:middle; margin-left:4px; }
            .koux-rule-form-row td { padding:10px 14px !important; background:#16192e !important; }
            .koux-inline-rule-form { font-size:13px; }
            .koux-inline-rule-form label { display:inline-flex; align-items:center; gap:4px; white-space:nowrap; }
            .koux-inline-rule-form select, .koux-inline-rule-form input { margin:0 2px; }
            .koux-create-rule { font-size:11px; }
            #koux-inbox-table td { max-width:250px; overflow:hidden; }
            #koux-inbox-table .koux-inbox-add-queue { font-size:11px; }
            #koux-inbox-table .koux-inbox-create-rule { font-size:11px; }
            #koux-config-inbox-table td { max-width:250px; overflow:hidden; }
            #koux-config-inbox-table .koux-inbox-cb-header { width:30px; }
            #koux-config-inbox-table .koux-inbox-cb { width:30px; }
            .koux-inbox-batch-bar { margin-top:12px; padding:12px 16px; background:#121424; border:1px solid rgba(255,255,255,0.08); border-radius:10px; display:flex; gap:8px; align-items:center; flex-wrap:wrap; }
        </style>';
    }

    // ═══════════════════════════════════════════════════════════
    //  INLINE PAGE (integrated into main plugin tab)
    // ═══════════════════════════════════════════════════════════

    /**
     * Render invoice admin content inline (integrated into main plugin page).
     * No <h1>/<nav> wrapper — those come from the main plugin's render_page().
     */
    public static function render_inline_page() {
        if (!current_user_can('manage_woocommerce')) {
            return;
        }

        $base_url = 'admin.php?page=koux-flexible-sync&tab=invoices';
        $tab = sanitize_text_field($_GET['invoice_tab'] ?? 'facturas');

        // Check for transient notifications
        $processed = get_transient('koux_prompt_result');
        delete_transient('koux_prompt_result');
        ?>
        <div class="koux-admin-wrap" style="margin-top:10px;">
            <?php if ($processed): ?>
            <div class="notice notice-<?php echo $processed['ok'] ? 'success' : 'warning'; ?> is-dismissible">
                <p><strong>✅ Procesadas: <?php echo intval($processed['parsed']); ?></strong>
                <?php if (!empty($processed['errors'])): ?>
                    | ⚠️ Errores: <?php echo intval($processed['errors']); ?>
                <?php endif; ?></p>
            </div>
            <?php endif; ?>

            <?php if (!empty($_GET['saved'])): ?>
                <div class="notice notice-success is-dismissible"><p>✅ Guardado correctamente.</p></div>
            <?php endif; ?>
            <?php if (!empty($_GET['deleted'])): ?>
                <div class="notice notice-success is-dismissible"><p>🗑️ Eliminado correctamente.</p></div>
            <?php endif; ?>
            <?php if (!empty($_GET['uploaded'])): ?>
                <div class="notice notice-success is-dismissible"><p>📥 Factura agregada a la cola.</p></div>
            <?php endif; ?>
            <?php if (!empty($_GET['retry'])): ?>
                <div class="notice notice-success is-dismissible"><p>🔄 Facturas con error reprocesadas.</p></div>
            <?php endif; ?>
            <?php if (!empty($_GET['mark'])): ?>
                <div class="notice notice-success is-dismissible"><p>✅ Pago marcado como realizado.</p></div>
            <?php endif; ?>

            <nav class="nav-tab-wrapper" style="margin-bottom:16px;">
                <a href="<?php echo $base_url; ?>&invoice_tab=facturas"
                   class="nav-tab <?php echo $tab === 'facturas' ? 'nav-tab-active' : ''; ?>">
                   📄 Facturas</a>
                <a href="<?php echo $base_url; ?>&invoice_tab=pagos"
                   class="nav-tab <?php echo $tab === 'pagos' ? 'nav-tab-active' : ''; ?>">
                   💳 Pagos</a>
                <a href="<?php echo $base_url; ?>&invoice_tab=config"
                   class="nav-tab <?php echo $tab === 'config' ? 'nav-tab-active' : ''; ?>">
                   ⚙️ Configuración</a>
            </nav>

            <?php
            switch ($tab) {
                case 'pagos':
                    self::render_pagos_tab();
                    break;
                case 'config':
                    self::render_config_tab();
                    break;
                default:
                    self::render_facturas_tab();
                    break;
            }
            ?>
        </div>
        <?php
    }

    // ═══════════════════════════════════════════════════════════
    //  TAB 1: 📄 FACTURAS (unified workspace)
    // ═══════════════════════════════════════════════════════════

    private static function render_facturas_tab() {
        global $wpdb;
        $queue_table = $wpdb->prefix . 'koux_invoice_queue';
        $imap_table = $wpdb->prefix . 'koux_imap_accounts';

        // Stats
        $total_processed = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$queue_table} WHERE status = 'done'");
        $total_pending = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$queue_table} WHERE status IN ('pending','processing')");
        $total_errors = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$queue_table} WHERE status = 'error'");
        $active_accounts = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$imap_table} WHERE is_active = 1");

        // Payment stats
        $pending_payments = get_posts([
            'post_type'      => Koux_Payment_Manager::POST_TYPE,
            'posts_per_page' => -1,
            'meta_key'       => '_koux_payment_status',
            'meta_value'     => 'pending',
            'fields'         => 'ids',
        ]);
        $overdue_payments = get_posts([
            'post_type'      => Koux_Payment_Manager::POST_TYPE,
            'posts_per_page' => -1,
            'meta_key'       => '_koux_payment_status',
            'meta_value'     => 'overdue',
            'fields'         => 'ids',
        ]);

        // Queue filter + pagination
        $status_filter = sanitize_text_field($_GET['q_status'] ?? '');
        $where = '';
        if ($status_filter) {
            $where = $wpdb->prepare("WHERE q.status = %s", $status_filter);
        }

        $per_page = 50;
        $current_page = max(1, intval($_GET['paged'] ?? 1));
        $offset = ($current_page - 1) * $per_page;

        $total_items = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$queue_table} q
             LEFT JOIN {$wpdb->prefix}koux_email_rules r ON r.id = q.matched_rule_id
             {$where}"
        );
        $total_pages = max(1, ceil($total_items / $per_page));

        $items = $wpdb->get_results(
            "SELECT q.*, COALESCE(r.rule_name, '') as rule_name
             FROM {$queue_table} q
             LEFT JOIN {$wpdb->prefix}koux_email_rules r ON r.id = q.matched_rule_id
             {$where}
             ORDER BY q.created_at DESC
             LIMIT {$per_page} OFFSET {$offset}"
        );

        $last_processed = $wpdb->get_row("SELECT * FROM {$queue_table} WHERE status = 'done' ORDER BY processed_at DESC LIMIT 1");

        // Helper to build pagination links
        $base_q = '?page=koux-flexible-sync&tab=invoices&invoice_tab=facturas';
        if ($status_filter) {
            $base_q .= '&q_status=' . urlencode($status_filter);
        }
        ?>
        <div style="margin-top:8px;">
            <!-- Stats Cards -->
            <div>
                <div class="koux-dashboard-card">
                    <h3>Cuentas IMAP</h3>
                    <div class="value"><?php echo $active_accounts; ?></div>
                    <div class="sub">activas</div>
                </div>
                <div class="koux-dashboard-card">
                    <h3>Procesadas</h3>
                    <div class="value"><?php echo $total_processed; ?></div>
                    <div class="sub">facturas</div>
                </div>
                <div class="koux-dashboard-card">
                    <h3>Pendientes / Errores</h3>
                    <div class="value" style="<?php echo $total_errors > 0 ? 'color:#dc2626;' : ''; ?>">
                        <?php echo $total_pending; ?> / <?php echo $total_errors; ?>
                    </div>
                    <div class="sub">en cola</div>
                </div>
                <div class="koux-dashboard-card">
                    <h3>Pagos Pendientes</h3>
                    <div class="value"><?php echo count($pending_payments); ?></div>
                    <div class="sub" style="<?php echo count($overdue_payments) > 0 ? 'color:#dc2626;' : ''; ?>">
                        <?php echo count($overdue_payments); ?> vencidos
                    </div>
                </div>
            </div>

            <!-- Last processed info -->
            <?php if ($last_processed): ?>
            <p class="description" style="margin-bottom:8px;">
                <strong>Última procesada:</strong>
                <?php echo esc_html($last_processed->email_from); ?> —
                <?php echo esc_html($last_processed->email_subject); ?>
                (<?php echo esc_html($last_processed->processed_at); ?>)
            </p>
            <?php endif; ?>

            <!-- Filter buttons -->
            <div style="margin-bottom:10px;">
                <a href="?page=koux-flexible-sync&tab=invoices&invoice_tab=facturas"
                   class="button button-small <?php echo empty($status_filter) ? 'button-primary' : ''; ?>">Todas</a>
                <a href="?page=koux-flexible-sync&tab=invoices&invoice_tab=facturas&q_status=pending"
                   class="button button-small <?php echo $status_filter === 'pending' ? 'button-primary' : ''; ?>">Pendientes</a>
                <a href="?page=koux-flexible-sync&tab=invoices&invoice_tab=facturas&q_status=done"
                   class="button button-small <?php echo $status_filter === 'done' ? 'button-primary' : ''; ?>">Procesadas</a>
                <a href="?page=koux-flexible-sync&tab=invoices&invoice_tab=facturas&q_status=error"
                   class="button button-small <?php echo $status_filter === 'error' ? 'button-primary' : ''; ?>">Errores</a>
                <a href="?page=koux-flexible-sync&tab=invoices&invoice_tab=facturas&q_status=skipped"
                   class="button button-small <?php echo $status_filter === 'skipped' ? 'button-primary' : ''; ?>">Omitidas</a>
            </div>

            <!-- Pagination: top -->
            <div class="tablenav top" style="margin-bottom:6px;">
                <div class="tablenav-pages">
                    <span class="displaying-num"><?php echo $total_items; ?> items</span>
                    <?php if ($total_pages > 1): ?>
                    <span class="pagination-links">
                        <?php if ($current_page > 1): ?>
                        <a class="prev-page button button-small" href="<?php echo $base_q; ?>&paged=<?php echo $current_page - 1; ?>">← Anterior</a>
                        <?php endif; ?>
                        <span class="paging-input">Página <?php echo $current_page; ?> de <?php echo $total_pages; ?></span>
                        <?php if ($current_page < $total_pages): ?>
                        <a class="next-page button button-small" href="<?php echo $base_q; ?>&paged=<?php echo $current_page + 1; ?>">Siguiente →</a>
                        <?php endif; ?>
                    </span>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Queue table -->
            <div class="koux-table-wrap">
                <table class="widefat striped" id="koux-queue-table">
                    <thead>
                        <tr>
                            <th style="width:30px;"><input type="checkbox" id="koux-select-all-facturas" checked /></th>
                            <th>De</th>
                            <th>Asunto</th>
                            <th>Tipo</th>
                            <th>Regla</th>
                            <th>Estado</th>
                            <th>Fecha</th>
                            <th style="width:160px;">Error</th>
                            <th style="width:200px;">Acción</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($items)): ?>
                        <tr><td colspan="9">No hay facturas en la cola.</td></tr>
                        <?php else: ?>
                            <?php foreach ($items as $item):
                                $email_domain = '';
                                $parts = explode('@', $item->email_from);
                                if (count($parts) === 2) {
                                    $email_domain = strtolower(trim($parts[1]));
                                }
                            ?>
                            <tr id="koux-row-<?php echo $item->id; ?>">
                                <td><input type="checkbox" name="koux_item" value="<?php echo $item->id; ?>"
                                    class="koux-item-cb" <?php echo in_array($item->status, ['pending', 'error']) ? 'checked' : ''; ?>
                                    <?php echo in_array($item->status, ['done', 'skipped']) ? 'disabled' : ''; ?> /></td>
                                <td style="max-width:120px;overflow:hidden;"><?php echo esc_html($item->email_from); ?></td>
                                <td style="max-width:180px;overflow:hidden;"><?php echo esc_html(mb_substr($item->email_subject, 0, 60)); ?></td>
                                <td><?php echo esc_html($item->invoice_type ?: '—'); ?></td>
                                <td style="white-space:nowrap;">
                                    <?php if (!empty($item->rule_name)): ?>
                                        <span style="color:#059669;font-weight:500;"><?php echo esc_html($item->rule_name); ?></span>
                                    <?php else: ?>
                                        <button type="button" class="button button-small koux-create-rule"
                                                data-item-id="<?php echo $item->id; ?>"
                                                data-email-domain="<?php echo esc_attr($email_domain); ?>"
                                                data-email-from="<?php echo esc_attr($item->email_from); ?>">
                                            + Crear Regla
                                        </button>
                                    <?php endif; ?>
                                </td>
                                <td><span class="koux-status-badge koux-status-<?php echo esc_attr($item->status); ?>"><?php echo esc_html($item->status); ?></span></td>
                                <td style="white-space:nowrap;"><?php echo esc_html($item->created_at ? date_i18n('d/m H:i', strtotime($item->created_at)) : ''); ?></td>
                                <td style="max-width:160px;overflow:hidden;color:#dc2626;font-size:11px;">
                                    <?php echo esc_html($item->error_message ?: ''); ?>
                                </td>
                                <td style="white-space:nowrap;">
                                    <?php if (in_array($item->status, ['pending', 'error'])): ?>
                                    <button type="button" class="button button-small koux-process-single"
                                            data-item-id="<?php echo $item->id; ?>">
                                        ⚡ Procesar
                                    </button>
                                    <span class="koux-row-spinner" id="koux-spinner-<?php echo $item->id; ?>">
                                        <span class="spinner is-active" style="float:none;margin:0;"></span>
                                    </span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <!-- Inline rule creation form (hidden by default) -->
                            <tr id="koux-rule-form-<?php echo $item->id; ?>" class="koux-rule-form-row" style="display:none;">
                                <td colspan="9">
                                    <div class="koux-inline-rule-form">
                                        <strong>+ Crear regla para:</strong>
                                        <span style="color:#1d4ed8;"><?php echo esc_html($email_domain); ?></span>
                                        <span class="description">(<?php echo esc_html($item->email_from); ?>)</span>
                                        <div style="margin-top:8px;display:flex;gap:12px;align-items:flex-end;flex-wrap:wrap;">
                                            <input type="hidden" class="koux-rule-domain" value="<?php echo esc_attr($email_domain); ?>" />
                                            <input type="hidden" class="koux-rule-from" value="<?php echo esc_attr($item->email_from); ?>" />
                                            <label>
                                                Nombre: <input type="text" class="koux-rule-name regular-text"
                                                    value="Regla para <?php echo esc_attr($email_domain); ?>"
                                                    style="width:220px;" placeholder="Ej: Edesur" />
                                            </label>
                                            <label>
                                                Tipo:
                                                <select class="koux-rule-type">
                                                    <option value="auto">Auto-detectar</option>
                                                    <option value="service" selected>Servicio</option>
                                                    <option value="supplier">Proveedor/Insumo</option>
                                                </select>
                                            </label>
                                            <label class="koux-rule-service-label">
                                                Servicio:
                                                <select class="koux-rule-service">
                                                    <option value="">— No aplica —</option>
                                                    <option value="luz" selected>Luz</option>
                                                    <option value="internet">Internet</option>
                                                    <option value="gas">Gas</option>
                                                    <option value="agua">Agua</option>
                                                    <option value="alquiler">Alquiler</option>
                                                    <option value="telefono">Teléfono</option>
                                                    <option value="otro">Otro</option>
                                                </select>
                                            </label>
                                            <button type="button" class="button button-primary koux-rule-save-btn">Guardar</button>
                                            <button type="button" class="button koux-rule-cancel-btn">Cancelar</button>
                                            <span class="koux-rule-spinner spinner" style="float:none;"></span>
                                        </div>
                                    </div>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <!-- Pagination: bottom -->
            <div class="tablenav bottom" style="margin-top:6px;">
                <div class="tablenav-pages">
                    <span class="displaying-num"><?php echo $total_items; ?> items</span>
                    <?php if ($total_pages > 1): ?>
                    <span class="pagination-links">
                        <?php if ($current_page > 1): ?>
                        <a class="prev-page button button-small" href="<?php echo $base_q; ?>&paged=<?php echo $current_page - 1; ?>">← Anterior</a>
                        <?php endif; ?>
                        <span class="paging-input">Página <?php echo $current_page; ?> de <?php echo $total_pages; ?></span>
                        <?php if ($current_page < $total_pages): ?>
                        <a class="next-page button button-small" href="<?php echo $base_q; ?>&paged=<?php echo $current_page + 1; ?>">Siguiente →</a>
                        <?php endif; ?>
                    </span>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Action Bar -->
            <div class="koux-action-bar" id="koux-action-bar">
                <p class="description" style="margin-bottom:8px;">
                    <strong>Items seleccionados:</strong> <span id="koux-selected-count">0</span>
                </p>

                <div class="koux-btn-row">
                    <button type="button" class="button button-primary" id="koux-btn-deepseek">
                        🚀 Procesar con DeepSeek
                    </button>
                    <button type="button" class="button" id="koux-btn-generate-prompt">
                        🤖 Generar Prompt
                    </button>
                </div>

                <!-- Spinner / results area -->
                <div id="koux-processing-result" style="margin:10px 0;display:none;"></div>

                <!-- Prompt display (shown after "Generar Prompt" is clicked) -->
                <div id="koux-prompt-area" class="koux-prompt-textarea" style="margin-top:10px;">
                    <p><strong>Prompt generado</strong> — copialo y pegalo en tu IA favorita (ChatGPT, Claude, etc.)</p>
                    <textarea id="koux-prompt-output" readonly style="width:100%;height:250px;font-family:monospace;font-size:12px;white-space:pre;"></textarea>
                    <p>
                        <button type="button" class="button" onclick="copyPrompt()">📋 Copiar Prompt</button>
                    </p>
                </div>

                <!-- JSON paste area -->
                <div id="koux-json-area" style="margin-top:10px;">
                    <p><strong>📥 Pegá acá el JSON que te devolvió la IA</strong></p>
                    <textarea id="koux-json-input" style="width:100%;height:180px;font-family:monospace;font-size:12px;"
                        placeholder='[
    {
        "id_ref": 1,
        "tipo_documento": "service_bill",
        "proveedor": "Edesur",
        "total": 5200.00
    }
]'></textarea>
                    <p>
                        <button type="button" class="button button-primary" id="koux-btn-process-json">
                            ⚡ Procesar JSON
                        </button>
                    </p>
                </div>
            </div>

            <!-- Manual upload (collapsible) -->
            <details class="koux-toggle-section" style="margin-top:16px;">
                <summary>📤 Subir factura manualmente</summary>
                <div class="koux-toggle-content">
                    <p class="description">Si no tenés configurado IMAP, podés pegar el texto de una factura directamente para que entre a la cola de procesamiento.</p>
                    <form method="post" action="<?php echo admin_url('admin-post.php'); ?>">
                        <input type="hidden" name="action" value="koux_invoice_manual_upload" />
                        <?php wp_nonce_field('koux_manual_upload', 'koux_manual_upload_nonce'); ?>
                        <table class="form-table">
                            <tr>
                                <th><label for="manual_from">Remitente</label></th>
                                <td><input type="text" name="manual_from" id="manual_from" class="regular-text" placeholder="proveedor@ejemplo.com" /></td>
                            </tr>
                            <tr>
                                <th><label for="manual_subject">Asunto</label></th>
                                <td><input type="text" name="manual_subject" id="manual_subject" class="regular-text" placeholder="Factura Nro 12345" /></td>
                            </tr>
                            <tr>
                                <th><label for="manual_text">Texto extraído de la factura</label></th>
                                <td><textarea name="manual_text" id="manual_text" style="width:100%;height:150px;" required></textarea></td>
                            </tr>
                        </table>
                        <p class="submit">
                            <button type="submit" class="button button-primary">📥 Agregar a la cola</button>
                        </p>
                    </form>
                </div>
            </details>

            <!-- 📬 Inbox browser -->
            <details class="koux-toggle-section" style="margin-top:16px;" id="koux-inbox-section">
                <summary>📬 Bandeja de entrada</summary>
                <div class="koux-toggle-content">
                    <p class="description">Conectate a tus cuentas IMAP para ver los emails disponibles, crear reglas de automatización y procesarlos.</p>
                    <div style="margin:12px 0;display:flex;gap:12px;align-items:flex-end;flex-wrap:wrap;">
                        <label>
                            <strong>Cuenta IMAP:</strong>
                            <select id="koux-inbox-account">
                                <option value="">— Seleccionar —</option>
                                <?php
                                $imap_accounts = $wpdb->get_results("SELECT id, name, host FROM {$imap_table} WHERE is_active = 1 ORDER BY name");
                                foreach ($imap_accounts as $acc):
                                ?>
                                <option value="<?php echo $acc->id; ?>"><?php echo esc_html($acc->name); ?> (<?php echo esc_html($acc->host); ?>)</option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <label>
                            <strong>Cantidad:</strong>
                            <select id="koux-inbox-limit">
                                <option value="10">10</option>
                                <option value="20" selected>20</option>
                                <option value="30">30</option>
                                <option value="50">50</option>
                            </select>
                        </label>
                        <button type="button" class="button button-primary" id="koux-btn-browse-inbox">
                            📥 Cargar bandeja
                        </button>
                        <span class="spinner" id="koux-inbox-spinner" style="float:none;"></span>
                    </div>

                    <div id="koux-inbox-results" style="display:none;">
                        <p><strong>Emails encontrados:</strong> <span id="koux-inbox-count">0</span></p>
                        <div class="koux-table-wrap">
                            <table class="widefat striped" id="koux-inbox-table">
                                <thead>
                                    <tr>
                                        <th>De</th>
                                        <th>Asunto</th>
                                        <th>Fecha</th>
                                        <th>Regla</th>
                                        <th style="width:240px;">Acción</th>
                                    </tr>
                                </thead>
                                <tbody id="koux-inbox-tbody">
                                    <tr><td colspan="5">Hacé clic en "Cargar bandeja" para ver los emails.</td></tr>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <div id="koux-inbox-error" class="notice notice-error inline" style="display:none;margin-top:10px;"></div>
                </div>
            </details>
        </div>

        <script>
        // Select all checkbox
        document.getElementById('koux-select-all-facturas')?.addEventListener('change', function() {
            document.querySelectorAll('.koux-item-cb:not(:disabled)').forEach(cb => cb.checked = this.checked);
            updateSelectedCount();
        });

        // Update selected count
        document.querySelectorAll('.koux-item-cb').forEach(cb => {
            cb.addEventListener('change', updateSelectedCount);
        });
        updateSelectedCount();

        function updateSelectedCount() {
            var count = document.querySelectorAll('.koux-item-cb:checked').length;
            var el = document.getElementById('koux-selected-count');
            if (el) el.textContent = count;
        }

        function getSelectedIds() {
            var cbs = document.querySelectorAll('.koux-item-cb:checked');
            return Array.from(cbs).map(function(cb) { return parseInt(cb.value); });
        }

        // Show result items
        function showResults(results) {
            var area = document.getElementById('koux-processing-result');
            area.style.display = 'block';
            area.innerHTML = '';
            results.forEach(function(r) {
                var div = document.createElement('div');
                div.className = 'koux-result-item ' + (r.ok ? 'success' : 'error');
                div.textContent = '#' + r.id_ref + ': ' + (r.ok ? '✅ ' + (r.comprobante_id ? 'Comprobante #' + r.comprobante_id : 'Procesado') : '❌ ' + r.error);
                area.appendChild(div);
            });
        }

        // ── Process with DeepSeek ──
        document.getElementById('koux-btn-deepseek')?.addEventListener('click', function() {
            var ids = getSelectedIds();
            if (ids.length === 0) { alert('Seleccioná al menos una factura.'); return; }
            if (!confirm('¿Procesar ' + ids.length + ' factura(s) con DeepSeek?')) return;

            var btn = this;
            btn.disabled = true;
            btn.textContent = '⏳ Procesando...';

            var data = new FormData();
            data.append('action', 'koux_process_deepseek');
            data.append('items', JSON.stringify(ids));
            data.append('_ajax_nonce', '<?php echo wp_create_nonce('koux_ajax_nonce'); ?>');

            fetch(ajaxurl, { method: 'POST', body: data })
                .then(function(r) { return r.json(); })
                .then(function(resp) {
                    btn.disabled = false;
                    btn.textContent = '🚀 Procesar con DeepSeek';
                    if (resp.success) {
                        showResults(resp.data.results);
                        setTimeout(function() { location.reload(); }, 2000);
                    } else {
                        alert(resp.data ? resp.data.error : 'Error de conexión');
                    }
                })
                .catch(function() {
                    btn.disabled = false;
                    btn.textContent = '🚀 Procesar con DeepSeek';
                    alert('Error de conexión');
                });
        });

        // ── Generate Prompt ──
        document.getElementById('koux-btn-generate-prompt')?.addEventListener('click', function() {
            var ids = getSelectedIds();
            if (ids.length === 0) { alert('Seleccioná al menos una factura.'); return; }

            var btn = this;
            btn.disabled = true;
            btn.textContent = '⏳ Generando...';

            var data = new FormData();
            data.append('action', 'koux_generate_prompt');
            data.append('items', JSON.stringify(ids));
            data.append('_ajax_nonce', '<?php echo wp_create_nonce('koux_ajax_nonce'); ?>');

            fetch(ajaxurl, { method: 'POST', body: data })
                .then(function(r) { return r.json(); })
                .then(function(resp) {
                    btn.disabled = false;
                    btn.textContent = '🤖 Generar Prompt';
                    if (resp.success) {
                        var area = document.getElementById('koux-prompt-area');
                        var ta = document.getElementById('koux-prompt-output');
                        ta.value = resp.data.prompt;
                        area.style.display = 'block';
                        area.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    } else {
                        alert(resp.data ? resp.data.error : 'Error de conexión');
                    }
                })
                .catch(function() {
                    btn.disabled = false;
                    btn.textContent = '🤖 Generar Prompt';
                    alert('Error de conexión');
                });
        });

        // ── Process JSON ──
        document.getElementById('koux-btn-process-json')?.addEventListener('click', function() {
            var jsonInput = document.getElementById('koux-json-input').value.trim();
            if (!jsonInput) { alert('Pegá el JSON primero.'); return; }

            var btn = this;
            btn.disabled = true;
            btn.textContent = '⏳ Procesando...';

            var data = new FormData();
            data.append('action', 'koux_process_json');
            data.append('json_input', jsonInput);
            data.append('_ajax_nonce', '<?php echo wp_create_nonce('koux_ajax_nonce'); ?>');

            fetch(ajaxurl, { method: 'POST', body: data })
                .then(function(r) { return r.json(); })
                .then(function(resp) {
                    btn.disabled = false;
                    btn.textContent = '⚡ Procesar JSON';
                    if (resp.success) {
                        showResults(resp.data.results);
                        setTimeout(function() { location.reload(); }, 2000);
                    } else {
                        alert(resp.data ? resp.data.error : 'Error procesando JSON');
                    }
                })
                .catch(function() {
                    btn.disabled = false;
                    btn.textContent = '⚡ Procesar JSON';
                    alert('Error de conexión');
                });
        });

        function copyPrompt() {
            var ta = document.getElementById('koux-prompt-output');
            ta.select();
            navigator.clipboard.writeText(ta.value).then(function() {
                var btn = document.querySelector('#koux-prompt-area .button');
                var orig = btn.textContent;
                btn.textContent = '✅ Copiado!';
                setTimeout(function() { btn.textContent = orig; }, 2000);
            }).catch(function() {
                alert('Copiá manualmente (Ctrl+C)');
            });
        }

        // ── Per-row Process button ──
        document.querySelectorAll('.koux-process-single').forEach(function(btn) {
            btn.addEventListener('click', function() {
                var itemId = this.getAttribute('data-item-id');
                if (!confirm('¿Procesar esta factura con DeepSeek?')) return;

                this.disabled = true;
                this.textContent = '⏳';
                var spinner = document.getElementById('koux-spinner-' + itemId);
                if (spinner) spinner.style.display = 'inline';

                var data = new FormData();
                data.append('action', 'koux_process_deepseek');
                data.append('items', JSON.stringify([parseInt(itemId)]));
                data.append('_ajax_nonce', '<?php echo wp_create_nonce('koux_ajax_nonce'); ?>');

                fetch(ajaxurl, { method: 'POST', body: data })
                    .then(function(r) { return r.json(); })
                    .then(function(resp) {
                        if (resp.success) {
                            location.reload();
                        } else {
                            alert(resp.data ? resp.data.error : 'Error de conexión');
                            btn.disabled = false;
                            btn.textContent = '⚡ Procesar';
                            if (spinner) spinner.style.display = 'none';
                        }
                    })
                    .catch(function() {
                        alert('Error de conexión');
                        btn.disabled = false;
                        btn.textContent = '⚡ Procesar';
                        if (spinner) spinner.style.display = 'none';
                    });
            });
        });

        // ── Inline Rule Creation ──
        // Toggle the inline rule form when "Crear Regla" is clicked
        document.querySelectorAll('.koux-create-rule').forEach(function(btn) {
            btn.addEventListener('click', function() {
                var itemId = this.getAttribute('data-item-id');
                var formRow = document.getElementById('koux-rule-form-' + itemId);
                if (!formRow) return;

                // Toggle visibility
                var isVisible = formRow.style.display !== 'none';
                // Hide all other forms first
                document.querySelectorAll('.koux-rule-form-row').forEach(function(r) { r.style.display = 'none'; });
                // Reset all buttons text
                document.querySelectorAll('.koux-create-rule').forEach(function(b) { b.textContent = '+ Crear Regla'; });

                if (isVisible) {
                    formRow.style.display = 'none';
                    this.textContent = '+ Crear Regla';
                } else {
                    formRow.style.display = 'table-row';
                    this.textContent = '✕ Cancelar';
                }
            });
        });

        // Show/hide service field based on invoice type selection
        document.querySelectorAll('.koux-rule-type').forEach(function(sel) {
            sel.addEventListener('change', function() {
                var formRow = this.closest('.koux-inline-rule-form');
                if (!formRow) return;
                var serviceLabel = formRow.querySelector('.koux-rule-service-label');
                if (serviceLabel) {
                    serviceLabel.style.display = (this.value === 'service' || this.value === 'auto') ? '' : 'none';
                }
            });
        });

        // Cancel button
        document.querySelectorAll('.koux-rule-cancel-btn').forEach(function(btn) {
            btn.addEventListener('click', function() {
                var formRow = this.closest('.koux-rule-form-row');
                if (!formRow) return;
                formRow.style.display = 'none';
                // Find the corresponding "Crear Regla" button and reset its text
                var itemId = formRow.id.replace('koux-rule-form-', '');
                var createBtn = document.querySelector('.koux-create-rule[data-item-id="' + itemId + '"]');
                if (createBtn) createBtn.textContent = '+ Crear Regla';
            });
        });

        // Save button
        document.querySelectorAll('.koux-rule-save-btn').forEach(function(btn) {
            btn.addEventListener('click', function() {
                var formRow = this.closest('.koux-rule-form-row');
                if (!formRow) return;
                var form = formRow.querySelector('.koux-inline-rule-form');
                if (!form) return;

                var domain = form.querySelector('.koux-rule-domain').value;
                var from = form.querySelector('.koux-rule-from').value;
                var name = form.querySelector('.koux-rule-name').value.trim();
                var type = form.querySelector('.koux-rule-type').value;
                var service = form.querySelector('.koux-rule-service').value;

                if (!name) { alert('El nombre de la regla es requerido.'); return; }
                if (!domain) { alert('El dominio del email es requerido.'); return; }

                var spinner = form.querySelector('.koux-rule-spinner');
                if (spinner) spinner.classList.add('is-active');

                this.disabled = true;

                var data = new FormData();
                data.append('action', 'koux_create_rule_quick');
                data.append('domain', domain);
                data.append('from', from);
                data.append('name', name);
                data.append('type', type);
                data.append('service', service);
                data.append('_ajax_nonce', '<?php echo wp_create_nonce('koux_ajax_nonce'); ?>');

                fetch(ajaxurl, { method: 'POST', body: data })
                    .then(function(r) { return r.json(); })
                    .then(function(resp) {
                        if (resp.success) {
                            location.reload();
                        } else {
                            alert(resp.data ? resp.data.error : 'Error al crear regla');
                            btn.disabled = false;
                            if (spinner) spinner.classList.remove('is-active');
                        }
                    })
                    .catch(function() {
                        alert('Error de conexión');
                        btn.disabled = false;
                        if (spinner) spinner.classList.remove('is-active');
                    });
            });
        });

        // ── Inbox browser ──
        document.getElementById('koux-btn-browse-inbox')?.addEventListener('click', function() {
            var accountId = document.getElementById('koux-inbox-account').value;
            var limit = document.getElementById('koux-inbox-limit').value;
            if (!accountId) { alert('Seleccioná una cuenta IMAP.'); return; }

            var btn = this;
            btn.disabled = true;
            btn.textContent = '⏳ Cargando...';
            var spinner = document.getElementById('koux-inbox-spinner');
            if (spinner) spinner.classList.add('is-active');

            var resultsDiv = document.getElementById('koux-inbox-results');
            var errorDiv = document.getElementById('koux-inbox-error');
            if (resultsDiv) resultsDiv.style.display = 'none';
            if (errorDiv) errorDiv.style.display = 'none';

            var data = new FormData();
            data.append('action', 'koux_browse_inbox');
            data.append('account_id', accountId);
            data.append('limit', limit);
            data.append('_ajax_nonce', '<?php echo wp_create_nonce('koux_ajax_nonce'); ?>');

            fetch(ajaxurl, { method: 'POST', body: data })
                .then(function(r) { return r.json(); })
                .then(function(resp) {
                    btn.disabled = false;
                    btn.textContent = '📥 Cargar bandeja';
                    if (spinner) spinner.classList.remove('is-active');

                    if (resp.success) {
                        renderInboxEmails(resp.data.emails, resp.data.account_name);
                    } else {
                        if (errorDiv) {
                            errorDiv.textContent = resp.data ? resp.data.error : 'Error de conexión';
                            errorDiv.style.display = 'block';
                        }
                    }
                })
                .catch(function() {
                    btn.disabled = false;
                    btn.textContent = '📥 Cargar bandeja';
                    if (spinner) spinner.classList.remove('is-active');
                    if (errorDiv) {
                        errorDiv.textContent = 'Error de conexión al servidor.';
                        errorDiv.style.display = 'block';
                    }
                });
        });

        function renderInboxEmails(emails, accountName) {
            var resultsDiv = document.getElementById('koux-inbox-results');
            var tbody = document.getElementById('koux-inbox-tbody');
            var countEl = document.getElementById('koux-inbox-count');
            if (!resultsDiv || !tbody) return;

            if (countEl) countEl.textContent = emails.length + ' (' + (accountName || '') + ')';

            tbody.innerHTML = '';
            if (emails.length === 0) {
                tbody.innerHTML = '<tr><td colspan="5">No se encontraron emails.</td></tr>';
                resultsDiv.style.display = 'block';
                return;
            }

            emails.forEach(function(email) {
                var tr = document.createElement('tr');

                var domain = email.from && email.from.domain ? email.from.domain : '';
                var fromText = email.from && email.from.email ? email.from.email : '(desconocido)';
                var subject = email.subject || '(sin asunto)';
                var date = email.date || '';
                var hasRule = email.matched_rule && email.matched_rule.rule_name;
                var ruleName = hasRule ? email.matched_rule.rule_name : '';
                var uid = email.uid || 0;

                // From
                var tdFrom = document.createElement('td');
                tdFrom.style.maxWidth = '160px';
                tdFrom.style.overflow = 'hidden';
                tdFrom.textContent = fromText;
                tr.appendChild(tdFrom);

                // Subject
                var tdSubj = document.createElement('td');
                tdSubj.style.maxWidth = '250px';
                tdSubj.style.overflow = 'hidden';
                tdSubj.textContent = subject.length > 60 ? subject.substring(0, 60) + '...' : subject;
                tr.appendChild(tdSubj);

                // Date
                var tdDate = document.createElement('td');
                tdDate.style.whiteSpace = 'nowrap';
                if (date) {
                    var d = new Date(date.replace(' ', 'T') + 'Z');
                    tdDate.textContent = d.toLocaleDateString('es-AR', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' });
                }
                tr.appendChild(tdDate);

                // Rule
                var tdRule = document.createElement('td');
                tdRule.style.whiteSpace = 'nowrap';
                if (hasRule) {
                    var span = document.createElement('span');
                    span.style.color = '#059669';
                    span.style.fontWeight = '500';
                    span.textContent = ruleName;
                    tdRule.appendChild(span);
                } else {
                    // Create Rule button for inbox emails too
                    var createBtn = document.createElement('button');
                    createBtn.type = 'button';
                    createBtn.className = 'button button-small koux-inbox-create-rule';
                    createBtn.textContent = '+ Crear Regla';
                    createBtn.setAttribute('data-domain', domain);
                    createBtn.setAttribute('data-from', fromText);
                    tdRule.appendChild(createBtn);
                }
                tr.appendChild(tdRule);

                // Actions
                var tdAction = document.createElement('td');
                tdAction.style.whiteSpace = 'nowrap';

                if (domain) {
                    var addBtn = document.createElement('button');
                    addBtn.type = 'button';
                    addBtn.className = 'button button-small koux-inbox-add-queue';
                    addBtn.textContent = '📥 Agregar a cola';
                    addBtn.setAttribute('data-uid', uid);
                    addBtn.setAttribute('data-from', fromText);
                    addBtn.setAttribute('data-subject', subject);
                    addBtn.setAttribute('data-date', date);
                    addBtn.setAttribute('data-domain', domain);
                    tdAction.appendChild(addBtn);
                }

                tr.appendChild(tdAction);
                tbody.appendChild(tr);
            });

            resultsDiv.style.display = 'block';

            // Bind "Create Rule" buttons in inbox
            document.querySelectorAll('.koux-inbox-create-rule').forEach(function(btn) {
                btn.addEventListener('click', function() {
                    var domain = this.getAttribute('data-domain');
                    var from = this.getAttribute('data-from');
                    if (!domain) { alert('No se pudo determinar el dominio del remitente.'); return; }

                    // Pre-fill the rule creation form in the main facturas section
                    var inboxSection = document.getElementById('koux-inbox-section');
                    if (inboxSection) inboxSection.open = false;

                    // Scroll to the queue table
                    var queueTable = document.getElementById('koux-queue-table');
                    if (queueTable) queueTable.scrollIntoView({ behavior: 'smooth', block: 'start' });

                    // Trigger the "Crear Regla" flow for the first matching item in the queue
                    var existingBtn = document.querySelector('.koux-create-rule[data-email-domain="' + domain + '"]');
                    if (existingBtn) {
                        existingBtn.click();
                    } else {
                        alert('No hay emails de "' + domain + '" en la cola.\nCreá la regla desde ⚙️ Configuración.');
                    }
                });
            });

            // Bind "Add to Queue" buttons in inbox
            document.querySelectorAll('.koux-inbox-add-queue').forEach(function(btn) {
                btn.addEventListener('click', function() {
                    var fromText = this.getAttribute('data-from');
                    var subject = this.getAttribute('data-subject');
                    var date = this.getAttribute('data-date');
                    var domain = this.getAttribute('data-domain');

                    if (!confirm('¿Agregar el email de "' + fromText + '" a la cola de procesamiento?')) return;

                    var btnEl = this;
                    btnEl.disabled = true;
                    btnEl.textContent = '⏳';

                    var data = new FormData();
                    data.append('action', 'koux_add_email_to_queue');
                    data.append('email_from', fromText);
                    data.append('email_subject', subject);
                    data.append('email_date', date);
                    data.append('domain', domain);
                    data.append('_ajax_nonce', '<?php echo wp_create_nonce('koux_ajax_nonce'); ?>');

                    fetch(ajaxurl, { method: 'POST', body: data })
                        .then(function(r) { return r.json(); })
                        .then(function(resp) {
                            if (resp.success) {
                                btnEl.textContent = '✅ Agregado';
                                btnEl.style.color = '#059669';
                                setTimeout(function() { location.reload(); }, 1000);
                            } else {
                                alert(resp.data ? resp.data.error : 'Error al agregar');
                                btnEl.disabled = false;
                                btnEl.textContent = '📥 Agregar a cola';
                            }
                        })
                        .catch(function() {
                            alert('Error de conexión');
                            btnEl.disabled = false;
                            btnEl.textContent = '📥 Agregar a cola';
                        });
                });
            });
        }
        </script>
        <?php
    }

    // ═══════════════════════════════════════════════════════════
    //  TAB 2: 💳 PAGOS (embedded payment list)
    // ═══════════════════════════════════════════════════════════

    private static function render_pagos_tab() {
        // Query payments
        $status_filter = sanitize_text_field($_GET['p_status'] ?? '');
        $meta_query = [];
        if ($status_filter) {
            $meta_query[] = [
                'key'   => '_koux_payment_status',
                'value' => $status_filter,
            ];
        }

        $payments = get_posts([
            'post_type'      => Koux_Payment_Manager::POST_TYPE,
            'posts_per_page' => 20,
            'meta_query'     => $meta_query ?: null,
            'orderby'        => 'date',
            'order'          => 'DESC',
        ]);

        $edit_link = admin_url('edit.php?post_type=' . Koux_Payment_Manager::POST_TYPE);
        ?>
        <div style="margin-top:8px;">
            <h2>💳 Órdenes de Pago</h2>
            <p class="description">Últimas 20 órdenes. Para gestión avanzada, usá la lista completa de WordPress.</p>

            <div style="margin-bottom:10px;">
                <a href="?page=koux-flexible-sync&tab=invoices&invoice_tab=pagos"
                   class="button button-small <?php echo empty($status_filter) ? 'button-primary' : ''; ?>">Todas</a>
                <a href="?page=koux-flexible-sync&tab=invoices&invoice_tab=pagos&p_status=pending"
                   class="button button-small <?php echo $status_filter === 'pending' ? 'button-primary' : ''; ?>">Pendientes</a>
                <a href="?page=koux-flexible-sync&tab=invoices&invoice_tab=pagos&p_status=paid"
                   class="button button-small <?php echo $status_filter === 'paid' ? 'button-primary' : ''; ?>">Pagadas</a>
                <a href="?page=koux-flexible-sync&tab=invoices&invoice_tab=pagos&p_status=overdue"
                   class="button button-small <?php echo $status_filter === 'overdue' ? 'button-primary' : ''; ?>">Vencidas</a>
            </div>

            <div class="koux-table-wrap">
                <table class="widefat striped">
                    <thead>
                        <tr>
                            <th>Proveedor</th>
                            <th>Monto</th>
                            <th>Vencimiento</th>
                            <th>Estado</th>
                            <th>Tipo</th>
                            <th>Acción</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($payments)): ?>
                        <tr><td colspan="6">No hay órdenes de pago.</td></tr>
                        <?php else: ?>
                            <?php foreach ($payments as $p):
                                $provider = get_post_meta($p->ID, '_koux_payment_provider', true);
                                $amount = floatval(get_post_meta($p->ID, '_koux_payment_amount', true));
                                $due_date = get_post_meta($p->ID, '_koux_payment_due_date', true);
                                $status = get_post_meta($p->ID, '_koux_payment_status', true);
                                $type = get_post_meta($p->ID, '_koux_payment_type', true);
                                $status_labels = [
                                    'pending'   => 'Pendiente',
                                    'paid'      => 'Pagado',
                                    'cancelled' => 'Cancelado',
                                    'overdue'   => 'Vencido',
                                ];
                                $type_labels = ['service' => '🔌 Servicio', 'supplier' => '📦 Insumo'];
                            ?>
                            <tr>
                                <td>
                                    <a href="<?php echo get_edit_post_link($p->ID); ?>">
                                        <?php echo esc_html($provider ?: '(sin proveedor)'); ?>
                                    </a>
                                </td>
                                <td><strong>$<?php echo number_format($amount, 2, ',', '.'); ?></strong></td>
                                <td><?php echo $due_date ? date_i18n('d/m/Y', strtotime($due_date)) : '—'; ?></td>
                                <td><span class="koux-status-badge koux-status-<?php echo esc_attr($status); ?>"><?php echo esc_html($status_labels[$status] ?? $status); ?></span></td>
                                <td><?php echo $type_labels[$type] ?? esc_html($type); ?></td>
                                <td>
                                    <?php if (!in_array($status, ['paid', 'cancelled'])): ?>
                                    <button type="button" class="button button-small koux-btn-mark-paid"
                                        data-id="<?php echo $p->ID; ?>"
                                        style="background:#22c55e;border-color:#16a34a;color:#fff;">✓ Pagar</button>
                                    <?php else: ?>
                                    —
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <p style="margin-top:12px;">
                <a href="<?php echo esc_url($edit_link); ?>" class="button button-primary">
                    Ir a lista completa de Órdenes de Pago →
                </a>
            </p>
        </div>

        <script>
        // Quick mark as paid via AJAX
        document.querySelectorAll('.koux-btn-mark-paid').forEach(function(btn) {
            btn.addEventListener('click', function() {
                if (!confirm('¿Marcar esta orden como pagada?')) return;
                var id = this.getAttribute('data-id');
                var el = this;

                var data = new FormData();
                data.append('action', 'koux_mark_payment_paid');
                data.append('post_id', id);
                data.append('_ajax_nonce', '<?php echo wp_create_nonce('koux_ajax_nonce'); ?>');

                fetch(ajaxurl, { method: 'POST', body: data })
                    .then(function(r) { return r.json(); })
                    .then(function(resp) {
                        if (resp.success) {
                            el.textContent = '✅ Pagado';
                            el.disabled = true;
                            el.style.opacity = '0.6';
                            // Reload after short delay to update status
                            setTimeout(function() { location.reload(); }, 1000);
                        } else {
                            alert('Error: ' + (resp.data ? resp.data.error : 'Desconocido'));
                        }
                    })
                    .catch(function() { alert('Error de conexión'); });
            });
        });
        </script>
        <?php
    }

    // ═══════════════════════════════════════════════════════════
    //  TAB 3: ⚙️ CONFIGURACIÓN (accordion)
    // ═══════════════════════════════════════════════════════════

    private static function render_config_tab() {
        global $wpdb;
        $imap_table = $wpdb->prefix . 'koux_imap_accounts';
        $rules_table = $wpdb->prefix . 'koux_email_rules';

        $accounts = $wpdb->get_results("SELECT * FROM {$imap_table} ORDER BY name ASC");
        $rules = $wpdb->get_results("SELECT * FROM {$rules_table} ORDER BY priority ASC");
        $edit_id = intval($_GET['edit'] ?? 0);
        $opts = get_option('koux_wc_sync_options', []);
        ?>
        <div style="margin-top:8px;">
            <h2>⚙️ Configuración de Facturas</h2>

            <!-- Section 1: IMAP Accounts -->
            <details class="koux-config-section" <?php echo $edit_id && isset($_GET['from']) && $_GET['from'] === 'imap' ? 'open' : ''; ?>>
                <summary>📧 Cuentas IMAP (<?php echo count($accounts); ?> configuradas)</summary>
                <div class="koux-config-body">
                    <?php
                    // Check if we're editing an IMAP account
                    $edit_imap_id = intval($_GET['edit'] ?? 0);
                    if ($edit_imap_id && isset($_GET['from']) && $_GET['from'] === 'imap') {
                        $account = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$imap_table} WHERE id = %d", $edit_imap_id));
                        if ($account) {
                            self::render_imap_form($account);
                            echo '<hr />';
                        }
                    } elseif (!empty($_GET['add_imap'])) {
                        self::render_imap_form();
                        echo '<hr />';
                    }
                    ?>
                    <a href="?page=koux-flexible-sync&tab=invoices&invoice_tab=config&add_imap=1" class="button button-primary">
                        + Añadir Cuenta IMAP
                    </a>
                    <div class="koux-table-wrap" style="margin-top:12px;">
                        <table class="widefat striped">
                            <thead>
                                <tr>
                                    <th>Nombre</th>
                                    <th>Host</th>
                                    <th>Usuario</th>
                                    <th>Activo</th>
                                    <th>Última Conexión</th>
                                    <th>Error</th>
                                    <th>Acciones</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($accounts)): ?>
                                <tr><td colspan="7">No hay cuentas IMAP configuradas.</td></tr>
                                <?php else: ?>
                                    <?php foreach ($accounts as $a): ?>
                                    <tr>
                                        <td><?php echo esc_html($a->name); ?></td>
                                        <td><?php echo esc_html($a->host); ?>:<?php echo esc_html($a->port); ?></td>
                                        <td><?php echo esc_html($a->username); ?></td>
                                        <td><?php echo $a->is_active ? '✅' : '❌'; ?></td>
                                        <td><?php echo esc_html($a->last_connected_at ?: '—'); ?></td>
                                        <td style="color:<?php echo $a->last_error ? '#dc2626' : '#6b7280'; ?>;max-width:200px;overflow:hidden;">
                                            <?php echo esc_html($a->last_error ?: '—'); ?>
                                        </td>
                                        <td>
                                            <a href="?page=koux-flexible-sync&tab=invoices&invoice_tab=config&edit=<?php echo $a->id; ?>&from=imap" class="button button-small">✏️</a>
                                            <form method="post" action="<?php echo admin_url('admin-post.php'); ?>" style="display:inline;">
                                                <input type="hidden" name="action" value="koux_imap_delete" />
                                                <input type="hidden" name="id" value="<?php echo $a->id; ?>" />
                                                <?php wp_nonce_field('koux_imap_delete_' . $a->id, 'koux_imap_delete_nonce'); ?>
                                                <button type="submit" class="button button-small" onclick="return confirm('¿Eliminar esta cuenta?')">🗑️</button>
                                            </form>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </details>

            <!-- Section 2: Automation Rules -->
            <details class="koux-config-section" <?php echo $edit_id && (!isset($_GET['from']) || $_GET['from'] === 'rule') ? 'open' : ''; ?>>
                <summary>⚙️ Reglas de Automatización (<?php echo count($rules); ?> reglas)</summary>
                <div class="koux-config-body">
                    <p class="description">Define reglas para automatizar el procesamiento según el dominio del remitente. Si una regla tiene tipo "auto", DeepSeek clasificará automáticamente.</p>
                    <?php
                    // Check if we're editing a rule
                    $edit_rule_id = intval($_GET['edit'] ?? 0);
                    if ($edit_rule_id && (!isset($_GET['from']) || $_GET['from'] === 'rule')) {
                        $rule = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$rules_table} WHERE id = %d", $edit_rule_id));
                        if ($rule) {
                            self::render_rule_form($rule);
                            echo '<hr />';
                        }
                    } elseif (!empty($_GET['add_rule'])) {
                        // Check if pre-fill data was passed from the inbox browser
                        $prefill_domain = sanitize_text_field($_GET['domain'] ?? '');
                        $prefill_from = sanitize_text_field($_GET['from'] ?? '');
                        $prefill_name = $prefill_domain ? 'Regla para ' . $prefill_domain : '';
                        self::render_rule_form(null, $prefill_domain, $prefill_name);
                        echo '<hr />';
                    }
                    ?>
                    <a href="?page=koux-flexible-sync&tab=invoices&invoice_tab=config&add_rule=1" class="button button-primary">+ Añadir Regla</a>
                    <div class="koux-table-wrap" style="margin-top:12px;">
                        <table class="widefat striped">
                            <thead>
                                <tr>
                                    <th>Nombre</th>
                                    <th>Dominio</th>
                                    <th>Tipo</th>
                                    <th>Servicio</th>
                                    <th>Recurrente</th>
                                    <th>Prioridad</th>
                                    <th>Activo</th>
                                    <th>Acciones</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($rules)): ?>
                                <tr><td colspan="8">No hay reglas configuradas.</td></tr>
                                <?php else: ?>
                                    <?php foreach ($rules as $r): ?>
                                    <tr>
                                        <td><?php echo esc_html($r->rule_name); ?></td>
                                        <td><?php echo esc_html($r->email_domain); ?></td>
                                        <td><?php echo esc_html($r->invoice_type); ?></td>
                                        <td><?php echo esc_html($r->service_type ?: '—'); ?></td>
                                        <td><?php echo $r->is_recurring ? '✅' : '❌'; ?></td>
                                        <td><?php echo intval($r->priority); ?></td>
                                        <td><?php echo $r->is_active ? '✅' : '❌'; ?></td>
                                        <td>
                                            <a href="?page=koux-flexible-sync&tab=invoices&invoice_tab=config&edit=<?php echo $r->id; ?>&from=rule" class="button button-small">✏️</a>
                                            <form method="post" action="<?php echo admin_url('admin-post.php'); ?>" style="display:inline;">
                                                <input type="hidden" name="action" value="koux_rule_delete" />
                                                <input type="hidden" name="id" value="<?php echo $r->id; ?>" />
                                                <?php wp_nonce_field('koux_rule_delete_' . $r->id, 'koux_rule_delete_nonce'); ?>
                                                <button type="submit" class="button button-small" onclick="return confirm('¿Eliminar esta regla?')">🗑️</button>
                                            </form>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </details>

            <!-- Section 3: Inbox Browser (NEW) -->
            <details class="koux-config-section" id="koux-config-inbox-section">
                <summary>📬 Explorar Bandeja de Entrada</summary>
                <div class="koux-config-body">
                    <p class="description">Conectate a tus cuentas IMAP para ver los emails disponibles, seleccionarlos con checkboxes y procesarlos en lote o crear reglas de automatización.</p>
                    <div style="margin:12px 0;display:flex;gap:12px;align-items:flex-end;flex-wrap:wrap;">
                        <label>
                            <strong>Cuenta IMAP:</strong>
                            <select id="koux-config-inbox-account">
                                <option value="">— Seleccionar —</option>
                                <?php
                                $config_imap_accounts = $wpdb->get_results("SELECT id, name, host FROM {$imap_table} WHERE is_active = 1 ORDER BY name");
                                foreach ($config_imap_accounts as $acc):
                                ?>
                                <option value="<?php echo $acc->id; ?>"><?php echo esc_html($acc->name); ?> (<?php echo esc_html($acc->host); ?>)</option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <label>
                            <strong>Cantidad:</strong>
                            <select id="koux-config-inbox-limit">
                                <option value="10">10</option>
                                <option value="20" selected>20</option>
                                <option value="30">30</option>
                                <option value="50">50</option>
                            </select>
                        </label>
                        <button type="button" class="button button-primary" id="koux-config-btn-browse-inbox">
                            📥 Cargar bandeja
                        </button>
                        <span class="spinner" id="koux-config-inbox-spinner" style="float:none;"></span>
                    </div>

                    <div id="koux-config-inbox-results" style="display:none;">
                        <p><strong>Emails encontrados:</strong> <span id="koux-config-inbox-count">0</span></p>
                        <div class="koux-table-wrap">
                            <table class="widefat striped" id="koux-config-inbox-table">
                                <thead>
                                    <tr>
                                        <th class="koux-inbox-cb-header"><input type="checkbox" id="koux-config-select-all-inbox" checked /></th>
                                        <th>De</th>
                                        <th>Asunto</th>
                                        <th>Fecha</th>
                                        <th>Regla</th>
                                        <th style="width:240px;">Acción</th>
                                    </tr>
                                </thead>
                                <tbody id="koux-config-inbox-tbody">
                                    <tr><td colspan="6">Hacé clic en "Cargar bandeja" para ver los emails.</td></tr>
                                </tbody>
                            </table>
                        </div>

                        <!-- Batch action bar -->
                        <div class="koux-inbox-batch-bar" id="koux-config-inbox-batch-bar" style="display:none;">
                            <strong>Seleccionados:</strong> <span id="koux-config-inbox-selected">0</span>
                            <button type="button" class="button button-primary" id="koux-config-btn-batch-add">
                                📥 Agregar seleccionados a cola
                            </button>
                            <button type="button" class="button" id="koux-config-btn-batch-process">
                                🚀 Procesar seleccionados con DeepSeek
                            </button>
                            <span class="spinner" id="koux-config-batch-spinner" style="float:none;"></span>
                        </div>

                        <div id="koux-config-inbox-result-msg" style="margin-top:8px;display:none;"></div>
                    </div>

                    <div id="koux-config-inbox-error" class="notice notice-error inline" style="display:none;margin-top:10px;"></div>
                </div>
            </details>

            <!-- Section 4: API Keys & Diagnostics -->
            <details class="koux-config-section">
                <summary>🔑 API Keys & Diagnóstico</summary>
                <div class="koux-config-body">
                    <form method="post" action="options.php">
                        <?php settings_fields('koux_wc_sync'); ?>
                        <?php wp_nonce_field('koux_invoice_settings', 'koux_invoice_settings_nonce'); ?>
                        <table class="form-table">
                            <tr>
                                <th><label for="deepseek_api_key">DeepSeek API Key</label></th>
                                <td>
                                    <input type="password" name="koux_wc_sync_options[deepseek_api_key]" id="deepseek_api_key"
                                           value="<?php echo esc_attr($opts['deepseek_api_key'] ?? ''); ?>" class="regular-text" autocomplete="off" />
                                    <p class="description">API Key de DeepSeek (https://platform.deepseek.com)</p>
                                </td>
                            </tr>
                            <tr>
                                <th><label for="stats_webhook_url">Stats Webhook URL (Django)</label></th>
                                <td>
                                    <input type="url" name="koux_wc_sync_options[stats_webhook_url]" id="stats_webhook_url"
                                           value="<?php echo esc_attr($opts['stats_webhook_url'] ?? ''); ?>" class="regular-text" placeholder="https://koux.com.ar/api/webhooks/invoice-stats/" />
                                </td>
                            </tr>
                            <tr>
                                <th><label for="stats_webhook_api_key">Stats Webhook API Key</label></th>
                                <td>
                                    <input type="text" name="koux_wc_sync_options[stats_webhook_api_key]" id="stats_webhook_api_key"
                                           value="<?php echo esc_attr($opts['stats_webhook_api_key'] ?? ''); ?>" class="regular-text" />
                                </td>
                            </tr>
                            <tr>
                                <th><label for="stats_webhook_api_secret">Stats Webhook Secret</label></th>
                                <td>
                                    <input type="password" name="koux_wc_sync_options[stats_webhook_api_secret]" id="stats_webhook_api_secret"
                                           value="<?php echo esc_attr($opts['stats_webhook_api_secret'] ?? ''); ?>" class="regular-text" autocomplete="off" />
                                </td>
                            </tr>
                            <tr>
                                <th><label for="invoice_temp_dir">Directorio temporal</label></th>
                                <td>
                                    <input type="text" name="koux_wc_sync_options[invoice_temp_dir]" id="invoice_temp_dir"
                                           value="<?php echo esc_attr($opts['invoice_temp_dir'] ?? ''); ?>" class="regular-text" placeholder="(usar default)" />
                                    <p class="description">Directorio para archivos temporales. Vacío = uploads_dir()/koux-invoices/</p>
                                </td>
                            </tr>
                        </table>
                        <?php submit_button('Guardar configuración'); ?>
                    </form>

                    <hr />
                    <h3>Diagnóstico</h3>
                    <table class="widefat striped" style="max-width:600px;">
                        <tr>
                            <td>PHP IMAP Extension</td>
                            <td><?php echo extension_loaded('imap') ? '✅ Disponible' : '❌ No disponible'; ?></td>
                        </tr>
                        <tr>
                            <td>OpenSSL Extension</td>
                            <td><?php echo extension_loaded('openssl') ? '✅ Disponible' : '❌ No disponible'; ?></td>
                        </tr>
                        <tr>
                            <td>Conexión MySQL (Django)</td>
                            <td>
                                <?php
                                if (method_exists('KouxFlexible_WC_Integration', 'get_db_connection')) {
                                    $conn = KouxFlexible_WC_Integration::get_db_connection();
                                    echo $conn ? '✅ Conectado' : '❌ Sin conexión';
                                } else {
                                    echo '⚠️ No disponible';
                                }
                                ?>
                            </td>
                        </tr>
                        <tr>
                            <td>WP-Cron: koux_invoice_cron</td>
                            <td><?php echo wp_next_scheduled('koux_invoice_cron') ? '✅ Programado' : '❌ No programado'; ?></td>
                        </tr>
                        <tr>
                            <td>WP-Cron: koux_stats_cron</td>
                            <td><?php echo wp_next_scheduled('koux_stats_cron') ? '✅ Programado' : '❌ No programado'; ?></td>
                        </tr>
                    </table>

                    <form method="post" action="<?php echo admin_url('admin-post.php'); ?>" style="margin-top:16px;">
                        <input type="hidden" name="action" value="koux_invoice_retry" />
                        <?php wp_nonce_field('koux_invoice_retry', 'koux_invoice_retry_nonce'); ?>
                        <button type="submit" class="button">🔄 Reprocesar facturas con error</button>
                    </form>
                </div>
            </details>
        </div>

        <script>
        // ── Config tab: Inbox browser ──
        (function() {
            var selectAll = document.getElementById('koux-config-select-all-inbox');
            var browseBtn = document.getElementById('koux-config-btn-browse-inbox');
            var accountSel = document.getElementById('koux-config-inbox-account');
            var limitSel = document.getElementById('koux-config-inbox-limit');
            var resultsDiv = document.getElementById('koux-config-inbox-results');
            var errorDiv = document.getElementById('koux-config-inbox-error');
            var tbody = document.getElementById('koux-config-inbox-tbody');
            var countEl = document.getElementById('koux-config-inbox-count');
            var batchBar = document.getElementById('koux-config-inbox-batch-bar');
            var selectedCount = document.getElementById('koux-config-inbox-selected');
            var batchAddBtn = document.getElementById('koux-config-btn-batch-add');
            var batchProcessBtn = document.getElementById('koux-config-btn-batch-process');
            var batchSpinner = document.getElementById('koux-config-batch-spinner');
            var inboxSpinner = document.getElementById('koux-config-inbox-spinner');
            var resultMsg = document.getElementById('koux-config-inbox-result-msg');

            // Select All toggle
            if (selectAll) {
                selectAll.addEventListener('change', function() {
                    document.querySelectorAll('#koux-config-inbox-tbody .koux-inbox-item-cb').forEach(function(cb) {
                        cb.checked = selectAll.checked;
                    });
                    updateInboxSelected();
                });
            }

            function updateInboxSelected() {
                var cbs = document.querySelectorAll('#koux-config-inbox-tbody .koux-inbox-item-cb:checked');
                var count = cbs.length;
                if (selectedCount) selectedCount.textContent = count;
                if (batchBar) batchBar.style.display = count > 0 ? 'flex' : 'none';
            }

            function getInboxSelectedEmails() {
                var cbs = document.querySelectorAll('#koux-config-inbox-tbody .koux-inbox-item-cb:checked');
                var emails = [];
                cbs.forEach(function(cb) {
                    emails.push({
                        account_id: parseInt(cb.getAttribute('data-account-id') || 0),
                        uid: parseInt(cb.getAttribute('data-uid') || 0),
                        from: cb.getAttribute('data-from') || '',
                        subject: cb.getAttribute('data-subject') || '',
                        date: cb.getAttribute('data-date') || '',
                        domain: cb.getAttribute('data-domain') || '',
                    });
                });
                return emails;
            }

            function showResultMsg(html, isError) {
                if (!resultMsg) return;
                resultMsg.innerHTML = html;
                resultMsg.style.display = 'block';
                resultMsg.className = isError ? 'notice notice-error inline' : 'notice notice-success inline';
                resultMsg.style.marginTop = '8px';
            }

            // Browse inbox
            if (browseBtn) {
                browseBtn.addEventListener('click', function() {
                    var accountId = accountSel ? accountSel.value : '';
                    var limit = limitSel ? limitSel.value : 20;
                    if (!accountId) { alert('Seleccioná una cuenta IMAP.'); return; }

                    browseBtn.disabled = true;
                    browseBtn.textContent = '⏳ Cargando...';
                    if (inboxSpinner) inboxSpinner.classList.add('is-active');
                    if (resultsDiv) resultsDiv.style.display = 'none';
                    if (errorDiv) errorDiv.style.display = 'none';
                    if (batchBar) batchBar.style.display = 'none';
                    if (resultMsg) resultMsg.style.display = 'none';

                    var data = new FormData();
                    data.append('action', 'koux_browse_inbox');
                    data.append('account_id', accountId);
                    data.append('limit', limit);
                    data.append('_ajax_nonce', '<?php echo wp_create_nonce('koux_ajax_nonce'); ?>');

                    fetch(ajaxurl, { method: 'POST', body: data })
                        .then(function(r) { return r.json(); })
                        .then(function(resp) {
                            browseBtn.disabled = false;
                            browseBtn.textContent = '📥 Cargar bandeja';
                            if (inboxSpinner) inboxSpinner.classList.remove('is-active');

                            if (resp.success) {
                                renderConfigInboxEmails(resp.data.emails, resp.data.account_name, accountId);
                            } else {
                                if (errorDiv) {
                                    errorDiv.textContent = resp.data ? resp.data.error : 'Error de conexión';
                                    errorDiv.style.display = 'block';
                                }
                            }
                        })
                        .catch(function() {
                            browseBtn.disabled = false;
                            browseBtn.textContent = '📥 Cargar bandeja';
                            if (inboxSpinner) inboxSpinner.classList.remove('is-active');
                            if (errorDiv) {
                                errorDiv.textContent = 'Error de conexión al servidor.';
                                errorDiv.style.display = 'block';
                            }
                        });
                });
            }

            function renderConfigInboxEmails(emails, accountName, accountId) {
                if (!resultsDiv || !tbody) return;

                if (countEl) countEl.textContent = emails.length + ' (' + (accountName || '') + ')';

                tbody.innerHTML = '';
                if (emails.length === 0) {
                    tbody.innerHTML = '<tr><td colspan="6">No se encontraron emails.</td></tr>';
                    resultsDiv.style.display = 'block';
                    return;
                }

                emails.forEach(function(email) {
                    var tr = document.createElement('tr');

                    var domain = email.from && email.from.domain ? email.from.domain : '';
                    var fromText = email.from && email.from.email ? email.from.email : '(desconocido)';
                    var subject = email.subject || '(sin asunto)';
                    var date = email.date || '';
                    var hasRule = email.matched_rule && email.matched_rule.rule_name;
                    var ruleName = hasRule ? email.matched_rule.rule_name : '';
                    var uid = email.uid || 0;

                    // Checkbox
                    var tdCb = document.createElement('td');
                    tdCb.className = 'koux-inbox-cb';
                    var cb = document.createElement('input');
                    cb.type = 'checkbox';
                    cb.className = 'koux-inbox-item-cb';
                    cb.checked = true;
                    cb.setAttribute('data-account-id', accountId);
                    cb.setAttribute('data-uid', uid);
                    cb.setAttribute('data-from', fromText);
                    cb.setAttribute('data-subject', subject);
                    cb.setAttribute('data-date', date);
                    cb.setAttribute('data-domain', domain);
                    cb.addEventListener('change', updateInboxSelected);
                    tdCb.appendChild(cb);
                    tr.appendChild(tdCb);

                    // From
                    var tdFrom = document.createElement('td');
                    tdFrom.style.maxWidth = '160px';
                    tdFrom.style.overflow = 'hidden';
                    tdFrom.textContent = fromText;
                    tr.appendChild(tdFrom);

                    // Subject
                    var tdSubj = document.createElement('td');
                    tdSubj.style.maxWidth = '250px';
                    tdSubj.style.overflow = 'hidden';
                    tdSubj.textContent = subject.length > 60 ? subject.substring(0, 60) + '...' : subject;
                    tr.appendChild(tdSubj);

                    // Date
                    var tdDate = document.createElement('td');
                    tdDate.style.whiteSpace = 'nowrap';
                    if (date) {
                        var d = new Date(date.replace(' ', 'T') + 'Z');
                        tdDate.textContent = d.toLocaleDateString('es-AR', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' });
                    }
                    tr.appendChild(tdDate);

                    // Rule
                    var tdRule = document.createElement('td');
                    tdRule.style.whiteSpace = 'nowrap';
                    if (hasRule) {
                        var span = document.createElement('span');
                        span.style.color = '#059669';
                        span.style.fontWeight = '500';
                        span.textContent = ruleName;
                        tdRule.appendChild(span);
                    } else {
                        var createBtn = document.createElement('button');
                        createBtn.type = 'button';
                        createBtn.className = 'button button-small koux-inbox-create-rule';
                        createBtn.textContent = '+ Crear Regla';
                        createBtn.setAttribute('data-domain', domain);
                        createBtn.setAttribute('data-from', fromText);
                        tdRule.appendChild(createBtn);
                    }
                    tr.appendChild(tdRule);

                    // Actions (single row)
                    var tdAction = document.createElement('td');
                    tdAction.style.whiteSpace = 'nowrap';
                    if (domain) {
                        var addBtn = document.createElement('button');
                        addBtn.type = 'button';
                        addBtn.className = 'button button-small koux-inbox-add-queue';
                        addBtn.textContent = '📥 Agregar a cola';
                        addBtn.setAttribute('data-uid', uid);
                        addBtn.setAttribute('data-from', fromText);
                        addBtn.setAttribute('data-subject', subject);
                        addBtn.setAttribute('data-date', date);
                        addBtn.setAttribute('data-domain', domain);
                        addBtn.setAttribute('data-account-id', accountId);
                        tdAction.appendChild(addBtn);
                    }
                    tr.appendChild(tdAction);

                    tbody.appendChild(tr);
                });

                resultsDiv.style.display = 'block';
                updateInboxSelected();

                // Bind "Crear Regla" from inbox — open rules accordion in config tab
                tbody.querySelectorAll('.koux-inbox-create-rule').forEach(function(btn) {
                    btn.addEventListener('click', function() {
                        var domain = this.getAttribute('data-domain');
                        var from = this.getAttribute('data-from');
                        if (!domain) { alert('No se pudo determinar el dominio del remitente.'); return; }

                        // Open the Rules accordion in the config tab
                        var rulesSection = document.querySelector('.koux-config-section:nth-child(2)');
                        if (rulesSection) rulesSection.open = true;

                        // Click "Añadir Regla" link
                        var addRuleLink = document.querySelector('a[href*="add_rule=1"]');
                        if (addRuleLink) {
                            addRuleLink.click();
                        } else {
                            // Fallback: navigate to the config tab with add_rule parameter
                            window.location.href = '?page=koux-flexible-sync&tab=invoices&invoice_tab=config&add_rule=1&domain=' + encodeURIComponent(domain) + '&from=' + encodeURIComponent(from);

                            // Scroll to rules section
                            setTimeout(function() {
                                var rulesDetail = document.querySelector('.koux-config-section:nth-child(2)');
                                if (rulesDetail) rulesDetail.scrollIntoView({ behavior: 'smooth', block: 'start' });
                            }, 200);
                        }
                    });
                });

                // Bind "Agregar a cola" individual buttons
                tbody.querySelectorAll('.koux-inbox-add-queue').forEach(function(btn) {
                    btn.addEventListener('click', function() {
                        var fromText = this.getAttribute('data-from');
                        var subject = this.getAttribute('data-subject');
                        var date = this.getAttribute('data-date');
                        var domain = this.getAttribute('data-domain');
                        var accountIdVal = this.getAttribute('data-account-id');
                        var uidVal = this.getAttribute('data-uid');

                        if (!confirm('¿Agregar el email de "' + fromText + '" a la cola de procesamiento?')) return;

                        var btnEl = this;
                        btnEl.disabled = true;
                        btnEl.textContent = '⏳';

                        var data = new FormData();
                        data.append('action', 'koux_add_email_to_queue');
                        data.append('email_from', fromText);
                        data.append('email_subject', subject);
                        data.append('email_date', date);
                        data.append('domain', domain);
                        data.append('account_id', accountIdVal);
                        data.append('uid', uidVal);
                        data.append('_ajax_nonce', '<?php echo wp_create_nonce('koux_ajax_nonce'); ?>');

                        fetch(ajaxurl, { method: 'POST', body: data })
                            .then(function(r) { return r.json(); })
                            .then(function(resp) {
                                if (resp.success) {
                                    btnEl.textContent = '✅ Agregado';
                                    btnEl.style.color = '#059669';
                                    setTimeout(function() { btnEl.textContent = '📥 Agregar a cola'; btnEl.disabled = false; }, 2000);
                                } else {
                                    alert(resp.data ? resp.data.error : 'Error al agregar');
                                    btnEl.disabled = false;
                                    btnEl.textContent = '📥 Agregar a cola';
                                }
                            })
                            .catch(function() {
                                alert('Error de conexión');
                                btnEl.disabled = false;
                                btnEl.textContent = '📥 Agregar a cola';
                            });
                    });
                });
            }

            // ── Batch actions ──

            // Batch: Add selected to queue
            if (batchAddBtn) {
                batchAddBtn.addEventListener('click', function() {
                    var emails = getInboxSelectedEmails();
                    if (emails.length === 0) { alert('Seleccioná al menos un email.'); return; }
                    if (!confirm('¿Agregar ' + emails.length + ' email(s) a la cola de procesamiento?')) return;

                    batchAddBtn.disabled = true;
                    if (batchSpinner) batchSpinner.classList.add('is-active');

                    var data = new FormData();
                    data.append('action', 'koux_add_emails_batch_to_queue');
                    data.append('emails', JSON.stringify(emails));
                    data.append('_ajax_nonce', '<?php echo wp_create_nonce('koux_ajax_nonce'); ?>');

                    fetch(ajaxurl, { method: 'POST', body: data })
                        .then(function(r) { return r.json(); })
                        .then(function(resp) {
                            batchAddBtn.disabled = false;
                            if (batchSpinner) batchSpinner.classList.remove('is-active');
                            if (resp.success) {
                                showResultMsg('✅ ' + resp.data.added + ' email(s) agregados a la cola.' + (resp.data.errors > 0 ? ' ⚠️ ' + resp.data.errors + ' error(es).' : ''), false);
                            } else {
                                showResultMsg('❌ ' + (resp.data ? resp.data.error : 'Error de conexión'), true);
                            }
                        })
                        .catch(function() {
                            batchAddBtn.disabled = false;
                            if (batchSpinner) batchSpinner.classList.remove('is-active');
                            showResultMsg('❌ Error de conexión al servidor.', true);
                        });
                });
            }

            // Batch: Process selected with DeepSeek
            if (batchProcessBtn) {
                batchProcessBtn.addEventListener('click', function() {
                    var emails = getInboxSelectedEmails();
                    if (emails.length === 0) { alert('Seleccioná al menos un email.'); return; }
                    if (!confirm('¿Procesar ' + emails.length + ' email(s) con DeepSeek?')) return;

                    batchProcessBtn.disabled = true;
                    if (batchSpinner) batchSpinner.classList.add('is-active');

                    var data = new FormData();
                    data.append('action', 'koux_process_inbox_emails');
                    data.append('emails', JSON.stringify(emails));
                    data.append('_ajax_nonce', '<?php echo wp_create_nonce('koux_ajax_nonce'); ?>');

                    fetch(ajaxurl, { method: 'POST', body: data })
                        .then(function(r) { return r.json(); })
                        .then(function(resp) {
                            batchProcessBtn.disabled = false;
                            if (batchSpinner) batchSpinner.classList.remove('is-active');
                            if (resp.success) {
                                var msg = '✅ ' + resp.data.processed + ' procesado(s). Comprobantes: ' + (resp.data.comprobantes || 0);
                                if (resp.data.errors > 0) msg += ' ⚠️ ' + resp.data.errors + ' error(es).';
                                showResultMsg(msg, false);
                            } else {
                                showResultMsg('❌ ' + (resp.data ? resp.data.error : 'Error de conexión'), true);
                            }
                        })
                        .catch(function() {
                            batchProcessBtn.disabled = false;
                            if (batchSpinner) batchSpinner.classList.remove('is-active');
                            showResultMsg('❌ Error de conexión al servidor.', true);
                        });
                });
            }
        })();
        </script>
        <?php
    }

    // ═══════════════════════════════════════════════════════════
    //  AJAX HANDLERS
    // ═══════════════════════════════════════════════════════════

    /**
     * AJAX: Process selected queue items with DeepSeek API directly.
     */
    public static function ajax_process_deepseek() {
        if (!current_user_can('manage_woocommerce') || !wp_verify_nonce($_POST['_ajax_nonce'] ?? '', 'koux_ajax_nonce')) {
            wp_send_json_error(['error' => 'No autorizado.']);
        }

        $item_ids = json_decode(stripslashes($_POST['items'] ?? '[]'), true);
        if (empty($item_ids) || !is_array($item_ids)) {
            wp_send_json_error(['error' => 'No se seleccionaron facturas.']);
        }

        global $wpdb;
        $queue_table = $wpdb->prefix . 'koux_invoice_queue';
        $ids = array_map('intval', $item_ids);
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));

        $items = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT q.*, r.invoice_type as rule_invoice_type, r.service_type as rule_service_type
                 FROM {$queue_table} q
                 LEFT JOIN {$wpdb->prefix}koux_email_rules r ON r.id = q.matched_rule_id
                 WHERE q.id IN ({$placeholders}) AND q.status IN ('pending', 'error')",
                ...$ids
            )
        );

        if (empty($items)) {
            wp_send_json_error(['error' => 'Facturas no encontradas o ya procesadas.']);
        }

        $deepseek = new Koux_DeepSeek_API();
        $processor = new Koux_Invoice_Processor();
        $payment_manager = new Koux_Payment_Manager();
        $results = [];

        foreach ($items as $item) {
            $result = [
                'id_ref'         => $item->id,
                'ok'             => false,
                'error'          => '',
                'comprobante_id' => null,
                'payment_id'     => null,
            ];

            try {
                if (empty($item->raw_text)) {
                    throw new \Exception('Sin texto extraído para procesar.');
                }

                // Build matched_rule object for the API
                $rule_obj = null;
                if (!empty($item->rule_invoice_type)) {
                    $rule_obj = (object) [
                        'invoice_type' => $item->rule_invoice_type,
                        'service_type' => $item->rule_service_type ?? '',
                    ];
                }

                // 1. Analyze with DeepSeek
                $deepseek_result = $deepseek->analyze_text($item->raw_text, $rule_obj);

                // 2. Apply business rules
                $process_result = $processor->process($deepseek_result, $rule_obj);

                // 3. Create payment order
                $payment_id = $payment_manager->create_from_invoice($deepseek_result, $process_result);

                // 4. Update queue
                $wpdb->update($queue_table, [
                    'status'                => 'done',
                    'invoice_type'          => $deepseek_result['tipo_documento'] ?? 'unknown',
                    'deepseek_response'     => json_encode($deepseek_result, JSON_UNESCAPED_UNICODE),
                    'django_comprobante_id' => $process_result['comprobante_id'] ?? null,
                    'payment_order_id'      => $payment_id,
                    'processed_at'          => current_time('mysql'),
                ], ['id' => $item->id]);

                $result['ok'] = true;
                $result['comprobante_id'] = $process_result['comprobante_id'] ?? null;
                $result['payment_id'] = $payment_id;

            } catch (\Exception $e) {
                $result['error'] = $e->getMessage();
                $wpdb->update($queue_table, [
                    'status'         => 'error',
                    'error_message'  => $e->getMessage(),
                ], ['id' => $item->id]);
            }

            $results[] = $result;
        }

        wp_send_json_success(['results' => $results]);
    }

    /**
     * AJAX: Generate a combined prompt for selected queue items.
     */
    public static function ajax_generate_prompt() {
        if (!current_user_can('manage_woocommerce') || !wp_verify_nonce($_POST['_ajax_nonce'] ?? '', 'koux_ajax_nonce')) {
            wp_send_json_error(['error' => 'No autorizado.']);
        }

        $item_ids = json_decode(stripslashes($_POST['items'] ?? '[]'), true);
        if (empty($item_ids) || !is_array($item_ids)) {
            wp_send_json_error(['error' => 'No se seleccionaron facturas.']);
        }

        global $wpdb;
        $queue_table = $wpdb->prefix . 'koux_invoice_queue';
        $ids = array_map('intval', $item_ids);
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));

        $items = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT q.*, COALESCE(r.rule_name, '') as rule_name
                 FROM {$queue_table} q
                 LEFT JOIN {$wpdb->prefix}koux_email_rules r ON r.id = q.matched_rule_id
                 WHERE q.id IN ({$placeholders})",
                ...$ids
            )
        );

        if (empty($items)) {
            wp_send_json_error(['error' => 'Facturas no encontradas.']);
        }

        $pg = new Koux_Prompt_Generator();
        $result = $pg->build_prompt($items);

        wp_send_json_success([
            'prompt' => $result['prompt'],
            'count'  => $result['count'],
        ]);
    }

    /**
     * AJAX: Process a JSON batch response from an external AI.
     */
    public static function ajax_process_json() {
        if (!current_user_can('manage_woocommerce') || !wp_verify_nonce($_POST['_ajax_nonce'] ?? '', 'koux_ajax_nonce')) {
            wp_send_json_error(['error' => 'No autorizado.']);
        }

        $json_input = stripslashes($_POST['json_input'] ?? '');
        if (empty(trim($json_input))) {
            wp_send_json_error(['error' => 'El JSON está vacío.']);
        }

        $pg = new Koux_Prompt_Generator();
        $result = $pg->process_batch_json($json_input);

        if (!$result['ok'] && !empty($result['error'])) {
            wp_send_json_error(['error' => $result['error']]);
        }

        // Format results for display
        $formatted = [];
        foreach ($result['results'] as $r) {
            $formatted[] = [
                'id_ref'         => $r['id_ref'],
                'ok'             => true,
                'comprobante_id' => $r['comprobante_id'] ?? null,
                'payment_id'     => $r['payment_id'] ?? null,
                'tipo'           => $r['tipo'] ?? '',
            ];
        }
        foreach (($result['error_details'] ?? []) as $e) {
            $formatted[] = [
                'id_ref' => $e['id_ref'],
                'ok'     => false,
                'error'  => $e['error'],
            ];
        }

        wp_send_json_success([
            'results'  => $formatted,
            'parsed'   => $result['parsed'],
            'errors'   => $result['errors'],
        ]);
    }

    /**
     * AJAX: Quick mark a payment as paid.
     */
    public static function ajax_mark_payment_paid() {
        if (!current_user_can('manage_woocommerce') || !wp_verify_nonce($_POST['_ajax_nonce'] ?? '', 'koux_ajax_nonce')) {
            wp_send_json_error(['error' => 'No autorizado.']);
        }

        $post_id = intval($_POST['post_id'] ?? 0);
        if (!$post_id || get_post_type($post_id) !== Koux_Payment_Manager::POST_TYPE) {
            wp_send_json_error(['error' => 'ID de orden inválido.']);
        }

        $status = get_post_meta($post_id, '_koux_payment_status', true);
        if (in_array($status, ['paid', 'cancelled'])) {
            wp_send_json_error(['error' => 'La orden ya está ' . ($status === 'paid' ? 'pagada' : 'cancelada') . '.']);
        }

        update_post_meta($post_id, '_koux_payment_status', 'paid');
        update_post_meta($post_id, '_koux_payment_paid_date', current_time('mysql'));

        wp_send_json_success(['message' => '✅ Pagado correctamente.']);
    }

    // ═══════════════════════════════════════════════════════════
    //  IMAP ACCOUNT FORM (shared between tab and config accordion)
    // ═══════════════════════════════════════════════════════════

    private static function render_imap_form($account = null) {
        $is_edit = $account !== null;
        ?>
        <div style="max-width:600px;">
            <h3><?php echo $is_edit ? 'Editar Cuenta IMAP' : 'Añadir Cuenta IMAP'; ?></h3>

            <form method="post" action="<?php echo admin_url('admin-post.php'); ?>">
                <input type="hidden" name="action" value="koux_imap_save" />
                <?php if ($is_edit): ?>
                    <input type="hidden" name="id" value="<?php echo $account->id; ?>" />
                <?php endif; ?>
                <?php wp_nonce_field('koux_imap_save', 'koux_imap_nonce'); ?>

                <table class="form-table">
                    <tr>
                        <th><label for="imap_name">Nombre</label></th>
                        <td><input type="text" name="name" id="imap_name" value="<?php echo $is_edit ? esc_attr($account->name) : ''; ?>" class="regular-text" required placeholder="Ej: Facturas Edesur" /></td>
                    </tr>
                    <tr>
                        <th><label for="imap_host">Host IMAP</label></th>
                        <td><input type="text" name="host" id="imap_host" value="<?php echo $is_edit ? esc_attr($account->host) : ''; ?>" class="regular-text" required placeholder="imap.edesur.com" /></td>
                    </tr>
                    <tr>
                        <th><label for="imap_port">Puerto</label></th>
                        <td><input type="number" name="port" id="imap_port" value="<?php echo $is_edit ? esc_attr($account->port) : '993'; ?>" class="small-text" required /></td>
                    </tr>
                    <tr>
                        <th><label for="imap_flags">Flags</label></th>
                        <td><input type="text" name="flags" id="imap_flags" value="<?php echo $is_edit ? esc_attr($account->flags) : '/imap/ssl/novalidate-cert'; ?>" class="regular-text" /></td>
                    </tr>
                    <tr>
                        <th><label for="imap_username">Usuario</label></th>
                        <td><input type="text" name="username" id="imap_username" value="<?php echo $is_edit ? esc_attr($account->username) : ''; ?>" class="regular-text" required /></td>
                    </tr>
                    <tr>
                        <th><label for="imap_password">Contraseña</label></th>
                        <td>
                            <input type="password" name="password" id="imap_password" class="regular-text" autocomplete="off" <?php echo $is_edit ? 'placeholder="(dejar vacío para mantener actual)"' : 'required'; ?> />
                            <?php if ($is_edit): ?>
                                <p class="description">Dejar vacío para mantener la contraseña actual.</p>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="imap_folder">Carpeta</label></th>
                        <td><input type="text" name="folder" id="imap_folder" value="<?php echo $is_edit ? esc_attr($account->folder) : 'INBOX'; ?>" class="regular-text" /></td>
                    </tr>
                    <tr>
                        <th><label for="imap_processed_folder">Mover a carpeta</label></th>
                        <td>
                            <input type="text" name="processed_folder" id="imap_processed_folder" value="<?php echo $is_edit ? esc_attr($account->processed_folder) : ''; ?>" class="regular-text" placeholder="INBOX.Procesadas" />
                            <p class="description">Los emails procesados se moverán a esta carpeta. Vacío = no mover.</p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="imap_process_from_date">Procesar desde</label></th>
                        <td><input type="date" name="process_from_date" id="imap_process_from_date" value="<?php echo $is_edit && $account->process_from_date ? esc_attr($account->process_from_date) : ''; ?>" /></td>
                    </tr>
                    <tr>
                        <th>Activo</th>
                        <td><input type="checkbox" name="is_active" value="1" <?php checked($is_edit ? $account->is_active : true); ?> /></td>
                    </tr>
                </table>

                <p class="submit">
                    <button type="submit" class="button button-primary"><?php echo $is_edit ? 'Actualizar' : 'Crear Cuenta'; ?></button>
                    <a href="?page=koux-flexible-sync&tab=invoices&invoice_tab=config" class="button">Cancelar</a>
                </p>
            </form>
        </div>
        <?php
    }

    // ═══════════════════════════════════════════════════════════
    //  RULE FORM (shared between tab and config accordion)
    // ═══════════════════════════════════════════════════════════

    private static function render_rule_form($rule = null, $prefill_domain = '', $prefill_name = '') {
        $is_edit = $rule !== null;
        $rule_name_value = $is_edit ? $rule->rule_name : ($prefill_name ?: '');
        $domain_value = $is_edit ? $rule->email_domain : ($prefill_domain ?: '');
        ?>
        <div style="max-width:600px;">
            <h3><?php echo $is_edit ? 'Editar Regla' : 'Añadir Regla'; ?></h3>

            <form method="post" action="<?php echo admin_url('admin-post.php'); ?>">
                <input type="hidden" name="action" value="koux_rule_save" />
                <?php if ($is_edit): ?>
                    <input type="hidden" name="id" value="<?php echo $rule->id; ?>" />
                <?php endif; ?>
                <?php wp_nonce_field('koux_rule_save', 'koux_rule_nonce'); ?>

                <table class="form-table">
                    <tr>
                        <th><label for="rule_name">Nombre de la regla</label></th>
                        <td><input type="text" name="rule_name" id="rule_name" value="<?php echo esc_attr($rule_name_value); ?>" class="regular-text" required placeholder="Ej: Edesur - Factura de Luz" /></td>
                    </tr>
                    <tr>
                        <th><label for="rule_email_domain">Dominio del remitente</label></th>
                        <td>
                            <input type="text" name="email_domain" id="rule_email_domain" value="<?php echo esc_attr($domain_value); ?>" class="regular-text" required placeholder="edesur.com.ar" />
                            <p class="description">Coincide con el dominio del email (ej: edesur.com.ar, facturas.mercadolibre.com)</p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="rule_subject_match">Coincidencia en asunto (opcional)</label></th>
                        <td><input type="text" name="subject_match" id="rule_subject_match" value="<?php echo $is_edit ? esc_attr($rule->subject_match) : ''; ?>" class="regular-text" placeholder="Factura|Comprobante" /></td>
                    </tr>
                    <tr>
                        <th><label for="rule_invoice_type">Tipo de factura</label></th>
                        <td>
                            <select name="invoice_type" id="rule_invoice_type">
                                <option value="auto" <?php selected($is_edit ? $rule->invoice_type : 'auto', 'auto'); ?>>Auto-detectar con IA</option>
                                <option value="service" <?php selected($is_edit ? $rule->invoice_type : '', 'service'); ?>>Servicio</option>
                                <option value="supplier" <?php selected($is_edit ? $rule->invoice_type : '', 'supplier'); ?>>Proveedor/Insumo</option>
                            </select>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="rule_service_type">Tipo de servicio</label></th>
                        <td>
                            <select name="service_type" id="rule_service_type">
                                <option value="">— No aplica / Auto —</option>
                                <option value="luz" <?php selected($is_edit ? $rule->service_type : '', 'luz'); ?>>Luz / Electricidad</option>
                                <option value="internet" <?php selected($is_edit ? $rule->service_type : '', 'internet'); ?>>Internet</option>
                                <option value="gas" <?php selected($is_edit ? $rule->service_type : '', 'gas'); ?>>Gas</option>
                                <option value="agua" <?php selected($is_edit ? $rule->service_type : '', 'agua'); ?>>Agua</option>
                                <option value="alquiler" <?php selected($is_edit ? $rule->service_type : '', 'alquiler'); ?>>Alquiler</option>
                                <option value="telefono" <?php selected($is_edit ? $rule->service_type : '', 'telefono'); ?>>Teléfono</option>
                                <option value="otro" <?php selected($is_edit ? $rule->service_type : '', 'otro'); ?>>Otro</option>
                            </select>
                        </td>
                    </tr>
                    <tr>
                        <th>Es gasto recurrente?</th>
                        <td><input type="checkbox" name="is_recurring" value="1" <?php checked($is_edit ? $rule->is_recurring : true); ?> /></td>
                    </tr>
                    <tr>
                        <th><label for="rule_action_on_process">Acción al procesar</label></th>
                        <td>
                            <select name="action_on_process" id="rule_action_on_process">
                                <option value="register" <?php selected($is_edit ? $rule->action_on_process : 'register', 'register'); ?>>Solo registrar</option>
                                <option value="register_and_pay" <?php selected($is_edit ? $rule->action_on_process : '', 'register_and_pay'); ?>>Registrar y marcar como pagado</option>
                            </select>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="rule_priority">Prioridad</label></th>
                        <td><input type="number" name="priority" id="rule_priority" value="<?php echo $is_edit ? esc_attr($rule->priority) : '10'; ?>" class="small-text" />(menor = mayor prioridad)</td>
                    </tr>
                    <tr>
                        <th>Activo</th>
                        <td><input type="checkbox" name="is_active" value="1" <?php checked($is_edit ? $rule->is_active : true); ?> /></td>
                    </tr>
                </table>

                <p class="submit">
                    <button type="submit" class="button button-primary"><?php echo $is_edit ? 'Actualizar' : 'Crear Regla'; ?></button>
                    <a href="?page=koux-flexible-sync&tab=invoices&invoice_tab=config" class="button">Cancelar</a>
                </p>
            </form>
        </div>
        <?php
    }

    // ═══════════════════════════════════════════════════════════
    //  HANDLERS: IMAP
    // ═══════════════════════════════════════════════════════════

    public static function handle_imap_save() {
        if (!current_user_can('manage_woocommerce')) {
            wp_die('No autorizado.');
        }
        check_admin_referer('koux_imap_save', 'koux_imap_nonce');

        global $wpdb;
        $table = $wpdb->prefix . 'koux_imap_accounts';

        $id = intval($_POST['id'] ?? 0);
        $password = $_POST['password'] ?? '';

        $data = [
            'name'              => sanitize_text_field($_POST['name']),
            'host'              => sanitize_text_field($_POST['host']),
            'port'              => intval($_POST['port']),
            'flags'             => sanitize_text_field($_POST['flags']),
            'username'          => sanitize_text_field($_POST['username']),
            'folder'            => sanitize_text_field($_POST['folder']),
            'processed_folder'  => sanitize_text_field($_POST['processed_folder'] ?? ''),
            'is_active'         => !empty($_POST['is_active']) ? 1 : 0,
            'process_from_date' => sanitize_text_field($_POST['process_from_date'] ?? ''),
        ];

        if (!empty($password)) {
            $data['password_encrypted'] = Koux_IMAP_Email::encrypt($password);
        }

        if ($id) {
            if (empty($data['password_encrypted'])) {
                unset($data['password_encrypted']);
            }
            $wpdb->update($table, $data, ['id' => $id]);
        } else {
            if (empty($data['password_encrypted'])) {
                wp_die('La contraseña es requerida.');
            }
            $wpdb->insert($table, $data);
        }

        wp_redirect(admin_url('admin.php?page=koux-flexible-sync&tab=invoices&invoice_tab=config&saved=1'));
        exit;
    }

    public static function handle_imap_delete() {
        if (!current_user_can('manage_woocommerce')) {
            wp_die('No autorizado.');
        }

        $id = intval($_POST['id'] ?? 0);
        check_admin_referer('koux_imap_delete_' . $id, 'koux_imap_delete_nonce');

        global $wpdb;
        $table = $wpdb->prefix . 'koux_imap_accounts';
        $wpdb->delete($table, ['id' => $id]);

        wp_redirect(admin_url('admin.php?page=koux-flexible-sync&tab=invoices&invoice_tab=config&deleted=1'));
        exit;
    }

    // ═══════════════════════════════════════════════════════════
    //  HANDLERS: RULES
    // ═══════════════════════════════════════════════════════════

    public static function handle_rule_save() {
        if (!current_user_can('manage_woocommerce')) {
            wp_die('No autorizado.');
        }
        check_admin_referer('koux_rule_save', 'koux_rule_nonce');

        global $wpdb;
        $table = $wpdb->prefix . 'koux_email_rules';

        $id = intval($_POST['id'] ?? 0);
        $data = [
            'rule_name'         => sanitize_text_field($_POST['rule_name']),
            'email_domain'      => sanitize_text_field($_POST['email_domain']),
            'subject_match'     => sanitize_text_field($_POST['subject_match'] ?? ''),
            'invoice_type'      => sanitize_text_field($_POST['invoice_type'] ?? 'auto'),
            'service_type'      => sanitize_text_field($_POST['service_type'] ?? ''),
            'is_recurring'      => !empty($_POST['is_recurring']) ? 1 : 0,
            'action_on_process' => sanitize_text_field($_POST['action_on_process'] ?? 'register'),
            'priority'          => intval($_POST['priority'] ?? 10),
            'is_active'         => !empty($_POST['is_active']) ? 1 : 0,
        ];

        if ($id) {
            $wpdb->update($table, $data, ['id' => $id]);
        } else {
            $wpdb->insert($table, $data);
        }

        wp_redirect(admin_url('admin.php?page=koux-flexible-sync&tab=invoices&invoice_tab=config&saved=1'));
        exit;
    }

    public static function handle_rule_delete() {
        if (!current_user_can('manage_woocommerce')) {
            wp_die('No autorizado.');
        }

        $id = intval($_POST['id'] ?? 0);
        check_admin_referer('koux_rule_delete_' . $id, 'koux_rule_delete_nonce');

        global $wpdb;
        $table = $wpdb->prefix . 'koux_email_rules';
        $wpdb->delete($table, ['id' => $id]);

        wp_redirect(admin_url('admin.php?page=koux-flexible-sync&tab=invoices&invoice_tab=config&deleted=1'));
        exit;
    }

    // ═══════════════════════════════════════════════════════════
    //  HANDLERS: PROMPT (backward compat) + MANUAL UPLOAD + RETRY
    // ═══════════════════════════════════════════════════════════

    /**
     * Handle batch JSON processing (legacy, kept for backward compat).
     */
    public static function handle_process_prompt() {
        if (!current_user_can('manage_woocommerce')) {
            wp_die('No autorizado.');
        }
        check_admin_referer('koux_process_prompt', 'koux_process_nonce');

        $json_input = stripslashes($_POST['json_input'] ?? '');
        if (empty(trim($json_input))) {
            wp_die('El JSON está vacío.');
        }

        $pg = new Koux_Prompt_Generator();
        $result = $pg->process_batch_json($json_input);

        set_transient('koux_prompt_result', $result, 60);

        wp_redirect(admin_url('admin.php?page=koux-flexible-sync&tab=invoices&invoice_tab=facturas'));
        exit;
    }

    /**
     * Handle manual invoice upload (text only, no IMAP).
     */
    public static function handle_manual_upload() {
        if (!current_user_can('manage_woocommerce')) {
            wp_die('No autorizado.');
        }
        check_admin_referer('koux_manual_upload', 'koux_manual_upload_nonce');

        global $wpdb;
        $queue_table = $wpdb->prefix . 'koux_invoice_queue';

        $wpdb->insert($queue_table, [
            'email_from'    => sanitize_email($_POST['manual_from'] ?? 'manual@upload'),
            'email_subject' => sanitize_text_field($_POST['manual_subject'] ?? 'Subida manual'),
            'email_date'    => current_time('mysql'),
            'raw_text'      => sanitize_textarea_field($_POST['manual_text'] ?? ''),
            'status'        => 'pending',
        ]);

        wp_redirect(admin_url('admin.php?page=koux-flexible-sync&tab=invoices&invoice_tab=facturas&uploaded=1'));
        exit;
    }

    /**
     * Handle retry action for errored invoices.
     */
    public static function handle_retry() {
        if (!current_user_can('manage_woocommerce')) {
            wp_die('No autorizado.');
        }
        check_admin_referer('koux_invoice_retry', 'koux_invoice_retry_nonce');

        global $wpdb;
        $queue_table = $wpdb->prefix . 'koux_invoice_queue';

        $wpdb->query(
            "UPDATE {$queue_table} SET status = 'pending', error_message = NULL
             WHERE status = 'error'"
        );

        wp_redirect(admin_url('admin.php?page=koux-flexible-sync&tab=invoices&invoice_tab=config&retry=1'));
        exit;
    }

    /**
     * AJAX: Quick-create an automation rule from an email row.
     */
    public static function ajax_create_rule_quick() {
        if (!current_user_can('manage_woocommerce') || !wp_verify_nonce($_POST['_ajax_nonce'] ?? '', 'koux_ajax_nonce')) {
            wp_send_json_error(['error' => 'No autorizado.']);
        }

        $domain = sanitize_text_field($_POST['domain'] ?? '');
        $from   = sanitize_text_field($_POST['from'] ?? '');
        $name   = sanitize_text_field($_POST['name'] ?? '');
        $type   = sanitize_text_field($_POST['type'] ?? 'auto');
        $service = sanitize_text_field($_POST['service'] ?? '');

        if (empty($domain) || empty($name)) {
            wp_send_json_error(['error' => 'Dominio y nombre requeridos.']);
        }

        global $wpdb;
        $table = $wpdb->prefix . 'koux_email_rules';

        // Check if rule already exists for this domain
        $existing = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$table} WHERE email_domain = %s LIMIT 1",
            $domain
        ));
        if ($existing) {
            wp_send_json_error(['error' => 'Ya existe una regla para este dominio.']);
        }

        $wpdb->insert($table, [
            'rule_name'         => $name,
            'email_domain'      => $domain,
            'subject_match'     => '',
            'invoice_type'      => $type,
            'service_type'      => $service,
            'is_recurring'      => 1,
            'action_on_process' => 'register',
            'is_active'         => 1,
            'priority'          => 10,
        ]);

        wp_send_json_success(['message' => 'Regla creada correctamente.']);
    }

    /**
     * AJAX: Browse an IMAP account's inbox and return recent emails.
     */
    public static function ajax_browse_inbox() {
        if (!current_user_can('manage_woocommerce') || !wp_verify_nonce($_POST['_ajax_nonce'] ?? '', 'koux_ajax_nonce')) {
            wp_send_json_error(['error' => 'No autorizado.']);
        }

        $account_id = intval($_POST['account_id'] ?? 0);
        $limit = min(50, max(5, intval($_POST['limit'] ?? 20)));
        if (!$account_id) {
            wp_send_json_error(['error' => 'Cuenta IMAP no especificada.']);
        }

        global $wpdb;
        $imap_table = $wpdb->prefix . 'koux_imap_accounts';
        $account = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$imap_table} WHERE id = %d", $account_id));
        if (!$account) {
            wp_send_json_error(['error' => 'Cuenta IMAP no encontrada.']);
        }

        try {
            $imap = new Koux_IMAP_Email();
            $emails = $imap->browse_recent($account, $limit);

            // Sanitize for JSON
            $safe_emails = [];
            foreach ($emails as $email) {
                $safe_emails[] = [
                    'uid'          => intval($email['uid']),
                    'msg_num'      => intval($email['msg_num']),
                    'from'         => [
                        'email'  => $email['from']['email'] ?? '',
                        'domain' => $email['from']['domain'] ?? '',
                        'name'   => $email['from']['name'] ?? '',
                    ],
                    'subject'      => mb_substr($email['subject'] ?? '', 0, 200),
                    'date'         => $email['date'] ?? '',
                    'seen'         => !empty($email['seen']),
                    'size'         => intval($email['size'] ?? 0),
                    'matched_rule' => $email['matched_rule'] ? [
                        'id'          => intval($email['matched_rule']->id),
                        'rule_name'   => $email['matched_rule']->rule_name,
                        'invoice_type'=> $email['matched_rule']->invoice_type,
                        'service_type'=> $email['matched_rule']->service_type,
                    ] : null,
                ];
            }

            wp_send_json_success([
                'emails'       => $safe_emails,
                'account_name' => $account->name,
                'total'        => count($safe_emails),
            ]);
        } catch (\Exception $e) {
            wp_send_json_error(['error' => 'Error al conectar con IMAP: ' . $e->getMessage()]);
        }
    }

    /**
     * AJAX: Add an email from the inbox browser to the processing queue.
     */
    public static function ajax_add_email_to_queue() {
        if (!current_user_can('manage_woocommerce') || !wp_verify_nonce($_POST['_ajax_nonce'] ?? '', 'koux_ajax_nonce')) {
            wp_send_json_error(['error' => 'No autorizado.']);
        }

        $email_from    = sanitize_text_field($_POST['email_from'] ?? '');
        $email_subject = sanitize_text_field($_POST['email_subject'] ?? '(sin asunto)');
        $email_date    = sanitize_text_field($_POST['email_date'] ?? current_time('mysql'));
        $domain        = sanitize_text_field($_POST['domain'] ?? '');
        $account_id    = intval($_POST['account_id'] ?? 0);
        $uid           = intval($_POST['uid'] ?? 0);

        if (empty($email_from)) {
            wp_send_json_error(['error' => 'Remitente requerido.']);
        }

        global $wpdb;
        $queue_table = $wpdb->prefix . 'koux_invoice_queue';
        $rules_table = $wpdb->prefix . 'koux_email_rules';

        // Find matching rule by domain
        $matched_rule_id = null;
        if (!empty($domain)) {
            $rule = $wpdb->get_row($wpdb->prepare(
                "SELECT id FROM {$rules_table} WHERE is_active = 1 AND email_domain = %s ORDER BY priority ASC LIMIT 1",
                $domain
            ));
            if ($rule) {
                $matched_rule_id = $rule->id;
            }
        }

        // If account_id and uid are provided, try to download email content from IMAP
        $raw_text = '';
        $attachment_filename = null;
        if ($account_id > 0 && $uid > 0) {
            try {
                $imap_table = $wpdb->prefix . 'koux_imap_accounts';
                $account = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$imap_table} WHERE id = %d", $account_id));
                if ($account) {
                    $imap = new Koux_IMAP_Email();
                    if ($imap->connect($account)) {
                        $attachments = $imap->fetch_attachments($uid);
                        if (!empty($attachments)) {
                            $extractor = new Koux_PDF_Extractor();
                            foreach ($attachments as $att) {
                                if (strtolower(pathinfo($att['filename'], PATHINFO_EXTENSION)) === 'pdf') {
                                    $text = $extractor->extract_text($att['tmp_path']);
                                    if (!empty(trim($text))) {
                                        $raw_text = $text;
                                        $attachment_filename = $att['filename'];
                                        break;
                                    }
                                }
                            }
                            foreach ($attachments as $att) {
                                if (file_exists($att['tmp_path'])) {
                                    @unlink($att['tmp_path']);
                                }
                            }
                        }
                        $imap->disconnect();
                    }
                }
            } catch (\Exception $e) {
                error_log('KouX: Error downloading email from IMAP: ' . $e->getMessage());
            }
        }

        $wpdb->insert($queue_table, [
            'email_from'          => $email_from,
            'email_subject'       => $email_subject,
            'email_date'          => $email_date,
            'raw_text'            => $raw_text,
            'status'              => 'pending',
            'matched_rule_id'     => $matched_rule_id,
            'attachment_filename' => $attachment_filename,
        ]);

        if ($wpdb->insert_id) {
            wp_send_json_success([
                'message' => 'Email agregado a la cola.',
                'queue_id' => $wpdb->insert_id,
                'has_content' => !empty($raw_text),
            ]);
        } else {
            wp_send_json_error(['error' => 'Error al insertar en la cola.']);
        }
    }

    /**
     * AJAX: Batch add emails from the inbox browser to the processing queue.
     * Accepts array of {account_id, uid, from, subject, date, domain} and
     * downloads actual content/attachments from IMAP.
     */
    public static function ajax_add_emails_batch_to_queue() {
        if (!current_user_can('manage_woocommerce') || !wp_verify_nonce($_POST['_ajax_nonce'] ?? '', 'koux_ajax_nonce')) {
            wp_send_json_error(['error' => 'No autorizado.']);
        }

        $emails = json_decode(stripslashes($_POST['emails'] ?? '[]'), true);
        if (empty($emails) || !is_array($emails)) {
            wp_send_json_error(['error' => 'No se seleccionaron emails.']);
        }

        global $wpdb;
        $queue_table = $wpdb->prefix . 'koux_invoice_queue';
        $rules_table = $wpdb->prefix . 'koux_email_rules';
        $added = 0;
        $errors = 0;

        foreach ($emails as $email) {
            $email_from    = sanitize_text_field($email['from'] ?? '');
            $email_subject = sanitize_text_field($email['subject'] ?? '(sin asunto)');
            $email_date    = sanitize_text_field($email['date'] ?? current_time('mysql'));
            $domain        = sanitize_text_field($email['domain'] ?? '');
            $account_id    = intval($email['account_id'] ?? 0);
            $uid           = intval($email['uid'] ?? 0);

            if (empty($email_from)) {
                $errors++;
                continue;
            }

            // Find matching rule
            $matched_rule_id = null;
            if (!empty($domain)) {
                $rule = $wpdb->get_row($wpdb->prepare(
                    "SELECT id FROM {$rules_table} WHERE is_active = 1 AND email_domain = %s ORDER BY priority ASC LIMIT 1",
                    $domain
                ));
                if ($rule) {
                    $matched_rule_id = $rule->id;
                }
            }

            // Download content from IMAP
            $raw_text = '';
            $attachment_filename = null;
            if ($account_id > 0 && $uid > 0) {
                try {
                    $imap_table = $wpdb->prefix . 'koux_imap_accounts';
                    $account = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$imap_table} WHERE id = %d", $account_id));
                    if ($account) {
                        $imap = new Koux_IMAP_Email();
                        if ($imap->connect($account)) {
                            $attachments = $imap->fetch_attachments($uid);
                            if (!empty($attachments)) {
                                $extractor = new Koux_PDF_Extractor();
                                foreach ($attachments as $att) {
                                    if (strtolower(pathinfo($att['filename'], PATHINFO_EXTENSION)) === 'pdf') {
                                        $text = $extractor->extract_text($att['tmp_path']);
                                        if (!empty(trim($text))) {
                                            $raw_text = $text;
                                            $attachment_filename = $att['filename'];
                                            break;
                                        }
                                    }
                                }
                                foreach ($attachments as $att) {
                                    if (file_exists($att['tmp_path'])) {
                                        @unlink($att['tmp_path']);
                                    }
                                }
                            }
                            $imap->disconnect();
                        }
                    }
                } catch (\Exception $e) {
                    error_log('KouX: Error downloading email from IMAP: ' . $e->getMessage());
                }
            }

            $result = $wpdb->insert($queue_table, [
                'email_from'          => $email_from,
                'email_subject'       => $email_subject,
                'email_date'          => $email_date,
                'raw_text'            => $raw_text,
                'status'              => 'pending',
                'matched_rule_id'     => $matched_rule_id,
                'attachment_filename' => $attachment_filename,
            ]);

            if ($result) {
                $added++;
            } else {
                $errors++;
            }
        }

        wp_send_json_success([
            'added'  => $added,
            'errors' => $errors,
            'total'  => count($emails),
        ]);
    }

    /**
     * AJAX: Process inbox emails directly: download from IMAP, extract text,
     * send to DeepSeek, apply business rules, write to Django.
     */
    public static function ajax_process_inbox_emails() {
        if (!current_user_can('manage_woocommerce') || !wp_verify_nonce($_POST['_ajax_nonce'] ?? '', 'koux_ajax_nonce')) {
            wp_send_json_error(['error' => 'No autorizado.']);
        }

        $emails = json_decode(stripslashes($_POST['emails'] ?? '[]'), true);
        if (empty($emails) || !is_array($emails)) {
            wp_send_json_error(['error' => 'No se seleccionaron emails.']);
        }

        global $wpdb;
        $queue_table = $wpdb->prefix . 'koux_invoice_queue';
        $rules_table = $wpdb->prefix . 'koux_email_rules';
        $imap_table = $wpdb->prefix . 'koux_imap_accounts';
        $processed = 0;
        $errors = 0;
        $comprobantes = 0;

        $deepseek = new Koux_DeepSeek_API();
        $processor = new Koux_Invoice_Processor();
        $payment_manager = new Koux_Payment_Manager();

        foreach ($emails as $email) {
            $email_from    = sanitize_text_field($email['from'] ?? '');
            $email_subject = sanitize_text_field($email['subject'] ?? '(sin asunto)');
            $email_date    = sanitize_text_field($email['date'] ?? current_time('mysql'));
            $domain        = sanitize_text_field($email['domain'] ?? '');
            $account_id    = intval($email['account_id'] ?? 0);
            $uid           = intval($email['uid'] ?? 0);

            if (empty($email_from)) { $errors++; continue; }

            try {
                // Find matching rule
                $matched_rule_id = null;
                $rule_obj = null;
                if (!empty($domain)) {
                    $rule = $wpdb->get_row($wpdb->prepare(
                        "SELECT * FROM {$rules_table} WHERE is_active = 1 AND email_domain = %s ORDER BY priority ASC LIMIT 1",
                        $domain
                    ));
                    if ($rule) {
                        $matched_rule_id = $rule->id;
                        $rule_obj = (object) [
                            'invoice_type' => $rule->invoice_type,
                            'service_type' => $rule->service_type ?? '',
                        ];
                    }
                }

                // Download content from IMAP
                $raw_text = '';
                $attachment_filename = null;
                if ($account_id > 0 && $uid > 0) {
                    $account = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$imap_table} WHERE id = %d", $account_id));
                    if ($account) {
                        $imap = new Koux_IMAP_Email();
                        if ($imap->connect($account)) {
                            $attachments = $imap->fetch_attachments($uid);
                            if (!empty($attachments)) {
                                $extractor = new Koux_PDF_Extractor();
                                foreach ($attachments as $att) {
                                    if (strtolower(pathinfo($att['filename'], PATHINFO_EXTENSION)) === 'pdf') {
                                        $text = $extractor->extract_text($att['tmp_path']);
                                        if (!empty(trim($text))) {
                                            $raw_text = $text;
                                            $attachment_filename = $att['filename'];
                                            break;
                                        }
                                    }
                                }
                                foreach ($attachments as $att) {
                                    if (file_exists($att['tmp_path'])) { @unlink($att['tmp_path']); }
                                }
                            }
                            $imap->disconnect();
                        }
                    }
                }

                if (empty($raw_text)) {
                    $wpdb->insert($queue_table, [
                        'email_from'          => $email_from,
                        'email_subject'       => $email_subject,
                        'email_date'          => $email_date,
                        'raw_text'            => '',
                        'status'              => 'pending',
                        'matched_rule_id'     => $matched_rule_id,
                        'attachment_filename' => $attachment_filename,
                        'error_message'       => 'Sin contenido extraíble del PDF',
                    ]);
                    $errors++;
                    continue;
                }

                // Analyze with DeepSeek
                $deepseek_result = $deepseek->analyze_text($raw_text, $rule_obj);

                // Apply business rules
                $process_result = $processor->process($deepseek_result, $rule_obj);

                // Create payment order
                $payment_id = $payment_manager->create_from_invoice($deepseek_result, $process_result);

                // Insert to queue as done
                $wpdb->insert($queue_table, [
                    'email_from'           => $email_from,
                    'email_subject'        => $email_subject,
                    'email_date'           => $email_date,
                    'raw_text'             => $raw_text,
                    'deepseek_response'    => json_encode($deepseek_result, JSON_UNESCAPED_UNICODE),
                    'matched_rule_id'      => $matched_rule_id,
                    'invoice_type'         => $deepseek_result['tipo_documento'] ?? 'unknown',
                    'attachment_filename'  => $attachment_filename,
                    'django_comprobante_id'=> $process_result['comprobante_id'] ?? null,
                    'payment_order_id'     => $payment_id,
                    'status'               => 'done',
                    'processed_at'         => current_time('mysql'),
                ]);

                $processed++;
                if (!empty($process_result['comprobante_id'])) {
                    $comprobantes++;
                }

            } catch (\Exception $e) {
                $errors++;
                $wpdb->insert($queue_table, [
                    'email_from'      => $email_from,
                    'email_subject'   => $email_subject,
                    'email_date'      => $email_date,
                    'raw_text'        => $raw_text ?? '',
                    'status'          => 'error',
                    'matched_rule_id' => $matched_rule_id ?? null,
                    'error_message'   => $e->getMessage(),
                ]);
                error_log('KouX: Error processing inbox email: ' . $e->getMessage());
            }
        }

        wp_send_json_success([
            'processed'    => $processed,
            'errors'       => $errors,
            'total'        => count($emails),
            'comprobantes' => $comprobantes,
        ]);
    }
}
