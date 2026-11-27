<?php

namespace App\Frio\Services;

/**
 * Reads the SG-SST base: the public register of the autoevaluation of the
 * minimum standards (SG-SST) of the Ministry of Labour.
 *
 * The file is a CSV separated by `;`, in UTF-8, with a BOM. The columns are
 * matched by name (and not by position) because the export changes its
 * order between downloads.
 */
class LectorBaseSgSstService
{
    public const BANDA_CRITICO = 'critico';
    public const BANDA_MODERADO = 'moderado';
    public const BANDA_ACEPTABLE = 'aceptable';

    /**
     * The legal forms that tell a company from a person.
     */
    private const FORMAS_JURIDICAS = [
        'SAS', 'S.A.S', 'SA', 'S.A', 'LTDA', 'CIA', 'EMPRESA', 'CO', 'E.U.',
        'EP', 'SA DE CV', 'LIMITADA', 'CORPORACION', 'FUNDACION', 'ASOCIACION',
        'COOPERATIVA', 'SC', 'SRL', 'SPA',
    ];

    /**
     * Read the file and yield one normalized row per company.
     *
     * @return \Generator<int, array<string, mixed>>
     */
    public function leer(string $ruta): \Generator
    {
        if (! is_readable($ruta)) {
            throw new \RuntimeException("No se puede leer el archivo: {$ruta}");
        }

        $manejador = fopen($ruta, 'r');

        if ($manejador === false) {
            throw new \RuntimeException("No se puede abrir el archivo: {$ruta}");
        }

        try {
            $encabezados = fgetcsv($manejador, 0, ';');

            if ($encabezados === false) {
                return;
            }

            $mapa = $this->mapaColumnas($encabezados);
            $numero = 0;

            while (($fila = fgetcsv($manejador, 0, ';')) !== false) {
                $numero++;

                if (count($fila) < 3) {
                    continue;
                }

                $fila = array_pad($fila, count($mapa), null);

                $registro = $this->normalizar($mapa, $fila);

                if ($registro === null) {
                    continue;
                }

                $registro['numero_fila'] = $numero;

                yield $registro;
            }
        } finally {
            fclose($manejador);
        }
    }

    /**
     * The band of the company, from its own autoevaluation.
     */
    public function banda(float|int|string|null $calificacion): string
    {
        $valor = $this->aNumero($calificacion);

        if ($valor === null) {
            return self::BANDA_MODERADO;
        }

        if ($valor < 60) {
            return self::BANDA_CRITICO;
        }

        if ($valor < 80) {
            return self::BANDA_MODERADO;
        }

        return self::BANDA_ACEPTABLE;
    }

    /**
     * Whether the row is a natural person (a person who registered as an
     * employer) and not a company.
     *
     * The register holds both, and the difference changes everything: a
     * company is a legal entity (its data is institutional) and a person is
     * not.
     */
    public function esPersonaNatural(string $nombre, string $nombreRepLegal = ''): bool
    {
        if ($this->tieneFormaJuridica($nombre)) {
            return false;
        }

        // The legal representative IS the row: a person registered as an
        // employer.
        if ($nombreRepLegal !== '' && $this->nombresSeParecen($nombre, $nombreRepLegal)) {
            return true;
        }

        return $this->pareceNombreDePersona($nombre);
    }

    private function mapaColumnas(array $encabezados): array
    {
        $mapa = [];

        foreach ($encabezados as $indice => $encabezado) {
            $clave = $this->normalizarEncabezado((string) $encabezado);

            if ($clave !== '') {
                $mapa[$clave] = $indice;
            }
        }

        return $mapa;
    }

    private function normalizarEncabezado(string $encabezado): string
    {
        $encabezado = preg_replace('/^\xEF\xBB\xBF/', '', $encabezado) ?? $encabezado;

        return mb_strtolower(trim($encabezado));
    }

