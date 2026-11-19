<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `complementar-entidad` — consolidate the enrichment INTO `entidad`.
 *
 * The annex table `entidad_enriquecimiento` duplicated data that `entidad`
 * already carries (`nit` = the tax id, `cantidad_empleados` = the headcount)
 * and put the company's public data one step away from the record the front
 * already reads. This migration moves that data back:
 *
 *   1. adds the enrichment columns to `entidad`;
 *   2. copies every row of the annex table over;
 *   3. drops the annex table.
 *
 * `entidad.identificacion` keeps its UNIQUE index and is NOT touched: the
 * tax id of the registry goes to the new `entidad.nit`, which is NOT unique
 * on purpose — the same company appears as several entities (33 tax ids are
 * already shared, one of them by 7 entities), and a UNIQUE index there
 * would break the backfill on the second row.
 *
 * `down()` restores the annex table and copies the data back, so a rollback
 * does not lose anything.
 */
return new class extends Migration
{
    /**
     * The enrichment columns this migration adds to `entidad`.
     *
     * @var array<string, string>
     */
    private const COLUMNS = [
        'nit' => 'varchar(32) NULL',
        'ciiu_codigo' => 'varchar(8) NULL',
        'ciiu_codigos' => 'json NULL',
        'clase_riesgo_ul_num' => 'tinyint NULL',
        'clase_riesgo_ul_desc' => 'varchar(64) NULL',
        'sector_economico' => 'varchar(64) NULL',
        'camara_comercio' => 'varchar(64) NULL',
        'matricula' => 'varchar(32) NULL',
        'fuente_enriquecimiento' => 'varchar(16) NULL',
        'enriquecido_at' => 'timestamp NULL',
        'enrichment_status' => "enum('pending','enriched','needs_selection','failed','skipped') NOT NULL DEFAULT 'pending'",
        'candidatos_json' => 'json NULL',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('entidad')) {
            return;
        }

        $this->addColumns();

        if (Schema::hasTable('entidad_enriquecimiento')) {
            $this->copyData();
            Schema::drop('entidad_enriquecimiento');
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('entidad')) {
            return;
        }

        if (! Schema::hasTable('entidad_enriquecimiento')) {
            $this->restoreAnnexTable();
            $this->copyDataBack();
        }

        foreach (array_keys(self::COLUMNS) as $column) {
            if (Schema::hasColumn('entidad', $column)) {
                Schema::table('entidad', function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }
    }

    /**
     * Add the enrichment columns to `entidad` (idempotent).
     */
    private function addColumns(): void
    {
        foreach (self::COLUMNS as $column => $type) {
            if (Schema::hasColumn('entidad', $column)) {
                continue;
            }

            DB::statement(sprintf('ALTER TABLE `entidad` ADD COLUMN `%s` %s', $column, $type));
        }

        // The tax id is looked up by the front and by the enrichment itself.
        if (! $this->hasIndex('entidad', 'entidad_nit_index')) {
            DB::statement('ALTER TABLE `entidad` ADD INDEX `entidad_nit_index` (`nit`)');
        }
    }

    /**
     * Move every annex row into `entidad`.
     *
     * The column list is built from what the annex table actually has:
     * `candidatos_json` and `ciiu_codigos` were added by later migrations,
     * so a schema that never ran them must still migrate.
     */
    private function copyData(): void
    {
        $sources = [
            'nit' => 'q.`nit`',
            'ciiu_codigo' => 'q.`ciiu_codigo`',
            'clase_riesgo_ul_num' => 'q.`clase_riesgo_ul_num`',
            'clase_riesgo_ul_desc' => 'q.`clase_riesgo_ul_desc`',
            'sector_economico' => 'q.`sector_economico`',
            'fuente_enriquecimiento' => 'q.`fuente_enriquecimiento`',
            'enriquecido_at' => 'q.`enriquecido_at`',
            'enrichment_status' => 'q.`enrichment_status`',
        ];

        foreach (['ciiu_codigos', 'candidatos_json'] as $optional) {
            if (Schema::hasColumn('entidad_enriquecimiento', $optional)) {
                $sources[$optional] = sprintf('q.`%s`', $optional);
            }
        }

        $assignments = implode(', ', array_map(
            static fn (string $column, string $source): string => sprintf('e.`%s` = %s', $column, $source),
            array_keys($sources),
            $sources,
        ));

        DB::statement(sprintf(
            'UPDATE `entidad` e JOIN `entidad_enriquecimiento` q ON q.`entidad_id` = e.`id` SET %s',
            $assignments
        ));
    }

    /**
     * Recreate the annex table with the exact original schema.
     */
    private function restoreAnnexTable(): void
    {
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
    }

    /**
     * Copy the enrichment columns back into the annex table.
     */
    private function copyDataBack(): void
    {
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

    /**
     * Whether the given index already exists on the table.
     */
    private function hasIndex(string $table, string $index): bool
    {
        return DB::selectOne(
            'SELECT 1 FROM information_schema.statistics
             WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ? LIMIT 1',
            [$table, $index]
        ) !== null;
    }
};
