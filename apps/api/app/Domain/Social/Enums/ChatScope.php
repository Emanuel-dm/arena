<?php

declare(strict_types=1);

namespace App\Domain\Social\Enums;

enum ChatScope: string
{
    case Lobby = 'lobby';
    case Room = 'room';
    case Direct = 'direct';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $s) => $s->value, self::cases());
    }
}
