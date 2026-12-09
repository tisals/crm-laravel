<?php

namespace Tests\Unit\Models;

use App\Models\Entidad;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * PR1 of `complementar-entidad` — the enrichment columns of `entidad`.
 *
 * The enrichment completes the entity's OWN row: there is no annex table.
 * These tests pin the contract the pipeline relies on — the casts, the
 * lifecycle default and the tax id being free of the UNIQUE index.
 */
class EntidadEnrichmentColumnsTest extends TestCase
{
    use RefreshDatabase;

    private function makeEntidad(string $identificacion, string $nombre): Entidad
    {
        return Entidad::create([
            'tipo_persona' => 'Juridica',
            'tipo_id' => 'NIT',
            'identificacion' => $identificacion,
            'nombre' => $nombre,
        ]);
    }

    #[Test]
    public function enrichment_status_defaults_to_pending(): void
    {
        $entidad = $this->makeEntidad('900123456-1', 'Default S.A.S.');

        $this->assertSame('pending', $entidad->enrichment_status);
    }

    #[Test]
    public function enriquecido_at_is_cast_to_carbon_datetime(): void
    {
        $entidad = $this->makeEntidad('900123456-2', 'Datetime S.A.S.');

        $entidad->forceFill([
            'enriquecido_at' => '2026-10-02 12:34:56',
            'enrichment_status' => 'enriched',
        ])->save();

        $entidad = $entidad->fresh();

        $this->assertInstanceOf(\Illuminate\Support\Carbon::class, $entidad->enriquecido_at);
        $this->assertSame('2026-10-02 12:34:56', $entidad->enriquecido_at->format('Y-m-d H:i:s'));
    }

    #[Test]
    public function ciiu_codigos_is_cast_to_an_array(): void
    {
        $entidad = $this->makeEntidad('900123456-3', 'Ciius S.A.S.');

        $entidad->forceFill([
            'ciiu_codigo' => '6202',
            'ciiu_codigos' => ['6202', '5310', '4741'],
        ])->save();

        $this->assertSame(['6202', '5310', '4741'], $entidad->fresh()->ciiu_codigos);
    }

    #[Test]
    public function candidatos_json_is_cast_to_an_array(): void
    {
        $entidad = $this->makeEntidad('900123456-4', 'Candidatos S.A.S.');

        $entidad->forceFill([
            'enrichment_status' => 'needs_selection',
            'candidatos_json' => [
                ['razon_social' => 'ACME S.A.S.', 'nit' => '900'],
            ],
        ])->save();

        $candidatos = $entidad->fresh()->candidatos_json;

        $this->assertIsArray($candidatos);
        $this->assertSame('ACME S.A.S.', $candidatos[0]['razon_social']);
    }

    #[Test]
    public function the_tax_id_of_the_registry_is_not_unique(): void
    {
        // The same company appears as several entities (33 tax ids are
        // already shared, one of them by 7 entities), so `nit` must accept
        // duplicates while `identificacion` stays unique.
        $primera = $this->makeEntidad('900123456-5', 'Marca A S.A.S.');
        $segunda = $this->makeEntidad('900123456-6', 'Marca B S.A.S.');

        $primera->forceFill(['nit' => '901043004'])->save();
        $segunda->forceFill(['nit' => '901043004'])->save();

        $this->assertSame('901043004', $primera->fresh()->nit);
        $this->assertSame('901043004', $segunda->fresh()->nit);
    }

    #[Test]
    public function the_enrichment_columns_are_out_of_mass_assignment_reach(): void
    {
        // A generic `PUT /entidad/{id}` must not be able to overwrite the
        // data the registry resolved.
        $entidad = $this->makeEntidad('900123456-7', 'Mass S.A.S.');

        $entidad->forceFill(['nit' => '901222067'])->save();

        $entidad->fill(['nit' => '999999999'])->save();

        $this->assertSame('901222067', $entidad->fresh()->nit);
    }
}
