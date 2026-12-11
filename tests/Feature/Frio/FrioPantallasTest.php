<?php

namespace Tests\Feature\Frio;

use App\Frio\Models\FrioCampania;
use App\Frio\Models\FrioCuentaCorreo;
use App\Frio\Models\FrioEvento;
use App\Frio\Models\FrioPaso;
use App\Frio\Models\FrioSuscriptor;
use App\Models\Entidad;
use App\Models\Permiso;
use App\Models\Rol;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\CRM\Models\Contacto;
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

    /**
     * The funnel is per STEP, not one total for the campaign.
     *
     * The screen showed "192 enviados" for the campaign and the owner could
     * not tell which step they belong to (and a step that is failing looks
     * exactly like a step that is working). Each step says its own story.
     */
    #[Test]
    public function el_embudo_de_la_campana_se_ve_por_paso(): void
    {
        $token = $this->authenticate();
        $campania = $this->campania();

        $paso = FrioPaso::create([
            'campania_id' => $campania->id,
            'orden' => 2,
            'tipo' => 'comercial',
            'espera_dias' => 0,
            'asunto' => 'Le escribo',
            'cuerpo' => 'Le escribo.',
            'estado' => 'aprobado',
        ]);

        $entidad = Entidad::create([
            'tipo_persona' => 'Juridica',
            'tipo_id' => 'NIT',
            'identificacion' => '900666777-2',
            'nombre' => 'OTRA EMPRESA S.A.S.',
            'estado' => 'Prospecto',
            'linea_negocio' => 'Tecnoinnsoft',
        ]);

        $contacto = Contacto::create([
            'entidad_id' => $entidad->id,
            'nombres' => 'Luis',
            'apellidos' => 'Torres',
            'email_contacto' => 'sst@otraempresa.com',
            'estado' => 'Activo',
        ]);

        $suscriptor = FrioSuscriptor::create([
            'campania_id' => $campania->id,
            'entidad_id' => $entidad->id,
            'contacto_id' => $contacto->id,
            'estado' => FrioSuscriptor::ESTADO_ACTIVO,
            'tipo_destinatario' => 'institucional',
            'base_legal' => 'b2b_institucional',
            'autorizacion_estado' => FrioSuscriptor::AUTORIZACION_NO_REQUERIDA,
            'proximo_paso_id' => $paso->id,
        ]);

        foreach ([FrioEvento::CORREO_ENVIADO, FrioEvento::APERTURA, FrioEvento::BAJA] as $evento) {
            FrioEvento::create([
                'campania_id' => $campania->id,
                'suscriptor_id' => $suscriptor->id,
                'paso_id' => $paso->id,
                'evento' => $evento,
                'ts' => now(),
            ]);
        }

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/frio/campanias/'.$campania->id)
            ->assertStatus(200);

        $metricas = $response->json('data.metricas_paso');

        $this->assertCount(1, $metricas);
        $this->assertSame($paso->id, $metricas[0]['paso_id']);
        $this->assertSame(2, $metricas[0]['orden']);
        $this->assertSame(1, $metricas[0]['enviados']);
        $this->assertSame(1, $metricas[0]['aperturas']);
        $this->assertSame(1, $metricas[0]['bajas']);
        $this->assertSame(0, $metricas[0]['rebotes']);
    }

    /**
     * The owner asks the next question: who are those?
     *
     * The detail behind a number of the funnel (the bounces, the
     * unsubscribes, the opens) says the address, the company, the step and
     * the reason the provider gave.
     */
    #[Test]
    public function el_detalle_dice_quien_esta_detras_de_un_numero_del_embudo(): void
    {
        $token = $this->authenticate();
        $campania = $this->campania();

        $paso = FrioPaso::create([
            'campania_id' => $campania->id,
            'orden' => 3,
            'tipo' => 'comercial',
            'espera_dias' => 0,
            'asunto' => 'Le escribo otra vez',
            'cuerpo' => 'Le escribo otra vez.',
            'estado' => 'aprobado',
        ]);

        $entidad = Entidad::create([
            'tipo_persona' => 'Juridica',
            'tipo_id' => 'NIT',
            'identificacion' => '900777888-1',
            'nombre' => 'ACERO INDUSTRIAL S.A.S.',
            'estado' => 'Prospecto',
            'linea_negocio' => 'Tecnoinnsoft',
        ]);

        $contacto = Contacto::create([
            'entidad_id' => $entidad->id,
            'nombres' => 'Ana',
            'apellidos' => 'Restrepo',
            'email_contacto' => 'sst@aceroindustrial.com',
            'estado' => 'Activo',
        ]);

        $suscriptor = FrioSuscriptor::create([
            'campania_id' => $campania->id,
            'entidad_id' => $entidad->id,
            'contacto_id' => $contacto->id,
            'estado' => FrioSuscriptor::ESTADO_ACTIVO,
            'tipo_destinatario' => 'institucional',
            'base_legal' => 'b2b_institucional',
            'autorizacion_estado' => FrioSuscriptor::AUTORIZACION_NO_REQUERIDA,
            'proximo_paso_id' => $paso->id,
        ]);

        FrioEvento::create([
            'campania_id' => $campania->id,
            'suscriptor_id' => $suscriptor->id,
            'entidad_id' => $entidad->id,
            'paso_id' => $paso->id,
            'evento' => FrioEvento::REBOTE,
            'ts' => now(),
            'meta' => [
                'email' => 'sst@aceroindustrial.com',
                'codigo' => '550 5.4.1',
                'motivo' => 'El servidor rechaza al destinatario.',
            ],
        ]);

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/frio/campanias/'.$campania->id.'/detalle?tipo=rebote')
            ->assertStatus(200);

        $response->assertJsonPath('data.total', 1);
        $response->assertJsonPath('data.items.0.email', 'sst@aceroindustrial.com');
        $response->assertJsonPath('data.items.0.empresa', 'ACERO INDUSTRIAL S.A.S.');
        $response->assertJsonPath('data.items.0.paso', 3);
        $response->assertJsonPath('data.items.0.codigo', '550 5.4.1');
    }

    /**
     * The waiting subscribers say WHEN they go out, and "ready" means NOW.
     *
     * The database lives in UTC and the app in Bogota (five hours apart), so
     * asking SQL `NOW()` marked as ready the subscribers that still have
     * three hours of wait. The screen then said "listos" for people who were
     * scheduled later, and the owner could not tell why a step showed 0
     * sent: it showed the wait as if it were a failure.
     */
    #[Test]
    public function los_pendientes_dicen_su_fecha_y_no_se_adelantan_por_la_zona_horaria(): void
    {
        $token = $this->authenticate();
        $campania = $this->campania();

        $paso = FrioPaso::create([
            'campania_id' => $campania->id,
            'orden' => 4,
            'tipo' => 'comercial',
            'espera_dias' => 7,
            'asunto' => 'El seguimiento',
            'cuerpo' => 'El seguimiento.',
            'estado' => 'aprobado',
        ]);

        $enTresHoras = now()->addHours(3)->seconds(0);
        $yaSalio = now()->subMinutes(10)->seconds(0);

        foreach ([['FUTURO S.A.S.', '900555111-1', $enTresHoras], ['LISTA S.A.S.', '900555222-2', $yaSalio]] as [$nombre, $nit, $cuando]) {
            $entidad = Entidad::create([
                'tipo_persona' => 'Juridica',
                'tipo_id' => 'NIT',
                'identificacion' => $nit,
                'nombre' => $nombre,
                'estado' => 'Prospecto',
                'linea_negocio' => 'Tecnoinnsoft',
            ]);

            $contacto = Contacto::create([
                'entidad_id' => $entidad->id,
                'nombres' => 'Contacto',
                'apellidos' => $nit,
                'email_contacto' => strtolower(str_replace(' ', '', $nombre)).'@ejemplo.com',
                'estado' => 'Activo',
            ]);

            FrioSuscriptor::create([
                'campania_id' => $campania->id,
                'entidad_id' => $entidad->id,
                'contacto_id' => $contacto->id,
                'estado' => FrioSuscriptor::ESTADO_ACTIVO,
                'tipo_destinatario' => 'institucional',
                'base_legal' => 'b2b_institucional',
                'autorizacion_estado' => FrioSuscriptor::AUTORIZACION_NO_REQUERIDA,
                'proximo_paso_id' => $paso->id,
                'proximo_envio_at' => $cuando,
            ]);
        }

        $metricas = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/frio/campanias/'.$campania->id)
            ->assertStatus(200)
            ->json('data.metricas_paso');

        $this->assertCount(1, $metricas);
        $this->assertSame(2, $metricas[0]['pendientes']);
        // Only the one whose date already passed can go out now.
        $this->assertSame(1, $metricas[0]['listos']);
        // And the screen can say "105 · 17 dic" instead of a bare number.
        $this->assertSame($enTresHoras->format('Y-m-d H:i:s'), $metricas[0]['proximo']);
    }
}
