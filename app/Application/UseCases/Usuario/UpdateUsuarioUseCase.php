<?php

namespace App\Application\UseCases\Usuario;

use App\Domain\Repositories\UsuarioRepositoryInterface;

class UpdateUsuarioUseCase
{
    public function __construct(
        private UsuarioRepositoryInterface $repository,
        private SincronizarEntidadesUsuarioUseCase $sincronizarEntidades,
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
        unset($data['entidad_ids']);

        $usuario = $this->repository->update($id, $data);

        if ($usuario !== null && $entidadIds !== null) {
            $this->sincronizarEntidades->execute($id, $entidadIds);
        }

        return $usuario;
    }
}
