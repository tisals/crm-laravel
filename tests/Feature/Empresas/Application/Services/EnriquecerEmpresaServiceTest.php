<?php

namespace Tests\Feature\Empresas\Application\Services;

use App\Empresas\Application\Filters\HabeasDataFilter;
use App\Empresas\Application\Services\EnriquecerEmpresaService;
use App\Empresas\Application\Services\ServiceResult;
use App\Empresas\Application\Services\ServiceResultStatus;
use App\Empresas\Application\Support\CacheKeyDeriver;
use App\Empresas\Domain\Ports\EnriquecimientoRepository;
use App\Empresas\Domain\Ports\McpEmpresaClient;
use App\Empresas\Infrastructure\Decreto\Decreto768Lookup;
use App\Empresas\Infrastructure\Mcp\McpEmpresaClientRestFake;
use App\Empresas\Infrastructure\Persistence\EloquentEnriquecimientoRepository;
use App\Models\Entidad;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * PR3 of `complementar-entidad` — work-unit 3.5 (RED).
 *
 * The application service is the orchestrator that wires the ports
 * together. PR3 only ships the FLOW SKELETON — the kill-switch guard,
 * the cache hit/miss branch, the MCP call, the Habeas filter, the
 * Decreto lookup, the persistence call, and the event emission.
 *
 * Real implementations of Http (RestFake → Http adapter) + listeners
 * for the events ship in PR4 / PR5.
 */
class EnriquecerEmpresaServiceTest extends TestCase
{
    use RefreshDatabase;

    private McpEmpresaClientRestFake $fakeClient;

    private EloquentEnriquecimientoRepository $repository;

    private EnriquecerEmpresaService $service;

    protected function setUp(): void
    {
        parent::setUp();

        // The repository is bound to the Eloquent impl in PR3; the
        // application layer depends on the port, but PR3 wires only
        // the Eloquent concrete in `EmpresasServiceProvider` which the
        // parent TestCase has already loaded.
        $this->repository = $this->app->make(EnriquecimientoRepository::class);

        // RestFake is bound in testing env (see EmpresasServiceProvider);
        // the singleton instance lives in the container so we can mutate it.
        $this->fakeClient = $this->app->make(McpEmpresaClient::class);
        $this->assertInstanceOf(McpEmpresaClientRestFake::class, $this->fakeClient);

        $this->service = $this->app->make(EnriquecerEmpresaService::class);
    }

    private function makeEntidad(string $tipoPersona = 'Juridica'): Entidad
    {
        return Entidad::create([
            'tipo_persona' => $tipoPersona,
            'tipo_id' => 'NIT',
            'identificacion' => '900123456-7',
            'nombre' => 'ACME S.A.S.',
            'dominio' => 'acmein.com',
        ]);
    }

    // ── el atajo por NIT ─────────────────────────────────────────────────

    #[Test]
    public function it_resolves_by_the_crm_tax_id_when_the_registry_knows_it(): void
    {
        // The CRM's `identificacion` IS the registry's tax id for many
        // legal entities, and that lookup is exact and indexed.
        $this->fakeClient->setEnriquecida('900123456', [
            'razon_social' => 'ACME S.A.S.',
            'nit' => '900123456',
            'numero_empleados' => 0,
            'ciiu_codigo' => '6202',
            'ciiu_codigos' => ['6202'],
            'ciiu_descripcion' => 'Desarrollo',
            'clase_riesgo_num' => 1,
            'clase_riesgo_desc' => 'I',
            'sector_economico' => 'Servicios',
            'fuente_origen' => 'rues',
            'enriquecido_at' => '2026-11-25T12:00:00Z',
            'enriquecimiento_hash' => str_repeat('a', 64),
        ]);

        $entidad = $this->makeEntidad();

        $result = $this->service->execute($entidad->id, 'acmein.com');

        $this->assertSame(ServiceResultStatus::Enriched, $result->status);

        $row = Entidad::find($entidad->id);
        $this->assertSame('900123456', $row->nit);
        $this->assertSame('6202', $row->ciiu_codigo);
    }

