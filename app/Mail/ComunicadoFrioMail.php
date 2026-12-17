<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;
use Symfony\Component\Mime\Email as Message;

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
        // Where the person leaves the list. It is NOT only a link in the
        // body: it is also the address that the MAIL CLIENT uses for its
        // native "Unsubscribe" button (the one-click, a POST).
        public ?string $urlBaja = null,
        // The address of the CTA of the step and the label of its button.
        //
        // The copy carries the ADDRESS (a `mailto:` for the first ask), but
        // the body leaves escaped: an address in the text is not a button,
        // it is a line of noise. So the button is painted here, exactly
        // where the address was.
        public ?string $ctaUrl = null,
        public ?string $ctaEtiqueta = null,
    ) {}

    public function build(): self
    {
        $html = nl2br(e($this->cuerpo));

        $html = $this->conBoton($html);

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

        // The headers of the one-click unsubscribe.
        //
        // The footer offers a link, but a person who never wants to hear
        // from us again should not have to find it: Gmail and Outlook
        // show a native button that works WITHOUT opening the message.
        // The client sends a POST to this address. Google requires it
        // from anyone who sends in volume, and it is also the honest
        // thing: leaving takes one click and the complaint never arrives.
        if ($this->urlBaja !== null && $this->urlBaja !== '') {
            $urlBaja = $this->urlBaja;

            $correo->withSymfonyMessage(function (Message $mensaje) use ($urlBaja): void {
                $mensaje->getHeaders()->addTextHeader('List-Unsubscribe', '<'.$urlBaja.'>');
                $mensaje->getHeaders()->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
            });
        }

        return $correo;
    }

    /**
     * The button of the step, painted where the address was.
     *
     * The body leaves escaped (`e()`), because the copy is DATA that comes
     * from the database: a name with a `<` in it cannot become a tag. The
     * price of that is that the `mailto:` of the first ask leaves the
     * message as plain text, and nobody clicks a line of noise.
     *
     * So the address is looked up in the escaped body and replaced by the
     * button. The address is the one the resolver put there, so the match
     * is exact.
     */
    private function conBoton(string $html): string
    {
        if ($this->ctaUrl === null || $this->ctaUrl === '') {
            return $html;
        }

        $etiqueta = trim((string) $this->ctaEtiqueta);

        if ($etiqueta === '') {
            // Without a label there is nothing to write on the button: it
            // stays a link, but a real one.
            $boton = '<a href="'.e($this->ctaUrl).'" style="color:#0B5CAB;">'.e($this->ctaUrl).'</a>';
        } else {
            $boton = '<a href="'.e($this->ctaUrl).'"'
                .' style="display:inline-block;padding:12px 24px;background-color:#0B5CAB;color:#FFFFFF;'
                .'border-radius:6px;text-decoration:none;font-family:Arial,Helvetica,sans-serif;'
                .'font-size:16px;font-weight:bold;line-height:1.2;">'
                .e($etiqueta)
                .'</a>';
        }

        return str_replace(e($this->ctaUrl), $boton, $html);
    }
}
