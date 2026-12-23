<?php

namespace App\Infrastructure\Persistence;

use App\Domain\Entities\Contacto as ContactoEntity;
use App\Domain\Repositories\ContactoRepositoryInterface;
use App\Infrastructure\Persistence\Concerns\ScopeCarteraComercial;
use App\Models\Contacto as EloquentContacto;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;

class EloquentContactoRepository extends BaseRepository implements ContactoRepositoryInterface
{
    use ScopeCarteraComercial;

    /**
     * Contactos list is read-heavy and is hit on every dashboard page load.
     * Route reads to the replica.
     */
    protected ?string $readConnection = 'mysql_read';

    protected function getModelClass(): string
    {
        return EloquentContacto::class;
    }

    protected function mapModelToEntity(Model $model): mixed
    {
        // The labels travel with the contact: the screen shows them and the
        // segment (who answered "Contestar") is what the campaign filters on.
        if (method_exists($model, 'loadMissing')) {
            $model->loadMissing('etiquetas');
        }

        return ContactoEntity::fromArray($model->toArray());
    }

    protected function applySearch($query, string $search)
    {
        return $query->where(function ($q) use ($search) {
            $q->where('nombres', 'like', "%{$search}%")
                ->orWhere('apellidos', 'like', "%{$search}%")
                ->orWhere('email_contacto', 'like', "%{$search}%");
        });
    }

    /**
     * Query that always brings the entidad name for display in frontend lists.
     * Routes to the read replica only when actually configured (different
     * host/port than the master). Otherwise uses the master — critical for
     * tests that use RefreshDatabase transaction isolation.
     */
    protected function newQueryWithEntidad()
    {
        $useReplica = $this->readConnection
            && $this->isReadReplicaConfigured($this->readConnection);

        $model = $useReplica
            ? (new EloquentContacto)->setConnection($this->readConnection)
            : new EloquentContacto;

        return $model->newQuery()
            ->leftJoin('entidad', 'contacto.entidad_id', '=', 'entidad.id')
            ->select('contacto.*', 'entidad.nombre as entidad_nombre')
            ->with('etiquetas');
    }

    public function paginate(int $perPage = 15, ?string $search = null, array $filters = [], ?string $sortBy = null, ?string $sortOrder = 'desc'): LengthAwarePaginator
    {
        $query = $this->newQueryWithEntidad();

        if ($search) {
            $query = $this->applySearch($query, $search);
        }

        // The portfolio of a commercial is a PERMISSION, not a filter: it
        // does not depend on the request carrying some other filter.
        $this->scopeCarteraDelComercial($query, 'contacto.entidad_id', $filters);

        $query = $this->applyFilters($query, $filters);

        $sortBy = $sortBy ?? 'contacto.created_at';
        $sortOrder = in_array($sortOrder, ['asc', 'desc']) ? $sortOrder : 'desc';

        return $query->orderBy($sortBy, $sortOrder)->paginate($perPage);
    }

    protected function applyFilters($query, array $filters): Builder
    {
        // The filter by TENANT (the brand): it limits the list to the
        // clients of that tenant, which is not the same as one company.
        // The brand of the request, when the user may choose it (the
        // filter of the header is the super administrator's tool).
        $marcaPedida = $this->marcaPedidaAplicable($filters);

        if ($marcaPedida !== null) {
            app(\App\Frio\Services\FiltroTenantService::class)
                ->aplicarEntidades($query, $marcaPedida, 'contacto.entidad_id');
        }

        // The filter by LABEL: the segment of the campaign (the area that
        // answered the email). It is not a column of the contact: it comes
        // from the pivot, so it has to travel as a WHERE EXISTS.
        $etiqueta = $filters['etiqueta'] ?? null;

        if (is_string($etiqueta) && $etiqueta !== '') {
            $query->whereExists(function ($q) use ($etiqueta) {
                $q->selectRaw('1')
                    ->from('contacto_etiqueta')
                    ->join('etiquetas', 'etiquetas.id', '=', 'contacto_etiqueta.etiqueta_id')
                    ->whereColumn('contacto_etiqueta.contacto_id', 'contacto.id')
                    ->where('etiquetas.nombre', $etiqueta)
                    ->whereNull('etiquetas.deleted_at');
            });
        }

        // The parent applies every key as a column of the table, and
        // tenant_id is not one: it is already resolved above. Neither is
        // the label.
        unset($filters['tenant_id'], $filters['etiqueta']);

        return parent::applyFilters($query, $filters);
    }

    public function findById(int $id): mixed
    {
        $model = $this->newQueryWithEntidad()->find($id);

        return $model ? $this->mapModelToEntity($model) : null;
    }
}
