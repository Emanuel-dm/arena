<?php

declare(strict_types=1);

namespace App\Domain\Social\Models;

use App\Domain\Identity\Models\User;
use App\Domain\Identity\Support\Uuid7;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property string $blocker_id
 * @property string $blocked_id
 * @property string|null $reason
 */
class Block extends Model
{
    protected $table = 'blocks';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $m) {
            if (empty($m->id)) {
                $m->id = Uuid7::toString();
            }
            if (empty($m->created_at)) {
                $m->created_at = now();
            }
        });
    }

    public function blocker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'blocker_id');
    }

    public function blocked(): BelongsTo
    {
        return $this->belongsTo(User::class, 'blocked_id');
    }
}
