<?php

declare(strict_types=1);

namespace App\Domain\Social\Enums;

enum InvitationKind: string
{
    case Friendship = 'friendship';
    case Room = 'room';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $s) => $s->value, self::cases());
    }
}
