<?php

namespace App\Application\UseCases\Entidad;

use App\Domain\Repositories\EntidadRepositoryInterface;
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
    ) {}

    public function execute(array $data): mixed
    {
        $entidad = $this->repository->create($data);

        $this->dispatchEnrichment($entidad);

        return $entidad;
    }
}
