-- Fase 6 Prep: Triggers de auditoría en MariaDB para reemplazar django-simple-history
-- Ejecutar únicamente al retirar Django en Fase 6.

DELIMITER $$

DROP TRIGGER IF EXISTS trg_koux_pedido_estado_update$$
CREATE TRIGGER trg_koux_pedido_estado_update
AFTER UPDATE ON ventas_pedido
FOR EACH ROW
BEGIN
    IF OLD.estado_envio <> NEW.estado_envio OR OLD.monto_total <> NEW.monto_total THEN
        INSERT INTO auditoria_registroauditoria (
            fecha, accion, modelo, objeto_id, objeto_repr, cambios, ip, usuario_id
        ) VALUES (
            NOW(6),
            'EDITAR',
            'Pedido',
            NEW.id,
            CONCAT('Trigger MariaDB: estado_envio ', OLD.estado_envio, ' -> ', NEW.estado_envio),
            JSON_OBJECT('monto_ant', OLD.monto_total, 'monto_nuevo', NEW.monto_total),
            NULL,
            NULL
        );
    END IF;
END$$

DROP TRIGGER IF EXISTS trg_koux_comprobante_cae_update$$
CREATE TRIGGER trg_koux_comprobante_cae_update
AFTER UPDATE ON fiscal_comprobanteventa
FOR EACH ROW
BEGIN
    IF COALESCE(OLD.cae, '') <> COALESCE(NEW.cae, '') AND NEW.cae IS NOT NULL AND NEW.cae <> '' THEN
        INSERT INTO auditoria_registroauditoria (
            fecha, accion, modelo, objeto_id, objeto_repr, cambios, ip, usuario_id
        ) VALUES (
            NOW(6),
            'EDITAR',
            'ComprobanteVenta',
            NEW.id,
            CONCAT('Trigger MariaDB: CAE autorizado ', NEW.cae),
            JSON_OBJECT('punto_venta', NEW.punto_venta, 'numero', NEW.numero, 'total', NEW.total),
            NULL,
            NULL
        );
    END IF;
END$$

DELIMITER ;
