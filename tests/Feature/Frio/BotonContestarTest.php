<?php

namespace Tests\Feature\Frio;

use App\Frio\Jobs\EnviarComunicadoFrioJob;
use App\Frio\Models\FrioCampania;
use App\Frio\Models\FrioCuentaCorreo;
use App\Frio\Models\FrioPaso;
use App\Frio\Models\FrioSuscriptor;
use App\Frio\Services\PlanificadorEnviosService;
use App\Frio\Services\ResolverPlantillasService;
use App\Mail\ComunicadoFrioMail;
use App\Models\Entidad;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Mailer;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use Modules\CRM\Models\Contacto;
use Tests\TestCase;

/**
 * The button of the first ask.
 *
 * The campaign asks for ONE WORD and the answer has to come back by mail.
 * The copy carries the ADDRESS of that mail (a `mailto:`), but the body of
 * the message is escaped on the way out (it is data, not a template): a
 * bare address in the text is not a button, it is a line of noise that
 * nobody clicks.
 *
 * So the button is painted by the mailable, exactly where the address
 * was, with the label the step declares.
 */
class BotonContestarTest extends TestCase
{
    use RefreshDatabase;

    private const MAILTO = 'mailto:contacto@tecnoinnsoft.com?subject=Contestar%3A%20Captar%2C%20Contestar%2C%20Seguimiento%20o%20Presupuestos';

    #[Test]
    public function el_cta_se_pinta_como_boton(): void
    {
        $html = $this->html([
            'cuerpo' => 'Responda con una sola palabra: '.self::MAILTO,
            'ctaUrl' => self::MAILTO,
            'ctaEtiqueta' => 'Contestar con una palabra',
        ]);

        $this->assertStringContainsString(
            '<a href="'.self::MAILTO.'"',
            $html,
            'El CTA tiene que ser un enlace de verdad.',
        );

        $this->assertStringContainsString(
            '>Contestar con una palabra</a>',
            $html,
            'El boton tiene que decir lo que hace.',
        );

        $this->assertStringNotContainsString(
            'palabra: '.self::MAILTO,
            $html,
            'La direccion pelada no puede quedar en el texto: eso es lo que se vio salir.',
        );
    }

    #[Test]
    public function sin_etiqueta_el_cta_queda_como_enlace(): void
    {
        $html = $this->html([
            'cuerpo' => 'Responda: '.self::MAILTO,
            'ctaUrl' => self::MAILTO,
            'ctaEtiqueta' => null,
        ]);

        $this->assertStringContainsString('<a href="'.self::MAILTO.'"', $html);
        $this->assertStringNotContainsString('Responda: '.self::MAILTO, $html);
    }

    #[Test]
    public function el_cuerpo_sigue_escapado(): void
    {
        $html = $this->html([
            'cuerpo' => 'Hola <script>alert(1)</script> '.self::MAILTO,
            'ctaUrl' => self::MAILTO,
            'ctaEtiqueta' => 'Contestar',
        ]);

        $this->assertStringNotContainsString('<script>', $html, 'El cuerpo es dato, no plantilla.');
        $this->assertStringContainsString('&lt;script&gt;', $html);
    }

    #[Test]
    public function una_direccion_con_comillas_no_rompe_el_enlace(): void
    {
        $malicioso = 'mailto:x@y.com?subject=a" onmouseover="alert(1)';

        $html = $this->html([
            'cuerpo' => 'Responda: '.$malicioso,
            'ctaUrl' => $malicioso,
            'ctaEtiqueta' => 'Contestar',
        ]);

        $this->assertStringNotContainsString('onmouseover="alert(1)"', $html, 'No puede romper el atributo.');
        $this->assertStringContainsString('&quot;', $html);
    }

    #[Test]
    public function el_correo_real_lleva_el_cta_con_su_etiqueta(): void
    {
        Mail::fake();

        [, , $suscriptor] = $this->escenario();

        (new EnviarComunicadoFrioJob($suscriptor->id, $suscriptor->paso_actual_id))->handle(
            app(ResolverPlantillasService::class),
            app(PlanificadorEnviosService::class),
        );

        Mail::assertSent(ComunicadoFrioMail::class, function (ComunicadoFrioMail $mail): bool {
            return $mail->ctaUrl === self::MAILTO
                && $mail->ctaEtiqueta === 'Contestar con una palabra';
        });
    }

    /**
     * The html that actually goes out.
     *
     * @param  array{cuerpo:string,ctaUrl:?string,ctaEtiqueta:?string}  $datos
     */
    private function html(array $datos): string
    {
        $transport = new ArrayTransport();
        $mailer = new Mailer('array', app('view'), $transport);

        $mailer->send(new ComunicadoFrioMail(
            'El asunto',
            $datos['cuerpo'],
            'sst@acero.com',
            'contacto1@tecnoinnsoft.com',
            'Tecnoinnsoft',
            null,
            'contacto@tecnoinnsoft.com',
            null,
            $datos['ctaUrl'],
            $datos['ctaEtiqueta'],
        ));

        $mensaje = $transport->messages()->first()->getOriginalMessage();

        return (string) ($mensaje->getHtmlBody() ?? $mensaje->getBody());
    }

    private function escenario(): array
    {
        $campania = FrioCampania::create([
            'nombre' => 'TIS',
            'codigo' => 'TIS-BOTON',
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
            'asunto' => 'Una palabra y le digo si le conviene',
            'cuerpo' => 'Responda con una sola palabra: {{CONTESTAR_LINK}}',
            'cta_url' => '{{CONTESTAR_LINK}}',
            'cta_etiqueta' => 'Contestar con una palabra',
            'estado' => 'aprobado',
        ]);

        $entidad = Entidad::create([
            'tipo_persona' => 'Juridica',
            'tipo_id' => 'NIT',
            'identificacion' => '900333444-5',
            'nombre' => 'ACERO S.A.S.',
            'estado' => 'Prospecto',
            'linea_negocio' => 'Tecnoinnsoft',
        ]);

        $contacto = Contacto::create([
            'entidad_id' => $entidad->id,
            'nombres' => 'Ana',
            'apellidos' => 'Restrepo',
            'email_contacto' => 'sst@acero.com',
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
            'paso_actual_id' => $paso->id,
            'proximo_paso_id' => $paso->id,
        ]);

        $cuenta = FrioCuentaCorreo::create([
            'nombre' => 'contacto',
            'host' => 'smtp.hostinger.com',
            'puerto' => 465,
            'usuario' => 'contacto1@tecnoinnsoft.com',
            'remitente_email' => 'contacto1@tecnoinnsoft.com',
            'remitente_nombre' => 'Equipo TIS',
            'reply_to' => 'contacto@tecnoinnsoft.com',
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
}
