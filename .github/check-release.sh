#!/usr/bin/env bash
# Stops a release whose version or package addresses do not match. Needs VERSION, such as 0.1.0.
set -euo pipefail
cd "$(dirname "$0")/.."
fail() { echo "::error::$1"; exit 1; }

[[ $VERSION =~ ^[0-9]+\.[0-9]+\.[0-9]+(-(alpha|beta|rc)\.?[0-9]+)?$ ]] || fail "Use a version such as 0.1.0, without a v."
[ "$GITHUB_REF" = refs/heads/main ] || fail "Release from the main branch."

crate=$(awk -F'"' '/^version = /{print $2; exit}' rust/Cargo.toml)
[ "$crate" = "$VERSION" ] || fail "rust/Cargo.toml says $crate. Change it to $VERSION first."

module=$(awk '$1 == "module" {print $2}' go/go.mod)
[ "$module" = "github.com/$GITHUB_REPOSITORY/go" ] || fail "go/go.mod says $module. It must be github.com/$GITHUB_REPOSITORY/go."

awk -v v="$VERSION" '$1 == "##" && $2 == v {found = 1} END {exit !found}' CHANGELOG.md || fail "Add a \"## $VERSION\" section to CHANGELOG.md."

# A signed tag points at a tag object; ^{} gives the commit it tags.
tag=$(git ls-remote "https://github.com/$GITHUB_REPOSITORY" "refs/tags/v$VERSION" "refs/tags/v$VERSION^{}" | tail -1 | cut -f1)
[ -z "$tag" ] || [ "$tag" = "$GITHUB_SHA" ] || fail "v$VERSION is already released from another commit. Choose a new version."

echo "Ready to release $VERSION"
