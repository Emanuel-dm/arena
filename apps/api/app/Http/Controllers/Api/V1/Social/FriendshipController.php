<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Social;

use App\Domain\Identity\Models\User;
use App\Domain\Social\Enums\FriendshipStatus;
use App\Domain\Social\Models\Friendship;
use App\Domain\Social\Services\FriendshipService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Social\CreateFriendshipRequest;
use App\Http\Resources\FriendshipResource;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class FriendshipController extends Controller
{
    public function __construct(private readonly FriendshipService $friendships)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $userId = $request->user()->id;
        $rows = Friendship::query()
            ->involving($userId)
            ->accepted()
            ->orderByDesc('accepted_at')
            ->limit(200)
            ->get();

        return FriendshipResource::collection($rows)->response();
    }

    public function requests(Request $request): JsonResponse
    {
        $userId = $request->user()->id;
        $rows = Friendship::query()
            ->involving($userId)
            ->pending()
            ->where('requested_by', '!=', $userId) // solo entrantes
            ->orderByDesc('created_at')
            ->get();

        return FriendshipResource::collection($rows)->response();
    }

    public function store(CreateFriendshipRequest $request): JsonResponse
    {
        $me = $request->user();
        /** @var User $target */
        $target = User::where('username', $request->input('username'))->firstOrFail();

        try {
            $f = $this->friendships->request($me->id, $target->id);
        } catch (DomainException $e) {
            return $this->domain($e);
        }

        return FriendshipResource::make($f)->response()->setStatusCode(Response::HTTP_CREATED);
    }

    public function accept(Request $request, Friendship $friendship): JsonResponse
    {
        try {
            $this->friendships->accept($friendship, $request->user()->id);
        } catch (DomainException $e) {
            return $this->domain($e);
        }

        return FriendshipResource::make($friendship)->response();
    }

    public function decline(Request $request, Friendship $friendship): JsonResponse
    {
        try {
            $this->friendships->decline($friendship, $request->user()->id);
        } catch (DomainException $e) {
            return $this->domain($e);
        }

        return FriendshipResource::make($friendship)->response();
    }

    public function destroy(Request $request, Friendship $friendship): JsonResponse
    {
        try {
            $this->friendships->remove($friendship, $request->user()->id);
        } catch (DomainException $e) {
            return $this->domain($e);
        }

        return response()->json(null, Response::HTTP_NO_CONTENT);
    }

    private function domain(DomainException $e): JsonResponse
    {
        $code = $e->getMessage();
        $map = [
            'cannot_friend_self' => Response::HTTP_UNPROCESSABLE_ENTITY,
            'blocked' => Response::HTTP_FORBIDDEN,
            'not_pending' => Response::HTTP_CONFLICT,
            'cannot_accept_own_request' => Response::HTTP_FORBIDDEN,
            'cannot_decline_own_request' => Response::HTTP_FORBIDDEN,
            'not_a_party' => Response::HTTP_FORBIDDEN,
        ];

        return response()->json(
            ['message' => $code],
            $map[$code] ?? Response::HTTP_UNPROCESSABLE_ENTITY,
        );
    }
}
