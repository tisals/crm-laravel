# Memory — CRM Laravel (Minerva)

> Sesión consolidada: 22-dic-2026. Reemplaza al volcado largo anterior: lo fino quedó en Engram; acá va lo que sigue vivo.

## Goal
- **(actual)** Cerrar el modelo de roles por app del CRM de punta a punta: que el rol por app se vea en la pantalla de roles por app, en el bundle de identidad y en Mercury; que la ficha de usuario funcione para roles Cliente; y que el login acepte teléfono.
- **(en espera del dueño)** Campaña de contacto frío: 315 fusiones de entidades, 31 grupos "A REVISAR", 20 clientes del CSV ausentes, rampa de DMARC.

## What Was Done

### Roles por app (N:M) — la única fuente de verdad
- Tabla `usuario_app_rol` + rol "Sin acceso" (`es_bloqueo`). La categoría staff/cliente vive en `config/alcance.php` (`categoria_por_rol`), no en columna DB (se eliminó la migración `roles.categoria`).
- Pantalla `/settings/roles-por-app`: selector de apps (sin scroll horizontal) y grupos Equipo/Clientes; la categoría la publica el backend.
- Bundle de identidad: `apps[].rol` / `rol_id`. El bundle se sirve del snapshot (`user_identity_snapshot`, fresco por tiempo) y toda mutación de identidad lo invalida (`forgetCached` → `is_stale`); el emitter empuja el bundle actual, no el del snapshot.
- RBAC: el rol por app también abre las pantallas de esa app (`MultiAppRbacService::lookup`).
- `RbacMiddleware`: los GET sin permiso responden lista paginada vacía (no 403) → "no hay datos". Permisos nuevos: `apps.roles.index`, `usuarios.apps.rol.{store,destroy}`.
- Guard de cliente: asignar a un Cliente el rol de una app fuera de su entidad → 422 y no deja fila ("Sin acceso" exceptuado).
- Mercury: el espejo ya publica el rol por app.

### Login con teléfono
- CRM `/auth/login` y `/auth/token-exchange`; Mercury (`models/LoginRequest`, `token_broker`, `crm_client`, `crm_auth`); front (`LoginPage`, `UsuariosPage`, `mercuryApi`, `types`).
- Normalización E.164 (+57) sobre `contacto.movil` (8.733 de 9.743 son móviles de 10 dígitos que empiezan en 3). `email` y `telefono` viajan **aparte** en el canje.
- Verificado punta a punta (front→Mercury→CRM) con 3 formatos de móvil; 401 para inexistente y fijo de 7 dígitos; contraseña incorrecta → 401; con 2FA pide código y no emite token; 0 filtraciones del número en `auth_audit_log` ni en `laravel.log`.

### Buscador de la ficha de usuario
- El buscador heredaba el alcance comercial (un permiso) y por eso no encontraba la empresa del cliente — con cartera o sin ella: el cliente de un cliente no es su cliente. Ahora pide **ámbito de administración** (`para_usuarios=1`), que exige el permiso `usuarios.index`; el directorio conserva su alcance intacto.
- Front: debounce de 300 ms, clave de query con los parámetros, y señales ("Buscando…", "Sin resultados para «X»"). Antes la búsqueda era silenciosa y parecía rota.

### Unificación de entidades duplicadas
- `crm:apply-merge-plan` aplica el plan entero (CSV de `crm:plan-merge-duplicados`): antes solo existía `crm:merge-entities` de a una, con confirmación interactiva (315 comandos). La lógica del merge salió del comando a `MergeEntidadesService`, así los dos usan el mismo merge.
- El plan trae tres cosas que el comando maneja: las parejas repetidas (se unifican una vez y se reporta cuántas), la huérfana con dos ganadoras (ambigua: se aplica la primera y se reporta, lo decide una persona) y el **orden** (si una entidad es huérfana en una fila y ganadora en otra, la fila donde es ganadora va primero, o sus datos quedan en una entidad que después se entierra).
- Cada merge va en su propia transacción y la huérfana queda con `deleted_at`: se puede deshacer. Lo que NO es reversible son los contactos y suscriptores duplicados (se borran en duro): por eso el respaldo previo.
- Lo que no se aplica (sin `--incluir-inseguras`) son las 31 filas "A REVISAR" (`seguro=0`).
- **Aplicado en `minerva` el 22-dic**: 194 parejas, 17 saltadas (entidades que ya no existen), 0 fallidas, 504 registros movidos. Entidades: 2.479 → 2.285 vivas (+195 enterradas). Oportunidades 2.554 (ninguna perdida), seguimientos 49, `app_entidad` 29, suscriptores 13: todo igual. Contactos 2.678 → 2.555 y `entidad_usuario` 1.627 → 1.571 (los duplicados exactos que se fusionan). **Cero registros varados** (se repararon 2 que venían de una fusión anterior).
- El plan tiene 3 huérfanas con DOS ganadoras (CONSTRUCTORA SARA, INTERGRAFICAS, CAIMED): se aplicó la pareja que feeding de la cadena y se reportaron.

