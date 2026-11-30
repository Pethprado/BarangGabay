"""Exercise real HTTP workflows against the isolated final-submission demo.

Run once on a freshly seeded demo at http://127.0.0.1:8088. This creates clearly
marked synthetic feedback and a free document request. It never pays fees,
contacts external providers, or uses credentials from the working installation.
"""
from __future__ import annotations

import html
import http.cookiejar
import json
import os
import re
import urllib.error
import urllib.parse
import urllib.request
from datetime import datetime, timezone, timedelta
from pathlib import Path

BASE = os.environ.get("BG_DEMO_URL", "http://127.0.0.1:8088").rstrip("/")
if urllib.parse.urlparse(BASE).hostname not in {"localhost", "127.0.0.1"}:
    raise SystemExit("Workflow checks only support the isolated local demo.")
ROOT = Path(__file__).resolve().parents[2]
RESULTS = []


class Client:
    def __init__(self):
        self.opener = urllib.request.build_opener(
            urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar())
        )

    def request(self, route, data=None, want_json=False):
        headers = {"Accept": "application/json" if want_json else "text/html"}
        encoded = urllib.parse.urlencode(data).encode() if data is not None else None
        request = urllib.request.Request(BASE + route, data=encoded, headers=headers)
        try:
            response = self.opener.open(request, timeout=35)
        except urllib.error.HTTPError as error:
            response = error
        body = response.read().decode("utf-8", errors="replace")
        return response.status, body, response.url

    def token(self, route):
        status, body, _ = self.request(route)
        assert status == 200, f"Cannot obtain form at {route}: HTTP {status}"
        match = re.search(r'name="csrf_token"\s+value="([^"]+)"', body)
        if not match:
            match = re.search(r'name="csrf-token"\s+content="([^"]+)"', body)
        if not match:
            match = re.search(r"csrfToken:\s*'([^']+)'", body)
        assert match, f"No CSRF token on {route}"
        return html.unescape(match.group(1))

    def login(self, email, entry):
        route = "/login" if entry == "resident" else "/login?as=staff"
        status, body, url = self.request(route, {
            "csrf_token": self.token(route), "email": email,
            "password": "DemoOnly@2026",
        })
        assert status == 200 and "/login" not in url, "Demo sign-in failed"


def check(name, function):
    try:
        details = function()
        RESULTS.append({"check": name, "status": "passed", "details": details})
        print("PASS: " + name)
    except Exception as error:
        RESULTS.append({"check": name, "status": "failed", "details": str(error)})
        print("FAIL: " + name + ": " + str(error))


resident, admin = Client(), Client()
state = {}


def authenticate():
    resident.login("resident@example.invalid", "resident")
    status, body, _ = resident.request("/profile")
    assert status == 200 and "resident@example.invalid" in body and "Demo Resident" in body
    admin.login("admin@example.invalid", "staff")
    status, body, _ = admin.request("/admin/account")
    assert status == 200 and "admin@example.invalid" in body
    return "Both synthetic accounts signed in through their actual role-specific entry forms."


def denied_role():
    status, _, _ = resident.request("/admin")
    assert status == 403, f"Expected 403, got {status}"
    return "A resident received HTTP 403 for the administrative dashboard."


def csrf():
    status, _, _ = resident.request("/bookmarks/toggle", {
        "csrf_token": "invalid-demo-csrf", "content_type": "announcement", "content_id": 1,
    }, True)
    assert status == 403, f"Expected 403, got {status}"
    return "Invalid CSRF token was rejected with HTTP 403."


def bookmark():
    data = {"csrf_token": resident.token("/announcements"), "content_type": "announcement", "content_id": 1}
    status, body, _ = resident.request("/bookmarks/toggle", data, True)
    first = json.loads(body)
    assert status == 200 and first.get("success") is True
    status, body, _ = resident.request("/bookmarks/toggle", data, True)
    second = json.loads(body)
    assert status == 200 and second.get("success") is True and second["saved"] != first["saved"]
    return "Bookmark toggled successfully twice, restoring its original saved state."


def feedback():
    _, before, _ = resident.request("/feedback")
    previous = set(re.findall(r'id="thread-(\d+)"', before))
    message = "DEMO WORKFLOW CHECK: Please confirm that this synthetic feedback reaches the staff inbox."
    status, after, _ = resident.request("/feedback", {
        "csrf_token": resident.token("/feedback"), "message": message,
    })
    added = set(re.findall(r'id="thread-(\d+)"', after)) - previous
    assert status == 200 and len(added) == 1 and message in after
    thread = added.pop()
    status, body, _ = admin.request(f"/admin/feedback/{thread}/messages", want_json=True)
    assert status == 200 and message in body
    reply = "DEMO STAFF REPLY: The synthetic feedback was received and reviewed for the final-project workflow check."
    status, _, _ = admin.request(f"/admin/feedback/{thread}/reply", {
        "csrf_token": admin.token("/admin/feedback"), "reply": reply,
    })
    assert status == 200
    status, body, _ = resident.request("/feedback")
    assert status == 200 and reply in body
    return "Resident created a thread; administrator read it and replied; resident saw the reply."


def document():
    data = {
        "csrf_token": resident.token("/documents"), "document_type": "indigency",
        "purpose": "Other", "purpose_other": "DEMO WORKFLOW CHECK - academic demonstration only",
        "notes": "Synthetic request. Do not issue a real certificate or collect payment.", "is_ajax": "1",
    }
    status, body, _ = resident.request("/documents", data, True)
    created = json.loads(body)
    assert status == 200 and created.get("success") is True, f"Request failed: HTTP {status}, {body[:250]}"
    assert created.get("is_free") is True and created.get("request_id")
    state["request_id"] = created["request_id"]
    status, body, _ = resident.request("/documents/history")
    assert status == 200 and created["reference"] in body
    status, body, _ = admin.request("/admin/documents")
    assert status == 200 and created["reference"] in body
    status, body, _ = resident.request("/documents", data, True)
    duplicate = json.loads(body)
    assert status == 400 and duplicate.get("success") is False
    return "A free indigency request appeared in resident history and the admin queue; a duplicate open request was rejected. No payment was made."


def logout():
    status, _, _ = resident.request("/logout")
    assert status == 200
    status, _, url = resident.request("/profile")
    assert status == 200 and "/login" in url
    admin.request("/logout")
    return "Logout ended the resident session; the protected profile redirected to sign-in."


check("Resident and administrator sign-in", authenticate)
# Avoid all mutations if the installed account identity could not be established.
if RESULTS[0]["status"] == "passed":
    for name, action in [
        ("Resident role restriction", denied_role),
        ("CSRF rejection", csrf),
        ("Bookmark persistence and reversal", bookmark),
        ("Resident-to-staff feedback conversation", feedback),
        ("Free document request and duplicate protection", document),
        ("Logout and protected-route redirect", logout),
    ]:
        check(name, action)

report = {
    "checked_at": datetime.now(timezone(timedelta(hours=8))).isoformat(),
    "environment": f"Isolated local demo at {BASE}; synthetic example.invalid accounts only",
    "method": "Actual HTTP requests with session cookies and application-issued CSRF tokens",
    "checks": RESULTS,
    "limits": ["No external AI, mail, SMS, payment, or production service was tested.", "The script creates synthetic feedback and one free pending document request; run it on a freshly seeded demo."],
}
destination = ROOT / "docs/final-submission/WORKFLOW_CHECKS.json"
destination.write_text(json.dumps(report, indent=2) + "\n", encoding="utf-8")
raise SystemExit(0 if all(item["status"] == "passed" for item in RESULTS) else 1)
