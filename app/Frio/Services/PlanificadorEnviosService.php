<?php

namespace App\Frio\Services;

use App\Frio\Models\FrioCampania;
use App\Frio\Models\FrioCuentaCorreo;
use App\Frio\Models\FrioEnvioDiario;
use App\Frio\Models\FrioEvento;
use App\Frio\Models\FrioGrupo;
use App\Frio\Models\FrioPaso;
use App\Frio\Models\FrioSuscriptor;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The plan of the cold campaigns.
 *
 * Three rules, from the plan:
 *
 *   1. **Groups**: the audience enters the sequence in cohorts. Each step
 *      is relative to the group's start (day 0, 2, 5, 7, 9), so the whole
 *      group moves with the same rhythm. Two groups work in parallel and,
 *      when they finish, the next one starts.
 *
 *   2. **The cap is per account, per day** (900 for a Hostinger plan that
 *      allows 1.000). Each tenant has its own account, so the cap is per
 *      tenant.
 *
 *   3. **The rotation**: the accounts alternate (day 0 the first, day 1
 *      the second, day 2 the first again), so an account only sends on the
 *      days of its slot.
 *
 * The sends are picked at random inside the eligible pool: a company must
 * not always get its email first.
 */
class PlanificadorEnviosService
{
    /**
     * How many times a day the engine tries a subscriber whose copy has a
     * hole (the contact has no name, it has no address).
     *
     * The message does not go out and the subscriber stays in the pool, so
     * without a limit the engine queues a job for it every round (every
     * two minutes) for the rest of the day, and the queue grows for
     * nothing. Three attempts: enough for the data to be fixed while the
     * campaign runs, and not a job every two minutes.
     */
    public const INTENTOS_MAXIMOS_POR_DIA = 3;

    /**
     * The origin of the day index used by the rotation.
     */
    private const ORIGEN_ROTACION = '2020-01-01';

    public function __construct(
        private readonly CalendarioLaboralService $calendario,
        private readonly PlanCampanaService $plan,
    ) {}

    /**
     * Keeps a number of groups in flight.
     *
     * The plan works with TWO groups in parallel, each one receiving its
     * five emails (day 0, 2, 5, 7, 9), and when they finish the next ones
     * start. The daily cap of the account (900) is what staggers them: on
     * a day only one group can be served, so the other one goes the next
     * day, and the x/y pattern of the plan emerges on its own.
     *
     * The groups are filled at random: the companies that enter the
     * sequence first are not always the same ones.
     *
     * @return array<int, int> the number of subscribers per group
     */
    public function mantenerGrupos(FrioCampania $campania, int $enVuelo = 2, int $tamano = 900): array
    {
        // A group is alive until its last step (day 9) has been sent. The
        // days are WORKING days: a group that started on a Friday is still
        // alive nine working days later (a fortnight and a half of
        // calendar days), not nine calendar days.
        $vivos = FrioGrupo::where('campania_id', $campania->id)
            ->where('inicio_at', '>=', $this->calendario->restarHabiles(now()->startOfDay(), 9))
            ->count();

        if ($vivos >= $enVuelo) {
            return [];
        }

        $ultimo = FrioGrupo::where('campania_id', $campania->id)
            ->orderBy('inicio_at', 'desc')
            ->orderBy('numero', 'desc')
            ->first();

        // The next pair starts when the previous one finished its rhythm.
        $inicio = $ultimo !== null
            ? $this->calendario->sumarHabiles($ultimo->inicio_at, 9)
            : $this->calendario->siguienteHabil(now());

        if ($inicio->isPast()) {
            $inicio = $this->calendario->siguienteHabil(now());
        }

        $grupos = [];

        // One group per free slot: the next pair starts when the previous
        // one finished its rhythm, NOT all at once (that would put the
        // whole audience in the sequence on day 0 and break the plan).
        for ($i = $vivos; $i < $enVuelo; $i++) {
            $grupos += $this->crearGrupos($campania, $tamano, $inicio, $tamano);
        }

        return $grupos;
    }

