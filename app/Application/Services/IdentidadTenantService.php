<?php

namespace App\Application\Services;

use Illuminate\Support\Facades\DB;

/**
 * The apps and the tenants of a user.
 *
 * The system is MULTITENANT: a user works one tenant (the brand), and
 * the tenant has the apps. The user reaches them by the row of
 * `entidad_usuario` that points at the entity of the tenant.
 *
 * Two consumers need the same answer:
 *
 *  - the LOGIN of Mercury (the SSO broker): it forwards the credentials
 *    to `/auth/token-exchange` and reads `apps` and `tenants` from the
 *    answer. Its JWT carries the `tenants` claim and the membership
 *    check of an app reads `tenants[].apps` (the SLUG of the app): a
 *    tenant without its apps fails the check.
 *
 *  - the identity bundle (`/me/identity`), which Mercury also reads.
 *
 * So the answer is the same in both: the apps of the user and the
 * tenants he belongs to, each with the apps of that tenant.
 */
class IdentidadTenantService
{
    public function __construct(
        private AlcanceRolService $alcance,
    ) {}

    /**
     * The NAME of the role, by its id.
     *
     * The `roles` table has no `es_super_admin` column: the super
     * administrator is the role NAMED `SuperAdmin`. Its id is NOT 1 by
     * contract — it depends on the order the roles were seeded (the
     * seeders resolve it by NAME for that very reason). Asking for
     * `rol_id = 1` handed the whole catalog to a role that was not the
     * administrator, and left the administrator with nothing.
     */
    public function esSuperAdmin(int $rolId): bool
    {
        if ($rolId <= 0) {
            return false;
        }

        return $this->readConnection()
            ->table('roles')
            ->where('id', $rolId)
            ->where('nombre', 'SuperAdmin')
            ->exists();
    }

    /**
     * The name of the role, or null when it has none.
     */
    private function rolNombre(\Illuminate\Database\Connection $conn, int $rolId): ?string
    {
        if ($rolId <= 0) {
            return null;
        }

        $nombre = $conn->table('roles')
            ->where('id', $rolId)
            ->whereNull('deleted_at')
            ->value('nombre');

        return is_string($nombre) ? $nombre : null;
    }

