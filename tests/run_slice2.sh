#!/usr/bin/env bash
#
# Crypto Gateway -- slice 2: the webhook endpoint.
#
# Runs INSIDE the php container. Three properties, each proved by measurement
# rather than by reading the code:
#
#   A. Indistinguishable responses. Good signature, forged signature, absent
#      signature and an unknown sub-path under the webhook prefix must produce
#      byte-identical responses, headers included. Proved with cmp against the
#      captured bytes, not by eye.
#
#   B. Account binding. A validly signed body naming a different account must
#      credit only the account recorded in crypto_payment, and must leave the
#      account the body named untouched.
#
#   C. Limiter ordering. A rate-limited request must be rejected before the
#      add-on issues any query and before the processor is contacted. Proved
#      from the counters the controller writes to its probe file, which is
#      out-of-band precisely so that observing it cannot perturb property A.
#
# This needs real HTTP -- headers do not exist over the CLI SAPI -- so it runs
# PHP's built-in server against the app root.
#
# Usage: ./run_slice2.sh <app-root>
#
set -u

APP="${1:-/var/www/html/astpp}"
[ -f "$APP/index.php" ] || { echo "error: $APP/index.php not found" >&2; exit 64; }

PORT=8149
HOST=127.0.0.1
PREFIX="http://$HOST:$PORT/index.php/crypto_gateway/cryptowebhook"

SECRET='slice2-rotatable-secret'
LIMIT=20
WINDOW=300

WORK="$(mktemp -d)"
PROBE="$WORK/probe.jsonl"
STUB="$WORK/stub_script.json"
RLDIR="$WORK/rl"
SRVLOG="$WORK/server.log"

ACCOUNT_PAID=9001      # the account crypto_payment records
ACCOUNT_OTHER=9002     # the account the malicious body will name
AMOUNT="25.00"
# accounts.balance and crypto_payment.requested_amount are decimal(*,5), so the
# value that comes back out of the database is the 5dp form of this.
AMOUNT_5DP="25.00000"
REF="stubslice2ref0000000000000001"
START_PAID="100.00000"
START_OTHER="50.00000"

FAILURES=0
check() {
    if [ "$2" = "$3" ]; then printf '  ok    %-38s %s\n' "$1" "$2"
    else printf '  FAIL  %-38s got=%s want=%s\n' "$1" "$2" "$3"; FAILURES=$((FAILURES+1)); fi
}

sq() { mysql -h db -uastpp -pastpp astpp -N -B -e "$1" 2>/dev/null; }

# Signing with PHP rather than openssl: the scheme has to match the adapter
# exactly, and this is the same primitive the adapter calls.
sign() { php -r 'echo strtoupper(hash_hmac("sha256", $argv[1], $argv[2]));' "$1" "$SECRET"; }

cleanup() {
    [ -n "${SRV_PID:-}" ] && kill "$SRV_PID" 2>/dev/null
    rm -rf "$WORK"
}
trap cleanup EXIT

echo "=============================================================="
echo " slice 2 | webhook endpoint"
echo " app=$APP prefix=$PREFIX"
echo "=============================================================="

# ---------------------------------------------------------------------------
# Fixture
# ---------------------------------------------------------------------------

sq "UPDATE \`system\` SET value='stub'   WHERE name='crypto_processor'"
sq "UPDATE \`system\` SET value='$SECRET' WHERE name='crypto_webhook_secret'"

CONFIGURED=$(sq "SELECT COUNT(*) FROM \`system\` WHERE name IN ('crypto_processor','crypto_webhook_secret') AND value <> ''")
check "settings rows present" "$CONFIGURED" "2"

