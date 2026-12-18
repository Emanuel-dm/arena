<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * SW-05.3: índices parciales por scope sobre (created_at, id) para soportar
     * el cursor compuesto de `chat:catchup`. Se añaden sin tocar los índices
     * existentes (scope/sent_at) usados por retention y DM REST.
     *
     * DM: (LEAST(sender_id, recipient_id), GREATEST(...), created_at, id)
     * garantiza un único índice por par de usuarios sin importar la dirección.
     */
    public function up(): void
    {
        DB::statement(
            'CREATE INDEX chat_messages_catchup_lobby_idx '
            ."ON chat_messages (created_at, id) WHERE scope = 'lobby'"
        );

        DB::statement(
            'CREATE INDEX chat_messages_catchup_room_idx '
            ."ON chat_messages (room_id, created_at, id) WHERE scope = 'room'"
        );

        DB::statement(
            'CREATE INDEX chat_messages_catchup_direct_idx '
            .'ON chat_messages (LEAST(sender_id, recipient_id), GREATEST(sender_id, recipient_id), created_at, id) '
            ."WHERE scope = 'direct'"
        );
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS chat_messages_catchup_direct_idx');
        DB::statement('DROP INDEX IF EXISTS chat_messages_catchup_room_idx');
        DB::statement('DROP INDEX IF EXISTS chat_messages_catchup_lobby_idx');
    }
};
