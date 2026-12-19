<?php

namespace App\Application\UseCases\Usuario;

use App\Application\Services\MultiAppRbacService;
use App\Application\UseCases\Me\GetMyAppPermissionsUseCase;
use App\Application\UseCases\Me\GetMyAppsUseCase;
use App\Application\UseCases\Me\GetMyIdentityUseCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The role a user holds in an app.
 *
 * The relation N:M between users and apps: one user, many apps, one role
 * in each. It is what makes "Comercial en el CRM y administradora de
 * Vesta" expressible.
 */
class AsignarRolEnAppUseCase
{
    public function __construct(
        private MultiAppRbacService $rbacService,
        private GetMyIdentityUseCase $getMyIdentityUseCase,
        private GetMyAppsUseCase $getMyAppsUseCase,
        private GetMyAppPermissionsUseCase $getMyAppPermissionsUseCase,
    ) {}

    /**
     * The role the user holds in the app (and the one it had before).
     *
     * @return array{rol: ?array, anterior: ?array}
     */
    public function execute(int $usuarioId, int $appId, int $rolId): array
    {
        $anterior = DB::table('usuario_app_rol')
            ->where('usuario_id', $usuarioId)
            ->where('app_id', $appId)
            ->whereNull('usuario_app_rol.deleted_at')
            ->join('roles', 'roles.id', '=', 'usuario_app_rol.rol_id')
            ->first(['usuario_app_rol.rol_id', 'roles.nombre']);

        DB::table('usuario_app_rol')->updateOrInsert(
            ['usuario_id' => $usuarioId, 'app_id' => $appId],
            ['rol_id' => $rolId, 'updated_at' => now(), 'deleted_at' => null]
        );

        // The role of a user in an app changes what the app answers him:
        // the caches of the identity and of the RBAC have to go.
        $this->rbacService->invalidateAllForUser($usuarioId);
        $this->olvidarCaches($usuarioId, $appId);

        Log::info('usuario_app_rol.asignado', [
            'usuario_id' => $usuarioId,
            'app_id' => $appId,
            'rol_id' => $rolId,
            'rol_anterior' => $anterior->rol_id ?? null,
        ]);

        return [
            'rol' => ['id' => $rolId, 'nombre' => $this->nombreDelRol($rolId)],
            'anterior' => $anterior ? ['id' => (int) $anterior->rol_id, 'nombre' => $anterior->nombre] : null,
        ];
    }

    /**
     * Leave the user without a role of his own in that app (he falls
     * back to his global role).
     */
    public function quitar(int $usuarioId, int $appId): bool
    {
        $borrados = DB::table('usuario_app_rol')
            ->where('usuario_id', $usuarioId)
            ->where('app_id', $appId)
            ->whereNull('usuario_app_rol.deleted_at')
            ->update(['deleted_at' => now(), 'updated_at' => now()]);

        $this->rbacService->invalidateAllForUser($usuarioId);
        $this->olvidarCaches($usuarioId, $appId);

        return $borrados > 0;
    }

    /**
     * The identity bundle of the user travels with his role in the app,
     * and so does the list of the clients of that app: both caches have
     * to go when the role changes.
     */
    private function olvidarCaches(int $usuarioId, int $appId): void
    {
        $this->getMyIdentityUseCase->forgetCached($usuarioId);
        $this->getMyAppsUseCase->forgetCached($usuarioId);

        $slug = DB::table('apps')->where('id', $appId)->value('slug');

        if ($slug !== null) {
            $this->getMyAppPermissionsUseCase->forgetCached($usuarioId, (string) $slug);
        }
    }

    private function nombreDelRol(int $rolId): ?string
    {
        return DB::table('roles')
            ->where('id', $rolId)
            ->whereNull('deleted_at')
            ->value('nombre');
    }
}
