<?php

namespace Tests\Feature\API;

use App\Empresas\Domain\Ports\McpEmpresaClient;
use App\Empresas\Infrastructure\Jobs\EnriquecerEmpresaJob;
use App\Models\Ciudad;
use App\Models\Entidad;
use App\Models\Permiso;
use App\Models\Rol;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * PR5 of `complementar-entidad` — `POST /api/v1/entidad/{id}/enriquecer`.
 *
 * Async by default (the job is queued and the caller gets 202 + 'pending');
 * `sync: true` runs the pipeline inline and returns the payload.
 */
class ExplicitEnriquecerEndpointTest extends TestCase
{
    use RefreshDatabase;

    private function authenticate(): string
    {
        $rol = Rol::create(['nombre' => 'Admin', 'estado' => 'Activo']);
        Permiso::create(['rol_id' => $rol->id, 'vista' => '*']);

        $usuario = Usuario::create([
            'nombre' => 'Admin User',
            'email' => 'admin@test.com',
            'password_hash' => bcrypt('password123'),
            'rol_id' => $rol->id,
            'estado' => 'Activo',
        ]);

        return $usuario->createToken('test-token')->plainTextToken;
    }

    private function makeEntidad(?string $dominio = 'tecnoinnsoft.com'): Entidad
    {
        Ciudad::create([
            'cod_municipio' => '05001',
            'nombre' => 'Medellín',
            'departamento' => 'Antioquia',
        ]);

        return Entidad::create([
            'tipo_persona' => 'Juridica',
            'tipo_id' => 'NIT',
            'identificacion' => '900123456',
            'nombre' => 'Tecnoinnsoft SAS',
            'nombre_comercial' => 'Tecnoinnsoft',
            'direccion' => 'Calle 123 #45-67',
            'ciudad_cod' => '05001',
            'dominio' => $dominio,
            'estado' => 'Activo',
        ]);
    }

    private function primeMcp(): void
    {
        /** @var McpEmpresaClient $fake */
        $fake = app(McpEmpresaClient::class);

        $fake->setCandidatos('tecnoinnsoft.com', [
            [
                'razon_social' => 'Tecnoinnsoft SAS',
                'nit' => '900123456',
                'camara_comercio' => 'Cámara de Comercio de Medellín',
                'ciudad' => 'MEDELLÍN',
                'fuente_origen' => 'socrata',
            ],
        ]);

        $fake->setEnriquecida('Tecnoinnsoft SAS', [
            'razon_social' => 'Tecnoinnsoft SAS',
            'nit' => '900123456',
            'numero_empleados' => 12,
            'ciiu_codigo' => '6202',
            'ciiu_descripcion' => 'Desarrollo de sistemas informáticos',
            'clase_riesgo_num' => 1,
            'clase_riesgo_desc' => 'I',
            'sector_economico' => 'Terciario',
            'fuente_origen' => 'socrata',
        ]);
    }

    #[Test]
    public function it_queues_the_enrichment_and_returns_pending(): void
    {
        Queue::fake();
        $token = $this->authenticate();
        $entidad = $this->makeEntidad();

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson("/api/v1/entidad/{$entidad->id}/enriquecer");

        $response->assertStatus(202)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.entidad_id', $entidad->id)
            ->assertJsonPath('data.enrichment_status', 'pending')
            ->assertJsonPath('data.queued', true);

        Queue::assertPushed(EnriquecerEmpresaJob::class, function (EnriquecerEmpresaJob $job) use ($entidad) {
            return $job->entidadId === $entidad->id && $job->termino === 'tecnoinnsoft.com';
        });
    }

    #[Test]
    public function it_queues_the_enrichment_when_only_the_legal_name_is_known(): void
    {
        // The domain is only a HINT for the registry: the legal name is
        // what the registry answers to, and only 69% of the entities carry
        // a domain. An entity without one is still enrichable, so the
        // endpoint queues the job with the legal name as the term.
        Queue::fake();
        $token = $this->authenticate();
        $entidad = $this->makeEntidad(null);

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson("/api/v1/entidad/{$entidad->id}/enriquecer");

        $response->assertStatus(202)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.entidad_id', $entidad->id)
            ->assertJsonPath('data.enrichment_status', 'pending');

        Queue::assertPushed(EnriquecerEmpresaJob::class, function (EnriquecerEmpresaJob $job) use ($entidad) {
            return $job->entidadId === $entidad->id && $job->termino === $entidad->nombre;
        });
    }

    #[Test]
    public function it_rejects_an_entity_with_neither_a_domain_nor_a_legal_name(): void
    {
        // No domain, no razon_social_or_nit in the body and no legal name:
        // there is nothing for the registry to answer to.
        Queue::fake();
        $token = $this->authenticate();
        $entidad = $this->makeEntidad(null);
        $entidad->forceFill(['nombre' => ''])->save();

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson("/api/v1/entidad/{$entidad->id}/enriquecer");

        $response->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error', 'no_dominio');

        Queue::assertNothingPushed();
    }

    #[Test]
    public function it_returns_404_for_an_unknown_entity(): void
    {
        $token = $this->authenticate();

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/entidad/999999/enriquecer');

        $response->assertStatus(404);
    }

    #[Test]
    public function it_requires_authentication(): void
    {
        $entidad = $this->makeEntidad();

        $response = $this->postJson("/api/v1/entidad/{$entidad->id}/enriquecer");

        $response->assertStatus(401);
    }

    #[Test]
    public function it_runs_the_pipeline_inline_when_sync_is_requested(): void
    {
        $token = $this->authenticate();
        $entidad = $this->makeEntidad();
        $this->primeMcp();

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson("/api/v1/entidad/{$entidad->id}/enriquecer", ['sync' => true]);

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.nit', '900123456')
            ->assertJsonPath('data.ciiu_codigo', '6202')
            // The Decreto 768/2022 table is authoritative for the class.
            ->assertJsonPath('data.clase_riesgo_num', 1)
            ->assertJsonPath('data.clase_riesgo_desc', 'I')
            // The sector comes from the CIIU itself (DANE division 62).
            ->assertJsonPath('data.sector_economico', 'Terciario')
            ->assertJsonPath('data.fuente_origen', 'socrata');

        $this->assertDatabaseHas('entidad', [
            'id' => $entidad->id,
            'nit' => '900123456',
            'clase_riesgo_ul_num' => 1,
            'sector_economico' => 'Terciario',
        ]);
    }

    #[Test]
    public function it_resolves_by_razon_social_or_nit_without_a_domain(): void
    {
        $token = $this->authenticate();
        $entidad = $this->makeEntidad(null);
        $this->primeMcp();

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson("/api/v1/entidad/{$entidad->id}/enriquecer", [
                'razon_social_or_nit' => 'Tecnoinnsoft SAS',
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.nit', '900123456');
    }
}
