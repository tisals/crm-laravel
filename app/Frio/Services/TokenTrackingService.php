<?php

namespace App\Frio\Services;

use App\Frio\Models\FrioSuscriptor;
use App\Frio\Models\FrioToken;
use Illuminate\Support\Str;

/**
 * The token of the tracking links.
 *
 * The links of the sequence live on the BRAND's domain (so the email shows
 * the brand and not the CRM), and they carry a token that identifies the
 * contact and the step: the click and the open are recorded against the
 * right subscriber, which is what makes the metrics and the automatic
 * promotion of the stage possible.
 *
 * The token is opaque and random, and it is stored: it says nothing about
 * the contact (it used to be the encrypted payload, which made a 400
 * character link that the recipient read as the text of the link), and it
 * cannot be guessed.
 */
class TokenTrackingService
{
    /**
     * The kinds of link: the click, the open (the pixel) and the two that
     * the law needs (the permission and the unsubscribe).
     */
    public const TIPO_CLIC = 'clic';
    public const TIPO_APERTURA = 'apertura';
    public const TIPO_AUTORIZAR = 'autorizar';
    public const TIPO_BAJA = 'baja';

    /**
     * The bulletin: the click on the link of the last cold email.
     *
     * It is the CONSENT to receive the bulletin. The footer of every
     * message says it: "...y, si usted lo autoriza, comunicaciones sobre
     * el diagnostico digital". Nobody is added to the list without having
     * clicked.
     */
    public const TIPO_BOLETIN = 'boletin';

    /**
     * The token of a subscriber and a kind of link.
     *
     * It is created once and reused: the same message rendered twice (the
     * preview, a retry of the job) gives the same link, and the row count
     * stays bounded by (subscriber, kind, step).
     */
    public function generar(FrioSuscriptor $suscriptor, string $tipo): string
    {
        $registro = FrioToken::firstOrCreate(
            [
                'suscriptor_id' => $suscriptor->id,
                'tipo' => $tipo,
                'paso_id' => $suscriptor->proximo_paso_id,
            ],
            [
                'token' => Str::random(24),
            ],
        );

        return $registro->token;
    }

    /**
     * Resolves a token.
     *
     * @return array{suscriptor_id:int,paso_id:int,tipo:string}|null
     */
    public function verificar(string $token): ?array
    {
        $registro = FrioToken::where('token', $token)->first();

        if ($registro === null) {
            return null;
        }

        return [
            'suscriptor_id' => (int) $registro->suscriptor_id,
            'paso_id' => (int) ($registro->paso_id ?? 0),
            'tipo' => (string) $registro->tipo,
        ];
    }

    /**
     * The URL of a link, on the brand's domain.
     */
    public function url(FrioSuscriptor $suscriptor, string $tipo, string $dominio): string
    {
        $base = $this->basePublica($dominio);

        if ($base === null) {
            // Sin URL publica configurada: la ruta vieja, la del sitio de
            // la marca. Es la que el sitio no tiene, asi que estos links
            // dan 404 y no se registra ni una apertura ni una baja.
            $base = 'https://'.trim($dominio, '/');

            if ($tipo === self::TIPO_APERTURA) {
                return $base.'/o/'.$this->generar($suscriptor, $tipo).'.gif';
            }

            return $base.'/t/'.$this->generar($suscriptor, $tipo);
        }

        if ($tipo === self::TIPO_APERTURA) {
            return $base.'/'.$this->generar($suscriptor, $tipo).'.gif';
        }

        return $base.'/'.$this->generar($suscriptor, $tipo);
    }

    /**
     * The public URL of the tracking endpoint, or null when there is none.
     *
     * The links of the emails have to point to an endpoint that is REALLY
     * reachable from the internet: the site of the brand does not have the
     * tracking route, so those links answered 404 and the campaign measured
     * nothing.
     */
    private function basePublica(string $dominio): ?string
    {
        $configurada = trim((string) (config('frio.tracking_base') ?: ''));

        if ($configurada === '') {
            return null;
        }

        return rtrim($configurada, '/');
    }
}
