<?php

declare(strict_types=1);

namespace App\Providers;

use App\Domain\Identity\Models\User;
use App\Domain\Social\Observers\UserProfileObserver;
use Illuminate\Support\ServiceProvider;

final class SocialServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        User::observe(UserProfileObserver::class);
    }
}
