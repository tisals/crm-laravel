<?php

namespace Tests\Unit\Domain\Entities;

use App\Domain\Entities\Entidad;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The domain entity carries the company's public data.
 *
 * `GET /api/v1/entidad/{id}` serializes THIS object (the controller puts
 * it in the response as-is), so a field that is missing here is a field
 * the front never sees — which is exactly what happened with the whole
 * enrichment: the listing showed the columns (it serializes the models)
 * and the detail did not (it serializes this entity).
 */
class EntidadEnriquecimientoTest extends TestCase
{
    private function payload(): array
    {
        return [
            'id' => 42,
            'tipo_persona' => 'Juridica',
            'tipo_id' => 'NIT',
            'identificacion' => '900123456',
            'nombre' => 'ACME S.A.S.',
            'nombre_comercial' => 'ACME',
            'estado' => 'Cliente',
            'nit' => '901222067',
            'ciiu_codigo' => '8220',
            'ciiu_codigos' => ['8220', '8299', '4741'],
            'clase_riesgo_ul_num' => 4,
            'clase_riesgo_ul_desc' => 'IV',
            'sector_economico' => 'Terciario',
            'camara_comercio' => 'BARRANQUILLA',
            'matricula' => '857999',
            'sigla' => 'ACME',
            'tipo_sociedad' => 'SOCIEDAD COMERCIAL',
            'organizacion_juridica' => 'SOCIEDADES POR ACCIONES SIMPLIFICADAS SAS',
            'fuente_enriquecimiento' => 'rues',
            'enriquecido_at' => '2026-11-19T20:38:23.000000Z',
            'enrichment_status' => 'enriched',
        ];
    }

    #[Test]
    public function it_carries_the_enrichment_data(): void
    {
        $entidad = Entidad::fromArray($this->payload());

        $this->assertSame('901222067', $entidad->nit);
        $this->assertSame('8220', $entidad->ciiu_codigo);
        $this->assertSame(['8220', '8299', '4741'], $entidad->ciiu_codigos);
        $this->assertSame(4, $entidad->clase_riesgo_ul_num);
        $this->assertSame('IV', $entidad->clase_riesgo_ul_desc);
        $this->assertSame('Terciario', $entidad->sector_economico);
        $this->assertSame('BARRANQUILLA', $entidad->camara_comercio);
        $this->assertSame('857999', $entidad->matricula);
        $this->assertSame('ACME', $entidad->sigla);
        $this->assertSame('SOCIEDAD COMERCIAL', $entidad->tipo_sociedad);
        $this->assertSame(
            'SOCIEDADES POR ACCIONES SIMPLIFICADAS SAS',
            $entidad->organizacion_juridica
        );
        $this->assertSame('rues', $entidad->fuente_enriquecimiento);
        $this->assertSame('2026-11-19T20:38:23.000000Z', $entidad->enriquecido_at);
        $this->assertSame('enriched', $entidad->enrichment_status);
    }

    #[Test]
    public function it_serializes_the_enrichment_data(): void
    {
        $array = Entidad::fromArray($this->payload())->toArray();

        foreach ([
            'nit', 'ciiu_codigo', 'ciiu_codigos', 'clase_riesgo_ul_num',
            'clase_riesgo_ul_desc', 'sector_economico', 'camara_comercio',
            'matricula', 'sigla', 'tipo_sociedad', 'organizacion_juridica',
            'fuente_enriquecimiento', 'enriquecido_at', 'enrichment_status',
        ] as $campo) {
            $this->assertArrayHasKey($campo, $array, "falta el campo {$campo}");
        }

        $this->assertSame('901222067', $array['nit']);
        $this->assertSame('enriched', $array['enrichment_status']);
    }

    #[Test]
    public function an_entity_without_enrichment_still_builds(): void
    {
        // The columns exist but are empty: the entity must not explode.
        $entidad = Entidad::fromArray([
            'id' => 1,
            'tipo_persona' => 'Juridica',
            'nombre' => 'SIN DATOS S.A.S.',
        ]);

        $this->assertNull($entidad->nit);
        $this->assertNull($entidad->ciiu_codigo);
        $this->assertSame([], $entidad->ciiu_codigos);
        $this->assertNull($entidad->clase_riesgo_ul_num);
        $this->assertNull($entidad->enrichment_status);
    }
}
