<?php

namespace Tests\Feature\Frio;

use App\Frio\Jobs\EnviarComunicadoFrioJob;
use App\Frio\Models\FrioCampania;
use App\Frio\Models\FrioCuentaCorreo;
use App\Frio\Models\FrioEvento;
use App\Frio\Models\FrioPaso;
use App\Frio\Models\FrioSuscriptor;
use App\Frio\Models\FrioToken;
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
 * The email has to have a recipient, and only a real send counts.
 *
 * The mailable was built without a "to": the engine queued the messages
 * and every one of them died at the door with "An email must have a To,
 * Cc, or Bcc header". Nothing was ever sent and nothing was ever
 * recorded, so the campaign looked armed and was not.
 *
 * The second half is the other side of the same truth: a subscriber
 * without an address is NOT a send. Recording it as one takes it out of
 * the sequence forever without it ever having received anything.
 */
class DestinatarioDelCorreoTest extends TestCase
{
    use RefreshDatabase;

    private function escenario(?string $correo): array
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
            'asunto' => 'Un caso que se repite',
            'cuerpo' => 'Le cuento un caso que se repite.',
            'estado' => 'aprobado',
        ]);

        $entidad = Entidad::create([
            'tipo_persona' => 'Juridica',
            'tipo_id' => 'NIT',
            'identificacion' => '900444555-6',
            'nombre' => 'ACERO DEL SUR S.A.S.',
            'estado' => 'Prospecto',
            'linea_negocio' => 'Tecnoinnsoft',
        ]);

        $contacto = Contacto::create([
            'entidad_id' => $entidad->id,
            'nombres' => 'Javier',
            'apellidos' => 'Rojas',
            'email_contacto' => $correo,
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
            'proximo_paso_id' => $paso->id,
        ]);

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
    public function el_correo_lleva_destinatario(): void
    {
        $mailable = (new ComunicadoFrioMail(
            'El asunto',
            'El cuerpo',
            'sst@acero.com',
            'contacto@tecnoinnsoft.com',
            'Equipo TIS',
        ))->build();

        $this->assertSame('sst@acero.com', $mailable->to[0]['address']);
        $this->assertSame('contacto@tecnoinnsoft.com', $mailable->from[0]['address']);
    }

    #[Test]
    public function el_correo_lleva_el_pixel_de_la_apertura(): void
    {
        Mail::fake();

        // Without a public tracking endpoint there is no pixel: the link
        // would point to the site of the brand, which does not have the
        // route, and the open would never be registered.
        config(['frio.tracking_base' => 'https://mercury.tecnoinnsoft.com/api/v1/frio/tracking']);

        [, $paso, $suscriptor] = $this->escenario('sst@acero.com');

        $this->enviar($suscriptor->id, $paso->id);

        Mail::assertSent(ComunicadoFrioMail::class, function (ComunicadoFrioMail $mail): bool {
            return is_string($mail->pixelUrl)
                && str_starts_with($mail->pixelUrl, 'https://mercury.tecnoinnsoft.com/api/v1/frio/tracking/')
                && str_ends_with($mail->pixelUrl, '.gif');
        });

        // The token of the pixel exists, so the open can be registered.
        $this->assertSame(1, FrioToken::where('suscriptor_id', $suscriptor->id)
            ->where('tipo', 'apertura')->count());
    }

    #[Test]
    public function el_pixel_aparece_en_el_html_del_correo(): void
    {
        $pixel = 'https://mercury.tecnoinnsoft.com/api/v1/frio/tracking/abc123.gif';

        $html = (new ComunicadoFrioMail(
            'El asunto',
            'El cuerpo',
            'sst@acero.com',
            'contacto@tecnoinnsoft.com',
            'Equipo TIS',
            $pixel,
        ))->render();

        $this->assertStringContainsString('<img src="'.$pixel.'"', $html);
    }

    #[Test]
    public function un_correo_sin_endpoint_de_tracking_no_lleva_pixel(): void
    {
        Mail::fake();

        config(['frio.tracking_base' => '']);

        [, $paso, $suscriptor] = $this->escenario('sst@acero.com');

        $this->enviar($suscriptor->id, $paso->id);

        Mail::assertSent(ComunicadoFrioMail::class, function (ComunicadoFrioMail $mail): bool {
            return $mail->pixelUrl === null;
        });
    }

    #[Test]
    public function el_motor_manda_a_la_direccion_del_contacto(): void
    {
        Mail::fake();

        [, $paso, $suscriptor] = $this->escenario('sst@acero.com');

        $this->enviar($suscriptor->id, $paso->id);

        Mail::assertSent(ComunicadoFrioMail::class, function (ComunicadoFrioMail $mail): bool {
            return $mail->destinatario === 'sst@acero.com';
        });
    }

    #[Test]
    public function un_contacto_sin_correo_no_es_un_envio(): void
    {
        Mail::fake();

        [, $paso, $suscriptor] = $this->escenario(null);

        $this->enviar($suscriptor->id, $paso->id);

        Mail::assertNothingSent();

        // It was NOT recorded as a send.
        $this->assertSame(0, FrioEvento::where('suscriptor_id', $suscriptor->id)
            ->where('evento', FrioEvento::CORREO_ENVIADO)->count());

        // And it did not advance: the subscriber stays where it was, so
        // it can be fixed and picked up again.
        $suscriptor->refresh();
        $this->assertSame(0, (int) $suscriptor->envios_total);
        $this->assertSame($paso->id, $suscriptor->proximo_paso_id);
    }

    #[Test]
    public function el_mismo_paso_no_se_manda_dos_veces(): void
    {
        Mail::fake();

        [, $paso, $suscriptor] = $this->escenario('sst@acero.com');

        // The first job goes through and advances the step.
        $this->enviar($suscriptor->id, $paso->id);

        Mail::assertSent(ComunicadoFrioMail::class, 1);

        // The engine enqueues every minute and the event of the first
        // job may not exist yet: the same job can be queued twice. The
        // second one finds the step already behind and sends nothing.
        $this->enviar($suscriptor->id, $paso->id);

        Mail::assertSent(ComunicadoFrioMail::class, 1);

        $suscriptor->refresh();
        $this->assertSame(1, (int) $suscriptor->envios_total);
    }
}
