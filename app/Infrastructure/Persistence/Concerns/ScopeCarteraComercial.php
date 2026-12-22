<?php

namespace App\Infrastructure\Persistence\Concerns;

use App\Frio\Services\FiltroTenantService;
use Illuminate\Support\Facades\Auth;

/**
 * The scope of the user who is logged in.
 *
 * The system is MULTITENANT: every user works one tenant (the brand).
 * The tenant has its users: the ones that have the row of
 * `entidad_usuario` pointing at the entity of the tenant, with a role
 * assigned. It applies to EVERY role: the commercial of the house, the
 * one of operations, the one of finances.
 *
 * The scope of that user is the brand: its clients and the opportunities
 * of its line.
 *
 * A user without a brand (no link, or a link to more than one: the
 * ambiguity is reported in the log and is not guessed) works his
 * PORTFOLIO: the companies assigned to him.
 *
 * A brand in the REQUEST (the filter of the header) is an explicit
 * choice and it wins: that is how the super administrator looks at one
 * brand at a time.
 *
 * All of them are PERMISSIONS, not convenience filters: they cannot
 * depend on whether the request happened to carry another filter. They
 * used to live inside applyFilters(), which the repositories only called
 * when there was some filter: opening a screen without filtering showed
 * the WHOLE directory to a commercial with two companies.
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
     * Whether the request chose a brand (the filter of the header).
     *
     * It reads the SAME array of filters that the tenant filter reads:
     * if the two disagree, the scope and the filter would contradict
     * each other (the scope would stand aside and no filter would run).
     *
     * The brand of the request is the scope ONLY when the user may
     * choose that brand: the super administrator (that is what the
     * filter of the header is for) or a user naming his own brand.
     * Otherwise the request does not choose anything: the scope of the
     * user stays in force, because honoring a brand the user may not
     * choose would let any commercial read the portfolio of the brand
     * next door.
     */
    protected function marcaElegidaEnLaPeticion(array $filters = []): bool
    {
        return $this->marcaPedidaAplicable($filters) !== null;
    }

    /**
     * The brand the request names, when the user may choose it.
     *
     * Null means "the request does not choose a brand": either it does
     * not name one, or it names one the user may not look at.
     */
    protected function marcaPedidaAplicable(array $filters = []): ?int
    {
        $pedida = $this->marcaPedidaEnLaPeticion($filters);

        if ($pedida === null) {
            return null;
        }

        return app(FiltroTenantService::class)->puedeElegirMarca(Auth::user(), $pedida)
            ? $pedida
            : null;
    }

    /**
     * The brand the request names, or null when it names none.
     *
     * The filters array wins over the raw request: it is the whitelist
     * the controller built, and it is the same array the tenant filter
     * reads (the two must not contradict each other).
     */
    protected function marcaPedidaEnLaPeticion(array $filters = []): ?int
    {
        $pedida = $filters['tenant_id'] ?? request()->input('tenant_id');

        if ($pedida === null || $pedida === '' || ! is_numeric($pedida)) {
            return null;
        }

        $pedida = (int) $pedida;

        return $pedida > 0 ? $pedida : null;
    }

    /**
     * Limits the query to the companies the user can see.
     *
     * The column is the one that holds the company (entidad.id,
     * oportunidad.entidad_id, contacto.entidad_id, seguimiento.entidad_id).
     */
    protected function scopeCarteraDelComercial($query, string $columna = 'entidad_id', array $filters = []): void
    {
        // The ADMIN screens (the form of the user) need to find ANY
        // company to link it to an account: that is not the commercial's
        // work list, it is the directory of the house. Only the callers
        // who may administer users get it.
        if ($this->esBusquedaDeAdministracion()) {
            return;
        }

        if ($this->marcaElegidaEnLaPeticion($filters)) {
            // The brand of the request is the scope: it is applied by the
            // filter of the tenant.
            return;
        }

        $usuario = Auth::user();

        if (! $usuario) {
            return;
        }

        if ($this->aplicarAlcanceDelRol($query, $columna, $usuario)) {
            return;
        }

        $marca = $this->marcaDelUsuario();

        if ($marca !== null) {
            // The scope of the brand: the companies that are its clients.
            app(FiltroTenantService::class)->aplicarEntidades($query, $marca, $columna);

            return;
        }

        if ($usuario->rol?->nombre !== 'Comercial') {
            return;
        }

        // No brand: the companies assigned to him.
        $query->whereIn($columna, function ($q) use ($usuario) {
            $q->select('entidad_id')
                ->from('entidad_usuario')
                ->where('usuario_id', $usuario->id);
        });
    }

    /**
     * Whether this request is the ADMIN search of the directory.
     *
     * The form of the user links an account to a company: the admin has to
     * find the company by name or NIT, and it is usually NOT in his
     * commercial portfolio (the client of a client is not his client).
     *
     * It is asked for explicitly (`para_usuarios`) and only the callers
     * who may administer users get it: the directory screen keeps the
     * scope, which is a permission and not a convenience.
     */
    private function esBusquedaDeAdministracion(): bool
    {
        if (! request()->boolean('para_usuarios')) {
            return false;
        }

        $usuario = Auth::user();

        if (! $usuario) {
            return false;
        }

        return app(\App\Application\Services\MultiAppRbacService::class)
            ->hasPermission((int) $usuario->id, null, 'usuarios.index');
    }

    /**
     * Limits a query of OPPORTUNITIES to what the user can see.
     *
     * The line of the brand, when he works one: an opportunity belongs to
     * the brand of its line. Otherwise, the portfolio of the commercial.
     */
    protected function scopeOportunidadesDelComercial($query, string $columnaEntidad = 'entidad_id', array $filters = []): void
    {
        if ($this->marcaElegidaEnLaPeticion($filters)) {
            return;
        }

        $usuario = Auth::user();

        if (! $usuario) {
            return;
        }

        if ($this->aplicarAlcanceDelRol($query, $columnaEntidad, $usuario)) {
            return;
        }

        $marca = $this->marcaDelUsuario();

        if ($marca !== null) {
            app(FiltroTenantService::class)->aplicarOportunidades($query, $marca);

            return;
        }

        if ($usuario->rol?->nombre !== 'Comercial') {
            return;
        }

        $query->whereIn($columnaEntidad, function ($q) use ($usuario) {
            $q->select('entidad_id')
                ->from('entidad_usuario')
                ->where('usuario_id', $usuario->id);
        });
    }

    /**
     * The scope that comes from the ROLE itself, not from the brand.
     *
     * Returns true when it already limited the query (the caller must
     * return without applying the brand scope).
     *
     *   - "Cliente": the CLIENT of a brand. It is not a commercial of
     *     ours. Its scope is the entity it is linked to (its own
     *     company) and nothing else. The brand scope does NOT apply (a
     *     client of Vesta is linked to a tenant that is not one of our
     *     two house brands, so the brand scope would not limit anything)
     *     and the role is not "Comercial", so without this branch
     *     NOTHING limited the query and the client saw the whole
     *     directory.
     *
     *   - The role that manages an APP (the leader of the BRP
     *     assistance): its scope is the clients of THAT app and nothing
     *     else (see config/alcance.php). Without this rule the
     *     psychologist of the program (who sees the companies that have
     *     Vesta) would have seen the whole directory.
     *
     *   - The roles of CARTERA (the psychologist who is not the leader):
     *     the entities assigned to them, like the commercial's
     *     portfolio. They attend the clients they were given, not every
     *     client of the app.
     */
    protected function aplicarAlcanceDelRol($query, string $columna, $usuario): bool
    {
        $rol = $usuario->rol?->nombre;

        if ($rol === 'Cliente' || in_array($rol, config('alcance.cartera_por_rol', []), true)) {
            $query->whereIn($columna, function ($q) use ($usuario) {
                $q->select('entidad_id')
                    ->from('entidad_usuario')
                    ->where('usuario_id', $usuario->id);
            });

            return true;
        }

        $slugDeApp = config('alcance.app_por_rol.'.($rol ?? ''));

        if (! empty($slugDeApp)) {
            $query->whereIn($columna, function ($q) use ($slugDeApp) {
                $q->select('app_entidad.entidad_id')
                    ->from('app_entidad')
                    ->join('apps', 'apps.id', '=', 'app_entidad.app_id')
                    ->where('apps.slug', $slugDeApp)
                    ->where('app_entidad.estado', 'Activo');
            });

            return true;
        }

        return false;
    }
}
