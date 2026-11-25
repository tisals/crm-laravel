# Enriquecimiento de entidades (complemento de prospectos)

Guía operativa del "complemento de datos": cómo se enriquece una entidad con los
datos públicos de la empresa (NIT, CIIU, número de empleados, clase de riesgo
ARL y sector económico) y de dónde sale cada dato.

## Dónde queda cada dato

El enriquecimiento **completa la entidad**: no hay tabla anexa.

| Dato | Dónde vive |
|---|---|
| NIT del registro, CIIU principal, CIIUs (4), clase de riesgo, sector, cámara, matrícula, estado del pipeline, fecha y fuente | **`entidad`** (columnas propias) |
| Headcount | **`entidad.cantidad_empleados`** (columna que ya existía) |
| Canales de contacto (tel, móvil, email, web, redes, dirección) | **`entidad_canal`** — una fila por canal, con su `tipo` |
| Sedes | **`lugares_entidad`** (ya existía, con sus 5 endpoints) |

> `entidad.identificacion` conserva su índice **UNIQUE** y no se toca con el
> enriquecimiento: el NIT del registro va a `entidad.nit`, que es **no
> único** a propósito — la misma empresa aparece como varias entidades (33
> NIT ya están repetidos, uno en 7). Con un índice único ahí el backfill
> reventaría con *duplicate key* en la segunda fila.

## Fuentes de datos

| Dato | Origen |
|---|---|
| NIT, razón social, cámara de comercio, **hasta 4 actividades CIIU** | **Registro nacional** — Socrata `c82u-588k` ("Personas Naturales, Personas Jurídicas y Entidades Sin Ánimo de Lucro", Confecámaras, 9.466.228 registros) |
| Número de empleados, descripción de la actividad, ciudad | **Socrata** `jdru-qe2j` ("Empresas con Empleados", Cámara de Comercio de Pereira) — solo Risaralda |
| Clase de riesgo (1..5) | **Decreto 768/2022** — Tabla de Clasificación de Actividades Económicas (`database/csv/decreto_768.csv`) |
| Sector económico (Primario / Secundario / Terciario) | Derivado del CIIU **primario**: letra de sección o división DANE (`CiiuSectorResolver`) |
| Tasa ARL, tarifa y demás cálculos | **No forman parte de este módulo** |

> El dataset `jdru-qe2j` es **regional** (Cámara de Comercio de Pereira), así que
> sólo aporta empleados y descripciones. La cobertura nacional la da el
> registro de Confecámaras, que además publica las actividades registradas.

## Una empresa puede tener hasta 4 actividades

El registro publica **cuatro** actividades por empresa: la primaria, la
secundaria, la tercera y la cuarta. No es un caso raro: **el 53,6 %** de las
3.940.819 empresas activas del registro tiene más de una actividad
registrada.

| Campo | Significado |
|---|---|
| `ciiu_codigo` | la actividad **primaria** (la principal de la empresa) — de ella sale el sector económico |
| `ciiu_codigos` | la lista completa, primaria primero (columna `entidad.ciiu_codigos`) |

**La clase de riesgo es la más alta entre las actividades registradas.** El
Decreto 768/2022 clasifica cada *actividad*, y el nivel que le aplica al
empleador es el de mayor riesgo: las clases van de **I (mínimo)** a
**V (máximo)**, así que "mayor riesgo" es el **número más alto**.

Ejemplo real: `PAYNET S.A.S` tiene `6202` (software → I) como actividad
principal y `5310` (almacenamiento → IV) como secundaria → la clase que
aplica es **IV**, no I.

Las actividades que el Decreto no clasifica (CIIU desconocido, o un CIIU con
varias clases que la descripción no alcanza a desambiguar) se descartan: nunca
bajan el resultado.

## Endpoints

Todos requieren `auth:sanctum` (y el middleware `rbac`).

### `POST /api/v1/entidad/{id}/enriquecer`

Dispara el enriquecimiento. Por defecto **encola el job** y responde `202`:

```json
{
  "success": true,
  "data": {
    "entidad_id": 2609,
    "enrichment_status": "pending",
    "queued": true,
    "event_id": "0e4c…"
  }
}
```

Body (todo opcional):

| Campo | Efecto |
|---|---|
| `dominio` | sobreescribe el dominio de la entidad |
| `razon_social_or_nit` | resuelve la empresa por nombre o NIT (no por dominio) |
| `sync` | `true` ejecuta el pipeline en línea y devuelve el resultado |

