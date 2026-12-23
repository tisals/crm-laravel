<?php

namespace Tests\Feature;

use App\Models\App;
use App\Models\Entidad;
use App\Models\Rol;
use App\Models\Usuario;
use App\Models\UsuarioAppPermiso;
use App\Models\UsuarioAppRol;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The app-scoped permissions of a user in the identity bundle.
 *
 * `usuario_app_permisos` is how a person is an ADMIN of an app without
 * being an admin of the CRM: the commercial who administers Vesta is
 * Comercial here and has the whole permission set scoped to that app.
 *
 * The bundle publishes them TWO ways: per app (`apps[].permisos`) and in
 * the flat union (`permisos`). The flat one used to join the scoped
 * permissions of EVERY user: anyone linked to an entity with an app active
 * inherited the grants of the others, the wildcard of the super admin
 * included.
 */
class PermisosPorAppTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function el_bundle_no_trae_los_permisos_por_app_de_otros_usuarios(): void
    {
        Cache::flush();

        $rol = Rol::create(['nombre' => 'Comercial', 'estado' => 'Activo']);

        $app = App::create([
            'slug' => 'vesta',
            'nombre' => 'Vesta',
            'tipo' => 'internal',
            'auth_type' => 'sanctum',
            'activo' => 1,
        ]);

        $entidad = Entidad::create([
            'tipo_persona' => 'Juridica',
            'nombre' => 'AVAL VALOR COMPARTIDO S.A.S.',
            'dominio' => 'avalvc.com.co',
            'estado' => 'Cliente',
        ]);

        DB::table('app_entidad')->insert([
            'app_id' => $app->id,
            'entidad_id' => $entidad->id,
            'estado' => 'Activo',
            'fecha_contrato' => now()->toDateString(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $admin = Usuario::create([
            'nombre' => 'Admin de prueba',
            'email' => 'admin-app@test.com',
            'password_hash' => bcrypt('secreto-de-prueba'),
            'rol_id' => $rol->id,
            'estado' => 'Activo',
        ]);

        // The one who administers the app: the whole set scoped to it.
        UsuarioAppPermiso::create([
            'usuario_id' => $admin->id,
            'app_id' => $app->id,
            'vista' => 'roles.store',
        ]);

        $otro = Usuario::create([
            'nombre' => 'Comercial comun',
            'email' => 'comercial-app@test.com',
            'password_hash' => bcrypt('secreto-de-prueba'),
            'rol_id' => $rol->id,
            'estado' => 'Activo',
        ]);

        // He is linked to the entity of the app AND he has it in the
        // per-app menu of roles (that is how a member of the team reaches
        // an app), but he was NOT granted anything scoped.
        DB::table('entidad_usuario')->insert([
            'usuario_id' => $otro->id,
            'entidad_id' => $entidad->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        UsuarioAppRol::create([
            'usuario_id' => $otro->id,
            'app_id' => $app->id,
            'rol_id' => $rol->id,
        ]);

        $bundle = app(\App\Application\UseCases\Me\GetMyIdentityUseCase::class)->execute($otro->id);

        $this->assertNotNull($bundle);

        $this->assertNotContains(
            'roles.store',
            $bundle['permisos'],
            'Los permisos por app de otro usuario no pueden estar en el bundle de este.'
        );

        // Y los suyos (los scoped de SU app) si aparecen por app.
        $appVesta = collect($bundle['apps'])->firstWhere('slug', 'vesta');

        $this->assertNotNull($appVesta);
        $this->assertSame(
            [],
            $appVesta['permisos'] ?? [],
            'Sin concessions propias, la app no le da permisos a este usuario.'
        );
    }

    #[Test]
    public function cada_app_publica_el_rol_del_usuario_en_esa_app(): void
    {
        Cache::flush();

        $rol = Rol::create(['nombre' => 'Comercial', 'estado' => 'Activo']);

        $app = App::create([
            'slug' => 'vesta',
            'nombre' => 'Vesta',
            'tipo' => 'internal',
            'auth_type' => 'sanctum',
            'activo' => 1,
        ]);

        $otra = App::create([
            'slug' => 'minerva',
            'nombre' => 'Minerva',
            'tipo' => 'internal',
            'auth_type' => 'sanctum',
            'activo' => 1,
        ]);

        $entidad = Entidad::create([
            'tipo_persona' => 'Juridica',
            'nombre' => 'AVAL VALOR COMPARTIDO S.A.S.',
            'dominio' => 'avalvc.com.co',
            'estado' => 'Cliente',
        ]);

        DB::table('app_entidad')->insert([
            [
                'app_id' => $app->id,
                'entidad_id' => $entidad->id,
                'estado' => 'Activo',
                'fecha_contrato' => now()->toDateString(),
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'app_id' => $otra->id,
                'entidad_id' => $entidad->id,
                'estado' => 'Activo',
                'fecha_contrato' => now()->toDateString(),
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $usuario = Usuario::create([
            'nombre' => 'Patricia Moreno',
            'email' => 'patricia-app@test.com',
            'password_hash' => bcrypt('secreto-de-prueba'),
            'rol_id' => $rol->id,
            'estado' => 'Activo',
        ]);

        DB::table('entidad_usuario')->insert([
            'usuario_id' => $usuario->id,
            'entidad_id' => $entidad->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // The role he holds in vesta: the administrator of that app.
        $rolAdminApp = Rol::create(['nombre' => 'Administrador de app', 'estado' => 'Activo']);

        UsuarioAppRol::create([
            'usuario_id' => $usuario->id,
            'app_id' => $app->id,
            'rol_id' => $rolAdminApp->id,
        ]);

        // And in the other app another one: each app publishes the role
        // the person holds THERE, not the global one.
        $rolOperaciones = Rol::create(['nombre' => 'Operaciones', 'estado' => 'Activo']);

        UsuarioAppRol::create([
            'usuario_id' => $usuario->id,
            'app_id' => $otra->id,
            'rol_id' => $rolOperaciones->id,
        ]);

        $bundle = app(\App\Application\UseCases\Me\GetMyIdentityUseCase::class)->execute($usuario->id);

        $this->assertNotNull($bundle);

        $roles = collect($bundle['apps'])->pluck('rol', 'slug');

        $this->assertSame('Administrador de app', $roles['vesta'] ?? null, 'En esa app es el administrador.');
        $this->assertSame('Operaciones', $roles['minerva'] ?? null, 'En la otra app es el rol que tiene EN ELLA.');
        $this->assertSame('Comercial', $bundle['user']['rol_nombre'], 'El rol global sigue siendo el del CRM.');
    }
}
