<?php

namespace App\Application\UseCases\Entidad;

use App\Domain\Repositories\EntidadRepositoryInterface;
use App\Traits\DispatchesEnrichment;

/**
 * PR5 of `complementar-entidad` — the enrichment hook fires after the
 * entity's domain is written.
 *
 * The trigger is the payload: when the update carries a domain, the entity's
 * complement data is stale and gets refreshed. Reading the PREVIOUS domain
 * to compare would go through the repository's read connection, which does
 * not see the row while the write is still inside a transaction — so the
 * comparison is not worth a cross-connection read. Writing the same domain
 * again is harmless: the enrichment is cached per domain.
 */
class UpdateEntidadUseCase
{
    use DispatchesEnrichment;

    public function __construct(
        private EntidadRepositoryInterface $repository,
    ) {}

    public function execute(int $id, array $data): mixed
    {
        $entidad = $this->repository->update($id, $data);

        $dominio = trim((string) ($data['dominio'] ?? ''));

        if ($dominio !== '') {
            // The id and the domain come from the request, not from the
            // entity read-back: the read connection is a different session
            // and does not see the row while the write is still inside a
            // transaction.
            $this->dispatchEnrichmentFor($id, $dominio);
        }

        return $entidad;
    }
}
