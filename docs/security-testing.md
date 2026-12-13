# Security testing

Laravel Harmony decides who is logged in across three languages, so a mistake in it could become a serious vulnerability. This page lists how it protects logins, which attacks it is tested against, and what is missing. To report a problem, see [SECURITY.md](../SECURITY.md).

It is not for production until every gate at the end is met.

## Design rules

1. **A user ID alone never logs anyone in.** Every request also checks a signature of the user's current password, made with `APP_KEY`.
2. **No PHP serialization.** Sessions are plain JSON. The PHP package refuses to start with `session.serialization` set to `php`, because a forged session could then create PHP objects.
3. **A logged-out session stays gone.** A request that was already running cannot save it again.
4. **Anything unexpected means "guest".** A damaged or unknown session never logs anyone in and never crashes a page.

If one app passes requests on to another, as the [test app](../e2e) does, two more rules are up to that app:

- **Only one app opens the session per request.** The first passes the cookie on and leaves the session alone.
- **The first app sets the forwarding headers.** It removes any copies sent by a visitor.

## What is tested

The [cross-language tests](../e2e/test.py) try each of these on PHP, Rust and Go, first with a PHP app as the one visitors reach, then a Rust app, then a Go app, with sessions in SQLite, MySQL, PostgreSQL and Redis. The checks on Sanctum and Passport run in the PHP app. [More tests](../e2e/keys.py) change `APP_KEY`, and [others](../e2e/forward.py) check exactly what each app passes on to a module.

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
| Sanctum and Passport in the PHP app, after a login in each language | They see the right user |
| Sanctum after a logout in each language, a password change, or a copied cookie | Refused |
| Sanctum after a second person logs in over the first, in each language | It sees the second person |
| Using the shared login on the API from another site, or a form without its CSRF token | Refused |
| Passport's own cookie without the form token, or after a logout with the new page's token | Refused |
| A Sanctum or Passport token sent to a Rust or Go module | Guest |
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

## Known gaps

- **"Remember me" cookies do not expire on the server.** Laravel Rust and Go 0.3 leave the expiry date out, so only the browser removes an old cookie. A copied one works until the user logs out or changes their password. Their unreleased code adds the date. Once it is released, PHP will refuse cookies without one as well.
- **Passport's own cookie outlives a logout in Rust or Go.** This only affects apps that use Passport's `CreateFreshApiToken`. A logout in PHP removes that cookie, but Rust and Go do not know it. A page left open from before the logout can keep calling the API as that user until the cookie expires, within `SESSION_LIFETIME` of its last renewal. Until this is closed, log out through PHP or use Sanctum for the app's own pages.
- **Lost updates:** when two requests save the same session at once, the last one wins. Laravel has the same behaviour today.
- **Changing a password in PHP** logs out that user's own session too, unless the app uses `Auth::logoutOtherDevices()` or logs them in again.
- **User IDs of any other kind,** such as custom text, are not supported.

## Before production use

| Gate | Status |
| --- | --- |
| Every test above passes on all four stores, with each language as the main app | Met. Checked on every change and before every release |
| The tests run against new framework releases | Met. Checked every Monday |
| No known vulnerabilities in the packages it uses | Met. Checked on every change |
| The PHP, Rust and Go converters each get an hour of random input before a release | Met. The release workflow does it, and every change gets a minute |
| "Remember me" expiry is enforced in all three languages | Not met. Waiting for the next Laravel Rust and Go releases |
| **Someone outside the project with security experience has reviewed it** | Not met. Tests written by the author miss what the author did not think of |

If you can help with a review, please do. Start with the [PHP guard](../src/HarmonyGuard.php), the [Go converter](../go/layout.go) and the [Rust converter](../rust/src/layout.rs), and report what you find privately.
