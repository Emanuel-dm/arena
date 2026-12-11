<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\JwtIssuer;
use Illuminate\Support\Facades\Hash;

trait SocialTestHelpers
{
    protected function makeUser(string $username, array $overrides = []): User
    {
        return User::create(array_merge([
            'email' => $username . '@example.com',
            'username' => $username,
            'display_name' => ucfirst($username),
            'password_hash' => Hash::make('secret-pw-12chars'),
        ], $overrides));
    }

    protected function bearerFor(User $user, array $scopes = ['player:read']): string
    {
        $r = JwtIssuer::fromConfig()->issueAccessToken($user, $scopes);

        return 'Bearer ' . $r['token'];
    }

    protected function actingAsUser(User $user, array $scopes = ['player:read']): self
    {
        return $this->withHeader('Authorization', $this->bearerFor($user, $scopes));
    }
}