### Prevención: `minerva` ya no se puede vaciar (3 capas)
- **Capa 1 — el permiso (no se puede saltear con `--force`)**: la app se conecta como `minerva_app`, que puede leer/escribir/crear/alterar pero **MySQL le niega el DROP**. Ninguna de las 109 migraciones necesita `DROP` en el `up()` (los `dropColumn` están en los `down()`). La suite usa `minerva_test`, con todo privilegio pero solo sobre `crm_testing*`. `root` quedó solo para maintenance.
- **Capa 2 — el código**: `DatabaseGuardServiceProvider` + `config/database_guard.php` niegan `migrate:fresh|reset|rollback|db:wipe` cuando la base no es de pruebas (por nombre, con lista negra de las de producción). `db:seed` NO se bloquea (el entrypoint lo corre en cada arranque y el deploy con `--class=PermisoSeeder`). Puerta de salida: `ALLOW_DESTRUCTIVE_DB_OPS=1` (queda en el log).
- **Capa 3 — el proceso**: la regla está en `AGENTS.md` y en la memoria; los tests van contra `crm_testing_mine`.
- Además el `.env` de `minerva` quedó en `APP_ENV=production` y `APP_DEBUG=false` (con debug on una página de error tardaba 100 s y salía como 504, y filtraba la estructura).

### El MCP (registro público) estaba CAÍDO
- **OJO: el `environment:` del compose PISA al `.env` montado.** Las credenciales de la base estaban en el compose (`DB_USERNAME=root`), así que cambiar el `.env` NO cambiaba el usuario con el que corre la app: seguía como root (y la capa de privilegio, inactiva). Ahora el compose toma las credenciales del `.env` (`${DB_USERNAME}` / `${DB_PASSWORD}`) y **el usuario es `minerva_app`**, sin `DROP`. Para que tomen efecto hay que recrear `crm` y `crm-worker` (el env se fija al crear el contenedor): ~10 min de API abajo.
- El enriquecimiento depende de un servicio aparte (Python/FastMCP, `mcp_server/`), que **ya está declarado en el compose** (`servicio mcp`, `container_name: minerva-mcp`, red `dev`, `restart: unless-stopped`). Si falta, no hay NIT para nadie (y el `--dry-run` de `crm:enrich-entities` NO lo detecta: sale antes del loop).
- El registro tarda **~45 s por empresa** (2 llamadas MCP: buscar + consultar), pero en paralelo rinde **~75 empresas/min**: la latencia es del registro, no del CRM. Con 6 workers (`queue:work --queue=webhooks,default --timeout=300`) la cola de 2.282 se vacía en ~30 min.

### Enriquecimiento corrido (22-dic)
- **1.192 empresas enriquecidas** (NIT, dominio, CIIU, sector…), **861 sin coincidencia en el registro** (no están: quedan `failed`, el front tiene el botón de reintentar) y **229 con homonimia** (`needs_selection`: el registro devolvió candidatos y hay que elegir la razón social).
- NIT público (`identificacion`): **188 → 1.233** (de 2.285). `crm:llenar-nit` no tuvo nada que mover (el enriquecimiento ya escribe las dos columnas) y reportó 20 homonimías.
- El enriquecimiento creó **1.138 contactos** de tipo "Representante Legal" (sin correo): el representante legal del registro entra como contacto de la empresa.
- Con los NITs ya en la base, el plan de duplicados se regenera y queda en **29 filas** (16 seguras): 9 son nuevas y las aplicó `crm:apply-merge-plan` (30 registros movidos, 0 varados). El dominio de las empresas pasó de 1.540 a **1.701** (las fusiones lo heredan).
- Quedan **13 parejas con el mismo NIT, ambas vivas** (`storage/app/parejas_mismo_nit.csv`): el plan las marca "A REVISAR" (decisión del dueño). El plan nuevo quedó en `storage/app/plan_merge_nit.csv`. **Ya hay pantalla para resolverlas** (ver "La unificación, en la pantalla").
- **Cierre en lote (23-dic)**: `crm:dejar-como-esta` cerró 27 de las 33 con NIT (enriquecidas por su NIT) y las 858 "no encontradas" (quedan `skipped`: el registro no las tiene). Estado final: 1.215 enriquecidas · 196 con homonimia (sin NIT: hay que elegir la razón social) · **0 fallidas** · 864 cerradas.

