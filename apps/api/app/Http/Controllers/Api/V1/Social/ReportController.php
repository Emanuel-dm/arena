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
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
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

        $r = DB::transaction(function () use ($me, $reported, $request) {
            $r = UserReport::create([
                'reporter_id' => $me->id,
                'reported_id' => $reported->id,
                'category' => ReportCategory::from((string) $request->input('category')),
                'notes' => $request->input('notes'),
                'evidence_message_id' => $request->input('evidence_message_id'),
                'status' => ReportStatus::Open,
            ]);

            // Precision B: al referenciar evidencia, setear retention_hold_until
            // baseline = now + evidence_hold_seconds (default 30 dias). Solo
            // extiende (nunca reduce) el hold existente.
            if (is_string($r->evidence_message_id)) {
                $holdUntil = Carbon::now('UTC')
                    ->addSeconds((int) config('arena.chat.retention.evidence_hold_seconds', 2_592_000));
                DB::table('chat_messages')
                    ->where('id', $r->evidence_message_id)
                    ->where(function ($q) use ($holdUntil) {
                        $q->whereNull('retention_hold_until')
                            ->orWhere('retention_hold_until', '<', $holdUntil);
                    })
                    ->update(['retention_hold_until' => $holdUntil]);
            }

            return $r;
        });

        return response()->json([
            'id' => $r->id,
            'status' => $r->status->value,
            'created_at' => $r->created_at?->toIso8601String(),
        ], Response::HTTP_CREATED);
    }
}
