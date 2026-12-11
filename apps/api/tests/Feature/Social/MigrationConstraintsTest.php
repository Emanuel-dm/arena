<?php

declare(strict_types=1);

namespace Tests\Feature\Social;

use App\Domain\Identity\Support\Uuid7;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\SocialTestHelpers;
use Tests\TestCase;

/**
 * Comprueba que las CHECK constraints de DB rechazan filas invalidas,
 * no solo las validaciones de aplicacion.
 */
final class MigrationConstraintsTest extends TestCase
{
    use RefreshDatabase;
    use SocialTestHelpers;

    public function test_friendships_requires_ordered_pair(): void
    {
        $a = $this->makeUser('a_user');
        $b = $this->makeUser('b_user');
        // Forzar al reves: user_a > user_b lexicograficamente
        [$lo, $hi] = strcmp($a->id, $b->id) < 0 ? [$a->id, $b->id] : [$b->id, $a->id];

        $this->expectExceptionMessageMatches('/friendships_ordered_pair_check/');
        DB::table('friendships')->insert([
            'id' => Uuid7::toString(),
            'user_a_id' => $hi,
            'user_b_id' => $lo,
            'requested_by' => $lo,
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_blocks_rejects_self_block(): void
    {
        $a = $this->makeUser('bbb');

        $this->expectExceptionMessageMatches('/blocks_not_self_check/');
        DB::table('blocks')->insert([
            'id' => Uuid7::toString(),
            'blocker_id' => $a->id,
            'blocked_id' => $a->id,
        ]);
    }

    public function test_rooms_rejects_invalid_slug(): void
    {
        $a = $this->makeUser('ownr');

        $this->expectExceptionMessageMatches('/rooms_slug_format_check/');
        DB::table('rooms')->insert([
            'id' => Uuid7::toString(),
            'owner_id' => $a->id,
            'name' => 'X',
            'slug' => 'BAD_SLUG',
            'visibility' => 'public',
            'capacity' => 5,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_rooms_rejects_capacity_out_of_range(): void
    {
        $a = $this->makeUser('ownr2');

        $this->expectExceptionMessageMatches('/rooms_capacity_check/');
        DB::table('rooms')->insert([
            'id' => Uuid7::toString(),
            'owner_id' => $a->id,
            'name' => 'X',
            'slug' => 'ok-slug',
            'visibility' => 'public',
            'capacity' => 999,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_invitations_rejects_room_kind_without_room_id(): void
    {
        $a = $this->makeUser('inv_a');
        $b = $this->makeUser('inv_b');

        $this->expectExceptionMessageMatches('/invitations_room_kind_check/');
        DB::table('invitations')->insert([
            'id' => Uuid7::toString(),
            'kind' => 'room',
            'sender_id' => $a->id,
            'recipient_id' => $b->id,
            'room_id' => null,
            'status' => 'pending',
            'expires_at' => now()->addDay(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_chat_messages_enforces_scope_shape(): void
    {
        $sender = $this->makeUser('chat_sender');

        $this->expectExceptionMessageMatches('/chat_messages_scope_shape_check/');
        DB::table('chat_messages')->insert([
            'id' => Uuid7::toString(),
            'scope' => 'direct',       // direct requiere recipient_id, no room_id
            'room_id' => null,
            'sender_id' => $sender->id,
            'recipient_id' => null,
            'body' => 'hi',
            'sent_at' => now(),
            'created_at' => now(),
        ]);
    }
}
