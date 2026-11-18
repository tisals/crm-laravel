"""Tests for the Decreto 768/2022 lookup function.

The lookup reads ``resources/decreto_768.json`` — the canonical matrix built
from ``database/csv/decreto_768.csv`` — and resolves the risk class of a CIIU.

The contract mirrors the Laravel-side ``Decreto768Lookup``:

* a CIIU whose activities all carry the same class resolves by code;
* a CIIU that carries several classes (129 of the 493 codes in the Decreto)
  is resolved by the description of the activity;
* an unknown CIIU returns ``None`` — nothing is inferred.
"""

from __future__ import annotations

import json
from pathlib import Path

import pytest


PACKAGE_ROOT = Path(__file__).resolve().parent.parent
RESOURCES = PACKAGE_ROOT / "resources"
CANONICAL_MATRIX = RESOURCES / "decreto_768.json"

# Verbatim fixtures from the Decreto 768/2022 table.
DESC_FUMIGACION = (
    "Actividades de apoyo a la agricultura, incluye la fumigación y fertilización aérea."
)
DESC_MAQUINARIA = (
    "Actividades de apoyo a la agricultura, incluye suministro o alquiler de maquinaria "
    "agrícola con operadores y personal."
)
DESC_SEMILLAS = (
    "Comercio al por mayor de materias primas agropecuarias; animales vivos, incluye el "
    "comercio al por mayor de semillas y forrajes."
)


@pytest.fixture()
def production_matrix():
    """Load the real matrix from disk (read-only)."""
    from empresas_colombia import decreto_768

    return decreto_768.reload_matrix(CANONICAL_MATRIX)


@pytest.fixture()
def temp_matrix(tmp_path: Path):
    """Write a throw-away matrix and point the module at it."""
    from empresas_colombia import decreto_768

    def _write(entries: dict, alternativas: dict | None = None) -> Path:
        payload = {
            "_meta": {"source": "test fixture"},
            "entries": entries,
            "alternativas": alternativas or {},
        }
        path = tmp_path / "decreto_768.json"
        path.write_text(json.dumps(payload, ensure_ascii=False), encoding="utf-8")
        decreto_768.reload_matrix(path)
        return path

    yield _write

    # Restore the production matrix for the next test.
    decreto_768.reload_matrix(CANONICAL_MATRIX)


# ---------------------------------------------------------------------------
# Production matrix
# ---------------------------------------------------------------------------


def test_production_matrix_is_populated(production_matrix):
    """The canonical matrix carries the whole Decreto table."""
    assert len(production_matrix["entries"]) == 364
    assert len(production_matrix["alternativas"]) == 129


def test_lookup_resolves_a_single_class_code(production_matrix):
    """0111 carries class II for every activity → resolves by code alone."""
    from empresas_colombia import decreto_768

    result = decreto_768.lookup("0111")
    assert result is not None
    assert result["clase_riesgo_ul_num"] == 2
    assert result["clase_riesgo_ul_desc"] == "II"
    assert result["fuente"] == "decreto_768/2022"


def test_lookup_returns_none_for_ambiguous_code_without_description(production_matrix):
    """0161 carries classes II, IV and V — the description is required."""
    from empresas_colombia import decreto_768

    assert decreto_768.lookup("0161") is None


def test_lookup_resolves_ambiguous_code_by_description(production_matrix):
    """The description of the activity selects the risk class."""
    from empresas_colombia import decreto_768

    result = decreto_768.lookup("0161", DESC_FUMIGACION)
    assert result is not None
    assert result["clase_riesgo_ul_num"] == 5
    assert result["clase_riesgo_ul_desc"] == "V"
    assert result["codigo_adicional"] == "01"


def test_lookup_resolves_from_the_socrata_field(production_matrix):
    """Socrata's `ciiu_1` carries letter + code + description."""
    from empresas_colombia import decreto_768

    result = decreto_768.lookup(f"S0161 **{DESC_MAQUINARIA}")
    assert result is not None
    assert result["clase_riesgo_ul_num"] == 4
    assert result["clase_riesgo_ul_desc"] == "IV"


def test_lookup_returns_none_when_the_description_ties_several_classes(production_matrix):
    """A generic description matches II, IV and V → no guessing."""
    from empresas_colombia import decreto_768

    assert decreto_768.lookup("0161", "Actividades de apoyo a la agricultura") is None


def test_lookup_normalizes_the_seven_digit_decreto_code(production_matrix):
    """'2016101' = risk class 2 + CIIU 0161 + subactivity 01."""
    from empresas_colombia import decreto_768

    result = decreto_768.lookup("2016101", DESC_FUMIGACION)
    assert result is not None
    assert result["clase_riesgo_ul_num"] == 5


def test_lookup_returns_none_for_unknown_code_instead_of_inferring(production_matrix):
    """The old first-digit inference contradicted the official table."""
    from empresas_colombia import decreto_768

    assert decreto_768.lookup("9999") is None
    assert decreto_768.lookup("1234") is None
    assert decreto_768.lookup("0999") is None


def test_lookup_returns_none_for_malformed_input(production_matrix):
    from empresas_colombia import decreto_768

    assert decreto_768.lookup("") is None
    assert decreto_768.lookup("ABCDE") is None
    assert decreto_768.lookup("...") is None


# ---------------------------------------------------------------------------
# Fixture matrix (edge cases)
# ---------------------------------------------------------------------------


def test_lookup_matches_the_entry_exactly(temp_matrix):
    from empresas_colombia import decreto_768

    temp_matrix(
        {
            "6202": {
                "clase_riesgo_ul_num": 3,
                "clase_riesgo_ul_desc": "III",
                "fuente": "decreto_768/2022",
            }
        }
    )

    result = decreto_768.lookup("6202")
    assert result is not None
    assert result["clase_riesgo_ul_num"] == 3


def test_lookup_rejects_a_weak_description_match(temp_matrix):
    """An unrelated description must not resolve an ambiguous code."""
    from empresas_colombia import decreto_768

    temp_matrix(
        {},
        {
            "4620": [
                {
                    "clase_riesgo_ul_num": 1,
                    "clase_riesgo_ul_desc": "I",
                    "codigo_adicional": "01",
                    "descripcion": "Comercio al por mayor de materias primas agropecuarias.",
                    "fuente": "decreto_768/2022",
                },
                {
                    "clase_riesgo_ul_num": 2,
                    "clase_riesgo_ul_desc": "II",
                    "codigo_adicional": "02",
                    "descripcion": "Comercio al por mayor de semillas y forrajes.",
                    "fuente": "decreto_768/2022",
                },
            ]
        },
    )

    assert decreto_768.lookup("4620", "Zapatería y curtidos") is None
    assert decreto_768.lookup("4620", "Comercio al por mayor de semillas y forrajes.") is not None


def test_lookup_returns_none_when_alternatives_are_empty(temp_matrix):
    from empresas_colombia import decreto_768

    temp_matrix({}, {"4620": []})

    assert decreto_768.lookup("4620", DESC_SEMILLAS) is None
