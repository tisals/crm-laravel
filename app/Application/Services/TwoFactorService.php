<?php

namespace App\Application\Services;

use App\Application\Exceptions\TwoFactorRequired;
use App\Mail\TwoFactorCodeMail;
use App\Models\Usuario;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;

/**
 * El segundo factor por correo.
 *
 * El codigo son 6 digitos, vive 5 minutos y se usa una sola vez. Se guarda
 * HASHED: el cache no es un lugar para dejar un codigo en claro.
 */
final class TwoFactorService
{
    /** Segundos de validez del codigo. */
    public const TTL = 300;

    public const PREFIJO = 'auth:2fa:';

    /** Contador de envios (para no spamear el correo). */
    public const ENVIO_PREFIJO = 'auth:2fa_envio:';

    public const MAX_ENVIOS = 10;

    public const VENTANA_ENVIO = 3600;

    /** A donde llega el codigo: el que el usuario tiene configurado o su correo. */
    public static function destino(Usuario $usuario): string
    {
        $destino = trim((string) ($usuario->two_factor_email ?? ''));

        return $destino !== '' ? $destino : (string) $usuario->email;
    }

    /**
     * Genera el codigo, lo guarda y lo manda por correo.
     *
     * @throws TwoFactorRequired si ya se mandaron demasiados codigos.
     */
    public static function pedir(Usuario $usuario): void
    {
        $llaveEnvios = self::ENVIO_PREFIJO.$usuario->id;
        $envios = (int) Cache::get($llaveEnvios, 0);
        if ($envios >= self::MAX_ENVIOS) {
            // No es un desafio: no se mando ningun codigo. El cliente tiene
            // que avisar "espera un rato", no pedir un codigo que no existe.
            throw new TwoFactorRequired(
                'Demasiados envios de codigo. Intenta en unos minutos.',
                'two_factor_rate_limited',
            );
        }

        $codigo = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        Cache::put(self::PREFIJO.$usuario->id, hash('sha256', $codigo), self::TTL);
        Cache::put($llaveEnvios, $envios + 1, self::VENTANA_ENVIO);

        Mail::to(self::destino($usuario))->send(
            new TwoFactorCodeMail($codigo, (string) $usuario->nombre),
        );
    }

    /** El codigo es valido (y de un solo uso). */
    public static function verificar(Usuario $usuario, ?string $codigo): bool
    {
        $codigo = trim((string) $codigo);
        if ($codigo === '') {
            return false;
        }

        $llave = self::PREFIJO.$usuario->id;
        $guardado = Cache::get($llave);
        if (! is_string($guardado) || ! hash_equals($guardado, hash('sha256', $codigo))) {
            return false;
        }

        Cache::forget($llave);

        return true;
    }
}
