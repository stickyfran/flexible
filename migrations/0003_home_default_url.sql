-- Migración 0003: Preferencia de página de inicio por defecto (Home configurable)
-- Compatible con MariaDB 11.4+

ALTER TABLE produccion_configuracionsistema
    ADD COLUMN IF NOT EXISTS home_default_url VARCHAR(120) NOT NULL DEFAULT '/ui/ventas';
