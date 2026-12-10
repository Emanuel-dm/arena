<?php

declare(strict_types=1);

namespace Tests\Feature\Domain\Identity;

use App\Domain\Identity\Enums\UserStatus;
use App\Domain\Identity\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

final class UserModelTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_normalizes_email_and_username(): void
    {
        $user = User::create([
            'email' => '  PLAYER@Example.COM  ',
            'username' => '  Player_01  ',
            'display_name' => 'Player',
            'password_hash' => Hash::make('secret'),
        ]);

        $this->assertSame('player@example.com', $user->fresh()->email);
        $this->assertSame('player_01', $user->fresh()->username);
    }

    public function test_create_assigns_uuid_v7(): void
    {
        $user = User::create([
            'email' => 'uuid@example.com',
            'username' => 'uuid_test',
            'display_name' => 'U',
            'password_hash' => Hash::make('secret'),
        ]);

        $this->assertNotEmpty($user->id);
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[0-9a-f]{4}-[0-9a-f]{12}$/',
            $user->id,
        );
    }

    public function test_create_defaults_status_to_active(): void
    {
        $user = User::create([
            'email' => 'default@example.com',
            'username' => 'default_user',
            'display_name' => 'D',
            'password_hash' => Hash::make('secret'),
        ]);

        $this->assertSame(UserStatus::Active, $user->fresh()->status);
    }

    public function test_status_casts_to_enum(): void
    {
        $user = User::create([
            'email' => 'enum@example.com',
            'username' => 'enum_user',
            'display_name' => 'E',
            'password_hash' => Hash::make('secret'),
            'status' => UserStatus::Suspended,
        ]);

        $fresh = $user->fresh();
        $this->assertInstanceOf(UserStatus::class, $fresh->status);
        $this->assertSame(UserStatus::Suspended, $fresh->status);
    }

    public function test_soft_delete_keeps_row_sets_deleted_at(): void
    {
        $user = User::create([
            'email' => 'soft@example.com',
            'username' => 'soft_user',
            'display_name' => 'S',
            'password_hash' => Hash::make('secret'),
        ]);

        $id = $user->id;
        $user->delete();

        $this->assertNull(User::find($id));
        $this->assertNotNull(User::withTrashed()->find($id));
        $this->assertNotNull(User::withTrashed()->find($id)->deleted_at);
    }

    public function test_password_hash_and_remember_token_are_hidden(): void
    {
        $user = User::create([
            'email' => 'hidden@example.com',
            'username' => 'hidden_user',
            'display_name' => 'H',
            'password_hash' => Hash::make('secret'),
        ]);

        $array = $user->fresh()->toArray();
        $this->assertArrayNotHasKey('password_hash', $array);
        $this->assertArrayNotHasKey('remember_token', $array);
    }

    public function test_auth_password_reads_password_hash_column(): void
    {
        $plain = 'super-secret';
        $user = User::create([
            'email' => 'auth@example.com',
            'username' => 'auth_user',
            'display_name' => 'A',
            'password_hash' => Hash::make($plain),
        ]);

        $this->assertTrue(Hash::check($plain, $user->getAuthPassword()));
        $this->assertSame('password_hash', $user->getAuthPasswordName());
    }
}
