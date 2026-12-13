# Tests with PHP, Rust and Go together

Three small apps that hold the same modules:

| App | Its language's module, built in | Modules it passes requests on to |
| --- | --- | --- |
| Laravel PHP, in `app` | None, its own pages are PHP | Rust at `/payments`, Go at `/blog` |
| Laravel Rust, in `rust-app` | Rust at `/payments` | Go at `/blog`, PHP at `/shop` |
| Laravel Go, in `go-app` | Go at `/blog` | Rust at `/payments`, PHP at `/shop` |

The modules are in `app/Modules`, and no module changes between apps. A module in another language runs in a small server beside the app, from `app/Modules/.runtime`.

The tests log in with one language and continue in the others, then try to break in. The apps are for testing only: their users and passwords are public.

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

The options are `uuid`, `ulid`, `encrypted` and `connection`.

## Rolling back a module

This branch tries an optional `down` for migrations in Laravel Rust and Laravel Go. It builds the apps with [this version of Laravel Rust](https://github.com/outafrica/rust-framework/tree/prohibit-destructive-commands) and [this version of Laravel Go](https://github.com/outafrica/go-framework/tree/prohibit-destructive-commands), not the released ones.

The [Payments](app/Modules/Payments/database/migrations/2026_12_12_100000_create_payments_table.rs) and [Blog](app/Modules/Blog/blog.go) modules have a `down`. All three languages record their migrations in one `migrations` table. Before the login tests start, [rollback.php](rollback.php) checks for each module that:

- in production, a rollback that no one confirms changes nothing
- a prohibited `migrate:rollback` or `migrate:fresh` changes nothing, even with `--force`
- a batch with a migration that has no `down` is not rolled back at all, in the Rust and Go apps
- a rollback removes the module's table and its record, and leaves the other tables, their rows and the other languages' records as they were
- `migrate` then runs the migration again

In the PHP app, one command rolls back a module in any language:

```bash
cd e2e/app && php artisan module:migrate-rollback Payments
```

## In a browser

```bash
./e2e/setup.sh
```

```bash
./e2e/serve.sh
```

Then open http://127.0.0.1:8700. For the Rust or Go app, put `MAIN=rust` or `MAIN=go` before both commands. Running `setup.sh` again resets the database.
