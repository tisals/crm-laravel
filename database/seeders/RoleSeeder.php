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
        $roles = ['SuperAdmin', 'Comercial', 'Operaciones', 'Finanzas', 'Cliente'];

        foreach ($roles as $nombre) {
            Rol::firstOrCreate(['nombre' => $nombre], [
                'estado' => 'Activo',
            ]);
        }
    }
}
