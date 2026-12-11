<?php

declare(strict_types=1);

namespace App\Domain\Social\Services;

use App\Domain\Social\Enums\RoomRole;
use App\Domain\Social\Enums\RoomVisibility;
use App\Domain\Social\Models\Room;
use App\Domain\Social\Models\RoomMembership;
use DomainException;
use Illuminate\Support\Facades\DB;

final class RoomService
{
    /**
     * Crea la sala y a su dueno como owner en memberships, en una transaccion.
     * Para visibility=unlisted genera join_code aleatorio.
     */
    public function create(
        string $ownerId,
        string $name,
        string $slug,
        RoomVisibility $visibility,
        int $capacity = 10,
        ?string $topic = null,
    ): Room {
        if ($capacity < 2 || $capacity > 20) {
            throw new DomainException('invalid_capacity');
        }

        return DB::transaction(function () use ($ownerId, $name, $slug, $visibility, $capacity, $topic) {
            $room = Room::create([
                'owner_id' => $ownerId,
                'name' => $name,
                'slug' => $slug,
                'visibility' => $visibility,
                'capacity' => $capacity,
                'topic' => $topic,
                'join_code' => $visibility === RoomVisibility::Unlisted ? Room::generateJoinCode() : null,
            ]);

            RoomMembership::create([
                'room_id' => $room->id,
                'user_id' => $ownerId,
                'role' => RoomRole::Owner,
            ]);

            return $room->refresh();
        });
    }

    /**
     * Cambia el rol de un miembro. Solo moderators y owner pueden mutar roles,
     * pero el controller valida eso via Policy; aqui solo enforce reglas de
     * dominio: no permitir reasignar `owner` por esta via (se hace con
     * transferOwnership), no permitir que un moderator banee al owner.
     */
    public function setMemberRole(Room $room, string $targetUserId, RoomRole $newRole, string $actorId): RoomMembership
    {
        if ($newRole === RoomRole::Owner) {
            throw new DomainException('use_transfer_ownership');
        }

        if ($targetUserId === $room->owner_id && $newRole !== RoomRole::Owner) {
            throw new DomainException('cannot_demote_owner');
        }

        /** @var RoomMembership $membership */
        $membership = RoomMembership::firstOrCreate(
            ['room_id' => $room->id, 'user_id' => $targetUserId],
            ['role' => RoomRole::Member],
        );

        $membership->role = $newRole;
        $membership->save();

        return $membership;
    }

    public function transferOwnership(Room $room, string $newOwnerId): Room
    {
        if ($newOwnerId === $room->owner_id) {
            throw new DomainException('already_owner');
        }

        return DB::transaction(function () use ($room, $newOwnerId) {
            $oldOwner = $room->owner_id;

            // El antiguo owner pasa a moderator.
            RoomMembership::where('room_id', $room->id)
                ->where('user_id', $oldOwner)
                ->update(['role' => RoomRole::Moderator->value]);

            RoomMembership::updateOrCreate(
                ['room_id' => $room->id, 'user_id' => $newOwnerId],
                ['role' => RoomRole::Owner->value],
            );

            $room->owner_id = $newOwnerId;
            $room->save();

            return $room->refresh();
        });
    }
}
