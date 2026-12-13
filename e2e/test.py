#!/usr/bin/env python3
"""End-to-end checks through one root address, as a browser sees it. Start serve.sh first."""
import base64, hashlib, http.cookiejar, json, os, pathlib, re, socket, subprocess, sys, threading, time, urllib.error, urllib.parse, urllib.request

ROOT = "http://127.0.0.1:8700"
MAIN = os.environ.get("MAIN", "php")
# The PHP app's own pages stand for PHP in it. The Rust and Go apps hold a PHP module instead.
POST = {"php": "" if MAIN == "php" else "/shop", "rust": "/payments", "go": "/blog"}
PAGES = {lang: path or "/" for lang, path in POST.items()}
failed = []


def check(name, ok, detail=""):
    print(("ok    " if ok else "FAIL  ") + name + (f"  [{detail}]" if not ok else ""))
    if not ok:
        failed.append(name)


class Stay(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *a):
        return None


class Browser:
    def __init__(self):
        self.jar = http.cookiejar.CookieJar()
        self.open = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(self.jar), Stay).open

    def send(self, path, form=None, headers={}, raw=None, method=None):
        data = urllib.parse.urlencode(form).encode() if form is not None else raw
        try:
            r = self.open(urllib.request.Request(ROOT + path, data, {"Accept": "text/html", **headers}, method=method))
        except urllib.error.HTTPError as e:
            r = e
        return r.status if hasattr(r, "status") else r.code, r.read().decode(), r.headers

    def page(self, lang):
        status, body, _ = self.send(PAGES[lang])
        out = {k: (re.search(rf"<p id=.?{k}.?>(.*?)</p>", body) or [0, "?"])[1] for k in ("user", "note", "status", "error")}
        token = re.search(r'name="_token" value="([^"]+)"', body)
        return {**out, "code": status, "token": token and token[1], "body": body}

    def post(self, lang, action, **form):
        form["_token"] = self.page(lang)["token"]
        return self.send(f"{POST[lang]}/{action}", form)

    def login(self, lang, name="amina", **form):
        return self.post(lang, "login", email=f"{name}@example.test", password=f"password-{name}", **form)

    def cookie(self, name="harmony_session"):
        return next((c.value for c in self.jar if c.name == name), None)

    def set(self, name, value):
        self.jar.set_cookie(http.cookiejar.Cookie(0, name, value, None, False, "127.0.0.1", False, False, "/", True, False, None, False, None, None, {}))
        return self

    def users(self):
        return {l: self.page(l)["user"] for l in PAGES}


helper = subprocess.Popen(["php", pathlib.Path(__file__).parent / "store.php"], stdin=subprocess.PIPE, stdout=subprocess.PIPE, text=True)


def store(action, value=None):
    helper.stdin.write(json.dumps([action, value]) + "\n"); helper.stdin.flush()
    return json.loads(helper.stdout.readline())


def session():
    s = store("sessions")[0]
    return s["id"], s["payload"]


def stored(sid):
    return any(s["id"] == sid for s in store("sessions"))


def everyone(who):
    return {l: who for l in PAGES}


def fresh():
    store("clear")
    return Browser()


database, driver, user_ids, encrypted, connection, version = store("info")
print(f"== {MAIN} app, {database} {version}, {driver}, {user_ids} IDs{', encrypted' if encrypted else ''}{f', connection {connection}' if connection else ''}")
amina, brian = (u["id"] for u in store("users"))

print("== each module renders its own pages on the root address")
b = fresh()
for lang, text in {"php": "Rendered by PHP", "rust": "Rendered by Rust", "go": "Rendered by Go"}.items():
    p = b.page(lang)
    check(f"{PAGES[lang]} is rendered by {lang}", p["code"] == 200 and text in p["body"], str(p))
check("all three share one session", len(store("sessions")) == 1, str(store("sessions")))

if MAIN != "php":
    for lang in PAGES:
        b = fresh(); b.login(lang); _, body, _ = b.send("/")
        check(f"the {MAIN} app's own page sees a login in {lang}", f"Main app in {MAIN.title()}" in body and "amina@example.test" in body, body)
        b.post(lang, "logout"); _, body, _ = b.send("/")
        check(f"the {MAIN} app's own page sees a logout in {lang}", "<p id=user>guest</p>" in body, body)

