# JWT Key Rotation (RS256)

## Principio

Laravel es el único emisor. Node y cualquier verificador adicional usan solo la **clave pública**. La privada vive en el host de la API (dev local: `infrastructure/secrets/jwt-private.pem`; producción: secret manager + volumen montado).

## Esquema de kid

Cada clave tiene un identificador (`kid`). El header del JWT incluye `kid`, el verificador resuelve la pública contra una tabla.

`config/jwt.php`:

```php
'active_kid' => env('JWT_ACTIVE_KID', 'k1'),
'verifier_keys' => [
    'k1' => env('JWT_PUBLIC_KEY_PATH'),
    // Durante rotación: 'k2' => '/path/to/new-public.pem',
],
```

Node (`apps/game-server`) usa el mismo mapa vía env y `publicKeysByKid`.

## Procedimiento de rotación

1. **Generar nuevo par** fuera de los servidores en ejecución:
   ```bash
   ./scripts/generate-jwt-keys.sh   # o equivalente con un nombre nuevo
   ```
2. **Distribuir la clave pública nueva** a todos los verificadores (Laravel + Game Server) y añadirla al mapa con un `kid` distinto (p. ej. `k2`). No cambiar `active_kid` todavía.
3. **Redesplegar verificadores** con ambas claves (`k1` + `k2`) activas. A partir de este punto, un verificador puede validar tokens firmados con cualquiera.
4. **Promover la nueva clave**: cambiar `JWT_ACTIVE_KID=k2` en Laravel y redesplegar. Laravel emitirá nuevos tokens con `kid=k2`.
5. **Ventana de gracia**: dejar `k1` en el mapa de verificadores hasta que **todos los tokens emitidos con k1 hayan expirado** (= access_ttl + leeway; con el default 10 min + 5 s, basta con esperar ~15 min).
6. **Retirar k1**: removerla del mapa de verificadores. Rotar la clave privada vieja fuera del secret manager.

Nunca se elimina una clave privada hasta haber removido su pública del mapa y confirmado que ningún token activo la usa.

## Prohibiciones

- No commitear nunca `*.pem` (ignorado por `.gitignore`).
- No loguear el contenido de la clave privada.
- No incluir la clave privada en respuestas de API, binarios del frontend o artefactos de CI.
- No distribuir la clave privada a Node ni a ningún verificador: Node solo necesita la pública.

## Compromiso de clave privada

Procedimiento de emergencia:

1. Generar par nuevo (`k_emergency`).
2. Añadir la pública nueva al mapa y desplegar verificadores.
3. Cambiar `active_kid` a la nueva, desplegar Laravel.
4. Remover la pública comprometida del mapa de verificadores y redesplegar.
5. Ejecutar `logout-all` masivo (por API o SQL directo revocando todos los refresh tokens): `UPDATE refresh_tokens SET revoked_at = now() WHERE revoked_at IS NULL`.
6. Postmortem y revisión de cómo se expuso la clave.
