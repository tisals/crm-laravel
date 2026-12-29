<?php

namespace App\Console\Commands;

use Database\Seeders\ClientesFacturacionCsvSeeder;
use Database\Seeders\CsvSeederTrait;
use Database\Seeders\DetalleOportunidadCsvSeeder;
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
 * Por defecto se usan los exports DEL CLIENTE (los de
 * `storage/app/import/`, que son los frescos); con `--solo=entidades` se
 * usa el `Entidades.csv` del repo.
 *
 * Uso:
 *   php artisan crm:actualizar-csv --dry-run
 *   php artisan crm:actualizar-csv --solo=entidades
 *   php artisan crm:actualizar-csv --solo=facturacion
 *   php artisan crm:actualizar-csv --solo=oportunidades
 */
class ActualizarCsvCommand extends Command
{
    use CsvSeederTrait;

    protected $signature = 'crm:actualizar-csv
        {--solo= : "entidades", "facturacion" u "oportunidades" (por defecto: los exports del cliente)}
        {--dry-run : Solo informar: no escribe nada}';

    protected $description = 'Actualiza los clientes y las oportunidades desde los CSV, sin migraciones y sin borrar nada';

    public function handle(): int
    {
        $solo = strtolower(trim((string) $this->option('solo')));
        $dryRun = (bool) $this->option('dry-run');

        if ($solo !== '' && ! in_array($solo, ['entidades', 'facturacion', 'oportunidades'], true)) {
            $this->error('--solo tiene que ser "entidades", "facturacion" u "oportunidades".');

            return self::FAILURE;
        }

        // Los importadores leen el modo de la config: el default
        // ("reemplazar") es el del seed y no cambia.
        config(['crm.csv.modo' => 'actualizar', 'crm.csv.dry_run' => $dryRun]);

        // Las rutas frescas: el export del cliente (el mas reciente que
        // matchea el patron: el nombre cambia con cada version).
        $oportunidades = config('crm.csv.rutas.oportunidades_cliente')
            ?: $this->exportMasReciente('Cotizaciones*__Base.csv');
        $items = config('crm.csv.rutas.items_cliente')
            ?: $this->exportMasReciente('Cotizaciones*__Item.csv');

        if ($dryRun) {
            $this->warn('DRY-RUN: se informa lo que se haria, no se escribe nada.');
            $this->newLine();
        }

        if ($solo === 'entidades') {
            $this->line('-- CLIENTES (Entidades.csv del repo) --');
            $this->correrSeeder(EntidadCsvSeeder::class);
        }

        if ($solo === '' || $solo === 'facturacion') {
            $this->line('-- CLIENTES (export de facturacion) --');
            $this->correrSeeder(ClientesFacturacionCsvSeeder::class);
            $this->newLine();
        }

        if ($solo === '' || $solo === 'oportunidades') {
            if ($oportunidades === null || ! file_exists($oportunidades)) {
                $this->error('No se encontro el export de cotizaciones del cliente (mira storage/app/import/).');
            } else {
                config(['crm.csv.rutas.oportunidades' => $oportunidades]);
                $this->line('-- OPORTUNIDADES ('.basename($oportunidades).') --');
                $this->enTransaccion($dryRun, fn () => $this->correrSeeder(OportunidadCsvSeeder::class));

                if ($items !== null && file_exists($items)) {
                    config(['crm.csv.rutas.detalles' => $items]);
                    $this->line('-- DETALLE ('.basename($items).') --');
                    $this->enTransaccion($dryRun, fn () => $this->correrSeeder(DetalleOportunidadCsvSeeder::class));
                }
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

    /**
     * Corre el import dentro de una transaccion que se deshace (el
     * dry-run): informa con las cuentas reales y no deja rastro.
     */
    private function enTransaccion(bool $dryRun, callable $que): void
    {
        if (! $dryRun) {
            $que();

            return;
        }

        DB::beginTransaction();

        try {
            $que();
        } finally {
            DB::rollBack();
        }
    }
}
