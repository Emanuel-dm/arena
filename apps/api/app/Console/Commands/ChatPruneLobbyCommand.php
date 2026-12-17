<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Chat\Services\RetentionPurger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

final class ChatPruneLobbyCommand extends Command
{
    protected $signature = 'chat:prune-lobby';
    protected $description = 'Purga mensajes de chat scope=lobby fuera de la ventana de retencion';

    public function handle(RetentionPurger $purger): int
    {
        $ttl = (int) config('arena.chat.retention.lobby_seconds', 86_400);
        $started = microtime(true);
        $deleted = $purger->purgeLobby($ttl);
        $duration = (int) ((microtime(true) - $started) * 1000);

        Log::info('chat.prune', [
            'kind' => 'lobby',
            'deleted_count' => $deleted,
            'duration_ms' => $duration,
        ]);
        $this->info("Deleted {$deleted} lobby messages in {$duration}ms");

        return self::SUCCESS;
    }
}
