<?php

namespace App\Empresas\Infrastructure\Decreto;

use Illuminate\Support\Str;

/**
 * Decreto 768/2022 lookup — CIIU → risk class.
 *
 * Reads the canonical matrix derived from `database/csv/decreto_768.csv`
 * (the official "Anexo técnico" table of Decreto 768 de 2022) through
 * {@see Decreto768Matrix}, which exposes two structures:
 *   - `entries`:      4-digit CIIU → risk class (single class for all its
 *                     activities).
 *   - `alternativas`: 4-digit CIIU → the normative rows for the codes that
 *                     carry MORE THAN ONE risk class.
 *
 * Contract:
 *   - Input may be a 4-digit CIIU ("6202"), the 7-digit code printed by the
 *     Decreto ("1620201" = risk digit + CIIU + subactivity), or the Socrata
 *     form ("S6202 ** Comercio al por mayor de ...").
 *   - A CIIU with a single class resolves directly.
 *   - A CIIU with several classes is resolved by the description of the
 *     activity, as the Decreto's Anexo técnico (literal B.3) prescribes.
 *   - An unknown CIIU, a missing description or an unconvincing match return
 *     null. NOTHING is inferred: the risk class belongs to the ACTIVITY, so
 *     the first-digit inference that used to live here (0|1 → III,
 *     2|3|4 → IV, else → I) contradicted the official table and is gone.
 *
 * @see https://www.mintrabajo.gov.co/documents/20147/0/Decreto+768+del+16+de+mayo+de+2022.pdf
 */
class Decreto768Lookup
{
    /**
     * Similarity threshold under which a description match is rejected.
     */
    public const MATCH_THRESHOLD = 0.8;

    /**
     * Resolve the Decreto 768/2022 risk entry for the given CIIU.
     *
     * @param  string       $ciiu        CIIU code in any accepted shape.
     * @param  string|null  $descripcion Description of the economic activity;
     *                                    required to disambiguate the CIIU
     *                                    codes that carry several classes.
     * @return array{clase_riesgo_ul_num:int, clase_riesgo_ul_desc:string, fuente:string, codigo_adicional?:string, descripcion?:string}|null
     */
    public static function lookup(string $ciiu, ?string $descripcion = null): ?array
    {
        $parsed = self::parse($ciiu);

        if ($parsed === null) {
            return null;
        }

        $code = $parsed['ciiu'];
        $entries = Decreto768Matrix::entries();

        if (isset($entries[$code])) {
            return $entries[$code];
        }

        $alternativas = Decreto768Matrix::alternatives();
        $candidates = $alternativas[$code] ?? null;

        if (!is_array($candidates) || $candidates === []) {
            return null;
        }

        $text = ($descripcion !== null && trim($descripcion) !== '')
            ? trim($descripcion)
            : $parsed['descripcion'];

        if ($text === null || $text === '') {
            // Ambiguous CIIU with no description to disambiguate it.
            return null;
        }

        $match = self::bestMatch($text, $candidates);

        if ($match === null) {
            return null;
        }

        return [
            'clase_riesgo_ul_num' => (int) $match['clase_riesgo_ul_num'],
            'clase_riesgo_ul_desc' => (string) $match['clase_riesgo_ul_desc'],
            'fuente' => (string) ($match['fuente'] ?? 'decreto_768/2022'),
            'codigo_adicional' => (string) ($match['codigo_adicional'] ?? ''),
            'descripcion' => (string) ($match['descripcion'] ?? ''),
        ];
    }

    /**
     * Resolve the risk class that applies to a company with SEVERAL
     * registered activities.
     *
     * A company can register up to FOUR economic activities (primary,
     * secondary, third and fourth). The Decreto 768/2022 classifies each
     * ACTIVITY, and the level that applies to the employer is the HIGHEST
     * risk among them: the classes run I (minimo) to V (maximo), so the
     * highest NUMBER is the highest risk.
     *
     * Activities the Decreto does not classify (unknown CIIU, or a CIIU
     * that carries several classes and cannot be told apart without the
     * description of the specific activity) are skipped — they never lower
     * the result.
     *
     * @param  array<int, string>            $ciius        The CIIU codes of the activities.
     * @param  array<string, string>|null     $descripciones Optional map of CIIU code => description.
     * @return array{clase_riesgo_ul_num:int, clase_riesgo_ul_desc:string, fuente:string, ciiu:string, codigo_adicional?:string, descripcion?:string}|null
     */
    public static function lookupMany(array $ciius, ?array $descripciones = null): ?array
    {
        $best = null;
        $bestClass = 0;

        foreach ($ciius as $raw) {
            $code = self::parse((string) $raw)['ciiu'] ?? null;

            if ($code === null) {
                continue;
            }

            $description = $descripciones[$code] ?? null;
            $entry = self::lookup($code, $description);

            if ($entry === null) {
                continue;
            }

            $value = (int) $entry['clase_riesgo_ul_num'];

            if ($value > $bestClass) {
                $bestClass = $value;
                $best = $entry;
                $best['ciiu'] = $code;
            }
        }

        return $best;
    }

