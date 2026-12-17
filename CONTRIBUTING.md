# Contributing

Thanks for helping. Laravel Harmony decides who is logged in, so changes are held to a high bar. Everyone taking part follows the [code of conduct](CODE_OF_CONDUCT.md). How decisions are made is in [GOVERNANCE.md](GOVERNANCE.md), and how the code fits together in [the architecture](docs/architecture.md).

## Reporting

- **Bugs:** open an issue with the versions you use (PHP, Rust and Go apps, the framework of each, this package) and the steps to reproduce the problem.
- **Security problems:** don't open an issue. Follow [SECURITY.md](SECURITY.md) and report them privately.

## Sending a change

1. Open an issue first for anything larger than a small fix, so we can agree on the approach.
2. Fork the repository and make a branch from `main`.
3. Make the change in every language it affects. PHP, Rust and Go must keep reading and writing the same sessions, cookies and tokens.
4. Add tests:
   - every fix comes with a test that fails without it;
   - every new behavior comes with tests in each language it touches;
   - anything about logins, cookies or tokens also gets a case in `docs/security-testing.md`.
5. Run the checks below, then open a pull request. Say what changed and why. All CI checks must pass before it is merged.

Commit messages are one short sentence. Put the detail in the pull request.

## Coding style

Each language follows its standard style, which CI enforces:

- **PHP:** the Laravel preset of [Laravel Pint](https://laravel.com/docs/pint), based on PSR-12. Run `composer format` to apply it.
- **Go:** `gofmt`.
- **Rust:** `rustfmt`, with the settings in `rust/rustfmt.toml`.

Keep to how the surrounding code is written: short names, comments that say why, and plain English in messages.

## Checks

From the repository's root:

```bash
composer test
composer analyse
composer format -- --test
```

In `go`:

```bash
gofmt -l . && go vet ./... && go test ./...
```

In `rust`:

```bash
cargo fmt --check && cargo clippy --all-targets --features redis,laravel-rust/database-sqlite -- -D warnings && cargo test --features redis,laravel-rust/database-sqlite
```

CI also runs every language against the others end to end, with random input, and checks dependencies for known vulnerabilities.

## License

By sending a change, you agree that it is published under the [MIT license](LICENSE).
