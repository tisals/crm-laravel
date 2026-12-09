"""Economic sector of a CIIU code.

The Decreto 768/2022 table carries no economic-sector column — the risk class
belongs to the activity, nothing else. The sector, however, is a property of
the CIIU itself and is derivable from the DANE CIIU Rev. 4 structure
(Colombia's letter adaptation of the sections):

    Primario    A (agricultura), B (minería)
    Secundario  C (manufactura), D (energía), E (agua), F (construcción)
    Terciario   G (comercio) … S (otros servicios)

Two inputs are accepted:

* the section letter, when the registry gives it — Socrata's ``ciiu_1`` looks
  like ``"S9609 ** Otras actividades de servicios personales n.c.p."``;
* the numeric 4-digit code, whose first two digits are the DANE division
  (01-09 → Primario, 10-42 → Secundario, 45-99 → Terciario).

Both routes agree: division 46 (comercio al por mayor) sits in section G
(Terciario), division 13 (manufactura) in section C (Secundario).

Mirrors ``App\\Empresas\\Domain\\Services\\CiiuSectorResolver`` on the Laravel
side — the two implementations must agree.
"""

from __future__ import annotations

from empresas_colombia.decreto_768 import normalize_ciiu


PRIMARIO = "Primario"
SECUNDARIO = "Secundario"
TERCIARIO = "Terciario"

#: CIIU section letter → economic sector.
LETTER_SECTORS: dict[str, str] = {
    "A": PRIMARIO,
    "B": PRIMARIO,
    "C": SECUNDARIO,
    "D": SECUNDARIO,
    "E": SECUNDARIO,
    "F": SECUNDARIO,
}


def _section_letter(raw: str) -> str | None:
    """Return the CIIU section letter when the value carries one.

    Only the DANE sections A..S are accepted, and only when the value really
    is a letter form: a bare letter ("S"), a letter + code ("S9609") or a
    letter + code + description ("S9609 ** ..."). Anything else falls back to
    the numeric division route — mirrors ``CiiuSectorResolver::resolve()``.
    """
    stripped = raw.strip()

    if not stripped:
        return None

    head = stripped[0].upper()

    if not ("A" <= head <= "S"):
        return None

    rest = stripped[1:].lstrip(" \t-.")

    if not rest or rest.startswith("**") or rest[0].isdigit():
        return head

    return None


def _division_sector(division: int) -> str | None:
    """Map a DANE division (first two digits of the 4-digit code) to a sector."""
    if 1 <= division <= 9:
        return PRIMARIO
    if 10 <= division <= 42:
        return SECUNDARIO
    if 45 <= division <= 99:
        return TERCIARIO

    return None


def resolve(ciiu: str | None) -> str | None:
    """Resolve the economic sector of a CIIU code.

    Args:
        ciiu: ``"S9609"``, ``"9609"``, ``"S9609 ** descripción"``, the 7-digit
            Decreto code (``"1960901"``) or ``None``.

    Returns:
        ``"Primario"``, ``"Secundario"``, ``"Terciario"`` or ``None`` when the
        code does not identify a sector.
    """
    if not ciiu:
        return None

    raw = str(ciiu).strip()

    if not raw:
        return None

    letter = _section_letter(raw)

    if letter is not None:
        if letter in LETTER_SECTORS:
            return LETTER_SECTORS[letter]
        return TERCIARIO

    code = normalize_ciiu(raw)

    if code is None:
        return None

    return _division_sector(int(code[:2]))


__all__ = ["resolve", "PRIMARIO", "SECUNDARIO", "TERCIARIO"]
