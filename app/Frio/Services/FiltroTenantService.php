<?php

namespace App\Frio\Services;

use App\Models\Entidad;
use Illuminate\Support\Facades\DB;

/**
 * The filter by TENANT.
 *
 * An ENTITY is a company of the directory (eight thousand). A TENANT is
 * the brand: the entity that has the apps marked (app_entidad). The
 * filter of the header is a filter by TENANT: it answers "how is the
 * operation of this brand going", not "what happened to this one company".
 *
 * WHICH COMPANIES ARE THE CLIENTS OF A TENANT: the line of business
 * survived only in the OPPORTUNITY (the ERP kept "Linea Negocio" per
 * opportunity). The migration of the tenant put every entity under
 * tecnoinnsoft, so the line of the entity says nothing.
 *
 * The two tenants and their line:
 *
 *   deseguridad.net  -> safe-health: the 2.030 companies that worked
 *                       with deseguridad.
 *   tecnoinnsoft.com -> TIS: everything, because TIS absorbed the
 *                       portfolio (a company can be client of both
 *                       brands: it is multitenant).
 *
 * WHO BELONGS TO A TENANT: the users. A tenant has its own commercial,
 * the one that has the row of `entidad_usuario` pointing at the entity
 * of the tenant, with a role assigned. That commercial works the brand,
 * so his screen is the screen of the brand.
 */
class FiltroTenantService
{
    /**
     * The line of business of each tenant, by its domain.
     */
    private const LINEA_POR_DOMINIO = [
        'deseguridad.net' => 'Deseguridad',
        'tecnoinnsoft.com' => 'Tecnoinnsoft',
    ];

    /**
     * Every line of business that exists. An entity with no opportunity
     * with any of these has no history with a brand.
     */
    private const LINEAS = ['Tecnoinnsoft', 'Deseguridad'];


    /**
     * The line of a tenant, or null when it is not one of ours.
     */
    public function lineaDe(int $tenantId): ?string
    {
        $dominio = strtolower((string) (Entidad::find($tenantId)?->dominio ?? ''));

        return self::LINEA_POR_DOMINIO[$dominio] ?? null;
    }

    /**
     * The tenants of the house: the entities with an app marked.
     *
     * @return \Illuminate\Support\Collection<int, Entidad>
     */
    public function tenants()
    {
        $ids = DB::table('app_entidad')
            ->where('estado', 'Activo')
            ->distinct()
            ->pluck('entidad_id')
            ->all();

        return Entidad::whereIn('id', $ids)
            ->whereNull('deleted_at')
            ->orderBy('nombre')
            ->get();
    }

    /**
     * The tenant a user works for, or null when he does not work for one.
     *
     * The link is the row of `entidad_usuario` that points at the entity
     * of the tenant, with a role assigned. It applies to EVERY role: the
     * system is multitenant, so every user works one tenant (the
     * commercial of the house, the one of operations, the one of
     * finances).
     *
     * A user linked to MORE THAN ONE tenant is ambiguous: the answer is
     * not to guess (the scope of a person is not an inference), so no
     * brand scope is applied and the ambiguity is reported in the log.
     */
    public function tenantDeUsuario($usuario): ?int
    {
        if ($usuario === null) {
            return null;
        }

        $idsTenants = $this->tenants()->pluck('id')->all();

        if ($idsTenants === []) {
            return null;
        }

        $vinculos = DB::table('entidad_usuario')
            ->where('usuario_id', $usuario->id)
            ->whereIn('entidad_id', $idsTenants)
            ->pluck('entidad_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        if ($vinculos->isEmpty()) {
            return null;
        }

        if ($vinculos->count() > 1) {
            \Illuminate\Support\Facades\Log::warning('frio.tenant.ambiguo', [
                'usuario_id' => $usuario->id,
                'tenants' => $vinculos->all(),
            ]);

            return null;
        }

        return (int) $vinculos->first();
    }

    /**
     * How many companies this tenant sees.
     *
     * The number is the answer to "is this filter showing what I think
     * it is showing": two thousand for the security brand, the whole
     * portfolio for the house brand.
     */
    public function clientesDe(int $tenantId): int
    {
        $query = Entidad::query()->whereNull('deleted_at');

        $this->aplicarEntidades($query, $tenantId, 'entidad.id');

        return $query->count();
    }

