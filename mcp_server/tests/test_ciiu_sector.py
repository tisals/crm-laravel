"""Tests for the economic sector of a CIIU code.

Mirrors ``App\\Empresas\\Domain\\Services\\CiiuSectorResolver`` on the Laravel
side — the two implementations must agree.
"""

from __future__ import annotations

import pytest

from empresas_colombia import ciiu_sector


@pytest.mark.parametrize(
    "ciiu,expected",
    [
        # A — agricultura, B — minería.
        ("A0111", "Primario"),
        ("B1410", "Primario"),
        # Divisions 01-09 → agricultura + minería.
        ("0111", "Primario"),
        ("0161", "Primario"),
    ],
)
def test_resolves_the_primary_sector(ciiu: str, expected: str) -> None:
    assert ciiu_sector.resolve(ciiu) == expected


@pytest.mark.parametrize(
    "ciiu,expected",
    [
        # C — manufactura, D — energía, E — agua, F — construcción.
        ("C1312", "Secundario"),
        ("D3511", "Secundario"),
        ("E3601", "Secundario"),
        ("F4110", "Secundario"),
        # Divisions 10-42 → manufactura + industria + construcción.
        ("1312", "Secundario"),
        ("2670", "Secundario"),
        ("4110", "Secundario"),
    ],
)
def test_resolves_the_secondary_sector(ciiu: str, expected: str) -> None:
    assert ciiu_sector.resolve(ciiu) == expected


@pytest.mark.parametrize(
    "ciiu,expected",
    [
        # G — comercio … S — otros servicios.
        ("G4620", "Terciario"),
        ("I5611", "Terciario"),
        ("S9609", "Terciario"),
        # Divisions 45-99 → comercio … otros servicios.
        ("4620", "Terciario"),
        ("9609", "Terciario"),
    ],
)
def test_resolves_the_tertiary_sector(ciiu: str, expected: str) -> None:
    assert ciiu_sector.resolve(ciiu) == expected


def test_reads_the_socrata_field_with_letter_code_and_description() -> None:
    assert (
        ciiu_sector.resolve("S9609 ** Otras actividades de servicios personales n.c.p.")
        == "Terciario"
    )


def test_reads_the_seven_digit_decreto_code() -> None:
    # 1960901 = riesgo 1 + CIIU 9609 + subactividad 01.
    assert ciiu_sector.resolve("1960901") == "Terciario"


@pytest.mark.parametrize("value", [None, "", "   ", "ABCDE"])
def test_returns_none_for_an_unusable_input(value: str | None) -> None:
    assert ciiu_sector.resolve(value) is None


def test_falls_back_to_the_numeric_route_for_a_non_section_letter() -> None:
    """'X' is not a DANE section → the numeric code decides."""
    assert ciiu_sector.resolve("X1234") == "Secundario"
