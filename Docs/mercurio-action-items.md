# Cross-Repo Action Items — `mercurio` side

**Date:** 2026-10-14
**Author:** crm-laravel team (post-incident review, second pass)
**Related:** `janus-apps-canonicalization` change (`micro-saas-hub/openspec/changes/janus-apps-canonicalization/`)
**Severity:** P1 — janus dashboard shows `apps=[]` and `tenants=[]` for the admin user. **Deploy of minerva is for 2026-10-16 (pasado mañana from 2026-10-14). Mitigations on mercurio must ship BEFORE then.**

---

## Executive summary

crm-laravel side is ready and **already deployed to `origin/main`**:

| Commit | Purpose |
|---|---|
| `9e4273d` | skip `app.upserted` events with no consumer |
| `f164789` | spread payload at top-level, env>config for secret, withBody instead of post-with-array |
| `08ef5b6` | `ValidateApiKeyUseCase` accepts any non-Inactivo entity |
| `23e702d` | dispatch T1.2 E7 user.updated post-seed |
| `9c7b0eb` | HTTP-level smoke test for `/me/identity` |
| `dfbe7f3` | 11 canonical apps + 22 pivots + 11 admin perms + webhook outbox |

We also did a **manual SQL fix** to populate `mercurio_users_snapshot` for `admin@tecnoinnsoft.dev` so the janus login works right now. But the real fix is on the mercurio side. Until these land, the snapshot will go stale again at the next refresh cycle.

This file replaces the previous draft. The previous draft's **Bug B "list_users is missing"** was incorrect — `list_users` exists, it just fails upstream. The mitigation `_filter_assignment_apps` is ineffective because **minerva never emits `relationship_type`** (verified against the live `GetMyIdentityUseCase` payload — see Bug F).

---

## Bug A — Service-account user does not exist in crm-laravel

**Status (2026-10-14): implemented as Option A2 workaround in mercurio's `docker-compose.dev.yml`** (per the team's preference — see *Status* note at the bottom). Trade-off: shares the admin's session audit log until crm-laravel implements A1.


### Symptom
```
INFO:httpx:HTTP Request: POST http://minerva-backend/api/v1/auth/token-exchange "HTTP/1.1" 401 Unauthorized
WARNING:services.crm_client:crm_list_users_token_unavailable returning_empty
```

### Root cause
`crm_client.py::list_users` → `_get_service_account_token` POSTs to `/api/v1/auth/token-exchange` with credentials:
- email: `mercurio-sync@mercurio.dev` (per code comment line 1932)
- password: `CRM_SERVICE_ACCOUNT_PASSWORD` env var (default `mercurio-sync-dev-secret`)

That user **does not exist** in crm-laravel. The `BrandPermissionsSeeder` only creates 5 users (admin@tecnoinnsoft.dev + 4 comerciales). Without the user, every token mint returns 401, and `list_users` returns `[]`.

### Required fix (any of these works)

**A1 — Create the service-account user in crm-laravel** (recommended — keeps the existing contract):
- Add a migration/seeder that creates a user with email `mercurio-sync@mercurio.dev`, rol_id=1, password=whatever `CRM_SERVICE_ACCOUNT_PASSWORD` is set to (currently `mercurio-sync-dev-secret`).
- Estado: `'Activo'` (works thanks to commit `08ef5b6` which loosened the filter to `!= Inactivo`).
- The user does NOT need `apps`/`entities`/`permissions` rows — those are read fresh on every call.

**A2 — Use an existing user's credentials** (faster, but shares session audit log):
- Set `CRM_SERVICE_ACCOUNT_EMAIL=admin@tecnoinnsoft.dev` (or any existing user).

**A3 — Skip the token-exchange flow** (cleanest from a security POV):
- Use a long-lived Sanctum token via `Authorization: Bearer <token>` directly, skipping `/auth/token-exchange`. The existing `CRM_API_TOKEN` env var in mercurio is designed for this.

### Acceptance
- `crm_list_users_token_unavailable` warning NOT present in mercurio logs
- Token cached in Redis at `mercurio:crm:service-account-token`
- `crm_client.list_users` returns a non-empty list

---

## Bug B — `/admin/users/snapshot` endpoint does not exist in crm-laravel

### Symptom
If Bug A is fixed, `crm_client.list_users` will mint a token successfully but then 404 when calling `GET /admin/users/snapshot`. **Verified: that endpoint is not registered in `routes/api.php`.**

