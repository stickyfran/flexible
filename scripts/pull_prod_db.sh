#!/usr/bin/env bash
# Descarga un dump de SOLO LECTURA de la MariaDB de producción (Oracle Cloud VM).
# Usa --single-transaction: no bloquea tablas ni modifica nada en producción.
set -euo pipefail
cd "$(dirname "$0")/.."
SSH_KEY="${SSH_KEY:-/home/kes/Descargas/ssh-key-2026-09-06(1).key}"
REMOTE="${REMOTE:-ubuntu@168.75.84.79}"
mkdir -p testdata/dump
ssh -i "$SSH_KEY" "$REMOTE" 'cd kouxinator; set -a; . ./.env; set +a;
  mysqldump --single-transaction --quick --no-tablespaces --routines --triggers \
  -h "$DB_HOST" -P "$DB_PORT" -u "$DB_USER" -p"$DB_PASSWORD" "$DB_NAME" | gzip' \
  > testdata/dump/prod.sql.gz.tmp
mv testdata/dump/prod.sql.gz.tmp testdata/dump/prod.sql.gz
echo "Dump: $(du -h testdata/dump/prod.sql.gz | cut -f1)"