    /**
     * The tenant of a company.
     *
     * An entity that has the apps marked IS a tenant: the answer is
     * itself.
     *
     * A company of the directory belongs to the brand of its LAST
     * opportunity: that is the brand that is working it now. A company
     * can work with both brands (the portfolio is multitenant) and the
     * snapshot of Mercury has ONE tenant, so the most recent business is
     * the one that answers.
     *
     * A company with no opportunity has no tenant: the answer is null
     * and the consumer that fails closed fails closed (it is better to
     * say "I do not know" than to guess a brand).
     */
    public function tenantDeEntidad(int $entidadId): ?int
    {
        $esTenant = DB::table('app_entidad')
            ->where('entidad_id', $entidadId)
            ->where('estado', 'Activo')
            ->exists();

        if ($esTenant) {
            return $entidadId;
        }

        $linea = DB::table('oportunidad')
            ->where('entidad_id', $entidadId)
            ->whereIn('linea_negocio', self::LINEAS)
            ->orderByDesc('fecha')
            ->orderByDesc('id')
            ->value('linea_negocio');

        if ($linea === null) {
            return null;
        }

        $dominio = $linea === 'Deseguridad' ? 'deseguridad.net' : 'tecnoinnsoft.com';

        $tenantId = DB::table('entidad')
            ->where('dominio', $dominio)
            ->whereNull('deleted_at')
            ->value('id');

        return $tenantId !== null ? (int) $tenantId : null;
    }

    /**
     * Limits a query to the clients of a tenant.
     *
     * The column is the one that holds the entity (oportunidad.entidad_id,
     * contacto.entidad_id, entidad.id).
     */
    public function aplicarEntidades($query, int $tenantId, string $columna = 'oportunidad.entidad_id'): void
    {
        $linea = $this->lineaDe($tenantId);

        if ($linea === null) {
            return;
        }

        // A brand is not its own client: the entity of the tenant is left
        // out of its own portfolio.
        $query->where($columna, '!=', $tenantId);

        if ($linea === 'Tecnoinnsoft') {
            // TIS is the house brand and it absorbed the portfolio: its
            // clients are the ones that worked with TIS, plus the ones
            // that have no history at all, because a company captured
            // today has no opportunity yet and it is a prospect of the
            // house. Leaving those out would make a brand new lead
            // disappear from the screen.
            //
            // The ones that only ever worked with deseguridad stay out:
            // they are not clients of TIS.
            $query->where(function ($q) use ($columna, $linea) {
                $q->whereExists(function ($sub) use ($columna, $linea) {
                    $sub->select(DB::raw(1))
                        ->from('oportunidad as o_linea')
                        ->whereColumn('o_linea.entidad_id', $columna)
                        ->where('o_linea.linea_negocio', $linea);
                })->orWhereNotExists(function ($sub) use ($columna) {
                    $sub->select(DB::raw(1))
                        ->from('oportunidad as o_sin_linea')
                        ->whereColumn('o_sin_linea.entidad_id', $columna)
                        ->whereIn('o_sin_linea.linea_negocio', self::LINEAS);
                });
            });

            return;
        }

        // The other line: the companies that worked with it.
        $query->whereExists(function ($q) use ($columna, $linea) {
            $q->select(DB::raw(1))
                ->from('oportunidad as o_linea')
                ->whereColumn('o_linea.entidad_id', $columna)
                ->where('o_linea.linea_negocio', $linea);
        });
    }

    /**
     * Limits a query of OPPORTUNITIES to the line of the tenant.
     *
     * The filter of the company is not enough for an opportunity: a
     * company that worked with BOTH brands (the portfolio is multitenant)
     * has opportunities of each one, and listing them all under one brand
     * mixes the operation of the other brand into the screen. A January
     * opportunity of deseguridad that shows under tecnoinnsoft is exactly
     * that mistake.
     *
     * So the level of the filter is the level of the thing being counted:
     * a company is a client of a brand (this method's sibling), and an
     * opportunity belongs to the brand of its line.
     *
     * The column is the one that holds the line (oportunidad.linea_negocio).
     */
    public function aplicarOportunidades($query, int $tenantId, string $columna = 'oportunidad.linea_negocio'): void
    {
        $linea = $this->lineaDe($tenantId);

        if ($linea === null) {
            return;
        }

        if ($linea === 'Tecnoinnsoft') {
            // TIS is the house brand: an opportunity without a line is
            // counted as TIS, the same convention the ERP uses when it
            // assigns a commercial (anything that is not deseguridad is
            // tecnoinnsoft). Otherwise an opportunity created without the
            // line would disappear from every brand.
            $query->where(function ($q) use ($columna, $linea) {
                $q->where($columna, $linea)->orWhereNull($columna);
            });

            return;
        }

        $query->where($columna, $linea);
    }
}
