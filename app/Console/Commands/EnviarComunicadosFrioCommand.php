<?php

namespace App\Console\Commands;

use App\Frio\Jobs\EnviarComunicadoFrioJob;
use App\Frio\Models\FrioCampania;
use App\Frio\Models\FrioCuentaCorreo;
use App\Frio\Models\FrioEvento;
use App\Frio\Services\LatidoMotorFrio;
use App\Frio\Services\PlanificadorEnviosService;
use App\Frio\Services\ReparadorEstadoFrioService;
use Carbon\Carbon;
use Illuminate\Console\Command;

/**
 * The engine: picks the emails that go out today and queues them.
 *
 * The rules it obeys:
 *
 *   - The cap of the PROVIDER is per MAILBOX (Hostinger: 100/day), so
 *     several mailboxes are several budgets and the day is distributed
 *     among them. The rotation of one account per day (the old rule) kept
 *     the daily ceiling at ONE mailbox's budget no matter how many
 *     mailboxes there were: with nine mailboxes it sent 100/day, not 900.
 *   - The cap of the CAMPAIGN is the ceiling of the day (900 when there
 *     are nine mailboxes) and each mailbox has its own (100/day).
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
        private readonly ReparadorEstadoFrioService $reparador,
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

        // The accounts of the day. The limit of the PROVIDER is per MAILBOX
        // (Hostinger: 100/day), so several mailboxes are several budgets and
        // the day is distributed among them. The old rotation (one account
        // per day) kept the daily ceiling at ONE mailbox's budget no matter
        // how many mailboxes there were: with nine mailboxes it sent
        // 100/day, not 900. The rotation now only sets the ORDER.
        $cuentas = FrioCuentaCorreo::where('activa', true)
            ->get()
            ->filter(fn (FrioCuentaCorreo $cuenta) => $cuenta->estaConfigurada())
            ->sortBy(fn (FrioCuentaCorreo $cuenta) => (int) $cuenta->rotacion)
            ->values();

        if ($cuentas->isEmpty()) {
            $this->warn('No hay cuentas de correo listas.');

            return self::SUCCESS;
        }

        $enviados = 0;

        // The instant of THIS round: one for the whole round.
        //
        // The clock is asked once, here: if each account asks at its own
        // moment, two accounts of the same round can read the two sides of
        // the minute the allowance rounds to, and then only the first one
        // gets to send. That is what left the second mailbox of the day
        // silent: the engine runs at :30 and the allowance used to flip
        // exactly there.
        $momento = now();

        // The instant of the last round: the allowance that grew since then
        // is what this round may send (the rounds come every three minutes,
        // and measuring against a single minute threw away half of the pace).
        $ultimoLatido = $this->latido->ultimoLatido();
        $desdeLaUltimaRonda = $ultimoLatido
            ? Carbon::createFromTimestamp($ultimoLatido)
            : $momento->copy()->subMinute();

        foreach ($campanias as $campania) {
            // The subscribers whose sequence stopped half-way (a job that
            // died between the send and the advance): the engine finds them
            // due and sends the SAME email again, one day later, to a
            // person who already got it. The repair completes the advance
            // that the job could not do.
            if (! $this->option('simular')) {
                $reparados = $this->reparador->reparar($campania);

                if ($reparados !== []) {
                    $this->line("  {$campania->codigo}: ".count($reparados).' suscriptor(es) a medias reparados.');
                }
            }

            // The ceiling of the day is the CAMPAIGN's (900 when there are
            // nine mailboxes); each mailbox has its own (100/day).
            $quedaCampana = (int) $campania->tope_diario - $this->enviadosHoy($campania);

            if ($quedaCampana <= 0) {
                $this->line("  {$campania->codigo}: ya se cumplio el tope del dia ({$campania->tope_diario}).");

                continue;
            }

            foreach ($cuentas as $cuenta) {
                if ($quedaCampana <= 0) {
                    break;
                }

                // The calendar: nothing goes out on a Saturday, a Sunday or
                // a holiday, and nothing goes out outside the sending
                // window (the window is the account's own).
                if (! $this->planificador->dentroDeLaJornada($cuenta, $momento)) {
                    $this->line("  {$campania->codigo} / {$cuenta->nombre}: fuera de la jornada de envío (o hoy no es día hábil).");

                    continue;
                }

                $usados = $this->planificador->cuotaUsada($cuenta, $momento);

                // The cap is a RATE, not a batch: the allowance grows with the
                // minutes of the day that went by, so the 900 of the day leave
                // spread over the window (one every ~32 seconds) instead of
                // all at once at the beginning of the morning.
                $permitidos = $this->planificador->permitidosAhora($cuenta, $momento);
                $restante = $permitidos - $usados;

                // The accumulated allowance CANNOT be dumped in one round: the
                // mail provider has a limit of its own (Hostinger answers 451
                // "Ratelimit exceeded" past 100 per DAY). On 2026-12-07 the
                // engine came back from a window that had already run 106
                // minutes and sent 187 emails at once: the account was rate
                // limited and the rest of the campaign failed.
                //
                // A round sends what the allowance GREW since the last
                // round: the rounds come every three minutes (the scheduler
                // drifts), and measuring against a single minute threw away
                // half of the pace (30/hour configured, 10/hour real), so a
                // campaign that had to close inside its window could not.
                $restante = min(
                    $restante,
                    $this->planificador->permitidosPorRonda($cuenta, $desdeLaUltimaRonda, $momento),
                    $quedaCampana,
                );

                if ($restante <= 0) {
                    $this->line("  {$campania->codigo} / {$cuenta->nombre}: la tasa todavia no da mas (enviados {$usados}, permitidos {$permitidos}).");

                    continue;
                }

                $elegibles = $this->planificador->elegibles($campania, $restante);

                $this->line("  {$campania->codigo} / {$cuenta->nombre}: {$elegibles->count()} a enviar (cuota {$usados}/{$permitidos} permitidos hoy, tope {$campania->tope_diario}/dia).");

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

                    EnviarComunicadoFrioJob::dispatch($suscriptor->id, (int) $paso->id, $cuenta->id);
                    $enviados++;
                }

                $quedaCampana -= $elegibles->count();
            }
        }

        if (! $this->option('simular')) {
            $this->info("Correos encolados: {$enviados}.");
        }

        return self::SUCCESS;
    }

    /**
     * How many emails the campaign already sent today.
     *
     * It is the ceiling of the day of the CAMPAIGN (900 when there are nine
     * mailboxes), and it is counted with the events of the campaign: the
     * quota of the account is shared by every campaign that uses it.
     */
    private function enviadosHoy(FrioCampania $campania): int
    {
        return FrioEvento::where('campania_id', $campania->id)
            ->where('evento', FrioEvento::CORREO_ENVIADO)
            ->where('ts', '>=', now()->startOfDay())
            ->count();
    }
}
