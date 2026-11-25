"""Extra tests for the fast (indexed) lookup paths of the national registry."""
from __future__ import annotations

import httpx
import pytest

from empresas_colombia import rues_dump


def test_prefixes_use_the_raw_name_most_specific_first() -> None:
    """The prefixes keep the punctuation and drop the accents.

    The registry writes the name as the chamber did, so a prefix built from
    stripped words never matches: 'SALUD P&P' would become 'SALUD P P'.
    """
    assert rues_dump.prefixes("ALTYCOM BPO S.A.S") == [
        "ALTYCOM BPO S.A.S",
        "ALTYCOM BPO",
        "ALTYCOM",
    ]
    assert rues_dump.prefixes("SALUD P&P") == ["SALUD P&P", "SALUD"]
    assert rues_dump.prefixes("GRUPO EMPRESARIAL PROTECCIÓN SAS")[0] == (
        "GRUPO EMPRESARIAL PROTECCION SAS"
    )
    assert rues_dump.prefixes("") == []


def test_prefix_clause_is_a_prefix_match() -> None:
    clause = rues_dump.prefix_clause("ALTYCOM")
    assert "upper(razon_social) LIKE 'ALTYCOM%'" in clause


def test_prefix_clause_keeps_the_punctuation() -> None:
    """The ampersand is part of the name the registry published."""
    clause = rues_dump.prefix_clause("SALUD P&P")
    assert "upper(razon_social) LIKE 'SALUD P&P%'" in clause


def test_prefix_clause_uppercases_the_pattern() -> None:
    """The column is compared with upper(), so the pattern must be too."""
    assert "LIKE 'TECNOINNSOFT%'" in rues_dump.prefix_clause("Tecnoinnsoft")


def test_similarity_prefers_the_closest_name() -> None:
    close = rues_dump.similarity("ALTYCOM BPO S.A.S", "ALTYCOMBPO S.A.S")
    far = rues_dump.similarity("ALTYCOM BPO S.A.S", "INVERSIONES CASTAÑO LTDA")
    assert close > far
    assert close == 1.0


def test_similarity_ignores_the_legal_form() -> None:
    """Two different companies must not look alike because of the S.A.S."""
    assert rues_dump.similarity("CX COMPUTERS S.A.S", "CX COLOMBIA S.A.S.") < 0.6
    assert rues_dump.similarity("CX COMPUTERS S.A.S", "CX COMPUTERS S.A.S.") == 1.0


def test_similarity_matches_a_name_the_registry_spells_in_full() -> None:
    """The CRM name is usually shorter than the registry's legal name."""
    assert rues_dump.similarity("INSOL INGENIERIA", "INSOL INGENIERIA Y SOLUCIONES S.A.S") == 0.9


async def test_search_prefers_the_prefix_query() -> None:
    """The prefix query is indexed; the slow scan must not be reached."""
    seen: list[str] = []

    def handler(request: httpx.Request) -> httpx.Response:
        seen.append(str(request.url))
        return httpx.Response(
            200,
            json=[
                {
                    "razon_social": "ALTYCOMBPO S.A.S",
                    "nit": "901222067",
                    "digito_verificacion": "4",
                    "camara_comercio": "BARRANQUILLA",
                    "cod_ciiu_act_econ_pri": "8220",
                    "estado_matricula": "ACTIVA",
                }
            ],
        )

    async with httpx.AsyncClient(transport=httpx.MockTransport(handler)) as client:
        records = await rues_dump.search(nombre="ALTYCOM BPO S.A.S", client=client)

    assert len(records) == 1
    assert records[0]["razon_social"] == "ALTYCOMBPO S.A.S"
    # The first prefix tried is the three-word one.
    assert "replace(" not in seen[0]


async def test_search_falls_back_to_the_slow_scan() -> None:
    """When no prefix matches, the space-insensitive scan answers."""
    seen: list[str] = []

    def handler(request: httpx.Request) -> httpx.Response:
        url = str(request.url)
        seen.append(url)

        # The query is URL-encoded, so the clause shows up as "replace".
        if "replace" in url:
            return httpx.Response(
                200,
                json=[
                    {
                        "razon_social": "TOOLS LTDA",
                        "nit": "901222067",
                        "estado_matricula": "ACTIVA",
                    }
                ],
            )

        return httpx.Response(200, json=[])

    async with httpx.AsyncClient(transport=httpx.MockTransport(handler)) as client:
        records = await rues_dump.search(nombre="VA TOOLS LTDA", client=client)

    assert len(records) == 1
    assert any("replace" in url for url in seen)


async def test_search_by_nit_uses_the_indexed_query() -> None:
    seen: list[str] = []

    def handler(request: httpx.Request) -> httpx.Response:
        seen.append(str(request.url))
        return httpx.Response(200, json=[])

    async with httpx.AsyncClient(transport=httpx.MockTransport(handler)) as client:
        await rues_dump.search(nit="901222067", client=client)

    assert "nit" in seen[0]
    assert "replace(" not in seen[0]


async def test_a_failed_attempt_is_repeated(monkeypatch) -> None:
    """The registry sometimes hangs; the attempt is repeated once."""
    monkeypatch.setattr(rues_dump, "RETRY_BACKOFF_S", 0.0)
    attempts = 0

    def handler(request: httpx.Request) -> httpx.Response:
        nonlocal attempts
        attempts += 1

        if attempts == 1:
            return httpx.Response(503, text="Service Unavailable")

        return httpx.Response(
            200,
            json=[
                {
                    "razon_social": "ALTYCOMBPO S.A.S",
                    "nit": "901222067",
                    "estado_matricula": "ACTIVA",
                }
            ],
        )

    async with httpx.AsyncClient(transport=httpx.MockTransport(handler)) as client:
        records = await rues_dump.search(nit="901222067", client=client)

    assert attempts == 2
    assert len(records) == 1


async def test_an_empty_answer_is_not_repeated() -> None:
    """A company that is not in the registry is not a failure.

    The exact (indexed) query is tried first; if it finds nothing the
    forgiving one runs once, so there are two attempts — but neither is
    a RETRY of a failure.
    """
    attempts = 0

    def handler(request: httpx.Request) -> httpx.Response:
        nonlocal attempts
        attempts += 1
        return httpx.Response(200, json=[])

    async with httpx.AsyncClient(transport=httpx.MockTransport(handler)) as client:
        records = await rues_dump.search(nit="901222067", client=client)

    assert attempts == 2
    assert records == []
