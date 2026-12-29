<?php

use App\Support\Hr\SensitiveDataProtector;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Encrypts existing employee email/phone and leave reasons in place, fills the email
 * blind index, then adds the uniqueness the encrypted columns cannot enforce:
 *   - one active employee per (team, email_hash)
 *   - one active employee per (team, linked user)
 * Both are partial indexes (active rows only) so a soft-deleted record never blocks a
 * new one; partial unique indexes exist on PostgreSQL and SQLite. MariaDB has none: there
 * a column of its own holds the value while the record is active, and that one is unique.
 *
 * Idempotent: re-running changes nothing (see SensitiveDataProtector).
 */
return new class extends Migration
{
    public function up(): void
    {
        (new SensitiveDataProtector)->run();

        // The same account cannot be linked to two employees of one team. Keep the oldest.
        $dupes = DB::table('employees')
            ->select('team_id', 'user_id', DB::raw('MIN(id) as keep_id'))
            ->whereNotNull('user_id')->whereNull('deleted_at')
            ->groupBy('team_id', 'user_id')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        foreach ($dupes as $dupe) {
            DB::table('employees')
                ->where('team_id', $dupe->team_id)->where('user_id', $dupe->user_id)
                ->whereNull('deleted_at')->where('id', '!=', $dupe->keep_id)
                ->update(['user_id' => null]);
        }

        if (in_array(DB::getDriverName(), ['sqlite', 'pgsql'], true)) {
            DB::statement('CREATE UNIQUE INDEX employees_team_email_hash_unique ON employees (team_id, email_hash) WHERE email_hash IS NOT NULL AND deleted_at IS NULL');
            DB::statement('CREATE UNIQUE INDEX employees_team_user_unique ON employees (team_id, user_id) WHERE user_id IS NOT NULL AND deleted_at IS NULL');
        }

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            Schema::table('employees', function (Blueprint $table) {
                $table->string('active_email_hash', 64)->virtualAs('if(deleted_at is null, email_hash, null)')->invisible();
                $table->unsignedBigInteger('active_user_id')->virtualAs('if(deleted_at is null, user_id, null)')->invisible();
                $table->unique(['active_email_hash', 'team_id'], 'employees_team_email_hash_unique');
                $table->unique(['active_user_id', 'team_id'], 'employees_team_user_unique');
            });
        }
    }

    public function down(): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            Schema::table('employees', function (Blueprint $table) {
                $table->dropUnique('employees_team_email_hash_unique');
                $table->dropUnique('employees_team_user_unique');
                $table->dropColumn(['active_email_hash', 'active_user_id']);
            });

            return;
        }

        DB::statement('DROP INDEX IF EXISTS employees_team_email_hash_unique');
        DB::statement('DROP INDEX IF EXISTS employees_team_user_unique');
    }
};
