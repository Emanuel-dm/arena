<?php

declare(strict_types=1);

use App\Domain\Social\Enums\InvitationKind;
use App\Domain\Social\Enums\InvitationStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invitations', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->string('kind', 20);
            $table->uuid('sender_id');
            $table->uuid('recipient_id');
            $table->uuid('room_id')->nullable();

            $table->foreign('sender_id')->references('id')->on('users')->cascadeOnDelete();
            $table->foreign('recipient_id')->references('id')->on('users')->cascadeOnDelete();
            $table->foreign('room_id')->references('id')->on('rooms')->cascadeOnDelete();

            $table->string('status', 20)->default(InvitationStatus::Pending->value);
            $table->timestamp('expires_at');

            $table->timestamps();

            $table->index(['recipient_id', 'status']);
            $table->index(['sender_id', 'status']);
            $table->index('expires_at');
        });

        $kindList = "'" . implode("','", InvitationKind::values()) . "'";
        $statusList = "'" . implode("','", InvitationStatus::values()) . "'";

        DB::statement("ALTER TABLE invitations ADD CONSTRAINT invitations_kind_check CHECK (kind IN ($kindList))");
        DB::statement("ALTER TABLE invitations ADD CONSTRAINT invitations_status_check CHECK (status IN ($statusList))");
        DB::statement('ALTER TABLE invitations ADD CONSTRAINT invitations_not_self_check CHECK (sender_id <> recipient_id)');
        DB::statement("ALTER TABLE invitations ADD CONSTRAINT invitations_room_kind_check CHECK ((kind = 'room') = (room_id IS NOT NULL))");
    }

    public function down(): void
    {
        Schema::dropIfExists('invitations');
    }
};
