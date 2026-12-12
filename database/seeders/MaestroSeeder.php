<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class MaestroSeeder extends Seeder
{
    use CsvSeederTrait;

    public function run(): void
    {
        $csvFile = $this->csvPath('maestros.csv');

        if (! file_exists($csvFile)) {
            $this->command->warn("Maestros CSV not found: {$csvFile}. Skipping.");

            return;
        }

        $rows = [];

        foreach ($this->parseCsv($csvFile) as $row) {
            $id = $row['id'] ?? null;
            $nombre = $this->cleanCell($row['nombre'] ?? '');
            $campo = $this->cleanCell($row['campo'] ?? '');

            if (empty($id) || empty($nombre) || empty($campo)) {
                continue;
            }

            $rows[] = [
                'id' => (int) $id,
                'nombre' => $nombre,
                'campo' => $campo,
                'habilitado' => $this->cleanCell($row['habilitado'] ?? 'Y'),
                'created_at' => $this->parseExcelDate($row['created_at'] ?? null) ?? now(),
                'updated_at' => $this->parseExcelDate($row['updated_at'] ?? null) ?? now(),
            ];
        }

        if (empty($rows)) {
            $this->command->warn('No valid maestros rows found.');

            return;
        }

        // DELETE, not TRUNCATE.
        //
        // TRUNCATE is DDL in MySQL: it commits the open transaction
        // implicitly. Inside a test (RefreshDatabase opens a transaction
        // around every test) that commits the test's own writes, so the
        // seed's changes survive the rollback and leak into the NEXT test
        // class. That is what made the suite order-dependent: a class that
        // seeds could see the leftovers of the class before it.
        //
        // DELETE is transactional in InnoDB, so the seed rolls back with
        // the test and the isolation the suite assumes is preserved.
        DB::table('maestros')->delete();
        DB::table('maestros')->insert($rows);

        // Group by campo for summary
        $byCampo = [];
        foreach ($rows as $r) {
            $byCampo[$r['campo']][] = $r['nombre'];
        }

        foreach ($byCampo as $campo => $nombres) {
            $this->command->info("  {$campo}: ".implode(', ', $nombres));
        }

        $this->command->info('Maestros seeded: '.count($rows).' rows in '.count($byCampo).' groups.');

        // Ensure n8n_webhook_url maestro entry exists (for dynamic webhook configuration)
        DB::table('maestros')->updateOrInsert(
            ['campo' => 'n8n_webhook_url'],
            [
                'nombre' => 'N8N Pipeline Webhook URL',
                'habilitado' => '1',
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );
        $this->command->info('  n8n_webhook_url: N8N Pipeline Webhook URL');
    }
}