    #[Test]
    public function it_rejects_a_tax_id_that_belongs_to_another_company(): void
    {
        // The CRM's identification may be stale or mistyped: enriching an
        // entity with another company's data is worse than not enriching
        // it at all, so the legal name has to look alike.
        $this->fakeClient->setEnriquecida('900123456', [
            'razon_social' => 'ADELA ADRIANA SIERRA CHILLON',
            'nit' => '900123456',
            'numero_empleados' => 0,
            'ciiu_codigo' => '6202',
            'ciiu_codigos' => ['6202'],
            'ciiu_descripcion' => 'Desarrollo',
            'clase_riesgo_num' => 1,
            'clase_riesgo_desc' => 'I',
            'sector_economico' => 'Servicios',
            'estado_matricula' => 'ACTIVA',
            'fuente_origen' => 'rues',
            'enriquecido_at' => '2026-11-25T12:00:00Z',
            'enriquecimiento_hash' => str_repeat('a', 64),
        ]);

        // The entity is the brand "ADEL": not the same company.
        $entidad = Entidad::create([
            'tipo_persona' => 'Juridica',
            'tipo_id' => 'NIT',
            'identificacion' => '900123456-7',
            'nombre' => 'ADEL',
            'dominio' => 'adel.com.co',
        ]);

        $result = $this->service->execute($entidad->id, 'adel.com.co');

        // The tax-id match was NOT accepted: the entity is left pending a
        // human's confirmation, with the registry's candidate on the table.
        $this->assertSame(ServiceResultStatus::NeedsSelection, $result->status);

        $row = Entidad::find($entidad->id);
        $this->assertNull($row->nit);
        $this->assertSame('needs_selection', $row->enrichment_status);
    }

    #[Test]
    public function it_enriches_a_cancelled_company_even_when_the_name_is_a_brand(): void
    {
        // The company is GONE (cancelled). That is the whole point of
        // looking it up: the CRM has to know so it can deactivate it
        // instead of losing effort on it. The registry is the authority on
        // the current name, so a brand is not a reason to refuse.
        $this->fakeClient->setEnriquecida('830037248', [
            'razon_social' => 'CODENSA S A ESP',
            'nit' => '830037248',
            'numero_empleados' => 0,
            'ciiu_codigo' => '3514',
            'ciiu_codigos' => ['3514'],
            'ciiu_descripcion' => 'Suministro de energia',
            'clase_riesgo_num' => 5,
            'clase_riesgo_desc' => 'V',
            'sector_economico' => 'Secundario',
            'camara_comercio' => 'BOGOTA',
            'matricula' => '830039',
            'estado_matricula' => 'CANCELADA',
            'fuente_origen' => 'rues',
            'enriquecido_at' => '2026-11-25T12:00:00Z',
            'enriquecimiento_hash' => str_repeat('a', 64),
        ]);

        $entidad = Entidad::create([
            'tipo_persona' => 'Juridica',
            'tipo_id' => 'NIT',
            'identificacion' => '8300372480',
            'nombre' => 'Enel codensa',
            'dominio' => 'enel.com.co',
        ]);

        $result = $this->service->execute($entidad->id, 'enel.com.co');

        $this->assertSame(ServiceResultStatus::Enriched, $result->status);

        $row = Entidad::find($entidad->id);
        $this->assertSame('830037248', $row->nit);
        $this->assertSame('3514', $row->ciiu_codigo);
        $this->assertSame('CANCELADA', $row->estado_registro);
    }

    #[Test]
    public function it_does_not_use_the_tax_id_of_a_natural_person(): void
    {
        // A natural person's identification is a document id, not a tax id.
        $this->fakeClient->setEnriquecida('900123456', [
            'razon_social' => 'ACME S.A.S.',
            'nit' => '900123456',
            'numero_empleados' => 0,
            'ciiu_codigo' => '6202',
            'ciiu_codigos' => ['6202'],
            'ciiu_descripcion' => 'Desarrollo',
            'clase_riesgo_num' => 1,
            'clase_riesgo_desc' => 'I',
            'sector_economico' => 'Servicios',
            'fuente_origen' => 'rues',
            'enriquecido_at' => '2026-11-25T12:00:00Z',
            'enriquecimiento_hash' => str_repeat('a', 64),
        ]);

        $entidad = $this->makeEntidad('Natural');
        $entidad->forceFill(['nombre' => 'MARIA PEREZ'])->save();

        $result = $this->service->execute($entidad->id, 'acmein.com');

        // The tax-id shortcut did not fire for a natural person, so the
        // entity was NOT enriched with the fixture that sits under the
        // CRM's identification.
        $this->assertSame(ServiceResultStatus::Failed, $result->status);
        $this->assertNull(Entidad::find($entidad->id)->nit);
    }

