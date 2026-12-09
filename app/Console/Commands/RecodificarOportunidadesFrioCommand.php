<?php

namespace App\Console\Commands;

use App\Frio\Models\FrioCampania;
use App\Frio\Services\CrearOportunidadFrioService;
use Illuminate\Console\Command;
use Modules\CRM\Models\Oportunidad;
use Modules\CRM\Models\Pipeline;

/**
 * Re-codes the cold pipeline rows with their own simple code.
 *
 * The first load of the base minted an offer code (`GC-{SS}-{YYYY}-{NNN}`)
 * for every cold contact, and that code belongs to the OFFER. A cold row
 * has no `detalle_oportunidad`: it is not a quote.
 *
 * Fixing the codes also gives the offer numbering back: the counter is
 * computed from the codes that exist, so once the cold rows stop wearing a
 * GC code, the next real offer gets the number it should have.
 */
class RecodificarOportunidadesFrioCommand extends Command
{
    protected $signature = 'crm:frio-recodificar
        {--campana=TIS : The code of the campaign}
        {--dry-run : Report what would change without writing}';

    protected $description = 'Cambia el codigo de las oportunidades de contacto frio al codigo simple de la campana (el GC es de la oferta)';

    public function __construct(
        private readonly CrearOportunidadFrioService $creador,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $campania = FrioCampania::where('codigo', $this->option('campana'))->first();

        if ($campania === null) {
            $this->error('No existe la campaña con el código "'.$this->option('campana').'".');

            return self::FAILURE;
        }

        $pipeline = Pipeline::where('codigo', 'FRIO_TIS')->first();

        if ($pipeline === null) {
            $this->error('No existe el pipeline FRIO_TIS.');

            return self::FAILURE;
        }

        $oportunidades = Oportunidad::where('pipeline_id', $pipeline->id)
            ->where('codigo', 'like', 'GC-%')
            ->orderBy('id')
            ->get();

        if ($oportunidades->isEmpty()) {
            $this->info('No hay oportunidades con código de oferta en la campaña.');

            return self::SUCCESS;
        }

        $cambiados = 0;

        foreach ($oportunidades as $oportunidad) {
            $codigo = $this->creador->codigo($campania, (int) $oportunidad->id);

            if ($oportunidad->codigo === $codigo) {
                continue;
            }

            $cambiados++;

            if ($this->option('dry-run')) {
                continue;
            }

            $oportunidad->codigo = $codigo;
            $oportunidad->save();
        }

        $this->info("Oportunidades recodificadas: {$cambiados} de {$oportunidades->count()}.");

        if (! $this->option('dry-run') && $cambiados > 0) {
            $this->line('  El siguiente número de oferta vuelve al que corresponde (el contador se calcula sobre los códigos que existen).');
        }

        return self::SUCCESS;
    }
}
