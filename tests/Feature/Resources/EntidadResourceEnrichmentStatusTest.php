<?php

namespace Tests\Feature\Resources;

use App\Http\Resources\EntidadResource;
use App\Models\Entidad;
use App\Models\EntidadEnriquecimiento;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * PR5 of `complementar-entidad` — `enrichment_status` on the entity
 * resource: 'pending' | 'enriched' | 'needs_selection' | 'failed'.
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
    public function it_is_pending_without_an_annex_row(): void
    {
        $entidad = $this->makeEntidad();

        $this->assertSame('pending', $this->statusOf($entidad));
    }

    #[Test]
    public function it_is_enriched_when_the_annex_carries_a_timestamp(): void
    {
        $entidad = $this->makeEntidad();

        EntidadEnriquecimiento::create([
            'entidad_id' => $entidad->id,
            'enrichment_status' => 'enriched',
            'enriquecido_at' => now(),
        ]);

        $this->assertSame('enriched', $this->statusOf($entidad->fresh()));
    }

    #[Test]
    public function it_is_failed_when_the_last_attempt_failed(): void
    {
        $entidad = $this->makeEntidad();

        EntidadEnriquecimiento::create([
            'entidad_id' => $entidad->id,
            'enrichment_status' => 'failed',
        ]);

        $this->assertSame('failed', $this->statusOf($entidad->fresh()));
    }

    #[Test]
    public function it_is_needs_selection_while_the_homonymia_decision_is_pending(): void
    {
        $entidad = $this->makeEntidad();

        EntidadEnriquecimiento::create([
            'entidad_id' => $entidad->id,
            'enrichment_status' => 'needs_selection',
            'candidatos_json' => '[]',
        ]);

        $this->assertSame('needs_selection', $this->statusOf($entidad->fresh()));
    }
}
