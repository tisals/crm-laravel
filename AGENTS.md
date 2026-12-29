# AGENTS.md — CRM Laravel (Tecnoinnsoft)

High-signal context for agents working in this repo. If a fact is obvious from filenames or standard Laravel docs, it is omitted.

## What this repo actually is

API-first CRM backend for Tecnoinnsoft. Receives webhook registrations from a diagnostic tool, stores contacts / organizations, manages service licenses, and sends HTML email reports. Designed to be consumed by a separate FastAPI frontend service.

## Stack (verified from manifests)

- **Backend**: Laravel 12.x, PHP ^8.2
- **API Auth**: Laravel Sanctum ^4.3 (token-based, not session-based)
- **Frontend**: Minimal Blade welcome page only (no SPA). Vite 7 + Tailwind CSS 4 + Axios
- **Database**: SQLite in local dev (`database.sqlite`); MariaDB in staging / production
- **Mail**: `log` driver default; `RegistrationReport` mailable sends diagnostic HTML emails (not PDFs)
- **Queue / Cache / Session**: All default to `database` driver
- **Locale**: `es` (Spanish); Faker locale `es_ES`

## ⚠️ El `environment:` del compose PISA al `.env` (dos veces, la misma)

Las variables de entorno del compose **ganan** sobre el archivo `.env` que el
contenedor monta. Cambiar el `.env` y esperar que el contenedor lo tome es
FALSO: el valor del compose sigue mandando.

- **CRM**: el compose declaraba `DB_USERNAME=root` → cambiar el `.env` a
  `minerva_app` (sin `DROP`) no hizo nada: la app seguía siendo root.
- **Mercury**: el compose declaraba `CRM_TIMEOUT=5.0` (el `.env` decía 30) → el
  canje se caía justo en el limite y el login daba **502**, cuando lo que
  pasaba era que la app tardaba 4 s (su código se sirve por el bind mount de
  Windows, que es lento).

**Regla**: cuando un valor tenga que cambiar en un contenedor, cambiarlo en
el compose (o sacarlo de ahí para que lo tome el `.env`) y **recrear** el
contenedor. Verificar con `printenv` DENTRO del contenedor, no con el `.env`.

## 🔨 El código del CRM viene de la IMAGEN (no de un bind mount)

El código se hornea en la imagen y **no** se monta. Con el mount de 9p de
Windows, leer un archivo costaba 0,3-4 s: cada request pagaba el arranque de
la app entera y el login daba 502 (Mercury corta el canje a los 5 s).

**Para que un cambio del código se vea:**

```bash
docker compose -f docker-compose.dev.yml build crm
docker compose -f docker-compose.dev.yml up -d --no-deps crm crm-worker
```

(`--no-deps`: sin eso, el compose quiere recrear tambien mariadb y choca con
los contenedores que otro proyecto creo a mano.)

Ojo: lo que **si** se monta y se cambia en vivo es `docker-entrypoint.sh` y
`docker/` (la lógica de arranque), el `.env` (las credenciales) y `storage/`
(el log y las caches).

### ⚠️ EL WORKER SE RECREA CON SU PROPIA IMAGEN (y no la hereda)

El `crm-worker` tiene su propio `build:` (no una `image:` compartida), asi que
`build crm` **no** lo actualiza: sigue con la imagen que se construyo la
ultima vez que se toco ese servicio. El 28-dic el worker corria una imagen de
noviembre: no existia el canal `entidades_snapshot` en su
`config/webhook.php`, asi que **todo push de snapshot encolado se perdia en
silencio** (el job daba "DONE" y no pasaba nada). Las apps seguian con el
NIT viejo.

```bash
docker compose -f docker-compose.dev.yml build crm-worker
docker compose -f docker-compose.dev.yml up -d --no-deps crm-worker
```

Ademas, el `queue:work` es un proceso **vivo**: aunque la imagen cambie, el
proceso viejo sigue con el codigo viejo hasta que se recrea el contenedor.
Recrear el `crm` y olvidar el `crm-worker` deja la mitad del sistema (el
que manda los webhooks) en el codigo de hace meses.

## ⛔ `minerva` ES LA BASE DE PRODUCCIÓN — no se toca

