# crm-laravel → Mercurio Integration Contracts

> **Audience**: Mercurio maintainers, future contributors, and any
> downstream service that wants to mirror CRM entities.
>
> **Owner**: CRM team (`tisals/crm-laravel`).
>
> **Status** (Sept 9 2026): stable. Wired and tested in production
> against Mercurio v0.4+. Field names are part of the public wire
> contract — rename with deprecation, not silently.
>
> **Amendment (Dec 11 2026)**: Contracts A and B are re-specified to the
> **flat** wire body that Mercurio's receiver actually parses. The earlier
> draft of this document described a nested `{event, timestamp, data:{...}}`
> envelope; that shape was never implemented on either side, and the
> receiver has no `data` unwrap, so a nested body is rejected with
> `INVALID_ACTION`. Contract C and Contract D are unchanged.

This document captures the three contracts between `crm-laravel` and the
Mercurio CQRS mirror:

| Contract | Direction | Trigger | Notes |
|---|---|---|---|
| **A** `personas.snapshot.sync` | crm-laravel → Mercurio | Identity-bundle refresh | The user identity bundle, not the CRM `personas` table — see §6. |
| **B** `entidades.snapshot.sync` | crm-laravel → Mercurio | Entity write | The three entity use cases — see §7. Adds UUIDv4 `event_id`. |
| **C** `?depth=1\|2\|3` API projection | Mercurio → crm-laravel | Per-request query param | Commit 6. Optional hint, never 4xx. |
| **D** `GET /api/v1/apps/sso-eligible` | Mercurio → crm-laravel | Per-request pull (X-API-Key) | 2026-09-11. Powers the Janus SSO launch — lists `apps` with `activo=1 AND sso_enabled=1`. |

The OpenSpec mirror of this document lives at
`openspec/changes/tenant-data-model-correction/specs/mercurio-contracts/spec.md`
— both reference each other. If you change a field name, update BOTH.

---

## 1. Overview

Mercurio is the CQRS mirror for CRM tenant data. It maintains
read-optimised projections of `personas` and `entidades` so the rest of
the Tecnoinnsoft platform (dashboards, FastAPI services, the SAIlus
gateway) can query tenant identity without round-tripping crm-laravel.

The two flows are:

* **Webhook push** (Contracts A & B). crm-laravel emits a snapshot
  whenever a write commits. The receiver (Mercurio) upserts its
  mirror row keyed on the entity id.
* **Pull projection** (Contract C). When Mercurio needs the deeper
  relation graph (e.g. for a UI that shows a contact's linked
  opportunities), it calls crm-laravel with `?depth=N` to control how
  much graph is embedded in the response.

Both are best-effort + at-least-once. The webhook is the
near-realtime path; the projection is the deep-read path. They are
intentionally orthogonal — the webhook payload does NOT embed deep
relations (it would balloon to N+1-sized bodies), and the projection
endpoint is NOT a write target.

---

## 2. Authentication

All webhook deliveries are signed with HMAC-SHA256 over the **exact
JSON body bytes** sent. The receiver verifies the signature before
trusting the payload.

### Header

```
X-CRM-Signature: sha256=<hex digest>
```

The `sha256=` prefix is mandatory — it lets the receiver disambiguate
algorithm upgrades (sha512, etc.) without a contract bump.

### Secret lookup order

| Source | Where | Notes |
|---|---|---|
| `config('webhook.{prefix}.secret')` | `config/webhook.php` | The dedicated per-flow secret. |
| Elvis fallback to `config('webhook.outbound.secret')` | Same | Only for the `personas_snapshot` and `entidades_snapshot` prefixes — see `CrmWebhookSender::sendRaw()` lines 70-77. |
| `.env` env var | `PERSONA_SNAPSHOT_WEBHOOK_SECRET` or `ENTIDADES_SNAPSHOT_WEBHOOK_SECRET` | Defaults to `WEBHOOK_OUTBOUND_SECRET` if unset. |
| `.env.example` | L90-102 | Documented for operators. |

The fallback only applies to the two CQRS-mirror prefixes. Other
webhook sections (`n8n_pipeline`, the original outbound) keep their
dedicated secrets — a missing secret there is a real misconfiguration,
not a recoverable fallback.

On the Mercurio side the receiver resolves the secret with its own
three-level chain, fail-closed below 16 characters:
`PERSONA_SNAPSHOT_WEBHOOK_SECRET` (or `ENTIDADES_SNAPSHOT_WEBHOOK_SECRET`)
→ `WEBHOOK_OUTBOUND_SECRET` → legacy `MERCURIO_PERSONAS_HOOK_SECRET`.
Both sides must land on the same value or every delivery is refused with
`INVALID_SIGNATURE`.

### Verification snippet (Mercurio side)

```python
import hmac, hashlib

def verify(headers: dict, body: bytes) -> bool:
    expected = "sha256=" + hmac.new(
        key=SECRET.encode(),
        msg=body,
        digestmod=hashlib.sha256,
    ).hexdigest()
    return hmac.compare_digest(expected, headers["X-CRM-Signature"])
```

Use `hmac.compare_digest` (constant-time). Do NOT compare with `==`.