### La unificación, en la pantalla (28-dic)
- El Directorio tiene un filtro **"Con el mismo NIT (duplicadas)"** (y otro, "Duplicadas ya revisadas"). Cada par es **una** ficha que trae a su gemela (`duplicados`), así que no se ve la misma empresa dos veces.
- Dos acciones por par: **Unificar** (modal: se elige cuál queda; la que sobrevive se queda con los contactos, las oportunidades y el enriquecimiento que le falte) y **No son la misma empresa** (el par queda marcado con `entidad.nit_verificado_at` y sale de la lista).
- `MergeEntidadesService` heredó **todo** el enriquecimiento (NIT con DV, CIIU, clase de riesgo, cámara, matrícula, dominio, sector, forma jurídica…): gana la ganadora, la huérfana llena los huecos. `identificacion` es UNIQUE → la huérfana la suelta antes de que la ganadora la tome.
- **Es de la administración**: el permiso vive en el comodín `*` del SuperAdmin y del Admin (el `PermisoSeeder` NO lo crea para los demás roles), y un comercial, aunque se lo concedan, solo unifica lo que tiene asignado. Sin eso, un comercial se quedaba con los contactos de la cartera de otro.
- Tests: `tests/Feature/API/FusionarEntidadesTest.php` (7 verdes, base aislada `crm_testing_mine`).
- **La unificacion empuja el snapshot**: el NIT de la ganadora es el que las apps cruzan en su allowlist, asi que la fusion tiene que empujar las dos fichas (la ganadora `updated`, la huérfana `deleted`). Mercury **descarta** la de la huérfana (su tenant no resuelve: el CRM le da 404) → es lo correcto: una ficha enterrada no puede quedar en la allowlist.
- **14 pares unificados a mano el 28-dic** (los 15 que quedaban: 14 fusionados, el de la casa — Tecnoinnsoft ↔ Deseguridad.net — queda como está porque NO son la misma empresa). Las 14 ganadoras quedaron `enriched`, con su NIT y con los contactos y oportunidades movidos.
- **El NIT con digito de verificacion, en todo el directorio** (28-dic): `crm:nit-con-dv --todas` puso 1.178 NITs completos (el directorio paso de 27 a 1.203 con 10 digitos), 1.077 sin NIT usable (personas naturales) y 1 conflicto (Deseguridad.net ↔ Tecnoinnsoft: la marca, correcto). El snapshot se empujó solo para los 11 tenants (los que leen las apps): los demas no son tenants y Mercury los descarta (fail-closed).

### El worker corria una imagen de noviembre (los pushes se perdian en silencio)
- El `crm-worker` tiene su **propio `build:`** en el compose: `build crm` NO lo actualiza. El 28-dic el worker corria una imagen vieja sin el canal `entidades_snapshot` en su `config/webhook.php` → **todo push de snapshot encolado se perdia** (el job daba "DONE" y no pasaba nada).
- Los pushes que si llegan (los que salen de un request, con la cola en `sync` de las pruebas) si llegaban: la diferencia era el worker, no el codigo.
- **Regla**: `docker compose build crm-worker && docker compose up -d --no-deps crm-worker`. Y el `queue:work` es un proceso vivo: recrear la imagen no alcanza, hay que recrear el contenedor.