    /**
     * Creates the groups of a campaign and assigns the subscribers that do
     * not have one yet.
     *
     * @param  int|null  $limite  How many subscribers enter the sequence.
     *                           `null` takes all the pending ones (the
     *                           whole audience is grouped at once, for an
     *                           explicit start date). A number takes only
     *                           that many, which is what the plan in
     *                           flight needs: ONE group per free slot.
     * @return array<int, int> the number of subscribers per group
     */
    public function crearGrupos(
        FrioCampania $campania,
        int $tamano = 900,
        ?CarbonInterface $inicio = null,
        ?int $limite = null,
    ): array {
        $consulta = FrioSuscriptor::where('campania_id', $campania->id)
            ->whereNull('grupo_id')
            ->where('estado', FrioSuscriptor::ESTADO_ACTIVO)
            ->inRandomOrder();

        if ($limite !== null) {
            $consulta->limit($limite);
        }

        $pendientes = $consulta->get();

        if ($pendientes->isEmpty()) {
            return [];
        }

        $inicio = ($inicio ?? now())->copy()->startOfDay();
        $grupos = [];

        foreach ($pendientes->chunk($tamano) as $indice => $lote) {
            $numero = (int) FrioGrupo::where('campania_id', $campania->id)->max('numero') + 1;

            $grupo = FrioGrupo::create([
                'campania_id' => $campania->id,
                'numero' => $numero,
                'inicio_at' => $inicio,
                'estado' => 'activo',
            ]);

            foreach ($lote as $suscriptor) {
                $suscriptor->grupo_id = $grupo->id;
                $suscriptor->proximo_envio_at = $this->fechaDelPaso(
                    $campania,
                    $suscriptor,
                    $grupo->inicio_at,
                );
                $suscriptor->save();
            }

            $grupos[$grupo->numero] = $lote->count();
        }

        return $grupos;
    }

    /**
     * The subscribers that can receive an email today.
     *
     * The pool is randomized (the sends are not always to the same
     * companies) and the ones that already received an email today are left
     * out: a company does not get two emails on the same day.
     */
    public function elegibles(FrioCampania $campania, int $limite): Collection
    {
        $hoy = now()->startOfDay();

        return FrioSuscriptor::query()
            ->where('campania_id', $campania->id)
            ->where('estado', FrioSuscriptor::ESTADO_ACTIVO)
            // The ones marked as "do not write to this one here": they
            // are in the audience, but they are being written to by
            // another campaign (the pilot). Writing to them twice is
            // worse than waiting.
            ->where('excluido', false)
            ->whereNotNull('proximo_envio_at')
            ->where('proximo_envio_at', '<=', now())
            ->where(function ($query) {
                // The negative option (owner's decision, 2026-11-28): the
                // natural person gets the permission REQUESTED in the first
                // step and the opt-out is one click away, so the sequence
                // does NOT stop while the answer is pending. Silence keeps
                // it going; the unsubscribe stops it forever (it sets
                // estado = suprimido, which the query above already
                // filters), and a rejection is recorded in
                // autorizacion_estado for the audit.
                $query->whereIn('autorizacion_estado', [
                    FrioSuscriptor::AUTORIZACION_NO_REQUERIDA,
                    FrioSuscriptor::AUTORIZACION_AUTORIZADO,
                    FrioSuscriptor::AUTORIZACION_PENDIENTE,
                ]);
            })
            ->whereNotIn('id', function ($query) use ($hoy) {
                // The ones that already received one today.
                $query->select('suscriptor_id')
                    ->from('frio_evento')
                    ->where('evento', 'correo_enviado')
                    ->where('ts', '>=', $hoy);
            })
            // The mailboxes that do not exist (the bounce said so): writing
            // to them again is not persistence, it is another bounce.
            ->whereNotIn('contacto_id', function ($query) {
                $query->select('id')
                    ->from('contacto')
                    ->whereIn(DB::raw('LOWER(email_contacto)'), function ($sub) {
                        $sub->select('email')->from('email_rebote');
                    });
            })
            // The ones whose copy has a hole (the contact has no name, it
            // has no address): the message does not go out, so the
            // subscriber stays in the pool and the engine would queue a job
            // for it EVERY ROUND (on 2026-12-09 one lead of TIS-200 was
            // tried 19 times in a day, and the queue grew for nothing).
            //
            // Three attempts per day: enough for the data to be fixed
            // while the campaign runs, and not a job every two minutes for
            // the rest of the day.
            ->whereNotExists(function ($query) use ($hoy) {
                $query->select(DB::raw(1))
                    ->from('frio_evento as e')
                    ->whereColumn('e.suscriptor_id', 'frio_suscriptor.id')
                    ->whereColumn('e.paso_id', 'frio_suscriptor.proximo_paso_id')
                    ->where('e.evento', FrioEvento::CONTENIDO_INCOMPLETO)
                    ->where('e.ts', '>=', $hoy)
                    ->groupBy('e.suscriptor_id', 'e.paso_id')
                    ->havingRaw('count(*) >= ?', [self::INTENTOS_MAXIMOS_POR_DIA]);
            })
            ->inRandomOrder()
            ->limit(max(0, $limite))
            ->get();
    }

