<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\JwtVerifier;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class AuthenticateJwt
{
    public function __construct(private readonly JwtVerifier $verifier)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $header = (string) $request->header('Authorization', '');
        if (! str_starts_with($header, 'Bearer ')) {
            return $this->unauthorized();
        }

        $jwt = substr($header, 7);
        $token = $this->verifier->verify($jwt);
        if ($token === null) {
            return $this->unauthorized();
        }

        $sub = (string) $token->claims()->get('sub');
        /** @var User|null $user */
        $user = User::find($sub);

        if ($user === null || $user->trashed() || ! $user->status->canAuthenticate()) {
            return $this->unauthorized();
        }

        $request->setUserResolver(fn () => $user);
        $request->attributes->set('jwt_token', $token);

        return $next($request);
    }

    private function unauthorized(): Response
    {
        return response()->json(
            ['message' => 'Unauthenticated.'],
            Response::HTTP_UNAUTHORIZED,
        );
    }
}
