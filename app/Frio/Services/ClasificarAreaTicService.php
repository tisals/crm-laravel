<?php

namespace App\Frio\Services;

use App\Models\Entidad;

/**
 * Derives whether a company has a technology (TIC) area.
 *
 * There is no public source that says it, so the derivation is a SIGNAL,
 * not a fact:
 *
 *   - 'si'         — the company's own activity is IT (its main CIIU is
 *                    technology, software, telecom or data), or one of its
 *                    contacts holds a TIC role. It is out of the pilot.
 *   - 'desconocido' — no evidence either way. It is IN the pilot, and the
 *                    directory lets a person correct it.
 *
 * The derivation never returns 'no': only a person can confirm the absence
 * of an area.
 */
class ClasificarAreaTicService
{
    public const SI = 'si';
    public const NO = 'no';
    public const DESCONOCIDO = 'desconocido';

    /**
     * The words that say "this company is about technology".
     */
    private const ACTIVIDADES_TIC = [
        'tecnolog', 'software', 'informatic', 'telecom', 'sistemas',
        'inteligencia artificial', 'datos', 'consultoria tecnologica',
        'desarrollo', 'programacion', 'hosting', 'nube', 'ciber', 'software',
    ];

    /**
     * The roles that say "this company has a TIC area".
     */
    private const CARGOS_TIC = [
        'sistemas', 'ti ', 'ti', 'tecnolog', 'informatic', 'software',
        'redes', 'infraestructura', 'datos', 'programador', 'developer',
        'desarrollador', 'soporte', 'help desk', 'helpdesk', 'analista de',
    ];

    /**
     * Classify an entity from the data the CRM already has.
     */
    public function clasificar(Entidad $entidad): string
    {
        $texto = mb_strtolower(
            (string) $entidad->ciiu_codigo.' '
            .(string) $entidad->sector_economico.' '
            .(string) $entidad->nombre.' '
            .(string) $entidad->linea_negocio
        );

        // The company's own activity is IT: it certainly has a TIC area.
        $descripcion = $this->descripcionActividad($entidad);
        $texto .= ' '.mb_strtolower($descripcion);

        foreach (self::ACTIVIDADES_TIC as $palabra) {
            if (str_contains($texto, $palabra)) {
                return self::SI;
            }
        }

        // One of its contacts holds a TIC role.
        foreach ($entidad->contactos()->get() as $contacto) {
            $cargo = mb_strtolower((string) $contacto->cargo);

            if ($cargo === '') {
                continue;
            }

            foreach (self::CARGOS_TIC as $palabra) {
                if (str_contains($cargo, trim($palabra))) {
                    return self::SI;
                }
            }
        }

        return self::DESCONOCIDO;
    }

    /**
     * The CIIU description, when it is known.
     */
    private function descripcionActividad(Entidad $entidad): string
    {
        $codigos = $entidad->ciiu_codigos;

        if (! is_array($codigos) || $codigos === []) {
            return '';
        }

        // The description is not stored in `entidad`; the enrichment payload
        // carries it in the candidate data. When it is not there, the code
        // itself is enough for the check.
        return implode(' ', array_map('strval', array_slice($codigos, 0, 4)));
    }
}
