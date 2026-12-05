<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether the company has a technology (TIC) area.
 *
 * The pilot of tecnoinnsoft.com targets the companies that do NOT have one:
 * they are the ones that can get the most out of a digital maturity
 * diagnostic.
 *
 * There is no public source that says whether a company has a TIC area, so
 * the column is a DERIVED value with three states:
 *
 *   - 'si'         — there is evidence (the activity is IT, or a contact
 *                    holds a TIC role). The company is out of the pilot.
 *   - 'no'         — a person confirmed it in the directory.
 *   - 'desconocido' — no evidence either way.
 *
 * The pilot audience is 'no' or 'desconocido'; the front lets the team
 * correct it. The column lives in `entidad` (NOT a new table): it is a
 * property of the company, next to its size.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('entidad', 'area_tic')) {
            Schema::table('entidad', function (Blueprint $table) {
                $table->string('area_tic', 20)->nullable()->after('estado_registro');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('entidad', 'area_tic')) {
            Schema::table('entidad', function (Blueprint $table) {
                $table->dropColumn('area_tic');
            });
        }
    }
};
