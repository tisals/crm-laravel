<?php

namespace App\Console\Commands;

use App\Frio\Jobs\EnviarComunicadoFrioJob;
use App\Frio\Models\FrioCampania;
use App\Frio\Services\PlanificadorEnviosService;
use Illuminate\Console\Command;

/**
 * The engine: picks the emails that go out today and queues them.
 *
 * The rules it obeys:
 *
 *   - The cap is per ACCOUNT (900/day for a Hostinger plan that allows
 *     1.000), and each tenant has its own account.
 *   - The accounts rotate (day 0 the first, day 1 the second, day 2 the
 *     first again), so an account only sends on the days of its slot. With
 *     a single account it sends every day.
 *   - The sends are picked at random inside the eligible pool, and a
 *     company never gets two emails on the same day.
 *   - The groups are in flight: two at a time, each one receiving its five
 *     emails (day 0, 2, 5, 7, 9).
 */
class EnviarComunicadosFrioCommand extends Command
{
    protected $signature = 'crm:frio-enviar
        {--campana= : Only this campaign (by code)}
        {--simular : Report what would go out without sending}';

    protected $description = 'Envía los correos de las campañas de contacto frío que hoy tocan (respeta el tope por cuenta y día)';

    public function __construct(
        private readonly PlanificadorEnviosService $planificador,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $consulta = FrioCampania::query()->where('activa', true);

        if ($codigo = trim((string) $this->option('campana'))) {
            $consulta->where('codigo', $codigo);
        }

        $campanias = $consulta->with('cuentaCorreo')->orderBy('codigo')->get();

        if ($campanias->isEmpty()) {
            $this->info('No hay campañas activas.');

            return self::SUCCESS;
        }

        // The rotation is over the accounts of the ACTIVE campaigns: with
        // one account it sends every day; with two, they alternate.
        $cuentas = $campanias->pluck('cuentaCorreo')->filter()->unique('id')->values();
        $totalCuentas = $cuentas->count();

        $enviados = 0;

        foreach ($campanias as $campania) {
            $cuenta = $campania->cuentaCorreo;

            if ($cuenta === null || ! $cuenta->estaConfigurada()) {
                $this->warn("  {$campania->codigo}: sin cuenta de correo lista.");

                continue;
            }

            if (! $this->planificador->laCuentaMandaHoy($cuenta, $totalCuentas)) {
                $this->line("  {$campania->codigo}: hoy le toca a otra cuenta.");

                continue;
            }

            $usados = $this->planificador->cuotaUsada($cuenta);
            $restante = (int) $cuenta->tope_diario - $usados;

            if ($restante <= 0) {
                $this->line("  {$campania->codigo}: ya se usaron los {$cuenta->tope_diario} de hoy.");

                continue;
            }

            $elegibles = $this->planificador->elegibles($campania, $restante);

            $this->line("  {$campania->codigo}: {$elegibles->count()} a enviar (cuota {$usados}/{$cuenta->tope_diario}).");

            foreach ($elegibles as $suscriptor) {
                if ($this->option('simular')) {
                    continue;
                }

                EnviarComunicadoFrioJob::dispatch($suscriptor->id, (int) $suscriptor->proximo_paso_id);
                $enviados++;
            }
        }

        if (! $this->option('simular')) {
            $this->info("Correos encolados: {$enviados}.");
        }

        return self::SUCCESS;
    }
}
