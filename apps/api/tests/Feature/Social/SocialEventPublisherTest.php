<?php

declare(strict_types=1);

namespace Tests\Feature\Social;

use App\Domain\Social\Services\SocialEventPublisher;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

/**
 * Integration test real contra Redis (no mocks). SW-05.2.
 *
 * phpredis subscribe() bloquea el proceso; para capturar eventos sin pcntl
 * se levanta un proceso PHP aparte como subscriber via proc_open, se espera
 * a que se conecte, se ejecuta el trabajo publicador en el proceso de test,
 * y se lee el stdout del subscriber con las secuencias recibidas.
 */
final class SocialEventPublisherTest extends TestCase
{
    // El subscriber raw y la prueba NUMSUB operan sobre el nombre literal
    // en el cable (con prefix 'arena:').
    private const CHANNEL = SocialEventPublisher::CHANNEL_WIRE;

    protected function setUp(): void
    {
        parent::setUp();
        Redis::connection('arena')->del(SocialEventPublisher::SEQ_KEY);
    }

    public function test_block_created_publishes_canonical_event(): void
    {
        $received = $this->captureFirst(function (): void {
            $this->app->make(SocialEventPublisher::class)->blockCreated('u-1', 'u-2');
        });

        $this->assertNotNull($received, 'subscriber received no message within deadline');
        $payload = json_decode($received, true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(1, $payload['v']);
        $this->assertSame('block.created', $payload['type']);
        $this->assertSame('u-1', $payload['blocker_id']);
        $this->assertSame('u-2', $payload['blocked_id']);
        $this->assertIsInt($payload['seq']);
        $this->assertGreaterThan(0, $payload['seq']);
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            $payload['event_id'],
            'event_id must be UUID v7',
        );
        $this->assertStringEndsWith('+00:00', $payload['occurred_at']);
    }

    public function test_block_removed_publishes_canonical_event(): void
    {
        $received = $this->captureFirst(function (): void {
            $this->app->make(SocialEventPublisher::class)->blockRemoved('u-3', 'u-4');
        });

        $this->assertNotNull($received);
        $payload = json_decode($received, true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame('block.removed', $payload['type']);
        $this->assertSame('u-3', $payload['blocker_id']);
        $this->assertSame('u-4', $payload['blocked_id']);
    }

    public function test_seq_is_monotonic_across_events(): void
    {
        $seqs = $this->captureN(3, function (): void {
            $p = $this->app->make(SocialEventPublisher::class);
            $p->blockCreated('u-a', 'u-b');
            $p->blockRemoved('u-a', 'u-b');
            $p->blockCreated('u-a', 'u-c');
        });

        $this->assertSame([1, 2, 3], $seqs);
    }

    private function captureFirst(callable $work): ?string
    {
        $msgs = $this->captureRaw(1, $work);

        return $msgs[0] ?? null;
    }

    /**
     * @return array<int,int>
     */
    private function captureN(int $expected, callable $work): array
    {
        $msgs = $this->captureRaw($expected, $work);

        return array_map(
            fn (string $m): int => (int) (json_decode($m, true, flags: JSON_THROW_ON_ERROR)['seq'] ?? 0),
            $msgs,
        );
    }

    /**
     * Levanta un subscriber PHP separado y publica $work en este proceso.
     * Devuelve los mensajes crudos (strings JSON).
     *
     * @return array<int,string>
     */
    private function captureRaw(int $expected, callable $work): array
    {
        $host = (string) env('REDIS_HOST', '127.0.0.1');
        $port = (int) env('REDIS_PORT', 6379);
        $db = (int) env('REDIS_ARENA_DB', 15);
        $channel = self::CHANNEL;

        $script = <<<PHP
        <?php
        \$r = new Redis();
        \$r->connect('{$host}', {$port});
        \$r->select({$db});
        \$r->setOption(Redis::OPT_READ_TIMEOUT, 2);
        \$msgs = [];
        try {
            \$r->subscribe(['{$channel}'], function (Redis \$r, string \$_c, string \$m) use (&\$msgs) {
                \$msgs[] = \$m;
                if (count(\$msgs) >= {$expected}) {
                    \$r->unsubscribe(['{$channel}']);
                }
            });
        } catch (Throwable \$e) {
            // phpredis puede tirar "read error" tras unsubscribe; ignorable
            // porque ya tenemos los mensajes acumulados en \$msgs.
        }
        echo json_encode(\$msgs);
        PHP;

        $path = tempnam(sys_get_temp_dir(), 'arena-sub-').'.php';
        file_put_contents($path, $script);

        $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open(['php', $path], $descriptors, $pipes);
        $this->assertIsResource($proc);

        // Esperar a que el subscriber este registrado en Redis.
        $this->waitForSubscribers($channel, 1, 3.0);

        try {
            $work();

            // Recoger stdout; el subscriber sale al recibir $expected mensajes.
            $out = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($proc);
        } finally {
            @unlink($path);
        }

        /** @var array<int,string>|null $decoded */
        $decoded = json_decode((string) $out, true);

        return is_array($decoded) ? $decoded : [];
    }

    private function waitForSubscribers(string $channel, int $expected, float $timeoutSec): void
    {
        // Cliente raw (sin prefix) para PUBSUB NUMSUB, que opera sobre el
        // nombre literal del canal. La connection 'arena' aplica prefix a
        // keys, lo cual contaminaria el nombre del canal.
        $probe = new \Redis();
        $probe->connect((string) env('REDIS_HOST', '127.0.0.1'), (int) env('REDIS_PORT', 6379));
        $probe->select((int) env('REDIS_ARENA_DB', 15));

        $deadline = microtime(true) + $timeoutSec;
        while (microtime(true) < $deadline) {
            $res = $probe->pubsub('numsub', [$channel]);
            // phpredis: array asociativo [canal => count].
            $count = is_array($res) ? (int) ($res[$channel] ?? 0) : 0;
            if ($count >= $expected) {
                return;
            }
            usleep(50_000);
        }
        $this->fail('subscriber did not register within timeout');
    }
}
