# Governance

Laravel Harmony is a small community project with one maintainer. This page says who decides what, and how the project keeps going.

## Roles

**Maintainer:** [@outafrica](https://github.com/outafrica). The maintainer:

- reviews and merges pull requests, and decides what goes into each release;
- runs releases, which publish to Packagist, crates.io and the Go module proxy, and approves the `release` environment that guards them;
- handles security reports, as [SECURITY.md](SECURITY.md) describes;
- keeps the accounts that publish the packages: GitHub, Packagist and crates.io;
- enforces the [code of conduct](CODE_OF_CONDUCT.md).

**Contributors:** anyone who reports a problem, suggests a change, reviews a pull request or sends code. [CONTRIBUTING.md](CONTRIBUTING.md) says how. Contributors don't need any permission to take part.

**Reviewers:** contributors whom the maintainer asks to review pull requests. Their approval is wanted for changes to logins, cookies, tokens and encryption. Nobody holds this role yet.

## How decisions are made

1. Proposals start as an issue or a pull request, in public.
2. Anyone may comment. The maintainer looks for agreement, and explains a decision when there is none.
3. The maintainer decides, guided by these rules, in this order:
   1. Security comes first. A change must not make logins easier to forge, replay or keep after they should end.
   2. PHP, Rust and Go must stay compatible. A change in one language comes with the matching change in the others.
   3. Behave as Laravel does, unless that would break rule 1 or 2.
4. Security problems are discussed privately until a fix is released, as [SECURITY.md](SECURITY.md) says. Everything else is public.

## Becoming a maintainer

A contributor who has sent several accepted changes and reviewed others may be invited to become a maintainer. A new maintainer gets write access to the repository and, once trusted with releases, access to the publishing accounts. The project wants at least two maintainers.

## Continuity

The project must be able to continue if the maintainer can't.

- The code is MIT licensed and public, so anyone may fork and continue it.
- Releases can only be published from this repository's release workflow, through its protected `release` environment. Whoever controls the repository controls the releases.
- Until there is a second maintainer, the maintainer keeps a [GitHub successor](https://docs.github.com/en/account-and-profile/setting-up-and-managing-your-personal-account-on-github/managing-access-to-your-personal-repositories/maintaining-ownership-continuity-of-your-personal-accounts-repositories) named for their account, who can take over the repository.
- When a second maintainer joins, they are added as an owner on Packagist and crates.io, and as a reviewer of the `release` environment.

## Changing this document

Changes to this document go through a pull request like any other, and are announced in the release notes.
