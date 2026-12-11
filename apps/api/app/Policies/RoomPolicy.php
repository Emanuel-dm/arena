<?php

declare(strict_types=1);

namespace App\Policies;

use App\Domain\Identity\Models\User;
use App\Domain\Social\Enums\RoomRole;
use App\Domain\Social\Enums\RoomVisibility;
use App\Domain\Social\Models\Room;
use App\Domain\Social\Models\RoomMembership;

final class RoomPolicy
{
    public function view(?User $user, Room $room): bool
    {
        if ($room->visibility === RoomVisibility::Public) {
            return true;
        }
        if ($user === null) {
            return false;
        }

        return $this->isMember($user, $room) || $room->owner_id === $user->id;
    }

    public function update(User $user, Room $room): bool
    {
        return $this->canModerate($user, $room);
    }

    public function delete(User $user, Room $room): bool
    {
        return $room->owner_id === $user->id;
    }

    public function manageMembers(User $user, Room $room): bool
    {
        return $this->canModerate($user, $room);
    }

    public function transferOwnership(User $user, Room $room): bool
    {
        return $room->owner_id === $user->id;
    }

    private function isMember(User $user, Room $room): bool
    {
        return RoomMembership::where('room_id', $room->id)
            ->where('user_id', $user->id)
            ->where('role', '!=', RoomRole::Banned->value)
            ->exists();
    }

    private function canModerate(User $user, Room $room): bool
    {
        $m = RoomMembership::where('room_id', $room->id)
            ->where('user_id', $user->id)
            ->first();

        return $m !== null && $m->role->canModerate();
    }
}
