<?php

declare(strict_types=1);

namespace Tests\Feature\Social;

use App\Domain\Social\Models\UserReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\SocialTestHelpers;
use Tests\TestCase;

final class ReportTest extends TestCase
{
    use RefreshDatabase;
    use SocialTestHelpers;

    public function test_create_report(): void
    {
        $alice = $this->makeUser('alice');
        $this->makeUser('bob');

        $this->actingAsUser($alice)
            ->postJson('/api/v1/reports', [
                'reported_username' => 'bob',
                'category' => 'harassment',
                'notes' => 'inappropriate chat',
            ])
            ->assertStatus(201)
            ->assertJsonPath('status', 'open');

        $this->assertDatabaseCount('user_reports', 1);
    }

    public function test_cannot_report_self(): void
    {
        $alice = $this->makeUser('alice');

        $this->actingAsUser($alice)
            ->postJson('/api/v1/reports', [
                'reported_username' => 'alice',
                'category' => 'spam',
            ])
            ->assertStatus(422);
    }

    public function test_invalid_category_rejected(): void
    {
        $alice = $this->makeUser('alice');
        $this->makeUser('bob');

        $this->actingAsUser($alice)
            ->postJson('/api/v1/reports', [
                'reported_username' => 'bob',
                'category' => 'invalid_category',
            ])
            ->assertStatus(422);
    }

    public function test_index_returns_only_my_reports(): void
    {
        $alice = $this->makeUser('alice');
        $bob = $this->makeUser('bob');
        $carol = $this->makeUser('carol');

        UserReport::create([
            'reporter_id' => $alice->id,
            'reported_id' => $bob->id,
            'category' => 'spam',
        ]);
        UserReport::create([
            'reporter_id' => $carol->id,
            'reported_id' => $bob->id,
            'category' => 'harassment',
        ]);

        $this->actingAsUser($alice)
            ->getJson('/api/v1/me/reports')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');
    }

    public function test_notes_length_enforced(): void
    {
        $alice = $this->makeUser('alice');
        $this->makeUser('bob');

        $this->actingAsUser($alice)
            ->postJson('/api/v1/reports', [
                'reported_username' => 'bob',
                'category' => 'spam',
                'notes' => str_repeat('x', 2001),
            ])
            ->assertStatus(422);
    }
}
