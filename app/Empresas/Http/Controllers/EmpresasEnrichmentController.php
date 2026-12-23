<?php

namespace App\Empresas\Http\Controllers;

use App\Empresas\Application\Services\EnriquecerEmpresaService;
use App\Empresas\Application\Services\ServiceResultStatus;
use App\Empresas\Domain\Ports\EnriquecimientoRepository;
use App\Empresas\Http\Requests\EnriquecerEntidadesRequest;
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
     * Fire the enrichment for ONE or SEVERAL entities: the bulk action of
     * the directory module.
     *
     * POST /api/v1/entidad/enriquecer
     *
     * Body: `{entidad_ids?: [1,2,3], estado?: 'needs_selection', forzar?: bool, limite?: int}`
     *
     * With `entidad_ids` the user fired the ones they selected; with
     * `estado` the whole population in that state (the pending homonymies,
     * for instance).
     */
    public function enriquecerVarias(EnriquecerEntidadesRequest $request): JsonResponse
    {
        $ids = array_map('intval', (array) $request->input('entidad_ids', []));
        $estado = trim((string) $request->input('estado', ''));
        $forzar = $request->forzar();
        $limite = $request->limite();

        if ($ids === [] && $estado === '') {
            return $this->errorResponse(
                'Indica las entidades (entidad_ids) o el estado (estado) a enriquecer.',
                422,
            );
        }

        if ($estado !== '') {
            $ids = Entidad::query()
                ->where('enrichment_status', $estado)
                ->orderBy('id')
                ->limit($limite)
                ->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->all();
        }

        $ids = array_slice(array_values(array_unique($ids)), 0, $limite);

        $entidades = Entidad::whereIn('id', $ids)->get()->keyBy('id');

        $encolados = [];
        $omitidos = [];

        foreach ($ids as $id) {
            $entidad = $entidades->get($id);

            if ($entidad === null) {
                $omitidos[] = $id;
                continue;
            }

            // The lookup term: the domain when there is one, the legal name
            // otherwise (the registry matches by name and has no domain).
            $termino = trim((string) $entidad->dominio);

            if ($termino === '') {
                $termino = trim((string) $entidad->nombre);
            }

            if ($termino === '') {
                $omitidos[] = $id;
                continue;
            }

            EnriquecerEmpresaJob::dispatch($entidad->id, $termino, $forzar)->afterCommit();

            $encolados[] = $entidad->id;
        }

        return $this->successResponse([
            'encolados' => count($encolados),
            'omitidos' => count($omitidos),
            'entidad_ids' => $encolados,
            'omitidos_ids' => $omitidos,
            'estado' => $estado !== '' ? $estado : null,
            'forzar' => $forzar,
        ], 202);
    }

    /**
     * Search the registry for the company: the manual search of the
     * homonymia screen.
     *
     * GET /api/v1/entidad/enriquecimiento/buscar?razon_social=...
     *
     * The automatic lookup only offers what it found by itself. When the
     * company is not there (a brand that is not the legal name, a spelling
     * the registry does not use) the user searches and picks.
     */
    public function buscar(Request $request): JsonResponse
    {
        $termino = trim((string) $request->query('razon_social', ''));

        if ($termino === '') {
            return $this->errorResponse('Falta el término de búsqueda (razon_social).', 422);
        }

        $limite = (int) $request->query('limite', 10);
        $candidatos = $this->service->buscarCandidatos($termino, max(1, min($limite, 50)));

        return $this->successResponse(CandidatosResource::collection($candidatos));
    }

    /**
     * Resolve the candidate the user picked.
     */
    public function seleccionar(SeleccionarCandidatoRequest $request, int $id): JsonResponse
    {
        $candidato = (array) $request->input('candidato', []);

        // "Dejarla como está y enriquecer": the company is resolved with
        // the tax id it ALREADY carries (the registry answers that
        // exactly) and keeps its name.
        if ($request->dejarComoEsta()) {
            $result = $this->service->dejarComoEsta($id);

            if ($result->status === ServiceResultStatus::Enriched && $result->enriched !== null) {
                return $this->successResponse(new EnriquecimientoResource($result->enriched), 200);
            }

            if ($result->status === ServiceResultStatus::Skipped) {
                return $this->successResponse([
                    'entidad_id' => $id,
                    'estado' => 'skipped',
                    'mensaje' => 'La empresa queda como está.',
                ], 200);
            }

            return $this->errorResponse(
                'enrichment_' . strtolower($result->status->value),
                $result->status === ServiceResultStatus::Failed ? 502 : 422,
            );
        }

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