`minerva` es la base de PRODUCCIÓN (mientras no haya VPS). **Nunca** se corre
`migrate:fresh`, `migrate:reset`, `migrate:rollback` ni `db:wipe` contra ella:
borra las empresas con su NIT y dominio, los contactos, las oportunidades, la
campaña y los permisos. El 22-dic-2026 un `migrate:fresh --force` la vació.

**Reglas:**

- **Después de editar el CRM, recarga el FPM**: el opcache tiene
  `validate_timestamps=Off`, así que el archivo nuevo NO se sirve hasta que el
  proceso se recargue (`kill -USR2` al master). Un fix que solo está en el
  archivo sigue sirviendo el código viejo: el 23-dic un `Undefined variable`
  estuvo en producción 40 minutos y dejó el login en 502.
- **Nunca leas el log entero**: `laravel.log` llegó a 274 MB y un `awk`/`grep`
  sobre el archivo **toma el lock** → cada request que loguea se bloquea → el
  pool del FPM se satura → la API se cae. Usá `tail -c` o `tail -n`.
- El canal de log es `daily` (no `single`): el archivo se rota solo y no engorda
  (sobre el bind mount de Windows, escribir en un archivo enorme cuesta
  segundos).
- **No corras la suite contra la base de producción**: `phpunit` lee miles de
  archivos por el bind mount de Windows y lo deja wedged (4 s por archivo, carga
  19) → la API se cae. Las pruebas van contra `crm_testing_mine`.
- Las pruebas van contra la base AISLADA: `crm_testing_mine` (nunca `crm_testing`,
  que es compartida entre sesiones de agente: dos suites en paralelo se borran las
  tablas).
  ```
  docker exec -u www-data minerva-backend vendor/bin/phpunit -c /var/www/html/phpunit.local.xml <archivos>
  ```
  (el `phpunit.local.xml` va DENTRO del contenedor; el bind mount no incluye la raíz
  del repo. Sin BOM: PowerShell 5.1 mete BOM y PHPUnit no lee el XML.)
- Hay una **guarda en el código** (`App\Providers\DatabaseGuardServiceProvider`,
  `config/database_guard.php`): los comandos destructivos solo corren contra una
  base cuyo nombre parezca de pruebas; contra `minerva` se niegan con un mensaje
  que dice qué hacer. Se abre a propósito con `ALLOW_DESTRUCTIVE_DB_OPS=1`
  (queda en el log).
- `db:seed` NO está bloqueado: el entrypoint lo corre en cada arranque y el deploy
  lo corre con `--class=PermisoSeeder`.
- El usuario de base de datos de la app **debe** quedar sin privilegio `DROP`
  (capa que no se puede saltear con `--force`): ninguna de las 109 migraciones
  necesita `DROP` en el camino de adelante (los `dropColumn` están en los `down()`).
  - `minerva_app` → la app (el `.env` del contenedor). Puede leer, escribir,
    crear y alterar; **MySQL le niega el DROP**.
  - `minerva_test` → la suite (en `phpunit.local.xml`, DENTRO del contenedor).
    Todo privilegio, pero solo sobre `crm_testing_mine` / `crm_testing`.
  - `root` → solo para el maintenance (respaldos, migraciones manuales).
  - Las claves están en el `.env` del host (`D:\desarrollo\crm-laravel\.env`) y
    en `phpunit.local.xml` dentro del contenedor. **No van a git.**
- El `.env` de `minerva` va en modo producción: `APP_ENV=production` y
  `APP_DEBUG=false` (con debug on, una página de error tardaba 100 s y salía
  como 504, y filtraba la estructura). Para depurar: cambiarlos y recargar.
- Si alguna vez hay que hacer una operación destructiva A PROPÓSITO:
  `ALLOW_DESTRUCTIVE_DB_OPS=1` (la guarda lo deja pasar y lo anota en el log)
  **y** con un usuario que tenga el privilegio (o contra una base de pruebas).


## Architecture & entrypoints