### Root cause
`crm_client.py::list_users` (line 1932) says:
> "CRM contract (handoff doc Paso 2.1): GET /admin/users/snapshot — all users in one shot (no pagination). Auth: `Authorization: Bearer <sanctum-token>` from the service account."

But crm-laravel does not implement that endpoint. Closest ones:
- `GET /api/v1/auth/validate-key` (per-entity, X-API-Key auth)
- `GET /api/v1/me/identity` (per-user, Sanctum auth)

No admin endpoint that returns all users + their apps/entities/permissions in one shot.

### Required fix

**B1 (crm-laravel side — separate change in crm-laravel repo)**:
Add `GET /api/v1/admin/users/snapshot` that:
- Auth: `auth:sanctum` (Bearer token)
- Permission: `rol_id=1` (SuperAdmin) OR a dedicated `mercurio-sync` rol
- Response: `{success: true, data: [{id, email, name, estado, rol_id, apps, entities, permissions}, ...]}`
- `apps` is a JSON array of `{id, slug, nombre, tipo, auth_type, entidades_count, permisos}` — **this is the EXACT shape `GetMyIdentityUseCase` returns for the admin user (verified live, see Bug F)**
- `entities` is a JSON array of `{id, nombre}` (from `entidad_usuario` join)
- `permissions` is a JSON array of vista strings
- No pagination — one big list
- The existing `GetMyIdentityUseCase` is the template; generalize it to take a `$userId` instead of "me" and reuse the bundle shape.

crm-laravel team will implement this. Open a new change in `micro-saas-hub/openspec/` to track it.

**B2 (mercurio side — defensive, while waiting for B1)**:
Comment out the `list_users` call in `SnapshotRefresher._fetch_users` so it doesn't 404 every 60s. Or wrap it in a try/except that catches 404 and logs `crm_list_users_endpoint_missing`.

### Acceptance
- `GET /admin/users/snapshot` returns 200 with non-empty `data` (once B1 is implemented)
- mercurio logs do not show 404s from `/admin/users/snapshot`

---

## Bug F — `apps=[]` from crm-laravel passes through `_filter_assignment_apps` unchanged (the real risk)

### Symptom
Once B1 lands and `crm_client.list_users` starts returning real data, **a user with `apps=[]` from crm-laravel will be persisted to the snapshot as `apps="[]"`** — overwriting whatever good bundle was there before. janus then renders 0 cards for that user.

### Root cause (verified live)
The defensive layer in `snapshot_refresher.py:85-99` is:
```python
_EXCLUDED_RELATIONSHIP_TYPES = frozenset({"assignment"})

def _filter_assignment_apps(apps: Any) -> Any:
    if not isinstance(apps, list):
        return apps
    return [
        a for a in apps
        if not (
            isinstance(a, dict)
            and a.get("relationship_type") in _EXCLUDED_RELATIONSHIP_TYPES
        )
    ]
```

**The comment says**: "Per janus-apps-canonicalization D-D3: the projection that builds mercurio_users_snapshot filters WHERE relationship_type != 'assignment'. **Minerva filters upstream too**; this is the defensive layer at Mercurio."

**Reality check against live minerva**: ran `GetMyIdentityUseCase::execute(5)` against the admin user. Payload is:

```json
{
  "user": {"id":5,"nombre":"Admin Principal","email":"admin@tecnoinnsoft.dev","rol_id":1,"rol_nombre":"SuperAdmin","estado":"Activo"},
  "rol": {"id":1,"nombre":"SuperAdmin"},
  "apps": [
    {"id":1,"slug":"concordia","nombre":"Concordia","tipo":"internal","auth_type":"sanctum","entidades_count":2,"permisos":["*"]},
    /* ... 10 more, NO relationship_type field */
  ],
  "entities": [
    {"id":2438,"nombre":"Deseguridad.net"},
    {"id":128,"nombre":"Tecnoinnsoft SAS BIC"}
  ]
}
```

**Findings**:
- `apps[0]` keys: `id, slug, nombre, tipo, auth_type, entidades_count, permisos` — **NO `relationship_type`**
- `entities[0]` keys: `id, nombre` — **NO `relationship_type`**
- Confirmed for ALL 11 apps and ALL 2 entities in the payload: **no `relationship_type` field exists anywhere**

The "minerva filters upstream too" claim is **NOT implemented**. The `_filter_assignment_apps` mitigation is therefore a no-op — it filters by a field that never appears.

