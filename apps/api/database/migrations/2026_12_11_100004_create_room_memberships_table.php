<?php

declare(strict_types=1);

use App\Domain\Social\Enums\RoomRole;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('room_memberships', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->uuid('room_id');
            $table->uuid('user_id');

            $table->foreign('room_id')->references('id')->on('rooms')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();

            $table->string('role', 20)->default(RoomRole::Member->value);

            $table->timestamps();

            $table->unique(['room_id', 'user_id']);
            $table->index(['user_id', 'role']);
        });

        $roleList = "'" . implode("','", RoomRole::values()) . "'";
        DB::statement("ALTER TABLE room_memberships ADD CONSTRAINT room_memberships_role_check CHECK (role IN ($roleList))");
    }

    public function down(): void
    {
        Schema::dropIfExists('room_memberships');
    }
};
