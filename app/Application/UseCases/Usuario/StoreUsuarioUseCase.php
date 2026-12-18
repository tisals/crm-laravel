<?php

namespace App\Application\UseCases\Usuario;

use App\Domain\Repositories\UsuarioRepositoryInterface;

class StoreUsuarioUseCase
{
    public function __construct(
        private UsuarioRepositoryInterface $repository,
        private SincronizarEntidadesUsuarioUseCase $sincronizarEntidades,
    ) {}

    public function execute(array $data): mixed
    {
        $entidadIds = $data['entidad_ids'] ?? [];
        unset($data['entidad_ids']);

        $data['password_hash'] = bcrypt($data['password']);
        unset($data['password']);

        $usuario = $this->repository->create($data);

        // The links travel WITH the user: the screen used to create it and
        // then link the entities in a second round trip, which could fail
        // half way and left the user created without its entities.
        $this->sincronizarEntidades->execute($usuario->id, $entidadIds);

        return $usuario;
    }
}
