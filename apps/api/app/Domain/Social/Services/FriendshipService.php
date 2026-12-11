<?php

declare(strict_types=1);

namespace App\Domain\Social\Services;

use App\Domain\Social\Enums\FriendshipStatus;
use App\Domain\Social\Models\Friendship;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Orquesta amistades sobre un modelo de par ordenado.
 *
 * Reglas:
 * - No se puede pedir amistad a si mismo.
 * - No se puede pedir amistad si hay un bloqueo en cualquier direccion.
 * - firstOrCreate sobre el par ordenado garantiza una sola fila por par.
 * - Aceptar solo lo puede hacer el user distinto a `requested_by`.
 * - Declinar lo puede hacer el recipient; el requester puede cancelar (delete).
 */
final class FriendshipService
{
    public function __construct(private readonly BlockService $blocks)
    {
    }

    public function request(string $requesterId, string $targetId): Friendship
    {
        if ($requesterId === $targetId) {
            throw new DomainException('cannot_friend_self');
        }
        if ($this->blocks->existsBetween($requesterId, $targetId)) {
            throw new DomainException('blocked');
        }

        [$a, $b] = Friendship::orderedPair($requesterId, $targetId);

        return DB::transaction(function () use ($a, $b, $requesterId) {
            /** @var Friendship $f */
            $f = Friendship::firstOrCreate(
                ['user_a_id' => $a, 'user_b_id' => $b],
                [
                    'requested_by' => $requesterId,
                    'status' => FriendshipStatus::Pending,
                ],
            );

            return $f;
        });
    }

    public function accept(Friendship $friendship, string $accepterId): Friendship
    {
        if ($friendship->status !== FriendshipStatus::Pending) {
            throw new DomainException('not_pending');
        }
        // Solo acepta quien NO envio la solicitud.
        if ($accepterId === $friendship->requested_by) {
            throw new DomainException('cannot_accept_own_request');
        }
        if ($accepterId !== $friendship->user_a_id && $accepterId !== $friendship->user_b_id) {
            throw new DomainException('not_a_party');
        }

        $friendship->status = FriendshipStatus::Accepted;
        $friendship->accepted_at = Carbon::now();
        $friendship->save();

        return $friendship;
    }

    public function decline(Friendship $friendship, string $declinerId): Friendship
    {
        if ($friendship->status !== FriendshipStatus::Pending) {
            throw new DomainException('not_pending');
        }
        if ($declinerId === $friendship->requested_by) {
            throw new DomainException('cannot_decline_own_request');
        }
        if ($declinerId !== $friendship->user_a_id && $declinerId !== $friendship->user_b_id) {
            throw new DomainException('not_a_party');
        }

        $friendship->status = FriendshipStatus::Declined;
        $friendship->save();

        return $friendship;
    }

    /**
     * Unfriend o cancelar request: ambos participantes pueden hacerlo.
     */
    public function remove(Friendship $friendship, string $userId): bool
    {
        if ($userId !== $friendship->user_a_id && $userId !== $friendship->user_b_id) {
            throw new DomainException('not_a_party');
        }

        return (bool) $friendship->delete();
    }
}
