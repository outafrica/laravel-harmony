# Tests with PHP, Rust and Go together

A PHP app with a Rust module at `/payments` and a Go module at `/blog`. The tests log in with one language and continue in the others, then try to break in. The app is for testing only: its users and passwords are public.

You need PHP 8.4, Composer, Go 1.27, Rust 1.99 or later, and Python 3. Ports 8700 to 8702 must be free.

## On every store

```bash
./e2e/databases.sh
```

This starts its own empty MySQL, PostgreSQL and Redis servers and removes them afterwards, so their programs must be installed. The full set takes about ten minutes. Name one to run less, with any options after dashes:

```bash
./e2e/databases.sh mysql-uuid-encrypted
```

The options are `uuid`, `ulid`, `encrypted` and `connection`.

## In a browser

```bash
./e2e/setup.sh
```

```bash
./e2e/serve.sh
```

Then open http://127.0.0.1:8700. Running `setup.sh` again resets the database.
