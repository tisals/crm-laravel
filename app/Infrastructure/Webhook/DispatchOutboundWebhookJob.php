<?php

namespace App\Infrastructure\Webhook;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use RuntimeException;

class DispatchOutboundWebhookJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Config prefixes whose dispatch failures must be retried by the queue.
     *
     * The legacy `outbound` / `n8n_pipeline` channels stay fail-soft (a
     * failed dispatch is logged and dropped) so this change cannot alter
     * their existing behaviour.
     */
    private const RETRY_PREFIXES = [
        'personas_snapshot',
        'entidades_snapshot',
    ];

    public int $tries = 3;

    /**
     * @param string      $event        Event name, used for logging only.
     * @param array       $data         Payload. When `$flat` is true this is
     *                                   the complete wire body.
     * @param string      $configPrefix `config/webhook.php` section to read
     *                                   the URL and the secret from.
     * @param bool        $flat         When true the payload is sent AS-IS
     *                                   (no `{event, timestamp, data}` wrapper).
     */
    public function __construct(
        public string $event,
        public array $data,
        public string $configPrefix = 'outbound',
        public bool $flat = false,
    ) {
        $this->queue = 'webhooks';
    }

    public function backoff(): array
    {
        return [60, 120, 180];
    }

    public function handle(CrmWebhookSender $sender): void
    {
        $response = $this->flat
            ? $sender->sendRaw($this->data, $this->configPrefix, $this->event)
            : $sender->send($this->event, $this->data, $this->configPrefix);

        if (! in_array($this->configPrefix, self::RETRY_PREFIXES, true)) {
            return;
        }

        if ($response === null) {
            throw new RuntimeException("Webhook transport failed for event {$this->event}");
        }

        if (! $response->successful()) {
            throw new RuntimeException(
                "Webhook dispatch returned {$response->status()} for event {$this->event}"
            );
        }
    }
}
