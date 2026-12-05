<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The sending window can open at a quarter of an hour.
 *
 * `jornada_inicio` and `jornada_fin` hold WHOLE HOURS (8 and 16). The
 * pilot asked for the window to open at 7:30, and an hour column cannot
 * say that.
 *
 * The hour column keeps meaning "hour": the minutes come in their own
 * column. Changing the meaning of an existing column would silently
 * break whoever reads it next (a value of 8 would become 8 minutes), and
 * an added column with a default of 0 leaves every existing account,
 * every seeder and every test exactly as it was: the window opens on the
 * hour, as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('frio_cuenta_correo', 'jornada_inicio_min')) {
            Schema::table('frio_cuenta_correo', function (Blueprint $table) {
                $table->unsignedTinyInteger('jornada_inicio_min')
                    ->default(0)
                    ->after('jornada_inicio');

                $table->unsignedTinyInteger('jornada_fin_min')
                    ->default(0)
                    ->after('jornada_fin');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('frio_cuenta_correo', 'jornada_inicio_min')) {
            Schema::table('frio_cuenta_correo', function (Blueprint $table) {
                $table->dropColumn(['jornada_inicio_min', 'jornada_fin_min']);
            });
        }
    }
};
