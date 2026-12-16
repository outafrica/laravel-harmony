#!/usr/bin/env python3
"""Checks exactly what the app passes on to its modules. It runs the app alone and answers in the modules' place.

test.py can't see this: its visitor and the servers all have the address 127.0.0.1.
"""
import gzip, http.server, os, pathlib, signal, socket, subprocess, sys, threading, time

MAIN = os.environ.get("MAIN", "php")
MODULES = {lang: module for lang, module in {"rust": ("/payments", 8701), "go": ("/blog", 8702), "php": ("/shop", 8703)}.items() if lang != MAIN}
ZIPPED = gzip.compress(b"hello")
received, failed = [], []


def check(name, ok, detail=""):
    print(("ok    " if ok else "FAIL  ") + name + (f"  [{detail}]" if not ok else ""))
    if not ok:
        failed.append(name)


class Module(http.server.BaseHTTPRequestHandler):
    protocol_version = "HTTP/1.1"

    def answer(self):
        if self.headers.get("Transfer-Encoding"):
            body = b""
            while size := int(self.rfile.readline(), 16):
                body += self.rfile.read(size); self.rfile.readline()
            self.rfile.readline()
        else:
            body = self.rfile.read(int(self.headers.get("Content-Length") or 0))
        received.append((self.command, self.path, [(k.lower(), v) for k, v in self.headers.items()], body))
        if "stream" in self.path:
            self.send_response(200); self.send_header("Transfer-Encoding", "chunked"); self.send_header("Content-Type", "text/event-stream"); self.end_headers()
            for part in (b"first", b"second"):
                self.wfile.write(b"%x\r\n%s\r\n" % (len(part), part)); self.wfile.flush(); time.sleep(1.5)
            self.wfile.write(b"0\r\n\r\n")
            return
        self.send_response(302)
        for name, value in [("Location", "http://elsewhere.test/a"), ("Set-Cookie", "a=1; Path=/"), ("Set-Cookie", "b=2; Path=/"), ("Content-Encoding", "gzip"),
                            ("Connection", "X-Private"), ("X-Private", "1"), ("X-Own", "kept"), ("Content-Length", str(len(ZIPPED)))]:
            self.send_header(name, value)
        self.end_headers(); self.wfile.write(ZIPPED)

    do_GET = do_POST = do_PUT = do_DELETE = do_PATCH = answer

    def log_message(self, *_):
        pass


def send(*lines, body=b"", until=None):
    received.clear()
    with socket.create_connection(("127.0.0.1", 8700), 10) as s:
        s.sendall("\r\n".join([*lines, "", ""]).encode("latin-1") + body)
        answer = b""
        try:
            while part := s.recv(65536):
                answer += part
                if until and until in answer:
                    break
        except TimeoutError:
            pass
    return answer


for _, port in MODULES.values():
    threading.Thread(target=http.server.ThreadingHTTPServer(("127.0.0.1", port), Module).serve_forever, daemon=True).start()