---

## 3. Retry / backoff

Webhooks are dispatched via `App\Infrastructure\Webhook\DispatchOutboundWebhookJob`
(lines 44-86). Queue name: `webhooks`. Behaviour:

| Knob | Value | Where |
|---|---|---|
| `tries` | `3` | `DispatchOutboundWebhookJob::$tries = 3` (line 48) |
| `backoff()` | `[60, 120, 180]` (seconds) | line 59-62 |
| HTTP timeout | `10` seconds | `CrmWebhookSender::sendRaw()` line 86 |
| Queue connection | `database` (per `.env`) | `QUEUE_CONNECTION=database` |

After the 3rd failure the job lands in the `failed_jobs` table with
the original payload + the response body. Operators replay manually
via `php artisan queue:retry <uuid>`.

**What counts as a failure**: HTTP transport failure (timeout, DNS,
connection refused), any non-2xx HTTP status, or a thrown exception
inside the job. Non-2xx responses are NOT swallowed at the
`CrmWebhookSender` layer — they propagate as `RuntimeException` so
the queue worker can retry.

**What is NOT a retry**: the listener itself never throws. The
`IdentitySnapshotEmitter` and `EntidadesSnapshotEmitter` catch every
`Throwable` (R-3) so a misconfigured webhook path can NEVER break
the originating REST write. If the listener catches an exception, the
job is never enqueued and there is nothing to retry — see the
structured log entries `personas_snapshot.listener_failed` /
`entidades_snapshot.listener_failed`.

---

## 4. Replay protection

Both events carry dedup keys so Mercurio can detect duplicate
deliveries. The two contracts use slightly different keys:

| Contract | Idempotency key | Source field |
|---|---|---|
| A `personas.snapshot.sync` | `(persona_id, occurred_at)` | `persona_id` + `occurred_at` |
| B `entidades.snapshot.sync` | `event_id` (UUIDv4) | `event_id` |

Persona's key is the `(id, timestamp)` pair because persona writes are
low-volume (a few per minute). Mercurio upserts on `(persona_id,
occurred_at)` and ignores re-deliveries with the same pair.

Entidad's key is a UUIDv4 because pivot mutations on
`entidad_relacion` can fire multiple events per second, and two
distinct events for the same entity within the same second would
collide on `(id, occurred_at)`. The UUID is stamped by the emitter at
dispatch time (`Str::uuid()` in `EntidadesSnapshotEmitter`).

`occurred_at` is **always** RFC3339 (ISO-8601 with timezone offset),
stamped at dispatch time in the application layer (`now()->toIso8601String()`).
Do NOT parse it as Unix timestamp — use a real ISO-8601 parser.

---

## 5. Kill switches

Operators can pause the webhook flow without redeploying by flipping
an env var. Three switches, one per flow + one global:

| Env var | Default | Effect when `false` | Where |
|---|---|---|---|
| `EMIT_PERSONA_SNAPSHOT_WEBHOOK` | `true` | `IdentitySnapshotEmitter` becomes a no-op, logs `personas_snapshot.skipped`. | `config/webhook.php` line 79. |
| `EMIT_ENTIDADES_SNAPSHOT_WEBHOOK` | `true` | `EntidadesSnapshotEmitter` becomes a no-op, logs `entidades_snapshot.skipped`. | `config/webhook.php` line 111. |
| `EMIT_*_WEBHOOK` (globally) | n/a | No global switch — each flow has its own. To pause ALL outbound webhooks, set both env vars to `false`. | n/a |

There is no global kill switch by design — pausing one flow should
never silently pause another. The `EMIT_*_WEBHOOK` pattern uses the
`filter_var(env('...', true), FILTER_VALIDATE_BOOLEAN)` parser so
`false`, `0`, `no`, `off` all disable the flow.

The skip log shape is stable and grep-friendly:

```json
{
  "message": "personas_snapshot.skipped",
  "context": {
    "persona_id": 123,
    "action": "updated",
    "reason": "disabled"
  }
}
```

`entidades_snapshot.skipped` carries `entidad_id` instead of
`persona_id`.

---

## 6. Contract A - `personas.snapshot.sync`

The persona flow carries the **user identity bundle** - the same payload
`GET /me/identity` serves - because that is what Mercurio's receiver
consumes: it writes `snapshot.email` / `snapshot.nombre` into
`mercurio_personas_snapshot` and `snapshot.apps` / `snapshot.entities` /
`snapshot.permisos` into `mercurio_users_snapshot`.

It is NOT the CRM `personas` table. `origin/main` has no persona-to-entidad
link (the `entidad_persona` pivot and `usuarios.persona_id` belonged to the
abandoned `feat/iter4-persona-tracker` branch and do not exist in the
current schema), and the receiver fails closed with 503 when `entidad_id`
is missing.

### Wire envelope (full)

The body is **flat**: the fields live at the top level. Mercurio's receiver
parses the body as-is and has **no `data` unwrap** - a nested body is
rejected with `INVALID_ACTION`.

