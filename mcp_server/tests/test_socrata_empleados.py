"""Tests for the headcount lookup (the chamber datasets)."""

from __future__ import annotations

import httpx
import pytest

from empresas_colombia import socrata


def test_el_digito_de_verificacion_es_el_de_la_dian() -> None:
    # 800197268 -> 4, 891408584 -> 5, 100018892 -> 5
    assert socrata.digito_verificacion("800197268") == "4"
    assert socrata.digito_verificacion("891408584") == "5"
    assert socrata.digito_verificacion("100018892") == "5"


def test_un_id_sin_digito_no_tiene_digito() -> None:
    assert socrata.digito_verificacion("1234") == ""
    assert socrata.digito_verificacion("") == ""


def test_las_variantes_del_nit_cubren_las_tres_formas() -> None:
    # The datasets store the tax id with the check digit, without it, or as
    # its 8-digit base. All three are the same number.
    assert socrata.variantes_nit("8914085845") == ["8914085845", "891408584", "89140858"]
    assert socrata.variantes_nit("891408584") == ["891408584", "89140858", "8914085845"]


def test_la_cedula_no_se_inventa_un_digito() -> None:
    assert socrata.variantes_nit("10010689") == ["10010689"]


def test_el_registro_define_a_que_camara_se_le_pregunta() -> None:
    pereira = socrata.datasets_por_camara("CAMARA DE COMERCIO DE PEREIRA")
    assert [d["id"] for d in pereira] == ["jdru-qe2j"]

    # Bogota has no dataset with the headcount published: there is nothing
    # to ask, and the caller falls back to a bounded sweep.
    assert socrata.datasets_por_camara("BOGOTA") == []
    assert socrata.datasets_por_camara(None) == []


def _mock_transport(captura: list[str], payload: list[dict]) -> httpx.MockTransport:
    def handler(request: httpx.Request) -> httpx.Response:
        captura.append(str(request.url))
        return httpx.Response(200, json=payload)

    return httpx.MockTransport(handler)


@pytest.mark.asyncio
async def test_la_consulta_por_nit_devuelve_el_numero_de_empleados() -> None:
    captura: list[str] = []
    transporte = _mock_transport(
        captura,
        [{"razon_social": "FRISBY S.A. BIC", "identificacion": "8914085845", "personal": "4950"}],
    )

    async with httpx.AsyncClient(transport=transporte) as cliente:
        registros = await socrata.socrata_query_by_nit(
            "8914085845",
            datasets=[socrata.DATASETS_EMPLEADOS[0]],
            client=cliente,
        )

    assert len(registros) == 1
    assert registros[0]["personal"] == "4950"
    assert registros[0]["fuente"] == "socrata"


@pytest.mark.asyncio
async def test_el_where_lleva_las_tres_formas_del_nit() -> None:
    captura: list[str] = []
    transporte = _mock_transport(captura, [])

    async with httpx.AsyncClient(transport=transporte) as cliente:
        await socrata.socrata_query_by_nit(
            "8914085845",
            datasets=[socrata.DATASETS_EMPLEADOS[0]],
            client=cliente,
        )

    url = captura[0]
    assert "8914085845" in url
    assert "891408584" in url
    assert "89140858" in url
    assert "%24where" in url or "$where" in url


@pytest.mark.asyncio
async def test_sin_coincidencia_no_hay_numero_de_empleados() -> None:
    transporte = _mock_transport([], [])

    async with httpx.AsyncClient(transport=transporte) as cliente:
        personal, dataset = await socrata.socrata_empleados_por_nit(
            "000000000",
            camara_comercio="PEREIRA",
            client=cliente,
        )

    assert personal is None
    assert dataset is None


@pytest.mark.asyncio
async def test_un_error_de_red_no_rompe_la_busqueda() -> None:
    def handler(request: httpx.Request) -> httpx.Response:
        raise httpx.ConnectError("boom")

    async with httpx.AsyncClient(transport=httpx.MockTransport(handler)) as cliente:
        personal, _ = await socrata.socrata_empleados_por_nit(
            "8914085845",
            camara_comercio="PEREIRA",
            client=cliente,
        )

    assert personal is None
