-- Credenciales y modo de API de Correo Argentino (MiCorreo / PAQ.AR / Web OER) para MariaDB 11.4+
ALTER TABLE produccion_configuracionintegraciones
    ADD COLUMN IF NOT EXISTS correo_api_mode VARCHAR(20) NOT NULL DEFAULT 'web';

ALTER TABLE produccion_configuracionintegraciones
    ADD COLUMN IF NOT EXISTS correo_api_user VARCHAR(160) NOT NULL DEFAULT '';

ALTER TABLE produccion_configuracionintegraciones
    ADD COLUMN IF NOT EXISTS correo_api_password VARCHAR(255) NOT NULL DEFAULT '';

ALTER TABLE produccion_configuracionintegraciones
    ADD COLUMN IF NOT EXISTS correo_api_token VARCHAR(512) NOT NULL DEFAULT '';

ALTER TABLE produccion_configuracionintegraciones
    ADD COLUMN IF NOT EXISTS correo_customer_id VARCHAR(80) NOT NULL DEFAULT '';
