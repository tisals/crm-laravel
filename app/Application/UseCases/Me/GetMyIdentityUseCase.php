<?php

namespace App\Application\UseCases\Me;

use App\Application\Services\IdentidadTenantService;
use App\Models\UserIdentitySnapshot;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Computes and returns the identity bundle for a user.
 *
 * Bundle shape:
 *   {
 *     user: {id, nombre, email, rol_id, rol_nombre, estado},
 *     apps: [{id, slug, nombre, tipo, permisos: [vista, ...]}],
 *     permisos: [vista, ...],   // deduped union of core + scoped across all apps
 *     rol: {id, nombre},
 *     scope_label: 'v2',
 *     snapshot_at: ISO8601 timestamp
 *   }
 *
 * Resolution order:
 *   1. Redis cache hit (key: auth:me:identity:{userId}:v1, TTL 5min).
 *   2. Snapshot row exists, fresh (computed_at < 26h ago) AND not stale:
 *      serve from snapshot + cache it.
 *   3. Otherwise (missing, stale, or marked is_stale=1): recompute from
 *      DB, persist the snapshot row with is_stale=0, cache it, return.
 *
 * If Redis is unreachable at any point, fall back to direct DB reads
 * (graceful degradation, AC06 in ADD).
 */
class GetMyIdentityUseCase
{
    /** Cache TTL: 5 minutes. */
    private const CACHE_TTL_SECONDS = 300;

    /** Snapshot staleness threshold — see ADD-AUTH-001 §6.5 (24h+2h slack). */
    private const STALENESS_HOURS = 26;

    private const CACHE_KEY_PREFIX = 'auth:me:identity:';

    /**
     * The version of the shape of the bundle.
     *
     * v2: the entities of the bundle ARE the tenants of the user, and
     * each one carries its apps (the slugs): that is what the SSO
     * membership check of Mercury reads.
     *
     * v3: the role that manages an app (the psychologist leader of the
     * BRP assistance) reaches the WHOLE client list of that app, not the
     * entities someone happened to link it to.
     *
     * v4: the app-scoped permissions of the union are the ones of the
     * user (the join used to bring the grants of every user of the app).
     *
     * v5: every app carries the role the user has IN IT (`rol`), in the
     * vocabulary of that app: the apps decide with it whether the user
     * sees everything or only his own.
     *
     * It is bumped when the rules change: the snapshots of the previous
     * shape do not serve and the cache is a different key, so no one is
     * answered with the old bundle.
     */
    private const SCOPE_LABEL = 'v5';

    public function __construct(
        private IdentidadTenantService $identidad,
    ) {}

    public function execute(int $userId): ?array
    {
        $cacheKey = self::CACHE_KEY_PREFIX."{$userId}:".self::SCOPE_LABEL;

        // 1. Try Redis cache first (graceful on Redis down).
        try {
            $cached = Cache::get($cacheKey);
            if ($cached !== null) {
                return $cached;
            }
        } catch (Throwable $e) {
            Log::warning('identity.cache.read_failed', [
                'user_id' => $userId,
                'error' => $e->getMessage(),
            ]);
        }

        // 2. Try the snapshot row.
        $row = UserIdentitySnapshot::find($userId);

        if ($this->isSnapshotFresh($row)) {
            $payload = $row->payload_decoded;
            $this->cachePut($cacheKey, $payload);

            return $payload;
        }

        // 3. Recompute from DB.
        $payload = $this->computeFromDb($userId);
        if ($payload === null) {
            return null;
        }

        $this->persist($userId, $payload);
        $this->cachePut($cacheKey, $payload);

        return $payload;
    }

