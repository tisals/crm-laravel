<?php

namespace Tests\Feature\Me;

use App\Application\UseCases\Me\RefreshUserIdentitySnapshotUseCase;
use App\Infrastructure\Webhook\DispatchOutboundWebhookJob;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Contract A (`personas.snapshot.sync`) - refreshing a user's identity
 * must push the mirror webhook.
 *
 * The receiver (`fastapi-backend/services/personas_snapshot_sync.py`)
 * reads the fields at the TOP LEVEL of the body.
 *
 * The subject user is built HERE instead of being taken from the seed.
 * The seeded admin is not reliably present when this class runs - the
 * suite is order-sensitive and the CSV seeders merge rather than
 * recreate - and the canonical `MeIdentityTest` fails for exactly that
 * reason on `origin/main`. A fixture of our own keeps this test
 * deterministic wherever it runs.
 */
class IdentitySnapshotWebhookTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // No seeder here on purpose. The seeded reference data is NOT
        // reliably present when this class runs - the suite is
        // order-sensitive, the CSV seeders merge instead of recreating, and
        // the canonical `MeIdentityTest` fails on `origin/main` for exactly
        // that reason. Everything this test needs is built in
        // `makeUserWithEntity()`.
        Cache::flush();
    }

    /**
     * Build a user that reaches one app through one entity.
     *
     * The rol is created too: `usuarios.rol_id` has a foreign key to
     * `roles.id`, and `roles` can be empty when this class runs.
     *
     * rol_id != 1: for an administrator the bundle carries EVERY app of
     * the catalog, which would make the assertions depend on the seed.
     * For a regular role the apps come from `entidad_usuario` ->
     * `app_entidad` -> `apps`, which is exactly what this fixture wires.
     *
     * @return array{usuario_id: int, entidad_id: int, app_slug: string}
     */
    private function makeUserWithEntity(): array
    {
        $rolId = DB::table('roles')->insertGetId([
            'nombre' => 'Snapshot Probe Rol',
            'estado' => 'Activo',
        ]);

        $appId = DB::table('apps')->insertGetId([
            'slug' => 'snapshot-probe',
            'nombre' => 'Snapshot Probe',
            'tipo' => 'internal',
            'auth_type' => 'sanctum',
        ]);

        $entidadId = DB::table('entidad')->insertGetId([
            'tipo_persona' => 'Juridica',
            'tipo_id' => 'NIT',
            'identificacion' => '900987654',
            'nombre' => 'Entidad Snapshot Probe',
            'estado' => 'Activo',
        ]);

        DB::table('app_entidad')->insert([
            'app_id' => $appId,
            'entidad_id' => $entidadId,
            'estado' => 'Activo',
        ]);

        $usuarioId = DB::table('usuarios')->insertGetId([
            'nombre' => 'Usuario Snapshot Probe',
            'email' => 'snapshot-probe@example.com',
            // NOT NULL without a default; the test never authenticates.
            'password_hash' => bcrypt('snapshot-probe'),
            'rol_id' => $rolId,
            'estado' => 'Activo',
        ]);

        DB::table('entidad_usuario')->insert([
            'usuario_id' => $usuarioId,
            'entidad_id' => $entidadId,
        ]);

        // El modelo staff: las apps llegan por el menu de roles por app.
        // Sin esta fila el usuario no alcanza ninguna app y el snapshot
        // sale vacio.
        DB::table('usuario_app_rol')->insert([
            'usuario_id' => $usuarioId,
            'app_id' => $appId,
            'rol_id' => $rolId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [
            'usuario_id' => (int) $usuarioId,
            'entidad_id' => (int) $entidadId,
            'app_slug' => 'snapshot-probe',
        ];
    }

    /**
     * @return \App\Infrastructure\Webhook\DispatchOutboundWebhookJob
     */
    private function pushedJob(): DispatchOutboundWebhookJob
    {
        $pushed = Queue::pushed(DispatchOutboundWebhookJob::class);

        $this->assertNotEmpty($pushed, 'No outbound webhook job was pushed');

        return $pushed->first();
    }

    #[Test]
    public function refreshing_a_user_pushes_the_personas_snapshot_webhook(): void
    {
        Queue::fake();

        $fixture = $this->makeUserWithEntity();

        app(RefreshUserIdentitySnapshotUseCase::class)->execute($fixture['usuario_id']);

        $job = $this->pushedJob();
        $body = $job->data;

        $this->assertSame('personas_snapshot', $job->configPrefix);
        $this->assertTrue($job->flat, 'The body must be sent AS-IS, without the legacy envelope');
        $this->assertSame('personas.snapshot.sync', $body['event']);
        $this->assertSame('updated', $body['action']);
        $this->assertSame($fixture['usuario_id'], $body['persona_id']);
        $this->assertArrayNotHasKey('data', $body, 'The body must be flat');
    }

    #[Test]
    public function the_webhook_carries_the_identity_bundle(): void
    {
        Queue::fake();

        $fixture = $this->makeUserWithEntity();

        app(RefreshUserIdentitySnapshotUseCase::class)->execute($fixture['usuario_id']);

        $snapshot = $this->pushedJob()->data['snapshot'];

        $this->assertSame('snapshot-probe@example.com', $snapshot['email']);
        $this->assertSame('Usuario Snapshot Probe', $snapshot['nombre']);
        $this->assertSame('', $snapshot['identificacion']);
        $this->assertSame('', $snapshot['telefono']);

        $slugs = array_column($snapshot['apps'], 'slug');
        $this->assertContains($fixture['app_slug'], $slugs, 'The bundle apps must reach the mirror');

        $entityIds = array_column($snapshot['entities'], 'id');
        $this->assertContains($fixture['entidad_id'], $entityIds);

        $this->assertIsArray($snapshot['permisos']);
    }

    #[Test]
    public function the_webhook_carries_an_entidad_so_the_tenant_can_be_derived(): void
    {
        Queue::fake();

        $fixture = $this->makeUserWithEntity();

        app(RefreshUserIdentitySnapshotUseCase::class)->execute($fixture['usuario_id']);

        $body = $this->pushedJob()->data;

        // Without an entity the receiver fails closed with 503
        // TENANT_UNRESOLVABLE and writes nothing.
        $this->assertSame($fixture['entidad_id'], $body['entidad_id']);
    }

    #[Test]
    public function nothing_is_pushed_when_the_channel_is_disabled(): void
    {
        config(['webhook.personas_snapshot.enabled' => false]);
        Queue::fake();

        $fixture = $this->makeUserWithEntity();

        app(RefreshUserIdentitySnapshotUseCase::class)->execute($fixture['usuario_id']);

        Queue::assertNotPushed(DispatchOutboundWebhookJob::class);
    }
}