- **HTTP entry**: `public/index.php` → `bootstrap/app.php`
- **API routes**: `routes/api.php` → controllers live in `App\Http\Controllers\API\`
- **Web routes**: `routes/web.php` → only `/` returning `welcome` view
- **Console routes**: `routes/console.php`
- **Custom command**: `crm:generate-token` (`app/Console/Commands/GenerateApiToken.php`) — generates Sanctum token for FastAPI integration
- **Architecture**: Clean Architecture (4 layers) — Domain → Application → Infrastructure → Interfaces
  - `App\Domain\Entities\` — pure PHP entities, no framework deps
  - `App\Domain\Repositories\` — repository interfaces (contracts)
  - `App\Application\UseCases\` — business logic orchestration
  - `App\Infrastructure\Persistence\` — Eloquent repository implementations
  - `App\Infrastructure\Webhook\` — outbound webhooks (HMAC-SHA256, queued)
  - `App\Infrastructure\Auth\` — `ValidateApiKeyMiddleware`
  - `App\Http\Controllers\API\` — thin controllers, only HTTP concerns
  - `App\Http\Requests\` — Form Request validation classes
  - `App\Http\Resources\` — API Resources for response shaping

### Domain models (the ones that matter)

| Model | Purpose |
|-------|---------|
| `Contact` | Leads from webhook; has `diagnostico_data` (JSON), `dominante_axis`, `presupuesto_range` |
| `Organization` | Companies; status enum: `prospecto`, `cliente`, `inactivo` |
| `OrganizationService` | License mgmt per org+service; fields: `max_users`, `active_users`, `license_status`, `trial_ends_at` |
| `Plan` | Pricing tiers; public endpoint returns only `is_active=true` ordered by `sort_order` |
| `Tag` | Auto-tagged on webhook via `firstOrCreate` (e.g. `diagnostico-completado`, `eje-tecnico`) |
| `User` | Only for Sanctum token generation; no regular auth UI |

## API route conventions

All API routes are prefixed with `v1`.

- **Public** (no auth): `GET /api/v1/plans`, `POST /api/v1/webhook/registration`
- **Protected** (`auth:sanctum` or `X-API-Key`):
  - `GET /api/v1/auth/validate-key` — validates API key, returns `{ valid, organization_id, permissions }`
  - contacts, organizations, services (`/api/v1/services/*`)
  - `PUT /api/v1/services/{id}/status` — update service status, returns `{ success, data: { id, status, previous_status } }`

All JSON responses are wrapped in a normalized envelope: `{ success: bool, data?: ..., message?: ..., error?: ... }`.

## Duplicadas por NIT (la unificación)

Dos fichas con el mismo NIT del registro (`entidad.nit`) son la misma
empresa. El NIT con dígito de verificación (`entidad.identificacion`, UNIQUE)
solo cabe en una de las dos: la otra queda sin él, esperando la fusión.

- **El filtro**: `GET /api/v1/entidad?mismo_nit=1` lista las fichas cuyo NIT
  se repite; cada una trae `duplicados` (su gemela, para que la pantalla
  ofrezca la unificación). `&verificadas=true` muestra los pares que un
  humano ya revisó (`entidad.nit_verificado_at`).
- **Unificar**: `POST /api/v1/entidad/fusionar` con `{ganadora_id,
  perdedora_id}`. La ganadora se queda con los contactos, las oportunidades
  y el enriquecimiento que le falte (la lógica está en
  `MergeEntidadesService`); la perdedora queda **enterrada de forma suave**
  (`deleted_at`), no borrada. Lo que la ganadora ya tiene no se pisa.
- **Ignorar**: `POST /api/v1/entidad/ignorar-duplicado` con `{nit}`: el par
  queda marcado en las dos fichas y sale del filtro.
- **Es tarea de la administración**: el permiso vive en el comodin (`*`) del
  SuperAdmin y del Admin, NO en la lista de permisos por rol (el
  `PermisoSeeder` no lo crea para los demás). Y un comercial, aunque se lo
  concedan, solo unifica lo que tiene asignado (`entidad_usuario`).

## Actualizar el directorio desde los CSV (sin migraciones)

Los importadores de CSV son seeders, y el de clientes (`EntidadCsvSeeder`) **borra** las
entidades que el CSV menciona y las vuelve a crear (con ids nuevos). Eso tiene sentido
cuando la base se arma desde cero (`crm:reset` = `migrate:fresh --seed`), pero sobre la
base VIVA se lleva por delante el enriquecimiento, las asignaciones comerciales y las
fusiones ya resueltas.

Para actualizar sin migraciones y sin borrar nada:

```bash
php artisan crm:actualizar-csv --dry-run              # informa, no escribe
php artisan crm:actualizar-csv --solo=facturacion     # solo los clientes del export
php artisan crm:actualizar-csv --solo=entidades       # solo los del Entidades.csv del repo
php artisan crm:actualizar-csv --solo=oportunidades   # solo las oportunidades
```

**De dónde salen los CSV**: hay dos fuentes y no son la misma.

- `storage/app/import/` — los exports **del cliente** (los frescos): las
  cotizaciones (`Cotizaciones 2026 (3)__Base.csv` + `__Item.csv`) y la
  facturación (`facturacion_2026 (Reparado)__Clientes.csv`). Vienen en
  **Windows-1252** y separados por **coma** (el parser deduce el separador y
  arregla la codificación). Son los que se usan por defecto.
- `database/csv/` — los del **repo** (los del seed): `Entidades.csv` (junio),
  `oportunidades.csv` y `detalle_oportunidad.csv` (julio). Con
  `--solo=entidades` y `--solo=oportunidades` se puede apuntar a ellos
  (`config('crm.csv.rutas.*')` o las variables `CRM_CSV_*`).

- **Clientes**: cada fila actualiza la ficha que ya existe, emparejada por el **NIT base**
  (9 dígitos: el export trae la base y la base ya trae el NIT completo, con el dígito de
  verificación). No se tocan `identificacion`, `nit`, el id, las asignaciones ni las
  columnas del enriquecimiento (el dominio solo se rellena si está vacío). Las fichas
  "Propia" (la marca) no se tocan, y un NIT o un nombre que matchea varias fichas se
  reporta como conflicto (no se adivina).
- **El export de facturación** trae además el **contacto** (nombre, número y correo):
  se crea si no está, y se completa si ya existe.
- **Oportunidades**: el import ya es un UPSERT por código. Su mapa de entidades resuelve
  contra las fichas **vivas**; una ficha enterrada (fusionada) resuelve a la que sobrevivió,
  que se reconoce por el NIT del registro (`entidad.nit`), que la fusión deja igual en las dos.
- El `--dry-run` de las oportunidades corre el import dentro de una transacción que se
  deshace al final.

## Exact commands

### One-shot setup (new machine)
```bash
composer setup    # runs: install, copy .env, key:generate, migrate, npm install, npm run build
```

### Development
```bash
composer dev                          # concurrently: artisan serve, queue:listen, pail, npm run dev
php artisan serve --port=8001        # backend on port 8001 (FastAPI default)
npm run dev                          # Vite HMR only
```

### Testing
```bash
composer test     # config:clear + artisan test (PHPUnit)
php artisan test  # PHPUnit directly
```

### Database
```bash
php artisan migrate:fresh --seed   # full reset with DatabaseSeeder (minimal: only test user)
php artisan db:seed --class=TestDataSeeder        # realistic plans + org + contacts
php artisan db:seed --class=TestDataAdvancedSeeder
```

### Generate FastAPI token
```bash
php artisan crm:generate-token --email=crm@tecnoinnsoft.dev
```

## CI / CD

### GitHub Actions workflow
File: `.github/workflows/ci.yml`

Runs on every push to `main` and every pull request:
1. Sets up PHP 8.2 + Node 20
2. Installs Composer and NPM dependencies
3. Builds Vite assets
4. Runs migrations on SQLite `:memory:`
5. Runs `php artisan test`
6. **If tests pass on a PR** — posts a comment: "✅ Tests passed — ready for EasyPanel deploy"
7. **If push to main** — can trigger EasyPanel webhook (set `EASY_PANEL_WEBHOOK` secret in repo settings)

### EasyPanel auto-deploy setup
To enable automatic deploys via EasyPanel:
1. Go to your EasyPanel dashboard → project settings → deploy hooks
2. Copy the webhook URL
3. In GitHub repo → Settings → Secrets and variables → Actions → New repository secret
4. Name: `EASY_PANEL_WEBHOOK`, Value: your webhook URL
5. Uncomment the curl step in `.github/workflows/ci.yml`

## Testing quirks

- **Framework**: PHPUnit ^11.5.50 configured in `phpunit.xml`
- **Test DB**: SQLite `:memory:` (forced in `phpunit.xml`)
- **Trait**: `RefreshDatabase` used in Feature tests
- **Auth in tests**: Tests create a User via factory and call `$user->createToken('test-token')->plainTextToken`; set token in `Authorization: Bearer <token>` header
- **Canonical Feature test**: `tests/Feature/API/PlanControllerTest.php` — use it as the template for new API tests
- **Unit tests exist** for Domain entities and Infrastructure repositories (`tests/Unit/Domain/`, `tests/Unit/Infrastructure/`)

## Tailwind CSS 4 — critical config difference

There is **no `tailwind.config.js`**. Configuration is CSS-based in `resources/css/app.css`:

```css
@import 'tailwindcss';
@source '../../vendor/laravel/framework/src/Illuminate/Pagination/resources/views/*.blade.php';
@source '../../storage/framework/views/*.php';
@source '../**/*.blade.php';
@source '../**/*.js';

