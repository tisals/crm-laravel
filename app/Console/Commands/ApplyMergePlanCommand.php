<?php

namespace App\Console\Commands;

use App\Application\Services\MergeEntidadesService;
use Illuminate\Console\Command;

/**
 * crm:apply-merge-plan — Aplicar el PLAN de unificación de duplicados.
 *
 * El plan lo arma `crm:plan-merge-duplicados` (CSV con una fila por
 * pareja). Este comando lo APLICA de a una, con el mismo merge del par a
 * par (`crm:merge-entities`, que vive en `MergeEntidadesService`).
 *
 * Las filas vienen con una columna `seguro`:
 *   - 1 = la unificación está revisada y se puede aplicar.
 *   - 0 = es un caso "A REVISAR": NO se aplica salvo que se pida con
 *     `--incluir-inseguras`.
 *
 * El orden NO es el del CSV: si una entidad es huérfana en una fila y
 * ganadora en otra, la fila donde es ganadora va PRIMERO (si no, sus
 * datos se irían a una entidad que después se borra).
 *
 * Cada merge va en su propia transacción: un fallo no tira el trabajo
 * hecho. Al final se informa lo aplicado, lo saltado y lo fallado.
 *
 * Uso:
 *   php artisan crm:apply-merge-plan --dry-run
 *   php artisan crm:apply-merge-plan
 */
class ApplyMergePlanCommand extends Command
{
    /**
     * Rows of the plan that were dropped because they repeat a pair (the
     * plan exports a pair twice when it matches by NIT and by name) or
     * because the orphan has two winners (that one needs a person).
     */
    private int $repetidas = 0;

    /** @var array<int, string> */
    private array $ambiguas = [];

    /**
     * Rows of the plan that could not be read (wrong number of fields).
     */
    private int $malFormadas = 0;

    /** @var array<int, string> */
    private array $ejemplosMalFormadas = [];

    protected $signature = 'crm:apply-merge-plan
        {--file= : CSV del plan (por defecto storage/app/plan_merge.csv)}
        {--dry-run : Solo mostrar lo que se haría, sin tocar nada}
        {--limit=0 : Aplicar solo las primeras N parejas (0 = todas)}
        {--incluir-inseguras : Aplicar tambien las filas con seguro=0}';

    protected $description = 'Aplicar el plan de unificación de entidades duplicadas (CSV)';

