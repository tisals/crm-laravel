<?php

namespace Tests\Feature\Frio;

use App\Frio\Models\FrioCampania;
use App\Frio\Models\FrioCuentaCorreo;
use App\Frio\Models\FrioPaso;
use App\Models\Permiso;
use App\Models\Rol;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The review screen of the cold campaigns.
 *
 * Two contracts are pinned here, because both were broken in a way the
 * screen could not show (the campaign said "0 pasos" and the account said
 * "sin clave" while the database had both):
 *
 *   - The detail of a campaign carries the steps at the TOP level: the
 *     screen reads them from there to list the sequence and to open the
 *     editor of the copy.
 *   - The list of accounts says whether a password is STORED (it cannot be
 *     read back), so the screen can tell "configured" from "not configured".
 */
class FrioPantallasTest extends TestCase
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

    private function campania(): FrioCampania
    {
        return FrioCampania::create([
            'nombre' => 'TIS - Diagnostico digital SG-SST',
            'codigo' => 'TIS',
            'marca' => 'Tecnoinnsoft',
            'dominio' => 'tecnoinnsoft.com',
            'objetivo' => 'Que la empresa se registre al diagnostico.',
            'tope_diario' => 900,
            'activa' => false,
        ]);
    }

    #[Test]
    public function el_detalle_de_una_campania_trae_los_pasos_en_el_nivel_superior(): void
    {
        $token = $this->authenticate();
        $campania = $this->campania();

        FrioPaso::create([
            'campania_id' => $campania->id,
            'orden' => 1,
            'tipo' => 'autorizacion',
            'espera_dias' => 0,
            'asunto' => 'Un permiso que le pido',
            'cuerpo' => 'Le pido permiso.',
            'estado' => 'borrador',
        ]);

        FrioPaso::create([
            'campania_id' => $campania->id,
            'orden' => 2,
            'tipo' => 'comercial',
            'espera_dias' => 2,
            'asunto' => 'Su autoevaluacion',
            'cuerpo' => 'Informativo.',
            'estado' => 'borrador',
        ]);

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/frio/campanias/'.$campania->id);

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            // The steps are at the top level: this is what the screen reads.
            ->assertJsonPath('data.pasos.0.asunto', 'Un permiso que le pido')
            ->assertJsonPath('data.pasos.1.asunto', 'Su autoevaluacion')
            ->assertJsonCount(2, 'data.pasos');
    }

    #[Test]
    public function la_cuenta_de_correo_declara_si_tiene_clave_guardada(): void
    {
        $token = $this->authenticate();

        $cuenta = FrioCuentaCorreo::create([
            'nombre' => 'contacto tecnoinnsoft',
            'host' => 'smtp.hostinger.com',
            'puerto' => 465,
            'usuario' => 'contacto@tecnoinnsoft.com',
            'remitente_email' => 'contacto@tecnoinnsoft.com',
            'activa' => true,
        ]);

        // Through the mutator: the password is encrypted, never stored raw.
        $cuenta->clave = 'la-clave-secreta';
        $cuenta->save();

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/frio/cuentas-correo');

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.0.clave_configurada', true)
            // The encrypted password NEVER travels to the screen.
            ->assertJsonMissingPath('data.0.clave_cifrada');
    }

    #[Test]
    public function una_cuenta_sin_clave_lo_declara_y_no_puede_enviar(): void
    {
        $token = $this->authenticate();

        FrioCuentaCorreo::create([
            'nombre' => 'sin clave',
            'host' => 'smtp.hostinger.com',
            'puerto' => 465,
            'usuario' => 'contacto@tecnoinnsoft.com',
            'remitente_email' => 'contacto@tecnoinnsoft.com',
            'activa' => true,
        ]);

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/frio/cuentas-correo');

        $response->assertStatus(200)
            ->assertJsonPath('data.0.clave_configurada', false);
    }

    #[Test]
    public function la_campana_no_se_activa_con_pasos_sin_aprobar(): void
    {
        $token = $this->authenticate();
        $campania = $this->campania();

        $cuenta = FrioCuentaCorreo::create([
            'nombre' => 'contacto tecnoinnsoft',
            'host' => 'smtp.hostinger.com',
            'puerto' => 465,
            'usuario' => 'contacto@tecnoinnsoft.com',
            'remitente_email' => 'contacto@tecnoinnsoft.com',
            'activa' => true,
        ]);

        $cuenta->clave = 'la-clave-secreta';
        $cuenta->save();

        $campania->cuenta_correo_id = $cuenta->id;
        $campania->save();

        FrioPaso::create([
            'campania_id' => $campania->id,
            'orden' => 1,
            'tipo' => 'comercial',
            'espera_dias' => 0,
            'asunto' => 'Sin aprobar',
            'cuerpo' => 'Todavia en borrador.',
            'estado' => 'borrador',
        ]);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/frio/campanias/'.$campania->id.'/activar')
            ->assertStatus(422);

        $this->assertFalse((bool) $campania->fresh()->activa);
    }
}
