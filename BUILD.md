# Koux Flexible — Guía de Build, Entorno Local y Testing (`BUILD.md`)

Esta guía cubre cómo compilar, levantar en paralelo con Django (`kouxinator`) contra la base compartida `koux_test` y ejecutar las suites de pruebas en **Linux** y **Windows (modo 100% portable sin Docker ni servicios de Windows)**.

---

## 1. Requisitos

| Herramienta | Versión recomendada | Notas |
|---|---|---|
| **Rust (`rustup`, `cargo`, `rustc`)** | Stable (`1.100+`, edition 2024) | En Windows sin MSVC, usar toolchain `x86_64-pc-windows-gnu` + MinGW-w64 `msvcrt` (`gcc` y `dlltool`). |
| **MariaDB / MySQL** | MariaDB `11.4+` / `11.8` | Puerto `3307`, base `koux_test`, usuario `koux`, pass `koux`. |
| **Python** *(solo para paridad/legacy)* | `3.12` / `3.13` | `venv` en `kouxinator` + `playwright` + `pytest`. |

> **Nota TLS:** Todo el stack Rust usa `rustls` (`sqlx` y `reqwest`), por lo que **no requiere OpenSSL del sistema** ni en Linux ni en Windows.

---

## 2. Compilación de Rust (`flexible`)

### Desarrollo (debug)
```bash
# Compilar solo el servidor web/UI principal
cargo build -p koux-api

# Compilar todo el workspace (koux-api, koux-cli, koux-mcp)
cargo build --workspace
```

### Producción (release optimizado)
```bash
cargo build --release -p koux-api -p koux-cli -p koux-mcp
```
Los binarios quedan en `target/release/koux-api`, `target/release/koux-cli` y `target/release/koux-mcp`.

### Compilación en Windows Portable (ejemplo en `D:\apps\`)
```powershell
$env:RUSTUP_HOME = 'D:\apps\rust\rustup'
$env:CARGO_HOME  = 'D:\apps\rust\cargo'
$env:PATH        = "D:\apps\mingw\mingw64\bin;D:\apps\rust\cargo\bin;$env:PATH"
Set-Location 'D:\apps\repos\flexible'
cargo build -p koux-api
```

---

## 3. Base de Datos Local Compartida (`koux_test` en `:3307`)

### Opción A — Linux con Docker Compose (incluido en el repo)
```bash
# Levanta contenedor koux-testdb en 127.0.0.1:3307 y carga testdata/dump/prod.sql.gz
./scripts/load_local_db.sh
```

### Opción B — Windows 100% Portable (MariaDB ZIP en `D:\apps\mariadb`, sin Docker ni servicio)
```powershell
# Iniciar (ocupa 0 RAM cuando no está corriendo; Ctrl+C para detener)
D:\apps\scripts\start-db.ps1

# Detener limpiamente
D:\apps\scripts\stop-db.ps1
```

### Aplicar migraciones
- **Django (esquema base):**
  ```bash
  # Desde kouxinator con DB_ENGINE=mysql, DB_HOST=127.0.0.1, DB_PORT=3307, DB_NAME=koux_test, DB_USER=koux, DB_PASSWORD=koux
  python manage.py migrate --noinput
  ```
- **Rust (esquema Meta Suite):** se aplica automáticamente de forma idempotente al arrancar `koux-api` (`koux_db::ensure_meta_schema`), o manualmente con:
  ```bash
  mariadb -u koux -pkoux -h 127.0.0.1 -P 3307 koux_test < migrations/0001_meta_organic_and_ads.sql
  ```

---

## 4. Levantar Ambos Servidores en Paralelo

### Linux
```bash
# Terminal 1 — Django (legacy) en :8000
cd ~/proyectos/kouxinator
source venv/bin/activate
DB_ENGINE=mysql DB_NAME=koux_test DB_USER=koux DB_PASSWORD=koux DB_HOST=127.0.0.1 DB_PORT=3307 \
  python manage.py runserver 127.0.0.1:8000

# Terminal 2 — Rust (koux-api) en :8088
cd ~/proyectos/flexible
DATABASE_URL="mysql://koux:koux@127.0.0.1:3307/koux_test" \
KOUX_DEV_AUTO_LOGIN=1 \
KOUX_API_BIND="127.0.0.1:8088" \
KOUX_MEDIA_DIR="../kouxinator/media" \
  ./target/debug/koux-api
```

### Windows (scripts listos en `D:\apps\scripts\`)
```powershell
# Terminal 1: MariaDB :3307
D:\apps\scripts\start-db.ps1

# Terminal 2: Django :8000
D:\apps\scripts\start-django.ps1

# Terminal 3: Rust koux-api :8088 (con KOUX_DEV_AUTO_LOGIN=1 y KOUX_MEDIA_DIR)
D:\apps\scripts\start-rust.ps1
```

### Variables de Entorno Clave de `koux-api`
| Variable | Obligatoria | Default / Ejemplo |
|---|---|---|
| `DATABASE_URL` | Sí | `mysql://koux:koux@127.0.0.1:3307/koux_test` |
| `KOUX_API_BIND` | No | `127.0.0.1:8088` |
| `KOUX_AUTH_SECRET` | Recomendada en prod | Secreto HMAC para cookies `koux_session` |
| `KOUX_DEV_AUTO_LOGIN` | No (solo dev) | `1` para autologin en local (**no usar en producción**) |
| `KOUX_MEDIA_DIR` | No | Auto-detecta `media`, `../media`, `../kouxinator/media` |
| `KOUX_STATIC_DIR` | No | Auto-detecta `staticfiles`, `static` |
| `KOUX_TEMPLATES_DIR` | No | Auto-detecta `rust/templates`, `templates` |

---

## 5. Suites de Pruebas

### 5.1 Unit Tests de Rust
```bash
cargo test --workspace --lib
```
Verifica `koux-core` (14 tests: auth, fiscal, SIFERE, Libro IVA, ARCA SOAP, pricing/BE-ROAS, competencia, PDF Typst) y `koux-integrations` (3 tests: HMAC Prontera/ML, clientes y firma webhook Meta).

### 5.2 Suite Visual y Funcional 1:1 con Playwright (`Django :8000` vs `Rust :8088`)
- **Windows (ejecución automatizada completa: levanta DB + servidores, corre Playwright y apaga todo):**
  ```powershell
  powershell -ExecutionPolicy Bypass -File 'D:\apps\scripts\run-visual-parity.ps1'
  ```
- **Manual (con ambos servidores ya levantados):**
  ```bash
  # Comparación completa (40 vistas desktop 1440x900 + móvil 390x844 + 8 rutas Rust + SPA + 7 flujos)
  python tests/parity/visual_parity.py

  # Verificación rápida de regresiones (SPA hx-boost, 7 flujos CRUD, H1, chat badge, 0 overflow móvil)
  python tests/parity/verify_fixes.py
  ```
- **Reportes generados por `visual_parity.py`:** `report.json` y capturas lado a lado `*_sbs.png` en `PARITY_OUT_DIR` (por defecto `D:\apps\parity-report\`).

### 5.3 Paridad de Datos CLI/DB (`parity_check.py`)
```bash
./scripts/run_parity.sh
```
