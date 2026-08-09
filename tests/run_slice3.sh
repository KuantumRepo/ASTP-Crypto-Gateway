#!/usr/bin/env bash
#
# Crypto Gateway -- slice 3: the Paymento adapter.
#
# Runs INSIDE the php container. Everything here is offline. Paymento has no
# sandbox host, so testing against them means real testnet coin against the
# production API -- the adapter takes an injectable transport precisely so the
# parts that decide money can be driven from canned payloads instead.
#
# What this proves:
#
#   A. The signature header is found under all THREE spellings Paymento's own
#      documentation uses on a single page, including the one that is not a
#      case variant (HMAC_SHA256_SIGNATURE -- no X- prefix, underscores).
#   B. Signature comparison is constant-time, case-insensitive on the hex, and
#      refuses everything it should.
#   C. Order status maps conservatively: only Approve plus real chain evidence
#      is creditable, and the two documented gaps (status 6, Revert's missing
#      number) resolve to UNKNOWN rather than a guess.
#   D. create_charge sends Speed under all three spellings, never 0.
#
# Usage: ./run_slice3.sh
#
set -u

HERE="$(cd "$(dirname "$0")" && pwd)"
php "$HERE/paymento_probe.php"