```json
{
  "event": "personas.snapshot.sync",
  "action": "updated",
  "persona_id": 42,
  "entidad_id": 2438,
  "occurred_at": "2026-12-11T22:30:00+00:00",
  "event_id": "9d8e0c1a-5b6f-4a7e-8c9d-0e1f2a3b4c5d",
  "snapshot": {
    "email": "ada@example.com",
    "nombre": "Ada Lovelace",
    "identificacion": "",
    "telefono": "",
    "apps": [],
    "entities": [],
    "permisos": []
  }
}
```

### Minimal payload (a user with no apps)

```json
{
  "event": "personas.snapshot.sync",
  "action": "updated",
  "persona_id": 42,
  "entidad_id": 2438,
  "occurred_at": "2026-12-11T22:30:00+00:00",
  "event_id": "0a1b2c3d-4e5f-6789-abcd-ef0123456789",
  "snapshot": {
    "email": "",
    "nombre": "",
    "identificacion": "",
    "telefono": "",
    "apps": [],
    "entities": [],
    "permisos": []
  }
}
```

### Field reference

| Field | Type | Source in crm-laravel | Notes |
|---|---|---|---|
| `event` | string, constant | `IdentitySnapshotEmitter` | Always `personas.snapshot.sync`. |
| `action` | `'updated'` | `IdentitySnapshotEmitter` | The identity bundle is refreshed in place, so the mirror is always an `updated`. |
| `persona_id` | int | `bundle['user']['id']` | The CRM **user** id. `mercurio_personas_snapshot` has `persona_id` as its sole PRIMARY KEY. |
| `entidad_id` | int | `bundle['entities'][0]['id']`, falling back to `bundle['tenants'][0]['id']` | REQUIRED - the receiver derives the tenant from it and fails closed with 503 `TENANT_UNRESOLVABLE` when it is missing. |
| `occurred_at` | RFC3339 string | `now()->toIso8601String()` at dispatch time | |
| `event_id` | UUIDv4 string | `Str::uuid()` at dispatch time | One per dispatch, so a queue retry carries the same id. |
| `snapshot.email` | string | `bundle['user']['email']` | |
| `snapshot.nombre` | string | `bundle['user']['nombre']` | |
| `snapshot.identificacion` | string | - | The bundle carries no such field; always `""`. |
| `snapshot.telefono` | string | - | The bundle carries no such field; always `""`. |
| `snapshot.apps` | array | `bundle['apps']` | `{id, slug, nombre, tipo, auth_type, entidades_count, permisos}` per app. |
| `snapshot.entities` | array | `bundle['entities']` | `{id, nombre, dominio, linea, apps}` per entity. |
| `snapshot.permisos` | array | `bundle['permisos']` | `["*"]` for an admin. |

### What triggers it

`App\Application\UseCases\Me\RefreshUserIdentitySnapshotUseCase::execute()`
calls the emitter right after it writes the user's `user_identity_snapshot`
row. That use case runs from:

1. `php artisan crm:refresh-user-identity-snapshot` (scheduled).
2. `App\Application\UseCases\App\AssignAppToEntidadUseCase::cascade()` - an
   app is assigned to an entity.
3. `App\Application\UseCases\App\RemoveAppFromEntidadUseCase::cascade()` - an
   app is removed from an entity.

Emitter: `App\Infrastructure\Webhook\IdentitySnapshotEmitter::emit()`. It
never throws: a webhook hiccup cannot break the identity refresh.

### One webhook per user, not per entity

`mercurio_personas_snapshot` has `persona_id` as its sole PRIMARY KEY, so a
second webhook for the same user would overwrite the first row instead of
adding one. The user's primary entity (the first one carrying a valid id in
the bundle's own order) represents the row.
---

## 7. Contract B - `entidades.snapshot.sync`

Mirrors Contract A but for entities. Key differences: (a) `event_id` is the
receiver's dedup **PRIMARY KEY**; (b) `snapshot` is the entity projection,
not an identity bundle.

### Event types

| `action` | When | Trigger |
|---|---|---|
| `created` | After the entity row is inserted. | `StoreEntidadUseCase::execute()`. |
| `updated` | After the entity row is updated. | `UpdateEntidadUseCase::execute()`. |
| `deleted` | After the entity is soft-deleted. | `DestroyEntidadUseCase::execute()`. The row survives with every field intact, so the emitter still reads the full pre-delete state. |

### Wire envelope (full)

Flat, same rule as Contract A - the receiver has no `data` unwrap.

```json
{
  "event": "entidades.snapshot.sync",
  "action": "updated",
  "entidad_id": 17,
  "occurred_at": "2026-12-11T22:30:00+00:00",
  "event_id": "1f2e3d4c-5b6a-7980-1234-567890abcdef",
  "snapshot": {
    "id": 17,
    "nombre": "Acme S.A.",
    "nombre_comercial": "Acme",
    "tipo_persona": "Juridica",
    "identificacion": "900123456-7",
    "email_principal": "contacto@acme.test",
    "telefono_principal": "+57-1-555-1234",
    "direccion_principal": "Calle 100 #15-20",
    "dominio": "acme.test",
    "estado": "Activo",
    "is_active": 1,
    "relaciones_count": 0,
    "contactos_count": 12,
    "oportunidades_count": 4,
    "usuarios_count": 5,
    "deleted_at": null
  }
}
```