print("== a login in any language counts in all of them")
for lang in PAGES:
    b = fresh()
    status, _, headers = b.login(lang)
    check(f"login in {lang} is seen everywhere", status in (302, 303) and b.users() == everyone("amina@example.test"), f"{status} {b.users()}")
    check(f"login in {lang} redirects on the root address", not urllib.parse.urlparse(headers["Location"]).port or "8700" in headers["Location"], headers["Location"])
    for out in PAGES:
        b = fresh(); b.login(lang); b.post(out, "logout")
        check(f"login in {lang}, logout in {out}", b.users() == everyone("guest"), str(b.users()))

print("== session values and flash messages cross languages")
for a in PAGES:
    for c in PAGES:
        b = fresh(); b.post(a, "note")
        first, second = b.page(c), b.page(c)
        check(f"{a} writes, {c} reads", (first["note"], first["status"], second["status"], second["note"]) ==
              (f"written by {a}", f"flashed by {a}", "", f"written by {a}"), f"{first['note']}|{first['status']}|{second['status']}")

print("== a failed login shows its message on any page, and breaks none")
for a in PAGES:
    for c in PAGES:
        b = fresh(); b.post(a, "login", email="amina@example.test", password="wrong-password")
        p = b.page(c)
        check(f"failed login in {a}, message shown in {c}", p["code"] == 200 and "do not match our records" in p["error"], f"{p['code']} {p['error']}")

print("== attacks")
for lang in PAGES:
    b = fresh(); b.page(lang); before = b.cookie(); old = session()[0]; b.login(lang)
    check(f"{lang}: login replaces the session ID", session()[0] != old and not stored(old))

    b = fresh(); b.login(lang); sid, payload = session(); stolen = b.cookie()
    b.post(lang, "logout")
    t = Browser(); hdr = {"Cookie": f"harmony_session={stolen}"}
    seen = [re.search(r"<p id=.?user.?>(.*?)</p>", t.send(PAGES[l], headers=hdr)[1])[1] for l in PAGES]
    check(f"{lang}: a cookie copied before logout is useless after it", seen == ["guest"] * 3, str(seen))

    s, _, _ = b.send(f"{POST[lang]}/note", {"x": "1"})
    check(f"{lang}: a form without the CSRF token is refused", s in (403, 419), str(s))

    b = fresh(); b.page("php")
    s, _, _ = b.send(f"{POST[lang]}/login", {"email": "amina@example.test", "password": "wrong-password", "_token": b.page(lang)["token"]})
    check(f"{lang}: a wrong password logs nobody in", b.users() == everyone("guest"), str(b.users()))


def tamper(change):
    b = fresh(); b.login("php"); sid, payload = session(); data = json.loads(payload)
    change(data)
    store("payload", json.dumps(data))
    return b


def each(name, change):
    for lang in PAGES:
        b = tamper(change)
        p = b.page(lang)
        check(f"{lang}: {name}", p["user"] == "guest" and p["code"] == 200, f"{p['code']} {p['user']}")


web = lambda d: d["_auth"]["web"]
each("another user's ID with my signature is refused", lambda d: web(d).update(id=brian))
each("an ID without a signature is refused", lambda d: web(d).pop("fingerprint"))
each("an empty signature is refused", lambda d: web(d).update(fingerprint=""))
each("a signature of the wrong type is refused", lambda d: web(d).update(fingerprint=True))
for bad in ("1abc", "01", " 1", "1 ", "+1", "1.0", "1e0", "0x1", "-1", "0", "", "1\0", "\u0661", "9" * 30, "1' or '1'='1",
            "7", "0190A3F2-7C1E-7ABC-8DEF-0123456789AB", "{0190a3f2-7c1e-7abc-8def-0123456789ab}", "0190a3f2-7c1e-7abc-8def-0123456789ab",
            "01j1hz5k8v6m3n9p2q4r7s0t1w", amina + "\n", " " + amina):
    each(f"the ID {bad!r} is refused", lambda d: web(d).update(id=bad))
