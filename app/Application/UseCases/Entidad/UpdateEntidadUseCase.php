<?php

namespace App\Application\UseCases\Entidad;

use App\Domain\Repositories\EntidadRepositoryInterface;
use App\Infrastructure\Webhook\EntidadesSnapshotEmitter;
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
        private EntidadesSnapshotEmitter $snapshotEmitter,
    ) {}

    public function execute(int $id, array $data): mixed
    {
        $entidad = $this->repository->update($id, $data);

        // Push to Mercurio's CQRS mirror (Contract B). The emitter is
        // fail-soft: a webhook problem never blocks the write.
        if ($entidad !== null) {
            $this->snapshotEmitter->emit((int) $entidad->id, 'updated');
        }

        // The lookup term: the domain when the payload carries one, the
        // legal name otherwise. The national registry matches companies by
        // name and has no domain, so an entity without a domain must still
        // be enrichable (only 69% of them carry one).
        $termino = trim((string) ($data['dominio'] ?? ''));

        if ($termino === '') {
            $termino = trim((string) ($data['nombre'] ?? ''));
        }

        if ($termino !== '') {
            // The id and the term come from the request, not from the
            // entity read-back: the read connection is a different session
            // and does not see the row while the write is still inside a
            // transaction.
            $this->dispatchEnrichmentFor($id, $termino);
        }

        return $entidad;
    }
}
