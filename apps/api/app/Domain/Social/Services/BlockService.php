<?php

declare(strict_types=1);

namespace App\Domain\Social\Services;

use App\Domain\Social\Models\Block;

final class BlockService
{
    /**
     * Idempotente: no duplica. Devuelve el Block (nuevo o existente).
     */
    public function block(string $blockerId, string $blockedId, ?string $reason = null): Block
    {
        return Block::firstOrCreate(
            ['blocker_id' => $blockerId, 'blocked_id' => $blockedId],
            ['reason' => $reason],
        );
    }

    public function unblock(string $blockerId, string $blockedId): bool
    {
        return Block::where('blocker_id', $blockerId)
            ->where('blocked_id', $blockedId)
            ->delete() > 0;
    }

    /**
     * ¿Hay bloqueo en al menos una direccion entre A y B?
     */
    public function existsBetween(string $userA, string $userB): bool
    {
        return Block::where(function ($q) use ($userA, $userB) {
            $q->where(['blocker_id' => $userA, 'blocked_id' => $userB]);
        })->orWhere(function ($q) use ($userA, $userB) {
            $q->where(['blocker_id' => $userB, 'blocked_id' => $userA]);
        })->exists();
    }
}
