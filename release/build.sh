#!/usr/bin/env bash
#
# Build the installable Crypto Gateway package from this repo.
#
# The tarball is the SHIP subset only: the module, its SQL, its static asset,
# and the reference docs. The dev-only test harness (tests/) and this release/
# directory are excluded -- the ASTPP installer never touches them, and a
# Dockerfile has no business on a production box.
#
# The version is single-sourced from module.xml. The script REFUSES to build if
# a git tag is checked out that does not match module.xml's <version> -- that
# mismatch is exactly what makes "what is running in production?" unanswerable.
#
# Output: dist/crypto_gateway-<version>.tar.gz, which unpacks to a single
# crypto_gateway/ directory ready to drop into addons/Community/.
#
# Usage:
#   release/build.sh            # build from module.xml's version
#   release/build.sh --check    # only verify tag == module.xml, build nothing
#
set -eu

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT"

VERSION="$(grep -oE '<version>[^<]+</version>' module.xml | sed -E 's/<\/?version>//g')"
if [ -z "$VERSION" ]; then
    echo "ERROR: could not read <version> from module.xml" >&2
    exit 1
fi

# If HEAD is exactly on a tag, it must equal v<version>. (A build off an
# untagged commit is allowed -- e.g. testing -- but a tagged build must match.)
TAG="$(git describe --exact-match --tags 2>/dev/null || true)"
if [ -n "$TAG" ] && [ "$TAG" != "v$VERSION" ]; then
    echo "ERROR: git tag ($TAG) does not match module.xml version (v$VERSION)." >&2
    echo "       Fix one of them before releasing -- they must never drift." >&2
    exit 1
fi

if [ "${1:-}" = "--check" ]; then
    echo "OK: module.xml version = $VERSION${TAG:+, tag = $TAG}"
    exit 0
fi

STAGE="$(mktemp -d)"
trap 'rm -rf "$STAGE"' EXIT
PKG="$STAGE/crypto_gateway"
mkdir -p "$PKG"

# The ship list. Anything not named here does not go in the package.
cp module.xml           "$PKG/"
cp -a database          "$PKG/"
cp -a web_interface     "$PKG/"
cp -a static            "$PKG/"
cp DECISIONS.md FIRST_LIVE_TOPUP.md INSTALL_NOTES.md PROCESSOR_CHECKLIST.md SYSTEM_REVIEW.md "$PKG/"

# The CLI test harness lives under web_interface/ but must NEVER ship: run under
# the CLI SAPI it can set any account's password or balance and credit
# arbitrarily. It is dev-only and its absence from the package is asserted below.
HARNESS="$PKG/web_interface/astpp/application/modules/crypto_gateway/controllers/cryptoharness.php"
rm -f "$HARNESS"

# Guard: the dev-only tree and the harness must NOT be in the package.
if [ -e "$PKG/tests" ] || [ -e "$PKG/release" ] || [ -e "$HARNESS" ]; then
    echo "ERROR: dev-only files leaked into the package" >&2
    exit 1
fi

mkdir -p "$ROOT/dist"
OUT="$ROOT/dist/crypto_gateway-$VERSION.tar.gz"
# Deterministic-ish tar: stable order, no host-specific noise.
tar -C "$STAGE" -czf "$OUT" crypto_gateway

echo "built: dist/crypto_gateway-$VERSION.tar.gz"
echo "contents (top two levels):"
tar -tzf "$OUT" | awk -F/ 'NF<=3' | sort | sed 's/^/  /'
