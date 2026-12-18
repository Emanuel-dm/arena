<?php

declare(strict_types=1);

namespace App\Http\Controllers\Internal;

use App\Domain\Chat\Services\HmacVerifier;
use App\Domain\Identity\Enums\UserStatus;
use App\Domain\Identity\Models\User;
use App\Domain\Social\Enums\RoomVisibility;
use App\Domain\Social\Models\Block;
use App\Domain\Social\Models\Room;
use App\Domain\Social\Models\RoomMembership;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Internal\Concerns\VerifiesHmac;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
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
 * has_more/next_cursor (LIMIT 51 interno).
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
 *   - Identity Core manda: usuario inexistente/soft-deleted/suspended/banned
 *     ⇒ respuesta vacía (fail-closed). Fuente única de verdad: users.status
 *     + users.deleted_at. No duplicamos estado.
 *   - lobby: filtrado de bloqueados ejecutado en SQL (NOT EXISTS) ANTES de
 *     LIMIT 51, para que has_more y next_cursor reflejen SOLO mensajes
 *     visibles para el usuario.
 *   - room: requiere membership si no es public; mensajes de autores con
 *     bloqueo mutuo filtrados también en SQL.
 *   - direct: early-return vacío si existe bloqueo entre el par.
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

        // 1) Estado de la identidad: fail-closed para inexistente/borrado/suspendido/baneado.
        if (! $this->userCanReceiveChat($userId)) {
            return self::empty();
        }

        // 2) Base query con cursor + filtrado SQL de bloqueos (lobby/room).
        $base = DB::table('chat_messages')
            ->where('scope', $scope)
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
                return self::empty();
            }
            $base->where('room_id', $roomId);
            // Filtrar en SQL autores con bloqueo mutuo (defensa en profundidad para rooms).
            self::applyBlockFilter($base, $userId);
        } elseif ($scope === 'direct') {
            $peerId = (string) $request->query('peer_id', '');
            if (! self::isUuid($peerId) || $peerId === $userId) {
                return response()->json(['message' => 'invalid_peer_id'], Response::HTTP_BAD_REQUEST);
            }
            if ($this->blockExistsBetween($userId, $peerId)) {
                return self::empty();
            }
            $base->whereRaw(
                'LEAST(sender_id, recipient_id) = ?::uuid AND GREATEST(sender_id, recipient_id) = ?::uuid',
                [min($userId, $peerId), max($userId, $peerId)]
            );
        } else {
            // lobby
            self::applyBlockFilter($base, $userId);
        }

        $rows = $base->get();

        $hasMore = $rows->count() > self::LIMIT;
        $slice = $hasMore ? $rows->slice(0, self::LIMIT) : $rows;

        $messages = $slice->map(fn ($r) => [
            'id' => $r->id,
            'scope' => $r->scope,
            'room_id' => $r->room_id,
            'sender_id' => $r->sender_id,
            'recipient_id' => $r->recipient_id,
            'body' => $r->body,
            'sent_at' => CarbonImmutable::parse($r->sent_at)->utc()->toIso8601String(),
            'created_at' => CarbonImmutable::parse($r->created_at)->utc()->toIso8601String(),
        ])->values();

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

    /**
     * Filtra en SQL (antes de LIMIT) mensajes cuyo sender_id tiene bloqueo con
     * el usuario en cualquier dirección. Aplica a lobby/room; DM se resuelve
     * antes con early-return.
     */
    private static function applyBlockFilter(Builder $q, string $userId): void
    {
        $q->whereRaw(
            'NOT EXISTS (SELECT 1 FROM blocks b
                         WHERE (b.blocker_id = chat_messages.sender_id AND b.blocked_id = ?::uuid)
                            OR (b.blocker_id = ?::uuid AND b.blocked_id = chat_messages.sender_id))',
            [$userId, $userId]
        );
    }

    private function userCanReceiveChat(string $userId): bool
    {
        /** @var User|null $u */
        $u = User::withTrashed()->where('id', $userId)->first();
        if ($u === null || $u->deleted_at !== null) {
            return false;
        }

        return $u->status === UserStatus::Active;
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

    private static function empty(): JsonResponse
    {
        return response()->json(['messages' => [], 'has_more' => false, 'next_cursor' => null]);
    }

    private static function isUuid(string $v): bool
    {
        return (bool) preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $v);
    }
}
