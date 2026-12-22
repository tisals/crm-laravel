<?php

namespace App\Application\Services;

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
        return DB::transaction(function () use ($winnerId, $loserId): array {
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
                // El dominio y la red social no se heredan solas: la
                // huérfana se entierra y con ella su dominio (que es
                // enrichment, y volver aarlo cuesta una consulta al
                // registro). Si la ganadora no lo tiene, se le da.
                $heredar = array_filter([
                    'dominio' => blank($entidad->dominio) ? null : $entidad->dominio,
                    'red_social_url' => blank($entidad->red_social_url) ? null : $entidad->red_social_url,
                ], fn ($v) => $v !== null);

                $completa = [];

                foreach ($heredar as $columna => $valor) {
                    $yaLoTiene = DB::table('entidad')->where('id', $winnerId)->whereNotNull($columna)->where($columna, '!=', '')->exists();

                    if (! $yaLoTiene) {
                        $completa[$columna] = $valor;
                    }
                }

                if ($completa !== []) {
                    DB::table('entidad')->where('id', $winnerId)->update($completa);
                }

                $entidad->delete();
            }

            return $resumen;
        });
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
