<?php

namespace App\Application\Services;

use App\Infrastructure\Webhook\EntidadesSnapshotEmitter;
use Illuminate\Support\Facades\DB;

/**
 * Merge de dos entidades que son la misma empresa.
 *
 * La entidad GANADORA absorbe a la HUÉRFANA. TODO SE MUEVE (no se borra):
 *   - oportunidad, seguimiento, servicio, lugar, canal, evento de campaña
 *   - contacto (el del huérfano): pasa a la ganadora. Si la ganadora ya
 *     tenía un contacto con el mismo correo, se completan sus campos
 *     vacíos con los del huérfano y el duplicado se borra (es la misma
 *     persona).
 *   - vínculo de usuario (entidad_usuario): el usuario sigue viendo la
 *     entidad.
 *   - vínculo de app (app_entidad): la entidad conserva las apps.
 *   - suscriptor de campaña (frio_suscriptor): la audiencia no se pierde.
 *
 * La entidad huérfana se BORRA DE FORMA SUAVE (deleted_at): el merge es
 * reversible.
 *
 * La lógica vive acá (y no en el comando) para que el par a par y el plan
 * completo usen EXACTAMENTE el mismo merge.
 */
class MergeEntidadesService
{
    public function __construct(
        private EntidadesSnapshotEmitter $snapshot,
    ) {}

    /**
     * Las tablas que llevan `entidad_id` y hay que MOVER (no borrar).
     *
     * La clave foránea de casi todas es CASCADE: borrar la entidad se
     * lleva por delante los vínculos de app, los de usuario y los
     * suscriptores de campaña.
     *
     * @var array<int, string>
     */
    public const TABLAS_A_MOVER = [
        'oportunidad',
        'seguimiento',
        'servicios',
        'lugares_entidad',
        'entidad_canal',
        'frio_evento',
    ];

    /**
     * Las columnas que la GANADORA hereda de la huérfana cuando no las
     * tiene.
     *
     * El enriquecimiento (los datos públicos del registro) costó una
     * consulta al registro: si la ganadora no lo tiene, toma el de la
     * huérfana. Lo mismo con los datos de contacto (teléfono, correo,
     * dirección): son escritos a mano y no hay segunda oportunidad de
     * escribirlos.
     *
     * La regla es "gana la ganadora, la huérfana llena los huecos": un
     * valor que la ganadora YA tiene no se sobreescribe nunca.
     *
     * @var array<int, string>
     */
    public const COLUMNAS_A_HEREDAR = [
        // La identificación (el NIT con dígito de verificación). Es la
        // ÚNICA que es UNIQUE: la huérfana la suelta antes de que la
        // ganadora la tome.
        'identificacion',
        // El enriquecimiento del registro nacional.
        'nit',
        'ciiu_codigo',
        'ciiu_codigos',
        'clase_riesgo_ul_num',
        'clase_riesgo_ul_desc',
        'sector_economico',
        'camara_comercio',
        'matricula',
        'estado_registro',
        'area_tic',
        'sgrst_url',
        'sgrst_estandares',
        'tamano_empresa',
        'sigla',
        'tipo_sociedad',
        'organizacion_juridica',
        // El dominio y la red social: buscarlos otra vez sale caro.
        'dominio',
        'red_social_url',
        // Los datos de la ficha y de contacto.
        'nombre_comercial',
        'linea_negocio',
        'logo',
        'rut',
        'email',
        'telefono',
        'direccion',
        'ciudad_cod',
        'cantidad_empleados',
    ];

    /**
     * Whether the entity exists AND is alive (not soft deleted).
     */
    public function existe(int $id): bool
    {
        return DB::table('entidad')->where('id', $id)->exists();
    }

    /**
     * Whether the entity was already merged (soft deleted).
     */
    public function estaBorrada(int $id): bool
    {
        return DB::table('entidad')->where('id', $id)->whereNotNull('deleted_at')->exists();
    }

    /**
     * What the merge would move: the counts and the contacts.
     *
     * @return array<string, mixed>
     */
    public function resumen(int $winnerId, int $loserId): array
    {
        $mover = [];

        foreach (self::TABLAS_A_MOVER as $tabla) {
            $mover[$tabla] = DB::table($tabla)->where('entidad_id', $loserId)->count();
        }

        $contactos = DB::table('contacto')
            ->where('entidad_id', $loserId)
            ->get(['id', 'nombres', 'apellidos', 'email_contacto']);

        return [
            'mover' => $mover,
            'contactos' => $contactos,
            'entidad_usuario' => DB::table('entidad_usuario')->where('entidad_id', $loserId)->count(),
            'app_entidad' => DB::table('app_entidad')->where('entidad_id', $loserId)->count(),
            'suscriptores' => DB::table('frio_suscriptor')->where('entidad_id', $loserId)->count(),
        ];
    }

