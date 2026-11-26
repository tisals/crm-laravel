"""FastMCP server entrypoint for the empresas-colombia capability.

The server exposes two tools and one resource:

    * ``buscar_por_dominio(dominio: str) -> list[dict]``
        Socrata primary → RUES HTML fallback. Returns up to 5 candidate
        ``{razon_social, nit, municipio, fuente}`` records.

    * ``consultar_empresa(razon_social_o_nit: str) -> dict``
        Single-record resolution combining Socrata + the Decreto 768/2022
        risk class (resolved by CIIU code and, when the CIIU carries more
        than one class, by the description of the activity). Falls back to
        RUES when Socrata is empty or 5xx.

    * Resource ``ciiu://decreto-768/matriz-riesgos``
        Returns the canonical Decreto matrix JSON.

Transport:
    * Default: stdio (driven by ``python -m empresas_colombia.server`` or
      the ``empresas-colombia-mcp`` console script).
    * HTTP/SSE: set ``MCP_TRANSPORT=http`` to bind uvicorn on :8000.

Environment variables:
    * ``SOCRATA_APP_TOKEN`` — optional, sent as ``X-App-Token``.
    * ``SOCRATA_BASE_URL`` — default ``https://www.datos.gov.co/resource/jdru-qe2j.json``.
    * ``RUES_BASE_URL`` — default ``https://www.rues.org.co/``.
    * ``DECRETO_768_RESOURCE_PATH`` — default ``resources/decreto_768.json``.
"""

from __future__ import annotations

import asyncio
import json
import os
from pathlib import Path
from typing import Any, Optional

from fastmcp import FastMCP
from starlette.requests import Request
from starlette.responses import JSONResponse

from empresas_colombia import ciiu_sector, decreto_768, rues_dump, rues_scraper, socrata


SOCRATA_APP_TOKEN = os.getenv("SOCRATA_APP_TOKEN") or None
SOCRATA_BASE_URL = os.getenv(
    "SOCRATA_BASE_URL", "https://www.datos.gov.co/resource/jdru-qe2j.json"
)
RUES_BASE_URL = os.getenv("RUES_BASE_URL", "https://www.rues.org.co/")
DECRETO_768_RESOURCE_PATH = os.getenv(
    "DECRETO_768_RESOURCE_PATH", "resources/decreto_768.json"
)
MCP_TRANSPORT = os.getenv("MCP_TRANSPORT", "stdio").lower()
MCP_HOST = os.getenv("MCP_HOST", "0.0.0.0")
MCP_PORT = int(os.getenv("MCP_PORT", "8000"))

MAX_CANDIDATES = 5

#: Budget of the REGIONAL source (the Chamber of Commerce of Pereira). It
#: only covers Risaralda and only adds the headcount, so it must never
#: delay the national answer. Both sources run at the same time in the
#: candidate search, so it costs the slowest of the two, not the sum.
#: In the record lookup it runs after the national one, so the two
#: budgets have to fit in the gateway's window (35 + 10 < 60).
REGIONAL_SEARCH_DEADLINE_S = 10.0

#: The headcount lookup (the chamber datasets) has its own budget: it is
#: one extra lookup per company and it must not eat the gateway's window
#: (the CRM client gives up at 35 s).
EMPLEADOS_SEARCH_DEADLINE_S = 4.0


mcp = FastMCP(
    "empresas-colombia",
    instructions=(
        "Colombian company enrichment via Socrata (jdru-qe2j) primary and "
        "RUES HTML fallback. The Decreto 768/2022 risk class is applied to "
        "the CIIU code and activity description returned by Socrata."
    ),
)


# ---------------------------------------------------------------------------
# Helpers
# ---------------------------------------------------------------------------


def _split_dominio(dominio: str) -> str:
    """Extract a coarse company-name hint from a dominio string.

    Socrata ``jdru-qe2j`` does NOT carry a ``dominio`` column. We use the
    first meaningful label segment as the partial razon_social for the
    SoQL ``LIKE`` query. This is a best-effort heuristic; precision
    improvements are tracked for PR3+.
    """
    cleaned = (dominio or "").strip().lower()
    if not cleaned:
        return ""
    # Strip scheme.
    if "://" in cleaned:
        cleaned = cleaned.split("://", 1)[1]
    # Take the host only.
    host = cleaned.split("/", 1)[0]
    # Drop the TLD (.com.co, .com, .co, etc).
    parts = [p for p in host.split(".") if p and p not in {"www", "co", "com", "net", "io"}]
    if not parts:
        return ""
    # Prefer the leftmost label (e.g. ``tecnoinnsoft`` from ``tecnoinnsoft.com.co``).
    return parts[0]


