<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\Social\BlockController;
use App\Http\Controllers\Api\V1\Social\ChatController;
use App\Http\Controllers\Api\V1\Social\FriendshipController;
use App\Http\Controllers\Api\V1\Social\InvitationController;
use App\Http\Controllers\Api\V1\Social\ProfileController;
use App\Http\Controllers\Api\V1\Social\ReportController;
use App\Http\Controllers\Api\V1\Social\RoomController;
use App\Http\Controllers\Api\V1\Social\TicketController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API v1
|--------------------------------------------------------------------------
*/

Route::prefix('v1')->group(function (): void {
    // -------------- Auth (Identity Core v1.1) --------------
    Route::prefix('auth')->group(function (): void {
        Route::post('register', [AuthController::class, 'register'])->middleware('throttle:10,1');
        Route::post('login', [AuthController::class, 'login'])->middleware('throttle:5,1');
        Route::post('refresh', [AuthController::class, 'refresh'])->middleware('throttle:30,1');
        Route::post('logout', [AuthController::class, 'logout']);
        Route::post('logout-all', [AuthController::class, 'logoutAll'])->middleware('jwt');
    });

    Route::get('me', [AuthController::class, 'me'])->middleware('jwt');

    // -------------- Social World SW-01 --------------
    // Perfil publico (no requiere JWT)
    Route::get('players/{username}', [ProfileController::class, 'show']);
    Route::get('players/{username}/stats', [ProfileController::class, 'stats']);

    Route::middleware('jwt')->group(function (): void {
        // Perfil propio
        Route::patch('me/profile', [ProfileController::class, 'updateMe']);

        // Amistades
        Route::get('me/friends', [FriendshipController::class, 'index']);
        Route::get('me/friend-requests', [FriendshipController::class, 'requests']);
        Route::post('friendships', [FriendshipController::class, 'store'])->middleware('throttle:60,60'); // 60/hora
        Route::post('friendships/{friendship}/accept', [FriendshipController::class, 'accept']);
        Route::post('friendships/{friendship}/decline', [FriendshipController::class, 'decline']);
        Route::delete('friendships/{friendship}', [FriendshipController::class, 'destroy']);

        // Bloqueos
        Route::get('me/blocks', [BlockController::class, 'index']);
        Route::post('blocks', [BlockController::class, 'store']);
        Route::delete('blocks/{block}', [BlockController::class, 'destroy']);

        // Salas (metadata)
        Route::get('rooms', [RoomController::class, 'index']);
        Route::get('rooms/{room:slug}', [RoomController::class, 'show']);
        Route::post('rooms', [RoomController::class, 'store'])->middleware('throttle:10,60'); // 10/hora
        Route::patch('rooms/{room:slug}', [RoomController::class, 'update']);
        Route::delete('rooms/{room:slug}', [RoomController::class, 'destroy']);
        Route::post('rooms/{room:slug}/members', [RoomController::class, 'setMemberRole']);

        // Invitaciones
        Route::get('me/invitations', [InvitationController::class, 'index']);
        Route::post('invitations', [InvitationController::class, 'store'])->middleware('throttle:60,60');
        Route::post('invitations/{invitation}/accept', [InvitationController::class, 'accept']);
        Route::post('invitations/{invitation}/decline', [InvitationController::class, 'decline']);
        Route::post('invitations/{invitation}/revoke', [InvitationController::class, 'revoke']);

        // Reportes
        Route::get('me/reports', [ReportController::class, 'index']);
        Route::post('reports', [ReportController::class, 'store'])->middleware('throttle:10,60');

        // Tickets de WebSocket (SW-02)
        Route::post('ws/lobby/ticket', [TicketController::class, 'lobby'])->middleware('throttle:60,1');
        Route::post('ws/rooms/{room:slug}/ticket', [TicketController::class, 'room'])->middleware('throttle:60,1');

        // Chat (SW-04.3)
        Route::post('chat/direct', [ChatController::class, 'sendDirect'])->middleware('throttle:60,1');
        Route::get('chat/direct/{username}', [ChatController::class, 'historyDirect']);
        Route::get('rooms/{room:slug}/chat', [ChatController::class, 'historyRoom']);
    });
});
