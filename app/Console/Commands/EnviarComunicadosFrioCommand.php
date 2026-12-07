<?php

namespace App\Console\Commands;

use App\Frio\Jobs\EnviarComunicadoFrioJob;
use App\Frio\Models\FrioCampania;
use App\Frio\Services\LatidoMotorFrio;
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
        private readonly LatidoMotorFrio $latido,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $codigo = $this->enviar();

        // The mark of this round: the ONLY honest proof that the engine is
        // alive (the pre-flight reads it). It is left at the END of a round
        // that finished well, so a round that fails does not renew it: a
        // broken engine stops giving signs of life and the gate notices.
        //
        // A simulation is not a round of the engine: it must not pass for
        // one.
        if (! $this->option('simular')) {
            $this->latido->registrar();
        }

        return $codigo;
    }

    private function enviar(): int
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

            // The calendar: nothing goes out on a Saturday, a Sunday or a
            // holiday, and nothing goes out outside the sending window.
            if (! $this->planificador->dentroDeLaJornada($cuenta)) {
                $this->line("  {$campania->codigo}: fuera de la jornada de envío (o hoy no es día hábil).");

                continue;
            }

            $usados = $this->planificador->cuotaUsada($cuenta);

            // The cap is a RATE, not a batch: the allowance grows with the
            // minutes of the day that went by, so the 900 of the day leave
            // spread over the window (one every ~32 seconds) instead of
            // all at once at the beginning of the morning.
            $permitidos = $this->planificador->permitidosAhora($cuenta);
            $restante = $permitidos - $usados;

            // The accumulated allowance CANNOT be dumped in one round: the
            // mail provider has a limit of its own (Hostinger answers 451
            // "Ratelimit exceeded" past ~100 per hour). On 2026-12-07 the
            // engine came back from a window that had already run 106
            // minutes and sent 187 emails at once: the account was rate
            // limited and the rest of the campaign failed. A round sends
            // what the window allowed in the minute that went by.
            $restante = min($restante, $this->planificador->permitidosPorMinuto($cuenta));

            if ($restante <= 0) {
                $this->line("  {$campania->codigo}: la tasa todavía no da más (enviados {$usados}, permitidos {$permitidos}).");

                continue;
            }

            $elegibles = $this->planificador->elegibles($campania, $restante);

            $this->line("  {$campania->codigo}: {$elegibles->count()} a enviar (cuota {$usados}/{$permitidos} permitidos hoy, tope {$cuenta->tope_diario}).");

            foreach ($elegibles as $suscriptor) {
                // The step that is waiting for THIS subscriber: it may
                // not exist any more, or it may not apply to it (the
                // authorization of a company). Dispatching the raw
                // `proximo_paso_id` would queue a message that was
                // removed from the campaign.
                $paso = $this->planificador->pasoPendiente($campania, $suscriptor);

                if ($paso === null) {
                    // The sequence of this subscriber is over.
                    $suscriptor->proximo_envio_at = null;
                    $suscriptor->save();

                    continue;
                }

                if ($this->option('simular')) {
                    $this->line("    {$suscriptor->id} -> paso {$paso->orden}: {$paso->asunto}");

                    continue;
                }

                EnviarComunicadoFrioJob::dispatch($suscriptor->id, (int) $paso->id);
                $enviados++;
            }
        }

        if (! $this->option('simular')) {
            $this->info("Correos encolados: {$enviados}.");
        }

        return self::SUCCESS;
    }
}
