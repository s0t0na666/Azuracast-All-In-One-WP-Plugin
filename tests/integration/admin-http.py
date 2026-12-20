"""Exercise the actual rendered WordPress admin HTTP forms, cookie and nonce."""
from html.parser import HTMLParser
from urllib.request import build_opener, HTTPCookieProcessor, HTTPRedirectHandler, Request
from urllib.error import HTTPError
from urllib.parse import urlencode, urljoin
from http.cookiejar import CookieJar
import json

BASE = "http://127.0.0.1:8877"
ADMIN = BASE + "/wp-admin/admin.php?page=azns-vote-log&view=tracks"

class Forms(HTMLParser):
    def __init__(self):
        super().__init__()
        self.current = None
        self.forms = []
    def handle_starttag(self, tag, attrs):
        a = dict(attrs)
        if tag == "form":
            self.current = {"action": a.get("action", ""), "method": a.get("method", ""), "inputs": {}, "text": ""}
        elif tag == "input" and self.current is not None and a.get("name"):
            self.current["inputs"][a["name"]] = a.get("value", "")
    def handle_data(self, data):
        if self.current is not None:
            self.current["text"] += data
    def handle_endtag(self, tag):
        if tag == "form" and self.current is not None:
            self.forms.append(self.current)
            self.current = None

jar = CookieJar()
opener = build_opener(HTTPCookieProcessor(jar))
def get(url):
    with opener.open(url, timeout=20) as r:
        return r.read().decode(errors="replace")
get(BASE + "/wp-login.php")
login = urlencode({"log":"ciadmin","pwd":"ci-only-password","wp-submit":"Log In","redirect_to":ADMIN,"testcookie":"1"}).encode()
with opener.open(Request(BASE+"/wp-login.php", data=login), timeout=20) as r:
    assert "Vote Log" in r.read().decode(errors="replace"), "Login failed"
def forms_and_page():
    html = get(ADMIN)
    assert "azns-admin-css" in html and "azns-admin-js" in html, "Vote Log assets missing"
    parser = Forms()
    parser.feed(html)
    return [f for f in parser.forms if f["inputs"].get("action") == "azns_reset_votes"], html
likes = get(BASE+"/wp-admin/admin.php?page=azns-likes")
assert "azns-admin-css" in likes and "azns-heart-color" in likes, "Likes screen missing styling/color"
assert "azns-heart-hover-color" not in likes and "azns_likes_settings[hover_color]" not in likes, "Removed hover setting still appears"
settings_parser = Forms()
settings_parser.feed(likes)
settings = next(f for f in settings_parser.forms if f["inputs"].get("option_page")=="azns_likes")
payload = [(k,v) for k,v in settings["inputs"].items() if not k.startswith("azns_likes_settings[")]
payload += [("azns_likes_settings[enabled]","1"),("azns_likes_settings[stations][]","ci_radio"),("azns_likes_settings[stations][]","second"),("azns_likes_settings[color]","#1da5cc"),("azns_likes_settings[verification]","browser"),("azns_likes_settings[position]","top")]
with opener.open(Request(urljoin(BASE+"/wp-admin/",settings["action"]),data=urlencode(payload).encode()),timeout=20) as response:
    page = response.read().decode(errors="replace")
    assert "#1da5cc" in page and "azns-heart-hover-color" not in page, "Single heart color failed to save"


# Exercise actual HTTP response headers, rather than only the PHP callback.
# Both anonymous visitors use the same IP; only the original cookie can toggle.
def anonymous():
    cookies = CookieJar()
    return build_opener(HTTPCookieProcessor(cookies)), cookies

def rest(client, route, params=None, data=None, token=None, expected=200):
    url = BASE + "/?" + urlencode({"rest_route": "/azns/v1/" + route, **(params or {})})
    headers = {"Origin": BASE}
    if token: headers["X-AZNS-Vote-Token"] = token
    if data is not None: headers["Content-Type"] = "application/json"
    req = Request(url, data=json.dumps(data).encode() if data is not None else None, headers=headers)
    try:
        response = client.open(req, timeout=20)
    except HTTPError as e:
        response = e
    with response as r:
        payload = json.loads(r.read())
        assert r.code == expected, (route, r.code, payload)
        cache = ",".join(r.headers.get_all("Cache-Control", [])).lower()
        assert all(directive in cache for directive in ("private", "no-store", "max-age=0")), (route, cache)
        if route.startswith("likes/"):
            vary = ",".join(r.headers.get_all("Vary", [])).lower()
            assert "cookie" in vary, (route, vary)
        assert r.headers.get("Expires"), (route, "Missing Expires")
        return payload

