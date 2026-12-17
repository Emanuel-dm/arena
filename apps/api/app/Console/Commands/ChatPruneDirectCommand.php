<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Chat\Services\RetentionPurger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

final class ChatPruneDirectCommand extends Command
{
    protected $signature = 'chat:prune-direct';
    protected $description = 'Purga mensajes de chat scope=direct (DM) fuera de la ventana de retencion';

    public function handle(RetentionPurger $purger): int
    {
        $ttl = (int) config('arena.chat.retention.direct_seconds', 2_592_000);
        $started = microtime(true);
        $deleted = $purger->purgeDirect($ttl);
        $duration = (int) ((microtime(true) - $started) * 1000);

        Log::info('chat.prune', [
            'kind' => 'direct',
            'deleted_count' => $deleted,
            'duration_ms' => $duration,
        ]);
        $this->info("Deleted {$deleted} direct messages in {$duration}ms");

        return self::SUCCESS;
    }
}
