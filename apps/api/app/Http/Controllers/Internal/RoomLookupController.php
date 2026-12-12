<?php

declare(strict_types=1);

namespace App\Http\Controllers\Internal;

use App\Domain\Social\Models\Room;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * GET /internal/social/rooms/{slug}
 * Devuelve el UUID de la sala para el slug dado. Node lo usa para
 * persistir chat_messages con el FK correcto (slug no es UUID, el FK
 * exige rooms.id).
 *
 * 404 si la sala no existe o esta soft-deleted (no se reconoce).
 */
final class RoomLookupController extends Controller
{
    public function show(string $slug): JsonResponse
    {
        /** @var Room|null $room */
        $room = Room::where('slug', $slug)->first();
        if ($room === null) {
            abort(Response::HTTP_NOT_FOUND);
        }

        return response()->json([
            'slug' => $room->slug,
            'id' => $room->id,
            'name' => $room->name,
            'visibility' => $room->visibility->value,
        ]);
    }
}
