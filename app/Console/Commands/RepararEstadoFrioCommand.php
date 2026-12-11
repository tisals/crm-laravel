<?php

namespace App\Console\Commands;

use App\Frio\Models\FrioCampania;
use App\Frio\Services\ReparadorEstadoFrioService;
use Illuminate\Console\Command;

/**
 * Completes the advance of the subscribers whose sequence stopped half-way.
 *
 * The sending job sends the email, records the event and THEN advances the
 * step. If it dies between those two things (a worker running a stale
 * code, an outage) the email went out and the subscriber stayed in the old
 * step: the engine finds it due and sends the same email again, one day
 * later, to a person who already got it.
 *
 * The engine does this by itself at the start of every round. This command
 * is for the case where the engine is off (a campaign that is not active,
 * a machine that was down) and the state has to be fixed by hand.
 *
 * Usage:
 *   crm:frio-reparar-estado --campana=TIS-200
 */
class RepararEstadoFrioCommand extends Command
{
    protected $signature = 'crm:frio-reparar-estado
        {--campana= : The code of the campaign (the active ones by default)}
        {--margen=5 : The minutes a job in flight is respected (it is not touched)}';

    protected $description = 'Repara los suscriptores que quedaron a medias (el correo salio pero el paso no avanzo)';

    public function handle(ReparadorEstadoFrioService $reparador): int
    {
        $codigo = $this->option('campana');

        $consulta = FrioCampania::query();

        if ($codigo) {
            $consulta->where('codigo', $codigo);
        } else {
            $consulta->where('activa', true);
        }

        $campanias = $consulta->get();

        if ($campanias->isEmpty()) {
            $this->error($codigo
                ? "No hay ninguna campana con el codigo '{$codigo}'."
                : 'No hay campanas activas.');

            return self::FAILURE;
        }

        $margen = max(0, (int) $this->option('margen'));
        $total = 0;

        foreach ($campanias as $campania) {
            $reparados = $reparador->reparar($campania, $margen);
            $total += count($reparados);

            $this->line("  {$campania->codigo}: ".count($reparados).' suscriptor(es) reparados.');

            foreach ($reparados as $id) {
                $this->line("    #{$id}");
            }
        }

        $this->newLine();
        $this->info($total.' suscriptor(es) a medias reparados.');

        return self::SUCCESS;
    }
}
