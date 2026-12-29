<?php

namespace Database\Seeders;

use App\Application\Services\DigitoVerificacionNit;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Los clientes de la FACTURACION (el export del cliente).
 *
 * Es la fuente MAS NUEVA de los datos de la empresa: `storage/app/import/
 * facturacion_2026 (Reparado)__Clientes.csv` (209 clientes). Trae el NIT,
 * el nombre, la direccion, el nombre comercial, el departamento, el correo,
 * el telefono y el contacto.
 *
 * A diferencia del `Entidades.csv` del repo (de junio), este archivo:
 *
 *   - viene en Windows-1252 y separado por COMAS (el parser lo deduce);
 *   - trae el NIT con o sin digito de verificacion (el match es por la
 *     BASE de 9 digitos);
 *   - y trae el CONTACTO (el nombre, el numero y el correo).
 *
 * Las mismas reglas que la actualizacion del `Entidades.csv`: no se borra
 * nada, no se toca el enriquecimiento (el NIT con digito, el CIIU, la
 * clase de riesgo, el dominio), no se toca la marca ("Propia"), un NIT o
 * un nombre que matchea varias fichas se reporta como conflicto, y una
 * fila cuyo nombre es de una ficha que se fusiono no se aplica (la
 * fusion es mas nueva que el CSV).
 */
class ClientesFacturacionCsvSeeder extends Seeder
{
    use CsvSeederTrait;

    /**
     * Las columnas que el CSV actualiza (los datos de la ficha y de
     * contacto: son del cliente y el export es su fuente).
     *
     * @var array<int, string>
     */
    private const COLUMNAS_ACTUALIZABLES = [
        'nombre',
        'nombre_comercial',
        'direccion',
        'ciudad_cod',
        'email',
        'telefono',
        'tipo_persona',
        'tipo_id',
    ];

