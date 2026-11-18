<?php

namespace App\Empresas\Infrastructure\Decreto;

/**
 * Loader of the canonical Decreto 768/2022 matrix.
 *
 * The source of truth is `database/csv/decreto_768.csv` — the rows of the
 * official "Anexo técnico" table of Decreto 768 de 2022 (Tabla de
 * Clasificación de Actividades Económicas para el Sistema General de Riesgos
 * Laborales).
 *
 * The matrix is loaded LAZILY and memoised per process: the lookup runs only
 * on the enrichment path, so paying 1.3 MB of memory on every request boot
 * (which is what a config-time derivation costs) is not worth it.
 *
 * Two structures are derived from the CSV:
 *   - `entries`:      4-digit CIIU → risk class (single class for all its
 *                     activities).
 *   - `alternativas`: 4-digit CIIU → the normative rows for the codes that
 *                     carry MORE THAN ONE risk class; the Decreto resolves
 *                     those by the description of the activity.
 */
final class Decreto768Matrix
{
    /** @var array{entries: array<string, array<string, mixed>>, alternativas: array<string, array<int, array<string, mixed>>>}|null */
    private static ?array $matrix = null;

    /**
     * Roman numeral used by the Decreto for the risk class (I..V).
     *
     * @var array<int, string>
     */
    private const CLASS_LABELS = [1 => 'I', 2 => 'II', 3 => 'III', 4 => 'IV', 5 => 'V'];

    /**
     * The full matrix, loaded on first use and memoised afterwards.
     *
     * @return array{entries: array<string, array<string, mixed>>, alternativas: array<string, array<int, array<string, mixed>>>}
     */
    public static function load(): array
    {
        if (self::$matrix !== null) {
            return self::$matrix;
        }

        $byCiiu = self::readCsv();

        $entries = [];
        $alternativas = [];

        foreach ($byCiiu as $ciiu => $rows) {
            $classes = array_unique(array_column($rows, 'clase_riesgo_ul_num'));

            if (count($classes) === 1) {
                $class = (int) $classes[0];

                $entries[$ciiu] = [
                    'clase_riesgo_ul_num' => $class,
                    'clase_riesgo_ul_desc' => self::CLASS_LABELS[$class] ?? (string) $class,
                    'fuente' => 'decreto_768/2022',
                ];

                continue;
            }

            $alternativas[$ciiu] = array_map(
                static fn (array $row): array => $row + [
                    'clase_riesgo_ul_desc' => self::CLASS_LABELS[(int) $row['clase_riesgo_ul_num']]
                        ?? (string) $row['clase_riesgo_ul_num'],
                    'fuente' => 'decreto_768/2022',
                ],
                $rows
            );
        }

        ksort($entries);
        ksort($alternativas);

        self::$matrix = [
            'entries' => $entries,
            'alternativas' => $alternativas,
        ];

        return self::$matrix;
    }

    /**
     * 4-digit CIIU → risk class, for the codes with a single class.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function entries(): array
    {
        return self::load()['entries'];
    }

    /**
     * 4-digit CIIU → the normative rows, for the codes with several classes.
     *
     * @return array<string, array<int, array<string, mixed>>>
     */
    public static function alternatives(): array
    {
        return self::load()['alternativas'];
    }

    /**
     * Drop the memoised matrix (tests that change the source CSV).
     */
    public static function reload(): void
    {
        self::$matrix = null;
    }

    /**
     * Read the canonical CSV and group its rows by 4-digit CIIU code.
     *
     * @return array<string, array<int, array<string, mixed>>>
     */
    private static function readCsv(): array
    {
        $path = (string) config('decreto_768.csv_path', '');

        if ($path === '' || !is_readable($path)) {
            return [];
        }

        $handle = fopen($path, 'rb');

        if ($handle === false) {
            return [];
        }

        $byCiiu = [];

        // Skip the header row (ciiu_codigo,clase_riesgo_ul_num,codigo_adicional,descripcion).
        fgetcsv($handle);

        while (($row = fgetcsv($handle)) !== false) {
            if (!is_array($row) || count($row) < 4) {
                continue;
            }

            $ciiu = trim((string) $row[0]);
            $riesgo = (int) trim((string) $row[1]);
            $adicional = trim((string) $row[2]);
            $descripcion = trim((string) $row[3]);

            if ($ciiu === '' || $riesgo < 1 || $riesgo > 5) {
                continue;
            }

            $byCiiu[$ciiu][] = [
                'clase_riesgo_ul_num' => $riesgo,
                'codigo_adicional' => $adicional,
                'descripcion' => $descripcion,
            ];
        }

        fclose($handle);

        return $byCiiu;
    }
}
