<?php

namespace Database\Seeders;

use App\Models\Permiso;
use App\Models\Rol;
use Illuminate\Database\Seeder;

class PermisoSeeder extends Seeder
{
    public function run(): void
    {
        $superAdmins = Rol::whereIn('nombre', ['SuperAdmin', 'Admin'])->get();

        foreach ($superAdmins as $admin) {
            Permiso::firstOrCreate([
                'rol_id' => $admin->id,
                'vista' => '*',
            ]);
        }

        $vistas = [
            'roles' => ['index', 'store', 'show', 'update', 'destroy'],
            'permisos' => ['index', 'store', 'show', 'update', 'destroy'],
            'usuarios' => ['index', 'store', 'show', 'update', 'destroy', 'toggle-status'],
            'ciudades' => ['index', 'show'],
            'productos' => ['index', 'store', 'show', 'update', 'destroy'],
            'etiquetas' => ['index', 'store', 'show', 'update', 'destroy'],
            // La unificacion de dos fichas que son la misma empresa NO
            // entra en la lista: es tarea de la administracion (el
            // comercial puede ver sus clientes, pero unificar fichas
            // mueve los contactos y las oportunidades de la cartera de
            // otro). Vive con el permiso comodin ('*') del SuperAdmin
            // y del Admin.
            'entidad' => ['index', 'store', 'show', 'update', 'destroy'],
            'contacto' => ['index', 'store', 'show', 'update', 'destroy', 'acciones'],
            'personas' => ['index', 'store', 'show', 'update', 'destroy'],
            'oportunidades' => ['index', 'store', 'show', 'update', 'destroy', 'ganar', 'clonar', 'version', 'bulk-move'],
            'seguimientos' => ['index', 'store', 'show', 'update', 'destroy'],
            'maestros' => ['index', 'store', 'show', 'update', 'destroy'],
            'servicios' => ['index', 'store', 'show', 'update', 'destroy', 'renew', 'byEntidad'],
            'detalles-servicio' => ['index', 'store', 'show', 'update', 'destroy'],
            'ordenes-servicio' => ['index', 'store', 'show', 'update', 'destroy'],
            'cuentas' => ['index', 'store', 'show', 'update', 'destroy'],
            'movimientos' => ['index', 'store', 'show', 'update', 'destroy'],
            'entidad-usuario' => ['index', 'store', 'destroy'],
            'pipelines' => ['index', 'store', 'show', 'update', 'destroy'],
            'pipelines.etapas' => ['index', 'store', 'show', 'update', 'destroy'],
            'apps' => ['index', 'store', 'show', 'update', 'destroy'],
            'apps.entidades' => ['index'],
            // La pantalla de roles POR APP (quien llega a la app y que rol
            // tiene en ella) y la asignacion de ese rol.
            'apps.roles' => ['index'],
            'usuarios.apps.rol' => ['store', 'destroy'],
            'entidad.apps' => ['index', 'assign', 'remove'],
            'me' => ['index'],
            'me.apps' => ['index'],
            'me.apps.permisos' => ['index'],
            'me.identity' => ['index'],
            'me.permisos' => ['index'],
            'usuarios.apps.permisos' => ['index', 'store', 'update', 'destroy', 'reset'],
            'usuarios.identity' => ['index'],
            'frio.campanias' => ['index', 'store', 'show', 'update', 'activar', 'desactivar', 'suscriptores'],
            'frio.pasos' => ['index', 'show', 'update', 'aprobar', 'rechazar', 'preview'],
            'frio.cuentas-correo' => ['index', 'store', 'update', 'probar'],
        ];

        $roles = Rol::whereNotIn('nombre', ['SuperAdmin', 'Admin'])->get();

        // The roles that CONSULT: the client of a brand (it sees its own
        // company), the psychologist leader of the BRP program (it sees
        // all the clients of Vesta) and the psychologist who attends the
        // clients assigned to it. They get the screens of reading and
        // nothing that writes, and they do not get the administration of
        // the CRM (users, roles, the permission matrix) nor the cold
        // campaigns, which are ours.
        $vistasDeConsulta = [
            'me' => ['index'],
            'me.apps' => ['index'],
            'me.apps.permisos' => ['index'],
            'me.identity' => ['index'],
            'me.permisos' => ['index'],
            'entidad' => ['index', 'show'],
            'contacto' => ['index', 'show'],
            'personas' => ['index', 'show'],
            'oportunidades' => ['index', 'show'],
            'seguimientos' => ['index', 'show'],
            'servicios' => ['index', 'show'],
            'cuentas' => ['index', 'show'],
            'productos' => ['index', 'show'],
            'maestros' => ['index', 'show'],
            'ciudades' => ['index', 'show'],
            'etiquetas' => ['index', 'show'],
            'apps' => ['index', 'show'],
            'apps.entidades' => ['index'],
            'entidad.apps' => ['index'],
        ];

        foreach ($roles as $rol) {
            // "Sin acceso" no es un tipo de usuario: es lo que el menu de
            // roles por app ofrece para QUITARLE una app a alguien que la
            // heredaria. No abre nada, ni aqui ni en ninguna parte.
            if ($rol->es_bloqueo) {
                continue;
            }

            $vistasDelRol = in_array($rol->nombre, ['Cliente', 'Psicólogo líder', 'Psicólogo'], true) ? $vistasDeConsulta : $vistas;

            // "Administrador de app" is a role that only says something
            // when it is assigned PER APP (the N:M of `usuario_app_rol`).
            // As a global role it must not open the administration of the
            // CRM: it gets the screens of reading and nothing else.
            if ($rol->nombre === 'Administrador de app') {
                $vistasDelRol = $vistasDeConsulta;
            }

            foreach ($vistasDelRol as $vista => $acciones) {
                foreach ($acciones as $accion) {
                    Permiso::firstOrCreate([
                        'rol_id' => $rol->id,
                        'vista' => "{$vista}.{$accion}",
                    ]);
                }
            }
        }
    }
}
