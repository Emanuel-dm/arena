<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * SW-04.2: anade las tres columnas acordadas en SW-04.1:
 *  - chat_messages.retention_hold_until: evidencia / holds por admin.
 *  - chat_messages.mentions_resolved jsonb: mentions ya resueltas server-side.
 *  - player_profiles.is_private: opt-out para ser mencionable por no-amigos.
 *
 * La migracion es aditiva: no toca columnas ni CHECKs existentes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chat_messages', function (Blueprint $table) {
            // Hold explicito por reportes / admin. NULL = sin hold.
            $table->timestamp('retention_hold_until')->nullable()->after('created_at');

            // Mentions resueltas server-side. Array de { user_id, username, start, length }.
            // jsonb en Postgres es nativo y permite busqueda GIN si hiciera falta.
            $table->jsonb('mentions_resolved')->nullable()->after('retention_hold_until');

            $table->index('retention_hold_until');
        });

        Schema::table('player_profiles', function (Blueprint $table) {
            // Default false: mantener el comportamiento previo para usuarios existentes.
            $table->boolean('is_private')->default(false)->after('banner_color');
            $table->index('is_private');
        });

        // mentions_resolved debe ser siempre array (o NULL).
        DB::statement("ALTER TABLE chat_messages ADD CONSTRAINT chat_messages_mentions_shape_check CHECK (mentions_resolved IS NULL OR jsonb_typeof(mentions_resolved) = 'array')");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE chat_messages DROP CONSTRAINT IF EXISTS chat_messages_mentions_shape_check');

        Schema::table('chat_messages', function (Blueprint $table) {
            $table->dropIndex(['retention_hold_until']);
            $table->dropColumn(['retention_hold_until', 'mentions_resolved']);
        });

        Schema::table('player_profiles', function (Blueprint $table) {
            $table->dropIndex(['is_private']);
            $table->dropColumn('is_private');
        });
    }
};