each("a list as the ID is refused", lambda d: web(d).update(id=[amina]))
each("text in place of the login is refused", lambda d: d["_auth"].update(web=amina))
each("a PHP-style login key is ignored", lambda d: (d.pop("_auth"), d.update({"login_web_" + hashlib.sha1(b"Illuminate\\Auth\\SessionGuard").hexdigest(): amina})))

for lang in PAGES:
    for bad in ("not json", "[]", "null", "5", 'O:8:"stdClass":0:{}', '{"_auth":' + "[" * 5000):
        b = fresh(); b.login("php"); store("payload", bad)
        p = b.page(lang)
        check(f"{lang}: a damaged session ({bad[:12]!r}) is a guest, not a crash", p["code"] == 200 and p["user"] == "guest", f"{p['code']} {p['user']}")

    # Found by the random-input tests.
    for name, change in {"a list inside the flash list": {"_flash": {"old": [{"a": ["b"]}], "new": []}}, "no validation errors": {"errors": None},
                         "lists inside a validation message": {"errors": {"default": {"format": ":message", "messages": {"email": [["Bad."], "Bad."]}}}},
                         "another user under the key _auth.web": {"_auth.web": {"id": brian, "fingerprint": store("fingerprint", "brian@example.test")}}}.items():
        b = fresh(); b.login("php"); data = json.loads(store("sessions")[0]["payload"]); data.update(change); store("payload", json.dumps(data)); p = b.page(lang)
        check(f"{lang}: a session with {name} keeps its user and works", p["code"] == 200 and p["user"] == "amina@example.test", f"{p['code']} {p['user']}")

    b = fresh(); b.login("php"); store("expire"); time.sleep(0.01)
    check(f"{lang}: an expired session is refused", b.page(lang)["user"] == "guest")

    b = fresh(); b.login("php"); saved, other_password = store("passwords")
    store("password", other_password)
    user = b.page(lang)["user"]; store("password", saved)
    check(f"{lang}: changing the password ends old sessions", user == "guest", user)

    b = fresh(); b.page("php")
    s, body, _ = Browser().send(PAGES[lang], headers={"Cookie": "harmony_session=" + "a" * 40})
    check(f"{lang}: an unencrypted cookie is ignored", s == 200 and not stored("a" * 40), str(s))

    _, body, h = Browser().send(PAGES[lang])
    c = [v for v in h.get_all("Set-Cookie") or [] if v.startswith("harmony_session=")]
    check(f"{lang}: the session cookie is HttpOnly and SameSite", len(c) == 1 and "httponly" in c[0].lower() and "samesite=lax" in c[0].lower(), str(c))

for a in PAGES:
    for c in PAGES:
        b = fresh(); b.login("php"); sid = session()[0]
        other = Browser(); hdr = {"Cookie": f"harmony_session={b.cookie()}"}
        t = threading.Thread(target=lambda: other.send((POST[a] or "") + "/slow", headers=hdr)); t.start(); time.sleep(0.3)
        b.post(c, "logout"); t.join()
        check(f"a slow {a} request can't bring back a session that {c} logged out", not stored(sid))

for lang in PAGES:
    b = fresh(); b.page(lang); token = b.page(lang)["token"]
    spoof = {"X-Forwarded-For": "6.6.6.6", "X-Forwarded-Host": "evil.test", "Forwarded": "for=6.6.6.6;host=evil.test", "X-Module-User": "1"}
    _, _, h = b.send(f"{POST[lang]}/note", {"_token": token}, spoof)
    ip = [s.get("ip_address", "127.0.0.1") for s in store("sessions")]
    check(f"{lang}: a client can't fake its address or the site's host", "evil" not in h["Location"] and ip == ["127.0.0.1"], f"{h['Location']} {ip}")

    for bad in ('{"errors":5}', '{"errors":{"default":5}}', '{"errors":{"default":{"messages":[1]}}}', '{"_flash":5,"_previous":[],"_token":{"a":1}}', '{"_auth":5}'):
        b = fresh(); b.login("php"); store("payload", bad)
        p = b.page(lang)
        check(f"{lang}: wrong types in {bad} don't crash the page", p["code"] == 200 and p["user"] == "guest", str(p["code"]))

