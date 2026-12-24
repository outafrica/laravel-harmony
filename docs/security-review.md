# Security review brief

Laravel Harmony is looking for someone outside the project, with security experience, to review it. This page gives a reviewer the scope: what to break, where to start, what is already tested and how to report. Volunteers are welcome, and are credited by name unless they'd rather not be.

## The ask

Review Laravel Harmony 0.1.5, which lets Laravel apps in PHP, Rust and Go share one login. The question to answer: can anyone log in as someone else, or stay logged in after they should be logged out, in any of the three languages?

The package is marked "not for production" until this review is done. It is the last open gate in [security testing](security-testing.md#before-production-use): every other gate is met, but all the tests so far were written by the author, and they miss what the author did not think of.

The code under review is about 3,500 lines across the three languages. A review of only part of it, such as one language or the token checks, is still a great help.

## How it works

Each language has its own package, and the three never talk to each other. They share only the session store, the users table, `APP_KEY` and the browser's cookies, and they agree on how a session is stored, how a login is signed, and how "remember me" cookies and API tokens are read. The apps must sit on one domain, so the browser sends them all the same cookie.

| | PHP | Rust | Go |
| --- | --- | --- | --- |
| Session drivers | `DatabaseSessionHandler`, `RedisSessionHandler` | `lib.rs`, `redis.rs` | `store.go`, `redis.go` |
| Shared layout and conversion | `SessionHandler` | `layout.rs`, `codec.rs` | `layout.go`, `codec.go` |
| Login and its signature | `HarmonyGuard` | `user.rs` | `user.go` |
| "Remember me" | `Recaller`, `HarmonyGuard` | `remember.rs` | `remember.go` |
| Who may log in | `AllowedUsers`, `AllowedTokens` | `user.rs` | `user.go` |
| Sanctum and Passport tokens | Sanctum and Passport, `CheckPassportCookie` | `tokens.rs`, `clock.rs` | `tokens.go`, `clock.go` |

A request is logged in like this, in every language:

1. The app decrypts the session cookie with `APP_KEY`, or an older key in `APP_PREVIOUS_KEYS`.
2. The harmony driver reads the session (plain JSON, encrypted with `APP_KEY` when `SESSION_ENCRYPT` is on) and converts it to the framework's own shape. A value of the wrong type is dropped; an ID that isn't exactly a valid users-table ID makes the visitor a guest.
3. If the session holds a login, the guard looks the user up, checks they are still allowed in (an optional database view of allowed users), and compares the stored fingerprint with HMAC-SHA256 of the user's current password hash, keyed with `APP_KEY`. A mismatch logs the visitor out.
4. With no login, a "remember me" cookie can log the user in again. It holds the user's ID, remember token, fingerprint and an expiry date, and all must match.
5. On the way out the session is converted back and saved. A session that was logged out meanwhile is not brought back.

PHP's Sanctum and Passport issue API tokens; Rust and Go only check them against the same tables. Sanctum: the token's number finds a row, and the SHA-256 of its secret must match. Passport: an RS256 JWT checked against `PASSPORT_PUBLIC_KEY`, whose ID must name a token that isn't revoked or expired, from a client that isn't revoked. Full detail: [architecture](architecture.md).

## The claim to break

The package claims: a request in any of the three languages is logged in as a user only if that user really logged in, or used a valid "remember me" cookie or API token, and is still allowed in. Nobody else can create, change or keep such a login. The full argument is in the [assurance case](assurance-case.md).

Its five security requirements:

1. **No forged logins** without a secret only the apps hold.
2. **Logins end when they should:** logout, password change, expiry, and when the user is deleted or banned.
3. **The same answer everywhere:** PHP, Rust and Go agree on who is logged in and who may log in.
4. **Untrusted input can't harm the app:** a hostile session, cookie or token never runs code, crashes a page or logs anyone in.
5. **Secrets stay secret:** session contents can't be read without `APP_KEY` when encryption is on.

| Attacker | What they control | In scope |
| --- | --- | --- |
| Anonymous visitor | Every cookie, header, form field, body and token they send | Yes |
| Holder of an old copy | A cookie or token copied before logout, a password change or a ban | Yes |
| Logged-in user | Their own valid session and tokens, aiming to become another user, such as an admin with the same ID | Yes |
| Writer of stored sessions only | Rows in `harmony_sessions` or Redis keys, without `APP_KEY` | Yes: a login also needs a signature made with `APP_KEY` |
| Holder of `APP_KEY`, or free writer to the users table | Everything | No: true of Laravel itself |

Trusted: the apps' code and environment (`APP_KEY`, `PASSPORT_PUBLIC_KEY`), the database or Redis and its operator, and Laravel PHP, Rust and Go with their encryption. Sessions written by an older or misconfigured app are read as untrusted.

## What to review

Review tag [v0.1.5](https://github.com/outafrica/laravel-harmony/releases/tag/v0.1.5), released 17 December 2026, or the latest release if it is newer. The release is signed, and [SECURITY.md](../SECURITY.md#verifying-a-release) says how to check it.

Start with these, in this order:

| Priority | Files | Lines | What to look for |
| --- | --- | --- | --- |
| 1 | [src/HarmonyGuard.php](../src/HarmonyGuard.php) | 236 | The PHP login: fingerprint check, "remember me", allowed users, logout and password changes |
| 2 | [rust/src/tokens.rs](../rust/src/tokens.rs), [go/tokens.go](../go/tokens.go) | 471, 280 | Sanctum and Passport checks: parsing, hash and signature checks, revocation, abilities and scopes |
| 3 | [go/layout.go](../go/layout.go), [rust/src/layout.rs](../rust/src/layout.rs), [rust/src/codec.rs](../rust/src/codec.rs), [go/codec.go](../go/codec.go) | 162, 54, 35, 55 | The session converters: type checks, ID formats, what reaches the framework |
| 4 | [rust/src/user.rs](../rust/src/user.rs), [go/user.go](../go/user.go) | 276, 193 | Fingerprints and the user lookup, including deleted and banned users |
| 5 | [rust/src/remember.rs](../rust/src/remember.rs), [go/remember.go](../go/remember.go), [src/Recaller.php](../src/Recaller.php) | 95, 84, 47 | "Remember me" cookies, including the expiry date the package adds |
| 6 | [src/SessionHandler.php](../src/SessionHandler.php), [src/CheckPassportCookie.php](../src/CheckPassportCookie.php), [src/AllowedUsers.php](../src/AllowedUsers.php), [src/UserIds.php](../src/UserIds.php) | 130, 70, 106, 24 | PHP's session conversion, Passport's own cookie, the allowed-users view, ID formats |
| 7 | [rust/src/clock.rs](../rust/src/clock.rs), [go/clock.go](../go/clock.go) | 82, 88 | Sanctum expiry in PHP's timezone, and MySQL's own timezone |

The [architecture](architecture.md), the [assurance case](assurance-case.md) and [security testing](security-testing.md) are each under 120 lines, and worth reading first.

## Questions to answer

The first three matter most. The rest are where a mistake would most likely hide.

1. **Forged logins:** can any session, "remember me" cookie or API token that wasn't issued by a real login log in as a user, in any language?
2. **Disagreement:** do PHP, Rust and Go ever disagree on who is logged in, or who may log in? For example over ID formats (numbers, UUIDs, ULIDs), deleted or banned users, or the view of allowed users.
3. **Logins that outlive their end:** can a login survive logout, a password change, expiry, deletion or a ban on any path, including two requests racing on one session?
4. **Passport in Rust and Go:** algorithm confusion, key size, header fields such as `kid` or `jku`, which claims are checked, and the lookup of the token's ID.
5. **Sanctum in Rust and Go:** parsing of the token's number and secret, constant-time comparison, and expiry across PHP's and MySQL's timezones.
6. **The converters:** any input that crashes a page, logs someone in, confuses a number with a string ID, or reaches PHP as an object.
7. **Key rotation:** anything that `APP_PREVIOUS_KEYS` lets in that it shouldn't.
8. **Misconfiguration:** a setting that silently weakens the login without the PHP startup checks or `php artisan harmony:check` noticing.

A finding outside this list is just as welcome.

## Already tested, and known limits

47 kinds of attack and failure are already tested in all three languages, with each language as the app visitors reach, on SQLite, MySQL, PostgreSQL and Redis: session fixation, copied cookies after logout, edited user IDs, forged "remember me" cookies, Passport tokens with `alg` set to `none` or signed with the public key as a shared secret, malformed Sanctum tokens, and more. The full list is in [what is tested](security-testing.md#what-is-tested). A finding there is still welcome if you show that the test is wrong, or misses a case.

Random input runs for an hour per language before every release, and found no failures in tens of millions of damaged sessions and cookies. A review on 16 December 2026, by the author's own tools, found three problems, fixed in 0.1.1 and listed under [found in review](security-testing.md#found-in-review).

The [known limits](security-testing.md#known-limits) are documented, so they aren't findings: lost updates when two requests save one session at once, the app's own PHP login rules not applying in Rust and Go, a password changed with a query builder ending the current session, ID formats other than numbers, UUIDs and ULIDs, the order of Go's "remember me" middleware, and users without a password staying logged in until they log out.

## Out of scope

- **Anyone holding `APP_KEY`, or able to write freely to the users table.** They can log in as anyone in Laravel itself.
- **Laravel PHP, Rust and Go themselves.** Report their bugs to Laravel, unless Laravel Harmony uses them wrongly.
- **Denial of service by volume.** A single request that crashes an app is in scope.
- **The test apps in `e2e/`.** Their users and passwords are public by design; how the package behaves in them is in scope.
- **Single sign-on across domains,** which the package doesn't offer.
- **Request forwarding between apps,** including the companion secret and the `X-Forwarded-*` headers. It is part of the separate [laravel-harmony-modules](https://github.com/outafrica/laravel-harmony-modules) package, which has its own security policy.

## Running it

You need PHP 8.4, Composer, Go 1.27, Rust 1.99 or later and Python 3. The cross-language tests also need MySQL, PostgreSQL and Redis installed, and ports 8700 to 8703 free.

The unit tests, from a clone of the repository:

```bash
composer update && composer test
(cd go && go test ./...)
(cd rust && cargo test --features redis,laravel-rust/database-sqlite)
```

The cross-language tests run three small apps, one per language, that log in with one language and continue in the others, then try to break in. The script starts its own empty database servers and removes them afterwards. The full set takes about ten minutes for each app:

```bash
./e2e/databases.sh
MAIN=rust ./e2e/databases.sh
MAIN=go ./e2e/databases.sh
```

Name one store to run less, for example `./e2e/databases.sh mysql-uuid-encrypted`. The [e2e README](../e2e/README.md) has the rest. The attack scripts are [test.py](../e2e/test.py) and [keys.py](../e2e/keys.py), a good place to add a failing test for a finding.

## Reporting, and what we'd like back

Report each finding privately, as soon as you find it: on the repository's **Security** tab, choose **Report a vulnerability**. Please don't open a public issue for a finding. [SECURITY.md](../SECURITY.md) says what happens next: the maintainer confirms within 7 days, aims to have a fix within 30, prepared in a private advisory that you are invited to check, and credits you in the advisory and the release notes unless you'd rather not be. Keep findings private until the fix is released.

For each finding:

- the languages and versions it affects, and how serious you judge it;
- the steps to reproduce it, ideally as a failing test in the unit tests or the e2e scripts;
- a suggested fix, if you have one.

At the end, please send a short summary the same private way: what you checked, what you found sound, and how long you spent. With your permission, it will be cited in [security testing](security-testing.md) and the [assurance case](assurance-case.md), and the review gate marked met.
