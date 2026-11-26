"""Socrata client for Colombian company registry (``jdru-qe2j``).

Socrata is the open-data platform hosting the ``jdru-qe2j`` dataset (the
authoritative Colombian company registry). The client builds a SoQL
``$where`` LIKE query against the canonical ``razon_social`` column and
returns the parsed JSON list.

The client degrades silently on most failure modes (5xx, 4xx, invalid
JSON, wrong shape) and only surfaces ``SocrataRateLimitError`` on HTTP 429
so the upper layer (the MCP tool) can decide to fall back to RUES HTML
scraping.
"""

from __future__ import annotations

import asyncio
import os
from typing import Any, Iterable, Mapping, Optional

import httpx


DEFAULT_BASE_URL = "https://www.datos.gov.co/resource/jdru-qe2j.json"
DEFAULT_TIMEOUT_S = 30.0
DEFAULT_LIMIT = 5

#: The dataset is published by the Cámara de Comercio de Pereira (Risaralda).
#: Socrata's own field names differ from the CRM's: the tax id is
#: ``identificacion`` and the city is ``mun_comercial``.
CAMARA_COMERCIO = os.getenv("SOCRATA_CAMARA_COMERCIO", "Cámara de Comercio de Pereira")


class SocrataRateLimitError(RuntimeError):
    """Raised when Socrata returns HTTP 429 (Too Many Requests)."""


def _build_headers(app_token: Optional[str]) -> dict[str, str]:
    headers: dict[str, str] = {
        "Accept": "application/json",
        "User-Agent": "empresas-colombia-mcp/0.1 (+https://tecnoinnsoft.com)",
    }
    if app_token:
        headers["X-App-Token"] = app_token
    return headers


def _build_params(razon_social: str, limit: int) -> list[tuple[str, str]]:
    """Build the SoQL parameter list for a LIKE search on razon_social.

    Socrata's SoQL ``LIKE`` operator performs case-insensitive substring
    match against the canonical ``razon_social`` column. Single quotes in
    the input are escaped with a backslash so the SoQL parser does not see
    an unterminated string literal.
    """
    escaped = razon_social.replace("'", "''")
    return [
        ("$where", f"upper(razon_social) LIKE '%{escaped.upper()}%'"),
        ("$limit", str(max(1, int(limit)))),
    ]


async def socrata_query_by_name(
    razon_social: str,
    *,
    limit: int = DEFAULT_LIMIT,
    app_token: Optional[str] = None,
    base_url: str = DEFAULT_BASE_URL,
    timeout_s: float = DEFAULT_TIMEOUT_S,
    client: Optional[httpx.AsyncClient] = None,
) -> list[dict[str, Any]]:
    """Query Socrata for companies whose ``razon_social`` matches ``razon_social``.

    Args:
        razon_social: The name (or partial name) to search for. Case
            insensitive; single quotes are SoQL-escaped.
        limit: Maximum number of records to return. Defaults to 5.
        app_token: Optional Socrata ``X-App-Token``. When omitted, the
            header is not sent (Socrata still serves unauthenticated
            requests at a throttled rate).
        base_url: Override the canonical Socrata endpoint (tests).
        timeout_s: Per-request timeout in seconds.
        client: Optional pre-built httpx client (tests / connection
            pooling). A new client is created per call when omitted.

    Returns:
        A list of record dicts from Socrata. Empty list on any failure
        other than rate limiting (which raises ``SocrataRateLimitError``).
    """
    params = _build_params(razon_social, limit)
    headers = _build_headers(app_token)

    owns_client = client is None
    if owns_client:
        client = httpx.AsyncClient(timeout=timeout_s)

    try:
        # Socrata answers POST requests on a dataset endpoint with
        # "authentication_required" (it demands an X-App-Token), while the
        # public GET works without one — so the query goes out as a GET with
        # the filters in the query string.
        response = await client.get(base_url, params=params, headers=headers)
    except httpx.HTTPError:
        # Network/transport failures (timeout, connection reset, DNS).
        return []
    finally:
        if owns_client:
            await client.aclose()

    if response.status_code == 429:
        raise SocrataRateLimitError(
            f"Socrata rate-limited (HTTP 429) for query={razon_social!r}"
        )

    if response.status_code >= 500 or response.status_code >= 400:
        # 4xx (other than 429) and 5xx → graceful empty result.
        return []

    try:
        payload = response.json()
    except (ValueError, json_invalid(response)):
        return []

    if not isinstance(payload, list):
        return []

    # Stamp the provenance the CRM expects on every candidate: the chamber the
    # record comes from and the source itself.
    return [
        {**record, "camara_comercio": CAMARA_COMERCIO, "fuente": "socrata"}
        for record in payload
        if isinstance(record, dict)
    ]