### Minimal payload (created, fresh entity)

```json
{
  "event": "entidades.snapshot.sync",
  "action": "created",
  "entidad_id": 18,
  "occurred_at": "2026-12-11T22:30:00+00:00",
  "event_id": "fedcba98-7654-3210-1234-567890abcdef",
  "snapshot": {
    "id": 18,
    "nombre": "Marca Nueva",
    "nombre_comercial": null,
    "tipo_persona": "Juridica",
    "identificacion": "900999888-1",
    "email_principal": null,
    "telefono_principal": null,
    "direccion_principal": null,
    "dominio": null,
    "estado": "Activo",
    "is_active": 1,
    "relaciones_count": 0,
    "contactos_count": 0,
    "oportunidades_count": 0,
    "usuarios_count": 0,
    "deleted_at": null
  }
}
```

### `is_active` derivation rule

`entidad.estado` is a business-status enum (`Prospecto`, `Cliente`, `Propia`,
`Activo`), NOT a boolean. The rule is: `is_active` is `1` unless `estado` is
`Prospecto` - a prospect is not yet an active tenant, every other status is
one.

### `estado` travels exactly

`snapshot.estado` carries the business status verbatim. It is NOT derivable
from `snapshot.is_active`: the boolean is `1` for `Activo`, `Cliente` AND
`Propia`, so a receiver that rebuilt the status from it would answer `Activo`
for the house brands (`Propia`) and for every customer (`Cliente`). The two
fields are complementary, not redundant - the status is the exact value and
the boolean is the projection the receiver indexes on.

`estado` is nullable: an entity created without a status pushes an empty
string, and the receiver stores `NULL`.

### Field reference

| Field | Type | Source in crm-laravel | Notes |
|---|---|---|---|
| `event` | string, constant | `EntidadesSnapshotEmitter` | Always `entidades.snapshot.sync`. |
| `action` | `'created' \| 'updated' \| 'deleted'` | The use case that wrote the entity | |
| `entidad_id` | int | `entidad.id` | The receiver also accepts `snapshot.id` as a fallback, but send both. |
| `occurred_at` | RFC3339 string | `now()->toIso8601String()` at dispatch time | |
| `event_id` | UUIDv4 string | `Str::uuid()` at dispatch time | **REQUIRED** - it is the receiver's dedup PRIMARY KEY. A payload without it is rejected. |
| `snapshot.id` | int | `entidad.id` | |
| `snapshot.nombre` | string | `entidad.nombre` | |
| `snapshot.nombre_comercial` | string or null | `entidad.nombre_comercial` | |
| `snapshot.tipo_persona` | `'Natural' \| 'Juridica'` | `entidad.tipo_persona`, normalized | The receiver validates the enum; an unknown or empty value falls back to `Juridica`. |
| `snapshot.identificacion` | string or null | `entidad.identificacion` | |
| `snapshot.email_principal` | string or null | `entidad.email` | |
| `snapshot.telefono_principal` | string or null | `entidad.telefono` | |
| `snapshot.direccion_principal` | string or null | `entidad.direccion` | |
| `snapshot.dominio` | string or null | `entidad.dominio` | |
| `snapshot.estado` | string or null | `entidad.estado` | The business status verbatim (`Activo`, `Cliente`, `Propia`, `Prospecto`). Not derivable from `is_active`. |
| `snapshot.is_active` | 0 or 1 | derived from `entidad.estado` | See the rule above. |
| `snapshot.relaciones_count` | int | - | Always `0`: there is no `relaciones` relation or table in this schema. |
| `snapshot.contactos_count` | int | `Entidad::contactos()` | `hasMany(Contacto, 'entidad_id')`. |
| `snapshot.oportunidades_count` | int | `Entidad::oportunidades()` | `hasMany(Oportunidad, 'entidad_id')`. |
| `snapshot.usuarios_count` | int | `Entidad::usuarios()` | `belongsToMany(Usuario, 'entidad_usuario')`. |
| `snapshot.deleted_at` | RFC3339 string or null | `entidad.deleted_at` | Stamped on the `deleted` action. |

### What triggers it

The three entity use cases call the emitter right after the write:

1. `App\Application\UseCases\Entidad\StoreEntidadUseCase::execute()` -> `created`.
2. `App\Application\UseCases\Entidad\UpdateEntidadUseCase::execute()` -> `updated`.
3. `App\Application\UseCases\Entidad\DestroyEntidadUseCase::execute()` -> `deleted`.

Emitter: `App\Infrastructure\Webhook\EntidadesSnapshotEmitter::emit()`, with
the projection built by
`App\Infrastructure\Webhook\EntidadSnapshotBuilder::build()`. The emitter
never throws: a webhook hiccup cannot break the entity write.

## 8. Contract C — `?depth=1|2|3` API projection