reset_state() {
    sq "DELETE FROM crypto_credit_ledger WHERE processor_ref LIKE 'stubslice2%'"
    sq "DELETE FROM invoice_details WHERE payment_id IN (SELECT id FROM payment_transaction WHERE transaction_id LIKE 'stubslice2%')"
    sq "DELETE FROM invoices        WHERE payment_id IN (SELECT id FROM payment_transaction WHERE transaction_id LIKE 'stubslice2%')"
    sq "DELETE FROM payment_transaction WHERE transaction_id LIKE 'stubslice2%'"
    sq "DELETE FROM crypto_webhook_event"
    sq "DELETE FROM crypto_payment WHERE processor_ref LIKE 'stubslice2%'"
    sq "UPDATE accounts SET balance=$START_PAID  WHERE id=$ACCOUNT_PAID"
    sq "UPDATE accounts SET balance=$START_OTHER WHERE id=$ACCOUNT_OTHER"
    sq "INSERT INTO crypto_payment
          (accountid, reseller_id, processor, processor_ref, order_ref,
           requested_amount, quoted_amount, quote_currency, base_currency,
           account_currency, status, created_at, updated_at)
        VALUES
          ($ACCOUNT_PAID, 0, 'stub', '$REF', 'ord-slice2-0001',
           $AMOUNT, $AMOUNT, 'EUR', 'USD', 'USD', 'OPEN', NOW(), NOW())"
}

# The stub reports this payment as fully confirmed. Out of process, because the
# webhook runs in a different PHP process than this script.
printf '{"%s":{"kind":"confirmed","fiat":"%s","currency":"EUR","expected":"0.00100000","received":"0.00100000"}}\n' \
    "$REF" "$AMOUNT" > "$STUB"

reset_state
mkdir -p "$RLDIR"

# ---------------------------------------------------------------------------
# Server
# ---------------------------------------------------------------------------

CRYPTO_GATEWAY_HARNESS=1 \
CRYPTO_GATEWAY_PROBE="$PROBE" \
CRYPTO_GATEWAY_STUB_SCRIPT="$STUB" \
CRYPTO_GATEWAY_RATE_LIMIT="$LIMIT" \
CRYPTO_GATEWAY_RATE_WINDOW="$WINDOW" \
CRYPTO_GATEWAY_RATE_DIR="$RLDIR" \
php -S "$HOST:$PORT" -t "$APP" > "$SRVLOG" 2>&1 &
SRV_PID=$!

for i in $(seq 1 50); do
    if curl -sS -o /dev/null "$PREFIX/ping" 2>/dev/null; then break; fi
    sleep 0.2
    [ "$i" = "50" ] && { echo "error: server did not start" >&2; cat "$SRVLOG" >&2; exit 1; }
done

rl_reset()    { rm -f "$RLDIR"/*.rl 2>/dev/null; true; }
probe_reset() { : > "$PROBE"; }
probe_last()  { tail -1 "$PROBE" 2>/dev/null; }
probe_field() { probe_last | php -r '$j=json_decode(trim(stream_get_contents(STDIN)),true); echo isset($j[$argv[1]])?$j[$argv[1]]:"";' "$1"; }

# ---------------------------------------------------------------------------
# A. Indistinguishable responses
# ---------------------------------------------------------------------------

echo
echo "A. response indistinguishability"

BODY="{\"ref\":\"$REF\",\"status\":\"Paid\"}"
GOOD_SIG="$(sign "$BODY")"
BAD_SIG="$(printf '%064d' 0)"

capture() {
    # -i keeps the status line and headers with the body, so the comparison is
    # over the whole response and not a summary of it.
    rl_reset
    curl -sS -i --max-time 20 "$@" > "$WORK/$RESP_NAME.raw" 2>"$WORK/$RESP_NAME.err" || true
    # Date is the one header that cannot be constant across separate requests.
    # Nothing else is normalised; if any other byte differs, the diff fails.
    sed 's/^Date: .*/Date: <normalised>/I' "$WORK/$RESP_NAME.raw" > "$WORK/$RESP_NAME.norm"
}

RESP_NAME=good;    capture -X POST "$PREFIX/paymento" -H "Content-Type: application/json" -H "X-Stub-Signature: $GOOD_SIG" --data-binary "$BODY"
RESP_NAME=bad;     capture -X POST "$PREFIX/paymento" -H "Content-Type: application/json" -H "X-Stub-Signature: $BAD_SIG"  --data-binary "$BODY"
RESP_NAME=missing; capture -X POST "$PREFIX/paymento" -H "Content-Type: application/json"                                  --data-binary "$BODY"
RESP_NAME=unknown; capture -X POST "$PREFIX/no-such-endpoint-here" -H "Content-Type: application/json" --data-binary "$BODY"

echo "  captured response (normalised):"
sed 's/^/      /' "$WORK/good.norm"

