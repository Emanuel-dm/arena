<?php

declare(strict_types=1);

namespace Tests\Feature\Social;

use App\Domain\Social\Enums\RoomRole;
use App\Domain\Social\Enums\RoomVisibility;
use App\Domain\Social\Models\Room;
use App\Domain\Social\Models\RoomMembership;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\SocialTestHelpers;
use Tests\TestCase;

final class RoomTest extends TestCase
{
    use RefreshDatabase;
    use SocialTestHelpers;

    public function test_create_public_room(): void
    {
        $alice = $this->makeUser('alice');

        $this->actingAsUser($alice)
            ->postJson('/api/v1/rooms', [
                'name' => 'Chess Hall',
                'slug' => 'chess-hall',
                'visibility' => 'public',
                'capacity' => 10,
                'topic' => 'friendly',
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.slug', 'chess-hall')
            ->assertJsonPath('data.owner_id', $alice->id)
            ->assertJsonPath('data.join_code', null);

        $this->assertDatabaseHas('room_memberships', [
            'user_id' => $alice->id,
            'role' => RoomRole::Owner->value,
        ]);
    }

    public function test_unlisted_room_gets_join_code(): void
    {
        $alice = $this->makeUser('alice');

        $response = $this->actingAsUser($alice)
            ->postJson('/api/v1/rooms', [
                'name' => 'Private Match',
                'slug' => 'priv',
                'visibility' => 'unlisted',
                'capacity' => 2,
            ])
            ->assertStatus(201);

        $this->assertNotNull($response->json('data.join_code'));
        $this->assertMatchesRegularExpression('/^[A-Z0-9]{8}$/', $response->json('data.join_code'));
    }

    public function test_duplicate_slug_rejected(): void
    {
        $alice = $this->makeUser('alice');

        $this->actingAsUser($alice)
            ->postJson('/api/v1/rooms', ['name' => 'A', 'slug' => 'same', 'visibility' => 'public', 'capacity' => 5])
            ->assertStatus(201);

        $this->actingAsUser($alice)
            ->postJson('/api/v1/rooms', ['name' => 'B', 'slug' => 'same', 'visibility' => 'public', 'capacity' => 5])
            ->assertStatus(422);
    }

    public function test_invalid_slug_format_rejected(): void
    {
        $alice = $this->makeUser('alice');

        $this->actingAsUser($alice)
            ->postJson('/api/v1/rooms', ['name' => 'X', 'slug' => 'BadSlug!', 'visibility' => 'public', 'capacity' => 5])
            ->assertStatus(422);
    }

    public function test_only_owner_can_delete(): void
    {
        $alice = $this->makeUser('alice');
        $bob = $this->makeUser('bob');

        $room = Room::create([
            'owner_id' => $alice->id,
            'name' => 'R',
            'slug' => 'r-01',
            'visibility' => RoomVisibility::Public,
            'capacity' => 5,
        ]);
        RoomMembership::create(['room_id' => $room->id, 'user_id' => $alice->id, 'role' => RoomRole::Owner]);

        $this->actingAsUser($bob)->deleteJson('/api/v1/rooms/r-01')->assertStatus(403);
        $this->actingAsUser($alice)->deleteJson('/api/v1/rooms/r-01')->assertStatus(204);
    }

    public function test_owner_can_promote_to_moderator(): void
    {
        $alice = $this->makeUser('alice');
        $bob = $this->makeUser('bob');

        $room = Room::create([
            'owner_id' => $alice->id,
            'name' => 'R',
            'slug' => 'r-02',
            'visibility' => RoomVisibility::Public,
            'capacity' => 5,
        ]);
        RoomMembership::create(['room_id' => $room->id, 'user_id' => $alice->id, 'role' => RoomRole::Owner]);

        $this->actingAsUser($alice)
            ->postJson('/api/v1/rooms/r-02/members', ['username' => 'bob', 'role' => 'moderator'])
            ->assertStatus(200)
            ->assertJsonPath('role', 'moderator');
    }

    public function test_non_mod_cannot_promote(): void
    {
        $alice = $this->makeUser('alice');
        $bob = $this->makeUser('bob');
        $carol = $this->makeUser('carol');

        $room = Room::create([
            'owner_id' => $alice->id,
            'name' => 'R',
            'slug' => 'r-03',
            'visibility' => RoomVisibility::Public,
            'capacity' => 5,
        ]);
        RoomMembership::create(['room_id' => $room->id, 'user_id' => $alice->id, 'role' => RoomRole::Owner]);

        $this->actingAsUser($bob)
            ->postJson('/api/v1/rooms/r-03/members', ['username' => 'carol', 'role' => 'moderator'])
            ->assertStatus(403);
    }

    public function test_owner_cannot_be_banned_via_set_role(): void
    {
        $alice = $this->makeUser('alice');

        $room = Room::create([
            'owner_id' => $alice->id,
            'name' => 'R',
            'slug' => 'r-04',
            'visibility' => RoomVisibility::Public,
            'capacity' => 5,
        ]);
        RoomMembership::create(['room_id' => $room->id, 'user_id' => $alice->id, 'role' => RoomRole::Owner]);

        $this->actingAsUser($alice)
            ->postJson('/api/v1/rooms/r-04/members', ['username' => 'alice', 'role' => 'banned'])
            ->assertStatus(422);
    }

    public function test_cannot_set_owner_role_via_members_endpoint(): void
    {
        $alice = $this->makeUser('alice');
        $this->makeUser('bob');

        $room = Room::create([
            'owner_id' => $alice->id,
            'name' => 'R',
            'slug' => 'r-05',
            'visibility' => RoomVisibility::Public,
            'capacity' => 5,
        ]);
        RoomMembership::create(['room_id' => $room->id, 'user_id' => $alice->id, 'role' => RoomRole::Owner]);

        $this->actingAsUser($alice)
            ->postJson('/api/v1/rooms/r-05/members', ['username' => 'bob', 'role' => 'owner'])
            ->assertStatus(422);
    }

    public function test_private_room_hidden_from_non_members(): void
    {
        $alice = $this->makeUser('alice');
        $bob = $this->makeUser('bob');

        $room = Room::create([
            'owner_id' => $alice->id,
            'name' => 'R',
            'slug' => 'priv-r',
            'visibility' => RoomVisibility::Private,
            'capacity' => 5,
        ]);
        RoomMembership::create(['room_id' => $room->id, 'user_id' => $alice->id, 'role' => RoomRole::Owner]);

        $this->actingAsUser($bob)->getJson('/api/v1/rooms/priv-r')->assertStatus(403);
        $this->actingAsUser($alice)->getJson('/api/v1/rooms/priv-r')->assertStatus(200);
    }

    public function test_index_only_lists_public_rooms(): void
    {
        $alice = $this->makeUser('alice');

        Room::create([
            'owner_id' => $alice->id,
            'name' => 'P',
            'slug' => 'public1',
            'visibility' => RoomVisibility::Public,
            'capacity' => 5,
        ]);
        Room::create([
            'owner_id' => $alice->id,
            'name' => 'U',
            'slug' => 'unlisted1',
            'visibility' => RoomVisibility::Unlisted,
            'capacity' => 5,
            'join_code' => 'ABCDEFGH',
        ]);

        $this->actingAsUser($alice)
            ->getJson('/api/v1/rooms')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');
    }

    public function test_join_code_hidden_for_non_members(): void
    {
        $alice = $this->makeUser('alice');
        $bob = $this->makeUser('bob');

        $room = Room::create([
            'owner_id' => $alice->id,
            'name' => 'U',
            'slug' => 'u-code',
            'visibility' => RoomVisibility::Unlisted,
            'capacity' => 5,
            'join_code' => 'ABCDEFGH',
        ]);
        RoomMembership::create(['room_id' => $room->id, 'user_id' => $alice->id, 'role' => RoomRole::Owner]);

        // Bob no es miembro: 403 por policy de view.
        $this->actingAsUser($bob)->getJson('/api/v1/rooms/u-code')->assertStatus(403);
        // Alice (owner): sí ve el join_code.
        $this->actingAsUser($alice)
            ->getJson('/api/v1/rooms/u-code')
            ->assertStatus(200)
            ->assertJsonPath('data.join_code', 'ABCDEFGH');
    }
}
