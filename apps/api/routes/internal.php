<?php

declare(strict_types=1);

use App\Http\Controllers\Internal\ChatBatchController;
use Illuminate\Support\Facades\Route;

/*
 | Rutas internas: Node -> Laravel. Verificacion HMAC por request.
 | Rate limit duro para evitar flood incluso dentro de la red interna.
 */

Route::post('chat/batch', ChatBatchController::class)
    ->middleware('throttle:120,1');