### Actualizar el directorio desde los CSV, sin migraciones (28-dic)
- **El problema**: los importadores de CSV son seeders, y `EntidadCsvSeeder` **borra** las entidades que el CSV menciona y las vuelve a crear (con ids nuevos). Sobre la base VIVA eso se lleva el enriquecimiento, las asignaciones, las fusiones y rompe los ids (las oportunidades y los contactos apuntan por id).
- **El comando nuevo**: `crm:actualizar-csv` (`--dry-run`, `--solo=entidades|oportunidades`). Los clientes se emparejan por el **NIT base de 9 digitos** (el CSV trae la base; la base ya trae el NIT completo con el digito) → actualiza solo los datos de la ficha (nombre, direccion, comercial, ciudad, logo, tipo, estado, cliente_desde), nunca `identificacion`/`nit`/el id/las asignaciones, y el **enriquecimiento solo se rellena** (el dominio de la ficha manda). Las "Propia" no se tocan y un match ambiguo se reporta como conflicto.
- **Las oportunidades** ya eran un UPSERT por codigo: el problema era el **mapa de entidades**, que incluía las fichas **enterradas** (ganaba la ultima): despues de las 14 fusiones, el import habria apuntado oportunidades a fichas muertas o creado duplicadas. Ahora el mapa resuelve contra las **vivas** y una enterrada resuelve a su sucesora por el `entidad.nit` (la fusion deja el mismo NIT en las dos).
- **Trampa de Laravel**: `Command::call(Seeder::class)` NO le pasa el comando al seeder → los seeders que usan `$this->command->info()` se les cae el output. Hay que hacer `app($seeder)->setContainer(...)->setCommand($this)->__invoke()`.
- El `--dry-run` de las oportunidades corre el import dentro de una transaccion que se deshace al final (el import no dispara nada fuera de la base).
- **Las dos fuentes de CSV (no son la misma)**: (a) `storage/app/import/` = los exports **del cliente**, los frescos: `Cotizaciones 2026 (3)__Base.csv` (30.949 filas, +2.028 contra el del repo), `Cotizaciones 2026 (3)__Item.csv` y `facturacion_2026 (Reparado)__Clientes.csv` (209 clientes con su contacto). Vienen en **Windows-1252** y con **coma**: el parser deduce el separador, arregla la codificación (si no, "Bogotá" llegaba como "Bogot?") y desambigua las cabeceras repetidas ("Correo" dos veces → `correo` y `correo_1`). (b) `database/csv/` = los del repo (junio/julio), los que lee el seed.
- **Radiografia sobre `minerva` (dry-run, no escribe)**: clientes del repo → 36 se actualizarian, 101 sin cambios, 3 filas viejas, 1 conflicto (la marca). Clientes del export de facturacion → **166 se actualizarian, 13 nuevos, 21 filas viejas (de fichas fusionadas) protegidas, 0 conflictos**. Oportunidades (repo) → 2.551 importadas y **295 rechazadas**: son las filas con sufijo de version (`GC-01-2023-017 v2`), que el import rechaza porque el codigo no es `GC-{SS}-{YYYY}-{NNN}`. El codigo base de cada una YA esta en el CRM (version 0) y **no se toco la validacion**: aplicarlas haria que `postProcessVersions()` marcara las 295 bases como Inactiva. Es decision del dueno.

### El `/me` incompleto (el NIT y el rol por tenant)
- Mercury documento el contrato de los tenants: `[{id, nombre, tipo_relacion, rol, apps}]`. El CRM mandaba solo `{id, nombre, dominio, linea, apps}` → el `/me` llegaba con `tipo_relacion`, `rol` y el NIT en **null**.
- Ahora cada tenant lleva `identificacion` (el NIT), `tipo_relacion` ('pertenece' para el cliente, 'asignado' para el equipo) y `rol`/`rol_id` (el rol que el usuario tiene en las apps de ese tenant: el explícito de `usuario_app_rol`; si no, el global). Mercury los conserva (`_normalize_tenants` los descartaba).
- El bundle se sirve del snapshot (`user_identity_snapshot`): para que el cambio llegue hay que **re-pushar** el snapshot (`crm:refresh-user-identity-snapshot`).
- La marca de una empresa: `entidad.empresa_id` (FK a si misma). Una marca (Deseguridad.net) no tiene NIT (es el de su sociedad: Tecnoinnsoft) pero sí ficha propia.
- **El filtro genérico `where($campo, $valor)` NO es un `whereIn` con un array** (filtra por el primero): el filtro por categoría de persona se resuelve en `EloquentUsuarioRepository::applyFilters` (los roles de la categoría, con `whereIn`).
- El enriquecimiento (CIIU, clase de riesgo, sector, cámara, matrícula) lo puede **corregir** quien tenga el permiso `entidad.enriquecer` (el PUT lo acepta; sin permiso devuelve un 422 explícito, no un no-op silencioso).

### El NIT que leen las apps (la cadena de la allowlist)- `entidad.identificacion` (CRM) → `EntidadesSnapshotEmitter` → `mercurio_entidades_snapshot.identificacion` (espejo de Mercury) → la app arma su allowlist por NIT. **Si el CRM no lo tiene con la misma forma que la app, la allowlist sale vacía.**
- El enriquecimiento escribe el NIT de **9 dígitos** (la base). La app lo tiene con **10** (base + dígito de verificación). El DV de la DIAN: pesos 3,7,13,17,19,23,29,37,41 de derecha a izquierda, `dv = 11 - (suma % 11)`, y **si da ≥10 → 0** (el NIT de la casa es 900935453-0). El MCP mapeaba el resto 11 a "1" (mal) → consultaba un NIT inexistente; corregido.
- `crm:nit-con-dv` pone el NIT completo en `identificacion` y **empuja el snapshot** (sin el push, el NIT nuevo no llega a la app). `identificacion` es UNIQUE: cuando dos empresas comparten NIT (las dos marcas de la casa) lo reporta.
- El espejo de Mercury tenía **67 filas** (no el directorio entero) y a AVAL (2197) no estaba: por eso su NIT no llegaba.

