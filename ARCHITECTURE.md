# Koux Flexible — Arquitectura Rust + Ferron + WordPress

> **Nota de migración y deprecación:**
> Todo el código Python/Django del repositorio raíz se considera **legacy / a deprecar a futuro**. El núcleo del sistema está siendo migrado completamente a **Rust** y eventualmente pasará a su repositorio dedicado: **`https://github.com/stickyfran/flexible`**.

---

## 1. Arquitectura en Producción (Oracle Cloud)

El servidor en Oracle corre con un stack **100% Rust** en el plano de entrada y en la API/UI principal, manteniendo Django únicamente como fallback temporal (patrón *Strangler Fig*) mientras se completan los módulos restantes:

```text
Internet (HTTPS :443)
   │
   ▼
Ferron 2.8.1 (Reverse Proxy en Rust — reemplazo drop-in de Nginx)
   ├── /static/*           ──► Archivos estáticos locales (/home/ubuntu/kouxinator/staticfiles)
   ├── /media/*            ──► Archivos media locales (/home/ubuntu/kouxinator/media)
   ├── /ui/*               ──► koux-api (Rust / Axum + MiniJinja) en 127.0.0.1:8088
   ├── /api/*              ──► koux-api (Rust / Axum) en 127.0.0.1:8088
   ├── /webhooks/meta      ──► koux-api (Rust / Axum) en 127.0.0.1:8088
   ├── /ventas/api/*       ──► Django / Gunicorn (legacy, 127.0.0.1:8000)
   └── /* (fallback)       ──► Django / Gunicorn (legacy, 127.0.0.1:8000)
```

### Servicios Systemd y Archivos de Despliegue (`rust/deploy/`)
- **`rust/deploy/ferron.kdl`** & **`ferron.service`**: Configuración de **Ferron 2.8.1** (TLS Let's Encrypt, rutas estáticas y proxy a `koux-api` / fallback).
- **`rust/deploy/koux-api.service`**: Servicio principal en Rust (`koux-api` en `127.0.0.1:8088`, lee variables de entorno desde `rust/.env.prod`, no incluido en git).
- **Workers / Timers (`rust/deploy/*.service`, `*.timer`)**:
  - `koux-alertas` — chequeo periódico de alertas.
  - `koux-backup` — respaldo automatizado.
  - `koux-sync-correo` — sincronización de tracking Correo Argentino.
  - `koux-sync-ml` — sincronización con Mercado Libre.
- **`rust/deploy/deploy_oracle.sh`**: Script de despliegue y provisioning (sin credenciales hardcodeadas).

*(Ningún archivo `.env*` de producción, clave privada SSH ni credencial real se incluye en el repositorio.)*

---

## 2. Componentes WordPress / WooCommerce (`wp_plugins/`)

Aunque están escritos en **PHP**, los plugins y scripts de WordPress forman parte integral de la arquitectura de Koux Flexible y se mantienen junto al proyecto:

- **`wp_plugins/prontera-plugin/`** (y `prontera-plugin.zip` / `deploy_prontera.py` / `deploy_prontera.sh`): Frontend/SPA de tienda, catálogo, checkout Koux, analítica, wizard de tema y bridge MCP.
- **`wp_plugins/koux-flexible-link/`** (y zips de sync WooCommerce `kouxsync` / `koux-flexible-woocommerce-price-sync.zip`): Sincronización de precios, stock, tracking de pedidos y eventos con WooCommerce.

---

## 3. Estructura de `rust/`

- `rust/crates/koux-api/`: Servidor web Axum + MiniJinja + SQLx (MySQL/MariaDB).
- `rust/templates/`: Vistas HTML/MiniJinja con navegación fluida SPA (`htmx` `hx-boost`), menú lateral animado y transiciones.
- `rust/deploy/`: Configuración de Ferron, unidades systemd y scripts de deploy.
- `rust/scripts/`, `rust/tests/`, `rust/testdata/`: Utilidades y pruebas.
