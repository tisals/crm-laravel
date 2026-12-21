<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * crm:plan-merge-duplicados — El plan de la limpieza de duplicados.
 *
 * No modifica NADA: solo dice qué entidades son la misma empresa y a cuál
 * sobrevive. Es el informe que se revisa antes de fusionar.
 *
 * Dos maneras de ser la misma empresa:
 *   - el MISMO NIT (la prueba): no hay duda, la segunda es una copia.
 *   - el MISMO nombre normalizado (sin S.A.S., sin tildes): hay que
 *     mirarlo, porque dos empresas distintas pueden llamarse igual.
 *
 * La ganadora es la que mas datos tiene (contactos, oportunidades,
 * servicios, apps, usuarios, suscriptores): la copia se queda con lo
 * poco y la original con lo mucho.
 */
class PlanMergeDuplicadosCommand extends Command
{
    /**
     * The legal forms of a company, as they are written at the END of the
     * registry name.
     *
     * They are compared against the name WITHOUT spaces and dots, so
     * "S.A.S.", "S. A. S." and "SAS" are the same form.
     */
    private const FORMAS_JURIDICAS = [
        'SAS', 'SA', 'SASA', 'LTDA', 'LIMITADA', 'EIRL', 'ENI', 'SAE', 'SAPI', 'SDE',
    ];

    protected $signature = 'crm:plan-merge-duplicados
        {--export= : Escribe el plan en un CSV}
        {--limit=0 : Maximo de grupos a listar (0 = todos)}';

    protected $description = 'Informa que entidades son duplicados y cual sobrevive (no modifica nada)';

    public function handle(): int
    {
        $porNit = $this->gruposPorNit();
        $porNombre = $this->gruposPorNombre(array_keys($porNit));

        $todos = array_merge($porNit, $porNombre);

        if ($todos === []) {
            $this->info('No hay duplicados.');

            return self::SUCCESS;
        }

        $this->info(sprintf(
            '%d grupos de duplicados: %d por NIT (misma empresa, sin duda) y %d por nombre (revisar).',
            count($todos),
            count($porNit),
            count($porNombre),
        ));

        $filas = [];
        $aRevisar = [];

        foreach ($todos as $grupo) {
            $ganadora = $this->ganadora($grupo['entidades']);
            $perdedoras = array_values(array_filter($grupo['entidades'], fn ($e) => $e['id'] !== $ganadora['id']));

            // El grupo es SEGURO cuando todas las entidades tienen el
            // MISMO nombre normalizado: es la misma empresa escrita de
            // dos maneras ("POLINTER S.A.S" y "POLINTER SAS").
            //
            // Cuando el nombre NO coincide, el NIT puede estar mal: el
            // enriquecimiento le puso a una empresa el numero de otra
            // (nueve fundaciones distintas con el NIT 901697434, por
            // ejemplo). Fusionar ahi BORRA empresas reales, asi que esos
            // grupos no se tocan: se listan para que alguien los mire.
            $nombres = array_unique(array_map(fn ($e) => $this->normalizaNombre((string) $e['nombre']), $grupo['entidades']));
            $seguro = count($nombres) === 1;

            foreach ($perdedoras as $perdedora) {
                $fila = [
                    'motivo' => $grupo['motivo'],
                    'clave' => $grupo['clave'],
                    'seguro' => $seguro ? 1 : 0,
                    'id_ganadora' => $ganadora['id'],
                    'nombre_ganadora' => $ganadora['nombre'],
                    'id_huerfana' => $perdedora['id'],
                    'nombre_huerfana' => $perdedora['nombre'],
                    'datos_ganadora' => $ganadora['datos'],
                    'datos_huerfana' => $perdedora['datos'],
                    'contactos' => $perdedora['contactos'],
                    'oportunidades' => $perdedora['oportunidades'],
                    'seguimientos' => $perdedora['seguimientos'],
                    'apps' => $perdedora['apps'],
                    'usuarios' => $perdedora['usuarios'],
                    'suscriptores' => $perdedora['suscriptores'],
                ];

                if ($seguro) {
                    $filas[] = $fila;
                } else {
                    $aRevisar[] = $fila;
                }
            }
        }

        $limite = (int) $this->option('limit');

        if ($limite > 0) {
            $filas = array_slice($filas, 0, $limite);
        }

        $this->line('');
        $this->line(sprintf('SEGUROS: se fusionarían %d entidades huérfanas.', count($filas)));
        $this->line('');

        foreach (array_slice($filas, 0, 25) as $fila) {
            $this->line(sprintf(
                '  %-8s #%-5d %-34s -> #%-5d %-34s (ct=%d op=%d sg=%d app=%d usr=%d sus=%d)',
                $fila['motivo'],
                $fila['id_huerfana'],
                mb_substr((string) $fila['nombre_huerfana'], 0, 34),
                $fila['id_ganadora'],
                mb_substr((string) $fila['nombre_ganadora'], 0, 34),
                $fila['contactos'],
                $fila['oportunidades'],
                $fila['seguimientos'],
                $fila['apps'],
                $fila['usuarios'],
                $fila['suscriptores'],
            ));
        }

        if (count($filas) > 25) {
            $this->line(sprintf('  ... y %d más.', count($filas) - 25));
        }

        $this->line('');
        $this->warn(sprintf(
            'A REVISAR (NO se fusionan): %d entidades en %d grupos donde el NIT o el nombre no coinciden. El enriquecimiento les puso a unas empresas el numero de otra.',
            count($aRevisar),
            count($aRevisar),
        ));

        foreach (array_slice($aRevisar, 0, 15) as $fila) {
            $this->line(sprintf(
                '  %-8s %-14s #%-5d %-34s -> #%-5d %-30s',
                $fila['motivo'],
                $fila['clave'],
                $fila['id_huerfana'],
                mb_substr((string) $fila['nombre_huerfana'], 0, 34),
                $fila['id_ganadora'],
                mb_substr((string) $fila['nombre_ganadora'], 0, 30),
            ));
        }

        if (count($aRevisar) > 15) {
            $this->line(sprintf('  ... y %d más.', count($aRevisar) - 15));
        }

        $export = $this->option('export');

        if ($export) {
            $todas = array_merge($filas, $aRevisar);

            if ($todas === []) {
                $todas = [[
                    'motivo' => '', 'clave' => '', 'seguro' => '', 'id_ganadora' => '', 'nombre_ganadora' => '',
                    'id_huerfana' => '', 'nombre_huerfana' => '', 'datos_ganadora' => '', 'datos_huerfana' => '',
                    'contactos' => '', 'oportunidades' => '', 'seguimientos' => '', 'apps' => '',
                    'usuarios' => '', 'suscriptores' => '',
                ]];
            }

            $f = fopen($export, 'w');

            if ($f === false) {
                $this->error("No se pudo escribir el CSV en {$export}");

                return self::FAILURE;
            }

            fputcsv($f, array_keys($todas[0]));

            foreach ($todas as $fila) {
                fputcsv($f, $fila);
            }

            fclose($f);

            $this->line('');
            $this->info("Plan escrito en {$export} (columna 'seguro': 1 = se fusiona, 0 = a revisar)");
        }

        $this->line('');
        $this->warn('Este comando NO modifica nada. La fusión se hace con: crm:merge-entities <ganadora> <huerfana>');

        return self::SUCCESS;
    }

