"""Decreto 768/2022 lookup.

Reads the canonical matrix from ``resources/decreto_768.json`` (built from
``database/csv/decreto_768.csv`` by :mod:`empresas_colombia.matrix_builder`)
and exposes :func:`lookup`.

Contract (mirrors the Laravel-side ``Decreto768Lookup``):

* Input may be a 4-digit CIIU (``"6202"``), the 7-digit code printed by the
  Decreto (``"1620201"`` = risk digit + CIIU + subactivity), or the Socrata
  form (``"S6202 ** Comercio al por mayor de ..."``).
* A CIIU whose activities all carry the same risk class resolves directly.
* A CIIU that carries more than one risk class (129 of the 493 codes) is
  resolved by the description of the activity, exactly as the Decreto's
  "Anexo técnico" (literal B.3) prescribes.
* An unknown CIIU, a missing description or an unconvincing match returns
  ``None``. NOTHING is inferred: the previous first-digit inference
  (0|1 -> III, 2|3|4 -> IV, else -> I) contradicted the official table.
"""

from __future__ import annotations

import json
import os
import re
import unicodedata
from pathlib import Path
from typing import Any, Optional


_MATRIX: Optional[dict[str, Any]] = None
_MATRIX_PATH: Optional[Path] = None

#: Where the canonical matrix lives. The container image copies it to
#: ``/app/resources`` (see the Dockerfile); the source tree keeps it next to
#: the package.
RESOURCE_PATH_ENV = "DECRETO_768_RESOURCE_PATH"

#: Similarity threshold under which a description match is rejected.
MATCH_THRESHOLD = 0.8


def _matrix_path() -> Path:
    """Return the filesystem path to ``resources/decreto_768.json``."""
    global _MATRIX_PATH
    if _MATRIX_PATH is not None:
        return _MATRIX_PATH

    configured = os.getenv(RESOURCE_PATH_ENV)

    if configured:
        _MATRIX_PATH = Path(configured)
        return _MATRIX_PATH

    _MATRIX_PATH = Path(__file__).resolve().parents[2] / "resources" / "decreto_768.json"
    return _MATRIX_PATH


def _load_matrix() -> dict[str, Any]:
    """Load the canonical Decreto 768/2022 matrix (cached at module load)."""
    global _MATRIX
    if _MATRIX is not None:
        return _MATRIX
    path = _matrix_path()
    with path.open("r", encoding="utf-8") as fh:
        _MATRIX = json.load(fh)
    return _MATRIX


def reload_matrix(path: Path | str | None = None) -> dict[str, Any]:
    """Force a reload of the matrix from disk (used by tests).

    Args:
        path: Optional alternative matrix file (tests use a temporary copy).
    """
    global _MATRIX, _MATRIX_PATH
    _MATRIX = None
    _MATRIX_PATH = Path(path) if path is not None else None
    return _load_matrix()


def _extract_description(raw: str) -> str | None:
    """Return the description carried by a Socrata-style CIIU field.

    Socrata's ``ciiu_1`` looks like ``"S9609 ** Otras actividades de
    servicios personales n.c.p."`` — the description follows the ``**``.
    """
    if "**" not in raw:
        return None
    description = raw.split("**", 1)[1].strip()
    return description or None


def normalize_ciiu(ciiu: str) -> str | None:
    """Normalise any accepted CIIU shape to its 4-digit code.

    Rules:
        * ``"S6202"`` / ``"S6202 ** description"`` -> ``"6202"`` (the letter is
          the CIIU section, the digits are the DANE code).
        * 7 digits -> digits 2-5 (the Decreto prints the risk class first and
          the CIIU in positions 2..5).
        * exactly 4 digits -> as-is.
        * anything else -> ``None``.
    """
    raw = (ciiu or "").strip()

    letter_form = re.match(r"^\s*([A-Za-z])\s*[-.]?\s*(\d{4})\b", raw)
    if letter_form:
        return letter_form.group(2)

    digits = "".join(ch for ch in raw if ch.isdigit())
    if len(digits) == 7:
        return digits[1:5]
    if len(digits) == 4:
        return digits
    return None


def _normalize_text(text: str) -> str:
    """Lowercase, strip accents and collapse punctuation for comparisons."""
    decomposed = unicodedata.normalize("NFKD", text.lower())
    stripped = "".join(ch for ch in decomposed if not unicodedata.combining(ch))
    return re.sub(r"[^a-z0-9ñ]+", " ", stripped).strip()


