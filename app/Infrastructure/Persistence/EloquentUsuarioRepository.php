<?php

namespace App\Infrastructure\Persistence;

use App\Domain\Entities\Usuario as UsuarioEntity;
use App\Domain\Repositories\UsuarioRepositoryInterface;
use App\Models\Usuario as EloquentUsuario;
use Illuminate\Database\Eloquent\Model;

class EloquentUsuarioRepository extends BaseRepository implements UsuarioRepositoryInterface
{
    protected function getModelClass(): string
    {
        return EloquentUsuario::class;
    }

    protected function mapModelToEntity(Model $model): mixed
    {
        $data = $model->toArray();

        // The name of the role travels with the user: the screens show it
        // and the picker of the entity used to label every one of them
        // "Comercial" (because the field did not come).
        $data['rol_nombre'] = $model->relationLoaded('rol')
            ? $model->rol?->nombre
            : $model->rol()->first()?->nombre;

        return UsuarioEntity::fromArray($data);
    }

    /**
     * The role comes with the user: it is shown in the list and in the
     * picker of the entity.
     */
    protected function newQuery()
    {
        return parent::newQuery()->with('rol');
    }

    public function findByEmail(string $email): mixed
    {
        $model = EloquentUsuario::where('email', $email)->first();

        return $model ? $this->mapModelToEntity($model) : null;
    }
}
