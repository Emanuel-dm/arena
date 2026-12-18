<?php

declare(strict_types=1);

namespace Tests\Feature\Social;

use App\Domain\Chat\Services\HmacVerifier;
use App\Domain\Identity\Support\Uuid7;
use App\Domain\Social\Enums\RoomVisibility;
use App\Domain\Social\Models\Room;
use App\Domain\Social\Models\RoomMembership;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Redis;
use Tests\Support\SocialTestHelpers;
use Tests\TestCase;

/**
 * SW-05.3 §A: autorización HMAC para reconexión Colyseus.
 * Cubre contrato (200 + payload), aislamiento por membership,
 * sala cerrada (soft-deleted), coincidencia slug/id y fail-closed HMAC.
 */
final class RoomAuthorizeEndpointTest extends TestCase
{
    use RefreshDatabase;
    use SocialTestHelpers;

    private string $secret;

    protected function setUp(): void
    {
        parent::setUp();
        $this->secret = bin2hex(random_bytes(32));
        $path = storage_path('framework/testing-hmac-sw053.key');
        file_put_contents($path, $this->secret);
        chmod($path, 0600);
        config([
            'arena.hmac.active_kid' => 'k1',
            'arena.hmac.keys' => ['k1' => $path],
        ]);
        $this->app->forgetInstance(HmacVerifier::class);
    }

    protected function tearDown(): void
    {
        $redis = Redis::connection('arena');
        foreach ($redis->keys('hmac:nonce:*') as $k) {
            $redis->del($k);
        }
        parent::tearDown();
    }

    private function sign(string $body, ?int $tsOverride = null, ?string $nonce = null): array
    {
        $ts = (string) ($tsOverride ?? Carbon::now('UTC')->timestamp);
        $nonce ??= bin2hex(random_bytes(16));
        $canonical = "POST\n/internal/rooms/authorize\n{$ts}\n{$nonce}\n".hash('sha256', $body);
        $sig = hash_hmac('sha256', $canonical, $this->secret);

        return [
            'X-Arena-Kid' => 'k1',
            'X-Arena-Timestamp' => $ts,
            'X-Arena-Nonce' => $nonce,
            'X-Arena-Signature' => $sig,
            'Content-Type' => 'application/json',
        ];
    }

    private function makeRoom(string $slug, RoomVisibility $vis, string $ownerId): Room
    {
        return Room::create([
            'owner_id' => $ownerId,
            'name' => ucfirst($slug),
            'slug' => $slug,
            'visibility' => $vis->value,
            'capacity' => 20,
            'join_code' => $vis === RoomVisibility::Unlisted ? Room::generateJoinCode() : null,
        ]);
    }

    public function test_public_room_authorizes_any_user(): void
    {
        $alice = $this->makeUser('alice');
        $bob = $this->makeUser('bob');
        $room = $this->makeRoom('lobby-a', RoomVisibility::Public, $alice->id);

        $body = json_encode(['user_id' => $bob->id, 'room_slug' => $room->slug, 'room_id' => $room->id]);
        $this->postJson('/internal/rooms/authorize', json_decode($body, true), $this->sign($body))
            ->assertStatus(200)
            ->assertJson(['authorized' => true, 'reason' => 'ok']);
    }

    public function test_private_room_denies_non_member(): void
    {
        $alice = $this->makeUser('alice');
        $bob = $this->makeUser('bob');
        $room = $this->makeRoom('vip', RoomVisibility::Private, $alice->id);

        $body = json_encode(['user_id' => $bob->id, 'room_slug' => $room->slug, 'room_id' => $room->id]);
        $this->postJson('/internal/rooms/authorize', json_decode($body, true), $this->sign($body))
            ->assertStatus(200)
            ->assertJson(['authorized' => false, 'reason' => 'not_a_member']);
    }

    public function test_private_room_authorizes_member(): void
    {
        $alice = $this->makeUser('alice');
        $bob = $this->makeUser('bob');
        $room = $this->makeRoom('vip2', RoomVisibility::Private, $alice->id);
        RoomMembership::create([
            'room_id' => $room->id,
            'user_id' => $bob->id,
        ]);

        $body = json_encode(['user_id' => $bob->id, 'room_slug' => $room->slug, 'room_id' => $room->id]);
        $this->postJson('/internal/rooms/authorize', json_decode($body, true), $this->sign($body))
            ->assertStatus(200)
            ->assertJson(['authorized' => true, 'reason' => 'ok']);
    }

    public function test_room_closed_when_soft_deleted(): void
    {
        $alice = $this->makeUser('alice');
        $room = $this->makeRoom('gone', RoomVisibility::Public, $alice->id);
        $room->delete();

        $body = json_encode(['user_id' => $alice->id, 'room_slug' => $room->slug, 'room_id' => $room->id]);
        $this->postJson('/internal/rooms/authorize', json_decode($body, true), $this->sign($body))
            ->assertStatus(200)
            ->assertJson(['authorized' => false, 'reason' => 'room_closed']);
    }

    public function test_slug_and_id_mismatch_denies(): void
    {
        $alice = $this->makeUser('alice');
        $room = $this->makeRoom('legit', RoomVisibility::Public, $alice->id);

        $body = json_encode([
            'user_id' => $alice->id,
            'room_slug' => 'other-slug',
            'room_id' => $room->id,
        ]);
        $this->postJson('/internal/rooms/authorize', json_decode($body, true), $this->sign($body))
            ->assertStatus(200)
            ->assertJson(['authorized' => false, 'reason' => 'not_a_member']);
    }

    public function test_invalid_hmac_returns_401(): void
    {
        $alice = $this->makeUser('alice');
        $room = $this->makeRoom('hmac-fail', RoomVisibility::Public, $alice->id);

        $body = json_encode(['user_id' => $alice->id, 'room_slug' => $room->slug, 'room_id' => $room->id]);
        $headers = $this->sign($body);
        $headers['X-Arena-Signature'] = str_repeat('0', 64);

        $this->postJson('/internal/rooms/authorize', json_decode($body, true), $headers)
            ->assertStatus(401);
    }

    public function test_malformed_body_returns_400(): void
    {
        $body = json_encode(['user_id' => 'not-a-uuid', 'room_slug' => 'x', 'room_id' => 'nope']);
        $this->postJson('/internal/rooms/authorize', json_decode($body, true), $this->sign($body))
            ->assertStatus(400);
    }

    public function test_nonexistent_room_denies_as_not_a_member(): void
    {
        $alice = $this->makeUser('alice');
        $fakeRoomId = Uuid7::toString();

        $body = json_encode(['user_id' => $alice->id, 'room_slug' => 'ghost', 'room_id' => $fakeRoomId]);
        $this->postJson('/internal/rooms/authorize', json_decode($body, true), $this->sign($body))
            ->assertStatus(200)
            ->assertJson(['authorized' => false, 'reason' => 'not_a_member']);
    }
}
