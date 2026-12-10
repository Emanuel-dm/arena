<?php

declare(strict_types=1);

namespace App\Domain\Identity\Enums;

/**
 * Estados de cuenta. La eliminacion se expresa con `deleted_at` (soft delete),
 * no con un valor de status, para evitar redundancia con el timestamp.
 */
enum UserStatus: string
{
    case Active = 'active';
    case Suspended = 'suspended';
    case Banned = 'banned';

    /**
     * Identificadores de todos los valores validos (para CHECK constraint, FormRequest, etc).
     *
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(fn (self $s) => $s->value, self::cases());
    }

    public function canAuthenticate(): bool
    {
        return $this === self::Active;
    }
}
