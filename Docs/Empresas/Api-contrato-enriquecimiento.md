# Contrato del API para el front — datos de la empresa

Lo que el front recibe hoy, después de la consolidación del enriquecimiento
en la tabla `entidad`. Todo va por endpoints que el front **ya consume**:
no hay ningún endpoint nuevo para los datos de la empresa.

> Este repo es API-only. El front es la app FastAPI de al lado; este
> documento es el contrato que esa app debe leer.

## `GET /api/v1/entidad/{id}`

Campos nuevos (los que el enriquecimiento resolvió):

| Campo | Tipo | Qué es | Ejemplo |
|---|---|---|---|
| `nit` | string \| null | NIT del registro nacional (Confecámaras) | `"901222067"` |
| `ciiu_codigo` | string \| null | Actividad económica **principal** (CIIU de 4 dígitos) | `"8220"` |
| `ciiu_codigos` | string[] | **Todas** las actividades registradas (hasta 4), la principal primero | `["8220","8299","4741"]` |
| `clase_riesgo_ul_num` | int \| null | Clase de riesgo del Decreto 768/2022 (1..5; **1 = mínimo**, 5 = máximo) | `4` |
| `clase_riesgo_ul_desc` | string \| null | La clase en romano | `"IV"` |
| `sector_economico` | string \| null | Primario / Secundario / Terciario (sale del CIIU principal) | `"Terciario"` |
| `camara_comercio` | string \| null | Cámara donde está registrada | `"BARRANQUILLA"` |
| `matricula` | string \| null | Matrícula mercantil | `"857999"` |
| `sigla` | string \| null | La sigla con la que opera (9,5 % del registro) | `"TECNOINNSOFT"` |
| `tipo_sociedad` | string \| null | La forma jurídica | `"SOCIEDAD COMERCIAL"` |
| `organizacion_juridica` | string \| null | La forma jurídica en palabras | `"SOCIEDADES POR ACCIONES SIMPLIFICADAS SAS"` |
| `fuente_enriquecimiento` | string \| null | `rues` \| `socrata` \| `manual` | `"rues"` |
| `estado_registro` | string \| null | El estado en el registro: `ACTIVA`, `CANCELADA`, `MATRICULA NUEVA, CONSTITUCION POR TRASLADO`... Una empresa que **no** está activa se enriquece igual: el CRM necesita saber que está desaparecida para darla de baja. | `"CANCELADA"` |
| `enriquecido_at` | string \| null | ISO 8601 | `"2026-11-19T20:38:23+00:00"` |
| `enrichment_status` | string | `pending` \| `enriched` \| `needs_selection` \| `failed` \| `skipped` | `"enriched"` |

Campos que **ya existían** y ahora se completan:

| Campo | Qué pasa |
|---|---|
| `identificacion` | El identificador propio del CRM. **No se toca** con el enriquecimiento (es UNIQUE). |
| `cantidad_empleados` | Se llena cuando la fuente conoce el headcount. Hoy sólo el dataset regional de Pereira lo trae, así que suele ir `null`/`0`. |
| `direccion`, `email`, `telefono`, `red_social_url` | Se conservan (los leen otros módulos) y además quedan como canales tipados en `entidad_canal`. |

### La clase de riesgo no siempre viene

La clase pertenece a la **actividad**, no al código CIIU: 129 de los 493
códigos del Decreto llevan más de una clase y se distinguen por la
descripción de la actividad, que el registro público no publica. Con los
datos públicos se resuelven **366 de los 493 códigos (74,2 %)** → el resto
queda en `null` con el resto del payload intacto.

Cuando una empresa tiene varias actividades registradas, la clase es **la
más alta entre ellas** (I = mínimo … V = máximo).

## `GET /api/v1/entidad/{id}/canales`

Endpoint **nuevo**. Los canales de contacto de la empresa, tipados:

```json
{
  "success": true,
  "data": [
    { "id": 1, "entidad_id": 2073, "tipo": "instagram", "valor": "instagram.com/ziellointimo",
      "etiqueta": null, "es_principal": true, "fuente": "migracion", "estado": "Activo" },
    { "id": 2, "entidad_id": 2073, "tipo": "direccion", "valor": "Cra 43A # 18-50",
      "etiqueta": null, "es_principal": true, "fuente": "migracion", "estado": "Activo" }
  ]
}
```

| `tipo` | Valores |
|---|---|
| teléfono | `telefono`, `movil`, `whatsapp` |
| correo | `email` |
| web | `web`, `facebook`, `instagram`, `linkedin`, `twitter`, `tiktok`, `youtube` |
| otros | `direccion`, `rut`, `otro` |

Los canales llegan ordenados: primero los `es_principal`.

## Las sedes

Las sedes van en **`lugares_entidad`**, que ya existía (con sus 5 endpoints
CRUD bajo `/api/v1/entidad/{id}/lugares`). No se creó ninguna tabla para
ellas. Hoy la tabla está vacía: el registro nacional publica la matrícula y
la cámara de comercio, pero no las direcciones.

## Endpoints del enriquecimiento

