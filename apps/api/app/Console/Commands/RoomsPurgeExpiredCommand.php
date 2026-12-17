<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Chat\Services\RetentionPurger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

final class RoomsPurgeExpiredCommand extends Command
{
    protected $signature = 'rooms:purge-expired';
    protected $description = 'ForceDelete de salas soft-deleted fuera de la ventana de grace, siempre respetando reportes abiertos';

    public function handle(RetentionPurger $purger): int
    {
        $grace = (int) config('arena.chat.retention.room_grace_seconds', 604_800);
        $started = microtime(true);
        $result = $purger->purgeExpiredRooms($grace);
        $duration = (int) ((microtime(true) - $started) * 1000);

        Log::info('rooms.purge', [
            'kind' => 'rooms_grace',
            'messages_deleted' => $result['messages_deleted'],
            'rooms_force_deleted' => $result['rooms_force_deleted'],
            'rooms_blocked' => $result['rooms_blocked'],
            'duration_ms' => $duration,
        ]);
        $this->info(sprintf(
            'Rooms force-deleted=%d, messages deleted=%d, blocked by open reports=%d (%dms)',
            $result['rooms_force_deleted'],
            $result['messages_deleted'],
            $result['rooms_blocked'],
            $duration,
        ));

        return self::SUCCESS;
    }
}
