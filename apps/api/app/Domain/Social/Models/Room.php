<?php

declare(strict_types=1);

namespace App\Domain\Social\Models;

use App\Domain\Identity\Models\User;
use App\Domain\Identity\Support\Uuid7;
use App\Domain\Social\Enums\RoomVisibility;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property string $id
 * @property string $owner_id
 * @property string $name
 * @property string $slug
 * @property RoomVisibility $visibility
 * @property int $capacity
 * @property string|null $join_code
 * @property string|null $topic
 * @property \Illuminate\Support\Carbon|null $deleted_at
 */
class Room extends Model
{
    use SoftDeletes;

    protected $table = 'rooms';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'visibility' => RoomVisibility::class,
            'capacity' => 'integer',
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

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(RoomMembership::class, 'room_id');
    }

    public static function generateJoinCode(): string
    {
        // 8 chars alfanumericos mayusculas.
        $alphabet = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
        $out = '';
        for ($i = 0; $i < 8; $i++) {
            $out .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return $out;
    }
}
