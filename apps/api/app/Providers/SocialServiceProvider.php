<?php

declare(strict_types=1);

namespace App\Providers;

use App\Domain\Chat\Services\ChatBatchPersister;
use App\Domain\Chat\Services\HmacVerifier;
use App\Domain\Chat\Services\MentionsResolver;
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

        $this->app->singleton(HmacVerifier::class, fn () => HmacVerifier::fromConfig());
        $this->app->singleton(MentionsResolver::class, fn () => new MentionsResolver());
        $this->app->singleton(
            ChatBatchPersister::class,
            fn ($app) => new ChatBatchPersister($app->make(MentionsResolver::class)),
        );
    }

    public function boot(): void
    {
        User::observe(UserProfileObserver::class);
    }
}
