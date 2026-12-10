<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\AuthController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API v1
|--------------------------------------------------------------------------
| Rate limits (por IP):
|   - register: 10/min
|   - login:    5/min
|   - refresh:  30/min
|
| Autenticacion: JWT RS256 via middleware `jwt` (alias en bootstrap/app.php).
*/

Route::prefix('v1')->group(function (): void {
    Route::prefix('auth')->group(function (): void {
        Route::post('register', [AuthController::class, 'register'])
            ->middleware('throttle:10,1');

        Route::post('login', [AuthController::class, 'login'])
            ->middleware('throttle:5,1');

        Route::post('refresh', [AuthController::class, 'refresh'])
            ->middleware('throttle:30,1');

        Route::post('logout', [AuthController::class, 'logout']);

        Route::post('logout-all', [AuthController::class, 'logoutAll'])
            ->middleware('jwt');
    });

    Route::get('me', [AuthController::class, 'me'])
        ->middleware('jwt');
});
