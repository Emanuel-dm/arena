<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Social;

use App\Domain\Identity\Models\User;
use App\Domain\Social\Models\PlayerProfile;
use App\Domain\Social\Services\PresenceReader;
use App\Http\Controllers\Controller;
use App\Http\Requests\Social\UpdateProfileRequest;
use App\Http\Resources\PlayerProfileResource;
use App\Http\Resources\UserResource;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

final class ProfileController extends Controller
{
    public function __construct(private readonly PresenceReader $presence)
    {
    }

    /**
     * Perfil publico por username.
     */
    public function show(string $username): JsonResponse
    {
        /** @var User|null $user */
        $user = User::where('username', $username)->first();
        if ($user === null) {
            abort(Response::HTTP_NOT_FOUND);
        }

        /** @var PlayerProfile $profile */
        $profile = $user->profile;

        return response()->json([
            'user' => UserResource::make($user)->resolve(),
            'profile' => PlayerProfileResource::make($profile)->resolve(),
        ]);
    }

    /**
     * Actualiza el perfil del usuario autenticado.
     */
    public function updateMe(UpdateProfileRequest $request): JsonResponse
    {
        $user = $request->user();

        /** @var PlayerProfile $profile */
        $profile = $user->profile()->firstOrFail();
        $profile->fill($request->validated());
        $profile->save();

        return PlayerProfileResource::make($profile)->response();
    }

    /**
     * Stats sociales publicas: incluye presencia leida de Redis.
     */
    public function stats(string $username): JsonResponse
    {
        /** @var User|null $user */
        $user = User::where('username', $username)->first();
        if ($user === null) {
            abort(Response::HTTP_NOT_FOUND);
        }

        return response()->json([
            'user_id' => $user->id,
            'username' => $user->username,
            'presence' => $this->presence->stateFor($user->id),
            'last_seen_at' => $user->profile->last_seen_at?->toIso8601String(),
        ]);
    }
}
