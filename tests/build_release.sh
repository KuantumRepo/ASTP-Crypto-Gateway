#!/usr/bin/env bash
#
# Crypto Gateway -- build the release tarball, containing ONLY what ships.
#
# The operator drops the extracted folder straight under the web root, so
# anything inside it is potentially fetchable and anything under
# web_interface/ is copied live into the app by the installer. The defence is
# not an .htaccess rule -- it is that the shipped artifact never contains the
# hazard in the first place:
#
#   EXCLUDED, and asserted absent from the tarball below:
#     tests/                    the dev harness, probes, and this script
#     tests/docker/             Dockerfile, compose, and astpp-config.conf
#                               (dev DB password + dev PRIVATE_KEY/ENCRYPTION_KEY)
#     cryptoharness.php         a money-moving CLI test controller -- has no
#                               business in a production docroot, SAPI guard or
#                               not (it can setpassword/setbalance/credit any
#                               account when run under the CLI SAPI)
#     DECISIONS.md              internal design + the full attack-surface map
#     SYSTEM_REVIEW.md          internal review notes
#
#   SHIPPED: module.xml, database/, static/, web_interface/ (minus the harness),
#            and the operator-facing docs (INSTALL_NOTES, PROCESSOR_CHECKLIST,
#            FIRST_LIVE_TOPUP).
#
# Usage: ./build_release.sh [output-dir]      (default: <addon>/dist)
#
set -eu

HERE="$(cd "$(dirname "$0")" && pwd)"
ADDON="$(cd "$HERE/.." && pwd)"
OUTDIR="${1:-$ADDON/dist}"
TECH="crypto_gateway"

VERSION="$(sed -n 's:.*<version>\(.*\)</version>.*:\1:p' "$ADDON/module.xml" | tr -d '[:space:]')"
[ -n "$VERSION" ] || { echo "error: could not read <version> from module.xml" >&2; exit 1; }

STAGE="$(mktemp -d)"
DEST="$STAGE/$TECH"
mkdir -p "$DEST"
cleanup() { rm -rf "$STAGE"; }
trap cleanup EXIT

echo "== assembling $TECH $VERSION =="

# Ship list -----------------------------------------------------------------
cp "$ADDON/module.xml"            "$DEST/"
cp -r "$ADDON/database"           "$DEST/"
cp -r "$ADDON/static"             "$DEST/"
cp -r "$ADDON/web_interface"      "$DEST/"
for d in INSTALL_NOTES.md PROCESSOR_CHECKLIST.md FIRST_LIVE_TOPUP.md; do
    [ -f "$ADDON/$d" ] && cp "$ADDON/$d" "$DEST/"
done

# The one file that lives under web_interface/ but must never ship.
HARNESS="$DEST/web_interface/astpp/application/modules/$TECH/controllers/cryptoharness.php"
rm -f "$HARNESS"

# Build ---------------------------------------------------------------------
mkdir -p "$OUTDIR"
TARBALL="$OUTDIR/${TECH}-${VERSION}.tar.gz"
# Deterministic-ish: sort entries; no host-specific owner metadata.
tar --owner=0 --group=0 --numeric-owner --sort=name \
    -czf "$TARBALL" -C "$STAGE" "$TECH" 2>/dev/null \
  || tar -czf "$TARBALL" -C "$STAGE" "$TECH"   # BSD tar fallback (no --sort)

echo "built: $TARBALL"

# Self-verification ---------------------------------------------------------
# A tarball is only a fix if it actually excludes the hazards. Assert it.
LIST="$(tar -tzf "$TARBALL")"
FAIL=0
must_absent() {
    if printf '%s\n' "$LIST" | grep -qiE "$1"; then
        echo "  FAIL  shipped forbidden: $2  (matched /$1/)"; FAIL=1
    else
        echo "  ok    excluded: $2"
    fi
}
must_present() {
    if printf '%s\n' "$LIST" | grep -qF "$1"; then
        echo "  ok    present:  $2"
    else
        echo "  FAIL  missing:  $2  ($1)"; FAIL=1
    fi
}

echo "-- exclusions --"
must_absent  'cryptoharness\.php'          "cryptoharness.php (money-moving test controller)"
must_absent  '/tests/'                     "tests/ directory"
must_absent  'docker'                      "docker config"
must_absent  'astpp-config\.conf'          "dev config (dev keys/DB password)"
must_absent  'DECISIONS\.md'               "internal design/attack-surface doc"
must_absent  'SYSTEM_REVIEW\.md'           "internal review doc"
must_absent  '\.sh$'                        "shell scripts"

echo "-- required contents --"
must_present "$TECH/module.xml"                                                   "module.xml"
# The BASE schema plus every existing delta must ship. A version-named file
# is deliberately NOT required for the current version: a code-only release
# (1.0.2 is one) has no delta, and the installer's walker skips a missing
# crypto_gateway_<v>.sql by design -- proven against the real installer in
# run_clean_install.sh. Requiring one here would force shipping an empty
# SQL file just to satisfy this check.
must_present "$TECH/database/${TECH}_1.0.0.sql"                                   "base install SQL"
for delta in "$ADDON"/database/${TECH}_1.*.sql; do
    [ -e "$delta" ] || continue
    must_present "$TECH/database/$(basename "$delta")"                            "delta $(basename "$delta")"
done
must_present "$TECH/database/uninstall.sql"                                       "uninstall SQL"
must_present "$TECH/web_interface/astpp/application/modules/$TECH/controllers/crypto_gateway.php"   "grid controller"
must_present "$TECH/web_interface/astpp/application/modules/$TECH/controllers/cryptowebhook.php"    "webhook controller"
must_present "$TECH/web_interface/astpp/application/modules/$TECH/controllers/cryptoreconcile.php"  "reconcile controller"
must_present "$TECH/web_interface/astpp/application/modules/$TECH/controllers/cryptosettings.php"   "settings controller"
must_present "$TECH/web_interface/astpp/application/modules/$TECH/controllers/cryptopay.php"        "topup controller"

# Also assert no unguarded, directly-executable PHP survives: every shipped
# .php must open with a BASEPATH guard OR be a template_inheritance view.
echo "-- shipped PHP is framework-guarded --"
UNGUARDED=0
STAGED_PHP="$(cd "$DEST" && find . -name '*.php')"
for f in $STAGED_PHP; do
    p="$DEST/$f"
    if grep -qE "defined\('BASEPATH'\)|BASEPATH" "$p"; then continue; fi
    if grep -qE "startblock\(|extend\(" "$p"; then continue; fi   # views
    echo "  FAIL  unguarded PHP would ship: $f"; UNGUARDED=1
done
[ "$UNGUARDED" -eq 0 ] && echo "  ok    every shipped .php is BASEPATH-guarded or a view"
[ "$UNGUARDED" -eq 0 ] || FAIL=1

echo
if [ "$FAIL" -eq 0 ]; then
    echo "RELEASE OK -- $TARBALL contains only what ships"
    exit 0
fi
echo "RELEASE REJECTED -- the tarball contains something it must not"
exit 1