@theme {
  --font-sans: 'Instrument Sans', ui-sans-serif, system-ui, sans-serif, ...;
}
```

If you add new template paths, use `@source` directives — do not create a `tailwind.config.js`.

## Environment & secrets

- **Never commit `.env`** — it contains DB credentials and `APP_KEY`
- **Mail**: Default driver is `log`. For production, set `MAIL_MAILER`, `MAIL_HOST`, `MAIL_FROM_ADDRESS`
- **Sanctum**: Token prefix and expiration controlled in `config/sanctum.php`
- **DB**: Default connection `sqlite` (local dev); MariaDB config ready with fallback DB name `tecnoinnsoft_crm`

## Gotchas

1. **No regular login/register UI** — auth is purely Sanctum tokens. Do not assume session auth.
2. **Webhook is idempotent** — uses `Contact::updateOrCreate(['email' => ...])`
3. **Auto-tagging happens inside webhook** — tags are created on-the-fly with `firstOrCreate`; do not assume they exist in seeder
4. **License enforcement** — `OrganizationService::canAddUser()` checks `max_users` vs `active_users`; returns `true` when `max_users` is `null` (unlimited)
5. **Schema name field** — `organization_services.schema_name` is reserved for FastAPI multi-tenant logic; currently nullable
6. **Mail is synchronous in webhook** — `WebhookController` calls `Mail::send()` directly, not `queue()`, so email sending blocks the webhook response despite the mailable using the `Queueable` trait
7. **Controllers are thin now** — all business logic lives in `App\Application\UseCases\`; do NOT add Eloquent queries directly in controllers
8. **Welcome view** — `resources/views/welcome.blade.php` uses Tailwind v4 classes; editing it requires rebuilding with `npm run build`
9. **Default dev port** — backend runs on port 8001 (`APP_URL=http://localhost:8001`); FastAPI integration expects this port

