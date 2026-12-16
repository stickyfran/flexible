#!/usr/bin/env bash
# Despliegue seguro e idempotente de binarios Rust (--release) en Oracle VM (168.75.84.79).
# Uso:
#   ./rust/deploy/deploy_oracle.sh              # Sube binarios, configura .env.prod e inicia koux-api (127.0.0.1:8088)
#   ENABLE_NGINX=1 ./rust/deploy/deploy_oracle.sh # Además activa nginx_strangler.conf tras validar nginx -t
set -euo pipefail
cd "$(dirname "$0")/../.."

SSH_KEY="${SSH_KEY:-/home/kes/Descargas/ssh-key-2026-09-06(1).key}"
REMOTE="${REMOTE:-ubuntu@168.75.84.79}"
ENABLE_NGINX="${ENABLE_NGINX:-0}"

echo "==> 1. Verificando binarios --release locales"
for bin in koux-api koux-cli koux-mcp; do
  test -x "rust/target/release/$bin" || { echo "Falta rust/target/release/$bin"; exit 1; }
done

echo "==> 2. Creando directorios remotos y subiendo binarios + deploy"
ssh -o BatchMode=yes -i "$SSH_KEY" "$REMOTE" 'mkdir -p ~/kouxinator/rust/target/release ~/kouxinator/rust/deploy'
rsync -az -e "ssh -o BatchMode=yes -i \"$SSH_KEY\"" \
  rust/target/release/koux-api \
  rust/target/release/koux-cli \
  rust/target/release/koux-mcp \
  "$REMOTE:~/kouxinator/rust/target/release/"
rsync -az -e "ssh -o BatchMode=yes -i \"$SSH_KEY\"" \
  rust/deploy/ \
  "$REMOTE:~/kouxinator/rust/deploy/"
rsync -az -e "ssh -o BatchMode=yes -i \"$SSH_KEY\"" \
  rust/templates/ \
  "$REMOTE:~/kouxinator/rust/templates/"

echo "==> 3. Generando .env.prod en Oracle (sin imprimir secretos) y validando koux-cli db ping"
ssh -o BatchMode=yes -i "$SSH_KEY" "$REMOTE" '
set -euo pipefail
cd ~/kouxinator
if [ ! -f rust/.env.prod ]; then
  set -a; . ./.env; set +a
  AUTH_SEC=$(openssl rand -hex 32)
  printf "DATABASE_URL=mysql://%s:%s@%s:%s/%s\nKOUX_API_BIND=127.0.0.1:8088\nKOUX_AUTH_SECRET=%s\n" \
    "$DB_USER" "$DB_PASSWORD" "$DB_HOST" "$DB_PORT" "$DB_NAME" "$AUTH_SEC" > rust/.env.prod
  chmod 600 rust/.env.prod
elif ! grep -q "^KOUX_AUTH_SECRET=" rust/.env.prod; then
  printf "KOUX_AUTH_SECRET=%s\n" "$(openssl rand -hex 32)" >> rust/.env.prod
fi
set -a; . ./rust/.env.prod; set +a
./rust/target/release/koux-cli --json db ping
'

echo "==> 4. Instalando e iniciando koux-api.service en 127.0.0.1:8088"
ssh -o BatchMode=yes -i "$SSH_KEY" "$REMOTE" '
set -euo pipefail
sudo cp ~/kouxinator/rust/deploy/koux-api.service /etc/systemd/system/koux-api.service
sudo systemctl daemon-reload
sudo systemctl enable --now koux-api.service
sudo systemctl restart koux-api.service
sleep 1
curl -sf http://127.0.0.1:8088/health
echo ""
'

if [ "$ENABLE_NGINX" = "1" ]; then
  echo "==> 5. Activando snippet Nginx Strangler Fig (con validación nginx -t)"
  ssh -o BatchMode=yes -i "$SSH_KEY" "$REMOTE" '
  set -euo pipefail
  sudo cp ~/kouxinator/rust/deploy/nginx_strangler.conf /etc/nginx/snippets/koux_strangler.conf
  if ! grep -q "koux_strangler.conf" /etc/nginx/sites-enabled/kouxinator; then
    sudo cp /etc/nginx/sites-enabled/kouxinator /etc/nginx/sites-available/kouxinator.bak.$(date +%Y%m%d%H%M%S)
    sudo python3 -c "
p = \"/etc/nginx/sites-enabled/kouxinator\"
s = open(p).read()
needle = \"    location / {\"
assert needle in s
s = s.replace(needle, \"    include /etc/nginx/snippets/koux_strangler.conf;\n\n\" + needle, 1)
open(p, \"w\").write(s)
"
  fi
  sudo nginx -t
  sudo systemctl reload nginx
  '
fi

echo "==> Despliegue completado."
