<?php

declare(strict_types=1);

namespace Tests\Feature\Chat;

use App\Domain\Chat\Services\RetentionPurger;
use App\Domain\Identity\Support\Uuid7;
use App\Domain\Social\Enums\RoomRole;
use App\Domain\Social\Enums\RoomVisibility;
use App\Domain\Social\Models\Room;
use App\Domain\Social\Models\RoomMembership;
use App\Domain\Social\Models\UserReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\SocialTestHelpers;
use Tests\TestCase;

final class RetentionPurgerTest extends TestCase
{
    use RefreshDatabase;
    use SocialTestHelpers;

    private function insertMessage(array $overrides = []): string
    {
        $defaults = [
            'id' => Uuid7::toString(),
            'scope' => 'lobby',
            'room_id' => null,
            'sender_id' => $overrides['sender_id'] ?? null,
            'recipient_id' => null,
            'body' => 'hola',
            'sent_at' => Carbon::now('UTC'),
            'created_at' => Carbon::now('UTC'),
        ];
        $row = array_merge($defaults, $overrides);
        if (! array_key_exists('retention_hold_until', $row)) {
            $row['retention_hold_until'] = null;
        }
        DB::table('chat_messages')->insert($row);

        return $row['id'];
    }

    public function test_prune_lobby_removes_old_messages(): void
    {
        $alice = $this->makeUser('alice');
        $old = $this->insertMessage([
            'sender_id' => $alice->id,
            'sent_at' => Carbon::now('UTC')->subHours(25),
        ]);
        $fresh = $this->insertMessage(['sender_id' => $alice->id]);

        $purger = new RetentionPurger();
        $deleted = $purger->purgeLobby(86_400);

        $this->assertSame(1, $deleted);
        $this->assertNull(DB::table('chat_messages')->find($old));
        $this->assertNotNull(DB::table('chat_messages')->find($fresh));
    }

    public function test_hold_future_prevents_purge(): void
    {
        $alice = $this->makeUser('alice');
        $held = $this->insertMessage([
            'sender_id' => $alice->id,
            'sent_at' => Carbon::now('UTC')->subYear(),
            'retention_hold_until' => Carbon::now('UTC')->addDays(7),
        ]);

        $deleted = (new RetentionPurger())->purgeLobby(86_400);
        $this->assertSame(0, $deleted);
        $this->assertNotNull(DB::table('chat_messages')->find($held));
    }

    public function test_open_report_blocks_purge_even_without_hold(): void
    {
        $alice = $this->makeUser('alice');
        $bob = $this->makeUser('bob');
        $messageId = $this->insertMessage([
            'sender_id' => $bob->id,
            'sent_at' => Carbon::now('UTC')->subYear(),
            'retention_hold_until' => Carbon::now('UTC')->subDay(), // hold expirado
        ]);
        UserReport::create([
            'reporter_id' => $alice->id,
            'reported_id' => $bob->id,
            'category' => 'harassment',
            'evidence_message_id' => $messageId,
            'status' => 'open',
        ]);

        $deleted = (new RetentionPurger())->purgeLobby(86_400);
        $this->assertSame(0, $deleted);
        $this->assertNotNull(DB::table('chat_messages')->find($messageId));
    }

    public function test_purge_direct_scope(): void
    {
        $alice = $this->makeUser('alice');
        $bob = $this->makeUser('bob');
        $old = $this->insertMessage([
            'scope' => 'direct',
            'sender_id' => $alice->id,
            'recipient_id' => $bob->id,
            'sent_at' => Carbon::now('UTC')->subDays(31),
        ]);
        $fresh = $this->insertMessage([
            'scope' => 'direct',
            'sender_id' => $alice->id,
            'recipient_id' => $bob->id,
        ]);

        $deleted = (new RetentionPurger())->purgeDirect(2_592_000);
        $this->assertSame(1, $deleted);
        $this->assertNull(DB::table('chat_messages')->find($old));
        $this->assertNotNull(DB::table('chat_messages')->find($fresh));
    }

    public function test_room_force_delete_blocked_by_open_report(): void
    {
        $alice = $this->makeUser('alice');
        $bob = $this->makeUser('bob');

        $room = Room::create([
            'owner_id' => $alice->id,
            'name' => 'Priv',
            'slug' => 'priv-rrr',
            'visibility' => RoomVisibility::Public,
            'capacity' => 5,
        ]);
        RoomMembership::create(['room_id' => $room->id, 'user_id' => $alice->id, 'role' => RoomRole::Owner]);
        $room->delete(); // soft delete
        DB::table('rooms')->where('id', $room->id)->update(['deleted_at' => Carbon::now('UTC')->subDays(10)]);

        $msgId = $this->insertMessage([
            'scope' => 'room',
            'room_id' => $room->id,
            'sender_id' => $bob->id,
        ]);
        UserReport::create([
            'reporter_id' => $alice->id,
            'reported_id' => $bob->id,
            'category' => 'other',
            'evidence_message_id' => $msgId,
            'status' => 'open',
        ]);

        $res = (new RetentionPurger())->purgeExpiredRooms(604_800);
        $this->assertSame(0, $res['rooms_force_deleted']);
        $this->assertSame(1, $res['rooms_blocked']);
        $this->assertSame(0, $res['messages_deleted']);
        $this->assertNotNull(DB::table('rooms')->find($room->id));
    }

    public function test_room_force_delete_runs_when_grace_passed_and_no_reports(): void
    {
        $alice = $this->makeUser('alice');
        $room = Room::create([
            'owner_id' => $alice->id,
            'name' => 'Expired',
            'slug' => 'exp-rrr',
            'visibility' => RoomVisibility::Public,
            'capacity' => 5,
        ]);
        RoomMembership::create(['room_id' => $room->id, 'user_id' => $alice->id, 'role' => RoomRole::Owner]);
        $room->delete();
        DB::table('rooms')->where('id', $room->id)->update(['deleted_at' => Carbon::now('UTC')->subDays(10)]);

        $this->insertMessage([
            'scope' => 'room',
            'room_id' => $room->id,
            'sender_id' => $alice->id,
        ]);
        $this->insertMessage([
            'scope' => 'room',
            'room_id' => $room->id,
            'sender_id' => $alice->id,
        ]);

        $res = (new RetentionPurger())->purgeExpiredRooms(604_800);
        $this->assertSame(1, $res['rooms_force_deleted']);
        $this->assertSame(2, $res['messages_deleted']);
        $this->assertNull(DB::table('rooms')->find($room->id));
    }

    public function test_prune_uses_utc_regardless_of_runtime_timezone(): void
    {
        date_default_timezone_set('America/Bogota');
        try {
            $alice = $this->makeUser('alice');
            // 2 horas atras -> UTC fuera de ventana de 1h.
            $old = $this->insertMessage([
                'sender_id' => $alice->id,
                'sent_at' => Carbon::now('UTC')->subHours(2),
            ]);
            $deleted = (new RetentionPurger())->purgeLobby(3600);
            $this->assertSame(1, $deleted);
            $this->assertNull(DB::table('chat_messages')->find($old));
        } finally {
            date_default_timezone_set('UTC');
        }
    }
}
