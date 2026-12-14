<?php

namespace App\Frio\Services;

use App\Frio\Models\FrioCampania;
use App\Frio\Models\FrioPaso;
use App\Frio\Models\FrioSuscriptor;
use Carbon\CarbonInterface;

/**
 * What the campaign will send, day by day, if nobody answers.
 *
 * The pending people of a step do not tell the volume of a day: the ones
 * that receive the second email today are waiting for the third one
 * tomorrow, and they count for tomorrow. A tool that only counts what is
 * waiting RIGHT NOW says "105 tomorrow" when 198 go out, and that number
 * is the one that has to fit in the daily budget of the mailboxes.
 *
 * The projection walks the sequence of every subscriber: the step that
 * waits for them, the date of that step, and the next one, until the
 * sequence ends.
 */
class ProyeccionEnviosService
{
    public function __construct(
        private readonly PlanificadorEnviosService $planificador,
        private readonly PlanCampanaService $plan,
    ) {}

    /**
     * The volume of every day of the plan.
     *
     * @return array<int, array{fecha: string, personas: int, pasos: array<int, int>}>
     */
    public function proyectar(FrioCampania $campania): array
    {
        if (! $this->plan->planActivo($campania)) {
            return [];
        }

        return $this->proyectarCon(
            $campania,
            (int) $campania->intervalo_dias,
            $this->plan->inicioDe($campania),
            (int) $campania->plan_orden_inicio,
        );
    }

    /**
     * The volume of every day of a plan that is not saved yet.
     *
     * @return array<int, array{fecha: string, personas: int, pasos: array<int, int>}>
     */
    public function proyectarCon(
        FrioCampania $campania,
        int $cada,
        CarbonInterface $inicio,
        ?int $ordenAncla = null,
    ): array {
        $ancla = $ordenAncla ?? $this->plan->primerPasoConGente($campania);
        $ancla ??= (int) $campania->pasos->min('orden');

        $suscriptores = FrioSuscriptor::query()
            ->where('campania_id', $campania->id)
            ->where('estado', FrioSuscriptor::ESTADO_ACTIVO)
            // The ones whose mailbox bounced: the engine does not write to
            // them anymore, and the projection cannot promise what the
            // engine is not going to send.
            ->where('excluido', false)
            ->whereNotNull('proximo_paso_id')
            ->get();

        $porDia = [];

        foreach ($suscriptores as $suscriptor) {
            foreach ($this->pasosDe($campania, $suscriptor, $cada, $inicio, $ancla) as $fecha => $orden) {
                $porDia[$fecha] ??= ['fecha' => $fecha, 'personas' => 0, 'pasos' => []];
                $porDia[$fecha]['personas']++;
                $porDia[$fecha]['pasos'][$orden] = ($porDia[$fecha]['pasos'][$orden] ?? 0) + 1;
            }
        }

        ksort($porDia);

        return array_values($porDia);
    }

    /**
     * The steps a subscriber goes through, with the date of each one.
     *
     * @return array<string, int> date => order of the step
     */
    private function pasosDe(
        FrioCampania $campania,
        FrioSuscriptor $suscriptor,
        int $cada,
        CarbonInterface $inicio,
        int $ancla,
    ): array {
        $pasos = [];

        $paso = FrioPaso::find($suscriptor->proximo_paso_id);

        if ($paso === null) {
            return $pasos;
        }

        // The sequence is short: a guard so a cycle in the data cannot
        // turn this into an endless walk.
        for ($i = 0; $i < 10; $i++) {
            $fecha = $this->plan->fechaEnEscalera($inicio, $cada, $ancla, (int) $paso->orden);

            if ($fecha === null) {
                break;
            }

            $pasos[$fecha->format('Y-m-d')] = (int) $paso->orden;

            $siguiente = $this->planificador->siguientePasoPara($campania, $paso, $suscriptor);

            if ($siguiente === null) {
                break;
            }

            $paso = $siguiente;
        }

        return $pasos;
    }
}
