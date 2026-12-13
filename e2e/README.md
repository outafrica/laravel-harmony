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

## In a browser

```bash
./e2e/setup.sh
```

```bash
./e2e/serve.sh
```

Then open http://127.0.0.1:8700. For the Rust or Go app, put `MAIN=rust` or `MAIN=go` before both commands. Running `setup.sh` again resets the database.
