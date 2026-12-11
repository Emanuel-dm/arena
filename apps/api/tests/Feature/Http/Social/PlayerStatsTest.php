<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Social;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Redis;
use Tests\Support\SocialTestHelpers;
use Tests\TestCase;

final class PlayerStatsTest extends TestCase
{
    use RefreshDatabase;
    use SocialTestHelpers;

    protected function tearDown(): void
    {
        $r = Redis::connection('arena');
        foreach ($r->keys('presence:*') as $k) {
            $r->del($k);
        }
        parent::tearDown();
    }

    public function test_stats_reports_offline_when_no_presence_set(): void
    {
        $alice = $this->makeUser('stats_alice');

        $this->getJson('/api/v1/players/stats_alice/stats')
            ->assertStatus(200)
            ->assertJsonPath('presence', 'offline')
            ->assertJsonPath('username', 'stats_alice');
    }

    public function test_stats_reflects_redis_presence(): void
    {
        $alice = $this->makeUser('stats_online');

        // Simular que el Game Server escribio presencia.
        Redis::connection('arena')->set("presence:user:{$alice->id}:state", 'online');

        $this->getJson('/api/v1/players/stats_online/stats')
            ->assertStatus(200)
            ->assertJsonPath('presence', 'online');
    }

    public function test_stats_404_for_unknown_user(): void
    {
        $this->getJson('/api/v1/players/ghost/stats')->assertStatus(404);
    }
}
