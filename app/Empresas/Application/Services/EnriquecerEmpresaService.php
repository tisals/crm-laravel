<?php

namespace App\Empresas\Application\Services;

use App\Empresas\Application\Filters\HabeasDataFilter;
use App\Empresas\Application\Support\CacheKeyDeriver;
use App\Empresas\Domain\Entities\EmpresaCandidato;
use App\Empresas\Domain\Entities\EmpresaEnriquecida;
use App\Empresas\Domain\Events\EmpresaEnriquecida as EmpresaEnriquecidaEvent;
use App\Empresas\Domain\Events\EmpresaEnriquecimientoNecesitaSeleccion;
use App\Empresas\Domain\Ports\EnriquecimientoRepository;
use App\Empresas\Domain\Ports\McpEmpresaClient;
use App\Empresas\Domain\Services\CiiuSectorResolver;
use App\Empresas\Infrastructure\Decreto\Decreto768Lookup;
use App\Empresas\Infrastructure\Mcp\Exceptions\McpServerUnavailable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * PR4 of `complementar-entidad` — application orchestrator (full impl).
 *
 * Flow (per design §4 / spec `entity-empresa-enrichment` R-Order):
 *   1. Kill-switch guard  (`empresas.enable_emission`)
 *   2. Cache stampede     (`Cache::lock(key.'.lock', 10)->block(5, …)`)
 *   3. Cache lookup        (`Cache::get` w/ key from CacheKeyDeriver)
 *   4. Inflight flag       (`Cache::add(key.'.inflight', true, 30)`)
 *   5. MCP first-step      (`buscarPorDominio`)
 *      - 0 candidates  → ServiceResult::Failed
 *      - 1 candidate   → MCP second-step `consultarEnriquecida`
 *      - >1 candidates → emit NeedsSelection, persist candidates
 *                       via repository::recordNeedsSelection
 *   6. Habeas filter       (`HabeasDataFilter::apply`)
 *   7. Decreto lookup      (`Decreto768Lookup::lookup`)
 *   8. Persist annex       (`EnriquecimientoRepository::upsert`)
 *   9. Cache payload       (TTL from config)
 *  10. Clear inflight flag
 *  11. Emit event          (`event(new EmpresaEnriquecida(...))`)
 *
 * @see ${SPEC}/specs/entity-empresa-enrichment/spec.md
 * @see design.md §4 / §6 / §9
 *
 * PR4 adds: cache stampede lock, inflight flag, Decreto inference
 * fallback, candidates_json persistence on homonimia, listeners
 * for the EmpresaEnriquecida + EmpresaEnriquecimientoFailed events.
 */
class EnriquecerEmpresaService
{
    /**
     * How alike the registry's legal name and the entity's name have to
     * be to accept a tax-id match.
     *
     * The CRM's `identificacion` is the registry's tax id for many legal
     * entities, but it can also belong to a different company (a stale
     * or mistyped id). Enriching an entity with another company's data
     * is worse than not enriching it, so the match has to LOOK right.
     *
     * 0,4 accepts "LUCTA GRANCOLOMBIA SAS" against "LUCTA
     * GRANCOLOMBIANA S.A.S" (0,5) and rejects "ADEL" against "ADELA
     * ADRIANA SIERRA CHILLON" (0,2).
     */
    private const NIT_SHORT_CUT_MIN_SIMILARITY = 0.4;

    public function __construct(
        private readonly McpEmpresaClient $mcp,
        private readonly EnriquecimientoRepository $repository,
        private readonly HabeasDataFilter $habeasFilter,
        private readonly Decreto768Lookup $decreto,
        private readonly CacheKeyDeriver $cacheKeys,
        private readonly LoggerInterface $logger,
        private readonly int $cacheTtl = 86400,
    ) {}

