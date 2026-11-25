<?php

namespace App\Console\Commands;

use App\Empresas\Infrastructure\Jobs\EnriquecerEmpresaJob;
use App\Models\Entidad;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Enrich the entities of the directory with the public data of their company.
 *
 * The MCP server resolves the company in the national registry (Confecamaras)
 * by its legal name, and the Decreto 768/2022 table gives the risk class and
 * the economic sector from the CIIU code.
 */
class EnrichEntitiesCommand extends Command
{
    protected $signature = 'crm:enrich-entities
        {--id= : Enrich a single entity (by id)}
        {--limit=0 : How many entities to process (0 = all)}
        {--force : Re-enrich the entities that already have data (re-queries the registry, bypassing the cache)}
        {--estado= : Only the entities in this state (pending|enriched|needs_selection|failed|skipped)}
        {--dry-run : Only show what would be enriched}
        {--sync : Run the pipeline inline instead of queueing the job}';

    protected $description = 'Enriquece las entidades del directorio con los datos públicos de su empresa (NIT, CIIU, clase de riesgo, sector)';

    public function handle(): int
    {
        if ($id = (int) $this->option('id')) {
            $entidad = Entidad::withTrashed()->find($id);

            if ($entidad === null) {
                $this->error("La entidad {$id} no existe.");

                return self::FAILURE;
            }

            $entidades = collect([$entidad]);
        } else {
            $query = Entidad::query()
                // The legal name is the term the registry matches on; only
                // 69% of the entities carry a domain, so filtering by it
                // left a third of the directory out.
                ->whereNotNull('nombre')
                ->where('nombre', '<>', '')
                ->orderBy('id');

            $estado = trim((string) $this->option('estado'));

            if ($estado !== '') {
                // Only the entities in that state (the front's "retry the
                // ones that failed" action).
                $query->where('enrichment_status', $estado);
            } elseif (! $this->option('force')) {
                // The enrichment lives in the entity's own columns: anything
                // that already went through the pipeline is skipped.
                $query->where('enrichment_status', 'pending');
            }

            $limit = (int) $this->option('limit');

            if ($limit > 0) {
                $query->limit($limit);
            }

            $entidades = $query->get();
        }

        if ($entidades->isEmpty()) {
            $this->info('No hay entidades que enriquecer.');

            return self::SUCCESS;
        }

        $this->info(sprintf(' enriching %d entity/entities...', $entidades->count()));

        if ($this->option('dry-run')) {
            $entidades->each(function (Entidad $entidad) {
                $this->line(sprintf(
                    '  #%d %s (%s)',
                    $entidad->id,
                    $entidad->nombre,
                    $entidad->dominio,
                ));
            });

            return self::SUCCESS;
        }

        $sync = (bool) $this->option('sync');
        $force = (bool) $this->option('force');
        $queued = 0;
        $failed = 0;
        $bar = $this->output->createProgressBar($entidades->count());
        $bar->start();

        foreach ($entidades as $entidad) {
            // The lookup term: the domain when there is one, the legal name
            // otherwise (the registry matches by name and has no domain).
            $termino = trim((string) $entidad->dominio);

            if ($termino === '') {
                $termino = trim((string) $entidad->nombre);
            }

            try {
                if ($sync) {
                    $job = new EnriquecerEmpresaJob($entidad->id, $termino, $force);
                    $job->handle(app(\App\Empresas\Application\Services\EnriquecerEmpresaService::class));
                } else {
                    EnriquecerEmpresaJob::dispatch($entidad->id, $termino, $force);
                }

                $queued++;
            } catch (\Throwable $e) {
                $failed++;
                $this->warn(sprintf('  #%d %s: %s', $entidad->id, $entidad->nombre, $e->getMessage()));
            }

            $bar->advance();
        }

        $bar->finish();
        $this->newLine(2);

        if ($sync) {
            $this->info(sprintf('Enriquecidas: %d, con error: %d', $queued, $failed));
        } else {
            $this->info(sprintf('Jobs encolados: %d, con error: %d', $queued, $failed));
            $this->line('  El worker de la cola "webhooks" los procesa (docker compose up -d crm-worker).');
        }

        return self::SUCCESS;
    }
}
