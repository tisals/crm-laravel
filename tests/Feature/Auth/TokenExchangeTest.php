<?php

namespace Tests\Feature\API\Auth;

use App\Models\Entidad;
use App\Models\Rol;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class TokenExchangeTest extends TestCase
{
    use RefreshDatabase;

    /**
     * The answer of the login carries the apps and the tenants of the
     * user: that is what Mercury reads (its JWT has the `tenants` claim
     * and its membership check reads `tenants[].apps`, the SLUGS).
     */
    #[Test]
    public function la_respuesta_del_login_trae_las_apps_y_los_tenants_del_usuario(): void
    {
        $rol = Rol::create(['nombre' => 'Comercial', 'estado' => 'Activo']);
        $usuario = Usuario::create([
            'nombre' => 'Comercial de prueba',
            'email' => 'comercial@tecnoinnsoft.dev',
            'password_hash' => bcrypt('correct-horse-battery-staple'),
            'rol_id' => $rol->id,
            'estado' => 'Activo',
        ]);

        // The tenant: the entity that has the apps marked.
        $tenant = Entidad::create([
            'tipo_persona' => 'Juridica',
            'nombre' => 'Tecnoinnsoft SAS BIC',
            'dominio' => 'tecnoinnsoft.com',
            'estado' => 'Propia',
        ]);

        $appId = (int) DB::table('apps')->insertGetId([
            'slug' => 'minerva',
            'nombre' => 'Minerva CRM',
            'tipo' => 'internal',
            'auth_type' => 'sanctum',
            'activo' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('app_entidad')->insert([
            'app_id' => $appId,
            'entidad_id' => $tenant->id,
            'estado' => 'Activo',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('entidad_usuario')->insert([
            'usuario_id' => $usuario->id,
            'entidad_id' => $tenant->id,
        ]);

        // El modelo del equipo: la entidad le da el TENANT, pero las APPS
        // le llegan por el menu de roles por app. Sin esa fila no alcanza
        // ninguna app (ni siquiera las de su entidad).
        DB::table('usuario_app_rol')->insert([
            'usuario_id' => $usuario->id,
            'app_id' => $appId,
            'rol_id' => $rol->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->postJson('/api/v1/auth/token-exchange', [
            'email' => 'comercial@tecnoinnsoft.dev',
            'password' => 'correct-horse-battery-staple',
        ]);

        $response->assertStatus(200)
            ->assertJsonStructure([
                'data' => [
                    'apps',
                    'tenants' => [['id', 'nombre', 'dominio', 'linea', 'apps']],
                    'entidades',
                ],
            ]);

        $tenants = $response->json('data.tenants');

        $this->assertCount(1, $tenants, 'El usuario trabaja un tenant.');
        $this->assertSame($tenant->id, $tenants[0]['id']);
        $this->assertSame('Tecnoinnsoft', $tenants[0]['linea']);
        $this->assertSame(['minerva'], $tenants[0]['apps'], 'El tenant lleva las apps (los slugs): la membresia del SSO los lee.');

        $slugs = array_column($response->json('data.apps'), 'slug');

        $this->assertContains('minerva', $slugs, 'El usuario alcanza la app de su tenant.');
    }

    #[Test]
    public function it_exchanges_credentials_for_token(): void
    {
        $rol = Rol::create(['nombre' => 'Admin', 'estado' => 'Activo']);
        Usuario::create([
            'nombre' => 'Mercurio Test',
            'email' => 'mercurio@tecnoinnsoft.dev',
            'password_hash' => bcrypt('correct-horse-battery-staple'),
            'rol_id' => $rol->id,
            'estado' => 'Activo',
        ]);

        $response = $this->postJson('/api/v1/auth/token-exchange', [
            'email' => 'mercurio@tecnoinnsoft.dev',
            'password' => 'correct-horse-battery-staple',
        ]);

        $response->assertStatus(200)
            ->assertJsonStructure([
                'success',
                'data' => [
                    'token',
                    'access_token',
                    'usuario' => ['id', 'email', 'nombres'],
                    'user' => ['id', 'email', 'nombres'],
                    'apps',
                    'entidades',
                    'expires_at',
                ],
            ])
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.usuario.email', 'mercurio@tecnoinnsoft.dev');
    }

    #[Test]
    public function it_rejects_invalid_password(): void
    {
        $rol = Rol::create(['nombre' => 'Admin', 'estado' => 'Activo']);
        Usuario::create([
            'nombre' => 'Mercurio Test',
            'email' => 'mercurio@tecnoinnsoft.dev',
            'password_hash' => bcrypt('correct-horse-battery-staple'),
            'rol_id' => $rol->id,
            'estado' => 'Activo',
        ]);

        $response = $this->postJson('/api/v1/auth/token-exchange', [
            'email' => 'mercurio@tecnoinnsoft.dev',
            'password' => 'wrong-password',
        ]);

        $response->assertStatus(401)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error', 'invalid_credentials');
    }

    #[Test]
    public function it_rejects_unknown_email(): void
    {
        $response = $this->postJson('/api/v1/auth/token-exchange', [
            'email' => 'nobody@example.com',
            'password' => 'whatever',
        ]);

        $response->assertStatus(401)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error', 'invalid_credentials');
    }

    #[Test]
    public function it_rejects_inactive_user(): void
    {
        $rol = Rol::create(['nombre' => 'Admin', 'estado' => 'Activo']);
        Usuario::create([
            'nombre' => 'Inactive',
            'email' => 'inactive@example.com',
            'password_hash' => bcrypt('correct-horse-battery-staple'),
            'rol_id' => $rol->id,
            'estado' => 'Inactivo',
        ]);

        $response = $this->postJson('/api/v1/auth/token-exchange', [
            'email' => 'inactive@example.com',
            'password' => 'correct-horse-battery-staple',
        ]);

        $response->assertStatus(401)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error', 'invalid_credentials');
    }

    #[Test]
    public function it_validates_missing_email(): void
    {
        $response = $this->postJson('/api/v1/auth/token-exchange', [
            'password' => 'whatever',
        ]);

        $response->assertStatus(422);
    }

    #[Test]
    public function it_validates_missing_password(): void
    {
        $response = $this->postJson('/api/v1/auth/token-exchange', [
            'email' => 'someone@example.com',
        ]);

        $response->assertStatus(422);
    }
}