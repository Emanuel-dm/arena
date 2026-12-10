<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Identity;

use App\Domain\Identity\Enums\UserStatus;
use PHPUnit\Framework\TestCase;

final class UserStatusTest extends TestCase
{
    public function test_values_covers_every_case(): void
    {
        $this->assertSame(
            ['active', 'suspended', 'banned'],
            UserStatus::values(),
        );
    }

    public function test_only_active_can_authenticate(): void
    {
        $this->assertTrue(UserStatus::Active->canAuthenticate());
        $this->assertFalse(UserStatus::Suspended->canAuthenticate());
        $this->assertFalse(UserStatus::Banned->canAuthenticate());
    }

    public function test_deleted_is_not_a_status_value(): void
    {
        // Soft deletion se expresa con deleted_at, no con un valor de status.
        foreach (UserStatus::values() as $v) {
            $this->assertNotSame('deleted', $v);
        }
    }
}
