<?php

declare(strict_types=1);

namespace Tests\Feature\Social;

use App\Domain\Chat\Services\HmacVerifier;
use App\Domain\Identity\Enums\UserStatus;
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

    private const KID = 'sw053-ra';

    private string $secret;

    /** @var list<string> */
    private array $usedNonces = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->secret = bin2hex(random_bytes(32));
        $path = storage_path('framework/testing-hmac-sw053-ra.key');
        file_put_contents($path, $this->secret);
        chmod($path, 0600);
        config([
            'arena.hmac.active_kid' => self::KID,
            'arena.hmac.keys' => [self::KID => $path],
        ]);
        $this->app->forgetInstance(HmacVerifier::class);
    }

    protected function tearDown(): void
    {
        // Scoped cleanup: sólo los nonces generados por este test.
        $redis = Redis::connection('arena');
        foreach ($this->usedNonces as $nonce) {
            $redis->del(HmacVerifier::nonceKey(self::KID, $nonce));
        }
        $this->usedNonces = [];
        parent::tearDown();
    }

    private function sign(string $body, ?int $tsOverride = null, ?string $nonce = null): array
    {
        $ts = (string) ($tsOverride ?? Carbon::now('UTC')->timestamp);
        $nonce ??= bin2hex(random_bytes(16));
        $this->usedNonces[] = $nonce;
        $canonical = "POST\n/internal/rooms/authorize\n{$ts}\n{$nonce}\n".hash('sha256', $body);
        $sig = hash_hmac('sha256', $canonical, $this->secret);

        return [
            'X-Arena-Kid' => self::KID,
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

    public function test_nonexistent_user_denies_even_for_public_room(): void
    {
        $alice = $this->makeUser('alice');
        $room = $this->makeRoom('public-1', RoomVisibility::Public, $alice->id);
        $fakeUserId = Uuid7::toString();

        $body = json_encode(['user_id' => $fakeUserId, 'room_slug' => $room->slug, 'room_id' => $room->id]);
        $this->postJson('/internal/rooms/authorize', json_decode($body, true), $this->sign($body))
            ->assertStatus(200)
            ->assertJson(['authorized' => false, 'reason' => 'not_a_member']);
    }

    public function test_banned_user_denied_for_public_room(): void
    {
        $alice = $this->makeUser('alice');
        $bob = $this->makeUser('bob', ['status' => UserStatus::Banned]);
        $room = $this->makeRoom('public-2', RoomVisibility::Public, $alice->id);

        $body = json_encode(['user_id' => $bob->id, 'room_slug' => $room->slug, 'room_id' => $room->id]);
        $this->postJson('/internal/rooms/authorize', json_decode($body, true), $this->sign($body))
            ->assertStatus(200)
            ->assertJson(['authorized' => false, 'reason' => 'banned']);
    }

    public function test_suspended_user_denied_for_private_room_member(): void
    {
        $alice = $this->makeUser('alice');
        $bob = $this->makeUser('bob', ['status' => UserStatus::Suspended]);
        $room = $this->makeRoom('vip-s', RoomVisibility::Private, $alice->id);
        RoomMembership::create(['room_id' => $room->id, 'user_id' => $bob->id]);

        $body = json_encode(['user_id' => $bob->id, 'room_slug' => $room->slug, 'room_id' => $room->id]);
        $this->postJson('/internal/rooms/authorize', json_decode($body, true), $this->sign($body))
            ->assertStatus(200)
            ->assertJson(['authorized' => false, 'reason' => 'suspended']);
    }

    public function test_soft_deleted_user_denied(): void
    {
        $alice = $this->makeUser('alice');
        $bob = $this->makeUser('bob');
        $bob->delete(); // soft-delete vía SoftDeletes trait
        $room = $this->makeRoom('public-3', RoomVisibility::Public, $alice->id);

        $body = json_encode(['user_id' => $bob->id, 'room_slug' => $room->slug, 'room_id' => $room->id]);
        $this->postJson('/internal/rooms/authorize', json_decode($body, true), $this->sign($body))
            ->assertStatus(200)
            ->assertJson(['authorized' => false, 'reason' => 'not_a_member']);
    }
}
