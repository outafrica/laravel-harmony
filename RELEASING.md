# Releasing

PHP, Rust and Go always get the same version number.

## Set up once

1. **GitHub:** in Settings → Environments, the environment `release` needs a required reviewer and allows only the `main` branch. It is set up.
2. **Packagist:** submit the repository's address at [packagist.org/packages/submit](https://packagist.org/packages/submit). Let Packagist's GitHub app update it.
3. **crates.io:** the first version must be published by hand. Sign in with `cargo login`, then run `cargo publish --features redis,laravel-rust/database-sqlite` in the `rust` folder.
4. **crates.io again:** in the crate's Settings → Trusted Publishing, add this repository, the workflow `release.yml` and the environment `release`. You can then delete the token from step 3.

Go needs no account.

## Each release

1. Set the version in `rust/Cargo.toml`, and run `cargo check` there to update `Cargo.lock`.
2. Rename "Unreleased" in `CHANGELOG.md` to the version, such as `## 0.1.0`.
3. Merge to `main`.
4. In the Actions tab, run **Release** with that version. Approve it twice when asked: once for crates.io, then once for the tags.
5. Merge nothing into `main` until the release has finished. If `main` changes a workflow file meanwhile, GitHub refuses the tags. Then push `v<version>` and `go/v<version>` to the released commit yourself, and re-run the failed job.

It runs every test first, with an hour of random input for each language, so it takes over an hour. It then publishes to crates.io, creates the tags that Packagist and Go read and signs them with gitsign, signs the crate and a source archive with Sigstore, and waits until Packagist lists the version. For the first release, publish to crates.io by hand from the same commit. The workflow skips that step.

A published version can't be changed or reused. If something is wrong, release a new one.
