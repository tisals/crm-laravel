<?php

namespace App\Frio\Services;

use App\Frio\Models\FrioCampania;
use App\Frio\Models\FrioEvento;
use App\Frio\Models\FrioPaso;
use App\Frio\Models\FrioSuscriptor;
use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * Repairs the subscribers whose sequence stopped half-way.
 *
 * The sending job sends the email, records the event and THEN advances the
 * step. If it dies between those two things (a worker running a stale
 * code, an outage, a timeout) the email went out and the subscriber stayed
 * in the old step: the engine finds it due and sends the SAME email again,
 * one day later, to a person who already got it.
 *
 * On 2026-12-10 that left 90 subscribers of TIS-200 a medias: the worker
 * had the code from before the plan and died in the advance.
 *
 * The signature of the crash is the last email going out for a step LATER
 * than the one the subscriber is in. This completes the advance that the
 * job could not do.
 */
class ReparadorEstadoFrioService
{
    public function __construct(
        private readonly PlanificadorEnviosService $planificador,
        private readonly PlanCampanaService $plan,
    ) {}

    /**
     * Completes the advance of the subscribers that are a medias.
     *
     * @param  int  $minutosDeMargen  A job that is still running (its event
     *                                 is seconds old) is NOT touched: the
     *                                 repair and the job would advance the
     *                                 same subscriber twice and the sequence
     *                                 would skip a step.
     * @return array<int, int> the ids of the repaired subscribers
     */
    public function reparar(FrioCampania $campania, int $minutosDeMargen = 5): array
    {
        $reparados = [];

        foreach ($this->desfasados($campania, $minutosDeMargen) as [$suscriptor, $pasoEnviado, $instante]) {
            $siguiente = $this->planificador->siguientePasoPara($campania, $pasoEnviado, $suscriptor);

            $suscriptor->paso_actual_id = $pasoEnviado->id;
            $suscriptor->proximo_paso_id = $siguiente?->id;
            $suscriptor->envios_total = (int) $suscriptor->envios_total + 1;
            $suscriptor->ultimo_envio_at = $instante;

            $suscriptor->proximo_envio_at = $siguiente !== null
                ? ($this->plan->fechaDelPasoEnPlan($campania, $siguiente)
                    ?? $this->planificador->fechaDelPasoDe($instante, (int) $siguiente->espera_dias))
                : null;

            $suscriptor->save();

            $reparados[] = (int) $suscriptor->id;
        }

        return $reparados;
    }

    /**
     * The subscribers whose last email went out for a LATER step than the
     * one they are in.
     *
     * @return array<int, array{0: FrioSuscriptor, 1: FrioPaso, 2: CarbonInterface}>
     */
    private function desfasados(FrioCampania $campania, int $minutosDeMargen): array
    {
        $suscriptores = FrioSuscriptor::query()
            ->where('campania_id', $campania->id)
            ->where('estado', FrioSuscriptor::ESTADO_ACTIVO)
            ->whereNotNull('paso_actual_id')
            ->get();

        if ($suscriptores->isEmpty()) {
            return [];
        }

        $eventos = FrioEvento::query()
            ->where('evento', FrioEvento::CORREO_ENVIADO)
            ->whereIn('suscriptor_id', $suscriptores->pluck('id'))
            ->orderBy('ts')
            ->get()
            ->groupBy('suscriptor_id');

        $idsDePasos = $suscriptores->pluck('paso_actual_id')
            ->merge($eventos->flatten()->pluck('paso_id'))
            ->unique()
            ->filter()
            ->values();

        $pasos = FrioPaso::whereIn('id', $idsDePasos)->get()->keyBy('id');

        $corte = now()->subMinutes($minutosDeMargen);
        $desfasados = [];

        foreach ($suscriptores as $suscriptor) {
            $evento = ($eventos[$suscriptor->id] ?? collect())->last();

            if ($evento === null) {
                continue;
            }

            // The instant of the send, read the way it was written: the
            // event carries the LOCAL hour and reading it through the model
            // shifts it five hours (the connection reads UTC).
            $instante = Carbon::parse($evento->getRawOriginal('ts'));

            // A job that is still running is not a casualty.
            if ($instante->greaterThan($corte)) {
                continue;
            }

            $pasoEnviado = $pasos[$evento->paso_id] ?? null;
            $pasoActual = $pasos[$suscriptor->paso_actual_id] ?? null;

            if ($pasoEnviado === null || $pasoActual === null) {
                continue;
            }

            // In order: the last email went out for the step the subscriber
            // is in. Nothing to repair.
            if ((int) $pasoEnviado->orden <= (int) $pasoActual->orden) {
                continue;
            }

            $desfasados[] = [$suscriptor, $pasoEnviado, $instante];
        }

        return $desfasados;
    }
}
