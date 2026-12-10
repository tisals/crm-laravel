<?php

namespace App\Frio\Services;

use App\Frio\Models\FrioCampania;
use App\Frio\Models\FrioPaso;
use App\Frio\Models\FrioSuscriptor;
use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * The sending plan of a campaign: how fast its steps go out.
 *
 * A campaign carries its own rhythm. The wait between steps lived in each
 * step (`frio_paso.espera_dias`), so a pilot that had to close in days
 * instead of weeks needed its sequence rewritten by hand, and the pending
 * dates had to be fixed one by one in the database.
 *
 * The plan says two things and nothing else:
 *
 *   - `intervalo_dias`: how many WORKING days between the steps (the
 *     weekend is skipped and it never counts).
 *   - `plan_fecha_inicio` + `plan_orden_inicio`: the date of the anchor
 *     step, which is the first step that still has people waiting.
 *
 * From the anchor the ladder goes one interval at a time: a plan that
 * starts on Thursday the 10th with an interval of one working day sends
 * its steps on the 10th, the 11th and the 14th.
 *
 * With the plan empty the campaign keeps the rhythm it always had: the
 * wait of each step.
 */
class PlanCampanaService
{
    public function __construct(private readonly CalendarioLaboralService $calendario) {}

    /**
     * Whether the campaign has a plan of its own.
     */
    public function planActivo(FrioCampania $campania): bool
    {
        return $campania->intervalo_dias !== null
            && $campania->plan_fecha_inicio !== null
            && $campania->plan_orden_inicio !== null;
    }

    /**
     * The date of a step in the ladder, or null when the campaign has no
     * plan (then the wait of the step is what counts).
     *
     * A step BEFORE the anchor is not in the ladder: it already went out.
     */
    public function fechaDelPasoEnPlan(FrioCampania $campania, FrioPaso $paso): ?CarbonInterface
    {
        if (! $this->planActivo($campania)) {
            return null;
        }

        $delta = ((int) $paso->orden - (int) $campania->plan_orden_inicio) * (int) $campania->intervalo_dias;

        if ($delta < 0) {
            return null;
        }

        return $this->calendario->sumarHabiles($this->inicio($campania), $delta);
    }

    /**
     * The date of the anchor of the plan.
     */
    public function inicioDe(FrioCampania $campania): CarbonInterface
    {
        return $this->inicio($campania);
    }

    /**
     * A date of the ladder, from a plan that is not saved yet.
     *
     * @param  int  $orden  the order of the step inside the sequence
     */
    public function fechaEnEscalera(CarbonInterface $inicio, int $cada, int $ancla, int $orden): ?CarbonInterface
    {
        $delta = ($orden - $ancla) * $cada;

        if ($delta < 0) {
            return null;
        }

        return $this->calendario->sumarHabiles($this->calendario->local($inicio), $delta);
    }

    /**
     * The ladder of the campaign: every step with the date it goes out.
     *
     * @return array<int, array{paso_id: int, orden: int, asunto: string, fecha: ?string}>
     */
    public function escalera(FrioCampania $campania): array
    {
        if (! $this->planActivo($campania)) {
            return $this->escaleraVacia($campania);
        }

        return $this->escaleraCon(
            $campania,
            (int) $campania->intervalo_dias,
            $this->inicio($campania),
            (int) $campania->plan_orden_inicio,
        );
    }

