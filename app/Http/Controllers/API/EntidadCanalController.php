<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\API\Concerns\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Resources\EntidadCanalResource;
use App\Models\Entidad;
use App\Models\EntidadCanal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `complementar-entidad` — the contact channels of an entity.
 *
 *   GET /api/v1/entidad/{id}/canales
 *
 * A company is reached in several ways and each way may repeat, so the
 * channels live in their own table (`entidad_canal`) with a `tipo` that
 * says what each one is: telefono, movil, email, web, facebook, instagram,
 * linkedin, direccion…
 */
class EntidadCanalController extends Controller
{
    use ApiResponse;

    /**
     * GET /api/v1/entidad/{id}/canales
     *
     * The channels of the entity, the principal ones first.
     */
    public function index(Request $request, int $entidadId): JsonResponse
    {
        $entidad = Entidad::find($entidadId);

        if ($entidad === null) {
            return $this->errorResponse('Entidad no encontrada.', 404);
        }

        $canales = EntidadCanal::query()
            ->where('entidad_id', $entidadId)
            ->where('estado', 'Activo')
            ->orderByDesc('es_principal')
            ->orderBy('tipo')
            ->orderBy('id')
            ->get();

        return $this->successResponse(EntidadCanalResource::collection($canales));
    }
}
