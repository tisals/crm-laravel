<?php

namespace App\Application\UseCases\Usuario;

use App\Application\Services\TelefonoNormalizador;
use App\Domain\Repositories\UsuarioRepositoryInterface;
use App\Infrastructure\Webhook\IdentitySnapshotEmitter;

class StoreUsuarioUseCase
{
    public function __construct(
        private UsuarioRepositoryInterface $repository,
        private SincronizarEntidadesUsuarioUseCase $sincronizarEntidades,
        private AsignarRolEnAppUseCase $asignarRolesEnApp,
        private IdentitySnapshotEmitter $identitySnapshotEmitter,
    ) {}

    public function execute(array $data): mixed
    {
        $entidadIds = $data['entidad_ids'] ?? [];
        $rolesPorApp = $data['roles_por_app'] ?? [];
        unset($data['entidad_ids'], $data['roles_por_app']);

        $data['password_hash'] = bcrypt($data['password']);
        unset($data['password']);

        // El telefono normalizado es como se busca al entrar: se deriva
        // del que escribio la persona, nunca se escribe a mano.
        $data['telefono_normalizado'] = TelefonoNormalizador::normalizar($data['telefono'] ?? null);

        $usuario = $this->repository->create($data);

        // The links travel WITH the user: the screen used to create it and
        // then link the entities in a second round trip, which could fail
        // half way and left the user created without its entities.
        $this->sincronizarEntidades->execute($usuario->id, $entidadIds);

        // And the role he holds in each app.
        $this->asignarRolesEnApp->executeVarios($usuario->id, $rolesPorApp);

        // Mercury has to know the new user WITH his role: the apps read
        // it from the mirror, and the login path used to drop it.
        $this->identitySnapshotEmitter->emitFor($usuario->id);

        return $usuario;
    }
}
