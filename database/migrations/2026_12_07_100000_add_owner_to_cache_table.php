<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Laravel 10+ keeps the ATOMIC locks in the `cache` table itself, with
     * an `owner` column. This database was created with the old schema (the
     * `0001_01_01_000001_create_cache_table` migration: `key`, `value`,
     * `expiration`, plus a separate `cache_locks` table), so the insert of
     * the lock failed with "Unknown column 'owner'" and
     * `withoutOverlapping()` answered "the mutex exists" forever.
     *
     * The consequence was SILENT: the scheduler said "No scheduled commands
     * are ready to run" and every task with a mutex was skipped — the engine
     * of the cold campaigns among them, which is why the campaign of
     * 2026-12-07 only sent a hundred emails and then stopped.
     */
    public function up(): void
    {
        // The `owner` column: Laravel 10+ keeps the atomic locks in the
        // `cache` table itself.
        if (! Schema::hasColumn('cache', 'owner')) {
            Schema::table('cache', function (Blueprint $table) {
                $table->string('owner')->nullable()->after('value');
            });
        }

        // The `value` column has to admit NULL: the row of a lock carries
        // the key, the owner and the expiration, and NO value (with
        // `value` NOT NULL the insert of the lock fails and the mutex can
        // never be taken).
        if (Schema::hasColumn('cache', 'value')) {
            Schema::table('cache', function (Blueprint $table) {
                $table->mediumText('value')->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('cache', 'owner')) {
            Schema::table('cache', function (Blueprint $table) {
                $table->dropColumn('owner');
            });
        }
    }
};
