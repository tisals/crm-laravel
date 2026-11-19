<?php

namespace Tests\Feature\Resources;

use App\Http\Resources\EntidadResource;
use App\Models\Entidad;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * PR5 of `complementar-entidad` — `enrichment_status` on the entity
 * resource: 'pending' | 'enriched' | 'needs_selection' | 'failed'.
 *
 * The status lives in the entity's own column (there is no annex table).
 */
class EntidadResourceEnrichmentStatusTest extends TestCase
{
    use RefreshDatabase;

    private function makeEntidad(): Entidad
    {
        return Entidad::create([
            'tipo_persona' => 'Juridica',
            'tipo_id' => 'NIT',
            'identificacion' => '900123456',
            'nombre' => 'Tecnoinnsoft SAS',
            'dominio' => 'tecnoinnsoft.com',
            'estado' => 'Activo',
        ]);
    }

    private function statusOf(Entidad $entidad): string
    {
        $array = (new EntidadResource($entidad))->toArray(Request::create('/'));

        return (string) $array['enrichment_status'];
    }

    #[Test]
    public function it_is_pending_when_nothing_was_resolved(): void
    {
        $entidad = $this->makeEntidad();

        $this->assertSame('pending', $this->statusOf($entidad));
    }

    #[Test]
    public function it_is_enriched_when_the_entity_carries_a_timestamp(): void
    {
        $entidad = $this->makeEntidad();

        $entidad->forceFill([
            'enrichment_status' => 'enriched',
            'enriquecido_at' => now(),
        ])->save();

        $this->assertSame('enriched', $this->statusOf($entidad->fresh()));
    }

    #[Test]
    public function it_is_failed_when_the_last_attempt_failed(): void
    {
        $entidad = $this->makeEntidad();

        $entidad->forceFill(['enrichment_status' => 'failed'])->save();

        $this->assertSame('failed', $this->statusOf($entidad->fresh()));
    }

    #[Test]
    public function it_is_needs_selection_while_the_homonymia_decision_is_pending(): void
    {
        $entidad = $this->makeEntidad();

        $entidad->forceFill([
            'enrichment_status' => 'needs_selection',
            'candidatos_json' => [],
        ])->save();

        $this->assertSame('needs_selection', $this->statusOf($entidad->fresh()));
    }

    #[Test]
    public function it_exposes_the_public_company_data(): void
    {
        $entidad = $this->makeEntidad();

        $entidad->forceFill([
            'nit' => '901222067',
            'ciiu_codigo' => '6202',
            'ciiu_codigos' => ['6202', '5310'],
            'clase_riesgo_ul_num' => 4,
            'clase_riesgo_ul_desc' => 'IV',
            'sector_economico' => 'Terciario',
            'camara_comercio' => 'BARRANQUILLA',
            'matricula' => '857999',
            'fuente_enriquecimiento' => 'rues',
            'enrichment_status' => 'enriched',
            'enriquecido_at' => now(),
        ])->save();

        $array = (new EntidadResource($entidad->fresh()))->toArray(Request::create('/'));

        $this->assertSame('901222067', $array['nit']);
        $this->assertSame('6202', $array['ciiu_codigo']);
        $this->assertSame(['6202', '5310'], $array['ciiu_codigos']);
        $this->assertSame(4, $array['clase_riesgo_ul_num']);
        $this->assertSame('IV', $array['clase_riesgo_ul_desc']);
        $this->assertSame('Terciario', $array['sector_economico']);
        $this->assertSame('BARRANQUILLA', $array['camara_comercio']);
        $this->assertSame('857999', $array['matricula']);
        $this->assertSame('rues', $array['fuente_enriquecimiento']);
    }
}
