<?php

namespace App\Console\Commands;

use App\Frio\Models\FrioCampania;
use App\Frio\Services\PlanificadorEnviosService;
use Illuminate\Console\Command;

/**
 * Plans the cold campaigns: it splits the audience into groups.
 *
 * A group is a cohort of contacts that enters the sequence together: each
 * step is relative to the group's start (day 0, 2, 5, 7, 9), so the whole
 * group moves with the same rhythm. Two groups work in parallel and, when
 * they finish, the next one starts.
 *
 * The groups are filled at random: the companies that enter the sequence
 * first are not always the same ones.
 */
class PlanificarCampanasCommand extends Command
{
    protected $signature = 'crm:frio-planificar
        {--campana= : The code of the campaign (empty = all the active ones)}
        {--grupo=900 : How many contacts per group}
        {--en-vuelo=2 : How many groups work in parallel}
        {--inicio= : The start date of the group (default: today)}
        {--simular : Report what would happen without writing}';

    protected $description = 'Divide la audiencia de las campañas en grupos que entran a la secuencia juntos';

    public function __construct(
        private readonly PlanificadorEnviosService $planificador,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $consulta = FrioCampania::query();

        if ($codigo = trim((string) $this->option('campana'))) {
            // A campaign asked for by name is planned even if it is asleep:
            // that is how the pilot is armed the day before its start.
            $consulta->where('codigo', $codigo);
        } else {
            // WITHOUT a name, only the campaigns that are ACTIVE are
            // planned. An asleep campaign with its audience already
            // grouped is a loaded gun: the day someone presses "Activar",
            // thousands of emails go out in one morning.
            $consulta->where('activa', true);
        }

        $campanas = $consulta->orderBy('codigo')->get();

        if ($campanas->isEmpty()) {
            $this->error('No hay campañas.');

            return self::FAILURE;
        }

        $tamano = max(1, (int) $this->option('grupo'));
        $enVuelo = max(1, (int) $this->option('en-vuelo'));
        $inicio = $this->option('inicio') ? now()->parse($this->option('inicio'))->startOfDay() : null;

        foreach ($campanas as $campania) {
            $pendientes = $campania->suscriptores()
                ->whereNull('grupo_id')
                ->where('estado', 'activo')
                ->count();

            if ($pendientes === 0) {
                $this->line("  {$campania->codigo}: sin pendientes.");

                continue;
            }

            if ($this->option('simular')) {
                $grupos = (int) ceil($pendientes / $tamano);
                $this->line("  {$campania->codigo}: {$pendientes} pendientes -> {$grupos} grupo(s) de {$tamano} (en vuelo: {$enVuelo}).");

                continue;
            }

            $grupos = $inicio !== null
                ? $this->planificador->crearGrupos($campania, $tamano, $inicio)
                : $this->planificador->mantenerGrupos($campania, $enVuelo, $tamano);

            $resumen = collect($grupos)
                ->map(fn (int $total, int $numero) => "#{$numero}: {$total}")
                ->implode(', ');

            $this->info("  {$campania->codigo}: grupos -> {$resumen}");
        }

        return self::SUCCESS;
    }
}
