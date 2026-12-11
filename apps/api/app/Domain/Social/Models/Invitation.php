<?php

declare(strict_types=1);

namespace App\Domain\Social\Models;

use App\Domain\Identity\Models\User;
use App\Domain\Identity\Support\Uuid7;
use App\Domain\Social\Enums\InvitationKind;
use App\Domain\Social\Enums\InvitationStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property InvitationKind $kind
 * @property string $sender_id
 * @property string $recipient_id
 * @property string|null $room_id
 * @property InvitationStatus $status
 * @property \Illuminate\Support\Carbon $expires_at
 */
class Invitation extends Model
{
    protected $table = 'invitations';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'kind' => InvitationKind::class,
            'status' => InvitationStatus::class,
            'expires_at' => 'datetime',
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

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_id');
    }

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recipient_id');
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class, 'room_id');
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }
}