print("== requests reach a module unchanged")


def multipart(fields, file_name, content):
    line = "b0undary"
    parts = [f'--{line}\r\nContent-Disposition: form-data; name="{k}"\r\n\r\n{v}\r\n'.encode() for k, v in fields.items()]
    parts.append(f'--{line}\r\nContent-Disposition: form-data; name="file"; filename="{file_name}"\r\nContent-Type: application/octet-stream\r\n\r\n'.encode() + content + b"\r\n")
    return b"".join(parts) + f"--{line}--\r\n".encode(), f"multipart/form-data; boundary={line}"


for lang in PAGES:
    b = fresh(); token = b.page(lang)["token"]
    s, body, _ = b.send(f"{POST[lang]}/name", {"_token": token, "_method": "PUT", "name": "Amina & Søn = 100%"})
    check(f"{lang}: a form can send PUT, and its text arrives intact", (s, body) == (200, "PUT Amina & Søn = 100%"), f"{s} {body[:200]}")
    s, body, _ = b.send(f"{POST[lang]}/name?name=%2Fa%252Fb&x=1&x=2", {"_token": token, "_method": "PUT", "name": "b"})
    check(f"{lang}: a form with a query string arrives", s == 200 and body.startswith("PUT "), f"{s} {body[:200]}")
    for size in (0, 1_500_000):
        content = os.urandom(size)
        data, kind = multipart({"_token": token, "name": "Søn"}, "photo é.bin", content)
        s, body, _ = b.send(f"{POST[lang]}/upload", headers={"Content-Type": kind}, raw=data)
        want = f"Søn photo é.bin {hashlib.sha256(content).hexdigest()}"
        check(f"{lang}: an upload of {size:,} bytes arrives intact", (s, body) == (200, want), f"{s} {body[:200]}")
    s, body, h = b.send(PAGES[lang])
    repeated = sorted({k for k in h.keys() if k.lower() != "set-cookie" and len(h.get_all(k)) > 1})
    check(f"{lang}: no response header is sent twice", not repeated, str([(k, h.get_all(k)) for k in repeated]))
    s, body, h = b.send(PAGES[lang], method="HEAD")
    check(f"{lang}: HEAD answers without a body", s == 200 and body == "", f"{s} {body[:80]}")
    s, body, _ = b.send(f"{POST[lang]}/missing")
    check(f"{lang}: an unknown page is a 404", s == 404, str(s))



def raw_request(*lines, body=b""):
    """Sends exactly these lines, which urllib would correct, and returns the status and headers."""
    with socket.create_connection(("127.0.0.1", 8700), 10) as s:
        s.sendall("\r\n".join([*lines, "Connection: close" if not any(l.startswith("Connection") for l in lines) else "X-Nothing: 1", "", ""]).encode() + body)
        s.settimeout(10); answer = b""
        while b"\r\n\r\n" not in answer:
            part = s.recv(65536)
            if not part:
                break
            answer += part
    head = answer.split(b"\r\n\r\n")[0].decode("latin-1")
    return int(head.split()[1]) if head else 0, head


print("== attacks on the step that passes requests on")
for lang in PAGES:
    # Two lengths for one body is how a second request is hidden inside a first one.
    b = fresh(); s, head = raw_request(f"POST {POST[lang]}/note HTTP/1.1", "Host: 127.0.0.1:8700", "Content-Length: 5", "Transfer-Encoding: chunked", "Content-Type: text/plain",
                                       body=b"0\r\n\r\nGET /hidden HTTP/1.1\r\nHost: x\r\n\r\n")
    check(f"{lang}: a body with two lengths is refused or read as one request", s in (0, 400, 403, 405, 411, 413, 419, 501), str(s))
    b = fresh(); token = b.page(lang)["token"]; form = urllib.parse.urlencode({"_token": token, "name": "chunked"}).encode()
    s, head = raw_request(f"PUT {POST[lang]}/name HTTP/1.1", "Host: 127.0.0.1:8700", f"Cookie: harmony_session={b.cookie()}", "Transfer-Encoding: chunked",
                          "Content-Type: application/x-www-form-urlencoded", body=f"{len(form):x}\r\n".encode() + form + b"\r\n0\r\n\r\n")
    check(f"{lang}: a form sent in pieces arrives", s == 200, str(s))

