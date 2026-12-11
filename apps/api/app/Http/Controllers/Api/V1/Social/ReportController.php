<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Social;

use App\Domain\Identity\Models\User;
use App\Domain\Social\Enums\ReportCategory;
use App\Domain\Social\Enums\ReportStatus;
use App\Domain\Social\Models\UserReport;
use App\Http\Controllers\Controller;
use App\Http\Requests\Social\CreateReportRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class ReportController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $rows = UserReport::query()
            ->where('reporter_id', $request->user()->id)
            ->orderByDesc('created_at')
            ->limit(100)
            ->get();

        return response()->json([
            'data' => $rows->map(fn (UserReport $r) => [
                'id' => $r->id,
                'reported_id' => $r->reported_id,
                'category' => $r->category->value,
                'status' => $r->status->value,
                'created_at' => $r->created_at?->toIso8601String(),
            ])->values(),
        ]);
    }

    public function store(CreateReportRequest $request): JsonResponse
    {
        $me = $request->user();
        /** @var User $reported */
        $reported = User::where('username', $request->input('reported_username'))->firstOrFail();

        if ($reported->id === $me->id) {
            return response()->json(['message' => 'cannot_report_self'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $r = UserReport::create([
            'reporter_id' => $me->id,
            'reported_id' => $reported->id,
            'category' => ReportCategory::from((string) $request->input('category')),
            'notes' => $request->input('notes'),
            'evidence_message_id' => $request->input('evidence_message_id'),
            'status' => ReportStatus::Open,
        ]);

        return response()->json([
            'id' => $r->id,
            'status' => $r->status->value,
            'created_at' => $r->created_at?->toIso8601String(),
        ], Response::HTTP_CREATED);
    }
}
