<?php

declare(strict_types=1);

namespace Tests\Feature\Chat;

use App\Domain\Identity\Support\Uuid7;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Tests\Support\SocialTestHelpers;
use Tests\TestCase;

/**
 * End-to-end del endpoint HMAC-firmado. Cubre los flujos criticos del review:
 * firma valida acepta y persiste; replay de nonce -> 409; firma incorrecta -> 401;
 * timestamp fuera de ventana -> 401; body duplicado -> skipped (ON CONFLICT).
 */
final class ChatBatchEndpointTest extends TestCase
{
    use RefreshDatabase;
    use SocialTestHelpers;

    private string $secret;

    protected function setUp(): void
    {
        parent::setUp();
        // Secret aleatorio por test; escribimos a un tmp file y apuntamos la config.
        $this->secret = bin2hex(random_bytes(32));
        $path = storage_path('framework/testing-hmac.key');
        file_put_contents($path, $this->secret);
        chmod($path, 0600);
        config([
            'arena.hmac.active_kid' => 'k1',
            'arena.hmac.keys' => ['k1' => $path],
        ]);
        // Re-bind del singleton para que use la nueva config.
        $this->app->forgetInstance(\App\Domain\Chat\Services\HmacVerifier::class);
    }

    protected function tearDown(): void
    {
        $redis = Redis::connection('arena');
        foreach ($redis->keys('hmac:nonce:*') as $k) {
            $redis->del($k);
        }
        parent::tearDown();
    }

    private function sign(string $body, ?int $tsOverride = null, ?string $nonce = null): array
    {
        $ts = (string) ($tsOverride ?? Carbon::now('UTC')->timestamp);
        $nonce ??= bin2hex(random_bytes(16));
        $canonical = "POST\n/internal/chat/batch\n{$ts}\n{$nonce}\n" . hash('sha256', $body);
        $sig = hash_hmac('sha256', $canonical, $this->secret);

        return [
            'headers' => [
                'X-Arena-Kid' => 'k1',
                'X-Arena-Timestamp' => $ts,
                'X-Arena-Nonce' => $nonce,
                'X-Arena-Signature' => $sig,
                'Content-Type' => 'application/json',
            ],
            'nonce' => $nonce,
            'ts' => $ts,
        ];
    }

    public function test_accepts_valid_batch_and_inserts_message(): void
    {
        $alice = $this->makeUser('alice');
        $msgId = Uuid7::toString();
        $body = json_encode([
            'messages' => [[
                'id' => $msgId,
                'scope' => 'lobby',
                'sender_id' => $alice->id,
                'room_id' => null,
                'recipient_id' => null,
                'body' => 'hello world',
                'sent_at_ms' => Carbon::now('UTC')->getTimestampMs(),
            ]],
        ], JSON_THROW_ON_ERROR);
        $meta = $this->sign($body);

        $this->call('POST', '/internal/chat/batch', [], [], [], $this->headersToServer($meta['headers']), $body)
            ->assertStatus(202)
            ->assertJson(['inserted' => 1, 'skipped' => 0, 'rejected' => 0]);

        $row = DB::table('chat_messages')->find($msgId);
        $this->assertNotNull($row);
        $this->assertSame('hello world', $row->body);
    }

    public function test_replay_same_nonce_returns_409(): void
    {
        $alice = $this->makeUser('alice');
        $body = json_encode(['messages' => []], JSON_THROW_ON_ERROR);
        $meta = $this->sign($body);

        $this->call('POST', '/internal/chat/batch', [], [], [], $this->headersToServer($meta['headers']), $body)
            ->assertStatus(202);

        $this->call('POST', '/internal/chat/batch', [], [], [], $this->headersToServer($meta['headers']), $body)
            ->assertStatus(409);
    }

    public function test_bad_signature_returns_401(): void
    {
        $body = json_encode(['messages' => []], JSON_THROW_ON_ERROR);
        $meta = $this->sign($body);
        $meta['headers']['X-Arena-Signature'] = str_repeat('0', 64);

        $this->call('POST', '/internal/chat/batch', [], [], [], $this->headersToServer($meta['headers']), $body)
            ->assertStatus(401);
    }

    public function test_timestamp_out_of_window_returns_401(): void
    {
        $body = json_encode(['messages' => []], JSON_THROW_ON_ERROR);
        $meta = $this->sign($body, Carbon::now('UTC')->subHour()->timestamp);

        $this->call('POST', '/internal/chat/batch', [], [], [], $this->headersToServer($meta['headers']), $body)
            ->assertStatus(401);
    }

    public function test_duplicate_message_id_is_skipped_idempotently(): void
    {
        $alice = $this->makeUser('alice');
        $msgId = Uuid7::toString();
        $makeBody = fn () => json_encode([
            'messages' => [[
                'id' => $msgId,
                'scope' => 'lobby',
                'sender_id' => $alice->id,
                'room_id' => null,
                'recipient_id' => null,
                'body' => 'first',
                'sent_at_ms' => Carbon::now('UTC')->getTimestampMs(),
            ]],
        ], JSON_THROW_ON_ERROR);

        $body1 = $makeBody();
        $meta1 = $this->sign($body1);
        $this->call('POST', '/internal/chat/batch', [], [], [], $this->headersToServer($meta1['headers']), $body1)
            ->assertStatus(202)
            ->assertJsonPath('inserted', 1);

        $body2 = $makeBody();
        $meta2 = $this->sign($body2); // nuevo nonce
        $this->call('POST', '/internal/chat/batch', [], [], [], $this->headersToServer($meta2['headers']), $body2)
            ->assertStatus(202)
            ->assertJsonPath('inserted', 0)
            ->assertJsonPath('skipped', 1);
    }

    public function test_body_rejected_when_message_invalid(): void
    {
        $alice = $this->makeUser('alice');
        $body = json_encode([
            'messages' => [[
                'id' => 'not-uuid',
                'scope' => 'lobby',
                'sender_id' => $alice->id,
                'body' => '',
                'sent_at_ms' => 0,
            ]],
        ], JSON_THROW_ON_ERROR);
        $meta = $this->sign($body);

        $this->call('POST', '/internal/chat/batch', [], [], [], $this->headersToServer($meta['headers']), $body)
            ->assertStatus(202)
            ->assertJsonPath('rejected', 1)
            ->assertJsonPath('inserted', 0);
    }

    /**
     * @param  array<string, string>  $headers
     * @return array<string, string>
     */
    private function headersToServer(array $headers): array
    {
        $server = [];
        foreach ($headers as $k => $v) {
            if (strcasecmp($k, 'Content-Type') === 0) {
                $server['CONTENT_TYPE'] = $v;
                continue;
            }
            $server['HTTP_' . str_replace('-', '_', strtoupper($k))] = $v;
        }
        $server['REMOTE_ADDR'] = '127.0.0.1';

        return $server;
    }
}
