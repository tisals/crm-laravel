<?php

namespace App\Console\Commands;

use App\Frio\Services\ClasificarAreaTicService;
use App\Models\Entidad;
use Illuminate\Console\Command;

/**
 * Derives whether each company has a technology (TIC) area.
 *
 * There is no public source that says it, so this is a SIGNAL: 'si' when
 * the company's own activity is IT or one of its contacts holds a TIC role,
 * 'desconocido' otherwise. Only a person can confirm the absence of an
 * area, and the directory lets them.
 *
 * It has to run AFTER the enrichment: the activity (CIIU) is what tells.
 */
class ClasificarAreaTicCommand extends Command
{
    protected $signature = 'crm:frio-clasificar-area-tic
        {--forzar : Reclassify the entities that already have a value}
        {--limit=0 : How many to process (0 = all)}';

    protected $description = 'Deduce si cada empresa tiene area de TIC (para el piloto de contacto frío)';

    public function __construct(
        private readonly ClasificarAreaTicService $clasificador,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $consulta = Entidad::query()->where('enrichment_status', 'enriched');

        if (! $this->option('forzar')) {
            $consulta->whereNull('area_tic');
        }

        $limite = (int) $this->option('limit');

        if ($limite > 0) {
            $consulta->limit($limite);
        }

        $conTic = 0;
        $sinTic = 0;
        $total = 0;

        $consulta->orderBy('id')->chunk(200, function ($entidades) use (&$conTic, &$sinTic, &$total): void {
            foreach ($entidades as $entidad) {
                $total++;

                $valor = $this->clasificador->clasificar($entidad);

                if ($entidad->area_tic !== $valor) {
                    $entidad->area_tic = $valor;
                    $entidad->save();
                }

                if ($valor === ClasificarAreaTicService::SI) {
                    $conTic++;
                } else {
                    $sinTic++;
                }
            }
        });

        $this->info("Clasificadas: {$total} (con area de TIC: {$conTic}, sin evidencia: {$sinTic}).");

        return self::SUCCESS;
    }
}
