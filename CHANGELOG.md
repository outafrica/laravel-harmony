# Changelog

## 0.3.0 (2027-01-01)

- Works with Laravel Rust 0.7, and the Rust package now requires it. Its Sanctum and Passport guards take the request as `&mut Request`, as Laravel Rust 0.7's `RequestGuard` asks
- CI opens a pull request each Monday for a new release of Laravel Rust, Laravel Go, Laravel or PHP that the package doesn't use yet. It changes every place that names the version and refreshes the lock files. The `FRAMEWORK_UPDATES_TOKEN` secret lets its pull requests run the tests like anyone's

## 0.2.0 (2026-12-30)

- Works with Laravel Go 0.6 and later, and needs Laravel Go 0.7. Laravel Go 0.6 signs a login's fingerprint in a new way, so PHP and Rust refused its logins and remember cookies, and it refused theirs. Sessions and remember cookies keep the fingerprint that PHP and Laravel Rust write, and the Go package converts it as Laravel Go reads and writes them. It converts only a fingerprint that is valid for the user under one of the app's keys, and looks the user up to check it

## 0.1.5 (2026-12-17)

- Signs the `v<version>` and `go/v<version>` tags with gitsign in the release workflow, and checks them with git, since `gitsign verify-tag` can't read this repository's SHA-256 object names. SECURITY.md says how to check them
- Gives the test databases ports that Docker picks, so a busy CI runner can't already be using them

## 0.1.4 (2026-12-17)

Only on crates.io. The release stopped before creating the tags, so Packagist, Go and GitHub never got 0.1.4. Use 0.1.5, which has the same code.

## 0.1.3 (2026-12-17)

- Scans the code for vulnerabilities on every change: CodeQL for Go, Rust and the workflows, and Semgrep for PHP
- Signs each release with Sigstore: the crate on crates.io and a source archive on the GitHub release. SECURITY.md says how to check them
- Measures test coverage in PHP, Go and Rust on every change, counting the cross-language tests

## 0.1.2 (2026-12-17)

- Makes Go refuse a logged-in request when `auth.Session` runs before the check of "remember me" expiry, and logs that session out, instead of letting an expired cookie log in
- Formats the Rust code with `cargo fmt`, which CI now checks
- Accepts Sanctum tokens that belong to a model other than a user, such as a team. Before, PHP failed those requests with a TypeError
- Checks the PHP code with PHPStan, which CI now runs, and adds CONTRIBUTING.md
- Makes Go refuse a `PASSPORT_PUBLIC_KEY` shorter than 2048 bits, as Rust already did
- Formats the PHP code with Laravel Pint, which CI now checks
- Adds the architecture, an assurance case, a roadmap, governance, a code of conduct, and a security response process

## 0.1.1 (2026-12-16)

- Gives each user without a password a signature of their own. Before, they all shared one, so anyone who could change the stored sessions could log in as another of them
- Checks the session's login after PHP refuses an `Auth::login()`, so a session that had ended no longer counts for the rest of that request
- Makes Rust's `Sanctum::can` and `Passport::can` refuse tokens of deleted users and of users the allowed-users view leaves out
- Says in the README that Go's `auth.Session` must be added to `m.Web` with `Append`, so the expiry of "remember me" cookies is checked first
- Corrects SECURITY.md, which still said that "remember me" cookies have no expiry date on the server

## 0.1.0 (2026-12-16)

- Shares sessions and logins between Laravel apps in PHP, Rust and Go
- Keeps sessions in SQLite, MySQL, PostgreSQL or Redis
- Shares "remember me", encrypted sessions and `APP_KEY` changes
- Supports number, UUID and ULID user IDs
- Creates the sessions table from PHP, Rust or Go, whichever migrates first
- Works with Laravel Sanctum, Laravel Passport and Laravel's `auth.session` middleware in PHP
- Accepts Sanctum and Passport API tokens in Rust and Go
- Leaves out soft-deleted users in Rust and Go
- Applies your own rules about who may log in to all three languages, from one database view
- Refuses to start PHP when the user model has a global scope that Rust and Go don't know
- Adds `php artisan harmony:check`, which compares who PHP, Rust and Go let in
- Checks when "remember me" cookies expire in all three languages
- Keeps the current session when a user changes their own password in PHP
- Ends Passport's own cookie with the shared login, whichever language logs out
- Brings its Rust and Go code in the Composer package, so that laravel-harmony-modules can use it