def json_invalid(response: httpx.Response) -> type[ValueError]:
    """Compatibility shim for httpx versions where ``response.json()`` raises
    ``json.JSONDecodeError`` (subclass of ``ValueError``)."""
    return ValueError


# ---------------------------------------------------------------------------
# The headcount (number of employees) of a company.
#
# There is NO national dataset with the headcount: each chamber of commerce
# publishes its own registry on datos.gov.co with a ``personal`` column, and
# the NIT is the key. The record's ``camara_comercio`` is therefore the
# routing key, and the datasets are queried by NIT.
#
# The NIT is stored in different shapes across the datasets:
#
#   - 10 digits: the tax id WITH its check digit ("8914085845")
#   - 9 digits:  the tax id without it ("891408584")
#   - 8 digits:  the base of the tax id ("89140858")
#
# So a lookup tries every shape of the same number.
# ---------------------------------------------------------------------------

#: The DIAN check digit of a 9-digit tax id (weights applied from the right).
#: It lives in the registry module: the check digit is a rule of the tax id,
#: not of the platform that publishes it.
from .rues_dump import digito_verificacion  # noqa: E402  (re-exported)


def variantes_nit(nit: str) -> list[str]:
    """Every shape the same tax id takes across the chamber datasets."""
    digitos = "".join(ch for ch in str(nit) if ch.isdigit())

    if not digitos:
        return []

    variantes = [digitos]

    if len(digitos) >= 10:
        # Tax id with its check digit: also try it without.
        variantes.append(digitos[:9])
        variantes.append(digitos[:8])
    elif len(digitos) == 9:
        variantes.append(digitos[:8])
        dv = digito_verificacion(digitos)
        if dv:
            variantes.append(digitos + dv)
    elif len(digitos) == 8:
        # A civil id (cedula): it has no check digit.
        pass

    return list(dict.fromkeys(variantes))


