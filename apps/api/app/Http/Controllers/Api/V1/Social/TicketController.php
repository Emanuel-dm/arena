<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Social;

use App\Domain\Social\Models\Room;
use App\Domain\Social\Services\TicketService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class TicketController extends Controller
{
    public function __construct(private readonly TicketService $tickets)
    {
    }

    /**
     * Discovery endpoint para el lobby. NO emite un secreto: el cliente usa
     * directamente su access_token en el handshake WS (Social World RFC §4.6).
     * Emitir un ticket aqui seria overhead sin valor: el lobby es global y
     * el JWT ya carga la autoridad con el scope 'lobby:join'. Las salas
     * privadas SI emiten ticket single-use via `room()`.
     */
    public function lobby(Request $request): JsonResponse
    {
        return response()->json([
            'ws_url' => config('arena.ws_base_url') . '/lobby',
            'authorization' => [
                'kind' => 'jwt',
                'header' => 'Authorization',
                'hint' => 'Bearer <access_token>',
            ],
            'user_id' => $request->user()->id,
        ]);
    }

    /**
     * Emite ticket para una sala. Scope = "room:{slug}".
     * Autorizacion: el usuario debe poder ver la sala (RoomPolicy::view).
     */
    public function room(Request $request, Room $room): JsonResponse
    {
        if ($request->user()->cannot('view', $room)) {
            abort(Response::HTTP_FORBIDDEN);
        }

        $ticket = $this->tickets->issue(
            userId: $request->user()->id,
            roomScope: "room:{$room->slug}",
        );

        return response()->json([
            'ticket' => $ticket,
            'expires_in' => 60,
            'ws_url' => config('arena.ws_base_url') . "/room/{$room->slug}",
            'authorization' => [
                'kind' => 'jwt+ticket',
                'header' => 'Authorization',
                'hint' => 'Bearer <access_token> (header) + ticket (ws options)',
            ],
        ]);
    }
}
