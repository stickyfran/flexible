-- Perfil de PIN rápido por usuario y preferencia "no vencer en móvil" para MariaDB 11.4+
CREATE TABLE IF NOT EXISTS usuarios_pin_perfil (
    user_id INT NOT NULL PRIMARY KEY,
    pin_hash VARCHAR(255) NOT NULL DEFAULT '',
    pin_no_expire_mobile TINYINT(1) NOT NULL DEFAULT 0,
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