## Files that explain how the system is wired

| File | Why read it |
|------|-------------|
| `routes/api.php` | All API endpoints and middleware groups |
| `app/Http/Controllers/API/WebhookController.php` | Webhook payload handling, auto-tagging, mail firing |
| `app/Models/OrganizationService.php` | License logic (`canAddUser`, scopes) |
| `database/seeders/TestDataSeeder.php` | Canonical seed data for local testing |
| `tests/Feature/API/PlanControllerTest.php` | Canonical test pattern (RefreshDatabase + Sanctum token) |
| `app/Console/Commands/GenerateApiToken.php` | How the FastAPI integration token is created |
| `app/Http/Controllers/API/OrganizationServiceController.php` | License mgmt endpoints (increment/decrement users) |
| `app/Infrastructure/Auth/ValidateApiKeyMiddleware.php` | API key validation for FastAPI integration |
| `app/Infrastructure/Webhook/CrmWebhookSender.php` | Outbound webhooks to FastAPI with HMAC-SHA256 |
| `app/Application/Services/MergeEntidadesService.php` | The merge of two entities that are the same company (what moves and what is inherited) |
| `resources/css/app.css` | Tailwind v4 entrypoint and `@source` directives |

## Docker dev (fast)

```bash
docker compose -f docker-compose.dev.yml up -d   # ~20s cached build
docker exec crm-laravel-dev php artisan tinker   # shell interactivo
```

