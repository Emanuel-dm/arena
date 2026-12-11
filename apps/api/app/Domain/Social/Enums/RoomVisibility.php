<?php

declare(strict_types=1);

namespace App\Domain\Social\Enums;

enum RoomVisibility: string
{
    case Public = 'public';
    case Unlisted = 'unlisted';
    case Private = 'private';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $s) => $s->value, self::cases());
    }

    public function requiresJoinCode(): bool
    {
        return $this === self::Unlisted;
    }

    public function isListed(): bool
    {
        return $this === self::Public;
    }
}