if encrypted:
    print("== encrypted sessions")
    for lang in PAGES:
        b = fresh(); b.login(lang); raw, plain = store("sessions")[0]["raw"], store("sessions")[0]["payload"]
        check(f"{lang}: the stored session can't be read without the key", "_auth" not in raw and "_auth" in plain, raw[:80])
        b = fresh(); b.login("php"); store("raw", store("sessions")[0]["payload"]); p = b.page(lang)
        check(f"{lang}: a session someone stored without encrypting it is refused", p["code"] == 200 and p["user"] == "guest", f"{p['code']} {p['user']}")
        for name, damage in {"cut short": lambda r: r[:-20], "changed": lambda r: r[:40] + ("A" if r[40] != "A" else "B") + r[41:]}.items():
            b = fresh(); b.login("php"); store("raw", damage(store("sessions")[0]["raw"]))
            p = b.page(lang)
            check(f"{lang}: an encrypted session that was {name} is refused", p["code"] == 200 and p["user"] == "guest", f"{p['code']} {p['user']}")

print("== remember me")
REMEMBER = "remember_web"


def only_remembered(cookie):
    """A browser that was closed since the login, so the session cookie is gone."""
    store("clear")
    return Browser().set(REMEMBER, cookie)


for a in PAGES:
    b = fresh(); status, _, h = b.login(a, remember="1"); remembered = b.cookie(REMEMBER)
    flags = [v.lower() for v in h.get_all("Set-Cookie") or [] if v.startswith(REMEMBER + "=")]
    check(f"{a}: the remember cookie is HttpOnly, SameSite and encrypted", len(flags) == 1 and "httponly" in flags[0] and "samesite=lax" in flags[0] and "token" not in flags[0], str(flags))
    b = fresh(); b.login(a)
    check(f"{a}: no remember cookie unless asked", b.cookie(REMEMBER) is None)
    for c in PAGES:
        b = only_remembered(remembered); p = b.page(c)
        check(f"remembered by {a}, logged in by {c}", p["user"] == "amina@example.test" and b.users() == everyone("amina@example.test"), f"{p['code']} {p['user']} {b.users()}")
        b.post(c, "logout")
        check(f"remembered by {a}, logout in {c} removes the cookie", not b.cookie(REMEMBER) and b.users() == everyone("guest"), f"{b.cookie(REMEMBER)} {b.users()}")
        seen = [only_remembered(remembered).page(l)["user"] for l in PAGES]
        check(f"remembered by {a}, a copy of the cookie is useless after logout in {c}", seen == ["guest"] * 3, str(seen))
        b = fresh(); b.login(a, remember="1"); remembered = b.cookie(REMEMBER)

    saved, other_password = store("passwords"); store("password", other_password)
    seen = [only_remembered(remembered).page(l)["user"] for l in PAGES]; store("password", saved)
    check(f"remembered by {a}, changing the password ends it", seen == ["guest"] * 3, str(seen))

b = fresh(); b.login("php", remember="1"); token = store("users")[0]["token"]; stolen_session = b.cookie()
good = {"id": amina, "token": token, "fingerprint": store("fingerprint", "amina@example.test"), "expires": int(time.time()) + 1000}
brians = store("fingerprint", "brian@example.test")
check("the forged cookies below would work if they were valid", only_remembered(store("cookie", [REMEMBER, json.dumps(good)])).users() == everyone("amina@example.test"))
for name, value in {
    "another user's ID": {**good, "id": brian}, "another user's ID and signature": {**good, "id": brian, "fingerprint": brians},
    "an empty token for a user without one": {**good, "id": brian, "fingerprint": brians, "token": ""},
    "no token for a user without one": {**good, "id": brian, "fingerprint": brians, "token": None},
    "a wrong token": {**good, "token": "x" * 60}, "a wrong signature": {**good, "fingerprint": "0" * 64},
    "no signature": {k: v for k, v in good.items() if k != "fingerprint"}, "an ID that can't exist": {**good, "id": "1abc"},
    "a numeric ID": {**good, "id": 1}, "a list": [1, 2], "text": "x", "nothing": None,
}.items():
    for lang in PAGES:
        p = only_remembered(store("cookie", [REMEMBER, json.dumps(value)])).page(lang)
        check(f"{lang}: a remember cookie with {name} is refused", p["code"] == 200 and p["user"] == "guest", f"{p['code']} {p['user']}")
