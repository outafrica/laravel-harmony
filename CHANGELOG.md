# Changelog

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
