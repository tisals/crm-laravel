<?php

namespace App\Application\Exceptions;

use RuntimeException;

/**
 * La asignacion no se puede hacer.
 *
 * El caso de hoy: un usuario CLIENTE solo puede tener el rol de las apps
 * de SU ENTIDAD. Assignarle el rol de otra app seria darle acceso a algo
 * que no le corresponde (y su entidad no lo contrato).
 */
class AsignacionNoPermitida extends RuntimeException
{
}
