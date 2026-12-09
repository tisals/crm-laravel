<?php

namespace App\Frio\Services;

use App\Frio\Models\FrioSuscriptor;
use Illuminate\Support\Facades\Crypt;

/**
 * The token of the tracking links.
 *
 * The links of the sequence live on the BRAND's domain (so the email shows
 * the brand and not the CRM), and they carry a token that identifies the
 * contact and the step: the click and the open are recorded against the
 * right subscriber, which is what makes the metrics and the automatic
 * promotion of the stage possible.
 *
 * The token is signed with the APP_KEY: it cannot be forged, and it does
 * not carry any personal data (only ids).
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
     * Signs a token for a subscriber and a kind of link.
     */
    public function generar(FrioSuscriptor $suscriptor, string $tipo): string
    {
        $payload = implode('|', [
            (string) $suscriptor->id,
            (string) ($suscriptor->proximo_paso_id ?? 0),
            $tipo,
        ]);

        $cifrado = Crypt::encryptString($payload);

        return rtrim(strtr(base64_encode($cifrado), '+/', '-_'), '=');
    }

    /**
     * Verifies a token.
     *
     * @return array{suscriptor_id:int,paso_id:int,tipo:string}|null
     */
    public function verificar(string $token): ?array
    {
        $codificado = strtr($token, '-_', '+/');
        $padding = strlen($codificado) % 4;

        if ($padding > 0) {
            $codificado .= str_repeat('=', 4 - $padding);
        }

        $cifrado = base64_decode($codificado, true);

        if ($cifrado === false) {
            return null;
        }

        try {
            $payload = Crypt::decryptString($cifrado);
        } catch (\Throwable) {
            return null;
        }

        $partes = explode('|', $payload);

        if (count($partes) !== 3) {
            return null;
        }

        return [
            'suscriptor_id' => (int) $partes[0],
            'paso_id' => (int) $partes[1],
            'tipo' => $partes[2],
        ];
    }

    /**
     * The URL of a link, on the brand's domain.
     */
    public function url(FrioSuscriptor $suscriptor, string $tipo, string $dominio): string
    {
        $base = 'https://'.trim($dominio, '/');

        if ($tipo === self::TIPO_APERTURA) {
            return $base.'/o/'.$this->generar($suscriptor, $tipo).'.gif';
        }

        return $base.'/t/'.$this->generar($suscriptor, $tipo);
    }
}
