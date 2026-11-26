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

        return [
            'asunto' => strtr($paso->asuntoPara($variante), $valores),
            'preheader' => strtr((string) ($paso->preheader ?? ''), $valores),
            'cuerpo' => strtr($paso->cuerpo, $valores),
            'variante' => $variante,
        ];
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
