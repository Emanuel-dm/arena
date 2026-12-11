<?php

declare(strict_types=1);

namespace App\Domain\Social\Enums;

enum RoomRole: string
{
    case Owner = 'owner';
    case Moderator = 'moderator';
    case Member = 'member';
    case Banned = 'banned';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $s) => $s->value, self::cases());
    }

    public function canJoin(): bool
    {
        return $this !== self::Banned;
    }

    public function canModerate(): bool
    {
        return $this === self::Owner || $this === self::Moderator;
    }

    public function canTransferOwnership(): bool
    {
        return $this === self::Owner;
    }

    public function canBan(): bool
    {
        return $this === self::Owner || $this === self::Moderator;
    }
}
