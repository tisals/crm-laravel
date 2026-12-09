<?php

namespace App\Application\UseCases\Dashboard;

use Modules\Shared\Models\Usuario;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Reads dashboard KPIs from the pre-computed snapshot.
 *
 * Falls back to live aggregation if no snapshot is found. This means the
 * dashboard works even before the first nightly job runs (e.g. fresh
 * deploy). After the first run, the dashboard serves from a single
 * SELECT instead of 70+ aggregation queries.
 */
class GetDashboardSnapshotUseCase
{
    /**
     * How old can a snapshot be before we consider it stale and fall back
     * to live aggregation. Default: 26h (allows for some scheduling slack
     * on the nightly job).
     */
    private const STALENESS_HOURS = 26;

    private const CACHE_TTL = 60; // seconds — short to allow quick refresh

    private const CACHE_PREFIX = 'dashboard:snapshot:';

    public function __construct(
        private GetDashboardUseCase $liveUseCase,
        private \App\Frio\Services\FiltroTenantService $tenants,
    ) {}

    public function execute(
        ?int $comercialId = null,
        ?string $fechaInicio = null,
        ?string $fechaFin = null,
        ?Usuario $authUser = null,
        ?int $entidadId = null,
        ?int $tenantId = null
    ): array {
        $effectiveComercialId = $this->resolveComercialId($comercialId, $authUser);
        $year = $fechaInicio ? (int) date('Y', strtotime($fechaInicio)) : (int) date('Y');

        // A user who works a brand sees the dashboard of that brand,
        // computed live: the snapshot is per scope (global or per
        // commercial) and it does not know about brands. A brand in the
        // request (the header) wins: it is an explicit choice.
        $marcaDelUsuario = $this->tenants->tenantDeUsuario($authUser);

        // The brand of the request, when the user may choose it: the
        // filter of the header is the super administrator's tool. A brand
        // the user may not look at is ignored: the brand of the user is
        // the one that applies.
        $marcaPedida = $this->tenants->puedeElegirMarca($authUser, $tenantId)
            ? $tenantId
            : null;

        if ($marcaDelUsuario !== null) {
            $tenantId = $marcaPedida ?? $marcaDelUsuario;
            $effectiveComercialId = null;
        } elseif ($marcaPedida !== null) {
            $tenantId = $marcaPedida;
        }

        // The snapshot is precomputed per scope (global or per commercial):
        // it does NOT know about a tenant or an entity. When the header
        // filters, the numbers have to be computed live, or the screen
        // would show the whole portfolio's numbers under a banner that
        // says "you are seeing only this one".
        if ($entidadId !== null || $tenantId !== null) {
            $kpis = $this->liveUseCase->execute(
                comercialId: $effectiveComercialId,
                fechaInicio: $fechaInicio,
                fechaFin: $fechaFin,
                authUser: $authUser,
                entidadId: $entidadId,
                tenantId: $tenantId,
            );

            // A screen of zeros does not say WHY there are zeros. The
            // administrator deserves to read that instead of guessing
            // whether the filter is broken.
            if ($this->estaVacio($kpis)) {
                $kpis['_sin_actividad'] = true;
            }

            return $kpis;
        }

        $scope = $effectiveComercialId ? "comercial:{$effectiveComercialId}" : 'global';
        $cacheKey = self::CACHE_PREFIX."{$scope}:{$year}";

        $cached = Cache::get($cacheKey);
        if ($cached !== null) {
            return $this->filterByDate($cached, $fechaInicio, $fechaFin);
        }

        $row = DB::table('dashboard_kpi_snapshot')
            ->where('scope', $scope)
            ->where('year', $year)
            ->first();

        $isFresh = $row && $row->computed_at
            && strtotime($row->computed_at) > (time() - self::STALENESS_HOURS * 3600);

        if ($isFresh) {
            $kpis = json_decode($row->kpis, true);
            Cache::put($cacheKey, $kpis, self::CACHE_TTL);

            return $this->filterByDate($kpis, $fechaInicio, $fechaFin);
        }

        // Fallback: snapshot missing or stale — compute live
        return $this->liveUseCase->execute(
            comercialId: $effectiveComercialId,
            fechaInicio: $fechaInicio,
            fechaFin: $fechaFin,
            authUser: $authUser,
        );
    }

    private function resolveComercialId(?int $comercialId, ?Usuario $authUser): ?int
    {
        if ($authUser && $authUser->rol?->nombre === 'Comercial') {
            return $authUser->id;
        }

        return $comercialId;
    }

    /**
     * Whether the numbers are all zero: the company exists but has
     * nothing recorded.
     */
    private function estaVacio(array $kpis): bool
    {
        $prospectos = $kpis['prospectos'] ?? [];
        $ventas = $kpis['ventas'] ?? [];
        $chart = $kpis['chart'] ?? [];

        $hayLeads = (int) ($prospectos['nuevos_leads_mes'] ?? 0) > 0;
        $hayVentas = (float) ($ventas['ventas_nuevas_mes'] ?? 0) > 0
            || (float) ($ventas['ltv'] ?? 0) > 0;
        $haySerie = collect($chart['prospectos'] ?? [])->contains(fn ($n) => (int) $n > 0)
            || collect($chart['montos'] ?? [])->contains(fn ($n) => (float) $n > 0);
        $hayFunnel = collect($ventas['funnel'] ?? [])->contains(fn ($f) => (int) ($f['total'] ?? 0) > 0);
        $hayActividad = count($kpis['actividades_recientes'] ?? []) > 0;

        return ! $hayLeads && ! $hayVentas && ! $haySerie && ! $hayFunnel && ! $hayActividad;
    }

    /**
     * Apply date-range narrowing on top of the snapshot.
     *
     * The snapshot stores FULL-YEAR aggregations (12-month series, totals
     * for the whole year). If the caller asks for a sub-year range, we
     * filter in PHP — the snapshot is small enough that this is fast.
     *
     * If the range spans the full year (or no range given), the snapshot
     * is returned as-is.
     */
    private function filterByDate(array $kpis, ?string $fechaInicio, ?string $fechaFin): array
    {
        $yearStart = (int) date('Y').'-01-01';
        $yearEnd = (int) date('Y').'-12-31';

        $isFullYear = (! $fechaInicio || $fechaInicio <= $yearStart)
            && (! $fechaFin || $fechaFin >= $yearEnd);

        if ($isFullYear) {
            return $kpis;
        }

        // For sub-year ranges, mark the snapshot as "filtered" and append
        // a hint so the frontend can show "Datos hasta {fecha}".
        $kpis['_snapshot_filtered'] = true;
        $kpis['_snapshot_filter'] = [
            'fecha_inicio' => $fechaInicio,
            'fecha_fin' => $fechaFin,
        ];

        return $kpis;
    }
}
