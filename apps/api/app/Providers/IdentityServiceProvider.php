<?php

declare(strict_types=1);

namespace App\Providers;

use App\Domain\Identity\Services\JwtIssuer;
use App\Domain\Identity\Services\JwtVerifier;
use App\Domain\Identity\Services\RefreshTokenService;
use Illuminate\Support\ServiceProvider;

final class IdentityServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(JwtIssuer::class, fn () => JwtIssuer::fromConfig());

        $this->app->singleton(JwtVerifier::class, fn () => JwtVerifier::fromConfig());

        $this->app->singleton(RefreshTokenService::class, fn () => new RefreshTokenService(
            ttlSeconds: (int) config('jwt.refresh_ttl', 2_592_000),
            concurrencyGraceSeconds: (int) config('jwt.refresh_concurrency_grace_seconds', 10),
        ));
    }
}