### El incidente del 23-dic: el login en 502 (tres capas, no una)
1. **Un fix en el archivo no es un fix en producción**: el opcache tiene `validate_timestamps=Off`, así que sin recargar el FPM (`kill -USR2` al master) sigue el código viejo. Un `Undefined variable $userId` en el bundle estuvo sirviéndose 40 minutos → el `/me` daba 500 → las apps (CRM, Janus, Vesta) daban 502.
2. **Leer el log entero tumba la API**: `laravel.log` llegó a 274 MB; un `awk` sobre el archivo **toma el lock** → cada request que loguea se bloquea → el pool del FPM (10 workers) se satura → `/up` tarda 60 s. El log ahora rota por día (`LOG_STACK=daily`) y el grande quedó en `laravel.log.gigante-20261223`.
3. **El bind mount de Windows se wedgea**: leer un archivo del mount tardó 4,2 s y la carga del host subió a 19 (procesos en D) → la API no respondía. Se recupera recreando los contenedores (remontan el mount). La causa: la I/O pesado (la suite, el enriquecimiento) sobre 9p.
4. **El `/me` es el camino caliente**: 84 consultas (una por app y tenant) → 31 s → las apps dan timeout. Ahora los roles por app se leen en UNA consulta → 0,6 s.
5. **La suite compite con la producción**: correr phpunit con `minerva` en servicio satura la base y el mount. La maté en mitad del incidente.

### El segundo factor (2FA) — la puerta estaba a medias
- El CRM ya mandaba el codigo por correo y el broker de Mercury ya lanzaba `TwoFactorRequired`; lo que faltaba era **la puerta**: el router no aceptaba el `code` del reintento y el reto se caia en un `internal_error` con traceback, y el front lo trataba como un fallo mas (la persona con 2FA no podia entrar).
- Mercury: `LoginRequest.code`, el router lo pasa al broker, y `TwoFactorRequired` -> 401 `{detail:{success, error, detail, request_id}}` (`two_factor_required`) o 429 (`two_factor_rate_limited`: no se mando ningun codigo, hay que esperar).
- El front: el paso del reto (pide el codigo, reintenta con el mismo correo y contrasena), el aviso del reto no es un error, y en el paso del codigo se muestra la frase del servidor.
- **Verificado de punta a punta contra el CRM real**: login -> 401 con el reto -> el codigo llega a Mailpit -> el reintento emite el token -> un codigo malo vuelve a pedirlo.
- La app NO recarga el codigo en caliente (uvicorn sin `--reload`): hay que **reiniciar el contenedor** de Mercury para que tome el codigo nuevo.

### El bundle de tenants no viaja en el JWT (el spec mentia)
- El spec `crm-me-tenant-enrichment` exigia el claim `tenants` en el JWT, pero desde el hotfix "slim JWT" (2026-10-15) el JWT lleva solo `sub`, `email`, `crm_token`, `iat`, `exp` y UN `tenant_id`: con el bundle entero en la cabecera, cada peticion a Janus superaba el limite de 8 KB de nginx (HTTP 431).
- El bundle vive en la **respuesta del login** (`data.apps`, `data.tenants`) y en el **blob de sesion** (Redis, `mercurio:jwt:{sha}`). El gate del SSO no se rompio: hidrata `tenants[].apps` desde la cache de identidad de Janus antes de comprobar la pertenencia.
- El drift era invisible en la app y visible en la verificacion: 3 tests de `test_apps_aggregation.py` seguian exigiendo el claim. Actualizados al contrato vigente + propuesta de cambio en `openspec/changes/fix-slim-jwt-tenants-contract/` (la convencion del repo: el spec se cambia por propuesta, no a mano).

### El código del CRM sale de la IMAGEN (el mount de 9p lo mataba)
- Con el código servido por el bind mount de Windows, **leer un archivo costaba 0,3-4 s**: cada request pagaba el arranque de la app entera (el `/up` tardaba 0,5-4 s) y el canje de Mercury (que corta a los 5 s) daba **502**. El log gigante (274 MB) sobre el mount lo empeoraba: escribirlo cuesta segundos.
- Ahora el compose **no monta el código**: la imagen lo hornea (el Dockerfile ya copiaba el codigo y el `vendor` con `--optimize-autoloader`), y solo se montan `docker-entrypoint.sh`, `docker/`, el `.env`, `storage/` (logs y caches) y `tests/`.
- **Para que un cambio del código se vea**: `docker compose build crm` + `docker compose up -d --no-deps crm crm-worker` (con `--no-deps`: sin eso el compose quiere recrear mariadb y choca con el contenedor de otro proyecto).
- El `.dockerignore` ahora excluye `storage/` (289 MB: el log gigante se iba a copiar a la imagen).
- La config de las pruebas (`phpunit.local.xml`, con la clave de la base de pruebas) vive DENTRO del contenedor: se monta desde `storage/app/phpunit.local.xml` para que no se pierda al recrear.

