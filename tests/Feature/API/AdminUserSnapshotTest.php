<?php

namespace Tests\Feature\API;

use App\Models\App;
use App\Models\Rol;
use App\Models\Usuario;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Smoke test for janus-apps-canonicalization D-D3 follow-up (2026-10-15):
 * GET /api/v1/admin/users/snapshot
 *
 * Verifies the admin endpoint returns the flattened user list that
 * mercurio's SnapshotRefresher consumes.
 */
class AdminUserSnapshotTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    #[Test]
    public function admin_endpoint_returns_flat_user_list_for_mercurio(): void
    {
        $admin = Usuario::where('email', 'admin@tecnoinnsoft.dev')->where('rol_id', $this->rolId())->first();
        $this->assertNotNull($admin, 'Admin user must exist after seed');

        $token = $admin->createToken('test-token')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/admin/users/snapshot');

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonStructure([
                'data' => [
                    '*' => [
                        'id', 'email', 'name', 'estado', 'rol_id',
                        'apps', 'entities', 'permissions',
                    ],
                ],
            ]);

        $users = $response->json('data');
        $this->assertIsArray($users);
        $this->assertGreaterThanOrEqual(5, count($users), 'Should return at least 5 users (admin + 4 comerciales)');

        // Find the admin in the response
        $adminRow = collect($users)->firstWhere('id', $admin->id);
        $this->assertNotNull($adminRow, 'Admin must be in the snapshot list');
        $this->assertSame('admin@tecnoinnsoft.dev', $adminRow['email']);
        // The admin is the SuperAdmin ROLE. Asserting the role NAME and not
        // its id: the roles are seeded with auto-increment ids, so the id
        // moves as soon as the suite seeds them more than once.
        $this->assertSame($this->rolId(), $adminRow['rol_id']);
        $this->assertSame(
            'SuperAdmin',
            Rol::where('id', $adminRow['rol_id'])->value('nombre')
        );
        $this->assertSame('Activo', $adminRow['estado']);

        // The admin has ONE app per app of the catalog. The count is NOT
        // written down: the catalog grows (FARO, the project manager,
        // Sailus...) and a test with the number in it goes red every time
        // an app is added. The contract is the EXACTNESS.
        $appsDelCatalogo = App::whereNull('deleted_at')->orderBy('slug')->pluck('slug')->all();

        $this->assertCount(
            count($appsDelCatalogo),
            $adminRow['apps'],
            'Admin has one app per app of the catalog'
        );
        $slugs = collect($adminRow['apps'])->pluck('slug')->sort()->values()->all();
        $this->assertSame(
            collect($appsDelCatalogo)->sort()->values()->all(),
            $slugs
        );

        // Admin should have 2 entities (Tecnoinnsoft, Desecurity)
        $this->assertCount(2, $adminRow['entities']);

        // Admin should have the wildcard permission
        $this->assertContains('*', $adminRow['permissions']);
    }

    #[Test]
    public function non_admin_user_gets_403(): void
    {
        // The Comercial rol is created by UsuariosTableSeeder
        // The non-admin is identified by NOT being the SuperAdmin ROLE.
        // Comparing `rol_id != 1` would mean "not the first role id",
        // which stops being true as soon as the roles were seeded more
        // than once (the auto-increment moves the ids) - and the test
        // would end up authenticating AS the admin.
        $comercial = Usuario::where('rol_id', '!=', $this->rolId())->first();
        if (! $comercial) {
            $this->markTestSkipped('No non-admin user in seed');
        }

        $token = $comercial->createToken('test-token')->plainTextToken;
        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/admin/users/snapshot');

        $response->assertStatus(403);
    }
}