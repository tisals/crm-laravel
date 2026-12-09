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
4. El `docker-entrypoint.sh` aplica las **migraciones** en cada arranque (son idempotentes: solo
   corre lo que falta), asi que el deploy no necesita pasos extra de migracion. La **siembra**
   (los CSV) solo corre cuando la base esta **vacia** (instalacion nueva): correrla en cada
   reinicio mutaba datos vivos y tardaba 15 minutos con la API abajo.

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

## 5.1 Tres cosas que hay que revisar antes de mandar en prod

- **La tabla `cache` tiene que admitir los locks de Laravel**: la columna `owner` y `value` en
  nullable. Sin eso, el scheduler se salta **en silencio** todas las tareas con mutex (el motor de las
  campanas entre ellas) y nada dice por que. La migracion
  `2026_12_07_100000_add_owner_to_cache_table` lo deja bien; en una base nueva lo hace la migracion
  de Laravel 12, pero **una base vieja (el esquema de Laravel 5) hay que migrarla**.
- **El ritmo del CRM tiene que estar por DEBAJO del limite del SMTP**: Hostinger corta con
  `451 Ratelimit exceeded` al pasar de ~100 correos por hora. La cuenta tiene `envios_por_hora`
  (explicito) y `tope_diario`: el explicito manda, asi que conviene fijarlo en 70 y no dejar que lo
  derive el largo de la ventana.
- **Una ronda no puede volcar el permiso acumulado**: el permiso de la ventana se acumula con los
  minutos, asi que un motor que vuelve despues de una ventana perdida manda de golpe lo acumulado
  (el 7 de dic mando 187 correos juntos y quemo la cuenta). `PlanificadorEnviosService::permitidosPorMinuto`
  lo limita a lo que la ventana permitio en el minuto que paso.

## 5.2 El APP_KEY no puede cambiar en un reinicio

`php artisan key:generate --force` genera una clave **nueva siempre**, sin mirar la que ya esta en el
`.env`. El entrypoint del contenedor lo ejecutaba en cada arranque, asi que **cada reinicio dejaba
huerfana toda clave cifrada de la base de datos** (las de los buzones de correo entre ellas): la
pantalla de cuentas mostraba "sin clave" en todas y ningun buzon podia enviar.

- El entrypoint ahora solo genera la clave cuando `docker/ensure-app-key.sh` dice que no hay una
  utilizable (`APP_KEY=base64:` con 44 caracteres).
- **El `.env` tiene que estar montado desde el host y ser el mismo para el backend y el worker**: si
  cada contenedor tiene el suyo, el del worker queda con otra clave y tampoco puede descifrar.
- En prod, la clave va en el **secreto del entorno**, no en un archivo que se regenere: cambiar el
  `APP_KEY` en prod invalida las claves cifradas que ya estan guardadas.

## 5.3 Cada buzon manda con su propia direccion

El proveedor **solo deja enviar desde la direccion del buzon que autentica** (o desde un alias
configurado en su panel): pedirle que mande como `contacto@` desde `contacto1@` se responde con
`553 Sender address rejected: not owned by user`.

- El **remitente (`From`)** tiene que ser la direccion del buzon.
- El buzon manual (el que lee una persona) va en el **"Responder a" (`Reply-To`)**: esa cabecera no la
  valida el proveedor, asi que el correo sale por el buzon automatico y la respuesta llega al manual.
- Cada buzon tiene **su propio mailer** (`FrioCuentaCorreo::nombreMailer`): el transporte de SMTP
  mantiene la sesion abierta con las credenciales con las que autentico, asi que un mailer compartido
  hacia que el segundo buzon mandara con la sesion del primero (y todo el dia saldria por el mismo
  buzon, comiendose su tope diario).

## 5.4 Lo que hace el arranque del contenedor

El entrypoint hace, en este orden: permisos, **el `APP_KEY` (solo si no hay uno utilizable)**, la
base de datos (si no existe), **las migraciones**, **la siembra (solo si la base estaba vacia)**,
php-fpm, el scheduler y nginx.

- **La siembra NO se repite en un reinicio**: trae los CSV (1400+ entidades, 2300 contactos) y
  **fusiona las entidades duplicadas**, asi que correrla en cada arranque muta datos que ya estan, y
  tarda 15 minutos **con la API abajo** (el entrypoint la espera antes de levantar nginx). Para
  rehacer los datos a proposito esta `crm:reset`.
- **Las migraciones SI se aplican en cada arranque**: son idempotentes y un despliegue que trae una
  migracion nueva tiene que aplicarla sin que nadie se acuerde (con el flag `.migrated` la migracion
  nueva se quedaba sin aplicar para siempre).
- El **scheduler** (`php artisan schedule:run` cada minuto) es lo que mueve el motor de las campanas:
  sin el, `crm:frio-enviar` no corre y no se manda nada (en silencio).

## 6. Lo que falta para que exista produccion

- [ ] El VPS (o el servidor donde viva el CRM) y su MariaDB.
- [ ] `docker-compose.prod.yml` del CRM + el build de la imagen en la CI.
- [ ] Los webhooks de EasyPanel y los secretos `EASY_PANEL_WEBHOOK_PROD` / `_STAGING`.
- [ ] La ingress del panel de Cloudflare apuntando al CRM de prod.
- [ ] El n8n en prod y `N8N_PIPELINE_WEBHOOK_URL` configurado.
- [ ] Los CSV del SG-SST y las cuentas SMTP cargadas (el `APP_KEY` nuevo no puede descifrar las viejas).
- [ ] El front apuntando a la URL del CRM de prod y su CORS con el origen nuevo.
