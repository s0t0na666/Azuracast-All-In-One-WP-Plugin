"""Exercise the actual rendered WordPress admin HTTP forms, cookie and nonce."""
from html.parser import HTMLParser
from urllib.request import build_opener, HTTPCookieProcessor, HTTPRedirectHandler, Request
from urllib.error import HTTPError
from urllib.parse import urlencode, urljoin
from http.cookiejar import CookieJar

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
