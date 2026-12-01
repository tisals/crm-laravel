<?php

namespace App\Infrastructure\Persistence\Concerns;

use App\Frio\Services\FiltroTenantService;
use Illuminate\Support\Facades\Auth;

/**
 * The scope of the user who is logged in.
 *
 * A commercial works a BRAND: the tenant has its own commercial, the one
 * that has the row of `entidad_usuario` pointing at the entity of the
 * tenant, with a role assigned. His screen is the screen of the brand:
 * the clients of the brand and the opportunities of its line.
 *
 * A user with no brand works his PORTFOLIO: the companies assigned to
 * him (entidad_usuario).
 *
 * Both are PERMISSIONS, not convenience filters: they cannot depend on
 * whether the request happened to carry another filter. They used to live
 * inside applyFilters(), which the repositories only called when there
 * was some filter: opening a screen without filtering showed the WHOLE
 * directory to a commercial with two companies.
 *
 * The super administrator is not limited: the filter by brand (the
 * tenant) is what narrows his screen.
 */
trait ScopeCarteraComercial
{
    /**
     * The brand of the user who is logged in, or null when he has none.
     *
     * It is NOT cached: the answer comes from the data (the link to the
     * entity of the tenant) and a cache would survive the request in a
     * long-running process (a queue worker would pass the brand of the
     * previous job to the next one).
     */
    protected function marcaDelUsuario(): ?int
    {
        return app(FiltroTenantService::class)->tenantDeUsuario(Auth::user());
    }

    /**
     * Limits the query to the companies the user can see.
     *
     * The column is the one that holds the company (entidad.id,
     * oportunidad.entidad_id, contacto.entidad_id, seguimiento.entidad_id).
     */
    protected function scopeCarteraDelComercial($query, string $columna = 'entidad_id'): void
    {
        $user = Auth::user();

        if (! $user || $user->rol?->nombre !== 'Comercial') {
            return;
        }

        $marca = $this->marcaDelUsuario();

        if ($marca !== null) {
            // The scope of the brand: the companies that are its clients.
            app(FiltroTenantService::class)->aplicarEntidades($query, $marca, $columna);

            return;
        }

        // No brand: the companies assigned to him.
        $query->whereIn($columna, function ($q) use ($user) {
            $q->select('entidad_id')
                ->from('entidad_usuario')
                ->where('usuario_id', $user->id);
        });
    }

    /**
     * Limits a query of OPPORTUNITIES to what the user can see.
     *
     * The line of the brand, when he works one: an opportunity belongs to
     * the brand of its line. Otherwise, the portfolio of the commercial.
     */
    protected function scopeOportunidadesDelComercial($query, string $columnaEntidad = 'entidad_id'): void
    {
        $user = Auth::user();

        if (! $user || $user->rol?->nombre !== 'Comercial') {
            return;
        }

        $marca = $this->marcaDelUsuario();

        if ($marca !== null) {
            app(FiltroTenantService::class)->aplicarOportunidades($query, $marca);

            return;
        }

        $query->whereIn($columnaEntidad, function ($q) use ($user) {
            $q->select('entidad_id')
                ->from('entidad_usuario')
                ->where('usuario_id', $user->id);
        });
    }
}
