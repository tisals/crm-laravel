"""Tests for the FastMCP server entrypoint.

The server exposes two tools (``buscar_por_dominio``, ``consultar_empresa``)
and one resource (``ciiu://decreto-768/matriz-riesgos``). These tests
inspect the registered tools/resources and invoke them via the internal
FastMCP API.

Tool behavior is verified with mocked transports; the underlying network
calls MUST NOT hit real services.

Sources:
  - the national registry (Confecamaras): ``c82u-588k`` — legal name, tax id,
    chamber of commerce, CIIU codes;
  - the regional dataset (Chamber of Commerce of Pereira): ``jdru-qe2j`` — the
    number of employees and the CIIU description.
"""

from __future__ import annotations

import httpx
import pytest


NATIONAL_URL = "https://www.datos.gov.co/resource/c82u-588k.json"
REGIONAL_URL = "https://www.datos.gov.co/resource/jdru-qe2j.json"


@pytest.fixture
def mock_transport():
    import respx

    with respx.mock(assert_all_called=False) as router:
        yield router


@pytest.fixture
def server_module():
    from empresas_colombia import server

    return server


def national_row(**overrides):
    row = {
        "razon_social": "TECNOINNSOFT SAS",
        "nit": "900123456",
        "digito_verificacion": "7",
        "camara_comercio": "BOGOTA",
        "matricula": "1234567",
        "cod_ciiu_act_econ_pri": "6202",
        "cod_ciiu_act_econ_sec": "0",
        "estado_matricula": "ACTIVA",
        "tipo_sociedad": "SOCIEDAD COMERCIAL",
    }
    row.update(overrides)
    return row


# ---------------------------------------------------------------------------
# Tests
# ---------------------------------------------------------------------------


@pytest.mark.asyncio
async def test_server_module_importable(server_module) -> None:
    """server module MUST expose the FastMCP instance and CLI entry."""
    assert hasattr(server_module, "mcp")
    assert hasattr(server_module, "cli") or hasattr(server_module, "main")
    from fastmcp import FastMCP

    assert isinstance(server_module.mcp, FastMCP)


@pytest.mark.asyncio
async def test_server_registers_two_tools(server_module) -> None:
    """The server MUST register exactly the two public tools."""
    tools = await server_module.mcp.get_tools()
    names = sorted(tools.keys())
    assert "buscar_por_dominio" in names, f"missing tool; got {names}"
    assert "consultar_empresa" in names, f"missing tool; got {names}"


@pytest.mark.asyncio
async def test_server_registers_decreto_resource(server_module) -> None:
    """The server MUST expose the Decreto matrix as an MCP resource."""
    resources = await server_module.mcp.get_resources()
    uris = sorted(resources.keys())
    assert "ciiu://decreto-768/matriz-riesgos" in uris, (
        f"missing resource; got {uris}"
    )


@pytest.mark.asyncio
async def test_resource_ciiu_decreto_768_returns_matrix_content(
    server_module,
) -> None:
    """Reading the Decreto resource MUST return the matrix JSON payload."""
    resources = await server_module.mcp.get_resources()
    resource = resources["ciiu://decreto-768/matriz-riesgos"]

    body = resource.fn()  # type: ignore[attr-defined]
    # The body MUST be the matrix JSON content (parseable, with ``entries``).
    import json

    parsed = json.loads(body) if isinstance(body, str) else body
    assert "entries" in parsed, f"resource missing 'entries' key; got {parsed!r}"


@pytest.mark.asyncio
async def test_buscar_por_dominio_returns_candidates(
    server_module, mock_transport
) -> None:
    """``buscar_por_dominio`` MUST return the national registry candidates."""
    mock_transport.get(NATIONAL_URL).mock(
        return_value=httpx.Response(200, json=[national_row()])
    )
    mock_transport.get(REGIONAL_URL).mock(return_value=httpx.Response(200, json=[]))

    tools = await server_module.mcp.get_tools()
    tool_fn = tools["buscar_por_dominio"].fn  # type: ignore[attr-defined]
    result = await tool_fn(dominio="tecnoinnsoft.com")

    assert isinstance(result, list)
    assert len(result) >= 1
    first = result[0]
    assert first["razon_social"] == "TECNOINNSOFT SAS"
    assert first["nit"] == "900123456"
    # The candidate shape matches EmpresaCandidato on the Laravel side.
    assert first["camara_comercio"] == "BOGOTA"
    assert first["ciiu_codigo"] == "6202"
    assert first["fuente_origen"] == "rues"


@pytest.mark.asyncio
async def test_buscar_por_dominio_searches_by_the_legal_name(
    server_module, mock_transport
) -> None:
    """The legal name is the search term the registry answers to."""
    captured: dict[str, str] = {}

    def handler(request: httpx.Request) -> httpx.Response:
        captured["url"] = str(request.url)
        return httpx.Response(200, json=[national_row()])

    mock_transport.get(NATIONAL_URL).mock(side_effect=handler)
    mock_transport.get(REGIONAL_URL).mock(return_value=httpx.Response(200, json=[]))

    tools = await server_module.mcp.get_tools()
    tool_fn = tools["buscar_por_dominio"].fn  # type: ignore[attr-defined]
    result = await tool_fn(dominio="tecnoinnsoft.com", nombre="Tecnoinnsoft S.A.S")

    assert len(result) == 1
    from urllib.parse import unquote_plus

    # The lookup uses the RAW legal name as an indexed prefix (the accents
    # are transliterated, the punctuation is kept).
    assert "LIKE 'TECNOINNSOFT S.A.S%'" in unquote_plus(captured["url"])


