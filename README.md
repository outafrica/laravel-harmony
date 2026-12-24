# Laravel Harmony

[![OpenSSF Best Practices](https://www.bestpractices.dev/projects/18273/badge)](https://www.bestpractices.dev/projects/18273)
[![OpenSSF Scorecard](https://api.scorecard.dev/projects/github.com/outafrica/laravel-harmony/badge)](https://scorecard.dev/viewer/?uri=github.com/outafrica/laravel-harmony)

Share one login session between Laravel apps in PHP, Rust and Go. Log in to one, and the others know who you are.

> **Early version, not for production.** It has not had an outside security review. See [SECURITY.md](SECURITY.md).

This is a community package. It is not made or endorsed by Laravel.

## What is shared

- The session, including logins, flash messages, validation errors and the CSRF token
- "Remember me"
- Logging out, and logging out after a password change
- API tokens from Laravel Sanctum and Laravel Passport

Only simple values can be shared: text, numbers, lists and maps. PHP objects cannot.

## What you need

- Laravel 13 on PHP 8.3 or later, Laravel Rust 0.3, or Laravel Go 0.3
- The apps on the same domain, so the browser sends them the same cookie
- One users table, and one place for sessions: SQLite, MySQL, PostgreSQL or Redis

## The sessions table

Each package brings the migration for the `harmony_sessions` table, under the same name. Run `migrate` in every app, in any order: the first one creates the table and the others skip it.

## Deleted and banned users

**Deleted:** if the users table has a `deleted_at` column, Rust and Go leave out the users it marks, as Laravel's `SoftDeletes` does in PHP. They look for the column once, so restart them after adding it.

**Banned, or any other rule of your own:** put it in a database view that lists everyone who may log in. All three languages follow it, so you write the rule once:

```php
// In a migration
DB::statement('create view harmony_allowed_users as select id from users where banned_at is null');
```

Set `HARMONY_ALLOWED_USERS=harmony_allowed_users` in every app. A user who leaves the view is logged out at once everywhere, and their API tokens stop working. Your pages can still list them.

- **If the setting names a view that doesn't exist,** nobody can log in.
- **If an app doesn't have the setting,** Rust and Go still look once for a view called `harmony_allowed_users`. If there is none, everyone can log in there, so set it everywhere. PHP doesn't look, but `harmony:check` tells you.
- **PHP refuses to start if your user model has a global scope,** because Rust and Go don't know it. Move it to the view if it decides who may log in. If it doesn't, name it in `unrelated_scopes` in `config/harmony.php`.
- **Rules in your own code,** such as a middleware or an extra condition on the login form, apply only where that code runs. Move those to the view too.

Run `php artisan harmony:check` when you deploy. It fails if PHP lets other users in than Rust and Go, and lists them.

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
| `BCRYPT_ROUNDS` | The same number everywhere, if you set it. With different numbers, a login in another language writes the password's hash again, which logs out that person's other devices |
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

Keep `auth.Session` in `m.Web`, added with `Append`. This package checks the expiry of "remember me" cookies in a middleware of its own, which must run first. If `auth.Session` runs before it, requests with a logged-in user fail with an error saying so.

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
        auth.session::<HostUsers>();
    })
```

## With Sanctum or Passport

**In PHP,** set them up as their own guides say, and keep the `harmony` driver on the `web` guard. They accept a login made in any of the three languages, also when the PHP app is only a part of a Rust or Go site.

**Rust and Go** can accept the same API tokens. Each checks a token itself, against the tables that Sanctum and Passport keep. PHP still gives out the tokens. A route says which kind it takes, and what the token must be allowed to do:

```go
route.Middleware(auth.Via(harmony.Sanctum("orders:read"))).Get("/orders", orders)
route.Middleware(auth.Via(harmony.Passport("orders:read"))).Get("/orders", orders)
```

```rust
route
    .get("/orders", orders)
    .middleware(Authenticate::via::<Sanctum>()) // or Passport
    .middleware(Sanctum::can(["orders:read"]));
```

Put these in the API routes. Pages that use the session ignore tokens, as they do in PHP. **A route that names no ability accepts any valid token,** also as in PHP.

Give Rust and Go these settings:

| Setting | Value |
| --- | --- |
| `PASSPORT_PUBLIC_KEY` | The same as in PHP: the key, or `file://` and the full path of `oauth-public.key` |
| `SANCTUM_EXPIRATION` | The minutes in Sanctum's `expiration` setting, if you use it. **Without it, Rust and Go keep accepting tokens that PHP calls too old** |
| `HARMONY_ALLOWED_USERS` | The view or table that lists the `id` of everyone who may log in, if you have rules of your own. **Give it to PHP too** |
| `HARMONY_TIMEZONE` | With Sanctum, the same as PHP's `app.timezone`, if that isn't `UTC`. **Give it to PHP too** |
| `HARMONY_DATABASE_TIMEZONE` | With Sanctum on MySQL or MariaDB, the same as the `timezone` option of PHP's database connection, if it has one. **Give it to PHP too** |
| `HARMONY_USER_MODEL` | Your user model, or its morph map name, if it isn't `App\Models\User` |
| `HARMONY_USER_PROVIDER` | The user provider of your Passport guard, if it isn't `users` |

Things to know:

- **The timezone settings are needed because Sanctum's dates don't say which timezone they are in.** PHP refuses to start if they don't match its own, but it can't see what Rust and Go were given. Passport's tokens are not affected.
- **Custom token checks in PHP,** such as `Sanctum::authenticateAccessTokensUsing`, don't apply in Rust and Go. Neither do Passport's inherited scopes.
- **UUID or ULID user IDs** need matching columns in the tables of Sanctum and Passport, as in any Laravel app. The test app has [an example](e2e/app/database/migrations/2026_12_13_000000_create_api_token_tables.php).
- **If you use Passport's `CreateFreshApiToken`,** its cookie works only on PHP routes, and only while the shared session is logged in as the same user. This needs no setup. It costs one look at the session and one at the user for each request that carries the cookie.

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

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md). Report security problems privately, as [SECURITY.md](SECURITY.md) says.

- [Architecture](docs/architecture.md): how the three packages share a login
- [Assurance case](docs/assurance-case.md): why the security requirements are met
- [Security review brief](docs/security-review.md): the scope for an outside review, which the package still needs
- [Roadmap](ROADMAP.md): what is planned for the next year
- [Governance](GOVERNANCE.md) and [code of conduct](CODE_OF_CONDUCT.md)

## License

MIT. See [LICENSE](LICENSE).
