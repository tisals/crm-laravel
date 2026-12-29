<?php

namespace Database\Seeders;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Shared CSV parsing logic for seeders that import from semicolon-delimited CSV files.
 *
 * Handles: Excel artifacts (#¿NOMBRE?), empty rows, date format conversion, percentage parsing.
 * Memory-efficient: processes row-by-row via fgetcsv, never loads entire file.
 */
trait CsvSeederTrait
{
    /**
     * Parse a semicolon-delimited CSV file row by row.
     *
     * The delimiter is DEDUCED from the first line: the client's exports
     * (`storage/app/import/`) come with a COMMA and the repo's ones with a
     * semicolon. Forcing it is still possible ($delimiter).
     *
     * @param  string  $path  Absolute path to the CSV file
     * @param  string|null  $delimiter  Column delimiter (null: deduce it)
     * @return \Generator Yields associative arrays [header => cleaned_value]
     */
    protected function parseCsv(string $path, ?string $delimiter = null): \Generator
    {
        $handle = @fopen($path, 'r');
        if ($handle === false) {
            throw new RuntimeException("Cannot open CSV: {$path}");
        }

        // La primera linea dice el separador y es la cabecera.
        $primera = fgets($handle);

        if ($primera === false) {
            fclose($handle);
            throw new RuntimeException("CSV file is empty: {$path}");
        }

        $delimiter = $this->detectarSeparador($primera, $delimiter);

        // Read and clean header row
        $rawHeaders = str_getcsv(rtrim($primera, "\r\n"), $delimiter);
        if ($rawHeaders === false) {
            fclose($handle);
            throw new RuntimeException("CSV file is empty: {$path}");
        }

        $headers = $this->cleanHeaders($rawHeaders);

        while (($data = fgetcsv($handle, 0, $delimiter)) !== false) {
            // Skip completely empty rows
            if ($this->isEmptyRow($data)) {
                continue;
            }

            $row = [];
            foreach ($headers as $i => $header) {
                $value = $data[$i] ?? null;
                $row[$header] = $this->cleanCell($value);
            }
            yield $row;
        }

        fclose($handle);
    }

    /**
     * Normalize header names: lowercase, trim, replace spaces/dashes with
     * underscores, drop the accents.
     *
     * Two headers with the same name (the billing export carries "Correo"
     * twice: the company's and the contact's) get a suffix: otherwise one
     * would overwrite the other.
     */
    protected function cleanHeaders(array $headers): array
    {
        $limpios = [];

        foreach ($headers as $h) {
            $h = $this->aUtf8(trim(strtolower($h ?? '')));
            $h = str_replace([' ', '-'], '_', $h);
            // Las tildes: "dirección" -> "direccion" (no "direccin").
            $h = $this->sinTildes($h);
            // Remove any remaining non-alphanumeric chars except underscores
            $h = preg_replace('/[^a-z0-9_]/', '', $h);

            $limpios[] = $h;
        }

        $vistos = [];

        return array_map(function (string $h) use (&$vistos): string {
            if (! isset($vistos[$h])) {
                $vistos[$h] = 0;

                return $h;
            }

            $vistos[$h]++;

            return $h.'_'.$vistos[$h];
        }, $limpios);
    }

    /**
     * Sin tildes ni eñes (para las claves de las cabeceras).
     */
    protected function sinTildes(string $valor): string
    {
        return strtr($valor, [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u',
            'ñ' => 'n', 'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ñ' => 'N',
        ]);
    }

    /**
     * Clean a single cell value.
     *
     * - Fixes the encoding (the client's exports come in Windows-1252:
     *   without this, "Bogotá" lands in the database as "Bogot?")
     * - Strips Excel artifacts like #¿NOMBRE?
     * - Trims whitespace
     * - Returns null for empty strings
     */
    protected function cleanCell(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = $this->aUtf8($value);
        $value = trim($value);

        // Excel artifact: #¿NOMBRE? → null
        if (str_contains($value, '#¿NOMBRE?') || str_contains($value, '#NAME?')) {
            return null;
        }

        // Empty string → null
        if ($value === '') {
            return null;
        }

        return $value;
    }

    /**
     * A UTF-8 valid string.
     *
     * The client's exports (the ones in `storage/app/import/`) come in
     * Windows-1252 (the accented characters arrive as a single byte).
     * Written as they come, the CRM would show "Bogot? D.C.".
     */
    protected function aUtf8(string $value): string
    {
        if ($value === '' || mb_check_encoding($value, 'UTF-8')) {
            return $value;
        }

        return mb_convert_encoding($value, 'UTF-8', 'Windows-1252');
    }

    /**
     * Check if a row is completely empty (all cells are empty or whitespace only).
     */
    protected function isEmptyRow(array $data): bool
    {
        return empty(array_filter($data, fn ($v) => trim($v ?? '') !== ''));
    }

    /**
     * Convert Excel date format (dd/mm/YYYY or dd/mm/YYYY HH:MM:SS) to MySQL format.
     *
     * @return string|null Y-m-d or Y-m-d H:i:s, or null if unparseable
     */
    protected function parseExcelDate(?string $value): ?string
    {
        if (! $value) {
            return null;
        }

        // dd/mm/YYYY HH:MM:SS
        if (preg_match('/^(\d{1,2})\/(\d{1,2})\/(\d{4})\s+(\d{1,2}):(\d{2}):(\d{2})/', $value, $m)) {
            $d = str_pad($m[1], 2, '0', STR_PAD_LEFT);
            $mo = str_pad($m[2], 2, '0', STR_PAD_LEFT);
            $h = str_pad($m[4], 2, '0', STR_PAD_LEFT);

            return "{$m[3]}-{$mo}-{$d} {$h}:{$m[5]}:{$m[6]}";
        }

        // dd/mm/YYYY
        if (preg_match('/^(\d{1,2})\/(\d{1,2})\/(\d{4})/', $value, $m)) {
            $d = str_pad($m[1], 2, '0', STR_PAD_LEFT);
            $mo = str_pad($m[2], 2, '0', STR_PAD_LEFT);

            return "{$m[3]}-{$mo}-{$d}";
        }

        // YYYY-MM-DD
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})/', $value, $m)) {
            $mo = str_pad($m[2], 2, '0', STR_PAD_LEFT);
            $d = str_pad($m[3], 2, '0', STR_PAD_LEFT);

            return "{$m[1]}-{$mo}-{$d}";
        }

        return null;
    }

    /**
     * Parse a percentage string like "19%" into a float (19.0).
     */
    protected function parsePercentage(?string $value): float
    {
        if (! $value) {
            return 0.0;
        }

        return (float) str_replace('%', '', trim($value));
    }

    /**
     * Pad a numeric code with leading zeros to a given length.
     * E.g., "5001" with length 5 → "05001"
     */
    protected function padCode(string $code, int $length = 5): string
    {
        return str_pad(trim($code), $length, '0', STR_PAD_LEFT);
    }

    /**
     * Get the absolute path to a CSV file in the database/csv directory.
     */
    protected function csvPath(string $filename): string
    {
        return database_path("csv/{$filename}");
    }

    /**
     * El formato de la columna "Fecha" del archivo: 'd/m/Y' o 'm/d/Y'.
     *
     * Los exports del cliente vienen en MES/DIA ("11/13/2026" = 13 de
     * noviembre) y los del repo en DIA/MES ("13/01/2021" = 13 de enero).
     * Sin esto, la mitad de las fechas quedan al reves y las que tienen
     * el dia > 12 producen un mes 13 que no existe.
     *
     * Se deduce mirando las filas: si en alguna el primer numero no
     * puede ser un mes, es dia/mes; si el segundo no puede, es mes/dia.
     */
    protected function detectarFormatoFecha(string $ruta): string
    {
        if (! file_exists($ruta)) {
            return 'd/m/Y';
        }

        $handle = @fopen($ruta, 'r');

        if ($handle === false) {
            return 'd/m/Y';
        }

        $primera = (string) fgets($handle);
        $delimitador = $this->detectarSeparador($primera);
        $headers = $this->cleanHeaders(str_getcsv(rtrim($primera, "\r\n"), $delimitador));
        $indice = array_search('fecha', $headers, true);

        if ($indice === false) {
            fclose($handle);

            return 'd/m/Y';
        }

        $mesODia = 0;
        $diaOMes = 0;
        $leidas = 0;

        while (($data = fgetcsv($handle, 0, $delimitador)) !== false && $leidas < 800) {
            $leidas++;
            $valor = trim((string) ($data[$indice] ?? ''));

            if (! preg_match('/^(\d{1,2})\/(\d{1,2})\/(\d{4})/', $valor, $m)) {
                continue;
            }

            if ((int) $m[1] > 12) {
                $diaOMes++;
            } elseif ((int) $m[2] > 12) {
                $mesODia++;
            }
        }

        fclose($handle);

        if ($mesODia > 0 && $diaOMes === 0) {
            return 'm/d/Y';
        }

        return 'd/m/Y';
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
     * El export DEL CLIENTE mas reciente que matchea el patron.
     *
     * Los exports cambian de nombre con cada version ("Cotizaciones 2026
     * (3)__Base.csv"), asi que el patron es la forma estable de
     * encontrarlos.
     */
    protected function exportMasReciente(string $patron): ?string
    {
        $archivos = glob(storage_path('app/import/'.$patron)) ?: [];

        if ($archivos === []) {
            return null;
        }

        usort($archivos, fn (string $a, string $b): int => filemtime($b) <=> filemtime($a));

        return $archivos[0];
    }

    /**
     * El separador del CSV, deducido de la primera linea.
     *
     * Las exportaciones del cliente (las de `storage/app/import/`) vienen
     * con COMA; las del repo, con punto y coma.
     */
    protected function detectarSeparador(string $primeraLinea, ?string $forzado = null): string
    {
        if ($forzado !== null) {
            return $forzado;
        }

        $puntoYComa = substr_count($primeraLinea, ';');
        $coma = substr_count($primeraLinea, ',');

        return $coma > $puntoYComa ? ',' : ';';
    }

    /**
     * Las entidades que el import puede resolver.
     *
     * Solo las fichas **vivas**: una ficha enterrada (fusionada) no puede
     * recibir una oportunidad. Si el mapa la incluyera, el import apuntaria
     * a una ficha que ya no existe (o, peor, crearia una duplicada de la
     * que sobrevivio).
     *
     * La ficha enterrada se resuelve a su **sucesora**: la fusion deja el
     * NIT del registro (`entidad.nit`) igual en las dos, asi que el NIT es
     * el hilo que las une. El CSV sigue hablando de la empresa con su
     * nombre viejo ("ALTYCOM"), asi que ese nombre tiene que seguir
     * resolviendo a la ficha viva ("ALTYCOM BPO S.A.S").
     *
     * @return array{vivas: \Illuminate\Support\Collection, enterradas: \Illuminate\Support\Collection, sucesores: array<int, int>}
     */
    protected function entidadesParaImportar(): array
    {
        $todas = DB::table('entidad')->get([
            'id', 'nombre', 'nombre_comercial', 'identificacion', 'dominio', 'logo',
            'direccion', 'ciudad_cod', 'tipo_persona', 'tipo_id', 'nit', 'estado',
            'cliente_desde', 'deleted_at',
        ]);

        $vivas = $todas->whereNull('deleted_at');
        $enterradas = $todas->whereNotNull('deleted_at');

        $porNit = [];

        foreach ($vivas as $ent) {
            $base = $this->nitBase($ent->identificacion ?: $ent->nit);

            if ($base !== '') {
                $porNit[$base] = (int) $ent->id;
            }
        }

        $sucesores = [];

        foreach ($enterradas as $ent) {
            $base = $this->nitBase($ent->nit);

            if ($base !== '' && isset($porNit[$base])) {
                $sucesores[(int) $ent->id] = $porNit[$base];
            }
        }

        return ['vivas' => $vivas, 'enterradas' => $enterradas, 'sucesores' => $sucesores];
    }

    /**
     * El NIT de 9 digitos (la base, sin el digito de verificacion).
     *
     * El CSV trae el NIT de 9 digitos y la base ya trae el completo (10,
     * con el digito): sin la base, no se cruzarian.
     */
    protected function nitBase(?string $valor): string
    {
        $digits = preg_replace('/[^0-9]/', '', (string) $valor);

        return strlen($digits) >= 9 ? substr($digits, 0, 9) : $digits;
    }
}
