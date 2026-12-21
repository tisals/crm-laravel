<?php

namespace Database\Seeders;

use App\Models\Rol;
use Illuminate\Database\Seeder;

class RoleSeeder extends Seeder
{
    public function run(): void
    {
        // "Cliente" is the role of the CLIENT of a brand: the company that
        // consults its own data and the app of its brand (Vesta, for the
        // BRP assistance). It is read-only and its scope is the entity it
        // is linked to (see ScopeCarteraComercial).
        //
        // "Psicólogo líder" is the other side of the same coin: the person
        // of the house who LEADS the assistance program (the psychologist
        // of the program). It is read-only and its scope is the clients
        // of the Vesta app (see config/alcance.php).
        //
        // "Psicólogo" is the one who attends the clients it was given:
        // its scope is its OWN portfolio (the entities assigned to it),
        // not the whole client list of the app.
        //
        // "Administrador de app" is the role a user holds IN an app (the
        // relation N:M of `usuario_app_rol`): the commercial who
        // administers Vesta is a Comercial in the CRM and the
        // administrator of that app. As a global role it grants nothing
        // (it only says something when it is assigned per app).
        //
        // "Sin acceso" is not a kind of user: it is what the per-app menu
        // offers to REMOVE an app from the reach of someone who would
        // inherit it (a commercial reaches the apps of his entity, and
        // not all of them are his). It grants nothing and it is never
        // the global role of a user.
        $roles = ['SuperAdmin', 'Comercial', 'Operaciones', 'Finanzas', 'Cliente', 'Psicólogo líder', 'Psicólogo', 'Administrador de app'];

        foreach ($roles as $nombre) {
            Rol::firstOrCreate(['nombre' => $nombre], [
                'estado' => 'Activo',
            ]);
        }

        Rol::firstOrCreate(['nombre' => 'Sin acceso'], [
            'estado' => 'Activo',
            'es_bloqueo' => true,
        ]);
    }
}
