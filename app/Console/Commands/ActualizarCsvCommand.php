<?php

namespace App\Console\Commands;

use Database\Seeders\EntidadCsvSeeder;
use Database\Seeders\OportunidadCsvSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * crm:actualizar-csv — Actualizar el directorio y las oportunidades desde
 * los CSV, sobre la base VIVA y SIN migraciones.
 *
 * Es el camino que hoy no existe: los importadores de CSV son seeders, y
 * el de clientes BORRA las entidades que el CSV menciona y las vuelve a
 * crear (con ids nuevos). Eso, sobre la base de produccion, se lleva por
 * delante el enriquecimiento (el NIT con digito, el CIIU, la clase de
 * riesgo, el dominio), las asignaciones comerciales y las fusiones ya
 * resueltas.
 *
 * Aqui no se borra nada: cada fila del CSV actualiza la ficha que ya
 * existe (por el NIT base) y se crean las que faltan.
 *
 * Las oportunidades ya son un UPSERT por codigo: se reusan tal cual, con
 * el mapa de entidades que conoce las fusiones (una ficha enterrada
 * resuelve a la que sobrevivio).
 *
 * Uso:
 *   php artisan crm:actualizar-csv --dry-run
 *   php artisan crm:actualizar-csv --solo=entidades
 *   php artisan crm:actualizar-csv --solo=oportunidades
 */
class ActualizarCsvCommand extends Command
{
    protected $signature = 'crm:actualizar-csv
        {--solo= : Solo "entidades" o "oportunidades" (por defecto: las dos)}
        {--dry-run : Solo informar: no escribe nada}';

    protected $description = 'Actualiza los clientes y las oportunidades desde los CSV, sin migraciones y sin borrar nada';

    public function handle(): int
    {
        $solo = strtolower(trim((string) $this->option('solo')));
        $dryRun = (bool) $this->option('dry-run');

        if ($solo !== '' && ! in_array($solo, ['entidades', 'oportunidades'], true)) {
            $this->error('--solo tiene que ser "entidades" u "oportunidades".');

            return self::FAILURE;
        }

        // Los importadores leen el modo de la config: el default
        // ("reemplazar") es el del seed y no cambia.
        config(['crm.csv.modo' => 'actualizar', 'crm.csv.dry_run' => $dryRun]);

        if ($dryRun) {
            $this->warn('DRY-RUN: se informa lo que se haria, no se escribe nada.');
            $this->newLine();
        }

        if ($solo !== 'oportunidades') {
            $this->line('── CLIENTES (Entidades.csv) ──');
            $this->correrSeeder(EntidadCsvSeeder::class);
            $this->newLine();
        }

        if ($solo !== 'entidades') {
            $this->line('── OPORTUNIDADES (oportunidades.csv) ──');

            if ($dryRun) {
                // El import de oportunidades es un UPSERT por codigo (no
                // borra nada), pero para el dry-run corre dentro de una
                // transaccion que se deshace al final: informa con las
                // cuentas reales y no deja rastro.
                DB::beginTransaction();

                try {
                    $this->correrSeeder(OportunidadCsvSeeder::class);
                } finally {
                    DB::rollBack();
                }
            } else {
                $this->correrSeeder(OportunidadCsvSeeder::class);
            }
        }

        $this->newLine();
        $this->info($dryRun
            ? 'Fin del dry-run: no se modifico nada.'
            : 'Fin de la actualizacion.');

        return self::SUCCESS;
    }

    /**
     * Corre un seeder CON SU OUTPUT.
     *
     * `Command::call()` no le pasa el comando al seeder: los seeders usan
     * `$this->command->info()` para informar, y sin esto se les cae el
     * output (y con el, la llamada).
     *
     * @param  class-string<\Illuminate\Database\Seeder>  $seederClass
     */
    private function correrSeeder(string $seederClass): void
    {
        /** @var \Illuminate\Database\Seeder $seeder */
        $seeder = app($seederClass);

        $seeder->setContainer($this->laravel);
        $seeder->setCommand($this);
        $seeder->__invoke();
    }
}