    /**
     * The ladder that WOULD come out of a plan, without writing anything.
     *
     * @return array<int, array{paso_id: int, orden: int, asunto: string, fecha: ?string}>
     */
    public function escaleraCon(
        FrioCampania $campania,
        int $cada,
        CarbonInterface $inicio,
        ?int $ordenAncla = null,
    ): array {
        $ancla = $ordenAncla ?? $this->primerPasoConGente($campania);
        $ancla ??= (int) $campania->pasos->min('orden');

        $inicio = $this->calendario->local($inicio);

        return $campania->pasos
            ->map(function (FrioPaso $paso) use ($cada, $inicio, $ancla) {
                $delta = ((int) $paso->orden - $ancla) * $cada;

                return [
                    'paso_id' => $paso->id,
                    'orden' => $paso->orden,
                    'asunto' => $paso->asunto,
                    'fecha' => $delta < 0
                        ? null
                        : $this->calendario->sumarHabiles($inicio, $delta)->format('Y-m-d'),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * The ladder of a campaign without a plan: the steps and no date.
     *
     * @return array<int, array{paso_id: int, orden: int, asunto: string, fecha: ?string}>
     */
    private function escaleraVacia(FrioCampania $campania): array
    {
        return $campania->pasos
            ->map(fn (FrioPaso $paso) => [
                'paso_id' => $paso->id,
                'orden' => $paso->orden,
                'asunto' => $paso->asunto,
                'fecha' => null,
            ])
            ->values()
            ->all();
    }

    /**
     * Turns the plan on: the ladder is computed from the anchor and the
     * people who are waiting are reprogrammed with it.
     *
     * @return array<int, array{paso_id: int, orden: int, asunto: string, fecha: ?string}>
     */
    public function activar(
        FrioCampania $campania,
        int $cada,
        ?CarbonInterface $inicio = null,
        ?int $ordenAncla = null,
    ): array {
        $cada = max(1, min(30, $cada));
        $inicio ??= now();

        $ancla = $ordenAncla ?? $this->primerPasoConGente($campania);
        $ancla ??= (int) $campania->pasos->min('orden');

        $campania->intervalo_dias = $cada;
        $campania->plan_fecha_inicio = $inicio->format('Y-m-d');
        $campania->plan_orden_inicio = $ancla;
        $campania->save();

        $this->reprogramar($campania->fresh());

        return $this->escalera($campania->fresh());
    }

    /**
     * Turns the plan off: the wait of each step is what counts again, and
     * the people who are waiting go back to the rhythm of the sequence.
     *
     * @return array<int, array{paso_id: int, orden: int, asunto: string, fecha: ?string}>
     */
    public function desactivar(FrioCampania $campania): array
    {
        $campania->intervalo_dias = null;
        $campania->plan_fecha_inicio = null;
        $campania->plan_orden_inicio = null;
        $campania->save();

        $this->reprogramar($campania->fresh());

        return $this->escalera($campania->fresh());
    }

    /**
     * Writes the date of the next step of every person who is waiting.
     *
     * The plan is not a note in the database: the pending dates were
     * already written (the 15th, the 17th) and the engine waits for them.
     * Without this the ladder would say one thing and the sending another.
     *
     * @return int how many people were reprogrammed
     */
    public function reprogramar(FrioCampania $campania): int
    {
        $suscriptores = FrioSuscriptor::query()
            ->where('campania_id', $campania->id)
            ->where('estado', FrioSuscriptor::ESTADO_ACTIVO)
            ->whereNotNull('proximo_paso_id')
            ->get();

        if ($suscriptores->isEmpty()) {
            return 0;
        }

        $pasos = FrioPaso::whereIn('id', $suscriptores->pluck('proximo_paso_id')->unique())
            ->get()
            ->keyBy('id');

        $tocados = 0;

        foreach ($suscriptores as $suscriptor) {
            $paso = $pasos[$suscriptor->proximo_paso_id] ?? null;

            if ($paso === null) {
                continue;
            }

            $fecha = $this->planActivo($campania)
                ? $this->fechaDelPasoEnPlan($campania, $paso)
                : $this->fechaConElEsperaDelPaso($suscriptor, $paso);

            if ($fecha === null) {
                continue;
            }

            if ($suscriptor->proximo_envio_at?->format('Y-m-d H:i:s') === $fecha->format('Y-m-d H:i:s')) {
                continue;
            }

            $suscriptor->proximo_envio_at = $fecha;
            $suscriptor->save();
            $tocados++;
        }

        return $tocados;
    }

    /**
     * The first step of the sequence that still has people waiting: the
     * anchor of the ladder.
     */
    public function primerPasoConGente(FrioCampania $campania): ?int
    {
        $ids = FrioSuscriptor::query()
            ->where('campania_id', $campania->id)
            ->where('estado', FrioSuscriptor::ESTADO_ACTIVO)
            ->whereNotNull('proximo_paso_id')
            ->distinct()
            ->pluck('proximo_paso_id');

        if ($ids->isEmpty()) {
            return null;
        }

        $orden = FrioPaso::whereIn('id', $ids)->min('orden');

        return $orden === null ? null : (int) $orden;
    }

    /**
     * The rule of the sequence (the wait of the step, counted in working
     * days from the start of the group).
     */
    private function fechaConElEsperaDelPaso(FrioSuscriptor $suscriptor, FrioPaso $paso): ?CarbonInterface
    {
        $grupo = $suscriptor->grupo_id ? $suscriptor->grupo()->first() : null;

        if ($grupo === null) {
            return null;
        }

        return $this->calendario->sumarHabiles($grupo->inicio_at, (int) $paso->espera_dias);
    }

    private function inicio(FrioCampania $campania): CarbonInterface
    {
        return $this->calendario->local(Carbon::parse($campania->plan_fecha_inicio->format('Y-m-d')));
    }
}
