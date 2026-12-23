"""National company registry client (Confecamaras / RUES).

The Socrata dataset ``c82u-588k`` ("Personas Naturales, Personas Juridicas y
Entidades Sin Animo de Lucro", published by Confecamaras, Bogota D.C.) is the
national registry: ~9.4 million registrations with the company's legal name,
its tax id, its chamber of commerce and its CIIU codes.

It is the source with actual coverage for the CRM's directory (the other
Socrata dataset used so far, ``jdru-qe2j``, is the Chamber of Commerce of
Pereira and only covers Risaralda).

Matching notes:

* The registry stores the name as the chamber wrote it ("ALTYCOMBPO S.A.S"),
  while the CRM usually has it spelled out ("ALTYCOM BPO S.A.S"). The SoQL
  query therefore compares the name with spaces and dots removed.
* The tax id is stored without the check digit (``nit`` + ``digito_verificacion``
  make the full number), so a CRM tax id is matched by its first nine digits.
* Only ``ACTIVA`` registrations are of interest; the dump also holds cancelled
  and inactive ones.
"""

from __future__ import annotations

import asyncio
import time
import re
import unicodedata
from typing import Any, Optional

import httpx


DEFAULT_BASE_URL = "https://www.datos.gov.co/resource/c82u-588k.json"
DEFAULT_TIMEOUT_S = 90.0
DEFAULT_LIMIT = 5

#: Only these registrations are worth enriching.
ACTIVE_STATE = "ACTIVA"

#: The registry occasionally hangs for more than a minute on a query that
#: usually answers in a second. One attempt is capped so the retry still
#: fits in the caller's budget (the Laravel side waits 300s).
ATTEMPT_TIMEOUT_S = 40.0

#: How many times a failed attempt is repeated.
MAX_ATTEMPTS = 2

#: Pause between attempts.
RETRY_BACKOFF_S = 2.0

#: Total budget of one search. The Laravel side sits behind a 60 s gateway
#: (nginx fastcgi), so a search that runs longer is a 504 for the caller —
#: and a 504 is indistinguishable from "the company does not exist".
#: The tool also queries the regional source afterwards, so this leaves
#: room for it (35 + 10 < 60).
SEARCH_DEADLINE_S = 35.0

#: The budget of the SCAN that backs up the indexed tax id lookup. It is a
#: scan of 9.4 million rows, so it is bounded: a company whose id is not in
#: the index must not hold the queue for the whole deadline.
NIT_SCAN_TIMEOUT_S = 8.0

#: Budget of one prefix query. The generic prefixes (a single common word)
#: are the ones that hang, and they are the least useful.
PREFIX_TIMEOUT_S = 10.0

#: Budget of the slow scan (the last resort).
SCAN_TIMEOUT_S = 20.0

#: Below this many seconds left there is no point in starting a query.
MIN_REMAINING_S = 2.0

#: How many rows the slow (space-insensitive) scan pulls. The set is
#: small, but the exact match was falling outside the page with a tight cut.
SCAN_LIMIT = 50

#: How many rows the coarse prefix query pulls. The prefix narrows the
#: search space cheaply; the similarity decides which one is the company.
PREFIX_LIMIT = 50

#: Minimum similarity for a candidate to be a plausible match. Below it the
#: candidate is noise from the prefix (companies that merely start with the
#: same word) and must not reach the homonymia branch.
MATCH_THRESHOLD = 0.6


def normalize(text: str) -> str:
    """Uppercase, drop the accents and every non-alphanumeric character.

    The accents are TRANSLITERATED, not dropped: the registry writes
    "PROTECCION" while the CRM writes "PROTECCIÓN", and dropping the
    accented letter instead of transliterating it made the two names
    incomparable ("PROTECCIN" vs "PROTECCION") — which sent every accented
    company down the slow scan.
    """
    decomposed = unicodedata.normalize("NFKD", text or "")
    without_accents = "".join(
        char for char in decomposed if not unicodedata.combining(char)
    )

    return re.sub(r"[^A-Z0-9]", "", without_accents.upper())


def name_clause(term: str) -> str:
    """SoQL clause matching the company name ignoring spaces and dots.

    This is the SLOW way: ``replace()`` over 9.4 million rows takes ~10s.
    It is still worth it: it finds the companies whose registry name is
    LONGER than the CRM's ("ASOCIACION CASAMATA" -> "ASOCIACION CASAMATA DE
    OFICIALES EGRESADOS DE LA ESCUELA MILITAR..."), which the prefix ladder
    cannot see.

    The characters stripped here must match the ones ``normalize()`` strips,
    or the two sides of the comparison disagree ("AJ&M" vs "AJ & M").
    """
    normalized = normalize(term)

    if not normalized:
        raise ValueError("the search term is empty")

    return (
        "replace(replace(replace(replace(replace("
        "upper(razon_social),' ',''),'.',''),'&',''),'-','')) "
        f"LIKE '%{normalized}%'"
    )