The projection contract is the deep-read path. When Mercurio needs the
deeper relation graph (e.g. "give me this contacto with its linked
persona + entidad snapshots"), it calls crm-laravel with `?depth=N`.

### Query param semantics

| Value | Projection level | What it means |
|---|---|---|
| `1` | **Shallow** | Bare entity. NO side queries, NO eager-loaded relations. Cheapest. For list endpoints. |
| `2` | **Default** | Entity + direct first-degree relations. The canonical detail-endpoint shape. |
| `3` | **Deep** | + nested second-degree relations (e.g. `oportunidad.detalles.producto`, `entidad.direcciones[]`). For webhook-style snapshots and the Mercury mirror. |
| absent / `null` / `''` | **Default (depth=2)** | The default. The canonical detail shape. |
| non-integer (`'abc'`, `'1.5'`) | **Default** | Clamped silently. No 4xx. |
| out-of-range (`0`, `4`, `-1`) | **Default** | Clamped silently. No 4xx. |
| `?depth=99` | **Default** | Clamped silently. The whole point is to be a HINT, not a contract — the projection MUST never return a 4xx because the caller asked for the wrong depth. |

The resolution is centralised in `App\Enums\ProjectionLevel::fromRequest()`
(lines 41-62). It uses `filter_var($raw, FILTER_VALIDATE_INT)` for
sanitization (rejects `"1.5"`, `"abc"`, `"1; DROP TABLE"`).

### Per-resource behaviour

| Resource | Endpoint | Shallow (depth=1) | Default (depth=2) | Deep (depth=3) |
|---|---|---|---|---|
| Persona | `GET /api/v1/personas/{id}` | 7 identity fields. NO `relations`, NO primary email/phone/address. | + `email_principal`, `telefono_principal`, `direccion`, `ciudad`, `pais`, `relations`. | + nested `entidad` snapshot (linked `entidad.nombre` + `identificacion`). |
| Oportunidad | `GET /api/v1/oportunidades/{id}` | Bare row. `entidad_nombre` sentinel `"#{$id}"`. NO `detalles`, NO `valor`. | + `detalles[]`, `valor` (sum of `vr_total`), flat `entidad_nombre` / `entidad_identificacion`. | + nested `entidad` object, `detalles[].producto` nested object. |
| Entidad | `GET /api/v1/entidades/{id}` | 6 identity fields. NO `direccion`/`email`/`telefono`/`dominio`/`ciudad_cod`. NO `cantidad_empleados` / `rut` / `logo` / `estado` / audit stamps. | + the principal-row lookups, + `cantidad_empleados`, `rut`, `logo`, `estado` (derived from pivot), audit stamps, count fields. | + nested `direcciones[]`, `emails[]`, `telefonos[]`, `presenciaOnline[]`, `documentos[]`, `relaciones[]` (full second-degree collections). |
| Seguimiento | `GET /api/v1/seguimientos/{id}` | Bare row. NO `entidad_nombre` / `contacto_nombre` / `oportunidad_codigo` / `autor_nombre`. | + the 4 accessors (resolved via single-row joins when the entity doesn't carry them). | + nested `persona` snapshot, nested `oportunidad` snapshot (incl. `detalles[]`). |
| Contacto | `GET /api/v1/contactos/{id}` | Bare row. NO `entidad_id` lookup, NO `entidad_nombre` accessor. | + `entidad_id` (from `entidad_persona` pivot) + `entidad_nombre`. | + nested `persona` snapshot (with primary email) + nested `entidad` snapshot. |

### What each level eagerly loads

The eager-load pattern at the controller layer (`EntidadController::show`,
`OportunidadController::show`, etc.) is matched to the depth level.
Shallow endpoints skip eager-load entirely (the resource doesn't ask
for relations anyway), Default endpoints load direct relations, Deep
endpoints load second-degree relations. This avoids N+1 in the deep
case and avoids wasted DB roundtrips in the shallow case.

The eager-load decision lives in the controllers, NOT in the
resources, because the resources work against both Eloquent models
(domain entities passed through the use case) and the controller is
where the model-vs-entity decision is made. Resources that don't
find a relation loaded fall back to single-row joins (e.g.
`SeguimientoResource::resolvedEntidadNombre()` lines 88-99).

### Why this exists

Before Commit 6 every endpoint embedded the full relation graph
unconditionally. List endpoints paid for N+1 queries they didn't
need. Deep-read endpoints (the Mercury mirror, the webhook snapshot
generator) wanted more graph than the canonical detail shape
exposed. The `?depth=` param lets Mercurio request exactly the shape
it needs without us inventing a new endpoint per use case.

---

## 9. Local dev / testing

### Pointing Mercurio's webhook URL at a local mock

Use `Http::fake()` in tests — no network round-trip needed:

```php
use Illuminate\Support\Facades\Http;

Http::fake([
    'http://mercurio-fastapi-dev:8000/api/v1/webhook/personas-snapshot' => Http::response(['ok' => true], 200),
    'http://mercurio-fastapi-dev:8000/api/v1/webhook/entidades-snapshot' => Http::response(['ok' => true], 200),
]);
```

The fake applies to ANY URL matching the pattern, so you can use
specific URLs per test. See `tests/Unit/Infrastructure/Webhook/IdentitySnapshotEmitterTest.php`
and `tests/Feature/API/EntidadSnapshotWebhookTest.php` for canonical
examples.

For local dev with a real Mercurio instance pointing at crm-laravel,
override the URL via env:

```bash
# .env (local dev)
PERSONA_SNAPSHOT_WEBHOOK_URL=http://mercurio-fastapi-dev:8000/api/v1/webhook/personas-snapshot
ENTIDADES_SNAPSHOT_WEBHOOK_URL=http://mercurio-fastapi-dev:8000/api/v1/webhook/entidades-snapshot
EMIT_PERSONA_SNAPSHOT_WEBHOOK=true
EMIT_ENTIDADES_SNAPSHOT_WEBHOOK=true
```

### `.env.example` keys

The full set of env vars Mercurio's integration touches (see
`.env.example` lines 85-102):

```bash
# Outbound shared secret (fallback for the two CQRS-mirror flows).
WEBHOOK_OUTBOUND_SECRET=your-webhook-secret-key

# Personas snapshot (Contract A).
EMIT_PERSONA_SNAPSHOT_WEBHOOK=true
PERSONA_SNAPSHOT_WEBHOOK_URL=
PERSONA_SNAPSHOT_WEBHOOK_SECRET=

# Entidades snapshot (Contract B).
EMIT_ENTIDADES_SNAPSHOT_WEBHOOK=true
ENTIDADES_SNAPSHOT_WEBHOOK_URL=
ENTIDADES_SNAPSHOT_WEBHOOK_SECRET=
```

When `*_WEBHOOK_SECRET` is empty, the listener falls back to
`WEBHOOK_OUTBOUND_SECRET`. Operators who want a dedicated secret for
one flow can set just that var.

### Reproducing locally with the crm-laravel queue worker

The webhooks are dispatched onto the `webhooks` queue. Run the worker:

```bash
php artisan queue:work --queue=webhooks --tries=3
```

In production EasyPanel runs this as a daemon process. In local dev
you can run it manually or `composer dev` (which runs
`queue:listen` alongside `artisan serve`).

---

## 10. Known limitations

| Limitation | Workaround | Tracked in |
|---|---|---|
| Webhook payload and deep projection (`?depth=3`) do NOT share a builder. The webhook builds via `EntidadSnapshotBuilder` (a flat projection), the deep resource builds via `EntidadResource::toArray()` at depth 3 (a nested projection). They can drift if you add a field to one but not the other. | Document both shapes side-by-side (this file). Add a parity test if drift becomes a recurring bug. | n/a |
| Inversion paths (e.g. `StorePersonaUseCase::createEntidadForNaturalPersona`) intentionally emit TWICE for the persona flow if they ALSO write to the entidad via raw SQL — once from the use case, once from the `EntidadRelacionObserver` if the observer is later extended to entidades themselves. Currently the observer is scoped to `entidad_relacion` only, so the inversion path emits once per write target. | The UUIDv4 `event_id` makes accidental double-emits safe (Mercurio dedups). | n/a |
| The `personas.snapshot.sync` event_id was added in Commit 7 to match the entidad flow. Older receivers (Mercurio pre-v0.4) may not expect it. | Treat `event_id` as optional in Mercurio. v0.4+ reads it; older versions ignore it. | n/a |
| The deep projection at `?depth=3` for `Entidad` issues 6 separate collection queries (direcciones, emails, telefonos, presenciaOnline, documentos, relaciones). For an entity with thousands of rows in any of these collections, the response can balloon. | Document the cap. Add `LIMIT 1000` per collection if it becomes a problem in production. | n/a |
| The `dispatchWebhook($result, 'entidad.created', [...])` call in `EntidadController::store` is a SEPARATE webhook (the legacy flat envelope from `CrmWebhookSender::send`, NOT the snapshot emitter). This is the `n8n` / pipeline-etapa style outbound webhook — different secret, different config prefix. | Don't confuse the two. The snapshot emitter is the new Mercury flow; the legacy `dispatchWebhook` is for n8n. | n/a |
| `EntidadRelacionObserver::updated()` only emits when `effective_to` was changed. Pure audit-stamp advances (`created_by`, `updated_by`) are silent. | Don't expect every `entidad_relacion` write to emit. | See Commit 7 docs (`FIXUP-PENDING.md` Commit 7 section). |
| `Persona::getTipoPersonaAttribute()` reads from the linked `entidad.tipo_persona`. Unbound personas default to `'Natural'`. If you need to distinguish "explicitly Natural" from "unbound Natural", you have to inspect the underlying relation — there's no separate flag. | Add an `entidad_id` non-null check at the receiver if you need the distinction. | n/a |

---

## 11. Contract D — `GET /api/v1/apps/sso-eligible`

The SSO catalog read path. Mercurio's `SsoController` (Janus SSO
launch, Fase C) calls this endpoint to render the AppCard grid —
each row corresponds to one SSO destination the user can launch
into. Pre-launch Mercurio would 404 against `/apps/*` (the CRUD
surface in `Docs/openspec/specs/apps-debt.md`); this contract
ships the minimum surface Mercurio needs for launch, before the
full CRUD backlog is picked up.

