<?php

namespace App\Console\Commands;

use App\Models\Festivo;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Fills the work calendar of Colombia.
 *
 * The dates are DERIVED from the rules, not from a hand-made list, so the
 * command stays correct for any year:
 *
 *   - **Fixed date** (6): 1 Jan (Año Nuevo), 1 May (Trabajo), 20 Jul
 *     (Independencia), 7 Aug (Boyacá), 8 Dec (Inmaculada), 25 Dec
 *     (Navidad).
 *   - **First Monday on or after** (8, the Ley Emiliani): 6 Jan
 *     (Epifanía), 19 Mar (San José), 29 Jun (San Pedro y San Pablo), 9 Jul
 *     (Chiquinquirá, Ley 2578 de 2026), 15 Aug (Asunción), 12 Oct
 *     (Diversidad Étnica), 1 Nov (Todos los Santos), 11 Nov
 *     (Independencia de Cartagena).
 *   - **Easter** (5): Jueves Santo (Pascua - 3), Viernes Santo (Pascua -
 *     2), Ascensión (Pascua + 43), Corpus Christi (Pascua + 64) y Sagrado
 *     Corazón (Pascua + 71) — the last three are the Monday after the
 *     Thursday that the Christian calendar puts 39, 60 and 68 days after
 *     Easter.
 */
class CalendarioFrioCommand extends Command
{
    protected $signature = 'crm:frio-calendario
        {--anio= : The year to fill (empty = the current one and the next one)}
        {--pais=CO : The country}
        {--simular : Report what would be written without writing}';

    protected $description = 'Llena el calendario laboral (festivos de Colombia) que usa el motor de contacto frío';

    /**
     * The holidays of a fixed date.
     */
    private const FIJOS = [
        '01-01' => 'Año Nuevo',
        '05-01' => 'Día Nacional del Trabajo',
        '07-20' => 'Declaración de Independencia',
        '08-07' => 'Batalla de Boyacá',
        '12-08' => 'Inmaculada Concepción de la Virgen',
        '12-25' => 'Navidad',
    ];

    /**
     * The holidays that move to the first Monday on or after a date (the
     * Ley Emiliani).
     */
    private const TRASLADADOS = [
        '01-06' => 'Epifanía (Día de los Reyes Magos)',
        '03-19' => 'San José',
        '06-29' => 'San Pedro y San Pablo',
        '07-09' => 'Virgen de Chiquinquirá',
        '08-15' => 'Asunción de la Virgen',
        '10-12' => 'Día de la Diversidad Étnica y Cultural de la Nación Colombiana',
        '11-01' => 'Día de Todos los Santos',
        '11-11' => 'Independencia de Cartagena',
    ];

    public function handle(): int
    {
        $pais = (string) $this->option('pais');

        $anios = $this->option('anio')
            ? [(int) $this->option('anio')]
            : [(int) now()->year, (int) now()->year + 1];

        $escritos = 0;

        foreach ($anios as $anio) {
            foreach ($this->festivosDe((int) $anio) as $festivo) {
                if ($this->option('simular')) {
                    $escritos++;
                    $this->line("  {$festivo['fecha']} ({$festivo['nombre']})");

                    continue;
                }

                Festivo::updateOrCreate(
                    ['fecha' => $festivo['fecha'], 'pais' => $pais],
                    ['nombre' => $festivo['nombre'], 'tipo' => $festivo['tipo']],
                );

                $escritos++;
            }
        }

        $this->info($this->option('simular')
            ? "Festivos que se escribirían: {$escritos}."
            : "Festivos escritos: {$escritos}.");

        return self::SUCCESS;
    }

    /**
     * The holidays of a year, with their dates.
     *
     * @return array<int, array{fecha:string,nombre:string,tipo:string}>
     */
    private function festivosDe(int $anio): array
    {
        $festivos = [];

        foreach (self::FIJOS as $mesDia => $nombre) {
            [$mes, $dia] = explode('-', $mesDia);

            $festivos[] = [
                'fecha' => sprintf('%04d-%02d-%02d', $anio, (int) $mes, (int) $dia),
                'nombre' => $nombre,
                'tipo' => 'fijo',
            ];
        }

        foreach (self::TRASLADADOS as $mesDia => $nombre) {
            [$mes, $dia] = explode('-', $mesDia);

            $fijo = CarbonImmutable::create($anio, (int) $mes, (int) $dia)->startOfDay();

            $festivos[] = [
                // "El primer lunes a partir de X": when X IS a Monday, the
                // holiday is X itself (not the Monday of the next week).
                'fecha' => $this->primerLunes($fijo)->toDateString(),
                'nombre' => $nombre,
                'tipo' => 'trasladado',
            ];
        }

        $pascua = $this->pascua($anio);

        $semanaSanta = [
            -3 => 'Jueves Santo',
            -2 => 'Viernes Santo',
            43 => 'Ascensión de Jesús',
            64 => 'Corpus Christi',
            71 => 'Sagrado Corazón',
        ];

        foreach ($semanaSanta as $desplazamiento => $nombre) {
            $festivos[] = [
                'fecha' => $pascua->addDays($desplazamiento)->toDateString(),
                'nombre' => $nombre,
                'tipo' => 'pascua',
            ];
        }

        // The order does not matter for the calendar, but a stable one
        // makes the report readable.
        usort($festivos, fn (array $a, array $b): int => $a['fecha'] <=> $b['fecha']);

        return $festivos;
    }

    /**
     * The first Monday on or after the given date.
     *
     * When the date IS a Monday, it is returned as it is: the Ley
     * Emiliani moves the holiday to the Monday of its own week, not to
     * the Monday of the next one.
     */
    private function primerLunes(CarbonImmutable $fecha): CarbonImmutable
    {
        // Carbon counts the days of the week from Sunday (0) to Saturday (6).
        $dias = (1 - $fecha->dayOfWeek + 7) % 7;

        return $fecha->addDays($dias);
    }

    /**
     * The Sunday of Easter of a year (the anonymous Gregorian algorithm).
     */
    private function pascua(int $anio): CarbonImmutable
    {
        $a = $anio % 19;
        $b = intdiv($anio, 100);
        $c = $anio % 100;
        $d = intdiv($b, 4);
        $e = $b % 4;
        $f = intdiv($b + 8, 25);
        $g = intdiv($b - $f + 1, 3);
        $h = (19 * $a + $b - $d - $g + 15) % 30;
        $i = intdiv($c, 4);
        $k = $c % 4;
        $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);

        $mes = intdiv($h + $l - 7 * $m + 114, 31);
        $dia = (($h + $l - 7 * $m + 114) % 31) + 1;

        return CarbonImmutable::create($anio, $mes, $dia)->startOfDay();
    }
}
