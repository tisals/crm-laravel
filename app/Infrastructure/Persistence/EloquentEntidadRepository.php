<?php

namespace App\Infrastructure\Persistence;

use App\Domain\Entities\Entidad as EntidadEntity;
use App\Domain\Repositories\EntidadRepositoryInterface;
use App\Models\Entidad as EloquentEntidad;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class EloquentEntidadRepository extends BaseRepository implements EntidadRepositoryInterface
{
    protected function getModelClass(): string
    {
        return EloquentEntidad::class;
    }

    /**
     * The entidad list view is read-heavy (paginated, with counts/relations).
     * Route reads to the replica; writes still go through the master
     * via BaseRepository::create/update/delete.
     */
    protected ?string $readConnection = 'mysql_read';

    protected function newQuery()
    {
        // Same rule as the base class (and as the contact repository): the
        // read replica is only used when it really points to another host.
        // Otherwise the reads go to the master connection, which is what
        // makes the RefreshDatabase tests see the rows they just created
        // (a separate PDO session cannot see an open transaction).
        $useReplica = $this->readConnection
            && $this->isReadReplicaConfigured($this->readConnection);

        $model = $useReplica
            ? (new EloquentEntidad)->setConnection($this->readConnection)
            : new EloquentEntidad;

        return $model->newQuery()
            ->withCount(['contactos', 'oportunidades'])
            // `enrichment_status` is a column of `entidad` (the annex table
            // is gone), so there is nothing to eager-load for it.
            ->with(['usuarios', 'ciudad']);
    }

    protected function mapModelToEntity(Model $model): mixed
    {
        $data = $model->toArray();
        $data['contactos_count'] = $model->contactos_count ?? 0;
        $data['oportunidades_count'] = $model->oportunidades_count ?? 0;
        $data['comercial_asignado'] = $model->usuarios->first() ? $model->usuarios->first()->nombre : 'Sin asignar';
        $data['ciudad_nombre'] = $model->ciudad ? $model->ciudad->nombre : ($model->ciudad_cod ?? '');

        return EntidadEntity::fromArray($data);
    }

    protected function applySearch($query, string $search)
    {
        return $query->where(function ($q) use ($search) {
            $q->where('nombre', 'like', "%{$search}%")
                ->orWhere('identificacion', 'like', "%{$search}%");
        });
    }

    protected function applyFilters($query, array $filters): Builder
    {
        // Auto-filter by entidad_usuario for Comercial role
        $user = Auth::user();
        if ($user && $user->rol?->nombre === 'Comercial') {
            $query->whereIn('id', function ($q) use ($user) {
                $q->select('entidad_id')
                    ->from('entidad_usuario')
                    ->where('usuario_id', $user->id);
            });
        }

        foreach ($filters as $field => $value) {
            if ($value === null || $value === '') {
                continue;
            }

            if ($field === 'estado' && str_contains($value, ',')) {
                $values = array_map('trim', explode(',', $value));
                $values = array_map('strtolower', $values);
                $query->whereIn(DB::raw('LOWER(estado)'), $values);
            } else {
                parent::applyFilters($query, [$field => $value]);
            }
        }

        return $query;
    }
}