**Stack:** PHP 8.2 FPM + Nginx via `php:8.2-fpm-alpine`. Multi-stage Dockerfile:
- Stage 1: Composer (capa cacheable si `composer.lock` no cambia)
- Stage 2: `install-php-extensions` (pre-compilado, rápido) + `apk add nginx`

**Entrypoint:** key:generate → migrate --seed → PHP-FPM → Nginx foreground

**Reset DB (recomendado):**
```bash
docker exec crm-laravel-dev php artisan crm:reset --force
# Wrapper sobre `migrate:fresh --seed`. Borra TODO y regenera desde CSV.
# Tiempo: ~30s. Validación post-seed incluida.
```

**Reset DB (legacy):**
```bash
docker restart crm-laravel-dev
```

Las migraciones se aplican en cada arranque (idempotentes) y la siembra solo corre si la base está
vacía. Para rehacer los datos: `docker exec crm-laravel-dev php artisan crm:reset --force`.

**⚠️ IMPORTANTE: `.env` debe tener `DB_DATABASE=tecnoinnsoft_crm` DESCOMENTADO.** El bug común es tener `# DB_DATABASE=tecnoinnsoft_crm` (comentado), que hace que Laravel use el default del config y rompa cosas.

## Regeneración 100% reproducible

`crm:reset` valida este contrato:

```bash
docker exec crm-laravel-dev php artisan crm:reset --force
```

Salida esperada:
- 1439 entidades (después del seed)
- 2336 contactos
- 2113 oportunidades
- 2758 detalles
- 5 usuarios
- 58 seguimientos
- ~13 entidades con `red_social_url` (FB/IG/LI de oportunidades.csv)
- ~1036 entidades con dominio real

Si los numbers cambian luego de modificar CSVs en `database/csv/`, es esperado. Si el seed peta, NO commitear — revisar primero.

## Backfill de dominios con DuckDuckGo

`crm:backfill-domain` busca dominios faltantes para entidades que no tienen ni `dominio` ni `red_social_url` en la BD.

```bash
# Instalación dentro del container (una vez)
docker exec crm-laravel-dev apk add --no-cache python3 py3-pip
docker exec crm-laravel-dev pip install --break-system-packages ddgs

# Dry-run con verbose
docker exec crm-laravel-dev php artisan crm:backfill-domain --limit=20 --show
```

**Limitaciones** (descubiertas en testing real):
- Tasa de falsos positivos ~67%: DDG matchea directorios tipo `empresas.portafolio.co`, `infopiniones.com`, `findglocal.com` con score 1.0
- La heurística distingue solo por el **host** (debe contener una palabra del nombre)
- **NO recomendado para ejecutar en bulk** sin revisión manual

**Modo correcto de uso**:
- Dry-run primero: ver qué propone
- Una a la vez: `--entity=123` para validar la calidad del match
- Solo aplicar match a entidades de **alta confianza** (host con palabra del nombre Y no en blacklist de directorios)

Alternativa manual: el equipo continúa actualizando manualmente los dominios como hasta ahora, complementando con este comando solo para descubrir candidatos.

## Brand Permissions (SAIlus)

**Endpoint:** `GET /api/v1/users/{id}/brands` — marca `Propia` como entidad interna.
**Relación:** `usuario → entidad_usuario (pivot) → entidad (estado = 'Propia')`
**brand_key:** `entidad.dominio` (ej: tecnoinnsoft.com, deseguridad.net)

Seed: `BrandPermissionsSeeder` (corre vía `DatabaseSeeder` o manual con `--class`).

## ICS Export

`GET /seguimientos/{id}/ics` — seguimiento individual
`GET /seguimientos/calendar.ics?mes=2026-05` — calendario mensual pendientes

## Seguimiento (ContactoAcción)

`POST /contacto/{id}/acciones` — registra acción (Llamada/Correo/Reunion/Nota)
  + opcional `fecha` + `hora` para programar próximo seguimiento
  + notifica admins vía `FollowUpNotification`
