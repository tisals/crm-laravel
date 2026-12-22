<?php

namespace Tests\Feature;

use App\Models\App;
use App\Models\Entidad;
use App\Models\Rol;
use App\Models\Usuario;
use App\Models\UsuarioAppRol;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The role a user holds IN AN APP (the relation N:M).
 *
 * A user has ONE global role in the CRM and, in each app he reaches, the
 * role he holds there: Patricia Moreno is a Comercial in the CRM and the
 * administrator of Vesta. Until this relation existed, nothing said so:
 * the apps only saw the global role.
 */
class RolEnAppTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function el_rol_por_app_es_el_del_usuario_en_esa_app(): void
    {
        Cache::flush();

        $rolComercial = Rol::create(['nombre' => 'Comercial', 'estado' => 'Activo']);
        $rolAdminApp = Rol::create(['nombre' => 'Administrador de app', 'estado' => 'Activo']);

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

        $usuario = Usuario::create([
            'nombre' => 'Patricia Moreno',
            'email' => 'patricia-rol-app@test.com',
            'password_hash' => bcrypt('secreto-de-prueba'),
            'rol_id' => $rolComercial->id,
            'estado' => 'Activo',
        ]);

        DB::table('entidad_usuario')->insert([
            'usuario_id' => $usuario->id,
            'entidad_id' => $entidad->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // The role of his own in that app: the administrator of it.
        UsuarioAppRol::create([
            'usuario_id' => $usuario->id,
            'app_id' => $app->id,
            'rol_id' => $rolAdminApp->id,
        ]);

        $bundle = app(\App\Application\UseCases\Me\GetMyIdentityUseCase::class)->execute($usuario->id);

        $this->assertNotNull($bundle);

        $roles = collect($bundle['apps'])->pluck('rol', 'slug');

        $this->assertSame('Administrador de app', $roles['vesta'] ?? null);
        $this->assertSame('Comercial', $bundle['user']['rol_nombre'], 'El rol global sigue siendo el del CRM.');
    }

    #[Test]
    public function cambiar_el_rol_en_una_app_se_ve_en_el_bundle_de_identidad(): void
    {
        // El bundle se sirve del SNAPSHOT (un read model). Si ese snapshot
        // sobrevive al cambio del rol marcado como "fresco", la API
        // sigue respondiendo el bundle viejo y Mercury recibe el viejo:
        // el rol nuevo no aparecia en ninguna parte.
        Cache::flush();

        $rolComercial = Rol::create(['nombre' => 'Comercial', 'estado' => 'Activo']);
        $rolAdminApp = Rol::create(['nombre' => 'Administrador de app', 'estado' => 'Activo']);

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

        $usuario = Usuario::create([
            'nombre' => 'Patricia Moreno',
            'email' => 'patricia-rol-app@test.com',
            'password_hash' => bcrypt('secreto-de-prueba'),
            'rol_id' => $rolComercial->id,
            'estado' => 'Activo',
        ]);

        DB::table('entidad_usuario')->insert([
            'usuario_id' => $usuario->id,
            'entidad_id' => $entidad->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        UsuarioAppRol::create([
            'usuario_id' => $usuario->id,
            'app_id' => $app->id,
            'rol_id' => $rolComercial->id,
        ]);

        // El bundle de antes: el rol en esa app es el comercial.
        $useCase = app(\App\Application\UseCases\Me\GetMyIdentityUseCase::class);
        $antes = collect($useCase->execute($usuario->id)['apps'])->pluck('rol', 'slug');
        $this->assertSame('Comercial', $antes['vesta'] ?? null);

        // El cambio: ahora administra esa app.
        app(\App\Application\UseCases\Usuario\AsignarRolEnAppUseCase::class)
            ->execute($usuario->id, $app->id, $rolAdminApp->id);

        $despues = collect($useCase->execute($usuario->id)['apps'])->pluck('rol', 'slug');

        $this->assertSame('Administrador de app', $despues['vesta'] ?? null, 'El bundle tiene que servir el rol nuevo.');
    }

    #[Test]
    public function sin_rol_propio_el_usuario_trae_el_global(): void
    {
        Cache::flush();

        // El que hereda del TENANT (un cliente): sus apps son las de su
        // entidad y no tiene rol propio en ninguna, asi que la app ve el
        // rol GLOBAL.
        //
        // Para el equipo el fallback no aplica: sus apps se dan una por
        // una en el menu de roles por app, y sin fila no llega a ninguna
        // (ver `sin_rol_por_app_el_usuario_del_equipo_no_alcanza_ninguna_app`).
        $rolCliente = Rol::create(['nombre' => 'Cliente', 'estado' => 'Activo']);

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

        $usuario = Usuario::create([
            'nombre' => 'Cliente de prueba',
            'email' => 'cliente-rol-app@test.com',
            'password_hash' => bcrypt('secreto-de-prueba'),
            'rol_id' => $rolCliente->id,
            'estado' => 'Activo',
        ]);

        DB::table('entidad_usuario')->insert([
            'usuario_id' => $usuario->id,
            'entidad_id' => $entidad->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $bundle = app(\App\Application\UseCases\Me\GetMyIdentityUseCase::class)->execute($usuario->id);

        $roles = collect($bundle['apps'])->pluck('rol', 'slug');

        $this->assertSame('Cliente', $roles['vesta'] ?? null);
    }

    #[Test]
    public function crear_un_usuario_con_roles_por_app(): void
    {
        Cache::flush();

        $rolComercial = Rol::create(['nombre' => 'Comercial', 'estado' => 'Activo']);
        $rolAdminApp = Rol::create(['nombre' => 'Administrador de app', 'estado' => 'Activo']);

        $app = App::create([
            'slug' => 'vesta',
            'nombre' => 'Vesta',
            'tipo' => 'internal',
            'auth_type' => 'sanctum',
            'activo' => 1,
        ]);

        // The form of the user sends the roles he holds in each app.
        $r = $this->withHeader('Authorization', 'Bearer '.$this->tokenAdmin())
            ->postJson('/api/v1/usuarios', [
                'nombre' => 'Oscar Javier Galindo',
                'email' => 'oscar-roles@test.com',
                'password' => 'secreto-de-prueba',
                'rol_id' => $rolComercial->id,
                'estado' => 'Activo',
                'roles_por_app' => [
                    ['app_id' => $app->id, 'rol_id' => $rolAdminApp->id],
                ],
            ]);

        $r->assertStatus(201);

        $usuarioId = $r->json('data.id');

        $this->assertDatabaseHas('usuario_app_rol', [
            'usuario_id' => $usuarioId,
            'app_id' => $app->id,
            'rol_id' => $rolAdminApp->id,
        ]);
    }

    /**
     * A token of an administrator (the endpoints of users are for admins).
     */
    private function tokenAdmin(): string
    {
        $rol = Rol::firstOrCreate(['nombre' => 'Admin'], ['estado' => 'Activo']);

        \App\Models\Permiso::firstOrCreate(['rol_id' => $rol->id, 'vista' => '*']);

        $usuario = \App\Models\Usuario::create([
            'nombre' => 'Admin de prueba',
            'email' => 'admin-roles-app@test.com',
            'password_hash' => bcrypt('secreto-de-prueba'),
            'rol_id' => $rol->id,
            'estado' => 'Activo',
        ]);

        return $usuario->createToken('test-token')->plainTextToken;
    }

    #[Test]
    public function el_administrador_de_una_app_recibe_todos_sus_clientes(): void
    {
        Cache::flush();

        $rolComercial = Rol::create(['nombre' => 'Comercial', 'estado' => 'Activo']);
        $rolAdminApp = Rol::create(['nombre' => 'Administrador de app', 'estado' => 'Activo']);

        $app = App::create([
            'slug' => 'vesta',
            'nombre' => 'Vesta',
            'tipo' => 'internal',
            'auth_type' => 'sanctum',
            'activo' => 1,
        ]);

        $suyo = Entidad::create([
            'tipo_persona' => 'Juridica',
            'nombre' => 'AVAL VALOR COMPARTIDO S.A.S.',
            'dominio' => 'avalvc.com.co',
            'estado' => 'Cliente',
        ]);

        // Another client of the app that the user does NOT carry in his
        // commercial portfolio.
        $otro = Entidad::create([
            'tipo_persona' => 'Juridica',
            'nombre' => 'BANCO COMERCIAL AV VILLAS S.A.',
            'dominio' => 'bancoavvillas.com.co',
            'estado' => 'Cliente',
        ]);

        DB::table('app_entidad')->insert([
            [
                'app_id' => $app->id,
                'entidad_id' => $suyo->id,
                'estado' => 'Activo',
                'fecha_contrato' => now()->toDateString(),
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'app_id' => $app->id,
                'entidad_id' => $otro->id,
                'estado' => 'Activo',
                'fecha_contrato' => now()->toDateString(),
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $usuario = Usuario::create([
            'nombre' => 'Patricia Moreno',
            'email' => 'patricia-clientes@test.com',
            'password_hash' => bcrypt('secreto-de-prueba'),
            'rol_id' => $rolComercial->id,
            'estado' => 'Activo',
        ]);

        // Only ONE entity in his portfolio.
        DB::table('entidad_usuario')->insert([
            'usuario_id' => $usuario->id,
            'entidad_id' => $suyo->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $useCase = app(\App\Application\UseCases\Me\GetMyAppPermissionsUseCase::class);

        // Without a role of his own in the app: only his portfolio.
        $nits = $useCase->execute($usuario->id, 'vesta');
        $ids = collect($nits['permisos'])->pluck('entidad_id');

        $this->assertTrue($ids->contains($suyo->id));
        $this->assertFalse($ids->contains($otro->id), 'Sin rol en la app, solo su cartera.');

        // As the administrator of the app: the WHOLE client list.
        UsuarioAppRol::create([
            'usuario_id' => $usuario->id,
            'app_id' => $app->id,
            'rol_id' => $rolAdminApp->id,
        ]);

        // The answer is cached for five minutes; the assignment invalidates
        // it, and here we do it by hand.
        Cache::flush();

        $nits2 = $useCase->execute($usuario->id, 'vesta');
        $ids2 = collect($nits2['permisos'])->pluck('entidad_id');

        $this->assertTrue($ids2->contains($otro->id), 'El administrador de la app recibe todos sus clientes.');
    }
}
