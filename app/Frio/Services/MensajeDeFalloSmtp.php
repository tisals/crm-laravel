<?php

namespace App\Frio\Services;

use App\Frio\Models\FrioCuentaCorreo;

/**
 * Turns the failure of the provider into something a person can act on.
 *
 * The raw message says what happened but not what to do ("553 Sender
 * address rejected: not owned by user"), and the screen was showing just
 * "Request failed with status code 422". These are the failures that come
 * up again and again with the mailboxes of the provider:
 *
 *   - the sender is not the mailbox: the provider only lets a mailbox send
 *     as its own address (or as an alias configured in its panel). The way
 *     out without touching the panel is the `Reply-To`: the message leaves
 *     as the mailbox and the answer lands in the mailbox that a person
 *     reads.
 *   - the password is wrong: with this provider the SMTP password is an
 *     "app password", not the password of the webmail.
 */
class MensajeDeFalloSmtp
{
    public function para(FrioCuentaCorreo $cuenta, \Throwable $e): string
    {
        $detalle = $e->getMessage();

        if (str_contains($detalle, 'Sender address rejected')) {
            $mensaje = 'El remitente '.$cuenta->remitente_email.' no pertenece al buzón '.$cuenta->usuario
                .'. El proveedor sólo permite enviar desde la dirección del buzón (o desde un alias configurado en su panel).';

            // The advice about the Reply-To only makes sense when the
            // sender IS a different address: when it is the mailbox
            // itself, the answer already goes there.
            if ($cuenta->remitente_email !== $cuenta->usuario) {
                $mensaje .= ' Usá '.$cuenta->usuario.' como remitente, y poné '.$cuenta->remitente_email.' en "Responder a" para que las respuestas lleguen al buzón manual.';
            }

            return $mensaje;
        }

        // The provider writes it in lower case ("535 5.7.8 Error:
        // authentication failed") and the code comes FIRST. The match has
        // to be anchored: a loose "535" matched any error that mentioned
        // the number (a timeout of 535 ms, a base64) and reported a wrong
        // cause.
        if (preg_match('/^\s*535\b|5\.7\.8|authentication failed/i', $detalle) === 1) {
            return 'El proveedor rechazó la clave del buzón '.$cuenta->usuario
                .'. Revisala: en el proveedor la clave del SMTP es una "app password", no la contraseña del webmail.';
        }

        if (preg_match('/connection refused|timed out|getaddrinfo/i', $detalle) === 1) {
            return 'No se pudo conectar al servidor SMTP '.$cuenta->host.' en el puerto '.$cuenta->puerto
                .'. Revisá el host, el puerto y que el buzón tenga permitido el envío desde la app.';
        }

        return 'No se pudo enviar: '.$detalle;
    }
}
