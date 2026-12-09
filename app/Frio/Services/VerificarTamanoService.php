<?php

namespace App\Frio\Services;

/**
 * The size of a company, read from its own public record and crossed with
 * its risk class.
 *
 * The SG-SST applies a set of standards that depends on BOTH the size and
 * the risk class, so the number of standards ALONE does not tell the size:
 *
 *   - 10 standards  → up to 10 workers, risk class I-III
 *   - 21 standards  → from 11 to 50 workers, risk class I-III
 *   - 60 standards  → more than 50 workers with risk class III, or any
 *                      size with risk class IV or V (a 10-worker company of
 *                      risk class V also gets the 60)
 *
 * So the crossing is what reads the size:
 *
 *   - risk I-III + 10  → up to 10 workers
 *   - risk I-III + 21  → from 11 to 50 workers
 *   - risk I-III + 60  → more than 50 workers
 *   - risk IV-V  + 60  → the size cannot be told (the standards are the
 *                        same for every size)
 *
 * The risk class comes from the enrichment (the CIIU, through the Decreto
 * 768/2022 table), so a company whose enrichment is still pending stays
 * "unknown" until it arrives.
 */
class VerificarTamanoService
{
    /** Up to 10 workers, risk class I-III. */
    public const ESTANDARES_HASTA_10 = 10;

    /** From 11 to 50 workers, risk class I-III. */
    public const ESTANDARES_HASTA_50 = 21;

    /** The full set: more than 50 workers, or risk class IV-V. */
    public const ESTANDARES_COMPLETOS = 60;

    /** The risk classes that keep the reduced set (I, II and III). */
    private const RIESGOS_REDUCIDOS = [1, 2, 3];

    /**
     * The size band, from the standards and the risk class.
     */
    public function banda(?int $estandares, ?int $riesgo): string
    {
        if ($estandares === null || $riesgo === null) {
            return 'desconocido';
        }

        if (! in_array($riesgo, self::RIESGOS_REDUCIDOS, true)) {
            // Risk IV or V: the same 60 standards for any size, so the
            // standards do not say anything about the size.
            return 'desconocido';
        }

        if ($estandares <= self::ESTANDARES_HASTA_10) {
            return 'hasta_10';
        }

        if ($estandares <= self::ESTANDARES_HASTA_50) {
            return 'hasta_50';
        }

        if ($estandares >= self::ESTANDARES_COMPLETOS) {
            return 'mayor_50';
        }

        return 'desconocido';
    }

    /**
     * Whether the company is within the bands the campaign asks for.
     *
     * A company whose size cannot be told is NOT excluded: the criterion is
     * applied where there is data and the rest is reported (a filter
     * without data is not a filter).
     *
     * @param  array<int, string>  $bandasAdmitidas
     */
    public function cumpleCriterio(?string $banda, array $bandasAdmitidas): bool
    {
        if ($bandasAdmitidas === [] || $banda === null || $banda === 'desconocido') {
            return true;
        }

        return in_array($banda, $bandasAdmitidas, true);
    }

    /**
     * How many standards the page lists.
     */
    public function contarEstandares(string $html): ?int
    {
        if (trim($html) === '') {
            return null;
        }

        $texto = $this->sinEtiquetas($html);

        $conteo = preg_match_all('/Estándar\s+\d+\.\d+/u', $texto);

        return $conteo > 0 ? (int) $conteo : null;
    }

    /**
     * The page as text (the accents and the entities are decoded).
     */
    private function sinEtiquetas(string $html): string
    {
        $texto = preg_replace('/<[^>]+>/', ' ', $html) ?? $html;

        $texto = html_entity_decode($texto, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return preg_replace('/\s+/', ' ', $texto) ?? $texto;
    }
}
