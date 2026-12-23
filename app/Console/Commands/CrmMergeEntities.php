<?php

namespace App\Console\Commands;

use App\Application\Services\MergeEntidadesService;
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
 * La lógica del merge vive en `MergeEntidadesService`: el par a par y el
 * plan completo (crm:apply-merge-plan) usan EXACTAMENTE el mismo merge.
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

        $servicio = app(MergeEntidadesService::class);
        $resumen = $servicio->resumen($winnerId, $loserId);

        foreach ($resumen['mover'] as $tabla => $n) {
            if ($n > 0) {
                $this->line(sprintf('  - %-20s %d', $tabla, $n));
            }
        }

        $contactos = $resumen['contactos'];

        $this->line(sprintf('  - %-20s %d', 'contacto', $contactos->count()));
        $this->line(sprintf('  - %-20s %d', 'entidad_usuario', $resumen['entidad_usuario']));
        $this->line(sprintf('  - %-20s %d', 'app_entidad', $resumen['app_entidad']));
        $this->line(sprintf('  - %-20s %d', 'frio_suscriptor', $resumen['suscriptores']));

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

        $aplicado = $servicio->aplicar($winnerId, $loserId);

        $this->line('');
        $this->info('════════════════════════════════════════════════════════════');
        $this->info(' Merge aplicado');
        $this->info('════════════════════════════════════════════════════════════');

        foreach ($aplicado as $que => $cuantos) {
            if ($cuantos > 0) {
                $this->line(sprintf('  - %-26s %d', $que, $cuantos));
            }
        }

        $this->line('  - la entidad huérfana quedó borrada de forma suave (se puede deshacer)');

        return self::SUCCESS;
    }
}
