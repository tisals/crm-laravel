<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * crm:merge-entities — Fusionar dos entidades duplicadas.
 *
 * Estrategia: la entidad GANADORA absorbe a la HUÉRFANA.
 *
 * TODO SE MUEVE (no se borra):
 *   - oportunidad, seguimiento, servicio, lugar, canal, evento de campaña
 *   - contacto (el del huérfano): pasa a la ganadora. Si la ganadora ya
 *     tenía un contacto con el mismo correo, se completan sus campos
 *     vacíos con los del huérfano y el duplicado se borra (es la misma
 *     persona).
 *   - vínculo de usuario (entidad_usuario): el usuario sigue viendo la
 *     entidad (ganadora y huérfana a la vez no lo puede tener).
 *   - vínculo de app (app_entidad): la entidad conserva las apps. Perder
 *     este vínculo es perder el acceso a la app de la marca.
 *   - suscriptor de campaña (frio_suscriptor): la audiencia no se pierde.
 *
 * La entidad huérfana se BORRA DE FORMA SUAVE (deleted_at): el merge es
 * reversible, y el historial de la auditoría (actividad) queda.
 *
 * NO se preserva el historial de la entidad: es un merge. Hacer --dry-run
 * primero para ver qué se va a tocar.
 *
 * Uso:
 *   php artisan crm:merge-entities 361 451 --dry-run
 *   php artisan crm:merge-entities 361 451          # ejecuta el merge
 */
class CrmMergeEntities extends Command
{
    protected $signature = 'crm:merge-entities
        {winner : ID de la entidad que sobrevive (ganadora)}
        {loser : ID de la entidad que se va a absorber (huérfana)}
        {--dry-run : Solo mostrar lo que se haría}';

    protected $description = 'Fusionar dos entidades duplicadas (winner absorbe a loser)';

    /**
     * Las tablas que llevan `entidad_id` y hay que MOVER (no borrar).
     *
     * La clave foranea de casi todas es CASCADE: borrar la entidad se
     * lleva por delante los vinculos de app, los de usuario y los
     * suscriptores de campana. Por eso el merge mueve y despues borra de
     * forma suave.
     *
     * @var array<int, string>
     */
    private const TABLAS_A_MOVER = [
        'oportunidad',
        'seguimiento',
        'servicios',
        'lugares_entidad',
        'entidad_canal',
        'frio_evento',
    ];

