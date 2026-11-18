<?php

namespace Tests\Feature\API;

use App\Empresas\Domain\Ports\McpEmpresaClient;
use App\Models\Entidad;
use App\Models\EntidadEnriquecimiento;
use App\Models\Permiso;
use App\Models\Rol;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * PR5 of `complementar-entidad` —
 * `POST /api/v1/entidad/{id}/enriquecer/seleccionar`.
 *
 * The user picks one of the homonymia candidates and the pipeline finishes
 * for that company.
 */
class SeleccionarCandidatoEndpointTest extends TestCase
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

    private function makeEntidad(): Entidad
    {
        return Entidad::create([
            'tipo_persona' => 'Juridica',
            'tipo_id' => 'NIT',
            'identificacion' => '900123456',
            'nombre' => 'Tecnoinnsoft SAS',
            'dominio' => 'tecnoinnsoft.com',
            'estado' => 'Activo',
        ]);
    }

    private function primeMcp(): void
    {
        /** @var McpEmpresaClient $fake */
        $fake = app(McpEmpresaClient::class);

        $fake->setEnriquecida('Tecnoinnsoft S.A.S.', [
            'razon_social' => 'Tecnoinnsoft S.A.S.',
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
    public function it_resolves_the_selected_candidate(): void
    {
        $token = $this->authenticate();
        $entidad = $this->makeEntidad();
        $this->primeMcp();

        EntidadEnriquecimiento::create([
            'entidad_id' => $entidad->id,
            'enrichment_status' => 'needs_selection',
            'candidatos_json' => json_encode([
                [
                    'razon_social' => 'Tecnoinnsoft S.A.S.',
                    'nit' => '900123456',
                    'camara_comercio' => 'Cámara de Comercio de Medellín',
                    'ciudad' => 'MEDELLÍN',
                    'fuente_origen' => 'socrata',
                ],
            ], JSON_UNESCAPED_UNICODE),
        ]);

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson("/api/v1/entidad/{$entidad->id}/enriquecer/seleccionar", [
                'candidato' => [
                    'razon_social' => 'Tecnoinnsoft S.A.S.',
                    'nit' => '900123456',
                ],
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.nit', '900123456')
            ->assertJsonPath('data.clase_riesgo_num', 1)
            ->assertJsonPath('data.sector_economico', 'Terciario');

        $this->assertDatabaseHas('entidad_enriquecimiento', [
            'entidad_id' => $entidad->id,
            'nit' => '900123456',
            'enrichment_status' => 'enriched',
        ]);
    }

    #[Test]
    public function it_rejects_a_malformed_candidate(): void
    {
        $token = $this->authenticate();
        $entidad = $this->makeEntidad();

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson("/api/v1/entidad/{$entidad->id}/enriquecer/seleccionar", [
                'candidato' => ['razon_social' => 'Sin NIT'],
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('candidato.nit');
    }

    #[Test]
    public function it_rejects_a_missing_candidate(): void
    {
        $token = $this->authenticate();
        $entidad = $this->makeEntidad();

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson("/api/v1/entidad/{$entidad->id}/enriquecer/seleccionar", []);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('candidato');
    }
}
