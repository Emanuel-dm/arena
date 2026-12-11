<?php

declare(strict_types=1);

namespace App\Providers;

use App\Domain\Identity\Models\User;
use App\Domain\Social\Observers\UserProfileObserver;
use App\Domain\Social\Services\PresenceReader;
use App\Domain\Social\Services\TicketService;
use Illuminate\Support\ServiceProvider;

final class SocialServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(TicketService::class, fn () => new TicketService(
            ttlSeconds: 60,
        ));

        $this->app->singleton(PresenceReader::class, fn () => new PresenceReader());
    }

    public function boot(): void
    {
        User::observe(UserProfileObserver::class);
    }
}
