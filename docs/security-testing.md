# Security testing

Laravel Harmony decides who is logged in across three languages, so a mistake in it could become a serious vulnerability. This page lists how it protects logins, which attacks it is tested against, and what is missing. To report a problem, see [SECURITY.md](../SECURITY.md).

It is not for production until every gate at the end is met.

## Design rules

1. **A user ID alone never logs anyone in.** Every request also checks a signature of the user's current password, made with `APP_KEY`. A user without a password is signed with their ID in its place, so no two users share a signature.
2. **No PHP serialization.** Sessions are plain JSON. The PHP package refuses to start with `session.serialization` set to `php`, because a forged session could then create PHP objects.
3. **A logged-out session stays gone.** A request that was already running cannot save it again.
4. **Anything unexpected means "guest".** A damaged or unknown session never logs anyone in and never crashes a page.

If one app passes requests on to another, as the [test app](../e2e) does, two more rules are up to that app:

- **Only one app opens the session per request.** The first passes the cookie on and leaves the session alone.
- **The first app sets the forwarding headers.** It removes any copies sent by a visitor.

## What is tested

The [cross-language tests](../e2e/test.py) try each of these on PHP, Rust and Go, first with a PHP app as the one visitors reach, then a Rust app, then a Go app, with sessions in SQLite, MySQL, PostgreSQL and Redis. With a Rust or Go app, Sanctum and Passport run in its PHP module. [More tests](../e2e/keys.py) change `APP_KEY`, and [others](../e2e/forward.py) check exactly what each app passes on to a module.

| Attack or failure | Result |
| --- | --- |
| Using a known session ID after login | Refused, login creates a new ID |
| Reusing a copied cookie after logout | Refused |
| Slow request saving a session that was just logged out, in all 9 combinations | Stays logged out |
| Changing the user ID in a stored session | Refused |
| Missing, empty or wrong-type signature | Refused |
| 22 malformed or foreign IDs, such as `1abc`, `01`, `1e0`, a 30-digit number and an SQL injection | Refused |
| A list in place of the ID | Refused |
| Old sessions after a password change | Refused |
| Expired session | Refused |
| Unencrypted or made-up session cookie | Ignored |
| Form without its CSRF token | Refused |
| Faked `X-Forwarded-*`, `Forwarded` and `X-Module-*` headers | No effect on the address or redirects |
| A `Connection` header that names `X-Forwarded-For`, `Cookie` or `Host`, to hide the visitor's address | No effect |
| A request with two body lengths, to hide a second request inside it | Refused, or read as one request |
| Uploads, `PUT` forms and bodies sent in pieces, passed on to another language | Arrive unchanged |
| Damaged session data and wrong types | Guest page, no crash |
| Reading a stored session without the key, with encryption on | Not possible |
| Encrypted session that was changed, cut short, or replaced with an unencrypted one | Refused |
| "Remember me" cookie copied before logout, in all 9 combinations | Refused |
| "Remember me" cookie after a password change | Refused |
| Forged "remember me" cookies: another user, wrong or missing token or signature, not encrypted, PHP's own format, or made from a session cookie | Refused |
| Logging out other devices | They are logged out, this one stays |
| New `APP_KEY`, old one kept in `APP_PREVIOUS_KEYS` | Sessions and "remember me" keep working |
| New `APP_KEY`, old one dropped | Everyone is a guest, no crash |
| Browser names with invalid text, emoji or 5,000 letters | No crash |
| Sanctum and Passport in PHP, after a login in each language | They see the right user |
| Sanctum after a logout in each language, a password change, or a copied cookie | Refused |
| Sanctum after a second person logs in over the first, in each language | It sees the second person |
| Using the shared login on the API from another site, or a form without its CSRF token | Refused |
| Passport's own cookie without the form token, without the session, or from a copy made before logout | Refused |
| Passport's own cookie from a page left open, after a logout in any language, a password change, the session's expiry, or someone else's login | Refused |
| A Sanctum or Passport token sent to a page that uses the session | Ignored |
| API tokens in PHP, Rust and Go: expired, revoked, changed, cut short, or of someone who was deleted | Refused |
| Sanctum tokens that expire, with PHP in UTC, Nairobi or New York, and MySQL in other timezones | Accepted and refused at the right moment |
| A user marked as deleted: open sessions, "remember me", a new login and API tokens | Refused |
| The same for a user whom only the view of allowed users leaves out | Refused |
| The same when Rust and Go were not given `HARMONY_ALLOWED_USERS` | Refused, if the view has the standard name |
| PHP code that logs in a banned user itself, with `Auth::login()` | Nobody is logged in |
| The view of allowed users is missing | An error, and nobody gets in |
| A "remember me" cookie that has expired, or has no expiry date | Refused |
| Changing your own password in PHP | This session stays, the others and their cookies end |
| A token of another kind of user, such as an admin, whose ID is the same as a user's | Refused |
| A token without the ability or scope that a route asks for | Refused |
| 8 malformed Sanctum tokens, such as one token's secret with another's number, the hash from the database, and SQL injections | Refused |
| A Passport token with its user changed, with no signature, with `alg` set to `none`, or signed with the public key as if it were a password | Refused |
| A Passport token from an app that was revoked, or one that belongs to no user | Refused |
| 30 requests at once on one session, and 30 new visitors at once | All work |