def _matrix_resource_body() -> str:
    """Return the Decreto matrix JSON content for the MCP resource."""
    path = Path(DECRETO_768_RESOURCE_PATH)
    if not path.is_absolute():
        # Resolve relative to the package root.
        path = Path(__file__).resolve().parents[2] / path
    return path.read_text(encoding="utf-8")


def _to_candidate(record: dict[str, Any]) -> dict[str, Any]:
    """Normalize a raw Socrata/RUES record to the candidate shape.

    The shape matches ``App\\Empresas\\Domain\\Entities\\EmpresaCandidato`` on
    the Laravel side: ``razon_social``, ``nit``, ``camara_comercio``, ``ciudad``,
    ``fuente_origen``.

    Socrata's dataset names its fields differently (``identificacion`` for the
    tax id, ``mun_comercial`` for the city), so both spellings are accepted.
    """
    return {
        "razon_social": str(record.get("razon_social") or "").strip(),
        "nit": str(record.get("nit") or record.get("identificacion") or "").strip(),
        "camara_comercio": str(record.get("camara_comercio") or "").strip(),
        "ciudad": str(
            record.get("ciudad") or record.get("municipio") or record.get("mun_comercial") or ""
        ).strip(),
        "fuente_origen": str(
            record.get("fuente_origen") or record.get("fuente") or "socrata"
        ).strip(),
    }


def _filter_candidates(records: list[dict[str, Any]]) -> list[dict[str, Any]]:
    """Drop empty records and cap at MAX_CANDIDATES."""
    out: list[dict[str, Any]] = []
    for record in records or []:
        rs = str(record.get("razon_social") or "").strip()
        nit = str(record.get("nit") or record.get("identificacion") or "").strip()
        if not rs or not nit:
            continue
        out.append(_to_candidate(record))
        if len(out) >= MAX_CANDIDATES:
            break
    return out


def _split_ciiu(raw: str) -> tuple[str, Optional[str]]:
    """Split a CIIU field into its 4-digit code and activity description.

    Socrata's ``ciiu_1`` looks like ``"S9609 ** Otras actividades de
    servicios personales n.c.p."``: the letter is the CIIU section, the four
    digits the DANE code and the text after ``**`` the description of the
    activity. The description is what the Decreto 768/2022 uses to pick the
    risk class when a CIIU carries more than one.
    """
    text = (raw or "").strip()

    description: Optional[str] = None
    if "**" in text:
        _, _, tail = text.partition("**")
        description = tail.strip() or None

    code = decreto_768.normalize_ciiu(text)

    if code is None:
        return text, description

    return code, description


def _looks_like_nit(value: str) -> bool:
    """Whether the value is a tax id (9+ digits) rather than a name."""
    digits = "".join(ch for ch in (value or "") if ch.isdigit())
    return len(digits) >= 9 and len(digits) >= len(value.strip()) * 0.8


#: Where each source publishes the codes of the registered activities.
CIIU_CODIGO_KEYS = ("ciiu_codigo", "ciiu_secundario", "ciiu_tercero", "ciiu_cuarto")
CIIU_DESCRIPCION_KEYS = ("ciiu_1", "ciiu_2", "ciiu_3", "ciiu_4")


def _collect_ciius(record: dict[str, Any], primary: str = "") -> list[str]:
    """Every economic activity the company has registered, primary first.

    A company can register up to FOUR activities: the primary one and up to
    three secondary ones. The national registry publishes their codes
    (``cod_ciiu_act_econ_pri`` / ``_sec`` / ``ciiu3`` / ``ciiu4``); the
    regional dataset publishes them as ``ciiu_1`` .. ``ciiu_4`` together with
    the description of the activity.
    """
    codes: list[str] = []

    def add(value: Any) -> None:
        code = str(value or "").strip()

        if code in ("", "0") or not code.isdigit() or len(code) != 4:
            return

        if code not in codes:
            codes.append(code)

    add(primary)

    for key in CIIU_CODIGO_KEYS:
        add(record.get(key))

    for key in CIIU_DESCRIPCION_KEYS:
        raw = record.get(key)

        if not raw:
            continue

        code, _description = _split_ciiu(str(raw))
        add(code)

    for code in record.get("ciius") or []:
        add(code)

    return codes


