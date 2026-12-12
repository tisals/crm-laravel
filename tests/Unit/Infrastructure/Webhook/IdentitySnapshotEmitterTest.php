<?php

namespace Tests\Unit\Infrastructure\Webhook;

use App\Infrastructure\Webhook\DispatchOutboundWebhookJob;
use App\Infrastructure\Webhook\IdentitySnapshotEmitter;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Contract A (`personas.snapshot.sync`) — the wire body Mercurio's
 * receiver parses.
 *
 * The receiver (`fastapi-backend/services/personas_snapshot_sync.py`)
 * reads the fields at the TOP LEVEL of the body. A nested body has no
 * `data` unwrap and is rejected with `invalid_action`, so the flat shape
 * is the contract, not a stylistic choice.
 */
class IdentitySnapshotEmitterTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function bundle(array $overrides = []): array
    {
        $bundle = [
            'user' => [
                'id' => 42,
                'nombre' => 'Ada Lovelace',
                'email' => 'ada@example.com',
                'rol_id' => 2,
                'estado' => 'Activo',
            ],
            'rol' => ['id' => 2, 'nombre' => 'Comercial'],
            'apps' => [['id' => 1, 'slug' => 'mercurio', 'nombre' => 'Mercurio']],
            'entities' => [
                ['id' => 2438, 'nombre' => 'Acme', 'dominio' => 'acme.com', 'linea' => 'Acme', 'apps' => []],
            ],
            'tenants' => [
                ['id' => 2438, 'nombre' => 'Acme', 'dominio' => 'acme.com', 'linea' => 'Acme', 'apps' => []],
            ],
            'permisos' => ['*'],
            'scope_label' => 'v1',
        ];

        return array_replace_recursive($bundle, $overrides);
    }

    /**
     * @return array{0: \App\Infrastructure\Webhook\DispatchOutboundWebhookJob}
     */
    private function pushedJob(): DispatchOutboundWebhookJob
    {
        $pushed = Queue::pushed(DispatchOutboundWebhookJob::class);

        $this->assertNotEmpty($pushed, 'No outbound webhook job was pushed');

        return $pushed->first();
    }

    #[Test]
    public function it_pushes_the_body_with_the_fields_at_the_top_level(): void
    {
        Queue::fake();

        $emitter = new IdentitySnapshotEmitter;

        $this->assertSame(1, $emitter->emit($this->bundle()));

        $job = $this->pushedJob();
        $body = $job->data;

        // The receiver has no `data` unwrap: the fields must be flat.
        $this->assertArrayNotHasKey('data', $body, 'The body must not be nested under "data"');
        $this->assertSame('personas.snapshot.sync', $body['event']);
        $this->assertSame('updated', $body['action']);
        $this->assertSame(42, $body['persona_id']);
        $this->assertSame(2438, $body['entidad_id']);

        foreach (['event', 'action', 'persona_id', 'entidad_id', 'occurred_at', 'event_id', 'snapshot'] as $key) {
            $this->assertArrayHasKey($key, $body, "The body must carry a top-level \"{$key}\"");
        }
    }

    #[Test]
    public function it_dispatches_the_job_flat_on_the_personas_channel(): void
    {
        Queue::fake();

        (new IdentitySnapshotEmitter)->emit($this->bundle());

        $job = $this->pushedJob();

        $this->assertSame('personas_snapshot', $job->configPrefix);
        $this->assertTrue($job->flat, 'The body must be sent AS-IS, without the legacy envelope');
        $this->assertSame('personas.snapshot.sync', $job->event);
    }

    #[Test]
    public function it_maps_the_bundle_user_onto_the_snapshot(): void
    {
        Queue::fake();

        (new IdentitySnapshotEmitter)->emit($this->bundle());

        $snapshot = $this->pushedJob()->data['snapshot'];

        $this->assertSame('ada@example.com', $snapshot['email']);
        $this->assertSame('Ada Lovelace', $snapshot['nombre']);
        $this->assertSame('', $snapshot['identificacion']);
        $this->assertSame('', $snapshot['telefono']);
        $this->assertSame([['id' => 1, 'slug' => 'mercurio', 'nombre' => 'Mercurio']], $snapshot['apps']);
        $this->assertSame(['*'], $snapshot['permisos']);
        $this->assertCount(1, $snapshot['entities']);
    }

    #[Test]
    public function it_stamps_a_uuid_v4_event_id_and_an_rfc3339_occurred_at(): void
    {
        Queue::fake();

        (new IdentitySnapshotEmitter)->emit($this->bundle());

        $body = $this->pushedJob()->data;

        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            $body['event_id'],
            'event_id must be a UUIDv4'
        );

        $occurredAt = \Carbon\Carbon::parse($body['occurred_at']);

        $this->assertNotNull($occurredAt, 'occurred_at must be parseable');
        $this->assertStringContainsString('T', $body['occurred_at']);
    }

    #[Test]
    public function it_pushes_nothing_when_the_channel_is_disabled(): void
    {
        config(['webhook.personas_snapshot.enabled' => false]);
        Queue::fake();

        $this->assertSame(0, (new IdentitySnapshotEmitter)->emit($this->bundle()));

        Queue::assertNotPushed(DispatchOutboundWebhookJob::class);
    }

    #[Test]
    public function it_pushes_nothing_when_the_bundle_has_no_entities(): void
    {
        Queue::fake();

        $bundle = $this->bundle();
        $bundle['entities'] = [];
        $bundle['tenants'] = [];

        // Without an entity the receiver cannot derive the tenant and
        // would answer 503 TENANT_UNRESOLVABLE.
        $this->assertSame(0, (new IdentitySnapshotEmitter)->emit($bundle));

        Queue::assertNotPushed(DispatchOutboundWebhookJob::class);
    }

    #[Test]
    public function it_never_throws_when_the_bundle_is_malformed(): void
    {
        Queue::fake();

        $this->assertSame(0, (new IdentitySnapshotEmitter)->emit([]));
        $this->assertSame(0, (new IdentitySnapshotEmitter)->emit(['user' => ['id' => 0]]));

        Queue::assertNotPushed(DispatchOutboundWebhookJob::class);
    }
}
