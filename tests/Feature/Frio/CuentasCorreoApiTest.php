<?php

namespace Tests\Feature\Frio;

use App\Models\Permiso;
use App\Models\Rol;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The SMTP accounts of the screen.
 *
 * A new account is born with the limit of the PROVIDER (Hostinger: 100
 * emails per DAY per mailbox), not with the old 900: an account created
 * with the wrong cap spends the whole budget of the day in the first
 * minutes and the provider answers 451 for the rest of the day.
 */
class CuentasCorreoApiTest extends TestCase
{
    use RefreshDatabase;

    private function token(): string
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

    private function datos(array $extra = []): array
    {
        return array_merge([
            'nombre' => 'buzon de pruebas',
            'host' => 'smtp.hostinger.com',
            'puerto' => 465,
            'usuario' => 'pruebas@tecnoinnsoft.com',
            'clave' => 'la-clave',
            'remitente_email' => 'pruebas@tecnoinnsoft.com',
            'remitente_nombre' => 'Equipo TIS',
        ], $extra);
    }

    #[Test]
    public function una_cuenta_nueva_nace_con_el_limite_del_proveedor(): void
    {
        $token = $this->token();

        $response = $this->withToken($token)
            ->postJson('/api/v1/frio/cuentas-correo', $this->datos());

        $response->assertStatus(201)
            ->assertJsonPath('data.tope_diario', 100)
            ->assertJsonPath('data.envios_por_hora', 12)
            ->assertJsonPath('data.rotacion', 0)
            ->assertJsonPath('data.jornada_inicio', 7)
            ->assertJsonPath('data.jornada_inicio_min', 30)
            ->assertJsonPath('data.jornada_fin', 16);

        // The password is never read back.
        $this->assertArrayNotHasKey('clave_cifrada', $response->json('data'));
    }

    #[Test]
    public function la_cuenta_acepta_el_tope_el_ritmo_y_la_ranura(): void
    {
        $token = $this->token();

        $response = $this->withToken($token)
            ->postJson('/api/v1/frio/cuentas-correo', $this->datos([
                'tope_diario' => 100,
                'envios_por_hora' => 12,
                'rotacion' => 3,
            ]));

        $response->assertStatus(201)
            ->assertJsonPath('data.tope_diario', 100)
            ->assertJsonPath('data.envios_por_hora', 12)
            ->assertJsonPath('data.rotacion', 3);
    }

    #[Test]
    public function sin_clave_no_se_crea_la_cuenta(): void
    {
        $token = $this->token();

        $datos = $this->datos();
        unset($datos['clave']);

        $this->withToken($token)
            ->postJson('/api/v1/frio/cuentas-correo', $datos)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['clave']);
    }
}
