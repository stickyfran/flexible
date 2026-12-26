-- Cliente de Email multi-cuenta (IMAP + SMTP) para Koux Flexible.
-- Tablas separadas de chat_center_conversacionchat y notificaciones_notificacion
-- para no generar notificaciones ni sumar a los badges globales.

CREATE TABLE IF NOT EXISTS email_cuenta (
    id INT AUTO_INCREMENT PRIMARY KEY,
    nombre VARCHAR(120) NOT NULL DEFAULT '',
    email VARCHAR(255) NOT NULL DEFAULT '',
    imap_host VARCHAR(255) NOT NULL DEFAULT '',
    imap_port INT NOT NULL DEFAULT 993,
    imap_tls VARCHAR(20) NOT NULL DEFAULT 'tls',
    imap_user VARCHAR(255) NOT NULL DEFAULT '',
    imap_password VARCHAR(512) NOT NULL DEFAULT '',
    smtp_host VARCHAR(255) NOT NULL DEFAULT '',
    smtp_port INT NOT NULL DEFAULT 587,
    smtp_tls VARCHAR(20) NOT NULL DEFAULT 'starttls',
    smtp_user VARCHAR(255) NOT NULL DEFAULT '',
    smtp_password VARCHAR(512) NOT NULL DEFAULT '',
    activa TINYINT(1) NOT NULL DEFAULT 1,
    ultimo_uid_inbox INT UNSIGNED NOT NULL DEFAULT 0,
    ultimo_sync DATETIME(6) NULL,
    ultimo_error TEXT NOT NULL,
    creado_en DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    actualizado_en DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS email_mensaje (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    cuenta_id INT NOT NULL,
    carpeta VARCHAR(20) NOT NULL DEFAULT 'INBOX',
    uid_imap INT UNSIGNED NOT NULL DEFAULT 0,
    message_id VARCHAR(255) NOT NULL DEFAULT '',
    in_reply_to VARCHAR(255) NOT NULL DEFAULT '',
    thread_key VARCHAR(255) NOT NULL DEFAULT '',
    direccion VARCHAR(20) NOT NULL DEFAULT 'entrante',
    de_nombre VARCHAR(255) NOT NULL DEFAULT '',
    de_email VARCHAR(255) NOT NULL DEFAULT '',
    para_emails TEXT NOT NULL,
    cc_emails TEXT NOT NULL,
    asunto VARCHAR(500) NOT NULL DEFAULT '',
    snippet VARCHAR(300) NOT NULL DEFAULT '',
    cuerpo_texto LONGTEXT NOT NULL,
    cuerpo_html LONGTEXT NOT NULL,
    adjuntos_json TEXT NOT NULL,
    leido TINYINT(1) NOT NULL DEFAULT 0,
    destacado TINYINT(1) NOT NULL DEFAULT 0,
    estado_envio VARCHAR(30) NOT NULL DEFAULT 'recibido',
    error_detalle TEXT NOT NULL,
    fecha DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    cliente_id BIGINT NULL,
    creado_en DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    KEY idx_email_cuenta_carpeta_fecha (cuenta_id, carpeta, fecha),
    KEY idx_email_cuenta_carpeta_uid (cuenta_id, carpeta, uid_imap),
    KEY idx_email_cuenta_msgid (cuenta_id, message_id(120)),
    KEY idx_email_cliente (cliente_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
