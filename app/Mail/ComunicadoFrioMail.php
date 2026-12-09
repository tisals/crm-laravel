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
        public ?string $pixelUrl = null,
        // Where the answer goes. The provider only lets a mailbox send as
        // its own address, but the `Reply-To` header is not validated: the
        // message can leave as `contacto1@` and the answer land in
        // `contacto@`, which a person reads.
        //
        // It is NOT called `replyTo`: the Mailable already has that
        // property (an array of addresses) and PHP refuses to shadow it.
        public ?string $responderA = null,
    ) {}

    public function build(): self
    {
        $html = nl2br(e($this->cuerpo));

        // The pixel of the open. Without it the campaign cannot know that
        // the message was even read: the copy carries the click, the
        // permission and the unsubscribe, but nothing that the client
        // fetches by itself. It is 1x1 and invisible.
        if ($this->pixelUrl !== null && $this->pixelUrl !== '') {
            $html .= '<img src="'.e($this->pixelUrl).'" width="1" height="1" alt="" style="display:block;border:0">';
        }

        $correo = $this->to($this->destinatario)
            ->from($this->fromAddress, $this->fromName)
            ->subject($this->asunto)
            ->html($html);

        if ($this->responderA !== null && $this->responderA !== '') {
            $correo->replyTo($this->responderA);
        }

        return $correo;
    }
}
