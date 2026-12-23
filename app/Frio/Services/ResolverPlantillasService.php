<?php

namespace App\Frio\Services;

use App\Frio\Models\FrioCampania;
use App\Frio\Models\FrioPaso;
use App\Frio\Models\FrioSuscriptor;

/**
 * Resolves the placeholders of the copy with the data of the contact.
 *
 * The copy is data (it is edited from the review screen), so the values it
 * needs come from the subscriber: the name of the person, the company, its
 * autoevaluation (the number the SG-SST gave it) and the links with the
 * tracking token.
 */
class ResolverPlantillasService
{
    public function __construct(
        private readonly TokenTrackingService $tokens,
    ) {}

    /**
     * @return array{asunto:string,preheader:string,cuerpo:string,variante:string}
     */
    public function resolver(FrioPaso $paso, FrioSuscriptor $suscriptor, FrioCampania $campania, ?int $enviosPrevios = null): array
    {
        $entidad = $suscriptor->entidad;
        $contacto = $suscriptor->contacto;
        $cuenta = $campania->cuentaCorreo;
        $dominio = $campania->dominio ?: 'tecnoinnsoft.com';

        $nombre = trim((string) ($contacto?->nombres ?? '').' '.(string) ($contacto?->apellidos ?? ''));

        // The copy says "le escribí 5 veces": at send time it is what the
        // subscriber has received. The preview of step 5 has to show the
        // number of the step and not the 1 of a subscriber nobody has
        // written to yet, or the reviewer reads a copy that is not the one
        // that will go out.
        $enviados = $enviosPrevios ?? (int) $suscriptor->envios_total;

        // The address of the answer: the copy carries it and the mailable
        // paints the button with it.
        $mailto = $this->mailtoDeRespuesta($cuenta);

        $valores = [
            '{{nombre}}' => $this->nombreDelDestinatario($contacto, $entidad),
            '{{email}}' => (string) ($contacto?->email_contacto ?? ''),
            '{{empresa}}' => (string) ($entidad?->nombre ?? ''),
            '{{calificacion}}' => $this->numero($suscriptor->calificacion),
            '{{semaforo}}' => (string) ($suscriptor->semaforo ?? ''),
            '{{banda}}' => (string) ($suscriptor->banda ?? ''),
            '{{diagnostico_url}}' => (string) ($entidad?->sgrst_url ?? ''),
            '{{DIAGNOSTICO_LINK}}' => (string) ($campania->diagnostico_url ?? ''),
            // The FIRST ask of the campaign is ONE WORD: the button opens the
            // mail client with the subject ready and the answer lands in the
            // manual mailbox (the "Responder a" of the message). It is not a
            // link the site can measure: the word is what the owner reads
            // and places as a label.
            '{{CONTESTAR_LINK}}' => $mailto,
            '{{CALENDAR_LINK}}' => (string) ($campania->agenda_url ?? ''),
            '{{AUTORIZAR_LINK}}' => $this->tokens->url($suscriptor, TokenTrackingService::TIPO_AUTORIZAR, $dominio),
            '{{BOLETIN_LINK}}' => $this->tokens->url($suscriptor, TokenTrackingService::TIPO_BOLETIN, $dominio),
            '{{BOLETIN_URL}}' => (string) ($campania->boletin_url ?? ''),
            '{{UNSUBSCRIBE_LINK}}' => $this->tokens->url($suscriptor, TokenTrackingService::TIPO_BAJA, $dominio),
            '{{SENDER_NAME}}' => (string) ($cuenta?->remitente_nombre ?? ''),
            '{{SENDER_TITLE}}' => (string) ($cuenta?->remitente_titulo ?? ''),
            '{{remitente_email}}' => (string) ($cuenta?->remitente_email ?? ''),
            '{{entidad_id}}' => (string) ($entidad?->id ?? ''),
            '{{envios_total}}' => (string) ($enviados + 1),
            '{{envios_texto}}' => $this->veces($enviados + 1),
        ];

        $variante = $this->variante($paso, $suscriptor);

        $asunto = strtr($paso->asuntoPara($variante), $valores);
        $preheader = strtr((string) ($paso->preheader ?? ''), $valores);
        $cuerpo = strtr($paso->cuerpo, $valores);

        return [
            'asunto' => $asunto,
            // Every variant, resolved: the reviewer approves the copy of the
            // WHOLE step, and a part of the audience gets the B subject.
            'asuntos' => [
                'a' => strtr($paso->asuntoPara('a'), $valores),
                'b' => strtr($paso->asuntoPara('b'), $valores),
                'c' => strtr($paso->asuntoPara('c'), $valores),
            ],
            'preheader' => $preheader,
            'cuerpo' => $cuerpo,
            'variante' => $variante,
            // The CTA of the step: the address it points to and the label
            // of the button. The mailable paints the button where the copy
            // put the address (the body leaves escaped, so a `mailto:` in
            // the text is not a button).
            'cta_url' => $mailto,
            'cta_etiqueta' => (string) ($paso->cta_etiqueta ?? ''),
            // The placeholders that the copy needs and the subscriber does
            // NOT have (its qualification, for example). A message with a
            // hole in it does not go out: "su autoevaluacion dio " says
            // more about the sender than about the recipient.
            'placeholders_vacios' => $this->placeholdersVacios($paso, $valores),
        ];
    }

