<?php

declare(strict_types=1);

namespace App\Domain\Chat\Services;

use App\Domain\Identity\Enums\UserStatus;
use App\Domain\Identity\Models\User;
use App\Domain\Social\Models\Block;
use App\Domain\Social\Models\Friendship;
use App\Domain\Social\Models\PlayerProfile;

/**
 * Resuelve @mentions de un body a user_ids, server-side.
 *
 * SW-04.1 §C.1 (precision C):
 *  - Max 5 mentions resueltas por mensaje.
 *  - Una mention se resuelve solo si: existe + active + no bloqueado
 *    (ninguna direccion) + perfil no privado (salvo amigo aceptado).
 *  - Respuesta UNIFORME ante inexistencia / bloqueo / privacidad: no se
 *    resuelve. El emisor no distingue el motivo (anti-enumeracion).
 */
final class MentionsResolver
{
    private const MENTION_REGEX = '/@([a-z0-9_]{3,30})/';
    private const MAX_RESOLVED = 5;

    /**
     * @return list<array{user_id: string, username: string, start: int, length: int}>
     */
    public function resolve(string $body, string $senderId): array
    {
        if (! preg_match_all(self::MENTION_REGEX, $body, $matches, PREG_OFFSET_CAPTURE)) {
            return [];
        }

        $usernamesSeen = [];
        $candidates = [];
        foreach ($matches[1] as $i => [$username, $start]) {
            $u = (string) $username;
            if (isset($usernamesSeen[$u])) {
                continue;
            }
            $usernamesSeen[$u] = true;
            $candidates[] = [
                'username' => $u,
                // -1 porque PREG_OFFSET_CAPTURE para el grupo captura devuelve
                // el offset del grupo, no del match; restamos 1 por el '@'.
                'start' => ((int) $matches[0][$i][1]),
                'length' => strlen((string) $matches[0][$i][0]),
            ];
        }

        if ($candidates === []) {
            return [];
        }

        $usernames = array_column($candidates, 'username');
        $users = User::query()
            ->whereIn('username', $usernames)
            ->where('status', UserStatus::Active->value)
            ->whereNull('deleted_at')
            ->get(['id', 'username'])
            ->keyBy('username');

        // Perfiles privados y bloqueos, en bulk.
        $userIds = $users->pluck('id')->all();
        $privateIds = $userIds === []
            ? []
            : PlayerProfile::query()
                ->whereIn('user_id', $userIds)
                ->where('is_private', true)
                ->pluck('user_id')
                ->all();
        $privateSet = array_flip($privateIds);

        // Bloqueos en cualquier direccion entre sender y cada candidato.
        $blockedIds = Block::query()
            ->where(function ($q) use ($senderId, $userIds) {
                $q->where('blocker_id', $senderId)->whereIn('blocked_id', $userIds);
            })
            ->orWhere(function ($q) use ($senderId, $userIds) {
                $q->where('blocked_id', $senderId)->whereIn('blocker_id', $userIds);
            })
            ->get(['blocker_id', 'blocked_id'])
            ->flatMap(fn ($b) => [$b->blocker_id, $b->blocked_id])
            ->unique()
            ->reject(fn ($id) => $id === $senderId)
            ->values()
            ->all();
        $blockedSet = array_flip($blockedIds);

        // Para privados, verificar si hay amistad aceptada: amigos pueden
        // mencionar aunque sea privado.
        $friendUserIds = $this->friendUserIdsOf($senderId, array_keys($privateSet));

        $resolved = [];
        foreach ($candidates as $c) {
            if (count($resolved) >= self::MAX_RESOLVED) {
                break;
            }
            /** @var User|null $user */
            $user = $users->get($c['username']);
            if ($user === null) {
                continue;
            }
            if (isset($blockedSet[$user->id])) {
                continue;
            }
            if (isset($privateSet[$user->id]) && ! isset($friendUserIds[$user->id])) {
                continue;
            }
            $resolved[] = [
                'user_id' => $user->id,
                'username' => $user->username,
                'start' => $c['start'],
                'length' => $c['length'],
            ];
        }

        return $resolved;
    }

    /**
     * @param  list<string>  $candidateIds
     * @return array<string, true>  set de user_ids que son amigos aceptados del sender.
     */
    private function friendUserIdsOf(string $senderId, array $candidateIds): array
    {
        if ($candidateIds === []) {
            return [];
        }

        $rows = Friendship::query()
            ->accepted()
            ->involving($senderId)
            ->get(['user_a_id', 'user_b_id']);

        $friends = [];
        foreach ($rows as $f) {
            $other = $f->user_a_id === $senderId ? $f->user_b_id : $f->user_a_id;
            if (in_array($other, $candidateIds, true)) {
                $friends[$other] = true;
            }
        }

        return $friends;
    }
}
