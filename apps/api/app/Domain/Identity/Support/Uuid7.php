<?php

declare(strict_types=1);

namespace App\Domain\Identity\Support;

use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;

/**
 * Generador de UUID v7 (RFC 9562). ramsey/uuid >= 4.7 lo soporta nativamente;
 * si por alguna razon no lo expone (p. ej. binding no cargado), caemos a v4
 * para no romper la insercion. Preferible siempre v7 por el ordenamiento
 * temporal creciente (mejor localidad en indices btree).
 */
final class Uuid7
{
    public static function generate(): UuidInterface
    {
        if (method_exists(Uuid::class, 'uuid7')) {
            return Uuid::uuid7();
        }

        return Uuid::uuid4();
    }

    public static function toString(): string
    {
        return self::generate()->toString();
    }
}
