<?php

declare(strict_types=1);

namespace App\Http\Controllers\Internal;

use App\Domain\Social\Models\Block;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /internal/social/blocks/{user_id}
 *
 * Devuelve la lista de user_ids que BLOQUEAN al user_id dado (es decir,
 * donde user_id es el bloqueado). Node usa esto para omitir fan-out hacia
 * peers que bloquean al sender.
 *
 * Nota: esta direccion es la que importa para el fan-out, pero para
 * filtros bidireccionales desde el sender tambien devolvemos los que el
 * sender bloqueo. El resultado es "set de user_ids contra los que no debe
 * llegar un mensaje de user_id en ninguna direccion".
 *
 * Tipo de dato: array plano de uuid strings. Pequenio en v1 (los usuarios
 * no suelen tener cientos de bloqueos), apto para cache de 60 s en Node.
 */
final class BlocksLookupController extends Controller
{
    public function show(Request $request, string $userId): JsonResponse
    {
        $ids = Block::query()
            ->where('blocker_id', $userId)
            ->orWhere('blocked_id', $userId)
            ->get(['blocker_id', 'blocked_id'])
            ->flatMap(fn (Block $b) => [$b->blocker_id, $b->blocked_id])
            ->unique()
            ->reject(fn (string $id) => $id === $userId)
            ->values()
            ->all();

        return response()->json([
            'user_id' => $userId,
            'blocked_or_blockers' => $ids,
        ]);
    }
}
