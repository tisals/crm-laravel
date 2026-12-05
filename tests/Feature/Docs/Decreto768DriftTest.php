<?php

namespace Tests\Feature\Docs;

use App\Empresas\Infrastructure\Decreto\Decreto768Matrix;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Decreto 768/2022 matrix — dual-file drift check.
 *
 * The risk matrix lives in two places:
 *   - Laravel:  config/decreto_768.php              (pointer to the CSV)
 *   - Python:   mcp_server/resources/decreto_768.json (built from the CSV)
 *
 * Both sides derive their payload from the same canonical source
 * (`database/csv/decreto_768.csv`), so this test compares the NORMALISED
 * content of both — the `entries` map AND the `alternativas` map, JSON-encoded
 * with sorted keys so unrelated formatting (comments, whitespace, key order in
 * the JSON `_meta` block) does not trigger drift.
 */
class Decreto768DriftTest extends TestCase
{
    #[Test]
    public function php_matrix_file_exists(): void
    {
        $this->assertFileExists(
            base_path('config/decreto_768.php'),
            'Expected config/decreto_768.php to exist.'
        );
    }

    #[Test]
    public function python_matrix_file_exists(): void
    {
        $this->assertFileExists(
            base_path('mcp_server/resources/decreto_768.json'),
            'Expected mcp_server/resources/decreto_768.json to exist.'
        );
    }

    #[Test]
    public function canonical_csv_exists(): void
    {
        $this->assertFileExists(
            base_path('database/csv/decreto_768.csv'),
            'Expected database/csv/decreto_768.csv (the canonical Decreto table).'
        );
    }

    #[Test]
    public function both_matrix_files_have_matching_normalised_content(): void
    {
        $json = json_decode(
            (string) file_get_contents(base_path('mcp_server/resources/decreto_768.json')),
            true
        );

        $this->assertIsArray($json, 'The matrix JSON must decode into an array.');

        $matrix = Decreto768Matrix::load();

        foreach (['entries', 'alternativas'] as $section) {
            $phpSection = (array) ($matrix[$section] ?? []);
            $jsonSection = (array) ($json[$section] ?? []);

            $phpCanonical = self::canonicalJsonEncode($phpSection);
            $jsonCanonical = self::canonicalJsonEncode($jsonSection);

            $this->assertSame(
                $phpCanonical,
                $jsonCanonical,
                "Decreto matrix drift detected in '{$section}'.\n"
                . "  PHP canonical:  {$phpCanonical}\n"
                . "  JSON canonical: {$jsonCanonical}"
            );
        }
    }

    #[Test]
    public function matrix_json_is_up_to_date_with_the_canonical_csv(): void
    {
        // The JSON is generated from the CSV; rebuilding it must be a no-op.
        $builder = base_path('mcp_server/src/empresas_colombia/matrix_builder.py');

        $this->assertFileExists($builder, 'Expected the matrix builder to exist.');

        $python = $this->pythonBinary();

        if ($python === null) {
            $this->markTestSkipped('python3 is not available in this environment.');
        }

        $process = proc_open(
            sprintf(
                '%s -m empresas_colombia.matrix_builder --csv %s --out %s --check',
                escapeshellarg($python),
                escapeshellarg(base_path('database/csv/decreto_768.csv')),
                escapeshellarg(base_path('mcp_server/resources/decreto_768.json')),
            ),
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            base_path('mcp_server/src'),
        );

        $this->assertIsResource($process, 'Failed to spawn the matrix builder.');

        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        $this->assertSame(
            0,
            $exitCode,
            "The matrix JSON drifted from database/csv/decreto_768.csv.\n"
            . "  stdout: {$stdout}\n  stderr: {$stderr}\n"
            . '  Fix: python -m empresas_colombia.matrix_builder '
            . '--csv ../database/csv/decreto_768.csv --out resources/decreto_768.json'
        );
    }

    /**
     * Resolve a usable python3 binary, or null when none is installed.
     */
    private function pythonBinary(): ?string
    {
        foreach (['python3', 'python'] as $binary) {
            $process = @proc_open(
                sprintf('%s --version', escapeshellarg($binary)),
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes
            );

            if (!is_resource($process)) {
                continue;
            }

            stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            fclose($pipes[2]);

            if (proc_close($process) === 0) {
                return $binary;
            }
        }

        return null;
    }

    /**
     * Deterministic JSON encode (sorted keys, no slashes escaped) so two
     * equal associative arrays always produce the same byte string.
     */
    private static function canonicalJsonEncode(array $value): string
    {
        ksort($value);
        foreach ($value as $k => $v) {
            if (is_array($v)) {
                $value[$k] = self::canonicalJsonEncode($v);
            }
        }
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}