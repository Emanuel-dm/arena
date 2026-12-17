#!/usr/bin/env bash
# Genera una clave HMAC-SHA-256 (32 bytes random, 64 hex chars) para la pipe
# interna Node→Laravel /internal/chat/batch.
# Uso: ./scripts/generate-hmac-key.sh [kid]
# kid default = k1.

set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
DIR="$ROOT/infrastructure/secrets"
KID="${1:-k1}"
OUT="$DIR/hmac-$KID.key"

mkdir -p "$DIR"

if [[ -f "$OUT" ]]; then
  echo "[!] Ya existe $OUT. Borra el archivo manualmente para rotar."
  exit 1
fi

# 32 bytes aleatorios -> hex lowercase sin newline.
openssl rand -hex 32 | tr -d '\n' > "$OUT"
chmod 600 "$OUT"

echo "[OK] HMAC key emitida:"
echo "     kid:  $KID"
echo "     path: $OUT (0600)"
echo "     bytes: 32 random -> 64 hex chars"