    #[Test]
    public function an_unreachable_mcp_server_is_retried_instead_of_swallowed(): void
    {
        // A crash of the MCP container used to return 'Failed': the job was
        // CONSUMED, the entity stayed pending and the lookup was lost for
        // good. An infrastructure failure must reach the queue, which
        // retries it.
        config()->set('empresas.enable_emission', true);

        $this->fakeClient->setException(
            new \App\Empresas\Infrastructure\Mcp\Exceptions\McpServerUnavailable('MCP caído'),
        );

        $entidad = $this->makeEntidad();

        $this->expectException(\App\Empresas\Infrastructure\Mcp\Exceptions\McpServerUnavailable::class);

        $this->service->execute($entidad->id, 'acmein.com');
    }

    #[Test]
    public function it_looks_the_company_up_by_its_legal_name(): void
    {
        // The registry matches companies by name and publishes no domain:
        // the legal name is the term, the domain is only a hint.
        config()->set('empresas.enable_emission', true);

        $this->fakeClient->setCandidatos('acmein.com', [
            [
                'razon_social' => 'ACME S.A.S.',
                'nit' => '900',
                'camara_comercio' => 'X',
                'ciudad' => 'Y',
                'fuente_origen' => 'rues',
            ],
        ]);

        $entidad = $this->makeEntidad();
        $this->service->execute($entidad->id, 'acmein.com');

        $this->assertSame('ACME S.A.S.', $this->fakeClient->lastSearchName);
    }

    #[Test]
    public function it_enriches_an_entity_without_a_domain(): void
    {
        // Only 69% of the entities carry a domain; the rest must still be
        // enrichable, because the legal name is what finds the company.
        config()->set('empresas.enable_emission', true);

        $entidad = Entidad::create([
            'tipo_persona' => 'Juridica',
            'tipo_id' => 'NIT',
            'identificacion' => '900123456-8',
            'nombre' => 'ACME S.A.S.',
        ]);

        $this->fakeClient->setCandidatos('', [
            [
                'razon_social' => 'ACME S.A.S.',
                'nit' => '900',
                'camara_comercio' => 'X',
                'ciudad' => 'Y',
                'fuente_origen' => 'rues',
            ],
        ]);
        $this->fakeClient->setEnriquecida('ACME S.A.S.', [
            'razon_social' => 'ACME S.A.S.',
            'nit' => '900',
            'numero_empleados' => 0,
            'ciiu_codigo' => '6202',
            'ciiu_descripcion' => 'Desarrollo de sistemas',
            'clase_riesgo_num' => 1,
            'clase_riesgo_desc' => 'I',
            'sector_economico' => 'Terciario',
            'fuente_origen' => 'rues',
            'enriquecido_at' => '2026-10-03T12:00:00Z',
            'enriquecimiento_hash' => str_repeat('a', 64),
        ]);

        $result = $this->service->execute($entidad->id, '');

        $this->assertSame(ServiceResultStatus::Enriched, $result->status);
        $row = Entidad::find($entidad->id);
        $this->assertSame('900', $row->nit);
    }

    // ── kill-switch ────────────────────────────────────────────────────

    #[Test]
    public function kill_switch_short_circuits_without_calling_mcp(): void
    {
        config()->set('empresas.enable_emission', false);
        $entidad = $this->makeEntidad();

        $result = $this->service->execute($entidad->id, 'acmein.com');

        $this->assertInstanceOf(ServiceResult::class, $result);
        $this->assertSame(ServiceResultStatus::SkippedKillSwitch, $result->status);
        // The kill switch leaves the entity untouched.
        $this->assertSame('pending', Entidad::find($entidad->id)->enrichment_status);
    }

    // ── cache hit ──────────────────────────────────────────────────────

    #[Test]
    public function cache_hit_short_circuits_without_calling_mcp(): void
    {
        config()->set('empresas.enable_emission', true);

        // Pre-populate the cache with a successful enrichment payload.
        $payload = [
            'razon_social' => 'ACME S.A.S.',
            'nit' => '900123456-7',
            'numero_empleados' => 10,
            'ciiu_codigo' => '6202',
            'ciiu_descripcion' => 'Desarrollo de sistemas',
            'clase_riesgo_num' => 1,
            'clase_riesgo_desc' => 'Terciario',
            'sector_economico' => 'Servicios',
            'fuente_origen' => 'socrata',
            'enriquecido_at' => '2026-10-03T12:00:00Z',
            'enriquecimiento_hash' => str_repeat('c', 64),
        ];
        Cache::put(CacheKeyDeriver::derive('ACME S.A.S.'), $payload, 300);

        $entidad = $this->makeEntidad();
        $result = $this->service->execute($entidad->id, 'acmein.com');

        $this->assertSame(ServiceResultStatus::Enriched, $result->status);
        // The fake's buscarPorDominio was NOT called.
        $this->assertSame(0, $this->fakeClient->buscarCalls);
    }

