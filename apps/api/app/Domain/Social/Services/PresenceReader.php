<?php

declare(strict_types=1);

namespace App\Domain\Social\Services;

use Illuminate\Support\Facades\Redis;

/**
 * Laravel lee presencia pero NO la escribe: el Node Game Server es el
 * unico escritor. Keys y shape viven en el RFC §6/§11 del Social World pack.
 */
final class PresenceReader
{
    public function stateFor(string $userId): string
    {
        $v = Redis::connection('arena')->get("presence:user:$userId:state");
        if ($v === null || $v === false) {
            return 'offline';
        }

        return in_array($v, ['online', 'idle'], true) ? $v : 'offline';
    }

    public function sessionCountFor(string $userId): int
    {
        $n = Redis::connection('arena')->scard("presence:user:$userId:sessions");

        return (int) ($n ?: 0);
    }
}