def _merge_candidates(
    national: list[dict[str, Any]], regional: list[dict[str, Any]]
) -> list[dict[str, Any]]:
    """Merge the two sources into the CRM candidate shape.

    The regional dataset (Chamber of Commerce of Pereira) carries the number
    of employees and the CIIU description; the national registry carries the
    legal name, the tax id, the chamber and the CIIU code.
    """
    by_name = {
        rues_dump.normalize(str(row.get("razon_social") or "")): row for row in regional
    }

    merged: list[dict[str, Any]] = []

    for candidate in national:
        record = {
            "razon_social": str(candidate.get("razon_social") or "").strip(),
            "nit": str(candidate.get("nit") or "").strip(),
            "camara_comercio": str(candidate.get("camara_comercio") or "").strip(),
            "ciudad": "",
            "ciiu_codigo": str(candidate.get("ciiu_codigo") or "").strip(),
            "fuente_origen": str(candidate.get("fuente") or "rues").strip(),
        }

        record["ciiu_codigos"] = _collect_ciius(candidate, record["ciiu_codigo"])

        extra = by_name.get(rues_dump.normalize(record["razon_social"]))

        if extra is not None:
            personal = extra.get("personal")

            record["numero_empleados"] = int(personal) if str(personal or "").isdigit() else None

            _, ciiu_description = _split_ciiu(str(extra.get("ciiu_1") or ""))

            if ciiu_description:
                record["ciiu_descripcion"] = ciiu_description

            record["ciiu_fuente"] = "socrata"

        merged.append(record)

    if merged:
        return merged

    # The national registry had nothing: the regional dataset answers alone.
    fallback: list[dict[str, Any]] = []

    for row in regional:
        ciiu_code, ciiu_description = _split_ciiu(str(row.get("ciiu_1") or ""))
        personal = row.get("personal")

        fallback.append(
            {
                "razon_social": str(row.get("razon_social") or "").strip(),
                "nit": str(row.get("nit") or row.get("identificacion") or "").strip(),
                "camara_comercio": str(row.get("camara_comercio") or "").strip(),
                "ciudad": str(row.get("mun_comercial") or "").strip(),
                "ciiu_codigo": ciiu_code,
                "ciiu_codigos": _collect_ciius(row, ciiu_code),
                "ciiu_descripcion": ciiu_description or "",
                "numero_empleados": int(personal) if str(personal or "").isdigit() else None,
                "fuente_origen": "socrata",
            }
        )

    return fallback


# ---------------------------------------------------------------------------
# REST adapter (for the Laravel client)
# ---------------------------------------------------------------------------


@mcp.custom_route("/tools/{tool_name}", methods=["POST"])
async def call_tool_over_rest(request: Request) -> JSONResponse:
    """Expose the MCP tools over a plain REST call.

    The Laravel side (``App\\Empresas\\Infrastructure\\Mcp\\McpEmpresaClientHttp``)
    posts to ``<mcp_url>/tools/<tool>`` with a plain JSON body and accepts
    either a bare result or a ``{"result": ...}`` envelope. This route bridges
    both worlds so the PHP service can call the server without speaking the
    MCP JSON-RPC handshake (initialize + session id + notifications).

    Body: the tool arguments, either bare (``{"dominio": "x.com"}``) or
    wrapped (``{"arguments": {"dominio": "x.com"}}``).
    """
    tool_name = request.path_params.get("tool_name", "")

    try:
        payload = await request.json()
    except Exception:  # noqa: BLE001 — a malformed body is an empty argument set
        payload = {}

    arguments = payload.get("arguments") if isinstance(payload, dict) else None

    if not isinstance(arguments, dict):
        arguments = payload if isinstance(payload, dict) else {}

    try:
        tool = await mcp.get_tool(tool_name)
    except Exception:  # noqa: BLE001 — unknown tool
        return JSONResponse({"error": f"unknown tool '{tool_name}'"}, status_code=404)

    try:
        result = await tool.fn(**arguments)
    except TypeError as exc:
        return JSONResponse({"error": f"invalid arguments: {exc}"}, status_code=422)
    except Exception as exc:  # noqa: BLE001 — the tool itself failed
        return JSONResponse({"error": str(exc)}, status_code=502)

    return JSONResponse({"result": result})


# ---------------------------------------------------------------------------
# MCP resources
# ---------------------------------------------------------------------------


