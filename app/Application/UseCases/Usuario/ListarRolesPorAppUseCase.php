<?php

namespace App\Application\UseCases\Usuario;

use App\Application\Services\AlcanceRolService;
use App\Application\Services\IdentidadTenantService;
use Illuminate\Support\Facades\DB;

/**
 * The role each user holds in an app (the administration screen of the
 * roles by app).
 *
 * The list is who COULD hold a role in that app:
 *   - the ones who already have one assigned there;
 *   - the ones who reach the app through the entities they are linked to;
 *   - the ones whose global role manages the app (the psychologist leader
 *     reaches Vesta even without an entity of her own).
 *
 * For each one: his global role, the role he has IN that app, and whether
 * the app has him among its administrators (config/alcance.php).
 */
class ListarRolesPorAppUseCase
{
    public function __construct(
        private IdentidadTenantService $identidad,
        private AlcanceRolService $alcance,
    ) {}

    /**
     * @return array{app: array, administradores: array<int,string>, usuarios: array<int, array<string,mixed>>}
     */
    public function execute(int $appId): ?array
    {
        $app = DB::table('apps')
            ->where('id', $appId)
            ->whereNull('deleted_at')
            ->first(['id', 'slug', 'nombre', 'tipo', 'activo']);

        if (! $app) {
            return null;
        }

        $administradores = (array) config('alcance.rol_por_app.'.$app->slug.'.admin', []);

        // The users who reach the app: through an entity, or because their
        // global role manages it.
        $usuarios = DB::table('usuarios')
            ->join('roles as rg', 'rg.id', '=', 'usuarios.rol_id')
            ->whereNull('usuarios.deleted_at')
            ->whereNull('rg.deleted_at')
            ->where(function ($q) use ($appId) {
                $q->whereExists(function ($sub) use ($appId) {
                    $sub->selectRaw('1')
                        ->from('entidad_usuario as eu')
                        ->join('app_entidad as ae', 'ae.entidad_id', '=', 'eu.entidad_id')
                        ->whereColumn('eu.usuario_id', 'usuarios.id')
                        ->where('ae.app_id', $appId)
                        ->where('ae.estado', 'Activo');
                })->orWhereExists(function ($sub) use ($appId) {
                    $sub->selectRaw('1')
                        ->from('usuario_app_rol as uar')
                        ->whereColumn('uar.usuario_id', 'usuarios.id')
                        ->where('uar.app_id', $appId)
                        ->whereNull('uar.deleted_at');
                });
            })
            ->select('usuarios.id', 'usuarios.nombre', 'usuarios.email', 'rg.id as rol_global_id', 'rg.nombre as rol_global')
            ->orderBy('usuarios.nombre')
            ->get();

        $rolesEnLaApp = DB::table('usuario_app_rol as uar')
            ->join('roles as r', 'r.id', '=', 'uar.rol_id')
            ->where('uar.app_id', $appId)
            ->whereNull('uar.deleted_at')
            ->whereNull('r.deleted_at')
            ->get(['uar.usuario_id', 'r.id as rol_id', 'r.nombre as rol_nombre', 'r.es_bloqueo'])
            ->keyBy('usuario_id');

        $filas = [];

        foreach ($usuarios as $u) {
            $enLaApp = $rolesEnLaApp->get((int) $u->id);

            $nombreEnLaApp = $enLaApp->rol_nombre ?? null;

            $filas[] = [
                'usuario_id' => (int) $u->id,
                'nombre' => $u->nombre,
                'email' => $u->email,
                // La CATEGORIA de la persona (staff o cliente), no su rol
                // global: la pantalla agrupa por ella. Al equipo le dan
                // sus apps una por una; el cliente solo ve las de su
                // entidad.
                'categoria' => $this->alcance->categoriaDeRol($u->rol_global),
                'rol_global' => ['id' => (int) $u->rol_global_id, 'nombre' => $u->rol_global],
                'rol_en_la_app' => $enLaApp
                    ? ['id' => (int) $enLaApp->rol_id, 'nombre' => $enLaApp->rol_nombre]
                    : null,
                // Whether the app has him among its administrators.
                'es_admin_de_la_app' => $nombreEnLaApp !== null && in_array($nombreEnLaApp, $administradores, true),
                // "Sin acceso": the app was taken away from him, even
                // though he would inherit it from his entity.
                'es_bloqueo' => (bool) ($enLaApp->es_bloqueo ?? false),
            ];
        }

        return [
            'app' => [
                'id' => (int) $app->id,
                'slug' => $app->slug,
                'nombre' => $app->nombre,
                'tipo' => $app->tipo,
                'activo' => (int) $app->activo,
            ],
            'administradores' => $administradores,
            'usuarios' => $filas,
        ];
    }
}
