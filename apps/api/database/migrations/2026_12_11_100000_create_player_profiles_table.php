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
        Schema::create('player_profiles', function (Blueprint $table) {
            // 1:1 con users: user_id es PK y FK a la vez.
            $table->uuid('user_id')->primary();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();

            $table->string('avatar_seed', 64);
            $table->text('bio')->nullable();
            $table->string('banner_color', 7)->default('#2a2a2a');

            $table->unsignedBigInteger('xp_total')->default(0);
            $table->unsignedSmallInteger('level')->default(1);

            $table->timestamp('last_seen_at')->nullable();

            $table->timestamps();

            $table->index('level');
            $table->index('last_seen_at');
        });

        DB::statement("ALTER TABLE player_profiles ADD CONSTRAINT player_profiles_banner_color_check CHECK (banner_color ~ '^#[0-9a-fA-F]{6}$')");
        DB::statement('ALTER TABLE player_profiles ADD CONSTRAINT player_profiles_bio_length_check CHECK (bio IS NULL OR char_length(bio) <= 280)');
    }

    public function down(): void
    {
        Schema::dropIfExists('player_profiles');
    }
};
