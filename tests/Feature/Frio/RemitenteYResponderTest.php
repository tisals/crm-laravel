<?php

namespace Tests\Feature\Frio;

use App\Frio\Models\FrioCuentaCorreo;
use App\Frio\Services\MensajeDeFalloSmtp;
use App\Mail\ComunicadoFrioMail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Mailer;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The sender, the mailbox and the answer.
 *
 * The strategy of the campaigns: `contacto@` is read by a person and the
 * mailboxes `contacto1..9` send on their own. But the provider only lets
 * a mailbox send as its OWN address (or as an alias configured in its
 * panel): asking it to send as `contacto@` is refused with "553 Sender
 * address rejected: not owned by user", and the screen was showing just
 * "Request failed with status code 422".
 *
 * So the message leaves as the mailbox (the address the provider accepts)
 * and the `Reply-To` carries the manual mailbox (the answer lands where a
 * person reads it).
 */
class RemitenteYResponderTest extends TestCase
{
    use RefreshDatabase;

    private function buzon(string $nombre, string $usuario, int $rotacion = 0): FrioCuentaCorreo
    {
        $cuenta = FrioCuentaCorreo::create([
            'nombre' => $nombre,
            'host' => 'smtp.hostinger.com',
            'puerto' => 465,
            'usuario' => $usuario,
            'remitente_email' => $usuario,
            'remitente_nombre' => 'Tecnoinnsoft',
            'reply_to' => 'contacto@tecnoinnsoft.com',
            'activa' => true,
            'tope_diario' => 100,
            'envios_por_hora' => 12,
            'rotacion' => $rotacion,
            'jornada_inicio' => 7,
            'jornada_inicio_min' => 30,
            'jornada_fin' => 16,
        ]);

        $cuenta->clave = 'la-clave';
        $cuenta->save();

        return $cuenta;
    }

    #[Test]
    public function cada_buzon_tiene_su_propio_mailer(): void
    {
        $uno = $this->buzon('buzon uno', 'contacto1@tecnoinnsoft.com', 0);
        $dos = $this->buzon('buzon dos', 'contacto2@tecnoinnsoft.com', 1);

        // The transport of SMTP keeps the connection open with the
        // credentials it authenticated with: a shared mailer would send
        // the second mailbox through the session of the first one.
        $this->assertNotSame($uno->nombreMailer(), $dos->nombreMailer());
        $this->assertStringStartsWith('frio_'.$uno->id.'_', $uno->nombreMailer());
        $this->assertStringStartsWith('frio_'.$dos->id.'_', $dos->nombreMailer());

        // And they are two DIFFERENT transports, not only two names.
        $uno->configurarMailer();
        $dos->configurarMailer();

        $this->assertNotSame(
            Mail::mailer($uno->nombreMailer()),
            Mail::mailer($dos->nombreMailer()),
            'Los dos buzones no pueden compartir el transport: el SMTP mantiene la sesion abierta.',
        );
    }

    #[Test]
    public function el_mailer_cambia_cuando_cambia_cualquier_credencial(): void
    {
        $cuenta = $this->buzon('buzon uno', 'contacto1@tecnoinnsoft.com');

        $antes = $cuenta->nombreMailer();

        // The worker is a long running process and caches the mailer by
        // name: if any of the credentials changes, the name has to change
        // with it or the transport would keep sending with the old ones.
        $cuenta->clave = 'otra-clave';
        $cuenta->save();
        $this->assertNotSame($antes, $cuenta->fresh()->nombreMailer(), 'La clave cambia el nombre.');

        $cuenta = $cuenta->fresh();
        $antes = $cuenta->nombreMailer();
        $cuenta->host = 'smtp.otro-servidor.com';
        $cuenta->save();
        $this->assertNotSame($antes, $cuenta->fresh()->nombreMailer(), 'El host cambia el nombre.');

        $cuenta = $cuenta->fresh();
        $antes = $cuenta->nombreMailer();
        $cuenta->usuario = 'otro@tecnoinnsoft.com';
        $cuenta->save();
        $this->assertNotSame($antes, $cuenta->fresh()->nombreMailer(), 'El usuario cambia el nombre.');

        $cuenta = $cuenta->fresh();
        $antes = $cuenta->nombreMailer();
        $cuenta->puerto = 587;
        $cuenta->save();
        $this->assertNotSame($antes, $cuenta->fresh()->nombreMailer(), 'El puerto cambia el nombre.');
    }