a, a_cookies = anonymous()
b, b_cookies = anonymous()
token_a = rest(a, "likes/session")["token"]
token_b = rest(b, "likes/session")["token"]
assert token_a != token_b and rest(a, "likes/session")["token"] == token_a
assert any(c.name.startswith("azns_voter_") and c.has_nonstandard_attr("HttpOnly") for c in a_cookies)
query = {"station": "ci_radio", "song": "cache_fixture"}
vote = {**query, "liked": True, "track": {"id": "cache_fixture", "artist": "Cache CI", "title": "Cache track", "art": ""}}
assert rest(a, "likes/state", query)["votes"] == 0
assert rest(a, "likes/vote", data=vote, token=token_a)["votes"] == 1
assert rest(a, "likes/state", query)["can_toggle"] is True
state_b = rest(b, "likes/state", query)
assert state_b["votes"] == 1 and state_b["can_toggle"] is False
rest(b, "likes/vote", data={**vote, "liked": False}, token=token_a, expected=403)
assert rest(a, "likes/vote", data={**vote, "liked": False}, token=token_a)["votes"] == 0
assert rest(b, "likes/state", query)["liked"] is False
rest(a, "likes/state", {"station": "unknown", "song": "cache_fixture"}, expected=400)
rest(a, "station/unknown/nowplaying", expected=404)
rest(a, "likes/charts", {"station": "all", "period": "all"})
for client in (a, b):
    with client.open(BASE + "/?pagename=azns-cache-fixture", timeout=20) as r:
        page = r.read().decode(errors="replace")
        assert "Voting cache fixture" in page, "Public fixture page missing"
        assert "azns-like-button" in page, "Public heart not rendered"
        assert "window.AZNS" in page, "Public player script configuration missing"
        assert token_a not in page and token_b not in page, "Voting token leaked into cacheable HTML"
        assert not any(c.value in page for jar in (a_cookies,b_cookies) for c in jar if c.name.startswith("azns_voter_")), "Voter ID leaked into HTML"
print("REST cache headers, separate anonymous sessions and token-free public HTML passed.")

def choose(scope, title=None):
    forms, page = forms_and_page()
    return next(f for f in forms if f["inputs"].get("reset_scope")==scope and (title is None or title in f["text"]))

def submit(form, target=None, invalid=None):
    assert form["method"].lower()=="post" and "admin-post.php" in form["action"]
    data = dict(form["inputs"], reset_confirm="RESET")
    if target is not None: data["reset_target"] = target
    if invalid=="nonce": data["_wpnonce"]="invalid"
    if invalid=="confirm": data["reset_confirm"]=""
    request = Request(urljoin(BASE, form["action"]), data=urlencode(data).encode())
    try:
        with opener.open(request, timeout=20) as r:
            page = r.read().decode(errors="replace")
            assert invalid is None and "Reset complete." in page, "Reset was not confirmed via HTTP"
    except HTTPError as e:
        assert e.code == (403 if invalid=="nonce" else 400 if invalid=="confirm" else 200), f"Unexpected HTTP error {e.code}"
        if invalid is None: raise

parser=Forms()
parser.feed(get(ADMIN))
export=next(f for f in parser.forms if f["inputs"].get("action")=="azns_export_votes")
url=urljoin(BASE,export["action"])
with opener.open(Request(url,data=urlencode(export["inputs"]).encode()),timeout=20) as r:
    csv=r.read().decode("utf-8-sig")
    assert r.headers["Content-Type"].startswith("text/csv") and "HTTP Track A" in csv
    assert "ip_hash" not in csv and "IP fingerprint" not in csv and "voter_hash" not in csv
bad=dict(export["inputs"],_wpnonce="invalid")
try:
    opener.open(Request(url,data=urlencode(bad).encode()),timeout=20)
    raise AssertionError("Invalid export nonce accepted")
except HTTPError as e:
    assert e.code==403
analytics=get(BASE+"/wp-admin/admin.php?page=azns-analytics&period=all")
assert "Votes over time" in analytics and "HTTP Track A" in analytics
track = choose("track","HTTP Track A")
submit(track,invalid="nonce")
submit(track,invalid="confirm")
assert "HTTP Track A" in forms_and_page()[1]
submit(track)
page = forms_and_page()[1]
assert "HTTP Track A" not in page and all(t in page for t in ["HTTP Track B","HTTP Track C","HTTP Track D"]), "Track scope failed"
submit(choose("station"),"ci_radio")
page = forms_and_page()[1]
assert "HTTP Track B" not in page and all(t in page for t in ["HTTP Track C","HTTP Track D"]), "Station scope failed"
submit(choose("all"))
assert "No votes found." in forms_and_page()[1], "All reset failed"
print("Actual logged-in admin HTTP POST forms, nonce rejection and all three reset scopes passed.")