def _transliterate(text: str) -> str:
    """Uppercase with the accents transliterated, the punctuation KEPT."""
    decomposed = unicodedata.normalize("NFKD", text or "")
    without_accents = "".join(
        char for char in decomposed if not unicodedata.combining(char)
    )

    return without_accents.upper()


def prefix_clause(prefix: str) -> str:
    """SoQL clause matching a name PREFIX — the indexed (fast) variant.

    The pattern is the RAW text with the accents transliterated, so it
    matches how the registry stores the name ("SALUD P&P S.A.S",
    "GRUPO EMPRESARIAL PROTECCION"). A quote in the name would break the
    clause.
    """
    cleaned = _transliterate(prefix or "").strip()

    if not cleaned:
        raise ValueError("the search prefix is empty")

    cleaned = cleaned.replace("'", "''")

    return f"upper(razon_social) LIKE '{cleaned}%'"


def prefixes(nombre: str) -> list[str]:
    """The name prefixes worth trying, most specific first.

    The prefixes are the RAW words of the name (the punctuation is kept) with
    the accents transliterated. Two reasons:

    - the registry writes "SALUD P&P S.A.S": a prefix built from stripped
      words ("SALUD P P") never matches it, while the raw one does;
    - the raw prefix hits the index (0.3s) and returns a small, exact set,
      so the match is never cut off by the LIMIT. The normalized prefixes
      matched a set of hundreds of unrelated companies ("SALUD PA...") and
      the right one fell outside the page.

    The most specific prefix first, down to the single word.
    """
    words = _transliterate(nombre).split()
    out: list[str] = []

    for count in (4, 3, 2, 1):
        candidate = " ".join(words[:count]).strip()

        if candidate and candidate not in out:
            out.append(candidate)

    return out


#: The legal form of the company ("S.A.S", "LTDA", ...). It says nothing
#: about WHICH company it is, so it is dropped before comparing names —
#: otherwise "CX COMPUTERS S.A.S." and "CX COLOMBIA S.A.S." look alike.
LEGAL_FORM = re.compile(
    r"\b(?:S\.?\s*A\.?\s*S\.?|S\.?\s*A\.?|LTDA|LIMITADA|S\.?\s*R\.?\s*L\.?|"
    r"E\.?\s*U\.?|C\.?\s*I\.?\s*A\.?|COMPANIA)\b",
    re.IGNORECASE,
)


def _strip_accents(text: str) -> str:
    """Transliterate the accents (PROTECCIÓN -> PROTECCION)."""
    decomposed = unicodedata.normalize("NFKD", text or "")

    return "".join(char for char in decomposed if not unicodedata.combining(char))


def _tokens(text: str) -> set[str]:
    """The words of a name, without its legal form."""
    cleaned = LEGAL_FORM.sub(" ", _strip_accents(text or ""))

    return {token for token in re.findall(r"[A-Z0-9]+", cleaned.upper()) if token}


def similarity(left: str, right: str) -> float:
    """How close two company names are.

    1.0  the same name, ignoring spaces and punctuation
         ("ALTYCOM BPO S.A.S" == "ALTYCOMBPO S.A.S");
    0.9  one name contains the other — the registry spells the full legal
         name, so the CRM's shorter name matches it;
    else word overlap (Jaccard) over the words of each name, ignoring the
    legal form.
    """
    flat_left = normalize(left)
    flat_right = normalize(right)

    if not flat_left or not flat_right:
        return 0.0

    if flat_left == flat_right:
        return 1.0

    if flat_left in flat_right or flat_right in flat_left:
        return 0.9

    left_tokens = _tokens(left)
    right_tokens = _tokens(right)

    if not left_tokens or not right_tokens:
        return 0.0

    return len(left_tokens & right_tokens) / len(left_tokens | right_tokens)


