from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
import json
import os
from urllib.error import HTTPError, URLError
from urllib.request import Request, build_opener, HTTPRedirectHandler

class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None

opener = build_opener(NoRedirect())
BASE = "https://api.musement.com/api/v3"

def request(path, headers, payload=None):
    body = None if payload is None else json.dumps(payload).encode()
    with opener.open(Request(BASE + path, data=body, headers=headers), timeout=12) as response:
        return json.load(response)

def pages(path, headers, query=""):
    separator = "&" if query else "?"
    for offset in range(0, 1000, 100):
        rows = request(f"{path}{query}{separator}limit=100&offset={offset}", headers)
        if isinstance(rows, dict):
            rows = rows.get("data")
        if not isinstance(rows, list):
            raise ValueError("Expected catalogue list")
        yield from rows
        if len(rows) < 100:
            return
    raise ValueError("Catalogue pagination limit reached")

def audit_ibiza(headers):
    import re
    from urllib.parse import urlsplit, parse_qsl, urlencode
    cities = list(pages("/cities", headers, "?coordinates=38.91,1.43&distance=65"))
    matches = [city for city in cities if re.search(r"ibiza|eivissa|formentera|sant antoni|santa eul", city.get("name", ""), re.I)]
    print(json.dumps({"ibiza_audit": "destinations", "cities": [(c["id"], c["name"]) for c in matches]}), flush=True)
    products = {}
    for city in matches:
        for product in pages(f"/cities/{city['id']}/activities", headers):
            key = product.get("uuid") or product.get("id")
            if key:
                products[key] = product
    pattern = r"boat|charter|yacht|jet.?ski|catamaran|cruise|sailing|ferry|snorkel|speedboat"
    candidates = [(key, p) for key, p in products.items() if re.search(pattern, p.get("title") or p.get("name") or "", re.I)]
    print(json.dumps({"ibiza_audit": "inventory", "unique": len(products), "candidates": len(candidates)}), flush=True)
    for key, product in candidates:
        title = product.get("title") or product.get("name")
        price = product.get("retail_price") or product.get("price")
        url = product.get("url")
        print(json.dumps({"ibiza_audit": "product", "id": key, "title": title, "price": price, "has_url": bool(url)}), flush=True)
    for key, product in candidates:
        if "ferry" in (product.get("title") or "").lower():
            continue
        stage = "detail"
        try:
            detail = request(f"/activities/{key}", headers)
            if isinstance(detail.get("data"), dict):
                detail = detail["data"]
            query = ""
            if "tours-and-activities-with-pickup" in (detail.get("order_box_elements") or []):
                stage = "pickups"
                pickups = request(f"/activities/{key}/pickups", headers)
                if isinstance(pickups, dict):
                    pickups = pickups.get("data", [])
                pickup = next((p["uuid"] for p in pickups if p.get("uuid")), None)
                if not pickup:
                    print(json.dumps({"ibiza_audit": "no_pickups", "id": key}), flush=True)
                    continue
                query = "?" + urlencode({"pickup": pickup})
            stage = "dates"
            dates = request(f"/activities/{key}/dates{query}", headers)
            if isinstance(dates, dict):
                dates = dates.get("data", [])
            print(json.dumps({"ibiza_audit": "sample", "id": key, "url_query_keys": [k for k, _ in parse_qsl(urlsplit(product.get("url") or "").query)], "first_date": dates[0].get("day") if dates and isinstance(dates[0], dict) else None, "detail_fields": sorted(detail), "dates_count": len(dates), "date_fields": sorted(dates[0]) if isinstance(dates, list) and dates and isinstance(dates[0], dict) else []}), flush=True)
        except HTTPError as error:
            print(json.dumps({"ibiza_audit": "sample_error", "id": key, "stage": stage, "http_status": error.code}), flush=True)

def check():
    credentials = {key: os.getenv("MUSEMENT_" + key.upper()) for key in ("client_id", "client_secret")}
    application = os.getenv("MUSEMENT_APPLICATION")
    if not all(credentials.values()) or not application:
        return {"status": "awaiting_configuration"}
    headers = {"X-Musement-Application": application, "X-Musement-Version": "3.5.0", "Content-Type": "application/json"}
    stage = "authentication"
    try:
        token = request("/login", headers, {**credentials, "grant_type": "client_credentials"})["access_token"]
        stage = "catalogue"
        audit_ibiza({**headers, "Authorization": "Bearer " + token, "X-Musement-Currency": "GBP", "Accept-Language": "en-GB"})
        return {"status": "catalogue_access_verified"}
    except HTTPError as error:
        return {"status": "upstream_error", "stage": stage, "http_status": error.code}
    except (URLError, TimeoutError, ValueError, KeyError, TypeError):
        return {"status": "connection_error", "stage": stage}

class Handler(BaseHTTPRequestHandler):
    def do_GET(self):
        status = 200 if self.path == "/health" else 404
        body = json.dumps({"status": "ok" if status == 200 else "not_found"}).encode()
        self.send_response(status)
        self.send_header("Content-Type", "application/json")
        self.end_headers()
        self.wfile.write(body)

if __name__ == "__main__":
    from threading import Thread
    Thread(target=lambda: print(json.dumps(check()), flush=True), daemon=True).start()
    ThreadingHTTPServer(("0.0.0.0", int(os.getenv("PORT", "10000"))), Handler).serve_forever()
