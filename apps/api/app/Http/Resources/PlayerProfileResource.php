<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Domain\Social\Models\PlayerProfile;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin PlayerProfile
 */
final class PlayerProfileResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'user_id' => $this->user_id,
            'avatar_seed' => $this->avatar_seed,
            'bio' => $this->bio,
            'banner_color' => $this->banner_color,
            'level' => $this->level,
            'xp_total' => $this->xp_total,
            'last_seen_at' => $this->last_seen_at?->toIso8601String(),
        ];
    }
}
