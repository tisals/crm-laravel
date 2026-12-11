<?php

namespace Tests\Feature\Me;

use App\Application\UseCases\Me\RefreshUserIdentitySnapshotUseCase;
use App\Infrastructure\Webhook\DispatchOutboundWebhookJob;
use App\Models\Usuario;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Contract A (`personas.snapshot.sync`) — refreshing a user's identity
 * must push the mirror webhook.
 *
 * The refresh writes the identity bundle into `user_identity_snapshot`
 * and then hands the same bundle to the emitter, which builds the flat
 * body Mercurio's receiver parses.
 */
class IdentitySnapshotWebhookTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        Cache::flush();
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

        $admin = Usuario::where('email', 'admin@tecnoinnsoft.dev')->where('rol_id', 1)->first();
        $this->assertNotNull($admin, 'Admin user must exist after seed');

        app(RefreshUserIdentitySnapshotUseCase::class)->execute((int) $admin->id);

        $job = $this->pushedJob();
        $body = $job->data;

        $this->assertSame('personas_snapshot', $job->configPrefix);
        $this->assertTrue($job->flat, 'The body must be sent AS-IS, without the legacy envelope');
        $this->assertSame('personas.snapshot.sync', $body['event']);
        $this->assertSame('updated', $body['action']);
        $this->assertSame((int) $admin->id, $body['persona_id']);
        $this->assertArrayNotHasKey('data', $body, 'The body must be flat');
    }

    #[Test]
    public function the_webhook_carries_the_identity_bundle(): void
    {
        Queue::fake();

        $admin = Usuario::where('email', 'admin@tecnoinnsoft.dev')->where('rol_id', 1)->first();

        app(RefreshUserIdentitySnapshotUseCase::class)->execute((int) $admin->id);

        $body = $this->pushedJob()->data;
        $snapshot = $body['snapshot'];

        $this->assertSame('admin@tecnoinnsoft.dev', $snapshot['email']);
        $this->assertNotSame('', $snapshot['nombre']);
        $this->assertNotEmpty($snapshot['apps'], 'The bundle apps must reach the mirror');
        $this->assertNotEmpty($snapshot['entities']);
        $this->assertContains('*', $snapshot['permisos']);
    }

    #[Test]
    public function the_webhook_carries_an_entidad_so_the_tenant_can_be_derived(): void
    {
        Queue::fake();

        $admin = Usuario::where('email', 'admin@tecnoinnsoft.dev')->where('rol_id', 1)->first();

        app(RefreshUserIdentitySnapshotUseCase::class)->execute((int) $admin->id);

        $body = $this->pushedJob()->data;

        // Without an entity the receiver fails closed with 503
        // TENANT_UNRESOLVABLE and writes nothing.
        $this->assertIsInt($body['entidad_id']);
        $this->assertGreaterThan(0, $body['entidad_id']);
    }

    #[Test]
    public function nothing_is_pushed_when_the_channel_is_disabled(): void
    {
        config(['webhook.personas_snapshot.enabled' => false]);
        Queue::fake();

        $admin = Usuario::where('email', 'admin@tecnoinnsoft.dev')->where('rol_id', 1)->first();

        app(RefreshUserIdentitySnapshotUseCase::class)->execute((int) $admin->id);

        Queue::assertNothingPushed();
    }
}