for name in bad missing unknown; do
    if cmp -s "$WORK/good.norm" "$WORK/$name.norm"; then
        printf '  ok    %-38s byte-identical to good\n' "$name"
    else
        printf '  FAIL  %-38s differs from good:\n' "$name"
        diff "$WORK/good.norm" "$WORK/$name.norm" | sed 's/^/          /'
        FAILURES=$((FAILURES+1))
    fi
done

# A response that is identical because every request errored identically would
# pass the comparison while proving nothing. Anchor it to the expected shape.
STATUS_LINE=$(head -1 "$WORK/good.norm" | tr -d '\r')
check "status line" "$STATUS_LINE" "HTTP/1.1 200 OK"
check "body is empty" "$(awk 'f{print} /^\r?$/{f=1}' "$WORK/good.raw" | wc -c | tr -d ' ')" "0"
check "no 404 page anywhere" "$(grep -lai '404\|not found' "$WORK"/*.raw 2>/dev/null | wc -l | tr -d ' ')" "0"

# Identical responses are not enough on their own: four equally UNCONTROLLED
# responses are also identical. These pin the response to headers the add-on
# actually set, so "constant because we made it so" cannot regress into
# "constant because PHP defaulted it".
check "our content-type won" \
    "$(grep -ci '^Content-Type: text/plain; charset=UTF-8' "$WORK/good.norm" | tr -d ' ')" "1"
check "our content-length won" \
    "$(grep -ci '^Content-Length: 0' "$WORK/good.norm" | tr -d ' ')" "1"
check "our cache-control won" \
    "$(grep -ci '^Cache-Control: no-store' "$WORK/good.norm" | tr -d ' ')" "1"
check "version not volunteered" \
    "$(grep -ci '^X-Powered-By' "$WORK/good.norm" | tr -d ' ')" "0"

# ---------------------------------------------------------------------------
# B. Account binding
# ---------------------------------------------------------------------------

echo
echo "B. a signed body naming another account"

reset_state
rl_reset
probe_reset

# Valid signature over a body that explicitly names the wrong account and a
# wrong amount. Both must be ignored: the account comes from crypto_payment and
# the amount comes from crypto_payment.requested_amount.
EVIL_BODY="{\"ref\":\"$REF\",\"status\":\"Paid\",\"accountid\":$ACCOUNT_OTHER,\"account_id\":$ACCOUNT_OTHER,\"amount\":\"9999.00\"}"
EVIL_SIG="$(sign "$EVIL_BODY")"

curl -sS -o /dev/null --max-time 20 -X POST "$PREFIX/paymento" \
    -H "Content-Type: application/json" -H "X-Stub-Signature: $EVIL_SIG" \
    --data-binary "$EVIL_BODY"

check "credit outcome"            "$(probe_field credit_outcome)"    "CREDITED"
check "bound to crypto_payment"   "$(probe_field payment_accountid)" "$ACCOUNT_PAID"
check "credited requested_amount" "$(probe_field credited_amount)"   "$AMOUNT_5DP"

PAID_BAL=$(sq "SELECT balance FROM accounts WHERE id=$ACCOUNT_PAID")
OTHER_BAL=$(sq "SELECT balance FROM accounts WHERE id=$ACCOUNT_OTHER")
WANT_PAID=$(awk -v a="$START_PAID" -v b="$AMOUNT" 'BEGIN{printf "%.5f", a + b}')

check "recorded account credited" "$PAID_BAL"  "$WANT_PAID"
check "named account untouched"   "$OTHER_BAL" "$START_OTHER"
check "ledger keyed to recorded account" \
    "$(sq "SELECT accountid FROM crypto_credit_ledger WHERE processor_ref='$REF'")" "$ACCOUNT_PAID"
check "no ledger row for named account" \
    "$(sq "SELECT COUNT(*) FROM crypto_credit_ledger WHERE accountid=$ACCOUNT_OTHER")" "0"

# Replay the same signed delivery: the slice 1 gate must absorb it.
probe_reset
curl -sS -o /dev/null --max-time 20 -X POST "$PREFIX/paymento" \
    -H "Content-Type: application/json" -H "X-Stub-Signature: $EVIL_SIG" \
    --data-binary "$EVIL_BODY"
check "replay absorbed"        "$(probe_field credit_outcome)" "ALREADY_CREDITED"
check "balance after replay"   "$(sq "SELECT balance FROM accounts WHERE id=$ACCOUNT_PAID")" "$WANT_PAID"

