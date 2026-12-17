-- Defaultear Chat Heads (Burbujas Flotantes) a APAGADO (0) por defecto en MariaDB 11.4+
ALTER TABLE produccion_configuracionsistema
    ADD COLUMN IF NOT EXISTS chat_bubbles_enabled TINYINT(1) NOT NULL DEFAULT 0;

ALTER TABLE produccion_configuracionsistema
    MODIFY COLUMN chat_bubbles_enabled TINYINT(1) NOT NULL DEFAULT 0;

ALTER TABLE produccion_configuracionsistema
    MODIFY COLUMN chat_bubbles_desktop TINYINT(1) NOT NULL DEFAULT 0;

ALTER TABLE produccion_configuracionsistema
    MODIFY COLUMN chat_bubbles_mobile TINYINT(1) NOT NULL DEFAULT 0;

UPDATE produccion_configuracionsistema
SET chat_bubbles_enabled = 0,
    chat_bubbles_desktop = 0,
    chat_bubbles_mobile = 0;