    /**
     * Forget the cached bundle of a user.
     *
     * The cache lives 5 minutes: a change of the rules must not be masked
     * by it (the refresh of the snapshot recomputes, but a cached bundle
     * would be served instead).
     *
     * It ALSO invalidates the SNAPSHOT, which is where the bundle comes
     * from. Without that, the read model survived a change of the role
     * (or of the entities) marked as fresh, and the next read served the
     * OLD bundle: the app did not see the new role, and the webhook to
     * Mercury pushed the old one.
     */
    public function forgetCached(int $userId): void
    {
        try {
            Cache::forget(self::CACHE_KEY_PREFIX."{$userId}:".self::SCOPE_LABEL);
        } catch (Throwable $e) {
            Log::warning('identity.cache.forget_failed', [
                'user_id' => $userId,
                'error' => $e->getMessage(),
            ]);
        }

        try {
            UserIdentitySnapshot::where('user_id', $userId)->update(['is_stale' => true]);
        } catch (Throwable $e) {
            Log::warning('identity.snapshot.invalidate_failed', [
                'user_id' => $userId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function isSnapshotFresh(?UserIdentitySnapshot $row): bool
    {
        if (! $row) {
            return false;
        }

        if ($row->is_stale) {
            return false;
        }

        if (! $row->computed_at) {
            return false;
        }

        // A snapshot of another shape does not serve: the bundle changed
        // and the old payload would answer a question that no longer
        // exists.
        if ($row->scope_label !== self::SCOPE_LABEL) {
            return false;
        }

        return $row->computed_at->gt(
            Carbon::now()->subHours(self::STALENESS_HOURS)
        );
    }

    /**
     * Live query: builds the bundle from the source tables. Returns null
     * if the user no longer exists.
     */
    private function computeFromDb(int $userId): ?array
    {
        $conn = $this->readConnection();

        $user = $conn
            ->table('usuarios')
            ->leftJoin('roles', 'usuarios.rol_id', '=', 'roles.id')
            ->where('usuarios.id', $userId)
            ->whereNull('usuarios.deleted_at')
            ->select(
                'usuarios.id',
                'usuarios.nombre',
                'usuarios.email',
                'usuarios.rol_id',
                'usuarios.estado',
                'roles.nombre as rol_nombre'
            )
            ->first();

        if (! $user) {
            return null;
        }

        // The apps the user reaches and the tenants he works with (each
        // one with its apps): the same answer the login of Mercury gets,
        // from the same place.
        $apps = $this->identidad->appsDe($userId, (int) $user->rol_id);
        $tenants = $this->identidad->tenantsDe($userId, (int) $user->rol_id);

        // The entities of the bundle ARE the tenants of the user. They
        // used to be filtered by state ('Propia'/'Activo', never a CRM
        // client), but a tenant is the entity that has the apps marked:
        // that is the definition, and it does not depend on the state.
        // Deduped union of core rol permissions + all scoped permissions
        // across every app the user is in.
        $corePermisos = $conn
            ->table('permisos')
            ->where('rol_id', $user->rol_id)
            ->whereNull('deleted_at')
            ->pluck('vista')
            ->all();

        // The app-scoped permissions OF THIS USER.
        //
        // The join used to filter only by the entity (`eu.usuario_id`), not
        // by the owner of the grant (`uap.usuario_id`): anyone linked to
        // an entity with an app active inherited the scoped permissions of
        // EVERY user of that app, the wildcard of the super admin
        // included. The commercial who administers Vesta was handing his
        // grants to every other commercial of the house.
        $scopedPermisos = $conn
            ->table('usuario_app_permisos as uap')
            ->join('app_entidad as ae', 'ae.app_id', '=', 'uap.app_id')
            ->join('entidad_usuario as eu', 'eu.entidad_id', '=', 'ae.entidad_id')
            ->where('uap.usuario_id', $userId)
            ->where('eu.usuario_id', $userId)
            ->where('ae.estado', 'Activo')
            ->whereNull('uap.deleted_at')
            ->distinct()
            ->pluck('uap.vista')
            ->all();

        $permisos = array_values(array_unique(array_merge($corePermisos, $scopedPermisos)));
        sort($permisos);

        return [
            'user' => [
                'id' => (int) $user->id,
                'nombre' => $user->nombre,
                'email' => $user->email,
                'rol_id' => (int) $user->rol_id,
                'rol_nombre' => $user->rol_nombre,
                'estado' => $user->estado,
            ],
            'rol' => [
                'id' => (int) $user->rol_id,
                'nombre' => $user->rol_nombre,
            ],
            'apps' => $apps,
            'entities' => $tenants,
            // The vocabulary of the SSO broker: it renames `entities` to
            // `tenants` when the answer does not have it, and its
            // membership check reads `tenants[].apps`.
            'tenants' => $tenants,
            'permisos' => $permisos,
            'scope_label' => self::SCOPE_LABEL,
            'snapshot_at' => Carbon::now()->toIso8601String(),
        ];
    }

    /**
     * Returns the connection to use for the read queries. Mirrors the
     * logic in `MultiAppRbacService::readConnection`: when `mysql_read`
     * points to the SAME host/port as the master `mysql` connection
     * (the dev / test / single-instance case), we fall back to the
     * master so the queries run inside the same transaction.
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

    private function persist(int $userId, array $payload): void
    {
        $now = Carbon::now();

        DB::table('user_identity_snapshot')->updateOrInsert(
            ['user_id' => $userId],
            [
                'payload' => json_encode($payload),
                'scope_label' => $payload['scope_label'] ?? self::SCOPE_LABEL,
                'computed_at' => $now,
                'is_stale' => false,
            ]
        );
    }

    private function cachePut(string $key, array $payload): void
    {
        try {
            Cache::put($key, $payload, self::CACHE_TTL_SECONDS);
        } catch (Throwable $e) {
            Log::warning('identity.cache.write_failed', [
                'key' => $key,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