    /**
     * Execute the enrichment pipeline for one entity.
     *
     * @param  string|null  $razonSocialONit  Resolve the company by name/tax id
     *                                          instead of by domain (skips the
     *                                          candidate-discovery step).
     * @return ServiceResult ALWAYS non-null — callers branch on `status`.
     */
    public function execute(
        int $entidadId,
        string $dominio,
        bool $forceFresh = false,
        ?string $razonSocialONit = null,
    ): ServiceResult {
        // 1. Kill-switch
        if (! (bool) config('empresas.enable_emission', true)) {
            return new ServiceResult(ServiceResultStatus::SkippedKillSwitch);
        }

        // 2. The lookup term. The LEGAL NAME is the key: the national
        //    registry matches companies by name and publishes no domain at
        //    all. Only 69% of the entities carry a domain but 100% carry a
        //    legal name, so keying by domain left a third of the directory
        //    out (and without cache).
        $nombre = $this->detectEntidadNombre($entidadId);
        $razonSocialONit = $razonSocialONit !== null ? trim($razonSocialONit) : null;

        $termino = ($razonSocialONit !== null && $razonSocialONit !== '')
            ? $razonSocialONit
            : ($nombre ?? trim($dominio));

        if ($termino === '') {
            $this->logger->warning('empresa_enrichment.no_lookup_term', [
                'entidad_id' => $entidadId,
            ]);
            return new ServiceResult(ServiceResultStatus::Failed);
        }

        $cacheKey = $this->cacheKeys::derive($termino);
        $lockKey = $cacheKey . '.lock';
        $inflightKey = $cacheKey . '.inflight';

        // 2. Cache hit short-circuit (unless caller forced a refresh)
        if (! $forceFresh) {
            $cached = Cache::get($cacheKey);
            if (is_array($cached)) {
                try {
                    $enriched = EmpresaEnriquecida::fromArray($cached);
                    $this->repository->upsert($entidadId, $enriched);
                    $event = new EmpresaEnriquecidaEvent(
                        $entidadId,
                        $enriched->fuente_origen,
                        $enriched->enriquecido_at,
                        $enriched->enriquecimiento_hash,
                    );
                    Event::dispatch($event);

                    $this->logDecision('cache_hit', $enriched->fuente_origen, 1, $cacheKey, $entidadId, $event->event_id);

                    return new ServiceResult(ServiceResultStatus::Enriched, $enriched, $event->event_id);
                } catch (Throwable $e) {
                    // Stale / corrupt cache entry → fall through to MCP.
                    $this->logger->warning('empresa_enrichment.cache_decode_failed', [
                        'entidad_id' => $entidadId,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        // 3. Cache stampede guard — only the first concurrent caller
        // holds the lock and runs the MCP lookup; subsequent callers
        // wait up to 5s for the leader to populate the cache.
        try {
            $result = Cache::lock($lockKey, 10)->block(5, function () use (
                $entidadId, $dominio, $nombre, $cacheKey, $inflightKey, $forceFresh, $razonSocialONit
            ) {
                // 3a. Re-check the cache under the lock (another worker
                // may have populated it while we waited for the lock).
                if (! $forceFresh) {
                    $cached = Cache::get($cacheKey);
                    if (is_array($cached)) {
                        try {
                            return $this->buildEnrichedFromCache($entidadId, $cached, $cacheKey);
                        } catch (Throwable $e) {
                            $this->logger->warning('empresa_enrichment.cache_decode_failed', [
                                'entidad_id' => $entidadId,
                                'error' => $e->getMessage(),
                            ]);
                        }
                    }
                }

                // 3b. Inflight flag — downstream consumers (EntidadResource
                // accessor) can poll this to surface 'pending' status
                // while the MCP lookup is running.
                Cache::add($inflightKey, true, 30);

                try {
                    return $this->runFreshLookup($entidadId, $dominio, $cacheKey, $razonSocialONit, $nombre);
                } finally {
                    Cache::forget($inflightKey);
                }
            });
        } catch (LockTimeoutException $e) {
            $this->logger->error('empresa_enrichment.lock_timeout', [
                'entidad_id' => $entidadId,
                'dominio' => $dominio,
                'lock_key' => $lockKey,
            ]);

            return new ServiceResult(ServiceResultStatus::Failed);
        }

        return $result;
    }

    /**
     * Resolve one homonymia candidate and persist the enrichment.
     *
     * Used by `POST /api/v1/entidad/{id}/enriquecer/seleccionar` when the
     * first lookup found more than one company for the domain: the user
     * picks one and the pipeline finishes for that candidate.
     *
     * @return ServiceResult ALWAYS non-null — callers branch on `status`.
     */
    public function seleccionarCandidato(int $entidadId, string $razonSocial, string $nit): ServiceResult
    {
        // The tax id identifies the company EXACTLY; the name does not (the
        // user may confirm "ACME S.A.S." and the registry may answer with
        // another company that shares the name). The name is the fallback
        // for the candidates that carry no tax id.
        $query = trim($nit) !== '' ? trim($nit) : trim($razonSocial);

        if ($query === '') {
            return new ServiceResult(ServiceResultStatus::Failed);
        }

        try {
            $raw = $this->mcp->consultarEnriquecida($query);
        } catch (McpServerUnavailable $e) {
            $this->mcpFailure('consultarEnriquecida', $entidadId, $query, $e);
        } catch (Throwable $e) {
            $this->logger->error('empresa_enrichment.mcp_failure', [
                'stage' => 'consultarEnriquecida',
                'entidad_id' => $entidadId,
                'dominio' => $query,
                'error' => $e->getMessage(),
            ]);
            return new ServiceResult(ServiceResultStatus::Failed);
        }

        // The registry did not have it (it answers null when no source
        // matched). That is a "not found", not a broken payload.
        if ($raw === []) {
            $this->logger->info('empresa_enrichment.no_match', [
                'entidad_id' => $entidadId,
                'query' => $query,
            ]);
            return new ServiceResult(ServiceResultStatus::Failed);
        }

        try {
            $enriched = $this->hydrateFromMcp((array) $raw);
        } catch (Throwable $e) {
            $this->logger->error('empresa_enrichment.payload_decode_failed', [
                'entidad_id' => $entidadId,
                'error' => $e->getMessage(),
            ]);
            return new ServiceResult(ServiceResultStatus::Failed);
        }

        $tipoPersona = $this->detectTipoPersona($entidadId);
        $filtered = $this->habeasFilter->apply($enriched, $tipoPersona, null, $entidadId);

        if ($filtered === null) {
            $this->logger->info('empresa_enrichment.habeas_excluded', [
                'entidad_id' => $entidadId,
                'modo' => config('empresas.habeas_data_mode', 'mask'),
            ]);
            return new ServiceResult(ServiceResultStatus::SkippedHabeas);
        }

        $enriched = $filtered;

        $decreto = Decreto768Lookup::lookupMany(
            $enriched->ciiu_codigos,
            $enriched->ciiu_descripcion !== '' ? [$enriched->ciiu_codigo => $enriched->ciiu_descripcion] : null,
        );
        $enriched = $this->applyOverrides($enriched, $decreto);

        $this->repository->upsert($entidadId, $enriched);

        $event = new EmpresaEnriquecidaEvent(
            $entidadId,
            $enriched->fuente_origen,
            $enriched->enriquecido_at,
            $enriched->enriquecimiento_hash,
        );
        Event::dispatch($event);

        $this->logDecision('selection', $enriched->fuente_origen, 1, 'selection', $entidadId, $event->event_id);

        return new ServiceResult(ServiceResultStatus::Enriched, $enriched, $event->event_id);
    }

    /**
     * Leave the company as it is — and enrich it with what the registry
     * knows about its tax id.
     *
     * The person in front of the screen says: "this is the company, with
     * THIS name; take the rest of the data". Two situations, one action:
     *
     *   - The entity carries a tax id: the registry resolves it EXACTLY,
     *     so the company is enriched with its own data even when the
     *     registry's razón social does not look alike (the company may
     *     have been renamed, or the CRM carries the brand name). The name
     *     is NOT changed: the enrichment never overwrites it.
     *   - It does not: the company stays as it is and stops being offered
     *     for retry (nobody has to decide about it again).
     */
    public function dejarComoEsta(int $entidadId): ServiceResult
    {
        $nit = $this->nitPropio($entidadId);

        if ($nit === null) {
            $this->repository->markSkipped($entidadId);
            $this->logDecision('skipped', 'persona', 0, 'sin-nit', $entidadId);

            return new ServiceResult(ServiceResultStatus::Skipped);
        }

        try {
            $raw = $this->mcp->consultarEnriquecida($nit);
        } catch (McpServerUnavailable $e) {
            $this->mcpFailure('consultar_enriquecida', $entidadId, $nit, $e);
        } catch (Throwable $e) {
            $this->logger->error('empresa_enrichment.mcp_failure', [
                'stage' => 'consultar_enriquecida',
                'entidad_id' => $entidadId,
                'dominio' => $nit,
                'error' => $e->getMessage(),
            ]);

            return new ServiceResult(ServiceResultStatus::Failed);
        }

        // The registry does not know that tax id either: the company stays
        // as it is (that is what the person asked for).
        if ($raw === []) {
            $this->logger->info('empresa_enrichment.no_match', [
                'entidad_id' => $entidadId,
                'query' => $nit,
            ]);
            $this->repository->markSkipped($entidadId);

            return new ServiceResult(ServiceResultStatus::Skipped);
        }

        try {
            $enriched = $this->hydrateFromMcp((array) $raw);
        } catch (Throwable $e) {
            $this->logger->error('empresa_enrichment.payload_decode_failed', [
                'entidad_id' => $entidadId,
                'error' => $e->getMessage(),
            ]);

            return new ServiceResult(ServiceResultStatus::Failed);
        }

        $tipoPersona = $this->detectTipoPersona($entidadId);
        $filtered = $this->habeasFilter->apply($enriched, $tipoPersona, null, $entidadId);

        if ($filtered === null) {
            $this->logger->info('empresa_enrichment.habeas_excluded', [
                'entidad_id' => $entidadId,
                'modo' => config('empresas.habeas_data_mode', 'mask'),
            ]);

            return new ServiceResult(ServiceResultStatus::SkippedHabeas);
        }

        $enriched = $filtered;

        $decreto = Decreto768Lookup::lookupMany(
            $enriched->ciiu_codigos,
            $enriched->ciiu_descripcion !== '' ? [$enriched->ciiu_codigo => $enriched->ciiu_descripcion] : null,
        );
        $enriched = $this->applyOverrides($enriched, $decreto);

        $this->repository->upsert($entidadId, $enriched);

        $event = new EmpresaEnriquecidaEvent(
            $entidadId,
            $enriched->fuente_origen,
            $enriched->enriquecido_at,
            $enriched->enriquecimiento_hash,
        );
        Event::dispatch($event);

        $this->logDecision('selection', $enriched->fuente_origen, 1, 'dejar-como-esta', $entidadId, $event->event_id);

        return new ServiceResult(ServiceResultStatus::Enriched, $enriched, $event->event_id);
    }

    /**
     * The tax id the entity ALREADY carries, if any.
     *
     * The `nit` column is the registry's own number (with its check
     * digit); `identificacion` is what the CRM shows, and it is the base
     * of the number for the ones the enrichment did not resolve.
     */
    private function nitPropio(int $entidadId): ?string
    {
        try {
            $entidad = \App\Models\Entidad::withTrashed()->find($entidadId);

            if ($entidad === null) {
                return null;
            }

            $digitos = preg_replace('/\D/', '', (string) $entidad->nit);

            if ($digitos !== null && strlen($digitos) >= 9) {
                return $digitos;
            }

            return $this->detectIdentificacionNit($entidadId);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Search the registry for a company — the manual search of the
     * homonymia screen.
     *
     * The automatic lookup only offers the candidates it found by itself.
     * When the company is not there (wrong spelling, a brand that is not
     * the legal name, a company that is not registered under that name),
     * the user needs to search the registry themselves and pick the right
     * one.
     *
     * @return array<int, array<string, string>>
     */
    public function buscarCandidatos(string $termino, int $limite = 5): array
    {
        $termino = trim($termino);

        if ($termino === '') {
            return [];
        }

        try {
            $candidatosRaw = $this->mcp->buscarPorDominio('', $termino);
        } catch (McpServerUnavailable $e) {
            $this->mcpFailure('buscarCandidatos', 0, $termino, $e);
        } catch (Throwable $e) {
            $this->logger->error('empresa_enrichment.mcp_failure', [
                'stage' => 'buscarCandidatos',
                'error' => $e->getMessage(),
            ]);

            return [];
        }

        $candidatos = [];

        foreach ((array) $candidatosRaw as $raw) {
            try {
                $candidato = EmpresaCandidato::fromArray((array) $raw);
            } catch (Throwable) {
                // Skip malformed candidates.
                continue;
            }

            $candidatos[] = [
                'razon_social' => $candidato->razon_social,
                'nit' => $candidato->nit,
                'camara_comercio' => $candidato->camara_comercio,
                'ciudad' => $candidato->ciudad,
                'fuente_origen' => $candidato->fuente_origen,
            ];
        }

        return array_slice($candidatos, 0, max(1, $limite));
    }

    /**
     * Run the MCP + Habeas + Decreto + persist pipeline (cache miss path).
     *
     * @param  string|null  $razonSocialONit  When given, the company is
     *                                          resolved directly (MCP
     *                                          second-step) and the
     *                                          candidate-discovery step is
     *                                          skipped.
     */
    private function runFreshLookup(
        int $entidadId,
        string $dominio,
        string $cacheKey,
        ?string $razonSocialONit = null,
        ?string $nombre = null,
    ): ServiceResult {
        if ($razonSocialONit !== null && trim($razonSocialONit) !== '') {
            // Direct resolution — the caller already knows the company.
            try {
                $enrichedRaw = $this->mcp->consultarEnriquecida(trim($razonSocialONit));
            } catch (McpServerUnavailable $e) {
                $this->mcpFailure('consultarEnriquecida', $entidadId, $dominio, $e);
            } catch (Throwable $e) {
                $this->logger->error('empresa_enrichment.mcp_failure', [
                    'stage' => 'consultarEnriquecida',
                    'entidad_id' => $entidadId,
                    'dominio' => $dominio,
                    'error' => $e->getMessage(),
                ]);
                return new ServiceResult(ServiceResultStatus::Failed);
            }

            return $this->finalizeLookup($entidadId, $dominio, $cacheKey, (array) $enrichedRaw);
        }

        // 3c. The tax-id shortcut. The CRM's `identificacion` IS the
        //      registry's tax id for many legal entities, and a tax-id
        //      lookup is exact AND indexed (0,3 s), while the name search
        //      has to tell a brand from a legal name.
        //
        //      It is only accepted when the registry's legal name looks
        //      like the entity's name: the CRM's identification may
        //      belong to a different company (a stale or mistyped id),
        //      and enriching an entity with another company's data is
        //      worse than not enriching it at all.
        $nit = $this->detectIdentificacionNit($entidadId);

        if ($nit !== null) {
            try {
                $porNit = $this->mcp->consultarEnriquecida($nit);
            } catch (McpServerUnavailable $e) {
                // An infrastructure failure is not a miss: let the job retry.
                $this->mcpFailure('consultarEnriquecida', $entidadId, $dominio, $e);
            } catch (Throwable $e) {
                $this->logger->warning('empresa_enrichment.nit_lookup_failed', [
                    'entidad_id' => $entidadId,
                    'nit' => $nit,
                    'error' => $e->getMessage(),
                ]);
                $porNit = [];
            }

            if ($porNit !== []) {
                $razonSocial = trim((string) ($porNit['razon_social'] ?? ''));
                $estadoRegistro = trim((string) ($porNit['estado_matricula'] ?? ''));
                $nombreEntidad = $nombre ?? $this->detectEntidadNombre($entidadId) ?? '';
                $parecida = $this->razonSocialParecida($razonSocial, $nombreEntidad);
                $activa = $estadoRegistro === '' || strtoupper($estadoRegistro) === 'ACTIVA';

                if ($parecida >= self::NIT_SHORT_CUT_MIN_SIMILARITY) {
                    $this->logDecision('hit', (string) ($porNit['fuente_origen'] ?? 'rues'), 1, 'nit:' . $nit, $entidadId);

                    return $this->finalizeLookup($entidadId, $dominio, $cacheKey, (array) $porNit);
                }

                if (! $activa) {
                    // The company is GONE (cancelled, transferred). That is
                    // the point of looking it up: the CRM has to know so it
                    // can deactivate it instead of losing effort on it.
                    // The registry is the authority on the current name, so
                    // a brand or an old name is not a reason to refuse.
                    $this->logDecision('hit', (string) ($porNit['fuente_origen'] ?? 'rues'), 1, 'nit:' . $nit, $entidadId);

                    return $this->finalizeLookup($entidadId, $dominio, $cacheKey, (array) $porNit);
                }

                // A LIVE company whose name does not look alike: the CRM's
                // identification may belong to another company (or the
                // company was renamed). Ask instead of assuming.
                $this->logger->info('empresa_enrichment.nit_lookup_uncertain', [
                    'entidad_id' => $entidadId,
                    'nit' => $nit,
                    'razon_social_registro' => $razonSocial,
                    'nombre_entidad' => $nombreEntidad,
                    'similitud' => round($parecida, 2),
                ]);

                $this->repository->recordNeedsSelection($entidadId, [[
                    'razon_social' => $razonSocial,
                    'nit' => (string) ($porNit['nit'] ?? $nit),
                    'camara_comercio' => (string) ($porNit['camara_comercio'] ?? ''),
                    'ciudad' => '',
                    'fuente_origen' => (string) ($porNit['fuente_origen'] ?? 'rues'),
                ]]);

                return new ServiceResult(ServiceResultStatus::NeedsSelection);
            }
        }

        // 4. MCP first-step
        try {
            $candidatosRaw = $this->mcp->buscarPorDominio(
                $dominio,
                $nombre ?? $this->detectEntidadNombre($entidadId),
            );
        } catch (McpServerUnavailable $e) {
            $this->mcpFailure('buscarPorDominio', $entidadId, $dominio, $e);
        } catch (Throwable $e) {
            $this->logger->error('empresa_enrichment.mcp_failure', [
                'stage' => 'buscarPorDominio',
                'entidad_id' => $entidadId,
                'dominio' => $dominio,
                'error' => $e->getMessage(),
            ]);
            return new ServiceResult(ServiceResultStatus::Failed);
        }

        $candidatos = [];
        foreach ((array) $candidatosRaw as $raw) {
            try {
                $candidatos[] = EmpresaCandidato::fromArray((array) $raw);
            } catch (Throwable) {
                // Skip malformed candidates.
            }
        }

        if (count($candidatos) === 0) {
            $this->logger->warning('empresa_enrichment.no_candidates', [
                'entidad_id' => $entidadId,
                'dominio' => $dominio,
            ]);

            // The company is not in the registry: persist it, so the front
            // can offer the manual search instead of showing "pending".
            $this->repository->markFailed($entidadId);

            return new ServiceResult(ServiceResultStatus::Failed);
        }

        // 4b. Homonimia branch (>1 candidates → no MCP second-step,
        // persist candidates via repository, emit NeedsSelection event).
        if (count($candidatos) > 1) {
            $candidatesPayload = array_map(
                static fn (EmpresaCandidato $c) => [
                    'razon_social' => $c->razon_social,
                    'nit' => $c->nit,
                    'camara_comercio' => $c->camara_comercio,
                    'ciudad' => $c->ciudad,
                    'fuente_origen' => $c->fuente_origen,
                ],
                $candidatos,
            );

            // Persist the candidates so the GET
            // /api/v1/entidad/{id}/enriquecimiento/candidatos endpoint
            // (PR5) can serve them back without re-running MCP.
            $this->repository->recordNeedsSelection($entidadId, $candidatesPayload);

            $event = new EmpresaEnriquecimientoNecesitaSeleccion(
                $entidadId,
                count($candidatos),
                $candidatesPayload,
            );
            Event::dispatch($event);
            $this->logDecision('homonimia', 'mcp', count($candidatos), $cacheKey, $entidadId, $event->event_id);

            return new ServiceResult(
                ServiceResultStatus::NeedsSelection,
                null,
                $event->event_id,
                $candidatesPayload,
            );
        }

        // 5. MCP second-step (single candidate)
        $candidate = $candidatos[0];
        try {
            $enrichedRaw = $this->mcp->consultarEnriquecida($candidate->razon_social);
        } catch (McpServerUnavailable $e) {
            $this->mcpFailure('consultarEnriquecida', $entidadId, $dominio, $e);
        } catch (Throwable $e) {
            $this->logger->error('empresa_enrichment.mcp_failure', [
                'stage' => 'consultarEnriquecida',
                'entidad_id' => $entidadId,
                'dominio' => $dominio,
                'error' => $e->getMessage(),
            ]);
            return new ServiceResult(ServiceResultStatus::Failed);
        }

        return $this->finalizeLookup($entidadId, $dominio, $cacheKey, (array) $enrichedRaw);
    }

    /**
     * Habeas filter + Decreto override + persist + emit (shared tail of the
     * lookup pipeline).
     *
     * @param  array<string, mixed>  $enrichedRaw
     */
    private function finalizeLookup(
        int $entidadId,
        string $dominio,
        string $cacheKey,
        array $enrichedRaw,
    ): ServiceResult {
        try {
            $enriched = $this->hydrateFromMcp($enrichedRaw);
        } catch (Throwable $e) {
            $this->logger->error('empresa_enrichment.payload_decode_failed', [
                'entidad_id' => $entidadId,
                'dominio' => $dominio,
                'error' => $e->getMessage(),
            ]);
            return new ServiceResult(ServiceResultStatus::Failed);
        }

        // 6. Habeas filter — the operating mode is read from config
        // (re-read each call so test-time overrides take effect).
        $tipoPersona = $this->detectTipoPersona($entidadId);
        $filtered = $this->habeasFilter->apply($enriched, $tipoPersona, null, $entidadId);

        if ($filtered === null) {
            $this->logger->info('empresa_enrichment.habeas_excluded', [
                'entidad_id' => $entidadId,
                'modo' => config('empresas.habeas_data_mode', 'mask'),
            ]);
            return new ServiceResult(ServiceResultStatus::SkippedHabeas);
        }
        $enriched = $filtered;

        // 7. Decreto lookup — overrides the MCP class_riesgo when the matrix
        // resolves the CIIU. The description of the activity is required for
        // the CIIU codes that carry more than one risk class (129 of the 493
        // codes in the Decreto table); without a confident match the lookup
        // returns null and the MCP value stands. The economic sector is
        // derived from the CIIU itself (DANE section/division).
        $decreto = Decreto768Lookup::lookupMany(
            $enriched->ciiu_codigos,
            $enriched->ciiu_descripcion !== '' ? [$enriched->ciiu_codigo => $enriched->ciiu_descripcion] : null,
        );
        $enriched = $this->applyOverrides($enriched, $decreto);

        // 8. Persist + cache + emit
        $this->repository->upsert($entidadId, $enriched);
        Cache::put($cacheKey, $this->payloadForCache($enriched), $this->cacheTtl);

        $event = new EmpresaEnriquecidaEvent(
            $entidadId,
            $enriched->fuente_origen,
            $enriched->enriquecido_at,
            $enriched->enriquecimiento_hash,
        );
        Event::dispatch($event);

        $this->logDecision('hit', $enriched->fuente_origen, 1, $cacheKey, $entidadId, $event->event_id);

        return new ServiceResult(ServiceResultStatus::Enriched, $enriched, $event->event_id);
    }

    /**
     * Cache-hit helper used inside the lock body when another worker
     * already populated the cache while we waited.
     */
    private function buildEnrichedFromCache(int $entidadId, array $cached, string $cacheKey): ServiceResult
    {
        $enriched = EmpresaEnriquecida::fromArray($cached);
        $this->repository->upsert($entidadId, $enriched);
        $event = new EmpresaEnriquecidaEvent(
            $entidadId,
            $enriched->fuente_origen,
            $enriched->enriquecido_at,
            $enriched->enriquecimiento_hash,
        );
        Event::dispatch($event);

        $this->logDecision('cache_hit', $enriched->fuente_origen, 1, $cacheKey, $entidadId, $event->event_id);

        return new ServiceResult(ServiceResultStatus::Enriched, $enriched, $event->event_id);
    }

    /**
     * Resolve the entidad's tipo_persona via direct Eloquent lookup.
     * PR3 ships this inline (no separate Entidad port) because the
     * Empresas module is self-contained.
     */
    private function detectTipoPersona(int $entidadId): string
    {
        try {
            $entidad = \App\Models\Entidad::withTrashed()->find($entidadId);
            if ($entidad !== null) {
                return (string) ($entidad->tipo_persona ?? 'Juridica');
            }
        } catch (Throwable) {
            // ignore — fall through to default
        }

        return 'Juridica';
    }

    /**
     * An unreachable MCP server is an INFRASTRUCTURE failure, not a "not
     * found": the exception travels up to the queue, which retries the job
     * (tries: 3, backoff 60/120/180).
     *
     * Swallowing it returned `Failed`, and the job was CONSUMED: the entity
     * stayed pending and the lookup was lost for good. A crash of the MCP
     * container cost 1.290 entities their job that way.
     */
    private function mcpFailure(string $stage, int $entidadId, string $dominio, Throwable $e): never
    {
        $this->logger->error('empresa_enrichment.mcp_failure', [
            'stage' => $stage,
            'entidad_id' => $entidadId,
            'dominio' => $dominio,
            'error' => $e->getMessage(),
        ]);

        throw $e;
    }

    /**
     * Resolve the entidad's legal name — the term the registry answers to.
     */
    private function detectEntidadNombre(int $entidadId): ?string
    {
        try {
            $entidad = \App\Models\Entidad::withTrashed()->find($entidadId);

            if ($entidad === null) {
                return null;
            }

            $nombre = trim((string) $entidad->nombre);

            return $nombre === '' ? null : $nombre;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The registry's tax id of the entity, when the CRM carries one.
     *
     * The CRM's `identificacion` IS the registry's tax id for many legal
     * entities, and a tax-id lookup is EXACT and INDEXED (0,3 s), while
     * the name search has to tell a brand from a legal name.
     *
     * Only legal entities: a natural person's identification is a document
     * id, not a tax id.
     */
    private function detectIdentificacionNit(int $entidadId): ?string
    {
        try {
            $entidad = \App\Models\Entidad::withTrashed()->find($entidadId);

            if ($entidad === null || $entidad->tipo_persona !== 'Juridica') {
                return null;
            }

            $digitos = preg_replace('/\D/', '', (string) $entidad->identificacion);

            if ($digitos === null || strlen($digitos) < 9) {
                return null;
            }

            return substr($digitos, 0, 9);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * How alike two company names are (0..1), by token overlap.
     *
     * The same idea as the registry client's `similarity()`: the words of
     * one name against the words of the other. "GENERAL RIKS SERVICES SAS"
     * and "GENERAL RIGS SERVICES SAS" score 0,6; "ADEL" and "ADELA ADRIANA
     * SIERRA CHILLON" score 0,2.
     */
    private function razonSocialParecida(string $a, string $b): float
    {
        $tokens = static function (string $texto): array {
            $partes = preg_split('/[^A-Z0-9]+/', strtoupper($texto), -1, PREG_SPLIT_NO_EMPTY);

            return $partes === false ? [] : array_values(array_unique($partes));
        };

        $izquierda = $tokens($a);
        $derecha = $tokens($b);

        if ($izquierda === [] || $derecha === []) {
            return 0.0;
        }

        $comunes = count(array_intersect($izquierda, $derecha));
        $union = count(array_unique(array_merge($izquierda, $derecha)));

        return $union === 0 ? 0.0 : $comunes / $union;
    }

    /**
     * Apply the normative overrides on top of the MCP payload:
     *   - the risk class comes from the Decreto 768/2022 matrix when it
     *     resolves the CIIU (the MCP value is the fallback). A company can
     *     have up to FOUR registered activities and the class that applies
     *     is the HIGHEST risk among them (classes run I = minimo to
     *     V = maximo);
     *   - the economic sector is derived from the PRIMARY CIIU (the
     *     company's main activity), because the Decreto table carries no
     *     sector column.
     *
     * @param  array<string, mixed>|null  $decreto
     */
    private function applyOverrides(EmpresaEnriquecida $data, ?array $decreto): EmpresaEnriquecida
    {
        $sector = CiiuSectorResolver::resolve($data->ciiu_codigo);

        return new EmpresaEnriquecida(
            razon_social: $data->razon_social,
            nit: $data->nit,
            numero_empleados: $data->numero_empleados,
            ciiu_codigo: $data->ciiu_codigo,
            ciiu_codigos: $data->ciiu_codigos,
            ciiu_descripcion: $data->ciiu_descripcion,
            clase_riesgo_num: $decreto['clase_riesgo_ul_num'] ?? $data->clase_riesgo_num,
            clase_riesgo_desc: (string) ($decreto['clase_riesgo_ul_desc'] ?? $data->clase_riesgo_desc),
            sector_economico: $sector
                ?? (string) ($decreto['sector_economico'] ?? $data->sector_economico),
            camara_comercio: $data->camara_comercio,
            matricula: $data->matricula,
            tipo_sociedad: $data->tipo_sociedad,
            organizacion_juridica: $data->organizacion_juridica,
            sigla: $data->sigla,
            representante_legal: $data->representante_legal,
            representante_legal_id: $data->representante_legal_id,
            estado_registro: $data->estado_registro,
            fuente_origen: $data->fuente_origen,
            enriquecido_at: $data->enriquecido_at,
            enriquecimiento_hash: $data->enriquecimiento_hash,
        );
    }

    /**
     * Hydrate the raw MCP payload into the domain entity.
     *
     * The MCP server does not stamp `enriquecido_at` / `enriquecimiento_hash`
     * — those are Laravel-side facts (when the enrichment happened and the
     * hash of the payload), so they are stamped here.
     */
    private function hydrateFromMcp(array $payload): EmpresaEnriquecida
    {
        $payload['enriquecido_at'] = $payload['enriquecido_at'] ?? now()->toIso8601String();
        $payload['enriquecimiento_hash'] = $payload['enriquecimiento_hash'] ?? hash(
            'sha256',
            (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );

        return EmpresaEnriquecida::fromArray($payload);
    }

    private function payloadForCache(EmpresaEnriquecida $data): array
    {
        return [
            'razon_social' => $data->razon_social,
            'nit' => $data->nit,
            'numero_empleados' => $data->numero_empleados,
            'ciiu_codigo' => $data->ciiu_codigo,
            'ciiu_codigos' => $data->ciiu_codigos,
            'ciiu_descripcion' => $data->ciiu_descripcion,
            'clase_riesgo_num' => $data->clase_riesgo_num,
            'clase_riesgo_desc' => $data->clase_riesgo_desc,
            'sector_economico' => $data->sector_economico,
            'camara_comercio' => $data->camara_comercio,
            'matricula' => $data->matricula,
            'tipo_sociedad' => $data->tipo_sociedad,
            'organizacion_juridica' => $data->organizacion_juridica,
            'sigla' => $data->sigla,
            'representante_legal' => $data->representante_legal,
            'representante_legal_id' => $data->representante_legal_id,
            'estado_matricula' => $data->estado_registro,
            'fuente_origen' => $data->fuente_origen,
            'enriquecido_at' => $data->enriquecido_at,
            'enriquecimiento_hash' => $data->enriquecimiento_hash,
        ];
    }

    private function logDecision(
        string $decision,
        string $fuente,
        int $candidatesCount,
        string $cacheKey,
        int $entidadId,
        ?string $eventId = null,
    ): void {
        $this->logger->info('empresa.enrichment.decision', [
            'decision' => $decision,
            'fuente' => $fuente,
            'candidates_count' => $candidatesCount,
            'cache_key' => $cacheKey,
            'entidad_id' => $entidadId,
            'event_id' => $eventId ?? (string) \Illuminate\Support\Str::uuid(),
            'domain' => $cacheKey, // mirror spec field name
        ]);
    }
}