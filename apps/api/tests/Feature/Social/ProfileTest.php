<?php

declare(strict_types=1);

namespace Tests\Feature\Social;

use App\Domain\Social\Models\PlayerProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\SocialTestHelpers;
use Tests\TestCase;

final class ProfileTest extends TestCase
{
    use RefreshDatabase;
    use SocialTestHelpers;

    public function test_register_creates_player_profile_automatically(): void
    {
        $this->postJson('/api/v1/auth/register', [
            'email' => 'auto@example.com',
            'username' => 'auto_user',
            'display_name' => 'Auto',
            'password' => 'correct-horse-battery-staple',
        ])->assertStatus(201);

        $this->assertSame(1, PlayerProfile::count());
        $this->assertNotEmpty(PlayerProfile::first()->avatar_seed);
    }

    public function test_public_profile_endpoint_returns_user_and_profile(): void
    {
        $u = $this->makeUser('viewme');
        // El profile ya fue creado por el observer; solo lo actualizamos.
        $u->profile()->update(['avatar_seed' => str_repeat('a', 16)]);

        $this->getJson('/api/v1/players/viewme')
            ->assertStatus(200)
            ->assertJsonPath('user.username', 'viewme')
            ->assertJsonPath('profile.avatar_seed', str_repeat('a', 16))
            ->assertJsonMissingPath('user.password_hash');
    }

    public function test_public_profile_404_for_unknown_user(): void
    {
        $this->getJson('/api/v1/players/ghost')->assertStatus(404);
    }

    public function test_update_me_profile_requires_jwt(): void
    {
        $this->patchJson('/api/v1/me/profile', ['bio' => 'hi'])->assertStatus(401);
    }

    public function test_update_me_profile_mutates_allowed_fields(): void
    {
        $u = $this->makeUser('edit_me');

        $this->actingAsUser($u)
            ->patchJson('/api/v1/me/profile', [
                'bio' => 'player serio',
                'banner_color' => '#ff00ff',
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.bio', 'player serio')
            ->assertJsonPath('data.banner_color', '#ff00ff');
    }

    public function test_update_me_rejects_invalid_banner_color(): void
    {
        $u = $this->makeUser('bad_color');

        $this->actingAsUser($u)
            ->patchJson('/api/v1/me/profile', ['banner_color' => 'red'])
            ->assertStatus(422);
    }
}
