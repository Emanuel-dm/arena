<?php

declare(strict_types=1);

namespace App\Domain\Social\Services;

use Illuminate\Support\Facades\Redis;

/**
 * Emite y valida tickets efímeros de autorización para conexiones WebSocket.
 *
 * Decision del security review (aclaración 1):
 * - Tickets random (32 bytes de entropía).
 * - Short-lived (default 60s, configurable).
 * - Bound a user+room (el payload guarda user_id; la clave contiene el room slug).
 * - Single-use: consumir borra con DEL atomico.
 *
 * Nunca hacemos FLUSHDB. Namespace global obligatorio: el prefix 'arena:' lo
 * pone la conexion `arena` automaticamente (ver config/database.php).
 */
final class TicketService
{
    public function __construct(private readonly int $ttlSeconds = 60)
    {
    }

    /**
     * Emite un ticket para una sala concreta ('lobby' o slug de sala privada).
     * El valor devuelto es el "ticket opaco" que el cliente pasa al WebSocket.
     */
    public function issue(string $userId, string $roomScope): string
    {
        $ticket = $this->randomTicket();
        $key = self::key($roomScope, $ticket);

        // SET con NX garantiza unicidad: si por una colision 1-en-2^128 ya
        // existiera, setNx falla y reintentamos.
        $set = Redis::connection('arena')->set($key, $userId, 'EX', $this->ttlSeconds, 'NX');
        if ($set === false) {
            return $this->issue($userId, $roomScope);
        }

        return $ticket;
    }

    /**
     * Consume un ticket atomicamente. Devuelve el user_id enlazado o null.
     *
     * Implementacion: usamos GETDEL (Redis 6.2+) que lee y borra en un solo
     * comando. Si el ticket no existe o esta expirado, devuelve null.
     * Verifica tambien que el user_id esperado coincida (defensa adicional).
     */
    public function consume(string $roomScope, string $ticket, ?string $expectedUserId = null): ?string
    {
        $key = self::key($roomScope, $ticket);

        // Si hay un expectedUserId, verificamos antes de borrar para no destruir
        // un ticket de otro usuario por un consume mal dirigido.
        if ($expectedUserId !== null) {
            $current = Redis::connection('arena')->get($key);
            if ($current === null || $current === false || $current !== $expectedUserId) {
                return null;
            }
        }

        // GETDEL (Redis 6.2+) via eval atomico. phpredis en algunas versiones
        // no expone getdel() directo; usamos Lua para garantizar atomicidad.
        $script = <<<'LUA'
            local v = redis.call('GET', KEYS[1])
            if v then redis.call('DEL', KEYS[1]) end
            return v
LUA;
        /** @var string|false|null $userId */
        $userId = Redis::connection('arena')->eval($script, 1, $key);

        if ($userId === null || $userId === false) {
            return null;
        }

        return (string) $userId;
    }

    public static function key(string $roomScope, string $ticket): string
    {
        // El prefix 'arena:' se agrega automaticamente por la conexion.
        return "ws:ticket:$roomScope:$ticket";
    }

    private function randomTicket(): string
    {
        // 32 bytes = 256 bits de entropia, en hex (64 chars).
        return bin2hex(random_bytes(32));
    }
}