    /**
     * The placeholders that the copy uses and that resolve to nothing.
     *
     * Only the ones the copy actually uses count: a step that does not
     * mention the qualification does not need it.
     *
     * @param  array<string, string>  $valores
     * @return array<int, string>
     */
    private function placeholdersVacios(FrioPaso $paso, array $valores): array
    {
        $texto = $paso->asuntoPara('a').' '.$paso->asunto_b.' '.$paso->asunto_c
            .' '.$paso->preheader.' '.$paso->cuerpo;

        $vacios = [];

        foreach (array_keys($valores) as $placeholder) {
            if (! str_contains($texto, $placeholder)) {
                continue;
            }

            if (trim($valores[$placeholder]) === '') {
                $vacios[] = $placeholder;
            }
        }

        return $vacios;
    }

    /**
     * The subject variant.
     *
     * The BAND decides it, not the luck: the critical companies get the
     * urgent subject and the rest the other one.
     */
    private function variante(FrioPaso $paso, FrioSuscriptor $suscriptor): string
    {
        if ($paso->tipo !== 'comercial') {
            return 'a';
        }

        return $suscriptor->banda === 'critico' ? 'a' : 'b';
    }

    /**
     * The number of the autoevaluation, with the Colombian format (47,5).
     */
    private function numero(mixed $valor): string
    {
        if ($valor === null || $valor === '') {
            return '';
        }

        return number_format((float) $valor, 1, ',', '.');
    }

    /**
     * The name as it is written in a letter, not as the registry stores it.
     *
     * The public registries come in capitals ("NATALIA  URIBE CUARTAS") and a
     * cold email that shouts the name of the recipient reads like a database
     * dump instead of a letter.
     *
     * "N/A" is what the register writes when there is no second name and
     * "Sin nombre" is what the importer writes when there is no name at all:
     * neither is a name, so the value comes back empty and the guard does not
     * let the message out ("Cordial saludo, N/A:" says more about the sender
     * than about the recipient).
     */
    private function titulo(string $nombre): string
    {
        $nombre = trim((string) preg_replace('/\s+/u', ' ', $nombre));
        $nombre = trim((string) preg_replace('/\bN\/A\b/iu', ' ', $nombre));
        $nombre = trim((string) preg_replace('/\s+/u', ' ', $nombre));

        if ($nombre === '' || mb_strtoupper($nombre) === 'SIN NOMBRE') {
            return '';
        }

        // The corporate suffix stays in caps: "Construcciones Elv SAS", not
        // "Construcciones Elv Sas". The names come from the public register
        // and the salutation (and the legal notice) read them out loud.
        $sufijos = ['S.A.S', 'S.A', 'SAS', 'SA', 'LTDA', 'E.U', 'CIA', 'S.R.L', 'INC', 'LLC', 'SPA'];
        $palabras = preg_split('/\s+/u', $nombre) ?: [];

        $titulo = implode(' ', array_map(function (string $palabra) use ($sufijos): string {
            $limpia = trim($palabra, ".,");

            foreach ($sufijos as $sufijo) {
                if (mb_strtoupper($limpia) === mb_strtoupper($sufijo)) {
                    // The punctuation of the name is kept: "S.A.S." stays
                    // "S.A.S.".
                    return mb_strtoupper($sufijo).substr($palabra, strlen($limpia));
                }
            }

            return mb_convert_case($palabra, MB_CASE_TITLE, 'UTF-8');
        }, $palabras));

        return trim($titulo);
    }

    /**
     * The name the copy addresses.
     *
     * The name of the contact, and when the contact has none — the importer
     * writes "Sin nombre" — the name of the COMPANY: the mailbox IS the
     * company's, and the legal notice ("este mensaje se envía a {{nombre}}")
     * has to say who receives it. Without a name the copy has a hole and the
     * message does not go out at all: on 2026-12-09 that left one lead of
     * the campaign of TIS-200 without its email of the day (and it is not
     * only one: 15 contacts of the platform have no name).
     *
     * @param  \App\Models\Contacto|null  $contacto
     * @param  \App\Models\Entidad|null  $entidad
     */
    private function nombreDelDestinatario($contacto, $entidad): string
    {
        $nombre = trim((string) ($contacto?->nombres ?? '').' '.(string) ($contacto?->apellidos ?? ''));

        $titulo = $this->titulo($nombre !== '' ? $nombre : (string) ($contacto?->nombres ?? ''));

        if ($titulo !== '') {
            return $titulo;
        }

        return $this->titulo((string) ($entidad?->nombre ?? ''));
    }

    /**
     * "una vez" / "5 veces": the copy counts how many times it has written.
     *
     * The copy cannot do it by itself: a placeholder is a plain substitution
     * and "le escribió 1 veces" is what comes out of it.
     */
    private function veces(int $cantidad): string
    {
        return $cantidad === 1 ? 'una vez' : $cantidad.' veces';
    }

    /**
     * The mailto of the FIRST ask: the campaign asks for ONE WORD and the
     * button opens the mail client with the subject ready.
     *
     * The address is the "Responder a" of the message (the manual mailbox):
     * the answer has to arrive where a person reads it, because a word is
     * not something a link can measure. The subject says what to write
     * after it, so the person does not have to remember the instruction.
     */
    private function mailtoDeRespuesta($cuenta): string
    {
        $destino = (string) ($cuenta?->reply_to ?: $cuenta?->remitente_email ?: '');

        if ($destino === '') {
            return '';
        }

        $asunto = 'Contestar: Captar, Contestar, Seguimiento o Presupuestos';

        return 'mailto:'.$destino.'?subject='.rawurlencode($asunto);
    }
}
