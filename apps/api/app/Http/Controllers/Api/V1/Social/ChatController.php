<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Social;

use App\Domain\Chat\Services\MentionsResolver;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Support\Uuid7;
use App\Domain\Social\Enums\ChatScope;
use App\Domain\Social\Services\BlockService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Chat\CreateDirectMessageRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * REST del chat — SW-04.3.
 *
 * - POST /api/v1/chat/direct: envio DM (tambien es el fallback cuando el
 *   WS no esta disponible). Decision 5 del SW-04.1 §D: bloqueo bidireccional
 *   -> 403 'blocked' explicito; cliente muestra mensaje neutral.
 * - GET /api/v1/chat/direct/{username}: historico paginado por cursor.
 * - GET /api/v1/rooms/{slug}/chat: historico de sala paginado.
 *
 * Todo UTC. Sanitizacion write-side identica al batch persister para que las
 * reglas no diverjan entre canales.
 */
final class ChatController extends Controller
{
    public function __construct(
        private readonly BlockService $blocks,
        private readonly MentionsResolver $mentions,
    ) {
    }

    /**
     * Envio directo por REST. 403 si hay bloqueo en cualquier direccion.
     */
    public function sendDirect(CreateDirectMessageRequest $request): JsonResponse
    {
        $me = $request->user();
        /** @var User $recipient */
        $recipient = User::where('username', $request->input('recipient_username'))->firstOrFail();

        if ($recipient->id === $me->id) {
            return response()->json(['message' => 'cannot_dm_self'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($this->blocks->existsBetween($me->id, $recipient->id)) {
            return response()->json(['message' => 'blocked'], Response::HTTP_FORBIDDEN);
        }

        $body = $this->sanitize((string) $request->input('body'));
        if ($body === '' || mb_strlen($body) > 500) {
            return response()->json(['message' => 'invalid_body'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $id = Uuid7::toString();
        $now = Carbon::now('UTC');
        $mentions = $this->mentions->resolve($body, $me->id);

        DB::table('chat_messages')->insert([
            'id' => $id,
            'scope' => ChatScope::Direct->value,
            'room_id' => null,
            'sender_id' => $me->id,
            'recipient_id' => $recipient->id,
            'body' => $body,
            'mentions_resolved' => json_encode($mentions, JSON_THROW_ON_ERROR),
            'sent_at' => $now,
            'created_at' => $now,
        ]);

        return response()->json([
            'id' => $id,
            'scope' => 'direct',
            'sender_id' => $me->id,
            'recipient_id' => $recipient->id,
            'body' => $body,
            'mentions' => $mentions,
            'sent_at' => $now->toIso8601String(),
        ], Response::HTTP_CREATED);
    }

    /**
     * Historico DM entre el usuario autenticado y `{username}`.
     * Cursor opaco = timestamp del mensaje mas antiguo de la pagina.
     */
    public function historyDirect(Request $request, string $username): JsonResponse
    {
        $me = $request->user();
        /** @var User|null $other */
        $other = User::where('username', $username)->first();
        if ($other === null) {
            abort(Response::HTTP_NOT_FOUND);
        }

        if ($this->blocks->existsBetween($me->id, $other->id)) {
            // Historico no leakea si hay bloqueo bidireccional.
            return response()->json(['data' => [], 'next_cursor' => null]);
        }

        $limit = $this->clampLimit((int) $request->query('limit', '50'));
        $before = $this->parseCursor($request->query('cursor'));

        $query = DB::table('chat_messages')
            ->where('scope', ChatScope::Direct->value)
            ->where(function ($q) use ($me, $other) {
                $q->where(function ($q2) use ($me, $other) {
                    $q2->where('sender_id', $me->id)->where('recipient_id', $other->id);
                })->orWhere(function ($q2) use ($me, $other) {
                    $q2->where('sender_id', $other->id)->where('recipient_id', $me->id);
                });
            })
            ->orderByDesc('sent_at');

        if ($before !== null) {
            $query->where('sent_at', '<', $before);
        }

        $rows = $query->limit($limit + 1)->get();
        $next = null;
        if ($rows->count() > $limit) {
            $next = $this->encodeCursor(Carbon::parse($rows->last()->sent_at));
            $rows = $rows->slice(0, $limit)->values();
        }

        return response()->json([
            'data' => $rows->map(fn ($r) => [
                'id' => $r->id,
                'sender_id' => $r->sender_id,
                'recipient_id' => $r->recipient_id,
                'body' => $r->body,
                'mentions' => is_string($r->mentions_resolved) ? json_decode($r->mentions_resolved, true) : [],
                'sent_at' => Carbon::parse($r->sent_at)->toIso8601String(),
            ])->values(),
            'next_cursor' => $next,
        ]);
    }

    /**
     * Historico del chat de una sala. Solo para miembros (o owner). Si la sala
     * esta soft-deleted, se sirve mientras el usuario era miembro — util
     * durante la ventana de grace.
     */
    public function historyRoom(Request $request, string $slug): JsonResponse
    {
        $me = $request->user();
        $room = DB::table('rooms')->where('slug', $slug)->first();
        if ($room === null) {
            abort(Response::HTTP_NOT_FOUND);
        }

        $isMember = DB::table('room_memberships')
            ->where('room_id', $room->id)
            ->where('user_id', $me->id)
            ->exists();
        if (! $isMember && $room->owner_id !== $me->id) {
            abort(Response::HTTP_FORBIDDEN);
        }

        $limit = $this->clampLimit((int) $request->query('limit', '50'));
        $before = $this->parseCursor($request->query('cursor'));

        $query = DB::table('chat_messages')
            ->where('scope', ChatScope::Room->value)
            ->where('room_id', $room->id)
            ->orderByDesc('sent_at');
        if ($before !== null) {
            $query->where('sent_at', '<', $before);
        }
        $rows = $query->limit($limit + 1)->get();
        $next = null;
        if ($rows->count() > $limit) {
            $next = $this->encodeCursor(Carbon::parse($rows->last()->sent_at));
            $rows = $rows->slice(0, $limit)->values();
        }

        return response()->json([
            'data' => $rows->map(fn ($r) => [
                'id' => $r->id,
                'sender_id' => $r->sender_id,
                'body' => $r->body,
                'mentions' => is_string($r->mentions_resolved) ? json_decode($r->mentions_resolved, true) : [],
                'sent_at' => Carbon::parse($r->sent_at)->toIso8601String(),
            ])->values(),
            'next_cursor' => $next,
        ]);
    }

    private function clampLimit(int $limit): int
    {
        if ($limit < 1) {
            return 50;
        }
        if ($limit > 100) {
            return 100;
        }

        return $limit;
    }

    private function parseCursor(mixed $cursor): ?Carbon
    {
        if (! is_string($cursor) || $cursor === '') {
            return null;
        }
        try {
            // Cursor = base64 de ISO UTC.
            $decoded = base64_decode($cursor, true);
            if ($decoded === false) {
                return null;
            }

            return Carbon::parse($decoded)->utc();
        } catch (\Throwable) {
            return null;
        }
    }

    private function encodeCursor(Carbon $ts): string
    {
        return base64_encode($ts->utc()->toIso8601String());
    }

    private function sanitize(string $body): string
    {
        $out = trim($body);
        $out = preg_replace('/[\x00-\x09\x0B-\x1F\x7F-\x9F]+/u', '', $out) ?? '';

        return trim($out);
    }
}
