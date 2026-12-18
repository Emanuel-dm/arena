<?php

declare(strict_types=1);

namespace App\Http\Controllers\Internal;

use App\Domain\Chat\Services\HmacVerifier;
use App\Domain\Identity\Enums\UserStatus;
use App\Domain\Identity\Models\User;
use App\Domain\Social\Enums\RoomVisibility;
use App\Domain\Social\Models\Room;
use App\Domain\Social\Models\RoomMembership;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Internal\Concerns\VerifiesHmac;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * POST /internal/rooms/authorize
 *
 * SW-05.3 §A: Node consulta este endpoint al restaurar una sesión Colyseus
 * para re-evaluar la política de acceso. Node nunca ejecuta canJoin.
 *
 * Contrato (v3, owner-approved):
 *   Body: { user_id, room_slug, room_id }
 *   200 + { authorized: bool, reason: 'ok'|'banned'|'suspended'|'not_a_member'|'room_closed' }
 *   401 firma inválida, 400 body malformado, 500 interno.
 *   Cualquier otro error en transporte → Node lo trata como denegación (fail-closed).
 *
 * Reglas:
 *   - Identity estado primero: usuario inexistente/soft-deleted → not_a_member;
 *     status=suspended → suspended; status=banned → banned.
 *   - Public NO omite estas validaciones.
 *   - room_slug y room_id deben coincidir con la misma sala.
 *   - Sala soft-deleted → room_closed.
 *   - Private/Unlisted → requiere membership activa.
 *   - Public (sólo si identity OK) → ok.
 *
 * Fuente única de verdad: Identity Core (`users.status` enum +
 * `users.deleted_at`). No duplicamos estado.
 */
final class RoomAuthorizeController extends Controller
{
    use VerifiesHmac;

    public function __construct(private readonly HmacVerifier $hmac) {}

    public function __invoke(Request $request): JsonResponse
    {
        [$failure, $kid, $nonce] = $this->verifyHmacOrFail($request, $this->hmac);
        if ($failure !== null) {
            return $failure;
        }

        try {
            $payload = json_decode($request->getContent(), true, 8, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return response()->json(['message' => 'invalid_json'], Response::HTTP_BAD_REQUEST);
        }

        if (! is_array($payload)) {
            return response()->json(['message' => 'invalid_shape'], Response::HTTP_BAD_REQUEST);
        }

        $userId = $payload['user_id'] ?? null;
        $roomSlug = $payload['room_slug'] ?? null;
        $roomId = $payload['room_id'] ?? null;

        if (! is_string($userId) || ! self::isUuid($userId)) {
            return response()->json(['message' => 'invalid_user_id'], Response::HTTP_BAD_REQUEST);
        }
        if (! is_string($roomSlug) || $roomSlug === '' || strlen($roomSlug) > 64) {
            return response()->json(['message' => 'invalid_room_slug'], Response::HTTP_BAD_REQUEST);
        }
        if (! is_string($roomId) || ! self::isUuid($roomId)) {
            return response()->json(['message' => 'invalid_room_id'], Response::HTTP_BAD_REQUEST);
        }

        // 1) Estado de la identidad PRIMERO (aplica también a salas públicas).
        /** @var User|null $user */
        $user = User::withTrashed()->where('id', $userId)->first();
        if ($user === null || $user->deleted_at !== null) {
            return response()->json(['authorized' => false, 'reason' => 'not_a_member']);
        }
        if ($user->status === UserStatus::Banned) {
            return response()->json(['authorized' => false, 'reason' => 'banned']);
        }
        if ($user->status === UserStatus::Suspended) {
            return response()->json(['authorized' => false, 'reason' => 'suspended']);
        }

        // 2) Sala: existencia + visibilidad + soft-delete.
        /** @var Room|null $room */
        $room = Room::withTrashed()->where('id', $roomId)->first();
        if ($room === null || $room->slug !== $roomSlug) {
            return response()->json(['authorized' => false, 'reason' => 'not_a_member']);
        }

        if ($room->deleted_at !== null) {
            return response()->json(['authorized' => false, 'reason' => 'room_closed']);
        }

        if ($room->visibility === RoomVisibility::Public) {
            return response()->json(['authorized' => true, 'reason' => 'ok']);
        }

        // Private / Unlisted: requiere membership persistida.
        $isMember = RoomMembership::query()
            ->where('room_id', $room->id)
            ->where('user_id', $userId)
            ->exists();

        if (! $isMember) {
            return response()->json(['authorized' => false, 'reason' => 'not_a_member']);
        }

        return response()->json(['authorized' => true, 'reason' => 'ok']);
    }

    private static function isUuid(string $v): bool
    {
        return (bool) preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $v);
    }
}
