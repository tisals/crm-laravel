<?php

namespace App\Infrastructure\Persistence;

use App\Domain\Entities\Entidad as EntidadEntity;
use App\Domain\Repositories\EntidadRepositoryInterface;
use App\Infrastructure\Persistence\Concerns\ScopeCarteraComercial;
use App\Models\Entidad as EloquentEntidad;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class EloquentEntidadRepository extends BaseRepository implements EntidadRepositoryInterface
{
    use ScopeCarteraComercial;

    protected function getModelClass(): string
    {
        return EloquentEntidad::class;
    }

    /**
     * The directory of entities, with the portfolio of the commercial.
     *
     * The base implementation only calls applyFilters() when the request
     * carries some filter, and the portfolio of a commercial used to live
     * inside applyFilters(): opening the directory without filtering
     * showed EVERY company to a commercial with two. The portfolio is a
     * permission, so it is applied here, always.
     */
    public function paginate(int $perPage = 15, ?string $search = null, array $filters = [], ?string $sortBy = null, ?string $sortOrder = 'desc'): LengthAwarePaginator
    {
        $query = $this->newQuery();

        if ($search) {
            $query = $this->applySearch($query, $search);
        }

        // The scope of the commercial is a PERMISSION, not a filter: it
        // does not depend on the request carrying some other filter.
        // The column is qualified: inside the subquery an unqualified
        // "id" would bind to the table of the subquery, not to the
        // directory.
        $this->scopeCarteraDelComercial($query, 'entidad.id', $filters);

        $query = $this->applyFilters($query, $filters);

        $sortBy = $sortBy ?? 'created_at';
        $sortOrder = in_array($sortOrder, ['asc', 'desc']) ? $sortOrder : 'desc';

        return $query->orderBy($sortBy, $sortOrder)->paginate($perPage);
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
        // The filter by TENANT (the brand): the companies that are its
        // clients. It is the same lens as the one the commercial gets
        // from his link to the tenant.
        // The brand of the request, when the user may choose it: the
        // filter of the header is the super administrator's tool. A
        // brand the user may not look at is not applied: the scope of
        // the user stays in force.
        $marcaPedida = $this->marcaPedidaAplicable($filters);

        if ($marcaPedida !== null) {
            app(\App\Frio\Services\FiltroTenantService::class)
                ->aplicarEntidades($query, $marcaPedida, 'entidad.id');
        }

        unset($filters['tenant_id']);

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
