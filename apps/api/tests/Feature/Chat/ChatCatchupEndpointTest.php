<?php

declare(strict_types=1);

namespace Tests\Feature\Chat;

use App\Domain\Chat\Services\HmacVerifier;
use App\Domain\Identity\Enums\UserStatus;
use App\Domain\Identity\Support\Uuid7;
use App\Domain\Social\Enums\RoomVisibility;
use App\Domain\Social\Models\Block;
use App\Domain\Social\Models\Room;
use App\Domain\Social\Models\RoomMembership;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\HttpFoundation\Request;
use Tests\Support\SocialTestHelpers;
use Tests\TestCase;

/**
 * SW-05.3 §A: catchup HMAC. Cursor compuesto (created_at, id).
 * Cubre los 3 scopes, has_more con LIMIT 51, aislamiento por membership,
 * bloqueo mutuo (direct) y filtrado de bloqueos en lobby.
 */
final class ChatCatchupEndpointTest extends TestCase
{
    use RefreshDatabase;
    use SocialTestHelpers;

    private const KID = 'sw053-cc';

    private string $secret;

    /** @var list<string> */
    private array $usedNonces = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->secret = bin2hex(random_bytes(32));
        $path = storage_path('framework/testing-hmac-sw053-cc.key');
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
        $redis = Redis::connection('arena');
        foreach ($this->usedNonces as $nonce) {
            $redis->del(HmacVerifier::nonceKey(self::KID, $nonce));
        }
        $this->usedNonces = [];
        parent::tearDown();
    }

    private function sign(string $pathWithQuery, ?int $tsOverride = null, ?string $nonce = null): array
    {
        $ts = (string) ($tsOverride ?? Carbon::now('UTC')->timestamp);
        $nonce ??= bin2hex(random_bytes(16));
        $this->usedNonces[] = $nonce;
        // Symfony normaliza getQueryString() (sort alfabético por key). Replicamos.
        [$p, $q] = array_pad(explode('?', $pathWithQuery, 2), 2, '');
        $normalizedQs = Request::normalizeQueryString($q);
        $canonicalPath = $normalizedQs === '' ? $p : $p.'?'.$normalizedQs;
        $canonical = "GET\n{$canonicalPath}\n{$ts}\n{$nonce}\n".hash('sha256', '');
        $sig = hash_hmac('sha256', $canonical, $this->secret);

        return [
            'X-Arena-Kid' => self::KID,
            'X-Arena-Timestamp' => $ts,
            'X-Arena-Nonce' => $nonce,
            'X-Arena-Signature' => $sig,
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

    private function insertMsg(array $fields): void
    {
        $now = CarbonImmutable::now('UTC');
        DB::table('chat_messages')->insert(array_merge([
            'id' => Uuid7::toString(),
            'body' => 'hi',
            'sent_at' => $now->toDateTimeString('microsecond'),
            'created_at' => $now->toDateTimeString('microsecond'),
        ], $fields));
    }

    public function test_lobby_catchup_returns_messages_in_order(): void
    {
        $alice = $this->makeUser('alice');
        $bob = $this->makeUser('bob');

        $start = CarbonImmutable::parse('2026-12-18 10:00:00', 'UTC');
        for ($i = 0; $i < 5; $i++) {
            $ts = $start->addSeconds($i);
            $this->insertMsg([
                'scope' => 'lobby',
                'sender_id' => $alice->id,
                'body' => "msg-$i",
                'sent_at' => $ts->toDateTimeString('microsecond'),
                'created_at' => $ts->toDateTimeString('microsecond'),
            ]);
        }

        $zeroUuid = '00000000-0000-0000-0000-000000000000';
        $query = http_build_query([
            'scope' => 'lobby',
            'user_id' => $bob->id,
            'since_created_at' => '2026-01-01T00:00:00+00:00',
            'since_id' => $zeroUuid,
        ]);
        $path = "/internal/chat/catchup?{$query}";

        $res = $this->get($path, $this->sign($path))
            ->assertStatus(200);
        $data = $res->json();

        $this->assertCount(5, $data['messages']);
        $this->assertFalse($data['has_more']);
        $this->assertNull($data['next_cursor']);
        $this->assertSame('msg-0', $data['messages'][0]['body']);
        $this->assertSame('msg-4', $data['messages'][4]['body']);
    }

    public function test_room_catchup_denies_non_member_as_empty(): void
    {
        $alice = $this->makeUser('alice');
        $bob = $this->makeUser('bob');
        $room = $this->makeRoom('secret', RoomVisibility::Private, $alice->id);

        $this->insertMsg([
            'scope' => 'room',
            'room_id' => $room->id,
            'sender_id' => $alice->id,
            'body' => 'secret',
        ]);

        $zeroUuid = '00000000-0000-0000-0000-000000000000';
        $query = http_build_query([
            'scope' => 'room',
            'user_id' => $bob->id,
            'room_id' => $room->id,
            'since_created_at' => '2026-01-01T00:00:00+00:00',
            'since_id' => $zeroUuid,
        ]);
        $path = "/internal/chat/catchup?{$query}";

        $res = $this->get($path, $this->sign($path))
            ->assertStatus(200);
        $this->assertSame([], $res->json('messages'));
        $this->assertFalse($res->json('has_more'));
    }

    public function test_room_catchup_returns_messages_for_member(): void
    {
        $alice = $this->makeUser('alice');
        $bob = $this->makeUser('bob');
        $room = $this->makeRoom('vip3', RoomVisibility::Private, $alice->id);
        RoomMembership::create(['room_id' => $room->id, 'user_id' => $bob->id]);

        $this->insertMsg([
            'scope' => 'room',
            'room_id' => $room->id,
            'sender_id' => $alice->id,
            'body' => 'hello',
        ]);

        $zeroUuid = '00000000-0000-0000-0000-000000000000';
        $query = http_build_query([
            'scope' => 'room',
            'user_id' => $bob->id,
            'room_id' => $room->id,
            'since_created_at' => '2026-01-01T00:00:00+00:00',
            'since_id' => $zeroUuid,
        ]);
        $path = "/internal/chat/catchup?{$query}";

        $res = $this->get($path, $this->sign($path))->assertStatus(200);
        $this->assertCount(1, $res->json('messages'));
        $this->assertSame('hello', $res->json('messages.0.body'));
    }

    public function test_has_more_and_next_cursor_when_51_pending(): void
    {
        $alice = $this->makeUser('alice');
        $start = CarbonImmutable::parse('2026-12-18 10:00:00', 'UTC');
        for ($i = 0; $i < 60; $i++) {
            $ts = $start->addMilliseconds($i);
            $this->insertMsg([
                'scope' => 'lobby',
                'sender_id' => $alice->id,
                'body' => sprintf('m%02d', $i),
                'sent_at' => $ts->toDateTimeString('microsecond'),
                'created_at' => $ts->toDateTimeString('microsecond'),
            ]);
        }

        $zeroUuid = '00000000-0000-0000-0000-000000000000';
        $query = http_build_query([
            'scope' => 'lobby',
            'user_id' => $alice->id,
            'since_created_at' => '2026-01-01T00:00:00+00:00',
            'since_id' => $zeroUuid,
        ]);
        $path = "/internal/chat/catchup?{$query}";

        $res = $this->get($path, $this->sign($path))->assertStatus(200);
        $this->assertCount(50, $res->json('messages'));
        $this->assertTrue($res->json('has_more'));
        $this->assertNotNull($res->json('next_cursor'));
        $this->assertNotNull($res->json('next_cursor.created_at'));
        $this->assertNotNull($res->json('next_cursor.id'));
    }

    public function test_direct_catchup_hidden_when_mutual_block_exists(): void
    {
        $alice = $this->makeUser('alice');
        $bob = $this->makeUser('bob');
        $this->insertMsg([
            'scope' => 'direct',
            'sender_id' => $alice->id,
            'recipient_id' => $bob->id,
            'body' => 'dm',
        ]);
        Block::create(['blocker_id' => $bob->id, 'blocked_id' => $alice->id]);

        $zeroUuid = '00000000-0000-0000-0000-000000000000';
        $query = http_build_query([
            'scope' => 'direct',
            'user_id' => $alice->id,
            'peer_id' => $bob->id,
            'since_created_at' => '2026-01-01T00:00:00+00:00',
            'since_id' => $zeroUuid,
        ]);
        $path = "/internal/chat/catchup?{$query}";

        $res = $this->get($path, $this->sign($path))->assertStatus(200);
        $this->assertSame([], $res->json('messages'));
    }

    public function test_lobby_filters_blocked_senders(): void
    {
        $alice = $this->makeUser('alice');
        $bob = $this->makeUser('bob');
        $this->insertMsg([
            'scope' => 'lobby',
            'sender_id' => $bob->id,
            'body' => 'from-bob',
        ]);
        $this->insertMsg([
            'scope' => 'lobby',
            'sender_id' => $alice->id,
            'body' => 'from-alice',
        ]);
        Block::create(['blocker_id' => $alice->id, 'blocked_id' => $bob->id]);

        $zeroUuid = '00000000-0000-0000-0000-000000000000';
        $query = http_build_query([
            'scope' => 'lobby',
            'user_id' => $alice->id,
            'since_created_at' => '2026-01-01T00:00:00+00:00',
            'since_id' => $zeroUuid,
        ]);
        $path = "/internal/chat/catchup?{$query}";

        $res = $this->get($path, $this->sign($path))->assertStatus(200);
        $bodies = array_column($res->json('messages'), 'body');
        $this->assertNotContains('from-bob', $bodies);
        $this->assertContains('from-alice', $bodies);
    }

    public function test_invalid_hmac_returns_401(): void
    {
        $alice = $this->makeUser('alice');
        $zeroUuid = '00000000-0000-0000-0000-000000000000';
        $query = http_build_query([
            'scope' => 'lobby',
            'user_id' => $alice->id,
            'since_created_at' => '2026-01-01T00:00:00+00:00',
            'since_id' => $zeroUuid,
        ]);
        $path = "/internal/chat/catchup?{$query}";

        $headers = $this->sign($path);
        $headers['X-Arena-Signature'] = str_repeat('0', 64);

        $this->get($path, $headers)->assertStatus(401);
    }

    public function test_cursor_skips_already_seen_messages(): void
    {
        $alice = $this->makeUser('alice');
        $start = CarbonImmutable::parse('2026-12-18 10:00:00', 'UTC');
        $ids = [];
        for ($i = 0; $i < 5; $i++) {
            $id = Uuid7::toString();
            $ts = $start->addSeconds($i);
            DB::table('chat_messages')->insert([
                'id' => $id,
                'scope' => 'lobby',
                'sender_id' => $alice->id,
                'body' => "m$i",
                'sent_at' => $ts->toDateTimeString('microsecond'),
                'created_at' => $ts->toDateTimeString('microsecond'),
            ]);
            $ids[] = ['id' => $id, 'ts' => $ts];
        }

        // Cursor en el msg #2 -> esperamos solo m3 y m4.
        $cursor = $ids[2];
        $query = http_build_query([
            'scope' => 'lobby',
            'user_id' => $alice->id,
            'since_created_at' => $cursor['ts']->toIso8601String(),
            'since_id' => $cursor['id'],
        ]);
        $path = "/internal/chat/catchup?{$query}";

        $res = $this->get($path, $this->sign($path))->assertStatus(200);
        $bodies = array_column($res->json('messages'), 'body');
        $this->assertSame(['m3', 'm4'], $bodies);
    }

    /* ─────────── Identity state: fail-closed ─────────── */

    private function catchupLobbyPath(string $userId): string
    {
        $query = http_build_query([
            'scope' => 'lobby',
            'user_id' => $userId,
            'since_created_at' => '2026-01-01T00:00:00+00:00',
            'since_id' => '00000000-0000-0000-0000-000000000000',
        ]);

        return "/internal/chat/catchup?{$query}";
    }

    public function test_nonexistent_user_returns_empty(): void
    {
        $alice = $this->makeUser('alice');
        $this->insertMsg(['scope' => 'lobby', 'sender_id' => $alice->id, 'body' => 'hi']);

        $path = $this->catchupLobbyPath(Uuid7::toString());
        $res = $this->get($path, $this->sign($path))->assertStatus(200);
        $this->assertSame([], $res->json('messages'));
    }

    public function test_banned_user_returns_empty(): void
    {
        $alice = $this->makeUser('alice');
        $bob = $this->makeUser('bob', ['status' => UserStatus::Banned]);
        $this->insertMsg(['scope' => 'lobby', 'sender_id' => $alice->id, 'body' => 'hi']);

        $path = $this->catchupLobbyPath($bob->id);
        $res = $this->get($path, $this->sign($path))->assertStatus(200);
        $this->assertSame([], $res->json('messages'));
    }

    public function test_suspended_user_returns_empty(): void
    {
        $alice = $this->makeUser('alice');
        $bob = $this->makeUser('bob', ['status' => UserStatus::Suspended]);
        $this->insertMsg(['scope' => 'lobby', 'sender_id' => $alice->id, 'body' => 'hi']);

        $path = $this->catchupLobbyPath($bob->id);
        $res = $this->get($path, $this->sign($path))->assertStatus(200);
        $this->assertSame([], $res->json('messages'));
    }

    public function test_soft_deleted_user_returns_empty(): void
    {
        $alice = $this->makeUser('alice');
        $bob = $this->makeUser('bob');
        $bob->delete();
        $this->insertMsg(['scope' => 'lobby', 'sender_id' => $alice->id, 'body' => 'hi']);

        $path = $this->catchupLobbyPath($bob->id);
        $res = $this->get($path, $this->sign($path))->assertStatus(200);
        $this->assertSame([], $res->json('messages'));
    }

    /* ─────────── Bloqueos filtrados en SQL antes de LIMIT ─────────── */

    public function test_blocks_filter_in_sql_before_limit_lobby(): void
    {
        $alice = $this->makeUser('alice');
        $bob = $this->makeUser('bob');
        Block::create(['blocker_id' => $alice->id, 'blocked_id' => $bob->id]);

        // 60 mensajes ALTERNANDO autores. Sin filtro: 60 (más que 50).
        // Con filtro SQL: debe quedar solo lo de alice (30), que cabe en LIMIT 50.
        $start = CarbonImmutable::parse('2026-12-18 10:00:00', 'UTC');
        for ($i = 0; $i < 60; $i++) {
            $ts = $start->addMilliseconds($i);
            $sender = $i % 2 === 0 ? $alice->id : $bob->id;
            $this->insertMsg([
                'scope' => 'lobby',
                'sender_id' => $sender,
                'body' => ($sender === $alice->id ? 'a' : 'b').sprintf('%02d', $i),
                'sent_at' => $ts->toDateTimeString('microsecond'),
                'created_at' => $ts->toDateTimeString('microsecond'),
            ]);
        }

        $path = $this->catchupLobbyPath($alice->id);
        $res = $this->get($path, $this->sign($path))->assertStatus(200);

        $bodies = array_column($res->json('messages'), 'body');
        $this->assertCount(30, $bodies);
        foreach ($bodies as $b) {
            $this->assertStringStartsWith('a', $b, 'Ningún mensaje de bob debe aparecer');
        }
        $this->assertFalse($res->json('has_more'), 'Sólo 30 visibles, no debe haber más');
    }

    public function test_has_more_counts_only_visible_messages(): void
    {
        $alice = $this->makeUser('alice');
        $bob = $this->makeUser('bob');
        Block::create(['blocker_id' => $alice->id, 'blocked_id' => $bob->id]);

        // 51 alice + 60 bob intercalados. Visibles = 51 → has_more=true, devolver 50.
        $start = CarbonImmutable::parse('2026-12-18 10:00:00', 'UTC');
        // Primero 60 de bob (bloqueados)
        for ($i = 0; $i < 60; $i++) {
            $ts = $start->addMilliseconds($i);
            $this->insertMsg([
                'scope' => 'lobby',
                'sender_id' => $bob->id,
                'body' => 'b'.sprintf('%02d', $i),
                'sent_at' => $ts->toDateTimeString('microsecond'),
                'created_at' => $ts->toDateTimeString('microsecond'),
            ]);
        }
        // Luego 51 de alice (visibles)
        for ($i = 0; $i < 51; $i++) {
            $ts = $start->addSeconds(1)->addMilliseconds($i);
            $this->insertMsg([
                'scope' => 'lobby',
                'sender_id' => $alice->id,
                'body' => 'a'.sprintf('%02d', $i),
                'sent_at' => $ts->toDateTimeString('microsecond'),
                'created_at' => $ts->toDateTimeString('microsecond'),
            ]);
        }

        $path = $this->catchupLobbyPath($alice->id);
        $res = $this->get($path, $this->sign($path))->assertStatus(200);

        $this->assertCount(50, $res->json('messages'));
        $this->assertTrue($res->json('has_more'));
        foreach ($res->json('messages') as $m) {
            $this->assertStringStartsWith('a', $m['body'], 'Ningún bob');
        }
    }

    public function test_second_page_resumes_without_duplicates_or_gaps(): void
    {
        $alice = $this->makeUser('alice');
        $bob = $this->makeUser('bob');
        Block::create(['blocker_id' => $alice->id, 'blocked_id' => $bob->id]);

        // 50 bob + 60 alice (todos despues de los bob). Alice visibles = 60.
        $start = CarbonImmutable::parse('2026-12-18 10:00:00', 'UTC');
        for ($i = 0; $i < 50; $i++) {
            $ts = $start->addMilliseconds($i);
            $this->insertMsg([
                'scope' => 'lobby',
                'sender_id' => $bob->id,
                'body' => 'b'.sprintf('%02d', $i),
                'sent_at' => $ts->toDateTimeString('microsecond'),
                'created_at' => $ts->toDateTimeString('microsecond'),
            ]);
        }
        for ($i = 0; $i < 60; $i++) {
            $ts = $start->addSeconds(10)->addMilliseconds($i);
            $this->insertMsg([
                'scope' => 'lobby',
                'sender_id' => $alice->id,
                'body' => 'a'.sprintf('%02d', $i),
                'sent_at' => $ts->toDateTimeString('microsecond'),
                'created_at' => $ts->toDateTimeString('microsecond'),
            ]);
        }

        $path = $this->catchupLobbyPath($alice->id);
        $res1 = $this->get($path, $this->sign($path))->assertStatus(200);
        $this->assertCount(50, $res1->json('messages'));
        $this->assertTrue($res1->json('has_more'));
        $cursor = $res1->json('next_cursor');
        $this->assertNotNull($cursor);
        $bodies1 = array_column($res1->json('messages'), 'body');

        $query2 = http_build_query([
            'scope' => 'lobby',
            'user_id' => $alice->id,
            'since_created_at' => $cursor['created_at'],
            'since_id' => $cursor['id'],
        ]);
        $path2 = "/internal/chat/catchup?{$query2}";
        $res2 = $this->get($path2, $this->sign($path2))->assertStatus(200);
        $bodies2 = array_column($res2->json('messages'), 'body');

        $this->assertCount(10, $bodies2, 'Pagina 2 debe tener los 10 restantes');
        $this->assertFalse($res2->json('has_more'));

        // No duplicados entre páginas.
        $this->assertSame([], array_intersect($bodies1, $bodies2));
        // No gaps: la unión en orden debe ser a00..a59.
        $joined = array_merge($bodies1, $bodies2);
        $expected = array_map(fn ($i) => 'a'.sprintf('%02d', $i), range(0, 59));
        $this->assertSame($expected, $joined);
    }

    public function test_room_scope_filters_blocked_senders_in_sql(): void
    {
        $alice = $this->makeUser('alice');
        $bob = $this->makeUser('bob');
        $room = Room::create([
            'owner_id' => $alice->id,
            'name' => 'r',
            'slug' => 'room-blk',
            'visibility' => RoomVisibility::Public->value,
            'capacity' => 20,
        ]);
        Block::create(['blocker_id' => $alice->id, 'blocked_id' => $bob->id]);

        $this->insertMsg(['scope' => 'room', 'room_id' => $room->id, 'sender_id' => $alice->id, 'body' => 'from-a']);
        $this->insertMsg(['scope' => 'room', 'room_id' => $room->id, 'sender_id' => $bob->id, 'body' => 'from-b']);

        $query = http_build_query([
            'scope' => 'room',
            'user_id' => $alice->id,
            'room_id' => $room->id,
            'since_created_at' => '2026-01-01T00:00:00+00:00',
            'since_id' => '00000000-0000-0000-0000-000000000000',
        ]);
        $path = "/internal/chat/catchup?{$query}";
        $res = $this->get($path, $this->sign($path))->assertStatus(200);
        $bodies = array_column($res->json('messages'), 'body');
        $this->assertSame(['from-a'], $bodies);
    }
}