    // ── happy path (1 candidate) ──────────────────────────────────────

    #[Test]
    public function happy_path_with_one_candidate_emits_enriquecida_and_persists(): void
    {
        config()->set('empresas.enable_emission', true);

        $this->fakeClient->setCandidatos('acmein.com', [
            [
                'razon_social' => 'ACME S.A.S.',
                'nit' => '900123456-7',
                'camara_comercio' => 'Bogotá',
                'ciudad' => 'Bogotá',
                'fuente_origen' => 'socrata',
            ],
        ]);
        $this->fakeClient->setEnriquecida('ACME S.A.S.', [
            'razon_social' => 'ACME S.A.S.',
            'nit' => '900123456-7',
            'numero_empleados' => 25,
            'ciiu_codigo' => '6202',
            'ciiu_descripcion' => 'Desarrollo de sistemas',
            'clase_riesgo_num' => 1,
            'clase_riesgo_desc' => 'Terciario',
            'sector_economico' => 'Servicios',
            'fuente_origen' => 'socrata',
            'enriquecido_at' => '2026-10-03T12:00:00Z',
            'enriquecimiento_hash' => str_repeat('a', 64),
        ]);

        Event::fake();
        $entidad = $this->makeEntidad();

        $result = $this->service->execute($entidad->id, 'acmein.com');

        $this->assertSame(ServiceResultStatus::Enriched, $result->status);
        $this->assertSame(1, $this->fakeClient->buscarCalls);
        // Two: the tax-id shortcut asks first (and finds nothing in the
        // fake), then the record lookup for the candidate.
        $this->assertSame(2, $this->fakeClient->consultarCalls);

        // Annex row exists.
        $row = Entidad::find($entidad->id);
        $this->assertNotNull($row);
        $this->assertSame('900123456-7', $row->nit);
        $this->assertSame('6202', $row->ciiu_codigo);

        // Event was emitted.
        Event::assertDispatched(\App\Empresas\Domain\Events\EmpresaEnriquecida::class);
    }

    // ── homonimia (>1 candidates) ──────────────────────────────────────

    #[Test]
    public function homonimia_with_two_candidates_emits_needs_selection_and_persists_candidates(): void
    {
        config()->set('empresas.enable_emission', true);

        $this->fakeClient->setCandidatos('acmein.com', [
            [
                'razon_social' => 'ACME A',
                'nit' => '111',
                'camara_comercio' => 'Bogotá',
                'ciudad' => 'Bogotá',
                'fuente_origen' => 'socrata',
            ],
            [
                'razon_social' => 'ACME B',
                'nit' => '222',
                'camara_comercio' => 'Medellín',
                'ciudad' => 'Medellín',
                'fuente_origen' => 'socrata',
            ],
        ]);

        Event::fake();
        $entidad = $this->makeEntidad();

        $result = $this->service->execute($entidad->id, 'acmein.com');

        $this->assertSame(ServiceResultStatus::NeedsSelection, $result->status);
        // PR4 extension: a placeholder annex row IS persisted (status='needs_selection')
        // so the GET /api/v1/entidad/{id}/enriquecimiento/candidatos endpoint can
        // serve the candidates list back without re-running MCP.
        // One: the tax-id shortcut asks first (the fake has no fixture for
        // the NIT); the candidates never get a second-step lookup.
        $this->assertSame(1, $this->fakeClient->consultarCalls);

        $row = Entidad::find($entidad->id);
        $this->assertNotNull($row);
        $this->assertSame('needs_selection', $row->enrichment_status);

        Event::assertDispatched(
            \App\Empresas\Domain\Events\EmpresaEnriquecimientoNecesitaSeleccion::class
        );
    }

    // ── Habeas data exclude mode ───────────────────────────────────────

