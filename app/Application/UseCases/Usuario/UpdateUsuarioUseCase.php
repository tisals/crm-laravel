<?php

namespace App\Application\UseCases\Usuario;

use App\Application\Services\TelefonoNormalizador;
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

        // El telefono normalizado se deriva del que escribio la persona.
        // Solo si el formulario lo mando: una actualizacion de otra cosa
        // (el estado, el nombre) NO puede borrarlo.
        if (array_key_exists('telefono', $data)) {
            $data['telefono_normalizado'] = TelefonoNormalizador::normalizar($data['telefono'] ?? null);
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
