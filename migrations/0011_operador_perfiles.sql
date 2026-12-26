-- Sistema de Perfiles de Operador con PIN bajo cada usuario de login.
-- Permite que un usuario principal (ej. "koux") tenga múltiples perfiles de operador
-- (Franco, Bruno, Maca, etc.), cada uno con su propio PIN y registro en auditoría.

CREATE TABLE IF NOT EXISTS usuarios_operador_perfil (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    nombre VARCHAR(80) NOT NULL,
    pin_hash VARCHAR(255) NOT NULL,
    pin_len TINYINT UNSIGNED NOT NULL DEFAULT 4,
    color VARCHAR(24) NOT NULL DEFAULT '#6366f1',
    es_admin_perfiles TINYINT(1) NOT NULL DEFAULT 0,
    activo TINYINT(1) NOT NULL DEFAULT 1,
    orden INT NOT NULL DEFAULT 0,
    creado_en DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    actualizado_en DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    UNIQUE KEY uq_user_operador_nombre (user_id, nombre),
    KEY idx_user_operador (user_id, activo, orden)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE auditoria_registroauditoria
    ADD COLUMN IF NOT EXISTS operador_nombre VARCHAR(80) NOT NULL DEFAULT '';