### How the admin is modeled in crm-laravel

Verified directly from the DB:
- `usuario_app_permisos` table: 11 rows for admin (one per canonical app), all with `vista='*'`
- `entidad_usuario` table: 2 rows (entidad_id 128 Tecnoinnsoft + 2438 Deseguridad)
- `apps` table: 11 active rows, no `relationship_type` column exists

**The model has no concept of "assignment vs direct"**. Apps are linked to users via `usuario_app_permisos` (scoped vista strings), and to entities via `app_entidad`. The crm-laravel `apps` table schema is:

```
id, slug, nombre, tipo, auth_type, activo, descripcion, created_at, updated_at, deleted_at, replaced_by
```

No `relationship_type` field. Adding one would mean a schema migration AND changing `GetMyIdentityUseCase` to emit it AND updating `user_identity_snapshot` storage. **This is a contract change — not happening for the 2026-10-16 deploy.**

### Same risk for entities (tenants)
If a user has no direct entity links (e.g., a fresh user), `entidad_usuario` returns `[]`, and `GetMyIdentityUseCase` will return `entities=[]`. The `_filter_assignment_apps` doesn't help. Snapshot persists `entities=[]`. janus shows 0 tenants.

### Required fix — Option B1 (defensive, 100% mercurio-side)

Since crm-laravel won't emit `relationship_type` before the 2026-10-16 deploy, the only safe place to add a guard is in mercurio. **Assume `apps=[]` for a SuperAdmin is always a bug; preserve the previous snapshot row.**

#### Implementation patch

In `services/db/snapshot_refresher.py`, add (or modify) the row-builder to **skip the UPSERT when the incoming data is suspicious-empty**:

```python
# services/db/snapshot_refresher.py

# Per janus-apps-canonicalization D-D3 follow-up (2026-10-14, crm-laravel
# team): crm-laravel's contract (GetMyIdentityUseCase payload) does NOT
# emit a `relationship_type` field on apps or entities, so the
# _filter_assignment_apps filter is ineffective against upstream bugs.
# Instead we add a hard-skip when a SuperAdmin comes back with apps=[]
# (always a bug) and a soft WARNING for any user with apps=[].

import logging
logger = logging.getLogger(__name__)


def _should_skip_empty_superadmin(user: Dict[str, Any]) -> bool:
    """Return True if a SuperAdmin (rol_id=1) has no apps — always a bug.

    Every SuperAdmin must have at least the wildcard '*' permission for
    all active apps (per BrandPermissionsSeeder + the cross-repo
    janus-apps-canonicalization spec). An empty apps[] for rol_id=1 is
    either a stale snapshot, a failed upstream call, or a real
    misconfiguration. In all three cases, preserving the previous
    snapshot row is safer than overwriting with an empty bundle that
    will break the janus dashboard.
    """
    return bool(user.get("rol_id") == 1 and not (user.get("apps") or []))


# Inside the per-user loop in refresh() (or wherever the row is built
# before the UPSERT):

def _process_user_for_snapshot(self, user: Dict[str, Any]) -> Optional[Dict[str, Any]]:
    """Build the UPSERT row, or return None to skip this user.

    None is returned when the upstream data is suspicious-empty for a
    SuperAdmin. The previous snapshot row is preserved; the next
    refresh cycle (60s) will retry.
    """
    user_id = user.get("id")
    if _should_skip_empty_superadmin(user):
        logger.warning(
            "snapshot_refresh_skipped_suspicious_empty_superadmin "
            "user_id=%s email=%s reason=apps_empty_for_rol_1",
            user_id, user.get("email"),
        )
        return None

    # Soft warning for any user with apps=[]: could be legit (new user
    # not yet granted access) or could be a bug. Don't block the
    # UPSERT, but make it visible for the next morning review.
    if not (user.get("apps") or []):
        logger.warning(
            "snapshot_refresh_suspicious_empty "
            "user_id=%s email=%s rol_id=%s reason=apps_empty",
            user_id, user.get("email"), user.get("rol_id"),
        )

    # ... existing row-build + UPSERT logic continues here ...
    return self._build_row(user)  # whatever the existing code does
```

Then in the calling loop:

```python
skipped_superadmins = 0
for user in users:
    row = self._process_user_for_snapshot(user)
    if row is None:
        skipped_superadmins += 1
        continue
    # existing UPSERT logic ...
```

And in the metrics / log summary at the end of `refresh()`:

