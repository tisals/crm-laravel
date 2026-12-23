<?php

namespace App\Console\Commands;

use App\Empresas\Application\Services\EnriquecerEmpresaService;
use App\Empresas\Application\Services\ServiceResultStatus;
use App\Models\Entidad;
use Illuminate\Console\Command;

/**
 * crm:dejar-como-esta — Cerrar un lote de empresas "como están".
 *
 * La acción del modal de homonimia ("Dejarla como está y enriquecer"),
 * para un grupo entero:
 *
 *   - la empresa tiene NIT: se resuelve por el NIT (consulta EXACTA) y
 *     queda enriquecida con sus datos del registro, conservando el nombre;
 *   - no tiene NIT: queda como está y pasa a 'skipped' → deja de pedirse
 *     en cada reintento.
 *
 * Es el cierre de un lote: las empresas que el registro no tiene (o que
 * la persona decidió dejar así) no vuelven a la lista de "no encontradas".
 *
 * Uso:
 *   php artisan crm:dejar-como-esta --estado=failed
 *   php artisan crm:dejar-como-esta --estado=needs_selection --con-nit
 */
class DejarComoEstaCommand extends Command
{
    protected $signature = 'crm:dejar-como-esta
        {--estado= : enrichment_status de las empresas a cerrar (failed, needs_selection, pending)}
        {--con-nit : Solo las que YA tienen NIT (las demas no se tocan)}
        {--limite=0 : Maximo de empresas (0 = todas)}
        {--dry-run : Solo mostrar que se haria}';

    protected $description = 'Cierra un lote de empresas: si tienen NIT se enriquecen por el, si no quedan como estan';

    public function handle(EnriquecerEmpresaService $service): int
    {
        $estado = trim((string) $this->option('estado'));
        $conNit = (bool) $this->option('con-nit');
        $limite = (int) $this->option('limite');
        $dryRun = (bool) $this->option('dry-run');

        if ($estado === '') {
            $this->error('Falta --estado (failed, needs_selection, pending).');

            return self::FAILURE;
        }

        $query = Entidad::query()
            ->whereNull('deleted_at')
            ->where('enrichment_status', $estado)
            ->orderBy('id');

        if ($conNit) {
            $query->where(function ($q): void {
                $q->where(function ($q): void {
                    $q->whereNotNull('identificacion')->where('identificacion', '<>', '');
                })->orWhere(function ($q): void {
                    $q->whereNotNull('nit')->where('nit', '<>', '');
                });
            });
        }

        if ($limite > 0) {
            $query->limit($limite);
        }

        $entidades = $query->get();

        if ($entidades->isEmpty()) {
            $this->info("No hay empresas en estado \"{$estado}\".");

            return self::SUCCESS;
        }

        $this->info(sprintf('Cerrando %d empresa(s) del estado "%s"...', $entidades->count(), $estado));

        if ($dryRun) {
            foreach ($entidades as $entidad) {
                $this->line(sprintf(
                    '  #%d %s%s',
                    $entidad->id,
                    $entidad->nombre,
                    $entidad->identificacion ? ' (NIT '.$entidad->identificacion.')' : '',
                ));
            }

            $this->warn('DRY-RUN: nada se modificó.');

            return self::SUCCESS;
        }

        $enriquecidas = 0;
        $saltadas = 0;
        $fallidas = 0;

        foreach ($entidades as $entidad) {
            $result = $service->dejarComoEsta($entidad->id);

            if ($result->status === ServiceResultStatus::Enriched) {
                $enriquecidas++;
                $this->line(sprintf('  ✓ #%d %s', $entidad->id, $entidad->nombre));
            } elseif ($result->status === ServiceResultStatus::Skipped) {
                $saltadas++;
                $this->line(sprintf('  · #%d %s (queda como está)', $entidad->id, $entidad->nombre));
            } else {
                $fallidas++;
                $this->warn(sprintf('  ✗ #%d %s (%s)', $entidad->id, $entidad->nombre, $result->status->value));
            }
        }

        $this->newLine();
        $this->info('  Enriquecidas por su NIT: '.$enriquecidas);
        $this->info('  Quedan como están:       '.$saltadas);
        $this->info('  Con error:                '.$fallidas);

        return $fallidas > 0 ? self::FAILURE : self::SUCCESS;
    }
}
