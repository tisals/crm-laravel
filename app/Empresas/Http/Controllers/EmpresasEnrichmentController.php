<?php

namespace App\Empresas\Http\Controllers;

use App\Empresas\Application\Services\EnriquecerEmpresaService;
use App\Empresas\Application\Services\ServiceResultStatus;
use App\Empresas\Domain\Ports\EnriquecimientoRepository;
use App\Empresas\Http\Requests\EnriquecerEntidadRequest;
use App\Empresas\Http\Requests\SeleccionarCandidatoRequest;
use App\Empresas\Http\Resources\CandidatosResource;
use App\Empresas\Http\Resources\EnriquecimientoResource;
use App\Empresas\Infrastructure\Jobs\EnriquecerEmpresaJob;
use App\Http\Controllers\API\Concerns\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Entidad;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * PR5 of `complementar-entidad` — the enrichment endpoints.
 *
 *   POST /api/v1/entidad/{id}/enriquecer                  → queue (or run inline)
 *   GET  /api/v1/entidad/{id}/enriquecimiento/candidatos  → homonymia candidates
 *   POST /api/v1/entidad/{id}/enriquecer/seleccionar      → pick one candidate
 *
 * The controller stays thin: it resolves the entity, delegates to the
 * application service and shapes the response.
 */
class EmpresasEnrichmentController extends Controller
{
    use ApiResponse;

    public function __construct(
        private readonly EnriquecerEmpresaService $service,
        private readonly EnriquecimientoRepository $repository,
    ) {}

    /**
     * Trigger the enrichment of one entity.
     *
     * Async by default: the job is queued and the caller gets 202 with
     * `enrichment_status: 'pending'`. With `sync: true` (or a
     * `razon_social_or_nit` body) the pipeline runs inline and the resolved
     * payload comes back in the response.
     */
    public function enriquecer(EnriquecerEntidadRequest $request, int $id): JsonResponse
    {
        $entidad = Entidad::find($id);

        if ($entidad === null) {
            return $this->errorResponse('Entidad no encontrada.', 404);
        }

        $dominio = trim((string) ($request->input('dominio') ?: $entidad->dominio));
        $razonSocialONit = trim((string) $request->input('razon_social_or_nit'));
        // The legal name is the term the registry answers to; the domain is
        // only a hint (only 69% of the entities carry one).
        $nombre = trim((string) $entidad->nombre);

        if ($dominio === '' && $razonSocialONit === '' && $nombre === '') {
            return $this->errorResponse('no_dominio', 422);
        }

        $sync = $request->boolean('sync') || $razonSocialONit !== '';

        if ($sync) {
            $result = $this->service->execute($entidad->id, $dominio, false, $razonSocialONit ?: null);

            if ($result->status === ServiceResultStatus::Enriched && $result->enriched !== null) {
                return $this->successResponse(
                    new EnriquecimientoResource($result->enriched),
                    200,
                );
            }

            return $this->errorResponse(
                'enrichment_' . strtolower($result->status->value),
                $result->status === ServiceResultStatus::Failed ? 502 : 422,
            );
        }

        EnriquecerEmpresaJob::dispatch($entidad->id, $dominio !== '' ? $dominio : $nombre)->afterCommit();

        return $this->successResponse([
            'entidad_id' => $entidad->id,
            'enrichment_status' => 'pending',
            'queued' => true,
            // Id of THIS enrichment request. The enrichment event carries its
            // own id when the pipeline runs.
            'event_id' => (string) Str::uuid(),
        ], 202);
    }

    /**
     * The homonymia candidates awaiting a pick.
     */
    public function candidatos(int $id): JsonResponse
    {
        if (! $this->repository->needsSelection($id)) {
            return $this->errorResponse('No hay candidatos pendientes de selección.', 404);
        }

        $candidatos = $this->repository->candidatos($id);

        return $this->successResponse(CandidatosResource::collection($candidatos));
    }

    /**
     * Search the registry for the company — the manual search of the
     * homonymia screen.
     *
     * GET /api/v1/entidad/{id}/enriquecimiento/buscar?razon_social=...
     *
     * The automatic lookup only offers what it found by itself. When the
     * company is not there — a brand that is not the legal name, a
     * spelling the registry does not use — the user searches and picks.
     */
    public function buscar(Request $request, int $id): JsonResponse
    {
        $termino = trim((string) $request->query('razon_social', ''));

        if ($termino === '') {
            return $this->errorResponse('Falta el término de búsqueda (razon_social).', 422);
        }

        $candidatos = $this->service->buscarCandidatos($termino);

        return $this->successResponse(CandidatosResource::collection($candidatos));
    }

    /**
     * Resolve the candidate the user picked.
     */
    public function seleccionar(SeleccionarCandidatoRequest $request, int $id): JsonResponse
    {
        $candidato = (array) $request->input('candidato', []);

        $result = $this->service->seleccionarCandidato(
            $id,
            (string) ($candidato['razon_social'] ?? ''),
            (string) ($candidato['nit'] ?? ''),
        );

        if ($result->status === ServiceResultStatus::Enriched && $result->enriched !== null) {
            return $this->successResponse(new EnriquecimientoResource($result->enriched), 200);
        }

        return $this->errorResponse(
            'enrichment_' . strtolower($result->status->value),
            $result->status === ServiceResultStatus::Failed ? 502 : 422,
        );
    }
}
