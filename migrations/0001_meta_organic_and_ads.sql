-- Migración 0001: Módulo Instagram/Facebook Orgánico + Meta Ads (Koux Flexible)
-- Compatible con MariaDB 11.4+

ALTER TABLE chat_center_configuracionmeta
    ADD COLUMN IF NOT EXISTS ad_account_id VARCHAR(64) NOT NULL DEFAULT '',
    ADD COLUMN IF NOT EXISTS pixel_id VARCHAR(64) NOT NULL DEFAULT '',
    ADD COLUMN IF NOT EXISTS capi_access_token LONGTEXT NULL,
    ADD COLUMN IF NOT EXISTS token_expires_at DATETIME(6) NULL,
    ADD COLUMN IF NOT EXISTS moneda_cuenta VARCHAR(3) NOT NULL DEFAULT 'ARS';

CREATE TABLE IF NOT EXISTS meta_publicacion (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    plataforma VARCHAR(20) NOT NULL DEFAULT 'instagram',
    tipo_formato VARCHAR(20) NOT NULL DEFAULT 'image',
    estado VARCHAR(20) NOT NULL DEFAULT 'borrador',
    copy_texto LONGTEXT NOT NULL,
    hashtags TEXT NOT NULL,
    media_urls_json LONGTEXT NOT NULL,
    modelo_id BIGINT NULL,
    programada_para DATETIME(6) NULL,
    publicada_en DATETIME(6) NULL,
    ig_creation_id VARCHAR(120) NOT NULL DEFAULT '',
    ig_media_id VARCHAR(120) NOT NULL DEFAULT '',
    fb_post_id VARCHAR(120) NOT NULL DEFAULT '',
    permalink VARCHAR(500) NOT NULL DEFAULT '',
    error_detalle LONGTEXT NOT NULL,
    creado_por_id INT NULL,
    creado_en DATETIME(6) NOT NULL,
    actualizado_en DATETIME(6) NOT NULL,
    INDEX idx_meta_pub_estado (estado, programada_para),
    INDEX idx_meta_pub_modelo (modelo_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS meta_publicacion_metrica (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    publicacion_id BIGINT NOT NULL,
    fecha_snapshot DATETIME(6) NOT NULL,
    impresiones INT NOT NULL DEFAULT 0,
    alcance INT NOT NULL DEFAULT 0,
    likes INT NOT NULL DEFAULT 0,
    comentarios INT NOT NULL DEFAULT 0,
    compartidos INT NOT NULL DEFAULT 0,
    guardados INT NOT NULL DEFAULT 0,
    clics_perfil INT NOT NULL DEFAULT 0,
    engagement_rate DECIMAL(6,2) NOT NULL DEFAULT 0.00,
    INDEX idx_meta_pub_met_pub (publicacion_id, fecha_snapshot)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS meta_campana (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    meta_campaign_id VARCHAR(64) NOT NULL UNIQUE,
    nombre VARCHAR(255) NOT NULL,
    objetivo VARCHAR(80) NOT NULL DEFAULT '',
    estado VARCHAR(30) NOT NULL DEFAULT 'PAUSED',
    presupuesto_diario DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    presupuesto_total DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    moneda VARCHAR(3) NOT NULL DEFAULT 'ARS',
    modelo_id BIGINT NULL,
    utm_campaign VARCHAR(150) NOT NULL DEFAULT '',
    sincronizado_en DATETIME(6) NOT NULL,
    INDEX idx_meta_camp_modelo (modelo_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS meta_adset (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    meta_adset_id VARCHAR(64) NOT NULL UNIQUE,
    campana_id BIGINT NOT NULL,
    nombre VARCHAR(255) NOT NULL,
    estado VARCHAR(30) NOT NULL DEFAULT 'PAUSED',
    presupuesto_diario DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    optimization_goal VARCHAR(80) NOT NULL DEFAULT '',
    billing_event VARCHAR(80) NOT NULL DEFAULT '',
    targeting_json LONGTEXT NOT NULL,
    modelo_id BIGINT NULL,
    sincronizado_en DATETIME(6) NOT NULL,
    INDEX idx_meta_adset_camp (campana_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS meta_anuncio (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    meta_ad_id VARCHAR(64) NOT NULL UNIQUE,
    adset_id BIGINT NOT NULL,
    nombre VARCHAR(255) NOT NULL,
    estado VARCHAR(30) NOT NULL DEFAULT 'PAUSED',
    creative_id VARCHAR(64) NOT NULL DEFAULT '',
    thumbnail_url VARCHAR(500) NOT NULL DEFAULT '',
    primary_text LONGTEXT NOT NULL,
    headline VARCHAR(255) NOT NULL DEFAULT '',
    cta VARCHAR(60) NOT NULL DEFAULT '',
    destination_url VARCHAR(500) NOT NULL DEFAULT '',
    publicacion_id BIGINT NULL,
    sincronizado_en DATETIME(6) NOT NULL,
    INDEX idx_meta_ad_adset (adset_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS meta_ads_insight_diario (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    fecha DATE NOT NULL,
    nivel VARCHAR(20) NOT NULL DEFAULT 'campaign',
    meta_object_id VARCHAR(64) NOT NULL,
    moneda VARCHAR(3) NOT NULL DEFAULT 'ARS',
    gasto DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    gasto_ars DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    impresiones INT NOT NULL DEFAULT 0,
    alcance INT NOT NULL DEFAULT 0,
    clics INT NOT NULL DEFAULT 0,
    ctr DECIMAL(6,3) NOT NULL DEFAULT 0.000,
    cpc_ars DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    cpm_ars DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    add_to_cart INT NOT NULL DEFAULT 0,
    initiate_checkout INT NOT NULL DEFAULT 0,
    compras_meta INT NOT NULL DEFAULT 0,
    valor_compras_meta_ars DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    roas_meta DECIMAL(8,3) NOT NULL DEFAULT 0.000,
    cpa_meta_ars DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    UNIQUE KEY uniq_meta_insight (fecha, nivel, meta_object_id),
    INDEX idx_meta_insight_obj (nivel, meta_object_id, fecha)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