    public function handle(): int
    {
        $winnerId = (int) $this->argument('winner');
        $loserId = (int) $this->argument('loser');
        $dryRun = (bool) $this->option('dry-run');

        if ($winnerId === $loserId) {
            $this->error('winner y loser no pueden ser el mismo ID');

            return self::FAILURE;
        }

        $winner = DB::table('entidad')->where('id', $winnerId)->first();
        $loser = DB::table('entidad')->where('id', $loserId)->first();

        if (! $winner) {
            $this->error("No existe la entidad winner (id={$winnerId})");

            return self::FAILURE;
        }

        if (! $loser) {
            $this->error("No existe la entidad loser (id={$loserId})");

            return self::FAILURE;
        }

        $this->info('════════════════════════════════════════════════════════════');
        $this->info(' Merge de entidades');
        $this->info('════════════════════════════════════════════════════════════');
        $this->info(" GANADORA (sobrevive): id={$winner->id} \"{$winner->nombre}\"");
        $this->info(" HUÉRFANA  (se borra):  id={$loser->id} \"{$loser->nombre}\"");
        $this->info('════════════════════════════════════════════════════════════');

        $this->line('');
        $this->line('Lo que tiene la huérfana y se mueve a la ganadora:');

        foreach (self::TABLAS_A_MOVER as $tabla) {
            $n = DB::table($tabla)->where('entidad_id', $loserId)->count();

            if ($n > 0) {
                $this->line(sprintf('  - %-20s %d', $tabla, $n));
            }
        }

        $contactos = DB::table('contacto')->where('entidad_id', $loserId)->get(['id', 'nombres', 'apellidos', 'email_contacto']);
        $this->line(sprintf('  - %-20s %d', 'contacto', $contactos->count()));

        $usuarios = DB::table('entidad_usuario')->where('entidad_id', $loserId)->count();
        $this->line(sprintf('  - %-20s %d', 'entidad_usuario', $usuarios));

        $apps = DB::table('app_entidad')->where('entidad_id', $loserId)->count();
        $this->line(sprintf('  - %-20s %d', 'app_entidad', $apps));

        $suscriptores = DB::table('frio_suscriptor')->where('entidad_id', $loserId)->count();
        $this->line(sprintf('  - %-20s %d', 'frio_suscriptor', $suscriptores));

        if ($contactos->isNotEmpty()) {
            $this->line('');
            $this->line('Contactos:');

            foreach ($contactos as $c) {
                $this->line(sprintf('  - [cto=%d] %s %s <%s>', $c->id, $c->nombres, $c->apellidos, $c->email_contacto));
            }
        }

        if ($dryRun) {
            $this->line('');
            $this->warn('DRY-RUN: nada se modificó. Re-correr sin --dry-run para aplicar.');

            return self::SUCCESS;
        }

        if (! $this->confirm('¿Aplicar el merge?', false)) {
            $this->info('Cancelado por el usuario.');

            return self::FAILURE;
        }

        return DB::transaction(function () use ($winnerId, $loserId, $contactos): int {
            $resumen = [];

            // 1. Lo que se mueve tal cual.
            foreach (self::TABLAS_A_MOVER as $tabla) {
                $resumen[$tabla] = DB::table($tabla)
                    ->where('entidad_id', $loserId)
                    ->update(['entidad_id' => $winnerId]);
            }

            // 2. Los contactos: la misma persona puede estar en las dos.
            $duplicados = 0;

            foreach (DB::table('contacto')->where('entidad_id', $loserId)->get() as $contacto) {
                $gemelo = DB::table('contacto')
                    ->where('entidad_id', $winnerId)
                    ->where('email_contacto', $contacto->email_contacto)
                    ->first();

                if ($gemelo) {
                    // La ganadora ya tiene a esa persona: se completan sus
                    // campos vacios y el duplicado se borra.
                    $completar = array_filter([
                        'nombres' => blank($gemelo->nombres) ? $contacto->nombres : null,
                        'apellidos' => blank($gemelo->apellidos) ? $contacto->apellidos : null,
                        'tel_contacto' => blank($gemelo->tel_contacto) ? $contacto->tel_contacto : null,
                        'movil' => blank($gemelo->movil) ? $contacto->movil : null,
                        'cargo' => blank($gemelo->cargo) ? $contacto->cargo : null,
                    ], fn ($v) => $v !== null);

                    // Si no hay nada que completar, no se toca la fila:
                    // un update([]) arma SQL invalido.
                    if ($completar !== []) {
                        DB::table('contacto')->where('id', $gemelo->id)->update($completar);
                    }

                    DB::table('contacto')->where('id', $contacto->id)->delete();
                    $duplicados++;

                    continue;
                }

                DB::table('contacto')->where('id', $contacto->id)->update(['entidad_id' => $winnerId]);
            }

            $resumen['contacto'] = $contactos->count() - $duplicados;
            $resumen['contacto_duplicado'] = $duplicados;

            // 3. Los vinculos de usuario: el usuario sigue viendo la entidad.
            $resumen['entidad_usuario'] = $this->moverVinculos(
                'entidad_usuario',
                ['usuario_id', 'entidad_id'],
                'usuario_id',
                $loserId,
                $winnerId,
            );

            // 4. Los vinculos de app: la entidad conserva las apps (el
            //    acceso de la marca no se pierde).
            $resumen['app_entidad'] = $this->moverVinculos(
                'app_entidad',
                ['app_id', 'entidad_id'],
                'app_id',
                $loserId,
                $winnerId,
            );

            // 5. Los suscriptores de campana: la audiencia no se pierde.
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
                    // El mismo contacto ya esta en la campana: su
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
                $entidad->delete();
            }

            $this->line('');
            $this->info('════════════════════════════════════════════════════════════');
            $this->info(' Merge aplicado');
            $this->info('════════════════════════════════════════════════════════════');

            foreach ($resumen as $que => $cuantos) {
                if ($cuantos > 0) {
                    $this->line(sprintf('  - %-26s %d', $que, $cuantos));
                }
            }

            $this->line('  - la entidad huérfana quedó borrada de forma suave (se puede deshacer)');

            return self::SUCCESS;
        });
    }

    /**
     * Mueve los vinculos de la huérfana a la ganadora.
     *
     * La llave es compound (usuario+entidad, app+entidad): si la
     * ganadora ya tiene ese vinculo, no se duplica.
     *
     * @param  array<int, string>  $columnas
     */
    private function moverVinculos(string $tabla, array $columnas, string $columnaLlave, int $loserId, int $winnerId): int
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
