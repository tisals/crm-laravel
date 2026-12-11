<?php

namespace Tests\Unit\Infrastructure\Webhook;

use App\Infrastructure\Webhook\CrmWebhookSender;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The snapshot channels sign the exact bytes they send.
 *
 * The receiver never re-serializes: it hashes the raw body it received
 * and compares it with `X-CRM-Signature`. If the sender re-encoded the
 * payload between signing and sending, every webhook would be rejected
 * with `INVALID_SIGNATURE`.
 */
class CrmWebhookSenderRawTest extends TestCase
{
    #[Test]
    public function send_raw_posts_the_payload_as_is_without_the_legacy_envelope(): void
    {
        config([
            'webhook.personas_snapshot.url' => 'https://mercury.example.com/api/v1/webhook/personas-snapshot',
            'webhook.personas_snapshot.secret' => 'personas-secret-key',
        ]);

        Http::fake();

        $body = [
            'event' => 'personas.snapshot.sync',
            'action' => 'updated',
            'persona_id' => 42,
            'entidad_id' => 2438,
            'occurred_at' => '2026-12-11T22:30:00+00:00',
            'event_id' => '9d8e0c1a-5b6f-4a7e-8c9d-0e1f2a3b4c5d',
            'snapshot' => ['email' => 'ada@example.com', 'nombre' => 'Ada Lovelace'],
        ];

        (new CrmWebhookSender)->sendRaw($body, 'personas_snapshot', 'personas.snapshot.sync');

        Http::assertSent(function ($request) use ($body) {
            $raw = $request->body();

            $this->assertSame(
                json_encode($body),
                $raw,
                'The raw body sent must be exactly the encoded payload'
            );

            $decoded = json_decode($raw, true);

            $this->assertArrayHasKey('action', $decoded, 'The body must be flat');
            $this->assertArrayNotHasKey('data', $decoded);

            return true;
        });
    }

    #[Test]
    public function send_raw_signs_the_exact_bytes_it_sends(): void
    {
        config([
            'webhook.personas_snapshot.url' => 'https://mercury.example.com/api/v1/webhook/personas-snapshot',
            'webhook.personas_snapshot.secret' => 'personas-secret-key',
        ]);

        Http::fake();

        $body = ['event' => 'personas.snapshot.sync', 'action' => 'updated', 'persona_id' => 42];

        (new CrmWebhookSender)->sendRaw($body, 'personas_snapshot', 'personas.snapshot.sync');

        Http::assertSent(function ($request) {
            $raw = $request->body();

            $expected = 'sha256='.hash_hmac('sha256', $raw, 'personas-secret-key');

            $this->assertSame(
                $expected,
                $request->header('X-CRM-Signature')[0] ?? '',
                'The signature must cover the exact raw bytes sent'
            );

            return true;
        });
    }

    #[Test]
    public function send_raw_falls_back_to_the_shared_outbound_secret(): void
    {
        config([
            'webhook.outbound.secret' => 'shared-outbound-secret',
            'webhook.personas_snapshot.url' => 'https://mercury.example.com/webhook',
        ]);
        config(['webhook.personas_snapshot.secret' => null]);

        Http::fake();

        $body = ['event' => 'personas.snapshot.sync', 'action' => 'updated'];

        (new CrmWebhookSender)->sendRaw($body, 'personas_snapshot', 'personas.snapshot.sync');

        Http::assertSent(function ($request) {
            $expected = 'sha256='.hash_hmac('sha256', $request->body(), 'shared-outbound-secret');

            $this->assertSame($expected, $request->header('X-CRM-Signature')[0] ?? '');

            return true;
        });
    }

    #[Test]
    public function send_raw_returns_null_when_the_url_is_not_configured(): void
    {
        config(['webhook.personas_snapshot.url' => null]);
        Http::fake();

        $response = (new CrmWebhookSender)->sendRaw(
            ['event' => 'personas.snapshot.sync'],
            'personas_snapshot',
            'personas.snapshot.sync'
        );

        $this->assertNull($response);
        Http::assertNothingSent();
    }
}