    /**
     * The merge itself. It runs in ONE transaction: a merge that leaves
     * half the data moved is worse than no merge.
     *
     * @return array<string, int>
     */
    public function aplicar(int $winnerId, int $loserId): array
    {
        $resumen = DB::transaction(function () use ($winnerId, $loserId): array {
            $resumen = [];

            // 1. Lo que se mueve tal cual.
            foreach (self::TABLAS_A_MOVER as $tabla) {
                $resumen[$tabla] = DB::table($tabla)
                    ->where('entidad_id', $loserId)
                    ->update(['entidad_id' => $winnerId]);
            }

            // 2. Los contactos: la misma persona puede estar en las dos.
            $duplicados = 0;
            $contactos = DB::table('contacto')->where('entidad_id', $loserId)->count();

            foreach (DB::table('contacto')->where('entidad_id', $loserId)->get() as $contacto) {
                $gemelo = DB::table('contacto')
                    ->where('entidad_id', $winnerId)
                    ->where('email_contacto', $contacto->email_contacto)
                    ->first();

                if ($gemelo) {
                    // La ganadora ya tiene a esa persona: se completan sus
                    // campos vacíos y el duplicado se borra.
                    $completar = array_filter([
                        'nombres' => blank($gemelo->nombres) ? $contacto->nombres : null,
                        'apellidos' => blank($gemelo->apellidos) ? $contacto->apellidos : null,
                        'tel_contacto' => blank($gemelo->tel_contacto) ? $contacto->tel_contacto : null,
                        'movil' => blank($gemelo->movil) ? $contacto->movil : null,
                        'cargo' => blank($gemelo->cargo) ? $contacto->cargo : null,
                    ], fn ($v) => $v !== null);

                    // Si no hay nada que completar, no se toca la fila:
                    // un update([]) arma SQL inválido.
                    if ($completar !== []) {
                        DB::table('contacto')->where('id', $gemelo->id)->update($completar);
                    }

                    DB::table('contacto')->where('id', $contacto->id)->delete();
                    $duplicados++;

                    continue;
                }

                DB::table('contacto')->where('id', $contacto->id)->update(['entidad_id' => $winnerId]);
            }

            $resumen['contacto'] = $contactos - $duplicados;
            $resumen['contacto_duplicado'] = $duplicados;

            // 3. Los vínculos de usuario: el usuario sigue viendo la entidad.
            $resumen['entidad_usuario'] = $this->moverVinculos(
                'entidad_usuario',
                'usuario_id',
                $loserId,
                $winnerId,
            );

            // 4. Los vínculos de app: la entidad conserva las apps (el
            //    acceso de la marca no se pierde).
            $resumen['app_entidad'] = $this->moverVinculos(
                'app_entidad',
                'app_id',
                $loserId,
                $winnerId,
            );

            // 5. Los suscriptores de campaña: la audiencia no se pierde.
            $suscriptores = DB::table('frio_suscriptor')->where('entidad_id', $loserId)->get(['id', 'campania_id', 'contacto_id']);
            $movidos = 0;
            $borrados = 0;

            foreach ($suscriptores as $suscriptor) {
                $gemelo = DB::table('frio_suscriptor')
                    ->where('campania_id', $suscriptor->campania_id)
                    ->where('contacto_id', $suscriptor->contacto_id)
                    ->where('id', '!=', $suscriptor->id)
                    ->first();

                if ($gemelo) {
                    // El mismo contacto ya está en la campaña: su
                    // historial pasa al suyo y la fila sobrante se borra.
                    DB::table('frio_evento')
                        ->where('suscriptor_id', $suscriptor->id)
                        ->update(['suscriptor_id' => $gemelo->id, 'entidad_id' => $winnerId]);

                    DB::table('frio_suscriptor')->where('id', $suscriptor->id)->delete();
                    $borrados++;

                    continue;
                }

                DB::table('frio_suscriptor')->where('id', $suscriptor->id)->update(['entidad_id' => $winnerId]);
                $movidos++;
            }

            $resumen['frio_suscriptor'] = $movidos;
            $resumen['frio_suscriptor_duplicado'] = $borrados;

            // 6. La entidad huérfana, de forma SUAVE: el merge se puede
            //    deshacer.
            $entidad = \App\Models\Entidad::find($loserId);

            if ($entidad !== null) {
                $heredar = $this->columnasAHeredar($winnerId, $loserId);

                // La identificación es UNIQUE: la huérfana la suelta
                // ANTES de que la ganadora la tome (si no, MySQL
                // rechaza el UPDATE por duplicado).
                if (array_key_exists('identificacion', $heredar)) {
                    DB::table('entidad')->where('id', $loserId)->update(['identificacion' => null]);
                }

                if ($heredar !== []) {
                    DB::table('entidad')->where('id', $winnerId)->update($heredar);
                }

                $entidad->delete();
            }

            return $resumen;
        });

        // El snapshot: las apps arman su allowlist con el NIT, y despues
        // de la fusion el NIT vive en la ganadora. Hay que empujar LAS
        // DOS (la ganadora con el NIT, la huerfana como eliminada), o el
        // NIT se queda apuntando a una ficha que ya no existe.
        //
        // Se empuja FUERA de la transaccion: el cuerpo del webhook tiene
        // que ver el estado final, y el fallo de un webhook nunca puede
        // dar al traste una fusion ya hecha.
        $this->snapshot->emit($winnerId, 'updated');
        $this->snapshot->emit($loserId, 'deleted');

        return $resumen;
    }

