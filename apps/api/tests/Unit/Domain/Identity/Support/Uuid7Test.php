<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Identity\Support;

use App\Domain\Identity\Support\Uuid7;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;

final class Uuid7Test extends TestCase
{
    public function test_generates_uuid_v7_when_available(): void
    {
        $this->assertTrue(
            method_exists(Uuid::class, 'uuid7'),
            'ramsey/uuid >= 4.7 is required for UUIDv7 support',
        );

        $uuid = Uuid7::generate();
        $this->assertSame(7, $uuid->getFields()->getVersion());
    }

    public function test_to_string_is_valid_uuid_format(): void
    {
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/',
            Uuid7::toString(),
        );
    }

    public function test_sequential_generation_is_monotonic_increasing(): void
    {
        // UUIDv7 incluye timestamp al principio; dos UUIDs consecutivos deben
        // ser lexicograficamente ordenables.
        $a = Uuid7::toString();
        usleep(2000);
        $b = Uuid7::toString();

        $this->assertLessThan(0, strcmp($a, $b), "$a should sort before $b");
    }
}
