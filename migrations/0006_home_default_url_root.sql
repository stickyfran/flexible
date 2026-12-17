-- Migración 0006: Quitar prefijo /ui/ de home_default_url al pasar Rust a raíz
ALTER TABLE produccion_configuracionsistema
    MODIFY COLUMN home_default_url VARCHAR(120) NOT NULL DEFAULT '/ventas';

UPDATE produccion_configuracionsistema
SET home_default_url = REPLACE(home_default_url, '/ui/', '/')
WHERE home_default_url LIKE '/ui/%';
