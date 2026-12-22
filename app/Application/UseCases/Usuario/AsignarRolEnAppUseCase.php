<?php

namespace App\Application\UseCases\Usuario;

use App\Application\Exceptions\AsignacionNoPermitida;
use App\Application\Services\AlcanceRolService;
use App\Application\Services\MultiAppRbacService;
use App\Application\UseCases\Me\GetMyAppPermissionsUseCase;
use App\Application\UseCases\Me\GetMyAppsUseCase;
use App\Application\UseCases\Me\GetMyIdentityUseCase;
use App\Infrastructure\Webhook\IdentitySnapshotEmitter;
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
        private IdentitySnapshotEmitter $identitySnapshotEmitter,
        private AlcanceRolService $alcance,
    ) {}

    /**
     * The role the user holds in the app (and the one it had before).
     *
     * @return array{rol: ?array, anterior: ?array}
     */
    public function execute(int $usuarioId, int $appId, int $rolId): array
    {
        $this->verificarQueLaAppLePertenece($usuarioId, $appId, $rolId);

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
     * Apply the roles of a user in several apps at once.
     *
     * It is what the form of the user sends: the role he holds in each
     * app, so the screen does not have to make a request per app.
     *
     * @param  array<int, array{app_id: int, rol_id?: int|null}>  $rolesPorApp
     * @return array<int, array{app_id: int, rol: ?array}>  What was applied.
     */
    public function executeVarios(int $usuarioId, array $rolesPorApp): array
    {
        $resultado = [];

        foreach ($rolesPorApp as $item) {
            $appId = (int) ($item['app_id'] ?? 0);

            if ($appId <= 0) {
                continue;
            }

            $rolId = isset($item['rol_id']) && $item['rol_id'] !== null && $item['rol_id'] !== ''
                ? (int) $item['rol_id']
                : null;

            if ($rolId === null) {
                // Without a role of his own in that app, he falls back to
                // his global role.
                $this->quitar($usuarioId, $appId);

                $resultado[] = ['app_id' => $appId, 'rol' => null];

                continue;
            }

            $this->execute($usuarioId, $appId, $rolId);

            $resultado[] = ['app_id' => $appId, 'rol' => ['id' => $rolId, 'nombre' => $this->nombreDelRol($rolId)]];
        }

        return $resultado;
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

        // Mercury has to know it too: the role he holds in the app is
        // what the app reads to know whether he administers it.
        $this->identitySnapshotEmitter->emitFor($usuarioId);
    }

    private function nombreDelRol(int $rolId): ?string
    {
        return DB::table('roles')
            ->where('id', $rolId)
            ->whereNull('deleted_at')
            ->value('nombre');
    }

    /**
     * Un usuario CLIENTE solo puede tener el rol de las apps de SU ENTIDAD.
     *
     * El equipo (staff) recibe sus apps una por una en el menu de roles
     * por app, sin esta restriccion. El cliente no: sus apps son las que
     * contrato su entidad, y darle el rol de otra app seria abrirle algo
     * que no le corresponde.
     *
     * "Sin acceso" no tiene esta restriccion: NUNCA da acceso, solo quita
     * una app (y quitarla de una app que no tiene no hace nada).
     */
    private function verificarQueLaAppLePertenece(int $usuarioId, int $appId, int $rolId): void
    {
        $rolNombre = $this->nombreDelRol($rolId);

        if ($rolNombre === 'Sin acceso') {
            return;
        }

        $nombreDelRolGlobal = DB::table('usuarios')
            ->join('roles', 'roles.id', '=', 'usuarios.rol_id')
            ->where('usuarios.id', $usuarioId)
            ->whereNull('usuarios.deleted_at')
            ->whereNull('roles.deleted_at')
            ->value('roles.nombre');

        if (! $this->alcance->esCliente($nombreDelRolGlobal)) {
            return;
        }

        $laTiene = DB::table('entidad_usuario as eu')
            ->join('app_entidad as ae', 'ae.entidad_id', '=', 'eu.entidad_id')
            ->where('eu.usuario_id', $usuarioId)
            ->where('ae.app_id', $appId)
            ->where('ae.estado', 'Activo')
            ->exists();

        if (! $laTiene) {
            throw new AsignacionNoPermitida(
                'Un usuario Cliente solo puede tener el rol de las apps de su entidad. '
                .'Agregá la app a la entidad o usá un rol del equipo.'
            );
        }
    }
}