# Laravel Rust and Go 0.3 do not check the expiry. Their next releases do: test all three then.
for name, expiry in {"a past expiry": int(time.time()) - 1, "text as its expiry": "soon", "no date as its expiry": None}.items():
    p = only_remembered(store("cookie", [REMEMBER, json.dumps({**good, "expires": expiry})])).page("php")
    check(f"php: a remember cookie with {name} is refused", p["code"] == 200 and p["user"] == "guest", f"{p['code']} {p['user']}")
for lang in PAGES:
    for name, value in {"without encryption": urllib.parse.quote(json.dumps(good)), "made from a session cookie": stolen_session,
                        "in PHP's own format": store("cookie", [REMEMBER, f"{amina}|{token}|{good['fingerprint']}"]),
                        "holding a PHP object": store("cookie", [REMEMBER, 'O:8:"stdClass":0:{}'])}.items():
        p = only_remembered(value).page(lang)
        check(f"{lang}: a remember cookie {name} is refused", p["code"] == 200 and p["user"] == "guest", f"{p['code']} {p['user']}")

print("== logging out other devices")
here, there = fresh(), Browser(); here.login("php"); there.login("go", remember="1"); old = there.cookie(REMEMBER)
here.post("php", "logout-others", password="password-amina")
check("this device stays logged in", here.users() == everyone("amina@example.test"), str(here.users()))
check("the other device is logged out", there.users() == everyone("guest"), str(there.users()))
check("and its remember cookie is useless", only_remembered(old).users() == everyone("guest"))

