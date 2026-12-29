<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * EA-2 (F-12): at most one live offer per application, and at most one open swap offer per shift and person, held by the
 * database (partial unique indexes on SQLite and PostgreSQL; on MariaDB, which has none, a column that holds a value only
 * while the offer is open). Additive. If existing rows already break a rule, that index is
 * skipped and logged rather than failing the deploy; the application-level check still applies.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            Schema::table('offers', function (Blueprint $table) {
                $table->unsignedBigInteger('live_application_id')->virtualAs("if(status in ('draft', 'sent'), application_id, null)")->invisible();
                $table->unique('live_application_id', 'offers_one_live_per_application');
            });
            Schema::table('shift_swaps', function (Blueprint $table) {
                $table->unsignedBigInteger('open_shift_id')->virtualAs("if(status in ('offered', 'accepted'), shift_id, null)")->invisible();
                $table->unique(['open_shift_id', 'from_employee_id'], 'shift_swaps_one_open_per_shift_and_person');
            });

            return;
        }

        if (! in_array(DB::getDriverName(), ['sqlite', 'pgsql'], true)) {
            return;
        }

        $this->partialUnique('offers', 'offers_one_live_per_application', 'application_id', "status in ('draft', 'sent')");
        $this->partialUnique('shift_swaps', 'shift_swaps_one_open_per_shift_and_person', 'shift_id, from_employee_id', "status in ('offered', 'accepted')");
    }

    public function down(): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            Schema::table('shift_swaps', function (Blueprint $table) {
                $table->dropUnique('shift_swaps_one_open_per_shift_and_person');
                $table->dropColumn('open_shift_id');
            });
            Schema::table('offers', function (Blueprint $table) {
                $table->dropUnique('offers_one_live_per_application');
                $table->dropColumn('live_application_id');
            });

            return;
        }

        DB::statement('DROP INDEX IF EXISTS offers_one_live_per_application');
        DB::statement('DROP INDEX IF EXISTS shift_swaps_one_open_per_shift_and_person');
    }

    private function partialUnique(string $table, string $name, string $columns, string $where): void
    {
        if (! Schema::hasTable($table)) {
            return;
        }

        $clash = DB::selectOne("select count(*) as n from (select 1 from {$table} where {$where} group by {$columns} having count(*) > 1) as dupes");

        if ((int) ($clash->n ?? 0) > 0) {
            Log::warning("Index {$name} skipped: existing rows break the rule; the application check still applies.");

            return;
        }

        DB::statement("CREATE UNIQUE INDEX IF NOT EXISTS {$name} ON {$table} ({$columns}) WHERE {$where}");
    }
};