    /**
     * Whether the account is inside its sending window.
     *
     * The window is the working day of the account: outside it, nothing
     * goes out (and neither on a Saturday, a Sunday or a holiday).
     */
    public function dentroDeLaJornada(FrioCuentaCorreo $cuenta, ?CarbonInterface $momento = null): bool
    {
        // The window is COLOMBIAN: the application runs in UTC, but the
        // working day of the sender is the one of Bogota.
        $momento = $this->calendario->local($momento ?? now());

        if (! $this->calendario->esHabil($momento)) {
            return false;
        }

        $inicio = $this->inicioDeJornada($cuenta, $momento);
        $fin = $this->finDeJornada($cuenta, $momento);

        return $momento->greaterThanOrEqualTo($inicio) && $momento->lessThan($fin);
    }

    /**
     * How many emails the account is ALLOWED to have sent by this moment.
     *
     * The daily cap is not a batch: it is a rate that the working day
     * consumes. With a cap of 900 and an 8-hour window, the allowance
     * grows at about 112 emails per hour — one every ~32 seconds. The
     * engine asks this every minute and sends only what it allows.
     */
    public function permitidosAhora(FrioCuentaCorreo $cuenta, ?CarbonInterface $momento = null): int
    {
        return min((int) $cuenta->tope_diario, $this->crecimiento($cuenta, $momento));
    }

    /**
     * How many emails the window of the account ALLOWS by this moment.
     *
     * It is the allowance of the day WITHOUT the cap of the day: the pace
     * of the account is read from here, and the pace must NOT stop when the
     * allowance reaches the cap.
     *
     * It matters because the cap is the ceiling of the WHOLE day (100 for
     * a mailbox), not the end of the sending: when the allowance reached
     * the cap, the difference between "now" and "a minute ago" became
     * zero and the engine went silent for the rest of the day (that is
     * what stopped the campaign on 2026-12-09 at 10:24).
     */
    private function crecimiento(FrioCuentaCorreo $cuenta, ?CarbonInterface $momento = null): int
    {
        $momento = $this->calendario->local($momento ?? now());

        if (! $this->calendario->esHabil($momento)) {
            return 0;
        }

        $inicio = $this->inicioDeJornada($cuenta, $momento);
        $fin = $this->finDeJornada($cuenta, $momento);

        if ($momento->lessThan($inicio)) {
            return 0;
        }

        // The elapsed minutes of the window. The difference is computed
        // with the timestamps because Carbon 3's `diffIn*` returns the
        // SIGNED difference from this to the other date, and the sign
        // changes between versions.
        $minutos = max(1, (int) round(($fin->getTimestamp() - $inicio->getTimestamp()) / 60));

        // The elapsed minutes are FLOORED, not rounded: the allowance has to
        // grow on the minute mark, never in the middle of the minute.
        //
        // It matters because the engine runs at a fixed second of every
        // minute: with the rounding, the instant the allowance flips
        // landed in the same second the engine wakes up, and the first
        // account of the round read one side of the flip while the second
        // read the other one (only the first mailbox of the day sent).
        // Flooring puts the flip at the minute mark, away from the engine.
        $transcurridos = min(
            (int) floor(($momento->getTimestamp() - $inicio->getTimestamp()) / 60),
            $minutos,
        );

        $porHora = $this->tasaPorHora($cuenta, $minutos);

        return max(0, (int) floor($porHora * ($transcurridos / 60)));
    }

