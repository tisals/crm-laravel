<?php

namespace App\Empresas\Domain\Services;

/**
 * Economic sector of a CIIU code.
 *
 * The Decreto 768/2022 table does NOT carry an economic-sector column — the
 * risk class belongs to the activity, nothing else. The sector, however, is a
 * property of the CIIU itself and is derivable from the DANE CIIU Rev. 4
 * structure (Colombia's letter adaptation of the sections):
 *
 *   Primario    A (agricultura), B (minería)
 *   Secundario  C (manufactura), D (energía), E (agua), F (construcción)
 *   Terciario   G (comercio) … S (otros servicios)
 *
 * Two inputs are accepted:
 *   - the section letter, when the registry gives it (Socrata's `ciiu_1`
 *     looks like "S9609 ** Otras actividades de servicios personales n.c.p.");
 *   - the numeric 4-digit code, whose first two digits are the DANE division
 *     (01-09 → Primario, 10-42 → Secundario, 45-99 → Terciario).
 *
 * Both routes agree: division 46 (comercio al por mayor) sits in section G
 * (Terciario), division 13 (manufactura) in section C (Secundario).
 *
 * Pure domain rule: no framework dependency.
 */
final class CiiuSectorResolver
{
    public const PRIMARIO = 'Primario';

    public const SECUNDARIO = 'Secundario';

    public const TERCIARIO = 'Terciario';

    /**
     * CIIU section letter → economic sector.
     *
     * @var array<string, string>
     */
    private const LETTER_SECTORS = [
        'A' => self::PRIMARIO,
        'B' => self::PRIMARIO,
        'C' => self::SECUNDARIO,
        'D' => self::SECUNDARIO,
        'E' => self::SECUNDARIO,
        'F' => self::SECUNDARIO,
    ];

    /**
     * DANE division ranges → economic sector.
     *
     * @var array<int, string>
     */
    private const DIVISION_SECTORS = [
        1 => self::PRIMARIO,   // 01-03 agricultura, 05-09 minería
        2 => self::PRIMARIO,
        3 => self::PRIMARIO,
        4 => self::PRIMARIO,
        5 => self::PRIMARIO,
        6 => self::PRIMARIO,
        7 => self::PRIMARIO,
        8 => self::PRIMARIO,
        9 => self::PRIMARIO,
        43 => self::TERCIARIO, // 43/44 do not exist; kept explicit for clarity
        44 => self::TERCIARIO,
    ];

    /**
     * Resolve the economic sector of a CIIU code.
     *
     * @param  string|null  $ciiu  "S9609", "9609", "S9609 ** descripción",
     *                            "1960901" (7-digit Decreto code) or null.
     */
    public static function resolve(?string $ciiu): ?string
    {
        if ($ciiu === null) {
            return null;
        }

        $raw = trim($ciiu);

        if ($raw === '') {
            return null;
        }

        // 1. Section letter, when the registry provides it: "S9609",
        //    "S9609 ** descripción" or a bare "S".
        $letter = null;
        $code = null;

        if (preg_match('/^\s*([A-Za-z])\s*[-.]?\s*(\d{4})/', $raw, $matches) === 1) {
            $letter = strtoupper($matches[1]);
            $code = $matches[2];
        } elseif (preg_match('/^\s*([A-Za-z])\s*$/', $raw, $matches) === 1) {
            $letter = strtoupper($matches[1]);
        } else {
            // 2. Numeric code → DANE division (first two digits).
            $code = self::normalizeToFourDigits($raw);
        }

        if ($letter !== null && $letter >= 'A' && $letter <= 'S') {
            if (isset(self::LETTER_SECTORS[$letter])) {
                return self::LETTER_SECTORS[$letter];
            }

            return self::TERCIARIO;
        }

        if ($code === null) {
            return null;
        }

        $division = (int) substr($code, 0, 2);

        if (isset(self::DIVISION_SECTORS[$division])) {
            return self::DIVISION_SECTORS[$division];
        }

        if ($division >= 10 && $division <= 42) {
            return self::SECUNDARIO;
        }

        if ($division >= 45 && $division <= 99) {
            return self::TERCIARIO;
        }

        return null;
    }

    /**
     * Normalise any accepted CIIU shape to its 4-digit code.
     *
     * Mirrors `Decreto768Lookup::parse()`: the Socrata form carries the
     * section letter, the Decreto prints the risk class first and the CIIU
     * in positions 2..5.
     */
    private static function normalizeToFourDigits(string $raw): ?string
    {
        if (preg_match('/^\s*[A-Za-z]\s*[-.]?\s*(\d{4})\b/', $raw, $matches) === 1) {
            return $matches[1];
        }

        $digits = preg_replace('/\D+/', '', $raw) ?? '';

        if (strlen($digits) === 7) {
            return substr($digits, 1, 4);
        }

        if (strlen($digits) === 4) {
            return $digits;
        }

        return null;
    }
}