def _similarity(candidate: str, target: str) -> float:
    """Score how well ``candidate`` (the Decreto description) matches ``target``.

    * exact match after normalisation -> 1.0
    * one text contains the other -> 0.9 (the RUT description is usually a
      prefix of the Decreto's "descripción de actividad económica final").
      Both texts must carry at least three tokens, otherwise a one-word
      description would match any text containing that word.
    * otherwise -> token overlap (Jaccard), which penalises a short
      description against a long one.
    """
    left = _normalize_text(candidate)
    right = _normalize_text(target)

    if not left or not right:
        return 0.0
    if left == right:
        return 1.0

    left_tokens = left.split()
    right_tokens = right.split()

    if len(left_tokens) >= 3 and len(right_tokens) >= 3:
        if left in right or right in left:
            return 0.9

    union = set(left_tokens) | set(right_tokens)
    if not union:
        return 0.0

    return len(set(left_tokens) & set(right_tokens)) / len(union)


def _best_match(description: str, candidates: list[dict[str, Any]]) -> dict[str, Any] | None:
    """Return the candidate that best matches ``description``.

    Ties between candidates with DIFFERENT risk classes resolve to ``None``:
    the Decreto does not allow guessing the class of an activity.
    """
    best_score = 0.0
    best: list[dict[str, Any]] = []

    for candidate in candidates:
        score = _similarity(str(candidate.get("descripcion") or ""), description)
        if score > best_score:
            best_score = score
            best = [candidate]
        elif score == best_score and score > 0:
            best.append(candidate)

    if not best or best_score < MATCH_THRESHOLD:
        return None

    classes = {row.get("clase_riesgo_ul_num") for row in best}
    if len(classes) > 1:
        return None

    return best[0]


def lookup(ciiu: str, descripcion: str | None = None) -> Optional[dict[str, Any]]:
    """Look up the Decreto 768/2022 risk class for a CIIU code.

    Args:
        ciiu: CIIU code in any accepted shape (4-digit, 7-digit, or the
            Socrata ``"S6202 ** description"`` form).
        descripcion: Description of the economic activity. Required to
            disambiguate the CIIU codes that carry more than one risk class;
            when omitted, the description carried by ``ciiu`` is used.

    Returns:
        A dict with ``clase_riesgo_ul_num`` (1..5), ``clase_riesgo_ul_desc``
        (the Roman numeral) and ``fuente``; plus ``codigo_adicional`` and
        ``descripcion`` when the class was resolved from a specific activity.
        ``None`` when the CIIU is unknown or ambiguous.
    """
    raw = (ciiu or "").strip()
    code = normalize_ciiu(raw)
    if code is None:
        return None

    matrix = _load_matrix()
    entries = matrix.get("entries", {}) or {}

    if code in entries:
        return dict(entries[code])

    alternativas = matrix.get("alternativas", {}) or {}
    candidates = alternativas.get(code)
    if not candidates:
        return None

    text = descripcion.strip() if descripcion and descripcion.strip() else _extract_description(raw)
    if not text:
        return None

    match = _best_match(text, candidates)
    if match is None:
        return None

    return {
        "clase_riesgo_ul_num": match.get("clase_riesgo_ul_num"),
        "clase_riesgo_ul_desc": match.get("clase_riesgo_ul_desc"),
        "fuente": match.get("fuente", "decreto_768/2022"),
        "codigo_adicional": match.get("codigo_adicional"),
        "descripcion": match.get("descripcion"),
    }


def lookup_many(
    ciius: "list[str] | tuple[str, ...]",
    descripciones: "dict[str, str] | None" = None,
) -> Optional[dict[str, Any]]:
    """Look up the risk class of a company that has SEVERAL activities.

    A company can register up to four economic activities (primary,
    secondary, third and fourth). The Decreto 768/2022 classifies each
    ACTIVITY, and the level that applies to the employer is the HIGHEST
    risk among the registered ones: the risk classes run I (minimo) to
    V (maximo), so the highest number is the highest risk.

    Activities the Decreto does not classify (unknown CIIU, or a CIIU that
    carries several classes and cannot be told apart without the description
    of the specific activity) are simply skipped — they never lower the
    result.

    Args:
        ciius: The CIIU codes of the company's activities.
        descripciones: Optional map of CIIU code -> description of the
            activity, used to disambiguate the CIIU codes that carry more
            than one class.

    Returns:
        The winning entry (same shape as :func:`lookup`) plus the CIIU it
        came from; ``None`` when no activity could be classified.
    """
    best: Optional[dict[str, Any]] = None
    best_class = 0

    for raw in ciius or ():
        code = normalize_ciiu(str(raw or ""))
        if code is None:
            continue

        description = (descripciones or {}).get(code)
        entry = lookup(code, description)

        if entry is None:
            continue

        value = entry.get("clase_riesgo_ul_num")
        if not isinstance(value, int):
            continue

        if value > best_class:
            best_class = value
            best = dict(entry)
            best["ciiu"] = code

    return best


__all__ = ["lookup", "lookup_many", "reload_matrix", "normalize_ciiu", "MATCH_THRESHOLD"]