@mcp.resource("ciiu://decreto-768/matriz-riesgos")
def decreto_768_matrix() -> str:
    """Canonical Decreto 768/2022 CIIU→ARL matrix (JSON)."""
    return _matrix_resource_body()


# ---------------------------------------------------------------------------
# MCP tools
# ---------------------------------------------------------------------------


@mcp.tool
async def buscar_por_dominio(dominio: str, nombre: str = "") -> list[dict[str, Any]]:
    """Search for candidate companies by domain (or by legal name).

    The primary source is the NATIONAL registry (Confecamaras / RUES), which
    covers the whole country; the secondary source is the Socrata dataset of
    the Chamber of Commerce of Pereira, which adds the number of employees.

    Args:
        dominio: Public domain (e.g. ``tecnoinnsoft.com``). Its label is used
            as the search term when no name is given.
        nombre: Legal name of the company (preferred: the registry spells the
            name as the chamber wrote it, so the CRM's name matches better).

    Returns:
        A list of up to 5 candidate dicts ``{razon_social, nit,
        camara_comercio, ciiu_codigo, numero_empleados, fuente}``.
    """
    term = (nombre or "").strip() or _split_dominio(dominio)

    if not term:
        return []

    # Both sources are bounded and run AT THE SAME TIME: the caller sits
    # behind a 60 s gateway and a timeout there is indistinguishable from
    # "this company does not exist". The regional one (Pereira only, and
    # only for the headcount) must not delay the national answer.
    national, regional = await asyncio.gather(
        rues_dump.search(
            nombre=term,
            limit=MAX_CANDIDATES,
            deadline_s=rues_dump.SEARCH_DEADLINE_S,
        ),
        socrata.socrata_query_by_name(
            term,
            limit=MAX_CANDIDATES,
            timeout_s=REGIONAL_SEARCH_DEADLINE_S,
        ),
    )

    return _merge_candidates(national, regional)


