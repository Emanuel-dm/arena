<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Social;

use App\Domain\Identity\Models\User;
use App\Domain\Social\Enums\RoomRole;
use App\Domain\Social\Enums\RoomVisibility;
use App\Domain\Social\Models\Room;
use App\Domain\Social\Services\RoomService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Social\CreateRoomRequest;
use App\Http\Requests\Social\SetMemberRoleRequest;
use App\Http\Requests\Social\UpdateRoomRequest;
use App\Http\Resources\RoomResource;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RoomController extends Controller
{
    public function __construct(private readonly RoomService $rooms)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $rows = Room::query()
            ->where('visibility', RoomVisibility::Public->value)
            ->orderByDesc('created_at')
            ->limit(50)
            ->get();

        return RoomResource::collection($rows)->response();
    }

    public function show(Request $request, Room $room): JsonResponse
    {
        if ($request->user()->cannot('view', $room)) {
            abort(Response::HTTP_FORBIDDEN);
        }

        return RoomResource::make($room)->response();
    }

    public function store(CreateRoomRequest $request): JsonResponse
    {
        $room = $this->rooms->create(
            ownerId: $request->user()->id,
            name: (string) $request->input('name'),
            slug: (string) $request->input('slug'),
            visibility: RoomVisibility::from((string) $request->input('visibility')),
            capacity: (int) $request->input('capacity'),
            topic: $request->input('topic'),
        );

        return RoomResource::make($room)->response()->setStatusCode(Response::HTTP_CREATED);
    }

    public function update(UpdateRoomRequest $request, Room $room): JsonResponse
    {
        if ($request->user()->cannot('update', $room)) {
            abort(Response::HTTP_FORBIDDEN);
        }

        $room->fill($request->validated());
        $room->save();

        return RoomResource::make($room)->response();
    }

    public function destroy(Request $request, Room $room): JsonResponse
    {
        if ($request->user()->cannot('delete', $room)) {
            abort(Response::HTTP_FORBIDDEN);
        }

        $room->delete();

        return response()->json(null, Response::HTTP_NO_CONTENT);
    }

    public function setMemberRole(SetMemberRoleRequest $request, Room $room): JsonResponse
    {
        if ($request->user()->cannot('manageMembers', $room)) {
            abort(Response::HTTP_FORBIDDEN);
        }

        /** @var User $target */
        $target = User::where('username', $request->input('username'))->firstOrFail();

        try {
            $m = $this->rooms->setMemberRole(
                room: $room,
                targetUserId: $target->id,
                newRole: RoomRole::from((string) $request->input('role')),
                actorId: $request->user()->id,
            );
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return response()->json([
            'id' => $m->id,
            'user_id' => $m->user_id,
            'role' => $m->role->value,
        ]);
    }
}
