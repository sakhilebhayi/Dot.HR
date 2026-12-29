<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Knowledge to execution, Phase 3 (work contract 0.4.1): a step of a business process in InfoDot that is done here as an
 * onboarding or offboarding checklist. One row per InfoDot step; the source is unique, so the same step sent twice finds the
 * checklist already started. Several steps may point at one checklist. The checklist also records who finished it, so
 * InfoDot can say who closed the step.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('infodot_work', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained('teams')->cascadeOnDelete();
            // InfoDot's own reference is compared letter for letter, as on SQLite.
            $table->string('source', 120)->unique()
                ->collation(in_array(DB::getDriverName(), ['mysql', 'mariadb'], true) ? 'utf8mb4_bin' : null);
            // Null once the checklist itself is gone: reported to InfoDot as cancelled.
            $table->foreignId('lifecycle_checklist_id')->nullable()->constrained()->nullOnDelete();
            $table->string('link', 500)->nullable();
            $table->string('context', 255)->nullable();
            $table->timestamps();
            $table->index('lifecycle_checklist_id');
        });

        Schema::table('lifecycle_checklists', function (Blueprint $table) {
            $table->foreignId('finished_by')->nullable()->after('completed_at')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('lifecycle_checklists', function (Blueprint $table) {
            $table->dropConstrainedForeignId('finished_by');
        });

        Schema::dropIfExists('infodot_work');
    }
};