    /**
     * @param  array<string, int>  $mapa
     * @param  array<int, mixed>   $fila
     * @return array<string, mixed>|null
     */
    private function normalizar(array $mapa, array $fila): ?array
    {
        $valor = function (string $columna) use ($mapa, $fila): string {
            $indice = $mapa[$columna] ?? null;

            if ($indice === null || ! isset($fila[$indice])) {
                return '';
            }

            return trim((string) $fila[$indice]);
        };

        $nit = $this->soloDigitos($valor('nit'));

        // The row has to have a tax id: it is the key of everything. The
        // 8-digit ids (591 of them) are kept: they are matched by name,
        // because the registry lookup needs the 9 digits.
        if (strlen($nit) < 6) {
            return null;
        }

        $correo = $this->limpiarCorreo($valor('correo'));

        if ($correo === '' || str_contains(mb_strtolower($correo), 'n/a')) {
            return null;
        }

        // A mailbox that cannot exist (an underscore in the domain) keeps
        // its row: the company is still worth enriching. But it is not a
        // deliverable address, so it does not enter the campaign.
        $correoValido = $this->esEmail($correo);

        $nombresRep = $this->limpiar($valor('nombres rep legal'));
        $apellidosRep = $this->limpiar($valor('apellidos rep legal'));
        $nombreRep = trim($nombresRep.' '.$apellidosRep);

        // "FELIPE N/A" — the export fills the second name with N/A.
        $nombreRep = trim(preg_replace('/\bN\/A\b/i', '', $nombreRep) ?? $nombreRep);

        $calificacion = $this->aNumero($valor('calificacion'));

        return [
            'nit' => $nit,
            'nombre' => $this->limpiar($valor('nombre')),
            'nombre_comercial' => $this->limpiar($valor('nombre comercial')),
            'correo' => $correo,
            'correo_valido' => $correoValido,
            'movil' => $this->soloDigitos($valor('movil')),
            'telefono' => $this->soloDigitos($valor('tel')),
            'numero_id' => $this->soloDigitos($valor('numero id')),
            'tipo_id' => $this->limpiar($valor('tipo id')),
            'nombres_representante' => $nombresRep,
            'apellidos_representante' => $apellidosRep,
            'nombre_representante' => $nombreRep,
            'calificacion' => $calificacion,
            'semaforo' => $this->semaforo($valor('semaforo-estado')),
            'url' => $valor('url'),
            'banda' => $this->banda($calificacion),
        ];
    }

    private function tieneFormaJuridica(string $nombre): bool
    {
        $mayusculas = mb_strtoupper($nombre);

        foreach (self::FORMAS_JURIDICAS as $forma) {
            if (preg_match('/(^|[^A-Z])'.preg_quote($forma, '/').'([^A-Z]|$)/', $mayusculas)) {
                return true;
            }
        }

        return false;
    }

    private function nombresSeParecen(string $a, string $b): bool
    {
        $tokensA = $this->tokens($a);
        $tokensB = $this->tokens($b);

        if ($tokensA === [] || $tokensB === []) {
            return false;
        }

        $comunes = count(array_intersect($tokensA, $tokensB));

        return $comunes >= 2 && $comunes >= min(count($tokensA), count($tokensB));
    }

    private function pareceNombreDePersona(string $nombre): bool
    {
        $partes = preg_split('/\s+/', trim($nombre)) ?: [];
        $partes = array_values(array_filter($partes, fn ($p) => $p !== ''));

        if (count($partes) < 2 || count($partes) > 4) {
            return false;
        }

        foreach ($partes as $parte) {
            // "FELIPE", "ZAPATA", "GALLEGO": a capitalized word, no digits.
            if (! preg_match('/^[\p{L}][\p{L}\'.-]{2,}$/u', $parte)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<int, string>
     */
    private function tokens(string $texto): array
    {
        $texto = mb_strtolower($this->limpiar($texto));
        $partes = preg_split('/[^a-z0-9]+/', $texto, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique(array_filter($partes, fn ($p) => strlen($p) >= 3)));
    }

    private function limpiar(string $texto): string
    {
        return trim(preg_replace('/\s+/', ' ', $texto) ?? $texto);
    }

    /**
     * The semaphore of the autoevaluation, with its whole name.
     *
     * The Ministry's export truncates the label ("Moderad..."), and the
     * copy says it to the recipient: "su autoevaluacion dio 74,3%,
     * Moderad...". It is normalized here so the message reads well.
     */
    private function semaforo(string $valor): string
    {
        $valor = $this->limpiar($valor);

        return match (true) {
            mb_stripos($valor, 'critic') !== false => 'Crítico',
            mb_stripos($valor, 'moderad') !== false => 'Moderado',
            mb_stripos($valor, 'aceptab') !== false => 'Aceptable',
            default => $valor,
        };
    }

    private function soloDigitos(string $texto): string
    {
        return preg_replace('/\D/', '', $texto) ?? '';
    }

    private function esEmail(string $email): bool
    {
        if ($email === '' || str_contains(mb_strtolower($email), 'n/a')) {
            return false;
        }

        return (bool) filter_var($email, FILTER_VALIDATE_EMAIL);
    }

    /**
     * The export has typos: HTML entities, spaces and a comma where a dot
     * goes ("alcaldia@nimaima-cundinamarca,gov.co").
     */
    private function limpiarCorreo(string $correo): string
    {
        $correo = html_entity_decode($correo, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $correo = str_replace(' ', '', $correo);
        $correo = str_replace(',', '.', $correo);

        return mb_strtolower(trim($correo));
    }

    private function aNumero(mixed $valor): ?float
    {
        if ($valor === null || $valor === '') {
            return null;
        }

        if (is_int($valor) || is_float($valor)) {
            return (float) $valor;
        }

        $normalizado = str_replace(['.', ' '], '', trim((string) $valor));
        $normalizado = str_replace(',', '.', $normalizado);

        return is_numeric($normalizado) ? (float) $normalizado : null;
    }
}
