<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Social;

use App\Domain\Identity\Models\User;
use App\Domain\Social\Models\Block;
use App\Domain\Social\Services\BlockService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Social\CreateBlockRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class BlockController extends Controller
{
    public function __construct(private readonly BlockService $blocks)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $rows = Block::where('blocker_id', $request->user()->id)
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'data' => $rows->map(fn (Block $b) => [
                'id' => $b->id,
                'blocked_id' => $b->blocked_id,
                'reason' => $b->reason,
                'created_at' => $b->created_at?->toIso8601String(),
            ])->values(),
        ]);
    }

    public function store(CreateBlockRequest $request): JsonResponse
    {
        $me = $request->user();
        /** @var User $target */
        $target = User::where('username', $request->input('username'))->firstOrFail();

        if ($target->id === $me->id) {
            return response()->json(['message' => 'cannot_block_self'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $b = $this->blocks->block($me->id, $target->id, $request->input('reason'));

        return response()->json([
            'id' => $b->id,
            'blocked_id' => $b->blocked_id,
            'reason' => $b->reason,
        ], Response::HTTP_CREATED);
    }

    public function destroy(Request $request, Block $block): JsonResponse
    {
        if ($block->blocker_id !== $request->user()->id) {
            abort(Response::HTTP_FORBIDDEN);
        }
        // Via el service para que se publique block.removed.
        $this->blocks->unblock($block->blocker_id, $block->blocked_id);

        return response()->json(null, Response::HTTP_NO_CONTENT);
    }
}
