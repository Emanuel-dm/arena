<?php

declare(strict_types=1);

namespace Tests\Feature\Social;

use App\Domain\Social\Enums\RoomRole;
use App\Domain\Social\Enums\RoomVisibility;
use App\Domain\Social\Models\Block;
use App\Domain\Social\Models\Invitation;
use App\Domain\Social\Models\Room;
use App\Domain\Social\Models\RoomMembership;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\SocialTestHelpers;
use Tests\TestCase;

final class InvitationTest extends TestCase
{
    use RefreshDatabase;
    use SocialTestHelpers;

    public function test_send_friendship_invitation(): void
    {
        $alice = $this->makeUser('alice');
        $this->makeUser('bob');

        $this->actingAsUser($alice)
            ->postJson('/api/v1/invitations', [
                'kind' => 'friendship',
                'recipient_username' => 'bob',
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.kind', 'friendship')
            ->assertJsonPath('data.status', 'pending');
    }

    public function test_room_invitation_requires_room_slug(): void
    {
        $alice = $this->makeUser('alice');
        $this->makeUser('bob');

        $this->actingAsUser($alice)
            ->postJson('/api/v1/invitations', ['kind' => 'room', 'recipient_username' => 'bob'])
            ->assertStatus(422);
    }

    public function test_send_room_invitation(): void
    {
        $alice = $this->makeUser('alice');
        $this->makeUser('bob');

        $room = Room::create([
            'owner_id' => $alice->id,
            'name' => 'R',
            'slug' => 'r-inv',
            'visibility' => RoomVisibility::Public,
            'capacity' => 5,
        ]);
        RoomMembership::create(['room_id' => $room->id, 'user_id' => $alice->id, 'role' => RoomRole::Owner]);

        $this->actingAsUser($alice)
            ->postJson('/api/v1/invitations', [
                'kind' => 'room',
                'recipient_username' => 'bob',
                'room_slug' => 'r-inv',
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.kind', 'room')
            ->assertJsonPath('data.room_id', $room->id);
    }

    public function test_recipient_sees_pending_invitations(): void
    {
        $alice = $this->makeUser('alice');
        $bob = $this->makeUser('bob');

        $this->actingAsUser($alice)->postJson('/api/v1/invitations', [
            'kind' => 'friendship',
            'recipient_username' => 'bob',
        ]);

        $this->actingAsUser($bob)
            ->getJson('/api/v1/me/invitations')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');
    }

    public function test_accept_invitation_marks_accepted(): void
    {
        $alice = $this->makeUser('alice');
        $bob = $this->makeUser('bob');

        $inv = Invitation::create([
            'kind' => 'friendship',
            'sender_id' => $alice->id,
            'recipient_id' => $bob->id,
            'status' => 'pending',
            'expires_at' => Carbon::now()->addDay(),
        ]);

        $this->actingAsUser($bob)
            ->postJson("/api/v1/invitations/{$inv->id}/accept")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'accepted');
    }

    public function test_only_recipient_can_accept(): void
    {
        $alice = $this->makeUser('alice');
        $bob = $this->makeUser('bob');
        $carol = $this->makeUser('carol');

        $inv = Invitation::create([
            'kind' => 'friendship',
            'sender_id' => $alice->id,
            'recipient_id' => $bob->id,
            'status' => 'pending',
            'expires_at' => Carbon::now()->addDay(),
        ]);

        $this->actingAsUser($carol)
            ->postJson("/api/v1/invitations/{$inv->id}/accept")
            ->assertStatus(422);
    }

    public function test_only_sender_can_revoke(): void
    {
        $alice = $this->makeUser('alice');
        $bob = $this->makeUser('bob');

        $inv = Invitation::create([
            'kind' => 'friendship',
            'sender_id' => $alice->id,
            'recipient_id' => $bob->id,
            'status' => 'pending',
            'expires_at' => Carbon::now()->addDay(),
        ]);

        $this->actingAsUser($bob)
            ->postJson("/api/v1/invitations/{$inv->id}/revoke")
            ->assertStatus(422);

        $this->actingAsUser($alice)
            ->postJson("/api/v1/invitations/{$inv->id}/revoke")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'revoked');
    }

    public function test_expired_invitation_cannot_be_accepted(): void
    {
        $alice = $this->makeUser('alice');
        $bob = $this->makeUser('bob');

        $inv = Invitation::create([
            'kind' => 'friendship',
            'sender_id' => $alice->id,
            'recipient_id' => $bob->id,
            'status' => 'pending',
            'expires_at' => Carbon::now()->subMinute(),
        ]);

        $this->actingAsUser($bob)
            ->postJson("/api/v1/invitations/{$inv->id}/accept")
            ->assertStatus(422)
            ->assertJson(['message' => 'expired']);

        $this->assertSame('expired', $inv->fresh()->status->value);
    }

    public function test_cannot_invite_blocked_user(): void
    {
        $alice = $this->makeUser('alice');
        $bob = $this->makeUser('bob');

        Block::create(['blocker_id' => $bob->id, 'blocked_id' => $alice->id]);

        $this->actingAsUser($alice)
            ->postJson('/api/v1/invitations', [
                'kind' => 'friendship',
                'recipient_username' => 'bob',
            ])
            ->assertStatus(422);
    }

    public function test_cannot_invite_self(): void
    {
        $alice = $this->makeUser('alice');

        $this->actingAsUser($alice)
            ->postJson('/api/v1/invitations', [
                'kind' => 'friendship',
                'recipient_username' => 'alice',
            ])
            ->assertStatus(422);
    }
}
