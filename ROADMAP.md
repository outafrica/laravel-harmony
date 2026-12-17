# Roadmap

What Laravel Harmony plans for the year to December 2027, and what it won't do. Plans change. Changes to this page go through a pull request.

## Planned

**Ready for production**

- An outside security review of the PHP guard, the token checks and the session converters. Until it has been done, the README says not to use the package in production.
- Fix whatever the review finds, then drop the "early version" warning.

**Keeping up with Laravel**

- Support each new release of Laravel PHP, Laravel Rust and Laravel Go within a month of it coming out. The weekly test run against new framework releases shows when one breaks something.
- Remove the workarounds for gaps in Laravel Rust and Go 0.3, such as adding the expiry date to "remember me" cookies, once those frameworks do it themselves.

**Trust in the releases**

- Sign releases, and document how to check them.
- Measure test coverage in all three languages, and raise it to at least 80% of statements.
- Add security-focused static analysis: CodeQL for Go and Rust, and Semgrep for PHP.
- Earn the OpenSSF Best Practices silver badge, then work toward gold.

**People**

- Find a second maintainer, and reviewers for changes to logins, cookies and tokens. See [GOVERNANCE.md](GOVERNANCE.md).

## Not planned

- **Other languages or frameworks.** The package covers Laravel in PHP, Rust and Go only.
- **Issuing API tokens in Rust or Go.** PHP's Sanctum and Passport give out the tokens. Rust and Go only check them.
- **Sharing PHP objects.** Sessions are plain JSON so that a forged session can't create objects. Only text, numbers, lists and maps are shared.
- **Single sign-on across domains.** The apps must share a domain, so that the browser sends them the same cookie.