@pytest.mark.asyncio
async def test_buscar_por_dominio_returns_empty_on_no_match(
    server_module, mock_transport
) -> None:
    """No match in any source MUST return ``[]``."""
    mock_transport.get(NATIONAL_URL).mock(return_value=httpx.Response(200, json=[]))
    mock_transport.get(REGIONAL_URL).mock(return_value=httpx.Response(200, json=[]))

    tools = await server_module.mcp.get_tools()
    tool_fn = tools["buscar_por_dominio"].fn  # type: ignore[attr-defined]
    result = await tool_fn(dominio="nonexistent-company-xyz.invalid")

    assert result == []


@pytest.mark.asyncio
async def test_buscar_por_dominio_falls_back_to_the_regional_dataset(
    server_module, mock_transport
) -> None:
    """The national registry failing MUST NOT break the lookup."""
    national_route = mock_transport.get(NATIONAL_URL).mock(
        return_value=httpx.Response(503, text="Service Unavailable")
    )
    mock_transport.get(REGIONAL_URL).mock(
        return_value=httpx.Response(
            200,
            json=[
                {
                    "razon_social": "TECNOINNSOFT SAS",
                    "identificacion": "900123456",
                    "ciiu_1": "I6202 ** Desarrollo de sistemas informaticos",
                    "personal": "42",
                    "mun_comercial": "PEREIRA",
                }
            ],
        )
    )

    tools = await server_module.mcp.get_tools()
    tool_fn = tools["buscar_por_dominio"].fn  # type: ignore[attr-defined]
    result = await tool_fn(dominio="tecnoinnsoft.com", nombre="TECNOINNSOFT SAS")

    assert national_route.called
    assert isinstance(result, list)
    assert len(result) >= 1
    assert result[0]["razon_social"] == "TECNOINNSOFT SAS"
    assert result[0]["fuente_origen"] == "socrata"


@pytest.mark.asyncio
async def test_consultar_empresa_returns_enriched_with_decreto_lookup(
    server_module, mock_transport
) -> None:
    """``consultar_empresa`` MUST combine the registry + the Decreto table."""
    mock_transport.get(NATIONAL_URL).mock(
        return_value=httpx.Response(200, json=[national_row()])
    )
    mock_transport.get(REGIONAL_URL).mock(
        return_value=httpx.Response(
            200,
            json=[
                {
                    "razon_social": "TECNOINNSOFT SAS",
                    "identificacion": "900123456",
                    "ciiu_1": "I6202 ** Desarrollo de sistemas informaticos",
                    "personal": "42",
                    "mun_comercial": "PEREIRA",
                }
            ],
        )
    )

    tools = await server_module.mcp.get_tools()
    tool_fn = tools["consultar_empresa"].fn  # type: ignore[attr-defined]
    result = await tool_fn(razon_social_o_nit="TECNOINNSOFT SAS")

    assert result is not None
    assert result["nit"] == "900123456"
    assert result["ciiu_codigo"] == "6202"
    assert result["numero_empleados"] == 42
    # The registry also carries the chamber and the commercial registry number.
    assert result["camara_comercio"] == "BOGOTA"
    assert result["matricula"] == "1234567"
    # The Decreto table assigns class I to CIIU 6202 (software).
    assert result["clase_riesgo_num"] == 1
    assert result["clase_riesgo_desc"] == "I"
    # The sector comes from the CIIU itself (DANE division 62 → Terciario).
    assert result["sector_economico"] == "Terciario"
    assert result["fuente_origen"] == "rues"


@pytest.mark.asyncio
async def test_consultar_empresa_handles_5xx_from_socrata(
    server_module, mock_transport
) -> None:
    """A failing source MUST be handled gracefully (return None or empty)."""
    mock_transport.get(NATIONAL_URL).mock(
        return_value=httpx.Response(503, text="Service Unavailable")
    )
    mock_transport.get(REGIONAL_URL).mock(
        return_value=httpx.Response(503, text="Service Unavailable")
    )

    tools = await server_module.mcp.get_tools()
    tool_fn = tools["consultar_empresa"].fn  # type: ignore[attr-defined]
    result = await tool_fn(razon_social_o_nit="TECNOINNSOFT SAS")

    assert not result


@pytest.mark.asyncio
async def test_consultar_empresa_falls_back_to_the_regional_dataset(
    server_module, mock_transport
) -> None:
    """No match in the registry → the regional dataset answers."""
    mock_transport.get(NATIONAL_URL).mock(return_value=httpx.Response(200, json=[]))
    mock_transport.get(REGIONAL_URL).mock(
        return_value=httpx.Response(
            200,
            json=[
                {
                    "razon_social": "TECNOINNSOFT RUES SAS",
                    "identificacion": "900-rues-2",
                    "ciiu_1": "I5612 ** Expendio por autoservicio de comidas preparadas",
                    "personal": "10",
                    "mun_comercial": "PEREIRA",
                }
            ],
        )
    )

    tools = await server_module.mcp.get_tools()
    tool_fn = tools["consultar_empresa"].fn  # type: ignore[attr-defined]
    result = await tool_fn(razon_social_o_nit="TECNOINNSOFT RUES SAS")

    assert result is not None
    assert result["fuente_origen"] == "socrata"
    assert result["nit"] == "900-rues-2"
    assert result["numero_empleados"] == 10
