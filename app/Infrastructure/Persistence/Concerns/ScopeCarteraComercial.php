<?php

namespace App\Infrastructure\Persistence\Concerns;

use Illuminate\Support\Facades\Auth;

/**
 * The portfolio of a commercial.
 *
 * A commercial only sees the companies assigned to him (entidad_usuario).
 * This is a PERMISSION, not a convenience filter: it cannot depend on
 * whether the request happened to carry another filter.
 *
 * It used to live inside applyFilters(), which the repositories only
 * called when the request had some filter: opening a screen without
 * filtering showed the WHOLE directory to a commercial with two
 * companies. That is why the scope lives in its own method, called
 * unconditionally.
 *
 * The super administrator and the other roles are not limited: they see
 * everything, and the filter by brand (the tenant) is what narrows their
 * screen.
 */
trait ScopeCarteraComercial
{
    /**
     * Limits the query to the companies of the commercial that is logged in.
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

        $query->whereIn($columna, function ($q) use ($user) {
            $q->select('entidad_id')
                ->from('entidad_usuario')
                ->where('usuario_id', $user->id);
        });
    }
}
