"""The accents must be transliterated, not dropped."""
from __future__ import annotations

from empresas_colombia import rues_dump


def test_normalize_transliterates_the_accents() -> None:
    # The registry writes "PROTECCION" and the CRM "PROTECCIÓN": dropping the
    # accented letter instead of transliterating it made the names
    # incomparable ("PROTECCIN" vs "PROTECCION").
    assert rues_dump.normalize("PROTECCIÓN") == "PROTECCION"
    assert rues_dump.normalize("GRUPO EMPRESARIAL PROTECCIÓN SAS") == (
        "GRUPOEMPRESARIALPROTECCIONSAS"
    )
    assert rues_dump.normalize("Ñ") == "N"
    assert rues_dump.normalize("AÉÍÓÚ") == "AEIOU"


def test_the_prefix_clause_keeps_the_accents_transliterated() -> None:
    assert rues_dump.prefix_clause("Protección") == "upper(razon_social) LIKE 'PROTECCION%'"


def test_similarity_matches_accented_and_unaccented_names() -> None:
    assert rues_dump.similarity("GRUPO EMPRESARIAL PROTECCIÓN SAS", "GRUPO EMPRESARIAL PROTECCION SAS") == 1.0
    assert rues_dump.similarity("PROTECCIÓN S.A.S", "PROTECCION S.A.S.") == 1.0