    #[Test]
    public function el_correo_lleva_el_buzon_manual_como_responder_a(): void
    {
        $mailable = (new ComunicadoFrioMail(
            'El asunto',
            'El cuerpo',
            'sst@acero.com',
            'contacto1@tecnoinnsoft.com',
            'Tecnoinnsoft',
            null,
            'contacto@tecnoinnsoft.com',
        ))->build();

        // The message leaves through the automatic mailbox...
        $this->assertSame('contacto1@tecnoinnsoft.com', $mailable->from[0]['address']);

        // ...and the answer lands in the manual one.
        $this->assertSame('contacto@tecnoinnsoft.com', $mailable->replyTo[0]['address']);
    }

    #[Test]
    public function el_responder_a_llega_en_la_cabecera_del_correo(): void
    {
        // The header of the Mailable is not enough: what matters is that
        // it travels on the wire (the vendor applies it when it builds
        // the message).
        $transport = new ArrayTransport();
        $mailer = new Mailer('array', app('view'), $transport);

        $mailer->send(new ComunicadoFrioMail(
            'El asunto',
            'El cuerpo',
            'sst@acero.com',
            'contacto1@tecnoinnsoft.com',
            'Tecnoinnsoft',
            null,
            'contacto@tecnoinnsoft.com',
        ));

        $enviados = $transport->messages();

        $this->assertCount(1, $enviados);

        $cabecera = $enviados->first()->getOriginalMessage()->getHeaders()->get('Reply-To');

        $this->assertNotNull($cabecera, 'El correo tiene que llevar la cabecera Reply-To.');

        $direcciones = $cabecera->getAddresses();

        $this->assertNotEmpty($direcciones);
        $this->assertSame('contacto@tecnoinnsoft.com', $direcciones[0]->getAddress());
    }

    #[Test]
    public function el_error_del_proveedor_dice_que_hacer(): void
    {
        $cuenta = $this->buzon('buzon uno', 'contacto1@tecnoinnsoft.com');

        // The sender is another mailbox: the provider refuses it.
        $cuenta->remitente_email = 'contacto@tecnoinnsoft.com';

        $mensaje = app(MensajeDeFalloSmtp::class)->para(
            $cuenta,
            new \RuntimeException('553 5.7.1 <contacto@tecnoinnsoft.com>: Sender address rejected: not owned by user contacto1@tecnoinnsoft.com'),
        );

        // The message has to say WHAT failed and WHAT to do, not repeat
        // the code of the provider.
        $this->assertStringContainsString('no pertenece al buzón', $mensaje);
        $this->assertStringContainsString('contacto1@tecnoinnsoft.com', $mensaje);
        $this->assertStringContainsString('Responder a', $mensaje);
        $this->assertStringNotContainsString('553', $mensaje);
    }

    #[Test]
    public function el_error_de_clave_dice_que_es_la_app_password(): void
    {
        $cuenta = $this->buzon('buzon uno', 'contacto1@tecnoinnsoft.com');

        // The provider writes it in lower case.
        $mensaje = app(MensajeDeFalloSmtp::class)->para(
            $cuenta,
            new \RuntimeException('535 5.7.8 Error: authentication failed'),
        );

        $this->assertStringContainsString('app password', $mensaje);
    }

    #[Test]
    public function un_error_que_solo_mentiona_el_535_no_se_reporta_como_clave(): void
    {
        $cuenta = $this->buzon('buzon uno', 'contacto1@tecnoinnsoft.com');

        // A loose match on "535" reported a wrong cause (a timeout of
        // 535 ms, a base64): the code has to match WHOLE.
        $mensaje = app(MensajeDeFalloSmtp::class)->para(
            $cuenta,
            new \RuntimeException('Connection timed out after 535 ms'),
        );

        $this->assertStringNotContainsString('app password', $mensaje);
        $this->assertStringContainsString('No se pudo conectar', $mensaje);
    }
}
