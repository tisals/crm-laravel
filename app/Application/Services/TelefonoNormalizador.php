<?php

namespace App\Application\Services;

/**
 * El telefono, siempre en la misma forma.
 *
 * El telefono se escribe de mil maneras ("313 494 1237", "+57 313 494
 * 1237", "(313) 494-1237") y para buscarlo tiene que ser UNA sola. Este
 * servicio es el unico lugar donde se decide esa forma, y tanto el
 * guardado como la entrada pasan por el.
 *
 * LA REGLA, MEDIDA CONTRA LA BASE:
 *
 * De los 9.743 telefonos que hay en `contacto.movil`, 8.733 son moviles
 * de 10 digitos que empiezan en 3 (el formato domestico, sin el codigo
 * de pais). 904 estan vacios, 96 tienen otra forma, 6 son basura
 * ("N/A") y 4 son fijos locales de 7 digitos.
 *
 * O sea: lo que sirve como identificador de entrada es el MOVIL
 * colombiano, en sus dos formas:
 *
 *   - 10 digitos que empiezan en 3   -> +57 313 494 1237
 *   - 12 digitos que empiezan en 57  -> +57 313 494 1237
 *
 * Los fijos de 7 digitos NO sirven: no dicen de que ciudad son y el
 * mismo numero existe en varias. Y un numero con extension ("+57 1 329
 * 7777 ext. 121") tampoco: la extension no es parte del numero.
 *
 * La forma normalizada es la de E.164 con el '+' (+573134941237), la
 * misma que usa Mercury en `_normalize_phone`.
 */
final class TelefonoNormalizador
{
    /**
     * El telefono normalizado, o null si no sirve como identificador.
     */
    public static function normalizar(?string $telefono): ?string
    {
        if ($telefono === null) {
            return null;
        }

        // Solo el '+' (al principio) y los digitos: los espacios, los
        # guiones y los parentesis son de como se escribe, no del numero.
        $limpio = preg_replace('/[^0-9+]/', '', trim($telefono)) ?? '';

        if ($limpio === '') {
            return null;
        }

        // El '+' solo puede ir al principio.
        if (! str_starts_with($limpio, '+')) {
            $limpio = str_replace('+', '', $limpio);
        } else {
            $limpio = '+' . str_replace('+', '', $limpio);
        }

        $digitos = ltrim($limpio, '+');

        // Movil domestico: 10 digitos que empiezan en 3.
        if (strlen($digitos) === 10 && str_starts_with($digitos, '3')) {
            return '+57'.$digitos;
        }

        // Movil con el codigo de pais: 12 digitos que empiezan en 57.
        if (strlen($digitos) === 12 && str_starts_with($digitos, '57')) {
            return '+'.$digitos;
        }

        // Cualquier otra cosa (fijo de 7, basura, un movil del otro
        // pais) no es un identificador de entrada.
        return null;
    }

    /**
     * Whether the phone can be used to log in.
     */
    public static function esMovilValido(?string $telefono): bool
    {
        return self::normalizar($telefono) !== null;
    }
}