Con `sync: true` (o `razon_social_or_nit`) la respuesta es `200` con el payload:

```json
{
  "success": true,
  "data": {
    "nit": "9017715236",
    "razon_social": "LA VIDA SABE A PANISSE S.A.S.",
    "numero_empleados": 103,
    "ciiu_codigo": "5611",
    "ciiu_codigos": ["5611", "4711", "4923"],
    "ciiu_descripcion": "Expendio a la mesa de comidas preparadas",
    "clase_riesgo_num": 3,
    "clase_riesgo_desc": "III",
    "sector_economico": "Terciario",
    "fuente_origen": "socrata",
    "enriquecido_at": "2026-11-18T13:34:44+00:00"
  }
}
```

`422` con `error: "no_dominio"` cuando la entidad no tiene dominio y el body no
trae `dominio` ni `razon_social_or_nit`.

### `GET /api/v1/entidad/{id}/enriquecimiento/candidatos`

Los candidatos de la homonimia (el dominio coincidió con más de una empresa):

```json
{ "success": true, "data": [ { "razon_social": "…", "nit": "…", "camara_comercio": "…", "ciudad": "…", "fuente_origen": "socrata" } ] }
```

`404` si no hay una decisión pendiente (`enrichment_status != 'needs_selection'`).

### `POST /api/v1/entidad/{id}/enriquecer/seleccionar`

Resuelve el candidato elegido:

```json
{ "candidato": { "razon_social": "Tecnoinnsoft S.A.S.", "nit": "900123456" } }
```

`200` con el payload de enriquecimiento, `422` si el body no cumple el shape.

## `enrichment_status` (en `EntidadResource`)

| Valor | Significado |
|---|---|
| `pending` | todavía no se ha enriquecido |
| `enriched` | enriquecimiento persistido |
| `needs_selection` | hay candidatos esperando que el usuario elija |
| `failed` | el pipeline falló (MCP caído, sin candidatos) |
| `skipped` | el filtro de Habeas Data excluyó el payload |

> `failed` significa **"el registro no la tiene y no tenemos datos"**. Una
> entidad que ya tiene el enriquecimiento (o una homonimia pendiente)
> **conserva su estado**: un reintento que transitoriamente no encuentra
> nada no puede tapar lo que ya está ahí. (Antes sí lo tapaba, y el front
> escondía datos que la entidad tenía cargados.)

## Cuándo se dispara solo

- Al **crear** una entidad con nombre legal → se encola el job.
- Al **actualizar** una entidad cuyo payload trae `dominio` **o `nombre`** → se encola el job.

> El disparador es el **nombre legal**, no el dominio: el registro matchea
> por razón social y no publica dominios. Sólo el 69,5 % de las entidades
> tiene dominio (745 jurídicas no) y el 100 % tiene nombre, así que exigir
> el dominio dejaba fuera a un tercio del directorio.

El job corre en la cola `webhooks` (`tries: 3`, backoff 60/120/180 s). En
desarrollo el worker lo levanta el servicio `crm-worker` del compose.

## El flujo

```
kill-switch (EMIT_EMPRESAS_ENRIQUECIMIENTO)
 └─ cache por el término de búsqueda (el nombre legal; 24 h) ── hit → persiste + evento → fin
 └─ lock 10s / block 5s (anti-stampede) → re-check del cache
     └─ ATajo por NIT (la identificacion del CRM es el NIT del registro)
        │  ├─ la empresa NO está activa en el registro → se enriquece igual
        │  │  (el registro es la autoridad sobre el nombre actual: una marca
        │  │   o un nombre viejo no es motivo para rechazar)
        │  └─ está ACTIVA pero el nombre no se parece → needs_selection
        │     (pregunta a una persona; no se enriquece a ciegas)
    └─ MCP buscarPorDominio(dominio, nombre)
       ├─ 0 candidatos → failed (se persiste: el front ofrece la búsqueda)
       ├─ >1 → needs_selection (+ candidatos) → el usuario elige
       └─ 1 → MCP consultarEnriquecida(nit o razón social)
                └─ filtro Habeas (mask / exclude / raw según tipo_persona)
                   └─ Decreto 768/2022 → clase = la MÁS ALTA entre las 4 actividades
                      └─ sector del CIIU primario
                         └─ persiste en entidad + cache + evento EmpresaEnriquecida
```

