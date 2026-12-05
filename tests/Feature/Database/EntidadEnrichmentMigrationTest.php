<?php

namespace Tests\Feature\Database;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `complementar-entidad` — the consolidation of the enrichment INTO
 * `entidad`.
 *
 * The annex table `entidad_enriquecimiento` duplicated data that `entidad`
 * already carried and put the company's public data one step away from the
 * record the front reads. These tests pin the end state:
 *
 *   - `entidad` carries the enrichment columns;
 *   - `entidad.nit` is NOT unique (the same company is several entities);
 *   - the annex table is gone.
 *
 * They run after `RefreshDatabase` migrates the full schema, so they assert
 * the END STATE of the migration suite.
 */
class EntidadEnrichmentMigrationTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function entidad_carries_the_enrichment_columns(): void
    {
        $expected = [
            'nit',
            'ciiu_codigo',
            'ciiu_codigos',
            'clase_riesgo_ul_num',
            'clase_riesgo_ul_desc',
            'sector_economico',
            'camara_comercio',
            'matricula',
            'fuente_enriquecimiento',
            'enriquecido_at',
            'enrichment_status',
            'candidatos_json',
        ];

        foreach ($expected as $column) {
            $this->assertTrue(
                Schema::hasColumn('entidad', $column),
                "Expected column '{$column}' in entidad"
            );
        }
    }

    #[Test]
    public function the_annex_table_is_gone(): void
    {
        $this->assertFalse(
            Schema::hasTable('entidad_enriquecimiento'),
            'Expected the entidad_enriquecimiento annex table to be dropped.'
        );
    }

    #[Test]
    public function the_tax_id_column_is_indexed_but_not_unique(): void
    {
        $indexes = collect(Schema::getIndexes('entidad'));

        $nitIndex = $indexes->first(
            static fn (array $i): bool => in_array('nit', $i['columns'] ?? [], true)
        );

        $this->assertNotNull($nitIndex, 'Expected an index on entidad.nit.');
        $this->assertFalse(
            ($nitIndex['unique'] ?? false) === true,
            'entidad.nit must NOT be unique: the same company is several entities.'
        );
    }

    #[Test]
    public function identificacion_keeps_its_unique_constraint(): void
    {
        $indexes = collect(Schema::getIndexes('entidad'));

        $hasUniqueOnIdentificacion = $indexes->contains(static function (array $i): bool {
            return ($i['unique'] ?? false) === true
                && in_array('identificacion', $i['columns'] ?? [], true);
        });

        $this->assertTrue(
            $hasUniqueOnIdentificacion,
            'Expected the UNIQUE index on entidad.identificacion to stay.'
        );
    }

    #[Test]
    public function cantidad_empleados_column_is_present_on_entidad(): void
    {
        $this->assertTrue(
            Schema::hasColumn('entidad', 'cantidad_empleados'),
            'Expected column cantidad_empleados in entidad'
        );
    }
}
