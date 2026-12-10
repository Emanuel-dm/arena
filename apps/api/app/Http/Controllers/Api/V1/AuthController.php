<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Identity\Services\AuthService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\RefreshRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Resources\UserResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class AuthController extends Controller
{
    public function __construct(private readonly AuthService $auth)
    {
    }

    public function register(RegisterRequest $request): JsonResponse
    {
        $result = $this->auth->register(
            email: (string) $request->input('email'),
            username: (string) $request->input('username'),
            password: (string) $request->input('password'),
            displayName: (string) $request->input('display_name'),
            ip: $request->ip(),
            userAgent: (string) $request->userAgent(),
        );

        return $this->sessionResponse($result, Response::HTTP_CREATED);
    }

    public function login(LoginRequest $request): JsonResponse
    {
        $result = $this->auth->login(
            email: (string) $request->input('email'),
            password: (string) $request->input('password'),
            ip: $request->ip(),
            userAgent: (string) $request->userAgent(),
        );

        if ($result === null) {
            return $this->unauthorized();
        }

        return $this->sessionResponse($result);
    }

    public function refresh(RefreshRequest $request): JsonResponse
    {
        $result = $this->auth->refresh(
            presentedRefreshToken: (string) $request->input('refresh_token'),
            ip: $request->ip(),
            userAgent: (string) $request->userAgent(),
        );

        if ($result === null) {
            return $this->unauthorized();
        }

        return $this->sessionResponse($result);
    }

    public function logout(RefreshRequest $request): JsonResponse
    {
        $this->auth->logout((string) $request->input('refresh_token'));

        return response()->json(['message' => 'Logged out.']);
    }

    public function logoutAll(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null, Response::HTTP_UNAUTHORIZED);

        $this->auth->logoutAll($user->getAuthIdentifier());

        return response()->json(['message' => 'All sessions revoked.']);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null, Response::HTTP_UNAUTHORIZED);

        return UserResource::make($user)->response();
    }

    /**
     * @param  array{user: \App\Domain\Identity\Models\User, access_token: string, access_expires_at: \DateTimeImmutable, refresh_token: string}  $result
     */
    private function sessionResponse(array $result, int $status = Response::HTTP_OK): JsonResponse
    {
        return response()->json([
            'user' => UserResource::make($result['user'])->resolve(),
            'tokens' => [
                'access_token' => $result['access_token'],
                'token_type' => 'Bearer',
                'expires_at' => $result['access_expires_at']->format(DATE_ATOM),
                'refresh_token' => $result['refresh_token'],
            ],
        ], $status);
    }

    private function unauthorized(): JsonResponse
    {
        // Mensaje generico: no distinguir "email no existe" vs "password incorrecta"
        // vs "cuenta suspendida" para no filtrar informacion.
        return response()->json(
            ['message' => 'Invalid credentials.'],
            Response::HTTP_UNAUTHORIZED,
        );
    }
}
