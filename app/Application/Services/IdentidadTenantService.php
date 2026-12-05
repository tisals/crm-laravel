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
    /**
     * The apps the user has access to, with the permissions of each one.
     *
     * Two access models:
     *   - the administrator (rol_id 1): every app of the catalog.
     *   - the rest: the apps reachable through the tenant membership
     *     (entidad_usuario -> app_entidad -> apps).
     *
     * @return array<int, array{id:int, slug:string, nombre:string, tipo:string, auth_type:string, entidades_count:int, permisos:array<int,string>}>
     */
    public function appsDe(int $userId, int $rolId): array
    {
        $conn = $this->readConnection();

        if ($rolId === 1) {
            $appsQuery = $conn
                ->table('apps')
                ->leftJoin('app_entidad', function ($join) {
                    $join->on('app_entidad.app_id', '=', 'apps.id')
                        ->where('app_entidad.estado', 'Activo');
                })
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
            ->groupBy('apps.id', 'apps.slug', 'apps.nombre', 'apps.tipo', 'apps.auth_type')
            ->select(
                'apps.id',
                'apps.slug',
                'apps.nombre',
                'apps.tipo',
                'apps.auth_type',
                DB::raw('COUNT(DISTINCT app_entidad.entidad_id) as entidades_count')
            )
            ->orderBy('apps.nombre')
            ->get()
            ->map(function ($row) use ($userId, $conn) {
                $permisos = $conn
                    ->table('usuario_app_permisos')
                    ->where('usuario_id', $userId)
                    ->where('app_id', $row->id)
                    ->whereNull('deleted_at')
                    ->orderBy('vista')
                    ->pluck('vista')
                    ->all();

                return [
                    'id' => (int) $row->id,
                    'slug' => $row->slug,
                    'nombre' => $row->nombre,
                    'tipo' => $row->tipo,
                    'auth_type' => $row->auth_type,
                    'entidades_count' => (int) $row->entidades_count,
                    'permisos' => $permisos,
                ];
            })
            ->all();
    }

    /**
     * The tenants the user belongs to, each with the apps of that tenant.
     *
     * The apps come as SLUGS: that is what the SSO membership check of
     * Mercury reads (`app_slug in tenants[].apps`).
     *
     * @return array<int, array{id:int, nombre:string, dominio:?string, linea:?string, apps:array<int,string>}>
     */
    public function tenantsDe(int $userId): array
    {
        $conn = $this->readConnection();

        return $conn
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
            ->get(['e.id', 'e.nombre', 'e.dominio'])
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
     */
    private function readConnection(): \Illuminate\Database\Connection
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
