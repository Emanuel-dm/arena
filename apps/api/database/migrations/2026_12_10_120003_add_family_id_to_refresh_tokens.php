<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('refresh_tokens', function (Blueprint $table) {
            // family_id agrupa todos los tokens derivados de un mismo login event.
            // Un usuario puede tener varias familias simultaneas (una por dispositivo).
            // El reuso de un token rotado revoca SOLO su familia, no el usuario entero.
            $table->uuid('family_id')->nullable()->after('user_id');
        });

        // Backfill: cada token existente queda como su propia familia.
        DB::statement('UPDATE refresh_tokens SET family_id = jti WHERE family_id IS NULL');

        Schema::table('refresh_tokens', function (Blueprint $table) {
            $table->uuid('family_id')->nullable(false)->change();
            $table->index('family_id');
        });
    }

    public function down(): void
    {
        Schema::table('refresh_tokens', function (Blueprint $table) {
            $table->dropIndex(['family_id']);
            $table->dropColumn('family_id');
        });
    }
};
