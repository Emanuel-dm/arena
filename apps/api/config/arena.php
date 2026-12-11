<?php

declare(strict_types=1);

return [
    /*
    | Base URL del Game Server para el handshake WebSocket. En dev local
    | apunta al proceso Node directo; en prod va detras del Nginx.
    */
    'ws_base_url' => env('ARENA_WS_BASE_URL', 'ws://localhost:2567'),
];
