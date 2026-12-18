<?php

declare(strict_types=1);

namespace App\Domain\Social\Services;

use App\Domain\Social\Models\Block;

final class BlockService
{
    public function __construct(private readonly SocialEventPublisher $publisher)
    {
    }

    /**
     * Idempotente: no duplica. Devuelve el Block (nuevo o existente).
     * Publica block.created solo cuando la fila es realmente nueva, para
     * evitar duplicar eventos en re-blocks idempotentes.
     */
    public function block(string $blockerId, string $blockedId, ?string $reason = null): Block
    {
        $b = Block::firstOrCreate(
            ['blocker_id' => $blockerId, 'blocked_id' => $blockedId],
            ['reason' => $reason],
        );

        if ($b->wasRecentlyCreated) {
            $this->publisher->blockCreated($blockerId, $blockedId);
        }

        return $b;
    }

    public function unblock(string $blockerId, string $blockedId): bool
    {
        $deleted = Block::where('blocker_id', $blockerId)
            ->where('blocked_id', $blockedId)
            ->delete() > 0;

        if ($deleted) {
            $this->publisher->blockRemoved($blockerId, $blockedId);
        }

        return $deleted;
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
