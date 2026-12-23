<?php

namespace App\Application\Services;

/**
 * El digito de verificacion del NIT (DIAN).
 *
 * Un NIT de sociedad tiene 9 digitos y un digito de verificacion: el
 * numero completo es el de 10. El registro publico publica las dos
 * formas, y una app que compara por NIT solo funciona si las dos partes
 * usan la MISMA.
 *
 * El algoritmo (pesos 3, 7, 13, 17, 19, 23, 29, 37, 41 de derecha a
 * izquierda):
 *
 *   suma    = sumatoria de digito * peso
 *   dv      = 11 - (suma % 11)
 *   si dv >= 10 -> 0
 *
 * Ojo: el MCP (mcp_server/src/empresas_colombia/rues_dump.py) mapeaba
 * el resto 11 a "1"; el resto 11 es dv >= 10, que vale 0 (asi esta el
 * NIT de la casa: 900935453-0).
 */
class DigitoVerificacionNit
{
    /**
     * The DIAN weights, applied from the right.
     *
     * @var array<int, int>
     */
    private const PESOS = [3, 7, 13, 17, 19, 23, 29, 37, 41];

    /**
     * The check digit of a 9-digit tax id (null when it does not apply:
     * a natural person's id follows another rule, and it is never guessed).
     */
    public static function calcular(string $base): ?string
    {
        $digitos = preg_replace('/\D/', '', $base) ?? '';

        if (strlen($digitos) !== 9) {
            return null;
        }

        $suma = 0;

        for ($i = 0; $i < 9; $i++) {
            $digito = (int) $digitos[strlen($digitos) - 1 - $i];
            $suma += $digito * self::PESOS[$i];
        }

        $dv = 11 - ($suma % 11);

        if ($dv >= 10) {
            $dv = 0;
        }

        return (string) $dv;
    }

    /**
     * The full tax id (9 digits + check digit) of a base.
     *
     * If the number already carries its check digit, it comes back
     * normalized (digits only): "900935453-0" -> "9009354530".
     */
    public static function nitCompleto(string $base): ?string
    {
        $digitos = preg_replace('/\D/', '', $base) ?? '';

        if (strlen($digitos) === 10) {
            // Ya trae el digito: el ultimo es el de verificacion.
            $dv = self::calcular(substr($digitos, 0, 9));

            return $dv !== null && $dv === $digitos[9] ? $digitos : null;
        }

        if (strlen($digitos) !== 9) {
            return null;
        }

        $dv = self::calcular($digitos);

        return $dv === null ? null : $digitos.$dv;
    }
}
