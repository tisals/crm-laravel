<?php

namespace Tests\Feature\UseCases;

use App\Application\UseCases\Entidad\UpdateEntidadUseCase;
use App\Empresas\Infrastructure\Jobs\EnriquecerEmpresaJob;
use App\Models\Entidad;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * PR5 of `complementar-entidad` — the enrichment hook fires when the
 * entity's domain CHANGES. An update that touches anything else does not
 * re-run the lookup.
 *
 * `DatabaseTruncation` (not `RefreshDatabase`): the job is dispatched with
 * `afterCommit()`, and `RefreshDatabase` wraps every test in a transaction
 * that is never committed — the dispatch would never happen.
 */
class EnriquecerDispatchOnUpdateTest extends TestCase
{
    use DatabaseTruncation;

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
            return $job->entidadId === $entidad->id && $job->dominio === 'tecnologico.com';
        });
    }

    #[Test]
    public function it_does_not_dispatch_the_job_when_another_field_changes(): void
    {
        Queue::fake();
        $entidad = $this->makeEntidad();

        $useCase = app(UpdateEntidadUseCase::class);
        $useCase->execute($entidad->id, ['nombre' => 'Tecnoinnsoft S.A.S.']);

        Queue::assertNothingPushed();
    }

    #[Test]
    public function it_does_not_dispatch_the_job_when_the_same_domain_is_written_again(): void
    {
        Queue::fake();
        $entidad = $this->makeEntidad();

        $useCase = app(UpdateEntidadUseCase::class);
        $useCase->execute($entidad->id, ['dominio' => 'tecnoinnsoft.com']);

        Queue::assertNothingPushed();
    }
}
