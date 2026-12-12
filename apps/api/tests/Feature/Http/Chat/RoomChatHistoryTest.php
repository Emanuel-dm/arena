<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Chat;

use App\Domain\Identity\Support\Uuid7;
use App\Domain\Social\Enums\ChatScope;
use App\Domain\Social\Enums\RoomRole;
use App\Domain\Social\Enums\RoomVisibility;
use App\Domain\Social\Models\Room;
use App\Domain\Social\Models\RoomMembership;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\SocialTestHelpers;
use Tests\TestCase;

final class RoomChatHistoryTest extends TestCase
{
    use RefreshDatabase;
    use SocialTestHelpers;

    private function seedRoomWithMessages(Room $room, string $senderId, int $count = 3): void
    {
        $now = Carbon::now('UTC');
        for ($i = 0; $i < $count; $i++) {
            DB::table('chat_messages')->insert([
                'id' => Uuid7::toString(),
                'scope' => ChatScope::Room->value,
                'room_id' => $room->id,
                'sender_id' => $senderId,
                'recipient_id' => null,
                'body' => "room msg $i",
                'sent_at' => $now->copy()->subSeconds($count - $i),
                'created_at' => $now,
            ]);
        }
    }

    public function test_member_can_read_room_history(): void
    {
        $alice = $this->makeUser('alice');
        $room = Room::create([
            'owner_id' => $alice->id,
            'name' => 'Gang',
            'slug' => 'gang-01',
            'visibility' => RoomVisibility::Public,
            'capacity' => 10,
        ]);
        RoomMembership::create(['room_id' => $room->id, 'user_id' => $alice->id, 'role' => RoomRole::Owner]);
        $this->seedRoomWithMessages($room, $alice->id, 2);

        $this->actingAsUser($alice)
            ->getJson('/api/v1/rooms/gang-01/chat')
            ->assertStatus(200)
            ->assertJsonCount(2, 'data');
    }

    public function test_non_member_forbidden(): void
    {
        $alice = $this->makeUser('alice');
        $bob = $this->makeUser('bob');
        $room = Room::create([
            'owner_id' => $alice->id,
            'name' => 'Gang',
            'slug' => 'gang-02',
            'visibility' => RoomVisibility::Public,
            'capacity' => 10,
        ]);
        RoomMembership::create(['room_id' => $room->id, 'user_id' => $alice->id, 'role' => RoomRole::Owner]);
        $this->seedRoomWithMessages($room, $alice->id, 2);

        $this->actingAsUser($bob)
            ->getJson('/api/v1/rooms/gang-02/chat')
            ->assertStatus(403);
    }

    public function test_cursor_pagination(): void
    {
        $alice = $this->makeUser('alice');
        $room = Room::create([
            'owner_id' => $alice->id,
            'name' => 'Gang',
            'slug' => 'gang-03',
            'visibility' => RoomVisibility::Public,
            'capacity' => 10,
        ]);
        RoomMembership::create(['room_id' => $room->id, 'user_id' => $alice->id, 'role' => RoomRole::Owner]);
        $this->seedRoomWithMessages($room, $alice->id, 5);

        $response = $this->actingAsUser($alice)
            ->getJson('/api/v1/rooms/gang-03/chat?limit=2')
            ->assertStatus(200)
            ->assertJsonCount(2, 'data');

        $next = $response->json('next_cursor');
        $this->assertIsString($next);

        $page2 = $this->actingAsUser($alice)
            ->getJson('/api/v1/rooms/gang-03/chat?limit=2&cursor=' . urlencode($next))
            ->assertStatus(200);
        $page2->assertJsonCount(2, 'data');
    }
}
