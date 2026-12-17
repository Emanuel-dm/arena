<?php

declare(strict_types=1);

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
 | Workers de retencion (SW-04.1 §B.3). Programados en UTC (app.timezone=UTC).
 | Idempotentes y interrumpibles — el withoutOverlapping evita solapes si una
 | corrida se alarga mas que el intervalo.
 */
Schedule::command('chat:prune-lobby')
    ->hourly()
    ->withoutOverlapping()
    ->runInBackground();

Schedule::command('chat:prune-direct')
    ->everySixHours()
    ->withoutOverlapping()
    ->runInBackground();

Schedule::command('rooms:purge-expired')
    ->daily()
    ->withoutOverlapping()
    ->runInBackground();