    /**
     * Los grupos por NIT: la misma empresa con el numero repetido.
     *
     * @return array<string, array{motivo:string,clave:string,entidades:array<int, array<string, mixed>>}>
     */
    private function gruposPorNit(): array
    {
        $grupos = [];

        foreach ($this->entidades() as $entidad) {
            $nit = $this->normalizaNit((string) ($entidad['nit'] ?? $entidad['identificacion'] ?? ''));

            if ($nit === '') {
                continue;
            }

            $grupos[$nit][] = $entidad;
        }

        $salida = [];

        foreach ($grupos as $nit => $entidades) {
            if (count($entidades) < 2) {
                continue;
            }

            $salida[$nit] = ['motivo' => 'nit', 'clave' => $nit, 'entidades' => $entidades];
        }

        return $salida;
    }

    /**
     * Los grupos por nombre normalizado (los que NO comparten NIT: si lo
     * compartieran, ya estan en el grupo de arriba).
     *
     * @param  array<int, string>  $yaAgrupados
     * @return array<string, array{motivo:string,clave:string,entidades:array<int, array<string, mixed>>}>
     */
    private function gruposPorNombre(array $yaAgrupados): array
    {
        $grupos = [];

        foreach ($this->entidades() as $entidad) {
            $nombre = $this->normalizaNombre((string) ($entidad['nombre'] ?? ''));

            if ($nombre === '') {
                continue;
            }

            $grupos[$nombre][] = $entidad;
        }

        $salida = [];

        foreach ($grupos as $nombre => $entidades) {
            if (count($entidades) < 2) {
                continue;
            }

            // Si el grupo ya se resolvio por NIT, no se repite.
            $nits = array_unique(array_map(fn ($e) => $this->normalizaNit((string) ($e['nit'] ?? $e['identificacion'] ?? '')), $entidades));
            $nits = array_values(array_filter($nits));

            if (count($nits) === 1 && in_array($nits[0], $yaAgrupados, true)) {
                continue;
            }

            $salida[$nombre] = ['motivo' => 'nombre', 'clave' => $nombre, 'entidades' => $entidades];
        }

        return $salida;
    }