| Endpoint | Qué hace |
|---|---|
| `GET /api/v1/entidad?enrichment_status=…` | **Filtra el directorio** por estado del enriquecimiento: `pending`, `enriched`, `needs_selection`, `failed`, `skipped`. Sin este filtro no hay forma de llegar a las que esperan una decisión. |
| `POST /api/v1/entidad/{id}/enriquecer` | Dispara el enriquecimiento de **una** entidad. Por defecto encola y responde `202`; con `{"sync": true}` corre en línea (da `504` si tarda más de 60 s — nginx). |
| `POST /api/v1/entidad/enriquecer` | Dispara el enriquecimiento de **varias** (acción masiva del directorio). |
| `GET /api/v1/entidad/enriquecimiento/buscar?razon_social=…` | Busca la empresa en el registro. **Tarda hasta 25 s** en el peor caso (cuando la empresa no está). |
| `GET /api/v1/entidad/{id}/enriquecimiento/candidatos` | Los candidatos de la homonimia, mientras `enrichment_status = 'needs_selection'`. |
| `POST /api/v1/entidad/{id}/enriquecer/seleccionar` | Resuelve el candidato que el usuario elija. |

### Cuántas hay en cada estado

| Estado | Cuántas | Qué hay que hacer |
|---|---|---|
| `enriched` | 1.392 | nada: ya se muestran los datos |
| `needs_selection` | 202 | el usuario elige entre los candidatos (están guardados: la pantalla es inmediata) |
| `failed` | 845 | la razón social del CRM no está en el registro → búsqueda manual |

### El disparo masivo (acción del directorio)

```http
POST /api/v1/entidad/enriquecer
{
  "entidad_ids": [144, 152],        // las que el usuario seleccionó
  "estado": "needs_selection",       // o todas las que estén en ese estado
  "forzar": false,                   // true = reenriquecer aunque ya tengan datos
  "limite": 100                      // tope (máx. 500)
}
```

Respuesta `202`:

```json
{ "success": true, "data": {
  "encolados": 2, "omitidos": 0,
  "entidad_ids": [144, 152], "omitidos_ids": [],
  "estado": null, "forzar": false } }
```

- `entidad_ids` y `estado` son excluyentes en el uso, pero ambos pueden
  venir: si viene `estado`, **manda el estado** (pide toda la población en
  ese estado, hasta `limite`).
- Sin ninguno de los dos → `422`.
- `omitidos` son las entidades que no existen o que no tienen con qué buscar
  (ni dominio ni nombre legal).
- Cada entidad encolada usa su nombre legal como término de búsqueda, o su
  dominio si tiene.

### La pantalla de selección manual

Cuando el pipeline no puede resolver solo —la empresa no está en el
registro con ese nombre, o hay varias con el mismo— la entidad queda en
`needs_selection` o en `failed` y el front ofrece la búsqueda:

```
homonimia  (o no encontrada)
  └─→ GET /entidad/enriquecimiento/buscar?razon_social=ACME
       └─→ el front muestra la lista (razón social, NIT, cámara, ciudad)
            └─→ POST /entidad/{id}/enriquecer/seleccionar {razon_social, nit}
                 └─→ Habeas → Decreto (clase = la más alta de sus 4 CIIU)
                      → persiste en entidad → el front lo ve en la ficha
```

La búsqueda es **a nivel de directorio** (no pide entidad): el front la
puede usar desde la lista, sin tener que abrir una ficha primero. Lo que
sí necesita la entidad es la confirmación.

Dos detalles que el front debe respetar:

- **La confirmación va por NIT.** El campo `razon_social` es para mostrar;
  el que identifica la empresa es `nit`. Si se envía sólo la razón social,
  el registro puede contestar con otra empresa que comparte el nombre.
- **`failed` ya se persiste.** Una entidad que no se encontró queda en
  `failed`, no en `pending`: el front puede ofrecer la búsqueda sin
  esperar a que "alguien la mire".

## El representante legal

Cuando la empresa lo tiene registrado, su representante legal queda como un
**contacto** de la entidad (`cargo = "Representante Legal"`), enlazado a la
tabla `personas` (la persona, con su identificación). El front lo puede
mostrar junto al resto de contactos de la empresa.

> El registro sólo lo publica para el 45 % de las empresas, y el campo viene
> sucio: se descartan las basurillas (`-`, `.  .`) y los casos en que el
> "representante" es en realidad otra empresa (20,6 %). De lo que queda,
> ~75 % son personas naturales.

## Qué tiene que mostrar el front

1. **NIT, CIIU, clase de riesgo y sector** en la ficha de la entidad: ya
   vienen en `GET /api/v1/entidad/{id}`, no hay que pedir nada nuevo.
2. **Los canales** en una sección aparte: `GET /api/v1/entidad/{id}/canales`.
3. **La homonimia**: cuando `enrichment_status = 'needs_selection'` **o
   `'failed'`**, ofrecer la pantalla de búsqueda (arriba).
4. **El estado**: `pending` (nada aún) / `enriched` / `needs_selection` /
   `failed` (no está en el registro) / `skipped`.
5. **En el directorio**: un botón de "enriquecer" por fila y otro para la
   selección múltiple → `POST /api/v1/entidad/enriquecer`. Y un atajo para
   las homonimias pendientes: `{"estado": "needs_selection"}`.