### El `environment:` del compose PISA al `.env` (la misma trampa dos veces)
- En el CRM: el compose decia `DB_USERNAME=root` → cambiar el `.env` a `minerva_app` (sin `DROP`) no hizo nada: la app seguia siendo root.
- En Mercury: el compose decia `CRM_TIMEOUT=5.0` (el `.env` decia 30) → el canje se caia justo en el limite y el login daba **502** (la app tardaba 4 s por el bind mount de Windows, no era una caida).
- Regla: un valor que cambia en un contenedor se cambia en el compose (o se saca de ahi para que lo tome el `.env`), se **recrea** el contenedor y se verifica con `printenv` DENTRO.

### Dónde se revisa cada cosa (en la pantalla)- Las que no están en el registro: Directorio → filtro **"Enriquecimiento: No encontradas en el registro"** (861; el botón "Reenriquecer las no encontradas" las reintenta en lote).
- Las que el registro devolvió con candidatos: filtro **"Con homonimia (eligen la razón social)"** (229) → la ficha abre el modal de homonimia para elegir la razón social.
- Las 13 parejas con el mismo NIT (dos fichas de la misma empresa): **Directorio → filtro "Con el mismo NIT (duplicadas)"** → cada par ofrece "Unificar" o "No son la misma empresa". Antes solo estaban en `storage/app/parejas_mismo_nit.csv` y en el plan (`seguro=0`).

### Base, despliegue y ramas
- `minerva` es PRODUCCIÓN: no se corren migraciones ni seeds ahí (solo la base aislada de tests). El `PermisoSeeder` con las rutas nuevas **ya corrió en `minerva`**; falta correrlo en los demás ambientes al desplegar. La migración de `nit_verificado_at` (aditiva, una columna) sí la aplicó el entrypoint al recrear el contenedor.
- PR #30 mergeado; #24 sigue abierto; **#33 mergeado** (la unificación de duplicadas, `7978691`). Front: **PR #8 mergeado** (`93e8d3b`).
- El `main` local estaba 275 commits atrasado (nadie lo actualizaba): `git branch -f main origin/main` lo deja en su lugar sin tocar el árbol.
- La CI del CRM sigue roja por cosas previas (MariaDB del runner que no levanta + `DashboardTest`): no es señal. La del front (`build`) pasa en 21 s.

### Campaña de frío (resumen)
- Motor de campañas, multi-buzón con cuotas por minuto, tracking (pixel/apertura), boletin, rebotes y DMARC: implementado y probado. El piloto TIS-200 cerró.