def digito_verificacion(nit: str) -> str:
    """The DIAN check digit of a 9-digit tax id ("" when it does not apply).

    Only for LEGAL entities: the check digit of a civil id (a natural
    person's id) follows another rule, so it is never guessed here.
    """
    digits = re.sub(r"\D", "", nit or "")

    if len(digits) != 9:
        return ""

    total = sum(int(digits[len(digits) - 1 - i]) * DIAN_DV_WEIGHTS[i] for i in range(9))
    resto = 11 - (total % 11)

    # Un resto >= 10 no es un digito: vale 0. Ojo, el resto 11 (la suma
    # es multiplo de 11) tambien es 0 y NO 1: asi esta el NIT de la casa
    # (900935453-0), y con el 1 la consulta al registro se hacia con un
    # numero que no existe.
    if resto >= 10:
        return "0"

    return str(resto)


#: The DIAN check digit weights, applied from the right.
DIAN_DV_WEIGHTS = (3, 7, 13, 17, 19, 23, 29, 37, 41)


def nit_variants(digits: str) -> list[str]:
    """Every exact form the registry may store the same id in.

    The registry stores the tax id WITH its check digit for most rows and
    without it for others, and the check digit of a civil id (a natural
    person's id) is NOT the DIAN one, so it cannot be computed.

    So the id is asked for exactly as it comes, plus its 9-digit base, plus
    the base with every possible check digit. They are asked for ONE BY ONE
    (see :func:`nit_clauses`): an ``in`` list with several values does not
    always keep the index (measured: 0,2 s for a single equality, 8 s for
    the same pair in an ``in``), and a single equality is 0,2 s.
    """
    formas = [digits]

    if len(digits) > 9:
        formas.append(digits[:9])
    else:
        base = digits[:9]
        formas.extend(base + d for d in "0123456789")

    return list(dict.fromkeys(formas))


def nit_clauses(nit: str) -> list[str]:
    """The exact (indexed) clauses for the tax id, most likely first."""
    digits = re.sub(r"\D", "", nit or "")

    if len(digits) < 9:
        raise ValueError(f"the tax id {nit!r} is too short")

    return [f"nit = '{forma}'" for forma in nit_variants(digits)]


def nit_clause(nit: str) -> str:
    """SoQL clause matching the tax id — the INDEXED form.

    The registry publishes the id with its check digit, so the clause asks
    for the exact form of the same number first (see :func:`nit_clauses`
    for the whole list).

    It has to stay literal: ``replace(nit,'','') LIKE '900326789%'`` looks
    more forgiving, but the ``replace`` kills the index and turns an
    exact match into a scan of 9.4 million rows — measured at 0,2 s
    indexed versus 13-15 s (and much worse) with the replace. For a lookup
    the user is waiting on, that difference is the whole answer.
    """
    return nit_clauses(nit)[0]


def nit_clause_fallback(nit: str) -> str:
    """The forgiving form, for the ids the registry stored with separators.

    Only used when the indexed exact match finds nothing: it is a scan.
    """
    digits = re.sub(r"\D", "", nit or "")

    if len(digits) < 9:
        raise ValueError(f"the tax id {nit!r} is too short")

    return f"replace(nit,'','') LIKE '{digits[:9]}%'"


#: The registry publishes up to FOUR economic activities per company, in
#: this order: primary, secondary, third and fourth. Only the primary one is
#: the "main" activity, but ALL of them count when the risk class is
#: resolved (see :func:`empresas_colombia.decreto_768.lookup_many`).
CIIU_FIELDS = (
    ("cod_ciiu_act_econ_pri", "ciiu_codigo"),
    ("cod_ciiu_act_econ_sec", "ciiu_secundario"),
    ("ciiu3", "ciiu_tercero"),
    ("ciiu4", "ciiu_cuarto"),
)


def _clean_ciiu(value: Any) -> str:
    """A CIIU code, or empty when the registry left it unset ('0')."""
    code = str(value or "").strip()

    if code in ("", "0") or not code.isdigit() or len(code) != 4:
        return ""

    return code


def _to_record(row: dict[str, Any]) -> dict[str, Any]:
    """Map a registry row to the CRM candidate shape."""
    nit = str(row.get("nit") or "").strip()
    digito = str(row.get("digito_verificacion") or "").strip()

    record: dict[str, Any] = {
        "razon_social": str(row.get("razon_social") or "").strip(),
        # The CRM stores the tax id without the check digit (9 digits).
        "nit": nit,
        "nit_digito_verificacion": f"{nit}{digito}" if nit else "",
        "camara_comercio": str(row.get("camara_comercio") or "").strip(),
        "matricula": str(row.get("matricula") or "").strip(),
        "estado_matricula": str(row.get("estado_matricula") or "").strip(),
        "tipo_sociedad": str(row.get("tipo_sociedad") or "").strip(),
        "organizacion_juridica": str(row.get("organizacion_juridica") or "").strip(),
        "sigla": str(row.get("sigla") or "").strip(),
        "representante_legal": str(row.get("representante_legal") or "").strip(),
        "representante_legal_id": str(
            row.get("num_identificacion_representante_legal") or ""
        ).strip(),
        "fuente": "rues",
    }

    for field, key in CIIU_FIELDS:
        record[key] = _clean_ciiu(row.get(field))

    # Every activity the company has registered, in registry order. The
    # primary one always comes first.
    record["ciius"] = [
        code
        for code in (record[key] for _field, key in CIIU_FIELDS)
        if code
    ]

    return record


