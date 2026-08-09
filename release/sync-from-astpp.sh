#!/usr/bin/env bash
#
# Sync the add-on from an ASTPP dev tree into this standalone repo.
#
# One direction only: the dev tree is where you edit and test (it has a real
# ASTPP around it and the Docker suite); this repo is the shipping source,
# generated from it. Never edit the add-on here directly -- the next sync would
# overwrite it.
#
# Usage: release/sync-from-astpp.sh /path/to/ASTPP
#   (the ASTPP repo root -- the dir that contains web_interface/)
#
set -eu

ASTPP="${1:?usage: sync-from-astpp.sh /path/to/ASTPP}"
SRC="$ASTPP/web_interface/astpp/addons/Community/crypto_gateway"
DST="$(cd "$(dirname "$0")/.." && pwd)"

[ -f "$SRC/module.xml" ] || { echo "ERROR: no add-on at $SRC" >&2; exit 1; }

# Copy the add-on over the repo, but never clobber the repo's own scaffolding
# (its .git, .gitignore, .gitattributes, README, the release/ dir, or dist/).
# rsync if available (clean deletes of removed files); else a cp fallback.
if command -v rsync >/dev/null 2>&1; then
    rsync -a --delete \
        --exclude '.git' --exclude '.gitignore' --exclude '.gitattributes' \
        --exclude 'README.md' --exclude 'release' --exclude 'dist' \
        "$SRC/" "$DST/"
else
    # Fallback: refresh the tracked add-on subtrees explicitly.
    for p in module.xml database web_interface static \
             DECISIONS.md FIRST_LIVE_TOPUP.md INSTALL_NOTES.md \
             PROCESSOR_CHECKLIST.md SYSTEM_REVIEW.md tests; do
        rm -rf "$DST/$p"
        cp -a "$SRC/$p" "$DST/$p"
    done
fi

echo "synced from: $SRC"
echo "review with: git -C \"$DST\" status && git -C \"$DST\" diff"
echo "note: README.md, release/, dist/, and git metadata were preserved."