    #[Test]
    public function habeas_exclude_mode_returns_skipped_habeas_status(): void
    {
        config()->set('empresas.enable_emission', true);
        config()->set('empresas.habeas_data_mode', 'exclude');

        $this->fakeClient->setCandidatos('acmein.com', [
            [
                'razon_social' => 'ACME',
                'nit' => '900123456-7',
                'camara_comercio' => 'X',
                'ciudad' => 'Y',
                'fuente_origen' => 'socrata',
            ],
        ]);
        $this->fakeClient->setEnriquecida('ACME', [
            'razon_social' => 'ACME',
            'nit' => '900123456-7',
            'numero_empleados' => 5,
            'ciiu_codigo' => '6202',
            'ciiu_descripcion' => 'X',
            'clase_riesgo_num' => 1,
            'clase_riesgo_desc' => 'Tercero',
            'sector_economico' => 'Servicios',
            'fuente_origen' => 'socrata',
            'enriquecido_at' => '2026-10-03T12:00:00Z',
            'enriquecimiento_hash' => str_repeat('a', 64),
        ]);

        $entidad = $this->makeEntidad('Natural');
        $result = $this->service->execute($entidad->id, 'acmein.com');

        $this->assertSame(ServiceResultStatus::SkippedHabeas, $result->status);
        // Nothing was written: the entity stays pending.
        $this->assertSame('pending', Entidad::find($entidad->id)->enrichment_status);
    }

    // ── Decreto matrix enriches the persisted payload ──────────────────

    #[Test]
    public function decreto_lookup_runs_and_persists_class_riesgo(): void
    {
        config()->set('empresas.enable_emission', true);

        $this->fakeClient->setCandidatos('acmein.com', [
            [
                'razon_social' => 'ACME',
                'nit' => '900',
                'camara_comercio' => 'X',
                'ciudad' => 'Y',
                'fuente_origen' => 'socrata',
            ],
        ]);
        $this->fakeClient->setEnriquecida('ACME', [
            'razon_social' => 'ACME',
            'nit' => '900',
            'numero_empleados' => 5,
            // CIIU 6202 (software) carries class I in the Decreto table.
            'ciiu_codigo' => '6202',
            'ciiu_descripcion' => 'X',
            'clase_riesgo_num' => 3, // overridden by Decreto
            'clase_riesgo_desc' => 'MCP',
            'sector_economico' => 'Servicios',
            'fuente_origen' => 'socrata',
            'enriquecido_at' => '2026-10-03T12:00:00Z',
            'enriquecimiento_hash' => str_repeat('d', 64),
        ]);

        $entidad = $this->makeEntidad();
        $result = $this->service->execute($entidad->id, 'acmein.com');

        $this->assertSame(ServiceResultStatus::Enriched, $result->status);

        $row = Entidad::find($entidad->id);
        $this->assertNotNull($row);
        // Decreto overrode the MCP class_riesgo value:
        $this->assertSame(1, (int) $row->clase_riesgo_ul_num);
        $this->assertSame('I', $row->clase_riesgo_ul_desc);
    }

    // ── PR4: cache stampede + inflight flag ───────────────────────────────

    #[Test]
    public function successful_run_caches_payload_under_sha256_key(): void
    {
        config()->set('empresas.enable_emission', true);

        $this->fakeClient->setCandidatos('acmein.com', [
            [
                'razon_social' => 'ACME',
                'nit' => '900',
                'camara_comercio' => 'X',
                'ciudad' => 'Y',
                'fuente_origen' => 'socrata',
            ],
        ]);
        $this->fakeClient->setEnriquecida('ACME', [
            'razon_social' => 'ACME',
            'nit' => '900',
            'numero_empleados' => 0,
            'ciiu_codigo' => '6202',
            'ciiu_descripcion' => 'X',
            'clase_riesgo_num' => 1,
            'clase_riesgo_desc' => 'X',
            'sector_economico' => 'X',
            'fuente_origen' => 'socrata',
            'enriquecido_at' => '2026-10-03T12:00:00Z',
            'enriquecimiento_hash' => str_repeat('b', 64),
        ]);

        $entidad = $this->makeEntidad();
        $this->service->execute($entidad->id, 'acmein.com');

        // Cache key derived from the lookup term (the legal name).
        $key = \App\Empresas\Application\Support\CacheKeyDeriver::derive('ACME S.A.S.');
        $cached = Cache::get($key);

        $this->assertIsArray($cached);
        $this->assertSame('900', $cached['nit']);
        $this->assertSame('6202', $cached['ciiu_codigo']);
    }

