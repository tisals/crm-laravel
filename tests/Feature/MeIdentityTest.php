<?php

namespace Tests\Feature;

use App\Models\App;
use App\Models\Usuario;
use App\Models\UsuarioAppPermiso;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Smoke test for janus-apps-canonicalization.
 *
 * Verifies that after the seed, the identity use case returns EXACTLY the
 * apps of the catalog: one per app, no more and no fewer.
 *
 * The number of apps is NOT written down here: the catalog grows (FARO,
 * the project manager, Sailus...) and a test with the count in it goes red
 * every time an app is added, which is not a bug of the canonicalization
 * but of the test. The contract is the EXACTNESS: what the identity
 * returns is what the catalog holds, and nothing else.
 */
class MeIdentityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    /**
     * The apps of the catalog, in order.
     *
     * @return array<int, string>
     */
    private function appsDelCatalogo(): array
    {
        return App::whereNull('deleted_at')->orderBy('slug')->pluck('slug')->all();
    }

    #[Test]
    public function identity_bundle_contains_every_canonical_app_for_admin(): void
    {
        // Clear caches so we get a fresh compute.
        Cache::flush();

        // The admin is found by its email, NOT by its role id: the seeder
        // resolves the SuperAdmin role by NAME (its id depends on the order
        // of the seed), so a test that asks for rol_id = 1 finds nothing in
        // a database seeded in another order.
        $admin = Usuario::where('email', 'admin@tecnoinnsoft.dev')
            ->first();

        $this->assertNotNull($admin, 'Admin user must exist after seed');

        $apps = $this->appsDelCatalogo();
        $total = count($apps);

        $this->assertGreaterThan(0, $total, 'The catalog of apps must be seeded');

        // Verify AC1-AC4 via direct DB queries.
        $this->assertEquals(
            $total,
            App::whereNull('deleted_at')->count(),
            'AC1: one active app per app of the catalog'
        );
        $this->assertEquals(
            $total,
            UsuarioAppPermiso::where('usuario_id', $admin->id)->whereNull('deleted_at')->count(),
            'AC4: one app permission per app of the catalog'
        );

        // AC3: every app of the catalog has its two entities.
        $entidadesPorApp = DB::table('app_entidad')
            ->whereNull('deleted_at')
            ->selectRaw('app_id, COUNT(*) as total')
            ->groupBy('app_id')
            ->pluck('total');

        $this->assertCount(
            $total,
            $entidadesPorApp,
            'AC3: every app of the catalog has its entities'
        );
        $this->assertSame(
            [2],
            $entidadesPorApp->unique()->values()->all(),
            'AC3: every app of the catalog has two entities'
        );

        // Verify the identity bundle via use case.
        $useCase = app(\App\Application\UseCases\Me\GetMyIdentityUseCase::class);
        $payload = $useCase->execute($admin->id);

        $this->assertNotNull($payload, 'Use case must return a payload');
        $this->assertArrayHasKey('apps', $payload);
        $this->assertCount($total, $payload['apps'], 'One app per app of the catalog');

        $actualSlugs = array_column($payload['apps'], 'slug');
        sort($actualSlugs);

        $expectedSlugs = $apps;
        sort($expectedSlugs);

        $this->assertSame($expectedSlugs, $actualSlugs, 'The identity returns exactly the apps of the catalog');
    }

    #[Test]
    public function http_endpoint_returns_every_canonical_app_for_admin(): void
    {
        // Clear caches so we get a fresh compute.
        Cache::flush();

        // Resolve the admin by email (more robust than hardcoded id).
        // The admin is found by its email, NOT by its role id: the seeder
        // resolves the SuperAdmin role by NAME (its id depends on the order
        // of the seed), so a test that asks for rol_id = 1 finds nothing in
        // a database seeded in another order.
        $admin = Usuario::where('email', 'admin@tecnoinnsoft.dev')
            ->first();

        $this->assertNotNull($admin, 'Admin user must exist after seed');

        $token = $admin->createToken('test-token')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/me/identity');

        $response->assertStatus(200)
            ->assertJsonPath('success', true);

        $apps = $response->json('data.apps');
        $this->assertIsArray($apps, 'data.apps must be an array');

        $expectedSlugs = collect($this->appsDelCatalogo())->sort()->values()->toArray();
        $actualSlugs = collect($apps)->pluck('slug')->sort()->values()->toArray();

        $this->assertCount(count($expectedSlugs), $apps, 'One app per app of the catalog');
        $this->assertSame($expectedSlugs, $actualSlugs, 'The endpoint returns exactly the apps of the catalog');
    }

    #[Test]
    public function t12_e7_user_updated_event_is_dispatched_to_outbox_post_seed(): void
    {
        // Verify T1.2 (janus-apps-canonicalization): after seed, a
        // `user.updated` event for the admin is enqueued in webhook_outbox
        // so mercurio_users_snapshot populates immediately (no need to
        // wait for the 60s periodic loop).

        // The admin is found by its email, NOT by its role id: the seeder
        // resolves the SuperAdmin role by NAME (its id depends on the order
        // of the seed), so a test that asks for rol_id = 1 finds nothing in
        // a database seeded in another order.
        $admin = Usuario::where('email', 'admin@tecnoinnsoft.dev')
            ->first();

        $this->assertNotNull($admin, 'Admin user must exist after seed');

        // The outbox table must exist (T4.1 migration ran).
        $this->assertTrue(
            DB::getSchemaBuilder()->hasTable('webhook_outbox'),
            'webhook_outbox table must exist (T4.1 migration applied)'
        );

        // At least one user.updated event for the admin must be pending.
        $rows = DB::table('webhook_outbox')
            ->where('event_type', 'user.updated')
            ->where('payload_json', 'like', '%"user_id":'.((int) $admin->id).'%')
            ->where('status', 'pending')
            ->get();

        $this->assertGreaterThanOrEqual(1, $rows->count(), 'T1.2: at least one user.updated event must be enqueued for the admin');

        // Payload must include the apps of the catalog and wildcard permission.
        $payload = json_decode($rows->first()->payload_json, true);
        $this->assertArrayHasKey('apps', $payload, 'E7 payload must include apps array');
        $this->assertArrayHasKey('permissions', $payload, 'E7 payload must include permissions array');

        $expectedSlugs = collect($this->appsDelCatalogo())->sort()->values()->all();
        // The payload carries the apps as objects (id, slug, nombre).
        $payloadSlugs = collect($payload['apps'])->pluck('slug')->sort()->values()->all();

        $this->assertCount(count($expectedSlugs), $payload['apps'], 'E7 payload includes every app of the catalog');
        $this->assertSame($expectedSlugs, $payloadSlugs, 'E7 payload carries exactly the apps of the catalog');
        $this->assertSame(['*'], $payload['permissions'], 'E7 payload must include wildcard permission');
        $this->assertSame($admin->id, $payload['user_id'], 'E7 payload user_id must match the admin');
        $this->assertSame('admin@tecnoinnsoft.dev', $payload['email'], 'E7 payload email must match');
    }
}
