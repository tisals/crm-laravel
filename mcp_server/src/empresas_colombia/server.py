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

import json
import os
from pathlib import Path
from typing import Any, Optional

from fastmcp import FastMCP
from starlette.requests import Request
from starlette.responses import JSONResponse

from empresas_colombia import ciiu_sector, decreto_768, rues_scraper, socrata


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
async def buscar_por_dominio(dominio: str) -> list[dict[str, Any]]:
    """Search for candidate companies by their public domain name.

    Primary path is Socrata ``jdru-qe2j`` (case-insensitive LIKE on the
    derived razon_social segment). On Socrata 5xx, falls back to RUES
    HTML scraping.

    Args:
        dominio: Public domain string (e.g. ``tecnoinnsoft.com``).

    Returns:
        A list of up to 5 candidate dicts ``{razon_social, nit, municipio, fuente}``.
        Empty list when nothing matches.
    """
    hint = _split_dominio(dominio)
    if not hint:
        return []

    # Socrata primary.
    try:
        records = await socrata.socrata_query_by_name(
            razon_social=hint,
            limit=MAX_CANDIDATES,
            app_token=SOCRATA_APP_TOKEN,
            base_url=SOCRATA_BASE_URL,
        )
        if records:
            return _filter_candidates(records)
    except socrata.SocrataRateLimitError:
        # Rate-limited — try RUES as a recovery path.
        pass

    # RUES fallback.
    rues_records = await rues_scraper.rues_scrape(
        keyword=hint, limit=MAX_CANDIDATES, base_url=RUES_BASE_URL
    )
    return _filter_candidates(rues_records)


@mcp.tool
async def consultar_empresa(razon_social_o_nit: str) -> Optional[dict[str, Any]]:
    """Resolve a single company record (razon_social or NIT).

    Returns the Socrata first-match enriched with the Decreto 768/2022 risk
    class (resolved from the CIIU code and the description of the activity;
    ``None`` when the Decreto does not assign a class to that activity).
    On Socrata 5xx, falls back to RUES; on no matches anywhere, returns
    ``None``.
    """
    query = (razon_social_o_nit or "").strip()
    if not query:
        return None

    record: Optional[dict[str, Any]] = None
    fuente = "socrata"

    try:
        records = await socrata.socrata_query_by_name(
            razon_social=query,
            limit=1,
            app_token=SOCRATA_APP_TOKEN,
            base_url=SOCRATA_BASE_URL,
        )
        if records:
            record = records[0]
    except socrata.SocrataRateLimitError:
        record = None

    if record is None:
        # RUES fallback (search by NIT if it looks numeric, else by query).
        rues_records = await rues_scraper.rues_scrape(
            keyword=query, limit=1, base_url=RUES_BASE_URL
        )
        if rues_records:
            record = rues_records[0]
            fuente = "rues"

    if record is None:
        return None

    ciiu_raw = (
        record.get("ciiu_1")
        or record.get("ciiu_codigo")
        or record.get("ciiu")
        or ""
    )
    ciiu_codigo, ciiu_descripcion = _split_ciiu(str(ciiu_raw))
    decreto = decreto_768.lookup(ciiu_codigo, ciiu_descripcion) or {}

    cantidad_empleados = record.get("personal") or record.get("cantidad_empleados")

    # The payload matches `EmpresaEnriquecida::fromArray()` on the Laravel
    # side (razon_social, nit, numero_empleados, ciiu_codigo,
    # ciiu_descripcion, clase_riesgo_num, clase_riesgo_desc,
    # sector_economico, fuente_origen). `enriquecido_at` and
    # `enriquecimiento_hash` are stamped Laravel-side.
    return {
        "razon_social": str(record.get("razon_social") or "").strip(),
        "nit": str(record.get("nit") or record.get("identificacion") or "").strip(),
        "numero_empleados": cantidad_empleados,
        "ciiu_codigo": ciiu_codigo,
        "ciiu_descripcion": ciiu_descripcion or "",
        "clase_riesgo_num": decreto.get("clase_riesgo_ul_num"),
        "clase_riesgo_desc": decreto.get("clase_riesgo_ul_desc"),
        "sector_economico": ciiu_sector.resolve(str(ciiu_raw)),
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