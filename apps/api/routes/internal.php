<?php

declare(strict_types=1);

use App\Http\Controllers\Internal\BlocksLookupController;
use App\Http\Controllers\Internal\ChatBatchController;
use App\Http\Controllers\Internal\RoomLookupController;
use Illuminate\Support\Facades\Route;

/*
 | Rutas internas: Node -> Laravel. Verificacion HMAC por request.
 | Rate limit duro para evitar flood incluso dentro de la red interna.
 */

Route::post('chat/batch', ChatBatchController::class)
    ->middleware('throttle:120,1');

/*
 | Lookup de bloqueos para que Node cachee localmente por 60s y filtre
 | el fan-out del chat. Idempotente, rate-limit alto.
 */
Route::get('social/blocks/{user}', [BlocksLookupController::class, 'show'])
    ->whereUuid('user')
    ->middleware('throttle:600,1');

/*
 | Resolver slug de sala -> UUID (requerido para FK de chat_messages.room_id).
 | Node lo consulta una vez por RoomRoom.onCreate y cachea.
 */
Route::get('social/rooms/{slug}', [RoomLookupController::class, 'show'])
    ->middleware('throttle:600,1');
