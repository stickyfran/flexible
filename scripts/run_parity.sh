#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
set -a
. ./.env.test
set +a

echo "==> 1. Rust unit tests (cargo test)"
cargo test --workspace

echo "==> 2. Build koux-cli, koux-api & koux-mcp"
cargo build --bin koux-cli --bin koux-api --bin koux-mcp

echo "==> 3. Parity suite: Python (Django) vs Rust contra $DB_HOST:$DB_PORT/$DB_NAME"
../venv/bin/python tests/parity/parity_check.py