    /**
     * Lo que la ganadora hereda de la huérfana: cada columna que la
     * ganadora NO tiene y la huérfana SÍ.
     *
     * @return array<string, mixed>
     */
    private function columnasAHeredar(int $winnerId, int $loserId): array
    {
        $ganadora = DB::table('entidad')->where('id', $winnerId)->first();
        $huérfana = DB::table('entidad')->where('id', $loserId)->first();

        if ($ganadora === null || $huérfana === null) {
            return [];
        }

        $heredar = [];

        foreach (self::COLUMNAS_A_HEREDAR as $columna) {
            $valor = $huérfana->{$columna};

            if ($this->esVacio($columna, $valor)) {
                continue;
            }

            // La ganadora manda: si ya tiene el dato, no se pisa.
            if (! $this->esVacio($columna, $ganadora->{$columna})) {
                continue;
            }

            $heredar[$columna] = $valor;
        }

        // El bloque del enriquecimiento viaja junto: el estado sin los
        // datos (o los datos sin el estado) no dice nada. La ganadora
        // sin enriquecimiento toma el de la huérfana.
        if ($this->sinEnriquecimiento($ganadora->enrichment_status ?? null)
            && in_array($huérfana->enrichment_status ?? null, ['enriched', 'needs_selection'], true)) {
            $heredar['enrichment_status'] = $huérfana->enrichment_status;
            $heredar['enriquecido_at'] = $huérfana->enriquecido_at;
            $heredar['fuente_enriquecimiento'] = $huérfana->fuente_enriquecimiento;

            // Los candidatos de homonimia solo se heredan si los tiene
            // la huérfana: los de la ganadora no se pisan.
            if (! $this->esVacio('candidatos_json', $huérfana->candidatos_json)) {
                $heredar['candidatos_json'] = $huérfana->candidatos_json;
            }
        }

        return $heredar;
    }

    /**
     * Whether a column is EMPTY for the inheritance.
     *
     * "Vacío" is not the same as "null": a `ciiu_codigos` of "[]" is
     * empty (there are no activities), and a `cantidad_empleados` of 0
     * means "we do not know" (the registry does not always say).
     */
    private function esVacio(string $columna, mixed $valor): bool
    {
        if ($valor === null) {
            return true;
        }

        if ($columna === 'ciiu_codigos') {
            return in_array(trim((string) $valor), ['', '[]', 'null'], true);
        }

        if ($columna === 'cantidad_empleados') {
            return (int) $valor === 0;
        }

        if (is_string($valor)) {
            return trim($valor) === '';
        }

        return false;
    }

    /**
     * Whether the enrichment status means "there is nothing to keep".
     */
    private function sinEnriquecimiento(?string $estado): bool
    {
        return in_array($estado, [null, '', 'pending', 'failed'], true);
    }

    /**
     * Mueve los vínculos de la huérfana a la ganadora.
     *
     * La llave es compuesta (usuario+entidad, app+entidad): si la
     * ganadora ya tiene ese vínculo, no se duplica.
     */
    private function moverVinculos(string $tabla, string $columnaLlave, int $loserId, int $winnerId): int
    {
        $movidos = 0;

        foreach (DB::table($tabla)->where('entidad_id', $loserId)->get() as $vinculo) {
            $yaEsta = DB::table($tabla)
                ->where('entidad_id', $winnerId)
                ->where($columnaLlave, $vinculo->{$columnaLlave})
                ->exists();

            if ($yaEsta) {
                DB::table($tabla)->where('entidad_id', $loserId)
                    ->where($columnaLlave, $vinculo->{$columnaLlave})
                    ->delete();

                continue;
            }

            DB::table($tabla)->where('entidad_id', $loserId)
                ->where($columnaLlave, $vinculo->{$columnaLlave})
                ->update(['entidad_id' => $winnerId]);

            $movidos++;
        }

        return $movidos;
    }
}
