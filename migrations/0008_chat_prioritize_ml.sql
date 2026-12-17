-- Priorizar Mercado Libre arriba en el Chat Center (activado por defecto) para MariaDB 11.4+
ALTER TABLE produccion_configuracionsistema
    ADD COLUMN IF NOT EXISTS chat_prioritize_ml TINYINT(1) NOT NULL DEFAULT 1;