```python
result = {
    "user_id": ...,
    "invalidated": ...,
    "refreshed": ...,
    "error": ...,
    "upserted": N,
    "skipped_superadmins": skipped_superadmins,  # NEW
}
```

### Acceptance
- A SuperAdmin whose upstream `apps=[]` is **NOT** UPSERTed. Previous snapshot row preserved.
- A WARNING log appears: `snapshot_refresh_skipped_suspicious_empty_superadmin user_id=… email=… reason=apps_empty_for_rol_1`
- For non-SuperAdmin users with `apps=[]`: UPSERT proceeds (preserve current behavior) but emits a soft WARNING.

### Why this is safer than the current code
- **Current behavior**: every 60s, mercurio overwrites the snapshot with whatever crm-laravel returns — including `apps=[]` if there's a bug or transient failure upstream. Result: janus goes dark.
- **With B1**: when crm-laravel returns `apps=[]` for a SuperAdmin (which is always a bug), mercurio keeps the last good bundle. janus keeps showing cards. Ops gets a clear WARNING in the morning review.
- **The cost is one stale bundle (≤ 60s old)** in the rare case of a real bug, vs. **a totally dark janus dashboard for hours** in the current code. Clear win.

### What if minerva later emits `relationship_type`?
When/if crm-laravel adds `relationship_type` to the payload and the upstream filter becomes effective, **remove the B1 hard-skip**. The soft WARNING for `apps=[]` (any rol) is still useful as observability.

---

## Bug C — `app.upserted` events have no consumer in mercurio

### Symptom
crm-laravel dispatches 11 `app.upserted` events every seed run. Each one currently fails 404 because no endpoint in mercurio matches it.

### Workaround in place
crm-laravel commit `9e4273d` skips `app.upserted` and `app.deleted` events in `ProcessWebhookOutbox` (deletes them from outbox instead of attempting delivery). Remove this filter when the consumer lands.

### Required fix
Add `POST /api/v1/webhook/app-upserted` in `routers/crm_webhook.py`, mirroring `/user-updated`:
- HMAC-SHA256 signature via `X-CRM-Signature` (reuse `_verify_hmac`)
- Body shape: `{event: 'app.upserted', timestamp, slug, nombre}`
- Action: invalidate the apps catalog cache (or refresh the manifest) so janus sees the new app without waiting for a periodic reload
- Always return 200 on a successful HMAC (fail-soft)

### Acceptance
- `POST /api/v1/webhook/app-upserted` with valid HMAC returns 200
- janus manifest reflects the new app without manual intervention
- The crm-laravel `app.upserted` filter in `ProcessWebhookOutbox` can be safely removed

---

## Bug D — `ADMIN_API_KEY` not configured in mercurio container

### Symptom
```
curl -X POST http://localhost:8000/api/admin/mercurio/snapshot-force-refresh?user_id=5 \
     -H "X-Admin-API-Key: dev-crm-key"
→ {"detail":"Invalid or expired API Key"} HTTP 401
```

### Root cause
`config/__init__.py`:
```python
self.ADMIN_API_KEY = os.getenv("ADMIN_API_KEY", "")
```
The `mercurio-fastapi-dev` container has no `ADMIN_API_KEY` set, so the value is `""` and every admin endpoint returns 401.

### Required fix
Add to the mercurio container env (via `docker-compose.dev.yml`):
```yaml
environment:
  ADMIN_API_KEY: <long-random-secret-shared-with-crm-laravel-and-janus>
```
Same key in crm-laravel `.env` as `MERCURIO_ADMIN_API_KEY` and in janus config.

### Acceptance
- `POST /api/admin/mercurio/snapshot-force-refresh?user_id=5` with correct `X-Admin-API-Key` returns 200
- Response shows `refreshed: true, upserted: N` (N > 0, not 0)

---

## Timeline (CRITICAL)

| When | What |
|---|---|
| **2026-10-14 (today)** | crm-laravel side deployed. This file sent to mercurio team. |
| **2026-10-15 (tomorrow)** | mercurio side must merge: Bug A (service user) + Bug B workaround (comment out list_users) + **Bug F (B1 hard-skip)** + Bug D (ADMIN_API_KEY) |
| **2026-10-16 (pasado mañana)** | minerva deploys to prod. Service-account auth path is exercised for the first time end-to-end. If B1 isn't in, the snapshot will go `apps=[]` for the admin within 60s. |

**The B1 hard-skip is the highest-leverage change**: it's ~15 lines of Python, has no external dependencies, and prevents the exact failure mode the deploy will trigger.