async def _query(
    client: httpx.AsyncClient,
    where: str,
    limit: int,
    base_url: str,
    timeout_s: float | None = None,
) -> tuple[list[dict[str, Any]], bool]:
    """Run one SoQL query.

    Returns the rows and whether the attempt FAILED (transport error or a
    5xx). A failed attempt is worth repeating: the registry sometimes hangs
    for more than a minute on a query that answers in a second.

    ``timeout_s`` caps THIS attempt: the caller gives the search a total
    budget and a hanging query must not eat all of it.
    """
    try:
        response = await client.get(
            base_url,
            params={"$where": where, "$limit": str(max(1, int(limit))), "$order": "razon_social"},
            timeout=timeout_s,
        )
    except httpx.HTTPError:
        return [], True

    if response.status_code >= 500:
        return [], True

    if response.status_code >= 400:
        return [], False

    try:
        payload = response.json()
    except ValueError:
        return [], False

    if not isinstance(payload, list):
        return [], False

    return [row for row in payload if isinstance(row, dict)], False


async def _query_with_retry(
    client: httpx.AsyncClient,
    where: str,
    limit: int,
    base_url: str,
    timeout_s: float | None = None,
    deadline_at: float | None = None,
    max_attempts: int = MAX_ATTEMPTS,
) -> list[dict[str, Any]]:
    """Run a query, repeating it once when the attempt failed.

    ``deadline_at`` (absolute ``time.monotonic()``) caps the WHOLE thing:
    the retry checks it too, so a hanging query cannot be paid for twice.
    """
    for attempt in range(max_attempts):
        intento_timeout = timeout_s

        if deadline_at is not None:
            restante = deadline_at - time.monotonic()

            if restante <= MIN_REMAINING_S:
                return []

            intento_timeout = min(timeout_s, restante) if timeout_s else restante

        rows, failed = await _query(client, where, limit, base_url, intento_timeout)

        if not failed or attempt == MAX_ATTEMPTS - 1:
            return rows

        await asyncio.sleep(RETRY_BACKOFF_S)

    return []


