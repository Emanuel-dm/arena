<?php

declare(strict_types=1);

use App\Domain\Social\Enums\ReportCategory;
use App\Domain\Social\Enums\ReportStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_reports', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->uuid('reporter_id')->nullable();
            $table->uuid('reported_id');
            $table->uuid('evidence_message_id')->nullable();
            $table->uuid('resolved_by')->nullable();

            $table->foreign('reporter_id')->references('id')->on('users')->nullOnDelete();
            $table->foreign('reported_id')->references('id')->on('users')->cascadeOnDelete();
            $table->foreign('evidence_message_id')->references('id')->on('chat_messages')->nullOnDelete();
            $table->foreign('resolved_by')->references('id')->on('users')->nullOnDelete();

            $table->string('category', 20);
            $table->text('notes')->nullable();
            $table->string('status', 20)->default(ReportStatus::Open->value);

            $table->timestamps();

            $table->index(['reported_id', 'status']);
            $table->index(['reporter_id', 'status']);
            $table->index('status');
        });

        $categoryList = "'" . implode("','", ReportCategory::values()) . "'";
        $statusList = "'" . implode("','", ReportStatus::values()) . "'";

        DB::statement("ALTER TABLE user_reports ADD CONSTRAINT user_reports_category_check CHECK (category IN ($categoryList))");
        DB::statement("ALTER TABLE user_reports ADD CONSTRAINT user_reports_status_check CHECK (status IN ($statusList))");
        DB::statement('ALTER TABLE user_reports ADD CONSTRAINT user_reports_not_self_check CHECK (reporter_id IS NULL OR reporter_id <> reported_id)');
        DB::statement('ALTER TABLE user_reports ADD CONSTRAINT user_reports_notes_length_check CHECK (notes IS NULL OR char_length(notes) <= 2000)');
    }

    public function down(): void
    {
        Schema::dropIfExists('user_reports');
    }
};
