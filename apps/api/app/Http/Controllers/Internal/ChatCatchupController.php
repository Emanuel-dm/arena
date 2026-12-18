<?php

declare(strict_types=1);

namespace App\Http\Controllers\Internal;

use App\Domain\Chat\Services\HmacVerifier;
use App\Domain\Social\Enums\RoomVisibility;
use App\Domain\Social\Models\Block;
use App\Domain\Social\Models\Room;
use App\Domain\Social\Models\RoomMembership;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Internal\Concerns\VerifiesHmac;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * GET /internal/chat/catchup
 *
 * SW-05.3 §A: Node solicita el historial faltante tras reconectar.
 * Cursor compuesto (created_at, id). Devuelve hasta 50 mensajes +
 * has_more/next_cursor (query interna con LIMIT 51 para decidir has_more).
 *
 * Query params:
 *   scope=lobby|room|direct
 *   since_created_at=ISO-8601 UTC
 *   since_id=UUID
 *   room_id=UUID         (solo scope=room)
 *   user_id=UUID         (siempre: identidad validada por Node)
 *   peer_id=UUID         (solo scope=direct)
 *
 * Reglas de autorización:
 *   - scope=lobby: user debe existir; se filtra autor bloqueado/bloqueador.
 *   - scope=room:  user debe ser miembro si la sala no es public.
 *   - scope=direct: user_id debe ser sender o recipient (pares normalizados
 *     por LEAST/GREATEST en el índice). Se verifica bloqueo mutuo.
 *
 * Respuesta 200:
 *   {
 *     messages: [{ id, scope, room_id, sender_id, recipient_id, body,
 *                  sent_at (ISO8601 UTC), created_at (ISO8601 UTC) }],
 *     has_more: bool,
 *     next_cursor: { created_at, id } | null
 *   }
 */
final class ChatCatchupController extends Controller
{
    use VerifiesHmac;

    private const LIMIT = 50;

    public function __construct(private readonly HmacVerifier $hmac) {}

    public function __invoke(Request $request): JsonResponse
    {
        [$failure] = $this->verifyHmacOrFail($request, $this->hmac);
        if ($failure !== null) {
            return $failure;
        }

        $scope = (string) $request->query('scope', '');
        if (! in_array($scope, ['lobby', 'room', 'direct'], true)) {
            return response()->json(['message' => 'invalid_scope'], Response::HTTP_BAD_REQUEST);
        }

        $userId = (string) $request->query('user_id', '');
        $sinceCreatedAt = (string) $request->query('since_created_at', '');
        $sinceId = (string) $request->query('since_id', '');

        if (! self::isUuid($userId)) {
            return response()->json(['message' => 'invalid_user_id'], Response::HTTP_BAD_REQUEST);
        }
        if (! self::isUuid($sinceId)) {
            return response()->json(['message' => 'invalid_since_id'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $sinceTs = CarbonImmutable::parse($sinceCreatedAt)->utc();
        } catch (Throwable) {
            return response()->json(['message' => 'invalid_since_created_at'], Response::HTTP_BAD_REQUEST);
        }

        $base = DB::table('chat_messages')
            ->where('scope', $scope)
            // row-value comparison para cursor compuesto: elige el índice parcial.
            ->whereRaw('(created_at, id) > (?, ?::uuid)', [
                $sinceTs->toDateTimeString('microsecond'),
                $sinceId,
            ])
            ->orderBy('created_at')
            ->orderBy('id')
            ->limit(self::LIMIT + 1);

        if ($scope === 'room') {
            $roomId = (string) $request->query('room_id', '');
            if (! self::isUuid($roomId)) {
                return response()->json(['message' => 'invalid_room_id'], Response::HTTP_BAD_REQUEST);
            }
            if (! $this->userCanAccessRoom($userId, $roomId)) {
                // Fail-closed: devolvemos vacío, no 403, para no diferenciar
                // de "no hay mensajes nuevos" ante un atacante.
                return response()->json(['messages' => [], 'has_more' => false, 'next_cursor' => null]);
            }
            $base->where('room_id', $roomId);
        } elseif ($scope === 'direct') {
            $peerId = (string) $request->query('peer_id', '');
            if (! self::isUuid($peerId) || $peerId === $userId) {
                return response()->json(['message' => 'invalid_peer_id'], Response::HTTP_BAD_REQUEST);
            }
            $base->whereRaw('LEAST(sender_id, recipient_id) = ?::uuid AND GREATEST(sender_id, recipient_id) = ?::uuid', [
                min($userId, $peerId),
                max($userId, $peerId),
            ]);
            // Bloqueo mutuo: si existe cualquier bloqueo entre ambos, no entregamos DM.
            if ($this->blockExistsBetween($userId, $peerId)) {
                return response()->json(['messages' => [], 'has_more' => false, 'next_cursor' => null]);
            }
        }

        $rows = $base->get();

        // Lobby: filtrar autores bloqueados en ambos sentidos.
        if ($scope === 'lobby') {
            $blockedSet = $this->blockedPeersOf($userId);
            if ($blockedSet !== []) {
                $rows = $rows->reject(fn ($r) => $r->sender_id !== null && in_array($r->sender_id, $blockedSet, true))
                    ->values();
            }
        }

        $hasMore = $rows->count() > self::LIMIT;
        $slice = $hasMore ? $rows->slice(0, self::LIMIT) : $rows;

        $messages = $slice->map(function ($r) {
            return [
                'id' => $r->id,
                'scope' => $r->scope,
                'room_id' => $r->room_id,
                'sender_id' => $r->sender_id,
                'recipient_id' => $r->recipient_id,
                'body' => $r->body,
                'sent_at' => CarbonImmutable::parse($r->sent_at)->utc()->toIso8601String(),
                'created_at' => CarbonImmutable::parse($r->created_at)->utc()->toIso8601String(),
            ];
        })->values();

        $nextCursor = null;
        if ($hasMore) {
            $last = $slice->last();
            $nextCursor = [
                'created_at' => CarbonImmutable::parse($last->created_at)->utc()->toIso8601String(),
                'id' => $last->id,
            ];
        }

        return response()->json([
            'messages' => $messages,
            'has_more' => $hasMore,
            'next_cursor' => $nextCursor,
        ]);
    }

    private function userCanAccessRoom(string $userId, string $roomId): bool
    {
        /** @var Room|null $room */
        $room = Room::query()->where('id', $roomId)->first();
        if ($room === null) {
            return false;
        }
        if ($room->visibility === RoomVisibility::Public) {
            return true;
        }

        return RoomMembership::query()
            ->where('room_id', $roomId)
            ->where('user_id', $userId)
            ->exists();
    }

    private function blockExistsBetween(string $a, string $b): bool
    {
        return Block::query()
            ->where(function ($q) use ($a, $b) {
                $q->where('blocker_id', $a)->where('blocked_id', $b);
            })
            ->orWhere(function ($q) use ($a, $b) {
                $q->where('blocker_id', $b)->where('blocked_id', $a);
            })
            ->exists();
    }

    /** @return list<string> */
    private function blockedPeersOf(string $userId): array
    {
        return Block::query()
            ->where('blocker_id', $userId)
            ->orWhere('blocked_id', $userId)
            ->get(['blocker_id', 'blocked_id'])
            ->flatMap(fn (Block $b) => [$b->blocker_id, $b->blocked_id])
            ->unique()
            ->reject(fn (string $id) => $id === $userId)
            ->values()
            ->all();
    }

    private static function isUuid(string $v): bool
    {
        return (bool) preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $v);
    }
}
