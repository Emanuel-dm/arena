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
     * Emite ticket para el lobby. Scope = "lobby".
     */
    public function lobby(Request $request): JsonResponse
    {
        $ticket = $this->tickets->issue(
            userId: $request->user()->id,
            roomScope: 'lobby',
        );

        return response()->json([
            'ticket' => $ticket,
            'expires_in' => 60,
            'ws_url' => config('app.ws_base_url', 'ws://localhost:2567') . '/lobby',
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
            'ws_url' => config('app.ws_base_url', 'ws://localhost:2567') . "/room/{$room->slug}",
        ]);
    }
}