app = subprocess.Popen([pathlib.Path(__file__).parent / "serve.sh", "alone"], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
try:
    for _ in range(240):
        try:
            socket.create_connection(("127.0.0.1", 8700), 1).close(); break
        except OSError:
            time.sleep(0.5)

    print(f"== what the {MAIN} app passes on")
    HOST = "Host: 127.0.0.1:8700"
    OWN = {"x-forwarded-for": "127.0.0.1", "x-forwarded-host": "127.0.0.1:8700", "x-forwarded-proto": "http", "x-forwarded-port": "8700", "host": "127.0.0.1:8700"}
    for lang, (path, _) in MODULES.items():
        for trick in ("close", "close, X-Forwarded-For, X-Forwarded-Host, X-Forwarded-Proto, X-Forwarded-Port, Host", "X-Forwarded-For"):
            close = [] if "close" in trick else ["Connection: close"]
            send(f"GET {path} HTTP/1.1", HOST, f"Connection: {trick}", *close, "X-Forwarded-For: 6.6.6.6", "X-Forwarded-Host: evil.test", "X-Forwarded-Proto: https", "X-Forwarded-Port: 1",
                 "X-Forwarded-Prefix: /evil", "Forwarded: for=6.6.6.6;host=evil.test", "X-Module-User: 1", "X_Forwarded_For: 6.6.6.6", "Cookie: harmony_session=a%2Bb+c=; other=1")
            headers = received[0][2] if received else []
            got = {name: [v for k, v in headers if k == name] for name in OWN}
            check(f"to {lang}: the app sets the address headers itself, with Connection: {trick[:30]}", got == {k: [v] for k, v in OWN.items()}, str(got))
            bad = [h for h in headers if "evil" in h[1] or "6.6.6.6" in h[1] and "_" not in h[0] or h[0].startswith("x-module") or h[0] in ("forwarded", "x-forwarded-prefix")]
            check(f"to {lang}: none of the visitor's copies get through, with Connection: {trick[:30]}", len(received) == 1 and not bad, str(bad))
            check(f"to {lang}: cookies are passed on as they came, with Connection: {trick[:30]}", [v for k, v in headers if k == "cookie"] == ["harmony_session=a%2Bb+c=; other=1"])

        url = f"{path}/a%2Fb%20c?" + ("x=1" if MAIN == "php" else "x=%zz") + ";y=1&z&q=%26"  # PHP corrects the invalid %zz.
        answer = send(f"GET {url} HTTP/1.1", HOST, "Connection: close")
        check(f"to {lang}: the address is passed on as it came", [r[1] for r in received] == [url], str([r[1] for r in received]))
        head, _, body = answer.partition(b"\r\n\r\n"); lines = head.decode("latin-1").lower().split("\r\n")
        check(f"from {lang}: a redirect goes to the visitor and is not followed", " 302" in lines[0] and "location: http://elsewhere.test/a" in lines, head.decode("latin-1"))
        check(f"from {lang}: both cookies arrive, and no others", [l for l in lines if l.startswith("set-cookie")] == ["set-cookie: a=1; path=/", "set-cookie: b=2; path=/"], str(lines))
        check(f"from {lang}: a compressed page stays compressed", ZIPPED in body and "content-encoding: gzip" in lines, str(body))
        check(f"from {lang}: its own headers arrive, but not those of the inner connection", "x-own: kept" in lines and (MAIN == "php" or "x-private: 1" not in lines), str(lines))

        for url in [f"/api{path}/x", *(["/oauth/token", "/sanctum/csrf-cookie"] if lang == "php" else [])]:
            send(f"GET {url} HTTP/1.1", HOST, "Connection: close", "Authorization: Bearer 1|a+b/c=")
            check(f"to {lang}: {url} is passed on with its token", [(r[1], [v for k, v in r[2] if k == "authorization"]) for r in received] == [(url, ["Bearer 1|a+b/c="])], str(received))
        for url in (f"/api{path}s", "/api", "/api//x", f"/other{path}"):
            send(f"GET {url} HTTP/1.1", HOST, "Connection: close")
            check(f"to {lang}: {url} is not", not received, str([r[:2] for r in received]))

        content = bytes(range(256)) * 4000
        send(f"POST {path}/x HTTP/1.1", HOST, "Connection: close", "Content-Type: application/octet-stream", f"Content-Length: {len(content)}", body=content)
        check(f"to {lang}: a body arrives byte for byte", [(r[0], r[3] == content) for r in received] == [("POST", True)], str([(r[0], len(r[3])) for r in received]))
        form = b"_method=DELETE&name=++spaces++&empty="
        send(f"POST {path}/x HTTP/1.1", HOST, "Connection: close", "Content-Type: application/x-www-form-urlencoded", f"Content-Length: {len(form)}", body=form)
        check(f"to {lang}: a form arrives as it was sent", [r[3] for r in received] == [form], str([r[3] for r in received]))

        send(f"POST {path}/x HTTP/1.1", HOST, "Content-Length: 5", "Transfer-Encoding: chunked", "Connection: close", body=f"0\r\n\r\nGET {path}/hidden HTTP/1.1\r\nHost: x\r\n\r\n".encode())
        check(f"to {lang}: a request hidden inside another isn't passed on", not any("hidden" in r[1] for r in received), str([r[:2] for r in received]))

        start = time.time(); send(f"GET {path}/stream HTTP/1.1", HOST, "Connection: close", until=b"first")
        check(f"from {lang}: a page sent in parts arrives in parts", time.time() - start < 1.4, f"{time.time() - start:.1f}s")
finally:
    app.send_signal(signal.SIGTERM); app.wait()

print(f"\n{len(failed)} failed" if failed else "\nall passed")
sys.exit(bool(failed))