## Key Discoveries
- **El comodín `*` ya no es el proxy de admin**: el rol por app es la única fuente de verdad de "quién administra qué app"; el staff sin rol por app no ve ninguna app.
- **Un bundle servido desde un snapshot sobrevive al cambio de rol**: hay que invalidarlo (`forgetCached`) en cada mutación de identidad.
- **La categoría staff/cliente no necesita columna**: `config/alcance.php` alcanza.
- **`orWhere(closure)` no es subquery en Laravel** (es `orWhereExists`): el conteo de apps de un staff salía mal.
- **`appsDe` staff contaba `app_entidad` sin joinearla** → veía apps de otras marcas.
- **Un alcance comercial no sirve para una acción de administración**: el buscador de la ficha necesita su propio ámbito, y el permiso es lo que lo habilita (el rol Cliente, que consulta y no administra, no lo consigue).
- **El front inventa el rol**: el login manda `rol_id: 1` a pelo → todos aparecen como "Super Administrador" y ven menús que el backend les niega. La respuesta del login de Mercury YA trae el `rol_id` real; el mapa de roles del front solo conoce super_admin/comercial/operaciones/admin. **No se tocó**: el menú del front debería derivarse de los permisos reales del CRM (`/me/identity` → `permisos`) y eso es decisión de producto del dueño.
- **Una búsqueda silenciosa parece rota**: sin estado de carga ni "sin resultados" no se distingue "no hay" de "no funciona".
- **React Query con la misma clave y otra consulta se queda con la respuesta vieja** → la pantalla parece congelada: la clave debe llevar los parámetros.
- **El reset de la base de dev se lleva los `entidad_usuario` de los usuarios creados a mano** → sin cartera, el alcance queda en 0 y las pantallas "vacías" parecen un bug.
- **Un 504 en este CRM es un error, no lentitud** (la página de error se cuelga con `APP_DEBUG=true`).
- **La app se conectaba como `root`: ningún guard de código resiste** (con `--force` se salta todo). La capa que sí resiste es el **privilegio de MySQL**: sin `DROP`, `migrate:fresh` no puede borrar las tablas aunque el código lo deje pasar.
- **La guarda tiene que conocer el nombre de la base de verdad**: el `DB_DATABASE` del `.env` del contenedor, no el de un `.env` de ejemplo. Y `db:seed` NO se puede bloquear: el entrypoint lo corre en cada arranque.
- **Un plan de unificación puede quedar viejo sin que se note**: 104 de sus 315 filas eran la MISMA pareja repetida (el plan exporta dos veces la que coincide por NIT y por nombre) y 17 apuntaban a entidades que ya no existían. Hay que **contar lo que se descarta, no descartarlo en silencio**.
- **Antes de aplicar un plan contra la base: confrontar el plan con los datos de HOY** (nombre de cada entidad del plan contra el nombre actual). 288 coincidieron y las 27 diferencias eran 17 entidades inexistentes + 10 diferencias de codificación del CSV: ninguna pareja apuntaba a otra empresa.
- **El plan de unificación exporta cada pareja DOS veces** cuando coincide por NIT **y** por nombre (101 de las 315 filas): el plan tiene 214 parejas únicas, no 315.
- **El plan es más viejo que la base**: 17 de las 214 parejas apuntan a entidades que ya no existen (la base se reseteó después de armarlo) → se saltan y se reportan.
- **El `rol_id: 1` del front**: el front inventa el rol de todo el mundo.

## Files Created
- CRM: `app/Application/Services/{IdentidadTenantService,MultiAppRbacService,TelefonoNormalizador,MergeEntidadesService}.php`, `app/Application/UseCases/Me/GetMyIdentityUseCase.php`, `app/Application/UseCases/Usuario/AsignarRolEnAppUseCase.php`, `app/Infrastructure/Webhook/IdentitySnapshotEmitter.php`, `app/Infrastructure/Persistence/Concerns/ScopeCarteraComercial.php`, `app/Http/Controllers/API/FusionarEntidadController.php`, `database/seeders/PermisoSeeder.php`, `database/migrations/2026_12_28_090000_add_nit_verificado_at_to_entidad_table.php`, `tests/Feature/API/{EntidadBusquedaAdminTest,FusionarEntidadesTest}.php`.
- Front: `src/pages/{RolesPorAppPage,UsuariosPage,LoginPage,DirectorioPage}.tsx`, `src/components/UnificarEntidadesModal.tsx`, `src/api/{crmApi,mercuryApi}.ts`.
- Mercury: `fastapi-backend/routers/crm_auth.py`, `fastapi-backend/auth/token_broker.py`, `fastapi-backend/models/LoginRequest.py`, `fastapi-backend/crm_client.py`.

## How to Proceed
1. **Ficha de Cliente**: verificada en el navegador (buscar, elegir, la etiqueta aparece) — el buscador ya no es mudo y la entidad elegida no desaparece.
2. **Decisión de producto del dueño**: menú del front derivado de los permisos reales del CRM, no del `rol_id: 1` hardcodeado.
3. **Al desplegar**: correr `db:seed --class=PermisoSeeder` en los demás ambientes (en `minerva` ya corrió).
4. **Vesta**: el fuente y `deploy/dist/vesta` ya leen `apps[].rol`, pero sus constantes de fallback (5/6/7) no existen en el CRM (hoy Cliente=5, Psicólogo líder=6, Psicólogo=7, Administrador de app=8, Sin acceso=9).
5. **Unificación**: las 194 parejas seguras YA se aplicaron. Las 14 parejas con el mismo NIT que quedan vivas se resuelven AHORA desde la pantalla (Directorio → "Con el mismo NIT (duplicadas)"). Ojo con la pareja de la casa (Tecnoinnsoft ↔ Deseguridad.net): sale de la vista "Propia", pero si se cambia el filtro de estado a "Todos" aparece → esa se IGNORA (no son la misma empresa: la marca tiene su propia ficha, relacionada por `empresa_id`).
6. **Esperando al dueño**: 20 clientes del CSV ausentes, rampa de DMARC (`pct=25 → 50 → 100`), y la decisión del menú del front.
7. **Credenciales**: `minerva_app` (app) y `minerva_test` (suite) quedaron creadas en MariaDB; las claves están en el `.env` del host (`D:\desarrollo\crm-laravel\.env`) y en `phpunit.local.xml` (dentro del contenedor, con una copia en `storage/app/phpunit.local.xml`, ignorado por git), **fuera de git**. Respaldo de `minerva` antes de la unificación: `%TEMP%\opencode\minerva_backup_2026-12-22.sql` (9,4 MB). Si el contenedor se recrea, `phpunit.local.xml` se pierde: está la copia.
8. **Tests**: base aislada `crm_testing_mine` vía `docker exec -u www-data minerva-backend vendor/bin/phpunit -c /var/www/html/phpunit.local.xml <archivos>`; el config va DENTRO del contenedor y sin BOM. Mercury: 32 verdes con 11 rojos preexistentes (falta el claim `tenants` en el JWT slim). La CI del CRM está roja desde el 16-oct por causas preexistentes → no sirve de señal.
9. **No commitear el trabajo de otra sesión** (digest semanal, `app/Operacion/`, `config/digest.php`, `.atl/`, `tools/`, `routes/console.php`).

