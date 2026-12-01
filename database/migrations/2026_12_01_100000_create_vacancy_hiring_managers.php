<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * EA-1 (T-03): which hiring managers review which role. A hiring manager (the HIRING_MANAGER grant) sees the roles they are
 * named on and nothing else; recruiters and HR admins see every role. Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vacancy_hiring_managers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('vacancy_id')->constrained('vacancies')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['vacancy_id', 'user_id']);
            $table->index(['team_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vacancy_hiring_managers');
    }
};
