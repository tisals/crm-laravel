<?php

namespace App\Application\UseCases\Entidad;

use App\Domain\Repositories\EntidadRepositoryInterface;
use App\Infrastructure\Webhook\EntidadesSnapshotEmitter;
use App\Traits\DispatchesEnrichment;

/**
 * PR5 of `complementar-entidad` — the enrichment hook fires after the
 * entity is created, so an entity that lands with a domain gets its
 * complement data without anyone asking for it.
 */
class StoreEntidadUseCase
{
    use DispatchesEnrichment;

    public function __construct(
        private EntidadRepositoryInterface $repository,
        private EntidadesSnapshotEmitter $snapshotEmitter,
    ) {}

    public function execute(array $data): mixed
    {
        $entidad = $this->repository->create($data);

        // Push to Mercurio's CQRS mirror (Contract B). The emitter is
        // fail-soft: a webhook problem never blocks the write.
        $this->snapshotEmitter->emit((int) $entidad->id, 'created');

        $this->dispatchEnrichment($entidad);

        return $entidad;
    }
}
