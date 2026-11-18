# Enriquecimiento de entidades (complemento de prospectos)

Guía operativa del "complemento de datos": cómo se enriquece una entidad con los
datos públicos de la empresa (NIT, CIIU, número de empleados, clase de riesgo
ARL y sector económico) y de dónde sale cada dato.

## Fuentes de datos

| Dato | Origen |
|---|---|
| NIT, razón social, CIIU, número de empleados, ciudad, cámara de comercio | **Socrata** `jdru-qe2j` ("Empresas con Empleados", Cámara de Comercio de Pereira). Fallback: scraping de **RUES** |
| Clase de riesgo (1..5) | **Decreto 768/2022** — Tabla de Clasificación de Actividades Económicas (`database/csv/decreto_768.csv`) |
| Sector económico (Primario / Secundario / Terciario) | Derivado del CIIU: letra de sección o división DANE (`CiiuSectorResolver`) |
| Tasa ARL, tarifa y demás cálculos | **No forman parte de este módulo** |

> El dataset de Socrata es **regional** (Cámara de Comercio de Pereira). Para
> empresas fuera de Risaralda el camino es el fallback de RUES.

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
| `pending` | todavía no hay fila en `entidad_enriquecimiento` |
| `enriched` | enriquecimiento persistido |
| `needs_selection` | hay candidatos esperando que el usuario elija |
| `failed` | el pipeline falló (MCP caído, sin candidatos) |
| `skipped` | el filtro de Habeas Data excluyó el payload |

## Cuándo se dispara solo

- Al **crear** una entidad con dominio → se encola el job.
- Al **actualizar** una entidad cuyo payload trae `dominio` → se encola el job.

El job corre en la cola `webhooks` (`tries: 3`, backoff 60/120/180 s). En
desarrollo el worker lo levanta el servicio `crm-worker` del compose.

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