    /**
     * How many emails a SINGLE round may send.
     *
     * The accumulated allowance of the day cannot be dumped in one round:
     * the mail provider has a limit of its own (Hostinger answers 451
     * "Ratelimit exceeded" past ~100 per hour) and a batch of 187 burned
     * the account on 2026-12-07, when the engine came back from a window
     * that had already run for 106 minutes.
     *
     * A round sends what the allowance GREW since the LAST ROUND. The
     * reference is the last round and not the last minute: the rounds come
     * every three minutes (the scheduler drifts) and measuring against a
     * single minute lost half of the pace (30/hour configured, 10/hour
     * real), so a campaign that had to close inside its window could not
     * finish in it.
     *
     * @param  CarbonInterface|null  $desde  The instant of the last round.
     */
    public function permitidosPorRonda(
        FrioCuentaCorreo $cuenta,
        ?CarbonInterface $desde = null,
        ?CarbonInterface $momento = null,
    ): int {
        $momento = $this->calendario->local($momento ?? now());

        // The GROWTH of the allowance (without the cap of the day), and not
        // the capped allowance: when the allowance reached the cap of the
        // mailbox, the difference between "now" and "a minute ago" became
        // zero and the engine went silent for the rest of the day.
        $desde = $desde
            ? $this->calendario->local($desde)
            : $momento->copy()->subMinute();

        $ahora = $this->crecimiento($cuenta, $momento);
        $antes = $this->crecimiento($cuenta, $desde);

        $crecido = max(0, $ahora - $antes);

        // The pace of the minutes that went by: a round sends what the
        // account could send in that time (and one more, because the
        // allowance grows in whole numbers and the floor jitters). Without
        // this, a round that caught up after ten quiet minutes dumped
        // fifteen emails per mailbox at once, and the provider counts the
        // burst against its hourly limit ("451 Ratelimit exceeded").
        $minutos = max(0, (int) floor(($momento->getTimestamp() - $desde->getTimestamp()) / 60));
        $porHora = (int) floor($this->tasaPorHora($cuenta, $this->minutosDeVentana($cuenta)));
        $tope = (int) floor($porHora * ($minutos / 60)) + 1;

        // And never more than the hourly rate of the account: after an
        // outage the growth of many minutes comes at once, and the provider
        // refuses the account ("451 Ratelimit exceeded" on 2026-12-07, with
        // 187 emails in one burst).
        return (int) min($crecido, $tope, $porHora);
    }

    /**
     * How many emails a round may send, measured against the last minute.
     *
     * The pace of the account in the minute that just went by (12/h -> one
     * email every five minutes, 30/h -> one every two).
     */
    public function permitidosPorMinuto(FrioCuentaCorreo $cuenta, ?CarbonInterface $momento = null): int
    {
        return $this->permitidosPorRonda($cuenta, null, $momento);
    }

    /**
     * The rate of the account, in emails per hour.
     *
     * It is the explicit one when it is set, and the derived one
     * otherwise: the cap spread over the length of the window.
     */
    public function tasaPorHora(FrioCuentaCorreo $cuenta, ?int $minutosVentana = null): float
    {
        if ($cuenta->envios_por_hora !== null) {
            return (float) $cuenta->envios_por_hora;
        }

        $minutos = $minutosVentana ?? $this->minutosDeVentana($cuenta);

        return $minutos > 0 ? ((float) $cuenta->tope_diario / $minutos) * 60 : 0.0;
    }

    /**
     * How long the sending window is, in minutes.
     */
    public function minutosDeVentana(FrioCuentaCorreo $cuenta): int
    {
        $minutos = $this->minutosDeLaJornada($cuenta);

        return max(0, $minutos['fin'] - $minutos['inicio']);
    }

    /**
     * The opening and the closing of the window, in minutes since midnight.
     *
     * The hour columns keep meaning "hour" and the minutes come in their
     * own column, so a window can open at 7:30 without changing what the
     * existing values mean.
     *
     * @return array{inicio: int, fin: int}
     */
    private function minutosDeLaJornada(FrioCuentaCorreo $cuenta): array
    {
        return [
            'inicio' => ((int) $cuenta->jornada_inicio) * 60 + (int) $cuenta->jornada_inicio_min,
            'fin' => ((int) $cuenta->jornada_fin) * 60 + (int) $cuenta->jornada_fin_min,
        ];
    }

    /**
     * The moment the window opens on the given day.
     */
    private function inicioDeJornada(FrioCuentaCorreo $cuenta, CarbonInterface $fecha): CarbonInterface
    {
        $minutos = $this->minutosDeLaJornada($cuenta);

        return $fecha->copy()->startOfDay()->addMinutes($minutos['inicio']);
    }

