# Laravel Harmony

Share one login session between Laravel apps in PHP, Rust and Go. Log in to one, and the others know who you are.

> **Early version, not for production.** It has not had an outside security review. See [SECURITY.md](SECURITY.md). It is not on Packagist or crates.io yet, so the install commands below work from the first release.

This is a community package. It is not made or endorsed by Laravel.

## What is shared

- The session, including logins, flash messages, validation errors and the CSRF token
- "Remember me"
- Logging out, and logging out after a password change

Only simple values can be shared: text, numbers, lists and maps. PHP objects cannot.

## What you need

- Laravel 13 on PHP 8.3 or later, Laravel Rust 0.3, or Laravel Go 0.3
- The apps on the same domain, so the browser sends them the same cookie
- One users table, and one place for sessions: SQLite, MySQL, PostgreSQL or Redis

## The sessions table

Each package brings the migration for the `harmony_sessions` table, under the same name. Run `migrate` in every app, in any order: the first one creates the table and the others skip it.

## Settings

Give every app the same values:

| Setting | Value |
| --- | --- |
| `APP_KEY` | The same key everywhere |
| `SESSION_DRIVER` | `harmony` for the database, or `harmony-redis` |
| `SESSION_COOKIE` | The same name everywhere |
| `SESSION_LIFETIME` | The same number of minutes everywhere |
| `SESSION_ENCRYPT` | `true` to encrypt stored sessions |
| `APP_PREVIOUS_KEYS` | Old keys, so logins survive a new `APP_KEY` |
| `HARMONY_USER_IDS` | `number` (the default), `uuid` or `ulid` |
| `SESSION_CONNECTION` | Optional. Another connection for sessions. Rust and Go need one with the same name |

## PHP

```bash
composer require outafrica/laravel-harmony
```

In `config/session.php`, set `'serialization' => 'json'`. In `config/auth.php`, use the `harmony` driver for the `web` guard:

```php
'web' => [
    'driver' => 'harmony',
    'provider' => 'users',
],
```

Run `php artisan migrate`. People with PHP's old "remember me" cookie log in once more.

### With Sanctum or Passport

Both work on the PHP app's routes with a login made in any of the three languages. Set them up as their own guides say, and keep the `harmony` driver on the `web` guard.

- **API tokens work on PHP routes only.** Rust and Go treat a visitor with only a token as a guest.
- **UUID or ULID user IDs** need matching columns in the tables of Sanctum and Passport, as in any Laravel app. The test app has [an example](e2e/app/database/migrations/2026_12_13_000000_create_api_token_tables.php).
- **If you use Passport's `CreateFreshApiToken`,** its cookie works only while the shared session is logged in as the same user. This needs no setup. It costs one look at the session and one at the user for each request that carries the cookie.

## Go

```bash
go get github.com/outafrica/laravel-harmony/go
```

```go
laravel.Run(laravel.Options{
    Packages: []laravel.Package{harmony.New()},
    Users:    []laravel.UserProvider{harmony.Users()},
    Middleware: func(m *laravel.Middleware, _ *config.Config) {
        m.Web.Append(auth.Session[harmony.HostUser]{})
    },
})
```

## Rust

```bash
cargo add laravel-harmony
```

For Redis, turn on the `redis` feature.

```rust
Application::configure()
    .with_providers(|providers| {
        providers.add(HarmonyServiceProvider::from_env());
    })
    .with_auth(|auth, _| {
        auth.session::<model::Users<HostUser>>();
    })
```

## Tests

```bash
composer update && composer test
```

```bash
cd go && go test ./...
```

```bash
cd rust && cargo test --features redis,laravel-rust/database-sqlite
```

Log in with one language and continue in another, on SQLite, MySQL, PostgreSQL and Redis. See [e2e](e2e) first:

```bash
./e2e/databases.sh
```

Damage sessions at random for longer than the usual second. If one fails, it prints a `FUZZ_SEED` to repeat the run:

```bash
FUZZ_SECONDS=60 vendor/bin/phpunit --filter RandomInput
```

The attacks it is tested against, and what is still missing, are in [Security testing](docs/security-testing.md).

## License

MIT. See [LICENSE](LICENSE).
