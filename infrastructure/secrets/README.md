# infrastructure/secrets/

Claves y secretos locales. **Nada aquí se versiona** (ver `.gitignore`: `*.pem`, `*.key`).

## Contenido esperado (dev local)

- `jwt-private.pem` — clave privada RSA 2048 para firmar JWT (RS256). Permisos `0600`.
- `jwt-public.pem` — clave pública emparejada. Permisos `0644`.

## Regenerar

```bash
./scripts/generate-jwt-keys.sh
```

## Producción

En producción las claves viven **fuera del repo** (gestor de secretos, vault, variables de entorno con contenido PEM, o volumen montado). Nunca se commitea una clave privada, ni siquiera cifrada.
