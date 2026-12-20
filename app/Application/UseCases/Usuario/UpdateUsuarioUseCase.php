<?php

namespace App\Application\UseCases\Usuario;

use App\Domain\Repositories\UsuarioRepositoryInterface;
use App\Infrastructure\Webhook\IdentitySnapshotEmitter;

class UpdateUsuarioUseCase
{
    public function __construct(
        private UsuarioRepositoryInterface $repository,
        private SincronizarEntidadesUsuarioUseCase $sincronizarEntidades,
        private AsignarRolEnAppUseCase $asignarRolesEnApp,
        private IdentitySnapshotEmitter $identitySnapshotEmitter,
    ) {}

    public function execute(int $id, array $data): mixed
    {
        if (isset($data['password'])) {
            $data['password_hash'] = bcrypt($data['password']);
            unset($data['password']);
        }

        // The entities only come when the form sends them: an update of
        // something else (the status, the name) must NOT wipe the links.
        $entidadIds = $data['entidad_ids'] ?? null;
        $rolesPorApp = $data['roles_por_app'] ?? null;
        unset($data['entidad_ids'], $data['roles_por_app']);

        $usuario = $this->repository->update($id, $data);

        if ($usuario !== null && $entidadIds !== null) {
            $this->sincronizarEntidades->execute($id, $entidadIds);
        }

        if ($usuario !== null && $rolesPorApp !== null) {
            $this->asignarRolesEnApp->executeVarios($id, $rolesPorApp);
        }

        // The role (or the entities) changed: Mercury has to know it.
        if ($usuario !== null) {
            $this->identitySnapshotEmitter->emitFor($id);
        }

        return $usuario;
    }
}
