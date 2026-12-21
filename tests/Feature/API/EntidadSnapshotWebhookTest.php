<?php

namespace Tests\Feature\API;

use App\Application\UseCases\Entidad\DestroyEntidadUseCase;
use App\Application\UseCases\Entidad\StoreEntidadUseCase;
use App\Application\UseCases\Entidad\UpdateEntidadUseCase;
use App\Infrastructure\Webhook\DispatchOutboundWebhookJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Contract B (`entidades.snapshot.sync`) — the entity write path must
 * push the mirror webhook.
 *
 * The receiver (`fastapi-backend/services/entidades_snapshot_sync.py`)
 * reads the fields at the TOP LEVEL of the body and uses `event_id` as
 * its dedup PRIMARY KEY.
 */
class EntidadSnapshotWebhookTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function entityData(array $overrides = []): array
    {
        return array_replace([
            'nombre' => 'Acme S.A.',
            'nombre_comercial' => 'Acme',
            'tipo_persona' => 'Juridica',
            'identificacion' => '901234567',
            'email' => 'contacto@acme.com',
            'telefono' => '+571234567',
            'direccion' => 'Calle 1 #2-3',
            'dominio' => 'acme.com',
            'estado' => 'Activo',
        ], $overrides);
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
    public function creating_an_entity_pushes_a_created_webhook(): void
    {
        Queue::fake();

        $entidad = app(StoreEntidadUseCase::class)->execute($this->entityData());

        $job = $this->pushedJob();
        $body = $job->data;

        $this->assertSame('entidades_snapshot', $job->configPrefix);
        $this->assertTrue($job->flat);
        $this->assertSame('entidades.snapshot.sync', $body['event']);
        $this->assertSame('created', $body['action']);
        $this->assertSame((int) $entidad->id, $body['entidad_id']);
        $this->assertArrayNotHasKey('data', $body, 'The body must be flat');
    }

    #[Test]
    public function the_body_carries_every_key_the_receiver_reads(): void
    {
        Queue::fake();

        app(StoreEntidadUseCase::class)->execute($this->entityData());

        $body = $this->pushedJob()->data;

        foreach (['event', 'action', 'entidad_id', 'occurred_at', 'event_id', 'snapshot'] as $key) {
            $this->assertArrayHasKey($key, $body, "The body must carry a top-level \"{$key}\"");
        }

        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            $body['event_id'],
            'event_id must be a UUIDv4 — it is the receiver dedup key'
        );
    }

    #[Test]
    public function the_snapshot_maps_the_entity_onto_the_receiver_columns(): void
    {
        Queue::fake();

        $entidad = app(StoreEntidadUseCase::class)->execute($this->entityData());

        $snapshot = $this->pushedJob()->data['snapshot'];

        $this->assertSame((int) $entidad->id, $snapshot['id']);
        $this->assertSame('Acme S.A.', $snapshot['nombre']);
        $this->assertSame('Acme', $snapshot['nombre_comercial']);
        $this->assertSame('Juridica', $snapshot['tipo_persona']);
        $this->assertSame('901234567', $snapshot['identificacion']);
        $this->assertSame('contacto@acme.com', $snapshot['email_principal']);
        $this->assertSame('+571234567', $snapshot['telefono_principal']);
        $this->assertSame('Calle 1 #2-3', $snapshot['direccion_principal']);
        $this->assertSame('acme.com', $snapshot['dominio']);
        $this->assertSame('Activo', $snapshot['estado']);
        $this->assertSame(1, $snapshot['is_active']);
        $this->assertIsInt($snapshot['contactos_count']);
        $this->assertIsInt($snapshot['oportunidades_count']);
        $this->assertIsInt($snapshot['usuarios_count']);
        $this->assertNull($snapshot['deleted_at']);
    }

    #[Test]
    public function the_business_status_travels_exactly(): void
    {
        Queue::fake();

        app(StoreEntidadUseCase::class)->execute($this->entityData(['estado' => 'Propia']));

        $snapshot = $this->pushedJob()->data['snapshot'];

        // 'is_active' is a lossy projection of the business status
        // ('Prospecto' -> 0, everything else -> 1), so the exact value has
        // to travel on its own: 'Propia' and 'Cliente' would both come back
        // as 'Activo' if the receiver rebuilt it from the boolean.
        $this->assertSame('Propia', $snapshot['estado']);
        $this->assertSame(1, $snapshot['is_active']);
    }

    #[Test]
    public function a_prospect_is_not_active(): void
    {
        Queue::fake();

        app(StoreEntidadUseCase::class)->execute($this->entityData(['estado' => 'Prospecto']));

        $this->assertSame(0, $this->pushedJob()->data['snapshot']['is_active']);
    }

    #[Test]
    public function updating_an_entity_pushes_an_updated_webhook(): void
    {
        Queue::fake();

        $entidad = app(StoreEntidadUseCase::class)->execute($this->entityData());
        Queue::fake();

        app(UpdateEntidadUseCase::class)->execute((int) $entidad->id, ['nombre' => 'Acme Nueva S.A.']);

        $body = $this->pushedJob()->data;

        $this->assertSame('updated', $body['action']);
        $this->assertSame((int) $entidad->id, $body['entidad_id']);
        $this->assertSame('Acme Nueva S.A.', $body['snapshot']['nombre']);
    }

    #[Test]
    public function deleting_an_entity_pushes_a_deleted_webhook_with_a_tombstone(): void
    {
        Queue::fake();

        $entidad = app(StoreEntidadUseCase::class)->execute($this->entityData());
        Queue::fake();

        app(DestroyEntidadUseCase::class)->execute((int) $entidad->id);

        $body = $this->pushedJob()->data;

        $this->assertSame('deleted', $body['action']);
        $this->assertSame((int) $entidad->id, $body['entidad_id']);
        $this->assertNotNull($body['snapshot']['deleted_at'], 'A delete must carry the tombstone stamp');
        $this->assertSame('Acme S.A.', $body['snapshot']['nombre'], 'The pre-delete state must be preserved');
    }

    #[Test]
    public function nothing_is_pushed_when_the_channel_is_disabled(): void
    {
        config(['webhook.entidades_snapshot.enabled' => false]);
        Queue::fake();

        app(StoreEntidadUseCase::class)->execute($this->entityData());

        // The enrichment job is a different channel — only the mirror
        // webhook must be absent.
        Queue::assertNotPushed(DispatchOutboundWebhookJob::class);
    }
}
