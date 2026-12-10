<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Identity\Support;

use App\Domain\Identity\Support\Normalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NormalizerTest extends TestCase
{
    public function test_email_trims_and_lowercases(): void
    {
        $this->assertSame('player@example.com', Normalizer::email('  Player@Example.COM  '));
    }

    public function test_username_trims_and_lowercases(): void
    {
        $this->assertSame('player_1', Normalizer::username('  Player_1  '));
    }

    #[DataProvider('validUsernames')]
    public function test_valid_usernames(string $value): void
    {
        $this->assertTrue(Normalizer::isValidUsername($value));
    }

    #[DataProvider('invalidUsernames')]
    public function test_invalid_usernames(string $value): void
    {
        $this->assertFalse(Normalizer::isValidUsername($value));
    }

    public static function validUsernames(): iterable
    {
        yield ['abc'];
        yield ['player_1'];
        yield ['a_very_long_name_up_to_30____'];
        yield ['0123456789'];
    }

    public static function invalidUsernames(): iterable
    {
        yield 'too short' => ['ab'];
        yield 'too long' => [str_repeat('a', 31)];
        yield 'uppercase' => ['Player'];
        yield 'dash' => ['player-1'];
        yield 'space' => ['player 1'];
        yield 'dot' => ['player.1'];
        yield 'unicode' => ['pláyer'];
        yield 'empty' => [''];
    }
}
