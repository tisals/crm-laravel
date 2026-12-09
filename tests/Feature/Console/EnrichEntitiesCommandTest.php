<?php

namespace Tests\Feature\Console;

use App\Console\Commands\EnrichEntitiesCommand;
use App\Models\Entidad;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `crm:enrich-entities` — the `--estado` filter.
 *
 * The directory's "retry the ones that failed" action: only the entities
 * in that state are re-queued.
 */
class EnrichEntitiesCommandTest extends TestCase
{
    use RefreshDatabase;

    private function makeEntidad(string $nombre, string $estado = 'pending'): Entidad
    {
        $entidad = Entidad::create([
            'tipo_persona' => 'Juridica',
            'tipo_id' => 'NIT',
            'identificacion' => '900'.random_int(100000, 999999),
            'nombre' => $nombre,
            'dominio' => 'acmein.com',
            'estado' => 'Activo',
        ]);

        $entidad->forceFill(['enrichment_status' => $estado])->save();

        return $entidad;
    }

    #[Test]
    public function it_only_picks_the_entities_in_the_given_state(): void
    {
        $fallida = $this->makeEntidad('FALLIDA S.A.S.', 'failed');
        $this->makeEntidad('PENDIENTE S.A.S.', 'pending');
        $this->makeEntidad('HECHA S.A.S.', 'enriched');

        $this->artisan(EnrichEntitiesCommand::class, [
            '--estado' => 'failed',
            '--dry-run' => true,
        ])
            ->expectsOutputToContain('#'.$fallida->id)
            ->doesntExpectOutputToContain('PENDIENTE S.A.S.')
            ->doesntExpectOutputToContain('HECHA S.A.S.')
            ->assertSuccessful();
    }

    #[Test]
    public function it_picks_the_pending_ones_by_default(): void
    {
        $pendiente = $this->makeEntidad('PENDIENTE S.A.S.', 'pending');
        $this->makeEntidad('HECHA S.A.S.', 'enriched');

        $this->artisan(EnrichEntitiesCommand::class, ['--dry-run' => true])
            ->expectsOutputToContain('#'.$pendiente->id)
            ->doesntExpectOutputToContain('HECHA S.A.S.')
            ->assertSuccessful();
    }
}
