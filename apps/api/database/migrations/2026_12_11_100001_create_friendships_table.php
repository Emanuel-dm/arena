<?php

declare(strict_types=1);

use App\Domain\Social\Enums\FriendshipStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('friendships', function (Blueprint $table) {
            $table->uuid('id')->primary();

            // Par ordenado: user_a_id < user_b_id lexicograficamente.
            // Esto evita duplicacion y hace al par unico sin necesidad de
            // mantener dos filas ni unique compuesto desordenado.
            $table->uuid('user_a_id');
            $table->uuid('user_b_id');
            $table->uuid('requested_by');

            $table->foreign('user_a_id')->references('id')->on('users')->cascadeOnDelete();
            $table->foreign('user_b_id')->references('id')->on('users')->cascadeOnDelete();
            $table->foreign('requested_by')->references('id')->on('users')->cascadeOnDelete();

            $table->string('status', 20)->default(FriendshipStatus::Pending->value);
            $table->timestamp('accepted_at')->nullable();

            $table->timestamps();

            $table->unique(['user_a_id', 'user_b_id']);
            $table->index(['user_a_id', 'status']);
            $table->index(['user_b_id', 'status']);
        });

        $statusList = "'" . implode("','", FriendshipStatus::values()) . "'";
        DB::statement("ALTER TABLE friendships ADD CONSTRAINT friendships_status_check CHECK (status IN ($statusList))");
        DB::statement('ALTER TABLE friendships ADD CONSTRAINT friendships_ordered_pair_check CHECK (user_a_id < user_b_id)');
        DB::statement('ALTER TABLE friendships ADD CONSTRAINT friendships_requested_by_in_pair_check CHECK (requested_by IN (user_a_id, user_b_id))');
        DB::statement('ALTER TABLE friendships ADD CONSTRAINT friendships_accepted_consistency_check CHECK ((status = \'accepted\') = (accepted_at IS NOT NULL))');
    }

    public function down(): void
    {
        Schema::dropIfExists('friendships');
    }
};
