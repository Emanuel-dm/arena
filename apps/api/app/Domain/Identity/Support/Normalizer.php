<?php

declare(strict_types=1);

namespace App\Domain\Identity\Support;

final class Normalizer
{
    public const USERNAME_REGEX = '/^[a-z0-9_]{3,30}$/';

    /**
     * Normaliza un email: trim + lowercase. No valida formato.
     */
    public static function email(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    /**
     * Normaliza un username: trim + lowercase. No valida formato.
     * La validacion de formato se hace con isValidUsername().
     */
    public static function username(string $username): string
    {
        return mb_strtolower(trim($username));
    }

    public static function isValidUsername(string $username): bool
    {
        return preg_match(self::USERNAME_REGEX, $username) === 1;
    }
}