if MAIN == "php":
    API = {"Accept": "application/json"}
    SITE = {**API, "Referer": ROOT + "/"}  # What a browser sends from the site's own pages
    bearer = lambda token: {**API, "Authorization": f"Bearer {token}"}
    api = lambda b, name, headers: b.send(f"/api/{name}", headers=headers)[:2]
    AMINA, BRIAN = (200, "amina@example.test"), (200, "brian@example.test")

    print("== Sanctum: a shared login on the PHP app's API")
    check("a guest is refused", api(fresh(), "sanctum", SITE)[0] == 401)
    for lang in PAGES:
        b = fresh(); b.login(lang)
        check(f"login in {lang} works on the API", api(b, "sanctum", SITE) == AMINA, str(api(b, "sanctum", SITE)))
        check(f"login in {lang} still counts everywhere afterwards", b.users() == everyone("amina@example.test"), str(b.users()))
        token = b.page(lang)["token"]
        sent = b.send("/api/sanctum", {}, {**SITE, "X-CSRF-TOKEN": token})[:2]
        check(f"a form token from {lang} is accepted by the API", sent == (200, "posted by amina@example.test"), str(sent))
        sent = b.send("/api/sanctum", {}, SITE)[0]
        check(f"login in {lang}: the API refuses a form without its token", sent == 419, str(sent))
        sent = api(b, "sanctum", {**API, "Referer": "https://other.example/"})[0]
        check(f"login in {lang}: the API ignores the login on a page of another site", sent == 401, str(sent))
        for out in PAGES:
            b = fresh(); b.login(lang); api(b, "sanctum", SITE); old = b.cookie(); b.post(out, "logout")
            check(f"login in {lang}, logout in {out} ends it on the API", api(b, "sanctum", SITE)[0] == 401)
            check(f"login in {lang}, logout in {out}: a copied cookie is useless on the API", api(Browser().set("harmony_session", old), "sanctum", SITE)[0] == 401)
            b.login(out, "brian")
            check(f"login in {lang}, then Brian's in {out}: the API sees Brian", api(b, "sanctum", SITE) == BRIAN, str(api(b, "sanctum", SITE)))
        b = fresh(); b.login("php"); api(b, "sanctum", SITE); b.login(lang, "brian"); seen = api(b, "sanctum", SITE)
        check(f"Brian's login in {lang} over Amina's: the API sees Brian", seen == BRIAN and b.users() == everyone("brian@example.test"), f"{seen} {b.users()}")
        b = fresh(); b.login(lang); api(b, "sanctum", SITE); kept = store("passwords")[0]; store("password", store("passwords")[1])
        seen = api(b, "sanctum", SITE)[0]; store("password", kept)
        check(f"login in {lang}: a changed password ends it on the API", seen == 401, str(seen))
    token = store("token", "amina@example.test")
    check("an API token works on the PHP app's API", api(fresh(), "sanctum", bearer(token)) == AMINA)
    check("a changed API token is refused", api(fresh(), "sanctum", bearer(token[:-1] + ("a" if token[-1] != "a" else "b")))[0] == 401)
    for lang in ("rust", "go"):
        user = re.search(r"<p id=.?user.?>(.*?)</p>", fresh().send(PAGES[lang], headers=bearer(token))[1])[1]
        check(f"a {lang} module treats someone with only an API token as a guest", user == "guest", user)

    print("== Passport: a shared login gives an app access")
    back, verifier = ROOT + "/back", "v" * 64
    client = store("client", back)
    question = {"client_id": client, "redirect_uri": back, "response_type": "code", "state": "s" * 40, "prompt": "consent", "code_challenge_method": "S256",
                "code_challenge": base64.urlsafe_b64encode(hashlib.sha256(verifier.encode()).digest()).rstrip(b"=").decode()}
    ask = "/oauth/authorize?" + urllib.parse.urlencode(question)
    status, _, headers = fresh().send(ask)
    check("a guest is sent to the login page", status == 302 and headers["Location"] == ROOT + "/login", f"{status} {headers['Location']}")
    for lang in PAGES:
        b = fresh(); b.login(lang)
        status, body, _ = b.send(ask)
        check(f"login in {lang} is asked for permission", status == 200 and "auth_token" in body, f"{status} {body[:200]}")
        _, _, headers = b.send("/oauth/authorize", {**json.loads(body), "client_id": client, "state": question["state"]})
        answer = urllib.parse.parse_qs(urllib.parse.urlparse(headers["Location"]).query)
        status, body, _ = Browser().send("/oauth/token", {"grant_type": "authorization_code", "client_id": client, "redirect_uri": back, "code_verifier": verifier, "code": answer.get("code", [""])[0]}, API)
        token = json.loads(body).get("access_token")
        seen = api(Browser(), "passport", bearer(token))
        check(f"login in {lang} gives a token that works", seen == AMINA, f"{status} {seen}")
        check(f"login in {lang} still counts everywhere afterwards", b.users() == everyone("amina@example.test"), str(b.users()))
        for other in ("rust", "go"):
            user = re.search(r"<p id=.?user.?>(.*?)</p>", Browser().send(PAGES[other], headers=bearer(token))[1])[1]
            check(f"login in {lang}: a {other} module treats someone with only its token as a guest", user == "guest", user)

        # On the site's own pages, Passport uses a cookie of its own, tied to the session's form token.
        csrf = lambda b, page: {**API, "X-CSRF-TOKEN": b.page(page)["token"]}
        seen = api(b, "passport", csrf(b, "php"))
        check(f"login in {lang} gives Passport's cookie, which works with the form token", seen == AMINA, str(seen))
        check(f"login in {lang}: Passport's cookie is refused without the form token", api(b, "passport", API)[0] == 401)
        # The old form token stands for a page that was left open.
        open_page = csrf(b, "php"); kept = store("passwords")[0]; store("password", store("passwords")[1])
        seen = api(b, "passport", open_page)[0]; store("password", kept)
        check(f"login in {lang}: a changed password ends Passport's cookie", seen == 401, str(seen))
        b = fresh(); b.login(lang); open_page = csrf(b, "php"); b.login(lang, "brian"); seen = api(b, "passport", open_page)[0]
        check(f"login in {lang}: a page left open can't go on as Amina after Brian's login", seen == 401, str(seen))
        b = fresh(); b.login(lang); open_page = csrf(b, "php"); store("expire"); seen = api(b, "passport", open_page)[0]
        check(f"login in {lang}: Passport's cookie ends with the session", seen == 401, str(seen))
        b = fresh(); b.login(lang); open_page = csrf(b, "php"); alone = Browser().set("laravel_token", b.cookie("laravel_token"))
        check(f"login in {lang}: Passport's cookie is useless without the session", api(alone, "passport", open_page)[0] == 401)
        broken = [api(alone.set(*cookie), "passport", open_page)[0] for cookie in
                  (("harmony_session", "x"), ("harmony_session", store("cookie", ["harmony_session", "../x"])), ("harmony_session", b.cookie()), ("laravel_token", "x"), ("laravel_token", store("cookie", ["laravel_token", "a.b.c"])))]
        check(f"login in {lang}: damaged cookies are refused and crash nothing", broken == [401, 401, 200, 401, 401], str(broken))
        check(f"login in {lang}: and still works with it", api(b, "passport", open_page) == AMINA)
        for out in PAGES:
            b = fresh(); b.login(lang); open_page = csrf(b, "php"); copy = {n: b.cookie(n) for n in ("harmony_session", "laravel_token")}; b.post(out, "logout")
            seen = api(b, "passport", open_page)[0]
            check(f"login in {lang}, logout in {out}: a page left open can't use Passport's cookie", seen == 401, str(seen))
            thief = Browser()
            for name, value in copy.items():
                thief.set(name, value)
            seen = api(thief, "passport", open_page)[0]
            check(f"login in {lang}, logout in {out}: copied cookies are useless", seen == 401, str(seen))
            seen = api(b, "passport", csrf(b, out))[0]
            check(f"login in {lang}, logout in {out}: Passport's cookie no longer works", seen == 401, str(seen))
            b.login(out, "brian"); seen = api(b, "passport", csrf(b, "php"))
            check(f"login in {lang}, then Brian's in {out}: Passport's cookie is Brian's", seen == BRIAN, str(seen))

