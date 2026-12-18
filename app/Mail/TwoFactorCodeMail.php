<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/**
 * El codigo de verificacion del segundo factor.
 *
 * El cuerpo es texto plano (el view se renderiza como texto: el codigo se
 * lee de un vistazo y se puede copiar).
 */
class TwoFactorCodeMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $codigo,
        public string $nombre = '',
    ) {}

    public function build(): self
    {
        return $this->subject('Tu codigo de verificacion')
            ->text('mail.two-factor-code', [
                'codigo' => $this->codigo,
                'nombre' => trim($this->nombre),
            ]);
    }
}
