<?php

namespace App\Application\UseCases\Usuario;

use App\Application\Services\IdentidadTenantService;
use Illuminate\Support\Facades\DB;

/**
 * Returns the full identity bundle for an arbitrary user (admin-only).
 *
 * Different from GetMyIdentityUseCase (which reads the self-service snapshot):
 * - This one computes live (no snapshot), since it's used for admin previews
 *   where the target user_id is arbitrary and may not have a fresh snapshot.
 * - Cached 60s in Redis (admin traffic is lower, so 60s is OK).
 * - Includes `rol_defaults_by_app: { app_slug => [vista,...] }` so the admin
 *   matrix UI can show what each app inherits from the user's rol, even
 *   when those defaults are read from `permisos(rol_id, vista)` (not per app).
 *
 * Connection note: uses `mysql_read` when actually configured as a replica
 * (host/port different from `mysql`); otherwise falls back to the default
 * connection. This matches the BaseRepository pattern and avoids the
 * PDO transaction-isolation issue that breaks `RefreshDatabase` tests.
 */
class GetUserIdentityUseCase
{
    private const CACHE_TTL = 60; // 60s

    private const CACHE_PREFIX = 'auth:user:identity:';

    public function __construct(
        private IdentidadTenantService $identidad,
    ) {}

    public function execute(int $targetUserId, ?int $requestingUserId = null): ?array
    {
        $cacheKey = self::CACHE_PREFIX."{$targetUserId}:{$requestingUserId}:v2";

        return cache()->remember($cacheKey, self::CACHE_TTL, function () use ($targetUserId) {
            return $this->compute($targetUserId);
        });
    }

    private function compute(int $targetUserId): ?array
    {
        $conn = $this->readConnection();

        // 1. Load user + rol.
        //    Note: `roles` table has NO `es_super_admin` column in main
        //    (was in feature/multi-app-access-and-fixes that never merged).
        //    SuperAdmin is identified by `permisos.vista='*'` for the rol.
        $user = DB::connection($conn)
            ->table('usuarios')
            ->join('roles', 'usuarios.rol_id', '=', 'roles.id')
            ->where('usuarios.id', $targetUserId)
            ->whereNull('usuarios.deleted_at')
            ->select(
                'usuarios.id',
                'usuarios.nombre',
                'usuarios.email',
                'usuarios.rol_id',
                'roles.nombre as rol_nombre',
                'usuarios.estado'
            )
            ->first();

        if (! $user) {
            return null;
        }

        // 2. Apps: the super administrator reaches EVERY app of the catalog
        //    (the same rule the identity bundle applies); the rest reach
        //    the apps of the tenants they belong to.
        $scoped = DB::connection($conn)
            ->table('usuario_app_permisos')
            ->where('usuario_id', $targetUserId)
            ->whereNull('deleted_at')
            ->select('app_id', 'vista')
            ->get();

        // 3. Rol default permissions (including `vista='*'` wildcard if present)
        $rolDefaults = DB::connection($conn)
            ->table('permisos')
            ->where('rol_id', $user->rol_id)
            ->whereNull('deleted_at')
            ->pluck('vista')
            ->toArray();

        $rolEsSuperAdmin = in_array('*', $rolDefaults, true);

        // 4. Compose scoped per app + effective permissions
        $apps = array_map(function (array $a) use ($scoped, $rolDefaults) {
            $scopedSet = collect($scoped)
                ->where('app_id', $a['id'])
                ->pluck('vista')
                ->unique()
                ->sort()
                ->values()
                ->toArray();

            $effSet = collect($scopedSet)->merge($rolDefaults)->unique()->sort()->values();

            return [
                'id' => $a['id'],
                'slug' => $a['slug'],
                'nombre' => $a['nombre'],
                'tipo' => $a['tipo'],
                'auth_type' => $a['auth_type'],
                'activo' => $a['activo'],
                'entidades_count' => $a['entidades_count'],
                // The role he holds IN this app (the N:M). The screen of
                // the user edits these: a user has one global role and a
                // role in each app he reaches.
                'rol' => $a['rol'] ?? null,
                'rol_id' => $a['rol_id'] ?? null,
                'permisos_scoped' => $scopedSet,
                'permisos_efectivos' => $effSet->toArray(),
            ];
        }, $this->identidad->appsDe($targetUserId, (int) $user->rol_id));

        return [
            'user' => [
                'id' => (int) $user->id,
                'nombre' => $user->nombre,
                'email' => $user->email,
                'estado' => $user->estado,
                'rol' => [
                    'id' => (int) $user->rol_id,
                    'nombre' => $user->rol_nombre,
                    'es_super_admin' => $rolEsSuperAdmin,
                ],
            ],
            'rol_defaults' => collect($rolDefaults)->filter(fn ($v) => $v !== '*')->unique()->sort()->values()->toArray(),
            'apps' => $apps,
            'scope_label' => 'v1',
            'computed_at' => now()->toIso8601String(),
            'cache_ttl_seconds' => self::CACHE_TTL,
        ];
    }

    /**
     * Returns 'mysql_read' if a real read replica is configured (host/port
     * different from `mysql`); otherwise the default connection. This
     * mirrors the BaseRepository pattern added in Phase 2 to avoid
     * PDO transaction-isolation issues in tests.
     */
    private function readConnection(): string
    {
        $replica = config('database.connections.mysql_read');
        $master = config('database.connections.mysql');
        if (! $replica || ! $master) {
            return 'mysql';
        }
        $replicaHost = $replica['host'] ?? null;
        $masterHost = $master['host'] ?? null;
        $replicaPort = $replica['port'] ?? null;
        $masterPort = $master['port'] ?? null;

        if (($replicaHost !== $masterHost) || ($replicaPort !== $masterPort)) {
            return 'mysql_read';
        }

        return 'mysql';
    }
}
