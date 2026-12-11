<?php

namespace App\Console\Commands;

use App\Frio\Models\FrioCampania;
use App\Frio\Models\FrioCuentaCorreo;
use App\Frio\Models\FrioSuscriptor;
use App\Frio\Services\PlanCampanaService;
use App\Frio\Services\ProyeccionEnviosService;
use Carbon\Carbon;
use Illuminate\Console\Command;

/**
 * Sets the rhythm of a cold campaign.
 *
 * A campaign sends its steps with a wait between them (5 days, 7 days, 9
 * days...). A pilot that has to close in days instead of weeks needs those
 * waits shortened, and the shortening belongs to the CAMPAIGN, not to a
 * rewrite of its sequence.
 *
 * The plan says how many working days between the steps and in which date
 * the first step that still has people waiting goes out. From there the
 * ladder follows one step at a time, and the weekend is skipped without
 * counting as a day:
 *
 *   crm:frio-plan --campana=TIS-200 --cada=1 --inicio=2026-12-10
 *     paso 3 -> 10-dic, paso 4 -> 11-dic, paso 5 -> 14-dic
 *
 * The people who are waiting are reprogrammed with the ladder, because the
 * pending dates were already written (the 15th, the 17th) and the engine
 * waits for them.
 *
 * The tool prints the PROJECTION of the days, not only who is waiting
 * right now: the ones that receive the second email today are waiting for
 * the third one tomorrow, and that is the number that has to fit in the
 * daily budget of the mailboxes.
 */
class PlanFrioCommand extends Command
{
    protected $signature = 'crm:frio-plan
        {--campana= : The code of the campaign (TIS-200, TIS-PILOTO...)}
        {--cada= : Working days between the steps (1 to 30); empty turns the plan off}
        {--inicio= : The date of the first step that still has people waiting (today by default)}
        {--orden-ancla= : The order of that step inside the sequence (it is found by default)}
        {--simular : Shows what would happen without writing anything}';

    protected $description = 'Fija el ritmo de una campana de contacto frio: cada cuantos dias habiles van sus pasos';

    public function handle(PlanCampanaService $servicio, ProyeccionEnviosService $proyeccion): int
    {
        $codigo = $this->option('campana');

        $campania = $codigo
            ? FrioCampania::where('codigo', $codigo)->first()
            : null;

        if ($campania === null) {
            $this->error($codigo
                ? "No hay ninguna campana con el codigo '{$codigo}'."
                : 'Hay que decir la campana: --campana=TIS-200');

            return self::FAILURE;
        }

        $cada = $this->option('cada');

        if ($cada === null || $cada === '') {
            $this->info("{$campania->codigo}: ".(($campania->intervalo_dias)
                ? "cada {$campania->intervalo_dias} dia(s) habil(es) desde {$campania->plan_fecha_inicio}"
                : 'sin plan (manda la espera de cada paso)'));

            $this->mostrarEscalera($servicio->escalera($campania));
            $this->mostrarProyeccion($campania, $proyeccion);

            return self::SUCCESS;
        }

        $cada = (int) $cada;

        if ($cada < 1 || $cada > 30) {
            $this->error('El intervalo tiene que estar entre 1 y 30 dias habiles.');

            return self::FAILURE;
        }

        $inicio = $this->option('inicio')
            ? Carbon::parse($this->option('inicio'))
            : null;

        $ancla = $this->option('orden-ancla') !== null
            ? (int) $this->option('orden-ancla')
            : null;

        if ($this->option('simular')) {
            $escalera = $servicio->escaleraCon($campania, $cada, $inicio ?? now(), $ancla);

            $this->info("SIMULACION de {$campania->codigo}: cada {$cada} dia(s) habil(es) desde ".(($inicio ?? now())->format('Y-m-d')));
            $this->mostrarEscalera($escalera);
            $this->mostrarProyeccion($campania, $proyeccion, $cada, $inicio ?? now(), $ancla);

            return self::SUCCESS;
        }

        $escalera = $servicio->activar($campania, $cada, $inicio, $ancla);

        $this->info("Plan de {$campania->codigo} activado: cada {$cada} dia(s) habil(es).");
        $this->mostrarEscalera($escalera);
        $this->mostrarProyeccion($campania->fresh(), $proyeccion);

        return self::SUCCESS;
    }

    /**
     * The ladder: the step and the date it goes out.
     *
     * @param  array<int, array{paso_id: int, orden: int, asunto: string, fecha: ?string}>  $escalera
     */
    private function mostrarEscalera(array $escalera): void
    {
        if ($escalera === []) {
            return;
        }

        $this->line('');
        $this->line('  Paso  Fecha        Espera');
        $this->line('  ----  -----------  -------------------------');

        foreach ($escalera as $paso) {
            $this->line(sprintf(
                '  #%-4s %-12s %s',
                $paso['orden'],
                $paso['fecha'] ?? '-',
                $paso['asunto']
            ));
        }
    }

    /**
     * The volume of every day: how many people go out and in which step.
     *
     * @param  array<int, array{fecha: string, personas: int, pasos: array<int, int>}>|null  $dias
     */
    private function mostrarProyeccion(
        FrioCampania $campania,
        ProyeccionEnviosService $proyeccion,
        ?int $cada = null,
        ?Carbon $inicio = null,
        ?int $ancla = null,
    ): void {
        $dias = $cada !== null
            ? $proyeccion->proyectarCon($campania, $cada, $inicio ?? now(), $ancla)
            : $proyeccion->proyectar($campania);

        if ($dias === []) {
            return;
        }

        $buzones = FrioCuentaCorreo::where('activa', true)->count();

        $this->line('');
        $this->line('  Dia          Personas  Pasos');
        $this->line('  ------------  --------  ---------------------------');

        foreach ($dias as $dia) {
            $pasos = collect($dia['pasos'])
                ->map(fn (int $n, int $orden) => "#{$orden} ({$n})")
                ->implode(', ');

            $this->line(sprintf(
                '  %-12s %-8s %s',
                $dia['fecha'],
                $dia['personas'],
                $pasos
            ));
        }

        if ($buzones > 0) {
            $mayor = max(array_column($dias, 'personas'));
            $porBuzon = (int) ceil($mayor / $buzones);

            $this->line('');
            $this->line("  Con {$buzones} buzon(es) el dia mas pesado son {$porBuzon} por buzon (el tope del proveedor es 100/dia).");
        }
    }
}
