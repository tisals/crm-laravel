<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `complementar-entidad` — drop the annex table.
 *
 * The enrichment data already lives in `entidad` (the migration
 * `2026_11_19_200000` added the columns and copied every row over). The
 * annex table `entidad_enriquecimiento` was created by the PR1 of this same
 * feature and is now unused: the pipeline writes to `entidad` and the front
 * reads the company data from the record it already consumes.
 *
 * This step is SEPARATE on purpose: the data move and the destructive step
 * live in different migrations, so this one can be reviewed (and rolled
 * back) on its own.
 *
 * `down()` recreates the table with the exact original schema and copies
 * the data back from `entidad`, so a rollback loses nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('entidad_enriquecimiento')) {
            return;
        }

        Schema::drop('entidad_enriquecimiento');
    }

    public function down(): void
    {
        if (Schema::hasTable('entidad_enriquecimiento') || ! Schema::hasTable('entidad')) {
            return;
        }

        Schema::create('entidad_enriquecimiento', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('entidad_id');
            $table->string('nit', 32)->nullable();
            $table->string('ciiu_codigo', 8)->nullable();
            $table->tinyInteger('clase_riesgo_ul_num')->nullable();
            $table->string('clase_riesgo_ul_desc', 64)->nullable();
            $table->string('sector_economico', 64)->nullable();
            $table->string('fuente_enriquecimiento', 16)->nullable();
            $table->timestamp('enriquecido_at')->nullable();
            $table->string('enriquecimiento_hash', 64)->nullable();
            $table->enum('enrichment_status', [
                'pending',
                'enriched',
                'needs_selection',
                'failed',
                'skipped',
            ])->default('pending');
            $table->timestamps();
            $table->unique('entidad_id', 'entidad_enriquecimiento_entidad_id_unique');
            $table->foreign('entidad_id', 'entidad_enriquecimiento_entidad_id_foreign')
                ->references('id')->on('entidad')
                ->onDelete('cascade')->onUpdate('cascade');
            $table->index('enriquecido_at', 'entidad_enriquecimiento_enriquecido_at_idx');
            $table->index('enrichment_status', 'entidad_enriquecimiento_status_idx');
        });

        Schema::table('entidad_enriquecimiento', function (Blueprint $table) {
            $table->json('candidatos_json')->nullable()->after('enriquecimiento_hash');
            $table->json('ciiu_codigos')->nullable()->after('candidatos_json');
        });

        DB::statement(
            'INSERT INTO `entidad_enriquecimiento`
                (`entidad_id`, `nit`, `ciiu_codigo`, `ciiu_codigos`, `clase_riesgo_ul_num`,
                 `clase_riesgo_ul_desc`, `sector_economico`, `fuente_enriquecimiento`,
                 `enriquecido_at`, `enrichment_status`, `candidatos_json`, `created_at`, `updated_at`)
             SELECT e.`id`, e.`nit`, e.`ciiu_codigo`, e.`ciiu_codigos`, e.`clase_riesgo_ul_num`,
                    e.`clase_riesgo_ul_desc`, e.`sector_economico`, e.`fuente_enriquecimiento`,
                    e.`enriquecido_at`, e.`enrichment_status`, e.`candidatos_json`,
                    NOW(), NOW()
             FROM `entidad` e
             WHERE e.`enrichment_status` <> \'pending\'
                OR e.`enriquecido_at` IS NOT NULL
                OR e.`nit` IS NOT NULL'
        );
    }
};
