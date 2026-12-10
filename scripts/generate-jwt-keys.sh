#!/usr/bin/env bash
# Genera un par de claves RSA 2048 para firmar JWT (RS256).
# Uso: ./scripts/generate-jwt-keys.sh
# Las claves se escriben en infrastructure/secrets/ y NO se versionan.

set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
DIR="$ROOT/infrastructure/secrets"
PRIV="$DIR/jwt-private.pem"
PUB="$DIR/jwt-public.pem"

mkdir -p "$DIR"

if [[ -f "$PRIV" || -f "$PUB" ]]; then
  echo "[!] Ya existe un par de claves en $DIR"
  echo "    Borra ambos archivos manualmente si querés rotarlas."
  exit 1
fi

openssl genpkey -algorithm RSA -pkeyopt rsa_keygen_bits:2048 -out "$PRIV"
openssl rsa -pubout -in "$PRIV" -out "$PUB"
chmod 600 "$PRIV"
chmod 644 "$PUB"

echo "[OK] Claves generadas:"
echo "     private: $PRIV (0600)"
echo "     public:  $PUB (0644)"