    /**
     * The apps the user has access to, with the permissions of each one.
     *
     * Two access models:
     *   - the administrator (the role named `SuperAdmin`): every app of
     *     the catalog.
     *   - the rest: the apps reachable through the tenant membership
     *     (entidad_usuario -> app_entidad -> apps).
     *
     * @param  bool  $conPermisos  when false, the per-app permissions are
     *                              not resolved (the callers that do not
     *                              publish them do not pay for them).
     * @return array<int, array{id:int, slug:string, nombre:string, tipo:string, auth_type:string, activo:int, entidades_count:int, permisos?:array<int,string>}>
     */
    public function appsDe(int $userId, int $rolId, bool $conPermisos = true): array
    {
        $conn = $this->readConnection();

        if ($this->esSuperAdmin($rolId)) {
            $appsQuery = $conn
                ->table('apps')
                ->leftJoin('app_entidad', function ($join) {
                    $join->on('app_entidad.app_id', '=', 'apps.id')
                        ->where('app_entidad.estado', 'Activo');
                })
                ->whereNull('apps.deleted_at');
        } elseif ($slugDeApp = $this->alcance->appDeRol($this->rolNombre($conn, $rolId))) {
            // The role that MANAGES an app (the psychologist leader of the
            // BRP assistance): it reaches that app and NO other, and the
            // entities it counts are the clients of the app.
            //
            // Without this branch the app did not even show up in the list
            // for a user with no entities of its own: the login through
            // Mercury denied it every app.
            $appsQuery = $conn
                ->table('apps')
                ->leftJoin('app_entidad', function ($join) {
                    $join->on('app_entidad.app_id', '=', 'apps.id')
                        ->where('app_entidad.estado', 'Activo');
                })
                ->where('apps.slug', $slugDeApp)
                ->whereNull('apps.deleted_at');
        } else {
            $appsQuery = $conn
                ->table('entidad_usuario')
                ->join('app_entidad', 'entidad_usuario.entidad_id', '=', 'app_entidad.entidad_id')
                ->join('apps', 'app_entidad.app_id', '=', 'apps.id')
                ->where('entidad_usuario.usuario_id', $userId)
                ->where('app_entidad.estado', 'Activo')
                ->whereNull('apps.deleted_at');
        }

        return $appsQuery
            ->groupBy('apps.id', 'apps.slug', 'apps.nombre', 'apps.tipo', 'apps.auth_type', 'apps.activo')
            ->select(
                'apps.id',
                'apps.slug',
                'apps.nombre',
                'apps.tipo',
                'apps.auth_type',
                'apps.activo',
                DB::raw('COUNT(DISTINCT app_entidad.entidad_id) as entidades_count')
            )
            ->orderBy('apps.nombre')
            ->get()
            ->map(function ($row) use ($userId, $conn, $conPermisos, $rolId) {
                $permisos = [];

                if ($conPermisos) {
                    $permisos = $conn
                        ->table('usuario_app_permisos')
                        ->where('usuario_id', $userId)
                        ->where('app_id', $row->id)
                        ->whereNull('deleted_at')
                        ->orderBy('vista')
                        ->pluck('vista')
                        ->all();
                }

                $app = [
                    'id' => (int) $row->id,
                    'slug' => $row->slug,
                    'nombre' => $row->nombre,
                    'tipo' => $row->tipo,
                    'auth_type' => $row->auth_type,
                    'activo' => (int) $row->activo,
                    'entidades_count' => (int) $row->entidades_count,
                ];

                if ($conPermisos) {
                    $app['permisos'] = $permisos;
                }

                // The role the user has IN THIS APP, in the vocabulary the
                // app understands (see config/alcance.php).
                //
                // The apps decide with it whether the user sees everything
                // or only his own: Vesta reads the name of the role from
                // the session ('superadmin', 'administrador de app',
                // 'psicólogo líder'). The role comes from `usuario_app_rol`:
                // the relation N:M between users and apps.
                $rolEnLaApp = $this->rolDeLaApp($conn, $userId, $row->slug, $rolId);

                $app['rol'] = $rolEnLaApp['rol'];
                $app['rol_id'] = $rolEnLaApp['rol_id'];

                return $app;
            })
            ->all();
    }

    /**
     * The role the user has IN AN APP.
     *
     * It comes from `usuario_app_rol`: the relation N:M between users and
     * apps. Patricia Moreno is a Comercial in the CRM and the
     * administrator of Vesta; Eliana is the psychologist leader in Vesta.
     *
     * When the user has no role assigned in that app, the GLOBAL role is
     * the answer (it is the best guess and it is what the app falls back
     * to).
     */
    private function rolDeLaApp($conn, int $userId, string $slug, int $rolId): array
    {
        $appId = $conn->table('apps')->where('slug', $slug)->value('id');

        if ($appId !== null) {
            $porApp = $conn
                ->table('usuario_app_rol as uar')
                ->join('roles as r', 'r.id', '=', 'uar.rol_id')
                ->where('uar.usuario_id', $userId)
                ->where('uar.app_id', $appId)
                ->whereNull('uar.deleted_at')
                ->whereNull('r.deleted_at')
                ->first(['r.id as rol_id', 'r.nombre as rol_nombre']);

            if ($porApp) {
                return [
                    'rol' => $porApp->rol_nombre,
                    'rol_id' => (int) $porApp->rol_id,
                ];
            }
        }

        return [
            'rol' => $this->rolNombre($conn, $rolId),
            'rol_id' => $rolId,
        ];
    }

