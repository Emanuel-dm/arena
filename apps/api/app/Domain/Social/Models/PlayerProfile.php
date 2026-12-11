<?php

declare(strict_types=1);

namespace App\Domain\Social\Models;

use App\Domain\Identity\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $user_id
 * @property string $avatar_seed
 * @property string|null $bio
 * @property string $banner_color
 * @property int $xp_total
 * @property int $level
 * @property \Illuminate\Support\Carbon|null $last_seen_at
 */
class PlayerProfile extends Model
{
    protected $table = 'player_profiles';

    protected $primaryKey = 'user_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'xp_total' => 'integer',
            'level' => 'integer',
            'last_seen_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
