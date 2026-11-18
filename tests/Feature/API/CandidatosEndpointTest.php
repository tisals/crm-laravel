<?php

namespace Tests\Feature\API;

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
 * `GET /api/v1/entidad/{id}/enriquecimiento/candidatos`.
 *
 * The candidates only exist while the homonymia decision is pending; any
 * other state answers 404.
 */
class CandidatosEndpointTest extends TestCase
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

    #[Test]
    public function it_returns_404_when_there_is_no_pending_selection(): void
    {
        $token = $this->authenticate();
        $entidad = $this->makeEntidad();

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson("/api/v1/entidad/{$entidad->id}/enriquecimiento/candidatos");

        $response->assertStatus(404);
    }

    #[Test]
    public function it_returns_404_when_the_enrichment_already_finished(): void
    {
        $token = $this->authenticate();
        $entidad = $this->makeEntidad();

        EntidadEnriquecimiento::create([
            'entidad_id' => $entidad->id,
            'enrichment_status' => 'enriched',
            'enriquecido_at' => now(),
        ]);

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson("/api/v1/entidad/{$entidad->id}/enriquecimiento/candidatos");

        $response->assertStatus(404);
    }

    #[Test]
    public function it_returns_the_pending_candidates(): void
    {
        $token = $this->authenticate();
        $entidad = $this->makeEntidad();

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
                [
                    'razon_social' => 'Tecnoinnsoft_ltda',
                    'nit' => '900654321',
                    'camara_comercio' => 'Cámara de Comercio de Medellín',
                    'ciudad' => 'MEDELLÍN',
                    'fuente_origen' => 'socrata',
                ],
            ], JSON_UNESCAPED_UNICODE),
        ]);

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson("/api/v1/entidad/{$entidad->id}/enriquecimiento/candidatos");

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.razon_social', 'Tecnoinnsoft S.A.S.')
            ->assertJsonPath('data.0.nit', '900123456')
            ->assertJsonPath('data.0.fuente_origen', 'socrata');
    }
}