    /**
     * The moment the window closes on the given day.
     */
    private function finDeJornada(FrioCuentaCorreo $cuenta, CarbonInterface $fecha): CarbonInterface
    {
        $minutos = $this->minutosDeLaJornada($cuenta);

        return $fecha->copy()->startOfDay()->addMinutes($minutos['fin']);
    }

    /**
     * How many emails the account sent today.
     */
    public function cuotaUsada(FrioCuentaCorreo $cuenta, ?CarbonInterface $fecha = null): int
    {
        // The COPY matters: `startOfDay()` mutates the Carbon it is called
        // on, and this moment can be the one the whole round shares. Without
        // the copy, the first account of the round left the shared moment
        // at midnight and the second one read "fuera de la jornada".
        $fecha = ($fecha ?? now())->copy()->startOfDay();

        return (int) FrioEnvioDiario::where('cuenta_correo_id', $cuenta->id)
            ->where('fecha', $fecha->toDateString())
            ->value('enviados');
    }

    /**
     * Counts an email against the account's quota for the day.
     */
    public function contarEnvio(FrioCuentaCorreo $cuenta, ?CarbonInterface $fecha = null): void
    {
        $fecha = ($fecha ?? now())->copy()->startOfDay();

        DB::table('frio_envio_diario')->updateOrInsert(
            ['cuenta_correo_id' => $cuenta->id, 'fecha' => $fecha->toDateString()],
            [
                'enviados' => DB::raw('enviados + 1'),
                'updated_at' => now(),
                'created_at' => now(),
            ],
        );
    }

    /**
     * Whether the account sends today (the rotation of the plan).
     *
     * The accounts alternate: day 0 the first one, day 1 the second, day 2
     * the first again. The slot of the account is its `rotacion`.
     */
    public function laCuentaMandaHoy(FrioCuentaCorreo $cuenta, int $totalCuentas, ?CarbonInterface $fecha = null): bool
    {
        if ($totalCuentas <= 1) {
            return true;
        }

        $fecha = ($fecha ?? now())->copy()->startOfDay();

        return ($this->indiceDia($fecha) % $totalCuentas) === (int) $cuenta->rotacion;
    }

    /**
     * The day index used by the rotation.
     *
     * The index counts WORKING days, so the slots of the accounts do not
     * drift over a weekend (or a holiday week): with two accounts, the
     * first one sends on Monday and the second one on Tuesday, and the
     * week after they start over on Monday.
     */
    public function indiceDia(CarbonInterface $fecha): int
    {
        return $this->calendario->diasHabiles(
            Carbon::parse(self::ORIGEN_ROTACION),
            $fecha,
        );
    }

    /**
     * When the next step of a subscriber is due: the day of the group plus
     * the wait of the step.
     *
     * The wait counts WORKING days: a group that starts on Friday reaches
     * its second step on Tuesday, not on Sunday. The weekends and the
     * holidays are not working days and never delay a step (they do not
     * count as one either).
     */
    public function fechaDelPaso(FrioCampania $campania, FrioSuscriptor $suscriptor, CarbonInterface $inicioGrupo): ?CarbonInterface
    {
        $paso = $this->pasoPendiente($campania, $suscriptor);

        if ($paso === null) {
            return null;
        }

        // A campaign with a plan of its own sends its steps on the dates
        // of its ladder: that is what the acceleration means. Without a
        // plan, the wait of the step is what counts.
        $delPlan = $this->plan->fechaDelPasoEnPlan($campania, $paso);

        if ($delPlan !== null) {
            return $delPlan;
        }

        return $this->fechaDelPasoDe($inicioGrupo, (int) $paso->espera_dias);
    }

    /**
     * When a step goes out: the ladder of the campaign when it has a plan,
     * the wait of the step otherwise.
     */
    public function fechaDelSiguientePaso(
        FrioCampania $campania,
        FrioPaso $paso,
        ?CarbonInterface $inicioGrupo = null,
    ): ?CarbonInterface {
        $delPlan = $this->plan->fechaDelPasoEnPlan($campania, $paso);

        if ($delPlan !== null) {
            return $delPlan;
        }

        if ($inicioGrupo === null) {
            return null;
        }

        return $this->fechaDelPasoDe($inicioGrupo, (int) $paso->espera_dias);
    }

