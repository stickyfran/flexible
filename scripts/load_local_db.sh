#!/usr/bin/env bash
# Levanta MariaDB local (docker, puerto 3307, tmpfs) y carga el dump de producción.
set -euo pipefail
cd "$(dirname "$0")/.."
docker compose up -d --wait db
docker exec koux-testdb mariadb -uroot -proot -e \
  "DROP DATABASE IF EXISTS koux_test; CREATE DATABASE koux_test CHARACTER SET utf8mb4; GRANT ALL ON koux_test.* TO 'koux'@'%';"
zcat testdata/dump/prod.sql.gz | docker exec -i koux-testdb mariadb -uroot -proot koux_test
docker exec koux-testdb mariadb -uroot -proot koux_test -N -e \
  "SELECT COUNT(*) AS tablas FROM information_schema.tables WHERE table_schema='koux_test';"
