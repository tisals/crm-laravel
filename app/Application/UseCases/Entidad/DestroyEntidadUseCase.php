<?php

namespace App\Application\UseCases\Entidad;

use App\Domain\Repositories\EntidadRepositoryInterface;
use App\Infrastructure\Webhook\EntidadesSnapshotEmitter;

class DestroyEntidadUseCase
{
    public function __construct(
        private EntidadRepositoryInterface $repository,
        private EntidadesSnapshotEmitter $snapshotEmitter,
    ) {}

    public function execute(int $id): bool
    {
        $deleted = $this->repository->delete($id);

        // Push to Mercurio's CQRS mirror (Contract B). The entity
        // soft-deletes, so the emitter still reads the row back with every
        // field intact and only `deleted_at` stamped.
        if ($deleted) {
            $this->snapshotEmitter->emit($id, 'deleted');
        }

        return $deleted;
    }
}
