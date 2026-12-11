<?php

declare(strict_types=1);

namespace App\Domain\Social\Enums;

enum ReportCategory: string
{
    case ChatAbuse = 'chat_abuse';
    case Harassment = 'harassment';
    case Impersonation = 'impersonation';
    case Spam = 'spam';
    case Other = 'other';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $s) => $s->value, self::cases());
    }
}
