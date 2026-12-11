<?php

declare(strict_types=1);

use App\Domain\Social\Enums\ChatScope;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * chat_messages: histórico persistido asíncronamente por el Game Server.
     * El REST de chat se añade en SW-04. SW-01 solo crea el schema para que
     * la relación referencial con `user_reports.evidence_message_id` funcione.
     */
    public function up(): void
    {
        Schema::create('chat_messages', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->string('scope', 10);
            $table->uuid('room_id')->nullable();
            $table->uuid('sender_id')->nullable();
            $table->uuid('recipient_id')->nullable();

            $table->foreign('room_id')->references('id')->on('rooms')->cascadeOnDelete();
            $table->foreign('sender_id')->references('id')->on('users')->nullOnDelete();
            $table->foreign('recipient_id')->references('id')->on('users')->nullOnDelete();

            $table->text('body');

            $table->timestamp('sent_at');
            $table->timestamp('created_at')->useCurrent();

            $table->index(['scope', 'room_id', 'sent_at']);
            $table->index(['sender_id', 'sent_at']);
            $table->index(['recipient_id', 'sent_at']);
        });

        $scopeList = "'" . implode("','", ChatScope::values()) . "'";
        DB::statement("ALTER TABLE chat_messages ADD CONSTRAINT chat_messages_scope_check CHECK (scope IN ($scopeList))");
        // Longitud 1..500 por decision de SW-04 (safe rendering + retencion razonable).
        DB::statement('ALTER TABLE chat_messages ADD CONSTRAINT chat_messages_body_length_check CHECK (char_length(body) BETWEEN 1 AND 500)');
        DB::statement("ALTER TABLE chat_messages ADD CONSTRAINT chat_messages_scope_shape_check CHECK (
            (scope = 'lobby'  AND room_id IS NULL AND recipient_id IS NULL)
         OR (scope = 'room'   AND room_id IS NOT NULL AND recipient_id IS NULL)
         OR (scope = 'direct' AND room_id IS NULL AND recipient_id IS NOT NULL)
        )");
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_messages');
    }
};
