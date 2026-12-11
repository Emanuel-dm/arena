<?php

declare(strict_types=1);

namespace Tests\Feature\Domain\Identity;

use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\JwtIssuer;
use App\Domain\Identity\Services\JwtVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

final class JwtAccessTtlTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(): User
    {
        return User::create([
            'email' => 'ttl@example.com',
            'username' => 'ttl_user',
            'display_name' => 'TTL',
            'password_hash' => Hash::make('secret'),
        ]);
    }

    public function test_config_default_access_ttl_is_600_seconds(): void
    {
        // Sin sobrescribir en .env.testing, el default de config/jwt.php es 600.
        $this->assertSame(600, (int) config('jwt.access_ttl'));
    }

    public function test_issued_token_exp_minus_iat_equals_600(): void
    {
        $user = $this->makeUser();

        $result = JwtIssuer::fromConfig()->issueAccessToken($user, ['player:read']);

        // Parsear el token y extraer los claims directamente.
        $token = JwtVerifier::fromConfig()->verify($result['token']);
        $this->assertNotNull($token);

        $iat = $token->claims()->get('iat');
        $exp = $token->claims()->get('exp');

        $this->assertInstanceOf(\DateTimeImmutable::class, $iat);
        $this->assertInstanceOf(\DateTimeImmutable::class, $exp);

        $delta = $exp->getTimestamp() - $iat->getTimestamp();
        $this->assertSame(600, $delta, 'Access token TTL must be exactly 600 seconds');
    }

    public function test_issuer_reads_ttl_dynamically_from_config(): void
    {
        // Con un override en runtime, el token nuevo refleja el nuevo TTL.
        config(['jwt.access_ttl' => 123]);

        $user = $this->makeUser();
        $r = JwtIssuer::fromConfig()->issueAccessToken($user, ['player:read']);

        $token = JwtVerifier::fromConfig()->verify($r['token']);
        $this->assertNotNull($token);
        $delta = $token->claims()->get('exp')->getTimestamp()
            - $token->claims()->get('iat')->getTimestamp();
        $this->assertSame(123, $delta);
    }
}
