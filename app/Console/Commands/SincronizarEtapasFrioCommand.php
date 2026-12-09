<?php

namespace App\Console\Commands;

use App\Frio\Models\FrioCampania;
use App\Frio\Models\FrioEvento;
use App\Frio\Models\FrioPaso;
use App\Frio\Models\FrioSuscriptor;
use Illuminate\Console\Command;
use Modules\CRM\Models\Oportunidad;
use Modules\CRM\Models\PipelineEtapa;

/**
 * Puts the opportunities back where the campaign says they are.
 *
 * The kanban of the pipeline is the trace of the campaign: a company
 * whose email went out has to be in the "Enviado" column. The job moves
 * the opportunity when it sends; this command reconciles the ones that
 * were left behind (a job that failed between the send and the move, a
 * campaign that was armed before the move existed).
 *
 * It never goes BACKWARDS: a company that already registered to the
 * diagnostic stays in its stage.
 */
class SincronizarEtapasFrioCommand extends Command
{
    protected $signature = 'crm:frio-sincronizar-etapas
        {--campana= : Only this campaign (by code; empty = all the ones with steps)}
        {--simular : Report what would move without writing anything}';

    protected $description = 'Pone las oportunidades de la campaña en la etapa que les corresponde';

    public function handle(): int
    {
        $simular = (bool) $this->option('simular');

        $consulta = FrioCampania::query()->whereHas('pasos');

        if ($codigo = trim((string) $this->option('campana'))) {
            $consulta->where('codigo', $codigo);
        }

        $total = 0;

        foreach ($consulta->orderBy('codigo')->get() as $campania) {
            $movidas = $this->sincronizar($campania, $simular);
            $total += $movidas;

            $this->line("  {$campania->codigo}: {$movidas} oportunidades movidas.");
        }

        $this->newLine();
        $this->info($simular
            ? "Simulación: {$total} oportunidades se moverían."
            : "Oportunidades movidas: {$total}.");

        return self::SUCCESS;
    }

    private function sincronizar(FrioCampania $campania, bool $simular): int
    {
        if ($campania->pipeline_id === null) {
            return 0;
        }

        $etapas = PipelineEtapa::where('pipeline_id', $campania->pipeline_id)
            ->orderBy('orden')
            ->get()
            ->keyBy('nombre');

        if ($etapas->isEmpty()) {
            return 0;
        }

        // The steps that were sent, and the stage they leave the company in.
        $enviados = FrioEvento::query()
            ->where('frio_evento.campania_id', $campania->id)
            ->where('frio_evento.evento', FrioEvento::CORREO_ENVIADO)
            ->join('frio_paso', 'frio_paso.id', '=', 'frio_evento.paso_id')
            ->join('frio_suscriptor', 'frio_suscriptor.id', '=', 'frio_evento.suscriptor_id')
            ->select([
                'frio_suscriptor.id as suscriptor_id',
                'frio_suscriptor.entidad_id',
                'frio_paso.etapa_destino',
                'frio_paso.orden as paso_orden',
            ])
            ->orderBy('frio_paso.orden')
            ->get();

        $movidas = 0;

        foreach ($enviados as $enviado) {
            $destino = $etapas->get($enviado->etapa_destino);

            if ($destino === null) {
                continue;
            }

            $oportunidad = Oportunidad::where('entidad_id', $enviado->entidad_id)
                ->where('pipeline_id', $campania->pipeline_id)
                ->orderBy('id')
                ->first();

            if ($oportunidad === null) {
                continue;
            }

            $actual = $etapas->get(PipelineEtapa::find($oportunidad->pipeline_etapa_id)?->nombre);

            // It never goes backwards.
            if ($actual !== null && (int) $actual->orden >= (int) $destino->orden) {
                continue;
            }

            $movidas++;

            if ($simular) {
                continue;
            }

            $oportunidad->pipeline_etapa_id = $destino->id;
            $oportunidad->save();
        }

        return $movidas;
    }
}
