# Security

Laravel Harmony decides who is logged in, so please report problems privately. Do not open a public issue.

On GitHub, open this repository's **Security** tab and choose **Report a vulnerability**. Include the versions you use and the steps to reproduce the problem.

## Status

This is an early version and has not had an outside security review. Do not use it in production. [Security testing](docs/security-testing.md) lists the attacks it is tested against and what is still missing.

## Known limits

- **"Remember me" cookies have no expiry date on the server.** Laravel Rust and Go 0.3 leave it out, so a copied cookie works until the user logs out or changes their password.
- **When two requests save the same session at once,** the last one wins. Laravel does the same.
- **Changing a password in PHP** also logs out that user's current session, unless the app calls `Auth::logoutOtherDevices()` or logs them in again.
