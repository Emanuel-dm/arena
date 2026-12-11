<?php

declare(strict_types=1);

namespace Tests\Feature\Domain\Identity;

use App\Domain\Identity\Enums\UserStatus;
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

    private function makeUser(string $suffix = '0'): User
    {
        return User::create([
            'email' => "u$suffix@example.com",
            'username' => "user_$suffix",
            'display_name' => 'U',
            'password_hash' => Hash::make('secret'),
        ]);
    }

    public function test_issue_stores_hash_only(): void
    {
        $user = $this->makeUser('issue');
        $r = (new RefreshTokenService())->issueNewFamily($user, '127.0.0.1', 'phpunit');

        $this->assertNotEmpty($r['token']);
        $row = RefreshToken::where('jti', $r['jti'])->firstOrFail();
        $this->assertSame(RefreshTokenService::hash($r['token']), $row->token_hash);
        $this->assertNotSame($r['token'], $row->token_hash);
        $this->assertSame($r['family_id'], $row->family_id);
        $this->assertSame('127.0.0.1', $row->created_ip);
    }

    public function test_rotate_inherits_family_id(): void
    {
        $user = $this->makeUser('rot');
        $svc = new RefreshTokenService();
        $t1 = $svc->issueNewFamily($user);
        $t2 = $svc->rotate($t1['token']);

        $this->assertNotNull($t2);
        $this->assertSame($t1['family_id'], $t2['family_id']);
        $this->assertNotSame($t1['jti'], $t2['jti']);
        $this->assertSame($t2['jti'], RefreshToken::find($t1['jti'])->replaced_by_jti);
        $this->assertNotNull(RefreshToken::find($t1['jti'])->revoked_at);
    }

    public function test_rotate_returns_null_for_unknown_token(): void
    {
        $this->assertNull((new RefreshTokenService())->rotate('nope'));
    }

    public function test_rotate_returns_null_for_expired_token(): void
    {
        $user = $this->makeUser('exp');
        $svc = new RefreshTokenService(ttlSeconds: 1);
        $t = $svc->issueNewFamily($user);
        RefreshToken::where('jti', $t['jti'])->update(['expires_at' => Carbon::now()->subMinute()]);

        $this->assertNull($svc->rotate($t['token']));
    }

    public function test_reuse_outside_grace_revokes_only_affected_family(): void
    {
        $user = $this->makeUser('reuse');
        $svc = new RefreshTokenService(concurrencyGraceSeconds: 10);

        // Familia A: login desde dispositivo 1
        $a1 = $svc->issueNewFamily($user);
        $a2 = $svc->rotate($a1['token']);

        // Familia B: login desde dispositivo 2 (concurrente)
        $b1 = $svc->issueNewFamily($user);

        // Mover la rotacion de a1 fuera de la ventana de gracia
        // para que el siguiente reuso cuente como ataque real.
        RefreshToken::where('jti', $a1['jti'])->update([
            'revoked_at' => Carbon::now()->subSeconds(60),
        ]);

        // Atacante reusa a1 -> debe revocar la familia A pero NO la B
        $this->assertNull($svc->rotate($a1['token']));

        $this->assertNotNull(RefreshToken::find($a1['jti'])->revoked_at);
        $this->assertNotNull(RefreshToken::find($a2['jti'])->revoked_at);
        $this->assertNull(RefreshToken::find($b1['jti'])->revoked_at,
            'La familia B (otro dispositivo) no deberia ser afectada por el reuso de A');
    }

    public function test_revoke_token_revokes_only_that_jti(): void
    {
        $user = $this->makeUser('revone');
        $svc = new RefreshTokenService();
        $t = $svc->issueNewFamily($user);

        $this->assertTrue($svc->revokeToken($t['token']));
        $this->assertNotNull(RefreshToken::find($t['jti'])->revoked_at);
        $this->assertFalse($svc->revokeToken($t['token']), 'Idempotente: segunda llamada no revoca nada');
    }

    public function test_revoke_all_for_user_is_idempotent(): void
    {
        $user = $this->makeUser('all');
        $svc = new RefreshTokenService();
        $svc->issueNewFamily($user);
        $svc->issueNewFamily($user);

        $this->assertSame(2, $svc->revokeAllForUser($user->id));
        $this->assertSame(0, $svc->revokeAllForUser($user->id));
    }

    public function test_rotate_refuses_suspended_user_and_kills_family(): void
    {
        $user = $this->makeUser('susp');
        $svc = new RefreshTokenService();
        $t = $svc->issueNewFamily($user);

        $user->update(['status' => UserStatus::Suspended]);
        $this->assertNull($svc->rotate($t['token']));
        $this->assertNotNull(RefreshToken::find($t['jti'])->revoked_at);
    }

    public function test_rotate_refuses_soft_deleted_user(): void
    {
        $user = $this->makeUser('del');
        $svc = new RefreshTokenService();
        $t = $svc->issueNewFamily($user);

        $user->delete();
        $this->assertNull($svc->rotate($t['token']));
        $this->assertNotNull(RefreshToken::find($t['jti'])->revoked_at);
    }

    public function test_cascade_delete_user_removes_refresh_tokens(): void
    {
        $user = $this->makeUser('cas');
        $t = (new RefreshTokenService())->issueNewFamily($user);

        $user->forceDelete();
        $this->assertNull(RefreshToken::find($t['jti']));
    }
}
