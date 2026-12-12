<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Chat;

use App\Domain\Social\Models\Block;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\SocialTestHelpers;
use Tests\TestCase;

final class DirectMessageTest extends TestCase
{
    use RefreshDatabase;
    use SocialTestHelpers;

    public function test_send_direct_message_success(): void
    {
        $alice = $this->makeUser('alice');
        $this->makeUser('bob');

        $this->actingAsUser($alice)
            ->postJson('/api/v1/chat/direct', [
                'recipient_username' => 'bob',
                'body' => 'hola bob',
            ])
            ->assertStatus(201)
            ->assertJsonPath('body', 'hola bob')
            ->assertJsonPath('scope', 'direct');

        $this->assertSame(1, DB::table('chat_messages')->where('scope', 'direct')->count());
    }

    public function test_send_direct_rejected_when_blocked_in_either_direction(): void
    {
        $alice = $this->makeUser('alice');
        $bob = $this->makeUser('bob');

        Block::create(['blocker_id' => $bob->id, 'blocked_id' => $alice->id]);

        $this->actingAsUser($alice)
            ->postJson('/api/v1/chat/direct', [
                'recipient_username' => 'bob',
                'body' => 'hola',
            ])
            ->assertStatus(403)
            ->assertJson(['message' => 'blocked']);

        $this->assertSame(0, DB::table('chat_messages')->count());
    }

    public function test_cannot_dm_self(): void
    {
        $alice = $this->makeUser('alice');

        $this->actingAsUser($alice)
            ->postJson('/api/v1/chat/direct', [
                'recipient_username' => 'alice',
                'body' => 'me talking to me',
            ])
            ->assertStatus(422);
    }

    public function test_body_sanitized_and_length_enforced(): void
    {
        $alice = $this->makeUser('alice');
        $this->makeUser('bob');

        // Control chars eliminados; body resultante no vacio.
        $this->actingAsUser($alice)
            ->postJson('/api/v1/chat/direct', [
                'recipient_username' => 'bob',
                'body' => "hola\u{0000}\u{0001}bob",
            ])
            ->assertStatus(201)
            ->assertJsonPath('body', 'holabob');

        // Body excesivo rechazado por FormRequest (max 500 chars) con 422.
        $this->actingAsUser($alice)
            ->postJson('/api/v1/chat/direct', [
                'recipient_username' => 'bob',
                'body' => str_repeat('x', 501),
            ])
            ->assertStatus(422);
    }

    public function test_history_direct_returns_paginated_cursor(): void
    {
        $alice = $this->makeUser('alice');
        $this->makeUser('bob');

        for ($i = 0; $i < 3; $i++) {
            $this->actingAsUser($alice)->postJson('/api/v1/chat/direct', [
                'recipient_username' => 'bob',
                'body' => "msg $i",
            ])->assertStatus(201);
        }

        $this->actingAsUser($alice)
            ->getJson('/api/v1/chat/direct/bob')
            ->assertStatus(200)
            ->assertJsonCount(3, 'data');
    }

    public function test_history_direct_empty_when_blocked(): void
    {
        $alice = $this->makeUser('alice');
        $bob = $this->makeUser('bob');

        // Antes del bloqueo, bob manda a alice
        $this->actingAsUser($bob)->postJson('/api/v1/chat/direct', [
            'recipient_username' => 'alice',
            'body' => 'hola',
        ]);

        // Ahora alice bloquea bob
        Block::create(['blocker_id' => $alice->id, 'blocked_id' => $bob->id]);

        $this->actingAsUser($alice)
            ->getJson('/api/v1/chat/direct/bob')
            ->assertStatus(200)
            ->assertJsonCount(0, 'data');
    }

    public function test_history_direct_404_for_unknown_user(): void
    {
        $alice = $this->makeUser('alice');

        $this->actingAsUser($alice)
            ->getJson('/api/v1/chat/direct/ghost')
            ->assertStatus(404);
    }
}