Cuando la homonimia (o la ausencia de la empresa) requiere una decisión
humana, el front ofrece la búsqueda manual:
`GET /api/v1/entidad/{id}/enriquecimiento/buscar?razon_social=…` →
`POST /api/v1/entidad/{id}/enriquecer/seleccionar` (por NIT).

### Las tres reglas del atajo por NIT

| Regla | Por qué |
|---|---|
| El NIT se busca **indexado** (`nit = '...'`, 0,3 s) | El `replace(nit,'','')` mata el índice: 4-9 s (y 40+ cuando el registro va lento) |
| La vía del NIT **no filtra por `estado_matricula`** | El NIT identifica a la empresa y su estado es parte de la respuesta, no un filtro: una cancelada también se enriquece, para que el CRM la dé de baja |
| El estado se guarda en `entidad.estado_registro` | Sin eso el CRM no sabe qué empresas están muertas |

## Habeas Data (Ley 1581/2012)

`EMPRESAS_MCP_HABEAS_DATA_MODE`:

| Modo | Efecto |
|---|---|
| `mask` (default) | para personas naturales se enmascaran NIT y PII |
| `exclude` | la persona natural se excluye del enriquecimiento (`skipped`) |
| `raw` | sin enmascarar |

## La clase de riesgo puede venir en `null`

La clase pertenece a la **actividad**, no al código CIIU: 129 de los 493 códigos
del Decreto llevan **más de una clase** y se distinguen por la descripción de la
actividad. Cuando la descripción no alcanza (o la actividad no está en la tabla),
la clase queda en `null` y el resto del payload (NIT, empleados, CIIU, sector)
se conserva. La descripción es el campo `ciiu_descripcion` del payload.

Esto es un **techo de datos**, no un defecto del pipeline: el Decreto
distingue las clases a nivel de **subactividad de 7 dígitos** y el registro
sólo publica el CIIU de 4. Con los datos públicos disponibles se resuelven
**366 de los 493 códigos** (74,2 %).

## Canales de contacto

`entidad_canal` lleva un canal por fila, con su `tipo`:

```json
{ "entidad_id": 2073, "tipo": "instagram", "valor": "instagram.com/ziellointimo",
  "etiqueta": null, "es_principal": true, "fuente": "migracion", "estado": "Activo" }
```

Tipos: `telefono`, `movil`, `whatsapp`, `email`, `web`, `facebook`,
`instagram`, `linkedin`, `twitter`, `tiktok`, `youtube`, `direccion`, `rut`,
`otro`.

Se lee en `GET /api/v1/entidad/{id}/canales`. Hoy la tabla se sembró con lo
que el CRM ya tenía (104 direcciones y 16 redes sociales); el resto depende
de que el pipeline de extracción cargue los canales — esa es la siguiente
tanda, no está en este módulo.

> Las columnas legacy `entidad.direccion`, `entidad.email`,
> `entidad.telefono` y `entidad.red_social_url` **se conservan**: otros
> módulos las leen. `entidad_canal` es la vista completa, no un reemplazo.

## Sedes

Las sedes van en **`lugares_entidad`** (tabla y endpoints preexistentes:
`GET|POST /api/v1/entidad/{id}/lugares`, etc.). No se creó ninguna tabla
para ellas. Hoy está vacía: el registro nacional publica la matrícula y la
cámara de comercio, pero no las direcciones de cada sede.

## Backfill

```bash
# Encolar el enriquecimiento de las entidades con nombre legal
docker exec minerva-backend php artisan crm:enrich-entities

# Re-enriquecer las que ya tienen datos (re-consulta el registro, salta la caché)
docker exec minerva-backend php artisan crm:enrich-entities --force

# Sólo un estado (la acción "reintentar las que fallaron" del directorio)
docker exec minerva-backend php artisan crm:enrich-entities --estado=failed
docker exec minerva-backend php artisan crm:enrich-entities --estado=needs_selection

# Sólo las primeras N, o una sola entidad
docker exec minerva-backend php artisan crm:enrich-entities --limit=100
docker exec minerva-backend php artisan crm:enrich-entities --id=144
```

Los jobs van a la cola `webhooks`; el worker del compose (`crm-worker`) los
procesa. Con el cliente corregido (ver "Cómo se busca la empresa") el
registro responde en **0,3 s** con el prefijo indexado, y el backfill corre a
**~12-40 entidades por minuto** con dos workers.

