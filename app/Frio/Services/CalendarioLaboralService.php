<?php

namespace App\Frio\Services;

use Carbon\CarbonInterface;

/**
 * The work calendar of Colombia.
 *
 * The engine of the cold campaigns does not count Saturdays, Sundays or
 * holidays as working days. That rule touches five things:
 *
 *   - the WAIT of a step (the "day 2" of a group is 2 working days, not
 *     2 calendar days: a group that starts on Friday reaches its second
 *     step on Tuesday);
 *   - the DAILY CAP of an account (the quota is consumed per working day);
 *   - the ROTATION of the accounts (the slots do not drift over a
 *     weekend);
 *   - the WINDOW of the day (nothing goes out on a Saturday);
 *   - the LIFE of a group (a group of five steps lives 9 working days).
 *
 * The holidays are DATA (the table `festivo`), not code: the official
 * calendar changes every year and anybody can correct it.
 */
class CalendarioLaboralService
{
    /**
     * The timezone of the calendar.
     *
     * The application runs in UTC, but the calendar is COLOMBIAN: a
     * Friday that is still Friday in Bogota is a working day here, even
     * if in UTC it is already Saturday. Without this, the working window
     * of the engine would be three hours off (8:00 Bogota is 13:00 UTC).
     */
    public const ZONA = 'America/Bogota';

    /**
     * How long it looks for the next working day before giving up (a
     * calendar with 30 consecutive non-working days would be a bug, not a
     * holiday calendar).
     */
    private const MAXIMO_DIAS = 30;

    /**
     * The holidays of each year, cached for the request: they never change
     * while the process runs.
     *
     * @var array<int, array<string, string>>
     */
    private array $festivos = [];

    /**
     * Whether the date is a holiday.
     */
    public function esFestivo(CarbonInterface $fecha): bool
    {
        $local = $this->local($fecha);

        return isset($this->festivosDe((int) $local->year)[$local->toDateString()]);
    }

    /**
     * Whether the date is a working day: a weekday that is not a holiday.
     */
    public function esHabil(CarbonInterface $fecha): bool
    {
        $local = $this->local($fecha);

        if ($local->isWeekend()) {
            return false;
        }

        return ! $this->esFestivo($local);
    }

    /**
     * The date in the calendar's timezone.
     */
    public function local(CarbonInterface $fecha): CarbonInterface
    {
        return $fecha->copy()->setTimezone(self::ZONA);
    }

    /**
     * The first working day on or after the given date.
     *
     * If the date is already a working day, it is returned as it is.
     */
    public function siguienteHabil(CarbonInterface $fecha): CarbonInterface
    {
        $resultado = $this->local($fecha)->startOfDay();
        $intentos = 0;

        while (! $this->esHabil($resultado) && $intentos < self::MAXIMO_DIAS) {
            $resultado = $resultado->addDay();
            $intentos++;
        }

        return $resultado;
    }

    /**
     * Adds working days to a date.
     *
     * `sumarHabiles($viernes, 1)` is the following Monday, not the
     * Saturday: the weekend does not count. With zero days it returns the
     * first working day on or after the date.
     */
    public function sumarHabiles(CarbonInterface $fecha, int $dias): CarbonInterface
    {
        if ($dias <= 0) {
            return $this->siguienteHabil($fecha);
        }

        $resultado = $this->local($fecha)->startOfDay();

        for ($i = 0; $i < $dias; $i++) {
            $resultado = $resultado->addDay();

            $intentos = 0;

            while (! $this->esHabil($resultado) && $intentos < self::MAXIMO_DIAS) {
                $resultado = $resultado->addDay();
                $intentos++;
            }
        }

        return $resultado;
    }

    /**
     * Subtracts working days from a date.
     */
    public function restarHabiles(CarbonInterface $fecha, int $dias): CarbonInterface
    {
        $resultado = $this->local($fecha)->startOfDay();

        for ($i = 0; $i < $dias; $i++) {
            $resultado = $resultado->subDay();

            $intentos = 0;

            while (! $this->esHabil($resultado) && $intentos < self::MAXIMO_DIAS) {
                $resultado = $resultado->subDay();
                $intentos++;
            }
        }

        return $resultado;
    }

    /**
     * How many working days there are between two dates (the start is not
     * counted, the end is).
     */
    public function diasHabiles(CarbonInterface $desde, CarbonInterface $hasta): int
    {
        if ($desde->greaterThan($hasta)) {
            return 0;
        }

        $dias = 0;
        $actual = $this->local($desde)->startOfDay();

        while ($actual->lessThan($hasta)) {
            $actual = $actual->addDay();

            if ($this->esHabil($actual)) {
                $dias++;
            }
        }

        return $dias;
    }

    /**
     * The holidays of a year, indexed by date.
     *
     * They are read from the table every time (the table is small and
     * indexed) and kept in memory for the life of the service: a holiday
     * that somebody corrects has to be seen at once, not a day later.
     *
     * @return array<string, string>
     */
    public function festivosDe(int $anio): array
    {
        if (isset($this->festivos[$anio])) {
            return $this->festivos[$anio];
        }

        $this->festivos[$anio] = \App\Models\Festivo::query()
            ->where('pais', 'CO')
            ->whereYear('fecha', $anio)
            ->orderBy('fecha')
            ->pluck('nombre', 'fecha')
            ->map(fn (string $nombre): string => $nombre)
            ->toArray();

        return $this->festivos[$anio];
    }
}