    public function handle(): int
    {
        $archivo = (string) ($this->option('file') ?: storage_path('app/plan_merge.csv'));
        $dryRun = (bool) $this->option('dry-run');
        $limite = (int) $this->option('limit');
        $incluirInseguras = (bool) $this->option('incluir-inseguras');

        if (! is_file($archivo)) {
            $this->error("No existe el plan: {$archivo}");

            return self::FAILURE;
        }

        $filas = $this->leerPlan($archivo);

        if ($filas === []) {
            $this->error('El plan está vacío.');

            return self::FAILURE;
        }

        $usables = array_values(array_filter(
            $filas,
            fn (array $f) => $incluirInseguras || (int) ($f['seguro'] ?? 0) === 1
        ));

        $descartadas = count($filas) - count($usables);

        if ($limite > 0) {
            $usables = array_slice($usables, 0, $limite);
        }

        $this->info('════════════════════════════════════════════════════════════');
        $this->info(' Unificación de entidades duplicadas');
        $this->info('════════════════════════════════════════════════════════════');
        $this->info("  Plan:      {$archivo}");
        $this->info("  Parejas:   " . count($filas) . ' en el plan');
        $this->info("  Seguras:   " . count($usables) . ' a aplicar');

        if ($descartadas > 0) {
            $this->info("  A REVISAR: {$descartadas} (no se aplican sin --incluir-inseguras)");
        }

        if ($dryRun) {
            $this->info('  Modo:      DRY-RUN (no se toca nada)');
        }

        $this->info('════════════════════════════════════════════════════════════');
        $this->line('');

        $orden = $this->ordenar($usables);

        if ($this->repetidas > 0) {
            $this->line('');
            $this->warn(sprintf('  %d fila(s) del plan se descartaron por estar repetidas (la pareja coincide por NIT y por nombre: se unifica una vez).', $this->repetidas));
        }

        foreach ($this->ambiguas as $ambigua) {
            $this->warn('  ! '.$ambigua.' — se aplicó la primera; la otra necesita una decisión.');
        }

        if ($this->malFormadas > 0) {
            $this->warn(sprintf('  %d fila(s) del plan están mal formadas y se saltaron.', $this->malFormadas));

            foreach (array_slice($this->ejemplosMalFormadas, 0, 5) as $ejemplo) {
                $this->warn('    '.$ejemplo);
            }
        }

        $servicio = app(MergeEntidadesService::class);

        $aplicados = 0;
        $saltados = 0;
        $fallidos = 0;
        $movidos = 0;

        foreach ($orden as $fila) {
            $winnerId = (int) $fila['id_ganadora'];
            $loserId = (int) $fila['id_huerfana'];

            $motivoSalta = $this->motivoParaSaltar($servicio, $winnerId, $loserId);

            if ($motivoSalta !== null) {
                $saltados++;
                $this->line(sprintf('  · SKIP %-6s %-6s %s', $winnerId, $loserId, $motivoSalta));

                continue;
            }

            if ($dryRun) {
                $resumen = $servicio->resumen($winnerId, $loserId);
                $que = $resumen['mover'];
                $cuantos = array_sum($que) + $resumen['contactos']->count() + $resumen['entidad_usuario'] + $resumen['app_entidad'] + $resumen['suscriptores'];
                $movidos += $cuantos;
                $aplicados++;

                $this->line(sprintf('  · DRY   %-6s %-6s %-45s %d registros', $winnerId, $loserId, $this->etiqueta($fila), $cuantos));

                continue;
            }

            try {
                $aplicado = $servicio->aplicar($winnerId, $loserId);
                $aplicados++;
                $movidos += array_sum($aplicado);
                $this->line(sprintf('  ✓ OK   %-6s %-6s %-45s %d registros', $winnerId, $loserId, $this->etiqueta($fila), array_sum($aplicado)));
            } catch (\Throwable $e) {
                $fallidos++;
                $this->line(sprintf('  ✗ FAIL %-6s %-6s %s', $winnerId, $loserId, $e->getMessage()));
                $this->warn('    (el resto del plan sigue: cada merge va en su propia transacción)');
            }
        }

        $this->line('');
        $this->info('════════════════════════════════════════════════════════════');
        $this->info(' Resumen');
        $this->info('════════════════════════════════════════════════════════════');
        $this->line(sprintf('  - %-26s %d', $dryRun ? 'parejas (simuladas)' : 'parejas aplicadas', $aplicados));
        $this->line(sprintf('  - %-26s %d', 'parejas saltadas', $saltados));
        $this->line(sprintf('  - %-26s %d', 'parejas fallidas', $fallidos));
        $this->line(sprintf('  - %-26s %d', 'registros movidos', $movidos));
        $this->line(sprintf('  - %-26s %d', 'filas repetidas del plan', $this->repetidas));
        $this->line(sprintf('  - %-26s %d', 'filas mal formadas', $this->malFormadas));

        if ($dryRun) {
            $this->line('');
            $this->warn('DRY-RUN: nada se modificó. Re-correr sin --dry-run para aplicar.');
        }

        return $fallidos > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * The plan's rows, with the columns by name.
     *
     * A row with the WRONG number of fields is SKIPPED and counted: one
     * malformed row (a name with an unquoted comma, a truncated line) must
     * not take the whole unification down, and it must not pass unnoticed
     * either.
     *
     * @return array<int, array<string, string>>
     */
    private function leerPlan(string $archivo): array
    {
        $manejador = fopen($archivo, 'r');

        if ($manejador === false) {
            return [];
        }

        $encabezado = fgetcsv($manejador);

        if ($encabezado === false) {
            fclose($manejador);

            return [];
        }

        // El CSV puede venir con BOM (PowerShell lo mete): se limpia.
        $encabezado[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $encabezado[0]);

        $filas = [];
        $linea = 1;

        while (($datos = fgetcsv($manejador)) !== false) {
            $linea++;

            if (count($datos) !== count($encabezado)) {
                $this->malFormadas++;
                $this->ejemplosMalFormadas[] = sprintf('línea %d (%d campos, se esperaban %d)', $linea, count($datos), count($encabezado));

                continue;
            }

            $fila = array_combine($encabezado, $datos);

            if ($fila !== false) {
                $filas[] = $fila;
            }
        }

        fclose($manejador);

        return $filas;
    }

    /**
     * The order in which the pairs are applied.
     *
     * If an entity is the orphan in one row and the winner in another, the
     * row where it is the winner goes FIRST: otherwise its data would move
     * to an entity that is about to be buried.
     *
     * @param  array<int, array<string, string>>  $filas
     * @return array<int, array<string, string>>
     */
    private function ordenar(array $filas): array
    {
        $limpio = $this->deduplicar($filas);
        $filas = $limpio['filas'];

        $this->repetidas = $limpio['repetidas'];
        $this->ambiguas = $limpio['ambiguas'];

        $ordenadas = [];
        $visitadas = [];

        // Depth-first: a row waits for the rows that feed its orphan.
        $visitar = function (int $indice) use (&$visitar, &$ordenadas, &$visitadas, $filas): void {
            if (isset($visitadas[$indice])) {
                return;
            }

            $visitadas[$indice] = true;

            $loserId = (int) $filas[$indice]['id_huerfana'];

            // The rows where the ORPHAN of this row is the winner: they go
            // first. The orphan has to absorb its own before it is
            // absorbed (otherwise its data would be left behind).
            foreach ($filas as $otro => $fila) {
                if ($otro === $indice) {
                    continue;
                }

                if ((int) $fila['id_ganadora'] === $loserId) {
                    $visitar($otro);
                }
            }

            $ordenadas[] = $filas[$indice];
        };

        foreach (array_keys($filas) as $indice) {
            $visitar($indice);
        }

        return $ordenadas;
    }

    /**
     * The same pair twice in the plan is applied once. And an entity that
     * is the orphan in TWO pairs is ambiguous: the second one is dropped
     * (the first one moves its data, and there is nothing left to move).
     *
     * Nothing is dropped in SILENCE: the counters go to the report.
     *
     * @param  array<int, array<string, string>>  $filas
     * @return array{filas: array<int, array<string, string>>, repetidas: int, ambiguas: array<int, string>}
     */
    private function deduplicar(array $filas): array
    {
        $vistos = [];
        $huerfanos = [];
        $quedan = [];
        $repetidas = 0;
        $ambiguas = [];

        foreach ($filas as $fila) {
            $winnerId = (int) $fila['id_ganadora'];
            $loserId = (int) $fila['id_huerfana'];

            if ($winnerId === $loserId) {
                continue;
            }

            $llave = $winnerId.'>'.$loserId;

            if (isset($vistos[$llave])) {
                // El plan exporta dos veces la pareja que coincide por
                // NIT y por nombre: se aplica una sola vez.
                $repetidas++;

                continue;
            }

            $vistos[$llave] = true;

            if (isset($huerfanos[$loserId])) {
                // Ambiguo: la entidad es huérfana de dos parejas. No se
                // puede absorber en las dos: se deja la primera y se
                // reporta (esto lo tiene que ver una persona).
                $ambiguas[] = sprintf('la huerfana %d es huérfana de %d y de %d', $loserId, $huerfanos[$loserId], $winnerId);
                $repetidas++;

                continue;
            }

            $huerfanos[$loserId] = $winnerId;
            $quedan[] = $fila;
        }

        return [
            'filas' => $quedan,
            'repetidas' => $repetidas,
            'ambiguas' => $ambiguas,
        ];
    }

    /**
     * Why this pair cannot be applied (null = it can).
     */
    private function motivoParaSaltar(MergeEntidadesService $servicio, int $winnerId, int $loserId): ?string
    {
        if ($servicio->estaBorrada($winnerId)) {
            return 'la ganadora ya fue unificada';
        }

        if ($servicio->estaBorrada($loserId)) {
            return 'la huérfana ya fue unificada';
        }

        if (! $servicio->existe($winnerId)) {
            return 'la ganadora no existe';
        }

        if (! $servicio->existe($loserId)) {
            return 'la huérfana no existe';
        }

        return null;
    }

    /**
     * A short label of the pair, for the report.
     *
     * @param  array<string, string>  $fila
     */
    private function etiqueta(array $fila): string
    {
        $ganadora = trim((string) ($fila['nombre_ganadora'] ?? ''));
        $huerfana = trim((string) ($fila['nombre_huerfana'] ?? ''));

        if ($ganadora === '') {
            return $huerfana;
        }

        if ($huerfana === '' || $ganadora === $huerfana) {
            return $ganadora;
        }

        return $ganadora.' ← '.$huerfana;
    }
}