#: The chamber datasets that publish the headcount.
#:
#: ``camara`` are the keywords that identify the chamber in the registry's
#: ``camara_comercio`` field (uppercase, accents removed).
DATASETS_EMPLEADOS: tuple[dict[str, str], ...] = (
    {"id": "gwqv-sqvs", "dominio": "www.datos.gov.co", "id_col": "nit", "emp_col": "personal", "camara": "IBAGUE"},
    {"id": "yufs-urdt", "dominio": "www.datos.gov.co", "id_col": "identificacion", "emp_col": "personal", "camara": "ARAUCA"},
    {"id": "rt49-86pp", "dominio": "www.datos.gov.co", "id_col": "identificacion", "emp_col": "personal", "camara": "FLORENCIA"},
    {"id": "4g2z-f9xs", "dominio": "www.datos.gov.co", "id_col": "nit", "emp_col": "empleados", "camara": "LA DORADA"},
    {"id": "9v9c-htja", "dominio": "www.datos.gov.co", "id_col": "nit", "emp_col": "personal", "camara": "BARRANCABERMEJA"},
    {"id": "dvkz-vw2v", "dominio": "www.datos.gov.co", "id_col": "nit", "emp_col": "personal", "camara": "CARTAGO"},
    {"id": "3hix-y8er", "dominio": "www.datos.gov.co", "id_col": "nit", "emp_col": "personal", "camara": "RIOHACHA"},
    {"id": "jdru-qe2j", "dominio": "www.datos.gov.co", "id_col": "identificacion", "emp_col": "personal", "camara": "PEREIRA"},
    {"id": "drwf-rmb8", "dominio": "www.datos.gov.co", "id_col": "id_comer", "emp_col": "cant_emple", "camara": "CHOCO"},
    {"id": "utru-7u8g", "dominio": "www.datos.gov.co", "id_col": "nit", "emp_col": "personal", "camara": "CCMMNA"},
    {"id": "4jg2-3tgv", "dominio": "www.datos.gov.co", "id_col": "nit", "emp_col": "personal", "camara": "COMERCIANTES ACTIVOS"},
    {"id": "p39t-z7qc", "dominio": "www.datos.gov.co", "id_col": "identificacion", "emp_col": "personal", "camara": "EMPRESAS CON NUMERO DE EMPLEADOS"},
    {"id": "j8w2-u75f", "dominio": "www.datos.gov.co", "id_col": "nit", "emp_col": "personal", "camara": "EMPRESAS Y EMPLEADOS"},
    {"id": "ngde-ukns", "dominio": "www.datos.gov.co", "id_col": "razon_social", "emp_col": "personal", "camara": "CUCUTA"},
    {"id": "8j5z-5s34", "dominio": "www.datos.gov.co", "id_col": "razon_social", "emp_col": "personal", "camara": "CUCUTA"},
    {"id": "4dad-kvp8", "dominio": "www.datos.gov.co", "id_col": "identificacion", "emp_col": "personal", "camara": "MATRICULAS RENOVADAS"},
)

#: The datasets that are worth a try when the chamber is unknown: the ones
#: with the most rows first, so a hit is likely early. The sweep is bounded:
#: it costs one request per dataset and the tool has a 35 s window.
DATASETS_EMPLEADOS_FALLBACK = tuple(
    sorted(DATASETS_EMPLEADOS, key=lambda d: d["id"], reverse=True)[:4]
)


def datasets_por_camara(camara_comercio: Optional[str]) -> list[dict[str, str]]:
    """The datasets that can hold the record of a chamber.

    An empty list means "we do not know the chamber": the caller then falls
    back to a bounded sweep.
    """
    if not camara_comercio:
        return []

    clave = _normalizar_camara(camara_comercio)

    return [d for d in DATASETS_EMPLEADOS if d["camara"] and d["camara"] in clave]


def _normalizar_camara(camara: str) -> str:
    """Uppercase, without accents, so the keywords match."""
    texto = str(camara).upper()

    for original, reemplazo in (
        ("Á", "A"), ("É", "E"), ("Í", "I"), ("Ó", "O"), ("Ú", "U"),
        ("Ü", "U"), ("Ñ", "N"),
    ):
        texto = texto.replace(original, reemplazo)

    return texto


