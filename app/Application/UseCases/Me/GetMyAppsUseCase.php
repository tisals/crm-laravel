<?php

namespace App\Application\UseCases\Me;

use App\Application\Services\IdentidadTenantService;
use Illuminate\Support\Facades\Cache;

/**
 * Returns the apps the authenticated user has access to, derived
 * transitively:
 *
 *   user -> entidad_usuario -> entidades -> app_entidad (estado='Activo')
 *        -> apps
 *
 * The deduped union across all the user's entities.
 *
 * The super administrator reaches EVERY app of the catalog: his reach
 * does not depend on rows in `entidad_usuario` (the same rule the
 * identity bundle applies, so both endpoints tell the same story).
 *
 * Cached 5min per (user_id, app-set-version) so that mass-assign ops
 * eventually propagate. The version segment is opaque ("v1") so we
 * can bump it later if we need a manual cache bust.
 */
class GetMyAppsUseCase
{
    private const CACHE_TTL = 300; // 5 minutes

    private const CACHE_PREFIX = 'auth:me:apps:';

    public function __construct(
        private IdentidadTenantService $identidad,
    ) {}

    public function execute(int $userId): array
    {
        // The version segment is bumped when the rules change (the scope by
        // role of a psychologist leader): a cached answer of the previous
        // shape would keep the old list for five minutes.
        $cacheKey = self::CACHE_PREFIX."{$userId}:v4";

        return Cache::remember($cacheKey, self::CACHE_TTL, function () use ($userId) {
            return $this->fetch($userId);
        });
    }

    /**
     * Forget the cached apps of a user.
     *
     * The role the user holds in an app travels with the list, so a
     * change of role must not be answered with the previous list.
     */
    public function forgetCached(int $userId): void
    {
        Cache::forget(self::CACHE_PREFIX."{$userId}:v4");
    }

    private function fetch(int $userId): array
    {
        // The same connection the identity bundle reads from: the master
        // unless `mysql_read` is a REAL replica. Reading from another
        // session of the same database answered with an empty view of
        // the data (the rows written in the transaction of the test were
        // not committed yet).
        $conn = $this->identidad->readConnection();

        $rolId = (int) $conn
            ->table('usuarios')
            ->where('id', $userId)
            ->value('rol_id');

        // The permissions per app are not part of this answer, so they
        // are not resolved (the endpoint publishes the apps, not their
        // permisos).
        $apps = $this->identidad->appsDe($userId, $rolId, conPermisos: false);

        $rows = array_map(fn ($app) => [
            'id' => $app['id'],
            'slug' => $app['slug'],
            'nombre' => $app['nombre'],
            'tipo' => $app['tipo'],
            'auth_type' => $app['auth_type'],
            'activo' => $app['activo'],
            'entidades_count' => $app['entidades_count'],
            // The role the user has IN THIS APP: the apps read it to know
            // whether the user sees everything or only his own.
            'rol' => $app['rol'] ?? null,
            'rol_id' => $app['rol_id'] ?? null,
        ], $apps);

        return [
            'apps' => $rows,
            'total' => count($rows),
        ];
    }
}
