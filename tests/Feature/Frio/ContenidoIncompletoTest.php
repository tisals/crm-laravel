<?php

namespace Tests\Feature\Frio;

use App\Frio\Jobs\EnviarComunicadoFrioJob;
use App\Frio\Models\FrioCampania;
use App\Frio\Models\FrioCuentaCorreo;
use App\Frio\Models\FrioEvento;
use App\Frio\Models\FrioPaso;
use App\Frio\Models\FrioSuscriptor;
use App\Frio\Services\PlanificadorEnviosService;
use App\Frio\Services\ResolverPlantillasService;
use App\Mail\ComunicadoFrioMail;
use App\Models\Entidad;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Modules\CRM\Models\Contacto;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A message with a hole in it does not go out.
 *
 * The copy of the cold campaign says "su autoevaluacion dio 74,3%": a
 * subscriber without an autoevaluation (one that is not in the SG-SST
 * register) would receive "su autoevaluacion dio ", which says more about
 * the sender than about the recipient. The send is blocked, the reason is
 * recorded, and the subscriber stays where it is.
 */
class ContenidoIncompletoTest extends TestCase
{
    use RefreshDatabase;

    private function escenario(bool $conCalificacion): array
    {
        $campania = FrioCampania::create([
            'nombre' => 'TIS',
            'codigo' => 'TIS',
            'marca' => 'Tecnoinnsoft',
            'dominio' => 'tecnoinnsoft.com',
            'tope_diario' => 900,
            'activa' => true,
        ]);

        $paso = FrioPaso::create([
            'campania_id' => $campania->id,
            'orden' => 1,
            'tipo' => 'comercial',
            'espera_dias' => 0,
            'asunto' => 'Su autoevaluacion dio {{calificacion}}',
            'cuerpo' => 'Su autoevaluacion dio {{calificacion}} ({{semaforo}}).',
            'estado' => 'aprobado',
        ]);

        $entidad = Entidad::create([
            'tipo_persona' => 'Juridica',
            'tipo_id' => 'NIT',
            'identificacion' => '900333444-5',
            'nombre' => 'SIN REGISTRO S.A.S.',
            'estado' => 'Prospecto',
            'linea_negocio' => 'Tecnoinnsoft',
        ]);

        $contacto = Contacto::create([
            'entidad_id' => $entidad->id,
            'nombres' => 'Ana',
            'apellidos' => 'Restrepo',
            'email_contacto' => 'sst@sinregistro.com',
            'estado' => 'Activo',
        ]);

        $suscriptor = FrioSuscriptor::create([
            'campania_id' => $campania->id,
            'entidad_id' => $entidad->id,
            'contacto_id' => $contacto->id,
            'tipo_destinatario' => 'institucional',
            'base_legal' => 'b2b_institucional',
            'autorizacion_estado' => FrioSuscriptor::AUTORIZACION_NO_REQUERIDA,
            'estado' => FrioSuscriptor::ESTADO_ACTIVO,
            'calificacion' => $conCalificacion ? 74.25 : null,
            'semaforo' => $conCalificacion ? 'Moderado' : null,
        ]);

        // The sending account: without it the job does not even try.
        $cuenta = FrioCuentaCorreo::create([
            'nombre' => 'contacto',
            'host' => 'smtp.hostinger.com',
            'puerto' => 465,
            'usuario' => 'contacto@tecnoinnsoft.com',
            'remitente_email' => 'contacto@tecnoinnsoft.com',
            'remitente_nombre' => 'Equipo TIS',
            'activa' => true,
            'tope_diario' => 900,
            'jornada_inicio' => 8,
            'jornada_fin' => 16,
        ]);

        $cuenta->clave = 'la-clave';
        $cuenta->save();

        $campania->cuenta_correo_id = $cuenta->id;
        $campania->save();

        return [$campania, $paso, $suscriptor];
    }

    private function enviar(int $suscriptorId, int $pasoId): void
    {
        (new EnviarComunicadoFrioJob($suscriptorId, $pasoId))->handle(
            app(ResolverPlantillasService::class),
            app(PlanificadorEnviosService::class),
        );
    }

    #[Test]
    public function un_suscriptor_sin_autoevaluacion_no_recibe_el_correo(): void
    {
        Mail::fake();

        [, $paso, $suscriptor] = $this->escenario(false);

        $this->enviar($suscriptor->id, $paso->id);

        // Nothing went out.
        Mail::assertNothingSent();

        // And the reason is recorded.
        $evento = FrioEvento::where('suscriptor_id', $suscriptor->id)
            ->where('evento', FrioEvento::CONTENIDO_INCOMPLETO)
            ->first();

        $this->assertNotNull($evento);
        $this->assertContains('{{calificacion}}', $evento->meta['placeholders']);
        $this->assertContains('{{semaforo}}', $evento->meta['placeholders']);

        // The subscriber did not move: it can be fixed and picked up again.
        $this->assertSame(0, (int) $suscriptor->fresh()->envios_total);
    }

    #[Test]
    public function un_suscriptor_con_autoevaluacion_si_recibe_el_correo(): void
    {
        Mail::fake();

        [, $paso, $suscriptor] = $this->escenario(true);

        $this->enviar($suscriptor->id, $paso->id);

        Mail::assertSent(ComunicadoFrioMail::class, function (ComunicadoFrioMail $mail): bool {
            return str_contains($mail->cuerpo, '74,3') && str_contains($mail->cuerpo, 'Moderado');
        });

        $this->assertSame(0, FrioEvento::where('suscriptor_id', $suscriptor->id)
            ->where('evento', FrioEvento::CONTENIDO_INCOMPLETO)->count());
    }

    #[Test]
    public function un_paso_que_no_usa_el_dato_no_lo_necesita(): void
    {
        // A step that does not mention the qualification does not need it:
        // the message goes out even without an autoevaluation.
        Mail::fake();

        [, $paso, $suscriptor] = $this->escenario(false);

        $paso->asunto = 'Le escribo por su gestión';
        $paso->cuerpo = 'Le escribo por su gestión.';
        $paso->save();

        $this->enviar($suscriptor->id, $paso->id);

        Mail::assertSent(ComunicadoFrioMail::class);
    }

    #[Test]
    public function el_remitente_del_correo_es_el_de_la_cuenta(): void
    {
        Mail::fake();

        [, $paso, $suscriptor] = $this->escenario(true);

        $this->enviar($suscriptor->id, $paso->id);

        Mail::assertSent(ComunicadoFrioMail::class, function (ComunicadoFrioMail $mail): bool {
            return $mail->fromAddress === 'contacto@tecnoinnsoft.com'
                && $mail->fromName === 'Equipo TIS';
        });
    }

    #[Test]
    public function el_detalle_de_la_campana_dice_cuantos_no_pueden_recibir_la_copia(): void
    {
        $rol = \App\Models\Rol::create(['nombre' => 'Admin', 'estado' => 'Activo']);
        \App\Models\Permiso::create(['rol_id' => $rol->id, 'vista' => '*']);

        $usuario = \App\Models\Usuario::create([
            'nombre' => 'Admin',
            'email' => 'admin@test.com',
            'password_hash' => bcrypt('password123'),
            'rol_id' => $rol->id,
            'estado' => 'Activo',
        ]);

        $token = $usuario->createToken('test-token')->plainTextToken;

        [, , $suscriptor] = $this->escenario(false);

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/frio/campanias/'.$suscriptor->campania_id);

        $response->assertStatus(200)
            ->assertJsonPath('data.suscriptores.sin_autoevaluacion', 1);
    }
}
