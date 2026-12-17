<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Defensa en profundidad para rutas /internal/*.
 *
 * SW-04.1 decision 8: Nginx bloquea /internal/* del trafico publico. Este
 * middleware es la segunda capa: solo permite IPs internas (loopback + privadas).
 * Ante configs rotas de Nginx, un request publico sigue siendo rechazado.
 */
final class EnforceInternalOrigin
{
    public function handle(Request $request, Closure $next): Response
    {
        $ip = $request->ip();
        if (! $this->isInternal($ip)) {
            return response()->json(['message' => 'Not found.'], Response::HTTP_NOT_FOUND);
        }

        return $next($request);
    }

    private function isInternal(?string $ip): bool
    {
        if ($ip === null) {
            return false;
        }
        // Rechazar lo que no sea privado/loopback. Es defensa en profundidad —
        // la red interna del cluster es la frontera primaria.
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false) {
            return false;
        }

        return true;
    }
}