---

## Verification matrix (after all fixes)

| Check | Expected |
|---|---|
| `crm_list_users_token_unavailable` in mercurio logs | NOT present |
| `GET /admin/users/snapshot` returns 200 with non-empty `data` | Yes (after B1 in crm-laravel) |
| `mercurio_users_snapshot.apps` for SuperAdmin stays non-empty | Yes (B1 prevents overwriting with `[]`) |
| `mercurio_users_snapshot.synced_at` updates every ~60s | Yes (for non-SuperAdmin) |
| `snapshot_refresh_skipped_suspicious_empty_superadmin` warning fires when minerva returns `apps=[]` for rol_id=1 | Yes |
| `POST /api/v1/webhook/app-upserted` with valid HMAC | 200 |
| `POST /api/admin/mercurio/snapshot-force-refresh?user_id=5` with valid `X-Admin-API-Key` | 200 with `upserted: 11` |
| janus dashboard shows 11 cards after admin login | Yes |

---

## Status (2026-10-14, post-fix)

All four action items have been addressed in mercurio:

| Item | Status | Implementation |
|---|---|---|
| Bug F (hard-skip SuperAdmin apps=[]) | ✅ Done | `snapshot_refresher.py:175-276` with `_should_skip_empty_superadmin()` + WARNING log + `skipped_superadmins` counter. Covers both the 60s loop and the webhook path (since `on_user_update_webhook` also calls `refresh()`), so a `crm:reset --force` cannot escape. |
| Bug A (service user or alternative) | ✅ Option A2 (alternative) | `docker-compose.dev.yml:60-61` sets `CRM_SERVICE_ACCOUNT_EMAIL=admin@tecnoinnsoft.dev` with a password placeholder. A1 was skipped because creating `mercurio-sync@mercurio.dev` requires changes in crm-laravel (out of mercurio's scope). Trade-off: shares the admin's session audit log until crm-laravel implements A1. |
| Bug B (workaround 404) | ✅ Option B2 (observability) | `crm_client.py:1986-2000` logs `crm_list_users_endpoint_missing` when minerva returns 404 from `/admin/users/snapshot`. Return value is unchanged (still `[]`) so the refresh loop stays clean. |
| Bug D (ADMIN_API_KEY) | ✅ Already in place | `docker-compose.dev.yml:94` has `ADMIN_API_KEY=dev-admin-key`. No change required. |

### Caveat for the mercurio team

The current Bug A implementation is **A2 (shared admin credentials)**, not **A1 (dedicated service user)**. This is operational but not ideal: the admin's password is now a shared secret between crm-laravel and mercurio. **Recommended follow-up**: crm-laravel creates `mercurio-sync@mercurio.dev` with a dedicated rol (e.g. `mercurio-sync`) and mercurio switches to using that user. Until then, rotate the admin password with that shared-secret risk in mind.

---

## Pointers

- crm-laravel commits (all on `main` of `tisals/crm-laravel`): `9e4273d`, `f164789`, `08ef5b6`, `23e702d`, `9c7b0eb`, `dfbe7f3`
- crm-laravel: `D:\sitios desarrollo\Minerva\crm-laravel\app\Application\UseCases\GetMyIdentityUseCase.php` (template for the new `/admin/users/snapshot` endpoint)
- crm-laravel: `D:\sitios desarrollo\Minerva\crm-laravel\app\Application\UseCases\ValidateApiKeyUseCase.php` (commit `08ef5b6` — filter `!= Inactivo`)
- mercurio: `D:\sitios desarrollo\mercury\fastapi-backend\services\crm_client.py` (line 1932 for `list_users`)
- mercurio: `D:\sitios desarrollo\mercury\fastapi-backend\services\db\snapshot_refresher.py` (lines 70-99 for `_filter_assignment_apps`; main loop in `refresh()`)
- mercurio: `D:\sitios desarrollo\mercury\fastapi-backend\routers\crm_webhook.py` (existing `/user-updated` template for the new `/app-upserted`)
- mercurio: `D:\sitios desarrollo\mercury\fastapi-backend\config\__init__.py` (`ADMIN_API_KEY` env var)
- Spec: `D:\sitios desarrollo\micro-saas-hub\openspec\changes\janus-apps-canonicalization\`
- Change archived at: `D:\sitios desarrollo\micro-saas-hub\openspec\specs\janus-apps-canonicalization\`
