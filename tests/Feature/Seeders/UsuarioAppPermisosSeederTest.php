<?php

namespace Tests\Feature\Seeders;

use App\Models\App;
use App\Models\Rol;
use App\Models\Usuario;
use App\Models\UsuarioAppPermiso;
use Database\Seeders\UsuarioAppPermisosSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The wildcard of the admin over the apps of the catalog.
 *
 * The seeder looked for the admin with `rol_id = 1`, but the SuperAdmin
 * role is resolved by NAME and its id depends on the order of the seed: in
 * a database seeded in another order the lookup found nobody, the seeder
 * skipped the grant and the admin ended up with ZERO app permissions (the
 * identity bundle came back empty and the hub could not launch anything).
 *
 * The admin is found by its canonical email, and the role by its name.
 */
class UsuarioAppPermisosSeederTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function el_admin_recibe_el_comodin_de_las_apps_aunque_el_rol_superadmin_no_sea_el_id_1(): void
    {
        // The SuperAdmin role does NOT have to be the id 1.
        Rol::create(['nombre' => 'Comercial', 'estado' => 'Activo']);
        $superAdmin = Rol::create(['nombre' => 'SuperAdmin', 'estado' => 'Activo']);

        $this->assertNotSame(1, $superAdmin->id, 'El rol SuperAdmin no es el id 1 en este escenario');

        $admin = Usuario::create([
            'nombre' => 'Admin Principal',
            'email' => 'admin@tecnoinnsoft.dev',
            'password_hash' => bcrypt('password'),
            'rol_id' => $superAdmin->id,
            'estado' => 'Activo',
        ]);

        App::create(['slug' => 'faro', 'nombre' => 'FARO', 'tipo' => 'internal', 'activo' => true]);
        App::create(['slug' => 'janus', 'nombre' => 'Janus', 'tipo' => 'internal', 'activo' => true]);

        $this->seed(UsuarioAppPermisosSeeder::class);

        $this->assertSame(
            2,
            UsuarioAppPermiso::where('usuario_id', $admin->id)->whereNull('deleted_at')->count(),
            'El admin tiene el comodin de cada app del catalogo'
        );
    }

    #[Test]
    public function el_sembrador_es_idempotente(): void
    {
        Rol::create(['nombre' => 'SuperAdmin', 'estado' => 'Activo']);

        $admin = Usuario::create([
            'nombre' => 'Admin Principal',
            'email' => 'admin@tecnoinnsoft.dev',
            'password_hash' => bcrypt('password'),
            'rol_id' => Rol::where('nombre', 'SuperAdmin')->first()->id,
            'estado' => 'Activo',
        ]);

        App::create(['slug' => 'faro', 'nombre' => 'FARO', 'tipo' => 'internal', 'activo' => true]);

        $this->seed(UsuarioAppPermisosSeeder::class);
        $this->seed(UsuarioAppPermisosSeeder::class);

        $this->assertSame(
            1,
            UsuarioAppPermiso::where('usuario_id', $admin->id)->whereNull('deleted_at')->count(),
            'Correr el sembrador dos veces no duplica los permisos'
        );
    }
}