print("== awkward visitors and busy pages")
for lang in PAGES:
    for name, agent in {"bytes that aren't text": b"Bot \xff\xfe\xc3", "an emoji": "Bot \U0001f600".encode(), "5,000 letters": b"x" * 5000}.items():
        b = fresh(); agent = {"User-Agent": agent.decode("latin-1")}
        codes = [b.send(PAGES[lang], headers=agent)[0] for _ in range(2)]
        check(f"{lang}: a browser name with {name} doesn't crash the page", codes == [200, 200], str(codes))


def at_once(count, work):
    results = [None] * count
    def run(i):
        results[i] = work(i)
    threads = [threading.Thread(target=run, args=(i,)) for i in range(count)]
    [t.start() for t in threads]; [t.join() for t in threads]
    return results


paths = list(PAGES.values())
b = fresh(); b.login("php"); hdr = {"Cookie": f"harmony_session={b.cookie()}"}
codes = at_once(30, lambda i: Browser().send(paths[i % 3], headers=hdr)[0])
check("30 requests at once on one session all work", codes == [200] * 30, str(codes))
check("and the visitor is still logged in", b.users() == everyone("amina@example.test"), str(b.users()))
fresh(); codes = at_once(30, lambda i: Browser().send(paths[i % 3])[0])
check("30 new visitors at once all work", codes == [200] * 30 and len(store("sessions")) == 30, f"{codes} {len(store('sessions'))}")

for lang in PAGES:
    b = fresh(); b.login(lang); s = store("sessions")[0]
    left = s["ttl"] if "ttl" in s else s["last_activity"] + 7200 - time.time()
    check(f"{lang}: a session lasts the two hours it is set to", 7100 < left <= 7201, str(left))

print(f"\n{len(failed)} failed" if failed else "\nall passed")
sys.exit(bool(failed))
