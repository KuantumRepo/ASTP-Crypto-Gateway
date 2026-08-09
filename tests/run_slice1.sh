#!/usr/bin/env bash
#
# Crypto Gateway -- slice 1 idempotency matrix.
#
# Proves a replayed credit, sequential or concurrent, moves the balance exactly
# once. Runs in one of two db_debug modes, and in either "credit" mode (a
# healthy chain, expect exactly one credit) or "rollback" mode (fault injected,
# expect zero credits and a clean unwind).
#
# CodeIgniter 2.1 has two entirely different failure modes
# (system/database/DB_driver.php:301-336): db_debug TRUE echoes an error page
# and calls exit(), db_debug FALSE returns FALSE and carries on. The gate is
# built to be indifferent to which is configured, so both must produce
# identical results -- that equivalence IS the assertion.
#
# Usage:
#   ./run_slice1.sh <app-root> <accountid> <label> <debugon|debugoff> [credit|rollback]
#
set -u

APP="${1:-}"; ACCOUNT="${2:-}"; LABEL="${3:-default}"
MODE="${4:-debugoff}"; EXPECT="${5:-credit}"

if [ -z "$APP" ] || [ -z "$ACCOUNT" ]; then
    echo "usage: $0 <app-root> <accountid> <label> <debugon|debugoff> [credit|rollback]" >&2
    exit 64
fi
[ -f "$APP/index.php" ] || { echo "error: $APP/index.php not found" >&2; exit 64; }

export CRYPTO_GATEWAY_HARNESS=1

# Lowercase hex only: config.php:134 restricts permitted_uri_chars to
# 'a-z 0-9~%.:_\-' and CodeIgniter applies that filter to CLI arguments too.
# The 'test' prefix is what allows the harness to purge it.
REF="test$(printf '%s' "$LABEL-$ACCOUNT" | od -An -tx1 | tr -d ' \n' | cut -c1-20)"

START_BALANCE="100.00000"
AMOUNT="12.50"
SEQUENTIAL=20
CONCURRENT=10
TOTAL=$((SEQUENTIAL + CONCURRENT))

if [ "$EXPECT" = "rollback" ]; then
    EXPECTED_BALANCE="$START_BALANCE"
    WANT_CREDITED=0; WANT_ALREADY=0; WANT_ROWS=0
else
    # Derived, not a third independent constant: the credit must move the balance
    # by exactly AMOUNT. accounts.balance is decimal(*,5), so match that scale.
    EXPECTED_BALANCE=$(awk -v a="$START_BALANCE" -v b="$AMOUNT" 'BEGIN{printf "%.5f", a + b}')
    WANT_CREDITED=1; WANT_ALREADY=$((TOTAL - 1)); WANT_ROWS=1
fi

ci() { ( cd "$APP" && php index.php "$1" ) 2>&1; }
field() { printf '%s\n' "$1" | tr ' ' '\n' | grep "^$2=" | head -1 | cut -d= -f2-; }

FAILURES=0
check() {
    if [ "$2" = "$3" ]; then printf '  ok    %-30s %s\n' "$1" "$2"
    else printf '  FAIL  %-30s got=%s want=%s\n' "$1" "$2" "$3"; FAILURES=$((FAILURES+1)); fi
}

echo "=============================================================="
echo " slice 1 matrix | mode=$MODE expect=$EXPECT"
echo " app=$APP account=$ACCOUNT ref=$REF"
echo "=============================================================="

ci "crypto_gateway/cryptoharness/purge/$REF" > /dev/null
ci "crypto_gateway/cryptoharness/setbalance/$ACCOUNT/$START_BALANCE" > /dev/null
BEFORE=$(ci "crypto_gateway/cryptoharness/snapshot/$ACCOUNT/$REF")
echo "before: $BEFORE"

RESULTS=$(mktemp); trap 'rm -f "$RESULTS"' EXIT

i=0
while [ "$i" -lt "$SEQUENTIAL" ]; do
    ci "crypto_gateway/cryptoharness/credit/$ACCOUNT/$AMOUNT/$REF/$MODE" >> "$RESULTS"
    i=$((i+1))
done

# Real parallelism: separate processes, separate DB connections. A sequential
# replay only proves the code read a row and decided. This is what actually
# exercises the UNIQUE constraint under contention.
seq 1 "$CONCURRENT" | xargs -P "$CONCURRENT" -I{} sh -c \
    "cd '$APP' && CRYPTO_GATEWAY_HARNESS=1 php index.php crypto_gateway/cryptoharness/credit/$ACCOUNT/$AMOUNT/$REF/$MODE 2>&1" \
    >> "$RESULTS"

AFTER=$(ci "crypto_gateway/cryptoharness/snapshot/$ACCOUNT/$REF")
echo "after : $AFTER"
echo
echo "outcome tally:"
grep -o 'outcome=[A-Z_]*' "$RESULTS" | sort | uniq -c | sed 's/^/  /'
echo
echo "detail tally:"
grep -o 'detail=[a-z_:]*' "$RESULTS" | sort | uniq -c | sed 's/^/  /'
echo
echo "assertions:"

N_CREDITED=$(grep -c 'outcome=CREDITED' "$RESULTS" || true)
N_ALREADY=$(grep -c 'outcome=ALREADY_CREDITED' "$RESULTS" || true)
N_LINES=$(grep -c 'outcome=' "$RESULTS" || true)

check "deliveries recorded"      "$N_LINES"                              "$TOTAL"
check "credited"                 "$N_CREDITED"                           "$WANT_CREDITED"
check "absorbed as replay"       "$N_ALREADY"                            "$WANT_ALREADY"
check "ledger rows"              "$(field "$AFTER" ledger_rows)"         "$WANT_ROWS"
check "payment_transaction rows" "$(field "$AFTER" payment_rows)"        "$WANT_ROWS"
check "invoice_details rows"     "$(field "$AFTER" invoice_detail_rows)" "$WANT_ROWS"
check "invoices rows"            "$(field "$AFTER" invoice_rows)"        "$WANT_ROWS"
check "balance"                  "$(field "$AFTER" balance)"             "$EXPECTED_BALANCE"

# Under db_debug=TRUE an unhandled query failure would echo CodeIgniter's HTML
# error page and exit. Seeing none is the proof that it was neutralised.
HTML=$(grep -ci 'A Database Error Occurred\|<!DOCTYPE\|<html' "$RESULTS" || true)
check "no CI error page emitted"  "$HTML"                                "0"

# ---------------------------------------------------------------------------
# Canary. A deliberately impossible assertion, off unless asked for.
#
# It answers the one question the suite cannot answer about itself: is a
# reported PASS worth anything? Run with CRYPTO_GATEWAY_CANARY=1 and every
# section must report failure. If any of them still says PASS, the harness is
# lying -- which has happened here twice, once when four identical responses
# were identical for the wrong reason and once when a pipeline threw away a
# probe exit status.
# ---------------------------------------------------------------------------
if [ "${CRYPTO_GATEWAY_CANARY:-0}" = "1" ]; then
    echo
    echo "  CANARY ACTIVE -- this section MUST report failure"
    check "canary (never passes)" "harness-would-be-lying" "this-can-never-match"
fi

echo
if [ "$FAILURES" -eq 0 ]; then echo "PASS ($MODE/$EXPECT)"; exit 0; fi
echo "FAIL ($MODE/$EXPECT): $FAILURES assertion(s)"
echo; echo "raw results:"; sort "$RESULTS" | sed 's/^/  /'
exit 1
