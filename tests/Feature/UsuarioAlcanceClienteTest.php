<?php

namespace Tests\Feature;

use App\Models\Rol;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * El alcance de un usuario CLIENTE.
 *
 * Un cliente alcanza las apps de SU ENTIDAD: su entidad las contrató.
 * El equipo (staff) recibe sus apps una por una en el menu de roles por
 * app, y sin rol por app no ve ninguna.
 *
 * Por eso a un cliente NO se le puede asignar el rol de una app que su
 * entidad no tiene: seria darle acceso a algo que no le corresponde (y
 * que su entidad no contrato).
 */
class UsuarioAlcanceClienteTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    /**
     * An administrator (the endpoints of users are for admins).
     */
    private function admin(): string
    {
        $rol = Rol::firstOrCreate(['nombre' => 'Admin'], ['estado' => 'Activo']);

        \App\Models\Permiso::firstOrCreate(['rol_id' => $rol->id, 'vista' => '*']);

        $usuario = Usuario::create([
            'nombre' => 'Admin de prueba',
            'email' => 'admin@tecnoinnsoft.dev',
            'password_hash' => bcrypt('correct-horse-battery-staple'),
            'rol_id' => $rol->id,
            'estado' => 'Activo',
        ]);

        return $usuario->createToken('test-token')->plainTextToken;
    }

    private function app(string $slug): int
    {
        return (int) DB::table('apps')->insertGetId([
            'slug' => $slug,
            'nombre' => ucfirst($slug),
            'tipo' => 'internal',
            'auth_type' => 'sanctum',
            'activo' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function entidad(string $nombre): int
    {
        return (int) DB::table('entidad')->insertGetId([
            'tipo_persona' => 'Juridica',
            'nombre' => $nombre,
            'estado' => 'Cliente',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * A client of an entity, with the app its entity contracted.
     *
     * @return array{usuario_id:int, app_de_la_entidad:int, app_ajena:int}
     */
    private function clienteConSuApp(): array
    {
        $rolCliente = Rol::create(['nombre' => 'Cliente', 'estado' => 'Activo']);
        $rolNormal = Rol::create(['nombre' => 'Comercial', 'estado' => 'Activo']);

        $usuario = Usuario::create([
            'nombre' => 'Cliente de prueba',
            'email' => 'cliente@tecnoinnsoft.dev',
            'password_hash' => bcrypt('correct-horse-battery-staple'),
            'rol_id' => $rolCliente->id,
            'estado' => 'Activo',
        ]);

        $entidad = $this->entidad('AVAL VALOR COMPARTIDO S.A.S.');
        $appDeLaEntidad = $this->app('vesta');
        $appAjena = $this->app('sailus');

        DB::table('entidad_usuario')->insert([
            'usuario_id' => $usuario->id,
            'entidad_id' => $entidad,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('app_entidad')->insert([
            'app_id' => $appDeLaEntidad,
            'entidad_id' => $entidad,
            'estado' => 'Activo',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [
            'usuario_id' => (int) $usuario->id,
            'app_de_la_entidad' => $appDeLaEntidad,
            'app_ajena' => $appAjena,
            'rol_normal' => (int) $rolNormal->id,
        ];
    }

    #[Test]
    public function un_cliente_no_puede_recibir_el_rol_de_una_app_que_su_entidad_no_tiene(): void
    {
        $datos = $this->clienteConSuApp();

        $respuesta = $this->withHeader('Authorization', 'Bearer '.$this->admin())
            ->postJson("/api/v1/usuarios/{$datos['usuario_id']}/apps/{$datos['app_ajena']}/rol", [
                'rol_id' => $datos['rol_normal'],
            ]);

        $respuesta->assertStatus(422);

        $this->assertSame(0, DB::table('usuario_app_rol')
            ->where('usuario_id', $datos['usuario_id'])
            ->where('app_id', $datos['app_ajena'])
            ->count(), 'La asignacion rechazada no deja fila.');
    }

    #[Test]
    public function un_cliente_si_puede_recibir_el_rol_de_una_app_de_su_entidad(): void
    {
        $datos = $this->clienteConSuApp();

        $respuesta = $this->withHeader('Authorization', 'Bearer '.$this->admin())
            ->postJson("/api/v1/usuarios/{$datos['usuario_id']}/apps/{$datos['app_de_la_entidad']}/rol", [
                'rol_id' => $datos['rol_normal'],
            ]);

        $respuesta->assertStatus(200);

        $this->assertDatabaseHas('usuario_app_rol', [
            'usuario_id' => $datos['usuario_id'],
            'app_id' => $datos['app_de_la_entidad'],
            'rol_id' => $datos['rol_normal'],
        ]);
    }

    #[Test]
    public function el_equipo_puede_recibir_el_rol_de_cualquier_app(): void
    {
        $rolComercial = Rol::create(['nombre' => 'Comercial', 'estado' => 'Activo']);

        $usuario = Usuario::create([
            'nombre' => 'Comercial de prueba',
            'email' => 'comercial@tecnoinnsoft.dev',
            'password_hash' => bcrypt('correct-horse-battery-staple'),
            'rol_id' => $rolComercial->id,
            'estado' => 'Activo',
        ]);

        $appAjena = $this->app('sailus');

        $respuesta = $this->withHeader('Authorization', 'Bearer '.$this->admin())
            ->postJson("/api/v1/usuarios/{$usuario->id}/apps/{$appAjena}/rol", [
                'rol_id' => $rolComercial->id,
            ]);

        $respuesta->assertStatus(200);

        $this->assertDatabaseHas('usuario_app_rol', [
            'usuario_id' => $usuario->id,
            'app_id' => $appAjena,
            'rol_id' => $rolComercial->id,
        ]);
    }

    #[Test]
    public function sin_acceso_se_le_puede_asignar_a_un_cliente_en_cualquier_app(): void
    {
        // "Sin acceso" NUNCA da acceso: solo quita una app. Por eso no
        // tiene la restriccion del cliente (quitarle algo que no tiene no
        // abre nada).
        $datos = $this->clienteConSuApp();

        $rolBloqueo = Rol::create(['nombre' => 'Sin acceso', 'estado' => 'Activo', 'es_bloqueo' => true]);

        $respuesta = $this->withHeader('Authorization', 'Bearer '.$this->admin())
            ->postJson("/api/v1/usuarios/{$datos['usuario_id']}/apps/{$datos['app_ajena']}/rol", [
                'rol_id' => $rolBloqueo->id,
            ]);

        $respuesta->assertStatus(200);

        $this->assertDatabaseHas('usuario_app_rol', [
            'usuario_id' => $datos['usuario_id'],
            'app_id' => $datos['app_ajena'],
            'rol_id' => $rolBloqueo->id,
        ]);
    }

    #[Test]
    public function un_cliente_solo_ve_las_apps_de_su_entidad_aunque_tenga_un_rol_ajeno(): void
    {
        // Aunque el dato sucio exista (una fila de rol por app que el
        // menu no permitio), la lista de apps de un cliente es la de su
        // entidad: el menu de roles por app no le abre nada.
        $datos = $this->clienteConSuApp();

        DB::table('usuario_app_rol')->insert([
            'usuario_id' => $datos['usuario_id'],
            'app_id' => $datos['app_ajena'],
            'rol_id' => $datos['rol_normal'],
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $bundle = app(\App\Application\UseCases\Me\GetMyIdentityUseCase::class)
            ->execute($datos['usuario_id']);

        $slugs = array_column($bundle['apps'], 'slug');

        $this->assertSame(['vesta'], $slugs, 'El cliente solo ve las apps de su entidad.');
    }
}
