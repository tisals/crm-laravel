<?php

namespace App\Http\Controllers\API;

use App\Application\UseCases\Usuario\ListarRolesPorAppUseCase;
use App\Http\Controllers\API\Concerns\ApiResponse;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

/**
 * The administration of the roles BY APP.
 *
 * A user has ONE global role in the CRM and, in each app he reaches, the
 * role he holds there (the relation N:M of `usuario_app_rol`). This is
 * the screen that assigns those: Patricia Moreno is a Comercial in the
 * CRM and the administrator of Vesta, and that is said here, not in the
 * global role.
 */
class AppRolController extends Controller
{
    use ApiResponse;

    public function __construct(
        private ListarRolesPorAppUseCase $listarRolesPorAppUseCase,
    ) {}

    /**
     * GET /api/v1/apps/{appId}/roles
     * Who reaches the app and what role each one holds in it.
     */
    public function index(int $appId): JsonResponse
    {
        $resultado = $this->listarRolesPorAppUseCase->execute($appId);

        if ($resultado === null) {
            return $this->errorResponse('App no encontrada.', 404);
        }

        return $this->successResponse($resultado);
    }
}
