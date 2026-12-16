-- Fase 6 Prep: Triggers de auditoría en MariaDB para reemplazar django-simple-history
-- Ejecutar únicamente al retirar Django en Fase 6.

DELIMITER $$

DROP TRIGGER IF EXISTS trg_koux_modelo_precio_update$$
CREATE TRIGGER trg_koux_modelo_precio_update
AFTER UPDATE ON produccion_modelo
FOR EACH ROW
BEGIN
    IF OLD.precio_lista <> NEW.precio_lista THEN
        INSERT INTO produccion_historicalmodelo (
            id, nombre, talle, color, genero, woocommerce_sku,
            precio_lista, categoria_precio, costo_al_ajustar, ultimo_ajuste_precio_en,
            is_deleted, history_date, history_change_reason, history_type
        ) VALUES (
            NEW.id, NEW.nombre, NEW.talle, NEW.color, NEW.genero, NEW.woocommerce_sku,
            NEW.precio_lista, NEW.categoria_precio, NEW.costo_al_ajustar, NEW.ultimo_ajuste_precio_en,
            NEW.is_deleted, NOW(6), 'Trigger MariaDB Rust Fase 6', '~'
        );
    END IF;
END$$

DELIMITER ;