    public function run(): void
    {
        $ruta = config('crm.csv.rutas.facturacion_clientes')
            ?: $this->exportMasReciente('facturacion*__Clientes.csv');

        if (! $ruta || ! file_exists($ruta)) {
            $this->command->error('No se encontro el CSV de clientes de facturacion (mira storage/app/import/).');

            return;
        }

        $dryRun = (bool) config('crm.csv.dry_run', false);

        $datos = $this->entidadesParaImportar();
        $porBase = [];
        $porNombre = [];
        $nombresEnterrados = [];

        foreach ($datos['vivas'] as $ent) {
            $base = $this->nitBase($ent->identificacion ?: $ent->nit);

            if ($base !== '') {
                $porBase[$base][] = $ent;
            }

            $porNombre[$this->normalizeEntityName($ent->nombre)][] = $ent;
        }

        foreach ($datos['enterradas'] as $ent) {
            $nombresEnterrados[$this->normalizeEntityName($ent->nombre)] = true;
        }

        $cityMap = $this->buildCityMap();

        $actualizadas = 0;
        $creadas = 0;
        $sinCambios = 0;
        $propias = 0;
        $conflictos = 0;
        $viejas = 0;
        $contactos = 0;
        $detalle = [];

        foreach ($this->parseCsv($ruta) as $row) {
            $nit = trim((string) ($row['nit'] ?? ''));

            if ($nit === '') {
                continue;
            }

            $base = $this->nitBase($nit);
            $nombre = trim((string) ($row['nombre'] ?? ''));
            $nombreNormalizado = $this->normalizeEntityName($nombre);

            // La fila es de una ficha que se fusiono: la fusion es mas
            // nueva que el export, no se aplica.
            if ($nombreNormalizado !== '' && isset($nombresEnterrados[$nombreNormalizado])) {
                $viejas++;
                $detalle[] = sprintf('VIEJA %s (el nombre es de una ficha que se fusiono: no se aplica)', $nombre);

                continue;
            }

            $match = null;
            $ambiguo = false;

            if ($base !== '' && isset($porBase[$base])) {
                if (count($porBase[$base]) === 1) {
                    $match = $porBase[$base][0];
                } else {
                    $ambiguo = true;
                }
            } elseif ($nombreNormalizado !== '' && isset($porNombre[$nombreNormalizado])) {
                if (count($porNombre[$nombreNormalizado]) === 1) {
                    $match = $porNombre[$nombreNormalizado][0];
                } else {
                    $ambiguo = true;
                }
            }

            if ($ambiguo) {
                $conflictos++;
                $detalle[] = sprintf('CONFLICTO %s (el NIT o el nombre matchea varias fichas)', $nombre);

                continue;
            }

            $datosFicha = $this->datosDeFicha($row, $cityMap);

            if ($match === null) {
                // El cliente NO esta en el CRM: se crea.
                $nueva = array_merge($datosFicha, [
                    'identificacion' => $this->identificacionCompleta($nit),
                    'estado' => 'Cliente',
                    'enrichment_status' => 'pending',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                if ($dryRun) {
                    $creadas++;
                    $detalle[] = sprintf('NUEVA %s (%s)', $nombre, $nueva['identificacion'] ?? $nit);

                    continue;
                }

                $entidadId = DB::table('entidad')->insertGetId($nueva);
                $creadas++;

                $contactos += $this->aplicarContacto($entidadId, $row, $dryRun);

                continue;
            }

            // La marca de la casa: no se toca.
            if ($match->estado === 'Propia') {
                $propias++;

                continue;
            }

            $cambios = [];

            foreach (self::COLUMNAS_ACTUALIZABLES as $columna) {
                $valor = $datosFicha[$columna] ?? null;

                if ($valor === null || $valor === '') {
                    continue;
                }

                if (! $this->mismoValor($columna, $valor, $match->{$columna} ?? null)) {
                    $cambios[$columna] = $valor;
                }
            }

            if ($cambios === []) {
                $sinCambios++;
            } else {
                $actualizadas++;
                $detalle[] = sprintf('#%d %s -> %s', $match->id, substr((string) $match->nombre, 0, 26), implode(',', array_keys($cambios)));

                if (! $dryRun) {
                    DB::table('entidad')->where('id', $match->id)->update($cambios);
                }
            }

            $contactos += $this->aplicarContacto((int) $match->id, $row, $dryRun);
        }

        $this->command->info('');
        $this->command->info('CLIENTES DE FACTURACION (sin borrar nada)');
        $this->command->info('  Actualizados:   '.$actualizadas);
        $this->command->info('  Nuevos:         '.$creadas);
        $this->command->info('  Sin cambios:    '.$sinCambios);
        $this->command->info('  "Propia" intactas: '.$propias);
        $this->command->info('  Filas viejas (de fichas fusionadas): '.$viejas);
        $this->command->info('  Conflictos:     '.$conflictos);
        $this->command->info('  Contactos:      '.$contactos);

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

    /**
     * Los datos de la ficha que trae la fila del export.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function datosDeFicha(array $row, array $cityMap): array
    {
        $tipoCliente = strtoupper(trim((string) ($row['tipo_cliente'] ?? '')));
        $tipoId = trim((string) ($row['tipo_identificacion'] ?? ''));

        return [
            'nombre' => trim((string) ($row['nombre'] ?? '')) ?: null,
            'nombre_comercial' => trim((string) ($row['nombre_comercial'] ?? '')) ?: null,
            'direccion' => trim((string) ($row['direccion'] ?? '')) ?: null,
            'ciudad_cod' => $this->findCiudadCod($row['departamento'] ?? null, $cityMap),
            'email' => trim((string) ($row['correo'] ?? '')) ?: null,
            'telefono' => trim((string) ($row['telefono'] ?? '')) ?: null,
            // "I" (persona) / "PJ" (juridica) en el export de facturacion.
            'tipo_persona' => $tipoCliente === 'I' ? 'Natural' : 'Juridica',
            'tipo_id' => $tipoId !== '' ? strtoupper($tipoId) : null,
        ];
    }

    /**
     * El NIT con el digito de verificacion (cuando aplica: el de una
     * sociedad; el de una persona natural no lo tiene).
     */
    private function identificacionCompleta(string $nit): string
    {
        $completo = DigitoVerificacionNit::nitCompleto($nit);

        return $completo ?? $nit;
    }

    /**
     * El contacto del cliente: se crea si no esta, y se completa si ya
     * existe (el export trae nombre, numero y correo).
     *
     * @param  array<string, mixed>  $row
     * @return int 1 si se toco el contacto, 0 si no
     */
    private function aplicarContacto(int $entidadId, array $row, bool $dryRun): int
    {
        $nombre = trim((string) ($row['nombre_del_contacto'] ?? ''));

        // El export trae "Correo" dos veces: el de la empresa (el
        // primero) y el del contacto (el segundo -> "correo_1").
        $correo = trim((string) ($row['correo_1'] ?? ''));

        if ($nombre === '' && $correo === '') {
            return 0;
        }

        $partes = preg_split('/\s+/', $nombre, 2) ?: [];
        $datos = [
            'nombres' => $partes[0] ?? null,
            'apellidos' => $partes[1] ?? null,
            'tel_contacto' => trim((string) ($row['numero'] ?? '')) ?: null,
            'email_contacto' => $correo ?: null,
        ];

        $existente = null;

        if ($correo !== '') {
            $existente = DB::table('contacto')
                ->where('entidad_id', $entidadId)
                ->where('email_contacto', $correo)
                ->first();
        }

        if ($existente === null && $nombre !== '') {
            $existente = DB::table('contacto')
                ->where('entidad_id', $entidadId)
                ->where('nombres', $datos['nombres'])
                ->first();
        }

        if ($existente !== null) {
            $completar = array_filter($datos, fn ($v) => $v !== null && $v !== '');

            if ($completar === []) {
                return 0;
            }

            if (! $dryRun) {
                DB::table('contacto')->where('id', $existente->id)->update($completar);
            }

            return 1;
        }

        if ($dryRun) {
            return 1;
        }

        DB::table('contacto')->insert(array_merge($datos, [
            'entidad_id' => $entidadId,
            'estado' => 'Activo',
            'created_at' => now(),
            'updated_at' => now(),
        ]));

        return 1;
    }

    /**
     * Compara un valor del CSV con el de la ficha.
     */
    private function mismoValor(string $columna, mixed $csv, mixed $actual): bool
    {
        if ($columna === 'cliente_desde') {
            return substr((string) $csv, 0, 10) === substr((string) $actual, 0, 10);
        }

        return (string) $csv === (string) $actual;
    }

    /**
     * Normaliza el nombre de la entidad (sufijos juridicos fuera).
     */
    private function normalizeEntityName(string $name): string
    {
        $name = strtolower(trim($name));
        $name = preg_replace('/\b(s\.?\s*a\.?\s*s\.?)\s*$/u', '', $name);
        $name = preg_replace('/\b(s\.?\s*a\.?)\s*$/u', '', $name);
        $name = preg_replace('/\b(ltda\.?|e\.?\s*u\.?)\s*$/u', '', $name);
        $name = preg_replace('/[^a-z0-9]+/u', ' ', $name);

        return trim((string) $name);
    }
}
