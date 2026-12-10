<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Auth;

use App\Domain\Identity\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

final class RegisterTest extends TestCase
{
    use RefreshDatabase;

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'email' => 'new.player@example.com',
            'username' => 'new_player',
            'display_name' => 'New Player',
            'password' => 'correct-horse-battery-staple',
        ], $overrides);
    }

    public function test_register_success_returns_user_and_tokens(): void
    {
        $response = $this->postJson('/api/v1/auth/register', $this->payload());

        $response->assertStatus(201)
            ->assertJsonStructure([
                'user' => ['id', 'email', 'username', 'display_name', 'status'],
                'tokens' => ['access_token', 'token_type', 'expires_at', 'refresh_token'],
            ])
            ->assertJsonPath('user.email', 'new.player@example.com')
            ->assertJsonPath('user.username', 'new_player')
            ->assertJsonPath('user.status', 'active')
            ->assertJsonMissingPath('user.password_hash');

        $this->assertDatabaseHas('users', ['email' => 'new.player@example.com']);
    }

    public function test_register_normalizes_email_and_username(): void
    {
        $this->postJson('/api/v1/auth/register', $this->payload([
            'email' => '  NEW.Player@EXAMPLE.COM  ',
            'username' => '  New_Player  ',
        ]))->assertStatus(201);

        $this->assertSame(1, User::where('email', 'new.player@example.com')->count());
    }

    public function test_register_rejects_duplicate_email(): void
    {
        User::create([
            'email' => 'dup@example.com',
            'username' => 'other_user',
            'display_name' => 'Other',
            'password_hash' => Hash::make('secret'),
        ]);

        $this->postJson('/api/v1/auth/register', $this->payload(['email' => 'dup@example.com']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');
    }

    public function test_register_rejects_duplicate_username(): void
    {
        User::create([
            'email' => 'other@example.com',
            'username' => 'taken_name',
            'display_name' => 'Other',
            'password_hash' => Hash::make('secret'),
        ]);

        $this->postJson('/api/v1/auth/register', $this->payload(['username' => 'taken_name']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('username');
    }

    public function test_register_rejects_invalid_username_format(): void
    {
        $this->postJson('/api/v1/auth/register', $this->payload(['username' => 'bad-name']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('username');
    }

    public function test_register_rejects_short_password(): void
    {
        $this->postJson('/api/v1/auth/register', $this->payload(['password' => 'short']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('password');
    }

    public function test_register_rejects_overlong_password(): void
    {
        $this->postJson('/api/v1/auth/register', $this->payload(['password' => str_repeat('x', 129)]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('password');
    }
}
