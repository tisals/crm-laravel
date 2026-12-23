<?php

namespace App\Application\UseCases\Me;

use App\Application\Services\AlcanceRolService;
use App\Application\Services\IdentidadTenantService;
use Illuminate\Support\Facades\Cache;

/**
 * Returns the entities where the user has access to a specific app,
 * including the pivot metadata (estado, fecha_contrato, etc).
 *
 * Used by:
 *   GET /api/v1/me/apps/{slug}/permisos
 *
 * The super administrator reaches EVERY entity that has the app
 * contracted: his reach does not depend on rows in `entidad_usuario`.
 *
 * Returns null if the user has no access to the app at all.
 */
class GetMyAppPermissionsUseCase
{
    private const CACHE_TTL = 300; // 5 minutes

    private const CACHE_PREFIX = 'auth:me:apps:perms:';

    public function __construct(
        private IdentidadTenantService $identidad,
        private AlcanceRolService $alcance,
    ) {}

    public function execute(int $userId, string $appSlug): ?array
    {
        // The version segment is bumped when the rules change (the scope by
        // role of a psychologist leader): a cached answer of the previous
        // shape would keep saying "no permissions" for five minutes.
        $cacheKey = self::CACHE_PREFIX."{$userId}:{$appSlug}:v4";

        return Cache::remember($cacheKey, self::CACHE_TTL, function () use ($userId, $appSlug) {
            return $this->fetch($userId, $appSlug);
        });
    }

    /**
     * Whether the user is the administrator of the app.
     *
     * The role he holds IN THAT APP (the relation N:M of
     * `usuario_app_rol`) is what counts, and the app declares which of the
     * roles of the house are its administrators (config/alcance.php).
     *
     * When the user has no role assigned in the app, his GLOBAL role is
     * the one that counts (the super administrator administers every app).
     */
    private function esAdminDeLaApp($conn, int $userId, int $appId, string $slug, ?string $rolGlobal): bool
    {
        $administradores = config('alcance.rol_por_app.'.$slug.'.admin', []);

        if (! is_array($administradores) || $administradores === []) {
            return false;
        }

        $nombre = $conn
            ->table('usuario_app_rol as uar')
            ->join('roles as r', 'r.id', '=', 'uar.rol_id')
            ->where('uar.usuario_id', $userId)
            ->where('uar.app_id', $appId)
            ->whereNull('uar.deleted_at')
            ->whereNull('r.deleted_at')
            ->value('r.nombre');

        // Without a role of his own in that app, the global one decides.
        $nombre ??= $rolGlobal;

        return $nombre !== null && in_array($nombre, $administradores, true);
    }

    /**
     * Forget the cached answer of a user.
     *
     * The role a user holds in the app changes what the app answers him
     * (the administrator of an app receives all its clients), so the
     * cache of the previous answer must not survive the change.
     */
    public function forgetCached(int $userId, string $appSlug): void
    {
        Cache::forget(self::CACHE_PREFIX."{$userId}:{$appSlug}:v4");
    }

    private function fetch(int $userId, string $appSlug): ?array
    {
        // The same connection the identity bundle reads from: the master
        // unless `mysql_read` is a REAL replica. Reading from another
        // session of the same database answered with an empty view of
        // the data.
        $conn = $this->identidad->readConnection();

        $app = $conn
            ->table('apps')
            ->where('slug', $appSlug)
            ->whereNull('deleted_at')
            ->first();

        if (! $app) {
            return null;
        }

        // The user was EXCLUDED from this app (the per-app menu can take
        // an app away from someone who would inherit it): the answer is
        // the same as for an app he does not have at all.
        if (in_array((int) $app->id, $this->identidad->appsDenegadas($conn, $userId), true)) {
            return null;
        }

        $columns = [
            'entidad.id as entidad_id',
            'entidad.nombre as entidad_nombre',
            'entidad.identificacion',
            'app_entidad.estado',
            'app_entidad.fecha_contrato',
            'app_entidad.fecha_vencimiento',
            'app_entidad.notas',
        ];

        $rolId = (int) $conn->table('usuarios')->where('id', $userId)->value('rol_id');
        $rolNombre = $conn->table('roles')
            ->where('id', $rolId)
            ->whereNull('deleted_at')
            ->value('nombre');

        if ($this->identidad->esSuperAdmin($rolId)) {
            $entities = $conn
                ->table('app_entidad')
                ->join('entidad', 'entidad.id', '=', 'app_entidad.entidad_id')
                ->where('app_entidad.app_id', $app->id)
                ->where('app_entidad.estado', 'Activo')
                ->whereNull('entidad.deleted_at')
                ->select($columns)
                ->orderBy('entidad.nombre')
                ->get()
                ->map(fn ($r) => (array) $r)
                ->toArray();
        } elseif ($this->alcance->manejaUnaApp($rolNombre)) {
            // The role that MANAGES the app (the psychologist leader of the
            // BRP assistance): its reach is the WHOLE client list of the
            // app, not the entities someone happened to link it to.
            //
            // Without this branch the app answered with an empty list (the
            // user has no entities of its own) and the app showed "nothing
            // evaluated": the NITs it filters by came back empty.
            $entities = $conn
                ->table('app_entidad')
                ->join('entidad', 'entidad.id', '=', 'app_entidad.entidad_id')
                ->where('app_entidad.app_id', $app->id)
                ->where('app_entidad.estado', 'Activo')
                ->whereNull('entidad.deleted_at')
                ->select($columns)
                ->orderBy('entidad.nombre')
                ->get()
                ->map(fn ($r) => (array) $r)
                ->toArray();
        } elseif ($this->esAdminDeLaApp($conn, $userId, $app->id, $app->slug, $rolNombre)) {
            // The user is the ADMINISTRATOR of that app (the role he holds
            // in it is one of the app's administrators, config/alcance.php):
            // the commercial who administers Vesta without being an
            // administrator of the CRM.
            //
            // Its clients are the WHOLE list of the app, not the entities
            // of its commercial portfolio: those are the companies of the
            // house, not the clients of the program. With the portfolio the
            // app answered with NITs that match no client and the screen
            // showed "nothing evaluated".
            $entities = $conn
                ->table('app_entidad')
                ->join('entidad', 'entidad.id', '=', 'app_entidad.entidad_id')
                ->where('app_entidad.app_id', $app->id)
                ->where('app_entidad.estado', 'Activo')
                ->whereNull('entidad.deleted_at')
                ->select($columns)
                ->orderBy('entidad.nombre')
                ->get()
                ->map(fn ($r) => (array) $r)
                ->toArray();
        } else {
            $entities = $conn
                ->table('entidad_usuario')
                ->join('app_entidad', 'entidad_usuario.entidad_id', '=', 'app_entidad.entidad_id')
                ->join('entidad', 'entidad_usuario.entidad_id', '=', 'entidad.id')
                ->where('entidad_usuario.usuario_id', $userId)
                ->where('app_entidad.app_id', $app->id)
                ->where('app_entidad.estado', 'Activo')
                ->whereNull('entidad.deleted_at')
                ->select($columns)
                ->orderBy('entidad.nombre')
                ->get()
                ->map(fn ($r) => (array) $r)
                ->toArray();
        }

        return [
            'app' => [
                'id' => (int) $app->id,
                'slug' => $app->slug,
                'nombre' => $app->nombre,
                'tipo' => $app->tipo,
                'auth_type' => $app->auth_type,
            ],
            'permisos' => $entities,
            'total_entidades' => count($entities),
        ];
    }
}
