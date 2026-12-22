<?php

namespace App\Http\Controllers\API;

use App\Application\Exceptions\AsignacionNoPermitida;
use App\Application\UseCases\Usuario\AsignarRolEnAppUseCase;
use App\Application\UseCases\Usuario\GetUserIdentityUseCase;
use App\Application\UseCases\Usuario\GrantAppPermissionUseCase;
use App\Application\UseCases\Usuario\RevokeAppPermissionUseCase;
use App\Application\UseCases\Usuario\SyncAppPermissionsUseCase;
use App\Domain\Repositories\UsuarioAppPermisoRepositoryInterface;
use App\Http\Controllers\API\Concerns\ApiResponse;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The app-scoped permissions of a user.
 *
 * `usuario_app_permisos` is how a person is the ADMINISTRATOR of an app
 * without being an administrator of the CRM: the commercial who
 * administers Vesta is Comercial here and has the whole permission set
 * scoped to that app (the wildcard '*' is the way to say "I administer
 * this app", the same vocabulary the super administrator uses).
 *
 * The screen that shows them ("Permisos scopados por app") reads the
 * identity bundle of the user and writes through these endpoints. They
 * were routed but NOT implemented: every call answered 500 with "Call to
 * undefined method", so the screen could be opened but nothing could be
 * granted, revoked or reset.
 */
class UsuarioPermisoController extends Controller
{
    use ApiResponse;

    public function __construct(
        private GetUserIdentityUseCase $getUserIdentityUseCase,
        private GrantAppPermissionUseCase $grantAppPermissionUseCase,
        private RevokeAppPermissionUseCase $revokeAppPermissionUseCase,
        private SyncAppPermissionsUseCase $syncAppPermissionsUseCase,
        private AsignarRolEnAppUseCase $asignarRolEnAppUseCase,
        private UsuarioAppPermisoRepositoryInterface $repository,
    ) {}

    public function showIdentity(Request $request, int $userId): JsonResponse
    {
        $requestingUserId = $request->user()?->id;

        $bundle = $this->getUserIdentityUseCase->execute($userId, $requestingUserId);

        if ($bundle === null) {
            return $this->errorResponse('Usuario no encontrado.', 404);
        }

        return $this->successResponse($bundle);
    }

    /**
     * GET /usuarios/{userId}/apps/{appId}/permisos
     * The scoped permissions of the user in that app.
     *
     * The answer is the list of VISTAS (the strings the screen works
     * with), not the rows: the matrix shows and edits vistas.
     */
    public function index(int $userId, int $appId): JsonResponse
    {
        $permisos = $this->repository->findByUserAndApp($userId, $appId);

        $vistas = array_values(array_filter(array_map(
            fn ($p) => is_array($p) ? ($p['vista'] ?? null) : ($p->vista ?? null),
            $permisos
        )));

        return $this->successResponse([
            'usuario_id' => $userId,
            'app_id' => $appId,
            'permisos' => $vistas,
            'total' => count($vistas),
        ]);
    }

    /**
     * POST /usuarios/{userId}/apps/{appId}/permisos
     * Replace the whole list (the "Sync (replace-all)" of the screen).
     */
    public function sync(Request $request, int $userId, int $appId): JsonResponse
    {
        $data = $request->validate([
            'vistas' => ['present', 'array'],
            'vistas.*' => ['string', 'max:100'],
        ]);

        $this->syncAppPermissionsUseCase->execute($userId, $appId, $data['vistas']);

        $permisos = $this->repository->findByUserAndApp($userId, $appId);

        $vistas = array_values(array_filter(array_map(
            fn ($p) => is_array($p) ? ($p['vista'] ?? null) : ($p->vista ?? null),
            $permisos
        )));

        return $this->successResponse([
            'usuario_id' => $userId,
            'app_id' => $appId,
            'permisos' => $vistas,
            'total' => count($vistas),
        ]);
    }

    /**
     * POST /usuarios/{userId}/apps/{appId}/permisos/grant
     * Grant one permission (the wildcard '*' included: that is how the
     * user is said to administer the app).
     */
    public function grant(Request $request, int $userId, int $appId): JsonResponse
    {
        $data = $request->validate([
            'vista' => ['required', 'string', 'max:100'],
        ]);

        $resultado = $this->grantAppPermissionUseCase->execute($userId, $appId, $data['vista']);

        return $this->successResponse($resultado);
    }

    /**
     * POST /usuarios/{userId}/apps/{appId}/permisos/reset-to-role-defaults
     * Leave the user with the permissions of the rol (no overrides).
     */
    public function resetToRoleDefaults(int $userId, int $appId): JsonResponse
    {
        $removidos = $this->repository->deleteByUserAndApp($userId, $appId);

        return $this->successResponse([
            'removed_count' => $removidos,
            'permisos' => [],
        ], 200, 'Permisos restablecidos a los del rol.');
    }

    /**
     * DELETE /usuarios/{userId}/apps/{appId}/permisos/{vista}
     * Revoke one permission.
     */
    public function destroy(int $userId, int $appId, string $vista): JsonResponse
    {
        $this->revokeAppPermissionUseCase->execute($userId, $appId, $vista);

        return $this->successResponse(null, 200, 'Permiso revocado.');
    }

    /**
     * GET /usuarios/{userId}/apps/{appId}/rol
     * The role the user holds in that app, and the ones he could hold.
     */
    public function rolEnApp(int $userId, int $appId): JsonResponse
    {
        $actual = DB::table('usuario_app_rol as uar')
            ->join('roles as r', 'r.id', '=', 'uar.rol_id')
            ->where('uar.usuario_id', $userId)
            ->where('uar.app_id', $appId)
            ->whereNull('uar.deleted_at')
            ->whereNull('r.deleted_at')
            ->first(['r.id as id', 'r.nombre as nombre']);

        $roles = DB::table('roles')
            ->whereNull('deleted_at')
            ->orderBy('nombre')
            ->get(['id', 'nombre'])
            ->map(fn ($r) => ['id' => (int) $r->id, 'nombre' => $r->nombre])
            ->all();

        // The roles that are the administrators of THIS app (the app
        // declares them in config/alcance.php): the screen marks them so
        // the admin knows which one to pick.
        $administradores = config('alcance.rol_por_app.'.$this->slugDeLaApp($appId).'.admin', []);

        $roles = array_map(function (array $r) use ($administradores) {
            $r['es_admin_de_la_app'] = in_array($r['nombre'], (array) $administradores, true);

            return $r;
        }, $roles);

        return $this->successResponse([
            'usuario_id' => $userId,
            'app_id' => $appId,
            'rol' => $actual ? ['id' => (int) $actual->id, 'nombre' => $actual->nombre] : null,
            'roles_disponibles' => $roles,
        ]);
    }

    /**
     * POST /usuarios/{userId}/apps/{appId}/rol
     * Assign the role the user holds in that app.
     */
    public function asignarRolEnApp(Request $request, int $userId, int $appId): JsonResponse
    {
        $data = $request->validate([
            'rol_id' => ['required', 'integer', 'exists:roles,id'],
        ]);

        try {
            $resultado = $this->asignarRolEnAppUseCase->execute($userId, $appId, $data['rol_id']);
        } catch (AsignacionNoPermitida $e) {
            // La asignacion no se puede hacer (un cliente no puede
            // recibir el rol de una app que su entidad no tiene).
            return $this->errorResponse($e->getMessage(), 422);
        }

        return $this->successResponse($resultado);
    }

    /**
     * DELETE /usuarios/{userId}/apps/{appId}/rol
     * Leave the user without a role of his own in that app (he falls
     * back to his global role).
     */
    public function quitarRolEnApp(int $userId, int $appId): JsonResponse
    {
        $quitado = $this->asignarRolEnAppUseCase->quitar($userId, $appId);

        return $this->successResponse([
            'quitado' => $quitado,
        ]);
    }

    private function slugDeLaApp(int $appId): string
    {
        return (string) DB::table('apps')->where('id', $appId)->value('slug');
    }
}
