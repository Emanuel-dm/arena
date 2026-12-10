<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Auth;

use App\Domain\Identity\Enums\UserStatus;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\JwtIssuer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

final class MeAndJwtMiddlewareTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(array $overrides = []): User
    {
        return User::create(array_merge([
            'email' => 'me@example.com',
            'username' => 'me_user',
            'display_name' => 'Me',
            'password_hash' => Hash::make('secret'),
            'status' => UserStatus::Active,
        ], $overrides));
    }

    public function test_me_without_token_returns_401(): void
    {
        $this->getJson('/api/v1/me')->assertStatus(401);
    }

    public function test_me_with_malformed_token_returns_401(): void
    {
        $this->withHeader('Authorization', 'Bearer not-a-jwt')
            ->getJson('/api/v1/me')->assertStatus(401);
    }

    public function test_me_with_valid_token_returns_user(): void
    {
        $user = $this->makeUser();
        $r = JwtIssuer::fromConfig()->issueAccessToken($user, ['player:read']);

        $this->withHeader('Authorization', 'Bearer ' . $r['token'])
            ->getJson('/api/v1/me')
            ->assertStatus(200)
            ->assertJsonPath('data.id', $user->id)
            ->assertJsonPath('data.username', 'me_user')
            ->assertJsonMissingPath('data.password_hash');
    }

    public function test_me_rejects_suspended_user_even_with_valid_token(): void
    {
        $user = $this->makeUser();
        $r = JwtIssuer::fromConfig()->issueAccessToken($user, ['player:read']);

        $user->update(['status' => UserStatus::Suspended]);

        $this->withHeader('Authorization', 'Bearer ' . $r['token'])
            ->getJson('/api/v1/me')
            ->assertStatus(401);
    }

    public function test_me_rejects_soft_deleted_user(): void
    {
        $user = $this->makeUser();
        $r = JwtIssuer::fromConfig()->issueAccessToken($user, ['player:read']);

        $user->delete();

        $this->withHeader('Authorization', 'Bearer ' . $r['token'])
            ->getJson('/api/v1/me')
            ->assertStatus(401);
    }

    public function test_me_rejects_token_with_bad_signature(): void
    {
        $user = $this->makeUser();
        $r = JwtIssuer::fromConfig()->issueAccessToken($user, ['player:read']);

        // Corromper el segmento de firma
        $parts = explode('.', $r['token']);
        $parts[2] = strtr(base64_encode('tampered-signature'), '+/=', '-_');
        $tampered = implode('.', $parts);

        $this->withHeader('Authorization', 'Bearer ' . $tampered)
            ->getJson('/api/v1/me')
            ->assertStatus(401);
    }

    public function test_me_rejects_expired_token(): void
    {
        // TTL = 1 segundo, luego esperamos para que expire. Leeway=5 por defecto,
        // asi que forzamos leeway=0 en runtime.
        config(['jwt.access_ttl' => 1, 'jwt.leeway' => 0]);

        $user = $this->makeUser();
        $r = JwtIssuer::fromConfig()->issueAccessToken($user, ['player:read']);
        sleep(2);

        $this->withHeader('Authorization', 'Bearer ' . $r['token'])
            ->getJson('/api/v1/me')
            ->assertStatus(401);
    }
}
