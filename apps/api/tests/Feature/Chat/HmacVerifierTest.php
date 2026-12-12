<?php

declare(strict_types=1);

namespace Tests\Feature\Chat;

use App\Domain\Chat\Services\HmacVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

final class HmacVerifierTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        $this->cleanNonces();
        parent::tearDown();
    }

    private function cleanNonces(): void
    {
        $redis = Redis::connection('arena');
        foreach ($redis->keys('hmac:nonce:*') as $k) {
            $redis->del($k);
        }
    }

    private function makeVerifier(array $overrides = []): HmacVerifier
    {
        return new HmacVerifier(
            keysByKid: $overrides['keys'] ?? ['k1' => str_repeat('a', 64)],
            toleranceSeconds: $overrides['tolerance'] ?? 300,
            nonceTtlSeconds: $overrides['nonceTtl'] ?? 360,
        );
    }

    private function signAndCall(
        HmacVerifier $v,
        string $secret,
        string $body,
        ?int $tsOverride = null,
        ?string $nonceOverride = null,
    ): string {
        $ts = (string) ($tsOverride ?? Carbon::now('UTC')->timestamp);
        $nonce = $nonceOverride ?? bin2hex(random_bytes(16));
        $canonical = 'POST' . "\n" . '/internal/chat/batch' . "\n" . $ts . "\n" . $nonce . "\n" . hash('sha256', $body);
        $sig = hash_hmac('sha256', $canonical, $secret);

        return $v->verifyAndReserve('POST', '/internal/chat/batch', $body, 'k1', $ts, $nonce, $sig);
    }

    public function test_accepts_valid_signature_and_reserves_nonce(): void
    {
        $secret = str_repeat('a', 64);
        $v = $this->makeVerifier(['keys' => ['k1' => $secret]]);

        $this->assertSame(HmacVerifier::CODE_OK, $this->signAndCall($v, $secret, '{"messages":[]}'));
    }

    public function test_rejects_reused_nonce_atomically(): void
    {
        $secret = str_repeat('b', 64);
        $v = $this->makeVerifier(['keys' => ['k1' => $secret]]);
        $nonce = bin2hex(random_bytes(16));

        $this->assertSame(HmacVerifier::CODE_OK, $this->signAndCall($v, $secret, '{}', null, $nonce));
        $this->assertSame(HmacVerifier::CODE_NONCE_REPLAY, $this->signAndCall($v, $secret, '{}', null, $nonce));
    }

    public function test_rejects_bad_signature(): void
    {
        $v = $this->makeVerifier(['keys' => ['k1' => str_repeat('c', 64)]]);
        $ts = (string) Carbon::now('UTC')->timestamp;
        $nonce = bin2hex(random_bytes(16));

        $this->assertSame(
            HmacVerifier::CODE_BAD_SIGNATURE,
            $v->verifyAndReserve('POST', '/internal/chat/batch', '{}', 'k1', $ts, $nonce, str_repeat('0', 64)),
        );
    }

    public function test_rejects_timestamp_skew(): void
    {
        $secret = str_repeat('d', 64);
        $v = $this->makeVerifier(['keys' => ['k1' => $secret]]);
        // 10 minutos atras (> tolerancia default 300s).
        $ts = Carbon::now('UTC')->subMinutes(10)->timestamp;

        $this->assertSame(HmacVerifier::CODE_TIMESTAMP_SKEW, $this->signAndCall($v, $secret, '{}', $ts));
    }

    public function test_rejects_unknown_kid(): void
    {
        $v = $this->makeVerifier(['keys' => ['k1' => str_repeat('e', 64)]]);
        $ts = (string) Carbon::now('UTC')->timestamp;
        $nonce = bin2hex(random_bytes(16));
        $sig = str_repeat('0', 64);

        $this->assertSame(
            HmacVerifier::CODE_UNKNOWN_KID,
            $v->verifyAndReserve('POST', '/internal/chat/batch', '{}', 'k2', $ts, $nonce, $sig),
        );
    }

    public function test_rejects_bad_headers(): void
    {
        $v = $this->makeVerifier();
        // nonce longitud invalida
        $this->assertSame(
            HmacVerifier::CODE_BAD_HEADERS,
            $v->verifyAndReserve('POST', '/x', '{}', 'k1', '1700000000', 'xx', str_repeat('0', 64)),
        );
        // timestamp no digit
        $this->assertSame(
            HmacVerifier::CODE_BAD_HEADERS,
            $v->verifyAndReserve('POST', '/x', '{}', 'k1', 'abc', str_repeat('a', 32), str_repeat('0', 64)),
        );
    }

    public function test_release_nonce_allows_retry_with_same_nonce(): void
    {
        $secret = str_repeat('f', 64);
        $v = $this->makeVerifier(['keys' => ['k1' => $secret]]);
        $nonce = bin2hex(random_bytes(16));

        $this->assertSame(HmacVerifier::CODE_OK, $this->signAndCall($v, $secret, '{}', null, $nonce));
        $v->releaseNonce('k1', $nonce);
        $this->assertSame(HmacVerifier::CODE_OK, $this->signAndCall($v, $secret, '{}', null, $nonce));
    }

    public function test_canonical_uses_utc_regardless_of_app_timezone(): void
    {
        // Forzar runtime a otra timezone; HmacVerifier siempre compara en UTC.
        date_default_timezone_set('America/Bogota');
        try {
            $secret = str_repeat('a', 64);
            $v = $this->makeVerifier(['keys' => ['k1' => $secret]]);
            $this->assertSame(HmacVerifier::CODE_OK, $this->signAndCall($v, $secret, '{}'));
        } finally {
            date_default_timezone_set('UTC');
        }
    }
}
