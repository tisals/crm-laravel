"""End-to-end check of the enrichment endpoint from the MCP side.

Opt-in: the fixture (MCP server + mock Socrata) must be running and the
Laravel API must be reachable::

    docker compose -f mcp_server/docker-compose.dev.yml up -d
    MCP_E2E=1 CRM_API_URL=http://localhost:8001 CRM_API_TOKEN=<token> \\
        python -m pytest mcp_server/tests/integration -v

The test hits the Laravel endpoint and checks that the enrichment landed
with the data the mock Socrata serves.
"""

from __future__ import annotations

import os

import httpx
import pytest


API_URL = os.getenv("CRM_API_URL", "http://localhost:8001")
API_TOKEN = os.getenv("CRM_API_TOKEN", "")
MCP_E2E = os.getenv("MCP_E2E", "")

pytestmark = pytest.mark.skipif(
    not MCP_E2E or not API_TOKEN,
    reason="MCP_E2E=1 and CRM_API_TOKEN are required for the e2e run",
)


def _headers() -> dict[str, str]:
    return {"Authorization": f"Bearer {API_TOKEN}"}


def test_enrichment_endpoint_returns_the_mock_payload() -> None:
    """The sync enrichment returns what the mock Socrata serves."""
    with httpx.Client(timeout=60) as client:
        entities = client.get(f"{API_URL}/api/v1/entidad", headers=_headers())
        entities.raise_for_status()

        payload = entities.json().get("data") or {}
        rows = payload.get("data") or []
        assert rows, "the CRM must have at least one entity to enrich"

        entidad_id = rows[0]["id"]

        response = client.post(
            f"{API_URL}/api/v1/entidad/{entidad_id}/enriquecer",
            headers={**_headers(), "Content-Type": "application/json"},
            json={"sync": True},
        )

    assert response.status_code == 200, response.text
    data = response.json()["data"]

    # The mock Socrata serves FRISBY S.A. BIC (tax id 8914085845).
    assert data["nit"] == "8914085845"
    assert data["numero_empleados"] == 4950
    assert data["ciiu_codigo"] == "5612"
    assert data["sector_economico"] == "Terciario"
    assert data["fuente_origen"] == "socrata"


def test_mcp_rest_adapter_is_reachable() -> None:
    """The MCP server answers on the REST adapter the Laravel client uses."""
    mcp_url = os.getenv("EMPRESAS_MCP_URL", "http://localhost:8000")

    with httpx.Client(timeout=30) as client:
        response = client.post(
            f"{mcp_url.rstrip('/')}/tools/buscar_por_dominio",
            json={"dominio": "frisby"},
        )

    assert response.status_code == 200
    result = response.json()["result"]
    assert result[0]["razon_social"] == "FRISBY S.A. BIC"