    /**
     * The tenants the user belongs to, each with the apps of that tenant.
     *
     * The apps come as SLUGS: that is what the SSO membership check of
     * Mercury reads (`app_slug in tenants[].apps`).
     *
     * The super administrator reaches EVERY tenant of the house (the
     * entities with at least one active app). His reach does NOT depend
     * on rows in `entidad_usuario`: without them the bundle came back
     * with zero tenants and the SSO gate denied him every app.
     *
     * @return array<int, array{id:int, nombre:string, dominio:?string, linea:?string, apps:array<int,string>}>
     */
    public function tenantsDe(int $userId, int $rolId): array
    {
        $conn = $this->readConnection();

        if ($this->esSuperAdmin($rolId)) {
            $tenants = $conn
                ->table('entidad as e')
                ->join('app_entidad as ae', 'ae.entidad_id', '=', 'e.id')
                ->join('apps as a', 'a.id', '=', 'ae.app_id')
                ->where('ae.estado', 'Activo')
                ->whereNull('a.deleted_at')
                ->whereNull('e.deleted_at')
                ->groupBy('e.id', 'e.nombre', 'e.dominio')
                ->orderBy('e.nombre')
                ->get(['e.id', 'e.nombre', 'e.dominio']);
        } elseif ($slugDeApp = $this->alcance->appDeRol($this->rolNombre($conn, $rolId))) {
            // The role that manages an app: its tenants are the clients of
            // that app. The SSO membership check reads `tenants[].apps` (the
            // slug of the app), so a tenant without its apps fails it.
            $tenants = $conn
                ->table('entidad as e')
                ->join('app_entidad as ae', 'ae.entidad_id', '=', 'e.id')
                ->join('apps as a', 'a.id', '=', 'ae.app_id')
                ->where('ae.estado', 'Activo')
                ->where('a.slug', $slugDeApp)
                ->whereNull('a.deleted_at')
                ->whereNull('e.deleted_at')
                ->groupBy('e.id', 'e.nombre', 'e.dominio')
                ->orderBy('e.nombre')
                ->get(['e.id', 'e.nombre', 'e.dominio']);
        } else {
            $tenants = $conn
                ->table('entidad_usuario as eu')
                ->join('entidad as e', 'e.id', '=', 'eu.entidad_id')
                ->join('app_entidad as ae', 'ae.entidad_id', '=', 'e.id')
                ->join('apps as a', 'a.id', '=', 'ae.app_id')
                ->where('eu.usuario_id', $userId)
                ->where('ae.estado', 'Activo')
                ->whereNull('a.deleted_at')
                ->whereNull('e.deleted_at')
                ->groupBy('e.id', 'e.nombre', 'e.dominio')
                ->orderBy('e.nombre')
                ->get(['e.id', 'e.nombre', 'e.dominio']);
        }

        return $tenants
            ->map(function ($row) use ($conn) {
                $apps = $conn
                    ->table('app_entidad as ae')
                    ->join('apps as a', 'a.id', '=', 'ae.app_id')
                    ->where('ae.entidad_id', $row->id)
                    ->where('ae.estado', 'Activo')
                    ->whereNull('a.deleted_at')
                    ->orderBy('a.slug')
                    ->pluck('a.slug')
                    ->unique()
                    ->values()
                    ->all();

                return [
                    'id' => (int) $row->id,
                    'nombre' => $row->nombre,
                    'dominio' => $row->dominio,
                    'linea' => $this->lineaDe($row->dominio),
                    'apps' => $apps,
                ];
            })
            ->all();
    }

    /**
     * The line of business of a tenant, by its domain.
     */
    private function lineaDe(?string $dominio): ?string
    {
        return match (strtolower((string) $dominio)) {
            'deseguridad.net' => 'Deseguridad',
            'tecnoinnsoft.com' => 'Tecnoinnsoft',
            default => null,
        };
    }

    /**
     * The connection to use for the read queries.
     *
     * When `mysql_read` points to the SAME host/port as the master
     * `mysql` connection (the dev / test / single-instance case), it falls
     * back to the master: the queries have to run inside the same
     * transaction as the writes of the test.
     *
     * Public: the endpoints that read the same data as the identity
     * bundle (`/me/apps`, `/me/apps/{slug}/permisos`) must read it from
     * the SAME place, or they answer with a different (empty, in a test
     * transaction) view of it.
     */
    public function readConnection(): \Illuminate\Database\Connection
    {
        $readName = 'mysql_read';
        $readConfig = config("database.connections.{$readName}");
        $masterConfig = config('database.connections.mysql');

        if (! $readConfig || ! $masterConfig) {
            return DB::connection();
        }

        $isReplica = ($readConfig['host'] ?? null) !== ($masterConfig['host'] ?? null)
            || ($readConfig['port'] ?? null) !== ($masterConfig['port'] ?? null);

        return $isReplica ? DB::connection($readName) : DB::connection();
    }
}