### Endpoint

| | |
|---|---|
| Method | `GET` |
| Path | `/api/v1/apps/sso-eligible` |
| Auth | `X-API-Key` header (validated by `ValidateApiKeyMiddleware`) |
| Throttle | `60/min` per API key (Laravel `throttle:60,1`) |
| Body | none |
| Query params | none today; reserved `?slug=<mixed-case>` future filter (see below) |

### Filter logic

| Predicate | Source |
|---|---|
| `apps.activo = true` | `apps.activo` (boolean column) |
| `apps.sso_enabled = true` | `apps.sso_enabled` (boolean column, default `true`) |
| Slug canonicalisation | `apps.slug` is always lowercase — the migration `2026_09_11_120000_extend_apps_with_sso_fields_and_lowercase_slugs.php` ran `UPDATE apps SET slug = LOWER(slug)` on up. Any pre-existing mixed-case row (`Vesta`, `Tempus`) was flipped in place. |
| Result ordering | `ORDER BY nombre ASC` (alphabetical by display name) |

### Response 200

```json
{
  "success": true,
  "message": "Lista de apps con SSO habilitado.",
  "data": [
    {
      "slug": "concordia",
      "nombre": "Concordia",
      "launch_url": "https://concordia.tecnoinnsoft.com",
      "sso_enabled": true,
      "tipo": "external",
      "descripcion": "Gestión de hábitos saludables."
    },
    {
      "slug": "fama",
      "nombre": "Marketing Manager",
      "launch_url": "https://dashboard.tecnoinnsoft.com",
      "sso_enabled": true,
      "tipo": "internal",
      "descripcion": "Gestión de campañas y embudos de marketing."
    },
    {
      "slug": "minerva",
      "nombre": "Minerva",
      "launch_url": "https://crm.tecnoinnsoft.com",
      "sso_enabled": true,
      "tipo": "internal",
      "descripcion": "CRM-ERP fuente de verdad principal del ecosistema Tecnoinnsoft."
    },
    {
      "slug": "safe-health",
      "nombre": "safe-health",
      "launch_url": "https://safe-health.tecnoinnsoft.com",
      "sso_enabled": true,
      "tipo": "external",
      "descripcion": "Reemplaza el brand legacy \"des Seguridad\". Plataforma de salud ocupacional, formación SST, y monitoreo psicosocial."
    },
    {
      "slug": "tis",
      "nombre": "TIS",
      "launch_url": "https://tis.tecnoinnsoft.com",
      "sso_enabled": true,
      "tipo": "external",
      "descripcion": "Reemplaza el brand legacy \"Tecnoinnsoft\". Sitio corporativo + plataforma de software."
    },
    {
      "slug": "vesta",
      "nombre": "Vesta",
      "launch_url": null,
      "sso_enabled": true,
      "tipo": "external",
      "descripcion": "Asistencia BRP"
    }
  ]
}
```

