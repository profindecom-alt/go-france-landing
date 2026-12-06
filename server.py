"""Local dev server for the GO International landing page.

Serves the static files and accepts POST /lead.php (same contract as the
production lead.php). Leads go to leads/leads.csv, one row per lead_id:
step 1 creates the row, later steps update it.

    python server.py            -> http://localhost:4321
"""
import csv
import json
import re
import sys
import threading
import uuid
from datetime import datetime
from http.server import SimpleHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path

ROOT = Path(__file__).resolve().parent
LEADS_DIR = ROOT / "leads"
LEADS_FILE = LEADS_DIR / "leads.csv"
PORT = int(sys.argv[1]) if len(sys.argv) > 1 else 4321
LOCK = threading.Lock()

FIELDS = ["date", "maj", "etape", "prenom", "nom", "telephone", "email", "niveau", "type_etudes",
          "ville", "budget", "destination", "form", "utm_source", "utm_medium", "utm_campaign", "utm_term",
          "utm_content", "gclid", "fbclid", "referrer", "page", "ip", "lead_id"]
REQUIRED = ["prenom", "telephone"]  # "nom" can be empty: the form asks for one full name
PHONE_RE = re.compile(r"^(?:(?:\+212|00212|0)[5-7]\d{8}|(?:\+|00)[1-9]\d{7,14})$")
EMAIL_RE = re.compile(r"^[^\s@]+@[^\s@]+\.[^\s@]{2,}$")
ID_RE = re.compile(r"^[A-Za-z0-9-]{8,64}$")


def clean(value, limit=200):
    value = re.sub(r"[\r\n\t]+", " ", str(value or "")).strip()[:limit]
    # Prevent CSV/Excel formula injection
    return "'" + value if value[:1] in ("=", "+", "-", "@") else value


def upsert(row):
    """Insert the lead, or update the existing row with the same lead_id."""
    LEADS_DIR.mkdir(exist_ok=True)
    rows = []
    if LEADS_FILE.exists():
        with LEADS_FILE.open(newline="", encoding="utf-8-sig") as fh:
            rows = list(csv.DictReader(fh, delimiter=";"))
    for old in rows:
        if old.get("lead_id") == row["lead_id"]:
            first_date = old.get("date")
            for k, v in row.items():
                if v or k not in old:
                    old[k] = v
            old["date"] = first_date or row["date"]
            break
    else:
        rows.append(row)
    tmp = LEADS_FILE.with_suffix(".tmp")
    with tmp.open("w", newline="", encoding="utf-8-sig") as fh:
        w = csv.DictWriter(fh, fieldnames=FIELDS, delimiter=";", extrasaction="ignore")
        w.writeheader()
        for r in rows:
            w.writerow({k: r.get(k, "") for k in FIELDS})
    tmp.replace(LEADS_FILE)


class Handler(SimpleHTTPRequestHandler):
    def __init__(self, *a, **kw):
        super().__init__(*a, directory=str(ROOT), **kw)

    def _json(self, code, payload):
        body = json.dumps(payload).encode()
        self.send_response(code)
        self.send_header("Content-Type", "application/json; charset=utf-8")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def do_GET(self):
        # Never expose leads, backups or server code over HTTP
        p = self.path.split("?")[0].lower()
        if p.startswith(("/leads", "/backups", "/_archive", "/docker")) or p.endswith((".py", ".php", ".yml", ".sh")) or "/." in p:
            self.send_error(404)
            return
        super().do_GET()

    def do_POST(self):
        if self.path.split("?")[0] != "/lead.php":
            self._json(404, {"ok": False, "error": "not_found"})
            return
        try:
            length = min(int(self.headers.get("Content-Length", 0)), 10_000)
            data = json.loads(self.rfile.read(length) or b"{}")
            if not isinstance(data, dict):
                raise ValueError
        except (ValueError, json.JSONDecodeError):
            self._json(400, {"ok": False, "error": "bad_request"})
            return

        if data.get("website"):  # honeypot
            self._json(200, {"ok": True})
            return
        missing = [f for f in REQUIRED if not str(data.get(f, "")).strip()]
        phone = re.sub(r"[\s.\-()]", "", str(data.get("telephone", "")))
        email = str(data.get("email", "")).strip()
        bad = missing or ([] if PHONE_RE.match(phone) else ["telephone"]) or \
            ([] if not email or EMAIL_RE.match(email) else ["email"])
        if bad:
            self._json(422, {"ok": False, "error": "invalid", "fields": bad})
            return

        now = datetime.now().strftime("%Y-%m-%d %H:%M:%S")
        row = {f: clean(data.get(f), 300 if f in ("page", "referrer") else 200) for f in FIELDS}
        row["telephone"] = phone
        lead_id = str(data.get("lead_id", ""))
        row["lead_id"] = lead_id if ID_RE.match(lead_id) else str(uuid.uuid4())
        row["date"] = now
        row["maj"] = now
        row["ip"] = self.client_address[0]

        with LOCK:
            upsert(row)
        print(f"[lead {row['etape'] or '?'}] {row['prenom']} {row['nom']} - {row['telephone']} - {row['niveau']}", flush=True)
        self._json(200, {"ok": True, "lead_id": row["lead_id"]})


if __name__ == "__main__":
    print(f"GO International LP -> http://localhost:{PORT}  (leads: {LEADS_FILE})", flush=True)
    ThreadingHTTPServer(("127.0.0.1", PORT), Handler).serve_forever()
