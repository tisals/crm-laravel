"""Tests for the multiple-activities rule (a company can have up to 4 CIIUs).

The Decreto 768/2022 classifies each ACTIVITY, and the level that applies
to the employer is the HIGHEST risk among the registered ones: the classes
run I (minimo) to V (maximo), so the highest NUMBER is the highest risk.
"""
from __future__ import annotations

import httpx
import pytest

from empresas_colombia import decreto_768, rues_dump, server


# ---------------------------------------------------------------------------
# The registry exposes the four activities
# ---------------------------------------------------------------------------


def _row(**overrides):
    row = {
        "razon_social": "PAYNET S.A.S",
        "nit": "901222067",
        "digito_verificacion": "4",
        "camara_comercio": "BOGOTA",
        "matricula": "1234567",
        "cod_ciiu_act_econ_pri": "6202",
        "cod_ciiu_act_econ_sec": "5310",
        "ciiu3": "0",
        "ciiu4": "0",
        "estado_matricula": "ACTIVA",
        "tipo_sociedad": "SOCIEDAD COMERCIAL",
    }
    row.update(overrides)
    return row


def test_the_record_carries_the_four_activities() -> None:
    record = rues_dump._to_record(_row(ciiu3="4741", ciiu4="7020"))

    assert record["ciiu_codigo"] == "6202"
    assert record["ciiu_secundario"] == "5310"
    assert record["ciiu_tercero"] == "4741"
    assert record["ciiu_cuarto"] == "7020"
    # Every activity, in registry order.
    assert record["ciius"] == ["6202", "5310", "4741", "7020"]


def test_unset_activities_are_dropped() -> None:
    record = rues_dump._to_record(_row(cod_ciiu_act_econ_sec="0", ciiu3="0", ciiu4="0"))

    assert record["ciius"] == ["6202"]
    assert record["ciiu_secundario"] == ""


# ---------------------------------------------------------------------------
# The highest risk wins
# ---------------------------------------------------------------------------


def test_lookup_many_returns_the_highest_class() -> None:
    """6202 (I) + 5310 (IV) -> IV: the highest risk among the activities."""
    result = decreto_768.lookup_many(["6202", "5310"])

    assert result is not None
    assert result["clase_riesgo_ul_num"] == 4
    assert result["clase_riesgo_ul_desc"] == "IV"
    assert result["ciiu"] == "5310"


def test_lookup_many_ignores_the_activities_it_cannot_classify() -> None:
    """An unknown CIIU must not lower the result."""
    result = decreto_768.lookup_many(["6202", "9999", "5310"])

    assert result is not None
    assert result["clase_riesgo_ul_num"] == 4


def test_lookup_many_returns_none_when_nothing_resolves() -> None:
    assert decreto_768.lookup_many(["9999", "9998"]) is None
    assert decreto_768.lookup_many([]) is None


def test_lookup_many_keeps_the_primary_when_it_is_the_highest() -> None:
    result = decreto_768.lookup_many(["5310", "6202"])

    assert result is not None
    assert result["clase_riesgo_ul_num"] == 4
    assert result["ciiu"] == "5310"


# ---------------------------------------------------------------------------
# The tool payload
# ---------------------------------------------------------------------------


@pytest.mark.asyncio
async def test_consultar_empresa_returns_every_activity(monkeypatch) -> None:
    """The payload carries the whole list and the highest class."""
    from empresas_colombia import server as server_module

    async def fake_search(nombre: str = "", nit: str = "", **kwargs):
        return [rues_dump._to_record(_row(ciiu3="4741"))]

    monkeypatch.setattr(rues_dump, "search", fake_search)
    monkeypatch.setattr(
        server_module.socrata,
        "socrata_query_by_name",
        lambda *args, **kwargs: _empty(),
    )

    tools = await server_module.mcp.get_tools()
    result = await tools["consultar_empresa"].fn(razon_social_o_nit="PAYNET S.A.S")

    assert result is not None
    assert result["ciiu_codigo"] == "6202"
    assert result["ciiu_codigos"] == ["6202", "5310", "4741"]
    # The highest risk among the activities, not the primary one.
    assert result["clase_riesgo_num"] == 4
    # The sector follows the MAIN activity.
    assert result["sector_economico"] == "Terciario"


async def _empty():
    return []
