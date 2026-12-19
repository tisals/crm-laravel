<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * crm:asignar-roles-en-apps — fills the relation N:M between users and
 * apps (`usuario_app_rol`): the role each user holds IN each app.
 *
 * Until this relation existed, a user had ONE role (the global one) and
 * the apps could not tell an administrator from a common user: Patricia
 * Moreno was a Comercial in the CRM and the administrator of Vesta, and
 * nothing said so.
 *
 * The rule of the backfill:
 *   - the super administrator is the administrator of every app he reaches;
 *   - the rest keep the role they have globally, in every app they reach
 *     (a Comercial is a Comercial in Mercury too).
 *
 * Idempotent: it can run as many times as needed.
 */
class AsignarRolesEnAppsCommand extends Command
{
    protected $signature = 'crm:asignar-roles-en-apps
        {--dry-run : Solo mostrar lo que se haria}';

    protected $description = 'Asigna a cada usuario el rol que tiene en cada app (relacion N:M usuario-app-rol)';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        // The apps each user reaches: the ones of the entities he is
        // linked to (and the ones of his own brand, for the house).
        $appsPorUsuario = DB::table('entidad_usuario as eu')
            ->join('app_entidad as ae', 'ae.entidad_id', '=', 'eu.entidad_id')
            ->where('ae.estado', 'Activo')
            ->groupBy('eu.usuario_id')
            ->select('eu.usuario_id', DB::raw('COUNT(DISTINCT ae.app_id) as apps'))
            ->get()
            ->keyBy('usuario_id');

        $usuarios = DB::table('usuarios')
            ->join('roles', 'roles.id', '=', 'usuarios.rol_id')
            ->whereNull('usuarios.deleted_at')
            ->whereNull('roles.deleted_at')
            ->select('usuarios.id', 'usuarios.nombre', 'roles.nombre as rol')
            ->get();

        $asignados = 0;
        $omitidos = 0;

        foreach ($usuarios as $usuario) {
            if (! $appsPorUsuario->has($usuario->id)) {
                continue;
            }

            $appIds = $this->appsDelUsuario((int) $usuario->id);

            foreach ($appIds as $appId) {
                $existente = DB::table('usuario_app_rol')
                    ->where('usuario_id', $usuario->id)
                    ->where('app_id', $appId)
                    ->whereNull('deleted_at')
                    ->exists();

                if ($existente) {
                    $omitidos++;

                    continue;
                }

                // The super administrator administers every app; the rest
                // carry their global role into it.
                $rolId = $this->rolIdDe($usuario->rol);

                if ($rolId === null) {
                    continue;
                }

                if (! $dryRun) {
                    DB::table('usuario_app_rol')->insertOrIgnore([
                        'usuario_id' => $usuario->id,
                        'app_id' => $appId,
                        'rol_id' => $rolId,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }

                $asignados++;
            }
        }

        if ($dryRun) {
            $this->info("DRY-RUN: se asignarian {$asignados} roles por app ({$omitidos} ya estaban).");
        } else {
            $this->info("Roles por app asignados: {$asignados} (ya estaban: {$omitidos}).");
        }

        return self::SUCCESS;
    }

    /**
     * @return array<int, int>
     */
    private function appsDelUsuario(int $usuarioId): array
    {
        return DB::table('entidad_usuario as eu')
            ->join('app_entidad as ae', 'ae.entidad_id', '=', 'eu.entidad_id')
            ->where('eu.usuario_id', $usuarioId)
            ->where('ae.estado', 'Activo')
            ->distinct()
            ->pluck('ae.app_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    private function rolIdDe(string $nombreRol): ?int
    {
        $id = DB::table('roles')
            ->where('nombre', $nombreRol)
            ->whereNull('deleted_at')
            ->value('id');

        return $id === null ? null : (int) $id;
    }
}
