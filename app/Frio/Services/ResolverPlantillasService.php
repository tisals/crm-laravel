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
    public function resolver(FrioPaso $paso, FrioSuscriptor $suscriptor, FrioCampania $campania): array
    {
        $entidad = $suscriptor->entidad;
        $contacto = $suscriptor->contacto;
        $cuenta = $campania->cuentaCorreo;
        $dominio = $campania->dominio ?: 'tecnoinnsoft.com';

        $nombre = trim((string) ($contacto?->nombres ?? '').' '.(string) ($contacto?->apellidos ?? ''));

        $valores = [
            '{{nombre}}' => $nombre !== '' ? $nombre : (string) ($contacto?->nombres ?? ''),
            '{{email}}' => (string) ($contacto?->email_contacto ?? ''),
            '{{empresa}}' => (string) ($entidad?->nombre ?? ''),
            '{{calificacion}}' => $this->numero($suscriptor->calificacion),
            '{{semaforo}}' => (string) ($suscriptor->semaforo ?? ''),
            '{{banda}}' => (string) ($suscriptor->banda ?? ''),
            '{{diagnostico_url}}' => (string) ($entidad?->sgrst_url ?? ''),
            '{{DIAGNOSTICO_LINK}}' => (string) ($campania->diagnostico_url ?? ''),
            '{{CALENDAR_LINK}}' => (string) ($campania->agenda_url ?? ''),
            '{{AUTORIZAR_LINK}}' => $this->tokens->url($suscriptor, TokenTrackingService::TIPO_AUTORIZAR, $dominio),
            '{{UNSUBSCRIBE_LINK}}' => $this->tokens->url($suscriptor, TokenTrackingService::TIPO_BAJA, $dominio),
            '{{SENDER_NAME}}' => (string) ($cuenta?->remitente_nombre ?? ''),
            '{{SENDER_TITLE}}' => (string) ($cuenta?->remitente_titulo ?? ''),
            '{{remitente_email}}' => (string) ($cuenta?->remitente_email ?? ''),
            '{{entidad_id}}' => (string) ($entidad?->id ?? ''),
            '{{envios_total}}' => (string) ($suscriptor->envios_total + 1),
        ];

        $variante = $this->variante($paso, $suscriptor);

        $asunto = strtr($paso->asuntoPara($variante), $valores);
        $preheader = strtr((string) ($paso->preheader ?? ''), $valores);
        $cuerpo = strtr($paso->cuerpo, $valores);

        return [
            'asunto' => $asunto,
            'preheader' => $preheader,
            'cuerpo' => $cuerpo,
            'variante' => $variante,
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
}
