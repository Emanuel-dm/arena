<?php

declare(strict_types=1);

namespace Tests\Feature\Internal;

use App\Domain\Social\Enums\RoomVisibility;
use App\Domain\Social\Models\Room;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\SocialTestHelpers;
use Tests\TestCase;

final class RoomLookupTest extends TestCase
{
    use RefreshDatabase;
    use SocialTestHelpers;

    public function test_returns_room_id_for_existing_slug(): void
    {
        $alice = $this->makeUser('alice');
        $room = Room::create([
            'owner_id' => $alice->id,
            'name' => 'Gang',
            'slug' => 'gang-01',
            'visibility' => RoomVisibility::Public,
            'capacity' => 10,
        ]);

        $this->call('GET', "/internal/social/rooms/gang-01", [], [], [], ['REMOTE_ADDR' => '127.0.0.1'])
            ->assertStatus(200)
            ->assertJsonPath('id', $room->id)
            ->assertJsonPath('slug', 'gang-01');
    }

    public function test_returns_404_for_unknown_slug(): void
    {
        $this->call('GET', '/internal/social/rooms/ghost', [], [], [], ['REMOTE_ADDR' => '127.0.0.1'])
            ->assertStatus(404);
    }

    public function test_public_ip_rejected_by_internal_middleware(): void
    {
        $alice = $this->makeUser('alice');
        Room::create([
            'owner_id' => $alice->id,
            'name' => 'Gang',
            'slug' => 'gang-01',
            'visibility' => RoomVisibility::Public,
            'capacity' => 10,
        ]);
        $this->call('GET', '/internal/social/rooms/gang-01', [], [], [], ['REMOTE_ADDR' => '8.8.8.8'])
            ->assertStatus(404);
    }
}
