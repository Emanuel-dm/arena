<?php

declare(strict_types=1);

namespace Tests\Feature\Social;

use App\Domain\Social\Services\TicketService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Redis;
use Tests\Support\SocialTestHelpers;
use Tests\TestCase;

final class TicketServiceTest extends TestCase
{
    use RefreshDatabase;
    use SocialTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        // Aislar tests entre si: borrar solo las keys de la aplicacion.
        // NO hacemos FLUSHDB - la DB es compartida.
        $this->cleanArenaKeys();
    }

    protected function tearDown(): void
    {
        $this->cleanArenaKeys();
        parent::tearDown();
    }

    private function cleanArenaKeys(): void
    {
        $redis = Redis::connection('arena');
        $keys = $redis->keys('ws:ticket:*');
        if (! empty($keys)) {
            // phpredis devuelve keys SIN el prefix (lo quita al leer),
            // pero del() tambien lo agrega automaticamente.
            foreach ($keys as $k) {
                // k viene sin prefix 'arena:' por phpredis setOption PREFIX.
                $redis->del($k);
            }
        }
    }

    public function test_issue_returns_random_token_bound_to_user_and_scope(): void
    {
        $alice = $this->makeUser('tk_alice');
        $svc = new TicketService(ttlSeconds: 60);

        $ticket = $svc->issue($alice->id, 'lobby');

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $ticket);
        $this->assertSame($alice->id, $svc->consume('lobby', $ticket));
    }

    public function test_tickets_are_single_use(): void
    {
        $alice = $this->makeUser('tk_once');
        $svc = new TicketService();
        $t = $svc->issue($alice->id, 'lobby');

        $this->assertSame($alice->id, $svc->consume('lobby', $t));
        $this->assertNull($svc->consume('lobby', $t), 'El segundo consume debe fallar');
    }

    public function test_tickets_are_bound_to_scope(): void
    {
        $alice = $this->makeUser('tk_scope');
        $svc = new TicketService();
        $t = $svc->issue($alice->id, 'lobby');

        $this->assertNull($svc->consume('room:other', $t), 'No debe validar en scope distinto');
        // Y sigue valido en su scope propio
        $this->assertSame($alice->id, $svc->consume('lobby', $t));
    }

    public function test_consume_rejects_wrong_user(): void
    {
        $alice = $this->makeUser('tk_alice2');
        $bob = $this->makeUser('tk_bob');
        $svc = new TicketService();
        $t = $svc->issue($alice->id, 'lobby');

        // Con expectedUserId distinto, consume rechaza y NO borra la clave.
        $this->assertNull($svc->consume('lobby', $t, expectedUserId: $bob->id));
    }

    public function test_tickets_expire(): void
    {
        $alice = $this->makeUser('tk_exp');
        $svc = new TicketService(ttlSeconds: 1);
        $t = $svc->issue($alice->id, 'lobby');

        sleep(2);
        $this->assertNull($svc->consume('lobby', $t));
    }

    public function test_random_tokens_are_unique(): void
    {
        $alice = $this->makeUser('tk_u');
        $svc = new TicketService();

        $a = $svc->issue($alice->id, 'lobby');
        $b = $svc->issue($alice->id, 'lobby');
        $this->assertNotSame($a, $b);
    }
}