    /**
     * The step that is waiting to be sent: the one in `proximo_paso_id`
     * (the first one of the sequence when the subscriber has not received
     * anything yet).
     */
    public function pasoPendiente(FrioCampania $campania, FrioSuscriptor $suscriptor): ?FrioPaso
    {
        if ($suscriptor->proximo_paso_id === null) {
            return $this->primerPasoAplicable($campania, $suscriptor);
        }

        $paso = FrioPaso::find($suscriptor->proximo_paso_id);

        // The step of the subscriber may have stopped applying: a
        // company does not need to authorize anything, so the step of
        // authorization is not for it. Skipping it here is what keeps
        // that copy from going out.
        if ($paso !== null && ! $this->aplicaAlDestinatario($paso, $suscriptor)) {
            return $this->siguientePasoPara($campania, $paso, $suscriptor);
        }

        return $paso;
    }

    /**
     * Whether a step is FOR this subscriber.
     *
     * One condition: the step of type `autorizacion` is only for the
     * recipients that need to authorize (a person). A company does not
     * authorize anything: sending it that copy would send a message that
     * was already removed from the campaign.
     *
     * This is the predicate of the PLANNING: the dates of a campaign are
     * computed before the copy is approved, so the approval cannot be
     * part of it or the plan would come out empty.
     */
    public function aplicaAlDestinatario(FrioPaso $paso, FrioSuscriptor $suscriptor): bool
    {
        if ($paso->tipo === FrioPaso::TIPO_AUTORIZACION) {
            return $suscriptor->autorizacion_estado !== FrioSuscriptor::AUTORIZACION_NO_REQUERIDA;
        }

        return true;
    }

    /**
     * Whether the step can be SENT to this subscriber.
     *
     * The step has to be for it, and its copy has to be approved: what
     * is approved is what was read. That is the same rule that keeps a
     * campaign from being activated with steps that nobody approved.
     *
     * The `activo` column is not consulted: it moves together with
     * `estado` (approving turns it on, sending it back to draft turns it
     * off) and its database default is off, so reading it would silently
     * disable a step that was created approved.
     */
    public function aplica(FrioPaso $paso, FrioSuscriptor $suscriptor): bool
    {
        return $paso->estado === FrioPaso::ESTADO_APROBADO
            && $this->aplicaAlDestinatario($paso, $suscriptor);
    }

    /**
     * The first step that applies to the subscriber.
     */
    public function primerPasoAplicable(FrioCampania $campania, FrioSuscriptor $suscriptor): ?FrioPaso
    {
        foreach ($campania->pasos()->orderBy('orden')->get() as $paso) {
            if ($this->aplicaAlDestinatario($paso, $suscriptor)) {
                return $paso;
            }
        }

        return null;
    }

    /**
     * The date of a step: the start of the group plus its wait, counted
     * in working days.
     */
    public function fechaDelPasoDe(CarbonInterface $inicioGrupo, int $esperaDias): CarbonInterface
    {
        return $this->calendario->sumarHabiles($inicioGrupo, $esperaDias);
    }

    /**
     * The next step of a subscriber, by its order.
     */
    public function siguientePaso(FrioCampania $campania, FrioSuscriptor $suscriptor): ?FrioPaso
    {
        $actual = $suscriptor->proximo_paso_id;

        if ($actual === null) {
            return $this->primerPasoAplicable($campania, $suscriptor);
        }

        $paso = FrioPaso::find($actual);

        if ($paso === null) {
            return null;
        }

        return $this->siguientePasoPara($campania, $paso, $suscriptor);
    }

    /**
     * The next step after one, for this subscriber.
     *
     * The order alone is not enough: a step that does not apply to the
     * subscriber is jumped over, not queued.
     */
    public function siguientePasoPara(FrioCampania $campania, FrioPaso $actual, FrioSuscriptor $suscriptor): ?FrioPaso
    {
        $candidatos = $campania->pasos()
            ->where('orden', '>', $actual->orden)
            ->orderBy('orden')
            ->get();

        foreach ($candidatos as $paso) {
            if ($this->aplicaAlDestinatario($paso, $suscriptor)) {
                return $paso;
            }
        }

        return null;
    }
}
