<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/**
 * The informative email of the cold campaigns.
 *
 * The body is the copy of the step, with the placeholders already
 * resolved. It is plain text with line breaks: the copy is written to be
 * read, not to be a template.
 */
class ComunicadoFrioMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * The recipient.
     *
     * It is NOT called `to`: the Mailable already has a `to` property
     * and PHP refuses to shadow it with a typed one.
     */
    public function __construct(
        public string $asunto,
        public string $cuerpo,
        public string $destinatario,
        public string $fromAddress,
        public string $fromName,
    ) {}

    public function build(): self
    {
        return $this->to($this->destinatario)
            ->from($this->fromAddress, $this->fromName)
            ->subject($this->asunto)
            ->html(nl2br(e($this->cuerpo)));
    }
}
