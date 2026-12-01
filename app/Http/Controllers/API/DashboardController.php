<?php

namespace App\Http\Controllers\API;

use App\Application\UseCases\Dashboard\GetDashboardSnapshotUseCase;
use App\Http\Controllers\API\Concerns\ApiResponse;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    use ApiResponse;

    public function __construct(
        private GetDashboardSnapshotUseCase $dashboardUseCase,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $data = $this->dashboardUseCase->execute(
            comercialId: $request->integer('comercial_id') ?: null,
            fechaInicio: $request->query('fecha_inicio'),
            fechaFin: $request->query('fecha_fin'),
            authUser: $request->user(),
            // The entity filter of the header: every number on the screen
            // has to be that company's.
            entidadId: $request->integer('entidad_id') ?: null,
            // The TENANT filter (the brand): the screen is limited to the
            // clients of that tenant, not to one company.
            tenantId: $request->integer('tenant_id') ?: null,
        );

        return $this->successResponse($data);
    }
}
