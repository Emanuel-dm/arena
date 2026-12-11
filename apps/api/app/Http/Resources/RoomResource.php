<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Domain\Social\Models\Room;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Room
 */
final class RoomResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $viewer = $request->user();
        $isOwnerOrMod = $viewer !== null && (
            $this->owner_id === $viewer->id
            || $this->memberships()
                ->where('user_id', $viewer->id)
                ->whereIn('role', ['owner', 'moderator'])
                ->exists()
        );

        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'name' => $this->name,
            'topic' => $this->topic,
            'visibility' => $this->visibility->value,
            'capacity' => $this->capacity,
            'owner_id' => $this->owner_id,
            // Join code solo visible para owner/mod. Fuera de eso, nunca.
            'join_code' => $isOwnerOrMod ? $this->join_code : null,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
