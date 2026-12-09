<?php

namespace App\Http\Controllers\API;

use App\Frio\Services\FiltroTenantService;
use App\Http\Controllers\API\Concerns\ApiResponse;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

/**
 * The TENANTS of the house.
 *
 * A tenant is the entity that has the apps marked (app_entidad): the
 * brands that operate an app (Deseguridad.net, Tecnoinnsoft SAS BIC).
 * The filter of the header works with these, NOT with the eight thousand
 * companies of the directory: an entity is a client, a tenant is the
 * brand that serves it.
 */
class TenantController extends Controller
{
    use ApiResponse;

    public function __construct(
        private readonly FiltroTenantService $tenants,
    ) {}

    public function index(): JsonResponse
    {
        $tenants = $this->tenants->tenants()->map(fn ($tenant) => [
            'id' => $tenant->id,
            'nombre' => $tenant->nombre,
            'dominio' => $tenant->dominio,
            'estado' => $tenant->estado,
            'linea' => $this->tenants->lineaDe($tenant->id),
            // How many companies this brand sees: the answer to "is this
            // filter showing what I think it is showing".
            'clientes' => $this->tenants->clientesDe($tenant->id),
        ])->values();

        return $this->successResponse([
            'tenants' => $tenants,
            'total' => $tenants->count(),
        ]);
    }
}
