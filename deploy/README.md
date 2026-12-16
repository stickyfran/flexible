# Despliegue Strangler Fig (Sin Downtime)

Django (Gunicorn) y `koux-api` (Rust) comparten la misma MariaDB y conviven detrás de Nginx.

## 1. Compilar binarios release
```bash
cd rust && cargo build --release --workspace
```

## 2. Configurar systemd
- Copiar `koux-api.service`, `koux-backup.service`, `koux-backup.timer`, `koux-sync-ml.service`, `koux-sync-ml.timer` a `/etc/systemd/system/`.
- Habilitar:
```bash
sudo systemctl daemon-reload
sudo systemctl enable --now koux-api.service koux-backup.timer koux-sync-ml.timer
```

## 3. Activar Nginx Strangler Fig
- Incluir `nginx_strangler.conf` dentro del `server {}` de `flexible.koux.com.ar` y recargar Nginx sin downtime (`sudo nginx -t && sudo systemctl reload nginx`).

## 4. Fase 6 (Retiro final de Django)
- Homologar emisión ARCA WSAA/WSFE en entorno de testing antes de habilitar emisión real.
- Instalar `typst` si se compilan PDFs desde `koux-core::pdf`.
- Aplicar `sql/001_audit_triggers_prep.sql` al retirar `django-simple-history`.
