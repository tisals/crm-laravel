<?php

namespace Tests\Feature\API;

use App\Models\Entidad;
use App\Models\Permiso;
use App\Models\Rol;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `complementar-entidad` —
 * `GET /api/v1/entidad/{id}/enriquecimiento/buscar?razon_social=...`.
 *
 * The automatic lookup only offers the candidates it found by itself. When
 * the company is not there — a brand that is not the legal name, a
 * spelling the registry does not use — the user searches the registry and
 * picks the right one.
 */
class EntidadEnriquecimientoBuscarTest extends TestCase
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
    public function it_returns_the_companies_the_registry_knows(): void
    {
        $token = $this->authenticate();
        $entidad = $this->makeEntidad();

        $fake = app(\App\Empresas\Domain\Ports\McpEmpresaClient::class);
        $fake->setCandidatos('', [
            [
                'razon_social' => 'Tecnoinnsoft S.A.S.',
                'nit' => '900123456',
                'camara_comercio' => 'BOGOTA',
                'ciudad' => '',
                'fuente_origen' => 'rues',
            ],
        ]);

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson("/api/v1/entidad/{$entidad->id}/enriquecimiento/buscar?razon_social=Tecnoinnsoft");

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.razon_social', 'Tecnoinnsoft S.A.S.')
            ->assertJsonPath('data.0.nit', '900123456');
    }

    #[Test]
    public function it_requires_a_search_term(): void
    {
        $token = $this->authenticate();
        $entidad = $this->makeEntidad();

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson("/api/v1/entidad/{$entidad->id}/enriquecimiento/buscar");

        $response->assertStatus(422);
    }

    #[Test]
    public function it_returns_an_empty_list_when_the_registry_knows_nothing(): void
    {
        $token = $this->authenticate();
        $entidad = $this->makeEntidad();

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson("/api/v1/entidad/{$entidad->id}/enriquecimiento/buscar?razon_social=NADA");

        $response->assertStatus(200)->assertJsonCount(0, 'data');
    }
}
