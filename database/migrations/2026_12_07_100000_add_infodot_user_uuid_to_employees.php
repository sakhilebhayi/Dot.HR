<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * R-81: the InfoDot person reference on an employee record, the same value as the linked account's (users.infodot_user_uuid),
 * so Dot Connect can name the person a record is about without going through the local user id. Kept in step by the models
 * (Employee's saving hook, User's saved hook). Additive: nullable and indexed, not unique (one person may have a record in
 * several companies). Nothing is backfilled and no existing row changes: records already linked get the reference the next
 * time their link or their account's InfoDot link is saved, or by a backfill the owner approves.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('employees', 'infodot_user_uuid')) {
            Schema::table('employees', function (Blueprint $table) {
                // InfoDot's own id is compared letter for letter, as on SQLite.
                $table->string('infodot_user_uuid', 64)->nullable()->index()
                    ->collation(in_array(DB::getDriverName(), ['mysql', 'mariadb'], true) ? 'utf8mb4_bin' : null);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('employees', 'infodot_user_uuid')) {
            Schema::table('employees', function (Blueprint $table) {
                $table->dropIndex(['infodot_user_uuid']);
                $table->dropColumn('infodot_user_uuid');
            });
        }
    }
};
