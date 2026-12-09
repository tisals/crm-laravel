"""The search must respect a TOTAL time budget.

The Laravel side sits behind a 60 s gateway (nginx fastcgi). A search
that runs longer is a 504 for the caller, and a 504 is indistinguishable
from "the company does not exist" — the operator cannot tell a timeout
from a miss.

The registry sometimes hangs for more than a minute on a query that
answers in a second, and the client used to retry it with a 40 s
attempt timeout: one hanging prefix alone cost 85 s.
"""
from __future__ import annotations

import asyncio
import time

import httpx
import pytest

from empresas_colombia import rues_dump


class _HangingTransport(httpx.AsyncBaseTransport):
    """Every request hangs until its timeout fires (like the real one)."""

    def __init__(self) -> None:
        self.calls: list[dict] = []

    async def handle_async_request(self, request: httpx.Request) -> httpx.Response:
        timeout = request.extensions.get("timeout") or {}
        read = timeout.get("read")

        self.calls.append({"url": str(request.url), "timeout": timeout})

        await asyncio.sleep(read if isinstance(read, (int, float)) else 30)
        raise httpx.ReadTimeout("simulated hang", request=request)


@pytest.mark.asyncio
async def test_the_search_gives_up_inside_its_budget() -> None:
    transport = _HangingTransport()

    async with httpx.AsyncClient(transport=transport) as client:
        started = time.monotonic()
        rows = await rues_dump.search(
            nombre="INVERSIONES AMTIZ ALDANA",
            client=client,
            deadline_s=12.0,
        )
        elapsed = time.monotonic() - started

    assert rows == []
    # The budget is 12 s: the search must not run past it (plus the slack
    # of the last request being cancelled).
    assert elapsed < 20, f"the search took {elapsed:.1f}s with a 12s budget"


@pytest.mark.asyncio
async def test_the_budget_caps_each_attempt() -> None:
    """A hanging query must not consume the whole budget on its own."""
    transport = _HangingTransport()

    async with httpx.AsyncClient(transport=transport) as client:
        await rues_dump.search(
            nombre="SALUD P&P",
            client=client,
            deadline_s=30.0,
        )

    assert transport.calls, "the search did not query the registry"

    # Every attempt carries a timeout, and it is never the client's
    # default (which is 40 s).
    for call in transport.calls:
        timeout = call["timeout"]
        if timeout is None:
            continue
        for key in ("connect", "read", "write", "pool"):
            if key in timeout and timeout[key] is not None:
                assert timeout[key] <= rues_dump.PREFIX_TIMEOUT_S + 1, (
                    f"an attempt was allowed {timeout[key]}s"
                )


def test_the_deadline_fits_the_gateway() -> None:
    """The budget has to be smaller than the gateway's window."""
    assert rues_dump.SEARCH_DEADLINE_S < 60
    assert rues_dump.PREFIX_TIMEOUT_S < rues_dump.SEARCH_DEADLINE_S
    assert rues_dump.SCAN_TIMEOUT_S < rues_dump.SEARCH_DEADLINE_S


def test_the_two_budgets_fit_the_gateway_together() -> None:
    """The record lookup runs the national search and then the regional one.

    They are sequential there, so their budgets add up — and the sum has
    to stay under the gateway's window (60 s) or the caller gets a 504.
    """
    from empresas_colombia import server

    assert (
        rues_dump.SEARCH_DEADLINE_S + server.REGIONAL_SEARCH_DEADLINE_S < 60
    ), "the sequential budgets do not fit the gateway window"


@pytest.mark.asyncio
async def test_the_tax_id_lookup_also_respects_the_budget() -> None:
    """The NIT branch hangs too.

    It used to retry a hanging attempt with a 40 s timeout and no
    deadline at all: 80 s, over the gateway's 60 s window.
    """
    transport = _HangingTransport()

    async with httpx.AsyncClient(transport=transport) as client:
        started = time.monotonic()
        rows = await rues_dump.search(nit="901406899", client=client, deadline_s=12.0)
        elapsed = time.monotonic() - started

    assert rows == []
    assert elapsed < 20, f"the NIT lookup took {elapsed:.1f}s with a 12s budget"
