<?php

namespace Tests\Feature\UseCases;

use App\Application\UseCases\Entidad\StoreEntidadUseCase;
use App\Empresas\Infrastructure\Jobs\EnriquecerEmpresaJob;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * PR5 of `complementar-entidad` — the enrichment hook fires when an entity
 * is created with a domain.
 *
 * `DatabaseTruncation` (not `RefreshDatabase`): the job is dispatched with
 * `afterCommit()`, and `RefreshDatabase` wraps every test in a transaction
 * that is never committed — the dispatch would never happen.
 */
class EnriquecerDispatchOnStoreTest extends TestCase
{
    use DatabaseTruncation;

    private function data(?string $dominio): array
    {
        return array_filter([
            'tipo_persona' => 'Juridica',
            'tipo_id' => 'NIT',
            'identificacion' => '900123456',
            'nombre' => 'Tecnoinnsoft SAS',
            'dominio' => $dominio,
            'estado' => 'Activo',
        ], static fn ($value) => $value !== null);
    }

    #[Test]
    public function it_dispatches_the_job_when_the_entity_has_a_domain(): void
    {
        Queue::fake();

        $useCase = app(StoreEntidadUseCase::class);
        $entidad = $useCase->execute($this->data('tecnoinnsoft.com'));

        Queue::assertPushed(EnriquecerEmpresaJob::class, function (EnriquecerEmpresaJob $job) use ($entidad) {
            return $job->entidadId === (int) $entidad->id && $job->dominio === 'tecnoinnsoft.com';
        });
    }

    #[Test]
    public function it_does_not_dispatch_the_job_without_a_domain(): void
    {
        Queue::fake();

        $useCase = app(StoreEntidadUseCase::class);
        $useCase->execute($this->data(null));

        Queue::assertNothingPushed();
    }
}
