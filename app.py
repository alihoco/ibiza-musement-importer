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
        request("/cities?limit=1", {**headers, "Authorization": "Bearer " + token})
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
    print(json.dumps(check()), flush=True)
    ThreadingHTTPServer(("0.0.0.0", int(os.getenv("PORT", "10000"))), Handler).serve_forever()
