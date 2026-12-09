<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The size band of the company, crossed with its risk class.
 *
 * The band is derived (it needs the standards of the public record AND the
 * risk class of the enrichment), so it is stored to keep the campaign's
 * filter cheap.
 *
 *   - 'hasta_10'   → up to 10 workers (risk class I-III)
 *   - 'hasta_50'   → from 11 to 50 workers (risk class I-III)
 *   - 'mayor_50'   → more than 50 workers (risk class I-III)
 *   - 'desconocido'→ the standards do not tell the size (risk class IV or V)
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('entidad', 'tamano_empresa')) {
            Schema::table('entidad', function (Blueprint $table) {
                $table->string('tamano_empresa', 20)->nullable()->after('sgrst_estandares');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('entidad', 'tamano_empresa')) {
            Schema::table('entidad', function (Blueprint $table) {
                $table->dropColumn('tamano_empresa');
            });
        }
    }
};
