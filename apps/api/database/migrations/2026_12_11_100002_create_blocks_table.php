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
        Schema::create('blocks', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->uuid('blocker_id');
            $table->uuid('blocked_id');

            $table->foreign('blocker_id')->references('id')->on('users')->cascadeOnDelete();
            $table->foreign('blocked_id')->references('id')->on('users')->cascadeOnDelete();

            $table->string('reason', 140)->nullable();

            $table->timestamp('created_at')->useCurrent();

            $table->unique(['blocker_id', 'blocked_id']);
            $table->index('blocked_id');
        });

        DB::statement('ALTER TABLE blocks ADD CONSTRAINT blocks_not_self_check CHECK (blocker_id <> blocked_id)');
    }

    public function down(): void
    {
        Schema::dropIfExists('blocks');
    }
};
