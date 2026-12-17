# Assurance case

This page argues why Laravel Harmony meets its security requirements. It covers what the package must guarantee, what it trusts, how the design meets each requirement, and which common weaknesses it counters, with the evidence for each claim. The attacks tested, and the known limits, are in [security testing](security-testing.md). How the parts fit together is in [the architecture](architecture.md).

## Claim

A request in any of the three languages is logged in as a user only if that user really logged in, or used a valid "remember me" cookie or API token, and is still allowed in. Nobody else can create, change or keep such a login.

## Security requirements

1. **No forged logins.** Nobody can make a session, cookie or token that logs in as a user without knowing a secret that only the apps hold.
2. **Logins end when they should:** on logout, on a password change, on expiry, and when the user is deleted or banned.
3. **The same answer everywhere.** PHP, Rust and Go agree on who is logged in, and on who may log in.
4. **Untrusted input can't harm the app.** A damaged or hostile session, cookie or token never runs code, never crashes a page, and never logs anyone in.
5. **Secrets stay secret.** Session contents can't be read without `APP_KEY` when encryption is on, and the package stores no passwords or keys of its own.

## Trust boundaries

| Trusted | Not trusted |
| --- | --- |
| The apps' code and their environment, including `APP_KEY` and `PASSPORT_PUBLIC_KEY` | Everything a visitor sends: cookies, headers, form fields, tokens |
| The database or Redis holding sessions and users, and its operator | Old copies of cookies and tokens, which may have been stolen |
| Laravel PHP, Rust and Go, and their encryption | Sessions written by an older or misconfigured app, which are read as untrusted |

Anyone who holds `APP_KEY`, or can write to the database freely, can log in as anyone. That is also true of Laravel itself, and is outside this package's protection. The package does keep a login safe from someone who can only change stored sessions, since a login also needs a signature made with `APP_KEY`.

## How the design meets each requirement

**1. No forged logins**

- Every login carries a fingerprint: HMAC-SHA256 of the user's password hash, keyed with `APP_KEY` ([PHP](../src/HarmonyGuard.php), [Rust](../rust/src/user.rs), [Go](../go/user.go)). Changing the user ID in a stored session doesn't produce a valid fingerprint.
- Users without a password are signed with a value made from their ID, so no two users share a fingerprint. This was found in review and fixed in 0.1.1.
- "Remember me" cookies are encrypted with `APP_KEY`, and must hold the user's ID, remember token, fingerprint and an unexpired date, all matching.
- Sanctum secrets are compared by SHA-256 hash, and Passport tokens must carry a valid RS256 signature. A token with `alg` set to `none`, or signed with the public key as a shared secret, is refused.

**2. Logins end when they should**

- A password change changes the fingerprint, so older sessions and cookies stop working.
- Logout rotates the remember token, and a request still running can't save the logged-out session again.
- Sessions expire after `SESSION_LIFETIME`. "Remember me" cookies carry their own expiry date, which Rust and Go 0.3 leave out, so this package adds and checks it.
- Deleted users, and users the view of allowed users leaves out, are refused on every path: session, cookie, new login and API token.

**3. The same answer everywhere**

- One shared session layout, converted the same way in each language ([architecture](architecture.md#the-shared-session-layout)).
- Rules about who may log in live in the database, in the view of allowed users, which all three read. PHP refuses to start with a global scope that Rust and Go wouldn't know, and `php artisan harmony:check` compares the three on deploy.

**4. Untrusted input can't harm the app**

- Sessions are plain JSON. PHP refuses to start with PHP serialization on, so a forged session can't create objects.
- Every value is checked against an allowlist of types and shapes. User IDs must be exactly a number, UUID or ULID as the users table writes them.
- Anything unexpected means "guest", never an error page.

**5. Secrets stay secret**

- With `SESSION_ENCRYPT` on, stored sessions are encrypted with `APP_KEY`.
- The package keeps no passwords or keys. It reads `APP_KEY` and `PASSPORT_PUBLIC_KEY` from the environment, or from a file for the Passport key.

## Secure design principles applied

| Principle | Where |
| --- | --- |
| Fail-safe defaults | Anything unreadable or unexpected is a guest. A missing view of allowed users is an error, never an open door |
| Complete mediation | Every request checks the fingerprint and the user's status again. Nothing is cached across requests |
| Economy of mechanism | Plain JSON, standard HMAC-SHA256, and the frameworks' own encryption. No custom cryptography |
| Open design | The code and its tests are public. Security rests only on `APP_KEY` |
| Least privilege | Rust and Go only read API tokens. Only PHP issues them |
| Least common mechanism | Each app checks logins itself. Nothing is passed between apps except through the shared store |

## Common weaknesses countered

| Weakness | Countered by |
| --- | --- |
| CWE-502, deserialization of untrusted data | JSON only. PHP serialization is refused at startup |
| CWE-384, session fixation | A login always creates a new session ID |
| CWE-613, insufficient session expiration | Session lifetime, cookie expiry, and fingerprints that change with the password |
| CWE-352, cross-site request forgery | The shared CSRF token is kept in every language |
| CWE-347, improper signature verification | Passport tokens must use RS256 with a key of at least 2048 bits. `none` and HMAC algorithms are refused |
| CWE-208, timing attacks on secrets | Fingerprints and token hashes are compared in constant time: `hash_equals` in PHP, `subtle` in Go and Rust |
| CWE-89, SQL injection | Query builders with bound values only. Malformed IDs and tokens containing SQL are refused, and tested |
| CWE-20, improper input validation | Allowlists of types for every session value, and exact formats for IDs |
| CWE-287, improper authentication | Deleted and banned users refused on every path, in every language |

## Evidence

- The [attacks tested](security-testing.md#what-is-tested), on PHP, Rust and Go, with each language as the main app, on SQLite, MySQL, PostgreSQL and Redis.
- Random input: tens of millions of damaged sessions and cookies per language, with no failures. The release workflow runs an hour of it before every release.
- Static analysis on every change: PHPStan, clippy and `go vet`, and dependency audits with `composer audit`, `cargo audit` and govulncheck.
- Security scanning on every change and every week: CodeQL's security queries on the Go and Rust code and on the workflows, and Semgrep's PHP, security and secrets rules on the PHP code. Results go to the repository's code scanning alerts.
- A security review on 16 December 2026, whose findings were fixed in 0.1.1. It was done with the author's own tools, so it doesn't replace an outside review.

## What this case doesn't cover

The known limits in [security testing](security-testing.md#known-limits) still apply. An outside security review is still to come, and is the first item on the [roadmap](../ROADMAP.md).
