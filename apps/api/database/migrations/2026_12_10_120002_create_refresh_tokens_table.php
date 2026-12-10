<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('refresh_tokens', function (Blueprint $table) {
            // jti = JWT ID del refresh token. Primary key, UUID v7.
            $table->uuid('jti')->primary();

            $table->uuid('user_id');
            $table->foreign('user_id')
                ->references('id')
                ->on('users')
                ->cascadeOnDelete();

            // SHA-256 hex del token opaco; nunca persistimos el valor en claro.
            $table->char('token_hash', 64);

            $table->timestamp('issued_at');
            $table->timestamp('expires_at');
            $table->timestamp('revoked_at')->nullable();

            // Columna para enlazar el token siguiente (rotation / reuse detection).
            // La FK auto-referencial se agrega en una segunda pasada porque algunos
            // backends (incl. Postgres) exigen que el PK ya exista.
            $table->uuid('replaced_by_jti')->nullable();

            $table->string('created_ip', 45)->nullable();
            $table->text('user_agent')->nullable();

            $table->timestamps();

            $table->index('user_id');
            $table->index('expires_at');
            $table->index('revoked_at');
            $table->unique('token_hash');
        });

        Schema::table('refresh_tokens', function (Blueprint $table) {
            $table->foreign('replaced_by_jti')
                ->references('jti')
                ->on('refresh_tokens')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('refresh_tokens');
    }
};
