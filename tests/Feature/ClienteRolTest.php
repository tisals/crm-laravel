<?php

namespace Tests\Feature;

use App\Models\Entidad;
use App\Models\Rol;
use App\Models\Usuario;
use Database\Seeders\PermisoSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The role of the CLIENT of a brand.
 *
 * A client (the company that contracts Vesta, for the BRP assistance)
 * is not a commercial of ours: it consults its own data and the app of
 * its brand, and nothing else.
 *
 * Two things have to be true:
 *   - the role EXISTS and can be picked in the front (the list of roles
 *     comes from the API, so the row is enough);
 *   - the client does not see the WHOLE directory. The brand scope does
 *     not apply to it (a client of Vesta is linked to a tenant that is
 *     not one of our two house brands) and its role is not "Comercial",
 *     so without a scope of its own it would read every company.
 */
class ClienteRolTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function el_rol_cliente_existe_y_solo_puede_consultar(): void
    {
        (new RoleSeeder)->run();
        (new PermisoSeeder)->run();

        $rol = Rol::where('nombre', 'Cliente')->first();

        $this->assertNotNull($rol, 'El rol tiene que existir para poder elegirlo en el front.');

        $vistas = DB::table('permisos')->where('rol_id', $rol->id)->pluck('vista')->all();

        $this->assertNotEmpty($vistas);
        $this->assertContains('entidad.index', $vistas);
        $this->assertContains('entidad.show', $vistas);

        foreach ($vistas as $vista) {
            $this->assertDoesNotMatchRegularExpression(
                '/\.(store|update|destroy|acciones|assign|remove|aprobar|rechazar|probar|activar|desactivar|ganar|clonar|version|bulk-move|toggle-status|renew|byEntidad)$/',
                $vista,
                "Un cliente consulta: la vista {$vista} escribe."
            );
        }
    }

    #[Test]
    public function un_cliente_solo_ve_las_entidades_que_esta_vinculado(): void
    {
        (new RoleSeeder)->run();
        (new PermisoSeeder)->run();

        [$usuario, $token] = $this->cliente('cliente@avalvc.com.co');

        $suya = $this->entidad('AVAL VALOR COMPARTIDO S.A.S.', 'avalvc.com.co');
        $otra = $this->entidad('OTRA EMPRESA S.A.S.', 'otra.com.co');

        DB::table('entidad_usuario')->insert([
            'usuario_id' => $usuario->id,
            'entidad_id' => $suya->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $r = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/entidad?per_page=50');

        $r->assertOk();

        $ids = collect($r->json('data.data'))->pluck('id');

        $this->assertTrue($ids->contains($suya->id), 'El cliente ve su propia entidad.');
        $this->assertFalse($ids->contains($otra->id), 'Un cliente no puede ver el directorio entero.');
    }

    #[Test]
    public function un_cliente_se_puede_asignar_a_una_entidad(): void
    {
        (new RoleSeeder)->run();
        (new PermisoSeeder)->run();

        [$usuario] = $this->cliente('cliente2@avalvc.com.co');

        $entidad = $this->entidad('AVAL VALOR COMPARTIDO S.A.S.', 'avalvc.com.co');

        // The link is made by an ADMIN (from the entity's form): the client
        // does not have the permission to create it, and it does not need
        // it. What matters is that the endpoint ACCEPTS a user with the
        // role "Cliente": before, the allowlist only knew Comercial and
        // SuperAdmin, so a client could never be linked to anything and
        // reached no app at all.
        [$admin, $tokenAdmin] = $this->usuario('SuperAdmin');

        $r = $this->withHeader('Authorization', 'Bearer '.$tokenAdmin)
            ->postJson('/api/v1/entidad-usuario', [
                'usuario_id' => $usuario->id,
                'entidad_id' => $entidad->id,
            ]);

        $r->assertSuccessful();

        $this->assertSame(
            1,
            DB::table('entidad_usuario')
                ->where('usuario_id', $usuario->id)
                ->where('entidad_id', $entidad->id)
                ->count(),
            'El vinculo tiene que quedar: es como el cliente llega a la app de su marca.'
        );
    }

    #[Test]
    public function se_ven_las_entidades_de_un_usuario(): void
    {
        (new RoleSeeder)->run();
        (new PermisoSeeder)->run();

        [$usuario] = $this->cliente('cliente3@avalvc.com.co');

        $entidad = $this->entidad('AVAL VALOR COMPARTIDO S.A.S.', 'avalvc.com.co');
        $otra = $this->entidad('OTRA EMPRESA S.A.S.', 'otra.com.co');

        DB::table('entidad_usuario')->insert([
            'usuario_id' => $usuario->id,
            'entidad_id' => $entidad->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        [$admin, $tokenAdmin] = $this->usuario('SuperAdmin');

        $r = $this->withHeader('Authorization', 'Bearer '.$tokenAdmin)
            ->getJson('/api/v1/usuarios/'.$usuario->id.'/entidades');

        $r->assertOk();

        $ids = collect($r->json('data'))->pluck('id');

        $this->assertTrue($ids->contains($entidad->id), 'La entidad vinculada tiene que aparecer.');
        $this->assertFalse($ids->contains($otra->id), 'Las que no estan vinculadas, no.');
    }

    #[Test]
    public function la_responsable_de_una_app_ve_los_clientes_de_esa_app(): void
    {
        (new RoleSeeder)->run();
        (new PermisoSeeder)->run();

        [$usuario, $token] = $this->usuario('Psicólogo líder');

        $appId = DB::table('apps')->insertGetId([
            'slug' => 'vesta',
            'nombre' => 'Vesta (Asistencia BRP)',
            'tipo' => 'internal',
            'auth_type' => 'sanctum',
            'activo' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $conVesta = $this->entidad('AVAL VALOR COMPARTIDO S.A.S.', 'avalvc.com.co');
        $otra = $this->entidad('OTRA EMPRESA S.A.S.', 'otra.com.co');

        DB::table('app_entidad')->insert([
            'app_id' => $appId,
            'entidad_id' => $conVesta->id,
            'estado' => 'Activo',
            'fecha_contrato' => now()->toDateString(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $r = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/entidad?per_page=50');

        $r->assertOk();

        $ids = collect($r->json('data.data'))->pluck('id');

        $this->assertTrue($ids->contains($conVesta->id), 'El cliente de la app tiene que aparecer.');
        $this->assertFalse($ids->contains($otra->id), 'Y solo el: no el directorio entero.');

        // Y lo mismo con sus oportunidades: el alcance no es solo del
        // listado de empresas, o la responsable veria el pipeline entero.
        $oportunidades = [];

        foreach ([$conVesta, $otra] as $entidad) {
            $oportunidades[$entidad->id] = DB::table('oportunidad')->insertGetId([
                'codigo' => 'OP-'.uniqid(),
                'entidad_id' => $entidad->id,
                'fecha' => now()->toDateString(),
                'estado' => 'Activa',
                'is_latest' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $r2 = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/oportunidades?per_page=50');

        $r2->assertOk();

        $ops = collect($r2->json('data.data') ?? $r2->json('data'))->pluck('id');

        $this->assertTrue($ops->contains($oportunidades[$conVesta->id]), 'La oportunidad del cliente de la app tiene que aparecer.');
        $this->assertFalse($ops->contains($oportunidades[$otra->id]), 'La de la otra empresa, no.');
    }

    #[Test]
    public function el_rol_de_la_psicologa_lider_existe_y_solo_puede_consultar(): void
    {
        (new RoleSeeder)->run();
        (new PermisoSeeder)->run();

        $rol = Rol::where('nombre', 'Psicólogo líder')->first();

        $this->assertNotNull($rol, 'El rol tiene que existir para poder elegirlo en el front.');

        $vistas = DB::table('permisos')->where('rol_id', $rol->id)->pluck('vista')->all();

        $this->assertContains('entidad.index', $vistas);
        $this->assertContains('entidad.show', $vistas);

        foreach ($vistas as $vista) {
            $this->assertDoesNotMatchRegularExpression(
                '/\.(store|update|destroy|acciones|assign|remove|aprobar|rechazar|probar|activar|desactivar|ganar|clonar|version|bulk-move|toggle-status|renew|byEntidad)$/',
                $vista,
                "La psicologa consulta: la vista {$vista} escribe."
            );
        }
    }

    #[Test]
    public function la_psicologa_lider_se_puede_vincular_a_una_entidad(): void
    {
        (new RoleSeeder)->run();
        (new PermisoSeeder)->run();

        [$admin, $tokenAdmin] = $this->usuario('SuperAdmin');

        [$psicologa] = $this->usuario('Psicólogo líder');
        $entidad = $this->entidad('AVAL VALOR COMPARTIDO S.A.S.', 'avalvc.com.co');

        // El endpoint de ASIGNAR usuarios a una entidad tiene su propia
        // lista de roles: sin la psicologa en ella, la vinculacion
        // respondia 403 y el vinculo no existia nunca.
        $r = $this->withHeader('Authorization', 'Bearer '.$tokenAdmin)
            ->postJson('/api/v1/entidad-usuario', [
                'usuario_id' => $psicologa->id,
                'entidad_id' => $entidad->id,
            ]);

        $r->assertOk();
        $r->assertJsonPath('success', true);

        $this->assertDatabaseHas('entidad_usuario', [
            'usuario_id' => $psicologa->id,
            'entidad_id' => $entidad->id,
        ]);
    }

    #[Test]
    public function crear_un_usuario_le_asigna_las_entidades_en_el_mismo_acto(): void
    {
        (new RoleSeeder)->run();
        (new PermisoSeeder)->run();

        [$admin, $tokenAdmin] = $this->usuario('SuperAdmin');

        $entidad = $this->entidad('AVAL VALOR COMPARTIDO S.A.S.', 'avalvc.com.co');

        // El formulario manda las entidades CON el usuario. Antes se
        // creaba el usuario y despues se vinculaban en otro viaje: si
        // ese paso fallaba, el usuario quedaba sin entidades.
        $r = $this->withHeader('Authorization', 'Bearer '.$tokenAdmin)
            ->postJson('/api/v1/usuarios', [
                'nombre' => 'Eliana Riveros',
                'email' => 'eliana@tecnoinnsoft.dev',
                'password' => 'secreto-de-prueba',
                'rol_id' => Rol::where('nombre', 'Psicólogo líder')->value('id'),
                'estado' => 'Activo',
                'entidad_ids' => [$entidad->id],
            ]);

        $r->assertStatus(201);

        $usuarioId = $r->json('data.id');

        $this->assertNotNull($usuarioId);
        $this->assertDatabaseHas('entidad_usuario', [
            'usuario_id' => $usuarioId,
            'entidad_id' => $entidad->id,
        ]);
    }

    #[Test]
    public function actualizar_un_usuario_sincroniza_sus_entidades(): void
    {
        (new RoleSeeder)->run();
        (new PermisoSeeder)->run();

        [$admin, $tokenAdmin] = $this->usuario('SuperAdmin');

        $una = $this->entidad('AVAL VALOR COMPARTIDO S.A.S.', 'avalvc.com.co');
        $otra = $this->entidad('OTRA EMPRESA S.A.S.', 'otra.com.co');

        $r = $this->withHeader('Authorization', 'Bearer '.$tokenAdmin)
            ->postJson('/api/v1/usuarios', [
                'nombre' => 'Eliana Riveros',
                'email' => 'eliana@tecnoinnsoft.dev',
                'password' => 'secreto-de-prueba',
                'rol_id' => Rol::where('nombre', 'Psicólogo líder')->value('id'),
                'estado' => 'Activo',
                'entidad_ids' => [$una->id],
            ]);

        $usuarioId = $r->json('data.id');

        // Ahora se cambia: la de antes sale, la nueva entra.
        $r2 = $this->withHeader('Authorization', 'Bearer '.$tokenAdmin)
            ->putJson('/api/v1/usuarios/'.$usuarioId, [
                'nombre' => 'Eliana Riveros',
                'email' => 'eliana@tecnoinnsoft.dev',
                'rol_id' => Rol::where('nombre', 'Psicólogo líder')->value('id'),
                'estado' => 'Activo',
                'entidad_ids' => [$otra->id],
            ]);

        $r2->assertOk();

        $this->assertDatabaseMissing('entidad_usuario', [
            'usuario_id' => $usuarioId,
            'entidad_id' => $una->id,
        ]);
        $this->assertDatabaseHas('entidad_usuario', [
            'usuario_id' => $usuarioId,
            'entidad_id' => $otra->id,
        ]);
    }

    #[Test]
    public function la_responsable_de_una_app_llega_a_la_app_con_todos_sus_clientes(): void
    {
        (new RoleSeeder)->run();
        (new PermisoSeeder)->run();

        [$usuario, $token] = $this->usuario('Psicólogo líder');

        $appId = DB::table('apps')->insertGetId([
            'slug' => 'vesta',
            'nombre' => 'Vesta (Asistencia BRP)',
            'tipo' => 'internal',
            'auth_type' => 'sanctum',
            'activo' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $conVesta = $this->entidad('AVAL VALOR COMPARTIDO S.A.S.', 'avalvc.com.co');
        $otra = $this->entidad('OTRA EMPRESA S.A.S.', 'otra.com.co');

        DB::table('app_entidad')->insert([
            'app_id' => $appId,
            'entidad_id' => $conVesta->id,
            'estado' => 'Activo',
            'fecha_contrato' => now()->toDateString(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // La app pide los NITs de sus clientes por este endpoint (lo hace
        // Mercury, el SSO). Con la lista vacia, la app contestaba "no tiene
        // nada evaluado": el psychologist no esta vinculado a ninguna
        // entidad, y su alcance es el de la app, no el de sus vinculos.
        $r = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/me/apps/vesta/permisos');

        $r->assertOk();

        $ids = collect($r->json('data.permisos'))->pluck('entidad_id');

        $this->assertTrue($ids->contains($conVesta->id), 'El cliente de la app tiene que estar en los permisos.');
        $this->assertFalse($ids->contains($otra->id), 'Y solo los clientes de la app.');

        // Y la app tiene que aparecer en su lista de apps (si no, el SSO
        // le niega el acceso a todas).
        $apps = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/me/apps');

        $apps->assertOk();

        $slugs = collect($apps->json('data.apps'))->pluck('slug');

        $this->assertTrue($slugs->contains('vesta'), 'La app del rol tiene que aparecer en sus apps.');
    }

    #[Test]
    public function el_psicologo_ve_solo_los_clientes_que_le_asignaron(): void
    {
        (new RoleSeeder)->run();
        (new PermisoSeeder)->run();

        [$usuario, $token] = $this->usuario('Psicólogo');

        $appId = DB::table('apps')->insertGetId([
            'slug' => 'vesta',
            'nombre' => 'Vesta (Asistencia BRP)',
            'tipo' => 'internal',
            'auth_type' => 'sanctum',
            'activo' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $suyo = $this->entidad('AVAL VALOR COMPARTIDO S.A.S.', 'avalvc.com.co');
        $otro = $this->entidad('OTRA EMPRESA S.A.S.', 'otra.com.co');

        // Las DOS tienen Vesta, pero solo una le fue asignada: el
        // psicologo que no es el lider atiende a los clientes que le
        // dieron, no a todos los de la app.
        DB::table('app_entidad')->insert([
            [
                'app_id' => $appId,
                'entidad_id' => $suyo->id,
                'estado' => 'Activo',
                'fecha_contrato' => now()->toDateString(),
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'app_id' => $appId,
                'entidad_id' => $otro->id,
                'estado' => 'Activo',
                'fecha_contrato' => now()->toDateString(),
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        DB::table('entidad_usuario')->insert([
            'usuario_id' => $usuario->id,
            'entidad_id' => $suyo->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // En el CRM ve su cliente y nada mas.
        $r = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/entidad?per_page=50');

        $r->assertOk();

        $ids = collect($r->json('data.data'))->pluck('id');

        $this->assertTrue($ids->contains($suyo->id), 'El cliente asignado tiene que aparecer.');
        $this->assertFalse($ids->contains($otro->id), 'El otro cliente de la app, no: no le fue asignado.');

        // Y en la app (Vesta) los NITs son los de SU cliente, no los de
        // todos: el registro de asistentes se filtra por esa lista.
        $r2 = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/me/apps/vesta/permisos');

        $r2->assertOk();

        $permisos = collect($r2->json('data.permisos'))->pluck('entidad_id');

        $this->assertTrue($permisos->contains($suyo->id));
        $this->assertFalse($permisos->contains($otro->id), 'Los NITs de la app son solo los de su cliente.');
    }

    #[Test]
    public function el_psicologo_se_puede_vincular_a_un_cliente(): void
    {
        (new RoleSeeder)->run();
        (new PermisoSeeder)->run();

        [$admin, $tokenAdmin] = $this->usuario('SuperAdmin');

        [$psicologo] = $this->usuario('Psicólogo');
        $entidad = $this->entidad('AVAL VALOR COMPARTIDO S.A.S.', 'avalvc.com.co');

        $r = $this->withHeader('Authorization', 'Bearer '.$tokenAdmin)
            ->postJson('/api/v1/entidad-usuario', [
                'usuario_id' => $psicologo->id,
                'entidad_id' => $entidad->id,
            ]);

        $r->assertOk();

        $this->assertDatabaseHas('entidad_usuario', [
            'usuario_id' => $psicologo->id,
            'entidad_id' => $entidad->id,
        ]);
    }

    /**
     * @return array{0: Usuario, 1: string}
     */
    private function usuario(string $rolNombre): array
    {
        $rol = Rol::firstOrCreate(['nombre' => $rolNombre], ['estado' => 'Activo']);

        if ($rolNombre === 'SuperAdmin') {
            DB::table('permisos')->insert([
                'rol_id' => $rol->id,
                'vista' => '*',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $usuario = Usuario::create([
            'nombre' => 'Admin de prueba',
            'email' => 'admin-'.uniqid().'@tecnoinnsoft.dev',
            'password_hash' => bcrypt('secreto-de-prueba'),
            'rol_id' => $rol->id,
            'estado' => 'Activo',
        ]);

        return [$usuario, $usuario->createToken('test-token')->plainTextToken];
    }

    /**
     * @return array{0: Usuario, 1: string}
     */
    private function cliente(string $email): array
    {
        $rol = Rol::where('nombre', 'Cliente')->first();

        $usuario = Usuario::create([
            'nombre' => 'Cliente de prueba',
            'email' => $email,
            'password_hash' => bcrypt('secreto-de-prueba'),
            'rol_id' => $rol->id,
            'estado' => 'Activo',
        ]);

        return [$usuario, $usuario->createToken('test-token')->plainTextToken];
    }

    private function entidad(string $nombre, string $dominio): Entidad
    {
        return Entidad::create([
            'tipo_persona' => 'Juridica',
            'nombre' => $nombre,
            'dominio' => $dominio,
            'estado' => 'Cliente',
        ]);
    }
}
