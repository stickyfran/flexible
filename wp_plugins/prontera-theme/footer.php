<?php
/**
 * PronteraTheme — Footer
 *
 * Cierra el #cb-app y ejecuta wp_footer().
 *
 * @package PronteraTheme
 */

if (!defined('ABSPATH')) { exit; }

$cb_opts        = class_exists('Koux_Catalogo_Beta') ? Koux_Catalogo_Beta::get_options() : [];
$footer_enabled = !isset($cb_opts['catalogo_beta_footer_enabled']) || !empty($cb_opts['catalogo_beta_footer_enabled']);
$footer_copy    = $cb_opts['catalogo_beta_footer_copyright'] ?? ('© ' . date('Y') . ' KOUX. Todos los derechos reservados.');
$footer_pay     = !isset($cb_opts['catalogo_beta_footer_show_payments']) || !empty($cb_opts['catalogo_beta_footer_show_payments']);
$footer_ship    = !isset($cb_opts['catalogo_beta_footer_show_shipping']) || !empty($cb_opts['catalogo_beta_footer_show_shipping']);
?>

<?php do_action('prontera_before_footer'); ?>

<?php if ($footer_enabled): ?>
<footer class="cb-footer" role="contentinfo">
    <div class="cb-footer-container">
        <?php if ($footer_pay || $footer_ship): ?>
        <div class="cb-footer-badges">
            <?php if ($footer_pay): ?>
            <div class="cb-footer-badge-item">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="1" y="4" width="22" height="16" rx="2" ry="2"/><line x1="1" y1="10" x2="23" y2="10"/></svg>
                <span>Hasta 6 Cuotas Sin Interés con Mercado Pago</span>
            </div>
            <?php endif; ?>
            <?php if ($footer_ship): ?>
            <div class="cb-footer-badge-item">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="1" y="3" width="15" height="13"/><polygon points="16 8 20 8 23 11 23 16 16 16 16 8"/><circle cx="5.5" cy="18.5" r="2.5"/><circle cx="18.5" cy="18.5" r="2.5"/></svg>
                <span>Envíos a Todo el País</span>
            </div>
            <?php endif; ?>
        </div>
        <?php endif; ?>
        
        <!-- Nuevos links legales y contacto -->
        <div class="cb-footer-contact" style="margin-top: 20px; margin-bottom: 20px; font-size: 11px; color: rgba(255,255,255,0.6); line-height: 1.6;">
            <p>cueros@koux.com.ar | Malabia 15, Villa Crespo, C.A.B.A., C.P.A: C1414DLA</p>
            <p>Teléfono: (+54) 9 11 4857-2351 | Whatsapp: (+54) 9 11 2397-7082</p>
        </div>
        
        <div class="cb-footer-legal" style="display: flex; justify-content: center; gap: 15px; margin-bottom: 20px; font-size: 11px;">
            <a href="#" style="color: rgba(255,255,255,0.8); text-decoration: underline;">Defensa del Consumidor</a>
            <span style="color: rgba(255,255,255,0.2);">|</span>
            <a href="#" style="color: rgba(255,255,255,0.8); text-decoration: underline;">Botón de Arrepentimiento</a>
        </div>

        <p class="cb-footer-copy"><?php echo esc_html($footer_copy); ?></p>
    </div>
</footer>
<?php endif; ?>

</div><!-- /#cb-app -->

<?php do_action('prontera_after_footer'); ?>

<?php wp_footer(); ?>

</body>
</html>
