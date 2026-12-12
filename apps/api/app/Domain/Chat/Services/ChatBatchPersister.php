<?php

declare(strict_types=1);

namespace App\Domain\Chat\Services;

use App\Domain\Social\Enums\ChatScope;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Persiste un batch de mensajes de chat venido de Node.
 *
 * Idempotencia (SW-04.1 §A.4): `INSERT ... ON CONFLICT (id) DO NOTHING`.
 * UTC-only (SW-04.1 §H): sent_at viaja como unix ms UTC y se convierte
 * a timestamptz.
 * Mentions server-side (SW-04.1 §C.1): resueltas por MentionsResolver
 * antes del insert.
 *
 * Sanitizacion write-side: trim, strip de controles salvo \n, rechazo de
 * body vacio o > 500 chars.
 */
final class ChatBatchPersister
{
    public function __construct(private readonly MentionsResolver $mentions)
    {
    }

    /**
     * @param  list<array<string, mixed>>  $messages
     * @return array{inserted: int, skipped: int, rejected: int}
     */
    public function persist(array $messages): array
    {
        $inserted = 0;
        $skipped = 0;
        $rejected = 0;

        DB::transaction(function () use ($messages, &$inserted, &$skipped, &$rejected) {
            foreach ($messages as $m) {
                $prepared = $this->prepare($m);
                if ($prepared === null) {
                    $rejected++;
                    continue;
                }

                $affected = DB::table('chat_messages')
                    ->insertOrIgnore($prepared);
                if ($affected > 0) {
                    $inserted++;
                } else {
                    $skipped++;
                }
            }
        });

        return ['inserted' => $inserted, 'skipped' => $skipped, 'rejected' => $rejected];
    }

    /**
     * @param  array<string, mixed>  $m
     * @return array<string, mixed>|null  null si el mensaje es rechazado por validacion.
     */
    private function prepare(array $m): ?array
    {
        $id = $m['id'] ?? null;
        $scope = $m['scope'] ?? null;
        $senderId = $m['sender_id'] ?? null;
        $roomId = $m['room_id'] ?? null;
        $recipientId = $m['recipient_id'] ?? null;
        $body = $m['body'] ?? null;
        $sentAtMs = $m['sent_at_ms'] ?? null;

        if (! is_string($id) || ! preg_match('/^[0-9a-f-]{36}$/', $id)) {
            return null;
        }
        if (! is_string($scope) || ! in_array($scope, ChatScope::values(), true)) {
            return null;
        }
        if (! is_string($senderId) || ! preg_match('/^[0-9a-f-]{36}$/', $senderId)) {
            return null;
        }
        if (! is_string($body)) {
            return null;
        }
        if (! is_int($sentAtMs)) {
            return null;
        }

        $body = $this->sanitize($body);
        if ($body === '' || mb_strlen($body) > (int) config('arena.chat.message_max_length', 500)) {
            return null;
        }

        // Scope shape (replica el CHECK de SW-01).
        if ($scope === ChatScope::Lobby->value) {
            if ($roomId !== null || $recipientId !== null) {
                return null;
            }
        } elseif ($scope === ChatScope::Room->value) {
            if (! is_string($roomId) || $recipientId !== null) {
                return null;
            }
        } elseif ($scope === ChatScope::Direct->value) {
            if ($roomId !== null || ! is_string($recipientId)) {
                return null;
            }
        }

        $mentions = $this->mentions->resolve($body, $senderId);

        $sentAt = Carbon::createFromTimestampMs($sentAtMs, 'UTC');

        return [
            'id' => $id,
            'scope' => $scope,
            'room_id' => $roomId,
            'sender_id' => $senderId,
            'recipient_id' => $recipientId,
            'body' => $body,
            'mentions_resolved' => json_encode($mentions, JSON_THROW_ON_ERROR),
            'sent_at' => $sentAt,
            'created_at' => Carbon::now('UTC'),
        ];
    }

    /**
     * Trim + strip de caracteres de control (preservar \n).
     */
    private function sanitize(string $body): string
    {
        $out = trim($body);
        // Elimina U+0000..U+001F excepto \n (U+000A), y U+007F..U+009F.
        $out = preg_replace('/[\x00-\x09\x0B-\x1F\x7F-\x9F]+/u', '', $out) ?? '';

        return trim($out);
    }
}
