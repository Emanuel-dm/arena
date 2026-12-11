<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Social;

use App\Domain\Social\Enums\RoomRole;
use App\Domain\Social\Enums\RoomVisibility;
use App\Domain\Social\Models\Room;
use App\Domain\Social\Models\RoomMembership;
use App\Domain\Social\Services\TicketService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Redis;
use Tests\Support\SocialTestHelpers;
use Tests\TestCase;

final class TicketEndpointTest extends TestCase
{
    use RefreshDatabase;
    use SocialTestHelpers;

    protected function tearDown(): void
    {
        $this->cleanTicketKeys();
        parent::tearDown();
    }

    private function cleanTicketKeys(): void
    {
        $redis = Redis::connection('arena');
        foreach ($redis->keys('ws:ticket:*') as $k) {
            $redis->del($k);
        }
    }

    public function test_lobby_ticket_requires_jwt(): void
    {
        $this->postJson('/api/v1/ws/lobby/ticket')->assertStatus(401);
    }

    public function test_lobby_ticket_returns_opaque_ticket_bound_to_user(): void
    {
        $alice = $this->makeUser('ticket_alice');

        $response = $this->actingAsUser($alice)
            ->postJson('/api/v1/ws/lobby/ticket')
            ->assertStatus(200)
            ->assertJsonStructure(['ticket', 'expires_in', 'ws_url']);

        $ticket = $response->json('ticket');
        $svc = app(TicketService::class);

        $this->assertSame($alice->id, $svc->consume('lobby', $ticket));
    }

    public function test_room_ticket_rejected_for_non_viewer(): void
    {
        $alice = $this->makeUser('private_owner');
        $bob = $this->makeUser('outsider');

        $room = Room::create([
            'owner_id' => $alice->id,
            'name' => 'Private',
            'slug' => 'priv-ticket',
            'visibility' => RoomVisibility::Private,
            'capacity' => 5,
        ]);
        RoomMembership::create(['room_id' => $room->id, 'user_id' => $alice->id, 'role' => RoomRole::Owner]);

        $this->actingAsUser($bob)
            ->postJson("/api/v1/ws/rooms/{$room->slug}/ticket")
            ->assertStatus(403);
    }

    public function test_room_ticket_issued_to_authorized_viewer(): void
    {
        $alice = $this->makeUser('room_owner');

        $room = Room::create([
            'owner_id' => $alice->id,
            'name' => 'Public',
            'slug' => 'pub-ticket',
            'visibility' => RoomVisibility::Public,
            'capacity' => 5,
        ]);
        RoomMembership::create(['room_id' => $room->id, 'user_id' => $alice->id, 'role' => RoomRole::Owner]);

        $response = $this->actingAsUser($alice)
            ->postJson("/api/v1/ws/rooms/{$room->slug}/ticket")
            ->assertStatus(200);

        $ticket = $response->json('ticket');
        $svc = app(TicketService::class);

        $this->assertSame($alice->id, $svc->consume("room:{$room->slug}", $ticket));
    }
}
