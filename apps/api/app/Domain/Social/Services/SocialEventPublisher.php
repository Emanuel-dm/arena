<?php

declare(strict_types=1);

namespace App\Domain\Social\Services;

use App\Domain\Identity\Support\Uuid7;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * Publica eventos sociales en el canal pub/sub arena:social:events para que
 * el game-server (Node) invalide sus caches sin esperar al TTL.
 *
 * SW-05.2: solo block.created / block.removed. Otros tipos (friendship.*,
 * user.banned, user.muted) llegan en sus propias fases.
 *
 * Contrato del payload:
 *  { v:1, event_id (UUID v7), type, seq, occurred_at (UTC ISO 8601), ...fields }
 *
 * - event_id: identidad e idempotencia. NO define orden.
 * - seq: orden best-effort via INCR arena:social:events:seq. INCR y PUBLISH
 *   son dos round-trips distintos: saltos de seq ante crashes son esperables
 *   y no indican inconsistencia. La durabilidad se recupera desde Postgres
 *   en el resync del subscriber, no por replay.
 */
final class SocialEventPublisher
{
    /**
     * Nombre del canal SIN prefix. La conexion 'arena' aplica 'arena:' tanto
     * a keys como a publish/subscribe. En el cable el canal sera
     * 'arena:social:events'.
     */
    public const CHANNEL = 'social:events';

    /** Nombre literal del canal en el cable (para tests o suscriptores raw). */
    public const CHANNEL_WIRE = 'arena:social:events';

    public const SEQ_KEY = 'social:events:seq';

    public const VERSION = 1;

    public function blockCreated(string $blockerId, string $blockedId): void
    {
        $this->publish('block.created', [
            'blocker_id' => $blockerId,
            'blocked_id' => $blockedId,
        ]);
    }

    public function blockRemoved(string $blockerId, string $blockedId): void
    {
        $this->publish('block.removed', [
            'blocker_id' => $blockerId,
            'blocked_id' => $blockedId,
        ]);
    }

    /**
     * @param  array<string,mixed>  $fields
     */
    private function publish(string $type, array $fields): void
    {
        try {
            $conn = Redis::connection('arena');
            $seq = (int) $conn->incr(self::SEQ_KEY);

            $payload = array_merge([
                'v' => self::VERSION,
                'event_id' => Uuid7::toString(),
                'type' => $type,
                'seq' => $seq,
                'occurred_at' => Carbon::now('UTC')->toIso8601String(),
            ], $fields);

            $conn->publish(self::CHANNEL, json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        } catch (Throwable $e) {
            // Pub/sub es best-effort. Un fallo no debe romper la operacion
            // de dominio (crear/borrar bloqueo). La consistencia se recupera
            // via resync del subscriber desde Postgres.
            Log::warning('social.publisher.failed', [
                'type' => $type,
                'reason' => $e->getMessage(),
            ]);
        }
    }
}
