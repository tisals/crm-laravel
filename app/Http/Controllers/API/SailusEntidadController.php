<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\API\Concerns\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Entidad;
use Illuminate\Http\JsonResponse;

class SailusEntidadController extends Controller
{
    use ApiResponse;

    public function show(int $id): JsonResponse
    {
        $entidad = Entidad::find($id);

        if (! $entidad) {
            return $this->errorResponse('Cuenta no encontrada', 404);
        }

        return $this->successResponse([
            'id' => $entidad->id,
            'nombre' => $entidad->nombre,
            'plan_type' => null, // No hay mapeo plan→entidad aún
            'status' => $entidad->estado,
            // The tenant of the entity. Mercury derives the tenant of its
            // snapshots (entities and people) from THIS field and fails
            // closed when it is missing: without it the sync of the
            // entities and the people cannot land in any brand.
            'tenant_id' => app(\App\Frio\Services\FiltroTenantService::class)
                ->tenantDeEntidad($entidad->id),
        ]);
    }
}
