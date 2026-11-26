<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The size of the company, as the SG-SST published it.
 *
 * The registry of the Ministry applies a DIFFERENT set of standards
 * depending on the size of the company (and on its risk class): a company
 * with up to 50 workers of risk class I-III has 21 standards on its
 * public page. So the number of standards on the company's page is the
 * size band, read from the company's own public record.
 *
 * There is no national dataset with the headcount (each chamber of
 * commerce publishes its own, and Bogota and Medellin publish none), so
 * this is where the size comes from.
 *
 *   - `sgrst_url`         the public consultation of the company
 *   - `sgrst_estandares`  how many standards that page lists
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('entidad', 'sgrst_url')) {
            Schema::table('entidad', function (Blueprint $table) {
                $table->string('sgrst_url', 255)->nullable()->after('area_tic');
            });
        }

        if (! Schema::hasColumn('entidad', 'sgrst_estandares')) {
            Schema::table('entidad', function (Blueprint $table) {
                $table->unsignedSmallInteger('sgrst_estandares')->nullable()->after('sgrst_url');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('entidad', 'sgrst_estandares')) {
            Schema::table('entidad', function (Blueprint $table) {
                $table->dropColumn('sgrst_estandares');
            });
        }

        if (Schema::hasColumn('entidad', 'sgrst_url')) {
            Schema::table('entidad', function (Blueprint $table) {
                $table->dropColumn('sgrst_url');
            });
        }
    }
};
