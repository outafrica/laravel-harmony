# Tests with PHP, Rust and Go together

Three small apps that hold the same modules:

| App | Its language's module, built in | Modules it passes requests on to |
| --- | --- | --- |
| Laravel PHP, in `app` | None, its own pages are PHP | Rust at `/payments`, Go at `/blog` |
| Laravel Rust, in `rust-app` | Rust at `/payments` | Go at `/blog`, PHP at `/shop` |
| Laravel Go, in `go-app` | Go at `/blog` | Rust at `/payments`, PHP at `/shop` |

The modules are in `app/Modules`, and no module changes between apps. They use [laravel-harmony-modules](https://github.com/outafrica/laravel-harmony-modules), as its guides show: a module in another language runs in a companion beside the app, from `app/Modules/.runtime`, which the app's `module:serve` starts and forwards to. The PHP app requires the released package (`^0.5`) from Packagist, and the Rust and Go code asks crates.io and the Go proxy for the same release, as `module:companion` writes it. laravel-harmony comes from this checkout in all three languages: Composer links it, [`.cargo/config.toml`](.cargo/config.toml) patches crates.io's copy, and each `go.mod` replaces the Go package.

Each app keeps its own module statuses: the PHP app leaves Shop disabled, as its own pages are PHP, and `rust-app` and `go-app` enable it.

The tests log in with one language and continue in the others, then try to break in. PHP also has Sanctum and Passport, in the PHP app or in the Shop module, to check that they accept the shared login and that all three languages accept the same API tokens. The apps are for testing only: their users and passwords are public.

You need PHP 8.4, Composer, Go 1.27, Rust 1.99 or later, and Python 3. Ports 8700 to 8703 must be free.

## On every store

```bash
./e2e/databases.sh
```

This starts its own empty MySQL, PostgreSQL and Redis servers and removes them afterwards, so their programs must be installed. The full set takes about ten minutes for each app. Choose the app with `MAIN`, which is `php` unless you set it:

```bash
MAIN=rust ./e2e/databases.sh
```

Name a store to run less, with any options after dashes:

```bash
./e2e/databases.sh mysql-uuid-encrypted
```

The options are `uuid`, `ulid`, `encrypted`, `connection`, and for other timezones `nairobi`, `newyork` and, on MySQL, `offset`. The runs with number IDs also cover soft-deleted and banned users.

## Rolling back a module

The apps use the released Laravel Rust 0.7.0 and Laravel Go 0.7.0. A Rust or Go module gives each migration a `down` through laravel-harmony-modules.

All three languages record their migrations in one `migrations` table. This rolls back one module by name, whichever language it is in:

```bash
cd e2e/app && php artisan module:migrate-rollback Payments
```

```bash
MAIN=rust ./e2e/serve.sh exec module:migrate-rollback Blog
```

```bash
MAIN=go ./e2e/serve.sh exec module:migrate-rollback Shop
```

`module:migrate` runs one module's pending migrations the same way, for example `php artisan module:migrate Payments`.

A rollback undoes the module's own latest batch, or as many of its migrations as `--step` says. The app hands a module in another language to the companion that runs it. Both commands come from laravel-harmony-modules, in all three apps.

There are two modules in Rust, [Payments](app/Modules/Payments) and [Refunds](app/Modules/Refunds), and two in Go, [Blog](app/Modules/Blog) and [Comments](app/Modules/Comments). Refunds and Comments have one migration dated before the other module's and one dated after it. Before the login tests start, [rollback.php](rollback.php) checks that:

- in production, a rollback that no one confirms changes nothing
- a prohibited rollback changes nothing, even with `--force`
- a module rolls back without touching the other module in its language, whether that one ran in the same batch or a later one
- the other tables, their rows and the other languages' records stay as they were
- `--step=1` undoes only the module's last migration
- a second rollback has nothing to do
- `module:migrate` runs one module's migrations in one new batch and leaves the other module's pending, asks first in production, and has nothing to do the second time
- in the Rust and Go apps, the PHP module rolls back by name too
- a module that doesn't exist is an error

Neither Laravel Rust 0.7.0 nor Laravel Go 0.7.0 can prohibit its own `migrate:fresh`, so that isn't checked.

## In a browser

```bash
./e2e/setup.sh
```

```bash
./e2e/serve.sh
```

Then open http://127.0.0.1:8700. For the Rust or Go app, put `MAIN=rust` or `MAIN=go` before both commands. Running `setup.sh` again resets the database.
