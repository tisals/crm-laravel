<?php

namespace App\Console\Commands;

use App\Application\Services\DigitoVerificacionNit;
use App\Infrastructure\Webhook\EntidadesSnapshotEmitter;
use App\Models\Entidad;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * crm:nit-con-dv — Poner el NIT COMPLETO (9 digitos + verificador) en
 * `entidad.identificacion`.
 *
 * `identificacion` es el campo que leen las apps (y el espejo de
 * Mercury): una app que compara por NIT solo funciona si el numero
 * que trae el CRM tiene la misma forma que el que tiene la app (con
 * digito de verificacion).
 *
 * El enriquecimiento escribe el NIT de 9 digitos (la base), asi que
 * contra una lista de 10 digitos no coincide nada.
 *
 * Uso:
 *   php artisan crm:nit-con-dv --id=2197
 *   php artisan crm:nit-con-dv --app=vesta
 *   php artisan crm:nit-con-dv --todas
 */
class NitConDvCommand extends Command
{
    protected $signature = 'crm:nit-con-dv
        {--id= : ID de una entidad}
        {--app= : Las entidades que tienen esa app (slug)}
        {--todas : Todas las entidades con NIT}
        {--dry-run : Solo mostrar lo que se haria}
        {--sin-push : No empujar el snapshot a Mercury}';

    protected $description = 'Pone el NIT completo (con digito de verificacion) en entidad.identificacion';

    public function handle(EntidadesSnapshotEmitter $emitter): int
    {
        $id = (int) $this->option('id');
        $app = trim((string) $this->option('app'));
        $todas = (bool) $this->option('todas');
        $dryRun = (bool) $this->option('dry-run');
        $sinPush = (bool) $this->option('sin-push');

        if ($id === 0 && $app === '' && ! $todas) {
            $this->error('Falta --id, --app o --todas.');

            return self::FAILURE;
        }

        $query = Entidad::query()->whereNull('deleted_at')->orderBy('id');

        if ($id > 0) {
            $query->where('id', $id);
        } elseif ($app !== '') {
            $query->whereIn('id', DB::table('app_entidad')
                ->join('apps', 'apps.id', '=', 'app_entidad.app_id')
                ->where('apps.slug', $app)
                ->where('app_entidad.estado', 'Activo')
                ->pluck('entidad_id'));
        }

        $entidades = $query->get();

        $puestos = 0;
        $yaEstaban = 0;
        $sinNit = 0;
        $conflictos = [];

        foreach ($entidades as $entidad) {
            $base = trim((string) ($entidad->nit ?: ''));

            if ($base === '') {
                $base = trim((string) ($entidad->identificacion ?: ''));
            }

            $completo = DigitoVerificacionNit::nitCompleto($base);

            if ($completo === null) {
                $sinNit++;
                $this->line(sprintf('  · #%d %s (sin NIT usable: "%s")', $entidad->id, $entidad->nombre, $base));

                continue;
            }

            if ((string) $entidad->identificacion === $completo) {
                $yaEstaban++;
                $this->line(sprintf('  = #%d %s (ya tenía %s)', $entidad->id, $entidad->nombre, $completo));

                continue;
            }

            // La identificacion es UNICA: si otro NIT ya lo tiene, el
            // cambio no se puede hacer (son dos empresas con el mismo
            // NIT: eso lo resuelve la fusion).
            $ocupadoPor = DB::table('entidad')
                ->where('identificacion', $completo)
                ->where('id', '!=', $entidad->id)
                ->first();

            if ($ocupadoPor !== null) {
                $conflictos[] = sprintf('#%d %s -> %s (ya lo tiene #%d %s)', $entidad->id, $entidad->nombre, $completo, $ocupadoPor->id, $ocupadoPor->nombre);
                $this->warn(sprintf('  ! #%d %s: el NIT %s ya lo tiene #%d %s', $entidad->id, $entidad->nombre, $completo, $ocupadoPor->id, $ocupadoPor->nombre));

                continue;
            }

            $this->line(sprintf('  ✓ #%d %s: %s -> %s', $entidad->id, $entidad->nombre, (string) ($entidad->identificacion ?: '(vacio)'), $completo));

            if ($dryRun) {
                $puestos++;

                continue;
            }

            $entidad->identificacion = $completo;
            $entidad->save();

            // El espejo de Mercury es lo que leen las apps: sin
            // empujar el snapshot, el NIT nuevo no llega.
            if (! $sinPush) {
                $emitter->emit($entidad->id, 'updated');
            }

            $puestos++;
        }

        $this->newLine();
        $this->info('  NIT puestos:      '.$puestos);
        $this->info('  Ya estaban bien:  '.$yaEstaban);
        $this->info('  Sin NIT usable:   '.$sinNit);
        $this->info('  Conflictos:       '.count($conflictos));

        if ($dryRun) {
            $this->warn('DRY-RUN: nada se modificó.');
        }

        return self::SUCCESS;
    }
}