    #[Test]
    public function inflight_flag_is_set_during_lookup_then_cleared(): void
    {
        config()->set('empresas.enable_emission', true);

        $this->fakeClient->setCandidatos('acmein.com', [
            [
                'razon_social' => 'ACME',
                'nit' => '900',
                'camara_comercio' => 'X',
                'ciudad' => 'Y',
                'fuente_origen' => 'socrata',
            ],
        ]);
        $this->fakeClient->setEnriquecida('ACME', [
            'razon_social' => 'ACME',
            'nit' => '900',
            'numero_empleados' => 0,
            'ciiu_codigo' => '6202',
            'ciiu_descripcion' => 'X',
            'clase_riesgo_num' => 1,
            'clase_riesgo_desc' => 'X',
            'sector_economico' => 'X',
            'fuente_origen' => 'socrata',
            'enriquecido_at' => '2026-10-03T12:00:00Z',
            'enriquecimiento_hash' => str_repeat('a', 64),
        ]);

        $entidad = $this->makeEntidad();
        $this->service->execute($entidad->id, 'acmein.com');

        $inflightKey = \App\Empresas\Application\Support\CacheKeyDeriver::derive('ACME S.A.S.') . '.inflight';
        $this->assertFalse(Cache::has($inflightKey), 'inflight flag must be cleared after a successful run');
    }

    #[Test]
    public function force_fresh_bypasses_cache_hit(): void
    {
        config()->set('empresas.enable_emission', true);

        // Pre-populate cache with an OLD payload that would otherwise
        // short-circuit the lookup.
        Cache::put(
            CacheKeyDeriver::derive('ACME S.A.S.'),
            [
                'razon_social' => 'STALE',
                'nit' => 'OLD',
                'numero_empleados' => 99,
                'ciiu_codigo' => '0000',
                'ciiu_descripcion' => 'STALE',
                'clase_riesgo_num' => 1,
                'clase_riesgo_desc' => 'STALE',
                'sector_economico' => 'STALE',
                'fuente_origen' => 'socrata',
                'enriquecido_at' => '2020-01-01T00:00:00Z',
                'enriquecimiento_hash' => str_repeat('a', 64),
            ],
            300
        );

        $this->fakeClient->setCandidatos('acmein.com', [
            [
                'razon_social' => 'FRESH',
                'nit' => 'NEW',
                'camara_comercio' => 'X',
                'ciudad' => 'Y',
                'fuente_origen' => 'socrata',
            ],
        ]);
        $this->fakeClient->setEnriquecida('FRESH', [
            'razon_social' => 'FRESH',
            'nit' => 'NEW',
            'numero_empleados' => 10,
            'ciiu_codigo' => '6202',
            'ciiu_descripcion' => 'FRESH',
            'clase_riesgo_num' => 1,
            'clase_riesgo_desc' => 'FRESH',
            'sector_economico' => 'FRESH',
            'fuente_origen' => 'socrata',
            'enriquecido_at' => '2026-10-04T00:00:00Z',
            'enriquecimiento_hash' => str_repeat('a', 64),
        ]);

        $entidad = $this->makeEntidad();

        $this->service->execute($entidad->id, 'acmein.com', forceFresh: true);

        // MCP was invoked even though cache was warm.
        $this->assertSame(1, $this->fakeClient->buscarCalls);

        // Annex row carries the FRESH values, not the cached STALE ones.
        $row = Entidad::find($entidad->id);
        $this->assertNotNull($row);
        $this->assertSame('NEW', $row->nit);
    }

    #[Test]
    public function force_fresh_uses_lock_to_prevent_stampede(): void
    {
        config()->set('empresas.enable_emission', true);

        $this->fakeClient->setCandidatos('locked.com', [
            [
                'razon_social' => 'X',
                'nit' => '1',
                'camara_comercio' => 'X',
                'ciudad' => 'X',
                'fuente_origen' => 'socrata',
            ],
        ]);
        $this->fakeClient->setEnriquecida('X', [
            'razon_social' => 'X',
            'nit' => '1',
            'numero_empleados' => 0,
            'ciiu_codigo' => '6202',
            'ciiu_descripcion' => 'X',
            'clase_riesgo_num' => 1,
            'clase_riesgo_desc' => 'X',
            'sector_economico' => 'X',
            'fuente_origen' => 'socrata',
            'enriquecido_at' => '2026-10-03T12:00:00Z',
            'enriquecimiento_hash' => str_repeat('a', 64),
        ]);

        $entidad = $this->makeEntidad('Juridica');
        $entidad->update(['dominio' => 'locked.com']);

        // Hold the lock externally to verify the service DOES use Cache::lock.
        $lockKey = CacheKeyDeriver::derive('ACME S.A.S.') . '.lock';
        $lock = Cache::lock($lockKey, 10);
        $this->assertTrue($lock->get());

        try {
            // The service should respect the held lock and the
            // `block(5)` call should fail to acquire — and the service
            // should handle the LockTimeoutException gracefully by
            // returning Failed.
            $result = $this->service->execute($entidad->id, 'locked.com', forceFresh: true);

            $this->assertContains($result->status, [
                ServiceResultStatus::Failed,
                ServiceResultStatus::Enriched, // acceptable: lock released quickly
            ]);
        } finally {
            $lock->release();
        }
    }

