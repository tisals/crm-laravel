<?php

namespace App\Frio\Services;

/**
 * The size of a company, read from its own public record.
 *
 * The SG-SST applies a different set of standards depending on the size of
 * the company and on its risk class: a company with UP TO 50 WORKERS of
 * risk class I-III has 21 standards on its public page. So counting the
 * standards on that page tells us the size band, without any dataset of
 * headcounts (which does not exist: each chamber of commerce publishes its
 * own, and Bogota and Medellin publish none).
 *
 * The consultation is public and read-only, one request per company.
 */
class VerificarTamanoService
{
    /**
     * The number of standards of a company with up to 50 workers (risk
     * class I-III). The bigger bands list more of them.
     */
    public const ESTANDARES_HASTA_50 = 21;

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
     * The size band, from the number of standards.
     */
    public function banda(?int $estandares): string
    {
        if ($estandares === null) {
            return 'desconocido';
        }

        if ($estandares <= self::ESTANDARES_HASTA_50) {
            return 'hasta_50';
        }

        return 'mayor_50';
    }

    /**
     * Whether the company is within the band the campaign asks for.
     *
     * A company whose size is not known is NOT excluded: the criterion is
     * applied where there is data and the rest is reported (a filter
     * without data is not a filter).
     */
    public function cumpleCriterio(?int $estandares, ?int $maximoEstandares): bool
    {
        if ($maximoEstandares === null || $estandares === null) {
            return true;
        }

        return $estandares <= $maximoEstandares;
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
