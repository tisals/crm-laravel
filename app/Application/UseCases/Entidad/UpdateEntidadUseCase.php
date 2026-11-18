<?php

namespace App\Application\UseCases\Entidad;

use App\Domain\Repositories\EntidadRepositoryInterface;
use App\Traits\DispatchesEnrichment;

/**
 * PR5 of `complementar-entidad` — the enrichment hook fires after the
 * entity's domain CHANGES. An update that touches anything else (name,
 * phone, logo…) does not re-run the lookup: the complement data of an
 * unchanged domain is already there.
 */
class UpdateEntidadUseCase
{
    use DispatchesEnrichment;

    public function __construct(
        private EntidadRepositoryInterface $repository,
    ) {}

    public function execute(int $id, array $data): mixed
    {
        $previousDominio = $this->dominioOf($this->repository->findById($id));

        $entidad = $this->repository->update($id, $data);

        $currentDominio = $this->dominioOf($entidad);

        if ($currentDominio !== null && $currentDominio !== $previousDominio) {
            $this->dispatchEnrichment($entidad);
        }

        return $entidad;
    }
}