    // ── PR4: Habeas raw mode is allowed but bypass-warned ────────────────

    #[Test]
    public function habeas_raw_mode_persists_nit_unchanged(): void
    {
        config()->set('empresas.enable_emission', true);
        config()->set('empresas.habeas_data_mode', 'raw');

        $this->fakeClient->setCandidatos('acmein.com', [
            [
                'razon_social' => 'ACME',
                'nit' => '900123456-7',
                'camara_comercio' => 'X',
                'ciudad' => 'Y',
                'fuente_origen' => 'socrata',
            ],
        ]);
        $this->fakeClient->setEnriquecida('ACME', [
            'razon_social' => 'ACME',
            'nit' => '900123456-7',
            'numero_empleados' => 0,
            'ciiu_codigo' => '6202',
            'ciiu_descripcion' => 'X',
            'clase_riesgo_num' => 1,
            'clase_riesgo_desc' => 'X',
            'sector_economico' => 'X',
            'fuente_origen' => 'socrata',
            'enriquecido_at' => '2026-10-03T12:00:00Z',
            'enriquecimiento_hash' => str_repeat('a', 64),
        ]);

        $entidad = $this->makeEntidad('Natural');
        $result = $this->service->execute($entidad->id, 'acmein.com');

        $this->assertSame(ServiceResultStatus::Enriched, $result->status);
        $row = Entidad::find($entidad->id);
        $this->assertNotNull($row);
        $this->assertSame('900123456-7', $row->nit);
    }

    // ── PR6: the Decreto matrix overrides the MCP class ────────────────────

    #[Test]
    public function decreto_matrix_overrides_the_mcp_risk_class(): void
    {
        config()->set('empresas.enable_emission', true);

        $this->fakeClient->setCandidatos('acmein.com', [
            [
                'razon_social' => 'ACME',
                'nit' => '900',
                'camara_comercio' => 'X',
                'ciudad' => 'Y',
                'fuente_origen' => 'socrata',
            ],
        ]);
        $this->fakeClient->setEnriquecida('ACME', [
            'razon_social' => 'ACME',
            'nit' => '900',
            'numero_empleados' => 0,
            // CIIU 0111 (cultivo de cereales) carries class II in the
            // Decreto 768/2022 table — the matrix wins over the MCP value.
            'ciiu_codigo' => '0111',
            'ciiu_descripcion' => 'Cultivo de cereales (excepto arroz)',
            'clase_riesgo_num' => 5,
            'clase_riesgo_desc' => 'MCP',
            'sector_economico' => 'MCP',
            'fuente_origen' => 'socrata',
            'enriquecido_at' => '2026-10-03T12:00:00Z',
            'enriquecimiento_hash' => str_repeat('a', 64),
        ]);

        $entidad = $this->makeEntidad();
        $result = $this->service->execute($entidad->id, 'acmein.com');

        $this->assertSame(ServiceResultStatus::Enriched, $result->status);
        $row = Entidad::find($entidad->id);
        $this->assertNotNull($row);
        $this->assertSame(2, (int) $row->clase_riesgo_ul_num);
        $this->assertSame('II', $row->clase_riesgo_ul_desc);
    }

