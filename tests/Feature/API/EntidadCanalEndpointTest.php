<?php

namespace Tests\Feature\API;

use App\Models\Entidad;
use App\Models\EntidadCanal;
use App\Models\Permiso;
use App\Models\Rol;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `complementar-entidad` — `GET /api/v1/entidad/{id}/canales`.
 *
 * The contact channels of a company (phone, email, web, social networks,
 * address) live in their own table with a `tipo` that says what each one
 * is, so the front can show them without guessing.
 */
class EntidadCanalEndpointTest extends TestCase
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

    private function makeEntidad(string $identificacion = '900123456'): Entidad
    {
        return Entidad::create([
            'tipo_persona' => 'Juridica',
            'tipo_id' => 'NIT',
            'identificacion' => $identificacion,
            'nombre' => 'Tecnoinnsoft SAS',
            'dominio' => 'tecnoinnsoft.com',
            'estado' => 'Activo',
        ]);
    }

    #[Test]
    public function it_returns_the_channels_of_the_entity(): void
    {
        $token = $this->authenticate();
        $entidad = $this->makeEntidad();

        EntidadCanal::create([
            'entidad_id' => $entidad->id,
            'tipo' => 'telefono',
            'valor' => '606 123 4567',
            'es_principal' => true,
            'estado' => 'Activo',
        ]);
        EntidadCanal::create([
            'entidad_id' => $entidad->id,
            'tipo' => 'instagram',
            'valor' => 'instagram.com/tecnoinnsoft',
            'estado' => 'Activo',
        ]);

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson("/api/v1/entidad/{$entidad->id}/canales");

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.tipo', 'telefono')
            ->assertJsonPath('data.0.valor', '606 123 4567')
            ->assertJsonPath('data.0.es_principal', true)
            ->assertJsonPath('data.1.tipo', 'instagram');
    }

    #[Test]
    public function it_returns_an_empty_list_when_the_entity_has_no_channels(): void
    {
        $token = $this->authenticate();
        $entidad = $this->makeEntidad();

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson("/api/v1/entidad/{$entidad->id}/canales");

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonCount(0, 'data');
    }

    #[Test]
    public function it_returns_404_when_the_entity_does_not_exist(): void
    {
        $token = $this->authenticate();

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/entidad/999999/canales');

        $response->assertStatus(404);
    }

    #[Test]
    public function it_does_not_return_the_channels_of_another_entity(): void
    {
        $token = $this->authenticate();
        $entidad = $this->makeEntidad();
        $otra = $this->makeEntidad('900654321');

        EntidadCanal::create([
            'entidad_id' => $otra->id,
            'tipo' => 'email',
            'valor' => 'otra@tecnoinnsoft.com',
            'estado' => 'Activo',
        ]);

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson("/api/v1/entidad/{$entidad->id}/canales");

        $response->assertStatus(200)->assertJsonCount(0, 'data');
    }

    #[Test]
    public function it_ignores_the_channels_that_are_not_active(): void
    {
        $token = $this->authenticate();
        $entidad = $this->makeEntidad();

        EntidadCanal::create([
            'entidad_id' => $entidad->id,
            'tipo' => 'telefono',
            'valor' => '606 000 0000',
            'estado' => 'Inactivo',
        ]);

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson("/api/v1/entidad/{$entidad->id}/canales");

        $response->assertStatus(200)->assertJsonCount(0, 'data');
    }
}
