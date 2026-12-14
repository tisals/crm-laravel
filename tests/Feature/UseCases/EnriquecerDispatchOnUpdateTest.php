<?php

namespace Tests\Feature\UseCases;

use App\Application\UseCases\Entidad\UpdateEntidadUseCase;
use App\Empresas\Infrastructure\Jobs\EnriquecerEmpresaJob;
use App\Models\Entidad;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * PR5 of `complementar-entidad` — the enrichment hook fires when the
 * entity's domain CHANGES. An update that touches anything else does not
 * re-run the lookup.
 */
class EnriquecerDispatchOnUpdateTest extends TestCase
{
    use RefreshDatabase;

    private function makeEntidad(?string $dominio = 'tecnoinnsoft.com'): Entidad
    {
        return Entidad::create([
            'tipo_persona' => 'Juridica',
            'tipo_id' => 'NIT',
            'identificacion' => '900123456',
            'nombre' => 'Tecnoinnsoft SAS',
            'dominio' => $dominio,
            'estado' => 'Activo',
        ]);
    }

    #[Test]
    public function it_dispatches_the_job_when_the_domain_changes(): void
    {
        Queue::fake();
        $entidad = $this->makeEntidad();

        $useCase = app(UpdateEntidadUseCase::class);
        $useCase->execute($entidad->id, ['dominio' => 'tecnologico.com']);

        Queue::assertPushed(EnriquecerEmpresaJob::class, function (EnriquecerEmpresaJob $job) use ($entidad) {
            return $job->entidadId === $entidad->id && $job->termino === 'tecnologico.com';
        });
    }

    #[Test]
    public function it_does_not_dispatch_the_job_when_another_field_changes(): void
    {
        Queue::fake();
        $entidad = $this->makeEntidad();

        $useCase = app(UpdateEntidadUseCase::class);
        $useCase->execute($entidad->id, ['estado' => 'Prospecto']);

        // The registry lookup must not run again. The Mercurio mirror
        // webhook is a different channel and IS expected on this write, so
        // the assertion targets the enrichment job instead of "no job at
        // all" — the previous wording only held because no other channel
        // pushed from this use case.
        Queue::assertNotPushed(EnriquecerEmpresaJob::class);
    }

    #[Test]
    public function it_dispatches_the_job_when_the_legal_name_changes(): void
    {
        // The registry matches companies by NAME, so a new legal name is
        // another company (or at least another lookup): the enrichment has
        // to run again.
        Queue::fake();
        $entidad = $this->makeEntidad();

        $useCase = app(UpdateEntidadUseCase::class);
        $useCase->execute($entidad->id, ['nombre' => 'Tecnoinnsoft S.A.S.']);

        Queue::assertPushed(EnriquecerEmpresaJob::class, function (EnriquecerEmpresaJob $job) use ($entidad) {
            return $job->entidadId === $entidad->id && $job->termino === 'Tecnoinnsoft S.A.S.';
        });
    }

    #[Test]
    public function it_dispatches_the_job_again_when_the_same_domain_is_written(): void
    {
        // The trigger is the payload, not a before/after comparison: writing
        // the same domain again re-queues the job, and the enrichment cache
        // (keyed by domain) absorbs the redundant lookup.
        Queue::fake();
        $entidad = $this->makeEntidad();

        $useCase = app(UpdateEntidadUseCase::class);
        $useCase->execute($entidad->id, ['dominio' => 'tecnoinnsoft.com']);

        Queue::assertPushed(EnriquecerEmpresaJob::class, function (EnriquecerEmpresaJob $job) use ($entidad) {
            return $job->entidadId === $entidad->id && $job->termino === 'tecnoinnsoft.com';
        });
    }
}
