<?php

declare(strict_types=1);

namespace App\Domain\Social\Models;

use App\Domain\Identity\Models\User;
use App\Domain\Identity\Support\Uuid7;
use App\Domain\Social\Enums\FriendshipStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property string $user_a_id
 * @property string $user_b_id
 * @property string $requested_by
 * @property FriendshipStatus $status
 * @property \Illuminate\Support\Carbon|null $accepted_at
 */
class Friendship extends Model
{
    protected $table = 'friendships';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => FriendshipStatus::class,
            'accepted_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $m) {
            if (empty($m->id)) {
                $m->id = Uuid7::toString();
            }
        });
    }

    public function userA(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_a_id');
    }

    public function userB(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_b_id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /**
     * Determina quien es "el otro" en una amistad dado un user_id de contexto.
     */
    public function otherUserId(string $userId): string
    {
        return $this->user_a_id === $userId ? $this->user_b_id : $this->user_a_id;
    }

    public function scopeInvolving(Builder $q, string $userId): Builder
    {
        return $q->where(function (Builder $q) use ($userId) {
            $q->where('user_a_id', $userId)->orWhere('user_b_id', $userId);
        });
    }

    public function scopeAccepted(Builder $q): Builder
    {
        return $q->where('status', FriendshipStatus::Accepted->value);
    }

    public function scopePending(Builder $q): Builder
    {
        return $q->where('status', FriendshipStatus::Pending->value);
    }

    /**
     * Ordena los dos user ids lexicograficamente para el par (user_a < user_b).
     *
     * @return array{0: string, 1: string}
     */
    public static function orderedPair(string $u1, string $u2): array
    {
        return strcmp($u1, $u2) < 0 ? [$u1, $u2] : [$u2, $u1];
    }
}