    /**
     * Every living entity, with the data that decides who survives.
     *
     * @return array<int, array<string, mixed>>
     */
    private function entidades(): array
    {
        return DB::table('entidad')
            ->whereNull('entidad.deleted_at')
            ->orderBy('entidad.id')
            ->get([
                'entidad.id',
                'entidad.nombre',
                'entidad.nit',
                'entidad.identificacion',
                'entidad.dominio',
            ])
            ->map(function ($entidad): array {
                $id = (int) $entidad->id;

                $contactos = DB::table('contacto')->where('entidad_id', $id)->count();
                $oportunidades = DB::table('oportunidad')->where('entidad_id', $id)->count();
                $seguimientos = DB::table('seguimiento')->where('entidad_id', $id)->count();
                $apps = DB::table('app_entidad')->where('entidad_id', $id)->count();
                $usuarios = DB::table('entidad_usuario')->where('entidad_id', $id)->count();
                $suscriptores = DB::table('frio_suscriptor')->where('entidad_id', $id)->count();

                return [
                    'id' => $id,
                    'nombre' => $entidad->nombre,
                    'nit' => $entidad->nit,
                    'identificacion' => $entidad->identificacion,
                    'dominio' => $entidad->dominio,
                    'contactos' => $contactos,
                    'oportunidades' => $oportunidades,
                    'seguimientos' => $seguimientos,
                    'apps' => $apps,
                    'usuarios' => $usuarios,
                    'suscriptores' => $suscriptores,
                    'datos' => $contactos + $oportunidades + $seguimientos + $apps + $usuarios + $suscriptores,
                ];
            })
            ->all();
    }

    /**
     * The one that survives.
     *
     * The rule (the owner's): the winner is the one whose name ENDS with
     * the legal form (SAS, S.A.S., LTDA, SA, S.A., S. A. S., S. A.) and
     * that has the NIT. The legal form at the END is the sign of the
     * registry name; the copy made by the import ("POLINTER" for
     * "POLINTER S.A.S.") is the one that has to go.
     *
     * On a tie (both with the legal form and the NIT, or neither), the
     * one with the most data wins, and then the oldest: the one that was
     * there first.
     *
     * @param  array<int, array<string, mixed>>  $entidades
     * @return array<string, mixed>
     */
    private function ganadora(array $entidades): array
    {
        usort($entidades, function (array $a, array $b): int {
            // Descending: the first one after the sort is the winner.
            return [
                $this->tieneFormaJuridica($b['nombre']) ? 1 : 0,
                $this->tieneNit($b) ? 1 : 0,
                $b['datos'],
                $a['id'],
            ] <=> [
                $this->tieneFormaJuridica($a['nombre']) ? 1 : 0,
                $this->tieneNit($a) ? 1 : 0,
                $a['datos'],
                $b['id'],
            ];
        });

        return $entidades[0];
    }

    /**
     * Whether the name ENDS with the legal form of the company.
     *
     * "POLINTER S.A.S." yes; "POLINTER" no; "S.A.S. POLINTER" no (the
     * form is not at the end).
     *
     * The comparison is against the LAST WORD of the name (with the
     * dots removed), not against a suffix: "CASA" and "EMPRESA" end in
     * "SA" but they are not a legal form, they are a word.
     */
    private function tieneFormaJuridica(string $nombre): bool
    {
        $palabras = explode(' ', $this->normalizaParaForma($nombre));
        $ultima = (string) end($palabras);

        return in_array($ultima, self::FORMAS_JURIDICAS, true);
    }

    /**
     * The name for the comparison of the legal form: without accents,
     * without dots and without extra spaces, so "S. A. S." and "S.A.S."
     * are the same word.
     */
    private function normalizaParaForma(string $nombre): string
    {
        $normalizado = (string) preg_replace('/\s+/u', ' ', trim($nombre));
        $normalizado = str_replace('.', '', $normalizado);

        return mb_strtoupper((string) \Illuminate\Support\Str::ascii($normalizado));
    }

    /**
     * Whether the entity has its tax id (the NIT is the business key).
     */
    private function tieneNit(array $entidad): bool
    {
        return $this->normalizaNit((string) ($entidad['identificacion'] ?? '')) !== ''
            || $this->normalizaNit((string) ($entidad['nit'] ?? '')) !== '';
    }

    private function normalizaNit(string $nit): string
    {
        return (string) preg_replace('/[^0-9]/', '', $nit);
    }

    /**
     * The name without the legal form: "POLINTER S.A.S" and "POLINTER SAS"
     * are the same company.
     */
    private function normalizaNombre(string $nombre): string
    {
        // Las tildes no son una diferencia: "TECNOLOGÍA DE OFICINA" y
        // "TECNOLOGIA DE OFICINA" son la misma empresa.
        $nombre = \Illuminate\Support\Str::ascii($nombre);
        $nombre = (string) preg_replace('/[^a-z0-9\s]/u', ' ', mb_strtolower($nombre));
        $nombre = (string) preg_replace('/\b(s\s*a\.?\s*s\.?|ltda\.?|s\.?\s*a\.?|e\.?\s*u\.?|inc\.?|corp\.?)\b/', ' ', $nombre);
        $nombre = (string) preg_replace('/\s+/', ' ', $nombre);

        return trim($nombre);
    }
}
