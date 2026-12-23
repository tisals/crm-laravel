<?php

namespace App\Console\Commands;

use App\Models\Entidad;
use Illuminate\Console\Command;

/**
 * Puts the NIT the enrichment resolved on the field the CRM shows.
 *
 * The enrichment writes `entidad.nit` (the number the registry resolved)
 * but the field the directory shows, validates and searches is
 * `entidad.identificacion`. So 1.279 companies carried a NIT that nobody
 * could see, and the owner had to type it by hand, one by one.
 *
 * This command moves the number to where it belongs:
 *   - the entity has no identification and the NIT is free -> it gets it;
 *   - the NIT already belongs to another entity -> it does NOT get it
 *     (the identification is unique): those two are a homonymy, and the
 *     merge is what resolves it. The command reports them.
 *
 * It never overwrites an identification that already exists.
 */
class LlenarNitCommand extends Command
{
    protected $signature = 'crm:llenar-nit
                            {--dry-run : Solo informa lo que haria, sin tocar nada}
                            {--limite=0 : Maximo de entidades a tocar (0 = todas)}';

    protected $description = 'Llena el NIT de la entidad con el que resolvio el enriquecimiento';

    public function handle(): int
    {
        $entidades = Entidad::query()
            ->where(function ($q): void {
                $q->whereNull('identificacion')->orWhere('identificacion', '');
            })
            ->whereNotNull('nit')
            ->where('nit', '<>', '')
            ->orderBy('id')
            ->get(['id', 'nombre', 'nit']);

        if ($entidades->isEmpty()) {
            $this->info('No hay entidades con NIT sin poner.');

            return self::SUCCESS;
        }

        // The identifications that are already taken (the deleted ones
        // count: the unique index does not care whether a row is alive).
        $tomadas = Entidad::withTrashed()
            ->whereNotNull('identificacion')
            ->where('identificacion', '<>', '')
            ->pluck('identificacion')
            ->map(fn ($v) => trim((string) $v))
            ->flip()
            ->all();

        $llenadas = 0;
        $enConflicto = [];
        $limite = (int) $this->option('limite');
        $dryRun = (bool) $this->option('dry-run');

        foreach ($entidades as $entidad) {
            if ($limite > 0 && $llenadas >= $limite) {
                break;
            }

            $nit = trim((string) $entidad->nit);

            if ($nit === '') {
                continue;
            }

            if (isset($tomadas[$nit])) {
                $enConflicto[] = [$entidad->id, $entidad->nombre, $nit];

                continue;
            }

            if (! $dryRun) {
                $entidad->identificacion = $nit;

                if (blank($entidad->tipo_id)) {
                    $entidad->tipo_id = 'NIT';
                }

                $entidad->save();
            }

            $tomadas[$nit] = true;
            $llenadas++;
        }

        $this->info(sprintf(
            '%s %d entidades con el NIT puesto (de %d que lo tenian sin poner).',
            $dryRun ? 'Se pondrian' : 'Se pusieron',
            $llenadas,
            $entidades->count(),
        ));

        if ($enConflicto !== []) {
            $this->warn(sprintf(
                '%d entidades NO pueden recibir su NIT: otra entidad ya lo tiene como identificacion. Son homonimias: las resuelve la fusion.',
                count($enConflicto),
            ));

            foreach (array_slice($enConflicto, 0, 15) as [$id, $nombre, $nit]) {
                $this->line(sprintf('  #%d %s (NIT %s)', $id, (string) $nombre, $nit));
            }

            if (count($enConflicto) > 15) {
                $this->line(sprintf('  ... y %d mas.', count($enConflicto) - 15));
            }
        }

        return self::SUCCESS;
    }
}