Sessions are also damaged at random, in [PHP](../tests/RandomInputTest.php), [Rust](../rust/src/random_input.rs) and [Go](../go/layout_test.go), and "remember me" cookies in PHP. Whatever they hold, nothing may crash, and no login may survive with an ID that isn't exactly right. PHP also checks that the signature matches. An hour of each on 12 December 2026 gave:

| Tested | Inputs | Failures |
| --- | --- | --- |
| PHP sessions | 32 million | 0 |
| PHP "remember me" cookies | 50 million | 0 |
| Rust sessions | 118 million | 0 |
| Go sessions | 49 million | 0 |

While being written, the PHP test found four mistakes, which are fixed:

- Damaged flash data failed the page.
- Damaged validation errors did too.
- After refusing a login, the new session had no CSRF token, so the visitor's first form failed.
- PHP read a key named `_auth.web`, which Rust and Go ignore, so they could disagree about who was logged in. It still needed a valid signature.

## Found in review

A review on 16 December 2026, by the author's own tools rather than someone outside the project, found these. They are fixed in 0.1.1:

- **Users without a password all had the same signature,** because Laravel Rust and Go sign only the password's hash. Anyone who could change the stored sessions could then swap one such user's ID for another's. Each now gets a value made from their ID.
- **In PHP, an `Auth::login()` that was refused** marked the request's login as checked. A session that should no longer count, such as one from before a password change, then counted for the rest of that request.
- **Rust's `Sanctum::can` and `Passport::can`** let through tokens of deleted users, and of users the allowed-users view leaves out, on routes without the guard. They now look the user up too.

## Known limits

- **Lost updates:** when two requests save the same session at once, the last one wins. Laravel has the same behaviour today.
- **Rules about who may log in** that are in your own PHP code, such as a middleware or an extra condition on the login form, don't apply in Rust and Go. Put them in the view of allowed users. PHP refuses to start with a global scope that Rust and Go don't know, but it can't see other code.
- **Changing a password in PHP** keeps the current session only if the user model is saved. A query such as `User::where(...)->update(...)` tells nobody, so it ends that session as well.
- **User IDs** must be numbers, UUIDs or ULIDs. PHP refuses to start with another kind.
- **In Go, "remember me" expiry** needs `auth.Session` added to `m.Web` with `Append`, after this package's own middleware. Prepended, it makes logged-in requests fail and logs the session out. In a group that this package's middleware doesn't reach, an expired cookie logs in again.

## Before production use

| Gate | Status |
| --- | --- |
| Every test above passes on all four stores, with each language as the main app | Met. Checked on every change and before every release |
| The tests run against new framework releases | Met. Checked every Monday |
| No known vulnerabilities in the packages it uses | Met. Checked on every change |
| The PHP, Rust and Go converters each get an hour of random input before a release | Met. The release workflow does it, and every change gets a minute |
| "Remember me" expiry is enforced in all three languages | Met. Laravel Rust and Go 0.3 leave the expiry date out, so this package adds and checks it |
| **Someone outside the project with security experience has reviewed it** | Not met. Tests written by the author miss what the author did not think of |

If you can help with a review, please do. Start with the [PHP guard](../src/HarmonyGuard.php), the token checks in [Go](../go/tokens.go) and [Rust](../rust/src/tokens.rs), the [Go converter](../go/layout.go) and the [Rust converter](../rust/src/layout.rs), and report what you find privately.
