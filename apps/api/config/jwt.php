<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | JWT RS256 configuration
    |--------------------------------------------------------------------------
    |
    | Laravel es el unico emisor. Node verifica con la clave publica.
    | Las rutas a las claves se leen de .env; las claves NUNCA se versionan.
    | Rotacion: para introducir una clave nueva, agregar una entrada al
    | arreglo `verifier_keys` con un `kid` distinto (ambas claves publicas
    | quedan validas durante la ventana), cambiar `active_kid` cuando
    | corresponda, y eliminar la vieja despues de que expiren todos los
    | tokens antiguos. Ver docs/security/jwt-key-rotation.md.
    |
    */

    'issuer' => env('JWT_ISSUER', 'https://api.thearena.local'),
    'audience' => env('JWT_AUDIENCE', 'the-arena-platform'),

    // Ventana de tolerancia en segundos para clock skew entre servicios.
    'leeway' => (int) env('JWT_LEEWAY', 5),

    // Access token: 10 minutos (600 segundos). Valor aprobado en Identity Core v1.1.
    'access_ttl' => (int) env('JWT_ACCESS_TTL', 600),

    // Refresh token: 30 dias.
    'refresh_ttl' => (int) env('JWT_REFRESH_TTL', 2_592_000),

    // Ventana de gracia para rotaciones concurrentes del mismo refresh token.
    // Si un token aparece como revoked_at pero su revocacion es reciente (y existe
    // replaced_by_jti), lo tratamos como una doble peticion benigna (null, sin
    // revocar la familia). Fuera de la ventana lo tratamos como reuso real.
    'refresh_concurrency_grace_seconds' => (int) env('JWT_REFRESH_CONCURRENCY_GRACE', 10),

    // Clave activa para firmar access tokens.
    'active_kid' => env('JWT_ACTIVE_KID', 'k1'),

    // Firma: solo la clave privada de la kid activa.
    'signing' => [
        'private_key_path' => env('JWT_PRIVATE_KEY_PATH', base_path('../../infrastructure/secrets/jwt-private.pem')),
    ],

    // Verificacion: tabla de claves publicas por kid. Permite rotacion.
    // En dev, la kid activa apunta al mismo par.
    'verifier_keys' => [
        env('JWT_ACTIVE_KID', 'k1') => env('JWT_PUBLIC_KEY_PATH', base_path('../../infrastructure/secrets/jwt-public.pem')),
    ],

    // Scopes disponibles. La fase actual usa solo player:*; las demas se
    // activan en fases posteriores.
    'scopes' => [
        'player:read',
        'lobby:join',
        'match:play',
    ],
];
