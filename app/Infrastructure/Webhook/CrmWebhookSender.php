<?php

namespace App\Infrastructure\Webhook;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class CrmWebhookSender
{
    /**
     * Config prefixes whose secret may fall back to `webhook.outbound.secret`
     * when the dedicated env var is unset.
     *
     * Scoped to the two Mercurio CQRS-mirror channels on purpose: every other
     * section (`outbound`, `n8n_pipeline`, ...) has its own secret, and a
     * missing one there is a real misconfiguration that must stay visible.
     */
    private const SECRET_FALLBACK_PREFIXES = [
        'personas_snapshot',
        'entidades_snapshot',
    ];

    /**
     * POST the legacy `{event, timestamp, data}` envelope.
     *
     * The body encoding is deliberately left exactly as it was before the
     * snapshot channels were introduced — the existing `outbound` and
     * `n8n_pipeline` receivers must not see different bytes.
     *
     * @return Response|null The HTTP response, or null on transport failure.
     */
    public function send(string $event, array $data, string $configPrefix = 'outbound'): ?Response
    {
        $payload = [
            'event' => $event,
            'timestamp' => now()->toIso8601String(),
            'data' => $data,
        ];

        $body = json_encode($payload);
        $secret = config("webhook.{$configPrefix}.secret");
        $signature = 'sha256='.hash_hmac('sha256', $body, $secret);

        $url = config("webhook.{$configPrefix}.url");

        try {
            $response = Http::withHeaders([
                'Content-Type' => 'application/json',
                'X-CRM-Signature' => $signature,
            ])->timeout(10)->post($url, $payload);

            if (! $response->successful()) {
                Log::error('Webhook dispatch returned a non-2xx status', [
                    'event' => $event,
                    'url' => $url,
                    'status' => $response->status(),
                ]);
            }

            return $response;
        } catch (\Exception $e) {
            Log::error("Webhook dispatch failed: {$e->getMessage()}", [
                'event' => $event,
                'url' => $url,
            ]);

            return null;
        }
    }

    /**
     * Sign and POST a pre-built payload AS-IS, without wrapping it.
     *
     * Used by the snapshot emitters, which own their wire envelope (the
     * Mercurio receiver expects a FLAT top-level body, not the legacy
     * `{event, timestamp, data}` wrapper).
     *
     * CRITICAL: the bytes we hash are the bytes we send. `withBody()` sends
     * the exact encoded string, so the receiver's HMAC over the raw body it
     * received always matches. Re-encoding the payload for the transport
     * would silently break the signature.
     *
     * @return Response|null The HTTP response, or null on transport failure.
     */
    public function sendRaw(array $payload, string $configPrefix = 'outbound', ?string $eventForLog = null): ?Response
    {
        $url = config("webhook.{$configPrefix}.url");

        if (empty($url)) {
            Log::error('Webhook dispatch skipped: url not configured', [
                'event' => $eventForLog,
                'config_prefix' => $configPrefix,
            ]);

            return null;
        }

        $secret = config("webhook.{$configPrefix}.secret");

        if (empty($secret) && in_array($configPrefix, self::SECRET_FALLBACK_PREFIXES, true)) {
            $secret = config('webhook.outbound.secret');
        }

        if (empty($secret)) {
            Log::error('Webhook dispatch skipped: secret not configured', [
                'event' => $eventForLog,
                'config_prefix' => $configPrefix,
            ]);

            return null;
        }

        $body = json_encode($payload);
        $signature = 'sha256='.hash_hmac('sha256', (string) $body, (string) $secret);

        try {
            $response = Http::withHeaders([
                'Content-Type' => 'application/json',
                'X-CRM-Signature' => $signature,
            ])->timeout(10)->withBody((string) $body, 'application/json')->post($url);

            if (! $response->successful()) {
                Log::error('Webhook dispatch returned a non-2xx status', [
                    'event' => $eventForLog,
                    'url' => $url,
                    'status' => $response->status(),
                    'body' => substr((string) $response->body(), 0, 200),
                ]);
            }

            return $response;
        } catch (\Exception $e) {
            Log::error("Webhook dispatch failed: {$e->getMessage()}", [
                'event' => $eventForLog,
                'url' => $url,
            ]);

            return null;
        }
    }
}
