# Architecture

Laravel Harmony lets Laravel apps in PHP, Rust and Go share one login. Each language has its own package, and the three agree on how a session is stored, how a login is signed, and how "remember me" cookies and API tokens are read. None of them talk to each other: they only share the session store, the users table, `APP_KEY`, and the browser's cookies.

## The pieces

| | PHP | Rust | Go |
| --- | --- | --- | --- |
| Package | Composer, `src/` | crate, `rust/` | module, `go/` |
| Session drivers | `DatabaseSessionHandler`, `RedisSessionHandler` | `lib.rs`, `redis.rs` | `store.go`, `redis.go` |
| Shared layout and conversion | `SessionHandler` | `layout.rs`, `codec.rs` | `layout.go`, `codec.go` |
| Login and its signature | `HarmonyGuard` | `user.rs` | `user.go` |
| "Remember me" | `Recaller`, `HarmonyGuard` | `remember.rs` | `remember.go` |
| Who may log in | `AllowedUsers`, `AllowedTokens` | `user.rs` | `user.go` |
| Sanctum and Passport tokens | Sanctum and Passport themselves, `CheckPassportCookie` | `tokens.rs`, `clock.rs` | `tokens.go`, `clock.go` |
| User IDs | `UserIds` | `user.rs` | `user.go` |

The Rust and Go packages plug into Laravel Rust and Laravel Go as session drivers named `harmony` (database) and `harmony-redis`. The PHP package replaces Laravel's `web` guard with `HarmonyGuard`, and adds the same two session drivers.

## What is shared

```
            browser
               │  one session cookie, encrypted with APP_KEY
     ┌─────────┼─────────┐
     ▼         ▼         ▼
  PHP app   Rust app   Go app
     │         │         │
     └────┬────┴────┬────┘
          ▼         ▼
   session store   users table
   (harmony_sessions table,
    or Redis keys "harmony_session:<id>")
```

- **The cookie:** every app uses the same `SESSION_COOKIE` name and `APP_KEY`, and the apps sit on one domain, so the browser sends them all the same encrypted session ID.
- **The session store:** a session is one row in the `harmony_sessions` table, or one Redis key, holding plain JSON. With `SESSION_ENCRYPT` on, that JSON is encrypted with `APP_KEY`.
- **The users table:** all three look users up in the same table, and in the same optional view of allowed users.

## The shared session layout

Each framework keeps its session in its own shape. The packages convert between that shape and one agreed layout, which is close to PHP's:

| Key | Holds |
| --- | --- |
| `_token` | The CSRF token |
| `_auth.web.id` | The logged-in user's ID, as text |
| `_auth.web.fingerprint` | HMAC-SHA256 of the user's password hash, keyed with `APP_KEY` |
| `_flash.old`, `_flash.new` | Names of flashed values |
| `_previous.url` | The last page visited |
| `errors` | Validation errors, as PHP's `ViewErrorBag` stores them |
| anything else | The app's own values: text, numbers, lists and maps only |

Reading a session checks every one of these. A value of the wrong type is dropped, and a login whose ID is not exactly a valid ID of the users table makes the whole session unreadable, so the visitor starts as a guest.

## A request

1. The app decrypts the session cookie with `APP_KEY`, or an older key in `APP_PREVIOUS_KEYS`.
2. Its harmony driver reads the session from the store and converts it to the framework's own shape.
3. If the session holds a login, the guard looks the user up, checks that the user is still allowed in, and compares the fingerprint with a fresh HMAC of the user's current password hash. A mismatch logs the visitor out.
4. With no login, a valid "remember me" cookie logs the user in again. The cookie holds the user's ID, remember token, fingerprint and an expiry date. Every one must match.
5. The app handles the request. On the way out the driver converts the session back to the shared layout and saves it. A session that was logged out meanwhile is not brought back.

## API tokens

PHP's Sanctum and Passport give out the tokens. Rust and Go only check them, against the same tables:

- **Sanctum:** the token's number finds a row in `personal_access_tokens`, and the SHA-256 of its secret must match the stored hash. Expiry is checked in PHP's timezone, which `clock` works out.
- **Passport:** the token is a JWT, which must be signed with RS256 by the key in `PASSPORT_PUBLIC_KEY`. The token's ID must name a row in `oauth_access_tokens` that isn't revoked or expired, and whose client isn't revoked.

In both cases the token's user must exist and be allowed in, and a route can ask for abilities or scopes.

## Deployment

- `php artisan harmony:check`, run on deploy, fails if PHP would let in other users than Rust and Go would.
- The PHP package refuses to start with settings that would break the shared login, such as PHP serialization of sessions.

The security rules behind this design, and the attacks it is tested against, are in [the security testing document](security-testing.md) and the [assurance case](assurance-case.md).