# ---------------------------------------------------------------------------
# C. Limiter ordering
# ---------------------------------------------------------------------------

echo
echo "C. rate limiter rejects before any add-on query or processor call"

reset_state
rl_reset
probe_reset

# Spend the window, then send one more. Bodies are unsigned: a request that got
# past the limiter would still stop at the signature, so any DB query or
# processor call recorded here can only have happened before the limiter ran.
i=0
while [ "$i" -lt "$LIMIT" ]; do
    curl -sS -o /dev/null --max-time 20 -X POST "$PREFIX/paymento" --data-binary '{}' || true
    i=$((i+1))
done

# Read this BEFORE resetting the probe: it is the evidence that the limiter was
# letting traffic through right up to the cap, rather than blocking from the
# first request, which would satisfy every check below while being useless.
FLOOD_ALLOWED=$(grep -c '"stage":"unverified"' "$PROBE" 2>/dev/null || echo 0)

probe_reset
curl -sS -i --max-time 20 -X POST "$PREFIX/paymento" \
    -H "X-Stub-Signature: $GOOD_SIG" --data-binary "$BODY" > "$WORK/limited.raw" 2>/dev/null || true
sed 's/^Date: .*/Date: <normalised>/I' "$WORK/limited.raw" > "$WORK/limited.norm"

check "request was rate limited" "$(probe_field stage)"             "ratelimited"
check "add-on queries issued"    "$(probe_field db_queries)"        "0"
check "processor calls made"     "$(probe_field fetch_state_calls)" "0"

if cmp -s "$WORK/good.norm" "$WORK/limited.norm"; then
    printf '  ok    %-38s byte-identical to good\n' "rate-limited response"
else
    printf '  FAIL  %-38s differs from good:\n' "rate-limited response"
    diff "$WORK/good.norm" "$WORK/limited.norm" | sed 's/^/          /'
    FAILURES=$((FAILURES+1))
fi

# The limiter must not have credited anything on the way past.
check "no credit while limited" \
    "$(sq "SELECT COUNT(*) FROM crypto_credit_ledger WHERE processor_ref='$REF'")" "0"

check "limiter passed traffic before the cap" "$FLOOD_ALLOWED" "$LIMIT"

# ---------------------------------------------------------------------------
# D. Limiter atomicity under real concurrency
# ---------------------------------------------------------------------------

echo
echo "D. limiter increments are atomic, not approximate"

# A read-modify-write without a lock loses increments under contention, and the
# symptom is MORE requests allowed than the cap. Looping inside one process
# would never show it. These are separate processes racing on one counter file,
# which is the only way to exercise the flock.
ATOMIC_DIR="$WORK/rl_atomic"
ATOMIC_LIMIT=20
ATOMIC_RACERS=60
mkdir -p "$ATOMIC_DIR"

# No xargs -I here. The replacement token is substituted everywhere it appears
# in the command, and every path in this project contains underscores --
# "-I_" silently rewrote crypto_gateway into crypto<n>gateway and every probe
# failed to launch, which looked exactly like a limiter refusing everything.
PROBE_PHP="$(dirname "$0")/ratelimit_probe.php"
ALLOWED=$(seq 1 "$ATOMIC_RACERS" | xargs -P "$ATOMIC_RACERS" -n 1 \
    sh -c 'exec php "$0" "$1" "$2" "$3" "$4"' \
        "$PROBE_PHP" "$ATOMIC_DIR" "$ATOMIC_LIMIT" 300 racer \
    2>/dev/null | grep -c '^1$' || true)

check "concurrent racers allowed exactly the cap" "$ALLOWED" "$ATOMIC_LIMIT"

