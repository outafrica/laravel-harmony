#!/usr/bin/env python3
"""Checks that logins survive a new APP_KEY. databases.sh runs each step against servers with different keys."""
import json, pathlib, sys

step, notes = sys.argv[1], pathlib.Path(sys.argv[2])
source = (pathlib.Path(__file__).parent / "test.py").read_text().split('print("== each module')[0]
exec(compile(source.replace("__file__", repr(__file__)), "test.py", "exec"))

if step == "before":
    store("clear")
    saved = {}
    for lang in PAGES:
        b = Browser(); b.login(lang, remember="1")
        saved[lang] = [b.cookie(), b.cookie("remember_web")]
    notes.write_text(json.dumps(saved))
else:
    print(f"== after a new APP_KEY, {'keeping' if step == 'kept' else 'without'} the old one in APP_PREVIOUS_KEYS")
    want = "amina@example.test" if step == "kept" else "guest"
    for lang, (session_cookie, remember_cookie) in json.loads(notes.read_text()).items():
        for name, cookie in (("harmony_session", session_cookie), ("remember_web", remember_cookie)):
            for reader in PAGES:
                p = Browser().set(name, cookie).page(reader)
                check(f"{name} made by {lang}, read by {reader}: {want}", p["code"] == 200 and p["user"] == want, f"{p['code']} {p['user']}")

sys.exit(bool(failed))
