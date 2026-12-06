# Produccion: como se llega y que hay que llevar

Este documento es la lista de pasos para levantar el CRM en un entorno de produccion real.
Hoy (6 de diciembre de 2026) **no hay VPS ni n8n**: lo que esta en pie es el stack de Docker de esta
maquina, atras del tunel de Cloudflare. Este documento es lo que hay que completar cuando exista el
VPS, y tambien lo que hay que revisar antes de dar por bueno cualquier despliegue.

## 1. Que es hoy "produccion" del CRM

| Pieza | Donde vive hoy | Que hay que hacer en el VPS |
|-------|----------------|---------------------------|
| API del CRM | `minerva-backend` (Docker) atras del tunel de Cloudflare | desplegar la imagen en el VPS y apuntar el tunel ahi |
| Front (dashboard) | `minerva-dashboard` local; en prod, `prod-dashboard-crm.jsvdny.easypanel.host` (EasyPanel) | su CI ya dispara el deploy; el front tiene que apuntar a la URL del CRM |
| n8n | **no existe en prod todavia** | cuando exista, `N8N_PIPELINE_WEBHOOK_URL` deja de apuntar a un host inexistente |
| Base | MariaDB local (`sailus_mariadb_dev_data`) | MariaDB del VPS (o el servicio que se elija) |
| Campanas | la base local | hay que reconstruirla (seccion 3) |

El tunnel corre en un container (`cloudflared`) que tiene que **nacer con `--restart unless-stopped`**:
en cada reinicio de la maquina queda caido y el sitio deja de llegar al CRM. La regla de ingress del
tracking (`mercury.tecnoinnsoft.com` + `/api/v1/frio/tracking/*` -> `http://minerva-backend:80`) ya
esta en el panel de Cloudflare y es la que hace que el pixel y los clics de los correos se registren.
Para un VPS hay que **cambiar esa ingress** al host del CRM de prod: el panel es la fuente de la
config (el archivo local `docker/tunnel-ingress.yml` es solo documentacion).

## 2. El camino del despliegue

1. **La CI esta roja desde el 16 de octubre y ya no**: dos capas, las dos corregidas.
   - El job corre en la VM del runner, asi que el service container de MariaDB se alcanza por
     `127.0.0.1` y no por el hostname `mariadb`.
   - `tests/prepend_and_bootstrap.php` y `phpunit.xml` ya no imponen `DB_HOST`: un host que viene en el
     entorno gana.
2. **El deploy a EasyPanel del CRM es manual**: el paso de la CI esta comentado y el repositorio no
   tiene secretos. Para automatizarlo:
   - crear los webhooks de deploy en EasyPanel (produccion y staging),
   - guardar `EASY_PANEL_WEBHOOK_PROD` y `EASY_PANEL_WEBHOOK_STAGING` como secretos del repo,
   - descomentar el `curl` del paso "Trigger EasyPanel deploy" de `.github/workflows/ci.yml`.
3. **Falta un compose de produccion del CRM**: hoy solo hay `docker-compose.dev.yml`. Mercury ya tiene
   `docker-compose.prod.yml` y `docker-compose.staging.yml`, y ese es el modelo a copiar.
4. El `docker-entrypoint.sh` ya migra y siembra al arrancar (idempotente, con el flag `.migrated`), asi
   que el deploy no necesita pasos extra de migracion.

## 3. Los datos: la campana no se copia sola

La campana en frio vive en la base: **8.811 suscriptores, 4 campanas (TIS, TIS-PILOTO, TIS-200,
BOLETIN-TIS), 1 cuenta de correo, 38 festivos**. En un entorno nuevo hay dos caminos:

- **Restaurar un dump** de las tablas `frio_*` (mas `festivo`): es lo mas rapido y lo mas fiel, pero
  depende del `APP_KEY`.
- **Reconstruir**: `crm:reset` (el CRM desde `database/csv/`) + `crm:import-sg-sst --file=<csv>` +
  `crm:frio-seed-tis` + `crm:frio-piloto --campana=... --limite=...` + `crm:frio-planificar --campana=... --grupo=... --inicio=<fecha>`.
  Los CSV **estan fuera de git** (traen datos personales), asi que hay que entregarlos aparte.

**Aviso del `APP_KEY`**: la clave de la cuenta SMTP se guarda cifrada con `Crypt` (o sea, con el
`APP_KEY`). En un entorno con otra `APP_KEY` **no se puede leer**: hay que volver a cargar la cuenta
desde la pantalla. Lo mismo aplica a cualquier otro dato cifrado.

## 4. El motor de las campanas

- El motor vive **dentro del container del CRM**: el `entrypoint` arranca el loop de `schedule:run`
  (60 s) y el del outbox (30 s). Sin ese loop no sale ningun correo.
- El watchdog (que avisa si el motor no va a salir) vive **fuera** de Docker, en Windows: si el daemon
  de Docker cae, el watchdog tiene que poder avisar igual.
- Los loops corren como `www-data` (como PHP-FPM). Si correran como root, el log diario de access
  naceria del root y **toda la API responderia 504**.
- **No correr la suite de tests en la ventana de envio** (7:30-16:00): el suite y el motor compiten
  por el bind mount y el motor se cuelga. Y correr el suite **como root** rompe el log diario de la API
  (usar `docker exec -u www-data minerva-backend php vendor/bin/phpunit ...`).

## 5. La compuerta antes de mandar

```bash
php artisan crm:frio-preflight --campana=TIS-200
```

Ocho comprobaciones: medicion publica (tracker y pixel), funnel publico, cuenta de correo, campana
armada, audiencia sana, copy sin placeholders vacios, **el motor vivo (por su latido, no por la edad
del ultimo correo)** y si toca estar enviando. Si algo falla, **no se manda**.

La seccion 5 es la que se ejecuta los lunes antes del primer envio de la campana grande.

## 6. Lo que falta para que exista produccion

- [ ] El VPS (o el servidor donde viva el CRM) y su MariaDB.
- [ ] `docker-compose.prod.yml` del CRM + el build de la imagen en la CI.
- [ ] Los webhooks de EasyPanel y los secretos `EASY_PANEL_WEBHOOK_PROD` / `_STAGING`.
- [ ] La ingress del panel de Cloudflare apuntando al CRM de prod.
- [ ] El n8n en prod y `N8N_PIPELINE_WEBHOOK_URL` configurado.
- [ ] Los CSV del SG-SST y las cuentas SMTP cargadas (el `APP_KEY` nuevo no puede descifrar las viejas).
- [ ] El front apuntando a la URL del CRM de prod y su CORS con el origen nuevo.