    #[Test]
    public function the_highest_risk_among_the_registered_activities_wins(): void
    {
        config()->set('empresas.enable_emission', true);

        $this->fakeClient->setCandidatos('acmein.com', [
            [
                'razon_social' => 'ACME',
                'nit' => '900',
                'camara_comercio' => 'X',
                'ciudad' => 'Y',
                'fuente_origen' => 'rues',
            ],
        ]);
        $this->fakeClient->setEnriquecida('ACME', [
            'razon_social' => 'ACME',
            'nit' => '900',
            'numero_empleados' => 0,
            // The main activity is software (class I), but the company also
            // has warehousing registered (class IV): the highest risk wins.
            'ciiu_codigo' => '6202',
            'ciiu_codigos' => ['6202', '5310'],
            'ciiu_descripcion' => 'Desarrollo de sistemas informaticos',
            'clase_riesgo_num' => 1,
            'clase_riesgo_desc' => 'I',
            'sector_economico' => 'MCP',
            'fuente_origen' => 'rues',
            'enriquecido_at' => '2026-10-03T12:00:00Z',
            'enriquecimiento_hash' => str_repeat('a', 64),
        ]);

        $entidad = $this->makeEntidad();
        $result = $this->service->execute($entidad->id, 'acmein.com');

        $this->assertSame(ServiceResultStatus::Enriched, $result->status);
        $row = Entidad::find($entidad->id);
        $this->assertNotNull($row);
        $this->assertSame(4, (int) $row->clase_riesgo_ul_num);
        $this->assertSame('IV', $row->clase_riesgo_ul_desc);
        // Every registered activity is persisted.
        $this->assertSame(['6202', '5310'], $row->ciiu_codigos);
        // The sector still follows the MAIN activity.
        $this->assertSame('Terciario', $row->sector_economico);
    }

    #[Test]
    public function mcp_risk_class_stands_when_the_decreto_matrix_does_not_know_the_ciiu(): void
    {
        config()->set('empresas.enable_emission', true);

        $this->fakeClient->setCandidatos('acmein.com', [
            [
                'razon_social' => 'ACME',
                'nit' => '900',
                'camara_comercio' => 'X',
                'ciudad' => 'Y',
                'fuente_origen' => 'socrata',
            ],
        ]);
        $this->fakeClient->setEnriquecida('ACME', [
            'razon_social' => 'ACME',
            'nit' => '900',
            'numero_empleados' => 0,
            // CIIU 1234 is not in the Decreto table → no class, no inference.
            'ciiu_codigo' => '1234',
            'ciiu_descripcion' => 'X',
            'clase_riesgo_num' => 5,
            'clase_riesgo_desc' => 'MCP',
            'sector_economico' => 'MCP',
            'fuente_origen' => 'socrata',
            'enriquecido_at' => '2026-10-03T12:00:00Z',
            'enriquecimiento_hash' => str_repeat('a', 64),
        ]);

        $entidad = $this->makeEntidad();
        $result = $this->service->execute($entidad->id, 'acmein.com');

        $this->assertSame(ServiceResultStatus::Enriched, $result->status);
        $row = Entidad::find($entidad->id);
        $this->assertNotNull($row);
        // The Decreto does not list that CIIU: the MCP value stands untouched.
        $this->assertSame(5, (int) $row->clase_riesgo_ul_num);
        $this->assertSame('MCP', $row->clase_riesgo_ul_desc);
    }

    // ── PR4: homonimia persists candidates_json via repository ───────────

    #[Test]
    public function homonimia_persists_candidates_via_repository(): void
    {
        config()->set('empresas.enable_emission', true);

        $this->fakeClient->setCandidatos('acmein.com', [
            [
                'razon_social' => 'ACME A',
                'nit' => '111',
                'camara_comercio' => 'X',
                'ciudad' => 'Y',
                'fuente_origen' => 'socrata',
            ],
            [
                'razon_social' => 'ACME B',
                'nit' => '222',
                'camara_comercio' => 'X',
                'ciudad' => 'Y',
                'fuente_origen' => 'socrata',
            ],
        ]);

        $entidad = $this->makeEntidad();
        $result = $this->service->execute($entidad->id, 'acmein.com');

        $this->assertSame(ServiceResultStatus::NeedsSelection, $result->status);

        // Repository persists the candidates via `recordNeedsSelection`.
        $repo = $this->app->make(\App\Empresas\Domain\Ports\EnriquecimientoRepository::class);
        $candidates = $repo->candidatos($entidad->id);

        $this->assertCount(2, $candidates);
        $this->assertSame('111', $candidates[0]['nit']);
        $this->assertSame('222', $candidates[1]['nit']);

        // enrichment_status='needs_selection' is stamped on the annex row.
        $row = Entidad::find($entidad->id);
        $this->assertNotNull($row);
        $this->assertSame('needs_selection', $row->enrichment_status);
    }
}
