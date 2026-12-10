<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Auth;

use App\Domain\Identity\Enums\UserStatus;
use App\Domain\Identity\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

final class LoginTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(array $overrides = []): User
    {
        return User::create(array_merge([
            'email' => 'player@example.com',
            'username' => 'player_one',
            'display_name' => 'Player',
            'password_hash' => Hash::make('correct-horse-battery-staple'),
            'status' => UserStatus::Active,
        ], $overrides));
    }

    public function test_login_success_returns_tokens(): void
    {
        $this->makeUser();

        $this->postJson('/api/v1/auth/login', [
            'email' => 'player@example.com',
            'password' => 'correct-horse-battery-staple',
        ])->assertStatus(200)
            ->assertJsonPath('user.username', 'player_one')
            ->assertJsonStructure(['tokens' => ['access_token', 'refresh_token', 'expires_at']]);
    }

    public function test_login_updates_last_login_at(): void
    {
        $user = $this->makeUser();
        $this->assertNull($user->last_login_at);

        $this->postJson('/api/v1/auth/login', [
            'email' => 'player@example.com',
            'password' => 'correct-horse-battery-staple',
        ])->assertStatus(200);

        $this->assertNotNull($user->fresh()->last_login_at);
    }

    public function test_login_fails_for_wrong_password(): void
    {
        $this->makeUser();

        $this->postJson('/api/v1/auth/login', [
            'email' => 'player@example.com',
            'password' => 'wrong-password-value',
        ])->assertStatus(401)
            ->assertJson(['message' => 'Invalid credentials.']);
    }

    public function test_login_fails_for_unknown_email_with_same_message(): void
    {
        $this->postJson('/api/v1/auth/login', [
            'email' => 'ghost@example.com',
            'password' => 'any-password',
        ])->assertStatus(401)
            ->assertJson(['message' => 'Invalid credentials.']);
    }

    public function test_login_fails_for_suspended_user(): void
    {
        $this->makeUser(['status' => UserStatus::Suspended]);

        $this->postJson('/api/v1/auth/login', [
            'email' => 'player@example.com',
            'password' => 'correct-horse-battery-staple',
        ])->assertStatus(401);
    }

    public function test_login_fails_for_banned_user(): void
    {
        $this->makeUser(['status' => UserStatus::Banned]);

        $this->postJson('/api/v1/auth/login', [
            'email' => 'player@example.com',
            'password' => 'correct-horse-battery-staple',
        ])->assertStatus(401);
    }

    public function test_login_fails_for_soft_deleted_user(): void
    {
        $this->makeUser()->delete();

        $this->postJson('/api/v1/auth/login', [
            'email' => 'player@example.com',
            'password' => 'correct-horse-battery-staple',
        ])->assertStatus(401);
    }

    public function test_login_requires_email_and_password(): void
    {
        $this->postJson('/api/v1/auth/login', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email', 'password']);
    }
}
