<?php

namespace App\Application\Exceptions;

use RuntimeException;

/**
 * El login pide un segundo factor: hay que mandar el codigo.
 *
 * Se distingue de "credenciales invalidas" porque el cliente tiene que
 * mostrar el campo del codigo (y no volver a pedir la contrasena).
 */
class TwoFactorRequired extends RuntimeException
{
    public function __construct(
        string $message = 'Se envio un codigo de verificacion al correo.',
        public readonly string $codigo = 'two_factor_required',
    ) {
        parent::__construct($message);
    }
}
