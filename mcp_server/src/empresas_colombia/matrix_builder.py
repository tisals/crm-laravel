"""Build the canonical Decreto 768/2022 matrix payload from the source CSV.

The canonical source of the matrix is ``database/csv/decreto_768.csv`` — the
rows extracted from the official "Anexo técnico" table of Decreto 768 de 2022
("Tabla de Clasificación de Actividades Económicas para el Sistema General de
Riesgos Laborales").

This module derives the same two structures the Laravel config derives from
the same CSV, so both sides of the dual-file contract stay in sync:

``entries``
    4-digit CIIU -> risk class, for the CIIU codes whose activities all carry
    the same class.
``alternativas``
    4-digit CIIU -> the normative rows for the CIIU codes that carry more than
    one risk class. The Decreto resolves those by the description of the
    activity (Anexo técnico, literal B.3).

Usage::

    python -m empresas_colombia.matrix_builder \\
        --csv ../../database/csv/decreto_768.csv \\
        --out resources/decreto_768.json
"""

from __future__ import annotations

import argparse
import csv
import json
from pathlib import Path
from typing import Any, Iterable


CLASS_LABELS: dict[int, str] = {1: "I", 2: "II", 3: "III", 4: "IV", 5: "V"}
SOURCE = "decreto_768/2022"

DEFAULT_CSV = Path(__file__).resolve().parents[3] / "database" / "csv" / "decreto_768.csv"
DEFAULT_JSON = Path(__file__).resolve().parents[2] / "resources" / "decreto_768.json"

META: dict[str, Any] = {
    "source": "Decreto 768 de 2022 (Mintrabajo Colombia) — Anexo técnico, "
    "Tabla de Clasificación de Actividades Económicas para el Sistema General "
    "de Riesgos Laborales",
    "canonical_csv": "database/csv/decreto_768.csv",
    "shape": "ciiu_4digit -> { clase_riesgo_ul_num:int, clase_riesgo_ul_desc:string, "
    "fuente:string } | alternativas: ciiu_4digit -> [{ clase_riesgo_ul_num:int, "
    "clase_riesgo_ul_desc:string, codigo_adicional:string, descripcion:string, fuente:string }]",
    "mirror": "config/decreto_768.php (Laravel-side) derives the same payload from the "
    "same CSV; the CI drift check enforces that both sides carry identical content.",
    "note": "The risk class belongs to the ACTIVITY, not to the CIIU code: 129 of the 493 "
    "CIIU codes carry more than one class and are disambiguated by the description of "
    "the activity. No inference is applied.",
}


def _read_rows(csv_path: Path) -> dict[str, list[dict[str, Any]]]:
    """Group the CSV rows by 4-digit CIIU code."""
    by_ciiu: dict[str, list[dict[str, Any]]] = {}

    with csv_path.open(encoding="utf-8", newline="") as handle:
        for row in csv.DictReader(handle):
            ciiu = (row.get("ciiu_codigo") or "").strip()
            try:
                riesgo = int((row.get("clase_riesgo_ul_num") or "").strip())
            except ValueError:
                continue
            if not ciiu or riesgo not in CLASS_LABELS:
                continue
            by_ciiu.setdefault(ciiu, []).append(
                {
                    "clase_riesgo_ul_num": riesgo,
                    "clase_riesgo_ul_desc": CLASS_LABELS[riesgo],
                    "codigo_adicional": (row.get("codigo_adicional") or "").strip(),
                    "descripcion": (row.get("descripcion") or "").strip(),
                    "fuente": SOURCE,
                }
            )

    return by_ciiu


def build_matrix(csv_path: Path | str = DEFAULT_CSV) -> dict[str, Any]:
    """Return the matrix payload: ``{"_meta": ..., "entries": ..., "alternativas": ...}``."""
    by_ciiu = _read_rows(Path(csv_path))

    entries: dict[str, dict[str, Any]] = {}
    alternativas: dict[str, list[dict[str, Any]]] = {}

    for ciiu, rows in by_ciiu.items():
        classes = {row["clase_riesgo_ul_num"] for row in rows}
        if len(classes) == 1:
            riesgo = rows[0]["clase_riesgo_ul_num"]
            entries[ciiu] = {
                "clase_riesgo_ul_num": riesgo,
                "clase_riesgo_ul_desc": CLASS_LABELS[riesgo],
                "fuente": SOURCE,
            }
        else:
            alternativas[ciiu] = rows

    return {
        "_meta": dict(META),
        "entries": dict(sorted(entries.items())),
        "alternativas": dict(sorted(alternativas.items())),
    }


def render(payload: dict[str, Any]) -> str:
    """Render the payload as the canonical on-disk JSON text."""
    return json.dumps(payload, ensure_ascii=False, indent=4, sort_keys=False) + "\n"


def main(argv: Iterable[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description="Rebuild the Decreto 768/2022 matrix JSON.")
    parser.add_argument("--csv", type=Path, default=DEFAULT_CSV, help="Canonical source CSV.")
    parser.add_argument("--out", type=Path, default=DEFAULT_JSON, help="Matrix JSON to write.")
    parser.add_argument(
        "--check",
        action="store_true",
        help="Do not write; exit 1 when the target differs from the freshly built matrix.",
    )
    args = parser.parse_args(list(argv) if argv is not None else None)

    rendered = render(build_matrix(args.csv))

    if args.check:
        current = args.out.read_text(encoding="utf-8") if args.out.exists() else ""
        if current != rendered:
            print(f"drift: {args.out} differs from the matrix built from {args.csv}")
            return 1
        print(f"ok: {args.out} matches {args.csv}")
        return 0

    args.out.parent.mkdir(parents=True, exist_ok=True)
    args.out.write_text(rendered, encoding="utf-8", newline="\n")
    print(f"wrote {args.out}")
    return 0


if __name__ == "__main__":  # pragma: no cover
    raise SystemExit(main())
