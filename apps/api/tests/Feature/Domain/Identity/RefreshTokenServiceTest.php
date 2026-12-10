<?php

declare(strict_types=1);

namespace Tests\Feature\Domain\Identity;

use App\Domain\Identity\Models\RefreshToken;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\RefreshTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

final class RefreshTokenServiceTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $suffix = ''): User
    {
        return User::create([
            'email' => "user$suffix@example.com",
            'username' => "user_$suffix" ?: 'user_000',
            'display_name' => 'U',
            'password_hash' => Hash::make('secret'),
        ]);
    }

    public function test_issue_stores_hash_only(): void
    {
        $user = $this->makeUser('_issue');
        $service = new RefreshTokenService();

        $result = $service->issue($user, ip: '127.0.0.1', userAgent: 'phpunit');

        $this->assertNotEmpty($result['token']);
        $row = RefreshToken::where('jti', $result['jti'])->firstOrFail();

        $this->assertSame(RefreshTokenService::hash($result['token']), $row->token_hash);
        $this->assertNotSame($result['token'], $row->token_hash);
        $this->assertSame('127.0.0.1', $row->created_ip);
        $this->assertSame('phpunit', $row->user_agent);
    }

    public function test_rotate_issues_new_token_and_revokes_old(): void
    {
        $user = $this->makeUser('_rot');
        $service = new RefreshTokenService();
        $first = $service->issue($user);

        $second = $service->rotate($first['token']);

        $this->assertNotNull($second);
        $this->assertNotSame($first['jti'], $second['jti']);
        $this->assertNotSame($first['token'], $second['token']);

        $oldRow = RefreshToken::find($first['jti']);
        $this->assertNotNull($oldRow->revoked_at);
        $this->assertSame($second['jti'], $oldRow->replaced_by_jti);

        $newRow = RefreshToken::find($second['jti']);
        $this->assertNull($newRow->revoked_at);
    }

    public function test_rotate_returns_null_for_unknown_token(): void
    {
        $service = new RefreshTokenService();
        $this->assertNull($service->rotate('nonexistent-token'));
    }

    public function test_rotate_returns_null_for_expired_token(): void
    {
        $user = $this->makeUser('_exp');
        $service = new RefreshTokenService(ttlSeconds: 1);
        $issued = $service->issue($user);

        // Simular expiracion sin dormir:
        RefreshToken::where('jti', $issued['jti'])->update([
            'expires_at' => Carbon::now()->subMinute(),
        ]);

        $this->assertNull($service->rotate($issued['token']));
    }

    public function test_reusing_a_rotated_token_revokes_entire_family(): void
    {
        $user = $this->makeUser('_reuse');
        $service = new RefreshTokenService();

        $t1 = $service->issue($user);
        $t2 = $service->rotate($t1['token']);  // valido
        $this->assertNotNull($t2);
        $t3 = $service->rotate($t2['token']);  // valido
        $this->assertNotNull($t3);

        // Atacante presenta t1 (ya rotado). Debe fallar y revocar la familia.
        $result = $service->rotate($t1['token']);
        $this->assertNull($result);

        foreach ([$t1['jti'], $t2['jti'], $t3['jti']] as $jti) {
            $this->assertNotNull(
                RefreshToken::find($jti)->revoked_at,
                "jti $jti should be revoked after reuse detection",
            );
        }
    }

    public function test_revoke_all_for_user_is_idempotent(): void
    {
        $user = $this->makeUser('_revall');
        $service = new RefreshTokenService();
        $service->issue($user);
        $service->issue($user);

        $this->assertSame(2, $service->revokeAllForUser($user->id));
        $this->assertSame(0, $service->revokeAllForUser($user->id));
    }

    public function test_cascade_delete_user_removes_refresh_tokens(): void
    {
        $user = $this->makeUser('_cascade');
        $service = new RefreshTokenService();
        $issued = $service->issue($user);

        $user->forceDelete();

        $this->assertNull(RefreshToken::find($issued['jti']));
    }
}
