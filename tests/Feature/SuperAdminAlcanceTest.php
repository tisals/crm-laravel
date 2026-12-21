<?php

namespace Tests\Feature;

use App\Application\UseCases\Admin\ListUsersForSnapshotUseCase;
use App\Application\UseCases\Me\GetMyIdentityUseCase;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * El alcance del SUPER ADMIN: todos los tenants de la casa y todas las apps
 * del catalogo, aunque el admin NO tenga filas en `entidad_usuario`.
 *
 * El bundle de identidad es lo que lee Mercury: su claim `tenants` y la
 * pertenencia `app_slug in tenants[].apps` (el gate del SSO). Un admin sin
 * vinculos se quedaba sin tenants: el gate le negaba TODAS las apps
 * (401 APP_NOT_IN_USER_TENANTS), no podia seleccionar tenant y el panel del
 * hub no le mostraba ninguna app.
 *
 * El admin con vinculos (admin@tecnoinnsoft.dev) tapaba el bug: sus dos
 * filas en `entidad_usuario` le daban los tenants de todas formas. Por eso
 * las pruebas usan un admin SIN vinculos.
 */
class SuperAdminAlcanceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        Cache::flush();
    }

    // ── Fixtures ───────────────────────────────────────────────────────────

    private function idDelRol(string $nombre): int
    {
        $id = DB::table('roles')->where('nombre', $nombre)->value('id');

        $this->assertNotNull($id, "El rol {$nombre} debe existir");

        return (int) $id;
    }

    /**
     * Los tenants de la casa: las entidades con al menos una app activa.
     * Es la definicion que usa el resto del sistema (FiltroTenantService).
     *
     * @return array<int, int>
     */
    private function tenantsDeLaCasa(): array
    {
        return DB::table('entidad')
            ->join('app_entidad', 'app_entidad.entidad_id', '=', 'entidad.id')
            ->where('app_entidad.estado', 'Activo')
            ->whereNull('entidad.deleted_at')
            ->distinct()
            ->orderBy('entidad.id')
            ->pluck('entidad.id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Un usuario con el rol dado y SIN filas en `entidad_usuario`.
     */
    private function usuarioSinVinculos(string $email, int $rolId): int
    {
        return (int) DB::table('usuarios')->insertGetId([
            'nombre' => 'Super Admin Sin Vinculos',
            'email' => $email,
            'password_hash' => bcrypt('secreto-de-prueba'),
            'rol_id' => $rolId,
            'estado' => 'Activo',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function vincular(int $usuarioId, int $entidadId): void
    {
        DB::table('entidad_usuario')->insert([
            'usuario_id' => $usuarioId,
            'entidad_id' => $entidadId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Una app del catalogo, contratada por un solo tenant.
     */
    private function appDeUnSoloTenant(string $slug, int $entidadId): void
    {
        $appId = (int) DB::table('apps')->insertGetId([
            'slug' => $slug,
            'nombre' => ucfirst($slug),
            'tipo' => 'internal',
            'auth_type' => 'sanctum',
            'activo' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('app_entidad')->insert([
            'app_id' => $appId,
            'entidad_id' => $entidadId,
            'estado' => 'Activo',
            'fecha_contrato' => now()->toDateString(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * El rol de la persona EN UNA APP (la relacion N:M `usuario_app_rol`).
     *
     * Es lo que decide que apps alcanza un usuario del equipo: su entidad
     * le da los TENANTS, el menu de roles por app le da las APPS.
     */
    private function rolEnApp(int $usuarioId, string $slug, int $rolId): void
    {
        $appId = DB::table('apps')->where('slug', $slug)->value('id');

        $this->assertNotNull($appId, "La app {$slug} debe existir");

        DB::table('usuario_app_rol')->insert([
            'usuario_id' => $usuarioId,
            'app_id' => (int) $appId,
            'rol_id' => $rolId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * A Sanctum token for a user created by fixture.
     */
    private function tokenDe(int $usuarioId): string
    {
        return \App\Models\Usuario::findOrFail($usuarioId)
            ->createToken('test-token')
            ->plainTextToken;
    }

    private function bundle(int $usuarioId): array
    {
        $payload = app(GetMyIdentityUseCase::class)->execute($usuarioId);

        $this->assertNotNull($payload, 'El bundle de identidad no puede ser null');

        return $payload;
    }

    // ── El alcance del super admin ────────────────────────────────────────

    #[Test]
    public function el_super_admin_sin_vinculos_ve_todos_los_tenants_de_la_casa(): void
    {
        $adminId = $this->usuarioSinVinculos(
            'super.sin.vinculos@tecnoinnsoft.dev',
            $this->idDelRol('SuperAdmin')
        );

        $payload = $this->bundle($adminId);

        $esperados = $this->tenantsDeLaCasa();
        $this->assertNotEmpty($esperados, 'La casa debe tener tenants con apps');

        $obtenidos = array_map(fn ($t) => (int) $t['id'], $payload['tenants']);
        sort($obtenidos);
        $esperadosOrdenados = $esperados;
        sort($esperadosOrdenados);

        $this->assertSame(
            $esperadosOrdenados,
            $obtenidos,
            'El super admin ve TODOS los tenants de la casa, aunque no tenga vinculos'
        );
    }

    #[Test]
    public function cada_tenant_del_super_admin_trae_las_apps_de_ese_tenant(): void
    {
        $adminId = $this->usuarioSinVinculos(
            'super.apps.tenant@tecnoinnsoft.dev',
            $this->idDelRol('SuperAdmin')
        );

        $payload = $this->bundle($adminId);

        foreach ($payload['tenants'] as $tenant) {
            $esperados = DB::table('app_entidad as ae')
                ->join('apps as a', 'a.id', '=', 'ae.app_id')
                ->where('ae.entidad_id', $tenant['id'])
                ->where('ae.estado', 'Activo')
                ->whereNull('a.deleted_at')
                ->orderBy('a.slug')
                ->pluck('a.slug')
                ->all();

            $this->assertSame(
                $esperados,
                $tenant['apps'],
                "El tenant {$tenant['id']} debe traer las apps que tiene contratadas"
            );
        }
    }

    #[Test]
    public function el_super_admin_sin_vinculos_ve_todas_las_apps_del_catalogo(): void
    {
        $adminId = $this->usuarioSinVinculos(
            'super.apps.catalogo@tecnoinnsoft.dev',
            $this->idDelRol('SuperAdmin')
        );

        $payload = $this->bundle($adminId);

        $catalogo = DB::table('apps')->whereNull('deleted_at')->orderBy('slug')->pluck('slug')->all();
        $obtenidos = array_column($payload['apps'], 'slug');
        sort($obtenidos);

        $this->assertSame(
            $catalogo,
            $obtenidos,
            'El super admin ve TODAS las apps del catalogo'
        );
    }

    #[Test]
    public function el_gate_del_sso_deja_lanzar_cualquier_app_al_super_admin(): void
    {
        $adminId = $this->usuarioSinVinculos(
            'super.sso.gate@tecnoinnsoft.dev',
            $this->idDelRol('SuperAdmin')
        );

        $payload = $this->bundle($adminId);

        // El gate de Mercury: `app_slug in ⋃ tenants[].apps`.
        $appsDeLosTenants = [];
        foreach ($payload['tenants'] as $tenant) {
            $appsDeLosTenants = array_merge($appsDeLosTenants, $tenant['apps']);
        }

        foreach (array_column($payload['apps'], 'slug') as $slug) {
            $this->assertContains(
                $slug,
                $appsDeLosTenants,
                "El gate del SSO debe dejar lanzar {$slug}: esta en los tenants del admin"
            );
        }
    }

    // ── El alcance de los demas no se amplía ──────────────────────────────

    #[Test]
    public function un_usuario_normal_solo_ve_sus_tenants_y_sus_apps(): void
    {
        $tenants = $this->tenantsDeLaCasa();
        $this->assertGreaterThanOrEqual(2, count($tenants), 'La casa debe tener al menos dos tenants');

        $usuarioId = (int) DB::table('usuarios')->insertGetId([
            'nombre' => 'Comercial Con Un Tenant',
            'email' => 'comercial.un.tenant@tecnoinnsoft.dev',
            'password_hash' => bcrypt('secreto-de-prueba'),
            'rol_id' => $this->idDelRol('Comercial'),
            'estado' => 'Activo',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->vincular($usuarioId, $tenants[0]);
        $this->appDeUnSoloTenant('pestana-solo-suya', $tenants[0]);
        $this->appDeUnSoloTenant('pestana-de-otro-tenant', $tenants[1]);

        // Su entidad le da el TENANT; las APPS le llegan por el menu de
        // roles por app: un comercial del equipo no hereda todas las apps
        // de la entidad a la que esta vinculado.
        $this->rolEnApp($usuarioId, 'pestana-solo-suya', $this->idDelRol('Comercial'));

        $payload = $this->bundle($usuarioId);

        $this->assertSame(
            [$tenants[0]],
            array_map(fn ($t) => (int) $t['id'], $payload['tenants']),
            'Un usuario normal ve SOLO los tenants a los que esta vinculado'
        );

        $slugs = array_column($payload['apps'], 'slug');
        $this->assertContains('pestana-solo-suya', $slugs, 'Ve la app de su tenant');
        $this->assertNotContains(
            'pestana-de-otro-tenant',
            $slugs,
            'NO ve la app de un tenant que no es suyo'
        );
    }

    #[Test]
    public function sin_rol_por_app_el_usuario_del_equipo_no_alcanza_ninguna_app(): void
    {
        // El modelo del equipo: la entidad le da el TENANT, pero las apps
        // se dan una por una en el menu de roles por app. Sin asignacion,
        // no alcanza ninguna app, ni siquiera las de su propia entidad.
        $tenants = $this->tenantsDeLaCasa();

        $usuarioId = (int) DB::table('usuarios')->insertGetId([
            'nombre' => 'Comercial Sin Apps',
            'email' => 'comercial.sin.apps@tecnoinnsoft.dev',
            'password_hash' => bcrypt('secreto-de-prueba'),
            'rol_id' => $this->idDelRol('Comercial'),
            'estado' => 'Activo',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->vincular($usuarioId, $tenants[0]);
        $this->appDeUnSoloTenant('pestana-sin-rol', $tenants[0]);

        $payload = $this->bundle($usuarioId);

        $this->assertSame(
            [],
            array_column($payload['apps'], 'slug'),
            'Sin rol por app no alcanza ninguna app'
        );
        $this->assertSame(
            [],
            array_column($payload['tenants'], 'apps'),
            'Y el tenant no le publica las apps que no alcanza'
        );
    }

    // ── Los endpoints de autoservicio ──────────────────────────────────────

    #[Test]
    public function el_super_admin_sin_vinculos_ve_todas_las_apps_en_me_apps(): void
    {
        $adminId = $this->usuarioSinVinculos(
            'super.me.apps@tecnoinnsoft.dev',
            $this->rolId('SuperAdmin')
        );

        $token = $this->tokenDe($adminId);

        $respuesta = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/me/apps');

        $respuesta->assertStatus(200)->assertJsonPath('success', true);

        $catalogo = DB::table('apps')->whereNull('deleted_at')->orderBy('slug')->pluck('slug')->all();
        $obtenidos = collect($respuesta->json('data.apps'))->pluck('slug')->sort()->values()->toArray();
        $catalogoOrdenado = collect($catalogo)->sort()->values()->toArray();

        $this->assertSame(
            $catalogoOrdenado,
            $obtenidos,
            'El super admin ve TODAS las apps del catalogo en /me/apps'
        );
    }

    #[Test]
    public function el_super_admin_alcanza_cualquier_app_en_me_apps_permisos(): void
    {
        $adminId = $this->usuarioSinVinculos(
            'super.me.permisos@tecnoinnsoft.dev',
            $this->rolId('SuperAdmin')
        );

        $slug = DB::table('apps')->whereNull('deleted_at')->orderBy('slug')->value('slug');

        $respuesta = $this->withHeader('Authorization', 'Bearer '.$this->tokenDe($adminId))
            ->getJson("/api/v1/me/apps/{$slug}/permisos");

        $respuesta->assertStatus(200)->assertJsonPath('success', true);

        $contratadas = DB::table('app_entidad as ae')
            ->join('entidad', 'entidad.id', '=', 'ae.entidad_id')
            ->where('ae.app_id', DB::table('apps')->where('slug', $slug)->value('id'))
            ->where('ae.estado', 'Activo')
            ->whereNull('entidad.deleted_at')
            ->pluck('entidad.id')
            ->map(fn ($id) => (int) $id)
            ->sort()
            ->values()
            ->all();

        $obtenidas = collect($respuesta->json('data.permisos'))->pluck('entidad_id')
            ->map(fn ($id) => (int) $id)
            ->sort()
            ->values()
            ->all();

        $this->assertSame(
            $contratadas,
            $obtenidas,
            'El super admin alcanza TODAS las entidades que tienen la app contratada'
        );
    }

    // ── Los permisos base son los del ROL ─────────────────────────────────

    #[Test]
    public function el_preview_de_un_super_admin_muestra_todas_las_apps(): void
    {
        $adminId = $this->usuarioSinVinculos(
            'super.preview@tecnoinnsoft.dev',
            $this->rolId('SuperAdmin')
        );

        $bundle = app(\App\Application\UseCases\Usuario\GetUserIdentityUseCase::class)
            ->execute($adminId);

        $this->assertNotNull($bundle, 'El preview debe devolver el bundle');

        $catalogo = DB::table('apps')->whereNull('deleted_at')->orderBy('slug')->pluck('slug')->all();
        $obtenidos = array_column($bundle['apps'], 'slug');
        sort($obtenidos);

        $this->assertSame(
            $catalogo,
            $obtenidos,
            'El preview de un super admin muestra TODAS las apps del catalogo'
        );
    }
    #[Test]
    public function los_permisos_base_del_snapshot_son_los_del_rol_del_usuario(): void
    {
        $adminId = $this->usuarioSinVinculos(
            'super.permisos.rol@tecnoinnsoft.dev',
            $this->idDelRol('SuperAdmin')
        );

        $bundles = app(ListUsersForSnapshotUseCase::class)->execute();
        $bundle = collect($bundles)->firstWhere('id', $adminId);

        $this->assertNotNull($bundle, 'El snapshot debe traer el bundle del admin');

        $this->assertContains(
            '*',
            $bundle['permissions'],
            'Los permisos base del snapshot son los del ROL del usuario (SuperAdmin = *)'
        );
    }
}