async def socrata_query_by_nit(
    nit: str,
    *,
    datasets: Optional[Iterable[dict[str, str]]] = None,
    limit: int = 1,
    app_token: Optional[str] = None,
    timeout_s: float = DEFAULT_TIMEOUT_S,
    client: Optional[httpx.AsyncClient] = None,
) -> list[dict[str, Any]]:
    """Query the chamber datasets for a company by its tax id.

    The datasets are queried in parallel; each one is an indexed, exact
    lookup on the tax id. The first record with a headcount wins.

    Returns:
        The records found (usually one). Empty list when nothing matched.
    """
    variantes = variantes_nit(nit)

    if not variantes:
        return []

    if datasets is None:
        datasets = DATASETS_EMPLEADOS

    headers = _build_headers(app_token)

    owns_client = client is None
    if owns_client:
        client = httpx.AsyncClient(timeout=timeout_s)

    async def consultar(dataset: dict[str, str]) -> Optional[dict[str, Any]]:
        id_col = dataset["id_col"]
        emp_col = dataset["emp_col"]

        # Not every dataset keys the tax id on the same column: the ones
        # that only have the legal name are queried by name (they are a
        # fallback, not a route).
        if id_col == "razon_social":
            return None

        where = "{col} in ({values})".format(
            col=id_col,
            values=",".join("'{}'".format(v.replace("'", "''")) for v in variantes),
        )

        url = "https://{dominio}/resource/{id}.json".format(
            dominio=dataset["dominio"], id=dataset["id"]
        )

        try:
            response = await client.get(url, params={"$where": where, "$limit": str(limit)}, headers=headers)
        except httpx.HTTPError:
            return None

        if response.status_code == 429:
            raise SocrataRateLimitError(f"Socrata rate-limited (HTTP 429) for nit={nit!r}")

        if response.status_code >= 400:
            return None

        try:
            payload = response.json()
        except ValueError:
            return None

        if not isinstance(payload, list) or not payload:
            return None

        registro = payload[0]

        if not isinstance(registro, dict):
            return None

        return {
            **registro,
            "personal": registro.get(emp_col),
            "camara_comercio": registro.get("camara_comercio") or dataset["camara"],
            "fuente": "socrata",
            "dataset": dataset["id"],
        }

    try:
        resultados = await asyncio.gather(
            *[consultar(d) for d in datasets], return_exceptions=True
        )
    finally:
        if owns_client:
            await client.aclose()

    encontrados: list[dict[str, Any]] = []

    for resultado in resultados:
        if isinstance(resultado, BaseException):
            continue

        if resultado is None:
            continue

        encontrados.append(resultado)

        # The first record WITH a headcount is the answer; the rest is noise.
        if str(resultado.get("personal") or "").isdigit() and int(resultado["personal"]) > 0:
            break

    return encontrados


async def socrata_empleados_por_nit(
    nit: str,
    *,
    camara_comercio: Optional[str] = None,
    app_token: Optional[str] = None,
    timeout_s: float = DEFAULT_TIMEOUT_S,
    client: Optional[httpx.AsyncClient] = None,
) -> tuple[Optional[int], Optional[str]]:
    """The headcount of a company, looked up by tax id.

    The chamber routes the lookup: when the record says which chamber it
    belongs to, only that chamber's dataset is queried. When it does not,
    a bounded sweep of the biggest datasets is done.

    Returns:
        ``(personal, fuente)``: the headcount and where it came from, or
        ``(None, None)`` when it is not published.
    """
    datasets = datasets_por_camara(camara_comercio)

    if not datasets:
        # The chamber is known and publishes no headcount (Bogota and
        # Medellin do not): there is nothing to ask, and asking the whole
        # catalogue would cost seconds on every company of the country.
        if camara_comercio:
            return None, None

        # The chamber is unknown: a bounded sweep of the biggest datasets.
        datasets = DATASETS_EMPLEADOS_FALLBACK

    registros = await socrata_query_by_nit(
        nit,
        datasets=datasets,
        app_token=app_token,
        timeout_s=timeout_s,
        client=client,
    )

    for registro in registros:
        valor = registro.get("personal")

        if str(valor or "").isdigit() and int(valor) > 0:
            return int(valor), registro.get("dataset")

    return None, None


__all__ = [
    "socrata_query_by_name",
    "socrata_query_by_nit",
    "socrata_empleados_por_nit",
    "datasets_por_camara",
    "variantes_nit",
    "digito_verificacion",
    "DATASETS_EMPLEADOS",
    "DATASETS_EMPLEADOS_FALLBACK",
    "SocrataRateLimitError",
    "DEFAULT_BASE_URL",
    "DEFAULT_TIMEOUT_S",
    "DEFAULT_LIMIT",
]