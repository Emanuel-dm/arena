<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Domain\Social\Models\Friendship;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Friendship
 */
final class FriendshipResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'user_a_id' => $this->user_a_id,
            'user_b_id' => $this->user_b_id,
            'requested_by' => $this->requested_by,
            'status' => $this->status->value,
            'accepted_at' => $this->accepted_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
