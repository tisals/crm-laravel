<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Says whether the database is EMPTY (a fresh install) or already has the
 * schema of the application.
 *
 * The exit code is what matters:
 *
 *   0 -> the database is empty: it has to be seeded.
 *   1 -> the database has tables: it must NOT be seeded again.
 *   2 -> the database could not be read (it is not up yet, the
 *        credentials are wrong): NOTHING is seeded.
 *
 * WHY the third code matters: the seed brings the CSV data (1400+
 * entities, 2300 contacts) and MERGES the duplicate entities. Running it
 * against a live database mutates data that is already there, and it takes
 * 15 minutes with the API down. A database that could not be read is not
 * an empty database, and treating it as one is how that happens by
 * accident.
 */
class BaseVaciaCommand extends Command
{
    protected $signature = 'crm:base-vacia';

    protected $description = 'Dice si la base de datos esta vacia (0) o ya tiene el esquema (1). Error: 2.';

    public function handle(): int
    {
        try {
            // The table of the migrations is the first one that exists
            // after a migration: if it is not there, the schema was never
            // created and the database is a fresh one.
            $tieneEsquema = Schema::hasTable('migrations');
        } catch (Throwable $e) {
            $this->error('No se pudo leer la base de datos: '.$e->getMessage());

            return 2;
        }

        if ($tieneEsquema) {
            $this->line('La base ya tiene el esquema: no se siembra.');

            return 1;
        }

        $this->line('La base esta vacia: se siembra.');

        return 0;
    }
}
