<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Social;

use App\Domain\Identity\Models\User;
use App\Domain\Social\Enums\InvitationKind;
use App\Domain\Social\Enums\InvitationStatus;
use App\Domain\Social\Models\Invitation;
use App\Domain\Social\Models\Room;
use App\Domain\Social\Services\InvitationService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Social\CreateInvitationRequest;
use App\Http\Resources\InvitationResource;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class InvitationController extends Controller
{
    public function __construct(private readonly InvitationService $invitations)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $userId = $request->user()->id;
        $rows = Invitation::query()
            ->where('recipient_id', $userId)
            ->where('status', InvitationStatus::Pending->value)
            ->orderByDesc('created_at')
            ->get();

        return InvitationResource::collection($rows)->response();
    }

    public function store(CreateInvitationRequest $request): JsonResponse
    {
        $me = $request->user();
        /** @var User $recipient */
        $recipient = User::where('username', $request->input('recipient_username'))->firstOrFail();

        $kind = InvitationKind::from((string) $request->input('kind'));
        $roomId = null;
        if ($kind === InvitationKind::Room) {
            /** @var Room $room */
            $room = Room::where('slug', $request->input('room_slug'))->firstOrFail();
            if ($me->cannot('view', $room) && $room->owner_id !== $me->id) {
                abort(Response::HTTP_FORBIDDEN);
            }
            $roomId = $room->id;
        }

        try {
            $inv = $this->invitations->send(
                kind: $kind,
                senderId: $me->id,
                recipientId: $recipient->id,
                roomId: $roomId,
            );
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return InvitationResource::make($inv)->response()->setStatusCode(Response::HTTP_CREATED);
    }

    public function accept(Request $request, Invitation $invitation): JsonResponse
    {
        return $this->mutate($invitation, fn () => $this->invitations->accept($invitation, $request->user()->id));
    }

    public function decline(Request $request, Invitation $invitation): JsonResponse
    {
        return $this->mutate($invitation, fn () => $this->invitations->decline($invitation, $request->user()->id));
    }

    public function revoke(Request $request, Invitation $invitation): JsonResponse
    {
        return $this->mutate($invitation, fn () => $this->invitations->revoke($invitation, $request->user()->id));
    }

    private function mutate(Invitation $invitation, callable $fn): JsonResponse
    {
        try {
            $fn();
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return InvitationResource::make($invitation->refresh())->response();
    }
}
