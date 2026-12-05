"""Mock Socrata for the end-to-end fixture.

Serves the SODA endpoint shape the Socrata client expects
(``GET /resource/jdru-qe2j.json?$where=...&$limit=...``) with a couple of
records, so the e2e run does not depend on datos.gov.co.

The records use the REAL field names of the dataset:

    razon_social, identificacion (the tax id), ciiu_1 ("S9609 ** description"),
    personal (employees), mun_comercial (city), email_comercial.

Run it standalone::

    python mcp_server/mock_socrata.py --port 8099
"""

from __future__ import annotations

import argparse
import json
import re
from http.server import BaseHTTPRequestHandler, HTTPServer
from urllib.parse import parse_qs, urlparse


RECORDS = [
    {
        "matricula": "1037604",
        "organizacion": "4",
        "razon_social": "FRISBY S.A. BIC",
        "identificacion": "8914085845",
        "mun_comercial": "PEREIRA",
        "email_comercial": "epinzon@frisby.com.co",
        "ciiu_1": "I5612 ** Expendio por autoservicio de comidas preparadas",
        "personal": "4950",
    },
    {
        "matricula": "9290004",
        "organizacion": "4",
        "razon_social": "AUDIFARMA S.A.",
        "identificacion": "8160011827",
        "mun_comercial": "PEREIRA",
        "email_comercial": "contabilidad@audifarma.com.co",
        "ciiu_1": "G4645 ** Comercio al por mayor de productos farmaceuticos",
        "personal": "3599",
    },
]


class Handler(BaseHTTPRequestHandler):
    """Serves the SODA JSON list, filtered by the ``$where`` clause."""

    def do_GET(self) -> None:  # noqa: N802 — BaseHTTPRequestHandler API
        parsed = urlparse(self.path)
        params = parse_qs(parsed.query)
        where = params.get("$where", [""])[0]
        limit = int(params.get("$limit", ["5"])[0])

        records = list(RECORDS)

        match = re.search(r"LIKE\s+'%([^%]+)%'", where, re.IGNORECASE)

        if match:
            needle = match.group(1).upper()
            records = [r for r in records if needle in str(r["razon_social"]).upper()]

        body = json.dumps(records[:limit]).encode("utf-8")

        self.send_response(200)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def log_message(self, format: str, *args) -> None:  # noqa: A002
        """Quieter logs (the fixture runs next to the MCP server)."""


def main() -> None:
    parser = argparse.ArgumentParser(description="Mock Socrata for the e2e fixture.")
    parser.add_argument("--port", type=int, default=8099)
    args = parser.parse_args()

    server = HTTPServer(("0.0.0.0", args.port), Handler)
    print(f"mock socrata listening on :{args.port}", flush=True)
    server.serve_forever()


if __name__ == "__main__":
    main()
