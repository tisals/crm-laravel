<?php

namespace Database\Seeders;

use App\Application\Services\DigitoVerificacionNit;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class EntidadCsvSeeder extends Seeder
{
    use CsvSeederTrait;

    /**
     * Las columnas que el CSV ACTUALIZA (los datos de la ficha: son del
     * cliente y el CSV es su fuente).
     *
     * `updated_at` NO esta: es metadata del CRM, no del cliente (el CSV
     * es mas viejo que el ultimo toque de la ficha).
     *
     * @var array<int, string>
     */
    private const COLUMNAS_ACTUALIZABLES = [
        'nombre',
        'nombre_comercial',
        'direccion',
        'ciudad_cod',
        'logo',
        'tipo_persona',
        'tipo_id',
        'estado',
        'cliente_desde',
    ];

    /**
     * Las columnas del ENRIQUECIMIENTO que el CSV tambien trae: solo se
     * RELLENAN los huecos. Lo que la ficha ya tiene no se pisa: la fuente
     * mas autoritativa es el registro, y volver a consultarlo cuesta.
     *
     * @var array<int, string>
     */
    private const COLUMNAS_DEL_ENRIQUECIMIENTO = [
        'dominio',
    ];

    /**
     * Map estado from CSV numeric codes using maestros.csv reference:
     * 25 → Cliente (Etapa_contacto)
     * 26 → Propia (Etapa_contacto)
     * 24 → Prospecto (Etapa_contacto)
     * 27 → Inactivo (Etapa_contacto)
     * Also handles text values for backward compatibility.
     */
    protected function mapEstado(?string $value): string
    {
        if (! $value) {
            return 'Prospecto';
        }

        // Numeric codes from maestros.csv (Etapa_contacto)
        return match ($value) {
            '25' => 'Prospecto',
            '26' => 'Cliente',
            '27' => 'Propia',
            '28' => 'Inactivo',
            '1' => 'Activo',     // Estado
            '2' => 'Inactivo',   // Estado
            '3' => 'Pendiente',  // Estado
            default => $this->mapEstadoTexto($value),
        };
    }

    protected function mapEstadoTexto(string $value): string
    {
        $lower = strtolower(trim($value));

        return match ($lower) {
            'activo', 'cliente' => 'Activo',
            'inactivo' => 'Inactivo',
            'prospecto' => 'Prospecto',
            'propia' => 'Propia',
            default => 'Prospecto',
        };
    }

    /**
     * Map tipo_persona from CSV numeric codes using maestros.csv:
     * 17 → Natural (PN - Persona Natural)
     * 18 → Juridica (PJ - Persona Jurídica)
     */
    protected function mapTipoPersona(?string $value): string
    {
        return match ($value) {
            '17' => 'Natural',
            '18' => 'Juridica',
            default => $value === 'Juridica' ? 'Juridica' : 'Natural',
        };
    }

    /**
     * Map tipo_id from CSV using maestros.csv (tipo_identificacion):
     * 14 → NIT, 15 → CE, 16 → CC
     */
    protected function mapTipoId(?string $value): ?string
    {
        return match ($value) {
            '14' => 'NIT',
            '15' => 'CE',
            '16' => 'CC',
            default => $value ? strtoupper(trim($value)) : null,
        };
    }

    /**
     * Build a lookup map of city name → cod_municipio in one query.
     */
    protected function buildCityMap(): array
    {
        $cities = DB::table('ciudades')->get(['nombre', 'cod_municipio']);
        $map = [];
        foreach ($cities as $city) {
            $map[strtolower(trim($city->nombre))] = $city->cod_municipio;
        }

        return $map;
    }

    protected function findCiudadCod(?string $cityName, array $cityMap): ?string
    {
        if (! $cityName) {
            return null;
        }

        $normalized = strtolower(trim($cityName));
        $normalized = str_replace(['dc', 'd.c.', 'd.c', 'bogotá dc', 'bogotá d.c.'], 'bogotá', $normalized);
        $normalized = preg_replace('/\s+/', ' ', $normalized);

        // Exact match
        if (isset($cityMap[$normalized])) {
            return $cityMap[$normalized];
        }

        // Partial match — iterate (fast enough for ~1100 cities)
        foreach ($cityMap as $name => $code) {
            if (str_contains($name, $normalized) || str_contains($normalized, $name)) {
                return $code;
            }
        }

        return null;
    }

    /**
     * Aggressive entity name normalization: removes ALL variations of legal suffixes
     * (SAS, S.A.S., S. A. S., s a s, LTDA, L T D A, SA, E.U., S. en C., Inc, Corp, etc.),
     * punctuation, stop words — returns only the identifying core of the name.
     */
    protected function normalizeEntityName(string $name): string
    {
        $name = strtolower(trim($name));

        // Normalize spaces around punctuation
        $name = preg_replace('/\s*\.\s*/', '.', $name);
        $name = preg_replace('/\s*-\s*/', '-', $name);

        // Remove all known legal suffixes (order: specific → generic)
        $suffixPatterns = [
            '/^s\.?\s*a\.?\s*s\.?\s*\b/',
            '/\b(s\.?\s*a\.?\s*s\.?)\s*$/',
            '/\b(s\s*a\s*s)\s*$/',
            '/\b(l\.?\s*t\.?\s*d\.?\s*a\.?)\s*$/',
            '/\b(l\s*t\s*d\s*a?)\s*$/',
            '/\b(s\.?\s*a\.?)\s*$/',
            '/\b(s\s*a)\s*$/',
            '/\b(e\.?\s*u\.?)\s*$/',
            '/\b(s\.?\s*e\.?\s*n\.?\s*c\.?)\s*$/',
            '/\b(inc\.?)\s*$/',
            '/\b(corp\.?)\s*$/',
            '/\b(ltda\.?)\s*$/',
            '/\b(sas)\s*$/',
            '/\b(eu)\s*$/',
            '/\b(s\.a)\s*$/',
        ];
        foreach ($suffixPatterns as $pattern) {
            $name = preg_replace($pattern, '', $name);
        }

        // Remove standalone suffix words
        $removeWords = [
            'sas', 'ltda', 'ltd', 'sa', 's.a', 's.a.s', 'e.u', 'eu',
            'inc', 'corp', 'foundation', 'fundacion', 'corporacion',
            'sociedad', 'anonima', 'cooperativa', 'asociacion',
        ];
        $words = explode(' ', $name);
        $words = array_filter($words, fn ($w) => ! in_array(trim($w), $removeWords));
        $name = implode(' ', $words);

        // Remove special chars and collapse spaces
        $name = preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $name);
        $name = preg_replace('/\s+/', ' ', $name);

        // Remove Spanish stop words
        $stopWords = ['y', 'de', 'del', 'la', 'los', 'las', 'el', 'en', 'para', 'con', 'sin', 'por', 'e', 'o', 'a', 'su', 'un', 'una'];
        $words = explode(' ', trim($name));
        $words = array_filter($words, fn ($w) => ! in_array(trim($w), $stopWords));
        $name = implode(' ', $words);

        return trim(preg_replace('/\s+/', ' ', $name));
    }

    public function run(): void
    {
        $csvFile = (string) config('crm.csv.rutas.entidades', $this->csvPath('Entidades.csv'));

        if (! file_exists($csvFile)) {
            $this->command->error("CSV file not found: {$csvFile}");

            return;
        }

        $jsonPath = database_path('csv/clientes_facturacion.json');
        $clientesFacturacion = file_exists($jsonPath) ? json_decode(file_get_contents($jsonPath), true) : ['nits' => [], 'names' => []];

        $cityMap = $this->buildCityMap();
        $rows = [];
        $skipped = 0;
        $cityLookups = 0;

        foreach ($this->parseCsv($csvFile) as $row) {
            $identificacion = $row['identificacion'] ?? null;

            if (empty($identificacion)) {
                $skipped++;

                continue;
            }

            $ciudadCod = null;
            $ciudadName = $row['ciudad'] ?? null;
            if ($ciudadName) {
                $ciudadCod = $this->findCiudadCod($ciudadName, $cityMap);
                if ($ciudadCod) {
                    $cityLookups++;
                }
            }

            // Cross-reference to determine if it is Cliente or Prospecto
            $isClient = false;
            $cleanNit = preg_replace('/[\.\-\s]/', '', $identificacion);
            if ($cleanNit) {
                if (in_array($cleanNit, $clientesFacturacion['nits'] ?? [])) {
                    $isClient = true;
                }
            }
            if (! $isClient) {
                $normalizedName = $this->normalizeEntityName($row['nombre'] ?? '');
                if (in_array($normalizedName, $clientesFacturacion['names'] ?? [])) {
                    $isClient = true;
                }
            }

            $estadoCsv = $this->mapEstado($row['estado'] ?? null);
            $estado = $isClient ? 'Cliente' : $estadoCsv;
            $fechaCreacion = $this->parseExcelDate($row['fecha_creacion'] ?? null) ?? now();
            $clienteDesde = $isClient ? $fechaCreacion : null;

            $rows[] = [
                'identificacion' => $identificacion,
                'tipo_persona' => $this->mapTipoPersona($row['tipo_persona'] ?? null),
                'tipo_id' => $this->mapTipoId($row['tipo_id'] ?? null),
                'nombre' => $row['nombre'] ?? 'Sin nombre',
                'nombre_comercial' => $row['nombre_comercial'] ?? null,
                'direccion' => $row['direccion'] ?? null,
                'ciudad_cod' => $ciudadCod,
                'dominio' => $row['dominio'] ?? null,
                'logo' => $row['logo'] ?? null,
                'estado' => $estado,
                'cliente_desde' => $clienteDesde,
                'created_at' => $fechaCreacion,
                'updated_at' => $this->parseExcelDate($row['fecha_actualizacion'] ?? null) ?? now(),
            ];
        }

        if (empty($rows)) {
            $this->command->warn('No valid rows found in CSV.');

            return;
        }

        if (config('crm.csv.modo') === 'actualizar') {
            $this->actualizar($rows, $skipped, $cityLookups);

            return;
        }

        DB::transaction(function () use ($rows) {
            $identificaciones = array_column($rows, 'identificacion');

            // Delete existing entities matching CSV data (by identification), but PRESERVE "Propia" brand entities
            DB::table('entidad')
                ->where('estado', '!=', 'Propia')
                ->whereIn('identificacion', $identificaciones)
                ->delete();

            // Skip CSV rows that would conflict with existing Propia entities (by NIT)
            $propiaNits = DB::table('entidad')
                ->where('estado', 'Propia')
                ->pluck('identificacion')
                ->all();

            $rows = array_values(array_filter($rows, fn ($r) =>
                ! in_array($r['identificacion'], $propiaNits)
            ));

            DB::table('entidad')->insert($rows);
        });

        $this->command->info('Entidades seeded: '.count($rows)." rows ({$skipped} skipped, {$cityLookups} city lookups).");
    }

    /**
     * Compara un valor del CSV con el de la ficha.
     *
     * Las fechas se comparan por DIA: el CSV trae '2016-02-16' y la base
     * '2016-02-16 00:00:00' (son el mismo dato).
     */
    private function mismoValor(string $columna, mixed $csv, mixed $actual): bool
    {
        if ($columna === 'cliente_desde') {
            return substr((string) $csv, 0, 10) === substr((string) $actual, 0, 10);
        }

        return (string) $csv === (string) $actual;
    }

    /**
     * El modo ACTUALIZAR: en vez de borrar las entidades que el CSV
     * menciona y volver a crearlas (que es lo que hace el seed, donde la
     * base se arma desde cero), se ACTUALIZA la ficha que ya existe.
     *
     * Por que importa: borrar y recrear tiraria abajo el enriquecimiento
     * (el NIT con digito, el CIIU, la clase de riesgo, el dominio), las
     * asignaciones comerciales y los ids (las oportunidades y los
     * contactos apuntan a la ficha por id).
     *
     * El match es por el NIT BASE (9 digitos): el CSV trae la base y la
     * base ya trae el NIT completo (con el digito de verificacion).
     *
     * Lo que NO se toca: `identificacion` (el NIT con digito), `nit`, el
     * id, las asignaciones, y las columnas del enriquecimiento (el
     * registro manda: solo se rellenan los huecos). Las fichas "Propia"
     * (la marca de la casa) tampoco se tocan.
     */
    private function actualizar(array $rows, int $skipped, int $cityLookups): void
    {
        $dryRun = (bool) config('crm.csv.dry_run', false);

        $datos = $this->entidadesParaImportar();
        $porBase = [];
        $porNombre = [];

        foreach ($datos['vivas'] as $ent) {
            $base = $this->nitBase($ent->identificacion ?: $ent->nit);

            if ($base !== '') {
                $porBase[$base][] = $ent;
            }

            $porNombre[$this->normalizeEntityName($ent->nombre)][] = $ent;
        }

        $actualizadas = 0;
        $creadas = 0;
        $sinCambios = 0;
        $propias = 0;
        $conflictos = 0;
        $viejas = 0;
        $detalle = [];

        // Los nombres de las fichas ENTERRADAS (fusionadas): el CSV es
        // mas viejo que la fusion, asi que su fila puede ser la de la
        // ficha que se entero (con su nombre viejo). Esa fila no se
        // aplica: la fusion es mas nueva.
        $nombresEnterrados = [];

        foreach ($datos['enterradas'] as $ent) {
            $nombresEnterrados[$this->normalizeEntityName($ent->nombre)] = true;
        }

        foreach ($rows as $row) {
            $nombreNormalizado = $this->normalizeEntityName((string) ($row['nombre'] ?? ''));

            if ($nombreNormalizado !== '' && isset($nombresEnterrados[$nombreNormalizado])) {
                $viejas++;
                $detalle[] = sprintf('VIEJA %s (el nombre es de una ficha que se fusiono: no se aplica)', $row['nombre'] ?? '?');

                continue;
            }

            $match = null;
            $base = $this->nitBase($row['identificacion'] ?? null);
            $ambiguo = false;

            if ($base !== '' && isset($porBase[$base])) {
                if (count($porBase[$base]) === 1) {
                    $match = $porBase[$base][0];
                } else {
                    // Varias fichas con el mismo NIT: no se adivina
                    // (las resuelve la unificacion, no el import).
                    $ambiguo = true;
                }
            } else {
                $nombre = $this->normalizeEntityName((string) ($row['nombre'] ?? ''));

                if ($nombre !== '' && isset($porNombre[$nombre])) {
                    if (count($porNombre[$nombre]) === 1) {
                        $match = $porNombre[$nombre][0];
                    } else {
                        $ambiguo = true;
                    }
                }
            }

            if ($ambiguo) {
                $conflictos++;
                $detalle[] = sprintf('CONFLICTO %s (el NIT o el nombre.matchea varias fichas)', $row['nombre'] ?? '?');

                continue;
            }

            // No esta en la base: es un cliente NUEVO.
            if ($match === null) {
                $nueva = $row;

                // El NIT con digito de verificacion: es la forma que
                // tienen las demas fichas del directorio (y la que leen
                // las apps).
                $completo = DigitoVerificacionNit::nitCompleto($row['identificacion'] ?? null);

                if ($completo !== null) {
                    $nueva['identificacion'] = $completo;
                }

                if ($dryRun) {
                    $creadas++;
                    $detalle[] = sprintf('NUEVA %s (%s)', $row['nombre'] ?? '?', $nueva['identificacion'] ?? '?');

                    continue;
                }

                DB::table('entidad')->insert([$nueva]);
                $creadas++;

                continue;
            }

            // La marca de la casa: no se toca.
            if ($match->estado === 'Propia') {
                $propias++;

                continue;
            }

            $cambios = [];

            foreach (self::COLUMNAS_ACTUALIZABLES as $columna) {
                $valor = $row[$columna] ?? null;

                if ($valor === null || $valor === '') {
                    continue;
                }

                if (! $this->mismoValor($columna, $valor, $match->{$columna} ?? null)) {
                    $cambios[$columna] = $valor;
                }
            }

            // El enriquecimiento solo se RELLENA: lo que la ficha ya
            // tiene no se pisa (el registro es la fuente).
            foreach (self::COLUMNAS_DEL_ENRIQUECIMIENTO as $columna) {
                $valor = $row[$columna] ?? null;

                if ($valor === null || $valor === '') {
                    continue;
                }

                if (($match->{$columna} ?? null) === null || (string) $match->{$columna} === '') {
                    $cambios[$columna] = $valor;
                }
            }

            if ($cambios === []) {
                $sinCambios++;

                continue;
            }

            $actualizadas++;
            $detalle[] = sprintf('#%d %s -> %s', $match->id, substr((string) $match->nombre, 0, 26), implode(',', array_keys($cambios)));

            if (! $dryRun) {
                DB::table('entidad')->where('id', $match->id)->update($cambios);
            }
        }

        $this->command->info('');
        $this->command->info('ACTUALIZACION DE CLIENTES (sin borrar nada)');
        $this->command->info('  Actualizados:   '.$actualizadas);
        $this->command->info('  Nuevos:         '.$creadas);
        $this->command->info('  Sin cambios:    '.$sinCambios);
        $this->command->info('  "Propia" intactas: '.$propias);
        $this->command->info('  Filas viejas (de fichas fusionadas): '.$viejas);
        $this->command->info('  Conflictos:     '.$conflictos);
        $this->command->info('  (filas del CSV: '.count($rows).", skipped: {$skipped}, ciudades: {$cityLookups})");

        foreach (array_slice($detalle, 0, 40) as $linea) {
            $this->command->line('  · '.$linea);
        }

        if (count($detalle) > 40) {
            $this->command->line('  · ... y '.(count($detalle) - 40).' mas');
        }

        if ($dryRun) {
            $this->command->warn('DRY-RUN: nada se modifico.');
        }
    }
}