> Si el MCP se cae, el job **se reintenta** (3 intentos, backoff 60/120/180):
> una caída de infraestructura no es un "no encontrada". Antes el pipeline se
> tragaba el error y el job se consumía sin hacer nada.

> El modo `sync: true` del endpoint da **504**: nginx usa fastcgi con 60 s y
> la consulta al registro puede tardar más. El flujo asíncrono (202 + worker)
> es el que funciona.

## Cómo se busca la empresa

El registro matchea por **razón social**, y el nombre del CRM no siempre es
la razón social (el CRM guarda marcas). La búsqueda (`mcp_server/src/empresas_colombia/rues_dump.py`)
es una escalera de tres pasos, del más rápido al más exacto:

| Paso | Consulta | Cuándo |
|---|---|---|
| 1. Prefijo | `upper(razon_social) LIKE '<nombre crudo>%'` | indexada, **0,3 s** |
| 2. Prefijo corto | el mismo prefijo con 3, 2 y 1 palabras | indexada |
| 3. Escaneo lento | `replace(...) LIKE '%<nombre normalizado>%'` | **~9 s**, sobre 9,4 M de filas |

Tres reglas que no se pueden romper (costaron el 38 % del directorio):

1. **El prefijo es el nombre CRUDO** (con la `&`, con los puntos), sólo con
   los acentos transliterados: el registro escribe `SALUD P&P S.A.S` y
   `GRUPO EMPRESARIAL PROTECCION`. Un prefijo armado con las palabras sin
   puntuación (`SALUD P P`) no coincide nunca.
2. **Sin `ORDER BY` + `LIMIT` chico**: la colación de MariaDB ignora la
   puntuación, así que `SALUD P&P` se ordena *después* de todos los
   `SALUD PA…` y el match exacto caía fuera de la página. Con el prefijo
   crudo el conjunto es chico y exacto.
3. **El escaneo lento no es relleno**: encuentra el **24 %** de las que el
   prefijo no ve (los nombres cuyo registro es más largo: `ASOCIACION
   CASAMATA` → `ASOCIACION CASAMATA DE OFICIALES EGRESADOS DE LA ESCUELA
   MILITAR…`). Pide 50 filas, no 5.

> SoQL **no** soporta `regexp_replace` (HTTP 400): la normalización SQL se
> hace encadenando `replace()` y hay que mantenerla sincronizada con
> `normalize()` en Python.

## Un deploy no debe matar los jobs encolados

Las propiedades del job **no** pueden ser `promoted readonly`. Un payload
encolado por la versión anterior llega sin la clave nueva, y una propiedad
readonly sin inicializar es un error fatal al tocarla:

```
Typed property App\Empresas\Infrastructure\Jobs\EnriquecerEmpresaJob::$termino
must not be accessed before initialization
```

Un default en un parámetro promoted **no** ayuda (el default vive en el
parámetro, no en la propiedad). La forma correcta es una propiedad plana con
default: Laravel se salta las claves ausentes al deserializar y el default se
conserva. Además, un término vacío se auto-rescata — el servicio relee la
razón social desde la base y sólo usa el payload como último recurso.

## Lo que ve el front

El contrato que consume la app front está en
[`Api-contrato-enriquecimiento.md`](Api-contrato-enriquecimiento.md): los
campos nuevos de `GET /api/v1/entidad/{id}` y el endpoint de canales.

## Procedimiento de sincronización de la matriz del Decreto

```bash
# 1. La fuente canónica es el CSV; el Excel original está en
#    database/csv/decreto_768.xlsx
# 2. Regenerar el espejo Python:
cd mcp_server
PYTHONPATH=src python3 -m empresas_colombia.matrix_builder \
  --csv ../database/csv/decreto_768.csv \
  --out resources/decreto_768.json

# 3. Verificar que nada quedó desfasado (lo corre el CI):
PYTHONPATH=src python3 -m empresas_colombia.matrix_builder \
  --csv ../database/csv/decreto_768.csv \
  --out resources/decreto_768.json --check

# 4. El lado Laravel lee el mismo CSV (Decreto768Matrix), asi que no hay nada
#    que regenerar del lado de PHP.
```

## Kill-switch

`EMIT_EMPRESAS_ENRIQUECIMIENTO=false` desactiva todo el pipeline (el job no
hace nada y la respuesta es `skipped_kill_switch`).
