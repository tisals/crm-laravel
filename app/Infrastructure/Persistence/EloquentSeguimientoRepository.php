<?php

namespace App\Infrastructure\Persistence;

use App\Domain\Entities\Seguimiento as SeguimientoEntity;
use App\Domain\Repositories\SeguimientoRepositoryInterface;
use App\Infrastructure\Persistence\Concerns\ScopeCarteraComercial;
use App\Models\Seguimiento as EloquentSeguimiento;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class EloquentSeguimientoRepository extends BaseRepository implements SeguimientoRepositoryInterface
{
    use ScopeCarteraComercial;

    protected function getModelClass(): string
    {
        return EloquentSeguimiento::class;
    }

    /**
     * Calendar and seguimientos lists are read-heavy with eager-loaded
     * relations. Route reads to the replica; writes still go through
     * the master via BaseRepository::create/update/delete.
     */
    protected ?string $readConnection = 'mysql_read';

    protected function newQuery()
    {
        // Same rule as the base class: the replica is only used when it
        // really points to another host. Otherwise the reads go to the
        // master connection, so the RefreshDatabase tests see the rows
        // they just created.
        $useReplica = $this->readConnection
            && $this->isReadReplicaConfigured($this->readConnection);

        $modelClass = $this->getModelClass();
        $model = $useReplica
            ? (new $modelClass)->setConnection($this->readConnection)
            : new $modelClass;

        return $model->newQuery()->with(['autor', 'contacto', 'entidad', 'oportunidad']);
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
                ->aplicarEntidades($query, $marcaPedida, 'seguimiento.entidad_id');
        }

        foreach ($filters as $field => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            match ($field) {
                'fecha_desde' => $query->whereDate('fecha', '>=', $value),
                'fecha_hasta' => $query->whereDate('fecha', '<=', $value),
                'oportunidad_id' => $query->where('oportunidad_id', $value),
                'contacto_id' => $query->where('contacto_id', $value),
                'entidad_id' => $query->where('entidad_id', $value),
                'tenant_id' => null,  // already applied above
                'tipo' => $query->where('tipo', $value),
                'estado' => $query->where('estado', $value),
                default => null,  // ignore unknown filter keys
            };
        }

        return $query;
    }

    public function paginate(int $perPage = 15, ?string $search = null, array $filters = [], ?string $sortBy = null, ?string $sortOrder = 'desc'): LengthAwarePaginator
    {
        $query = $this->newQuery();

        if ($search) {
            $query = $this->applySearch($query, $search);
        }

        // The portfolio of a commercial is a PERMISSION, not a filter: it
        // does not depend on the request carrying some other filter.
        $this->scopeCarteraDelComercial($query, 'seguimiento.entidad_id', $filters);

        $query = $this->applyFilters($query, $filters);

        return $query->orderBy('fecha', 'desc')->orderBy('hora', 'desc')->paginate($perPage);
    }

    public function findForUser(int $userId, int $perPage = 15, ?string $search = null, array $filters = []): LengthAwarePaginator
    {
        $query = $this->newQuery();

        $this->scopeByUser($query, $userId);

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('notas', 'like', "%{$search}%")
                    ->orWhereHas('oportunidad', fn ($sq) => $sq->where('codigo', 'like', "%{$search}%"))
                    ->orWhereHas('contacto', function ($sq) use ($search) {
                        $sq->where('nombres', 'like', "%{$search}%")
                            ->orWhere('apellidos', 'like', "%{$search}%");
                    })
                    ->orWhereHas('entidad', fn ($sq) => $sq->where('nombre', 'like', "%{$search}%"));
            });
        }

        if (! empty($filters)) {
            $this->applyFilters($query, $filters);
        }

        return $query->orderBy('fecha', 'desc')->orderBy('hora', 'desc')->paginate($perPage);
    }

    public function findCalendarForUser(int $userId, string $fechaDesde, string $fechaHasta, ?string $estado = null): Collection
    {
        $query = $this->newQuery();

        $this->scopeByUser($query, $userId);
        $query->whereBetween('fecha', [$fechaDesde, $fechaHasta]);

        if ($estado) {
            $query->where('estado', $estado);
        } else {
            // Default: only pending/scheduled (skip Completado/Cancelado for calendar noise)
            $query->whereIn('estado', ['Pendiente']);
        }

        return $query->orderBy('fecha')->orderBy('hora')->get();
    }

    /**
     * Apply entity-scope filtering based on user role.
     * Comercial → only entities mapped to user. Admin/SuperAdmin → no filter.
     */
    private function scopeByUser(Builder $query, int $userId): void
    {
        $userRolNombre = DB::table('roles')
            ->join('usuarios', 'usuarios.rol_id', '=', 'roles.id')
            ->where('usuarios.id', $userId)
            ->value('roles.nombre');

        if ($userRolNombre === 'Comercial') {
            $query->whereIn('entidad_id', function ($q) use ($userId) {
                $q->select('entidad_id')
                    ->from('entidad_usuario')
                    ->where('usuario_id', $userId);
            });
        }
        // Admin/SuperAdmin: no filter, see everything.
    }

    protected function mapModelToEntity(Model $model): mixed
    {
        return SeguimientoEntity::fromArray($model->toArray());
    }
}
