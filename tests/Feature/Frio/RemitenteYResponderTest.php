<?php

namespace Tests\Feature\Frio;

use App\Frio\Models\FrioCuentaCorreo;
use App\Frio\Services\MensajeDeFalloSmtp;
use App\Mail\ComunicadoFrioMail;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
    }

    #[Test]
    public function el_mailer_cambia_cuando_cambia_la_clave(): void
    {
        $cuenta = $this->buzon('buzon uno', 'contacto1@tecnoinnsoft.com');

        $antes = $cuenta->nombreMailer();

        // The worker is a long running process and caches the mailer by
        // name: if the password changes, the name has to change with it or
        // the transport would keep sending with the old credentials.
        $cuenta->clave = 'otra-clave';
        $cuenta->save();

        $this->assertNotSame($antes, $cuenta->fresh()->nombreMailer());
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

        $mensaje = app(MensajeDeFalloSmtp::class)->para(
            $cuenta,
            new \RuntimeException('535 5.7.8 Authentication credentials invalid'),
        );

        $this->assertStringContainsString('app password', $mensaje);
    }
}
