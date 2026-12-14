# Tests with PHP, Rust and Go together

Three small apps that hold the same modules:

| App | Its language's module, built in | Modules it passes requests on to |
| --- | --- | --- |
| Laravel PHP, in `app` | None, its own pages are PHP | Rust at `/payments`, Go at `/blog` |
| Laravel Rust, in `rust-app` | Rust at `/payments` | Go at `/blog`, PHP at `/shop` |
| Laravel Go, in `go-app` | Go at `/blog` | Rust at `/payments`, PHP at `/shop` |

The modules are in `app/Modules`, and no module changes between apps. A module in another language runs in a small server beside the app, from `app/Modules/.runtime`.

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

The apps try an optional `down` for migrations in Laravel Rust and Laravel Go, which no release has. They use [Laravel Rust 0.3.0 with `down` added](https://github.com/outafrica/rust-framework/tree/0.3-down), and [a version of Laravel Go](https://github.com/outafrica/go-framework/tree/prohibit-destructive-commands) that also has Laravel's own unreleased changes.

All three languages record their migrations in one `migrations` table. This rolls back one module by name, whichever language it is in:

```bash
cd e2e/app && php artisan module:migrate-rollback Payments
```

```bash
MAIN=rust ./e2e/serve.sh exec rust module:migrate-rollback Blog
```

```bash
MAIN=go ./e2e/serve.sh exec go module:migrate-rollback Shop
```

`module:migrate` runs one module's pending migrations the same way, for example `php artisan module:migrate Payments`.

A rollback undoes the module's own latest batch, or as many of its migrations as `--step` says. The app hands a module in another language to the companion that runs it. In the Rust and Go apps both commands come from [modules/rust](modules/rust/src/lib.rs) and [modules/go](modules/go/modules.go). The Rust one uses Laravel's migrator from `laravel-rust-database`, an internal crate that any release may change.

There are two modules in Rust, [Payments](app/Modules/Payments) and [Refunds](app/Modules/Refunds), and two in Go, [Blog](app/Modules/Blog) and [Comments](app/Modules/Comments). Refunds and Comments have one migration dated before the other module's and one dated after it. Before the login tests start, [rollback.php](rollback.php) checks that:

- in production, a rollback that no one confirms changes nothing
- a prohibited rollback or `migrate:fresh` changes nothing, even with `--force`
- a module rolls back without touching the other module in its language, whether that one ran in the same batch or a later one
- the other tables, their rows and the other languages' records stay as they were
- `--step=1` undoes only the module's last migration
- a second rollback has nothing to do
- `module:migrate` runs one module's migrations in one new batch and leaves the other module's pending, asks first in production, and has nothing to do the second time
- in the Rust and Go apps, `migrate:rollback` undoes nothing when one migration of the batch has no `down`, and the PHP module rolls back by name too
- a module that doesn't exist is an error

Two modules in one language can't have a migration of the same name. The Rust app doesn't start, and the Go commands stop and name both modules.

## In a browser

```bash
./e2e/setup.sh
```

```bash
./e2e/serve.sh
```

Then open http://127.0.0.1:8700. For the Rust or Go app, put `MAIN=rust` or `MAIN=go` before both commands. Running `setup.sh` again resets the database.
