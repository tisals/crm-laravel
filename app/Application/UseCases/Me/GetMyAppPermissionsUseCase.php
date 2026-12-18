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
        $cacheKey = self::CACHE_PREFIX."{$userId}:{$appSlug}:v3";

        return Cache::remember($cacheKey, self::CACHE_TTL, function () use ($userId, $appSlug) {
            return $this->fetch($userId, $appSlug);
        });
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
