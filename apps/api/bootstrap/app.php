<?php

use App\Http\Middleware\AuthenticateJwt;
use App\Http\Middleware\EnforceInternalOrigin;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        apiPrefix: 'api',
        then: function () {
            // Rutas internas (Node -> Laravel). Nginx filtra el prefijo del
            // trafico publico (SW-04.1 §8); EnforceInternalOrigin es la
            // segunda capa defensiva.
            \Illuminate\Support\Facades\Route::middleware(['internal'])
                ->prefix('internal')
                ->group(__DIR__.'/../routes/internal.php');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'jwt' => AuthenticateJwt::class,
            'internal' => EnforceInternalOrigin::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
