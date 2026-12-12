<?php

declare(strict_types=1);

return [
    /*
    | Base URL del Game Server para el handshake WebSocket.
    */
    'ws_base_url' => env('ARENA_WS_BASE_URL', 'ws://localhost:2567'),

    /*
    |--------------------------------------------------------------------------
    | HMAC para /internal/chat/batch (SW-04.1 §A)
    |--------------------------------------------------------------------------
    |
    | Clave activa para firmar/verificar. Rotacion por `kid` analoga a JWT:
    | multiples claves pueden coexistir durante la ventana de rotacion.
    | El contenido de cada archivo es raw hex (64 chars = 32 bytes).
    */
    'hmac' => [
        'active_kid' => env('ARENA_HMAC_ACTIVE_KID', 'k1'),

        // Map kid -> path del archivo con el secreto hex.
        'keys' => [
            env('ARENA_HMAC_ACTIVE_KID', 'k1') => env(
                'ARENA_HMAC_KEY_PATH',
                base_path('../../infrastructure/secrets/hmac-k1.key'),
            ),
        ],

        // Tolerancia de drift entre emisor y receptor (SW-04.1 decision 1).
        'timestamp_tolerance_seconds' => (int) env('ARENA_HMAC_TOLERANCE_SECONDS', 300),

        // TTL de la clave de nonce en Redis.
        'nonce_ttl_seconds' => (int) env('ARENA_HMAC_NONCE_TTL_SECONDS', 360),

        // Tope defensivo del cuerpo (SW-04.1 §A.7).
        'max_body_bytes' => (int) env('ARENA_HMAC_MAX_BODY_BYTES', 1_048_576),
    ],

    /*
    |--------------------------------------------------------------------------
    | Chat retention (SW-04.1 §B)
    |--------------------------------------------------------------------------
    */
    'chat' => [
        'retention' => [
            // Lobby: 24h.
            'lobby_seconds' => (int) env('ARENA_CHAT_LOBBY_RETENTION_SECONDS', 86_400),
            // Direct: 30 dias.
            'direct_seconds' => (int) env('ARENA_CHAT_DIRECT_RETENTION_SECONDS', 2_592_000),
            // Grace tras soft-delete de sala.
            'room_grace_seconds' => (int) env('ARENA_CHAT_ROOM_GRACE_SECONDS', 604_800),
            // Baseline al crear un report con evidence.
            'evidence_hold_seconds' => (int) env('ARENA_CHAT_EVIDENCE_HOLD_SECONDS', 2_592_000),
        ],
        // Tope en el body del mensaje individual (CHECK en DB ya es 1..500).
        'message_max_length' => 500,
        // Max mentions resueltas por mensaje.
        'max_resolved_mentions' => 5,
    ],
];
