<?php

declare(strict_types=1);

namespace App\Domain\Chat\Services;

use App\Domain\Social\Enums\ChatScope;
use App\Domain\Social\Enums\ReportStatus;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Logica de purga de chat_messages y forceDelete de rooms expiradas.
 *
 * Implementa SW-04.1 §B.3 y §B.4:
 *  - Query con doble guarda: retention_hold_until + NOT IN reports abiertos.
 *  - Lotes por chunk para resistir runs largos.
 *  - Idempotente, interrumpible.
 *  - UTC puro (SW-04.1 §H).
 */
final class RetentionPurger
{
    private const CHUNK = 500;

    /**
     * @return int cantidad de filas borradas.
     */
    public function purgeLobby(int $retentionSeconds): int
    {
        $threshold = Carbon::now('UTC')->subSeconds($retentionSeconds);

        return $this->purgeMessages(function ($q) use ($threshold) {
            $q->where('scope', ChatScope::Lobby->value)
                ->where('sent_at', '<', $threshold);
        });
    }

    public function purgeDirect(int $retentionSeconds): int
    {
        $threshold = Carbon::now('UTC')->subSeconds($retentionSeconds);

        return $this->purgeMessages(function ($q) use ($threshold) {
            $q->where('scope', ChatScope::Direct->value)
                ->where('sent_at', '<', $threshold);
        });
    }

    /**
     * Para salas: borra mensajes + forceDelete de la sala tras grace, siempre
     * respetando reportes abiertos y holds. Retorna {messages_deleted, rooms_force_deleted, rooms_blocked}.
     *
     * @return array{messages_deleted: int, rooms_force_deleted: int, rooms_blocked: int}
     */
    public function purgeExpiredRooms(int $graceSeconds): array
    {
        $threshold = Carbon::now('UTC')->subSeconds($graceSeconds);
        $messagesDeleted = 0;
        $roomsForceDeleted = 0;
        $roomsBlocked = 0;

        DB::table('rooms')
            ->whereNotNull('deleted_at')
            ->where('deleted_at', '<', $threshold)
            ->orderBy('deleted_at')
            ->chunkById(self::CHUNK, function ($rooms) use (&$messagesDeleted, &$roomsForceDeleted, &$roomsBlocked) {
                foreach ($rooms as $room) {
                    $blockingReports = DB::table('user_reports')
                        ->join('chat_messages', 'chat_messages.id', '=', 'user_reports.evidence_message_id')
                        ->where('chat_messages.room_id', $room->id)
                        ->whereIn('user_reports.status', [ReportStatus::Open->value, ReportStatus::InReview->value])
                        ->count();

                    if ($blockingReports > 0) {
                        $roomsBlocked++;
                        continue;
                    }

                    $deleted = DB::table('chat_messages')
                        ->where('scope', ChatScope::Room->value)
                        ->where('room_id', $room->id)
                        ->delete();
                    $messagesDeleted += $deleted;

                    DB::table('rooms')->where('id', $room->id)->delete();
                    $roomsForceDeleted++;
                }
            });

        return [
            'messages_deleted' => $messagesDeleted,
            'rooms_force_deleted' => $roomsForceDeleted,
            'rooms_blocked' => $roomsBlocked,
        ];
    }

    /**
     * Borra en lotes mensajes que cumplen la clausula base + guardas de
     * hold y evidencia abierta.
     */
    private function purgeMessages(callable $baseClause): int
    {
        $deleted = 0;
        while (true) {
            $ids = DB::table('chat_messages')
                ->select('id')
                ->where($baseClause)
                ->where(function ($q) {
                    $q->whereNull('retention_hold_until')
                        ->orWhere('retention_hold_until', '<', Carbon::now('UTC'));
                })
                ->whereNotIn('id', function ($sub) {
                    $sub->select('evidence_message_id')
                        ->from('user_reports')
                        ->whereIn('status', [ReportStatus::Open->value, ReportStatus::InReview->value])
                        ->whereNotNull('evidence_message_id');
                })
                ->limit(self::CHUNK)
                ->pluck('id')
                ->all();

            if ($ids === []) {
                break;
            }

            $deleted += DB::table('chat_messages')->whereIn('id', $ids)->delete();
            // Evitar loops infinitos si algo raro impide borrado.
            if (count($ids) < self::CHUNK) {
                break;
            }
        }

        return $deleted;
    }
}
