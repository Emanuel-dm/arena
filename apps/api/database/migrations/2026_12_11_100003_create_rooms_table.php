<?php

declare(strict_types=1);

use App\Domain\Social\Enums\RoomVisibility;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rooms', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->uuid('owner_id');
            $table->foreign('owner_id')->references('id')->on('users')->cascadeOnDelete();

            $table->string('name', 60);
            $table->string('slug', 32)->unique();
            $table->string('visibility', 20)->default(RoomVisibility::Public->value);

            // v1: capacity 2..20. En Architecture Pack (§13 open questions) queda
            // confirmado el rango. Ajustable con migracion posterior.
            $table->unsignedSmallInteger('capacity')->default(10);

            $table->char('join_code', 8)->nullable();
            $table->string('topic', 100)->nullable();

            $table->timestamps();
            $table->softDeletes();

            $table->index('owner_id');
            $table->index('visibility');
            $table->index('deleted_at');
        });

        $visibilityList = "'" . implode("','", RoomVisibility::values()) . "'";
        DB::statement("ALTER TABLE rooms ADD CONSTRAINT rooms_visibility_check CHECK (visibility IN ($visibilityList))");
        DB::statement("ALTER TABLE rooms ADD CONSTRAINT rooms_slug_format_check CHECK (slug ~ '^[a-z0-9-]{3,32}$')");
        DB::statement('ALTER TABLE rooms ADD CONSTRAINT rooms_capacity_check CHECK (capacity BETWEEN 2 AND 20)');
        DB::statement("ALTER TABLE rooms ADD CONSTRAINT rooms_join_code_required_for_unlisted_check CHECK ((visibility = 'unlisted') = (join_code IS NOT NULL))");
        DB::statement("ALTER TABLE rooms ADD CONSTRAINT rooms_join_code_format_check CHECK (join_code IS NULL OR join_code ~ '^[A-Z0-9]{8}$')");
    }

    public function down(): void
    {
        Schema::dropIfExists('rooms');
    }
};