### Response 401

Missing or invalid `X-API-Key`:

```json
{ "valid": false, "error": "API key no proporcionada" }
```

The 401 envelope is the SAME shape used by
`GET /api/v1/auth/validate-key` (line 121-124 of
`app/Http/Controllers/API/AuthController.php`). Mercurio's existing
X-API-Key error path already handles it.

### Field semantics

| Field | Type | Source | Notes |
|---|---|---|---|
| `slug` | string, lowercase | `apps.slug` | Canonical form. Pre-launch data was mixed-case; the migration flipped it. Always trust this value — never the request's input slug. |
| `nombre` | string | `apps.nombre` | Display name. May contain spaces or capitals (e.g. `"Marketing Manager"`). |
| `launch_url` | string or null | `apps.launch_url` (nullable) | The URL Mercurio should redirect to. `null` for `vesta` — the BRP backend is still in-process; the redirect is not yet reachable. |
| `sso_enabled` | bool | `apps.sso_enabled` | Echoed back for completeness; the endpoint already filters on it, so every row returns `true`. |
| `tipo` | `'internal' \| 'external' \| 'customer'` | `apps.tipo` enum | Useful for UI grouping. |
| `descripcion` | string or null | `apps.descripcion` | Optional short blurb for tooltips. |

### Seed-to-prod mapping (6 SSO destinations)

The migration backfills `launch_url` for the 4 pre-existing destinations;
the seeder ships the 2 new ones (`safe-health`, `tis`) with their URLs
inline. `vesta` deliberately stays `null` per coord doc §3.

| `slug` | `nombre` | `launch_url` | `sso_enabled` | Source |
|---|---|---|---|---|
| `fama` | Marketing Manager | `https://dashboard.tecnoinnsoft.com` | `true` | Migration backfill |
| `minerva` | Minerva | `https://crm.tecnoinnsoft.com` | `true` | Migration backfill |
| `concordia` | Concordia | `https://concordia.tecnoinnsoft.com` | `true` | Migration backfill |
| `vesta` | Vesta | `null` (BRP in-process) | `true` | Migration backfill (explicit NULL) |
| `safe-health` | safe-health | `https://safe-health.tecnoinnsoft.com` | `true` | Seeder inline |
| `tis` | TIS | `https://tis.tecnoinnsoft.com` | `true` | Seeder inline |

