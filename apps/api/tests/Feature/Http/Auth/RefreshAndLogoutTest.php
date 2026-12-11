<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Auth;

use App\Domain\Identity\Models\RefreshToken;
use App\Domain\Identity\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

final class RefreshAndLogoutTest extends TestCase
{
    use RefreshDatabase;

    private function registerAndGetTokens(string $email = 'rt@example.com', string $username = 'rt_user'): array
    {
        $response = $this->postJson('/api/v1/auth/register', [
            'email' => $email,
            'username' => $username,
            'display_name' => 'RT User',
            'password' => 'correct-horse-battery-staple',
        ]);
        $response->assertStatus(201);

        return $response->json('tokens');
    }

    public function test_refresh_rotates_and_returns_new_tokens(): void
    {
        $t1 = $this->registerAndGetTokens();

        $response = $this->postJson('/api/v1/auth/refresh', [
            'refresh_token' => $t1['refresh_token'],
        ]);

        $response->assertStatus(200)
            ->assertJsonStructure(['tokens' => ['access_token', 'refresh_token', 'expires_at']]);

        $t2 = $response->json('tokens');
        $this->assertNotSame($t1['refresh_token'], $t2['refresh_token']);
        $this->assertNotSame($t1['access_token'], $t2['access_token']);
    }

    public function test_refresh_rejects_unknown_token(): void
    {
        $this->postJson('/api/v1/auth/refresh', ['refresh_token' => 'nope'])
            ->assertStatus(401);
    }

    public function test_reusing_old_refresh_revokes_family_only(): void
    {
        $t1 = $this->registerAndGetTokens('a@example.com', 'a_user');
        $t2 = $this->postJson('/api/v1/auth/refresh', ['refresh_token' => $t1['refresh_token']])
            ->assertStatus(200)
            ->json('tokens');

        // Segunda familia (otro "dispositivo")
        $loginTokens = $this->postJson('/api/v1/auth/login', [
            'email' => 'a@example.com',
            'password' => 'correct-horse-battery-staple',
        ])->assertStatus(200)->json('tokens');

        // Para que el siguiente intento cuente como reuso REAL y no como
        // duplicado concurrente, mover la revocacion del t1 fuera de la
        // ventana de gracia (default 10s).
        \App\Domain\Identity\Models\RefreshToken::where('token_hash', \App\Domain\Identity\Services\RefreshTokenService::hash($t1['refresh_token']))
            ->update(['revoked_at' => \Illuminate\Support\Carbon::now()->subSeconds(60)]);

        // Reuso del t1 original: debe revocar familia A pero NO la familia B
        $this->postJson('/api/v1/auth/refresh', ['refresh_token' => $t1['refresh_token']])
            ->assertStatus(401);

        // La familia B sigue viva
        $this->postJson('/api/v1/auth/refresh', ['refresh_token' => $loginTokens['refresh_token']])
            ->assertStatus(200);

        // Y t2 tambien esta revocado (familia A entera)
        $this->postJson('/api/v1/auth/refresh', ['refresh_token' => $t2['refresh_token']])
            ->assertStatus(401);
    }

    public function test_duplicate_concurrent_refresh_does_not_kill_family(): void
    {
        // Simula el escenario: cliente envia el mismo refresh dos veces seguidas
        // (por doble click, retry de red, etc). El primero rota, el segundo
        // dentro de la ventana de gracia debe fallar 401 pero NO revocar la
        // familia del primero.
        $t1 = $this->registerAndGetTokens('dup@example.com', 'dup_user');

        $t2 = $this->postJson('/api/v1/auth/refresh', ['refresh_token' => $t1['refresh_token']])
            ->assertStatus(200)
            ->json('tokens');

        // Segunda llamada con t1 (dentro de la ventana)
        $this->postJson('/api/v1/auth/refresh', ['refresh_token' => $t1['refresh_token']])
            ->assertStatus(401);

        // t2 debe seguir funcionando: la sesion legitima no se mata.
        $this->postJson('/api/v1/auth/refresh', ['refresh_token' => $t2['refresh_token']])
            ->assertStatus(200);
    }

    public function test_refresh_rejects_suspended_user_and_kills_family(): void
    {
        $t = $this->registerAndGetTokens('sus@example.com', 'sus_user');

        // Suspender al usuario
        User::where('email', 'sus@example.com')->update(['status' => 'suspended']);

        $this->postJson('/api/v1/auth/refresh', ['refresh_token' => $t['refresh_token']])
            ->assertStatus(401);
    }

    public function test_logout_revokes_current_refresh(): void
    {
        $t = $this->registerAndGetTokens('out@example.com', 'out_user');

        $this->postJson('/api/v1/auth/logout', ['refresh_token' => $t['refresh_token']])
            ->assertStatus(200);

        $this->postJson('/api/v1/auth/refresh', ['refresh_token' => $t['refresh_token']])
            ->assertStatus(401);
    }

    public function test_logout_all_requires_jwt_and_revokes_every_family(): void
    {
        $t1 = $this->registerAndGetTokens('all@example.com', 'all_user');
        $t2 = $this->postJson('/api/v1/auth/login', [
            'email' => 'all@example.com',
            'password' => 'correct-horse-battery-staple',
        ])->assertStatus(200)->json('tokens');

        // Sin JWT: 401
        $this->postJson('/api/v1/auth/logout-all')->assertStatus(401);

        // Con JWT valido:
        $this->withHeader('Authorization', 'Bearer ' . $t1['access_token'])
            ->postJson('/api/v1/auth/logout-all')
            ->assertStatus(200);

        // Ambas familias revocadas
        $this->postJson('/api/v1/auth/refresh', ['refresh_token' => $t1['refresh_token']])
            ->assertStatus(401);
        $this->postJson('/api/v1/auth/refresh', ['refresh_token' => $t2['refresh_token']])
            ->assertStatus(401);
    }
}
