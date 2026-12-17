-- Migración 0002: Chat Center 2.0 (ML Unificado, MCP/Auto-Respuestas y Burbujas Flotantes)
-- Compatible con MariaDB 11.4+

ALTER TABLE chat_center_conversacionchat
    ADD COLUMN IF NOT EXISTS auto_reply_enabled TINYINT(1) NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS ml_item_id VARCHAR(64) NOT NULL DEFAULT '',
    ADD COLUMN IF NOT EXISTS ml_order_id VARCHAR(64) NOT NULL DEFAULT '',
    ADD COLUMN IF NOT EXISTS ml_claim_id VARCHAR(64) NOT NULL DEFAULT '';

ALTER TABLE chat_center_mensajechat
    ADD COLUMN IF NOT EXISTS origen_respuesta VARCHAR(20) NOT NULL DEFAULT 'human';

ALTER TABLE produccion_configuracionsistema
    ADD COLUMN IF NOT EXISTS chat_bubbles_enabled TINYINT(1) NOT NULL DEFAULT 1;

CREATE TABLE IF NOT EXISTS chat_center_autoreplyrule (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    nombre VARCHAR(120) NOT NULL,
    canal VARCHAR(30) NOT NULL DEFAULT 'todos',
    keywords_csv VARCHAR(500) NOT NULL DEFAULT '',
    solo_fuera_horario TINYINT(1) NOT NULL DEFAULT 0,
    hora_inicio VARCHAR(5) NOT NULL DEFAULT '09:00',
    hora_fin VARCHAR(5) NOT NULL DEFAULT '19:00',
    modo VARCHAR(20) NOT NULL DEFAULT 'suggest',
    respuesta_template LONGTEXT NOT NULL,
    activo TINYINT(1) NOT NULL DEFAULT 1,
    creado_en DATETIME(6) NOT NULL,
    INDEX idx_chat_autoreply_activo (activo, canal)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
