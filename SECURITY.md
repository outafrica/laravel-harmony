# Security

Laravel Harmony decides who is logged in, so please report problems privately. Do not open a public issue.

On GitHub, open this repository's **Security** tab and choose **Report a vulnerability**. Include the versions you use and the steps to reproduce the problem.

## Status

This is an early version and has not had an outside security review. Do not use it in production. [Security testing](docs/security-testing.md) lists the attacks it is tested against and what is still missing.

## Known limits

- **In Go, "remember me" expiry needs `auth.Session` added after this package.** Add it to `m.Web` with `Append`, as the README shows. Prepended, it reads the cookie before the expiry is checked, so the package fails those requests and logs the session out. In a group of its own that this package's middleware doesn't reach, nothing checks the expiry.
- **Users without a password** are signed with their ID in place of a password hash. No two users share a signature, but their sessions end only when they log out, since there is no password to change.
- **When two requests save the same session at once,** the last one wins. Laravel does the same.
- **Changing a password in PHP** also logs out that user's current session, unless the app calls `Auth::logoutOtherDevices()` or logs them in again.
