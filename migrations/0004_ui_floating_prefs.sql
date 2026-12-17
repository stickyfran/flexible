-- Preferencias de visibilidad de widgets flotantes (Desktop y Móvil) en MariaDB 11.4+
ALTER TABLE produccion_configuracionsistema
    ADD COLUMN IF NOT EXISTS chat_bubbles_desktop TINYINT(1) NOT NULL DEFAULT 1;

ALTER TABLE produccion_configuracionsistema
    ADD COLUMN IF NOT EXISTS chat_bubbles_mobile TINYINT(1) NOT NULL DEFAULT 1;

ALTER TABLE produccion_configuracionsistema
    ADD COLUMN IF NOT EXISTS fab_nueva_venta_mobile TINYINT(1) NOT NULL DEFAULT 1;
