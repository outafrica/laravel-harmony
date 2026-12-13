# Changelog

## Unreleased

- Shares sessions and logins between Laravel apps in PHP, Rust and Go
- Keeps sessions in SQLite, MySQL, PostgreSQL or Redis
- Shares "remember me", encrypted sessions and `APP_KEY` changes
- Supports number, UUID and ULID user IDs
- Creates the sessions table from PHP, Rust or Go, whichever migrates first
- Works with Laravel Sanctum, Laravel Passport and Laravel's `auth.session` middleware in the PHP app
- Ends Passport's own cookie with the shared login, whichever language logs out