## Lecciones Aprendidas
- **Opcache del FPM con `validate_timestamps=Off`**: editar PHP no cambia nada hasta recargar el FPM (`kill -USR2` al master; el PID hay que sacarlo en el momento). Un 404 en una ruta nueva es eso, no un bug de rutas.
- **PowerShell 5.1 mete BOM**: `Set-Content -Encoding utf8` rompe el XML de PHPUnit y deja un JSON con body vacío. Usar `ascii` o `UTF8Encoding($false)`.
- **`crm_testing` es base compartida entre sesiones de agente**: dos suites en paralelo se borran las tablas. Aislarse con la base propia y el config dentro del contenedor.
- **No correr la suite en la ventana de envío**: el suite y el motor compiten por el bind mount de Windows y el motor se CUELA (estado D, `wchan = p9_client_rpc`), no solo se frena.
- **Un log que no se puede escribir tumba la petición**: el log diario lo crea el primero que escribe (root) y www-data no lo puede abrir → 504 en toda la API. El logger va envuelto en try/catch; correr el suite como www-data.
- **Un `TRUNCATE` dentro de un seeder rompe cualquier test transaccional** (es DDL y commitea): el seeder de tests siembra lo mínimo con `firstOrCreate`.
- **Una prueba que depende de datos sembrados no es hermética**: correr el test **solo** antes de culpar a un cambio.
- **Los tests que grep el código son falsos positivos**: el patrón sigue encontrándose en un bloque comentado. Probar el **comportamiento**.
- **Una columna sin calificar dentro de un subquery se amarra a la tabla del subquery**: calificar siempre (`entidad.id`).
- **Un permiso no puede depender de que la petición traiga otro filtro**: los permisos van en su propio método, llamado siempre.
- **La ambigüedad no se resuelve adivinando**: un usuario con dos marcas no recibe alcance (se queda con su cartera) y se avisa en el log.
- **Entidad ≠ tenant**: una entidad es una empresa del directorio; un tenant es la marca con las apps marcadas (`app_entidad`).
- **Filtrar y luego paginar: el total miente** aunque las filas estén bien.
- **Un `TypeError` con `APP_DEBUG=true` se disfraza de timeout**: mirá el error real antes de culpar a la base.
- **Un modelo que se deprecó como subclase rompe el type hint**: tipar contra el modelo canónico acepta las dos clases (`personal_access_tokens.tokenable_type` quedó partido).
- **`docker logs --since` no es confiable sobre un log enorme**: para "cuándo corrió por última vez", leer `--tail` y parsear la marca de tiempo.
- **`restart: unless-stopped` no revive lo que tiene `restart: no`**: hay que arrancar 5 contenedores a mano, en orden (`docker start`, nunca `docker compose up`; **nunca `down -v`**).
- **Nunca pases un archivo UTF-8 por `Get-Content`/`WriteAllText`**: la consola usa la codepage ANSI y rompe los caracteres. Editar con la herramienta de edición o con Python.
- **El stderr de un comando nativo aborta el script en PS 5.1** (`2>$null` no alcanza): bajar `$ErrorActionPreference` mientras corre.
- **Arreglar el mojibake por región, nunca por archivo**: un archivo puede tener texto bueno junto a texto roto.
- **Antes de cargar 7.000 filas, leé los guards de los generadores de código**: un tope de 999/año cortó la carga en seco sin que nadie lo notara.
- **Antes de construir una integración, medí su rendimiento sobre el dato real**: la ruta de las cámaras "funcionaba" pero cubría ~7 % de la base.
