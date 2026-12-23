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

    /**
     * The filters of the list of people.
     *
     * The CATEGORY (staff | cliente) comes from the role, so it cannot
     * be a column filter: it is a set of roles (the ones that are not
     * in the map are staff, the same rule of `AlcanceRolService`).
     *
     * The generic filter does `where($campo, $valor)`: with an array of
     * ids that is NOT a whereIn (it filters by the first one), so the
     * category has to be resolved here.
     */
    protected function applyFilters($query, array $filters)
    {
        $categoria = $filters['categoria'] ?? null;
        unset($filters['categoria']);

        if ($categoria !== null && $categoria !== '') {
            $mapa = (array) config('alcance.categoria_por_rol', []);

            $ids = [];

            foreach (\App\Models\Rol::whereNull('deleted_at')->get() as $rol) {
                if (($mapa[$rol->nombre] ?? 'staff') === $categoria) {
                    $ids[] = (int) $rol->id;
                }
            }

            $query->whereIn('rol_id', $ids);
        }

        return parent::applyFilters($query, $filters);
    }

    public function findByEmail(string $email): mixed
    {
        $model = EloquentUsuario::where('email', $email)->first();

        return $model ? $this->mapModelToEntity($model) : null;
    }
}
