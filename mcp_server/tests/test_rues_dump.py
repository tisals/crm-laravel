"""Tests for the national registry client (Confecamaras / RUES)."""
from __future__ import annotations

import httpx
import pytest
from urllib.parse import unquote_plus

from empresas_colombia import rues_dump


@pytest.fixture()
def mock_transport():
    return httpx.MockTransport(lambda request: httpx.Response(200, json=[]))


def _row(**overrides):
    row = {
        "razon_social": "ALTYCOMBPO S.A.S",
        "nit": "901222067",
        "digito_verificacion": "4",
        "camara_comercio": "BARRANQUILLA",
        "matricula": "857999",
        "cod_ciiu_act_econ_pri": "8220",
        "cod_ciiu_act_econ_sec": "0",
        "estado_matricula": "ACTIVA",
        "tipo_sociedad": "SOCIEDAD COMERCIAL",
    }
    row.update(overrides)
    return row


def test_normalize_drops_spaces_and_punctuation() -> None:
    assert rues_dump.normalize("ALTYCOM BPO S.A.S") == "ALTYCOMBPOSAS"
    assert rues_dump.normalize("altycom-bpo") == "ALTYCOMBPO"


def test_name_clause_matches_ignoring_spaces_and_dots() -> None:
    clause = rues_dump.name_clause("ALTYCOM BPO S.A.S")
    assert "replace(replace(upper(razon_social),' ',''),'.','')" in clause
    assert "LIKE '%ALTYCOMBPOSAS%'" in clause


def test_nit_clauses_ask_for_every_exact_form_of_the_id() -> None:
    # The registry publishes the tax id WITH its check digit, so the clause
    # asks for every exact form of the same number. The comparison stays
    # LITERAL: a `replace()` around the column kills the index and turns an
    # exact match into a scan of 9.4 million rows (measured: 0,2 s indexed
    # vs 13-15 s with the replace).
    clauses = rues_dump.nit_clauses("901222067-4")

    # The form that carries the check digit comes first: it is the one the
    # registry publishes.
    assert clauses[0] == "nit = '9012220674'"
    assert "nit = '901222067'" in clauses

    # Each form is its own equality: an `in` list does not always keep the
    # index (measured: 0,2 s for the equality, 8 s for the same pair in an
    # `in`).
    assert all("replace(" not in clause for clause in clauses)
    assert all("LIKE" not in clause for clause in clauses)
    assert all(" in (" not in clause for clause in clauses)


def test_nit_clauses_ask_for_the_check_digit_it_cannot_compute() -> None:
    # The check digit of a civil id is not the DIAN one, so every digit is
    # asked for: each one is an indexed equality.
    clauses = rues_dump.nit_clauses("901222067")

    for digito in "0123456789":
        assert f"nit = '901222067{digito}'" in clauses


def test_the_forgiving_nit_clause_is_the_fallback() -> None:
    """For the ids the registry stored with separators (a scan)."""
    assert "LIKE '901222067%'" in rues_dump.nit_clause_fallback("901222067-4")


def test_nit_clause_rejects_a_short_id() -> None:
    with pytest.raises(ValueError):
        rues_dump.nit_clause("123")


def test_the_record_carries_the_legal_form_and_the_representative() -> None:
    record = rues_dump._to_record(
        _row(
            tipo_sociedad="SOCIEDAD COMERCIAL",
            organizacion_juridica="SOCIEDADES POR ACCIONES SIMPLIFICADAS SAS",
            sigla="TECNOINNSOFT",
            representante_legal="AADIL HMAMOUCH",
            num_identificacion_representante_legal="NNCPH1656",
        )
    )

    assert record["tipo_sociedad"] == "SOCIEDAD COMERCIAL"
    assert record["organizacion_juridica"] == "SOCIEDADES POR ACCIONES SIMPLIFICADAS SAS"
    assert record["sigla"] == "TECNOINNSOFT"
    assert record["representante_legal"] == "AADIL HMAMOUCH"
    assert record["representante_legal_id"] == "NNCPH1656"


def test_unset_legal_form_fields_are_empty() -> None:
    record = rues_dump._to_record(_row())

    assert record["representante_legal"] == ""
    assert record["representante_legal_id"] == ""
    assert record["sigla"] == ""


async def test_search_returns_mapped_records(mock_transport) -> None:
    captured: dict[str, str] = {}

    def handler(request: httpx.Request) -> httpx.Response:
        captured["url"] = str(request.url)
        return httpx.Response(200, json=[_row()])

    transport = httpx.MockTransport(handler)

    async with httpx.AsyncClient(transport=transport) as client:
        records = await rues_dump.search(nombre="ALTYCOM BPO S.A.S", client=client)

    assert len(records) == 1
    record = records[0]
    assert record["razon_social"] == "ALTYCOMBPO S.A.S"
    # The CRM stores the tax id without the check digit (9 digits).
    assert record["nit"] == "901222067"
    assert record["nit_digito_verificacion"] == "9012220674"
    assert record["camara_comercio"] == "BARRANQUILLA"
    assert record["ciiu_codigo"] == "8220"
    assert record["fuente"] == "rues"

    url = unquote_plus(captured["url"])
    assert "estado_matricula='ACTIVA'" in url
    # The lookup starts with the indexed prefix query: the RAW name, most
    # specific first.
    assert "LIKE 'ALTYCOM BPO S.A.S%'" in url


async def test_search_filters_cancelled_registrations(mock_transport) -> None:
    def handler(request: httpx.Request) -> httpx.Response:
        return httpx.Response(
            200,
            json=[_row(estado_matricula="MATRÍCULA CANCELADA POR TRASLADO")],
        )

    transport = httpx.MockTransport(handler)

    async with httpx.AsyncClient(transport=transport) as client:
        records = await rues_dump.search(nombre="ALTYCOM", client=client, only_active=False)

    assert len(records) == 1
    assert "CANCELADA" in records[0]["estado_matricula"]


async def test_search_returns_empty_without_a_term(mock_transport) -> None:
    async with httpx.AsyncClient(transport=mock_transport) as client:
        assert await rues_dump.search(client=client) == []


async def test_search_degrades_on_transport_error() -> None:
    def handler(request: httpx.Request) -> httpx.Response:
        raise httpx.ConnectError("boom")

    transport = httpx.MockTransport(handler)

    async with httpx.AsyncClient(transport=transport) as client:
        assert await rues_dump.search(nombre="X", client=client) == []
