<?php

namespace App\Infrastructure\Webhook;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Pushes the CRM user identity bundle to Mercurio's CQRS mirror.
 *
 * Contract A (`personas.snapshot.sync`). The receiver is
 * `fastapi-backend/services/personas_snapshot_sync.py` in the Mercury
 * repository. It reads a FLAT body: the fields live at the TOP LEVEL,
 * not under a `data` key, because the receiver parses the body as-is
 * and has no envelope unwrap. A nested body is rejected with
 * `invalid_action` and nothing is written.
 *
 * The receiver derives the tenant from `entidad_id` and fails closed
 * (HTTP 503 `TENANT_UNRESOLVABLE`) when it is missing, so `entidad_id`
 * is mandatory.
 *
 * ONE webhook per user, not one per entity: the mirror table
 * `mercurio_personas_snapshot` has `persona_id` as its sole PRIMARY KEY,
 * so a second webhook for the same user would overwrite the first
 * instead of adding a row. The user's primary entity (the first one
 * carrying a valid id in the bundle's own order) represents the row.
 *
 * The body is built here and handed to the job AS-IS (`flat = true`):
 * the sender signs the exact bytes it sends, and the receiver verifies
 * the HMAC over the raw body it received.
 */
class IdentitySnapshotEmitter
{
    /**
     * Push the bundle of ONE user to Mercury.
     *
     * The bundle is built here (not passed in) so that the emitter can
     * be called from wherever a user is created or changed: a user made
     * from the front has to reach Mercury with its role, or the apps see
     * him as a user without any (the login of Mercury used to drop the
     * role and the mirror kept it in NULL).
     */
    public function emitFor(int $userId): int
    {
        if ($userId <= 0) {
            return 0;
        }

        try {
            // The bundle has to be the CURRENT one. The snapshot is a
            // read model and it can still hold the previous roles: the
            // emitter runs right AFTER a change (a new role in an app, new
            // entities), so without this it pushed the OLD bundle and
            // Mercury (and the apps) never saw the change.
            app(\App\Application\UseCases\Me\GetMyIdentityUseCase::class)->forgetCached($userId);

            $bundle = app(\App\Application\UseCases\Me\GetMyIdentityUseCase::class)->execute($userId);
        } catch (\Throwable $e) {
            Log::warning('personas_snapshot.bundle_failed', [
                'user_id' => $userId,
                'error' => $e->getMessage(),
            ]);

            return 0;
        }

        if (! is_array($bundle) || ($bundle['user']['id'] ?? 0) === 0) {
            return 0;
        }

        return $this->emit($bundle);
    }

    /**
     * Push the bundle to Mercurio.
     *
     * @param  array<string, mixed>  $bundle  The identity bundle as built by
     *                                       `GetMyIdentityUseCase`.
     * @return int Number of webhooks dispatched.
     */
    public function emit(array $bundle): int
    {
        try {
            $userId = (int) ($bundle['user']['id'] ?? 0);

            if (! $this->isEnabled()) {
                Log::info('personas_snapshot.skipped', [
                    'user_id' => $userId ?: null,
                    'reason' => 'disabled',
                ]);

                return 0;
            }

            if ($userId <= 0) {
                Log::warning('personas_snapshot.missing_user_id');

                return 0;
            }

            $entidadId = $this->resolveEntidadId($bundle);

            if ($entidadId === null) {
                // Without an entity the receiver cannot derive the tenant
                // and would reject the webhook. Pushing nothing is the
                // honest outcome; it is not a transient error.
                Log::info('personas_snapshot.skipped', [
                    'user_id' => $userId,
                    'reason' => 'no_entities',
                ]);

                return 0;
            }

            DispatchOutboundWebhookJob::dispatch(
                'personas.snapshot.sync',
                $this->buildBody($bundle, $userId, $entidadId),
                'personas_snapshot',
                true,
            );

            return 1;
        } catch (\Throwable $e) {
            // A webhook hiccup must never break the identity refresh.
            Log::error('personas_snapshot.listener_failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return 0;
        }
    }

    /**
     * Build the flat wire body.
     *
     * @param  array<string, mixed>  $bundle
     */
    private function buildBody(array $bundle, int $userId, int $entidadId): array
    {
        $user = $bundle['user'] ?? [];

        return [
            'event' => 'personas.snapshot.sync',
            'action' => 'updated',
            'persona_id' => $userId,
            'entidad_id' => $entidadId,
            'occurred_at' => now()->toIso8601String(),
            'event_id' => (string) Str::uuid(),
            'snapshot' => [
                'email' => (string) ($user['email'] ?? ''),
                'nombre' => (string) ($user['nombre'] ?? ''),
                // The ROLE travels here too: the broker writes it in the
                // mirror column (`rol_id`) and the apps read it to know who
                // administers them. Without it the broker kept NULL for
                // every user and no app could tell an administrator from a
                // common one.
                'rol_id' => isset($user['rol_id']) ? (int) $user['rol_id'] : null,
                'rol_nombre' => (string) ($user['rol_nombre'] ?? ''),
                // The identity bundle carries neither field. The receiver
                // writes them into the mirror columns, so send an empty
                // string rather than null or a missing key.
                'identificacion' => '',
                'telefono' => '',
                'apps' => $bundle['apps'] ?? [],
                'entities' => $bundle['entities'] ?? [],
                'permisos' => $bundle['permisos'] ?? [],
            ],
        ];
    }

    /**
     * Resolve the entity that represents the row in the mirror.
     *
     * The bundle carries the entities in two equivalent lists (`entities`
     * and `tenants`). The first entry with a valid id wins, following the
     * bundle's own ordering — the CRM decides which tenant comes first.
     *
     * NOTE: the `entidad_persona` pivot and `usuarios.persona_id` are NOT
     * used. They belonged to the `feat/iter4-persona-tracker` schema and do
     * not exist in the current database.
     */
    private function resolveEntidadId(array $bundle): ?int
    {
        foreach (['entities', 'tenants'] as $key) {
            $entities = $bundle[$key] ?? null;

            if (! is_array($entities)) {
                continue;
            }

            foreach ($entities as $entity) {
                if (! is_array($entity)) {
                    continue;
                }

                $id = (int) ($entity['id'] ?? 0);

                if ($id > 0) {
                    return $id;
                }
            }
        }

        return null;
    }

    /**
     * Kill-switch (`EMIT_PERSONA_SNAPSHOT_WEBHOOK`).
     *
     * Defaults to TRUE so an unconfigured environment still emits;
     * operators flip the env var to false for an emergency pause.
     */
    private function isEnabled(): bool
    {
        return (bool) config('webhook.personas_snapshot.enabled', true);
    }
}
