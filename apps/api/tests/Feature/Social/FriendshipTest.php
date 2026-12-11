<?php

declare(strict_types=1);

namespace Tests\Feature\Social;

use App\Domain\Social\Models\Block;
use App\Domain\Social\Models\Friendship;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\SocialTestHelpers;
use Tests\TestCase;

final class FriendshipTest extends TestCase
{
    use RefreshDatabase;
    use SocialTestHelpers;

    public function test_send_friend_request_creates_pending(): void
    {
        $alice = $this->makeUser('alice');
        $bob = $this->makeUser('bob');

        $this->actingAsUser($alice)
            ->postJson('/api/v1/friendships', ['username' => 'bob'])
            ->assertStatus(201)
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.requested_by', $alice->id);

        $this->assertDatabaseCount('friendships', 1);
    }

    public function test_bob_sees_incoming_request_but_not_outgoing(): void
    {
        $alice = $this->makeUser('alice');
        $bob = $this->makeUser('bob');

        $this->actingAsUser($alice)
            ->postJson('/api/v1/friendships', ['username' => 'bob'])
            ->assertStatus(201);

        // Bob ve la entrante
        $this->actingAsUser($bob)
            ->getJson('/api/v1/me/friend-requests')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');

        // Alice NO la ve como entrante (es su propia saliente)
        $this->actingAsUser($alice)
            ->getJson('/api/v1/me/friend-requests')
            ->assertJsonCount(0, 'data');
    }

    public function test_bob_accepts_and_both_see_friendship(): void
    {
        $alice = $this->makeUser('alice');
        $bob = $this->makeUser('bob');

        $created = $this->actingAsUser($alice)
            ->postJson('/api/v1/friendships', ['username' => 'bob'])
            ->json('data');

        $this->actingAsUser($bob)
            ->postJson("/api/v1/friendships/{$created['id']}/accept")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'accepted');

        $this->actingAsUser($alice)->getJson('/api/v1/me/friends')->assertJsonCount(1, 'data');
        $this->actingAsUser($bob)->getJson('/api/v1/me/friends')->assertJsonCount(1, 'data');
    }

    public function test_requester_cannot_accept_their_own_request(): void
    {
        $alice = $this->makeUser('alice');
        $this->makeUser('bob');

        $created = $this->actingAsUser($alice)
            ->postJson('/api/v1/friendships', ['username' => 'bob'])
            ->json('data');

        $this->actingAsUser($alice)
            ->postJson("/api/v1/friendships/{$created['id']}/accept")
            ->assertStatus(403);
    }

    public function test_third_party_cannot_accept_someone_else_request(): void
    {
        $alice = $this->makeUser('alice');
        $this->makeUser('bob');
        $carol = $this->makeUser('carol');

        $created = $this->actingAsUser($alice)
            ->postJson('/api/v1/friendships', ['username' => 'bob'])
            ->json('data');

        $this->actingAsUser($carol)
            ->postJson("/api/v1/friendships/{$created['id']}/accept")
            ->assertStatus(403);
    }

    public function test_decline_sets_declined(): void
    {
        $alice = $this->makeUser('alice');
        $bob = $this->makeUser('bob');

        $created = $this->actingAsUser($alice)
            ->postJson('/api/v1/friendships', ['username' => 'bob'])
            ->json('data');

        $this->actingAsUser($bob)
            ->postJson("/api/v1/friendships/{$created['id']}/decline")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'declined');
    }

    public function test_unfriend_removes_row(): void
    {
        $alice = $this->makeUser('alice');
        $bob = $this->makeUser('bob');

        $created = $this->actingAsUser($alice)
            ->postJson('/api/v1/friendships', ['username' => 'bob'])
            ->json('data');
        $this->actingAsUser($bob)->postJson("/api/v1/friendships/{$created['id']}/accept");

        $this->actingAsUser($alice)
            ->deleteJson("/api/v1/friendships/{$created['id']}")
            ->assertStatus(204);

        $this->assertDatabaseCount('friendships', 0);
    }

    public function test_cannot_friend_self(): void
    {
        $alice = $this->makeUser('alice');

        $this->actingAsUser($alice)
            ->postJson('/api/v1/friendships', ['username' => 'alice'])
            ->assertStatus(422);
    }

    public function test_duplicate_request_returns_same_row(): void
    {
        $alice = $this->makeUser('alice');
        $this->makeUser('bob');

        $first = $this->actingAsUser($alice)
            ->postJson('/api/v1/friendships', ['username' => 'bob'])
            ->json('data');

        $second = $this->actingAsUser($alice)
            ->postJson('/api/v1/friendships', ['username' => 'bob'])
            ->json('data');

        $this->assertSame($first['id'], $second['id']);
        $this->assertDatabaseCount('friendships', 1);
    }

    public function test_cannot_friend_when_blocked(): void
    {
        $alice = $this->makeUser('alice');
        $bob = $this->makeUser('bob');

        Block::create(['blocker_id' => $bob->id, 'blocked_id' => $alice->id]);

        $this->actingAsUser($alice)
            ->postJson('/api/v1/friendships', ['username' => 'bob'])
            ->assertStatus(403);
    }

    public function test_ordered_pair_constraint_enforced(): void
    {
        $alice = $this->makeUser('alice');
        $bob = $this->makeUser('bob');

        // No importa quien pida primero: el par se guarda ordenado.
        $this->actingAsUser($bob)
            ->postJson('/api/v1/friendships', ['username' => 'alice'])
            ->assertStatus(201);

        $row = Friendship::sole();
        $this->assertTrue(strcmp($row->user_a_id, $row->user_b_id) < 0);
    }
}