# And the counter agrees with what was handed out: no attempt went unrecorded.
COUNTER=$(cat "$ATOMIC_DIR"/*.rl 2>/dev/null | awk '{print $2}')
check "counter recorded every attempt" "$COUNTER" "$ATOMIC_RACERS"

# ---------------------------------------------------------------------------
# E. Delivery capture
# ---------------------------------------------------------------------------

echo
echo "E. every delivery past the limiter is recorded before it is trusted"

reset_state
rl_reset
probe_reset

# A body signed with the WRONG secret, carrying an unusual header name. This is
# the shape of the first callback from a new processor: verification fails
# because we guessed the header wrong, and the record of it is the only way to
# find out what the right one was.
CAP_BODY='{"ref":"unknown-ref-xyz","status":"Paid","note":"capture me"}'
CAP_SHA=$(printf '%s' "$CAP_BODY" | php -r 'echo hash("sha256", stream_get_contents(STDIN));')

curl -sS -o /dev/null --max-time 20 -X POST "$PREFIX/paymento" \
    -H "Content-Type: application/json" \
    -H "X-Weird-Vendor-Signature: DEADBEEF" \
    --data-binary "$CAP_BODY"

check "delivery captured"        "$(sq "SELECT COUNT(*) FROM crypto_webhook_event")" "1"
check "captured before trusting" "$(sq "SELECT verified FROM crypto_webhook_event ORDER BY id DESC LIMIT 1")" "0"
check "outcome recorded"         "$(sq "SELECT outcome FROM crypto_webhook_event ORDER BY id DESC LIMIT 1")" "unverified"

# Byte-exact: the signature is computed over these bytes, so a stored copy that
# has been through a charset conversion cannot reproduce the failure.
check "body stored byte-exact"   "$(sq "SELECT SHA2(raw_body,256) FROM crypto_webhook_event ORDER BY id DESC LIMIT 1")" "$CAP_SHA"
check "body hash column agrees"  "$(sq "SELECT body_sha256 FROM crypto_webhook_event ORDER BY id DESC LIMIT 1")" "$CAP_SHA"
check "not truncated"            "$(sq "SELECT body_truncated FROM crypto_webhook_event ORDER BY id DESC LIMIT 1")" "0"

# The whole reason the table exists: the header name was unknown in advance.
check "unknown signature header captured" \
    "$(sq "SELECT signature_header_name FROM crypto_webhook_event ORDER BY id DESC LIMIT 1")" "x-weird-vendor-signature"
check "all headers retained" \
    "$(sq "SELECT headers_json LIKE '%x-weird-vendor-signature%' AND headers_json LIKE '%content-type%' FROM crypto_webhook_event ORDER BY id DESC LIMIT 1")" "1"
check "sub-path recorded" \
    "$(sq "SELECT sub_path FROM crypto_webhook_event ORDER BY id DESC LIMIT 1")" "paymento"

# A rate-limited request must not reach the capture either: the table is a
# diagnostic, and an unauthenticated flood must not be able to fill it.
# Fresh window. The capture delivery above already spent one unit of the
# current one, so without this the flood gets LIMIT-1 through and the count is
# short by exactly that request -- a real limiter behaving correctly, read as a
# capture bug.
rl_reset
BEFORE_ROWS=$(sq "SELECT COUNT(*) FROM crypto_webhook_event")
i=0
while [ "$i" -lt "$LIMIT" ]; do
    curl -sS -o /dev/null --max-time 20 -X POST "$PREFIX/paymento" --data-binary '{}' || true
    i=$((i+1))
done
MID_ROWS=$(sq "SELECT COUNT(*) FROM crypto_webhook_event")
curl -sS -o /dev/null --max-time 20 -X POST "$PREFIX/paymento" --data-binary '{"flood":1}' || true
AFTER_ROWS=$(sq "SELECT COUNT(*) FROM crypto_webhook_event")

check "allowed traffic was captured"      "$((MID_ROWS - BEFORE_ROWS))" "$LIMIT"
check "rate-limited traffic not captured" "$((AFTER_ROWS - MID_ROWS))"  "0"

# ---------------------------------------------------------------------------
# F. Confirmation basis, enforced through the webhook
# ---------------------------------------------------------------------------

echo
echo "F. attested credits are refused by default and recorded when allowed"

# Everything above proves the policy in isolation. This proves it where it
# actually runs: a full HTTP delivery, the factory, the settings, the credit
# path. And it proves the basis reaches the DATABASE, which the probe alone
# cannot show -- the probe is our own instrumentation, not the record.

printf '{"%s":{"kind":"attested","fiat":"%s","currency":"EUR","expected":"0.00100000","received":"0.00100000"}}\n' \
    "$REF" "$AMOUNT" > "$STUB"

attested_delivery() {
    reset_state
    rl_reset
    probe_reset
    sq "UPDATE \`system\` SET value='$1' WHERE name='crypto_accept_attestation'"
    curl -sS -o /dev/null --max-time 20 -X POST "$PREFIX/paymento" \
        -H "Content-Type: application/json" -H "X-Stub-Signature: $GOOD_SIG" \
        --data-binary "$BODY"
}

# --- default: attestation OFF -------------------------------------------
attested_delivery '0'

check "attested refused when opted out"  "$(probe_field stage)"        "not_creditable"
check "  basis was recognised"           "$(probe_field proven_basis)" "PROCESSOR_ATTESTATION"
check "  balance unmoved"                "$(sq "SELECT balance FROM accounts WHERE id=$ACCOUNT_PAID")" "$START_PAID"
check "  no ledger row"                  "$(sq "SELECT COUNT(*) FROM crypto_credit_ledger WHERE processor_ref='$REF'")" "0"

# --- explicit opt-in ----------------------------------------------------
attested_delivery '1'

check "attested credited when opted in"  "$(probe_field credit_outcome)" "CREDITED"
check "  basis recorded on the credit"   "$(probe_field proven_basis)"   "PROCESSOR_ATTESTATION"
check "  balance moved"                  "$(sq "SELECT balance FROM accounts WHERE id=$ACCOUNT_PAID")" "$WANT_PAID"

# The requirement is that the basis is recorded on EVERY credit, always, so
# that credits resting on a processor's word stay identifiable afterwards.
# Asserted against the stored row, not against our own probe file.
check "basis persisted to the database" \
    "$(sq "SELECT transaction_details LIKE '%PROCESSOR_ATTESTATION%' FROM payment_transaction WHERE transaction_id='$REF' LIMIT 1")" "1"
check "processor persisted alongside it" \
    "$(sq "SELECT transaction_details LIKE '%stub%' FROM payment_transaction WHERE transaction_id='$REF' LIMIT 1")" "1"

# --- and a chain-evidence credit must be distinguishable from it ---------
printf '{"%s":{"kind":"confirmed","fiat":"%s","currency":"EUR","expected":"0.00100000","received":"0.00100000"}}\n' \
    "$REF" "$AMOUNT" > "$STUB"
attested_delivery '1'

check "chain-evidence credit still credits" "$(probe_field credit_outcome)" "CREDITED"
check "  recorded as chain evidence"        "$(probe_field proven_basis)"   "CHAIN_EVIDENCE"
check "distinguishable from an attested credit" \
    "$(sq "SELECT transaction_details LIKE '%PROCESSOR_ATTESTATION%' FROM payment_transaction WHERE transaction_id='$REF' LIMIT 1")" "0"
check "  and positively marked" \
    "$(sq "SELECT transaction_details LIKE '%CHAIN_EVIDENCE%' FROM payment_transaction WHERE transaction_id='$REF' LIMIT 1")" "1"

# Leave the deployment in its safe state regardless of how this run ended.
sq "UPDATE \`system\` SET value='0' WHERE name='crypto_accept_attestation'"

# ---------------------------------------------------------------------------
# G. Credit what settled, once, when terminal
# ---------------------------------------------------------------------------

echo
echo "G. underpay credits less, overpay credits requested, both settle the row"

# Underpay: the processor reports 18.30 settled against a 25.00 invoice. Their
# dashboard tolerance already had its chance; whatever passed it is simply what
# settled. We credit 18.30, record the 6.70 shortfall, and release the
# collision key so the quoted amount becomes reusable.
reset_state
rl_reset
probe_reset
sq "UPDATE crypto_payment SET collision_key='slice2ckunder' WHERE processor_ref='$REF'"
printf '{"%s":{"kind":"confirmed","fiat":"%s","currency":"EUR","expected":"0.00100000","received":"0.00073200","settled":"18.30"}}\n' \
    "$REF" "$AMOUNT" > "$STUB"

curl -sS -o /dev/null --max-time 20 -X POST "$PREFIX/paymento" \
    -H "Content-Type: application/json" -H "X-Stub-Signature: $GOOD_SIG" \
    --data-binary "$BODY"

check "underpay credited"                "$(probe_field credit_outcome)"    "CREDITED"
check "  credited what settled"          "$(probe_field credited_amount)"   "18.30000"
check "  shortfall recorded"             "$(probe_field shortfall_amount)"  "6.70000"
check "  balance moved by settled only"  "$(sq "SELECT balance FROM accounts WHERE id=$ACCOUNT_PAID")" "118.30000"
check "  row settled as CREDITED"        "$(sq "SELECT status FROM crypto_payment WHERE processor_ref='$REF'")" "CREDITED"
check "  row credited_amount"            "$(sq "SELECT credited_amount FROM crypto_payment WHERE processor_ref='$REF'")" "18.30000"
check "  row shortfall_amount"           "$(sq "SELECT shortfall_amount FROM crypto_payment WHERE processor_ref='$REF'")" "6.70000"
check "  collision key released"         "$(sq "SELECT collision_key IS NULL FROM crypto_payment WHERE processor_ref='$REF'")" "1"

# Replay of the same settled payment must not credit the shortfall's remainder
# or anything else -- once means once regardless of amount.
probe_reset
curl -sS -o /dev/null --max-time 20 -X POST "$PREFIX/paymento" \
    -H "Content-Type: application/json" -H "X-Stub-Signature: $GOOD_SIG" \
    --data-binary "$BODY"
check "  replay absorbed"                "$(probe_field credit_outcome)" "ALREADY_CREDITED"
check "  balance unchanged by replay"    "$(sq "SELECT balance FROM accounts WHERE id=$ACCOUNT_PAID")" "118.30000"

# Overpay: 30.00 settled against 25.00. Credit the requested amount, keep and
# record the excess, never auto-refund.
reset_state
rl_reset
probe_reset
printf '{"%s":{"kind":"confirmed","fiat":"%s","currency":"EUR","expected":"0.00100000","received":"0.00120000","settled":"30.00"}}\n' \
    "$REF" "$AMOUNT" > "$STUB"

curl -sS -o /dev/null --max-time 20 -X POST "$PREFIX/paymento" \
    -H "Content-Type: application/json" -H "X-Stub-Signature: $GOOD_SIG" \
    --data-binary "$BODY"

check "overpay credited"                 "$(probe_field credit_outcome)"   "CREDITED"
check "  credited the requested amount"  "$(probe_field credited_amount)"  "$AMOUNT_5DP"
check "  excess recorded"                "$(probe_field overpaid_amount)"  "5.00000"
check "  balance moved by requested"     "$(sq "SELECT balance FROM accounts WHERE id=$ACCOUNT_PAID")" "$WANT_PAID"
check "  row overpaid_amount"            "$(sq "SELECT overpaid_amount FROM crypto_payment WHERE processor_ref='$REF'")" "5.00000"

# A terminal report with nothing creditable closes the row and frees the key,
# so a dead invoice cannot hold its amount hostage.
reset_state
rl_reset
probe_reset
sq "UPDATE crypto_payment SET collision_key='slice2ckdead' WHERE processor_ref='$REF'"
printf '{"%s":{"kind":"confirmed","fiat":"%s","currency":"EUR","expected":"0.00100000","received":"0","settled":"0"}}\n' \
    "$REF" "$AMOUNT" > "$STUB"

curl -sS -o /dev/null --max-time 20 -X POST "$PREFIX/paymento" \
    -H "Content-Type: application/json" -H "X-Stub-Signature: $GOOD_SIG" \
    --data-binary "$BODY"

check "zero settled credits nothing"     "$(probe_field stage)" "not_creditable"
check "  balance unmoved"                "$(sq "SELECT balance FROM accounts WHERE id=$ACCOUNT_PAID")" "$START_PAID"
check "  row closed"                     "$(sq "SELECT status FROM crypto_payment WHERE processor_ref='$REF'")" "CLOSED_UNPAID"
check "  key released on close"          "$(sq "SELECT collision_key IS NULL FROM crypto_payment WHERE processor_ref='$REF'")" "1"

# Restore the plain-confirmed script for anything after this phase.
printf '{"%s":{"kind":"confirmed","fiat":"%s","currency":"EUR","expected":"0.00100000","received":"0.00100000"}}\n' \
    "$REF" "$AMOUNT" > "$STUB"

# ---------------------------------------------------------------------------
# H. Redelivery is silent; a second settlement is not
# ---------------------------------------------------------------------------

echo
echo "H. same settlement redelivered vs new settlement against a credited ref"

# The identity model: processor_ref is the CREATION-TIME id, and one top-up
# request gets at most one credit however many payment attempts run under it.
# fetch_ref is the per-attempt handle. Here attempt pay1 settles and credits;
# then attempt pay2 -- an abandoned first checkout landing late, or a double
# payment -- also settles. Money received, nothing credited: that must flag,
# while a plain redelivery of pay1 stays silent.
reset_state
rl_reset
probe_reset
printf '{"pay1":{"kind":"confirmed","fiat":"%s","currency":"EUR","expected":"0.00100000","received":"0.00100000"},"pay2":{"kind":"confirmed","fiat":"%s","currency":"EUR","expected":"0.00100000","received":"0.00100000"}}\n' \
    "$AMOUNT" "$AMOUNT" > "$STUB"

BODY1="{\"ref\":\"$REF\",\"fetch\":\"pay1\",\"status\":\"Paid\"}"
SIG1="$(sign "$BODY1")"
curl -sS -o /dev/null --max-time 20 -X POST "$PREFIX/paymento" \
    -H "Content-Type: application/json" -H "X-Stub-Signature: $SIG1" --data-binary "$BODY1"

check "attempt pay1 credited"          "$(probe_field credit_outcome)" "CREDITED"
check "  settled_ref pinned to pay1"   "$(sq "SELECT settled_ref FROM crypto_payment WHERE processor_ref='$REF'")" "pay1"

# Redelivery of the SAME settlement: silent absorption, no flag.
probe_reset
curl -sS -o /dev/null --max-time 20 -X POST "$PREFIX/paymento" \
    -H "Content-Type: application/json" -H "X-Stub-Signature: $SIG1" --data-binary "$BODY1"
check "pay1 redelivery absorbed"       "$(probe_field credit_outcome)" "ALREADY_CREDITED"
check "  no second-settlement flag"    "$(probe_field second_settlement)" ""
check "  no review flag on the row"    "$(sq "SELECT review_reason IS NULL FROM crypto_payment WHERE processor_ref='$REF'")" "1"

# A DIFFERENT creditable settlement under the same reference: flagged loudly.
probe_reset
BODY2="{\"ref\":\"$REF\",\"fetch\":\"pay2\",\"status\":\"Paid\"}"
SIG2="$(sign "$BODY2")"
curl -sS -o /dev/null --max-time 20 -X POST "$PREFIX/paymento" \
    -H "Content-Type: application/json" -H "X-Stub-Signature: $SIG2" --data-binary "$BODY2"

check "pay2 still not credited twice"  "$(probe_field credit_outcome)" "ALREADY_CREDITED"
check "  balance moved exactly once"   "$(sq "SELECT balance FROM accounts WHERE id=$ACCOUNT_PAID")" "$WANT_PAID"
check "  second settlement flagged"    "$(probe_field second_settlement)" "pay2"
check "  review reason on the row" \
    "$(sq "SELECT review_reason FROM crypto_payment WHERE processor_ref='$REF'")" "second_settlement:pay2"
check "  event outcome recorded" \
    "$(sq "SELECT COUNT(*) FROM crypto_webhook_event WHERE outcome='second_settlement'")" "1"

# And the response stayed constant through all of it -- flagged internally,
# invisible externally.
rl_reset
curl -sS -i --max-time 20 -X POST "$PREFIX/paymento" \
    -H "Content-Type: application/json" -H "X-Stub-Signature: $SIG2" \
    --data-binary "$BODY2" 2>/dev/null | sed 's/^Date: .*/Date: <normalised>/I' > "$WORK/second.norm"
if cmp -s "$WORK/good.norm" "$WORK/second.norm"; then
    printf '  ok    %-38s byte-identical to good\n' "flagged response"
else
    printf '  FAIL  %-38s differs from good\n' "flagged response"; FAILURES=$((FAILURES+1))
fi

# Restore the plain script for later phases.
printf '{"%s":{"kind":"confirmed","fiat":"%s","currency":"EUR","expected":"0.00100000","received":"0.00100000"}}\n' \
    "$REF" "$AMOUNT" > "$STUB"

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
if [ "$FAILURES" -eq 0 ]; then echo "PASS (slice 2)"; exit 0; fi
echo "FAIL (slice 2): $FAILURES assertion(s)"; exit 1