@mcp.tool
async def consultar_empresa(razon_social_o_nit: str) -> Optional[dict[str, Any]]:
    """Resolve a single company record (razon_social or NIT).

    Returns the Socrata first-match enriched with the Decreto 768/2022 risk
    class (resolved from the CIIU code and the description of the activity;
    ``None`` when the Decreto does not assign a class to that activity).
    The primary source is the national registry (Confecamaras); the regional
    Socrata dataset is used when the registry has no match.
    On no matches anywhere, returns ``None``.
    """
    query = (razon_social_o_nit or "").strip()
    if not query:
        return None

    record: Optional[dict[str, Any]] = None
    fuente = "rues"

    # The national registry answers by tax id (exact) or by legal name.
    if _looks_like_nit(query):
        found = await rues_dump.search(nit=query, limit=1)
    else:
        found = await rues_dump.search(nombre=query, limit=1)

    if found:
        record = found[0]

        # The regional dataset adds the number of employees and the CIIU
        # description (the registry only carries the code). It is bounded:
        # it only covers Risaralda, and the caller sits behind a 60 s
        # gateway.
        try:
            regional = await socrata.socrata_query_by_name(
                razon_social=record.get("razon_social") or query,
                limit=1,
                app_token=SOCRATA_APP_TOKEN,
                base_url=SOCRATA_BASE_URL,
                timeout_s=REGIONAL_SEARCH_DEADLINE_S,
            )
        except socrata.SocrataRateLimitError:
            regional = []

        if regional:
            extra = regional[0]
            personal = extra.get("personal")

            if personal is not None:
                record["personal"] = int(personal) if str(personal).isdigit() else None

            _, ciiu_description = _split_ciiu(str(extra.get("ciiu_1") or ""))

            if ciiu_description:
                record["ciiu_1"] = f"{extra.get('ciiu_1')}"
    else:
        # Regional dataset (it carries the number of employees).
        try:
            records = await socrata.socrata_query_by_name(
                razon_social=query,
                limit=1,
                app_token=SOCRATA_APP_TOKEN,
                base_url=SOCRATA_BASE_URL,
                timeout_s=REGIONAL_SEARCH_DEADLINE_S,
            )
        except socrata.SocrataRateLimitError:
            records = []

        if records:
            record = records[0]
            fuente = "socrata"

    if record is None:
        return None

    # The company may have up to FOUR registered activities. The national
    # registry publishes their codes; the regional dataset publishes the
    # description of the main one.
    ciiu_raw = (
        record.get("ciiu_1")
        or record.get("ciiu_codigo")
        or record.get("ciiu")
        or ""
    )
    ciiu_codigo, ciiu_descripcion = _split_ciiu(str(ciiu_raw))

    if not ciiu_codigo:
        ciiu_codigo = str(record.get("ciiu_codigo") or "").strip()

    ciiu_codigos = _collect_ciius(record, ciiu_codigo)
    descripciones = {ciiu_codigo: ciiu_descripcion} if ciiu_codigo else {}

    # The class that applies to the employer is the HIGHEST risk among its
    # registered activities (the Decreto classifies each activity).
    decreto = decreto_768.lookup_many(ciiu_codigos, descripciones) or {}

    cantidad_empleados = record.get("personal") or record.get("numero_empleados")

    if str(cantidad_empleados or "").isdigit():
        cantidad_empleados = int(cantidad_empleados)
    else:
        cantidad_empleados = None

    # The headcount is published by each chamber of commerce in its own
    # dataset on datos.gov.co: there is NO national dataset with it. The
    # record says which chamber the company belongs to, so that is where the
    # headcount is looked up (the tax id is the key).
    if cantidad_empleados is None:
        nit_registro = str(record.get("nit") or record.get("identificacion") or "").strip()

        if nit_registro:
            try:
                cantidad_empleados, _ = await socrata.socrata_empleados_por_nit(
                    nit_registro,
                    camara_comercio=record.get("camara_comercio"),
                    app_token=SOCRATA_APP_TOKEN,
                    timeout_s=EMPLEADOS_SEARCH_DEADLINE_S,
                )
            except socrata.SocrataRateLimitError:
                cantidad_empleados = None

    # The payload matches `EmpresaEnriquecida::fromArray()` on the Laravel
    # side (razon_social, nit, numero_empleados, ciiu_codigo,
    # ciiu_codigos, ciiu_descripcion, clase_riesgo_num, clase_riesgo_desc,
    # sector_economico, fuente_origen). `enriquecido_at` and
    # `enriquecimiento_hash` are stamped Laravel-side.
    return {
        "razon_social": str(record.get("razon_social") or "").strip(),
        "nit": str(record.get("nit") or record.get("identificacion") or "").strip(),
        "numero_empleados": cantidad_empleados,
        "camara_comercio": str(record.get("camara_comercio") or "").strip(),
        "matricula": str(record.get("matricula") or "").strip(),
        "tipo_sociedad": str(record.get("tipo_sociedad") or "").strip(),
        "organizacion_juridica": str(record.get("organizacion_juridica") or "").strip(),
        "sigla": str(record.get("sigla") or "").strip(),
        "representante_legal": str(record.get("representante_legal") or "").strip(),
        "representante_legal_id": str(record.get("representante_legal_id") or "").strip(),
        "ciiu_codigo": ciiu_codigo,
        "ciiu_codigos": ciiu_codigos,
        "ciiu_descripcion": ciiu_descripcion or "",
        # The registry's own state: ACTIVA, CANCELADA, "MATRICULA NUEVA,
        # CONSTITUCION POR TRASLADO"... A company that is not active is
        # still enriched — the CRM needs to know it is gone so it can
        # deactivate it instead of losing effort on it.
        "estado_matricula": str(record.get("estado_matricula") or "").strip(),
        "clase_riesgo_num": decreto.get("clase_riesgo_ul_num"),
        "clase_riesgo_desc": decreto.get("clase_riesgo_ul_desc"),
        # The economic sector follows the MAIN activity (the primary CIIU).
        "sector_economico": ciiu_sector.resolve(ciiu_codigo or str(ciiu_raw)),
        "fuente_origen": fuente,
    }


# ---------------------------------------------------------------------------
# CLI entry
# ---------------------------------------------------------------------------


def cli() -> None:
    """Console-script entry point: ``empresas-colombia-mcp``."""
    if MCP_TRANSPORT in ("http", "sse", "streamable-http"):
        # FastMCP exposes an http_app() helper that ASGI/uvicorn can serve.
        import uvicorn  # type: ignore[import-not-found]

        app = mcp.http_app()
        uvicorn.run(app, host=MCP_HOST, port=MCP_PORT, log_level="info")
    else:
        mcp.run(transport="stdio")


def main() -> None:
    """Alias used when invoked via ``python -m empresas_colombia.server``."""
    cli()


if __name__ == "__main__":
    main()


__all__ = ["mcp", "cli", "main", "buscar_por_dominio", "consultar_empresa"]