### Reserved future filter — `?slug=<mixed-case>`

NOT implemented today. When added it should resolve the canonical
row via case-insensitive lookup:

```sql
SELECT ... FROM apps WHERE LOWER(slug) = LOWER(?) AND activo = 1 AND sso_enabled = 1
```

…and emit the canonical lowercase `slug` in the response. This
matters because Janus may send `'Tis'` while the DB stores `'tis'`
— the case-insensitive match is the only way to make the lookup
robust against mixed-case input without exposing a `slug_aliases`
column.

### What triggers it

None — this is a synchronous read endpoint. The contract is
pull-only; crm-laravel does not push SSO catalog changes back to
Mercurio. If a future use case needs real-time propagation, add a
new contract (e.g. `apps.snapshot.sync`) mirroring the pattern in
Contracts A and B.

### Known limitations

| Limitation | Workaround | Tracked in |
|---|---|---|
| The endpoint does NOT include any kind of permissioning — every authenticated X-API-Key caller sees the full catalog. | If Mercurio later needs per-org filtering (e.g. only the apps a given entidad is contracted for), add `?entidad_id=` and join against `app_entidad`. | n/a |
| No caching layer in front of this endpoint — every call hits MariaDB. | The dataset is small (10–20 rows) so the cost is negligible; if it becomes hot, add a 60s Redis cache keyed on the API key hash. | n/a |
| `launch_url` is stored in plaintext. If it ever carries a secret (it doesn't today), it must move to `vault`. | Don't put secrets in `launch_url`. | n/a |
| The endpoint does not include a `permissions` or `roles` array per app — that's owned by `GET /api/v1/auth/roles` (separate endpoint). | If the UI needs both, call this endpoint and `auth/roles` separately. | n/a |

---

## Cross-references

- OpenSpec mirror (formal spec format): `openspec/changes/tenant-data-model-correction/specs/mercurio-contracts/spec.md`
- Code anchors:
  - Persona emitter: `app/Infrastructure/Webhook/IdentitySnapshotEmitter.php`
  - Entidad emitter: `app/Infrastructure/Webhook/EntidadesSnapshotEmitter.php`
  - Snapshot builder (entidad): `app/Infrastructure/Webhook/EntidadSnapshotBuilder.php`
  - Webhook transport: `app/Infrastructure/Webhook/{CrmWebhookSender,DispatchOutboundWebhookJob}.php`
  - Triggers (persona): `app/Application/UseCases/Me/RefreshUserIdentitySnapshotUseCase.php`
  - Triggers (entidad): `app/Application/UseCases/Entidad/{Store,Update,Destroy}EntidadUseCase.php`
  - Config: `config/webhook.php`
  - Projection enum: `app/Enums/ProjectionLevel.php`
  - Depth-aware resources: `app/Http/Resources/{BaseResource,PersonaResource,OportunidadResource,EntidadResource,SeguimientoResource,ContactoResource}.php`
  - Test patterns: `tests/Unit/Infrastructure/Webhook/{IdentitySnapshotEmitterTest,CrmWebhookSenderRawTest}.php`, `tests/Feature/{API/EntidadSnapshotWebhookTest,Me/IdentitySnapshotWebhookTest}.php`

## Change log

| Date | Change | Author |
|---|---|---|
| 2026-09-09 | Initial version (Consolidates Commits 5.5 / 6 / 7 / 8 of `tenant-data-model-correction`). | CRM team. |
| 2026-09-11 | Adds Contract D (`apps/sso-eligible`) for the Janus SSO launch. Schema: `apps` extended with `launch_url` + `sso_enabled`; 2 new apps seeded (`safe-health`, `tis`); slug canonicalised to lowercase. | CRM team. |
| 2026-09-12 | `multi-tenant-persona` PR-6 + PR-9 reconciliation. Contract A: `data.entidad_id` added as a top-level field (resolved pivot → legacy FK → `null`). Contract B: `data.tenant_scope: 'entidad'` added as a constant field for cross-snapshot symmetry. Closes R-2 (HIGH) wire-envelope doc-drift. | CRM team. |
| 2026-12-14 | Contract B gains `snapshot.estado` (the business status verbatim). Mercurio's directory endpoint (`GET /api/v1/crm/entidades`) reads the entity mirror, and the mirror only carried `is_active`, a lossy projection: `Cliente` and `Propia` both collapsed to `Activo`. The field is additive: a receiver that does not know it ignores it. | CRM team + Mercurio. |
| 2026-12-11 | **Contracts A and B re-specified to the flat wire body** and implemented on `origin/main` (the emitters had never landed). The nested `{event, timestamp, data:{...}}` envelope was never implemented on either side and Mercurio's receiver has no `data` unwrap. Contract A now carries the user identity bundle (not the CRM `personas` table) and fires from the identity refresh; Contract B carries the entity projection and fires from the three entity use cases. `tenant_scope` dropped (not read by the receiver). Canonical receiver paths confirmed as `/api/v1/webhook/...`; the `/api/webhook/...` alias was removed after 2026-09-24. | CRM team + Mercurio. |