async def search(
    nombre: str = "",
    nit: str = "",
    *,
    limit: int = DEFAULT_LIMIT,
    base_url: str = DEFAULT_BASE_URL,
    timeout_s: float = DEFAULT_TIMEOUT_S,
    deadline_s: float = SEARCH_DEADLINE_S,
    client: Optional[httpx.AsyncClient] = None,
    only_active: bool = True,
) -> list[dict[str, Any]]:
    """Search the national registry by company name and/or tax id.

    The lookup tries the FAST (indexed) queries first and only falls back to the
    slow space-insensitive scan:

    1. the tax id, when given (indexed, ~0.4s);
    2. the name prefixes, longest first (indexed, ~0.4s) — the best match is
       picked locally by name similarity;
    3. the space-insensitive full name (~10s), as the last resort.

    A failed attempt (transport error or 5xx) is repeated once: the
    registry occasionally hangs for more than a minute on a query that
    usually answers in a second.

    The search has a TOTAL budget (``deadline_s``): it gives up and returns
    what it has instead of hanging, because the caller sits behind a 60 s
    gateway and a timeout there is indistinguishable from "not found".

    Args:
        nombre: Company name (spaces and dots are ignored when matching).
        nit: Tax id (matched by its first nine digits).
        limit: Maximum records to return.
        deadline_s: Total seconds the whole search may take.
        only_active: Keep only ``ACTIVA`` registrations.

    Returns:
        A list of CRM-shaped records; empty on any failure.
    """
    if not nombre and not nit:
        return []

    owns_client = client is None
    started = time.monotonic()

    if owns_client:
        # Cap the attempt so the retry still fits in the caller's budget.
        client = httpx.AsyncClient(timeout=min(timeout_s, ATTEMPT_TIMEOUT_S))

    try:
        state = f" AND estado_matricula='{ACTIVE_STATE}'" if only_active else ""
        deadline_at = started + deadline_s

        # 1. The tax id — indexed and exact. It shares the budget: the
        #    registry hangs on this query too, and a retry of a hanging
        #    attempt is 40 s more.
        #
        #    The ACTIVE filter does NOT apply here: the tax id identifies
        #    the company, and its state is part of the ANSWER, not a
        #    filter. A cancelled company still has to be enriched — the
        #    CRM needs to know it is gone instead of losing effort on it.
        if nit:
            # The exact forms of the same id, one by one: each is an
            # INDEXED equality (0,2 s) and the first one that hits wins.
            # The registry publishes the id WITH its check digit, so the
            # form that comes first is usually the one it stores.
            for clause in nit_clauses(nit):
                restante = deadline_at - time.monotonic()

                if restante <= MIN_REMAINING_S:
                    break

                rows = await _query_with_retry(
                    client,
                    clause,
                    limit,
                    base_url,
                    timeout_s=min(ATTEMPT_TIMEOUT_S, restante),
                    deadline_at=deadline_at,
                )

                if rows:
                    break

            if not rows:
                # The forgiving form, for the ids the registry stored with
                # separators. It is a SCAN of 9.4 million rows, so it gets a
                # slice of the budget and NOT all of it: the name search
                # that comes next needs the rest, and a miss that burns
                # 35 s here makes the whole queue 35 s slower per company.
                restante = deadline_at - time.monotonic()
                presupuesto = min(restante, NIT_SCAN_TIMEOUT_S)

                if presupuesto > MIN_REMAINING_S:
                    rows = await _query_with_retry(
                        client,
                        nit_clause_fallback(nit),
                        limit,
                        base_url,
                        timeout_s=presupuesto,
                        deadline_at=deadline_at,
                        # The scan is already a long shot: repeating it
                        # doubles the cost of every id that is not in the
                        # registry, and it is the answer that has to wait.
                        max_attempts=1,
                    )

            if rows:
                return [_to_record(row) for row in rows]

        if not nombre:
            return []

        # 2. The name prefixes — indexed; the best match wins locally.
        #    Each prefix gets a slice of the budget: a query that hangs
        #    must not eat the whole search (the registry sometimes hangs
        #    for a minute on a query that answers in a second, and the
        #    caller is behind a 60 s gateway).
        for prefix in prefixes(nombre):
            restante = deadline_at - time.monotonic()

            if restante <= MIN_REMAINING_S:
                break

            rows = await _query_with_retry(
                client,
                prefix_clause(prefix) + state,
                PREFIX_LIMIT,
                base_url,
                timeout_s=PREFIX_TIMEOUT_S,
                deadline_at=deadline_at,
            )

            if not rows:
                continue

            records = [
                record
                for record in (_to_record(row) for row in rows)
                if similarity(nombre, record["razon_social"]) >= MATCH_THRESHOLD
            ]
            records.sort(key=lambda record: similarity(nombre, record["razon_social"]), reverse=True)

            if records:
                return records[:limit]

            # The prefix was too coarse: no candidate looks like the
            # company, so the precise scan answers.

        # 3. The slow, space-insensitive scan. It is the last resort and it
        # is not repeated: the prefixes were already given their retry.
        # It pulls SCAN_LIMIT rows, not `limit`: the set is small, but the
        # exact match was falling outside the page when the cut was tight.
        restante = deadline_at - time.monotonic()

        if restante <= MIN_REMAINING_S:
            return []

        rows, _failed = await _query(
            client,
            name_clause(nombre) + state,
            SCAN_LIMIT,
            base_url,
            timeout_s=min(SCAN_TIMEOUT_S, restante),
        )

        records = [
            record
            for record in (_to_record(row) for row in rows)
            if similarity(nombre, record["razon_social"]) >= MATCH_THRESHOLD
        ]

        return records[:limit]
    finally:
        if owns_client:
            await client.aclose()


__all__ = [
    "search",
    "normalize",
    "name_clause",
    "prefix_clause",
    "prefixes",
    "similarity",
    "nit_clause",
    "DEFAULT_BASE_URL",
    "DEFAULT_LIMIT",
    "DEFAULT_TIMEOUT_S",
    "ACTIVE_STATE",
    "SEARCH_DEADLINE_S",
    "PREFIX_TIMEOUT_S",
    "SCAN_TIMEOUT_S",
    "MIN_REMAINING_S",
]
