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
        // of the Vesta app (see config/alcance.php). When the program
        // grows, the other psychologists get their own row here with
        // their own scope in the same config.
        $roles = ['SuperAdmin', 'Comercial', 'Operaciones', 'Finanzas', 'Cliente', 'Psicólogo líder'];

        foreach ($roles as $nombre) {
            Rol::firstOrCreate(['nombre' => $nombre], [
                'estado' => 'Activo',
            ]);
        }
    }
}
