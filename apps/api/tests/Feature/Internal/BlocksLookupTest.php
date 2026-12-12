<?php

declare(strict_types=1);

namespace Tests\Feature\Internal;

use App\Domain\Social\Models\Block;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\SocialTestHelpers;
use Tests\TestCase;

final class BlocksLookupTest extends TestCase
{
    use RefreshDatabase;
    use SocialTestHelpers;

    public function test_returns_blockers_and_blocked_in_a_single_set(): void
    {
        $alice = $this->makeUser('alice');
        $bob = $this->makeUser('bob');
        $carol = $this->makeUser('carol');

        // Alice bloquea a Bob; Carol bloquea a Alice.
        Block::create(['blocker_id' => $alice->id, 'blocked_id' => $bob->id]);
        Block::create(['blocker_id' => $carol->id, 'blocked_id' => $alice->id]);

        // La ruta es interna; el test corre con 127.0.0.1 por el server bag.
        $response = $this->call(
            'GET',
            "/internal/social/blocks/{$alice->id}",
            [],
            [],
            [],
            ['REMOTE_ADDR' => '127.0.0.1'],
        )->assertStatus(200);

        $payload = $response->json();
        $this->assertSame($alice->id, $payload['user_id']);
        sort($payload['blocked_or_blockers']);
        $expected = [$bob->id, $carol->id];
        sort($expected);
        $this->assertSame($expected, $payload['blocked_or_blockers']);
    }

    public function test_public_ip_rejected_by_internal_middleware(): void
    {
        $alice = $this->makeUser('alice');

        $this->call(
            'GET',
            "/internal/social/blocks/{$alice->id}",
            [],
            [],
            [],
            ['REMOTE_ADDR' => '8.8.8.8'],
        )->assertStatus(404);
    }
}
