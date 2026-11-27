<?php

namespace App\Frio\Services;

use App\Frio\Models\FrioCampania;
use App\Frio\Models\FrioCuentaCorreo;
use App\Frio\Models\FrioEnvioDiario;
use App\Frio\Models\FrioGrupo;
use App\Frio\Models\FrioPaso;
use App\Frio\Models\FrioSuscriptor;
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
     * The origin of the day index used by the rotation.
     */
    private const ORIGEN_ROTACION = '2020-01-01';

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
        // A group is alive until its last step (day 9) has been sent.
        $vivos = FrioGrupo::where('campania_id', $campania->id)
            ->where('inicio_at', '>=', now()->startOfDay()->subDays(8))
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
            ? $ultimo->inicio_at->copy()->addDays(9)->startOfDay()
            : now()->startOfDay();

        if ($inicio->isPast()) {
            $inicio = now()->startOfDay();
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

        $inicio = ($inicio ?? now())->startOfDay();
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
            ->whereNotNull('proximo_envio_at')
            ->where('proximo_envio_at', '<=', now())
            ->where(function ($query) {
                // The natural persons wait for their permission: the only
                // email they can receive while they wait is the one that
                // ASKS for it. The commercial steps stay locked until they
                // answer.
                $query->whereIn('autorizacion_estado', [
                    FrioSuscriptor::AUTORIZACION_NO_REQUERIDA,
                    FrioSuscriptor::AUTORIZACION_AUTORIZADO,
                ])
                    ->orWhereIn('proximo_paso_id', function ($sub) {
                        $sub->select('id')
                            ->from('frio_paso')
                            ->where('tipo', FrioPaso::TIPO_AUTORIZACION);
                    });
            })
            ->whereNotIn('id', function ($query) use ($hoy) {
                // The ones that already received one today.
                $query->select('suscriptor_id')
                    ->from('frio_evento')
                    ->where('evento', 'correo_enviado')
                    ->where('ts', '>=', $hoy);
            })
            ->inRandomOrder()
            ->limit(max(0, $limite))
            ->get();
    }

    /**
     * How many emails the account sent today.
     */
    public function cuotaUsada(FrioCuentaCorreo $cuenta, ?CarbonInterface $fecha = null): int
    {
        $fecha = ($fecha ?? now())->startOfDay();

        return (int) FrioEnvioDiario::where('cuenta_correo_id', $cuenta->id)
            ->where('fecha', $fecha->toDateString())
            ->value('enviados');
    }

    /**
     * Counts an email against the account's quota for the day.
     */
    public function contarEnvio(FrioCuentaCorreo $cuenta, ?CarbonInterface $fecha = null): void
    {
        $fecha = ($fecha ?? now())->startOfDay();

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

        $fecha = ($fecha ?? now())->startOfDay();

        return ($this->indiceDia($fecha) % $totalCuentas) === (int) $cuenta->rotacion;
    }

    /**
     * The day index used by the rotation.
     */
    public function indiceDia(CarbonInterface $fecha): int
    {
        return (int) $fecha->diffInDays(self::ORIGEN_ROTACION, true);
    }

    /**
     * When the next step of a subscriber is due: the day of the group plus
     * the wait of the step.
     */
    public function fechaDelPaso(FrioCampania $campania, FrioSuscriptor $suscriptor, CarbonInterface $inicioGrupo): ?CarbonInterface
    {
        $paso = $this->siguientePaso($campania, $suscriptor);

        if ($paso === null) {
            return null;
        }

        return $inicioGrupo->copy()->startOfDay()->addDays((int) $paso->espera_dias);
    }

    /**
     * The next step of a subscriber, by its order.
     */
    public function siguientePaso(FrioCampania $campania, FrioSuscriptor $suscriptor): ?FrioPaso
    {
        $actual = $suscriptor->proximo_paso_id;

        if ($actual === null) {
            return $campania->pasos()->orderBy('orden')->first();
        }

        $paso = FrioPaso::find($actual);

        if ($paso === null) {
            return null;
        }

        return $campania->pasos()->where('orden', '>', $paso->orden)->orderBy('orden')->first();
    }
}