    /**
     * Split a CIIU input into its 4-digit code and the description it may carry.
     *
     * @return array{ciiu:string, descripcion:string|null}|null
     */
    private static function parse(string $ciiu): ?array
    {
        $raw = trim($ciiu);

        if ($raw === '') {
            return null;
        }

        $descripcion = null;

        if (str_contains($raw, '**')) {
            $descripcion = trim(explode('**', $raw, 2)[1]);
            $descripcion = $descripcion === '' ? null : $descripcion;
        }

        // Socrata form: section letter + 4-digit code ("S6202 ** ...").
        if (preg_match('/^\s*([A-Za-z])\s*[-.]?\s*(\d{4})\b/', $raw, $matches) === 1) {
            return ['ciiu' => $matches[2], 'descripcion' => $descripcion];
        }

        $digits = preg_replace('/\D+/', '', $raw) ?? '';

        // The Decreto prints the risk class first and the CIIU in 2..5.
        if (strlen($digits) === 7) {
            return ['ciiu' => substr($digits, 1, 4), 'descripcion' => $descripcion];
        }

        if (strlen($digits) === 4) {
            return ['ciiu' => $digits, 'descripcion' => $descripcion];
        }

        return null;
    }

    /**
     * Score how well a candidate description matches the given description.
     *
     * 1.0  exact match after normalisation
     * 0.9  one text contains the other (the RUT description is usually a
     *      prefix of the Decreto's "descripción de actividad económica
     *      final"). Both texts must carry at least three tokens, otherwise a
     *      one-word description would match any text containing that word.
     * else token overlap (Jaccard), which penalises a short description
     *      against a long one.
     */
    private static function similarity(string $candidate, string $target): float
    {
        $left = self::normalizeText($candidate);
        $right = self::normalizeText($target);

        if ($left === '' || $right === '') {
            return 0.0;
        }

        if ($left === $right) {
            return 1.0;
        }

        $leftTokens = explode(' ', $left);
        $rightTokens = explode(' ', $right);

        if (count($leftTokens) >= 3 && count($rightTokens) >= 3) {
            if (str_contains($left, $right) || str_contains($right, $left)) {
                return 0.9;
            }
        }

        $union = array_unique(array_merge($leftTokens, $rightTokens));

        if ($union === []) {
            return 0.0;
        }

        return count(array_intersect($leftTokens, $rightTokens)) / count($union);
    }

    /**
     * Pick the candidate that best matches the description.
     *
     * Ties between candidates with DIFFERENT risk classes resolve to null:
     * the Decreto does not allow guessing the class of an activity.
     *
     * @param  array<int, array<string, mixed>>  $candidates
     * @return array<string, mixed>|null
     */
    private static function bestMatch(string $descripcion, array $candidates): ?array
    {
        $bestScore = 0.0;
        $best = [];

        foreach ($candidates as $candidate) {
            if (!is_array($candidate)) {
                continue;
            }

            $score = self::similarity((string) ($candidate['descripcion'] ?? ''), $descripcion);

            if ($score > $bestScore) {
                $bestScore = $score;
                $best = [$candidate];
            } elseif ($score === $bestScore && $score > 0.0) {
                $best[] = $candidate;
            }
        }

        if ($best === [] || $bestScore < self::MATCH_THRESHOLD) {
            return null;
        }

        $classes = array_unique(array_map(
            static fn (array $row): int => (int) ($row['clase_riesgo_ul_num'] ?? 0),
            $best
        ));

        if (count($classes) > 1) {
            return null;
        }

        return $best[0];
    }

    /**
     * Lowercase, strip accents and punctuation, collapse whitespace.
     */
    private static function normalizeText(string $text): string
    {
        $ascii = Str::ascii($text);
        $cleaned = preg_replace('/[^a-z0-9]+/u', ' ', strtolower($ascii)) ?? '';

        return trim(preg_replace('/\s+/', ' ', $cleaned) ?? '');
    }
}
