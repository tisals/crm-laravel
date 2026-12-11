<?php

namespace App\Infrastructure\Webhook;

use App\Models\Entidad;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Pushes entity changes to Mercurio's CQRS mirror.
 *
 * Contract B (`entidades.snapshot.sync`). The receiver is
 * `fastapi-backend/services/entidades_snapshot_sync.py` in the Mercury
 * repository. It reads a FLAT body: the fields live at the TOP LEVEL,
 * not under a `data` key, because the receiver parses the body as-is
 * and has no envelope unwrap.
 *
 * `event_id` is the receiver's dedup PRIMARY KEY. A payload without it
 * is rejected, so it is generated here on every dispatch.
 *
 * The entity is read back with `withTrashed()` so the `deleted` action
 * still carries the full pre-delete state: the model soft-deletes, so
 * the row survives with every field intact and only `deleted_at` set.
 */
class EntidadesSnapshotEmitter
{
    public function __construct(
        private EntidadSnapshotBuilder $builder,
    ) {}

    /**
     * Push one entity change.
     *
     * @param  'created'|'updated'|'deleted'  $action
     * @return int Number of webhooks dispatched.
     */
    public function emit(int $entidadId, string $action): int
    {
        try {
            if (! $this->isEnabled()) {
                Log::info('entidades_snapshot.skipped', [
                    'entidad_id' => $entidadId,
                    'reason' => 'disabled',
                ]);

                return 0;
            }

            $entidad = Entidad::withTrashed()->find($entidadId);

            if (! $entidad) {
                Log::warning('entidades_snapshot.entity_not_found', [
                    'entidad_id' => $entidadId,
                    'action' => $action,
                ]);

                return 0;
            }

            $body = [
                'event' => 'entidades.snapshot.sync',
                'action' => $action,
                'entidad_id' => (int) $entidad->id,
                'occurred_at' => now()->toIso8601String(),
                'event_id' => (string) Str::uuid(),
                'snapshot' => $this->builder->build($entidad),
            ];

            DispatchOutboundWebhookJob::dispatch(
                'entidades.snapshot.sync',
                $body,
                'entidades_snapshot',
                true,
            );

            return 1;
        } catch (\Throwable $e) {
            // A webhook hiccup must never break the entity write.
            Log::error('entidades_snapshot.listener_failed', [
                'entidad_id' => $entidadId,
                'action' => $action,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return 0;
        }
    }

    /**
     * Kill-switch (`EMIT_ENTIDADES_SNAPSHOT_WEBHOOK`).
     *
     * Defaults to TRUE so an unconfigured environment still emits;
     * operators flip the env var to false for an emergency pause.
     */
    private function isEnabled(): bool
    {
        return (bool) config('webhook.entidades_snapshot.enabled', true);
    }
}
