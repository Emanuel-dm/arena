<?php

declare(strict_types=1);

namespace Tests\Feature\Social;

use App\Domain\Social\Models\Block;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\SocialTestHelpers;
use Tests\TestCase;

final class BlockTest extends TestCase
{
    use RefreshDatabase;
    use SocialTestHelpers;

    public function test_block_creates_row(): void
    {
        $alice = $this->makeUser('alice');
        $this->makeUser('bob');

        $this->actingAsUser($alice)
            ->postJson('/api/v1/blocks', ['username' => 'bob', 'reason' => 'spam'])
            ->assertStatus(201);

        $this->assertDatabaseCount('blocks', 1);
    }

    public function test_block_is_idempotent(): void
    {
        $alice = $this->makeUser('alice');
        $this->makeUser('bob');

        $this->actingAsUser($alice)->postJson('/api/v1/blocks', ['username' => 'bob']);
        $this->actingAsUser($alice)->postJson('/api/v1/blocks', ['username' => 'bob']);

        $this->assertDatabaseCount('blocks', 1);
    }

    public function test_cannot_block_self(): void
    {
        $alice = $this->makeUser('alice');

        $this->actingAsUser($alice)
            ->postJson('/api/v1/blocks', ['username' => 'alice'])
            ->assertStatus(422);
    }

    public function test_cannot_delete_someone_else_block(): void
    {
        $alice = $this->makeUser('alice');
        $bob = $this->makeUser('bob');
        $this->makeUser('carol');

        $block = Block::create(['blocker_id' => $alice->id, 'blocked_id' => $bob->id]);

        $this->actingAsUser($bob)
            ->deleteJson("/api/v1/blocks/{$block->id}")
            ->assertStatus(403);
    }

    public function test_unblock_removes_row(): void
    {
        $alice = $this->makeUser('alice');
        $bob = $this->makeUser('bob');

        $block = Block::create(['blocker_id' => $alice->id, 'blocked_id' => $bob->id]);

        $this->actingAsUser($alice)
            ->deleteJson("/api/v1/blocks/{$block->id}")
            ->assertStatus(204);

        $this->assertDatabaseCount('blocks', 0);
    }

    public function test_index_returns_only_my_blocks(): void
    {
        $alice = $this->makeUser('alice');
        $bob = $this->makeUser('bob');
        $carol = $this->makeUser('carol');

        Block::create(['blocker_id' => $alice->id, 'blocked_id' => $bob->id]);
        Block::create(['blocker_id' => $carol->id, 'blocked_id' => $bob->id]);

        $this->actingAsUser($alice)
            ->getJson('/api/v1/me/blocks')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');
    }
}
